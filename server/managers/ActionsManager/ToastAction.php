<?php

/**
 * Toast: the answering NPC raises a glass.
 *
 * Donor name Toast, display name Make_A_Toast, at HerikaServer 015c076e. The seed
 * offers it to ordinary NPCs and followers, not the narrator. The parameter says
 * to keep the target blank. cooldown_seconds is 60, and
 * herikaActionCatalogGetBuiltinCooldownSeconds() pins the same 60 for Toast and
 * MakeAToast. The hold uses convert_gamets2seconds() (floor of gamets times
 * 0.00864) from the current request gamets back to that actor's last issued row.
 * The seed activity requirement excludes sitting. This server does not read
 * posture. The native peer sends the flag only when the actor is standing and
 * awake, and checks that again before the idle. Delivery of this action is not
 * an animation receipt and does not mean the idle finished.
 *
 * This server applies that 60 in-game-second hold, actor by character id and
 * playthrough, from the gamets of the line whose dialogue.action is published.
 * The row is action toast on the same issued table as come_closer. A come_closer
 * row does not hold a toast, and a receipt does not start or refresh the hold.
 * Saves and loads drop issues after the restored point. A direct toast on a line
 * that offered action receipts is receipt-marked like any flag action, so the game
 * reports what it did, an Ask first question can run, and a cancelled question gives
 * the hold back. A Director scene toast stays unmarked.
 * An admitted Rechat continuation lists toast only when that dialogue.rechat
 * sends integer toast and action_receipts, and the responder's profile allows
 * Rechat actions. The prompt may also list go_to_sleep. One continuation
 * publishes at most one of them. The published dialogue.action is the normal
 * toast result plus rechat_parent_request_id and action_receipt 1. claimIssued
 * runs under the same playthrough dialogue lock as a direct toast.
 * The model names no target, item or amount. A direct dialogue.action
 * carries result.toast true and no closing message id, no cooldown and no
 * completion field. Its receipt reports unknown idles_dispatched when both idles
 * were requested, since PlayIdle is not completion. MakeAToast is not published
 * as a second name.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

use Chim\Core\DbManager\Dao\ComeCloserIssuedDAO;

final class ToastAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'toast';

    /** Donor function name. This server does not publish MakeAToast. */
    public const DONOR_NAME = 'Toast';

    /**
     * In-game seconds on the HerikaServer 015c076e seed and builtin cooldown map.
     */
    public const DONOR_COOLDOWN_SECONDS = 60;

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'toast';

    /** Single-step Rechat reply: the only action name this continuation accepts when toast is alone. */
    public const RECHAT_NAME = 'toast when you raise a glass now. Otherwise an empty string. Do not name a target or any other action.';

    /** Two-step Rechat reply: a free intent that the second call may resolve only to toast. */
    public const RECHAT_INTENT = 'A few words if you raise a glass now, or an empty string when you only talk. Do not name another activity.';

    /** Single-step Rechat reply when this continuation may name sleep or toast and nothing else. */
    public const RECHAT_WITH_SLEEP_NAME = 'go_to_sleep if you go to sleep now, or toast if you raise a glass now. Otherwise an empty string. Do not name a bed, a target, or any other action.';

    /** Two-step Rechat reply when this continuation may resolve only to sleep or toast. */
    public const RECHAT_WITH_SLEEP_INTENT = 'A few words if you go to sleep now or raise a glass now, or an empty string when you only talk. Do not name another activity.';

    /** The dialogue.action field. Boolean true tells the game this NPC should toast. */
    public const RESULT_FIELD = 'toast';

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Raise a glass in celebration or honor.',
            'description' => 'Raise a glass in celebration or honor. '
                . 'Name nobody. Leave the target blank. '
                . 'Use when you should toast.',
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
     * The glass and the idle belong to the client. The cooldown is not sent, and
     * nothing here says the animation has finished.
     *
     * @return array{toast: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }

    /**
     * Whether this actor is still inside the hold that started when toast was published.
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
        $now = ComeCloserAction::inGameSeconds($nowGamets);
        $then = ComeCloserAction::inGameSeconds($issuedGamets);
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

    /**
     * Tells whether this admitted Rechat continuation negotiated a toast.
     *
     * Both toast and action_receipts must be the integer 1. A present flag with any
     * other value refuses the continuation. Omitting either flag stays speech-only
     * for this action. Sleep flags are not read. The profile permission cannot invent
     * this ticket.
     *
     * @param array<string, mixed> $wire
     */
    public static function rechatOffer(array $wire): ?bool
    {
        foreach ([self::CAPABILITY, ActionReceipt::CAPABILITY] as $flag) {
            if (array_key_exists($flag, $wire) && $wire[$flag] !== 1) {
                return null;
            }
        }

        return ($wire[self::CAPABILITY] ?? null) === 1 && ($wire[ActionReceipt::CAPABILITY] ?? null) === 1;
    }

    /**
     * True when a toast reply supplies a target, item, fee or other model argument.
     *
     * An empty target and a zero amount are unused schema fields.
     *
     * @param array<string, mixed> $reply
     */
    public static function replyHasArguments(array $reply): bool
    {
        foreach (['action_target', 'target', 'action_item', 'item', 'mode'] as $key) {
            $value = $reply[$key] ?? null;
            if ($value !== null && (!is_string($value) || trim($value) !== '')) {
                return true;
            }
        }
        foreach (['arguments', 'metadata', 'action_params'] as $key) {
            if (array_key_exists($key, $reply)) {
                return true;
            }
        }

        return !in_array($reply['amount'] ?? null, [null, '', 0, 0.0, '0'], true);
    }

    /**
     * Publishes one receipt-marked Rechat toast, or nothing when it must not be sent.
     *
     * Any other action is left unchanged. A false gate, a missing parent, or a result
     * that is not the normal toast boolean returns null. The caller then cancels only
     * the reserved action message. Speech stays on the continuation.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public static function finishRechatToast(array $payload, string $parentRequestId, bool $publish): ?array
    {
        $result = $payload['result'] ?? null;
        if (!is_array($result) || ($result['action'] ?? null) !== self::ACTION) {
            return $payload;
        }
        $allowed = ['kind', 'action', 'owner_rid', 'character_id', self::RESULT_FIELD];
        if (!$publish || $parentRequestId === '' || ($result[self::RESULT_FIELD] ?? null) !== true
            || array_diff(array_keys($result), $allowed) !== []) {
            return null;
        }
        $payload['result']['rechat_parent_request_id'] = $parentRequestId;

        return ActionReceipt::mark($payload);
    }
}
