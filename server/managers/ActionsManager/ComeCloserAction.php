<?php

/**
 * Come closer: the answering NPC walks nearer to the player.
 *
 * Donor name ComeCloser. The HerikaServer seed row offers it to ordinary NPCs and followers,
 * not the narrator, with empty parameters, an empty return message, plugin_command dispatch
 * and cooldown_seconds 120. herikaActionCatalogGetBuiltinCooldownSeconds() pins the same 120.
 * herikaActionCatalogIsActionOnCooldown() measures that hold with convert_gamets2seconds()
 * (floor of gamets times 0.00864) from the current request gamets back to the actor's last
 * actions_issued row. core_action and core_action_custom metadata can replace the number.
 * The seed has no activity requirement and no follow-up. functions.php says the NPC approaches
 * the player; its "keep the target blank" property is not nested under parameters, and the seed
 * schema has no properties. Rechat, when actions are allowed, and instruction mode remove the
 * function. A later updater writes dialogue_timing "before"; that key is not on the seed row.
 * Papyrus walks the actor near the reference it is given. Package 0x000268B0 is the near-player walk.
 * An init at a gamets deletes actions_issued at or after that gamets.
 *
 * This server applies that 120 in-game-second hold, actor by character id and playthrough,
 * from the gamets of the line whose dialogue.action is published. A receipt does not start
 * or refresh it. Saves and loads drop issues after the restored point, the same cut as a
 * context event, including a load that switches playthrough. The NPC-versus-follower split,
 * dialogue timing and the package are not applied. The native peer opts in and walks toward
 * the player. The game sends come_closer: 1 on the original direct line. Offered in either
 * resolution mode while the hold is clear. Rechat is excluded. The model names no target,
 * item or amount. The published dialogue.action carries result.come_closer true and no
 * closing message id and no cooldown field.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;

final class ComeCloserAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'come_closer';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'ComeCloser';

    /**
     * In-game seconds on the HerikaServer seed and builtin cooldown map.
     */
    public const DONOR_COOLDOWN_SECONDS = 120;

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'come_closer';

    /** The dialogue.action field. Boolean true tells the game to walk this NPC toward the player. */
    public const RESULT_FIELD = 'come_closer';

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Walk closer to the player.',
            'description' => 'Come closer to the player. '
                . 'Name nobody. Leave the target blank. '
                . 'Use when you should approach the player.',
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
     * The player is the approach target by the client contract. The cooldown is not sent.
     *
     * @return array{come_closer: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }

    /**
     * In-game seconds of a gamets value, as convert_gamets2seconds(): floor(gamets * 0.00864).
     *
     * gamets is GameDaysPassed times 10,000,000. One game day is 86,400 of these seconds.
     * Zero and negative gamets are zero seconds, which the donor treats as no hold.
     */
    public static function inGameSeconds(int $gamets): int
    {
        if ($gamets <= 0) {
            return 0;
        }
        $seconds = (int) floor($gamets * 0.00864);

        return $seconds > 0 ? $seconds : 0;
    }

    /**
     * Whether this actor is still inside the hold that started when come_closer was published.
     *
     * $issuedGamets is that publication's line gamets. A later one is ignored: a save or load
     * drops it, and until then it is not a past issue. The comparison is the donor's:
     * both converted seconds must be positive, and their difference must be under the wait.
     * Receipts do not participate in the comparison.
     */
    public static function holding(int $nowGamets, int $issuedGamets): bool
    {
        if ($nowGamets <= 0 || $issuedGamets > $nowGamets) {
            return false;
        }
        $now = self::inGameSeconds($nowGamets);
        $then = self::inGameSeconds($issuedGamets);
        if ($now <= 0 || $then <= 0) {
            return false;
        }

        // The window is the catalog's saved cooldown, else the donor's. Zero means no hold.
        $seconds = ActionEligibility::cooldownSeconds(self::ACTION, self::DONOR_COOLDOWN_SECONDS);

        return $seconds > 0 && ($now - $then) < $seconds;
    }

    /**
     * Whether this line may list the action. The final publication checks again under the dialogue lock.
     */
    public static function available(string $playthroughId, int $characterId, int $gamets): bool
    {
        $issued = ComeCloserIssuedDAO::latestGamets($playthroughId, $characterId, $gamets, self::ACTION);

        return $issued === null || !self::holding($gamets, $issued);
    }

    /**
     * Records this publication when the actor is clear, and reports whether it was recorded.
     *
     * Call it inside the playthrough dialogue lock, before the message is completed, so a
     * second publisher of the same playthrough sees the row. If completion then fails, the
     * caller's transaction drops the row with the message. A receipt must not call this.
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
