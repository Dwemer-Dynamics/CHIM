<?php

/**
 * Take gold from the player: the NPC the player speaks to directly may ask for one amount of gold.
 *
 * Donor name TakeGoldFromPlayer. The seed offers it to NPCs and followers, not the narrator, and
 * is_activated is false. The donor parameter is target and holds the amount. This action does not
 * use that parameter. The resolver picks one amount the player stated, and no item, person, or
 * other target. The dialogue reply carries no amount field in single-step or two-step mode. The
 * amount is the player's number, or the NPC's own spoken price when the player named none
 * (ActionResolver::amountFor()). A Cheat Mode order with no number takes the newest amount said
 * between the player and the NPC in the last five history lines (ActionResolver::orderAmount()).
 * The game asks the player before any gold moves. This server does not move
 * gold or open that prompt.
 *
 * The sealed quote is gold_request and has exactly chain_id, owner_rid, character_id and amount.
 * amount is the selected positive whole number. When a turn may list the action, readPolicy() is
 * read once. No stored row keeps the donor default, which is disabled. A failed read, or a stored
 * override that cannot be trusted for enabled or max_amount, leaves the action unlisted and unsent.
 * A stored max_amount of 0 is a real cap, the same typed disable as ConfirmedTrading max_price, and
 * not an unset cap. It seals no quote. The selectable amount is still a whole number from 1 to the
 * effective cap, and that cap is never above ConfirmedTrading::MAX_PRICE. The summary, description
 * and cap replace the offered row only where they differ. A selected quote reads the policy again
 * before it is sent.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\Logger;
use Chim\Managers\ReferenceResolver\RuntimeId;
use Throwable;

final class TakeGoldFromPlayerAction
{
    /** The action name the model writes. It is the wire name. */
    public const ACTION = 'take_gold_from_player';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'TakeGoldFromPlayer';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'take_gold_from_player';

    /** The dialogue.action object. It is the sealed quote. */
    public const RESULT_FIELD = 'gold_request';

    /** The reply field filled from the amount argument. */
    public const AMOUNT_FIELD = 'gold_amount';

    /**
     * Where this action may be offered. NPC dialogue only, until the registry lists it.
     *
     * @var list<string>
     */
    public const SCOPES = ['npc'];

    /** A whole positive number of gold with no sign, leading zero, spaces or decimals. */
    private const AMOUNT_PATTERN = '/\A[1-9][0-9]{0,5}\z/';

    /** Shown in the prompt's action list only while this action may be offered. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Take a chosen amount of the player\'s gold, once the player agrees.',
            'description' => 'Only when the player is giving you gold. The amount is the one the player names, or the price you named '
                . 'that the player accepts, from 1 to the cap. Do not name an item, another person, or a target. The player is the only '
                . 'source of the gold. The game asks the player before any gold moves.',
            'arguments' => [
                'amount' => 'The gold to take from the player, a whole number from 1 to ' . ConfirmedTrading::MAX_PRICE . '.',
            ],
            'fields' => ['amount' => self::AMOUNT_FIELD],
        ],
    ];

    /** The reply field for the amount, shown only while this action may be offered. */
    private const FIELDS = [
        self::AMOUNT_FIELD => 'When action is take_gold_from_player: the gold to take from the player, a whole number such as "3"; otherwise omit it.',
    ];

    /**
     * Binds the original direct player line to the NPC that answers it.
     *
     * Null when the line cannot carry a quote. The result never echoes the text.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the action for the prompt.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Returns the reply field for the amount: name => instruction.
     *
     * @return array<string, string>
     */
    public static function fields(): array
    {
        return self::FIELDS;
    }

    /**
     * Reads one positive amount inside the cap, or null when the value is not that amount.
     *
     * A float, a sign, a leading zero, zero, and a value above the cap are not an amount. The cap
     * itself must be from 1 to ConfirmedTrading::MAX_PRICE. A cap of 0 seals nothing.
     */
    public static function amountIn(mixed $value, int $cap): ?int
    {
        if ($cap < 1 || $cap > ConfirmedTrading::MAX_PRICE) {
            return null;
        }
        if (is_int($value)) {
            return $value >= 1 && $value <= $cap ? $value : null;
        }
        if (!is_string($value) || preg_match(self::AMOUNT_PATTERN, $value) !== 1) {
            return null;
        }
        $amount = (int) $value;

        return $amount >= 1 && $amount <= $cap ? $amount : null;
    }

    /**
     * Returns the selected amount, or null when the reply is not one amount inside the cap.
     *
     * The resolver maps the two-step amount to gold_amount before this check. A separate
     * amount field may be empty or zero, and only gold_amount can authorize the quote.
     *
     * @param array<string, mixed> $reply
     */
    public static function selection(array $reply, int $cap): ?int
    {
        if (array_key_exists('action', $reply) && ($reply['action'] ?? null) !== self::ACTION) {
            return null;
        }
        foreach (['mode', 'target', 'item', 'action_target', 'action_item'] as $field) {
            // A target that only names the player is no target: the player is the only source of the gold.
            if (self::filled($reply, $field) && !(in_array($field, ['target', 'action_target'], true) && CombatAction::namesPlayer($reply[$field]))) {
                return null;
            }
        }
        if (!self::unusedAmount($reply['amount'] ?? null)) {
            return null;
        }

        return self::amountIn($reply[self::AMOUNT_FIELD] ?? null, $cap);
    }

    /**
     * Builds the sealed gold_request quote, or returns null.
     *
     * The payload has exactly chain_id, owner_rid, character_id and amount. amount is the selected
     * positive whole number. $maxAmount is the cap capForDispatch() returned. Unlike offer_sale,
     * a missing cap is not the ceiling: this action is off until that read returns a cap from 1 to
     * ConfirmedTrading::MAX_PRICE. A null cap, a cap of 0, or a cap above the ceiling seals nothing.
     * This method does not move gold.
     *
     * @param array<string, mixed> $reply The parsed reply or the two-step answer.
     * @param array<string, mixed> $origin The binding origin() returned for this request.
     * @param int|null $maxAmount The positive cap from capForDispatch(), or null when that read refused.
     * @return array{chain_id: string, owner_rid: string, character_id: int, amount: int}|null
     */
    public static function quoteFor(array $reply, array $origin, int $characterId, ?int $maxAmount = null): ?array
    {
        if (($reply['action'] ?? null) !== self::ACTION || $characterId < 1
            || $maxAmount === null || $maxAmount < 1 || $maxAmount > ConfirmedTrading::MAX_PRICE) {
            return null;
        }
        $chain = $origin['chain_id'] ?? null;
        $owner = RuntimeId::tryParse(is_string($origin['owner_rid'] ?? null) ? $origin['owner_rid'] : null);
        if (!is_string($chain) || $chain === '' || strlen($chain) > 128 || $owner === null || $owner->isPlayer()) {
            return null;
        }
        $amount = self::selection($reply, $maxAmount);
        if ($amount === null) {
            return null;
        }

        return [
            'chain_id' => $chain,
            'owner_rid' => $owner->value,
            'character_id' => $characterId,
            'amount' => $amount,
        ];
    }

    /**
     * Reads the effective policy once.
     *
     * No stored row is the donor default: disabled, with the ceiling as the cap. A database error,
     * or a stored override that is not an object or whose enabled flag or cap the declaration
     * rejects, returns null. The caller then does not offer or send a quote. Invalid label, summary
     * or description text falls back to that field's default. A stored 0 cap is valid and is returned.
     *
     * @return array{enabled: bool, summary: string, description: string, max_amount: int}|null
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
            Logger::log(Logger::ERROR, 'TakeGoldFromPlayer', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $policy = self::policyFor($row === null ? [] : $row['overrides'], $row !== null);
        if ($row !== null && $policy === null) {
            Logger::log(Logger::ERROR, 'TakeGoldFromPlayer', 'take_gold_from_player overrides cannot be applied');
        }

        return $policy;
    }

    /**
     * Maps one stored override onto the effective policy. $present is false when no row is stored.
     *
     * @return array{enabled: bool, summary: string, description: string, max_amount: int}|null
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
        if (ActionMetadata::blockedByProblems(ActionMetadata::problems($definition, $stored), 'max_amount')) {
            return null;
        }
        $projected = ActionMetadata::project($definition, 0, $stored);
        $enabled = $projected['fields']['enabled']['effective'] ?? null;
        $summary = $projected['fields']['summary']['effective'] ?? null;
        $description = $projected['fields']['description']['effective'] ?? null;
        $maxAmount = $projected['fields']['max_amount']['effective'] ?? null;
        if (!is_bool($enabled) || !is_string($summary) || $summary === '' || !is_string($description) || $description === ''
            || !is_int($maxAmount) || $maxAmount < 0 || $maxAmount > ConfirmedTrading::MAX_PRICE) {
            return null;
        }

        return [
            'enabled' => $enabled,
            'summary' => $summary,
            'description' => $description,
            'max_amount' => $maxAmount,
        ];
    }

    /**
     * Reads the policy again for a quote the model selected.
     *
     * The editor can change the row while the model runs. A failed reread, a disabled action, or a
     * cap of 0 returns null, and the quote is not sent. A positive cap is the most gold one quote
     * may name.
     */
    public static function capForDispatch(): ?int
    {
        $policy = self::readPolicy();
        if ($policy === null || $policy['enabled'] !== true || $policy['max_amount'] < 1) {
            return null;
        }

        return $policy['max_amount'];
    }

    /**
     * Copies the offered action with the effective summary, description and amount cap.
     *
     * Text and the cap that still equal the built-in action are left as they are, so an empty
     * store does not change the row. The action name stays take_gold_from_player. A cap of 0 is
     * named as sealing no quote. The caller does not offer the row when the action is disabled or
     * the cap is 0.
     *
     * @param array<string, mixed> $action The offered row, before this policy is applied.
     * @param array{enabled: bool, summary: string, description: string, max_amount: int} $policy
     * @return array<string, mixed>
     */
    public static function withPolicy(array $action, array $policy): array
    {
        $builtin = self::ACTIONS[0];
        if ($policy['summary'] !== $builtin['summary']) {
            $action['summary'] = $policy['summary'];
        }
        if ($policy['description'] !== $builtin['description']) {
            $action['description'] = $policy['description'];
        }
        if ($policy['max_amount'] !== ConfirmedTrading::MAX_PRICE) {
            $arguments = is_array($action['arguments'] ?? null) ? $action['arguments'] : $builtin['arguments'];
            $arguments['amount'] = $policy['max_amount'] < 1
                ? 'No amount is accepted. A cap of 0 takes no gold.'
                : 'The gold to take from the player, a whole number from 1 to ' . $policy['max_amount'] . '.';
            $action['arguments'] = $arguments;
        }

        return $action;
    }

    /**
     * Returns the reply-field instruction, naming the effective cap only when it is not the ceiling.
     *
     * A cap of 0 tells the model not to write an amount. The caller does not offer the field then.
     *
     * @param array{max_amount: int} $policy
     * @return array<string, string>
     */
    public static function fieldsForPolicy(array $policy): array
    {
        $fields = self::FIELDS;
        if ($policy['max_amount'] === 0) {
            $fields[self::AMOUNT_FIELD] = 'When action is take_gold_from_player: do not write an amount. A cap of 0 takes no gold; otherwise omit it.';
        } elseif ($policy['max_amount'] !== ConfirmedTrading::MAX_PRICE) {
            $fields[self::AMOUNT_FIELD] = 'When action is take_gold_from_player: the gold to take from the player, a whole number from 1 to '
                . $policy['max_amount'] . '; otherwise omit it.';
        }

        return $fields;
    }

    /**
     * Tells whether a reply field carries a value this action would have to read.
     *
     * An empty string is unused. Zero is a value.
     *
     * @param array<string, mixed> $reply
     */
    private static function filled(array $reply, string $field): bool
    {
        if (!array_key_exists($field, $reply)) {
            return false;
        }
        $value = $reply[$field];
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return $value !== null;
    }

    /**
     * Tells whether amount is the resolver's unused default rather than a chosen amount.
     *
     * Zero, an empty string and null are unused. A mapped gold_amount of zero is not unused.
     */
    private static function unusedAmount(mixed $value): bool
    {
        return $value === null || $value === '' || $value === 0 || $value === 0.0 || $value === '0';
    }
}
