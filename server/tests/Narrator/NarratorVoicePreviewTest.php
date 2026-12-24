<?php

/**
 * Narrator voice preview uses the profile connector and a fake TTS transport.
 *
 * The database has authoring rows, profiles, and connectors. It has no NPC,
 * draft, or transcript tables.
 */
declare(strict_types=1);

namespace Chim\Tests\Narrator;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Core\Entities\Base\AbstractTtsConnector;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Managers\CharacterManager\VoicePreview;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\Narrator\NarratorAuthoring;
use Chim\Managers\Narrator\NarratorVoicePreview;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NarratorVoicePreviewTest extends TestCase
{
    private const PLAY = '11111111-1111-4111-8111-111111111111';

    private const OTHER_PLAY = '33333333-3333-4333-8333-333333333333';
    private const NARRATOR = '22222222-2222-4222-8222-222222222222';

    private static Connection $connection;
    private static int $ownProfile;
    private static int $brokenProfile;
    private static int $missingProfile;

    private string $cacheDirectory;
    private string $voiceDirectory;

    /**
     * Stores two connectors and the profiles that route to them. No NPC rows.
     */
    public static function setUpBeforeClass(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractConfigSetting::class),
            $entityManager->getClassMetadata(AbstractTtsConnector::class),
            $entityManager->getClassMetadata(AbstractProfile::class),
        ]);
        $base = 900001;
        self::$ownProfile = $base;
        self::$brokenProfile = $base + 1;
        self::$missingProfile = $base + 2;
        $connection->insert('core_tts_connector', [
            'id' => 9, 'driver' => 'pockettts', 'label' => 'Narrator pocket', 'url' => 'http://127.0.0.1:8086',
            'api_badge_id' => null, 'metadata' => '{"language":"en"}',
        ]);
        $connection->insert('core_tts_connector', [
            'id' => 11, 'driver' => 'nope', 'label' => 'Broken', 'url' => 'http://secret.example/tts-key',
            'api_badge_id' => null, 'metadata' => null,
        ]);
        $profiles = [
            self::$ownProfile => 9,
            self::$brokenProfile => 11,
            self::$missingProfile => 99,
        ];
        foreach ($profiles as $profileId => $connectorId) {
            $connection->insert('core_profiles', ['id' => $profileId, 'tts_connector_id' => $connectorId]);
        }
        $connection->insert('core_config_setting', ['config_key' => ConfigManager::NPC_TTS_CONNECTOR_ID,
            'config_value' => '9', 'updated_at' => '2026-11-14 00:00:00']);
        $connection->executeStatement('CREATE TABLE core_playthrough (playthrough_id TEXT PRIMARY KEY)');
        $connection->executeStatement('CREATE TABLE core_narrator_authored ('
            . 'playthrough_id TEXT, narrator_id TEXT, revision INTEGER, imported_revision INTEGER, settings TEXT, field_revisions TEXT, '
            . 'retired BOOLEAN NOT NULL DEFAULT FALSE, branch_revision INTEGER)');
        foreach ([self::PLAY => 'femalenord', self::OTHER_PLAY => 'malenord'] as $playthrough => $voice) {
            $connection->insert('core_playthrough', ['playthrough_id' => $playthrough]);
            $settings = array_replace(NarratorAuthoring::defaultNarrator()['settings'], [
                'name' => 'Ada', 'voice' => $voice, 'profile_id' => self::$ownProfile,
            ]);
            $connection->insert('core_narrator_authored', [
                'playthrough_id' => $playthrough, 'narrator_id' => self::NARRATOR, 'revision' => 1,
                'imported_revision' => null, 'settings' => json_encode($settings, JSON_THROW_ON_ERROR), 'field_revisions' => '{}',
            ]);
        }
        self::$connection = $connection;
        Database::bootWith($entityManager);
    }

    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
        $this->voiceDirectory = TemporaryDirectory::create();
    }

    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->cacheDirectory);
        TemporaryDirectory::remove($this->voiceDirectory);
    }

    public function testSavedVoiceIsScopedToTheRequestedPlaythrough(): void
    {
        $before = $this->counts();
        $this->assertSame(
            ['profile_id' => self::$ownProfile, 'voice' => 'femalenord'],
            NarratorVoicePreview::savedSettings(self::PLAY, self::NARRATOR),
        );
        $this->assertSame('malenord', NarratorVoicePreview::savedSettings(self::OTHER_PLAY, self::NARRATOR)['voice']);
        $default = NarratorAuthoring::defaultNarrator();
        $this->assertSame($default['settings']['voice'], NarratorVoicePreview::savedSettings(self::PLAY, $default['id'])['voice']);
        $this->assertSame($before, $this->counts());

        $this->expectExceptionMessage('unknown_narrator');
        NarratorVoicePreview::savedSettings(self::PLAY, self::OTHER_PLAY);
    }

    /**
     * Readiness follows the profile connector, offers filters, and does not call the provider or reveal its URL.
     */
    public function testReadinessUsesProfileRoutingAndDoesNotCallTheProvider(): void
    {
        $transport = new FakeTtsTransport([self::wav()]);
        $preview = $this->preview($transport);
        $before = $this->counts();

        $own = $preview->describe(self::$ownProfile, 'femalenord');
        $fallback = $preview->describe(null, '');
        $unknownProfile = $preview->describe(999999, 'femalenord');
        $broken = $preview->describe(self::$brokenProfile, 'femalenord');
        $missing = $preview->describe(self::$missingProfile, 'femalenord');

        $this->assertTrue($own['previewable']);
        $this->assertSame(['label' => 'Narrator pocket', 'status' => 'ready'], $own['connector']);
        $this->assertSame('femalenord', $own['voice']['id']);
        $this->assertSame('provider_default', $fallback['voice']['source']);
        $this->assertSame($own['connector'], $fallback['connector']);
        $this->assertSame($fallback['connector'], $unknownProfile['connector']);
        $this->assertSame(['connector_unusable', false], [$broken['code'], $broken['previewable']]);
        $this->assertSame(['no_connector', false, null], [$missing['code'], $missing['previewable'], $missing['connector']]);
        $this->assertNotContains('book_reading', array_column($own['voice_filter_presets'], 'id'));
        $this->assertSame([], $transport->requests);
        $this->assertSame($before, $this->counts());
        $shown = json_encode([$own, $fallback, $unknownProfile, $broken, $missing], JSON_THROW_ON_ERROR);
        foreach (['127.0.0.1', 'secret.example', 'tts-key', 'voice_map', 'character_id', 'loudnorm', 'highpass'] as $secret) {
            $this->assertStringNotContainsString($secret, $shown);
        }
    }

    /**
     * A preview speaks the pronounced line through the shared sample path and leaves no audio or rows behind.
     *
     * No effect filter is applied, so a missing ffmpeg still returns the dry WAV.
     */
    public function testPreviewSpeaksPronouncedLineAndWritesNothing(): void
    {
        $samplePath = (new VoiceSampleCache($this->voiceDirectory))->store('femalenord', self::wav());
        $transport = new FakeTtsTransport([self::wav()]);
        $preview = $this->preview($transport, ffmpeg: $this->cacheDirectory . '/no-ffmpeg');
        $before = $this->counts();

        $audio = $preview->synthesize(self::$ownProfile, ' femalenord ', 'Jarl waits.');

        $this->assertSame(self::wav(), $audio);
        $this->assertCount(1, $transport->requests);
        $this->assertSame('Yarl waits.', $transport->lastBody()['input']);
        $this->assertSame($samplePath, $transport->lastBody()['voice_ref']);
        $this->assertArrayNotHasKey('character_id', $transport->lastBody());
        $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory . '/preview'));
        $this->assertSame($before, $this->counts());
    }

    /**
     * A named filter is used for that call only. A failure returns no audio, and an unknown filter never calls the provider.
     */
    public function testFilterOverrideStaysOnThePreview(): void
    {
        $transport = new FakeTtsTransport([self::wav()]);
        $preview = $this->preview($transport, ffmpeg: $this->cacheDirectory . '/no-ffmpeg');
        $directory = $this->cacheDirectory . '/preview';

        try {
            $preview->synthesize(self::$ownProfile, 'femalenord', 'Hello.', 'warm');
            $this->fail('A missing ffmpeg returned audio.');
        } catch (DomainException $exception) {
            $this->assertSame('filter_failed', $exception->getMessage());
        }
        $this->assertCount(1, $transport->requests);
        $this->assertSame([], TemporaryDirectory::listFiles($directory));

        $unused = new FakeTtsTransport([self::wav()]);
        $refusing = $this->preview($unused);
        try {
            $refusing->synthesize(self::$ownProfile, 'femalenord', 'Hello.', 'book_reading');
            $this->fail('The book filter was accepted.');
        } catch (DomainException $exception) {
            $this->assertSame('unknown_voice_filter', $exception->getMessage());
        }
        $this->assertSame([], $unused->requests);

        $dry = $this->preview(new FakeTtsTransport([self::wav()]), ffmpeg: $this->cacheDirectory . '/no-ffmpeg');
        $this->assertSame(self::wav(), $dry->synthesize(self::$ownProfile, 'femalenord', 'Hello.', 'none'));
    }

    /**
     * The preview body is not a save, and a draft still cannot carry a filter.
     */
    public function testPreviewBodyIsNotADraft(): void
    {
        $preview = json_encode([
            'playthrough_id' => self::PLAY, 'narrator_id' => self::NARRATOR, 'text' => 'Hello.',
        ], JSON_THROW_ON_ERROR);
        try {
            NarratorAuthoring::command($preview);
            $this->fail('A preview body was accepted as a save.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $settings = [
            'name' => 'Ada', 'personality' => '', 'background' => '', 'style' => '',
            'voice' => 'ada', 'profile_id' => 1, 'read_all_history' => false, 'voice_filter_preset' => 'warm',
        ];
        $draft = json_encode([
            'playthrough_id' => self::PLAY, 'narrator_id' => null, 'expected_revision' => null, 'settings' => $settings,
        ], JSON_THROW_ON_ERROR);
        try {
            NarratorAuthoring::command($draft);
            $this->fail('A draft accepted a voice filter.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }

        $read = NarratorVoicePreview::readInput($preview);
        $this->assertSame('none', $read['voice_filter_preset']);
        $this->assertSame(self::NARRATOR, $read['narrator_id']);
    }

    /**
     * @return array<string, array{0: string, 1: bool, 2?: string}>
     */
    public static function previewBodies(): array
    {
        $line = static fn (array $body): string => (string) json_encode($body);
        $save = [
            'playthrough_id' => self::PLAY, 'narrator_id' => null, 'expected_revision' => null,
            'settings' => ['name' => 'Ada'],
        ];

        $saved = ['playthrough_id' => self::PLAY, 'narrator_id' => self::NARRATOR];

        return [
            'plain line' => [$line($saved + ['text' => '  Hello.  ']), true],
            'null profile' => [$line($saved + ['text' => 'Hello.']), true],
            'filter' => [$line($saved + ['text' => 'Hi', 'voice_filter_preset' => 'warm']), true],
            'filter none' => [$line($saved + ['text' => 'Hi', 'voice_filter_preset' => 'none']), true],
            'save shape' => [$line($save), false],
            'target' => [$line($saved + ['text' => 'Hi', 'target_id' => self::PLAY]), false],
            'character' => [$line($saved + ['text' => 'Hi', 'character_id' => 1]), false],
            'profile override' => [$line($saved + ['profile_id' => 1, 'text' => 'Hi']), false],
            'unknown filter' => [$line($saved + ['text' => 'Hi', 'voice_filter_preset' => 'Warm']), false, 'unknown_voice_filter'],
            'book filter' => [$line($saved + ['text' => 'Hi', 'voice_filter_preset' => 'book_reading']), false, 'unknown_voice_filter'],
            '301 emoji' => [$line($saved + ['text' => str_repeat('😀', 301)]), false],
            'over 4096 bytes' => ['{"preview":"voice","profile_id":1,"voice":"ada","text":"Hi"}' . str_repeat(' ', 4096), false, 'too_large'],
        ];
    }

    /**
     * Only the preview object is accepted, and the line is trimmed.
     */
    #[DataProvider('previewBodies')]
    public function testPreviewInputIsBounded(string $body, bool $accepted, string $code = 'invalid_input'): void
    {
        try {
            $input = NarratorVoicePreview::readInput($body);
            $this->assertTrue($accepted, 'The body was accepted.');
            $this->assertSame(trim($input['text']), $input['text']);
        } catch (DomainException $exception) {
            $this->assertFalse($accepted, 'The body was refused.');
            $this->assertSame($code, $exception->getMessage());
        }
    }

    /**
     * Readiness requires the two saved coordinates.
     */
    public function testReadinessQueryRejectsRosterKeys(): void
    {
        $this->assertSame(
            ['playthrough_id' => self::PLAY, 'narrator_id' => self::NARRATOR],
            NarratorVoicePreview::readinessQuery(['playthrough_id' => self::PLAY, 'narrator_id' => self::NARRATOR]),
        );
        try {
            NarratorVoicePreview::readinessQuery(['preview' => 'voice', 'playthrough_id' => self::PLAY]);
            $this->fail('The readiness query accepted unexpected keys.');
        } catch (DomainException $exception) {
            $this->assertSame('invalid_input', $exception->getMessage());
        }
    }

    /**
     * Preview answers this machine or a user the web server logged in.
     *
     * A POST must still carry the preview marker from this server's own page.
     * A private-network peer, a client login header, and a login without
     * AUTH_TYPE stay refused.
     */
    public function testPreviewNeedsLocalAccessAndItsOwnMarker(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => NarratorVoicePreview::MARKER, 'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081', 'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
        $loggedIn = [
            'REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'chim.lan',
            'REMOTE_USER' => 'alice', 'AUTH_TYPE' => 'Basic',
        ];
        $loggedInPage = $loggedIn + [
            'HTTP_X_CHIM_REQUEST' => NarratorVoicePreview::MARKER, 'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://chim.lan', 'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
        $privatePage = [
            'REMOTE_ADDR' => '10.0.0.8', 'HTTP_HOST' => 'chim.lan',
            'HTTP_X_CHIM_REQUEST' => NarratorVoicePreview::MARKER, 'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://chim.lan', 'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_REMOTE_USER' => 'alice', 'HTTP_AUTH_TYPE' => 'Basic',
        ];

        $this->assertNull(NarratorVoicePreview::refusal($local, 'GET'));
        $this->assertNull(NarratorVoicePreview::refusal($page, 'POST'));
        $this->assertNull(NarratorVoicePreview::refusal($loggedIn, 'GET'));
        $this->assertNull(NarratorVoicePreview::refusal($loggedInPage, 'POST'));
        $this->assertNull(NarratorVoicePreview::refusal($loggedIn + ['HTTP_X_FORWARDED_FOR' => '10.0.0.1'], 'GET'));
        $this->assertSame('invalid_origin', NarratorVoicePreview::refusal($local, 'POST'));
        $this->assertSame('invalid_origin', NarratorVoicePreview::refusal($loggedIn, 'POST'));
        $this->assertSame('invalid_origin', NarratorVoicePreview::refusal(['HTTP_X_CHIM_REQUEST' => 'narrators'] + $page, 'POST'));
        $this->assertSame('invalid_origin', NarratorVoicePreview::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page, 'POST'));
        $this->assertSame('invalid_origin', NarratorVoicePreview::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $loggedInPage, 'POST'));
        $this->assertSame('invalid_origin', NarratorVoicePreview::refusal(['HTTP_SEC_FETCH_SITE' => 'cross-site'] + $loggedInPage, 'POST'));
        $this->assertNotSame('forbidden', NarratorVoicePreview::refusal(['REMOTE_ADDR' => '192.168.1.20'] + $local, 'GET'));
        $this->assertNotSame('forbidden', NarratorVoicePreview::refusal($privatePage, 'GET'));
        $this->assertNotSame('forbidden', NarratorVoicePreview::refusal($privatePage, 'POST'));
        $this->assertNotSame('forbidden', NarratorVoicePreview::refusal([
            'REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'chim.lan', 'REMOTE_USER' => 'alice',
        ], 'GET'));
        $this->assertNotSame('forbidden', NarratorVoicePreview::refusal($local + ['HTTP_X_FORWARDED_FOR' => '10.0.0.1'], 'GET'));
        foreach (NarratorVoicePreview::ERRORS as [$status, $message]) {
            $this->assertIsInt($status);
            $this->assertDoesNotMatchRegularExpression('#[/\\\\]|https?:|\#\d#', $message);
        }
    }

    /**
     * Another preview holding the shared lock is refused before the provider is called.
     */
    public function testPreviewIsRefusedWhileAnotherRuns(): void
    {
        $transport = new FakeTtsTransport([self::wav()]);
        $lock = fopen($this->cacheDirectory . '/preview.lock', 'c');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX));
        try {
            $this->preview($transport)->synthesize(self::$ownProfile, 'femalenord', 'Hello.');
            $this->fail('A locked preview spoke.');
        } catch (DomainException $exception) {
            $this->assertSame('busy', $exception->getMessage());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertSame([], $transport->requests);
    }

    private function preview(FakeTtsTransport $transport, string $ffmpeg = 'ffmpeg'): NarratorVoicePreview
    {
        return new NarratorVoicePreview(new VoicePreview(
            $this->cacheDirectory . '/preview',
            $this->cacheDirectory . '/preview.lock',
            $transport,
            new VoiceSampleCache($this->voiceDirectory),
            [5.0, 20.0, 45.0],
            $ffmpeg,
        ));
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach (['core_profiles', 'core_tts_connector', 'core_config_setting', 'core_narrator_authored'] as $table) {
            $counts[$table] = (int) self::$connection->fetchOne('SELECT COUNT(*) FROM ' . $table);
        }

        return $counts;
    }

    private static function wav(): string
    {
        $audio = str_repeat("\x01\x02", 1000);

        return 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
    }
}
