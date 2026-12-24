<?php

/**
 * Answers POST /api/v1/context/history/delete for the in-game Chat and History pages.
 *
 * The game removes public conversation lines of the load it is playing:
 *
 *   {"type": "history.delete", "playthrough_id", "session_id", "event_ids": [id, ...]}
 *   {"type": "history.clear", "playthrough_id", "session_id"}
 *
 *   200  {"type": "history.deleted", "playthrough_id", "session_id",
 *         "deleted": [id], "kept": [{"id", "reason": "not_public"|"earlier_load"|"referenced"}],
 *         "absent": [id], "truncated": bool}
 *   400  {"error": "bad_request"}
 *   405  {"error": "method_not_allowed"}   with Allow: POST
 *   409  {"error": "inactive_playthrough"|"inactive_session"}
 *   503  {"error": "unavailable"}
 *
 * What qualifies, and what is never touched, is described in
 * PrismaHistoryDelete. The body is bounded and checked before the database
 * is opened. Answered from api/index.php before the plugin host is built,
 * so no plugin sees or replaces the request. Run as its own script, it
 * answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ContextManager\PrismaHistoryDelete;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one history delete request. It never throws.
 *
 * Method, media type, query and declared size are checked first, then the
 * bounded body, and only then is the database opened.
 */
function handleContextHistoryDelete(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $declaredLength = (string) ($_SERVER['CONTENT_LENGTH'] ?? '');
    if ($mediaType !== 'application/json' || $_GET !== []
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > PrismaHistoryDelete::MAX_BODY_BYTES))
    ) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    }

    try {
        RequestBody::limit(PrismaHistoryDelete::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if (!is_string($body)) {
            throw new InvalidArgumentException('The history delete request is not valid.');
        }
        $request = PrismaHistoryDelete::readRequest($body);
        Database::boot();
        $outcome = PrismaHistoryDelete::run($request);
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'PrismaHistoryDelete', 'history_delete_failed (' . $exception::class . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
        return;
    }
    if ($outcome['outcome'] !== 'accepted') {
        sendJsonResponse(409, ['error' => $outcome['outcome']]);
        return;
    }
    if ($outcome['result']['deleted'] !== []) {
        Logger::log(Logger::INFO, 'PrismaHistoryDelete', 'history_lines_deleted (' . count($outcome['result']['deleted']) . ')');
    }
    sendJsonResponse(200, $outcome['result']);
}
