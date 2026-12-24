<?php

/**
 * Tells the chat window whether the player's current location has a stored look, so Soulgaze can show it.
 *
 * GET with playthrough_id (UUID) and location_rid (the runtime id of the
 * player's current location). Nothing is described here and no provider is
 * called. A look counts as stored when a prompt would show one: authored text,
 * or text described from a frame.
 *
 *   200  {"type":"vision.status","location":{"name":string,"stored":bool}|null}; null when the place is not in the catalog
 *   400  malformed query
 *   409  inactive_playthrough
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\VisionDescription;
use Chim\Lib\Logger;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\ReferenceResolver\RuntimeId;

try {
    $playthroughId = $_GET['playthrough_id'] ?? null;
    $locationRid = RuntimeId::tryParse($_GET['location_rid'] ?? null);
    if (!is_string($playthroughId) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $playthroughId) !== 1
        || $locationRid === null || $locationRid->isPlayer()) {
        throw new InvalidArgumentException('A playthrough and a location runtime id are required.');
    }

    Database::boot();
    // Runtime ids are read against the active load, so the answer never describes a place of another game.
    $outcome = Playthrough::withActivePlaythrough($playthroughId, static function () use ($locationRid): ?array {
        $locations = LocationManager::createDefault();
        $resolution = $locations->resolveRid($locationRid->value);
        $place = $resolution->isResolved() ? $locations->describe((int) $resolution->stableId) : null;
        if ($place === null) {
            return null;
        }

        return ['name' => $place['name'], 'stored' => VisionDescription::locationHasLook((int) $place['location_id'])];
    });
    if ($outcome['outcome'] !== Playthrough::ACCEPTED) {
        sendJsonResponse(409, ['error' => 'inactive_playthrough']);
        return;
    }
    sendJsonResponse(200, ['type' => 'vision.status', 'location' => $outcome['result']]);
} catch (InvalidArgumentException $error) {
    sendJsonResponse(400, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    Logger::log(Logger::ERROR, 'VisionStatusApi', 'Vision status failure (' . $error::class . ').');
    sendJsonResponse(503, ['error' => 'Vision service unavailable.']);
}
