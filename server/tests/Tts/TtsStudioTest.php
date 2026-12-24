<?php

/**
 * Tests the TTS Studio service: who may use it, its input, listing and replacing samples, and auditions.
 *
 * No provider is contacted: auditions speak through a recording stand-in for
 * the voice preview's speech, and connectors are built in memory.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Core\Entities\System\TtsConnector;
use Chim\Drivers\Tts\Audio\VoiceSampleConverter;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\Storage\VoiceSampleConflictException;
use Chim\Managers\TtsStudio\TtsStudio;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use Chim\Tests\Tts\Support\TestTtsConnector;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TtsStudioTest extends TestCase
{
    private string $directory;
    private VoiceSampleCache $samples;
    /** @var list<array{int|null, string, string}> */
    private array $spoken = [];

    /**
     * Gives every test an empty sample directory.
     */
    protected function setUp(): void
    {
        $this->directory = TemporaryDirectory::create();
        $this->samples = new VoiceSampleCache($this->directory . '/voices');
        $this->spoken = [];
    }

    /**
     * Removes the sample directory.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->directory);
    }

    /**
     * Reads need LocalAccess; changes also need the Studio marker from this server's own page.
     */
    public function testRequestsNeedLocalAccessAndPostsTheStudioPage(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => 'tts-studio', 'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081', 'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];

        $this->assertNull(TtsStudio::refusal($local, 'GET'));
        $this->assertNull(TtsStudio::refusal($page, 'POST'));
        $this->assertSame('invalid_origin', TtsStudio::refusal($local, 'POST'));
        $this->assertSame('invalid_origin', TtsStudio::refusal(['HTTP_X_CHIM_REQUEST' => 'voice-preview'] + $page, 'POST'));
        $this->assertSame('invalid_origin', TtsStudio::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page, 'POST'));
        // The page itself cannot unlock a request from elsewhere, nor through a proxy.
        $this->assertNotSame('forbidden', TtsStudio::refusal(['REMOTE_ADDR' => '192.168.1.20'] + $page, 'POST'));
        $this->assertNotSame('forbidden', TtsStudio::refusal(['REMOTE_ADDR' => '192.168.1.20'] + $local, 'GET'));
        $this->assertNotSame('forbidden', TtsStudio::refusal($local + ['HTTP_X_FORWARDED_FOR' => '10.0.0.1'], 'GET'));
        foreach (array_keys(TtsStudio::ERRORS) as $code) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $code);
        }
    }

    /**
     * Only the upload and the audition take a body, each with its own bound.
     */
    public function testBodiesAreBoundedPerRoute(): void
    {
        $this->assertSame(intdiv(VoiceSampleConverter::MAX_INPUT_BYTES * 4, 3) + 65536, TtsStudio::maxBodyBytes('tts/studio/sample', 'POST'));
        $this->assertSame(TtsStudio::MAX_AUDITION_BODY_BYTES, TtsStudio::maxBodyBytes('tts/studio/audition', 'POST'));
        $this->assertSame(TtsStudio::MAX_AUDITION_BODY_BYTES, TtsStudio::maxBodyBytes('tts/studio/provider-test', 'POST'));
        $this->assertSame(TtsStudio::MAX_ADMIN_BODY_BYTES, TtsStudio::maxBodyBytes('tts/studio/voice', 'POST'));
        $this->assertSame(TtsStudio::MAX_FALLBACK_BODY_BYTES, TtsStudio::maxBodyBytes('tts/studio/fallbacks', 'POST'));
        $this->assertNull(TtsStudio::maxBodyBytes('tts/studio/sample', 'GET'));
        $this->assertNull(TtsStudio::maxBodyBytes('tts/studio/providers', 'POST'));
        $this->assertNull(TtsStudio::maxBodyBytes('tts/studio', 'POST'));
    }

    /**
     * An upload names the voice, carries base64 audio and says which sample it replaces, null for none.
     */
    #[DataProvider('sampleBodies')]
    public function testSampleInputIsChecked(string $body, ?string $code): void
    {
        try {
            $input = TtsStudio::readSampleInput($body);
            $this->assertNull($code, 'The body was accepted.');
            $this->assertSame('malenord', $input['voice_id']);
            $this->assertSame('RIFFdata', $input['audio']);
        } catch (DomainException $exception) {
            $this->assertSame($code, $exception->getMessage());
        }
    }

    /**
     * Upload bodies and the failure code each gives, null when accepted.
     *
     * @return array<string, array{string, string|null}>
     */
    public static function sampleBodies(): array
    {
        $body = static fn (array $values): string => json_encode($values + ['voice_id' => 'MaleNord', 'audio' => base64_encode('RIFFdata'), 'expected_sha256' => null]);

        return [
            'no sample expected' => [$body([]), null],
            'sample expected' => [$body(['expected_sha256' => str_repeat('a', 64)]), null],
            'expected missing' => [json_encode(['voice_id' => 'malenord', 'audio' => base64_encode('RIFFdata')]), 'invalid_input'],
            'expected upper case' => [$body(['expected_sha256' => str_repeat('A', 64)]), 'invalid_input'],
            'expected short' => [$body(['expected_sha256' => 'abc']), 'invalid_input'],
            'extra field' => [$body(['path' => '/etc/passwd']), 'invalid_input'],
            'path as voice' => [$body(['voice_id' => '../secrets']), 'invalid_input'],
            'voice not text' => [$body(['voice_id' => ['malenord']]), 'invalid_input'],
            'audio not base64' => [$body(['audio' => '***']), 'invalid_input'],
            'audio empty' => [$body(['audio' => '']), 'invalid_input'],
            'list' => ['["malenord"]', 'invalid_input'],
            'not JSON' => ['voice_id=malenord', 'invalid_input'],
            'too large' => [str_repeat(' ', (int) TtsStudio::maxBodyBytes('tts/studio/sample', 'POST') + 1), 'too_large'],
        ];
    }

    /**
     * An audition names a connector by ID, a voice and a line of 1 to 300 characters.
     */
    #[DataProvider('auditionBodies')]
    public function testAuditionInputIsChecked(string $body, ?string $text): void
    {
        try {
            $input = TtsStudio::readAuditionInput($body);
            $this->assertSame(['connector_id' => 9, 'voice_id' => 'malenord', 'text' => $text], $input);
        } catch (DomainException $exception) {
            $this->assertNull($text, 'A valid body was refused.');
            $this->assertContains($exception->getMessage(), ['invalid_input', 'too_large']);
        }
    }

    /**
     * Audition bodies and the line kept, null when refused.
     *
     * @return array<string, array{string, string|null}>
     */
    public static function auditionBodies(): array
    {
        $body = static fn (array $values): string => json_encode($values + ['connector_id' => 9, 'voice_id' => 'malenord', 'text' => 'Hello.']);

        return [
            'valid' => [$body([]), 'Hello.'],
            'trimmed' => [$body(['text' => "\u{00A0} Hello.\n"]), 'Hello.'],
            'longest' => [$body(['text' => str_repeat('é', 300)]), str_repeat('é', 300)],
            'too long' => [$body(['text' => str_repeat('a', 301)]), null],
            'blank' => [$body(['text' => '   ']), null],
            'control character' => [$body(['text' => "Hi\u{0007}"]), null],
            'connector as text' => [$body(['connector_id' => '9']), null],
            'connector zero' => [$body(['connector_id' => 0]), null],
            'URL instead of connector' => [json_encode(['url' => 'http://evil.example', 'voice_id' => 'malenord', 'text' => 'Hi']), null],
            'extra field' => [$body(['save' => true]), null],
            'too large' => [str_repeat(' ', TtsStudio::MAX_AUDITION_BODY_BYTES + 1), null],
        ];
    }

    /**
     * The overview takes sizes and hashes from the sample files and shows connectors without their settings.
     */
    public function testOverviewListsSamplesAndConnectorsOnly(): void
    {
        $this->samples->store('malenord', self::wav(), ['source_path' => "Sound\\Voice\\Skyrim.esm\\MaleNord\\a.fuz\x07"]);
        $this->samples->store('femalenord', self::wav(3000));
        // Details beside a file may be stale; the file is what is listed.
        file_put_contents($this->directory . '/voices/femalenord.wav', self::wav(4000));
        $connectors = [
            new TestTtsConnector(['id' => 9, 'label' => 'Local audio.cpp', 'metadata' => ['api_key' => 'secret']]),
            new TestTtsConnector(['id' => 7, 'driver' => ' Inworld ', 'label' => 'Inworld', 'url' => 'https://user:secret@api.example', 'apiBadgeId' => 3]),
            new TestTtsConnector(['id' => 1, 'driver' => 'retired']),
        ];

        $overview = $this->studio()->overview($connectors);

        $this->assertSame([
            ['voice_id' => 'femalenord', 'sha256' => hash('sha256', self::wav(4000)), 'bytes' => strlen(self::wav(4000))],
            ['voice_id' => 'malenord', 'sha256' => hash('sha256', self::wav()), 'bytes' => strlen(self::wav()), 'source_path' => 'Sound\\Voice\\Skyrim.esm\\MaleNord\\a.fuz'],
        ], $overview['samples']);
        $this->assertSame([
            ['id' => 9, 'label' => 'Local audio.cpp', 'driver' => 'pockettts'],
            ['id' => 7, 'label' => 'Inworld', 'driver' => 'inworld'],
        ], $overview['connectors']);
        $this->assertSame([], $this->spoken);
    }

    /**
     * A stored sample is returned with its hash; a voice without one is "unknown_sample".
     */
    public function testSampleIsReturnedWithItsHash(): void
    {
        $this->samples->store('malenord', self::wav());

        $this->assertSame(['audio' => self::wav(), 'sha256' => hash('sha256', self::wav())], $this->studio()->sample('malenord'));
        $this->assertStudioFails('unknown_sample', fn () => $this->studio()->sample('femalenord'));
        // A file that is not WAV under a sample's name is not served as one.
        file_put_contents($this->directory . '/voices/femalenord.wav', str_repeat('x', 100));
        $this->assertStudioFails('unknown_sample', fn () => $this->studio()->sample('femalenord'));
    }

    /**
     * An upload is converted like the export's samples and replaces only the sample the page saw.
     */
    public function testUploadReplacesOnlyTheSampleSeen(): void
    {
        $this->requireFfmpeg();
        $studio = $this->studio();

        $stored = $studio->storeSample('malenord', self::wav(9600), null);
        $wav = (string) file_get_contents($this->directory . '/voices/malenord.wav');
        $this->assertSame(['voice_id' => 'malenord', 'sha256' => hash('sha256', $wav), 'bytes' => strlen($wav)], $stored);
        $this->assertSame($stored, $studio->currentSample('malenord'));

        // The export stores a sample meanwhile: an upload from the page that saw the first is refused and keeps it.
        $this->samples->store('malenord', self::wav(2000));
        foreach ([$stored['sha256'], null] as $expected) {
            try {
                $studio->storeSample('malenord', self::wav(4800), $expected);
                $this->fail('A stale upload replaced the sample.');
            } catch (VoiceSampleConflictException $conflict) {
                $this->assertSame(hash('sha256', self::wav(2000)), $conflict->currentSha256);
            }
        }
        $this->assertSame(self::wav(2000), file_get_contents($this->directory . '/voices/malenord.wav'));

        $replaced = $studio->storeSample('malenord', self::wav(4800), hash('sha256', self::wav(2000)));
        $this->assertSame(hash('sha256', (string) file_get_contents($this->directory . '/voices/malenord.wav')), $replaced['sha256']);
    }

    /**
     * Files that are neither game voice files nor WAV are refused before ffmpeg runs, and nothing is stored.
     */
    public function testUploadOfOtherFilesIsRefused(): void
    {
        $studio = new TtsStudio($this->samples, new VoiceSampleConverter('/nonexistent/ffmpeg'));

        $this->assertStudioFails('invalid_audio', fn () => $studio->storeSample('malenord', 'ID3 mp3 data', null));
        $this->assertStudioFails('invalid_audio', fn () => $studio->storeSample('malenord', 'FUZE' . str_repeat("\0", 4), null));
        $this->assertStudioFails('unavailable', fn () => $studio->storeSample('malenord', self::wav(), null));
        $this->assertNull($this->samples->currentSha256('malenord'));
    }

    /**
     * A connector speaking from samples auditions a voice that has one, through the shared speech, unchanged.
     */
    public function testAuditionSpeaksFromTheSample(): void
    {
        $connector = new TestTtsConnector(['id' => 9]);
        $this->assertStudioFails('voice_not_spoken', fn () => $this->studio()->audition($connector, 'malenord', 'Hello.'));
        $this->assertSame([], $this->spoken);

        $this->samples->store('malenord', self::wav());
        $audio = $this->studio()->audition($connector, 'malenord', 'Hello.');

        $this->assertSame(self::wav(800), $audio);
        $this->assertSame([[9, 'malenord', 'Hello.']], $this->spoken);
        $this->assertSame(['.samples.lock', 'malenord.json', 'malenord.wav'], TemporaryDirectory::listFiles($this->directory . '/voices'));
    }

    /**
     * A connector with a voice map auditions only voices the map names; others would be its default voice.
     */
    public function testAuditionNeedsAnExplicitMappingOrASample(): void
    {
        $map = ['imported_chim_voice_compat' => ['voice_map' => ['MaleNord' => 'nord_m_01']]];
        $mapped = new TestTtsConnector(['id' => 5, 'driver' => 'chatterbox', 'url' => 'http://127.0.0.1:8020', 'metadata' => $map]);
        $unmapped = new TestTtsConnector(['id' => 6, 'driver' => 'chatterbox', 'url' => 'http://127.0.0.1:8020']);
        $remote = new TestTtsConnector(['id' => 8, 'url' => 'http://tts.example:8086']);
        // A sample is no use to a connector that does not speak from samples, nor to a remote audio.cpp.
        $this->samples->store('femalenord', self::wav());

        $this->assertSame(self::wav(800), $this->studio()->audition($mapped, 'malenord', 'Hi.'));
        $this->assertStudioFails('voice_not_spoken', fn () => $this->studio()->audition($mapped, 'femalenord', 'Hi.'));
        $this->assertStudioFails('voice_not_spoken', fn () => $this->studio()->audition($unmapped, 'malenord', 'Hi.'));
        $this->assertStudioFails('voice_not_spoken', fn () => $this->studio()->audition($unmapped, 'femalenord', 'Hi.'));
        $this->assertStudioFails('voice_not_spoken', fn () => $this->studio()->audition($remote, 'femalenord', 'Hi.'));
        $this->assertSame([[5, 'malenord', 'Hi.']], $this->spoken);
    }

    /**
     * Unusable connectors, a missing speech service, audio that is not WAV and speech failures use fixed codes.
     */
    public function testAuditionFailuresUseFixedCodes(): void
    {
        $this->samples->store('malenord', self::wav());
        $connector = new TestTtsConnector(['id' => 9]);

        $this->assertStudioFails('connector_unusable', fn () => $this->studio()->audition(new TestTtsConnector(['driver' => 'nope']), 'malenord', 'Hi.'));
        $this->assertStudioFails('unavailable', fn () => (new TtsStudio($this->samples))->audition($connector, 'malenord', 'Hi.'));
        $this->assertStudioFails('provider_failed', fn () => (new TtsStudio($this->samples, speak: static fn (): string => '{"detail":"x"}'))
            ->audition($connector, 'malenord', 'Hi.'));
        $busy = new TtsStudio($this->samples, speak: static fn (): string => throw new DomainException('busy'));
        $this->assertStudioFails('busy', fn () => $busy->audition($connector, 'malenord', 'Hi.'));
        $this->assertSame([], $this->spoken);
    }

    /**
     * Creates a Studio on the test samples whose speech records each line and answers a small WAV.
     */
    private function studio(): TtsStudio
    {
        return new TtsStudio($this->samples, speak: function (TtsConnector $connector, string $voiceId, string $text): string {
            $this->spoken[] = [$connector->getId(), $voiceId, $text];

            return self::wav(800);
        });
    }

    /**
     * Checks that a Studio call fails with the given code of TtsStudio::ERRORS.
     */
    private function assertStudioFails(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail("The Studio did not fail with \"{$code}\".");
        } catch (DomainException $exception) {
            $this->assertSame($code, $exception->getMessage());
            $this->assertArrayHasKey($code, TtsStudio::ERRORS);
        }
    }

    /**
     * Skips a conversion test on machines without ffmpeg.
     */
    private function requireFfmpeg(): void
    {
        if (trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('ffmpeg is not installed.');
        }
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
