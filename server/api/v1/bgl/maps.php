<?php

/**
 * Lists the maps the Background Life page can draw.
 *
 * GET /api/v1/bgl/maps. No parameters. One entry per map (BglMapRegistry): the manifests shipped with chim
 * (data/maps), those a user or mod added (cache/bgl-map/maps), and an automatic map for any other worldspace with
 * placed catalog places. Each has its id, name, source (shipped, user or auto), worldspace, cell bounds, tile
 * levels, regions (holds or none), attribution, and how many catalog places and stored tiles it has. Maps whose
 * worldspace the catalog does not know are left out, except Skyrim. Nothing is written; it needs no login.
 *
 *   200  {"type": "bgl.maps", "maps": [...]}
 *   400  a query string was sent
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\BglManager\BglMapRegistry;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    if ($_GET !== []) {
        throw new InvalidArgumentException('This read takes no parameters.');
    }

    Database::boot();
    header('Cache-Control: no-store');
    sendJsonResponse(200, ['type' => 'bgl.maps', 'maps' => BglMapRegistry::withTileCounts((new BglMapRegistry())->maps())]);
} catch (InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
