<?php

/**
 * Donor mode groups for the one closed action choice.
 *
 * The rows follow HerikaServer 2bdde7173c133a70153a80a17d415c2767c689d1
 * lib/core/action_groups.php. A mode is shown only when its leaf is already one of
 * the checked answers for this line. Two or more such modes replace those leaves'
 * choice text with the selector and the mode. The chosen answer stays the leaf.
 * One eligible leaf keeps the text it already had. A mode with no leaf is recorded
 * and is not offered. Offer sale is not an Exchange mode.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class ActionGroups
{
    /**
     * Nine donor groups. A null mode has no native leaf on this server.
     *
     * @var list<array{code: string, selector: string, modes: array<string, string|null>}>
     */
    private const GROUPS = [
        [
            'code' => 'GroupedObserve',
            'selector' => 'Observe',
            'modes' => [
                'actor' => InspectAction::ACTION,
                'surroundings' => InspectSurroundingsAction::ACTION,
                'inventory' => CheckInventoryAction::ACTION,
            ],
        ],
        [
            'code' => 'GroupedRest',
            'selector' => 'Rest',
            'modes' => [
                'sit' => CompanionOrders::SEAT_ACTION,
                'sleep' => CompanionOrders::SLEEP_ACTION,
            ],
        ],
        [
            'code' => 'GroupedTravel',
            'selector' => 'Travel',
            'modes' => [
                'destination' => TravelToAction::ACTION,
                'home' => ReturnBackHomeAction::ACTION,
            ],
        ],
        [
            'code' => 'GroupedHandleCrime',
            'selector' => 'Handle_Crime',
            'modes' => [
                'add_bounty' => AddBountyAction::ACTION,
                'arrest' => ArrestPlayerAction::ACTION,
                'forgive' => ForgiveCrimeAction::ACTION,
                'collect_bounty_payment' => PayBountyAction::ACTION,
            ],
        ],
        [
            'code' => 'GroupedStartCombat',
            'selector' => 'Start_Combat',
            'modes' => [
                'lethal' => null,
                'brawl' => null,
            ],
        ],
        [
            'code' => 'GroupedFollow',
            'selector' => 'Follow',
            'modes' => [
                'follow_actor' => FollowActorAction::ACTION,
                'follow_player' => CompanionOrders::FOLLOW_ACTION,
                'approach_player' => ComeCloserAction::ACTION,
                'approach_actor' => MoveToAction::ACTION,
            ],
        ],
        [
            'code' => 'GroupedSetPace',
            'selector' => 'Set_Pace',
            'modes' => [
                'pace' => SetPaceAction::ACTION,
            ],
        ],
        [
            'code' => 'GroupedGive',
            'selector' => 'Give',
            'modes' => [
                'item' => GiveItemToAction::ACTION,
                'gold' => GiveGoldToAction::ACTION,
            ],
        ],
        [
            'code' => 'GroupedExchange',
            'selector' => 'Exchange',
            'modes' => [
                'trade' => OpenInventoryAction::ACTION,
                'receive_gift' => AcceptGiftAction::ACTION,
            ],
        ],
    ];

    /**
     * Donor codes for the modes that have no leaf here.
     *
     * Attack and Brawl run as their own attack and brawl actions (CombatAction), each off by default and confirmed in
     * game, not as modes of this donor group. TravelTo is travel_to, and both walk-speed commands are set_pace.
     *
     * @var list<array{selector: string, mode: string, donor: string}>
     */
    private const UNRESOLVED = [
        ['selector' => 'Start_Combat', 'mode' => 'lethal', 'donor' => 'Attack'],
        ['selector' => 'Start_Combat', 'mode' => 'brawl', 'donor' => 'Brawl'],
    ];

    /** @var array<string, array{code: string, selector: string, mode: string}>|null */
    private static ?array $byLeaf = null;

    /**
     * Returns the nine groups in donor order.
     *
     * @return list<array{code: string, selector: string, modes: array<string, string|null>}>
     */
    public static function definitions(): array
    {
        return self::GROUPS;
    }

    /**
     * Returns the donor modes that have no leaf in a group here.
     *
     * @return list<array{selector: string, mode: string, donor: string}>
     */
    public static function unresolved(): array
    {
        return self::UNRESOLVED;
    }

    /**
     * Returns the group codes that have two or more checked modes on this line.
     *
     * A leaf that is not in a group is ignored. A group with one checked mode is not active,
     * so that leaf stays on its own choice line.
     *
     * @param list<string> $leaves
     * @return array<string, true>
     */
    public static function active(array $leaves): array
    {
        $present = [];
        foreach ($leaves as $leaf) {
            $placed = self::placement($leaf);
            if ($placed === null) {
                continue;
            }
            $present[$placed['code']][$placed['mode']] = true;
        }
        $active = [];
        foreach ($present as $code => $modes) {
            if (count($modes) >= 2) {
                $active[$code] = true;
            }
        }

        return $active;
    }

    /**
     * Prefixes a checked leaf with its selector and mode when that group is active.
     *
     * Inventory names no item. The native read ignores a search string, so the choice
     * does not grow a filtered option. An inactive group returns the leaf line unchanged.
     *
     * @param array<string, true> $active Group codes from active().
     */
    public static function facing(string $leaf, string $detail, array $active): string
    {
        $placed = self::placement($leaf);
        if ($placed === null || !isset($active[$placed['code']])) {
            return $detail;
        }
        $line = $placed['selector'] . '; mode ' . $placed['mode'];
        if ($placed['mode'] === 'inventory') {
            $line .= '; no item filter';
        }
        if ($detail !== '') {
            $line .= '; ' . $detail;
        }

        return $line;
    }

    /**
     * Finds the group and mode for one leaf, or null when the leaf is not grouped.
     *
     * @return array{code: string, selector: string, mode: string}|null
     */
    private static function placement(string $leaf): ?array
    {
        if (self::$byLeaf === null) {
            self::$byLeaf = [];
            foreach (self::GROUPS as $group) {
                foreach ($group['modes'] as $mode => $name) {
                    if ($name === null || $name === '') {
                        continue;
                    }
                    self::$byLeaf[$name] = [
                        'code' => $group['code'],
                        'selector' => $group['selector'],
                        'mode' => $mode,
                    ];
                }
            }
        }

        return self::$byLeaf[$leaf] ?? null;
    }
}
