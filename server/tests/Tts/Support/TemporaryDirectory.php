<?php

/**
 * Creates and removes scratch directories, so tests can use a real audio cache.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts\Support;

final class TemporaryDirectory
{
    /**
     * Creates a new empty directory and returns its path.
     */
    public static function create(): string
    {
        $path = sys_get_temp_dir() . '/chim-tts-test-' . bin2hex(random_bytes(6));
        mkdir($path, 0775, true);

        return $path;
    }

    /**
     * Removes a directory and everything in it, including hidden temporary files.
     */
    public static function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entryPath = "{$path}/{$entry}";
            is_dir($entryPath) ? self::remove($entryPath) : unlink($entryPath);
        }
        rmdir($path);
    }

    /**
     * Returns the names of all files in a directory, hidden ones included, sorted.
     *
     * @return array<int, string>
     */
    public static function listFiles(string $path): array
    {
        $files = array_values(array_diff(scandir($path), ['.', '..']));
        sort($files);

        return $files;
    }
}
