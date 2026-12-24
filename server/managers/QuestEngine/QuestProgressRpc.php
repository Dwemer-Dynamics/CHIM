<?php

/**
 * Reads AI quests' progress and advances one of them in the game, where it is kept in the SKSE co-save.
 *
 * A read asks for 1 to 32 distinct quest revisions of one playthrough and
 * load session in one call. Its answer counts only when it echoes the
 * playthrough and session exactly, gives the load's last consumed event, and
 * answers every requested quest exactly once, at its exact revision, with a
 * step within that revision's step count; anything else is no answer for any
 * of them. An advance is scoped to the exact playthrough, load session, quest
 * and immutable revision, and counts only when it echoes that scope and the
 * action ID with valid step and event values. The game rechecks every scope
 * on its game thread. Event IDs are database bigints, sent and answered as
 * canonical decimal strings. Every call has a deadline. An advance whose answer was lost (time
 * out, deadline or disconnect) is sent once more, with the same action ID
 * and values, only while the caller says the load is still current: the
 * game answers already_applied when the first one did arrive, so the quest
 * never moves twice. Nothing here touches the database.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameDeadlineExceededException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameTimeoutException;
use Closure;
use Throwable;

final class QuestProgressRpc
{
    public const GET = 'ai_quest.progress.get';
    public const ADVANCE = 'ai_quest.progress.advance';

    public const APPLIED = 'applied';
    public const ALREADY_APPLIED = 'already_applied';
    public const REFUSED = 'refused';
    // No valid answer arrived, even after the single retry.
    public const ACK_LOST = 'ack_lost';
    // The game answered, but not with a valid answer for this action, or with an error of its own.
    public const INVALID_ACK = 'invalid_ack';
    // Too little time was left to send the advance at all.
    public const NOT_SENT = 'not_sent';

    // A quest has at most 32 steps, so the step it expects to leave is 0 to 31; 32 steps done means complete.
    public const MAX_STEPS = 32;
    // Quest revisions one read asks for at most: every active definition one NPC can have.
    public const MAX_READ_QUESTS = 32;

    // The game's own limit for one call, and the least time worth starting a call with.
    private const GAME_TIMEOUT_MS = 2000;
    private const MIN_CALL_MS = 100;

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const EVENT_ID = '/\A(?:0|[1-9][0-9]{0,18})\z/';
    // The largest database bigint, as text of the same length as any 19-digit event ID.
    private const MAX_EVENT_ID = '9223372036854775807';
    // The largest revision the game accepts: a signed 32-bit integer.
    private const MAX_REVISION = 2147483647;
    private const SCOPE_KEYS = ['playthrough_id', 'session_id', 'quest_id', 'revision'];
    private const READ_KEYS = ['playthrough_id', 'session_id', 'last_consumed_event_id', 'quests'];
    private const READ_QUEST_KEYS = ['quest_id', 'revision', 'current_step', 'last_event_id'];

    /**
     * Creates the client; $call sends one game call (method, params, game time limit in ms, hrtime deadline) and tests replace it.
     *
     * @param Closure(string, array<string, mixed>, int, int): array<string, mixed> $call
     */
    public function __construct(private readonly Closure $call)
    {
    }

    /**
     * Creates the client that calls the game through notify-server.
     */
    public static function createDefault(): self
    {
        return new self(static fn (string $method, array $params, int $timeoutMs, int $deadlineNs): array =>
            GameRpcClient::fromConfig(require self::CONFIG_FILE)->callUntil($method, $params, $timeoutMs, $deadlineNs));
    }

    /**
     * Returns the action ID of one event moving one quest revision: the same UUID every time, so a retry is recognised.
     */
    public static function actionId(string $eventId, string $questId, int $revision): string
    {
        $hash = sha1("chim.ai_quest.advance\n{$eventId}\n{$questId}\n{$revision}");
        // Shaped as a name-based (version 5, RFC 4122 variant) UUID.
        $hash[12] = '5';
        $hash[16] = dechex(8 | (hexdec($hash[16]) & 3));

        return substr($hash, 0, 8) . '-' . substr($hash, 8, 4) . '-' . substr($hash, 12, 4) . '-'
            . substr($hash, 16, 4) . '-' . substr($hash, 20, 12);
    }

    /**
     * Tells whether the scope can be sent: canonical UUIDs and a revision from 1 to the game's 32-bit limit.
     *
     * @param array<string, mixed> $scope
     */
    public static function isScope(array $scope): bool
    {
        return array_keys($scope) === self::SCOPE_KEYS
            && self::isUuid($scope['playthrough_id']) && self::isUuid($scope['session_id']) && self::isUuid($scope['quest_id'])
            && is_int($scope['revision']) && $scope['revision'] >= 1 && $scope['revision'] <= self::MAX_REVISION;
    }

    /**
     * Compares two decimal event IDs (database bigints, so compared as text of the same length).
     */
    public static function compareEventIds(string $first, string $second): int
    {
        return strlen($first) <=> strlen($second) ?: strcmp($first, $second) <=> 0;
    }

    /**
     * Reads the progress of 1 to 32 distinct quest revisions of one load in one call, or null without a valid answer in time.
     *
     * Returns the last event the game consumed for the load and, by quest ID,
     * each quest's current step (its step count meaning complete) and the
     * last event applied to it, never later than the consumed one.
     *
     * @param list<array{quest_id: string, revision: int, step_count: int}> $quests
     * @return array{last_consumed_event_id: string, quests: array<string, array{current_step: int, last_event_id: string}>}|null
     */
    public function readBatch(string $playthroughId, string $sessionId, array $quests, int $deadlineNs): ?array
    {
        if (!self::isUuid($playthroughId) || !self::isUuid($sessionId) || $quests === [] || !array_is_list($quests)
            || count($quests) > self::MAX_READ_QUESTS
        ) {
            return null;
        }
        $requested = [];
        foreach ($quests as $quest) {
            if (!is_array($quest) || array_keys($quest) !== ['quest_id', 'revision', 'step_count']
                || !self::isUuid($quest['quest_id']) || isset($requested[$quest['quest_id']])
                || !is_int($quest['revision']) || $quest['revision'] < 1 || $quest['revision'] > self::MAX_REVISION
                || !is_int($quest['step_count']) || $quest['step_count'] < 1 || $quest['step_count'] > self::MAX_STEPS
            ) {
                return null;
            }
            $requested[$quest['quest_id']] = $quest;
        }
        $params = [
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'quests' => array_map(static fn (array $quest): array => ['quest_id' => $quest['quest_id'], 'revision' => $quest['revision']], $quests),
        ];
        try {
            $reply = $this->send(self::GET, $params, $deadlineNs);
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('QuestProgressRpc', 'Reading quest progress from the game', $exception);
            return null;
        }

        return $reply === null ? null : self::validRead($reply, $playthroughId, $sessionId, $requested);
    }

    /**
     * Asks the game to move the quest from $expectedStep to the next step, once, and returns what it answered.
     *
     * $stillCurrent is asked before the one retry after a lost answer; it must
     * say whether the load the action was decided on is still the current one.
     *
     * @param array<string, mixed> $scope
     * @param Closure(): bool $stillCurrent
     * @return array{outcome: string, current_step?: int, last_event_id?: string, retried: bool}
     */
    public function advance(
        array $scope,
        int $expectedStep,
        string $actionId,
        string $eventId,
        int $stepCount,
        int $deadlineNs,
        Closure $stillCurrent
    ): array {
        if (!self::isScope($scope) || $expectedStep < 0 || $expectedStep >= min($stepCount, self::MAX_STEPS)
            || !self::isUuid($actionId) || $eventId === '0' || !self::isEventId($eventId)
        ) {
            return ['outcome' => self::INVALID_ACK, 'retried' => false];
        }
        $params = $scope + ['expected_step' => $expectedStep, 'action_id' => $actionId, 'event_id' => $eventId];
        $retried = false;
        while (true) {
            try {
                $reply = $this->send(self::ADVANCE, $params, $deadlineNs);
                break;
            } catch (GameTimeoutException|GameDeadlineExceededException|GameNotConnectedException) {
                // The game may have applied it; only the same action, still current, may be sent again.
                if ($retried || !self::hasTimeLeft($deadlineNs) || !$stillCurrent()) {
                    return ['outcome' => self::ACK_LOST, 'retried' => $retried];
                }
                $retried = true;
            } catch (GameCallFailedException) {
                return ['outcome' => self::INVALID_ACK, 'retried' => $retried];
            } catch (Throwable $exception) {
                \Chim\Lib\Logger::log(\Chim\Lib\Logger::WARN, 'QuestProgressRpc', 'The game did not confirm the quest progress; it may or may not have applied (' . $exception::class . ')');
                return ['outcome' => self::ACK_LOST, 'retried' => $retried];
            }
        }
        if ($reply === null) {
            return ['outcome' => $retried ? self::ACK_LOST : self::NOT_SENT, 'retried' => $retried];
        }
        $ack = self::validAck($reply, $scope, $expectedStep, $actionId, $eventId, $stepCount);

        return $ack === null ? ['outcome' => self::INVALID_ACK, 'retried' => $retried] : $ack + ['retried' => $retried];
    }

    /**
     * Sends one call within the deadline and the game's own limit; null when too little time is left to start it.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function send(string $method, array $params, int $deadlineNs): ?array
    {
        if (!self::hasTimeLeft($deadlineNs)) {
            return null;
        }
        $callDeadline = min($deadlineNs, hrtime(true) + (self::GAME_TIMEOUT_MS + 500) * 1_000_000);

        return ($this->call)($method, $params, self::GAME_TIMEOUT_MS, $callDeadline);
    }

    /**
     * Returns the checked read answer by quest ID, or null unless it answers exactly the requested quests once each.
     *
     * @param array<string, mixed> $reply
     * @param array<string, array{quest_id: string, revision: int, step_count: int}> $requested By quest ID.
     * @return array{last_consumed_event_id: string, quests: array<string, array{current_step: int, last_event_id: string}>}|null
     */
    private static function validRead(array $reply, string $playthroughId, string $sessionId, array $requested): ?array
    {
        if (!self::hasExactKeys($reply, self::READ_KEYS)
            || $reply['playthrough_id'] !== $playthroughId || $reply['session_id'] !== $sessionId
            || !self::isEventId($reply['last_consumed_event_id'])
            || !is_array($reply['quests']) || !array_is_list($reply['quests']) || count($reply['quests']) !== count($requested)
        ) {
            return null;
        }
        $progress = [];
        foreach ($reply['quests'] as $entry) {
            $questId = is_array($entry) ? ($entry['quest_id'] ?? null) : null;
            // As many entries as quests asked for, each a distinct asked-for quest: one answer per quest, none left out.
            if (!is_string($questId) || !isset($requested[$questId]) || isset($progress[$questId])
                || !self::hasExactKeys($entry, self::READ_QUEST_KEYS) || $entry['revision'] !== $requested[$questId]['revision']
                || !self::validProgress($entry, $requested[$questId]['step_count'])
                || self::compareEventIds($entry['last_event_id'], $reply['last_consumed_event_id']) > 0
            ) {
                return null;
            }
            $progress[$questId] = ['current_step' => $entry['current_step'], 'last_event_id' => $entry['last_event_id']];
        }

        return ['last_consumed_event_id' => $reply['last_consumed_event_id'], 'quests' => $progress];
    }

    /**
     * Returns the checked advance answer, or null when it is not a valid answer to exactly this action.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $scope
     * @return array{outcome: string, current_step: int, last_event_id: string}|null
     */
    private static function validAck(array $reply, array $scope, int $expectedStep, string $actionId, string $eventId, int $stepCount): ?array
    {
        if (!self::hasExactKeys($reply, [...self::SCOPE_KEYS, 'current_step', 'last_event_id', 'action_id', 'outcome'])
            || !self::echoes($reply, $scope) || ($reply['action_id'] ?? null) !== $actionId || !self::validProgress($reply, $stepCount)
        ) {
            return null;
        }
        $step = $reply['current_step'];
        $valid = match ($reply['outcome']) {
            // Applied now, or earlier by this same action: exactly one step on, recorded under this event.
            self::APPLIED, self::ALREADY_APPLIED => $step === $expectedStep + 1 && $reply['last_event_id'] === $eventId,
            self::REFUSED => true,
            default => false,
        };

        return $valid ? ['outcome' => $reply['outcome'], 'current_step' => $step, 'last_event_id' => $reply['last_event_id']] : null;
    }

    /**
     * Tells whether the answer's step is within the quest (its step count meaning complete) and its event ID is a canonical bigint,
     * 0 exactly when the quest is still at step 0.
     *
     * @param array<string, mixed> $reply
     */
    private static function validProgress(array $reply, int $stepCount): bool
    {
        return is_int($reply['current_step']) && $reply['current_step'] >= 0 && $reply['current_step'] <= $stepCount
            && self::isEventId($reply['last_event_id'])
            && ($reply['current_step'] === 0) === ($reply['last_event_id'] === '0');
    }

    /**
     * Tells whether the value is a database bigint event ID (0 for none) as canonical decimal text.
     */
    private static function isEventId(mixed $value): bool
    {
        return is_string($value) && preg_match(self::EVENT_ID, $value) === 1 && self::compareEventIds($value, self::MAX_EVENT_ID) <= 0;
    }

    /**
     * Tells whether the answer repeats the scope exactly, without conversion.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $scope
     */
    private static function echoes(array $reply, array $scope): bool
    {
        foreach ($scope as $field => $value) {
            if (($reply[$field] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tells whether the answer has exactly these fields and no other.
     *
     * @param array<string, mixed> $reply
     * @param list<string> $keys
     */
    private static function hasExactKeys(array $reply, array $keys): bool
    {
        $present = array_keys($reply);
        sort($present);
        sort($keys);

        return $present === $keys;
    }

    /**
     * Tells whether enough time is left before the deadline to start a call.
     */
    private static function hasTimeLeft(int $deadlineNs): bool
    {
        return $deadlineNs - hrtime(true) >= self::MIN_CALL_MS * 1_000_000;
    }

    /**
     * Tells whether the value is a canonical lowercase UUID.
     */
    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }
}
