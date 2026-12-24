<?php

/**
 * The downloadable backup file: a plain ustar archive holding exactly manifest.json and database.dump.
 *
 * Tar keeps the two files together without recompressing the already compressed dump, can be streamed to the browser
 * without a temporary copy, and opens with any archive tool. Reading is strict: two regular files with those names,
 * each once, with valid header checksums and nothing else, so an old CHIM .sql dump or any other file is refused.
 */
declare(strict_types=1);

namespace Chim\Managers\DatabaseBackups;

use RuntimeException;

final class BackupArchive
{
    public const PLUGIN = '.chim-backup';

    private const BLOCK = 512;

    private const MANIFEST_MAX_BYTES = 65536;

    /** ustar stores sizes as 11 octal digits. */
    private const MAX_FILE_BYTES = 0o77777777777;

    /**
     * Writes the archive of one published backup folder to $out.
     *
     * @param resource $out
     */
    public static function write(string $folder, $out): void
    {
        foreach ([BackupStore::MANIFEST_FILE, BackupStore::DUMP_FILE] as $name) {
            $path = $folder . '/' . $name;
            $size = filesize($path);
            $in = @fopen($path, 'rb');
            if ($size === false || $in === false) {
                throw new RuntimeException('The backup files could not be read.');
            }
            fwrite($out, self::header($name, $size, (int) filemtime($path)));
            $copied = stream_copy_to_stream($in, $out);
            fclose($in);
            if ($copied !== $size) {
                throw new RuntimeException('The backup changed while it was being sent.');
            }
            $padding = (self::BLOCK - $size % self::BLOCK) % self::BLOCK;
            fwrite($out, str_repeat("\0", $padding));
        }
        fwrite($out, str_repeat("\0", self::BLOCK * 2));
    }

    /**
     * The exact byte length write() produces for a folder, for Content-Length.
     */
    public static function length(string $folder): int
    {
        $total = self::BLOCK * 2;
        foreach ([BackupStore::MANIFEST_FILE, BackupStore::DUMP_FILE] as $name) {
            $size = (int) filesize($folder . '/' . $name);
            $total += self::BLOCK + $size + (self::BLOCK - $size % self::BLOCK) % self::BLOCK;
        }

        return $total;
    }

    /**
     * Extracts an uploaded archive into an empty folder.
     *
     * @throws \InvalidArgumentException When the file is not a chim backup archive.
     */
    public static function extract(string $archive, string $folder): void
    {
        $in = @fopen($archive, 'rb');
        if ($in === false) {
            throw new RuntimeException('The uploaded file could not be read.');
        }
        try {
            $seen = [];
            while (true) {
                $header = fread($in, self::BLOCK);
                if ($header === false || strlen($header) !== self::BLOCK) {
                    throw new \InvalidArgumentException('The file ended before the archive was complete.');
                }
                if ($header === str_repeat("\0", self::BLOCK)) {
                    break;
                }
                [$name, $size] = self::readHeader($header);
                if (isset($seen[$name])) {
                    throw new \InvalidArgumentException('The archive holds ' . $name . ' twice.');
                }
                if ($name === BackupStore::MANIFEST_FILE && $size > self::MANIFEST_MAX_BYTES) {
                    throw new \InvalidArgumentException('The manifest in the archive is too large.');
                }
                $seen[$name] = true;
                $out = @fopen($folder . '/' . $name, 'xb');
                if ($out === false) {
                    throw new RuntimeException('The uploaded backup could not be unpacked.');
                }
                $copied = $size === 0 ? 0 : stream_copy_to_stream($in, $out, $size);
                fflush($out);
                fclose($out);
                @chmod($folder . '/' . $name, 0640);
                if ($copied !== $size) {
                    throw new \InvalidArgumentException('The file ended inside ' . $name . '.');
                }
                $padding = (self::BLOCK - $size % self::BLOCK) % self::BLOCK;
                if ($padding > 0 && strlen((string) fread($in, $padding)) !== $padding) {
                    throw new \InvalidArgumentException('The file ended before the archive was complete.');
                }
            }
            if (count($seen) !== 2) {
                throw new \InvalidArgumentException('The archive must hold manifest.json and database.dump.');
            }
        } finally {
            fclose($in);
        }
    }

    private static function header(string $name, int $size, int $mtime): string
    {
        if ($size > self::MAX_FILE_BYTES) {
            throw new RuntimeException('The backup is too large for the download format.');
        }
        $header = str_pad($name, 100, "\0")
            . sprintf('%07o', 0640) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%011o', $size) . "\0"
            . sprintf('%011o', max(0, $mtime)) . "\0"
            . '        '
            . '0'
            . str_repeat("\0", 100)
            . "ustar\0" . '00'
            . str_pad('chim', 32, "\0")
            . str_pad('chim', 32, "\0")
            . str_repeat("\0", 8) . str_repeat("\0", 8)
            . str_repeat("\0", 155)
            . str_repeat("\0", 12);
        $checksum = array_sum(array_map('ord', str_split($header)));

        return substr_replace($header, sprintf('%06o', $checksum) . "\0 ", 148, 8);
    }

    /**
     * @return array{0: string, 1: int} The file name and size.
     */
    private static function readHeader(string $header): array
    {
        if (substr($header, 257, 5) !== 'ustar') {
            throw new \InvalidArgumentException('This is not a chim backup file.');
        }
        $stored = trim(substr($header, 148, 8), " \0");
        $blank = substr_replace($header, '        ', 148, 8);
        if (preg_match('/\A[0-7]+\z/', $stored) !== 1 || octdec($stored) !== array_sum(array_map('ord', str_split($blank)))) {
            throw new \InvalidArgumentException('The archive header is damaged.');
        }
        $type = $header[156];
        $name = rtrim(substr($header, 0, 100), "\0");
        $prefix = rtrim(substr($header, 345, 155), "\0");
        if (($type !== '0' && $type !== "\0") || $prefix !== ''
            || !in_array($name, [BackupStore::MANIFEST_FILE, BackupStore::DUMP_FILE], true)) {
            throw new \InvalidArgumentException('The archive must hold only manifest.json and database.dump.');
        }
        $sizeField = trim(substr($header, 124, 12), " \0");
        if ($sizeField === '' || preg_match('/\A[0-7]+\z/', $sizeField) !== 1) {
            throw new \InvalidArgumentException('The archive header is damaged.');
        }

        return [$name, (int) octdec($sizeField)];
    }
}
