<?php

/**
 * Serves recent context history for one saved NPC, as one self-contained leaf.
 *
 * GET /api/v1/edit/npc-history/{playthrough_id}/{character_id}?limit=25&offset=0
 *     {"playthrough_id", "character_id", "items", "total", "limit", "offset", "capabilities"}
 *     items: [{"id", "event_type", "gamets", "gametm", "recorded_at", "text"}]
 *     an editor.event item also has recipient_count
 *
 * api/index.php routes a lowercase playthrough UUID under /edit/npc-history/
 * here before any plugin hook and before the generic npc-history snapshot
 * entity. A numeric first segment stays that snapshot read. The leaf needs
 * only sendJsonResponse() from api/index.php. It never writes, injects an
 * event or sends a game command.
 *
 * Checks, all before any database work except the last: LocalAccess (403
 * forbidden, even for a bad path), the path (404 not_found), the method (405
 * with Allow: GET), then only limit and offset (400 invalid_query). The
 * playthrough and the NPC must both exist (404 not_found). text is the
 * history line, or null when that line has no presentation text.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Managers\ContextManager\NpcRecentHistory;

if ((get_included_files()[0] ?? null) === __FILE__) {
    http_response_code(404);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    return;
}

require_once __DIR__ . '/../../../vendor/autoload.php';

/**
 * Answers one recent-history read; it never throws.
 */
function handleNpcRecentHistory(string $method, ?string $playthroughId, ?string $characterId): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!LocalAccess::allows($_SERVER)) {
        sendJsonResponse(403, ['error' => 'forbidden']);
        return;
    }
    $playthrough = is_string($playthroughId) ? NpcRecentHistory::parsePlaythroughId($playthroughId) : null;
    $character = is_string($characterId) ? NpcRecentHistory::parseCharacterId($characterId) : null;
    if ($playthrough === null || $character === null) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        sendJsonResponse(405, ['error' => 'method_not_allowed']);
        return;
    }

    try {
        $page = NpcRecentHistory::readQuery($_GET);
    } catch (InvalidArgumentException) {
        sendJsonResponse(400, ['error' => 'invalid_query']);
        return;
    }

    try {
        Database::boot();
        $result = NpcRecentHistory::page($playthrough, $character, $page['limit'], $page['offset']);
    } catch (Throwable $exception) {
        Logger::log(Logger::ERROR, 'NpcRecentHistory', 'npc_history_read_failed (' . $exception::class . ')');
        sendJsonResponse(500, ['error' => 'The NPC history could not be read.']);
        return;
    }
    if ($result['found'] !== true) {
        sendJsonResponse(404, ['error' => 'not_found']);
        return;
    }
    unset($result['found']);
    $result['capabilities'] = ['inject' => true, 'remove' => true];
    sendJsonResponse(200, $result);
}
