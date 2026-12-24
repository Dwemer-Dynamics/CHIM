<?php

/**
 * Tracks one speech request between open(), process(), and close() calls.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts;

use Chim\Drivers\Tts\Exception\TTSException;
use Chim\Drivers\Tts\Exception\TTSFileException;
use Chim\Drivers\Tts\Http\TTSHttpConnectionInterface;

final class TTSJob
{
    // Provider error replies are kept only up to this size, for the error message.
    private const MAX_ERROR_BODY_BYTES = 4096;

    private TTSJobState $state = TTSJobState::Open;
    /** @var resource|null */
    private $file = null;
    private bool $connectionClosed = false;
    private bool $fromCache = false;
    private int $bytesReceived = 0;
    private int $audioBytes = 0;
    private string $errorBody = '';
    private string $textBuffer = '';
    private ?string $audioPath = null;
    private ?TTSException $failure = null;
    private string $voiceUsed = '';
    /** @var array<string, string> Voice sample files the provider reads itself, with their digests. */
    private array $sampleDigests = [];
    private readonly float $startedAt;
    private float $lastActivityAt;
    private ?float $firstByteAt = null;
    private ?float $finishedAt = null;

    /**
     * Creates the job for a request whose connection has just been opened.
     *
     * The temporary file is where the audio is written while it arrives; it is
     * published under the cache key only once the whole reply is valid.
     *
     * @throws TTSFileException When the temporary file cannot be opened.
     */
    public function __construct(
        private readonly TTSRequest $request,
        private readonly ?TTSHttpConnectionInterface $connection,
        private readonly ?string $temporaryPath,
    ) {
        $this->startedAt = microtime(true);
        $this->lastActivityAt = $this->startedAt;

        if ($temporaryPath !== null) {
            $file = @fopen($temporaryPath, 'r+b');
            if ($file === false) {
                throw new TTSFileException("Unable to open the temporary audio file for \"{$request->cacheKey}\".");
            }
            $this->file = $file;
        }
    }

    /**
     * Creates a job that is already complete because the audio for its cache key exists.
     */
    public static function fromCache(TTSRequest $request, string $audioPath): self
    {
        $job = new self($request, null, null);
        $job->fromCache = true;
        $job->connectionClosed = true;
        $job->audioBytes = (int) @filesize($audioPath);
        $job->complete($audioPath);

        return $job;
    }

    /**
     * Records, for the log, which voice was sent to the provider, such as "alba" or "sample femalenord.wav".
     */
    public function setVoiceUsed(string $voiceUsed): void
    {
        $this->voiceUsed = $voiceUsed;
    }

    /**
     * Returns which voice was sent to the provider, or an empty text when the driver does not say.
     */
    public function getVoiceUsed(): string
    {
        return $this->voiceUsed;
    }

    /**
     * Records the voice sample files the provider reads by path, with the digests their cache key was made from.
     *
     * @param array<string, string> $sampleDigests Digest by file path.
     */
    public function setSampleDigests(array $sampleDigests): void
    {
        $this->sampleDigests = $sampleDigests;
    }

    /**
     * Returns the voice sample files the provider reads by path, with their digests.
     *
     * @return array<string, string>
     */
    public function getSampleDigests(): array
    {
        return $this->sampleDigests;
    }

    /**
     * Returns the request this job is producing audio for.
     */
    public function getRequest(): TTSRequest
    {
        return $this->request;
    }

    /**
     * Returns the cache key the audio will be published under.
     */
    public function getCacheKey(): string
    {
        return $this->request->cacheKey;
    }

    /**
     * Returns the connection delivering the provider reply, or null for a job served from the cache.
     */
    public function getConnection(): ?TTSHttpConnectionInterface
    {
        return $this->connection;
    }

    /**
     * Returns the file the audio is written to while it arrives, or null when there is none.
     */
    public function getTemporaryPath(): ?string
    {
        return $this->temporaryPath;
    }

    /**
     * Returns the current stage of the job.
     */
    public function getState(): TTSJobState
    {
        return $this->state;
    }

    /**
     * Returns whether the job has completed, failed, or been cancelled.
     */
    public function isComplete(): bool
    {
        return $this->state !== TTSJobState::Open;
    }

    /**
     * Returns the published audio file once the job has completed, or null before that.
     */
    public function getAudioPath(): ?string
    {
        return $this->audioPath;
    }

    /**
     * Returns the problem that made the job fail, or null when it has not failed.
     */
    public function getFailure(): ?TTSException
    {
        return $this->failure;
    }

    /**
     * Counts bytes that arrived from the provider and notes the time they arrived.
     *
     * The first arrival is also kept on its own, as the time the provider took to start answering.
     */
    public function recordReceived(int $byteCount): void
    {
        if ($byteCount > 0) {
            $this->bytesReceived += $byteCount;
            $this->lastActivityAt = microtime(true);
            $this->firstByteAt ??= $this->lastActivityAt;
        }
    }

    /**
     * Appends audio to the temporary file.
     *
     * @throws TTSFileException When the bytes cannot be written completely.
     */
    public function writeAudio(string $bytes): void
    {
        if ($bytes === '') {
            return;
        }

        if ($this->file === null || @fwrite($this->file, $bytes) !== strlen($bytes)) {
            throw new TTSFileException("Unable to write audio for \"{$this->request->cacheKey}\".");
        }

        $this->audioBytes += strlen($bytes);
    }

    /**
     * Overwrites the first bytes of the audio file, such as a header written before its sizes were known.
     *
     * Later writes still go to the end of the file.
     *
     * @throws TTSFileException When the bytes cannot be written.
     */
    public function overwriteStart(string $bytes): void
    {
        if (
            $this->file === null
            || fseek($this->file, 0) !== 0
            || @fwrite($this->file, $bytes) !== strlen($bytes)
            || fseek($this->file, 0, SEEK_END) !== 0
        ) {
            throw new TTSFileException("Unable to update the audio header for \"{$this->request->cacheKey}\".");
        }
    }

    /**
     * Returns how many audio bytes were written to the file.
     */
    public function getAudioBytes(): int
    {
        return $this->audioBytes;
    }

    /**
     * Keeps the start of a provider error reply, so it can explain the failure.
     */
    public function appendErrorBody(string $data): void
    {
        $room = self::MAX_ERROR_BODY_BYTES - strlen($this->errorBody);
        if ($room > 0) {
            $this->errorBody .= substr($data, 0, $room);
        }
    }

    /**
     * Returns the start of the provider error reply collected so far.
     */
    public function getErrorBody(): string
    {
        return $this->errorBody;
    }

    /**
     * Returns and clears text that arrived after the last complete line, for providers that send lines.
     */
    public function takeTextBuffer(): string
    {
        $text = $this->textBuffer;
        $this->textBuffer = '';

        return $text;
    }

    /**
     * Keeps an incomplete line until the rest of it arrives.
     */
    public function keepTextBuffer(string $text): void
    {
        $this->textBuffer = $text;
    }

    /**
     * Returns the seconds since the job was opened.
     */
    public function getSecondsSinceStart(): float
    {
        return microtime(true) - $this->startedAt;
    }

    /**
     * Returns the seconds since data last arrived from the provider.
     */
    public function getSecondsSinceActivity(): float
    {
        return microtime(true) - $this->lastActivityAt;
    }

    /**
     * Flushes and closes the temporary file. Safe to call more than once.
     *
     * @throws TTSFileException When buffered audio cannot be written to disk.
     */
    public function closeFile(): void
    {
        if ($this->file === null) {
            return;
        }

        $file = $this->file;
        $this->file = null;
        $flushed = fflush($file);
        if (!fclose($file) || !$flushed) {
            throw new TTSFileException("Unable to save the audio file for \"{$this->request->cacheKey}\".");
        }
    }

    /**
     * Releases the provider connection. Safe to call more than once.
     */
    public function closeConnection(): void
    {
        if ($this->connectionClosed) {
            return;
        }

        $this->connectionClosed = true;
        $this->connection?->close();
    }

    /**
     * Marks the job completed with the published audio file.
     */
    public function complete(string $audioPath): void
    {
        $this->state = TTSJobState::Completed;
        $this->audioPath = $audioPath;
        $this->finishedAt = microtime(true);
    }

    /**
     * Marks the job failed and keeps the reason for later diagnosis.
     */
    public function fail(TTSException $failure): void
    {
        $this->state = TTSJobState::Failed;
        $this->failure = $failure;
        $this->finishedAt = microtime(true);
    }

    /**
     * Marks an open job cancelled. A completed or failed job keeps its state.
     */
    public function cancel(): void
    {
        if ($this->state === TTSJobState::Open) {
            $this->state = TTSJobState::Cancelled;
            $this->finishedAt = microtime(true);
        }
    }

    /**
     * Returns a summary of the job's current state and transfer figures.
     */
    public function buildResult(): TTSProcessResult
    {
        return new TTSProcessResult(
            state: $this->state,
            cacheKey: $this->request->cacheKey,
            audioPath: $this->audioPath,
            httpStatus: $this->connection?->getStatusCode() ?? 0,
            bytesReceived: $this->bytesReceived,
            audioBytes: $this->audioBytes,
            durationSeconds: ($this->finishedAt ?? microtime(true)) - $this->startedAt,
            fromCache: $this->fromCache,
            firstByteSeconds: $this->firstByteAt === null ? null : $this->firstByteAt - $this->startedAt,
        );
    }
}
