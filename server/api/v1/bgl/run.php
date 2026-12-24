<?php

/**
 * Queues a Background Life run of one NPC now, for the UI's Run now button.
 *
 * POST /api/v1/bgl/run with {"character_id": N}. The NPC must be on the
 * roster; the run ignores its period and the player's presence, and the
 * bgl-life worker carries it out on its next pass, within the LLM budget. A
 * second request while one is pending returns the pending task.
 *
 * Answered only for a page of this server (SameOriginRequest,
 * X-Chim-Request: bgl-run), so another web site cannot queue runs. Like the
 * edit API it needs no login: a run costs at most one LLM call, within
 * bgl.budget.calls_per_hour.
 *
 *   202  {"type": "bgl.run.queued", "task_id": N, "created": true|false}
 *   400  malformed request
 *   403  {"error": "invalid_origin"}
 *   409  {"error": "no_playthrough"|"not_on_roster"|"no_game_time"}
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Lib\SameOriginRequest;
use Chim\Managers\BglManager\BglManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    if (($method ?? $_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        sendJsonResponse(405, ['error' => 'Use POST.']);
        return;
    }
    if (!SameOriginRequest::check($_SERVER, 'bgl-run')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1024) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($input) || !is_int($input['character_id'] ?? null) || $input['character_id'] < 1) {
        throw new InvalidArgumentException('The request must be {"character_id": N}.');
    }

    Database::boot();
    $playthroughId = Playthrough::findActiveId();
    if ($playthroughId === null) {
        sendJsonResponse(409, ['error' => 'no_playthrough']);
        return;
    }
    $task = BglManager::createDefault()->requestRun($playthroughId, $input['character_id']);

    sendJsonResponse(202, ['type' => 'bgl.run.queued', 'task_id' => $task['task_id'], 'created' => $task['created']]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    sendJsonResponse(409, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
