<?php

/**
 * Publishes finished audio files in one directory, never exposing partly written files.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Storage;

use Chim\Drivers\Tts\Exception\TTSFileException;

final class AudioCache implements AudioCacheInterface
{
    // Leaves room for the temporary file's prefix and suffix within the usual 255-byte name limit.
    private const MAX_KEY_LENGTH = 200;
    private const TEMPORARY_SUFFIX = '.part';

    private readonly string $directory;

    /**
     * Creates the cache for a directory, which is created on first use when it does not exist.
     */
    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/');
    }

    /**
     * Returns the cache directory used by the application.
     */
    public static function getDefaultDirectory(): string
    {
        return dirname(__DIR__, 3) . '/cache/audio';
    }

    /**
     * Returns the absolute path of the audio file for a cache key.
     */
    public function getPath(string $cacheKey): string
    {
        $this->checkKey($cacheKey);

        return $this->directory . '/' . $cacheKey;
    }

    /**
     * Returns whether audio for the cache key has been published.
     */
    public function exists(string $cacheKey): bool
    {
        return is_file($this->getPath($cacheKey));
    }

    /**
     * Creates an empty temporary file with a random name in the cache directory.
     *
     * The name starts with a dot so directory listings of audio skip it, and the
     * file is created exclusively, so two jobs can never share one.
     */
    public function createTemporaryFile(string $cacheKey): string
    {
        $this->checkKey($cacheKey);
        $this->createDirectory();

        $temporaryPath = $this->directory . '/.' . $cacheKey . '.' . bin2hex(random_bytes(8)) . self::TEMPORARY_SUFFIX;
        $file = @fopen($temporaryPath, 'xb');
        if ($file === false) {
            throw new TTSFileException("Unable to create a temporary audio file for \"{$cacheKey}\".");
        }
        fclose($file);

        return $temporaryPath;
    }

    /**
     * Publishes a finished temporary file under the cache key.
     *
     * A replacing publish uses rename(), which swaps the file in one step. A
     * non-replacing publish uses link(), which fails instead of overwriting when
     * another job published the same key first; that file is then kept.
     */
    public function publish(string $temporaryPath, string $cacheKey, bool $replaceExisting): string
    {
        $this->checkTemporaryPath($temporaryPath);
        $finalPath = $this->getPath($cacheKey);

        if ($replaceExisting) {
            if (!@rename($temporaryPath, $finalPath)) {
                $this->discard($temporaryPath);
                throw new TTSFileException("Unable to publish the audio file \"{$cacheKey}\".");
            }

            return $finalPath;
        }

        $linked = @link($temporaryPath, $finalPath);
        $this->discard($temporaryPath);
        if (!$linked && !is_file($finalPath)) {
            throw new TTSFileException("Unable to publish the audio file \"{$cacheKey}\".");
        }

        return $finalPath;
    }

    /**
     * Removes a temporary file. Does nothing when it is already gone.
     */
    public function discard(string $temporaryPath): void
    {
        $this->checkTemporaryPath($temporaryPath);
        if (is_file($temporaryPath) && !@unlink($temporaryPath)) {
            throw new TTSFileException('Unable to remove a temporary audio file.');
        }
    }

    /**
     * Rejects keys that are not plain file names, so audio can never be written outside the directory.
     *
     * @throws TTSFileException
     */
    private function checkKey(string $cacheKey): void
    {
        $problem = match (true) {
            $cacheKey === '' => 'is empty',
            strlen($cacheKey) > self::MAX_KEY_LENGTH => 'is longer than ' . self::MAX_KEY_LENGTH . ' characters',
            strpbrk($cacheKey, "/\\") !== false => 'contains a path separator',
            str_contains($cacheKey, '..') => 'contains ".."',
            str_starts_with($cacheKey, '.') => 'starts with a dot',
            preg_match('/[\x00-\x1f\x7f]/', $cacheKey) === 1 => 'contains control characters',
            default => null,
        };

        if ($problem !== null) {
            throw new TTSFileException("The audio cache key {$problem}; use a plain file name such as \"3f2a9c.wav\".");
        }
    }

    /**
     * Makes sure a path to remove or publish is one of this cache's temporary files.
     *
     * @throws TTSFileException
     */
    private function checkTemporaryPath(string $temporaryPath): void
    {
        if (
            dirname($temporaryPath) !== $this->directory
            || !str_starts_with(basename($temporaryPath), '.')
            || !str_ends_with($temporaryPath, self::TEMPORARY_SUFFIX)
        ) {
            throw new TTSFileException('The file is not a temporary file of this audio cache.');
        }
    }

    /**
     * Creates the cache directory when it does not exist yet.
     *
     * @throws TTSFileException
     */
    private function createDirectory(): void
    {
        if (is_dir($this->directory)) {
            return;
        }

        if (!@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new TTSFileException('Unable to create the audio cache directory.');
        }
    }
}
