<?php

/**
 * Tests turning context events into long-term memories, against PostgreSQL with a scripted LLM.
 */
declare(strict_types=1);

namespace Chim\Tests\Workers;

use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\WorkerUnit;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\EventTypeRegistry;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Chim\Tests\Workers\Support\FakeTextCompletion;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\MemoryContext\MemoryContextWorker;
use Chim\Workers\WorkerLimits;
use Chim\Workers\WorkerReport;
use Chim\Core\Entities\System\ContextEvent;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class MemoryContextWorkerTest extends TestCase
{
    private const ANSWER = '{"memories":[{"summary":"Lydia swore to protect the Dragonborn.","tags":["Lydia","Whiterun"]},'
        . '{"summary":"They argued about the road.","tags":"Road, Argument"}]}';

    private ?WorkerDatabase $database = null;
    private int $lydia;
    private int $faendal;

    /**
     * Creates the tables and three buckets of events: two closed windows and an open one.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        $this->lydia = $this->database->addNpc('Lydia');
        $this->faendal = $this->database->addNpc('Faendal');
        foreach ([1000000, 2000000, 3000000] as $bucketStart) {
            for ($line = 0; $line < 5; $line++) {
                $this->database->addLine($bucketStart + $line * 100, $this->lydia, "Line {$line} at {$bucketStart}", [$this->faendal]);
            }
        }
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * Each closed window becomes its episodes, one copy for each NPC who was there; the open window waits.
     */
    public function testClosedWindowsBecomeEpisodes(): void
    {
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = new MemoryContextWorker($completion);
        $this->assertSame(2, $worker->pendingUnits());

        $report = $worker->run(new WorkerLimits(10));

        $this->assertSame(2, $report->unitsDone);
        $this->assertSame(WorkerReport::DONE, $report->status());
        $this->assertSame(8, $this->database->count('core_memory'));
        $this->assertSame(4, $this->database->count('core_memory', "tags = 'Road, Argument'"));
        $this->assertSame(4, $this->database->count('core_memory', 'owner_character_id = :id', ['id' => $this->faendal]));
        $memories = Memory::findRememberedAfter(WorkerDatabase::PLAYTHROUGH, $this->faendal, -1, 10);
        $this->assertCount(4, $memories);
        $this->assertSame([$this->lydia, $this->faendal], $memories[0]->getCharacterIds());
        $this->assertStringContainsString('Lydia: Line 0 at 1000000', $completion->promptText(0));
        $this->assertStringContainsString('#PREVIOUS MEMORY', $completion->promptText(1));
        $this->assertTrue($completion->calls[0]['json']);
    }

    /** One shared generation gives an observer who did not talk less stake. */
    public function testSharedImportanceUsesInvolvement(): void {
        $db = $this->database->connection;
        $completion = FakeTextCompletion::always('{"memories":[{"summary":"A promise","importance":0.8,"conversations":[1]}]}');
        (new MemoryContextWorker($completion))->run(new WorkerLimits(1));
        $this->assertCount(1, $completion->calls);
        $scores = $db->fetchAllKeyValue('SELECT owner_character_id, importance FROM core_memory');
        $this->assertEqualsWithDelta(0.8, (float) $scores[$this->lydia], 0.001);
        $this->assertEqualsWithDelta(0.6, (float) $scores[$this->faendal], 0.001);
    }

    /** Only a witnessed player follow-up strengthens the matching owner's earlier memory until rewind. */
    public function testPlayerFollowUpRewindsWithItsWindow(): void {
        // Close a third window. Its follow-up refers past an unrelated second window.
        $this->database->addLine(4000000, $this->lydia, 'Next morning', [$this->faendal]);
        ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, 'dialogue', 3000150, 0, 'spoken',
            [['player' => true, 'role' => 'speaker'], ['character_id' => $this->lydia, 'role' => 'listener'],
                ['character_id' => $this->faendal, 'role' => 'present']],
            null, [], ['text' => 'You kept your oath to protect me.'], [], null, null, new DateTimeImmutable()
        );
        $completion = new FakeTextCompletion(static fn (int $call): string => $call === 1 ? self::ANSWER :
            ($call === 2 ? '{"memories":[{"summary":"Bought bread"}]}' :
            '{"memories":[{"summary":"Oath kept","revisits":"swore to protect","evidence":"You kept your oath to protect me."},'
            . '{"summary":"Old argument","revisits":"argued about the road","evidence":"Line 0 at 3000000"}]}'));
        (new MemoryContextWorker($completion))->run(new WorkerLimits(10));
        $this->assertCount(3, $completion->calls);
        $this->assertStringContainsString('direct stakes', $completion->promptText(0));
        $this->assertSame(2, $this->database->count('core_memory', 'reinforces_id IS NOT NULL'));
        $this->assertSame(2, (int) $this->database->connection->fetchOne(
            'SELECT count(*) FROM core_memory f JOIN core_memory m ON m.id = f.reinforces_id '
            . "WHERE f.owner_character_id = m.owner_character_id AND f.text = 'Oath kept'"
        ));
        $this->database->save(1500000);
        $this->database->load(1500000);
        $this->assertSame(0, $this->database->count('core_memory', 'reinforces_id IS NOT NULL'));
        $this->assertSame(4, $this->database->count('core_memory'));
    }

    /**
     * A recalled memory inside a window is not summarized again, so recalls never turn into new memories.
     */
    public function testRecalledMemoriesAreNotSummarized(): void
    {
        ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, 'memory.recall', 1000150, 0, null, [['character_id' => $this->lydia, 'role' => 'recaller']],
            null, [], ['memory_id' => 1, 'text' => 'RECALLED DRAGON FIGHT'], [], null, null, new DateTimeImmutable()
        );
        // A quest objective with its identity only was learned by nobody and never becomes a memory either.
        ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, 'quest.objective_displayed', 1000160, 0, null, [], null, [],
            ['plugin' => 'skyrim.esm', 'baseid' => '0003372B', 'objective_index' => 10, 'instance_id' => 0], [], null, null, new DateTimeImmutable()
        );
        $completion = FakeTextCompletion::always(self::ANSWER);

        (new MemoryContextWorker($completion))->run(new WorkerLimits(10));

        $this->assertStringContainsString('Lydia: Line 0 at 1000000', $completion->promptText(0));
        $this->assertStringNotContainsString('RECALLED DRAGON FIGHT', $completion->promptText(0));
        $this->assertStringNotContainsString('quest.objective_displayed', $completion->promptText(0));
    }

    /**
     * Each conversation of a window is marked, an episode lists the NPCs of the conversations it names, and an NPC
     * that saw only one conversation sees no other's marker or lines.
     */
    public function testConversationsBecomeTheirOwnEpisodes(): void
    {
        $belethor = $this->database->addNpc('Belethor');
        $this->database->addLine(1000500, $belethor, 'Everything is for sale, my friend.', [$this->lydia]);
        $this->database->addLine(1000510, $belethor, 'Come back any time.', [$this->lydia]);
        $db = $this->database->connection;
        $db->executeStatement('UPDATE core_context_event SET location_id = CASE WHEN gamets < 1000500 THEN 11 ELSE 12 END');
        $completion = new FakeTextCompletion(static fn (int $call): string => $call === 1
            ? '{"memories":[{"summary":"Lydia talked with Faendal.","tags":[],"conversations":[1]},'
                . '{"summary":"Belethor tried to sell everything.","tags":[],"conversations":["2"]},'
                . '{"summary":"They walked on.","tags":[],"conversations":[]}]}'
            : '{"memories":[{"summary":"ANSWER ' . $call . '","tags":[]}]}');

        (new MemoryContextWorker($completion))->run(new WorkerLimits(1));

        // Lydia saw both conversations; Faendal only the first, Belethor only his own.
        $this->assertCount(3, $completion->calls);
        $this->assertStringContainsString('--- Conversation 1: Player with Lydia ---', $completion->promptText(0));
        $this->assertStringContainsString('--- Conversation 2: Player with Belethor ---', $completion->promptText(0));
        foreach ([1, 2] as $call) {
            $this->assertStringNotContainsString('--- Conversation 2: Player', $completion->promptText($call));
        }
        // The groups run by size: Lydia, then Faendal, then Belethor.
        $this->assertStringNotContainsString('Everything is for sale', $completion->promptText(1));
        $this->assertStringNotContainsString('Line 0 at 1000000', $completion->promptText(2));
        $lydias = array_column(array_map(static fn ($memory): array => [$memory->getText(), $memory->getCharacterIds()],
            Memory::findRememberedAfter(WorkerDatabase::PLAYTHROUGH, $this->lydia, -1, 10)), 1, 0);
        $this->assertSame([$this->lydia, $this->faendal], $lydias['Lydia talked with Faendal.']);
        $this->assertSame([$this->lydia, $belethor], $lydias['Belethor tried to sell everything.']);
        // An episode about no conversation is listed under the whole group.
        $this->assertSame([$this->lydia], $lydias['They walked on.']);
        $places = $db->fetchAllKeyValue('SELECT text, location_id FROM core_memory WHERE owner_character_id = ?', [$this->lydia]);
        $this->assertSame(11, (int) $places['Lydia talked with Faendal.']);
        $this->assertSame(12, (int) $places['Belethor tried to sell everything.']);
        $this->assertNull($places['They walked on.']);
    }

    /**
     * An NPC that arrives late is summarized apart, from what it heard, and never owns what was said before it came.
     */
    public function testLateArrivalRemembersOnlyWhatItHeard(): void
    {
        $gerdur = $this->database->addNpc('Gerdur');
        $this->database->addLine(1000450, $this->lydia, 'Gerdur walks in on this line', [$this->faendal, $gerdur]);
        $completion = new FakeTextCompletion(static fn (int $call): string => '{"memories":[{"summary":"ANSWER ' . $call . '","tags":[]}]}');

        (new MemoryContextWorker($completion))->run(new WorkerLimits(1));

        // The group that heard the most is summarized first: Lydia and Faendal, then Gerdur alone.
        $this->assertCount(2, $completion->calls);
        $this->assertStringContainsString('Lydia: Line 0 at 1000000', $completion->promptText(0));
        $this->assertStringContainsString('Gerdur walks in on this line', $completion->promptText(1));
        $this->assertStringNotContainsString('Line 0 at 1000000', $completion->promptText(1));
        // The fake counts calls from 1, so Gerdur's group got answer 2.
        $this->assertSame(['ANSWER 2'], array_map(
            static fn ($memory): string => $memory->getText(),
            Memory::findRememberedAfter(WorkerDatabase::PLAYTHROUGH, $gerdur, -1, 10)
        ));
        $this->assertSame(0, $this->database->count('core_memory', "text = 'ANSWER 1' AND owner_character_id = :id", ['id' => $gerdur]));
        $this->assertSame(0, $this->database->count('core_memory', "source_type = 'context' AND status = 'active' AND owner_character_id IS NULL"));
    }

    /**
     * Quest lines never reach the LLM; they are one more memory that only the followers who learned them remember.
     */
    public function testQuestProgressIsRememberedOnlyByItsFollowers(): void
    {
        $bystander = $this->database->addNpc('Gerdur');
        $this->database->addLine(1000450, $this->lydia, 'A word with Gerdur', [$bystander]);
        ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, 'quest.objective_displayed', 1000460, 0, null, [['character_id' => $this->faendal, 'role' => 'present']],
            null, [['character_id' => $this->faendal]],
            ['plugin' => 'skyrim.esm', 'baseid' => '0003372B', 'objective_index' => 10, 'instance_id' => 0, 'state' => 'completed',
                'quest_name' => 'Bleak Falls Barrow', 'objective_text' => 'Retrieve the Dragonstone'],
            [], null, null, new DateTimeImmutable()
        );
        $completion = FakeTextCompletion::always(self::ANSWER);

        (new MemoryContextWorker($completion))->run(new WorkerLimits(10));

        $this->assertStringNotContainsString('Dragonstone', $completion->promptText(0));
        $this->assertStringNotContainsString('Dragonstone', $completion->promptText(1));
        $this->assertSame(1, $this->database->count('core_memory', "tags = 'quest-progress' AND character_ids = '[{$this->faendal}]'::jsonb "
            . "AND text LIKE '%Quest \"Bleak Falls Barrow\": completed \"Retrieve the Dragonstone\".'"));
        $this->assertSame(0, $this->database->count('core_memory', "text LIKE '%Dragonstone%' AND character_ids @> '[{$bystander}]'::jsonb"));
    }

    /**
     * A plugin event becomes memory only while prompts are offered it: hidden, switched-off and disabled types never do.
     */
    public function testOnlyOfferedPluginEventsAreSummarized(): void
    {
        $witness = [['character_id' => $this->lydia, 'role' => 'witness']];
        $texts = [
            'plugin.omens.omen_seen' => 'OFFERED COMET',
            'plugin.omens.omen_noted' => 'HIDDEN OMEN',
            'plugin.omens.omen_muted' => 'SWITCHED OFF OMEN',
            'plugin.gone.thing' => 'DISABLED PLUGIN EVENT',
        ];
        $gamets = 1000110;
        foreach ($texts as $type => $text) {
            ContextEvent::record(
                WorkerDatabase::PLAYTHROUGH, $type, $gamets++, 0, null, $witness, null, [], ['text' => $text], [], null, null, new DateTimeImmutable()
            );
        }
        $declaration = static fn (bool $visible): array => [
            'description' => 'An omen.', 'fields' => [], 'roles' => [], 'visible_to_npcs' => $visible, 'lifetime_hours' => null,
        ];
        $registry = new EventTypeRegistry(ContextManager::defaultNormalizers(), ['omens' => [
            'types' => ['omen_seen' => $declaration(true), 'omen_noted' => $declaration(false), 'omen_muted' => $declaration(true)],
            'settings' => ['include_omen_seen' => true, 'include_omen_noted' => true, 'include_omen_muted' => false],
        ]]);
        $completion = FakeTextCompletion::always(self::ANSWER);

        (new MemoryContextWorker($completion, eventTypes: $registry))->run(new WorkerLimits(10));

        $prompt = $completion->promptText(0);
        $this->assertStringContainsString('OFFERED COMET', $prompt);
        $this->assertStringContainsString('Lydia: Line 0 at 1000000', $prompt);
        foreach (['HIDDEN OMEN', 'SWITCHED OFF OMEN', 'DISABLED PLUGIN EVENT'] as $text) {
            $this->assertStringNotContainsString($text, $prompt);
        }
        $this->assertSame(8, $this->database->count('core_memory'));
    }

    /**
     * A second run finds nothing to do, and a limited run leaves the rest pending in order.
     */
    public function testRunsAreRepeatableAndBounded(): void
    {
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = new MemoryContextWorker($completion);

        $first = $worker->run(new WorkerLimits(1));
        $this->assertSame(WorkerReport::MORE_PENDING, $first->status());
        $this->assertSame(1, $first->unitsPending);
        $worker->run(new WorkerLimits(10));
        $again = $worker->run(new WorkerLimits(10));

        $this->assertSame(0, $again->unitsDone);
        $this->assertSame(WorkerReport::DONE, $again->status());
        $this->assertCount(2, $completion->calls);
        $this->assertSame(8, $this->database->count('core_memory'));
    }

    /**
     * A window with only actions calls no LLM and stores no memory, but a marker closes it, so it is never offered again
     * and the next window still gets the last real memory as its reference.
     */
    public function testWindowWithoutDialogueIsMarkedDoneWithoutAMemory(): void
    {
        for ($action = 0; $action < 5; $action++) {
            // Barks alone are not dialogue either.
            $action === 2
                ? ContextEvent::record(
                    WorkerDatabase::PLAYTHROUGH, 'ambient_dialogue', 4000000 + $action * 100, 0, null,
                    [['character_id' => $this->faendal, 'role' => 'speaker']], null, [], ['text' => 'Never should have come here.'], [], null, null,
                    new DateTimeImmutable()
                )
                : $this->database->addAction(4000000 + $action * 100, $this->faendal, "Faendal walks around {$action}", [$this->lydia]);
        }
        foreach ([5000000, 6000000] as $bucketStart) {
            for ($line = 0; $line < 5; $line++) {
                $this->database->addLine($bucketStart + $line * 100, $this->lydia, "Line {$line} at {$bucketStart}", [$this->faendal]);
            }
        }
        // The third call summarizes the window just before the skipped one.
        $completion = new FakeTextCompletion(static fn (int $call): string => $call === 3
            ? '{"memories":[{"summary":"THIRD WINDOW MEMORY","tags":["x"]}]}'
            : self::ANSWER);
        $worker = new MemoryContextWorker($completion);
        $this->assertSame(5, $worker->pendingUnits());

        $report = $worker->run(new WorkerLimits(10));

        $this->assertSame(5, $report->unitsDone);
        $this->assertSame(0, $worker->pendingUnits());
        $this->assertCount(4, $completion->calls);
        foreach (array_keys($completion->calls) as $call) {
            $this->assertStringNotContainsString('Faendal walks around', $completion->promptText($call));
        }
        $this->assertSame(1, $this->database->count('core_memory', "status = 'skipped' AND text = '' AND character_ids = '[]'::jsonb"));
        $this->assertSame(0, $this->database->count('core_memory', "status = 'skipped' AND gamets < 4000000"));
        // The window after the skipped one is told the third window's memory, not an empty one.
        $this->assertStringContainsString('THIRD WINDOW MEMORY', $completion->promptText(3));
        $this->assertSame([], array_filter(
            Memory::findRememberedAfter(WorkerDatabase::PLAYTHROUGH, $this->faendal, -1, 50),
            static fn (Memory $memory): bool => $memory->getText() === ''
        ));

        $again = $worker->run(new WorkerLimits(10));
        $this->assertSame(0, $again->unitsDone);
        $this->assertCount(4, $completion->calls);
    }

    /**
     * Loading an earlier save deletes later memories, and the worker summarizes the remaining events again.
     */
    public function testLoadDeletesLaterMemoriesAndTheWorkerRedoesThem(): void
    {
        // The second window must end after five lines a load can keep. The minimum is fixed at 5.
        $this->database->addLine(2000500, $this->lydia, 'Line 5 at 2000000', [$this->faendal]);
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = new MemoryContextWorker($completion);
        $worker->run(new WorkerLimits(10));
        $this->assertSame(8, $this->database->count('core_memory'));
        $this->database->save(2000400);

        $this->database->load(2000400);

        // The first window survives; the second ended after the save, so it is gone with every later event.
        $this->assertSame(4, $this->database->count('core_memory'));
        $this->assertSame(0, $worker->pendingUnits());

        // Play continues: the five lines that remain close again once a later bucket starts.
        $this->database->addLine(3000000, $this->lydia, 'After the load', [$this->faendal]);
        $this->assertSame(1, $worker->pendingUnits());
        $worker->run(new WorkerLimits(10));
        $this->assertSame(8, $this->database->count('core_memory'));
        $this->assertStringContainsString('Line 4 at 2000000', $completion->promptText(count($completion->calls) - 1));
        $this->assertStringNotContainsString('Line 5 at 2000000', $completion->promptText(count($completion->calls) - 1));
    }

    /**
     * When a load removes the window's events while the LLM answers, nothing is stored.
     */
    public function testLoadDuringTheLlmCallDiscardsTheAnswer(): void
    {
        $database = $this->database;
        $completion = new FakeTextCompletion(static function (int $call) use ($database): string {
            $database->load(500000);

            return self::ANSWER;
        });

        $report = (new MemoryContextWorker($completion))->run(new WorkerLimits(1));

        $this->assertSame(1, $report->unitsSkipped);
        $this->assertSame(0, $this->database->count('core_memory'));
    }

    /**
     * A failing LLM stores nothing, records the failure, and the window waits before the next try.
     */
    public function testFailuresAreRecordedAndDelayed(): void
    {
        $failing = new MemoryContextWorker(FakeTextCompletion::failing());

        $report = $failing->run(new WorkerLimits(10));

        $this->assertSame(1, $report->unitsFailed);
        $this->assertSame(WorkerReport::IDLE, $report->status());
        $this->assertSame(0, $this->database->count('core_memory'));
        $this->assertSame(1, $this->database->count('core_worker_unit', "worker = 'memory-context'"));
        $completion = FakeTextCompletion::always(self::ANSWER);
        (new MemoryContextWorker($completion))->run(new WorkerLimits(10));
        $this->assertCount(0, $completion->calls);
    }

    /**
     * An answer without usable memories is a failure, not an empty memory.
     */
    public function testInvalidAnswerIsAFailure(): void
    {
        $report = (new MemoryContextWorker(FakeTextCompletion::always('I cannot do that.')))->run(new WorkerLimits(1));

        $this->assertSame(1, $report->unitsFailed);
        $this->assertSame(0, $this->database->count('core_memory'));
    }

    /**
     * Only one run works on a playthrough at a time.
     */
    public function testAnotherRunHoldingTheLockMakesThisOneIdle(): void
    {
        // Another process holds the lock on its own database connection.
        $config = PostgresTestSchema::connectionParameters();
        $other = new \PDO("pgsql:host={$config['host']};port={$config['port']};dbname={$config['dbname']}", $config['user'], $config['password']);
        $other->query("SELECT pg_advisory_lock(hashtext('memory-context'), 0)");
        try {
            $report = (new MemoryContextWorker(FakeTextCompletion::always(self::ANSWER)))->run(new WorkerLimits(1));

            $this->assertSame(WorkerReport::IDLE, $report->status());
            $this->assertSame(0, $this->database->count('core_memory'));
        } finally {
            $other->query("SELECT pg_advisory_unlock(hashtext('memory-context'), 0)");
        }
    }

    /**
     * Without a connector the worker does nothing.
     */
    public function testWithoutConnectorTheWorkerIsIdle(): void
    {
        $report = (new MemoryContextWorker())->run(new WorkerLimits(1));

        $this->assertSame(WorkerReport::IDLE, $report->status());
        $this->assertSame(['worker', 'status', 'units_done', 'units_skipped', 'units_failed', 'units_pending', 'duration_ms', 'errors', 'reason'], array_keys($report->toArray(0)));
        $this->assertSame(4, $report->exitCode());
    }

    /**
     * A window's episodes are stored with their emotion, importance and type, and a line's mood is shown to the LLM.
     */
    public function testEpisodesKeepTheirFieldsAndThePromptShowsTheMoodOfALine(): void
    {
        ContextEvent::record(
            WorkerDatabase::PLAYTHROUGH, 'dialogue', 1000050, 0, 'spoken', [['character_id' => $this->lydia, 'role' => 'speaker']],
            null, [], ['text' => 'Get out!', 'mood' => 'angry'], [], null, null, new DateTimeImmutable()
        );
        $completion = FakeTextCompletion::always(
            '{"memories":[{"summary":"Lydia threw the thief out.","tags":["Lydia"],"emotion":"angry","importance":0.8,"type":"conflict"}]}'
        );

        (new MemoryContextWorker($completion))->run(new WorkerLimits(1));

        $prompt = $completion->promptText(0);
        $this->assertStringContainsString('Lydia [angry]: Get out!', $prompt);
        $this->assertStringContainsString('Lydia: Line 0 at 1000000', $prompt, 'A line without a mood is written as before.');
        $this->assertStringContainsString(implode(', ', Memory::EMOTIONS), $prompt);
        $this->assertStringContainsString(implode(', ', Memory::TYPES), $prompt);
        $memory = Memory::findRememberedAfter(WorkerDatabase::PLAYTHROUGH, $this->lydia, -1, 10)[0];
        $this->assertSame('angry', $memory->getEmotion());
        $this->assertEqualsWithDelta(0.8, $memory->getImportance(), 0.0001);
        $this->assertSame('conflict', $memory->getMemoryType());
    }

    /**
     * The episode parser accepts code fences and string tags, reads the emotion, importance and type leniently,
     * and rejects answers without memories.
     */
    public function testParseEpisodes(): void
    {
        $episodes = MemoryContextWorker::parseEpisodes("```json\n" . self::ANSWER . "\n```");

        // Missing fields get the neutral defaults, and no conversation.
        $neutral = ['emotion' => '', 'importance' => 0.5, 'type' => 'experience', 'conversations' => []];
        $this->assertSame([
            ['text' => 'Lydia swore to protect the Dragonborn.', 'tags' => 'Lydia, Whiterun'] + $neutral,
            ['text' => 'They argued about the road.', 'tags' => 'Road, Argument'] + $neutral,
        ], $episodes);

        $fields = static fn (string $json): array => array_slice(
            MemoryContextWorker::parseEpisodes('{"memories":[{"summary":"S","tags":[],' . $json . '}]}')[0],
            2,
            3
        );
        $ratings = '"significance":{"personal":10,"consequences":10,"emotion":10,"relationship":9,"novelty":8}';
        $this->assertSame(0.97, $fields($ratings)['importance']);
        $apples = '{"memories":[{"summary":"We bought apples.","revisits":"saved my life","evidence":"I want three apples."}]}';
        $this->assertArrayNotHasKey('revisits', MemoryContextWorker::parseEpisodes($apples, ['I want three apples.'])[0]);
        $line = 'The market has cheaper apples today.';
        $followUp = static function (string $prior) use ($line): array {
            $answer = json_encode(['memories' => [['summary' => 'Prices fell', 'revisits' => $prior, 'evidence' => $line]]]);

            return MemoryContextWorker::parseEpisodes($answer, [$line])[0];
        };
        $this->assertArrayNotHasKey('revisits', $followUp('We promised to meet at the market.'));
        $this->assertArrayHasKey('revisits', $followUp('The market had expensive apples.'));
        $this->assertSame(0.5, $fields('"significance":{"personal":10}')['importance']);
        $this->assertSame(0.2, $fields(str_replace(':8', ':11', $ratings) . ',"importance":0.2')['importance']);
        // Valid fields are kept, whatever their letter case.
        $this->assertSame(
            ['emotion' => 'angry', 'importance' => 0.9, 'type' => 'conflict'],
            $fields('"emotion":" Angry ","importance":0.9,"type":"Conflict"')
        );
        $this->assertSame(0.8, $fields('"importance":"0.8"')['importance'], 'A number written as text counts.');
        $this->assertSame('angry', $fields('"emotion":"Furious"')['emotion'], 'A synonym counts as its emotion.');
        // Invalid fields are replaced, and never fail the window.
        $this->assertSame(
            ['emotion' => '', 'importance' => 1.0, 'type' => 'experience'],
            $fields('"emotion":"purple","importance":7,"type":"battle"')
        );
        $this->assertSame(['emotion' => '', 'importance' => 0.0, 'type' => 'experience'], $fields('"emotion":3,"importance":-2,"type":null'));
        foreach (['"high"', 'true', '[1]', 'null'] as $importance) {
            $this->assertSame(0.5, $fields('"importance":' . $importance)['importance'], "Importance {$importance} is not a number.");
        }

        $this->expectException(\RuntimeException::class);
        MemoryContextWorker::parseEpisodes('{"memories":[]}');
    }

    /**
     * A released lock can be taken again.
     */
    public function testLockCanBeTakenAgainAfterRelease(): void
    {
        $this->assertTrue(WorkerUnit::tryLock('test-worker', 7));
        WorkerUnit::unlock('test-worker', 7);
        $this->assertTrue(WorkerUnit::tryLock('test-worker', 7));
        WorkerUnit::unlock('test-worker', 7);
    }
}
