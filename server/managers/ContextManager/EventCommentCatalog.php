<?php

/**
 * The game events a nearby NPC may comment on, in one table.
 *
 * Every event comment reads its row here: the label the settings page shows,
 * the fact the line is about, how it ranks against other events, who may say
 * it, and the chance and cooldown used when dialogue.event_comments.rules
 * names none. Adding an event is one new row plus, when the game does not
 * yet report it, the plugin event; no other server code changes.
 *
 * The fact is written in the NPC's view. A {slot} is filled from the bounded
 * details the game sent with the event (see details()); a slot the game did
 * not fill takes the row's fallback wording, so a fact never shows a brace.
 *
 * mighty_kill follows a fight in which the party brought down a dragon or a far
 * stronger foe. Its row is guaranteed: a follower may say it when its
 * dialogue.event_comments.types lists it or its
 * dialogue.companion_comments.chance is above 0, and no budget, NPC cooldown,
 * chance roll or decision model holds it back (EventCommentSpeaker). The
 * unprompted-speech gap, its own cooldown and a rule chance of 0 still do.
 *
 * overheard_conversation is a follower's interjection in two NPCs' talk. It is
 * gated and rolled by dialogue.interjections.chance instead of
 * dialogue.event_comments.types and its row's chance, so it is not one of the
 * NPC_SELECTABLE events; its row's cooldown still applies.
 */
declare(strict_types=1);

namespace Chim\Managers\ContextManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;

final class EventCommentCatalog
{
    // Who may say the line: followers only, or followers before any registered NPC nearby.
    public const AUDIENCE_PARTY = 'party';
    public const AUDIENCE_NEARBY = 'nearby';

    public const OVERHEARD = 'overheard_conversation';
    public const MIGHTY_KILL = 'mighty_kill';

    // The most details one event carries, as JSON bytes, and the longest text a detail keeps.
    public const MAX_DETAILS_BYTES = 1024;
    public const MAX_DETAIL_TEXT = 80;

    /**
     * The events, most important first. rank orders events held at the same time (lower wins);
     * chance (0-100) and cooldown (seconds per playthrough) are the defaults of dialogue.event_comments.rules.
     */
    public const EVENTS = [
        self::MIGHTY_KILL => [
            'label' => 'Party fells a dragon or far stronger foe', 'rank' => 1, 'chance' => 100, 'cooldown' => 120,
            'audience' => self::AUDIENCE_PARTY, 'guaranteed' => true,
            'fact' => '{killer} just brought down {victim}{means}{finisher}. It was {foe}, and the fighting is over.',
        ],
        // Also a new Word of Power for a shout the player knows; word_learned is an alias of this event.
        'shout_learned' => [
            'label' => 'Player learns a shout', 'rank' => 2, 'chance' => 30, 'cooldown' => 120, 'audience' => self::AUDIENCE_NEARBY,
            'fact' => 'The player has just learned a new Word of Power, part of a Thu\'um of the dragon tongue.',
        ],
        'dragon_soul' => [
            'label' => 'Player absorbs a dragon soul', 'rank' => 3, 'chance' => 30, 'cooldown' => 120, 'audience' => self::AUDIENCE_NEARBY,
            'fact' => 'You have just watched the player absorb the soul of a slain dragon, its light pouring into them.',
        ],
        'level_up' => [
            'label' => 'Player levels up', 'rank' => 4, 'chance' => 20, 'cooldown' => 300, 'audience' => self::AUDIENCE_NEARBY,
            'fact' => 'The player has just grown noticeably stronger and more experienced.',
        ],
        'bleedout' => [
            'label' => 'Player falls in bleedout', 'rank' => 5, 'chance' => 20, 'cooldown' => 300, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'The player has just collapsed, badly hurt and nearly unconscious, and is back on their feet now.',
        ],
        'woke_up' => [
            'label' => 'Player wakes up', 'rank' => 7, 'chance' => 15, 'cooldown' => 3600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'The player has just woken up after sleeping {hours}.',
        ],
        'fast_travel_arrival' => [
            'label' => 'Party arrives after fast travel', 'rank' => 8, 'chance' => 10, 'cooldown' => 600, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You and the player have just arrived at {location} after travelling {hours}.',
        ],
        'location_entered' => [
            'label' => 'Party enters a named place', 'rank' => 9, 'chance' => 5, 'cooldown' => 900, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You and the player have just entered {name}.',
        ],
        'lockpick' => [
            'label' => 'Player picks a lock', 'rank' => 10, 'chance' => 5, 'cooldown' => 1800, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just watched the player pick the lock of {target}{owned}.',
        ],
        'grab_item' => [
            'label' => 'Player grabs an object', 'rank' => 11, 'chance' => 1, 'cooldown' => 300, 'audience' => self::AUDIENCE_NEARBY,
            'fact' => 'You just saw the player grab {item}.',
        ],
        // Ambient talk the player only overheard ranks after everything the player did.
        self::OVERHEARD => [
            'label' => 'Follower overhears two NPCs talking', 'rank' => 12, 'chance' => 10, 'cooldown' => 300, 'audience' => self::AUDIENCE_PARTY,
            'fact' => 'You have just overheard {speakers} talking nearby.',
        ],
    ];

    // The wording a slot takes when the game sent no value for it.
    private const FALLBACKS = [
        'killer' => 'Your party',
        'victim' => 'a dangerous enemy',
        'foe' => 'a formidable foe',
        'means' => '',
        'finisher' => '',
        'speakers' => 'two people',
        'hours' => 'a while',
        'location' => 'a new place',
        'destination' => 'their destination',
        'name' => 'a new place',
        'target' => 'something locked',
        'item' => 'an object',
        'owned' => '',
    ];

    /**
     * The events an NPC's dialogue.event_comments.types may list, with their settings labels, in catalog order.
     * The constant is the settings allowlist; overheard_conversation has its own settings.
     */
    public const NPC_SELECTABLE = [
        self::MIGHTY_KILL => 'Party fells a dragon or far stronger foe',
        'shout_learned' => 'Player learns a shout',
        'dragon_soul' => 'Player absorbs a dragon soul',
        'level_up' => 'Player levels up',
        'bleedout' => 'Player falls in bleedout',
        'woke_up' => 'Player wakes up',
        'fast_travel_arrival' => 'Party arrives after fast travel',
        'location_entered' => 'Party enters a named place',
        'lockpick' => 'Player picks a lock',
        'grab_item' => 'Player grabs an object',
    ];

    // Event names older games and saved settings may still use, and the event each now is.
    public const ALIASES = ['word_learned' => 'shout_learned', 'carriage_arrival' => 'fast_travel_arrival'];

    /** The event an old name now stands for, or the value unchanged. */
    public static function canonical(mixed $event): mixed
    {
        return is_string($event) && isset(self::ALIASES[$event]) ? self::ALIASES[$event] : $event;
    }

    /** Whether the server comments on this event at all. */
    public static function has(mixed $event): bool
    {
        return is_string($event) && array_key_exists($event, self::EVENTS);
    }

    /** @return list<string> Every event id, in catalog order. */
    public static function ids(): array
    {
        return array_keys(self::EVENTS);
    }

    /** @return array{label: string, rank: int, chance: int, cooldown: int, audience: string, fact: string, guaranteed?: bool} */
    public static function row(string $event): array
    {
        if (!self::has($event)) {
            throw new InvalidArgumentException("'{$event}' is not a game event that can get a comment.");
        }

        return self::EVENTS[$event];
    }

    /**
     * Keeps only the details this event uses, each checked and clamped; anything else the game sent is dropped.
     *
     * @return array<string, mixed>
     * @throws InvalidArgumentException When details is not an object or its JSON is longer than MAX_DETAILS_BYTES.
     */
    public static function details(string $event, mixed $details): array
    {
        if ($details === null) {
            return [];
        }
        if (!is_array($details) || ($details !== [] && array_is_list($details))) {
            throw new InvalidArgumentException('details must be an object.');
        }
        $json = json_encode($details, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) > self::MAX_DETAILS_BYTES) {
            throw new InvalidArgumentException('details must be at most ' . self::MAX_DETAILS_BYTES . ' bytes of JSON.');
        }
        $text = static function (mixed $value): ?string {
            if (!is_string($value)) {
                return null;
            }
            $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
            return $value === '' ? null : mb_substr($value, 0, self::MAX_DETAIL_TEXT);
        };
        $hours = static fn (mixed $value): ?float => (is_int($value) || is_float($value)) && $value >= 0 && $value <= 8760 ? (float) $value : null;
        $rid = static fn (mixed $value): ?string => RuntimeId::tryParse($value)?->value;
        $kept = match ($event) {
            'grab_item' => ['item' => $text($details['item'] ?? null)],
            'lockpick' => ['target' => $text($details['target'] ?? null), 'owner_rid' => $rid($details['owner_rid'] ?? null),
                'owned' => is_bool($details['owned'] ?? null) ? $details['owned'] : null],
            'fast_travel_arrival' => ['hours' => $hours($details['hours'] ?? null), 'location' => $text($details['location'] ?? null)],
            'woke_up' => ['hours' => $hours($details['hours'] ?? null)],
            'location_entered' => ['location_rid' => $rid($details['location_rid'] ?? null), 'name' => $text($details['name'] ?? null)],
            self::MIGHTY_KILL => [
                'foe' => is_string($details['foe'] ?? null) && isset(ActionNarration::FOES[$details['foe']]) ? $details['foe'] : null,
                'victim' => $text($details['victim'] ?? null), 'killer_rid' => $rid($details['killer_rid'] ?? null),
                'means' => $text($details['means'] ?? null),
                'finisher' => is_bool($details['finisher'] ?? null) ? $details['finisher'] : null],
            self::OVERHEARD => [
                'speaker_rids' => self::speakerRids($details['speaker_rids'] ?? null),
                'scene_rid' => $rid($details['scene_rid'] ?? null),
            ],
            default => [],
        };

        return array_filter($kept, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The fact the line is about, with its slots filled from the checked details and the named values the server
     * looked up itself ($known, such as the current location or the overheard speakers' names).
     *
     * @param array<string, mixed> $details What details() kept.
     * @param array<string, string> $known Slot values the server resolved; they win over the details.
     */
    public static function fact(string $event, array $details, array $known = []): string
    {
        $values = [];
        if (isset($details['hours'])) {
            $values['hours'] = self::hoursText((float) $details['hours']);
        }
        if (isset($details['foe'])) {
            $values['foe'] = ActionNarration::FOES[$details['foe']] ?? self::FALLBACKS['foe'];
        }
        if (isset($details['means'])) {
            $values['means'] = ' with ' . $details['means'];
        }
        if (($details['finisher'] ?? false) === true) {
            $values['finisher'] = ', ending it with a deadly finishing move';
        }
        foreach (['target', 'destination', 'name', 'location', 'victim', 'item'] as $slot) {
            if (isset($details[$slot])) {
                $values[$slot] = $details[$slot];
            }
        }
        if (($details['owned'] ?? false) === true) {
            $values['owned'] = ', which belongs to someone else';
        }
        $values = $known + $values;

        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $match) use ($values): string {
            return $values[$match[1]] ?? self::FALLBACKS[$match[1]] ?? '';
        }, self::row($event)['fact']);
    }

    /** "for about 8 hours", "for about an hour", "for a few minutes". */
    private static function hoursText(float $hours): string
    {
        if ($hours < 0.75) {
            return 'for a short while';
        }
        $rounded = (int) round($hours);
        if ($rounded >= 48) {
            return 'for about ' . (int) round($hours / 24) . ' days';
        }

        return $rounded === 1 ? 'for about an hour' : "for about {$rounded} hours";
    }

    /** @return list<string>|null Exactly two distinct rids, or null. */
    private static function speakerRids(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) !== 2) {
            return null;
        }
        $rids = [];
        foreach ($value as $rid) {
            $runtime = RuntimeId::tryParse($rid);
            if ($runtime === null) {
                return null;
            }
            $rids[] = $runtime->value;
        }

        return $rids[0] === $rids[1] ? null : $rids;
    }
}
