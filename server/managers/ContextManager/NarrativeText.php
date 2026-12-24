<?php

/**
 * Writes the narrative payload.text of the event types that are not spoken lines.
 *
 * Every event type carries a narrative text, which is what the dialogue
 * prompt and the memory summaries read. Spoken lines have it from the game.
 * For the others the server writes it when the game sent none: from the
 * game's description when there is one, otherwise from the payload, such
 * as "Player arrived at The Bannered Mare.". A location change with neither
 * a name nor a description means the player left the last named location, and
 * is written as "Player left The Bannered Mare.". An item
 * transfer or equipment change is written from its validated items, such as
 * "Player gave Steel Sword x1 to Lydia." or "Lydia equipped Iron Helmet.".
 * A time skip reads as a scene break, such as "About 6 hours later, in the
 * evening." or "About 8 hours later, in the morning, after Player slept.".
 * It also words how long ago something happened, such as "about 3 days ago",
 * for the memories of a prompt.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\WorldManager\WorldManager;

final class NarrativeText
{
    // The name the player has in narrative texts and in the history, as in "Player: hello".
    public const PLAYER_NAME = 'Player';
    private const UNKNOWN_ACTOR = 'Someone';
    // Items named in a physical fact's text; the rest are counted.
    private const NAMED_ITEMS = 5;

    /**
     * Returns the text to store for the event, or null when it already has one or its type writes none here.
     *
     * Book reads are left out: BookManager writes their text, with the title
     * of the stored book.
     *
     * @param array<string, mixed> $payload
     * @param string|null $actorName The name of the character with the actor role, when it is known.
     * @param string|null $previousLocation The last named location before this event, when there was one.
     * @param int|null $gamets The event's game time, for the part of the day a time skip ended in.
     * @param string|null $targetName The name of the character with the target role, when it is known.
     */
    public static function forEvent(
        ContextEventType $type,
        array $payload,
        ?string $actorName,
        ?string $previousLocation = null,
        ?int $gamets = null,
        ?string $targetName = null
    ): ?string
    {
        if (self::textOf($payload, 'text') !== '') {
            return null;
        }
        $description = self::textOf($payload, 'description');

        return match ($type) {
            // Fights and magic with detail fields are worded here (ActionNarration); other actions keep the game's sentence.
            ContextEventType::NpcAction => ActionNarration::line($payload, $actorName, $targetName)
                ?? ($description !== '' ? $description
                    : self::actionLine($actorName ?? self::UNKNOWN_ACTOR, self::textOf($payload, 'action'))),
            ContextEventType::PlayerAction => ActionNarration::line($payload, $actorName ?? self::PLAYER_NAME, $targetName)
                ?? ($description !== '' ? $description : self::actionLine(self::PLAYER_NAME, self::textOf($payload, 'action'))),
            ContextEventType::Location => self::locationLine(self::textOf($payload, 'name'), $description, $previousLocation),
            ContextEventType::TimeSkip => self::timeSkipLine($payload, $gamets),
            // Only the journal's own wording; an identity-only objective gets no line.
            ContextEventType::QuestObjectiveDisplayed => QuestProgressText::eventLine($payload),
            default => null,
        };
    }

    /**
     * Writes the text of an item transfer or equipment change, or returns null when the event already has a text.
     *
     * The game's own description is not used: the text is written only
     * from the validated fact, so it cannot claim other items or counts.
     *
     * @param array<string, mixed> $payload
     * @param string|null $actorName The name of the character with the actor role, when it is known.
     * @param string|null $targetName The name of the character with the target role, when it is known.
     */
    public static function forPhysicalFact(PhysicalFact $fact, array $payload, ?string $actorName, ?string $targetName): ?string
    {
        if (self::textOf($payload, 'text') !== '') {
            return null;
        }
        $actor = $actorName ?? self::UNKNOWN_ACTOR;
        if ($fact->action === PhysicalFact::ITEMS_TRANSFERRED) {
            $items = self::itemList(array_map(static fn (array $item): string => "{$item['name']} x{$item['count']}", $fact->items));
            $target = $targetName ?? self::UNKNOWN_ACTOR;
            $give = $fact->direction === PhysicalFact::GIVE;
            if ($fact->trade && $fact->onlyGold()) {
                // A trade's gold is one amount, written as money rather than as an item.
                $amount = array_sum(array_column($fact->items, 'count'));

                return $give ? "{$actor} paid {$amount} gold to {$target}." : "{$actor} received {$amount} gold from {$target}.";
            }
            if ($fact->trade) {
                return $give ? "{$actor} sold {$items} to {$target}." : "{$actor} bought {$items} from {$target}.";
            }

            return $give ? "{$actor} gave {$items} to {$target}." : "{$actor} took {$items} from {$target}.";
        }

        $changes = [];
        foreach (['equipped' => true, 'unequipped' => false] as $verb => $equipped) {
            $names = array_column(array_filter($fact->items, static fn (array $item): bool => $item['equipped'] === $equipped), 'name');
            if ($names !== []) {
                $changes[] = $verb . ' ' . self::itemList($names);
            }
        }

        return $actor . ' ' . implode(' and ', $changes) . '.';
    }

    /**
     * Joins item names as "A, B and C", naming at most NAMED_ITEMS and counting the others.
     *
     * @param array<int, string> $names
     */
    private static function itemList(array $names): string
    {
        $more = count($names) - self::NAMED_ITEMS;
        if ($more > 0) {
            $names = [...array_slice($names, 0, self::NAMED_ITEMS), $more === 1 ? '1 more item' : "{$more} more items"];
        }
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names) . " and {$last}";
    }

    /**
     * Writes an action without a description, such as "Faendal: draw weapon.".
     */
    private static function actionLine(string $actor, string $action): ?string
    {
        // Game actions are snake_case identifiers, such as draw_weapon.
        $action = trim(str_replace('_', ' ', $action));

        return $action === '' ? null : "{$actor}: {$action}.";
    }

    /**
     * Writes the player's arrival at a named location; otherwise returns the description, or says which location the player left.
     */
    private static function locationLine(string $name, string $description, ?string $previousLocation): string
    {
        if ($name !== '') {
            return self::PLAYER_NAME . " arrived at {$name}.";
        }

        return $description !== '' ? $description : self::PLAYER_NAME . ' left ' . ($previousLocation ?? 'their location') . '.';
    }

    /**
     * Writes a time skip as a scene break: the rounded gap, the part of the day it ended in and, for a
     * sleep, that the player slept, such as "About 8 hours later, in the morning, after Player slept.".
     *
     * The gap leads because every NPC reads it, also those that were not there; the hours are
     * rounded so the line does not sound measured. The game's description is not used, so the
     * text always matches the stored hours.
     *
     * @param array<string, mixed> $payload
     * @param int|null $gamets The game time the skip ended at, for the part of the day; null leaves it out.
     */
    private static function timeSkipLine(array $payload, ?int $gamets): string
    {
        $line = self::gap((float) ($payload['hours'] ?? 0));
        if ($gamets !== null) {
            $period = WorldManager::clock($gamets)['period'];
            $line .= match ($period) {
                'night' => ', at night',
                'late night' => ', late at night',
                'before dawn' => ', before dawn',
                'midday' => ', at midday',
                default => ", in the {$period}",
            };
        }
        if (($payload['cause'] ?? null) === 'sleep') {
            $line .= ($payload['interrupted'] ?? false) === true
                ? ', after ' . self::PLAYER_NAME . "'s sleep was cut short"
                : ', after ' . self::PLAYER_NAME . ' slept';
        }

        return $line . '.';
    }

    /**
     * Writes game hours as a rounded gap: "A little later", "About an hour later", "About 6 hours later",
     * "About a day later" or "About 3 days later".
     */
    private static function gap(float $hours): string
    {
        $wholeHours = (int) round($hours);
        $days = (int) round($hours / 24);

        return match (true) {
            $wholeHours < 1 => 'A little later',
            $wholeHours === 1 => 'About an hour later',
            $wholeHours < 20 => "About {$wholeHours} hours later",
            $days <= 1 => 'About a day later',
            default => "About {$days} days later",
        };
    }

    /**
     * Words how long before one game time another one was, in whole game days: "earlier today", "yesterday",
     * "about 3 days ago", "about 2 weeks ago", "about 4 months ago", "about a year ago", "over a year ago"
     * or "over 2 years ago".
     *
     * Days are calendar days of the game, so a memory of last night reads "yesterday" after midnight.
     * Weeks run to 6 and months from 2 to 11, so no label says "about 8 weeks" or "about 12 months".
     * A moment that is not in the past reads "earlier today".
     */
    public static function ago(int $thenGamets, int $nowGamets): string
    {
        $days = max(0, WorldManager::calendarDay($nowGamets) - WorldManager::calendarDay($thenGamets));
        $years = intdiv($days, 365);

        return match (true) {
            $days === 0 => 'earlier today',
            $days === 1 => 'yesterday',
            $days < 14 => "about {$days} days ago",
            $days < 45 => 'about ' . intdiv($days, 7) . ' weeks ago',
            $days < 335 => 'about ' . (int) round($days / 30) . ' months ago',
            $days < 365 => 'about a year ago',
            $years === 1 => 'over a year ago',
            default => "over {$years} years ago",
        };
    }

    /**
     * Returns a payload field as trimmed text, or '' when it is missing or not text.
     *
     * @param array<string, mixed> $payload
     */
    private static function textOf(array $payload, string $field): string
    {
        return is_string($payload[$field] ?? null) ? trim($payload[$field]) : '';
    }
}
