<?php

/**
 * Tests that ScheduleClock finds occurrences from the game clock alone, across midnight, time jumps and the
 * start offset, refuses overlapping daily windows and tells observed arrivals from missed occurrences.
 */
declare(strict_types=1);

namespace Chim\Tests\ScheduleManager;

use Chim\Managers\ScheduleManager\ScheduleClock;
use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ScheduleClockTest extends TestCase
{
    private const DAY = WorldManager::GAMETS_PER_DAY;

    /**
     * Arriving at 10:00 after an hour of travel, for two hours: each time is the first gamets whose clock shows that minute.
     */
    public function testOccurrenceTimesFollowTheGameClock(): void
    {
        $times = $this->times('visit', 600, 60, 120);

        $occurrence = ScheduleClock::occurrenceAt($times, 0, 0);

        $this->assertSame(0, $occurrence['day']);
        $this->assertSame(3750000, $occurrence['travel_starts_at']);
        $this->assertSame(4166667, $occurrence['arrives_at']);
        $this->assertSame(5000000, $occurrence['ends_at']);
        $this->assertSame(ScheduleClock::PHASE_UPCOMING, $occurrence['phase']);
        $this->assertSame('10:00 AM', WorldManager::clock($occurrence['arrives_at'])['time']);
        $this->assertSame('9:59 AM', WorldManager::clock($occurrence['arrives_at'] - 1)['time']);
    }

    /**
     * The phase follows the game time, and the next day's occurrence comes once the window ended.
     */
    public function testPhasesAndTheNextDay(): void
    {
        $times = $this->times('stay', 600, 60, 120);

        $this->assertSame(ScheduleClock::PHASE_TRAVEL, ScheduleClock::occurrenceAt($times, 3750000, 0)['phase']);
        $this->assertSame(ScheduleClock::PHASE_ACTIVITY, ScheduleClock::occurrenceAt($times, 4166667, 0)['phase']);
        $this->assertSame(ScheduleClock::PHASE_ACTIVITY, ScheduleClock::occurrenceAt($times, 4999999, 0)['phase']);
        $next = ScheduleClock::occurrenceAt($times, 5000000, 0);
        $this->assertSame(1, $next['day']);
        $this->assertSame(ScheduleClock::PHASE_UPCOMING, $next['phase']);
    }

    /**
     * A window crossing midnight belongs to the day of its arrival and is found from either side of midnight.
     */
    public function testWindowsRollOverMidnight(): void
    {
        // Leaves at 23:30 to arrive at 00:30, stays until 02:30.
        $times = $this->times('stay', 30, 60, 120);

        $beforeMidnight = ScheduleClock::occurrenceAt($times, 4 * self::DAY + 9800000, 0);
        $afterMidnight = ScheduleClock::occurrenceAt($times, 5 * self::DAY + 1000000, 0);

        $this->assertSame(5, $beforeMidnight['day']);
        $this->assertSame(ScheduleClock::PHASE_TRAVEL, $beforeMidnight['phase']);
        $this->assertSame($beforeMidnight, [...$afterMidnight, 'phase' => ScheduleClock::PHASE_TRAVEL]);
        $this->assertSame(ScheduleClock::PHASE_ACTIVITY, $afterMidnight['phase']);
        $this->assertSame(4 * self::DAY + 9791667, $beforeMidnight['travel_starts_at']);
    }

    /**
     * A jump forward skips the days in between instead of catching up, and a jump back gives the earlier day again.
     */
    public function testTimeJumpsAreNotCaughtUp(): void
    {
        $times = $this->times('visit', 600, 60, 120);
        $before = ScheduleClock::occurrenceAt($times, 2 * self::DAY, 0);
        $after = ScheduleClock::occurrenceAt($times, 30 * self::DAY + 4500000, 0);

        $this->assertSame(2, $before['day']);
        $this->assertSame(30, $after['day']);
        $this->assertSame(ScheduleClock::PHASE_ACTIVITY, $after['phase']);
        $this->assertSame($before, ScheduleClock::occurrenceAt($times, 2 * self::DAY, 0));
    }

    /**
     * A start date that is not midnight moves the windows with the clock the prompt shows.
     */
    public function testStartOffsetMovesTheClock(): void
    {
        WorldManager::useStartDate('0201-08-17 08:00:00');
        try {
            $offset = WorldManager::startOffset();
            $occurrence = ScheduleClock::occurrenceAt($this->times('visit', 600, 0, 60), 0, $offset);

            $this->assertSame('10:00 AM', WorldManager::clock($occurrence['arrives_at'])['time']);
            $this->assertSame(0, $occurrence['day']);
            $this->assertSame(0, WorldManager::calendarDay($occurrence['arrives_at']));
        } finally {
            WorldManager::useStartDate(null);
        }
    }

    /**
     * Windows overlap across midnight too, while windows that only touch do not.
     */
    public function testOverlapIncludesMidnightRollover(): void
    {
        // Leaves at 22:00 to arrive at 23:00, until 01:00.
        $late = $this->times('stay', 1380, 60, 120);

        $this->assertTrue(ScheduleClock::overlaps($late, $this->times('visit', 30, 0, 30)));
        $this->assertTrue(ScheduleClock::overlaps($this->times('visit', 30, 0, 30), $late));
        $this->assertTrue(ScheduleClock::overlaps($late, $this->times('visit', 1350, 0, 10)));
        // A visit ending at 22:00, and one starting at 01:00, only touch the late schedule.
        $this->assertFalse(ScheduleClock::overlaps($late, $this->times('visit', 1260, 60, 60)));
        $this->assertFalse(ScheduleClock::overlaps($late, $this->times('visit', 70, 10, 30)));
        $this->assertTrue(ScheduleClock::overlaps($late, $this->times('visit', 70, 11, 30)));
        $this->assertTrue(ScheduleClock::overlaps($this->times('stay', 720, 720, 720), $this->times('visit', 0, 0, 1)));
    }

    /**
     * Only an observed arrival inside the windows counts; without one the occurrence is missed, not made up.
     */
    public function testOutcomeNeedsAnObservedArrival(): void
    {
        $visit = ScheduleClock::occurrenceAt($this->times('visit', 600, 60, 120), 0, 0);
        $stay = ['kind' => 'stay'] + $visit;

        $this->assertSame(ScheduleClock::OUTCOME_PENDING, ScheduleClock::outcome($visit, 4500000, null));
        $this->assertSame(ScheduleClock::OUTCOME_COMPLETED, ScheduleClock::outcome($visit, 4500000, 4400000));
        $this->assertSame(ScheduleClock::OUTCOME_PRESENT, ScheduleClock::outcome($stay, 4500000, 4400000));
        $this->assertSame(ScheduleClock::OUTCOME_COMPLETED, ScheduleClock::outcome($stay, 5000000, 4400000));
        $this->assertSame(ScheduleClock::OUTCOME_MISSED, ScheduleClock::outcome($visit, 5000000, null));
        // An arrival of another day, or one after the game time asked about (an abandoned future), is ignored.
        $this->assertSame(ScheduleClock::OUTCOME_MISSED, ScheduleClock::outcome($visit, 5000000, 5000000));
        $this->assertSame(ScheduleClock::OUTCOME_PENDING, ScheduleClock::outcome($visit, 4000000, 4400000));
    }

    /**
     * At game start, an occurrence whose travel would have begun before gamets 0 is skipped, never given a negative time or day.
     */
    public function testNothingStartsBeforeTheGame(): void
    {
        // Leaves at 23:30 to arrive at 00:30: the first night's travel would start before the game.
        $first = ScheduleClock::occurrenceAt($this->times('visit', 30, 60, 120), 0, 0);
        // Arrives at 23:50 until 00:10: the window around the first midnight is day 0's, not day -1's.
        $late = ScheduleClock::occurrenceAt($this->times('visit', 1430, 0, 20), 0, 0);

        $this->assertSame(1, $first['day']);
        $this->assertSame(self::DAY - 208333, $first['travel_starts_at']);
        $this->assertSame(0, $late['day']);
        $this->assertSame(ScheduleClock::PHASE_UPCOMING, $late['phase']);
    }

    /**
     * Game times and offsets outside their ranges are refused rather than wrapped.
     */
    public function testRefusesOutOfRangeTimes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ScheduleClock::occurrenceAt($this->times('visit', 0, 0, 1), -1, 0);
    }

    /**
     * Builds the clock's view of a schedule.
     *
     * @return array{kind: string, arrive_minute: int, travel_minutes: int, duration_minutes: int}
     */
    private function times(string $kind, int $arrive, int $travel, int $duration): array
    {
        return ['kind' => $kind, 'arrive_minute' => $arrive, 'travel_minutes' => $travel, 'duration_minutes' => $duration];
    }
}
