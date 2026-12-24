<?php

/**
 * Tests the TTS drivers over real HTTP with cURL, against a local server that imitates providers.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Drivers\InworldDriver;
use Chim\Drivers\Tts\Drivers\PocketTtsDriver;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Http\CurlTtsTransport;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CurlTtsTransportTest extends TestCase
{
    private const API_KEY = 'tts-integration-secret';

    /** @var resource|null */
    private static $serverProcess = null;
    private static string $baseUrl;
    private string $cacheDirectory;

    /**
     * Starts PHP's built-in web server on a free local port.
     */
    public static function setUpBeforeClass(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        self::$baseUrl = "http://{$address}";

        self::$serverProcess = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-S', $address, __DIR__ . '/fixtures/tts-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );

        // Wait until the server accepts connections.
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @stream_socket_client("tcp://{$address}", $errorCode, $errorMessage, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(20000);
        }

        throw new RuntimeException("The test server did not start on {$address}.");
    }

    /**
     * Stops the web server.
     */
    public static function tearDownAfterClass(): void
    {
        if (self::$serverProcess !== null) {
            proc_terminate(self::$serverProcess);
            proc_close(self::$serverProcess);
            self::$serverProcess = null;
        }
    }

    /**
     * Gives every test an empty audio cache directory.
     */
    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
    }

    /**
     * Removes the audio cache directory.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->cacheDirectory);
    }

    /**
     * Audio sent in delayed pieces arrives complete and is published under the cache key.
     */
    public function testStreamedAudioIsPublished(): void
    {
        $driver = $this->createPocketDriver('/ok');

        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja'));
        $result = $driver->process($job);
        $driver->close($job);

        $this->assertTrue($result->isCompleted());
        $this->assertSame(200, $result->httpStatus);
        $this->assertSame(44 + 8000, filesize($result->audioPath));
        $this->assertSame('RIFF', substr((string) file_get_contents($result->audioPath), 0, 4));
        // The file is named by the effective key the driver derived, not the caller's key.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}\.wav$/', $result->cacheKey);
        $this->assertSame([$result->cacheKey], TemporaryDirectory::listFiles($this->cacheDirectory));
    }

    /**
     * A provider error that echoes the key is reported with the key removed.
     */
    public function testErrorHidesApiKey(): void
    {
        $driver = $this->createPocketDriver('/unauthorized');
        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja'));

        try {
            $driver->process($job);
            $this->fail('The error status was accepted.');
        } catch (TTSRequestException $exception) {
            $this->assertSame(401, $exception->getHttpStatus());
            $this->assertStringContainsString('Rejected Bearer [redacted]', $exception->getMessage());
            $this->assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        }
    }

    /**
     * A reply larger than the request's limit is stopped and nothing is published.
     */
    public function testOversizedReplyIsStopped(): void
    {
        $driver = $this->createPocketDriver('/large');
        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja', maxResponseBytes: 10000));

        try {
            $driver->process($job);
            $this->fail('The oversized reply was accepted.');
        } catch (TTSRequestException $exception) {
            $this->assertStringContainsString('size limit of 10000 bytes', $exception->getMessage());
        }

        $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));
    }

    /**
     * GET requests work for operations such as listing voices.
     */
    public function testVoicesAreListedWithGet(): void
    {
        $driver = new InworldDriver(
            new TTSDriverSettings('inworld', self::$baseUrl, self::API_KEY),
            new CurlTtsTransport(),
            new AudioCache($this->cacheDirectory)
        );

        $this->assertSame([[
            'id' => 'Ashley',
            'name' => 'Ashley',
            'language' => 'en-US',
            'source' => '',
            'description' => '',
        ]], $driver->listVoices());
    }

    /**
     * Creates a PocketTTS driver for one of the server's routes.
     */
    private function createPocketDriver(string $route): PocketTtsDriver
    {
        return new PocketTtsDriver(
            new TTSDriverSettings('pockettts', self::$baseUrl . $route . '/v1/audio/speech', self::API_KEY),
            new CurlTtsTransport(),
            new AudioCache($this->cacheDirectory)
        );
    }
}
