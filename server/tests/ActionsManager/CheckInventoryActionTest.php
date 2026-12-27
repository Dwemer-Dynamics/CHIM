<?php

/**
 * Tests the inventory read: no model fields, a boolean result, and one bound observation.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\CheckInventoryAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CheckInventoryActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it. Inspect and look-around stay on their own gates.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, false);
        $with = ActionRegistry::builtinRows(true, true, true, true, true, null, false, true);

        $this->assertNotContains(CheckInventoryAction::ACTION, array_column($without, 'name'));
        $this->assertContains(CheckInventoryAction::ACTION, array_column($with, 'name'));
        $this->assertContains(InspectAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains('inspect_surroundings', array_column($with, 'name'));
        $this->assertContains('inspect_surroundings', array_column($without, 'name'));
        $this->assertNotContains(CheckInventoryAction::DONOR_NAME, array_column($with, 'name'));
        $this->assertNotContains(CheckInventoryAction::DONOR_ALIAS, array_column($with, 'name'));
        $this->assertSame('ListInventory', CheckInventoryAction::DONOR_ALIAS);
        $this->assertNotContains(CheckInventoryAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', CheckInventoryAction::actions()[0]);
        $this->assertSame('inventory', ActionRegistry::find(CheckInventoryAction::ACTION)?->resolution);
        $this->assertNull(CheckInventoryAction::origin(['type' => 'dialogue.request']));
        $this->assertStringContainsString('optional item name is ignored', CheckInventoryAction::actions()[0]['description']);
        $this->assertSame(
            'Reply with one short in-character line about the inventory result below. Do not ask follow-up questions.',
            CheckInventoryAction::followUp()
        );
    }

    /**
     * An empty target is ignored. A supplied name, item or amount resolves nothing.
     */
    public function testASuppliedNameDropsTheAction(): void
    {
        $offered = [CheckInventoryAction::ACTION => CheckInventoryAction::actions()[0]];

        $this->assertSame(
            ['action' => CheckInventoryAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => CheckInventoryAction::ACTION, 'target' => '', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            )
        );
        foreach (['target' => 'Potion', 'item' => 'Sword'] as $field => $value) {
            $answer = ['action' => CheckInventoryAction::ACTION, 'target' => '', 'item' => '', 'amount' => 0, $field => $value];
            $this->assertSame(['action' => ''], ActionResolver::fieldsFor($answer, $offered, [], []));
        }
        $this->assertSame(
            ['action' => CheckInventoryAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => CheckInventoryAction::ACTION, 'target' => '', 'item' => '', 'amount' => 1],
                $offered,
                [],
                []
            )
        );
    }

    /**
     * A single-step reply keeps the exact name. A donor alias or a filled argument is not that action.
     */
    public function testSingleStepReplyKeepsTheExactNameAndDropsAFilledArgument(): void
    {
        $declaration = ActionRegistry::find(CheckInventoryAction::ACTION);
        $plain = ['action' => CheckInventoryAction::ACTION, 'message' => 'Let me see.'];
        $offered = [['name' => CheckInventoryAction::ACTION]];

        $this->assertNotNull($declaration);
        $this->assertFalse($declaration->suppliedReplyArguments($plain + ['mode' => ' ', 'action_target' => '', 'amount' => 0]));
        $kept = $plain + ['mode' => '', 'action_target' => ''];
        $this->assertSame($kept, $declaration->withoutUnsupportedSingleStepArguments($kept, $kept));
        $filled = $plain + ['action_item' => 'Potion'];
        $this->assertTrue($declaration->suppliedReplyArguments($filled));
        $this->assertSame('', $declaration->withoutUnsupportedSingleStepArguments($filled, $filled)['action']);
        $this->assertSame('', $declaration->withoutUnsupportedSingleStepArguments($plain, $filled)['action']);
        $this->assertSame('Let me see.', $declaration->withoutUnsupportedSingleStepArguments($filled, $filled)['message']);
        $this->assertFalse(ActionRegistry::find('offer_sale')?->suppliedReplyArguments($plain + ['action_item' => 'Potion']));
        $this->assertSame(CheckInventoryAction::ACTION, TurnActionSet::reconcileReply($offered, $plain, $plain)['action']);
        foreach ([CheckInventoryAction::DONOR_NAME, CheckInventoryAction::DONOR_ALIAS] as $alias) {
            $this->assertSame('', TurnActionSet::reconcileReply($offered, ['action' => $alias], ['action' => $alias])['action']);
        }
        $this->assertNotContains(CheckInventoryAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
    }

    /**
     * The published action is boolean true and carries the line's binding, with no target.
     */
    public function testThePayloadIsBooleanTrueAndHasNoTarget(): void
    {
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            'req',
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER],
            42,
            CheckInventoryAction::ACTION,
            CheckInventoryAction::result()
        );

        $this->assertSame([
            'type' => 'dialogue.action',
            'origin_request_id' => 'req',
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
            'gamets' => 1,
            'gametm' => 2,
            'result' => [
                'kind' => 'npc_action',
                'action' => 'check_inventory',
                'owner_rid' => self::OWNER,
                'character_id' => 42,
                'check_inventory' => true,
            ],
        ], $payload);
        $this->assertIsBool($payload['result']['check_inventory']);
        $this->assertTrue($payload['result']['check_inventory']);
    }

    /**
     * The observation must match the stored action, and a second report is refused.
     */
    public function testTheObservationMustMatchAndIsNotReplayed(): void
    {
        $now = new DateTimeImmutable('2026-11-27 12:00:00 UTC');
        $payload = [
            'type' => 'dialogue.action',
            'origin_request_id' => 'req',
            'chain_id' => self::CHAIN,
            'session_id' => self::SESSION,
            'result' => [
                'kind' => 'npc_action',
                'action' => CheckInventoryAction::ACTION,
                'owner_rid' => self::OWNER,
                'character_id' => 42,
                'check_inventory' => true,
            ],
        ];
        $request = ['playthrough_id' => self::PLAYTHROUGH];
        $input = [
            'session_id' => self::SESSION,
            'chain_id' => self::CHAIN,
            'playthrough_id' => self::PLAYTHROUGH,
            'routing' => ['listener_rid' => self::OWNER],
            InspectAction::MESSAGE_FIELD => 9,
        ];

        $this->assertSame(
            ['inventory' => true, 'chain_id' => self::CHAIN, 'character_id' => 42],
            CheckInventoryAction::accept(
                'dialogue.action',
                $payload,
                $request,
                MessageStatus::Delivered,
                $now,
                $input,
                $now,
                false
            )
        );
        $this->assertNull(CheckInventoryAction::accept(
            'dialogue.action',
            $payload,
            $request,
            MessageStatus::Delivered,
            $now,
            $input,
            $now,
            true
        ));
        $wrongChain = $input;
        $wrongChain['chain_id'] = '55555555-5555-4555-8555-555555555555';
        $this->assertNull(CheckInventoryAction::accept(
            'dialogue.action',
            $payload,
            $request,
            MessageStatus::Delivered,
            $now,
            $wrongChain,
            $now,
            false
        ));
        $integer = $payload;
        $integer['result']['check_inventory'] = 1;
        $this->assertNull(CheckInventoryAction::accept(
            'dialogue.action',
            $integer,
            $request,
            MessageStatus::Delivered,
            $now,
            $input,
            $now,
            false
        ));
        $named = $payload;
        $named['result']['target'] = 'Potion';
        $this->assertNull(CheckInventoryAction::accept(
            'dialogue.action',
            $named,
            $request,
            MessageStatus::Completed,
            $now,
            $input,
            $now,
            false
        ));
    }
}
