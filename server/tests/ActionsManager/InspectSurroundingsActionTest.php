<?php

/**
 * Tests the look-around action: no model fields, a boolean result, and one bound observation.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\InspectAction;
use Chim\Managers\ActionsManager\InspectSurroundingsAction;
use Chim\Managers\ActionsManager\TurnActionSet;
use Chim\Managers\MessageHandler\Message\MessageStatus;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class InspectSurroundingsActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const PLAYTHROUGH = '11111111-1111-4111-8111-111111111111';
    private const OWNER = 'FF000D62';

    /**
     * The action is listed only when the line offered it, and Director does not get it.
     */
    public function testTheActionIsGatedAndHasNoArguments(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, false);
        $with = ActionRegistry::builtinRows(true, true, true, true, true, null, true);

        $this->assertNotContains(InspectSurroundingsAction::ACTION, array_column($without, 'name'));
        $this->assertContains(InspectSurroundingsAction::ACTION, array_column($with, 'name'));
        $this->assertNotContains(InspectSurroundingsAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', InspectSurroundingsAction::actions()[0]);
        $this->assertSame('surroundings', ActionRegistry::find(InspectSurroundingsAction::ACTION)?->resolution);
        $this->assertNull(InspectSurroundingsAction::origin(['type' => 'dialogue.request']));
    }

    /**
     * The reply after the report keeps the editable wording, then tells the NPC to add to its earlier line, not repeat it.
     */
    public function testTheFollowUpAddsToTheEarlierLineInsteadOfRepeatingIt(): void
    {
        $followUp = InspectSurroundingsAction::followUp();

        $this->assertStringStartsWith(InspectSurroundingsAction::FOLLOW_UP . ' ', $followUp);
        $this->assertStringEndsWith(InspectSurroundingsAction::FOLLOW_UP_RULES, $followUp);
        $this->assertStringContainsString('Do not repeat or rephrase it', $followUp);
        $this->assertStringContainsString('Do not ask follow-up questions.', $followUp);
    }

    /**
     * An empty target is ignored. A supplied target, item or amount resolves nothing.
     */
    public function testASuppliedFieldDropsTheAction(): void
    {
        $offered = [InspectSurroundingsAction::ACTION => InspectSurroundingsAction::actions()[0]];

        $this->assertSame(
            ['action' => InspectSurroundingsAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => InspectSurroundingsAction::ACTION, 'target' => '', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            )
        );
        foreach (['none', 'None', 'null', 'n/a'] as $blank) {
            $this->assertSame(
                ['action' => InspectSurroundingsAction::ACTION],
                ActionResolver::fieldsFor(
                    ['action' => InspectSurroundingsAction::ACTION, 'target' => $blank, 'item' => $blank, 'amount' => 0],
                    $offered,
                    [],
                    []
                )
            );
        }
        foreach (['target' => 'Lydia', 'item' => 'Sword'] as $field => $value) {
            $answer = ['action' => InspectSurroundingsAction::ACTION, 'target' => '', 'item' => '', 'amount' => 0, $field => $value];
            $this->assertSame(['action' => ''], ActionResolver::fieldsFor($answer, $offered, [], []));
        }
        $this->assertSame(
            ['action' => InspectSurroundingsAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => InspectSurroundingsAction::ACTION, 'target' => '', 'item' => '', 'amount' => 1],
                $offered,
                [],
                []
            )
        );
    }

    /**
     * A single-step reply may leave the schema's argument fields empty. A filled one is not dispatched.
     */
    public function testSingleStepReplyKeepsAnEmptyArgumentAndDropsAFilledOne(): void
    {
        $declaration = ActionRegistry::find(InspectSurroundingsAction::ACTION);
        $plain = ['action' => InspectSurroundingsAction::ACTION, 'message' => 'I will look.'];
        $empty = $plain + ['mode' => '', 'action_target' => '', 'action_item' => '', 'amount' => 0];

        $this->assertNotNull($declaration);
        $this->assertFalse($declaration->suppliedReplyArguments($plain));
        $this->assertFalse($declaration->suppliedReplyArguments($empty));
        $this->assertFalse($declaration->suppliedReplyArguments($plain + ['amount' => '0']));
        $this->assertSame($plain, $declaration->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame($empty, $declaration->withoutUnsupportedSingleStepArguments($empty, $empty));
        foreach (['mode' => 'near', 'action_target' => 'Lydia', 'action_item' => 'Sword', 'amount' => 1] as $field => $value) {
            $filled = $plain + [$field => $value];
            $this->assertTrue($declaration->suppliedReplyArguments($filled));
            $this->assertSame('', $declaration->withoutUnsupportedSingleStepArguments($filled, $filled)['action']);
            $this->assertSame('I will look.', $declaration->withoutUnsupportedSingleStepArguments($filled, $filled)['message']);
        }
        $this->assertSame($plain, $declaration->withoutUnsupportedSingleStepArguments($plain, ['action' => '']));
        $offered = [['name' => InspectSurroundingsAction::ACTION], ['name' => 'offer_sale']];
        $this->assertSame(
            InspectSurroundingsAction::ACTION,
            TurnActionSet::reconcileReply($offered, $plain, $plain)['action']
        );
        $this->assertSame('', TurnActionSet::reconcileReply($offered, ['action' => 'LookAround'], ['action' => 'LookAround'])['action']);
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
            InspectSurroundingsAction::ACTION,
            InspectSurroundingsAction::result()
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
                'action' => 'inspect_surroundings',
                'owner_rid' => self::OWNER,
                'character_id' => 42,
                'inspect_surroundings' => true,
            ],
        ], $payload);
        $this->assertIsBool($payload['result']['inspect_surroundings']);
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
                'action' => InspectSurroundingsAction::ACTION,
                'owner_rid' => self::OWNER,
                'character_id' => 42,
                'inspect_surroundings' => true,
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
            ['surroundings' => true, 'chain_id' => self::CHAIN, 'character_id' => 42],
            InspectSurroundingsAction::accept(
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
        $this->assertNull(InspectSurroundingsAction::accept(
            'dialogue.action',
            $payload,
            $request,
            MessageStatus::Delivered,
            $now,
            $input,
            $now,
            true
        ));
        $wrongOwner = $input;
        $wrongOwner['routing'] = ['listener_rid' => 'FF000123'];
        $this->assertNull(InspectSurroundingsAction::accept(
            'dialogue.action',
            $payload,
            $request,
            MessageStatus::Delivered,
            $now,
            $wrongOwner,
            $now,
            false
        ));
        $integer = $payload;
        $integer['result']['inspect_surroundings'] = 1;
        $this->assertNull(InspectSurroundingsAction::accept(
            'dialogue.action',
            $integer,
            $request,
            MessageStatus::Delivered,
            $now,
            $input,
            $now,
            false
        ));
        $otherPlaythrough = $request;
        $otherPlaythrough['playthrough_id'] = '44444444-4444-4444-8444-444444444444';
        $this->assertNull(InspectSurroundingsAction::accept(
            'dialogue.action',
            $payload,
            $otherPlaythrough,
            MessageStatus::Completed,
            $now,
            $input,
            $now,
            false
        ));
    }
}
