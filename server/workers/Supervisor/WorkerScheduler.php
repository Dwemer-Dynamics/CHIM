<?php

/**
 * Decides which worker the supervisor runs next, and when, from how each
 * worker's last run ended.
 *
 * It does no input or output and reads no clock: the supervisor passes the
 * time in, so the decisions can be tested without waiting.
 *
 * - A run that left work (`more_pending`) is repeated soon.
 * - A run with nothing to do (`done`, `idle`) or that failed waits
 *   `idleSeconds`, then twice as long each time it again finds nothing, up
 *   to `maxIdleSeconds`.
 * - A run that produced something makes the workers listed after it due at
 *   once, because they work on what it produced (new memories are embedded,
 *   then summarized).
 * - A worker with an interval (a plugin's interval_seconds)
 *   runs again that long after each run that left no work, instead of
 *   waiting longer each time.
 */
declare(strict_types=1);

namespace Chim\Workers\Supervisor;

use Chim\Workers\WorkerReport;
use InvalidArgumentException;

final class WorkerScheduler
{
    /** @var array<string, float> When each worker should run next, in seconds. */
    private array $dueAt = [];

    /** @var array<string, int> How long each worker waits now when it finds nothing to do. */
    private array $idleWait = [];

    /** @var array<string, int> Fixed waits between runs of interval workers, in seconds. */
    private array $intervals = [];

    /**
     * Keeps the workers in the order they feed each other; all of them are due at once.
     *
     * @param list<string> $workers
     */
    public function __construct(
        private array $workers,
        private readonly int $pendingSeconds = 2,
        private readonly int $idleSeconds = 30,
        private readonly int $maxIdleSeconds = 300,
    ) {
        if ($workers === [] || $pendingSeconds < 0 || $idleSeconds < 1 || $maxIdleSeconds < $idleSeconds) {
            throw new InvalidArgumentException('The supervisor needs at least one worker and waits with idle <= max idle.');
        }
        foreach ($workers as $worker) {
            $this->dueAt[$worker] = 0.0;
            $this->idleWait[$worker] = $idleSeconds;
        }
    }

    /**
     * Replaces the planned workers, for example after a plugin was installed or switched off.
     *
     * Workers kept keep their plan; new ones are due at $now; removed ones are forgotten.
     *
     * @param list<string> $workers
     */
    public function replaceWorkers(array $workers, float $now): void
    {
        if ($workers === []) {
            throw new InvalidArgumentException('The supervisor needs at least one worker.');
        }
        $dueAt = [];
        $idleWait = [];
        foreach ($workers as $worker) {
            $dueAt[$worker] = $this->dueAt[$worker] ?? $now;
            $idleWait[$worker] = $this->idleWait[$worker] ?? $this->idleSeconds;
        }
        $this->workers = $workers;
        $this->dueAt = $dueAt;
        $this->idleWait = $idleWait;
    }

    /**
     * Sets the fixed wait of interval workers, replacing earlier ones; a worker not listed waits as usual.
     *
     * @param array<string, int> $intervals Worker name => seconds, at least 1.
     */
    public function setIntervals(array $intervals): void
    {
        $this->intervals = array_filter($intervals, static fn (int $seconds): bool => $seconds >= 1);
    }

    /**
     * Returns the worker that has waited longest past its time, or null when none is due yet.
     *
     * When several are equally late, the one earlier in the list wins, so a
     * chain runs in order.
     */
    public function next(float $now): ?string
    {
        $chosen = null;
        foreach ($this->workers as $worker) {
            if ($this->dueAt[$worker] <= $now && ($chosen === null || $this->dueAt[$worker] < $this->dueAt[$chosen])) {
                $chosen = $worker;
            }
        }

        return $chosen;
    }

    /**
     * Returns how many seconds remain until some worker is due, 0 when one already is.
     */
    public function secondsUntilNext(float $now): float
    {
        return max(0.0, min($this->dueAt) - $now);
    }

    /**
     * Returns when a worker runs next, in the same seconds as $now.
     */
    public function dueAt(string $worker): float
    {
        return $this->dueAt[$worker] ?? throw new InvalidArgumentException("Unknown worker '{$worker}'.");
    }

    /**
     * Makes a worker due now because new work was signalled for it, and resets its idle wait.
     */
    public function wake(string $worker, float $now): void
    {
        if (!isset($this->dueAt[$worker])) {
            throw new InvalidArgumentException("Unknown worker '{$worker}'.");
        }
        $this->dueAt[$worker] = min($this->dueAt[$worker], $now);
        $this->idleWait[$worker] = $this->idleSeconds;
    }

    /**
     * Plans a worker's next run from the status its last run ended with and the units it completed.
     */
    public function record(string $worker, string $status, int $unitsDone, float $now): void
    {
        if (!isset($this->dueAt[$worker])) {
            throw new InvalidArgumentException("Unknown worker '{$worker}'.");
        }

        if ($status === WorkerReport::MORE_PENDING) {
            $this->dueAt[$worker] = $now + $this->pendingSeconds;
            $this->idleWait[$worker] = $this->idleSeconds;
        } elseif (isset($this->intervals[$worker])) {
            $this->dueAt[$worker] = $now + $this->intervals[$worker];
        } else {
            // Nothing left, nothing possible, or a failure: wait, longer each time it repeats.
            $wait = $unitsDone > 0 ? $this->idleSeconds : $this->idleWait[$worker];
            $this->dueAt[$worker] = $now + $wait;
            $this->idleWait[$worker] = $unitsDone > 0 ? $this->idleSeconds : min($wait * 2, $this->maxIdleSeconds);
        }

        if ($unitsDone > 0) {
            // What this worker produced is the input of the ones after it.
            $later = array_slice($this->workers, array_search($worker, $this->workers, true) + 1);
            foreach ($later as $nextWorker) {
                $this->dueAt[$nextWorker] = min($this->dueAt[$nextWorker], $now);
                $this->idleWait[$nextWorker] = $this->idleSeconds;
            }
        }
    }
}
