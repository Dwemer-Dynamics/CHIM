<?php

/**
 * Tests keeping NPCs' middle-term memory in their extended_data, against PostgreSQL with a scripted LLM.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\MemoryRecords;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\MemoryManager\MemoryManager;
use Chim\Tests\Workers\Support\FakeTextCompletion;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\MiddleTerm\MiddleTermMemoryWorker;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MiddleTermMemoryWorkerTest extends TestCase
{
    private const ENABLED_PROFILE = 1;
    private const DISABLED_PROFILE = 2;

    private ?WorkerDatabase $database = null;
    private int $lydia;

    /**
     * Creates the tables, a profile with middle-term memory enabled and one without, and Lydia on the first.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->database->addProfile(self::ENABLED_PROFILE, true);
        $this->database->addProfile(self::DISABLED_PROFILE, null);
        $this->lydia = $this->database->addNpc('Lydia', self::ENABLED_PROFILE);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * The first summary needs half the usual memories and is keyed by the last memory's gamets.
     */
    public function testFirstSummaryIsStoredInExtendedData(): void
    {
        $this->addMemories($this->lydia, 1000, 5);
        $completion = FakeTextCompletion::always('### Notable Events in Chronological Order');

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsDone);
        $this->assertSame([1004 => '### Notable Events in Chronological Order'], Npc::findMiddleTermMemory($this->lydia));
        $this->assertStringContainsString('Main character in this logbook is Lydia.', $completion->promptText(0));
        $this->assertStringContainsString('Memory 4 for Lydia', $completion->promptText(0));
        $this->assertStringNotContainsString('# Previous Context History Summary', $completion->promptText(0));
        $this->assertFalse($completion->calls[0]['json']);
    }

    /** A manually created summary can seed the next normal worker run. */
    public function testWorkerContinuesFromAnInitialManualSummary(): void
    {
        MemoryRecords::createInitialDigest(WorkerDatabase::PLAYTHROUGH, (string) $this->lydia, [
            'text' => 'Lydia kept the previous patrol report.',
        ]);
        $this->addMemories($this->lydia, 1000, 10);
        $completion = FakeTextCompletion::always('Lydia finished the patrol.');

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        self::assertSame(1, $report->unitsDone);
        self::assertSame([0 => 'Lydia kept the previous patrol report.', 1009 => 'Lydia finished the patrol.'], Npc::findMiddleTermMemory($this->lydia));
        self::assertStringContainsString('Lydia kept the previous patrol report.', $completion->promptText(0));
    }

    /**
     * Later summaries need the full number of new memories, include the previous one, and only the last five are kept.
     */
    public function testLaterSummariesBuildOnThePreviousOneAndKeepFive(): void
    {
        $this->addMemories($this->lydia, 1000, 5);
        $completion = new FakeTextCompletion(static fn (int $call): string => "Summary {$call}");
        $worker = $this->worker($completion);
        $worker->run(new WorkerLimits(5));

        $this->addMemories($this->lydia, 2000, 9);
        $this->assertSame(0, $worker->pendingUnits());
        for ($round = 0; $round < 5; $round++) {
            $this->addMemories($this->lydia, 3000 + $round * 100, 10);
            $worker->run(new WorkerLimits(5));
        }

        $summaries = Npc::findMiddleTermMemory($this->lydia);
        // Six summaries were written (1004, then 3009 to 3409); the oldest was dropped.
        $this->assertSame([3009, 3109, 3209, 3309, 3409], array_keys($summaries));
        $this->assertSame('Summary 6', end($summaries));
        $this->assertStringContainsString("# Previous Context History Summary:\nSummary 5", $completion->promptText(5));
    }

    /**
     * A missing setting is on. An explicit profile or NPC false stays off, and the NPC's own setting wins.
     */
    public function testEnablingIsInheritedFromTheProfileAndOverriddenByTheNpc(): void
    {
        $faendal = $this->database->addNpc('Faendal', self::DISABLED_PROFILE);
        $noProfile = $this->database->addNpc('Hulda');
        foreach ([$this->lydia, $faendal, $noProfile] as $characterId) {
            $this->addMemories($characterId, 1000, 5);
        }
        $worker = $this->worker(FakeTextCompletion::always('Summary'));
        // Faendal and unassigned Hulda inherit Global.
        $this->assertSame(3, $worker->pendingUnits());

        $this->database->connection->executeStatement(
            "UPDATE core_profiles SET metadata = '{\"settings\": {\"memory.middle_term.enabled\": false}}'::jsonb WHERE id = :id",
            ['id' => self::DISABLED_PROFILE]
        );
        $this->database->setNpcMiddleTerm($faendal, true);
        $this->database->setNpcMiddleTerm($this->lydia, false);
        $this->assertSame(2, $worker->pendingUnits());
        $worker->run(new WorkerLimits(5));

        $this->assertSame([], Npc::findMiddleTermMemory($this->lydia));
        $this->assertCount(1, Npc::findMiddleTermMemory($faendal));
        $this->assertCount(1, Npc::findMiddleTermMemory($noProfile));
    }

    /**
     * Missing means the global default on. A stored global false turns those NPCs off, and an NPC's own false still wins.
     */
    public function testTheGlobalSwitchAppliesWhenNoOverrideSays(): void
    {
        $faendal = $this->database->addNpc('Faendal', self::DISABLED_PROFILE);
        $hulda = $this->database->addNpc('Hulda', self::DISABLED_PROFILE);
        foreach ([$this->lydia, $faendal, $hulda] as $characterId) {
            $this->addMemories($characterId, 1000, 5);
        }
        $config = new ConfigManager();
        $worker = new MiddleTermMemoryWorker($config, FakeTextCompletion::always('Summary'));
        $this->assertSame(3, $worker->pendingUnits());

        $config->set(ConfigManager::MIDDLE_TERM_ENABLED, false);
        $this->assertSame(1, $worker->pendingUnits());
        $config->set(ConfigManager::MIDDLE_TERM_ENABLED, true);
        $this->database->setNpcMiddleTerm($hulda, false);
        $this->assertSame(2, $worker->pendingUnits());
        $this->assertSame(['key' => ConfigManager::MIDDLE_TERM_ENABLED, 'value' => false, 'source' => ConfigManager::SCOPE_NPC, 'profile_id' => self::DISABLED_PROFILE], $config->explain(ConfigManager::MIDDLE_TERM_ENABLED, $hulda));
    }

    /**
     * An NPC remembers shared memories that list it and its own private ones, never another NPC's private ones.
     */
    public function testPrivateMemoriesAreOnlyReadByTheirOwner(): void
    {
        $faendal = $this->database->addNpc('Faendal', self::ENABLED_PROFILE);
        $this->addMemories($this->lydia, 1000, 4);
        $this->database->addMemory(1100, "Lydia's diary", [$this->lydia], $this->lydia);
        $this->database->addMemory(1200, "Faendal's diary mentioning Lydia", [$this->lydia, $faendal], $faendal);
        $completion = FakeTextCompletion::always('Summary');

        $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertStringContainsString("Lydia's diary", $completion->promptText(0));
        $this->assertStringNotContainsString("Faendal's diary", $completion->promptText(0));
        $this->assertSame([1100], array_keys(Npc::findMiddleTermMemory($this->lydia)));
    }

    /**
     * Loading a save restores the middle-term memory the NPC had at that save, and the worker catches up again.
     */
    public function testLoadRestoresTheSummaryOfTheSave(): void
    {
        $this->addMemories($this->lydia, 1000, 5);
        $worker = $this->worker(new FakeTextCompletion(static fn (int $call): string => "Summary {$call}"));
        $worker->run(new WorkerLimits(5));
        $this->database->save(2000);
        $this->addMemories($this->lydia, 3000, 10);
        $worker->run(new WorkerLimits(5));
        $this->assertSame([1004, 3009], array_keys(Npc::findMiddleTermMemory($this->lydia)));

        $this->database->load(2000);

        $this->assertSame([1004 => 'Summary 1'], Npc::findMiddleTermMemory($this->lydia));
        $this->assertSame(0, $this->database->count('core_memory', 'gamets > 2000'));
        $this->assertSame(0, $worker->pendingUnits());
    }

    /**
     * A summary written while another run or a load changed the NPC is discarded.
     */
    public function testChangedCursorDiscardsTheAnswer(): void
    {
        $this->addMemories($this->lydia, 1000, 5);
        $lydia = $this->lydia;
        $completion = new FakeTextCompletion(static function (int $call) use ($lydia): string {
            Npc::replaceMiddleTermMemory($lydia, -1, [900 => 'Written meanwhile']);

            return 'Late summary';
        });

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsSkipped);
        $this->assertSame([900 => 'Written meanwhile'], Npc::findMiddleTermMemory($this->lydia));
    }

    /** An editor save at the same coverage key invalidates the worker's captured text. */
    public function testEditedPriorSummaryIsKeptWhenTheCursorIsUnchanged(): void
    {
        $this->addMemories($this->lydia, 1000, 5);
        $this->worker(FakeTextCompletion::always('Summary 1'))->run(new WorkerLimits(5));
        $this->addMemories($this->lydia, 2000, 10);
        $lydia = (string) $this->lydia;
        $completion = new FakeTextCompletion(static function () use ($lydia): string {
            MemoryRecords::replaceLatestDigest(WorkerDatabase::PLAYTHROUGH, $lydia, [
                'expected_gamets' => '1004',
                'expected_text' => 'Summary 1',
                'text' => 'Edited by hand',
            ]);

            return 'Late summary';
        });

        $report = $this->worker($completion)->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsSkipped);
        $this->assertSame([1004 => 'Edited by hand'], Npc::findMiddleTermMemory($this->lydia));
    }

    /**
     * Writing the summary keeps the rest of extended_data and the other columns as they are.
     */
    public function testOnlyTheMiddleTermKeyIsWritten(): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET extended_data = '{\"relationships\": {\"player\": \"friend\"}}', personality = 'Loyal' WHERE character_id = :id",
            ['id' => $this->lydia]
        );
        $this->addMemories($this->lydia, 1000, 5);

        $this->worker(FakeTextCompletion::always('Summary'))->run(new WorkerLimits(5));

        $stored = json_decode((string) $this->database->connection->fetchOne('SELECT extended_data FROM core_npc WHERE character_id = :id', ['id' => $this->lydia]), true);
        $this->assertSame(['player' => 'friend'], $stored['relationships']);
        $this->assertSame(['1004' => 'Summary'], $stored['middle_term_memory']);
    }

    /**
     * Switching to another playthrough clears middle-term memory, which summarized the previous one.
     */
    public function testSwitchingPlaythroughClearsMiddleTermMemory(): void
    {
        $this->addMemories($this->lydia, 1000, 5);
        $this->worker(FakeTextCompletion::always('Summary'))->run(new WorkerLimits(5));

        Playthrough::recordSave('9a1b2c3d-0000-4000-8000-000000000001', 100, 50);

        $this->assertSame([], Npc::findMiddleTermMemory($this->lydia));
    }

    /**
     * The dialogue gets the newest summary that does not reach past its moment.
     */
    public function testMemoryManagerReturnsTheSummaryForTheMoment(): void
    {
        Npc::replaceMiddleTermMemory($this->lydia, -1, [1000 => 'Old', 2000 => 'New']);
        $memories = new MemoryManager();

        $this->assertSame([['text' => 'New', 'gamets' => 2000]], $memories->memoriesFor($this->lydia, 2500));
        $this->assertSame([['text' => 'Old', 'gamets' => 1000]], $memories->memoriesFor($this->lydia, 1500));
        $this->assertSame([], $memories->memoriesFor($this->lydia, 500));

        // An explicit off leaves the stored summaries in place and out of the prompt.
        $this->database->setNpcMiddleTerm($this->lydia, false);
        Database::getEntityManager()->clear();
        $this->assertSame([1000 => 'Old', 2000 => 'New'], Npc::findMiddleTermMemory($this->lydia));
        $this->assertSame([], (new MemoryManager())->memoriesFor($this->lydia, 2500));
    }

    /**
     * Failures are recorded and the NPC waits before the next try; without a connector the worker is idle.
     */
    public function testFailuresAndMissingConnector(): void
    {
        $this->addMemories($this->lydia, 1000, 5);

        $report = $this->worker(FakeTextCompletion::failing())->run(new WorkerLimits(5));

        $this->assertSame(1, $report->unitsFailed);
        $this->assertSame(0, $this->worker(FakeTextCompletion::always('Summary'))->pendingUnits());
        $this->assertSame(WorkerReport::IDLE, (new MiddleTermMemoryWorker(new ConfigManager(), null))->run(new WorkerLimits(1))->status());
    }

    /**
     * A stored memory.middle_term.llm_enabled false is retired: it is not a setting and does not pause summaries.
     */
    public function testAStaleModelRequestsSwitchDoesNotPause(): void
    {
        $faendal = $this->database->addNpc('Faendal', self::DISABLED_PROFILE);
        $this->database->setNpcMiddleTerm($faendal, true);
        $this->addMemories($this->lydia, 1000, 5);
        $this->addMemories($faendal, 1001, 5);
        $this->database->connection->insert('core_config_setting', [
            'config_key' => 'memory.middle_term.llm_enabled',
            'config_value' => json_encode(false),
            'updated_at' => '2026-11-26 00:00:00',
        ]);
        $config = new ConfigManager();
        $completion = FakeTextCompletion::always('Summary');
        $worker = new MiddleTermMemoryWorker($config, $completion);

        $this->assertContains('memory.middle_term.llm_enabled', ConfigManager::RETIRED_SETTING_KEYS);
        $this->assertNotContains('memory.middle_term.llm_enabled', array_column($config->definitions(), 'key'));
        $this->assertSame([], $config->metadataWarnings(ConfigManager::SCOPE_GLOBAL, ['settings' => ['memory.middle_term.llm_enabled' => false]]));
        try {
            $config->get('memory.middle_term.llm_enabled');
            self::fail('The retired middle-term writer switch was still readable.');
        } catch (InvalidArgumentException) {
            $this->assertTrue($config->get(ConfigManager::MIDDLE_TERM_ENABLED));
        }
        $this->assertSame(2, $worker->pendingUnits());
        $this->assertSame(2, $worker->run(new WorkerLimits(5))->unitsDone);
        $this->assertCount(1, Npc::findMiddleTermMemory($this->lydia));
        $this->assertCount(1, Npc::findMiddleTermMemory($faendal));
        $this->assertSame('false', $this->database->connection->fetchOne(
            "SELECT config_value::text FROM core_config_setting WHERE config_key = 'memory.middle_term.llm_enabled'"
        ));
    }

    /**
     * Creates the worker with a scripted completion and a default profile.
     */
    private function worker(FakeTextCompletion $completion): MiddleTermMemoryWorker
    {
        return new MiddleTermMemoryWorker(new ConfigManager(), $completion);
    }

    /**
     * Stores consecutive shared memories of one NPC, one gamets apart.
     */
    private function addMemories(int $characterId, int $fromGamets, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            $this->database->addMemory($fromGamets + $index, "Memory {$index} for " . ($characterId === $this->lydia ? 'Lydia' : 'someone'), [$characterId]);
        }
    }
}
