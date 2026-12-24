<?php

/** Runs a single destination task tick for an authorized integration check. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\NpcTaskManager\DestinationTask;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if ($argc !== 4
    || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $argv[1]) !== 1
    || filter_var($argv[2], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
    || filter_var($argv[3], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
    fwrite(STDERR, "Usage: php bin/npc-task-destination.php <task-uuid> <character-id> <revision>\n");
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config/config.inc.php';
Database::boot();
$worker = new DestinationTask(Database::getEntityManager()->getConnection(), ScheduleBroker::fromConfig($config));
echo json_encode(['result' => $worker->tick($argv[1], (int) $argv[2], (int) $argv[3])], JSON_THROW_ON_ERROR) . PHP_EOL;
