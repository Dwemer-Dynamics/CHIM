<?php

/**
 * Refresh positions on the Background Life map: reads every roster NPC's position from the game now.
 *
 * POST /api/v1/bgl/refresh with an empty JSON object. The positions are read
 * with bgl.position.get, in batches, and stored like the bgl-track worker's
 * (BglTrackWorker::refreshAll()); drive mode is not settled here. An NPC the
 * game sends nothing for (not loaded by the game, or unknown to it) is listed
 * in missing and keeps its older position.
 *
 * Answered only for a page of this server (SameOriginRequest,
 * X-Chim-Request: bgl-refresh). Like the other Background Life APIs it needs
 * no login.
 *
 *   200  {"type": "bgl.refresh.done", "asked": N, "stored": N, "missing": [character_id, ...]}
 *   400  malformed request
 *   403  {"error": "invalid_origin"}
 *   409  {"error": "no_playthrough"|"busy"|"stale"}
 *   502  {"error": "<the game's error code>"} or {"error": "game_unavailable"}
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcException;
use Chim\Workers\BglTrack\BglTrackWorker;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    if (($method ?? $_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        sendJsonResponse(405, ['error' => 'Use POST.']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'bgl-refresh')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 64) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body === '' ? '{}' : $body, true, 2, JSON_THROW_ON_ERROR);
    if (!is_array($input) || $input !== []) {
        throw new InvalidArgumentException('The request must be an empty JSON object.');
    }

    Database::boot();
    $playthroughId = Playthrough::findActiveId();
    if ($playthroughId === null) {
        sendJsonResponse(409, ['error' => 'no_playthrough']);
        return;
    }
    $result = (new BglTrackWorker())->refreshAll($playthroughId);

    sendJsonResponse(200, ['type' => 'bgl.refresh.done'] + $result);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    sendJsonResponse(409, ['error' => $exception->getMessage()]);
} catch (GameCallFailedException $exception) {
    sendJsonResponse(502, ['error' => $exception->errorCode]);
} catch (GameRpcException $exception) {
    Logger::log(Logger::INFO, 'BglApi', $exception->getMessage());
    sendJsonResponse(502, ['error' => 'game_unavailable']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
