<?php

/**
 * Reads one roster NPC's live position for the NPC editor's Update Location button.
 *
 * POST /api/v1/bgl/position-refresh
 * Header X-Chim-Request: npc-bgl-position-refresh
 * No query string. Body, at most 256 bytes, those two keys in either order:
 * {"playthrough_id": "<lowercase uuid>", "character_id": N}
 *
 * Answered before plugin filters. LocalAccess is required, then the
 * same-origin marker. A query, a missing Content-Length, or a declared body
 * over 256 bytes is refused before the body is read. The playthrough must
 * be the active one in the worker capture; the NPC must be one roster NPC
 * with one actor. The game is asked with bgl.position.get for that actor
 * only, while the bgl-track lock is free. recordPositions decides whether the
 * sample is well formed. A duplicate is only the newest stored sample when
 * the actor, time, position, worldspace, cell, interior and the other raw
 * location columns agree. A sample older than that newest row is refused
 * and is not reported as stored or current. Anything else is refused and
 * nothing is written.
 *
 *   200  {"type":"bgl.position.refreshed","playthrough_id","character_id","gamets","stored":true|false}
 *        stored false: the validated sample is already this NPC's newest row
 *   400  {"error":"bad_request"}
 *   403  {"error":"forbidden"|"invalid_origin"}
 *   405  {"error":"method_not_allowed"}  Allow: POST
 *   409  {"error":"inactive_playthrough"|"not_on_roster"|"no_actor"|"ambiguous_actor"
 *            |"unwitnessed_sample"|"unrelated_sample"|"stale_sample"|"tracking"|"timeline_moved"
 *            |<recordPositions refusal reason>}
 *   502  {"error":"game_unavailable"|"game_error"|<game error code>|"invalid_reply"}
 *   504  {"error":"game_timeout"}
 *   503  {"error":"service_unavailable"}
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglPositionRefresh;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    if (($method ?? $_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    $refusal = BglPositionRefresh::refusal($_SERVER);
    if ($refusal !== null) {
        sendJsonResponse(403, ['error' => $refusal]);
        return;
    }
    $gate = BglPositionRefresh::bodyGate($_SERVER, $_GET);
    if ($gate !== null) {
        sendJsonResponse(400, ['error' => $gate]);
        return;
    }
    RequestBody::limit(BglPositionRefresh::MAX_BODY_BYTES);
    $raw = RequestBody::read();
    $input = BglPositionRefresh::readBody(is_string($raw) ? $raw : '');

    Database::boot();
    $result = BglPositionRefresh::createDefault()->refresh($input['playthrough_id'], $input['character_id']);
    sendJsonResponse($result['status'], $result['body']);
} catch (JsonException|InvalidArgumentException) {
    sendJsonResponse(400, ['error' => 'bad_request']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'service_unavailable']);
}
