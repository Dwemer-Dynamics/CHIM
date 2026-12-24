<?php

/**
 * Rewrites a checked 32-bit float WAV file, in place, as canonical 16-bit PCM WAV.
 *
 * CHIM reads lip sync only from WAV format tag 1 at 16 bits, while torchaudio
 * saves float tensors as 32-bit float. The result is a 44-byte header (format
 * tag 1, same sample rate and channels) followed by the converted samples;
 * other chunks, such as "fact" or "LIST", are dropped. Samples are clamped to
 * -1..1 and NaN or infinite samples are refused.
 *
 * The file is converted a block at a time. Each 4-byte sample becomes 2 bytes
 * and the samples start no earlier than byte 44, so the output never overtakes
 * the input still to be read. The file must be private to the caller, such as
 * an unpublished temporary file: a failure leaves it half rewritten.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Audio;

use UnexpectedValueException;

final class Float32WavNormalizer
{
    private const HEADER_BYTES = 44;
    private const SAMPLES_PER_BLOCK = 16384;

    /**
     * Converts the file described by $format, as returned by PcmWavValidator::check().
     *
     * @param array{format: int, extensible: bool, channels: int, rate: int, bits: int, dataOffset: int, dataBytes: int} $format
     * @throws UnexpectedValueException When the file is not 32-bit float, holds NaN or infinity, or cannot be rewritten.
     */
    public static function toPcm16(string $path, array $format): void
    {
        if ($format['format'] !== PcmWavValidator::FORMAT_FLOAT || $format['bits'] !== 32 || $format['dataOffset'] < self::HEADER_BYTES) {
            throw new UnexpectedValueException('only 32-bit float audio can be converted to 16-bit PCM');
        }

        $file = @fopen($path, 'r+b');
        if ($file === false) {
            throw new UnexpectedValueException('the audio file could not be converted');
        }

        try {
            $samples = intdiv($format['dataBytes'], 4);
            for ($done = 0; $done < $samples; $done += $count) {
                $count = min(self::SAMPLES_PER_BLOCK, $samples - $done);
                $floats = self::readAt($file, $format['dataOffset'] + $done * 4, $count * 4);
                self::writeAt($file, self::HEADER_BYTES + $done * 2, self::convert($floats));
            }

            $channels = $format['channels'];
            $dataBytes = $samples * 2;
            $header = 'RIFF' . pack('V', 36 + $dataBytes) . 'WAVEfmt '
                . pack('VvvVVvv', 16, PcmWavValidator::FORMAT_PCM, $channels, $format['rate'], $format['rate'] * $channels * 2, $channels * 2, 16)
                . 'data' . pack('V', $dataBytes);
            self::writeAt($file, 0, $header);
            if (!ftruncate($file, self::HEADER_BYTES + $dataBytes) || !fflush($file)) {
                throw new UnexpectedValueException('the audio file could not be converted');
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * Turns little-endian 32-bit floats into little-endian 16-bit integers.
     *
     * @throws UnexpectedValueException When a sample is NaN or infinite.
     */
    private static function convert(string $floats): string
    {
        $values = unpack('g*', $floats);
        foreach ($values as $index => $value) {
            if (!is_finite($value)) {
                throw new UnexpectedValueException('the audio holds samples that are not numbers');
            }
            $values[$index] = (int) round(max(-1.0, min(1.0, $value)) * 32767);
        }

        return pack('v*', ...$values);
    }

    /**
     * Reads exactly $length bytes at $offset.
     *
     * @param resource $file
     * @throws UnexpectedValueException
     */
    private static function readAt($file, int $offset, int $length): string
    {
        $bytes = fseek($file, $offset) === 0 ? fread($file, $length) : false;
        if (!is_string($bytes) || strlen($bytes) !== $length) {
            throw new UnexpectedValueException('the audio file could not be converted');
        }

        return $bytes;
    }

    /**
     * Writes all of $bytes at $offset.
     *
     * @param resource $file
     * @throws UnexpectedValueException
     */
    private static function writeAt($file, int $offset, string $bytes): void
    {
        if (fseek($file, $offset) !== 0 || @fwrite($file, $bytes) !== strlen($bytes)) {
            throw new UnexpectedValueException('the audio file could not be converted');
        }
    }
}
