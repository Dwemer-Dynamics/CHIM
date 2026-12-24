<?php

/**
 * Checks the native skyrim.stats body before anything is stored.
 *
 * A report is one of two exact counter objects, and nothing in between.
 * The legacy object is the original 24 journal labels, each a whole number
 * from 0 through INT32_MAX. The full object is the 90 donor labels in catalog
 * order: 76 ordinary engine queries are whole numbers in that same range, the
 * 11 labels with no verified engine source are null, and Favorite Spell,
 * Favorite School and Favorite Shout are null or printable UTF-8 of 1 to 160
 * bytes. Names match exactly, including capitals and spaces.
 */
declare(strict_types=1);

namespace Chim\Managers\Skyrim;

use InvalidArgumentException;
use JsonException;

final class SkyrimStatsReport
{
    public const TYPE = 'skyrim.stats';

    // A journal counter is a whole number from zero through the signed 32-bit maximum.
    public const INT32_MAX = 2147483647;

    // A full report, including three 160-byte favorite names, fits in 8 KiB.
    public const MAX_BODY_BYTES = 8192;

    // A favorite name is measured in bytes, so a multibyte character costs more than one.
    public const FAVORITE_MAX_BYTES = 160;

    // Root object, then the counters object. A deeper value is refused.
    public const MAX_JSON_DEPTH = 3;

    // The only keys a report may have, each once.
    private const KEYS = ['type', 'playthrough_id', 'session_id', 'counters'];

    private const UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';

    /**
     * The journal labels, in the order they are stored and returned.
     *
     * @var list<string>
     */
    public const LABELS = [
        'Locations Discovered',
        'Dungeons Cleared',
        'Standing Stones Found',
        'Gold Found',
        'Most Gold Carried',
        'Chests Looted',
        'Skill Increases',
        'Skill Books Read',
        'Training Sessions',
        'Books Read',
        'Quests Completed',
        'Misc Objectives Completed',
        'Spells Learned',
        'Dragon Souls Collected',
        'Shouts Learned',
        'Times Shouted',
        'Weapons Made',
        'Armor Made',
        'Potions Mixed',
        'Ingredients Harvested',
        'Locks Picked',
        'Items Stolen',
        'Murders',
        'Horses Stolen',
    ];

    /**
     * The three favorite names. Each is null or a short printable string.
     *
     * @var list<string>
     */
    public const FAVORITES = [
        'Favorite Spell',
        'Favorite School',
        'Favorite Shout',
    ];

    /**
     * Donor labels whose engine query is not registered. The only accepted value is null.
     *
     * @var list<string>
     */
    public const UNVERIFIED = [
        "Bard's College Quests Completed",
        'Blades Quests Completed',
        'Forsworn Quests Completed',
        'Imperial Legion Quests Completed',
        'Stormcloaks Quests Completed',
        "Thieves' Guild Special Jobs Completed",
        'Dark Brotherhood Contracts Completed',
        'Dawnguard Side Quests Completed',
        'Dragonborn Side Quests Completed',
        'Main Questline Quests Completed',
        'Side Questlines Completed',
    ];

    /**
     * All 90 donor labels, in the order a full snapshot is stored and returned.
     *
     * @var list<string>
     */
    public const CATALOG = [
        'Mauls',
        'Werewolf Transformations',
        'Days As Werewolf',
        'Necks Bitten',
        'Days As Vampire',
        'Locations Discovered',
        'Dungeons Cleared',
        'Days Passed',
        'Hours Slept',
        'Hours Waited',
        'Standing Stones Found',
        'Gold Found',
        'Most Gold Carried',
        'Chests Looted',
        'Skill Increases',
        'Skill Books Read',
        'Food Eaten',
        'Training Sessions',
        'Books Read',
        'Horses Owned',
        'Houses Owned',
        'Stores Invested In',
        'Barters',
        'Persuasions',
        'Bribes',
        'Intimidations',
        'Diseases Contracted',
        'Dragonborn Quests Completed DB',
        'Dawnguard Quests Completed DG',
        'Quests Completed',
        'Misc Objectives Completed',
        'Main Quests Completed',
        'Side Quests Completed',
        'The Companions Quests Completed',
        'College of Winterhold Quests Completed',
        "Thieves' Guild Quests Completed",
        'The Dark Brotherhood Quests Completed',
        'Civil War Quests Completed',
        'Daedric Quests Completed',
        'Questlines Completed',
        "Bard's College Quests Completed",
        'Blades Quests Completed',
        'Forsworn Quests Completed',
        'Imperial Legion Quests Completed',
        'Stormcloaks Quests Completed',
        "Thieves' Guild Special Jobs Completed",
        'Dark Brotherhood Contracts Completed',
        'Dawnguard Side Quests Completed',
        'Dragonborn Side Quests Completed',
        'Main Questline Quests Completed',
        'Side Questlines Completed',
        'Spells Learned',
        'Favorite Spell',
        'Favorite School',
        'Dragon Souls Collected',
        'Words of Power Learned',
        'Words of Power Unlocked',
        'Shouts Learned',
        'Shouts Mastered',
        'Times Shouted',
        'Favorite Shout',
        'Soul Gems Used',
        'Souls Trapped',
        'Magic Items Made',
        'Weapons Improved',
        'Weapons Made',
        'Armor Improved',
        'Armor Made',
        'Potions Mixed',
        'Potions Used',
        'Poisons Mixed',
        'Poisons Used',
        'Ingredients Harvested',
        'Ingredients Eaten',
        'Nirnroots Found',
        'Wings Plucked',
        'Total Lifetime Bounty',
        'Largest Bounty',
        'Locks Picked',
        'Pockets Picked',
        'Items Pickpocketed',
        'Times Jailed',
        'Days Jailed',
        'Fines Paid',
        'Jail Escapes',
        'Items Stolen',
        'Assaults',
        'Murders',
        'Horses Stolen',
        'Trespasses',
    ];

    /**
     * Keeps an already checked report. Use fromJson() to create one.
     *
     * @param array<string, int|string|null> $counters
     */
    private function __construct(
        public readonly string $playthroughId,
        public readonly string $sessionId,
        public readonly array $counters,
    ) {
    }

    /**
     * Returns whether $value is a canonical lowercase UUID, the form the timeline stores.
     */
    public static function isCanonicalUuid(string $value): bool
    {
        return preg_match(self::UUID_PATTERN, $value) === 1;
    }

    /**
     * Checks a raw JSON body and returns its counters in label order.
     *
     * The message never includes a sent value. A duplicate key, an unknown
     * field, a missing label, a number outside 0..INT32_MAX, a null on an
     * ordinary query, or a non-null on an unverified label is refused. A favorite
     * must be null or bounded UTF-8. Unsupported display formatting yields null.
     *
     * @throws InvalidArgumentException When the body is not an exact report.
     */
    public static function fromJson(string $body): self
    {
        if ($body === '' || strlen($body) > self::MAX_BODY_BYTES || self::hasDuplicateKey($body)) {
            throw new InvalidArgumentException('The stats report is not valid.');
        }
        try {
            $decoded = json_decode($body, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The stats report is not valid.');
        }
        if (!is_array($decoded) || array_is_list($decoded)
            || array_diff(array_keys($decoded), self::KEYS) !== []
            || array_diff(self::KEYS, array_keys($decoded)) !== []
            || ($decoded['type'] ?? null) !== self::TYPE
        ) {
            throw new InvalidArgumentException('The stats report is not valid.');
        }
        $playthrough = $decoded['playthrough_id'] ?? null;
        $session = $decoded['session_id'] ?? null;
        if (!is_string($playthrough) || !self::isCanonicalUuid($playthrough)
            || !is_string($session) || !self::isCanonicalUuid($session)
        ) {
            throw new InvalidArgumentException('The stats report is not valid.');
        }

        return new self($playthrough, $session, self::counters($decoded['counters'] ?? null));
    }

    /**
     * Checks counters read back from a row and returns them in label order.
     *
     * The same bounds as a report. A row that does not meet them is corrupt.
     *
     * @return array<string, int|string|null>
     * @throws InvalidArgumentException When the stored value is neither exact shape.
     */
    public static function storedCounters(mixed $counters): array
    {
        return self::counters($counters);
    }

    /**
     * Requires the legacy 24 labels, or all 90 catalog labels, and nothing else.
     *
     * Stored and returned order is the legacy label order or the catalog order.
     * A null favorite is kept; a missing label is not filled in.
     *
     * @return array<string, int|string|null>
     * @throws InvalidArgumentException When a label is missing, repeated, unknown, or the wrong type.
     */
    private static function counters(mixed $counters): array
    {
        if (!is_array($counters) || array_is_list($counters)) {
            throw new InvalidArgumentException('The stats report is not valid.');
        }
        $labels = match (count($counters)) {
            count(self::LABELS) => self::LABELS,
            count(self::CATALOG) => self::CATALOG,
            default => throw new InvalidArgumentException('The stats report is not valid.'),
        };
        $full = $labels === self::CATALOG;
        $ordered = [];
        foreach ($labels as $label) {
            if (!array_key_exists($label, $counters)) {
                throw new InvalidArgumentException('The stats report is not valid.');
            }
            $ordered[$label] = self::counterValue($label, $counters[$label], $full);
        }

        return $ordered;
    }

    /**
     * Checks one counter. Legacy reports and ordinary queries are whole numbers.
     *
     * @throws InvalidArgumentException When the value is outside the rule for this label.
     */
    private static function counterValue(string $label, mixed $value, bool $full): int|string|null
    {
        if (!$full || (!in_array($label, self::FAVORITES, true) && !in_array($label, self::UNVERIFIED, true))) {
            if (!is_int($value) || $value < 0 || $value > self::INT32_MAX) {
                throw new InvalidArgumentException('The stats report is not valid.');
            }

            return $value;
        }
        if (in_array($label, self::UNVERIFIED, true)) {
            if ($value !== null) {
                throw new InvalidArgumentException('The stats report is not valid.');
            }

            return null;
        }
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || $value === '' || strlen($value) > self::FAVORITE_MAX_BYTES
            || !mb_check_encoding($value, 'UTF-8') || preg_match('/\p{Cc}/u', $value) !== 0
        ) {
            throw new InvalidArgumentException('The stats report is not valid.');
        }

        // A game-provided display name with unsupported formatting must not discard the numeric snapshot.
        return self::isPrintableUtf8($value) ? $value : null;
    }

    /**
     * A favorite is one or more printable UTF-8 characters, with no control or format characters.
     *
     * The byte length is checked by the caller. This does not trim the name.
     */
    private static function isPrintableUtf8(string $value): bool
    {
        return $value !== ''
            && mb_check_encoding($value, 'UTF-8')
            && preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $value) === 0;
    }

    /**
     * Detects a repeated object key anywhere in the JSON text.
     *
     * Decoded keys are compared, so an escape cannot hide a second copy of a label.
     */
    private static function hasDuplicateKey(string $json): bool
    {
        /** @var list<array{object: bool, keys: array<string, true>, expectKey: bool}> $frames */
        $frames = [];
        $length = strlen($json);
        for ($index = 0; $index < $length; $index++) {
            $character = $json[$index];
            if ($character === '{' || $character === '[') {
                $frames[] = ['object' => $character === '{', 'keys' => [], 'expectKey' => $character === '{'];
            } elseif ($character === '}' || $character === ']') {
                array_pop($frames);
            } elseif ($character === ',' && $frames !== [] && $frames[array_key_last($frames)]['object']) {
                $frames[array_key_last($frames)]['expectKey'] = true;
            } elseif ($character === '"') {
                $start = $index;
                for ($index++; $index < $length && $json[$index] !== '"'; $index++) {
                    if ($json[$index] === '\\') {
                        $index++;
                    }
                }
                $top = array_key_last($frames);
                if ($top !== null && $frames[$top]['expectKey']) {
                    try {
                        $key = json_decode(substr($json, $start, $index - $start + 1), true, 2, JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        return true;
                    }
                    if (!is_string($key) || isset($frames[$top]['keys'][$key])) {
                        return true;
                    }
                    $frames[$top]['keys'][$key] = true;
                    $frames[$top]['expectKey'] = false;
                }
            }
        }

        return false;
    }
}
