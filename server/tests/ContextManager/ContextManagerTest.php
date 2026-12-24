<?php

/**
 * Tests recording context events, their dialogue lifecycle, and context selection, against PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglTask;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\OghmaCatalogState;
use Chim\Core\Entities\System\PhysicalObservation;
use Chim\Core\Entities\System\Playthrough;
use Chim\Lib\PlayerName;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\LocationManager\LocationManager;
use Chim\Managers\ContextManager\DialogueEventRecorder;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\ContextManager\QuestObjectiveIngress;
use Chim\Managers\ContextManager\SpeechConfirmation;
use Chim\Managers\MemoryManager\MemoryManager;
use Chim\Managers\MemoryManager\MemoryManagerInterface;
use Chim\Managers\MemoryManager\MemoryRecallQuery;
use Chim\Managers\OghmaManager\OghmaManagerInterface;
use Chim\Managers\PromptManager\PromptManager;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ContextManagerTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';
    private const LYDIA_RID = '000A2C94';
    private const FAENDAL_RID = '0001A694';
    private const CAMILLA_RID = '0001A6A6';
    private const PLAYER_RID = '00000014';
    private const SESSION = '0a1b2c3d-1111-4222-8333-444455556666';
    private const OTHER_SESSION = '0a1b2c3d-9999-4222-8333-444455556666';
    private const REQUEST = '6c1f9d3e-2b4a-4c8d-9e0f-000000000001';

    // A small Oghma catalog: a public place, a topic with scholar-only advanced text, and one Lydia may not know.
    private const OGHMA_ARTICLES = [
        ['topic' => 'dragonsreach', 'basic_text' => 'Dragonsreach is the palace of the Jarl of Whiterun.', 'basic_tags' => 'common'],
        [
            'topic' => 'dwemer',
            'aliases' => 'dwarves',
            'basic_text' => 'The Dwemer were an ancient race of elves.',
            'basic_tags' => 'common',
            'advanced_text' => 'The Dwemer studied tonal architecture.',
            'advanced_tags' => 'scholar',
        ],
        ['topic' => 'thalmor_dossier', 'basic_text' => 'Secret dossier text.', 'basic_tags' => 'thalmor'],
    ];

    private ?PostgresTestSchema $schema = null;
    private ContextManager $manager;
    private int $lydia;

    /**
     * Creates fresh tables with Skyrim.esm loaded, a small Oghma catalog and Lydia registered, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]],
            new DateTimeImmutable('2026-10-28 10:00:00')
        );
        $this->schema->importOghmaCatalog(self::OGHMA_ARTICLES);
        $this->lydia = $this->registerNpc('Lydia', self::LYDIA_RID);
        $this->manager = ContextManager::createDefault();
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * A location the game could not name says which named location the player left, or that none is known.
     */
    public function testEmptyLocationSaysWhereThePlayerWas(): void
    {
        $player = [['rid' => self::PLAYER_RID, 'role' => 'actor']];
        $unnamed = ['characters_present' => $player, 'payload' => ['cell_rid' => '0x1a']];

        $first = $this->record('location', 900, 1, $unnamed);
        $this->record('location', 1000, 1, ['characters_present' => $player, 'payload' => ['name' => 'Riverwood']]);
        $left = $this->record('location', 1000, 2, $unnamed);
        $leftAgain = $this->record('location', 1000, 3, $unnamed);

        $this->assertSame('Player left their location.', $first->getPayload()['text']);
        $this->assertSame('Player left Riverwood.', $left->getPayload()['text']);
        $this->assertSame('Player left Riverwood.', $leftAgain->getPayload()['text']);
    }

    /**
     * A location event gets the stable location ID of its location_rid, at once or once the location is exported.
     */
    public function testLocationEventsGetTheStableLocationId(): void
    {
        $player = [['rid' => self::PLAYER_RID, 'role' => 'actor']];
        $locations = LocationManager::createDefault();
        $locations->upsertRecords([['rid' => '00013163', 'name' => 'Riverwood']], null, new DateTimeImmutable('2026-11-09 10:00:00'));
        $riverwood = (int) $locations->resolveRid('00013163')->stableId;

        $known = $this->record('location', 1000, 1, ['characters_present' => $player, 'payload' => ['name' => 'Riverwood', 'location_rid' => '00013163']]);
        $unknown = $this->record('location', 1000, 2, ['characters_present' => $player, 'payload' => ['name' => 'Whiterun', 'location_rid' => '0001BDB2']]);

        $this->assertSame($riverwood, $known->getLocationId());
        $this->assertNull($unknown->getLocationId());
        $this->assertSame('location', $unknown->getContextMetadata()['unresolved_references'][0]['field']);

        $locations->upsertRecords([['rid' => '0001BDB2', 'name' => 'Whiterun']], null, new DateTimeImmutable('2026-11-09 10:00:00'));
        $this->assertSame(1, $this->manager->resolvePendingReferences());
        $whiterun = (int) $locations->resolveRid('0001BDB2')->stableId;
        $stored = ContextEvent::find((int) $unknown->getId());
        $this->assertSame($whiterun, $stored->getLocationId());
        $this->assertArrayNotHasKey('unresolved_references', $stored->getContextMetadata());
    }

    /**
     * Stored texts call the player by name, whoever wrote them, and never keep Skyrim's placeholder name.
     */
    public function testStoredTextsUseThePlayerNameAndNameGameResources(): void
    {
        $player = [['rid' => self::PLAYER_RID, 'role' => 'actor']];
        $placeholder = 'This should not be visible';
        PlayerName::set('Varek');
        try {
            $action = $this->record('player.action', 1000, 1, ['characters_present' => $player, 'payload' => ['action' => 'draw_weapon', 'description' => 'The player draws Iron Mace.']]);
            $arrival = $this->record('location', 1000, 2, ['characters_present' => $player, 'payload' => ['name' => 'Riverwood']]);
            $attack = $this->record('npc.action', 1000, 3, [
                'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'actor'], ['rid' => self::PLAYER_RID, 'role' => 'target']],
                'payload' => ['action' => 'combat_start', 'description' => 'Lydia attacks The player.'],
            ]);
            $spoken = $this->record('menu_dialogue', 1000, 4, [
                'characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'speaker'], ['rid' => self::LYDIA_RID, 'role' => 'listener']],
                'payload' => ['text' => 'Player is here, with a lute player.'],
            ]);
            $mining = $this->record('npc.action', 1000, 5, [
                'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'actor']],
                'payload' => ['action' => 'leave_furniture', 'furniture' => $placeholder, 'description' => "Lydia stops using the {$placeholder}."],
            ]);
            $history = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia))->sections['history'];
        } finally {
            PlayerName::set('');
        }

        $this->assertSame('Varek draws Iron Mace.', $action->getPayload()['text']);
        $this->assertSame('Varek arrived at Riverwood.', $arrival->getPayload()['text']);
        $this->assertSame('Lydia attacks Varek.', $attack->getPayload()['text']);
        $this->assertSame('Varek is here, with a lute player.', $spoken->getPayload()['text']);
        $this->assertSame('Lydia stops using the resource.', $mining->getPayload()['text']);
        $this->assertSame('resource', $mining->getPayload()['furniture']);
        $this->assertContains('Varek', array_column($history, 'speaker'));
    }

    /**
     * Characters are stored by character_id and the location by its ID; the payload is kept, plus the server's narrative text.
     */
    public function testStoresStableReferencesAndOriginalPayload(): void
    {
        $payload = ['action' => 'draws a sword', 'weapon' => ['name' => 'Iron Sword', 'rid' => 'FF000123']];
        $event = $this->record('npc.action', 1000, 5, [
            'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'actor'], ['character_id' => 99, 'role' => 'target']],
            'party' => [['rid' => self::LYDIA_RID]],
            'location_id' => 12,
            'payload' => $payload,
        ]);

        $stored = ContextEvent::find((int) $event->getId());
        $this->assertEquals([
            ['character_id' => $this->lydia, 'role' => 'actor', 'rid' => self::LYDIA_RID],
            ['character_id' => 99, 'role' => 'target'],
        ], $stored->getCharactersPresent());
        $this->assertEquals([['character_id' => $this->lydia, 'rid' => self::LYDIA_RID]], $stored->getParty());
        $this->assertSame(12, $stored->getLocationId());
        // jsonb keeps every value but sorts object keys.
        $this->assertEquals($payload + ['text' => 'Lydia: draws a sword.'], $stored->getPayload());
        $this->assertSame(1000, $stored->getGamets());
        $this->assertSame(5, $stored->getGametm());
        $this->assertNull($stored->getDialogueStatus());
        $this->assertSame([], $stored->getContextMetadata());
    }

    /**
     * An unknown actor is kept in the metadata and becomes a character once the NPC is registered.
     */
    public function testUnresolvedReferenceIsKeptAndResolvedLater(): void
    {
        $event = $this->record('player.action', 1000, 0, [
            'characters_present' => [['rid' => self::FAENDAL_RID, 'role' => 'target']],
            'party' => [['rid' => self::FAENDAL_RID]],
            'payload' => ['action' => 'trades'],
        ]);
        $this->assertSame([], $event->getCharactersPresent());
        $this->assertSame([
            ['reference_type' => 'actor', 'rid' => self::FAENDAL_RID, 'field' => 'characters_present', 'role' => 'target', 'reason' => 'unknown_reference'],
            ['reference_type' => 'actor', 'rid' => self::FAENDAL_RID, 'field' => 'party', 'role' => null, 'reason' => 'unknown_reference'],
        ], $event->getContextMetadata()['unresolved_references']);

        $this->assertSame(0, $this->manager->resolvePendingReferences());
        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        $this->assertSame(2, $this->manager->resolvePendingReferences());

        $stored = ContextEvent::find((int) $event->getId());
        $this->assertEquals([['character_id' => $faendal, 'role' => 'target', 'rid' => self::FAENDAL_RID]], $stored->getCharactersPresent());
        $this->assertEquals([['character_id' => $faendal, 'rid' => self::FAENDAL_RID]], $stored->getParty());
        $this->assertArrayNotHasKey('unresolved_references', $stored->getContextMetadata());
        $this->assertSame(0, $this->manager->resolvePendingReferences());
    }

    /**
     * A runtime (FF) actor resolves once registered, and right away when registered before the event.
     */
    public function testRuntimeActorResolves(): void
    {
        $bandit = Npc::registerRuntimeActor(900, 'Buck Rogers [Bandit]', 'FF000D21', null, null, null, null, null, null, null)['character_id'];
        $event = $this->record('npc.action', 1000, 0, [
            'characters_present' => [['rid' => 'FF000D21', 'role' => 'actor']],
            'payload' => ['action' => 'attacks'],
        ]);

        $this->assertEquals([['character_id' => $bandit, 'role' => 'actor', 'rid' => 'FF000D21']], $event->getCharactersPresent());
        $this->assertArrayNotHasKey('unresolved_references', $event->getContextMetadata());
    }

    /**
     * Resolving one actor's pending references only touches events that name it.
     */
    public function testResolvesPendingReferencesToOneActor(): void
    {
        $faendalEvent = $this->record('player.action', 1000, 0, [
            'characters_present' => [['rid' => self::FAENDAL_RID, 'role' => 'target']],
            'payload' => ['action' => 'trades'],
        ]);
        $banditEvent = $this->record('npc.action', 1000, 1, [
            'characters_present' => [['rid' => 'FF000D21', 'role' => 'actor']],
            'payload' => ['action' => 'attacks'],
        ]);
        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        $bandit = Npc::registerRuntimeActor(900, 'Buck Rogers [Bandit]', 'FF000D21', null, null, null, null, null, null, null)['character_id'];

        $this->assertSame(1, $this->manager->resolvePendingReferencesTo('ff000d21'));
        $this->assertArrayHasKey('unresolved_references', ContextEvent::find((int) $faendalEvent->getId())->getContextMetadata());
        $this->assertSame(1, $this->manager->resolvePendingReferencesTo(self::FAENDAL_RID));
        $this->assertSame(0, $this->manager->resolvePendingReferencesTo(self::FAENDAL_RID));

        $this->assertEquals(
            [['character_id' => $bandit, 'role' => 'actor', 'rid' => 'FF000D21']],
            ContextEvent::find((int) $banditEvent->getId())->getCharactersPresent()
        );
        $this->assertEquals(
            [['character_id' => $faendal, 'role' => 'target', 'rid' => self::FAENDAL_RID]],
            ContextEvent::find((int) $faendalEvent->getId())->getCharactersPresent()
        );
    }

    /**
     * The player is stored as the player, without a character_id, and is not an unresolved reference.
     */
    public function testPlayerIsStoredAsPlayer(): void
    {
        $line = $this->record('dialogue', 1000, 0, [
            'characters_present' => [['rid' => '0x14', 'role' => 'speaker'], ['rid' => self::LYDIA_RID, 'role' => 'listener']],
            'party' => [['rid' => '00000014']],
            'chain_id' => 'chain-1',
            'payload' => ['text' => 'Follow me.'],
        ]);

        $stored = ContextEvent::find((int) $line->getId());
        $this->assertEquals([
            ['player' => true, 'role' => 'speaker'],
            ['character_id' => $this->lydia, 'role' => 'listener', 'rid' => self::LYDIA_RID],
        ], $stored->getCharactersPresent());
        $this->assertSame([['player' => true]], $stored->getParty());
        $this->assertArrayNotHasKey('unresolved_references', $stored->getContextMetadata());
        $this->assertSame([$this->lydia], $stored->characterIds());
    }

    /**
     * Dialogue starts pending, becomes spoken once, and a spoken line can no longer be cancelled.
     */
    public function testDialogueLifecycle(): void
    {
        $line = $this->dialogue('chain-1', 1000, 0);
        $this->assertSame('pending', $line->getDialogueStatus());

        $this->assertTrue($this->manager->markDialogueSpoken((int) $line->getId(), SpeechConfirmation::Confirmed));
        $this->assertFalse($this->manager->markDialogueSpoken((int) $line->getId(), SpeechConfirmation::Assumed));
        $this->assertFalse($this->manager->cancelDialogue((int) $line->getId()));

        $stored = ContextEvent::find((int) $line->getId());
        $this->assertSame('spoken', $stored->getDialogueStatus());
        $this->assertEquals(['speech_confirmation' => 'confirmed'], $stored->getContextMetadata());

        $cancelled = $this->dialogue('chain-1', 1001, 0);
        $this->assertTrue($this->manager->cancelDialogue((int) $cancelled->getId()));
        $this->assertFalse($this->manager->markDialogueSpoken((int) $cancelled->getId(), SpeechConfirmation::Confirmed));
        $this->assertSame('cancelled', ContextEvent::find((int) $cancelled->getId())->getDialogueStatus());
    }

    /**
     * A rechat line can be treated as spoken without confirmation, and that is recorded.
     */
    public function testRechatLineIsAssumedSpoken(): void
    {
        $line = $this->dialogue('chain-1', 1000, 0);

        $this->manager->markDialogueSpoken((int) $line->getId(), SpeechConfirmation::Assumed, SpeechConfirmation::RECHAT_PREFETCH);

        $stored = ContextEvent::find((int) $line->getId());
        $this->assertSame('spoken', $stored->getDialogueStatus());
        $this->assertEquals(['speech_confirmation' => 'assumed', 'reason' => 'rechat_prefetch'], $stored->getContextMetadata());
    }

    /**
     * Lines the game already played, ambient or from the dialogue menu, are spoken as soon as they are recorded.
     */
    public function testGamePlayedDialogueIsSpokenOnCreation(): void
    {
        $ambient = $this->record('ambient_dialogue', 1000, 0, [
            'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']],
            'payload' => ['text' => 'I am sworn to carry your burdens.'],
        ]);
        $menu = $this->record('menu_dialogue', 1001, 0, [
            'characters_present' => [['rid' => '00000014', 'role' => 'speaker'], ['rid' => self::LYDIA_RID, 'role' => 'listener']],
            'chain_id' => 'menu-1',
            'payload' => ['text' => 'Follow me. I need your help.', 'topic' => 'Follow me'],
        ]);

        foreach ([$ambient, $menu] as $line) {
            $this->assertSame('spoken', $line->getDialogueStatus());
            $this->assertSame(['speech_confirmation' => 'confirmed'], $line->getContextMetadata());
        }
        $this->assertSame('menu_dialogue', $menu->getEventType());
    }

    /** Checks prompt-only exclusion, actual presence and the unchanged recall boundary. */
    public function testAmbientDialogueFiltersBeforeTheHistoryLimitWithoutGrantingPartyVisibility(): void
    {
        $memories = $this->createStub(MemoryManagerInterface::class);
        $cutoffs = [];
        $memories->method('memoriesFor')->willReturnCallback(
            static function (int $npc, int $gamets, ?MemoryRecallQuery $recall) use (&$cutoffs): array {
                $cutoffs[] = $recall?->newestGamets;
                return [];
            }
        );
        $this->manager = ContextManager::createDefault($memories);
        $speaker = ['rid' => self::LYDIA_RID, 'role' => 'speaker'];
        $direct = $this->spokenDialogue('ambient-test', 1000, 0);
        $menu = $this->record('menu_dialogue', 1001, 0, [
            'characters_present' => [$speaker], 'payload' => ['text' => 'Menu line'],
        ]);
        $present = $this->record('ambient_dialogue', 1002, 0, [
            'characters_present' => [$speaker], 'payload' => ['text' => 'Heard nearby'],
        ]);
        $partyOnly = $this->record('ambient_dialogue', 1003, 0, [
            'characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'speaker']],
            'party' => [['rid' => self::LYDIA_RID]], 'payload' => ['text' => 'Heard elsewhere'],
        ]);
        $pending = $this->dialogue('ambient-test', 1050, 0);
        $request = new DialogueContextRequest(
            self::PLAYTHROUGH, 1100, 0, chainId: 'ambient-test', npcCharacterId: $this->lydia,
            maxEvents: 2, playerText: 'What happened?'
        );
        $scene = new DialogueContextRequest(self::PLAYTHROUGH, 1100, 0, maxEvents: 20);
        $ids = static fn (array $events): array => array_map(
            static fn (ContextEvent $event): ?int => $event->getId(), $events
        );
        $npcHistory = new DialogueContextRequest(
            self::PLAYTHROUGH, 1100, 0, npcCharacterId: $this->lydia, maxEvents: 20, playerText: 'What happened?'
        );
        self::assertSame(
            [$direct->getId(), $menu->getId(), $present->getId()],
            $ids($this->manager->buildContext($npcHistory)->recentEvents)
        );
        self::assertContains($partyOnly->getId(), $ids($this->manager->buildContext($scene)->recentEvents));

        $config = new ConfigManager();
        $config->set(ConfigManager::CONTEXT_INCLUDE_AMBIENT_DIALOGUE, false);
        for ($time = 1010; $time < 1020; ++$time) {
            $this->record('ambient_dialogue', $time, 0, [
                'characters_present' => [$speaker], 'payload' => ['text' => 'Crowded history'],
            ]);
        }
        $context = $this->manager->buildContext($request);
        self::assertSame([$direct->getId(), $menu->getId()], $ids($context->recentEvents));
        self::assertSame([$pending->getId()], $ids($context->pendingDialogue));
        self::assertSame([$direct->getId(), $menu->getId()], $ids($this->manager->buildContext($scene)->recentEvents));
        self::assertSame([999, 999], $cutoffs);
        self::assertSame(12, (int) $this->schema->connection->fetchOne(
            "SELECT count(*) FROM core_context_event WHERE event_type = 'ambient_dialogue'"
        ));
    }

    /**
     * The memory search gets the scene: the request's location and placed NPCs, and the mood of the NPC's newest own line.
     */
    public function testTheRecallQueryCarriesTheScene(): void
    {
        $memories = $this->createStub(MemoryManagerInterface::class);
        $query = null;
        $memories->method('memoriesFor')->willReturnCallback(
            static function (int $npc, int $gamets, ?MemoryRecallQuery $recall) use (&$query): array {
                $query = $recall;
                return [];
            }
        );
        $this->manager = ContextManager::createDefault($memories);
        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        foreach ([1000 => ['Leave me be.', 'angry'], 1010 => ['Fine, stay.', ' calm '], 1020 => ['Hm.', '']] as $gamets => [$text, $mood]) {
            $line = $this->record('dialogue', $gamets, 0, [
                'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']],
                'chain_id' => 'scene-test',
                'payload' => ['text' => $text, 'mood' => $mood],
            ]);
            $this->manager->markDialogueSpoken((int) $line->getId(), SpeechConfirmation::Confirmed);
        }
        // Another speaker's mood is not Lydia's.
        $other = $this->record('dialogue', 1030, 0, [
            'characters_present' => [['rid' => self::FAENDAL_RID, 'role' => 'speaker'], ['rid' => self::LYDIA_RID, 'role' => 'listener']],
            'chain_id' => 'scene-test',
            'payload' => ['text' => 'Ha!', 'mood' => 'amused'],
        ]);
        $this->manager->markDialogueSpoken((int) $other->getId(), SpeechConfirmation::Confirmed);

        $context = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH, 1100, 0, locationId: 77, npcCharacterId: $this->lydia, playerText: 'What happened?',
            sceneCharacterIds: [$faendal]
        ));

        self::assertSame(77, $query?->locationId);
        self::assertSame([$faendal], $query->sceneCharacterIds);
        self::assertSame('calm', $query->currentMood);
    }

    /**
     * A standard history gets the newest memories between the middle-term summary and the history, after the summary;
     * memory.gap_memories.limit caps them (0 adds none) and Compact Chat leaves them to its scene episodes.
     */
    public function testMemoriesBetweenTheSummaryAndTheHistoryFillTheGap(): void
    {
        $this->manager = ContextManager::createDefault(new MemoryManager(null, false));
        $connection = Database::getEntityManager()->getConnection();
        foreach ([1000 => 'BEFORE SUMMARY', 2000 => 'GAP OLDEST', 3000 => 'GAP MIDDLE', 4000 => 'GAP NEWEST'] as $gamets => $text) {
            $line = $this->record('dialogue', $gamets, 0, [
                'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']],
                'chain_id' => "gap-{$gamets}",
                'payload' => ['text' => "said at {$gamets}"],
            ]);
            $this->manager->markDialogueSpoken((int) $line->getId(), SpeechConfirmation::Confirmed);
            $connection->insert('core_memory', [
                'playthrough_id' => self::PLAYTHROUGH, 'gamets' => $gamets, 'gametm' => 0, 'from_gamets' => $gamets,
                'source_type' => 'context', 'source_key' => "{$line->getId()}-{$line->getId()}",
                'source_id_from' => $line->getId(), 'source_id_to' => $line->getId(), 'episode' => 1,
                'character_ids' => json_encode([$this->lydia]), 'text' => $text, 'tags' => '',
                'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.uP'),
            ]);
        }
        Npc::replaceMiddleTermMemory($this->lydia, -1, [1500 => 'THE DIGEST']);
        foreach ([10000, 10010, 10020] as $gamets) {
            $line = $this->record('dialogue', $gamets, 0, [
                'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']],
                'chain_id' => 'gap-now',
                'payload' => ['text' => "recent {$gamets}"],
            ]);
            $this->manager->markDialogueSpoken((int) $line->getId(), SpeechConfirmation::Confirmed);
        }
        $request = new DialogueContextRequest(self::PLAYTHROUGH, 10100, 0, maxEvents: 3, npcCharacterId: $this->lydia);
        $texts = static fn (array $memories): array => array_column($memories, 'text');

        self::assertSame(
            ['THE DIGEST', 'GAP MIDDLE', 'GAP NEWEST'],
            $texts($this->manager->buildContext($request)->sections['memories'])
        );
        self::assertSame(['THE DIGEST'], $texts($this->manager->buildContext($request, true)->sections['memories']));

        (new ConfigManager())->set(ConfigManager::MEMORY_GAP_MEMORIES_LIMIT, 3);
        self::assertSame(
            ['THE DIGEST', 'GAP OLDEST', 'GAP MIDDLE', 'GAP NEWEST'],
            $texts($this->manager->buildContext($request)->sections['memories'])
        );
        (new ConfigManager())->set(ConfigManager::MEMORY_GAP_MEMORIES_LIMIT, 0);
        self::assertSame(['THE DIGEST'], $texts($this->manager->buildContext($request)->sections['memories']));
    }

    /**
     * A dialogue request stores the player's line as spoken and the NPC reply as pending, found by its message ID.
     */
    public function testDialogueRequestLinesAreRecorded(): void
    {
        $request = [
            'gamets' => 1000,
            'gametm' => 7,
            'chain_id' => 'chain-1',
            'actors' => ['present' => [['rid' => self::LYDIA_RID], ['rid' => '00000014']], 'companions' => [['rid' => self::LYDIA_RID]]],
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => 'Follow me.'],
            'routing' => ['listener_rid' => self::LYDIA_RID, 'listener_name' => 'Lydia'],
        ];
        $recorder = new DialogueEventRecorder($this->manager);

        $line = $recorder->recordPlayerLine(self::PLAYTHROUGH, $request, 'request-1', '00000014', self::LYDIA_RID);
        $reply = $recorder->recordNpcReply(self::PLAYTHROUGH, $request, 'request-1', 101, '00000014', self::LYDIA_RID, [
            'text' => 'Lead the way.',
            'mood' => 'neutral',
            'gesture' => '',
        ]);

        $storedLine = ContextEvent::find((int) $line->getId());
        $this->assertSame('spoken', $storedLine->getDialogueStatus());
        $this->assertEquals(['speech_confirmation' => 'confirmed', 'reason' => 'player_input'], $storedLine->getContextMetadata());
        $this->assertEquals([
            ['player' => true, 'role' => 'speaker'],
            ['character_id' => $this->lydia, 'role' => 'listener', 'rid' => self::LYDIA_RID],
        ], $storedLine->getCharactersPresent());
        $this->assertEquals(['text' => 'Follow me.', 'speaker_name' => 'Varek', 'listener_name' => 'Lydia'], $storedLine->getPayload());
        $this->assertSame('request-1', $storedLine->getRequestId());

        $this->assertSame('pending', $reply->getDialogueStatus());
        $this->assertEquals([
            ['character_id' => $this->lydia, 'role' => 'speaker', 'rid' => self::LYDIA_RID],
            ['player' => true, 'role' => 'listener'],
        ], $reply->getCharactersPresent());
        $this->assertEquals(['character_id' => $this->lydia, 'rid' => self::LYDIA_RID], $reply->getParty()[0]);
        $this->assertSame($reply->getId(), $this->manager->findDialogueEventByMessageId(101)?->getId());
        $this->assertNull($this->manager->findDialogueEventByMessageId(102));

        $this->assertTrue($this->manager->markDialogueSpoken((int) $reply->getId(), SpeechConfirmation::Confirmed));
        $this->assertEquals(
            ['message_id' => 101, 'speech_confirmation' => 'confirmed'],
            ContextEvent::find((int) $reply->getId())->getContextMetadata()
        );
    }

    /**
     * The segments of one reply count as one event and become one history line; the newest locations are kept.
     */
    public function testReplySegmentsJoinAndNewestLocationsStay(): void
    {
        $party = [['rid' => self::LYDIA_RID]];
        $player = [['rid' => '00000014', 'role' => 'actor']];
        $this->record('location', 900, 1, ['characters_present' => $player, 'party' => $party, 'payload' => ['name' => "Shor's Stone"]]);
        $this->record('player.action', 950, 1, ['characters_present' => $player, 'party' => $party, 'payload' => ['action' => 'sneak']]);
        $request = [
            'gamets' => 1000,
            'gametm' => 7,
            'chain_id' => 'chain-1',
            'actors' => ['present' => [['rid' => self::LYDIA_RID], ['rid' => '00000014']], 'companions' => [['rid' => self::LYDIA_RID]]],
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => 'Follow me.'],
            'routing' => ['listener_rid' => self::LYDIA_RID, 'listener_name' => 'Lydia'],
        ];
        $recorder = new DialogueEventRecorder($this->manager);
        $recorder->recordPlayerLine(self::PLAYTHROUGH, $request, 'request-1', '00000014', self::LYDIA_RID);
        $first = $recorder->recordNpcReply(self::PLAYTHROUGH, $request, 'request-1', 101, '00000014', self::LYDIA_RID, [
            'text' => 'Lead the way.', 'mood' => 'happy', 'emotion_intensity' => 'weak', 'lang' => 'en', 'gesture' => '',
        ]);
        $second = $recorder->recordNpcReply(self::PLAYTHROUGH, $request, 'request-1', 102, '00000014', self::LYDIA_RID, [
            'text' => 'I am right behind you.', 'mood' => 'happy',
        ]);
        $this->manager->markDialogueSpoken((int) $first->getId(), SpeechConfirmation::Confirmed);
        $this->manager->markDialogueSpoken((int) $second->getId(), SpeechConfirmation::Confirmed);
        $this->record('player.action', 1001, 0, ['characters_present' => $player, 'party' => $party, 'payload' => ['action' => 'sprint']]);

        $history = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia, maxEvents: 3
        ))->sections['history'];

        // The player line, the two segments as one reply and the sprint fill max_events; the old location stays too.
        $this->assertSame(
            ["Player arrived at Shor's Stone.", 'Follow me.', 'Lead the way. I am right behind you.', 'Player: sprint.'],
            array_column($history, 'text')
        );
        $this->assertFalse($history[1]['own']);
        $this->assertTrue($history[2]['own']);
        $this->assertSame('happy', $history[2]['mood']);
        $this->assertSame('weak', $history[2]['emotion_intensity']);
        $this->assertSame('en', $history[2]['lang']);
    }

    /**
     * A history without a location change names the last known location from before its first line.
     */
    public function testHistoryNamesTheLocationBeforeItsFirstLine(): void
    {
        $party = [['rid' => self::LYDIA_RID]];
        $player = [['rid' => '00000014', 'role' => 'actor']];
        $this->record('location', 100, 0, ['characters_present' => $player, 'party' => $party, 'payload' => ['name' => 'Whiterun']]);
        $this->record('location', 200, 0, ['characters_present' => $player, 'party' => $party, 'payload' => ['name' => 'Rorikstead']]);
        // Enough newer events that neither location is among the candidates of a one-event history; each a
        // different action, so the history does not fold them into one line.
        foreach (['jump' => 300, 'swim' => 310, 'crouch' => 320, 'sprint' => 330, 'sneak' => 340] as $action => $gamets) {
            $this->record('player.action', $gamets, 0, ['characters_present' => $player, 'party' => $party, 'payload' => ['action' => $action]]);
        }

        $sections = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH, 400, 0, npcCharacterId: $this->lydia, maxEvents: 1
        ))->sections;

        $this->assertSame(['Player: sneak.'], array_column($sections['history'], 'text'));
        $this->assertSame('Rorikstead', $sections['locationBeforeHistory']);

        // Location lines kept in the history are not named again; with none before them there is no name.
        $sections = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH, 400, 0, npcCharacterId: $this->lydia, maxEvents: 2
        ))->sections;
        $this->assertSame('Player arrived at Whiterun.', $sections['history'][0]['text']);
        $this->assertNull($sections['locationBeforeHistory']);
    }
    /**
     * An NPC reply recorded before its message is completed is cancelled when completion fails.
     */
    public function testUncompletedNpcReplyIsCancelled(): void
    {
        $request = [
            'gamets' => 1000,
            'gametm' => 7,
            'chain_id' => 'chain-1',
            'dialogue' => ['speaker_rid' => '00000014', 'speaker_name' => 'Varek', 'text' => 'Follow me.'],
            'routing' => ['listener_rid' => self::LYDIA_RID, 'listener_name' => 'Lydia'],
        ];
        $reply = (new DialogueEventRecorder($this->manager))->recordNpcReply(
            self::PLAYTHROUGH,
            $request,
            'request-1',
            103,
            '00000014',
            self::LYDIA_RID,
            ['text' => 'Lead the way.']
        );

        $this->assertTrue($this->manager->cancelDialogue((int) $reply->getId()));

        $this->assertSame('cancelled', ContextEvent::find((int) $reply->getId())->getDialogueStatus());
        $this->assertFalse($this->manager->markDialogueSpoken((int) $reply->getId(), SpeechConfirmation::Confirmed));
    }

    /**
     * Cancelling a chain cancels only its pending lines.
     */
    public function testCancelPendingDialogueForChain(): void
    {
        $spoken = $this->dialogue('chain-1', 1000, 0);
        $this->manager->markDialogueSpoken((int) $spoken->getId(), SpeechConfirmation::Confirmed);
        $pending = $this->dialogue('chain-1', 1001, 0);
        $otherChain = $this->dialogue('chain-2', 1002, 0);

        $this->assertSame(1, $this->manager->cancelPendingDialogueForChain('chain-1'));

        $this->assertSame('spoken', ContextEvent::find((int) $spoken->getId())->getDialogueStatus());
        $this->assertSame('cancelled', ContextEvent::find((int) $pending->getId())->getDialogueStatus());
        $this->assertSame('pending', ContextEvent::find((int) $otherChain->getId())->getDialogueStatus());
    }

    /**
     * Replies of messages cancelled before delivery are cancelled; spoken replies and unknown messages are left alone.
     */
    public function testCancelDialogueForMessages(): void
    {
        $recorder = new DialogueEventRecorder($this->manager);
        $request = [
            'gamets' => 1000,
            'gametm' => 7,
            'chain_id' => 'chain-1',
            'dialogue' => ['speaker_rid' => '00000014', 'text' => 'Follow me.'],
            'routing' => ['listener_rid' => self::LYDIA_RID],
        ];
        $pending = $recorder->recordNpcReply(self::PLAYTHROUGH, $request, 'request-1', 201, '00000014', self::LYDIA_RID, ['text' => 'Lead on.']);
        $spoken = $recorder->recordNpcReply(self::PLAYTHROUGH, $request, 'request-1', 202, '00000014', self::LYDIA_RID, ['text' => 'As you wish.']);
        $this->manager->markDialogueSpoken((int) $spoken->getId(), SpeechConfirmation::Confirmed);

        $this->assertSame(1, $this->manager->cancelDialogueForMessages([201, 202, 999], 'superseded'));

        $stored = ContextEvent::find((int) $pending->getId());
        $this->assertSame('cancelled', $stored->getDialogueStatus());
        $this->assertEquals(['message_id' => 201, 'reason' => 'superseded'], $stored->getContextMetadata());
        $this->assertSame('spoken', ContextEvent::find((int) $spoken->getId())->getDialogueStatus());
    }

    /**
     * Each event type rejects events that lack what it needs.
     */
    public function testNormalizersRejectIncompleteEvents(): void
    {
        $incomplete = [
            ['dialogue', ['characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']], 'payload' => ['text' => 'Hi']]],
            ['dialogue', ['chain_id' => 'c', 'payload' => ['text' => 'Hi']]],
            ['ambient_dialogue', ['characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']]]],
            ['menu_dialogue', ['payload' => ['text' => 'Hi']]],
            ['location', ['payload' => ['name' => '  ']]],
            ['npc.action', ['payload' => ['action' => 'waves']]],
            ['player.action', ['payload' => ['action' => '  ']]],
        ];
        foreach ($incomplete as [$type, $fields]) {
            try {
                $this->record($type, 1000, 0, $fields);
                $this->fail("A {$type} event without its required fields was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_context_event'));
    }

    /**
     * The context holds happened events in game-time order, the chain's pending lines, and nothing cancelled or later.
     */
    public function testBuildContextSelectsHappenedAndPendingEvents(): void
    {
        $this->record('location', 900, 0, ['payload' => ['name' => 'Whiterun', 'location_rid' => '00018A56']]);
        $second = $this->spokenDialogue('chain-1', 1000, 9);
        $first = $this->spokenDialogue('chain-1', 1000, 3);
        $cancelled = $this->dialogue('chain-1', 1100, 0);
        $this->manager->cancelDialogue((int) $cancelled->getId());
        $pending = $this->dialogue('chain-1', 1200, 0);
        $this->dialogue('chain-2', 1200, 1);
        $this->spokenDialogue('chain-1', 5000, 0);
        $this->record('player.action', 1000, 0, ['payload' => ['action' => 'jumps']], self::OTHER_PLAYTHROUGH);

        $context = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, chainId: 'chain-1'));

        $this->assertSame(['location', 'dialogue', 'dialogue'], array_map(static fn (ContextEvent $event): string => $event->getEventType(), $context->recentEvents));
        $this->assertSame([$first->getId(), $second->getId()], [$context->recentEvents[1]->getId(), $context->recentEvents[2]->getId()]);
        $this->assertSame([$pending->getId()], array_map(static fn (ContextEvent $event): ?int => $event->getId(), $context->pendingDialogue));
        $this->assertSame(2000, $context->toArray()['gamets']);
    }

    /**
     * With a target NPC, the history keeps only the events it was present for, and sections are filled.
     */
    public function testBuildContextForNpcKeepsPresentDialogueAndBuildsSections(): void
    {
        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        $heard = $this->record('menu_dialogue', 1000, 1, [
            'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker'], ['rid' => '00000014', 'role' => 'listener']],
            'payload' => ['text' => 'Welcome to Whiterun.'],
        ]);
        $this->record('menu_dialogue', 1000, 2, [
            'characters_present' => [['rid' => self::FAENDAL_RID, 'role' => 'speaker']],
            'payload' => ['text' => 'Lydia was not there.'],
        ]);
        $waved = $this->record('player.action', 1000, 3, [
            'characters_present' => [['rid' => '00000014', 'role' => 'actor'], ['rid' => self::LYDIA_RID, 'role' => 'target']],
            'payload' => ['action' => 'wave', 'description' => 'The player waves at Lydia.'],
        ]);
        $this->record('player.action', 1000, 4, [
            'characters_present' => [['rid' => '00000014', 'role' => 'actor'], ['rid' => self::FAENDAL_RID, 'role' => 'target']],
            'payload' => ['action' => 'wave'],
        ]);
        $inventory = ['owner_rid' => self::LYDIA_RID, 'items' => [['name' => 'Steel Sword', 'count' => 1, 'equipped' => true]], 'gold' => 7, 'truncated' => false];

        $context = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH,
            2000,
            0,
            npcCharacterId: $this->lydia,
            location: ['name' => 'Dragonsreach', 'passages' => ['Exit to Skyrim']],
            nearbyActors: [['name' => 'Faendal', 'distance' => 12.0, 'is_creature' => false]],
            companions: ['Faendal'],
            listenerInventory: $inventory,
        ));

        // The inventory the game read reaches the prompt of the resolved NPC; without an NPC it is not used.
        $this->assertSame($inventory, $context->sections['inventory']);
        $this->assertStringContainsString("- Gold: 7\n- Steel Sword (equipped)", (new PromptManager())->render($context, 'Lydia')[0]['content']);
        $scene = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, listenerInventory: $inventory));
        $this->assertNull($scene->sections['inventory']);
        $this->assertStringNotContainsString('<inventory>', (new PromptManager())->render($scene, 'Lydia')[0]['content']);

        $this->assertSame([$heard->getId(), $waved->getId()], array_map(static fn (ContextEvent $event): ?int => $event->getId(), $context->recentEvents));
        $this->assertSame('The player waves at Lydia.', $context->sections['history'][1]['text'] ?? null);
        $sections = $context->sections;
        $this->assertSame('Lydia', $sections['character']['name']);
        $this->assertSame('Dragonsreach', $sections['world']['location']);
        $this->assertSame(['Exit to Skyrim'], $sections['pointsOfInterest']);
        $this->assertSame(['Faendal'], $sections['party']);
        // Without a paused reading only read_book is offered; resume_reading and stop_reading would do nothing.
        $this->assertSame(['read_book'], array_column($sections['actions'], 'name'));
        $this->assertCount(2, $sections['history']);
        $this->assertSame('Lydia', $sections['history'][0]['speaker']);
        $this->assertSame('Player', $sections['history'][0]['listener']);
        $this->assertSame('Welcome to Whiterun.', $sections['history'][0]['text']);

        $other = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $faendal));
        $this->assertSame(['Lydia was not there.', 'Player: wave.'], array_column($other->sections['history'], 'text'));

        $nobody = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: 999999));
        $this->assertSame([], $nobody->sections['history']);
        $this->assertNull($nobody->sections['character']);
    }

    /**
     * The scene characters a request names for memory recall are different positive IDs other than the NPC, at most eight.
     */
    public function testSceneCharacterIdsAreChecked(): void
    {
        $request = fn (array $ids): DialogueContextRequest => new DialogueContextRequest(
            self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia, sceneCharacterIds: $ids
        );
        foreach ([[$this->lydia], [7, 7], [0], ['5'], range(100, 108)] as $invalid) {
            try {
                $request($invalid);
                $this->fail('Invalid scene characters were accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * Knowledge is looked up with the NPC's character_id, its stored tags, the place and the player's line,
     * and only the tags decide what it knows.
     */
    public function testKnowledgeUsesStoredTagsPlaceAndPlayerLine(): void
    {
        $this->schema->connection->executeStatement(
            "UPDATE core_npc SET oghma_knowledge_tags = 'Scholar' WHERE character_id = :id",
            ['id' => $this->lydia]
        );
        Database::getEntityManager()->clear();
        $line = 'What do you know of the dwarves, and of the Thalmor dossier?';
        $request = new DialogueContextRequest(
            self::PLAYTHROUGH,
            2000,
            0,
            npcCharacterId: $this->lydia,
            location: ['name' => 'Dragonsreach'],
            playerText: $line,
        );

        $spy = new class implements OghmaManagerInterface {
            /** @var list<array<int, mixed>> */
            public array $calls = [];

            /**
             * Records what the context asked for and knows nothing.
             */
            public function knowledgeFor(int $characterId, ?string $knowledgeTags, ?string $locationName, ?string $playerText = null, bool $routeEligible = false, ?string $holdName = null, ?string $requestId = null, ?int $gamets = null): array
            {
                $this->calls[] = func_get_args();

                return [];
            }
        };
        $spied = new ContextManager(RuntimeReferenceResolver::createDefault(), [], knowledge: $spy);
        $spied->buildContext($request);
        // Routing is never asked for unless the dialogue route marks the line eligible; the hold is the world section's.
        $this->assertSame([[$this->lydia, 'Scholar', 'Dragonsreach', $line, false, null, null, 2000]], $spy->calls);
        $spy->calls = [];
        $spied->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH,
            2000,
            0,
            npcCharacterId: $this->lydia,
            location: ['name' => 'Dragonsreach', 'hold' => 'Whiterun Hold'],
            playerText: $line,
            oghmaRequestId: '00000000-0000-4000-8000-000000001234',
        ));
        $this->assertSame([[$this->lydia, 'Scholar', 'Dragonsreach', $line, false, 'Whiterun Hold',
            '00000000-0000-4000-8000-000000001234', 2000]], $spy->calls);
        $routed = fn (bool $chainOnly, ?string $text): DialogueContextRequest => new DialogueContextRequest(
            self::PLAYTHROUGH,
            2000,
            0,
            chainId: 'chain-routing',
            npcCharacterId: $this->lydia,
            location: ['name' => 'Dragonsreach'],
            playerText: $text,
            currentChainOnly: $chainOnly,
            knowledgeRouting: true,
        );
        $spy->calls = [];
        $spied->buildContext($routed(false, $line));
        $spied->buildContext($routed(true, $line));
        $spied->buildContext($routed(false, null));
        $this->assertSame([true, false, false], array_column($spy->calls, 4));

        $knowledge = $this->manager->buildContext($request)->sections['knowledge'];
        $this->assertSame([
            ['topic' => 'dwemer', 'source' => 'factory', 'access' => 'advanced', 'content' => 'The Dwemer studied tonal architecture.'],
            ['topic' => 'dragonsreach', 'source' => 'factory', 'access' => 'basic', 'content' => 'Dragonsreach is the palace of the Jarl of Whiterun.'],
        ], $knowledge);
        $this->assertStringNotContainsString('Secret dossier', json_encode($knowledge, JSON_THROW_ON_ERROR));

        // Without a line only the place chooses the topics.
        $placeOnly = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH,
            2000,
            0,
            npcCharacterId: $this->lydia,
            location: ['name' => 'Dragonsreach'],
        ));
        $this->assertSame(['dragonsreach'], array_column($placeOnly->sections['knowledge'], 'topic'));
    }

    /**
     * The player background is the one of the requested playthrough, read when the context is built,
     * never the active one's, and it does not choose the knowledge. It reaches the sections, which the
     * plugin hooks and the prompt see, only for an eligible resolved NPC and only when made known to all.
     */
    public function testPlayerBackgroundIsReadForTheRequestedPlaythroughOnly(): void
    {
        $text = "  A Nord smith. <b>Ask</b> me & \"them\" about the dwarves and the Thalmor dossier 😀\n";
        $private = 'PRIVATE-BIO-7f3a: secretly a Thalmor agent.';
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5);
        Playthrough::updateBackground(self::PLAYTHROUGH, $private, 0);
        Playthrough::recordSave(self::OTHER_PLAYTHROUGH, 1000, 5);
        $this->assertSame('accepted', Playthrough::updateBackgroundWith(self::OTHER_PLAYTHROUGH, 'Another character.', 0, ['bio_known_by_all' => true])['outcome']);
        $this->assertSame(self::OTHER_PLAYTHROUGH, Playthrough::findActiveId());
        $build = fn (string $playthroughId, bool $eligible, ?int $npc = null): array => $this->manager->buildContext(new DialogueContextRequest(
            $playthroughId,
            2000,
            0,
            npcCharacterId: $npc ?? $this->lydia,
            location: ['name' => 'Dragonsreach'],
            playerBiographyEligible: $eligible,
        ))->sections;

        // Never chosen is private: an eligible NPC gets nothing, and nothing private is in any section.
        $sections = $build(self::PLAYTHROUGH, true);
        $this->assertSame('', $sections['playerBackground']);
        $this->assertStringNotContainsString('PRIVATE-BIO-7f3a', json_encode($sections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $privateKnowledge = $sections['knowledge'];

        // Made known to all, an eligible NPC gets the exact stored bytes; the knowledge is the same.
        $this->assertSame('accepted', Playthrough::updateBackgroundWith(self::PLAYTHROUGH, $text, 1, ['bio_known_by_all' => true])['outcome']);
        $request = new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia, location: ['name' => 'Dragonsreach'], playerBiographyEligible: true);
        $context = $this->manager->buildContext($request);
        $this->assertSame($text, $context->sections['playerBackground']);
        $this->assertSame(['dragonsreach'], array_column($context->sections['knowledge'], 'topic'));
        $this->assertSame($privateKnowledge, $context->sections['knowledge']);

        // An ineligible recipient, or an eligible but unresolved one, gets nothing; the default is ineligible.
        $this->assertSame('', $build(self::PLAYTHROUGH, false)['playerBackground']);
        $this->assertSame('', $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia))->sections['playerBackground']);
        $this->assertSame('', $this->manager->buildContext(
            new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, playerBiographyEligible: true)
        )->sections['playerBackground']);
        $this->assertSame($context->sections['knowledge'], $build(self::PLAYTHROUGH, false)['knowledge']);

        // Each playthrough has its own text and audience; an unknown one has none.
        $this->assertSame('Another character.', $build(self::OTHER_PLAYTHROUGH, true)['playerBackground']);
        $this->assertSame('', $build('5d0c7e9a-1b2c-4d3e-8f40-000000000002', true)['playerBackground']);

        // A later edit leaves the built context as it was; the next one reads it.
        $longest = str_repeat("<&'\"\n", 799) . '😀 é  ';
        $this->assertSame(4000, mb_strlen($longest, 'UTF-8'));
        Playthrough::updateBackground(self::PLAYTHROUGH, $longest, 2);
        $this->assertSame($text, $context->sections['playerBackground']);
        $this->assertSame($longest, $this->manager->buildContext($request)->sections['playerBackground']);

        // Made private again, the next context loses it at once; the one built before keeps what it had.
        Playthrough::updateBackgroundWith(self::PLAYTHROUGH, $private, 3, ['bio_known_by_all' => false]);
        $this->assertSame('', $this->manager->buildContext($request)->sections['playerBackground']);
        $this->assertSame($text, $context->sections['playerBackground']);
        $this->assertSame('Another character.', $build(self::OTHER_PLAYTHROUGH, true)['playerBackground']);
    }

    /**
     * Without an imported Oghma catalog a context for an NPC fails instead of having no knowledge.
     */
    public function testNpcContextFailsWithoutAnImportedOghmaCatalog(): void
    {
        $this->schema->connection->executeStatement('UPDATE core_oghma_catalog_state SET catalog_version = NULL');

        // A scene asks no NPC for knowledge, so it still builds.
        $this->assertSame([], $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0))->sections['knowledge']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(OghmaCatalogState::NOT_IMPORTED);
        $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH,
            2000,
            0,
            npcCharacterId: $this->lydia,
            playerText: 'Tell me about the dwarves.',
        ));
    }

    /**
     * When there is room for fewer events, the newest are kept, whatever their type or characters.
     */
    public function testBuildContextKeepsTheNewestWithinLimits(): void
    {
        $this->spokenDialogue('chain-1', 1000, 0);
        $this->record('player.action', 1001, 0, ['payload' => ['action' => 'picks a flower']]);
        $this->record('player.action', 1002, 0, ['payload' => ['action' => 'sneaks']]);

        $context = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH,
            2000,
            0,
            characterIds: [$this->lydia],
            maxEvents: 2
        ));
        // By time alone: the dialogue type and the shared character no longer pull an older event in.
        $this->assertSame([$this->eventIdAt(1001), $this->eventIdAt(1002)], array_map(static fn (ContextEvent $event): ?int => $event->getId(), $context->recentEvents));

        $tiny = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, maxTokens: 1));
        $this->assertSame([], $tiny->recentEvents);

        $recent = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, maxAge: 998));
        $this->assertCount(1, $recent->recentEvents);
    }

    /**
     * What the NPC just witnessed beats older talk: the history is the newest witnessed events.
     */
    public function testRecentWitnessedActionsBeatOlderTalk(): void
    {
        for ($gamets = 1000; $gamets < 1005; ++$gamets) {
            $this->spokenDialogue("chain-inn-{$gamets}", $gamets, 0);
        }
        for ($gamets = 1100; $gamets < 1115; ++$gamets) {
            $this->record('npc.action', $gamets, 0, [
                'characters_present' => [['rid' => self::FAENDAL_RID, 'role' => 'actor'], ['rid' => self::LYDIA_RID, 'role' => 'present']],
                'payload' => ['action' => 'killed', 'description' => "Mage killed at {$gamets}."],
            ]);
        }

        $context = $this->manager->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH, 2000, 0, maxEvents: 5, npcCharacterId: $this->lydia
        ));
        $types = array_map(static fn (ContextEvent $event): string => $event->getEventType(), $context->recentEvents);

        $this->assertSame(array_fill(0, 5, 'npc.action'), $types);
        $this->assertSame($this->eventIdAt(1114), $context->recentEvents[4]->getId());
    }

    /**
     * Loading a save discards later events and cancels pending lines; other playthroughs are untouched.
     */
    public function testLoadDiscardsLaterEvents(): void
    {
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5);
        $before = $this->dialogue('chain-1', 900, 0);
        $after = $this->spokenDialogue('chain-1', 1500, 0);
        $other = $this->record('player.action', 1500, 0, ['payload' => ['action' => 'jumps']], self::OTHER_PLAYTHROUGH);

        $result = Playthrough::restoreLoad(self::PLAYTHROUGH, 1000);

        $this->assertSame(1, $result['events_discarded']);
        $this->assertNull(ContextEvent::find((int) $after->getId()));
        $this->assertSame('cancelled', ContextEvent::find((int) $before->getId())->getDialogueStatus());
        $this->assertNotNull(ContextEvent::find((int) $other->getId()));
    }

    /**
     * The NPC that answers gets its own open standing orders, oldest first; done orders and other NPCs' are left out.
     */
    public function testStandingOrdersOfTheAnsweringNpc(): void
    {
        $faendal = $this->registerNpc('Faendal', '0001A6A0');
        BglTask::addOrder(self::PLAYTHROUGH, $this->lydia, 900, 'Guard the house.');
        $done = BglTask::addOrder(self::PLAYTHROUGH, $this->lydia, 950, 'Buy bread.');
        BglTask::addOrder(self::PLAYTHROUGH, $this->lydia, 1000, 'Sell the gems.');
        BglTask::addOrder(self::PLAYTHROUGH, $faendal, 1000, 'Make arrows.');
        BglTask::finishOrders($this->lydia, [$done], BglTask::DONE);
        $orders = fn (?int $npc): array => $this->manager->buildContext(
            new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $npc)
        )->sections['standingOrders'];

        $this->assertSame(['Guard the house.', 'Sell the gems.'], $orders($this->lydia));
        $this->assertSame([], $orders(null));
    }

    /**
     * An NPC is told how many earlier exchanges it had with the player while they are new to each other: 0 the first time.
     *
     * The current chain, barks, overheard and pending lines, later events and other playthroughs do not count;
     * a line that fell out of the history window does; after context.first_meeting.exchanges exchanges, a reply to
     * another NPC, a scene and the switch, there is no note.
     */
    public function testNewAcquaintanceCountsTheEarlierExchangesWithThePlayer(): void
    {
        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        $firstMeeting = fn (int $npc, string $chain = 'now', int $maxEvents = 30, bool $toPlayer = true): ?int => $this->manager->buildContext(
            new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, chainId: $chain, maxEvents: $maxEvents, npcCharacterId: $npc, talksToPlayer: $toPlayer)
        )->sections['newAcquaintance'];

        // The player's own line of this exchange is already stored, spoken, in the current chain.
        $this->record('dialogue', 2000, 0, [
            'characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'speaker'], ['rid' => self::LYDIA_RID, 'role' => 'listener']],
            'chain_id' => 'now',
            'payload' => ['text' => 'Hello there.'],
        ]);
        $this->manager->markDialogueSpoken($this->eventIdAt(2000), SpeechConfirmation::Confirmed);
        // A bark, a line Lydia only overheard, a reply never played, and talks in the future or in another playthrough.
        $this->record('ambient_dialogue', 1000, 1, [
            'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']],
            'payload' => ['text' => 'I am sworn to carry your burdens.'],
        ]);
        $this->record('menu_dialogue', 1000, 2, [
            'characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'speaker'], ['rid' => self::FAENDAL_RID, 'role' => 'listener'], ['rid' => self::LYDIA_RID, 'role' => 'present']],
            'payload' => ['text' => 'Do you know Camilla?'],
        ]);
        $this->dialogue('old-pending', 1000, 3);
        $this->spokenDialogue('later', 3000, 0);
        $this->record('menu_dialogue', 1000, 4, [
            'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']],
            'payload' => ['text' => 'Elsewhere.'],
        ], self::OTHER_PLAYTHROUGH);

        $this->assertSame(0, $firstMeeting($this->lydia));
        // The note is a live section, so it follows any history.
        $this->assertStringContainsString('this is their first conversation', implode("\n", array_column((new PromptManager())->render($this->manager->buildContext(
            new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, chainId: 'now', npcCharacterId: $this->lydia, talksToPlayer: true)
        ), 'Lydia'), 'content')));
        // Faendal was the listener of one menu line; a Rechat turn and a scene never get the note.
        $this->assertSame(1, $firstMeeting($faendal));
        $this->assertNull($firstMeeting($this->lydia, toPlayer: false));
        $this->assertNull($this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, talksToPlayer: true))->sections['newAcquaintance']);

        // An old spoken talk counts even when the history window no longer shows it.
        $this->spokenDialogue('long-ago', 500, 0);
        for ($i = 1; $i <= 3; $i++) {
            $this->record('player.action', 1500, $i, ['characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'actor'], ['rid' => self::LYDIA_RID, 'role' => 'target']], 'payload' => ['action' => 'wave']]);
        }
        $this->assertSame(1, $firstMeeting($this->lydia, maxEvents: 2));
        $this->assertStringContainsString('met Player only recently', implode("\n", array_column((new PromptManager())->render($this->manager->buildContext(
            new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, chainId: 'now', npcCharacterId: $this->lydia, talksToPlayer: true)
        ), 'Lydia'), 'content')));
        // Two lines of one chain are one exchange; at five exchanges (the default) Lydia knows the player.
        $this->spokenDialogue('long-ago', 600, 0);
        $this->assertSame(1, $firstMeeting($this->lydia));
        foreach (['second', 'third', 'fourth'] as $index => $chain) {
            $this->spokenDialogue($chain, 700 + $index, 0);
        }
        $this->assertSame(4, $firstMeeting($this->lydia));
        $this->spokenDialogue('fifth', 800, 0);
        $this->assertNull($firstMeeting($this->lydia));

        // The NPC's own Prompt sections list keeps the note out for an NPC the player already knew; the global one for all.
        $camilla = $this->registerNpc('Camilla', self::CAMILLA_RID);
        $this->assertSame(0, $firstMeeting($camilla));
        $this->schema->connection->executeStatement(
            'UPDATE core_npc SET metadata = COALESCE(metadata, \'{}\'::jsonb) || \'{"settings": {"context.prompt_excluded_sections": ["first_meeting"]}}\'::jsonb WHERE character_id = :id',
            ['id' => $camilla]
        );
        Database::getEntityManager()->clear();
        $this->assertNull($firstMeeting($camilla));
        $carlotta = $this->registerNpc('Carlotta', '00013A94');
        $this->assertSame(0, $firstMeeting($carlotta));
        // With one exchange as the limit, only the first conversation gets the note.
        (new ConfigManager())->set(ConfigManager::CONTEXT_FIRST_MEETING_EXCHANGES, 1);
        $this->assertSame(0, $firstMeeting($carlotta));
        $this->assertNull($firstMeeting($faendal));
        (new ConfigManager())->set(ConfigManager::CONTEXT_PROMPT_EXCLUDED_SECTIONS, ['first_meeting']);
        $this->assertNull($firstMeeting($carlotta));
    }

    /**
     * A follower's history has the actions, locations and book reads of the party, each with a narrative text,
     * and each switch in ConfigManager can take its type out.
     */
    public function testFollowersSeeWhatThePartyDoesUnlessASwitchSaysNo(): void
    {
        $party = [['rid' => self::LYDIA_RID]];
        $player = [['rid' => '00000014', 'role' => 'actor']];
        $this->record('location', 1000, 1, ['characters_present' => $player, 'party' => $party, 'payload' => ['name' => 'Riverwood']]);
        $this->record('player.action', 1000, 2, ['characters_present' => $player, 'party' => $party, 'payload' => ['action' => 'sneak']]);
        // The same kind of event without Lydia in the party is not hers.
        $this->record('player.action', 1000, 3, ['characters_present' => $player, 'payload' => ['action' => 'sprint']]);
        $this->record('location', 1000, 4, ['characters_present' => $player, 'party' => $party, 'payload' => ['name' => 'Bleak Falls Barrow', 'text' => 'Player walks into the barrow.']]);
        // A location the game could not name is still a change.
        $this->record('location', 1000, 5, ['characters_present' => $player, 'party' => $party, 'payload' => ['cell_rid' => '0x1a']]);

        $history = fn (): array => array_column($this->manager->buildContext(
            new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia)
        )->sections['history'], 'text');

        $this->assertSame(['Player arrived at Riverwood.', 'Player: sneak.', 'Player walks into the barrow.', 'Player left Bleak Falls Barrow.'], $history());

        (new ConfigManager())->set(ConfigManager::CONTEXT_INCLUDE_LOCATION, false);
        $this->assertSame(['Player: sneak.'], $history());
    }

    /**
     * A time skip reaches every NPC, with or without the party, as a scene break written from its rounded
     * hours, the part of the day it ended in and, for a sleep, that the player slept; the newest skips are
     * kept outside max_events, and context.include.time_skip takes them out.
     */
    public function testTimeSkipsReachEveryNpcAsASceneBreak(): void
    {
        $player = [['rid' => '00000014', 'role' => 'actor']];
        // gamets is GameDaysPassed x 10,000,000: day 168 at 18:00, at 08:00 of day 169, then at 23:00 and 23:30.
        $evening = 1_687_500_000;
        $morning = 1_693_333_333;
        $night = 1_699_583_333;
        $lateNight = 1_699_791_666;
        $this->record('time.skip', $evening, 1, ['characters_present' => $player, 'payload' => ['cause' => 'wait', 'hours' => 5.8]]);
        $this->record('time.skip', $morning, 1, ['characters_present' => $player, 'payload' => ['cause' => 'sleep', 'hours' => 8.02]]);
        $this->record('time.skip', $night, 1, ['characters_present' => $player, 'payload' => ['cause' => 'sleep', 'hours' => 2.4, 'interrupted' => true]]);
        $this->record('time.skip', $lateNight, 1, ['characters_present' => $player, 'payload' => ['cause' => 'wait', 'hours' => 0.4, 'interrupted' => true]]);
        // Lines Lydia said after the skips fill max_events; the two newest skips are still kept.
        $this->spokenDialogue('chain-after-skips-a', $lateNight + 1, 0);
        $this->spokenDialogue('chain-after-skips-b', $lateNight + 1, 1);

        $history = fn (int $maxEvents): array => array_column($this->manager->buildContext(
            new DialogueContextRequest(self::PLAYTHROUGH, $lateNight + 2, 0, npcCharacterId: $this->lydia, maxEvents: $maxEvents)
        )->sections['history'], 'text');
        $lines = ['Line at ' . ($lateNight + 1) . '.0', 'Line at ' . ($lateNight + 1) . '.1'];
        // Both lines are Lydia's to the same listener, back to back, so the history joins them into one.
        $joined = $lines[0] . ' ' . $lines[1];

        $this->assertSame([
            'About 6 hours later, in the evening.',
            'About 8 hours later, in the early morning, after Player slept.',
            "About 2 hours later, at night, after Player's sleep was cut short.",
            'A little later, at night.',
            $joined,
        ], $history(20));
        $this->assertSame(["About 2 hours later, at night, after Player's sleep was cut short.", 'A little later, at night.', $lines[1]], $history(1));

        (new ConfigManager())->set(ConfigManager::CONTEXT_INCLUDE_TIME_SKIP, false);
        $this->assertSame([$joined], $history(20));
    }

    /**
     * A time skip needs a known cause and a number of hours in range; interrupted, when sent, is true or false.
     */
    public function testTimeSkipWithoutCauseOrHoursIsRefused(): void
    {
        $player = [['rid' => '00000014', 'role' => 'actor']];
        foreach ([
            ['cause' => 'nap', 'hours' => 5],
            ['cause' => 'wait'],
            ['cause' => 'wait', 'hours' => '5'],
            ['cause' => 'wait', 'hours' => -1],
            ['cause' => 'sleep', 'hours' => 10000],
            ['cause' => 'sleep', 'hours' => 8, 'interrupted' => 'yes'],
        ] as $payload) {
            try {
                $this->record('time.skip', 1000, 1, ['characters_present' => $player, 'payload' => $payload]);
                $this->fail('Accepted ' . json_encode($payload));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * The player giving an item to Lydia is an npc.action she remembers; its detail row names her as character_id.
     */
    public function testPlayerGivesItemToNpc(): void
    {
        $event = $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'give', [['name' => 'Steel Sword', 'count' => 1, 'form_id' => '13989']]);

        $this->assertSame('Player gave Steel Sword x1 to Lydia.', $event->getPayload()['text']);
        // jsonb sorts object keys, so the payload is compared without key order.
        $this->assertEquals([
            'character_id' => $this->lydia,
            'other_character_id' => null,
            'kind' => 'item_transfer',
            'gamets' => 1000,
            'gametm' => 1,
            'payload' => [
                'action' => 'items_transferred',
                'direction' => 'give',
                'items' => [['name' => 'Steel Sword', 'count' => 1, 'form_id' => '00013989']],
                'player_role' => 'actor',
            ],
        ], $this->detail($event));
        $history = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia))->sections['history'];
        $this->assertSame(['Player gave Steel Sword x1 to Lydia.'], array_column($history, 'text'));
    }

    /**
     * An NPC giving to the player, and the player taking from an NPC, keep the NPC as character_id and the direction.
     */
    public function testNpcGivesItemToPlayerAndPlayerTakesFromNpc(): void
    {
        $given = $this->transfer(self::LYDIA_RID, self::PLAYER_RID, 'give', [['name' => 'Gold', 'count' => 50]]);
        $taken = $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'take', [['name' => 'Iron Dagger', 'count' => 2], ['name' => 'Bread', 'count' => 1]]);

        $this->assertSame('Lydia gave Gold x50 to Player.', $given->getPayload()['text']);
        $this->assertSame('Player took Iron Dagger x2 and Bread x1 from Lydia.', $taken->getPayload()['text']);
        $this->assertSame([$this->lydia, null, 'target'], [
            $this->detail($given)['character_id'], $this->detail($given)['other_character_id'], $this->detail($given)['payload']['player_role'],
        ]);
        $this->assertSame([$this->lydia, 'take', 'actor'], [
            $this->detail($taken)['character_id'], $this->detail($taken)['payload']['direction'], $this->detail($taken)['payload']['player_role'],
        ]);
    }

    /**
     * A trade with a merchant says sold, bought, paid or received, and its detail row keeps trade.
     */
    public function testPlayerTradesWithMerchant(): void
    {
        $sold = $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'give', [['name' => 'Iron Dagger', 'count' => 2, 'form_id' => '1397E']], true);
        $bought = $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'take', [['name' => 'Bread', 'count' => 1]], true);
        $paid = $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'give', [['name' => 'Gold', 'count' => 30, 'form_id' => 'F']], true);
        $received = $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'take', [['name' => 'Gold', 'count' => 12, 'form_id' => '0000000F']], true);

        $this->assertSame('Player sold Iron Dagger x2 to Lydia.', $sold->getPayload()['text']);
        $this->assertSame('Player bought Bread x1 from Lydia.', $bought->getPayload()['text']);
        $this->assertSame('Player paid 30 gold to Lydia.', $paid->getPayload()['text']);
        $this->assertSame('Player received 12 gold from Lydia.', $received->getPayload()['text']);
        $this->assertTrue($this->detail($sold)['payload']['trade']);
        $this->assertSame([$this->lydia, 'actor'], [$this->detail($paid)['character_id'], $this->detail($paid)['payload']['player_role']]);
    }

    /**
     * A transfer between two NPCs is one detail row: the actor as character_id, the target as other_character_id.
     */
    public function testNpcToNpcTransferIsOneRow(): void
    {
        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        $event = $this->transfer(self::FAENDAL_RID, self::LYDIA_RID, 'give', [['name' => 'Hunting Bow', 'count' => 1]]);

        $this->assertSame('Faendal gave Hunting Bow x1 to Lydia.', $event->getPayload()['text']);
        $this->assertSame(1, (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_physical_observation'));
        $this->assertSame([$faendal, $this->lydia, null], [
            $this->detail($event)['character_id'], $this->detail($event)['other_character_id'], $this->detail($event)['payload']['player_role'],
        ]);
    }

    /**
     * The player's own equipment change has no NPC IDs, and a witness or follower still sees it in its history.
     */
    public function testPlayerEquipmentChangeIsSeenByWitnesses(): void
    {
        $event = $this->record('npc.action', 1000, 1, [
            'characters_present' => [['rid' => self::PLAYER_RID, 'role' => 'actor'], ['rid' => self::LYDIA_RID, 'role' => 'witness']],
            'payload' => ['action' => 'equipment_changed', 'items' => [
                ['name' => 'Steel Sword', 'equipped' => true],
                ['name' => 'Iron Helmet', 'equipped' => true],
                ['name' => 'Iron Dagger', 'equipped' => false],
            ]],
        ]);

        $this->assertSame('Player equipped Steel Sword and Iron Helmet and unequipped Iron Dagger.', $event->getPayload()['text']);
        $detail = $this->detail($event);
        $this->assertSame([null, null, 'equip_change', 'actor'], [$detail['character_id'], $detail['other_character_id'], $detail['kind'], $detail['payload']['player_role']]);
        $history = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $this->lydia))->sections['history'];
        $this->assertSame([$event->getPayload()['text']], array_column($history, 'text'));
    }

    /**
     * Malformed facts are refused before anything is stored, so no text can claim what the game did not send.
     */
    public function testMalformedPhysicalFactsAreRefused(): void
    {
        $player = ['rid' => self::PLAYER_RID, 'role' => 'actor'];
        $lydia = ['rid' => self::LYDIA_RID, 'role' => 'target'];
        $gold = static fn (string $name = 'Gold'): array => [
            'action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => $name, 'count' => 1]],
        ];
        $cases = [
            'no direction' => [[$player, $lydia], ['action' => 'items_transferred', 'items' => [['name' => 'Gold', 'count' => 1]]]],
            'string count' => [[$player, $lydia], ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Gold', 'count' => '5']]]],
            'oversize count' => [[$player, $lydia], ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Gold', 'count' => 1000001]]]],
            'no target' => [[$player], ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Gold', 'count' => 1]]]],
            'same actor' => [[$player, ['rid' => self::PLAYER_RID, 'role' => 'target']], ['action' => 'items_transferred', 'direction' => 'give', 'items' => [['name' => 'Gold', 'count' => 1]]]],
            // A rid and a character_id naming the same NPC are only found the same once resolved.
            'same NPC' => [[['rid' => self::LYDIA_RID, 'role' => 'actor'], ['character_id' => $this->lydia, 'role' => 'target']], $gold()],
            'repeated actor' => [[$player, ['rid' => self::LYDIA_RID, 'role' => 'actor'], ['rid' => self::FAENDAL_RID, 'role' => 'target']], $gold()],
            'items not a list' => [[$player, $lydia], ['action' => 'items_transferred', 'direction' => 'give', 'items' => ['first' => ['name' => 'Gold', 'count' => 1]]]],
            'too many items' => [[$player, $lydia], ['action' => 'items_transferred', 'direction' => 'give', 'items' => array_fill(0, 33, ['name' => 'Gold', 'count' => 1])]],
            'item not an object' => [[$player, $lydia], ['action' => 'items_transferred', 'direction' => 'give', 'items' => ['Gold']]],
            'empty name' => [[$player, $lydia], $gold(' ')],
            'control character' => [[$player, $lydia], $gold("Gold\nx99")],
            'long name' => [[$player, $lydia], $gold(str_repeat('a', 129))],
            'no items' => [[$player], ['action' => 'equipment_changed', 'items' => []]],
            'no equipped' => [[$player], ['action' => 'equipment_changed', 'items' => [['name' => 'Steel Sword']]]],
            'bad form_id' => [[$player], ['action' => 'equipment_changed', 'items' => [['name' => 'Steel Sword', 'equipped' => true, 'form_id' => 'xyz']]]],
            'equipment target' => [[$player, $lydia], ['action' => 'equipment_changed', 'items' => [['name' => 'Steel Sword', 'equipped' => true]]]],
            'string trade' => [[$player, $lydia], ['trade' => 'yes'] + $gold()],
            'equipment trade' => [[$player], ['action' => 'equipment_changed', 'trade' => true, 'items' => [['name' => 'Steel Sword', 'equipped' => true]]]],
        ];
        foreach ($cases as $name => [$characters, $payload]) {
            try {
                $this->record('npc.action', 1000, 1, ['characters_present' => $characters, 'payload' => $payload]);
                $this->fail("The {$name} fact must be refused.");
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(0, (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_context_event'));
    }

    /**
     * A side that resolves later fills its own column by role, never the other one, and a stored ID is never replaced.
     */
    public function testPendingSidesResolveByRole(): void
    {
        // The actor (Faendal) is unknown while the target resolves at once.
        $event = $this->transfer(self::FAENDAL_RID, self::LYDIA_RID, 'give', [['name' => 'Hunting Bow', 'count' => 1]]);
        $this->assertSame('Someone gave Hunting Bow x1 to Lydia.', $event->getPayload()['text']);
        $this->assertSame([null, $this->lydia], [$this->detail($event)['character_id'], $this->detail($event)['other_character_id']]);

        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        $this->assertSame(1, $this->manager->resolvePendingReferencesTo(self::FAENDAL_RID));
        $this->assertSame([$faendal, $this->lydia], [$this->detail($event)['character_id'], $this->detail($event)['other_character_id']]);

        // An NPC side of a player transfer resolves into character_id.
        $camilla = $this->transfer(self::PLAYER_RID, self::CAMILLA_RID, 'give', [['name' => 'Gold', 'count' => 5]]);
        $this->assertSame([null, null], [$this->detail($camilla)['character_id'], $this->detail($camilla)['other_character_id']]);
        $camillaId = $this->registerNpc('Camilla', self::CAMILLA_RID);
        $this->manager->resolvePendingReferences();
        $this->assertSame([$camillaId, null], [$this->detail($camilla)['character_id'], $this->detail($camilla)['other_character_id']]);
    }

    /**
     * Resolvers holding older copies of an event resolve only what is still pending in the stored event.
     *
     * Both copies are read while both sides are pending, as by two resolvers
     * running at once. The second, run after the first stored the actor and
     * another writer added metadata, keeps both and adds only the target.
     */
    public function testStaleCopiesResolveOnlyStillPendingSides(): void
    {
        $resolve = (new \ReflectionMethod(ContextManager::class, 'resolveEventReferences'))->getClosure($this->manager);
        $event = $this->transfer('FF000D21', 'FF000D22', 'give', [['name' => 'Gold', 'count' => 5]]);
        [$first, $second] = [ContextEvent::find((int) $event->getId()), ContextEvent::find((int) $event->getId())];

        $actor = $this->registerRuntimeNpc('Bandit', 'FF000D21');
        $this->assertSame(1, $resolve($first));
        $this->schema->connection->executeStatement(
            'UPDATE core_context_event SET context_metadata = context_metadata || CAST(:note AS JSONB) WHERE id = :id',
            ['note' => '{"note": "kept"}', 'id' => $event->getId()]
        );
        $target = $this->registerRuntimeNpc('Bandit Chief', 'FF000D22');
        $this->assertSame(1, $resolve($second));

        $stored = ContextEvent::find((int) $event->getId());
        $this->assertEquals([
            ['character_id' => $actor, 'role' => 'actor', 'rid' => 'FF000D21'],
            ['character_id' => $target, 'role' => 'target', 'rid' => 'FF000D22'],
        ], $stored->getCharactersPresent());
        $this->assertSame(['note' => 'kept'], $stored->getContextMetadata());
        $this->assertSame([$actor, $target], [$this->detail($event)['character_id'], $this->detail($event)['other_character_id']]);
    }

    /**
     * A copy read before its rid resolved changes nothing once the rid names another actor.
     *
     * The first copy resolves the runtime rid to A, then the rid is reused
     * for B. The second copy, read while the rid was pending, must not move
     * the event to B, leave the detail row on A alone, or bring the pending
     * reference back.
     */
    public function testStaleCopyDoesNotResolveAgainAfterTheRidMoved(): void
    {
        $resolve = (new \ReflectionMethod(ContextManager::class, 'resolveEventReferences'))->getClosure($this->manager);
        $event = $this->transfer(self::PLAYER_RID, 'FF000E01', 'give', [['name' => 'Gold', 'count' => 5]]);
        [$first, $second] = [ContextEvent::find((int) $event->getId()), ContextEvent::find((int) $event->getId())];
        $this->assertArrayHasKey('unresolved_references', $second->getContextMetadata());

        $a = $this->registerRuntimeNpc('Bandit', 'FF000E01');
        $this->assertSame(1, $resolve($first));
        $b = $this->registerRuntimeNpc('Hunter', 'FF000E01');
        $this->assertNotSame($a, $b);
        $this->assertSame($b, (int) RuntimeReferenceResolver::createDefault()->resolve('actor', 'FF000E01')->stableId);

        $this->assertSame(0, $resolve($second));
        $stored = ContextEvent::find((int) $event->getId());
        $this->assertEquals([
            ['player' => true, 'role' => 'actor'],
            ['character_id' => $a, 'role' => 'target', 'rid' => 'FF000E01'],
        ], $stored->getCharactersPresent());
        $this->assertSame([], $stored->getContextMetadata());
        $this->assertSame([$a, null], [$this->detail($event)['character_id'], $this->detail($event)['other_character_id']]);

        // An event deleted meanwhile is skipped.
        $this->schema->connection->executeStatement('DELETE FROM core_context_event WHERE id = :id', ['id' => $event->getId()]);
        $this->assertSame(0, $resolve($second));
    }

    /**
     * Deleting the context event deletes its detail row; a rolled back caller or a failing detail write keeps neither row.
     */
    public function testDetailCascadesAndIsWrittenAtomically(): void
    {
        $event = $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'give', [['name' => 'Steel Sword', 'count' => 1]]);
        $this->schema->connection->executeStatement('DELETE FROM core_context_event WHERE id = :id', ['id' => $event->getId()]);
        $this->assertNull($this->detail($event));

        // Inside the caller's transaction, the caller's rollback removes both rows.
        $this->schema->connection->beginTransaction();
        $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'give', [['name' => 'Steel Sword', 'count' => 1]]);
        $this->schema->connection->rollBack();
        $this->assertSame(0, (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_context_event'));
        $this->assertSame(0, (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_physical_observation'));

        $this->schema->connection->executeStatement('ALTER TABLE core_physical_observation ADD CONSTRAINT test_refuse_detail CHECK (gamets < 0)');
        try {
            $this->transfer(self::PLAYER_RID, self::LYDIA_RID, 'give', [['name' => 'Steel Sword', 'count' => 1]]);
            $this->fail('The failing detail write must fail the record.');
        } catch (\Doctrine\DBAL\Exception\DriverException) {
        }
        $this->assertSame(0, (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_context_event'));
        $this->assertSame(0, (int) $this->schema->connection->fetchOne('SELECT COUNT(*) FROM core_physical_observation'));
    }

    /**
     * The history is the newest lines the NPC heard; a conversation_id neither ranks an earlier exchange in nor grants anything.
     *
     * The same stored lines are read with and without the ID while newer lines fill max_events, and each serialized
     * prompt is compared. An absent NPC with the same ID, an unrelated ID, the earlier chain's pending and cancelled
     * replies, and an addressed NPC that is not resolved (current chain only) never get the earlier lines.
     */
    public function testHistoryIsChosenByTimeAndPresenceNotByConversation(): void
    {
        $conversation = '7c1e2a3b-4d5f-4a6b-8c7d-9e0f1a2b3c4d';
        $recorder = new DialogueEventRecorder($this->manager);
        $faendal = $this->registerNpc('Faendal', self::FAENDAL_RID);
        $exchange = static fn (string $chain, int $gamets, string $text): array => [
            'type' => 'dialogue.request', 'gamets' => $gamets, 'gametm' => 0, 'chain_id' => $chain, 'conversation_id' => $conversation,
            'actors' => ['present' => [['rid' => self::LYDIA_RID]]],
            'dialogue' => ['speaker_rid' => self::PLAYER_RID, 'speaker_name' => 'Varek', 'text' => $text, 'input_mode' => 'standard'],
            'routing' => ['listener_rid' => self::LYDIA_RID, 'listener_name' => 'Lydia'],
        ];
        $reply = fn (array $request, string $requestId, int $messageId, string $text): ContextEvent => $recorder->recordNpcReply(
            self::PLAYTHROUGH, $request, $requestId, $messageId, self::PLAYER_RID, self::LYDIA_RID, ['text' => $text]
        );

        // The earlier exchange: one delivered fact, one reply never played and one cancelled, all in the conversation.
        $earlier = $exchange('chain-earlier', 1000, 'Where did you put the amulet?');
        $recorder->recordPlayerLine(self::PLAYTHROUGH, $earlier, 'request-earlier', self::PLAYER_RID, self::LYDIA_RID);
        $delivered = $reply($earlier, 'request-earlier', 101, 'I hid the amulet under the mill bridge.');
        $this->manager->markDialogueSpoken((int) $delivered->getId(), SpeechConfirmation::Confirmed);
        $reply($earlier, 'request-pending', 102, 'The key is in my left boot.');
        $cancelled = $reply($earlier, 'request-cancelled', 103, 'The password is swordfish.');
        $this->manager->cancelDialogue((int) $cancelled->getId());
        $this->assertSame($conversation, ContextEvent::find((int) $delivered->getId())->getContextMetadata()['conversation_id'] ?? null);
        // Newer lines Lydia heard in other exchanges, enough to fill max_events without the preference.
        for ($gamets = 1100; $gamets < 1106; ++$gamets) {
            $this->spokenDialogue("chain-other-{$gamets}", $gamets, 0);
        }
        // The current line starts a new chain in the same conversation.
        $recorder->recordPlayerLine(self::PLAYTHROUGH, $exchange('chain-current', 2000, 'Is it still there?'), 'request-current', self::PLAYER_RID, self::LYDIA_RID);

        $prompt = fn (?string $conversationId, ?int $npc, bool $currentChainOnly = false): string => json_encode(
            (new PromptManager())->render($this->manager->buildContext(new DialogueContextRequest(
                self::PLAYTHROUGH, 2000, 0, chainId: 'chain-current', maxEvents: 3, npcCharacterId: $npc,
                conversationId: $conversationId, currentChainOnly: $currentChainOnly
            )), 'Lydia'),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        );
        $without = $prompt(null, $this->lydia);
        $with = $prompt($conversation, $this->lydia);
        $absent = $prompt($conversation, $faendal);
        $unresolved = $prompt($conversation, null, true);

        // Same stored data and limits: the newest lines win, and the conversation changes nothing.
        $this->assertStringContainsString('Is it still there?', $without);
        $this->assertStringContainsString('Line at 1105.0', $without);
        $this->assertStringNotContainsString('mill bridge', $without);
        $this->assertSame($without, $with);
        $this->assertSame($without, $prompt('0b6d2f3e-1a2b-4c3d-8e4f-5a6b7c8d9e0f', $this->lydia));
        foreach ([$with, $absent, $unresolved] as $text) {
            $this->assertStringNotContainsString('left boot', $text);
            $this->assertStringNotContainsString('swordfish', $text);
        }
        // Presence still decides: Faendal heard none of it, and an unresolved addressed NPC hears only this exchange.
        $this->assertStringNotContainsString('mill bridge', $absent);
        $this->assertStringNotContainsString('Is it still there?', $absent);
        $this->assertStringContainsString('Is it still there?', $unresolved);
        $this->assertStringNotContainsString('mill bridge', $unresolved);
        $this->assertStringNotContainsString('Line at 1105.0', $unresolved);
        // A deliberate scene without an NPC keeps the scene history.
        $this->assertStringContainsString('Line at 1105.0', $prompt(null, null));
    }

    /**
     * A quest objective of the playing load is stored once in canonical form; a retry gets the same event back,
     * and the same request_id with another objective is refused.
     */
    public function testQuestObjectiveIsRecordedOncePerDelivery(): void
    {
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $ingress = new QuestObjectiveIngress($this->manager);

        $first = $ingress->record($this->questObjective(self::REQUEST));
        $this->assertInstanceOf(ContextEvent::class, $first);
        $this->assertSame('quest.objective_displayed', $first->getEventType());
        $this->assertSame(['plugin' => 'skyrim.esm', 'baseid' => '0003372B', 'objective_index' => 10, 'instance_id' => 0], $first->getPayload());
        $this->assertSame([], $first->getCharactersPresent());
        $this->assertSame(self::SESSION, $first->getContextMetadata()[QuestObjectiveIngress::SESSION_METADATA]);

        $retry = $ingress->record($this->questObjective(self::REQUEST));
        $this->assertInstanceOf(ContextEvent::class, $retry);
        $this->assertSame($first->getId(), $retry->getId());
        $this->assertSame(QuestObjectiveIngress::REQUEST_ID_CONFLICT, $ingress->record($this->questObjective(self::REQUEST, ['objective_index' => 20])));
        $this->assertSame(1, $this->questObjectiveCount());
    }

    /**
     * An objective from an earlier load, even of the same save, or for a playthrough that is not active is never stored,
     * and a load to an earlier save deletes a stored one like any later event.
     */
    public function testQuestObjectiveFollowsTheLoadedTimeline(): void
    {
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $ingress = new QuestObjectiveIngress($this->manager);
        $stored = $ingress->record($this->questObjective(self::REQUEST, [], 1500));
        $this->assertInstanceOf(ContextEvent::class, $stored);

        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::OTHER_SESSION);

        $this->assertNull(ContextEvent::find((int) $stored->getId()));
        $this->assertSame(QuestObjectiveIngress::STALE_SESSION, $ingress->record($this->questObjective('6c1f9d3e-2b4a-4c8d-9e0f-000000000002')));
        $this->assertSame(
            QuestObjectiveIngress::INACTIVE_PLAYTHROUGH,
            $ingress->record(['playthrough_id' => self::OTHER_PLAYTHROUGH] + $this->questObjective('6c1f9d3e-2b4a-4c8d-9e0f-000000000003', [], 1000, self::OTHER_SESSION))
        );
        $this->assertSame(0, $this->questObjectiveCount());
    }

    /**
     * Text, people, a chain or any field beyond the record identity is refused before anything is stored,
     * and the ordinary game path never accepts the type, so a plugin filter cannot produce one.
     */
    public function testQuestObjectiveRefusesEverythingButItsIdentity(): void
    {
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $ingress = new QuestObjectiveIngress($this->manager);
        $refused = [
            'payload text' => $this->questObjective(self::REQUEST, ['text' => 'Retrieve the Dragonstone.']),
            'payload title' => $this->questObjective(self::REQUEST, ['title' => 'Bleak Falls Barrow']),
            'top-level text' => ['text' => 'Retrieve the Dragonstone.'] + $this->questObjective(self::REQUEST),
            'actor' => ['characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'actor']]] + $this->questObjective(self::REQUEST),
            'party' => ['party' => [['rid' => self::LYDIA_RID]]] + $this->questObjective(self::REQUEST),
            'chain' => ['chain_id' => 'chain-1'] + $this->questObjective(self::REQUEST),
            'lifetime' => ['lifetime_hours' => 2] + $this->questObjective(self::REQUEST),
            'zero FormID' => $this->questObjective(self::REQUEST, ['baseid' => '00000000']),
            'objective index' => $this->questObjective(self::REQUEST, ['objective_index' => 65536]),
            'no session' => array_diff_key($this->questObjective(self::REQUEST), ['session_id' => true]),
            'request_id not a UUID' => ['request_id' => 'retry-1'] + $this->questObjective(self::REQUEST),
            'another event type' => ['event_type' => 'player.action', 'payload' => ['action' => 'sneak']] + $this->questObjective(self::REQUEST),
        ];
        foreach ($refused as $case => $event) {
            try {
                $ingress->record($event);
                $this->fail("The quest objective with {$case} was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        try {
            ContextEventInput::fromGameRequest($this->questObjective(self::REQUEST));
            $this->fail('The ordinary game path accepted a quest objective.');
        } catch (InvalidArgumentException $exception) {
            $this->assertSame('quest.objective_displayed events are accepted only as the game sent them.', $exception->getMessage());
        }
        $this->assertSame(0, $this->questObjectiveCount());
    }

    /**
     * The router keeps a quest objective from the request filters, and every body the endpoint cannot decode,
     * so an escaped or cut-short objective is not shown either; an ordinary event is still shown.
     */
    public function testQuestObjectiveBodyIsKeptFromFiltersWhenUndecodable(): void
    {
        $objective = json_encode($this->questObjective(self::REQUEST), JSON_THROW_ON_ERROR);
        $escaped = str_replace('quest.objective', 'quest\u002eobjective', $objective);
        $ordinary = json_encode(['event_type' => 'player.action', 'payload' => ['action' => 'sneak']] + $this->questObjective(self::REQUEST), JSON_THROW_ON_ERROR);
        $tooDeep = str_repeat('[', ContextEventInput::MAX_REQUEST_DEPTH + 1) . str_repeat(']', ContextEventInput::MAX_REQUEST_DEPTH + 1);

        $this->assertNotSame($objective, $escaped);
        foreach (['objective' => $objective, 'escaped objective' => $escaped] as $case => $body) {
            $this->assertTrue(QuestObjectiveIngress::isPrivateRequestBody($body), $case);
            $this->assertTrue(QuestObjectiveIngress::isRequestBody($body), $case);
        }
        $undecodable = [
            'unreadable' => false,
            'empty' => '',
            'cut short' => substr($objective, 0, -3),
            'too deep' => $tooDeep,
            'too large' => $ordinary . str_repeat(' ', ContextEventInput::MAX_REQUEST_BYTES),
        ];
        foreach ($undecodable as $case => $body) {
            $this->assertTrue(QuestObjectiveIngress::isPrivateRequestBody($body), $case);
            $this->assertFalse(QuestObjectiveIngress::isRequestBody($body), $case);
        }
        $this->assertFalse(QuestObjectiveIngress::isPrivateRequestBody($ordinary));
        $this->assertFalse(QuestObjectiveIngress::isRequestBody($ordinary));
    }

    /**
     * A quest objective with its identity only reaches neither an NPC's history, even one in the party, nor a scene's.
     */
    public function testQuestObjectiveIsInNoHistory(): void
    {
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $this->assertInstanceOf(ContextEvent::class, (new QuestObjectiveIngress($this->manager))->record($this->questObjective(self::REQUEST)));
        $this->record('player.action', 1000, 2, ['party' => [['rid' => self::LYDIA_RID]], 'payload' => ['action' => 'sneak']]);

        foreach ([$this->lydia, null] as $npc) {
            $history = $this->manager->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $npc))->sections['history'];
            $this->assertSame(['player.action'], array_column($history, 'event_type'));
        }
    }

    /**
     * Worded objectives and the journal reach only the followers listed with them, as one folded line and a section;
     * a retry stores nothing new, an empty journal ends the section, and a load removes what came after it.
     */
    public function testQuestProgressReachesOnlyTheFollowers(): void
    {
        $faendal = $this->registerNpc('Faendal', '00013480');
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 5, self::SESSION);
        $ingress = new QuestObjectiveIngress($this->manager);
        $party = ['party' => [['rid' => self::LYDIA_RID]]];
        $worded = static fn (string $state, string $text): array => ['state' => $state, 'quest_name' => 'Bleak Falls Barrow', 'objective_text' => $text];
        $completed = $party + $this->questObjective(self::REQUEST, $worded('completed', 'Retrieve the Dragonstone'), 1100);
        $first = $ingress->record($completed);
        $this->assertSame($first->getId(), $ingress->record($completed)->getId());
        $ingress->record($party + $this->questObjective(
            '6c1f9d3e-2b4a-4c8d-9e0f-000000000002',
            $worded('displayed', 'Deliver the Dragonstone') + ['objective_index' => 20],
            1101
        ));
        $journal = ['event_type' => 'quest.journal', 'payload' => ['complete' => true, 'quests' => [
            ['name' => 'Bleak Falls Barrow', 'objectives' => ['Deliver the Dragonstone']],
            ['name' => 'The Golden Claw', 'objectives' => ['Find the claw'], 'active' => false],
        ]]];
        $ingress->record($journal + $party + $this->questObjective('6c1f9d3e-2b4a-4c8d-9e0f-000000000003', [], 1102));
        $sections = fn (?int $npc, int $gamets = 2000): array => $this->manager
            ->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, $gamets, 0, npcCharacterId: $npc))->sections;

        $follower = $sections($this->lydia);
        $this->assertSame(
            ['Quest "Bleak Falls Barrow": completed "Retrieve the Dragonstone"; new objective "Deliver the Dragonstone".'],
            array_column($follower['history'], 'text')
        );
        $this->assertArrayNotHasKey('quest', $follower['history'][0]);
        $this->assertSame('Bleak Falls Barrow', $follower['questJournal']['quests'][0]['name']);
        // A quest without active (an older plugin) is stored as tracked.
        $this->assertSame([true, false], array_column($follower['questJournal']['quests'], 'active'));
        foreach ([$faendal, null] as $other) {
            $this->assertSame([], $sections($other)['history']);
            $this->assertArrayNotHasKey('questJournal', $sections($other));
        }

        $ingress->record(['event_type' => 'quest.journal', 'payload' => ['complete' => true, 'quests' => []]]
            + $this->questObjective('6c1f9d3e-2b4a-4c8d-9e0f-000000000004', [], 1200));
        $this->assertArrayNotHasKey('questJournal', $sections($this->lydia));
        $this->assertArrayHasKey('questJournal', $sections($this->lydia, 1150));

        Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, null, self::OTHER_SESSION);
        $this->assertSame([], $sections($this->lydia)['history']);
        $this->assertArrayNotHasKey('questJournal', $sections($this->lydia));
    }

    /**
     * Returns a quest objective as the game sends it, with payload fields replaced or added.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function questObjective(string $requestId, array $payload = [], int $gamets = 1000, string $session = self::SESSION): array
    {
        return [
            'type' => ContextEventInput::GAME_REQUEST_TYPE,
            'playthrough_id' => self::PLAYTHROUGH,
            'session_id' => $session,
            'request_id' => $requestId,
            'event_type' => 'quest.objective_displayed',
            'gamets' => $gamets,
            'gametm' => 1,
            'payload' => array_merge(['plugin' => 'Skyrim.esm', 'baseid' => '0003372b', 'objective_index' => 10, 'instance_id' => 0], $payload),
            'characters_present' => [],
        ];
    }

    /**
     * Counts the stored quest objectives.
     */
    private function questObjectiveCount(): int
    {
        return (int) $this->schema->connection->fetchOne("SELECT COUNT(*) FROM core_context_event WHERE event_type = 'quest.objective_displayed'");
    }

    /**
     * Records an item transfer between two rids at 1000.1, marked as a trade when $trade is true.
     *
     * @param array<int, array<string, mixed>> $items
     */
    private function transfer(string $actorRid, string $targetRid, string $direction, array $items, bool $trade = false): ContextEvent
    {
        $payload = ['action' => 'items_transferred', 'direction' => $direction, 'items' => $items];

        return $this->record('npc.action', 1000, 1, [
            'characters_present' => [['rid' => $actorRid, 'role' => 'actor'], ['rid' => $targetRid, 'role' => 'target']],
            'payload' => $trade ? $payload + ['trade' => true] : $payload,
        ]);
    }

    /**
     * Returns the detail row of a recorded event, or null when it has none.
     *
     * @return array<string, mixed>|null
     */
    private function detail(ContextEvent $event): ?array
    {
        return PhysicalObservation::findByContextEvent((int) $event->getId());
    }

    /**
     * Registers the NPC of a runtime (FF) actor and returns its character_id; a new name for the rid gets a new NPC.
     */
    private function registerRuntimeNpc(string $name, string $rid): int
    {
        return Npc::registerRuntimeActor(900, $name, $rid, null, null, null, null, null, null, null)['character_id'];
    }

    /**
     * Registers an NPC for a Skyrim.esm reference and returns its character_id.
     */
    private function registerNpc(string $name, string $refId): int
    {
        return Npc::registerActor(0, $name, 'skyrim.esm', $refId, null, null, null, null, null)['character_id'];
    }

    /**
     * Records an event of the given type at a game moment.
     *
     * @param array<string, mixed> $fields
     */
    private function record(string $type, int $gamets, int $gametm, array $fields, string $playthroughId = self::PLAYTHROUGH): ContextEvent
    {
        return $this->manager->record(ContextEventInput::fromArray(array_merge([
            'playthrough_id' => $playthroughId,
            'event_type' => $type,
            'gamets' => $gamets,
            'gametm' => $gametm,
        ], $fields)));
    }

    /**
     * Records a pending line said by Lydia in a chain.
     */
    private function dialogue(string $chainId, int $gamets, int $gametm): ContextEvent
    {
        return $this->record('dialogue', $gamets, $gametm, [
            'characters_present' => [['rid' => self::LYDIA_RID, 'role' => 'speaker']],
            'chain_id' => $chainId,
            'payload' => ['text' => "Line at {$gamets}.{$gametm}"],
        ]);
    }

    /**
     * Records a line said by Lydia and confirms it was spoken.
     */
    private function spokenDialogue(string $chainId, int $gamets, int $gametm): ContextEvent
    {
        $line = $this->dialogue($chainId, $gamets, $gametm);
        $this->manager->markDialogueSpoken((int) $line->getId(), SpeechConfirmation::Confirmed);

        return $line;
    }

    /**
     * Returns the ID of the event recorded at a gamets.
     */
    private function eventIdAt(int $gamets): int
    {
        return (int) $this->schema->connection->fetchOne('SELECT id FROM core_context_event WHERE gamets = :gamets', ['gamets' => $gamets]);
    }
}
