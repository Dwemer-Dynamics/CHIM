<?php

/**
 * Says how far Initialize CHIM got for the current load order: locations, factions, voices and map tiles.
 *
 * GET /api/v1/init-status takes no query. The game asks once per load, after its
 * load order was accepted, and runs Initialize CHIM by itself when needs_init is
 * true; the Home page shows the same answer. Map tiles never set needs_init,
 * because they are built only from the Initialize button, outdoors.
 *
 *   200  {"type": "init.status", "needs_init", "locations": {...}, "factions": {...},
 *         "voices": {"voice_types", "stored", "missing", "unavailable", "needs_sync", "reason"},
 *         "map_tiles": {"stored"}}
 *        A step's reason is "empty", "never_exported", "load_order_changed" or null.
 *   400  a query was sent
 *   503  server failure
 */
declare(strict_types=1);

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Location;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Lib\Logger;
use Chim\Managers\BglManager\BglMapTiles;
use Chim\Managers\FactionManager\FactionExport;
use Chim\Managers\LocationManager\LocationManager;

require_once __DIR__ . '/../../vendor/autoload.php';

header('Cache-Control: no-store');
if ($_GET !== []) {
    sendJsonResponse(400, ['error' => 'This route accepts no query options.']);
    return;
}
try {
    Database::boot();
    $locations = LocationManager::createDefault()->syncStatus();
    $factions = FactionExport::createDefault()->syncStatus();

    $cache = new VoiceSampleCache(VoiceSampleCache::getDefaultDirectory());
    $voiceTypes = $cache->voiceTypes();
    $loaded = Location::loadedGameFileNames();
    $voiceIds = $voiceTypes['voice_ids'] ?? [];
    $missing = count($cache->missing($voiceIds));
    $voiceReason = null;
    if ($voiceTypes === null) {
        $voiceReason = 'empty';
    } elseif (($voiceTypes['complete'] ?? false) !== true) {
        $voiceReason = 'never_exported';
    } elseif ($loaded !== [] && !hash_equals((string) ($voiceTypes['load_order_fingerprint'] ?? ''), LocationManager::loadOrderFingerprint($loaded))) {
        $voiceReason = 'load_order_changed';
    }
    $voices = [
        'voice_types' => count($voiceIds),
        'stored' => count($voiceIds) - $missing,
        'missing' => $missing,
        'unavailable' => (int) ($voiceTypes['unavailable'] ?? 0),
        'needs_sync' => $voiceReason !== null,
        'reason' => $voiceReason,
    ];

    sendJsonResponse(200, [
        'type' => 'init.status',
        'needs_init' => $locations['needs_sync'] || $factions['needs_sync'] || $voices['needs_sync'],
        'locations' => $locations,
        'factions' => $factions,
        'voices' => $voices,
        'map_tiles' => ['stored' => count(BglMapTiles::list())],
    ]);
} catch (Throwable $exception) {
    Logger::log(Logger::ERROR, 'InitApi', 'init_status_failed (' . $exception::class . ')');
    sendJsonResponse(503, ['error' => 'Service unavailable']);
}
