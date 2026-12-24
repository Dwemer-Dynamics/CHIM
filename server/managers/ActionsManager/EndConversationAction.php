<?php

/**
 * End conversation: the answering NPC ends the conversation and stays unavailable for a short time.
 *
 * Donor name EndConversation. The seed at HerikaServer 015c076e describes it as the NPC ending the
 * conversation and becoming unavailable to talk for a short time, with a blank target.
 * Offered in either resolution mode when the original direct line sent end_conversation: 1. Rechat is excluded.
 * The model names no target, item or amount. The published dialogue.action carries
 * result.end_conversation true. After that chain's closing line has been spoken, the game stops the NPC's
 * remaining lines, ends its Rechat turns, its listener hold and head turn, takes it out of a group
 * conversation (the others go on), closes a one-to-one exchange here and lets its own AI package resume.
 * The receipt reports applied conversation_ended, or ended_scene, ended_combat or ended_quest_package when
 * the game left the NPC's AI to that scene, fight or quest. Nothing here is stored, and no follow-up reply
 * or observation is requested.
 */
declare(strict_types=1);

namespace Chim\Managers\ActionsManager;

final class EndConversationAction
{
    /** The action name and the dialogue.action field the game reads. */
    public const ACTION = 'end_conversation';

    /** Donor function name. This server does not publish a second alias. */
    public const DONOR_NAME = 'EndConversation';

    /** The request flag, held outside the request body before plugins run. Integer 1 only. */
    public const CAPABILITY = 'end_conversation';

    /** The dialogue.action field. Boolean true tells the game to end this NPC's exchange. */
    public const RESULT_FIELD = 'end_conversation';

    /** Shown in the prompt's action list only while this line offered the action. */
    private const ACTIONS = [
        [
            'name' => self::ACTION,
            'summary' => 'End the conversation and stay unavailable to talk for a short time.',
            'description' => 'End this conversation. You then stay unavailable to talk for a short time. '
                . 'Name nobody. Leave the target blank. '
                . 'Use when you are done talking and want this exchange to stop.',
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
     * @return array{end_conversation: true}
     */
    public static function result(): array
    {
        return [self::RESULT_FIELD => true];
    }
}
