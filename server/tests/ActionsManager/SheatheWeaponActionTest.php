<?php

/**
 * Tests sheathing a drawn weapon: no model fields, a boolean result, and the same offer gate as the other argument-free actions.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\EndConversationAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use PHPUnit\Framework\TestCase;

final class SheatheWeaponActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it. Ending the exchange stays on its own gate.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, false);
        $with = ActionRegistry::builtinRows(true, true, true, true, true, null, false, false, false, true);

        $this->assertNotContains(SheatheWeaponAction::ACTION, array_column($without, 'name'));
        $this->assertContains(SheatheWeaponAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(EndConversationAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains('inspect_surroundings', array_column($with, 'name'));
        $this->assertNotContains('check_inventory', array_column($with, 'name'));
        $this->assertNotContains(SheatheWeaponAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains(SheatheWeaponAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', SheatheWeaponAction::actions()[0]);
        $this->assertSame('weapon', ActionRegistry::find(SheatheWeaponAction::ACTION)?->resolution);
        $declaration = ActionRegistry::find(SheatheWeaponAction::ACTION);
        $plain = ['action' => SheatheWeaponAction::ACTION, 'message' => 'Away it goes.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['action_target' => self::OWNER]
        )['action']);
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['amount' => 1]
        )['action']);
        $this->assertNull(SheatheWeaponAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(SheatheWeaponAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Put it away.']]));
        $this->assertNull(SheatheWeaponAction::origin(['type' => 'dialogue.companion_comment', 'dialogue' => ['text' => 'Put it away.']]));
        $this->assertStringContainsString('Leave the target blank', SheatheWeaponAction::actions()[0]['description']);
    }

    /**
     * The published field is the JSON boolean true and nothing else. There is no closing message id.
     */
    public function testTheResultIsOnlyTheBoolean(): void
    {
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            SheatheWeaponAction::ACTION,
            SheatheWeaponAction::result()
        );

        $this->assertSame(SheatheWeaponAction::ACTION, $payload['result']['action']);
        $this->assertTrue($payload['result']['sheathe_weapon']);
        $this->assertIsBool($payload['result']['sheathe_weapon']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertArrayNotHasKey('amount', $payload['result']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $this->assertTrue(ActionReceipt::covers([
            'action' => SheatheWeaponAction::ACTION,
            'fields' => SheatheWeaponAction::result(),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => SheatheWeaponAction::ACTION,
            'fields' => [SheatheWeaponAction::RESULT_FIELD => 1],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => SheatheWeaponAction::ACTION,
            'fields' => SheatheWeaponAction::result() + ['closing_message_id' => 9],
        ]));
    }
}
