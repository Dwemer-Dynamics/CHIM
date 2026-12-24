<?php

/**
 * Answers POST /api/v1/npc-travel: Visit, Teleport or Return for one active managed NPC, done by the game.
 *
 * Answered before the plugin host is built, so no request or response
 * filter sees it. Any browser that reaches the server may use it. The body is JSON from a page of this server
 * (SameOriginRequest, X-Chim-Request: npc-travel) and names exactly
 * playthrough_id, session_id, character_id and action ("visit", "teleport" or "return").
 * A playthrough that is not the current load is inactive and nothing moves (NpcTravel).
 * The game's own error text and the internal reason are not returned.
 *
 *   200  {"state":"done"|"blocked"|"no_return"|"full","action","can_return"}
 *   200  {"state":"inactive"}
 *   200  {"state":"unavailable"}  the move may or may not have happened
 *   400  {"error":"bad_request"}
 *   403  {"error":"forbidden"|"invalid_origin"}
 *   405  {"error":"method_not_allowed"}
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ContextManager\NpcTravel;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    return;
}

require_once __DIR__ . '/../../vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$refusal = NpcTravel::refusal($_SERVER, $method);
if ($refusal === 'method_not_allowed') {
    header('Allow: POST');
    sendJsonResponse(405, ['error' => 'method_not_allowed']);
    return;
}
if ($refusal !== null) {
    sendJsonResponse(403, ['error' => $refusal]);
    return;
}
RequestBody::limit(NpcTravel::MAX_BODY_BYTES);
$request = NpcTravel::request($_GET, RequestBody::read());
if ($request === null) {
    sendJsonResponse(400, ['error' => 'bad_request']);
    return;
}

try {
    Database::boot();
    $moved = NpcTravel::createDefault()->move(
        $request['playthrough_id'],
        $request['session_id'],
        $request['character_id'],
        $request['action'],
    );
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'NpcTravel', get_class($exception));
    $moved = ['state' => NpcTravel::UNAVAILABLE];
}
if ($moved['state'] === NpcTravel::UNAVAILABLE) {
    $reason = $moved['reason'] ?? 'server_error';
    Logger::log(Logger::ERROR, 'NpcTravel', is_string($reason) ? $reason : 'server_error');
    $moved = ['state' => NpcTravel::UNAVAILABLE];
}
sendJsonResponse(200, $moved);
