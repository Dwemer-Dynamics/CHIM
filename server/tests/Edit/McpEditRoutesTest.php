<?php

/**
 * Tests that the MCP adapter's in-process routes answer as the edit API does, and never do more than it.
 */
declare(strict_types=1);

namespace Chim\Tests\Edit;

use Chim\Core\DbManager\Database;
use Chim\Core\DbManager\Editor\EntityCatalog;
use Chim\Core\DbManager\Editor\EntityEditor;
use Chim\Core\Entities\Base\AbstractConfigSetting;
use Chim\Core\Entities\Base\AbstractNpcCustom;
use Chim\Core\Entities\Base\AbstractNpcProfileRevision;
use Chim\Managers\McpAdapter\EditRoutes;
use Chim\Core\DbManager\Types\PreciseDateTimeType;
use Chim\Managers\McpAdapter\McpTools;
use Chim\Managers\McpAdapter\ToolRefusal;
use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class McpEditRoutesTest extends TestCase
{
    private const CURRENT = '0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b';
    private const OTHER = '7d3c2b1a-9e8f-4a6b-8c5d-1e2f3a4b5c6d';

    private EntityManager $entityManager;
    private EntityEditor $editor;
    private EditRoutes $routes;

    /** @var list<array{0: ?int, 1: int}> */
    private array $journalCalls = [];

    /**
     * Builds a fresh database with the tables of every exposed entity, as the editor's own tests do.
     */
    protected function setUp(): void
    {
        Database::registerTypes();
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../../core/entities/base'], true);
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
        $classes[] = $entityManager->getClassMetadata(AbstractNpcProfileRevision::class);
        $classes[] = $entityManager->getClassMetadata(AbstractConfigSetting::class);
        (new SchemaTool($entityManager))->createSchema($classes);
        Database::bootWith($entityManager);

        $this->entityManager = $entityManager;
        $this->editor = new EntityEditor($entityManager);
        $this->routes = new EditRoutes($this->editor, function (?int $characterId, int $limit): array {
            $this->journalCalls[] = [$characterId, $limit];

            return [['kind' => 'diary', 'id' => 1, 'text' => 'Dear diary']];
        });
    }

    /**
     * List, read and update reach the same editor as the edit API and answer in its shapes.
     */
    public function testReadsAndUpdatesThroughTheEditor(): void
    {
        $npc = $this->editor->create('npc', ['canonical_name' => 'Lydia', 'occupation' => 'Housecarl']);
        $id = (string) $npc['character_id'];

        $list = $this->routes->request('GET', 'edit/npc', ['q' => 'lydia', 'limit' => '5']);
        self::assertSame(200, $list['status']);
        self::assertSame(['npc', 1, 5], [$list['body']['entity'], $list['body']['total'], $list['body']['limit']]);

        $updated = $this->routes->request('PATCH', 'edit/npc/' . $id, [], ['npc_static_bio' => 'Sworn to carry burdens.']);
        self::assertSame(200, $updated['status']);
        self::assertSame('Sworn to carry burdens.', $this->editor->read('npc', [$id])['npc_static_bio']);
        self::assertSame('Lydia', $this->routes->request('GET', 'edit/npc/' . $id)['body']['item']['canonical_name']);
    }

    /**
     * A full tool call against the real routes writes one biography column and returns only biography columns.
     */
    public function testBiographyToolWorksEndToEnd(): void
    {
        $npc = $this->editor->create('npc', ['canonical_name' => 'Lydia']);
        $tools = new McpTools($this->routes->request(...), static fn (): ?string => null, true);

        $answer = $tools->call('npc_biography_update', ['character_id' => $npc['character_id'], 'personality' => 'Dry wit.']);

        self::assertSame('Dry wit.', $answer['item']['personality']);
        self::assertSame('Lydia', $answer['item']['canonical_name']);
        self::assertArrayNotHasKey('metadata', $answer['item']);
    }

    /**
     * The edit API's refusals come back with its own status and message.
     */
    public function testRefusalsMatchTheEditApi(): void
    {
        $missing = $this->routes->request('GET', 'edit/npc/999');
        self::assertSame(404, $missing['status']);
        self::assertIsString($missing['body']['error']);

        // Events are read-only in the catalog, so the editor itself refuses the write.
        self::assertSame(405, $this->routes->request('POST', 'edit/context-event', [], ['event_type' => 'dialogue'])['status']);
        $id = (string) $this->editor->create('npc', ['canonical_name' => 'Lydia'])['character_id'];
        self::assertSame(400, $this->routes->request('PATCH', 'edit/npc/' . $id, [], ['no_such_column' => 1])['status']);
        self::assertSame(400, $this->routes->request('GET', 'edit/npc', ['limit' => '501'])['status']);
        self::assertSame(400, $this->routes->request('GET', 'edit/playthrough/not-a-uuid/memories')['status']);
        $unknownPlaythrough = $this->routes->request('GET', 'edit/playthrough/0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b/memories');
        self::assertSame([404, 'Playthrough not found.'], [$unknownPlaythrough['status'], $unknownPlaythrough['body']['error']]);
    }

    /**
     * The adapter can only do less than the edit API: no delete, no other entity, no other route.
     */
    public function testNeverDeletesAndReachesOnlyItsEntities(): void
    {
        $npc = $this->editor->create('npc', ['canonical_name' => 'Lydia']);
        $id = (string) $npc['character_id'];

        self::assertSame(405, $this->routes->request('DELETE', 'edit/npc/' . $id)['status']);
        self::assertSame('Lydia', $this->editor->read('npc', [$id])['canonical_name']);

        foreach (['edit/api-badge', 'edit/config', 'edit/llm-connector/1', 'edit/profile', 'edit/playthrough', 'edit', 'health', 'bgl/run'] as $path) {
            self::assertSame(404, $this->routes->request('GET', $path)['status'], $path);
        }
        self::assertSame(405, $this->routes->request('PUT', 'edit/playthrough/0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b/memories')['status']);
        self::assertSame(['memory', 'context-event', 'npc', 'oghma-custom'], EditRoutes::ENTITIES);
    }

    /**
     * A memory and an event of another playthrough read as not found, and the memory cannot be changed.
     */
    public function testRecordsOfAnotherPlaythroughAreNotFound(): void
    {
        $this->insertPlaythrough(self::CURRENT);
        $this->insertPlaythrough(self::OTHER);
        $ownMemory = $this->insertMemory(self::CURRENT, 'Met Lydia at Dragonsreach.');
        $otherMemory = $this->insertMemory(self::OTHER, 'A memory of another timeline.');
        $ownEvent = $this->insertEvent(self::CURRENT);
        $otherEvent = $this->insertEvent(self::OTHER);
        $tools = new McpTools($this->routes->request(...), static fn (): ?string => self::CURRENT, true);

        self::assertSame('Met Lydia at Dragonsreach.', $tools->call('memory_read', ['memory_id' => $ownMemory])['item']['text']);
        self::assertSame(self::CURRENT, $tools->call('event_read', ['event_id' => $ownEvent])['item']['playthrough_id']);
        self::assertSame([$ownMemory], array_map('intval', array_column($tools->call('memory_list', [])['items'], 'memory_id')));
        self::assertSame([$ownEvent], array_column($tools->call('event_list', [])['items'], 'id'));

        foreach ([['memory_read', ['memory_id' => $otherMemory]], ['event_read', ['event_id' => $otherEvent]],
            ['memory_update', ['memory_id' => $otherMemory, 'text' => 'Rewritten.']]] as [$tool, $arguments]) {
            try {
                $tools->call($tool, $arguments);
                self::fail($tool . ' reached a record of another playthrough.');
            } catch (ToolRefusal $refusal) {
                self::assertSame(404, $refusal->toArray()['status'] ?? null, $tool);
            }
        }
        self::assertSame('A memory of another timeline.', $this->editor->read('memory', [(string) $otherMemory])['text']);
    }

    /**
     * Stores a playthrough row, which the edit API never writes.
     */
    private function insertPlaythrough(string $playthroughId): void
    {
        $now = new DateTimeImmutable();
        $this->entityManager->getConnection()->insert(
            'core_playthrough',
            ['playthrough_id' => $playthroughId, 'active' => false, 'player_background' => '', 'background_revision' => 0,
                'created_at' => $now, 'updated_at' => $now],
            ['active' => 'boolean', 'created_at' => 'datetime_immutable', 'updated_at' => 'datetime_immutable']
        );
    }

    /**
     * Stores one memory of a playthrough and returns its ID.
     */
    private function insertMemory(string $playthroughId, string $text): int
    {
        $connection = $this->entityManager->getConnection();
        $connection->insert(
            'core_memory',
            ['playthrough_id' => $playthroughId, 'gamets' => 100, 'gametm' => 1, 'from_gamets' => 90, 'source_type' => 'window',
                'source_key' => 'test', 'episode' => 1, 'character_ids' => [], 'text' => $text, 'tags' => '',
                'created_at' => new DateTimeImmutable()],
            ['character_ids' => 'json', 'created_at' => PreciseDateTimeType::NAME]
        );

        return (int) $connection->lastInsertId();
    }

    /**
     * Stores one recorded event of a playthrough and returns its ID.
     */
    private function insertEvent(string $playthroughId): int
    {
        $connection = $this->entityManager->getConnection();
        $now = new DateTimeImmutable();
        $connection->insert(
            'core_context_event',
            ['playthrough_id' => $playthroughId, 'event_type' => 'dialogue', 'gamets' => 100, 'gametm' => 1, 'recorded_at' => $now,
                'characters_present' => [], 'party' => [], 'payload' => ['text' => 'Hello.'], 'context_metadata' => [],
                'updated_at' => $now],
            ['characters_present' => 'json', 'party' => 'json', 'payload' => 'json', 'context_metadata' => 'json',
                'recorded_at' => PreciseDateTimeType::NAME, 'updated_at' => PreciseDateTimeType::NAME]
        );

        return (int) $connection->lastInsertId();
    }

    /**
     * The journal route keeps its own checks and returns entries without the roster.
     */
    public function testJournalRouteChecksItsOptions(): void
    {
        $answer = $this->routes->request('GET', 'bgl/journal', ['character_id' => '12', 'limit' => '20']);
        self::assertSame(200, $answer['status']);
        self::assertSame(['type', 'entries'], array_keys($answer['body']));
        self::assertSame([[12, 20]], $this->journalCalls);

        self::assertSame(400, $this->routes->request('GET', 'bgl/journal', ['limit' => '0'])['status']);
        self::assertSame(400, $this->routes->request('GET', 'bgl/journal', ['character_id' => '-1'])['status']);
        self::assertSame(405, $this->routes->request('POST', 'bgl/journal')['status']);
        self::assertCount(1, $this->journalCalls);
    }
}
