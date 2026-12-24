<?php

/**
 * Answers POST /api/v1/bgl/game-run: the game's Background Life page queues a Run now for one roster NPC of its current load.
 *
 * The body is {"type": "bgl.game.run", "playthrough_id": "<uuid>",
 * "session_id": "<uuid>"} plus exactly one of "character_id": N or
 * "actor": {"plugin", "refid"} (as bgl/game-roster lists them), with no query
 * string, Content-Type application/json and at most 512 bytes. The run is
 * queued with BglManager::requestRun(), the queue of the web page's Run now,
 * only while that load is the one the server follows. No model is called
 * here; the bgl-life worker runs it on its next pass.
 *
 *   200  {"type": "bgl.game.run", "playthrough_id", "session_id", "character_id": N|null,
 *         "outcome": "queued"|"already_pending"|"not_on_roster"|"model_requests_off"|"budget"|"no_game_time"}
 *   400  {"error": "bad_request"}
 *   403  {"error": "forbidden"}            (no longer sent: LocalAccess is open)
 *   405  {"error": "method_not_allowed"}   Allow: POST
 *   409  {"error": "inactive_session"}     the load is not (or no longer) the one the server follows
 *   503  {"error": "unavailable"}
 *
 * Answered from api/index.php before the plugin host is built, like
 * bgl/game-roster. Run as its own script, it answers 404 and does nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglGameRun;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one Run now request. It never throws.
 *
 * Access, method, content type, query and declared size are checked before
 * the body is read, and the body before the database is opened.
 */
function handleBglGameRun(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'POST') {
        header('Allow: POST');
        bglGameRunError(405, 'method_not_allowed');
        return;
    }
    if (!LocalAccess::allows($_SERVER)) {
        bglGameRunError(403, 'forbidden');
        return;
    }
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($mediaType !== 'application/json' || $_GET !== [] || (string) ($_SERVER['QUERY_STRING'] ?? '') !== ''
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > BglGameRun::MAX_BODY_BYTES))
    ) {
        bglGameRunError(400, 'bad_request');
        return;
    }
    try {
        RequestBody::limit(BglGameRun::MAX_BODY_BYTES);
        $body = RequestBody::read();
        $request = BglGameRun::parseRequest(is_string($body) ? $body : '');
        Database::boot();
        $answer = BglGameRun::createDefault()->run($request['playthrough_id'], $request['session_id'], $request['character_id'], $request['actor']);
    } catch (InvalidArgumentException) {
        bglGameRunError(400, 'bad_request');
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'BglApi', 'bgl_game_run_failed (' . $exception::class . ')');
        bglGameRunError(503, 'unavailable');
        return;
    }
    if ($answer === null) {
        bglGameRunError(409, 'inactive_session');
        return;
    }
    sendJsonResponse(200, $answer);
}

/**
 * Sends one fixed error token. The token is the whole answer, with no request text.
 */
function bglGameRunError(int $status, string $error): void
{
    sendJsonResponse($status, ['error' => $error]);
}
