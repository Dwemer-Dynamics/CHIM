<?php

/**
 * Answers POST /api/v1/bgl/game-roster: the game's Background Life page reads the roster of its current load.
 *
 * The body is {"type": "bgl.game.roster", "playthrough_id": "<uuid>",
 * "session_id": "<uuid>"}, with no query string, Content-Type
 * application/json and at most 256 bytes. The answer is read only while that
 * load is the one the server follows: the active session is checked before
 * and after the read, so a save or load during it never hands the page
 * another game's roster. Nothing is written.
 *
 *   200  {"type": "bgl.game.roster", "playthrough_id", "session_id",
 *         "npcs": [BglGameRoster::npc() rows], "truncated": bool}
 *   400  {"error": "bad_request"}
 *   403  {"error": "forbidden"}            (no longer sent: LocalAccess is open)
 *   405  {"error": "method_not_allowed"}   Allow: POST
 *   409  {"error": "inactive_session"}     the load is not (or no longer) the one the server follows
 *   503  {"error": "unavailable"}
 *
 * Answered from api/index.php before the plugin host is built, like
 * bgl/npc-rules, so no plugin sees the roster. Run as its own script, it
 * answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Dao\SoulgazeImageDAO;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglGameRoster;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one roster read. It never throws.
 *
 * Access, method, content type, query and declared size are checked before
 * the body is read, and the body before the database is opened.
 */
function handleBglGameRoster(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'POST') {
        header('Allow: POST');
        bglGameRosterError(405, 'method_not_allowed');
        return;
    }
    if (!LocalAccess::allows($_SERVER)) {
        bglGameRosterError(403, 'forbidden');
        return;
    }
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($mediaType !== 'application/json' || $_GET !== [] || (string) ($_SERVER['QUERY_STRING'] ?? '') !== ''
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > BglGameRoster::MAX_BODY_BYTES))
    ) {
        bglGameRosterError(400, 'bad_request');
        return;
    }
    try {
        RequestBody::limit(BglGameRoster::MAX_BODY_BYTES);
        $body = RequestBody::read();
        $load = BglGameRoster::parseRequest(is_string($body) ? $body : '');
        Database::boot();
        $answer = BglGameRoster::createDefault()->read($load['playthrough_id'], $load['session_id']);
        if ($answer !== null) {
            $portraits = SoulgazeImageDAO::portraitsOf(array_column($answer['npcs'], 'character_id'));
            foreach ($answer['npcs'] as $index => $npc) {
                $answer['npcs'][$index]['portrait_image_id'] = $portraits[$npc['character_id']] ?? null;
            }
        }
    } catch (InvalidArgumentException) {
        bglGameRosterError(400, 'bad_request');
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'BglApi', 'bgl_game_roster_failed (' . $exception::class . ')');
        bglGameRosterError(503, 'unavailable');
        return;
    }
    if ($answer === null) {
        bglGameRosterError(409, 'inactive_session');
        return;
    }
    sendJsonResponse(200, $answer);
}

/**
 * Sends one fixed error token. The token is the whole answer, with no request text.
 */
function bglGameRosterError(int $status, string $error): void
{
    sendJsonResponse($status, ['error' => $error]);
}
