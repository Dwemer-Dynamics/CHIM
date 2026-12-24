<?php

/** Read-only Skyrim observations for the current load. Never persist a package as a CHIM task. */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\GameRpc\GameRpcClient;
use Chim\Managers\GameRpc\GameRpcException;

final class SkyrimRoutines {
    private const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Weekdays', 'Weekends', 'Mon/Wed/Fri', 'Tue/Thu'];

    /** Request one placed actor only. An offline or older client leaves CHIM editing available. */
    public static function read(string $play, int $npc): ?array {
        $session = Playthrough::findActiveSession();
        $path = __DIR__ . '/../../config/config.inc.php';
        if (($session['playthrough_id'] ?? null) !== $play || !is_file($path)) {
            return null;
        }
        $actors = Database::getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT plugin, refid FROM core_npc_actor WHERE character_id = ? AND plugin <> ''
                AND refid ~ '^00[0-9A-Fa-f]{6}$' LIMIT 2", [$npc]
        );
        if (count($actors) !== 1) {
            return null;
        }
        $params = $actors[0] + ['playthrough_id' => $play, 'session_id' => $session['session_id']];
        try {
            $result = GameRpcClient::fromConfig(require $path)->call('schedule.routines.get', $params, 800);
        } catch (GameRpcException|\InvalidArgumentException) {
            return null;
        }
        foreach ($params as $key => $value) {
            if (($result[$key] ?? null) !== $value) {
                return null;
            }
        }
        $raw = $result['routines'] ?? null;
        if (!is_array($raw) || !is_string($raw['rid'] ?? null) || !preg_match('/^[0-9A-Fa-f]{8}$/D', $raw['rid'])
            || !ScheduleWorker::matchesLocalId($raw['rid'], $params['refid']) || Playthrough::findActiveSession() !== $session) {
            return null;
        }

        return $raw;
    }

    /** Convert Skyrim's wildcard minute and calendar filters without inventing hours for fallback packages. */
    public static function rows(?array $raw): array {
        $rows = [];
        if (!is_array($raw['rows'] ?? null) || count($raw['rows']) > 48) {
            return [];
        }
        foreach ($raw['rows'] as $row) {
            if (!is_array($row) || !is_string($row['procedure'] ?? null) || !is_string($row['place'] ?? null)
                || !preg_match('/^[A-Za-z0-9_]{0,64}$/D', $row['procedure'])) {
                continue;
            }
            foreach (['hour' => [-1, 23], 'minute' => [-1, 59], 'duration' => [0, 1440],
                'weekday' => [-1, 10], 'month' => [-1, 11], 'date' => [0, 31]] as $key => [$low, $high]) {
                if (!is_int($row[$key] ?? null) || $row[$key] < $low || $row[$key] > $high) {
                    continue 2;
                }
            }
            $activity = $row['procedure'] ?: 'Unknown activity';
            $place = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_substr($row['place'], 0, 80)));
            $active = ($row['active'] ?? false) === true;
            $alias = ($row['alias'] ?? false) === true;
            $conditional = $alias || ($row['conditional'] ?? true) !== false;
            $timed = $row['hour'] >= 0 && $row['duration'] > 0;
            $start = $row['hour'] >= 0 ? $row['hour'] * 60 + max(0, $row['minute']) : 1440;
            $calendar = [];
            if ($row['weekday'] >= 0) {
                $calendar[] = self::DAYS[$row['weekday']];
            }
            if ($row['month'] >= 0) {
                $calendar[] = 'month ' . ($row['month'] + 1);
            }
            if ($row['date'] > 0) {
                $calendar[] = 'day ' . $row['date'];
            }
            $time = $start === 1440 ? 'No fixed time' : self::clock($start)
                . ($timed ? '–' . self::clock($start + $row['duration']) : ' (end unknown)');
            $description = match ($activity) {
                'KeepAnEyeOn' => 'Keep watch',
                'Sandbox' => 'Local activity (Sandbox)',
                default => $activity,
            };
            $label = $description . ($place === '' ? '' : ' · ' . $place);
            $detail = implode(' · ', array_filter([$active ? 'Active' : null, $alias ? 'Quest' : null,
                $conditional ? 'Conditional' : ($timed ? 'Expected' : 'Unscheduled'), $time, implode(', ', $calendar)]));
            // Use the package's weekday filter for warnings and today's gaps. Other filters stay advisory.
            $week = match ($row['weekday']) {
                -1 => 'daily',
                7 => 'weekly:mon,tue,wed,thu,fri',
                8 => 'weekly:sun,sat',
                9 => 'weekly:mon,wed,fri',
                10 => 'weekly:tue,thu',
                default => 'weekly:' . ScheduleRule::WEEK[$row['weekday']],
            };
            $rows[] = ['minute' => $start, 'label' => $label, 'detail' => $detail, 'active' => $active,
                'restricted' => $timed && !$conditional && !$calendar && in_array($activity, ['Sleep', 'Eat', 'KeepAnEyeOn', 'Guard'], true),
                'window' => $timed ? ['recurrence' => $week, 'arrive_minute' => $start, 'travel_minutes' => 0, 'duration_minutes' => $row['duration']] : null];
        }
        usort($rows, static fn (array $a, array $b): int => $a['minute'] <=> $b['minute']);

        return $rows;
    }

    /** Compare calendar days as well as times for packages with a known weekday. */
    public static function conflict(array $fields, array $rows, bool $restrictedOnly = false): string {
        if (!$fields['enabled']) {
            return '';
        }
        foreach ($rows as $row) {
            if ((!$restrictedOnly || $row['restricted']) && $row['window'] && ScheduleClock::overlaps($fields, $row['window'])) {
                return 'May overlap Skyrim · ' . $row['label'] . ' · ' . $row['detail'];
            }
        }
        return '';
    }

    /** Show gaps today when the date is known. Otherwise exclude every possible timed window. */
    public static function availability(array $items, array $rows, bool $partial = false, ?int $today = null): string {
        $windows = array_filter(array_column($rows, 'window'));
        foreach ($items as $item) {
            if ($item['enabled']) {
                $windows[] = $item;
            }
        }
        if (!$windows) {
            return (!$rows ? 'Skyrim routines unavailable. ' : ($partial ? 'Partial Skyrim schedule. ' : ''))
                . 'No known fixed windows. Availability is uncertain.';
        }
        $busy = [];
        foreach ($windows as $window) {
            $rule = ScheduleRule::parse($window['recurrence'] ?? 'daily');
            foreach ([-1440, 0, 1440] as $offset) {
                if ($today !== null) {
                    $arrival = $today + intdiv($offset, 1440);
                    if ($rule->next($arrival) !== $arrival) {
                        continue;
                    }
                }
                $start = $window['arrive_minute'] + $offset;
                $from = max(0, $start - $window['travel_minutes']);
                $to = min(1440, $start + $window['duration_minutes']);
                if ($to > $from) {
                    $busy[] = [$from, $to];
                }
            }
        }
        sort($busy);
        $free = [];
        $cursor = 0;
        foreach ([...$busy, [1440, 1440]] as [$from, $to]) {
            if ($from > $cursor) {
                $free[] = self::clock($cursor) . '–' . ($from === 1440 ? '24:00' : self::clock($from));
            }
            $cursor = max($cursor, $to);
        }
        $note = !$rows ? 'Skyrim routines unavailable. ' : ($partial ? 'Partial Skyrim schedule. ' : '');

        return $note . ($today === null ? '' : 'Today · ') . 'Gaps between known windows including travel · ' . ($free ? implode(', ', $free) : 'none');
    }

    private static function clock(int $minute): string {
        return sprintf('%02d:%02d', intdiv($minute % 1440, 60), $minute % 60);
    }
}
