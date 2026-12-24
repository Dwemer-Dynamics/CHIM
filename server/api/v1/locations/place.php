<?php

/**
 * Names the spot the player stands on, renames or removes such a place, or says which place is there.
 *
 * POST /api/v1/locations/place carries
 * {"type": "locations.place", "action": "look" | "create" | "rename" | "remove", "playthrough_id": "...",
 *  "position": {"x", "y", "z", "worldspace": {"rid", "editor_id", "name", "parent_rid", "uses_parent_map"}},
 *  "kind": "player" | "curated", "name", "radius", "location_id", "location_rid"}; see
 * managers/LocationManager/README.md. The load order must be sent first.
 * Only the active playthrough may name places.
 *
 *   200  {"type": "locations.place.result", "outcome", "here", "count", "limit"}
 *   400  malformed request
 *   404  {"error": "unknown_place"}: not a place this playthrough may change
 *   409  {"error": "inactive_playthrough" | "place_limit" | "name_taken" | "no_map_position"}: nothing changed
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\LocationManager\LocationPlaceInput;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    // A name, a position and a worldspace fit well within 16 KB.
    if ($body === false || strlen($body) > 16384) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = LocationPlaceInput::fromArray(json_decode($body, true, 5, JSON_THROW_ON_ERROR));

    Database::boot();
    if ($input->playthroughId !== Playthrough::findActiveId()) {
        sendJsonResponse(409, ['error' => 'inactive_playthrough']);
        return;
    }
    $answer = LocationManager::createDefault()->applyPlace($input, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    Logger::log(Logger::INFO, 'LocationApi', [
        'type' => 'locations.place',
        'action' => $input->action,
        'status' => $answer['status'],
        'outcome' => $answer['body']['outcome'] ?? $answer['body']['error'] ?? null,
        'location_id' => $answer['body']['here']['location_id'] ?? $input->locationId,
    ]);

    sendJsonResponse($answer['status'], $answer['body']);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'LocationApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
