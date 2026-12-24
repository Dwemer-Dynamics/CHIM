<?php

/**
 * Tests voice name rules and storing, finding and listing samples in the voice sample cache.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Exception\TTSFileException;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\Storage\VoiceSampleConflictException;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VoiceSampleCacheTest extends TestCase
{
    private string $directory;

    /**
     * Gives every test a sample directory that does not exist yet.
     */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::create() . '/voices';
    }

    /**
     * Removes the sample directory and its parent.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove(dirname($this->directory));
    }

    /**
     * Voice names are lowercased, spaces become "_" and a ".wav" ending is dropped.
     */
    public function testVoiceNamesAreNormalized(): void
    {
        $this->assertSame('femalenord', VoiceSampleCache::normalizeVoiceId('  FemaleNord '));
        $this->assertSame('dlc1_serana_voice', VoiceSampleCache::normalizeVoiceId('DLC1 Serana Voice'));
        $this->assertSame('malenord', VoiceSampleCache::normalizeVoiceId('MaleNord.wav'));
    }

    /**
     * Names that could leave the directory or are not plain file names are refused.
     */
    #[DataProvider('invalidVoiceNames')]
    public function testInvalidVoiceNamesAreRejected(string $voiceId): void
    {
        $this->expectException(InvalidArgumentException::class);
        VoiceSampleCache::normalizeVoiceId($voiceId);
    }

    /**
     * Voice names that must never become sample file names.
     *
     * @return array<string, array{string}>
     */
    public static function invalidVoiceNames(): array
    {
        return [
            'empty' => [''],
            'path' => ['../etc/passwd'],
            'separator' => ['a/b'],
            'backslash' => ['a\\b'],
            'hidden' => ['.hidden'],
            'dots' => ['a..b'],
            'control' => ["a\0b"],
            'too long' => [str_repeat('a', 129)],
        ];
    }

    /**
     * A stored sample is found by any spelling of its name, and its details are kept beside it.
     */
    public function testStoredSampleIsFoundAndListed(): void
    {
        $cache = new VoiceSampleCache($this->directory);
        $this->assertNull($cache->find('FemaleNord'));

        $path = $cache->store('FemaleNord', self::wav(), ['source_path' => 'Sound\\Voice\\Skyrim.esm\\FemaleNord\\a.fuz']);

        $this->assertSame($this->directory . '/femalenord.wav', $path);
        $this->assertSame($path, $cache->find('femalenord'));
        $this->assertSame($path, $cache->find(' FemaleNord '));
        $this->assertSame(self::wav(), file_get_contents($path));
        $this->assertSame(['.samples.lock', 'femalenord.json', 'femalenord.wav'], TemporaryDirectory::listFiles($this->directory));

        $listed = $cache->list();
        $this->assertCount(1, $listed);
        $this->assertSame('femalenord', $listed[0]['voice_id']);
        $this->assertSame(strlen(self::wav()), $listed[0]['bytes']);
        $this->assertSame('Sound\\Voice\\Skyrim.esm\\FemaleNord\\a.fuz', $listed[0]['source_path']);
    }

    /**
     * Storing again replaces the sample.
     */
    public function testStoringAgainReplacesTheSample(): void
    {
        $cache = new VoiceSampleCache($this->directory);
        $cache->store('malenord', self::wav());
        $cache->store('malenord', self::wav(4000));

        $this->assertSame(self::wav(4000), file_get_contents((string) $cache->find('malenord')));
    }

    /**
     * A conditional store replaces only the sample the caller saw; null stands for no sample at all.
     */
    public function testConditionalStoreReplacesOnlyTheSampleSeen(): void
    {
        $cache = new VoiceSampleCache($this->directory);
        $this->assertNull($cache->currentSha256('malenord'));

        $cache->storeIfCurrent('MaleNord', self::wav(), null);
        $first = hash('sha256', self::wav());
        $this->assertSame($first, $cache->currentSha256('malenord'));

        // A store expecting no sample, or an older one, fails and keeps the current sample and its details.
        foreach ([null, str_repeat('0', 64)] as $expected) {
            try {
                $cache->storeIfCurrent('malenord', self::wav(4000), $expected);
                $this->fail('A stale store replaced the sample.');
            } catch (VoiceSampleConflictException $exception) {
                $this->assertSame('malenord', $exception->voiceId);
                $this->assertSame($first, $exception->currentSha256);
            }
        }
        $this->assertSame(self::wav(), file_get_contents((string) $cache->find('malenord')));
        $this->assertSame($first, $cache->list()[0]['sha256']);

        $cache->storeIfCurrent('malenord', self::wav(4000), $first);
        $this->assertSame(hash('sha256', self::wav(4000)), $cache->currentSha256('malenord'));

        // A sample stored meanwhile by the export is not overwritten either.
        $seen = (string) $cache->currentSha256('malenord');
        $cache->store('malenord', self::wav(6000));
        $this->expectException(VoiceSampleConflictException::class);
        $cache->storeIfCurrent('malenord', self::wav(), $seen);
    }

    /**
     * The hash compared is that of the sample file, even when the details beside it are stale.
     */
    public function testConditionalStoreComparesTheFileNotItsDetails(): void
    {
        $cache = new VoiceSampleCache($this->directory);
        $cache->store('malenord', self::wav());
        file_put_contents($this->directory . '/malenord.wav', self::wav(3000));

        $this->assertSame(hash('sha256', self::wav(3000)), $cache->currentSha256('malenord'));
        try {
            $cache->storeIfCurrent('malenord', self::wav(4000), hash('sha256', self::wav()));
            $this->fail('The stale details were trusted.');
        } catch (VoiceSampleConflictException) {
        }
        $this->assertSame(self::wav(3000), file_get_contents($this->directory . '/malenord.wav'));
    }

    /**
     * A failed write keeps the earlier sample and details and leaves no temporary file.
     */
    public function testFailedWriteKeepsTheEarlierSample(): void
    {
        $cache = new VoiceSampleCache($this->directory);
        $cache->store('malenord', self::wav());
        // A directory in place of the details file makes its rename fail after both files were written.
        unlink($this->directory . '/malenord.json');
        mkdir($this->directory . '/malenord.json');

        try {
            $cache->storeIfCurrent('malenord', self::wav(4000), hash('sha256', self::wav()));
            $this->fail('The store did not fail.');
        } catch (TTSFileException) {
        }
        $this->assertSame(self::wav(), file_get_contents($this->directory . '/malenord.wav'));
        $this->assertSame(['.samples.lock', 'malenord.json', 'malenord.wav'], TemporaryDirectory::listFiles($this->directory));
    }

    /**
     * Reading a sample is bounded, and gives its details; a missing or oversized sample is null.
     */
    public function testReadIsBounded(): void
    {
        $cache = new VoiceSampleCache($this->directory);
        $this->assertNull($cache->read('malenord', 10000));
        $cache->store('malenord', self::wav(), ['source_path' => 'Sound\\Voice\\a.fuz']);

        $sample = $cache->read('MaleNord', 10000);
        $this->assertSame(self::wav(), $sample['audio']);
        $this->assertSame('Sound\\Voice\\a.fuz', $sample['details']['source_path']);
        $this->assertNull($cache->read('malenord', strlen(self::wav()) - 1));

        $this->expectException(InvalidArgumentException::class);
        $cache->read('../secret', 10000);
    }

    /**
     * Data that is not WAV is refused, and names that cannot be samples are simply not found.
     */
    public function testInvalidSamplesAreRefused(): void
    {
        $cache = new VoiceSampleCache($this->directory);
        $this->assertNull($cache->find('../secret'));

        $this->expectException(InvalidArgumentException::class);
        $cache->store('malenord', str_repeat('x', 100));
    }

    /**
     * Returns a small 24 kHz 16-bit mono WAV file.
     */
    private static function wav(int $audioBytes = 2000): string
    {
        $audio = str_repeat("\x01\x02", intdiv($audioBytes, 2));

        return 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
    }
}
