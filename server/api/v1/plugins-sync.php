<?php

/**
 * Serves the routes chim.dll uses to install plugins from the game mod (sync protocol 1, CHIM client/docs/plugins/sync.md).
 *
 * - POST /plugins/sync                                   lists the game's plugin folders; answers states and "need".
 *                                                           Its "dll" version is kept for Home's version line.
 * - PUT  /plugins/upload/{id}/{hash}?path=…&offset=N     the file list (path=checksums.sha256), then file chunks.
 * - POST /plugins/upload/{id}/{hash}/install             installs the uploaded folder; answers its final status.
 * - POST /plugins/sync/problem                           a problem the game found with one folder after the sync,
 *                                                           such as a failed upload, for Server Plugins.
 *
 * index.php sends these here before any plugin filter runs. Sync, install
 * and problem reports hold a database advisory lock, so only one runs at a time.
 * Errors answer {"type": "error", "error": code, "message": text}, with
 * "received" on upload errors. PluginSync does the work.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\PluginManager\PluginManager;
use Chim\Managers\PluginManager\PluginSync;
use Chim\Managers\PluginManager\PluginSyncException;

require_once __DIR__ . '/../../vendor/autoload.php';

/** @var string $route */
/** @var string $method */
$syncSegments = array_map('rawurldecode', explode('/', $route));

try {
    Database::boot();
    $pluginSync = new PluginSync(PluginManager::createDefault());

    if ($route === 'plugins/sync') {
        requireSyncMethod($method, 'POST');
        $request = readSyncJson();
        $answer = PluginManager::withSyncLock(static fn (): array => $pluginSync->sync($request));
        Logger::log(Logger::INFO, 'PluginSync', 'plugin_sync need=' . implode(',', $answer['need']));
        rememberPluginVersion($request['dll']);
        sendJsonResponse(200, $answer);
    } elseif ($route === 'plugins/sync/problem') {
        requireSyncMethod($method, 'POST');
        $request = readSyncJson();
        $answer = PluginManager::withSyncLock(static fn (): array => $pluginSync->reportProblem($request));
        Logger::log(Logger::INFO, 'PluginSync', "plugin_problem id={$answer['id']} reason={$answer['status']['reason']}");
        sendJsonResponse(200, $answer);
    } elseif (count($syncSegments) === 4 && $syncSegments[1] === 'upload') {
        requireSyncMethod($method, 'PUT');
        $offset = $_GET['offset'] ?? '0';
        $path = $_GET['path'] ?? null;
        if (!is_string($path) || $path === '' || !is_string($offset) || !ctype_digit($offset)) {
            throw new PluginSyncException(400, 'bad_request', 'Give "path" and a whole-number "offset".');
        }
        $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
        if (ctype_digit($declaredLength) && (int) $declaredLength > PluginSync::CHUNK_BYTES * 2) {
            throw new PluginSyncException(413, 'too_large', 'A chunk holds at most 1 MiB.');
        }
        // The file list may be larger than a chunk; 5,000 lines of at most 307 bytes fit in 2 MiB.
        RequestBody::limit(PluginSync::CHUNK_BYTES * 2);
        $body = RequestBody::read();
        sendJsonResponse(200, $pluginSync->upload($syncSegments[2], $syncSegments[3], $path, (int) $offset, is_string($body) ? $body : ''));
    } elseif (count($syncSegments) === 5 && $syncSegments[1] === 'upload' && $syncSegments[4] === 'install') {
        requireSyncMethod($method, 'POST');
        $answer = PluginManager::withSyncLock(static fn (): array => $pluginSync->install($syncSegments[2], $syncSegments[3]));
        Logger::log(
            Logger::INFO,
            'PluginSync',
            "plugin_install id={$syncSegments[2]} state={$answer['status']['state']} reason=" . ($answer['status']['reason'] ?? '')
        );
        sendJsonResponse(200, $answer);
    } else {
        throw new PluginSyncException(404, 'not_found', 'Route not found.');
    }
} catch (PluginSyncException $exception) {
    $body = ['type' => 'error', 'error' => $exception->error, 'message' => $exception->getMessage()];
    if ($exception->received !== null) {
        $body['received'] = $exception->received;
    }
    if ($exception->status >= 500) {
        Logger::log(Logger::ERROR, 'PluginSync', $exception->error . ': ' . $exception->getMessage());
    }
    sendJsonResponse($exception->status, $body);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'PluginSync', $exception->getMessage());
    sendJsonResponse(500, ['type' => 'error', 'error' => 'server_error', 'message' => $exception->getMessage()]);
}

/**
 * Refuses any method other than the route's own with 405.
 *
 * @throws PluginSyncException When the method differs.
 */
function requireSyncMethod(string $method, string $allowed): void
{
    if ($method !== $allowed) {
        header('Allow: ' . $allowed);
        throw new PluginSyncException(405, 'method_not_allowed', "Use {$allowed}.");
    }
}

/**
 * Keeps the plugin version the game sent with an accepted sync, for Home's version line. Written only when it
 * changes. A failed write is logged and never fails the sync.
 */
function rememberPluginVersion(string $version): void
{
    try {
        if ((ConfigSetting::readValues([PluginSync::REPORTED_DLL_KEY])[PluginSync::REPORTED_DLL_KEY] ?? null) !== $version) {
            ConfigSetting::saveValue(PluginSync::REPORTED_DLL_KEY, $version);
        }
    } catch (Throwable $exception) {
        Logger::log(Logger::WARN, 'PluginSync', 'plugin_version_not_saved: ' . $exception->getMessage());
    }
}

/**
 * Reads a JSON object body of at most 64 KiB, as the sync and problem routes take.
 *
 * @return array<string, mixed>
 * @throws PluginSyncException When the body is too large or not a JSON object.
 */
function readSyncJson(): array
{
    RequestBody::limit(PluginSync::MAX_SYNC_BYTES);
    $body = RequestBody::read();
    if (!is_string($body) || strlen($body) > PluginSync::MAX_SYNC_BYTES) {
        throw new PluginSyncException(413, 'too_large', 'The request is larger than 64 KiB.');
    }
    try {
        $request = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new PluginSyncException(400, 'bad_request', 'The body is not valid JSON: ' . $exception->getMessage());
    }
    if (!is_array($request)) {
        throw new PluginSyncException(400, 'bad_request', 'The body must be a JSON object.');
    }

    return $request;
}
