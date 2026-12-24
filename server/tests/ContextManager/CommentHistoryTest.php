<?php

/**
 * Tests the history lines an idle NPC's bored line is based on.
 */
declare(strict_types=1);

namespace Chim\Tests\ContextManager;

use Chim\Managers\ContextManager\CommentHistory;
use PHPUnit\Framework\TestCase;

final class CommentHistoryTest extends TestCase
{
    /**
     * A room where NPCs keep sitting down must not push the conversation out, and each line says who spoke.
     */
    public function testFurnitureUseDoesNotReplaceTheConversation(): void
    {
        $history = [
            ['event_type' => 'location', 'speaker' => null, 'listener' => null, 'text' => 'Varek arrived at Elysium Estate.'],
            ['event_type' => 'dialogue', 'speaker' => 'Varek', 'listener' => 'Alva', 'text' => 'How have you been?'],
            ['event_type' => 'dialogue', 'speaker' => 'Alva', 'listener' => 'Varek', 'text' => 'Quiet. Basement stays cool.'],
        ];
        for ($i = 0; $i < 20; $i++) {
            $history[] = ['event_type' => 'npc.action', 'speaker' => null, 'listener' => null, 'text' => 'Orianne starts using the Chair.'];
            $history[] = ['event_type' => 'npc.action', 'speaker' => null, 'listener' => null, 'text' => 'Orianne stops using the Chair.'];
        }

        self::assertSame([
            'Varek arrived at Elysium Estate.',
            'Varek (to Alva): How have you been?',
            'Alva (to Varek): Quiet. Basement stays cool.',
        ], CommentHistory::lines($history, 12, 2000));
        // The limits keep the newest lines.
        self::assertSame(['Alva (to Varek): Quiet. Basement stays cool.'], CommentHistory::lines($history, 1, 2000));
        self::assertSame(['Alva (to Varek): Quiet. Basement stays cool.'], CommentHistory::lines($history, 12, 12));
    }
}
