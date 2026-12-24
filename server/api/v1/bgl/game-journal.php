<?php

/**
 * Answers POST /api/v1/bgl/game-journal: the game's History tab reads one roster NPC's recent Background Life entries.
 *
 * The body is {"type": "bgl.game.journal", "playthrough_id": "<uuid>",
 * "session_id": "<uuid>", "character_id": N} with optional "limit" (1 to 50,
 * 20 by default) and "offset" (0 or more; offset + limit at most 200), no
 * query string, Content-Type application/json and at most 512 bytes. The
 * entries are those of the web History, newest first, read only while that
 * load is the one the server follows: the active session is checked before
 * and after the read. Nothing is written.
 *
 *   200  {"type": "bgl.game.journal", "playthrough_id", "session_id", "character_id", "name": string|null,
 *         "on_roster": bool, "offset", "entries": [BglGameJournal::entry() rows], "next_offset": int|null, "capped": bool}
 *   400  {"error": "bad_request"}
 *   403  {"error": "forbidden"}            (no longer sent: LocalAccess is open)
 *   405  {"error": "method_not_allowed"}   Allow: POST
 *   409  {"error": "inactive_session"}     the load is not (or no longer) the one the server follows
 *   503  {"error": "unavailable"}
 *
 * Answered from api/index.php before the plugin host is built, like
 * bgl/game-roster. Run as its own script, it answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglGameJournal;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one journal read. It never throws.
 *
 * Access, method, content type, query and declared size are checked before
 * the body is read, and the body before the database is opened.
 */
function handleBglGameJournal(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'POST') {
        header('Allow: POST');
        bglGameJournalError(405, 'method_not_allowed');
        return;
    }
    if (!LocalAccess::allows($_SERVER)) {
        bglGameJournalError(403, 'forbidden');
        return;
    }
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($mediaType !== 'application/json' || $_GET !== [] || (string) ($_SERVER['QUERY_STRING'] ?? '') !== ''
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > BglGameJournal::MAX_BODY_BYTES))
    ) {
        bglGameJournalError(400, 'bad_request');
        return;
    }
    try {
        RequestBody::limit(BglGameJournal::MAX_BODY_BYTES);
        $body = RequestBody::read();
        $request = BglGameJournal::parseRequest(is_string($body) ? $body : '');
        Database::boot();
        $answer = BglGameJournal::createDefault()->read($request['playthrough_id'], $request['session_id'], $request['character_id'],
            $request['limit'], $request['offset']);
    } catch (InvalidArgumentException) {
        bglGameJournalError(400, 'bad_request');
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'BglApi', 'bgl_game_journal_failed (' . $exception::class . ')');
        bglGameJournalError(503, 'unavailable');
        return;
    }
    if ($answer === null) {
        bglGameJournalError(409, 'inactive_session');
        return;
    }
    sendJsonResponse(200, $answer);
}

/**
 * Sends one fixed error token. The token is the whole answer, with no request text.
 */
function bglGameJournalError(int $status, string $error): void
{
    sendJsonResponse($status, ['error' => $error]);
}
