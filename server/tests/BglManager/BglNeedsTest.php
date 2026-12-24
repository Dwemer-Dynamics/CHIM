<?php

/**
 * Tests the 8/8/8 accounting of Background Life drive rows: hours per activity, hours awake and the prompt lines.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Core\Entities\System\BglHistory;
use Chim\Managers\BglManager\BglNeeds;
use Chim\Managers\WorldManager\WorldManager;
use PHPUnit\Framework\TestCase;

final class BglNeedsTest extends TestCase
{
    private const HOUR = WorldManager::GAMETS_PER_HOUR;
    private const DAY = WorldManager::GAMETS_PER_DAY;

    /**
     * Each row lasts until the next one; a stay counts as its intent, a release as the NPC's own day, which rests.
     */
    public function testAccountCountsEachRowUntilTheNext(): void
    {
        $now = 3 * self::DAY;
        $rows = [
            self::row(1, 'release', $now - 60 * self::HOUR),
            self::row(2, 'travel', $now - 20 * self::HOUR),
            self::row(3, 'stay', $now - 18 * self::HOUR, ['intent' => 'work']),
            self::row(4, 'stay', $now - 10 * self::HOUR),
            self::row(5, 'travel', $now - 9 * self::HOUR, [], BglHistory::REJECTED),
            self::row(6, 'stay', $now - 6 * self::HOUR, ['intent' => 'eat']),
            self::row(7, 'stay', $now + self::HOUR, ['intent' => 'sleep']),
        ];

        $needs = BglNeeds::account(array_reverse($rows), $now);

        // The release began before the 48-hour window, so only its last 28 hours count; the rejected row and the future one do not.
        self::assertEqualsWithDelta(['own' => 28.0, 'travel' => 2.0, 'work' => 8.0, 'relax' => 4.0, 'eat' => 6.0], $needs['hours'], 0.2);
        self::assertEqualsWithDelta(20.0, $needs['awake'], 0.1, 'awake since the release ended');
        self::assertSame('eat', $needs['activity']);

        $slept = BglNeeds::account([...$rows, self::row(8, 'stay', $now - 2 * self::HOUR, ['intent' => 'sleep'])], $now);
        self::assertSame(0.0, $slept['awake'], 'asleep now');
        self::assertSame(['hours' => [], 'awake' => null, 'activity' => null, 'slept' => null], BglNeeds::account([], $now));
        self::assertSame(2.0, $slept['slept']);
        self::assertNull($needs['slept']);
    }

    /**
     * The prompt says when it is night, when the NPC is tired or exhausted, and how the last 48 hours went.
     */
    public function testPromptLines(): void
    {
        $night = 2 * self::DAY + 23 * self::HOUR;
        self::assertTrue(BglNeeds::isNight($night));
        self::assertFalse(BglNeeds::isNight(2 * self::DAY + 12 * self::HOUR));
        self::assertSame(23, BglNeeds::hour($night));

        $lines = BglNeeds::promptLines(['hours' => ['travel' => 1.5, 'work' => 8.0], 'awake' => 31.0, 'activity' => 'work'], $night, 'Lydia', 30.0);
        self::assertCount(4, $lines);
        self::assertStringStartsWith('It is night (', $lines[0]);
        self::assertSame('Lydia has been awake for about 31 hours.', $lines[1]);
        self::assertStringStartsWith("The last 48 hours of Lydia's plan: 1.5 h travelling, 8 h working.", $lines[2]);
        self::assertStringStartsWith('Lydia is exhausted', $lines[3]);
        self::assertSame([], BglNeeds::promptLines(['hours' => [], 'awake' => null, 'activity' => null], 2 * self::DAY + 12 * self::HOUR, 'Lydia', 30.0));
    }

    /**
     * Returns an executed drive row.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function row(int $id, string $action, int $gamets, array $args = [], string $status = BglHistory::EXECUTED): array
    {
        return ['id' => $id, 'action' => $action, 'gamets' => $gamets, 'args' => $args, 'status' => $status];
    }
}
