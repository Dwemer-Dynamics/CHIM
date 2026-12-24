<?php

/**
 * Tests which model lines an NPC nobody spoke to may say.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\UnpromptedLine;
use PHPUnit\Framework\TestCase;

final class UnpromptedLineTest extends TestCase
{
    /**
     * A line is spoken whatever its length: a limit here used to silence most comments in the game.
     */
    public function testOnlyAnEmptyLineIsRefused(): void
    {
        $long = trim(str_repeat('That bear put up a fight. You alright over there? ', 10));
        self::assertSame($long, UnpromptedLine::read($long));
        self::assertSame('One two. Three four.', UnpromptedLine::read(" One two.\nThree four. "));
        self::assertNull(UnpromptedLine::read(' ... '));
    }
}
