<?php

/**
 * Tells the game whether it should run Send All Factions on its own, once per load order.
 *
 * GET /api/v1/factions/sync-status takes no query and no body. The game asks
 * after its load order for the session was accepted; the answer compares
 * that manifest with the plugins of the last complete export (see
 * managers/FactionManager/README.md, "Send All Factions").
 *
 *   200  {"type": "factions.sync_status", "game_factions", "last_full_export_at", "load_order_changed", "needs_sync", "reason"}
 *        reason is "never_exported", "load_order_changed" or null.
 *   400  a query was sent
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Lib\Logger;
use Chim\Managers\FactionManager\FactionExport;

require_once __DIR__ . '/../../../vendor/autoload.php';

header('Cache-Control: no-store');
if ($_GET !== []) {
    sendJsonResponse(400, ['error' => 'This route accepts no query options.']);
    return;
}
try {
    Database::boot();
    sendJsonResponse(200, ['type' => 'factions.sync_status'] + FactionExport::createDefault()->syncStatus());
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'FactionApi', 'faction_sync_status_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
