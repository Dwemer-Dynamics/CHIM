<?php

/**
 * Visit, Teleport and Return for the NPC editor's Actions tab.
 *
 * The browser names the playthrough, the load session, the stable character
 * and the move. The load must be the current one, and the character must
 * resolve to one canonical plugin and local FormID, exactly as for the live
 * NPC info read (NpcInfoRead::liveActor). One call, npc.travel, carries that
 * load and reference with a fresh request ID. The answer counts only when it
 * echoes all six fields exactly and names a known outcome. Moves are never
 * retried: an unanswered call is "unavailable", and the page says the outcome
 * is unknown. The game's own error text is not returned.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Closure;
use JsonException;

final class NpcTravel
{
    public const METHOD = 'npc.travel';

    // What a page of this server sends in X-Chim-Request.
    public const MARKER = 'npc-travel';
    public const MAX_BODY_BYTES = 512;

    public const ACTIONS = ['visit', 'teleport', 'return'];

    // What the game did. "blocked": the NPC or player could not be moved now; "no_return": no earlier
    // place is kept for this NPC; "full": too many NPCs already have a place kept.
    public const OUTCOMES = ['done', 'blocked', 'no_return', 'full'];
    public const INACTIVE = 'inactive';
    public const UNAVAILABLE = 'unavailable';

    private const GAME_TIMEOUT_MS = 3000;
    private const DEADLINE_MS = 3500;
    private const MAX_CHARACTER_ID = 2147483647;

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const INACTIVE_CODES = ['session_mismatch', 'not_in_game'];
    private const REQUEST_KEYS = ['action', 'character_id', 'playthrough_id', 'session_id'];
    private const SCOPE_KEYS = ['action', 'playthrough_id', 'plugin', 'refid', 'request_id', 'session_id'];

    /**
     * @param Closure(string, array<string, mixed>, int, int): array<string, mixed> $call
     * @param Closure(): (array{playthrough_id: string, session_id: string}|null) $currentSession
     * @param Closure(int): (array{plugin: string, refid: string}|array{reason: string}) $actor
     */
    public function __construct(
        private readonly Closure $call,
        private readonly Closure $currentSession,
        private readonly Closure $actor,
    ) {
    }

    /**
     * Creates the mover that asks the game through notify-server and reads the load and the actor link from the database.
     */
    public static function createDefault(): self
    {
        return new self(
            static fn (string $method, array $params, int $timeoutMs, int $deadlineNs): array =>
                GameRpcClient::fromConfig(require self::CONFIG_FILE)->callUntil($method, $params, $timeoutMs, $deadlineNs),
            static fn (): ?array => Playthrough::findActiveSession(),
            static fn (int $characterId): array => NpcInfoRead::liveActor($characterId),
        );
    }

    /**
     * Returns why a request is refused before any database or game work, or null when it may go on.
     *
     * @param array<string, mixed> $server The request's $_SERVER values.
     */
    public static function refusal(array $server, string $method): ?string
    {
        if (!LocalAccess::allows($server)) {
            return 'forbidden';
        }
        if ($method !== 'POST') {
            return 'method_not_allowed';
        }

        return SameOriginRequest::check($server, self::MARKER) ? null : 'invalid_origin';
    }

    /**
     * Reads a body of exactly playthrough_id, session_id, character_id and action, or null when it is anything else.
     *
     * @param array<mixed> $query
     * @return array{playthrough_id: string, session_id: string, character_id: int, action: string}|null
     */
    public static function request(array $query, string|false $body): ?array
    {
        if ($query !== [] || !is_string($body) || $body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            return null;
        }
        try {
            $values = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($values) || array_is_list($values)) {
            return null;
        }
        $keys = array_map('strval', array_keys($values));
        sort($keys);
        if ($keys !== self::REQUEST_KEYS || !is_int($values['character_id']) || $values['character_id'] < 1
            || $values['character_id'] > self::MAX_CHARACTER_ID || !self::isUuid($values['playthrough_id'])
            || !self::isUuid($values['session_id']) || !in_array($values['action'], self::ACTIONS, true)
        ) {
            return null;
        }

        return [
            'playthrough_id' => $values['playthrough_id'],
            'session_id' => $values['session_id'],
            'character_id' => $values['character_id'],
            'action' => $values['action'],
        ];
    }

    /**
     * Asks the game for one move of one NPC on the requested load.
     *
     * Returns {"state": <outcome>, "action", "can_return"} when the game answered, {"state": "inactive"} when
     * that load is not the current one, or {"state": "unavailable", "reason"} otherwise. The endpoint logs
     * the reason and does not return it.
     *
     * @return array<string, mixed>
     */
    public function move(string $playthroughId, string $sessionId, int $characterId, string $action): array
    {
        $scope = ($this->currentSession)();
        if ($scope === null || $scope['playthrough_id'] !== $playthroughId || $scope['session_id'] !== $sessionId) {
            return ['state' => self::INACTIVE];
        }
        $actor = ($this->actor)($characterId);
        if (isset($actor['reason'])) {
            return ['state' => self::UNAVAILABLE, 'reason' => $actor['reason']];
        }
        $params = [
            'playthrough_id' => $playthroughId,
            'session_id' => $sessionId,
            'request_id' => self::newRequestId(),
            'plugin' => $actor['plugin'],
            'refid' => $actor['refid'],
            'action' => $action,
        ];

        try {
            $reply = ($this->call)(self::METHOD, $params, self::GAME_TIMEOUT_MS, hrtime(true) + self::DEADLINE_MS * 1_000_000);
        } catch (GameCallFailedException $exception) {
            if (in_array($exception->errorCode, self::INACTIVE_CODES, true)) {
                return ['state' => self::INACTIVE];
            }

            return ['state' => self::UNAVAILABLE, 'reason' => $exception->errorCode];
        } catch (GameRpcException $exception) {
            return ['state' => self::UNAVAILABLE, 'reason' => get_class($exception)];
        }

        foreach (self::SCOPE_KEYS as $key) {
            if (($reply[$key] ?? null) !== $params[$key]) {
                return ['state' => self::UNAVAILABLE, 'reason' => 'invalid_reply'];
            }
        }
        if (!in_array($reply['outcome'] ?? null, self::OUTCOMES, true) || !is_bool($reply['can_return'] ?? null)) {
            return ['state' => self::UNAVAILABLE, 'reason' => 'invalid_reply'];
        }

        return ['state' => $reply['outcome'], 'action' => $action, 'can_return' => $reply['can_return']];
    }

    /**
     * Builds a random version 4 UUID in canonical lowercase form, new for every move.
     */
    private static function newRequestId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * Tells whether the value is a canonical lowercase UUID.
     */
    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }
}
