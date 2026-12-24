<?php

/**
 * Give item: the answering NPC hands one carried stack to the player or one nearby NPC.
 *
 * The recipient rows reuse the give_gold_recipients schema under give_item_recipients. The stacks
 * are the native transferable inventory, sent as give_item_stacks. Each stack is exactly
 * base_rid, name and a positive int32 count. Gold001 is never a stack. Both sidecars are held
 * outside the request body before plugins run and are not stored.
 *
 * This server does not move items, open a menu, or start a package. The game offers it with
 * integer give_item_to: 1 beside dialogue_actions: 1 on the original direct line. The model may
 * name one unique exposed recipient and one exact base FormID or one unique exact stack name.
 * An omitted amount gives one. A positive amount is clamped to that frozen count. The published
 * dialogue.action carries result.give_item_to as exactly recipient_rid, base_rid and the clamped
 * amount. The native peer rechecks the captured giver, recipient, form and count. A marked receipt
 * uses item_transferred only after the transfer is observed. The existing common fail and unknown
 * codes are not retried or compensated. Accept Gift and GiveGoldTo are not this action.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\CharacterManager\InventoryObservation;

final class GiveItemToAction
{
    /** The action name, the request flag, and the dialogue.action field. */
    public const ACTION = 'give_item_to';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'GiveItemTo';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'give_item_to';

    /** Native giver-relative recipient snapshot. Same four fields as give_gold_recipients. */
    public const RECIPIENTS = 'give_item_recipients';

    /** Native transferable stacks, held outside stored dialogue. */
    public const STACKS = 'give_item_stacks';

    /** The dialogue.action object. It names the frozen recipient, the base form, and the clamped amount. */
    public const RESULT_FIELD = 'give_item_to';

    /** Single-step reply field for the recipient. Two-step mode fills it from target. */
    public const TARGET_FIELD = 'action_target';

    /** Single-step reply field for the stack. Two-step mode fills it from item. */
    public const ITEM_FIELD = 'action_item';

    /** The amount field. Omitted, empty, or zero means one. A positive value is clamped to the stack. */
    public const AMOUNT_FIELD = 'amount';

    /** Largest count Skyrim stores as a signed 32-bit integer. */
    public const MAX_AMOUNT = GiveGoldToAction::MAX_AMOUNT;

    /** Most stacks one line may freeze. A longer list offers nothing. */
    public const MAX_STACKS = InventoryObservation::MAX_ITEMS;

    /** The item clause on a single-step line that offers the action. */
    public const ITEM_ONLY = 'When action is give_item_to, one exact offered base FormID, as 0x and eight '
        . 'hexadecimal digits or eight hexadecimal digits, or one unique exact offered item name. Never gold. Otherwise omit it.';

    /** The amount clause on a single-step line that offers the action. */
    public const AMOUNT_ONLY = 'When action is give_item_to, omit this to give one, or one positive whole number of that item, '
        . 'as digits only, not above the stack you are carrying. Otherwise omit it.';

    /**
     * Reason codes the native peer may store for this action.
     * item_transferred belongs with applied, and only after the transfer is observed.
     * The other codes are the existing common fail and unknown codes.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = [
        'item_transferred',
        'binding_mismatch',
        'item_absent',
        'actors_unavailable',
        'actor_not_eligible',
        'helper_unavailable',
        'superseded',
        'cancelled',
        'expired',
        'out_of_reach',
        'not_observed',
        'unobservable',
    ];

    /** Shown while this line froze at least one recipient and one transferable stack. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Give one carried item to the player or one nearby person.',
            'description' => 'Gives one item you are already carrying to the player or one nearby person. '
                . 'Name that person in the target, using the exact offered name, or player for the player. '
                . 'Name the item by its exact offered base FormID or its unique exact name. Never choose gold. '
                . 'Omit amount to give one, or put a positive whole number in amount. '
                . 'The game gives no more than the stack it already counted.',
            'arguments' => [
                'target' => 'The exact name of one offered recipient, or player for the player. Never a FormID that was not exposed.',
                'item' => 'One exact offered base FormID, as 0x and eight hexadecimal digits or eight hexadecimal digits, or one unique exact offered item name. Never gold.',
                'amount' => 'Omit it or use 0 to give one. Otherwise a positive whole number not above that stack.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
                'item' => self::ITEM_FIELD,
                'amount' => self::AMOUNT_FIELD,
            ],
        ],
    ];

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
     * Binds the original direct player line the same way a dialogue.action does.
     *
     * The recipient list and the stacks are frozen separately.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the player and the nearby NPCs this line may hand an item to.
     *
     * The rows are the give_gold_recipients schema under give_item_recipients. The giver, a creature,
     * a body, a repeated runtime id, and an actor with no distance are left out.
     *
     * @param array<string, mixed> $input
     * @return list<array{rid: string, name: string, dead: false}>
     */
    public static function candidates(array $input, string $ownerRid): array
    {
        $rows = $input[self::RECIPIENTS] ?? null;

        return GiveGoldToAction::candidates([GiveGoldToAction::RECIPIENTS => $rows], $ownerRid);
    }

    /**
     * Returns the unique transferable stacks this line froze.
     *
     * A row is kept only when it is exactly base_rid, name and a positive int32 count. Gold001,
     * a runtime form, a repeated base, and a name that is not already exact are left out. A list
     * that is not a list, or that is longer than the inventory bound, offers nothing.
     *
     * @param array<string, mixed> $input
     * @return list<array{base_rid: string, name: string, count: int}>
     */
    public static function stacks(array $input): array
    {
        $rows = $input[self::STACKS] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_STACKS) {
            return [];
        }
        $seen = [];
        foreach ($rows as $row) {
            $stack = self::typedStack($row);
            if ($stack === null) {
                continue;
            }
            $current = $seen[$stack['base_rid']] ?? null;
            if ($current === null) {
                $seen[$stack['base_rid']] = ['stack' => $stack, 'ambiguous' => false];
                continue;
            }
            $seen[$stack['base_rid']]['ambiguous'] = true;
        }
        $offered = [];
        foreach ($seen as $entry) {
            if ($entry['ambiguous'] === false) {
                $offered[] = $entry['stack'];
            }
        }

        return $offered;
    }

    /**
     * Reads one positive int32 amount, or null when the value is not that amount.
     *
     * A float, a sign, a leading zero, and a value above 2147483647 are not an amount.
     */
    public static function amountIn(mixed $value): ?int
    {
        return GiveGoldToAction::amountIn($value);
    }

    /**
     * Caps a valid request to the frozen stack.
     *
     * Zero stock and an invalid request publish nothing.
     */
    public static function clamp(int $requested, int $stock): ?int
    {
        return GiveGoldToAction::clamp($requested, $stock);
    }

    /**
     * Returns the one frozen recipient the text names, or null.
     *
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @return array{rid: string, name: string, dead: false}|null
     */
    public static function matchRecipient(string $target, array $recipients): ?array
    {
        return GiveGoldToAction::match($target, $recipients);
    }

    /**
     * Returns the one frozen stack the text names, or null.
     *
     * An exact base FormID wins. Gold001 never matches. Anything else must be one unique exact name.
     *
     * @param list<array{base_rid: string, name: string, count: int}> $stacks
     * @return array{base_rid: string, name: string, count: int}|null
     */
    public static function matchStack(string $item, array $stacks): ?array
    {
        $token = trim($item);
        if ($token === '') {
            return null;
        }
        $rid = ConsumeAction::baseRidIn($token);
        if ($rid !== null) {
            if ($rid === GiveGoldToAction::GOLD_FORM) {
                return null;
            }
            $hits = array_values(array_filter(
                $stacks,
                static fn (array $stack): bool => $stack['base_rid'] === $rid
            ));

            return count($hits) === 1 ? $hits[0] : null;
        }
        $name = self::cleanName($token);
        if ($name === null) {
            return null;
        }
        $hits = array_values(array_filter(
            $stacks,
            static fn (array $stack): bool => $stack['name'] === $name
        ));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Tells whether the reply used a field this action does not take, or missed its target or item.
     *
     * Target and item are required, and only one spelling of each. Amount may be omitted.
     * Zero and an empty amount mean one and are not a rejection. A float or an overflow is.
     *
     * @param array<string, mixed> $reply
     */
    public static function hasRejectedArgument(array $reply): bool
    {
        if (self::filled($reply, 'mode')) {
            return true;
        }
        if (self::filled($reply, self::TARGET_FIELD) === self::filled($reply, 'target')) {
            return true;
        }
        if (self::filled($reply, self::ITEM_FIELD) === self::filled($reply, 'item')) {
            return true;
        }
        if (!array_key_exists(self::AMOUNT_FIELD, $reply) || self::isDefaultAmount($reply[self::AMOUNT_FIELD])) {
            return false;
        }

        return self::amountIn($reply[self::AMOUNT_FIELD]) === null;
    }

    /**
     * Resolves one reply against the frozen recipients and stacks.
     *
     * An omitted amount is one. A larger request is clamped to the frozen count. Nothing is published
     * for a miss, gold, or an amount the stack cannot support.
     *
     * @param array<string, mixed> $reply
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @param list<array{base_rid: string, name: string, count: int}> $stacks
     * @return array{recipient_rid: string, base_rid: string, amount: int}|null
     */
    public static function selection(array $reply, array $recipients, array $stacks): ?array
    {
        if (self::hasRejectedArgument($reply)) {
            return null;
        }
        $target = self::filled($reply, self::TARGET_FIELD) ? $reply[self::TARGET_FIELD] : ($reply['target'] ?? null);
        $item = self::filled($reply, self::ITEM_FIELD) ? $reply[self::ITEM_FIELD] : ($reply['item'] ?? null);
        if (!is_string($target) || !is_string($item)) {
            return null;
        }
        $recipient = self::matchRecipient($target, $recipients);
        $stack = self::matchStack($item, $stacks);
        $requested = self::requestedAmount($reply);
        if ($recipient === null || $stack === null || $requested === null || $stack['base_rid'] === GiveGoldToAction::GOLD_FORM) {
            return null;
        }
        $amount = self::clamp($requested, $stack['count']);
        if ($amount === null) {
            return null;
        }

        return [
            'recipient_rid' => $recipient['rid'],
            'base_rid' => $stack['base_rid'],
            'amount' => $amount,
        ];
    }

    /**
     * Builds the dialogue.action object from a selection the frozen line accepted.
     *
     * @param array{recipient_rid: string, base_rid: string, amount: int} $selection
     * @return array{give_item_to: array{recipient_rid: string, base_rid: string, amount: int}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => [
            'recipient_rid' => $selection['recipient_rid'],
            'base_rid' => $selection['base_rid'],
            'amount' => $selection['amount'],
        ]];
    }

    /**
     * Clears a single-step choice that is not one frozen recipient, one frozen stack, and one clamped amount.
     *
     * The spoken words stay. A reply that did not choose this action is left as it is.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @param list<array{base_rid: string, name: string, count: int}> $stacks
     * @return array<string, mixed>
     */
    public static function suppressReply(array $reply, array $model, bool $offered, array $recipients, array $stacks): array
    {
        if (!$offered || ($reply['action'] ?? null) !== self::ACTION) {
            return $reply;
        }
        $chosen = self::selection($model, $recipients, $stacks);
        $kept = self::selection($reply, $recipients, $stacks);
        if (($model['action'] ?? null) !== self::ACTION || $chosen === null || $chosen !== $kept) {
            $reply['action'] = '';
        }

        return $reply;
    }

    /**
     * Writes the frozen recipients and stacks into the row the second call sees.
     *
     * @param array<string, array<string, mixed>> $rows
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @param list<array{base_rid: string, name: string, count: int}> $stacks
     * @return array<string, array<string, mixed>>
     */
    public static function withOfferedChoices(array $rows, array $recipients, array $stacks): array
    {
        if ($recipients === [] || $stacks === [] || !isset($rows[self::ACTION])) {
            return $rows;
        }
        $row = $rows[self::ACTION];
        $choices = self::choiceJson($recipients, $stacks);
        $description = rtrim((string) ($row['description'] ?? ''));
        $row['description'] = $description . ' Accepted choices: ' . $choices . '.';
        $arguments = is_array($row['arguments'] ?? null) ? $row['arguments'] : [];
        $arguments['target'] = 'One exact offered recipient name, or player for the player. Never a FormID that was not exposed.';
        $arguments['item'] = 'One exact base_rid from the accepted stacks, as 0x and eight hexadecimal digits or eight hexadecimal digits, or one unique exact name. Never gold.';
        $arguments['amount'] = '0 gives one. Otherwise a positive whole number not above that stack\'s count.';
        $row['arguments'] = $arguments;
        $rows[self::ACTION] = $row;

        return $rows;
    }

    /**
     * Renders the private selection for the single-step provider call.
     *
     * The stacks are the exact frozen rows. Recipient runtime ids are not included.
     *
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @param list<array{base_rid: string, name: string, count: int}> $stacks
     */
    public static function providerChoices(array $recipients, array $stacks): string
    {
        return '<give_item_to_choices>'
            . self::choiceJson($recipients, $stacks)
            . '</give_item_to_choices>';
    }

    /**
     * Returns one exact stack, or null when the row is not one.
     *
     * @return array{base_rid: string, name: string, count: int}|null
     */
    private static function typedStack(mixed $row): ?array
    {
        if (!is_array($row)) {
            return null;
        }
        $keys = array_keys($row);
        sort($keys);
        if ($keys !== ['base_rid', 'count', 'name']) {
            return null;
        }
        $rid = ConsumeAction::baseRidIn(is_string($row['base_rid']) ? $row['base_rid'] : null);
        $name = self::cleanName($row['name']);
        $count = $row['count'];
        if ($rid === null || $row['base_rid'] !== $rid || $rid === GiveGoldToAction::GOLD_FORM
            || str_starts_with($rid, 'FF') || $rid === '00000000'
            || $name === null || $name !== $row['name']
            || !is_int($count) || $count < 1 || $count > self::MAX_AMOUNT) {
            return null;
        }

        return ['base_rid' => $rid, 'name' => $name, 'count' => $count];
    }

    /**
     * Returns the amount to clamp. An omitted, empty, or zero amount is one.
     *
     * @param array<string, mixed> $reply
     */
    private static function requestedAmount(array $reply): ?int
    {
        if (!array_key_exists(self::AMOUNT_FIELD, $reply) || self::isDefaultAmount($reply[self::AMOUNT_FIELD])) {
            return 1;
        }

        return self::amountIn($reply[self::AMOUNT_FIELD]);
    }

    /**
     * Tells whether an amount means "give one".
     */
    private static function isDefaultAmount(mixed $amount): bool
    {
        return $amount === null || $amount === '' || $amount === 0 || $amount === 0.0 || $amount === '0';
    }

    /**
     * Returns a trimmed name, or null when it is empty or not usable text.
     */
    private static function cleanName(mixed $name): ?string
    {
        if (!is_string($name)) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '' || strlen($clean) > 160 || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $clean) !== 0) {
            return null;
        }

        return $clean;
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
     * Renders the exact frozen choices as one JSON object.
     *
     * @param list<array{rid: string, name: string, dead: false}> $recipients
     * @param list<array{base_rid: string, name: string, count: int}> $stacks
     */
    private static function choiceJson(array $recipients, array $stacks): string
    {
        $choices = [
            'recipients' => array_map(
                static fn (array $recipient): array => ['name' => $recipient['name']],
                $recipients
            ),
            'stacks' => array_map(
                static fn (array $stack): array => [
                    'base_rid' => $stack['base_rid'],
                    'name' => $stack['name'],
                    'count' => $stack['count'],
                ],
                $stacks
            ),
        ];

        return json_encode($choices, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
    }
}
