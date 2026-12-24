<?php

/**
 * Tells the supervisor what one worker run did, as a JSON line and an exit code.
 */
declare(strict_types=1);

namespace Chim\Workers;

final class WorkerReport
{
    // Finished and nothing is left.
    public const DONE = 'done';
    // Finished a batch and more work is waiting: run again soon.
    public const MORE_PENDING = 'more_pending';
    // Nothing could be done now: disabled, no connector, no playthrough, locked, or waiting to retry.
    public const IDLE = 'idle';
    // The run itself failed, for example the database is down.
    public const FAILED = 'failed';

    private const EXIT_CODES = [
        self::DONE => 0,
        self::FAILED => 1,
        self::MORE_PENDING => 3,
        self::IDLE => 4,
    ];

    public int $unitsDone = 0;
    public int $unitsSkipped = 0;
    public int $unitsFailed = 0;
    public int $unitsPending = 0;

    /** @var array<int, string> */
    public array $errors = [];

    private string $status = self::DONE;
    private ?string $reason = null;

    /**
     * Starts an empty report for a worker.
     */
    public function __construct(public readonly string $worker)
    {
    }

    /**
     * Returns a report for a run that could not start its work, with the reason.
     */
    public static function idle(string $worker, string $reason): self
    {
        $report = new self($worker);
        $report->status = self::IDLE;
        $report->reason = $reason;

        return $report;
    }

    /**
     * Returns a report for a run that failed as a whole.
     */
    public static function failed(string $worker, string $error): self
    {
        $report = new self($worker);
        $report->status = self::FAILED;
        $report->errors[] = $error;

        return $report;
    }

    /**
     * Returns a report for a run whose pending units wait on another service that is still working on them (the
     * distro assistant's Core requests): more_pending even without progress, so the supervisor checks again soon.
     */
    public static function waiting(string $worker, int $unitsDone, int $pending): self
    {
        $report = new self($worker);
        $report->unitsDone = $unitsDone;
        $report->unitsPending = $pending;
        $report->status = $pending > 0 ? self::MORE_PENDING : self::DONE;

        return $report;
    }

    /**
     * Records a unit that failed and why; it will be tried again on a later run.
     */
    public function addFailure(string $unit, string $error): void
    {
        $this->unitsFailed++;
        $this->errors[] = "{$unit}: {$error}";
    }

    /** Leave the original source pending and use the supervisor's idle interval, without failure backoff. */
    public function deferred(): self
    {
        $this->unitsSkipped++;
        $this->status = self::IDLE;
        $this->reason = 'model_busy';
        return $this;
    }

    /**
     * Sets what is still pending after the run and the status that follows from it.
     *
     * With nothing pending the run is done. With work pending it is
     * "more_pending" when this run made progress, and idle when it could not
     * (every unit was locked, failed, or waiting to retry), so the supervisor
     * does not relaunch it in a tight loop.
     */
    public function finish(int $pending): self
    {
        $this->unitsPending = $pending;
        $this->status = match (true) {
            $pending === 0 => self::DONE,
            $this->unitsDone === 0 => self::IDLE,
            default => self::MORE_PENDING,
        };

        return $this;
    }

    /**
     * Returns the status of the run.
     */
    public function status(): string
    {
        return $this->status;
    }

    /**
     * Returns the process exit code for the status.
     */
    public function exitCode(): int
    {
        return self::EXIT_CODES[$this->status];
    }

    /**
     * Builds the JSON object printed by bin/worker.php.
     *
     * @return array<string, mixed>
     */
    public function toArray(int $durationMs): array
    {
        $result = [
            'worker' => $this->worker,
            'status' => $this->status,
            'units_done' => $this->unitsDone,
            'units_skipped' => $this->unitsSkipped,
            'units_failed' => $this->unitsFailed,
            'units_pending' => $this->unitsPending,
            'duration_ms' => $durationMs,
            'errors' => $this->errors,
        ];

        return $this->reason === null ? $result : $result + ['reason' => $this->reason];
    }
}
