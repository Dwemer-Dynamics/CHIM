<?php

/**
 * Stores position samples of Background Life NPCs that the game reports on its own, such as on a package change.
 *
 * POST /api/v1/bgl/positions carries {"type": "bgl.positions", "playthrough_id": "...",
 * "source": "package" | "request", "samples": [...]} with at most
 * BglManager::MAX_SAMPLES samples. A sample is
 * {"rid", "gamets", "loaded", "interior", "worldspace_rid", "cell_rid", "x", "y", "z",
 * "location_rid", "package": {"rid", "procedure", "editor_id", "target_rid"}}; see
 * managers/BglManager/README.md. The load order must be sent first. A
 * sample that cannot be stored is refused with a reason and the others are kept.
 *
 *   200  {"type": "bgl.positions.stored", "stored": N, "refused": [{"index", "reason"}]}
 *   400  malformed request
 *   409  {"error": "inactive_playthrough"}: nothing stored
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\BglManager\BglManager;
use Chim\Workers\BglTrack\BglTrackWorker;
use Chim\Workers\Supervisor\WorkerWake;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    if ($body === false || strlen($body) > 262144) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 6, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'bgl.positions' || !is_string($input['playthrough_id'] ?? null)
        || !in_array($input['source'] ?? null, ['package', 'request'], true)) {
        throw new InvalidArgumentException('The request must be {"type": "bgl.positions", "playthrough_id", "source": "package"|"request", "samples"}.');
    }

    Database::boot();
    if ($input['playthrough_id'] !== Playthrough::findActiveId()) {
        sendJsonResponse(409, ['error' => 'inactive_playthrough']);
        return;
    }
    $summary = BglManager::createDefault()->recordPositions($input['playthrough_id'], $input['source'], $input['samples'] ?? null);
    // A package change is often an arrival: bgl-track settles drive mode (arrivals, stays) from the newest positions, so it
    // is woken now instead of noticing the new sample only after its idle wait.
    if ($summary['stored'] > 0) {
        (new WorkerWake())->signal(BglTrackWorker::NAME);
    }

    sendJsonResponse(200, ['type' => 'bgl.positions.stored', 'stored' => $summary['stored'], 'refused' => $summary['refused']]);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'BglApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
