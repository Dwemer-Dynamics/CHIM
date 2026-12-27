<?php

/**
 * Consume: the answering NPC drinks or eats one food, drink, or potion it already carries.
 *
 * Donor name Consume at HerikaServer 2bdde717 data/core_action_seed.sql. The seed
 * dispatch is plugin_command with no follow-up. The donor prompt asks for an inventory
 * name, and native CHIM 3764eea9 Plugin/Commands.cpp 3791-4029 then searches the actor
 * inventory, rejects poison and anything that is not food or medicine, and calls
 * Actor::DrinkPotion once. A Drink idle, a poison application, and the player's
 * Interact consume or consume_world are other commands and are not this action.
 *
 * This server does not call the engine and does not send a stack pointer, a count,
 * or an engine command. The game offers it with integer consume: 1 beside
 * dialogue_actions: 1 on the original direct line. The model may name only one base
 * FormID that the fenced listener inventory still carries as food, drink, or a
 * potable potion, with one base_rid and one base_plugin. A repeated base, a missing
 * kind, a poison, a quest item, or a row a plugin changed is not offered.
 * The published dialogue.action names only that form and its plugin. The native peer resolves the current stack, keeps the
 * extra data DrinkPotion needs, and reports applied only after that one call and
 * one exact inventory decrement. Magnitude, duration, and resistance are not read
 * back. An unknown or partial result is not sent again.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Managers\ReferenceResolver\RuntimeId;
use Chim\Managers\WorldManager\CrosshairDescription;

final class ConsumeAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'consume';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'Consume';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'consume';

    /** The dialogue.action object. It names the offered form, never a stack or a count. */
    public const RESULT_FIELD = 'consume';

    /** Single-step reply field. Two-step mode fills the same field from item. */
    public const ITEM_FIELD = 'action_item';

    /** Kind values the fenced snapshot may keep. Anything else is left off the item. */
    public const KINDS = ['food', 'drink', 'potion'];

    /**
     * Potion results DrinkPotion can apply and this server never sees.
     * A native applied receipt uses the reason item_consumed for this set.
     *
     * @var list<string>
     */
    public const UNOBSERVED_EFFECTS = ['magnitude', 'duration', 'resistance'];

    /** The action_feedback code on the reply's closing line when the named item is not carried. */
    public const FEEDBACK = 'item_missing';

    /** The closing-line field beside FEEDBACK: the item name the game shows in its notice. */
    public const FEEDBACK_ITEM_FIELD = 'action_feedback_item';

    /** The longest missing item name kept. The game refuses a longer one. */
    public const MAX_MISSING_ITEM_BYTES = 40;

    /** A plain item name: letters, digits, spaces, apostrophes, hyphens and periods. */
    private const MISSING_ITEM_PATTERN = "/\\A[\\p{L}\\p{N}][\\p{L}\\p{N} '.\\-]*\\z/u";

    /** Ends the unfulfilled intent of a missing item, after "consume: <item>". */
    private const MISSING_INTENT_SUFFIX = ' (not carried)';

    /** The most carried items ActionResolver::agreedOrder() asks about. */
    private const MAX_AGREED = 8;

    /** The agreed-order id of a toast while seated: the game offers no toast, so the NPC drinks one carried drink. */
    public const TOAST_ORDER = 'consume_toast';

    /** The consume clause when this direct line offers a consumable form. */
    /** Two-step first call: it sees no base FormIDs, so it names the item; the second call maps the name. */
    public const TWO_STEP_ACTION_ITEM = 'consume: the exact item name from your inventory.';

    public const ACTION_ITEM_ONLY = 'When action is consume, one exact offered base FormID, as 0x and eight '
        . 'hexadecimal digits or eight hexadecimal digits. Otherwise omit it.';

    /**
     * Reason codes the native peer may store on a receipt for this action.
     * Outcomes stay applied, refused, cancelled, expired, failed or unknown.
     * item_consumed is stored with applied: the decrement and DrinkPotion
     * were seen, and magnitude, duration and resistance were not.
     * Unknown and partial results are not retried from here.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = [
        'item_consumed',
        'binding_mismatch',
        'actors_unavailable',
        'superseded',
        'unobservable',
        'item_absent',
        'ambiguous_stack',
        'quest_item',
        'stale_item',
        'poison_item',
        'item_not_consumable',
        'engine_refused',
        'not_observed',
        'helper_unavailable',
        'actor_lost',
    ];

    /** Shown in the prompt's action list only while this line offered a unique consumable form. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Eat or drink one food, drink, or potion you already carry.',
            'description' => 'Consumes one food, drink, or potion you already carry. '
                . 'Put its exact base FormID in action_item, as 0x and eight hexadecimal digits '
                . 'or eight hexadecimal digits, copied from the offered list. '
                . 'Leave the target empty. Do not send an item name, a count, a stack, or a command. '
                . 'The game uses that one item. It does not equip it and does not give it to anyone.',
            'arguments' => [
                'item' => 'The exact base FormID of one offered food, drink, or potion, as 0x and eight '
                    . 'hexadecimal digits or eight hexadecimal digits. Never an item name, a count, a stack, or a command.',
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
     * The origin keeps the request, its playthrough, and the answering listener.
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
     * Returns the unique food, drink, and potion forms the fenced inventory still carries.
     *
     * A form is kept only when its base_rid and base_plugin are already canonical and its
     * consume_kind is food, drink, or potion. A base that appears twice is ambiguous and
     * is left out, even when the names differ. Two different bases may share a name; the
     * model has to name the base, and a name never selects one of them. Count and the
     * equipped flag do not by themselves make one stack ambiguous.
     *
     * @param array<string, mixed>|null $inventory Canonical listener inventory after the plugin fence.
     * @return list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}>
     */
    public static function offeredForms(?array $inventory): array
    {
        $items = is_array($inventory['items'] ?? null) ? $inventory['items'] : [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['base_rid'] ?? null)) {
                continue;
            }
            $rid = $item['base_rid'];
            if (isset($seen[$rid])) {
                $seen[$rid]['ambiguous'] = true;
                continue;
            }
            $form = self::typedOffer($item);
            $seen[$rid] = ['form' => $form, 'ambiguous' => $form === null];
        }
        $offered = [];
        foreach ($seen as $entry) {
            if ($entry['ambiguous'] === false && is_array($entry['form'])) {
                $offered[] = $entry['form'];
            }
        }

        return $offered;
    }

    /**
     * Drops consume_kind from any row that is not one unique offered form.
     *
     * The kind is removed before a request plugin runs. A later edit cannot put
     * that kind back on a different row, because the fenced comparison then drops
     * the base identity as well.
     *
     * @param array<string, mixed> $inventory
     * @return array<string, mixed>
     */
    public static function freezeInventory(array $inventory): array
    {
        $unique = [];
        foreach (self::offeredForms($inventory) as $form) {
            $unique[$form['base_rid']] = $form;
        }
        foreach ($inventory['items'] as $index => $item) {
            $rid = is_array($item) ? ($item['base_rid'] ?? null) : null;
            $kept = is_string($rid) ? ($unique[$rid] ?? null) : null;
            if (!is_array($kept) || ($item['base_plugin'] ?? null) !== $kept['base_plugin']
                || ($item['consume_kind'] ?? null) !== $kept['consume_kind']
                || ($item['name'] ?? null) !== $kept['name']) {
                unset($inventory['items'][$index]['consume_kind']);
            }
        }

        return $inventory;
    }

    /**
     * Returns the item a two-step consume named when the NPC carries nothing like it, or null.
     *
     * Log 14862: a toast had drunk the Wine the player gave, the reply still said "consume Wine", and
     * the decision rightly offered only the carried Rabbit Haunch. The name is the first call's own
     * text: it is kept only as a short plain name (MISSING_ITEM_PATTERN, MAX_MISSING_ITEM_BYTES), never
     * a base FormID, and not when any offered form shares a word of three or more letters with it,
     * because then the NPC may carry it and the decision declined for another reason.
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     */
    public static function missingItem(mixed $named, array $forms): ?string
    {
        if (!is_string($named) || self::baseRidIn($named) !== null) {
            return null;
        }
        $name = trim(preg_replace('/\s+/u', ' ', $named) ?? '');
        if ($name === '' || strlen($name) > self::MAX_MISSING_ITEM_BYTES || preg_match(self::MISSING_ITEM_PATTERN, $name) !== 1) {
            return null;
        }
        $words = static fn (string $text): array => array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text, 'UTF-8')) ?: [],
            static fn (string $word): bool => mb_strlen($word, 'UTF-8') >= 3
        );
        $namedWords = $words($name);
        foreach ($forms as $form) {
            if (array_intersect($namedWords, $words((string) ($form['name'] ?? ''))) !== []) {
                return null;
            }
        }

        return $name;
    }

    /** The unfulfilled intent stored for a missing item, read back by missingIntentItem(). */
    public static function missingIntent(string $item): string
    {
        return self::ACTION . ': ' . $item . self::MISSING_INTENT_SUFFIX;
    }

    /** The item of an intent missingIntent() wrote, or null for any other intent. */
    public static function missingIntentItem(string $intent): ?string
    {
        $prefix = self::ACTION . ': ';
        if (!str_starts_with($intent, $prefix) || !str_ends_with($intent, self::MISSING_INTENT_SUFFIX)) {
            return null;
        }
        $item = substr($intent, strlen($prefix), -strlen(self::MISSING_INTENT_SUFFIX));

        return self::missingItem($item, []);
    }

    /**
     * Reads one exact base FormID from the model's item text, or null when it is not one.
     *
     * Accepts eight hex digits with an optional 0x prefix. The whole value is the identifier.
     * A name, a count, a stack pointer, or an engine command is not an identifier.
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
     * The same check is used for the single-step reply and the two-step answer.
     * Two offered forms that share a name do not match that name. A base that was
     * not offered does not match, including a second stack of a base that was left out.
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     * @return array{base_rid: string, base_plugin: string, consume_kind: string, name: string}|null
     */
    public static function match(mixed $recommendation, array $forms): ?array
    {
        $rid = self::baseRidIn($recommendation);
        if ($rid === null) {
            return null;
        }
        $hits = [];
        foreach ($forms as $form) {
            if (($form['base_rid'] ?? null) === $rid && is_string($form['base_plugin'] ?? null)
                && is_string($form['consume_kind'] ?? null) && in_array($form['consume_kind'], self::KINDS, true)
                && is_string($form['name'] ?? null) && $form['name'] !== '') {
                $hits[] = [
                    'base_rid' => $form['base_rid'],
                    'base_plugin' => $form['base_plugin'],
                    'consume_kind' => $form['consume_kind'],
                    'name' => $form['name'],
                ];
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Builds the dialogue.action object from a form the fenced inventory offered.
     *
     * @return array{consume: array{base_rid: string, base_plugin: string}}
     */
    public static function result(string $baseRid, string $basePlugin): array
    {
        return [self::RESULT_FIELD => [
            'base_rid' => $baseRid,
            'base_plugin' => $basePlugin,
        ]];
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
     * Clears a single-step consume choice that named a target, a name, or a form that was not offered.
     *
     * The spoken words stay. Book and sale replies are left as they are.
     *
     * @param array<string, mixed> $reply
     * @param array<string, mixed> $model
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     * @return array<string, mixed>
     */
    public static function suppressReply(array $reply, array $model, bool $offered, array $forms): array
    {
        if (!$offered || ($reply['action'] ?? null) !== self::ACTION) {
            return $reply;
        }
        $sameItem = ($model['action_item'] ?? null) === ($reply['action_item'] ?? null);
        if (($model['action'] ?? null) !== self::ACTION || !$sameItem
            || self::hasRejectedArgument($model) || self::hasRejectedArgument($reply)
            || self::match($model['action_item'] ?? null, $forms) === null) {
            $reply['action'] = '';
        }

        return $reply;
    }

    /**
     * Writes the exact accepted forms into the consume row the model is shown.
     *
     * Other actions, including equip and the sale, keep the rows they already had.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     * @return list<array<string, mixed>>
     */
    public static function withOfferedForms(array $rows, array $forms): array
    {
        if ($forms === []) {
            return $rows;
        }
        $list = self::choiceList($forms);
        foreach ($rows as $index => $row) {
            if (($row['name'] ?? null) !== self::ACTION) {
                continue;
            }
            // The accepted forms are written once, in the item argument, not again in the description.
            $arguments = is_array($row['arguments'] ?? null) ? $row['arguments'] : [];
            $arguments['item'] = 'One of these exact base FormIDs, as 0x and eight hexadecimal digits '
                . 'or eight hexadecimal digits: ' . $list . '. Never an item name, a count, a stack, or a command.';
            $row['arguments'] = $arguments;
            $rows[$index] = $row;
        }

        return $rows;
    }

    /**
     * Renders the private selection for the single-step provider call.
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     */
    public static function providerChoices(array $forms): string
    {
        return '<consume_choices>' . self::choiceList($forms) . '</consume_choices>';
    }

    /**
     * The orders ActionResolver::agreedOrder() may pick when the reply agreed to eat or drink in words only: one per
     * offered form whose name no other offered form shares, in inventory order, at most MAX_AGREED.
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     * @return array<string, string> Order id => the item's name.
     */
    public static function agreedOrders(array $forms, bool $seatedToast = false): array
    {
        $counts = array_count_values(array_map(static fn (array $form): string => mb_strtolower($form['name']), $forms));
        $orders = [];
        foreach ($forms as $form) {
            if (count($orders) < self::MAX_AGREED && $counts[mb_strtolower($form['name'])] === 1) {
                $orders[self::ACTION . '_' . (count($orders) + 1)] = $form['name'];
            }
        }
        if ($seatedToast && self::toastDrink($forms, '') !== null) {
            $orders[self::TOAST_ORDER] = 'a toast';
        }

        return $orders;
    }

    /**
     * The ids of agreedOrders() that are drinks, whose weights agreedOrder() adds up for "let's drink".
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     * @return list<string>
     */
    public static function agreedDrinks(array $forms): array
    {
        $kinds = array_column($forms, 'consume_kind', 'name');

        return array_keys(array_filter(self::agreedOrders($forms), static fn (string $name): bool => ($kinds[$name] ?? null) === 'drink'));
    }

    /**
     * The reply fields of an agreed order from agreedOrders(): consume with the form's base id as action_item, or null
     * when the order is not one of them. dialogueActionFields() still checks the item with match().
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     * @return array{action: string, action_item: string}|null
     */
    public static function agreedReply(string $order, array $forms, string $text = ''): ?array
    {
        if ($order === self::TOAST_ORDER) {
            $drink = self::toastDrink($forms, $text);

            return $drink === null ? null : ['action' => self::ACTION, self::ITEM_FIELD => '0x' . $drink['base_rid']];
        }
        $name = self::agreedOrders($forms)[$order] ?? null;
        if ($name === null) {
            return null;
        }
        foreach ($forms as $form) {
            if ($form['name'] === $name) {
                return ['action' => self::ACTION, self::ITEM_FIELD => '0x' . $form['base_rid']];
            }
        }

        return null;
    }

    /**
     * The drink a toast becomes while the NPC is seated: the carried drink the text names (the longest name, so "Alto
     * Wine" wins over "Wine"), else the first one whose last word it says ("the mead"), else the first carried drink. Null when the NPC carries no drink.
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     * @return array{base_rid: string, base_plugin: string, consume_kind: string, name: string}|null
     */
    public static function toastDrink(array $forms, string $text): ?array
    {
        $drinks = array_values(array_filter($forms, static fn (array $form): bool => ($form['consume_kind'] ?? null) === 'drink'));
        $plain = static fn (string $value): string => ' ' . trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value))) . ' ';
        $said = $plain($text);
        $named = null;
        $kind = null;
        foreach ($drinks as $drink) {
            $name = trim($plain($drink['name']));
            if ($name !== '' && str_contains($said, ' ' . $name . ' ')
                && ($named === null || mb_strlen($drink['name']) > mb_strlen($named['name']))) {
                $named = $drink;
            }
            // "The mead" names Nord Mead by its last word.
            $last = $name === '' ? '' : (string) substr($name, (int) strrpos(' ' . $name, ' '));
            if ($kind === null && $last !== '' && str_contains($said, ' ' . trim($last) . ' ')) {
                $kind = $drink;
            }
        }

        return $named ?? $kind ?? ($drinks[0] ?? null);
    }

    /**
     * The item name of an action_item that names one offered form by its base id, or the value itself otherwise.
     * The history shows the name the NPC saw in its inventory, not the id the game was sent.
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     */
    public static function itemName(string $item, array $forms): string
    {
        return self::match($item, $forms)['name'] ?? $item;
    }

    /**
     * Returns one inventory row's consumable form, or null when the row is not one.
     *
     * @return array{base_rid: string, base_plugin: string, consume_kind: string, name: string}|null
     */
    private static function typedOffer(mixed $item): ?array
    {
        if (!is_array($item) || !is_string($item['name'] ?? null) || $item['name'] === '') {
            return null;
        }
        $rid = $item['base_rid'] ?? null;
        $plugin = $item['base_plugin'] ?? null;
        $kind = $item['consume_kind'] ?? null;
        $parsed = RuntimeId::tryParse(is_string($rid) ? $rid : null);
        $canonicalPlugin = CrosshairDescription::canonicalPlugin($plugin);
        if ($parsed === null || $parsed->value !== $rid || $parsed->isRuntime() || $parsed->value === '00000000'
            || !is_string($plugin) || $canonicalPlugin === null || $canonicalPlugin !== $plugin
            || !is_string($kind) || !in_array($kind, self::KINDS, true)) {
            return null;
        }

        return [
            'base_rid' => $parsed->value,
            'base_plugin' => $plugin,
            'consume_kind' => $kind,
            'name' => $item['name'],
        ];
    }

    /**
     * Renders the offered forms as one JSON list the model can copy a base id from.
     *
     * @param list<array{base_rid: string, base_plugin: string, consume_kind: string, name: string}> $forms
     */
    private static function choiceList(array $forms): string
    {
        $choices = array_map(static function (array $form): array {
            return [
                'base_id' => '0x' . $form['base_rid'],
                'name' => $form['name'],
                'consume_kind' => $form['consume_kind'],
            ];
        }, $forms);

        return json_encode($choices, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_UNICODE);
    }
}
