<?php

/**
 * Tests turning game voice files into WAV samples with ffmpeg, and the checks done before ffmpeg runs.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Audio\VoiceSampleConverter;
use Chim\Drivers\Tts\Exception\TTSFileException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VoiceSampleConverterTest extends TestCase
{
    /**
     * A stereo 44.1 kHz WAV becomes 24 kHz 16-bit mono, cut to the maximum length.
     */
    public function testWavIsNormalizedAndCut(): void
    {
        $wav = (new VoiceSampleConverter())->convert(self::stereoWav(20), 'wav');

        $format = unpack('vformat/vchannels/Vrate/Vbyterate/valign/vbits', substr($wav, 20, 16));
        $this->assertSame(1, $format['format']);
        $this->assertSame(1, $format['channels']);
        $this->assertSame(VoiceSampleConverter::SAMPLE_RATE, $format['rate']);
        $this->assertSame(16, $format['bits']);
        $seconds = (strlen($wav) - 44) / (2 * VoiceSampleConverter::SAMPLE_RATE);
        $this->assertEqualsWithDelta(VoiceSampleConverter::MAX_SECONDS, $seconds, 0.1);
    }

    /**
     * The audio inside a .fuz file is found after its lip data.
     */
    public function testFuzAudioIsReadAfterLipData(): void
    {
        $lipData = str_repeat("\xAA", 37);
        $fuz = 'FUZE' . pack('V', 1) . pack('V', strlen($lipData)) . $lipData . self::stereoWav(1);

        $wav = (new VoiceSampleConverter())->convert($fuz, 'fuz');

        $this->assertEqualsWithDelta(1.0, (strlen($wav) - 44) / (2 * VoiceSampleConverter::SAMPLE_RATE), 0.05);
    }

    /**
     * Files that are not what their format says are refused before ffmpeg runs.
     */
    public function testMalformedInputIsRefused(): void
    {
        $converter = new VoiceSampleConverter('/nonexistent/ffmpeg');
        foreach ([['not audio', 'wav'], ['FUZE' . pack('V', 1) . pack('V', 999) . 'short', 'fuz'], [self::stereoWav(1), 'mp3'], ['', 'wav']] as [$audio, $format]) {
            try {
                $converter->convert($audio, $format);
                $this->fail("Malformed .{$format} input was accepted.");
            } catch (InvalidArgumentException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * A missing ffmpeg is reported as a file problem, not as bad input.
     */
    public function testMissingFfmpegIsReported(): void
    {
        $this->expectException(TTSFileException::class);
        (new VoiceSampleConverter('/nonexistent/ffmpeg'))->convert(self::stereoWav(1), 'wav');
    }

    /**
     * Skips the conversion tests on machines without ffmpeg.
     */
    protected function setUp(): void
    {
        $needsFfmpeg = !in_array($this->name(), ['testMalformedInputIsRefused', 'testMissingFfmpegIsReported'], true);
        if ($needsFfmpeg && trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('ffmpeg is not installed.');
        }
    }

    /**
     * Returns a 44.1 kHz 16-bit stereo WAV of a quiet tone lasting the given seconds.
     */
    private static function stereoWav(int $seconds): string
    {
        $frames = 44100 * $seconds;
        $audio = '';
        for ($frame = 0; $frame < $frames; $frame++) {
            $sample = pack('v', (int) (3000 * sin($frame / 20)) & 0xFFFF);
            $audio .= $sample . $sample;
        }

        return 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 2, 44100, 176400, 4, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
    }
}
