<?php

/**
 * Tests arresting a player: no model fields, a faction from the observation, and a separate offer gate.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionMetadata;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\ArrestPlayerAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\PayBountyAction;
use Chim\Managers\ReferenceResolver\PluginFormId;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class ArrestPlayerActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';

    /**
     * The action is listed only on its own gate. Pay bounty and Director stay separate.
     */
    public function testTheActionIsGatedApartFromPayBounty(): void
    {
        $arrest = ActionRegistry::builtinRows(true, false, false, false, false, [], arrestPlayer: true);
        $pay = ActionRegistry::builtinRows(true, false, false, false, false, [], payBounty: true);
        $olderGame = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, true, true, true, [], true, true, true, true, true, true);

        $this->assertSame([ArrestPlayerAction::ACTION], array_column($arrest, 'name'));
        $this->assertSame([PayBountyAction::ACTION], array_column($pay, 'name'));
        $this->assertNotContains(ArrestPlayerAction::ACTION, array_column($olderGame, 'name'));
        $this->assertNotContains(ArrestPlayerAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertArrayNotHasKey('arguments', ArrestPlayerAction::actions()[0]);
        $this->assertSame('arrest', ActionRegistry::find(ArrestPlayerAction::ACTION)?->resolution);
        $this->assertNotNull(ActionMetadata::definition(ActionMetadata::OWNER, ArrestPlayerAction::ACTION));
        $this->assertNull(ArrestPlayerAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(ArrestPlayerAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Arrest me.']]));
        $this->assertNull(ArrestPlayerAction::origin(['type' => 'dialogue.director', 'dialogue' => ['text' => 'Arrest me.']]));
        $words = ArrestPlayerAction::actions()[0]['summary'] . ' ' . ArrestPlayerAction::actions()[0]['description'];
        $this->assertStringNotContainsString('00086EEE', $words);
        $this->assertStringNotContainsString('faction', strtolower($words));
        $this->assertStringNotContainsString('confiscat', strtolower($words));
        $this->assertStringContainsString('Leave the target blank', $words);
        $this->assertStringContainsString('You do not choose that answer', $words);

        $declaration = ActionRegistry::find(ArrestPlayerAction::ACTION);
        $plain = ['action' => ArrestPlayerAction::ACTION, 'message' => 'You are under arrest.'];
        $this->assertSame($plain, $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain));
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain + ['amount' => 40])['action']);
        $this->assertSame('', $declaration?->withoutUnsupportedSingleStepArguments($plain, $plain + ['target' => 'submit'])['action']);

        $offered = [ArrestPlayerAction::ACTION => ArrestPlayerAction::actions()[0]];
        $this->assertSame(
            ['action' => ArrestPlayerAction::ACTION],
            ActionResolver::fieldsFor(
                ['action' => ArrestPlayerAction::ACTION, 'target' => '', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            )
        );
        $this->assertSame(
            ['action' => ''],
            ActionResolver::fieldsFor(
                ['action' => ArrestPlayerAction::ACTION, 'target' => 'resist', 'item' => '', 'amount' => 0],
                $offered,
                [],
                []
            )
        );
    }

    /**
     * The published faction keeps the original plugin text and the folded runtime id, including a known zero total.
     */
    public function testTheFactionComesFromTheObservation(): void
    {
        $rid = RuntimeId::tryParse('0x86eee');
        $decoded = new PluginFormId($rid, 'skyrim.esm', 'Skyrim.esm', '00086EEE', false);
        $observation = [
            'total' => 0,
            'faction_rid' => '0x86eee',
            'faction_plugin' => 'Skyrim.ESM',
        ];
        $faction = ArrestPlayerAction::faction($observation, $decoded);

        $this->assertSame([
            'faction_rid' => '00086EEE',
            'faction_plugin' => 'Skyrim.ESM',
        ], $faction);
        $this->assertSame($faction, ArrestPlayerAction::faction(['total' => 40] + $observation, $decoded));
        $this->assertNull(ArrestPlayerAction::faction(['total' => null] + $observation, $decoded));
        $this->assertNull(ArrestPlayerAction::faction($observation, null));
        $this->assertNull(ArrestPlayerAction::faction(['total' => -1] + $observation, $decoded));
        $this->assertTrue(ArrestPlayerAction::REMOVE_STOLEN_ITEMS);
        $this->assertTrue(ArrestPlayerAction::SEND_TO_JAIL);
        $this->assertSame(12, ArrestPlayerAction::SPEECH_WAIT_SECONDS);

        $result = ArrestPlayerAction::result($faction);
        $this->assertSame(['faction_rid', 'faction_plugin'], array_keys($result[ArrestPlayerAction::RESULT_FIELD]));
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => 'FF000D62'],
            42,
            ArrestPlayerAction::ACTION,
            $result
        );
        $this->assertSame(ArrestPlayerAction::ACTION, $payload['result']['action']);
        $this->assertSame($faction, $payload['result']['arrest_player']);
        $this->assertSame('FF000D62', $payload['result']['owner_rid']);
        $this->assertSame(42, $payload['result']['character_id']);
        $this->assertSame(self::CHAIN, $payload['chain_id']);
        $this->assertSame(self::SESSION, $payload['session_id']);
        $this->assertArrayNotHasKey('closing_message_id', $payload['result']);
        $this->assertArrayNotHasKey('amount', $payload['result']['arrest_player']);
        $payload['result']['closing_message_id'] = 91;
        $this->assertSame($faction, $payload['result']['arrest_player']);
        $this->assertSame(91, $payload['result']['closing_message_id']);

        $this->assertTrue(ActionReceipt::covers([
            'action' => ArrestPlayerAction::ACTION,
            'fields' => $result,
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => ArrestPlayerAction::ACTION,
            'fields' => $result + ['closing_message_id' => 91],
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => ArrestPlayerAction::ACTION,
            'fields' => [ArrestPlayerAction::RESULT_FIELD => $faction + ['amount' => 0]],
        ]));
        $this->assertSame(
            ['binding_mismatch', 'actors_unavailable', 'actor_not_eligible', 'superseded', 'helper_unavailable', 'not_observed', 'unobservable', 'cancelled'],
            ArrestPlayerAction::SHARED_RECEIPT_REASONS
        );
        $this->assertSame(
            ['player_jailed', 'jail_queued', 'arrest_resisted', 'combat_dispatched', 'dismissed'],
            ArrestPlayerAction::RECEIPT_REASONS
        );
        $this->assertNotContains('items_confiscated', ArrestPlayerAction::RECEIPT_REASONS);
        $this->assertContains(ArrestPlayerAction::ACTION, ActionReceipt::actions());
    }

}
