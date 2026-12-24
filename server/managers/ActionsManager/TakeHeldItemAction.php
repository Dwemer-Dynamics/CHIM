<?php

/**
 * Take held item: the answering NPC takes the object the player is holding in their hands.
 *
 * The donor plugin reported a grabbed world object (Z key, or a VR hand) and offered TakeHeldItem. Here the game
 * sends the integer flag take_held_item: 1 beside dialogue_actions: 1 on the original direct line, together with
 * held_item, exactly {rid, name}: the placed reference the player is holding and its display name. Both are held
 * outside the request body before plugins run and are not stored.
 *
 * While a line carries a held item the NPC is told what the player holds, actions are offered on that line, and the
 * prompt lists take_held_item. It takes no argument: the item is the one the game captured. The published
 * dialogue.action carries result.take_held_item as exactly {item_rid}. The game checks the captured NPC and reference
 * again, walks a distant NPC to the player, plays the take animation and moves the item into the NPC's inventory.
 * On a line that also offered action receipts the message is receipt-marked: the game reports applied
 * item_transferred once the item is in the NPC's inventory, or why it did not take it, so the saved cooldown, the
 * Ask first confirmation and plugin hooks apply. This server never moves an item. Accept Gift and GiveItemTo are
 * not this action.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class TakeHeldItemAction
{
    /** The action name and the dialogue.action value the game reads. */
    public const ACTION = 'take_held_item';

    /** Donor command name in the previous CHIM plugin. */
    public const DONOR_NAME = 'TakeHeldItem';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'take_held_item';

    /** The request sidecar naming the held reference, held outside the request body before plugins run. */
    public const FIELD = 'held_item';

    /** The dialogue.action object. It names only the captured reference. */
    public const RESULT_FIELD = 'take_held_item';

    /** Longest item name kept, in bytes. */
    public const MAX_NAME_BYTES = 160;

    /** The prompt row. It has no arguments: the game already captured the item. */
    private const ROW = [
        'name' => self::ACTION,
        'summary' => 'Take the item the player is holding out in their hands.',
        'description' => 'Take the item the player is holding in their hands right now. Use it when the player offers or'
            . ' hands it to you, or asks you to take it, and you accept. You walk to the player if needed and take it.'
            . ' It takes no target, item or amount.',
        'arguments' => [],
    ];

    /**
     * Returns the action for the prompt.
     *
     * @return list<array<string, mixed>>
     */
    public static function actions(): array
    {
        return [self::ROW];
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
     * Returns the held reference this line exposed, or null when held_item is not exactly a valid {rid, name}.
     *
     * The rid is eight hexadecimal digits, upper case, and not 00000000 or the player. The name is one clean line.
     *
     * @param array<string, mixed> $input
     * @return array{rid: string, name: string}|null
     */
    public static function heldItem(array $input): ?array
    {
        $row = $input[self::FIELD] ?? null;
        if (!is_array($row) || array_is_list($row)) {
            return null;
        }
        $keys = array_keys($row);
        sort($keys);
        if ($keys !== ['name', 'rid']) {
            return null;
        }
        $rid = $row['rid'];
        if (!is_string($rid) || preg_match('/\A[0-9A-F]{8}\z/', $rid) !== 1 || $rid === '00000000' || $rid === '00000014') {
            return null;
        }
        $name = self::cleanName($row['name']);
        if ($name === null) {
            return null;
        }

        return ['rid' => $rid, 'name' => $name];
    }

    /**
     * Tells the NPC how to take the item, on a line that offers the action. The turn itself says what the player holds
     * (PlayerHeldObject).
     *
     * @param array{rid: string, name: string} $held
     */
    public static function hint(array $held): string
    {
        return 'If the player gives or offers you ' . $held['name'] . ', which the player is holding, or asks you to take it,'
            . ' and you accept, choose the action ' . self::ACTION . '.';
    }

    /**
     * Builds the dialogue.action fields.
     *
     * @param array{rid: string, name: string} $held
     * @return array{take_held_item: array{item_rid: string}}
     */
    public static function result(array $held): array
    {
        return [self::RESULT_FIELD => ['item_rid' => $held['rid']]];
    }

    /**
     * The ActionDefinitions receipt shape: this action, with exactly one {item_rid} result and nothing beside it.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        $taken = $fields[self::RESULT_FIELD] ?? null;

        return $action === self::ACTION && count($fields) === 1 && is_array($taken) && array_keys($taken) === ['item_rid']
            && is_string($taken['item_rid']) && preg_match('/\A[0-9A-F]{8}\z/', $taken['item_rid']) === 1;
    }

    /**
     * Returns one clean name line, or null when the value is not one.
     */
    private static function cleanName(mixed $name): ?string
    {
        if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')) {
            return null;
        }
        $clean = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($clean === '' || strlen($clean) > self::MAX_NAME_BYTES || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $clean) !== 0) {
            return null;
        }

        return $clean;
    }
}
