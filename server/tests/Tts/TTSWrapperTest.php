<?php

/**
 * Tests connector loading, API key lookup, metadata rules, and the blocking helpers of TTSWrapper,
 * and the NPC voice choice and voice preview built on it.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractApiBadge;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractNpc;
use Chim\Core\Entities\Base\AbstractNpcActor;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Core\Entities\Base\AbstractTtsConnector;
use Chim\Core\Entities\System\Profile;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Drivers\Tts\Exception\TTSConfigurationException;
use Chim\Drivers\Tts\NpcVoiceFallback;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\TTSProcessResult;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Managers\CharacterManager\NpcVoice;
use Chim\Managers\CharacterManager\VoicePreview;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use Chim\Tests\Tts\Support\TestTtsConnector;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TTSWrapperTest extends TestCase
{
    private const AUDIO = ['RIFF', 'audio'];

    private static int $badgeId;
    private static int $emptyBadgeId;
    private string $cacheDirectory;
    private string $voiceDirectory;

    /**
     * Stores API badges, profiles, connectors and NPCs in an in-memory SQLite database used by the entities.
     */
    public static function setUpBeforeClass(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractApiBadge::class),
            $entityManager->getClassMetadata(AbstractTtsConnector::class),
            $entityManager->getClassMetadata(AbstractProfile::class),
            $entityManager->getClassMetadata(AbstractNpc::class),
            $entityManager->getClassMetadata(AbstractNpcActor::class),
            $entityManager->getClassMetadata(AbstractConfigSetting::class),
        ]);
        // Global chooses connector 7. The assigned profile may override it.
        $connection->insert('core_config_setting', ['config_key' => \Chim\Managers\ConfigManager\ConfigManager::NPC_TTS_CONNECTOR_ID,
            'config_value' => '7', 'updated_at' => '2026-11-14 00:00:00']);
        // Profile 4 chooses a connector with an unknown driver (#11), profile 5 one that does not exist (#12).
        foreach ([[1, 7], [2, 9], [3, null], [4, 11], [5, 12]] as [$profileId, $ttsConnectorId]) {
            $connection->insert('core_profiles', ['id' => $profileId, 'tts_connector_id' => $ttsConnectorId]);
        }

        $badge = new AbstractApiBadge('inworld', 'inworld-badge-key');
        $emptyBadge = new AbstractApiBadge('empty', '  ');
        $entityManager->persist($badge);
        $entityManager->persist($emptyBadge);
        $entityManager->flush();
        self::$badgeId = (int) $badge->getId();
        self::$emptyBadgeId = (int) $emptyBadge->getId();

        $connectors = [
            [7, 'inworld', 'Inworld', null, self::$badgeId, '{"imported_chim_voice_compat":{"voice_map":{"femalenord":"ws__femalenord"}}}'],
            [9, 'pockettts', 'Local audio.cpp', 'http://127.0.0.1:8086', null, '{"language":"en"}'],
            [11, 'nope', 'Broken', 'http://127.0.0.1:9', null, null],
        ];
        foreach ($connectors as [$id, $driver, $label, $url, $badgeId, $metadata]) {
            $connection->insert('core_tts_connector', [
                'id' => $id, 'driver' => $driver, 'label' => $label, 'url' => $url, 'api_badge_id' => $badgeId, 'metadata' => $metadata,
            ]);
        }
        // 13 and 14 opt into per-gender defaults. Legacy fallback_* values are present and must stay unused.
        // 15 stores a number and a form description, which are not voice IDs.
        $gendered = [
            [13, 'pockettts', 'Gendered local', 'http://127.0.0.1:8086', null,
                '{"language":"en","fallback_male":"malenord","fallback_female":"femalenord",'
                . '"default_male_voice_id":"custommale","default_female_voice_id":"customfemale"}'],
            [14, 'inworld', 'Gendered Inworld', null, self::$badgeId,
                '{"imported_chim_voice_compat":{"voice_map":{"femalenord":"ws__femalenord"}},'
                . '"fallback_male":"not-a-voice","default_female_voice_id":"femalenord","default_male_voice_id":"  "}'],
            [15, 'pockettts', 'Unusable defaults', 'http://127.0.0.1:8086', null,
                '{"fallback_female":"femalenord","default_female_voice_id":12,'
                . '"default_male_voice_id":{"type":"text","description":"unused"}}'],
        ];
        foreach ($gendered as [$id, $driver, $label, $url, $badgeId, $metadata]) {
            $connection->insert('core_tts_connector', [
                'id' => $id, 'driver' => $driver, 'label' => $label, 'url' => $url, 'api_badge_id' => $badgeId, 'metadata' => $metadata,
            ]);
        }
        foreach ([[6, 13], [7, 14], [8, 15]] as [$profileId, $ttsConnectorId]) {
            $connection->insert('core_profiles', ['id' => $profileId, 'tts_connector_id' => $ttsConnectorId]);
        }
        // NPC 101 has its own profile, 102 a profile without a connector, 103 none; 104 and 105 have broken connectors.
        // 101 saves no voice filter, 102 one written loosely, 104 one the catalogue does not offer; 103 has only the
        // legacy metadata key, which is no longer read. 106 to 110 have no saved voice and differ in their actor links.
        $npcs = [
            [101, 2, 'FemaleNord', null, null],
            [102, 3, 'femalenord', ' Warm ', null],
            [103, null, null, null, '{"tts_filter_preset":"warm"}'],
            [104, 4, 'malenord', 'book_reading', null],
            [105, 5, 'malenord', null, null],
            [106, 2, null, null, null],
            [107, 2, null, null, null],
            [108, 2, null, null, null],
            [109, 2, null, null, null],
            [110, null, null, null, null],
            // 111 to 119 exercise per-gender defaults. 115 has an explicit saved voice.
            [111, 6, null, null, null],
            [112, 6, null, null, null],
            [113, 7, null, null, null],
            [114, 7, null, null, null],
            [115, 6, 'SavedVoice', null, null],
            [116, 6, null, null, null],
            [117, 6, null, null, null],
            [118, 6, null, null, null],
            [119, 7, null, null, null],
            [120, 8, null, null, null],
        ];
        foreach ($npcs as [$id, $profileId, $voiceId, $voiceFilter, $metadata]) {
            $connection->insert('core_npc', [
                'character_id' => $id, 'canonical_name' => "NPC {$id}", 'profile_id' => $profileId,
                'voiceid' => $voiceId, 'voicefilter' => $voiceFilter, 'metadata' => $metadata,
            ]);
        }
        // 103 and 106 have links that all give femalenord; 107 links that disagree, 108 one without race, 109 none;
        // 110 a voice its Inworld connector does not map; 102 a link that a saved voice overrides.
        $actors = [
            [102, 'Skyrim.esm', '00000102', 'ImperialRace', 'male'],
            [103, 'Skyrim.esm', '00000103', 'NordRace', 'female'],
            [106, 'Skyrim.esm', '00000106', 'NordRace', 'female'],
            [106, 'Other.esp', '00000106', 'Nord', 'F'],
            [107, 'Skyrim.esm', '00000107', 'NordRace', 'female'],
            [107, 'Other.esp', '00000107', 'ImperialRace', 'female'],
            [108, 'Skyrim.esm', '00000108', 'NordRace', 'female'],
            [108, 'Other.esp', '00000108', null, 'female'],
            [110, 'Skyrim.esm', '00000110', 'DarkElfRace', 'male'],
            // 111 agrees on female while the race voices differ. 112 disagrees on gender.
            // 116 and 118 have no known gender. 117 has no actor. 120 is female with no usable default ID.
            [111, 'Skyrim.esm', '00000111', 'NordRace', 'female'],
            [111, 'Other.esp', '00000111', 'ImperialRace', 'Female'],
            [112, 'Skyrim.esm', '00000112', 'NordRace', 'male'],
            [112, 'Other.esp', '00000112', 'NordRace', 'female'],
            [113, 'Skyrim.esm', '00000113', 'DarkElfRace', 'male'],
            [114, 'Skyrim.esm', '00000114', 'NordRace', 'female'],
            [115, 'Skyrim.esm', '00000115', 'NordRace', 'female'],
            [116, 'Skyrim.esm', '00000116', 'NordRace', 'other'],
            [118, 'Skyrim.esm', '00000118', 'NordRace', null],
            [119, 'Skyrim.esm', '00000119', 'ImperialRace', 'female'],
            [120, 'Skyrim.esm', '00000120', 'NordRaceVampire', 'female'],
        ];
        foreach ($actors as [$characterId, $plugin, $refId, $race, $gender]) {
            $connection->insert('core_npc_actor', ['character_id' => $characterId, 'plugin' => $plugin, 'refid' => $refId, 'race' => $race, 'gender' => $gender]);
        }

        Database::bootWith($entityManager);
    }

    /**
     * Gives every test an empty audio cache directory.
     */
    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
        $this->voiceDirectory = TemporaryDirectory::create();
    }

    /**
     * Removes the audio cache directory.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->cacheDirectory);
        TemporaryDirectory::remove($this->voiceDirectory);
    }

    /**
     * The driver column selects the driver, ignoring case and surrounding spaces.
     */
    public function testDriverIsSelectedFromConnector(): void
    {
        $pocket = $this->createWrapper(new TestTtsConnector(['driver' => ' PocketTTS ']));
        $inworld = $this->createWrapper(new TestTtsConnector(['driver' => 'inworld', 'url' => null, 'apiBadgeId' => self::$badgeId]));

        $this->assertSame('pockettts', $pocket->getDriverName());
        $this->assertSame('inworld', $inworld->getDriverName());
        $this->assertSame('voiceid', $pocket->getVoiceField());
    }


    /**
     * The wrapper reports its connector and the provider voice that speaks, which callers put in cache keys.
     */
    public function testWrapperReportsConnectorAndResolvedVoice(): void
    {
        $pocket = $this->createWrapper(new TestTtsConnector());
        $inworld = $this->createWrapper(new TestTtsConnector([
            'id' => 7,
            'driver' => 'inworld',
            'url' => null,
            'apiBadgeId' => self::$badgeId,
            'metadata' => ['imported_chim_voice_compat' => ['voice_map' => ['femalenord' => 'ws__femalenord']]],
        ]));

        $this->assertSame(4, $pocket->getConnectorId());
        $this->assertSame('femalenord', $pocket->resolveVoiceId('femalenord'));
        $this->assertSame(7, $inworld->getConnectorId());
        $this->assertSame('ws__femalenord', $inworld->resolveVoiceId('femalenord'));
    }

    /**
     * A Chatterbox connector speaks a voice prepared on the server, through its own endpoint and with a checked WAV.
     */
    public function testChatterboxConnectorSpeaksPreparedVoice(): void
    {
        $transport = new FakeTtsTransport([self::wav()]);
        $chatterbox = $this->createWrapper(new TestTtsConnector([
            'driver' => 'chatterbox',
            'url' => 'http://127.0.0.1:8020',
            'metadata' => ['imported_chim_voice_compat' => ['voice_map' => ['FemaleNord' => 'nord_f_01']]],
        ]), $transport);

        $path = $chatterbox->run(new TTSRequest('Hello.', 'line.wav', 'femalenord'));

        $this->assertSame('chatterbox', $chatterbox->getDriverName());
        $this->assertSame('nord_f_01', $chatterbox->resolveVoiceId('femalenord'));
        $this->assertSame('http://127.0.0.1:8020/tts_to_audio/', $transport->requests[0]->url);
        $this->assertSame(['text' => 'Hello.', 'speaker_wav' => 'nord_f_01', 'language' => 'en'], $transport->lastBody());
        $this->assertSame(self::wav(), file_get_contents((string) $path));
    }

    /**
     * A connector that does not exist in the database is a configuration error.
     */
    public function testMissingConnectorIsRejected(): void
    {
        $this->expectException(TTSConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('TTS connector #999 does not exist');

        TTSWrapper::fromConnectorId(999);
    }

    /**
     * Lists connectors that cannot be used, with part of the expected explanation.
     *
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unusableConnectors(): array
    {
        return [
            'unknown driver' => [['driver' => 'no-such-driver'], 'unknown driver "no-such-driver"'],
            'empty driver' => [['driver' => null], 'unknown driver'],
            'missing url' => [['url' => ' '], 'needs a URL'],
            'not http' => [['url' => 'ftp://host/tts'], 'http or https URL'],
            'missing badge' => [['apiBadgeId' => 9999], 'API badge #9999, which does not exist'],
            'list metadata' => [['metadata' => ['en', 'voicetype']], 'not a JSON object'],
            'inworld without key' => [['driver' => 'inworld'], 'needs an API badge'],
        ];
    }

    /**
     * Unusable connectors stop with a configuration error and no fallback.
     *
     * @param array<string, mixed> $values
     */
    #[DataProvider('unusableConnectors')]
    public function testUnusableConnectorsAreRejected(array $values, string $expectedMessage): void
    {
        $this->expectException(TTSConfigurationException::class);
        $this->expectExceptionMessageIsOrContains($expectedMessage);

        $this->createWrapper(new TestTtsConnector($values));
    }

    /**
     * A badge with an empty key is rejected, even for drivers that do not need one.
     */
    public function testEmptyBadgeKeyIsRejected(): void
    {
        $this->expectException(TTSConfigurationException::class);
        $this->expectExceptionMessageIsOrContains('has an empty API key');

        $this->createWrapper(new TestTtsConnector(['apiBadgeId' => self::$emptyBadgeId]));
    }

    /**
     * The badge key is sent to Inworld, whose public URL is used when the connector has none.
     */
    public function testBadgeKeyAndDefaultUrlReachInworld(): void
    {
        $transport = new FakeTtsTransport();
        $wrapper = $this->createWrapper(
            new TestTtsConnector(['driver' => 'inworld', 'url' => '', 'apiBadgeId' => self::$badgeId]),
            $transport
        );

        $wrapper->open(new TTSRequest('Hello.', 'a.wav', 'ws__svenja'));

        $this->assertSame('https://api.inworld.ai/tts/v1/voice:stream', $transport->requests[0]->url);
        $this->assertSame('Basic inworld-badge-key', $transport->requests[0]->getHeaders()['Authorization']);
    }

    /**
     * Form descriptions stored in the metadata are ignored, so the driver uses its defaults.
     *
     * This is how the seeded PocketTTS connectors store "model" and "api_format".
     */
    public function testMetadataFormDescriptionsAreIgnored(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $wrapper = $this->createWrapper(new TestTtsConnector(['metadata' => [
            'model' => ['type' => 'string', 'description' => 'audio.cpp model id. Default: pocket-tts.'],
            'api_format' => ['type' => 'select', 'values' => ['audio_cpp', 'legacy'], 'description' => 'PocketTTS API format.'],
            'language' => 'en',
        ]]), $transport);

        $wrapper->synthesize('Hello.', 'a.wav', '', [], 'svenja');

        $this->assertSame('http://127.0.0.1:8086/v1/audio/speech', $transport->requests[0]->url);
        $this->assertSame('pocket-tts', $transport->lastBody()['model']);
        $this->assertSame('audio_cpp', $wrapper->getCapabilities()['pockettts']['api_format']);
    }

    /**
     * run() waits for the audio, passes the result to the callback, and returns the path.
     */
    public function testRunReturnsPathAndCallsCallback(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $wrapper = $this->createWrapper(new TestTtsConnector(), $transport);
        $received = null;

        $path = $wrapper->run(new TTSRequest('Hello.', 'line.wav', 'svenja'), static function (TTSProcessResult $result) use (&$received): void {
            $received = $result;
        });

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}\.wav$/', (string) $received?->cacheKey);
        $this->assertSame($this->cacheDirectory . '/' . $received?->cacheKey, $path);
        $this->assertSame($path, $received?->audioPath);
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * A malformed dialogue language hint still speaks, in the connector's language; a valid one is kept.
     */
    #[DataProvider('languageHints')]
    public function testDialogueLanguageHintFallsBackToConnectorLanguage(mixed $hint, string $expectedLanguage): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $wrapper = $this->createWrapper(new TestTtsConnector(['metadata' => ['language' => 'de']]), $transport);

        $path = $wrapper->run(new TTSRequest('Hello.', 'line.wav', 'svenja', language: TTSRequest::optionalLanguage($hint)));

        $this->assertIsString($path);
        $this->assertSame($this->cacheDirectory, dirname($path));
        $this->assertSame(implode('', self::AUDIO), file_get_contents($path));
        $this->assertSame($expectedLanguage, $transport->lastBody()['language']);
    }

    /**
     * Lists language hints an LLM reply may carry and the language the provider receives.
     *
     * @return array<string, array{mixed, string}>
     */
    public static function languageHints(): array
    {
        return [
            'missing' => [null, 'de'],
            'blank' => ['  ', 'de'],
            'not text' => [7, 'de'],
            'not a code' => ['english please', 'de'],
            'code' => ['fr', 'fr'],
            'locale' => [' pt_BR ', 'pt-br'],
        ];
    }

    /**
     * run() and synthesize() return false on provider failures and leave no files behind.
     */
    public function testBlockingHelpersReturnFalseOnFailure(): void
    {
        $transport = new FakeTtsTransport(['{"detail":"boom"}'], 500, 'application/json');
        $wrapper = $this->createWrapper(new TestTtsConnector(), $transport);

        $this->assertFalse($wrapper->run(new TTSRequest('Hello.', 'line.wav', 'svenja')));
        $this->assertFalse($wrapper->synthesize('Hello.', 'line.wav', '', [], 'svenja'));
        $this->assertSame([], TemporaryDirectory::listFiles($this->cacheDirectory));
        $this->assertSame(1, $transport->lastConnection->closeCount);
    }

    /**
     * An unsafe cache key makes synthesize() return false without contacting the provider.
     */
    public function testUnsafeCacheKeyIsRefused(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $wrapper = $this->createWrapper(new TestTtsConnector(), $transport);

        $this->assertFalse($wrapper->synthesize('Hello.', '../escape.wav', '', [], 'svenja'));
        $this->assertSame([], $transport->requests);
    }

    /**
     * A provider that speaks from samples gets the cached sample of the voice, by path for a local service.
     */
    public function testCachedVoiceSampleIsGivenToAudioCpp(): void
    {
        $samplePath = (new VoiceSampleCache($this->voiceDirectory))->store('femalenord', self::wav());
        $transport = new FakeTtsTransport(self::AUDIO);
        $wrapper = $this->createWrapper(new TestTtsConnector(), $transport);

        $this->assertNotFalse($wrapper->synthesize('Hello.', 'a.wav', '', [], 'FemaleNord'));
        $this->assertSame($samplePath, $transport->lastBody()['voice_ref']);

        $job = $wrapper->open(new TTSRequest('Hello again.', 'b.wav', voiceId: 'femalenord'));
        $wrapper->close($job);
        $this->assertSame($samplePath, $transport->lastBody()['voice_ref']);

        // A voice without a sample falls back to the default voice on a local service, as before.
        $wrapper->synthesize('Hello.', 'c.wav', '', [], 'malenord');
        $this->assertSame('alba', $transport->lastBody()['voice']);
    }

    /**
     * A remote service receives the cached sample inline.
     */
    public function testCachedVoiceSampleIsSentInlineToRemoteService(): void
    {
        (new VoiceSampleCache($this->voiceDirectory))->store('femalenord', self::wav());
        $transport = new FakeTtsTransport(self::AUDIO);
        $wrapper = $this->createWrapper(new TestTtsConnector(['url' => 'http://tts.example:8086']), $transport);

        $wrapper->synthesize('Hello.', 'a.wav', '', [], 'femalenord');

        $this->assertSame(['type' => 'base64', 'data' => base64_encode(self::wav())], $transport->lastBody()['voice_ref']);
    }

    /**
     * Providers that do not speak from samples never receive one.
     */
    public function testProvidersWithoutSampleSupportGetNoSample(): void
    {
        (new VoiceSampleCache($this->voiceDirectory))->store('femalenord', self::wav());
        $transport = new FakeTtsTransport(self::AUDIO);
        $wrapper = $this->createWrapper(new TestTtsConnector(['url' => 'http://127.0.0.1:8020/tts_to_audio']), $transport);

        $this->assertFalse($wrapper->getCapabilities()['voice_samples']);
        $wrapper->synthesize('Hello.', 'a.wav', '', [], 'femalenord');

        $this->assertSame('femalenord', $transport->lastBody()['speaker_wav']);
    }

    /**
     * The legacy race and gender table gives a voice only for a known race and a readable gender.
     */
    public function testFallbackCandidateFollowsLegacyRaceAndGender(): void
    {
        $this->assertSame('femalenord', NpcVoiceFallback::candidate('NordRace', 'female'));
        $this->assertSame('maleelfhaughty', NpcVoiceFallback::candidate('high elf', 'Male'));
        $this->assertSame('femaleelfhaughty', NpcVoiceFallback::candidate('Altmer', 'F'));
        $this->assertSame('malechild', NpcVoiceFallback::candidate('NordChildRace', 'm'));
        $this->assertSame('maleeventoned', NpcVoiceFallback::candidate('BretonRace', 'male'));
        $this->assertNull(NpcVoiceFallback::candidate('NordRaceVampire', 'female'));
        $this->assertNull(NpcVoiceFallback::candidate('NordRace', null));
        $this->assertNull(NpcVoiceFallback::candidate(null, 'female'));
        $this->assertNull(NpcVoiceFallback::candidate('NordRace', ''));
    }

    public function testStudioOverridesApplyToRaceFallbacks(): void
    {
        $key = \Chim\Managers\TtsStudio\StudioFallbackOverrides::KEY;
        $now = new \DateTimeImmutable();
        \Chim\Core\DbManager\Dao\ConfigSettingDAO::update($key, [
            'NordRace' => ['male' => 'studio_voice', 'female' => ''],
        ], $now);
        try {
            $this->assertSame('studio_voice', NpcVoiceFallback::candidate('Nord', 'male'));
            $this->assertNull(NpcVoiceFallback::candidate('NordRace', 'female'));
            $this->assertSame('maleorc', NpcVoiceFallback::candidate('Orc', 'male'));
        } finally {
            \Chim\Core\DbManager\Dao\ConfigSettingDAO::update($key, null, $now, present: false);
        }
    }

    /**
     * A mapped connector speaks the fallback only when its voice map names it, an identity mapping included.
     */
    public function testFallbackNeedsAnExplicitVoiceMapping(): void
    {
        $transport = new FakeTtsTransport();
        $map = static fn (array $voiceMap): array => ['imported_chim_voice_compat' => ['voice_map' => $voiceMap]];
        $chatterbox = static fn (array $voiceMap): array => ['driver' => 'chatterbox', 'url' => 'http://127.0.0.1:8020', 'metadata' => $map($voiceMap)];
        $inworld = static fn (array $metadata): array => ['driver' => 'inworld', 'url' => null, 'apiBadgeId' => self::$badgeId, 'metadata' => $metadata];

        $identity = $this->createWrapper(new TestTtsConnector($chatterbox(['MaleNord' => 'malenord'])), $transport);
        $other = $this->createWrapper(new TestTtsConnector($chatterbox(['femalenord' => 'malenord'])), $transport);
        $unmapped = $this->createWrapper(new TestTtsConnector(['driver' => 'chatterbox', 'url' => 'http://127.0.0.1:8020']), $transport);
        $mappedInworld = $this->createWrapper(new TestTtsConnector($inworld($map(['MALENORD' => 'ws__nord']))), $transport);
        $plainInworld = $this->createWrapper(new TestTtsConnector($inworld([])), $transport);

        $this->assertSame('malenord', NpcVoiceFallback::select($identity, 'malenord'));
        $this->assertSame('malenord', $identity->resolveVoiceId('malenord'));
        // A provider voice that only happens to be another name's target is not a mapping of the name.
        $this->assertNull(NpcVoiceFallback::select($other, 'malenord'));
        $this->assertNull(NpcVoiceFallback::select($unmapped, 'malenord'));
        $this->assertSame('malenord', NpcVoiceFallback::select($mappedInworld, 'malenord'));
        $this->assertNull(NpcVoiceFallback::select($plainInworld, 'malenord'));
        $this->assertNull(NpcVoiceFallback::select($identity, null));
        $this->assertSame([], $transport->requests);
    }

    /**
     * PocketTTS speaks the fallback only through local audio.cpp with a usable sample of that name.
     */
    public function testFallbackNeedsASampleLocalAudioCppCanUse(): void
    {
        $transport = new FakeTtsTransport();
        $local = $this->createWrapper(new TestTtsConnector(), $transport);
        $remote = $this->createWrapper(new TestTtsConnector(['url' => 'http://tts.example:8086']), $transport);
        $legacy = $this->createWrapper(new TestTtsConnector(['url' => 'http://127.0.0.1:8020/tts_to_audio']), $transport);
        $this->assertNull(NpcVoiceFallback::select($local, 'malenord'));

        (new VoiceSampleCache($this->voiceDirectory))->store('malenord', self::wav());
        $this->assertSame('malenord', NpcVoiceFallback::select($local, 'malenord'));
        $this->assertNull(NpcVoiceFallback::select($remote, 'malenord'));
        $this->assertNull(NpcVoiceFallback::select($legacy, 'malenord'));

        // A request takes a voice directory's file before the cached sample, so an unusable one there rules the voice out.
        $directory = TemporaryDirectory::create();
        try {
            $shadowed = $this->createWrapper(new TestTtsConnector(['metadata' => ['voice_directories' => [$directory]]]), $transport);
            file_put_contents($directory . '/malenord.wav', self::wav());
            $this->assertSame('malenord', NpcVoiceFallback::select($shadowed, 'malenord'));

            $adpcm = 'RIFF' . pack('V', 36 + 256) . 'WAVEfmt ' . pack('VvvVVvv', 16, 2, 1, 24000, 12000, 256, 4)
                . 'data' . pack('V', 256) . str_repeat("\x11", 256);
            $eightBit = 'RIFF' . pack('V', 36 + 200) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 24000, 1, 8)
                . 'data' . pack('V', 200) . str_repeat("\x80", 200);
            $malformed = [
                'not a WAV file' => str_repeat('x', 100),
                // Each of these starts with "RIFF....WAVE", which the old header check accepted.
                'compressed (ADPCM)' => $adpcm,
                'cut short of its declared size' => substr(self::wav(), 0, -100),
                '8-bit PCM, which audio.cpp does not read' => $eightBit,
            ];
            foreach ($malformed as $case => $bytes) {
                file_put_contents($directory . '/malenord.wav', $bytes);
                $this->assertNull(NpcVoiceFallback::select($shadowed, 'malenord'), $case);
            }
        } finally {
            TemporaryDirectory::remove($directory);
        }
        $this->assertSame([], $transport->requests);
    }

    /**
     * The saved voice wins, then the requested one; the race and gender voice is proposed only when neither exists.
     */
    public function testFallbackIsProposedOnlyWithoutSavedOrRequestedVoice(): void
    {
        $nord = ['race' => 'NordRace', 'gender' => 'female'];
        $none = ['voice_id' => '', 'fallback_voice_id' => null];

        $this->assertSame(['voice_id' => 'saved', 'fallback_voice_id' => null], NpcVoiceFallback::choose('saved', 'requested', $nord));
        // A saved voice wins even when it is blank: the NPC has one, the provider default.
        $this->assertSame($none, NpcVoiceFallback::choose('', 'requested', $nord));
        $this->assertSame(['voice_id' => 'requested', 'fallback_voice_id' => null], NpcVoiceFallback::choose(null, ' Requested ', $nord));
        $this->assertSame(['voice_id' => '', 'fallback_voice_id' => 'femalenord'], NpcVoiceFallback::choose(null, null, $nord));
        $this->assertSame(['voice_id' => '', 'fallback_voice_id' => 'femalenord'], NpcVoiceFallback::choose(null, '  ', $nord));
        $this->assertSame(['voice_id' => '', 'fallback_voice_id' => 'femalenord'], NpcVoiceFallback::choose(null, 42, $nord));
        // A failed lookup of the saved voice proposes nothing: the NPC may have one.
        $this->assertSame($none, NpcVoiceFallback::choose(false, null, $nord));
        $this->assertSame(['voice_id' => 'requested', 'fallback_voice_id' => null], NpcVoiceFallback::choose(false, 'requested', $nord));
        // No exact actor link, or one without a known race and gender, proposes nothing.
        $this->assertSame($none, NpcVoiceFallback::choose(null, null, null));
        $this->assertSame($none, NpcVoiceFallback::choose(null, null, ['race' => 'NordRaceVampire', 'gender' => 'female']));
    }

    /**
     * A per-gender default is used only after an explicit voice and a speakable race voice. Unknown gender uses male.
     *
     * fallback_male and fallback_female are not voice IDs. The preview plan and the spoken request use the same voice.
     */
    public function testGenderDefaultFollowsExplicitAndRaceVoice(): void
    {
        $nord = ['race' => 'NordRace', 'gender' => 'female'];
        $reported = NpcVoiceFallback::choose(null, null, $nord, true);
        $this->assertSame(['voice_id' => '', 'fallback_voice_id' => 'femalenord', 'default_gender' => 'female'], $reported);
        $this->assertSame(
            ['voice_id' => '', 'fallback_voice_id' => null, 'default_gender' => 'female'],
            NpcVoiceFallback::choose(null, null, ['race' => 'Nope', 'gender' => 'Female'], true)
        );
        $this->assertSame(
            ['voice_id' => '', 'fallback_voice_id' => null, 'default_gender' => 'male'],
            NpcVoiceFallback::choose(null, null, ['race' => 'NordRace', 'gender' => 'other'], true)
        );
        foreach ([
            NpcVoiceFallback::choose('', null, $nord, true),
            NpcVoiceFallback::choose(false, null, $nord, true),
            NpcVoiceFallback::choose(null, 'requested', $nord, true),
            NpcVoiceFallback::choose(null, null, null, true),
        ] as $choice) {
            $this->assertArrayNotHasKey('default_gender', $choice);
        }
        $this->assertSame(['female', 'male', null, null], [
            NpcVoiceFallback::knownGender('F'),
            NpcVoiceFallback::knownGender(' Male '),
            NpcVoiceFallback::knownGender(''),
            NpcVoiceFallback::knownGender('robot'),
        ]);

        $legacy = $this->createWrapper(new TestTtsConnector(['metadata' => [
            'fallback_male' => 'malenord',
            'fallback_female' => 'femalenord',
            'default_female_voice_id' => 12,
            'default_male_voice_id' => ['type' => 'text', 'description' => 'unused'],
        ]]));
        $this->assertSame(['', ''], [$legacy->genderDefaultVoiceId('female'), $legacy->genderDefaultVoiceId('male')]);
        $mapped = $this->createWrapper(new TestTtsConnector([
            'driver' => 'inworld', 'url' => null, 'apiBadgeId' => self::$badgeId,
            'metadata' => [
                'imported_chim_voice_compat' => ['voice_map' => ['femalenord' => 'ws__femalenord']],
                'fallback_female' => 'do-not-use',
                'default_female_voice_id' => ' FemaleNord ',
            ],
        ]));
        $this->assertSame('ws__femalenord', $mapped->resolveVoiceId($mapped->genderDefaultVoiceId('female')));
        $this->assertSame('', $mapped->genderDefaultVoiceId(null));
        $withDefault = $this->createWrapper(new TestTtsConnector(['metadata' => [
            'fallback_female' => 'femalenord',
            'default_female_voice_id' => 'customfemale',
            'default_male_voice_id' => 'custommale',
        ]]));
        $this->assertSame('custommale', $withDefault->resolveVoiceId(''));
        $this->assertSame('customfemale', $withDefault->resolveVoiceId('customfemale'));
        $race = ['voice_id' => '', 'fallback_voice_id' => 'femalenord', 'default_gender' => 'female'];
        $this->assertSame(['femalenord', 'femalenord'], NpcVoiceFallback::requestedVoice($mapped, $race));
        $this->assertSame(['', null], NpcVoiceFallback::requestedVoice($legacy, $race));
        $this->assertSame(['customfemale', null], NpcVoiceFallback::requestedVoice($withDefault, $race));
        $this->assertSame(['custommale', null], NpcVoiceFallback::requestedVoice($withDefault, [
            'voice_id' => '', 'fallback_voice_id' => null, 'default_gender' => 'male',
        ]));
        $this->assertSame(['', null], NpcVoiceFallback::requestedVoice($withDefault, ['voice_id' => '', 'fallback_voice_id' => null]));
        $this->assertSame(['saved', null], NpcVoiceFallback::requestedVoice($withDefault, [
            'voice_id' => 'saved', 'fallback_voice_id' => null, 'default_gender' => 'female',
        ]));
        $this->assertSame(['', null], NpcVoiceFallback::requestedVoice($withDefault, [
            'voice_id' => '', 'fallback_voice_id' => null, 'default_gender' => 'other',
        ]));

        $this->assertSame(
            ['female', null, 'male', 'female', 'female', null, null, null, 'female', 'female'],
            array_map(NpcVoice::agreedGender(...), [111, 112, 113, 114, 115, 116, 117, 118, 119, 120])
        );
        $transport = new FakeTtsTransport(self::AUDIO);
        $preview = $this->createPreview($transport);
        $agreed = $preview->describe(111);
        $this->assertSame([null, null, 'customfemale'], [$agreed['stored_voice'], $agreed['fallback_voice'], $agreed['provider_voice']]);
        $this->assertSame([null, 'SavedVoice'], [$preview->describe(115)['fallback_voice'], $preview->describe(115)['provider_voice']]);
        $this->assertSame([null, 'femalenord', 'ws__femalenord'], [
            $preview->describe(114)['stored_voice'], $preview->describe(114)['fallback_voice'], $preview->describe(114)['provider_voice'],
        ]);
        $mappedDefault = $preview->describe(119);
        $this->assertSame([null, 'ws__femalenord'], [$mappedDefault['fallback_voice'], $mappedDefault['provider_voice']]);
        foreach ([112, 113, 116, 117, 118, 120] as $characterId) {
            $info = $preview->describe($characterId);
            $expectedVoice = in_array($characterId, [113, 120], true) ? null : 'custommale';
            $this->assertSame([null, $expectedVoice], [$info['fallback_voice'], $info['provider_voice']], "NPC {$characterId}");
        }
        $this->assertSame([], $transport->requests);

        $samplePath = (new VoiceSampleCache($this->voiceDirectory))->store('customfemale', self::wav());
        $speaking = new FakeTtsTransport([self::wav()]);
        $this->assertSame(self::wav(), $this->createPreview($speaking)->synthesize(111, 'Hello.'));
        $this->assertSame($samplePath, $speaking->lastBody()['voice_ref']);
        $this->assertSame(['customfemale', null], [
            $this->createPreview()->describe(111)['provider_voice'],
            $this->createPreview()->describe(111)['fallback_voice'],
        ]);
        $default = new FakeTtsTransport([self::wav()]);
        $this->createPreview($default)->synthesize(112, 'Hello.');
        $this->assertSame('alba', $default->lastBody()['voice']);
        $this->assertArrayNotHasKey('voice_ref', $default->lastBody());
    }

    /**
     * A game voice file is converted and stored under its normalized voice name.
     */
    public function testVoiceSampleIsStored(): void
    {
        if (trim((string) shell_exec('command -v ffmpeg')) === '') {
            $this->markTestSkipped('ffmpeg is not installed.');
        }
        $voiceSamples = new VoiceSampleCache($this->voiceDirectory);

        $first = TTSWrapper::storeVoiceSample('FemaleNord', self::wav(48000), 'wav', ['source_path' => 'a.wav'], $voiceSamples);
        $second = TTSWrapper::storeVoiceSample('femalenord', self::wav(48000), 'wav', [], $voiceSamples);

        $this->assertSame('femalenord', $first['voice_id']);
        $this->assertFalse($first['replaced']);
        $this->assertTrue($second['replaced']);
        $this->assertEqualsWithDelta(1.0, $first['duration_seconds'], 0.05);
        $this->assertSame($voiceSamples->find('femalenord'), $first['path']);
        $this->assertSame('wav', $voiceSamples->list()[0]['format']);
    }

    /** NPCs use their profile, then Global, and stay silent when neither selects a connector. */
    public function testNpcVoiceChoosesConnectorByProfileThenGlobalThenUnset(): void
    {
        $this->assertSame(['connector_id' => 9, 'source' => 'npc_profile', 'profile_id' => 2], NpcVoice::connectorFor(101));
        foreach ([102, 103, 999, null] as $id) {
            $this->assertSame(['connector_id' => 7, 'source' => 'global', 'profile_id' => null], NpcVoice::connectorFor($id));
            $this->assertSame(7, NpcVoice::connectorId($id));
        }
        $key = \Chim\Managers\ConfigManager\ConfigManager::NPC_TTS_CONNECTOR_ID;
        $now = new \DateTimeImmutable();
        \Chim\Core\DbManager\Dao\ConfigSettingDAO::update($key, null, $now, present: false);
        try {
            $this->assertNull(NpcVoice::connectorId(103));
        } finally {
            \Chim\Core\DbManager\Dao\ConfigSettingDAO::update($key, 7, $now);
        }
    }

    /**
     * The description names the saved connector and voices, resolves provider aliases first, and never contacts the provider.
     */
    public function testVoicePreviewDescribesSavedVoiceWithoutProvider(): void
    {
        $samplePath = (new VoiceSampleCache($this->voiceDirectory))->store('femalenord', self::wav());
        $transport = new FakeTtsTransport(self::AUDIO);
        $preview = $this->createPreview($transport);

        $pocket = $preview->describe(101);
        $inworld = $preview->describe(102);
        $unusable = $preview->describe(104);
        $missing = $preview->describe(105);

        $this->assertSame([
            'type' => 'tts.voice_preview.info',
            'character_id' => 101,
            'connector' => ['id' => 9, 'label' => 'Local audio.cpp', 'driver' => 'pockettts', 'source' => 'npc_profile', 'profile_id' => 2, 'status' => 'ok'],
            'stored_voice' => 'FemaleNord',
            'fallback_voice' => null,
            'provider_voice' => 'FemaleNord',
            'speaks_from_samples' => true,
            'exported_sample' => true,
            'previewable' => true,
            'voice_filter_preset' => 'none',
            'voice_filter_presets' => VoiceFilterCatalog::options(),
        ], $pocket);
        // The filter is the voicefilter column, normalized as dialogue reads it; the legacy metadata key of 103 is ignored.
        $this->assertSame(['warm', 'none', 'none'], [$inworld['voice_filter_preset'], $unusable['voice_filter_preset'], $missing['voice_filter_preset']]);
        $this->assertSame('none', $preview->describe(103)['voice_filter_preset']);
        $this->assertSame(['ws__femalenord', null], [$inworld['provider_voice'], $inworld['fallback_voice']]);
        $this->assertSame(VoiceFilterCatalog::options(), $missing['voice_filter_presets']);
        $this->assertStringNotContainsString('loudnorm', json_encode($pocket, JSON_THROW_ON_ERROR));
        $this->assertSame('ws__femalenord', $inworld['provider_voice']);
        $this->assertFalse($inworld['speaks_from_samples']);
        $this->assertFalse($inworld['exported_sample']);
        $this->assertSame(['connector_unusable', false], [$unusable['connector']['status'], $unusable['previewable']]);
        $this->assertSame(['connector_missing', false], [$missing['connector']['status'], $missing['previewable']]);
        $this->assertSame([], $transport->requests);
        $shown = json_encode([$pocket, $inworld, $unusable, $missing], JSON_THROW_ON_ERROR);
        foreach (['127.0.0.1', 'inworld-badge-key', $samplePath, 'voice_map', 'api_badge'] as $secret) {
            $this->assertStringNotContainsString(str_replace('/', '\/', $secret), $shown);
        }
        $this->assertPreviewFails('unknown_npc', static fn () => $preview->describe(999));
    }

    /**
     * A preview speaks with the saved voice and its sample, returns the WAV, and leaves no audio in either cache.
     *
     * Files an interrupted preview left are removed; other files and links are kept.
     */
    public function testVoicePreviewReturnsWavAndRemovesPreviewFiles(): void
    {
        $samplePath = (new VoiceSampleCache($this->voiceDirectory))->store('femalenord', self::wav());
        $previewDirectory = $this->cacheDirectory . '/preview';
        mkdir($previewDirectory);
        $outside = $this->cacheDirectory . '/outside.wav';
        file_put_contents($outside, 'kept');
        $leftovers = ['preview-' . str_repeat('a', 32) . '.wav', '.preview-' . str_repeat('b', 32) . '.wav.' . str_repeat('c', 16) . '.part'];
        foreach ($leftovers as $leftover) {
            file_put_contents("{$previewDirectory}/{$leftover}", 'old');
        }
        file_put_contents("{$previewDirectory}/notes.txt", 'kept');
        symlink($outside, "{$previewDirectory}/preview-" . str_repeat('d', 32) . '.wav');
        $transport = new FakeTtsTransport([substr(self::wav(), 0, 20), substr(self::wav(), 20)]);

        $audio = $this->createPreview($transport, $previewDirectory)->synthesize(101, 'Hello there.');

        $this->assertSame(self::wav(), $audio);
        $this->assertSame('Hello there.', $transport->lastBody()['input']);
        $this->assertSame($samplePath, $transport->lastBody()['voice_ref']);
        $this->assertSame(['notes.txt', 'preview-' . str_repeat('d', 32) . '.wav'], TemporaryDirectory::listFiles($previewDirectory));
        $this->assertSame('kept', file_get_contents($outside));
        $this->assertSame(['outside.wav', 'preview', 'preview.lock'], TemporaryDirectory::listFiles($this->cacheDirectory));
    }

    /**
     * Provider failures, timeouts and audio that is not WAV are reported by fixed codes, leaving no files.
     */
    public function testVoicePreviewFailuresUseFixedCodes(): void
    {
        $previewDirectory = $this->cacheDirectory . '/preview';
        $failures = [
            'provider_failed' => new FakeTtsTransport(['{"detail":"secret /srv/path"}'], 500, 'application/json'),
            'provider_timeout' => new FakeTtsTransport(['RIFF'], stallAtEnd: true),
        ];
        foreach ($failures as $code => $transport) {
            $preview = $this->createPreview($transport, $previewDirectory, [0.1, 0.1, 0.2]);
            $this->assertPreviewFails($code, static fn () => $preview->synthesize(101, 'Hello.'));
            $this->assertSame([], TemporaryDirectory::listFiles($previewDirectory));
        }
        $notWav = $this->createPreview(new FakeTtsTransport(['not a wav file at all']), $previewDirectory);
        $this->assertPreviewFails('provider_failed', static fn () => $notWav->synthesize(101, 'Hello.'));
        $this->assertSame([], TemporaryDirectory::listFiles($previewDirectory));
        $this->assertPreviewFails('connector_unusable', fn () => $this->createPreview()->synthesize(104, 'Hello.'));
        $this->assertPreviewFails('connector_missing', fn () => $this->createPreview()->synthesize(105, 'Hello.'));
        $this->assertPreviewFails('unknown_npc', fn () => $this->createPreview()->synthesize(999, 'Hello.'));
        foreach (VoicePreview::ERRORS as [$status, $message]) {
            $this->assertDoesNotMatchRegularExpression('#[/\\\\]|https?:|\#\d#', $message);
        }
    }

    /**
     * A preview while another one holds the lock fails at once, without calling the provider.
     */
    public function testVoicePreviewIsRefusedWhileAnotherRuns(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $lock = fopen($this->cacheDirectory . '/preview.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX));

        try {
            $preview = $this->createPreview($transport);
            $this->assertPreviewFails('busy', static fn () => $preview->synthesize(101, 'Hello.'));
            $this->assertSame([], $transport->requests);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $this->assertSame(self::wav(), $this->createPreview(new FakeTtsTransport([self::wav()]))->synthesize(101, 'Hello.'));
    }

    /**
     * Without a saved voice, the race and gender voice is proposed only when every linked actor gives the same one.
     */
    public function testNpcVoiceFallbackCandidateNeedsAllLinkedActorsToAgree(): void
    {
        $this->assertSame('femalenord', NpcVoice::fallbackCandidate(103));
        $this->assertSame('femalenord', NpcVoice::fallbackCandidate(106));
        $this->assertSame('maledarkelf', NpcVoice::fallbackCandidate(110));
        $this->assertNull(NpcVoice::fallbackCandidate(107));
        $this->assertNull(NpcVoice::fallbackCandidate(108));
        $this->assertNull(NpcVoice::fallbackCandidate(109));
        $this->assertNull(NpcVoice::fallbackCandidate(999));
    }

    /**
     * The preview speaks the agreed candidate only when the connector speaks it, and never contacts the provider to find out.
     */
    public function testVoicePreviewUsesFallbackVoiceOnlyWhenConnectorSpeaksIt(): void
    {
        $transport = new FakeTtsTransport(self::AUDIO);
        $preview = $this->createPreview($transport);

        // Inworld maps femalenord, so 103 speaks it; it does not map maledarkelf, so 110 keeps the provider default.
        $mapped = $preview->describe(103);
        $unmapped = $preview->describe(110);
        $this->assertSame([null, 'femalenord', 'ws__femalenord'], [$mapped['stored_voice'], $mapped['fallback_voice'], $mapped['provider_voice']]);
        $this->assertSame([null, null], [$unmapped['fallback_voice'], $unmapped['provider_voice']]);
        // Local audio.cpp speaks a game voice only with a usable sample.
        $this->assertSame([null, null], [$preview->describe(106)['fallback_voice'], $preview->describe(106)['provider_voice']]);
        $samplePath = (new VoiceSampleCache($this->voiceDirectory))->store('femalenord', self::wav());
        $this->assertSame(['femalenord', 'femalenord', true], [
            $preview->describe(106)['fallback_voice'], $preview->describe(106)['provider_voice'], $preview->describe(106)['exported_sample'],
        ]);
        foreach ([107, 108, 109] as $characterId) {
            $this->assertNull($preview->describe($characterId)['fallback_voice'], "NPC {$characterId}");
        }
        $this->assertSame([], $transport->requests);

        $this->assertSame(self::wav(), $this->createPreview($speaking = new FakeTtsTransport([self::wav()]))->synthesize(106, 'Hello.'));
        $this->assertCount(1, $speaking->requests);
        $this->assertSame($samplePath, $speaking->lastBody()['voice_ref']);
        // Links that disagree give the provider default, as without any link.
        $default = new FakeTtsTransport([self::wav()]);
        $this->createPreview($default)->synthesize(107, 'Hello.');
        $this->assertCount(1, $default->requests);
        $this->assertArrayNotHasKey('voice_ref', $default->lastBody());
        $this->assertSame('alba', $default->lastBody()['voice']);
    }

    /**
     * Returns preview request bodies and whether they are accepted.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function previewBodies(): array
    {
        return [
            'plain line' => ['{"character_id":1,"text":"  Hello.  "}', true],
            'keys in any order' => ['{"text":"Hi","character_id":2}', true],
            'tabs and line breaks' => ['{"character_id":1,"text":"One\ttwo\nthree"}', true],
            '300 emoji' => [json_encode(['character_id' => 1, 'text' => str_repeat('😀', 300)]), true],
            '301 emoji' => [json_encode(['character_id' => 1, 'text' => str_repeat('😀', 301)]), false],
            'only unicode spaces' => [json_encode(['character_id' => 1, 'text' => "\u{00A0}\u{3000} "]), false],
            'carriage return' => ['{"character_id":1,"text":"a\rb"}', false],
            'bell' => ['{"character_id":1,"text":"a\u0007b"}', false],
            'extra key' => ['{"character_id":1,"text":"Hi","voice_id":"x"}', false],
            'voice filter' => ['{"character_id":1,"text":"Hi","voice_filter_preset":"warm"}', true],
            'voice filter none' => ['{"character_id":1,"text":"Hi","voice_filter_preset":"none"}', true],
            'voice filter not exact' => ['{"character_id":1,"text":"Hi","voice_filter_preset":" Warm"}', false],
            'voice filter unknown' => ['{"character_id":1,"text":"Hi","voice_filter_preset":"book_reading"}', false],
            'voice filter null' => ['{"character_id":1,"text":"Hi","voice_filter_preset":null}', false],
            'voice filter and extra key' => ['{"character_id":1,"text":"Hi","voice_filter_preset":"warm","voice_id":"x"}', false],
            'missing text' => ['{"character_id":1}', false],
            'id as text' => ['{"character_id":"1","text":"Hi"}', false],
            'id zero' => ['{"character_id":0,"text":"Hi"}', false],
            'id fraction' => ['{"character_id":1.5,"text":"Hi"}', false],
            'list' => ['[1,"Hi"]', false],
            'not json' => ['character_id=1', false],
            'over 4096 bytes' => ['{"character_id":1,"text":"Hi"}' . str_repeat(' ', 4096), false],
        ];
    }

    /**
     * Only character_id and a short line without control characters are accepted; the line is trimmed.
     */
    #[DataProvider('previewBodies')]
    public function testVoicePreviewInputIsBounded(string $body, bool $accepted): void
    {
        try {
            $input = VoicePreview::readInput($body);
            $this->assertTrue($accepted, 'The body was accepted.');
            $this->assertSame($input['text'], preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $input['text']));
        } catch (DomainException $exception) {
            $this->assertFalse($accepted, 'The body was refused.');
            $this->assertContains($exception->getMessage(), ['invalid_input', 'too_large', 'unknown_voice_filter']);
        }
    }

    /**
     * Both preview routes need LocalAccess, as TTS Studio does; a POST also needs the preview marker from this server's own page.
     */
    public function testVoicePreviewNeedsLocalAccessAndPostsThePage(): void
    {
        $local = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost:8081'];
        $page = $local + [
            'HTTP_X_CHIM_REQUEST' => 'voice-preview', 'CONTENT_TYPE' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost:8081', 'HTTP_SEC_FETCH_SITE' => 'same-origin',
        ];
        $loggedIn = ['REMOTE_ADDR' => '192.168.1.20', 'HTTP_HOST' => 'chim.lan', 'REMOTE_USER' => 'alice', 'AUTH_TYPE' => 'Basic'];

        $this->assertNull(VoicePreview::refusal($local, 'GET'));
        $this->assertNull(VoicePreview::refusal($page, 'POST'));
        $this->assertNull(VoicePreview::refusal($loggedIn, 'GET'));
        $this->assertNull(VoicePreview::refusal($loggedIn + ['HTTP_ORIGIN' => 'http://chim.lan'] + $page, 'POST'));
        $this->assertSame('invalid_origin', VoicePreview::refusal($local, 'POST'));
        $this->assertSame('invalid_origin', VoicePreview::refusal(['HTTP_X_CHIM_REQUEST' => 'tts-studio'] + $page, 'POST'));
        $this->assertSame('invalid_origin', VoicePreview::refusal(['HTTP_ORIGIN' => 'http://evil.example'] + $page, 'POST'));
        // The page itself cannot unlock a request from elsewhere, through another host name, or through a proxy.
        $this->assertNotSame('forbidden', VoicePreview::refusal(['REMOTE_ADDR' => '192.168.1.20'] + $local, 'GET'));
        $this->assertNotSame('forbidden', VoicePreview::refusal(['REMOTE_ADDR' => '192.168.1.20'] + $page, 'POST'));
        $this->assertNotSame('forbidden', VoicePreview::refusal(['HTTP_HOST' => 'attacker.example', 'HTTP_ORIGIN' => 'http://attacker.example'] + $page, 'POST'));
        $this->assertNotSame('forbidden', VoicePreview::refusal($local + ['HTTP_X_FORWARDED_FOR' => '10.0.0.1'], 'GET'));
        $this->assertSame(403, VoicePreview::ERRORS['forbidden'][0]);
    }

    /**
     * An auditioned filter must be an exact ID, and a filter that fails returns no audio, not the dry line, leaving no files.
     */
    public function testVoicePreviewFilterFailureReturnsNoAudio(): void
    {
        $previewDirectory = $this->cacheDirectory . '/preview';
        $transport = new FakeTtsTransport([self::wav()]);
        $preview = $this->createPreview($transport, $previewDirectory, ffmpeg: $this->cacheDirectory . '/no-ffmpeg');

        $this->assertPreviewFails('unknown_voice_filter', static fn () => $preview->synthesize(101, 'Hello.', 'Warm'));
        $this->assertSame([], $transport->requests);
        $this->assertPreviewFails('filter_failed', static fn () => $preview->synthesize(101, 'Hello.', 'warm'));
        $this->assertCount(1, $transport->requests);
        $this->assertSame([], TemporaryDirectory::listFiles($previewDirectory));
        $this->assertSame(self::wav(), $this->createPreview(new FakeTtsTransport([self::wav()]), ffmpeg: $this->cacheDirectory . '/no-ffmpeg')->synthesize(101, 'Hello.', 'none'));
    }

    /**
     * A sample audition speaks a voice the connector really speaks, with no filter, and leaves no files;
     * a voice it would replace with the provider default is refused before the provider is contacted.
     */
    public function testVoicePreviewSpeaksWithChosenConnectorAndVoice(): void
    {
        $previewDirectory = $this->cacheDirectory . '/preview';
        $samplePath = (new VoiceSampleCache($this->voiceDirectory))->store('malenord', self::wav());
        $transport = new FakeTtsTransport([self::wav()]);
        $preview = $this->createPreview($transport, $previewDirectory, ffmpeg: $this->cacheDirectory . '/no-ffmpeg');

        $this->assertSame(self::wav(), $preview->speakWith(new TestTtsConnector(), 'malenord', 'Hello there.'));
        $this->assertCount(1, $transport->requests);
        $this->assertSame('Hello there.', $transport->lastBody()['input']);
        $this->assertSame($samplePath, $transport->lastBody()['voice_ref']);
        $this->assertSame([], TemporaryDirectory::listFiles($previewDirectory));

        $unused = new FakeTtsTransport([self::wav()]);
        $refusing = $this->createPreview($unused, $previewDirectory);
        $this->assertPreviewFails('voice_not_spoken', static fn () => $refusing->speakWith(new TestTtsConnector(), 'femalenord', 'Hello.'));
        $plainInworld = new TestTtsConnector(['driver' => 'inworld', 'url' => null, 'apiBadgeId' => self::$badgeId]);
        $this->assertPreviewFails('voice_not_spoken', static fn () => $refusing->speakWith($plainInworld, 'malenord', 'Hello.'));
        $this->assertPreviewFails('connector_unusable', static fn () => $refusing->speakWith(new TestTtsConnector(['driver' => 'nope']), 'malenord', 'Hello.'));
        $this->assertSame([], $unused->requests);

        $lock = fopen($this->cacheDirectory . '/preview.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX));
        try {
            $this->assertPreviewFails('busy', static fn () => $refusing->speakWith(new TestTtsConnector(), 'malenord', 'Hello.'));
            $this->assertSame([], $unused->requests);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $failing = $this->createPreview(new FakeTtsTransport(['not a wav file at all']), $previewDirectory);
        $this->assertPreviewFails('provider_failed', static fn () => $failing->speakWith(new TestTtsConnector(), 'malenord', 'Hello.'));
        $this->assertSame([], TemporaryDirectory::listFiles($previewDirectory));
    }

    /**
     * Creates a preview service writing to the test directories, with the default profile #1.
     *
     * @param array{float, float, float} $timeouts
     */
    private function createPreview(?FakeTtsTransport $transport = null, ?string $directory = null, array $timeouts = [5.0, 20.0, 45.0], string $ffmpeg = 'ffmpeg'): VoicePreview
    {
        return new VoicePreview(
            $directory ?? $this->cacheDirectory . '/preview',
            $this->cacheDirectory . '/preview.lock',
            $transport ?? new FakeTtsTransport(self::AUDIO),
            new VoiceSampleCache($this->voiceDirectory),
            $timeouts,
            $ffmpeg,
        );
    }

    /**
     * Checks that a preview call fails with the given code of VoicePreview::ERRORS.
     */
    private function assertPreviewFails(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail("The preview did not fail with \"{$code}\".");
        } catch (DomainException $exception) {
            $this->assertSame($code, $exception->getMessage());
            $this->assertArrayHasKey($code, VoicePreview::ERRORS);
        }
    }

    /**
     * Creates a wrapper that stores audio and finds voice samples in the test directories.
     */
    private function createWrapper(AbstractTtsConnector $connector, ?FakeTtsTransport $transport = null): TTSWrapper
    {
        return TTSWrapper::fromConnector(
            $connector,
            $transport ?? new FakeTtsTransport(),
            new AudioCache($this->cacheDirectory),
            new VoiceSampleCache($this->voiceDirectory)
        );
    }

    /**
     * Returns a 24 kHz 16-bit mono WAV file holding the given number of audio bytes.
     */
    private static function wav(int $audioBytes = 2000): string
    {
        $audio = str_repeat("\x01\x02", intdiv($audioBytes, 2));

        return 'RIFF' . pack('V', 36 + strlen($audio)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 24000, 48000, 2, 16)
            . 'data' . pack('V', strlen($audio)) . $audio;
    }
}
