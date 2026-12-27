<?php

/**
 * Tests the bgl-life worker, its journal, Run now and the diary and letter memory sources on PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Core\Entities\System\BglPosition;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\BglLedger;
use Chim\Core\Entities\System\BglTask;
use Chim\Managers\BglManager\BglEconomy;
use Chim\Managers\BglManager\BglGameState;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\BglManager\BglMerchants;
use Chim\Managers\BglManager\BglPositionResolver;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextEventType;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Managers\GameRpc\GameTimeoutException;
use Chim\Tests\Workers\Support\FakeTextCompletion;
use Chim\Core\DbManager\Database;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\BglLife\BglLifeWorker;
use Chim\Workers\MemorySources\BglDiarySource;
use Chim\Workers\MemorySources\BglLetterSource;
use Chim\Workers\MemorySources\MemorySourcesWorker;
use Chim\Workers\WorkerLimits;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use PHPUnit\Framework\TestCase;

final class BglLifeWorkerTest extends TestCase
{
    private const PLAYTHROUGH = WorkerDatabase::PLAYTHROUGH;
    private const HOUR = BglPositionResolver::GAMETS_PER_HOUR;
    private const ANSWER = '{"thought": "The forge fire is low tonight.", "diary": "Sold two swords today."}';
    private const LETTER = '{"thought": "Another quiet day.", "letter": {"title": "News", "body": "The dragon stone is studied."}}';

    private ?WorkerDatabase $database = null;
    private int $lydia;
    private int $farengar;

    /**
     * Creates a schema with two roster NPCs: Lydia (standard) and Farengar (daily, detached).
     */
    protected function setUp(): void
    {
        $this->database = WorkerDatabase::create();
        if ($this->database === null) {
            self::markTestSkipped('PostgreSQL is not available.');
        }
        $this->lydia = $this->database->addNpc('Lydia');
        $this->farengar = $this->database->addNpc('Farengar');
        $this->setNpc($this->lydia, ['bgl.enabled' => true]);
        $this->setNpc($this->farengar, ['bgl.enabled' => true, 'bgl.schedule' => 'daily']);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * A run reads Background Life goals into its own prompt section and does not write them into dialogue goals.
     */
    public function testRunReadsBackgroundLifeGoalsWithoutWritingDialogueGoals(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET background_life_goals = 'Mind the forge.', "
            . "goals = '[{\"id\":\"brother\",\"text\":\"Find my brother.\",\"status\":\"active\"}]'::jsonb, "
            . "personality = 'Loyal' WHERE character_id = :id",
            ['id' => $this->lydia]
        );
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = $this->worker($completion);

        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);

        $prompt = $completion->promptText(0);
        self::assertStringContainsString("## Goals\n- Find my brother.", $prompt);
        self::assertStringContainsString("## Background Life goals\nMind the forge.", $prompt);
        self::assertSame(1, substr_count($prompt, 'Mind the forge.'));
        $npc = Npc::findByCharacterId($this->lydia);
        self::assertSame('- Find my brother.', $npc?->getProfileTexts()['goals']);
        self::assertArrayNotHasKey('background_life_goals', $npc?->getProfileTexts() ?? []);
        $dialogue = $npc?->getPromptProfileTexts() ?? [];
        self::assertArrayNotHasKey('background_life_goals', $dialogue);
        self::assertNotContains('Mind the forge.', $dialogue);
        self::assertSame('Mind the forge.', $npc?->getBackgroundLifeGoals());
        self::assertSame('Loyal', $this->database->connection->fetchOne(
            'SELECT personality FROM core_npc WHERE character_id = :id',
            ['id' => $this->lydia]
        ));

        $this->database->connection->executeStatement(
            'UPDATE core_npc SET background_life_goals = NULL WHERE character_id = :id',
            ['id' => $this->lydia]
        );
        $this->database->addLocation(17 * self::HOUR, 'Whiterun');
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertStringNotContainsString('Background Life goals', $completion->promptText(1));
        self::assertStringNotContainsString('Mind the forge.', $completion->promptText(1));
        self::assertStringContainsString("## Goals\n- Find my brother.", $completion->promptText(1));
        self::assertNull($this->database->connection->fetchOne(
            'SELECT background_life_goals FROM core_npc WHERE character_id = :id',
            ['id' => $this->lydia]
        ));
    }

    /**
     * A set bgl.home is in the NPC's profile for every prompt; without one there is no home at all.
     */
    public function testHomeSettingIsNamedInTheProfile(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->setNpc($this->lydia, ['bgl.enabled' => true, 'bgl.home' => 'Breezehome']);
        self::assertSame('Breezehome', Npc::findByCharacterId($this->lydia)?->getPromptProfileTexts()['home'] ?? null);
        $without = Npc::findByCharacterId($this->farengar)?->getPromptProfileTexts();
        self::assertIsArray($without);
        self::assertArrayNotHasKey('home', $without);

        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::ANSWER);
        self::assertSame(1, $this->worker($completion)->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertStringContainsString("## Home\nBreezehome", $completion->promptText(0));
    }

    /**
     * A standard NPC, even a detached one, may write a letter: offered once a game day, and Send Letters Off stops it.
     */
    public function testStandardNpcWritesAtMostOneLetterADay(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::LETTER);
        $worker = $this->worker($completion);

        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertStringContainsString('Most days there is no letter.', $completion->promptText(0));
        self::assertStringContainsString('Add it to the answer as "letter"', $completion->promptText(0));
        self::assertSame(1, $this->database->count('core_bgl_letter', 'author_character_id = ' . $this->lydia));

        // Same game day: no letter offered, and one written anyway is not stored.
        $this->database->addLocation(17 * self::HOUR, 'Whiterun');
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertStringNotContainsString('Most days there is no letter.', $completion->promptText(1));
        self::assertSame(1, $this->database->count('core_bgl_letter'));

        // The next game day offers it again, unless Send Letters is Off.
        $this->setNpc($this->lydia, ['bgl.letters' => false]);
        Database::getEntityManager()->clear();
        $worker = $this->worker($completion);
        $this->database->addLocation(33 * self::HOUR, 'Whiterun');
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertStringNotContainsString('Most days there is no letter.', $completion->promptText(2));
        self::assertSame(1, $this->database->count('core_bgl_letter'));
        $this->setNpc($this->lydia, ['bgl.letters' => true]);
        Database::getEntityManager()->clear();
        $worker = $this->worker($completion);
        $this->database->addLocation(41 * self::HOUR, 'Whiterun');
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertStringContainsString('Most days there is no letter.', $completion->promptText(3));
        self::assertSame(2, $this->database->count('core_bgl_letter'));
    }

    /**
     * No letter while the player is in the NPC's house, right outside it or in its cellar; the same hold is not close.
     */
    public function testNoLetterWhileThePlayerIsClose(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->connection->executeStatement(
            "INSERT INTO core_worldspace (worldspace_id, plugin, baseid, uses_parent_map, map_worldspace_id, created_at, updated_at) "
            . "VALUES (1, 'skyrim.esm', '0000003C', FALSE, 1, NOW(), NOW())"
        );
        // Hold 900 (no map point) > grounds 901 > house 902 and cellar 903; 904 is a farm far away in the hold.
        foreach ([[900, null, null], [901, 900, 10000], [902, 901, 11000], [903, 901, 10500], [904, 900, 90000]] as [$id, $parent, $x]) {
            $this->database->connection->executeStatement(
                'INSERT INTO core_location (location_id, kind, plugin, baseid, name, keywords, tags, parent_location_id, hold_location_id, '
                . "map_worldspace_id, map_x, map_y, source, created_at, updated_at) VALUES (:id, 'game', 'test.esp', :base, :name, '[]', '[]', "
                . ":parent, 900, :map, :x, :y, 'dll_harvest', NOW(), NOW())",
                ['id' => $id, 'base' => sprintf('%08X', $id), 'name' => "Place {$id}", 'parent' => $parent,
                    'map' => $x === null ? null : 1, 'x' => $x, 'y' => $x === null ? null : 0]
            );
        }
        $this->addPosition($this->lydia, 9 * self::HOUR, false);
        $npcAt = fn (int $place) => $this->database->connection->executeStatement('UPDATE core_bgl_position SET location_id = ?', [$place]);
        $completion = FakeTextCompletion::always(self::LETTER);
        $hour = 9;
        foreach ([[901, 902, false], [903, 902, false], [902, 901, false], [900, 902, true], [904, 902, true]] as $index => [$player, $npc, $written]) {
            $npcAt($npc);
            $event = $this->database->addLocation($hour * self::HOUR, 'Somewhere');
            $this->database->connection->executeStatement('UPDATE core_context_event SET location_id = ? WHERE id = ?', [$player, $event]);
            $before = $this->database->count('core_bgl_letter');
            self::assertSame(1, $this->worker($completion)->run(new WorkerLimits(5, 60))->unitsDone);
            $message = "player at {$player}, NPC at {$npc}";
            self::assertSame($written, str_contains($completion->promptText($index), 'Most days there is no letter.'), $message);
            self::assertSame($before + ($written ? 1 : 0), $this->database->count('core_bgl_letter'), $message);
            $hour += 24;
        }

        // A letter the player asked for in the editor is written even when close.
        $npcAt(901);
        $event = $this->database->addLocation($hour * self::HOUR, 'Somewhere');
        $this->database->connection->executeStatement('UPDATE core_context_event SET location_id = 901 WHERE id = ?', [$event]);
        $before = $this->database->count('core_bgl_letter');
        BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia);
        self::assertSame(1, $this->worker($completion)->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertSame($before + 1, $this->database->count('core_bgl_letter'));
    }

    /**
     * A standard run stores the thought, a private bgl.thought event and the diary entry; the slot then runs no more.
     */
    public function testStandardRunStoresThoughtAndDiary(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = $this->worker($completion);

        self::assertSame(1, $worker->pendingUnits());
        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame(1, $report->unitsDone);
        self::assertSame(0, $worker->pendingUnits());
        self::assertTrue($completion->calls[0]['json']);
        self::assertSame('worker.bgl-life', $completion->calls[0]['meta']['purpose']);
        self::assertStringContainsString('Lydia', $completion->promptText(0));
        $run = $this->database->connection->fetchAssociative('SELECT * FROM core_bgl_run');
        self::assertSame(['standard', 'schedule', 'done', 1, 'The forge fire is low tonight.'],
            [$run['mode'], $run['trigger'], $run['status'], (int) $run['slot'], $run['thought']]);
        self::assertSame(1, $this->database->count('core_npc_diary', "source = 'background_life' AND text = 'Sold two swords today.'"));

        $events = ContextEvent::findHappened(self::PLAYTHROUGH, 10 * self::HOUR, PHP_INT_MAX, null, 10, [ContextEventType::BglThought->value], $this->lydia);
        self::assertCount(1, $events);
        self::assertEquals([['character_id' => $this->lydia, 'role' => 'actor']], $events[0]->getCharactersPresent());
        self::assertStringContainsString('The forge fire is low tonight.', $events[0]->getPayload()['text']);
        // Private: another NPC's history does not hold it.
        self::assertSame([], ContextEvent::findHappened(self::PLAYTHROUGH, 10 * self::HOUR, PHP_INT_MAX, null, 10, [ContextEventType::BglThought->value], $this->farengar));

        // The next slot (8 game hours later) is due again; a paused game is not.
        $this->database->addLocation(17 * self::HOUR, 'Whiterun');
        self::assertSame(1, $worker->pendingUnits());
    }

    /** Missing or stale sightings cannot authorize a thought or permanently suppress it. */
    public function testScheduledRunNeedsLivePresence(): void {
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::ANSWER);
        $answer = ['samples' => [], 'missing' => [0]];
        $state = new BglGameState(static function (string $method, array $params) use (&$answer): array {
            if ($method === 'game.state') {
                return ['paused' => false];
            }
            self::assertSame('bgl.position.get', $method);
            self::assertTrue($params['roster']);
            if ($params['actors'][0]['refid'] === strtoupper(substr(md5('Farengar'), 0, 8))) {
                return ['samples' => [['loaded' => true]], 'missing' => []];
            }
            return $answer instanceof GameTimeoutException ? throw $answer : $answer;
        });
        $worker = new BglLifeWorker(BglManager::createDefault(), completion: $completion, gameState: $state);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        self::assertSame(0, $worker->run(new WorkerLimits())->unitsDone);
        $this->addPosition($this->lydia, 8 * self::HOUR, false);
        foreach ([new GameTimeoutException('busy'), ['samples' => [[]], 'missing' => []],
            ['samples' => [['loaded' => true]], 'missing' => []]] as $answer) {
            self::assertSame(0, $worker->run(new WorkerLimits())->unitsDone);
        }
        self::assertSame([], $completion->calls);
        self::assertSame(1, $worker->pendingUnits());

        // The last sighting was nearby an hour ago. The game now confirms she left.
        $this->addPosition($this->lydia, 9 * self::HOUR, true);
        $this->database->addLocation(10 * self::HOUR, 'Whiterun');
        // Farengar's daily slot sorts first. His presence must not consume the only available run.
        $this->setNpc($this->farengar, ['bgl.enabled' => true]);
        $answer = ['samples' => [['loaded' => false]], 'missing' => []];
        self::assertSame(1, $worker->run(new WorkerLimits())->unitsDone);
        self::assertCount(1, $completion->calls);
        self::assertStringContainsString('Lydia', $completion->promptText(0));
    }

    /**
     * An NPC near the player waits for its scheduled run, but Run now runs it anyway, once.
     */
    public function testRunNowIgnoresThePlayersPresence(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $this->addPosition($this->lydia, 9 * self::HOUR, true);
        $worker = $this->worker(FakeTextCompletion::always(self::ANSWER));
        self::assertSame(0, $worker->pendingUnits());

        $manager = BglManager::createDefault();
        $task = $manager->requestRun(self::PLAYTHROUGH, $this->lydia);
        self::assertTrue($task['created']);
        self::assertSame(['task_id' => $task['task_id'], 'created' => false], $manager->requestRun(self::PLAYTHROUGH, $this->lydia));
        self::assertSame(1, $worker->pendingUnits());

        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertSame(1, $this->database->count('core_bgl_task', "state = 'done'"));
        self::assertSame(1, $this->database->count('core_bgl_run', "trigger = 'manual'"));
        self::assertSame(0, $worker->pendingUnits());

        $journal = $manager->journal(self::PLAYTHROUGH, $this->lydia, 10);
        self::assertSame(['diary', 'thought'], array_column($journal, 'kind'));
        self::assertSame('Lydia', $journal[0]['name']);

        $overview = $manager->overview(self::PLAYTHROUGH);
        self::assertSame(['Lydia'], array_column($overview, 'name'));
        self::assertTrue($overview[0]['seen']['near_player']);
        self::assertSame(['done', 'manual', false], [$overview[0]['last_run']['status'], $overview[0]['last_run']['trigger'], $overview[0]['run_pending']]);

        $this->expectException(DomainException::class);
        $manager->requestRun(self::PLAYTHROUGH, $this->farengar);
    }

    /**
     * While the game is paused, not connected or silent, due NPCs and Run now wait without an LLM call; an older
     * game that does not know game.state runs as before.
     */
    public function testRunsWaitWhileTheGameIsPaused(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        BglManager::createDefault()->requestRun(self::PLAYTHROUGH, $this->lydia);
        $completion = FakeTextCompletion::always(self::ANSWER);
        $state = ['paused' => true];
        $worker = new BglLifeWorker(BglManager::createDefault(), completion: $completion,
            gameState: new BglGameState(static function () use (&$state): array {
                return $state instanceof \Throwable ? throw $state : $state;
            }));

        // A game paused long enough fills its call queue and answers busy instead of timing out.
        foreach ([['paused' => true], new GameTimeoutException('paused'), new GameNotConnectedException('closed'),
            new GameCallFailedException('busy', 'queue full')] as $answer) {
            $state = $answer;
            self::assertSame(0, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        }
        self::assertSame([], $completion->calls, 'no LLM call while the game cannot answer');
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'manual_run' AND state = 'pending'"));

        $state = new GameCallFailedException('unknown_method', 'older chim.dll');
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone, 'a game without game.state runs as before');
    }

    /**
     * An inception queues a run now that gets the thought as the NPC's own idea; a newer one replaces a pending one, and the run uses it once.
     */
    public function testCourierWorkerRequiresExactQueueAndDeliveryReceipts(): void
    {
        $session = '22222222-2222-4222-8222-222222222222';
        $clock = 9 * self::HOUR;
        $db = $this->database->connection;
        $db->executeStatement('UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?', [$session, self::PLAYTHROUGH]);
        \Chim\Core\DbManager\Dao\BglDAO::noteCourierCapability('2020-01-01T00:00:00+00:00');
        $this->database->addLocation($clock, 'Whiterun');
        $this->addPosition($this->lydia, $clock, true);
        $this->addPosition($this->farengar, $clock, true);
        $body = str_repeat("\u{1F4DC}", BglLifeWorker::MAX_LETTER_BODY);
        $letter = \Chim\Core\Entities\System\BglLetter::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'gamets' => $clock, 'author_character_id' => $this->lydia,
            'recipient_character_id' => null, 'title' => 'Courier fixture', 'body' => $body, 'run_id' => null,
        ]);
        $calls = 0;
        $worker = new BglLifeWorker(BglManager::createDefault(), completion: FakeTextCompletion::always(self::ANSWER), gameState: self::running(),
            courierRpc: static function (string $method, array $params) use ($letter, $body, &$calls): array {
                ++$calls;
                self::assertSame('bgl.letter.queue', $method);
                self::assertSame($letter, $params['letter_id']);
                self::assertSame($body, $params['body']);
                $reply = array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'letter_id']));
                if ($calls === 1) {
                    ++$reply['letter_id'];
                }
                return $reply + [
                    'receipt' => $calls === 3 ? 'observed' : 'queued',
                    'observed_delivery' => $calls === 3, 'courier_holding' => $calls !== 3,
                ];
            },
        );
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame(0, $this->database->count('core_bgl_letter_courier_receipt'));
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame(['queued'], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt'));
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame(['delivered', 'queued'], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt ORDER BY state'));
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame(3, $calls);
    }

    public function testCourierReceiptDoesNotReplaceTheStoredLetterAndRewinds(): void
    {
        $session = '22222222-2222-4222-8222-222222222222';
        $stale = '33333333-3333-4333-8333-333333333333';
        $db = $this->database->connection;
        $db->executeStatement('UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?', [$session, self::PLAYTHROUGH]);
        \Chim\Core\DbManager\Dao\BglDAO::noteCourierCapability('2020-01-01T00:00:00+00:00');
        $letter = \Chim\Core\Entities\System\BglLetter::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'gamets' => 1000, 'author_character_id' => $this->lydia,
            'recipient_character_id' => null, 'title' => 'Fixture letter', 'body' => 'A disposable letter.', 'run_id' => null,
        ]);
        $ack = static fn (string $load, int $gamets, string $state): bool =>
            \Chim\Core\DbManager\Dao\BglDAO::acknowledgeCourier(self::PLAYTHROUGH, $load, $letter, $gamets, $state);
        $work = static fn (string $load, int $gamets): array =>
            \Chim\Core\DbManager\Dao\BglDAO::courierWork(self::PLAYTHROUGH, $load, $gamets, 5);
        self::assertSame([], $work($stale, 1100));
        self::assertSame([], $work($session, 999));
        self::assertSame([['id' => $letter, 'author_character_id' => $this->lydia, 'title' => 'Fixture letter', 'body' => 'A disposable letter.', 'queued' => false]], $work($session, 1000));
        self::assertFalse($ack($session, 1100, 'delivered'));
        self::assertFalse($ack($stale, 1200, 'queued'));
        self::assertTrue($ack($session, 1200, 'queued'));
        self::assertFalse($ack($session, 1200, 'queued'));
        self::assertTrue($ack($session, 1300, 'delivered'));
        self::assertSame([], $work($session, 1300));
        self::assertSame('stored', $db->fetchOne('SELECT delivery FROM core_bgl_letter WHERE id = ?', [$letter]));
        $journal = BglManager::createDefault();
        self::assertSame('delivered', $journal->journal(self::PLAYTHROUGH, $this->lydia, 5)[0]['courier_state']);
        \Chim\Core\DbManager\Dao\PlaythroughDAO::restoreLoad(self::PLAYTHROUGH, 1200, null, $stale);
        self::assertSame(['queued'], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ?', [$letter]));
        self::assertSame('Fixture letter', $db->fetchOne('SELECT title FROM core_bgl_letter WHERE id = ?', [$letter]));
        $second = \Chim\Core\Entities\System\BglLetter::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'gamets' => 1050, 'author_character_id' => $this->lydia,
            'recipient_character_id' => null, 'title' => 'Second fixture letter', 'body' => 'Still stored.', 'run_id' => null,
        ]);
        self::assertSame([$letter, $second], array_column($work($stale, 1200), 'id'));
        self::assertSame([true, false], array_column($work($stale, 1200), 'queued'));
        $entries = array_column($journal->journal(self::PLAYTHROUGH, $this->lydia, 5), null, 'id');
        self::assertSame('queued', $entries[$letter]['courier_state']);
        self::assertArrayNotHasKey('courier_state', $entries[$second]);
    }

    /**
     * A new courier handoff waits for Background Life, Send Letters and the model pause.
     * A letter from before capability stays stored. A queued receipt is read with bgl.letter.status
     * while those are off, and a receipt is saved only when that read matches. An authorized replay uses queue.
     */
    public function testCourierHonorsEnablementConsentPauseAndOlderLetters(): void
    {
        $session = '22222222-2222-4222-8222-222222222222';
        $clock = 9 * self::HOUR;
        $db = $this->database->connection;
        $db->executeStatement('UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?', [$session, self::PLAYTHROUGH]);
        $this->database->addLocation($clock, 'Whiterun');
        $this->addPosition($this->lydia, $clock, true);
        $this->addPosition($this->farengar, $clock, true);
        $calls = [];
        $mode = 'queue';
        $worker = new BglLifeWorker(BglManager::createDefault(), completion: FakeTextCompletion::always(self::ANSWER), gameState: self::running(),
            courierRpc: static function (string $method, array $params) use (&$calls, &$mode, $session): array {
                self::assertIsInt($params['letter_id']);
                $calls[] = [$method, $params['letter_id']];
                $scope = array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'letter_id']));
                if (str_starts_with($mode, 'status')) {
                    self::assertSame('bgl.letter.status', $method);
                    self::assertSame(['playthrough_id', 'session_id', 'letter_id'], array_keys($params));
                    self::assertSame(self::PLAYTHROUGH, $params['playthrough_id']);
                    self::assertSame($session, $params['session_id']);
                    self::assertArrayNotHasKey('title', $params);
                    self::assertArrayNotHasKey('body', $params);
                    if ($mode === 'status-wrong-id') {
                        $scope['letter_id'] = $params['letter_id'] + 1;

                        return $scope + ['receipt' => 'observed', 'observed_delivery' => true, 'courier_holding' => false];
                    }
                    if ($mode === 'status-not-held') {
                        return $scope + ['receipt' => 'queued', 'observed_delivery' => false, 'courier_holding' => false];
                    }
                    if ($mode === 'status-observed') {
                        return $scope + ['receipt' => 'observed', 'observed_delivery' => true, 'courier_holding' => false];
                    }

                    return $scope + ['receipt' => 'queued', 'observed_delivery' => false, 'courier_holding' => true];
                }
                self::assertSame('bgl.letter.queue', $method);
                self::assertArrayHasKey('title', $params);
                self::assertArrayHasKey('body', $params);
                $observed = $mode === 'queue-observed';

                return $scope + [
                    'receipt' => $observed ? 'observed' : 'queued',
                    'observed_delivery' => $observed,
                    'courier_holding' => !$observed,
                ];
            },
        );
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([], $calls);
        $old = \Chim\Core\Entities\System\BglLetter::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'gamets' => $clock, 'author_character_id' => $this->lydia,
            'recipient_character_id' => null, 'title' => 'Old letter', 'body' => 'Written earlier.', 'run_id' => null,
        ]);
        $db->executeStatement("UPDATE core_bgl_letter SET created_at = '2019-01-01T00:00:00+00' WHERE id = ?", [$old]);
        $live = \Chim\Core\Entities\System\BglLetter::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'gamets' => $clock, 'author_character_id' => $this->lydia,
            'recipient_character_id' => null, 'title' => 'New letter', 'body' => 'Written after.', 'run_id' => null,
        ]);
        $config = new ConfigManager();
        $config->set(ConfigManager::BGL_LLM_ENABLED, false);
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([], $calls);
        $config->set(ConfigManager::BGL_LLM_ENABLED, true);
        $this->setNpc($this->lydia, ['bgl.letters' => false]);
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([], $calls);
        $this->setNpc($this->lydia, ['bgl.letters' => true, 'bgl.enabled' => false]);
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([], $calls);
        $this->setNpc($this->lydia, ['bgl.enabled' => true]);
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([['bgl.letter.queue', $live]], $calls);
        self::assertSame('stored', $db->fetchOne('SELECT delivery FROM core_bgl_letter WHERE id = ?', [$live]));
        self::assertSame(['queued'], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ?', [$live]));
        self::assertSame([], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ?', [$old]));
        $config->set(ConfigManager::BGL_LLM_ENABLED, false);
        $mode = 'status-queued';
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([['bgl.letter.queue', $live], ['bgl.letter.status', $live]], $calls);
        self::assertSame(['queued'], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ? ORDER BY state', [$live]));
        $this->setNpc($this->lydia, ['bgl.letters' => false]);
        $mode = 'status-wrong-id';
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame('bgl.letter.status', $calls[2][0]);
        self::assertSame(['queued'], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ? ORDER BY state', [$live]));
        $this->setNpc($this->lydia, ['bgl.letters' => true, 'bgl.enabled' => false]);
        $mode = 'status-not-held';
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame('bgl.letter.status', $calls[3][0]);
        self::assertSame(['queued'], $db->fetchFirstColumn('SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ? ORDER BY state', [$live]));
        $this->setNpc($this->lydia, ['bgl.letters' => false]);
        $mode = 'status-observed';
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame('bgl.letter.status', $calls[4][0]);
        self::assertSame(['delivered', 'queued'], $db->fetchFirstColumn(
            'SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ? ORDER BY state',
            [$live]
        ));
        $this->setNpc($this->lydia, ['bgl.letters' => true, 'bgl.enabled' => true]);
        $config->set(ConfigManager::BGL_LLM_ENABLED, true);
        $mode = 'queue-observed';
        $worker->run(new WorkerLimits(1, 60));
        self::assertCount(5, $calls);
        self::assertTrue(\Chim\Core\DbManager\Dao\BglDAO::acknowledgeCourier(self::PLAYTHROUGH, $session, $old, $clock, 'queued'));
        $mode = 'queue';
        $calls = [];
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([['bgl.letter.queue', $old]], $calls);
        $db->executeStatement('DELETE FROM core_bgl_letter_courier_receipt WHERE letter_id = ? AND gamets >= ?', [$old, $clock]);
        $calls = [];
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame([], $calls);
        self::assertSame('Written earlier.', $db->fetchOne('SELECT body FROM core_bgl_letter WHERE id = ?', [$old]));
        self::assertSame('stored', $db->fetchOne('SELECT delivery FROM core_bgl_letter WHERE id = ?', [$old]));
    }

    /**
     * Loot permission alone cannot make a nonparticipant take items.
     */
    public function testLootConsentAloneCannotAuthorizeTransfer(): void
    {
        $this->verifyEncounterLoot(false);
    }

    /** A repeated pass must consume the one exact transfer receipt. */
    public function testWinnerTakesOneReservedStackOnce(): void
    {
        $this->verifyEncounterLoot(true);
    }

    /** Run the same proposal with and without the required participation rules. */
    private function verifyEncounterLoot(bool $participate): void
    {
        $session = '22222222-2222-4222-8222-222222222222';
        $clock = 9 * self::HOUR;
        $db = $this->database->connection;
        $db->executeStatement('UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?', [$session, self::PLAYTHROUGH]);
        (new \Chim\Managers\ReferenceResolver\LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable()
        );
        foreach ([$this->lydia => '000A2C94', $this->farengar => '0001A67E'] as $id => $ref) {
            $db->executeStatement('UPDATE core_npc_actor SET refid = ? WHERE character_id = ?', [$ref, $id]);
            $this->addPosition($id, $clock, true);
        }
        $this->setNpc($this->lydia, [
            'bgl.encounter.loot' => true, 'bgl.encounter.participate' => $participate, 'bgl.encounter.initiate' => true,
        ]);
        $this->setNpc($this->farengar, ['bgl.encounter.participate' => $participate]);
        // The scheduled decision that reserved this fight has already consumed its slot.
        \Chim\Core\Entities\System\BglRun::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'character_id' => $this->lydia, 'gamets' => $clock, 'slot' => 1,
            'mode' => 'standard', 'trigger' => 'schedule', 'status' => 'done', 'thought' => 'A fight.', 'error' => null,
        ]);
        $this->database->addLocation($clock, 'Whiterun');
        $ledger = new \Chim\Core\DbManager\Dao\BglEncounterDAO($db);
        $actors = [
            ['character_id' => $this->lydia, 'side' => 'aggressor', 'intended_outcome' => 'unhurt'],
            ['character_id' => $this->farengar, 'side' => 'defender', 'intended_outcome' => 'incapacitated'],
        ];
        $encounter = $ledger->reserveOutcome(self::PLAYTHROUGH, $session, $clock, $this->lydia, $this->farengar, 'victory', 'aggressor', $actors)['encounter'];
        $key = $encounter['encounter_key'];
        $operation = $encounter['outcome_operation_id'];
        foreach (['resolve', 'dispatch_outcome'] as $gate) {
            $ledger->advance(self::PLAYTHROUGH, $session, $key, $operation, $gate, $clock);
        }
        foreach ($actors as $actor) {
            $outcome = $actor['intended_outcome'];
            $ledger->acknowledgeOutcome(self::PLAYTHROUGH, $session, $key, $operation, 'apply_outcome', $actor['character_id'], 'applied', $outcome, $outcome, $clock);
        }
        $completion = FakeTextCompletion::always(json_encode([
            'encounter_id' => $key, 'transfers' => [[
                'source_refid' => '0001A67E', 'recipient_refid' => '000A2C94', 'itemid' => 'skyrim.esm:0001397E', 'count' => 1,
            ]],
        ], JSON_THROW_ON_ERROR));
        $reads = 0;
        $transfers = 0;
        $worker = new BglLifeWorker(BglManager::createDefault(), completion: $completion, gameState: self::running(),
            encounterRpc: static function (string $method, array $params) use ($clock, &$reads, &$transfers): array {
                if ($method === 'bgl.encounter.loot') {
                    ++$transfers;
                    self::assertTrue($params['allowed']);
                    self::assertSame(['plugin' => 'skyrim.esm', 'baseid' => '0001397E'], $params['item']);
                    return array_diff_key($params, ['count' => true]) + [
                        'gamets' => $clock,
                        'status' => 'applied', 'repeat' => false,
                        'requested_count' => $params['count'], 'applied_count' => $params['count'],
                        'source_count' => ['before' => $params['count'], 'after' => 0],
                        'recipient_count' => ['before' => 0, 'after' => $params['count']],
                    ];
                }
                ++$reads;
                self::assertSame('bgl.encounter.observe', $method);
                return array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'request_id'])) + [
                    'gamets' => $clock, 'actors' => array_map(static fn (array $actor): array => $actor + [
                        'status' => 'observed', 'rid' => $actor['refid'], 'in_party' => false, 'is_dead' => false, 'equipment' => [],
                        'inventory' => ['gold' => 0, 'truncated' => false, 'items' => $actor['refid'] !== '0001A67E' ? [] : [[
                            'plugin' => 'skyrim.esm', 'base_id' => '0001397E', 'name' => 'Sword', 'count' => 1,
                            'equipped' => false, 'is_quest_item' => false,
                        ]]],
                    ], $params['actors']),
                ];
            },
        );
        $worker->run(new WorkerLimits(1, 60));
        if ($participate) {
            self::assertSame(2, $reads);
            self::assertSame('loot_pending', $db->fetchOne('SELECT state FROM core_bgl_encounter'));
            $worker->run(new WorkerLimits(1, 60));
            $worker->run(new WorkerLimits(1, 60));
            self::assertSame(1, $transfers);
            self::assertSame('complete', $db->fetchOne('SELECT state FROM core_bgl_encounter'));
            return;
        }
        self::assertSame(0, $reads);
        self::assertSame(0, $transfers);
        self::assertSame([], $completion->calls);
        self::assertSame('not_available', $db->fetchOne('SELECT loot_status FROM core_bgl_encounter'));
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM core_bgl_encounter_loot'));
    }

    public function testOptedInPairReservesAndAppliesEncounter(): void
    {
        $session = '22222222-2222-4222-8222-222222222222';
        $clock = 9 * self::HOUR;
        $db = $this->database->connection;
        $db->executeStatement('UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?', [$session, self::PLAYTHROUGH]);
        (new \Chim\Managers\ReferenceResolver\LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]], new DateTimeImmutable()
        );
        foreach ([$this->lydia => '000A2C94', $this->farengar => '0001A67E'] as $id => $ref) {
            $db->executeStatement('UPDATE core_npc_actor SET refid = ? WHERE character_id = ?', [$ref, $id]);
            $this->setNpc($id, ['bgl.encounter.participate' => true, 'bgl.encounter.initiate' => $id === $this->lydia]);
        }
        $this->database->addLocation($clock, 'Whiterun');
        $this->addPosition($this->farengar, $clock, true);
        $this->addPosition($this->lydia, $clock, true);
        $completion = new FakeTextCompletion(fn (int $call): string => json_encode($call === 1 ? [
            'diary' => 'Ignore away tasks while nearby.', 'thought' => 'An argument starts.', 'action' => ['name' => 'attack_npc', 'character_id' => $this->farengar],
        ] : [
            'result' => 'draw', 'winning_side' => 'none',
            'participants' => [
                ['refid' => '000A2C94', 'side' => 'aggressor', 'outcome' => 'unhurt'],
                ['refid' => '0001A67E', 'side' => 'defender', 'outcome' => 'unhurt'],
            ],
        ], JSON_THROW_ON_ERROR));
        $calls = [];
        $worker = new BglLifeWorker(
            BglManager::createDefault(), completion: $completion,
            gameState: new BglGameState(static fn (string $method): array => $method === 'bgl.position.get'
                ? ['samples' => [['loaded' => true]], 'missing' => []] : ['paused' => false]),
            encounterRpc: static function (string $method, array $params) use (&$calls, $clock): array {
                $calls[] = $method;
                if ($method === 'bgl.encounter.apply') {
                    self::assertTrue($params['allowed']);
                    self::assertNotSame($params['actor'], $params['other']);
                    return array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'operation_id', 'actor', 'other', 'observation_id'])) + [
                        'gamets' => $clock,
                        'intended_outcome' => 'unhurt', 'applied_outcome' => 'unhurt', 'status' => 'applied', 'reason' => null,
                        'downgraded' => false, 'repeat' => false, 'mutated' => false, 'dead' => false,
                    ];
                }

                return array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'request_id'])) + [
                    'gamets' => $clock,
                    'actors' => array_map(static fn (array $actor, int $index): array => $actor + [
                        'status' => 'observed', 'rid' => $actor['refid'], 'anchor_distance' => 35.0 * $index,
                        'is_dead' => false, 'is_essential' => false, 'is_protected' => false, 'in_party' => false,
                        'inventory' => ['items' => [], 'gold' => 0, 'truncated' => false], 'equipment' => [],
                    ], $params['actors'], array_keys($params['actors'])),
                ];
            },
        );
        self::assertSame(1, $worker->run(new WorkerLimits(1, 60))->unitsDone);
        self::assertStringContainsString('attack_npc', $completion->promptText(0));
        self::assertSame(0, $this->database->count('core_npc_diary'));
        self::assertSame(['bgl.encounter.observe', 'bgl.encounter.observe'], $calls);
        self::assertSame('resolving', $db->fetchOne('SELECT state FROM core_bgl_encounter'));
        $worker->run(new WorkerLimits(1, 60));
        self::assertSame(['bgl.encounter.apply', 'bgl.encounter.apply'], array_slice($calls, 2, 2));
        self::assertSame('applied', $db->fetchOne('SELECT state FROM core_bgl_encounter'));
        $entries = BglManager::createDefault()->journal(self::PLAYTHROUGH, $this->farengar, 10);
        self::assertContains('encounter', array_column($entries, 'kind'));
    }

    public function testInceptionDrivesTheNextRun(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $this->addPosition($this->lydia, 9 * self::HOUR, true);
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = $this->worker($completion);
        $manager = BglManager::createDefault();
        self::assertSame(0, $worker->pendingUnits());

        $first = $manager->requestInception(self::PLAYTHROUGH, $this->lydia, 'Sell the gems.');
        $second = $manager->requestInception(self::PLAYTHROUGH, $this->lydia, "  I should   visit\nRiverwood. ");
        self::assertSame($first['task_id'], $second['task_id'], 'one queued run');
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'inception' AND state = 'cancelled'"));
        self::assertSame('I should visit Riverwood.', $manager->overview(self::PLAYTHROUGH)[0]['inception']);
        self::assertSame(1, $worker->pendingUnits());

        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        $prompt = $completion->promptText(0);
        self::assertStringContainsString('A thought has taken hold of Lydia', $prompt);
        self::assertStringContainsString('"I should visit Riverwood."', $prompt);
        self::assertStringNotContainsString('Sell the gems.', $prompt);
        $runId = (int) $this->database->connection->fetchOne('SELECT id FROM core_bgl_run');
        $task = $this->database->connection->fetchAssociative("SELECT state, args FROM core_bgl_task WHERE id = :id", ['id' => $second['inception_id']]);
        self::assertSame('done', $task['state']);
        self::assertSame($runId, json_decode($task['args'], true)['run_id']);
        self::assertNull($manager->overview(self::PLAYTHROUGH)[0]['inception']);
        $journal = $manager->journal(self::PLAYTHROUGH, $this->lydia, 10);
        self::assertSame(['diary', 'thought', 'inception', 'inception'], array_column($journal, 'kind'));
        self::assertSame(['done', 'cancelled'], array_column(array_slice($journal, 2), 'status'));

        // It is used once: the next run has no inception.
        $manager->requestRun(self::PLAYTHROUGH, $this->lydia);
        $worker->run(new WorkerLimits(5, 60));
        self::assertStringNotContainsString('A thought has taken hold', $completion->promptText(1));
    }

    /**
     * An inception must be a text on a roster NPC; an invalid answer leaves it pending for the next run.
     */
    public function testInceptionChecksAndSurvivesAnInvalidAnswer(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $manager = BglManager::createDefault();
        foreach (['   ', str_repeat('x', BglManager::MAX_INCEPTION + 1)] as $text) {
            try {
                $manager->requestInception(self::PLAYTHROUGH, $this->lydia, $text);
                self::fail('an empty or too long thought is refused');
            } catch (InvalidArgumentException) {
            }
        }
        try {
            $manager->requestInception(self::PLAYTHROUGH, $this->farengar, 'Go home.');
            self::fail('an NPC off the roster is refused');
        } catch (DomainException $exception) {
            self::assertSame('not_on_roster', $exception->getMessage());
        }
        self::assertSame(0, $this->database->count('core_bgl_task', "kind = 'inception'"));

        $manager->requestInception(self::PLAYTHROUGH, $this->lydia, 'Go home.');
        $this->worker(FakeTextCompletion::always('I would rather not.'))->run(new WorkerLimits(5, 60));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'inception' AND state = 'pending'"));
    }

    /**
     * An unusable answer is stored as invalid, the NPC waits, and its slot stays open.
     */
    public function testInvalidAnswerKeepsTheSlotOpen(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $worker = $this->worker(FakeTextCompletion::always('I would rather not.'));

        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame(0, $report->unitsDone);
        self::assertSame(1, $this->database->count('core_bgl_run', "status = 'invalid'"));
        self::assertSame(1, $this->database->count('core_worker_unit', "worker = 'bgl-life' AND unit_key = :key", ['key' => "npc:{$this->lydia}"]));
        self::assertSame(0, $worker->pendingUnits());
        self::assertSame(0, $this->database->count('core_context_event', "event_type = 'bgl.thought'"));
    }

    /**
     * A detached daily NPC may write to the player too: Send Letters is the only switch.
     */
    public function testDetachedNpcsWriteLetters(): void
    {
        $this->setNpc($this->lydia, ['bgl.enabled' => false]);
        $this->database->addLine(10 * self::HOUR, $this->farengar, 'Welcome to Dragonsreach.');
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::LETTER);
        $this->worker($completion)->run(new WorkerLimits(5, 60));

        self::assertStringContainsString('Most days there is no letter.', $completion->promptText(0));
        self::assertStringNotContainsString('new_orders', $completion->promptText(0));
        self::assertSame(1, $this->database->count('core_bgl_run', "mode = 'daily' AND status = 'done'"));
        self::assertSame(1, $this->database->count('core_bgl_letter', 'author_character_id = ' . $this->farengar));
    }

    /**
     * A companion daily NPC may write a letter to the player.
     */
    public function testCompanionsWriteLetters(): void
    {
        $this->setNpc($this->lydia, ['bgl.enabled' => false]);
        $this->setNpc($this->farengar, ['bgl.relation' => 'companion']);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::LETTER);
        $this->worker($completion)->run(new WorkerLimits(5, 60));

        self::assertStringContainsString('"letter"', $completion->promptText(0));
        self::assertStringContainsString('Most days there is no letter.', $completion->promptText(0));
        $letter = $this->database->connection->fetchAssociative('SELECT * FROM core_bgl_letter');
        self::assertSame([$this->farengar, null, 'News', 'stored'],
            [(int) $letter['author_character_id'], $letter['recipient_character_id'], $letter['title'], $letter['delivery']]);
    }

    /**
     * A companion's prompt has its recent history, and the last talk with the player leaves it like in a dialogue.
     */
    public function testCompanionHistoryFollowsTheDialogueWindow(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->setNpc($this->lydia, ['bgl.relation' => 'companion', 'context.max_events' => 2]);
        $this->database->addLine(8 * self::HOUR, $this->lydia, 'I am sworn to carry your burdens.');
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = $this->worker($completion);

        $worker->run(new WorkerLimits(5, 60));
        self::assertStringContainsString('Lydia: I am sworn to carry your burdens.', $completion->promptText(0));

        // Two more thoughts fill the window of 2 events: the line is no longer there.
        foreach ([17, 25] as $hour) {
            $this->database->addLocation($hour * self::HOUR, 'Whiterun');
            $worker->run(new WorkerLimits(5, 60));
        }
        self::assertCount(3, $completion->calls);
        self::assertStringNotContainsString('I am sworn to carry your burdens.', $completion->promptText(2));
        self::assertStringContainsString('Lydia thought, alone', $completion->promptText(2));
    }

    /**
     * A detached NPC's prompt has the events it was present for too, such as its last talk with the player, and no standing orders.
     */
    public function testDetachedNpcRemembersItsLastTalk(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->setNpc($this->lydia, ['bgl.relation' => 'detached']);
        $this->database->addLine(8 * self::HOUR, $this->lydia, 'I am sworn to carry your burdens.');
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $completion = FakeTextCompletion::always(self::ANSWER);

        $this->worker($completion)->run(new WorkerLimits(5, 60));
        self::assertStringContainsString('Lydia: I am sworn to carry your burdens.', $completion->promptText(0));
        self::assertStringNotContainsString('new_orders', $completion->promptText(0));
    }

    /**
     * A companion keeps the standing orders it reads in its history across a save and load, and closes them when done.
     */
    public function testCompanionsKeepStandingOrders(): void
    {
        $this->setNpc($this->lydia, ['bgl.enabled' => false]);
        $this->setNpc($this->farengar, ['bgl.relation' => 'companion']);
        $this->database->addLine(10 * self::HOUR, $this->farengar, 'I will sell your gems at the market.');
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $orderId = fn (): int => (int) $this->database->connection->fetchOne("SELECT id FROM core_bgl_task WHERE kind = 'order'");
        $completion = new FakeTextCompletion(fn (int $call): string => $call === 1
            ? '{"thought": "Gems.", "new_orders": ["Sell the gems at the Whiterun market.", "sell the gems at the whiterun market."]}'
            : '{"thought": "Sold.", "done_orders": [' . $orderId() . ', 999]}');
        $worker = $this->worker($completion);

        $worker->run(new WorkerLimits(5, 60));
        self::assertStringContainsString('# Standing orders', $completion->promptText(0));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'order' AND state = 'pending'"));

        $this->database->save(31 * self::HOUR);
        $this->database->load(31 * self::HOUR);
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'order' AND state = 'pending'"));

        $this->database->addLocation(60 * self::HOUR, 'Whiterun');
        $worker->run(new WorkerLimits(5, 60));
        self::assertCount(2, $completion->calls);
        self::assertStringContainsString($orderId() . '. Sell the gems at the Whiterun market.', $completion->promptText(1));
        self::assertSame(0, $this->database->count('core_bgl_task', "kind = 'order' AND state = 'pending'"));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'order' AND state = 'done'"));
    }

    /**
     * With an economy, an order to buy or sell is not closed by done_orders alone: the model is told only the deal closes
     * it, and other orders still close as before.
     */
    public function testTradeOrdersCloseOnlyThroughADeal(): void
    {
        $this->setNpc($this->lydia, ['bgl.enabled' => false]);
        $this->setNpc($this->farengar, ['bgl.relation' => 'companion', 'bgl.schedule' => 'standard', 'bgl.economy' => 'simulate']);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $buy = BglTask::addOrder(self::PLAYTHROUGH, $this->farengar, 20 * self::HOUR, 'Buy iron ingots from Adrianne Avenicci.');
        $watch = BglTask::addOrder(self::PLAYTHROUGH, $this->farengar, 20 * self::HOUR, 'Look after the house.');
        $completion = FakeTextCompletion::always('{"thought": "I have the ingots.", "done_orders": [' . $buy . ', ' . $watch . ']}');

        $worker = new BglLifeWorker(BglManager::createDefault(), completion: $completion,
            inventoryReader: static fn (int $id): array => ['gold' => 100, 'items' => []], gameState: self::running(),
            merchants: new BglMerchants(callGame: static fn (): array => ['merchants' => []]));
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);

        self::assertStringContainsString('only the deal closes it', $completion->promptText(0));
        self::assertSame([$buy], array_column(BglTask::findOpenOrders(self::PLAYTHROUGH, $this->farengar), 'id'), 'the house order closed, the purchase did not');
        self::assertTrue(BglLifeWorker::isTradeOrder('Vende las pieles en Riften.'));
        self::assertFalse(BglLifeWorker::isTradeOrder('Look after the house.'));
    }

    /**
     * With the economy simulated, a standard NPC sees its job, gold and what it can sell, and its work and sales
     * go to the ledger at the server's numbers; an equipped item cannot be sold, and the journal shows each deal.
     */
    public function testEconomySimulatesWorkAndSales(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->setNpc($this->lydia, ['bgl.economy' => 'simulate', 'bgl.job' => 'smith']);
        $answers = [
            1 => '{"thought": "To the forge.", "action": {"name": "work", "reason": "rent"}}',
            2 => '{"thought": "Ingots sell well.", "action": {"name": "sell", "item": "iron ingot", "count": 3, "price": 9999}}',
            3 => '{"thought": "My sword?", "action": {"name": "sell", "item": "Steel Sword", "count": 1}}',
        ];
        $completion = new FakeTextCompletion(static fn (int $call): string => $answers[$call]);
        $inventory = ['gold' => 100, 'truncated' => false, 'items' => [
            ['rid' => '0005ACE4', 'name' => 'Iron Ingot', 'count' => 5, 'value' => 7, 'equipped' => false, 'type' => 'MISC'],
            ['rid' => '00013989', 'name' => 'Steel Sword', 'count' => 1, 'value' => 45, 'equipped' => true, 'type' => 'WEAP'],
        ]];
        $worker = $this->economyWorker($completion, static fn (int $id): array => $inventory);

        foreach ([9, 17, 25] as $hour) {
            $this->database->addLocation($hour * self::HOUR, 'Whiterun');
            $worker->run(new WorkerLimits(5, 60));
        }

        self::assertCount(3, $completion->calls);
        self::assertStringContainsString("Lydia's job: works at the forge.", $completion->promptText(0));
        self::assertStringContainsString('Lydia has 100 gold.', $completion->promptText(0));
        self::assertStringContainsString('- Iron Ingot x5', $completion->promptText(0));
        self::assertStringNotContainsString('Steel Sword', $completion->promptText(0));
        self::assertStringContainsString('"action"', $completion->promptText(0));
        self::assertStringContainsString('Lydia worked a shift and earned 30 gold.', $completion->promptText(1));
        $rows = $this->database->connection->fetchAllAssociative(
            'SELECT action, status, item_name, count, unit_price, gold_delta, gold_before, refusal, reason FROM core_bgl_ledger ORDER BY id'
        );
        self::assertSame([
            ['work', 'simulated', null, null, null, 30, 100, null, 'rent'],
            // The gold shown includes the simulated shift before it: 100 from the game, 30 earned.
            ['sell', 'simulated', 'Iron Ingot', 3, 3, 9, 130, null, null],
            ['sell', 'refused', 'Steel Sword', 1, null, 0, 139, 'equipped', null],
        ], array_map(static fn (array $row): array => [$row['action'], $row['status'], $row['item_name'],
            $row['count'] === null ? null : (int) $row['count'], $row['unit_price'] === null ? null : (int) $row['unit_price'],
            (int) $row['gold_delta'], (int) $row['gold_before'], $row['refusal'], $row['reason']], $rows));

        $deals = array_values(array_filter(
            BglManager::createDefault()->journal(self::PLAYTHROUGH, null, 50),
            static fn (array $entry): bool => $entry['kind'] === 'deal'
        ));
        self::assertSame('Lydia wanted to sell 1 Steel Sword, but could not (equipped).', $deals[0]['text']);
        self::assertSame('Lydia sold 3 Iron Ingot at the market for 9 gold.', $deals[1]['text']);
        $overview = BglManager::createDefault()->overview(self::PLAYTHROUGH);
        self::assertSame(['simulate', 'smith', false], [$overview[0]['economy'], $overview[0]['job'], $overview[0]['trading_suspended']]);
    }

    /**
     * bgl.auto_actions is an NPC boolean, on when unset. Off, and an on that arrives after a passive prompt, store no
     * new movement or deal. Diary still stores, a buy order stays open until a deal, and another order can still finish.
     */
    public function testAutoActionsGrantMustHoldForThePromptAndPublish(): void
    {
        $definition = array_column((new ConfigManager())->definitions(), null, 'key')[ConfigManager::BGL_AUTO_ACTIONS];
        self::assertSame('bool', $definition['type']);
        self::assertTrue($definition['default']);
        self::assertSame([ConfigManager::SCOPE_NPC], $definition['scopes']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $settings = ['bgl.economy' => 'simulate', 'bgl.job' => 'smith', 'bgl.control' => 'drive', 'bgl.relation' => 'companion'];
        $this->setNpc($this->lydia, $settings);
        $buy = BglTask::addOrder(self::PLAYTHROUGH, $this->lydia, self::HOUR, 'Buy iron ingots from Adrianne.');
        $watch = BglTask::addOrder(self::PLAYTHROUGH, $this->lydia, self::HOUR, 'Look after the house.');
        Database::getEntityManager()->clear();
        $reads = 0;
        $completion = new FakeTextCompletion(function (int $call) use ($settings, $buy, $watch): string {
            if ($call === 1 || $call === 2) {
                $this->setNpc($this->lydia, $settings + ['bgl.auto_actions' => $call === 2]);
            }
            // The sale at 25h is followed by a chained decision: Lydia stays to rest.
            if ($call === 4) {
                return '{"action": {"name": "stay", "intent": "relax", "reason": "done selling"}}';
            }

            return '{"thought": "To the forge.", "diary": "I sharpened my tools.", "done_orders": ['
                . $buy . ', ' . $watch . '], "action": {"name": "sell", "item": "Iron Ingot", "count": 1, "reason": "rent"}}';
        });
        $worker = $this->economyWorker($completion, function (int $id) use (&$reads): array {
            $reads++;

            return ['gold' => 100, 'items' => [['rid' => '0005ACE4', 'name' => 'Iron Ingot', 'count' => 3, 'value' => 7, 'equipped' => false, 'type' => 'MISC']], 'truncated' => false];
        });
        foreach ([9, 17, 25] as $hour) {
            $this->database->addLocation($hour * self::HOUR, 'Whiterun');
            self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
            self::assertSame($hour === 25 ? 1 : 0, $this->database->count('core_bgl_ledger'));
        }

        self::assertStringContainsString('"action"', $completion->promptText(0));
        self::assertStringNotContainsString('"action"', $completion->promptText(1));
        self::assertSame(2, $reads, 'only the two prompts that offer an action read the inventory');
        self::assertStringContainsString('"action"', $completion->promptText(2));
        // One diary entry a game day: the runs at 9h and 25h write one, the one at 17h is told not to.
        self::assertSame(2, $this->database->count('core_npc_diary', "source = 'background_life'"));
        self::assertStringContainsString('no diary in this run', $completion->promptText(1));
        self::assertSame(1, $this->database->count('core_bgl_history', "action = 'stay'"), 'only the chained stay, refused here: no place known');
        self::assertSame([$buy], array_column(BglTask::findOpenOrders(self::PLAYTHROUGH, $this->lydia), 'id'));
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$watch} AND state = 'done'"));
        $lydia = array_column(BglManager::createDefault()->overview(self::PLAYTHROUGH), null, 'character_id')[$this->lydia];
        self::assertSame(['standard', 'drive', 'companion', 'simulate', 'smith'], [
            $lydia['schedule'], $lydia['control'], $lydia['relation'], $lydia['economy'], $lydia['job'],
        ]);
        self::assertNull($lydia['drive']);
    }


    /**
     * When the game cannot read the inventory the NPC may still work, but a sale is refused; daily NPCs and an
     * economy left off get no action at all.
     */
    public function testEconomyWithoutInventoryAndWhereItIsOff(): void
    {
        $this->setNpc($this->lydia, ['bgl.economy' => 'simulate']);
        $this->setNpc($this->farengar, ['bgl.economy' => 'simulate']);
        $completion = FakeTextCompletion::always('{"thought": "Hm.", "action": {"name": "sell", "item": "Iron Ingot", "count": 1}}');
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $this->economyWorker($completion, static fn (int $id): array => throw new RuntimeException('game not connected'))
            ->run(new WorkerLimits(5, 60));

        $prompts = [$completion->promptText(0), $completion->promptText(1)];
        $lydia = str_contains($prompts[0], 'Lydia') ? $prompts[0] : $prompts[1];
        $farengar = $lydia === $prompts[0] ? $prompts[1] : $prompts[0];
        self::assertStringContainsString('What Lydia carries could not be seen now.', $lydia);
        self::assertStringContainsString('Lydia has no job, so do not work.', $lydia);
        self::assertStringNotContainsString('"action"', $farengar);
        self::assertSame(1, $this->database->count('core_bgl_ledger'));
        self::assertSame(1, $this->database->count('core_bgl_ledger', "refusal = 'no_inventory' AND character_id = :id", ['id' => $this->lydia]));
    }

    /**
     * Past the hourly budget of LLM calls the worker stays idle.
     */
    public function testBudgetStopsTheWorker(): void
    {
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $this->database->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('bgl.budget.calls_per_hour', '1', NOW())"
        );
        $this->database->connection->executeStatement(
            "INSERT INTO core_llm_request_log (created_at, status, purpose, driver, model, connector_settings, request) "
            . "VALUES (NOW(), 'done', 'worker.bgl-life', 'test', 'test', '{}', '{}')"
        );
        $completion = FakeTextCompletion::always(self::ANSWER);

        $report = $this->worker($completion)->run(new WorkerLimits(5, 60));

        self::assertSame(0, $report->unitsDone);
        self::assertSame([], $completion->calls);
    }

    /**
     * The global switch pauses every model request, Run now included, and keeps the roster and queued work for later.
     */
    public function testPausedModelRequestsKeepTheRosterAndQueuedRuns(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $config = new ConfigManager();
        $config->set(ConfigManager::BGL_LLM_ENABLED, false);
        $manager = BglManager::createDefault();
        self::assertTrue($manager->requestRun(self::PLAYTHROUGH, $this->lydia)['created']);
        $completion = FakeTextCompletion::always(self::ANSWER);
        $worker = $this->worker($completion);

        self::assertSame(0, $worker->pendingUnits());
        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame(0, $report->unitsDone);
        self::assertSame([], $completion->calls);
        self::assertSame(0, $this->database->count('core_bgl_run'));
        self::assertSame(1, $this->database->count('core_bgl_task', "state <> 'done'"));
        self::assertSame(['Lydia'], array_column($manager->overview(self::PLAYTHROUGH), 'name'));

        $config->set(ConfigManager::BGL_LLM_ENABLED, true);
        self::assertSame(1, $worker->pendingUnits());
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertSame(1, $this->database->count('core_bgl_run', "trigger = 'manual'"));
    }

    /**
     * A pause set during a run keeps the answer already asked for and stops before the next NPC, which runs once it is lifted.
     */
    public function testPauseDuringARunStopsBeforeTheNextNpc(): void
    {
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $config = new ConfigManager();
        $completion = new FakeTextCompletion(static function (int $call) use ($config): string {
            if ($call === 1) {
                $config->set(ConfigManager::BGL_LLM_ENABLED, false);
            }

            return self::ANSWER;
        });
        $worker = $this->worker($completion);
        self::assertSame(2, $worker->pendingUnits());

        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame([1, 0], [$report->unitsDone, $report->unitsPending]);
        self::assertCount(1, $completion->calls);
        self::assertSame(1, $this->database->count('core_bgl_run', "status = 'done'"));
        self::assertSame(0, $worker->pendingUnits());

        $config->set(ConfigManager::BGL_LLM_ENABLED, true);
        self::assertSame(1, $worker->pendingUnits());
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertCount(2, $completion->calls);
        self::assertSame(2, $this->database->count('core_bgl_run', "status = 'done'"));
        self::assertSame(1, $this->database->count('core_bgl_run', "character_id = {$this->lydia}"));
        self::assertSame(1, $this->database->count('core_bgl_run', "character_id = {$this->farengar}"));
        self::assertSame(0, $worker->pendingUnits());
    }

    /**
     * Loading an earlier save deletes the runs, diary entries, letters, tasks and ledger rows after it.
     */
    public function testLoadDiscardsLaterInnerLife(): void
    {
        $this->setNpc($this->farengar, ['bgl.relation' => 'companion']);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $this->worker(FakeTextCompletion::always(
            '{"thought": "Hm.", "diary": "Read all day.", "letter": {"title": "Hello", "body": "Visit me."}}'
        ))->run(new WorkerLimits(5, 60));
        BglManager::createDefault()->requestRun(self::PLAYTHROUGH, $this->lydia);
        self::assertSame(2, $this->database->count('core_bgl_run'));
        BglLedger::insert(['playthrough_id' => self::PLAYTHROUGH, 'character_id' => $this->lydia, 'gamets' => 30 * self::HOUR,
            'action' => 'work', 'status' => BglLedger::SIMULATED, 'gold_delta' => 20]);

        $this->database->save(20 * self::HOUR);
        $this->database->load(20 * self::HOUR);

        foreach (['core_bgl_run', 'core_npc_diary', 'core_bgl_letter', 'core_bgl_task', 'core_bgl_ledger'] as $table) {
            self::assertSame(0, $this->database->count($table), $table);
        }
    }

    /**
     * Diary entries become private memories of their author, letters memories shared with the NPC.
     */
    public function testMemorySourcesCopyDiaryAndLetters(): void
    {
        $this->setNpc($this->lydia, ['bgl.enabled' => false]);
        $this->setNpc($this->farengar, ['bgl.relation' => 'companion']);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $this->worker(FakeTextCompletion::always(
            '{"thought": "Hm.", "diary": "Read all day.", "letter": {"title": "Hello", "body": "Visit me."}}'
        ))->run(new WorkerLimits(5, 60));

        $worker = new MemorySourcesWorker([new BglDiarySource(), new BglLetterSource()]);
        self::assertSame(2, $worker->pendingUnits());
        $worker->run(new WorkerLimits(10, 60));

        $diary = $this->database->connection->fetchAssociative("SELECT * FROM core_memory WHERE source_type = 'npc_diary'");
        self::assertSame($this->farengar, (int) $diary['owner_character_id']);
        self::assertStringContainsString('Read all day.', $diary['text']);
        $letter = $this->database->connection->fetchAssociative("SELECT * FROM core_memory WHERE source_type = 'bgl_letter'");
        self::assertNull($letter['owner_character_id']);
        self::assertSame([$this->farengar], json_decode($letter['character_ids'], true));
        self::assertStringContainsString('Visit me.', $letter['text']);
        self::assertSame(0, $worker->pendingUnits());
    }

    /**
     * A position sample newer than the newest context event moves the slot on.
     */
    public function testPositionsAdvanceGameTime(): void
    {
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
        $worker = $this->worker(FakeTextCompletion::always(self::ANSWER));
        $worker->run(new WorkerLimits(5, 60));
        self::assertSame(0, $worker->pendingUnits());

        $this->addPosition($this->lydia, 17 * self::HOUR, false);

        self::assertSame(1, $worker->pendingUnits());
    }

    /**
     * A carried-out sale closes the order the model named, or else the only open selling order once everything of the
     * item is sold; a refused sale, a partial one or two selling orders close nothing.
     */
    public function testSaleClosesItsOrder(): void
    {
        $orders = [['id' => 3, 'text' => 'Sell the gems to Belethor in Whiterun.'], ['id' => 4, 'text' => 'Look after the house.']];
        $sale = ['action' => 'sell', 'status' => BglLedger::SIMULATED, 'count' => 5, 'item_count_before' => 5];
        self::assertSame(3, BglLifeWorker::soldOrder($sale, null, $orders));
        self::assertSame(4, BglLifeWorker::soldOrder($sale, 4, $orders));
        self::assertNull(BglLifeWorker::soldOrder($sale, 9, $orders));
        self::assertNull(BglLifeWorker::soldOrder(['status' => BglLedger::REFUSED] + $sale, null, $orders));
        self::assertNull(BglLifeWorker::soldOrder(['count' => 2] + $sale, null, $orders));
        self::assertNull(BglLifeWorker::soldOrder($sale, null, [...$orders, ['id' => 5, 'text' => 'Vende las pieles en Riften.']]));
        // A purchase fulfils the only buying order that names what was bought.
        $buyOrders = [['id' => 6, 'text' => 'Buy iron ingots from Adrianne Avenicci.'], ['id' => 7, 'text' => 'Look after the house.']];
        $purchase = ['action' => 'buy', 'status' => BglLedger::PROPOSED, 'count' => 2, 'item_name' => 'Iron Ingot'];
        self::assertSame(6, BglLifeWorker::soldOrder($purchase, null, $buyOrders));
        self::assertNull(BglLifeWorker::soldOrder(['item_name' => 'Steel Ingot'] + $purchase, null, $buyOrders), 'steel is not what the order asks for');
    }

    /**
     * The answer may come in a Markdown fence; texts are trimmed and cut, and a missing thought is refused.
     */
    public function testParse(): void
    {
        $parsed = BglLifeWorker::parse("```json\n{\"thought\": \"  Fine. \", \"diary\": \"\", \"letter\": {\"body\": \"Hi\"}}\n```", true, 'Lydia');
        self::assertSame(['thought' => 'Fine.', 'diary' => null, 'letter' => ['title' => 'A letter from Lydia', 'body' => 'Hi'], 'new_orders' => [], 'done_orders' => [], 'action' => null], $parsed);
        $action = '{"thought": "x", "action": {"name": " Sell ", "item": " Iron Ingot ", "count": 2, "reason": " coin "}}';
        self::assertNull(BglLifeWorker::parse($action, false, 'Lydia')['action']);
        self::assertSame(['name' => 'sell', 'item' => 'Iron Ingot', 'count' => 2, 'from' => null, 'reason' => 'coin'], BglLifeWorker::parse($action, false, 'Lydia', economy: true)['action']);
        self::assertNull(BglLifeWorker::parse('{"thought": "x", "action": {"name": "none"}}', false, 'Lydia', economy: true)['action']);
        $ordered = '{"thought": "x", "action": {"name": "sell", "item": "Garnet", "count": 5, "order": 3}}';
        self::assertSame(3, BglLifeWorker::parse($ordered, false, 'Lydia', true, [3], economy: true)['action']['order']);
        self::assertArrayNotHasKey('order', BglLifeWorker::parse($ordered, false, 'Lydia', true, [2], economy: true)['action'], 'only an open order');
        $find = '{"thought": "x", "action": {"name": "find", "npc": " Farengar ", "reason": "news"}}';
        $parsedFind = BglLifeWorker::parse($find, false, 'Lydia', drive: true)['action'];
        self::assertSame(['find', 'Farengar', 'news'], [$parsedFind['name'], $parsedFind['npc'], $parsedFind['reason']]);
        self::assertNull(BglLifeWorker::parse('{"thought": "x", "action": {"name": "find"}}', false, 'Lydia', drive: true)['action'], 'a find names someone');
        $sleep = '{"thought": "x", "action": {"name": "stay", "intent": " Sleep ", "reason": "tired"}}';
        self::assertSame('sleep', BglLifeWorker::parse($sleep, false, 'Lydia', drive: true)['action']['intent']);
        self::assertArrayNotHasKey('intent', BglLifeWorker::parse(str_replace('Sleep', 'dance', $sleep), false, 'Lydia', drive: true)['action'], 'only a known intent');
        self::assertNull(BglLifeWorker::parse('{"thought": "x", "letter": {"body": "Hi"}}', false, 'Lydia')['letter']);
        self::assertSame(BglLifeWorker::MAX_THOUGHT, mb_strlen(BglLifeWorker::parse('{"thought": "' . str_repeat('é', 1700) . '"}', false, 'L')['thought']));
        try {
            BglLifeWorker::parse('{"thought": "x"}', true, 'Lydia', letterRequired: true);
            self::fail('A required letter must be refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('the answer has no letter', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        BglLifeWorker::parse('{"diary": "no thought"}', false, 'Lydia');
    }

    /**
     * A daily companion's letter request is deduped, writes one stored letter, and leaves the scheduled slot open.
     */
    public function testLetterRequestWritesOneStoredLetter(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $manager = BglManager::createDefault();
        $task = $manager->requestLetter(self::PLAYTHROUGH, $this->lydia);
        self::assertTrue($task['created']);
        self::assertSame(['task_id' => $task['task_id'], 'created' => false], $manager->requestLetter(self::PLAYTHROUGH, $this->lydia));

        $completion = new FakeTextCompletion(static fn (int $call): string => $call === 1 ? self::LETTER : self::ANSWER);
        $worker = $this->worker($completion);
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);

        self::assertStringContainsString('letter (required)', $completion->promptText(0));
        self::assertStringContainsString('must write this letter now', $completion->promptText(0));
        self::assertStringNotContainsString('Most days there is no letter.', $completion->promptText(0));
        $letter = $this->database->connection->fetchAssociative('SELECT * FROM core_bgl_letter');
        $run = $this->database->connection->fetchAssociative("SELECT * FROM core_bgl_run WHERE trigger = 'manual'");
        $closed = $this->database->connection->fetchAssociative(
            "SELECT state, args->>'letter_id' AS letter_id, args->>'run_id' AS run_id FROM core_bgl_task WHERE id = :id",
            ['id' => $task['task_id']]
        );
        self::assertSame([$this->lydia, null, 'News', 'stored', (int) $run['id']], [
            (int) $letter['author_character_id'], $letter['recipient_character_id'], $letter['title'], $letter['delivery'], (int) $letter['run_id'],
        ]);
        self::assertSame(['done', (string) $letter['id'], (string) $run['id']], [$closed['state'], $closed['letter_id'], $closed['run_id']]);
        self::assertSame(1, $this->database->count('core_bgl_letter'));

        // The explicit request did not consume the daily slot, so the optional letter rule still runs later the same day,
        // though not within a game hour of the run before.
        self::assertSame(0, $worker->pendingUnits(), 'a scheduled run waits a game hour after the newest run');
        $this->database->addLocation(31 * self::HOUR, 'Whiterun');
        self::assertSame(1, $worker->pendingUnits());
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertStringContainsString('Most days there is no letter.', $completion->promptText(1));
        self::assertSame(1, $this->database->count('core_bgl_run', "trigger = 'schedule'"));
        self::assertSame(1, $this->database->count('core_bgl_letter'));
    }

    /**
     * Only Send Letters Off refuses a letter request: every schedule and relation may write.
     */
    public function testLetterRequestRefusesWhoMayNotWrite(): void
    {
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $manager = BglManager::createDefault();
        $this->setNpc($this->farengar, ['bgl.letters' => false]);

        try {
            $manager->requestLetter(self::PLAYTHROUGH, $this->farengar);
            self::fail('An NPC with Send Letters Off must not queue a letter.');
        } catch (DomainException $exception) {
            self::assertSame('may_not_write', $exception->getMessage());
        }
        self::assertSame(0, $this->database->count('core_bgl_task'));
        self::assertTrue(BglLifeWorker::mayWrite('standard', 'companion'));
        self::assertTrue(BglLifeWorker::mayWrite('standard', 'detached'));
        self::assertTrue(BglLifeWorker::mayWrite('daily', 'detached'));
        self::assertTrue(BglLifeWorker::mayWrite('daily', 'companion'));
    }

    /**
     * Send Letters Off after the request cancels it before any model call; a relation change no longer does.
     */
    public function testLetterRequestCancelsWhenTheNpcMayNoLongerWrite(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia);
        $this->setNpc($this->lydia, ['bgl.relation' => 'detached', 'bgl.letters' => false]);
        Database::getEntityManager()->clear();
        $completion = FakeTextCompletion::always(self::LETTER);

        $this->worker($completion)->run(new WorkerLimits(5, 60));

        self::assertSame([], $completion->calls);
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'cancelled'"));
        self::assertSame(0, $this->database->count('core_bgl_letter'));
        self::assertSame(0, $this->database->count('core_bgl_run'));
    }

    /**
     * An answer without a usable letter is invalid, the request stays pending, and the NPC waits.
     */
    public function testLetterRequestWithoutALetterStaysPending(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia);
        $worker = $this->worker(FakeTextCompletion::always('{"thought": "No letter today."}'));

        $report = $worker->run(new WorkerLimits(5, 60));

        self::assertSame(0, $report->unitsDone);
        self::assertSame(1, $this->database->count('core_bgl_run', "status = 'invalid'"));
        self::assertSame(0, $this->database->count('core_bgl_letter'));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'pending'"));
        self::assertSame(1, $this->database->count('core_worker_unit', "worker = 'bgl-life' AND unit_key = :key", ['key' => "npc:{$this->lydia}"]));
        self::assertSame(0, $worker->pendingUnits());
    }

    /**
     * One pass closes a Run now, a letter request and an inception together.
     */
    public function testLetterRequestSharesThePassWithRunNowAndInception(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $manager = BglManager::createDefault();
        $inception = $manager->requestInception(self::PLAYTHROUGH, $this->lydia, 'Write home.');
        $letter = $manager->requestLetter(self::PLAYTHROUGH, $this->lydia);
        self::assertNotSame($inception['task_id'], $letter['task_id']);
        $completion = FakeTextCompletion::always(self::LETTER);

        self::assertSame(1, $this->worker($completion)->run(new WorkerLimits(5, 60))->unitsDone);

        self::assertCount(1, $completion->calls);
        self::assertStringContainsString('Write home.', $completion->promptText(0));
        self::assertSame(0, $this->database->count('core_bgl_task', "state = 'pending'"));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'manual_run' AND state = 'done'"));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'done' AND args->>'letter_id' IS NOT NULL"));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'inception' AND state = 'done' AND args->>'run_id' IS NOT NULL"));
        self::assertSame(1, $this->database->count('core_bgl_letter'));
    }

    /**
     * A pending Run now does not replace or hide a letter request.
     */
    public function testPendingRunNowDoesNotSwallowALetterRequest(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $manager = BglManager::createDefault();
        $run = $manager->requestRun(self::PLAYTHROUGH, $this->lydia);
        $letter = $manager->requestLetter(self::PLAYTHROUGH, $this->lydia);

        self::assertTrue($run['created']);
        self::assertTrue($letter['created']);
        self::assertNotSame($run['task_id'], $letter['task_id']);
        self::assertSame(['task_id' => $letter['task_id'], 'created' => false], $manager->requestLetter(self::PLAYTHROUGH, $this->lydia));
        self::assertSame(['task_id' => $run['task_id'], 'created' => false], $manager->requestRun(self::PLAYTHROUGH, $this->lydia));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'manual_run' AND state = 'pending'"));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'pending'"));
    }

    /**
     * A letter request runs while the NPC is near the player.
     */
    public function testLetterRequestIgnoresThePlayersPresence(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $this->addPosition($this->lydia, 30 * self::HOUR, true);
        $worker = $this->worker(FakeTextCompletion::always(self::LETTER));
        self::assertSame(0, $worker->pendingUnits());

        BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia);

        self::assertSame(1, $worker->pendingUnits());
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertSame(1, $this->database->count('core_bgl_run', "trigger = 'manual'"));
        self::assertSame(1, $this->database->count('core_bgl_letter', "delivery = 'stored' AND recipient_character_id IS NULL"));
    }

    /**
     * A save or load during the model call keeps the letter and leaves the request pending.
     */
    public function testSaveDuringALetterRequestStoresNothing(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $task = BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia);
        $completion = new FakeTextCompletion(function (): string {
            $this->database->connection->executeStatement(
                'UPDATE core_timeline_control SET control_revision = control_revision + 1 WHERE control_id = 1'
            );

            return self::LETTER;
        });

        $report = $this->worker($completion)->run(new WorkerLimits(5, 60));

        self::assertSame(0, $report->unitsDone);
        self::assertGreaterThan(0, $report->unitsSkipped);
        self::assertSame(0, $this->database->count('core_bgl_letter'));
        self::assertSame(0, $this->database->count('core_bgl_run'));
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$task['task_id']} AND state = 'pending'"));
    }

    /**
     * A letter requested after the save point is discarded on load; one requested before it remains, with its letter and memory.
     */
    public function testLetterRequestFollowsTheSavePoint(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(10 * self::HOUR, 'Whiterun');
        self::assertTrue(BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia)['created']);
        $this->worker(FakeTextCompletion::always(self::LETTER))->run(new WorkerLimits(5, 60));
        (new MemorySourcesWorker([new BglLetterSource()]))->run(new WorkerLimits(10, 60));
        $this->database->save(20 * self::HOUR);

        $this->database->addLocation(30 * self::HOUR, 'Riften');
        $this->setNpc($this->lydia, ['bgl.enabled' => false]);
        $this->setNpc($this->farengar, ['bgl.enabled' => true, 'bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        self::assertTrue(BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->farengar)['created']);
        $this->worker(FakeTextCompletion::always('{"thought":"Later.","letter":{"title":"After","body":"Too late."}}'))->run(new WorkerLimits(5, 60));
        (new MemorySourcesWorker([new BglLetterSource()]))->run(new WorkerLimits(10, 60));
        self::assertSame(2, $this->database->count('core_bgl_letter'));

        $this->database->load(20 * self::HOUR);

        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND character_id = {$this->lydia} AND state = 'done'"));
        self::assertSame(0, $this->database->count('core_bgl_task', "character_id = {$this->farengar}"));
        self::assertSame(1, $this->database->count('core_bgl_letter', "author_character_id = {$this->lydia}"));
        self::assertSame(0, $this->database->count('core_bgl_letter', "author_character_id = {$this->farengar}"));
        self::assertSame(1, $this->database->count('core_memory', "source_type = 'bgl_letter'"));
    }

    /**
     * Leaving the roster cancels a pending letter request before a model call.
     */
    public function testLetterRequestCancelsWhenTheNpcLeavesTheRoster(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia);
        $this->setNpc($this->lydia, ['bgl.enabled' => false]);
        $completion = FakeTextCompletion::always(self::LETTER);

        self::assertSame(0, $this->worker($completion)->pendingUnits());
        $this->worker($completion)->run(new WorkerLimits(5, 60));

        self::assertSame([], $completion->calls);
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'cancelled'"));
        self::assertSame(0, $this->database->count('core_bgl_letter'));
    }

    /**
     * Pause and the hourly budget leave a letter request pending and make no model call.
     */
    public function testPauseAndBudgetLeaveALetterRequestPending(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $config = new ConfigManager();
        $config->set(ConfigManager::BGL_LLM_ENABLED, false);
        $task = BglManager::createDefault()->requestLetter(self::PLAYTHROUGH, $this->lydia);
        $completion = FakeTextCompletion::always(self::LETTER);
        $worker = $this->worker($completion);

        self::assertSame(0, $worker->pendingUnits());
        self::assertSame(0, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertSame([], $completion->calls);
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$task['task_id']} AND state = 'pending'"));

        $config->set(ConfigManager::BGL_LLM_ENABLED, true);
        $this->database->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('bgl.budget.calls_per_hour', '1', NOW())"
        );
        $this->database->connection->executeStatement(
            "INSERT INTO core_llm_request_log (created_at, status, purpose, driver, model, connector_settings, request) "
            . "VALUES (NOW(), 'done', 'worker.bgl-life', 'test', 'test', '{}', '{}')"
        );
        self::assertSame(0, $worker->run(new WorkerLimits(5, 60))->unitsDone);
        self::assertSame([], $completion->calls);
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$task['task_id']} AND state = 'pending'"));
    }

    /**
     * The letter route is answered before plugins, and its refusals and queue use the active playthrough only.
     */
    public function testLetterRouteContract(): void
    {
        $page = [
            'HTTP_HOST' => 'localhost',
            'HTTP_X_CHIM_REQUEST' => 'bgl-letter',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SEC_FETCH_SITE' => 'same-origin',
            'HTTP_ORIGIN' => 'http://localhost',
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/api/v1/bgl/letter',
            'QUERY_STRING' => '',
        ];
        $body = $this->letterBody(1);
        $marked = $page + ['CONTENT_LENGTH' => (string) strlen($body)];

        $get = $this->dispatchLetter(array_replace($page, ['REQUEST_METHOD' => 'GET']), '', false, []);
        self::assertFalse($get['host_built'], $get['output'] . $get['stderr']);
        self::assertSame(405, $get['status']);
        self::assertStringContainsString('Use POST.', $get['output']);

        $unmarked = $marked;
        unset($unmarked['HTTP_X_CHIM_REQUEST']);
        $forbidden = $this->dispatchLetter($unmarked, $body, false, []);
        self::assertFalse($forbidden['host_built']);
        self::assertSame(403, $forbidden['status']);
        self::assertStringContainsString('invalid_origin', $forbidden['output']);

        $query = $this->dispatchLetter($marked + ['QUERY_STRING' => 'x=1', 'REQUEST_URI' => '/api/v1/bgl/letter?x=1'], $body, false, ['x' => '1']);
        self::assertFalse($query['host_built']);
        self::assertSame(400, $query['status']);

        $bad = '{"character_id":"no"}';
        $malformed = $this->dispatchLetter($page + ['CONTENT_LENGTH' => (string) strlen($bad)], $bad, false, []);
        self::assertFalse($malformed['host_built']);
        self::assertSame(400, $malformed['status']);

        $huge = $this->dispatchLetter($page + ['CONTENT_LENGTH' => '99999'], $body, false, []);
        self::assertFalse($huge['host_built']);
        self::assertSame(413, $huge['status']);

        $missingLength = $this->dispatchLetter($page, $body, false, []);
        self::assertFalse($missingLength['host_built']);
        self::assertSame(411, $missingLength['status']);

        $other = '{"playthrough_id":"aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee","character_id":1}';
        $noPlaythrough = $this->dispatchLetter($page + ['CONTENT_LENGTH' => (string) strlen($other)], $other, true, []);
        self::assertFalse($noPlaythrough['host_built']);
        self::assertSame(409, $noPlaythrough['status']);
        self::assertStringContainsString('inactive_playthrough', $noPlaythrough['output']);

        $unknown = $this->letterBody(2147483647);
        $notOnRoster = $this->dispatchLetter($page + ['CONTENT_LENGTH' => (string) strlen($unknown)], $unknown, true, []);
        self::assertFalse($notOnRoster['host_built'], $notOnRoster['stderr']);
        self::assertSame(409, $notOnRoster['status'], $notOnRoster['output'] . $notOnRoster['stderr']);
        self::assertStringContainsString('not_on_roster', $notOnRoster['output']);

        $this->setNpc($this->farengar, ['bgl.letters' => false]);
        $detached = $this->dispatchLetter($page + ['CONTENT_LENGTH' => (string) strlen($this->letterBody($this->farengar))], $this->letterBody($this->farengar), true, []);
        self::assertSame(409, $detached['status'], $detached['output']);
        self::assertStringContainsString('may_not_write', $detached['output']);

        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $noTime = $this->dispatchLetter($page + ['CONTENT_LENGTH' => (string) strlen($this->letterBody($this->lydia))], $this->letterBody($this->lydia), true, []);
        self::assertSame(409, $noTime['status'], $noTime['output']);
        self::assertStringContainsString('no_game_time', $noTime['output']);

        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        $created = $this->dispatchLetter($page + ['CONTENT_LENGTH' => (string) strlen($this->letterBody($this->lydia))], $this->letterBody($this->lydia), true, []);
        self::assertFalse($created['host_built'], $created['stderr']);
        self::assertSame(202, $created['status'], $created['output'] . $created['stderr']);
        $queued = json_decode($created['output'], true);
        self::assertSame('bgl.letter.queued', $queued['type'] ?? null);
        self::assertSame(self::PLAYTHROUGH, $queued['playthrough_id'] ?? null);
        self::assertSame($this->lydia, $queued['character_id'] ?? null);
        self::assertTrue($queued['created'] ?? false);
        $again = $this->dispatchLetter($page + ['CONTENT_LENGTH' => (string) strlen($this->letterBody($this->lydia))], $this->letterBody($this->lydia), true, []);
        $duplicate = json_decode($again['output'], true);
        self::assertSame(202, $again['status'], $again['output']);
        self::assertSame([$queued['task_id'], false], [$duplicate['task_id'] ?? null, $duplicate['created'] ?? null]);
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'pending'"));
    }

    /**
     * Returns a worker whose economy always draws 30 gold and whose game inventory comes from $inventory.
     *
     * @param \Closure(int): mixed $inventory
     */
    private function economyWorker(FakeTextCompletion $completion, \Closure $inventory): BglLifeWorker
    {
        return new BglLifeWorker(
            BglManager::createDefault(),
            completion: $completion,
            economy: new BglEconomy(random: static fn (int $min, int $max): int => 30),
            inventoryReader: $inventory,
            gameState: self::running(),
            merchants: new BglMerchants(callGame: static fn (): array => ['merchants' => []]),
        );
    }

    /**
     * An unset Send Letters switch stays on, including when daily companion comes from global schedule and relation.
     */
    public function testUnsetSendLettersKeepsAnInheritedDailyCompanion(): void
    {
        $config = new ConfigManager();
        $config->set(ConfigManager::BGL_SCHEDULE, 'daily');
        $config->set(ConfigManager::BGL_RELATION, 'companion');
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        Database::getEntityManager()->clear();

        $this->worker(FakeTextCompletion::always(self::LETTER))->run(new WorkerLimits(5, 60));

        $letter = $this->database->connection->fetchAssociative('SELECT * FROM core_bgl_letter');
        self::assertSame([$this->lydia, null, 'News', 'stored'], [
            (int) $letter['author_character_id'], $letter['recipient_character_id'], $letter['title'], $letter['delivery'],
        ]);
        $lydia = $this->rosterRow($this->lydia);
        self::assertTrue($lydia['may_write']);
        self::assertTrue($lydia['letter_consent']);
    }

    /**
     * Explicit off refuses a new letter, writes no scheduled letter, and still runs the NPC.
     */
    public function testExplicitOffStopsLettersAndLeavesTheNpcOnTheRoster(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion', 'bgl.letters' => false]);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        Database::getEntityManager()->clear();
        $manager = BglManager::createDefault();

        try {
            $manager->requestLetter(self::PLAYTHROUGH, $this->lydia);
            self::fail('Send Letters off must refuse a new letter.');
        } catch (DomainException $exception) {
            self::assertSame('may_not_write', $exception->getMessage());
        }
        self::assertSame(0, $this->database->count('core_bgl_task'));

        $completion = FakeTextCompletion::always(self::LETTER);
        self::assertSame(1, $this->worker($completion)->run(new WorkerLimits(5, 60))->unitsDone);

        self::assertStringContainsString('Do not write a letter.', $completion->promptText(0));
        self::assertSame(1, $this->database->count('core_bgl_run', "trigger = 'schedule' AND status = 'done'"));
        self::assertSame(0, $this->database->count('core_bgl_letter'));
        $lydia = $this->rosterRow($this->lydia);
        self::assertTrue($lydia['may_write']);
        self::assertFalse($lydia['letter_consent']);
        self::assertSame('Lydia', $lydia['name']);
    }

    /**
     * Turning Send Letters off before the pass cancels the waiting letter and still runs Run now.
     */
    public function testExplicitOffCancelsAPendingLetterWithoutCancellingRunNow(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        Database::getEntityManager()->clear();
        $manager = BglManager::createDefault();
        $run = $manager->requestRun(self::PLAYTHROUGH, $this->lydia);
        $letter = $manager->requestLetter(self::PLAYTHROUGH, $this->lydia);
        $this->setNpc($this->lydia, ['bgl.letters' => false]);
        Database::getEntityManager()->clear();
        $completion = FakeTextCompletion::always(self::LETTER);

        self::assertSame(1, $this->worker($completion)->run(new WorkerLimits(5, 60))->unitsDone);

        self::assertCount(1, $completion->calls);
        self::assertStringContainsString('Do not write a letter.', $completion->promptText(0));
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$run['task_id']} AND kind = 'manual_run' AND state = 'done'"));
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$letter['task_id']} AND kind = 'letter' AND state = 'cancelled'"));
        self::assertSame(0, $this->database->count('core_bgl_letter'));
        self::assertSame(1, $this->database->count('core_bgl_run', "status = 'done'"));
    }

    /**
     * Send Letters turned off after the provider answers is the value publish stores: no letter, and Run now still finishes.
     */
    public function testExplicitOffAfterTheProviderCallStoresNoLetter(): void
    {
        $this->setNpc($this->lydia, ['bgl.schedule' => 'daily', 'bgl.relation' => 'companion']);
        $this->setNpc($this->farengar, ['bgl.enabled' => false]);
        $this->database->addLocation(30 * self::HOUR, 'Whiterun');
        Database::getEntityManager()->clear();
        $manager = BglManager::createDefault();
        $run = $manager->requestRun(self::PLAYTHROUGH, $this->lydia);
        $letter = $manager->requestLetter(self::PLAYTHROUGH, $this->lydia);
        $completion = new FakeTextCompletion(function (): string {
            // The NPC row is already loaded. This write must win even though that copy still says letters are on.
            $this->setNpc($this->lydia, ['bgl.letters' => false]);

            return self::LETTER;
        });

        self::assertSame(1, $this->worker($completion)->run(new WorkerLimits(5, 60))->unitsDone);

        self::assertCount(1, $completion->calls);
        self::assertStringContainsString('letter (required)', $completion->promptText(0));
        self::assertStringContainsString('must write this letter now', $completion->promptText(0));
        self::assertSame(0, $this->database->count('core_bgl_letter'));
        self::assertSame(1, $this->database->count('core_bgl_run', "status = 'done' AND thought IS NOT NULL"));
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$run['task_id']} AND kind = 'manual_run' AND state = 'done'"));
        self::assertSame(1, $this->database->count('core_bgl_task', "id = {$letter['task_id']} AND kind = 'letter' AND state = 'cancelled'"));
        self::assertSame(0, $this->database->count('core_memory', "source_type = 'bgl_letter'"));
    }

    /**
     * Returns one roster row from the journal overview.
     *
     * @return array<string, mixed>
     */
    private function rosterRow(int $characterId): array
    {
        foreach (BglManager::createDefault()->overview(self::PLAYTHROUGH) as $npc) {
            if ($npc['character_id'] === $characterId) {
                return $npc;
            }
        }
        self::fail("NPC {$characterId} is not on the roster.");
    }

    /**
     * Returns a worker with the application's manager and the given completion.
     */
    private function worker(FakeTextCompletion $completion): BglLifeWorker
    {
        return new BglLifeWorker(BglManager::createDefault(), completion: $completion, gameState: self::running());
    }

    /**
     * Returns a game state that always answers the game is running.
     */
    private static function running(): BglGameState
    {
        return new BglGameState(static fn (string $method): array => $method === 'bgl.position.get'
            ? ['samples' => [['loaded' => false]], 'missing' => []] : ['paused' => false]);
    }

    /**
     * Merges settings into an NPC's own settings.
     *
     * @param array<string, mixed> $settings
     */
    private function setNpc(int $characterId, array $settings): void
    {
        $this->database->connection->executeStatement(
            "UPDATE core_npc SET metadata = jsonb_set(metadata, '{settings}', COALESCE(metadata->'settings', '{}'::jsonb) || CAST(:settings AS jsonb)) "
            . 'WHERE character_id = :id',
            ['settings' => json_encode($settings), 'id' => $characterId]
        );
    }

    /**
     * Stores a resolved position sample of an NPC.
     */
    private function addPosition(int $characterId, int $gamets, bool $loaded): void
    {
        BglPosition::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'character_id' => $characterId, 'gamets' => $gamets, 'source' => 'package',
            'loaded' => $loaded, 'interior' => true, 'worldspace_plugin' => null, 'worldspace_baseid' => null,
            'cell_plugin' => null, 'cell_baseid' => null, 'x' => 0.0, 'y' => 0.0, 'z' => 0.0,
            'reported_location_plugin' => null, 'reported_location_baseid' => null, 'package' => null,
            'location_id' => null, 'map_worldspace_id' => null, 'map_x' => null, 'map_y' => null,
            'confidence' => 'none', 'flag' => null,
        ]);
    }

    /**
     * Returns the letter route body for one NPC.
     */
    private function letterBody(int $characterId): string
    {
        return json_encode(['playthrough_id' => self::PLAYTHROUGH, 'character_id' => $characterId], JSON_THROW_ON_ERROR);
    }

    /**
     * Runs the real front controller for POST /api/v1/bgl/letter in a child process.
     *
     * A schema request uses this test's temporary schema in the test database. Any other request boots an empty
     * in-memory database, so a refusal never opens a server database. The plugin host must stay unbuilt.
     *
     * @param array<string, string> $server
     * @param array<string, string> $query
     * @return array{status: int, output: string, stderr: string, host_built: bool}
     */
    private function dispatchLetter(array $server, string $body, bool $useSchema, array $query): array
    {
        $schema = null;
        $parameters = null;
        if ($useSchema) {
            $searchPath = (string) $this->database->connection->fetchOne('SHOW search_path');
            $schema = trim(explode(',', $searchPath)[0], " \t\"");
            self::assertSame(1, preg_match('/\Achim_test_[a-f0-9]+\z/', $schema));
            $parameters = PostgresTestSchema::connectionParameters();
        }
        $root = dirname(__DIR__, 2);
        $child = <<<'PHP'
            [$root, $server, $body, $schema, $query, $parameters] = json_decode(stream_get_contents(STDIN), true);
            $loader = require $root . '/vendor/autoload.php';
            $autoload = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR)['autoload']['psr-4'];
            foreach ($autoload as $prefix => $directory) {
                $loader->setPsr4($prefix, $root . '/' . $directory);
            }
            \Chim\Core\DbManager\Database::registerTypes();
            $configuration = \Doctrine\ORM\ORMSetup::createAttributeMetadataConfiguration([$root . '/core/entities/base'], true);
            $configuration->enableNativeLazyObjects(true);
            if (is_string($schema)) {
                $connection = \Doctrine\DBAL\DriverManager::getConnection($parameters, $configuration);
                $connection->executeStatement('SET search_path TO ' . $schema . ', public');
                $entityManager = new \Doctrine\ORM\EntityManager($connection, $configuration);
            } else {
                $connection = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
                $entityManager = new \Doctrine\ORM\EntityManager($connection, $configuration);
                (new \Doctrine\ORM\Tools\SchemaTool($entityManager))->createSchema($entityManager->getMetadataFactory()->getAllMetadata());
            }
            \Chim\Core\DbManager\Database::bootWith($entityManager);
            $_SERVER = $server;
            $_GET = $query;
            \Chim\Lib\RequestBody::replace($body);
            ob_start();
            require $root . '/api/index.php';
            $output = (string) ob_get_clean();
            $host = new \ReflectionProperty(\Chim\Managers\PluginManager\PluginHost::class, 'shared');
            echo json_encode(['status' => http_response_code(), 'output' => $output, 'host_built' => $host->getValue() !== null]);
            PHP;

        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $child], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode([$root, $server, $body, $schema, $query, $parameters], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $result = json_decode($stdout, true);
        self::assertIsArray($result, 'The letter route child failed: ' . $stdout . $stderr);

        return $result + ['stderr' => $stderr];
    }
}
