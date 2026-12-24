<?php

/** The player's line whose voice is being generated while the NPC reply is prepared; collected with finish(). */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\TTSJob;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Managers\ConfigManager\ConfigManager;
use Throwable;

final class PendingPlayerAudio
{
    private bool $closed = false;

    /**
     * Holds a player TTS job that was already sent to the provider, so it generates while the caller does other work.
     */
    public function __construct(
        private readonly TTSWrapper $tts,
        private readonly TTSJob $job,
        private readonly string $requestId,
    ) {
    }

    /**
     * Waits for the player's audio, applies the player's voice filter and returns the cache payload of the line.
     *
     * The job is closed in every case. A failed filter keeps the dry audio, as PlayerVoiceFilter does.
     *
     * @return array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool}
     * @throws TTSException When the provider produced no completed audio file.
     */
    public function finish(): array
    {
        try {
            $result = $this->tts->process($this->job);
            if (!$result->isCompleted() || $result->audioPath === null) {
                throw new TTSException('Player TTS synthesis did not produce a completed audio file.');
            }
        } finally {
            $this->close();
        }
        // The player's voice filter, if any, gives the delivered file; a failed filter keeps the dry one.
        $result = PlayerVoiceFilter::apply($result, ConfigManager::getPlayerTtsFilterPreset(), requestId: $this->requestId);

        // Describes the delivered file: the filtered copy under its own key, or the dry file under the driver's effective key.
        return [
            'cache_key' => $result->cacheKey,
            'audio_path' => $result->audioPath,
            'audio_bytes' => $result->audioBytes,
            'from_cache' => $result->fromCache,
        ];
    }

    /**
     * Returns without waiting whether finish() would now return at once: the provider's reply has fully arrived,
     * the job ended or was served from the cache. Only the player's voice filter may still run in finish().
     */
    public function isReady(): bool
    {
        if ($this->closed || $this->job->isComplete()) {
            return true;
        }
        $connection = $this->job->getConnection();

        return $connection === null || $connection->poll();
    }

    /**
     * Drops the job: its connection is released and its temporary file removed. Safe to call more than once.
     */
    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->tts->close($this->job);
    }

    /**
     * A player line dropped before its audio was collected (cancelled turn, failure) still releases its job.
     */
    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable) {
            // Nothing can be reported from a destructor; the job is gone either way.
        }
    }
}
