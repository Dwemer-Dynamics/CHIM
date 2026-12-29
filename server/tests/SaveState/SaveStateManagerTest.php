<?php

/**
 * Tests NPC runtime across saves, loads and playthrough switches, against PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\SaveState;

use Chim\Core\Entities\System\DialogueRequest;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcActor;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ContextManager\ContextEventInput;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use Chim\Managers\MessageHandler\MessageHandler;
use Chim\Managers\ReferenceResolver\RuntimeReferenceResolver;
use Chim\Managers\SaveState\SaveSignal;
use Chim\Managers\SaveState\SaveStateManager;
use Chim\Tests\MessageHandler\Support\FakeMessageNotifier;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SaveStateManagerTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    private const OTHER_PLAYTHROUGH = '9a1b2c3d-0000-4000-8000-000000000001';
    // One in-game day in gamets.
    private const DAY = 10000000;

    private ?PostgresTestSchema $schema = null;
    private Connection $connection;
    private MessageHandler $messages;
    private SaveStateManager $manager;

    /**
     * Creates fresh tables in a temporary PostgreSQL schema, or skips when PostgreSQL is unavailable.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->connection = $this->schema->connection;
        $this->messages = new MessageHandler(new FakeMessageNotifier(), 600, 65536, static fn (): DateTimeImmutable => new DateTimeImmutable('now'));
        $this->manager = new SaveStateManager($this->messages, 3);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * The first save copies every NPC; later saves only copy NPCs that changed.
     */
    public function testSaveCopiesOnlyChangedNpcs(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->addNpc('Faendal', 100);

        $this->assertSame(2, $this->save(1000)['npcs_copied']);
        $this->assertSame(0, $this->save(2000)['npcs_copied']);
        $this->setPersonality($lydia, 'Loyal');
        $this->assertSame(1, $this->save(3000)['npcs_copied']);
        $this->assertSame(3, $this->countRows('core_npc_runtime_history'));
        $this->assertSame(self::PLAYTHROUGH, Playthrough::findActiveId());
    }

    /**
     * Loading a save restores the NPC state of that save, including changes never saved.
     */
    public function testLoadRestoresNpcState(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->setPersonality($lydia, 'Calm');
        $this->save(1000);
        $this->setPersonality($lydia, 'Angry');
        $this->save(2000);
        $this->setPersonality($lydia, 'Never saved');

        $result = $this->load(1000);

        $this->assertSame(1, $result['npcs_restored']);
        $this->assertSame('Calm', $this->personality($lydia));
        $this->load(1000);
        $this->setPersonality($lydia, 'Changed again');
        $this->load(1000);
        $this->assertSame('Calm', $this->personality($lydia));
    }

    /**
     * NPCs created after the loaded save are kept with their actor links, inactive and without their future summary; older ones stay.
     */
    public function testLoadRetainsNpcsCreatedLaterInactive(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->connection->executeStatement('UPDATE core_npc SET created_gamets = NULL WHERE character_id = :id', ['id' => $lydia]);
        $this->save(1000);
        $bandit = $this->addNpc('Buck Rogers [Bandit]', 1500);
        $this->giveFutureState($bandit);

        $result = $this->load(1000);

        $this->assertSame(0, $result['npcs_deleted']);
        $this->assertRetainedInactive($bandit);
        $this->assertSame($bandit, NpcActor::find('skyrim.esm', $this->refId('Buck Rogers [Bandit]'))?->getCharacterId());
        $this->assertNotNull(Npc::findByCharacterId($lydia));
        // The placed actor met again reuses its retained owner instead of getting a new one.
        $this->assertSame($bandit, $this->addNpc('Buck Rogers [Bandit]', 1100));
    }

    /**
     * Loading a save from before the game reused a runtime rid keeps the current link; npc.add corrects it.
     *
     * The rid may name another actor after the load, so the link is never rewound to the first actor.
     */
    public function testLoadBeforeRuntimeRidReuseKeepsCurrentLink(): void
    {
        $this->save(500);
        $bandit = $this->addRuntimeNpc('Buck Rogers [Bandit]', 1000);
        $this->assertSame($bandit, $this->addRuntimeNpc('Buck Rogers [Bandit]', 1200));
        $this->save(1500);
        $hunter = $this->addRuntimeNpc('Jon Snow [Hunter]', 2000);
        $this->assertSame($hunter, $this->resolveRuntime());

        $this->giveFutureState($hunter);

        $result = $this->load(1500);

        $this->assertSame(0, $result['npcs_deleted']);
        $this->assertRetainedInactive($hunter);
        $this->assertRuntimeLinkKept($hunter, $bandit);
        // The actor the game gives the rid after the load registers and takes the link over.
        $newcomer = $this->addRuntimeNpc('Buck Rogers [Bandit]', 1600);
        $this->assertNotContains($newcomer, [$bandit, $hunter]);
        $this->assertSame($newcomer, $this->resolveRuntime());
    }

    /**
     * Loading a save from before a runtime rid was reused keeps the current link and both canonical NPCs.
     *
     * The save point holds only its playthrough, gamets and time; nothing about actor links is kept for a load.
     */
    public function testLoadKeepsReusedRuntimeLinkAndBothNpcs(): void
    {
        $bandit = $this->addRuntimeNpc('Buck Rogers [Bandit]', 1000);
        $this->save(1500);
        $columns = array_keys($this->connection->fetchAssociative('SELECT * FROM core_save_point'));
        sort($columns);
        $this->assertSame(['created_at', 'gamets', 'playthrough_id'], $columns);
        $hunter = $this->addRuntimeNpc('Jon Snow [Hunter]', 2000);
        $this->giveFutureState($hunter);

        $this->load(1500);

        $this->assertRetainedInactive($hunter);
        $this->assertRuntimeLinkKept($hunter, $bandit);
        $this->assertNotNull(Npc::findByCharacterId($bandit));
    }

    /**
     * Renames, relinks and removals of placed actor links after a save survive loading it, while NPC state still rewinds.
     */
    public function testLoadKeepsPlacedActorLinksChangedAfterTheSave(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $faendal = $this->addNpc('Faendal', 100);
        $camilla = $this->addNpc('Camilla', 100);
        $this->setPersonality($lydia, 'Calm');
        $this->save(1000);
        Npc::rename($lydia, 'skyrim.esm', $this->refId('Lydia'), 'Lydia the Brave');
        $edited = $this->addNpc('Faendal (edited)', null);
        // An editor relink takes the key's lock and refuses an owner that does not exist, writing nothing.
        $this->assertSame(['rejected', 'missing_character'], array_values(NpcActor::editCurrentLink(
            'skyrim.esm',
            $this->refId('Faendal'),
            $edited + 1000,
            fn () => $this->fail('A relink to a missing NPC must not be written.')
        )));
        $relinked = NpcActor::editCurrentLink('skyrim.esm', $this->refId('Faendal'), $edited, fn (): int => $this->connection->executeStatement(
            'UPDATE core_npc_actor SET character_id = :edited WHERE plugin = :plugin AND refid = :refId',
            ['edited' => $edited, 'plugin' => 'skyrim.esm', 'refId' => $this->refId('Faendal')]
        ));
        $this->assertSame('accepted', $relinked['outcome']);
        $this->connection->executeStatement('DELETE FROM core_npc_actor WHERE character_id = :id', ['id' => $camilla]);
        $this->setPersonality($lydia, 'Angry');

        $this->load(1000);

        $link = NpcActor::find('skyrim.esm', $this->refId('Lydia'));
        $this->assertSame([$lydia, 'Lydia the Brave'], [$link->getCharacterId(), $link->getName()]);
        $this->assertSame($edited, NpcActor::find('skyrim.esm', $this->refId('Faendal'))?->getCharacterId());
        $this->assertNull(NpcActor::find('skyrim.esm', $this->refId('Camilla')));
        $this->assertNotNull(Npc::findByCharacterId($faendal));
        $this->assertSame('Calm', $this->personality($lydia));
    }

    /**
     * Loading a save from before a runtime actor was first met keeps its owner and link, inactive and without its future summary.
     *
     * The key had no copy at the save, so its continuity is unknown and the current link stays (FF unknown continuity).
     */
    public function testLoadBeforeRuntimeActorKeepsItInactive(): void
    {
        $this->save(500);
        $bandit = $this->addRuntimeNpc('Buck Rogers [Bandit]', 1000);
        $this->giveFutureState($bandit);

        $this->load(500);

        $this->assertRetainedInactive($bandit);
        $this->assertSame($bandit, $this->resolveRuntime());
        $this->assertSame(1, $this->countRows('core_npc_actor'));
    }

    /**
     * The discarded future's history is removed, and saving and loading keep working afterwards.
     */
    public function testLoadDiscardsLaterHistory(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->setPersonality($lydia, 'A');
        $this->save(1000);
        $this->setPersonality($lydia, 'B');
        $this->save(2000);

        $this->load(1000);
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_npc_runtime_history WHERE saved_gamets > 1000'));
        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_save_point WHERE gamets > 1000'));

        $this->setPersonality($lydia, 'C');
        $this->save(1500);
        $this->setPersonality($lydia, 'D');
        $this->load(1500);
        $this->assertSame('C', $this->personality($lydia));
    }

    /**
     * Runtime history leaves Background Life goals apart from roleplay goals. Personality and other authored values survive a load.
     */
    public function testLoadRestoresBackgroundLifeGoalsApartFromDialogueGoals(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->connection->executeStatement(
            "UPDATE core_npc SET background_life_goals = 'Mind the forge.', "
            . "goals = '[{\"id\":\"brother\",\"text\":\"Find my brother.\",\"status\":\"active\"}]'::jsonb, "
            . "personality = 'Loyal', occupation = 'Housecarl', "
            . "metadata = '{\"settings\":{\"npc.note\":\"first\"},\"voice_type_rid\":\"Skyrim.esm:00013AD7\",\"active\":true,\"activation_reason\":\"nearby\"}'::jsonb, "
            . "extended_data = '{\"kept\":true,\"middle_term_memory\":{\"1\":\"Summary\"}}'::jsonb "
            . 'WHERE character_id = :id',
            ['id' => $lydia]
        );

        $this->save(1000);
        $copy = $this->connection->fetchOne(
            'SELECT state::text FROM core_npc_runtime_history WHERE character_id = :id AND saved_gamets = 1000',
            ['id' => $lydia]
        );
        self::assertIsString($copy);
        $state = json_decode($copy, true);
        $keys = array_keys($state);
        sort($keys);
        self::assertSame(
            ['created_gamets', 'extended_data', 'gamets_last_updated', 'metadata', 'plugins_data'],
            $keys
        );
        self::assertSame(100, $state['created_gamets']);
        self::assertNull($state['gamets_last_updated']);
        self::assertNull($state['plugins_data']);
        $metadataKeys = array_keys($state['metadata']);
        sort($metadataKeys);
        self::assertSame(['activation_reason', 'active'], $metadataKeys);
        self::assertTrue($state['metadata']['active']);
        self::assertSame('nearby', $state['metadata']['activation_reason']);
        self::assertArrayNotHasKey('settings', $state['metadata']);
        self::assertArrayNotHasKey('voice_type_rid', $state['metadata']);
        self::assertSame(['1' => 'Summary'], $state['extended_data']['middle_term_memory']);
        $extendedKeys = array_keys($state['extended_data']);
        sort($extendedKeys);
        self::assertSame(['middle_term_memory'], $extendedKeys);
        self::assertArrayNotHasKey('background_life_goals', $state);
        self::assertArrayNotHasKey('goals', $state);
        self::assertArrayNotHasKey('personality', $state);
        self::assertArrayNotHasKey('occupation', $state);
        self::assertArrayNotHasKey('background_life_goals', $state['extended_data']);
        self::assertArrayNotHasKey('kept', $state['extended_data']);

        $this->connection->executeStatement(
            "UPDATE core_npc SET background_life_goals = 'Later plan.', "
            . "goals = '[{\"id\":\"mead\",\"text\":\"Share a mead.\",\"status\":\"active\"}]'::jsonb, "
            . "extended_data = '{\"kept\":false}'::jsonb, personality = 'Changed', occupation = 'Merchant', "
            . "metadata = jsonb_set(metadata, '{settings,npc.note}', '\"kept\"') || '{\"active\":false}'::jsonb "
            . 'WHERE character_id = :id',
            ['id' => $lydia]
        );
        $this->load(1000);

        $row = $this->connection->fetchAssociative(
            'SELECT background_life_goals, goals::text AS goals, personality, occupation, '
            . "metadata->'settings'->>'npc.note' AS note, metadata->>'voice_type_rid' AS voice, "
            . "metadata->'active' AS active, metadata->>'activation_reason' AS reason, extended_data::text AS extended_data "
            . 'FROM core_npc WHERE character_id = :id',
            ['id' => $lydia]
        );
        self::assertSame('Later plan.', $row['background_life_goals']);
        self::assertStringContainsString('Share a mead.', (string) $row['goals']);
        self::assertStringNotContainsString('Later plan.', (string) $row['goals']);
        self::assertStringNotContainsString('Mind the forge.', (string) $row['goals']);
        self::assertStringNotContainsString('Find my brother.', (string) $row['goals']);
        self::assertStringNotContainsString('Share a mead.', (string) $row['background_life_goals']);
        self::assertStringNotContainsString('Find my brother.', (string) $row['background_life_goals']);
        self::assertSame('Changed', $row['personality']);
        self::assertSame('Merchant', $row['occupation']);
        self::assertSame('kept', $row['note']);
        self::assertSame('Skyrim.esm:00013AD7', $row['voice']);
        self::assertSame('true', $row['active']);
        self::assertSame('nearby', $row['reason']);
        $extended = json_decode((string) $row['extended_data'], true);
        $loadedKeys = array_keys($extended);
        sort($loadedKeys);
        self::assertSame(['kept', 'middle_term_memory'], $loadedKeys);
        self::assertFalse($extended['kept']);
        self::assertSame(['1' => 'Summary'], $extended['middle_term_memory']);
    }

    /**
     * Loading a point before any copy leaves NPCs as they are and reports the unknown point.
     */
    public function testLoadBeforeAnyHistoryKeepsNpcs(): void
    {
        $lydia = $this->addNpc('Lydia', null);
        $this->setPersonality($lydia, 'A');
        $this->save(1000);
        $this->setPersonality($lydia, 'B');

        $result = $this->load(500);

        $this->assertSame(0, $result['npcs_restored']);
        $this->assertSame('B', $this->personality($lydia));
    }

    /**
     * A copy restores the runtime it holds. An authored column changed after the save stays as it is now.
     */
    public function testRestoreKeepsColumnsMissingFromOldCopies(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->setPersonality($lydia, 'Calm');
        $this->save(1000);
        $this->connection->executeStatement(
            "UPDATE core_npc SET personality = 'Angry', occupation = 'Housecarl' WHERE character_id = :id",
            ['id' => $lydia]
        );

        $this->load(1000);

        $this->assertSame('Calm', $this->personality($lydia));
        $this->assertSame(
            ['Angry', 'Housecarl'],
            array_values($this->connection->fetchAssociative(
                'SELECT personality, occupation FROM core_npc WHERE character_id = :id',
                ['id' => $lydia]
            ))
        );
    }

    /**
     * Only the newest save points are kept, and an NPC unchanged since an old save still restores at each of them.
     */
    public function testRetentionKeepsWhatEachKeptSaveNeeds(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $faendal = $this->addNpc('Faendal', 100);
        $this->setPersonality($lydia, 'Steady');
        $this->save(1000);
        foreach ([2000, 3000, 4000, 5000] as $gamets) {
            $this->setPersonality($faendal, "Faendal at {$gamets}");
            $this->save($gamets);
        }

        $this->assertSame([3000, 4000, 5000], array_map('intval', $this->connection->fetchFirstColumn('SELECT gamets FROM core_save_point ORDER BY gamets')));
        $this->setPersonality($lydia, 'Changed');
        $this->setPersonality($faendal, 'Changed');
        $this->load(3000);
        $this->assertSame('Steady', $this->personality($lydia));
        $this->assertSame('Faendal at 3000', $this->personality($faendal));
        $this->assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM core_npc_runtime_history WHERE character_id = :id AND saved_gamets < 3000',
            ['id' => $faendal]
        ));
    }

    /**
     * Loading a save older than every kept one is reported, and NPCs created later are still removed.
     */
    public function testLoadOlderThanKeptSaves(): void
    {
        foreach ([1000, 2000, 3000, 4000] as $gamets) {
            $this->save($gamets);
        }
        $bandit = $this->addNpc('Buck Rogers [Bandit]', 1500);
        $this->giveFutureState($bandit);
        $playthroughBefore = Playthrough::findActiveId();

        $result = $this->load(1200);

        $this->assertSame(0, $result['npcs_deleted']);
        $this->assertRetainedInactive($bandit);
        $this->assertSame($playthroughBefore, Playthrough::findActiveId());
    }

    /**
     * A new playthrough becomes active with an empty runtime. The previous history and authored profile stay.
     */
    public function testAnotherPlaythroughSwitchesWithoutRestoring(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->setPersonality($lydia, 'A');
        $this->connection->executeStatement(
            "UPDATE core_npc SET personality = 'Authored' WHERE character_id = :id",
            ['id' => $lydia]
        );
        $this->save(1000);
        $this->setPersonality($lydia, 'B');

        $result = $this->manager->restoreLoad(SaveSignal::fromArray(
            ['type' => 'save.loaded', 'playthrough_id' => self::OTHER_PLAYTHROUGH, 'gamets' => 10],
            SaveSignal::SAVE_LOADED
        ));

        $this->assertTrue($result['playthrough_switched']);
        $this->assertNull($this->personality($lydia));
        $this->assertSame('Authored', $this->connection->fetchOne('SELECT personality FROM core_npc WHERE character_id = :id', ['id' => $lydia]));
        $this->assertSame(self::OTHER_PLAYTHROUGH, Playthrough::findActiveId());
        $this->assertSame(1, $this->countRows('core_npc_runtime_history'));
        $this->assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM core_save_point WHERE playthrough_id = :id',
            ['id' => self::PLAYTHROUGH]
        ));
        $this->assertNull(Npc::findByCharacterId($lydia)->getCreatedGamets());
    }

    /**
     * Two playthroughs keep different runtime at the same game time. An authored edit and a global setting stay, and a failed load rolls back.
     */
    public function testTwoPlaythroughsKeepRuntimeAtTheSameTime(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $actor = NpcActor::find('skyrim.esm', $this->refId('Lydia'))?->getCharacterId();
        $this->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('test.playthrough_npc_runtime', '\"kept\"', NOW())"
        );
        $this->connection->executeStatement(
            "UPDATE core_npc SET personality = 'Shared', metadata = COALESCE(metadata, '{}'::jsonb) "
            . "|| '{\"settings\":{\"npc.note\":\"first\"}}'::jsonb WHERE character_id = :id",
            ['id' => $lydia]
        );
        $this->setPersonality($lydia, 'Alpha');
        $this->save(1000);
        $this->saveAs(self::OTHER_PLAYTHROUGH, 1000);
        $this->setPersonality($lydia, 'Beta');
        $this->saveAs(self::OTHER_PLAYTHROUGH, 1000);
        $this->connection->executeStatement(
            "UPDATE core_npc SET personality = 'Edited', metadata = jsonb_set(metadata, '{settings,npc.note}', '\"kept\"') WHERE character_id = :id",
            ['id' => $lydia]
        );
        $this->assertSame(
            [self::PLAYTHROUGH, self::OTHER_PLAYTHROUGH],
            $this->connection->fetchFirstColumn(
                'SELECT playthrough_id FROM core_npc_runtime_history WHERE character_id = :id AND saved_gamets = 1000 ORDER BY playthrough_id',
                ['id' => $lydia]
            )
        );

        $captured = $this->control();
        $this->load(1000);
        $this->assertSame('Alpha', $this->personality($lydia));
        $this->assertSame('100', $this->createdGamets($lydia));
        $ran = false;
        $stale = Playthrough::withCurrentWorkerCapture($captured, static function () use (&$ran): bool {
            $ran = true;

            return true;
        });
        $this->assertSame(['rejected', 'stale_load', false], [$stale['outcome'], $stale['reason'], $ran]);

        $this->manager->restoreLoad(SaveSignal::fromArray(
            ['type' => 'save.loaded', 'playthrough_id' => self::OTHER_PLAYTHROUGH, 'gamets' => 1000],
            SaveSignal::SAVE_LOADED
        ));
        $this->assertSame('Beta', $this->personality($lydia));
        $this->assertNull($this->createdGamets($lydia));
        $this->assertSame('Edited', $this->connection->fetchOne('SELECT personality FROM core_npc WHERE character_id = :id', ['id' => $lydia]));
        $this->assertSame('kept', $this->connection->fetchOne(
            "SELECT metadata->'settings'->>'npc.note' FROM core_npc WHERE character_id = :id",
            ['id' => $lydia]
        ));
        $this->assertSame('kept', $this->connection->fetchOne(
            "SELECT config_value #>> '{}' FROM core_config_setting WHERE config_key = 'test.playthrough_npc_runtime'"
        ));
        $this->assertSame($actor, NpcActor::find('skyrim.esm', $this->refId('Lydia'))?->getCharacterId());

        $before = $this->control();
        try {
            Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, function (): int {
                throw new RuntimeException('Forced failure after the restore.');
            });
            $this->fail('The forced failure should have been thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Forced failure after the restore.', $exception->getMessage());
        }
        $this->assertSame('Beta', $this->personality($lydia));
        $this->assertSame(self::OTHER_PLAYTHROUGH, Playthrough::findActiveId());
        $this->assertSame(2, $this->countRows('core_npc_runtime_history'));
        $this->assertSame($before, $this->control());
    }

    /** Copy and replay one inactive NPC timeline atomically, keeping the other timeline and shared data. */
    public function testNpcRuntimeCopyRestoresOnlyItsOriginalPlaythroughAndRollsBackOnFailure(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->setPersonality($lydia, 'Alpha');
        $this->save(1000);
        $archive = Playthrough::copyNpcRuntime(self::PLAYTHROUGH);
        self::assertIsString($archive);
        self::assertFalse(Playthrough::restoreNpcRuntime(self::PLAYTHROUGH, $archive));

        $this->setPersonality($lydia, 'Alpha later');
        $this->connection->executeStatement(
            "UPDATE core_npc_runtime_history SET state = jsonb_set(state, '{extended_data,dynamic_biography,text}', "
            . "'\"Changed history\"'::jsonb) WHERE playthrough_id = ? AND character_id = ?",
            [self::PLAYTHROUGH, $lydia]
        );
        $this->saveAs(self::OTHER_PLAYTHROUGH, 500);
        $this->setPersonality($lydia, 'Beta');
        $this->saveAs(self::OTHER_PLAYTHROUGH, 1000);
        $this->connection->executeStatement('UPDATE core_npc SET personality = ? WHERE character_id = ?', ['Shared edit', $lydia]);
        $this->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('test.runtime_copy', 'true'::jsonb, NOW())"
        );

        $before = Playthrough::copyNpcRuntime(self::PLAYTHROUGH);
        $other = Playthrough::copyNpcRuntime(self::OTHER_PLAYTHROUGH);
        $corrupt = json_decode($archive, false, 512, JSON_THROW_ON_ERROR);
        $corrupt->history[] = $corrupt->history[0];
        try {
            Playthrough::restoreNpcRuntime(self::PLAYTHROUGH, json_encode($corrupt, JSON_THROW_ON_ERROR));
            self::fail('The duplicate history row should roll the restore back.');
        } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            self::assertSame($before, Playthrough::copyNpcRuntime(self::PLAYTHROUGH));
        }

        self::assertTrue(Playthrough::restoreNpcRuntime(self::PLAYTHROUGH, $archive));
        self::assertSame($archive, Playthrough::copyNpcRuntime(self::PLAYTHROUGH));
        self::assertSame($other, Playthrough::copyNpcRuntime(self::OTHER_PLAYTHROUGH));
        self::assertSame('Beta', $this->personality($lydia));
        $this->load(1000);
        self::assertSame('Alpha', $this->personality($lydia));
        self::assertSame('Shared edit', $this->connection->fetchOne('SELECT personality FROM core_npc WHERE character_id = ?', [$lydia]));
        self::assertSame('true', $this->connection->fetchOne("SELECT config_value::text FROM core_config_setting WHERE config_key = 'test.runtime_copy'"));

        // A copy carries its own save points, marks and story rows, so newer saves and retention never block it.
        $event = $this->recordEquip(1500);
        $withEvent = Playthrough::copyNpcRuntime(self::PLAYTHROUGH);
        $this->save(2000);
        $this->save(3000);
        $this->connection->executeStatement('DELETE FROM core_context_event WHERE id = ?', [$event]);
        $this->saveAs(self::OTHER_PLAYTHROUGH, 3000);
        // A version 1 copy still restores only while the save points match it exactly.
        $old = json_decode($archive, true, 512, JSON_THROW_ON_ERROR);
        $old['version'] = 1;
        unset($old['tables'], $old['player']);
        $beforeOld = Playthrough::copyNpcRuntime(self::PLAYTHROUGH);
        self::assertFalse(Playthrough::restoreNpcRuntime(self::PLAYTHROUGH, json_encode($old, JSON_THROW_ON_ERROR)));
        self::assertSame($beforeOld, Playthrough::copyNpcRuntime(self::PLAYTHROUGH));
        self::assertTrue(Playthrough::restoreNpcRuntime(self::PLAYTHROUGH, $withEvent));
        self::assertSame($withEvent, Playthrough::copyNpcRuntime(self::PLAYTHROUGH));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_context_event WHERE id = ?', [$event]));
    }

    /**
     * Loading cancels pending player dialogue of both endpoints and its requests, and leaves other scopes alone.
     */
    public function testLoadCancelsPendingDialogue(): void
    {
        $player = $this->messages->enqueue($this->messages->createRequest('player'), 'dialogue');
        $userInput = $this->messages->enqueue($this->messages->createRequest('user_input'), 'dialogue');
        $npcScope = $this->messages->enqueue($this->messages->createRequest('npc'), 'npc');
        DialogueRequest::create(
            $player->requestId, new DateTimeImmutable(), 'dialogue.request', 1, 1, 'chain', '00000014', null,
            null, null, null, ['type' => 'dialogue.request'], new DateTimeImmutable()
        );

        $result = $this->load(1000);

        $this->assertSame(2, $result['messages_cancelled']);
        $this->assertSame(MessageStatus::Cancelled, $this->messageStatus($player->id));
        $this->assertSame(MessageStatus::Cancelled, $this->messageStatus($userInput->id));
        $this->assertSame(MessageStatus::Pending, $this->messageStatus($npcScope->id));
        $this->assertSame('cancelled', $this->connection->fetchOne('SELECT status FROM core_dialogue_request'));
    }

    /**
     * Loading a save discards the later physical facts with their detail rows; earlier ones keep theirs.
     */
    public function testLoadDiscardsDetailOfLaterPhysicalFacts(): void
    {
        $equip = fn (int $gamets): int => (int) ContextManager::createDefault()->record(ContextEventInput::fromArray([
            'playthrough_id' => self::PLAYTHROUGH,
            'event_type' => 'npc.action',
            'gamets' => $gamets,
            'gametm' => 0,
            'characters_present' => [['rid' => '00000014', 'role' => 'actor']],
            'payload' => ['action' => 'equipment_changed', 'items' => [['name' => 'Steel Sword', 'equipped' => true]]],
        ]))->getId();
        $this->save(1000);
        $kept = $equip(900);
        $equip(1500);

        $this->load(1000);

        $this->assertSame(1, $this->countRows('core_physical_observation'));
        $this->assertSame($kept, (int) $this->connection->fetchOne('SELECT context_event_id FROM core_physical_observation'));
    }

    /**
     * A load that goes back more than the threshold archives what it cuts, cascades included, and leaves the live tables as a plain cut.
     */
    public function testLargeRollbackArchivesTheCutAsATimelineBranch(): void
    {
        $manager = new SaveStateManager($this->messages, 3, archiveGap: self::DAY);
        $this->manager = $manager;
        $this->save(1000);
        $kept = $this->recordEquip(900);
        $this->recordEquip(1000 + 3 * self::DAY);

        $answer = $this->load(1000);

        $this->assertSame([$kept], array_map('intval', $this->connection->fetchFirstColumn('SELECT id FROM core_context_event')));
        $this->assertSame(1, $this->countRows('core_physical_observation'));
        $rollback = $answer['rollback'];
        $this->assertSame('pending', $rollback['status']);
        $this->assertSame(1000, $rollback['from_gamets']);
        $this->assertSame(1000 + 3 * self::DAY, $rollback['to_gamets']);
        $this->assertSame(3.0, $rollback['days']);
        $this->assertSame(1, $rollback['events']);
        $this->assertSame(
            ['core_context_event' => 1, 'core_physical_observation' => 1],
            array_map('intval', $this->connection->fetchAllKeyValue(
                'SELECT table_name, COUNT(*) FROM core_timeline_branch_row GROUP BY table_name ORDER BY table_name'
            ))
        );

        // A delete outside a rollback is never archived.
        $this->connection->executeStatement('DELETE FROM core_context_event');
        $this->assertSame(2, $this->countRows('core_timeline_branch_row'));

        $branch = $rollback['branch_id'];
        $this->assertSame('kept', Playthrough::decideTimelineBranch($branch, 'keep', self::PLAYTHROUGH)['branch']['status']);
        $this->assertSame('not_found', Playthrough::decideTimelineBranch($branch, 'keep', self::OTHER_PLAYTHROUGH)['reason']);
        $deleted = Playthrough::decideTimelineBranch($branch, 'delete');
        $this->assertSame('discarded', $deleted['branch']['status']);
        $this->assertSame(0, $this->countRows('core_timeline_branch_row'));
        $this->assertSame('discarded', Playthrough::decideTimelineBranch($branch, 'keep')['reason']);
        $this->assertFalse(Playthrough::decideTimelineBranch($branch, 'delete')['changed']);
        $this->assertSame('discarded', Playthrough::listTimelineBranches()[0]['status']);
    }

    /**
     * A rollback shorter than the threshold, or with the threshold off, cuts as before and keeps no branch.
     */
    public function testShortRollbackCutsWithoutABranch(): void
    {
        $this->manager = new SaveStateManager($this->messages, 3, archiveGap: self::DAY);
        $this->save(1000);
        $this->recordEquip(1000 + intdiv(self::DAY, 2));

        $answer = $this->load(1000);

        $this->assertArrayNotHasKey('rollback', $answer);
        $this->assertSame(0, $this->countRows('core_context_event'));
        $this->assertSame(0, $this->countRows('core_timeline_branch'));

        $this->manager = new SaveStateManager($this->messages, 3);
        $this->recordEquip(1000 + 5 * self::DAY);
        $this->assertArrayNotHasKey('rollback', $this->load(1000));
        $this->assertSame(0, $this->countRows('core_timeline_branch_row'));
    }

    /**
     * A save made well before recorded events is a missed load: its cut is archived too, and each playthrough keeps its newest branches.
     */
    public function testSaveBeforeRecordedEventsArchivesAndRetentionKeepsTheNewest(): void
    {
        $this->manager = new SaveStateManager($this->messages, 3, archiveGap: self::DAY, keptBranches: 2);
        $this->save(1000);
        $ids = [];
        foreach ([1, 2, 3] as $round) {
            $this->recordEquip(1000 + 2 * self::DAY);
            $answer = $this->save(1000 + $round);
            $this->assertSame('save', Playthrough::listTimelineBranches()[0]['cause']);
            $ids[] = $answer['rollback']['branch_id'];
        }

        $this->assertSame(0, $this->countRows('core_context_event'));
        $this->assertSame(
            [$ids[2], $ids[1]],
            array_column(Playthrough::listTimelineBranches(), 'branch_id')
        );
    }

    /**
     * Only unanswered branches count against the limit, so a kept branch outlives newer deleted and unanswered ones.
     */
    public function testRetentionIgnoresDeletedBranches(): void
    {
        $this->manager = new SaveStateManager($this->messages, 3, archiveGap: self::DAY, keptBranches: 1);
        $this->save(1000);
        $rollback = function (): string {
            $this->recordEquip(1000 + 2 * self::DAY);

            return $this->load(1000)['rollback']['branch_id'];
        };
        $kept = $rollback();
        Playthrough::decideTimelineBranch($kept, 'keep');
        $deleted = $rollback();
        Playthrough::decideTimelineBranch($deleted, 'delete');
        $newest = $rollback();

        $statuses = array_column(Playthrough::listTimelineBranches(), 'status', 'branch_id');
        $this->assertSame([$newest => 'pending', $deleted => 'discarded', $kept => 'kept'], $statuses);
        $this->assertSame(
            4,
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_timeline_branch_row WHERE branch_id IN (?, ?)', [$kept, $newest])
        );
    }

    /**
     * Malformed signals are refused before the database is touched.
     */
    public function testRejectsMalformedSignals(): void
    {
        $valid = ['type' => 'save.created', 'playthrough_id' => self::PLAYTHROUGH, 'gamets' => 1];
        $invalid = [
            ['type' => 'save.loaded'] + $valid,
            ['playthrough_id' => 'not-a-uuid'] + $valid,
            ['gamets' => -1] + $valid,
            ['gamets' => '1'] + $valid,
            'save.created',
        ];
        foreach ($invalid as $input) {
            try {
                SaveSignal::fromArray($input, SaveSignal::SAVE_CREATED);
                $this->fail('The signal should have been refused: ' . json_encode($input));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(self::PLAYTHROUGH, SaveSignal::fromArray(['playthrough_id' => strtoupper(self::PLAYTHROUGH)] + $valid, SaveSignal::SAVE_CREATED)->playthroughId);
    }

    /** A save can arrive before the first load. Only a retry leaves new dialogue alone. */
    public function testRetriedLoadKeepsNewDialogueAndControlRevision(): void
    {
        $session = '84f4d665-3dc3-45d7-8a61-ad332442b024';
        $load = SaveSignal::fromArray([
            'type' => 'save.loaded', 'playthrough_id' => self::PLAYTHROUGH, 'gamets' => 1000, 'session_id' => $session,
        ], SaveSignal::SAVE_LOADED);
        Playthrough::recordSave(self::PLAYTHROUGH, 1000, 3, $session);
        $this->messages->enqueue($this->messages->createRequest('player'), 'dialogue');
        $this->assertSame(1, $this->manager->restoreLoad($load)['messages_cancelled']);

        $message = $this->messages->enqueue($this->messages->createRequest('player'), 'dialogue');
        $before = $this->control();
        $retry = $this->manager->restoreLoad($load);

        $this->assertSame('accepted', $retry['outcome']);
        $this->assertSame(0, $retry['messages_cancelled']);
        $this->assertSame(MessageStatus::Pending, $this->messageStatus($message->id));
        $this->assertSame($before, $this->control());
    }

    /**
     * A sessionless load always applies, even at the same save point.
     */
    public function testEverySaveAndLoadAdvancesTheControlRevision(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->setPersonality($lydia, 'Calm');
        $start = $this->control()['control_revision'];

        $this->save(1000);
        $this->setPersonality($lydia, 'Angry');
        $this->assertSame(1, $this->load(1000)['npcs_restored']);
        // Without a session ID the server cannot distinguish a retry from a new load.
        $this->setPersonality($lydia, 'Changed after load');
        $this->assertSame(1, $this->load(1000)['npcs_restored']);

        $this->assertSame('Calm', $this->personality($lydia));
        $this->assertSame(['control_revision' => $start + 3, 'playthrough_id' => self::PLAYTHROUGH], $this->control());
    }

    /**
     * A save repeated at the same game time replaces the copies of that save point.
     */
    public function testRepeatedSaveReplacesItsSnapshot(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->save(2000);
        $snapshot = $this->historyHash($lydia, 2000);

        $this->setPersonality($lydia, 'Changed after save');
        $this->assertSame('accepted', $this->save(2000)['outcome']);

        $this->assertNotSame($snapshot, $this->historyHash($lydia, 2000));
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM core_save_point WHERE gamets = 2000'));
    }

    /**
     * The fields of the retired guarded protocol are refused with their name; session_id is optional and only checked.
     */
    public function testRetiredGuardedFieldsAreRefusedAndSessionIdIsOptional(): void
    {
        $load = ['type' => 'save.loaded', 'playthrough_id' => self::PLAYTHROUGH, 'gamets' => 1];
        $session = $this->uuid();
        $retired = [
            'operation_id' => $this->uuid(),
            'client_load_id' => $this->uuid(),
            'expected_control_revision' => 0,
            'load_generation' => 1,
            'starts_load' => false,
            'registration_protocol' => 1,
        ];
        foreach ($retired as $field => $value) {
            try {
                SaveSignal::fromArray([$field => $value, 'session_id' => $session] + $load, SaveSignal::SAVE_LOADED);
                $this->fail("The retired {$field} field should have been refused.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString($field, $exception->getMessage());
            }
        }
        foreach ([null, 7, 'not-a-uuid'] as $invalid) {
            try {
                SaveSignal::fromArray(['session_id' => $invalid] + $load, SaveSignal::SAVE_LOADED);
                $this->fail('An invalid session_id should have been refused: ' . json_encode($invalid));
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('session_id', $exception->getMessage());
            }
        }

        $this->assertNull(SaveSignal::fromArray($load, SaveSignal::SAVE_LOADED)->sessionId);
        $signal = SaveSignal::fromArray(['session_id' => ' ' . strtoupper($session) . ' '] + $load, SaveSignal::SAVE_LOADED);
        $this->assertSame($session, $signal->sessionId);
        // A session changes nothing about how the load is applied.
        $answer = $this->manager->restoreLoad($signal);
        $this->assertSame(['accepted', 'save.restored'], [$answer['outcome'], $answer['type']]);
        $this->assertSame(self::PLAYTHROUGH, Playthrough::findActiveId());
    }

    /**
     * A failure after the restore rolls back NPCs, cancelled dialogue and the control revision together.
     */
    public function testFailureAfterRestoreRollsBackEverything(): void
    {
        $lydia = $this->addNpc('Lydia', 100);
        $this->setPersonality($lydia, 'Calm');
        $this->save(1000);
        $this->setPersonality($lydia, 'Angry');
        $player = $this->messages->enqueue($this->messages->createRequest('player'), 'dialogue');
        $before = $this->control();

        try {
            Playthrough::restoreLoad(self::PLAYTHROUGH, 1000, function (): int {
                $this->messages->cancelScope('player');
                throw new RuntimeException('Forced failure after the restore.');
            });
            $this->fail('The forced failure should have been thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Forced failure after the restore.', $exception->getMessage());
        }

        $this->assertSame('Angry', $this->personality($lydia));
        $this->assertSame(MessageStatus::Pending, $this->messageStatus($player->id));
        $this->assertSame($before, $this->control());
    }

    /**
     * Without the seeded control row, saves and loads fail instead of starting the revision again.
     */
    public function testMissingControlRowIsASchemaError(): void
    {
        $this->connection->executeStatement('DELETE FROM core_timeline_control');

        foreach ([fn () => $this->load(1000), fn () => $this->save(1000)] as $call) {
            try {
                $call();
                $this->fail('A missing control row should be refused.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('core_timeline_control', $exception->getMessage());
            }
        }
        $this->assertSame(0, $this->countRows('core_timeline_control'));
        $this->assertNull(Playthrough::findActiveId());
    }

    /**
     * The control row orders loads even before any playthrough exists, and a held worker publication makes a load wait.
     *
     * After the load, a worker result captured before it is refused without running.
     */
    public function testControlRowSerializesLoadsAndWorkerPublications(): void
    {
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->executeStatement('SET search_path TO ' . $this->connection->fetchOne('SELECT current_schema()') . ', public');
        $this->connection->executeStatement("SET lock_timeout = '300ms'");

        // Empty bootstrap: no playthrough yet, and another session holds the control row.
        $other->beginTransaction();
        $other->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR UPDATE');
        $this->assertLockTimeout(fn () => $this->load(1000));
        $other->rollBack();
        $this->assertNull(Playthrough::findActiveId());

        $this->load(1000);
        $captured = Playthrough::captureWorkerControl();

        // A worker publication holds the shared lock, so a new load waits for it.
        $other->beginTransaction();
        $other->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR SHARE');
        $this->assertLockTimeout(fn () => $this->load(1000));
        $other->rollBack();
        $other->close();

        $this->load(1000);
        $ran = false;
        $stale = Playthrough::withCurrentWorkerCapture($captured, static function () use (&$ran): bool {
            $ran = true;

            return true;
        });
        $this->assertSame(['rejected', 'stale_load', false], [$stale['outcome'], $stale['reason'], $ran]);
        $this->assertSame(
            ['accepted', 7],
            array_values(array_intersect_key(
                Playthrough::withCurrentWorkerCapture(Playthrough::captureWorkerControl(), static fn (): int => 7),
                ['outcome' => true, 'result' => true]
            ))
        );
    }

    /**
     * Dialogue admission runs only for the active playthrough, never borrows it, and a held admission makes a load wait.
     */
    public function testAdmissionNeedsTheActivePlaythrough(): void
    {
        $ran = false;
        $admit = static function () use (&$ran): int {
            $ran = true;

            return 7;
        };
        $refused = Playthrough::withActivePlaythrough(self::PLAYTHROUGH, $admit);
        $this->assertSame(['rejected', 'inactive_playthrough', false], [$refused['outcome'], $refused['reason'], $ran]);

        $this->save(1000);
        $this->assertSame(['accepted', 7], array_values(Playthrough::withActivePlaythrough(self::PLAYTHROUGH, $admit)));

        // Another playthrough is active now: the request's own playthrough is refused, never replaced by the active one.
        $this->saveAs(self::OTHER_PLAYTHROUGH, 1000);
        $ran = false;
        $refused = Playthrough::withActivePlaythrough(self::PLAYTHROUGH, $admit);
        $this->assertSame(['rejected', 'inactive_playthrough', false], [$refused['outcome'], $refused['reason'], $ran]);

        $other = DriverManager::getConnection($this->connection->getParams());
        $other->executeStatement('SET search_path TO ' . $this->connection->fetchOne('SELECT current_schema()') . ', public');
        $this->connection->executeStatement("SET lock_timeout = '300ms'");
        $other->beginTransaction();
        $other->fetchOne('SELECT 1 FROM core_playthrough WHERE active FOR SHARE');
        $this->assertLockTimeout(fn () => $this->load(1000));
        $other->rollBack();
        $other->close();
    }

    /**
     * A background starts empty and is stored exactly as written, up to 10000 characters of any script.
     */
    public function testBackgroundIsStoredExactlyUpToTheLimit(): void
    {
        $this->save(1000);
        $this->assertSame(
            ['playthrough_id' => self::PLAYTHROUGH, 'background' => '', 'revision' => 0, 'updated_at' => null],
            Playthrough::readBackground(self::PLAYTHROUGH)
        );

        $spaced = "  A Nord smith from Riverwood.\n\tWary of mages.  \n";
        $result = Playthrough::updateBackground(self::PLAYTHROUGH, $spaced, 0);
        $this->assertSame(['accepted', true, $spaced, 1], [$result['outcome'], $result['changed'], $result['background']['background'], $result['background']['revision']]);
        $this->assertNotNull($result['background']['updated_at']);
        $this->assertSame($spaced, Playthrough::readBackground(self::PLAYTHROUGH)['background']);

        // Two, three and four byte characters, counted as one character each.
        $longest = str_repeat('é', 2500) . str_repeat('ж', 2500) . str_repeat('語', 2500) . str_repeat('😀', 2499) . ' ';
        $this->assertSame(10000, mb_strlen($longest, 'UTF-8'));
        $this->assertSame('accepted', Playthrough::updateBackground(self::PLAYTHROUGH, $longest, 1)['outcome']);
        $this->assertSame($longest, Playthrough::readBackground(self::PLAYTHROUGH)['background']);
        $this->assertSame(
            [10000, strlen($longest)],
            array_map('intval', array_values($this->connection->fetchAssociative(
                'SELECT char_length(player_background) AS characters, octet_length(player_background) AS bytes FROM core_playthrough WHERE playthrough_id = :id',
                ['id' => self::PLAYTHROUGH]
            )))
        );

        try {
            Playthrough::updateBackground(self::PLAYTHROUGH, $longest . '😀', 2);
            $this->fail('A background of 10001 characters should be refused.');
        } catch (InvalidArgumentException) {
            $this->assertSame([$longest, 2], array_values(array_intersect_key(
                Playthrough::readBackground(self::PLAYTHROUGH),
                ['background' => true, 'revision' => true]
            )));
        }
    }

    /**
     * Invalid IDs, text and revisions are refused as given, without conversion, and change nothing.
     */
    public function testBackgroundRejectsInvalidInput(): void
    {
        $this->save(1000);
        $invalid = [
            [strtoupper(self::PLAYTHROUGH), 'Text', 0],
            ['{' . self::PLAYTHROUGH . '}', 'Text', 0],
            [str_replace('-', '', self::PLAYTHROUGH), 'Text', 0],
            [self::PLAYTHROUGH . "\n", 'Text', 0],
            [' ' . self::PLAYTHROUGH, 'Text', 0],
            [null, 'Text', 0],
            [self::PLAYTHROUGH, "Bad \xC3\x28 byte", 0],
            [self::PLAYTHROUGH, "Before\0after", 0],
            [self::PLAYTHROUGH, 5, 0],
            [self::PLAYTHROUGH, null, 0],
            [self::PLAYTHROUGH, ['Text'], 0],
            [self::PLAYTHROUGH, 'Text', '0'],
            [self::PLAYTHROUGH, 'Text', -1],
            [self::PLAYTHROUGH, 'Text', 0.0],
            [self::PLAYTHROUGH, 'Text', false],
            [self::PLAYTHROUGH, 'Text', null],
        ];
        foreach ($invalid as [$playthroughId, $background, $revision]) {
            try {
                Playthrough::updateBackground($playthroughId, $background, $revision);
                $this->fail('The edit should have been refused: ' . var_export([$playthroughId, $background, $revision], true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([strtoupper(self::PLAYTHROUGH), self::PLAYTHROUGH . "\n", 42] as $playthroughId) {
            try {
                Playthrough::readBackground($playthroughId);
                $this->fail('The read should have been refused: ' . var_export($playthroughId, true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(['', 0, null], array_values(array_diff_key(Playthrough::readBackground(self::PLAYTHROUGH), ['playthrough_id' => true])));
        $this->assertSame(1, $this->countRows('core_playthrough'));
    }

    /**
     * Under the row lock: unknown ID, then revision, then same text, then the change.
     */
    public function testBackgroundDecisionOrder(): void
    {
        $this->save(1000);
        $missing = '00000000-0000-4000-8000-00000000abcd';
        $this->assertNull(Playthrough::readBackground($missing));
        $this->assertSame(['outcome' => 'rejected', 'reason' => 'not_found'], Playthrough::updateBackground($missing, 'Text', 0));
        $this->assertSame(1, $this->countRows('core_playthrough'));

        $first = Playthrough::updateBackground(self::PLAYTHROUGH, 'A hunter.', 0);
        $this->assertSame(['accepted', true, 1], [$first['outcome'], $first['changed'], $first['background']['revision']]);
        // The same expected revision a second time loses, even with the text that won.
        $stale = Playthrough::updateBackground(self::PLAYTHROUGH, 'A hunter.', 0);
        $this->assertSame(['rejected', 'stale_revision', 'A hunter.', 1], [$stale['outcome'], $stale['reason'], $stale['background']['background'], $stale['background']['revision']]);
        $this->assertSame('rejected', Playthrough::updateBackground(self::PLAYTHROUGH, 'A thief.', 0)['outcome']);

        // The same text at the current revision writes nothing, so its change time stays.
        $this->connection->executeStatement(
            "UPDATE core_playthrough SET background_updated_at = '2001-02-03 04:05:06' WHERE playthrough_id = :id",
            ['id' => self::PLAYTHROUGH]
        );
        $same = Playthrough::updateBackground(self::PLAYTHROUGH, 'A hunter.', 1);
        $this->assertSame(['accepted', false, 1, '2001-02-03T04:05:06Z'], [$same['outcome'], $same['changed'], $same['background']['revision'], $same['background']['updated_at']]);
        $this->assertSame($same['background'], Playthrough::readBackground(self::PLAYTHROUGH));
        // A trailing space is a different text.
        $this->assertTrue(Playthrough::updateBackground(self::PLAYTHROUGH, 'A hunter. ', 1)['changed']);

        // At the largest revision a change is refused instead of overflowing the column.
        $this->connection->executeStatement(
            'UPDATE core_playthrough SET background_revision = :revision WHERE playthrough_id = :id',
            ['revision' => PHP_INT_MAX, 'id' => self::PLAYTHROUGH]
        );
        $this->assertSame('revision_exhausted', Playthrough::updateBackground(self::PLAYTHROUGH, 'Other', PHP_INT_MAX)['reason']);
        $this->assertFalse(Playthrough::updateBackground(self::PLAYTHROUGH, 'A hunter. ', PHP_INT_MAX)['changed']);
        $this->assertSame(['A hunter. ', PHP_INT_MAX], array_values(array_intersect_key(
            Playthrough::readBackground(self::PLAYTHROUGH),
            ['background' => true, 'revision' => true]
        )));
    }

    /**
     * An edit writes only the background columns of its own playthrough, which may be inactive.
     */
    public function testBackgroundEditTouchesNothingElse(): void
    {
        $this->save(1000);
        $this->saveAs(self::OTHER_PLAYTHROUGH, 50);
        $this->connection->executeStatement("UPDATE core_playthrough SET updated_at = '2001-01-01 00:00:00'");
        $rows = $this->playthroughRows();
        $control = $this->connection->fetchAssociative('SELECT * FROM core_timeline_control');

        $result = Playthrough::updateBackground(self::PLAYTHROUGH, 'Inactive edit.', 0);

        $this->assertSame(['accepted', true], [$result['outcome'], $result['changed']]);
        $this->assertSame($rows, $this->playthroughRows());
        $this->assertSame($control, $this->connection->fetchAssociative('SELECT * FROM core_timeline_control'));
        $this->assertSame(self::OTHER_PLAYTHROUGH, Playthrough::findActiveId());
        $this->assertSame('', Playthrough::readBackground(self::OTHER_PLAYTHROUGH)['background']);
    }

    /**
     * Loading an older save and switching playthroughs keep the background; a new playthrough starts blank.
     */
    public function testBackgroundSurvivesOlderLoadsAndSwitches(): void
    {
        $this->save(1000);
        Playthrough::updateBackground(self::PLAYTHROUGH, 'Written after the first save.', 0);
        $this->save(2000);
        $this->load(1000);
        $this->assertSame(['Written after the first save.', 1], $this->background(self::PLAYTHROUGH));

        $this->saveAs(self::OTHER_PLAYTHROUGH, 10);
        $this->assertSame(['', 0], $this->background(self::OTHER_PLAYTHROUGH));
        $this->load(1000);
        $this->assertSame(self::PLAYTHROUGH, Playthrough::findActiveId());
        $this->assertSame(['Written after the first save.', 1], $this->background(self::PLAYTHROUGH));
        $this->assertSame(['', 0], $this->background(self::OTHER_PLAYTHROUGH));
    }

    /**
     * An edit locks its playthrough row but never the control row.
     */
    public function testBackgroundEditLocksOnlyItsRow(): void
    {
        $this->save(1000);
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->executeStatement('SET search_path TO ' . $this->connection->fetchOne('SELECT current_schema()') . ', public');
        $this->connection->executeStatement("SET lock_timeout = '300ms'");

        $other->beginTransaction();
        $other->fetchOne('SELECT control_revision FROM core_timeline_control WHERE control_id = 1 FOR UPDATE');
        $this->assertTrue(Playthrough::updateBackground(self::PLAYTHROUGH, 'While a save holds the control row.', 0)['changed']);
        $other->rollBack();

        $other->beginTransaction();
        $other->fetchOne('SELECT 1 FROM core_playthrough WHERE playthrough_id = :id FOR NO KEY UPDATE', ['id' => self::PLAYTHROUGH]);
        $this->assertLockTimeout(fn () => Playthrough::updateBackground(self::PLAYTHROUGH, 'Waits for the row.', 1));
        $other->rollBack();
        $other->close();

        $this->assertSame(['While a save holds the control row.', 1], $this->background(self::PLAYTHROUGH));
    }

    /**
     * Registers an NPC with a reference derived from its name, created at the given game time.
     */
    private function addNpc(string $name, ?int $createdGamets): int
    {
        $registration = Npc::registerActor($createdGamets ?? 0, $name, 'skyrim.esm', $this->refId($name), null, null, null, null, null);
        if ($createdGamets === null) {
            $this->connection->executeStatement('UPDATE core_npc SET created_gamets = NULL WHERE character_id = :id', ['id' => $registration['character_id']]);
        }

        return $registration['character_id'];
    }

    /**
     * Registers the runtime actor FF000D21 under a name, and returns its NPC.
     */
    private function addRuntimeNpc(string $name, int $gamets): int
    {
        return Npc::registerRuntimeActor($gamets, $name, 'FF000D21', null, null, null, null, null, null, null)['character_id'];
    }

    /**
     * Returns the NPC that FF000D21 currently resolves to, or null.
     */
    private function resolveRuntime(): ?int
    {
        $stableId = RuntimeReferenceResolver::createDefault()->resolve('actor', 'FF000D21')->stableId;

        return $stableId === null ? null : (int) $stableId;
    }

    /**
     * Returns a stable fake local FormID for an NPC name.
     */
    private function refId(string $name): string
    {
        return strtoupper(substr(md5($name), 0, 8));
    }

    /**
     * Sends a save signal for the test playthrough.
     *
     * @return array<string, mixed>
     */
    private function save(int $gamets): array
    {
        return $this->manager->recordSave(SaveSignal::fromArray(
            ['type' => 'save.created', 'playthrough_id' => self::PLAYTHROUGH, 'gamets' => $gamets],
            SaveSignal::SAVE_CREATED
        ));
    }

    /**
     * Sends a legacy save signal for another playthrough, which makes it the active one.
     */
    private function saveAs(string $playthroughId, int $gamets): void
    {
        $this->manager->recordSave(SaveSignal::fromArray(
            ['type' => 'save.created', 'playthrough_id' => $playthroughId, 'gamets' => $gamets],
            SaveSignal::SAVE_CREATED
        ));
    }

    /**
     * Returns a playthrough's background text and revision.
     *
     * @return array{0: string, 1: int}
     */
    private function background(string $playthroughId): array
    {
        $background = Playthrough::readBackground($playthroughId);

        return [$background['background'], $background['revision']];
    }

    /**
     * Returns every playthrough column except the background ones, for all playthroughs.
     *
     * @return array<int, array<string, mixed>>
     */
    private function playthroughRows(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT playthrough_id, active, last_saved_gamets, last_loaded_gamets, created_at, updated_at '
            . 'FROM core_playthrough ORDER BY playthrough_id'
        );
    }

    /**
     * Sends a load signal for the test playthrough.
     *
     * @return array<string, mixed>
     */
    private function load(int $gamets): array
    {
        return $this->manager->restoreLoad(SaveSignal::fromArray(
            ['type' => 'save.loaded', 'playthrough_id' => self::PLAYTHROUGH, 'gamets' => $gamets],
            SaveSignal::SAVE_LOADED
        ));
    }

    /**
     * Returns the control values a background worker captures now.
     *
     * @return array<string, mixed>
     */
    private function control(): array
    {
        return Playthrough::captureWorkerControl();
    }

    /**
     * Returns the hash of an NPC's copy at one save point, or false when there is none.
     */
    private function historyHash(int $characterId, int $gamets): string|false
    {
        return $this->connection->fetchOne(
            'SELECT state_hash FROM core_npc_runtime_history WHERE character_id = :id AND saved_gamets = :gamets',
            ['id' => $characterId, 'gamets' => $gamets]
        );
    }

    /**
     * Asserts that the call waited for a lock held by another session and gave up.
     */
    private function assertLockTimeout(callable $call): void
    {
        try {
            $call();
            $this->fail('The call should have waited for a lock held by another session.');
        } catch (DriverException $exception) {
            $this->assertSame('55P03', $exception->getSQLState());
        }
    }

    /**
     * Returns a random lowercase version 4 UUID.
     */
    private function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return sprintf(
            '%s-%s-4%s-a%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            substr($hex, 17, 3),
            substr($hex, 20, 12)
        );
    }

    /**
     * Changes the generated biography a save copies. The authored personality column is left as it is.
     */
    private function setPersonality(int $characterId, string $personality): void
    {
        $this->connection->executeStatement(
            "UPDATE core_npc SET extended_data = jsonb_set("
            . "COALESCE(CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data END, '{}'::jsonb), "
            . "'{dynamic_biography}', jsonb_build_object('text', CAST(:text AS text)), true) WHERE character_id = :id",
            ['text' => $personality, 'id' => $characterId]
        );
    }

    /**
     * Gives an NPC authored data, an activation and a middle-term summary, as an NPC from a discarded future has.
     */
    private function giveFutureState(int $characterId): void
    {
        $this->connection->executeStatement(
            "UPDATE core_npc SET personality = 'Authored', "
            . "metadata = COALESCE(CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata END, '{}'::jsonb) "
            . "|| '{\"active\": true, \"activation_reason\": \"future\"}'::jsonb, "
            . "extended_data = COALESCE(CASE WHEN jsonb_typeof(extended_data) = 'object' THEN extended_data END, '{}'::jsonb) "
            . "|| '{\"middle_term_memory\": {\"1400\": \"future summary\"}, \"kept\": 1}'::jsonb WHERE character_id = :id",
            ['id' => $characterId]
        );
    }

    /**
     * Asserts that a retained NPC kept its authored data but lost its activation and middle-term summary.
     */
    private function assertRetainedInactive(int $characterId): void
    {
        $row = $this->connection->fetchAssociative(
            "SELECT personality, metadata->'active' AS active, jsonb_exists(metadata, 'activation_reason') AS reason, "
            . "jsonb_exists(extended_data, 'middle_term_memory') AS summary, extended_data->>'kept' AS kept FROM core_npc WHERE character_id = :id",
            ['id' => $characterId]
        );
        $this->assertNotFalse($row, 'the NPC is retained');
        $this->assertSame(['Authored', 'false', false, false, '1'], [$row['personality'], $row['active'], $row['reason'], $row['summary'], $row['kept']]);
    }

    /**
     * Asserts that FF000D21 still belongs to the newer runtime NPC after a load, with its description and previous owner intact.
     */
    private function assertRuntimeLinkKept(int $owner, int $previousOwner): void
    {
        $this->assertSame($owner, $this->resolveRuntime());
        $link = NpcActor::find(NpcActor::RUNTIME_PLUGIN, 'FF000D21');
        $this->assertSame(
            [$owner, 'Jon Snow [Hunter]', $previousOwner, 'Buck Rogers [Bandit]'],
            [$link?->getCharacterId(), $link?->getName(), $link?->getReplacedCharacterId(), $link?->getReplacedName()]
        );
    }

    /**
     * Reads created_gamets from the table, ignoring any NPC object loaded earlier.
     */
    private function createdGamets(int $characterId): ?string
    {
        $value = $this->connection->fetchOne('SELECT created_gamets FROM core_npc WHERE character_id = :id', ['id' => $characterId]);

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Reads the generated biography text a save copies, or null when the NPC has none.
     */
    private function personality(int $characterId): ?string
    {
        $value = $this->connection->fetchOne(
            "SELECT extended_data->'dynamic_biography'->>'text' FROM core_npc WHERE character_id = :id",
            ['id' => $characterId]
        );

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Returns a queued message's status as stored.
     */
    private function messageStatus(int $id): MessageStatus
    {
        return MessageStatus::from((string) $this->connection->fetchOne('SELECT status FROM core_message_queue WHERE id = :id', ['id' => $id]));
    }

    /**
     * Records an equipment change of the test playthrough at a game time, with its physical observation, and returns the event id.
     */
    private function recordEquip(int $gamets): int
    {
        return (int) ContextManager::createDefault()->record(ContextEventInput::fromArray([
            'playthrough_id' => self::PLAYTHROUGH,
            'event_type' => 'npc.action',
            'gamets' => $gamets,
            'gametm' => 0,
            'characters_present' => [['rid' => '00000014', 'role' => 'actor']],
            'payload' => ['action' => 'equipment_changed', 'items' => [['name' => 'Steel Sword', 'equipped' => true]]],
        ]))->getId();
    }

    /**
     * Returns the number of rows in a table.
     */
    private function countRows(string $table): int
    {
        return (int) $this->connection->fetchOne("SELECT COUNT(*) FROM {$table}");
    }
}
