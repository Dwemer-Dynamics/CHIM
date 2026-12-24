<?php

/**
 * Tests how the worker supervisor decides which worker runs next and when.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Workers\Supervisor\WorkerScheduler;
use Chim\Workers\Supervisor\WorkerSupervisor;
use Chim\Workers\Supervisor\WorkerWake;
use Chim\Workers\WorkerReport;
use PHPUnit\Framework\TestCase;

final class WorkerSchedulerTest extends TestCase
{
    private const CHAIN = ['memory-context', 'memory-embedding', 'middle-term'];

    /**
     * At start every worker is due, and they run in the order given.
     */
    public function testWorkersStartInOrder(): void
    {
        $scheduler = new WorkerScheduler(self::CHAIN, 2, 30, 300);

        $this->assertSame('memory-context', $scheduler->next(100.0));
        $scheduler->record('memory-context', WorkerReport::IDLE, 0, 100.0);
        $this->assertSame('memory-embedding', $scheduler->next(100.0));
        $scheduler->record('memory-embedding', WorkerReport::DONE, 0, 100.0);
        $this->assertSame('middle-term', $scheduler->next(100.0));
        $scheduler->record('middle-term', WorkerReport::DONE, 0, 100.0);
        $this->assertNull($scheduler->next(100.0));
        $this->assertSame(30.0, $scheduler->secondsUntilNext(100.0));
    }

    /**
     * A run that left work is repeated after the short pause.
     */
    public function testMorePendingRunsAgainSoon(): void
    {
        $scheduler = new WorkerScheduler(['memory-context'], 2, 30, 300);
        $scheduler->record('memory-context', WorkerReport::MORE_PENDING, 1, 100.0);

        $this->assertNull($scheduler->next(101.0));
        $this->assertSame('memory-context', $scheduler->next(102.0));
    }

    /**
     * Each run that again finds nothing doubles the wait, up to the maximum, and new work resets it.
     */
    public function testIdleWaitsDoubleUpToTheMaximum(): void
    {
        $scheduler = new WorkerScheduler(['memory-context'], 2, 30, 100);
        $waits = [];
        $now = 0.0;
        for ($run = 0; $run < 4; $run++) {
            $scheduler->record('memory-context', WorkerReport::IDLE, 0, $now);
            $waits[] = $scheduler->dueAt('memory-context') - $now;
            $now = $scheduler->dueAt('memory-context');
        }
        $this->assertSame([30.0, 60.0, 100.0, 100.0], $waits);

        $scheduler->record('memory-context', WorkerReport::MORE_PENDING, 1, $now);
        $scheduler->record('memory-context', WorkerReport::DONE, 0, $now);
        $this->assertSame(30.0, $scheduler->dueAt('memory-context') - $now);
    }

    /**
     * A failed run waits like an idle one, so a broken connector is not called in a tight loop.
     */
    public function testFailuresBackOff(): void
    {
        $scheduler = new WorkerScheduler(['memory-context'], 2, 30, 300);
        $scheduler->record('memory-context', WorkerReport::FAILED, 0, 0.0);
        $scheduler->record('memory-context', WorkerReport::FAILED, 0, 30.0);

        $this->assertSame(90.0, $scheduler->dueAt('memory-context'));
    }

    /**
     * New memories make the workers after the one that wrote them due at once, with their wait reset.
     */
    public function testProducedWorkWakesTheLaterWorkers(): void
    {
        $scheduler = new WorkerScheduler(self::CHAIN, 2, 30, 300);
        foreach (self::CHAIN as $worker) {
            $scheduler->record($worker, WorkerReport::IDLE, 0, 0.0);
            $scheduler->record($worker, WorkerReport::IDLE, 0, 30.0);
        }

        $scheduler->record('memory-context', WorkerReport::DONE, 2, 40.0);

        $this->assertSame('memory-embedding', $scheduler->next(40.0));
        $scheduler->record('memory-embedding', WorkerReport::DONE, 0, 40.0);
        $this->assertSame('middle-term', $scheduler->next(40.0));
        $this->assertSame(70.0, $scheduler->dueAt('memory-context'));
    }

    /**
     * A wake signal makes an idle worker due at once and resets its idle wait; the signal is used once.
     */
    public function testWakeSignalMakesAWorkerDueNow(): void
    {
        $scheduler = new WorkerScheduler(self::CHAIN, 2, 30, 300);
        $scheduler->record('middle-term', WorkerReport::IDLE, 0, 0.0);
        $scheduler->record('middle-term', WorkerReport::IDLE, 0, 30.0);
        $this->assertSame(90.0, $scheduler->dueAt('middle-term'));

        $scheduler->wake('middle-term', 40.0);
        $this->assertSame(40.0, $scheduler->dueAt('middle-term'));
        $scheduler->record('middle-term', WorkerReport::IDLE, 0, 40.0);
        $this->assertSame(70.0, $scheduler->dueAt('middle-term'));

        $directory = sys_get_temp_dir() . '/chim-wake-test-' . bin2hex(random_bytes(4));
        $wake = new WorkerWake($directory);
        $this->assertFalse($wake->consume('middle-term'));
        $this->assertTrue($wake->signal('middle-term'));
        $this->assertFalse($wake->signal('../escape'));
        $this->assertTrue($wake->consume('middle-term'));
        $this->assertFalse($wake->consume('middle-term'));
        @rmdir($directory);
    }

    /**
     * The report is the last JSON line a run prints; anything else, such as warnings, is ignored.
     */
    public function testReportIsTheLastJsonLine(): void
    {
        $output = "PHP Warning: something\n{\"worker\":\"memory-context\",\"status\":\"done\",\"units_done\":1}\n";

        $this->assertSame(
            ['worker' => 'memory-context', 'status' => 'done', 'units_done' => 1],
            WorkerSupervisor::lastJsonLine($output)
        );
        $this->assertNull(WorkerSupervisor::lastJsonLine("Fatal error\n"));
    }
}
