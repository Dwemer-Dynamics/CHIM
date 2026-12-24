<?php

/**
 * Answers GET /api/v1/quests/watch?playthrough_id=<uuid>&gamets=<int>[&actor_limit=<int>]: which quest stages and deaths the game reports.
 *
 * The game reads it at a compatible handshake and after every load, never on
 * a timer. The answer lists the watched quests (stages and the alias names to
 * report), the watched actors, and the milestones the server already holds
 * for that playthrough at or before the game time, so the game sends only
 * what differs. An If-None-Match equal to the entity tag gets 304 and no body.
 * actor_limit (1 to 65535) is the most actors the game accepts. Only a game
 * that sends one large enough gets the death watch of every NPC with an Oghma
 * article; without it the list keeps within the older plugin's 512.
 *
 *   200  {"version", "enabled", "quests": [{"plugin", "form_id", "editor_id", "stages", "aliases"}],
 *         "actors": [{"plugin", "form_id"}],
 *         "holds": [{"plugin", "form_id", "editor_id", "initial": "imperial"|"sons", "owners": ["imperial"|"sons", ...]}],
 *         "hold_probes": [{"plugin", "form_id", "editor_id"}],
 *         "known": {"quest_stages": [...], "actor_deaths": [...], "hold_owners": [{"plugin", "form_id", "owner"}],
 *                   "hold_jarls": [{"plugin", "form_id", "jarl": {"plugin", "form_id"}|null}],
 *                   "houses_owned": [{"plugin", "form_id"}], "hold_bounties": [{"plugin", "form_id", "bounty"}]},
 *         "houses": [{"plugin", "form_id", "editor_id"}],
 *         "bounties": [{"plugin", "form_id", "editor_id", "faction": {"plugin", "form_id"}}],
 *         "jarls": {"faction": {"plugin", "form_id", "editor_id"}, "holds": [{"plugin", "form_id", "editor_id", "candidates": [{"plugin", "form_id"}]}]}}
 *        (jarls, bounties, known.hold_jarls and known.hold_bounties only while World Oghma is on)
 *   304  (no body)                                    the entity tag still matches
 *   400  {"error": "bad_request"}                     a missing, malformed or extra query value
 *   405  {"error": "method_not_allowed"}              not a GET
 *   409  {"error": "inactive_playthrough"}            not the playthrough the server follows
 *   503  {"error": "unavailable"}
 *
 * Off (oghma.updates.enabled) answers 200 with "enabled": false and empty
 * lists, so the game reports nothing. Answered from api/index.php before the
 * plugin host is built. Run as its own script, it answers 404.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\QuestEngine\QuestProgress;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one watch request. It never throws.
 */
function handleQuestWatch(string $method): void
{
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
    if ($method !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }
    $query = $_GET;
    $playthrough = $query['playthrough_id'] ?? null;
    $gamets = $query['gamets'] ?? null;
    $actorLimit = $query['actor_limit'] ?? null;
    if (array_diff(array_keys($query), ['playthrough_id', 'gamets', 'actor_limit']) !== []
        || ($actorLimit !== null && (!is_string($actorLimit) || preg_match('/\A[1-9][0-9]{0,4}\z/', $actorLimit) !== 1 || (int) $actorLimit > 65535))
        || !is_string($playthrough) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthrough) !== 1
        || !is_string($gamets) || preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/', $gamets) !== 1
    ) {
        sendJsonResponse(400, ['error' => 'bad_request']);
        return;
    }
    try {
        Database::boot();
        $answer = $actorLimit === null
            ? QuestProgress::createDefault()->watch($playthrough, (int) $gamets)
            : QuestProgress::createDefault()->watch($playthrough, (int) $gamets, (int) $actorLimit);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'QuestEngine', 'quest_watch_failed (' . Logger::failureSummary($exception) . ')');
        sendJsonResponse(503, ['error' => 'unavailable']);
        return;
    }

    if (isset($answer['etag'])) {
        $etag = '"' . $answer['etag'] . '"';
        header('ETag: ' . $etag);
        $sent = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($answer['status'] === 200 && $sent !== '' && in_array($etag, array_map('trim', explode(',', $sent)), true)) {
            http_response_code(304);
            return;
        }
    }
    sendJsonResponse($answer['status'], $answer['body']);
}
