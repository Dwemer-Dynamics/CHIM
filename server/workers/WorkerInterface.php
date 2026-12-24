<?php

/**
 * Describes a background worker: a job that runs once, does a bounded amount of work, and exits.
 *
 * A worker keeps no progress of its own. Each run works out what is still
 * missing by comparing its sources with what it already produced, so running
 * it twice, or stopping it halfway, leaves the database as one complete run
 * would. The supervisor decides when to run it again.
 */
declare(strict_types=1);

namespace Chim\Workers;

interface WorkerInterface
{
    /**
     * Returns the name used on the command line and in logs, such as "middle-term".
     */
    public function name(): string;

    /**
     * Returns one line describing what the worker does.
     */
    public function description(): string;

    /**
     * Counts the units of work waiting now, without calling an LLM or writing anything.
     */
    public function pendingUnits(): int;

    /**
     * Does pending work until nothing is left or a limit is reached, and reports what happened.
     */
    public function run(WorkerLimits $limits): WorkerReport;
}
