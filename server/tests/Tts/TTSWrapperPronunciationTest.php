<?php

/**
 * Tests that TTSWrapper speaks the configured pronunciation spellings.
 */
declare(strict_types=1);

namespace Chim\Tests\Tts;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\Base\AbstractApiBadge;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractProfile;
use Chim\Core\Entities\Base\AbstractTtsConnector;
use Chim\Drivers\Tts\Storage\AudioCache;
use Chim\Drivers\Tts\Storage\VoiceSampleCache;
use Chim\Drivers\Tts\TTSProcessResult;
use Chim\Drivers\Tts\TTSRequest;
use Chim\Drivers\Tts\TTSWrapper;
use Chim\Lib\PronunciationScope;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Tests\Tts\Support\FakeTtsTransport;
use Chim\Tests\Tts\Support\TemporaryDirectory;
use Chim\Tests\Tts\Support\TestTtsConnector;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class TTSWrapperPronunciationTest extends TestCase
{
    private const AUDIO = ['RIFF', 'audio'];

    private string $cacheDirectory;
    private string $voiceDirectory;

    /**
     * Boots an in-memory SQLite database holding config settings and the TTS tables.
     */
    public static function setUpBeforeClass(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $entityManager = new EntityManager($connection, $configuration);
        Database::registerTypes();
        (new SchemaTool($entityManager))->createSchema([
            $entityManager->getClassMetadata(AbstractConfigSetting::class),
            $entityManager->getClassMetadata(AbstractApiBadge::class),
            $entityManager->getClassMetadata(AbstractTtsConnector::class),
            $entityManager->getClassMetadata(AbstractProfile::class),
        ]);

        Database::bootWith($entityManager);
    }

    /**
     * Gives every test empty audio cache and voice sample directories.
     */
    protected function setUp(): void
    {
        $this->cacheDirectory = TemporaryDirectory::create();
        $this->voiceDirectory = TemporaryDirectory::create();
    }

    /**
     * Removes the audio cache and voice sample directories.
     */
    protected function tearDown(): void
    {
        TemporaryDirectory::remove($this->cacheDirectory);
        TemporaryDirectory::remove($this->voiceDirectory);
    }

    /**
     * The provider hears the configured spelling once, the caller keeps the written text, and the cache key follows the spelling.
     */
    public function testProviderHearsConfiguredPronunciationOnce(): void
    {
        $config = new ConfigManager();
        $config->set(ConfigManager::TTS_PRONUNCIATION_RULES, [
            ['source' => 'Ulfric', 'spoken' => 'Oolfrick'],
            ['source' => 'Oolfrick', 'spoken' => 'cascaded'],
        ]);
        try {
            $transport = new FakeTtsTransport(self::AUDIO);
            $wrapper = $this->createWrapper(new TestTtsConnector(), $transport);
            $request = new TTSRequest('Jarl Ulfric waits.', 'line.wav', 'svenja');

            $first = $this->speak($wrapper, $request);
            $this->assertFalse($first->fromCache);
            $this->assertSame('Yarl Oolfrick waits.', $transport->lastBody()['input']);
            $this->assertSame('Jarl Ulfric waits.', $request->text);

            // The same line speaks the same spelling and reuses its audio.
            $again = $this->speak($wrapper, $request);
            $this->assertTrue($again->fromCache);
            $this->assertSame($first->cacheKey, $again->cacheKey);

            $raw = $wrapper->open($request, applyPronunciation: false);
            try {
                $this->assertFalse($wrapper->process($raw)->fromCache);
                $this->assertSame('Jarl Ulfric waits.', $transport->lastBody()['input']);
            } finally {
                $wrapper->close($raw);
            }

            // synthesize() passes the same boundary.
            $this->assertNotFalse($wrapper->synthesize('Ulfric!', 'other.wav', '', [], 'svenja'));
            $this->assertSame('Oolfrick!', $transport->lastBody()['input']);

            // Without the built-in spellings the provider hears other text, so the audio has another key.
            $config->set(ConfigManager::TTS_PRONUNCIATION_DEFAULTS, false);
            $changed = $this->speak($wrapper, $request);
            $this->assertFalse($changed->fromCache);
            $this->assertNotSame($first->cacheKey, $changed->cacheKey);
            $this->assertSame('Jarl Oolfrick waits.', $transport->lastBody()['input']);
        } finally {
            $config->set(ConfigManager::TTS_PRONUNCIATION_RULES, []);
            $config->set(ConfigManager::TTS_PRONUNCIATION_DEFAULTS, true);
        }
    }

    /**
     * A scoped rule is spoken only for the speaker it names. Raw audio skips it, and no speaker keeps the global spelling.
     */
    public function testScopedRuleUsesThePassedSpeakerOnly(): void
    {
        $config = new ConfigManager();
        $config->set(ConfigManager::TTS_PRONUNCIATION_RULES, [[
            'source' => 'Jorrvaskr',
            'spoken' => 'Companions Hall',
            'npc_names' => ['Aela'],
            'races' => ['NordRace'],
            'oghma_tags' => ['companions'],
        ]]);
        $config->set(ConfigManager::TTS_PRONUNCIATION_DEFAULTS, true);
        try {
            $transport = new FakeTtsTransport(self::AUDIO);
            $wrapper = $this->createWrapper(new TestTtsConnector(), $transport);
            $request = new TTSRequest('Visit Jorrvaskr.', 'hall.wav', 'svenja');
            $scope = new PronunciationScope('Aela', 'NordRace', ['companions']);

            $this->speak($wrapper, $request);
            $this->assertSame('Visit Yorvaskr.', $transport->lastBody()['input']);

            $job = $wrapper->open($request, scope: $scope);
            try {
                $this->assertFalse($wrapper->process($job)->fromCache);
                $this->assertSame('Visit Companions Hall.', $transport->lastBody()['input']);
            } finally {
                $wrapper->close($job);
            }

            $raw = $wrapper->open($request, applyPronunciation: false, scope: $scope);
            try {
                $this->assertFalse($wrapper->process($raw)->fromCache);
                $this->assertSame('Visit Jorrvaskr.', $transport->lastBody()['input']);
            } finally {
                $wrapper->close($raw);
            }
        } finally {
            $config->set(ConfigManager::TTS_PRONUNCIATION_RULES, []);
            $config->set(ConfigManager::TTS_PRONUNCIATION_DEFAULTS, true);
        }
    }

    /**
     * Speaks a request through the wrapper and returns its result.
     */
    private function speak(TTSWrapper $wrapper, TTSRequest $request): TTSProcessResult
    {
        $received = null;
        $wrapper->run($request, static function (TTSProcessResult $result) use (&$received): void {
            $received = $result;
        });
        $this->assertInstanceOf(TTSProcessResult::class, $received);

        return $received;
    }

    /**
     * Creates a wrapper that stores audio and finds voice samples in the test directories.
     */
    private function createWrapper(AbstractTtsConnector $connector, FakeTtsTransport $transport): TTSWrapper
    {
        return TTSWrapper::fromConnector(
            $connector,
            $transport,
            new AudioCache($this->cacheDirectory),
            new VoiceSampleCache($this->voiceDirectory)
        );
    }
}
