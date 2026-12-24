<?php

/**
 * Set pace: the answering NPC walks faster or slower while it follows on a CHIM order.
 *
 * The game sends integer set_pace: 1 beside dialogue_actions: 1 on the original direct line only while the NPC
 * holds a Follow or Follow Actor order in its own order-quest slot, with set_pace_options: the paces it may
 * switch to now (never the current one). Each is one of walk, jog, run or default (the package's own speed).
 * The options are frozen for that line and offered as a closed choice (ActionChoices). The published
 * dialogue.action carries result.set_pace as exactly {pace}, marked for an action receipt. The game changes
 * the preferred speed of that slot's own follow package only, never a shared or vanilla package, and puts it
 * back when the order ends or the game loads. Rechat, a stale line, a cancel and an ambient turn publish nothing.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class SetPaceAction
{
    /** The action name, the request flag and the dialogue.action field. */
    public const ACTION = 'set_pace';

    /** Donor command names. */
    public const DONOR_NAMES = ['IncreaseWalkSpeed', 'DecreaseWalkSpeed'];

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'set_pace';

    /** The paces the game says this NPC may switch to now. */
    public const OPTIONS = 'set_pace_options';

    /** The dialogue.action object. */
    public const RESULT_FIELD = 'set_pace';

    /** The resolver reply field for the chosen pace. */
    public const TARGET_FIELD = 'action_target';

    /** Every pace the game understands, in the order the choice shows them. */
    public const PACES = ['walk', 'jog', 'run', 'default'];

    /** Receipt reasons the game reports for this action. applied is pace_set only. */
    public const RECEIPT_REASONS = [
        'pace_set', 'no_follow_order', 'unchanged', 'actors_unavailable', 'binding_mismatch', 'superseded',
        'helper_unavailable', 'records_missing',
    ];

    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Walk faster or slower while you follow.',
            'description' => 'Change how fast you move while you follow the player or someone else on an order: '
                . 'walk, jog, run, or default for your usual pace. Use it only when the player asks you to speed up '
                . 'or slow down. Name the pace with one offered word.',
            'arguments' => [
                'target' => 'One offered pace word.',
            ],
            'fields' => [
                'target' => self::TARGET_FIELD,
            ],
        ],
    ];

    /** @return list<array<string, mixed>> */
    public static function actions(): array
    {
        return self::ACTIONS;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * The offered paces: known words only, each once, in PACES order. Anything else offers nothing.
     *
     * @param array<string, mixed> $input
     * @return list<string>
     */
    public static function candidates(array $input): array
    {
        $options = $input[self::OPTIONS] ?? null;
        if (!is_array($options) || !array_is_list($options) || $options === [] || count($options) > count(self::PACES)) {
            return [];
        }
        foreach ($options as $option) {
            if (!is_string($option) || !in_array($option, self::PACES, true)) {
                return [];
            }
        }
        if (count(array_unique($options)) !== count($options)) {
            return [];
        }

        return array_values(array_filter(self::PACES, static fn (string $pace): bool => in_array($pace, $options, true)));
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $paces
     * @return array<string, mixed>
     */
    public static function rowFor(array $row, array $paces): array
    {
        return ActionChoices::withChoices($row, $paces, 'paces');
    }

    /**
     * @param array<string, mixed> $reply
     * @param list<string> $paces
     * @return array{pace: string}|null
     */
    public static function selection(array $reply, array $paces): ?array
    {
        $pace = ActionChoices::pick($reply[self::TARGET_FIELD] ?? null, $paces);

        return $pace === null ? null : ['pace' => $pace];
    }

    /**
     * @param array{pace: string} $selection
     * @return array{set_pace: array{pace: string}}
     */
    public static function result(array $selection): array
    {
        return [self::RESULT_FIELD => ['pace' => $selection['pace']]];
    }

    /**
     * The ActionDefinitions receipt shape: this action, with exactly one result field.
     *
     * @param array<string, mixed> $fields
     */
    public static function coversReceipt(array $fields, string $action): bool
    {
        return $action === self::ACTION && self::isResult($fields);
    }

    /**
     * True when the fields are exactly one set_pace result naming one known pace.
     *
     * @param array<string, mixed> $fields
     */
    public static function isResult(array $fields): bool
    {
        $pace = $fields[self::RESULT_FIELD] ?? null;

        return count($fields) === 1 && is_array($pace) && array_keys($pace) === ['pace']
            && in_array($pace['pace'], self::PACES, true);
    }
}
