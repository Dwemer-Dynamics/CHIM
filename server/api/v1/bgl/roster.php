<?php

/**
 * Answers the game's Background Life roster after a load: the server's list wins, and the differences are reported.
 *
 * POST /api/v1/bgl/roster carries {"type": "bgl.roster", "playthrough_id": "...",
 * "npcs": [{"plugin": "Skyrim.esm", "refid": "0001A694"}, ...]}, the copy the
 * game keeps in its cosave. The game sends it after /api/v1/save/loaded (or
 * save/created for a new game) has answered, because that call restores NPC
 * rows before it answers; the roster is read from those rows. Until the server
 * follows the same playthrough the answer is 409 "restoring", and the game
 * tries again a little later. No fixed wait is needed.
 *
 *   200  {"type": "bgl.roster", "npcs": [...], "differences": {"added": [...], "removed": [...]}}
 *   400  malformed request
 *   409  {"error": "restoring"}: the server does not follow that playthrough yet
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 262144) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 6, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'bgl.roster' || !is_string($input['playthrough_id'] ?? null)) {
        throw new InvalidArgumentException('The request must be {"type": "bgl.roster", "playthrough_id", "npcs"}.');
    }

    Database::boot();
    if ($input['playthrough_id'] !== Playthrough::findActiveId()) {
        sendJsonResponse(409, ['error' => 'restoring']);
        return;
    }
    $manager = BglManager::createDefault();
    $roster = $manager->roster();
    $differences = $manager->compareMirror($input['npcs'] ?? [], $roster);
    if ($differences['added'] !== [] || $differences['removed'] !== []) {
        Logger::log(Logger::INFO, 'BglApi', ['roster_differences' => $differences]);
    }

    sendJsonResponse(200, ['type' => 'bgl.roster', 'npcs' => $roster, 'differences' => $differences]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
