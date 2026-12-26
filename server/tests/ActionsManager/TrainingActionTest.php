<?php

/**
 * Tests the training menu: its own flag, no model fields, a boolean result, and receipt names.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\AcceptGiftAction;
use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\OpenInventoryAction;
use Chim\Managers\ActionsManager\TrainingAction;
use PHPUnit\Framework\TestCase;

final class TrainingActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = 'FF000D62';

    /**
     * Training is listed only from its own flag. Inventory and gift stay on theirs.
     */
    public function testTrainingIsGatedApartFromTheOtherMenus(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true);
        $training = ActionRegistry::builtinRows(true, false, false, false, false, training: true);
        $inventory = ActionRegistry::builtinRows(true, false, false, false, false, openInventory: true);

        $this->assertNotContains(TrainingAction::ACTION, array_column($without, 'name'));
        $this->assertNotContains(TrainingAction::ACTION, array_column($inventory, 'name'));
        $this->assertContains(OpenInventoryAction::ACTION, array_column($inventory, 'name'));
        $this->assertContains(TrainingAction::ACTION, array_column($training, 'name'));
        $this->assertNotContains(OpenInventoryAction::ACTION, array_column($training, 'name'));
        $this->assertNotContains(AcceptGiftAction::ACTION, array_column($training, 'name'));
        $this->assertNotContains(TrainingAction::DONOR_NAME, array_column($training, 'name'));
        $this->assertNotContains(TrainingAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', TrainingAction::actions()[0]);
        $this->assertSame('training_menu', ActionRegistry::find(TrainingAction::ACTION)?->resolution);
        $this->assertNotNull(ActionMetadata::definition(ActionMetadata::OWNER, TrainingAction::ACTION));
        $this->assertNull(TrainingAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(TrainingAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Train me.']]));
        $this->assertNull(TrainingAction::origin(['type' => 'dialogue.director', 'dialogue' => ['text' => 'Train me.']]));
        $words = TrainingAction::actions()[0]['summary'] . ' ' . TrainingAction::actions()[0]['description'];
        $this->assertStringContainsString('Leave the target blank', $words);
        $this->assertStringContainsString('Name no skill', $words);
        $this->assertStringNotContainsString('1000', $words);
        $this->assertStringNotContainsString('2.5', $words);
    }

    /**
     * A named target, skill, item or nonzero amount drops the choice in both resolution modes.
     */
    public function testExplicitTargetSkillItemAndNonzeroAmountDropTheChoice(): void
    {
        $name = TrainingAction::ACTION;
        $declaration = ActionRegistry::find($name);
        $plain = ['action' => $name, 'message' => 'I can teach you.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['action_target' => self::OWNER]
        )['action']);
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments(
            $plain, $plain + ['action_item' => 'One-Handed']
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
            ['action' => $name, 'target' => '', 'item' => 'One-Handed', 'amount' => 0],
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

    /**
     * The published field is only the JSON boolean true, on the existing correlation fields.
     */
    public function testTheResultIsOnlyTheBoolean(): void
    {
        $result = TrainingAction::result();
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'origin_request_id' => '44444444-4444-4444-8444-444444444444'],
            42,
            TrainingAction::ACTION,
            $result
        );
        $this->assertSame(TrainingAction::ACTION, $payload['result']['action']);
        $this->assertTrue($payload['result']['training']);
        $this->assertIsBool($payload['result']['training']);
        $this->assertSame(
            ['kind', 'action', 'owner_rid', 'character_id', 'training'],
            array_keys($payload['result'])
        );
        $this->assertSame(self::OWNER, $payload['result']['owner_rid']);
        $this->assertSame(42, $payload['result']['character_id']);
        $this->assertSame(self::CHAIN, $payload['chain_id']);
        $this->assertSame(self::CHAIN, $payload['origin_request_id']);
        $this->assertSame(self::SESSION, $payload['session_id']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertArrayNotHasKey('skill', $payload['result']);
        $this->assertArrayNotHasKey('fee', $payload['result']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $this->assertTrue(ActionReceipt::covers(['action' => TrainingAction::ACTION, 'fields' => $result]));
        $this->assertContains(TrainingAction::ACTION, ActionReceipt::actions());
        $this->assertFalse(ActionReceipt::covers([
            'action' => TrainingAction::ACTION,
            'fields' => ['training' => 1],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => TrainingAction::ACTION,
            'fields' => $result + ['closing_message_id' => 9],
        ]));
        $this->assertSame(
            ['menu_opened', 'menu_not_observed', 'binding_mismatch', 'actors_unavailable', 'superseded', 'pending',
                'menu_busy', 'helper_unavailable', 'actor_lost'],
            TrainingAction::RECEIPT_REASONS
        );
        $this->assertNotContains('throttled', TrainingAction::RECEIPT_REASONS);
        $this->assertNotContains('out_of_reach', TrainingAction::RECEIPT_REASONS);
        foreach (TrainingAction::RECEIPT_REASONS as $reason) {
            $this->assertSame(1, preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason));
        }
    }

}
