<?php

/**
 * Tests the per-NPC individual memory bank against PostgreSQL and a scripted summary model.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Core\DbManager\Dao\MemoryDAO;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\MemoryManager\DialogueIntent;
use Chim\Managers\MemoryManager\MemoryManager;
use Chim\Managers\MemoryManager\MemoryRecallQuery;
use Chim\Tests\Workers\Support\FakeMiniMe;
use Chim\Tests\Workers\Support\FakeTextCompletion;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\IndividualMemory\IndividualMemoryWorker;
use Chim\Workers\MemoryEmbedding\MemoryEmbeddingWorker;
use Chim\Workers\MiddleTerm\MiddleTermMemoryWorker;
use Chim\Workers\TextCompletion;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class IndividualMemoryBankTest extends TestCase
{
    private const ANSWER = '{"memories":[{"summary":"Lydia kept her own account.","tags":["hall"],"emotion":"calm","significance":{"personal":2,"consequences":1,"emotion":1,"relationship":0,"novelty":1},"type":"experience"}]}';
    private const OTHER_PLAYTHROUGH = '11111111-2222-4333-8444-555555555555';

    private ?WorkerDatabase $database = null;
    private int $lydia;
    private int $faendal;

    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $profile = $this->database->addProfile(7, true);
        $this->lydia = $this->database->addNpc('Lydia', $profile);
        $this->faendal = $this->database->addNpc('Faendal', $profile);
        $this->database->connection->executeStatement(
            "UPDATE core_profiles SET metadata = '{\"settings\":{\"individual_memory_enabled\":true}}'::jsonb WHERE id = :id",
            ['id' => $profile]
        );
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(COALESCE(metadata, '{}'::jsonb), '{settings,individual_memory_enabled}', 'true'::jsonb) "
            . 'WHERE character_id IN (:lydia, :faendal)',
            ['lydia' => $this->lydia, 'faendal' => $this->faendal]
        );
    }

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * The bank is off until this NPC's extended_data says so, and a profile or metadata copy does not turn it on.
     */
    public function testFlagIsNpcOwnedAndDefaultsOff(): void
    {
        $this->assertFalse(Npc::individualMemoryEnabled($this->lydia));
        $this->assertSame(0, (new IndividualMemoryWorker(FakeTextCompletion::always(self::ANSWER)))->pendingUnits());

        $this->database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = '{\"individual_memory_enabled\":0,\"middle_term_memory\":{\"1\":\"keep\"}}'::jsonb "
            . 'WHERE character_id = :id',
            ['id' => $this->lydia]
        );
        $this->assertFalse(Npc::individualMemoryEnabled($this->lydia));

        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $this->assertTrue(Npc::individualMemoryEnabled($this->lydia));
        $this->assertFalse(Npc::individualMemoryEnabled($this->faendal));
        $stored = json_decode((string) $this->database->connection->fetchOne(
            'SELECT extended_data FROM core_npc WHERE character_id = :id',
            ['id' => $this->lydia]
        ), true);
        $this->assertSame(1, $stored['individual_memory_enabled']);
        $this->assertSame(['1' => 'keep'], $stored['middle_term_memory']);

        Npc::setIndividualMemoryEnabled($this->lydia, false);
        $this->assertFalse(Npc::individualMemoryEnabled($this->lydia));
        $cleared = json_decode((string) $this->database->connection->fetchOne(
            'SELECT extended_data FROM core_npc WHERE character_id = :id',
            ['id' => $this->lydia]
        ), true);
        $this->assertArrayNotHasKey('individual_memory_enabled', $cleared);
        $this->assertSame(['1' => 'keep'], $cleared['middle_term_memory']);
    }

    /**
     * A batch uses only events the NPC can see, ignores source outside the closed windows, and does not run twice.
     */
    public function testVisibleRawInputFrozenCutoffReplayAndTwoNpcs(): void
    {
        $this->windowWithSecret();
        $this->plainWindow(2000, 'Second hall report');
        $this->plainWindow(3000, 'Third hall report');
        $this->database->connection->executeStatement(
            'UPDATE core_context_event SET location_id = CASE WHEN gamets < 1100 THEN 11 ELSE 12 END'
        );
        $this->database->addLine(900000, $this->lydia, 'CUTOFF WORD after the closed windows', [$this->faendal]);
        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET core = 'Housecarl', npc_static_bio = 'Sworn to the Dragonborn', personality = 'Loyal', "
            . "speechstyle = 'Formal', goals = '[{\"text\":\"Guard the hall\"}]'::jsonb WHERE character_id = :id",
            ['id' => $this->lydia]
        );
        $completion = FakeTextCompletion::always(self::ANSWER);

        $report = (new IndividualMemoryWorker($completion))->run(new WorkerLimits(10));

        $this->assertSame(1, $report->unitsDone);
        $this->assertSame(1, $completion->calls === [] ? 0 : count($completion->calls));
        $prompt = $completion->promptText(0);
        $this->assertStringContainsString('direct stakes', $prompt);
        $this->assertStringContainsString('PUBLIC HALL', $prompt);
        $this->assertStringContainsString('Housecarl', $prompt);
        $this->assertStringContainsString('Guard the hall', $prompt);
        $this->assertStringNotContainsString('HIDDEN VAULT', $prompt);
        $this->assertStringNotContainsString('SHARED PACKED SUMMARY', $prompt);
        $this->assertStringNotContainsString('CUTOFF WORD', $prompt);
        $row = $this->database->connection->fetchAssociative(
            "SELECT source_type, owner_character_id, playthrough_id, text, importance, location_id FROM core_memory WHERE source_type = 'individual'"
        );
        $this->assertSame('individual', $row['source_type']);
        $this->assertSame($this->lydia, (int) $row['owner_character_id']);
        $this->assertSame(WorkerDatabase::PLAYTHROUGH, $row['playthrough_id']);
        $this->assertSame('Lydia kept her own account.', $row['text']);
        $this->assertSame(0.11, (float) $row['importance']);
        $this->assertNull($row['location_id']);

        $again = FakeTextCompletion::always(self::ANSWER);
        $this->assertSame(0, (new IndividualMemoryWorker($again))->run(new WorkerLimits(10))->unitsDone);
        $this->assertSame([], $again->calls);
        $this->assertSame(1, $this->database->count('core_memory', "source_type = 'individual'"));

        Npc::setIndividualMemoryEnabled($this->faendal, true);
        $faendal = FakeTextCompletion::always(
            '{"memories":[{"summary":"Faendal saw the hidden vault.","tags":["vault"],"emotion":"curious","importance":0.5,"type":"discovery"}]}'
        );
        $this->assertSame(1, (new IndividualMemoryWorker($faendal))->run(new WorkerLimits(10))->unitsDone);
        $this->assertStringContainsString('HIDDEN VAULT', $faendal->promptText(0));
        $this->assertSame(2, $this->database->count('core_memory', "source_type = 'individual'"));
        $this->assertSame(1, $this->database->count(
            'core_memory',
            "source_type = 'individual' AND owner_character_id = :owner AND playthrough_id = :playthrough",
            ['owner' => $this->faendal, 'playthrough' => WorkerDatabase::PLAYTHROUGH]
        ));
    }

    /**
     * Three windows make one batch, a run stops at three batches, and a load drops only the future batch.
     */
    public function testBatchingCursorAndSaveRewind(): void
    {
        for ($index = 1; $index <= 12; $index++) {
            $this->plainWindow($index * 1000, "Window {$index} raw line");
        }
        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $completion = new FakeTextCompletion(static fn (int $call): string => '{"memories":[{"summary":"Batch ' . $call
            . '","tags":[],"emotion":"calm","importance":0.5,"type":"experience"}]}');

        $report = (new IndividualMemoryWorker($completion))->run(new WorkerLimits(10));

        $this->assertSame(3, $report->unitsDone);
        $this->assertCount(3, $completion->calls);
        $this->assertStringContainsString('Window 1 raw line', $completion->promptText(0));
        $this->assertStringNotContainsString('Window 12 raw line', $completion->promptText(0));
        $this->assertStringContainsString('Window 7 raw line', $completion->promptText(2));
        $this->assertStringContainsString('Batch 1', $completion->promptText(2));
        $this->assertStringContainsString('Batch 2', $completion->promptText(2));
        $this->assertStringNotContainsString('Window 10 raw line', $completion->promptText(2));
        $this->assertSame(3, $this->database->count('core_memory', "source_type = 'individual'"));

        $this->database->load(9000);
        $this->assertSame(3, $this->database->count('core_memory', "source_type = 'individual' AND gamets <= 9000"));
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual' AND gamets > 9000"));
        for ($index = 10; $index <= 12; $index++) {
            $this->plainWindow(9000 + $index, "Rewound window {$index}");
        }
        $after = FakeTextCompletion::always(self::ANSWER);
        $this->assertSame(1, (new IndividualMemoryWorker($after))->run(new WorkerLimits(10))->unitsDone);
        $this->assertStringContainsString('Rewound window 10', $after->promptText(0));
        $this->assertStringNotContainsString('Window 1 raw line', $after->promptText(0));
        $this->assertSame(4, $this->database->count('core_memory', "source_type = 'individual'"));
        $this->assertSame(1, $this->database->count('core_memory', "source_type = 'individual' AND text = 'Batch 1'"));
    }

    /**
     * A summary is dropped when the flag, the NPC's name, the connector, or the captured events change before it is stored.
     */
    public function testDisableIdentityConnectorAndSourceRacesStoreNothing(): void
    {
        $first = $this->database->addLine(1000, $this->lydia, 'Race one', [$this->faendal]);
        $last = $this->database->addLine(1800, $this->lydia, 'Race one end', [$this->faendal]);
        $this->remember('context', 'Shared race window', [$this->lydia, $this->faendal], null, 1800, 'race-span', $first, $last);
        $this->plainWindow(2000, 'Race two');
        $this->plainWindow(3000, 'Race three');
        Npc::setIndividualMemoryEnabled($this->lydia, true);

        $disable = new FakeTextCompletion(function (int $call): string {
            Npc::setIndividualMemoryEnabled($this->lydia, false);

            return self::ANSWER;
        });
        $this->assertSame(0, (new IndividualMemoryWorker($disable))->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual'"));

        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $rename = new FakeTextCompletion(function (int $call): string {
            $this->database->connection->executeStatement(
                "UPDATE core_npc SET canonical_name = 'Lydia of Whiterun' WHERE character_id = :id",
                ['id' => $this->lydia]
            );

            return self::ANSWER;
        });
        $this->assertSame(0, (new IndividualMemoryWorker($rename))->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual'"));
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET canonical_name = 'Lydia' WHERE character_id = :id",
            ['id' => $this->lydia]
        );

        $connector = new FakeTextCompletion(function (int $call): string {
            $this->database->connection->executeStatement(
                "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES "
                . "('memory.summary.llm_connector_id', '2'::jsonb, NOW())"
            );

            return self::ANSWER;
        });
        $this->assertSame(0, (new IndividualMemoryWorker($connector))->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual'"));
        $this->database->connection->executeStatement(
            "DELETE FROM core_config_setting WHERE config_key = 'memory.summary.llm_connector_id'"
        );

        $source = new FakeTextCompletion(function (int $call): string {
            $this->database->addLine(1500, $this->lydia, 'INSERTED DURING SUMMARY', [$this->faendal]);

            return self::ANSWER;
        });
        $this->assertSame(0, (new IndividualMemoryWorker($source))->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual'"));

        $load = new FakeTextCompletion(function (int $call): string {
            $this->database->load(0);

            return self::ANSWER;
        });
        $this->assertSame(0, (new IndividualMemoryWorker($load))->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual'"));
    }

    /**
     * Off keeps shared context summaries. On replaces them in search, carried recall, compact scene and middle term.
     */
    public function testReadersReplaceContextSummariesWithoutWideningOtherMemories(): void
    {

        $sharedEvent = $this->database->addLine(1000, $this->lydia, 'We spoke in the hall', [$this->faendal]);
        $shared = $this->remember(
            'context',
            'Lydia and the player fought a dragon at Western Watchtower',
            [$this->lydia],
            null,
            1000,
            'shared-dragon',
            $sharedEvent,
            $sharedEvent
        );
        $bank = $this->remember('individual', 'Lydia kept a sweetroll in the hall', [$this->lydia], $this->lydia, 2000, 'bank-sweetroll');
        $letter = $this->remember('bgl_letter', 'Lydia received the onion letter from the jarl', [$this->lydia], null, 2100, 'letter-lydia');
        $foreignLetter = $this->remember('bgl_letter', 'Faendal hid the crimson turnip in the cellar', [$this->faendal], null, 2200, 'letter-faendal');
        $diary = $this->remember('npc_diary', 'Faendal wrote a private diary about his bees', [$this->faendal], $this->faendal, 2300, 'diary-faendal');
        $other = $this->remember(
            'individual',
            'Lydia remembers the other playthrough barley field',
            [$this->lydia],
            $this->lydia,
            2400,
            'other-playthrough',
            null,
            null,
            self::OTHER_PLAYTHROUGH
        );
        $memories = new MemoryManager(null, false);
        $this->assertSame(['Lydia and the player fought a dragon at Western Watchtower'], $this->texts($memories, 'Do you remember the dragon at the watchtower?'));
        $this->assertSame([], $this->texts($memories, 'Do you remember the sweetroll in the hall?'));
        $this->assertNotEmpty($this->texts($memories, 'Do you remember the onion letter from the jarl?'));
        $this->assertSame([], $this->texts($memories, 'Do you remember the crimson turnip in the cellar?'));
        $this->assertSame([], $this->texts($memories, 'Do you remember the private diary about his bees?'));

        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $this->assertSame([], $this->texts(new MemoryManager(null, false), 'Do you remember the dragon at the watchtower?'));
        $this->assertSame(['Lydia kept a sweetroll in the hall'], $this->texts(new MemoryManager(null, false), 'Do you remember the sweetroll in the hall?'));
        $this->assertNotEmpty($this->texts(new MemoryManager(null, false), 'Do you remember the onion letter from the jarl?'));
        $this->assertSame([], $this->texts(new MemoryManager(null, false), 'Do you remember the crimson turnip in the cellar?'));
        $this->assertSame([], $this->texts(new MemoryManager(null, false), 'Do you remember the private diary about his bees?'));
        $this->assertSame([], $this->texts(new MemoryManager(null, false), 'Do you remember the other playthrough barley field?'));
        $otherFound = (new MemoryManager(null, false))->memoriesFor(
            $this->lydia,
            5000,
            new MemoryRecallQuery(self::OTHER_PLAYTHROUGH, 5000, 0, 'Do you remember the other playthrough barley field?', new DialogueIntent(), 5000)
        );
        $this->assertSame(['Lydia remembers the other playthrough barley field'], array_column($otherFound, 'text'));

        Memory::saveEmbedding($shared, 384, FakeMiniMe::vector('dragon at the watchtower'), Memory::EMBEDDING_MODEL);
        Memory::saveEmbedding($bank, 384, FakeMiniMe::vector('sweetroll in the hall'), Memory::EMBEDDING_MODEL);
        $vector = new MemoryManager(new FakeMiniMe());
        $dragon = $vector->scoreCandidates(WorkerDatabase::PLAYTHROUGH, $this->lydia, 5000, 'dragon', FakeMiniMe::vector('dragon'));
        $this->assertNotContains($shared, array_column($dragon, 'id'));
        $sweet = $vector->scoreCandidates(WorkerDatabase::PLAYTHROUGH, $this->lydia, 5000, 'sweetroll', FakeMiniMe::vector('sweetroll'));
        $this->assertContains($bank, array_column($sweet, 'id'));

        $this->carry($shared, 'SHARED CARRY', 3000);
        $quiet = new MemoryManager(null, false);
        $this->assertSame([], $quiet->memoriesFor($this->lydia, 3100, $this->query('Let us walk', new DialogueIntent(false), 3100)));
        Npc::setIndividualMemoryEnabled($this->lydia, false);
        $this->assertSame(['SHARED CARRY'], array_column(
            (new MemoryManager(null, false))->memoriesFor($this->lydia, 3100, $this->query('Let us walk', new DialogueIntent(false), 3100)),
            'text'
        ));
        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $this->database->connection->executeStatement("DELETE FROM core_context_event WHERE event_type = 'memory.recall'");
        $this->carry($bank, 'BANK CARRY', 3200);
        $this->assertSame(['BANK CARRY'], array_column(
            (new MemoryManager(null, false))->memoriesFor($this->lydia, 3300, $this->query('Let us walk', new DialogueIntent(false), 3300)),
            'text'
        ));
        Npc::setIndividualMemoryEnabled($this->lydia, false);
        $this->assertSame([], (new MemoryManager(null, false))->memoriesFor(
            $this->lydia,
            3300,
            $this->query('Let us walk', new DialogueIntent(false), 3300)
        ));
        $this->assertSame(['Lydia and the player fought a dragon at Western Watchtower'], $this->texts(
            new MemoryManager(null, false),
            'Do you remember the dragon at the watchtower?'
        ));

        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $sceneOn = MemoryDAO::findCompactSceneHistory(
            WorkerDatabase::PLAYTHROUGH,
            $this->lydia,
            5000,
            -1,
            ['dialogue'],
            [''],
            [''],
            [],
            []
        );
        $this->assertContains('Lydia kept a sweetroll in the hall', $sceneOn);
        $this->assertNotContains('Lydia and the player fought a dragon at Western Watchtower', $sceneOn);
        Npc::setIndividualMemoryEnabled($this->lydia, false);
        $sceneOff = MemoryDAO::findCompactSceneHistory(
            WorkerDatabase::PLAYTHROUGH,
            $this->lydia,
            5000,
            -1,
            ['dialogue'],
            [''],
            [''],
            [],
            []
        );
        $this->assertContains('Lydia and the player fought a dragon at Western Watchtower', $sceneOff);
        $this->assertNotContains('Lydia kept a sweetroll in the hall', $sceneOff);

        $this->assertNotSame($other, 0);
        $this->assertNotSame($letter, 0);
        $this->assertNotSame($foreignLetter, 0);
        $this->assertNotSame($diary, 0);
    }

    /**
     * Middle term reads the bank instead of shared context summaries only while the NPC's own flag is on.
     */
    public function testMiddleTermUsesTheBankWithoutFollowingItsOwnSwitch(): void
    {
        Npc::setIndividualMemoryEnabled($this->lydia, true);
        for ($index = 0; $index < 5; $index++) {
            $this->remember('individual', "Bank note {$index} for Lydia", [$this->lydia], $this->lydia, 1000 + $index, "bank-{$index}");
            $this->remember('context', "Shared note {$index} for Lydia", [$this->lydia], null, 2000 + $index, "shared-{$index}");
            $this->remember('individual', "Bank note {$index} for Faendal", [$this->faendal], $this->faendal, 1000 + $index, "faendal-bank-{$index}");
            $this->remember('context', "Shared note {$index} for Faendal", [$this->faendal], null, 2000 + $index, "faendal-shared-{$index}");
        }
        $on = FakeTextCompletion::always('Lydia bank digest');
        $this->assertSame(1, (new MiddleTermMemoryWorker(new ConfigManager(), $on))->run(new WorkerLimits(1))->unitsDone);
        $this->assertStringContainsString('Bank note 0 for Lydia', $on->promptText(0));
        $this->assertStringNotContainsString('Shared note', $on->promptText(0));

        $off = FakeTextCompletion::always('Faendal shared digest');
        $this->assertSame(1, (new MiddleTermMemoryWorker(new ConfigManager(), $off))->run(new WorkerLimits(1))->unitsDone);
        $this->assertStringContainsString('Shared note 0 for Faendal', $off->promptText(0));
        $this->assertStringNotContainsString('Bank note', $off->promptText(0));
    }

    /**
     * The existing embedding worker indexes a bank row without a separate writer.
     */
    public function testEmbeddingWorkerIndexesTheBankRow(): void
    {

        $this->plainWindow(1000, 'Embed one');
        $this->plainWindow(2000, 'Embed two');
        $this->plainWindow(3000, 'Embed three');
        Npc::setIndividualMemoryEnabled($this->lydia, true);
        (new IndividualMemoryWorker(FakeTextCompletion::always(self::ANSWER)))->run(new WorkerLimits(5));
        (new ConfigManager())->set(ConfigManager::MINIME_URL, 'http://127.0.0.1:9');
        (new ConfigManager())->set(ConfigManager::MINIME_ENABLED, true);
        $miniMe = new FakeMiniMe();

        $this->assertGreaterThan(0, (new MemoryEmbeddingWorker($miniMe))->run(new WorkerLimits(5))->unitsDone);
        // The bank row is embedded from its text, followed by its tags.
        $this->assertContains('Lydia kept her own account.', array_map(static fn (string $input): string => explode("\n", $input)[0], $miniMe->embedded));
        $this->assertSame(1, $this->database->count('core_memory', "source_type = 'individual' AND embedding_model = 'minime-384'"));
    }

    /**
     * A failed batch records its source key and makes no new paid call until that wait has passed.
     */
    public function testFailedBatchWaitsOnItsWorkerUnitKey(): void
    {
        $this->plainWindow(1000, 'Wait one');
        $this->plainWindow(2000, 'Wait two');
        $this->plainWindow(3000, 'Wait three');
        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $failing = FakeTextCompletion::failing();

        $report = (new IndividualMemoryWorker($failing))->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsFailed);
        $this->assertSame(WorkerReport::IDLE, $report->status());
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual'"));
        $this->assertCount(1, $failing->calls);
        $this->assertSame(1, $this->database->count(
            'core_worker_unit',
            "worker = 'memory-individual' AND retry_after > NOW()"
        ));
        $unitKey = $this->database->connection->fetchOne(
            "SELECT unit_key FROM core_worker_unit WHERE worker = 'memory-individual'"
        );
        $this->assertStringStartsWith($this->lydia . ':', (string) $unitKey);

        $blocked = FakeTextCompletion::always(self::ANSWER);
        $again = (new IndividualMemoryWorker($blocked))->run(new WorkerLimits(5));
        $this->assertSame([], $blocked->calls);
        $this->assertSame(0, $again->unitsDone);
        $this->assertSame(WorkerReport::IDLE, $again->status());

        $this->database->connection->executeStatement(
            "UPDATE core_worker_unit SET retry_after = NOW() - INTERVAL '1 second' WHERE worker = 'memory-individual'"
        );
        $released = FakeTextCompletion::always(self::ANSWER);
        $this->assertSame(1, (new IndividualMemoryWorker($released))->run(new WorkerLimits(5))->unitsDone);
        $this->assertCount(1, $released->calls);
        $this->assertSame(0, $this->database->count('core_worker_unit', "worker = 'memory-individual'"));
    }

    /**
     * The paid call uses the connector read at capture, checked again immediately before the call.
     */
    public function testPaidCallUsesTheConnectorCheckedAtCaptureAndBeforeTheCall(): void
    {
        $this->plainWindow(1000, 'Connector one');
        $this->plainWindow(2000, 'Connector two');
        $this->plainWindow(3000, 'Connector three');
        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $this->database->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES "
            . "('memory.summary.llm_connector_id', '4'::jsonb, NOW())"
        );
        $used = [];
        $paid = FakeTextCompletion::always(self::ANSWER);
        $stored = new IndividualMemoryWorker(completionFor: function (int $connectorId) use (&$used, $paid): TextCompletion {
            $used[] = $connectorId;

            return $paid;
        });

        $this->assertSame(1, $stored->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame([4], $used);
        $this->assertCount(1, $paid->calls);
        $this->assertSame(1, $this->database->count('core_memory', "source_type = 'individual'"));

        $this->database->connection->executeStatement("DELETE FROM core_memory WHERE source_type = 'individual'");
        $reads = 0;
        $rejected = [];
        $skipped = new IndividualMemoryWorker(
            completionFor: function (int $connectorId) use (&$rejected): TextCompletion {
                $rejected[] = $connectorId;

                return FakeTextCompletion::always(self::ANSWER);
            },
            summaryConnectorId: function () use (&$reads): ?int {
                $reads++;

                return $reads === 1 ? 4 : 9;
            },
        );

        $this->assertSame(0, $skipped->run(new WorkerLimits(5))->unitsDone);
        $this->assertSame([], $rejected);
        $this->assertSame(2, $reads);
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'individual'"));
    }

    /**
     * With the bank off, a carried payload is shown as before, including one this NPC is not listed on.
     * A bank row stays out. With the bank on, shared summaries drop out and a letter still needs its audience.
     */
    public function testFlagOffCarriedRecallKeepsAnUnlistedMemory(): void
    {
        $shared = $this->remember('context', 'Faendal alone saw the ridge', [$this->faendal], null, 1000, 'unlisted-context');
        $letter = $this->remember('bgl_letter', 'Faendal kept the sealed letter', [$this->faendal], null, 1100, 'unlisted-letter');
        $diary = $this->remember('npc_diary', 'Faendal wrote the sealed diary', [$this->faendal], $this->faendal, 1200, 'unlisted-diary');
        $owned = $this->remember('bgl_letter', 'Lydia received her own letter', [$this->lydia], null, 1250, 'owned-letter');
        $bank = $this->remember('individual', 'Lydia bank row while the switch is off', [$this->lydia], $this->lydia, 1300, 'off-bank');
        $playthrough = WorkerDatabase::PLAYTHROUGH;
        $this->assertTrue(Memory::allowsCarriedRecall($playthrough, $this->lydia, $shared));
        $this->assertTrue(Memory::allowsCarriedRecall($playthrough, $this->lydia, $letter));
        $this->assertTrue(Memory::allowsCarriedRecall($playthrough, $this->lydia, $diary));
        $this->assertTrue(Memory::allowsCarriedRecall($playthrough, $this->lydia, $owned));
        $this->assertFalse(Memory::allowsCarriedRecall($playthrough, $this->lydia, $bank));

        $quiet = new DialogueIntent(false);
        $this->carry($shared, 'UNLISTED SHARED', 3000);
        $this->assertSame(['UNLISTED SHARED'], array_column(
            (new MemoryManager(null, false))->memoriesFor($this->lydia, 3100, $this->query('Let us walk', $quiet, 3100)),
            'text'
        ));

        Npc::setIndividualMemoryEnabled($this->lydia, true);
        $this->assertFalse(Memory::allowsCarriedRecall($playthrough, $this->lydia, $shared));
        $this->assertFalse(Memory::allowsCarriedRecall($playthrough, $this->lydia, $letter));
        $this->assertFalse(Memory::allowsCarriedRecall($playthrough, $this->lydia, $diary));
        $this->assertTrue(Memory::allowsCarriedRecall($playthrough, $this->lydia, $owned));
        $this->assertTrue(Memory::allowsCarriedRecall($playthrough, $this->lydia, $bank));
        $this->assertSame([], (new MemoryManager(null, false))->memoriesFor(
            $this->lydia,
            3100,
            $this->query('Let us walk', $quiet, 3100)
        ));
        $this->database->connection->executeStatement("DELETE FROM core_context_event WHERE event_type = 'memory.recall'");
        $this->carry($owned, 'OWNED LETTER CARRY', 3200);
        $this->assertSame(['OWNED LETTER CARRY'], array_column(
            (new MemoryManager(null, false))->memoriesFor($this->lydia, 3300, $this->query('Let us walk', $quiet, 3300)),
            'text'
        ));
    }

    /**
     * @return list<string>
     */
    private function texts(MemoryManager $memories, string $line): array
    {
        return array_column($memories->memoriesFor($this->lydia, 8000, $this->query($line)), 'text');
    }

    private function query(string $text, ?DialogueIntent $intent = null, int $gamets = 8000): MemoryRecallQuery
    {
        return new MemoryRecallQuery(WorkerDatabase::PLAYTHROUGH, $gamets, 0, $text, $intent ?? new DialogueIntent(), $gamets);
    }

    private function carry(int $memoryId, string $text, int $gamets): void
    {
        ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH,
            'memory.recall',
            $gamets,
            0,
            null,
            [['character_id' => $this->lydia, 'role' => 'recaller']],
            null,
            [],
            ['memory_id' => $memoryId, 'text' => $text, 'memory_gamets' => $gamets],
            [],
            null,
            null,
            new DateTimeImmutable()
        );
    }

    private function windowWithSecret(): void
    {
        $first = $this->database->addLine(1000, $this->lydia, 'PUBLIC HALL');
        $this->database->addLine(1050, $this->faendal, 'HIDDEN VAULT');
        $last = $this->database->addLine(1100, $this->lydia, 'PUBLIC GATE', [$this->faendal]);
        $this->remember('context', 'SHARED PACKED SUMMARY', [$this->lydia, $this->faendal], null, 1100, 'secret-window', $first, $last);
    }

    private function plainWindow(int $gamets, string $text): int
    {
        $id = $this->database->addLine($gamets, $this->lydia, $text, [$this->faendal]);
        $this->remember('context', 'Shared summary of ' . $text, [$this->lydia, $this->faendal], null, $gamets, 'w' . $gamets, $id, $id);

        return $id;
    }

    /**
     * @param list<int> $characters
     */
    private function remember(
        string $source,
        string $text,
        array $characters,
        ?int $owner,
        int $gamets,
        string $key,
        ?int $from = null,
        ?int $to = null,
        ?string $playthrough = null
    ): int {
        $this->database->connection->insert('core_memory', [
            'playthrough_id' => $playthrough ?? WorkerDatabase::PLAYTHROUGH,
            'gamets' => $gamets,
            'gametm' => 0,
            'from_gamets' => $gamets,
            'source_type' => $source,
            'source_key' => $key,
            'source_id_from' => $from,
            'source_id_to' => $to,
            'episode' => 1,
            'owner_character_id' => $owner,
            'character_ids' => json_encode(array_values($characters)),
            'text' => $text,
            'tags' => '',
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s.uP'),
        ]);

        return (int) $this->database->connection->lastInsertId();
    }
}
