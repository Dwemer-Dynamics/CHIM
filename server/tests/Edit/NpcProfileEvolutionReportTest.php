<?php

/**
 * Checks the profile evolution report against a disposable in-memory connector.
 *
 * The transport answers the one request. No provider is contacted.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EntityCatalog;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractNpcCustom;
use Chim\Core\Entities\Base\AbstractNpcProfileRevision;
use Chim\Drivers\Llm\Http\HttpRequest;
use Chim\Managers\CharacterManager\NpcProfileEvolutionCompletion;
use Chim\Managers\CharacterManager\NpcProfileEvolutionRefused;
use Chim\Managers\CharacterManager\NpcProfileEvolutionReport;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Tests\Llm\Support\FakeTransport;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class NpcProfileEvolutionReportTest extends TestCase
{
    private const KEY = 'sk-test/outbound+key9f3a';

    private EntityEditor $editor;

    private Connection $connection;

    private ConfigManager $config;

    /**
     * Builds a fresh database with the editor tables and the profile version table.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration(
            [__DIR__ . '/../../core/entities/base'],
            true
        );
        $configuration->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration),
            $configuration
        );
        $classes = array_map(
            static fn (string $name) => $entityManager->getClassMetadata(EntityCatalog::get($name)['class']),
            EntityCatalog::names()
        );
        $classes[] = $entityManager->getClassMetadata(AbstractNpcCustom::class);
        $classes[] = $entityManager->getClassMetadata(AbstractConfigSetting::class);
        $classes[] = $entityManager->getClassMetadata(AbstractNpcProfileRevision::class);
        (new SchemaTool($entityManager))->createSchema($classes);
        Database::bootWith($entityManager);
        $this->editor = new EntityEditor($entityManager);
        $this->connection = $entityManager->getConnection();
        $this->config = new ConfigManager();
    }

    /**
     * One saved middle-term connector is asked once, and repeated biography pairs are sent once.
     */
    public function testOneMiddleTermCallReportsDistinctBiographyVersions(): void
    {
        $transport = new FakeTransport([$this->reply('Lydia grows wary. ' . self::KEY)]);
        $middle = $this->connector('http://127.0.0.1:9/middle', 100000);
        $other = $this->connector('http://127.0.0.1:9/other', 20);
        $this->config->set(ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID, $middle);
        $this->config->set(ConfigManager::LLM_CHARACTER, $other);
        $id = $this->npc();
        $this->editor->update('npc', [(string) $id], ['occupation' => 'Guard OCCUPATION-SENTINEL-2']);
        $this->editor->update('npc', [(string) $id], ['personality' => 'Wary']);
        $decoy = $this->editor->create('npc', [
            'canonical_name' => 'Faendal',
            'npc_static_bio' => 'OTHER-NPC-BIOGRAPHY',
            'personality' => 'OTHER-NPC-PREVIOUS-PERSONALITY',
        ])['character_id'];
        $this->editor->update('npc', [(string) $decoy], ['personality' => 'OTHER-NPC-CURRENT-PERSONALITY']);
        $before = $this->storedCounts();

        $result = $this->report($transport, $id);

        self::assertSame(
            ['character_id' => $id, 'report' => 'Lydia grows wary. [redacted]', 'version_count' => 2],
            $result
        );
        self::assertStringNotContainsString(self::KEY, $result['report']);
        self::assertSame($before, $this->storedCounts());
        self::assertSame('Wary', $this->editor->read('npc', [(string) $id])['personality']);
        self::assertCount(1, $transport->requests);
        $request = $transport->requests[0];
        self::assertSame('http://127.0.0.1:9/middle', $request->url);
        self::assertSame(5.0, $request->connectTimeout);
        self::assertSame(90.0, $request->totalTimeout);
        self::assertSame(65536, $request->maxResponseBytes);
        $body = $this->body($request);
        self::assertSame(NpcProfileEvolutionCompletion::MAX_TOKENS, $body['max_tokens']);
        self::assertArrayNotHasKey('response_format', $body);
        self::assertArrayNotHasKey('provider', $body);
        self::assertStringNotContainsString(self::KEY, $request->body);
        $messages = $body['messages'];
        self::assertSame(
            "You are a character assistant. Carefully read the evolution of the character's personality and write a report.",
            $messages[0]['content']
        );
        self::assertSame("Write a report showing Lydia's evolution", $messages[2]['content']);
        self::assertSame(1, substr_count($messages[1]['content'], '====='));
        self::assertSame(1, substr_count($messages[1]['content'], 'Loyal'));
        self::assertSame(1, substr_count($messages[1]['content'], 'Wary'));
        self::assertStringContainsString("Biography:\nBorn in Whiterun\nPersonality:\nLoyal", $messages[1]['content']);
        self::assertStringContainsString("Biography:\nBorn in Whiterun\nPersonality:\nWary", $messages[1]['content']);
        self::assertLessThan(strpos($messages[1]['content'], 'Wary'), strpos($messages[1]['content'], 'Loyal'));
        foreach ([
            'OCCUPATION-SENTINEL',
            'APPEARANCE-SENTINEL',
            'PROMPT-HEAD-SENTINEL',
            'RELATIONSHIP-SENTINEL',
            'CUSTOM-SENTINEL',
            'PRIVATE-NOTE-SENTINEL',
            'bgl.enabled',
            'EXTENDED-SENTINEL',
            'OTHER-NPC-BIOGRAPHY',
            'OTHER-NPC-PREVIOUS-PERSONALITY',
            'OTHER-NPC-CURRENT-PERSONALITY',
            'http://127.0.0.1:9/other',
        ] as $hidden) {
            self::assertStringNotContainsString($hidden, $request->body);
        }
    }

    /**
     * Too few saved pairs, and a missing middle-term connector, both stop before a provider call.
     */
    public function testMissingConnectorAndTooFewVersionsCallNobody(): void
    {
        $transport = new FakeTransport([$this->reply('should not be asked')]);
        $middle = $this->connector('http://127.0.0.1:9/middle', 100000);
        $other = $this->connector('http://127.0.0.1:9/other', 20);
        $this->config->set(ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID, $middle);
        $this->config->set(ConfigManager::LLM_CHARACTER, $other);
        $id = $this->npc();

        try {
            $this->report($transport, $id);
            self::fail('One biography version should have been refused.');
        } catch (NpcProfileEvolutionRefused $refusal) {
            self::assertSame(NpcProfileEvolutionRefused::INSUFFICIENT_VERSIONS, $refusal->reason);
        }

        $this->editor->update('npc', [(string) $id], ['personality' => 'Wary']);
        $this->config->set(ConfigManager::SINGLE_MODEL_MODE, true);
        $this->config->set(ConfigManager::LLM_BACKGROUND_LARGE, $middle);
        $this->config->set(ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID, 0);
        try {
            $this->report($transport, $id);
            self::fail('An unset middle-term connector should have been refused.');
        } catch (NpcProfileEvolutionRefused $refusal) {
            self::assertSame(NpcProfileEvolutionRefused::NO_CONNECTOR, $refusal->reason);
            self::assertStringContainsString('neither it nor the large tasks model', $refusal->getMessage());
        }
        self::assertSame([], $transport->requests);
    }

    /**
     * A blank reply is refused and leaves the saved profile and its versions unchanged.
     */
    public function testBlankReplyStoresNothing(): void
    {
        $transport = new FakeTransport([$this->reply('   ')]);
        $this->config->set(ConfigManager::MIDDLE_TERM_LLM_CONNECTOR_ID, $this->connector('http://127.0.0.1:9/middle', 64));
        $id = $this->npc();
        $this->editor->update('npc', [(string) $id], ['personality' => 'Wary']);
        $before = $this->storedCounts();

        try {
            $this->report($transport, $id);
            self::fail('A blank report should have been refused.');
        } catch (RuntimeException $exception) {
            self::assertSame('The evolution report was empty.', $exception->getMessage());
        }
        self::assertSame($before, $this->storedCounts());
        self::assertCount(1, $transport->requests);
    }

    /**
     * Creates the NPC whose other fields must stay out of the prompt.
     */
    private function npc(): int
    {
        $id = (int) $this->editor->create('npc', [
            'canonical_name' => 'Lydia',
            'npc_static_bio' => 'Born in Whiterun',
            'personality' => 'Loyal',
            'occupation' => 'Guard OCCUPATION-SENTINEL',
            'appearance' => 'APPEARANCE-SENTINEL',
            'prompt_head' => 'PROMPT-HEAD-SENTINEL',
            'custom' => 'CUSTOM-SENTINEL',
            'metadata' => ['note' => 'PRIVATE-NOTE-SENTINEL', 'settings' => ['bgl.enabled' => true]],
            'extended_data' => ['note' => 'EXTENDED-SENTINEL'],
        ])['character_id'];
        // Sentiment seeds are set by the server, never through the editor.
        $this->connection->update('core_npc', ['sentiments' => '{"format":"chim-sentiment-seed-1","targets":{"Balgruuf the Greater":{"kind":"npc","vector":{"Love":0,"Affection":0,"Desire":0,"Trust":0,"Respect":0,"Gratitude":0,"Loyalty":0,"Protectiveness":0,"Admiration":0,"Submission":0,"Rivalry":0,"Fear":0,"Distrust":0,"Resentment":0,"Hate":0,"Contempt":0,"Jealousy":0},"evidence":[],"note":"RELATIONSHIP-SENTINEL"}}}'], ['character_id' => $id]);

        return $id;
    }

    /**
     * Stores one disposable OpenAI-compatible connector and returns its id.
     */
    private function connector(string $url, int $maxTokens): int
    {
        return (int) $this->editor->create('llm-connector', [
            'label' => 'Disposable',
            'driver' => 'openaijson',
            'url' => $url,
            'model' => 'fixture',
            'max_tokens' => $maxTokens,
            'api_badge_id' => $this->editor->create('api-badge', [
                'label' => 'Disposable ' . $url,
                'api_key' => self::KEY,
            ])['id'],
        ])['id'];
    }

    /**
     * Runs the report through the scripted transport.
     *
     * @return array{character_id: int, report: string, version_count: int}
     */
    private function report(FakeTransport $transport, int $characterId): array
    {
        return (new NpcProfileEvolutionReport($this->editor, $this->config, null, $transport))->report($characterId);
    }

    /**
     * Counts the rows a report must not write.
     *
     * @return array{revisions: int, history: int, logs: int}
     */
    private function storedCounts(): array
    {
        return [
            'revisions' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_profile_revision'),
            'history' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_history'),
            'logs' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_llm_request_log'),
        ];
    }

    /**
     * Returns the decoded provider body.
     *
     * @return array<string, mixed>
     */
    private function body(HttpRequest $request): array
    {
        $decoded = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Builds one chat completion whose text is the whole report.
     */
    private function reply(string $content): string
    {
        return json_encode([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => $content],
            ]],
        ], JSON_THROW_ON_ERROR);
    }
}
