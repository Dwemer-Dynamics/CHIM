<?php

/**
 * Lists metadata for published audio without reading file contents.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Storage;

use Chim\Drivers\Tts\Exception\TTSFileException;

final class AudioCacheInventory
{
    private const MAX_ENTRIES = 2000;
    private const MAX_ROWS = 300;

    /**
     * Scans a fixed, caller-owned cache directory, newest first within the inspected subset.
     *
     * @return array{state: 'complete'|'partial'|'unavailable', scanned: int, items: list<array{name: string, bytes: int, modified: int}>}
     */
    public static function scan(string $directory): array
    {
        $directory = rtrim($directory, '/\\');
        $items = [];
        $scanned = 0;
        $state = 'complete';
        foreach ([dirname($directory), $directory] as $path) {
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0040000) {
                return ['state' => 'unavailable', 'scanned' => 0, 'items' => []];
            }
        }
        $handle = @opendir($directory);
        if ($handle === false) {
            return ['state' => 'unavailable', 'scanned' => 0, 'items' => []];
        }

        $cache = new AudioCache($directory);
        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                if ($scanned === self::MAX_ENTRIES) {
                    $state = 'partial';
                    break;
                }
                ++$scanned;
                if (!str_ends_with(strtolower($name), '.wav') || preg_match('//u', $name) !== 1) {
                    continue;
                }
                try {
                    $path = $cache->getPath($name);
                } catch (TTSFileException) {
                    continue;
                }
                clearstatcache(true, $path);
                $stat = @lstat($path);
                if ($stat === false) {
                    $state = 'partial';
                    continue;
                }
                if (($stat['mode'] & 0170000) === 0100000) {
                    $items[] = ['name' => $name, 'bytes' => $stat['size'], 'modified' => $stat['mtime']];
                }
            }
        } finally {
            closedir($handle);
        }

        usort($items, static fn (array $a, array $b): int => ($b['modified'] <=> $a['modified']) ?: strcmp($a['name'], $b['name']));
        if (count($items) > self::MAX_ROWS) {
            $state = 'partial';
            $items = array_slice($items, 0, self::MAX_ROWS);
        }
        return ['state' => $state, 'scanned' => $scanned, 'items' => $items];
    }
}
