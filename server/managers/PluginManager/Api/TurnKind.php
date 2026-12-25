<?php

/**
 * The kinds of AI turn the dialogue hooks report through turnKind().
 *
 * dialogue.context.sections, dialogue.prompt.messages, dialogue.reply.text and dialogue.reply.completed
 * fire on every AI turn and say which kind it is. A minor API version may add a
 * kind; a plugin treats an unknown kind like the closest known one, or skips it.
 *
 * The BACKGROUND kinds are prompts no player hears at once: Background Life talk between two NPCs, a Background
 * Life run, a memory summary and a profile update. A diary entry the player asks for or waits for is no turn
 * kind: the player consented to that call as previewed, so plugins neither read nor change it. A handler, prompt
 * section or prompt fragment gets them only when it names them in its turn kinds; one that names no kinds gets
 * every other kind.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

final class TurnKind
{
    // The player spoke, including the NPC's answer to an action result or a Soulgaze capture the player started.
    public const PLAYER = 'player';
    // An NPC answers another NPC in a Rechat exchange.
    public const RECHAT = 'rechat';
    // A companion's comment after a fight.
    public const COMPANION = 'companion';
    // An idle line from an NPC nobody spoke to.
    public const BORED = 'bored';
    // A comment on a core game event.
    public const EVENT_COMMENT = 'event_comment';
    // An NPC's comment on a quest objective.
    public const QUEST_COMMENT = 'quest_comment';
    // A turn a plugin started (game()->startTurn() or a followUp()) or the game asked for it (CHIM_API.RequestTurn),
    // short or full.
    public const PLUGIN_TURN = 'plugin_turn';
    // A narrator line.
    public const NARRATOR = 'narrator';
    // A Director instruction or a Director scene.
    public const DIRECTOR = 'director';
    // A combat bark: one short shout during a fight.
    public const BARK = 'bark';
    // An NPC greeting the player as they pass.
    public const GREETING = 'greeting';
    // A Background Life conversation between two NPCs, written whole while the player is elsewhere.
    public const BGL_CONVERSATION = 'bgl_conversation';
    // A Background Life run: one NPC's thought, diary entry, letter and next action, decided while the player is elsewhere.
    public const BGL_THOUGHT = 'bgl_thought';
    // A memory summary: one memory of an NPC's recent events, or the longer summary of its memories.
    public const MEMORY_SUMMARY = 'memory_summary';
    // A profile update: the dynamic biography rewriting an NPC's profile fields.
    public const PROFILE_UPDATE = 'profile_update';

    public const ALL = [
        self::PLAYER, self::RECHAT, self::COMPANION, self::BORED, self::EVENT_COMMENT, self::QUEST_COMMENT,
        self::PLUGIN_TURN, self::NARRATOR, self::DIRECTOR, self::BARK, self::GREETING,
        self::BGL_CONVERSATION, self::BGL_THOUGHT, self::MEMORY_SUMMARY, self::PROFILE_UPDATE,
    ];

    // The kinds a handler, section or fragment gets only when it names them.
    public const BACKGROUND = [self::BGL_CONVERSATION, self::BGL_THOUGHT, self::MEMORY_SUMMARY, self::PROFILE_UPDATE];

    /**
     * Returns whether a handler that names $kinds runs for a turn of $kind: [] means every kind but the BACKGROUND ones.
     *
     * @param list<string> $kinds
     */
    public static function matches(array $kinds, string $kind): bool
    {
        return $kinds === [] ? !in_array($kind, self::BACKGROUND, true) : in_array($kind, $kinds, true);
    }
}
