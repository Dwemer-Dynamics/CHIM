<?php

/**
 * Answers POST /api/v1/quests/vanilla-ran: the game ran the line a live vanilla quest decision ordered.
 *
 * The game sends it once it dispatched the line (after the player allowed it,
 * when asked), never for a run that was cancelled, refused or replaced. The
 * decision row gets ran_at, which the hourly run cap
 * (quest.vanilla.max_runs_per_hour) counts. Body:
 *
 *   {"type": "vanilla_quest.ran", "version": 1, "playthrough_id": UUID, "session_id": UUID,
 *    "message_id": int > 0, "action_id": UUID}
 *
 *   200  {"marked": true|false}     false: no unreported live run of that reply has this action ID
 *   400  {"error": "bad_request"}   not JSON, a query string, too large, or not an exact request
 *   405  {"error": "method_not_allowed"}
 *   409  {"error": "inactive_playthrough"|"inactive_session"}
 *   503  {"error": "unavailable"}
 *
 * Answered from api/index.php before the plugin host is built, so no plugin
 * sees the request. Run as its own script, it answers 404 and reads nothing.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\VanillaQuestDecisionLog;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Records one run report. It never throws.
 */
function handleVanillaQuestRan(string $method): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'POST') {
        header('Allow: POST');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    $maxBytes = 1024;
    $uuid = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/';
    $mediaType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if ($mediaType !== 'application/json' || $_GET !== []) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    }
    try {
        RequestBody::limit($maxBytes);
        $body = RequestBody::read();
        $report = is_string($body) && strlen($body) <= $maxBytes ? json_decode($body, true, 4) : null;
        $keys = ['type', 'version', 'playthrough_id', 'session_id', 'message_id', 'action_id'];
        if (!is_array($report) || array_is_list($report) || count($report) !== count($keys) || array_diff($keys, array_keys($report)) !== []
            || $report['type'] !== 'vanilla_quest.ran' || $report['version'] !== 1
            || !is_string($report['playthrough_id']) || preg_match($uuid, $report['playthrough_id']) !== 1
            || !is_string($report['session_id']) || preg_match($uuid, $report['session_id']) !== 1
            || !is_string($report['action_id']) || preg_match($uuid, $report['action_id']) !== 1
            || !is_int($report['message_id']) || $report['message_id'] < 1
        ) {
            sendJsonResponse(400, ['error' => 'bad_request']);
            return;
        }
        Database::boot();
        $result = VanillaQuestDecisionLog::markRan($report['playthrough_id'], $report['session_id'], $report['message_id'], $report['action_id']);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'QuestEngine', 'vanilla_quest_ran_failed (' . Logger::failureSummary($exception) . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
        return;
    }
    if (($result['outcome'] ?? null) !== VanillaQuestDecisionLog::ACCEPTED) {
        $reason = $result['reason'] ?? null;
        sendJsonResponse(409, ['error' => $reason === 'inactive_session' ? 'inactive_session' : 'inactive_playthrough']);
        return;
    }
    $marked = ($result['marked'] ?? false) === true;
    Logger::log(Logger::INFO, 'QuestEngine', sprintf('Vanilla quest run reported for message %d%s', $report['message_id'], $marked ? '' : ', nothing to mark'));
    sendJsonResponse(200, ['marked' => $marked]);
}
