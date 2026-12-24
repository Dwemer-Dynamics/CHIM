<?php

/**
 * Answers POST /api/v1/quests/vanilla-decide: which quest line the game offers an NPC the player's played exchange meant.
 *
 * The body is VanillaQuestDecisionRequest version 1. The game sends it after
 * reporting the NPC's reply as played, with the quest lines its dialogue menu
 * would offer that NPC now; VanillaQuestDecision reads the exchange from the
 * server's own records, asks the Quest Engine's decision connector once, applies
 * the hand-kept rules and stores one decision per reply. Nothing is sent to
 * the game; the answer is the whole result.
 *
 *   200  {"outcome": "off"}                                        quest.vanilla.enabled is stored off, or no decision connector resolves
 *   200  {"outcome", "mode": "shadow"|"live", "decision_id", "replayed", "reason"?, "would_run"?|"run"?}
 *        outcome: no_candidate | none | ambiguous | blocked | no_effect | shadow | run
 *        would_run / run: {"info", "topic", "quest", "expected_stage", "sets_stages", "action_id"}
 *   400  {"error": "bad_request"}                                  not JSON, a query string, too large, or not an exact request
 *   405  {"error": "method_not_allowed"}                           not a POST
 *   409  {"error": "inactive_playthrough"|"inactive_session"|"exchange_not_found"|"speaker_mismatch"}
 *   503  {"error": "unavailable"}
 *
 * "replayed" is true when the reply already had a decision: it is returned as
 * stored and the model is not asked again. Answered from api/index.php before
 * the plugin host is built, so no plugin sees or changes the request.
 * Run as its own script, it answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\QuestEngine\VanillaQuestDecision;
use Chim\Managers\QuestEngine\VanillaQuestDecisionRequest;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one decision request. It never throws.
 *
 * The body is bounded and checked before the database is opened.
 */
function handleVanillaQuestDecide(string $method): void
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
        || ($declaredLength !== '' && (!ctype_digit($declaredLength) || (int) $declaredLength > VanillaQuestDecisionRequest::MAX_BODY_BYTES))
    ) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    }
    try {
        RequestBody::limit(VanillaQuestDecisionRequest::MAX_BODY_BYTES);
        $body = RequestBody::read();
        if (!is_string($body) || strlen($body) > VanillaQuestDecisionRequest::MAX_BODY_BYTES) {
            throw new InvalidArgumentException('The vanilla quest decision request is not valid.');
        }
        $request = VanillaQuestDecisionRequest::fromJson($body);
        Database::boot();
        $answer = VanillaQuestDecision::createDefault()->decide($request);
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'QuestEngine', 'vanilla_quest_decide_failed (' . Logger::failureSummary($exception) . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
        return;
    }

    sendJsonResponse($answer['status'], $answer['body']);
}
