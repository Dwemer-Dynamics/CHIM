<?php

/**
 * Checks the inventory the game read for the NPC a player line is spoken to, and returns it in its canonical form.
 *
 * The DLL reads the listener's inventory once when it sends the player's
 * line (dialogue.request listener_inventory) and sends a reduced copy: the
 * owner's rid, at most 64 items with their name, count and equipped flag,
 * the gold when it is known, and whether anything was left out. Newer DLLs
 * may add to an item its base form (base_rid) and the plugin that owns it
 * (base_plugin), as far as the size limit allows; that identity is optional,
 * is not yet checked against the load order, and is dropped on its own
 * when it is not a valid pair. The copy is what the NPC knew at that moment
 * for that one prompt; NpcGameState stores its names, counts and equipped flags
 * as the NPC's last known inventory. It moves nothing.
 * equip_gear may name one base form this copy still carries after the plugin
 * fence. consume may name one food, drink, or potion the same copy still marks
 * with consume_kind. The game equips or consumes that form; this snapshot does
 * not create an item.
 */
declare(strict_types=1);

namespace Chim\Managers\CharacterManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\CrosshairDescription;
use InvalidArgumentException;
use JsonException;

final class InventoryObservation
{
    // The most items one snapshot may list.
    public const MAX_ITEMS = 64;

    // The longest item name, in UTF-8 bytes after trimming.
    public const MAX_NAME_BYTES = 160;

    // The largest canonical snapshot, in bytes of compact JSON with unescaped Unicode.
    public const MAX_JSON_BYTES = 16384;

    // The largest item count or gold amount: the game keeps both as 32-bit signed integers.
    public const MAX_AMOUNT = 2147483647;

    // The largest wear_slots value: the game's 32 biped slots, one bit each.
    private const MAX_WEAR_SLOTS = 0xFFFFFFFF;

    // The flags every size of a canonical snapshot is measured with.
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    /**
     * Returns the snapshot checked and canonical: owner_rid, items (name, count, equipped), gold and truncated.
     *
     * Every field is required; gold may be null only when truncated is true,
     * because then the gold may have been among the stacks left out. Names
     * are trimmed and must hold no control characters. Unknown keys are left
     * out of the result, so they are never stored.
     *
     * The size limit is checked on the items without their identity first,
     * exactly as before identity existed. Only then does each item, in list
     * order, keep a valid base_rid and base_plugin pair while the snapshot
     * still fits; an invalid or unaffordable pair is left out and never
     * refuses the snapshot. consume_kind is kept only beside a kept pair,
     * and only when it is food, drink, or potion. Any other kind is left out.
     * wear_slots, the body slots a piece of clothing or armor covers, is kept
     * only beside a kept pair and only as a 32-bit mask with at least one bit.
     * item_kind (book or note) is kept last, with the bytes still left, on any
     * item; it is plain item data for the prompt, not part of the identity.
     *
     * @param string $field The request field that holds the snapshot, for error messages.
     * @return array{owner_rid: string, items: list<array{name: string, count: int, equipped: bool, base_rid?: string, base_plugin?: string, consume_kind?: string, wear_slots?: int, item_kind?: string}>, gold: int|null, truncated: bool}
     * @throws InvalidArgumentException When the snapshot is not an object, a field is missing or invalid, or it is too large.
     */
    public static function canonical(mixed $inventory, string $field): array
    {
        if (!is_array($inventory) || ($inventory !== [] && array_is_list($inventory))) {
            throw new InvalidArgumentException("The {$field} field must be an object.");
        }
        $owner = RuntimeId::tryParse($inventory['owner_rid'] ?? null);
        if ($owner === null) {
            throw new InvalidArgumentException("The {$field}.owner_rid field must be a FormID.");
        }
        $items = $inventory['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) > self::MAX_ITEMS) {
            throw new InvalidArgumentException("The {$field}.items field must be a list of at most " . self::MAX_ITEMS . ' items.');
        }
        if (!is_bool($inventory['truncated'] ?? null)) {
            throw new InvalidArgumentException("The {$field}.truncated field must be true or false.");
        }
        if (!array_key_exists('gold', $inventory) || ($inventory['gold'] !== null && !self::isAmount($inventory['gold'], 0))) {
            throw new InvalidArgumentException("The {$field}.gold field must be a non-negative integer, or null when unknown.");
        }
        if ($inventory['gold'] === null && $inventory['truncated'] !== true) {
            throw new InvalidArgumentException("The {$field}.gold field may be null only when truncated is true.");
        }

        $canonical = ['owner_rid' => $owner->value, 'items' => [], 'gold' => $inventory['gold'], 'truncated' => $inventory['truncated']];
        foreach ($items as $index => $item) {
            $canonical['items'][] = self::item($item, "{$field}.items[{$index}]");
        }
        try {
            $bytes = strlen(json_encode($canonical, self::JSON_FLAGS));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("The {$field} field cannot be written as JSON.", 0, $exception);
        }
        if ($bytes > self::MAX_JSON_BYTES) {
            throw new InvalidArgumentException("The {$field} field is larger than " . self::MAX_JSON_BYTES . ' bytes.');
        }

        // The legacy snapshot fits; identity only uses the bytes it leaves.
        foreach ($items as $index => $item) {
            $identity = self::identity($item);
            if ($identity === null) {
                continue;
            }
            $plain = $canonical['items'][$index];
            $identified = $plain + $identity;
            $extraBytes = strlen(json_encode($identified, self::JSON_FLAGS)) - strlen(json_encode($plain, self::JSON_FLAGS));
            if ($bytes + $extraBytes > self::MAX_JSON_BYTES) {
                continue;
            }
            $bytes += $extraBytes;
            $canonical['items'][$index] = $identified;
        }

        // Optional Consume hints use only the bytes left after the existing identities.
        foreach ($items as $index => $item) {
            $identified = $canonical['items'][$index];
            $kind = self::consumeKind($item);
            if ($kind === null || !isset($identified['base_rid'])) {
                continue;
            }
            $marked = $identified + ['consume_kind' => $kind];
            $extraBytes = strlen(json_encode($marked, self::JSON_FLAGS)) - strlen(json_encode($identified, self::JSON_FLAGS));
            if ($bytes + $extraBytes <= self::MAX_JSON_BYTES) {
                $bytes += $extraBytes;
                $canonical['items'][$index] = $marked;
            }
        }

        // The body slots of clothing and armor, for equip_gear only, use the bytes left after that.
        foreach ($items as $index => $item) {
            $current = $canonical['items'][$index];
            $slots = is_array($item) ? ($item['wear_slots'] ?? null) : null;
            if (!is_int($slots) || $slots < 1 || $slots > self::MAX_WEAR_SLOTS || !isset($current['base_rid'])) {
                continue;
            }
            $marked = $current + ['wear_slots' => $slots];
            $extraBytes = strlen(json_encode($marked, self::JSON_FLAGS)) - strlen(json_encode($current, self::JSON_FLAGS));
            if ($bytes + $extraBytes <= self::MAX_JSON_BYTES) {
                $bytes += $extraBytes;
                $canonical['items'][$index] = $marked;
            }
        }

        // An optional book or note kind, for the prompt, uses only the bytes still left. Unlike the identity
        // fields it is plain item data: it is stored and rendered with the item.
        foreach ($items as $index => $item) {
            $kind = self::itemKind($item);
            if ($kind === null) {
                continue;
            }
            $current = $canonical['items'][$index];
            $marked = $current + ['item_kind' => $kind];
            $extraBytes = strlen(json_encode($marked, self::JSON_FLAGS)) - strlen(json_encode($current, self::JSON_FLAGS));
            if ($bytes + $extraBytes <= self::MAX_JSON_BYTES) {
                $bytes += $extraBytes;
                $canonical['items'][$index] = $marked;
            }
        }

        return $canonical;
    }

    /**
     * Returns the canonical rid of the NPC whose inventory a line may carry, or null when the line may carry none.
     *
     * Only a line the player speaks to another actor carries the listener's
     * inventory. Both rids are compared in their canonical RuntimeId form.
     */
    public static function owner(?string $speakerRid, ?string $listenerRid): ?string
    {
        $speaker = RuntimeId::tryParse($speakerRid);
        $listener = RuntimeId::tryParse($listenerRid);
        if ($speaker === null || !$speaker->isPlayer() || $listener === null || $listener->isPlayer()) {
            return null;
        }

        return $listener->value;
    }

    /**
     * Returns the snapshot to keep once plugins have changed the request, or null when it must be dropped.
     *
     * A snapshot is kept only when the game sent one, the line still goes
     * from the player to the same NPC, and the snapshot still names that NPC.
     * A snapshot is never given to another NPC: one a plugin added, or
     * moved to another owner, is dropped instead.
     *
     * The legacy fields stay as the plugin left them. An item keeps its
     * base_rid, base_plugin and consume_kind only when it is exactly the item
     * the game sent at the same position; an item a plugin added, edited
     * or moved loses them, because the game never read that identity for it.
     * wear_slots stays while name, count, equipped and the slots are the sent
     * ones, also on a worn item whose identity EquipGearAction already removed.
     *
     * @param array<string, mixed>|null $sent The canonical snapshot of the request as the game sent it.
     * @param string|null $ownerBefore owner() of the request as the game sent it.
     * @param array<string, mixed>|null $changed The canonical snapshot of the changed request.
     * @param string|null $ownerAfter owner() of the changed request.
     * @return array<string, mixed>|null
     */
    public static function afterPlugins(?array $sent, ?string $ownerBefore, ?array $changed, ?string $ownerAfter): ?array
    {
        if ($sent === null || $changed === null || $ownerBefore === null || $ownerAfter !== $ownerBefore) {
            return null;
        }

        if (($changed['owner_rid'] ?? null) !== $ownerBefore) {
            return null;
        }
        foreach ($changed['items'] as $index => $item) {
            if (($sent['items'][$index] ?? null) !== $item) {
                unset(
                    $changed['items'][$index]['base_rid'],
                    $changed['items'][$index]['base_plugin'],
                    $changed['items'][$index]['consume_kind']
                );
                foreach (['name', 'count', 'equipped', 'wear_slots'] as $field) {
                    if (($sent['items'][$index][$field] ?? null) !== ($item[$field] ?? null)) {
                        unset($changed['items'][$index]['wear_slots']);
                    }
                }
            }
        }

        return $changed;
    }

    /**
     * Returns one item checked and canonical, keeping only its name, count and equipped flag.
     *
     * @return array{name: string, count: int, equipped: bool}
     * @throws InvalidArgumentException When the item is not an object or a field is invalid.
     */
    private static function item(mixed $item, string $field): array
    {
        if (!is_array($item) || ($item !== [] && array_is_list($item))) {
            throw new InvalidArgumentException("The {$field} field must be an object.");
        }
        $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
        // preg_match() returns false for invalid UTF-8, which is refused like a control character.
        if ($name === '' || strlen($name) > self::MAX_NAME_BYTES || preg_match('/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', $name) !== 0) {
            throw new InvalidArgumentException("The {$field}.name field must be a non-empty UTF-8 text of at most "
                . self::MAX_NAME_BYTES . ' bytes without control characters.');
        }
        if (!self::isAmount($item['count'] ?? null, 1)) {
            throw new InvalidArgumentException("The {$field}.count field must be a positive integer.");
        }
        if (!is_bool($item['equipped'] ?? null)) {
            throw new InvalidArgumentException("The {$field}.equipped field must be true or false.");
        }

        return ['name' => $name, 'count' => $item['count'], 'equipped' => $item['equipped']];
    }

    /**
     * Returns an item's base form and owning plugin in canonical form, or null when they are not a valid pair.
     *
     * Both fields must be present and valid. A zero FormID or one created
     * while the game runs (FF) names no form a plugin owns, so it is refused.
     * The plugin follows the owner rules of the crosshair target's base_plugin.
     * Nothing is ever guessed from the item's name.
     *
     * @return array{base_rid: string, base_plugin: string}|null
     */
    private static function identity(mixed $item): ?array
    {
        if (!is_array($item)) {
            return null;
        }
        $base = RuntimeId::tryParse($item['base_rid'] ?? null);
        $plugin = CrosshairDescription::canonicalPlugin($item['base_plugin'] ?? null);
        if ($base === null || $base->value === '00000000' || $base->isRuntime() || $plugin === null) {
            return null;
        }

        return ['base_rid' => $base->value, 'base_plugin' => $plugin];
    }

    /**
     * Returns food, drink, or potion when the item says so, or null for every other value.
     *
     * Poison, quest items, gear, and a missing kind stay null. The snapshot is
     * still accepted. Nothing is guessed from the item's name.
     */
    private static function consumeKind(mixed $item): ?string
    {
        if (!is_array($item)) {
            return null;
        }
        $kind = $item['consume_kind'] ?? null;

        return is_string($kind) && in_array($kind, ['food', 'drink', 'potion'], true) ? $kind : null;
    }

    /**
     * Returns book or note when the item says so, or null for every other value. The snapshot is still accepted.
     */
    private static function itemKind(mixed $item): ?string
    {
        if (!is_array($item)) {
            return null;
        }
        $kind = $item['item_kind'] ?? null;

        return is_string($kind) && in_array($kind, ['book', 'note'], true) ? $kind : null;
    }

    /**
     * Tells whether a value is an integer from $minimum to MAX_AMOUNT; floats are refused.
     */
    private static function isAmount(mixed $value, int $minimum): bool
    {
        return is_int($value) && $value >= $minimum && $value <= self::MAX_AMOUNT;
    }
}
