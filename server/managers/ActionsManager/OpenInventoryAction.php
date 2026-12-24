<?php

/**
 * Open inventory: the answering NPC opens the donor trade or exchange menu.
 *
 * Donor name OpenInventory, seed action Trade_Items. The native peer sends
 * open_inventory: 1 on the original direct line and chooses ContainerMenu or
 * BarterMenu itself. This server does not read distance, faction, inventory or
 * the native throttle, and it does not move an item. Offered in either resolution mode.
 * Rechat is excluded. The model names no target, item or amount. The published
 * dialogue.action carries result.open_inventory true and no closing message id.
 * A negotiated receipt may report menu_opened, menu_not_observed, throttled or
 * pending under the existing outcome and reason rules.
 *
 * Publishing this menu or the gift menu (AcceptGiftAction) holds both for the same
 * actor and playthrough, so a follow-up line about the same present does not open a
 * second menu, and a held gift menu does not come back as this one. The hold is one
 * open_inventory row on the issued table, at the line's gamets. Saves and loads
 * drop issues after the restored point. A receipt does not start or refresh it.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;

final class OpenInventoryAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'open_inventory';

    /** Donor function name. Trade_Items is the seed label and is not a second action. */
    public const DONOR_NAME = 'OpenInventory';

    /**
     * In-game seconds both menus stay held: 60 real seconds of play at Skyrim's default timescale of 20.
     * Game time stops while a menu is open, so the time spent in the menu does not use it up.
     */
    public const COOLDOWN_SECONDS = 1200;

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'open_inventory';

    /** The dialogue.action field. Boolean true tells the game to open this NPC's inventory menu. */
    public const RESULT_FIELD = 'open_inventory';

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
            'summary' => 'Open your inventory so the player can exchange items with you.',
            'description' => 'Open your inventory for the player. '
                . 'Name nobody. Leave the target blank. Name no item and no amount. '
                . 'Use when the player should see what you carry.',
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
     * @return array{open_inventory: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }

    /**
     * Whether this actor is still inside the hold that started when either menu was published.
     *
     * A later issue is ignored: a save or load drops it, and until then it is not a past issue.
     */
    public static function holding(int $nowGamets, int $issuedGamets): bool
    {
        if ($nowGamets <= 0 || $issuedGamets > $nowGamets) {
            return false;
        }
        $now = ComeCloserAction::inGameSeconds($nowGamets);
        $then = ComeCloserAction::inGameSeconds($issuedGamets);
        if ($now <= 0 || $then <= 0) {
            return false;
        }

        // The window is the catalog's saved cooldown, else the default. Zero means no hold.
        $seconds = ActionEligibility::cooldownSeconds(self::ACTION, self::COOLDOWN_SECONDS);

        return $seconds > 0 && ($now - $then) < $seconds;
    }

    /**
     * Whether this line may list either menu. The final publication checks again under the dialogue lock.
     */
    public static function available(string $playthroughId, int $characterId, int $gamets): bool
    {
        $issued = ComeCloserIssuedDAO::latestGamets($playthroughId, $characterId, $gamets, self::ACTION);

        return $issued === null || !self::holding($gamets, $issued);
    }

    /**
     * Records the publication of either menu when the actor is clear, and reports whether it was recorded.
     *
     * Call it inside the playthrough dialogue lock, before the message is completed. If completion
     * then fails, the caller's transaction drops the row with the message.
     */
    public static function claimIssued(string $playthroughId, int $characterId, int $gamets): bool
    {
        if (!self::available($playthroughId, $characterId, $gamets)) {
            return false;
        }
        ComeCloserIssuedDAO::record($playthroughId, $characterId, $gamets, self::ACTION);

        return true;
    }
}
