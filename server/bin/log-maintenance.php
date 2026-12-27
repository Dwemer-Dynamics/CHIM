<?php

/**
 * Applies the log retention settings; meant to run from cron once a day.
 *
 *   php bin/log-maintenance.php
 *
 * Deletes LLM request log entries older than "llm_request_log_retention_days"
 * (config/config.inc.php), and speech, transcription and vision log entries and
 * memory recall audit rows after the same number of days. The default is 30 days; 0 keeps every entry for the
 * AI Responses page, ratings and replays. Rated entries are always kept. At most
 * MAX_BATCHES batches of BATCH_SIZE rows go per run, so a first run on a large
 * table catches up over several days instead of holding the database. Prints
 * the result as JSON. The rotation of the runtime text logs is logrotate's job
 * (examples/services/chim-logrotate).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Dao\LlmRequestLogDAO;
use Chim\Core\DbManager\Dao\MediaRequestLogDAO;
use Chim\Core\DbManager\Dao\MemoryRecallAuditDAO;
use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;

require __DIR__ . '/../vendor/autoload.php';

const BATCH_SIZE = 1000;
const MAX_BATCHES = 50;

$applicationConfig = require __DIR__ . '/../config/config.inc.php';
$retentionDays = max(0, (int) ($applicationConfig['llm_request_log_retention_days'] ?? 30));
$report = ['llm_request_log_retention_days' => $retentionDays, 'llm_request_log_deleted' => 0, 'media_request_log_deleted' => 0,
    'memory_recall_audit_deleted' => 0];

if ($retentionDays > 0) {
    try {
        Database::boot();
        $cutoff = new DateTimeImmutable("-{$retentionDays} days");
        for ($batch = 0; $batch < MAX_BATCHES; $batch++) {
            $deleted = LlmRequestLogDAO::pruneBefore($cutoff, BATCH_SIZE);
            $report['llm_request_log_deleted'] += $deleted;
            if ($deleted < BATCH_SIZE) {
                break;
            }
        }
        for ($batch = 0; $batch < MAX_BATCHES; $batch++) {
            $deleted = MediaRequestLogDAO::pruneBefore($cutoff, BATCH_SIZE);
            $report['media_request_log_deleted'] += $deleted;
            if ($deleted < BATCH_SIZE) {
                break;
            }
        }
        for ($batch = 0; $batch < MAX_BATCHES; $batch++) {
            $deleted = MemoryRecallAuditDAO::pruneBefore($cutoff, BATCH_SIZE);
            $report['memory_recall_audit_deleted'] += $deleted;
            if ($deleted < BATCH_SIZE) {
                break;
            }
        }
        if ($report['llm_request_log_deleted'] > 0 || $report['media_request_log_deleted'] > 0 || $report['memory_recall_audit_deleted'] > 0) {
            Logger::log(Logger::INFO, 'Maintenance', "Deleted {$report['llm_request_log_deleted']} LLM and {$report['media_request_log_deleted']} speech, transcription and vision log entries and {$report['memory_recall_audit_deleted']} memory recall audit rows older than {$retentionDays} days.");
        }
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'Maintenance', 'Pruning the request logs failed (' . $exception::class . '): ' . $exception->getMessage());
        $report['error'] = 'Pruning the request logs failed; see the log.';
        echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(1);
    }
}

echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
