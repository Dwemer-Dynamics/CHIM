<?php

/**
 * Tests opening an inventory menu and a gift menu: separate gates, no model fields, and a boolean result.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\AcceptGiftAction;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\ConfirmedTrading;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\OpenInventoryAction;
use PHPUnit\Framework\TestCase;

final class OpenInventoryActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = 'FF000D62';

    /**
     * Each menu is listed only from its own flag. A sale and the other menu stay off that flag.
     */
    public function testEachMenuIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true);
        $inventory = ActionRegistry::builtinRows(true, false, false, false, false, null, false, false, false, false, false, false, false, [], false, true, false);
        $gift = ActionRegistry::builtinRows(true, false, false, false, false, null, false, false, false, false, false, false, false, [], false, false, true);

        $this->assertNotContains(OpenInventoryAction::ACTION, array_column($without, 'name'));
        $this->assertNotContains(AcceptGiftAction::ACTION, array_column($without, 'name'));
        $this->assertContains(OpenInventoryAction::ACTION, array_column($inventory, 'name'));
        $this->assertNotContains(AcceptGiftAction::ACTION, array_column($inventory, 'name'));
        $this->assertNotContains(ConfirmedTrading::ACTION, array_column($inventory, 'name'));
        $this->assertContains(AcceptGiftAction::ACTION, array_column($gift, 'name'));
        $this->assertNotContains(OpenInventoryAction::ACTION, array_column($gift, 'name'));
        $this->assertNotContains(OpenInventoryAction::DONOR_NAME, array_column($inventory, 'name'));
        $this->assertNotContains(AcceptGiftAction::DONOR_NAME, array_column($gift, 'name'));
        $this->assertNotContains(OpenInventoryAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertNotContains(AcceptGiftAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', OpenInventoryAction::actions()[0]);
        $this->assertArrayNotHasKey('arguments', AcceptGiftAction::actions()[0]);
        $this->assertSame('inventory_open', ActionRegistry::find(OpenInventoryAction::ACTION)?->resolution);
        $this->assertSame('gift_menu', ActionRegistry::find(AcceptGiftAction::ACTION)?->resolution);
        $this->assertNull(OpenInventoryAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(AcceptGiftAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Here.']]));
        $this->assertStringContainsString('Leave the target blank', OpenInventoryAction::actions()[0]['description']);
        $this->assertStringContainsString('Name no item', AcceptGiftAction::actions()[0]['description']);
    }

    /**
     * A named target, item or nonzero amount drops the choice in both resolution modes.
     */
    public function testExplicitTargetItemAndNonzeroAmountDropTheChoice(): void
    {
        foreach ([OpenInventoryAction::ACTION, AcceptGiftAction::ACTION] as $name) {
            $declaration = ActionRegistry::find($name);
            $plain = ['action' => $name, 'message' => 'Have a look.'];
            $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
            $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
                $plain, $plain + ['action_target' => self::OWNER]
            )['action']);
            $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
                $plain, $plain + ['action_item' => 'Gold']
            )['action']);
            $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
                $plain, $plain + ['amount' => 1]
            )['action']);
            $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments(
                $plain, $plain + ['amount' => 0, 'target' => '', 'item' => '']
            ));
            $offered = [$name => ['name' => $name]];
            $this->assertSame(['action' => $name], ActionResolver::fieldsFor(
                ['action' => $name, 'target' => '', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            ));
            $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
                ['action' => $name, 'target' => 'player', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            ));
            $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
                ['action' => $name, 'target' => '', 'item' => 'sword', 'amount' => 0],
                $offered,
                [],
                []
            ));
            $this->assertSame(['action' => $name], ActionResolver::fieldsFor(
                ['action' => $name, 'target' => '', 'item' => '', 'amount' => 2],
                $offered,
                [],
                []
            ));
        }
    }

    /**
     * Each published field is the JSON boolean true. The receipt mark accepts that and the native reason codes.
     */
    public function testTheResultIsOnlyTheBoolean(): void
    {
        foreach ([
            [OpenInventoryAction::ACTION, OpenInventoryAction::result(), 'open_inventory'],
            [AcceptGiftAction::ACTION, AcceptGiftAction::result(), 'accept_gift'],
        ] as [$action, $result, $field]) {
            $payload = DialogueActions::payload(
                ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
                self::CHAIN,
                ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
                42,
                $action,
                $result
            );
            $this->assertSame($action, $payload['result']['action']);
            $this->assertTrue($payload['result'][$field]);
            $this->assertIsBool($payload['result'][$field]);
            $this->assertArrayNotHasKey('target', $payload['result']);
            $this->assertArrayNotHasKey('item', $payload['result']);
            $this->assertArrayNotHasKey('amount', $payload['result']);
            $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
            $this->assertTrue(ActionReceipt::covers(['action' => $action, 'fields' => $result]));
            $this->assertFalse(ActionReceipt::covers([
                'action' => $action,
                'fields' => [$field => 1],
            ]));
            $this->assertFalse(ActionReceipt::covers([
                'action' => $action,
                'fields' => $result + ['closing_message_id' => 9],
            ]));
        }
        $this->assertSame(
            ['menu_opened', 'menu_not_observed', 'throttled', 'pending'],
            OpenInventoryAction::RECEIPT_REASONS
        );
        $this->assertSame(OpenInventoryAction::RECEIPT_REASONS, AcceptGiftAction::RECEIPT_REASONS);
        foreach (OpenInventoryAction::RECEIPT_REASONS as $reason) {
            $this->assertSame(1, preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason));
        }
    }
}
