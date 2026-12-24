<?php

/**
 * Stores finished audio files under caller-chosen cache keys, so tests can replace the filesystem.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Storage;

use Chim\Drivers\Tts\Exception\TTSFileException;

interface AudioCacheInterface
{
    /**
     * Returns the absolute path of the audio file for a cache key.
     *
     * @throws TTSFileException When the key is not a plain file name.
     */
    public function getPath(string $cacheKey): string;

    /**
     * Returns whether audio for the cache key has been published.
     *
     * @throws TTSFileException When the key is not a plain file name.
     */
    public function exists(string $cacheKey): bool;

    /**
     * Creates an empty, uniquely named temporary file next to where the audio will be published.
     *
     * @throws TTSFileException When the key is unsafe or the file cannot be created.
     */
    public function createTemporaryFile(string $cacheKey): string;

    /**
     * Moves a finished temporary file to the cache key in one step and returns the published path.
     *
     * Without replacement, an existing file is kept and the temporary file is
     * removed: the audio for that key was already produced.
     *
     * @throws TTSFileException When the file cannot be published.
     */
    public function publish(string $temporaryPath, string $cacheKey, bool $replaceExisting): string;

    /**
     * Removes a temporary file. Does nothing when it is already gone.
     *
     * @throws TTSFileException When the file exists but cannot be removed.
     */
    public function discard(string $temporaryPath): void;
}
