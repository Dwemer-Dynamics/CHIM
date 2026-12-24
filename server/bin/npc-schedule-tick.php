<?php

/** Runs one explicit NPC schedule tick for an authorized integration check. */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Managers\GameRpc\ScheduleBroker;
use Chim\Managers\ScheduleManager\ScheduleWorker;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$follow = $argv[4] ?? '';
$seconds = $follow === '' ? 0 : (preg_match('/^--follow-seconds=([1-9][0-9]{0,2})$/', $follow, $match) === 1
    ? (int) $match[1] : -1);
if ($argc < 4 || $argc > 5 || $seconds < 0 || $seconds > 300
    || count(array_filter(array_slice($argv, 1, 3), static fn (string $arg): bool =>
    filter_var($arg, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
)) !== 3) {
    fwrite(STDERR, "Usage: php bin/npc-schedule-tick.php <character-id> <schedule-id> <revision> [--follow-seconds=1..300]\n");
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

$config = require __DIR__ . '/../config/config.inc.php';
Database::boot();
$worker = new ScheduleWorker(Database::getEntityManager()->getConnection(), ScheduleBroker::fromConfig($config));
$deadline = hrtime(true) + $seconds * 1000000000;
do {
    $result = $worker->tick((int) $argv[1], (int) $argv[2], (int) $argv[3]);
    echo json_encode(['result' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
    if (hrtime(true) >= $deadline || !in_array($result,
        ['busy', 'not_due', 'try_next_marker', 'travel_active', 'stay_active', 'stay_terminal_pending_clock', 'game_unconfirmed'],
        true)) {
        break;
    }
    usleep(100000);
} while (hrtime(true) < $deadline);
