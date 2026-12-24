<?php

/**
 * Stores the game locations the player has been to in the active playthrough.
 *
 * POST /api/v1/locations/visited carries {"type": "locations.visited", "playthrough_id", "complete", "rids": [...]}.
 * After a load the game sends every location whose map marker it can fast travel to, with complete true, and the
 * list replaces the stored one; on entering a location it sends that one with complete false, and it is added. A
 * playthrough that is not the active one is ignored. The Background Life map shows only these places and the places
 * inside them (BglManager::mapCatalog) unless bgl.map_reveal_all is on.
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\LocationManager\LocationManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 1048576) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'locations.visited' || !is_bool($input['complete'] ?? null)) {
        throw new InvalidArgumentException('The request type must be locations.visited with a complete flag.');
    }
    Database::boot();
    $playthroughId = is_string($input['playthrough_id'] ?? null) && $input['playthrough_id'] === Playthrough::findActiveId()
        ? $input['playthrough_id']
        : null;
    if ($playthroughId === null) {
        sendJsonResponse(200, ['type' => 'locations.visited', 'stored' => 0, 'ignored' => 'inactive_playthrough']);
        return;
    }
    $stored = LocationManager::createDefault()->recordVisited($playthroughId, $input['rids'] ?? null, $input['complete']);
    sendJsonResponse(200, ['type' => 'locations.visited', 'stored' => $stored]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'LocationApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
