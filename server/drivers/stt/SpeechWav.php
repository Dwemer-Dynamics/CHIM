<?php

/**
 * Checks a push-to-talk recording before any provider sees it: exactly one canonical 16 kHz mono 16-bit WAV.
 *
 * Only the 44-byte layout the DLL writes is accepted (RIFF, a 16-byte PCM fmt chunk,
 * one data chunk that ends the file), so no other chunk, trailing byte or size
 * mismatch can hide in an upload.
 */
declare(strict_types=1);

namespace Chim\Drivers\Stt;

use InvalidArgumentException;

final class SpeechWav
{
    public const SAMPLE_RATE = 16000;
    public const HEADER_BYTES = 44;
    public const BYTES_PER_SECOND = 32000;
    public const MIN_SECONDS = 0.3;
    public const MAX_SECONDS = 15;
    // The largest body the speech route reads: the header plus MAX_SECONDS of samples.
    public const MAX_BYTES = self::HEADER_BYTES + self::MAX_SECONDS * self::BYTES_PER_SECOND;
    // A recording whose loudest sample stays below this (about -44 dBFS) is silence; the DLL uses the same value.
    public const SILENCE_PEAK = 200;

    // Bytes of samples examined at a time while looking for sound, to keep memory small.
    private const SCAN_BYTES = 32768;

    /**
     * Keeps the facts read from a validated recording; use fromBytes().
     */
    private function __construct(
        public readonly float $seconds,
        private readonly bool $silent,
    ) {
    }

    /**
     * Validates a WAV body and returns what the route needs to know about it.
     *
     * @throws InvalidArgumentException When the body is not exactly a canonical
     *     16 kHz mono 16-bit PCM WAV of MIN_SECONDS to MAX_SECONDS.
     */
    public static function fromBytes(string $bytes): self
    {
        $length = strlen($bytes);
        if ($length < self::HEADER_BYTES || $length > self::MAX_BYTES) {
            throw new InvalidArgumentException('The recording is empty, truncated or too long.');
        }

        $header = unpack(
            'a4riff/Vsize/a4wave/a4fmt/VfmtSize/vformat/vchannels/VsampleRate/VbyteRate/vblockAlign/vbits/a4data/VdataSize',
            $bytes
        );
        $expected = [
            'riff' => 'RIFF',
            'size' => $length - 8,
            'wave' => 'WAVE',
            'fmt' => 'fmt ',
            'fmtSize' => 16,
            'format' => 1,
            'channels' => 1,
            'sampleRate' => self::SAMPLE_RATE,
            'byteRate' => self::BYTES_PER_SECOND,
            'blockAlign' => 2,
            'bits' => 16,
            'data' => 'data',
            'dataSize' => $length - self::HEADER_BYTES,
        ];
        foreach ($expected as $field => $value) {
            if (!is_array($header) || ($header[$field] ?? null) !== $value) {
                throw new InvalidArgumentException('The recording must be a plain 16 kHz mono 16-bit PCM WAV.');
            }
        }

        $dataSize = $length - self::HEADER_BYTES;
        $seconds = $dataSize / self::BYTES_PER_SECOND;
        if ($dataSize % 2 !== 0 || $seconds < self::MIN_SECONDS || $seconds > self::MAX_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'The recording must last %.1f to %d seconds.',
                self::MIN_SECONDS,
                self::MAX_SECONDS
            ));
        }

        return new self($seconds, !self::hasSound($bytes, self::HEADER_BYTES));
    }

    /**
     * Returns whether the recording holds no sound loud enough to be speech.
     */
    public function isSilent(): bool
    {
        return $this->silent;
    }

    /**
     * Scan raw PCM or skip a WAV header. Looks for one sample at or above SILENCE_PEAK, stopping at the first one found.
     *
     * Samples are signed 16-bit little-endian; unpack('v') reads them unsigned, so
     * values above 32767 are folded back to their negative value.
     */
    public static function hasSound(string $bytes, int $start = 0): bool
    {
        $length = strlen($bytes);
        for ($offset = $start; $offset < $length; $offset += self::SCAN_BYTES) {
            $samples = unpack('v*', substr($bytes, $offset, self::SCAN_BYTES));
            foreach ($samples === false ? [] : $samples as $sample) {
                $value = $sample > 32767 ? $sample - 65536 : $sample;
                if (abs($value) >= self::SILENCE_PEAK) {
                    return true;
                }
            }
        }

        return false;
    }
}
