<?php

/**
 * Writes the automatic NPC diaries of finished waits, one queued wait at a time, outside any game request.
 *
 * WaitIngress queues one job per authorized finished wait of the playing load;
 * a unit is one job, locked with WorkerUnit::tryLock() so no author's call is
 * paid for twice. WaitDiaries does the work: it checks again that the wait
 * belongs to the current load, and each consenting party member gets at most
 * one call, with no transaction or row lock held during it. A job is closed
 * with what happened to each author, never with an entry's text. A job whose
 * run failed stays open and waits 1, 2, 4… minutes before it is tried again.
 * Loading a save from before the wait deletes the wait and its job.
 */
declare(strict_types=1);

namespace Chim\Workers\WaitDiary;

use Chim\Core\Entities\System\RequestedDiary;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\Diary\WaitDiaries;
use Chim\Workers\WorkerInterface;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Throwable;

final class WaitDiaryWorker implements WorkerInterface
{
    public const NAME = 'wait-diary';

    // Jobs read at a time.
    private const BATCH = 20;

    /**
     * Uses the given manager; tests pass one with scripted providers.
     */
    public function __construct(private readonly ?WaitDiaries $diaries = null)
    {
    }

    /**
     * Returns the worker's command-line name.
     */
    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Describes the worker for "bin/worker.php list".
     */
    public function description(): string
    {
        return 'Writes the diary entries party NPCs were allowed to write after the player finished waiting.';
    }

    /**
     * Counts the open jobs of the active playthrough.
     */
    public function pendingUnits(): int
    {
        return RequestedDiary::countOpenWaitJobs();
    }

    /**
     * Does open jobs, oldest first, until none is left or a limit is reached.
     *
     * A job that failed recently is skipped until its retry time.
     */
    public function run(WorkerLimits $limits): WorkerReport
    {
        $diaries = $this->diaries ?? new WaitDiaries();
        $report = new WorkerReport(self::NAME);
        $waiting = array_map('intval', WorkerUnit::findWaitingKeys(self::NAME));
        $skipped = $waiting;
        $attempted = 0;

        while (!$limits->reached($attempted)) {
            $ids = RequestedDiary::findOpenWaitJobs(self::BATCH, $skipped);
            if ($ids === []) {
                break;
            }
            foreach ($ids as $id) {
                if ($limits->reached($attempted)) {
                    break 2;
                }
                $skipped[] = $id;
                if (!WorkerUnit::tryLock(self::NAME, $id)) {
                    $report->unitsSkipped++;
                    continue;
                }
                try {
                    $attempted++;
                    $diaries->runJob($id);
                    WorkerUnit::clear(self::NAME, (string) $id);
                    $report->unitsDone++;
                } catch (\Chim\Drivers\Llm\Exception\ModelDeferred) {
                    return $report->deferred();
                } catch (Throwable $exception) {
                    // Only the class is kept: a provider or database message could repeat a line.
                    WorkerUnit::recordFailure(self::NAME, (string) $id, $exception::class);
                    $report->addFailure('wait #' . $id, $exception::class);
                } finally {
                    WorkerUnit::unlock(self::NAME, $id);
                }
            }
        }

        return $report->finish(max(0, RequestedDiary::countOpenWaitJobs() - count($waiting)));
    }
}
