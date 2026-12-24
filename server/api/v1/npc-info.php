<?php

/**
 * Answers POST /api/v1/npc-info: one active managed NPC's live measurements, read from the game.
 *
 * Answered before the plugin host is built, so no request or response
 * filter sees it. Any browser that reaches the server may use it. The body is JSON from a page of this server
 * (SameOriginRequest, X-Chim-Request: npc-info) and names exactly
 * playthrough_id, session_id and character_id. No answer may be cached.
 * Nothing stored is returned as a measurement, and a playthrough that is not
 * the current load is inactive rather than answered from another load
 * (NpcInfoRead). The game's own error text and the internal reason are not returned.
 *
 *   200  {"state":"available","playthrough_id","session_id","character_id","stats","skills","spells"?}
 *        spells, only when the game sent a book: {"complete":bool,"items":[{"name","plugin","base_id","casting","delivery"}]}
 *        complete true and items [] means no spells known; complete false means a partial list. Omitted when the game sent none.
 *   200  {"state":"inactive"}
 *   200  {"state":"unavailable"}
 *   400  {"error":"bad_request"}
 *   403  {"error":"forbidden"|"invalid_origin"}
 *   405  {"error":"method_not_allowed"}
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ContextManager\NpcInfoRead;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    return;
}

require_once __DIR__ . '/../../vendor/autoload.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$refusal = NpcInfoRead::refusal($_SERVER, $method);
if ($refusal === 'method_not_allowed') {
    header('Allow: POST');
    sendJsonResponse(405, ['error' => 'method_not_allowed']);
    return;
}
if ($refusal !== null) {
    sendJsonResponse(403, ['error' => $refusal]);
    return;
}
RequestBody::limit(NpcInfoRead::MAX_BODY_BYTES);
$request = NpcInfoRead::request($_GET, RequestBody::read());
if ($request === null) {
    sendJsonResponse(400, ['error' => 'bad_request']);
    return;
}

try {
    Database::boot();
    $info = NpcInfoRead::createDefault()->read($request['playthrough_id'], $request['session_id'], $request['character_id']);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'NpcInfo', get_class($exception));
    $info = ['state' => NpcInfoRead::UNAVAILABLE];
}
if (($info['state'] ?? '') === NpcInfoRead::UNAVAILABLE) {
    $reason = $info['reason'] ?? 'server_error';
    Logger::log(Logger::ERROR, 'NpcInfo', is_string($reason) ? $reason : 'server_error');
}
sendJsonResponse(200, NpcInfoRead::publicBody($info));
