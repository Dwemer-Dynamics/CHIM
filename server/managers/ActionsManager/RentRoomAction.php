<?php

/**
 * Rent room: the innkeeper the player speaks to directly may rent one room for a set gold fee.
 *
 * Donor name RentRoom at HerikaServer 2bdde717, data/core_action_seed.sql line 51. The seed
 * offers it to NPCs and followers, not the narrator, and is_activated is true. The parameter
 * list requires nothing and tells the model to keep target blank. The editor field is cost_gold,
 * an integer whose default is 10 and whose minimum is 1. The donor names no maximum. This server
 * will not transport a fee above ConfirmedTrading::MAX_PRICE. The seed's follow-up prompt is
 * disabled. The game owns the innkeeper faction, awake check and exact placed bed. The
 * server binds the quote to the innkeeper on the original request.
 *
 * The model writes rent_room and no target, item, mode or amount. The fee is cost_gold from
 * the action's metadata, never a number the model writes. When a turn may list the action,
 * readPolicy() is read once and freezeFee() keeps that fee for the turn. With no stored override,
 * a qualifying turn offers the room for 10 gold. A policy read failure or an invalid saved
 * enabled flag or fee leaves the action unlisted. Invalid summary or description text falls
 * back to the row below. A selected rental reads the policy again and publishes only when the
 * stored fee is still the frozen one.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\Logger;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Throwable;

final class RentRoomAction
{
    /** The action name the model writes. It is the wire name. */
    public const ACTION = 'rent_room';

    /** Donor function name. Rent_Room is the seed label and is not a second action. */
    public const DONOR_NAME = 'RentRoom';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'rent_room';

    /** The dialogue.action object. It is the sealed quote. */
    public const RESULT_FIELD = 'room_offer';

    /** The metadata field that holds the fee. The model does not write it. */
    public const COST_FIELD = 'cost_gold';

    /** Donor editor default, in gold. The metadata declaration must use this same default. */
    public const DEFAULT_COST_GOLD = 10;

    /**
     * Where this action may be offered. NPC dialogue only, which is also how a follower is offered.
     * The narrator and Director are outside the donor audience.
     *
     * @var list<string>
     */
    public const SCOPES = ['npc'];

    /**
     * Returns the action for the prompt.
     *
     * The argument list is empty. The fee is not one of those arguments.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actions(): array
    {
        return [self::row(self::DEFAULT_COST_GOLD)];
    }

    /**
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * True only for the integer 1 the game sends on the original line.
     *
     * A string, a boolean and any other number are not this offer.
     */
    public static function acceptsCapability(mixed $flag): bool
    {
        return $flag === 1;
    }

    /**
     * True when the captured binding is still this request's dialogue origin.
     *
     * Both DialogueActions::origin() and origin() must still return that same binding. A null
     * binding is not an offer. The capability flag is not read here; acceptsCapability() checks
     * it on the original body before it is removed. This does not read the fee or name a bed.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $bound The origin captured from the original line.
     */
    public static function currentRequest(array $input, ?array $bound): bool
    {
        if ($bound === null) {
            return false;
        }
        $origin = DialogueActions::origin($input);

        return $origin !== null && $bound === $origin && self::origin($input) === $origin;
    }

    /**
     * No-argument validator: true when the reply names this action and supplies nothing else.
     *
     * An empty string is an unused target or item. Zero, an empty string and null are an unused
     * amount. Any other target, item, mode or amount means the model tried to fill an argument
     * this action does not take, so the reply is not a rental.
     *
     * @param array<string, mixed> $reply
     */
    public static function acceptsReply(array $reply): bool
    {
        if (($reply['action'] ?? null) !== self::ACTION || array_key_exists(self::COST_FIELD, $reply)) {
            return false;
        }
        foreach (['mode', 'action_target', 'action_item', 'target', 'item'] as $field) {
            if (!array_key_exists($field, $reply)) {
                continue;
            }
            $value = $reply[$field];
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return false;
                }
                continue;
            }
            if ($value !== null) {
                return false;
            }
        }
        if (!array_key_exists('amount', $reply)) {
            return true;
        }
        $amount = $reply['amount'];

        return $amount === null || $amount === '' || $amount === 0 || $amount === 0.0 || $amount === '0';
    }

    /**
     * Reads the effective policy once.
     *
     * The declaration is ActionMetadata for this owner and rent_room, added separately. Until
     * it exists this returns null, so nothing is offered. No stored row then means enabled and
     * the default fee. A database error, or a stored override that is not an object or whose
     * enabled flag or cost_gold the declaration rejects, returns null. Invalid summary or
     * description text falls back to the row's own sentence. A fee of 0 is not a stored off
     * switch; it is rejected.
     *
     * @return array{enabled: bool, summary: string, description: string, cost_gold: int}|null
     */
    public static function readPolicy(): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, self::ACTION);
        if ($definition === null) {
            return null;
        }
        try {
            $row = ActionMetadataDAO::readOverride(ActionMetadata::OWNER, self::ACTION);
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'RentRoom', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $policy = self::policyFor($row === null ? [] : $row['overrides'], $row !== null);
        if ($row !== null && $policy === null) {
            Logger::log(Logger::ERROR, 'RentRoom', 'rent_room overrides cannot be applied');
        }

        return $policy;
    }

    /**
     * Maps one stored override onto the effective policy. $present is false when no row is stored.
     *
     * The declaration must supply enabled, summary, description and cost_gold. cost_gold has to
     * be an integer from 1 through ConfirmedTrading::MAX_PRICE. Text the declaration rejects is
     * left out of the block, so the projected sentence stays the row default.
     *
     * @return array{enabled: bool, summary: string, description: string, cost_gold: int}|null
     */
    public static function policyFor(mixed $stored, bool $present): ?array
    {
        $definition = ActionMetadata::definition(ActionMetadata::OWNER, self::ACTION);
        if ($definition === null) {
            return null;
        }
        if (!$present) {
            $stored = [];
        } elseif (!is_array($stored) || ($stored !== [] && array_is_list($stored))) {
            return null;
        }
        if (ActionMetadata::blockedByProblems(ActionMetadata::problems($definition, $stored), self::COST_FIELD)) {
            return null;
        }
        $projected = ActionMetadata::project($definition, 0, $stored);
        $enabled = $projected['fields']['enabled']['effective'] ?? null;
        $summary = $projected['fields']['summary']['effective'] ?? null;
        $description = $projected['fields']['description']['effective'] ?? null;
        $cost = $projected['fields'][self::COST_FIELD]['effective'] ?? null;
        if (!is_bool($enabled) || !is_string($summary) || $summary === '' || !is_string($description) || $description === ''
            || !is_int($cost) || $cost < 1 || $cost > ConfirmedTrading::MAX_PRICE) {
            return null;
        }

        return [
            'enabled' => $enabled,
            'summary' => $summary,
            'description' => $description,
            self::COST_FIELD => $cost,
        ];
    }

    /**
     * Keeps the validated fee for this turn, or returns null when the action cannot be offered.
     *
     * The fee is the policy's cost_gold. A disabled action, a missing fee, and a fee outside
     * 1 through ConfirmedTrading::MAX_PRICE freeze nothing. The result is the only fee a later
     * quote may publish.
     *
     * @param array{enabled: bool, summary: string, description: string, cost_gold: int} $policy
     */
    public static function freezeFee(array $policy): ?int
    {
        $cost = $policy[self::COST_FIELD] ?? null;
        if (($policy['enabled'] ?? null) !== true || !is_int($cost) || $cost < 1 || $cost > ConfirmedTrading::MAX_PRICE) {
            return null;
        }

        return $cost;
    }

    /**
     * Reads the policy again and keeps the frozen fee only when it is still the stored fee.
     *
     * The editor can change the row while the model runs. A failed reread, a disabled action,
     * or a stored fee that is no longer $frozen returns null. The quote is then not sent, and
     * the new fee is not substituted for the one this turn froze.
     */
    public static function feeForDispatch(int $frozen): ?int
    {
        if ($frozen < 1 || $frozen > ConfirmedTrading::MAX_PRICE) {
            return null;
        }
        $policy = self::readPolicy();
        if ($policy === null || $policy['enabled'] !== true || $policy[self::COST_FIELD] !== $frozen) {
            return null;
        }

        return $frozen;
    }

    /**
     * Copies the offered action with the effective summary, description and fee.
     *
     * Text that still equals the built-in row is left as it is, so an empty store does not
     * change the words. Custom text includes the authoritative fee so a price in that text
     * cannot replace the amount in the quote. The argument
     * list stays empty. The action name stays rent_room.
     *
     * @param array<string, mixed> $action The offered row, before this policy is applied.
     * @param array{enabled: bool, summary: string, description: string, cost_gold: int} $policy
     * @return array<string, mixed>
     */
    public static function withPolicy(array $action, array $policy): array
    {
        $builtin = self::row(self::DEFAULT_COST_GOLD);
        $cost = $policy[self::COST_FIELD];
        $priced = $cost !== self::DEFAULT_COST_GOLD && $cost >= 1 && $cost <= ConfirmedTrading::MAX_PRICE
            ? self::row($cost)
            : null;
        $feeInstruction = ' The current room fee is ' . $cost . ' gold. Use that fee if you mention a price.';
        if ($policy['summary'] !== $builtin['summary']) {
            $action['summary'] = $policy['summary'] . $feeInstruction;
        } elseif ($priced !== null) {
            $action['summary'] = $priced['summary'];
        }
        if ($policy['description'] !== $builtin['description']) {
            $action['description'] = $policy['description'] . $feeInstruction;
        } elseif ($priced !== null) {
            $action['description'] = $priced['description'];
        }

        return $action;
    }

    /**
     * Builds the sealed room_offer quote, or returns null.
     *
     * The reply must name this action and no argument. $frozenFee is the fee freezeFee()
     * returned for this turn. It is read again here and must still be the stored fee. The
     * payload has exactly chain_id, owner_rid, character_id and cost_gold. It does not name
     * a bed. This method does not move gold or rent a room.
     *
     * @param array<string, mixed> $reply The parsed reply or the two-step answer.
     * @param array<string, mixed> $origin The binding origin() returned for this request.
     * @return array{chain_id: string, owner_rid: string, character_id: int, cost_gold: int}|null
     */
    public static function quoteFor(array $reply, array $origin, int $characterId, int $frozenFee): ?array
    {
        $cost = self::feeForDispatch($frozenFee);
        if ($cost === null || !self::acceptsReply($reply)) {
            return null;
        }

        return self::sealed($origin, $characterId, $cost);
    }

    /**
     * Builds the room_offer object from a fee this turn already froze.
     *
     * This does not read the policy again and does not move gold. quoteFor()
     * is the publication check: it keeps the fee only when the stored policy
     * is still this one. The keys are chain_id, owner_rid, character_id and
     * cost_gold, in that order.
     *
     * @param array<string, mixed> $origin
     * @return array{chain_id: string, owner_rid: string, character_id: int, cost_gold: int}|null
     */
    public static function sealed(array $origin, int $characterId, int $cost): ?array
    {
        $chain = $origin['chain_id'] ?? null;
        $owner = RuntimeId::tryParse(is_string($origin['owner_rid'] ?? null) ? $origin['owner_rid'] : null);
        if (!is_string($chain) || $chain === '' || strlen($chain) > 128 || $owner === null || $owner->isPlayer()
            || $characterId < 1 || $cost < 1 || $cost > ConfirmedTrading::MAX_PRICE) {
            return null;
        }

        return [
            'chain_id' => $chain,
            'owner_rid' => $owner->value,
            'character_id' => $characterId,
            self::COST_FIELD => $cost,
        ];
    }

    /**
     * Returns the prompt row for one legal fee.
     *
     * The default fee uses the sentence the metadata declaration must keep as its text default.
     * Another fee changes only that number. The argument list is always empty.
     *
     * @return array{name: string, summary: string, description: string, arguments: array{}}
     */
    private static function row(int $cost): array
    {
        $price = $cost . ' gold';

        return [
            'name' => self::ACTION,
            'summary' => 'Rent the player a room for ' . $price . '.',
            'description' => 'Rent the player a room for ' . $price . '. Only an innkeeper does this, and only for the player. '
                . 'Name nobody. Leave the target blank. Do not write a price or an amount. The gold cost is already set.',
            'arguments' => [],
        ];
    }
}
