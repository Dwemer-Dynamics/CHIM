<?php

/**
 * Names and kinds of every hook in the plugin API.
 *
 * A filter runs while the game waits and returns its value object, changed or
 * not. An event tells handlers that something happened while the game waits.
 * A deferred event is handled later by a background worker, so it never slows
 * the game down. CHIM client/docs/plugins/server-api.md says when each hook fires and
 * what its payload holds.
 *
 * @api
 */
declare(strict_types=1);

namespace Chim\Managers\PluginManager\Api;

use Chim\Managers\PluginManager\Api\Payload\CoreActionCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\DialogueReplyCompletedEvent;
use Chim\Managers\PluginManager\Api\Payload\DiaryPublishedEvent;
use Chim\Managers\PluginManager\Api\Payload\GameEventRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\MemoryRecordedEvent;
use Chim\Managers\PluginManager\Api\Payload\NpcPlanFinishedEvent;
use Chim\Managers\PluginManager\Api\Payload\NpcSavedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughCopiedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughDeletedEvent;
use Chim\Managers\PluginManager\Api\Payload\PlaythroughStartedEvent;
use Chim\Managers\PluginManager\Api\Payload\TurnCompletedEvent;

final class Hooks
{
    public const FILTER = 'filter';
    public const EVENT = 'event';
    public const DEFERRED_EVENT = 'deferred_event';

    public const GAME_EVENT_RECEIVED = 'game.event.received';
    public const GAME_EVENT_RECORDED = 'game.event.recorded';
    public const DIALOGUE_REQUEST_RECEIVED = 'dialogue.request.received';
    public const DIALOGUE_CONTEXT_SECTIONS = 'dialogue.context.sections';
    public const DIALOGUE_PROMPT_MESSAGES = 'dialogue.prompt.messages';
    public const DIALOGUE_RESPONSE_SCHEMA = 'dialogue.response.schema';
    public const DIALOGUE_REPLY_COMPLETED = 'dialogue.reply.completed';
    public const TTS_TEXT = 'tts.text';
    public const SAVE_CREATED = 'save.created';
    public const SAVE_LOADED = 'save.loaded';
    public const PLAYTHROUGH_STARTED = 'playthrough.started';
    // Decides or skips a line core is about to speak without the player asking.
    public const DIALOGUE_UNPROMPTED_DECIDE = 'dialogue.unprompted.decide';
    // The game reported the result of one of the plugin's actions that ran in game.
    public const PLUGIN_ACTION_COMPLETED = 'plugin.action.completed';
    // The game reported the result of one of core's own dialogue actions (consume, give_item_to, ...).
    public const CORE_ACTION_COMPLETED = 'core.action.completed';
    // A playthrough copy was stored or restored, and a playthrough was deleted.
    public const PLAYTHROUGH_COPIED = 'playthrough.copied';
    public const PLAYTHROUGH_DELETED = 'playthrough.deleted';
    // A turn the game asked an NPC to take for this plugin (CHIM_API.RequestTurn); only the
    // plugin that owns the event type runs it, and it answers with speak() or skip().
    public const PLUGIN_TURN_REQUESTED = 'plugin.turn.requested';
    // How one of the plugin's turns ended, once per turn id; only the owner hears it.
    public const PLUGIN_TURN_COMPLETED = 'plugin.turn.completed';
    // A dialogue line was really heard: the player's own line, or an NPC line the game reported as played
    // (also when interrupted part way). game.event.recorded fires earlier, when the line is stored before playback.
    public const DIALOGUE_LINE_SPOKEN = 'dialogue.line.spoken';
    // Core's own happenings. Memories stored, a diary entry written
    // and an NPC plan that ended (deferred); the speech transcript, the validated reply's plugin fields and the reply
    // voice (filters).
    public const MEMORY_RECORDED = 'memory.recorded';
    public const DIARY_PUBLISHED = 'diary.published';
    public const NPC_PLAN_FINISHED = 'npc.plan.finished';
    public const SPEECH_TRANSCRIPT = 'speech.transcript';
    public const DIALOGUE_REPLY_CHECKED = 'dialogue.reply.checked';
    public const TTS_VOICE = 'tts.voice';
    // One line of an NPC's or the narrator's reply before it is shown, voiced and stored: word lists, censoring or a speech style.
    public const DIALOGUE_REPLY_TEXT = 'dialogue.reply.text';
    // An NPC record was saved (the NPC editor, the edit API, MCP or profiles()->update()) and some of its fields changed.
    public const NPC_SAVED = 'npc.saved';
    // Some of the plugin's own settings were saved with new values; only the plugin that owns them hears it.
    public const PLUGIN_SETTINGS_CHANGED = 'plugin.settings.changed';
    // Background Life stored a thought, diary entry, talk, trip or trade as a context event.
    public const BGL_EVENT_RECORDED = 'bgl.event.recorded';

    // The kind of every hook. A hook missing here does not exist.
    public const KINDS = [
        self::GAME_EVENT_RECEIVED => self::FILTER,
        self::GAME_EVENT_RECORDED => self::DEFERRED_EVENT,
        self::DIALOGUE_REQUEST_RECEIVED => self::FILTER,
        self::DIALOGUE_CONTEXT_SECTIONS => self::FILTER,
        self::DIALOGUE_PROMPT_MESSAGES => self::FILTER,
        self::DIALOGUE_RESPONSE_SCHEMA => self::FILTER,
        self::DIALOGUE_REPLY_COMPLETED => self::DEFERRED_EVENT,
        self::TTS_TEXT => self::FILTER,
        self::SAVE_CREATED => self::EVENT,
        self::SAVE_LOADED => self::EVENT,
        self::PLAYTHROUGH_STARTED => self::DEFERRED_EVENT,
        self::PLUGIN_TURN_REQUESTED => self::FILTER,
        self::DIALOGUE_UNPROMPTED_DECIDE => self::FILTER,
        self::PLUGIN_ACTION_COMPLETED => self::FILTER,
        self::CORE_ACTION_COMPLETED => self::DEFERRED_EVENT,
        self::PLAYTHROUGH_COPIED => self::DEFERRED_EVENT,
        self::PLAYTHROUGH_DELETED => self::DEFERRED_EVENT,
        self::PLUGIN_TURN_COMPLETED => self::DEFERRED_EVENT,
        self::DIALOGUE_LINE_SPOKEN => self::DEFERRED_EVENT,
        self::MEMORY_RECORDED => self::DEFERRED_EVENT,
        self::DIARY_PUBLISHED => self::DEFERRED_EVENT,
        self::NPC_PLAN_FINISHED => self::DEFERRED_EVENT,
        self::SPEECH_TRANSCRIPT => self::FILTER,
        self::DIALOGUE_REPLY_CHECKED => self::FILTER,
        self::TTS_VOICE => self::FILTER,
        self::DIALOGUE_REPLY_TEXT => self::FILTER,
        self::NPC_SAVED => self::DEFERRED_EVENT,
        self::PLUGIN_SETTINGS_CHANGED => self::EVENT,
        self::BGL_EVENT_RECORDED => self::DEFERRED_EVENT,
    ];

    // The filters whose payload carries a turn kind; filter() and promptSection() may name the kinds they run for.
    public const TURN_KIND_FILTERS = [self::DIALOGUE_CONTEXT_SECTIONS, self::DIALOGUE_PROMPT_MESSAGES, self::DIALOGUE_REPLY_TEXT];

    // The payload class of every deferred event, rebuilt by the plugin-events worker from the stored row.
    public const DEFERRED_PAYLOADS = [
        self::GAME_EVENT_RECORDED => GameEventRecordedEvent::class,
        self::DIALOGUE_REPLY_COMPLETED => DialogueReplyCompletedEvent::class,
        self::PLAYTHROUGH_STARTED => PlaythroughStartedEvent::class,
        self::CORE_ACTION_COMPLETED => CoreActionCompletedEvent::class,
        self::PLAYTHROUGH_COPIED => PlaythroughCopiedEvent::class,
        self::PLAYTHROUGH_DELETED => PlaythroughDeletedEvent::class,
        self::PLUGIN_TURN_COMPLETED => TurnCompletedEvent::class,
        self::DIALOGUE_LINE_SPOKEN => GameEventRecordedEvent::class,
        self::MEMORY_RECORDED => MemoryRecordedEvent::class,
        self::DIARY_PUBLISHED => DiaryPublishedEvent::class,
        self::NPC_PLAN_FINISHED => NpcPlanFinishedEvent::class,
        self::NPC_SAVED => NpcSavedEvent::class,
        self::BGL_EVENT_RECORDED => GameEventRecordedEvent::class,
    ];

    /**
     * Returns the kind of a hook, or null when no such hook exists.
     */
    public static function kindOf(string $hook): ?string
    {
        return self::KINDS[$hook] ?? null;
    }
}
