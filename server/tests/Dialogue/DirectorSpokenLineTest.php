<?php

/**
 * Tests the prompt and the answer check of a one-companion Director line, without a provider or a database.
 */
declare(strict_types=1);

namespace Chim\Tests\Dialogue;

use Chim\Managers\CharacterManager\DirectorSpokenLine;
use PHPUnit\Framework\TestCase;

final class DirectorSpokenLineTest extends TestCase
{
    public function testPromptCarriesTheInstructionAsADirectionToThePlayer(): void
    {
        $messages = DirectorSpokenLine::prompt(
            'Nodie Softstep',
            ['personality' => 'Curious and kind.', 'secret' => 'not for the prompt'],
            'ask a personal question',
            'auto',
            'Varek'
        );

        self::assertCount(3, $messages);
        self::assertSame('system', $messages[0]['role']);
        self::assertStringContainsString('Speak as Nodie Softstep.', $messages[0]['content']);
        self::assertStringContainsString('"ask a personal question"', $messages[0]['content']);
        self::assertStringContainsString('Address Varek, the player', $messages[0]['content']);
        self::assertStringContainsString('never quote it', $messages[0]['content']);
        self::assertStringContainsString('Curious and kind.', $messages[1]['content']);
        self::assertStringNotContainsString('not for the prompt', $messages[1]['content']);
        self::assertSame('user', $messages[2]['role']);
        self::assertStringContainsString('Varek', $messages[2]['content']);
    }

    public function testPromptKeepsOnlyTheNewestHistoryLines(): void
    {
        $history = [];
        for ($i = 1; $i <= DirectorSpokenLine::MAX_HISTORY_LINES + 3; $i++) {
            $history[] = "Varek (to Nodie): line {$i}";
        }
        $history[] = '   ';
        $messages = DirectorSpokenLine::prompt('Nodie', [], 'ask a personal question', 'auto', 'Varek', $history);

        self::assertCount(4, $messages);
        self::assertStringStartsWith('Recent events you know', $messages[2]['content']);
        self::assertStringNotContainsString('): line 3' . "\n", $messages[2]['content']);
        self::assertStringContainsString('line 4', $messages[2]['content']);
        self::assertStringContainsString('line ' . (DirectorSpokenLine::MAX_HISTORY_LINES + 3), $messages[2]['content']);
        self::assertSame('user', $messages[3]['role']);
    }

    public function testEmptyPlayerNameFallsBackToThePlayer(): void
    {
        $messages = DirectorSpokenLine::prompt('Nodie', [], 'wave', 'auto', '  ');

        self::assertStringContainsString('Address the player, who is near you.', $messages[0]['content']);
    }

    public function testInstructionTextIsJsonEncodedNotInterpolated(): void
    {
        $messages = DirectorSpokenLine::prompt('Lydia', [], "say \"hi\"", 'auto', 'Varek');

        self::assertStringContainsString('"say \\"hi\\""', $messages[0]['content']);
    }

    public function testAcceptsAShortLine(): void
    {
        self::assertSame(
            'Tell me, what keeps you up at night?',
            DirectorSpokenLine::accept('  Tell me, what keeps you up at night?  ')
        );
        self::assertSame('Two sentences. Still fine!', DirectorSpokenLine::accept('Two sentences. Still fine!'));
    }

    public function testRejectsEmptyMultilineOrLongAnswers(): void
    {
        self::assertNull(DirectorSpokenLine::accept(null));
        self::assertNull(DirectorSpokenLine::accept(42));
        self::assertNull(DirectorSpokenLine::accept('   '));
        self::assertNull(DirectorSpokenLine::accept("One line.\nAnother line."));
        self::assertNull(DirectorSpokenLine::accept(str_repeat('a', DirectorSpokenLine::MAX_TEXT_CHARS + 1)));
        self::assertNull(DirectorSpokenLine::accept(trim(str_repeat('go ', DirectorSpokenLine::MAX_WORDS + 1))));
    }
}
