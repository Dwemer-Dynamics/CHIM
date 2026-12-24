<?php

/**
 * Accept gift: the answering NPC opens the donor gift menu.
 *
 * Donor name OpenInventory2, seed action Accept_Gift. The native peer sends
 * accept_gift: 1 on the original direct line and opens GiftMenu itself. This
 * server does not read distance or the native throttle, and it does not take an item.
 * Offered in either resolution mode. Rechat is excluded. The model names no
 * target, item or amount. The published dialogue.action carries
 * result.accept_gift true and no closing message id. A negotiated receipt may
 * report menu_opened, menu_not_observed, throttled or pending under the
 * existing outcome and reason rules. It is not open_inventory and it is not a
 * sale, but both menus share one hold per actor: see OpenInventoryAction.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class AcceptGiftAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'accept_gift';

    /** Donor function name. Accept_Gift is the seed label and is not a second action. */
    public const DONOR_NAME = 'OpenInventory2';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'accept_gift';

    /** The dialogue.action field. Boolean true tells the game to open this NPC's gift menu. */
    public const RESULT_FIELD = 'accept_gift';

    /**
     * Reason codes the native peer may store on a receipt for this action.
     * Outcomes stay applied, refused, cancelled, expired, failed or unknown.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = ['menu_opened', 'menu_not_observed', 'throttled', 'pending'];

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Open the gift menu so the player can give you something.',
            'description' => 'Let the player give you a gift. '
                . 'Name nobody. Leave the target blank. Name no item and no amount. '
                . 'Use when you accept a gift from the player.',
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
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function origin(array $input): ?array
    {
        return DialogueActions::origin($input);
    }

    /**
     * Builds the dialogue.action field. It carries no target and no model-supplied value.
     *
     * @return array{accept_gift: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }
}
