<?php

/**
 * The receipt shapes of the built-in actions whose published result is more than one true field.
 *
 * Each check takes the fields a resolved action would publish, then its wire name, and says whether they are one complete result
 * this action marks for an outcome report. ActionDefinitions names these as each family's receipt shape.
 * ActionReceipt::covers() has already refused a name without a receipt and any field set with a trade offer.
 * A new action may point its definition at a static method of its own class with the same signature instead.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class ActionReceiptShapes
{
    /**
     * One true result field and nothing beside it.
     *
     * @param array<string, mixed> $fields
     */
    public static function flag(array $fields, string $field): bool
    {
        return ($fields[$field] ?? null) === true
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /**
     * A companion order of this action's own verb. Go To Sleep must carry its complete order alone.
     *
     * @param array<string, mixed> $fields
     */
    public static function companionOrder(string $action, array $fields): bool
    {
        if ($action === CompanionOrders::SLEEP_ACTION) {
            $order = $fields[CompanionOrders::RESULT_FIELD] ?? null;

            return count($fields) === 1
                && is_array($order)
                && array_keys($order) === ['verb', 'chain_id', 'owner_rid', 'character_id']
                && ($order['verb'] ?? null) === 'sleep'
                && is_string($order['chain_id']) && $order['chain_id'] !== ''
                && is_string($order['owner_rid']) && $order['owner_rid'] !== ''
                && is_int($order['character_id']) && $order['character_id'] > 0
                && !isset($fields[InspectAction::RESULT_FIELD])
                && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
        }
        $verb = CompanionOrders::verbFor($action, true);

        return $verb !== null
            && !isset($fields[InspectAction::RESULT_FIELD])
            && is_array($fields[CompanionOrders::RESULT_FIELD] ?? null)
            && ($fields[CompanionOrders::RESULT_FIELD]['verb'] ?? null) === $verb;
    }

    /** @param array<string, mixed> $fields */
    public static function makeFollower(array $fields): bool
    {
        return $fields === MakeFollowerAction::result();
    }

    /** @param array<string, mixed> $fields */
    public static function inspect(array $fields): bool
    {
        return isset($fields[InspectAction::RESULT_FIELD]) && !isset($fields[CompanionOrders::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function forgiveCrime(array $fields): bool
    {
        $faction = $fields[ForgiveCrimeAction::RESULT_FIELD] ?? null;

        return is_array($faction)
            && array_keys($faction) === ['faction_rid', 'faction_plugin']
            && is_string($faction['faction_rid']) && $faction['faction_rid'] !== ''
            && is_string($faction['faction_plugin']) && $faction['faction_plugin'] !== ''
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function addBounty(array $fields): bool
    {
        $bounty = $fields[AddBountyAction::RESULT_FIELD] ?? null;

        return is_array($bounty)
            && array_keys($bounty) === ['faction_rid', 'faction_plugin', 'crime_type', 'amount', 'violent']
            && is_string($bounty['faction_rid']) && $bounty['faction_rid'] !== ''
            && is_string($bounty['faction_plugin']) && $bounty['faction_plugin'] !== ''
            && is_string($bounty['crime_type']) && is_int($bounty['amount']) && is_bool($bounty['violent'])
            && AddBountyAction::matchesPolicy($bounty['crime_type'], $bounty['amount'], $bounty['violent'])
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function payBounty(array $fields): bool
    {
        $payment = $fields[PayBountyAction::RESULT_FIELD] ?? null;

        return is_array($payment)
            && array_keys($payment) === ['faction_rid', 'faction_plugin', 'amount']
            && is_string($payment['faction_rid']) && $payment['faction_rid'] !== ''
            && is_string($payment['faction_plugin']) && $payment['faction_plugin'] !== ''
            && is_int($payment['amount']) && $payment['amount'] >= 1 && $payment['amount'] <= PayBountyAction::INT32_MAX
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function arrest(array $fields): bool
    {
        $arrest = $fields[ArrestPlayerAction::RESULT_FIELD] ?? null;

        return is_array($arrest)
            && array_keys($arrest) === ['faction_rid', 'faction_plugin']
            && is_string($arrest['faction_rid']) && $arrest['faction_rid'] !== ''
            && is_string($arrest['faction_plugin']) && $arrest['faction_plugin'] !== ''
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function equipGear(array $fields): bool
    {
        return self::gear($fields, EquipGearAction::RESULT_FIELD);
    }

    /** Require the removal field even when both actions were offered. */
    public static function removeGear(array $fields): bool
    {
        return self::gear($fields, RemoveGearAction::RESULT_FIELD);
    }

    /** The first piece and every additional piece must be a carried form. */
    private static function gear(array $fields, string $field): bool
    {
        $also = $fields[$field][EquipGearAction::ALSO_FIELD] ?? null;
        if ($also !== null) {
            // The other pieces of a set. Each one has the same shape as the first.
            if (!is_array($also) || !array_is_list($also) || $also === [] || count($also) >= EquipGearAction::MAX_PIECES) {
                return false;
            }
            foreach ($also as $piece) {
                if (!self::carriedForm([$field => $piece], $field)) {
                    return false;
                }
            }
            unset($fields[$field][EquipGearAction::ALSO_FIELD]);
        }

        return self::carriedForm($fields, $field);
    }

    /** @param array<string, mixed> $fields */
    public static function consume(array $fields): bool
    {
        return self::carriedForm($fields, ConsumeAction::RESULT_FIELD);
    }

    /** @param array<string, mixed> $fields */
    public static function giveGold(array $fields): bool
    {
        $gift = $fields[GiveGoldToAction::RESULT_FIELD] ?? null;

        return is_array($gift)
            && array_keys($gift) === ['recipient_rid', 'amount']
            && is_string($gift['recipient_rid'])
            && preg_match('/\A[0-9A-F]{8}\z/', $gift['recipient_rid']) === 1
            && $gift['recipient_rid'] !== '00000000'
            && $gift['recipient_rid'] !== GiveGoldToAction::GOLD_FORM
            && is_int($gift['amount'])
            && $gift['amount'] >= 1
            && $gift['amount'] <= GiveGoldToAction::MAX_AMOUNT
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function giveItem(array $fields): bool
    {
        $gift = $fields[GiveItemToAction::RESULT_FIELD] ?? null;

        return is_array($gift)
            && array_keys($gift) === ['recipient_rid', 'base_rid', 'amount']
            && is_string($gift['recipient_rid'])
            && preg_match('/\A[0-9A-F]{8}\z/', $gift['recipient_rid']) === 1
            && $gift['recipient_rid'] !== '00000000'
            && $gift['recipient_rid'] !== GiveGoldToAction::GOLD_FORM
            && is_string($gift['base_rid'])
            && preg_match('/\A[0-9A-F]{8}\z/', $gift['base_rid']) === 1
            && !str_starts_with($gift['base_rid'], 'FF')
            && $gift['base_rid'] !== '00000000'
            && $gift['base_rid'] !== GiveGoldToAction::GOLD_FORM
            && is_int($gift['amount'])
            && $gift['amount'] >= 1
            && $gift['amount'] <= GiveItemToAction::MAX_AMOUNT
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function followActor(array $fields): bool
    {
        $follow = $fields[FollowActorAction::RESULT_FIELD] ?? null;

        return is_array($follow)
            && array_keys($follow) === ['target_rid']
            && is_string($follow['target_rid'])
            && preg_match('/\A[0-9A-F]{8}\z/', $follow['target_rid']) === 1
            && $follow['target_rid'] !== '00000000'
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }

    /** @param array<string, mixed> $fields */
    public static function rentRoom(array $fields): bool
    {
        $room = $fields[RentRoomAction::RESULT_FIELD] ?? null;

        return count($fields) === 1 && is_array($room) && count($room) === 4
            && is_string($room['chain_id'] ?? null) && $room['chain_id'] !== ''
            && is_string($room['owner_rid'] ?? null) && preg_match('/^[0-9A-F]{8}$/D', $room['owner_rid']) === 1
            && !in_array($room['owner_rid'], ['00000000', '00000014'], true)
            && is_int($room['character_id'] ?? null) && $room['character_id'] > 0
            && is_int($room['cost_gold'] ?? null) && $room['cost_gold'] >= 1
            && $room['cost_gold'] <= ConfirmedTrading::MAX_PRICE;
    }

    /**
     * A carriage or ferry offer of the ride this action names.
     *
     * @param array<string, mixed> $fields
     */
    public static function paidRide(array $fields, string $action): bool
    {
        $ride = $action === HireFerryAction::ACTION ? HireFerryAction::class : HireCarriageAction::class;
        $offer = $fields[$ride::RESULT_FIELD] ?? null;

        return count($fields) === 1 && is_array($offer)
            && array_keys($offer) === ['chain_id', 'owner_rid', 'character_id', $ride::COST_FIELD, 'destination']
            && is_string($offer['chain_id']) && $offer['chain_id'] !== ''
            && is_string($offer['owner_rid']) && preg_match('/^[0-9A-F]{8}$/D', $offer['owner_rid']) === 1
            && !in_array($offer['owner_rid'], ['00000000', '00000014'], true)
            && is_int($offer['character_id']) && $offer['character_id'] > 0
            && is_int($offer[$ride::COST_FIELD]) && $offer[$ride::COST_FIELD] >= 1
            && $offer[$ride::COST_FIELD] <= ConfirmedTrading::MAX_PRICE
            && is_string($offer['destination'])
            && $ride::destination($offer['destination']) === $offer['destination'];
    }

    /** @param array<string, mixed> $fields */
    public static function castKnownSpell(array $fields): bool
    {
        return count($fields) === 1
            && CastKnownSpellAction::published($fields[CastKnownSpellAction::RESULT_FIELD] ?? null) !== null;
    }

    /**
     * One carried base form: an equip or a consume.
     *
     * @param array<string, mixed> $fields
     */
    private static function carriedForm(array $fields, string $field): bool
    {
        $form = $fields[$field] ?? null;

        return is_array($form)
            && array_keys($form) === ['base_rid', 'base_plugin']
            && is_string($form['base_rid'])
            && preg_match('/\A[0-9A-F]{8}\z/', $form['base_rid']) === 1
            && !str_starts_with($form['base_rid'], 'FF')
            && $form['base_rid'] !== '00000000'
            && is_string($form['base_plugin'])
            && $form['base_plugin'] !== ''
            && count($fields) === 1
            && !isset($fields[InspectAction::RESULT_FIELD])
            && !isset($fields[CompanionOrders::RESULT_FIELD])
            && !isset($fields[ConfirmedTrading::RESULT_FIELD]);
    }
}
