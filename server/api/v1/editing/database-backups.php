<?php

/**
 * Serves /api/v1/edit/database-backups as one self-contained leaf.
 *
 * - GET  /edit/database-backups
 *        {"ready","reason","directory","schema_version","list_limit","keep_scheduled","upload_max_bytes",
 *         "backups":[{"id","readable","protected","kind","created_at","label","schema_version","migration_count",
 *                     "chim_build","bytes","sha256","request_logs_included","playthroughs","row_counts",
 *                     "uploaded_at","source_kind"}]}
 *        Reads manifests only. A backup whose manifest cannot be read is listed with readable false.
 * - POST /edit/database-backups {"label","include_request_logs"} makes one verified backup: 201 {"backup"}.
 *        409 busy while another backup runs.
 * - POST /edit/database-backups/{id}/protect {"protected": bool}. Retention skips and delete refuses a protected backup.
 * - POST /edit/database-backups/{id}/delete {"confirm": id}. 409 protected.
 * - POST /edit/database-backups/{id}/download-token {} → {"token","expires_in","filename"}, single use, 5 minutes.
 * - GET  /edit/database-backups/download/{token} streams {id}.chim-backup (a tar of manifest.json and
 *        database.dump). A browser navigation cannot add the marker header, so this one route needs LocalAccess, a
 *        same-origin or absent Sec-Fetch-Site and the token instead. 404 when the token is unknown, used or expired.
 * - POST /edit/database-backups/uploads {"bytes"} → 201 {"upload_id","chunk_bytes"}.
 * - POST /edit/database-backups/uploads/{upload_id} {"offset","data": base64} → {"received"}; 409 offset_mismatch
 *        with the bytes received so far.
 * - POST /edit/database-backups/uploads/{upload_id}/finish {} checks the file and answers 201 {"backup"}, or 422
 *        {"error":"rejected","reason"} naming why it is not an acceptable chim backup. Nothing is restored.
 * - POST /edit/database-backups/uploads/{upload_id}/cancel {}.
 * - POST /edit/database-backups/{id}/restore-preview {} → {"backup","schema": same|older|newer,
 *        "migrations_to_apply","restore_ready","preview_token","expires_in"}. No token for a newer backup or when the
 *        helper is not installed.
 * - POST /edit/database-backups/restore {"preview_token","confirm":"RESTORE"} → 202 {"job"}. The job is queued for
 *        bin/chim-dbadmin (root, one sudoers rule). 409 preview_expired or job_running; 503 helper_missing.
 * - GET  /edit/database-backups/jobs/{job_id} → {"job":{"job_id","action","target","requested_at","state":
 *        pending|running|succeeded|failed,"phase","message","kept_database","safety_backup_id",...}}.
 * - POST /edit/database-backups/jobs/{job_id}/cancel {} withdraws a job the helper has not started (409 job_started).
 * - POST /edit/database-backups/kept/{database}/discard {"confirm": database} → 202 {"job"}: deletes a previous
 *        database kept after a restore.
 * - POST /edit/database-backups/maintenance/check {} → {"report":{"database_bytes","public_bytes","catalog_bytes",
 *        "tables":[...top 10 by dead rows],"schemas":[leftover test/retired schemas],"checked_at"}}. Statistics only.
 * - POST /edit/database-backups/maintenance/vacuum_analyze {} and .../compact_catalog {} → {"result"}.
 * - POST /edit/database-backups/maintenance/drop_test_schemas {"schemas":[chim_test_...],"confirm":"DROP"}.
 *        Maintenance needs no backup folder and no helper; 409 maintenance_running while another action runs.
 * - POST /edit/database-backups/reset/preview {"include_logs": bool} → {"tables":{table: rows},"total","kept",
 *        "preview_token","expires_in"}. Counts only.
 * - POST /edit/database-backups/reset {"preview_token","confirm":"RESET"} makes a verified pre-reset backup, then
 *        clears the game data in one transaction: {"tables","total","safety_backup_id","message"}. 409 preview_expired,
 *        busy or job_running; nothing is deleted when the backup fails.
 * Every write answers 503 not_ready when the backup folder is missing or not writable.
 *
 * Checks run in this order, before any database work: LocalAccess and SameOriginRequest with
 * X-Chim-Request: database-backups (403), then the path (404), the method (405 with Allow), and the query and body
 * (400, or 413 over the route's limit: 2048 bytes, or about 4 MiB for an upload chunk).
 */
declare(strict_types=1);

use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\DatabaseBackups\BackupArchive;
use Chim\Managers\DatabaseBackups\BackupStore;
use Chim\Managers\DatabaseBackups\DatabaseBackupEditor;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one database backup request; it never throws.
 *
 * @param list<string> $key The path after /edit/database-backups.
 */
function handleDatabaseBackupEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    $path = DatabaseBackupEditor::readPath($key);
    if ($path !== null && $path['kind'] === 'download') {
        handleDatabaseBackupDownload($method, $path['token']);
        return;
    }
    $refusal = DatabaseBackupEditor::refusal($_SERVER, $method);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }
    if ($path === null) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    $allowed = DatabaseBackupEditor::methods($path);
    if (!in_array($method, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }

    try {
        if ($_GET !== []) {
            throw new InvalidArgumentException('This route accepts no query options.');
        }
        $command = null;
        if ($method === 'POST') {
            RequestBody::limit(DatabaseBackupEditor::bodyLimit($path));
            $command = DatabaseBackupEditor::readBody(RequestBody::read(), $path);
        }
    } catch (JsonException) {
        sendJsonResponse(400, ['error' => 'The backup request must be valid JSON.']);
        return;
    } catch (InvalidArgumentException $exception) {
        if ($exception->getMessage() === 'too_large') {
            sendJsonResponse(413, ['error' => 'The backup request is too large.']);
            return;
        }
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
        return;
    }

    try {
        $config = require __DIR__ . '/../../../config/config.inc.php';
        if ($command !== null && in_array($path['kind'], ['collection', 'upload-finish', 'maintenance', 'reset'], true)) {
            set_time_limit(960);
            ignore_user_abort(true);
        }
        $answer = DatabaseBackupEditor::answer($config, $path, $command);
        $verbs = ['collection' => 'Manual backup made', 'delete' => 'Backup deleted', 'upload-finish' => 'Backup uploaded',
            'restore' => 'Restore queued', 'kept-discard' => 'Kept database delete queued', 'reset' => 'Factory reset done'];
        if (in_array($answer['status'], [200, 201, 202], true) && isset($verbs[$path['kind']]) && $command !== null) {
            $id = $answer['body']['backup']['id'] ?? $answer['body']['job']['target'] ?? $answer['body']['id']
                ?? (isset($answer['body']['safety_backup_id']) ? $answer['body']['total'] . ' rows deleted, safety backup ' . $answer['body']['safety_backup_id'] : '');
            Logger::log(Logger::INFO, 'DatabaseBackup', "{$verbs[$path['kind']]}: {$id}.");
        }
        if ($path['kind'] === 'maintenance' && $path['action'] !== 'check' && $answer['status'] === 200) {
            Logger::log(Logger::INFO, 'DatabaseBackup', 'Maintenance ' . $path['action'] . ': ' . ($answer['body']['result']['message'] ?? ''));
        }
        if ($answer['status'] === 422) {
            Logger::log(Logger::WARN, 'DatabaseBackup', 'Upload rejected: ' . ($answer['body']['reason'] ?? ''));
        }
        sendJsonResponse($answer['status'], $answer['body']);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'DatabaseBackup', 'database_backup_failed (' . $exception::class . '): ' . $exception->getMessage());
        sendJsonResponse(500, ['error' => 'The backup request failed. See Server Logs.']);
    }
}

/**
 * Streams one backup as a .chim-backup file for a single-use token.
 */
function handleDatabaseBackupDownload(string $method, string $token): void
{
    if (DatabaseBackupEditor::downloadRefusal($_SERVER) !== null) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    try {
        $config = require __DIR__ . '/../../../config/config.inc.php';
        $store = BackupStore::fromConfig($config);
        $id = $store->consumeDownloadToken($token);
        $folder = $id === null ? null : $store->folder($id);
        if ($id === null || $folder === null || $store->manifest($id) === null
            || !is_file($folder . '/' . BackupStore::DUMP_FILE) || !is_readable($folder . '/' . BackupStore::DUMP_FILE)) {
            sendJsonResponse(404, ['error' => 'not_found']);
            return;
        }
        set_time_limit(0);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/x-tar');
        header('Content-Disposition: attachment; filename="' . $id . BackupArchive::PLUGIN . '"');
        header('Content-Length: ' . BackupArchive::length($folder));
        header('X-Content-Type-Options: nosniff');
        $out = fopen('php://output', 'wb');
        BackupArchive::write($folder, $out);
        fclose($out);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'DatabaseBackup', 'database_backup_download_failed (' . $exception::class . '): ' . $exception->getMessage());
        if (!headers_sent()) {
            sendJsonResponse(500, ['error' => 'The backup could not be downloaded.']);
        }
    }
}
