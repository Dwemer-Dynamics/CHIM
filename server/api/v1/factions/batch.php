<?php

/**
 * Stores one batch of the game's Send All Factions export.
 *
 * POST /api/v1/factions/batch carries
 * {"type": "factions.batch", "export_id", "sequence", "final", "factions": [...]}
 * with at most FactionExport::MAX_RECORDS records of
 * {"rid", "plugin", "name", "vendor"?, "editor_id"?}. The load order must
 * be sent first, because every runtime ID is decoded with it. A record that
 * cannot be stored is refused with its position and a reason and the others are
 * kept. A batch is acknowledged only after it is stored, so the game sends the
 * next one after this answer and counts a failed one. A batch with
 * "final": true ends a complete export (see factions/sync-status).
 *
 *   200  {"type": "factions.stored", "sequence", "inserted", "updated", "unchanged", "refused": [{"index", "reason"}]}
 *   400  the body is not a factions.batch
 *   503  server failure; nothing of the batch may be relied on, the game counts it failed
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Lib\RequestBody;
use Chim\Managers\FactionManager\FactionExport;

require_once __DIR__ . '/../../../vendor/autoload.php';

try {
    $body = RequestBody::read();
    // 500 small records fit well within 512 KB.
    if ($body === false || strlen($body) > 524288) {
        throw new InvalidArgumentException('The request body is missing or too large.');
    }
    $input = json_decode($body, true, 5, JSON_THROW_ON_ERROR);
    if (!is_array($input) || ($input['type'] ?? null) !== 'factions.batch') {
        throw new InvalidArgumentException('The request type must be factions.batch.');
    }
    $exportId = is_string($input['export_id'] ?? null) ? substr($input['export_id'], 0, 64) : null;
    $sequence = is_int($input['sequence'] ?? null) ? $input['sequence'] : null;
    $final = ($input['final'] ?? null) === true;

    Database::boot();
    $export = FactionExport::createDefault();
    $summary = $export->storeBatch($input['factions'] ?? null);
    if ($final) {
        $export->recordFullExport($exportId, new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }
    Logger::log(Logger::DEBUG, 'FactionApi', [
        'type' => 'factions.batch',
        'export_id' => $exportId,
        'sequence' => $sequence,
        'inserted' => $summary['inserted'],
        'updated' => $summary['updated'],
        'unchanged' => $summary['unchanged'],
        'refused' => count($summary['refused']),
        'final' => $final,
    ]);

    sendJsonResponse(200, ['type' => 'factions.stored', 'sequence' => $sequence] + $summary);
} catch (JsonException|InvalidArgumentException $exception) {
    sendJsonResponse(400, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'FactionApi', 'faction_batch_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
