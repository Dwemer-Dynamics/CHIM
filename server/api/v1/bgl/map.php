<?php

/**
 * Lists the location catalog one Background Life map draws for the active playthrough.
 *
 * GET /api/v1/bgl/map?map=<id>. map is a map id from GET /bgl/maps; without it, Skyrim. The places come from
 * BglManager::mapCatalog(): every place on that map the playthrough sees (game, curated and its own custom places,
 * not hidden), and every hold when the map draws hold regions, with its tags, parent, hold, map position in game
 * units and whether that position is its own. map describes the map (BglMapRegistry): name, cell bounds, tile
 * levels and regions. The roster and the entries stay on GET /bgl/journal, which the page reads beside this one.
 * terrain lists the map's terrain tiles built from the player's game (BglMapTiles) as [level, x, y, name], each
 * served by GET /bgl/map-tile/<map id>/<name> to any browser that reaches the server and
 * before any tile arrived. Nothing is written.
 *
 * Like the journal, it needs no login, so the UI works from another address of this machine (such as the WSL IP).
 *
 *   200  {"type": "bgl.map", "playthrough_id": string|null, "map": {...}, "places": [...], "terrain": [...]};
 *        places is empty before the first save or load
 *   400  another parameter was sent, or map is malformed
 *   404  {"error": "unknown_map"}
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\LocalAccess;
use Chim\Lib\Logger;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\BglManager\BglMapRegistry;
use Chim\Managers\BglManager\BglMapTiles;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    if (array_diff(array_keys($_GET), ['map']) !== []) {
        throw new InvalidArgumentException('This read takes only map.');
    }
    $mapId = $_GET['map'] ?? BglMapTiles::SKYRIM;
    if (!is_string($mapId) || preg_match(BglMapRegistry::ID, $mapId) !== 1) {
        throw new InvalidArgumentException('map must be a map id.');
    }

    Database::boot();
    $map = (new BglMapRegistry())->find($mapId);
    if ($map === null) {
        sendJsonResponse(404, ['error' => 'unknown_map']);
        return;
    }
    $playthroughId = Playthrough::findActiveId();
    $places = $playthroughId === null ? []
        : BglManager::createDefault()->mapCatalog($playthroughId, $map['worldspace_id'], $map['regions'] === 'holds');

    $terrain = LocalAccess::allows($_SERVER) ? BglMapTiles::list($mapId) : [];

    header('Cache-Control: no-store');
    sendJsonResponse(200, ['type' => 'bgl.map', 'playthrough_id' => $playthroughId, 'map' => $map, 'places' => $places, 'terrain' => $terrain]);
} catch (InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
