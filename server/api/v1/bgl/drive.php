<?php

/**
 * Debug commands of the Background Life page for a driven NPC: resend its travel or stay, or release its slot.
 *
 * POST /api/v1/bgl/drive with {"character_id": N, "operation": "resend"|"release"}.
 * resend asks the game for the NPC's current drive again, so its package is
 * evaluated again; release frees its slot in the game and logs a manual
 * release. Both call the game at once (BglDrive::command()).
 *
 * Answered only for a page of this server (SameOriginRequest,
 * X-Chim-Request: bgl-drive). Like the other Background Life APIs it needs
 * no login.
 *
 *   200  {"type": "bgl.drive.done", "done": "resent"|"released", "state": {...}|null}
 *   400  malformed request
 *   403  {"error": "invalid_origin"}
 *   409  {"error": "no_playthrough"|"no_game_time"|"no_actor"|"not_driven"}
 *   502  {"error": "<the game's error code>"} or {"error": "game_unavailable"}
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\BglManager\BglDrive;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameRpcException;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    if (($method ?? $_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        sendJsonResponse(405, ['error' => 'Use POST.']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'bgl-drive')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1024) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($input) || !is_int($input['character_id'] ?? null) || $input['character_id'] < 1
        || !in_array($input['operation'] ?? null, ['resend', BglDrive::RELEASE], true)) {
        throw new InvalidArgumentException('The request must be {"character_id": N, "operation": "resend"|"release"}.');
    }

    Database::boot();
    $playthroughId = Playthrough::findActiveId();
    if ($playthroughId === null) {
        sendJsonResponse(409, ['error' => 'no_playthrough']);
        return;
    }
    $now = BglPosition::findNewestGamets($playthroughId);
    if ($now === null) {
        sendJsonResponse(409, ['error' => 'no_game_time']);
        return;
    }
    $result = (new BglDrive())->command($playthroughId, $input['character_id'], $input['operation'], $now);

    sendJsonResponse(200, ['type' => 'bgl.drive.done'] + $result);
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
