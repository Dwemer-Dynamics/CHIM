<?php

/**
 * Makes one verified database backup from the command line, as Control Panel › Database does.
 *
 *   php bin/db-backup.php [--scheduled|--pre-restore] [--label=TEXT] [--no-request-logs]
 *
 * Run it as the web server account so the files belong to the same owner as the ones the page makes.
 * --scheduled marks the backup as scheduled and then keeps only the newest "database_backup_keep_scheduled"
 * (config/config.inc.php, default 7) scheduled backups. Manual backups are never deleted. Older backups are pruned only
 * after the new one is verified. --pre-restore is the safety backup bin/chim-dbadmin makes before a restore; only
 * the newest "database_backup_keep_safety" (default 5) of those are kept. Prints the result as JSON; exits 0 on
 * success, 2 when another backup is running and 1 on any other failure. See examples/services/chim-db-backup.cron.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\DatabaseBackups\BackupBusy;
use Chim\Managers\DatabaseBackups\BackupRunner;
use Chim\Managers\DatabaseBackups\BackupStore;

require __DIR__ . '/../vendor/autoload.php';

const DEFAULT_KEEP_SCHEDULED = 7;

const DEFAULT_KEEP_SAFETY = 5;

$options = getopt('', ['scheduled', 'pre-restore', 'label:', 'no-request-logs', 'help']);
$unknown = array_filter(
    array_slice($argv, 1),
    static fn (string $argument): bool => preg_match('/\A--(scheduled|pre-restore|no-request-logs|help|label=.*)\z/s', $argument) !== 1
);
if ($options === false || isset($options['help']) || $unknown !== [] || is_array($options['label'] ?? null)
    || (isset($options['scheduled']) && isset($options['pre-restore']))) {
    fwrite(STDERR, "Usage: php bin/db-backup.php [--scheduled|--pre-restore] [--label=TEXT] [--no-request-logs]\n");
    exit(isset($options['help']) ? 0 : 1);
}
$kind = 'manual';
if (isset($options['scheduled'])) {
    $kind = 'scheduled';
} elseif (isset($options['pre-restore'])) {
    $kind = 'pre-restore';
}
$label = is_string($options['label'] ?? null) ? $options['label'] : '';
$applicationConfig = require __DIR__ . '/../config/config.inc.php';
$store = BackupStore::fromConfig($applicationConfig);
$report = ['kind' => $kind];

try {
    Database::boot();
    $manifest = (new BackupRunner($applicationConfig, $store))->run($kind, $label, !isset($options['no-request-logs']));
    $report += ['id' => $manifest['id'], 'bytes' => $manifest['bytes'], 'schema_version' => $manifest['schema_version']];
    if ($kind === 'scheduled') {
        $keep = (int) ($applicationConfig['database_backup_keep_scheduled'] ?? DEFAULT_KEEP_SCHEDULED);
        $report['pruned'] = $store->prune('scheduled', max(1, $keep));
    } elseif ($kind === 'pre-restore') {
        $keep = (int) ($applicationConfig['database_backup_keep_safety'] ?? DEFAULT_KEEP_SAFETY);
        $report['pruned'] = $store->prune('pre-restore', max(1, $keep));
    }
    Logger::log(Logger::INFO, 'DatabaseBackup', ucfirst($kind) . " backup {$manifest['id']} finished.");
} catch (BackupBusy) {
    $report['error'] = 'Another backup is running.';
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(2);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'DatabaseBackup', ucfirst($kind) . ' backup failed (' . $exception::class . '): ' . $exception->getMessage());
    $report['error'] = $exception->getMessage();
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    exit(1);
}

echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
