<?php

/**
 * Makes a filtered copy of finished speech with one of the catalogue's voice filters.
 *
 * Works for every provider: it starts from a completed result in the audio
 * cache, whatever made it. The original ("dry") file is only read. It is
 * copied once into a temporary file of the cache, and both the filter key and
 * ffmpeg use that copy, so a file replaced meanwhile cannot mix two versions.
 * The filtered file is published under its own key, made from the dry key, a
 * digest of the dry bytes, the filter, its graph and the catalogue revision.
 * New dry audio under the same key therefore gets a new filtered file, and
 * nothing is ever marked, renamed over or written next to the dry file.
 *
 * ffmpeg runs through FfmpegProcess (no shell, a time limit) on the cache's
 * own temporary files, with a size limit on what it writes. The result must
 * be mono 16-bit PCM at 24 kHz, which the game's lip sync reads. Every failure
 * throws and publishes nothing; whether to deliver the dry audio instead is the
 * caller's decision.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Audio;

use Chim\Drivers\Tts\Exception\TTSFileException;
use Chim\Drivers\Tts\Storage\AudioCacheInterface;
use Chim\Drivers\Tts\TTSJobState;
use Chim\Drivers\Tts\TTSProcessResult;
use InvalidArgumentException;
use UnexpectedValueException;

final class VoiceFilter
{
    // The largest dry file filtered: the default reply limit of a speech request (TTSRequest::$maxResponseBytes).
    public const MAX_INPUT_BYTES = 16777216;
    // Slower filters lengthen speech and echoes add a tail; twice the input limit leaves room for both.
    public const DEFAULT_MAX_OUTPUT_BYTES = 33554432;
    public const DEFAULT_TIMEOUT_SECONDS = 10.0;
    public const SAMPLE_RATE = 24000;
    // Change when the key's contents or the fixed ffmpeg options below change.
    private const IDENTITY_VERSION = 'tts-filter-1';
    private const COPY_CHUNK_BYTES = 65536;
    // Wobble: a slow pitch drift and volume sway, scaled by the 0 to 1 wobble value.
    private const WOBBLE_PITCH_HZ = 1.6;
    private const WOBBLE_MAX_PITCH_DEPTH = 0.45;
    private const WOBBLE_VOLUME_HZ = 2.4;
    private const WOBBLE_MAX_VOLUME_DEPTH = 0.2;
    // Muffle: the low-pass cut-off just above muffle 0 and at muffle 1.
    private const MUFFLE_OPEN_HZ = 9000.0;
    private const MUFFLE_CLOSED_HZ = 2200.0;

    /**
     * Creates the filter for an audio cache; the dry and filtered files both live in it.
     */
    public function __construct(
        private readonly AudioCacheInterface $cache,
        private readonly string $ffmpeg = 'ffmpeg',
        private readonly float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly int $maxOutputBytes = self::DEFAULT_MAX_OUTPUT_BYTES,
    ) {
        if ($timeoutSeconds <= 0 || $maxOutputBytes <= 44) {
            throw new InvalidArgumentException('The voice filter time limit and output size limit must be positive.');
        }
    }

    /**
     * Returns the result for the speech with the filter applied, or the dry result itself for "none".
     *
     * The returned result names the filtered file (its cache key, path and
     * size); "fromCache" says whether that file had already been made.
     *
     * @param string $filterId A VoiceFilterCatalog ID; normalize stored values first.
     * @throws InvalidArgumentException When the ID is unknown or the result is not completed audio of this cache.
     * @throws TTSFileException When the dry file cannot be read or used, or ffmpeg fails, runs too long or writes bad audio.
     */
    public function apply(TTSProcessResult $dry, string $filterId): TTSProcessResult
    {
        $graph = VoiceFilterCatalog::graph($filterId);
        if ($filterId === VoiceFilterCatalog::NONE) {
            return $dry;
        }

        return $this->applyGraph($dry, $filterId, $graph);
    }

    /**
     * Returns the speech at another tempo, pitch, wobble and muffle, or the dry result itself when all are unchanged.
     *
     * The graph is built here from the four numbers only, never from text. Pitch moves the voice by semitones and keeps
     * its length; tempo then changes the length and keeps the pitch. Wobble adds a slow pitch drift and volume sway
     * (a drunk slur); muffle closes a low-pass filter from 9 kHz down to 2.2 kHz.
     *
     * @param float $tempo 0.5 to 2.0; 1.0 keeps the speed.
     * @param float $pitch -12 to 12 semitones; 0 keeps the pitch.
     * @param float $wobble 0 to 1; 0 adds none.
     * @param float $muffle 0 to 1; 0 adds none.
     * @throws InvalidArgumentException When a value is out of range or the result is not completed audio of this cache.
     * @throws TTSFileException When the dry file cannot be read or used, or ffmpeg fails, runs too long or writes bad audio.
     */
    public function applyVoiceParams(TTSProcessResult $dry, float $tempo, float $pitch, float $wobble = 0.0, float $muffle = 0.0): TTSProcessResult
    {
        if ($tempo < 0.5 || $tempo > 2.0 || $pitch < -12.0 || $pitch > 12.0
            || $wobble < 0.0 || $wobble > 1.0 || $muffle < 0.0 || $muffle > 1.0) {
            throw new InvalidArgumentException('Tempo is 0.5 to 2.0, pitch is -12 to 12 semitones, and wobble and muffle are 0 to 1.');
        }
        $filters = [];
        if (abs($pitch) >= 0.01) {
            // Resampling raises the pitch by the ratio and shortens the speech by it; atempo gives the length back.
            $ratio = 2 ** ($pitch / 12);
            $filters[] = sprintf('asetrate=%d', (int) round(self::SAMPLE_RATE * $ratio));
            $filters[] = 'aresample=' . self::SAMPLE_RATE;
            $filters[] = sprintf('atempo=%.4F', 1 / $ratio);
        }
        if (abs($tempo - 1.0) >= 0.001) {
            $filters[] = sprintf('atempo=%.4F', $tempo);
        }
        if ($wobble >= 0.01) {
            $filters[] = sprintf('vibrato=f=%.2F:d=%.4F', self::WOBBLE_PITCH_HZ, self::WOBBLE_MAX_PITCH_DEPTH * $wobble);
            $filters[] = sprintf('tremolo=f=%.2F:d=%.4F', self::WOBBLE_VOLUME_HZ, self::WOBBLE_MAX_VOLUME_DEPTH * $wobble);
        }
        if ($muffle >= 0.01) {
            // Geometric steps sound even: each tenth of muffle lowers the cut-off by the same ratio.
            $cutoff = self::MUFFLE_OPEN_HZ * (self::MUFFLE_CLOSED_HZ / self::MUFFLE_OPEN_HZ) ** $muffle;
            $filters[] = sprintf('lowpass=f=%d', (int) round($cutoff));
        }
        if ($filters === []) {
            return $dry;
        }
        // asetrate reads the input's rate as 24 kHz, so the input is brought to it first.
        array_unshift($filters, 'aresample=' . self::SAMPLE_RATE);

        return $this->applyGraph($dry, 'voice-params', implode(',', $filters));
    }

    /**
     * Runs one filter graph over completed speech and publishes the result under its own key.
     *
     * @throws InvalidArgumentException When the result is not completed audio of this cache.
     * @throws TTSFileException When the dry file cannot be read or used, or ffmpeg fails, runs too long or writes bad audio.
     */
    private function applyGraph(TTSProcessResult $dry, string $filterId, string $graph): TTSProcessResult
    {
        if (!$dry->isCompleted() || $dry->audioPath === null) {
            throw new InvalidArgumentException('Only completed speech can be filtered.');
        }
        if ($dry->audioPath !== $this->cache->getPath($dry->cacheKey)) {
            throw new InvalidArgumentException('The speech to filter is not a file of this audio cache.');
        }

        $started = microtime(true);
        $inputPath = $this->cache->createTemporaryFile($dry->cacheKey);
        $outputPath = null;
        try {
            [$digest, $sourceBytes] = $this->copySource($dry->audioPath, $inputPath);
            $this->checkWav($inputPath, self::MAX_INPUT_BYTES, 'The speech to filter');

            $cacheKey = $this->buildCacheKey($dry->cacheKey, $digest, $sourceBytes, $filterId, $graph);
            if ($this->cache->exists($cacheKey)) {
                return $this->buildResult($dry, $cacheKey, $this->cache->getPath($cacheKey), $started, true);
            }

            $outputPath = $this->cache->createTemporaryFile($cacheKey);
            $this->runFfmpeg($inputPath, $outputPath, $graph, $filterId);
            $format = $this->checkWav($outputPath, $this->maxOutputBytes - 1, "The \"{$filterId}\" voice filter output");
            if ($format['format'] !== PcmWavValidator::FORMAT_PCM || $format['extensible'] || $format['channels'] !== 1 || $format['bits'] !== 16 || $format['rate'] !== self::SAMPLE_RATE) {
                throw new TTSFileException("The \"{$filterId}\" voice filter did not produce mono 16-bit PCM at " . self::SAMPLE_RATE . ' Hz.');
            }

            $path = $this->cache->publish($outputPath, $cacheKey, false);

            return $this->buildResult($dry, $cacheKey, $path, $started, false);
        } finally {
            $this->cache->discard($inputPath);
            if ($outputPath !== null) {
                $this->cache->discard($outputPath);
            }
        }
    }

    /**
     * Copies the dry file into the temporary input file and returns the copy's SHA-256 and size.
     *
     * The file is read through one handle, so a file replaced meanwhile is
     * read whole, either the old one or the new one.
     *
     * @return array{0: string, 1: int}
     * @throws TTSFileException When the file cannot be read or is larger than MAX_INPUT_BYTES.
     */
    private function copySource(string $sourcePath, string $inputPath): array
    {
        $source = @fopen($sourcePath, 'rb');
        if ($source === false) {
            throw new TTSFileException('The speech to filter could not be read.');
        }
        $target = @fopen($inputPath, 'wb');
        if ($target === false) {
            fclose($source);
            throw new TTSFileException('Unable to write the speech to filter.');
        }

        try {
            $hash = hash_init('sha256');
            $bytes = 0;
            while (!feof($source)) {
                $chunk = fread($source, self::COPY_CHUNK_BYTES);
                if ($chunk === false) {
                    throw new TTSFileException('The speech to filter could not be read.');
                }
                $bytes += strlen($chunk);
                if ($bytes > self::MAX_INPUT_BYTES) {
                    throw new TTSFileException('The speech to filter is larger than ' . self::MAX_INPUT_BYTES . ' bytes.');
                }
                hash_update($hash, $chunk);
                if (fwrite($target, $chunk) !== strlen($chunk)) {
                    throw new TTSFileException('Unable to write the speech to filter.');
                }
            }

            return [hash_final($hash), $bytes];
        } finally {
            fclose($source);
            fclose($target);
        }
    }

    /**
     * Checks a file is one complete PCM or float WAV of at most $maxBytes and returns its format.
     *
     * @return array{format: int, extensible: bool, channels: int, rate: int, bits: int, dataOffset: int, dataBytes: int}
     * @throws TTSFileException
     */
    private function checkWav(string $path, int $maxBytes, string $subject): array
    {
        try {
            return PcmWavValidator::check($path, $maxBytes);
        } catch (UnexpectedValueException $exception) {
            throw new TTSFileException("{$subject} is not usable: {$exception->getMessage()}.", 0, $exception);
        }
    }

    /**
     * Runs the filter graph over the input copy and writes 24 kHz mono 16-bit WAV to the output file.
     *
     * "-fs" stops ffmpeg once it has written the output limit, so a file that
     * reaches the limit is refused rather than published cut.
     *
     * @throws TTSFileException
     */
    private function runFfmpeg(string $inputPath, string $outputPath, string $graph, string $filterId): void
    {
        // "file:" keeps ffmpeg from reading anything in the cache path as a protocol name.
        $exitCode = FfmpegProcess::run($this->ffmpeg, [
            '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'wav', '-i', 'file:' . $inputPath,
            '-af', $graph,
            '-ac', '1', '-ar', (string) self::SAMPLE_RATE, '-c:a', 'pcm_s16le',
            '-map_metadata', '-1', '-fflags', '+bitexact', '-flags:a', '+bitexact',
            '-fs', (string) $this->maxOutputBytes,
            '-f', 'wav', 'file:' . $outputPath,
        ], $this->timeoutSeconds, "apply the \"{$filterId}\" voice filter");
        if ($exitCode !== 0) {
            throw new TTSFileException("ffmpeg could not apply the \"{$filterId}\" voice filter (exit code {$exitCode}).");
        }
        clearstatcache(true, $outputPath);
        $size = @filesize($outputPath);
        if ($size === false || $size >= $this->maxOutputBytes) {
            throw new TTSFileException("The \"{$filterId}\" voice filter output reached the {$this->maxOutputBytes}-byte limit.");
        }
    }

    /**
     * Returns the filtered file's cache key: the SHA-256 of everything that decides its audio.
     */
    private function buildCacheKey(string $sourceKey, string $sourceDigest, int $sourceBytes, string $filterId, string $graph): string
    {
        $identity = json_encode([
            'version' => self::IDENTITY_VERSION,
            'source_cache_key' => $sourceKey,
            'source_sha256' => $sourceDigest,
            'source_bytes' => $sourceBytes,
            'filter' => $filterId,
            'revision' => VoiceFilterCatalog::REVISION,
            'graph' => $graph,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return hash('sha256', $identity) . '.wav';
    }

    /**
     * Returns a completed result for the filtered file, keeping the dry result's transfer figures.
     */
    private function buildResult(TTSProcessResult $dry, string $cacheKey, string $path, float $started, bool $fromCache): TTSProcessResult
    {
        clearstatcache(true, $path);
        $bytes = @filesize($path);
        if ($bytes === false) {
            throw new TTSFileException('The filtered speech could not be read.');
        }

        return new TTSProcessResult(
            state: TTSJobState::Completed,
            cacheKey: $cacheKey,
            audioPath: $path,
            httpStatus: $dry->httpStatus,
            bytesReceived: $dry->bytesReceived,
            audioBytes: $bytes,
            durationSeconds: $dry->durationSeconds + (microtime(true) - $started),
            fromCache: $fromCache,
            firstByteSeconds: $dry->firstByteSeconds,
        );
    }
}
