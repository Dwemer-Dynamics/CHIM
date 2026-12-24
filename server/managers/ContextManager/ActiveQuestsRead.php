<?php

/**
 * Reads the player's tracked Skyrim quests and their displayed objectives from the running game, for the UI.
 *
 * The read belongs to the active playthrough's current load session, taken in
 * one database read: there is no session to ask about before a load, and no
 * stored or older objectives are ever used instead. One game call,
 * quests.active.get, names that playthrough, session and a fresh request ID,
 * and its answer counts only when it echoes all three exactly and stays
 * within the bounds below. The session is read again after the call, and an
 * answer for a load that is no longer current is dropped. Nothing is written
 * and no lock is held while the game is asked: a load or playthrough switch
 * during the call changes the active row, which the second read sees. Every
 * failure gives one stable reason, never the game's own error text or any of
 * its rows.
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
use DateTimeImmutable;
use DateTimeZone;

final class ActiveQuestsRead
{
    public const METHOD = 'quests.active.get';

    // Why no quests could be given; the endpoint answers with exactly one of these.
    public const NO_ACTIVE_SESSION = 'no_active_session';
    public const SESSION_CHANGED = 'session_changed';
    public const TIMEOUT = 'timeout';
    public const NOT_CONNECTED = 'not_connected';
    public const UNSUPPORTED = 'unsupported';
    public const GAME_ERROR = 'game_error';
    public const INVALID_REPLY = 'invalid_reply';

    // Bounds of one answer, in bytes of UTF-8 text.
    public const MAX_OBJECTIVES = 10;
    public const MAX_OBJECTIVE_BYTES = 512;
    public const MAX_TOTAL_OBJECTIVE_BYTES = 2500;
    public const MAX_LABEL_BYTES = 256;

    // The game's own limit for the call, and the whole wait including notify-server.
    private const GAME_TIMEOUT_MS = 2000;
    private const DEADLINE_MS = 2500;

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // A plugin-local FormID: eight uppercase hex digits in the 24-bit form space, never zero.
    private const FORM_ID = '/\A00(?!000000)[0-9A-F]{6}\z/';
    // As the game's own check: no markup brackets and no C0, DEL or C1 control character. Format characters
    // such as joiners are kept, as localized text can use them.
    private const UNSAFE_TEXT = '/[<>\x{00}-\x{1F}\x{7F}-\x{9F}]/u';
    // Game error codes meaning this game cannot answer the method at all.
    private const UNSUPPORTED_CODES = ['unknown_method', 'unsupported_runtime'];
    private const REPLY_KEYS = ['complete', 'playthrough_id', 'quests', 'request_id', 'session_id'];
    private const QUEST_KEYS = ['form_id', 'name', 'objectives', 'plugin'];

    /**
     * Creates the reader; $call sends one game call (method, params, game limit in ms, hrtime deadline)
     * and $currentSession reads the active load session, so tests can replace both.
     *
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
     * Asks the game for the current load's tracked quests.
     *
     * Returns ['checked_at', 'complete', 'quests'] when the answer is valid
     * and still for the current load, otherwise ['reason' => one of the
     * reason constants]. An empty list with complete true means no tracked
     * quest shows an objective; complete false means the game gave only part
     * of them, possibly none (it reached a bound first, or left out every
     * quest it found).
     *
     * @return array{checked_at: string, complete: bool, quests: list<array{plugin: string, form_id: string, name: string, objectives: list<string>}>}|array{reason: string}
     */
    public function read(): array
    {
        $scope = ($this->currentSession)();
        if ($scope === null || !self::isUuid($scope['playthrough_id']) || !self::isUuid($scope['session_id'])) {
            return ['reason' => self::NO_ACTIVE_SESSION];
        }
        $scope['request_id'] = self::newRequestId();

        try {
            $deadlineNs = hrtime(true) + self::DEADLINE_MS * 1_000_000;
            $reply = ($this->call)(self::METHOD, $scope, self::GAME_TIMEOUT_MS, $deadlineNs);
        } catch (GameTimeoutException|GameDeadlineExceededException) {
            return ['reason' => self::TIMEOUT];
        } catch (GameCallFailedException $exception) {
            return ['reason' => match (true) {
                in_array($exception->errorCode, self::UNSUPPORTED_CODES, true) => self::UNSUPPORTED,
                // The game is already playing another load or playthrough than the one asked about.
                $exception->errorCode === 'session_mismatch' => self::SESSION_CHANGED,
                default => self::GAME_ERROR,
            }];
        } catch (GameNotConnectedException) {
            return ['reason' => self::NOT_CONNECTED];
        } catch (GameRpcException) {
            // notify-server could not be reached, refused the method (an older one) or answered without a result.
            return ['reason' => self::NOT_CONNECTED];
        }
        $checkedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');

        $quests = self::validQuests($reply, $scope);
        if ($quests === null) {
            return ['reason' => self::INVALID_REPLY];
        }
        // A load or another playthrough that started while the game answered makes this answer stale.
        $current = ($this->currentSession)();
        if ($current === null || $current['playthrough_id'] !== $scope['playthrough_id'] || $current['session_id'] !== $scope['session_id']) {
            return ['reason' => self::SESSION_CHANGED];
        }

        return ['checked_at' => $checkedAt, 'complete' => $reply['complete'], 'quests' => $quests];
    }

    /**
     * Returns the answer's quests when it echoes the scope and every field is within bounds, otherwise null.
     *
     * Each quest needs at least one objective, and a quest (plugin, compared
     * without case, and FormID) appears once. A complete or partial answer
     * may list no quest at all.
     *
     * @param array<string, mixed> $reply
     * @param array{playthrough_id: string, session_id: string, request_id: string} $scope
     * @return list<array{plugin: string, form_id: string, name: string, objectives: list<string>}>|null
     */
    private static function validQuests(array $reply, array $scope): ?array
    {
        if (!self::hasExactKeys($reply, self::REPLY_KEYS)
            || $reply['playthrough_id'] !== $scope['playthrough_id'] || $reply['session_id'] !== $scope['session_id']
            || $reply['request_id'] !== $scope['request_id']
            || !is_bool($reply['complete']) || !is_array($reply['quests']) || !array_is_list($reply['quests'])
        ) {
            return null;
        }
        $quests = [];
        $seen = [];
        $objectiveCount = 0;
        $objectiveBytes = 0;
        foreach ($reply['quests'] as $quest) {
            if (!is_array($quest) || !self::hasExactKeys($quest, self::QUEST_KEYS)
                || !self::isText($quest['plugin'], self::MAX_LABEL_BYTES) || !self::isText($quest['name'], self::MAX_LABEL_BYTES)
                || !is_string($quest['form_id']) || preg_match(self::FORM_ID, $quest['form_id']) !== 1
                || !is_array($quest['objectives']) || !array_is_list($quest['objectives']) || $quest['objectives'] === []
            ) {
                return null;
            }
            $key = strtolower($quest['plugin']) . "\n" . $quest['form_id'];
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            foreach ($quest['objectives'] as $objective) {
                if (!self::isText($objective, self::MAX_OBJECTIVE_BYTES)) {
                    return null;
                }
                $objectiveCount++;
                $objectiveBytes += strlen($objective);
            }
            if ($objectiveCount > self::MAX_OBJECTIVES || $objectiveBytes > self::MAX_TOTAL_OBJECTIVE_BYTES) {
                return null;
            }
            $quests[] = [
                'plugin' => $quest['plugin'],
                'form_id' => $quest['form_id'],
                'name' => $quest['name'],
                'objectives' => $quest['objectives'],
            ];
        }

        return $quests;
    }

    /**
     * Tells whether the value is non-blank plain strict UTF-8 text of at most $maxBytes bytes.
     */
    private static function isText(mixed $value, int $maxBytes): bool
    {
        // preg_match fails (false) on malformed UTF-8, overlong forms and surrogates included, refused like unsafe text.
        return is_string($value) && trim($value) !== '' && strlen($value) <= $maxBytes
            && preg_match(self::UNSAFE_TEXT, $value) === 0;
    }

    /**
     * Tells whether the answer has exactly these fields and no other.
     *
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
