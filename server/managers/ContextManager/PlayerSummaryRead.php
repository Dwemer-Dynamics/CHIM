<?php

/**
 * Reads the player's name, inventory, condition and skills from the running game, for the Settings Player page.
 *
 * The read belongs to one requested playthrough and to that playthrough's
 * current load session, taken in one database read. There is no session to
 * ask about before a load, and a different playthrough is never answered from
 * an unscoped or older game call. One game call, player.summary.get, names
 * that playthrough, session and a fresh request ID, and its answer counts
 * only when it echoes all three exactly and stays within the bounds below.
 * The session is read again after the call, and an answer for a load that is
 * no longer current is dropped. Nothing is written. Every failure is one
 * state, never the game's own error text.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameDeadlineExceededException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Closure;

final class PlayerSummaryRead
{
    public const METHOD = 'player.summary.get';

    public const AVAILABLE = 'available';
    public const INACTIVE = 'inactive';
    public const UNAVAILABLE = 'unavailable';

    // Why no summary could be given. The endpoint logs one of these and does not return it.
    // A playthrough that is not the current load is "inactive" and is not logged.
    public const TIMEOUT = 'timeout';
    public const NOT_CONNECTED = 'not_connected';
    public const UNSUPPORTED = 'unsupported';
    public const GAME_ERROR = 'game_error';
    public const INVALID_REPLY = 'invalid_reply';

    // Bounds of one answer. The game applies the same item bound.
    public const MAX_ITEMS = 500;
    public const MAX_NAME_BYTES = 256;
    public const MAX_ITEM_NAME_BYTES = 160;
    public const MAX_ITEM_COUNT = 2147483647;
    public const MAX_GOLD = 2147483647;
    public const MAX_LEVEL = 65535;
    public const MAX_METER = 1000000;
    public const MAX_SKILL = 100000;

    private const GAME_TIMEOUT_MS = 2000;
    private const DEADLINE_MS = 2500;

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // As the game's own check: no markup brackets and no C0, DEL or C1 control character.
    private const UNSAFE_TEXT = '/[<>\x{00}-\x{1F}\x{7F}-\x{9F}]/u';
    private const UNSUPPORTED_CODES = ['unknown_method', 'unsupported_runtime'];
    private const INACTIVE_CODES = ['session_mismatch', 'not_in_game'];
    private const REPLY_KEYS = ['inventory', 'name', 'playthrough_id', 'request_id', 'session_id', 'skills', 'stats'];
    private const INVENTORY_KEYS = ['gold', 'items', 'truncated'];
    private const ITEM_KEYS = ['count', 'equipped', 'name'];
    private const SKILL_KEYS = ['base', 'current', 'name'];
    private const METER_KEYS = ['current', 'maximum'];
    private const STAT_KEYS = ['health', 'level', 'magicka', 'stamina'];

    /**
     * ActorSkills names, in the order the game sends them, and the labels the page shows.
     *
     * @var array<string, string>
     */
    private const SKILLS = [
        'one_handed' => 'One-Handed',
        'two_handed' => 'Two-Handed',
        'archery' => 'Archery',
        'block' => 'Block',
        'smithing' => 'Smithing',
        'heavy_armor' => 'Heavy Armor',
        'light_armor' => 'Light Armor',
        'pickpocket' => 'Pickpocket',
        'lockpicking' => 'Lockpicking',
        'sneak' => 'Sneak',
        'alchemy' => 'Alchemy',
        'speech' => 'Speech',
        'alteration' => 'Alteration',
        'conjuration' => 'Conjuration',
        'destruction' => 'Destruction',
        'illusion' => 'Illusion',
        'restoration' => 'Restoration',
        'enchanting' => 'Enchanting',
    ];

    /**
     * @param Closure(string, array<string, mixed>, int, int): array<string, mixed> $call
     * @param Closure(): (array{playthrough_id: string, session_id: string}|null) $currentSession
     */
    public function __construct(private readonly Closure $call, private readonly Closure $currentSession)
    {
    }

    /**
     * Creates the reader that asks the game through notify-server and reads the session from the database.
     */
    public static function createDefault(): self
    {
        return new self(
            static fn (string $method, array $params, int $timeoutMs, int $deadlineNs): array =>
                GameRpcClient::fromConfig(require self::CONFIG_FILE)->callUntil($method, $params, $timeoutMs, $deadlineNs),
            static fn (): ?array => Playthrough::findActiveSession()
        );
    }

    /**
     * Asks the game for the requested playthrough's current load.
     *
     * Returns state "available" with the projected fields, "inactive" when that
     * playthrough is not the current load, or "unavailable" with "reason" set
     * to one reason constant. The reason is for the log; the endpoint removes it.
     *
     * @return array<string, mixed>
     */
    public function read(string $playthroughId): array
    {
        if (!self::isUuid($playthroughId)) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::INVALID_REPLY];
        }
        $scope = ($this->currentSession)();
        if ($scope === null || !self::isUuid($scope['playthrough_id']) || !self::isUuid($scope['session_id'])
            || $scope['playthrough_id'] !== $playthroughId
        ) {
            return ['state' => self::INACTIVE];
        }
        $scope['request_id'] = self::newRequestId();

        try {
            $deadlineNs = hrtime(true) + self::DEADLINE_MS * 1_000_000;
            $reply = ($this->call)(self::METHOD, $scope, self::GAME_TIMEOUT_MS, $deadlineNs);
        } catch (GameTimeoutException|GameDeadlineExceededException) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::TIMEOUT];
        } catch (GameCallFailedException $exception) {
            if (in_array($exception->errorCode, self::INACTIVE_CODES, true)) {
                return ['state' => self::INACTIVE];
            }

            return ['state' => self::UNAVAILABLE, 'reason' => in_array($exception->errorCode, self::UNSUPPORTED_CODES, true)
                ? self::UNSUPPORTED : self::GAME_ERROR];
        } catch (GameNotConnectedException) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::NOT_CONNECTED];
        } catch (GameRpcException) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::NOT_CONNECTED];
        }

        $summary = self::project($reply, $scope);
        if ($summary === null) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::INVALID_REPLY];
        }
        $current = ($this->currentSession)();
        if ($current === null || $current['playthrough_id'] !== $scope['playthrough_id'] || $current['session_id'] !== $scope['session_id']) {
            return ['state' => self::INACTIVE];
        }

        return $summary;
    }

    /**
     * Returns the public summary, or null when the answer is not the exact scoped shape.
     *
     * @param array<string, mixed> $reply
     * @param array{playthrough_id: string, session_id: string, request_id: string} $scope
     * @return array<string, mixed>|null
     */
    private static function project(array $reply, array $scope): ?array
    {
        if (!self::hasExactKeys($reply, self::REPLY_KEYS)
            || $reply['playthrough_id'] !== $scope['playthrough_id'] || $reply['session_id'] !== $scope['session_id']
            || $reply['request_id'] !== $scope['request_id']
            || !is_string($reply['name']) || ($reply['name'] !== '' && !self::isText($reply['name'], self::MAX_NAME_BYTES))
            || !is_array($reply['inventory']) || !is_array($reply['stats']) || !is_array($reply['skills'])
            || !array_is_list($reply['skills'])
        ) {
            return null;
        }
        $inventory = self::inventory($reply['inventory']);
        $stats = self::stats($reply['stats']);
        $skills = self::skills($reply['skills']);
        if ($inventory === null || $stats === null || $skills === null) {
            return null;
        }
        $summary = ['state' => self::AVAILABLE];
        if ($reply['name'] !== '') {
            $summary['name'] = $reply['name'];
        }
        $summary['inventory'] = $inventory;
        if ($stats !== []) {
            $summary['stats'] = $stats;
        }
        if ($skills !== []) {
            $summary['skills'] = $skills;
        }

        return $summary;
    }

    /**
     * @param array<mixed> $inventory
     * @return array{items: list<array{name: string, count: int, equipped: bool}>, gold: int|null, truncated: bool}|null
     */
    private static function inventory(array $inventory): ?array
    {
        if (!self::hasExactKeys($inventory, self::INVENTORY_KEYS) || !is_bool($inventory['truncated'])
            || (!self::isWhole($inventory['gold'], 0, self::MAX_GOLD) && !($inventory['truncated'] && $inventory['gold'] === null)) || !is_array($inventory['items']) || !array_is_list($inventory['items'])
            || count($inventory['items']) > self::MAX_ITEMS
        ) {
            return null;
        }
        $items = [];
        foreach ($inventory['items'] as $item) {
            if (!is_array($item) || !self::hasExactKeys($item, self::ITEM_KEYS)
                || !self::isText($item['name'], self::MAX_ITEM_NAME_BYTES)
                || !self::isWhole($item['count'], 1, self::MAX_ITEM_COUNT) || !is_bool($item['equipped'])
            ) {
                return null;
            }
            $items[] = ['name' => $item['name'], 'count' => $item['count'], 'equipped' => $item['equipped']];
        }

        return ['items' => $items, 'gold' => $inventory['gold'], 'truncated' => $inventory['truncated']];
    }

    /**
     * @param array<mixed> $stats
     * @return array<string, mixed>|null
     */
    private static function stats(array $stats): ?array
    {
        if ($stats !== [] && array_is_list($stats)) {
            return null;
        }
        $present = array_map('strval', array_keys($stats));
        sort($present);
        if (array_diff($present, self::STAT_KEYS) !== []) {
            return null;
        }
        $projected = [];
        if (array_key_exists('level', $stats)) {
            if (!self::isWhole($stats['level'], 1, self::MAX_LEVEL)) {
                return null;
            }
            $projected['level'] = $stats['level'];
        }
        foreach (['health', 'stamina', 'magicka'] as $meter) {
            if (!array_key_exists($meter, $stats)) {
                continue;
            }
            $value = self::meter($stats[$meter]);
            if ($value === null) {
                return null;
            }
            $projected[$meter] = $value;
        }

        return $projected;
    }

    /**
     * @return array{current: int|float, maximum: int|float}|null
     */
    private static function meter(mixed $value): ?array
    {
        if (!is_array($value) || !self::hasExactKeys($value, self::METER_KEYS)
            || !self::isFiniteNumber($value['current'], -self::MAX_METER, self::MAX_METER)
            || !self::isFiniteNumber($value['maximum'], 0, self::MAX_METER) || $value['maximum'] <= 0
        ) {
            return null;
        }

        return ['current' => $value['current'], 'maximum' => $value['maximum']];
    }

    /**
     * An empty list means the game could not read skills. Eighteen rows are required otherwise.
     *
     * @param list<mixed> $skills
     * @return list<array{name: string, base?: int|float, current?: int|float}>|null
     */
    private static function skills(array $skills): ?array
    {
        if ($skills === []) {
            return [];
        }
        $expected = array_keys(self::SKILLS);
        if (count($skills) !== count($expected)) {
            return null;
        }
        $projected = [];
        foreach ($skills as $index => $skill) {
            if (!is_array($skill) || !self::hasExactKeys($skill, self::SKILL_KEYS) || $skill['name'] !== $expected[$index]) {
                return null;
            }
            $row = ['name' => self::SKILLS[$expected[$index]]];
            foreach (['base', 'current'] as $field) {
                if ($skill[$field] === null) {
                    continue;
                }
                if (!self::isFiniteNumber($skill[$field], -self::MAX_SKILL, self::MAX_SKILL)) {
                    return null;
                }
                $row[$field] = $skill[$field];
            }
            $projected[] = $row;
        }

        return $projected;
    }

    /**
     * Tells whether the value is a whole number in the inclusive range.
     */
    private static function isWhole(mixed $value, int $min, int $max): bool
    {
        return is_int($value) && $value >= $min && $value <= $max;
    }

    /**
     * Tells whether the value is a finite int or float in the inclusive range.
     */
    private static function isFiniteNumber(mixed $value, int $min, int $max): bool
    {
        if (is_int($value)) {
            return $value >= $min && $value <= $max;
        }

        return is_float($value) && is_finite($value) && $value >= $min && $value <= $max;
    }

    /**
     * Tells whether the value is non-blank plain strict UTF-8 text of at most $maxBytes bytes.
     */
    private static function isText(mixed $value, int $maxBytes): bool
    {
        return is_string($value) && trim($value) !== '' && strlen($value) <= $maxBytes
            && preg_match(self::UNSAFE_TEXT, $value) === 0;
    }

    /**
     * @param array<mixed> $reply
     * @param list<string> $keys Sorted.
     */
    private static function hasExactKeys(array $reply, array $keys): bool
    {
        $present = array_map('strval', array_keys($reply));
        sort($present);

        return $present === $keys;
    }

    /**
     * Builds a random version 4 UUID in canonical lowercase form, new for every read.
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
