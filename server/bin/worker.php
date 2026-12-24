<?php

/**
 * Runs one background worker once and reports the result; meant to be launched by a supervisor.
 *
 *   php bin/worker.php list
 *   php bin/worker.php <name> --check
 *   php bin/worker.php <name> [--max-units=N] [--max-seconds=S]
 *   php bin/worker.php <name> --persistent
 *
 * "list" prints the workers. "--check" counts the pending work without
 * calling an LLM or writing anything. Otherwise the worker does at most N
 * units (default 1) or S seconds (default 120) of work. Every run prints one
 * JSON line and exits with: 0 done, 3 more work pending, 4 nothing could be
 * done now (disabled, no connector, no playthrough, locked, or waiting to
 * retry), 1 the run failed. "--persistent" runs a persistent plugin worker with no unit or
 * time limit until it returns or SIGTERM sets WorkerLimits::stopRequested(); the supervisor starts it that way.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\DiagnosticEvents;
use Chim\Lib\Logger;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerRegistry;
use Chim\Workers\WorkerReport;

require __DIR__ . '/../vendor/autoload.php';

$arguments = array_slice($argv, 1);
$name = $arguments[0] ?? '';
$options = [];
foreach (array_slice($arguments, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $argument, $match) !== 1) {
        fwrite(STDERR, "Unknown argument '{$argument}'." . PHP_EOL);
        exit(1);
    }
    $options[$match[1]] = $match[2] ?? true;
}

if ($name === '' || $name === 'list') {
    foreach (WorkerRegistry::names() as $workerName) {
        echo json_encode(['worker' => $workerName, 'description' => WorkerRegistry::create($workerName)->description()]) . PHP_EOL;
    }
    exit(0);
}

$startedAt = microtime(true);
try {
    $worker = WorkerRegistry::create($name);
    Database::boot();
    if (isset($options['check'])) {
        $pending = $worker->pendingUnits();
        echo json_encode(['worker' => $name, 'units_pending' => $pending], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($pending === 0 ? 0 : 3);
    }
    if (isset($options['persistent'])) {
        if (!in_array($name, PluginHost::shared()->persistentWorkerNames(), true)) {
            throw new InvalidArgumentException("Worker '{$name}' is not a persistent worker.");
        }
        // SIGTERM or Ctrl+C only sets the flag; the worker sees it in its loop and returns.
        $stop = false;
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function () use (&$stop): void {
            $stop = true;
        });
        pcntl_signal(SIGINT, static function () use (&$stop): void {
            $stop = true;
        });
        $report = $worker->run(new WorkerLimits(PHP_INT_MAX, PHP_INT_MAX, static function () use (&$stop): bool {
            return $stop;
        }));
    } else {
        $report = $worker->run(new WorkerLimits(
            (int) ($options['max-units'] ?? 1),
            (int) ($options['max-seconds'] ?? 120)
        ));
    }
} catch (Throwable $exception) {
    $report = WorkerReport::failed($name, $exception->getMessage());
    Logger::log(Logger::ERROR, 'Worker', "Worker {$name} failed (" . $exception::class . '): ' . $exception->getMessage());
}

// The supervisor records its own children's outcomes; a run started any other way (cron, by hand) records its own.
if (getenv('CHIM_WORKER_SUPERVISED') !== '1' && $name !== '') {
    if ($report->status() === WorkerReport::FAILED) {
        DiagnosticEvents::failure(DiagnosticEvents::WORKER_FAILED, ['worker' => $name]);
    } elseif ($report->status() !== WorkerReport::IDLE) {
        DiagnosticEvents::recover(DiagnosticEvents::WORKER_RECOVERED, ['worker' => $name]);
    }
}

echo json_encode($report->toArray((int) round((microtime(true) - $startedAt) * 1000)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;
exit($report->exitCode());
