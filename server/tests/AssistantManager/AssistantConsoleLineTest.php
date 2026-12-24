<?php

/**
 * Tests the one-line check on the in-game assistant's console commands, and that only a Cheat Mode direct line
 * counts as one. Cheat Mode itself is never offered a console command. Also checks the tool manifest fits DwemerDistro Core.
 */
declare(strict_types=1);

namespace Chim\Tests\AssistantManager;

use Chim\Managers\AssistantManager\AssistantRelay;
use Chim\Managers\AssistantManager\AssistantTools;
use Chim\Managers\ContextManager\PlayerLineDelivery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AssistantConsoleLineTest extends TestCase
{
    public function testAcceptsAnyVerbTrimmed(): void
    {
        $this->assertSame('player.additem f 1000', AssistantTools::consoleLine('  player.additem f 1000 '));
        $this->assertSame('set gamehour to 22', AssistantTools::consoleLine('set gamehour to 22'));
        $this->assertSame('tgm', AssistantTools::consoleLine('tgm'));
        $this->assertSame('player.tcl', AssistantTools::consoleLine('player.tcl'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function malformedCommands(): array
    {
        return [
            'empty' => ['   '],
            'two lines' => ["player.additem f 1\nqqq"],
            'too long' => [str_repeat('a', AssistantTools::MAX_CONSOLE_LENGTH + 1)],
            'not a string' => [5],
            'null' => [null],
        ];
    }

    #[DataProvider('malformedCommands')]
    public function testRefusesMalformedCommands(mixed $command): void
    {
        $this->assertNull(AssistantTools::consoleLine($command));
    }

    public function testOnlyACheatModeDirectLineIsACheatLine(): void
    {
        $line = ['type' => 'dialogue.request', 'dialogue' => ['text' => 'Gold!', 'input_mode' => 'standard', 'compliance' => 'obey']];
        $this->assertTrue(PlayerLineDelivery::isCheatLine($line));
        $this->assertTrue(PlayerLineDelivery::isCheatLine(array_replace_recursive($line, ['dialogue' => ['input_mode' => 'voice']])));
        $this->assertFalse(PlayerLineDelivery::isCheatLine(array_replace_recursive($line, ['dialogue' => ['input_mode' => 'director']])));
        $this->assertFalse(PlayerLineDelivery::isCheatLine(array_replace_recursive($line, ['type' => 'dialogue.rechat'])));
        unset($line['dialogue']['compliance']);
        $this->assertFalse(PlayerLineDelivery::isCheatLine($line));
    }

    public function testToolManifestFitsCoreLimits(): void
    {
        $this->assertLessThanOrEqual(AssistantTools::MAX_CORE_TOOLS, count(AssistantTools::schemas()));
        $this->assertNull(AssistantRelay::toolsProblem());
    }
}
