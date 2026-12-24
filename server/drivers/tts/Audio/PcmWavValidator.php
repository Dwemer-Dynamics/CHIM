<?php

/**
 * Checks that a file is one complete, uncompressed (integer or float PCM) WAV file.
 *
 * The RIFF chunks are walked one by one, so extra chunks such as "LIST" or
 * "fact" written by audio libraries are allowed. Every declared size must fit
 * the file exactly, odd chunks must carry their pad byte, and the file must end
 * where the RIFF header says. A cut or padded reply is therefore refused rather
 * than played. Only the chunk headers and the format chunk are read, and the
 * number of chunks is limited, so a hostile file costs little to check.
 *
 * The format found is returned, so a caller can accept only what its player
 * reads; checking it here only proves the file is well formed.
 */
declare(strict_types=1);

namespace Chim\Drivers\Tts\Audio;

use UnexpectedValueException;

final class PcmWavValidator
{
    public const FORMAT_PCM = 1;
    public const FORMAT_FLOAT = 3;
    private const FORMAT_EXTENSIBLE = 0xFFFE;
    // A WAVE_FORMAT_EXTENSIBLE format chunk: 16 common bytes, a 2-byte plugin size of 22, then the plugin.
    private const EXTENSIBLE_FORMAT_BYTES = 40;
    private const EXTENSIBLE_EXTRA_BYTES = 22;
    // The part of the KSDATAFORMAT_SUBTYPE GUID shared by PCM and float, after its 4-byte format code.
    private const EXTENSIBLE_GUID_TAIL = "\x00\x00\x10\x00\x80\x00\x00\xAA\x00\x38\x9B\x71";
    private const MAX_CHUNKS = 32;
    // A WAVE_FORMAT_EXTENSIBLE format chunk is 40 bytes; nothing usable is larger than this.
    private const MAX_FORMAT_BYTES = 256;
    private const MAX_CHANNELS = 2;
    private const MIN_SAMPLE_RATE = 8000;
    private const MAX_SAMPLE_RATE = 96000;

    /**
     * Throws when the file is not a complete PCM or float WAV file of at most $maxBytes, and returns its format.
     *
     * "format" is FORMAT_PCM or FORMAT_FLOAT, read from inside an extensible
     * format chunk when there is one; "extensible" says whether there was.
     * "dataOffset" and "dataBytes" locate the samples in the file.
     *
     * @return array{format: int, extensible: bool, channels: int, rate: int, bits: int, dataOffset: int, dataBytes: int}
     * @throws UnexpectedValueException With the reason, safe to show.
     */
    public static function check(string $path, int $maxBytes): array
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new UnexpectedValueException('the audio file could not be read');
        }

        try {
            $size = fstat($file)['size'] ?? null;
            if (!is_int($size) || $size < 12) {
                throw new UnexpectedValueException('the audio is too short to be a WAV file');
            }
            if ($size > $maxBytes) {
                throw new UnexpectedValueException("the audio is larger than {$maxBytes} bytes");
            }

            $header = self::read($file, 12);
            if (!str_starts_with($header, 'RIFF') || substr($header, 8, 4) !== 'WAVE') {
                throw new UnexpectedValueException('the audio is not a RIFF/WAVE file');
            }
            $riffEnd = 8 + unpack('V', substr($header, 4, 4))[1];
            if ($riffEnd > $size) {
                throw new UnexpectedValueException('the audio is cut short of its declared length');
            }
            if ($riffEnd < $size) {
                throw new UnexpectedValueException('the audio has bytes after its declared length');
            }

            return self::checkChunks($file, $riffEnd);
        } finally {
            fclose($file);
        }
    }

    /**
     * Walks the chunks after the RIFF header, checks the format and data chunks, and returns the format.
     *
     * @param resource $file Positioned after the 12-byte RIFF header.
     * @return array{format: int, extensible: bool, channels: int, rate: int, bits: int, dataOffset: int, dataBytes: int}
     * @throws UnexpectedValueException
     */
    private static function checkChunks($file, int $riffEnd): array
    {
        $position = 12;
        $format = null;
        $dataSeen = false;

        for ($count = 0; $position < $riffEnd; $count++) {
            if ($count === self::MAX_CHUNKS) {
                throw new UnexpectedValueException('the audio has more than ' . self::MAX_CHUNKS . ' chunks');
            }
            if ($riffEnd - $position < 8) {
                throw new UnexpectedValueException('the audio ends inside a chunk header');
            }

            $chunkHeader = self::read($file, 8);
            $id = substr($chunkHeader, 0, 4);
            $chunkSize = unpack('V', substr($chunkHeader, 4, 4))[1];
            if (preg_match('/^[\x20-\x7e]{4}$/', $id) !== 1) {
                throw new UnexpectedValueException('the audio has a chunk with an unreadable name');
            }
            // A chunk of odd size is followed by one pad byte, which its declared size leaves out.
            $chunkEnd = $position + 8 + $chunkSize + ($chunkSize % 2);
            if ($chunkEnd > $riffEnd) {
                throw new UnexpectedValueException("the \"{$id}\" chunk is cut short of its declared size");
            }

            if ($id === 'fmt ') {
                if ($format !== null) {
                    throw new UnexpectedValueException('the audio has more than one format chunk');
                }
                if ($chunkSize > self::MAX_FORMAT_BYTES) {
                    throw new UnexpectedValueException('the audio format chunk is too large');
                }
                $format = self::checkFormat(self::read($file, $chunkSize));
            } elseif ($id === 'data') {
                if ($format === null) {
                    throw new UnexpectedValueException('the audio data comes before its format');
                }
                if ($dataSeen) {
                    throw new UnexpectedValueException('the audio has more than one data chunk');
                }
                if ($chunkSize === 0 || $chunkSize % ($format['channels'] * intdiv($format['bits'], 8)) !== 0) {
                    throw new UnexpectedValueException('the audio data does not hold whole samples');
                }
                $format += ['dataOffset' => $position + 8, 'dataBytes' => $chunkSize];
                $dataSeen = true;
            }

            if (fseek($file, $chunkEnd) !== 0) {
                throw new UnexpectedValueException('the audio file could not be read');
            }
            $position = $chunkEnd;
        }

        if (!$dataSeen) {
            throw new UnexpectedValueException('the audio has no data chunk');
        }

        return $format;
    }

    /**
     * Checks a format chunk and returns what it describes.
     *
     * An extensible chunk must be exactly the 40-byte layout, with every
     * container bit used, and name the PCM or float subtype.
     *
     * @return array{format: int, extensible: bool, channels: int, rate: int, bits: int}
     * @throws UnexpectedValueException
     */
    private static function checkFormat(string $format): array
    {
        if (strlen($format) < 16) {
            throw new UnexpectedValueException('the audio format chunk is too short');
        }
        [
            'tag' => $tag,
            'channels' => $channels,
            'rate' => $rate,
            'byteRate' => $byteRate,
            'blockAlign' => $blockAlign,
            'bits' => $bits,
        ] = unpack('vtag/vchannels/Vrate/VbyteRate/vblockAlign/vbits', $format);

        $extensible = $tag === self::FORMAT_EXTENSIBLE;
        if ($extensible) {
            if (
                strlen($format) !== self::EXTENSIBLE_FORMAT_BYTES
                || unpack('v', substr($format, 16, 2))[1] !== self::EXTENSIBLE_EXTRA_BYTES
                || unpack('v', substr($format, 18, 2))[1] !== $bits
                || substr($format, 28, 12) !== self::EXTENSIBLE_GUID_TAIL
            ) {
                throw new UnexpectedValueException('the audio uses an unreadable extensible format');
            }
            $tag = unpack('V', substr($format, 24, 4))[1];
        }

        $validBits = match ($tag) {
            self::FORMAT_PCM => [8, 16, 24, 32],
            self::FORMAT_FLOAT => [32, 64],
            default => throw new UnexpectedValueException('the audio is compressed; only PCM or float WAV is accepted'),
        };
        if (!in_array($bits, $validBits, true)) {
            throw new UnexpectedValueException("the audio uses an unsupported {$bits}-bit sample size");
        }
        if ($channels < 1 || $channels > self::MAX_CHANNELS) {
            throw new UnexpectedValueException("the audio has an unsupported number of channels ({$channels})");
        }
        if ($rate < self::MIN_SAMPLE_RATE || $rate > self::MAX_SAMPLE_RATE) {
            throw new UnexpectedValueException("the audio has an unsupported sample rate ({$rate} Hz)");
        }
        if ($blockAlign !== $channels * intdiv($bits, 8) || $byteRate !== $rate * $blockAlign) {
            throw new UnexpectedValueException('the audio format sizes do not agree with each other');
        }

        return ['format' => $tag, 'extensible' => $extensible, 'channels' => $channels, 'rate' => $rate, 'bits' => $bits];
    }

    /**
     * Reads exactly $length bytes.
     *
     * @param resource $file
     * @throws UnexpectedValueException When the file ends early.
     */
    private static function read($file, int $length): string
    {
        $bytes = $length === 0 ? '' : fread($file, $length);
        if (!is_string($bytes) || strlen($bytes) !== $length) {
            throw new UnexpectedValueException('the audio file could not be read');
        }

        return $bytes;
    }
}
