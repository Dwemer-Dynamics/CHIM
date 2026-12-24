<?php

/**
 * Go through: the answering NPC walks through one nearby way in or out and stays on the other side.
 *
 * A way in or out is any load door the game attests near the NPC: a house door, a trapdoor, a cave mouth, a city
 * gate, or the exit of the interior it stands in. The game sends integer go_through: 1 beside dialogue_actions: 1 on
 * the original direct line, with go_through_targets: each exactly {rid, name, distance}, where the name says where the
 * entrance leads and what it is ("Breezehome (Wooden Door)"). Locked entrances are not listed. The list is frozen for
 * that line and offered as a closed choice (ActionChoices); entrances that share a name are listed once, as the nearest.
 * The published dialogue.action carries result.go_through as exactly {entrance_rid}, marked for an action receipt. The
 * game ends whatever CHIM order the NPC held, walks it through with a Background Life slot and keeps it there. This
 * does not depend on Background Life being on for the NPC. Far places on the map are travel_to, never this action.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\VisionManager\NpcPerception;

final class GoThroughAction
{
    /** The action name, the request flag and the dialogue.action field. */
    public const ACTION = 'go_through';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'go_through';

    /** The frozen entrances, held outside stored dialogue. */
    public const TARGETS = 'go_through_targets';

    /** The dialogue.action object. It names one frozen reference. */
    public const RESULT_FIELD = 'go_through';

    /** The resolver reply field for the chosen entrance's label. */
    public const TARGET_FIELD = 'action_target';

    /** The game lists entrances up to this far from the NPC, in game units. */
    public const CANDIDATE_RANGE = 4096.0;

    /** The most objects one line may list. A longer list offers nothing. */
    public const MAX_TARGETS = 12;

    /** The most entrances, nearest first, the agreed-order question names. */
    private const MAX_AGREED = 6;

    /** Longest entrance name kept, in bytes. */
    public const MAX_NAME_BYTES = 160;

    /** Receipt reasons the game reports for this action. applied is went_through only. */
    public const RECEIPT_REASONS = [
        'went_through', 'entrance_unavailable', 'no_free_slot', 'out_of_reach', 'interrupted', 'actors_unavailable',
        'binding_mismatch', 'superseded', 'replaced', 'helper_unavailable',
    ];

    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Go outside, inside, down or out by a door, alone or first, not follow_player.',
            'description' => 'Walk to one door, trapdoor, cave mouth or gate near you, go through it and stay on the other side. '
                . 'Use it when you agree to go in, get inside, get out, go down or leave this place now, also when you will '
                . 'rest or wait there afterwards. Name the entrance with the exact offered name; it says where it leads. '
                . 'To go outside, out or to leave this building, name one that starts with "Outside", never a basement or a room. '
                . 'To lead the way to a far place use travel_to instead.',
            'arguments' => [
                'target' => 'The exact name of one offered entrance.',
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
     * Returns the entrances this line may go through, nearest first, one per name.
     *
     * Every row must be exactly {rid, name, distance}; a malformed row is left out, and a list that is not a list
     * or is longer than MAX_TARGETS offers nothing. A reference listed twice is left out. Of entrances that share a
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
        $entrances = array_values(array_diff_key($byRid, $repeated));
        usort($entrances, static fn (array $a, array $b): int =>
            ($a['distance'] <=> $b['distance']) ?: strcmp($a['rid'], $b['rid']));
        $byName = [];
        foreach ($entrances as $entrance) {
            $byName[mb_strtolower($entrance['name'])] ??= $entrance;
        }

        return array_values($byName);
    }

    /**
     * The row with the frozen names as its closed choice, and how far away each entrance is.
     *
     * @param array<string, mixed> $row
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array<string, mixed>
     */
    public static function rowFor(array $row, array $entrances): array
    {
        $labels = self::labels($entrances);
        if ($labels === []) {
            return $row;
        }
        // The first call shows only the summary, so the NPC learns from it where it can go.
        foreach (['description', 'summary'] as $field) {
            if (is_string($row[$field] ?? null)) {
                $row[$field] = rtrim($row[$field]) . ' ' . self::listing($entrances);
            }
        }

        return ActionChoices::withChoices($row, $labels, 'entrances');
    }

    /**
     * One line naming each offered entrance and its distance from the NPC, nearest first.
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     */
    public static function listing(array $entrances): string
    {
        $parts = [];
        foreach ($entrances as $entrance) {
            $parts[] = $entrance['name'] . ' (' . NpcPerception::metres($entrance['distance']) . ' m away)';
        }

        return $parts === [] ? '' : 'Ways in and out near you: ' . implode(', ', $parts) . '.';
    }

    /**
     * The labels the choice offers: each entrance's name.
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return list<string>
     */
    public static function labels(array $entrances): array
    {
        return ActionChoices::unique(array_column($entrances, 'name'));
    }

    /**
     * Resolves a reply against the frozen entrances. Only one exact offered label selects; nothing else does.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array{entrance_rid: string}|null
     */
    public static function selection(array $reply, array $entrances): ?array
    {
        $label = ActionChoices::pick($reply[self::TARGET_FIELD] ?? null, self::labels($entrances));
        if ($label === null) {
            return null;
        }
        foreach ($entrances as $entrance) {
            if ($entrance['name'] === $label) {
                return ['entrance_rid' => $entrance['rid']];
            }
        }

        return null;
    }

    /**
     * The orders ActionResolver::agreedOrder() may pick for a reply that agreed in words only, one per entrance.
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array<string, string> Order id => the entrance's name, nearest first.
     */
    public static function agreedOrders(array $entrances): array
    {
        $orders = [];
        foreach (array_slice(self::labels($entrances), 0, self::MAX_AGREED) as $index => $label) {
            $orders[self::ACTION . '_' . ($index + 1)] = $label;
        }

        return $orders;
    }

    /**
     * The reply fields of an agreed order: the action and entrance for one of agreedOrders(), else the order itself.
     *
     * @param list<array{rid: string, name: string, distance: float}> $entrances
     * @return array<string, string>
     */
    public static function agreedReply(string $order, array $entrances): array
    {
        $label = self::agreedOrders($entrances)[$order] ?? null;

        return $label === null ? ['action' => $order] : ['action' => self::ACTION, self::TARGET_FIELD => $label];
    }

    /**
     * Builds the dialogue.action fields.
     *
     * @param array{entrance_rid: string} $selection
     * @return array{go_through: array{entrance_rid: string}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => ['entrance_rid' => $selection['entrance_rid']]];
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
     * True when the fields are exactly one go_through result naming one runtime ID, with nothing else beside it.
     *
     * @param array<string, mixed> $fields
     */
    public static function isResult(array $fields): bool
    {
        $through = $fields[self::RESULT_FIELD] ?? null;

        return count($fields) === 1 && is_array($through) && array_keys($through) === ['entrance_rid']
            && is_string($through['entrance_rid']) && RuntimeId::tryParse($through['entrance_rid'])?->value === $through['entrance_rid'];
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
