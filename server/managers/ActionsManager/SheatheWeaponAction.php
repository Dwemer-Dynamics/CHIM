<?php

/**
 * Sheathe weapon: the answering follower puts away the weapon it has drawn.
 *
 * Donor name SheatheWeapon. The seed at HerikaServer 015c076e offers it to followers only, with a
 * blank target, and only while a fresh read shows a drawn weapon and the actor is not dead,
 * unconscious or sleeping. This server does not read that state. The native peer sends
 * sheathe_weapon: 1 on the original direct line and checks the actor again before it sheathes.
 * Offered in either resolution mode. Rechat is excluded. The model names no target, item or amount.
 * The published dialogue.action carries result.sheathe_weapon true and no closing message id.
 * Nothing here is stored, and no observation is requested.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class SheatheWeaponAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'sheathe_weapon';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'SheatheWeapon';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'sheathe_weapon';

    /** The dialogue.action field. Boolean true tells the game to sheathe this NPC's drawn weapon. */
    public const RESULT_FIELD = 'sheathe_weapon';

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Sheathe your current weapon and put it away.',
            'description' => 'Sheathe the weapon you have drawn and put it away. '
                . 'Name nobody. Leave the target blank. '
                . 'Use when you should put your weapon away.',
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
     * @return array{sheathe_weapon: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }
}
