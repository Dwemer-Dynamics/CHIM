<?php

/**
 * Tells the plugin which server build is running and which protocol it speaks.
 *
 * The product version is tracked here. Release packages and manual installs
 * record their Git revision in build-info.json at the project root. The build
 * stamp is "unknown" when the file is missing or unusable. The protocol
 * numbers are written here and change only when the
 * plugin and the server stop understanding each other. GET /api/v1/health adds
 * these fields under "server", with "capabilities" naming optional request
 * fields this server holds apart instead of storing.
 */
declare(strict_types=1);

namespace Chim\Lib;

use Chim\Managers\ActionsManager\ActionDefinitions;
use Chim\Managers\AssistantManager\AssistantSettings;
use Chim\Managers\ContextManager\EventCommentCatalog;

final class ServerBuild
{
    public const PRODUCT_VERSION = '4.0.1';
    // Release date of PRODUCT_VERSION, local date YYYY-MM-DD as CHIM 3 wrote it. Home shows it beside the version.
    public const RELEASE_DATE = '2026-12-26';
    public const UNKNOWN_VERSION = 'unknown';
    // Protocol this server speaks with the plugin. Raised only for a change an older plugin cannot follow.
    public const PROTOCOL = 1;
    // Oldest plugin protocol this server still serves.
    public const MIN_CLIENT_PROTOCOL = 1;
    public const BUILD_FILE = __DIR__ . '/../build-info.json';
    // This server strips actor_power_observation from dialogue bodies before they are stored or logged.
    public const ACTOR_POWER_OBSERVATION = true;
    // This server answers dialogue.combat_bark requests and combat_bark_only cancels on their own.
    public const COMBAT_BARK = true;
    // This server stores dialogue.director.note on POST /api/v1/dialogue/director-note, keeping its text from request hooks.
    public const DIRECTOR_SCENE_NOTES = true;
    // This server accepts dialogue.director.scene, stores each line's NPC audio file name, and prepares a spoken line on dialogue/director-scene/line.
    public const DIRECTOR_SCENE = true;
    // This server accepts per-actor Go To Sleep flags on a Director scene roster. Older director_scene servers reject those flags.
    public const DIRECTOR_SCENE_SLEEP = true;
    // This server stores npc_perception (an NPC's point-of-view scan) from a request for that NPC's reply,
    // and strips it from the dialogue body first.
    public const NPC_PERCEPTION = true;
    // This server reads scene_observation (the speaker's state, the player's look and, on lines without a player
    // utterance, the scene) and the state flags on actor rows, on every request that asks an NPC to speak.
    public const SCENE_OBSERVATION = true;
    // This server strips nearby_equipped_items from dialogue bodies before they are stored or logged.
    public const NEARBY_EQUIPPED_ITEMS = true;
    // This server strips nearby_actor_factions from dialogue bodies before they are stored or logged.
    // The reading stays out of the prompt until the Prompt sections list keeps nearby_actors.factions.
    public const NEARBY_ACTOR_FACTIONS = true;
    // This server strips dialogue_target_equipment from dialogue bodies before they are stored or logged.
    public const DIALOGUE_TARGET_EQUIPMENT = true;
    // This server answers an ordinary NPC turn sent with inline_narration_parts: true with result.presentation_parts when the saved mode asks for them.
    public const INLINE_NARRATION_PARTS = true;
    // This server accepts one terminal dialogue.spoken.presentation_parts report for a multipart reply that opted in.
    public const INLINE_NARRATION_PART_RECEIPTS = true;
    // This server strips action_receipts from an original dialogue line and marks supported dialogue.action messages.
    public const ACTION_RECEIPTS = true;
    // This server strips inspect_surroundings from an original dialogue line and can publish that dialogue.action.
    public const INSPECT_SURROUNDINGS = true;
    // This server strips check_inventory from an original dialogue line and can publish that dialogue.action.
    public const CHECK_INVENTORY = true;
    // This server accepts dialogue.inventory_observation on a bound check_inventory action result.
    public const CHECK_INVENTORY_DETAIL = true;
    // This server strips end_conversation from an original dialogue line and can publish that dialogue.action.
    public const END_CONVERSATION = true;
    // This server strips sheathe_weapon from an original dialogue line and can publish that dialogue.action.
    public const SHEATHE_WEAPON = true;
    // This server strips come_closer from an original dialogue line and can publish that dialogue.action.
    public const COME_CLOSER = true;
    // This server strips equip_gear from an original dialogue line and can publish that dialogue.action.
    public const EQUIP_GEAR = true;
    // This server strips toast from an original dialogue line and can publish that dialogue.action.
    public const TOAST = true;
    // This server strips forgive_crime from an original dialogue line and can publish that dialogue.action.
    public const FORGIVE_CRIME = true;
    // This server strips open_inventory from an original dialogue line and can publish that dialogue.action.
    public const OPEN_INVENTORY = true;
    // This server strips accept_gift from an original dialogue line and can publish that dialogue.action.
    public const ACCEPT_GIFT = true;
    // This server strips add_bounty from an original dialogue line and can publish that dialogue.action.
    public const ADD_BOUNTY = true;
    // This server strips pay_bounty from an original dialogue line and can publish that dialogue.action.
    public const PAY_BOUNTY = true;
    // This server strips training from an original dialogue line and can publish that dialogue.action.
    public const TRAINING = true;
    // This server strips arrest_player from an original dialogue line and can publish that dialogue.action.
    public const ARREST_PLAYER = true;
    // This server strips consume from an original dialogue line and can publish that dialogue.action.
    public const CONSUME = true;
    // This server strips give_gold_to from an original dialogue line and can publish that dialogue.action.
    public const GIVE_GOLD_TO = true;
    // This server strips give_item_to from an original dialogue line and can publish that dialogue.action.
    public const GIVE_ITEM_TO = true;
    // This server strips use_soulgaze from an original dialogue line and can publish that dialogue.action.
    public const USE_SOULGAZE = true;
    // This server strips follow_actor from an original dialogue line and can publish that dialogue.action.
    public const FOLLOW_ACTOR = true;
    // This server strips cast_spell and cast_spell_offer from an original dialogue line. It lists cast_known_spell only when that line also sends integer cast_spell_executor 1.
    public const CAST_SPELL = true;

    // The client can negotiate confirmed gold-only proposals through direct dialogue.
    public const TAKE_GOLD_FROM_PLAYER = true;

    // The client can negotiate a confirmed room rental through direct dialogue.
    public const RENT_ROOM = true;

    // The client can negotiate a confirmed carriage hire through direct dialogue.
    public const HIRE_CARRIAGE = true;

    // The client can negotiate a confirmed ferry hire through direct dialogue.
    public const HIRE_FERRY = true;

    // The client can negotiate explicit follower recruitment through direct dialogue.
    public const MAKE_FOLLOWER = true;
    public const RETURN_BACK_HOME = true;
    public const SEAT_OUTCOMES = true;

    /** Direct replies can carry a bounded list of individually marked orders. */
    public const GROUP_ORDERS = true;
    // Native sends diary_nearby on a completed identified time.skip only when health advertises this boolean as true.
    // The list is an observation, distinct from recipients, and is kept only for an accepted local diary job.
    public const TIME_SKIP_NEARBY = true;

    // The client can negotiate Go To Sleep on a direct player line. Older clients omit the flag.
    public const SLEEP_ORDERS = true;

    // This server lists code-owned Interact compositions and stores one durable receipt per run.
    // The JSON value is the literal true. The plugin protocol number is unchanged.
    public const INTERACT_COMPOSITIONS = true;

    // This server plans a described Interact action (POST interact/plan), serves GET interact/config, checks
    // every evidence kind on the receipt and narrates it. The JSON value is the literal true. Protocol unchanged.
    public const INTERACT_PLAN = true;

    // This server admits dialogue.npc_greeting on the companion-comment slot and keeps its own lease.
    // Health reports it as npc_auto_greeting, the JSON literal true. The plugin protocol number is unchanged.
    public const NPC_GREETING = true;

    // This server answers dialogue/observe with input_mode "continue": the addressed NPC carries on talking
    // without a new player line (the chat's Continue Speaking). Health reports it as continue_speaking.
    public const CONTINUE_SPEAKING = true;
    // dialogue.plugin_turn_request: a turn the game asks an NPC to take for a plugin
    // (CHIM_API.RequestTurn), with the turn id the game made; it replaces dialogue.plugin_comment.
    public const PLUGIN_TURN_REQUESTS = true;

    // A Continue Speaking turn may name, in dialogue.scene_note, a Director scene note of the same load: the NPC then
    // reacts to that note (the chat's Inject & Chat). Older servers ignore the field and only carry on talking, so the
    // game sends it only after health reports continue_scene_note as the JSON literal true.
    public const CONTINUE_SCENE_NOTE = true;

    // This server accepts the chat's delivery extras: dialogue.speech_mode "close", dialogue.player_mood_custom and
    // rechat_mode "group" or "random" from the game. Older servers refuse close and group/random with 400, so the
    // game sends them only after health reports chat_delivery_extras as the JSON literal true.
    public const CHAT_DELIVERY_EXTRAS = true;

    // This server accepts dialogue.auto_chat on the game's own dialogue.request: it writes the player's line from the
    // typed instruction (PlayerGhostwrite) and the NPC answers that line. Older servers refuse the field with 400, so the
    // game sends it only after health reports auto_chat as the JSON literal true.
    public const AUTO_CHAT = true;

    // This server accepts dialogue.compliance "obey" on a direct player line (the chat's Cheat Mode) and tells the
    // NPC to go along with it using only the actions offered on that turn. Health reports it as player_compliance.
    public const PLAYER_COMPLIANCE = true;

    // This server answers POST npc/hypnosis: the chat's Hypnosis rewrites the addressed NPC's personality, speech style and goals
    // as a new profile revision, and its Undo restores the one before. Health reports it as npc_hypnosis.
    public const NPC_HYPNOSIS = true;

    // This server accepts smart_wait {"text"} on a finished, identified time.skip wait, and a narrator checkpoint
    // generate with smart_wait {"request_id"} that has the selected private narrator tell only the player of it.
    // Older servers refuse both with 400, so the game sends them only after health reports smart_wait as true.
    public const SMART_WAIT = true;

    // This server answers music/perform, the chat's Perform mode: the player names a topic and their character performs
    // the song the bard pipeline writes. Older servers answer 404, so the game offers the mode only after health
    // reports player_song as true.
    public const PLAYER_SONG = true;

    // This server accepts dialogue.event_comment: one nearby NPC's comment on a player level-up, learned shout or
    // Word of Power, or bleedout, gated by dialogue.event_comments.*. Older servers refuse the type, so the game
    // asks only after health reports event_comments as true.
    public const EVENT_COMMENTS = true;

    // This server accepts dialogue.event_comment with candidates (up to 8 NPCs) and details, and picks the speaker
    // itself (EventCommentSpeaker). Health reports it as event_comment_candidates and lists the events it comments on
    // as event_comment_types, so the game holds only those.
    public const EVENT_COMMENT_CANDIDATES = true;

    // On a direct line that carries take_held_item and held_item, this server tells the NPC what the player holds,
    // offers take_held_item and publishes the captured reference (TakeHeldItemAction). Health reports it as take_held_item.
    public const TAKE_HELD_ITEM = true;

    // This server answers GET /api/v1/speech/open-mic with the open mic settings, and speech/transcribe counts
    // X-Chim-Input-Source "open_mic" against its per-minute cap. Health reports it as open_mic; the game keeps open
    // mic off against a server that does not.
    public const OPEN_MIC = true;

    // This server installs plugins from the game mod: POST plugins/sync, the uploads and the install (sync protocol 1).
    public const PLUGIN_SYNC = true;

    // This server imports loose Data/CHIM/ CSV and JSON packs automatically: POST imports/sync and POST imports/upload.
    public const CSV_AUTO_IMPORT = true;

    // The plugin.* pushes on /rpc, dialogue.plugin_turn, the narrator "plugin" trigger,
    // POST plugins/action-result and plugins/override, and plugins.status pushes on the game socket.
    public const PLUGIN_GAME = true;


    // A build file larger than this is not a build description and is not read.
    private const MAX_FILE_BYTES = 4096;
    // Letters, digits and . _ + - only, so the text is safe in logs and in Papyrus.
    private const VERSION_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$/D';

    /**
     * Returns the running build's version, or "unknown". The small build file is read on each call,
     * so a new stamp shows on the next health request without a restart.
     */
    public static function version(): string
    {
        return self::readVersion(self::BUILD_FILE);
    }

    /**
     * Reads the version from $file. A missing file means no stamped build, so "unknown" is
     * returned quietly; a file that exists but cannot be used is logged and also gives "unknown".
     * At most one byte past the limit is read, and PHP's own warning is silenced, so a file being
     * replaced or one the web server may not read never prints into the health answer.
     */
    public static function readVersion(string $file): string
    {
        if (!is_file($file)) {
            return self::UNKNOWN_VERSION;
        }
        $text = @file_get_contents($file, false, null, 0, self::MAX_FILE_BYTES + 1);
        $data = is_string($text) && strlen($text) <= self::MAX_FILE_BYTES ? json_decode($text, true) : null;
        $version = is_array($data) ? ($data['version'] ?? null) : null;
        if (!is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1) {
            Logger::log(Logger::WARN, 'ServerBuild', 'server_build_file_unusable file=' . basename($file));
            return self::UNKNOWN_VERSION;
        }

        return $version;
    }

    /**
     * Returns the fields GET /api/v1/health adds next to "status".
     *
     * @return array{server: array{version: string, product_version: string, protocol: int, min_client_protocol: int, capabilities: array{actor_power_observation: bool, combat_bark: bool, director_scene_notes: bool, director_scene: bool, director_scene_sleep: bool, nearby_equipped_items: bool, npc_perception: bool, scene_observation: bool, nearby_actor_factions: bool, dialogue_target_equipment: bool, inline_narration_parts: bool, inline_narration_part_receipts: bool, narrator_sync_authored: bool, action_receipts: bool, inspect_surroundings: bool, check_inventory: bool, check_inventory_detail: bool, end_conversation: bool, sheathe_weapon: bool, come_closer: bool, equip_gear: bool, remove_gear: bool, toast: bool, forgive_crime: bool, open_inventory: bool, accept_gift: bool, add_bounty: bool, pay_bounty: bool, training: bool, arrest_player: bool, consume: bool, give_gold_to: bool, give_item_to: bool, use_soulgaze: bool, follow_actor: bool, cast_spell: bool, take_gold_from_player: bool, rent_room: bool, hire_carriage: bool, hire_ferry: bool, make_follower: bool, return_back_home: bool, seat_outcomes: bool, group_orders: bool, sleep_orders: bool, interact_compositions: bool, interact_plan: bool, time_skip_nearby: bool, npc_auto_greeting: bool, continue_speaking: bool, continue_scene_note: bool, chat_delivery_extras: bool, auto_chat: bool, auto_chat_suggestions: bool, player_compliance: bool, npc_hypnosis: bool, smart_wait: bool, narrator_skip_status: bool, narrator_cancel: bool, narrator_retire: bool, narrator_triggers: bool, narrator_books: bool, narrator_prompt_texts: bool, narrator_group: bool, narrator_automatic_speaker: bool, event_comments: bool, event_comment_candidates: bool, event_comment_types: list<string>, plugin_turn_requests: bool, take_held_item: bool, open_mic: bool, plugin_sync: bool, plugin_game: bool, narrator_actions: bool, narrator_npc_actions: bool}}}
     */
    public static function healthFields(): array
    {
        return [
            'server' => [
                'version' => self::version(),
                'product_version' => self::PRODUCT_VERSION,
                'protocol' => self::PROTOCOL,
                'min_client_protocol' => self::MIN_CLIENT_PROTOCOL,
                'capabilities' => [
                    'actor_power_observation' => self::ACTOR_POWER_OBSERVATION,
                    'combat_bark' => self::COMBAT_BARK,
                    // Combat actions decided before the reply, from the player's line (CombatDecision).
                    'combat_decide_first' => true,
                    'director_scene_notes' => self::DIRECTOR_SCENE_NOTES,
                    'director_scene' => self::DIRECTOR_SCENE,
                    'multichat' => true,
                    'conversation_scopes_v2' => true,
                    'conversation_settings' => true,
                    'director_scene_sleep' => self::DIRECTOR_SCENE_SLEEP,
                    'nearby_equipped_items' => self::NEARBY_EQUIPPED_ITEMS,
                    'npc_perception' => self::NPC_PERCEPTION,
                    'scene_observation' => self::SCENE_OBSERVATION,
                    'nearby_actor_factions' => self::NEARBY_ACTOR_FACTIONS,
                    'dialogue_target_equipment' => self::DIALOGUE_TARGET_EQUIPMENT,
                    'inline_narration_parts' => self::INLINE_NARRATION_PARTS,
                    'inline_narration_part_receipts' => self::INLINE_NARRATION_PART_RECEIPTS,
                    'narrator_sync_authored' => true,
                    'action_receipts' => self::ACTION_RECEIPTS,
                    'inspect_surroundings' => self::INSPECT_SURROUNDINGS,
                    'check_inventory' => self::CHECK_INVENTORY,
                    'check_inventory_detail' => self::CHECK_INVENTORY_DETAIL,
                    'end_conversation' => self::END_CONVERSATION,
                    'sheathe_weapon' => self::SHEATHE_WEAPON,
                    'come_closer' => self::COME_CLOSER,
                    'equip_gear' => self::EQUIP_GEAR,
                    'remove_gear' => true,
                    'toast' => self::TOAST,
                    'forgive_crime' => self::FORGIVE_CRIME,
                    'open_inventory' => self::OPEN_INVENTORY,
                    'accept_gift' => self::ACCEPT_GIFT,
                    'add_bounty' => self::ADD_BOUNTY,
                    'pay_bounty' => self::PAY_BOUNTY,
                    'training' => self::TRAINING,
                    'arrest_player' => self::ARREST_PLAYER,
                    'consume' => self::CONSUME,
                    'give_gold_to' => self::GIVE_GOLD_TO,
                    'give_item_to' => self::GIVE_ITEM_TO,
                    'use_soulgaze' => self::USE_SOULGAZE,
                    'follow_actor' => self::FOLLOW_ACTOR,
                    'cast_spell' => self::CAST_SPELL,
                    'take_gold_from_player' => self::TAKE_GOLD_FROM_PLAYER,
                    'rent_room' => self::RENT_ROOM,
                    'hire_carriage' => self::HIRE_CARRIAGE,
                    'hire_ferry' => self::HIRE_FERRY,
                    'make_follower' => self::MAKE_FOLLOWER,
                    'return_back_home' => self::RETURN_BACK_HOME,
                    'seat_outcomes' => self::SEAT_OUTCOMES,
                    'group_orders' => self::GROUP_ORDERS,
                    'sleep_orders' => self::SLEEP_ORDERS,
                    'interact_compositions' => self::INTERACT_COMPOSITIONS,
                    'interact_plan' => self::INTERACT_PLAN,
                    'time_skip_nearby' => self::TIME_SKIP_NEARBY,
                    'npc_auto_greeting' => self::NPC_GREETING,
                    'continue_speaking' => self::CONTINUE_SPEAKING,
                    'continue_scene_note' => self::CONTINUE_SCENE_NOTE,
                    'chat_delivery_extras' => self::CHAT_DELIVERY_EXTRAS,
                    'auto_chat' => self::AUTO_CHAT,
                    'auto_chat_suggestions' => true,
                    'player_compliance' => self::PLAYER_COMPLIANCE,
                    'npc_hypnosis' => self::NPC_HYPNOSIS,
                    'smart_wait' => self::SMART_WAIT,
                    'player_song' => self::PLAYER_SONG,
                    // The private narrator's checkpoint route (NarratorCheckpoints): skipped trigger answers, cancel, retire,
                    // the welcome/random/bored triggers and quest fallback, book reading and summaries, and the prompt texts.
                    'narrator_skip_status' => true,
                    'narrator_cancel' => true,
                    'narrator_retire' => true,
                    'narrator_triggers' => true,
                    'narrator_books' => true,
                    'narrator_prompt_texts' => true,
                    // A line to the whole narrator chorus: the route action and group turns (NarratorCheckpoints).
                    'narrator_group' => true,
                    // speaker_choice on automatic narrator comments and books: a chorus member may make them (NarratorCheckpoints).
                    'narrator_automatic_speaker' => true,
                    'event_comments' => self::EVENT_COMMENTS,
                    'plugin_turn_requests' => self::PLUGIN_TURN_REQUESTS,
                    'event_comment_candidates' => self::EVENT_COMMENT_CANDIDATES,
                    'event_comment_types' => EventCommentCatalog::ids(),
                    'take_held_item' => self::TAKE_HELD_ITEM,
                    'open_mic' => self::OPEN_MIC,
                    'plugin_sync' => self::PLUGIN_SYNC,
                    'csv_auto_import' => self::CSV_AUTO_IMPORT,
                    'plugin_game' => self::PLUGIN_GAME,
                    // The in-game distro assistant (api/v1/assistant/game.php): its target, turns, audio and cancel.
                    'distro_assistant' => true,
                    // The assistant's game answer may carry one narrator action the plugin runs (game_actions on assistant/game).
                    'assistant_game_actions' => true,
                    // The assistant's game answer may carry console commands the plugin runs (console on assistant/game).
                    'assistant_console' => true,
                    // A queued assistant turn may first send a "waiting" message (progress on assistant/game).
                    'assistant_progress' => true,
                    // An action added after F39 is advertised from its ActionDefinitions entry. Keys above win.
                ] + ActionDefinitions::capabilities(),
                // The assistant's fixed switches and display name; health opens no database.
                'assistant' => AssistantSettings::publicPart(),
            ],
        ];
    }
}
