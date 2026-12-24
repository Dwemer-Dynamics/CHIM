<?php

/**
 * Holds how much work one run may do: a number of units and a number of seconds, and whether the
 * supervisor asked a persistent worker to stop.
 */
declare(strict_types=1);

namespace Chim\Workers;

use Closure;
use InvalidArgumentException;

final class WorkerLimits
{
    private readonly float $startedAt;

    /**
     * Starts the clock of the run.
     *
     * $stopRequested, when given, tells whether the process was asked to stop (a persistent worker's SIGTERM).
     *
     * @param (Closure(): bool)|null $stopRequested
     * @throws InvalidArgumentException When a limit is not positive.
     */
    public function __construct(
        public readonly int $maxUnits = 1,
        public readonly int $maxSeconds = 120,
        private readonly ?Closure $stopRequested = null,
    ) {
        if ($maxUnits < 1 || $maxSeconds < 1) {
            throw new InvalidArgumentException('Worker limits must be positive.');
        }
        $this->startedAt = microtime(true);
    }

    /**
     * Tells whether the run must stop after having attempted $unitsAttempted units.
     *
     * A unit already started is always finished; the time limit only
     * prevents starting the next one.
     */
    public function reached(int $unitsAttempted): bool
    {
        return $unitsAttempted >= $this->maxUnits || microtime(true) - $this->startedAt >= $this->maxSeconds || $this->stopRequested();
    }

    /**
     * Tells whether the supervisor asked the run to stop. A persistent worker checks it in its loop and
     * returns soon after; a bounded run is never asked.
     */
    public function stopRequested(): bool
    {
        return $this->stopRequested !== null && ($this->stopRequested)();
    }

    /**
     * Returns the milliseconds since the run started.
     */
    public function elapsedMilliseconds(): int
    {
        return (int) round((microtime(true) - $this->startedAt) * 1000);
    }
}
