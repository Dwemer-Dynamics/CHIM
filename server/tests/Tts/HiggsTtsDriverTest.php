<?php

/**
 * Proves the Higgs TTS 3 audio.cpp speech body, native voice list, and reference-audio choice.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Drivers\HiggsTtsDriver;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Exception\TTSUnsupportedOperationException;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\Logger;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use Chim\Tests\Tts\Support\TestTtsConnector;
use PHPUnit\Framework\TestCase;

final class HiggsTtsDriverTest extends TestCase
{
    private const AUDIO = ['RIFF0000WAVEfmt ', 'first audio bytes', 'second audio bytes'];
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private string $cacheDirectory;
    private string $voiceDirectory;
    private string $logFile;
    private string $previousErrorLog;

    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
        $this->voiceDirectory = TemporaryDirectory::create();
        $this->logFile = $this->cacheDirectory . '-log.txt';
        $this->previousErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->logFile);
        Logger::setLevel(Logger::DEBUG);
    }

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
     * A native voice is model, input, and voice, with no language and no API key.
     */
    public function testNamedVoiceSpeechContract(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://tts.example:8025/', ['model' => 'higgs-v3', 'language' => 'de'], 'secret-key');

        $driver->synthesize('Welcome, traveler. Let us hear naïve speech.', 'a.wav', '', [], 'voices\\Alba.WAV');

        $body = [
            'model' => 'higgs-v3',
            'input' => 'Welcome, traveler. Let us hear naïve speech.',
            'voice' => 'Alba',
        ];
        $request = $transport->requests[0];
        $this->assertSame('POST', $request->method);
        $this->assertSame('http://tts.example:8025/v1/audio/speech', $request->url);
        $this->assertSame(['Content-Type' => 'application/json', 'Accept' => 'audio/wav'], $request->getHeaders());
        $this->assertArrayNotHasKey('Authorization', $request->getHeaders());
        $this->assertSame(json_encode($body, self::JSON_FLAGS), $request->body);
        $this->assertStringNotContainsString('secret-key', $request->body);
        $this->assertArrayNotHasKey('language', $transport->lastBody());
    }

    /**
     * The speech path is not appended twice, and the default model is higgs-v3.
     */
    public function testSpeechUrlAndDefaultModel(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, HiggsTtsDriver::DEFAULT_URL . '/v1/audio/speech');

        $driver->synthesize('Hi.', 'a.wav', '', [], 'marius');

        $this->assertSame(HiggsTtsDriver::DEFAULT_URL . '/v1/audio/speech', $transport->requests[0]->url);
        $this->assertSame(
            json_encode(['model' => 'higgs-v3', 'input' => 'Hi.', 'voice' => 'marius'], self::JSON_FLAGS),
            $transport->requests[0]->body
        );
        $this->assertSame('higgs-v3', $driver->getCapabilities()['higgs']['model']);
    }

    /**
     * configure() changes only the model, and options cannot replace the speech fields.
     */
    public function testModelAndOptionsStayInsideTheContract(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport);
        $driver->configure(['model' => 'higgs-custom']);

        $driver->open(new TTSRequest(
            'Hello.',
            'a.wav',
            'alba',
            options: ['model' => 'other', 'input' => 'Other.', 'voice' => 'other', 'language' => 'de', 'seed' => 7]
        ));

        $this->assertSame(
            json_encode(['model' => 'higgs-custom', 'input' => 'Hello.', 'seed' => 7, 'voice' => 'alba'], self::JSON_FLAGS),
            $transport->requests[0]->body
        );
    }

    /**
     * A loopback service receives the cached sample path and does not also send a voice name.
     */
    public function testLocalSampleIsAPathReference(): void
    {
        $sample = $this->writeVoiceSample('svenja', 2000);
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://127.0.0.1:8025');

        $driver->open(new TTSRequest('Hi.', 'a.wav', 'svenja.wav', voiceSamplePath: $sample));

        $body = ['model' => 'higgs-v3', 'input' => 'Hi.', 'voice_ref' => $sample];
        $this->assertSame(json_encode($body, self::JSON_FLAGS), $transport->requests[0]->body);
        $this->assertArrayNotHasKey('voice', $transport->lastBody());
        $this->assertTrue($driver->speaksGameVoice('svenja', $sample));
    }

    /**
     * Without a sample, loopback still sends the requested name. It does not substitute a Pocket default.
     */
    public function testLocalServiceKeepsTheNativeVoiceName(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://localhost:8025');

        $driver->synthesize('Hi.', 'a.wav', '', [], 'alba');
        $driver->synthesize('Hi.', 'b.wav', '', [], 'nested/svenja.wav.wav');

        $this->assertSame(
            json_encode(['model' => 'higgs-v3', 'input' => 'Hi.', 'voice' => 'alba'], self::JSON_FLAGS),
            $transport->requests[0]->body
        );
        $this->assertSame(
            json_encode(['model' => 'higgs-v3', 'input' => 'Hi.', 'voice' => 'svenja'], self::JSON_FLAGS),
            $transport->requests[1]->body
        );
        $this->assertFalse($driver->speaksGameVoice('alba', null));
    }

    /**
     * A remote service receives the sample inline, and the log keeps only its size.
     */
    public function testRemoteSampleIsInlineBase64(): void
    {
        $path = $this->writeVoiceSample('svenja', 2000);
        $bytes = (string) file_get_contents($path);
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://tts.example:8025');

        $driver->open(new TTSRequest('Hi.', 'a.wav', 'folder/svenja.wav', voiceSamplePath: $path));

        $body = [
            'model' => 'higgs-v3',
            'input' => 'Hi.',
            'voice_ref' => ['type' => 'base64', 'data' => base64_encode($bytes)],
        ];
        $this->assertSame(json_encode($body, self::JSON_FLAGS), $transport->requests[0]->body);
        $this->assertArrayNotHasKey('voice', $transport->lastBody());
        $log = (string) file_get_contents($this->logFile);
        $this->assertStringNotContainsString(base64_encode($bytes), $log);
        $this->assertStringContainsString(strlen(base64_encode($bytes)) . ' characters omitted', $log);
        $this->assertTrue($driver->speaksGameVoice('svenja', $path));
        $this->assertFalse($driver->speaksGameVoice('other', null));
    }

    /**
     * A remote sample that cannot fit the 1 MiB body is refused before any request is opened.
     */
    public function testOversizedRemoteSampleIsNotSent(): void
    {
        $path = $this->writeVoiceSample('long', 900000);
        $transport = new FakeTtsTransport(self::AUDIO);
        $driver = $this->createDriver($transport, 'http://tts.example:8025');

        try {
            $driver->open(new TTSRequest('Hi.', 'a.wav', 'long', voiceSamplePath: $path));
            $this->fail('An oversized sample was sent.');
        } catch (TTSRequestException $exception) {
            $this->assertStringContainsString('too long for the remote audio.cpp request limit', $exception->getMessage());
            $this->assertStringContainsString('upload it again', $exception->getMessage());
        }

        $this->assertSame([], $transport->requests);
    }

    /**
     * An inline reference rejected as too large is explained without the response body.
     */
    public function testInlineRejectionDoesNotEchoTheProviderBody(): void
    {
        $path = $this->writeVoiceSample('svenja', 2000);
        $transport = new FakeTtsTransport(['secret provider body'], 413, 'text/plain');
        $driver = $this->createDriver($transport, 'http://tts.example:8025');

        try {
            $driver->process($driver->open(new TTSRequest('Hi.', 'a.wav', 'svenja', voiceSamplePath: $path)));
            $this->fail('HTTP 413 was accepted.');
        } catch (TTSRequestException $exception) {
            $this->assertSame(413, $exception->getHttpStatus());
            $this->assertStringContainsString('Higgs rejected the voice sample as too large (HTTP 413)', $exception->getMessage());
            $this->assertStringNotContainsString('secret provider body', $exception->getMessage());
        }

        $this->assertSame('base64', $transport->lastBody()['voice_ref']['type']);
    }

    /**
     * Native voices come from GET /v1/audio/voices?model= and keep the provider's id.
     */
    public function testListsNativeVoicesForTheModel(): void
    {
        $payload = json_encode([
            'voices' => [
                ['id' => 'alba', 'name' => 'Alba'],
                'marius',
                ['name' => 'only-name'],
                ['id' => ' '],
                '',
            ],
        ], JSON_THROW_ON_ERROR);
        $transport = new FakeTtsTransport([$payload], 200, 'application/json');
        $driver = $this->createDriver($transport, 'http://127.0.0.1:8025/v1/audio/speech');
        $driver->configure(['model' => 'higgs v3']);

        $this->assertSame([
            ['id' => 'alba', 'name' => 'Alba'],
            ['id' => 'marius', 'name' => 'marius'],
            ['id' => 'only-name', 'name' => 'only-name'],
        ], $driver->listVoices());

        $request = $transport->requests[0];
        $this->assertSame('GET', $request->method);
        $this->assertSame('http://127.0.0.1:8025/v1/audio/voices?model=higgs%20v3', $request->url);
        $this->assertSame('', $request->body);
        $this->assertSame(['Accept' => 'application/json'], $request->getHeaders());
        $this->assertSame(3.0, $request->connectTimeout);
        $this->assertSame(5.0, $request->totalTimeout);
    }

    /**
     * An empty voice, a dot path, and a hidden name are refused before a request.
     */
    public function testUnusableVoiceNamesAreRejected(): void
    {
        $driver = $this->createDriver(new FakeTtsTransport(), 'http://127.0.0.1:8025');

        foreach (['', '.', '..', '.wav'] as $voiceId) {
            try {
                $driver->open(new TTSRequest('Hi.', 'a.wav', $voiceId));
                $this->fail("Voice \"{$voiceId}\" was accepted.");
            } catch (TTSRequestException $exception) {
                $this->assertStringContainsString('Higgs requires', $exception->getMessage(), $voiceId);
            }
        }

        try {
            $driver->open(new TTSRequest('Hi.', 'c.wav', '.secret'));
            $this->fail('A hidden voice name was accepted.');
        } catch (TTSRequestException $exception) {
            $this->assertStringContainsString('not a valid sample name', $exception->getMessage());
        }

        try {
            $driver->open(new TTSRequest('Hi.', 'b.wav', "bad\nname"));
            $this->fail('A control character was accepted.');
        } catch (TTSRequestException $exception) {
            $this->assertStringContainsString('not a valid sample name', $exception->getMessage());
        }
    }

    /**
     * A URL with a query cannot be used, and cloning is refused.
     */
    public function testSettingsAndCloning(): void
    {
        try {
            $this->createDriver(new FakeTtsTransport(), 'http://127.0.0.1:8025?token=secret');
            $this->fail('A URL query was accepted.');
        } catch (TTSConfigurationException $exception) {
            $this->assertStringContainsString('query', $exception->getMessage());
        }

        $driver = $this->createDriver(new FakeTtsTransport());
        $this->expectException(TTSUnsupportedOperationException::class);
        $driver->cloneVoice('alba', 'RIFF');
    }

    /**
     * The wrapper registers higgs on its own and fills the donor default endpoint.
     */
    public function testWrapperRegistersHiggsWithoutChangingOtherDrivers(): void
    {
        $this->assertContains('higgs', TTSWrapper::driverNames());
        $this->assertContains('pockettts', TTSWrapper::driverNames());
        $this->assertSame(HiggsTtsDriver::DEFAULT_URL, TTSWrapper::effectiveUrl('higgs', ' '));
        $this->assertSame('http://tts.example:8025', TTSWrapper::effectiveUrl(' HIGGS ', ' http://tts.example:8025 '));

        $wrapper = TTSWrapper::fromConnector(
            new TestTtsConnector([
                'driver' => 'higgs',
                'url' => null,
                'metadata' => ['model' => 'higgs-v3', 'language' => 'de', 'default_male_voice_id' => 'custommale'],
            ]),
            new FakeTtsTransport(),
            new AudioCache($this->cacheDirectory)
        );

        $this->assertSame('higgs', $wrapper->getDriverName());
        $this->assertTrue($wrapper->getCapabilities()['voice_samples']);
        $this->assertSame('higgs-v3', $wrapper->getCapabilities()['higgs']['model']);
        $this->assertSame('custommale', $wrapper->genderDefaultVoiceId('male'));
        $this->assertSame('', $wrapper->genderDefaultVoiceId('female'));
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function createDriver(
        FakeTtsTransport $transport,
        string $url = 'http://127.0.0.1:8025',
        array $metadata = [],
        string $apiKey = ''
    ): HiggsTtsDriver {
        return new HiggsTtsDriver(
            new TTSDriverSettings('higgs', $url, $apiKey, 21, 'Higgs TTS 3', 'voiceid', $metadata),
            $transport,
            new AudioCache($this->cacheDirectory)
        );
    }

    /**
     * Writes a 16-bit PCM WAV and returns its path.
     */
    private function writeVoiceSample(string $name, int $size): string
    {
        $audio = str_repeat("\x01\x02", intdiv($size, 2));
        $bytes = 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
        $path = "{$this->voiceDirectory}/{$name}.wav";
        file_put_contents($path, $bytes);

        return $path;
    }
}
