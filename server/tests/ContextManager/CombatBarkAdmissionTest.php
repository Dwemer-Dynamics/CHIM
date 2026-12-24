<?php

/**
 * Tests the combat bark admission: one shared time for the whole world, each speaker's own period, and a fixed clock.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\CombatBarkAdmission;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class CombatBarkAdmissionTest extends TestCase
{
    private const START = '2026-11-24 18:00:00.000000';

    private ?DateTimeImmutable $stored = null;
    private int $writes = 0;

    /**
     * The first bark is admitted; refused barks inside the period store nothing, so it still ends 30 seconds after the admitted one.
     */
    public function testRefusedBarksDoNotRefreshTheTime(): void
    {
        $admission = $this->memoryAdmission();
        $this->assertTrue($admission->admit(30, $this->at(0)));

        foreach ([5, 20, 29] as $second) {
            $this->assertFalse($admission->admit(30, $this->at($second)));
        }
        $this->assertEquals($this->at(0), $this->stored);

        $this->assertTrue($admission->admit(30, $this->at(30)));
        $this->assertEquals($this->at(30), $this->stored);
        $this->assertSame(2, $this->writes);
    }

    /**
     * Actor A's bark silences actor B too; at the same moment B with 60 seconds is refused while A with 30 is admitted.
     */
    public function testAnotherActorIsSilencedForItsOwnPeriod(): void
    {
        $admission = $this->memoryAdmission();
        $this->assertTrue($admission->admit(30, $this->at(0)));

        $this->assertFalse($admission->admit(60, $this->at(20)), 'B is silenced by A.');
        $this->assertFalse($admission->admit(60, $this->at(45)), 'B still waits for its own 60 seconds.');
        $this->assertEquals($this->at(0), $this->stored);

        $this->assertTrue($admission->admit(30, $this->at(45)), 'A at the same moment only needs 30.');
        $this->assertFalse($admission->admit(60, $this->at(60)), 'B now waits from A\'s new bark.');
        $this->assertTrue($admission->admit(60, $this->at(105)));
    }

    /**
     * The period ends exactly at its last second: one microsecond before is refused, the second itself is admitted.
     */
    public function testPeriodEndsExactly(): void
    {
        $last = $this->at(0);

        $this->assertFalse(CombatBarkAdmission::periodHasPassed($last, 30, $last->modify('+29 seconds +999999 microseconds')));
        $this->assertTrue(CombatBarkAdmission::periodHasPassed($last, 30, $this->at(30)));
        $this->assertTrue(CombatBarkAdmission::periodHasPassed(null, 30, $last));
    }

    /**
     * A bark stored at 01:59:50 EDT, 10 seconds before New York falls back, ends 30 real seconds later, at 01:00:20 EST, not an hour after.
     */
    public function testPeriodEndsAfterElapsedSecondsAcrossDaylightSavingFallback(): void
    {
        $utc = new DateTimeZone('UTC');
        $last = (new DateTimeImmutable('2026-11-01 05:59:50', $utc))->setTimezone(new DateTimeZone('America/New_York'));
        $expiry = new DateTimeImmutable('2026-11-01 06:00:20', $utc);
        $this->assertSame('2026-11-01 01:59:50 EDT', $last->format('Y-m-d H:i:s T'));

        $this->assertFalse(CombatBarkAdmission::periodHasPassed($last, 30, $expiry->modify('-1 microsecond')));
        $this->assertTrue(CombatBarkAdmission::periodHasPassed($last, 30, $expiry));
    }

    /**
     * Returns an admission that keeps the time in this test, counting writes.
     */
    private function memoryAdmission(): CombatBarkAdmission
    {
        return new CombatBarkAdmission(
            fn (): ?DateTimeImmutable => $this->stored,
            function (DateTimeImmutable $now): void {
                $this->stored = $now;
                $this->writes++;
            }
        );
    }

    /**
     * Returns the fixed test clock $seconds after the start, in UTC.
     */
    private function at(int $seconds): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::START, new DateTimeZone('UTC')))->modify('+' . $seconds . ' seconds');
    }
}
