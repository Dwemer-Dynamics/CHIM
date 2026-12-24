<?php

/** Covers the original inventory boundary for Equip Gear. */
declare(strict_types=1);

namespace Chim\Tests\ActionsManager;

use Chim\Managers\ActionsManager\EquipGearAction;
use Chim\Managers\ActionsManager\RemoveGearAction;
use Chim\Managers\CharacterManager\InventoryObservation;
use PHPUnit\Framework\TestCase;

final class EquipGearActionTest extends TestCase
{
    public function testAnPluginCannotMakeAnOriginallyAmbiguousFormEligible(): void
    {
        $owner = '0001A694';
        $item = ['name' => 'Iron Sword', 'count' => 1, 'equipped' => false,
            'base_rid' => '00012EB6', 'base_plugin' => 'skyrim.esm'];
        $original = InventoryObservation::canonical([
            'owner_rid' => $owner,
            'items' => [$item, $item],
            'gold' => 0,
            'truncated' => false,
        ], 'listener_inventory');
        $changed = $original;
        array_pop($changed['items']);

        $fenced = InventoryObservation::afterPlugins(EquipGearAction::freezeInventory($original), $owner, $changed, $owner);
        $this->assertSame([], EquipGearAction::offeredForms($fenced));
        $this->assertSame([['base_rid' => '00012EB6', 'base_plugin' => 'skyrim.esm']], EquipGearAction::offeredForms($changed));
    }

    public function testAStackOfIdenticalGearIsOfferedAndFoodIsNot(): void
    {
        $inventory = InventoryObservation::canonical([
            'owner_rid' => '0001A694',
            'items' => [
                ['name' => 'Hunting Bow', 'count' => 5, 'equipped' => false, 'base_rid' => '00013985', 'base_plugin' => 'skyrim.esm'],
                ['name' => 'Long Bow', 'count' => 1, 'equipped' => false, 'base_rid' => '0003B562', 'base_plugin' => 'skyrim.esm'],
                ['name' => 'Dwarven Dagger', 'count' => 1, 'equipped' => true, 'base_rid' => '000139B4', 'base_plugin' => 'skyrim.esm'],
            ],
            'gold' => 0,
            'truncated' => false,
        ], 'listener_inventory');
        $inventory['items'][] = ['name' => 'Alto Wine', 'count' => 1, 'equipped' => false,
            'base_rid' => '0003133B', 'base_plugin' => 'skyrim.esm', 'consume_kind' => 'food'];

        $this->assertSame([
            ['base_rid' => '00013985', 'base_plugin' => 'skyrim.esm'],
            ['base_rid' => '0003B562', 'base_plugin' => 'skyrim.esm'],
        ], EquipGearAction::offeredForms($inventory));
    }

    public function testASetKeepsEveryPieceThatFitsBesideTheOthers(): void
    {
        $row = static fn (string $rid, int $slots): array => ['name' => $rid, 'count' => 2, 'equipped' => false,
            'base_rid' => $rid, 'base_plugin' => 'outfit.esp'] + ($slots === 0 ? [] : ['wear_slots' => $slots]);
        $inventory = ['owner_rid' => '0001A694', 'gold' => 0, 'truncated' => false,
            'items' => [$row('FE044D68', 4), $row('FE044D67', 128), $row('FE044D6A', 4 | 256), $row('00013986', 0)]];
        $forms = EquipGearAction::offeredForms(InventoryObservation::canonical($inventory, 'listener_inventory'));
        $rids = static fn (string $list, array $forms): array => array_column(EquipGearAction::matchSet($list, $forms), 'base_rid');

        // The third piece shares a slot with the first, the dagger has none, and the last id was never offered.
        $this->assertSame(['FE044D68', 'FE044D67'],
            $rids('0xFE044D68, 0xFE044D67,0xFE044D6A,0x00013986,0xFE044D68,0x00099999', $forms));
        $this->assertSame(['00013986'], $rids('0x00013986,0xFE044D68', $forms));
        $this->assertSame([], $rids('0xFE044D68, top', $forms));
        // A game that sends no slots puts on one piece.
        $old = array_map(static fn (array $form): array => array_diff_key($form, ['wear_slots' => 0]), $forms);
        $this->assertSame(['FE044D68'], $rids('0xFE044D68,0xFE044D67', $old));
    }

    public function testAWornItemKeepsItsSlotsPastThePluginFence(): void
    {
        $sent = InventoryObservation::canonical(['owner_rid' => '0001A694', 'gold' => 0, 'truncated' => false, 'items' => [
            ['name' => 'Wig', 'count' => 1, 'equipped' => true, 'base_rid' => '0A000801', 'base_plugin' => 'wigs.esp', 'wear_slots' => 2],
        ]], 'listener_inventory');
        $fence = static fn (array $changed): array => InventoryObservation::afterPlugins(
            EquipGearAction::freezeInventory($sent), '0001A694', $changed, '0001A694')['items'][0];

        $this->assertSame(['name' => 'Wig', 'count' => 1, 'equipped' => true, 'wear_slots' => 2], $fence($sent));
        $changed = $sent;
        $changed['items'][0]['name'] = 'Hat';
        $this->assertSame(['name' => 'Hat', 'count' => 1, 'equipped' => true], $fence($changed));
    }

    public function testTheChatRowListsTheAcceptedFormsOnce(): void
    {
        $inventory = ['items' => [['name' => 'Hunting Bow', 'count' => 5, 'equipped' => false,
            'base_rid' => '00013985', 'base_plugin' => 'skyrim.esm']]];
        $rows = EquipGearAction::withOfferedForms(['equip_gear' => EquipGearAction::actions()[0]],
            EquipGearAction::offeredForms($inventory), $inventory);
        $text = json_encode($rows['equip_gear'], JSON_UNESCAPED_SLASHES);

        $this->assertSame(1, substr_count($text, '0x00013985'));
        $this->assertStringContainsString('Hunting Bow', $rows['equip_gear']['arguments']['item']);
    }

    /** Only the unchanged, worn armor row can cross the removal fence. */
    public function testRemovalExcludesUnwornGearAndWeapons(): void
    {
        $row = ['count' => 1, 'base_plugin' => 'outfit.esp', 'equipped' => true];
        $inventory = ['items' => [
            ['name' => 'Helmet', 'base_rid' => 'FE044D68', 'wear_slots' => 1] + $row,
            ['name' => 'Sword', 'base_rid' => 'FE044D67'] + $row,
            ['name' => 'Boots', 'base_rid' => 'FE044D66', 'wear_slots' => 128, 'equipped' => false] + $row,
        ]];
        $worn = RemoveGearAction::freezeInventory($inventory, true);
        $this->assertSame(['FE044D68'], array_column(RemoveGearAction::offeredForms($worn, true), 'base_rid'));
        $this->assertSame(['FE044D66'], array_column(EquipGearAction::offeredForms($inventory), 'base_rid'));
        $this->assertSame([], array_intersect(['remove_gear'], \Chim\Managers\ActionsManager\CombatDecision::ACTIONS));
    }
}
