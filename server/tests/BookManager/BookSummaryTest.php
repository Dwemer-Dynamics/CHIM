<?php

/**
 * Tests reading the open book for a summary: the stored text by runtime FormID, bounded, and the summary turn.
 */
declare(strict_types=1);

namespace Chim\Tests\BookManager;

use Chim\Core\Entities\System\Playthrough;
use Chim\Managers\BookManager\BookManager;
use Chim\Managers\BookManager\BookReadInput;
use Chim\Managers\BookManager\BookSummary;
use Chim\Managers\ReferenceResolver\LoadOrderSynchronizer;
use Chim\Tests\SaveState\Support\PostgresTestSchema;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BookSummaryTest extends TestCase
{
    private const PLAYTHROUGH = '3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77';
    // The Book of the Dragonborn in Skyrim.esm.
    private const BOOK_RID = '0001AFEF';

    private ?PostgresTestSchema $schema = null;

    /**
     * Creates fresh tables with Skyrim.esm loaded, or skips without PostgreSQL.
     */
    protected function setUp(): void
    {
        $this->schema = PostgresTestSchema::create();
        if ($this->schema === null) {
            $this->markTestSkipped('PostgreSQL test database (CHIM_TEST_DATABASE_URL) is not available.');
        }
        (new LoadOrderSynchronizer())->synchronize(
            [['name' => 'Skyrim.esm', 'compile_index' => 0]],
            new DateTimeImmutable('2026-11-05 10:00:00')
        );
        Playthrough::recordSave(self::PLAYTHROUGH, 0, 50);
    }

    /**
     * Drops the temporary schema.
     */
    protected function tearDown(): void
    {
        $this->schema?->drop();
    }

    /**
     * The book read when its menu opened is found by its runtime FormID, as plain text.
     */
    public function testReadsTheStoredBookAsPlainText(): void
    {
        $this->read('<p align="center">The Book of the Dragonborn</p><p>The Dragonborn will come.</p>');

        $book = BookSummary::createDefault()->bookFor(['book_summary' => ['rid' => self::BOOK_RID]]);

        $this->assertSame('The Book of the Dragonborn', $book['title']);
        $this->assertSame("The Book of the Dragonborn\n\nThe Dragonborn will come.", $book['text']);
        $this->assertFalse($book['truncated']);
    }

    /**
     * A long book gives only its beginning, never a split character.
     */
    public function testBoundsALongBook(): void
    {
        $this->read('<p>' . str_repeat('é', BookSummary::MAX_TEXT_BYTES) . '</p>');

        $book = BookSummary::createDefault()->bookFor(['book_summary' => ['rid' => self::BOOK_RID]]);

        $this->assertTrue($book['truncated']);
        $this->assertLessThanOrEqual(BookSummary::MAX_TEXT_BYTES, strlen($book['text']));
        $this->assertTrue(mb_check_encoding($book['text'], 'UTF-8'));
    }

    /**
     * A book the server never stored, or no rid at all, is refused.
     */
    public function testRefusesABookNeverRead(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BookSummary::createDefault()->bookFor(['book_summary' => ['rid' => self::BOOK_RID]]);
    }

    /**
     * The request must name the book.
     */
    public function testRefusesAMissingRid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        BookSummary::createDefault()->bookFor(['book_summary' => []]);
    }

    /**
     * The turn names the book, asks for a summary and says when only the beginning is given.
     */
    public function testTurnAsksForASummary(): void
    {
        $turn = BookSummary::turn(['title' => 'The "Lusty" Argonian Maid', 'truncated' => true]);

        $this->assertStringContainsString('"The \"Lusty\" Argonian Maid"', $turn);
        $this->assertStringContainsString('summarize', $turn);
        $this->assertStringContainsString('Only the beginning', $turn);
        $this->assertStringNotContainsString('Only the beginning', BookSummary::turn(['title' => 'A', 'truncated' => false]));
    }

    /**
     * Stores the book as the game does when the book menu opens.
     */
    private function read(string $content): void
    {
        BookManager::createDefault()->recordRead(BookReadInput::fromGameRequest([
            'type' => 'book.read',
            'playthrough_id' => self::PLAYTHROUGH,
            'gamets' => 1000,
            'gametm' => 1,
            'read_from' => 'inventory',
            'book' => ['rid' => self::BOOK_RID, 'title' => 'The Book of the Dragonborn', 'content' => $content],
        ]), new DateTimeImmutable());
    }
}
