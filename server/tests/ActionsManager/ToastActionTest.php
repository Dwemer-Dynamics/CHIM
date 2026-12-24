<?php

/**
 * Tests a toast: no model fields, a boolean result, and the same offer gate as the other argument-free actions.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ComeCloserAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\ToastAction;
use PHPUnit\Framework\TestCase;

final class ToastActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it. Coming closer stays on its own gate.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, true, equipGear: true, toast: false);
        $with = ActionRegistry::builtinRows(true, true, true, true, true, null, false, false, false, false, false, toast: true);

        $this->assertNotContains(ToastAction::ACTION, array_column($without, 'name'));
        $this->assertContains(ToastAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(ComeCloserAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(ToastAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains('MakeAToast', array_column($with, 'name'));
        $this->assertNotContains(ToastAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', ToastAction::actions()[0]);
        $this->assertSame(60, ToastAction::DONOR_COOLDOWN_SECONDS);
        $issued = 10_000_000;
        $then = ComeCloserAction::inGameSeconds($issued);
        $gamets = intdiv(($then + 60) * 100_000 + 863, 864);
        $this->assertTrue(ToastAction::holding($gamets - 1, $issued));
        $this->assertFalse(ToastAction::holding($gamets, $issued));
        $this->assertFalse(ToastAction::holding($issued, $issued + 1));
        $this->assertFalse(ToastAction::holding(50_000_000, 1));
        $this->assertTrue(ToastAction::holding($issued, $issued));
        $this->assertSame('toast', ActionRegistry::find(ToastAction::ACTION)?->resolution);
        $declaration = ActionRegistry::find(ToastAction::ACTION);
        $plain = ['action' => ToastAction::ACTION, 'message' => 'To your health.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['action_target' => self::OWNER]
        )['action']);
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['amount' => 1]
        )['action']);
        $this->assertNull(ToastAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(ToastAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'A toast.']]));
        $this->assertNull(ToastAction::origin(['type' => 'dialogue.companion_comment', 'dialogue' => ['text' => 'A toast.']]));
        $this->assertStringContainsString('Leave the target blank', ToastAction::actions()[0]['description']);
    }

    /**
     * The published field is the JSON boolean true. There is no target, cooldown or completion. A direct toast is
     * receipt-marked only when its line offered receipts, so the bare payload carries no mark.
     */
    public function testTheResultIsOnlyTheBoolean(): void
    {
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            ToastAction::ACTION,
            ToastAction::result()
        );

        $this->assertSame('dialogue.action', $payload['type']);
        $this->assertSame(ToastAction::ACTION, $payload['result']['action']);
        $this->assertTrue($payload['result']['toast']);
        $this->assertIsBool($payload['result']['toast']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertArrayNotHasKey('amount', $payload['result']);
        $this->assertArrayNotHasKey('cooldown_seconds', $payload['result']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $this->assertArrayNotHasKey('completed', $payload['result']);
        $this->assertArrayNotHasKey('applied', $payload['result']);
        $this->assertArrayNotHasKey(ActionReceipt::MESSAGE_FIELD, $payload);
        $encoded = json_encode($payload['result'], JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('"toast":true', $encoded);
        $this->assertStringContainsString('"action":"toast"', $encoded);
        $this->assertStringNotContainsString('"toast":1', $encoded);
        $this->assertTrue(ActionReceipt::covers([
            'action' => ToastAction::ACTION,
            'fields' => ToastAction::result(),
        ]));
    }
}
