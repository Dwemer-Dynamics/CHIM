<?php

/**
 * Tests ending a conversation: no model fields, a boolean result, and the same offer gate as the other argument-free actions.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\EndConversationAction;
use Chim\Managers\ActionsManager\InspectAction;
use PHPUnit\Framework\TestCase;

final class EndConversationActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it. Inspect and the other reads stay on their own gates.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, false);
        $with = ActionRegistry::builtinRows(true, true, true, true, true, null, false, false, true);

        $this->assertNotContains(EndConversationAction::ACTION, array_column($without, 'name'));
        $this->assertContains(EndConversationAction::ACTION, array_column($with, 'name'));
        $this->assertContains(InspectAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains('inspect_surroundings', array_column($with, 'name'));
        $this->assertNotContains('check_inventory', array_column($with, 'name'));
        $this->assertNotContains(EndConversationAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains(EndConversationAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', EndConversationAction::actions()[0]);
        $this->assertSame('conversation', ActionRegistry::find(EndConversationAction::ACTION)?->resolution);
        $declaration = ActionRegistry::find(EndConversationAction::ACTION);
        $plain = ['action' => EndConversationAction::ACTION, 'message' => 'Goodbye.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['action_target' => self::OWNER]
        )['action']);
        $this->assertNull(EndConversationAction::origin(['type' => 'dialogue.request']));
        $this->assertStringContainsString('Leave the target blank', EndConversationAction::actions()[0]['description']);
    }

    /**
     * The published field is the JSON boolean true and nothing else.
     */
    public function testTheResultIsOnlyTheBoolean(): void
    {
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            EndConversationAction::ACTION,
            EndConversationAction::result()
        );

        $this->assertSame(EndConversationAction::ACTION, $payload['result']['action']);
        $this->assertTrue($payload['result']['end_conversation']);
        $this->assertIsBool($payload['result']['end_conversation']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertTrue(ActionReceipt::covers([
            'action' => EndConversationAction::ACTION,
            'fields' => EndConversationAction::result(),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => EndConversationAction::ACTION,
            'fields' => [EndConversationAction::RESULT_FIELD => 1],
        ]));
    }
}
