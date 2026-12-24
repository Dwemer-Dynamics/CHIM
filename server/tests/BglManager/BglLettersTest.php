<?php

/**
 * Tests the letters the player writes to Background Life NPCs on PostgreSQL: the courier, delivery, replies, read-back and the dialogue section.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Core\Entities\System\BglLetter;
use Chim\Core\Entities\System\BglPosition;
use Chim\Managers\BglManager\BglGameState;
use Chim\Managers\BglManager\BglLetters;
use Chim\Managers\BglManager\BglManager;
use Chim\Managers\BglManager\BglPositionResolver;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\GameRpc\GameCallFailedException;
use Chim\Managers\GameRpc\GameNotConnectedException;
use Chim\Tests\Workers\Support\FakeTextCompletion;
use Chim\Tests\Workers\Support\WorkerDatabase;
use Chim\Workers\BglLetters\BglLettersWorker;
use Chim\Workers\BglLife\BglLifeWorker;
use Chim\Workers\MemorySources\BglLetterSource;
use Chim\Workers\WorkerLimits;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BglLettersTest extends TestCase
{
    private const PLAYTHROUGH = WorkerDatabase::PLAYTHROUGH;
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const HOUR = BglPositionResolver::GAMETS_PER_HOUR;
    private const REPLY = '{"thought": "The Dragonborn wrote to me.", "letter": {"title": "My answer", "body": "The house is well kept, my Thane."}}';

    private ?WorkerDatabase $database = null;
    private int $lydia;
    private int $farengar;

    /**
     * Creates a schema with Lydia on the roster, Farengar off it, a load session and game time at 9 AM of day one.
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
        $this->database->connection->executeStatement(
            'UPDATE core_playthrough SET companion_comment_session = ? WHERE playthrough_id = ?',
            [self::SESSION, self::PLAYTHROUGH]
        );
        $this->database->addLocation(9 * self::HOUR, 'Whiterun');
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    /**
     * A letter is stored with the fee and a unique title; a second one waits until the courier collected the first.
     */
    public function testWritingStoresOneLetterPerNpcUntilTheCourierCollectsIt(): void
    {
        $letters = new BglLetters();
        $first = $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, "  Lydia,\r\nkeep the house.  ");

        self::assertSame(10, $first['fee']);
        self::assertSame(6, $first['delay_hours']);
        self::assertStringStartsWith('A letter from Player to Lydia (', $first['title']);
        $row = $this->database->connection->fetchAssociative('SELECT * FROM core_bgl_letter WHERE id = ?', [$first['letter_id']]);
        self::assertNull($row['author_character_id']);
        self::assertSame($this->lydia, (int) $row['recipient_character_id']);
        self::assertSame("Lydia,\nkeep the house.", $row['body']);
        self::assertSame(9 * self::HOUR, (int) $row['gamets']);

        $this->assertRefused('letter_pending', fn () => $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Again.'));
        BglLetter::addReceipt(self::PLAYTHROUGH, self::SESSION, $first['letter_id'], 9 * self::HOUR, BglLetter::COLLECTED);
        $second = $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Again.');
        self::assertNotSame($first['title'], $second['title'], 'two letters of one day get different titles');
    }

    /**
     * An NPC off the roster, an empty or long letter, a foreign reply target and the daily limit are refused.
     */
    public function testWritingRefusesWhatTheCourierCannotCarry(): void
    {
        $letters = new BglLetters();
        $this->assertRefused('not_on_roster', fn () => $letters->writeFromPlayer(self::PLAYTHROUGH, $this->farengar, 'Hello.'));
        $this->expectRefusal(fn () => $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, '   '));
        $this->expectRefusal(fn () => $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, str_repeat('a', BglLetters::MAX_BODY + 1)));
        $foreign = BglLetter::insert(['playthrough_id' => self::PLAYTHROUGH, 'gamets' => 9 * self::HOUR, 'author_character_id' => $this->farengar,
            'recipient_character_id' => null, 'title' => 'Research', 'body' => 'Dragons.', 'run_id' => null]);
        $this->expectRefusal(fn () => $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Hi.', $foreign));

        $this->database->connection->executeStatement(
            "INSERT INTO core_config_setting (config_key, config_value, updated_at) VALUES ('bgl.courier.daily_limit', '1'::jsonb, NOW())"
        );
        $this->setNpc($this->farengar, ['bgl.enabled' => true]);
        $limited = new BglLetters();
        $limited->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'One.');
        $this->assertRefused('daily_limit', fn () => $limited->writeFromPlayer(self::PLAYTHROUGH, $this->farengar, 'Two.'));
    }

    /**
     * The courier is asked once per pass; its collection is stored, and the NPC receives the letter after the travel time.
     */
    public function testCourierCollectsAndTheNpcReceivesTheLetterLater(): void
    {
        $letter = (new BglLetters())->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Meet me in Riverwood.')['letter_id'];
        $calls = [];
        $worker = new BglLettersWorker(callGame: static function (string $method, array $params, int $timeout) use (&$calls): array {
            $calls[] = $params;
            self::assertSame('bgl.letter.collect', $method);
            $echo = array_intersect_key($params, array_flip(['playthrough_id', 'session_id', 'request_id']));

            return $echo + (count($calls) === 1 ? ['state' => 'pending'] : ['state' => 'collected', 'letter_ids' => array_column($params['letters'], 'letter_id')]);
        }, gameState: self::running());

        self::assertSame(1, $worker->pendingUnits());
        $worker->run(new WorkerLimits(5, 60));
        self::assertSame(['requested'], $this->receipts($letter));
        self::assertSame(10, $calls[0]['fee']);
        self::assertSame([['letter_id' => $letter, 'recipient' => 'Lydia', 'fee' => 10]], $calls[0]['letters']);
        self::assertSame('Letter Carrier', $calls[0]['courier_name']);

        $worker->run(new WorkerLimits(5, 60));
        self::assertSame(['collected', 'requested'], $this->receipts($letter));
        self::assertSame(0, $worker->pendingUnits(), 'a letter on its way waits for game time, not for the worker');
        self::assertSame([], (new BglLetterSource())->newEntries(self::PLAYTHROUGH, 10), 'no memory before the NPC has the letter');

        $this->database->addLocation(15 * self::HOUR, 'Whiterun');
        self::assertSame(1, $worker->pendingUnits());
        $worker->run(new WorkerLimits(5, 60));
        self::assertSame(['collected', 'received', 'requested'], $this->receipts($letter));
        self::assertSame(15 * self::HOUR, (int) $this->database->connection->fetchOne(
            "SELECT gamets FROM core_bgl_letter_courier_receipt WHERE letter_id = ? AND state = 'received'",
            [$letter]
        ));
        self::assertSame(1, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'pending' AND character_id = ?", [$this->lydia]));
        $memories = (new BglLetterSource())->newEntries(self::PLAYTHROUGH, 10);
        self::assertCount(1, $memories);
        self::assertSame([$this->lydia], $memories[0]['character_ids']);
        self::assertSame(15 * self::HOUR, $memories[0]['gamets']);
        self::assertCount(2, $calls, 'no courier is asked once nothing waits for it');
    }

    /**
     * A letter that arrives while the player is with the NPC asks for no answer yet.
     */
    public function testNoAnswerIsAskedWhileThePlayerIsClose(): void
    {
        $this->database->connection->executeStatement(
            "INSERT INTO core_location (location_id, kind, plugin, baseid, name, keywords, tags, source, created_at, updated_at) "
            . "VALUES (901, 'game', 'test.esp', '00000901', 'The estate', '[]', '[]', 'dll_harvest', NOW(), NOW())"
        );
        BglPosition::insert([
            'playthrough_id' => self::PLAYTHROUGH, 'character_id' => $this->lydia, 'gamets' => 9 * self::HOUR, 'source' => 'package',
            'loaded' => false, 'interior' => true, 'worldspace_plugin' => null, 'worldspace_baseid' => null,
            'cell_plugin' => null, 'cell_baseid' => null, 'x' => 0.0, 'y' => 0.0, 'z' => 0.0,
            'reported_location_plugin' => null, 'reported_location_baseid' => null, 'package' => null,
            'location_id' => 901, 'map_worldspace_id' => null, 'map_x' => null, 'map_y' => null, 'confidence' => 'reported', 'flag' => null,
        ]);
        $this->database->connection->executeStatement("UPDATE core_context_event SET location_id = 901 WHERE event_type = 'location'");
        $letters = new BglLetters();
        $letter = $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Meet me at the estate.')['letter_id'];

        self::assertTrue($letters->deliver(self::PLAYTHROUGH, self::SESSION,
            ['id' => $letter, 'recipient_character_id' => $this->lydia, 'due_gamets' => 9 * self::HOUR]));
        self::assertSame(0, $this->database->count('core_bgl_task', "kind = 'letter'"));
        self::assertCount(1, BglLetter::findUnansweredFromPlayer(self::PLAYTHROUGH, $this->lydia, 9 * self::HOUR));
    }

    /**
     * A game without the courier call, a failed courier and a courier past its patience all send the letters without it.
     */
    public function testLettersGoWithoutACourierWhenItCannotCome(): void
    {
        $letter = (new BglLetters())->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'First.')['letter_id'];
        $unknown = new BglLettersWorker(callGame: static function (): array {
            throw new GameCallFailedException('unknown_method', '');
        }, gameState: self::running());
        $unknown->run(new WorkerLimits(5, 60));
        self::assertSame(['collected', 'requested'], $this->receipts($letter));

        $this->setNpc($this->farengar, ['bgl.enabled' => true]);
        $slow = (new BglLetters())->writeFromPlayer(self::PLAYTHROUGH, $this->farengar, 'Second.')['letter_id'];
        $pending = new BglLettersWorker(callGame: static fn (string $method, array $params): array => array_intersect_key(
            $params,
            array_flip(['playthrough_id', 'session_id', 'request_id'])
        ) + ['state' => 'pending'], gameState: self::running());
        $pending->run(new WorkerLimits(5, 60));
        self::assertSame(['requested'], $this->receipts($slow));
        $this->database->connection->executeStatement(
            "UPDATE core_bgl_letter_courier_receipt SET created_at = NOW() - INTERVAL '10 minutes' WHERE letter_id = ?",
            [$slow]
        );
        $pending->run(new WorkerLimits(5, 60));
        self::assertSame(['collected', 'requested'], $this->receipts($slow));
    }

    /**
     * No game, or a paused one, is not asked and nothing is collected; a lost connection waits for the next pass.
     */
    public function testCourierWaitsForARunningGame(): void
    {
        $letter = (new BglLetters())->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Waiting.')['letter_id'];
        $asked = 0;
        $paused = new BglLettersWorker(callGame: static function () use (&$asked): array {
            $asked++;
            return [];
        }, gameState: new BglGameState(static fn (): array => ['paused' => true]));
        $paused->run(new WorkerLimits(5, 60));
        self::assertSame(0, $asked);
        self::assertSame([], $this->receipts($letter));

        $gone = new BglLettersWorker(callGame: static function (): array {
            throw new GameNotConnectedException('gone');
        }, gameState: self::running());
        $gone->run(new WorkerLimits(5, 60));
        self::assertSame(['requested'], $this->receipts($letter), 'the courier was asked for, but nothing was collected');
    }

    /**
     * A received letter makes the NPC write back on its next run, in any mode; the reply names the letter it answers.
     */
    public function testTheNpcAnswersTheLetterItReceived(): void
    {
        $letters = new BglLetters();
        $letter = $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Is Breezehome safe?')['letter_id'];
        BglLetter::addReceipt(self::PLAYTHROUGH, self::SESSION, $letter, 9 * self::HOUR, BglLetter::COLLECTED);
        $this->database->addLocation(15 * self::HOUR, 'Whiterun');
        self::assertTrue($letters->deliver(self::PLAYTHROUGH, self::SESSION, ['id' => $letter, 'recipient_character_id' => $this->lydia, 'due_gamets' => 15 * self::HOUR]));
        $this->addPosition($this->lydia, 15 * self::HOUR, true);

        $completion = FakeTextCompletion::always(self::REPLY);
        $worker = new BglLifeWorker(BglManager::createDefault(), completion: $completion, gameState: self::running());
        self::assertSame(1, $worker->run(new WorkerLimits(5, 60))->unitsDone, 'the request to write back runs even with the player near');

        $prompt = $completion->promptText(0);
        self::assertStringContainsString("# Letters Player sent Lydia\nLetter from Player, received", $prompt);
        self::assertStringContainsString('Is Breezehome safe?', $prompt);
        self::assertStringContainsString('3. letter (required): Lydia has read the letters Player sent', $prompt);
        $reply = $this->database->connection->fetchAssociative('SELECT * FROM core_bgl_letter WHERE author_character_id = ?', [$this->lydia]);
        self::assertSame($letter, (int) $reply['in_reply_to']);
        self::assertSame('My answer', $reply['title']);
        self::assertSame([], BglLetter::findUnansweredFromPlayer(self::PLAYTHROUGH, $this->lydia, 15 * self::HOUR));
        self::assertSame(0, $this->database->count('core_bgl_task', "kind = 'letter' AND state = 'pending'"));

        $journal = BglManager::createDefault()->journal(self::PLAYTHROUGH, $this->lydia, 10);
        $statuses = array_column(array_filter($journal, static fn (array $entry): bool => $entry['kind'] === 'letter'), 'letter_status', 'id');
        self::assertSame('answered', $statuses[$letter]);
        self::assertSame('stored', $statuses[(int) $reply['id']]);
    }

    /**
     * Send Letters off delivers the letter but asks for no answer.
     */
    public function testLettersOffReceivesWithoutAskingForAnAnswer(): void
    {
        $this->setNpc($this->lydia, ['bgl.letters' => false]);
        $letters = new BglLetters();
        $letter = $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'Quiet, please.')['letter_id'];
        BglLetter::addReceipt(self::PLAYTHROUGH, self::SESSION, $letter, 9 * self::HOUR, BglLetter::COLLECTED);
        self::assertTrue($letters->deliver(self::PLAYTHROUGH, self::SESSION, ['id' => $letter, 'recipient_character_id' => $this->lydia, 'due_gamets' => 9 * self::HOUR]));
        self::assertFalse($letters->deliver(self::PLAYTHROUGH, self::SESSION, ['id' => $letter, 'recipient_character_id' => $this->lydia, 'due_gamets' => 9 * self::HOUR]));
        self::assertSame(0, $this->database->count('core_bgl_task', "kind = 'letter'"));
    }

    /**
     * The dialogue prompt shows the letters until they were talked through, for one more game hour after that.
     */
    public function testCorrespondenceShowsUntilItWasTalkedThrough(): void
    {
        $letters = new BglLetters();
        $letter = $letters->writeFromPlayer(self::PLAYTHROUGH, $this->lydia, 'I miss Whiterun.')['letter_id'];
        BglLetter::addReceipt(self::PLAYTHROUGH, self::SESSION, $letter, 9 * self::HOUR, BglLetter::COLLECTED);
        $letters->deliver(self::PLAYTHROUGH, self::SESSION, ['id' => $letter, 'recipient_character_id' => $this->lydia, 'due_gamets' => 10 * self::HOUR]);
        $answer = BglLetter::insert(['playthrough_id' => self::PLAYTHROUGH, 'gamets' => 11 * self::HOUR, 'author_character_id' => $this->lydia,
            'recipient_character_id' => null, 'title' => 'Whiterun news', 'body' => 'The gate is mended.', 'run_id' => null]);
        $this->database->addLocation(12 * self::HOUR, 'Whiterun');

        self::assertSame($answer, BglLetters::markRead(self::PLAYTHROUGH, 'whiterun NEWS', 12 * self::HOUR));
        self::assertNull(BglLetters::markRead(self::PLAYTHROUGH, 'Whiterun news', 12 * self::HOUR), 'a letter is read once');

        $this->database->importOghmaCatalog();
        $comment = ContextManager::createDefault()->buildContext(new DialogueContextRequest(
            self::PLAYTHROUGH, 12 * self::HOUR, 0, npcCharacterId: $this->lydia, includeLetterCorrespondence: false
        ));
        self::assertSame([], $comment->sections['letterCorrespondence']);
        self::assertSame(0, $this->database->count('core_bgl_letter_courier_receipt', "state = 'discussed'"));

        $lines = $letters->correspondenceForDialogue(self::PLAYTHROUGH, $this->lydia, 12 * self::HOUR, 'Lydia');
        self::assertCount(2, $lines);
        self::assertStringStartsWith("Letter from Player to Lydia, received", $lines[0]);
        self::assertStringEndsWith("\nI miss Whiterun.", $lines[0]);
        self::assertStringStartsWith('Letter from Lydia to Player, sent', $lines[1]);
        self::assertStringContainsString('(Player has received and read it)', $lines[1]);
        self::assertSame(2, $this->database->count('core_bgl_letter_courier_receipt', "state = 'discussed'"));

        self::assertCount(2, $letters->correspondenceForDialogue(self::PLAYTHROUGH, $this->lydia, 12 * self::HOUR + intdiv(self::HOUR, 2), 'Lydia'));
        self::assertSame([], $letters->correspondenceForDialogue(self::PLAYTHROUGH, $this->lydia, 14 * self::HOUR, 'Lydia'));
        self::assertSame([], $letters->correspondenceForDialogue(self::PLAYTHROUGH, $this->farengar, 12 * self::HOUR, 'Farengar'));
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
     * Returns the receipt states of a letter, sorted.
     *
     * @return list<string>
     */
    private function receipts(int $letterId): array
    {
        return $this->database->connection->fetchFirstColumn(
            'SELECT state FROM core_bgl_letter_courier_receipt WHERE letter_id = ? ORDER BY state',
            [$letterId]
        );
    }

    /**
     * Asserts that the call is refused with the given DomainException code.
     */
    private function assertRefused(string $code, callable $call): void
    {
        try {
            $call();
            self::fail("Expected {$code}.");
        } catch (DomainException $exception) {
            self::assertSame($code, $exception->getMessage());
        }
    }

    /**
     * Asserts that the call is refused as invalid input.
     */
    private function expectRefusal(callable $call): void
    {
        try {
            $call();
            self::fail('Expected an invalid letter to be refused.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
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
     * Stores a position sample of an NPC.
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
}
