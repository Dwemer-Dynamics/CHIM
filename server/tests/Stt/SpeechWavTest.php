<?php

/**
 * Tests that only a canonical 16 kHz mono 16-bit WAV of allowed length reaches a speech provider.
 */
declare(strict_types=1);

namespace Chim\Tests\Stt;

use Chim\Drivers\Stt\SpeechWav;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpeechWavTest extends TestCase
{
    /**
     * Builds a canonical WAV like the DLL's, with header fields that a case may change.
     *
     * @param array<string, int|string> $changes
     */
    private static function wav(string $samples, array $changes = []): string
    {
        $fields = $changes + [
            'riff' => 'RIFF',
            'size' => 36 + strlen($samples),
            'wave' => 'WAVE',
            'fmt' => 'fmt ',
            'fmtSize' => 16,
            'format' => 1,
            'channels' => 1,
            'sampleRate' => 16000,
            'byteRate' => 32000,
            'blockAlign' => 2,
            'bits' => 16,
            'data' => 'data',
            'dataSize' => strlen($samples),
        ];

        return pack(
            'a4Va4a4VvvVVvva4V',
            $fields['riff'],
            $fields['size'],
            $fields['wave'],
            $fields['fmt'],
            $fields['fmtSize'],
            $fields['format'],
            $fields['channels'],
            $fields['sampleRate'],
            $fields['byteRate'],
            $fields['blockAlign'],
            $fields['bits'],
            $fields['data'],
            $fields['dataSize']
        ) . $samples;
    }

    /**
     * Returns one second of a constant sample value.
     */
    private static function second(int $sample): string
    {
        return str_repeat(pack('v', $sample & 0xFFFF), 16000);
    }

    /**
     * Accepts a valid recording and reports its length.
     */
    public function testAcceptsCanonicalRecording(): void
    {
        $recording = SpeechWav::fromBytes(self::wav(self::second(1000)));

        self::assertSame(1.0, $recording->seconds);
        self::assertFalse($recording->isSilent());
    }

    /**
     * Treats quiet noise as silence and a loud negative sample as sound.
     */
    public function testTellsSilenceFromSound(): void
    {
        self::assertTrue(SpeechWav::fromBytes(self::wav(self::second(-150)))->isSilent());

        $samples = self::second(0);
        $samples[20000] = "\x00";
        $samples[20001] = "\x80";
        self::assertFalse(SpeechWav::fromBytes(self::wav($samples))->isSilent());
    }

    /**
     * Lists bodies that must never reach a provider.
     *
     * @return array<string, array{string}>
     */
    public static function invalidBodies(): array
    {
        $second = self::second(1000);

        return [
            'empty' => [''],
            'truncated header' => [substr(self::wav($second), 0, 30)],
            'not riff' => [self::wav($second, ['riff' => 'RIFX'])],
            'riff size too small' => [self::wav($second, ['size' => 36])],
            'riff size too large' => [self::wav($second, ['size' => 36 + strlen($second) + 2])],
            'not wave' => [self::wav($second, ['wave' => 'AVI '])],
            'extended fmt chunk' => [self::wav($second, ['fmtSize' => 18])],
            'not pcm' => [self::wav($second, ['format' => 3])],
            'stereo' => [self::wav($second, ['channels' => 2, 'byteRate' => 64000, 'blockAlign' => 4])],
            '44.1 kHz' => [self::wav($second, ['sampleRate' => 44100, 'byteRate' => 88200])],
            '8-bit' => [self::wav($second, ['bits' => 8, 'blockAlign' => 1, 'byteRate' => 16000])],
            'list chunk first' => [self::wav($second, ['data' => 'LIST'])],
            'data size short of the body' => [self::wav($second, ['dataSize' => strlen($second) - 2])],
            'trailing hidden chunk' => [self::wav($second) . 'LIST' . pack('V', 4) . 'INFO'],
            'odd data length' => [self::wav($second . "\x00")],
            'too short' => [self::wav(substr($second, 0, 9598))],
            'too long' => [self::wav(str_repeat($second, 15) . "\x00\x00")],
        ];
    }

    /**
     * Rejects every malformed, mislabelled or out-of-range body.
     */
    #[DataProvider('invalidBodies')]
    public function testRejectsInvalidBody(string $body): void
    {
        $this->expectException(InvalidArgumentException::class);

        SpeechWav::fromBytes($body);
    }

    /**
     * Accepts the shortest and longest recordings allowed.
     */
    public function testAcceptsLengthLimits(): void
    {
        $second = self::second(1000);

        self::assertSame(0.3, SpeechWav::fromBytes(self::wav(substr($second, 0, 9600)))->seconds);
        self::assertSame(15.0, SpeechWav::fromBytes(self::wav(str_repeat($second, 15)))->seconds);
        self::assertSame(SpeechWav::MAX_BYTES, strlen(self::wav(str_repeat($second, 15))));
    }
}
