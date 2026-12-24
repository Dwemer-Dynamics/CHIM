<?php

/**
 * Answers POST /api/v1/bgl/npc-rules: the game enrols its targeted NPC in Background Life and sets that NPC's rules.
 *
 * The body is {"type": "bgl.npc.rules", "playthrough_id": "<uuid>",
 * "session_id": "<uuid>", "rid": "<actor FormID>", "rules": {...}}, with no
 * query string, Content-Type application/json and at most 1024 bytes. rules
 * holds any of: enabled, letters, auto_actions, track_hourly,
 * dialogue_return_home (true or false); schedule (standard|daily), control
 * (observe|drive), relation (detached|companion), economy
 * (off|simulate|real). An empty rules object only reads the NPC's rules.
 * Each rule is the NPC's own bgl.* setting, written through the NPC
 * editor's settings write (BglNpcRules). Only the active playthrough's
 * current load session may write.
 *
 *   200  {"type": "bgl.npc.rules", "playthrough_id", "character_id",
 *         "changed": [rule names written], "rules": {every rule: its value now}}
 *   400  {"error": "bad_request"}
 *   405  {"error": "method_not_allowed"}   Allow: POST
 *   409  {"error": "inactive_playthrough"|"inactive_session"|"unknown_actor"|"ambiguous_actor"|"conflict"}
 *   503  {"error": "unavailable"}
 *
 * Answered from api/index.php before the plugin host is built, like
 * skyrim/stats, so no plugin sees or changes the request. Run as its own
 * script, it answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglNpcRules;
use Chim\Managers\BglManager\BglNpcRulesRequest;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one rules request. It never throws.
 *
 * The method, content type, query and declared size are checked before the
 * body is read, and the body is checked before the database is opened.
 */
function handleBglNpcRules(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'POST') {
        header('Allow: POST');
        bglNpcRulesError(405, 'method_not_allowed');
        return;
    }
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($mediaType !== 'application/json' || $_GET !== [] || (string) ($_SERVER['QUERY_STRING'] ?? '') !== ''
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > BglNpcRulesRequest::MAX_BODY_BYTES))
    ) {
        bglNpcRulesError(400, 'bad_request');
        return;
    }
    try {
        RequestBody::limit(BglNpcRulesRequest::MAX_BODY_BYTES);
        $body = RequestBody::read();
        $request = BglNpcRulesRequest::fromJson(is_string($body) ? $body : '');
        Database::boot();
        $result = BglNpcRules::createDefault()->apply($request);
    } catch (InvalidArgumentException) {
        bglNpcRulesError(400, 'bad_request');
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'BglApi', 'bgl_npc_rules_failed (' . $exception::class . ')');
        bglNpcRulesError(503, 'unavailable');
        return;
    }
    if ($result['outcome'] !== BglNpcRules::ACCEPTED) {
        bglNpcRulesError(409, $result['outcome']);
        return;
    }
    sendJsonResponse(200, $result['body']);
}

/**
 * Sends one fixed error token. The token is the whole answer, with no request text.
 */
function bglNpcRulesError(int $status, string $error): void
{
    sendJsonResponse($status, ['error' => $error]);
}
