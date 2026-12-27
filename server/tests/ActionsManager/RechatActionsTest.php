<?php

/**
 * Tests RechatActions: which direct-line actions a Rechat continuation negotiates, the rows it lists and the
 * payload it publishes. No database is read.
 */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\ActionEligibility;
use Chim\Managers\ActionsManager\ActionReceipt;
use Chim\Managers\ActionsManager\CompanionOrders;
use Chim\Managers\ActionsManager\ConsumeAction;
use Chim\Managers\ActionsManager\EndConversationAction;
use Chim\Managers\ActionsManager\EquipGearAction;
use Chim\Managers\ActionsManager\GiveItemToAction;
use Chim\Managers\ActionsManager\PickUpItemAction;
use Chim\Managers\ActionsManager\RechatActions;
use Chim\Managers\ActionsManager\SceneMoodActions;
use PHPUnit\Framework\TestCase;

final class RechatActionsTest extends TestCase
{
    /** An action needs its own integer flag and action_receipts; any other present value refuses the continuation. */
    public function testOfferNeedsBothIntegerFlags(): void
    {
        $end = EndConversationAction::CAPABILITY;
        $receipts = ActionReceipt::CAPABILITY;
        $this->assertSame([EndConversationAction::ACTION], RechatActions::offered([$end => 1, $receipts => 1]));
        $this->assertSame([], RechatActions::offered([$end => 1]));
        $this->assertSame([], RechatActions::offered([$receipts => 1]));
        $this->assertSame([], RechatActions::offered([]));
        $this->assertNull(RechatActions::offered([$end => true, $receipts => 1]));
        $this->assertNull(RechatActions::offered([$end => 1, $receipts => '1']));
        $this->assertSame([$end => 1], RechatActions::flags([EndConversationAction::ACTION, 'toast']));
    }

    /** The prompt lists the action's own row, and a reply that names a target or item is not taken as it. */
    public function testRowsAndArguments(): void
    {
        $this->assertSame(EndConversationAction::actions(), RechatActions::rows([EndConversationAction::ACTION]));
        $this->assertSame([], RechatActions::rows(['follow_player']));
        $this->assertTrue(RechatActions::replyFits(EndConversationAction::ACTION, ['action' => 'end_conversation', 'action_target' => '']));
        $this->assertFalse(RechatActions::replyFits(EndConversationAction::ACTION, ['action_target' => 'Lydia']));
        $this->assertFalse(RechatActions::replyFits('follow_player', []));
    }

    /** A published payload names its Rechat parent and is receipt-marked; a failed recheck publishes nothing. */
    public function testFinishMarksTheParent(): void
    {
        $payload = ['type' => 'dialogue.action', 'result' => ['kind' => 'npc_action', 'action' => EndConversationAction::ACTION,
            EndConversationAction::RESULT_FIELD => true, 'closing_message_id' => 7]];
        $finished = RechatActions::finish($payload, 'parent-1', true);
        $this->assertSame('parent-1', $finished['result']['rechat_parent_request_id']);
        $this->assertSame(ActionReceipt::mark($payload + [])['action_receipt'] ?? null, $finished['action_receipt'] ?? null);
        $this->assertNull(RechatActions::finish($payload, 'parent-1', false));
        $this->assertNull(RechatActions::finish($payload, '', true));
        $other = ['result' => ['action' => 'toast']];
        $this->assertSame($other, RechatActions::finish($other, 'parent-1', false));
    }

    /** End conversation can be pinned to a scene mood, because a Rechat can now run it. */
    public function testEndConversationTakesSceneMoods(): void
    {
        $this->assertContains(SceneMoodActions::FIELD, ActionEligibility::fields(EndConversationAction::ACTION) ?? []);
    }

    /** Take a seat lists its own Rechat row, takes no argument, and publishes only a sit order. */
    public function testTakeSeatPublishesOnlyASit(): void
    {
        $this->assertSame([CompanionOrders::SEAT_ACTION], RechatActions::offered([CompanionOrders::SEAT_CAPABILITY => 1, ActionReceipt::CAPABILITY => 1]));
        $rows = RechatActions::rows([CompanionOrders::SEAT_ACTION]);
        $this->assertSame([CompanionOrders::SEAT_ACTION], array_column($rows, 'name'));
        $this->assertTrue(RechatActions::replyFits(CompanionOrders::SEAT_ACTION, ['action' => CompanionOrders::SEAT_ACTION]));
        $this->assertFalse(RechatActions::replyFits(CompanionOrders::SEAT_ACTION, ['action_target' => 'the bench']));
        $sit = ['result' => ['action' => CompanionOrders::SEAT_ACTION, 'companion_order' => ['verb' => 'sit']]];
        $this->assertSame('parent-1', RechatActions::finish($sit, 'parent-1', true)['result']['rechat_parent_request_id'] ?? null);
        $sleep = ['result' => ['action' => CompanionOrders::SEAT_ACTION, 'companion_order' => ['verb' => 'sleep']]];
        $this->assertNull(RechatActions::finish($sleep, 'parent-1', true));
    }

    /** The inventory, recipient and object lists are frozen for the responder only; another owner's inventory lists nothing. */
    public function testFreezeKeepsOnlyTheResponderLists(): void
    {
        $owner = '0001A694';
        $wire = [
            'listener_inventory' => ['owner_rid' => $owner, 'gold' => 0, 'truncated' => false, 'items' => [
                ['name' => 'Iron Sword', 'count' => 1, 'equipped' => false, 'base_rid' => '00012EB6', 'base_plugin' => 'skyrim.esm'],
                ['name' => 'Ale', 'count' => 2, 'equipped' => false, 'base_rid' => '00034C5E', 'base_plugin' => 'skyrim.esm',
                    'consume_kind' => 'drink'],
            ]],
            GiveItemToAction::RECIPIENTS => [['rid' => '00000014', 'name' => 'Varek', 'player' => true, 'distance' => 25]],
            GiveItemToAction::STACKS => [['base_rid' => '00034C5E', 'name' => 'Ale', 'count' => 2]],
        ];
        $all = [EquipGearAction::ACTION, ConsumeAction::ACTION, GiveItemToAction::ACTION, PickUpItemAction::ACTION];
        $frozen = RechatActions::freeze($wire, $all, $owner);
        $this->assertSame(['00012EB6'], array_column(EquipGearAction::offeredForms($frozen['equip'] ?? null), 'base_rid'));
        $this->assertSame(GiveItemToAction::candidates($wire, $owner), $frozen['give_recipients'] ?? null);
        $this->assertSame(GiveItemToAction::stacks($wire), $frozen['give_stacks'] ?? null);
        $this->assertSame([], $frozen['pick_up'] ?? null);
        $this->assertArrayNotHasKey('remove', $frozen);

        $other = RechatActions::freeze($wire, $all, '00013480');
        $this->assertArrayNotHasKey('equip', $other);
        $this->assertArrayNotHasKey('consume', $other);
        $this->assertSame([], RechatActions::freeze(['listener_inventory' => ['owner_rid' => 'x']], $all, $owner)['pick_up'] ?? []);
        $this->assertSame([], RechatActions::freeze($wire, [], $owner));
        foreach (RechatActions::LISTED as $name) {
            $this->assertTrue(RechatActions::replyFits($name, ['action' => $name, 'action_item' => 'x']));
            $this->assertSame([], RechatActions::rows([$name]));
        }
    }

    /** A Rechat turn lists the registry rows of its inventory and recipient actions; pick up item gets its choices apart. */
    public function testListedRowsComeFromTheRegistry(): void
    {
        $names = [EquipGearAction::ACTION, GiveItemToAction::ACTION, PickUpItemAction::ACTION, EndConversationAction::ACTION];
        $this->assertSame([EquipGearAction::ACTION, GiveItemToAction::ACTION], array_column(RechatActions::listedRows($names), 'name'));
        $this->assertSame([], RechatActions::listedRows([PickUpItemAction::ACTION, EndConversationAction::ACTION]));
    }
}
