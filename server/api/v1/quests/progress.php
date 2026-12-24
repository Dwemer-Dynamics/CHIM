<?php

/**
 * Answers POST /api/v1/quests/progress: the watched quest stages and deaths the game reports reached.
 *
 * The body is QuestProgressRequest version 1: a "live" report of 1 to 16
 * milestones reached while playing, or a "snapshot" after a load that adds
 * what the server lacks and removes what the loaded save has not reached.
 * Only watched milestones are stored, each once per playthrough, and only a
 * milestone stored for the first time makes dynamic Oghma appends, so a
 * resent report changes nothing.
 *
 *   200  {"inserted", "appended", "removed", "dropped"}        dropped: not watched, or already stored
 *   400  {"error": "bad_request"}                              not JSON, a query string, too large, or not an exact report
 *   405  {"error": "method_not_allowed"}                       not a POST
 *   409  {"error": "inactive_playthrough"|"inactive_session"|"watch_stale"}
 *   503  {"error": "unavailable"}
 *
 * watch_stale means the rules changed since the game read the watch set: it
 * reads it again and resends. Answered from api/index.php before the
 * plugin host is built, so no plugin sees or changes the report. Run as
 * its own script, it answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\QuestEngine\QuestProgress;
use Chim\Managers\QuestEngine\QuestProgressRequest;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one progress report. It never throws.
 *
 * The body is bounded and checked before the database is opened.
 */
function handleQuestProgress(string $method): void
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
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > QuestProgressRequest::MAX_BODY_BYTES))
    ) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    }
    try {
        RequestBody::limit(QuestProgressRequest::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if (!is_string($body) || strlen($body) > QuestProgressRequest::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The quest progress report is not valid.');
        }
        $request = QuestProgressRequest::fromJson($body);
        Database::boot();
        $answer = QuestProgress::createDefault()->report($request);
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'QuestEngine', 'quest_progress_failed (' . Logger::failureSummary($exception) . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
        return;
    }

    sendJsonResponse($answer['status'], $answer['body']);
}
