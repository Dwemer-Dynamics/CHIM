<?php

/**
 * Keeps the closed action choice small enough for one decision call.
 *
 * Some actions expand into one option per person, item or place (give_item_to is recipients x stacks).
 * On a busy line that is often more than ChoiceQuestion::EXTENDED_MAX_OPTIONS, so the resolver used to ask a
 * family question first and the option question second. pruned() drops only the options of those large
 * expansions that nothing in the turn points at:
 *
 * - An option whose person, item or place name shares a word with the player's line, the NPC's reply, the
 *   spoken intent or the item the first call named is always kept ("named"). Case, "the", plurals and
 *   possessives are ignored; one shared name word is enough, so "Lydia" keeps "Lydia" and "dagger" keeps
 *   every dagger.
 * - When nothing is named for that part of the option, the first few are kept as a floor: nearest people
 *   first, items and places in the order the game sent them. The player, as a target or recipient, is
 *   always kept ("give me", "look at me").
 * - Names in recent dialogue or the voice name hints only add options; they never remove the floor. A voice
 *   line always keeps the floor too, since a misheard word can match the wrong name.
 *
 * Bare options, sales, bounties, reminders, spells, rides and plugin content actions are never pruned.
 * The loose floors are tried first, then the tight ones when the list is still over the limit. When even
 * the tight list is too long, the original list is returned and the resolver asks its family question as
 * before. Kept options stay in their original order with new keys, so the same turn gives the same list.
 * Answers are not changed: the decision model still picks one complete, checked option.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\DecisionManager\ChoiceQuestion;
use Chim\Managers\ReferenceResolver\RuntimeId;

final class ActionOptionPruning
{
    /** The most options one decision question holds. Above it the resolver asks the family question first. */
    public const MAX_OPTIONS = ChoiceQuestion::EXTENDED_MAX_OPTIONS;

    /**
     * Unnamed options kept per part of one action, as [loose, tight]. Loose is used when it fits MAX_OPTIONS.
     * People: inspect, follow_actor, give_gold_to and attack targets, nearest first.
     */
    public const PEOPLE_FLOOR = [4, 2];
    /** give_item_to recipients, nearest first. With STACK_FLOOR: at most 12 (loose) or 4 (tight) unnamed options. */
    public const RECIPIENT_FLOOR = [3, 2];
    /** give_item_to stacks, in inventory order. */
    public const STACK_FLOOR = [4, 2];
    /** equip_gear and consume items, in inventory order. */
    public const ITEM_FLOOR = [4, 2];
    /** Frozen labels (move_to, travel_to, pick_up_item, set_pace), in the order the game sent them. */
    public const LABEL_FLOOR = [4, 2];

    /** Words that never make a name match. Words under three letters are skipped as well. */
    private const STOP_WORDS = [
        'the', 'and', 'for', 'with', 'from', 'into', 'onto', 'your', 'yours', 'you', 'our', 'his', 'her', 'hers',
        'its', 'this', 'that', 'these', 'those', 'some', 'any', 'one', 'all',
    ];

    /** Resolutions whose options name one person. */
    private const PEOPLE = ['actor', 'follow_actor', 'give_gold_to', CombatAction::RESOLUTION_TARGET];

    /**
     * Returns the options with unneeded people, items and places removed, or the original list when even the
     * tight floors do not fit MAX_OPTIONS.
     *
     * @param list<array{id: string, description: string, answer: array<string, mixed>}> $options
     * @param array<string, array<string, mixed>> $byName Offered action rows by name.
     * @param array<string, string> $actorNames Runtime ID => name.
     * @param array<string, string> $itemNames Base FormID (no 0x) => name.
     * @param array<string, float> $distances Runtime ID (upper case) => distance.
     * @param string $named Text whose names decide what is kept: the line, reply, intent and named item.
     * @param string $alsoNamed Text whose names only add options: recent dialogue and voice name hints.
     * @param bool $keepFloor True keeps the floor even when something is named (voice lines).
     * @return list<array{id: string, description: string, answer: array<string, mixed>}>
     */
    public static function pruned(
        array $options,
        array $byName,
        array $actorNames,
        array $itemNames,
        array $distances,
        string $named,
        string $alsoNamed,
        bool $keepFloor,
    ): array {
        $parts = [];
        foreach ($options as $index => $option) {
            $parts[$index] = self::parts($option['answer'], $byName, $actorNames, $itemNames, $distances);
        }
        if (array_filter($parts) === []) {
            return $options;
        }
        $now = self::words($named);
        $also = self::words($alsoNamed);
        foreach ([0, 1] as $tight) {
            $keep = self::keptKeys($parts, $now, $also, $keepFloor, $tight);
            $kept = [];
            foreach ($options as $index => $option) {
                $fits = true;
                foreach ($parts[$index] ?? [] as $slot => $part) {
                    $fits = $fits && isset($keep[$part['group']][$slot][$part['key']]);
                }
                if ($fits) {
                    $kept[] = $option;
                }
            }
            if (count($kept) <= self::MAX_OPTIONS) {
                foreach ($kept as $index => $option) {
                    $kept[$index]['id'] = 'c' . ($index + 1);
                }

                return $kept;
            }
        }

        return $options;
    }

    /**
     * The prunable parts of one answer (target, item), or an empty list when the answer is never pruned.
     *
     * @param array<string, mixed> $answer
     * @param array<string, array<string, mixed>> $byName
     * @param array<string, string> $actorNames
     * @param array<string, string> $itemNames
     * @param array<string, float> $distances
     * @return array<string, array{group: string, key: string, name: string, rank: ?float, floor: array{int, int}, always: bool}>
     */
    private static function parts(array $answer, array $byName, array $actorNames, array $itemNames, array $distances): array
    {
        $leaf = is_string($answer['action'] ?? null) ? $answer['action'] : '';
        $target = is_string($answer['target'] ?? null) ? $answer['target'] : '';
        $item = is_string($answer['item'] ?? null) ? $answer['item'] : '';
        $row = $byName[$leaf] ?? [];
        $resolution = ActionRegistry::find($leaf)?->resolution;
        $person = static function (string $rid, array $floor) use ($leaf, $row, $resolution, $actorNames, $distances): array {
            $name = $resolution === CombatAction::RESOLUTION_TARGET
                ? (array_column(CombatAction::resolverTargets($row), 'name', 'rid')[$rid] ?? '')
                : ($actorNames[$rid] ?? '');

            // The player is the one speaking ("give me", "look at me") and sends no distance, so the player is always kept.
            $player = strtoupper($rid) === RuntimeId::PLAYER;

            return [
                'group' => $leaf, 'key' => $rid, 'name' => $name, 'rank' => $player ? 0.0 : ($distances[strtoupper($rid)] ?? null),
                'floor' => $floor, 'always' => $player,
            ];
        };
        $stack = static fn (string $id, array $floor): array => [
            'group' => $leaf, 'key' => $id, 'name' => $itemNames[(string) preg_replace('/^0x/i', '', $id)] ?? '', 'rank' => null,
            'floor' => $floor, 'always' => false,
        ];
        if ($target === '' && $item === '') {
            return [];
        }
        if (in_array($resolution, self::PEOPLE, true) && $target !== '') {
            return ['target' => $person($target, self::PEOPLE_FLOOR)];
        }
        if ($resolution === 'give_item_to' && $target !== '' && $item !== '') {
            return ['target' => $person($target, self::RECIPIENT_FLOOR), 'item' => $stack($item, self::STACK_FLOOR)];
        }
        if (in_array($resolution, ['gear', 'ungear', 'consume'], true) && $item !== '') {
            return ['item' => $stack($item, self::ITEM_FLOOR)];
        }
        if ($resolution === null && ContentActions::find($leaf) !== null) {
            return [];
        }
        if (ActionChoices::of($row) !== null && $target !== '' && $item === '') {
            return ['target' => ['group' => $leaf, 'key' => $target, 'name' => $target, 'rank' => null, 'floor' => self::LABEL_FLOOR, 'always' => false]];
        }

        return [];
    }

    /**
     * The kept keys per action and part: every named key, every key the other text names, and the floor.
     *
     * @param array<int, array<string, array{group: string, key: string, name: string, rank: ?float, floor: array{int, int}, always: bool}>> $parts
     * @param array<string, true> $now
     * @param array<string, true> $also
     * @return array<string, array<string, array<string, true>>>
     */
    private static function keptKeys(array $parts, array $now, array $also, bool $keepFloor, int $tight): array
    {
        $seen = [];
        foreach ($parts as $optionParts) {
            foreach ($optionParts as $slot => $part) {
                $seen[$part['group']][$slot][$part['key']] ??= $part;
            }
        }
        $keep = [];
        foreach ($seen as $group => $slots) {
            foreach ($slots as $slot => $values) {
                $named = [];
                $extra = [];
                $always = [];
                foreach ($values as $key => $part) {
                    $nameWords = array_keys(self::words($part['name']));
                    if ($part['always']) {
                        // Kept, but not a name the turn used: the floor still applies to everyone else.
                        $always[$key] = true;
                    } elseif (array_intersect_key($now, array_flip($nameWords)) !== []) {
                        $named[$key] = true;
                    } elseif (array_intersect_key($also, array_flip($nameWords)) !== []) {
                        $extra[$key] = true;
                    }
                }
                $floor = [];
                if ($named === [] || $keepFloor) {
                    // Nearest first; no distance goes last; ties keep the order the options came in.
                    $order = array_keys($values);
                    $position = array_flip($order);
                    usort($order, static function (string $a, string $b) use ($values, $position): int {
                        $ra = $values[$a]['rank'];
                        $rb = $values[$b]['rank'];

                        return [$ra === null, $ra ?? 0.0, $position[$a]] <=> [$rb === null, $rb ?? 0.0, $position[$b]];
                    });
                    $size = reset($values)['floor'][$tight];
                    $floor = array_fill_keys(array_slice($order, 0, $size), true);
                }
                $keep[$group][$slot] = $always + $named + $extra + $floor;
            }
        }

        return $keep;
    }

    /**
     * Name words of a text: lower case, without possessives and plural endings, three letters or more.
     *
     * @return array<string, true>
     */
    private static function words(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = (string) preg_replace("/['\u{2019}]s\\b|(?<=s)['\u{2019}]/u", '', $text);
        preg_match_all('/[\p{L}\p{N}]+/u', $text, $found);
        $words = [];
        foreach ($found[0] as $word) {
            if (mb_strlen($word) < 3 || in_array($word, self::STOP_WORDS, true)) {
                continue;
            }
            $words[self::singular($word)] = true;
        }

        return $words;
    }

    /** "daggers" to "dagger", "potions" to "potion", "berries" to "berry", "boxes" to "box"; "glass" stays. */
    private static function singular(string $word): string
    {
        $length = mb_strlen($word);
        if ($length > 4 && str_ends_with($word, 'ies')) {
            return mb_substr($word, 0, $length - 3) . 'y';
        }
        if ($length > 4 && preg_match('/(?:ches|shes|xes|sses)$/u', $word) === 1) {
            return mb_substr($word, 0, $length - 2);
        }
        if ($length > 3 && str_ends_with($word, 's') && !str_ends_with($word, 'ss')) {
            return mb_substr($word, 0, $length - 1);
        }

        return $word;
    }
}
