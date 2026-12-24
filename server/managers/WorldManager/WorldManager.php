<?php

/**
 * Describes the world from the data the server has today: the location sent by the game and the game time.
 *
 * Hold, interior and weather come only from the location observation the caller has already checked
 * with LocationObservation. Crosshair and transient nearby observations use their exact catalog keys
 * when a CrosshairDescription is given.
 */
declare(strict_types=1);

namespace Chim\Managers\WorldManager;

use Chim\Lib\GameProfile;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\LocationManager\VicinityFinder;
use Chim\Managers\ReferenceResolver\RuntimeId;
use InvalidArgumentException;
use Throwable;

final class WorldManager implements WorldManagerInterface
{
    // gamets is GameDaysPassed x 10,000,000.
    public const GAMETS_PER_DAY = 10000000;
    // One game hour on the gamets scale, rounded to whole gamets; every manager that counts game hours uses it.
    public const GAMETS_PER_HOUR = 416667;

    // A new game starts on the 17th of Last Seed, 4E 201, at midnight; context.skyrim_start_date can move it.
    public const DEFAULT_START_DATE = '0201-08-17 00:00:00';
    // The days of the game's calendar year (GameProfile::calendarMonths()); every game chim serves has 365.
    public const DAYS_PER_YEAR = 365;


    /**
     * The calendar at gamets 0, read once per process: the day count from 1 Morning Star of year 0 and the gamets of the start time.
     *
     * @var array{day: int, offset: int}|null
     */
    private static ?array $start = null;

    /**
     * Keeps the description lookup for the crosshair item; null leaves every item without a description.
     */
    public function __construct(private readonly ?CrosshairDescription $descriptions = null)
    {
    }

    /**
     * Returns the world context, the independent crosshair item and any accepted loose-item sample.
     *
     * Hold, interior and weather are copied from the observation; a missing or unexpected value stays null.
     * A "vicinity" in the observation (LocationManager::vicinity()) is copied too, and left out when there is none.
     *
     * @param array<string, mixed>|null $crosshairTarget
     * @param array{hold?: string|null, interior?: bool|null, weather?: string|null, vicinity?: array<string, mixed>|null}|null $observation
     * @return array<string, mixed>
     */
    public function describe(int $gamets, ?string $locationName, ?array $crosshairTarget, ?array $observation = null, ?array $nearbyItems = null): array
    {
        $clock = self::clock($gamets);
        $items = [];
        if (is_array($crosshairTarget) && is_string($crosshairTarget['name'] ?? null) && $crosshairTarget['name'] !== '') {
            $item = [
                'name' => $crosshairTarget['name'],
                'type' => is_string($crosshairTarget['form_type'] ?? null) ? $crosshairTarget['form_type'] : null,
                'distance' => is_numeric($crosshairTarget['distance'] ?? null) ? (float) $crosshairTarget['distance'] : null,
                'looking_at' => true,
            ];
            // The loose-item sample is captured on the same frame; its row for this reference says whether taking it is theft.
            $crosshairRid = RuntimeId::tryParse($crosshairTarget['rid'] ?? null)?->value;
            foreach ($nearbyItems['items'] ?? [] as $row) {
                if ($crosshairRid !== null && ($row['rid'] ?? null) === $crosshairRid && ($row['stealing'] ?? false) === true) {
                    $item['stealing'] = true;
                }
            }
            $description = $this->descriptions?->describe($crosshairTarget);
            if ($description !== null) {
                $item['description'] = $description;
            }
            $items[] = $item;
        }
        $looseItems = [];
        if ($nearbyItems !== null && $this->descriptions !== null) {
            $crosshairRid = $items === [] ? null : RuntimeId::tryParse($crosshairTarget['rid'] ?? null)?->value;
            try {
                $looseItems = $this->descriptions->describeNearby($nearbyItems['items'], $crosshairRid);
            } catch (\Throwable $exception) {
                \Chim\Lib\SoftFailure::log('WorldManager', 'Describing nearby items', $exception);
                // Catalog failure removes only the optional sample.
                $looseItems = [];
            }
        }

        $hold = $observation['hold'] ?? null;
        $interior = $observation['interior'] ?? null;
        $weather = $observation['weather'] ?? null;
        // Indoors the sky cannot be seen, so the weather outside is not described.
        if ($interior === true || !in_array($weather, LocationObservation::WEATHER, true)) {
            $weather = null;
        }

        // The named place or nearby location the caller worked out from the player's position; anything malformed is dropped.
        $vicinity = $observation['vicinity'] ?? null;
        if (!is_array($vicinity) || !is_string($vicinity['name'] ?? null) || trim($vicinity['name']) === ''
            || !in_array($vicinity['relation'] ?? null, VicinityFinder::RELATIONS, true)) {
            $vicinity = null;
        }

        return [
            'location' => $locationName,
            ...($vicinity === null ? [] : ['vicinity' => $vicinity]),
            'hold' => is_string($hold) && $hold !== '' ? $hold : null,
            'interior' => is_bool($interior) ? $interior : null,
            'weather' => $weather,
            'date' => $clock['date'],
            'time' => $clock['time'],
            'period' => $clock['period'],
            'items' => $items,
            ...($looseItems === [] ? [] : [
                'looseItems' => $looseItems,
                'looseItemsPartial' => $nearbyItems['partial'] || count($looseItems) < count($nearbyItems['items']),
            ]),
        ];
    }

    /**
     * Converts gamets to a date of the game's calendar (GameProfile), a 12-hour time and a part of the day.
     *
     * The fraction of the day is taken as the time of day. Public so that
     * memories can be dated the same way as the dialogue prompt.
     *
     * @return array{date: string, time: string, period: string}
     */
    public static function clock(int $gamets): array
    {
        $start = self::start();
        [$days, $rest] = self::shiftedDay($gamets, $start['offset']);
        $minutesOfDay = intdiv($rest * 1440, self::GAMETS_PER_DAY);

        // Count days from 1 Morning Star of year 0, then walk years and months.
        $dayOfYear = $start['day'] + $days;
        $year = intdiv($dayOfYear, self::DAYS_PER_YEAR);
        $dayOfYear %= self::DAYS_PER_YEAR;
        $months = GameProfile::current()->calendarMonths();
        $monthName = (string) array_key_first($months);
        foreach ($months as $name => $days) {
            $monthName = $name;
            if ($dayOfYear < $days) {
                break;
            }
            $dayOfYear -= $days;
        }

        $hour = intdiv($minutesOfDay, 60);
        // About three in-game hours each (some nine real minutes at the default timescale), following Skyrim's light.
        $period = match (true) {
            $hour < 3 => 'late night',
            $hour < 5 => 'before dawn',
            $hour < 8 => 'early morning',
            $hour < 11 => 'morning',
            $hour < 14 => 'midday',
            $hour < 17 => 'afternoon',
            $hour < 20 => 'evening',
            default => 'night',
        };

        return [
            'date' => GameProfile::current()->dateText($dayOfYear + 1, $monthName, $year),
            'time' => sprintf('%d:%02d %s', $hour % 12 === 0 ? 12 : $hour % 12, $minutesOfDay % 60, $hour < 12 ? 'AM' : 'PM'),
            'period' => $period,
        ];
    }

    /**
     * Returns the calendar day of a gamets, counted from the start date, so day changes follow the dates clock() writes.
     *
     * With the default midnight start it is the whole game days passed.
     */
    public static function calendarDay(int $gamets): int
    {
        return self::shiftedDay($gamets, self::start()['offset'])[0];
    }

    /** Resolve a Skyrim date against the same calendar origin as the game clock. */
    public static function dayForDate(string $date): int {
        if (!self::isStartDate($date . ' 00:00:00')) {
            throw new InvalidArgumentException('Use a valid ' . GameProfile::current()->name() . ' date in YYYY-MM-DD format.');
        }
        return self::parseStart($date . ' 00:00:00')['day'] - self::start()['day'];
    }

    /** Format an arrival day for schedule rules without Gregorian leap years. */
    public static function dateForDay(int $day): string {
        $absolute = self::start()['day'] + $day;
        $remaining = $absolute % self::DAYS_PER_YEAR;
        foreach (array_values(GameProfile::current()->calendarMonths()) as $index => $length) {
            if ($remaining < $length) {
                return sprintf('%04d-%02d-%02d', intdiv($absolute, self::DAYS_PER_YEAR), $index + 1, $remaining + 1);
            }
            $remaining -= $length;
        }
        throw new InvalidArgumentException('Invalid calendar day.');
    }

    /**
     * Returns intdiv() and % of gamets plus the start offset by GAMETS_PER_DAY, without adding them first.
     *
     * The sum would overflow an int for game times near PHP_INT_MAX. The day and the rest of the day are split
     * before the offset is added, and the results are the same as dividing the sum, rounded toward zero.
     *
     * @return array{int, int}
     */
    private static function shiftedDay(int $gamets, int $offset): array
    {
        $days = intdiv($gamets, self::GAMETS_PER_DAY);
        $rest = $gamets % self::GAMETS_PER_DAY + $offset;
        if ($days < 0 && $rest > 0) {
            // A negative sum is still below zero, so it rounds up to the next day.
            return [$days + 1, $rest - self::GAMETS_PER_DAY];
        }

        return [$days + intdiv($rest, self::GAMETS_PER_DAY), $rest % self::GAMETS_PER_DAY];
    }

    /**
     * Returns the gamets that the start time adds to every game time before it is turned into a date; 0 at midnight.
     */
    public static function startOffset(): int
    {
        return self::start()['offset'];
    }

    /**
     * Tells whether a start date is exactly "YYYY-MM-DD HH:MM:SS" and a real date and time of the Skyrim calendar.
     *
     * The year is the Fourth Era year as four digits, from 0001. The calendar has no leap years,
     * so the 29th of Sun's Dawn (02-29) is refused. Nothing is trimmed or completed.
     */
    public static function isStartDate(mixed $value): bool
    {
        if (!is_string($value) || preg_match('/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\z/', $value, $parts) !== 1) {
            return false;
        }
        [, $year, $month, $day, $hour, $minute, $second] = array_map('intval', $parts);

        $lengths = array_values(GameProfile::current()->calendarMonths());

        return $year >= 1 && $month >= 1 && $month <= count($lengths) && $day >= 1 && $day <= $lengths[$month - 1]
            && $hour <= 23 && $minute <= 59 && $second <= 59;
    }

    /**
     * Sets the start date clock() uses; null makes the next date read the saved setting again.
     *
     * The setting is read once per process. ConfigManager calls this when the setting is saved,
     * and tests use it to set a date without a database.
     */
    public static function useStartDate(?string $date): void
    {
        if ($date !== null && !self::isStartDate($date)) {
            throw new InvalidArgumentException('A start date must be a real ' . GameProfile::current()->name()
                . ' date and time as YYYY-MM-DD HH:MM:SS.');
        }
        self::$start = $date === null ? null : self::parseStart($date);
    }

    /**
     * Returns the start of the calendar, reading the global setting the first time.
     *
     * A setting that cannot be read, or a stored value that is not a valid date, gives the default start,
     * so dates are always written and the game time itself is never changed.
     *
     * @return array{day: int, offset: int}
     */
    private static function start(): array
    {
        if (self::$start === null) {
            try {
                $date = (new ConfigManager())->get(ConfigManager::CONTEXT_SKYRIM_START_DATE);
            } catch (Throwable) {
                $date = null;
            }
            self::$start = self::parseStart(self::isStartDate($date) ? $date : self::DEFAULT_START_DATE);
        }

        return self::$start;
    }

    /**
     * Turns a checked start date into its day count from 1 Morning Star of year 0 and its time on the gamets scale.
     *
     * @return array{day: int, offset: int}
     */
    private static function parseStart(string $date): array
    {
        [$year, $month, $day, $hour, $minute, $second] = array_map('intval', preg_split('/[- :]/', $date));
        $dayOfYear = array_sum(array_slice(array_values(GameProfile::current()->calendarMonths()), 0, $month - 1)) + $day - 1;
        $seconds = $hour * 3600 + $minute * 60 + $second;

        // Rounded up, so a start at a whole minute writes that minute and not the one before.
        return [
            'day' => $year * self::DAYS_PER_YEAR + $dayOfYear,
            'offset' => intdiv($seconds * self::GAMETS_PER_DAY + 86399, 86400),
        ];
    }
}
