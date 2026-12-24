<?php

/**
 * Tests PocketTTS request building, voice resolution, and the open/process/close lifecycle.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Drivers\PocketTtsDriver;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Exception\TTSTimeoutException;
use Chim\Drivers\Tts\Exception\TTSUnsupportedOperationException;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSJobState;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Lib\Logger;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use PHPUnit\Framework\TestCase;

final class PocketTtsDriverTest extends TestCase
{
    private const AUDIO = ['RIFF0000WAVEfmt ', 'first audio bytes', 'second audio bytes'];

    private string $cacheDirectory;
    private string $voiceDirectory;
    private string $logFile;
    private string $previousErrorLog;

    /**
     * Gives every test empty cache and voice directories and captures the log.
     */
    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
        $this->voiceDirectory = TemporaryDirectory::create();
        $this->logFile = $this->cacheDirectory . '-log.txt';
        $this->previousErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->logFile);
        Logger::setLevel(Logger::DEBUG);
    }

    /**
     * Removes the directories and restores the log destination.
     */
    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        Logger::setLevel(Logger::INFO);
        TemporaryDirectory::remove($this->cacheDirectory);
        TemporaryDirectory::remove($this->voiceDirectory);
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    /**
     * The audio.cpp request names the model, text, language, and voice.
     */
    public function testAudioCppPayload(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://tts.example:8086', ['model' => 'pocket-tts-large']);

        $driver->synthesize('Hello there.', 'a.wav', '', [], 'svenja', language: 'EN');

        $this->assertSame('audio_cpp', $driver->getApiFormat());
        $this->assertSame('http://tts.example:8086/v1/audio/speech', $transport->requests[0]->url);
        $this->assertSame(
            ['model' => 'pocket-tts-large', 'input' => 'Hello there.', 'language' => 'en', 'voice' => 'svenja'],
            $transport->lastBody()
        );
        $this->assertSame('audio/wav', $transport->requests[0]->getHeaders()['Accept']);
    }

    /**
     * The older API gets the speaker name and its own endpoint.
     */
    public function testLegacyPayload(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://127.0.0.1:8020/');

        $driver->synthesize('Hello.', 'a.wav', '', [], 'malenord');

        $this->assertSame('legacy', $driver->getApiFormat());
        $this->assertSame('http://127.0.0.1:8020/tts_to_audio', $transport->requests[0]->url);
        $this->assertSame(['text' => 'Hello.', 'speaker_wav' => 'malenord', 'language' => 'en'], $transport->lastBody());
    }

    /**
     * The metadata decides the API format first, then the URL path.
     */
    public function testApiFormatComesFromMetadataThenPath(): void
    {
        $transport = new FakeTtsTransport();

        $this->assertSame('legacy', $this->createDriver($transport, 'http://h:8086', ['api_format' => 'legacy'])->getApiFormat());
        $this->assertSame('audio_cpp', $this->createDriver($transport, 'http://h:9000/v1/audio/speech')->getApiFormat());
        $this->assertSame('legacy', $this->createDriver($transport, 'http://h:9000/tts_to_audio')->getApiFormat());

        $driver = $this->createDriver($transport, 'http://h:9000/v1/audio/speech');
        $driver->synthesize('Hi.', 'a.wav', '', [], 'x');
        $this->assertSame('http://h:9000/v1/audio/speech', $transport->requests[0]->url);
    }

    /**
     * An unknown API format or a URL without http(s) stops the connector.
     */
    public function testInvalidSettingsAreRejected(): void
    {
        try {
            $this->createDriver(new FakeTtsTransport(), 'http://h:8086', ['api_format' => 'grpc']);
            $this->fail('An unknown api_format was accepted.');
        } catch (TTSConfigurationException $exception) {
            $this->assertStringContainsString('grpc', $exception->getMessage());
        }

        $this->expectException(TTSConfigurationException::class);
        $this->createDriver(new FakeTtsTransport(), 'file:///etc/passwd');
    }

    /**
     * A local service reads the voice sample by path; without a sample it gets the default voice.
     */
    public function testLocalServiceUsesSamplePathOrDefaultVoice(): void
    {
        $this->writeVoiceSample('svenja', 2000);
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://127.0.0.1:8086', ['voice_directories' => [$this->voiceDirectory]]);

        $driver->synthesize('Hi.', 'a.wav', '', [], 'svenja.wav');
        $this->assertSame($this->voiceDirectory . '/svenja.wav', $transport->lastBody()['voice_ref']);
        $this->assertArrayNotHasKey('voice', $transport->lastBody());

        $driver->synthesize('Hi.', 'b.wav', '', [], 'unknown');
        $this->assertSame('alba', $transport->lastBody()['voice']);

        $driver->configure(['default_voice' => 'marius']);
        $driver->synthesize('Hi.', 'c.wav', '', [], '');
        $this->assertSame('marius', $transport->lastBody()['voice']);
    }

    /**
     * The sample a request carries is used when no voice directory has one; a voice directory wins.
     */
    public function testRequestSampleIsUsedAfterVoiceDirectories(): void
    {
        $this->writeVoiceSample('svenja', 2000);
        $cachedSample = TemporaryDirectory::create();
        file_put_contents("{$cachedSample}/svenja.wav", 'RIFF');
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport);

        try {
            $request = new TTSRequest('Hi.', 'a.wav', voiceId: 'svenja', voiceSamplePath: "{$cachedSample}/svenja.wav");
            $driver->close($driver->open($request));
            $this->assertSame("{$cachedSample}/svenja.wav", $transport->lastBody()['voice_ref']);

            $driver = $this->createDriver($transport, 'http://127.0.0.1:8086', ['voice_directories' => [$this->voiceDirectory]]);
            $driver->close($driver->open(new TTSRequest('Hi.', 'b.wav', voiceId: 'svenja', voiceSamplePath: "{$cachedSample}/svenja.wav")));
            $this->assertSame($this->voiceDirectory . '/svenja.wav', $transport->lastBody()['voice_ref']);

            // A missing sample file is ignored, and the default voice is used.
            $driver->close($driver->open(new TTSRequest('Hi.', 'c.wav', voiceId: 'other', voiceSamplePath: "{$cachedSample}/gone.wav")));
            $this->assertSame('alba', $transport->lastBody()['voice']);
        } finally {
            TemporaryDirectory::remove($cachedSample);
        }
    }

    /**
     * The completion log names the requested voice and what was sent for it.
     */
    public function testCompletionLogNamesTheVoice(): void
    {
        $this->writeVoiceSample('svenja', 2000);
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://127.0.0.1:8086', ['voice_directories' => [$this->voiceDirectory]]);

        $driver->synthesize('Hi.', 'a.wav', '', [], 'svenja');
        $driver->synthesize('Hi.', 'b.wav', '', [], 'unknown');

        $completed = array_values(array_filter(
            file($this->logFile, FILE_IGNORE_NEW_LINES) ?: [],
            static fn (string $line): bool => str_contains($line, 'Speech completed')
        ));
        $this->assertCount(2, $completed);
        $this->assertStringContainsString('"voice":"svenja"', $completed[0]);
        $this->assertStringContainsString('sample ', $completed[0]);
        $this->assertStringContainsString('svenja.wav', $completed[0]);
        $this->assertStringContainsString('"voice":"unknown"', $completed[1]);
        $this->assertStringContainsString('"voice_used":"alba"', $completed[1]);
    }

    /**
     * A remote service receives the sample inline; the log shows only its size.
     */
    public function testRemoteServiceReceivesInlineSampleThatIsNotLogged(): void
    {
        $sample = $this->writeVoiceSample('svenja', 2000);
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://tts.example:8086', ['voice_directories' => $this->voiceDirectory]);

        $driver->synthesize('Hi.', 'a.wav', '', [], 'svenja');

        $this->assertSame(['type' => 'base64', 'data' => base64_encode($sample)], $transport->lastBody()['voice_ref']);
        $log = (string) file_get_contents($this->logFile);
        $this->assertStringNotContainsString(base64_encode($sample), $log);
        $this->assertStringContainsString(strlen(base64_encode($sample)) . ' characters omitted', $log);
    }

    /**
     * A sample too long for the remote request limit is reported instead of sent.
     */
    public function testOversizedInlineSampleIsRejected(): void
    {
        $this->writeVoiceSample('long', 900000);
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://tts.example:8086', ['voice_directories' => [$this->voiceDirectory]]);

        $this->expectException(TTSRequestException::class);
        $this->expectExceptionMessageIsOrContains('too long');

        try {
            $driver->open(new TTSRequest('Hi.', 'a.wav', 'long'));
        } finally {
            $this->assertSame([], $transport->requests);
            $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));
        }
    }

    /**
     * Voice names with path characters are rejected instead of being looked up.
     */
    public function testVoiceNamesWithPathsAreRejected(): void
    {
        $driver = $this->createDriver(new FakeTtsTransport(), 'http://127.0.0.1:8086', ['voice_directories' => [$this->voiceDirectory]]);

        $this->expectException(TTSRequestException::class);
        $driver->open(new TTSRequest('Hi.', 'a.wav', '../../etc/passwd'));
    }

    /**
     * open() only starts the request; process() writes the audio and publishes it under the key.
     */
    public function testLifecyclePublishesAudioUnderCacheKey(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport);

        $job = $driver->open(new TTSRequest('Hello.', 'line-1.wav', 'svenja'));
        $cacheKey = $job->getCacheKey();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}\.wav$/', $cacheKey);
        $this->assertSame(TTSJobState::Open, $job->getState());
        $this->assertSame(0, $transport->lastConnection->readCount);
        $this->assertFalse(is_file($this->cacheDirectory . '/' . $cacheKey));
        $this->assertFalse(is_file($this->cacheDirectory . '/line-1.wav'));

        $result = $driver->process($job);

        $this->assertTrue($result->isCompleted());
        $this->assertSame($cacheKey, $result->cacheKey);
        $this->assertSame($this->cacheDirectory . '/' . $cacheKey, $result->audioPath);
        $this->assertSame(implode('', self::AUDIO), file_get_contents($result->audioPath));
        $this->assertSame(strlen(implode('', self::AUDIO)), $result->audioBytes);
        $this->assertSame(200, $result->httpStatus);
        // The provider's first bytes are timed on their own, within the whole job.
        $this->assertNotNull($result->firstByteSeconds);
        $this->assertGreaterThanOrEqual(0.0, $result->firstByteSeconds);
        $this->assertLessThanOrEqual($result->durationSeconds, $result->firstByteSeconds);
        $this->assertSame([$cacheKey], TemporaryDirectory::listFiles($this->cacheDirectory));
        $this->assertSame(1, $transport->lastConnection->closeCount);

        // Closing a completed job keeps its audio, and closing again does nothing.
        $driver->close($job);
        $driver->close($job);
        $this->assertSame(TTSJobState::Completed, $job->getState());
        $this->assertFileExists($result->audioPath);
        $this->assertSame($result->audioPath, $job->getAudioPath());
    }

    /**
     * Existing audio for the effective key is reused without a request, unless replacement is asked for.
     *
     * Audio under the caller's key alone, or made from another request body, is not reused.
     */
    public function testExistingAudioIsReusedUnlessReplaced(): void
    {
        file_put_contents($this->cacheDirectory . '/line.wav', 'stale');
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport);

        $first = $driver->process($driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja')));
        $this->assertFalse($first->fromCache);
        $this->assertCount(1, $transport->requests);
        $this->assertNotSame('line.wav', $first->cacheKey);
        file_put_contents($first->audioPath, 'cached');

        $cached = $driver->process($driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja')));
        $this->assertTrue($cached->fromCache);
        $this->assertNull($cached->firstByteSeconds, 'Audio from the cache received nothing from the provider.');
        $this->assertSame($first->cacheKey, $cached->cacheKey);
        $this->assertCount(1, $transport->requests);
        $this->assertSame('cached', file_get_contents($cached->audioPath));

        $otherText = $driver->process($driver->open(new TTSRequest('Goodbye.', 'line.wav', 'svenja')));
        $this->assertFalse($otherText->fromCache);
        $this->assertNotSame($first->cacheKey, $otherText->cacheKey);
        $this->assertCount(2, $transport->requests);

        $replaced = $driver->process($driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja', replaceExisting: true)));
        $this->assertFalse($replaced->fromCache);
        $this->assertSame($first->cacheKey, $replaced->cacheKey);
        $this->assertCount(3, $transport->requests);
        $this->assertSame(implode('', self::AUDIO), file_get_contents($replaced->audioPath));
        $this->assertSame('stale', file_get_contents($this->cacheDirectory . '/line.wav'));
    }

    /**
     * Closing an open job cancels it, releases the connection, and removes the partial file.
     */
    public function testCloseCancelsOpenJob(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport);
        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja'));

        $driver->close($job);
        $driver->close($job);

        $this->assertSame(TTSJobState::Cancelled, $job->getState());
        $this->assertSame(1, $transport->lastConnection->closeCount);
        $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));
        $this->assertFalse($driver->process($job)->isCompleted());
    }

    /**
     * An error status fails the job with the provider's explanation and publishes nothing.
     */
    public function testErrorStatusFailsWithoutPublishing(): void
    {
        $transport = new FakeTtsTransport(['{"detail": "Voice ', 'not found"}'], 404, 'application/json');
        $driver = $this->createDriver($transport);
        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja'));

        try {
            $driver->process($job);
            $this->fail('The error status was accepted.');
        } catch (TTSRequestException $exception) {
            $this->assertSame(404, $exception->getHttpStatus());
            $this->assertStringContainsString('HTTP 404: Voice not found', $exception->getMessage());
        }

        $this->assertSame(TTSJobState::Failed, $job->getState());
        $this->assertInstanceOf(TTSRequestException::class, $job->getFailure());
        $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));

        // Processing a failed job again reports the same failure.
        $this->expectExceptionObject($job->getFailure());
        $driver->process($job);
    }

    /**
     * Empty replies, non-audio replies, and network errors all fail and leave no file behind.
     */
    public function testIncompleteRepliesFail(): void
    {
        $cases = [
            'empty' => new FakeTtsTransport([]),
            'not audio' => new FakeTtsTransport(['<html>'], 200, 'text/html'),
            'network error' => new FakeTtsTransport(['partial'], 200, 'audio/wav', 'Connection reset by peer'),
        ];

        foreach ($cases as $case => $transport) {
            $this->assertFalse($this->createDriver($transport)->synthesize('Hello.', 'line.wav', '', [], 'svenja'), $case);
            $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory), $case);
        }
    }

    /**
     * A reply that stops arriving ends with a timeout and removes the partial file.
     */
    public function testStalledReplyTimesOut(): void
    {
        $transport = new FakeTtsTransport(['partial'], stallAtEnd: true);
        $driver = $this->createDriver($transport);
        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'svenja', readTimeout: 0.2));

        try {
            $driver->process($job);
            $this->fail('The stalled reply did not time out.');
        } catch (TTSTimeoutException $exception) {
            $this->assertStringContainsString('sent nothing for 0.2 seconds', $exception->getMessage());
        }

        $this->assertSame(1, $transport->lastConnection->closeCount);
        $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));
    }

    /**
     * Request options add parameters but cannot replace the text or voice.
     */
    public function testRequestOptionsCannotReplaceCoreFields(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport);

        $driver->open(new TTSRequest('Hello.', 'a.wav', 'svenja', options: ['input' => 'Other.', 'seed' => 7]));

        $this->assertSame('Hello.', $transport->lastBody()['input']);
        $this->assertSame(7, $transport->lastBody()['seed']);
    }

    /**
     * PocketTTS reports no emotion, sounds, or cloning, and refuses the voice operations.
     */
    public function testCapabilitiesAndUnsupportedOperations(): void
    {
        $driver = $this->createDriver(new FakeTtsTransport(), 'http://127.0.0.1:8086', ['language' => 'de']);

        $capabilities = $driver->getCapabilities();
        $this->assertSame(['de'], $capabilities['languages']);
        $this->assertFalse($capabilities['supports_emotion']);
        $this->assertFalse($capabilities['supports_non_verbal_sounds']);
        $this->assertFalse($capabilities['prompt']);
        $this->assertSame('none', $capabilities['cloning']);
        $this->assertSame([], $driver->getNonVerbalTags());

        $this->expectException(TTSUnsupportedOperationException::class);
        $driver->listVoices();
    }

    /**
     * configure() accepts only the listed settings.
     */
    public function testConfigureRejectsUnknownSettings(): void
    {
        $driver = $this->createDriver(new FakeTtsTransport());

        $this->expectException(TTSConfigurationException::class);
        $driver->configure(['api_format' => 'legacy']);
    }

    /**
     * Creates a driver that stores audio in the test cache directory.
     *
     * @param array<string, mixed> $metadata
     */
    private function createDriver(
        FakeTtsTransport $transport,
        string $url = 'http://127.0.0.1:8086',
        array $metadata = []
    ): PocketTtsDriver {
        return new PocketTtsDriver(
            new TTSDriverSettings('pockettts', $url, '', 4, 'audio.cpp', 'voiceid', $metadata),
            $transport,
            new AudioCache($this->cacheDirectory)
        );
    }

    /**
     * Writes a WAV voice sample of roughly the given size and returns its bytes.
     */
    private function writeVoiceSample(string $name, int $size): string
    {
        $audio = str_repeat("\x01\x02", intdiv($size, 2));
        $bytes = 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
        file_put_contents("{$this->voiceDirectory}/{$name}.wav", $bytes);

        return $bytes;
    }
}
