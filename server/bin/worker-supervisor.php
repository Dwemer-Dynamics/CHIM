<?php

/**
 * Starts the worker supervisor: a long-running process, like
 * bin/notify-server.php, that keeps running the background workers (NPC
 * memories, deferred plugin events) with bin/worker.php.
 *
 *   php bin/worker-supervisor.php [--workers=a,b] [--idle-seconds=30] [--max-idle-seconds=300] [--max-seconds=120]
 *
 * Without --workers it runs every worker bin/worker.php lists, the memory
 * chain first, and picks up plugin workers added or removed later. It stops on SIGTERM or Ctrl+C after the run in progress, and
 * exits with code 2 when another supervisor is already running. Persistent plugin workers are kept
 * running in their own processes and restarted whenever the plugin registry changes.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\ReleaseDatabase;
use Chim\Managers\ActionsManager\ActionBase;
use Chim\Managers\PluginManager\PluginHost;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginRegistry;
use Chim\Workers\IndividualMemory\IndividualMemoryWorker;
use Chim\Workers\MemoryContext\MemoryContextWorker;
use Chim\Workers\MemoryEmbedding\MemoryEmbeddingWorker;
use Chim\Workers\MemorySources\MemorySourcesWorker;
use Chim\Workers\MiddleTerm\MiddleTermMemoryWorker;
use Chim\Workers\Supervisor\PersistentWorkers;
use Chim\Workers\NpcPlan\NpcPlanWorker;
use Chim\Workers\NpcSchedule\NpcScheduleWorker;
use Chim\Workers\Supervisor\WorkerScheduler;
use Chim\Workers\Supervisor\WorkerSupervisor;
use Chim\Workers\WorkerRegistry;

require __DIR__ . '/../vendor/autoload.php';

// The order in which each worker produces what the next one needs.
const MEMORY_CHAIN = [
    MemoryContextWorker::NAME,
    MemorySourcesWorker::NAME,
    IndividualMemoryWorker::NAME,
    MemoryEmbeddingWorker::NAME,
    MiddleTermMemoryWorker::NAME,
];

$options = [];
foreach (array_slice($argv, 1) as $argument) {
    if (preg_match('/^--([a-z-]+)=(.+)$/', $argument, $match) !== 1) {
        fwrite(STDERR, "Unknown argument '{$argument}'." . PHP_EOL);
        exit(1);
    }
    $options[$match[1]] = $match[2];
}

// The supervisor starts with the server, so shipped action defaults that changed in an update reach core_action here.
try {
    Database::boot();
    ReleaseDatabase::verify(Database::getEntityManager()->getConnection());
    ActionBase::syncAtBoot('worker-supervisor');
    // The supervisor itself does no database work; the workers it runs open their own connections.
    Database::getEntityManager()->getConnection()->close();
} catch (Throwable $exception) {
    fwrite(STDERR, 'CHIM database is not ready. Check the database and run php bin/migrate.php before starting workers.' . PHP_EOL);
    exit(1);
}

$known = WorkerRegistry::names();
$workers = isset($options['workers'])
    ? array_values(array_filter(array_map('trim', explode(',', $options['workers']))))
    : [...array_values(array_intersect(MEMORY_CHAIN, $known)), ...array_values(array_diff($known, MEMORY_CHAIN))];
$unknown = array_diff($workers, $known);
if ($unknown !== [] || $workers === []) {
    fwrite(STDERR, 'Unknown or no workers: ' . implode(', ', $unknown) . '. Known workers: ' . implode(', ', $known) . '.' . PHP_EOL);
    exit(1);
}
// Persistent workers are kept running, never planned; with --workers only the ones it names run.
$persistentNames = PluginHost::shared()->persistentWorkerNames();
$persistent = new PersistentWorkers(array_values(array_intersect($persistentNames, $workers)));
$workers = array_values(array_diff($workers, $persistentNames));
if ($workers === []) {
    fwrite(STDERR, 'No scheduled workers to run.' . PHP_EOL);
    exit(1);
}

$scheduler = new WorkerScheduler(
    $workers,
    2,
    (int) ($options['idle-seconds'] ?? 30),
    (int) ($options['max-idle-seconds'] ?? 300)
);
// Recheck for a new game load after ten idle seconds. Active schedules and plans use the normal pending interval.
$scheduler->setIntervals([NpcScheduleWorker::NAME => 10, NpcPlanWorker::NAME => 10] + PluginHost::shared()->workerIntervals());
// Without --workers, the list follows the plugin registry: a new generation (an install, upgrade or switch-off)
// rebuilds it, the memory chain first. Each run is a new process, so a changed plugin's code needs no restart.
$reloadWorkers = null;
if (!isset($options['workers'])) {
    $registryFile = PluginManager::createDefault()->registryFile();
    $generation = PluginRegistry::generationOf($registryFile);
    $reloadWorkers = static function () use ($registryFile, &$generation, $scheduler, $persistent): ?array {
        clearstatcache(true, $registryFile);
        $current = PluginRegistry::generationOf($registryFile);
        if ($current === $generation) {
            return null;
        }
        $generation = $current;
        PluginHost::setShared(null);
        $persistentNames = PluginHost::shared()->persistentWorkerNames();
        $known = array_values(array_diff(WorkerRegistry::names(), $persistentNames));
        $scheduler->setIntervals([NpcScheduleWorker::NAME => 10, NpcPlanWorker::NAME => 10] + PluginHost::shared()->workerIntervals());
        // A new registry may hold new code or settings, or lack a switched-off plugin: restart them all.
        $persistent->replace($persistentNames, microtime(true));

        return [...array_values(array_intersect(MEMORY_CHAIN, $known)), ...array_values(array_diff($known, MEMORY_CHAIN))];
    };
}
$supervisor = new WorkerSupervisor($scheduler, $workers, (int) ($options['max-seconds'] ?? 120), reloadWorkers: $reloadWorkers, persistent: $persistent);
if (!$supervisor->run()) {
    fwrite(STDERR, 'Another worker supervisor is already running.' . PHP_EOL);
    exit(2);
}
exit(0);
