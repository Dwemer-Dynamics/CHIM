<?php

/**
 * Tests how the configured player name replaces the generic words for the player.
 */
declare(strict_types=1);

namespace Chim\Tests\Lib;

use Chim\Lib\PlayerName;
use PHPUnit\Framework\TestCase;

final class PlayerNameTest extends TestCase
{
    /**
     * Leaves the name empty for the next test, as tests/bootstrap.php does.
     */
    protected function tearDown(): void
    {
        PlayerName::set('');
    }

    /**
     * Without a configured name the texts stay as they are and the player is called Player.
     */
    public function testNothingChangesWithoutAName(): void
    {
        $this->assertSame('The player draws. Player arrived.', PlayerName::substitute('The player draws. Player arrived.'));
        $this->assertSame('Player', PlayerName::forDisplay());
    }

    /**
     * The name replaces every generic word for the player, and nothing else.
     */
    public function testTheNameReplacesOnlyTheWordsForThePlayer(): void
    {
        PlayerName::set(' Varek ');

        $this->assertSame('Varek', PlayerName::forDisplay());
        $this->assertSame('Varek draws. Thesa attacks Varek.', PlayerName::substitute('The player draws. Thesa attacks the player.'));
        $this->assertSame("Varek arrived. Varek's sword.", PlayerName::substitute("Player arrived. Player's sword."));
        $this->assertSame('Players and a lute player.', PlayerName::substitute('Players and a lute player.'));
    }

    /**
     * A name with characters that are special in a replacement is written exactly.
     */
    public function testANameIsWrittenExactly(): void
    {
        PlayerName::set('Va$1rek');

        $this->assertSame('Va$1rek arrived.', PlayerName::substitute('Player arrived.'));
    }
}
