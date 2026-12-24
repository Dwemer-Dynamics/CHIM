<?php

/**
 * Tests coming closer to the player: no model fields, a boolean result, and the same offer gate as the other argument-free actions.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\EndConversationAction;
use Chim\Managers\ActionsManager\SheatheWeaponAction;
use PHPUnit\Framework\TestCase;

final class ComeCloserActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it. Sheathing and ending the exchange stay on their own gates.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, false);
        $with = ActionRegistry::builtinRows(true, true, true, true, true, null, false, false, false, false, true);

        $this->assertNotContains(ComeCloserAction::ACTION, array_column($without, 'name'));
        $this->assertContains(ComeCloserAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(SheatheWeaponAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(EndConversationAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains('inspect_surroundings', array_column($with, 'name'));
        $this->assertNotContains('check_inventory', array_column($with, 'name'));
        $this->assertNotContains(ComeCloserAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains(ComeCloserAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', ComeCloserAction::actions()[0]);
        $this->assertSame(120, ComeCloserAction::DONOR_COOLDOWN_SECONDS);
        $this->assertSame((int) floor(10_000_000 * 0.00864), ComeCloserAction::inGameSeconds(10_000_000));
        $this->assertSame(0, ComeCloserAction::inGameSeconds(0));
        $this->assertSame(0, ComeCloserAction::inGameSeconds(1));
        $issued = 10_000_000;
        $then = ComeCloserAction::inGameSeconds($issued);
        $gamets = intdiv(($then + 120) * 100_000 + 863, 864);
        $this->assertTrue(ComeCloserAction::holding($gamets - 1, $issued));
        $this->assertFalse(ComeCloserAction::holding($gamets, $issued));
        $this->assertFalse(ComeCloserAction::holding($issued, $issued + 1));
        $this->assertFalse(ComeCloserAction::holding(50_000_000, 1));
        $this->assertTrue(ComeCloserAction::holding($issued, $issued));
        $this->assertSame('approach', ActionRegistry::find(ComeCloserAction::ACTION)?->resolution);
        $declaration = ActionRegistry::find(ComeCloserAction::ACTION);
        $plain = ['action' => ComeCloserAction::ACTION, 'message' => 'I am coming.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['action_target' => self::OWNER]
        )['action']);
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['amount' => 1]
        )['action']);
        $this->assertNull(ComeCloserAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(ComeCloserAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Come here.']]));
        $this->assertNull(ComeCloserAction::origin(['type' => 'dialogue.companion_comment', 'dialogue' => ['text' => 'Come here.']]));
        $this->assertStringContainsString('Leave the target blank', ComeCloserAction::actions()[0]['description']);
    }

    /**
     * The published field is the JSON boolean true and nothing else. There is no target, cooldown or closing message id.
     */
    public function testTheResultIsOnlyTheBoolean(): void
    {
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            ComeCloserAction::ACTION,
            ComeCloserAction::result()
        );

        $this->assertSame(ComeCloserAction::ACTION, $payload['result']['action']);
        $this->assertTrue($payload['result']['come_closer']);
        $this->assertIsBool($payload['result']['come_closer']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertArrayNotHasKey('amount', $payload['result']);
        $this->assertArrayNotHasKey('cooldown_seconds', $payload['result']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $encoded = json_encode($payload['result'], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"come_closer":true', $encoded);
        $this->assertStringNotContainsString('"come_closer":1', $encoded);
        $this->assertTrue(ActionReceipt::covers([
            'action' => ComeCloserAction::ACTION,
            'fields' => ComeCloserAction::result(),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => ComeCloserAction::ACTION,
            'fields' => [ComeCloserAction::RESULT_FIELD => 1],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => ComeCloserAction::ACTION,
            'fields' => ComeCloserAction::result() + ['closing_message_id' => 9],
        ]));
    }
}
