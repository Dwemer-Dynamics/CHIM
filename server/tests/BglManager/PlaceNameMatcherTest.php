<?php

/**
 * Tests that place names written with typos are found, and that ordinary words and ties are not.
 */
declare(strict_types=1);

namespace Chim\Tests\BglManager;

use Chim\Managers\BglManager\PlaceNameMatcher;
use PHPUnit\Framework\TestCase;

final class PlaceNameMatcherTest extends TestCase
{
    private const NAMES = ['Elysium Estate', 'Elysium Estate Basement', 'Riverwood', 'Riften', 'The Rift', 'The Drunken Huntsman'];

    /**
     * Missing, changed and swapped letters and a joined name still mean the place; everyday words do not.
     */
    public function testTextMentionsNamesWithTypos(): void
    {
        $found = static fn (string $text): array => array_keys(PlaceNameMatcher::mentioned($text, self::NAMES));

        foreach (['come to elysium estate!', 'come to Elisium State asap', 'go to Elysuim Estate', 'to ElysiumEstate'] as $text) {
            self::assertSame(['Elysium Estate'], $found($text), $text);
        }
        self::assertSame(['The Drunken Huntsman'], $found('meet me at the drunken huntsmen'));
        self::assertSame([], $found('the gift was often in the estate, over the river of wood'));
        self::assertSame(1.0, PlaceNameMatcher::mentioned('back to Riften', self::NAMES)['Riften']);
    }

    /**
     * The closest name is chosen; with two equally close ones nothing is.
     */
    public function testBestNeedsAClearWinner(): void
    {
        self::assertSame(2, PlaceNameMatcher::best('Rivervood', self::NAMES)['key'] ?? null);
        self::assertNull(PlaceNameMatcher::best('Solitude', self::NAMES));
        self::assertNull(PlaceNameMatcher::best('Northwatch Keeb', ['Northwatch Keep', 'Northwatch Keel']));
    }
}
