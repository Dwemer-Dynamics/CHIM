<?php

/**
 * Tests the filtered copies of finished speech: "none", cache keys and cleanup when filtering fails.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Audio\VoiceFilter;
use Chim\Drivers\Tts\Exception\TTSFileException;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSJobState;
use Chim\Drivers\Tts\TTSProcessResult;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

final class VoiceFilterRegressionTest extends TestCase
{
    private const DRY_KEY = 'dry.wav';
    private const MISSING_FFMPEG = '/nonexistent/ffmpeg';

    private string $directory;
    private AudioCache $cache;

    /**
     * Gives each test an empty audio cache.
     */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::create();
        $this->cache = new AudioCache($this->directory);
    }

    /**
     * Removes the test's audio cache.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->directory);
    }

    /**
     * "none" hands back the dry result and writes nothing.
     */
    public function testNoneReturnsTheDryResult(): void
    {
        $dry = $this->publishDry(self::pcmWav(0.3));

        $this->assertSame($dry, (new VoiceFilter($this->cache, self::MISSING_FFMPEG))->apply($dry, 'none'));
        $this->assertSame([self::DRY_KEY], TemporaryDirectory::listFiles($this->directory));
    }

    /**
     * The filtered file has its own key, is reused without ffmpeg, and new dry audio gets a new key.
     */
    public function testFilteredKeyFollowsTheDryAudio(): void
    {
        if (trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('ffmpeg is not installed.');
        }
        $dry = $this->publishDry(self::pcmWav(0.5));
        $first = (new VoiceFilter($this->cache))->apply($dry, 'radio');
        $this->assertNotSame(self::DRY_KEY, $first->cacheKey);

        $reused = (new VoiceFilter($this->cache, self::MISSING_FFMPEG))->apply($dry, 'radio');
        $this->assertTrue($reused->fromCache);
        $this->assertSame($first->cacheKey, $reused->cacheKey);

        $replaced = (new VoiceFilter($this->cache))->apply($this->publishDry(self::pcmWav(0.6)), 'radio');
        $this->assertFalse($replaced->fromCache);
        $this->assertNotSame($first->cacheKey, $replaced->cacheKey);
    }

    /**
     * A filter that cannot run publishes nothing and leaves the dry file as it was.
     */
    public function testFailedFilterLeavesOnlyTheDryFile(): void
    {
        $wav = self::pcmWav(0.3);
        $dry = $this->publishDry($wav);

        try {
            (new VoiceFilter($this->cache, self::MISSING_FFMPEG))->apply($dry, 'radio');
            $this->fail('The filter succeeded.');
        } catch (TTSFileException $exception) {
            $this->assertStringContainsString('ffmpeg', $exception->getMessage());
        }
        $this->assertSame([self::DRY_KEY], TemporaryDirectory::listFiles($this->directory));
        $this->assertSame($wav, file_get_contents($dry->audioPath));
    }

    /**
     * Publishes bytes as the dry file and returns a completed result for it.
     */
    private function publishDry(string $bytes): TTSProcessResult
    {
        $temporary = $this->cache->createTemporaryFile(self::DRY_KEY);
        file_put_contents($temporary, $bytes);
        $path = $this->cache->publish($temporary, self::DRY_KEY, true);

        return new TTSProcessResult(TTSJobState::Completed, self::DRY_KEY, $path, 200, strlen($bytes), strlen($bytes), 0.5, false);
    }

    /**
     * Returns a 24 kHz mono 16-bit PCM WAV of a spoken-range tone.
     */
    private static function pcmWav(float $seconds): string
    {
        $audio = '';
        for ($frame = 0, $frames = (int) (24000 * $seconds); $frame < $frames; $frame++) {
            $audio .= pack('v', (int) (8000 * sin($frame * 2 * M_PI * 220 / 24000)) & 0xFFFF);
        }

        return 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
    }
}
