<?php

/**
 * Tests give_item_to: frozen recipients, frozen stacks, both resolution modes, and the receipt name.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\AcceptGiftAction;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\GiveGoldToAction;
use Chim\Managers\ActionsManager\GiveItemToAction;
use Chim\Managers\ReferenceResolver\RuntimeId;
use PHPUnit\Framework\TestCase;

final class GiveItemToActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = '0001A694';
    private const APPLE = '00064B2E';
    private const POTION = '00034CFF';

    /**
     * Give item is listed only from its own flag. Accept Gift, Give Gold and Director stay on theirs.
     */
    public function testGiveItemIsGatedApartFromAcceptGiftAndDirector(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, true, true);
        $item = ActionRegistry::builtinRows(true, false, false, false, false, giveItemTo: true);
        $gold = ActionRegistry::builtinRows(true, false, false, false, false, giveGoldTo: true);
        $gift = ActionRegistry::builtinRows(true, false, false, false, false, acceptGift: true);
        $this->assertNotContains(GiveItemToAction::ACTION, array_column($without, 'name'));
        $this->assertContains(GiveItemToAction::ACTION, array_column($item, 'name'));
        $this->assertNotContains(GiveGoldToAction::ACTION, array_column($item, 'name'));
        $this->assertNotContains(AcceptGiftAction::ACTION, array_column($item, 'name'));
        $this->assertNotContains(GiveItemToAction::ACTION, array_column($gold, 'name'));
        $this->assertNotContains(GiveItemToAction::ACTION, array_column($gift, 'name'));
        $this->assertNotContains(GiveItemToAction::DONOR_NAME, array_column($item, 'name'));
        $this->assertNotContains(GiveItemToAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertSame('give_item_to', ActionRegistry::find(GiveItemToAction::ACTION)?->resolution);
        $this->assertSame(['action_target', 'action_item', 'amount'], ActionRegistry::find(GiveItemToAction::ACTION)?->replyFields());
    }

    /**
     * Recipients follow the gold schema. Stacks are exact rows, and gold is never one of them.
     */
    public function testFrozenChoicesKeepOneRecipientAndOneStack(): void
    {
        $input = $this->request();
        $recipients = GiveItemToAction::candidates($input, self::OWNER);
        $stacks = GiveItemToAction::stacks($input);
        $this->assertSame([
            ['rid' => RuntimeId::PLAYER, 'name' => 'Varek', 'dead' => false],
            ['rid' => '00013480', 'name' => 'Lydia', 'dead' => false],
        ], $recipients);
        $this->assertSame([
            ['base_rid' => self::APPLE, 'name' => 'Apple', 'count' => 4],
            ['base_rid' => self::POTION, 'name' => 'Health Potion', 'count' => 1],
        ], $stacks);
        $this->assertNull(GiveItemToAction::matchStack(GiveGoldToAction::GOLD_FORM, $stacks));
        $this->assertNull(GiveItemToAction::matchStack('Gold', $stacks));
        $this->assertSame($stacks[0], GiveItemToAction::matchStack('0x' . self::APPLE, $stacks));
        $this->assertSame($stacks[1], GiveItemToAction::matchStack('Health Potion', $stacks));
        $this->assertNull(GiveItemToAction::matchStack('health potion', $stacks));
        $this->assertSame($recipients[0], GiveItemToAction::matchRecipient('player', $recipients));
        $this->assertNull(GiveItemToAction::matchRecipient(self::OWNER, $recipients));
    }

    /**
     * A repeated base is dropped. A shared name can be chosen only by its base id.
     */
    public function testAmbiguousStacksAndNamesAreRejected(): void
    {
        $input = $this->request();
        $input[GiveItemToAction::STACKS][] = [
            'base_rid' => self::APPLE,
            'name' => 'Other Apple',
            'count' => 2,
        ];
        $this->assertNotContains(self::APPLE, array_column(GiveItemToAction::stacks($input), 'base_rid'));
        $input = $this->request();
        $input[GiveItemToAction::STACKS][] = [
            'base_rid' => '0003EAE5',
            'name' => 'Apple',
            'count' => 2,
        ];
        $stacks = GiveItemToAction::stacks($input);
        $this->assertNull(GiveItemToAction::matchStack('Apple', $stacks));
        $this->assertSame('0003EAE5', GiveItemToAction::matchStack('0003EAE5', $stacks)['base_rid'] ?? null);
        $input[GiveItemToAction::STACKS][] = [
            'base_rid' => '00064b2e',
            'name' => 'Lower',
            'count' => 1,
        ];
        $input[GiveItemToAction::STACKS][] = [
            'base_rid' => self::POTION,
            'name' => 'Health Potion',
            'count' => 1,
            'base_plugin' => 'Skyrim.esm',
        ];
        $this->assertNotContains('Lower', array_column(GiveItemToAction::stacks($input), 'name'));
    }

    /**
     * An omitted amount is one. A larger request is clamped to the frozen count.
     */
    public function testAmountDefaultsToOneAndClampsToTheStack(): void
    {
        $recipients = GiveItemToAction::candidates($this->request(), self::OWNER);
        $stacks = GiveItemToAction::stacks($this->request());
        $reply = [
            'action' => GiveItemToAction::ACTION,
            'action_target' => 'Lydia',
            'action_item' => 'Apple',
        ];
        $this->assertFalse(GiveItemToAction::hasRejectedArgument($reply));
        $this->assertSame([
            'recipient_rid' => '00013480',
            'base_rid' => self::APPLE,
            'amount' => 1,
        ], GiveItemToAction::selection($reply, $recipients, $stacks));
        $reply['amount'] = '9';
        $this->assertSame(4, GiveItemToAction::selection($reply, $recipients, $stacks)['amount'] ?? null);
        $reply['amount'] = 0;
        $this->assertSame(1, GiveItemToAction::selection($reply, $recipients, $stacks)['amount'] ?? null);
        $this->assertTrue(GiveItemToAction::hasRejectedArgument(['action_target' => 'Lydia', 'action_item' => 'Apple', 'amount' => 1.5]));
        $this->assertTrue(GiveItemToAction::hasRejectedArgument(['action_target' => 'Lydia', 'action_item' => 'Apple', 'amount' => '010']));
        $this->assertNull(GiveItemToAction::selection([
            'action_target' => 'Lydia',
            'action_item' => GiveGoldToAction::GOLD_FORM,
            'amount' => 1,
        ], $recipients, $stacks));
    }

    /**
     * Both resolution modes publish only recipient_rid, base_rid and the clamped amount.
     */
    public function testBothModesPublishTheClampedStack(): void
    {
        $recipients = GiveItemToAction::candidates($this->request(), self::OWNER);
        $stacks = GiveItemToAction::stacks($this->request());
        $offered = [GiveItemToAction::ACTION => GiveItemToAction::actions()[0]];
        $resolved = ActionResolver::fieldsFor(
            ['action' => GiveItemToAction::ACTION, 'target' => 'Lydia', 'item' => 'Apple', 'amount' => 40],
            $offered,
            [],
            [],
            [],
            [],
            [],
            null,
            $recipients,
            $stacks
        );
        $this->assertSame([
            'action' => GiveItemToAction::ACTION,
            'action_target' => '00013480',
            'action_item' => '0x' . self::APPLE,
            'amount' => 4,
        ], $resolved);
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
            ['action' => GiveItemToAction::ACTION, 'target' => 'Lydia', 'item' => GiveGoldToAction::GOLD_FORM, 'amount' => 1],
            $offered,
            [],
            [],
            [],
            [],
            [],
            null,
            $recipients,
            $stacks
        ));
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
            ['action' => GiveItemToAction::ACTION, 'target' => '', 'item' => 'Apple', 'amount' => 0],
            $offered,
            [],
            [],
            [],
            [],
            [],
            null,
            $recipients,
            $stacks
        ));
        $defaulted = ActionResolver::fieldsFor(
            ['action' => GiveItemToAction::ACTION, 'target' => 'player', 'item' => '0x' . self::POTION, 'amount' => 0],
            $offered,
            [],
            [],
            [],
            [],
            [],
            null,
            $recipients,
            $stacks
        );
        $this->assertSame(1, $defaulted['amount']);
        $selected = GiveItemToAction::selection([
            'action_target' => 'player',
            'action_item' => 'Health Potion',
        ], $recipients, $stacks);
        $payload = DialogueActions::payload(
            $this->request(),
            'request-1',
            GiveItemToAction::origin($this->request()),
            7,
            GiveItemToAction::ACTION,
            GiveItemToAction::result($selected)
        );
        $this->assertSame([
            'recipient_rid' => RuntimeId::PLAYER,
            'base_rid' => self::POTION,
            'amount' => 1,
        ], $payload['result']['give_item_to']);
        $this->assertSame(['recipient_rid', 'base_rid', 'amount'], array_keys($payload['result']['give_item_to']));
        $this->assertTrue(ActionReceipt::covers([
            'action' => GiveItemToAction::ACTION,
            'fields' => GiveItemToAction::result($selected),
        ]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => GiveItemToAction::ACTION,
            'fields' => ['give_item_to' => [
                'recipient_rid' => RuntimeId::PLAYER,
                'base_rid' => GiveGoldToAction::GOLD_FORM,
                'amount' => 1,
            ]],
        ]));
        $choices = GiveItemToAction::providerChoices($recipients, $stacks);
        $this->assertStringContainsString(self::APPLE, $choices);
        $this->assertStringContainsString('"count":4', $choices);
        $this->assertStringNotContainsString(GiveGoldToAction::GOLD_FORM, $choices);
        $this->assertStringNotContainsString('00013480', $choices);
    }

    /**
     * A direct player line can carry the offer. Rechat cannot.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'type' => 'dialogue.request',
            'playthrough_id' => '11111111-1111-4111-8111-111111111111',
            'session_id' => self::SESSION,
            'gamets' => 10,
            'gametm' => 10,
            'chain_id' => self::CHAIN,
            'location' => ['cell_rid' => '000165A4'],
            'actors' => ['present' => [['rid' => self::OWNER, 'name' => 'Aela', 'distance' => 0]]],
            GiveItemToAction::RECIPIENTS => [
                ['rid' => RuntimeId::PLAYER, 'name' => 'Varek', 'player' => true, 'distance' => 25],
                ['rid' => self::OWNER, 'name' => 'Aela', 'player' => false, 'distance' => 0],
                ['rid' => '00013480', 'name' => 'Lydia', 'player' => false, 'distance' => 2048],
                ['rid' => '0000000F', 'name' => 'Gold', 'player' => false, 'distance' => 1],
            ],
            GiveItemToAction::STACKS => [
                ['base_rid' => GiveGoldToAction::GOLD_FORM, 'name' => 'Gold', 'count' => 20],
                ['base_rid' => self::APPLE, 'name' => 'Apple', 'count' => 4],
                ['base_rid' => self::POTION, 'name' => 'Health Potion', 'count' => 1],
                ['base_rid' => 'FF000001', 'name' => 'Spawned', 'count' => 1],
                ['base_rid' => self::APPLE, 'name' => 'Apple', 'count' => 0],
            ],
            'dialogue' => [
                'speaker_rid' => RuntimeId::PLAYER,
                'speaker_name' => 'Varek',
                'text' => 'Give Lydia the apple.',
                'input_mode' => 'standard',
            ],
            'routing' => [
                'target_mode' => 'direct',
                'source' => 'chim_nearest_npc',
                'listener_rid' => self::OWNER,
                'listener_name' => 'Aela',
            ],
        ];
    }
}
