<?php

/** Drives an explicit NPC destination task using native Travel and save-scoped completion. */
declare(strict_types=1);

namespace Chim\Managers\NpcTaskManager;

use Chim\Core\DbManager\Dao\NpcScheduleOccurrenceDAO;
use Chim\Core\DbManager\Dao\NpcTaskDAO;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\ScheduleManager\ScheduleWorker;
use Doctrine\DBAL\Connection;

final class DestinationTask
{
    private const TIMEOUT_MS = 2000;
    // Native rejects these before accepting an operation under our token.
    private const APPLY_REFUSALS = [
        'actor_not_found', 'actor_unavailable', 'commanded', 'player_teammate', 'chim_controlled',
        'in_other_quest_alias', 'slot_held', 'token_conflict', 'retry_ledger_full',
        'quest_starting', 'cleanup_pending', 'schedule_unavailable',
    ];

    /** Uses the same application connection as the task and save-state stores. */
    public function __construct(
        private readonly Connection $connection,
        private readonly ScheduleBroker $broker,
    ) {}

    /**
     * Advances a pending operation or starts the exact assigned task.
     * Shares the schedule worker's advisory slot lock without holding a transaction during RPC.
     */
    public function tick(string $taskId, int $characterId, int $revision): string
    {
        $lock = [ScheduleWorker::LOCK_NAMESPACE, ScheduleWorker::LOCK_SCHEDULE];
        if (!$this->connection->convertToPHPValue(
            $this->connection->fetchOne('SELECT pg_try_advisory_lock(?, ?)', $lock), 'boolean'
        )) {
            return 'busy';
        }
        try {
            $active = Playthrough::findActiveSession();
            if ($active === null) {
                return 'no_active_load';
            }
            $scope = $this->broker->clock($active['playthrough_id'], $active['session_id'], self::TIMEOUT_MS);
            $row = $this->connection->fetchAssociative(
                'SELECT session_id, run FROM core_npc_task_destination_run WHERE playthrough_id = ?', [$scope['playthrough_id']]
            );
            if ($row !== false && $row['session_id'] === $scope['session_id']) {
                $run = json_decode($row['run'], true, 512, JSON_THROW_ON_ERROR);
                return $run['task_id'] === $taskId && $run['character_id'] === $characterId
                    ? $this->advance($scope, $run) : 'other_destination_task_pending';
            }
            if ($row !== false) {
                $this->forget($scope['playthrough_id']);
            }

            $schedule = $this->connection->fetchOne(
                'SELECT execution FROM core_npc_schedule_execution WHERE playthrough_id = ? AND session_id = ? AND character_id IN (0, ?)',
                [$scope['playthrough_id'], $scope['session_id'], $characterId]
            );
            $pending = $schedule === false ? null : json_decode($schedule, true, 512, JSON_THROW_ON_ERROR);
            if ($pending !== null && ($pending['phase'] ?? null) !== 'blocked' && !($pending['scheduled'] ?? false)) {
                return 'schedule_pending';
            }
            $list = NpcTaskDAO::listFor($scope['playthrough_id'], $characterId);
            $task = $this->findTask($list, $taskId, $revision);
            if ($task === null) {
                return 'no_open_destination_task';
            }
            $actors = $this->connection->fetchAllAssociative(
                "SELECT plugin, refid FROM core_npc_actor WHERE character_id = ? AND plugin <> '' "
                . "AND refid ~ '^00[0-9A-Fa-f]{6}$' ORDER BY plugin, refid LIMIT 2", [$characterId]
            );
            if (count($actors) !== 1) {
                return 'ambiguous_actor';
            }
            $markers = $this->markers($task['task']['destination']);
            if ($markers === []) {
                return 'no_marker_candidate';
            }
            if ($pending !== null && $pending['phase'] !== 'blocked') {
                // A validated explicit destination outranks this actor's automatic schedule only.
                $token = $pending['occurrence']['token'];
                $release = $this->broker->release($scope['playthrough_id'], $scope['session_id'], $scope['witness'],
                    $token . ':travel', self::TIMEOUT_MS);
                // Let the schedule worker reconcile a completed receipt before taking over.
                if (in_array($release['state'] ?? null, ['arrived', 'stayed'], true)) {
                    return 'schedule_pending';
                }
                // Keep a meeting's stay_seen on the occurrence, so the meeting is still decided from when the NPC waited there.
                if (!(new NpcScheduleOccurrenceDAO($this->connection))->interrupt(
                    $scope['playthrough_id'], $characterId, $scope['session_id'], $token, $scope['gamets'], $pending['stay_seen'] ?? null
                )) {
                    return 'schedule_pending';
                }
            }
            $run = [
                'task_id' => $taskId, 'character_id' => $characterId, 'revision' => $revision,
                'token' => 'destination:' . bin2hex(random_bytes(16)), 'actor' => $actors[0],
                'markers' => $markers, 'candidate' => 0,
            ];
            $this->save($scope, $run);
            return $this->advance($scope, $run);
        } catch (GameCallFailedException $error) {
            if (in_array($error->errorCode, ['schedule_unavailable', 'release_failed'], true)) {
                $this->forget($active['playthrough_id']);
                return $error->errorCode;
            }
            return 'game_unconfirmed';
        } catch (GameRpcException) {
            // A lost reply can follow a native mutation. Keep its original token in the journal.
            return 'game_unconfirmed';
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(?, ?)', $lock);
        }
    }

    /**
     * Reconciles one token and records arrival before sending a potentially ambiguous release.
     * A later load, edit, withdrawal or actor relink cannot publish the saved proof.
     */
    private function advance(array $scope, array $run): string
    {
        $playthrough = $scope['playthrough_id'];
        $args = [$playthrough, $scope['session_id'], $scope['witness'], $run['token']];
        $control = [...$args, self::TIMEOUT_MS];
        $list = NpcTaskDAO::listFor($playthrough, $run['character_id']);
        $task = $this->findTask($list, $run['task_id'], $run['revision']);
        if ($task === null || $this->connection->fetchOne(
            'SELECT 1 FROM core_npc_actor WHERE character_id = ? AND plugin = ? AND refid = ?',
            [$run['character_id'], $run['actor']['plugin'], $run['actor']['refid']]
        ) === false) {
            $this->broker->release(...$control);
            $this->forget($playthrough);
            return 'task_changed';
        }
        if (isset($run['arrival_witness'])) {
            $this->broker->release(...$control);
            $result = NpcTaskDAO::complete($playthrough, $run['task_id'], $run['character_id'], $run['revision'],
                $run['arrival_witness'], $run['actor']);
            if (($result['retryable'] ?? false) !== true) {
                $this->forget($playthrough);
            }
            return $result['outcome'] === NpcTaskDAO::ACCEPTED ? 'completed' : $result['reason'];
        }

        try {
            $status = $this->broker->status(...$control);
        } catch (GameCallFailedException $error) {
            if ($error->errorCode === 'slot_changed') {
                $this->broker->release(...$control);
                $this->forget($playthrough);
                return 'native_slot_changed';
            }
            if ($error->errorCode !== 'not_held') {
                throw $error;
            }
            $status = null;
        }
        if (isset($status['disposition']) || ($status === null && (isset($run['receipt']) || ($run['apply_attempted'] ?? false)))) {
            $this->forget($playthrough);
            return 'native_ended';
        }
        $candidate = $run['markers'][$run['candidate']];
        $marker = ['plugin' => $candidate['plugin'], 'refid' => $candidate['refid']];
        if (!in_array($marker, $this->markers($task['task']['destination']), true)) {
            $this->broker->release(...$control);
            $this->forget($playthrough);
            return 'marker_changed';
        }
        if ($status === null) {
            $run['apply_attempted'] = true;
            $this->save($scope, $run);
            try {
                $status = $this->broker->apply(...[...$args, $run['actor'], $marker, 'travel', null, $scope['gamets'], self::TIMEOUT_MS]);
            } catch (GameCallFailedException $error) {
                if (in_array($error->errorCode, self::APPLY_REFUSALS, true)) {
                    $this->forget($playthrough);
                    return $error->errorCode;
                }
                if (!in_array($error->errorCode, ['target_not_found', 'target_unavailable'], true)) {
                    throw $error;
                }
                if (isset($run['markers'][++$run['candidate']])) {
                    $run['apply_attempted'] = false;
                    $this->save($scope, $run);
                    return 'try_next_marker';
                }
                $this->forget($playthrough);
                return 'no_eligible_marker';
            }
            if (($status['token_retired'] ?? false) === true) {
                $this->forget($playthrough);
                return 'native_ended';
            }
        }
        $receipt = [$status['actor_rid'] ?? null, $status['target_rid'] ?? null];
        if (($status['mode'] ?? null) !== 'travel' || ($status['until_gamets'] ?? null) !== null
            || !ScheduleWorker::matchesLocalId($receipt[0], $run['actor']['refid']) || !ScheduleWorker::matchesLocalId($receipt[1], $marker['refid'])
            || $receipt !== ($run['receipt'] ?? $receipt)) {
            $this->broker->release(...$control);
            $this->forget($playthrough);
            return 'native_receipt_mismatch';
        }
        $run['receipt'] = $receipt;
        if (($status['state'] ?? null) === 'arrived' && ($status['actor_loaded'] ?? null) === true
            && ($status['package_observed'] ?? null) === true && ($status['within_radius'] ?? null) === true) {
            $run['arrival_witness'] = $list['witness'];
            $this->save($scope, $run);
            return $this->advance($scope, $run);
        }
        $this->save($scope, $run);
        return 'travelling';
    }

    /** Reads the exact current authored definition and requires an active timeline. */
    private function findTask(?array $list, string $taskId, int $revision): ?array
    {
        if (($list['witness'] ?? null) !== null) {
            foreach ($list['tasks'] as $task) {
                if ($task['task_id'] === $taskId && (int) $task['revision'] === $revision
                    && $task['task']['kind'] === 'destination' && $task['task']['destination']['resolved']
                    && $task['progress']['state'] === 'open') {
                    return $task;
                }
            }
        }
        return null;
    }

    /** Selects stable candidates from exactly the resolved location. The game qualifies their bases. */
    private function markers(array $destination): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT DISTINCT m.plugin, m.baseid AS refid FROM core_location_marker m '
            . 'JOIN core_location l ON l.location_id = m.location_id '
            . "WHERE l.kind = 'game' AND l.location_id = ? AND l.plugin = ? AND l.baseid = ? "
            . "AND NOT m.disabled AND m.baseid <> '00000000' ORDER BY m.plugin, refid LIMIT 8",
            [$destination['location_id'], $destination['plugin'], $destination['baseid']]
        );
    }

    /** Writes the pending token or evidence before sending a native mutation. */
    private function save(array $scope, array $run): void
    {
        $this->connection->executeStatement(
            'INSERT INTO core_npc_task_destination_run (playthrough_id, session_id, run) VALUES (?, ?, ?) '
            . 'ON CONFLICT (playthrough_id) DO UPDATE SET session_id = EXCLUDED.session_id, run = EXCLUDED.run',
            [$scope['playthrough_id'], $scope['session_id'], json_encode($run, JSON_THROW_ON_ERROR)]
        );
    }

    /** Discards authority after settling the token or detecting a new load. */
    private function forget(string $playthrough): void
    {
        $this->connection->executeStatement('DELETE FROM core_npc_task_destination_run WHERE playthrough_id = ?', [$playthrough]);
    }
}
