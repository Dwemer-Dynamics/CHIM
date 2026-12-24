<?php

/**
 * Serves /api/v1/edit/save-name: the player's own name for a save (one playthrough row).
 *
 * - POST /edit/save-name  {"playthrough_id": "<uuid>", "save_name": "<text>"}
 *        → 200 {"outcome":"accepted","playthrough_id","save_name"}; save_name is null when cleared.
 *        The name is trimmed, holds at most 80 characters and no control characters; an empty
 *        string clears it. Active and inactive saves alike; only save_name is written.
 *        The character name, race and level come from the game and have no rename.
 *        400 invalid body, 404 no such save.
 *
 * Checks run before any database work: LocalAccess and SameOriginRequest with
 * X-Chim-Request: save-name (403), then the path (404) and method (405), then
 * the query and body (400).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one save-name request; it never throws.
 *
 * @param list<string> $key The path after /edit/save-name.
 */
function handleSaveNameEdit(string $method, array $key): void
{
    header('Cache-Control: no-store');
    if ($method === '' || !LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'save-name')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    if ($key !== []) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if ($method !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    if ($_GET !== []) {
        sendJsonResponse(400, ['error' => 'This route accepts no query options.']);
        return;
    }
    $raw = RequestBody::read();
    if (!is_string($raw) || strlen($raw) > 2048) {
        sendJsonResponse(400, ['error' => 'The request body is missing or too large.']);
        return;
    }
    try {
        $body = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        sendJsonResponse(400, ['error' => 'The request body must be JSON.']);
        return;
    }
    if (!is_array($body) || array_is_list($body)) {
        sendJsonResponse(400, ['error' => 'Send {"playthrough_id", "save_name"}.']);
        return;
    }
    $keys = array_keys($body);
    sort($keys);
    if ($keys !== ['playthrough_id', 'save_name']) {
        sendJsonResponse(400, ['error' => 'Send exactly playthrough_id and save_name.']);
        return;
    }

    try {
        Database::boot();
        $result = Playthrough::renameSave($body['playthrough_id'], $body['save_name']);
        Logger::log(Logger::INFO, 'SaveState', sprintf(
            'Save %s %s in the web UI.',
            $result['playthrough_id'],
            $result['save_name'] === null ? 'name cleared' : 'renamed'
        ));
        sendJsonResponse(200, ['outcome' => Playthrough::ACCEPTED] + $result);
    } catch (InvalidArgumentException $exception) {
        sendJsonResponse(400, ['error' => $exception->getMessage()]);
    } catch (RuntimeException $exception) {
        if ($exception->getCode() === 404) {
            sendJsonResponse(404, ['error' => 'not_found']);
            return;
        }
        Logger::log(Logger::ERROR, 'EditApi', 'save_name_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The save name could not be saved.']);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'EditApi', 'save_name_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The save name could not be saved.']);
    }
}
