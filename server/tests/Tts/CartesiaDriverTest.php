<?php

/**
 * Tests Cartesia streaming WAV header finalization and validation.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Audio\PcmWavValidator;
use Chim\Drivers\Tts\Drivers\CartesiaDriver;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CartesiaDriverTest extends TestCase
{
    private const API_KEY = 'cartesia-test-key';
    private const VOICE_ID = 'db6b0ed5-d5d3-463d-ae85-518a07d3c2b4';

    private string $cacheDirectory;

    /**
     * Gives every test an empty audio cache directory.
     */
    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
    }

    /**
     * Removes the temporary audio cache directory after each test.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->cacheDirectory);
    }

    /**
     * Lists streaming WAV placeholder pairs that /tts/bytes or streaming WAV writers may emit.
     *
     * @return array<string, array{int, int, string}>
     */
    public static function streamingPlaceholders(): array
    {
        return [
            'uint32 max sentinel' => [0xFFFFFFFF, 0xFFFFFFFF, ''],
            'int32 max sentinel' => [0x7FFFFFFF, 0x7FFFFFFF, ''],
            'zero sentinel' => [0, 0, ''],
            'uint32 max minus header' => [0xFFFFFFFF, 0xFFFFFFDB, ''],
            'extra chunk before data' => [0xFFFFFFFF, 0xFFFFFFFF, 'LIST' . pack('V', 4) . 'INFO'],
        ];
    }

    /**
     * Finalizes streaming WAV placeholder sizes so the cached file is valid 24 kHz 16-bit PCM WAV.
     */
    #[DataProvider('streamingPlaceholders')]
    public function testStreamingWavPlaceholderSizesAreFinalized(int $riffSize, int $dataSize, string $extraChunk): void
    {
        $samples = str_repeat("\x01\x00\xFF\x7F", 240);
        $rawWav = $this->buildWav($samples, $riffSize, $dataSize, $extraChunk);
        $transport = new FakeTtsTransport([substr($rawWav, 0, 64), substr($rawWav, 64)]);

        $result = $this->runSpeech($transport);
        $published = (string) file_get_contents((string) $result);

        $format = PcmWavValidator::check((string) $result, 1048576);
        $this->assertSame(PcmWavValidator::FORMAT_PCM, $format['format']);
        $this->assertFalse($format['extensible']);
        $this->assertSame(1, $format['channels']);
        $this->assertSame(24000, $format['rate']);
        $this->assertSame(16, $format['bits']);
        $this->assertSame(strlen($samples), $format['dataBytes']);
        $this->assertSame(strlen($published) - 8, unpack('V', substr($published, 4, 4))[1]);
        $this->assertSame($samples, substr($published, $format['dataOffset']));
    }

    /**
     * Leaves a complete WAV with exact header sizes unchanged.
     */
    public function testCompleteWavWithExactSizesIsPublishedUnchanged(): void
    {
        $samples = str_repeat("\x10\x00\x20\x00", 120);
        $wav = $this->buildWav($samples, 36 + strlen($samples), strlen($samples));
        $transport = new FakeTtsTransport([$wav]);

        $path = $this->runSpeech($transport);

        $this->assertSame($wav, file_get_contents((string) $path));
    }

    /**
     * Still refuses a reply whose finite declared RIFF size exceeds the bytes received.
     */
    public function testTruncatedWavWithFiniteSizeIsStillRefused(): void
    {
        $samples = str_repeat("\x01\x00", 40);
        $truncated = $this->buildWav($samples, 4096, 4060);
        $transport = new FakeTtsTransport([$truncated]);

        $this->expectException(TTSRequestException::class);
        $this->expectExceptionMessage('the audio is cut short of its declared length');

        $this->runSpeech($transport);
    }

    /**
     * Still refuses a streaming WAV whose payload is empty or cut mid-sample.
     */
    public function testStreamingWavWithEmptyOrIncompleteSamplesIsRefused(): void
    {
        foreach (['', "\x01\x02\x03"] as $badSamples) {
            $wav = $this->buildWav($badSamples, 0xFFFFFFFF, 0xFFFFFFFF);
            $transport = new FakeTtsTransport([$wav]);

            try {
                $this->runSpeech($transport);
                $this->fail('Expected TTSRequestException for invalid sample payload.');
            } catch (TTSRequestException $exception) {
                $this->assertStringContainsString('returned unusable WAV audio', $exception->getMessage());
            }
        }
    }

    /**
     * Still checks the finalized WAV format and refuses an unexpected sample rate.
     */
    public function testStreamingWavWithWrongSampleRateIsRefused(): void
    {
        $samples = str_repeat("\x01\x00", 40);
        $wav = $this->buildWav($samples, 0xFFFFFFFF, 0xFFFFFFFF, '', 44100);
        $transport = new FakeTtsTransport([$wav]);

        $this->expectException(TTSRequestException::class);
        $this->expectExceptionMessage('instead of the 16-bit PCM at 24000 Hz it was asked for');

        $this->runSpeech($transport);
    }

    /**
     * Runs one Cartesia speech request through open() and process() and returns the published path.
     */
    private function runSpeech(FakeTtsTransport $transport): string
    {
        $driver = new CartesiaDriver(
            new TTSDriverSettings(
                connectorId: 12,
                driver: 'cartesia',
                label: 'Cartesia',
                url: CartesiaDriver::DEFAULT_URL,
                metadata: ['language' => 'en'],
                apiBadgeId: 5,
                apiKey: self::API_KEY,
            ),
            $transport,
            new AudioCache($this->cacheDirectory),
        );

        $job = $driver->open(new TTSRequest('Hail, traveler.', 'line.wav', self::VOICE_ID));
        try {
            return (string) $driver->process($job)->audioPath;
        } finally {
            $driver->close($job);
        }
    }

    /**
     * Builds a 16-bit mono PCM WAV payload with caller-chosen RIFF and data chunk sizes.
     */
    private function buildWav(
        string $samples,
        int $riffSize,
        int $dataSize,
        string $extraChunk = '',
        int $sampleRate = 24000,
    ): string {
        $channels = 1;
        $bits = 16;
        $blockAlign = $channels * intdiv($bits, 8);

        return 'RIFF' . pack('V', $riffSize) . 'WAVE'
            . 'fmt ' . pack('VvvVVvv', 16, PcmWavValidator::FORMAT_PCM, $channels, $sampleRate, $sampleRate * $blockAlign, $blockAlign, $bits)
            . $extraChunk
            . 'data' . pack('V', $dataSize)
            . $samples;
    }
}
