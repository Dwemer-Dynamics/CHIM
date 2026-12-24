<?php

/**
 * Keeps the outbound message queue tidy; meant to run from cron, for example every minute.
 *
 *   php bin/message-maintenance.php
 *
 * Each run marks stale work as expired, announces completed messages that no
 * client has been told about, deletes finished messages older than the
 * retention period ("message_retention_days", 7 by default), and prints the queue figures as JSON.
 * Deleting a finished queue row also removes its action receipt when it has one.
 * Expired short-lived context events are not deleted:
 * a load may return to a save from before they expired, even one older than
 * every save point the server keeps, so they stay stored for such loads and
 * leave prompts by their game time alone ("expired_events_deleted" is 0).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Lib\Logger;
use Chim\Managers\MessageHandler\MessageHandler;

require __DIR__ . '/../vendor/autoload.php';

$applicationConfig = require __DIR__ . '/../config/config.inc.php';
$retentionDays = max(1, (int) ($applicationConfig['message_retention_days'] ?? 7));
$cutoff = new DateTimeImmutable("-{$retentionDays} days");

Database::boot();
$handler = MessageHandler::createDefault();

$report = [
    'expired' => $handler->expire(),
    'announced' => $handler->retryNotifications(),
    'deleted' => $handler->purge($cutoff),
    'statistics' => $handler->getStatistics(),
];
// The queue figures above are reported even when the event cleanup fails; the error is logged and named in the report.
try {
    $report['expired_events_deleted'] = ContextEvent::purgeExpired();
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'Maintenance', 'Deleting expired context events failed: ' . $exception->getMessage());
    $report['expired_events_deleted'] = null;
    $report['expired_events_error'] = 'Deleting expired context events failed; see the log.';
}

echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
