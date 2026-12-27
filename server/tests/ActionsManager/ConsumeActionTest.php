<?php

/**
 * Tests consume: the fenced inventory choice, both resolution modes, and receipt names.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\ActionRegistry;
use Chim\Managers\ActionsManager\ActionResolver;
use Chim\Managers\ActionsManager\ConsumeAction;
use Chim\Managers\ActionsManager\DialogueActions;
use Chim\Managers\ActionsManager\EquipGearAction;
use Chim\Managers\CharacterManager\InventoryObservation;
use PHPUnit\Framework\TestCase;

final class ConsumeActionTest extends TestCase
{
    private const CHAIN = '33333333-3333-4333-8333-333333333333';
    private const SESSION = '22222222-2222-4222-8222-222222222222';
    private const OWNER = '0001A694';

    /**
     * Consume is listed only from its own flag. Equip and the director stay on theirs.
     */
    public function testConsumeIsGatedApartFromEquipAndOtherRoles(): void
    {
        $without = ActionRegistry::builtinRows(true, true, true, true, true, null, true, true, true, true, true, true);
        $consume = ActionRegistry::builtinRows(true, false, false, false, false, consume: true);
        $equip = ActionRegistry::builtinRows(true, false, false, false, false, equipGear: true);

        $this->assertNotContains(ConsumeAction::ACTION, array_column($without, 'name'));
        $this->assertNotContains(ConsumeAction::ACTION, array_column($equip, 'name'));
        $this->assertContains(EquipGearAction::ACTION, array_column($equip, 'name'));
        $this->assertContains(ConsumeAction::ACTION, array_column($consume, 'name'));
        $this->assertNotContains(EquipGearAction::ACTION, array_column($consume, 'name'));
        $this->assertNotContains(ConsumeAction::DONOR_NAME, array_column($consume, 'name'));
        $this->assertNotContains(ConsumeAction::ACTION, array_column(ActionRegistry::directorRows(true), 'name'));
        $this->assertSame('consume', ActionRegistry::find(ConsumeAction::ACTION)?->resolution);
        $this->assertNull(ConsumeAction::origin(['type' => 'dialogue.request']));
        $this->assertNull(ConsumeAction::origin(['type' => 'dialogue.rechat', 'dialogue' => ['text' => 'Drink it.']]));
        $this->assertNull(ConsumeAction::origin(['type' => 'dialogue.director', 'dialogue' => ['text' => 'Drink it.']]));
        $this->assertNull(ConsumeAction::origin(['type' => 'roleplay', 'dialogue' => ['text' => 'Drink it.']]));
    }

    /**
     * Only a unique food, drink, or potion base is offered. Poison, quest items, gear, and a repeated base are not.
     */
    public function testEligibilityUsesTheFencedSnapshotAndRejectsAmbiguousOrInedibleRows(): void
    {
        $bread = $this->item('Bread', '00064B3F', 'food', 3, false);
        $wine = $this->item('Alto Wine', '0003133B', 'drink', 1, true);
        $potion = $this->item('Potion of Minor Healing', '00034CFF', 'potion', 1, false);
        $sameName = $this->item('Apple', '00064B2E', 'food', 1, false);
        $otherApple = $this->item('Apple', '00064B2F', 'food', 2, false);
        $inventory = $this->inventory([
            $bread,
            $wine,
            $potion,
            $sameName,
            $otherApple,
            $this->item('Weak Poison', '00073F31', 'poison', 1, false),
            $this->item('Quest Potion', '0003EB1C', 'quest', 1, false),
            $this->item('Iron Sword', '00012EB6', 'weapon', 1, false),
            $this->item('Loose Cheese', '00064B36', 'food', 1, false),
            $this->item('Loose Cheese', '00064B36', 'food', 1, false),
        ]);

        $this->assertSame([
            ['base_rid' => '00064B3F', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'food', 'name' => 'Bread'],
            ['base_rid' => '0003133B', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'drink', 'name' => 'Alto Wine'],
            ['base_rid' => '00034CFF', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'potion', 'name' => 'Potion of Minor Healing'],
            ['base_rid' => '00064B2E', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'food', 'name' => 'Apple'],
            ['base_rid' => '00064B2F', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'food', 'name' => 'Apple'],
        ], ConsumeAction::offeredForms($inventory));
        $this->assertArrayNotHasKey('consume_kind', $inventory['items'][5]);
        $this->assertArrayNotHasKey('consume_kind', $inventory['items'][6]);
        $this->assertArrayNotHasKey('consume_kind', $inventory['items'][7]);
    }

    /**
     * A plugin cannot make a repeated base eligible by deleting the other stack.
     */
    public function testAnPluginCannotRestoreAStaleOrAmbiguousStack(): void
    {
        $item = $this->item('Apple', '00064B2E', 'food', 1, false);
        $original = $this->inventory([$item, $item]);
        $changed = $original;
        array_pop($changed['items']);

        $fenced = InventoryObservation::afterPlugins(
            ConsumeAction::freezeInventory($original),
            self::OWNER,
            $changed,
            self::OWNER
        );

        $this->assertSame([], ConsumeAction::offeredForms($fenced));
        $this->assertNotSame([], ConsumeAction::offeredForms($changed));
    }

    /**
     * A name, a count, a command, or a second same-name stack does not select a form. Both modes use that check.
     */
    public function testBothModesRejectMalformedArgumentsAndSameNameStacks(): void
    {
        $inventory = $this->inventory([
            $this->item('Apple', '00064B2E', 'food', 1, false),
            $this->item('Apple', '00064B2F', 'food', 1, false),
            $this->item('Bread', '00064B3F', 'food', 4, false),
        ]);
        $forms = ConsumeAction::offeredForms($inventory);
        $this->assertNull(ConsumeAction::match('Apple', $forms));
        $this->assertNull(ConsumeAction::match('DrinkPotion', $forms));
        $this->assertNull(ConsumeAction::match('0x00064B2E:1', $forms));
        $this->assertNull(ConsumeAction::match('stack:00064B2E', $forms));
        $this->assertNull(ConsumeAction::match('3', $forms));
        $apple = ConsumeAction::match('0x00064B2E', $forms);
        $this->assertIsArray($apple);
        $this->assertSame('00064B2E', $apple['base_rid']);
        $this->assertSame('food', $apple['consume_kind']);
        $this->assertNull(ConsumeAction::match('00064B2E', [$apple, $apple]));

        $name = ConsumeAction::ACTION;
        $offered = [$name => ['name' => $name]];
        $reply = ['action' => $name, 'message' => 'I will eat one.', 'action_item' => '0x00064B2E'];
        $this->assertSame($reply, ConsumeAction::suppressReply($reply, $reply, true, $forms));
        $this->assertSame('', ConsumeAction::suppressReply($reply, $reply, true, [])['action']);
        $this->assertSame('', ConsumeAction::suppressReply(
            $reply,
            array_replace($reply, ['action_item' => 'Apple']),
            true,
            $forms
        )['action']);
        $this->assertSame('', ConsumeAction::suppressReply(
            $reply,
            $reply + ['target' => 'player'],
            true,
            $forms
        )['action']);
        $this->assertSame('', ConsumeAction::suppressReply(
            $reply,
            $reply + ['amount' => 2],
            true,
            $forms
        )['action']);

        $this->assertSame(
            ['action' => $name, 'action_item' => '0x00064B2E'],
            ActionResolver::fieldsFor(
                ['action' => $name, 'target' => '', 'item' => '00064B2E', 'amount' => 0],
                $offered,
                [],
                [],
                [],
                $forms
            )
        );
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
            ['action' => $name, 'target' => '', 'item' => 'Apple', 'amount' => 0],
            $offered,
            [],
            [],
            [],
            $forms
        ));
        // A target or an amount is not used and is ignored: one item is consumed.
        $this->assertSame(['action' => $name, 'action_item' => '0x00064B2E'], ActionResolver::fieldsFor(
            ['action' => $name, 'target' => 'me', 'item' => '00064B2E', 'amount' => 0],
            $offered,
            [],
            [],
            [],
            $forms
        ));
        $this->assertSame(['action' => ''], ActionResolver::fieldsFor(
            ['action' => $name, 'target' => '', 'item' => 'DrinkPotion', 'amount' => 0],
            $offered,
            [],
            [],
            [],
            $forms
        ));
        // A target or an amount is not used and is ignored: one item is consumed.
        $this->assertSame(['action' => $name, 'action_item' => '0x00064B2E'], ActionResolver::fieldsFor(
            ['action' => $name, 'target' => '', 'item' => '00064B2E', 'amount' => 1],
            $offered,
            [],
            [],
            [],
            $forms
        ));
    }

    /**
     * The published field names the offered form and no stack, count, or engine command.
     */
    public function testTheResultBindsTheOfferedFormAndRecordsUnobservedEffects(): void
    {
        $result = ConsumeAction::result('00034CFF', 'skyrim.esm');
        $payload = DialogueActions::payload(
            ['session_id' => self::SESSION, 'gamets' => 1, 'gametm' => 2],
            self::CHAIN,
            ['chain_id' => self::CHAIN, 'owner_rid' => self::OWNER, 'origin_request_id' => '44444444-4444-4444-8444-444444444444'],
            42,
            ConsumeAction::ACTION,
            $result
        );

        $this->assertSame(ConsumeAction::ACTION, $payload['result']['action']);
        $this->assertSame([
            'base_rid' => '00034CFF',
            'base_plugin' => 'skyrim.esm',
        ], $payload['result']['consume']);
        $this->assertSame(self::OWNER, $payload['result']['owner_rid']);
        $this->assertSame(self::CHAIN, $payload['chain_id']);
        $this->assertSame(self::SESSION, $payload['session_id']);
        $this->assertArrayNotHasKey('count', $payload['result']['consume']);
        $this->assertArrayNotHasKey('stack', $payload['result']);
        $this->assertArrayNotHasKey('command', $payload['result']);
        $this->assertTrue(ActionReceipt::covers(['action' => ConsumeAction::ACTION, 'fields' => $result]));
        $this->assertFalse(ActionReceipt::covers([
            'action' => ConsumeAction::ACTION,
            'fields' => $result + ['count' => 1],
        ]));
        $this->assertSame(
            ['magnitude', 'duration', 'resistance'],
            ConsumeAction::UNOBSERVED_EFFECTS
        );
        $this->assertContains('item_consumed', ConsumeAction::RECEIPT_REASONS);
        $this->assertContains('poison_item', ConsumeAction::RECEIPT_REASONS);
        $this->assertContains('quest_item', ConsumeAction::RECEIPT_REASONS);
        $this->assertContains('stale_item', ConsumeAction::RECEIPT_REASONS);
        $this->assertContains('not_observed', ConsumeAction::RECEIPT_REASONS);
        $this->assertContains('engine_refused', ConsumeAction::RECEIPT_REASONS);
        $this->assertNotContains('retry', ConsumeAction::RECEIPT_REASONS);
        foreach (ConsumeAction::RECEIPT_REASONS as $reason) {
            $this->assertSame(1, preg_match('/^[a-z][a-z0-9_]{0,31}$/', $reason));
        }
    }

    /**
     * Log 14862: "consume Wine" with only a Rabbit Haunch carried is a missing item. A carried look-alike,
     * a FormID or unsafe text is not, and the stored intent reads back only in its own fixed form.
     */
    public function testAMissingItemIsOnlyAPlainNameNoOfferedFormResembles(): void
    {
        $forms = [['base_rid' => '00065C99', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'food', 'name' => 'Rabbit Haunch'],
            ['base_rid' => '0003133B', 'base_plugin' => 'Skyrim.esm', 'consume_kind' => 'drink', 'name' => 'Alto Wine']];

        $this->assertSame('Wine', ConsumeAction::missingItem(' Wine ', array_slice($forms, 0, 1)));
        $this->assertNull(ConsumeAction::missingItem('wine', $forms));
        $this->assertNull(ConsumeAction::missingItem('0x0003133B', []));
        $this->assertNull(ConsumeAction::missingItem('Wine <script>', []));
        $this->assertNull(ConsumeAction::missingItem(str_repeat('a', ConsumeAction::MAX_MISSING_ITEM_BYTES + 1), []));
        $this->assertSame('Black-Briar Mead', ConsumeAction::missingIntentItem(ConsumeAction::missingIntent('Black-Briar Mead')));
        $this->assertNull(ConsumeAction::missingIntentItem('consume: drink wine'));
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function item(string $name, string $rid, string $kind, int $count, bool $equipped): array
    {
        return [
            'name' => $name,
            'count' => $count,
            'equipped' => $equipped,
            'base_rid' => $rid,
            'base_plugin' => 'skyrim.esm',
            'consume_kind' => $kind,
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function inventory(array $items): array
    {
        return InventoryObservation::canonical([
            'owner_rid' => self::OWNER,
            'items' => $items,
            'gold' => 0,
            'truncated' => false,
        ], 'listener_inventory');
    }
}
