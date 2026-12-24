<?php

/**
 * Tests storing the books the player reads and recording each read as a context event, against PostgreSQL.
 */
declare(strict_types=1);

namespace Chim\Tests\BookManager;

use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\Book;
use Chim\Core\Entities\System\ContextEvent;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\BookManager\BookManager;
use Chim\Managers\BookManager\BookReadInput;
use Chim\Managers\ConfigManager\ConfigManager;
use Chim\Managers\ContextManager\ContextManager;
use Chim\Managers\ContextManager\DialogueContextRequest;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BookManagerTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    // The Book of the Dragonborn in Skyrim.esm, and the same local FormID in the mod loaded at index 07.
    private const BOOK_RID = '0001AFEF';
    private const MOD_BOOK_RID = '0701AFEF';
    private const LYDIA_RID = '000A2C94';

    private ?PostgresTestSchema $schema = null;
    private BookManager $manager;

    /**
     * Creates fresh tables with Skyrim.esm and one mod loaded, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0], ['name' => 'MyBooks.esp', 'compile_index' => 7]],
            new DateTimeImmutable('2026-11-05 10:00:00')
        );
        Playthrough::recordSave(self::PLAYTHROUGH, 0, 50);
        // The NPC contexts below need an imported Oghma catalog; an empty one gives them no knowledge.
        $this->schema->importOghmaCatalog();
        $this->manager = BookManager::createDefault();
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * The book is stored once by plugin and local FormID; every read is a book.read context event.
     */
    public function testStoresTheBookOnceAndEachReadAsAContextEvent(): void
    {
        $first = $this->read(1000, 'world');
        $second = $this->read(2000, 'inventory');

        $this->assertSame($first['book_id'], $second['book_id']);
        $this->assertNotSame($first['event_id'], $second['event_id']);
        $this->assertSame(1, $this->rowCount('core_book'));
        $this->assertSame(2, $this->rowCount('core_context_event'));

        $event = ContextEvent::find($second['event_id']);
        $this->assertSame('book.read', $event->getEventType());
        $this->assertSame(2000, $event->getGamets());
        $this->assertEquals([['player' => true, 'role' => 'actor']], $event->getCharactersPresent());
        $payload = $event->getPayload();
        $this->assertSame('The player reads "The Book of the Dragonborn".', $payload['description']);
        $this->assertSame($first['book_id'], $payload['book_id']);
        $this->assertSame('inventory', $payload['read_from']);
        $this->assertSame('Player read the book "The Book of the Dragonborn".', $payload['text']);
        $this->assertArrayNotHasKey('content', $payload);

        $book = Book::find($first['book_id']);
        $this->assertSame(Book::SOURCE_GAME, $book->getSource());
        $this->assertSame('skyrim.esm:0001AFEF', $book->getSourceKey());
        $this->assertSame('skyrim.esm', $book->getPlugin());
        $this->assertSame('0001AFEF', $book->getBaseId());
        $this->assertSame(Book::KIND_BOOK, $book->getKind());
        $this->assertSame(['teaches_skill' => 'Speech'], $book->getMetadata());
    }

    /**
     * The same local FormID in another plugin is another book.
     */
    public function testBooksOfDifferentPluginsAreDifferent(): void
    {
        $vanilla = $this->read(1000, 'world');
        $mod = $this->read(1000, 'world', ['rid' => self::MOD_BOOK_RID, 'title' => 'A modded book']);

        $this->assertNotSame($vanilla['book_id'], $mod['book_id']);
        $this->assertSame('mybooks.esp:0001AFEF', Book::find($mod['book_id'])->getSourceKey());
    }

    /**
     * A changed text, such as after a mod update, replaces the stored one; an unchanged one is not rewritten.
     */
    public function testUpdatesTheTextOnlyWhenItChanged(): void
    {
        $first = $this->read(1000, 'world');
        $stored = Book::find($first['book_id'])->getUpdatedAt();
        $this->read(2000, 'world');
        $this->assertEquals($stored, Book::find($first['book_id'])->getUpdatedAt());

        $this->read(3000, 'world', ['content' => '<p>A revised text.</p>']);

        $book = Book::find($first['book_id']);
        $this->assertSame('<p>A revised text.</p>', $book->getContent());
        $this->assertGreaterThan($stored, $book->getUpdatedAt());
    }

    /**
     * Loading an earlier save removes the read events after it, but keeps the book.
     */
    public function testLoadRemovesLaterReadsButKeepsTheBook(): void
    {
        $this->read(1000, 'world');
        Playthrough::recordSave(self::PLAYTHROUGH, 2000, 50);
        $this->read(3000, 'inventory');

        Playthrough::restoreLoad(self::PLAYTHROUGH, 2000);

        $this->assertSame(1, $this->rowCount('core_book'));
        $this->assertSame([1000], array_map('intval', $this->schema->connection->fetchFirstColumn('SELECT gamets FROM core_context_event')));
    }

    /**
     * A follower in the party sees the read, so its dialogue history includes the read's narrative line.
     */
    public function testFollowersHearOfTheReadWhenTheSettingAllowsIt(): void
    {
        $lydia = $this->registerFollower(null);
        $this->read(1000, 'world', [], [['rid' => self::LYDIA_RID]]);
        $this->read(2000, 'world');

        // The second read happened without her in the party.
        $this->assertSame(['Player read the book "The Book of the Dragonborn".'], $this->historyOf($lydia));
    }

    /**
     * An NPC's own setting wins over its profile and the global value.
     */
    public function testAnNpcCanTurnReadsOffForItself(): void
    {
        $lydia = $this->registerFollower(null);
        $this->read(1000, 'world', [], [['rid' => self::LYDIA_RID]]);
        $this->schema->connection->executeStatement(
            'UPDATE core_npc SET metadata = COALESCE(metadata, \'{}\'::jsonb) || \'{"settings": {"context.include.book_read": false}}\'::jsonb WHERE character_id = :id',
            ['id' => $lydia]
        );
        Database::getEntityManager()->clear();

        $this->assertSame([], $this->historyOf($lydia));
        $this->assertCount(1, $this->historyOf(null));
    }

    /**
     * Turning the setting off globally removes reads from every context; a profile can turn it back on for its NPCs.
     */
    public function testTheGlobalSettingAndTheProfileDecide(): void
    {
        $lydia = $this->registerFollower(null);
        $this->read(1000, 'world', [], [['rid' => self::LYDIA_RID]]);
        (new ConfigManager())->set(ConfigManager::CONTEXT_INCLUDE_BOOK_READ, false);

        $this->assertSame([], $this->historyOf($lydia));
        $this->assertSame([], $this->historyOf(null));

        $this->schema->connection->insert('core_profiles', ['id' => 7, 'label' => 'Scholars', 'metadata' => '{"settings": {"context.include.book_read": true}}']);
        $this->schema->connection->executeStatement('UPDATE core_npc SET profile_id = 7 WHERE character_id = :id', ['id' => $lydia]);
        // A request reads the NPC fresh; this test changed it with SQL after it was loaded.
        Database::getEntityManager()->clear();

        $this->assertCount(1, $this->historyOf($lydia));
    }

    /**
     * A profile can turn reads off for its NPCs while they stay on globally.
     */
    public function testAProfileCanTurnReadsOff(): void
    {
        $this->schema->connection->insert('core_profiles', ['id' => 8, 'label' => 'Brutes', 'metadata' => '{"settings": {"context.include.book_read": "off"}}']);
        $lydia = $this->registerFollower(8);
        $this->read(1000, 'world', [], [['rid' => self::LYDIA_RID]]);

        $this->assertSame([], $this->historyOf($lydia));
        $this->assertCount(1, $this->historyOf(null));
    }

    /**
     * A book whose runtime ID matches no loaded plugin is refused, because it could not be found again.
     */
    public function testRefusesABookOfAnUnknownPlugin(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->read(1000, 'world', ['rid' => '2A001234']);
    }

    /**
     * The plain text has no markup and keeps paragraphs and page breaks as blank lines.
     */
    public function testPlainTextDropsTheMarkup(): void
    {
        $read = $this->read(1000, 'world', [
            'content' => "<p align=\"center\"><font face='\$HandwrittenFont'>Dear Lydia,</font></p><p>Meet me &amp; Faendal.</p>[pagebreak]<p>Yours</p>",
        ]);

        $this->assertSame("Dear Lydia,\n\nMeet me & Faendal.\n\nYours", Book::find($read['book_id'])->getPlainText());
    }

    /**
     * Sends one book.read for the test book with the given changes, and returns the manager's answer.
     *
     * @param array<string, mixed> $book
     * @param array<int, array<string, mixed>> $party
     * @return array{book_id: int, event_id: int}
     */
    private function read(int $gamets, string $readFrom, array $book = [], array $party = []): array
    {
        $input = BookReadInput::fromGameRequest([
            'type' => 'book.read',
            'playthrough_id' => self::PLAYTHROUGH,
            'gamets' => $gamets,
            'gametm' => 1,
            'read_from' => $readFrom,
            'party' => $party,
            'book' => $book + [
                'rid' => self::BOOK_RID,
                'title' => 'The Book of the Dragonborn',
                'content' => '<p>The Dragonborn will come.</p>',
                'teaches_skill' => 'Speech',
            ],
        ]);

        return $this->manager->recordRead($input, new DateTimeImmutable());
    }

    /**
     * Registers Lydia with the given profile and returns her character_id.
     */
    private function registerFollower(?int $profileId): int
    {
        $lydia = Npc::registerActor(0, 'Lydia', 'skyrim.esm', self::LYDIA_RID, null, null, null, null, null)['character_id'];
        $this->schema->connection->executeStatement('UPDATE core_npc SET profile_id = :profile WHERE character_id = :id', ['profile' => $profileId, 'id' => $lydia]);

        return $lydia;
    }

    /**
     * Returns the history texts of a dialogue with the NPC, or of the scene when null, at game time 2000.
     *
     * @return array<int, string>
     */
    private function historyOf(?int $characterId): array
    {
        $context = ContextManager::createDefault()->buildContext(new DialogueContextRequest(self::PLAYTHROUGH, 2000, 0, npcCharacterId: $characterId));

        return array_column($context->sections['history'], 'text');
    }

    /**
     * Counts the rows of a table.
     */
    private function rowCount(string $table): int
    {
        return (int) $this->schema->connection->fetchOne("SELECT COUNT(*) FROM {$table}");
    }
}
