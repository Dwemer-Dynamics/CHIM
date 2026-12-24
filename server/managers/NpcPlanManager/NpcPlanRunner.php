<?php

/**
 * Moves one NPC plan forward from what the game reports, one step at a time.
 *
 * travel and stay use the NPC schedule slot (schedule.task.*) exactly as a destination task does: the token is
 * written to the plan before the call is sent, the schedule worker's advisory lock is shared, and a daily
 * schedule occurrence that holds the NPC is released and interrupted, so the plan wins. follow_player, approach
 * and give use the game's own plan calls (npc_plan.step.*). say voices a line with plugin.say, or with mode
 * "improvise" asks for a short turn in the NPC's own words. wait only watches the game clock.
 *
 * A step that fails, times out or is refused applies its on_fail: retry (after RETRY_DELAY_MINUTES of game time,
 * up to its retries, then skip), skip or abort. A player follower ends the whole plan (player_teammate). A new load
 * drops the held task; a load from before the plan was made marks it rewound, and a later load restarts the first
 * step finished after the loaded time. Nothing is simulated for an NPC the game does not have loaded.
 *
 * A fixed say voices its line inside advance(), so a slow voice service holds the shared schedule lock that long;
 * schedules and destination tasks answer busy meanwhile and run again on their next tick.
 */
declare(strict_types=1);

namespace Chim\Managers\NpcPlanManager;

use Chim\Core\DbManager\Dao\NpcScheduleOccurrenceDAO;
use Chim\Core\DbManager\Dao\PluginGameDAO;
use Chim\Lib\Logger;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\PluginManager\Api\GameNotConnectedException;
use Chim\Managers\PluginManager\Api\GameService;
use Chim\Managers\PluginManager\CoreEvents;
use Chim\Managers\ScheduleManager\ScheduleWorker;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Throwable;

final class NpcPlanRunner
{
    // The id say and improvise pushes are stored under. No plugin is installed with it.
    public const PLUGIN_ID = 'chim-npc-plan';
    public const APPLY_METHOD = 'npc_plan.step.apply';
    public const STATUS_METHOD = 'npc_plan.step.status';
    public const RELEASE_METHOD = 'npc_plan.step.release';
    private const TIMEOUT_MS = 2000;
    // Game minutes a retried step waits, so combat or a busy slot can end first.
    private const RETRY_DELAY_MINUTES = 10;
    // How long after a Stay's end time the game may still report it, as the schedule worker allows.
    private const STAY_GRACE_GAMETS = 2000;
    // Spoken words per second when a fixed line is timed, and the longest an improvised line may take.
    private const WORDS_PER_SECOND = 2.5;
    private const TURN_LIMIT_SECONDS = 120;
    private const IMPROVISE_WORDS = 40;
    // Refusals that can never pass for this NPC: the whole plan ends.
    private const PLAN_REFUSALS = ['player_teammate'];
    private const CLIENT_STEPS = ['follow_player', 'approach', 'give'];
    // The most step changes one advance() makes, so a run of instant steps cannot hold the lock for long.
    private const MAX_TRANSITIONS = 4;

    /** The game calls, the store and the speech service a plan uses. */
    public function __construct(
        private readonly Connection $connection,
        private readonly ScheduleBroker $broker,
        private readonly GameRpcClient $game,
        private readonly NpcPlanStore $store,
        private readonly GameService $speech,
    ) {
    }

    /**
     * Advances one plan against one clock reading ($scope from ScheduleBroker::clock) and returns what happened.
     * Shares the schedule worker's advisory lock and holds no transaction during a game call.
     *
     * @param array{playthrough_id: string, session_id: string, gamets: int, witness: string} $scope
     */
    public function advance(string $planId, array $scope): string
    {
        // A script row runs in the script interpreter, under its own lock; its travel and stay steps share this one.
        if ($this->connection->fetchOne('SELECT kind FROM core_npc_plan WHERE plan_id = ?', [$planId]) === NpcPlanStore::SCRIPT) {
            return (new NpcScriptInterpreter($this->connection, $this->game, $this->store, $this))->advance($planId, $scope);
        }
        $lock = [ScheduleWorker::LOCK_NAMESPACE, ScheduleWorker::LOCK_SCHEDULE];
        if (!$this->connection->convertToPHPValue($this->connection->fetchOne('SELECT pg_try_advisory_lock(?, ?)', $lock), 'boolean')) {
            return 'busy';
        }
        try {
            $plan = $this->store->find($planId);
            if ($plan === null || $plan['playthrough_id'] !== $scope['playthrough_id']) {
                return 'gone';
            }
            if ($plan['release'] !== null && ($plan['status'] !== NpcPlanStore::ACTIVE || $plan['release']['session_id'] !== $scope['session_id'])) {
                // A finished or cancelled plan lets its task go; a task of another load was dropped by that load.
                $held = $plan['release'];
                if ($held['session_id'] === $scope['session_id']) {
                    $this->sendRelease($held, $scope);
                }
                $this->store->clearRelease($planId, $held);
                $plan['release'] = null;
                if ($plan['status'] !== NpcPlanStore::ACTIVE) {
                    return 'released';
                }
            }
            if ($plan['status'] !== NpcPlanStore::ACTIVE) {
                return 'ended';
            }
            if ($plan['session_id'] === null) {
                $plan['session_id'] = $scope['session_id'];
                // Keep the time the plan was made; only a plan made without a game clock takes this reading.
                if ($plan['created_gamets'] <= 0) {
                    $plan['created_gamets'] = $scope['gamets'];
                }
            } elseif ($plan['session_id'] !== $scope['session_id']) {
                $this->rewind($plan, $scope);
                if ($plan['status'] !== NpcPlanStore::ACTIVE) {
                    if (!$this->store->save($plan)) {
                        return 'plan_changed';
                    }
                    CoreEvents::planFinished($plan);

                    return $plan['status'];
                }
            }
            $result = 'running';
            for ($transition = 0; $transition < self::MAX_TRANSITIONS && $plan['status'] === NpcPlanStore::ACTIVE; $transition++) {
                $cursor = $plan['cursor'];
                $result = $this->runStep($plan, $scope);
                if ($result === 'plan_changed' || $plan['cursor'] === $cursor || $plan['status'] !== NpcPlanStore::ACTIVE) {
                    break;
                }
            }
            if ($result !== 'plan_changed' && !$this->store->save($plan)) {
                return 'plan_changed';
            }
            if ($plan['status'] !== NpcPlanStore::ACTIVE) {
                Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_ended plan={$planId} status={$plan['status']} reason=" . ($plan['reason'] ?? '-'));
                CoreEvents::planFinished($plan);
            }

            return $result;
        } catch (GameCallFailedException $error) {
            return 'game_' . $error->errorCode;
        } catch (GameRpcException) {
            // A lost reply can follow a game change. The token stays on the plan and is checked on the next run.
            return 'game_unconfirmed';
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(?, ?)', $lock);
        }
    }

    /**
     * Lets the game task of a cancelled plan go now, when the game answers; otherwise the worker does it later.
     */
    public function releaseNow(string $planId, array $scope): bool
    {
        $lock = [ScheduleWorker::LOCK_NAMESPACE, ScheduleWorker::LOCK_SCHEDULE];
        if (!$this->connection->convertToPHPValue($this->connection->fetchOne('SELECT pg_try_advisory_lock(?, ?)', $lock), 'boolean')) {
            return false;
        }
        try {
            $plan = $this->store->find($planId);
            if ($plan === null || $plan['release'] === null || $plan['release']['session_id'] !== $scope['session_id']) {
                return false;
            }
            $this->sendRelease($plan['release'], $scope);
            $this->store->clearRelease($planId, $plan['release']);

            return true;
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(?, ?)', $lock);
        }
    }

    /**
     * After another load: a load from before the plan was made rewinds it; otherwise the first step finished
     * after the loaded time runs again, and so does every later one.
     *
     * @param array<string, mixed> $plan
     */
    private function rewind(array &$plan, array $scope): void
    {
        $plan['release'] = null;
        $plan['session_id'] = $scope['session_id'];
        if ($scope['gamets'] < $plan['created_gamets']) {
            $plan['status'] = 'rewound';
            $plan['reason'] = 'loaded_before_plan';

            return;
        }
        $restart = $plan['cursor'];
        foreach ($plan['steps'] as $index => $step) {
            if ($step['completed_gamets'] !== null && $step['completed_gamets'] > $scope['gamets']) {
                $restart = $index;
                break;
            }
        }
        foreach ($plan['steps'] as $index => $step) {
            if ($index >= $restart) {
                $plan['steps'][$index] = self::fresh($step);
            }
        }
        $plan['cursor'] = $restart;
        Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_rewound plan={$plan['plan_id']} cursor={$restart} gamets={$scope['gamets']}");
    }

    /**
     * Starts or checks the current step and settles its outcome. Returns the step's state for the log.
     *
     * @param array<string, mixed> $plan
     */
    private function runStep(array &$plan, array $scope): string
    {
        if (!isset($plan['steps'][$plan['cursor']])) {
            $plan['status'] = 'completed';
            $plan['reason'] = null;

            return 'completed';
        }
        $step = &$plan['steps'][$plan['cursor']];
        $now = $scope['gamets'];
        if ($step['state'] === 'pending') {
            if (($step['not_before_gamets'] ?? 0) > $now) {
                return 'retry_waiting';
            }
            // A retry starts over: a new turn, the full marker list and new end times.
            self::startStep($step, "plan:{$plan['plan_id']}:{$plan['cursor']}", $now);
            Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_step_started plan={$plan['plan_id']} step={$plan['cursor']} type={$step['type']} attempt={$step['attempt']}");
        }
        [$outcome, $reason] = $this->runLeaf($plan['plan_id'], $plan['character_id'], $plan['release'], $step, $scope,
            function () use (&$plan): bool {
                return $this->persist($plan);
            });
        if ($outcome === 'plan_changed') {
            return 'plan_changed';
        }
        if ($outcome === 'running') {
            if (($step['reason'] ?? null) !== $reason) {
                $step['reason'] = $reason;
            }

            return $reason ?? 'running';
        }
        // The step is over: let its game task go before the next step can take the NPC.
        if ($plan['release'] !== null) {
            $this->sendRelease($plan['release'], $scope);
            $plan['release'] = null;
        }
        $index = $plan['cursor'];
        if ($outcome === 'done') {
            $step['state'] = 'completed';
            $step['reason'] = null;
            $step['completed_gamets'] = $now;
            $plan['cursor']++;
        } elseif ($outcome === 'plan_failed' || $step['on_fail'] === 'abort') {
            $step['state'] = 'failed';
            $step['reason'] = $reason;
            $plan['status'] = 'failed';
            $plan['reason'] = 'step ' . ($index + 1) . ": {$reason}";
        } elseif ($step['on_fail'] === 'retry' && $step['attempt'] <= $step['retries']) {
            $step['state'] = 'pending';
            $step['reason'] = $reason;
            $step['not_before_gamets'] = $now + NpcPlanValidator::gametsOf(self::RETRY_DELAY_MINUTES);
        } else {
            $step['state'] = 'skipped';
            $step['reason'] = $reason;
            $step['completed_gamets'] = $now;
            $plan['cursor']++;
        }
        Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_step_{$outcome} plan={$plan['plan_id']} step={$index} state={$step['state']} reason=" . ($reason ?? '-'));
        if ($plan['status'] === NpcPlanStore::ACTIVE && !isset($plan['steps'][$plan['cursor']])) {
            $plan['status'] = 'completed';
        }

        return $step['state'];
    }

    /**
     * Starts a pending step over: a new attempt, token ($prefix plus the attempt), end time, marker list and turn.
     * Plans and NPC scripts start their travel, stay, wait, say, approach, give and follow_player steps the same way.
     *
     * @param array<string, mixed> $step
     */
    public static function startStep(array &$step, string $prefix, int $now): void
    {
        $step = ['attempt' => $step['attempt']] + self::fresh($step);
        $step['state'] = 'active';
        $step['attempt']++;
        $step['started_gamets'] = $now;
        $step['deadline_gamets'] = $step['timeout_minutes'] === null ? null : $now + NpcPlanValidator::gametsOf($step['timeout_minutes']);
        $step['token'] = "{$prefix}:{$step['attempt']}";
        $step['dispatched'] = false;
        $step['phase'] = $step['type'] === 'stay' ? 'travel' : $step['type'];
    }

    /**
     * Runs one started step for one NPC and answers [outcome, reason]: running, done, failed, plan_failed (a refusal
     * that ends the whole plan or script) or plan_changed (the owner's row moved meanwhile). $owner names the plan or
     * script in the log. $release is where the game task the step holds is written; $persist saves the owner before a
     * game call that may change the game, so a lost reply still knows its token. Plans and NPC scripts both use it.
     * A script's approach or follow_player step may name its actor as {plugin, refid} instead, such as an NPC it placed.
     *
     * @param array<string, mixed>|null $release
     * @param array<string, mixed> $step
     * @param array{plugin: string, refid: string}|null $actor
     * @return array{0: string, 1: ?string}
     */
    public function runLeaf(string $owner, int $characterId, ?array &$release, array &$step, array $scope, callable $persist, ?array $actor = null): array
    {
        try {
            [$outcome, $reason] = match ($step['type']) {
                'travel', 'stay' => $this->scheduleStep($owner, $characterId, $release, $step, $scope, $persist),
                'wait' => $this->waitStep($step, $scope['gamets']),
                'say' => $this->sayStep($owner, $characterId, $step),
                default => $this->clientStep($owner, $characterId, $release, $step, $scope, $persist, $actor),
            };
        } catch (GameCallFailedException $error) {
            [$outcome, $reason] = ['failed', $error->errorCode];
        }
        if ($outcome === 'running' && $step['deadline_gamets'] !== null && $scope['gamets'] >= $step['deadline_gamets']) {
            [$outcome, $reason] = ['failed', 'timeout'];
        }

        return [$outcome, $reason];
    }

    /**
     * Lets one held game task of an NPC script go, as a plan's is let go (sendRelease).
     *
     * @param array{kind: string, token: string, session_id: string} $held
     */
    public function release(array $held, array $scope): void
    {
        $this->sendRelease($held, $scope);
    }

    /**
     * travel, and stay (its travel phase, then a timed Stay at the same marker), on the schedule slot.
     *
     * @param array<string, mixed>|null $release
     * @param array<string, mixed> $step
     * @return array{0: string, 1: ?string}
     */
    private function scheduleStep(string $owner, int $characterId, ?array &$release, array &$step, array $scope, callable $persist): array
    {
        $now = $scope['gamets'];
        $control = [$scope['playthrough_id'], $scope['session_id'], $scope['witness'], $step['token']];
        if (!$step['dispatched']) {
            if ($step['phase'] === 'travel' && !isset($step['markers'])) {
                $step['markers'] = $this->markers($step['place'], $scope['playthrough_id']);
                $step['candidate'] = 0;
            }
            if ($step['markers'] === []) {
                return ['failed', 'no_marker_candidate'];
            }
            if ($this->connection->fetchOne(
                "SELECT 1 FROM core_npc_task_destination_run WHERE playthrough_id = ? AND session_id = ? AND (run->>'character_id')::int = ?",
                [$scope['playthrough_id'], $scope['session_id'], $characterId]
            ) !== false) {
                return ['running', 'destination_task_pending'];
            }
            $schedule = $this->takeOverSchedule($characterId, $scope);
            if ($schedule !== null) {
                return ['running', $schedule];
            }
            $actor = $this->actor($characterId);
            if ($actor === null) {
                return ['failed', 'ambiguous_actor'];
            }
            $candidate = $step['markers'][$step['candidate']];
            $marker = ['plugin' => $candidate['plugin'], 'refid' => $candidate['refid']];
            $stay = $step['phase'] === 'stay';
            if ($stay) {
                // The Stay lasts its full minutes from when it is sent, even when a busy run delayed it after arrival.
                $step['until_gamets'] = $now + NpcPlanValidator::gametsOf($step['minutes']);
                $step['deadline_gamets'] = $step['until_gamets'] + NpcPlanValidator::gametsOf(self::RETRY_DELAY_MINUTES);
            }
            $release = ['kind' => 'schedule', 'token' => $step['token'], 'session_id' => $scope['session_id']];
            $step['dispatched'] = true;
            if (!$persist()) {
                return ['plan_changed', null];
            }
            try {
                $status = $this->broker->apply(...[...$control, $actor, $marker, $stay ? 'stay' : 'travel',
                    $stay ? $step['until_gamets'] : null, $now, self::TIMEOUT_MS]);
            } catch (GameCallFailedException $error) {
                $step['dispatched'] = false;
                if (!$stay && in_array($error->errorCode, ['target_not_found', 'target_unavailable'], true)) {
                    if (isset($step['markers'][$step['candidate'] + 1])) {
                        $step['candidate']++;

                        return ['running', 'try_next_marker'];
                    }

                    return ['failed', 'no_eligible_marker'];
                }

                return [in_array($error->errorCode, self::PLAN_REFUSALS, true) ? 'plan_failed' : 'failed', $error->errorCode];
            }
            Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_dispatched plan={$owner} token={$step['token']} mode=" . ($stay ? 'stay' : 'travel'));
            if (($status['token_retired'] ?? false) === true) {
                return ['failed', 'native_ended'];
            }
        } else {
            try {
                $status = $this->broker->status(...[...$control, self::TIMEOUT_MS]);
            } catch (GameCallFailedException $error) {
                return ['failed', $error->errorCode === 'not_held' ? 'operation_lost' : $error->errorCode];
            }
        }
        if (!ScheduleWorker::matchesLocalId($status['actor_rid'] ?? null, (string) ($this->actor($characterId)['refid'] ?? ''))) {
            return ['failed', 'native_receipt_mismatch'];
        }
        if ($step['phase'] === 'travel') {
            if (isset($status['disposition'])) {
                return ['failed', 'native_' . ($status['reason'] ?? $status['disposition'])];
            }
            if (($status['state'] ?? null) !== 'arrived' || ($status['actor_loaded'] ?? null) !== true
                || ($status['package_observed'] ?? null) !== true || ($status['within_radius'] ?? null) !== true) {
                return ['running', (string) ($status['state'] ?? 'travelling')];
            }
            if ($step['type'] === 'travel') {
                return ['done', null];
            }
            // Arrived: the Stay starts at the same marker under its own token, with its own end time.
            $this->sendRelease($release, $scope);
            $release = null;
            $step['phase'] = 'stay';
            $step['token'] .= ':stay';
            $step['dispatched'] = false;
            $step['markers'] = [$step['markers'][$step['candidate']]];
            $step['candidate'] = 0;
            $step['until_gamets'] = $now + NpcPlanValidator::gametsOf($step['minutes']);
            $step['deadline_gamets'] = $step['until_gamets'] + NpcPlanValidator::gametsOf(self::RETRY_DELAY_MINUTES);

            return ['running', 'arrived'];
        }
        if (($status['state'] ?? null) === 'stayed' && ($status['stay_complete'] ?? null) === true) {
            return $now >= $step['until_gamets'] ? ['done', null] : ['running', 'stay_pending_clock'];
        }
        if (isset($status['disposition'])) {
            return ['failed', ($status['disposition'] ?? null) === 'expired' ? 'stay_unobserved' : 'native_' . ($status['reason'] ?? $status['disposition'])];
        }
        if ($now >= $step['until_gamets'] + self::STAY_GRACE_GAMETS) {
            $released = $this->broker->release(...[...$control, self::TIMEOUT_MS]);
            $release = null;

            return ($released['stay_complete'] ?? false) === true ? ['done', null] : ['failed', 'stay_unobserved'];
        }

        return ['running', (string) ($status['state'] ?? 'staying')];
    }

    /**
     * wait: done once the game clock passed the step's end.
     *
     * @param array<string, mixed> $step
     * @return array{0: string, 1: ?string}
     */
    private function waitStep(array &$step, int $now): array
    {
        $step['until_gamets'] ??= $step['started_gamets'] + NpcPlanValidator::gametsOf($step['minutes']);

        return $now >= $step['until_gamets'] ? ['done', null] : ['running', 'waiting'];
    }

    /**
     * say: a fixed line, done once its words had time to be spoken; or an improvised short turn, done when the game says it was spoken.
     *
     * @param array<string, mixed> $step
     * @return array{0: string, 1: ?string}
     */
    private function sayStep(string $owner, int $characterId, array &$step): array
    {
        if ($step['mode'] === 'improvise') {
            if (!isset($step['turn_id'])) {
                try {
                    $step['turn_id'] = $this->speech->startTurn($characterId,
                        "Say one short line out loud, in character and in your own words, about this: {$step['text']}",
                        ['length' => GameService::SHORT, 'max_words' => self::IMPROVISE_WORDS]);
                } catch (InvalidArgumentException | GameRpcException | GameNotConnectedException) {
                    return ['failed', 'turn_not_started'];
                }
                $step['turn_until'] = time() + self::TURN_LIMIT_SECONDS;
                Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_turn plan={$owner} turn={$step['turn_id']}");

                return ['running', 'speaking'];
            }
            $status = PluginGameDAO::findRequest($step['turn_id'])['status'] ?? 'dropped';

            return match (true) {
                $status === 'succeeded' => ['done', null],
                in_array($status, ['skipped', 'failed', 'expired', 'dropped'], true) => ['failed', "turn_{$status}"],
                time() > $step['turn_until'] => ['failed', 'turn_timeout'],
                default => ['running', 'speaking'],
            };
        }
        if (!isset($step['speak_until'])) {
            try {
                $sent = $this->speech->say($characterId, $step['text']);
            } catch (Throwable $error) {
                Logger::log(Logger::WARN, 'NpcPlan', 'npc_plan_say_failed (' . $error::class . ')');
                $sent = false;
            }
            if (!$sent) {
                return ['failed', 'say_not_delivered'];
            }
            $words = count(preg_split('/\s+/u', trim($step['text'])) ?: []);
            $step['speak_until'] = time() + (int) ceil($words / self::WORDS_PER_SECOND) + 1;

            return ['running', 'speaking'];
        }

        return time() >= $step['speak_until'] ? ['done', null] : ['running', 'speaking'];
    }

    /**
     * follow_player, approach, give and a script's sit: the game runs them under the step's token and reports done or
     * failed. $actor, when given, is the NPC in place of the character's one placed actor. A step with target_ref (a
     * script's approach to an object, or sit) names its object by form instead of an actor by name.
     *
     * @param array<string, mixed>|null $release
     * @param array<string, mixed> $step
     * @param array{plugin: string, refid: string}|null $actor
     * @return array{0: string, 1: ?string}
     */
    private function clientStep(string $owner, int $characterId, ?array &$release, array &$step, array $scope, callable $persist, ?array $actor): array
    {
        $ids = ['playthrough_id' => $scope['playthrough_id'], 'session_id' => $scope['session_id'], 'operation_token' => $step['token']];
        if (!$step['dispatched']) {
            $actor ??= $this->actor($characterId);
            if ($actor === null) {
                return ['failed', 'ambiguous_actor'];
            }
            $fields = ['actor' => $actor, 'kind' => $step['type']];
            if (isset($step['target_ref'])) {
                $fields['target_ref'] = $step['target_ref'];
            } elseif ($step['type'] !== 'follow_player') {
                $fields['target_name'] = $step['actor_name'];
            }
            if ($step['type'] === 'give') {
                $fields += isset($step['note']) ? ['note' => $step['note']] : ['item' => ['name' => $step['item'], 'count' => $step['count']]];
            }
            $release = ['kind' => 'plan_rpc', 'token' => $step['token'], 'session_id' => $scope['session_id']];
            $step['dispatched'] = true;
            if (!$persist()) {
                return ['plan_changed', null];
            }
            try {
                $result = $this->game->call(self::APPLY_METHOD, $ids + $fields, self::TIMEOUT_MS);
            } catch (GameCallFailedException $error) {
                $step['dispatched'] = false;

                return [in_array($error->errorCode, self::PLAN_REFUSALS, true) ? 'plan_failed' : 'failed', $error->errorCode];
            }
            Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_dispatched plan={$owner} token={$step['token']} kind={$step['type']}");
        } else {
            try {
                $result = $this->game->call(self::STATUS_METHOD, $ids, self::TIMEOUT_MS);
            } catch (GameCallFailedException $error) {
                return ['failed', $error->errorCode === 'not_held' ? 'operation_lost' : $error->errorCode];
            }
        }
        if (($result['operation_token'] ?? null) !== $step['token']) {
            throw new GameRpcException('npc_plan.step answered for another token.');
        }

        return match ($result['state'] ?? null) {
            'done' => ['done', null],
            'failed' => [in_array($result['reason'] ?? null, self::PLAN_REFUSALS, true) ? 'plan_failed' : 'failed', (string) ($result['reason'] ?? 'failed')],
            default => ['running', is_string($result['state'] ?? null) ? $result['state'] : 'running'],
        };
    }

    /**
     * A daily schedule occurrence holding this NPC gives way to the plan: its token is released and the occurrence
     * interrupted. Returns null when the NPC is free, or why the plan must wait.
     */
    private function takeOverSchedule(int $characterId, array $scope): ?string
    {
        $stored = $this->connection->fetchOne(
            'SELECT execution FROM core_npc_schedule_execution WHERE playthrough_id = ? AND session_id = ? AND character_id = ?',
            [$scope['playthrough_id'], $scope['session_id'], $characterId]
        );
        $pending = $stored === false ? null : json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        if ($pending === null || ($pending['phase'] ?? null) === 'blocked') {
            return null;
        }
        if (!($pending['scheduled'] ?? false)) {
            return 'schedule_pending';
        }
        $token = $pending['occurrence']['token'];
        $release = $this->broker->release($scope['playthrough_id'], $scope['session_id'], $scope['witness'], $token . ':travel', self::TIMEOUT_MS);
        // Let the schedule worker record a finished occurrence before taking over.
        if (in_array($release['state'] ?? null, ['arrived', 'stayed'], true)) {
            return 'schedule_pending';
        }
        // Keep a meeting's stay_seen on the occurrence, so the meeting is still decided from when the NPC waited there.
        if (!(new NpcScheduleOccurrenceDAO($this->connection))->interrupt(
            $scope['playthrough_id'], $characterId, $scope['session_id'], $token, $scope['gamets'], $pending['stay_seen'] ?? null
        )) {
            return 'schedule_pending';
        }
        Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_schedule_interrupted character={$characterId} token={$token}");

        return null;
    }

    /**
     * Lets one held game task go. A slot the game already gave up, or a plan task it no longer knows, counts as let go.
     *
     * @param array{kind: string, token: string, session_id: string} $held
     */
    private function sendRelease(array $held, array $scope): void
    {
        try {
            if ($held['kind'] === 'schedule') {
                $this->broker->release($scope['playthrough_id'], $scope['session_id'], $scope['witness'], $held['token'], self::TIMEOUT_MS);
            } else {
                $this->game->call(self::RELEASE_METHOD, [
                    'playthrough_id' => $scope['playthrough_id'], 'session_id' => $scope['session_id'], 'operation_token' => $held['token'],
                ], self::TIMEOUT_MS);
            }
        } catch (GameCallFailedException $error) {
            Logger::log(Logger::INFO, 'NpcPlan', "npc_plan_release_refused token={$held['token']} code={$error->errorCode}");
        }
    }

    /**
     * The NPC's one placed actor, as the schedule slot and the plan calls name it, or null when there is not exactly one.
     *
     * @return array{plugin: string, refid: string}|null
     */
    private function actor(int $characterId): ?array
    {
        $actors = $this->connection->fetchAllAssociative(
            "SELECT plugin, refid FROM core_npc_actor WHERE character_id = ? AND plugin <> '' "
            . "AND refid ~ '^00[0-9A-Fa-f]{6}$' ORDER BY plugin, refid LIMIT 2", [$characterId]
        );

        return count($actors) === 1 ? ['plugin' => (string) $actors[0]['plugin'], 'refid' => (string) $actors[0]['refid']] : null;
    }

    /**
     * The markers the game may walk the NPC to, best first: inside a game location, or within a curated or player
     * place's radius. A game location's catalogue rows can name a marker of the place next door (a world marker
     * shared with the inn beside it), so its markers are ranked: its own centre (one no other location has as its
     * centre), then a centre it shares, then its markers in its own centre's cell, then other interior markers, then
     * outside ones (doors, map markers), and last a marker that is another location's centre or lies in its cell.
     *
     * @param array{location_id: int, kind: string} $place
     * @return list<array{plugin: string, refid: string}>
     */
    private function markers(array $place, string $playthroughId): array
    {
        if ($place['kind'] === 'game') {
            return $this->connection->fetchAllAssociative(
                "WITH centre AS (SELECT location_id, plugin, baseid, cell_plugin, cell_baseid FROM core_location_marker
                        WHERE marker_type = 'location_center' AND NOT disabled AND baseid <> '00000000'),
                    own AS (SELECT c.* FROM centre c WHERE c.location_id = :location AND NOT EXISTS (SELECT 1 FROM centre x
                        WHERE x.location_id <> c.location_id AND x.plugin = c.plugin AND x.baseid = c.baseid))
                SELECT m.plugin, m.baseid AS refid FROM core_location_marker m
                    WHERE m.location_id = :location AND NOT m.disabled AND m.baseid <> '00000000'
                    GROUP BY m.plugin, m.baseid
                    ORDER BY min(CASE
                        WHEN EXISTS (SELECT 1 FROM own o WHERE o.plugin = m.plugin AND o.baseid = m.baseid) THEN 0
                        WHEN m.marker_type = 'location_center' THEN 1
                        WHEN m.interior AND EXISTS (SELECT 1 FROM own o WHERE o.cell_plugin = m.cell_plugin AND o.cell_baseid = m.cell_baseid) THEN 2
                        WHEN EXISTS (SELECT 1 FROM centre x WHERE x.location_id <> m.location_id AND ((x.plugin = m.plugin AND x.baseid = m.baseid)
                            OR (m.interior AND x.cell_plugin = m.cell_plugin AND x.cell_baseid = m.cell_baseid))) THEN 5
                        WHEN m.interior THEN 3
                        ELSE 4 END), m.plugin, m.baseid LIMIT 8",
                ['location' => $place['location_id']]
            );
        }

        return $this->connection->fetchAllAssociative(
            "SELECT m.plugin, m.baseid AS refid FROM core_location l
                JOIN core_location_marker m ON m.worldspace_id = l.map_worldspace_id
                WHERE l.location_id = ? AND l.position_source = 'manual'
                AND (l.kind = 'curated' OR (l.kind = 'player' AND l.playthrough_id = ?))
                AND NOT m.disabled AND m.interior = false AND m.baseid <> '00000000'
                AND (m.x - l.map_x)^2 + (m.y - l.map_y)^2 <= l.radius^2
                GROUP BY m.plugin, m.baseid
                ORDER BY min((m.x - l.map_x)^2 + (m.y - l.map_y)^2), m.plugin, m.baseid LIMIT 8",
            [$place['location_id'], $playthroughId]
        );
    }

    /**
     * Writes the plan before a game call that may change the game, so a lost reply still knows its token.
     *
     * @param array<string, mixed> $plan
     */
    private function persist(array &$plan): bool
    {
        if (!$this->store->save($plan)) {
            return false;
        }
        $plan['revision']++;

        return true;
    }

    /**
     * A step as it was before it ran: its fields kept, its progress cleared.
     *
     * @param array<string, mixed> $step
     * @return array<string, mixed>
     */
    private static function fresh(array $step): array
    {
        foreach (['started_gamets', 'deadline_gamets', 'not_before_gamets', 'token', 'dispatched', 'phase', 'markers', 'candidate',
            'until_gamets', 'speak_until', 'turn_id', 'turn_until'] as $key) {
            unset($step[$key]);
        }

        return ['state' => 'pending', 'attempt' => 0, 'reason' => null, 'completed_gamets' => null] + $step;
    }
}
