<?php

/**
 * Stores location records the DLL exports: a batch from the Utilities window, or one location on first entry.
 *
 * POST /api/v1/locations/batch carries {"type": "locations.batch", "locations": [...]}
 * with at most LocationManager::MAX_RECORDS records; POST /api/v1/locations/upsert
 * carries {"type": "locations.upsert", "location": {...}}. The load order
 * must be sent first, because every runtime ID is decoded with it. A record
 * that cannot be stored is refused with a reason and the others are kept.
 * Cleared flags are stored only for the active playthrough named in the body.
 * A batch with "final": true ends a complete export: the server records when it
 * finished and which plugins were loaded (see locations/sync-status).
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\LocationManager\LocationManager;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    // 200 records with their markers fit well within 2 MB.
    if ($body === false || strlen($body) > 2097152) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
    $single = $route === 'locations/upsert';
    $expectedType = $single ? 'locations.upsert' : 'locations.batch';
    if (!is_array($input) || ($input['type'] ?? null) !== $expectedType) {
        throw new InvalidArgumentException("The request type must be {$expectedType}.");
    }
    if ($single && !is_array($input['location'] ?? null)) {
        throw new InvalidArgumentException('locations.upsert needs a location object.');
    }
    $records = $single ? [$input['location']] : ($input['locations'] ?? null);

    Database::boot();
    $playthroughId = is_string($input['playthrough_id'] ?? null) && $input['playthrough_id'] === Playthrough::findActiveId()
        ? $input['playthrough_id']
        : null;
    $manager = LocationManager::createDefault();
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $summary = $manager->upsertRecords($records, $playthroughId, $now);
    // The final batch of the Utilities window export closes a complete export: the load order it was made with is kept,
    // so the game can ask later (locations/sync-status) whether it should export again.
    $final = !$single && ($input['final'] ?? null) === true;
    if ($final) {
        $manager->recordFullExport(is_string($input['export_id'] ?? null) ? substr($input['export_id'], 0, 64) : null, $now);
    }
    // Location events recorded before their location was exported get their location_id now.
    if ($summary['inserted'] > 0) {
        ContextManager::createDefault()->resolvePendingReferences();
    }
    Logger::log(Logger::DEBUG, 'LocationApi', [
        'type' => $expectedType,
        'export_id' => is_string($input['export_id'] ?? null) ? $input['export_id'] : null,
        'sequence' => is_int($input['sequence'] ?? null) ? $input['sequence'] : null,
        'inserted' => $summary['inserted'],
        'updated' => $summary['updated'],
        'unchanged' => $summary['unchanged'],
        'refused' => count($summary['refused']),
        'final' => $final,
    ]);

    sendJsonResponse(200, ['type' => 'locations.stored'] + $summary);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'LocationApi', $exception->getMessage());
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
