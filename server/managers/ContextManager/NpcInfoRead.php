<?php

/**
 * Reads one active managed NPC's level, scale, condition, skills and, when the
 * game sends them, spells from the running game.
 *
 * The browser names the playthrough, the load session and the stable character.
 * This class checks that pair against the current load, then resolves one
 * canonical plugin and local FormID for that character. A runtime reference,
 * the player, a second placed reference, or a link owned by someone else is
 * refused before the game is asked. One call, actor.info.get, repeats the
 * load and that reference with a fresh request ID. The answer counts only
 * when it echoes all five exactly, the returned rid is that same reference,
 * and the load and the link are still the ones captured. Spells are optional:
 * an older answer that leaves them out still yields the stats and skills it
 * did send. Nothing is written. Every failure is one state, never the game's
 * own error text.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameDeadlineExceededException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\CrosshairDescription;
use Closure;
use JsonException;

final class NpcInfoRead
{
    public const METHOD = 'actor.info.get';

    // What a page of this server sends in X-Chim-Request.
    public const MARKER = 'npc-info';
    public const MAX_BODY_BYTES = 512;

    public const AVAILABLE = 'available';
    public const INACTIVE = 'inactive';
    public const UNAVAILABLE = 'unavailable';

    // Why no measurements could be given. The endpoint logs one of these and does not return it.
    // A playthrough that is not the current load is "inactive" and is not logged.
    public const NOT_FOUND = 'not_found';
    public const NOT_ACTIVE = 'not_active';
    public const AMBIGUOUS = 'ambiguous';
    public const PLAYER = 'player';
    public const WRONG_NPC = 'wrong_npc';
    public const IDENTITY_CHANGED = 'identity_changed';
    public const TIMEOUT = 'timeout';
    public const NOT_CONNECTED = 'not_connected';
    public const UNSUPPORTED = 'unsupported';
    public const GAME_ERROR = 'game_error';
    public const INVALID_REPLY = 'invalid_reply';

    public const MAX_LEVEL = 65535;
    public const MAX_SCALE = 100;
    public const MAX_METER = 1000000;
    public const MAX_SKILL = 100000;
    public const MAX_SPELLS = 128;
    public const MAX_SPELL_NAME_BYTES = 160;

    private const GAME_TIMEOUT_MS = 2000;
    private const DEADLINE_MS = 2500;
    private const MAX_CHARACTER_ID = 2147483647;

    private const CONFIG_FILE = __DIR__ . '/../../config/config.inc.php';
    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    // A plugin-local FormID: eight uppercase hex digits in the 24-bit form space, never zero.
    // A raw runtime ID (a non-zero load-order byte, an FE light ID, or an FF form) does not match.
    private const FORM_ID = '/\A00(?!000000)[0-9A-F]{6}\z/';
    private const PLUGIN = '/\A[a-z0-9][a-z0-9 _+.-]{0,254}\z/';
    // As the game's own check: no markup brackets and no C0, DEL or C1 control character. Format characters
    // such as joiners are kept, as localized text can use them.
    private const UNSAFE_TEXT = '/[<>\x{00}-\x{1F}\x{7F}-\x{9F}]/u';
    private const UNSUPPORTED_CODES = ['unknown_method', 'unsupported_runtime'];
    private const INACTIVE_CODES = ['session_mismatch', 'not_in_game'];
    private const REQUEST_KEYS = ['character_id', 'playthrough_id', 'session_id'];
    private const REPLY_REQUIRED = ['playthrough_id', 'plugin', 'refid', 'request_id', 'rid', 'session_id'];
    private const REPLY_OPTIONAL = ['skills', 'spells', 'stats'];
    private const REF_KEYS = ['character_id', 'plugin', 'refid'];
    private const METER_KEYS = ['current', 'maximum'];
    private const SKILL_FIELDS = ['base', 'current', 'name'];
    private const STAT_KEYS = ['health', 'level', 'magicka', 'scale', 'stamina'];
    private const SPELLBOOK_KEYS = ['complete', 'items'];
    private const SPELL_FIELDS = ['base_id', 'casting', 'delivery', 'name', 'plugin'];

    /**
     * Spell casting types the game can name. Null means the game did not say.
     *
     * @var array<string, true>
     */
    private const CASTING = [
        'concentration' => true,
        'fire_and_forget' => true,
        'constant' => true,
    ];

    /**
     * Spell delivery types the game can name. Null means the game did not say.
     *
     * @var array<string, true>
     */
    private const DELIVERY = [
        'self' => true,
        'contact' => true,
        'aimed' => true,
        'target_actor' => true,
        'target_location' => true,
    ];

    /**
     * ActorSkills names, in the order the game reports them.
     *
     * @var array<string, true>
     */
    private const SKILLS = [
        'one_handed' => true,
        'two_handed' => true,
        'archery' => true,
        'block' => true,
        'smithing' => true,
        'heavy_armor' => true,
        'light_armor' => true,
        'pickpocket' => true,
        'lockpicking' => true,
        'sneak' => true,
        'alchemy' => true,
        'speech' => true,
        'alteration' => true,
        'conjuration' => true,
        'destruction' => true,
        'illusion' => true,
        'restoration' => true,
        'enchanting' => true,
    ];

    /**
     * @param Closure(string, array<string, mixed>, int, int): array<string, mixed> $call
     * @param Closure(): (array{playthrough_id: string, session_id: string}|null) $currentSession
     * @param Closure(int): (array{active: bool, refs: list<array{plugin: string, refid: string, character_id: int}>}|null) $identity
     */
    public function __construct(
        private readonly Closure $call,
        private readonly Closure $currentSession,
        private readonly Closure $identity,
    ) {
    }

    /**
     * Creates the reader that asks the game through notify-server and reads the load and the actor link from the database.
     */
    public static function createDefault(): self
    {
        return new self(
            static fn (string $method, array $params, int $timeoutMs, int $deadlineNs): array =>
                GameRpcClient::fromConfig(require self::CONFIG_FILE)->callUntil($method, $params, $timeoutMs, $deadlineNs),
            static fn (): ?array => Playthrough::findActiveSession(),
            static fn (int $characterId): ?array => self::captureIdentity($characterId),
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
     * Reads a body of exactly playthrough_id, session_id and character_id, or null when it is anything else.
     *
     * No plugin, refid, rid or request id is accepted from the browser.
     *
     * @param array<mixed> $query
     * @return array{playthrough_id: string, session_id: string, character_id: int}|null
     */
    public static function request(array $query, string|false $body): ?array
    {
        if ($query !== [] || !is_string($body) || $body === '' || strlen($body) > self::MAX_BODY_BYTES
            || !str_starts_with(ltrim($body), '{')
        ) {
            return null;
        }
        try {
            $values = json_decode($body, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($values) || array_is_list($values) || !self::hasExactKeys($values, self::REQUEST_KEYS)
            || !is_int($values['character_id']) || $values['character_id'] < 1 || $values['character_id'] > self::MAX_CHARACTER_ID
            || !self::isUuid($values['playthrough_id']) || !self::isUuid($values['session_id'])
        ) {
            return null;
        }

        return [
            'playthrough_id' => $values['playthrough_id'],
            'session_id' => $values['session_id'],
            'character_id' => $values['character_id'],
        ];
    }

    /**
     * Removes the internal reason and the actor echo. An unavailable read becomes only {"state":"unavailable"}.
     *
     * stats and skills are always present. spells is present only when this read kept a spellbook.
     *
     * @param array<string, mixed> $read
     * @return array<string, mixed>
     */
    public static function publicBody(array $read): array
    {
        if (($read['state'] ?? '') !== self::AVAILABLE) {
            return ['state' => ($read['state'] ?? '') === self::INACTIVE ? self::INACTIVE : self::UNAVAILABLE];
        }
        $body = [
            'state' => self::AVAILABLE,
            'playthrough_id' => $read['playthrough_id'],
            'session_id' => $read['session_id'],
            'character_id' => $read['character_id'],
            'stats' => (object) ($read['stats'] ?? []),
            'skills' => $read['skills'] ?? [],
        ];
        if (isset($read['spells']) && is_array($read['spells'])) {
            $body['spells'] = $read['spells'];
        }

        return $body;
    }

    /**
     * Asks the game for one NPC's measurements on the requested load.
     *
     * Returns state "available" with the echoed reference and the readings the
     * game actually sent, "inactive" when that playthrough is not the current
     * load, or "unavailable" with "reason" set to one reason constant.
     *
     * @return array<string, mixed>
     */
    public function read(string $playthroughId, string $sessionId, int $characterId): array
    {
        if (!self::isUuid($playthroughId) || !self::isUuid($sessionId)
            || $characterId < 1 || $characterId > self::MAX_CHARACTER_ID
        ) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::INVALID_REPLY];
        }
        $scope = ($this->currentSession)();
        if ($scope === null || !self::isUuid($scope['playthrough_id']) || !self::isUuid($scope['session_id'])
            || $scope['playthrough_id'] !== $playthroughId || $scope['session_id'] !== $sessionId
        ) {
            return ['state' => self::INACTIVE];
        }
        $actor = self::resolve($characterId, ($this->identity)($characterId));
        if (isset($actor['reason'])) {
            return ['state' => self::UNAVAILABLE, 'reason' => $actor['reason']];
        }
        $scope['request_id'] = self::newRequestId();
        $scope['plugin'] = $actor['plugin'];
        $scope['refid'] = $actor['refid'];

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

        $measured = self::project($reply, $scope);
        if ($measured === null) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::INVALID_REPLY];
        }
        $current = ($this->currentSession)();
        if ($current === null || $current['playthrough_id'] !== $scope['playthrough_id']
            || $current['session_id'] !== $scope['session_id']
        ) {
            return ['state' => self::INACTIVE];
        }
        $again = self::resolve($characterId, ($this->identity)($characterId));
        if (isset($again['reason']) || $again['plugin'] !== $scope['plugin'] || $again['refid'] !== $scope['refid']) {
            return ['state' => self::UNAVAILABLE, 'reason' => self::IDENTITY_CHANGED];
        }

        return $measured + ['character_id' => $characterId];
    }

    /**
     * Returns the one canonical plugin and refid of an active managed NPC, or a reason constant when there is none.
     *
     * NpcTravel names the NPC it moves the same way this read does.
     *
     * @return array{plugin: string, refid: string}|array{reason: string}
     */
    public static function liveActor(int $characterId): array
    {
        return self::resolve($characterId, self::captureIdentity($characterId));
    }

    /**
     * Reads the NPC and its actor links once, without locking or writing.
     *
     * A link whose key now belongs to another character is kept with that
     * other id, so the resolver can refuse it.
     *
     * @return array{active: bool, refs: list<array{plugin: string, refid: string, character_id: int}>}|null
     */
    private static function captureIdentity(int $characterId): ?array
    {
        $npc = Npc::findByCharacterId($characterId);
        if ($npc === null || $npc->getCharacterId() !== $characterId) {
            return null;
        }
        $metadata = $npc->getMetadata();
        $refs = [];
        foreach (NpcActor::findByCharacterId($characterId) as $actor) {
            $plugin = $actor->getPlugin();
            $refId = $actor->getRefId();
            $linked = NpcActor::findByPluginAndRefId($plugin, $refId);
            $owner = count($linked) === 1 ? $linked[0]->getCharacterId() : 0;
            $refs[] = ['plugin' => $plugin, 'refid' => $refId, 'character_id' => $owner];
        }

        return [
            'active' => is_array($metadata) && ($metadata['active'] ?? null) === true,
            'refs' => $refs,
        ];
    }

    /**
     * Returns the one canonical plugin and refid, or a reason when the link is not that.
     *
     * Runtime rows with an empty plugin are aliases. They are not sent. A
     * stored reference that is neither a canonical placed ref nor such an
     * alias is ambiguous, as are zero or several placed refs.
     *
     * @param array{active: bool, refs: list<array{plugin: string, refid: string, character_id: int}>}|null $identity
     * @return array{plugin: string, refid: string}|array{reason: string}
     */
    private static function resolve(int $characterId, ?array $identity): array
    {
        if ($identity === null) {
            return ['reason' => self::NOT_FOUND];
        }
        if (!self::hasExactKeys($identity, ['active', 'refs']) || !is_bool($identity['active'])
            || !is_array($identity['refs']) || !array_is_list($identity['refs'])
        ) {
            return ['reason' => self::AMBIGUOUS];
        }
        $canonical = [];
        foreach ($identity['refs'] as $ref) {
            if (!is_array($ref) || !self::hasExactKeys($ref, self::REF_KEYS)
                || !is_int($ref['character_id']) || !is_string($ref['plugin']) || !is_string($ref['refid'])
            ) {
                return ['reason' => self::AMBIGUOUS];
            }
            if ($ref['character_id'] !== $characterId) {
                return ['reason' => self::WRONG_NPC];
            }
            if (self::isPlayerRef($ref['refid'])) {
                return ['reason' => self::PLAYER];
            }
            if (self::isRuntimeAlias($ref['plugin'], $ref['refid'])) {
                continue;
            }
            if (!self::isCanonicalRef($ref['plugin'], $ref['refid'])) {
                return ['reason' => self::AMBIGUOUS];
            }
            $canonical[$ref['plugin'] . "\0" . $ref['refid']] = ['plugin' => $ref['plugin'], 'refid' => $ref['refid']];
        }
        if (count($canonical) !== 1) {
            return ['reason' => self::AMBIGUOUS];
        }
        if (!$identity['active']) {
            return ['reason' => self::NOT_ACTIVE];
        }

        return array_values($canonical)[0];
    }

    /**
     * Returns the public measurements, or null when the answer is not the exact scoped shape.
     *
     * @param array<string, mixed> $reply
     * @param array{playthrough_id: string, session_id: string, request_id: string, plugin: string, refid: string} $scope
     * @return array<string, mixed>|null
     */
    private static function project(array $reply, array $scope): ?array
    {
        if (!self::allowsReplyKeys($reply)
            || $reply['playthrough_id'] !== $scope['playthrough_id'] || $reply['session_id'] !== $scope['session_id']
            || $reply['request_id'] !== $scope['request_id'] || $reply['plugin'] !== $scope['plugin']
            || $reply['refid'] !== $scope['refid'] || !is_string($reply['rid'])
        ) {
            return null;
        }
        $rid = RuntimeId::tryParse($reply['rid']);
        if ($rid === null || $reply['rid'] !== $rid->value || $rid->isPlayer() || $rid->isRuntime()
            || $rid->localFormId() !== $scope['refid']
        ) {
            return null;
        }
        $stats = self::stats(array_key_exists('stats', $reply) ? $reply['stats'] : []);
        $skills = self::skills(array_key_exists('skills', $reply) ? $reply['skills'] : []);
        $spellbook = self::spellbook(array_key_exists('spells', $reply) ? $reply['spells'] : null);
        if ($stats === null || $skills === null || $spellbook === null) {
            return null;
        }
        $measured = [
            'state' => self::AVAILABLE,
            'playthrough_id' => $scope['playthrough_id'],
            'session_id' => $scope['session_id'],
            'request_id' => $scope['request_id'],
            'plugin' => $scope['plugin'],
            'refid' => $scope['refid'],
            'rid' => $rid->value,
        ];
        if ($stats !== []) {
            $measured['stats'] = $stats;
        }
        if ($skills !== []) {
            $measured['skills'] = $skills;
        }
        if ($spellbook !== false) {
            $measured['spells'] = $spellbook;
        }

        return $measured;
    }

    /**
     * @param array<mixed> $reply
     */
    private static function allowsReplyKeys(array $reply): bool
    {
        $present = array_map('strval', array_keys($reply));
        sort($present);
        foreach (self::REPLY_REQUIRED as $key) {
            if (!in_array($key, $present, true)) {
                return false;
            }
        }

        return array_diff($present, [...self::REPLY_REQUIRED, ...self::REPLY_OPTIONAL]) === [];
    }

    /**
     * @param mixed $stats Absent, null and {} all mean no readings. A list or an unknown key is refused.
     * @return array<string, mixed>|null
     */
    private static function stats(mixed $stats): ?array
    {
        if ($stats === null || $stats === []) {
            return [];
        }
        if (!is_array($stats) || array_is_list($stats)) {
            return null;
        }
        $present = array_map('strval', array_keys($stats));
        sort($present);
        if (array_diff($present, self::STAT_KEYS) !== []) {
            return null;
        }
        $projected = [];
        if (array_key_exists('level', $stats) && $stats['level'] !== null) {
            if (!self::isWhole($stats['level'], 1, self::MAX_LEVEL)) {
                return null;
            }
            $projected['level'] = $stats['level'];
        }
        if (array_key_exists('scale', $stats) && $stats['scale'] !== null) {
            if (!self::isFiniteNumber($stats['scale'], 0, self::MAX_SCALE) || $stats['scale'] <= 0) {
                return null;
            }
            $projected['scale'] = $stats['scale'];
        }
        foreach (['health', 'magicka', 'stamina'] as $meter) {
            if (!array_key_exists($meter, $stats) || $stats[$meter] === null) {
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
     * Keeps only the eighteen known skills. An unknown name or a duplicate refuses the whole answer.
     *
     * Null base and current are left out. Missing skills are not filled in.
     *
     * @param mixed $skills
     * @return list<array{name: string, base?: int|float, current?: int|float}>|null
     */
    private static function skills(mixed $skills): ?array
    {
        if ($skills === null || $skills === []) {
            return [];
        }
        if (!is_array($skills) || !array_is_list($skills)) {
            return null;
        }
        $byName = [];
        foreach ($skills as $skill) {
            if (!is_array($skill) || array_is_list($skill) || !array_key_exists('name', $skill)
                || !is_string($skill['name']) || !isset(self::SKILLS[$skill['name']]) || isset($byName[$skill['name']])
            ) {
                return null;
            }
            $present = array_map('strval', array_keys($skill));
            sort($present);
            if (array_diff($present, self::SKILL_FIELDS) !== []) {
                return null;
            }
            $row = ['name' => $skill['name']];
            foreach (['base', 'current'] as $field) {
                if (!array_key_exists($field, $skill) || $skill[$field] === null) {
                    continue;
                }
                if (!self::isFiniteNumber($skill[$field], -self::MAX_SKILL, self::MAX_SKILL)) {
                    return null;
                }
                $row[$field] = $skill[$field];
            }
            $byName[$skill['name']] = $row;
        }
        $projected = [];
        foreach (array_keys(self::SKILLS) as $name) {
            if (isset($byName[$name]) && count($byName[$name]) > 1) {
                $projected[] = $byName[$name];
            }
        }

        return $projected;
    }

    /**
     * Projects one spellbook, or false when the game left spells out.
     *
     * Null and a missing field both mean this game did not send spells, so the
     * stats and skills still count. complete true with items [] means no spells
     * are known. complete false means the list is only part of what the game
     * found, and that part may be empty. A malformed book refuses the answer.
     *
     * @return array{complete: bool, items: list<array{name: string, plugin: string, base_id: string, casting: string|null, delivery: string|null}>}|false|null
     */
    private static function spellbook(mixed $spells): array|false|null
    {
        if ($spells === null) {
            return false;
        }
        if (!is_array($spells) || array_is_list($spells) || !self::hasExactKeys($spells, self::SPELLBOOK_KEYS)
            || !is_bool($spells['complete']) || !is_array($spells['items']) || !array_is_list($spells['items'])
            || count($spells['items']) > self::MAX_SPELLS
        ) {
            return null;
        }
        $items = [];
        $seen = [];
        foreach ($spells['items'] as $item) {
            if (!is_array($item) || array_is_list($item) || !self::hasExactKeys($item, self::SPELL_FIELDS)
                || !self::isSpellName($item['name']) || !is_string($item['plugin']) || !self::isCanonicalPlugin($item['plugin'])
                || !is_string($item['base_id']) || preg_match(self::FORM_ID, $item['base_id']) !== 1
                || !self::isSpellEnum($item['casting'], self::CASTING)
                || !self::isSpellEnum($item['delivery'], self::DELIVERY)
            ) {
                return null;
            }
            $key = $item['plugin'] . "\0" . $item['base_id'];
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            $items[] = [
                'name' => $item['name'],
                'plugin' => $item['plugin'],
                'base_id' => $item['base_id'],
                'casting' => $item['casting'],
                'delivery' => $item['delivery'],
            ];
        }

        return ['complete' => $spells['complete'], 'items' => $items];
    }

    /**
     * Tells whether the value is one of the named spell enums, or null when the game did not say.
     *
     * @param array<string, true> $allowed
     */
    private static function isSpellEnum(mixed $value, array $allowed): bool
    {
        return $value === null || (is_string($value) && isset($allowed[$value]));
    }

    /**
     * Tells whether the value is non-blank plain strict UTF-8 of at most the spell-name bound, in bytes.
     */
    private static function isSpellName(mixed $value): bool
    {
        // preg_match fails (false) on malformed UTF-8, overlong forms and surrogates included, refused like unsafe text.
        return is_string($value) && trim($value) !== '' && strlen($value) <= self::MAX_SPELL_NAME_BYTES
            && preg_match(self::UNSAFE_TEXT, $value) === 0;
    }

    /**
     * Tells whether the stored plugin and local FormID are the one form the game can be asked for.
     */
    private static function isCanonicalRef(string $plugin, string $refId): bool
    {
        return self::isCanonicalPlugin($plugin) && preg_match(self::FORM_ID, $refId) === 1 && $refId !== RuntimeId::PLAYER;
    }

    /**
     * Tells whether the plugin is already in the canonical form this server stores.
     */
    private static function isCanonicalPlugin(string $plugin): bool
    {
        return $plugin !== '' && CrosshairDescription::canonicalPlugin($plugin) === $plugin
            && preg_match(self::PLUGIN, $plugin) === 1;
    }

    /**
     * Tells whether the row is a runtime alias: an empty plugin and an FF reference, never the player.
     */
    private static function isRuntimeAlias(string $plugin, string $refId): bool
    {
        if ($plugin !== '') {
            return false;
        }
        $rid = RuntimeId::tryParse($refId);

        return $rid !== null && $refId === $rid->value && $rid->isRuntime() && !$rid->isPlayer();
    }

    /**
     * Tells whether the stored refid is the player's reference, in canonical form or a short spelling of it.
     */
    private static function isPlayerRef(string $refId): bool
    {
        $rid = RuntimeId::tryParse($refId);

        return $rid !== null && $rid->isPlayer();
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
     * @param array<mixed> $value
     * @param list<string> $keys Sorted.
     */
    private static function hasExactKeys(array $value, array $keys): bool
    {
        $present = array_map('strval', array_keys($value));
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
