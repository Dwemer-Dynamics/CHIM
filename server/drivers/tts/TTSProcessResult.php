<?php

/**
 * Reports how a speech job ended: its state, the published audio file, and transfer figures.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

final class TTSProcessResult
{
    /**
     * Creates the result. The audio path is set only when the job completed.
     *
     * Bytes received counts everything the provider sent; audio bytes counts what
     * was written to the audio file, which differs for providers that wrap audio in JSON.
     * First byte seconds is how long the provider took to start answering; it is null
     * when nothing arrived, as for audio served from the cache.
     */
    public function __construct(
        public readonly TTSJobState $state,
        public readonly string $cacheKey,
        public readonly ?string $audioPath,
        public readonly int $httpStatus,
        public readonly int $bytesReceived,
        public readonly int $audioBytes,
        public readonly float $durationSeconds,
        public readonly bool $fromCache,
        public readonly ?float $firstByteSeconds = null,
    ) {
    }

    /**
     * Returns whether the audio file is ready to be played.
     */
    public function isCompleted(): bool
    {
        return $this->state === TTSJobState::Completed;
    }
}
