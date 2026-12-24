<?php

/**
 * Tests validating book.read requests from the DLL, and the companion read_book id and empty-item lookup, without a database.
 */
declare(strict_types=1);

namespace Chim\Tests\BookManager;

use Chim\Managers\BookManager\BookReadInput;
use Chim\Managers\BookManager\CompanionReading;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BookReadInputTest extends TestCase
{
    /**
     * A full request keeps its values, with the rid normalized and the kind defaulting to book.
     */
    public function testAcceptsAValidRequest(): void
    {
        $input = BookReadInput::fromGameRequest($this->request());

        $this->assertSame('0001AFEF', $input->bookRid->value);
        $this->assertSame('book', $input->kind);
        $this->assertSame('inventory', $input->readFrom);
        $this->assertSame('The Book of the Dragonborn', $input->title);
        $this->assertSame([], $input->metadata);
    }

    /**
     * A note with a taught spell keeps the kind and the spell; an empty taught skill is left out.
     */
    public function testKeepsKindAndTaughtSpell(): void
    {
        $input = BookReadInput::fromGameRequest($this->request(['kind' => 'note', 'teaches_spell' => 'Flames', 'teaches_skill' => '']));

        $this->assertSame('note', $input->kind);
        $this->assertSame(['teaches_spell' => 'Flames'], $input->metadata);
    }

    /**
     * Each invalid request is refused with a message.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('invalidRequests')]
    public function testRefusesInvalidRequests(array $changes): void
    {
        $this->expectException(InvalidArgumentException::class);
        BookReadInput::fromGameRequest(array_replace_recursive($this->request(), $changes));
    }

    /**
     * Lists requests with one invalid field each.
     *
     * @return array<string, array{array<string, mixed>}>
     */
    public static function invalidRequests(): array
    {
        return [
            'wrong type' => [['type' => 'context.event']],
            'bad playthrough' => [['playthrough_id' => 'save-1']],
            'negative gamets' => [['gamets' => -1]],
            'unknown read_from' => [['read_from' => 'floor']],
            'party not a list' => [['party' => ['rid' => '000A2C94']]],
            'bad rid' => [['book' => ['rid' => 'not-hex']]],
            'empty title' => [['book' => ['title' => '  ']]],
            'unknown kind' => [['book' => ['kind' => 'scroll']]],
            'content not text' => [['book' => ['content' => 12]]],
            'content too long' => [['book' => ['content' => str_repeat('a', BookReadInput::MAX_CONTENT_LENGTH + 1)]]],
        ];
    }

    /**
     * A title stays a title. An anchored form id becomes eight uppercase digits and is left off otherwise.
     */
    public function testReadBookTargetKeepsTitleOnlyUnlessTheIdIsExact(): void
    {
        $this->assertSame(['title' => 'The Real Barenziah', 'base_rid' => null], CompanionReading::readBookTarget('  The Real Barenziah  '));
        $this->assertSame(['title' => 'Note: see inside', 'base_rid' => null], CompanionReading::readBookTarget('Note: see inside'));
        $this->assertSame(['title' => '0001AFD:Short', 'base_rid' => null], CompanionReading::readBookTarget('0001AFD:Short'));
        $this->assertSame(['title' => '0x0001AFD5:', 'base_rid' => null], CompanionReading::readBookTarget('0x0001AFD5:'));
        $this->assertSame(['title' => '0x0001AFD5:', 'base_rid' => null], CompanionReading::readBookTarget('0x0001AFD5:   '));
        $this->assertSame(['title' => '0X0001AFD5:Title', 'base_rid' => null], CompanionReading::readBookTarget('0X0001AFD5:Title'));
        $this->assertSame(['title' => '0x000000001:Title', 'base_rid' => null], CompanionReading::readBookTarget('0x000000001:Title'));

        $this->assertSame(['title' => 'The Real Barenziah', 'base_rid' => '0001AFD5'], CompanionReading::readBookTarget('0x0001afd5:The Real Barenziah'));
        $this->assertSame(['title' => 'The Real Barenziah', 'base_rid' => '0001AFD5'], CompanionReading::readBookTarget('0x1AFD5: The Real Barenziah'));
        $this->assertSame(['title' => 'The Real Barenziah', 'base_rid' => '0001AFD5'], CompanionReading::readBookTarget('0001AFD5:The Real Barenziah'));
        $this->assertSame(['title' => 'A: B', 'base_rid' => '0001AFD5'], CompanionReading::readBookTarget('0x0001AFD5:A: B'));
        $this->assertSame(['title' => 'A: B', 'base_rid' => '0001AFD5'], CompanionReading::readBookTarget('`0x0001AFD5:A: B`'));
        $this->assertSame(['title' => 'Zero', 'base_rid' => '00000000'], CompanionReading::readBookTarget('0x0:Zero'));
        $this->assertSame(['title' => 'Zero', 'base_rid' => '00000000'], CompanionReading::readBookTarget('00000000:Zero'));
    }

    /**
     * A title lookup accepts the held book. An exact id also requires book.rid, and does not take another copy.
     */
    public function testBookLookupKeepsItsGuardsAndRequiresTheRequestedId(): void
    {
        $found = $this->lookupAnswer();
        $book = ['title' => 'The Real Barenziah', 'rid' => '0001AFD5', 'content' => 'Words'];

        $this->assertSame($book, CompanionReading::readableBook($found, 'session', '000A2C94', null));
        $this->assertSame($book, CompanionReading::readableBook($found, 'session', '000A2C94', '0001AFD5'));
        $this->assertSame($book, CompanionReading::readableBook($this->lookupAnswer(['holder' => 'player']), 'session', '000A2C94', '0001AFD5'));
        $this->assertSame('I couldn’t read that book.', CompanionReading::readableBook($found, 'session', '000A2C94', '0001AFEF'));
        $this->assertSame('I can’t check for that book right now.', CompanionReading::readableBook($found, 'other', '000A2C94', '0001AFD5'));
        $this->assertSame('I can’t check for that book right now.', CompanionReading::readableBook($found, 'session', '00000014', null));
        $this->assertSame(
            'More than one book has that title. I can’t tell which one you mean.',
            CompanionReading::readableBook($this->lookupAnswer(['outcome' => 'ambiguous']), 'session', '000A2C94', '0001AFD5')
        );
        $this->assertSame(
            'I don’t see that book among our things.',
            CompanionReading::readableBook($this->lookupAnswer(['outcome' => 'missing']), 'session', '000A2C94', null)
        );
        $this->assertSame(
            'I don’t see that book among our things.',
            CompanionReading::readableBook($this->lookupAnswer(['outcome' => 'nonbook']), 'session', '000A2C94', null)
        );
        $this->assertSame('I couldn’t read that book.', CompanionReading::readableBook($this->lookupAnswer(['holder' => 'floor']), 'session', '000A2C94', null));
        $this->assertSame(
            'I couldn’t read that book.',
            CompanionReading::readableBook($this->lookupAnswer(['book' => ['rid' => '0001afd5']]), 'session', '000A2C94', null)
        );
    }

    /**
     * An empty item may query only the admitted line, whole, and only when that line fits the title limit.
     */
    public function testAdmittedLineQueryUsesTheWholeLineAndNeverAFormId(): void
    {
        $line = 'Please read the book about Barenziah.';
        $this->assertSame(['title' => $line, 'query' => true], CompanionReading::admittedLineQuery($line));
        $this->assertSame(
            ['title' => '0x0001AFD5:The Real Barenziah', 'query' => true],
            CompanionReading::admittedLineQuery('0x0001AFD5:The Real Barenziah')
        );
        $this->assertNull(CompanionReading::admittedLineQuery('   '));
        $this->assertNull(CompanionReading::admittedLineQuery(str_repeat('a', 513)));
        $this->assertSame(
            ['title' => str_repeat('a', 512), 'query' => true],
            CompanionReading::admittedLineQuery(str_repeat('a', 512))
        );
    }

    /**
     * The model's title becomes an exact lookup (never a query), with an exact id kept and invalid hints refused.
     */
    public function testHintedLookupIsAnExactLookupForTheModelTitle(): void
    {
        $this->assertSame(
            ['lookup' => ['session_id' => 's1', 'reader' => ['rid' => 'FE07E00A'], 'title' => 'The Dreamstride'], 'base_rid' => null],
            CompanionReading::hintedLookup(' The Dreamstride ', 's1', 'FE07E00A')
        );
        $this->assertSame(
            ['lookup' => ['session_id' => 's1', 'reader' => ['rid' => 'FE07E00A'], 'title' => 'The Dreamstride', 'base_rid' => '0009DE3D'],
                'base_rid' => '0009DE3D'],
            CompanionReading::hintedLookup('0x9DE3D:The Dreamstride', 's1', 'FE07E00A')
        );
        $this->assertNull(CompanionReading::hintedLookup('', 's1', 'FE07E00A'));
        $this->assertNull(CompanionReading::hintedLookup('   ', 's1', 'FE07E00A'));
        $this->assertNull(CompanionReading::hintedLookup('00000000:Nothing', 's1', 'FE07E00A'));
        $this->assertNull(CompanionReading::hintedLookup(str_repeat('a', 513), 's1', 'FE07E00A'));
    }

    /**
     * An empty item resumes only the reading attached to the same character on this load, at its current offset.
     */
    public function testEmptyItemResumesOnlyTheAttachedReading(): void
    {
        $state = [
            'session' => 'load-1',
            'reading' => ['reader' => '000A2C94', 'character_id' => 7, 'offset' => 480, 'title' => 'The Real Barenziah'],
        ];

        $this->assertTrue(CompanionReading::resumesAttachedReading($state, 'load-1', '000A2C94', 7));
        $this->assertFalse(CompanionReading::resumesAttachedReading($state, 'load-2', '000A2C94', 7));
        $this->assertFalse(CompanionReading::resumesAttachedReading($state, 'load-1', '00013BA3', 7));
        $this->assertFalse(CompanionReading::resumesAttachedReading($state, 'load-1', '000A2C94', 8));
        $this->assertFalse(CompanionReading::resumesAttachedReading(['session' => 'load-1'], 'load-1', '000A2C94', 7));
    }

    /**
     * A query answer is read only when it echoes query true. A title lookup does not need that echo.
     */
    public function testQueryLookupFailsClosedWithoutTheEcho(): void
    {
        $found = $this->lookupAnswer();
        $echoed = $this->lookupAnswer(['query' => true]);
        $book = ['title' => 'The Real Barenziah', 'rid' => '0001AFD5', 'content' => 'Words'];

        $this->assertSame($book, CompanionReading::readableBook($echoed, 'session', '000A2C94', null, true));
        $this->assertSame(
            'I don’t see that book among our things.',
            CompanionReading::readableBook($this->lookupAnswer(['query' => true, 'outcome' => 'missing']), 'session', '000A2C94', null, true)
        );
        $this->assertSame('I can’t check for that book right now.', CompanionReading::readableBook($found, 'session', '000A2C94', null, true));
        $this->assertSame(
            'I can’t check for that book right now.',
            CompanionReading::readableBook($this->lookupAnswer(['query' => 'true']), 'session', '000A2C94', null, true)
        );
        $this->assertSame($book, CompanionReading::readableBook($found, 'session', '000A2C94', null));
        $this->assertSame($book, CompanionReading::readableBook($found, 'session', '000A2C94', '0001AFD5'));
    }

    /**
     * Returns a found book.lookup answer with the given fields changed.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function lookupAnswer(array $changes = []): array
    {
        $answer = [
            'session_id' => 'session',
            'reader' => ['rid' => '000A2C94'],
            'outcome' => 'found',
            'holder' => 'reader',
            'book' => ['rid' => '0001AFD5', 'title' => 'The Real Barenziah', 'content' => 'Words'],
        ];
        foreach ($changes as $key => $value) {
            if ($key === 'book' && is_array($value)) {
                $answer['book'] = $value + $answer['book'];
                continue;
            }
            $answer[$key] = $value;
        }

        return $answer;
    }

    /**
     * Returns a valid request with the given book fields changed.
     *
     * @param array<string, mixed> $book
     * @return array<string, mixed>
     */
    private function request(array $book = []): array
    {
        return [
            'type' => 'book.read',
            'playthrough_id' => '3F2B8C1E-6A4D-4F7E-9B1A-2C5D8E0F4A77',
            'gamets' => 1000,
            'gametm' => 5,
            'read_from' => 'inventory',
            'book' => $book + ['rid' => '0x1afef', 'title' => 'The Book of the Dragonborn', 'content' => '<p>Text</p>'],
        ];
    }
}
