<?php

/**
 * Checks a small sample of the items the actors around the answering NPC have equipped, and words it for the prompt.
 *
 * The game may send the sample with the player's original direct line. It is
 * bound to that exact turn the same way as the actor level reading: the same
 * listener, session, chain and game time, and only actors that the line lists
 * once in actors.present (never the player or the answering NPC). A sample
 * that does not fit that turn, or whose outer shape is wrong, is dropped as a
 * whole; the line goes on without it. A single bad item is only left out.
 *
 * A sample is never a full inventory. An actor with no usable item gets no
 * line at all, so the prompt never claims that someone has nothing equipped.
 *
 * Nothing is stored. The request itself, the actor roster and the action
 * choices keep everything they had.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Core\Entities\System\ItemDescription;
use Chim\Managers\CharacterManager\SkillObservation;
use Chim\Managers\PromptManager\PromptContextSelection;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\CrosshairDescription;
use JsonException;
use stdClass;
use Throwable;

final class NearbyEquippedItems {
    public const FIELD = 'nearby_equipped_items';
    private const FIELDS = ['owner_rid', 'session_id', 'chain_id', 'gamets', 'gametm', 'targets'];
    private const TURN_FIELDS = ['session_id', 'chain_id', 'gamets', 'gametm'];
    private const TARGET_FIELDS = ['rid', 'items'];
    private const ITEM_FIELDS = ['name', 'base_rid', 'base_plugin'];
    private const MAX_TARGETS = 8;
    // Rows the game may send per actor, the same cap as the other short samples; a longer list drops the whole sample.
    // DialogueTargetEquipment uses the same cap for the addressed NPC.
    public const MAX_ITEMS = 8;
    private const MAX_JSON_BYTES = 16384;
    private const MAX_TURN_ID_BYTES = 128;
    private const MAX_NAME_BYTES = 384;
    private const MAX_NAME_CHARS = 80;
    private const MAX_DESCRIPTION_CHARS = 160;
    // Longest escaped text one actor's line may have; names are placed first, descriptions only in what is left.
    private const MAX_TEXT_CHARS = 1600;

    /**
     * Binds the original direct player line: its listener, turn stamps and the actors it lists once as present.
     *
     * The checks are those of the actor level reading (SkillObservation's direct
     * turn plus the exact player speaker and listener IDs), so both samples
     * accept the same lines.
     *
     * @return array<string, mixed>|null
     */
    public static function binding(array $input): ?array {
        $binding = SkillObservation::binding($input);
        if (($input['type'] ?? null) !== 'dialogue.request' || $binding === null
            || ($input['dialogue']['speaker_rid'] ?? null) !== RuntimeId::PLAYER
            || ($input['routing']['listener_rid'] ?? null) !== $binding['owner_rid']) {
            return null;
        }
        $binding['scene'] = self::presentActors($input, $binding['owner_rid']);
        return $binding;
    }

    /**
     * Returns the checked sample of the original direct line, or null so the line goes on without it.
     *
     * $sample is the value as the request decoded it (an object or an array); only when it is not
     * passed at all is the FIELD of the original request read, so an explicit null is rejected and
     * never replaced by another decoding. The result keeps the binding, and the displayed name each
     * sampled actor had in the original line, so a later step can check that the request still
     * belongs to the same turn and still names those actors the same way.
     *
     * The targets are keyed by the actor's canonical runtime ID, but PHP turns a key made only of
     * decimal digits without a leading zero (such as "12345678") into an int. A lookup with the
     * string ID still finds it; a caller that iterates the keys must compare or use them as (string) $rid.
     *
     * @return array{binding: array<string, mixed>, owner_rid: string, targets: array<int|string, list<array<string, mixed>>>,
     *     names: array<int|string, string>}|null
     */
    public static function validate(array $original, mixed $sample = null): ?array {
        if (func_num_args() < 2) {
            $sample = $original[self::FIELD] ?? null;
        }
        $binding = self::binding($original);
        $envelope = self::record($sample, self::FIELDS);
        if ($binding === null || $envelope === null || !self::fitsJsonBound($sample)
            || $envelope['owner_rid'] !== $binding['owner_rid']
            || !is_string($envelope['session_id']) || $envelope['session_id'] === '' || strlen($envelope['session_id']) > self::MAX_TURN_ID_BYTES
            || !is_string($envelope['chain_id']) || $envelope['chain_id'] === '' || strlen($envelope['chain_id']) > self::MAX_TURN_ID_BYTES
            || !is_int($envelope['gamets']) || !is_int($envelope['gametm'])
            || !self::isList($envelope['targets']) || $envelope['targets'] === [] || count($envelope['targets']) > self::MAX_TARGETS) {
            return null;
        }
        foreach (self::TURN_FIELDS as $field) {
            if ($envelope[$field] !== $binding[$field]) {
                return null;
            }
        }

        $targets = [];
        $seen = [];
        foreach ($envelope['targets'] as $row) {
            $target = self::record($row, self::TARGET_FIELDS);
            $rid = $target['rid'] ?? null;
            if ($target === null || !is_string($rid) || !isset($binding['scene'][$rid]) || isset($seen[$rid])
                || !self::isList($target['items']) || count($target['items']) > self::MAX_ITEMS) {
                return null;
            }
            $seen[$rid] = true;
            $items = self::items($target['items']);
            // An actor whose rows were all unusable says nothing about what that actor has equipped.
            if ($items !== []) {
                $targets[$rid] = $items;
            }
        }
        if ($targets === []) {
            return null;
        }
        $names = [];
        foreach ($original['actors']['present'] as $actor) {
            if (is_array($actor) && is_string($actor['rid'] ?? null) && isset($targets[$actor['rid']])) {
                $names[$actor['rid']] = $actor['name'];
            }
        }
        return ['binding' => $binding, 'owner_rid' => $binding['owner_rid'], 'targets' => $targets, 'names' => $names];
    }

    /**
     * Words each sampled actor's items as one escaped line of prompt text, by the actor's runtime ID.
     *
     * The caller decides whether equipment may be shown at all (for example when the
     * nearby actors section is left out) and only calls this when it may. Hidden item
     * names are removed before the catalog is read or anything is written. With
     * $descriptions, the catalog is read once for every exact key, and a name stays
     * when its description is missing, the plugin is not active or the read fails.
     * An actor left with no item is not in the result. The result has the same keys as
     * validate()'s targets, so an all-digit runtime ID is an int key there too.
     *
     * @param array{targets: array<int|string, list<array<string, mixed>>>} $observation A result of validate().
     * @return array<int|string, string>
     */
    public static function project(array $observation, PromptContextSelection $selection, bool $descriptions = false): array {
        $kept = [];
        $keys = [];
        foreach ($observation['targets'] as $rid => $items) {
            foreach ($items as $item) {
                if ($selection->hidesItem($item['name'])) {
                    continue;
                }
                $kept[$rid][] = $item;
                $keys[$item['key']] = $item['catalog_key'];
            }
        }
        $found = $descriptions ? self::readDescriptions($keys) : [];

        $lines = [];
        foreach ($kept as $rid => $items) {
            $lines[$rid] = self::line($items, $found);
        }
        return $lines;
    }

    /**
     * Returns the present actors the line names exactly once by canonical runtime ID, without the player or the owner.
     *
     * Every entry whose ID parses is counted before its name is checked, so a second entry
     * for the same actor, even one with a blank name or a non-canonical spelling of the ID,
     * still makes that actor ambiguous. The keys follow PHP's integer key rule (see validate()).
     *
     * @return array<int|string, true>
     */
    private static function presentActors(array $input, string $ownerRid): array {
        $counts = [];
        $named = [];
        $present = $input['actors']['present'] ?? null;
        foreach (is_array($present) ? $present : [] as $actor) {
            $rid = is_array($actor) ? ($actor['rid'] ?? null) : null;
            $canonical = RuntimeId::tryParse($rid)?->value;
            if ($canonical === null) {
                continue;
            }
            $counts[$canonical] = ($counts[$canonical] ?? 0) + 1;
            $name = $actor['name'] ?? null;
            if ($rid === $canonical && $rid !== '00000000' && $rid !== RuntimeId::PLAYER && $rid !== $ownerRid
                && is_string($name) && trim($name) !== '') {
                $named[$rid] = true;
            }
        }
        // A runtime ID listed twice is ambiguous, so neither entry can receive items.
        return array_filter($named, static fn (int|string $rid): bool => $counts[$rid] === 1, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Keeps the distinct usable items of one actor, in the game's order; any other row is left out.
     *
     * An item needs exactly a name, a base_rid and a base_plugin. The base must be an
     * exact canonical FormID from a plugin (not FF, not zero). The game sends the plugin's
     * file name as the load order spells it, so only its letter case is normalized the
     * way canonicalPlugin() does; padding or any other change leaves the row out.
     * A base_rid already kept is never kept again, even when the repeat names another plugin.
     *
     * DialogueTargetEquipment checks the addressed NPC's own items with it too.
     *
     * @param list<mixed> $rows
     * @return list<array<string, mixed>>
     */
    public static function items(array $rows): array {
        $items = [];
        foreach ($rows as $row) {
            $item = self::record($row, self::ITEM_FIELDS);
            if ($item === null) {
                continue;
            }
            $name = $item['name'];
            $base = RuntimeId::tryParse($item['base_rid']);
            $plugin = CrosshairDescription::canonicalPlugin($item['base_plugin']);
            if (!is_string($name) || strlen($name) > self::MAX_NAME_BYTES || !mb_check_encoding($name, 'UTF-8')
                || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $name) !== 0 || preg_match('/\A[\s\p{Z}]*\z/u', $name) !== 0
                || $base === null || $base->value !== $item['base_rid'] || $base->isRuntime() || $base->value === '00000000'
                || $plugin === null || $plugin !== mb_strtolower($item['base_plugin'])
                || (str_ends_with($plugin, '.esl') && !$base->isLight())) {
                continue;
            }
            if (isset($items[$base->value])) {
                continue;
            }
            $key = $base->pluginPrefix() . '|' . $plugin . '|' . $base->localFormId();
            $items[$base->value] = [
                'name' => trim($name),
                'base_rid' => $base->value,
                'base_plugin' => $plugin,
                'key' => $key,
                'catalog_key' => [$base->pluginPrefix(), (int) $base->isLight(), $plugin, $base->localFormId()],
            ];
        }
        return array_values($items);
    }

    /**
     * Reads the descriptions of every key in one catalog call; a failed read gives none, so only names are shown.
     *
     * @param array<string, array{string, int, string, string}> $keys
     * @return array<string, string>
     */
    private static function readDescriptions(array $keys): array {
        if ($keys === []) {
            return [];
        }
        try {
            $found = ItemDescription::forNearbyPrompt(array_values($keys));
        } catch (Throwable $exception) {
            \Chim\Lib\SoftFailure::log('NearbyEquippedItems', 'Reading equipped item descriptions', $exception);
            return [];
        }
        $descriptions = [];
        foreach (array_keys($keys) as $key) {
            $text = $found[$key] ?? null;
            $text = is_string($text) ? trim(preg_replace('/[\s\p{C}]+/u', ' ', $text) ?? '') : '';
            if ($text !== '') {
                $descriptions[$key] = $text;
            }
        }
        return $descriptions;
    }

    /**
     * Joins one actor's items into escaped text: every name that fits first, then each description that still fits.
     *
     * A description follows its own name in parentheses, so it can never take the place of a name.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, string> $descriptions
     */
    private static function line(array $items, array $descriptions): string {
        $names = [];
        $length = 0;
        foreach ($items as $item) {
            $name = self::escape(mb_substr($item['name'], 0, self::MAX_NAME_CHARS, 'UTF-8'));
            $added = mb_strlen($name, 'UTF-8') + ($names === [] ? 0 : 2);
            if ($length + $added > self::MAX_TEXT_CHARS) {
                break;
            }
            $names[] = [$name, $item['key']];
            $length += $added;
        }

        $parts = [];
        foreach ($names as [$name, $key]) {
            $part = $name;
            if (isset($descriptions[$key])) {
                $text = $descriptions[$key];
                if (mb_strlen($text, 'UTF-8') > self::MAX_DESCRIPTION_CHARS) {
                    $text = rtrim(mb_substr($text, 0, self::MAX_DESCRIPTION_CHARS - 1, 'UTF-8')) . '…';
                }
                $note = ' (' . self::escape($text) . ')';
                if ($length + mb_strlen($note, 'UTF-8') <= self::MAX_TEXT_CHARS) {
                    $part .= $note;
                    $length += mb_strlen($note, 'UTF-8');
                }
            }
            $parts[] = $part;
        }
        return implode('; ', $parts);
    }

    /**
     * Returns the fields of an object that has exactly the expected keys, or null for any other shape.
     *
     * The request may arrive decoded as objects or as arrays; an array must then be keyed, not a list.
     *
     * @param list<string> $expected
     * @return array<string, mixed>|null
     */
    public static function record(mixed $value, array $expected): ?array {
        if ($value instanceof stdClass) {
            $fields = get_object_vars($value);
        } elseif (is_array($value) && $value !== [] && !array_is_list($value)) {
            $fields = $value;
        } else {
            return null;
        }
        $keys = array_map('strval', array_keys($fields));
        sort($keys);
        sort($expected);
        return $keys === $expected ? $fields : null;
    }

    // Decoded as objects, only a JSON array is a PHP list. Decoded as arrays, an empty
    // object or one keyed "0", "1", ... in order is a list too, so only the object decoding is exact.
    private static function isList(mixed $value): bool {
        return is_array($value) && array_is_list($value);
    }

    // Bound the whole sample before reading any row of it; the addressed NPC's sample has the same bound.
    public static function fitsJsonBound(mixed $sample): bool {
        try {
            return strlen(json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) <= self::MAX_JSON_BYTES;
        } catch (JsonException) {
            return false;
        }
    }

    // Escape game text the same way the other actor lines of the prompt do.
    private static function escape(string $text): string {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
