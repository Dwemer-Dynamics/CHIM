<?php

/**
 * Equip gear: the answering NPC equips one base form it already carries.
 *
 * Donor name EquipGear at HerikaServer 015c076e (debug/db_updates.php core_action
 * 20260901001 and functions/functions.php EquipItem). The donor requires an item,
 * leaves the target empty, and calls EquipItem on the answering NPC with prevent
 * removal true. This server does not create an item and does not call the engine.
 * The game offers it with integer equip_gear: 1 beside dialogue_actions: 1 on the
 * original direct line. The model may name only a base FormID that the fenced
 * listener inventory still carries as a typed base_rid and base_plugin pair.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\CrosshairDescription;

class EquipGearAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'equip_gear';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'EquipGear';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'equip_gear';

    /** The dialogue.action object. It names the base form, never a target or a new item. */
    public const RESULT_FIELD = 'equip_gear';

    /** Single-step reply field. Two-step mode fills the same field from item. */
    public const ITEM_FIELD = 'action_item';

    /** The result key with the other pieces of a set, after the first one. Left out for a single piece. */
    public const ALSO_FIELD = 'also';

    /** The most pieces one equip_gear may put on. The game refuses a longer list. */
    public const MAX_PIECES = 10;

    /** Two-step first call: it sees no base FormIDs, so it names the items; the second call maps the names. */
    public const TWO_STEP_ACTION_ITEM = 'equip_gear: the exact item name from your inventory, never one marked (equipped); '
        . 'for several pieces, such as getting dressed, all their names separated by commas.';

    public const ACTION_ITEM_ONLY = 'When action is equip_gear, one exact offered base FormID, as 0x and eight '
        . 'hexadecimal digits or eight hexadecimal digits. Otherwise omit it.';

    /** Shown in the prompt's action list only while this line offered a unique typed form. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Equip one piece of gear you already carry.',
            'description' => 'Equips one piece of gear or cloth you already carry. '
                . 'Put its exact base FormID in action_item, as 0x and eight hexadecimal digits '
                . 'or eight hexadecimal digits, copied from the offered list. '
                . 'Leave the target empty. Do not send an item name. '
                . 'The game equips it on you and does not take it out of your inventory.',
            'arguments' => [
                'item' => 'The exact base FormID of one offered item, as 0x and eight hexadecimal digits '
                    . 'or eight hexadecimal digits. Never an item name.',
            ],
            'fields' => ['item' => self::ITEM_FIELD],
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
     * The origin keeps the request, its playthrough (the load), and the answering listener.
     * The available forms are bound separately from the fenced inventory.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Returns the unique typed base forms the fenced inventory still carries.
     *
     * A form is kept only when base_rid is already the canonical eight uppercase
     * digits and base_plugin is already the registered wire identity. A repeated
     * base_rid or the wrong worn state disqualifies the form. Removal also requires wear_slots. A stack of identical copies is one form:
     * the game equips one of them. A row the game marked as food, drink or potion
     * (consume_kind) is not gear and is never offered. A name never becomes a form.
     * A piece of clothing or armor keeps the body slots the game sent (wear_slots), which is also how a game
     * says that it can put on several pieces for one action.
     *
     * @param array<string, mixed>|null $inventory Canonical listener inventory after the plugin fence.
     * @return list<array{base_rid: string, base_plugin: string, wear_slots?: int}>
     */
    public static function offeredForms(?array $inventory, bool $worn = false): array
    {
        $items = is_array($inventory['items'] ?? null) ? $inventory['items'] : [];
        $seen = [];
        foreach ($items as $item) {
            $form = self::typedForm($item);
            if ($form === null || isset($item['consume_kind'])) {
                continue;
            }
            $rid = $form['base_rid'];
            if (isset($seen[$rid])) {
                $seen[$rid]['ambiguous'] = true;
                continue;
            }
            $count = $item['count'] ?? null;
            if (is_int($item['wear_slots'] ?? null)) {
                $form['wear_slots'] = $item['wear_slots'];
            }
            $seen[$rid] = $form + ['ambiguous' => !is_int($count) || $count < 1 || ($item['equipped'] ?? null) !== $worn
                || ($worn && ($form['wear_slots'] ?? 0) < 1)];
        }
        $offered = [];
        foreach ($seen as $form) {
            if ($form['ambiguous'] === false) {
                unset($form['ambiguous']);
                $offered[] = $form;
            }
        }

        return $offered;
    }

    /** Freezes original ambiguity before a request plugin can remove or change a row. */
    public static function freezeInventory(array $inventory, bool $worn = false): array
    {
        $unique = array_column(self::offeredForms($inventory, $worn), 'base_plugin', 'base_rid');
        foreach ($inventory['items'] as $index => $item) {
            if (!isset($item['base_rid'], $unique[$item['base_rid']])) {
                unset($inventory['items'][$index]['base_rid'], $inventory['items'][$index]['base_plugin']);
            }
        }

        return $inventory;
    }

    /**
     * Reads one exact base FormID from the model's item text, or null when it is not one.
     *
     * Accepts eight hex digits with an optional 0x prefix. The whole value is the identifier.
     */
    public static function baseRidIn(mixed $recommendation): ?string
    {
        if (!is_string($recommendation) || preg_match('/\A(?:0x)?([0-9A-Fa-f]{8})\z/', trim($recommendation), $parts) !== 1) {
            return null;
        }

        return strtoupper($parts[1]);
    }

    /**
     * Returns the one offered form the recommendation names, or null.
     *
     * @param list<array{base_rid: string, base_plugin: string}> $forms
     * @return array{base_rid: string, base_plugin: string}|null
     */
    public static function match(mixed $recommendation, array $forms): ?array
    {
        $rid = self::baseRidIn($recommendation);
        if ($rid === null) {
            return null;
        }
        $hits = [];
        foreach ($forms as $form) {
            if (($form['base_rid'] ?? null) === $rid && is_string($form['base_plugin'] ?? null)) {
                $hits[] = ['base_rid' => $form['base_rid'], 'base_plugin' => $form['base_plugin']];
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Returns the offered pieces a comma separated list of base FormIDs names, in its order.
     *
     * One FormID works as match() does. More than one piece is kept only for clothing and armor whose body slots
     * the game sent, and a piece that shares a slot with an earlier one is left out, because putting it on would
     * take that one off. A FormID nothing offered is left out too. An older game sends no slots, so it gets the
     * first piece only. Anything in the list that is not a FormID drops the whole list.
     *
     * @param list<array{base_rid: string, base_plugin: string, wear_slots?: int}> $forms
     * @return list<array{base_rid: string, base_plugin: string}>
     */
    public static function matchSet(mixed $recommendation, array $forms): array
    {
        if (!is_string($recommendation)) {
            return [];
        }
        $slots = array_column($forms, 'wear_slots', 'base_rid');
        $pieces = [];
        $covered = 0;
        foreach (explode(',', $recommendation) as $part) {
            if (self::baseRidIn($part) === null) {
                return [];
            }
            $piece = self::match($part, $forms);
            if ($piece === null) {
                continue;
            }
            $mask = $slots[$piece['base_rid']] ?? 0;
            if ($pieces !== [] && ($covered === 0 || $mask === 0 || ($covered & $mask) !== 0)) {
                continue;
            }
            $pieces[] = $piece;
            $covered |= $mask;
            if (count($pieces) === self::MAX_PIECES) {
                break;
            }
        }

        return $pieces;
    }

    /**
     * Builds the dialogue.action object from forms the fenced inventory offered: the first piece, then the others.
     *
     * @param list<array{base_rid: string, base_plugin: string}> $also
     * @return array<string, array{base_rid: string, base_plugin: string, also?: list<array{base_rid: string, base_plugin: string}>}>
     */
    public static function result(string $baseRid, string $basePlugin, array $also = []): array
    {
        return [static::RESULT_FIELD => ['base_rid' => $baseRid, 'base_plugin' => $basePlugin]
            + ($also === [] ? [] : [self::ALSO_FIELD => $also])];
    }

    /**
     * Tells whether a reply filled a target, mode or amount this action does not take.
     *
     * An empty string and a zero amount leave the field unused. action_item is the form.
     *
     * @param array<string, mixed> $reply
     */
    public static function hasRejectedArgument(array $reply): bool
    {
        foreach (['mode', 'action_target', 'target'] as $field) {
            if (!array_key_exists($field, $reply)) {
                continue;
            }
            $value = $reply[$field];
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return true;
                }
                continue;
            }
            if ($value !== null) {
                return true;
            }
        }
        if (!array_key_exists('amount', $reply)) {
            return false;
        }
        $amount = $reply['amount'];

        return $amount !== null && $amount !== '' && $amount !== 0 && $amount !== 0.0 && $amount !== '0';
    }

    /**
     * Clears a single-step equip choice that named a target, a name, or a form that was not offered.
     *
     * The spoken words stay. Book and sale replies are left as they are.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @param list<array{base_rid: string, base_plugin: string}> $forms
     * @return array<string, mixed>
     */
    public static function suppressReply(array $reply, array $model, bool $offered, array $forms): array
    {
        if (!$offered || ($reply['action'] ?? null) !== static::ACTION) {
            return $reply;
        }
        $sameItem = ($model['action_item'] ?? null) === ($reply['action_item'] ?? null);
        if (($model['action'] ?? null) !== static::ACTION || !$sameItem
            || self::hasRejectedArgument($model) || self::hasRejectedArgument($reply)
            || self::matchSet($model['action_item'] ?? null, $forms) === []) {
            $reply['action'] = '';
        }

        return $reply;
    }

    /**
     * Writes the exact accepted forms into the equip row the model is shown.
     *
     * Other actions, including book controls and the sale, keep the rows they already had.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array{base_rid: string, base_plugin: string}> $forms
     * @param array<string, mixed>|null $inventory The fenced item names shown with their IDs.
     * @return list<array<string, mixed>>
     */
    public static function withOfferedForms(array $rows, array $forms, ?array $inventory = null): array
    {
        if ($forms === []) {
            return $rows;
        }
        $list = self::choiceList($forms, $inventory);
        foreach ($rows as $index => $row) {
            if (($row['name'] ?? null) !== static::ACTION) {
                continue;
            }
            // The accepted forms are written once, in the item argument, not again in the description.
            $arguments = is_array($row['arguments'] ?? null) ? $row['arguments'] : [];
            $arguments['item'] = 'One of these exact base FormIDs, as 0x and eight hexadecimal digits '
                . 'or eight hexadecimal digits: ' . $list . '. Never an item name.';
            if (array_column($forms, 'wear_slots') !== []) {
                $arguments['item'] .= ' For several pieces, write the FormID of every piece '
                    . 'of that outfit separated by commas, at most ' . self::MAX_PIECES . '.';
            }
            $row['arguments'] = $arguments;
            $rows[$index] = $row;
        }

        return $rows;
    }

    /** Renders the private selection for the single-step provider call. */
    public static function providerChoices(array $forms, ?array $inventory): string
    {
        return '<' . static::ACTION . '_choices>' . self::choiceList($forms, $inventory) . '</' . static::ACTION . '_choices>';
    }

    private static function choiceList(array $forms, ?array $inventory): string
    {
        $labels = [];
        foreach ($inventory['items'] ?? [] as $item) {
            if (is_string($item['base_rid'] ?? null) && is_string($item['name'] ?? null)) {
                $labels[$item['base_rid']] = $item['name'];
            }
        }
        $choices = array_map(static function (array $form) use ($labels): array {
            $rid = $form['base_rid'];

            return ['base_id' => '0x' . $rid, 'name' => $labels[$rid] ?? ''];
        }, $forms);
        return json_encode($choices, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Returns one inventory row's typed base form, or null when the row has none.
     *
     * @return array{base_rid: string, base_plugin: string}|null
     */
    private static function typedForm(mixed $item): ?array
    {
        if (!is_array($item)) {
            return null;
        }
        $rid = $item['base_rid'] ?? null;
        $plugin = $item['base_plugin'] ?? null;
        $parsed = RuntimeId::tryParse(is_string($rid) ? $rid : null);
        $canonicalPlugin = CrosshairDescription::canonicalPlugin($plugin);
        if ($parsed === null || $parsed->value !== $rid || $parsed->isRuntime() || $parsed->value === '00000000'
            || !is_string($plugin) || $canonicalPlugin === null || $canonicalPlugin !== $plugin) {
            return null;
        }

        return ['base_rid' => $parsed->value, 'base_plugin' => $plugin];
    }
}
