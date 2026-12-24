<?php

/**
 * Make follower: the NPC the player speaks to directly joins the player's party.
 *
 * Donor name MakeFollower at HerikaServer 2bdde717, data/core_action_seed.sql line 44. The seed
 * offers it to NPCs only, not followers and not the narrator, and is_activated is true. The
 * parameter list requires nothing and tells the model to keep the target blank. There is no
 * follow-up prompt and no cooldown. The speaking NPC is the actor. This server does not add a
 * faction, call a recruitment method, or start Follow or Wait.
 *
 * The model writes make_follower and no target, item, mode, fee or amount. A blank target or
 * item and a zero amount are unused. A nonblank argument, a fee, or a malformed value is not
 * this join. The published dialogue.action carries result.make_follower true.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class MakeFollowerAction
{
    /** The action name the model writes. It is the wire name. */
    public const ACTION = 'make_follower';

    /** Donor function name. Join_#PLAYER_NAME#_Party is the seed label and is not a second action. */
    public const DONOR_NAME = 'MakeFollower';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'make_follower';

    /** The dialogue.action field. Boolean true tells the game this NPC joins the party. */
    public const RESULT_FIELD = 'make_follower';

    /**
     * Where this action may be offered. NPC dialogue only.
     * Followers, the narrator and Director are outside the donor audience.
     *
     * @var list<string>
     */
    public const SCOPES = ['npc'];

    /** Shown when a turn's makeFollower gate adds the row. The argument list stays empty. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Join the player\'s party and remain a companion.',
            'description' => 'Join the player\'s party as a lasting companion. '
                . 'Name nobody. Leave the target blank. Do not name an item, a mode, a fee or an amount. '
                . 'Use when you mean to join the party and stay, or when you accept a clear invitation to join. '
                . 'Do not use this to follow only for now, wait, or come along for a short time.',
        ],
    ];

    /**
     * Returns the action for the prompt.
     *
     * The argument list is empty. The speaking NPC is the only actor.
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
     * True only for the integer 1 the game sends on the original line.
     *
     * A string, a boolean and any other number are not this offer.
     */
    public static function acceptsCapability(mixed $flag): bool
    {
        return $flag === 1;
    }

    /**
     * No-argument validator: true when the reply names this action and supplies nothing else.
     *
     * An empty string is an unused target or item. Zero, an empty string and null are an unused
     * amount. Any other target, item, mode or amount means the model filled an argument this
     * action does not take. A fee, cost or cost_gold field is refused even when blank.
     *
     * @param array<string, mixed> $reply
     */
    public static function acceptsReply(array $reply): bool
    {
        if (($reply['action'] ?? null) !== self::ACTION) {
            return false;
        }
        foreach (['fee', 'cost', 'cost_gold', 'action_params'] as $field) {
            if (array_key_exists($field, $reply)) {
                return false;
            }
        }
        foreach (['mode', 'action_target', 'action_item', 'target', 'item', 'trade_item', 'trade_gold'] as $field) {
            if (!array_key_exists($field, $reply)) {
                continue;
            }
            $value = $reply[$field];
            if (is_string($value)) {
                if (trim($value) !== '') {
                    return false;
                }
                continue;
            }
            if ($value !== null) {
                return false;
            }
        }
        if (!array_key_exists('amount', $reply)) {
            return true;
        }
        $amount = $reply['amount'];

        return $amount === null || $amount === '' || $amount === 0 || $amount === 0.0 || $amount === '0';
    }

    /**
     * Builds the dialogue.action field. It carries no target and no model-supplied value.
     *
     * @return array{make_follower: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }
}
