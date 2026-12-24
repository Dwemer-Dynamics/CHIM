<?php

/**
 * Tests Inworld emotion mapping, audio stream decoding, voice cloning, and voice listing.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Drivers\Tts\Drivers\InworldDriver;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\Exception\TTSRequestException;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\TTSDriverSettings;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InworldDriverTest extends TestCase
{
    private const API_KEY = 'aW53b3JsZC1zZWNyZXQ=';

    private string $cacheDirectory;
    private string $logFile;
    private string $previousErrorLog;

    /**
     * Gives every test an empty cache directory and captures the log.
     */
    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
        $this->logFile = $this->cacheDirectory . '-log.txt';
        $this->previousErrorLog = (string) ini_get('error_log');
        ini_set('error_log', $this->logFile);
    }

    /**
     * Removes the cache directory and restores the log destination.
     */
    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog);
        TemporaryDirectory::remove($this->cacheDirectory);
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    /**
     * The speech request carries the voice, model, regional language, clamped speed, and credential.
     */
    public function testSpeechPayload(): void
    {
        $transport = new FakeTtsTransport($this->streamLines(['abcd']));
        $driver = $this->createDriver($transport, ['model_id' => 'inworld-tts-2-flash', 'temperature' => 5]);

        $driver->synthesize('Hello there.', 'a.wav', '', [], 'ws__svenja', speed: 3.0, language: 'fr');

        $request = $transport->requests[0];
        $this->assertSame('https://api.inworld.ai/tts/v1/voice:stream', $request->url);
        $this->assertSame('Basic ' . self::API_KEY, $request->getHeaders()['Authorization']);
        $this->assertSame([
            'text' => 'Hello there.',
            'voiceId' => 'ws__svenja',
            'modelId' => 'inworld-tts-2-flash',
            'language' => 'fr-FR',
            'audioConfig' => ['audioEncoding' => 'LINEAR16', 'sampleRateHertz' => 22050, 'speakingRate' => 1.5],
            'temperature' => 2,
        ], $transport->lastBody());
    }

    /**
     * Lists moods and emotions together with the text Inworld should receive.
     *
     * @return array<string, array{string, array<string, string>, string}>
     */
    public static function deliveryTags(): array
    {
        return [
            'documented emotion' => ['', ['emotion' => 'angry', 'intensity' => 'strong'], '[angry] Leave.'],
            'mapped emotion' => ['', ['emotion' => 'Nervous', 'intensity' => 'moderate'], '[fearful] Leave.'],
            'unknown emotion' => ['', ['emotion' => 'smug', 'intensity' => 'strong'], 'Leave.'],
            'mild emotion' => ['', ['emotion' => 'angry', 'intensity' => 'mild'], 'Leave.'],
            'delivery mood' => ['whispering', ['emotion' => 'angry', 'intensity' => 'strong'], '[whispering] Leave.'],
            'no emotion' => ['', [], 'Leave.'],
        ];
    }

    /**
     * Moods and emotions become documented tags; anything else is left out.
     *
     * @param array<string, string> $emotion
     */
    #[DataProvider('deliveryTags')]
    public function testDeliveryTags(string $mood, array $emotion, string $expectedText): void
    {
        $transport = new FakeTtsTransport($this->streamLines(['abcd']));

        $this->createDriver($transport)->synthesize('Leave.', 'a.wav', $mood, $emotion, 'ws__svenja');

        $this->assertSame($expectedText, $transport->lastBody()['text']);
    }

    /**
     * Lists lines with a written stage direction together with the text Inworld should receive.
     *
     * @return array<string, array{string, string}>
     */
    public static function stageDirections(): array {
        return [
            'whisper inside the line' => ['As you command, (quiet whisper) my lord... I will.', '[whispering] As you command, my lord... I will.'],
            'whisper at the start' => ['(whispering) Follow me.', '[whispering] Follow me.'],
            'wrapped whisper' => ['(*whispers*) Stay close.', '[whispering] Stay close.'],
            'wrapped square cue' => ['[*whispers*] Stay close.', '[whispering] Stay close.'],
            'wrapped brace cue' => ['{*whisper quietly*} Stay close.', '[whispering] Stay close.'],
            'brace emotion' => ['{angry} Leave.', '[angry] Leave.'],
            'leading recipient' => ['(to Lord Aren) We should go.', 'We should go.'],
            'whisper before recipient' => ['(*whispers*) (to Lord Aren) Stay close.', '[whispering] Stay close.'],
            'recipient before whisper' => ['(to Lord Aren) (*whispers*) Stay close.', '[whispering] Stay close.'],
            'sound before recipient' => ['[laugh] (to Lord Aren) We should go.', '[laugh] We should go.'],
            'sound and whisper before recipient' => ['[sigh] (whispers) (to Lord Aren) Go.', '[whispering] [sigh] Go.'],
            'destination after words' => ['(whispers) Go (to Whiterun).', '[whispering] Go (to Whiterun).'],
            'unknown opening aside' => ['(later) (to Whiterun) we go.', '(later) (to Whiterun) we go.'],
            'ordinary introduction' => ['(to be honest) I doubt it.', '(to be honest) I doubt it.'],
            'destination' => ['I sent it (to Whiterun) yesterday.', 'I sent it (to Whiterun) yesterday.'],
            'emphasised aside' => ['It was (*very*) cold.', 'It was (*very*) cold.'],
            'laugh in asterisks' => ['*laughs softly* You are wicked.', '[laughing] You are wicked.'],
            'direction without a delivery' => ['(sighs) Fine.', 'Fine.'],
            'emphasis is kept' => ['It will be done. *now*... go.', 'It will be done. *now*... go.'],
            'an aside is kept' => ['The jarl (or so I hear) is ill.', 'The jarl (or so I hear) is ill.'],
            'misspelled whisper' => ['(whipser) Quiet.', '[whispering] Quiet.'],
            'bracketed whisper' => ['[whisper] Quiet.', '[whispering] Quiet.'],
            'modified direction' => ['(sighs deeply) Fine.', 'Fine.'],
            'literal aside' => ['Wait (the quiet one is here).', 'Wait (the quiet one is here).'],
            'sound and delivery' => ['[laugh] (whisper) Fine.', '[whispering] [laugh] Fine.'],
        ];
    }

    /**
     * A written stage direction is not spoken; a whisper or laugh becomes the line's delivery tag.
     */
    #[DataProvider('stageDirections')]
    public function testStageDirectionsAreNotSpoken(string $line, string $expectedText): void {
        $transport = new FakeTtsTransport($this->streamLines(['abcd']));

        $this->createDriver($transport)->synthesize($line, 'a.wav', '', [], 'ws__svenja');

        $this->assertSame($expectedText, $transport->lastBody()['text']);
    }

    /** A cue alone has no words to send to the provider. */
    public function testDirectionAloneDoesNotStartSpeech(): void {
        $transport = new FakeTtsTransport();
        $result = $this->createDriver($transport)->synthesize('(whispers)', 'a.wav', '', [], 'ws__svenja');

        self::assertFalse($result);
        self::assertSame([], $transport->requests);
    }

    /**
     * Text that already starts with a tag, and models without tag support, get no extra tag.
     */
    public function testNoTagIsAddedWhenNotWanted(): void
    {
        $angry = ['emotion' => 'angry', 'intensity' => 'strong'];
        $transport = new FakeTtsTransport($this->streamLines(['abcd']));

        $this->createDriver($transport)->synthesize('[smug] Nice swing.', 'a.wav', '', $angry, 'v');
        $this->assertSame('[smug] Nice swing.', $transport->lastBody()['text']);

        $this->createDriver($transport, ['model_id' => 'inworld-tts-1'])->synthesize('Leave.', 'b.wav', '', $angry, 'v');
        $this->assertSame('Leave.', $transport->lastBody()['text']);
    }

    /**
     * Audio pieces split across reads are decoded, stripped of their headers, and saved as one WAV file.
     */
    public function testStreamedAudioBecomesOneWavFile(): void
    {
        $stream = implode('', $this->streamLines(['first-', 'second']));
        $transport = new FakeTtsTransport(str_split($stream, 7), 200, 'application/json');
        $driver = $this->createDriver($transport);

        $path = $driver->synthesize('Hello.', 'line.wav', '', [], 'ws__svenja');

        $this->assertMatchesRegularExpression('#^' . preg_quote($this->cacheDirectory, '#') . '/[0-9a-f]{64}\.wav$#', (string) $path);
        $this->assertSame([basename((string) $path)], TemporaryDirectory::listFiles($this->cacheDirectory));
        $wav = (string) file_get_contents($path);
        $this->assertSame('RIFF', substr($wav, 0, 4));
        $this->assertSame('WAVE', substr($wav, 8, 4));
        $this->assertSame(36 + 12, unpack('V', substr($wav, 4, 4))[1]);
        $this->assertSame(22050, unpack('V', substr($wav, 24, 4))[1]);
        $this->assertSame('data', substr($wav, 36, 4));
        $this->assertSame(12, unpack('V', substr($wav, 40, 4))[1]);
        $this->assertSame('first-second', substr($wav, 44));
    }

    /**
     * An error line in the stream fails the job and publishes nothing.
     */
    public function testErrorInStreamFailsJob(): void
    {
        $lines = $this->streamLines(['first']);
        $lines[] = json_encode(['error' => ['code' => 3, 'message' => 'Voice not found']]) . "\n";
        $driver = $this->createDriver(new FakeTtsTransport($lines, 200, 'application/json'));
        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'ws__missing'));

        $this->expectException(TTSRequestException::class);
        $this->expectExceptionMessageIsOrContains('Voice not found');

        try {
            $driver->process($job);
        } finally {
            $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));
        }
    }

    /**
     * A stream without audio is an error, even though the header room was written.
     */
    public function testStreamWithoutAudioFails(): void
    {
        $driver = $this->createDriver(new FakeTtsTransport(["{\"result\":{}}\n"], 200, 'application/json'));

        $this->assertFalse($driver->synthesize('Hello.', 'line.wav', '', [], 'ws__svenja'));
        $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));
    }

    /**
     * Provider errors are explained without revealing the API key.
     */
    public function testHttpErrorHidesApiKey(): void
    {
        $body = json_encode(['code' => 16, 'message' => 'Invalid credential ' . self::API_KEY]);
        $driver = $this->createDriver(new FakeTtsTransport([$body], 401, 'application/json'));
        $job = $driver->open(new TTSRequest('Hello.', 'line.wav', 'ws__svenja'));

        try {
            $driver->process($job);
            $this->fail('The error status was accepted.');
        } catch (TTSRequestException $exception) {
            $this->assertSame(401, $exception->getHttpStatus());
            $this->assertStringContainsString('Invalid credential [redacted]', $exception->getMessage());
            $this->assertStringNotContainsString(self::API_KEY, $exception->getMessage());
        }

        $this->assertStringNotContainsString(self::API_KEY, (string) file_get_contents($this->logFile));
        $this->assertStringNotContainsString(self::API_KEY, var_export($this->createDriver(new FakeTtsTransport()), true));
    }

    /**
     * A missing API key or voice is reported before anything is sent.
     */
    public function testKeyAndVoiceAreRequired(): void
    {
        try {
            new InworldDriver(
                new TTSDriverSettings('inworld', InworldDriver::DEFAULT_URL),
                new FakeTtsTransport(),
                new AudioCache($this->cacheDirectory)
            );
            $this->fail('A connector without a key was accepted.');
        } catch (TTSConfigurationException $exception) {
            $this->assertStringContainsString('API badge', $exception->getMessage());
        }

        $transport = new FakeTtsTransport();
        $this->assertFalse($this->createDriver($transport)->synthesize('Hello.', 'a.wav', '', [], ''));
        $this->assertSame([], $transport->requests);
    }

    /**
     * Skyrim voice types go through the imported voice map; Inworld voice IDs and unmapped names are sent as they are.
     */
    public function testImportedVoiceMapResolvesSkyrimVoiceTypes(): void
    {
        $voiceMap = ['femalenord' => 'default-tydi4czz1k-u2fcmye4b7w__femalenord', 'MaleNord' => 'ws__malenord'];
        $driver = $this->createDriver(new FakeTtsTransport(), [
            'imported_chim_voice_compat' => ['voice_map' => $voiceMap],
            'default_voice' => 'ws__narrator',
        ]);

        $this->assertSame('default-tydi4czz1k-u2fcmye4b7w__femalenord', $driver->resolveVoiceId('femalenord'));
        $this->assertSame('default-tydi4czz1k-u2fcmye4b7w__femalenord', $driver->resolveVoiceId(' FemaleNord '));
        $this->assertSame('ws__malenord', $driver->resolveVoiceId('malenord'));
        $this->assertSame('ws__svenja', $driver->resolveVoiceId('ws__svenja'));
        $this->assertSame('femaleelfhaughty', $driver->resolveVoiceId('femaleelfhaughty'));
        $this->assertSame('ws__narrator', $driver->resolveVoiceId(''));

        // The map may also be stored as JSON text, and the mapped voice is what Inworld receives.
        $transport = new FakeTtsTransport($this->streamLines(['abcd']));
        $driver = $this->createDriver($transport, ['imported_chim_voice_compat' => json_encode(['voice_map' => $voiceMap])]);
        $driver->synthesize('Hello there.', 'a.wav', '', [], 'femalenord');
        $this->assertSame('default-tydi4czz1k-u2fcmye4b7w__femalenord', $transport->lastBody()['voiceId']);
    }

    /**
     * Cloning sends the sample and transcript to the workspace, returns the new ID, and logs no audio.
     */
    public function testCloneVoice(): void
    {
        $sample = $this->buildWav(str_repeat('voice', 100));
        $transport = new FakeTtsTransport([json_encode(['voice' => ['voiceId' => 'myws__svenja']])], 200, 'application/json');
        $driver = $this->createDriver($transport, ['workspace' => 'workspaces/myws', 'language' => 'de']);

        $voiceId = $driver->cloneVoice('svenja', $sample, 'Hello, traveller.');

        $this->assertSame('myws__svenja', $voiceId);
        $this->assertSame('https://api.inworld.ai/voices/v1/workspaces/myws/voices:clone', $transport->requests[0]->url);
        $body = $transport->lastBody();
        $this->assertSame('svenja', $body['displayName']);
        $this->assertSame('de-DE', $body['langCode']);
        $this->assertSame([['audioData' => base64_encode($sample), 'transcription' => 'Hello, traveller.']], $body['voiceSamples']);
        $this->assertStringNotContainsString(base64_encode($sample), (string) file_get_contents($this->logFile));
    }

    /**
     * Lists clone requests that must be refused before anything is sent.
     *
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function invalidClones(): array
    {
        return [
            'no name' => [' ', 'wav', ['workspace' => 'myws']],
            'not wav' => ['svenja', 'mp3', ['workspace' => 'myws']],
            'too large' => ['svenja', 'large', ['workspace' => 'myws']],
            'no workspace' => ['svenja', 'wav', []],
        ];
    }

    /**
     * Invalid samples, names, and missing workspaces are refused without a request.
     *
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('invalidClones')]
    public function testInvalidClonesAreRefused(string $name, string $sampleKind, array $metadata): void
    {
        $sample = match ($sampleKind) {
            'wav' => $this->buildWav('voice data'),
            'mp3' => 'ID3' . str_repeat("\0", 100),
            'large' => $this->buildWav(str_repeat("\0", 8388608)),
        };
        $transport = new FakeTtsTransport();

        try {
            $this->createDriver($transport, $metadata)->cloneVoice($name, $sample);
            $this->fail('The clone request was accepted.');
        } catch (TTSRequestException | TTSConfigurationException) {
            $this->assertSame([], $transport->requests);
        }
    }

    /**
     * Voice listing follows the pages and leaves out voices cloned in other workspaces.
     */
    public function testListVoicesFollowsPagesAndWorkspace(): void
    {
        $transport = new FakeTtsTransport([json_encode([
            'voices' => [
                ['voiceId' => 'myws__svenja', 'displayName' => 'svenja', 'langCode' => 'en-US', 'source' => 'IVC'],
                ['voiceId' => 'other__bob', 'displayName' => 'bob'],
            ],
            'nextPageToken' => 'page 2',
        ])], 200, 'application/json');
        $transport->thenReply([json_encode(['voices' => [['voiceId' => 'Ashley', 'displayName' => 'Ashley', 'source' => 'SYSTEM']]])]);
        $driver = $this->createDriver($transport, ['workspace' => 'myws']);

        $voices = $driver->listVoices();

        $this->assertSame(['myws__svenja', 'Ashley'], array_column($voices, 'id'));
        $this->assertSame('svenja', $voices[0]['name']);
        $this->assertSame('GET', $transport->requests[0]->method);
        $this->assertStringContainsString('pageToken=page%202', $transport->requests[1]->url);
    }

    /**
     * Sound tags come from the connector's tag dictionary, else the documented list, and not for tts-1.
     */
    public function testNonVerbalTags(): void
    {
        $transport = new FakeTtsTransport();
        $dictionary = json_encode(['tags' => [
            ['on' => true, 'tag' => 'growl', 'type' => 'sound'],
            ['on' => false, 'tag' => 'yawn', 'type' => 'sound'],
            ['on' => true, 'tag' => 'smug', 'type' => 'style'],
        ]]);

        $this->assertContains('laugh', $this->createDriver($transport)->getNonVerbalTags());
        $this->assertSame(['growl'], $this->createDriver($transport, ['PARALINGUISTIC_TAGS_DICTIONARY' => $dictionary])->getNonVerbalTags());
        $this->assertSame([], $this->createDriver($transport, ['model_id' => 'inworld-tts-1'])->getNonVerbalTags());
    }

    /**
     * Capabilities keep their common shape and follow the model in use.
     */
    public function testCapabilities(): void
    {
        $capabilities = $this->createDriver(new FakeTtsTransport())->getCapabilities();

        $this->assertContains('en', $capabilities['languages']);
        $this->assertTrue($capabilities['supports_emotion']);
        $this->assertTrue($capabilities['supports_non_verbal_sounds']);
        $this->assertFalse($capabilities['prompt']);
        $this->assertSame('audio+text', $capabilities['cloning']);

        $driver = $this->createDriver(new FakeTtsTransport());
        $driver->configure(['model_id' => 'inworld-tts-1']);
        $this->assertFalse($driver->getCapabilities()['supports_emotion']);
    }

    /**
     * Creates a driver with a test key that stores audio in the test cache directory.
     *
     * @param array<string, mixed> $metadata
     */
    private function createDriver(FakeTtsTransport $transport, array $metadata = []): InworldDriver
    {
        return new InworldDriver(
            new TTSDriverSettings('inworld', InworldDriver::DEFAULT_URL, self::API_KEY, 7, 'Inworld', 'voiceid', $metadata),
            $transport,
            new AudioCache($this->cacheDirectory)
        );
    }

    /**
     * Builds the stream lines Inworld sends, each holding a WAV piece with its own header.
     *
     * @param array<int, string> $audioPieces
     * @return array<int, string>
     */
    private function streamLines(array $audioPieces): array
    {
        return array_map(
            fn (string $audio): string => json_encode(['result' => ['audioContent' => base64_encode($this->buildWav($audio))]]) . "\n",
            $audioPieces
        );
    }

    /**
     * Wraps raw audio in a minimal WAV header.
     */
    private function buildWav(string $audio): string
    {
        return 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 22050, 44100, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
    }
}
