<?php

/**
 * Answers POST /api/v1/quests/ai-stop: the game stops activated AI quests of the current load.
 *
 * The body is {type: "ai_quest.stop", playthrough_id, session_id, scope}
 * plus quest_id for the "stop" scope (QuestStopRequest). "stop" ends the one
 * named quest; "clear" ends every activated AI quest of the playthrough. Only
 * activations are removed: authored drafts and their revisions stay in the
 * AI Quest Manager, so a stopped quest can be edited and activated again. The
 * write is accepted only while the playthrough is the active one and the
 * session is the load the server follows. Stopping nothing is a success with
 * an empty list, so a retried request is safe. Activation never tells the
 * game anything, so neither does this route: the caller is the game, and the
 * answer lists exactly the quest revisions it stopped.
 *
 *   200  {"playthrough_id", "scope": "stop"|"clear", "stopped_count": n, "stopped": [{"quest_id", "revision"}]}
 *   400  {"error": "bad_request"}                         not JSON, a query string, too large, or not an exact request
 *   405  {"error": "method_not_allowed"}                  not a POST
 *   409  {"error": "inactive_playthrough"|"inactive_session"}
 *   503  {"error": "unavailable"}
 *
 * Answered from api/index.php before the plugin host is built, so no
 * plugin sees or changes the request. Run as its own script, it answers
 * 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\QuestAuthoring;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\QuestAuthoring\QuestStopRequest;
use Chim\Workers\QuestAssets\QuestAssetsWorker;
use Chim\Workers\Supervisor\WorkerWake;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one stop request. It never throws.
 *
 * The body is bounded and checked before the database is opened; the
 * database work is one short transaction and nothing else is called.
 */
function handleAiQuestStop(string $method): void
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
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > QuestStopRequest::MAX_BODY_BYTES))
    ) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    }
    try {
        RequestBody::limit(QuestStopRequest::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if (!is_string($body) || strlen($body) > QuestStopRequest::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The quest stop request is not valid.');
        }
        $request = QuestStopRequest::fromJson($body);
        Database::boot();
        $result = QuestAuthoring::stop($request->playthroughId, $request->sessionId, $request->questId);
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'QuestAuthoring', 'ai_quest_stop_failed (' . Logger::failureSummary($exception) . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
        return;
    }

    if ($result['outcome'] !== 'accepted') {
        // Only the two timeline refusals can reach here: the IDs were already checked.
        $reason = 'inactive_playthrough';
        if (($result['reason'] ?? null) === 'inactive_session') {
            $reason = 'inactive_session';
        }
        sendJsonResponse(409, ['error' => $reason]);
        return;
    }
    $stopped = $result['stopped'];
    if ($stopped !== []) {
        // The quest-assets worker tells the game, which deletes the stopped quests' world objects.
        (new WorkerWake())->signal(QuestAssetsWorker::NAME);
    }
    Logger::log(Logger::INFO, 'QuestAuthoring', 'ai_quest_stop scope=' . $request->scope . ' stopped=' . count($stopped));
    sendJsonResponse(200, [
        'playthrough_id' => $request->playthroughId,
        'scope' => $request->scope,
        'stopped_count' => count($stopped),
        'stopped' => $stopped,
    ]);
}
