<?php

/**
 * Checks the game's quest progress report (POST /api/v1/quests/progress, version 1) and holds it in canonical form.
 *
 *   {"type": "live"|"snapshot", "version": 1, "playthrough_id", "session_id", "gamets", "gametm", "watch_version",
 *    "add":    [0..512 x {"kind": "quest_stage", "quest": {"plugin", "form_id", "editor_id"}, "stage", "log_entry", "aliases": {}}
 *                       | {"kind": "actor_death", "actor": {"plugin", "form_id"}}
 *                       | {"kind": "hold_owner", "hold": {"plugin", "form_id", "editor_id"}, "owner": "imperial"|"sons"}
 *                       | {"kind": "hold_jarl", "hold": {"plugin", "form_id", "editor_id"}, "jarl": {"plugin", "form_id"}|null}
 *                       | {"kind": "house_owned", "house": {"plugin", "form_id", "editor_id"}}
 *                       | {"kind": "hold_bounty", "hold": {"plugin", "form_id", "editor_id"}, "bounty": 0..2147483647}],
 *    "remove": [quest_stage items without log_entry and aliases | actor_death items]}
 *
 * A form is named by the plugin that first defines it and its local form ID,
 * as in vanilla quest decisions; the ID is kept as six upper-case hex digits.
 * A live report adds 1 to 16 items and removes none. A snapshot adds and
 * removes at most 512 items together. An item repeated in one report counts
 * once. Every key is required except remove, log_entry and aliases, no other
 * key is allowed, and a key may not repeat. The report holds no quest text.
 * A hold_owner item says a Civil War hold location is now held by that side
 * (the game's CWOwner keyword data 1 or 2); it is kept with the side's number
 * as its stage. A hold's past owners are history, so hold_owner is never
 * removed and a remove item of that kind refuses the report.
 * A hold_jarl item says which actor sits as a hold's Jarl now (null: none
 * does). It is history too, so it may not be removed; it has no stage. The
 * Jarl is kept in aliases. A house_owned item says the player owns a
 * house's interior cell, and a hold_bounty item the player's bounty in a hold
 * now (kept in aliases); neither may be removed.
 */
declare(strict_types=1);

namespace Chim\Managers\QuestEngine;

use Chim\Managers\OghmaManager\OghmaUpdateRules;
use InvalidArgumentException;
use JsonException;

final class QuestProgressRequest
{
    public const VERSION = 1;
    public const TYPE_LIVE = 'live';
    public const TYPE_SNAPSHOT = 'snapshot';
    public const MAX_BODY_BYTES = 65536;
    public const MAX_LIVE_ITEMS = 16;
    public const MAX_SNAPSHOT_ITEMS = 512;
    public const MAX_ALIASES = 8;
    // A hold's sitting Jarl, as the game reports it.
    public const KIND_HOLD_JARL = 'hold_jarl';
    // The player's bounty in a hold, as the game reports it; the house kind is OghmaUpdateRules::KIND_HOUSE_OWNED.
    public const KIND_HOLD_BOUNTY = 'hold_bounty';
    public const MAX_BOUNTY = 2147483647;
    private const MAX_GAME_TIME = 9007199254740991;
    private const MAX_JSON_DEPTH = 8;
    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    private const PLUGIN_PATTERN = '/\A[^\x00-\x1F\x7F<>:"\/\\\\|?*]{1,251}\.(?:esm|esp|esl)\z/i';
    private const FORM_ID_PATTERN = '/\A[0-9A-Fa-f]{1,6}\z/';
    private const EDITOR_ID_PATTERN = '/\A[A-Za-z0-9_]{1,128}\z/';
    private const ALIAS_PATTERN = '/\A[A-Za-z0-9_]{1,64}\z/';
    private const VERSION_PATTERN = '/\A[0-9a-f]{16}\z/';
    // A JSON string, escapes included, followed by a colon: one object key.
    private const KEY_TOKEN_PATTERN = '/"(?:[^"\\\\]|\\\\.)*"\s*:/';

    /**
     * @param list<array{kind: string, plugin: string, form_id: string, editor_id: ?string, stage: ?int, log_entry: ?int, aliases: array<string, array{plugin: string, form_id: string, name: string}>}> $add
     * @param list<array{kind: string, plugin: string, form_id: string, stage: ?int}> $remove
     */
    private function __construct(
        public readonly string $type,
        public readonly string $playthroughId,
        public readonly string $sessionId,
        public readonly int $gamets,
        public readonly int $gametm,
        public readonly string $watchVersion,
        public readonly array $add,
        public readonly array $remove,
    ) {
    }

    /**
     * Checks a raw JSON body and returns the report it describes.
     *
     * @throws InvalidArgumentException When the body is not exactly one valid version 1 report.
     */
    public static function fromJson(string $body): self
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES) {
            throw self::invalid();
        }
        try {
            $decoded = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }
        if (!self::isObject($decoded)) {
            throw self::invalid();
        }
        // json_decode keeps only the last copy of a repeated key, so the keys written are counted too.
        if (preg_match_all(self::KEY_TOKEN_PATTERN, $body) !== self::countKeys($decoded)) {
            throw self::invalid();
        }
        self::requireKeys($decoded, ['type', 'version', 'playthrough_id', 'session_id', 'gamets', 'gametm', 'watch_version', 'add'], ['remove']);
        $type = $decoded['type'];
        if (!in_array($type, [self::TYPE_LIVE, self::TYPE_SNAPSHOT], true) || $decoded['version'] !== self::VERSION
            || !self::isUuid($decoded['playthrough_id']) || !self::isUuid($decoded['session_id'])
            || !self::isGameTime($decoded['gamets']) || !self::isGameTime($decoded['gametm'])
            || !is_string($decoded['watch_version']) || preg_match(self::VERSION_PATTERN, $decoded['watch_version']) !== 1
            || !is_array($decoded['add']) || !array_is_list($decoded['add'])
        ) {
            throw self::invalid();
        }
        $remove = $decoded['remove'] ?? [];
        if (!is_array($remove) || !array_is_list($remove)) {
            throw self::invalid();
        }
        $count = count($decoded['add']) + count($remove);
        if ($type === self::TYPE_LIVE && ($remove !== [] || $decoded['add'] === [] || count($decoded['add']) > self::MAX_LIVE_ITEMS)) {
            throw self::invalid();
        }
        if ($type === self::TYPE_SNAPSHOT && $count > self::MAX_SNAPSHOT_ITEMS) {
            throw self::invalid();
        }

        return new self(
            $type,
            $decoded['playthrough_id'],
            $decoded['session_id'],
            $decoded['gamets'],
            $decoded['gametm'],
            $decoded['watch_version'],
            self::unique(array_map(static fn (mixed $item): array => self::item($item, true), $decoded['add'])),
            self::unique(array_map(static fn (mixed $item): array => self::item($item, false), $remove)),
        );
    }

    /**
     * Returns the key of one item: its kind, form and stage. Alias fills and the journal entry are not part of it.
     *
     * @param array{kind: string, plugin: string, form_id: string, stage: ?int} $item
     */
    public static function itemKey(array $item): string
    {
        return $item['kind'] . '|' . strtolower($item['plugin']) . '|' . $item['form_id'] . '|' . ($item['stage'] ?? -1);
    }

    /**
     * Checks one item and returns it flattened.
     *
     * @return array{kind: string, plugin: string, form_id: string, editor_id: ?string, stage: ?int, log_entry: ?int, aliases: array<string, array{plugin: string, form_id: string, name: string}>}
     */
    private static function item(mixed $item, bool $adding): array
    {
        if (!self::isObject($item)) {
            throw self::invalid();
        }
        $kind = $item['kind'] ?? null;
        if ($kind === 'actor_death') {
            self::requireKeys($item, ['kind', 'actor']);
            $actor = self::form($item['actor']);

            return ['kind' => $kind, ...$actor, 'editor_id' => null, 'stage' => null, 'log_entry' => null, 'aliases' => []];
        }
        if ($kind === OghmaUpdateRules::KIND_HOLD_OWNER) {
            if (!$adding) {
                throw self::invalid();
            }
            self::requireKeys($item, ['kind', 'hold', 'owner']);
            $hold = $item['hold'];
            if (!self::isObject($hold)) {
                throw self::invalid();
            }
            self::requireKeys($hold, ['plugin', 'form_id', 'editor_id']);
            $form = self::form(['plugin' => $hold['plugin'], 'form_id' => $hold['form_id']]);
            $owner = $item['owner'];
            if (!is_string($hold['editor_id']) || preg_match(self::EDITOR_ID_PATTERN, $hold['editor_id']) !== 1
                || !is_string($owner) || !isset(OghmaUpdateRules::HOLD_OWNERS[$owner])
            ) {
                throw self::invalid();
            }

            return ['kind' => $kind, ...$form, 'editor_id' => $hold['editor_id'], 'stage' => OghmaUpdateRules::HOLD_OWNERS[$owner],
                'log_entry' => null, 'aliases' => []];
        }
        if ($kind === self::KIND_HOLD_JARL || $kind === self::KIND_HOLD_BOUNTY || $kind === OghmaUpdateRules::KIND_HOUSE_OWNED) {
            if (!$adding) {
                throw self::invalid();
            }

            return self::worldItem($item);
        }
        if ($kind !== 'quest_stage') {
            throw self::invalid();
        }
        self::requireKeys($item, ['kind', 'quest', 'stage'], $adding ? ['log_entry', 'aliases'] : []);
        $quest = $item['quest'];
        if (!self::isObject($quest)) {
            throw self::invalid();
        }
        self::requireKeys($quest, ['plugin', 'form_id', 'editor_id']);
        $form = self::form(['plugin' => $quest['plugin'], 'form_id' => $quest['form_id']]);
        $stage = $item['stage'];
        $logEntry = $item['log_entry'] ?? null;
        if (!is_string($quest['editor_id']) || preg_match(self::EDITOR_ID_PATTERN, $quest['editor_id']) !== 1
            || !is_int($stage) || $stage < 0 || $stage > 65535
            || ($logEntry !== null && (!is_int($logEntry) || $logEntry < 0 || $logEntry > 255))
        ) {
            throw self::invalid();
        }

        return [
            'kind' => $kind, ...$form, 'editor_id' => $quest['editor_id'], 'stage' => $stage, 'log_entry' => $logEntry,
            'aliases' => self::aliases($item['aliases'] ?? []),
        ];
    }

    /**
     * Checks a hold_jarl, hold_bounty or house_owned item: a located form with its editor ID and the kind's one value
     * (the sitting Jarl's placed reference or null, the bounty, nothing for a house), kept in aliases.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function worldItem(array $item): array
    {
        $kind = $item['kind'];
        $subjectKey = $kind === OghmaUpdateRules::KIND_HOUSE_OWNED ? 'house' : 'hold';
        $valueKey = match ($kind) {
            self::KIND_HOLD_JARL => 'jarl',
            self::KIND_HOLD_BOUNTY => 'bounty',
            default => null,
        };
        self::requireKeys($item, $valueKey === null ? ['kind', $subjectKey] : ['kind', $subjectKey, $valueKey]);
        $subject = $item[$subjectKey];
        if (!self::isObject($subject)) {
            throw self::invalid();
        }
        self::requireKeys($subject, ['plugin', 'form_id', 'editor_id']);
        if (!is_string($subject['editor_id']) || preg_match(self::EDITOR_ID_PATTERN, $subject['editor_id']) !== 1) {
            throw self::invalid();
        }
        $aliases = [];
        if ($kind === self::KIND_HOLD_JARL) {
            $aliases['jarl'] = $item['jarl'] === null ? null : self::form($item['jarl']);
        } elseif ($kind === self::KIND_HOLD_BOUNTY) {
            if (!is_int($item['bounty']) || $item['bounty'] < 0 || $item['bounty'] > self::MAX_BOUNTY) {
                throw self::invalid();
            }
            $aliases['bounty'] = $item['bounty'];
        }

        return ['kind' => $kind, ...self::form(['plugin' => $subject['plugin'], 'form_id' => $subject['form_id']]),
            'editor_id' => $subject['editor_id'], 'stage' => null, 'log_entry' => null, 'aliases' => $aliases];
    }

    /**
     * Checks alias fills: at most MAX_ALIASES names, each a form with a one-line display name.
     *
     * @return array<string, array{plugin: string, form_id: string, name: string}>
     */
    private static function aliases(mixed $aliases): array
    {
        if ($aliases === []) {
            return [];
        }
        if (!self::isObject($aliases) || count($aliases) > self::MAX_ALIASES) {
            throw self::invalid();
        }
        $checked = [];
        foreach ($aliases as $name => $fill) {
            if (!is_string($name) || preg_match(self::ALIAS_PATTERN, $name) !== 1 || !self::isObject($fill)) {
                throw self::invalid();
            }
            self::requireKeys($fill, ['plugin', 'form_id', 'name']);
            $display = $fill['name'];
            if (!is_string($display) || !mb_check_encoding($display, 'UTF-8') || mb_strlen($display, 'UTF-8') > 128
                || preg_match('/[\x00-\x1F\x7F]/', $display) === 1
            ) {
                throw self::invalid();
            }
            $checked[$name] = [...self::form(['plugin' => $fill['plugin'], 'form_id' => $fill['form_id']]), 'name' => $display];
        }

        return $checked;
    }

    /**
     * Checks a form and returns it with its local form ID as six upper-case hex digits.
     *
     * @return array{plugin: string, form_id: string}
     */
    private static function form(mixed $form): array
    {
        if (!self::isObject($form)) {
            throw self::invalid();
        }
        self::requireKeys($form, ['plugin', 'form_id']);
        $plugin = $form['plugin'];
        $formId = $form['form_id'];
        if (!is_string($plugin) || preg_match(self::PLUGIN_PATTERN, $plugin) !== 1
            || !is_string($formId) || preg_match(self::FORM_ID_PATTERN, $formId) !== 1 || hexdec($formId) < 1
        ) {
            throw self::invalid();
        }

        return ['plugin' => $plugin, 'form_id' => sprintf('%06X', hexdec($formId))];
    }

    /**
     * Keeps the first of items with the same key.
     *
     * @template T of array
     * @param list<T> $items
     * @return list<T>
     */
    private static function unique(array $items): array
    {
        $seen = [];
        $kept = [];
        foreach ($items as $item) {
            $key = self::itemKey($item);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * Requires exactly these keys, plus any of the optional ones.
     *
     * @param array<string, mixed> $value
     * @param list<string> $required
     * @param list<string> $optional
     */
    private static function requireKeys(array $value, array $required, array $optional = []): void
    {
        if (array_diff($required, array_keys($value)) !== [] || array_diff(array_keys($value), [...$required, ...$optional]) !== []) {
            throw self::invalid();
        }
    }

    /**
     * Tells whether a decoded value is a JSON object (an associative array, or an empty one).
     */
    private static function isObject(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    /**
     * Tells whether a value is a lower-case UUID.
     */
    private static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID_PATTERN, $value) === 1;
    }

    /**
     * Tells whether a value is a game time the server stores.
     */
    private static function isGameTime(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_GAME_TIME;
    }

    /**
     * Counts every object key in a decoded value, at any depth.
     */
    private static function countKeys(mixed $value): int
    {
        if (!is_array($value)) {
            return 0;
        }
        $count = array_is_list($value) ? 0 : count($value);
        foreach ($value as $child) {
            $count += self::countKeys($child);
        }

        return $count;
    }

    /**
     * Returns the one refusal every malformed report gets.
     */
    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('The quest progress report is not valid.');
    }
}
