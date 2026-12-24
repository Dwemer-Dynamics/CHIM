<?php

/**
 * Keeps the Background Life map's terrain tiles, one folder per map: pictures of the player's own game, stored on
 * this server only.
 *
 * chim ships no map image. The CHIM plugin builds hill-shaded terrain tiles from the player's own terrain LOD
 * textures of a worldspace and uploads them (POST /bgl/map-tiles); bin/bgl-map-import.php copies them in by hand
 * too. They are kept under cache/bgl-map, which Git ignores, so they never leave this machine: Skyrim's in
 * cache/bgl-map/terrain (where earlier imports already are), every other map's in cache/bgl-map/<map id>/terrain.
 * A tile of level L (32, 16, 8 or 4) covers L x L cells of 4096 units and is named after its south-west cell and a
 * content signature: <level>.<x>.<y>.<sig16>.jpg, the plugin's own names. A newer tile of the same place and level
 * replaces the older one.
 */
declare(strict_types=1);

namespace Chim\Managers\BglManager;

use InvalidArgumentException;

final class BglMapTiles
{
    // The plugin's tile names.
    public const NAME = '/^(4|8|16|32)\.(-?\d{1,4})\.(-?\d{1,4})\.([0-9a-f]{16})\.jpg$/D';
    // Most tiles listed or kept per map; a 192-cell square map has 3,060 over its four levels.
    public const MAX_TILES = 4000;
    // Largest tile accepted; the plugin writes 15 to 24 KB.
    public const MAX_BYTES = 262144;
    // The map whose tiles stay in the folder earlier imports used.
    public const SKYRIM = 'skyrim';
    // Most tiles one upload carries (POST /bgl/map-tiles), and its largest body: that many tiles at their largest,
    // in base64, with room for the JSON.
    public const UPLOAD_TILES = 8;
    public const UPLOAD_MAX_BYTES = 3145728;
    // Farthest cell a tile may start at, either way; no LOD grid reaches this far.
    public const MAX_CELL = 1024;

    /**
     * Returns the folder a map's tiles are kept in, or throws for a malformed map id.
     */
    public static function directory(string $mapId = self::SKYRIM): string
    {
        if (preg_match(BglMapRegistry::ID, $mapId) !== 1) {
            throw new InvalidArgumentException('Unknown map.');
        }
        $root = dirname(__DIR__, 2) . '/cache/bgl-map';

        return $mapId === self::SKYRIM ? $root . '/terrain' : $root . '/' . $mapId . '/terrain';
    }

    /**
     * Lists a map's stored tiles as [level, x, y, name], at most MAX_TILES, or an empty list when it has none.
     *
     * @return list<array{0: int, 1: int, 2: int, 3: string}>
     */
    public static function list(string $mapId = self::SKYRIM): array
    {
        $directory = self::directory($mapId);
        if (!is_dir($directory)) {
            return [];
        }
        $tiles = [];
        foreach (scandir($directory) ?: [] as $name) {
            if (count($tiles) >= self::MAX_TILES) {
                break;
            }
            if (preg_match(self::NAME, $name, $match) === 1) {
                $tiles[] = [(int) $match[1], (int) $match[2], (int) $match[3], $name];
            }
        }

        return $tiles;
    }

    /**
     * Returns the path of a stored tile of a map, or null when the map id or name is malformed or no such tile is
     * stored.
     */
    public static function path(string $mapId, string $name): ?string
    {
        if (preg_match(BglMapRegistry::ID, $mapId) !== 1 || preg_match(self::NAME, $name) !== 1) {
            return null;
        }
        $path = self::directory($mapId) . '/' . $name;

        return is_file($path) ? $path : null;
    }

    /**
     * Stores one tile the game sent under its own name, replacing an older tile of the same place and level.
     * Returns 'stored', 'unchanged' (this exact tile is already kept) or 'refused' (bad values, not a JPEG, too
     * large, or the map is full).
     */
    public static function store(string $mapId, int $level, int $x, int $y, string $sig, string $bytes): string
    {
        if (!in_array($level, [4, 8, 16, 32], true) || abs($x) > self::MAX_CELL || abs($y) > self::MAX_CELL
            || preg_match('/^[0-9a-f]{16}$/D', $sig) !== 1 || strlen($bytes) > self::MAX_BYTES
            || !str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'refused';
        }
        $target = self::directory($mapId);
        if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
            return 'refused';
        }
        $name = "$level.$x.$y.$sig.jpg";
        $key = "$level.$x.$y";
        $stored = self::storedByPlace($target);
        if (($stored[$key] ?? null) === $name) {
            return 'unchanged';
        }
        if (!isset($stored[$key]) && count($stored) >= self::MAX_TILES) {
            return 'refused';
        }
        // Written beside the target first, so a reader never sees half a tile.
        $partial = $target . '/' . $name . '.part';
        if (@file_put_contents($partial, $bytes) !== strlen($bytes) || !@rename($partial, $target . '/' . $name)) {
            @unlink($partial);
            return 'refused';
        }
        if (isset($stored[$key])) {
            @unlink($target . '/' . $stored[$key]);
        }

        return 'stored';
    }

    /**
     * Copies the tiles of a plugin cache folder into a map, replacing older tiles of the same place and level.
     *
     * Only files named like tiles, at most MAX_BYTES, that start like a JPEG are copied; anything else is counted
     * as skipped. A tile already stored with the same name is left as it is.
     *
     * @return array{copied: int, unchanged: int, replaced: int, skipped: int}
     */
    public static function import(string $source, string $mapId = self::SKYRIM): array
    {
        if (!is_dir($source)) {
            throw new InvalidArgumentException('The source folder does not exist.');
        }
        $target = self::directory($mapId);
        if (!is_dir($target) && !mkdir($target, 0775, true) && !is_dir($target)) {
            throw new InvalidArgumentException('The tile folder could not be created.');
        }
        $stored = self::storedByPlace($target);
        $counts = ['copied' => 0, 'unchanged' => 0, 'replaced' => 0, 'skipped' => 0];
        foreach (scandir($source) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $file = $source . '/' . $name;
            if (preg_match(self::NAME, $name, $match) !== 1 || !is_file($file) || is_link($file)
                || filesize($file) > self::MAX_BYTES || !self::isJpeg($file)) {
                $counts['skipped']++;
                continue;
            }
            $key = "$match[1].$match[2].$match[3]";
            if (($stored[$key] ?? null) === $name) {
                $counts['unchanged']++;
                continue;
            }
            if (count($stored) >= self::MAX_TILES && !isset($stored[$key])) {
                $counts['skipped']++;
                continue;
            }
            if (!copy($file, $target . '/' . $name)) {
                $counts['skipped']++;
                continue;
            }
            if (isset($stored[$key])) {
                @unlink($target . '/' . $stored[$key]);
                $counts['replaced']++;
            } else {
                $counts['copied']++;
            }
            $stored[$key] = $name;
        }

        return $counts;
    }

    /**
     * The tiles of a folder by "level.x.y", each with its file name.
     *
     * @return array<string, string>
     */
    private static function storedByPlace(string $directory): array
    {
        $stored = [];
        foreach (scandir($directory) ?: [] as $name) {
            if (preg_match(self::NAME, $name, $match) === 1) {
                $stored["$match[1].$match[2].$match[3]"] = $name;
            }
        }

        return $stored;
    }

    private static function isJpeg(string $file): bool
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        $head = fread($handle, 3);
        fclose($handle);

        return $head === "\xFF\xD8\xFF";
    }
}
