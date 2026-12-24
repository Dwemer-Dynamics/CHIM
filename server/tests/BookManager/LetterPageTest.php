<?php

/**
 * Checks that a letter's page holds the whole text inside its margins.
 */
declare(strict_types=1);

namespace Chim\Tests\BookManager;

use Chim\Managers\BookManager\LetterPage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LetterPageTest extends TestCase
{
    /**
     * Letters of every length the game accepts, with accents, long words and many line breaks.
     *
     * @return array<string, array{string}>
     */
    public static function letters(): array
    {
        return [
            'short' => ["¡Señor Ñandú!\n\n— Lydia 🙂"],
            'usual' => [str_repeat('The hearth is lit, just as you asked. ', 9)],
            'longest' => [str_repeat('The hearth is lit, just as you asked. ', 105)],
            'one long word' => [str_repeat('W', 3000)],
            'many lines' => [str_repeat("Iron\n\n", 30)],
        ];
    }

    /**
     * Ink must appear, and none may touch the page's edges, where the game cuts it.
     */
    #[DataProvider('letters')]
    public function testKeepsTheWritingInsideThePage(string $text): void
    {
        $page = imagecreatefromstring(LetterPage::draw($text));
        self::assertNotFalse($page);
        self::assertSame([LetterPage::WIDTH * LetterPage::SCALE, LetterPage::HEIGHT * LetterPage::SCALE], [imagesx($page), imagesy($page)]);

        // The seal, below 412 on the page, is not writing.
        [$left, $top, $right, $bottom] = [PHP_INT_MAX, PHP_INT_MAX, 0, 0];
        for ($y = 0; $y < 410 * LetterPage::SCALE; $y += 2) {
            for ($x = 0; $x < imagesx($page); $x += 2) {
                if (((imagecolorat($page, $x, $y) >> 24) & 0x7F) < 60) {
                    [$left, $top, $right, $bottom] = [min($left, $x), min($top, $y), max($right, $x), max($bottom, $y)];
                }
            }
        }
        self::assertGreaterThan(0, $bottom, 'The page is empty.');
        self::assertGreaterThanOrEqual(15 * LetterPage::SCALE, $left);
        self::assertGreaterThanOrEqual(15 * LetterPage::SCALE, $top);
        self::assertLessThanOrEqual((LetterPage::WIDTH - 15) * LetterPage::SCALE, $right);
    }

    /**
     * An alphabet the font lacks is refused, so the game shows the plain text instead of empty boxes.
     */
    public function testRefusesAnAlphabetTheFontLacks(): void
    {
        $this->expectException(InvalidArgumentException::class);
        LetterPage::draw('Привет, Варек.');
    }
}
