<?php

/**
 * Training: the answering NPC opens the stock training menu.
 *
 * Donor name Training at HerikaServer 2bdde717, data/core_action_seed.sql line 65.
 * The seed leaves the target blank and requires a training service. The catalog
 * at lib/core/action_catalog.php lines 1189 and 1854 offers it only when that
 * NPC's class teaches a skill. functions/functions.php lines 3164-3175 dispatch
 * rolecommand ShowTrainingMenu for the answering actor. Native CHIM 3764eea9
 * Plugin/Papyrus.cpp 1329-1357 treats the actor as a trainer only when
 * maximumTrainingLevel is positive and teaches is an enumerated skill.
 * Commands.cpp 2092-2135 binds that named trainer and calls
 * Game.ShowTrainingMenu. This server does not read the class, a distance or a
 * cooldown, and it does not change a skill or take a fee. The game sends
 * training: 1 only after it has verified this managed trainer. Offered in
 * either resolution mode. Rechat is excluded. The model names no target, skill,
 * item or amount. The published dialogue.action carries result.training true
 * and no other action field. The native receipt confirms the observed menu
 * or reports why it could not be confirmed.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class TrainingAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'training';

    /** Donor function name. The seed label is the same word and is not a second action. */
    public const DONOR_NAME = 'Training';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'training';

    /** The dialogue.action field. Boolean true tells the game to open this NPC's training menu. */
    public const RESULT_FIELD = 'training';

    /**
     * Reason codes the native peer may store on a receipt for this action.
     * Outcomes stay applied, refused, cancelled, expired, failed or unknown.
     *
     * menu_opened: TrainingMenu opened on the game thread for this trainer.
     * menu_not_observed: the observation window ended without a matching menu.
     * binding_mismatch: the stored message is not this action.
     * actors_unavailable: the trainer or player cannot be used before opening the menu.
     * superseded: the chain was cancelled or the connection or offer was replaced.
     * pending: a menu witness is still outstanding.
     * menu_busy: another menu is already open.
     * helper_unavailable: the game could not queue the menu operation or its helper.
     * actor_lost: the trainer died or entered bleedout before a menu was observed.
     *
     * The donor handler has no distance gate and no cooldown. Those are not reasons here.
     *
     * @var list<string>
     */
    public const RECEIPT_REASONS = [
        'menu_opened',
        'menu_not_observed',
        'binding_mismatch',
        'actors_unavailable',
        'superseded',
        'pending',
        'menu_busy',
        'helper_unavailable',
        'actor_lost',
    ];

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'Open the training menu so the player can train with you.',
            'description' => 'Open the training menu for the player. '
                . 'Name nobody. Leave the target blank. Name no skill, item or amount. '
                . 'Use when the player wants to train with you.',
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
     * @return array{training: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }
}
