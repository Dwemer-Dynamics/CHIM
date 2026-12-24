<?php

/**
 * Works out when an NPC schedule happens, from the game clock only.
 *
 * A schedule says at which minute of the game day the NPC arrives, how many
 * minutes of travel come before and how many minutes of activity come after.
 * Every answer is computed from a game time (gamets) and the calendar start
 * offset, never from the wall clock and never from what happened before, so
 * the same game time always gives the same occurrence: after waiting,
 * sleeping, fast travel or loading an older save, the schedule simply carries
 * on from the new game time. Nothing is stored or sent to the game here.
 */
declare(strict_types=1);

namespace Chim\Managers\ScheduleManager;

use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;

final class ScheduleClock
{
    public const MINUTES_PER_DAY = 1440;

    // visit: the NPC must be seen at the destination once in the activity window; stay: it is kept there for the whole window.
    public const KINDS = ['visit', 'stay'];
    public const TRAVEL_MAX_MINUTES = 720;

    // Where an occurrence is at a game time: not started, travelling, or in its activity window.
    public const PHASE_UPCOMING = 'upcoming';
    public const PHASE_TRAVEL = 'travel';
    public const PHASE_ACTIVITY = 'activity';

    // How an occurrence ends up, from an arrival the game reported.
    public const OUTCOME_PENDING = 'pending';
    public const OUTCOME_PRESENT = 'present';
    public const OUTCOME_COMPLETED = 'completed';
    public const OUTCOME_MISSED = 'missed';

    // The latest game time accepted, about 270,000 game years; day arithmetic stays far from integer overflow.
    public const GAMETS_MAX = 1000000000000000;

    /**
     * Returns the occurrence running at $gamets, or the next one to start when none is running.
     *
     * Occurrences that ended before $gamets are never returned, so a jump
     * forward skips them instead of catching up. Neither is one whose travel
     * would start before gamets 0: the game did not exist then, so every time
     * returned is at least 0 and 'day' is never negative. 'day' is the
     * calendar day of the arrival (as WorldManager::calendarDay() counts it),
     * which, with the schedule and its revision, names the occurrence.
     * An exhausted one-time schedule returns null.
     *
     * @param array{kind: string, arrive_minute: int, travel_minutes: int, duration_minutes: int} $times
     * @return array{day: int, kind: string, travel_starts_at: int, arrives_at: int, ends_at: int, phase: string}|null
     * @throws InvalidArgumentException When the game time or the start offset is out of range.
     */
    public static function occurrenceAt(array $times, int $gamets, int $startOffset): ?array
    {
        if ($gamets < 0 || $gamets > self::GAMETS_MAX) {
            throw new InvalidArgumentException('A schedule game time must be between 0 and ' . self::GAMETS_MAX . '.');
        }
        if ($startOffset < 0 || $startOffset >= WorldManager::GAMETS_PER_DAY) {
            throw new InvalidArgumentException('The calendar start offset must be within one game day.');
        }

        $day = intdiv($gamets + $startOffset, WorldManager::GAMETS_PER_DAY) - 1;
        $rule = ScheduleRule::parse($times['recurrence'] ?? 'daily');
        do {
            $day = $rule->next(max(0, $day));
            if ($day === null) {
                return null;
            }
            $occurrence = self::occurrence($times, $day, $startOffset);
            $day++;
        } while ($occurrence['ends_at'] <= $gamets || $occurrence['travel_starts_at'] < 0);

        $occurrence['phase'] = match (true) {
            $gamets < $occurrence['travel_starts_at'] => self::PHASE_UPCOMING,
            $gamets < $occurrence['arrives_at'] => self::PHASE_TRAVEL,
            default => self::PHASE_ACTIVITY,
        };

        return $occurrence;
    }

    /**
     * Returns the game times of the occurrence that arrives on calendar day $day.
     *
     * Travel may start on the day before and the activity may end on the day
     * after: windows roll over midnight. Each time is the first gamets whose
     * clock shows that minute, rounded up as WorldManager::clock() reads it.
     *
     * @param array{kind: string, arrive_minute: int, travel_minutes: int, duration_minutes: int} $times
     * @return array{day: int, kind: string, travel_starts_at: int, arrives_at: int, ends_at: int}
     */
    public static function occurrence(array $times, int $day, int $startOffset): array
    {
        $arrival = $day * self::MINUTES_PER_DAY + $times['arrive_minute'];

        return [
            'day' => $day,
            'kind' => $times['kind'],
            'travel_starts_at' => self::minuteToGamets($arrival - $times['travel_minutes'], $startOffset),
            'arrives_at' => self::minuteToGamets($arrival, $startOffset),
            'ends_at' => self::minuteToGamets($arrival + $times['duration_minutes'], $startOffset),
        ];
    }

    /**
     * Says how an occurrence stands at $gamets, given the game time of an arrival the game reported, if any.
     *
     * Only an observed arrival counts: having asked the game to send the NPC
     * is not an arrival. An arrival outside the occurrence's travel and
     * activity windows belongs to another occurrence and is ignored. A visit
     * is completed as soon as the arrival is seen; a stay is present until its
     * window ends and completed then. An occurrence whose window ended without
     * an arrival is missed for good: it is not made up later or moved to
     * another day.
     *
     * @param array{kind: string, travel_starts_at: int, ends_at: int} $occurrence
     */
    public static function outcome(array $occurrence, int $gamets, ?int $arrivedAt): string
    {
        $arrived = $arrivedAt !== null
            && $arrivedAt >= $occurrence['travel_starts_at'] && $arrivedAt < $occurrence['ends_at'] && $arrivedAt <= $gamets;
        if ($gamets >= $occurrence['ends_at']) {
            return $arrived ? self::OUTCOME_COMPLETED : self::OUTCOME_MISSED;
        }
        if (!$arrived) {
            return self::OUTCOME_PENDING;
        }

        return $occurrence['kind'] === 'visit' ? self::OUTCOME_COMPLETED : self::OUTCOME_PRESENT;
    }

    /**
     * Tells whether two schedules would ever have their travel or activity windows at the same time.
     *
     * A window may cross midnight, so compare nearby arrival days.
     * Windows that only touch, one
     * ending at the minute the other starts, do not overlap.
     *
     * @param array{arrive_minute: int, travel_minutes: int, duration_minutes: int} $a
     * @param array{arrive_minute: int, travel_minutes: int, duration_minutes: int} $b
     */
    public static function overlaps(array $a, array $b): bool
    {
        $startA = $a['arrive_minute'] - $a['travel_minutes'];
        $endA = $a['arrive_minute'] + $a['duration_minutes'];
        $startB = $b['arrive_minute'] - $b['travel_minutes'];
        $endB = $b['arrive_minute'] + $b['duration_minutes'];
        // Both spans lie within -720 and 2880 minutes, so two days either way cover every placement.
        for ($shift = -2 * self::MINUTES_PER_DAY; $shift <= 2 * self::MINUTES_PER_DAY; $shift += self::MINUTES_PER_DAY) {
            if ($startA < $endB + $shift && $startB + $shift < $endA
                && ScheduleRule::parse($a['recurrence'] ?? 'daily')->intersects(
                    ScheduleRule::parse($b['recurrence'] ?? 'daily'), intdiv($shift, self::MINUTES_PER_DAY)
                )) {
                return true;
            }
        }

        return false;
    }

    /**
     * Turns a minute counted from calendar day 0 into the first gamets whose game clock shows it.
     */
    private static function minuteToGamets(int $minute, int $startOffset): int
    {
        // Floor division, so a minute before day 0 (travel before the first arrival) stays on the earlier day.
        $day = intdiv($minute, self::MINUTES_PER_DAY);
        $rest = $minute % self::MINUTES_PER_DAY;
        if ($rest < 0) {
            $day--;
            $rest += self::MINUTES_PER_DAY;
        }

        return $day * WorldManager::GAMETS_PER_DAY
            + intdiv($rest * WorldManager::GAMETS_PER_DAY + self::MINUTES_PER_DAY - 1, self::MINUTES_PER_DAY)
            - $startOffset;
    }
}
