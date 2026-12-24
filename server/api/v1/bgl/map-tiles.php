<?php

/**
 * Stores terrain tiles of a Background Life map that the game built from the player's own terrain LOD.
 *
 * POST /api/v1/bgl/map-tiles carries {"type": "bgl.map.tiles", "worldspace": {"rid", "editor_id"},
 * "tiles": [{"level", "x", "y", "sig", "jpeg"}]}: at most MAX_TILES tiles, each of level 4, 8, 16 or 32, named
 * after its south-west cell and a 16-hex content signature, its JPEG bytes in base64 (at most
 * BglMapTiles::MAX_BYTES once decoded). The worldspace is resolved through the load order to the map that
 * draws it (BglMapRegistry); a walled city's tiles would go to its parent's map. A tile the map already has is
 * unchanged; a newer one of the same place and level replaces it (BglMapTiles::store()). A tile that is malformed is
 * refused and the others are kept. GET /bgl/map-tile serves them to any browser that reaches the server.
 *
 *   200  {"type": "bgl.map.tiles.stored", "map": id, "stored": N, "unchanged": N, "refused": N}
 *   400  malformed request
 *   404  {"error": "unknown_map"}: the worldspace cannot be resolved or no listed map draws it
 *   413  the body is too large
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglMapRegistry;
use Chim\Managers\BglManager\BglMapTiles;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;

require_once __DIR__ . '/../../../vendor/autoload.php';

$tilesPerRequest = BglMapTiles::UPLOAD_TILES;
$maxBody = BglMapTiles::UPLOAD_MAX_BYTES;

try {
    RequestBody::limit($maxBody);
    $body = RequestBody::read();
    if ($body === false || $body === '') {
        throw new InvalidArgumentException('The request body is missing.');
    }
    if (strlen($body) > $maxBody) {
        sendJsonResponse(413, ['error' => 'The request body is too large.']);
        return;
    }
    $input = json_decode($body, true, 5, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'bgl.map.tiles' || !is_array($input['worldspace'] ?? null)
        || !is_array($input['tiles'] ?? null) || !array_is_list($input['tiles']) || count($input['tiles']) > $tilesPerRequest) {
        throw new InvalidArgumentException('The request must be {"type": "bgl.map.tiles", "worldspace": {"rid"}, "tiles": [at most '
            . $tilesPerRequest . ']}.');
    }

    Database::boot();
    $formId = RuntimeReferenceResolver::createDefault()->decode($input['worldspace']['rid'] ?? null);
    $map = $formId === null ? null : (new BglMapRegistry())->findByWorldspace($formId->plugin, $formId->baseId);
    if ($map === null) {
        sendJsonResponse(404, ['error' => 'unknown_map']);
        return;
    }
    $counts = ['stored' => 0, 'unchanged' => 0];
    $refused = 0;
    foreach ($input['tiles'] as $tile) {
        $bytes = is_array($tile) && is_string($tile['jpeg'] ?? null) && strlen($tile['jpeg']) <= intdiv(BglMapTiles::MAX_BYTES * 4, 3) + 4
            ? base64_decode($tile['jpeg'], true) : false;
        $outcome = $bytes === false || !is_int($tile['level'] ?? null) || !is_int($tile['x'] ?? null) || !is_int($tile['y'] ?? null)
            || !is_string($tile['sig'] ?? null)
            ? 'refused'
            : BglMapTiles::store($map['id'], $tile['level'], $tile['x'], $tile['y'], $tile['sig'], $bytes);
        if ($outcome === 'refused') {
            $refused++;
        } else {
            $counts[$outcome]++;
        }
    }

    sendJsonResponse(200, ['type' => 'bgl.map.tiles.stored', 'map' => $map['id']] + $counts + ['refused' => $refused]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
