<?php

/**
 * Tests paying a guard bounty: no model fields, a quote from the observation, and a separate offer gate.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\AddBountyAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\EndConversationAction;
use Chim\Managers\ActionsManager\ForgiveCrimeAction;
use Chim\Managers\ActionsManager\PayBountyAction;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class PayBountyActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';

    /**
     * The action is listed only on its own gate. Forgiveness, adding a bounty, and Director stay separate.
     */
    public function testTheActionIsGatedApartFromTheOtherBountyActions(): void
    {
        $forgive = ActionRegistry::builtinRows(true, false, false, false, false, [], false, false, false, false, false, false, false, [], true);
        $add = ActionRegistry::builtinRows(true, false, false, false, false, [], false, false, false, false, false, false, false, [], false, false, false, true);
        $pay = ActionRegistry::builtinRows(true, false, false, false, false, [], false, false, false, false, false, false, false, [], false, false, false, false, true);
        $olderGame = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, true, true, true, [], true, true, true, true, false);

        $this->assertSame([ForgiveCrimeAction::ACTION], array_column($forgive, 'name'));
        $this->assertSame([AddBountyAction::ACTION], array_column($add, 'name'));
        $this->assertSame([PayBountyAction::ACTION], array_column($pay, 'name'));
        $this->assertNotContains(PayBountyAction::ACTION, array_column($olderGame, 'name'));
        $this->assertNotContains(PayBountyAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertNotContains(EndConversationAction::ACTION, array_column($pay, 'name'));
        $this->assertArrayNotHasKey('arguments', PayBountyAction::actions()[0]);
        $this->assertSame('bounty', ActionRegistry::find(PayBountyAction::ACTION)?->resolution);
        $this->assertNotNull(ActionMetadata::definition(ActionMetadata::OWNER, PayBountyAction::ACTION));
        $this->assertNull(PayBountyAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(PayBountyAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'I will pay.']]));
        $this->assertNull(PayBountyAction::origin(['type' => 'dialogue.director', 'dialogue' => ['text' => 'I will pay.']]));
        $words = PayBountyAction::actions()[0]['summary'] . ' ' . PayBountyAction::actions()[0]['description'];
        $this->assertStringNotContainsString('00086EEE', $words);
        $this->assertStringNotContainsString('faction', strtolower($words));
        $this->assertStringContainsString('Leave the target blank', $words);

        $declaration = ActionRegistry::find(PayBountyAction::ACTION);
        $plain = ['action' => PayBountyAction::ACTION, 'message' => 'Pay the fine and be done.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain + ['amount' => 40])['action']);

        $offered = [PayBountyAction::ACTION => PayBountyAction::actions()[0]];
        $this->assertSame(
            ['action' => PayBountyAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => PayBountyAction::ACTION, 'target' => '', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            )
        );
        $this->assertSame(
            ['action' => PayBountyAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => PayBountyAction::ACTION, 'target' => '', 'item' => '', 'amount' => 40],
                $offered,
                [],
                []
            )
        );
    }

    /**
     * The published quote keeps the wire plugin, the folded runtime id, and the known positive total.
     */
    public function testTheQuoteComesFromTheObservation(): void
    {
        $rid = RuntimeId::tryParse('0x86eee');
        $decoded = new PluginFormId($rid, 'skyrim.esm', 'Skyrim.esm', '00086EEE', false);
        $observation = [
            'total' => 40,
            'faction_rid' => '0x86eee',
            'faction_plugin' => 'Skyrim.ESM',
        ];
        $quote = PayBountyAction::published($observation, $decoded);

        $this->assertSame([
            'faction_rid' => '00086EEE',
            'faction_plugin' => 'Skyrim.ESM',
            'amount' => 40,
        ], $quote);
        $this->assertNull(PayBountyAction::published(['total' => 0] + $observation, $decoded));
        $this->assertNull(PayBountyAction::published(['total' => null] + $observation, $decoded));
        $this->assertNull(PayBountyAction::published($observation, null));
        $this->assertNull(PayBountyAction::result(['faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm'], 0));
        $this->assertTrue(PayBountyAction::CONFISCATE_STOLEN_ITEMS);
        $this->assertFalse(PayBountyAction::SEND_TO_JAIL);
        $this->assertSame(12, PayBountyAction::SPEECH_WAIT_SECONDS);

        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => 'FF000D62'],
            42,
            PayBountyAction::ACTION,
            [PayBountyAction::RESULT_FIELD => $quote]
        );
        $this->assertSame(PayBountyAction::ACTION, $payload['result']['action']);
        $this->assertSame($quote, $payload['result']['pay_bounty']);
        $this->assertSame('FF000D62', $payload['result']['owner_rid']);
        $this->assertSame(42, $payload['result']['character_id']);
        $this->assertSame(self::CHAIN, $payload['chain_id']);
        $this->assertSame(self::SESSION, $payload['session_id']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $this->assertArrayNotHasKey('target', $payload['result']);
        $this->assertArrayNotHasKey('trade_gold', $payload['result']);
        $payload['result']['closing_message_id'] = 91;
        $this->assertSame($quote, $payload['result']['pay_bounty']);
        $this->assertSame(91, $payload['result']['closing_message_id']);

        $this->assertTrue(ActionReceipt::covers([
            'action' => PayBountyAction::ACTION,
            'fields' => [PayBountyAction::RESULT_FIELD => $quote],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => PayBountyAction::ACTION,
            'fields' => [PayBountyAction::RESULT_FIELD => $quote, 'closing_message_id' => 91],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => PayBountyAction::ACTION,
            'fields' => [PayBountyAction::RESULT_FIELD => ['faction_rid' => '00086EEE', 'faction_plugin' => 'Skyrim.esm', 'amount' => 0]],
        ]));
        $this->assertSame(
            ['binding_mismatch', 'actors_unavailable', 'actor_not_eligible', 'superseded', 'helper_unavailable', 'not_observed', 'unobservable', 'cancelled'],
            PayBountyAction::SHARED_RECEIPT_REASONS
        );
        $this->assertSame(['bounty_paid'], PayBountyAction::RECEIPT_REASONS);
    }
}
