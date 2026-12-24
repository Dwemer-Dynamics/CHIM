<?php

/**
 * Copies a Background Life map's terrain tiles from the player's game into this server.
 *
 *   php bin/bgl-map-import.php [--map <id>] <folder>
 *
 * <folder> is the CHIM plugin's terrain cache of one worldspace, such as
 * <MO2 overwrite or mod folder>/PrismaUI/views/CHIM/cache/terrain/<editor id>. The plugin builds those tiles
 * from the player's own terrain LOD textures and normally uploads them itself (POST /bgl/map-tiles); this command
 * is for tiles built while the server was not reachable, or offline. --map is a map id from GET /bgl/maps
 * (default skyrim). The tiles are kept under cache/bgl-map (BglMapTiles), which Git ignores. Run it again after
 * more of the map was built; unchanged tiles are left alone. Prints one JSON line.
 */
declare(strict_types=1);

use Chim\Managers\BglManager\BglMapTiles;

require_once __DIR__ . '/../vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$args = array_slice($argv, 1);
$mapId = BglMapTiles::SKYRIM;
if (($args[0] ?? null) === '--map' && count($args) === 3) {
    $mapId = $args[1];
    $args = [$args[2]];
}
if (count($args) !== 1) {
    fwrite(STDERR, "Usage: php bin/bgl-map-import.php [--map <id>] <folder>\n");
    exit(2);
}
try {
    $counts = BglMapTiles::import(rtrim($args[0], '/\\'), $mapId);
    echo json_encode(['map' => $mapId, 'imported' => $counts, 'stored' => count(BglMapTiles::list($mapId))], JSON_THROW_ON_ERROR), "\n";
} catch (InvalidArgumentException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
