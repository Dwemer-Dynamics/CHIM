<?php

/** Reconciles an NPC schedule using one saved operation per character. */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Core\DbManager\Dao\NpcScheduleDAO;
use Chim\Core\DbManager\Dao\NpcScheduleOccurrenceDAO;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Location;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\SoftFailure;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\WorldManager\WorldManager;
use Doctrine\DBAL\Connection;
use Throwable;

final class ScheduleWorker
{
    private const TIMEOUT_MS = 2000;
    private const FIRST_STAY_SAMPLE_GAMETS = 2000;
    // How long a refused off-screen arrival waits before it is asked again: ten game minutes.
    private const ARRIVE_RETRY_GAMETS = 69444;
    public const LOCK_NAMESPACE = 20261128;
    public const LOCK_SCHEDULE = 707;

    /** Reuses the same store for authored definitions and their occurrence and execution state. */
    public function __construct(
        private readonly Connection $connection,
        private readonly ScheduleBroker $broker,
    ) {}

    /**
     * Advances one pending operation, or claims the specified due schedule when the slot is idle.
     * Only workers share the advisory lock. No database transaction is kept open during a call.
     */
    public function tick(int $characterId, int $scheduleId, int $revision, ?array $batch = null): string
    {
        $lock = [self::LOCK_NAMESPACE, self::LOCK_SCHEDULE];
        if (!$this->connection->convertToPHPValue(
            $this->connection->fetchOne('SELECT pg_try_advisory_lock(?, ?)', $lock),
            'boolean'
        )) {
            return 'busy';
        }
        try {
            $session = Playthrough::findActiveSession();
            if ($session === null) {
                return 'no_active_load';
            }
            if ($batch !== null && ($batch['session_id'] !== $session['session_id'] || $batch['playthrough_id'] !== $session['playthrough_id'])) {
                return 'stale_session';
            }
            $scope = $batch ?? $this->broker->clock($session['playthrough_id'], $session['session_id'], self::TIMEOUT_MS);
            $stored = $this->connection->fetchAssociative(
                'SELECT session_id, execution FROM core_npc_schedule_execution WHERE playthrough_id = ? AND character_id = ?',
                [$scope['playthrough_id'], $characterId]
            );
            if ($stored !== false && $stored['session_id'] === $scope['session_id']) {
                $run = json_decode($stored['execution'], true, 512, JSON_THROW_ON_ERROR);
                if ($run['phase'] !== 'blocked') {
                    return $this->advance($scope, $run);
                }
                // A blocked occurrence has no native owner. Recheck explicit tasks before retrying.
                $scheduleId = $run['occurrence']['schedule_id'];
                $revision = $run['occurrence']['revision'];
            }
            if ($stored !== false) {
                $this->forget($scope['playthrough_id'], $characterId);
            }
            if ($this->connection->fetchOne(
                "SELECT 1 FROM core_npc_task_destination_run WHERE playthrough_id = ? AND session_id = ? AND (run->>'character_id')::int = ?",
                [$scope['playthrough_id'], $scope['session_id'], $characterId]
            ) !== false) {
                return 'destination_task_pending';
            }
            if ($this->connection->fetchOne(
                "SELECT 1 FROM core_npc_plan WHERE playthrough_id = ? AND status = 'active' AND (character_id = ? OR actors @> ARRAY[?]::bigint[])",
                [$scope['playthrough_id'], $characterId, $characterId]
            ) !== false) {
                return 'npc_plan_active';
            }
            return $this->start($scope, $characterId, $scheduleId, $revision);
        } catch (GameCallFailedException $error) {
            if (in_array($error->errorCode, ['schedule_unavailable', 'release_failed'], true)) {
                // The native slot is unavailable or blocked until the next load. It cannot accept an apply.
                $this->forget($session['playthrough_id'], $characterId);
                return $error->errorCode;
            }
            return 'game_unconfirmed';
        } catch (GameRpcException) {
            // An exception can follow a successful native mutation. The saved phase is reconciled on the next tick.
            return 'game_unconfirmed';
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(?, ?)', $lock);
        }
    }

    /** Resolves the NPC's single placed actor and snapshots its authored marker candidates. */
    private function start(array $scope, int $characterId, int $scheduleId, int $revision): string
    {
        $schedules = new NpcScheduleDAO($this->connection);
        $markers = $schedules->markerCandidates($scope['playthrough_id'], $characterId, $scheduleId, $revision);
        if ($markers === [] && !($scope['automatic'] ?? false)) {
            return 'no_marker_candidate';
        }
        $actors = $this->connection->fetchAllAssociative(
            "SELECT plugin, refid FROM core_npc_actor WHERE character_id = ? AND plugin <> '' "
            . "AND refid ~ '^00[0-9A-Fa-f]{6}$' ORDER BY plugin, refid LIMIT 2",
            [$characterId]
        );
        if (count($actors) !== 1 && !($scope['automatic'] ?? false)) {
            return 'ambiguous_actor';
        }
        $occurrences = new NpcScheduleOccurrenceDAO($this->connection);
        $claim = $occurrences->claim($scope['playthrough_id'], $characterId, $scheduleId, $revision,
            $scope['gamets'], WorldManager::startOffset(), $scope['session_id']);
        if ($claim['outcome'] !== NpcScheduleOccurrenceDAO::ACCEPTED) {
            return $claim['reason'];
        }
        $occurrence = $claim['occurrence'];
        if ($occurrence['state'] === NpcScheduleOccurrenceDAO::STATE_DISPATCHED) {
            return 'dispatch_without_execution';
        }
        if ($markers === [] || count($actors) !== 1) {
            // A blocked window must still expire and be visible, without sending any native operation.
            $reason = $markers === [] ? 'no_marker_candidate' : 'ambiguous_actor';
            $this->save($scope, ['phase' => 'blocked', 'occurrence' => $occurrence, 'reason' => $reason]);
            return $reason;
        }
        $execution = [
            'phase' => 'travel_pending',
            'scheduled' => $scope['automatic'] ?? false,
            'requested_at' => $scope['gamets'],
            'occurrence' => $occurrence,
            'actor' => $actors[0],
            'markers' => $markers,
            'candidate' => 0,
        ];
        $this->save($scope, $execution);
        return $this->advance($scope, $execution);
    }

    /**
     * Rechecks the exact authored revision and reconciles the saved operation before sending any new apply.
     * Every phase-changing call uses a persisted token so a restarted worker can check the same request.
     */
    private function advance(array $scope, array $run): string
    {
        $o = $run['occurrence'];
        $phase = $run['phase'];
        $travel = ($run['scheduled'] ?? false) || str_starts_with($phase, 'travel');
        $args = [$scope['playthrough_id'], $scope['session_id'], $scope['witness'], $o['token'] . ($travel ? ':travel' : ':stay')];
        $controlArgs = [...$args, self::TIMEOUT_MS];
        $dao = new NpcScheduleDAO($this->connection);
        $use = $dao->checkUse($scope['playthrough_id'], $o['character_id'], $o['schedule_id'], $o['revision']);
        $actorStillLinked = $this->connection->fetchOne(
            'SELECT 1 FROM core_npc_actor WHERE character_id = ? AND plugin = ? AND refid = ?',
            [$o['character_id'], $run['actor']['plugin'], $run['actor']['refid']]
        ) !== false;
        if (!$use['usable'] || !$actorStillLinked) {
            $this->broker->release(...$controlArgs);
            $this->forget($scope['playthrough_id'], $o['character_id']);
            return $use['reason'] ?? 'actor_changed';
        }
        if ($run['scheduled'] ?? false) {
            return $this->followSchedule($scope, $run, $controlArgs, $use['schedule']);
        }
        if ($phase === 'travel_release') {
            $this->broker->release(...$controlArgs);
            if ($o['kind'] === 'visit') {
                return $this->finish($scope, $run, false);
            }
            $run['phase'] = 'stay_pending';
            $this->save($scope, $run);
            $next = $this->broker->clock($scope['playthrough_id'], $scope['session_id'], self::TIMEOUT_MS);
            return $this->advance($next, $run);
        }

        $marker = $run['markers'][$run['candidate']];
        $marker = ['plugin' => $marker['plugin'], 'refid' => $marker['refid']];
        try {
            $status = $this->broker->status(...$controlArgs);
        } catch (GameCallFailedException $error) {
            if ($error->errorCode === 'slot_changed') {
                $this->broker->release(...$controlArgs);
                $this->forget($scope['playthrough_id'], $o['character_id']);
                return 'native_slot_changed';
            }
            if ($error->errorCode !== 'not_held') {
                throw $error;
            }
            $status = null;
        }

        if (!$travel && ($status['state'] ?? null) === 'stayed' && ($status['stay_complete'] ?? null) === true) {
            return $scope['gamets'] >= $o['ends_at'] ? $this->finish($scope, $run, true) : 'stay_terminal_pending_clock';
        }
        if ($scope['gamets'] >= $o['ends_at']) {
            $released = $this->broker->release(...$controlArgs);
            if (!$travel && ($released['state'] ?? null) === 'stayed' && ($released['stay_complete'] ?? null) === true) {
                return $this->finish($scope, $run, true);
            }
            $this->forget($scope['playthrough_id'], $o['character_id']);
            return 'window_ended';
        }
        if ($status !== null && isset($status['disposition'])) {
            $this->forget($scope['playthrough_id'], $o['character_id']);
            return 'native_ended';
        }

        if ($phase === 'travel_no_marker') {
            return 'no_eligible_marker';
        }
        if ($status === null) {
            if ($phase !== 'travel_pending' && $phase !== 'stay_pending') {
                $this->forget($scope['playthrough_id'], $o['character_id']);
                return 'operation_lost';
            }
            if (!$travel && ($scope['gamets'] < $o['arrives_at']
                || $scope['gamets'] - $o['arrives_at'] > self::FIRST_STAY_SAMPLE_GAMETS)) {
                $this->forget($scope['playthrough_id'], $o['character_id']);
                return 'stay_start_missed';
            }
            $current = $dao->markerCandidates($scope['playthrough_id'], $o['character_id'], $o['schedule_id'], $o['revision']);
            if (!in_array($marker, $current, true)) {
                $this->forget($scope['playthrough_id'], $o['character_id']);
                return 'marker_changed';
            }
            try {
                $status = $this->broker->apply(...[
                    ...$args, $run['actor'], $marker, $travel ? 'travel' : 'stay',
                    $travel ? null : $o['ends_at'], $scope['gamets'], self::TIMEOUT_MS,
                ]);
            } catch (GameCallFailedException $error) {
                if ($travel && in_array($error->errorCode, ['target_not_found', 'target_unavailable'], true)) {
                    if (isset($run['markers'][$run['candidate'] + 1])) {
                        ++$run['candidate'];
                        $this->save($scope, $run);
                        return 'try_next_marker';
                    }
                    $run['phase'] = 'travel_no_marker';
                    $this->save($scope, $run);
                    return 'no_eligible_marker';
                }
                throw $error;
            }
            if (($status['token_retired'] ?? false) === true) {
                // An uncertain apply may have finished before the worker could read its reply.
                if (!$travel && ($status['state'] ?? null) === 'stayed' && ($status['stay_complete'] ?? null) === true) {
                    return $scope['gamets'] >= $o['ends_at'] ? $this->finish($scope, $run, true) : 'stay_terminal_pending_clock';
                }
                $this->forget($scope['playthrough_id'], $o['character_id']);
                return 'native_ended';
            }
        }

        try {
            $this->checkReceipt($status, $run, $marker, $travel);
        } catch (GameRpcException) {
            $this->broker->release(...$controlArgs);
            $this->forget($scope['playthrough_id'], $o['character_id']);
            return 'native_receipt_mismatch';
        }
        if ($phase === 'travel_pending') {
            $occurrences = new NpcScheduleOccurrenceDAO($this->connection);
            $dispatch = $occurrences->recordNativeDispatch($scope['playthrough_id'], $o['character_id'], $o['token'],
                $scope['session_id'], $o['revision'], $scope['gamets']);
            if ($dispatch['outcome'] !== NpcScheduleOccurrenceDAO::ACCEPTED) {
                $this->broker->release(...$controlArgs);
                $this->forget($scope['playthrough_id'], $o['character_id']);
                return $dispatch['reason'];
            }
        }
        $run['actor_rid'] = $status['actor_rid'];
        $run['target_rid'] = $status['target_rid'];
        $run['phase'] = $travel ? 'travel_active' : 'stay_active';
        if ($travel && ($status['state'] ?? null) === 'arrived' && ($status['actor_loaded'] ?? null) === true
            && ($status['within_radius'] ?? null) === true && ($status['package_observed'] ?? null) === true
            && ($o['kind'] === 'visit' || $scope['gamets'] >= $o['arrives_at'])) {
            $run['observed_arrival'] = $scope['gamets'];
            $run['phase'] = 'travel_release';
        }
        $this->save($scope, $run);
        return $run['phase'] === 'travel_release' ? $this->advance($scope, $run) : $run['phase'];
    }

    /**
     * Reconcile one game-owned window. An unanswered apply is retried only after status says not held.
     * $schedule is the revision checkUse() just read; for a meeting with the player it also records what this run saw.
     */
    private function followSchedule(array $scope, array $run, array $args, array $schedule): string {
        $o = $run['occurrence'];
        $id = $o['character_id'];
        $playthrough = $scope['playthrough_id'];
        $marker = $run['markers'][$run['candidate']];
        $marker = ['plugin' => $marker['plugin'], 'refid' => $marker['refid']];
        $pending = $run['phase'] === 'travel_pending';
        $now = $scope['gamets'];
        $occurrences = new NpcScheduleOccurrenceDAO($this->connection);
        if ($now < $run['requested_at']) {
            $this->broker->release(...$args);
            $occurrences->interrupt($playthrough, $id, $scope['session_id'], $o['token'], $now);
            return 'rewound';
        }
        // Every marker was refused: nothing is sent again, and the window simply runs out.
        if ($run['phase'] === 'travel_no_marker') {
            if ($now >= $o['ends_at']) {
                $occurrences->interrupt($playthrough, $id, $scope['session_id'], $o['token'], $now);
                return 'window_ended';
            }
            return 'no_eligible_marker';
        }
        try {
            $reply = $this->broker->status(...$args);
        } catch (GameCallFailedException $error) {
            if ($error->errorCode !== 'not_held') {
                throw $error;
            }
            if (!$pending || $now >= $o['ends_at']) {
                // Seen holding the Stay outranks an earlier refused off-screen arrival: the NPC got there after all.
                if (isset($run['stay_seen'])) {
                    $this->meetingOutcome($scope, $schedule, ScheduleOutcome::HINT_STAYED, $run['stay_seen']);
                } elseif (!empty($run['reach_refused']) && $now >= $o['ends_at']) {
                    $this->meetingOutcome($scope, $schedule, ScheduleOutcome::HINT_UNREACHABLE);
                }
                // A refused off-screen arrival is kept too, so a meetup closed later does not blame this NPC.
                $occurrences->interrupt($playthrough, $id, $scope['session_id'], $o['token'], $now, $run['stay_seen'] ?? null,
                    null, empty($run['reach_refused']) ? null : $now);
                return 'operation_lost';
            }
            $current = (new NpcScheduleDAO($this->connection))->markerCandidates($playthrough, $id, $o['schedule_id'], $o['revision']);
            if (!in_array($marker, $current, true)) {
                $this->forget($playthrough, $id);
                return 'marker_changed';
            }
            try {
                $reply = $this->broker->schedule($scope, $args[3], $run['actor'], $marker, $o, self::TIMEOUT_MS);
            } catch (GameCallFailedException $refusal) {
                // Only explicit target refusals allow a different marker under this token.
                if (in_array($refusal->errorCode, ['target_not_found', 'target_unavailable'], true)) {
                    if (isset($run['markers'][$run['candidate'] + 1])) {
                        ++$run['candidate'];
                        $this->save($scope, $run);
                        return 'try_next_marker';
                    }
                    $run['phase'] = 'travel_no_marker';
                    $this->save($scope, $run);
                    return 'no_eligible_marker';
                }
                if ($refusal->errorCode === 'player_teammate') {
                    // A follower who agreed to meet the player is with the player already.
                    $this->meetingOutcome($scope, $schedule, ScheduleOutcome::HINT_FOLLOWER);
                }
                if (($run['reason'] ?? null) !== $refusal->errorCode) {
                    $run['reason'] = $refusal->errorCode;
                    $this->save($scope, $run);
                }
                return $refusal->errorCode;
            }
        }

        $terminal = isset($reply['disposition']);
        $stay = $o['kind'] === 'stay';
        $actor = $reply['actor_rid'] ?? null;
        $target = $reply['target_rid'] ?? null;
        if (!self::matchesLocalId($actor, $run['actor']['refid']) || !self::matchesLocalId($target, $marker['refid'])
            || $actor !== ($run['actor_rid'] ?? $actor) || $target !== ($run['target_rid'] ?? $target)
            || (!$terminal && (($reply['until_gamets'] ?? null) !== $o['ends_at']
                || !in_array($reply['mode'] ?? null, $stay ? ['travel', 'stay'] : ['travel'], true)))) {
            $this->broker->release(...$args);
            $occurrences->interrupt($playthrough, $id, $scope['session_id'], $o['token'], $now);
            return 'native_receipt_mismatch';
        }
        if ($pending) {
            // A lost reply can be recovered after arrival. Use the saved send time, never the later polling time.
            $dispatch = $occurrences->recordNativeDispatch(
                $playthrough, $id, $o['token'], $scope['session_id'], $o['revision'], $run['requested_at']
            );
            if ($dispatch['outcome'] !== NpcScheduleOccurrenceDAO::ACCEPTED) {
                $this->broker->release(...$args);
                $this->forget($playthrough, $id);
                return $dispatch['reason'];
            }
        }
        if ($terminal) {
            $sample = $reply['observed_arrival'] ?? null;
            $proved = $stay ? ($reply['state'] === 'stayed' && ($reply['stay_complete'] ?? false) === true)
                : $reply['state'] === 'arrived';
            if ($proved && is_int($sample) && $sample >= $run['requested_at'] && $sample < $o['ends_at']
                && (!$stay || $sample >= $o['arrives_at'])) {
                if ($sample > $now || ($stay && $now < $o['ends_at'])) {
                    return 'terminal_pending_clock';
                }
                $run['observed_arrival'] = $sample;
                return $this->finish($scope, $run, $stay);
            }
            $follower = ($reply['reason'] ?? null) === 'player_follower';
            if ($follower) {
                $this->meetingOutcome($scope, $schedule, ScheduleOutcome::HINT_FOLLOWER);
            } elseif (isset($run['stay_seen'])) {
                $this->meetingOutcome($scope, $schedule, ScheduleOutcome::HINT_STAYED, $run['stay_seen']);
            } elseif (!empty($run['reach_refused']) && $now >= $o['ends_at']) {
                $this->meetingOutcome($scope, $schedule, ScheduleOutcome::HINT_UNREACHABLE);
            }
            // Kept on the occurrence, so closeDue() can still decide from it when this hint came too early to.
            $occurrences->interrupt($playthrough, $id, $scope['session_id'], $o['token'], $now,
                $run['stay_seen'] ?? null, $follower ? $now : null, empty($run['reach_refused']) ? null : $now);
            return 'native_ended';
        }
        $next = $run;
        unset($next['reason']);
        $next['actor_rid'] = $actor;
        $next['target_rid'] = $target;
        $next['phase'] = $reply['mode'] === 'stay' ? 'stay_active' : 'travel_active';
        $next['present'] = ($reply['package_observed'] ?? false) && ($reply['within_radius'] ?? false);
        // When the NPC was first seen holding the Stay at its marker: only from then does the player's location count.
        if ($reply['mode'] === 'stay' && $next['present'] && !isset($run['stay_seen'])) {
            $next['stay_seen'] = $now;
        }
        // A meeting is met once the waiting NPC is loaded at its marker, so near the player, and the player is inside a
        // game place (one way up its parents). A curated or player place has no location events, so loaded there counts,
        // and so it does while the player's place is unknown: a load into the place sends no location until they move.
        if (($schedule['meeting'] ?? null) === NpcScheduleDAO::MEETING_PLAYER && $schedule['meeting_outcome'] === null && $reply['mode'] === 'stay'
            && $next['present'] && ($reply['actor_loaded'] ?? false) === true && $now >= $o['arrives_at'] && $now < $o['ends_at']) {
            $game = str_starts_with($schedule['destination_key'], 'game:');
            $player = $game ? ContextEvent::findLocationIdAt($playthrough, $now, PHP_INT_MAX) : null;
            if (!$game || $player === null || Location::isWithin($player, $o['destination_location_id'])) {
                $this->meetingOutcome($scope, $schedule, ScheduleOutcome::HINT_SEEN);
            }
        }
        // Nobody sees a distant NPC arrive. Once its whole walk has passed, counted from a late start too, the game
        // moves it to the marker off-screen as Background Life does. It refuses while either is near the player.
        $walk = $o['arrives_at'] - $o['travel_starts_at'];
        // A refusal (the player is near, combat) is asked again only after ARRIVE_RETRY_GAMETS.
        if ($next['phase'] === 'travel_active' && ($reply['actor_loaded'] ?? true) === false && empty($run['offscreen_unsupported'])
            && $now >= max($o['arrives_at'], $run['requested_at'] + $walk, $run['arrive_retry_at'] ?? 0)) {
            unset($next['reach_refused']);
            try {
                $this->broker->arrive(...$args);
            } catch (GameCallFailedException $refusal) {
                if (in_array($refusal->errorCode, ['unknown_method', 'unsupported_runtime'], true)) {
                    $next['offscreen_unsupported'] = true;
                } else {
                    $next['arrive_retry_at'] = $now + self::ARRIVE_RETRY_GAMETS;
                }
                // The player waits at the place, so the game will not move the distant NPC there: not the NPC's fault.
                if ($refusal->errorCode === 'target_loaded') {
                    $next['reach_refused'] = true;
                }
            }
        }
        if ($next !== $run) {
            $this->save($scope, $next);
        }
        return $next['phase'];
    }

    /** Records a player meeting's outcome from what this run saw; a failure is logged and never stops the run. */
    private function meetingOutcome(array $scope, array $schedule, string $hint, ?int $stayedAt = null): void
    {
        if (($schedule['meeting'] ?? null) !== NpcScheduleDAO::MEETING_PLAYER || $schedule['meeting_outcome'] !== null) {
            return;
        }
        try {
            ScheduleOutcome::close($scope['playthrough_id'], $scope['session_id'], $schedule, $scope['gamets'], $hint, $stayedAt);
        } catch (Throwable $exception) {
            SoftFailure::log('ScheduleWorker', 'Recording a meeting with the player', $exception);
        }
    }

    /** Rejects a reply about any other actor, marker, mode or Stay deadline. */
    private function checkReceipt(array $status, array $run, array $marker, bool $travel): void
    {
        $actorRid = $status['actor_rid'] ?? null;
        $targetRid = $status['target_rid'] ?? null;
        if (!self::matchesLocalId($actorRid, $run['actor']['refid'])
            || !self::matchesLocalId($targetRid, $marker['refid'])
            || $actorRid !== ($run['actor_rid'] ?? $actorRid)
            || $targetRid !== ($run['target_rid'] ?? $targetRid)
            || ($status['mode'] ?? null) !== ($travel ? 'travel' : 'stay')
            || ($status['until_gamets'] ?? null) !== ($travel ? null : $run['occurrence']['ends_at'])) {
            throw new GameRpcException('The game reported a different schedule actor, marker, mode or deadline.');
        }
    }

    /** Deduces the local ID from the native full ID for regular and light plugins. */
    public static function matchesLocalId(mixed $rid, string $local): bool
    {
        if (!is_string($rid) || preg_match('/\A[0-9A-F]{8}\z/', $rid) !== 1 || str_starts_with($rid, 'FF')) {
            return false;
        }
        $width = str_starts_with($rid, 'FE') ? 3 : 6;
        return hexdec(substr($rid, -$width)) === hexdec($local);
    }

    /** Publishes only native evidence under the occurrence DAO's current-load fence. */
    private function finish(array $scope, array $run, bool $stay): string
    {
        $o = $run['occurrence'];
        $occurrences = new NpcScheduleOccurrenceDAO($this->connection);
        $sample = $run['observed_arrival'];
        $settled = $stay
            ? $occurrences->recordNativeStay($scope['playthrough_id'], $o['character_id'], $o['token'],
                $scope['session_id'], $o['revision'], $sample, $scope['gamets'])
            : $occurrences->recordNativeArrival($scope['playthrough_id'], $o['character_id'], $o['token'],
                $scope['session_id'], $o['revision'], $sample, $sample);
        $this->forget($scope['playthrough_id'], $o['character_id']);
        return $settled['outcome'] === NpcScheduleOccurrenceDAO::ACCEPTED
            ? ($stay ? 'stayed' : 'arrived') : $settled['reason'];
    }

    /** Writes the phase before a potentially ambiguous native operation. */
    private function save(array $scope, array $run): void
    {
        $this->connection->executeStatement(
            'INSERT INTO core_npc_schedule_execution (playthrough_id, session_id, execution) VALUES (?, ?, ?) '
            . 'ON CONFLICT (playthrough_id, character_id) DO UPDATE SET session_id = EXCLUDED.session_id, execution = EXCLUDED.execution',
            [$scope['playthrough_id'], $scope['session_id'], json_encode($run, JSON_THROW_ON_ERROR)]
        );
    }

    /** Removes settled or invalidated authority without changing the authored definition. */
    private function forget(string $playthroughId, int $characterId): void
    {
        $this->connection->executeStatement('DELETE FROM core_npc_schedule_execution WHERE playthrough_id = ? AND character_id = ?', [$playthroughId, $characterId]);
    }
}
