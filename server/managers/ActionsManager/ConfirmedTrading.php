<?php

/**
 * Confirmed trading: the NPC the player speaks to directly may offer to sell one item it carries.
 *
 * The game offers a direct sale only for a typed or spoken player line to an NPC that may trade now
 * ("confirmed_trading": 1). A two-step sale is a separate offer ("confirmed_trading_two_step": 1):
 * the same spelling a native request flag uses, and only a game that will read a sale on a
 * dialogue.action message sends it. The model names one item from the NPC's inventory and a price; the
 * server checks both against the inventory the game sent with this line and binds the offer to that
 * line, NPC and character. The game then asks the player to confirm and moves the item and the gold
 * itself. The model never chooses an actor, a form or a count; the count is always one.
 *
 * When a turn may list the sale, readPolicy() is read once. No stored row keeps this action as
 * written below. A failed read, or an override that cannot be trusted for enabled or max_price,
 * leaves the sale unlisted and unsent. The summary, description and cap replace the offered row
 * only where they differ. A selected sale reads the policy again before it is sent.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ActionMetadataDAO;
use Chim\Lib\Logger;
use Chim\Managers\WorldManager\NearbyItemObservation;
use Throwable;

final class ConfirmedTrading
{
    /** The direct-sale request flag, held outside the request body before plugins run. */
    public const CAPABILITY = 'confirmed_trading';

    /**
     * The two-step sale request flag, held outside the request body before plugins run.
     * Spelled like the native capability constants (confirmed_trading, companion_orders): the game
     * sends it only when it will apply a trade_offer on a dialogue.action message.
     */
    public const TWO_STEP_CAPABILITY = 'confirmed_trading_two_step';

    /** The dialogue.result field the game reads. */
    public const RESULT_FIELD = 'trade_offer';

    /** The action name the model writes when it offers a sale. */
    public const ACTION = 'offer_sale';

    /** The reply fields that carry the item name and the price while a sale may be offered. */
    public const ITEM_FIELD = 'trade_item';
    public const GOLD_FIELD = 'trade_gold';

    /** The highest price the game accepts, in gold. */
    public const MAX_PRICE = 100000;

    /** The longest item name, in UTF-8 bytes; the same bound as the inventory the game sends. */
    public const MAX_ITEM_BYTES = 160;

    /** Every offer moves exactly one item. */
    private const ITEM_COUNT = 1;

    /** A whole positive number of gold with no sign, leading zero, spaces or decimals. */
    private const PRICE_PATTERN = '/\A[1-9][0-9]{0,5}\z/';

    /** Shown in the prompt's action list only while the game offered trading for this line. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Sell the player one item you carry, for a price.',
            'description' => 'Only when the player explicitly asks to buy something you carry and are not wearing; '
                . 'one single item, and ' . self::GOLD_FIELD . ' is its price.',
            // Two-step mode: what the second call writes, and the reply fields it fills.
            'arguments' => [
                'item' => 'The exact name of the one item sold, as written in your inventory.',
                'amount' => 'The price in gold for that one item, a whole number from 1 to 100000.',
            ],
            'fields' => ['item' => self::ITEM_FIELD, 'amount' => self::GOLD_FIELD],
        ],
    ];

    /** Instructions for the two reply fields, shown only while the game offered trading for this line. */
    private const FIELDS = [
        self::ITEM_FIELD => 'When action is offer_sale: the exact name of the one item you sell, as written in your inventory; otherwise omit it.',
        self::GOLD_FIELD => 'When action is offer_sale: the price in gold for that one item, a whole number such as "3"; otherwise omit it.',
    ];

    /**
     * Binds the original direct player line, including its exact text, to the NPC in its audience
     * that answers it.
     *
     * The same fields are read again after plugins run; a sale is offered only while they are
     * unchanged, so a plugin cannot turn another line into a sale. Null when the line cannot
     * carry one. The text stays server-side; the result never echoes it.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        $text = $input['dialogue']['text'] ?? null;
        if (($input['type'] ?? null) !== 'dialogue.request' || !is_string($text) || trim($text) === '') {
            return null;
        }
        $origin = NearbyItemObservation::origin($input);
        return $origin === null ? null : $origin + ['text' => $text];
    }

    /**
     * Returns the trading action for the prompt.
     *
     * @return array<int, array<string, string>>
     */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * Returns the reply fields for the item name and the price: name => instruction.
     *
     * @return array<string, string>
     */
    public static function fields(): array
    {
        return self::FIELDS;
    }

    /**
     * Builds the dialogue.result field when the reply offers a sale the game can check, or returns null.
     *
     * The action must be offer_sale and the price a whole number from 1 to the effective cap, written
     * without sign, spaces or leading zero. The cap is $maxPrice when the caller read one, and
     * MAX_PRICE otherwise; it is never above MAX_PRICE. The item must be named exactly as one, and
     * only one, entry of this line's complete inventory, unequipped and with at least one unit.
     * Anything else drops the offer; the reply itself is still spoken.
     *
     * @param array<string, mixed> $replyData The parsed reply.
     * @param array<string, mixed> $origin The binding origin() returned for this request.
     * @param array<string, mixed>|null $listenerInventory The canonical listener_inventory of this request.
     * @param int|null $maxPrice The effective max_price for this offer, or null for MAX_PRICE.
     * @return array<string, mixed>|null
     */
    public static function offerFor(array $replyData, array $origin, int $characterId, ?array $listenerInventory, ?int $maxPrice = null): ?array
    {
        $cap = $maxPrice ?? self::MAX_PRICE;
        $item = $replyData[self::ITEM_FIELD] ?? null;
        $gold = $replyData[self::GOLD_FIELD] ?? null;
        if (($replyData['action'] ?? null) !== self::ACTION || !is_string($item) || !is_string($gold)
            || preg_match(self::PRICE_PATTERN, $gold) !== 1 || $cap < 1 || $cap > self::MAX_PRICE || (int) $gold > $cap
            || $item === '' || strlen($item) > self::MAX_ITEM_BYTES || $characterId < 1) {
            return null;
        }
        // Only a complete inventory read for this NPC can show the name is unique.
        if ($listenerInventory === null || ($listenerInventory['truncated'] ?? true) !== false
            || ($listenerInventory['owner_rid'] ?? null) !== $origin['owner_rid'] || !is_array($listenerInventory['items'] ?? null)) {
            return null;
        }
        $matches = array_values(array_filter(
            $listenerInventory['items'],
            static fn (mixed $entry): bool => is_array($entry) && ($entry['name'] ?? null) === $item
        ));
        if (count($matches) !== 1 || ($matches[0]['equipped'] ?? true) !== false
            || !is_int($matches[0]['count'] ?? null) || $matches[0]['count'] < self::ITEM_COUNT) {
            return null;
        }

        return [
            'chain_id' => $origin['chain_id'],
            'owner_rid' => $origin['owner_rid'],
            'character_id' => $characterId,
            'item_name' => $item,
            'count' => self::ITEM_COUNT,
            'price' => (int) $gold,
        ];
    }

    /**
     * Reads the effective offer_sale policy once.
     *
     * No stored row is the built-in sale. A database error, or a stored override that is not an
     * object or whose enabled flag or price cap the declaration rejects, returns null. The caller
     * then does not offer or send the sale: a failed read must not put a disabled sale or a raised
     * cap back. Invalid label, summary or description text falls back to that field's default.
     *
     * @return array{enabled: bool, summary: string, description: string, max_price: int}|null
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
            Logger::log(Logger::ERROR, 'ConfirmedTrading', 'Action metadata could not be read (' . $exception::class . ')');

            return null;
        }
        $policy = self::policyFor($row === null ? [] : $row['overrides'], $row !== null);
        if ($row !== null && $policy === null) {
            Logger::log(Logger::ERROR, 'ConfirmedTrading', 'offer_sale overrides cannot be applied');
        }

        return $policy;
    }

    /**
     * Maps one stored override onto the effective sale policy. $present is false when no row is stored.
     *
     * @return array{enabled: bool, summary: string, description: string, max_price: int}|null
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
        if (ActionMetadata::saleBlockedByProblems(ActionMetadata::problems($definition, $stored))) {
            return null;
        }
        $projected = ActionMetadata::project($definition, 0, $stored);
        $enabled = $projected['fields']['enabled']['effective'] ?? null;
        $summary = $projected['fields']['summary']['effective'] ?? null;
        $description = $projected['fields']['description']['effective'] ?? null;
        $maxPrice = $projected['fields']['max_price']['effective'] ?? null;
        if (!is_bool($enabled) || !is_string($summary) || $summary === '' || !is_string($description) || $description === ''
            || !is_int($maxPrice) || $maxPrice < 0 || $maxPrice > self::MAX_PRICE) {
            return null;
        }

        return [
            'enabled' => $enabled,
            'summary' => $summary,
            'description' => $description,
            'max_price' => $maxPrice,
        ];
    }

    /**
     * Reads the policy again for a sale the model selected.
     *
     * The editor can change the row while the model runs. A failed reread, a disabled sale or a
     * cap the declaration does not accept returns null, and the sale is not sent.
     */
    public static function capForDispatch(): ?int
    {
        $policy = self::readPolicy();
        if ($policy === null || $policy['enabled'] !== true || $policy['max_price'] === 0) {
            return null;
        }

        return $policy['max_price'];
    }

    /**
     * Copies the offered action with the effective summary, description and price cap.
     *
     * Text and the cap that still equal the built-in action are left as they are, so an empty
     * store does not change the row. The action name stays offer_sale.
     *
     * @param array<string, mixed> $action The offered row, before this policy is applied.
     * @param array{enabled: bool, summary: string, description: string, max_price: int} $policy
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
        if ($policy['max_price'] !== self::MAX_PRICE) {
            $arguments = is_array($action['arguments'] ?? null) ? $action['arguments'] : $builtin['arguments'];
            $arguments['amount'] = 'The price in gold for that one item, a whole number from 1 to ' . $policy['max_price'] . '.';
            $action['arguments'] = $arguments;
        }

        return $action;
    }

    /**
     * Returns the reply-field instructions, naming the effective cap only when it is not MAX_PRICE.
     *
     * @param array{max_price: int} $policy
     * @return array<string, string>
     */
    public static function fieldsForPolicy(array $policy): array
    {
        $fields = self::FIELDS;
        if ($policy['max_price'] !== self::MAX_PRICE) {
            $fields[self::GOLD_FIELD] = 'When action is offer_sale: the price in gold for that one item, a whole number from 1 to '
                . $policy['max_price'] . '; otherwise omit it.';
        }

        return $fields;
    }
}
