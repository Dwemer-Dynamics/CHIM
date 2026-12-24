<?php

/**
 * Checks the game's request to stop AI quests before anything is opened or changed.
 *
 * The body is one flat JSON object with exactly these keys: type
 * ("ai_quest.stop"), playthrough_id and session_id (canonical lowercase
 * UUIDs), scope and, only for the "stop" scope, quest_id. The scope is one of
 * an explicit list: "stop" ends one quest, "clear" ends every activated quest
 * of the playthrough. A duplicate key, an unknown or missing key, another
 * type or scope, or a value of the wrong form is refused, and the refusal
 * never repeats a sent value.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestAuthoring;

use InvalidArgumentException;
use JsonException;

final class QuestStopRequest
{
    public const TYPE = 'ai_quest.stop';

    // Ends the one quest named by quest_id.
    public const SCOPE_STOP = 'stop';
    // Ends every activated quest of the playthrough.
    public const SCOPE_CLEAR = 'clear';
    // The only scopes accepted.
    public const SCOPES = [self::SCOPE_STOP, self::SCOPE_CLEAR];

    // Five short fields fit well within 1 KiB.
    public const MAX_BODY_BYTES = 1024;

    // A flat object: one level, every value a string.
    private const MAX_JSON_DEPTH = 2;
    private const KEYS = ['type', 'playthrough_id', 'session_id', 'scope'];
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // A JSON string, escapes included, followed by a colon: one object key.
    private const KEY_TOKEN_PATTERN = '/"(?:[^"\\\\]|\\\\.)*"\s*:/s';

    /**
     * Keeps one checked request; quest_id is set only for the "stop" scope.
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly string $sessionId,
        public readonly string $scope,
        public readonly ?string $questId
    ) {
    }

    /**
     * Checks a raw JSON body and returns the request it describes.
     *
     * @throws InvalidArgumentException When the body is not exactly one valid stop request.
     */
    public static function fromJson(string $body): self
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }
        try {
            $decoded = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }
        if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }
        // json_decode keeps only the last copy of a repeated key, so the keys written are counted too.
        if (preg_match_all(self::KEY_TOKEN_PATTERN, $body) !== count($decoded)) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }

        $scope = $decoded['scope'] ?? null;
        if (!is_string($scope) || !in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }
        $keys = self::KEYS;
        if ($scope === self::SCOPE_STOP) {
            $keys[] = 'quest_id';
        }
        if (array_diff(array_keys($decoded), $keys) !== [] || array_diff($keys, array_keys($decoded)) !== []
            || ($decoded['type'] ?? null) !== self::TYPE
        ) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }

        $playthrough = $decoded['playthrough_id'];
        $session = $decoded['session_id'];
        $quest = $decoded['quest_id'] ?? null;
        if (!self::isCanonicalUuid($playthrough) || !self::isCanonicalUuid($session)
            || ($scope === self::SCOPE_STOP && !self::isCanonicalUuid($quest))
        ) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }

        return new self($playthrough, $session, $scope, $scope === self::SCOPE_STOP ? $quest : null);
    }

    /**
     * Tells whether the value is a canonical lowercase UUID string.
     */
    private static function isCanonicalUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }
}
