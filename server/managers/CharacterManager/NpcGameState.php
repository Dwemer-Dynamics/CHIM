<?php

/**
 * Stores what the game read about the NPC a player line is spoken to, so the NPC keeps its last known game data.
 *
 * A direct player line carries readings of the addressed NPC that the server
 * already checked: its inventory, its condition, its level and skills, and
 * its spells. record() turns the readings this line carries into the NPC's
 * extended_data documents: `inventory` (the items, gold and truncated flag)
 * and `state` (equipment worked out from the equipped items, the condition
 * words, level, skills and known spells). A reading the line does not carry
 * leaves the stored value of that part as it was. `state.activity` and
 * `state.spells` are never written here.
 *
 * The known spells go in `state.known_spells`, not `state.spells`, because
 * CharacterManager puts `state.spells` into every prompt of the NPC; the
 * direct line already has its own spellbook section.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Core\DbManager\Dao\NpcDAO;

final class NpcGameState
{
    // Biped slot bits (bit 0 is the game's slot 30) and their names, in the order an item that covers several is filed.
    private const SLOTS = [
        2 => 'body', 0 => 'head', 3 => 'hands', 7 => 'feet', 9 => 'shield', 5 => 'amulet', 6 => 'ring',
        12 => 'circlet', 4 => 'forearms', 8 => 'calves', 1 => 'hair', 11 => 'long hair', 13 => 'ears', 10 => 'tail',
    ];

    /**
     * Stores the readings one checked direct line carries for the NPC it is spoken to; does nothing when none is given.
     *
     * @param array<string, mixed>|null $inventory InventoryObservation::canonical(), owned by this NPC.
     * @param array<string, mixed>|null $condition ConditionObservation::canonical() of the same line.
     * @param array<string, mixed>|null $skills SkillObservation::validate() for this NPC.
     * @param array<string, mixed>|null $spells SpellObservation::validate() for this NPC.
     */
    public static function record(
        int $characterId,
        int $gamets,
        ?array $inventory,
        ?array $condition,
        ?array $skills,
        ?array $spells
    ): void {
        $state = [];
        $storedInventory = null;
        if ($inventory !== null) {
            $storedInventory = [
                'actor' => ['rid' => $inventory['owner_rid']],
                'items' => array_map(
                    static fn (array $item): array => ['name' => $item['name'], 'count' => $item['count'], 'equipped' => $item['equipped']],
                    $inventory['items']
                ),
                'gold' => $inventory['gold'],
                'truncated' => $inventory['truncated'],
                'gamets' => $gamets,
            ];
            $state['equipment'] = self::equipment($inventory['items']);
        }
        $words = ConditionObservation::describe($condition['listener'] ?? null);
        if ($words !== []) {
            $state['condition'] = $words;
        }
        if ($skills !== null) {
            $state['level'] = $skills['level'];
            $state['skills'] = (object) $skills['skills'];
        }
        if ($spells !== null) {
            $state['known_spells'] = [
                'complete' => $spells['complete'],
                'names' => array_values(array_map(static fn (array $spell): string => $spell['name'], $spells['spells'])),
            ];
        }
        if ($state === [] && $storedInventory === null) {
            return;
        }
        if ($state !== []) {
            $state['gamets'] = $gamets;
        }
        NpcDAO::storeGameState($characterId, $state, $storedInventory);
    }

    /**
     * Files the equipped items by body slot, from the slots the game sent; an equipped item without slots is a weapon.
     *
     * An item the game sent without its identity may be armor whose slots did not fit, so it is filed as "other".
     *
     * @param list<array<string, mixed>> $items
     * @return array{slots: object, weapons: list<string>}
     */
    private static function equipment(array $items): array
    {
        $slots = [];
        $weapons = [];
        foreach ($items as $item) {
            if ($item['equipped'] !== true || isset($item['consume_kind']) || isset($item['item_kind'])) {
                continue;
            }
            if (!isset($item['wear_slots'])) {
                if (isset($item['base_rid'])) {
                    $weapons[] = $item['name'];
                } else {
                    $slots['other'][] = $item['name'];
                }
                continue;
            }
            $slot = 'other';
            foreach (self::SLOTS as $bit => $name) {
                if (($item['wear_slots'] & (1 << $bit)) !== 0) {
                    $slot = $name;
                    break;
                }
            }
            $slots[$slot][] = $item['name'];
        }

        return [
            'slots' => (object) array_map(static fn (array $names): string => implode(', ', $names), $slots),
            'weapons' => $weapons,
        ];
    }
}
