<?php

/**
 * Checks the game's bgl.npc.rules body before anything is looked up or stored.
 *
 * The body names the active playthrough, its current load session, the
 * targeted NPC by runtime ID, and the Background Life rules to set on that
 * NPC. Rule names come from a fixed server-side list; each maps to one
 * per-NPC bgl.* setting. On/Off rules take true or false, the mode rules
 * take one of their listed words. An empty rules object changes nothing and
 * only reads the NPC's current rules. Every other shape is refused, and the
 * refusal never repeats a sent value.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use JsonException;
use stdClass;

final class BglNpcRulesRequest
{
    public const TYPE = 'bgl.npc.rules';

    // Every rule set at once, with the ids and the type, fits well within 1 KiB.
    public const MAX_BODY_BYTES = 1024;

    // The root object, then the rules object, then its plain values.
    private const MAX_JSON_DEPTH = 3;

    // The only keys a request may have; all are required.
    private const KEYS = ['type', 'playthrough_id', 'session_id', 'rid', 'rules'];

    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    // The rule names the game may send, each with the per-NPC setting it writes.
    public const RULES = [
        'enabled' => ConfigManager::BGL_ENABLED,
        'letters' => ConfigManager::BGL_LETTERS,
        'auto_actions' => ConfigManager::BGL_AUTO_ACTIONS,
        'track_hourly' => ConfigManager::BGL_TRACK_HOURLY,
        'dialogue_return_home' => ConfigManager::BGL_DIALOGUE_RETURN_HOME,
        'schedule' => ConfigManager::BGL_SCHEDULE,
        'control' => ConfigManager::BGL_CONTROL,
        'relation' => ConfigManager::BGL_RELATION,
        'economy' => ConfigManager::BGL_ECONOMY,
    ];

    // The mode rules and the words each accepts. A rule not listed here is On or Off.
    private const CHOICES = [
        'schedule' => ConfigManager::BGL_SCHEDULES,
        'control' => ConfigManager::BGL_CONTROLS,
        'relation' => ConfigManager::BGL_RELATIONS,
        'economy' => ConfigManager::BGL_ECONOMIES,
    ];

    /**
     * Keeps a request that fromJson() already checked.
     *
     * @param array<string, bool|string> $rules Rule name => new value, in the order sent.
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly string $sessionId,
        public readonly string $rid,
        public readonly array $rules,
    ) {
    }

    /**
     * Reads one raw JSON body into a request, or refuses it.
     *
     * The ids are lowercase UUIDs, the rid is a FormID the game sends for an
     * actor (never the player), and each rule is a known name with a value of
     * its kind. Unknown keys, missing keys and wrong types are refused.
     *
     * @throws InvalidArgumentException When the body is not an exact request.
     */
    public static function fromJson(string $body): self
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('bad_request');
        }
        try {
            // Objects stay objects, so an empty rules object is told apart from a list.
            $decoded = json_decode($body, false, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('bad_request', 0, $exception);
        }
        if (!$decoded instanceof stdClass) {
            throw new InvalidArgumentException('bad_request');
        }
        $fields = get_object_vars($decoded);
        $keys = array_keys($fields);
        if (array_diff($keys, self::KEYS) !== [] || array_diff(self::KEYS, $keys) !== []
            || $fields['type'] !== self::TYPE
        ) {
            throw new InvalidArgumentException('bad_request');
        }
        $playthroughId = $fields['playthrough_id'];
        $sessionId = $fields['session_id'];
        if (!is_string($playthroughId) || preg_match(self::UUID_PATTERN, $playthroughId) !== 1
            || !is_string($sessionId) || preg_match(self::UUID_PATTERN, $sessionId) !== 1
        ) {
            throw new InvalidArgumentException('bad_request');
        }
        $rid = RuntimeId::tryParse($fields['rid']);
        if ($rid === null || $rid->isPlayer()) {
            throw new InvalidArgumentException('bad_request');
        }

        return new self($playthroughId, $sessionId, $rid->value, self::rules($fields['rules']));
    }

    /**
     * Returns the per-NPC setting key of one known rule name.
     */
    public static function settingOf(string $rule): string
    {
        return self::RULES[$rule] ?? throw new InvalidArgumentException('bad_request');
    }

    /**
     * Checks the rules object: known names only, each with a value of its own kind.
     *
     * @return array<string, bool|string>
     * @throws InvalidArgumentException When a name is unknown or a value does not fit.
     */
    private static function rules(mixed $rules): array
    {
        if (!$rules instanceof stdClass) {
            throw new InvalidArgumentException('bad_request');
        }
        $checked = [];
        foreach (get_object_vars($rules) as $rule => $value) {
            $rule = (string) $rule;
            if (!array_key_exists($rule, self::RULES)) {
                throw new InvalidArgumentException('bad_request');
            }
            $choices = self::CHOICES[$rule] ?? null;
            if ($choices === null && !is_bool($value)) {
                throw new InvalidArgumentException('bad_request');
            }
            if ($choices !== null && (!is_string($value) || !in_array($value, $choices, true))) {
                throw new InvalidArgumentException('bad_request');
            }
            $checked[$rule] = $value;
        }

        return $checked;
    }
}
