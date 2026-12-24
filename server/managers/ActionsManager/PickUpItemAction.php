<?php

/**
 * Pick up item: the answering NPC walks over to one loose object lying near it and picks it up.
 *
 * It fills the gap between take_held_item (the object the player is holding) and give/accept gift (inventory to
 * inventory). The game sends integer pick_up_item: 1 beside dialogue_actions: 1 on the original direct line, with
 * pick_up_item_targets: the loose world objects it saw near the NPC when the line began, each exactly
 * {rid, name, distance}. Only ordinary takeable objects are listed: not owned by someone else, not quest objects,
 * not disabled. The list is frozen for that line and offered as a closed choice (ActionChoices); objects that share
 * a name are listed once, as the nearest of them. The published dialogue.action carries result.pick_up_item as
 * exactly {item_rid}, one of the frozen references, and is marked for an action receipt. The game checks the NPC
 * and the reference again, walks the NPC to the object, picks it up and reports whether its inventory grew.
 * Rechat, a stale line, a cancel and an ambient turn publish nothing. This server never moves an item.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\VisionManager\NpcPerception;

final class PickUpItemAction
{
    /** The action name, the request flag and the dialogue.action field. */
    public const ACTION = 'pick_up_item';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'pick_up_item';

    /** The frozen loose objects, held outside stored dialogue. */
    public const TARGETS = 'pick_up_item_targets';

    /** The dialogue.action object. It names one frozen reference. */
    public const RESULT_FIELD = 'pick_up_item';

    /** The resolver reply field for the chosen object's label. */
    public const TARGET_FIELD = 'action_target';

    /** The game lists objects up to this far from the NPC, in game units. */
    public const CANDIDATE_RANGE = 1024.0;

    /** The most objects one line may list. A longer list offers nothing. */
    public const MAX_TARGETS = 12;

    /** Longest object name kept, in bytes. */
    public const MAX_NAME_BYTES = 160;

    /** Receipt reasons the game reports for this action. applied is item_picked_up only. */
    public const RECEIPT_REASONS = [
        'item_picked_up', 'item_absent', 'out_of_reach', 'interrupted', 'actors_unavailable', 'not_observed',
        'unobservable', 'movement_held', 'binding_mismatch', 'superseded', 'replaced', 'helper_unavailable', 'not_game_thread',
    ];

    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Walk over to one loose object lying near you and pick it up.',
            'description' => 'Walk over to one loose object lying on the ground or on a surface near you and pick it up into '
                . 'your inventory. Use it only when you decide to take that object now, for example because the player asks '
                . 'you to pick it up or to carry it. Name the object with the exact offered name. For an object the player '
                . 'holds in their hands use take_held_item instead.',
            'arguments' => [
                'target' => 'The exact name of one offered object.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
            ],
        ],
    ];

    /** @return list<array<string, mixed>> */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the loose objects this line may pick up, nearest first, one per name.
     *
     * Every row must be exactly {rid, name, distance}; a malformed row is left out, and a list that is not a list
     * or is longer than MAX_TARGETS offers nothing. A reference listed twice is left out. Of objects that share a
     * name (case-insensitively) only the nearest is kept, so each name selects exactly one reference.
     *
     * @param array<string, mixed> $input
     * @return list<array{rid: string, name: string, distance: float}>
     */
    public static function candidates(array $input, string $ownerRid): array
    {
        $rows = $input[self::TARGETS] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_TARGETS) {
            return [];
        }
        $byRid = [];
        $repeated = [];
        foreach ($rows as $row) {
            $typed = self::typedRow($row, $ownerRid);
            if ($typed === null) {
                continue;
            }
            if (isset($byRid[$typed['rid']])) {
                $repeated[$typed['rid']] = true;
                continue;
            }
            $byRid[$typed['rid']] = $typed;
        }
        $items = array_values(array_diff_key($byRid, $repeated));
        usort($items, static fn (array $a, array $b): int =>
            ($a['distance'] <=> $b['distance']) ?: strcmp($a['rid'], $b['rid']));
        $byName = [];
        foreach ($items as $item) {
            $byName[mb_strtolower($item['name'])] ??= $item;
        }

        return array_values($byName);
    }

    /**
     * The row with the frozen names as its closed choice, and how far away each object lies.
     *
     * @param array<string, mixed> $row
     * @param list<array{rid: string, name: string, distance: float}> $items
     * @return array<string, mixed>
     */
    public static function rowFor(array $row, array $items): array
    {
        $labels = self::labels($items);
        if ($labels === []) {
            return $row;
        }
        $row['description'] = rtrim((string) ($row['description'] ?? '')) . ' ' . self::listing($items);

        return ActionChoices::withChoices($row, $labels, 'objects');
    }

    /**
     * One line naming each offered object and its distance from the NPC, nearest first.
     *
     * @param list<array{rid: string, name: string, distance: float}> $items
     */
    public static function listing(array $items): string
    {
        $parts = [];
        foreach ($items as $item) {
            $parts[] = $item['name'] . ' (' . NpcPerception::metres($item['distance']) . ' m away)';
        }

        return $parts === [] ? '' : 'Loose objects near you: ' . implode(', ', $parts) . '.';
    }

    /**
     * The labels the choice offers: each object's name.
     *
     * @param list<array{rid: string, name: string, distance: float}> $items
     * @return list<string>
     */
    public static function labels(array $items): array
    {
        return ActionChoices::unique(array_column($items, 'name'));
    }

    /**
     * Resolves a reply against the frozen objects. Only one exact offered label selects; nothing else does.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string, distance: float}> $items
     * @return array{item_rid: string}|null
     */
    public static function selection(array $reply, array $items): ?array
    {
        $label = ActionChoices::pick($reply[self::TARGET_FIELD] ?? null, self::labels($items));
        if ($label === null) {
            return null;
        }
        foreach ($items as $item) {
            if ($item['name'] === $label) {
                return ['item_rid' => $item['rid']];
            }
        }

        return null;
    }

    /**
     * Builds the dialogue.action fields.
     *
     * @param array{item_rid: string} $selection
     * @return array{pick_up_item: array{item_rid: string}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => ['item_rid' => $selection['item_rid']]];
    }

    /**
     * The ActionDefinitions receipt shape: this action, with exactly one result field.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        return $action === self::ACTION && self::isResult($fields);
    }

    /**
     * True when the fields are exactly one pick_up_item result naming one runtime ID, with nothing else beside it.
     *
     * @param array<string, mixed> $fields
     */
    public static function isResult(array $fields): bool
    {
        $pick = $fields[self::RESULT_FIELD] ?? null;

        return count($fields) === 1 && is_array($pick) && array_keys($pick) === ['item_rid']
            && is_string($pick['item_rid']) && RuntimeId::tryParse($pick['item_rid'])?->value === $pick['item_rid'];
    }

    /**
     * Returns one exact row, or null when the row is not one.
     *
     * The rid is eight upper-case hexadecimal digits and not 00000000, the player or the NPC. The name is one clean
     * line as sent. Distance is a finite int or float from 0 through CANDIDATE_RANGE.
     *
     * @return array{rid: string, name: string, distance: float}|null
     */
    private static function typedRow(mixed $row, string $ownerRid): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        $keys = array_keys($row);
        sort($keys);
        if ($keys !== ['distance', 'name', 'rid']) {
            return null;
        }
        $rid = $row['rid'];
        if (!is_string($rid) || preg_match('/\A[0-9A-F]{8}\z/', $rid) !== 1 || $rid === '00000000'
            || $rid === RuntimeId::PLAYER || $rid === $ownerRid) {
            return null;
        }
        $name = self::cleanName($row['name']);
        $distance = $row['distance'];
        if ($name === null || $name !== $row['name'] || (!is_int($distance) && !is_float($distance))
            || !is_finite((float) $distance) || (float) $distance < 0 || (float) $distance > self::CANDIDATE_RANGE) {
            return null;
        }

        return ['rid' => $rid, 'name' => $name, 'distance' => (float) $distance];
    }

    /**
     * Returns one clean name line, or null when the value is not one.
     */
    private static function cleanName(mixed $name): ?string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '' || strlen($clean) > self::MAX_NAME_BYTES || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $clean) !== 0) {
            return null;
        }

        return $clean;
    }
}
