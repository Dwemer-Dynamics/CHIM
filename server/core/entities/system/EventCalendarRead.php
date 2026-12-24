<?php

/** Defines bounded calendar windows of existing happened observations without changing their producers. */
declare(strict_types=1);

namespace Chim\Core\Entities\System;

use Chim\Core\DbManager\Dao\EventCalendarReadDAO;
use Chim\Core\DbManager\Editor\EditError;
use Chim\Managers\WorldManager\WorldManager;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class EventCalendarRead
{
    private const GAME_DAY = 10000000;
    private const CSV_BYTES = 16777216;

    public static function read(array $query, bool $dayRecords = false, bool $export = false): array
    {
        $scope = $query['playthrough'] ?? null;
        $clock = $query['clock'] ?? null;
        if (!is_string($scope) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1
            || !in_array($clock, ['utc', 'game'], true)) {
            throw new InvalidArgumentException('Supply a canonical playthrough UUID and clock=utc or game.');
        }
        $all = $export && ($query['range'] ?? null) === 'all';
        if ($export && !in_array($query['range'] ?? null, ['day', 'all'], true)) {
            throw new InvalidArgumentException('Exports require range=day or all.');
        }
        $option = $clock === 'utc' ? 'month' : 'day';
        if ($dayRecords && $clock === 'utc') $option = 'date';
        $allowed = ['playthrough', 'clock'];
        if (!$all) $allowed[] = $option;
        if ($export) $allowed[] = 'range';
        elseif ($dayRecords) $allowed = [...$allowed, 'limit', 'offset'];
        if (array_diff(array_keys($query), $allowed) !== []) {
            throw new InvalidArgumentException('Supply month=YYYY-MM for UTC, or a nonnegative game day for game time.');
        }
        if ($all) {
            $window = ['clock' => $clock, 'range' => 'all'];
        } elseif ($clock === 'utc') {
            $date = $query['date'] ?? null;
            if ($dayRecords && (!is_string($date) || preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $date, $parts) !== 1
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
                throw new InvalidArgumentException('Supply a valid UTC date=YYYY-MM-DD.');
            }
            $month = $dayRecords ? substr($date, 0, 7) : ($query['month'] ?? null);
            if (!is_string($month) || preg_match('/\A[0-9]{4}-(?:0[1-9]|1[0-2])\z/', $month) !== 1
                || (int) substr($month, 0, 4) < 1 || (int) substr($month, 0, 4) > 9998) {
                throw new InvalidArgumentException('UTC month must be YYYY-MM, within years 0001–9998.');
            }
            $first = new DateTimeImmutable($month . '-01 00:00:00', new DateTimeZone('UTC'));
            $days = [];
            for ($day = 1; $day <= (int) $first->format('t'); $day++) {
                $days[] = ['day' => $day, 'label' => $month . '-' . sprintf('%02d', $day), 'available' => true];
            }
            $window = ['clock' => $clock, 'month' => $month, 'days' => $days,
                'from' => $first->format('Y-m-d H:i:s.uP'),
                'before' => $first->modify('+1 month')->format('Y-m-d H:i:s.uP')];
        } else {
            $day = $query['day'] ?? null;
            if ((!is_int($day) && !is_string($day)) || preg_match('/\A(?:0|[1-9][0-9]{0,11})\z/', (string) $day) !== 1
                || (int) $day > intdiv(PHP_INT_MAX, self::GAME_DAY) - 62) {
                throw new InvalidArgumentException('Game day must be canonical, nonnegative and leave a complete month within integer time.');
            }
            $window = self::gameMonth((int) $day);
        }
        if ($dayRecords) {
            $page = $export ? ['limit' => EventCalendarReadDAO::EXPORT_EVENTS, 'offset' => 0, 'export' => true] : [];
            foreach ($export ? [] : ['limit' => [50, 100], 'offset' => [0, 1000000]] as $key => [$default, $maximum]) {
                $value = $query[$key] ?? $default;
                if ((!is_int($value) && !is_string($value)) || preg_match('/\A(?:0|[1-9][0-9]{0,6})\z/', (string) $value) !== 1
                    || (int) $value > $maximum || ($key === 'limit' && (int) $value < 1)) {
                    throw new InvalidArgumentException('Calendar paging requires limit=1–100 and offset=0–1000000.');
                }
                $page[$key] = (int) $value;
            }
            if (!$all && $clock === 'utc') {
                $first = new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC'));
                $window = ['clock' => $clock, 'date' => $date, 'from' => $first->format('Y-m-d H:i:s.uP'),
                    'before' => $first->modify('+1 day')->format('Y-m-d H:i:s.uP')];
            } elseif (!$all) {
                $window = ['clock' => $clock, 'game_day' => (int) $day,
                    'label' => WorldManager::clock(self::dayStart((int) $day))['date'],
                    'from' => max(0, self::dayStart((int) $day)), 'before' => self::dayStart((int) $day + 1)];
            }
            if ($export) $window['range'] = $query['range'];
            return EventCalendarReadDAO::read($scope, $window, $page);
        }
        return EventCalendarReadDAO::read($scope, $window);
    }

    /**
     * Lists days with events: game days with their Tamrielic date, or UTC dates. Newest first by default.
     *
     * Optional before= (a game day, or a UTC date YYYY-MM-DD) pages back; after= instead lists the next days after it,
     * oldest first. limit is 1–100, default 60.
     */
    public static function days(array $query): array
    {
        $scope = $query['playthrough'] ?? null;
        $clock = $query['clock'] ?? null;
        if (!is_string($scope) || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $scope) !== 1
            || !in_array($clock, ['utc', 'game'], true)) {
            throw new InvalidArgumentException('Supply a canonical playthrough UUID and clock=utc or game.');
        }
        if (array_diff(array_keys($query), ['playthrough', 'clock', 'before', 'after', 'limit']) !== []) {
            throw new InvalidArgumentException('Day lists accept playthrough, clock, before, after and limit only.');
        }
        if (isset($query['before'], $query['after'])) throw new InvalidArgumentException('Day lists take before= or after=, not both.');
        $limit = $query['limit'] ?? '60';
        if (!is_string($limit) || preg_match('/\A[1-9][0-9]{0,2}\z/', $limit) !== 1 || (int) $limit > 100) {
            throw new InvalidArgumentException('Day lists take limit=1–100.');
        }
        $bound = static function (string $name) use ($query, $clock): int|string|null {
            $value = $query[$name] ?? null;
            if ($value === null) return null;
            $valid = is_string($value) && ($clock === 'game'
                ? preg_match('/\A(?:0|[1-9][0-9]{0,11})\z/', $value) === 1
                : preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) === 1 && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]));
            if (!$valid) throw new InvalidArgumentException($name . '= is a nonnegative game day, or a UTC date YYYY-MM-DD.');
            return $clock === 'game' ? (int) $value : $value;
        };
        $read = EventCalendarReadDAO::days($scope, $clock, $bound('before'), (int) $limit, WorldManager::startOffset(), $bound('after'));
        $days = array_map(static function (array $row) use ($clock): array {
            if ($clock === 'utc') return ['date' => $row['bucket'], 'label' => $row['bucket'], 'events' => $row['events'], 'quests' => $row['quests']];
            $day = (int) $row['bucket'];
            return ['game_day' => $day, 'label' => WorldManager::clock(max(0, self::dayStart($day)))['date'], 'events' => $row['events'], 'quests' => $row['quests']];
        }, $read['rows']);
        return ['playthrough_id' => $scope, 'clock' => $clock, 'selection' => 'happened_observations', 'days' => $days, 'more' => $read['more']];
    }

    /** Builds a complete private CSV before any response headers; the caller must close its stream. */
    public static function export(array $query): array
    {
        $records = self::read($query, dayRecords: true, export: true);
        $stream = @fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($stream === false) throw new RuntimeException('The export stream could not be created.');
        try {
            if (@fwrite($stream, "\xEF\xBB\xBF") !== 3) throw new RuntimeException('The export could not be written.');
            // Prefix formula-like cells and existing apostrophes so removing one prefix restores the original.
            // Plain numbers, such as a negative gamets, stay as they are.
            $cell = static function (string $value): string {
                if (preg_match('//u', $value) !== 1) throw new RuntimeException('An export field is not UTF-8.');
                if (preg_match('/\A-?\d+(?:\.\d+)?\z/', $value) === 1) return $value;
                return preg_match("/\A(?:'|[\t\r\n]|[\s\x{FEFF}]*[=+@-])/u", $value) === 1 ? "'" . $value : $value;
            };
            $columns = ['playthrough_id', 'clock', 'range', 'range_value', 'selection', 'label_source', 'event_id', 'event_type',
                'text', 'people_available', 'people', 'location_id', 'location_name', 'game_date', 'game_time', 'recorded_at_utc', 'gamets', 'gametm'];
            if (@fputcsv($stream, $columns, ',', '"', '', "\r\n") === false) throw new RuntimeException('The export could not be written.');
            $rangeValue = $records['range'] === 'all' ? 'all' : (string) ($records['date'] ?? $records['game_day']);
            // Count escaped JSON bytes without constructing repeated multi-megabyte participant names.
            $jsonStringSize = static function (string $value): array {
                if (preg_match('//u', $value) !== 1) throw new RuntimeException('An export field is not UTF-8.');
                $counts = count_chars($value, 1);
                $quotes = $counts[34] ?? 0;
                $bytes = 2 + strlen($value) + $quotes + ($counts[92] ?? 0);
                for ($byte = 0; $byte < 32; $byte++) {
                    $bytes += ($counts[$byte] ?? 0) * (in_array($byte, [8, 9, 10, 12, 13], true) ? 1 : 5);
                }
                return [$bytes, $quotes + 2];
            };
            foreach ($records['items'] as $item) {
                if ($item['recorded_at_utc'] === null) throw new RuntimeException('An event has an invalid recorded timestamp.');
                $game = $item['game_clock'];
                $values = [$records['playthrough_id'], $records['clock'], $records['range'], $rangeValue, $records['selection'], $records['label_source'],
                    $item['id'], $item['event_type'], $item['text'], $item['people_available'] ? 'true' : 'false',
                    '',
                    $item['location_id'] ?? '', $item['location_name'] ?? '', $game['date'] ?? '', $game['time'] ?? '',
                    $item['recorded_at_utc'], $item['gamets'], $item['gametm']];
                $values = array_map($cell, $values);
                $rowBytes = count($values) - 1 + 2;
                foreach ($values as $value) $rowBytes += strlen($value) + substr_count($value, '"') + (strpbrk($value, ",\" \t\r\n") !== false ? 2 : 0);
                $written = ftell($stream);
                if ($written === false) throw new RuntimeException('The export length could not be read.');
                $available = self::CSV_BYTES - $written - $rowBytes;
                $peopleBytes = 2;
                $peopleQuotes = 0;
                foreach ($item['people'] as $index => $person) {
                    $base = $person;
                    $base['name'] = null;
                    $base['role'] = null;
                    $encoded = json_encode($base, JSON_THROW_ON_ERROR);
                    $peopleBytes += strlen($encoded) + ($index > 0 ? 1 : 0);
                    $peopleQuotes += substr_count($encoded, '"');
                    foreach (['name', 'role'] as $key) {
                        if ($person[$key] !== null) {
                            [$bytes, $quotes] = $jsonStringSize($person[$key]);
                            $peopleBytes += $bytes - 4;
                            $peopleQuotes += $quotes;
                        }
                    }
                    if ($peopleBytes + $peopleQuotes + 2 > $available) throw EditError::conflict('The complete CSV exceeds 16 MiB. Choose a smaller export.');
                }
                if ($peopleBytes + ($item['people'] !== [] ? $peopleQuotes + 2 : 0) > $available) throw EditError::conflict('The complete CSV exceeds 16 MiB. Choose a smaller export.');
                $expected = $written + $rowBytes + $peopleBytes + ($item['people'] !== [] ? $peopleQuotes + 2 : 0);
                $values[10] = json_encode($item['people'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
                if (@fputcsv($stream, $values, ',', '"', '', "\r\n") === false) throw new RuntimeException('The export could not be written.');
                $size = ftell($stream);
                if ($size === false) throw new RuntimeException('The export length could not be read.');
                if ($size !== $expected) throw new RuntimeException('The export row length did not match its preflight.');
                if ($size > self::CSV_BYTES) throw EditError::conflict('The complete CSV exceeds 16 MiB. Choose a smaller export.');
            }
            $bytes = ftell($stream);
            if ($bytes === false || !@fflush($stream) || !@rewind($stream)) throw new RuntimeException('The export could not be completed.');
            return ['stream' => $stream, 'bytes' => $bytes, 'total_events' => $records['total_events'], 'event_types' => $records['event_types'],
                'filename' => 'adventure_' . $records['playthrough_id'] . '_' . $records['clock'] . '_' . $records['range'] . '_' . $rangeValue . '.csv'];
        } catch (Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    /** Derives month boundaries from the existing clock instead of copying its epoch/month table. */
    private static function gameMonth(int $anchor): array
    {
        $label = WorldManager::clock(self::dayStart($anchor))['date'];
        if (preg_match('/\A([0-9]+)(?:st|nd|rd|th) of (.+)\z/', $label, $parts) !== 1) {
            throw new RuntimeException('The native calendar label could not be read.');
        }
        $first = $anchor - (int) $parts[1] + 1;
        $month = $parts[2];
        $days = [];
        for ($index = 0; $index < 31; $index++) {
            $day = $first + $index;
            $date = WorldManager::clock(self::dayStart($day))['date'];
            if (!str_ends_with($date, ' of ' . $month)) break;
            $days[] = ['day' => $index + 1, 'label' => $date, 'game_day' => $day, 'available' => $day >= 0];
        }
        return ['clock' => 'game', 'month' => $month, 'days' => $days, 'first_game_day' => $first,
            'from' => max(0, self::dayStart($first)), 'before' => self::dayStart($first + count($days))];
    }

    /**
     * Returns the gamets at which a game day of the calendar begins.
     *
     * Game days are the calendar days of WorldManager::calendarDay(), so with a start time other
     * than midnight day 0 begins before gamets 0. With the default start it is day x 10,000,000.
     */
    private static function dayStart(int $day): int
    {
        return $day * self::GAME_DAY - WorldManager::startOffset();
    }
}
