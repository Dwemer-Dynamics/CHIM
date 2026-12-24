<?php

/** One NPC line whose voice is being generated: started by NpcDialogueAudio::start() and collected with finish(). */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\TTSJob;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Throwable;

final class PendingNpcAudio
{
    private bool $closed = false;

    /**
     * Holds a TTS job that was already sent to the provider, so it generates while the caller does other work.
     */
    public function __construct(
        private readonly TTSWrapper $tts,
        private readonly TTSJob $job,
        private readonly ?VoiceFilter $voiceFilter,
        private readonly string $voiceFilterId,
        private readonly string $requestId,
    ) {
    }

    /**
     * Waits for the line's audio, applies the voice filter and returns the cache payload of the dialogue result.
     *
     * The job is closed in every case. A failed filter sends the dry audio, as before.
     *
     * @return array{cache_key: string, audio_path: string, audio_bytes: int, from_cache: bool}
     * @throws TTSException When the provider produced no completed audio file.
     */
    public function finish(): array
    {
        try {
            $result = $this->tts->process($this->job);
            if (!$result->isCompleted() || $result->audioPath === null) {
                throw new TTSException('TTS synthesis did not produce a completed audio file.');
            }
        } finally {
            $this->close();
        }
        if ($this->voiceFilter !== null && $this->voiceFilterId !== VoiceFilterCatalog::NONE) {
            try {
                $result = $this->voiceFilter->apply($result, $this->voiceFilterId);
            } catch (Throwable $failure) {
                Logger::log(Logger::ERROR, 'NpcDialogueAudio',
                    "Request {$this->requestId}: voice filter \"{$this->voiceFilterId}\" failed (" . $failure::class . '), sending dry audio.');
            }
        }

        return [
            'cache_key' => $result->cacheKey,
            'audio_path' => $result->audioPath,
            'audio_bytes' => $result->audioBytes,
            'from_cache' => $result->fromCache,
        ];
    }

    /**
     * Returns without waiting whether finish() would now return at once: the provider's reply has fully arrived,
     * the job ended or was served from the cache. Only the voice filter may still run in finish().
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
     * A line dropped before its audio was collected (cancelled reply, failure) still releases its job.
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
