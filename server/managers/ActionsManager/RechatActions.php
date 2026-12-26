<?php

/**
 * Direct-line actions a Rechat continuation may also offer, when the game negotiates each one on that continuation.
 *
 * A continuation has no player line, so these actions cannot bind to one. The game instead sends the action's own
 * integer flag beside action_receipts on its dialogue.rechat, for the responder acceptRechat admits. Only the integer 1
 * is an offer: any other value of a present flag refuses the continuation, as Toast and Go To Sleep already do. The
 * published dialogue.action is receipt-marked and carries result.rechat_parent_request_id, so the game matches it to the
 * continuation that offered it. The responder's profile (dialogue.rechat.allow_actions) or a scene mood pin
 * (SceneMoodActions) must allow it, and both are checked again before publication.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class RechatActions
{
    /** The request flag of each action, by action name. Each one is the action's own direct-line flag. */
    public const FLAGS = [
        EndConversationAction::ACTION => EndConversationAction::CAPABILITY,
        CompanionOrders::SEAT_ACTION => CompanionOrders::SEAT_CAPABILITY,
    ];

    /** Sit on a continuation: the responder sits down because the conversation leads there, not on the player's word. */
    private const SEAT_ROWS = [
        ['name' => CompanionOrders::SEAT_ACTION, 'summary' => 'Sit down on a free seat nearby.',
            'description' => 'Sit down on a free seat nearby when it fits what you say, such as settling in for a chat. '
                . 'You choose no seat; the nearest free one is used. Name nobody.'],
    ];

    /**
     * Returns the actions this continuation negotiates, or null when a present flag is not the integer 1.
     *
     * An action needs its own flag and action_receipts, both the integer 1. A missing flag leaves it off.
     *
     * @param array<string, mixed> $wire
     * @return list<string>|null
     */
    public static function offered(array $wire): ?array
    {
        if (array_key_exists(ActionReceipt::CAPABILITY, $wire) && $wire[ActionReceipt::CAPABILITY] !== 1) {
            return null;
        }
        $names = [];
        foreach (self::FLAGS as $name => $flag) {
            if (!array_key_exists($flag, $wire)) {
                continue;
            }
            if ($wire[$flag] !== 1) {
                return null;
            }
            if (($wire[ActionReceipt::CAPABILITY] ?? null) === 1) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Returns the flags of the named actions, to copy onto the admitted continuation.
     *
     * @param list<string> $names
     * @return array<string, int>
     */
    public static function flags(array $names): array
    {
        $flags = [];
        foreach ($names as $name) {
            if (isset(self::FLAGS[$name])) {
                $flags[self::FLAGS[$name]] = 1;
            }
        }

        return $flags;
    }

    /**
     * Returns the prompt rows of the named actions, in FLAGS order.
     *
     * @param list<string> $names
     * @return list<array<string, mixed>>
     */
    public static function rows(array $names): array
    {
        $rows = [];
        foreach (array_keys(self::FLAGS) as $name) {
            if (!in_array($name, $names, true)) {
                continue;
            }
            array_push($rows, ...match ($name) {
                EndConversationAction::ACTION => EndConversationAction::actions(),
                CompanionOrders::SEAT_ACTION => self::SEAT_ROWS,
            });
        }

        return $rows;
    }

    /**
     * True when a resolved reply for this action names no argument it does not take.
     *
     * @param array<string, mixed> $reply
     */
    public static function replyFits(string $name, array $reply): bool
    {
        return match ($name) {
            EndConversationAction::ACTION => !ToastAction::replyHasArguments($reply),
            CompanionOrders::SEAT_ACTION => !CompanionOrders::seatReplyHasArguments($reply),
            default => false,
        };
    }

    /**
     * Marks a continuation's payload for publication, or returns null when it may not be published.
     *
     * The payload gets result.rechat_parent_request_id and the action receipt mark. A payload of an action not in
     * FLAGS is returned unchanged.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public static function finish(array $payload, string $parentRequestId, bool $publish): ?array
    {
        $name = $payload['result']['action'] ?? null;
        if (!is_string($name) || !isset(self::FLAGS[$name])) {
            return $payload;
        }
        // Sit leaves only as the bound companion order the receipt covers, with verb sit.
        $order = $payload['result'][CompanionOrders::RESULT_FIELD] ?? null;
        if ($name === CompanionOrders::SEAT_ACTION && (!is_array($order) || ($order['verb'] ?? null) !== 'sit')) {
            return null;
        }
        if (!$publish || $parentRequestId === '') {
            return null;
        }
        $payload['result']['rechat_parent_request_id'] = $parentRequestId;

        return ActionReceipt::mark($payload);
    }
}
