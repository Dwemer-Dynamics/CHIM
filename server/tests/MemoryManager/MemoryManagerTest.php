<?php

/**
 * Tests recalling long-term memories for a dialogue prompt, against PostgreSQL with pgvector and a fake MiniMe.
 */
declare(strict_types=1);

namespace Chim\Tests\MemoryManager;

use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Memory;
use Chim\Core\Entities\System\MemoryRecallAudit;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\MemoryManager\DialogueIntent;
use Chim\Managers\MemoryManager\MemoryEditor;
use Chim\Managers\MemoryManager\MemoryManager;
use Chim\Managers\MemoryManager\MemoryRecallQuery;
use Chim\Tests\Workers\Support\FakeMiniMe;
use Chim\Tests\Workers\Support\WorkerDatabase;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class MemoryManagerTest extends TestCase
{
    private const DRAGON = 'Lydia and the player fought a dragon at Western Watchtower';
    private const SWEETROLL = 'The player bought a sweetroll in Whiterun';
    private const DIARY = 'Private diary about the dragon';
    // A line whose three meaningful words are all in STRONG, and two of them in WEAK.
    private const TROLL_LINE = 'What about the troll and the caravan by the bridge?';
    private const STRONG = 'A troll ambushed the caravan at the bridge';
    private const WEAK = 'A troll was seen near a caravan';
    private const DAY = 10000000;
    private const NOW = 400 * self::DAY;
    private const HERE = 501;
    private const SAME_HOLD = 502;
    private const HOLD = 500;

    private ?WorkerDatabase $database = null;
    private int $lydia;
    private int $faendal;
    private int $dragon;
    private int $sweetroll;

    /**
     * Creates the tables with Lydia, Faendal and three memories, or skips without PostgreSQL or pgvector.
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }

        $this->lydia = $this->database->addNpc('Lydia');
        $this->faendal = $this->database->addNpc('Faendal');
        $this->dragon = $this->database->addMemory(1000, self::DRAGON, [$this->lydia]);
        $this->sweetroll = $this->database->addMemory(2000, self::SWEETROLL, [$this->lydia]);
        // Faendal's own diary mentions the dragon, but Lydia never remembers it.
        $this->database->addMemory(1500, self::DIARY, [$this->faendal], $this->faendal);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /** Editing a middle episode removes both links. Undo must not reconnect a changed original. */
    public function testEditReinforcementChain(): void {
        $play = WorkerDatabase::PLAYTHROUGH;
        $middle = $this->database->addMemory(3000, 'Dragon battle', [$this->lydia], $this->lydia,
            fields: ['reinforces_id' => $this->dragon]);
        $last = $this->database->addMemory(4000, 'Dragon trophies', [$this->lydia], $this->lydia,
            fields: ['reinforces_id' => $middle]);
        $link = fn (int $id) => $this->database->connection->fetchOne('SELECT reinforces_id FROM core_memory WHERE id = ?', [$id]);
        $edit = MemoryEditor::edit($play, $middle, 0, ['text' => 'Bought bread'], 'web', null);
        $this->assertSame('accepted', $edit['outcome']);
        $this->assertNull($link($middle));
        $this->assertNull($link($last));
        $this->assertSame('accepted', MemoryEditor::undo($play, (int) $edit['audit_id'], 'web', null)['outcome']);
        $this->assertSame($this->dragon, (int) $link($middle));
        $this->assertSame($middle, (int) $link($last));
        $edit = MemoryEditor::edit($play, $middle, 2, ['text' => 'Bought bread'], 'web', null);
        MemoryEditor::edit($play, $this->dragon, 0, ['text' => 'Walked home'], 'web', null);
        $this->assertSame('conflict', MemoryEditor::undo($play, (int) $edit['audit_id'], 'web', null)['outcome']);
        $this->assertNull($link($middle));
        $this->assertNull($link($last));
    }

    /** A later episode refreshes recall only while active and visible at the time of the query. */
    public function testReinforcementRespectsTimeAndForget(): void {
        $manager = new MemoryManager(null, false);
        $followUp = $this->database->addMemory(self::NOW, 'The player thanked Lydia.', [$this->lydia], $this->lydia,
            fields: ['reinforces_id' => $this->dragon]);
        $score = function (int $until) use ($manager): array {
            return $manager->scoreCandidates(
                WorkerDatabase::PLAYTHROUGH, $this->lydia, $until, 'dragon watchtower', null, scene: $this->scene('dragon watchtower')
            )[0];
        };
        $before = $score(self::NOW - 1);
        $after = $score(self::NOW);
        $this->assertSame(0.0, $before['bonuses']['reinforcement']);
        $this->assertSame(0.5, $after['bonuses']['reinforcement']);
        $second = $this->database->addMemory(self::NOW, 'The promise was kept.', [$this->lydia], $this->lydia,
            fields: ['reinforces_id' => $this->dragon]);
        $this->assertSame(0.75, $score(self::NOW)['bonuses']['reinforcement']);
        $this->database->connection->update('core_memory', ['status' => 'forgotten'], ['id' => $second]);
        $this->assertGreaterThan($before['rank'], $after['rank']);
        $this->assertLessThan($before['threshold'], $after['threshold']);
        $this->database->connection->update('core_memory', ['status' => 'forgotten'], ['id' => $followUp]);
        $this->assertSame($before, $score(self::NOW));
    }

    /**
     * Without MiniMe the full-text search alone finds the memory sharing two words with the line.
     */
    public function testFullTextSearchWithoutMiniMe(): void
    {
        $memories = new MemoryManager(null, false);

        $found = $memories->memoriesFor($this->lydia, 5000, $this->query('Do you remember the dragon at the watchtower?'));

        $this->assertSame([['text' => self::DRAGON, 'gamets' => 1000]], $found);
    }

    /**
     * One shared word is below the full-text threshold, and a line without the query never searches.
     */
    public function testWeakMatchesAndNoQueryFindNothing(): void
    {
        $memories = new MemoryManager(null, false);

        $this->assertSame([], $memories->memoriesFor($this->lydia, 5000, $this->query('Any news about a sweetroll?')));
        $this->assertSame([], $memories->memoriesFor($this->lydia, 5000));
    }

    /**
     * Another NPC's private memory is never found, even when it matches.
     */
    public function testPrivateMemoriesOfOthersAreLeftOut(): void
    {
        $memories = new MemoryManager(null, false);

        $found = $memories->memoriesFor($this->faendal, 5000, $this->query('That dragon at the watchtower, with Lydia'));

        $this->assertSame([], $found, 'Faendal does not remember the fight, and his diary shares a single word.');
    }

    /**
     * A memory with no vector stays on full-text rank, and a different model's vector is not compared.
     */
    public function testUnembeddedAndOtherModelMemoriesAreNotVectorMatches(): void
    {
        $this->embedAll();
        $this->database->connection->executeStatement(
            'UPDATE core_memory SET embedding_384 = NULL, embedding_model = NULL, embedded_at = NULL WHERE id = :id',
            ['id' => $this->dragon]
        );
        $decoy = $this->database->addMemory(3000, 'Nothing like the asked line', [$this->lydia]);
        $literal = '[' . implode(',', array_map(
            static fn (float $value): string => sprintf('%.8g', $value),
            FakeMiniMe::vector('Remember the dragon at the watchtower')
        )) . ']';
        $this->database->connection->executeStatement(
            "UPDATE core_memory SET embedding_384 = CAST(:vector AS vector), embedding_model = 'other-384' WHERE id = :id",
            ['vector' => $literal, 'id' => $decoy]
        );
        $memories = new MemoryManager(null, false);
        $scored = $memories->scoreCandidates(
            WorkerDatabase::PLAYTHROUGH,
            $this->lydia,
            5000,
            'Remember the dragon at the watchtower',
            FakeMiniMe::vector('Remember the dragon at the watchtower')
        );
        $byId = [];
        foreach ($scored as $row) {
            $byId[$row['id']] = $row;
        }

        $this->assertArrayHasKey($this->dragon, $byId);
        $this->assertNull($byId[$this->dragon]['similarity']);
        $this->assertSame($byId[$this->dragon]['text_rank'], $byId[$this->dragon]['score']);
        $this->assertArrayNotHasKey($decoy, $byId);
        $this->assertSame('other-384', $this->database->connection->fetchOne(
            'SELECT embedding_model FROM core_memory WHERE id = :id',
            ['id' => $decoy]
        ));
    }

    /**
     * With MiniMe the hybrid score finds a memory by its embedding even when only one word is shared.
     */
    public function testHybridSearchUsesTheEmbedding(): void
    {
        $this->embedAll();
        $miniMe = new FakeMiniMe();
        $memories = new MemoryManager($miniMe);
        $intent = $memories->intentFor('Remember the dragon?');

        $found = $memories->memoriesFor($this->lydia, 5000, $this->query('Remember the dragon?', $intent));

        $this->assertSame([['text' => self::DRAGON, 'gamets' => 1000]], $found);
    }

    /**
     * A remember answer does not lower the cutoff: a weak match stays out either way.
     */
    public function testTriggerDoesNotLowerTheCutoff(): void
    {
        $this->embedAll();
        $memories = new MemoryManager(null, false);
        // Similarity 0.4 with the dragon memory and 0 with the sweetroll; no word for the full-text search.
        $embedding = array_fill(0, 384, 0.0);
        $embedding[0] = 0.4;
        $embedding[383] = sqrt(1 - 0.16);

        $asked = $memories->memoriesFor($this->lydia, 5000, $this->query('Hm?', new DialogueIntent(true, null, $embedding)));
        $unsure = $memories->memoriesFor($this->lydia, 5000, $this->query('Hm?', new DialogueIntent(null, null, $embedding)));

        $this->assertSame([], $asked);
        $this->assertSame([], $unsure);
    }

    /**
     * When nothing passes, a best hybrid match below the cutoff is still taken if it clearly leads, and not when another is as close.
     */
    public function testClearBestMatchPassesBelowTheCutoff(): void
    {
        $this->embedAll();
        $memories = new MemoryManager(null, false);
        // Similarity 0.6 with the dragon memory (score 0.42, under 0.45) and 0 with the sweetroll; no word for the full-text search.
        $embedding = array_fill(0, 384, 0.0);
        $embedding[0] = 0.6;
        $embedding[383] = 0.8;
        $intent = new DialogueIntent(null, null, $embedding);

        $this->assertSame([['text' => self::DRAGON, 'gamets' => 1000]], $memories->memoriesFor($this->lydia, 5000, $this->query('Hm?', $intent)));

        // One year later a clear 0.35 match needs personal significance to survive the age cutoff.
        $embedding[0] = 0.5;
        $embedding[383] = sqrt(0.75);
        $old = $this->query('Hm?', new DialogueIntent(null, null, $embedding), self::NOW);
        $this->assertSame([], $memories->memoriesFor($this->lydia, 5000, $old));
        $this->database->connection->update('core_memory', ['importance' => 0.90], ['id' => $this->dragon]);
        $this->assertSame([['text' => self::DRAGON, 'gamets' => 1000]], $memories->memoriesFor($this->lydia, 5000, $old));

        // A second memory just as close leaves no clear lead.
        $twin = $this->database->addMemory(1100, self::DRAGON, [$this->lydia]);
        Memory::saveEmbedding($twin, 384, FakeMiniMe::vector(self::DRAGON), 'minime-384');
        $this->assertSame([], $memories->memoriesFor($this->lydia, 5000, $this->query('Hm?', $intent)));
    }

    /** A recent passing candidate cannot exclude a better defining experience before ranking. */
    public function testOldDefiningMatchBeatsRecentRoutineMatch(): void {
        $this->embedAll();
        $db = $this->database->connection;
        $db->update('core_memory', ['importance' => 0.90], ['id' => $this->dragon]);
        $db->update('core_memory', ['importance' => 0.2, 'gamets' => self::NOW], ['id' => $this->sweetroll]);
        $vector = array_fill(0, 384, 0.0);
        $vector[0] = 0.52 / 0.7;
        $vector[1] = 0.46 / 0.7;
        $vector[383] = sqrt(1 - $vector[0] ** 2 - $vector[1] ** 2);
        $matches = (new MemoryManager(null, false))->scoreCandidates(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, 'Hm?', $vector, scene: $this->query('Hm?', null, self::NOW)
        );
        $this->assertSame([$this->dragon, $this->sweetroll], array_column($matches, 'id'));
        $this->assertSame([true, true], array_column($matches, 'passes'));
        $this->assertSame(0.0, $matches[0]['age_penalty']);
        $this->assertSame(MemoryManager::HYBRID_THRESHOLD, $matches[0]['threshold']);
        $post = (new MemoryManager(null, false))->scoreCandidates(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, 'Hm?', $vector, MemoryManager::POST_HYBRID_THRESHOLD
        );
        $this->assertSame(MemoryManager::POST_HYBRID_THRESHOLD, $post[0]['threshold']);
        // Two weak, equally relevant defining events should not both surface just because they matter.
        $db->update('core_memory', ['importance' => 0.9, 'gamets' => 1000], ['id' => $this->sweetroll]);
        $vector[0] = $vector[1] = sqrt(0.5);
        $vector[383] = 0.0;
        $tied = (new MemoryManager(null, false))->scoreCandidates(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, 'Hm?', $vector
        );
        $this->assertSame([false, false], array_column($tied, 'passes'));
    }

    /**
     * The full-text query drops common words, words about remembering and the given names, and matches longer forms.
     */
    public function testTextQueryLeavesOutNamesAndMatchesLongerWords(): void
    {
        $this->assertSame('farm:*', MemoryManager::textQuery('Do you remember my farm? Nodie Softstep', ['Nodie Softstep', 'Varek']));
        $this->assertSame('dragon:* | watchtower:* | axe', MemoryManager::textQuery('The dragon at the watchtower, recuerdas? Axe!'));
    }

    /** English inflections match, while other languages retain their literal prefixes. */
    public function testRecallLanguage(): void {
        $id = $this->database->addMemory(1000, 'The monks tested a voice.', [$this->lydia], $this->lydia);
        $manager = new MemoryManager(null, false);
        $matches = function (string $line) use ($manager): array {
            return array_column($manager->scoreCandidates(WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, $line, null), 'id');
        };
        $this->assertContains($id, $matches('testing'));
        $this->assertNotContains($id, $matches('¿Quién testing?'));
        $config = new ConfigManager();
        $config->set(ConfigManager::DIALOGUE_REPLY_LANGUAGE, 'es');
        $this->assertNotContains($id, $matches('testing'));
        $this->assertContains($id, $matches('tested'));
        $config->set(ConfigManager::DIALOGUE_REPLY_LANGUAGE, 'en');
        $this->assertContains($id, $matches('testing'));
    }

    /**
     * MiniMe saying a line needs no memory skips the search; TRIGGER and no answer still search.
     */
    public function testNoTriggerSkipsTheSearch(): void
    {
        $this->embedAll();
        $line = 'Remember the dragon at the watchtower.';
        $quiet = (new MemoryManager(new FakeMiniMe(memoryTrigger: false)))->intentFor($line);
        $this->assertFalse($quiet->searchesMemories());
        $this->assertSame([], (new MemoryManager())->memoriesFor($this->lydia, 5000, $this->query($line, $quiet)));

        foreach ([true, null] as $answer) {
            $memories = new MemoryManager(new FakeMiniMe(memoryTrigger: $answer));
            $intent = $memories->intentFor($line);
            $this->assertTrue($intent->searchesMemories());
            $this->assertSame(
                [['text' => self::DRAGON, 'gamets' => 1000]],
                $memories->memoriesFor($this->lydia, 5000, $this->query($line, $intent))
            );
        }
    }

    /**
     * MiniMe's memory answer and embedding are kept, and every line offers actions.
     * NO_TRIGGER on a question counts as no answer, so the line still searches.
     * A disabled client and a blank line make no call.
     */
    public function testMiniMeDecidesMemoriesNotActions(): void
    {
        $miniMe = new FakeMiniMe(memoryTrigger: false);
        $intent = (new MemoryManager($miniMe))->intentFor('take a seat meanwhile.');

        $this->assertTrue($intent->offersActions());
        $this->assertFalse($intent->searchesMemories(), 'NO_TRIGGER is kept.');
        $this->assertNotNull($intent->embedding, 'The embedding is kept.');
        $question = (new MemoryManager(new FakeMiniMe(memoryTrigger: false)))->intentFor('Where is the dragon?');
        $this->assertTrue($question->searchesMemories() && $question->embedding !== null, 'A question still searches.');
        $this->assertSame(['take a seat meanwhile.'], $miniMe->embedded);
        $this->assertTrue((new MemoryManager($miniMe))->intentFor('Where is the dragon')->searchesMemories());

        $idle = new FakeMiniMe();
        $off = new MemoryManager(null, false);
        $quiet = $off->intentFor('take a seat meanwhile.');
        $blank = (new MemoryManager($idle))->intentFor('   ');
        $this->assertTrue($quiet->offersActions());
        $this->assertTrue($quiet->searchesMemories());
        $this->assertNull($quiet->embedding);
        $this->assertTrue($blank->offersActions());
        $this->assertSame([], $idle->embedded, 'A blank line does not call MiniMe.');
    }

    /**
     * Memories after the newest allowed game time, such as those already told by the history, are left out.
     */
    public function testMemoriesCoveredByTheHistoryAreLeftOut(): void
    {
        $memories = new MemoryManager(null, false);

        $found = $memories->memoriesFor($this->lydia, 5000, $this->query('Do you remember the dragon at the watchtower?', newestGamets: 999));

        $this->assertSame([], $found);
    }

    /**
     * After the reply the best memory is stored for that NPC only, and the next prompt shows only the latest recall.
     */
    public function testRecallAfterReplyIsCarriedToTheNextLineOfThatNpc(): void
    {
        $this->embedAll();
        $memories = new MemoryManager(new FakeMiniMe());

        $recalled = $memories->recallAfterReply(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, 3000, 0, 'I am hungry.', 'Have a sweetroll from Whiterun.', 'req-1', 'chain-1'
        );
        $this->assertSame($this->sweetroll, $recalled);
        $memories->recallAfterReply(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, 3100, 0, 'What a day.', 'Like that dragon at the watchtower.', 'req-2', 'chain-1'
        );
        $this->assertSame(2, $this->database->count('core_context_event', 'event_type = :type', ['type' => 'memory.recall']));

        $quiet = new DialogueIntent(memoryTrigger: false);
        $next = (new MemoryManager(null, false))->memoriesFor($this->lydia, 3200, $this->query('Let us go.', $quiet, 3200));
        $this->assertSame([['text' => self::DRAGON, 'gamets' => 1000]], $next, 'Only the latest recall is used.');
        $this->assertSame([], (new MemoryManager(null, false))->memoriesFor($this->faendal, 3200, $this->query('Let us go.', $quiet, 3200)));
        $this->assertSame([], (new MemoryManager(null, false))->memoriesFor($this->lydia, 2999, $this->query('Let us go.', $quiet, 2999)));
    }

    /** Even a memory that survives the load must not be carried by the reply it undid. */
    public function testLoadDuringRecallDiscardsThePendingMatch(): void
    {
        $this->embedAll();
        $miniMe = new FakeMiniMe();
        $miniMe->afterEmbed = fn () => $this->database->load(2500);
        $memories = new MemoryManager($miniMe);
        $memories->auditRequest('req-load', 'chain-load', 'standard');

        $recalled = $memories->recallAfterReply(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, 3000, 0, 'I am hungry.', 'Have a sweetroll from Whiterun.', 'req-load', 'chain-load'
        );

        self::assertNull($recalled);
        self::assertSame(0, $this->database->count('core_context_event', 'event_type = :type', ['type' => 'memory.recall']));
        self::assertSame('skipped', MemoryRecallAudit::forRequest('req-load')[0]['outcome']);
    }

    /**
     * An audited request leaves one row per search: what MiniMe said, what was found and, when nothing was, why.
     */
    public function testAuditRecordsEverySearchOfARequestAndWhyItFoundNothing(): void
    {
        $this->embedAll();
        $line = 'Do you remember the dragon at the watchtower?';
        $memories = new MemoryManager(new FakeMiniMe());
        $memories->auditRequest('req-audit', 'chain-audit', 'standard');
        $memories->memoriesFor($this->lydia, 5000, $this->query($line, $memories->intentFor($line)));
        $memories->recallAfterReply(WorkerDatabase::PLAYTHROUGH, $this->lydia, 5000, 0, $line, 'The dragon, yes.', 'req-audit', 'chain-audit');

        [$prompt, $after] = MemoryRecallAudit::forRequest('req-audit');
        $this->assertSame(['prompt', 'found', [$this->dragon]], [$prompt['phase'], $prompt['outcome'], $prompt['memory_ids']]);
        $this->assertSame(['asked', 'TRIGGER', true], [$prompt['minime']['status'], $prompt['minime']['trigger'], $prompt['minime']['embedding']]);
        $this->assertSame(['hybrid', 'cutoff'], [$prompt['search']['mode'], $prompt['candidates'][0]['passed_by']]);
        $this->assertSame([$this->dragon], $after['search']['excluded_ids'], 'The prompt\'s memory is not searched again.');
        $this->assertSame('none', $after['outcome']);
        $this->assertStringContainsString('after the reply', $after['reason']);

        $quiet = new MemoryManager(new FakeMiniMe(memoryTrigger: false));
        $quiet->auditRequest('req-quiet', null, 'standard');
        $quiet->memoriesFor($this->lydia, 5000, $this->query('Let us walk.', $quiet->intentFor('Let us walk.')));
        $skipped = MemoryRecallAudit::forRequest('req-quiet')[0];
        $this->assertSame(['skipped', 'NO_TRIGGER', false], [$skipped['outcome'], $skipped['minime']['trigger'], $skipped['search']['searched']]);
        $this->assertStringContainsString('NO_TRIGGER', $skipped['reason']);

        $voice = new MemoryManager(null, false);
        $voice->auditRequest('req-voice', null, 'voice');
        $voice->memoriesFor($this->lydia, 5000, $this->query('Any news about mudcrabs?', $voice->intentFor('Any news about mudcrabs?')));
        $none = MemoryRecallAudit::forRequest('req-voice')[0];
        $this->assertSame(['none', 'voice', 'fulltext', 0], [$none['outcome'], $none['minime']['status'], $none['search']['mode'], $none['candidate_count']]);
        $this->assertStringContainsString('No candidate', $none['reason']);

        (new MemoryManager(null, false))->memoriesFor($this->lydia, 5000, $this->query($line));
        $this->assertSame(4, $this->database->count('core_memory_recall_audit'), 'Searches outside an audited request write nothing.');
    }

    /**
     * A memory the worker has not embedded yet is still found by its full-text rank while MiniMe is on.
     */
    public function testUnembeddedMemoriesFallBackToFullText(): void
    {
        $memories = new MemoryManager(new FakeMiniMe());
        $intent = $memories->intentFor('Do you remember the dragon at the watchtower?');

        $found = $memories->memoriesFor($this->lydia, 5000, $this->query('Do you remember the dragon at the watchtower?', $intent));

        $this->assertSame([['text' => self::DRAGON, 'gamets' => 1000]], $found);
    }

    /**
     * A memory the prompt already had is not recalled again after the reply.
     */
    public function testRecallAfterReplySkipsMemoriesAlreadyInThePrompt(): void
    {
        $this->embedAll();
        $memories = new MemoryManager(new FakeMiniMe());
        $memories->memoriesFor($this->lydia, 5000, $this->query('Do you remember the dragon at the watchtower?', $memories->intentFor('dragon')));

        $recalled = $memories->recallAfterReply(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, 5000, 0, 'Do you remember the dragon at the watchtower?', 'The dragon, yes.', 'req-1', null
        );

        $this->assertNull($recalled);
    }

    /**
     * A recalled memory is not a line of the history, so the context leaves it out there.
     */
    public function testRecallEventsAreNotHistory(): void
    {
        $this->embedAll();
        $this->database->addLine(2900, $this->lydia, 'Hello there.');
        (new MemoryManager(new FakeMiniMe()))->recallAfterReply(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, 3000, 0, 'I am hungry.', 'Have a sweetroll from Whiterun.', 'req-1', null
        );

        $context = ContextManager::createDefault(new MemoryManager(null, false))->buildContext(
            new DialogueContextRequest(WorkerDatabase::PLAYTHROUGH, 3100, 0)
        );

        $this->assertSame(['dialogue'], array_map(static fn (ContextEvent $event): string => $event->getEventType(), $context->recentEvents));
        $this->assertSame(ContextEventType::MemoryRecall->value, ContextEvent::findHappened(
            WorkerDatabase::PLAYTHROUGH, 3100, 0, null, 1, [ContextEventType::MemoryRecall->value], $this->lydia
        )[0]->getEventType());
    }

    /**
     * Two memories with the same text and scene keep the newer one first. Stored tuning overrides do not change that.
     */
    public function testEqualTextKeepsTheNewerMemoryFirstDespiteStaleOverrides(): void
    {
        $this->addLocations();
        $this->storeStaleRecallOverrides();
        $fields = ['location_id' => self::HERE, 'emotion' => 'angry', 'importance' => 0.5];
        $older = $this->database->addMemory(self::NOW - 2 * self::DAY, self::STRONG, [$this->lydia], null, '', $fields);
        $newer = $this->database->addMemory(self::NOW - self::DAY, self::STRONG, [$this->lydia], null, '', $fields);
        (new ConfigManager())->set(ConfigManager::MEMORY_RECALL_LIMIT, 1);
        $memories = new MemoryManager(null, false);

        $scored = $memories->scoreCandidates(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, self::TROLL_LINE, null, scene: $this->scene(self::TROLL_LINE)
        );
        $pair = array_values(array_filter($scored, static fn (array $memory): bool => in_array($memory['id'], [$older, $newer], true)));

        $this->assertSame([$newer, $older], array_column($pair, 'id'));
        // One and two game days old: one and two age tiers.
        $this->assertEqualsWithDelta(
            [MemoryManager::FTS_THRESHOLD + MemoryManager::AGE_TIER_STEP, MemoryManager::FTS_THRESHOLD + 2 * MemoryManager::AGE_TIER_STEP],
            array_column($pair, 'threshold'),
            0.0000001
        );
        foreach ($pair as $memory) {
            $this->assertFixedRank($memory);
            $this->assertTrue($memory['passes']);
        }
        $this->assertSame(
            [self::STRONG],
            array_column($memories->memoriesFor($this->lydia, self::NOW, $this->scene(self::TROLL_LINE)), 'text')
        );
    }

    /**
     * Fixed bonuses describe the scene, including half credit for the same hold, and only reorder memories that passed.
     */
    public function testFixedBonusesKeepTheHalfHoldAndTheThreshold(): void
    {
        [$strong, $weak] = $this->addTrollMemories();
        $this->storeStaleRecallOverrides();
        $memories = new MemoryManager(null, false);

        $scored = $memories->scoreCandidates(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, self::TROLL_LINE, null, scene: $this->scene(self::TROLL_LINE)
        );
        $byId = array_column($scored, null, 'id');

        $this->assertSame(['recency' => 1.0, 'people' => 0.5, 'place' => 1.0, 'emotion' => 1.0, 'importance' => 1.0, 'reinforcement' => 0.0], $byId[$weak]['bonuses']);
        $this->assertSame(0.5, $byId[$strong]['bonuses']['place']);
        $this->assertSame(0.0, $byId[$strong]['bonuses']['people']);
        $this->assertSame(0.0, $byId[$strong]['bonuses']['emotion']);
        $this->assertSame(0.0, $byId[$strong]['bonuses']['importance']);
        // 300 game days at a half-life of 30 x (0.5 + importance 0) = 15 days, ignoring a stored half-life of 1.
        $this->assertEqualsWithDelta(0.5 ** 20, $byId[$strong]['bonuses']['recency'], 0.0000001);
        $this->assertSame([true, true], [$byId[$strong]['passes'], $byId[$weak]['passes']]);
        // 300 game days old: every age tier, and a strong match still passes.
        $this->assertEqualsWithDelta(MemoryManager::FTS_THRESHOLD + 10 * MemoryManager::AGE_TIER_STEP, $byId[$strong]['threshold'], 0.0000001);
        $this->assertSame([$weak, $strong], array_column($scored, 'id'));
        foreach ($scored as $memory) {
            $this->assertFixedRank($memory);
        }
    }

    /**
     * The memory carried after a reply is ordered for the prompt's scene with the reply's own mood, mapped onto the list.
     */
    public function testRecallAfterReplyUsesTheMoodOfTheReply(): void
    {
        $angry = $this->database->addMemory(self::NOW - 1000, self::STRONG, [$this->lydia], null, '', [
            'emotion' => 'angry', 'importance' => 0.5,
        ]);
        $plain = $this->database->addMemory(self::NOW, self::STRONG, [$this->lydia], null, '', [
            'emotion' => '', 'importance' => 0.5,
        ]);
        $memories = new MemoryManager(null, false);
        // The prompt was built while Lydia was calm, and searched nothing, so no memory is left out after the reply.
        $memories->memoriesFor($this->lydia, self::NOW, $this->scene(self::TROLL_LINE, 'calm', new DialogueIntent(memoryTrigger: false)));
        $after = fn (string $mood): ?int => $memories->recallAfterReply(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, 0, self::TROLL_LINE, 'Hm.', null, null, $mood
        );

        $this->assertSame($plain, $after(''), "Without a reply mood the prompt's calm mood matches neither memory.");
        $this->assertSame($angry, $after('Irritated'), 'An irritated reply counts as angry.');
    }

    /**
     * An older memory needs a stronger match: its threshold rises by Fibonacci game-day tiers, slower when it
     * mattered more.
     */
    public function testOlderMemoriesNeedAStrongerMatch(): void
    {
        $this->assertSame(0.0, MemoryManager::agePenalty(0, 0.5));
        // 7 days passes the 1, 2, 3 and 5 tiers; 500 days every tier.
        $this->assertEqualsWithDelta(4 * MemoryManager::AGE_TIER_STEP, MemoryManager::agePenalty(7 * self::DAY, 0.5), 0.0000001);
        $this->assertEqualsWithDelta(10 * MemoryManager::AGE_TIER_STEP, MemoryManager::agePenalty(500 * self::DAY, 0.5), 0.0000001);
        $this->assertSame(0.0, MemoryManager::agePenalty(365 * self::DAY, 0.90));
        $this->assertGreaterThan(0.0, MemoryManager::agePenalty(365 * self::DAY, 0.899));
        $this->assertEqualsWithDelta(6 * MemoryManager::AGE_TIER_STEP, MemoryManager::agePenalty(7 * self::DAY, 0.0), 0.0000001);

        $old = $this->database->addMemory(self::NOW - 60 * self::DAY, self::STRONG, [$this->lydia], null, '', ['importance' => 0.5]);
        $memories = new MemoryManager(null, false);
        $scored = array_column($memories->scoreCandidates(
            WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, self::TROLL_LINE, null, scene: $this->scene(self::TROLL_LINE)
        ), null, 'id')[$old];

        $this->assertEqualsWithDelta(MemoryManager::FTS_THRESHOLD + 9 * MemoryManager::AGE_TIER_STEP, $scored['threshold'], 0.0000001);
    }

    /** A person's name after a preposition cannot stand in for a missing location. */
    public function testCharacterTagIsNotAPlace(): void {
        $manager = new MemoryManager(null, false);
        $id = $this->database->addMemory(1000, 'Angry at Faendal in Riverwood.', [$this->lydia], $this->lydia,
            fields: ['emotion' => 'angry']);
        $this->database->connection->update('core_memory', ['tags' => 'Faendal, Riverwood'], ['id' => $id]);
        $bonus = function (string $line) use ($manager, $id): float {
            $rows = $manager->scoreCandidates(WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, $line, null);
            $row = array_column($rows, null, 'id')[$id];

            return $row['score'] - $row['text_rank'];
        };
        $this->assertEqualsWithDelta(0.10, $bonus('Were you furious at Faendal?'), 0.0001);
        $this->assertEqualsWithDelta(0.25, $bonus('Were you furious in Riverwood?'), 0.0001);
    }

    /** Player cues can rescue an old match even in a different place and mood. */
    public function testExplicitRecallCues(): void {
        $this->addLocations();
        $id = $this->database->addMemory(1000, 'A goblet disappeared.', [$this->lydia], $this->lydia, fields: [
            'location_id' => self::SAME_HOLD, 'emotion' => 'angry',
        ]);
        $manager = new MemoryManager(null, false);
        $match = function (string $line, float $threshold = MemoryManager::HYBRID_THRESHOLD) use ($manager, $id): array {
            $rows = $manager->scoreCandidates(WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, $line,
                null, $threshold, scene: $this->scene($line, 'happy'));

            return array_column($rows, null, 'id')[$id];
        };
        $this->assertFalse($match('The goblet?')['passes']);
        $this->assertSame(0.6, $match('Furious about the goblet?')['score']);
        $this->assertSame(0.6, $match('The goblet in Riverwood?')['score']);
        $this->assertSame(0.5, $match('The goblet in Riverwoodshire?')['score']);
        $this->assertSame(0.5, $match('Not angry about the goblet?')['score']);
        $line = 'Why were you furious about the goblet in Riverwood?';
        $this->assertTrue($match($line)['passes']);
        $this->assertSame(0.75, $match($line)['score']);
        $this->assertFalse($match($line, MemoryManager::POST_HYBRID_THRESHOLD)['passes']);
    }

    /**
     * A memory below its threshold stays out, however recent, important and fitting the scene it is.
     */
    public function testBonusesNeverLetInAMemoryBelowTheThreshold(): void
    {
        $this->addLocations();
        $stolen = $this->database->addMemory(self::NOW, 'A sweetroll was stolen', [$this->lydia, $this->faendal], null, '', [
            'location_id' => self::HERE, 'emotion' => 'angry', 'importance' => 1.0,
        ]);
        $this->storeStaleRecallOverrides();
        $memories = new MemoryManager(null, false);
        $line = 'Any news about a sweetroll?';

        $scored = $memories->scoreCandidates(WorkerDatabase::PLAYTHROUGH, $this->lydia, self::NOW, $line, null, scene: $this->scene($line));

        $this->assertSame($stolen, $scored[0]['id']);
        $this->assertFalse($scored[0]['passes']);
        $this->assertSame(MemoryManager::FTS_THRESHOLD, $scored[0]['threshold']);
        $this->assertGreaterThan($scored[0]['threshold'], $scored[0]['rank'], 'Its rank alone would have been enough.');
        $this->assertSame([], $memories->memoriesFor($this->lydia, self::NOW, $this->scene($line)));
    }

    /**
     * Stores the better match long ago in the same hold, and the weaker one now, here, with Faendal, angry and important.
     *
     * @return array{0: int, 1: int} The IDs of the better and of the weaker match.
     */
    private function addTrollMemories(): array
    {
        $this->addLocations();

        return [
            $this->database->addMemory(self::NOW - 300 * self::DAY, self::STRONG, [$this->lydia], null, '', [
                'location_id' => self::SAME_HOLD, 'importance' => 0.0,
            ]),
            $this->database->addMemory(self::NOW, self::WEAK, [$this->lydia, $this->faendal], null, '', [
                'location_id' => self::HERE, 'emotion' => 'angry', 'importance' => 1.0,
            ]),
        ];
    }

    /**
     * Adds a hold and two places in it to the location catalog.
     */
    private function addLocations(): void
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s.uP');
        foreach ([self::HOLD => 'Whiterun Hold', self::HERE => 'The Bannered Mare', self::SAME_HOLD => 'Riverwood'] as $id => $name) {
            $this->database->connection->insert('core_location', [
                'location_id' => $id, 'kind' => 'game', 'name' => $name, 'hold_location_id' => self::HOLD,
                'plugin' => 'skyrim.esm', 'baseid' => sprintf('%08X', $id),
                'source' => 'test', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /**
     * Stores extreme values under the retired recall keys. Scoring must ignore them.
     */
    private function storeStaleRecallOverrides(): void
    {
        foreach ([
            'memory.recall.threshold' => 0.99,
            'memory.recall.post_threshold' => 0.01,
            'memory.fts.threshold' => 0.01,
            'memory.recall.trigger_floor' => 0.99,
            'memory.recall.weight.recency' => 1.0,
            'memory.recall.weight.people' => 0.0,
            'memory.recall.weight.place' => 0.0,
            'memory.recall.weight.emotion' => 0.0,
            'memory.recall.weight.importance' => 0.0,
            'memory.recall.recency_half_life_days' => 1,
            'memory.recall.time_labels' => false,
            'MEMORY_RECALL_THRESHOLD' => 0.01,
        ] as $key => $value) {
            $this->database->connection->insert('core_config_setting', [
                'config_key' => $key,
                'config_value' => json_encode($value),
                'updated_at' => '2026-11-26 00:00:00.000000',
            ]);
        }
    }

    /**
     * Checks that a scored memory's rank uses the fixed bonus weights.
     *
     * @param array<string, mixed> $memory
     */
    private function assertFixedRank(array $memory): void
    {
        $rank = $memory['score'];
        foreach (MemoryManager::BONUS_WEIGHTS as $bonus => $weight) {
            $rank += $weight * $memory['bonuses'][$bonus];
        }
        $this->assertEqualsWithDelta($rank, $memory['rank'], 0.000001);
        $this->assertSame(MemoryManager::RECENCY_HALF_LIFE_DAYS, 30);
        $this->assertSame(MemoryManager::BONUS_WEIGHTS, [
            'recency' => 0.10,
            'people' => 0.10,
            'place' => 0.05,
            'emotion' => 0.05,
            'importance' => 0.20,
            'reinforcement' => 0.10,
        ]);
    }

    /**
     * Builds the recall query of a line said now at The Bannered Mare, with Faendal there and Lydia angry unless told otherwise.
     */
    private function scene(string $text, string $mood = 'Angry', ?DialogueIntent $intent = null): MemoryRecallQuery
    {
        return new MemoryRecallQuery(
            WorkerDatabase::PLAYTHROUGH, self::NOW, 0, $text, $intent ?? new DialogueIntent(), self::NOW, self::HERE, [$this->faendal], $mood
        );
    }

    /**
     * Builds the recall query of a player's line at a game time; $newestGamets defaults to that time.
     */
    private function query(string $text, ?DialogueIntent $intent = null, int $gamets = 5000, ?int $newestGamets = null): MemoryRecallQuery
    {
        return new MemoryRecallQuery(WorkerDatabase::PLAYTHROUGH, $gamets, 0, $text, $intent ?? new DialogueIntent(), $newestGamets ?? $gamets);
    }

    /**
     * Gives every memory its fake keyword embedding, as the memory-embedding worker would.
     */
    private function embedAll(): void
    {
        foreach ([$this->dragon => self::DRAGON, $this->sweetroll => self::SWEETROLL] as $id => $text) {
            Memory::saveEmbedding($id, 384, FakeMiniMe::vector($text), 'minime-384');
        }
    }
}
