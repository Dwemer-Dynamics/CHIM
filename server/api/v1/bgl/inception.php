<?php

/**
 * Plants a thought in a Background Life NPC (inception) and queues a run now, for the UI's Inception button.
 *
 * POST /api/v1/bgl/inception with {"character_id": N, "thought": "..."}. The
 * NPC must be on the roster. The thought replaces a pending one of the same
 * NPC; the next bgl-life run takes it as the NPC's own idea, so its thought
 * and its action (when its economy or drive mode offers one) follow it.
 *
 * Answered only for a page of this server (SameOriginRequest,
 * X-Chim-Request: bgl-inception), so another web site cannot plant thoughts.
 * Like Run now it needs no login: a run costs at most one LLM call, within
 * bgl.budget.calls_per_hour.
 *
 *   202  {"type": "bgl.inception.queued", "inception_id": N, "task_id": N}
 *   400  malformed request, or a thought that is empty or too long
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
    if (!SameOriginRequest::check($_SERVER, 'bgl-inception')) {
        sendJsonResponse(403, ['error' => 'invalid_origin']);
        return;
    }
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 8192) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($input) || !is_int($input['character_id'] ?? null) || $input['character_id'] < 1 || !is_string($input['thought'] ?? null)) {
        throw new InvalidArgumentException('The request must be {"character_id": N, "thought": "..."}.');
    }

    Database::boot();
    $playthroughId = Playthrough::findActiveId();
    if ($playthroughId === null) {
        sendJsonResponse(409, ['error' => 'no_playthrough']);
        return;
    }
    $queued = BglManager::createDefault()->requestInception($playthroughId, $input['character_id'], $input['thought']);

    sendJsonResponse(202, ['type' => 'bgl.inception.queued', 'inception_id' => $queued['inception_id'], 'task_id' => $queued['task_id']]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (DomainException $exception) {
    sendJsonResponse(409, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
