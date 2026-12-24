<?php

/**
 * Tests TTS Studio provider administration against scripted replies.
 *
 * No provider, database, or credential file is contacted. The API key in
 * these tests is a fixture the assertions check is not repeated in results.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Managers\TtsStudio\MemoryStudioState;
use Chim\Managers\TtsStudio\StudioAdmin;
use Chim\Managers\TtsStudio\StudioCatalog;
use Chim\Managers\TtsStudio\StudioFallbackOverrides;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use Chim\Tests\Tts\Support\TestTtsConnector;
use DomainException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class StudioAdminTest extends TestCase
{
    private const SECRET = 'super-secret-key';

    private string $directory;
    private VoiceSampleCache $samples;
    private MemoryStudioState $state;
    private AudioCache $audio;

    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::create();
        $this->samples = new VoiceSampleCache($this->directory . '/voices');
        $this->state = new MemoryStudioState();
        $this->audio = new AudioCache($this->directory . '/audio');
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->directory);
    }

    public function testInventoryNamesTheProvidersAndHidesTheConnectorAddress(): void
    {
        $listed = $this->admin(new FakeTtsTransport())->inventory([
            new TestTtsConnector([
                'id' => 4,
                'driver' => 'xtts-fastapi',
                'label' => 'Local XTTS',
                'url' => 'http://127.0.0.1:8020',
            ]),
        ]);
        $encoded = json_encode($listed, JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['pockettts', 'chatterbox', 'xtts', 'higgs', 'omnivoice', 'cartesia', 'inworld'],
            array_column($listed['providers'], 'id'),
        );
        $providers = array_column($listed['providers'], null, 'id');
        $this->assertFalse($providers['higgs']['operations']['audio_cpp']['sync']);
        $this->assertFalse($providers['pockettts']['operations']['audio_cpp']['sync']);
        $this->assertTrue($providers['pockettts']['operations']['standard']['sync']);
        $this->assertFalse($providers['xtts']['operations']['standard']['unsync']);
        $this->assertTrue($providers['cartesia']['operations']['account']['unsync']);
        $this->assertSame('single', $listed['batch']);
        $this->assertSame('xtts', $listed['connectors'][0]['provider']);
        $this->assertTrue($listed['connectors'][0]['endpoint_present']);
        $this->assertStringNotContainsString('127.0.0.1', $encoded);
        $this->assertStringNotContainsString('8020', $encoded);
        $this->assertSame([], (new FakeTtsTransport())->requests);
    }

    public function testStudioAndSpeechUseTheSameDriverOrder(): void
    {
        $studio = (new ReflectionClass(StudioAdmin::class))->getConstant('DRIVER_CLASSES');
        $speech = (new ReflectionClass(TTSWrapper::class))->getConstant('DRIVERS');

        $this->assertSame(array_keys($speech), array_keys($studio));
    }

    public function testABodyCannotNameAnAddress(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('invalid_input');
        StudioAdmin::readJson(
            json_encode(['connector_id' => 4, 'url' => 'http://evil.example'], JSON_THROW_ON_ERROR),
            1000,
            ['connector_id'],
        );
    }

    public function testXttsUploadUsesTheConnectorAndKeepsTheLocalSampleDistinct(): void
    {
        $transport = new FakeTtsTransport(['ok'], 200, 'application/json');
        $transport->thenReply(['["malenord"]'], 200, 'application/json');
        $this->store('malenord');
        $result = $this->admin($transport)->voice($this->xtts(), 'malenord', 'sync', null);
        $encoded = json_encode($result, JSON_THROW_ON_ERROR);

        $this->assertTrue($result['success']);
        $this->assertTrue($result['local_sample']);
        $this->assertTrue($result['remote_changed']);
        $this->assertSame('uploaded', $result['effect']);
        $this->assertSame('http://127.0.0.1:8020/upload_sample', $transport->requests[0]->url);
        $this->assertStringContainsString('name="wavFile"', $transport->requests[0]->body);
        $this->assertStringContainsString('name="force"', $transport->requests[0]->body);
        $this->assertSame('http://127.0.0.1:8020/speakers_list', $transport->requests[1]->url);
        $this->assertStringNotContainsString('evil.example', $encoded);
        $this->assertStringNotContainsString('8020', $encoded);
    }

    public function testXttsUnsyncIsUnsupportedAndSendsNothing(): void
    {
        $transport = new FakeTtsTransport();
        try {
            $this->admin($transport)->voice($this->xtts(), 'malenord', 'unsync', null);
            $this->fail('Unsync was accepted.');
        } catch (DomainException $exception) {
            $this->assertSame('unsupported', $exception->getMessage());
        }
        $this->assertSame([], $transport->requests);
    }

    public function testAudioCppDoesNotUploadASampleItAlreadyReadsByReference(): void
    {
        $transport = new FakeTtsTransport(['{}'], 200, 'application/json');
        $transport->thenReply(['{}'])->thenReply(['{}']);
        $this->store('malenord');
        try {
            $this->admin($transport)->voice($this->pocket(), 'malenord', 'sync', null);
            $this->fail('audio.cpp upload was accepted.');
        } catch (DomainException $exception) {
            $this->assertSame('unsupported', $exception->getMessage());
        }
        $this->assertCount(3, $transport->requests);
        foreach ($transport->requests as $request) {
            $this->assertSame('GET', $request->method);
            $this->assertStringNotContainsString('upload_sample', $request->url);
        }
    }

    public function testAudioCppTestSpeaksTheLocalSampleAndDoesNotUploadIt(): void
    {
        $transport = new FakeTtsTransport(['{}'], 200, 'application/json');
        $transport->thenReply(['{}'])->thenReply(['{}'])->thenReply([$this->wav()], 200, 'audio/wav');
        $this->store('malenord');
        $spoken = $this->admin($transport)->providerTest($this->pocket(), 'malenord', null);
        $speech = $transport->requests[3];

        $this->assertSame('none', $spoken['prepared']);
        $this->assertStringStartsWith('RIFF', $spoken['audio']);
        $this->assertStringContainsString('/v1/audio/speech', $speech->url);
        $this->assertArrayHasKey('voice_ref', $transport->lastBody());
        foreach ($transport->requests as $request) {
            $this->assertStringNotContainsString('upload_sample', $request->url);
        }
    }

    public function testProviderTestUploadsOnceWhenXttsCannotSpeakTheVoiceYet(): void
    {
        $transport = new FakeTtsTransport(['{"detail":"missing"}'], 500, 'application/json');
        $transport->thenReply(['ok'], 200, 'application/json');
        $transport->thenReply(['["malenord"]'], 200, 'application/json');
        $transport->thenReply([$this->wav()], 200, 'audio/wav');
        $this->store('malenord');
        $spoken = $this->admin($transport)->providerTest($this->xtts(), 'malenord', null);

        $this->assertSame('uploaded', $spoken['prepared']);
        $this->assertStringContainsString('/tts_to_audio/', $transport->requests[0]->url);
        $this->assertSame('http://127.0.0.1:8020/upload_sample', $transport->requests[1]->url);
        $this->assertStringContainsString('/tts_to_audio/', $transport->requests[3]->url);
        $this->assertSame(StudioCatalog::TEST_TEXT, json_decode($transport->requests[3]->body, true, 8, JSON_THROW_ON_ERROR)['text']);
    }

    public function testOmniVoiceSelectionSwitchesTheActiveLibraryOnTheConnector(): void
    {
        $libraries = json_encode([
            ['id' => 'en', 'name' => 'English', 'active' => true],
            ['id' => 'sk', 'name' => 'Slovak', 'active' => false],
        ], JSON_THROW_ON_ERROR);
        $transport = new FakeTtsTransport([$libraries], 200, 'application/json');
        $transport->thenReply(['{}'], 200, 'application/json');
        $transport->thenReply([$libraries], 200, 'application/json');
        $result = $this->admin($transport)->libraries($this->omnivoice(), 'sk');

        $this->assertTrue($result['switched_remote_library']);
        $this->assertSame('sk', $result['selected']);
        $this->assertSame('en', $result['speech_language']);
        $this->assertSame('http://127.0.0.1:8021/active_language', $transport->requests[1]->url);
        $this->assertSame('sk', json_decode($transport->requests[1]->body, true, 8, JSON_THROW_ON_ERROR)['language']);
        $this->assertStringNotContainsString('8021', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testSpeakersSeparateALocalSampleFromNamesOnlyTheServerHas(): void
    {
        $transport = new FakeTtsTransport(['["malenord","femalenord"]'], 200, 'application/json');
        $this->store('malenord');
        $listed = $this->admin($transport)->speakers($this->xtts(), null);

        $this->assertSame('provider', $listed['speaker_source']);
        $this->assertSame(['malenord'], $listed['matched']);
        $this->assertSame(['femalenord'], $listed['remote_only']);
        $this->assertSame([], $listed['local_only']);
        $this->assertSame('malenord', $listed['local_samples'][0]['voice_id']);
    }

    public function testCartesiaCloneUsesTheDonorCloneCallAndNotTheSpeechDriver(): void
    {
        $transport = new FakeTtsTransport(['{"voices":[]}'], 200, 'application/json');
        $transport->thenReply(['{"id":"cart_voice_1"}'], 200, 'application/json');
        $this->store('malenord');
        $result = $this->admin($transport, $this->key(...))->voice($this->cartesia(), 'malenord', 'sync', null);

        $this->assertSame('cloned', $result['effect']);
        $this->assertTrue($result['managed']);
        $this->assertSame('https://api.cartesia.ai/voices?is_owner=true&limit=100&q=malenord', $transport->requests[0]->url);
        $this->assertSame('2026-03-01', $transport->requests[0]->getHeaders()['Cartesia-Version']);
        $this->assertSame('https://api.cartesia.ai/voices/clone', $transport->requests[1]->url);
        $this->assertSame('2024-11-13', $transport->requests[1]->getHeaders()['Cartesia-Version']);
        $this->assertArrayNotHasKey('Authorization', $transport->requests[1]->getHeaders());
        $this->assertStringContainsString('name="clip"', $transport->requests[1]->body);
        $this->assertStringContainsString('name="mode"', $transport->requests[1]->body);
        $this->assertStringNotContainsString(self::SECRET, json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testCartesiaUnsyncForgetsTheCacheAndDeleteRemovesOnlyAManagedVoice(): void
    {
        $transport = new FakeTtsTransport(['{"voices":[]}'], 200, 'application/json');
        $transport->thenReply(['{"id":"cart_voice_1"}'], 200, 'application/json');
        $transport->thenReply(['{"voices":[]}'], 200, 'application/json');
        $transport->thenReply(['{"id":"cart_voice_1"}'], 200, 'application/json');
        $transport->thenReply(['{}'], 200, 'application/json');
        $this->store('malenord');
        $admin = $this->admin($transport, $this->key(...));
        $connector = $this->cartesia();
        $admin->voice($connector, 'malenord', 'sync', null);
        $forgotten = $admin->voice($connector, 'malenord', 'unsync', null);

        $this->assertSame('cache_forgotten', $forgotten['effect']);
        $this->assertFalse($forgotten['remote_changed']);
        $this->assertCount(2, $transport->requests);
        $admin->voice($connector, 'malenord', 'sync', null);
        $deleted = $admin->voice($connector, 'malenord', 'delete', null);

        $this->assertTrue($deleted['success']);
        $this->assertSame('DELETE', $transport->requests[array_key_last($transport->requests)]->method);
        $this->assertSame('https://api.cartesia.ai/voices/cart_voice_1', $transport->requests[array_key_last($transport->requests)]->url);
        $this->assertSame('2026-03-01', $transport->requests[array_key_last($transport->requests)]->getHeaders()['Cartesia-Version']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($deleted, JSON_THROW_ON_ERROR));
    }

    public function testInworldCloneUsesTheWorkspaceOnTheConnector(): void
    {
        $transport = new FakeTtsTransport(['{"voices":[]}'], 200, 'application/json');
        $transport->thenReply(['{"voice":{"voiceId":"iw_voice_1"}}'], 200, 'application/json');
        $this->store('malenord');
        $result = $this->admin($transport, $this->key(...))->voice($this->inworld(), 'malenord', 'sync', null);

        $this->assertSame('cloned', $result['effect']);
        $this->assertStringContainsString('/voices/v1/voices', $transport->requests[0]->url);
        $this->assertSame('https://api.inworld.ai/voices/v1/workspaces/myws/voices:clone', $transport->requests[1]->url);
        $this->assertSame('malenord', json_decode($transport->requests[1]->body, true, 8, JSON_THROW_ON_ERROR)['displayName']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testInworldWithoutAWorkspaceDoesNotCallTheProvider(): void
    {
        $transport = new FakeTtsTransport();
        $connector = new TestTtsConnector([
            'id' => 9,
            'driver' => 'inworld',
            'label' => 'Inworld',
            'url' => 'https://api.inworld.ai',
            'apiBadgeId' => 4,
            'metadata' => ['language' => 'en'],
        ]);
        try {
            $this->admin($transport, $this->key(...))->voice($connector, 'malenord', 'sync', null);
            $this->fail('A workspace was not required.');
        } catch (DomainException $exception) {
            $this->assertSame('not_configured', $exception->getMessage());
        }
        $this->assertSame([], $transport->requests);
    }

    public function testFallbackOverridesUseTheBuiltinRaces(): void
    {
        $admin = $this->admin(new FakeTtsTransport());
        $submitted = [];
        foreach (StudioFallbackOverrides::RACES as $race => $definition) {
            $submitted[$race] = ['male' => $definition['male'], 'female' => $definition['female']];
        }
        $submitted['NordRace']['female'] = '';
        $saved = $admin->saveFallbacks($submitted);

        $this->assertTrue($saved['consumed_by_runtime']);
        $this->assertSame('', $saved['races'][0]['female']['voice_id']);
        $this->assertSame('override', $saved['races'][0]['female']['source']);
        $this->assertSame('', (new StudioFallbackOverrides($this->state))->override('Nord', 'female'));
        $this->assertSame('malenord', (new StudioFallbackOverrides($this->state))->override('NordRace', 'male'));
        $this->assertNull((new StudioFallbackOverrides($this->state))->override('NotARace', 'male'));
    }

    public function testStatusDoesNotRepeatTheServiceAddress(): void
    {
        $transport = new FakeTtsTransport(['{"provider":"xtts-fastapi"}'], 200, 'application/json');
        $status = $this->admin($transport)->status($this->xtts());
        $encoded = json_encode($status, JSON_THROW_ON_ERROR);

        $this->assertSame('connected', $status['code']);
        $this->assertSame('xtts-fastapi', $status['detected_provider']);
        $this->assertTrue($status['reachable']);
        $this->assertStringNotContainsString('127.0.0.1', $encoded);
        $this->assertStringNotContainsString('http', $encoded);
    }

    private function admin(FakeTtsTransport $transport, ?callable $key = null): StudioAdmin
    {
        return new StudioAdmin($this->samples, $this->state, $transport, $this->audio, $key);
    }

    private function key(TtsConnector $connector, string $driver, string $url): string
    {
        return self::SECRET;
    }

    private function store(string $voiceId): void
    {
        $this->samples->store($voiceId, $this->wav());
    }

    private function wav(): string
    {
        $audio = str_repeat("\x01\x02", 1000);

        return 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
    }

    private function xtts(): TestTtsConnector
    {
        return new TestTtsConnector([
            'id' => 4,
            'driver' => 'xtts-fastapi',
            'label' => 'Local XTTS',
            'url' => 'http://127.0.0.1:8020',
            'metadata' => ['language' => 'en'],
        ]);
    }

    private function pocket(): TestTtsConnector
    {
        return new TestTtsConnector([
            'id' => 5,
            'driver' => 'pockettts',
            'label' => 'audio.cpp',
            'url' => 'http://127.0.0.1:8086',
            'metadata' => ['api_format' => 'audio_cpp', 'language' => 'en'],
        ]);
    }

    private function omnivoice(): TestTtsConnector
    {
        return new TestTtsConnector([
            'id' => 6,
            'driver' => 'omnivoice',
            'label' => 'OmniVoice',
            'url' => 'http://127.0.0.1:8021',
            'metadata' => ['service_language' => 'en'],
        ]);
    }

    private function cartesia(): TestTtsConnector
    {
        return new TestTtsConnector([
            'id' => 8,
            'driver' => 'cartesia',
            'label' => 'Cartesia',
            'url' => 'https://api.cartesia.ai',
            'apiBadgeId' => 3,
            'metadata' => ['language' => 'en'],
        ]);
    }

    private function inworld(): TestTtsConnector
    {
        return new TestTtsConnector([
            'id' => 9,
            'driver' => 'inworld',
            'label' => 'Inworld',
            'url' => 'https://api.inworld.ai',
            'apiBadgeId' => 4,
            'metadata' => ['workspace' => 'myws', 'language' => 'en'],
        ]);
    }
}
