<?php

/** Advances a bounded batch of daily NPC assignments against one game clock and socket. */
declare(strict_types=1);

namespace Chim\Workers\NpcSchedule;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\ScheduleManager\ScheduleOutcome;
use Chim\Managers\ScheduleManager\ScheduleWorker;
use Chim\Managers\WorldManager\WorldManager;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;

final class NpcScheduleWorker implements WorkerInterface {
    public const NAME = 'npc-schedule';

    /** Allow the existing socket tests to supply their isolated notify-server. */
    public function __construct(private readonly ?ScheduleBroker $broker = null) {
    }

    /** The supervisor uses the same name for wakeups and command-line runs. */
    public function name(): string {
        return self::NAME;
    }

    /** Explain what one run does in the worker list. */
    public function description(): string {
        return 'Reconcile scheduled visits and stays for the active Skyrim load.';
    }

    /** Avoid calling the game when no schedule is enabled and no release is pending. */
    public function pendingUnits(): int {
        $session = Playthrough::findActiveSession();
        if ($session === null) {
            return 0;
        }
        return (int) Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT CASE WHEN EXISTS (SELECT 1 FROM core_npc_schedule WHERE playthrough_id = ? AND enabled)
                OR EXISTS (SELECT 1 FROM core_npc_schedule_execution WHERE playthrough_id = ?) THEN 1 ELSE 0 END',
            [$session['playthrough_id'], $session['playthrough_id']]
        );
    }

    /** One unit is a snapshot of up to ten native slots, plus a bounded set of due candidates. */
    public function run(WorkerLimits $limits): WorkerReport {
        $session = Playthrough::findActiveSession();
        if ($session === null || $this->pendingUnits() === 0 || $limits->reached(0)) {
            return WorkerReport::idle(self::NAME, 'no_schedules');
        }
        $db = Database::getEntityManager()->getConnection();
        $broker = $this->broker ?? ScheduleBroker::fromConfig(require __DIR__ . '/../../config/config.inc.php');
        $playthrough = $session['playthrough_id'];
        try {
            $scope = $broker->clock($playthrough, $session['session_id'], 2000);
        } catch (GameRpcException) {
            return WorkerReport::idle(self::NAME, 'game_unavailable');
        }
        $scope['automatic'] = true;
        $minute = intdiv((($scope['gamets'] + WorldManager::startOffset()) % WorldManager::GAMETS_PER_DAY) * 1440,
            WorldManager::GAMETS_PER_DAY);
        // Reconcile edits, old sessions and expired windows even when the author disabled the schedule.
        // Rotate candidates so a busy actor or rejected marker cannot starve a later assignment.
        // An NPC running an NPC plan gets no new occurrence; an occurrence already running is still reconciled,
        // so the plan's takeover is not left waiting on it.
        $rows = $db->fetchAllAssociative(
            "WITH candidates AS (
                SELECT e.character_id, (e.execution->'occurrence'->>'schedule_id')::bigint AS schedule_id,
                    (e.execution->'occurrence'->>'revision')::bigint AS revision,
                    CASE WHEN e.execution->>'phase' IN ('travel_pending', 'blocked') THEN 1 ELSE 0 END AS priority
                FROM core_npc_schedule_execution e WHERE e.playthrough_id = :play
                UNION ALL
                SELECT s.character_id, s.schedule_id, s.revision, 1
                FROM core_npc_schedule s WHERE s.playthrough_id = :play AND s.enabled
                    AND mod(:minute + 1440 - s.arrive_minute + s.travel_minutes, 1440) < s.travel_minutes + s.duration_minutes
                    AND NOT EXISTS (SELECT 1 FROM core_npc_schedule_execution e
                        WHERE e.playthrough_id = s.playthrough_id AND e.character_id = s.character_id)
                    AND NOT EXISTS (SELECT 1 FROM core_npc_schedule_occurrence o
                        WHERE o.schedule_id = s.schedule_id AND o.revision = s.revision
                        AND o.state IN ('arrived','missed') AND :now >= o.travel_starts_at AND :now < o.ends_at)
                    AND NOT EXISTS (SELECT 1 FROM core_npc_plan p
                        WHERE p.playthrough_id = s.playthrough_id AND p.status = 'active'
                        AND (p.character_id = s.character_id OR p.actors @> ARRAY[s.character_id]::bigint[]))
            ) SELECT * FROM candidates c ORDER BY priority, md5(character_id::text || :rotation) LIMIT 20",
            ['play' => $playthrough, 'minute' => $minute, 'now' => $scope['gamets'], 'rotation' => (string) intdiv(time(), 2)]
        );
        $worker = new ScheduleWorker($db, $broker);
        $stopped = null;
        foreach ($rows as $row) {
            if ($limits->reached(0) || $limits->elapsedMilliseconds() >= 4000) {
                break;
            }
            $result = $worker->tick((int) $row['character_id'], (int) $row['schedule_id'], (int) $row['revision'], $scope);
            if (in_array($result, ['game_unconfirmed', 'stale_session', 'schedule_unavailable'], true)) {
                $stopped = $result;
                break;
            }
        }
        // Meetings with the player are decided as soon as their window ends, not when a later reservation sweeps them.
        // This is DB-only and fenced by the session, so one stuck NPC tick never holds every meeting open.
        ScheduleOutcome::closeDue($playthrough, $scope['session_id'], $scope['gamets']);
        if ($stopped !== null) {
            return WorkerReport::idle(self::NAME, $stopped);
        }
        // Schedule observations do not produce work for the downstream memory and quest workers.
        return WorkerReport::waiting(self::NAME, 0, 1);
    }
}
