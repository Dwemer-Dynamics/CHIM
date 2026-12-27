<?php

/**
 * Serves the automatic Data/CHIM/ CSV and JSON import routes used by chim.dll on connect.
 *
 * - POST /api/v1/imports/sync                                   checks scanned file hashes; returns "need".
 * - POST /api/v1/imports/upload?kind=…&filename=…&sha256=…      imports one file and records its hash.
 *
 * api/index.php dispatches these before plugin hooks so no plugin alters incoming file uploads.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\AutoImport\AutoImportException;
use Chim\Managers\AutoImport\AutoImportService;

require_once __DIR__ . '/../../vendor/autoload.php';

/** @var string $route */
/** @var string $method */
try {
    if ($method !== 'POST') {
        header('Allow: POST');
        throw new AutoImportException(405, 'method_not_allowed', 'Use POST.');
    }

    Database::boot();
    $service = new AutoImportService();

    if ($route === 'imports/sync') {
        RequestBody::limit(AutoImportService::MAX_SYNC_BYTES);
        $raw = RequestBody::read();
        if (!is_string($raw) || strlen($raw) > AutoImportService::MAX_SYNC_BYTES) {
            throw new AutoImportException(413, 'too_large', 'The sync request is larger than 64 KiB.');
        }
        try {
            $request = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new AutoImportException(400, 'bad_request', 'The body is not valid JSON: ' . $exception->getMessage());
        }
        if (!is_array($request)) {
            throw new AutoImportException(400, 'bad_request', 'The body must be a JSON object.');
        }
        $answer = $service->sync($request);
        Logger::log(Logger::INFO, 'AutoImport', 'imports_sync need=' . count($answer['need']) . ' skipped=' . count($answer['skipped']));
        sendJsonResponse(200, $answer);
    } elseif ($route === 'imports/upload') {
        $kind = $_GET['kind'] ?? null;
        $filename = $_GET['filename'] ?? null;
        $sha256 = $_GET['sha256'] ?? null;
        if (!is_string($kind) || !is_string($filename) || !is_string($sha256)) {
            throw new AutoImportException(400, 'bad_request', 'Give kind, filename and sha256 query parameters.');
        }
        // Prompt packs write server-wide wording. Require the game's CSV media type on this route.
        if ($kind === 'prompts' && strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'text/csv') {
            throw new AutoImportException(415, 'unsupported_media_type', 'Upload prompt packs as text/csv.');
        }
        $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
        if (ctype_digit($declaredLength) && (int) $declaredLength > AutoImportService::MAX_FILE_BYTES) {
            throw new AutoImportException(413, 'too_large', 'Import files may hold at most 4 MiB.');
        }
        RequestBody::limit(AutoImportService::MAX_FILE_BYTES);
        $bytes = RequestBody::read();
        $answer = $service->upload($kind, $filename, $sha256, is_string($bytes) ? $bytes : '');
        Logger::log(Logger::INFO, 'AutoImport', "imports_upload kind={$kind} file={$filename} status={$answer['status']}");
        sendJsonResponse(200, $answer);
    } else {
        throw new AutoImportException(404, 'not_found', 'Route not found.');
    }
} catch (AutoImportException $exception) {
    if ($exception->status >= 500) {
        Logger::log(Logger::ERROR, 'AutoImport', $exception->error . ': ' . $exception->getMessage());
    } else {
        Logger::log(Logger::WARN, 'AutoImport', $exception->error . ': ' . $exception->getMessage());
    }
    sendJsonResponse($exception->status, ['type' => 'error', 'error' => $exception->error, 'message' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'AutoImport', $exception->getMessage());
    sendJsonResponse(500, ['type' => 'error', 'error' => 'server_error', 'message' => $exception->getMessage()]);
}
