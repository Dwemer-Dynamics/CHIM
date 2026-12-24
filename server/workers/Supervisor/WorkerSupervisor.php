<?php

/**
 * Keeps the background workers running: it starts `bin/worker.php <name>`
 * whenever WorkerScheduler says a worker is due, one run at a time, and
 * writes a heartbeat file the status page reads.
 *
 * Each run is its own PHP process, so a run that crashes or leaks memory
 * never takes the supervisor down with it, and every run starts with fresh
 * settings and a fresh database connection. Only one supervisor runs per
 * installation: a second one finds the lock file held and exits.
 *
 * Persistent plugin workers are not planned: PersistentWorkers keeps each one running in its own
 * process, checked between runs, and the supervisor stops them when it stops.
 */
declare(strict_types=1);

namespace Chim\Workers\Supervisor;

use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Workers\WorkerReport;
use Closure;
use RuntimeException;
use Throwable;

final class WorkerSupervisor
{
    public const HEARTBEAT_FILE = __DIR__ . '/../../cache/worker-supervisor.json';
    public const LOCK_FILE = __DIR__ . '/../../cache/worker-supervisor.lock';
    // The status page treats an older heartbeat as a stopped supervisor.
    public const HEARTBEAT_STALE_SECONDS = 120;

    private const WORKER_SCRIPT = __DIR__ . '/../../bin/worker.php';
    // The heartbeat is rewritten at least this often while the supervisor waits.
    private const HEARTBEAT_SECONDS = 30;

    private bool $stopRequested = false;

    /** @var array<string, array<string, mixed>> The last report and timing of each worker, as written to the heartbeat. */
    private array $lastRuns = [];

    /** @var resource|null */
    private $lock = null;

    private float $startedAt;

    /**
     * Keeps the scheduler and the worker names it plans, and the limits passed to each run.
     *
     * $reloadWorkers, when given, is asked between runs for a new worker
     * list and returns null while nothing changed; plugin installs,
     * upgrades and switch-offs change the list without a restart.
     *
     * @param list<string> $workers
     * @param (Closure(): (list<string>|null))|null $reloadWorkers
     */
    public function __construct(
        private readonly WorkerScheduler $scheduler,
        private array $workers,
        private readonly int $maxSeconds = 120,
        private readonly WorkerWake $wake = new WorkerWake(),
        private readonly ?Closure $reloadWorkers = null,
        private readonly PersistentWorkers $persistent = new PersistentWorkers(),
    ) {
        $this->startedAt = microtime(true);
    }

    /**
     * Switches to a new worker list when the reload callback has one.
     */
    private function reloadWorkers(float $now): void
    {
        if ($this->reloadWorkers === null) {
            return;
        }
        try {
            $workers = ($this->reloadWorkers)();
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'WorkerSupervisor', 'Reloading the worker list failed: ' . $exception->getMessage());
            return;
        }
        if ($workers === null || $workers === [] || $workers === $this->workers) {
            return;
        }
        $this->scheduler->replaceWorkers($workers, $now);
        $this->lastRuns = array_intersect_key($this->lastRuns, array_flip($workers));
        $this->workers = $workers;
        Logger::log(Logger::INFO, 'WorkerSupervisor', 'Workers reloaded: ' . implode(', ', $workers));
    }

    /**
     * Makes every worker with a waiting wake signal (WorkerWake) due now.
     */
    private function applyWakeSignals(float $now): void
    {
        foreach ($this->workers as $worker) {
            if ($this->wake->consume($worker)) {
                $this->scheduler->wake($worker, $now);
            }
        }
    }

    /**
     * Runs workers until SIGTERM or SIGINT arrives; returns false when another supervisor already runs.
     */
    public function run(): bool
    {
        if (!$this->acquireLock()) {
            return false;
        }

        // Stop between runs; a run in progress is allowed to finish its unit.
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $this->stopRequested = true);
        pcntl_signal(SIGINT, fn () => $this->stopRequested = true);

        Logger::log(Logger::INFO, 'WorkerSupervisor', 'Started with workers: ' . implode(', ', $this->workers));
        DiagnosticEvents::startup(DiagnosticEvents::ROLE_WORKER);
        $lastHeartbeat = 0.0;
        while (!$this->stopRequested) {
            $now = microtime(true);
            $this->reloadWorkers($now);
            if ($this->persistent->tick($now)) {
                $this->writeHeartbeat();
                $lastHeartbeat = $now;
            }
            $this->applyWakeSignals($now);
            $worker = $this->scheduler->next($now);
            if ($worker !== null) {
                $this->runWorker($worker);
                $this->writeHeartbeat();
                $lastHeartbeat = microtime(true);
                continue;
            }
            if ($now - $lastHeartbeat >= self::HEARTBEAT_SECONDS) {
                $this->writeHeartbeat();
                $lastHeartbeat = $now;
            }
            // Short sleeps so a stop signal is noticed quickly.
            usleep((int) (min(1.0, $this->scheduler->secondsUntilNext($now)) * 1_000_000) + 1000);
        }

        $this->persistent->stopAll();
        Logger::log(Logger::INFO, 'WorkerSupervisor', 'Stopped.');
        @unlink(self::HEARTBEAT_FILE);
        flock($this->lock, LOCK_UN);

        return true;
    }

    /**
     * Runs one worker as a child process, reads the JSON line it prints and plans its next run.
     */
    private function runWorker(string $worker): void
    {
        $startedAt = microtime(true);
        $command = [PHP_BINARY, self::WORKER_SCRIPT, $worker, '--max-seconds=' . $this->maxSeconds];
        // Error output goes to a temporary file, so a run that writes a lot of it can never block on a full pipe.
        $errorFile = tmpfile();
        // The child sees it is supervised, so it leaves the journal entry for this run to the supervisor.
        $environment = ['CHIM_WORKER_SUPERVISED' => '1'] + getenv();
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errorFile], $pipes, null, $environment);
        if (!is_resource($process)) {
            DiagnosticEvents::failure(DiagnosticEvents::WORKER_FAILED, ['worker' => $worker]);
            throw new RuntimeException("Unable to start bin/worker.php {$worker}.");
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        rewind($errorFile);
        $errorOutput = (string) stream_get_contents($errorFile);
        fclose($errorFile);
        // Logger writes through error_log, which is error output in a child without an error_log setting of its own
        // (a child does not inherit the supervisor's -d settings). Those lines go on to the supervisor's own error log,
        // so a worker's log lines (npc_script_log and the rest) reach the server log instead of being dropped here.
        foreach (preg_split('/\R/', $errorOutput, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            error_log($line);
        }
        $errors = self::lastLines($errorOutput);

        $report = self::lastJsonLine($output);
        if ($report === null) {
            // The run died before printing its report (a fatal error, out of memory, a kill).
            $message = $errors !== '' ? $errors : "exit code {$exitCode}, no report";
            $report = WorkerReport::failed($worker, $message)->toArray((int) round((microtime(true) - $startedAt) * 1000));
        }
        $status = is_string($report['status'] ?? null) ? $report['status'] : WorkerReport::FAILED;
        $unitsDone = is_int($report['units_done'] ?? null) ? $report['units_done'] : 0;

        $finishedAt = microtime(true);
        $this->scheduler->record($worker, $status, $unitsDone, $finishedAt);
        $this->lastRuns[$worker] = [
            'finished_at' => self::isoTime($finishedAt),
            'next_run_at' => self::isoTime($this->scheduler->dueAt($worker)),
            'report' => $report,
        ];

        $unitsFailed = is_int($report['units_failed'] ?? null) ? $report['units_failed'] : 0;
        if ($status === WorkerReport::FAILED || $unitsFailed > 0) {
            DiagnosticEvents::failure(DiagnosticEvents::WORKER_FAILED, ['worker' => $worker]);
        } else {
            DiagnosticEvents::recover(DiagnosticEvents::WORKER_RECOVERED, ['worker' => $worker]);
        }

        // Quiet runs are not logged, or an idle server would fill the log.
        if ($unitsDone > 0 || $status === WorkerReport::FAILED || ($report['units_failed'] ?? 0) > 0) {
            $level = Logger::DEBUG;
            if ($status === WorkerReport::FAILED) {
                $level = Logger::ERROR;
            } elseif (($report['units_failed'] ?? 0) > 0) {
                $level = Logger::WARN;
            }
            Logger::log($level, 'WorkerSupervisor', json_encode($report, JSON_UNESCAPED_UNICODE));
        }
    }

    /**
     * Writes what the supervisor is doing for the status page, replacing the file in one step.
     */
    private function writeHeartbeat(): void
    {
        $now = microtime(true);
        $runs = [];
        foreach ($this->workers as $worker) {
            $runs[$worker] = $this->lastRuns[$worker] ?? ['next_run_at' => self::isoTime($this->scheduler->dueAt($worker))];
        }
        $heartbeat = [
            'pid' => getmypid(),
            'started_at' => self::isoTime($this->startedAt),
            'updated_at' => self::isoTime($now),
            'updated_at_unix' => (int) $now,
            'workers' => $runs,
            // The persistent plugin workers it keeps running.
            'persistent' => $this->persistent->status(),
        ];

        $temporary = self::HEARTBEAT_FILE . '.' . getmypid() . '.tmp';
        if (file_put_contents($temporary, json_encode($heartbeat, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) === false) {
            Logger::log(Logger::ERROR, 'WorkerSupervisor', "Unable to write {$temporary}.");
            return;
        }
        // The web server reads it as another user of the same group.
        @chmod($temporary, 0664);
        rename($temporary, self::HEARTBEAT_FILE);
    }

    /**
     * Takes the installation-wide lock that keeps a second supervisor from starting.
     */
    private function acquireLock(): bool
    {
        $lock = fopen(self::LOCK_FILE, 'c');
        if ($lock === false) {
            throw new RuntimeException('Unable to open ' . self::LOCK_FILE . '.');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return false;
        }
        $this->lock = $lock;

        return true;
    }

    /**
     * Returns the last line of a run's output that is a JSON object, which is its report.
     *
     * @return array<string, mixed>|null
     */
    public static function lastJsonLine(string $output): ?array
    {
        $lines = array_reverse(preg_split('/\R/', trim($output)) ?: []);
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && isset($decoded['worker'])) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * Keeps the end of a run's error output, where PHP prints the fatal error that stopped it.
     */
    private static function lastLines(string $errors): string
    {
        $errors = trim($errors);

        return strlen($errors) > 1000 ? '...' . substr($errors, -1000) : $errors;
    }

    /**
     * Formats a time in seconds as an ISO 8601 date in UTC.
     */
    private static function isoTime(float $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int) $seconds);
    }
}
