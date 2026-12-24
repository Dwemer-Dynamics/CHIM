<?php

/**
 * Tests that the audio cache keeps files inside its directory and only publishes finished files.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Exception\TTSFileException;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AudioCacheTest extends TestCase
{
    private string $directory;
    private AudioCache $cache;

    /**
     * Gives every test an empty cache directory.
     */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::create();
        $this->cache = new AudioCache($this->directory);
    }

    /**
     * Removes the cache directory.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->directory);
    }

    /**
     * Lists keys that could reach outside the cache directory or hide a file.
     *
     * @return array<string, array{string}>
     */
    public static function unsafeKeys(): array
    {
        return [
            'empty' => [''],
            'absolute path' => ['/etc/passwd'],
            'parent directory' => ['..'],
            'traversal' => ['../outside.wav'],
            'nested' => ['voices/a.wav'],
            'backslash' => ['a\\b.wav'],
            'embedded dots' => ['a..wav'],
            'hidden' => ['.hidden.wav'],
            'nul byte' => ["a\0.wav"],
            'newline' => ["a\n.wav"],
            'too long' => [str_repeat('a', 201)],
        ];
    }

    /**
     * Every unsafe key is rejected before any file is touched.
     */
    #[DataProvider('unsafeKeys')]
    public function testUnsafeKeysAreRejected(string $cacheKey): void
    {
        $this->expectException(TTSFileException::class);

        try {
            $this->cache->createTemporaryFile($cacheKey);
        } finally {
            $this->assertSame([], TemporaryDirectory::listFiles($this->directory));
        }
    }

    /**
     * The published file keeps the exact key, and the temporary file is gone afterwards.
     */
    public function testPublishMovesTemporaryFileToKey(): void
    {
        $temporaryPath = $this->cache->createTemporaryFile('3f2a9c.wav');
        $this->assertFalse($this->cache->exists('3f2a9c.wav'));
        file_put_contents($temporaryPath, 'audio');

        $path = $this->cache->publish($temporaryPath, '3f2a9c.wav', false);

        $this->assertSame($this->directory . '/3f2a9c.wav', $path);
        $this->assertSame('audio', file_get_contents($path));
        $this->assertSame(['3f2a9c.wav'], TemporaryDirectory::listFiles($this->directory));
    }

    /**
     * Without replacement an existing file wins; with replacement the new audio replaces it.
     */
    public function testExistingFileIsOnlyReplacedWhenAsked(): void
    {
        file_put_contents($this->directory . '/line.wav', 'first');

        $kept = $this->cache->createTemporaryFile('line.wav');
        file_put_contents($kept, 'second');
        $this->cache->publish($kept, 'line.wav', false);
        $this->assertSame('first', file_get_contents($this->directory . '/line.wav'));

        $replacing = $this->cache->createTemporaryFile('line.wav');
        file_put_contents($replacing, 'third');
        $this->cache->publish($replacing, 'line.wav', true);
        $this->assertSame('third', file_get_contents($this->directory . '/line.wav'));
        $this->assertSame(['line.wav'], TemporaryDirectory::listFiles($this->directory));
    }

    /**
     * Temporary files are unique per job and can be discarded more than once.
     */
    public function testTemporaryFilesAreUniqueAndDiscardable(): void
    {
        $first = $this->cache->createTemporaryFile('line.wav');
        $second = $this->cache->createTemporaryFile('line.wav');
        $this->assertNotSame($first, $second);

        $this->cache->discard($first);
        $this->cache->discard($first);

        $this->assertFileDoesNotExist($first);
        $this->assertFileExists($second);
    }

    /**
     * Only this cache's own temporary files can be published or removed.
     */
    public function testForeignFilesCannotBeDiscarded(): void
    {
        file_put_contents($this->directory . '/line.wav', 'audio');

        $this->expectException(TTSFileException::class);
        $this->cache->discard($this->directory . '/line.wav');
    }

    /**
     * The cache directory is created on first use.
     */
    public function testMissingDirectoryIsCreated(): void
    {
        $cache = new AudioCache($this->directory . '/nested/audio');
        $temporaryPath = $cache->createTemporaryFile('line.wav');

        $this->assertFileExists($temporaryPath);
    }
}
