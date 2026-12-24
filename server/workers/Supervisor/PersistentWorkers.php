<?php

/**
 * Keeps the persistent plugin workers running for the worker supervisor.
 *
 * A persistent worker, such as a chat bot holding a connection open, runs as one long `bin/worker.php <name>
 * --persistent` process instead of the supervisor's bounded runs. When it exits for any reason it is started again
 * after a wait that doubles with each quick exit (5 seconds up to 5 minutes) and starts over once a run lasted a
 * minute. replace() stops every running one and starts the new list, so switching a plugin off, uninstalling or
 * upgrading it, or changing its settings (each builds a new registry) stops or restarts its persistent workers.
 * Stopping sends SIGTERM, which the worker sees as WorkerLimits::stopRequested(), and kills a worker still running
 * after the grace time.
 */
declare(strict_types=1);

namespace Chim\Workers\Supervisor;

use Chim\Lib\Logger;

final class PersistentWorkers
{
    private const WORKER_SCRIPT = __DIR__ . '/../../bin/worker.php';
    // Each worker's error output goes to log/persistent-<name>.log, emptied at every start.
    private const LOG_DIRECTORY = __DIR__ . '/../../log';
    private const FIRST_RESTART_SECONDS = 5;
    private const MAX_RESTART_SECONDS = 300;
    // A run at least this long counts as healthy: the next restart waits the shortest time again.
    private const HEALTHY_RUN_SECONDS = 60;
    // How long a stopped worker may take to finish before it is killed.
    private const STOP_GRACE_SECONDS = 5;

    /** @var array<string, array{process: resource|null, pid: int|null, started_at: float|null, next_start_at: float, quick_exits: int, restarts: int, last_exit_code: int|null, last_error: string|null}> */
    private array $workers = [];
    // Set when stopAll() stopped a worker, so the next tick() reports a change and the heartbeat drops it at once.
    private bool $stoppedSinceTick = false;

    /**
     * Starts with the persistent workers to keep running, by their "<plugin id>:<worker name>".
     *
     * @param list<string> $names
     */
    public function __construct(array $names = [])
    {
        $this->replace($names, microtime(true));
    }

    /**
     * Stops every running persistent worker and keeps the new list instead; each one starts at the next tick().
     *
     * @param list<string> $names
     */
    public function replace(array $names, float $now): void
    {
        $this->stopAll();
        $this->workers = [];
        foreach (array_values(array_unique($names)) as $name) {
            $this->workers[$name] = [
                'process' => null, 'pid' => null, 'started_at' => null, 'next_start_at' => $now,
                'quick_exits' => 0, 'restarts' => 0, 'last_exit_code' => null, 'last_error' => null,
            ];
        }
    }

    /**
     * Notices workers that exited, plans their restart, and starts every worker that is due.
     *
     * Returns true when a worker exited, started or was stopped, so the supervisor rewrites its heartbeat at once.
     */
    public function tick(float $now): bool
    {
        $changed = $this->stoppedSinceTick;
        $this->stoppedSinceTick = false;
        foreach ($this->workers as $name => &$worker) {
            if ($worker['process'] !== null) {
                $status = proc_get_status($worker['process']);
                if ($status['running']) {
                    continue;
                }
                // A worker killed by a signal reports exit code -1; 128 + the signal is the shell's usual code.
                $exitCode = $status['signaled'] ? 128 + (int) $status['termsig'] : (int) $status['exitcode'];
                $this->settleExit($name, $worker, $exitCode, $now);
                $changed = true;
            }
            if ($now >= $worker['next_start_at']) {
                $this->start($name, $worker, $now);
                $changed = true;
            }
        }
        unset($worker);

        return $changed;
    }

    /**
     * Stops every running persistent worker: SIGTERM to all, then SIGKILL to those still running after the grace time.
     */
    public function stopAll(): void
    {
        $running = array_filter($this->workers, static fn (array $worker): bool => $worker['process'] !== null);
        if ($running === []) {
            return;
        }
        $this->stoppedSinceTick = true;
        foreach ($running as $worker) {
            proc_terminate($worker['process'], SIGTERM);
        }
        $deadline = microtime(true) + self::STOP_GRACE_SECONDS;
        foreach (array_keys($running) as $name) {
            $process = $this->workers[$name]['process'];
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(100_000);
            }
            if (proc_get_status($process)['running']) {
                proc_terminate($process, SIGKILL);
                Logger::log(Logger::WARN, 'WorkerSupervisor', "Persistent worker {$name} did not stop within " . self::STOP_GRACE_SECONDS . ' s; killed.');
            }
            proc_close($process);
            $this->workers[$name]['process'] = null;
            $this->workers[$name]['pid'] = null;
            Logger::log(Logger::INFO, 'WorkerSupervisor', "Persistent worker {$name} stopped.");
        }
    }

    /**
     * Returns what the heartbeat shows of each persistent worker.
     *
     * @return array<string, array{running: bool, pid: int|null, started_at: string|null, next_start_at: string|null, restarts: int, last_exit_code: int|null, last_error: string|null}>
     */
    public function status(): array
    {
        $status = [];
        foreach ($this->workers as $name => $worker) {
            $running = $worker['process'] !== null;
            $status[$name] = [
                'running' => $running,
                'pid' => $worker['pid'],
                'started_at' => $worker['started_at'] === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $worker['started_at']),
                'next_start_at' => $running ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $worker['next_start_at']),
                'restarts' => $worker['restarts'],
                'last_exit_code' => $worker['last_exit_code'],
                'last_error' => $worker['last_error'],
            ];
        }

        return $status;
    }

    /**
     * Starts one worker process, or plans another attempt when it cannot be started.
     *
     * @param array<string, mixed> $worker
     */
    private function start(string $name, array &$worker, float $now): void
    {
        $command = [PHP_BINARY, self::WORKER_SCRIPT, $name, '--persistent'];
        $environment = ['CHIM_WORKER_SUPERVISED' => '1'] + getenv();
        $logFile = self::LOG_DIRECTORY . '/persistent-' . preg_replace('/[^a-z0-9-]+/', '-', $name) . '.log';
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $logFile, 'w']], $pipes, null, $environment);
        if (!is_resource($process)) {
            $worker['next_start_at'] = $now + self::MAX_RESTART_SECONDS;
            $worker['last_error'] = 'The process could not be started.';
            Logger::log(Logger::ERROR, 'WorkerSupervisor', "Unable to start persistent worker {$name}.");
            return;
        }
        $worker['process'] = $process;
        $worker['pid'] = (int) proc_get_status($process)['pid'];
        $worker['started_at'] = $now;
        Logger::log(Logger::INFO, 'WorkerSupervisor', "Persistent worker {$name} started (pid {$worker['pid']}).");
    }

    /**
     * Records a worker's exit and plans its restart: a quick exit doubles the wait, a healthy run resets it.
     *
     * @param array<string, mixed> $worker
     */
    private function settleExit(string $name, array &$worker, int $exitCode, float $now): void
    {
        proc_close($worker['process']);
        $ranSeconds = $now - (float) $worker['started_at'];
        $worker['quick_exits'] = $ranSeconds >= self::HEALTHY_RUN_SECONDS ? 0 : $worker['quick_exits'] + 1;
        $wait = min(self::MAX_RESTART_SECONDS, self::FIRST_RESTART_SECONDS * 2 ** max(0, $worker['quick_exits'] - 1));
        $logFile = self::LOG_DIRECTORY . '/persistent-' . preg_replace('/[^a-z0-9-]+/', '-', $name) . '.log';
        $errors = is_file($logFile) ? trim((string) file_get_contents($logFile, false, null, max(0, (int) filesize($logFile) - 1000))) : '';
        $worker['process'] = null;
        $worker['pid'] = null;
        $worker['restarts']++;
        $worker['last_exit_code'] = $exitCode;
        $worker['last_error'] = $errors === '' ? null : $errors;
        $worker['next_start_at'] = $now + $wait;
        Logger::log(Logger::WARN, 'WorkerSupervisor', "Persistent worker {$name} exited with code {$exitCode} after "
            . (int) $ranSeconds . " s; restarting in {$wait} s." . ($errors === '' ? '' : ' ' . $errors));
    }
}
