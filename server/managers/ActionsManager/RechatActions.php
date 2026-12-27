<?php

/**
 * Direct-line actions a Rechat continuation may also offer, when the game negotiates each one on that continuation.
 *
 * A continuation has no player line, so these actions cannot bind to one. The game instead sends the action's own
 * integer flag beside action_receipts on its dialogue.rechat, for the responder acceptRechat admits. Only the integer 1
 * is an offer: any other value of a present flag refuses the continuation, as Toast and Go To Sleep already do. The
 * published dialogue.action is receipt-marked and carries result.rechat_parent_request_id, so the game matches it to the
 * continuation that offered it. The responder's profile (dialogue.rechat.allow_actions) or a scene mood pin
 * (SceneMoodActions) must allow it, and both are checked again before publication.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\CharacterManager\InventoryObservation;

final class RechatActions
{
    /** The request flag of each action, by action name. Each one is the action's own direct-line flag. */
    public const FLAGS = [
        EndConversationAction::ACTION => EndConversationAction::CAPABILITY,
        CompanionOrders::SEAT_ACTION => CompanionOrders::SEAT_CAPABILITY,
        EquipGearAction::ACTION => EquipGearAction::CAPABILITY,
        RemoveGearAction::ACTION => RemoveGearAction::CAPABILITY,
        ConsumeAction::ACTION => ConsumeAction::CAPABILITY,
        GiveItemToAction::ACTION => GiveItemToAction::CAPABILITY,
        PickUpItemAction::ACTION => PickUpItemAction::CAPABILITY,
    ];

    /**
     * The lists the game freezes for those actions on the continuation, read from its private body. Their rows are the
     * actions' own: the line lists them from these lists, as a direct line does.
     */
    public const LISTS = ['listener_inventory', GiveItemToAction::RECIPIENTS, GiveItemToAction::STACKS, PickUpItemAction::TARGETS];

    /** Actions whose prompt row and choices come from a frozen list rather than from rows(). */
    public const LISTED = [
        EquipGearAction::ACTION, RemoveGearAction::ACTION, ConsumeAction::ACTION, GiveItemToAction::ACTION, PickUpItemAction::ACTION,
    ];

    /** Sit on a continuation: the responder sits down because the conversation leads there, not on the player's word. */
    private const SEAT_ROWS = [
        ['name' => CompanionOrders::SEAT_ACTION, 'summary' => 'Sit down on a free seat nearby.',
            'description' => 'Sit down on a free seat nearby when it fits what you say, such as settling in for a chat. '
                . 'You choose no seat; the nearest free one is used. Name nobody.'],
    ];

    /**
     * Returns the actions this continuation negotiates, or null when a present flag is not the integer 1.
     *
     * An action needs its own flag and action_receipts, both the integer 1. A missing flag leaves it off.
     *
     * @param array<string, mixed> $wire
     * @return list<string>|null
     */
    public static function offered(array $wire): ?array
    {
        if (array_key_exists(ActionReceipt::CAPABILITY, $wire) && $wire[ActionReceipt::CAPABILITY] !== 1) {
            return null;
        }
        $names = [];
        foreach (self::FLAGS as $name => $flag) {
            if (!array_key_exists($flag, $wire)) {
                continue;
            }
            if ($wire[$flag] !== 1) {
                return null;
            }
            if (($wire[ActionReceipt::CAPABILITY] ?? null) === 1) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Returns the flags of the named actions, to copy onto the admitted continuation.
     *
     * @param list<string> $names
     * @return array<string, int>
     */
    public static function flags(array $names): array
    {
        $flags = [];
        foreach ($names as $name) {
            if (isset(self::FLAGS[$name])) {
                $flags[self::FLAGS[$name]] = 1;
            }
        }

        return $flags;
    }

    /**
     * Returns the registry rows of the named inventory and recipient actions, as a direct line lists them.
     *
     * A Rechat turn builds no direct-line action list of its own, so these rows are asked for by gate here. Pick up
     * item is left out: its row carries the closed choices of the frozen nearby objects (withMovementRows).
     *
     * @param list<string> $names What the continuation still offers.
     * @return list<array<string, mixed>>
     */
    public static function listedRows(array $names): array
    {
        $listed = array_values(array_diff(array_intersect(self::LISTED, $names), [PickUpItemAction::ACTION]));
        if ($listed === []) {
            return [];
        }

        return array_values(array_filter(
            TurnActionSet::offeredRows(true, array_fill_keys($listed, true)),
            static fn (mixed $row): bool => is_array($row) && in_array($row['name'] ?? null, $listed, true)
        ));
    }

    /**
     * Freezes the lists of the negotiated actions for the continuation's responder, from its private body.
     *
     * An action whose list is missing or empty gets nothing, so it is not listed. The inventory follows the same
     * rules as on a direct line (InventoryObservation::canonical, then each action's own freeze).
     *
     * @param array<string, mixed> $wire The continuation's private body.
     * @param list<string> $names What offered() returned.
     * @return array{equip?: array<string, mixed>, remove?: array<string, mixed>, consume?: array<string, mixed>,
     *     give_recipients?: list<array<string, mixed>>, give_stacks?: list<array<string, mixed>>, pick_up?: list<array<string, mixed>>}
     */
    public static function freeze(array $wire, array $names, string $responderRid): array
    {
        $frozen = [];
        $inventory = null;
        if (array_intersect($names, [EquipGearAction::ACTION, RemoveGearAction::ACTION, ConsumeAction::ACTION]) !== []
            && is_array($wire['listener_inventory'] ?? null)) {
            try {
                $inventory = InventoryObservation::canonical($wire['listener_inventory'], 'listener_inventory');
            } catch (\InvalidArgumentException) {
                $inventory = null;
            }
            if (is_array($inventory) && ($inventory['owner_rid'] ?? null) !== $responderRid) {
                $inventory = null;
            }
        }
        if ($inventory !== null && in_array(EquipGearAction::ACTION, $names, true)) {
            $frozen['equip'] = EquipGearAction::freezeInventory($inventory);
        }
        if ($inventory !== null && in_array(RemoveGearAction::ACTION, $names, true)) {
            $frozen['remove'] = RemoveGearAction::freezeInventory($inventory, true);
        }
        if ($inventory !== null && in_array(ConsumeAction::ACTION, $names, true)) {
            $frozen['consume'] = ConsumeAction::freezeInventory($inventory);
        }
        if (in_array(GiveItemToAction::ACTION, $names, true)) {
            $frozen['give_recipients'] = GiveItemToAction::candidates($wire, $responderRid);
            $frozen['give_stacks'] = GiveItemToAction::stacks($wire);
        }
        if (in_array(PickUpItemAction::ACTION, $names, true)) {
            $frozen['pick_up'] = PickUpItemAction::candidates($wire, $responderRid);
        }

        return $frozen;
    }

    /**
     * Returns the prompt rows of the named actions, in FLAGS order.
     *
     * @param list<string> $names
     * @return list<array<string, mixed>>
     */
    public static function rows(array $names): array
    {
        $rows = [];
        foreach (array_keys(self::FLAGS) as $name) {
            if (!in_array($name, $names, true)) {
                continue;
            }
            array_push($rows, ...match ($name) {
                EndConversationAction::ACTION => EndConversationAction::actions(),
                CompanionOrders::SEAT_ACTION => self::SEAT_ROWS,
                default => [],
            });
        }

        return $rows;
    }

    /**
     * True when a resolved reply for this action names no argument it does not take.
     *
     * @param array<string, mixed> $reply
     */
    public static function replyFits(string $name, array $reply): bool
    {
        return match ($name) {
            EndConversationAction::ACTION => !ToastAction::replyHasArguments($reply),
            CompanionOrders::SEAT_ACTION => !CompanionOrders::seatReplyHasArguments($reply),
            // The item, recipient or object is checked against the frozen lists when the action fields are built.
            EquipGearAction::ACTION, RemoveGearAction::ACTION, ConsumeAction::ACTION, GiveItemToAction::ACTION,
            PickUpItemAction::ACTION => true,
            default => false,
        };
    }

    /**
     * Marks a continuation's payload for publication, or returns null when it may not be published.
     *
     * The payload gets result.rechat_parent_request_id and the action receipt mark. A payload of an action not in
     * FLAGS is returned unchanged.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public static function finish(array $payload, string $parentRequestId, bool $publish): ?array
    {
        $name = $payload['result']['action'] ?? null;
        if (!is_string($name) || !isset(self::FLAGS[$name])) {
            return $payload;
        }
        // Sit leaves only as the bound companion order the receipt covers, with verb sit.
        $order = $payload['result'][CompanionOrders::RESULT_FIELD] ?? null;
        if ($name === CompanionOrders::SEAT_ACTION && (!is_array($order) || ($order['verb'] ?? null) !== 'sit')) {
            return null;
        }
        if (!$publish || $parentRequestId === '') {
            return null;
        }
        $payload['result']['rechat_parent_request_id'] = $parentRequestId;

        return ActionReceipt::mark($payload);
    }
}
