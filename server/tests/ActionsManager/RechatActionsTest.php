<?php

/**
 * Tests RechatActions: which direct-line actions a Rechat continuation negotiates, the rows it lists and the
 * payload it publishes. No database is read.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\EndConversationAction;
use Chim\Managers\ActionsManager\RechatActions;
use Chim\Managers\ActionsManager\SceneMoodActions;
use PHPUnit\Framework\TestCase;

final class RechatActionsTest extends TestCase
{
    /** An action needs its own integer flag and action_receipts; any other present value refuses the continuation. */
    public function testOfferNeedsBothIntegerFlags(): void
    {
        $end = EndConversationAction::CAPABILITY;
        $receipts = ActionReceipt::CAPABILITY;
        $this->assertSame([EndConversationAction::ACTION], RechatActions::offered([$end => 1, $receipts => 1]));
        $this->assertSame([], RechatActions::offered([$end => 1]));
        $this->assertSame([], RechatActions::offered([$receipts => 1]));
        $this->assertSame([], RechatActions::offered([]));
        $this->assertNull(RechatActions::offered([$end => true, $receipts => 1]));
        $this->assertNull(RechatActions::offered([$end => 1, $receipts => '1']));
        $this->assertSame([$end => 1], RechatActions::flags([EndConversationAction::ACTION, 'toast']));
    }

    /** The prompt lists the action's own row, and a reply that names a target or item is not taken as it. */
    public function testRowsAndArguments(): void
    {
        $this->assertSame(EndConversationAction::actions(), RechatActions::rows([EndConversationAction::ACTION]));
        $this->assertSame([], RechatActions::rows(['follow_player']));
        $this->assertTrue(RechatActions::replyFits(EndConversationAction::ACTION, ['action' => 'end_conversation', 'action_target' => '']));
        $this->assertFalse(RechatActions::replyFits(EndConversationAction::ACTION, ['action_target' => 'Lydia']));
        $this->assertFalse(RechatActions::replyFits('follow_player', []));
    }

    /** A published payload names its Rechat parent and is receipt-marked; a failed recheck publishes nothing. */
    public function testFinishMarksTheParent(): void
    {
        $payload = ['type' => 'dialogue.action', 'result' => ['kind' => 'npc_action', 'action' => EndConversationAction::ACTION,
            EndConversationAction::RESULT_FIELD => true, 'closing_message_id' => 7]];
        $finished = RechatActions::finish($payload, 'parent-1', true);
        $this->assertSame('parent-1', $finished['result']['rechat_parent_request_id']);
        $this->assertSame(ActionReceipt::mark($payload + [])['action_receipt'] ?? null, $finished['action_receipt'] ?? null);
        $this->assertNull(RechatActions::finish($payload, 'parent-1', false));
        $this->assertNull(RechatActions::finish($payload, '', true));
        $other = ['result' => ['action' => 'toast']];
        $this->assertSame($other, RechatActions::finish($other, 'parent-1', false));
    }

    /** End conversation can be pinned to a scene mood, because a Rechat can now run it. */
    public function testEndConversationTakesSceneMoods(): void
    {
        $this->assertContains(SceneMoodActions::FIELD, ActionEligibility::fields(EndConversationAction::ACTION) ?? []);
    }
}
