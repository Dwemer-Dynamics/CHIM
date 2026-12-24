<?php

/**
 * Lists what Background Life NPCs thought, wrote in their diaries, wrote as letters and traded in the active playthrough.
 *
 * GET /api/v1/bgl/journal?character_id=N&limit=50. character_id is
 * optional (every NPC); limit is 1 to BglManager::MAX_JOURNAL, 50 by
 * default. Entries are newest first:
 * {"kind": "thought"|"diary"|"letter", "id", "character_id", "name", "gamets", "date", "time", "text"},
 * a diary entry also with location_id and source (requested, after_wait, after_sleep or
 * background_life: every written diary entry of the NPC, as the diary book lists them), a letter also with title,
 * recipient_character_id (null: the player) and delivery. A deal (kind
 * "deal") is a core_bgl_ledger row with its columns and a text from
 * BglEconomy::describe(). A move (kind "move") is a travel, stay or release
 * row of core_bgl_history with a text from BglDrive::describe(). Every
 * entry has its in-game date and time and created_at, the real time it was
 * written (ISO 8601), which the UI shows in the browser's time zone.
 *
 * Like the edit API the other Roleplay pages read, it needs no login, so the
 * UI works from another address of this machine (such as the WSL IP).
 *
 * The answer also lists the roster (BglManager::overview()): each NPC with
 * its modes, place, when it was last seen and whether it was near the
 * player, its last run, whether a Run now is pending, may_write (true for
 * every roster NPC) and letter_consent (its own bgl.letters, true when unset), its economy and job,
 * whether the anomaly guard suspended its trading, its drive state
 * (drive: {action, place, status, home, intent, route} or null; route is a
 * travel's navmesh route line on the map, [[x, y], ...], or null), and track_hours with
 * track_hours_effective (the observed or driven refresh age, then that age
 * after this NPC's own bgl.track.hourly cap of one game hour).
 *
 * places lists the custom locations typed City, Town or Home on the Locations
 * page that the playthrough sees, with their Skyrim map position
 * (BglManager::mapPlaces()), for the map view.
 *
 *   200  {"type": "bgl.journal", "playthrough_id": string|null, "roster": [...], "entries": [...], "places": [...]}; all empty before the first save or load
 *   400  invalid parameters
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Managers\BglManager\BglManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $characterId = $_GET['character_id'] ?? null;
    $limit = $_GET['limit'] ?? '50';
    if (($characterId !== null && (!is_string($characterId) || preg_match('/^[1-9][0-9]{0,9}$/', $characterId) !== 1))
        || !is_string($limit) || preg_match('/^[1-9][0-9]{0,3}$/', $limit) !== 1) {
        throw new InvalidArgumentException('character_id must be a positive integer and limit 1 to ' . BglManager::MAX_JOURNAL . '.');
    }

    Database::boot();
    $playthroughId = Playthrough::findActiveId();
    $manager = BglManager::createDefault();
    $roster = $playthroughId === null ? [] : $manager->overview($playthroughId);
    $entries = $playthroughId === null ? []
        : $manager->journal($playthroughId, $characterId === null ? null : (int) $characterId, (int) $limit);

    $places = $playthroughId === null ? [] : $manager->mapPlaces($playthroughId);

    header('Cache-Control: no-store');
    sendJsonResponse(200, ['type' => 'bgl.journal', 'playthrough_id' => $playthroughId, 'roster' => $roster, 'entries' => $entries, 'places' => $places]);
} catch (InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
