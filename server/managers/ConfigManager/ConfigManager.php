<?php

/**
 * Owns the persisted behaviour settings: their types, defaults, validation, and where each one applies.
 *
 * Settings have dotted keys grouped by their first part (player., context.,
 * memory., minime., stt., tts.). Each one is declared once in SETTINGS, with the levels
 * where it may be set:
 *
 * - global: core_config_setting, or the default when nothing is stored;
 * - profile: the "settings" object of a profile's metadata;
 * - npc: the "settings" object of an NPC's metadata.
 *
 * The value that applies to an NPC is the first one found among its own
 * value, its assigned profile, NPC defaults, the stored global value and the
 * default, skipping the levels the setting does not have.
 * dialogue.private_thoughts.enabled is the exception: an exact JSON boolean
 * on the NPC, then on the named profile assigned to that NPC, then Global, then off.
 */

declare(strict_types=1);

namespace Chim\Managers\ConfigManager;

use Chim\Core\DbManager\Dao\ConfigSettingDAO;
use Chim\Core\DbManager\Dao\ContextEventDAO;
use Chim\Core\DbManager\Database;
use Chim\Core\Entities\System\BglEnrollment;
use Chim\Core\Entities\System\ConfigSetting;
use Chim\Core\Entities\System\Playthrough;
use Chim\Core\Entities\System\LlmConnector;
use Chim\Core\Entities\System\Npc;
use Chim\Core\Entities\System\NpcDynamicBiography;
use Chim\Core\Entities\System\Profile;
use Chim\Drivers\Llm\LLMWrapper;
use Chim\Drivers\Tts\Audio\VoiceFilterCatalog;
use Chim\Lib\Logger;
use Chim\Lib\PronunciationDictionary;
use Chim\Managers\BglManager\BglJobs;
use Chim\Managers\CharacterManager\NpcDialogueModel;
use Chim\Managers\ContextManager\EventCommentCatalog;
use Chim\Managers\WorldManager\WorldManager;
use InvalidArgumentException;
use Throwable;

final class ConfigManager
{
    public const LLM_DEFAULT = 'llm.background.default_connector_id';
    public const SINGLE_MODEL_MODE = 'llm.single_model_mode';
    public const CONVERSATION_MODE = 'llm.conversation_mode';
    // Ordinary NPC, profile, NPC defaults and Global switch. Off leaves Rotate on Standard.
    public const DIALOGUE_CONNECTOR_ROTATE = 'dialogue.connector.rotate';
    public const LLM_DECISIONS = 'llm.decisions_connector_id';
    // Interact (managers/InteractManager): the power, the free-text planner, its reach, plan size, NPC reaction and rate.
    public const INTERACT_FREETEXT = 'interact.freetext';
    public const INTERACT_MAX_RANGE = 'interact.max_range';
    public const INTERACT_MAX_STEPS = 'interact.max_steps';
    public const INTERACT_NPC_REACTION = 'interact.npc_reaction';
    public const INTERACT_RATE_PER_MINUTE = 'interact.rate_per_minute';
    public const LLM_DIRECTOR = 'llm.director_connector_id';
    public const LLM_CHARACTER = 'llm.character_connector_id';
    public const LLM_PLAYER_RESPEECH = 'llm.player_respeech_connector_id';
    // The model that writes a chat Auto Chat line (PlayerGhostwrite). Inherits like player respeech.
    public const LLM_PLAYER_AUTO_CHAT = 'llm.player_auto_chat_connector_id';
    // Optional size rows on the connectors page. This build stores them and does not route tasks through them.
    public const LLM_BACKGROUND_SMALL = 'llm.background.small_connector_id';
    public const LLM_BACKGROUND_LARGE = 'llm.background.large_connector_id';
    public const LLM_ROUTING_KEYS = [self::LLM_DEFAULT, self::LLM_DECISIONS, self::LLM_CHARACTER, self::LLM_PLAYER_RESPEECH, self::LLM_PLAYER_AUTO_CHAT];
    public const SPEECH_TARGET_CONNECTOR_ID = 'speech.target_connector_id';
    // Dialogue fallback (LLMFailover): the Global chat connector an NPC reply tries once when its profile names
    // none, and how long the first attempt may take to send its first words while a fallback exists.
    public const DIALOGUE_FALLBACK_CONNECTOR_ID = 'llm.dialogue_fallback_connector_id';
    public const DIALOGUE_FIRST_TEXT_SECONDS = 'llm.dialogue_first_text_seconds';
    // The prompt size Quickstart last applied; it only labels the preset, the settings it wrote decide the prompt.
    public const QUICKSTART_PROMPT_SIZE = 'quickstart.prompt_size';
    // Chat connector two-step action resolution asks when the decision model choice cannot answer.
    public const ACTION_RESOLUTION_CHAT_CONNECTOR_ID = 'llm.action_fallback_connector_id';
    // When on, two-step action resolution asks only that chat connector and skips the decision choice.
    public const ACTION_RESOLUTION_CHAT_ALWAYS = 'llm.action_fallback_always';
    // When on, the action resolver drops people, items and places the turn does not name (ActionOptionPruning).
    public const ACTION_OPTION_PRUNING = 'llm.action_option_pruning';
    // Typed choices (DecisionManager): the switch, the whole-call time limit and the lowest accepted top probability.
    public const DECISIONS_ENABLED = 'decisions.enabled';
    public const DECISIONS_CONFIDENCE_FLOOR = 'decisions.confidence_floor';
    // Scene classification (SceneClassifier): both decisions.enabled and scene.classifier.enabled must be on.
    public const SCENE_CLASSIFIER_ENABLED = 'scene.classifier.enabled';
    public const SCENE_CLASSIFIER_CONNECTOR_ID = 'scene.classifier.connector_id';
    // How long a scene mood lasts after its reply while the player stays in the same place, in game minutes.
    public const SCENE_MOOD_EXPIRY_MINUTES = 'scene.mood.expiry_minutes';
    // Followed by a SceneClassifier genre: the user's instructions added to the prompt while that mood holds.
    public const SCENE_MOOD_INSTRUCTIONS_PREFIX = 'scene.mood.instructions.';
    public const SCENE_MOOD_CHILL_DEFAULT = 'NPCs tend to pick up and enjoy the food and drink that is around them and visible, '
        . 'because the scene calls for it.';

    public const PLAYER_RESPEECH = 'player.respeech';

    public const PLAYER_RESPEECH_STAGE_DIRECTIONS = 'player.respeech_stage_directions';
    // Lets a chat Auto Chat line replace the player's instruction with a generated player line (PlayerGhostwrite).
    public const PLAYER_AUTO_CHAT = 'player.auto_chat';
    // Spectator mode: NPCs act as if the player were not there. The chat menu's Spectator switch sets it.
    public const PLAYER_SPECTATOR = 'player.spectator';

    public const PLAYER_TTS = 'player.tts';
    public const PLAYER_INPUT_ASTERISKS = 'player.input_asterisks';
    public const PLAYER_TTS_CONNECTOR_ID = 'player.tts_connector_id';
    public const PLAYER_VOICE_ID = 'player.voice_id';
    // The voice filter for the player's own synthesized lines; none (Off) sends the dry voice.
    public const PLAYER_TTS_FILTER_PRESET = 'player.tts_filter_preset';
    // Voices the player's vanilla dialogue-menu choices (PlayerMenuVoice); needs player.tts too.
    public const PLAYER_MENU_VOICE = 'player.menu_voice';
    public const PLAYER_MENU_VOICE_MODE = 'player.menu_voice_mode';
    public const PLAYER_MENU_VOICE_WAIT = 'player.menu_voice_wait';
    public const PLAYER_MENU_VOICE_SKIP_GOODBYE = 'player.menu_voice_skip_goodbye';
    public const PLAYER_MENU_VOICE_COLD_WAIT_MS = 'player.menu_voice_cold_wait_ms';
    // Voices game dialogue lines that have no voice file with the speaking NPC's own TTS voice (SilentLineVoice).
    public const NPC_SILENT_VOICE = 'npc.silent_voice';
    public const NPC_SILENT_VOICE_SCOPE = 'npc.silent_voice_scope';
    public const NPC_SILENT_VOICE_COLD_WAIT_MS = 'npc.silent_voice_cold_wait_ms';
    public const NPC_SILENT_VOICE_HOLD_NEXT_CHOICE = 'npc.silent_voice_hold_next_choice';
    public const MUSIC_CONNECTOR_ID = 'music.connector_id';
    public const DIALOGUE_REPLY_LANGUAGE = 'dialogue.reply_language';
    public const DIALOGUE_REPLY_LANGUAGE_FROM_VOICE = 'dialogue.reply_language_from_voice';
    public const DIALOGUE_REPLY_WORD_TARGET = 'dialogue.reply_word_target';
    public const DIALOGUE_ROLEPLAY_GUIDANCE = 'dialogue.roleplay_guidance';
    // This NPC's own guidance. Absent or invalid keeps dialogue.roleplay_guidance, including a blank that suppresses it.
    public const DIALOGUE_NPC_ROLEPLAY_GUIDANCE = 'dialogue.npc_roleplay_guidance';
    // PrivateThoughts::SETTING. Exact JSON boolean only: the NPC, then its assigned named profile, then Global (see isExactLayeredFlag()).
    public const DIALOGUE_PRIVATE_THOUGHTS_ENABLED = 'dialogue.private_thoughts.enabled';
    public const DIALOGUE_COMPACT_PROMPT_INFO = 'dialogue.compact_prompt_info';
    public const DIALOGUE_ACTIONS_FAMILY_LINES = 'dialogue.actions.family_lines';
    // The emotion words an NPC reply may use; an empty list leaves the choice to the model, as without the setting.
    public const DIALOGUE_EMOTIONS = 'dialogue.emotions';
    private const MAX_DIALOGUE_EMOTIONS = 32;
    private const DIALOGUE_EMOTION_REGEX = '^[a-z][a-z_-]{0,31}(?![\s\S])';
    // Inline narration parts for an NPC's ordinary direct answer, read only when the game opts in on that request (InlineNarration).
    public const INLINE_NARRATION_MODE = 'dialogue.inline_narration.mode';
    public const INLINE_NARRATION_MODES = ['disabled', 'text_only', 'npc', 'narrator'];
    public const INLINE_NARRATION_STRIP_NPC_MARKS = 'dialogue.inline_narration.strip_npc_marks';
    public const INLINE_NARRATION_PRESERVE_IN_CONTEXT = 'dialogue.inline_narration.preserve_in_context';
    // Turn selection uses the decision connector only. A missing override follows Decisions.
    public const TURN_CONNECTOR = 'conversations.connector_id';
    // Lets the decision model have a reply cut in over the line before it, or start over its last words. Off, it never picks that timing.
    public const CONVERSATIONS_INTERRUPT = 'conversations.interrupt';
    public const CONVERSATIONS_OVERLAP_ENABLED = 'conversations.overlap_enabled';
    // Follow-ups speak to the NPC they answer; read when an exchange opens, off leaves routing as without it.
    public const RECHAT_STRICT_REPLY = 'dialogue.rechat.strict_reply';
    // Profile-only permission for a Rechat continuation to list Go To Sleep or Toast. Default false.
    // The donor catalog types RECHAT_ALLOW_ACTIONS as Profile scope and does not add an NPC scope.
    // The donor seed stores allow_actions on. This default stays false: an unset profile is speech-only.
    // The responder's assigned profile, else NPC defaults. NPC metadata and a
    // global row cannot turn it on. It is read from the database when that continuation is generated
    // and again before its receipt, past the request's profile and NPC cache. The follow-up budget
    // stays frozen on the root, the first answering NPC. Off keeps the continuation speech-only
    // even when the game sends sleep_orders, toast and action_receipts.
    public const RECHAT_ALLOW_ACTIONS = 'dialogue.rechat.allow_actions';
    // Sentiments, the feelings of an NPC toward the player: on by default, can be turned off per profile or NPC.
    public const SENTIMENTS_ENABLED = 'sentiments.enabled';
    // Decision connector of the sentiments worker. Empty uses the Decisions connector; Off (0) asks no model.
    public const SENTIMENTS_CONNECTOR_ID = 'sentiments.connector_id';
    // Sentiment numbers an NPC, a profile or Global can tune (SentimentParameters reads them).
    public const SENTIMENTS_REACTION_STRENGTH = 'sentiments.reaction_strength';
    public const SENTIMENTS_MIN_REACTION = 'sentiments.min_reaction';
    public const SENTIMENTS_FADE_DAYS = 'sentiments.fade_days';
    public const SENTIMENTS_PROMPT_MIN_FEELING = 'sentiments.prompt_min_feeling';
    public const SENTIMENTS_PROMPT_FEELINGS = 'sentiments.prompt_feelings';
    // Pace and cost of the sentiments worker, Global only.
    public const SENTIMENTS_EVALUATIONS_PER_PASS = 'sentiments.evaluations_per_pass';
    public const SENTIMENTS_REQUESTS_PER_HOUR = 'sentiments.requests_per_hour';
    public const SENTIMENTS_BACKFILL = 'sentiments.backfill';
    public const SENTIMENTS_BACKFILL_DAYS = 'sentiments.backfill_days';
    // In-game days a load (or a save made earlier than recorded events) must go back before what it removes is kept as a timeline branch.
    public const TIMELINE_ROLLBACK_PROMPT_DAYS = 'timeline.rollback_prompt_days';
    // How many unanswered timeline branches each playthrough keeps before the oldest are purged; kept ones stay.
    public const TIMELINE_KEPT_BRANCHES = 'timeline.kept_branches';
    // Percent chance of a follower's after-fight comment; 0 turns them off.
    public const COMPANION_COMMENTS_CHANCE = 'dialogue.companion_comments.chance';
    // Game events a nearby NPC may comment on, read for the speaking NPC; [] (the default) comments on none.
    public const EVENT_COMMENTS_TYPES = 'dialogue.event_comments.types';
    // How readily the speaking NPC comments: 50 keeps each event's chance, 0 silences it, 100 doubles the chance.
    public const EVENT_COMMENTS_CHANCE = 'dialogue.event_comments.chance';
    // The game events dialogue.event_comments.types may list, with the labels the settings page shows.
    public const EVENT_COMMENT_TYPES = EventCommentCatalog::NPC_SELECTABLE;
    // Per-event chance and cooldown overrides, keyed by event; an event left out uses EventCommentCatalog's defaults.
    // Every selectable event, the default of dialogue.event_comments.types.
    public const EVENT_COMMENT_DEFAULT_TYPES = ['mighty_kill', 'shout_learned', 'dragon_soul', 'level_up', 'bleedout', 'woke_up',
        'fast_travel_arrival', 'location_entered', 'lockpick', 'grab_item'];
    public const EVENT_COMMENTS_RULES = 'dialogue.event_comments.rules';
    // The longest cooldown one game event comment may have: a day.
    public const MAX_EVENT_COMMENT_COOLDOWN = 86400;
    // Seconds after an NPC's event comment before the same NPC may give another one.
    public const EVENT_COMMENTS_NPC_COOLDOWN_SECONDS = 'dialogue.event_comments.npc_cooldown_seconds';
    // Seconds between two unprompted lines (post-combat and event comments, bored lines) in one playthrough.
    public const UNPROMPTED_MIN_GAP_SECONDS = 'dialogue.unprompted.min_gap_seconds';
    // Most unprompted lines admitted in any 10 minutes of one playthrough; 0 sets no cap.
    public const UNPROMPTED_MAX_PER_10_MINUTES = 'dialogue.unprompted.max_per_10_minutes';
    // Percent chance a follower adds one remark to two NPCs' conversation it overheard; 0 turns remarks off.
    public const INTERJECTIONS_CHANCE = 'dialogue.interjections.chance';
    // Whether the speaking NPC may shout combat barks; Off skips the bark before anything is stored or a model is called.
    public const COMBAT_BARKS_ENABLED = 'dialogue.combat_barks.enabled';
    // Seconds between admitted combat barks of one playthrough, read for the speaking NPC.
    public const COMBAT_BARK_COOLDOWN_SECONDS = 'dialogue.combat_barks.cooldown_seconds';
    // Percent chance an idle check lets an NPC's bored line go ahead (BoredEventGate); 0, the default, never does and calls no provider.
    public const BORED_EVENT_CHANCE = 'dialogue.bored_event.chance';
    // Off by default. An NPC value replaces the profile, so explicit Off stays off.
    public const AUTO_GREETING_ENABLED = 'dialogue.auto_greeting.enabled';
    public const BOOK_COMMENTS_ENABLED = 'book.comments_enabled';
    public const OGHMA_ENABLED = 'oghma.enabled';
    public const OGHMA_MAX_ARTICLES = 'oghma.max_articles';
    // Empty means native matching only. Asked only for an eligible unmatched explicit lore question, for a fixed 2500 ms.
    public const OGHMA_ROUTING_CONNECTOR_ID = 'oghma.routing_connector_id';
    // Off by default; on, the topic named like the current location, then like its hold, follows the line's topics.
    public const OGHMA_FORCE_LOCATION = 'oghma.force_location';
    // Off by default; on, the topic of the NPC's own stored race follows the line's and forced location topics.
    public const OGHMA_FORCE_RACE = 'oghma.force_race';
    // Dynamic Oghma: whether watched quest milestones are tracked and append to articles, and whether those appends only record.
    public const OGHMA_UPDATES_ENABLED = 'oghma.updates.enabled';
    public const OGHMA_UPDATES_SHADOW = 'oghma.updates.shadow';
    // Gameplay Dynamic Oghma: who-knows-whom name tags, witnessed facts and rumors written from play (OghmaGameplayRules).
    public const OGHMA_GAMEPLAY_ENABLED = 'oghma.gameplay.enabled';
    public const OGHMA_GAMEPLAY_SHADOW = 'oghma.gameplay.shadow';
    public const OGHMA_GAMEPLAY_KNOWS_ENABLED = 'oghma.gameplay.knows.enabled';
    public const OGHMA_GAMEPLAY_KNOWS_TALK_DAYS = 'oghma.gameplay.knows.talk_days';
    public const OGHMA_GAMEPLAY_KNOWS_PARTY_DAYS = 'oghma.gameplay.knows.party_days';
    public const OGHMA_GAMEPLAY_KNOWS_BGL_COUNTS = 'oghma.gameplay.knows.bgl_counts';
    public const OGHMA_GAMEPLAY_KNOWS_MAX_NAMES = 'oghma.gameplay.knows.max_names_per_level';
    public const OGHMA_GAMEPLAY_FACTS_DEATHS = 'oghma.gameplay.facts.deaths';
    public const OGHMA_GAMEPLAY_FACTS_MURDER = 'oghma.gameplay.facts.crime_murder';
    public const OGHMA_GAMEPLAY_FACTS_ASSAULT = 'oghma.gameplay.facts.crime_assault';
    public const OGHMA_GAMEPLAY_FACTS_THEFT = 'oghma.gameplay.facts.crime_theft';
    public const OGHMA_GAMEPLAY_FACTS_PICKPOCKET = 'oghma.gameplay.facts.crime_pickpocket';
    public const OGHMA_GAMEPLAY_FACTS_PLACE_ARTICLES = 'oghma.gameplay.facts.place_articles';
    public const OGHMA_GAMEPLAY_FACTS_MAX_PER_DAY = 'oghma.gameplay.facts.max_per_article_day';
    public const OGHMA_GAMEPLAY_RUMORS_ENABLED = 'oghma.gameplay.rumors.enabled';
    public const OGHMA_GAMEPLAY_RUMORS_HOLD_DAYS = 'oghma.gameplay.rumors.hold_days';
    public const OGHMA_GAMEPLAY_RUMORS_FACTION_DAYS = 'oghma.gameplay.rumors.faction_days';
    public const OGHMA_GAMEPLAY_RUMORS_NEIGHBOUR_DAYS = 'oghma.gameplay.rumors.neighbour_days';
    public const OGHMA_GAMEPLAY_RUMORS_COMMON_DAYS = 'oghma.gameplay.rumors.common_days';
    public const OGHMA_GAMEPLAY_RUMORS_IN_PROMPT = 'oghma.gameplay.rumors.in_prompt';
    public const OGHMA_GAMEPLAY_RUMORS_MAX_AGE_DAYS = 'oghma.gameplay.rumors.max_age_days';
    public const OGHMA_GAMEPLAY_RUMORS_JUDGE = 'oghma.gameplay.rumors.judge';
    public const OGHMA_GAMEPLAY_RUMORS_LIFETIME_MINOR = 'oghma.gameplay.rumors.lifetime.minor';
    public const OGHMA_GAMEPLAY_RUMORS_LIFETIME_NOTABLE = 'oghma.gameplay.rumors.lifetime.notable';
    public const OGHMA_GAMEPLAY_RUMORS_LIFETIME_MAJOR = 'oghma.gameplay.rumors.lifetime.major';
    public const OGHMA_GAMEPLAY_RUMORS_LIFETIME_LEGENDARY = 'oghma.gameplay.rumors.lifetime.legendary';
    public const OGHMA_GAMEPLAY_RUMORS_REACH_MINOR = 'oghma.gameplay.rumors.reach.minor';
    public const OGHMA_GAMEPLAY_RUMORS_REACH_NOTABLE = 'oghma.gameplay.rumors.reach.notable';
    public const OGHMA_GAMEPLAY_RUMORS_REACH_MAJOR = 'oghma.gameplay.rumors.reach.major';
    public const OGHMA_GAMEPLAY_RUMORS_REACH_LEGENDARY = 'oghma.gameplay.rumors.reach.legendary';
    public const OGHMA_GAMEPLAY_RUMORS_LEGENDARY_LORE = 'oghma.gameplay.rumors.legendary_lore';
    public const OGHMA_GAMEPLAY_RUMORS_RETIRE_AFTER_DAYS = 'oghma.gameplay.rumors.retire_after_days';
    public const OGHMA_GAMEPLAY_RUMORS_THRESHOLD_NOTABLE = 'oghma.gameplay.rumors.threshold.notable';
    public const OGHMA_GAMEPLAY_RUMORS_THRESHOLD_MAJOR = 'oghma.gameplay.rumors.threshold.major';
    public const OGHMA_GAMEPLAY_RUMORS_THRESHOLD_LEGENDARY = 'oghma.gameplay.rumors.threshold.legendary';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_DEATH = 'oghma.gameplay.rumors.points.death';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_MURDER = 'oghma.gameplay.rumors.points.murder';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_CRIME = 'oghma.gameplay.rumors.points.crime';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_ASSAULT = 'oghma.gameplay.rumors.points.assault';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_FIGHT = 'oghma.gameplay.rumors.points.fight';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_FOLLOWER = 'oghma.gameplay.rumors.points.follower';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_FAMOUS = 'oghma.gameplay.rumors.points.famous';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_SETTLEMENT = 'oghma.gameplay.rumors.points.settlement';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_WITNESSED = 'oghma.gameplay.rumors.points.witnessed';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_CROWD = 'oghma.gameplay.rumors.points.crowd';
    public const OGHMA_GAMEPLAY_RUMORS_CROWD_SIZE = 'oghma.gameplay.rumors.crowd_size';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_BOUNTY = 'oghma.gameplay.rumors.points.bounty';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_BIG_BOUNTY = 'oghma.gameplay.rumors.points.big_bounty';
    public const OGHMA_GAMEPLAY_RUMORS_BOUNTY = 'oghma.gameplay.rumors.bounty';
    public const OGHMA_GAMEPLAY_RUMORS_BIG_BOUNTY = 'oghma.gameplay.rumors.big_bounty';
    public const OGHMA_GAMEPLAY_RUMORS_GROUP_WINDOW_HOURS = 'oghma.gameplay.rumors.group.window_hours';
    public const OGHMA_GAMEPLAY_RUMORS_GROUP_MIN_DEATHS = 'oghma.gameplay.rumors.group.min_deaths';
    public const OGHMA_GAMEPLAY_RUMORS_SCANNER_ENABLED = 'oghma.gameplay.rumors.scanner.enabled';
    public const OGHMA_GAMEPLAY_RUMORS_SCANNER_MAX_LOG_CHARS = 'oghma.gameplay.rumors.scanner.max_log_chars';
    public const OGHMA_GAMEPLAY_RUMORS_SCANNER_MAX_PER_DAY = 'oghma.gameplay.rumors.scanner.max_per_day';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_EXTRA_DEATH = 'oghma.gameplay.rumors.points.extra_death';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_DRAGON_KILL = 'oghma.gameplay.rumors.points.dragon_kill';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_STRONGER_KILL = 'oghma.gameplay.rumors.points.stronger_kill';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_DRAGON_SOUL = 'oghma.gameplay.rumors.points.dragon_soul';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_SHOUT = 'oghma.gameplay.rumors.points.shout';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_TRANSFORM = 'oghma.gameplay.rumors.points.transform';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_REANIMATE = 'oghma.gameplay.rumors.points.reanimate';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_JARL_CHANGE = 'oghma.gameplay.rumors.points.jarl_change';
    public const OGHMA_GAMEPLAY_RUMORS_POINTS_HOLD_SIDE = 'oghma.gameplay.rumors.points.hold_side';
    // Rumor settings whose values must rise in this order; set() refuses a value that breaks it.
    private const OGHMA_GAMEPLAY_RUMORS_ASCENDING = [
        [self::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_NOTABLE, self::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_MAJOR, self::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_LEGENDARY],
        [self::OGHMA_GAMEPLAY_RUMORS_BOUNTY, self::OGHMA_GAMEPLAY_RUMORS_BIG_BOUNTY],
    ];
    public const OGHMA_GAMEPLAY_NPC_LEARNS = 'oghma.gameplay.npc.learns';
    public const OGHMA_GAMEPLAY_NPC_TRACKED = 'oghma.gameplay.npc.tracked';
    public const OGHMA_GAMEPLAY_WORKER_BATCH = 'oghma.gameplay.worker.batch';
    public const OGHMA_GAMEPLAY_BGL_ENABLED = 'oghma.gameplay.bgl.enabled';
    public const OGHMA_GAMEPLAY_BGL_FACTS = 'oghma.gameplay.bgl.facts';
    public const OGHMA_GAMEPLAY_BGL_LETTERS = 'oghma.gameplay.bgl.letters';
    public const OGHMA_GAMEPLAY_LORE_ENABLED = 'oghma.gameplay.lore.enabled';
    public const OGHMA_GAMEPLAY_LORE_PER_LINE = 'oghma.gameplay.lore.per_line';
    public const OGHMA_GAMEPLAY_PLACES_DISCOVERED = 'oghma.gameplay.places.discovered';
    public const OGHMA_GAMEPLAY_BOOKS_ENABLED = 'oghma.gameplay.books.enabled';
    public const OGHMA_GAMEPLAY_BOOKS_TOPICS_PER_BOOK = 'oghma.gameplay.books.topics_per_book';
    public const OGHMA_GAMEPLAY_FOLLOWERS_ENABLED = 'oghma.gameplay.followers.enabled';
    public const BOOK_PASSAGES_BEFORE_COMMENT = 'book.passages_before_comment';
    public const DEFAULT_BOOK_PASSAGES_BEFORE_COMMENT = 3;
    // Off by default; only an NPC's assigned named profile enables it (isNamedProfileConsent()). It never generates a diary entry.
    public const DIARY_PHYSICAL_ENABLED = 'diary.physical.enabled';
    public const DIARY_LATEST_CONTEXT_ENABLED = 'diary.latest_context.enabled';
    public const DIALOGUE_LANGUAGES = [
        'auto' => 'Automatic',
        'en' => 'English',
        'de' => 'German',
        'es' => 'Spanish',
        'fr' => 'French',
        'ja' => 'Japanese',
        'it' => 'Italian',
        'pt' => 'Portuguese',
        'pl' => 'Polish',
        'ru' => 'Russian',
        'zh' => 'Chinese (Mandarin)',
        'ko' => 'Korean',
    ];
    public const CONTEXT_MAX_EVENTS = 'context.max_events';
    public const CONTEXT_MAX_TOKENS = 'context.max_tokens';
    public const CONTEXT_HISTORY_MODE = 'context.history_mode';
    // standard: one message per line, the answering NPC's own lines as assistant JSON; compact: one narrative block.
    public const HISTORY_MODES = ['standard', 'compact'];
    // How far a rumor of a severity travels; RumorSeverity maps each to its rumor steps.
    public const RUMOR_REACHES = ['witnesses', 'hold', 'neighbours', 'skyrim'];
    private const RUMOR_REACH_LABELS = ['Witnesses', 'Hold', 'Neighbouring holds', 'All of Skyrim'];
    // Dates the history from its rows' game times: Markdown day and time headers inside the history, in either mode.
    public const CONTEXT_EXACT_TIMESTAMPS = 'context.exact_timestamps';
    // The Skyrim date and time at gamets 0; every written game date counts from it, the stored game times never change.
    public const CONTEXT_SKYRIM_START_DATE = 'context.skyrim_start_date';
    // Rough "how long ago" labels for the history, in the same places; context.exact_timestamps takes precedence.
    public const CONTEXT_ROUGH_TIMESTAMPS = 'context.rough_timestamps';
    /**
     * Boolean settings a pair write may replace only together, both keys at once.
     *
     * History keeps each member's global, profile and NPC scope. Runtime
     * readers are unchanged: exact timestamps still take precedence over rough ones.
     *
     * @var list<list<string>>
     */
    public const BOOLEAN_SETTING_PAIRS = [
        [self::CONTEXT_EXACT_TIMESTAMPS, self::CONTEXT_ROUGH_TIMESTAMPS],
        // The global quest mode must guard both switches so Watch only cannot become Live.
        [self::QUEST_VANILLA_ENABLED, self::QUEST_VANILLA_SHADOW],
    ];
    // Event types left out of the dialogue prompt's history only; capture, storage, memories and workers are unchanged.
    public const CONTEXT_HISTORY_EXCLUDED_EVENT_TYPES = 'context.history_excluded_event_types';
    // Ambient NPC-to-NPC kills (npc.action killed with ambient_combat true) left out of the prompt history only.
    public const CONTEXT_HIDE_AMBIENT_COMBAT = 'context.hide_ambient_combat';
    /** The built-in types a dialogue history admits that may be excluded; dialogue itself is protected. */
    public const HISTORY_EXCLUDABLE_EVENT_TYPES = [
        'ambient_dialogue', 'menu_dialogue', 'location', 'npc.action', 'player.action', 'book.read', 'time.skip', 'bgl.thought',
        'bgl.travel', 'bgl.diary', 'bgl.conversation', 'bgl.trade', 'editor.event',
    ];
    // A plugin's type is plugin.<plugin id>.<event name>, with ManifestReader's id (at most 64 characters) and
    // event-name grammar. One ASCII expression serves PHP and the JSON Schema: the lookahead bounds the id alone,
    // and (?![\s\S]) ends the match without accepting a final newline in either dialect.
    private const PLUGIN_EVENT_TYPE_REGEX = '^plugin\.(?=[a-z0-9-]{1,64}\.)[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}(?![\s\S])';
    private const MAX_HISTORY_EXCLUDED_EVENT_TYPES = 32;
    // Sections and character fields the dialogue prompt leaves out for the answering NPC; nothing else changes.
    public const CONTEXT_PROMPT_EXCLUDED_SECTIONS = 'context.prompt_excluded_sections';
    // Sections that were once excludable and no longer exist; a stored list naming one drops it on read.
    private const RETIRED_PROMPT_SECTIONS = [
        'character.skills',
        // Merged into quest_journal.
        'active_quests',
    ];
    /**
     * The optional prompt sections and fields that may be left out, with what each holds.
     * The answer format, action instructions, memories and history stay available.
     */
    public const PROMPT_EXCLUDABLE_SECTIONS = [
        'roleplay_instructions' => 'the shared roleplay preamble',
        'shared_roleplay_guidance' => 'the shared roleplay guidance for this NPC',
        'world' => 'location, place, interior, hold, weather, date and time',
        'world.location' => 'the named location',
        'world.place' => 'where the player stands relative to a place',
        'world.location_about' => 'the description of the location written on the Locations page',
        'world.location_look' => 'the stored look of the place',
        'world.interior' => 'whether the scene is indoors',
        'world.hold' => 'the hold',
        'world.weather' => 'the weather',
        'world.date' => 'the game date',
        'world.time' => 'the game time of day',
        'knowledge' => 'the lore selected for the prompt',
        'character.group' => "the group guidance of the NPC's profile",
        'character.basic_summary' => "the NPC's short description and biography",
        'character.personality' => "the NPC's personality",
        'character.appearance' => "the NPC's written appearance",
        'character.observed_appearance' => "the stored look of the NPC, apart from its written appearance",
        'character.in_sight' => 'what the NPC can see from its own eyes, from the game scan of its line of sight',
        'character.speech_style' => "the NPC's speech style",
        'character.equipment' => "the NPC's stored equipment, already left out while a current inventory is known",
        'character.identity' => "the NPC's sex and race",
        'character.activity' => 'what the NPC is doing',
        'character.condition' => "the NPC's health, stamina and magicka words",
        'character.spells' => "the NPC's stored spells",
        'character.listener_skills' => "the game's private reading of the NPC's own level and skills on a typed line",
        'character.occupation' => "the NPC's occupation",
        'character.home' => "the NPC's home, as set in Background Life",
        'character.groups' => 'the factions the game says the NPC belongs to',
        'character.goals' => "the NPC's goals",
        'character.recent_developments' => 'what has changed for the NPC lately, noted from its memories',
        'character.middle_term_memory' => "the NPC's recollections, keeping recalled memories",
        'attitude_to_player' => 'the feelings toward the player the NPC learned (Sentiments), when it weighs a group order',
        'player_background' => "the background the player wrote for their own character",
        'player_condition' => 'how the player looks, judged from the game when they spoke',
        'first_meeting' => 'the note that the NPC and the player have only just met',
        'player_identity' => "the player's race, sex and visible gear, read from the game",
        'player_identity.equipment' => "the player's visibly worn and wielded gear",
        'standing_orders' => 'lasting orders the player gave the NPC that it is still carrying out',
        'quest_journal' => "the player's quest journal, tracked quests first, for a follower who was with the player",
        'letter_correspondence' => 'letters the player and the NPC exchanged by courier and have not talked through yet',
        'task_reminders' => "the author's open reminders for the NPC on a direct line",
        'action_outcomes' => "what the game did with the NPC's recent actions, and actions it named that were never carried out",
        'current_quest' => 'the title and briefing of an active quest the author cast the NPC in',
        'quest_topics' => 'the authored topics of an active quest that the NPC gives, kept apart from current_quest',
        'inventory' => 'the current inventory, with its descriptions-only form',
        'nearby_actors' => 'the people near the NPC',
        'nearby_creatures' => 'creatures, enemies and bodies near the player',
        'nearby_actors.identity' => 'the sex and race of nearby actors',
        'nearby_actors.current_activity' => 'observed combat and other states of nearby actors',
        // Leaves out the names and descriptions together; the descriptions entry below keeps the names.
        'nearby_actors.equipment' => "nearby NPCs' equipped items, with their descriptions",
        'nearby_actors.equipment_descriptions' => "descriptions of nearby NPCs' equipped items, keeping their names",
        // Leaves out the group names and their descriptions together; the descriptions entry below keeps the names.
        'nearby_actors.factions' => "nearby people's public groups, with their descriptions",
        'nearby_actors.faction_descriptions' => "descriptions of nearby people's public groups, keeping the group names",
        'nearby_actors.power_awareness' => 'how strong nearby actors look to the NPC',
        'nearby_actors.basic_summary' => "the player's background, when known to all, for an NPC beside the player, and nearby NPCs' public summaries",
        'nearby_actors.appearance' => "the player's written physical description, for the NPC the player speaks to, and nearby NPCs' observable appearance",
        'nearby_actors.custom_state' => 'short public, observable facts a plugin wrote for nearby actors',
        'nearby_items' => 'the object under the crosshair',
        // Leaves out both kinds of description below; it stays as it was, so a stored list keeps its meaning.
        'nearby_items.item_descriptions' => 'descriptions of both the crosshair object and nearby loose objects, keeping their names',
        'nearby_items.crosshair_description' => 'the description of the object under the crosshair, keeping its name',
        // Also skips the game read of nearby loose objects (nearbyItemsEnabled()).
        'ground_items' => 'loose objects lying near the NPC',
        'ground_items.item_descriptions' => 'descriptions of nearby loose objects, keeping their names',
        'adventuring_party' => "the player's companions",
        'points_of_interest' => 'the doors and passages the game lists',
        'scene_notes' => "the Director's scene notes for the current load",
        // Independent of nearby_actors and its keys: the NPC the player addresses is never a nearby actor row.
        'dialogue_target.equipment' => 'the equipped items the game read for the NPC the player addresses, on a direct line',
    ];
    // Item names and location names the dialogue prompt does not show, as HerikaServer's ITEM_BLACKLIST and LOCATION_BLACKLIST.
    public const CONTEXT_PROMPT_EXCLUDED_ITEMS = 'context.prompt_excluded_items';
    public const CONTEXT_PROMPT_EXCLUDED_LOCATIONS = 'context.prompt_excluded_locations';
    private const MAX_PROMPT_EXCLUDED_NAMES = 64;
    private const MAX_PROMPT_EXCLUDED_NAME_LENGTH = 100;
    public const CONTEXT_INCLUDE_AMBIENT_DIALOGUE = 'context.include.ambient_dialogue';
    public const CONTEXT_INCLUDE_BOOK_READ = 'context.include.book_read';
    public const CONTEXT_INCLUDE_NPC_ACTION = 'context.include.npc_action';
    public const CONTEXT_INCLUDE_PLAYER_ACTION = 'context.include.player_action';
    public const CONTEXT_INCLUDE_LOCATION = 'context.include.location';
    public const CONTEXT_INCLUDE_TIME_SKIP = 'context.include.time_skip';
    public const CONTEXT_INCLUDE_BGL_THOUGHT = 'context.include.bgl_thought';
    public const CONTEXT_INCLUDE_BGL_TRAVEL = 'context.include.bgl_travel';
    public const CONTEXT_INCLUDE_BGL_DIARY = 'context.include.bgl_diary';
    public const CONTEXT_INCLUDE_BGL_CONVERSATION = 'context.include.bgl_conversation';
    public const CONTEXT_INCLUDE_BGL_TRADE = 'context.include.bgl_trade';
    public const CONTEXT_INCLUDE_EDITOR_EVENT = 'context.include.editor_event';
    // Quest text from the player's journal, for the followers who were with the player and nobody else.
    public const CONTEXT_INCLUDE_QUEST_PROGRESS = 'context.include.quest_progress';
    public const CONTEXT_FIRST_MEETING_EXCHANGES = 'context.first_meeting.exchanges';
    public const CONTEXT_INCLUDE_NEARBY_ITEMS_DESCRIPTIONS_ONLY = 'context.include.nearby_items_descriptions_only';
    // The answering NPC's current werewolf or vampire lord form, from its validated voice state (ActorVoiceState).
    public const CONTEXT_INCLUDE_TRANSFORMATION_STATE = 'context.include.transformation_state';
    // NPCs who drink too much alcohol stay drunk for a while (CharacterManager\DrunkState).
    public const NPC_DRUNK_ENABLED = 'npc.drunk.enabled';
    public const NPC_DRUNK_DRINKS = 'npc.drunk.drinks';
    public const NPC_DRUNK_WINDOW_HOURS = 'npc.drunk.window_hours';
    public const NPC_DRUNK_DURATION_HOURS = 'npc.drunk.duration_hours';
    public const CONTEXT_GROUP_NEARBY_ITEMS = 'context.group_nearby_items';
    public const CONTEXT_INCLUDE_INVENTORY_ITEMS_DESCRIPTIONS_ONLY = 'context.include.inventory_items_descriptions_only';
    // Opt-in: one approved opening sound on ordinary replies and Rechat, spoken only by that NPC.
    public const CONTEXT_INCLUDE_SPEECH_TAGS = 'context.include.speech_tags';
    // Read by the game when it loads a save, through GET /api/v1/context/pickup-policy.
    public const CONTEXT_PICKUP_MIN_VALUE = 'context.pickup_min_value';
    // Small gameplay events (puzzle pillars, shrines, crafting...), read by the game when it loads a save through
    // GET /api/v1/context/detail-events. Each event's own switch is this prefix plus its key in DetailEventPolicy::EVENTS.
    public const CONTEXT_DETAIL_EVENTS_ENABLED = 'context.detail_events.enabled';
    public const CONTEXT_DETAIL_EVENTS_PREFIX = 'context.detail_events.';
    public const CONTEXT_DETAIL_EVENTS_SKILL_STEP = 'context.detail_events.skill_step';
    public const CONTEXT_DETAIL_EVENTS_CONSUME_REPEAT = 'context.detail_events.consume_repeat_seconds';
    public const CONTEXT_DETAIL_EVENTS_HARVEST_REPEAT = 'context.detail_events.harvest_repeat_seconds';
    // Read by the context/event endpoint before a spell cast is stored; see SpellCastPolicy.
    public const CONTEXT_RECORD_NPC_SPELL_CASTS = 'context.record.npc_spell_casts';
    public const CONTEXT_RECORD_IGNORED_SPELLS = 'context.record.ignored_spells';
    private const MAX_IGNORED_SPELLS = 64;
    private const MAX_SPELL_NAME_LENGTH = 128;
    public const MEMORY_COMPACT_SCENE_HISTORY = 'memory.compact_scene_history';
    public const MEMORY_COMPACT_SCENE_HISTORY_LIMIT = 'memory.compact_scene_history.limit';
    // Memories between the middle-term summary and the start of the history added to a standard-history prompt.
    public const MEMORY_GAP_MEMORIES_LIMIT = 'memory.gap_memories.limit';
    public const MEMORY_SUMMARY_ENABLED = 'memory.summary.enabled';
    // Stored legacy summary route. It is outside the typed settings API.
    public const MEMORY_SUMMARY_LLM_CONNECTOR_ID = 'memory.summary.llm_connector_id';
    // Retired stored rows. Context windows use fixed sizes and do not read these.
    public const MEMORY_WINDOW_GAMETS = 'memory.window.gamets';
    public const MEMORY_WINDOW_MIN_EVENTS = 'memory.window.min_events';
    public const MEMORY_WINDOW_SETTLE_GAMETS = 'memory.window.settle_gamets';
    public const MIDDLE_TERM_ENABLED = 'memory.middle_term.enabled';
    public const MIDDLE_TERM_LLM_CONNECTOR_ID = 'memory.middle_term.llm_connector_id';
    public const MIDDLE_TERM_MIN_MEMORIES = 'memory.middle_term.min_memories';
    public const MIDDLE_TERM_KEEP = 'memory.middle_term.keep';
    public const BIOGRAPHY_DYNAMIC_ENABLED = 'biography.dynamic.enabled';
    // Retired: the dynamic profile counts events now. A stored row stays and is ignored.
    public const BIOGRAPHY_DYNAMIC_MIN_MEMORIES = 'biography.dynamic.min_memories';
    // When a dynamic profile update is due, and how much event history one update reads.
    public const BIOGRAPHY_DYNAMIC_MIN_EVENTS = 'biography.dynamic.min_events';
    // Fewest new events any update needs, Update profile now included; Force update ignores it.
    public const BIOGRAPHY_DYNAMIC_MIN_UPDATE_EVENTS = 'biography.dynamic.min_update_events';
    public const BIOGRAPHY_DYNAMIC_MAX_EVENTS = 'biography.dynamic.max_events';
    public const BIOGRAPHY_DYNAMIC_MAX_EVENT_TOKENS = 'biography.dynamic.max_event_tokens';
    public const BIOGRAPHY_DYNAMIC_MIN_INTERVAL_HOURS = 'biography.dynamic.min_interval_hours';
    // Whether NPCs whose Dynamic profile is "inherit" (core_npc.dynamic_profile NULL) have a dynamic profile.
    public const BIOGRAPHY_DYNAMIC_NPC_DEFAULT = 'biography.dynamic.npc_default';
    // The profile fields the dynamic profile may update; the same key as NpcDynamicBiography::PROFILE_SETTING.
    public const BIOGRAPHY_DYNAMIC_FIELDS = NpcDynamicBiography::PROFILE_SETTING;
    // Empty uses the Characters & World model, as before this setting existed.
    public const BIOGRAPHY_GENERATION_CONNECTOR_ID = 'biography.generation.connector_id';
    public const QUEST_CREATION_ENABLED = 'quest.creation.enabled';
    public const QUEST_CREATION_CONNECTOR_ID = 'quest.creation.connector_id';
    // Automatic first biography for blank NPCs once they have spoken enough lines (donor AUTOFILL_CUSTOM_PROFILES*).
    public const BIOGRAPHY_AUTOFILL_ENABLED = 'biography.autofill.enabled';
    public const BIOGRAPHY_AUTOFILL_MIN_LINES = 'biography.autofill.min_lines';
    public const MEMORY_RECALL_ENABLED = 'memory.recall.enabled';
    public const MEMORY_RECALL_LIMIT = 'memory.recall.limit';
    public const MINIME_ENABLED = 'minime.enabled';
    public const MINIME_URL = 'minime.url';
    public const STT_CONNECTOR_ID = 'stt.connector_id';
    // Open mic (hands-free speech input). The game reads these through GET /api/v1/speech/open-mic; see drivers/stt/PLAN.md.
    public const OPEN_MIC_ENABLED = 'speech.open_mic.enabled';
    public const OPEN_MIC_END_DELAY_MS = 'speech.open_mic.end_delay_ms';
    public const OPEN_MIC_MIN_SPEECH_MS = 'speech.open_mic.min_speech_ms';
    public const OPEN_MIC_MARGIN_DB = 'speech.open_mic.margin_db';
    public const OPEN_MIC_NPC_VOICE_POLICY = 'speech.open_mic.npc_voice_policy';
    public const OPEN_MIC_PAUSE_IN_COMBAT = 'speech.open_mic.pause_in_combat';
    public const OPEN_MIC_LOUDNESS_SPEECH_MODE = 'speech.open_mic.loudness_speech_mode';
    public const OPEN_MIC_DEVICE_ID = 'speech.open_mic.device_id';
    public const OPEN_MIC_NOISE_FLOOR_DBFS = 'speech.open_mic.noise_floor_dbfs';
    public const OPEN_MIC_SPEECH_LEVEL_DBFS = 'speech.open_mic.speech_level_dbfs';
    public const OPEN_MIC_MAX_PER_MINUTE = 'speech.open_mic.max_per_minute';
    // Every open mic setting, in the order GET /api/v1/speech/open-mic answers them.
    public const OPEN_MIC_KEYS = [
        self::OPEN_MIC_ENABLED, self::OPEN_MIC_END_DELAY_MS, self::OPEN_MIC_MIN_SPEECH_MS, self::OPEN_MIC_MARGIN_DB,
        self::OPEN_MIC_NPC_VOICE_POLICY, self::OPEN_MIC_PAUSE_IN_COMBAT, self::OPEN_MIC_LOUDNESS_SPEECH_MODE,
        self::OPEN_MIC_DEVICE_ID, self::OPEN_MIC_NOISE_FLOOR_DBFS, self::OPEN_MIC_SPEECH_LEVEL_DBFS, self::OPEN_MIC_MAX_PER_MINUTE,
    ];
    // Transcript checks for every speech input (push-to-talk and open mic).
    public const SPEECH_ECHO_GUARD = 'speech.echo_guard';
    public const TTS_FILLER_VOICES = 'tts.filler_voices';
    public const SPEECH_FILLER_FILTER = 'speech.filler_filter';
    public const TTS_PRONUNCIATION_RULES = 'tts.pronunciation.rules';
    public const TTS_PRONUNCIATION_DEFAULTS = 'tts.pronunciation.defaults';
    public const NPC_TTS_CONNECTOR_ID = 'tts.npc_connector_id';
    /**
     * Stored keys the typed API no longer reads or writes. Exact spelling only.
     * Existing rows may stay in the table. The summary worker still reads its legacy connector row.
     *
     * @var list<string>
     */
    /**
     * Keys that were once retired, NPC or profile rows included, and are live global settings again.
     * An NPC or profile row, or a stored profile preset entry, of one stays stored and is skipped.
     */
    /**
     * The retired prompt-part switches and the Prompt sections part each one became.
     * The bool says whether a profile or NPC could set it; power awareness was Global only.
     */
    public const RETIRED_PROMPT_PART_SWITCHES = [
        'context.include.first_meeting' => ['first_meeting', true],
        'context.include.nearby_items' => ['ground_items', true],
        'context.include.power_awareness' => ['nearby_actors.power_awareness', false],
        'context.include.player_identity' => ['player_identity', true],
        'context.include.listener_factions' => ['character.groups', true],
        'context.include.nearby_actor_factions' => ['nearby_actors.factions', true],
    ];

    /**
     * Turns retired prompt-part switches saved as off, in an older preset or export, into Prompt sections entries.
     *
     * A switch that is off (false, 0 or an off word) adds its part to the settings' own list, or to a copy of the
     * default list when they hold none. Other values add nothing. The switches stay in the result; callers drop
     * them as retired keys. $global is false for profile values, where power awareness never applied.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function withRetiredPromptPartSwitches(array $settings, bool $global): array
    {
        $key = self::CONTEXT_PROMPT_EXCLUDED_SECTIONS;
        foreach (self::RETIRED_PROMPT_PART_SWITCHES as $switch => [$section, $scoped]) {
            if ((!$global && !$scoped) || !array_key_exists($switch, $settings)) {
                continue;
            }
            $value = $settings[$switch];
            $off = $value === false || ((is_string($value) || is_int($value)) && in_array(strtolower(trim((string) $value)), self::FALSE_WORDS, true));
            if (!$off) {
                continue;
            }
            $list = is_array($settings[$key] ?? null) && array_is_list($settings[$key]) ? $settings[$key] : self::SETTINGS[$key]['default'];
            if (!in_array($section, $list, true)) {
                $list[] = $section;
            }
            $settings[$key] = $list;
        }

        return $settings;
    }

    /** The on/off switches of occasional NPC comments that became their chance sliders, and the chance each became. */
    public const RETIRED_COMMENT_SWITCHES = [
        'dialogue.companion_comments.enabled' => self::COMPANION_COMMENTS_CHANCE,
        'dialogue.interjections.enabled' => self::INTERJECTIONS_CHANCE,
        'quest.npc_comments.enabled' => self::QUEST_NPC_COMMENTS_CHANCE,
    ];

    /**
     * Turns retired comment switches in an older preset or export into their chance sliders, and drops the switches.
     *
     * A switch saved as off (false, 0 or an off word) sets its chance to 0. Any other value adds nothing: the file's
     * own chance, or the inherited one, applies.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function withRetiredCommentSwitches(array $settings): array
    {
        foreach (self::RETIRED_COMMENT_SWITCHES as $switch => $chance) {
            if (!array_key_exists($switch, $settings)) {
                continue;
            }
            $value = $settings[$switch];
            if ($value === false || ((is_string($value) || is_int($value)) && in_array(strtolower(trim((string) $value)), self::FALSE_WORDS, true))) {
                $settings[$chance] = 0;
            }
            unset($settings[$switch]);
        }

        return $settings;
    }

    /** The conversations.next_speaker value, also kept as a dialogue root's turn policy, that lets the decision model pick who answers. */
    public const DECISION_TURN_POLICY = 'decision';
    /** Legacy alias: the old decision value, still held by older dialogue roots and settings exports. */
    private const OLD_DECISION_TURN_POLICY = 'jev';

    /** Tells whether a turn policy is the decision policy, accepting the old decision value. */
    public static function isDecisionTurnPolicy(mixed $policy): bool
    {
        return $policy === self::DECISION_TURN_POLICY || $policy === self::OLD_DECISION_TURN_POLICY;
    }

    /** Legacy aliases: the retired Rechat decision switch and its connector, still found in older exports and presets. */
    public const OLD_DECISION_SETTING_KEYS = [
        'dialogue.rechat.jev_decision',
        'dialogue.rechat.jev_connector_id',
    ];

    public const RETIRED_SETTING_KEYS = [
        'director.auto.enabled',
        'director.auto.chance',
        'director.auto.min_gap_seconds',
        'director.auto.max_per_hour',
        'director.auto.max_judgements_per_hour',
        'director.auto.quiet_seconds',
        // Director Mode is always on; nothing read this switch.
        'director.enabled',
        // The Interact power is always given; nothing reads this switch.
        'interact.enabled',
        'biography.generation.enabled',
        'biography.auto_lock.enabled',
        'dialogue.connector.compatibility',
        'tts.npc_compatibility',
        // The Prompt sections list is the one control for these parts.
        'context.include.first_meeting',
        'context.include.nearby_items',
        'context.include.power_awareness',
        'context.include.player_identity',
        'context.include.listener_factions',
        'context.include.nearby_actor_factions',
        'mcp.enabled',
        'mcp.allow_writes',
        'scene.classifier.legacy_enabled',
        'scene.classifier.legacy_connector_id',
        self::MEMORY_SUMMARY_LLM_CONNECTOR_ID,
        self::MEMORY_WINDOW_GAMETS,
        self::MEMORY_WINDOW_MIN_EVENTS,
        self::MEMORY_WINDOW_SETTLE_GAMETS,
        'dialogue.lines.first_min_characters',
        'dialogue.lines.later_min_characters',
        'dialogue.lines.max_characters',
        'dialogue.lines.min_cut_characters',
        'npc.voice.automatic_actor_effects',
        'dialogue.rechat.mode',
        'dialogue.rechat.follow_up_limit',
        'dialogue.rechat.follow_up_chance',
        ...self::OLD_DECISION_SETTING_KEYS,
        'dialogue.rechat.end_conversation_cooldown',
        // Each became its chance slider, 0 being off; withRetiredCommentSwitches() maps an older file.
        'dialogue.companion_comments.enabled',
        'dialogue.interjections.enabled',
        'quest.npc_comments.enabled',
        // Removed audiobook filter for book passages; passages use the reader's own voice filter.
        'book.reading_voice',
        // Fixed recall tuning. Stored rows and preset entries under these exact names stay and are ignored.
        'memory.recall.threshold',
        'memory.recall.post_threshold',
        'memory.recall.trigger_floor',
        'memory.fts.threshold',
        'memory.recall.weight.recency',
        'memory.recall.weight.people',
        'memory.recall.weight.place',
        'memory.recall.weight.emotion',
        'memory.recall.weight.importance',
        'memory.recall.recency_half_life_days',
        'memory.recall.time_labels',
        self::BIOGRAPHY_DYNAMIC_MIN_MEMORIES,
        'MEMORY_RECALL_THRESHOLD',
        'MEMORY_POST_RECALL_THRESHOLD',
        'MEMORY_FTS_THRESHOLD',
        'translation.provider',
        'translation.endpoint',
        'translation.npc_subtitles',
        'translation.npc_audio',
        'translation.npc_save',
        'translation.npc_source_language',
        'translation.npc_target_language',
        'translation.player_audio',
        'translation.player_save',
        'translation.player_source_language',
        'translation.player_target_language',
        // The old global writer switch. A stored false stays in the table and does not pause summaries.
        'memory.middle_term.llm_enabled',
        // Oghma no longer reads these. Exact stored rows and unchanged metadata stay; retrieval uses the fixed behavior.
        'oghma.implicit_location',
        'oghma.topic_count',
        'oghma.multilingual_routing',
        'oghma.extractor_fallback',
        'oghma.extractor_timeout_ms',
        // Action resolution has one path: the reply names an intent and the resolver fills the action wherever the game
        // reads dialogue.action. Stored single or two_step rows and preset entries stay and are ignored.
        'dialogue.action_resolution',
        'speech.target_enabled',
        'diagnostics.reply_trace.enabled',
        'minime.timeout_ms',
        // MiniMe no longer decides actions, so every line offers them. Stored rows and preset entries stay and are ignored.
        'minime.action_trigger',
        'decisions.timeout_ms',
        'memory.embedding.dimensions',
        'memory.embedding.enabled',
        'MEMORY_EMBEDDING_DIMENSIONS',
        // Merged into the Quest journal section (quest_journal).
        'context.include.active_quests',
        // Removed: a common word such as "stranger" matched an NPC's name, so listeners learned of NPCs nobody named.
        'oghma.gameplay.knows.heard_of',
        'oghma.gameplay.knows.heard_of_per_line',
        // The distro assistant has no settings: it always answers through the DwemerDistro Launcher's assistant, is
        // named Assistant and speaks with the NPC voice connector's default voice. Stored rows stay and are ignored.
        'assistant.enabled',
        'assistant.in_game',
        'assistant.name',
        'assistant.connector_id',
        'assistant.tts_connector_id',
        'assistant.voice',
        'assistant.brain',

    ];
    public const VISION_CONNECTOR_ID = 'vision.connector_id';
    // Use Soul Gaze stays off until this server switch is turned on. The game flag alone does not offer it.
    public const USE_SOULGAZE_AUTHORIZED = 'actions.use_soulgaze.authorized';
    // Background vision: looks of NPCs and places described from frames the game sends while the player is idle.
    public const VISION_BACKGROUND_ENABLED = 'vision.background.enabled';
    public const VISION_BACKGROUND_INTERVAL_SECONDS = 'vision.background.interval_seconds';
    public const VISION_BACKGROUND_CALLS_PER_HOUR = 'vision.background.calls_per_hour';
    public const VISION_BACKGROUND_SUBJECTS_PER_SESSION = 'vision.background.subjects_per_session';
    public const VISION_BACKGROUND_NPC_REFRESH_HOURS = 'vision.background.npc_refresh_hours';
    public const VISION_BACKGROUND_LOCATION_REFRESH_HOURS = 'vision.background.location_refresh_hours';
    // Soulgaze gallery: keep the frames the player asked for (key, chat menu, Use Soul Gaze), and how much space it may take.
    public const VISION_GALLERY_KEEP_IMAGES = 'vision.gallery.keep_images';
    public const VISION_GALLERY_MAX_MEGABYTES = 'vision.gallery.max_megabytes';
    // Item descriptions from Phantasm pictures of items the player looks at, for items no catalog or game text describes.
    public const VISION_ITEMS_ENABLED = 'vision.items.enabled';
    public const VISION_ITEMS_CALLS_PER_HOUR = 'vision.items.calls_per_hour';
    public const VISION_NPC_PORTRAIT_STYLE = 'vision.npc_portrait_style';
    // Portrait appearance: an empty NPC appearance described from the NPC's new automatic portrait (PortraitAppearance).
    public const VISION_PORTRAIT_APPEARANCE_MODE = 'vision.portrait_appearance.mode';
    public const VISION_PORTRAIT_APPEARANCE_CALLS_PER_HOUR = 'vision.portrait_appearance.calls_per_hour';
    // Auto NPC Portraits: styled copies of the game's NPC headshots made by a gallery tool (AutoPortraitsWorker).
    public const VISION_AUTO_PORTRAIT_MODE = 'vision.auto_portrait.mode';
    public const VISION_AUTO_PORTRAIT_TOOL = 'vision.auto_portrait.tool';
    public const VISION_AUTO_PORTRAIT_STYLE = 'vision.auto_portrait.style';
    public const VISION_AUTO_PORTRAIT_CUSTOM_PROMPT = 'vision.auto_portrait.custom_prompt';
    public const VISION_AUTO_PORTRAIT_PER_HOUR = 'vision.auto_portrait.per_hour';
    // NPC perception: the game's point-of-view scan of what an NPC can see, read into that NPC's prompt.
    public const PERCEPTION_ENABLED = 'perception.enabled';
    public const PERCEPTION_MAX_AGE_MINUTES = 'perception.max_age_minutes';
    public const PERCEPTION_IMAGE_MODE = 'perception.image.mode';
    public const PERCEPTION_IMAGE_COOLDOWN_MINUTES = 'perception.image.cooldown_minutes';
    public const PERCEPTION_IMAGE_CALLS_PER_HOUR = 'perception.image.calls_per_hour';
    public const PERCEPTION_NOTICE_ENABLED = 'perception.notice.enabled';
    // Background Life: who is on the roster, how each NPC is run, and how often positions are read.
    public const BGL_ENABLED = 'bgl.enabled';
    // Automatic roster admission after enough shared observations (donor BGL_AUTO_ENROLL_*).
    public const BGL_AUTO_ENROLL_ENABLED = 'bgl.auto_enroll.enabled';
    public const BGL_AUTO_ENROLL_MIN_EVENTS = 'bgl.auto_enroll.min_events';
    public const BGL_AUTO_DRIVE_ENABLED = 'bgl.auto_drive.enabled';
    // The Background Life map shows every place instead of only those the player has been to.
    public const BGL_MAP_REVEAL_ALL = 'bgl.map_reveal_all';
    public const BGL_AUTO_DRIVE_MIN_EVENTS = 'bgl.auto_drive.min_events';
    public const BGL_SCHEDULE = 'bgl.schedule';
    public const BGL_CONTROL = 'bgl.control';
    public const BGL_RELATION = 'bgl.relation';
    // Per NPC only. Unset stays on: any roster NPC may write.
    public const BGL_LETTERS = 'bgl.letters';
    // Per NPC only. Donor background_life_commands, but unset stays on so a run that already travels or trades still does.
    public const BGL_AUTO_ACTIONS = 'bgl.auto_actions';
    public const BGL_LLM_CONNECTOR_ID = 'bgl.llm_connector_id';
    // The master switch of Background Life's model requests; off keeps the connector and the roster.
    public const BGL_LLM_ENABLED = 'bgl.llm_enabled';
    public const BGL_TRACK_MAX_AGE_HOURS = 'bgl.track.max_age_hours';
    public const BGL_TRACK_DRIVE_MAX_AGE_HOURS = 'bgl.track.drive_max_age_hours';
    // This NPC only. Off keeps the observed or driven age; on caps that age at one game hour.
    public const BGL_TRACK_HOURLY = 'bgl.track.hourly';
    public const BGL_STANDARD_PERIOD_HOURS = 'bgl.standard.period_hours';
    public const BGL_BUDGET_CALLS_PER_HOUR = 'bgl.budget.calls_per_hour';
    // The courier that carries the player's letters to Background Life NPCs: its fee, travel time, patience and daily limit.
    public const BGL_COURIER_FEE = 'bgl.courier.fee';
    public const BGL_COURIER_DELAY_HOURS = 'bgl.courier.delay_hours';
    public const BGL_COURIER_TIMEOUT_SECONDS = 'bgl.courier.timeout_seconds';
    public const BGL_COURIER_DAILY_LIMIT = 'bgl.courier.daily_limit';
    // Background Life economy: whether an NPC works and trades, its job, and the server's prices and caps.
    public const BGL_ECONOMY = 'bgl.economy';
    public const BGL_JOB = 'bgl.job';
    // Background Life: what a miner or farmer brings back from a shift, by the item's in-game name (for example Iron Ore).
    public const BGL_JOB_ITEM = 'bgl.job_item';
    // Background Life drive mode: the place a driven NPC goes back to with return_home.
    public const BGL_HOME = 'bgl.home';
    public const BGL_DIALOGUE_RETURN_HOME = 'bgl.dialogue_return_home';
    public const SCHEDULE_DIALOGUE = 'schedules.dialogue';
    public const SCHEDULE_BACKGROUND = 'schedules.background';
    public const SCHEDULE_AUTHOR = 'schedules.author';
    public const SCHEDULE_NOTIFY = 'schedules.notify';
    // Encounter consent. NPC-only and default off.
    public const BGL_ENCOUNTER_PARTICIPATE = 'bgl.encounter.participate';
    public const BGL_ENCOUNTER_INITIATE = 'bgl.encounter.initiate';
    public const BGL_ENCOUNTER_LETHAL = 'bgl.encounter.lethal';
    public const BGL_ENCOUNTER_LOOT = 'bgl.encounter.loot';
    public const BGL_ENCOUNTER_PREFERENCES = [
        self::BGL_ENCOUNTER_PARTICIPATE,
        self::BGL_ENCOUNTER_INITIATE,
        self::BGL_ENCOUNTER_LETHAL,
        self::BGL_ENCOUNTER_LOOT,
    ];
    public const BGL_NEEDS_MAX_AWAKE_HOURS = 'bgl.needs.max_awake_hours';
    public const BGL_TRADE_SELL_FACTOR = 'bgl.trade.sell_factor';
    public const BGL_TRADE_BUY_FACTOR = 'bgl.trade.buy_factor';
    public const BGL_TRADE_MAX_VALUE = 'bgl.trade.max_value';
    public const BGL_TRADE_MAX_PER_DAY = 'bgl.trade.max_per_day';
    public const BGL_ANOMALY_GOLD_DELTA = 'bgl.anomaly.gold_delta';
    // Quest Engine: its switch, its own connector (0 is none, with no fallback) and what may move its quests forward.
    public const QUEST_ENGINE_ENABLED = 'quest.engine.enabled';
    public const QUEST_ENGINE_CONNECTOR_ID = 'quest.engine.connector_id';
    public const QUEST_DIALOGUE_INTENT_ENABLED = 'quest.dialogue_intent.enabled';
    public const QUEST_AI_PROGRESSION_ENABLED = 'quest.ai_progression.enabled';
    public const QUEST_PLAYER_ONLY_ADVANCEMENT = 'quest.player_only_advancement';
    // Vanilla quests: whether the game may ask which offered vanilla dialogue line the player meant, and whether that only logs.
    public const QUEST_VANILLA_ENABLED = 'quest.vanilla.enabled';
    public const QUEST_VANILLA_SHADOW = 'quest.vanilla.shadow';
    public const QUEST_VANILLA_SCOPE = 'quest.vanilla.scope';
    public const QUEST_VANILLA_CONFIRM = 'quest.vanilla.confirm';
    public const QUEST_VANILLA_MAX_RUNS_PER_HOUR = 'quest.vanilla.max_runs_per_hour';
    // Percent chance that this NPC, chosen to comment on a quest, speaks; 0 never chooses it. A miss only leaves the narrator's own, separately gated comment.
    public const QUEST_NPC_COMMENTS_CHANCE = 'quest.npc_comments.chance';
    public const QUEST_NPC_COMMENTS_COOLDOWN_MINUTES = 'quest.npc_comments.cooldown_minutes';
    // Named places: whether the scene says which place the player is at or near, and how far "near" and "around" reach.
    public const LOCATION_VICINITY = 'location.vicinity';
    public const LOCATION_NEAR_RADIUS = 'location.near_radius';
    public const LOCATION_AROUND_RADIUS = 'location.around_radius';
    /**
     * off: no work or trade; simulate: deals are checked and written to the ledger, nothing changes in the game;
     * real: the same checks, then the game moves the gold and items (bgl.transfer).
     */
    public const BGL_ECONOMIES = ['off', 'simulate', 'real'];
    /** standard: a run every 8 game hours with actions; daily: once a game day, thoughts and letters only. */
    public const BGL_SCHEDULES = ['standard', 'daily'];
    /** observe: vanilla packages, BGL never moves the NPC; drive: BGL runs the NPC through CHIM packages. */
    public const BGL_CONTROLS = ['observe', 'drive'];
    /** detached: never met the player; companion: spouse, follower or steward, whose orders BGL carries out. */
    public const BGL_RELATIONS = ['detached', 'companion'];

    // The levels where a setting may be set, from the broadest to the narrowest.
    public const SCOPE_GLOBAL = 'global';
    public const SCOPE_PROFILE = 'profile';
    public const SCOPE_NPC = 'npc';

    // Where a value came from, as explain() reports it: one of the scopes, the NPC defaults profile, or the default.
    public const SOURCE_DEFAULT = 'default';
    public const SOURCE_NPC_DEFAULTS = 'npc_defaults';

    /**
     * The core_profiles.settings_role of the server-owned hidden Global profile (labelled Global): one undeletable row.
     *
     * Its settings apply when neither the NPC nor an assigned profile overrides a value.
     * assigned, listed, copied or given connectors; its settings are edited
     * one key at a time like any profile's.
     */
    public const NPC_DEFAULTS_ROLE = 'npc_defaults';

    /** Stable identity of the hidden Global profile. */
    public const GLOBAL_PROFILE_ID = 1;

    // The metadata object of profiles and NPCs that holds their overrides, by setting key.
    public const OVERRIDES_FIELD = 'settings';

    private const MAX_ROLEPLAY_GUIDANCE_LENGTH = 4000;

    private const GLOBAL_ONLY = [self::SCOPE_GLOBAL];
    private const EVERY_SCOPE = [self::SCOPE_GLOBAL, self::SCOPE_PROFILE, self::SCOPE_NPC];
    // Named profiles and the NPC defaults profile only: no Global row, no NPC override.
    private const PROFILE_ONLY = [self::SCOPE_PROFILE];
    // Ordinary group settings: one Global value that a named profile may override; never set on an NPC.
    private const GLOBAL_AND_PROFILE = [self::SCOPE_GLOBAL, self::SCOPE_PROFILE];
    // One profile value an NPC may replace. No global row.
    private const PROFILE_AND_NPC = [self::SCOPE_PROFILE, self::SCOPE_NPC];

    // Automatic NPC diaries after a finished wait (managers/Diary/WAIT.md), as the old server's DIARY_COOLDOWN
    // and DIARY_PROMPT. The requested diary keeps its own fixed limits and instructions.
    public const DIARY_COOLDOWN_SECONDS = 'diary.cooldown_seconds';
    // How many of the NPC's newest history events since its last diary page an automatic diary reads.
    public const DIARY_HISTORY_EVENTS = 'diary.history_events';
    // The diary model for an NPC or player diary whose profile names none; empty uses the large background model.
    public const DIARY_CONNECTOR_ID = 'diary.connector_id';
    public const DIARY_PROMPT = 'diary.prompt';
    // Standing Auto Diary for every playthrough: the NPC, then its profile, then NPC Defaults, then Global, Off by default.
    // Auto Diary, the master switch: On lets the NPC write automatic diaries, in every playthrough, through its
    // profile's Diary Connector; DIARY_AUTO_WAIT and DIARY_AUTO_NEARBY choose when. Off writes none. See managers/Diary/WAIT.md.
    public const DIARY_AUTO_ENABLED = 'diary.auto.enabled';
    // While Auto Diary is On: a diary after a finished wait with the NPC in the player's party.
    public const DIARY_AUTO_WAIT = 'diary.auto.wait';
    // While Auto Diary is On: a diary after a finished wait or sleep the NPC is near but not in the party.
    public const DIARY_AUTO_NEARBY = 'diary.auto.nearby';
    // A named profile that applies to an NPC in place of its own profile while it is in the player's party (ownerOf()).
    public const FOLLOWER_PROFILE_ID = 'profiles.follower_profile_id';
    // explain()'s source for a value the follower profile gave.
    public const SOURCE_FOLLOWER_PROFILE = 'follower_profile';
    // How long, in real seconds, the party of the newest game event counts as the current party. The plugin sends a
    // player.action party_changed when its followers change, which carries the party and starts this hour again.
    private const FOLLOWER_PARTY_MAX_AGE_SECONDS = 3600;
    // The event types that carry the party the game saw, as the plugin API's party() reads them. The plugin lists
    // player teammates and CurrentFollowerFaction members, unloaded ones included, never summons or thralls.
    private const FOLLOWER_PARTY_EVENT_TYPES = ['ambient_dialogue', 'menu_dialogue', 'location', 'npc.action', 'player.action', 'time.skip'];
    private const PLAYER_RID = '00000014';
    // The settings shown on the Common tab of both settings windows (web and in game), in order, comma separated.
    public const UI_FAVORITE_SETTINGS = 'ui.favorite_settings';
    private const MAX_FAVORITE_SETTINGS = 60;
    private const DEFAULT_FAVORITE_SETTINGS = 'llm.conversation_mode,dialogue.reply_language,player.tts,player.voice_id,'
        . 'player.respeech,player.menu_voice,player.auto_chat,dialogue.inline_narration.mode,conversations.enabled,'
        . 'conversations.max_turns,conversations.background,dialogue.unprompted.max_per_10_minutes,'
        . 'dialogue.companion_comments.chance,dialogue.bored_event.chance,tts.filler_voices,speech.open_mic.enabled,'
        . 'speech.open_mic.npc_voice_policy,speech.open_mic.pause_in_combat,vision.background.enabled';
    public const DIARY_PROMPT_DEFAULT = "You are #HERIKA_NAME#, writing a new page of your own private diary in a role-playing game set in Skyrim. "
        . "Nobody else reads it. Write in the first person, to yourself, about what you lived since your last page: "
        . "the events, the people (#PLAYER_NAME# among them), and what you thought and felt about them. "
        . "Do not write the date or the time: the diary adds them to the page.";
    // The default before the diary added the date itself; a stored copy of it reads as the current default.
    public const DIARY_PROMPT_FORMER_DEFAULT = "You are #HERIKA_NAME#, writing a new page of your own private diary in a role-playing game set in Skyrim. "
        . "Nobody else reads it. Write in the first person, to yourself, about what you lived since your last page: "
        . "the events, the people (#PLAYER_NAME# among them), and what you thought and felt about them. "
        . "Start the diary entry with the current date and time.";

    /**
     * Every setting, declared once: type, accepted range, default, scopes and a short description for the UI.
     *
     * @var array<string, array{type: string, default: mixed, scopes: list<string>, description: string, unit?: string, control?: string, range?: array{0: int|float, 1: int|float}, choices?: list<string>, choice_labels?: list<string>}>
     */
    private const SETTINGS = [
        self::FOLLOWER_PROFILE_ID => [
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Profile your followers use while they are in your party, in place of their own profile. An NPC's own settings still win. None turns it off.",
        ],
        self::SINGLE_MODEL_MODE => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Runs every task on one model. Combat and dialogue go first; Turbo pauses.',
        ],
        self::CONVERSATION_MODE => [
            'type' => 'conversation_mode', 'default' => 'standard', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Active chat mode for new dialogue exchanges: the key of a chat mode, or rotate. Rotate can choose a different chat mode for an ordinary NPC reply.',
        ],
        // On by default, so Rotate follows the chat modes ticked In rotation; a profile or NPC can opt out (Random LLM).
        self::DIALOGUE_CONNECTOR_ROTATE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'In Rotate mode, gives this NPC one chat mode ticked In rotation, at random, for each exchange. Off keeps it on Standard.',
        ],
        self::LLM_DEFAULT => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Default background model. Chat uses the chat modes.',
        ],
        self::LLM_BACKGROUND_SMALL => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Default for small background tasks without a task connector.',
        ],
        self::LLM_BACKGROUND_LARGE => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Default for large background tasks without a task connector. Explicit Off still applies.',
        ],
        self::LLM_DECISIONS => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Optional dedicated model for quick choices. Small background handles missing or failed decisions.',
        ],
        self::DIALOGUE_FALLBACK_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Chat connector an NPC reply tries once when its chat model is down, returns an error, or is slower than the first-reply deadline. An NPC profile\'s own fallback connector comes first. Empty means only profile fallbacks.',
        ],
        self::QUICKSTART_PROMPT_SIZE => [
            'type' => 'choice', 'choices' => ['recommended', 'reduced', 'simple', 'custom'],
            'choice_labels' => ['Recommended', 'Reduced', 'Simple', 'Custom'],
            'default' => 'recommended', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The prompt size Quickstart last applied. Quickstart shows Custom when the prompt settings no longer match it. Changing this label changes no other setting.',
        ],
        self::DIALOGUE_FIRST_TEXT_SECONDS => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [0, 120], 'default' => 15, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Seconds an NPC reply waits for the chat model\'s first words before it switches to the fallback connector. Applies only when a fallback connector is set. 0 waits for the model\'s usual time limits.',
        ],
        self::ACTION_RESOLUTION_CHAT_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Chat connector two-step action resolution asks when the Decision connector is not set, fails, times out or gives an unusable answer. Empty uses Small background.',
        ],
        self::ACTION_RESOLUTION_CHAT_ALWAYS => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'On, two-step action resolution always asks the chat fallback connector and never the Decision connector. Only for choosing an action: group order decisions still ask the Decision connector first. Uses the Actions backup or Small background when available.',
        ],
        self::ACTION_OPTION_PRUNING => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'On, the action choice keeps only the people, items and places the player line or the NPC reply names, plus the nearest few, so most turns need one decision call. Off offers every option as before.',
        ],
        self::SPEECH_TARGET_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Decision connector for ambiguous push-to-talk. Empty uses Decisions. Off (0) uses local targeting. A saved chat connector is left as stored and is not asked.',
        ],
        self::DECISIONS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Enables choices through the decision model or Small background. Off disables both, including action selection.',
        ],
        // The whole-call limit is TypedChoice::TIMEOUT_MS. A stored decisions.timeout_ms row is ignored.
        self::DECISIONS_CONFIDENCE_FLOOR => [
            'unit' => 'ratio',
            'type' => 'float', 'range' => [0.0, 1.0], 'default' => 0.5, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Lowest probability the most likely option of a typed choice needs; below it, the fallback is used.',
        ],
        self::SCENE_CLASSIFIER_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'With Decisions on, lets the scene connector below give NPC dialogue a short scene tone cue. Off, or with Decisions off, no cue is added.',
        ],
        self::SCENE_CLASSIFIER_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Decision connector for scene classification while Decisions and scene classification are both on. Empty uses the Decisions connector. A saved chat connector is left as stored and is not asked.',
        ],
        self::SCENE_MOOD_EXPIRY_MINUTES => [
            'type' => 'int', 'range' => [1, 1440], 'default' => 120, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game minutes a scene mood lasts after the reply it was read from, while the player stays in the same place. A new reply reads the mood again.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'horror' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is horror, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'action' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is action, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'thriller' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is thriller, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'mystery' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is mystery, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'romance' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is romance, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'comedy' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is comedy, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'chill' => [
            'type' => 'multiline_text', 'default' => self::SCENE_MOOD_CHILL_DEFAULT, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is chill, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'drama' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is drama, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::SCENE_MOOD_INSTRUCTIONS_PREFIX . 'nsfw' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your instructions for NPC replies while the scene mood is nsfw, up to 4,000 characters. Added after the mood hint. Blank adds nothing.',
        ],
        self::LLM_DIRECTOR => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Model that interprets Director instructions. Single Model Mode uses Standard when unset.',
        ],
        self::INTERACT_FREETEXT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Lets the player describe an action in their own words; the planner model turns it into Interact steps.',
        ],
        self::INTERACT_MAX_RANGE => [
            'unit' => 'units',
            'type' => 'int', 'range' => [0, 8192], 'default' => 2048, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Farthest object Interact may target, in game units. 0 keeps the activate reach.',
        ],
        self::INTERACT_MAX_STEPS => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 5], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most effects one described action may apply.',
        ],
        self::INTERACT_NPC_REACTION => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'After the Narrator tells what happened, a registered NPC target says a short reaction.',
        ],
        self::INTERACT_RATE_PER_MINUTE => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 30], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most described actions planned per minute in one playthrough.',
        ],
        self::LLM_CHARACTER => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Default model for Characters & World tasks.',
        ],
        self::LLM_PLAYER_RESPEECH => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Model for player respeech. Inherit to use the small tasks model, then the Characters & World model.',
        ],
        self::LLM_PLAYER_AUTO_CHAT => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Model that writes Auto Chat player lines. Inherit to use the small tasks model, then the Characters & World model.',
        ],
        self::PLAYER_AUTO_CHAT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Let the chat’s Auto Chat mode turn an instruction into a spoken player line. The NPC answers, and history keeps, the generated line. Off refuses Auto Chat lines and the game says it is off; nothing is said.',
        ],
        self::PLAYER_SPECTATOR => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Spectator mode: NPCs talk among themselves as if the player were not there. Prompts leave out the player, Director scenes never address the player, and lines typed or spoken by the player are refused. History and memories are kept.',
        ],
        self::PLAYER_RESPEECH => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Style the player’s voiced lines using their background. Requires Player TTS.',
        ],
        self::PLAYER_RESPEECH_STAGE_DIRECTIONS => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Let generated player speech keep one short leading stage direction. Off removes an unexpected leading direction from the voice only. The original line, its subtitle and Player asterisks are unchanged.',
        ],
        self::PLAYER_INPUT_ASTERISKS => [
            'type' => 'choice', 'choices' => ['unchanged', 'keep_words', 'skip_actions'],
            'choice_labels' => ['Read as typed', 'Say the words, drop the asterisks', 'Skip *actions*'],
            'default' => 'unchanged', 'scopes' => self::GLOBAL_ONLY,
            'description' => "Off removes asterisk marks from the player's synthesized voice and keeps the words. On also skips words between paired marks. Subtitles and recorded dialogue keep their text.",
        ],
        self::PLAYER_TTS => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Speaks the player's own lines with TTS.",
        ],
        self::PLAYER_TTS_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => 4, 'scopes' => self::GLOBAL_ONLY,
            'description' => "TTS connector for the player's own lines. The built-in default is connector 4.",
        ],
        self::PLAYER_VOICE_ID => [
            'type' => 'voice', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => "Voice ID for the player's lines. Leave empty to use the voice type the game reports for your character's race and sex.",
        ],
        self::PLAYER_TTS_FILTER_PRESET => [
            'type' => 'voice_filter', 'default' => VoiceFilterCatalog::NONE, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Voice filter for the player's lines, applied after synthesis. None sends the voice unchanged; if the filter fails, the unfiltered line is sent.",
        ],
        self::PLAYER_MENU_VOICE => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Speaks the dialogue choice you pick in the vanilla dialogue menu with your voice, before the NPC answers. Needs Speak my lines.",
        ],
        self::PLAYER_MENU_VOICE_MODE => [
            'type' => 'choice', 'choices' => ['verbatim', 'in_character'],
            'choice_labels' => ['Read the choice as written', "Say it in my character's words"],
            'default' => 'verbatim', 'scopes' => self::GLOBAL_ONLY,
            'description' => "As written reads the menu text. In character rewords it with the player respeech model, your background and speech style; the meaning stays the same and the menu text is unchanged. A failed rewrite reads the text as written.",
        ],
        self::PLAYER_MENU_VOICE_WAIT => [
            'type' => 'choice', 'choices' => ['finish', 'overlap', 'none'],
            'choice_labels' => ['Wait until my line ends', 'Start just before it ends', 'Do not wait'],
            'default' => 'finish', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'When the NPC starts answering a voiced choice.',
        ],
        self::PLAYER_MENU_VOICE_SKIP_GOODBYE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Leaves goodbye choices unvoiced. Back and other menu navigation is never voiced.',
        ],
        self::PLAYER_MENU_VOICE_COLD_WAIT_MS => [
            'unit' => 'ms',
            'type' => 'int', 'range' => [0, 5000], 'default' => 1500, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'How long, in milliseconds, a choice whose voice is not ready yet may hold the NPC before it answers without it.',
        ],
        self::NPC_SILENT_VOICE => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Speaks game dialogue lines that have no voice file, mostly from mods, with the NPC's own CHIM voice. Lines that have a voice file are never voiced again.",
        ],
        'bard.singing_voice' => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => [self::SCOPE_NPC],
            'description' => 'Blank keeps the original singer. Enter an authorised ElevenLabs voice ID for conversion. Sends the song to ElevenLabs for separation and singing conversion, including local songs. Requires ElevenLabs conversion on the music connector. Extra charges apply.',
        ],
        'bard.performer' => [
            'type' => 'choice', 'choices' => ['auto', 'allow', 'deny'], 'choice_labels' => ['Follow Only bards sing', 'Always', 'Never'], 'default' => 'auto', 'scopes' => [self::SCOPE_PROFILE, self::SCOPE_NPC],
            'description' => 'Override bard eligibility for this NPC or profile. Select a music connector in Global Settings first.',
        ],
        'bard.restrict' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Use the bard class or bard factions unless an NPC or profile overrides the role.',
        ],
        'bard.autonomous' => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Allow bards to choose a song during NPC conversations without a player request. May use paid credits.',
        ],
        'bard.memories' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Let the verse use public details from the spoken introduction, including memories the bard chose to share.',
        ],
        'bard.cache' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Replay the same request for this performer and music provider without another generation.',
        ],
        'bard.cooldown' => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [0, 86400], 'default' => 300, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Minimum time between new songs by the same performer in this playthrough.',
        ],
        'bard.daily_limit' => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 1000], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Maximum new song attempts across the server per UTC day. Zero allows cached playback only. Failed attempts count.',
        ],
        self::MUSIC_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => 0, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'One saved music connector for bard performances. Off disables songs.',
        ],
        self::NPC_SILENT_VOICE_SCOPE => [
            'type' => 'choice', 'choices' => ['menu', 'menu_and_scenes'],
            'choice_labels' => ['Dialogue menu replies', 'Dialogue menu replies and scenes'],
            'default' => 'menu', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Dialogue menu replies are prepared while you read the choices. Scenes and other lines are voiced only when their audio is ready in time.',
        ],
        self::NPC_SILENT_VOICE_COLD_WAIT_MS => [
            'unit' => 'ms',
            'type' => 'int', 'range' => [0, 5000], 'default' => 1500, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'How long, in milliseconds, the game waits for the voice of a silent line that is not ready yet before it leaves the line unvoiced.',
        ],
        self::NPC_SILENT_VOICE_HOLD_NEXT_CHOICE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Holds your next dialogue-menu choice until the NPC finishes a reply CHIM voiced, so the two lines do not overlap.',
        ],
        self::DIALOGUE_REPLY_LANGUAGE => [
            'type' => 'dialogue_language', 'default' => 'auto', 'scopes' => self::EVERY_SCOPE,
            'description' => 'Ask the NPC to speak this language. Automatic lets the model choose, or follows the voice connector if that setting is on.',
        ],
        self::DIALOGUE_REPLY_LANGUAGE_FROM_VOICE => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'When Reply language is Automatic, ask the NPC to use the selected voice connector’s configured language if supported.',
        ],
        self::DIALOGUE_REPLY_WORD_TARGET => [
            'unit' => 'words',
            'type' => 'int', 'range' => [0, 200], 'default' => 0, 'scopes' => self::EVERY_SCOPE,
            'description' => 'No longer read: NPC replies have no extra word target. Kept so a stored value stays readable; Settings shows no row.',
        ],
        self::DIALOGUE_ROLEPLAY_GUIDANCE => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => [self::SCOPE_GLOBAL, self::SCOPE_PROFILE],
            'description' => 'Shared roleplay guidance for NPC conversations, up to 4,000 characters. A profile override replaces the global text. Save a blank override to suppress it.',
        ],
        self::DIALOGUE_NPC_ROLEPLAY_GUIDANCE => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => [self::SCOPE_NPC],
            'description' => 'Roleplay guidance for this NPC alone, up to 4,000 characters. With no valid value here, the shared roleplay guidance applies, and a blank shared value still suppresses it. Save a blank value to suppress guidance for this NPC.',
        ],
        self::DIALOGUE_PRIVATE_THOUGHTS_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Asks for a short private thought during eligible NPC dialogue. The thought is unspoken and can appear in that NPC\'s later prompts. Off by default.',
        ],
        self::DIALOGUE_COMPACT_PROMPT_INFO => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Use Markdown headings for the information sections in NPC dialogue prompts.',
        ],
        // Read for the answering NPC; [] at a level clears what it would inherit, an absent value inherits.
        self::DIALOGUE_EMOTIONS => [
            'type' => 'emotion_list', 'default' => [], 'scopes' => self::EVERY_SCOPE,
            'description' => 'Emotion words the NPC chooses from for each reply, as a JSON list such as ["neutral", "happy", "angry"]. Lowercase words only, at most 32. An empty list lets the model choose any word. Only the prompt changes; the reply is not checked against the list.',
        ],
        self::INLINE_NARRATION_MODE => [
            'type' => 'choice', 'choices' => self::INLINE_NARRATION_MODES, 'default' => 'disabled', 'scopes' => self::GLOBAL_ONLY,
            'choice_labels' => ['Off', 'Subtitles only', 'NPC voice', 'Narrator voice'],
            'description' => 'Controls how NPC replies present a leading stage direction. If the selected narrator has no audio, the direction stays visible and NPC speech continues.',
        ],
        self::INLINE_NARRATION_STRIP_NPC_MARKS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'With stage directions off, remove marked directions and parenthetical asides from spoken NPC replies. With stage directions on, remove known emotes and clean stray marks from NPC speech subtitles.',
        ],
        self::INLINE_NARRATION_PRESERVE_IN_CONTEXT => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Keep delivered narration and asterisk formatting in dialogue history so eligible NPCs can recall them.',
        ],
        'conversations.enabled' => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Let NPCs talk to one another and reply to each other in your conversations.',
        ],
        'conversations.max_turns' => [
            'unit' => 'turns',
            'type' => 'int', 'range' => [0, 1000], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Follow-ups after the opening line. Zero is unlimited and may cause ongoing model charges.',
        ],
        'conversations.background' => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 2], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Nearby conversations in addition to your own. Zero stops new background conversations.',
        ],
        'conversations.delay' => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [0, 900], 'default' => 180, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Seconds after a nearby conversation ends before another may start.',
        ],
        'conversations.volume' => [
            'unit' => 'percent',
            'type' => 'int', 'range' => [1, 60], 'default' => 40, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Percent volume while your conversation is speaking or your microphone is open.',
        ],
        'conversations.next_speaker' => [
            'type' => 'choice', 'choices' => [self::DECISION_TURN_POLICY, 'system'], 'choice_labels' => ['AI decides', 'Fixed turn order'], 'default' => self::DECISION_TURN_POLICY, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The decision model can select a listener or end the exchange. System chooses a turn order once per conversation.',
        ],
        self::CONVERSATIONS_INTERRUPT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The decision model can let an NPC cut in over the line before it, to object, correct or warn.',
        ],
        self::CONVERSATIONS_OVERLAP_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The decision model can let an NPC react over the last words of the line before it.',
        ],
        'conversations.group_size' => [
            'unit' => 'count',
            'type' => 'int', 'range' => [2, 6], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Maximum NPCs per nearby conversation.',
        ],
        'conversations.members' => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 6], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Maximum NPCs in your conversation.',
        ],
        'conversations.orders' => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 5], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Maximum companions you can give a group order to.',
        ],
        'conversations.gap' => [
            'unit' => 'seconds',
            'type' => 'float', 'range' => [0, 3], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Seconds between spoken lines starting on any channel, before timing variation.',
        ],
        'conversations.variation' => [
            'unit' => 'percent',
            'type' => 'int', 'range' => [0, 50], 'default' => 20, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Random variation in line start gaps and overlap length, in percent.',
        ],
        'conversations.overlap' => [
            'unit' => 'percent', 'control' => 'chance',
            'type' => 'int', 'range' => [0, 100], 'default' => 10, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Percent of replies eligible for overlap when the decision permits it.',
        ],
        'conversations.overlap_ms' => [
            'unit' => 'ms',
            'type' => 'int', 'range' => [0, 400], 'default' => 400, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Maximum milliseconds a reply can begin before the previous line ends.',
        ],
        'conversations.voices' => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 4], 'default' => 4, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Maximum voices playing at once, including short reactions.',
        ],
        'conversations.generations' => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 2], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Concurrent dialogue requests. One slot gives your conversation priority.',
        ],
        'conversations.sneaking' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Stop NPC follow-ups and nearby talk while you sneak.',
        ],
        'conversations.combat' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Finish the current sentence and cancel pending turns when you enter combat.',
        ],
        self::TURN_CONNECTOR => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Decision connector for selecting a listener. Leave empty to use the Decisions connector.',
        ],
        self::RECHAT_STRICT_REPLY => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Each Rechat follow-up addresses the NPC whose line it answers, whatever listener the model names. Off leaves routing unchanged. Applies to exchanges that start after the change.',
        ],
        // False is this server's default. The donor catalog types the switch as Profile and its seed stores it on.
        // True lets a qualified continuation list go_to_sleep, toast, or both. One turn publishes at most one.
        // Follow, Wait, Sit and Release stay off. The follow-up budget frozen on the root is not read or rewritten.
        self::RECHAT_ALLOW_ACTIONS => [
            'type' => 'bool', 'default' => false, 'scopes' => self::PROFILE_ONLY,
            'description' => 'Let NPCs using this profile sleep, toast or perform an enabled autonomous bard song in a Rechat follow-up when the game confirms the action is available. Off keeps follow-ups speech-only.',
        ],
        self::SENTIMENTS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'This NPC keeps 17 feelings toward the player, learned in the background by a decision model from its dialogue, diaries, thoughts, fights and trades, and its sentiment labels reach the dialogue prompt. Feelings between NPCs are not learned yet.',
        ],
        self::SENTIMENTS_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Decision connector that scores sentiments. Empty uses the Decisions connector. Off (0) asks no model.',
        ],
        self::SENTIMENTS_REACTION_STRENGTH => [
            'unit' => 'factor',
            'type' => 'float', 'range' => [0.1, 20.0], 'default' => 4.0, 'scopes' => self::EVERY_SCOPE,
            'description' => 'How strongly one line, diary entry or thought moves the sentiments at first. Each change is (score - 2) x this, divided by the square root of the interactions so far plus one, so long-held feelings move less. Applies to new evaluations; recalculate to apply it to the past.',
        ],
        self::SENTIMENTS_MIN_REACTION => [
            'unit' => 'factor',
            'type' => 'float', 'range' => [0.0, 20.0], 'default' => 0.9, 'scopes' => self::EVERY_SCOPE,
            'description' => 'The reaction multiplier of the sentiments never falls below this, so long-held feelings still move. Applies to new evaluations; recalculate to apply it to the past.',
        ],
        self::SENTIMENTS_FADE_DAYS => [
            'unit' => 'days',
            'type' => 'float', 'range' => [0.0, 3650.0], 'default' => 90.0, 'scopes' => self::EVERY_SCOPE,
            'description' => 'In-game days for a sentiment feeling to fade from its value to zero while the NPC and the player have no contact. 0 never fades. Applies at once.',
        ],
        self::SENTIMENTS_PROMPT_MIN_FEELING => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 100], 'default' => 15, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Sentiment feelings below this (0-100) are left out of the dialogue prompt. Applies at once.',
        ],
        self::SENTIMENTS_PROMPT_FEELINGS => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 17], 'default' => 5, 'scopes' => self::EVERY_SCOPE,
            'description' => 'How many of the strongest sentiment feelings the dialogue prompt names. 0 names only the sentiment labels. Applies at once.',
        ],
        self::SENTIMENTS_EVALUATIONS_PER_PASS => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 500], 'default' => 20, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Model requests the sentiments worker makes for one NPC before it moves to the next one. Answers already in the cache do not count.',
        ],
        self::SENTIMENTS_REQUESTS_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 100000], 'default' => 200, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most model requests the sentiments worker makes in any hour, recalculations included; it waits when they are used up. Answers from the cache do not count. 0 sets no limit.',
        ],
        self::SENTIMENTS_BACKFILL => [
            'type' => 'choice', 'choices' => ['all', 'days', 'now'], 'choice_labels' => ['Whole history', 'Last days', 'From now on'],
            'default' => 'all', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'What an NPC learns from when Sentiments is first turned on for it in a save: its whole history, only the last days (see Backfill days), or only what happens from now on. A recalculation starts from the same point.',
        ],
        self::SENTIMENTS_BACKFILL_DAYS => [
            'unit' => 'days',
            'type' => 'float', 'range' => [0.0, 3650.0], 'default' => 30.0, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'With Backfill on Last days: how many in-game days of history an NPC learns from when Sentiments is first turned on for it.',
        ],
        self::TIMELINE_ROLLBACK_PROMPT_DAYS => [
            'unit' => 'days',
            'type' => 'float', 'range' => [0.0, 3650.0], 'default' => 1.0, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'When you load a save this many in-game days (or more) before the newest recorded events of the same playthrough, what came after the save is kept as a separate timeline instead of being deleted, and you are asked whether to keep or delete it. NPCs only know the timeline of the save you loaded either way. Shorter rollbacks, such as reloading after a death, delete silently. 0 always deletes without asking.',
        ],
        self::TIMELINE_KEPT_BRANCHES => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 100], 'default' => 10, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'How many unanswered timelines each playthrough stores. When a new one is made, the oldest unanswered ones beyond this number are deleted. Timelines you chose to keep are never deleted automatically.',
        ],
        self::COMPANION_COMMENTS_CHANCE => [
            'unit' => 'percent', 'control' => 'chance',
            'type' => 'int', 'range' => [0, 100], 'default' => 10, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Percent chance that this follower comments after a fight. 0 turns after-fight comments off.',
        ],
        // Read for the NPC the game chose to speak; [] at a level clears what it would inherit, an absent value inherits.
        self::EVENT_COMMENTS_TYPES => [
            'type' => 'event_comment_type_list', 'default' => self::EVENT_COMMENT_DEFAULT_TYPES, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Game events this NPC may comment on when it is near the player. Every event is on by default; '
                . 'each event\'s chance and cooldown keep comments rare. An empty list comments on none. '
                . 'The events are still recorded in the context of the NPCs who saw them.',
        ],
        self::EVENT_COMMENTS_CHANCE => [
            'unit' => 'readiness',
            'type' => 'int', 'range' => [0, 100], 'default' => 50, 'scopes' => self::EVERY_SCOPE,
            'description' => 'How readily this NPC comments on game events. This is not the percent chance itself: 50 uses each event\'s own chance '
                . '(Chance and cooldown per game event), such as 5% for entering a named place and 20% for a level-up; 0 never comments, '
                . '100 doubles the chance (at most 100%).',
        ],
        self::EVENT_COMMENTS_RULES => [
            'type' => 'event_comment_rules', 'default' => [], 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The chance (percent) and cooldown (seconds) of each game event comment. When the chance hits, the decision '
                . 'model picks who says it, or nobody. An event left out uses its built-in values.',
        ],
        self::EVENT_COMMENTS_NPC_COOLDOWN_SECONDS => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [0, 3600], 'default' => 90, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Seconds after an NPC comments on a game event before the same NPC may comment on another, so others get a turn. 0 means no wait.',
        ],
        self::UNPROMPTED_MIN_GAP_SECONDS => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [10, 600], 'default' => 30, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Seconds between two unprompted NPC lines: post-combat comments, game event comments, interjections and bored lines.',
        ],
        self::UNPROMPTED_MAX_PER_10_MINUTES => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 60], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most unprompted NPC lines in any 10 minutes of real time. 0 sets no cap.',
        ],
        self::INTERJECTIONS_CHANCE => [
            'unit' => 'percent', 'control' => 'chance',
            'type' => 'int', 'range' => [0, 100], 'default' => 10, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Percent chance that this follower adds one brief remark when it overhears two other NPCs talking nearby. '
                . '0 turns overheard remarks off. The wait between them is the overheard-conversation row of the game event comment rules.',
        ],
        self::COMBAT_BARKS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Let NPCs shout short callouts during a fight. The value of the NPC that would speak is used, so an NPC set to Off '
                . 'stays quiet even when its profile is On.',
        ],
        self::COMBAT_BARK_COOLDOWN_SECONDS => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [10, 600], 'default' => 30, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Seconds after one combat bark before the next can be spoken in the same playthrough. The value of the NPC that would speak is used.',
        ],
        self::BORED_EVENT_CHANCE => [
            'unit' => 'percent', 'control' => 'chance',
            'type' => 'int', 'range' => [0, 100], 'default' => 0, 'scopes' => self::GLOBAL_AND_PROFILE,
            'description' => "Percent chance that NPCs say a bored line when the game checks on them while idle. 0 turns bored lines off.",
        ],
        self::AUTO_GREETING_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::PROFILE_AND_NPC,
            'description' => 'Let this NPC greet the player after two full game days apart. Off by default. An NPC set to Off stays quiet even when its profile is On. Bored lines and post-combat comments use their own settings.',
        ],
        self::BOOK_COMMENTS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Let the companion comment between passages. Applies when starting or resuming a reading.',
        ],
        self::BOOK_PASSAGES_BEFORE_COMMENT => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 10], 'default' => self::DEFAULT_BOOK_PASSAGES_BEFORE_COMMENT, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Read this many passages before commenting. Applies when starting or resuming a reading.',
        ],
        self::DIARY_PHYSICAL_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::PROFILE_ONLY,
            'description' => 'Give each NPC assigned this profile a readable inventory diary with their ten latest entries. Anyone who takes it can read it. Turning this off hides the text but leaves issued books in the save. Does not generate entries.',
        ],
        self::DIARY_LATEST_CONTEXT_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::PROFILE_ONLY,
            'description' => "When this NPC answers your typed or spoken line, its latest diary entry (requested or written automatically after a wait or sleep) is sent to its dialogue connector, or to this profile's Dialogue Fallback connector if the reply is retried there. What the NPC says and its ordinary action choices may reflect the entry. Writing diary entries is authorized separately. Only the NPC's assigned named profile turns this on.",
        ],
        self::OGHMA_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Include relevant Skyrim knowledge in dialogue when the NPC knows it.',
        ],
        self::OGHMA_MAX_ARTICLES => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 5], 'default' => 3, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Maximum number of relevant Oghma articles included in dialogue.',
        ],
        // No stand-in: empty means native matching only, never the dialogue or background model.
        self::OGHMA_ROUTING_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Decision connector for an eligible lore question whose built-in match is only a shortlist. Empty uses Decisions. Off (0) uses built-in matching alone. A saved chat connector is left as stored and is not asked.',
        ],
        self::OGHMA_FORCE_LOCATION => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Bring in the article named exactly like the current location, then the one named like its hold, right after the topics of the player\'s line. Knowledge tags and the article limits still decide.',
        ],
        self::OGHMA_FORCE_RACE => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Bring in the article of the NPC\'s own race, as stored when it was registered, after the line\'s and forced location topics. Knowledge tags and the article limits still decide.',
        ],
        // On by default: the game reports only the quest stages and deaths the bundled rules name, and nothing else.
        // A value someone saved is kept: only an absent row takes this default.
        self::OGHMA_UPDATES_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'On by default: the game reports the quest stages and deaths the World Oghma rules watch, and each one appends what this playthrough\'s world now knows to existing articles. Off, the game reports nothing and no append reaches a prompt.',
        ],
        self::OGHMA_UPDATES_SHADOW => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Off by default. On, quest milestones and their World Oghma appends are still recorded and listed, but no append reaches a prompt.',
        ],
        // Gameplay Dynamic Oghma. The worker reads these on each run, so a change applies to what happens next.
        self::OGHMA_GAMEPLAY_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "On by default: play itself grows what NPCs know. NPCs who talk or travel together learn each other's names, witnesses learn of deaths and crimes, and news spreads through the holds over game days. It also has the game watch every NPC with an article for its death. Off, nothing is recorded and no gameplay knowledge reaches a prompt.",
        ],
        self::OGHMA_GAMEPLAY_SHADOW => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Off by default. On, gameplay knowledge is still recorded and listed on the Dynamic Oghma page, but none of it reaches a prompt.",
        ],
        self::OGHMA_GAMEPLAY_KNOWS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "NPCs with an article who talk or travel in your party learn each other's names (who knows whom).",
        ],
        self::OGHMA_GAMEPLAY_KNOWS_TALK_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [1, 30], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days on which two NPCs talk before they know each other well (the advanced level of each other's article).",
        ],
        self::OGHMA_GAMEPLAY_KNOWS_PARTY_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [1, 30], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days two NPCs spend together in your party before they know each other well.",
        ],
        self::OGHMA_GAMEPLAY_KNOWS_BGL_COUNTS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Background Life conversations between two NPCs count as talking.",
        ],
        self::OGHMA_GAMEPLAY_KNOWS_MAX_NAMES => [
            'unit' => 'count',
            'type' => 'int', 'range' => [8, 256], 'default' => 64, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most names gameplay adds to one level of one article; past it, only names moving up to the advanced level are added.",
        ],
        self::OGHMA_GAMEPLAY_FACTS_DEATHS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "A death writes a short fact on the victim's article, the killer's and the place's, known first to the killer and the NPCs who were there.",
        ],
        self::OGHMA_GAMEPLAY_FACTS_MURDER => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "A murder the game reports as witnessed writes the death fact with you as the killer, known first to the witnesses.",
        ],
        self::OGHMA_GAMEPLAY_FACTS_ASSAULT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "An assault the game reports as witnessed writes a fact on the victim's article, known first to the witnesses.",
        ],
        self::OGHMA_GAMEPLAY_FACTS_THEFT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "A theft the game reports as witnessed writes a fact on the owner's article, known first to the witnesses.",
        ],
        self::OGHMA_GAMEPLAY_FACTS_PICKPOCKET => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "A pickpocketing the game reports as witnessed writes a fact on the victim's article, known first to the witnesses.",
        ],
        self::OGHMA_GAMEPLAY_FACTS_PLACE_ARTICLES => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Death facts are also written on the article of the place, or of its hold when the place has none.",
        ],
        self::OGHMA_GAMEPLAY_FACTS_MAX_PER_DAY => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 20], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most new gameplay facts on one article in one game day.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Facts spread as game days pass: to the hold, then the person's factions, and big news to the neighbouring holds and all of Skyrim. Off, a fact stays with the NPCs who saw it.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_HOLD_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [0, 30], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days before a fact reaches the hold where it happened and the hold of the person it is about.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_FACTION_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [0, 30], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days before a fact reaches the factions of the person it is about.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_NEIGHBOUR_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [0, 60], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Big news (the death of a Jarl or of a great faction's leader or officer): game days before it reaches the neighbouring holds.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_COMMON_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [0, 90], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Big news: game days before all of Skyrim knows it; 0 never.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_IN_PROMPT => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 5], 'default' => 3, 'scopes' => self::EVERY_SCOPE,
            'description' => "Recent rumors the NPC has heard that are added to its dialogue; 0 none.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_MAX_AGE_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [1, 60], 'default' => 10, 'scopes' => self::EVERY_SCOPE,
            'description' => "How many game days old a rumor may be and still be added to dialogue. A rumor with a severity lives as long as its severity allows instead.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_JUDGE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "The Decisions model judges each new rumor: whether people would spread it, and how big it is. Off, or with Decisions off, a rumor spreads by its score.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_LIFETIME_MINOR => [
            'unit' => 'days',
            'type' => 'int', 'range' => [1, 365], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days a minor rumor is told as news.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_LIFETIME_NOTABLE => [
            'unit' => 'days',
            'type' => 'int', 'range' => [1, 365], 'default' => 7, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days a notable rumor is told as news.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_LIFETIME_MAJOR => [
            'unit' => 'days',
            'type' => 'int', 'range' => [1, 365], 'default' => 30, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days a major rumor is told as news.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_LIFETIME_LEGENDARY => [
            'unit' => 'days',
            'type' => 'int', 'range' => [1, 365], 'default' => 90, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days a legendary rumor is told as news. With Legendary rumors become lore on, it then stays in its articles for good.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_REACH_MINOR => [
            'type' => 'choice', 'choices' => self::RUMOR_REACHES, 'choice_labels' => self::RUMOR_REACH_LABELS, 'default' => 'witnesses',
            'scopes' => self::GLOBAL_ONLY,
            'description' => "How far a minor rumor travels. Witnesses: only those who saw it. Hold: also the hold and the person's factions. Neighbouring holds: also the holds next to it. All of Skyrim: everyone, unless Big news: game days to all of Skyrim is 0.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_REACH_NOTABLE => [
            'type' => 'choice', 'choices' => self::RUMOR_REACHES, 'choice_labels' => self::RUMOR_REACH_LABELS, 'default' => 'hold',
            'scopes' => self::GLOBAL_ONLY,
            'description' => "How far a notable rumor travels. Witnesses: only those who saw it. Hold: also the hold and the person's factions. Neighbouring holds: also the holds next to it. All of Skyrim: everyone, unless Big news: game days to all of Skyrim is 0.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_REACH_MAJOR => [
            'type' => 'choice', 'choices' => self::RUMOR_REACHES, 'choice_labels' => self::RUMOR_REACH_LABELS, 'default' => 'neighbours',
            'scopes' => self::GLOBAL_ONLY,
            'description' => "How far a major rumor travels. Witnesses: only those who saw it. Hold: also the hold and the person's factions. Neighbouring holds: also the holds next to it. All of Skyrim: everyone, unless Big news: game days to all of Skyrim is 0.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_REACH_LEGENDARY => [
            'type' => 'choice', 'choices' => self::RUMOR_REACHES, 'choice_labels' => self::RUMOR_REACH_LABELS, 'default' => 'skyrim',
            'scopes' => self::GLOBAL_ONLY,
            'description' => "How far a legendary rumor travels. Witnesses: only those who saw it. Hold: also the hold and the person's factions. Neighbouring holds: also the holds next to it. All of Skyrim: everyone, unless Big news: game days to all of Skyrim is 0.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_LEGENDARY_LORE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "On by default: a legendary rumor stays in its articles' text for good after it stops being told, and is never deleted. Off, it ends and is deleted like any other rumor.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_RETIRE_AFTER_DAYS => [
            'unit' => 'days',
            'type' => 'int', 'range' => [0, 365], 'default' => 90, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game days after a rumor stops being told before it is deleted; 0 never deletes.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_NOTABLE => [
            'unit' => 'points',
            'type' => 'int', 'range' => [1, 50], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Lowest score of a notable rumor; below it a rumor is minor. Must stay below the major score.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_MAJOR => [
            'unit' => 'points',
            'type' => 'int', 'range' => [1, 50], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Lowest score of a major rumor. Must stay between the notable and legendary scores.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_THRESHOLD_LEGENDARY => [
            'unit' => 'points',
            'type' => 'int', 'range' => [1, 50], 'default' => 9, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Lowest score of a legendary rumor. Must stay above the major score.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_DEATH => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a death.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_MURDER => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a murder by you (instead of the death points).",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_CRIME => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a witnessed theft or pickpocketing.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_ASSAULT => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a witnessed assault.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_FIGHT => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a Background Life fight.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_FOLLOWER => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a follower joining or leaving, or a follower's death.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_FAMOUS => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 7, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a famous person: a Jarl, or a great faction's leader or officer.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_SETTLEMENT => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a happening in a city or town.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_WITNESSED => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a happening someone saw.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_CROWD => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a happening a crowd saw (Crowd size or more witnesses).",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_CROWD_SIZE => [
            'unit' => 'count',
            'type' => 'int', 'range' => [2, 50], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Witnesses that make a crowd.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_BOUNTY => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a crime with a bounty of Bounty gold or more.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_BIG_BOUNTY => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a crime with a bounty of Big bounty gold or more (instead of the bounty points).",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_BOUNTY => [
            'unit' => 'gold',
            'type' => 'int', 'range' => [1, 100000], 'default' => 40, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Bounty gold that makes a crime bigger news. Must stay below Big bounty.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_BIG_BOUNTY => [
            'unit' => 'gold',
            'type' => 'int', 'range' => [1, 100000], 'default' => 1000, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Bounty gold that makes a crime much bigger news. Must stay above Bounty.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_GROUP_WINDOW_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [1, 168], 'default' => 24, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game hours in which deaths at one place count as one group rumor.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_GROUP_MIN_DEATHS => [
            'unit' => 'count',
            'type' => 'int', 'range' => [2, 50], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Deaths at one place within the group window that make a group rumor.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_SCANNER_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "On by default: once each game day ends, the background model reads that day and proposes rumors people would spread, for the rumor judge. Off, no day is read.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_SCANNER_MAX_LOG_CHARS => [
            'unit' => 'characters',
            'type' => 'int', 'range' => [1000, 20000], 'default' => 6000, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most characters of the day's log the daily scanner sends; the most important lines are kept.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_SCANNER_MAX_PER_DAY => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 10], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most rumors the daily scanner proposes for one game day.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_EXTRA_DEATH => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for each death of a group past the first.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_DRAGON_KILL => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a dragon slain.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_STRONGER_KILL => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a far stronger foe killed.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_DRAGON_SOUL => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a dragon's soul absorbed.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_SHOUT => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a shout by you in a city or town.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_TRANSFORM => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 4, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a werewolf, werebear or vampire lord transformation.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_REANIMATE => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for raising someone from the dead.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_JARL_CHANGE => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 7, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a new Jarl.",
        ],
        self::OGHMA_GAMEPLAY_RUMORS_POINTS_HOLD_SIDE => [
            'unit' => 'points',
            'type' => 'int', 'range' => [0, 20], 'default' => 9, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Advanced. Score points for a hold changing sides.",
        ],
        self::OGHMA_GAMEPLAY_NPC_LEARNS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "This NPC learns from play: it gets to know others' names and hears witnessed facts and rumors.",
        ],
        self::OGHMA_GAMEPLAY_NPC_TRACKED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "Others can learn about this NPC from play: who knows it, and facts about it, are added to its article.",
        ],
        self::OGHMA_GAMEPLAY_BGL_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Background Life fights and letters between NPCs with an article count as meeting: each gets the other's name on the basic level of their article.",
        ],
        self::OGHMA_GAMEPLAY_BGL_FACTS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "A Background Life fight between NPCs with an article writes a short fact on each fighter's article: who won, and who was hurt or killed.",
        ],
        self::OGHMA_GAMEPLAY_BGL_LETTERS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "A delivered Background Life letter between NPCs with an article writes \"<author> wrote to <recipient>.\" on both articles.",
        ],
        self::OGHMA_GAMEPLAY_LORE_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "A spoken line that names a place or a lore article lets the listener and the NPCs nearby learn its basic level, when they could not read it already.",
        ],
        self::OGHMA_GAMEPLAY_LORE_PER_LINE => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 10], 'default' => 2, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most places or lore topics in one line that the listeners learn; 0 none.",
        ],
        self::OGHMA_GAMEPLAY_PLACES_DISCOVERED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Off by default. On, the first time you enter a place with an article in this playthrough writes \"{{player}} found <place>.\" on it, known to your party and then the hold. There are many small places, so it is off.",
        ],
        self::OGHMA_GAMEPLAY_BOOKS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "When you read a book with followers in your party, they learn the basic level of the places, people and lore the book names.",
        ],
        self::OGHMA_GAMEPLAY_BOOKS_TOPICS_PER_BOOK => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 10], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most topics one book teaches the followers who hear it; its title counts first.",
        ],
        self::OGHMA_GAMEPLAY_FOLLOWERS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "An NPC with an article who joins or leaves your party gets \"<name> travels with {{player}}.\" or \"<name> no longer travels with {{player}}.\" on its article, known to the party and then the hold.",
        ],
        self::OGHMA_GAMEPLAY_WORKER_BATCH => [
            'unit' => 'count',
            'type' => 'int', 'range' => [50, 2000], 'default' => 500, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Game events the Dynamic Oghma worker reads in one batch.",
        ],
        self::CONTEXT_MAX_EVENTS => [
            'unit' => 'events',
            'type' => 'int', 'range' => [1, 200], 'default' => 80, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Maximum number of past events included in dialogue history.',
        ],
        self::CONTEXT_MAX_TOKENS => [
            'unit' => 'tokens',
            'type' => 'int', 'range' => [1, 100000], 'default' => 10000, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Limits how much past history is included. Pending lines count toward the budget and are always kept.',
        ],
        self::CONTEXT_HISTORY_MODE => [
            'type' => 'history_mode', 'default' => 'compact', 'scopes' => self::EVERY_SCOPE,
            'description' => "How the history is written in the prompt. Standard: one message per line, the NPC's own replies as its earlier JSON answers. Compact: the whole history as one narrative block.",
        ],
        // Read for the answering NPC, like context.history_mode. Off leaves the prompt exactly as without the setting.
        self::CONTEXT_EXACT_TIMESTAMPS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Adds in-game dates and times to conversation history as headers: the date when the day changes, and the time whenever an in-game hour or more has passed.',
        ],
        // WorldManager reads it once per process; an unreadable or invalid stored value dates from the default.
        self::CONTEXT_SKYRIM_START_DATE => [
            'type' => 'skyrim_datetime', 'default' => WorldManager::DEFAULT_START_DATE, 'scopes' => self::GLOBAL_ONLY,
            'description' => "The in-game date and time your game started, not today's in-game date. Game dates count from it. Change it only if an alternate start mod begins on another date. Use YYYY-MM-DD HH:MM:SS with the Fourth Era year as four digits; the Skyrim calendar has no leap years.",
        ],
        // Read for the answering NPC, like context.exact_timestamps. Off leaves the prompt exactly as without the setting.
        self::CONTEXT_ROUGH_TIMESTAMPS => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Adds rough in-game "how long ago" labels, such as "About an hour ago", to conversation history. Not used while Exact timestamps is on. The oldest labels are dropped when space runs out.',
        ],
        // Read for the answering NPC; [] at a level clears what it would inherit, an absent value inherits.
        self::CONTEXT_HISTORY_EXCLUDED_EVENT_TYPES => [
            'type' => 'event_type_list', 'default' => [], 'scopes' => self::EVERY_SCOPE,
            'description' => 'Exact event types left out of the dialogue prompt history, as a JSON list such as ["location", "plugin.my-plugin.event"]. Direct conversation (dialogue) is protected and cannot be excluded; ambient_dialogue and menu_dialogue can. Events are still recorded, remembered and used elsewhere.',
        ],
        // Global, as HerikaServer's HIDE_AMBIENT_COMBAT, and off by default like it; only the game's positive marker counts.
        self::CONTEXT_HIDE_AMBIENT_COMBAT => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Hides deaths from ambient NPC-to-NPC combat from dialogue history. Only kills the game marks as ambient are hidden; '
                . 'kills involving the player or companions stay. Events are still recorded, remembered and used elsewhere.',
        ],
        // Read for the answering NPC like the history exclusions; [] clears what a level would inherit.
        self::CONTEXT_PROMPT_EXCLUDED_SECTIONS => [
            'type' => 'prompt_section_list',
            'default' => ['nearby_actors.equipment_descriptions', 'nearby_actors.power_awareness', 'nearby_actors.factions'],
            'scopes' => self::EVERY_SCOPE,
            'description' => 'Prompt sections omitted from the answering NPC\'s dialogue prompt, as a JSON list such as ["nearby_actors", "character.goals"]. '
                . 'By default the descriptions of nearby NPCs\' equipped items (their names stay), how strong nearby actors look and nearby people\'s '
                . 'groups are omitted. This list is the one control for every part it names. '
                . 'The answer format, action list, long-term recall and history stay available.',
        ],
        // Global, as in HerikaServer. Matched by whole name, ignoring ASCII case and surrounding spaces.
        self::CONTEXT_PROMPT_EXCLUDED_ITEMS => [
            'type' => 'name_list', 'default' => [], 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Item names hidden from the NPC dialogue prompt, as a JSON list such as ["Iron Sword", "Skooma"]. '
                . 'A name hides an item whose whole name matches, ignoring capitals, in the inventory, the stored equipment, the crosshair object and nearby loose objects. '
                . 'The real inventory, trades, actions, history and recordings keep every item.',
        ],
        // Global, as in HerikaServer. Matched anywhere in a passage, ignoring ASCII case.
        self::CONTEXT_PROMPT_EXCLUDED_LOCATIONS => [
            'type' => 'name_list', 'default' => ['Dark Brotherhood Sanctuary', 'Twilight Sepulcher'], 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Location names hidden from the points of interest of the NPC dialogue prompt, as a JSON list such as ["Dark Brotherhood Sanctuary"]. '
                . 'A door or passage is hidden when its name contains a listed name, ignoring capitals. The current location and the history are not changed.',
        ],
        // The context switches are on by default: what happened is part of the context unless a user turns it off.
        self::CONTEXT_INCLUDE_AMBIENT_DIALOGUE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Includes background speech in dialogue history. NPCs only hear lines they were present for.',
        ],
        self::CONTEXT_INCLUDE_BOOK_READ => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Puts the books the player reads (book.read) in the context of the NPCs that saw it.',
        ],
        self::CONTEXT_INCLUDE_NPC_ACTION => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Puts the actions of NPCs (npc.action) in the context of the NPCs involved and of the party.',
        ],
        self::CONTEXT_INCLUDE_PLAYER_ACTION => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "Puts the player's actions (player.action) in the context of the NPCs involved and of the party.",
        ],
        self::CONTEXT_INCLUDE_LOCATION => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "Puts the player's changes of location (location) in the context of the party.",
        ],
        self::CONTEXT_INCLUDE_TIME_SKIP => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Puts the game time the player skipped by waiting or sleeping (time.skip) in the context of every NPC, so they know why time jumped.',
        ],
        self::CONTEXT_INCLUDE_BGL_THOUGHT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Puts the inner thoughts Background Life gave an NPC while the player was away (bgl.thought) in that NPC\'s own context.',
        ],
        self::CONTEXT_INCLUDE_BGL_TRAVEL => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "Puts the trips Background Life sent an NPC on (bgl.travel: setting out, arriving) in that NPC's own context.",
        ],
        self::CONTEXT_INCLUDE_BGL_DIARY => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "Puts the diary entries an NPC wrote in Background Life (bgl.diary) in that NPC's own context.",
        ],
        self::CONTEXT_INCLUDE_BGL_CONVERSATION => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Puts the conversations Background Life simulated between NPCs while the player was away (bgl.conversation) '
                . 'in the context of the NPCs who talked.',
        ],
        self::CONTEXT_INCLUDE_BGL_TRADE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Puts the purchases and sales a Background Life NPC made with a merchant (bgl.trade) '
                . 'in the context of that NPC and that merchant.',
        ],
        self::CONTEXT_INCLUDE_QUEST_PROGRESS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "Lets the followers who were with the player know the quest journal: objectives shown, completed or failed "
                . "(quest.objective_displayed) in their history and memories, and the player's journal quests, tracked ones first. Other NPCs never learn them.",
        ],
        self::CONTEXT_INCLUDE_EDITOR_EVENT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Puts a note written in the NPC history editor (editor.event) in the context of the NPCs it was addressed to.',
        ],
        // The first exchange and the next few: a new acquaintance does not use the player's name right away.
        self::CONTEXT_FIRST_MEETING_EXCHANGES => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 50], 'default' => 5, 'scopes' => self::EVERY_SCOPE,
            'description' => 'How many exchanges with the player, counting the first, the NPC is still told it has only just met them.',
        ],
        self::CONTEXT_INCLUDE_NEARBY_ITEMS_DESCRIPTIONS_ONLY => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Only include nearby loose items with a description in dialogue.',
        ],
        // Global and on by default, as HerikaServer's TRANSFORMATION_DETECTION; independent of the automatic voice effects.
        self::CONTEXT_INCLUDE_TRANSFORMATION_STATE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Tells the answering NPC it is currently a werewolf or vampire lord, from the fresh state the game sends with a direct line or a Rechat follow-up for that NPC.',
        ],
        self::NPC_DRUNK_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'An NPC who drinks too much alcohol gets drunk for a while: it talks and acts drunk, its voice is slower, and it may stagger.',
        ],
        self::NPC_DRUNK_DRINKS => [
            'type' => 'int', 'range' => [1, 20], 'default' => 3, 'scopes' => self::EVERY_SCOPE,
            'description' => 'How many alcoholic drinks within the drinking window make an NPC drunk.',
        ],
        self::NPC_DRUNK_WINDOW_HOURS => [
            'type' => 'int', 'range' => [1, 24], 'default' => 3, 'scopes' => self::EVERY_SCOPE,
            'description' => 'The game hours in which those drinks must be taken.',
        ],
        self::NPC_DRUNK_DURATION_HOURS => [
            'type' => 'int', 'range' => [1, 24], 'default' => 6, 'scopes' => self::EVERY_SCOPE,
            'description' => 'How many game hours an NPC stays drunk after its last drink.',
        ],
        self::CONTEXT_GROUP_NEARBY_ITEMS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Show repeated loose objects of the same kind with a count and the nearest distance when Nearby loose items is on.',
        ],
        // Only eligible NPC dialogue reads it; actions and confirmed trades keep the full inventory.
        self::CONTEXT_INCLUDE_INVENTORY_ITEMS_DESCRIPTIONS_ONLY => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Only include inventory items with a description when the answering NPC talks in eligible dialogue. Confirmed trades still use its full inventory.',
        ],
        // Off until a stored value turns it on. It is not an event filter and does not change a reply by itself.
        self::CONTEXT_INCLUDE_SPEECH_TAGS => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'On an ordinary reply or Rechat, let the NPC begin with one sound its voice connector performs. '
                . 'The sound is spoken only by that NPC. Subtitles, history and the narrator stay without it.',
        ],
        // 0 keeps every pickup; the game reads the value once per load, so a change waits for the next load.
        self::CONTEXT_PICKUP_MIN_VALUE => [
            'unit' => 'gold',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => 500, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Minimum total base gold value of a stack the player picks up from the world to be recorded; 0 disables the filter. Applies from the next game load.',
        ],
        // The game reads these once per load, so a change waits for the next load. Off, the game does not send the event.
        self::CONTEXT_DETAIL_EVENTS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Records the small things the player does, such as turning puzzle pillars, praying at shrines and crafting. Off, none of them is sent, whatever the switches below say. Applies from the next game load.',
        ],
        'context.detail_events.pull_lever' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player or a nearby NPC pulls a lever or a pull chain.',
        ],
        'context.detail_events.rotate_pillar' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player or a nearby NPC turns a puzzle pillar.',
        ],
        'context.detail_events.use_claw_door' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player tries the dragon claw keyhole of a sealed Nordic door.',
        ],
        'context.detail_events.pray_shrine' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player prays at a shrine of the Divines.',
        ],
        'context.detail_events.standing_stone' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player takes the blessing of a standing stone.',
        ],
        'context.detail_events.press_button' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player or a nearby NPC presses a Dwemer or Imperial button.',
        ],
        'context.detail_events.unlock_with_key' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player opens a lock with a key. Picked locks are recorded either way.',
        ],
        'context.detail_events.location_discovered' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player discovers a new place on the map.',
        ],
        'context.detail_events.spell_learned' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player learns a spell or gains a power.',
        ],
        'context.detail_events.disease_contracted' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player catches a disease.',
        ],
        'context.detail_events.soul_trapped' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player traps a soul in a soul gem.',
        ],
        'context.detail_events.craft_items' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'What the player makes at a forge, workbench, alchemy lab, enchanter or cooking pot, told once when the player leaves it.',
        ],
        'context.detail_events.skill_increase' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'One of the player\'s skills reaches a milestone level.',
        ],
        'context.detail_events.consume_item' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player eats food, drinks a potion or coats a weapon with poison.',
        ],
        'context.detail_events.harvest' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player gathers ingredients from plants, mushrooms and hives.',
        ],
        'context.detail_events.speech' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player persuades, intimidates or bribes someone in conversation.',
        ],
        'context.detail_events.jail' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player is jailed or escapes from jail.',
        ],
        'context.detail_events.furniture' => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'The player or a nearby NPC sits down on, or gets up from, a chair, bench, bed or workstation. Crafting is recorded either way.',
        ],
        self::CONTEXT_DETAIL_EVENTS_SKILL_STEP => [
            'unit' => 'levels',
            'type' => 'int', 'range' => [1, 100], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'A skill increase is recorded only when the new level is a multiple of this number; 1 records every one. Applies from the next game load.',
        ],
        self::CONTEXT_DETAIL_EVENTS_CONSUME_REPEAT => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [0, 60], 'default' => 30, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Eating or drinking the same item again within this many real seconds is recorded once; 0 records every one. Applies from the next game load.',
        ],
        self::CONTEXT_DETAIL_EVENTS_HARVEST_REPEAT => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [0, 60], 'default' => 30, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Gathering the same ingredient again within this many real seconds is recorded once; 0 records every one. Applies from the next game load.',
        ],
        // Off, an NPC's spell casts are not stored; the player's casts are kept, as in the original CHIM.
        self::CONTEXT_RECORD_NPC_SPELL_CASTS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Records the spells NPCs cast as events. Off, new NPC casts are not stored; the player\'s casts and events already stored are kept.',
        ],
        // Whole spell names, not parts of a line, so a name never matches an actor or another event.
        self::CONTEXT_RECORD_IGNORED_SPELLS => [
            'type' => 'spell_name_list', 'default' => [], 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Spells whose casts, by NPCs or the player, are not recorded, as a JSON list such as ["Healing", "Candlelight"]. Each name must be the whole spell name; case does not matter. Events already stored are kept.',
        ],
        self::MEMORY_COMPACT_SCENE_HISTORY => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Include recent scene summaries before the conversation in Compact Chat. Turn this off for a shorter prompt.',
        ],
        self::MEMORY_COMPACT_SCENE_HISTORY_LIMIT => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 50], 'default' => 10, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Most recent scene summaries added before the conversation in Compact Chat when short-term memory is on.',
        ],
        // Compact Chat fills the same gap with its scene summaries, so this applies to standard history only.
        self::MEMORY_GAP_MEMORIES_LIMIT => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 10], 'default' => 2, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Most memories added from between the latest recollections and the start of the recent history, the newest first, so the prompt has no gap. 0 adds none. Compact Chat uses its own scene summaries instead.',
        ],
        // On by default; off pauses new summaries and keeps a stored legacy connector row.
        self::MEMORY_SUMMARY_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Allows new memory summaries when a connector was saved before the picker was removed. Off pauses generation and keeps the assignment.',
        ],
        // The roster is explicit: only an NPC's own setting puts it on Background Life.
        self::BGL_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Gives this NPC a background life while the player is away.',
        ],
        // A stored opt-out wins over the default. Drive is a separate opt-in for automatically enrolled NPCs.
        self::BGL_MAP_REVEAL_ALL => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Show every place on the Background Life map. Off shows only the places you have been to in this playthrough, and the places inside them.',
        ],
        self::BGL_AUTO_ENROLL_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Add NPCs to Background Life in Observe after they have spoken to you and shared enough events. Their normal routines continue. Turning this off stops new enrollments.',
        ],
        self::BGL_AUTO_ENROLL_MIN_EVENTS => [
            'unit' => 'events',
            'type' => 'int', 'range' => [1, 5000], 'default' => 200, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Shared events in this playthrough before an NPC can enter Observe.',
        ],
        self::BGL_AUTO_DRIVE_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Warning! CHIM can move automatically enrolled NPCs and interrupt AI packages, quests and other mods. Turning this off returns these NPCs to Observe. Individual control settings take priority.',
        ],
        self::BGL_AUTO_DRIVE_MIN_EVENTS => [
            'unit' => 'events',
            'type' => 'int', 'range' => [1, 5000], 'default' => 300, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Shared events before an automatically observed NPC can enter Drive. Both thresholds must be met.',
        ],
        self::BGL_SCHEDULE => [
            'type' => 'choice', 'choices' => self::BGL_SCHEDULES, 'choice_labels' => ['Standard', 'Daily'], 'default' => 'standard', 'scopes' => self::EVERY_SCOPE,
            'description' => 'Standard: a run every 8 game hours with actions, and at most one letter a game day. Daily: once a game day, thoughts and letters only.',
        ],
        self::BGL_CONTROL => [
            'type' => 'choice', 'choices' => self::BGL_CONTROLS, 'choice_labels' => ['Observe', 'Drive'], 'default' => 'observe', 'scopes' => self::EVERY_SCOPE,
            'description' => 'Observe keeps the vanilla AI packages. Drive lets Background Life move the NPC with its own packages.',
        ],
        self::BGL_RELATION => [
            'type' => 'choice', 'choices' => self::BGL_RELATIONS, 'choice_labels' => ['Detached', 'Companion'], 'default' => 'detached', 'scopes' => self::EVERY_SCOPE,
            'description' => 'Companion NPCs (spouses, followers, stewards) remember recent talks with the player, and carry out their orders. Any NPC with Send Letters on may write to the player.',
        ],
        // NPC scope only, like enrollment. A profile or global value cannot turn letters on or off for every NPC.
        self::BGL_LETTERS => [
            'type' => 'bool', 'default' => true, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Lets this NPC write letters to the player, whatever its schedule and relation. On when unset. Off stops scheduled letters and new letter requests, and cancels a letter that is still waiting, without cancelling a Run now that is also waiting. Letters already stored stay stored.',
        ],
        // NPC scope only. A profile or global value cannot turn new travel and trades on or off for every NPC.
        self::BGL_AUTO_ACTIONS => [
            'type' => 'bool', 'default' => true, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Lets this NPC start new travel and trades on a Background Life run. On when unset, so an NPC that already travels or trades keeps doing so. Off still writes thoughts, diary entries and letters, and Run now still runs, but does not ask for or store a new movement or deal. A trip or deal the game already has still finishes. Control, economy and schedule are unchanged.',
        ],
        // On by default, so a saved connector keeps working; off is a pause that changes no other setting.
        self::BGL_LLM_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Lets Background Life send model requests for thoughts, diaries, letters and Run now. Off pauses them and keeps the connector, the NPCs on the roster and their settings.',
        ],
        self::BGL_LLM_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'LLM connector Background Life uses. Leave empty to use the large tasks model; 0 turns its LLM work off.',
        ],
        self::BGL_TRACK_MAX_AGE_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [1, 168], 'default' => 24, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game hours before the position of an observed NPC is read again.',
        ],
        self::BGL_TRACK_DRIVE_MAX_AGE_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [1, 24], 'default' => 1, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game hours before the position of a driven NPC is read again.',
        ],
        // Own NPC value only, like enrollment. A profile or global value cannot turn hourly tracking on for every NPC.
        self::BGL_TRACK_HOURLY => [
            'type' => 'bool', 'default' => false, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Reads this NPC\'s position again after at most one game hour. Off uses the observed or driven refresh age. On never makes that age longer.',
        ],
        self::BGL_STANDARD_PERIOD_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [1, 72], 'default' => 8, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game hours between two runs of a standard Background Life NPC. Daily NPCs run once a game day.',
        ],
        self::BGL_BUDGET_CALLS_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 10000], 'default' => 60, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most LLM calls Background Life may send in one real hour; past it, its workers wait.',
        ],
        self::BGL_COURIER_FEE => [
            'unit' => 'gold',
            'type' => 'int', 'range' => [0, 10000], 'default' => 10, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Gold the courier takes from the player for each letter to a Background Life NPC. 0 is free.',
        ],
        self::BGL_COURIER_DELAY_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [1, 168], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game hours a letter from the player travels before its NPC receives it.',
        ],
        self::BGL_COURIER_TIMEOUT_SECONDS => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [30, 3600], 'default' => 180, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Real seconds the game\'s courier may take to reach the player. After that the letters are sent anyway, without a courier and without the fee.',
        ],
        self::BGL_COURIER_DAILY_LIMIT => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 100], 'default' => 0, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most letters the player may send in one game day. 0 is no limit.',
        ],
        self::BGL_ECONOMY => [
            'type' => 'choice', 'choices' => self::BGL_ECONOMIES, 'choice_labels' => ['Off', 'Simulate', 'Real'], 'default' => 'off', 'scopes' => self::EVERY_SCOPE,
            'description' => 'Simulate lets standard Background Life NPCs work, sell at the market and buy from merchants nearby: the server checks each deal and writes it to the ledger, but nothing changes in the game. Real does the same and then has the game move the gold and items.',
        ],
        self::BGL_JOB => [
            'type' => 'choice', 'choices' => BglJobs::KEYS_FOR_CONFIG, 'choice_labels' => ['None', 'Service', 'Laborer', 'Farmer', 'Miner', 'Hunter', 'Smith', 'Merchant', 'Innkeeper', 'Guard', 'Scribe', 'Bard'], 'default' => BglJobs::NONE, 'scopes' => self::EVERY_SCOPE,
            'description' => 'The job a Background Life NPC works at; the server decides what a shift earns. Miners and farmers bring back their bgl.job_item; the other jobs, service among them, earn gold. None: the NPC cannot work.',
        ],
        self::BGL_JOB_ITEM => [
            'type' => 'item', 'default' => '', 'scopes' => self::EVERY_SCOPE,
            'description' => 'What a Background Life miner or farmer brings back from a shift, by its in-game name (for example Iron Ore or Wheat). Empty, or a name the game does not know: the shift earns gold instead.',
        ],
        self::BGL_DIALOGUE_RETURN_HOME => [
            'type' => 'bool', 'default' => false, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Lets this NPC decide to return home during dialogue while Background Life can move them.',
        ],
        self::SCHEDULE_DIALOGUE => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Allow this NPC to agree to one-time or repeating plans during direct conversations.',
        ],
        self::SCHEDULE_BACKGROUND => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Let this driven NPC review shared CHIM commitments during Background Life reflection.',
        ],
        self::SCHEDULE_AUTHOR => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Allow this NPC to change player-authored CHIM routines in conversation or Background Life.',
        ],
        self::SCHEDULE_NOTIFY => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Show schedule proposals when the NPC agrees to change a routine.',
        ],
        self::BGL_ENCOUNTER_PARTICIPATE => [
            'type' => 'bool', 'default' => false, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Allow this NPC to take part in nearby Background Life fights. Both NPCs must opt in.',
        ],
        self::BGL_ENCOUNTER_INITIATE => [
            'type' => 'bool', 'default' => false, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Allow this participant to start a fight when Auto Actions is on.',
        ],
        self::BGL_ENCOUNTER_LETHAL => [
            'type' => 'bool', 'default' => false, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Allow this participant to die in a fight. Otherwise a lethal injury becomes incapacitation.',
        ],
        self::BGL_ENCOUNTER_LOOT => [
            'type' => 'bool', 'default' => false, 'scopes' => [self::SCOPE_NPC],
            'description' => 'Allow this winner to take plain, unequipped items from a defeated participant.',
        ],
        self::BGL_HOME => [
            'type' => 'place', 'default' => '', 'scopes' => self::EVERY_SCOPE,
            'description' => "The name of the place a driven Background Life NPC calls home, as the location catalog names it (for example Elysium Estate). Empty: where its trip started.",
        ],
        self::BGL_NEEDS_MAX_AWAKE_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [12, 72], 'default' => 30, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game hours a driven Background Life NPC may stay awake; past them it may only sleep, eat or go home, not set out on a new journey.',
        ],
        self::BGL_TRADE_SELL_FACTOR => [
            'unit' => 'factor',
            'type' => 'float', 'range' => [0.0, 1.0], 'default' => 0.5, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Share of an item's base value a Background Life NPC gets when it sells the item at the market.",
        ],
        self::BGL_TRADE_BUY_FACTOR => [
            'unit' => 'factor',
            'type' => 'float', 'range' => [1.0, 5.0], 'default' => 1.5, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Times an item's base value a Background Life NPC pays when it buys the item from a merchant (rounded up).",
        ],
        self::BGL_TRADE_MAX_VALUE => [
            'unit' => 'gold',
            'type' => 'int', 'range' => [1, 100000], 'default' => 1000, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most gold one Background Life sale may be worth; a bigger one is refused.',
        ],
        self::BGL_TRADE_MAX_PER_DAY => [
            'unit' => 'gold',
            'type' => 'int', 'range' => [1, 1000000], 'default' => 2000, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most gold of sales one Background Life NPC may make in one game day.',
        ],
        self::BGL_ANOMALY_GOLD_DELTA => [
            'unit' => 'gold',
            'type' => 'int', 'range' => [1, 1000000], 'default' => 3000, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most gold a Background Life NPC's deals may change in one game day; past it, its trading stops and the UI flags it.",
        ],
        // All off by default and global only; turning the engine off keeps the connector and the other quest settings.
        self::QUEST_ENGINE_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Turns on the Quest Engine for CHIM quests you activated. Turning it off keeps the chosen connector.',
        ],
        self::QUEST_ENGINE_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Decision connector for the Quest Engine. Empty uses the Decisions connector. Off (0) asks no model. A saved chat connector is left as stored and is not asked.',
        ],
        self::QUEST_DIALOGUE_INTENT_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Reads supported dialogue for quest intent with the Quest Engine connector.',
        ],
        self::QUEST_AI_PROGRESSION_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Moves an activated CHIM quest to its next step from supported dialogue. Works only when the Quest Engine and quest dialogue intent are also on.',
        ],
        self::QUEST_PLAYER_ONLY_ADVANCEMENT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'On by default: only dialogue from the player can move a quest forward. Turn it off to let an NPC deliver an eligible quest step.',
        ],
        // On by default; shadow mode is on by default too, so out of the box it only logs what it would do.
        // A value someone saved is kept: only an absent row takes this default.
        self::QUEST_VANILLA_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'On by default: lets the game ask which of the vanilla or modded quest lines it offers an NPC the player meant, using the Quest Engine connector. Off asks nothing, and the game stops sending its lines.',
        ],
        self::QUEST_VANILLA_SHADOW => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'On by default: vanilla quest decisions are only logged and the game is never told to run a line. Turn it off to let the game run the chosen line.',
        ],
        // The live-mode safety settings: they matter only once shadow mode is off.
        self::QUEST_VANILLA_SCOPE => [
            'type' => 'choice', 'choices' => ['allowlist', 'all'],
            'choice_labels' => ['Only allowed quests and plugins', 'Every quest not blocked'],
            'default' => 'allowlist', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Which quests a live decision may run a line of. Only allowed runs a line only when an allow rule names its quest or its plugin; every quest runs any line the block rules do not refuse.',
        ],
        self::QUEST_VANILLA_CONFIRM => [
            'type' => 'choice', 'choices' => ['ask', 'none'],
            'choice_labels' => ['Ask me first', 'Run without asking'],
            'default' => 'ask', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Ask me first shows the game line and lets you confirm or cancel before it runs; a cancel changes nothing. Run without asking runs it at once.',
        ],
        self::QUEST_VANILLA_MAX_RUNS_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [0, 60], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most game lines live decisions may run per real hour in a playthrough. 0 runs none.',
        ],
        self::QUEST_NPC_COMMENTS_CHANCE => [
            'unit' => 'percent', 'control' => 'chance',
            'type' => 'int', 'range' => [0, 100], 'default' => 10, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Percent chance that the NPC chosen to comment on a quest speaks. 0 never picks this NPC.',
        ],
        self::QUEST_NPC_COMMENTS_COOLDOWN_MINUTES => [
            'unit' => 'minutes',
            'type' => 'int', 'range' => [0, 60], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Minimum real minutes between two NPC quest comments in a playthrough. While it runs, the quest can still get the narrator’s comment. 0 means no cooldown.',
        ],
        self::LOCATION_VICINITY => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Tell NPCs which named place the player is at, or which location is near when the game names none.',
        ],
        self::LOCATION_NEAR_RADIUS => [
            'unit' => 'units',
            'type' => 'int', 'range' => [256, 65536], 'default' => 4096, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game units within which the player is "near" a location (4096 is one exterior cell).',
        ],
        self::LOCATION_AROUND_RADIUS => [
            'unit' => 'units',
            'type' => 'int', 'range' => [256, 262144], 'default' => 12288, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game units within which the player is "in the surroundings of" a location; further out only the hold is named.',
        ],
        // On when nothing is stored. An explicit false at global, the NPC defaults profile, a profile or the NPC turns it off at that level.
        self::MIDDLE_TERM_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => "Keeps a running summary of the NPC's recent memories. On unless an explicit off is stored.",
        ],
        self::MIDDLE_TERM_LLM_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'LLM connector that updates each NPC\'s recollections. Leave empty to use the large tasks model; 0 for none.',
        ],
        self::MIDDLE_TERM_MIN_MEMORIES => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 1000], 'default' => 10, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'New memories an NPC needs before its recollections are updated.',
        ],
        self::MIDDLE_TERM_KEEP => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 100], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Versions of recollections kept per NPC.',
        ],
        // Dynamic updates require global opt-in. Biography autofill runs independently.
        // An NPC has a dynamic profile only when it, its profile, the NPC defaults or Global say Yes (followers, usually).
        self::BIOGRAPHY_DYNAMIC_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Updates the selected profile fields and a short text of recent developments for NPCs whose Dynamic profile flag is set and whose profile is not locked. The backstory is never changed.",
        ],
        // NPC (its own dynamic_profile column) -> profile -> NPC defaults -> Global -> off; NpcDynamicBiographyDAO reads the same in SQL.
        self::BIOGRAPHY_DYNAMIC_NPC_DEFAULT => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_AND_PROFILE,
            'description' => 'Gives a dynamic profile to the NPCs whose own Dynamic Profile is Inherit. An NPC set to Yes or No keeps its own choice.',
        ],
        self::BIOGRAPHY_DYNAMIC_MIN_EVENTS => [
            'unit' => 'events',
            'type' => 'int', 'range' => [1, 1000], 'default' => 30, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'New events an NPC needs before its dynamic profile is updated, when no newer version of recollections exists.',
        ],
        self::BIOGRAPHY_DYNAMIC_MIN_UPDATE_EVENTS => [
            'unit' => 'events',
            'type' => 'int', 'range' => [0, 1000], 'default' => 5, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Fewest new events an NPC needs for any dynamic profile update, including updates triggered by new recollections or Update profile now. With fewer the update is skipped, so the model does not invent what did not happen. Force update ignores it. 0 turns the check off.',
        ],
        self::BIOGRAPHY_DYNAMIC_MAX_EVENTS => [
            'unit' => 'events',
            'type' => 'int', 'range' => [1, 500], 'default' => 60, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most events since the last update that one dynamic profile update reads.',
        ],
        self::BIOGRAPHY_DYNAMIC_MAX_EVENT_TOKENS => [
            'unit' => 'tokens',
            'type' => 'int', 'range' => [500, 32000], 'default' => 4000, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Rough token budget of the events one dynamic profile update reads.',
        ],
        self::BIOGRAPHY_DYNAMIC_MIN_INTERVAL_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [0, 8760], 'default' => 24, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game hours that must pass between two automatic updates of one NPC. Update profile now ignores it.',
        ],
        // NpcDynamicBiography resolves it: an NPC's own metadata.dynamic_biography_fields, else its profile level's valid list,
        // else the NPC defaults profile's, else the Global value, else NpcDynamicBiography::DEFAULT_FIELDS.
        self::BIOGRAPHY_DYNAMIC_FIELDS => [
            'type' => 'dynamic_biography_field_list', 'default' => NpcDynamicBiography::DEFAULT_FIELDS, 'scopes' => self::GLOBAL_AND_PROFILE,
            'description' => 'Choose which profile fields the dynamic profile may update from what the NPC lived. The backstory is never changed.',
        ],
        self::BIOGRAPHY_GENERATION_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Default connector for the Generate biography action. Leave empty to use the large background model, then the Characters & World model. Authors can pick another in the Generate Biography dialog.',
        ],
        self::QUEST_CREATION_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Allows Generate Draft in the AI Quest Manager.',
        ],
        self::QUEST_CREATION_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Model for Generate Draft. Leave empty to use the large tasks model.',
        ],
        self::BIOGRAPHY_AUTOFILL_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Writes a first biography in the background for an NPC with no biography and no matching template, once it has spoken enough lines in the current playthrough. Uses the biography generation connector, then the large tasks model, then the Characters & World model; locked profiles are never filled.',
        ],
        self::BIOGRAPHY_AUTOFILL_MIN_LINES => [
            'unit' => 'lines',
            'type' => 'int', 'range' => [10, 100], 'default' => 40, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Spoken lines an NPC with no biography needs in the current playthrough before its biography is written automatically.',
        ],
        // On by default; off leaves memories, summaries and middle-term memory as they are and only stops long-term recall.
        self::MEMORY_RECALL_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Recalls long-term memories that fit the conversation into the NPC's prompt, and keeps the one recalled after a reply for the next line. Off adds no recalled memories; recollections and memory summaries are unchanged.",
        ],
        self::MEMORY_RECALL_LIMIT => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 20], 'default' => 3, 'scopes' => self::GLOBAL_ONLY,
            'description' => "Most memories the search for the player's line adds to a prompt.",
        ],
        self::MINIME_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Uses MiniMe for memory embeddings and to decide whether a line needs memories.',
        ],
        self::MINIME_URL => [
            // MiniMe v2 (memory trigger, embeddings) on its local port; tests/memory-eval.php recalls best with it on.
            'type' => 'url', 'default' => 'http://127.0.0.1:8092', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Base address of MiniMe v2, such as http://127.0.0.1:8092.',
        ],
        // Off until benchmarked: only the chat model's action list changes, never the decision options or the action IDs.
        self::DIALOGUE_ACTIONS_FAMILY_LINES => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Lists related actions as one line in the NPC prompt, such as one line for all companion orders. Off lists each action on its own line.',
        ],
        // 0 means speech input (push-to-talk) is off; any other value must name a stored STT connector.
        self::STT_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [0, 2147483647], 'default' => 0, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'STT connector that turns push-to-talk recordings into text; 0 for none.',
        ],
        self::OPEN_MIC_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Listen for your voice without holding a key. Needs an STT connector. The game\'s Open mic key mutes and unmutes it; push-to-talk keeps working.',
        ],
        self::OPEN_MIC_END_DELAY_MS => [
            'unit' => 'ms',
            'type' => 'int', 'range' => [300, 3000], 'default' => 800, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Milliseconds of quiet after you stop talking before the line is sent.',
        ],
        self::OPEN_MIC_MIN_SPEECH_MS => [
            'unit' => 'ms',
            'type' => 'int', 'range' => [200, 2000], 'default' => 400, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Shortest speech, in milliseconds, that is sent. Shorter sounds such as coughs are ignored.',
        ],
        // Empty is automatic: the game uses its calibrated levels, else a margin over the noise it measures.
        self::OPEN_MIC_MARGIN_DB => [
            'unit' => 'dB',
            'type' => 'int', 'range' => [3, 30], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'How many decibels above the background noise counts as speech. Empty is automatic. Raise it if open mic hears noise; lower it if it misses quiet speech.',
        ],
        self::OPEN_MIC_NPC_VOICE_POLICY => [
            'type' => 'choice', 'choices' => ['gate', 'barge_in'],
            'choice_labels' => ['Ignore my voice while NPCs speak', 'Interrupt NPCs when I speak'],
            'default' => 'gate', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'While an NPC is speaking, open mic either stops listening or lets you interrupt. Interrupting needs clear, sustained speech; a headset is recommended.',
        ],
        self::OPEN_MIC_PAUSE_IN_COMBAT => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Stop listening while you are in combat. Push-to-talk still works.',
        ],
        self::OPEN_MIC_LOUDNESS_SPEECH_MODE => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'After calibration, send quiet open mic lines as whispers and loud ones as shouts. A speech mode chosen in the chat window wins.',
        ],
        self::OPEN_MIC_DEVICE_ID => [
            'type' => 'audio_device', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Windows ID of the microphone the game records from, chosen in the game\'s Settings window. Empty uses the [Voice] MicrophoneDeviceId in chim.ini, else the Windows default.',
        ],
        self::OPEN_MIC_NOISE_FLOOR_DBFS => [
            'unit' => 'dBFS',
            'type' => 'float', 'range' => [-120.0, 0.0], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Background noise level measured by the game\'s microphone calibration, in dBFS. Empty until calibrated.',
        ],
        self::OPEN_MIC_SPEECH_LEVEL_DBFS => [
            'unit' => 'dBFS',
            'type' => 'float', 'range' => [-120.0, 0.0], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your normal speaking level measured by the game\'s microphone calibration, in dBFS. Empty until calibrated.',
        ],
        self::OPEN_MIC_MAX_PER_MINUTE => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 60], 'default' => 12, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most open mic lines transcribed per minute, so a noisy room cannot run up a paid speech provider. Push-to-talk is not counted.',
        ],
        self::SPEECH_ECHO_GUARD => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Drop a transcript that repeats what an NPC just said, which happens when the microphone hears the speakers.',
        ],
        self::SPEECH_FILLER_FILTER => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Drop the filler text some speech models invent for short, near-silent recordings, such as "Thank you."',
        ],
        self::TTS_FILLER_VOICES => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'NPCs may hesitate briefly while a reply is pending. Manage lines in TTS Studio under Filler Lines. Enabled clips are generated in the background for each voice. Paid voice providers may charge for them.',
        ],
        self::TTS_PRONUNCIATION_RULES => [
            'type' => 'pronunciation', 'default' => [], 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Words the TTS voice says as another spelling, such as Jarl as Yarl; subtitles keep the written word.',
        ],
        self::TTS_PRONUNCIATION_DEFAULTS => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Applies the built-in Skyrim pronunciations after the pronunciation rules.',
        ],
        self::NPC_TTS_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Global NPC voice connector, for NPCs whose profile chooses none. Empty leaves the NPC without a voice connector.',
        ],
        self::VISION_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Global vision connector, for NPCs whose profile chooses none; empty disables vision.',
        ],
        self::USE_SOULGAZE_AUTHORIZED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Allows the Use Soul Gaze action when the listener has a vision connector. Off until this is turned on. The game flag alone does not offer it or call the vision provider.',
        ],
        // Off, no background frame is accepted and the game is told not to capture any.
        self::VISION_BACKGROUND_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Describes NPCs and places in the background from game frames. Each description is one image call to the vision connector.',
        ],
        self::VISION_BACKGROUND_INTERVAL_SECONDS => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [30, 3600], 'default' => 120, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Lowest time between two background descriptions, in seconds.',
        ],
        self::VISION_BACKGROUND_CALLS_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 60], 'default' => 12, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most background descriptions per real hour.',
        ],
        self::VISION_BACKGROUND_SUBJECTS_PER_SESSION => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 500], 'default' => 40, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most NPCs and places described in the background per game session.',
        ],
        self::VISION_BACKGROUND_NPC_REFRESH_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [1, 720], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Real hours before the look of an NPC is described again.',
        ],
        self::VISION_BACKGROUND_LOCATION_REFRESH_HOURS => [
            'unit' => 'hours',
            'type' => 'int', 'range' => [1, 720], 'default' => 720, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Real hours before the look of a place is described again. Places rarely change, so the default is 30 days.',
        ],
        self::VISION_GALLERY_KEEP_IMAGES => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Keeps each Soulgaze frame you ask for (key, chat menu, Use Soul Gaze) in the Soulgaze gallery. Background frames are never kept. Frames show the whole game window, HUD and subtitles included.',
        ],
        self::VISION_GALLERY_MAX_MEGABYTES => [
            'unit' => 'MB',
            'type' => 'int', 'range' => [64, 102400], 'default' => 2048, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Space the Soulgaze gallery may use, in megabytes. New captures, uploads and tool results are refused once it is full.',
        ],
        // The one switch of item descriptions: off, the game draws no item pictures and nothing is stored or described.
        self::VISION_ITEMS_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Describes items that have no description yet, once each: the item you look at, and slowly the items you and nearby NPCs carry or wear. The look comes from a Phantasm picture (one image call to the vision connector), followed by the game\'s own item text. Off: no item pictures and no descriptions.',
        ],
        self::VISION_ITEMS_CALLS_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 120], 'default' => 20, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most items described from pictures per real hour.',
        ],
        self::VISION_NPC_PORTRAIT_STYLE => [
            'type' => 'choice', 'choices' => ['headshot', 'full_body'], 'choice_labels' => ['Headshot', 'Full Body'],
            'default' => 'headshot', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Choose which saved picture CHIM shows for NPCs. Appearance descriptions always use the headshot.',
        ],
        // all by default: every NPC with an empty appearance gets one, held to calls_per_hour.
        self::VISION_PORTRAIT_APPEARANCE_MODE => [
            'type' => 'choice', 'choices' => ['off', 'created', 'all'], 'choice_labels' => ['Off', 'Created characters', 'Every NPC'],
            'default' => 'all', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Fills an empty NPC appearance from the NPC portrait the game takes, with one vision call per NPC. created: only characters made in the Character Creator. all: every NPC except objects and locked profiles. A written appearance is never replaced.',
        ],
        self::VISION_PORTRAIT_APPEARANCE_CALLS_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 120], 'default' => 20, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most appearances described from portraits per real hour. An NPC over the limit keeps an empty appearance until its portrait is refreshed.',
        ],
        // Off by default: every styled portrait is one image tool call, usually paid.
        self::VISION_AUTO_PORTRAIT_MODE => [
            'type' => 'choice', 'choices' => ['off', 'favorites', 'all'], 'choice_labels' => ['Off', 'Favorites Only', 'All NPCs'],
            'default' => 'off', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Makes a styled copy of the portrait the game takes of an NPC, with the Portrait Image Tool and Portrait Art Style. favorites: only favourite NPCs. all: every NPC with a game portrait, favourites first. One image call per NPC, held to the hourly limit. A portrait you chose or uploaded is never covered, and deleting a styled copy keeps that NPC on its game portrait.',
        ],
        self::VISION_AUTO_PORTRAIT_TOOL => [
            'type' => 'choice',
            'choices' => ['auto', 'none', 'reimagine_comfy', 'reimagine_gpt', 'reimagine_kontext', 'reimagine_klein', 'reimagine_grok', 'reimagine_openrouter'],
            'choice_labels' => ['Automatic', 'None', 'ComfyUI (local)', 'GPT Image', 'Replicate FLUX Kontext', 'Replicate FLUX.2 Klein', 'Replicate Grok Imagine', 'OpenRouter Gemini'],
            'default' => 'auto', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Soulgaze gallery tool that draws Auto NPC Portraits. auto: the tool of your vision connector\'s provider (OpenRouter Gemini for OpenRouter, GPT Image for OpenAI, ComfyUI for a local connector, none without a vision connector). None: no portraits are made. ComfyUI runs on this server; the others are paid providers that need their API key.',
        ],
        self::VISION_AUTO_PORTRAIT_STYLE => [
            'type' => 'choice', 'choices' => ['painted_fantasy', 'fantasy_cartoon', 'semi_realistic', 'ink_watercolour', 'custom'],
            'choice_labels' => ['Painted Fantasy', 'Fantasy Cartoon', 'Semi-Realistic', 'Ink And Watercolour', 'Custom'],
            'default' => 'painted_fantasy', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Art style of every Auto NPC Portrait. custom: uses Custom Style Prompt. Changing the style only affects portraits made afterwards.',
        ],
        self::VISION_AUTO_PORTRAIT_CUSTOM_PROMPT => [
            'type' => 'multiline_text', 'default' => '', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Your art style instruction for Portrait Art Style custom, up to 4,000 characters. CHIM always adds that the picture is a tasteful head-and-shoulders portrait of the same character. Blank uses Painted Fantasy.',
        ],
        self::VISION_AUTO_PORTRAIT_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 30], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Most Auto NPC Portraits made per real hour. The rest wait for the next hour.',
        ],
        self::PERCEPTION_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Reads the game scan of what an NPC can see from its own eyes (people and objects in its line of sight) into the replies of that NPC. No provider is called.',
        ],
        self::PERCEPTION_MAX_AGE_MINUTES => [
            'unit' => 'minutes',
            'type' => 'int', 'range' => [1, 1440], 'default' => 30, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game minutes a scan stays in the prompt; an older scan is left out until the game sends a new one.',
        ],
        self::PERCEPTION_IMAGE_MODE => [
            'type' => 'choice', 'choices' => ['off', 'shared', 'blink'], 'choice_labels' => ['Off', 'Shared view', 'Blink (experimental)'], 'default' => 'off', 'scopes' => self::GLOBAL_ONLY,
            'description' => 'A picture of what the NPC sees, described by its vision connector (one paid call each). shared: only when your own view matches the NPC view. blink: the camera jumps to the NPC eyes for one frame (experimental). Off by default.',
        ],
        self::PERCEPTION_IMAGE_COOLDOWN_MINUTES => [
            'unit' => 'minutes',
            'type' => 'int', 'range' => [1, 1440], 'default' => 10, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Game minutes before the same NPC view picture is taken again.',
        ],
        self::PERCEPTION_IMAGE_CALLS_PER_HOUR => [
            'unit' => 'count',
            'type' => 'int', 'range' => [1, 120], 'default' => 6, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'NPC view pictures described per real hour, over all NPCs.',
        ],
        self::PERCEPTION_NOTICE_ENABLED => [
            'type' => 'bool', 'default' => true, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Writes a private note to the NPC history when it notices something notable in its line of sight, such as a body or a hostile; once per game day for each sighting.',
        ],
        self::DIARY_CONNECTOR_ID => [
            'unit' => 'connector',
            'type' => 'int', 'range' => [1, 2147483647], 'default' => null, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Diary model for NPC and player diaries whose profile has no Diary Connector. Leave empty to use the large background model.',
        ],
        self::DIARY_COOLDOWN_SECONDS => [
            'unit' => 'seconds',
            'type' => 'int', 'range' => [10, 1200], 'default' => 120, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Real seconds an NPC waits between two automatic diary attempts after a wait; a failed attempt counts too.',
        ],
        self::DIARY_HISTORY_EVENTS => [
            'unit' => 'events',
            'type' => 'int', 'range' => [5, 60], 'default' => 30, 'scopes' => self::EVERY_SCOPE,
            'description' => "How many of the NPC's most recent events a diary reads: since its last page for an automatic diary (what it said, heard and saw, other NPCs' lines included), and the newest dialogue lines for a diary you ask for.",
        ],
        self::DIARY_AUTO_ENABLED => [
            'type' => 'bool', 'default' => false, 'scopes' => self::EVERY_SCOPE,
            'description' => "Auto Diary: lets the NPC write automatic diary entries, in every playthrough. Turning it On allows CHIM to send the NPC's name and up to 30 of its lines to you to the Diary Connector of its profile (Settings, Profiles), or the global Diary model when the profile has none. Auto Diary Wait and Nearby waits & sleeps choose when. Off by default.",
        ],
        self::DIARY_AUTO_WAIT => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Auto Diary Wait: while Auto Diary is On, the NPC writes a diary entry after a finished wait with it in your party. On by default.',
        ],
        self::DIARY_AUTO_NEARBY => [
            'type' => 'bool', 'default' => true, 'scopes' => self::EVERY_SCOPE,
            'description' => 'Nearby waits & sleeps: while Auto Diary is On, the NPC writes a diary entry after a finished wait or sleep with it near you but not in your party. On by default.',
        ],
        self::DIARY_PROMPT => [
            'type' => 'multiline_text', 'default' => self::DIARY_PROMPT_DEFAULT, 'scopes' => [self::SCOPE_GLOBAL, self::SCOPE_PROFILE],
            'description' => 'Instruction for an automatic NPC diary after a wait. #HERIKA_NAME# is the NPC and #PLAYER_NAME# the player.',
        ],
        self::UI_FAVORITE_SETTINGS => [
            'type' => 'setting_key_list', 'default' => self::DEFAULT_FAVORITE_SETTINGS, 'scopes' => self::GLOBAL_ONLY,
            'description' => 'Settings shown on the Common tab of the web and in-game settings, in order. Star a setting to add it.',
        ],
    ];

    /**
     * The keys used before the dotted names; they are still accepted, so old clients keep working.
     *
     * @var array<string, string>
     */
    private const LEGACY_KEYS = [
        'PLAYER_TTS' => self::PLAYER_TTS,
        'PLAYER_VOICE_ID' => self::PLAYER_VOICE_ID,
        'CONTEXT_MAX_EVENTS' => self::CONTEXT_MAX_EVENTS,
        'CONTEXT_MAX_TOKENS' => self::CONTEXT_MAX_TOKENS,
        'MIDDLE_TERM_LLM_CONNECTOR_ID' => self::MIDDLE_TERM_LLM_CONNECTOR_ID,
        'MIDDLE_TERM_MIN_MEMORIES' => self::MIDDLE_TERM_MIN_MEMORIES,
        'MIDDLE_TERM_KEEP' => self::MIDDLE_TERM_KEEP,
        'MINIME_ENABLED' => self::MINIME_ENABLED,
        'MINIME_URL' => self::MINIME_URL,
        'MEMORY_RECALL_LIMIT' => self::MEMORY_RECALL_LIMIT,
    ];

    // Words accepted as booleans in profile and NPC metadata, which is edited as free-form JSON.
    public const TRUE_WORDS = ['1', 'true', 'yes', 'on'];
    public const FALSE_WORDS = ['0', 'false', 'no', 'off'];

    private const MAX_VOICE_ID_LENGTH = 128;
    // A Windows audio endpoint ID, such as {0.0.1.00000000}.{GUID}, with room for driver-specific forms.
    private const MAX_AUDIO_DEVICE_ID_LENGTH = 512;
    private const MAX_PLACE_LENGTH = 100;
    private const MAX_URL_LENGTH = 512;

    /**
     * The overrides of the NPCs already looked up by this instance: their own, their profile's and the profile ID.
     *
     * @var array<int, array{npc: array<string, mixed>, enrollment: mixed, profile: array<string, mixed>, profile_id: int|null, follower: bool}>
     */
    private array $owners = [];

    /**
     * The NPC defaults profile's overrides and ID, read once by this instance when a resolution first needs them.
     *
     * @var array{overrides: array<string, mixed>, id: int|null}|null
     */
    private ?array $npcDefaults = null;

    /**
     * Unsaved Global values a prompt preview reads in place of the stored ones, by key; set only inside withPreviewGlobals().
     *
     * @var array<string, array{present: bool, value: mixed}>|null
     */
    private static ?array $previewGlobals = null;

    /**
     * Runs $read with unsaved Global values in place of the stored ones, for a prompt preview that writes nothing.
     *
     * Each key must be a published setting with a Global scope and each present value must pass the setting's
     * validation, or nothing runs. An absent value reads as the default, as after Reset. The values apply only to
     * this process and only until $read returns.
     *
     * @param array<string, array{present: bool, value?: mixed}> $values
     * @throws InvalidArgumentException When a key or a value is not accepted.
     */
    public static function withPreviewGlobals(array $values, callable $read): mixed
    {
        $config = new self();
        $checked = [];
        foreach ($values as $key => $entry) {
            $key = self::normalizeKey((string) $key);
            if (!self::isPublished($key) || !self::hasGlobalScope($key) || !is_array($entry) || !is_bool($entry['present'] ?? null)) {
                throw new InvalidArgumentException('A previewed setting is not accepted.');
            }
            $checked[$key] = $entry['present']
                ? ['present' => true, 'value' => $config->validateValue($key, $entry['value'] ?? null)]
                : ['present' => false, 'value' => null];
        }
        self::$previewGlobals = $checked;
        try {
            return $read();
        } finally {
            self::$previewGlobals = null;
        }
    }

    /**
     * Puts the previewed Global values over stored ones read by key; an absent one removes the stored value.
     *
     * @param array<string, mixed> $stored
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private static function withPreviewValues(array $stored, array $keys): array
    {
        foreach (array_intersect_key(self::$previewGlobals ?? [], array_flip($keys)) as $key => $preview) {
            if ($preview['present']) {
                $stored[$key] = $preview['value'];
            } else {
                unset($stored[$key]);
            }
        }

        return $stored;
    }

    /**
     * Tells whether the player's TTS voice speaks the player's lines.
     */
    public static function getPlayerTts(): bool
    {
        return (new self())->get(self::PLAYER_TTS) === true;
    }

    /**
     * Returns the TTS voice name used for the player's own lines, or '' for the provider default.
     */
    public static function getPlayerVoiceId(): string
    {
        return (string) (new self())->get(self::PLAYER_VOICE_ID);
    }

    /**
     * Returns the voice filter ID for the player's own lines, or "none" when the stored value cannot be read or used.
     *
     * The one safe read for both Player speech routes: an unknown stored value
     * gives "none", and a failed read is logged and gives "none" too, so the
     * line is delivered dry instead of failing.
     */
    public static function getPlayerTtsFilterPreset(): string
    {
        try {
            return VoiceFilterCatalog::normalize((new self())->get(self::PLAYER_TTS_FILTER_PRESET));
        } catch (Throwable $exception) {
            Logger::log(Logger::ERROR, 'ConfigManager',
                'Player voice filter setting unavailable (' . $exception::class . '), sending dry audio.');

            return VoiceFilterCatalog::NONE;
        }
    }

    /** Reads the selected player connector and rejects malformed stored values. */
    public static function getPlayerTtsConnectorId(): int
    {
        $config = new self();

        return $config->validateValue(self::PLAYER_TTS_CONNECTOR_ID, $config->get(self::PLAYER_TTS_CONNECTOR_ID));
    }

    /**
     * Returns the most events a dialogue prompt may include as history.
     */
    public static function getContextMaxEvents(): int
    {
        return (int) (new self())->get(self::CONTEXT_MAX_EVENTS);
    }

    /**
     * Returns the rough token budget of the history in a dialogue prompt.
     */
    public static function getContextMaxTokens(): int
    {
        return (int) (new self())->get(self::CONTEXT_MAX_TOKENS);
    }

    /**
     * Returns the open mic settings the game reads, keyed by their name after "speech.open_mic.".
     *
     * A stored value that no longer passes its setting's check is answered as that setting's default,
     * so the game never receives a value outside the documented range. Nothing is written.
     *
     * @return array<string, mixed>
     */
    public static function openMicSettings(): array
    {
        $config = new self();
        $stored = $config->getMany(...self::OPEN_MIC_KEYS);
        $settings = [];
        foreach (self::OPEN_MIC_KEYS as $key) {
            // A stored null (only possible by hand) is answered as the default too, like any other unusable value.
            $value = $stored[$key] ?? self::SETTINGS[$key]['default'];
            if ($value !== null) {
                try {
                    $value = $config->validateValue($key, $value);
                } catch (InvalidArgumentException) {
                    $value = self::SETTINGS[$key]['default'];
                }
            }
            $settings[substr($key, strlen('speech.open_mic.'))] = $value;
        }

        return $settings;
    }

    /** Return only game-facing tuning. Model identities and decision policy stay on the server. */
    public function conversationSettings(): array {
        $fields = ['enabled', 'max_turns', 'background', 'delay', 'volume', 'group_size', 'members', 'orders',
            'gap', 'variation', 'overlap', 'overlap_ms', 'voices', 'generations', 'sneaking', 'combat'];
        $keys = array_map(static fn (string $field): string => 'conversations.' . $field, $fields);

        return array_combine($fields, $this->getMany(...$keys));
    }

    /**
     * Returns the MiniMe base URL when MiniMe is switched on and has a URL, or null when it is off.
     */
    public static function getMiniMeUrl(): ?string
    {
        $settings = (new self())->getMany(self::MINIME_ENABLED, self::MINIME_URL);
        $url = (string) $settings[self::MINIME_URL];

        return $settings[self::MINIME_ENABLED] === true && $url !== '' ? $url : null;
    }

    /**
     * Returns the most memories the search before the LLM call adds to a prompt.
     */
    public static function getMemoryRecallLimit(): int
    {
        return (int) (new self())->get(self::MEMORY_RECALL_LIMIT);
    }

    /**
     * Returns a setting's global value, stored or default.
     *
     * A setting without a Global scope always gives its default: a stray
     * stored global row for it is ignored.
     */
    public function get(string $key): mixed
    {
        $key = self::normalizeKey($key);
        if (isset(self::$previewGlobals[$key])) {
            return $this->acceptedGlobalValue($key, self::$previewGlobals[$key]['value'], self::$previewGlobals[$key]['present']);
        }
        $setting = self::hasGlobalScope($key) ? ConfigSetting::findByKey($key) : null;

        return $this->acceptedGlobalValue($key, $setting?->getValue(), $setting !== null);
    }

    /**
     * Returns a stored global value, or the default when the row is absent.
     *
     * An exact layered flag accepts only a JSON boolean, so a stray global value stays off.
     */
    private function acceptedGlobalValue(string $key, mixed $stored, bool $present): mixed
    {
        if (!$present) {
            return self::SETTINGS[$key]['default'];
        }
        if (self::isExactLayeredFlag($key)) {
            return is_bool($stored) ? $stored : self::SETTINGS[$key]['default'];
        }

        return $stored;
    }

    /** Tells whether a setting declares a Global scope, so that a stored global row for it counts. */
    private static function hasGlobalScope(string $key): bool
    {
        return in_array(self::SCOPE_GLOBAL, self::SETTINGS[$key]['scopes'], true);
    }

    /**
     * Returns several global values, stored or default, by key, in one unlocked read of the table (ConfigSetting::readValues()).
     *
     * As in get(), a setting without a Global scope gives its default.
     *
     * @return array<string, mixed>
     */
    public function getMany(string ...$keys): array
    {
        $keys = array_map(self::normalizeKey(...), $keys);
        $stored = self::withPreviewValues(ConfigSetting::readValues($keys), $keys);

        return array_combine($keys, array_map(
            fn (string $key): mixed => $this->acceptedGlobalValue(
                $key,
                $stored[$key] ?? null,
                self::hasGlobalScope($key) && array_key_exists($key, $stored)
            ),
            $keys
        ));
    }

    /**
     * Returns global values, stored or default, read from the table rather than the entity cache and held until the transaction ends.
     *
     * For checks that must see what another connection has stored, such as
     * a worker's capture and publication: inside a transaction no stored
     * value, or a key's first value, can change until it ends (see
     * ConfigSettingDAO::findLocked()). Values come in the order of $keys.
     * As in get(), a setting without a Global scope gives its default.
     *
     * @return list<mixed>
     */
    public function getLocked(string ...$keys): array
    {
        $keys = array_map(self::normalizeKey(...), $keys);
        $stored = self::withPreviewValues(ConfigSetting::findLockedValues($keys), $keys);

        return array_map(fn (string $key): mixed => $this->acceptedGlobalValue(
            $key,
            $stored[$key] ?? null,
            self::hasGlobalScope($key) && array_key_exists($key, $stored)
        ), $keys);
    }

    /**
     * Tells whether a boolean setting is on for one NPC, or globally when the NPC is null.
     */
    public function isOn(string $key, ?int $characterId = null): bool
    {
        return ($characterId === null ? $this->get($key) : $this->getForCharacter($key, $characterId)) === true;
    }

    /**
     * Reads dialogue.rechat.allow_actions from the database for one NPC.
     *
     * Read the assigned profile and NPC defaults together. Missing NPCs stay speech-only.
     */
    public function rechatActionsEnabled(int $characterId): bool
    {
        return $this->liveScopedBoolean(self::RECHAT_ALLOW_ACTIONS, $characterId);
    }

    /** Reads the NPC's Prompt sections list live, past the request and entity caches. */
    public function listenerFactionsEnabled(int $characterId): bool
    {
        return $this->promptSectionKeptLive('character.groups', $characterId);
    }

    /** Checks the NPC's Prompt sections list before requesting or using nearby item context. */
    public function nearbyItemsEnabled(int $characterId): bool
    {
        return $this->promptSectionKeptLive('ground_items', $characterId);
    }

    /** Checks the NPC's Prompt sections list before using nearby public group names. Left out leaves that reading out. */
    public function nearbyActorFactionsEnabled(int $characterId): bool
    {
        return $this->promptSectionKeptLive('nearby_actors.factions', $characterId);
    }

    /**
     * Tells whether the NPC's Prompt sections list keeps this part, read live: its own list, its profile's, the NPC
     * defaults profile's, then Global, from one query past the request and entity caches. A missing NPC gets none.
     */
    private function promptSectionKeptLive(string $section, int $characterId): bool
    {
        $key = self::CONTEXT_PROMPT_EXCLUDED_SECTIONS;
        $row = $this->liveInheritanceRow($key, $characterId);
        if ($row === false) {
            return false;
        }
        $list = null;
        foreach (['npc_metadata', 'profile_metadata', 'defaults_metadata'] as $field) {
            $metadata = is_string($row[$field]) ? json_decode($row[$field], true) : null;
            $list = $this->overrideValue($key, self::overridesOf(is_array($metadata) ? $metadata : null));
            if ($list !== null) {
                break;
            }
        }
        $list ??= $row['global_value'] === null ? self::SETTINGS[$key]['default'] : json_decode((string) $row['global_value'], true);

        return !is_array($list) || !in_array($section, $list, true);
    }

    /**
     * Tells whether the NPC's Prompt sections list leaves this part out, so the game is not asked for data the prompt drops.
     *
     * The list is the one control for the parts it names.
     */
    public function promptSectionLeftOut(string $section, int $characterId): bool
    {
        $candidate = $this->explain(self::CONTEXT_PROMPT_EXCLUDED_SECTIONS, $characterId)['value'];
        $sections = $this->appliedOverride(self::CONTEXT_PROMPT_EXCLUDED_SECTIONS, [self::OVERRIDES_FIELD => [self::CONTEXT_PROMPT_EXCLUDED_SECTIONS => $candidate]]);

        return is_array($sections) && in_array($section, $sections, true);
    }

    /**
     * Reads one boolean from the live inheritance row, using only the scopes that setting declares.
     *
     * A missing NPC is off. Levels the setting does not declare are ignored, so they cannot grant it.
     */
    private function liveScopedBoolean(string $key, int $characterId): bool
    {
        $key = self::normalizeKey($key);
        if (self::SETTINGS[$key]['type'] !== 'bool' || $characterId < 1) {
            return false;
        }
        if (!self::isPublished($key)) {
            return self::SETTINGS[$key]['default'] === true;
        }
        $row = $this->liveInheritanceRow($key, $characterId);
        if ($row === false) {
            return false;
        }
        if (self::isExactLayeredFlag($key)) {
            $stored = $row['global_value'];
            return $this->exactLayeredFromRow($key, $row, is_string($stored) ? json_decode($stored) : $stored);
        }
        $scopes = self::SETTINGS[$key]['scopes'];
        if (in_array(self::SCOPE_NPC, $scopes, true)) {
            $npc = $this->liveOverride($key, $row['npc_metadata']);
            if ($npc !== null) {
                return $npc === true;
            }
        }
        if (in_array(self::SCOPE_PROFILE, $scopes, true)) {
            $profile = $this->liveProfileOverride($key, $row);
            if ($profile !== null) {
                return $profile === true;
            }
            $defaults = $this->liveOverride($key, $row['defaults_metadata']);
            if ($defaults !== null) {
                return $defaults === true;
            }
        }
        if (in_array(self::SCOPE_GLOBAL, $scopes, true)) {
            return $this->liveGlobalFlag($key, $row['global_value']);
        }

        return self::SETTINGS[$key]['default'] === true;
    }

    /**
     * Returns an exact layered flag from one inheritance row.
     *
     * The NPC's exact boolean wins, then the boolean on the named profile that row assigns,
     * then an exact global boolean, then the default. NPC defaults do not count.
     *
     * @param array<string, mixed> $row
     */
    private function exactLayeredFromRow(string $key, array $row, mixed $globalValue): bool
    {
        $assigned = self::storedInt($row['npc_profile_id'] ?? null);
        $defaultsId = self::storedInt($row['defaults_profile_id'] ?? null);
        $named = $assigned !== null && ($row['profile_role'] ?? null) === null && ($defaultsId === null || $assigned !== $defaultsId);
        $npc = $this->liveOverride($key, $row['npc_metadata'] ?? null);
        $profile = $named ? $this->liveOverride($key, $row['profile_metadata'] ?? null) : null;

        $value = $npc ?? $profile ?? $this->acceptedGlobalValue($key, $globalValue, $globalValue !== null);

        return $value === true;
    }

    /**
     * Returns the profile value explain() would use, or null when that level leaves the key open.
     *
     * An unassigned NPC inherits directly from Global.
     * @param array<string, mixed> $row
     */
    private function liveProfileOverride(string $key, array $row): mixed
    {
        return $row['profile_role'] === null ? $this->liveOverride($key, $row['profile_metadata']) : null;
    }

    /** Returns one metadata override, or null when that object does not hold a valid value. */
    private function liveOverride(string $key, mixed $raw): mixed
    {
        return $this->overrideValue($key, self::overridesOf($this->liveMetadata($raw)));
    }

    /**
     * Returns metadata from a live row, whether the driver left the JSON as text or decoded it.
     *
     * @return array<string, mixed>|null
     */
    private function liveMetadata(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /** Returns a stored global boolean, or the default when the row is absent or not a boolean. */
    private function liveGlobalFlag(string $key, mixed $raw): bool
    {
        if ($raw === null) {
            return self::SETTINGS[$key]['default'] === true;
        }
        $value = is_string($raw) ? json_decode($raw) : $raw;

        return $value === true || $value === false ? $value : self::SETTINGS[$key]['default'] === true;
    }

    /**
     * Reads the NPC, profile, NPC defaults and global rows in one statement.
     *
     * The statement bypasses the entity cache. The NPC
     * defaults row are read with the NPC, so every level matches that row.
     *
     * @return array<string, mixed>|false
     */
    private function liveInheritanceRow(string $key, int $characterId): array|false
    {
        $row = Database::getEntityManager()->getConnection()->fetchAssociative(
            'SELECT n.profile_id AS npc_profile_id, n.metadata AS npc_metadata,
                    p.metadata AS profile_metadata, p.settings_role AS profile_role,
                    d.id AS defaults_profile_id, d.metadata AS defaults_metadata,
                    c.config_value AS global_value
             FROM core_npc n
             LEFT JOIN core_profiles p ON p.id = n.profile_id
             LEFT JOIN core_profiles d ON d.settings_role = :defaults_role
             LEFT JOIN core_config_setting c ON c.config_key = :config_key
             WHERE n.character_id = :character_id',
            ['defaults_role' => self::NPC_DEFAULTS_ROLE,
                'config_key' => $key, 'character_id' => $characterId]
        );

        return $row === false ? false : $this->withFollowerProfile($row, $characterId);
    }

    /** Returns an integer stored by either driver, or null when the column is empty. */
    private static function storedInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Only an automatically enrolled NPC without a personal control setting follows the two thresholds.
     * A fresh read at dispatch catches a player disabling Drive during generation or before a retry.
     */
    public function automaticBglControl(int $characterId): ?string {
        $metadata = $this->jsonObject(Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT metadata FROM core_npc WHERE character_id = :id', ['id' => $characterId]
        ));
        return $this->automaticControl($metadata[BglEnrollment::MARKER] ?? null, self::overridesOf($metadata));
    }

    /**
     * Only a recorded qualification in this playthrough can give an NPC automatic movement.
     * The thresholds can change while the marker remains in the save.
     */
    private function automaticControl(mixed $marker, array $settings): ?string {
        if (!is_array($marker) || array_key_exists(self::BGL_CONTROL, $settings)) {
            return null;
        }
        if (($settings[self::BGL_ENABLED] ?? null) !== true || !is_int($marker['drive_events'] ?? null)
            || !is_string($marker['playthrough_id'] ?? null) || $marker['playthrough_id'] !== Playthrough::findActiveId()) {
            return 'observe';
        }
        $rules = $this->getMany(self::BGL_AUTO_DRIVE_ENABLED, self::BGL_AUTO_ENROLL_MIN_EVENTS, self::BGL_AUTO_DRIVE_MIN_EVENTS);
        $minimum = max($rules[self::BGL_AUTO_ENROLL_MIN_EVENTS], $rules[self::BGL_AUTO_DRIVE_MIN_EVENTS]);
        return $rules[self::BGL_AUTO_DRIVE_ENABLED] === true && $marker['drive_events'] >= $minimum ? 'drive' : 'observe';
    }

    /**
     * Returns the value that applies to one NPC: its own, else its profile's, else the global one.
     */
    public function getForCharacter(string $key, int $characterId): mixed
    {
        return $this->explain($key, $characterId)['value'];
    }

    /**
     * Returns the values that apply to one NPC from one database read, ignoring this instance's cache and Doctrine's entity cache.
     *
     * getForCharacter() keeps the NPC it already loaded. A worker that publishes
     * after a provider call uses this, so a setting changed during that call is
     * the one that decides what is stored. Resolution matches getForCharacter():
     * NPC, then profile, then NPC defaults, then global, then the default.
     * An exact layered flag uses the NPC, then the named profile assigned on that row, then Global.
     * A key without that scope skips the level. A missing NPC gets the defaults.
     * An unpublished key stays at its default: metadata or a settings PATCH
     * cannot turn it on. Call inside the publishing transaction to hold the
     * NPC row against an editor metadata write until the result is stored.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function effectiveValuesForCharacter(int $characterId, string ...$keys): array
    {
        // The same read as valuesForCharacterNow(). The name marks the publication boundary.
        return $this->valuesForCharacterNow($characterId, ...$keys);
    }

    /**
     * Returns the values that apply to one NPC from one database read, ignoring this instance's cache and Doctrine's entity cache.
     *
     * Unpublished keys are filled with their defaults before any stored override is considered.
     * effectiveValuesForCharacter() is the same read.
     *
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    public function valuesForCharacterNow(int $characterId, string ...$keys): array
    {
        $keys = array_map(self::normalizeKey(...), $keys);
        $globalKeys = array_values(array_filter($keys, self::hasGlobalScope(...)));
        $select = 'SELECT n.profile_id AS npc_profile_id, n.metadata AS npc_metadata, p.metadata AS profile_metadata, '
            . 'p.settings_role AS profile_role, d.id AS defaults_profile_id, d.metadata AS defaults_metadata';
        $joins = '';
        $params = [
            'defaults_role' => self::NPC_DEFAULTS_ROLE,
            'character_id' => $characterId,
        ];
        foreach ($globalKeys as $index => $key) {
            $select .= ", g{$index}.config_value AS global_{$index}";
            $joins .= " LEFT JOIN core_config_setting g{$index} ON g{$index}.config_key = :global_{$index}";
            $params["global_{$index}"] = $key;
        }
        $row = Database::getEntityManager()->getConnection()->fetchAssociative(
            $select . ' FROM core_npc n
             LEFT JOIN core_profiles p ON p.id = n.profile_id
             LEFT JOIN core_profiles d ON d.settings_role = :defaults_role'
            . $joins . ' WHERE n.character_id = :character_id FOR SHARE OF n',
            $params
        );
        $resolved = [];
        foreach ($keys as $key) {
            $resolved[$key] = self::SETTINGS[$key]['default'];
        }
        if ($row === false) {
            return $resolved;
        }
        $row = $this->withFollowerProfile($row, $characterId);
        $levels = [
            self::SCOPE_NPC => self::overridesOf($this->jsonObject($row['npc_metadata'])),
            self::SCOPE_PROFILE => self::overridesOf($this->jsonObject($row['profile_metadata'])),
            self::SOURCE_NPC_DEFAULTS => self::overridesOf($this->jsonObject($row['defaults_metadata'])),
        ];
        $globals = [];
        foreach ($globalKeys as $index => $key) {
            $globals[$key] = $row["global_{$index}"] ?? null;
        }
        foreach (array_intersect_key(self::$previewGlobals ?? [], $globals) as $key => $preview) {
            $globals[$key] = $preview['present'] ? json_encode($preview['value'], JSON_THROW_ON_ERROR) : null;
        }
        foreach ($keys as $key) {
            if (!self::isPublished($key)) {
                continue;
            }
            if (self::isExactLayeredFlag($key)) {
                $stored = $globals[$key] ?? null;
                $resolved[$key] = $this->exactLayeredFromRow($key, $row, is_string($stored) ? json_decode($stored) : $stored);
                continue;
            }
            $scopes = self::SETTINGS[$key]['scopes'];
            $value = null;
            foreach ($levels as $scope => $overrides) {
                $applies = $scope === self::SOURCE_NPC_DEFAULTS
                    ? in_array(self::SCOPE_PROFILE, $scopes, true)
                    : in_array($scope, $scopes, true);
                if (!$applies || !array_key_exists($key, $overrides)) {
                    continue;
                }
                $value = $this->overrideValue($key, $overrides);
                if ($value !== null) {
                    break;
                }
            }
            if ($value === null && self::hasGlobalScope($key)) {
                $stored = $globals[$key] ?? null;
                if ($stored !== null) {
                    $decoded = is_string($stored) ? json_decode($stored, true) : $stored;
                    try {
                        $value = $this->validateValue($key, $decoded);
                    } catch (InvalidArgumentException) {
                        $value = null;
                    }
                }
            }
            if ($key === self::BGL_CONTROL) {
                $marker = $this->jsonObject($row['npc_metadata'])[BglEnrollment::MARKER] ?? null;
                $value = $this->automaticControl($marker, $levels[self::SCOPE_NPC]) ?? $value;
            }
            $resolved[$key] = $value ?? self::SETTINGS[$key]['default'];
        }

        return $resolved;
    }

    /**
     * Decodes a metadata column from a raw read: an object, or null when it is empty or not an object.
     *
     * @return array<string, mixed>|null
     */
    private function jsonObject(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        return is_array($raw) && !array_is_list($raw) ? $raw : null;
    }

    /**
     * Returns the value that applies with a profile's metadata: the profile's own when it sets a valid one, else the global one.
     *
     * Used where there is a profile but no NPC, such as a profile editor's preview.
     *
     * @param array<string, mixed>|null $profileMetadata
     */
    public function getForProfile(string $key, ?array $profileMetadata): mixed
    {
        return $this->explainProfile($key, null, $profileMetadata)['value'];
    }

    /**
     * Returns the value that applies, and the level it came from: npc, profile, npc_defaults, global or default.
     *
     * An unpublished setting does not apply a stored override. The result is the default.
     *
     * Without an NPC only the global value and the default count. With one,
     * a profile-scoped setting its own and its profile's levels leave open
     * comes from the NPC defaults profile when that sets it (source
     * npc_defaults, with npc_defaults_profile_id), before Global. An invalid
     * override is skipped rather than refused, because profile and NPC
     * metadata can contain values written before editor validation; its
     * level is listed in "ignored". A setting without a Global scope then
     * falls to its default, ignoring a stray stored global row.
     *
     * An exact layered flag does not use that chain. It reads the NPC's exact
     * JSON boolean, then the named profile assigned to that NPC, then an exact
     * global boolean, then its default. A missing NPC stays off. NPC Defaults,
     * unassigned NPCs inherit Global.
     *
     * @return array{key: string, value: mixed, source: string, profile_id: int|null}
     */
    public function explain(string $key, ?int $characterId = null): array
    {
        $key = self::normalizeKey($key);
        if (!self::isPublished($key)) {
            return ['key' => $key, 'value' => self::SETTINGS[$key]['default'], 'source' => self::SOURCE_DEFAULT, 'profile_id' => null];
        }
        if ($characterId !== null && self::isExactLayeredFlag($key)) {
            return $this->exactLayeredForNpc($key, $characterId);
        }
        $scopes = self::SETTINGS[$key]['scopes'];
        $profileId = null;
        $ignored = [];
        // Settings without an NPC or profile scope skip the lookups.
        if ($characterId !== null && $scopes !== self::GLOBAL_ONLY) {
            $owner = $this->ownerOf($characterId);
            $profileId = $owner['profile_id'];
            if ($key === self::BGL_CONTROL && ($control = $this->automaticControl($owner['enrollment'], $owner['npc'])) !== null) {
                return ['key' => $key, 'value' => $control, 'source' => 'automatic', 'profile_id' => $profileId];
            }
            if (self::isNamedProfileConsent($key)) {
                return $this->namedProfileConsent($key, $characterId, $owner);
            }
            foreach ([self::SCOPE_NPC => $owner['npc'], self::SCOPE_PROFILE => $owner['profile']] as $scope => $overrides) {
                if (!in_array($scope, $scopes, true) || !array_key_exists($key, $overrides)) {
                    continue;
                }
                $value = $this->overrideValue($key, $overrides);
                if ($value !== null) {
                    $source = $scope === self::SCOPE_PROFILE && $owner['follower'] ? self::SOURCE_FOLLOWER_PROFILE : $scope;

                    return ['key' => $key, 'value' => $value, 'source' => $source, 'profile_id' => $profileId]
                        + ($ignored === [] ? [] : ['ignored' => $ignored]);
                }
                $ignored[] = $scope;
            }
            $defaults = $this->npcDefaultsLevel($key, $profileId, $ignored);
            if ($defaults !== null) {
                return $defaults;
            }
        }
        // A valid NPC value, including a blank that suppresses guidance, already returned above.
        // Anything else keeps the shared guidance this character already used, including blank values.
        if ($key === self::DIALOGUE_NPC_ROLEPLAY_GUIDANCE) {
            $inherited = $this->explain(self::DIALOGUE_ROLEPLAY_GUIDANCE, $characterId);
            $inherited['key'] = $key;
            if ($ignored !== []) {
                $inherited['ignored'] = array_values(array_unique(array_merge($inherited['ignored'] ?? [], $ignored)));
            }

            return $inherited;
        }
        if (isset(self::$previewGlobals[$key])) {
            $preview = self::$previewGlobals[$key];

            return ['key' => $key, 'value' => $preview['present'] ? $preview['value'] : self::SETTINGS[$key]['default'],
                'source' => $preview['present'] ? self::SCOPE_GLOBAL : self::SOURCE_DEFAULT, 'profile_id' => $profileId]
                + ($ignored === [] ? [] : ['ignored' => $ignored]);
        }
        $setting = self::hasGlobalScope($key) ? ConfigSetting::findByKey($key) : null;

        if ($setting !== null && self::isExactLayeredFlag($key) && !is_bool($setting->getValue())) {
            $setting = null;
            $ignored[] = self::SCOPE_GLOBAL;
        }
        $effective = $setting === null
            ? ['key' => $key, 'value' => self::SETTINGS[$key]['default'], 'source' => self::SOURCE_DEFAULT, 'profile_id' => $profileId]
            : ['key' => $key, 'value' => $setting->getValue(), 'source' => self::SCOPE_GLOBAL, 'profile_id' => $profileId];

        return $effective + ($ignored === [] ? [] : ['ignored' => $ignored]);
    }

    /**
     * Chooses the player-respeech route without skipping an invalid explicit selection.
     *
     * $stored is the raw rows for this task, the small workload and the older
     * fallbacks. A key that was not read is treated as unset.
     *
     * @param array<string, mixed> $stored
     */
    public static function playerRespeechRoute(array $stored): string
    {
        $resolved = self::resolveTaskConnector(
            self::LLM_PLAYER_RESPEECH,
            self::LLM_BACKGROUND_SMALL,
            [self::LLM_CHARACTER, self::LLM_DEFAULT],
            $stored
        );

        return $resolved['key'] ?? self::LLM_DEFAULT;
    }

    /**
     * Chooses the Auto Chat (player ghostwrite) route the same way as player respeech: its own setting, the small
     * workload, then Characters & World and the default background model.
     *
     * @param array<string, mixed> $stored
     */
    public static function playerAutoChatRoute(array $stored): string
    {
        $resolved = self::resolveTaskConnector(
            self::LLM_PLAYER_AUTO_CHAT,
            self::LLM_BACKGROUND_SMALL,
            [self::LLM_CHARACTER, self::LLM_DEFAULT],
            $stored
        );

        return $resolved['key'] ?? self::LLM_DEFAULT;
    }

    /**
     * Resolves one task connector.
     *
     * A stored task value wins: a positive connector ID is used, integer 0 on a
     * setting whose range starts at 0 is Off, and any other stored value is an
     * invalid explicit reference. None of those is replaced by a workload or
     * an older fallback. With no task row, a positive workload connector is
     * used; an invalid or empty workload is not configured and is skipped.
     * Otherwise each fallback is considered the same way, and the first stored
     * one wins, including an invalid one. In Single Model Mode an unassigned
     * workload can use the global Standard chat connector.
     *
     * @param list<string> $fallbacks
     * @param array<string, mixed>|null $stored Raw rows. Null reads the task, workload and fallbacks. A missing key is unset.
     * @return array{connector_id: int|null, key: string|null, invalid: bool, off: bool}
     */
    public static function resolveTaskConnector(?string $taskKey, ?string $workloadKey, array $fallbacks = [], ?array $stored = null): array
    {
        $keys = array_values(array_unique(array_filter(
            [$taskKey, $workloadKey, ...$fallbacks],
            static fn (?string $key): bool => is_string($key) && $key !== ''
        )));
        $stored ??= ConfigSetting::readValues([...$keys, self::SINGLE_MODEL_MODE]);
        $explicit = $taskKey === null ? null : self::explicitConnector($stored, $taskKey);
        if ($explicit !== null) {
            return $explicit;
        }
        if ($workloadKey !== null) {
            $workload = self::explicitConnector($stored, $workloadKey);
            if ($workload !== null && $workload['connector_id'] !== null) {
                return $workload;
            }
        }
        foreach ($fallbacks as $fallback) {
            $choice = self::explicitConnector($stored, $fallback);
            if ($choice !== null) {
                return $choice;
            }
        }

        // Inherit only after task, workload and legacy choices. Never write the inherited ID.
        $standard = $workloadKey !== null && !array_key_exists($workloadKey, $stored)
            ? self::singleModelDefault($stored[self::SINGLE_MODEL_MODE] ?? false) : null;
        return ['connector_id' => $standard, 'key' => null, 'invalid' => false, 'off' => false];
    }

    /** The global Standard chat route is a last resort for unassigned text tasks only. */
    public static function singleModelDefault(mixed $enabled = null): ?int
    {
        if (($enabled ?? (new self())->get(self::SINGLE_MODEL_MODE)) !== true) {
            return null;
        }
        return self::usableChatFallbackConnectorId(NpcDialogueModel::modes()[NpcDialogueModel::STANDARD]['connector_id'] ?? null);
    }

    /** Keep stored values separate so turning off the mode restores the original routes. */
    public function directorConnectorId(): ?int
    {
        return $this->get(self::LLM_DIRECTOR) ?? self::singleModelDefault();
    }

    /**
     * Reads one stored connector row.
     *
     * Null when the key is absent. Integer 0 is Off only when the setting accepts it.
     *
     * @param array<string, mixed> $stored
     * @return array{connector_id: int|null, key: string, invalid: bool, off: bool}|null
     */
    private static function explicitConnector(array $stored, string $key): ?array
    {
        if (!array_key_exists($key, $stored)) {
            return null;
        }
        $value = $stored[$key];
        if (is_int($value) && $value > 0 && $value <= 2147483647) {
            return ['connector_id' => $value, 'key' => $key, 'invalid' => false, 'off' => false];
        }
        $minimum = self::SETTINGS[$key]['range'][0] ?? 1;
        $off = $value === 0 && $minimum === 0;

        return ['connector_id' => null, 'key' => $key, 'invalid' => !$off, 'off' => $off];
    }

    /** Lists registered settings that store connector references. */
    public static function connectorSettings(): array
    {
        return [
            self::MIDDLE_TERM_LLM_CONNECTOR_ID => 'llm',
            self::BGL_LLM_CONNECTOR_ID => 'llm',
            self::DIARY_CONNECTOR_ID => 'llm',
            ...array_fill_keys(self::LLM_ROUTING_KEYS, 'llm'),
            self::LLM_DIRECTOR => 'llm',
            self::LLM_BACKGROUND_SMALL => 'llm',
            self::LLM_BACKGROUND_LARGE => 'llm',
            self::SPEECH_TARGET_CONNECTOR_ID => 'llm',
            self::ACTION_RESOLUTION_CHAT_CONNECTOR_ID => 'llm',
            self::DIALOGUE_FALLBACK_CONNECTOR_ID => 'llm',
            self::OGHMA_ROUTING_CONNECTOR_ID => 'llm',
            self::BIOGRAPHY_GENERATION_CONNECTOR_ID => 'llm',
            self::QUEST_CREATION_CONNECTOR_ID => 'llm',
            self::SCENE_CLASSIFIER_CONNECTOR_ID => 'llm',
            self::TURN_CONNECTOR => 'llm',
            self::QUEST_ENGINE_CONNECTOR_ID => 'llm',
            self::SENTIMENTS_CONNECTOR_ID => 'llm',
            self::STT_CONNECTOR_ID => 'stt',
            self::MUSIC_CONNECTOR_ID => 'music',
            self::PLAYER_TTS_CONNECTOR_ID => 'tts',
            self::NPC_TTS_CONNECTOR_ID => 'tts',
            self::VISION_CONNECTOR_ID => 'itt',
        ];
    }

    /**
     * Returns a Global connector setting's connector ID, or null when it chooses none or holds no valid ID.
     */
    public static function globalConnectorId(string $key): ?int
    {
        return self::connectorIdOf((new self())->get($key));
    }

    /**
     * Returns the stored two-step chat fallback connector when it names an existing chat connector, else null.
     *
     * A decision connector is never used as the chat fallback.
     */
    public static function usableChatFallbackConnectorId(mixed $value): ?int
    {
        $id = self::connectorIdOf($value);
        $connector = $id === null ? null : LlmConnector::findById($id);
        if ($connector === null) {
            return null;
        }
        $parts = parse_url(trim((string) $connector->getUrl()));

        return LLMWrapper::isDecisionOnly($connector->getModel(), is_array($parts) ? $parts : []) ? null : $id;
    }

    /** A stored connector ID: a positive integer, else null. */
    public static function connectorIdOf(mixed $value): ?int
    {
        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * Settings that ask a decision connector. A chat connector is refused on write and ignored when already stored.
     *
     * @var list<string>
     */
    public const DECISION_CONNECTOR_KEYS = [
        self::LLM_DECISIONS,
        self::SPEECH_TARGET_CONNECTOR_ID,
        self::SCENE_CLASSIFIER_CONNECTOR_ID,
        self::TURN_CONNECTOR,
        self::OGHMA_ROUTING_CONNECTOR_ID,
        self::QUEST_ENGINE_CONNECTOR_ID,
        self::SENTIMENTS_CONNECTOR_ID,
    ];

    /** Tells whether a setting may store only a decision connector. */
    public static function isDecisionConnectorKey(string $key): bool
    {
        return in_array($key, self::DECISION_CONNECTOR_KEYS, true);
    }

    /** Resolve the active model while keeping a role explicitly switched off. */
    public function decisionConnectorId(string $key = self::LLM_DECISIONS): ?int
    {
        if (!self::isDecisionConnectorKey($key)) {
            throw new InvalidArgumentException('Expected a decision connector setting.');
        }
        $keys = [self::DECISIONS_ENABLED, self::LLM_DECISIONS, self::LLM_BACKGROUND_SMALL, self::SINGLE_MODEL_MODE];
        if ($key !== self::LLM_DECISIONS) {
            $keys[] = $key;
        }
        $values = $this->getMany(...$keys);

        return self::decisionFromSettings($values, $key);
    }

    /** Quest captures must resolve the model from the same snapshot as their switches. */
    public static function decisionFromSettings(array $values, string $key): ?int {
        if (($values[self::DECISIONS_ENABLED] ?? true) !== true || ($values[$key] ?? null) === 0) {
            return null;
        }
        $id = self::usableDecisionConnectorId($values[$key] ?? $values[self::LLM_DECISIONS] ?? null);
        if ($id === null && $key === self::SCENE_CLASSIFIER_CONNECTOR_ID) {
            // Older scene settings can hold a chat ID. Keep inheriting the global decision model.
            $id = self::usableDecisionConnectorId($values[self::LLM_DECISIONS] ?? null);
        }

        return $id ?? self::smallModelId($values);
    }

    /** Share the same effective Small route across decisions and their backup checks. */
    public static function smallModelId(array $values): ?int
    {
        return isset($values[self::LLM_BACKGROUND_SMALL])
            ? self::usableChatFallbackConnectorId($values[self::LLM_BACKGROUND_SMALL])
            : self::singleModelDefault($values[self::SINGLE_MODEL_MODE] ?? false);
    }

    /** Read the active backup in one snapshot. Only actions may override Small. */
    public function decisionChatId(bool $honorDecisionsSwitch = true, bool $actions = false): ?int {
        $keys = [self::DECISIONS_ENABLED, self::LLM_BACKGROUND_SMALL, self::SINGLE_MODEL_MODE];
        if ($actions) {
            $keys[] = self::ACTION_RESOLUTION_CHAT_CONNECTOR_ID;
        }
        $values = $this->getMany(...$keys);
        if ($honorDecisionsSwitch && $values[self::DECISIONS_ENABLED] !== true) {
            return null;
        }
        return self::usableChatFallbackConnectorId($values[self::ACTION_RESOLUTION_CHAT_CONNECTOR_ID] ?? null)
            ?? self::smallModelId($values);
    }

    /**
     * Returns a stored ID only when it names a decision connector.
     *
     * Empty, missing and chat connectors return null. Nothing is written: a saved chat ID stays where it is.
     * The seeded decision connector (model DecisionModelDriver::ROUTER_MODEL, OpenRouter chat URL) counts, because that
     * alias is a decision connector and its requests go to /api/alpha/decisions.
     */
    public static function usableDecisionConnectorId(mixed $value): ?int
    {
        $id = self::connectorIdOf($value);
        if ($id === null) {
            return null;
        }
        $connector = LlmConnector::findById($id);
        if ($connector === null) {
            return null;
        }
        $parts = parse_url(trim((string) $connector->getUrl()));

        return LLMWrapper::isDecisionOnly($connector->getModel(), is_array($parts) ? $parts : []) ? $id : null;
    }

    /**
     * Returns the diary model a profile without a Diary Connector uses: diary.connector_id, else the large background model.
     *
     * Null when neither is set. A profile's own Diary Connector always comes first (see the diary DAOs).
     */
    public static function diaryConnectorId(): ?int
    {
        return self::resolveTaskConnector(self::DIARY_CONNECTOR_ID, self::LLM_BACKGROUND_LARGE)['connector_id'];
    }

    /**
     * Returns the connector that writes memory summaries, or null when none is set.
     *
     * A stored legacy memory.summary.llm_connector_id row decides: a valid
     * positive ID is used, and zero or any other value keeps summaries off.
     * Without that row the large background model writes them, as it writes
     * the middle-term summaries, so a server with a background model makes
     * memories without a memory-only setting.
     */
    public static function memorySummaryConnectorId(): ?int
    {
        if (array_key_exists(self::MEMORY_SUMMARY_LLM_CONNECTOR_ID, ConfigSetting::readValues([self::MEMORY_SUMMARY_LLM_CONNECTOR_ID]))) {
            return self::storedMemorySummaryConnectorId();
        }

        return self::resolveTaskConnector(null, self::LLM_BACKGROUND_LARGE)['connector_id'];
    }

    /**
     * Returns the stored context-summary connector, or null when that route is off.
     *
     * Reads only the retired memory.summary.llm_connector_id row. Older rows
     * may store the ID as a string. Zero or a missing row leaves summaries idle,
     * regardless of the background default connector.
     */
    public static function storedMemorySummaryConnectorId(): ?int
    {
        $stored = ConfigSetting::readValues([self::MEMORY_SUMMARY_LLM_CONNECTOR_ID]);

        $id = $stored[self::MEMORY_SUMMARY_LLM_CONNECTOR_ID] ?? null;
        if (is_string($id) && ctype_digit(trim($id))) {
            $id = (int) $id;
        }

        return is_int($id) && $id > 0 && $id <= 2147483647 ? $id : null;
    }

    /**
     * Stores a setting's global value after validating it, and returns the stored value.
     *
     * A setting without a Global scope refuses a global value; removing a
     * stray stored row for it ($present false) is still allowed.
     */
    public function set(string $key, mixed $value, ?array $expected = null, bool $present = true): mixed
    {
        $key = self::normalizeKey($key);
        if ($present && !self::hasGlobalScope($key)) {
            throw new InvalidArgumentException("Configuration '{$key}' cannot be set at " . self::SCOPE_GLOBAL . ' scope.');
        }
        $value = $present ? $this->validateValue($key, $value) : null;
        if ($present) {
            $this->checkAscending($key, $value);
        }
        // Profile::findById() never returns the NPC defaults row, so only a named profile can be chosen.
        if ($key === self::FOLLOWER_PROFILE_ID && is_int($value) && Profile::findById($value) === null) {
            throw new InvalidArgumentException("Configuration '{$key}' must be the ID of an existing named profile.");
        }
        ConfigSetting::saveValue($key, $value, $expected, $present);
        if ($key === self::CONTEXT_SKYRIM_START_DATE) {
            // Dates written later in this process count from the new start.
            WorldManager::useStartDate(null);
        }

        return $value;
    }

    /**
     * Refuses a value that would break the rising order of its group in OGHMA_GAMEPLAY_RUMORS_ASCENDING,
     * checked against the other members' current values.
     */
    private function checkAscending(string $key, mixed $value): void
    {
        foreach (self::OGHMA_GAMEPLAY_RUMORS_ASCENDING as $group) {
            if (!in_array($key, $group, true)) {
                continue;
            }
            $values = $this->getMany(...$group);
            $values[$key] = $value;
            $keys = array_keys($values);
            for ($index = 1; $index < count($keys); $index++) {
                $lower = (int) $values[$keys[$index - 1]];
                $higher = (int) $values[$keys[$index]];
                if ($lower >= $higher) {
                    throw new InvalidArgumentException("Configuration '{$keys[$index - 1]}' ({$lower}) must stay below '{$keys[$index]}' ({$higher}).");
                }
            }
        }
    }

    /**
     * Stores both members of one allowlisted boolean pair, or removes both, in one transaction.
     *
     * The body is exactly {"changes": {key: {"present", "value"?, "expected": {"present", "value"?}}}}.
     * Both keys of one BOOLEAN_SETTING_PAIRS entry are required, both presents match,
     * and each present value is a JSON boolean. Each expected guard is checked,
     * including a member whose new value equals what is already stored.
     *
     * @param array<mixed> $body
     */
    public function setBooleanPair(array $body): void
    {
        $changes = $this->booleanPairChanges($body, false);
        $updates = [];
        foreach ($changes as $key => $change) {
            if ($change['present'] && !self::hasGlobalScope($key)) {
                throw new InvalidArgumentException("Configuration '{$key}' cannot be set at " . self::SCOPE_GLOBAL . ' scope.');
            }
            $updates[$key] = [
                'value' => $change['present'] ? $change['value'] : null,
                'expected' => $change['expected'],
                'present' => $change['present'],
            ];
        }
        ConfigSettingDAO::updateAll($updates);
    }

    /**
     * Checks a pair body and returns the two canonical writes.
     *
     * $scoped is a profile or NPC write: expected is that override's revision
     * string. A global write's expected is the previous present and value.
     *
     * @param array<mixed> $body
     * @return array<string, array{present: bool, value: bool|null, expected: array{present: bool, value?: mixed}|string}>
     */
    public function booleanPairChanges(array $body, bool $scoped): array
    {
        if (array_keys($body) !== ['changes'] || !is_array($body['changes'] ?? null) || array_is_list($body['changes'])) {
            throw new InvalidArgumentException('Send both keys of one setting pair.');
        }
        $normalized = [];
        foreach ($body['changes'] as $name => $change) {
            if (!is_string($name) || !is_array($change) || array_is_list($change)) {
                throw new InvalidArgumentException('Send both keys of one setting pair.');
            }
            foreach (array_keys($change) as $field) {
                if (!in_array($field, ['present', 'value', 'expected'], true)) {
                    throw new InvalidArgumentException('Send both keys of one setting pair.');
                }
            }
            $key = self::normalizeKey($name);
            if (array_key_exists($key, $normalized)) {
                throw new InvalidArgumentException('Send both keys of one setting pair.');
            }
            $present = $change['present'] ?? null;
            if (!is_bool($present) || !array_key_exists('expected', $change) || ($present && !array_key_exists('value', $change))) {
                throw new InvalidArgumentException($scoped
                    ? 'Supply the new override and the previous revision.'
                    : 'Supply the new value or inherit, and the previous presence and value when checking for changes.');
            }
            if (array_key_exists('value', $change) && !is_bool($change['value'])) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a boolean.");
            }
            if ($present && self::SETTINGS[$key]['type'] !== 'bool') {
                throw new InvalidArgumentException("Configuration '{$key}' must be a boolean.");
            }
            $value = $present ? $this->validateValue($key, $change['value']) : null;
            $expected = $change['expected'];
            if ($scoped) {
                if (!is_string($expected)) {
                    throw new InvalidArgumentException('Supply the new override and the previous revision.');
                }
            } elseif (!$this->isGlobalPairGuard($expected)) {
                throw new InvalidArgumentException('Supply the new value or inherit, and the previous presence and value when checking for changes.');
            }
            $normalized[$key] = ['present' => $present, 'value' => $value, 'expected' => $expected];
        }
        $keys = array_keys($normalized);
        sort($keys);
        $allowed = false;
        foreach (self::BOOLEAN_SETTING_PAIRS as $pair) {
            $sorted = $pair;
            sort($sorted);
            if ($keys === $sorted) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            throw new InvalidArgumentException('Send both keys of one setting pair.');
        }
        foreach ($keys as $key) {
            if (self::SETTINGS[$key]['type'] !== 'bool') {
                throw new InvalidArgumentException('Send both keys of one setting pair.');
            }
        }
        $present = array_column($normalized, 'present');
        if ($present[0] !== $present[1]) {
            throw new InvalidArgumentException('Save or inherit both settings of a pair together.');
        }

        return $normalized;
    }

    /**
     * Tells whether a global pair member carries the previous presence and, when present, its previous value.
     */
    private function isGlobalPairGuard(mixed $expected): bool
    {
        if (!is_array($expected) || array_is_list($expected) || !is_bool($expected['present'] ?? null)) {
            return false;
        }
        foreach (array_keys($expected) as $field) {
            if (!in_array($field, ['present', 'value'], true)) {
                return false;
            }
        }

        return $expected['present'] === false
            || (array_key_exists('value', $expected) && is_bool($expected['value']));
    }

    /**
     * Returns the global value of every setting that has one.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $values = [];
        foreach (array_keys(self::SETTINGS) as $key) {
            if (self::isPublished($key)) {
                $values[$key] = $this->get($key);
            }
        }

        return $values;
    }

    /**
     * Describes every setting: its group, type, default, scopes, description and a JSON Schema of the values it accepts.
     *
     * The edit API hands this to clients so they can build a form, grouped by
     * the first part of the key, or check a value before sending it. scopes
     * lists the levels where the setting may be set: "global", plus
     * "profile" and "npc" for the ones a profile or an NPC may override in
     * the "settings" object of its metadata. A setting with "profile" alone
     * has no global value. A setting with published false is still typed and
     * can be stored, but it is left out of this catalog and of all(). Its
     * effective value stays the default until it is published.
     *
     * @return list<array{key: string, group: string, type: string, default: mixed, scopes: list<string>, description: string, unit?: string, control?: string, json_schema: array<string, mixed>}>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach (self::SETTINGS as $key => $setting) {
            if (!self::isPublished($key)) {
                continue;
            }
            $range = $setting['range'] ?? [null, null];
            $schema = match ($setting['type']) {
                'bool' => ['type' => 'boolean'],
                'int' => ['type' => 'integer', 'minimum' => $range[0], 'maximum' => $range[1]],
                'voice' => ['type' => 'string', 'maxLength' => self::MAX_VOICE_ID_LENGTH],
                'audio_device' => ['type' => 'string', 'maxLength' => self::MAX_AUDIO_DEVICE_ID_LENGTH],
                'place', 'item' => ['type' => 'string', 'maxLength' => self::MAX_PLACE_LENGTH],
                'multiline_text' => ['type' => 'string', 'maxLength' => self::MAX_ROLEPLAY_GUIDANCE_LENGTH],
                'url' => ['type' => 'string', 'maxLength' => self::MAX_URL_LENGTH, 'pattern' => '^(https?://\\S+)?$'],
                'skyrim_datetime' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'],
                'float' => ['type' => 'number', 'minimum' => $range[0], 'maximum' => $range[1]],
                'conversation_mode' => self::conversationModeSchema(),
                'history_mode' => ['type' => 'string', 'enum' => self::HISTORY_MODES, 'enumNames' => ['Line by line', 'Compact story']],
                'voice_filter' => [
                    'type' => 'string',
                    'enum' => array_column(VoiceFilterCatalog::options(), 'id'),
                    'enumNames' => array_column(VoiceFilterCatalog::options(), 'label'),
                ],
                'choice' => ['type' => 'string', 'enum' => $setting['choices']]
                    + (isset($setting['choice_labels']) ? ['enumNames' => $setting['choice_labels']] : []),
                // Comma-separated keys, so both settings windows can save it as one text value.
                'setting_key_list' => ['type' => 'string', 'maxLength' => self::MAX_FAVORITE_SETTINGS * 64,
                    'pattern' => '^([a-z0-9_.]+(,[a-z0-9_.]+)*)?$'],
                'dialogue_language' => [
                    'type' => 'string',
                    'enum' => array_keys(self::DIALOGUE_LANGUAGES),
                    'enumNames' => array_values(self::DIALOGUE_LANGUAGES),
                ],
                'pronunciation' => self::pronunciationSchema(),
                'event_type_list' => self::eventTypeListSchema(),
                'spell_name_list' => [
                    'type' => 'array',
                    'maxItems' => self::MAX_IGNORED_SPELLS,
                    'uniqueItems' => true,
                    'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_SPELL_NAME_LENGTH],
                ],
                'emotion_list' => [
                    'type' => 'array', 'maxItems' => self::MAX_DIALOGUE_EMOTIONS, 'uniqueItems' => true,
                    'items' => ['type' => 'string', 'pattern' => self::DIALOGUE_EMOTION_REGEX],
                ],
                'prompt_section_list' => [
                    'type' => 'array', 'uniqueItems' => true, 'maxItems' => count(self::PROMPT_EXCLUDABLE_SECTIONS),
                    'items' => ['type' => 'string', 'enum' => array_keys(self::PROMPT_EXCLUDABLE_SECTIONS)],
                ],
                'event_comment_type_list' => [
                    'type' => 'array', 'uniqueItems' => true, 'maxItems' => count(self::EVENT_COMMENT_TYPES),
                    'items' => ['type' => 'string', 'enum' => array_keys(self::EVENT_COMMENT_TYPES)],
                ],
                'event_comment_rules' => self::eventCommentRulesSchema(),
                'dynamic_biography_field_list' => [
                    'type' => 'array', 'uniqueItems' => true, 'maxItems' => count(NpcDynamicBiography::FIELDS),
                    'items' => ['type' => 'string', 'enum' => array_keys(NpcDynamicBiography::FIELDS)],
                ],
                'name_list' => [
                    'type' => 'array', 'uniqueItems' => true, 'maxItems' => self::MAX_PROMPT_EXCLUDED_NAMES,
                    'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_PROMPT_EXCLUDED_NAME_LENGTH],
                ],
            };
            $definitions[] = [
                'key' => $key,
                'group' => explode('.', $key, 2)[0],
                'type' => $setting['type'],
                'default' => $setting['default'],
                'scopes' => $setting['scopes'],
                'description' => $setting['description'],
                'json_schema' => $schema,
                // Display hints never change the stored unit or validation limits.
                ...array_intersect_key($setting, ['unit' => true, 'control' => true]),
            ];
        }

        return $definitions;
    }

    /**
     * Returns the dotted key of a setting, also from its old UPPER_SNAKE name, or fails when no setting has it.
     */
    public static function normalizeKey(string $key): string
    {
        $trimmed = trim($key);
        $key = self::LEGACY_KEYS[strtoupper($trimmed)] ?? strtolower($trimmed);
        if (!array_key_exists($key, self::SETTINGS)) {
            throw new InvalidArgumentException("Unknown configuration key '{$trimmed}'.");
        }

        return $key;
    }

    /**
     * Tells whether a setting is an exact layered flag: private thoughts alone.
     *
     * Only the exact key holding a JSON boolean counts, in this order: the NPC,
     * the named profile assigned to that NPC, then Global, then off. Another
     * spelling is not copied onto the key. NPC defaults do not count.
     */
    public static function isExactLayeredFlag(string $key): bool
    {
        return self::normalizeKey($key) === self::DIALOGUE_PRIVATE_THOUGHTS_ENABLED;
    }

    /**
     * Tells whether clients list a setting and whether a stored value may take effect.
     *
     * Unpublished settings stay in the typed store and keep their scope and
     * default. definitions() and all() omit them, so the settings pages and
     * the NPC editor do not offer them. Metadata and the settings PATCH can
     * still store one. explain(), getForCharacter() and valuesForCharacterNow()
     * keep returning the default until published is true. appliedOverride()
     * still reports the stored text; it is not the effective value.
     */
    public static function isPublished(string $key): bool
    {
        return (self::SETTINGS[self::normalizeKey($key)]['published'] ?? true) === true;
    }

    /** Validates changed settings while leaving stored legacy values editable by removal. */
    public function validateMetadata(string $scope, ?array $metadata, ?array $stored): ?array
    {
        $field = self::OVERRIDES_FIELD;
        if (!array_key_exists($field, $metadata ?? [])) {
            return $metadata;
        }
        $overrides = $metadata[$field];
        $previous = $stored[$field] ?? null;
        if (array_key_exists($field, $stored ?? []) && $overrides === $previous) {
            return $metadata;
        }
        if (!is_array($overrides) || ($overrides !== [] && array_is_list($overrides))) {
            throw new InvalidArgumentException('Settings must be a JSON object.');
        }

        $canonical = [];
        $unchangedKeys = [];
        foreach ($overrides as $name => $value) {
            $unchanged = is_array($previous) && array_key_exists($name, $previous) && $previous[$name] === $value;
            try {
                $key = self::normalizeKey((string) $name);
                if (!in_array($scope, self::SETTINGS[$key]['scopes'], true)) {
                    throw new InvalidArgumentException("Configuration '{$key}' cannot be set at {$scope} scope.");
                }
                if ($unchanged && $key !== $name && self::isExactLayeredFlag($key)) {
                    // Its readers take only the exact key, so an unrelated save must not turn another spelling into it.
                    $key = $name;
                }
                if (!$unchanged) {
                    $value = $this->validateValue($key, $value);
                }
            } catch (InvalidArgumentException $exception) {
                if (!$unchanged) {
                    throw $exception;
                }
                $key = $name;
            }
            if ($unchanged && $key !== $name && self::isNamedProfileConsent($key)) {
                // Only the exact key is consent, so an unrelated save keeps another stored spelling as it is.
                $key = $name;
            }
            if (array_key_exists($key, $canonical) && $canonical[$key] !== $value) {
                if (!$unchanged || !$unchangedKeys[$key]) {
                    throw new InvalidArgumentException("Configuration '{$key}' has conflicting aliases.");
                }
                // If two legacy spellings already disagree, preserve the value runtime used.
                $canonical[$key] = self::overridesOf($stored)[$key];
                continue;
            }
            $canonical[$key] = $value;
            $unchangedKeys[$key] = $unchanged;
        }
        $metadata[$field] = $canonical;

        return $metadata;
    }

    /** Explains stored entries the typed editor cannot apply, without returning their raw values. */
    public function metadataWarnings(string $scope, ?array $metadata): array
    {
        if (!array_key_exists(self::OVERRIDES_FIELD, $metadata ?? [])) {
            return [];
        }
        $overrides = $metadata[self::OVERRIDES_FIELD];
        if (!is_array($overrides) || ($overrides !== [] && array_is_list($overrides))) {
            return ['Stored settings are malformed and are ignored. Edit the metadata to repair them.'];
        }
        $warnings = [];
        foreach (array_keys($overrides) as $name) {
            // Exact retired keys stay stored and unused. A different spelling is still unknown.
            if (in_array((string) $name, self::RETIRED_SETTING_KEYS, true)) {
                continue;
            }
            try {
                $key = self::normalizeKey((string) $name);
            } catch (InvalidArgumentException) {
                $warnings[] = "Unknown stored setting {$name} is ignored.";
                continue;
            }
            if (!in_array($scope, self::SETTINGS[$key]['scopes'], true)) {
                $warnings[] = "Stored setting {$key} is ignored at this scope.";
            }
        }

        return $warnings;
    }

    /** Reports the stored override and whether the runtime can use it. */
    public function overrideStatus(string $key, ?array $metadata): array
    {
        $overrides = self::overridesOf($metadata);
        $present = array_key_exists($key, $overrides);

        $value = $overrides[$key] ?? null;
        $valid = !$present || $this->overrideValue($key, $overrides) !== null;

        return [
            'present' => $present,
            'value' => $valid ? $value : null,
            'valid' => $valid,
            'revision' => hash('sha256', json_encode([$present, $value], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
        ];
    }

    /**
     * Returns the override a metadata object holds for a setting, as the resolver applies it, or null when it is missing or invalid.
     *
     * Scope checks are performed by the caller.
     */
    public function appliedOverride(string $key, ?array $metadata): mixed
    {
        return $this->overrideValue(self::normalizeKey($key), self::overridesOf($metadata));
    }

    /**
     * Returns the profile editor's effective setting and source.
     *
     * A named profile ($profileId given) that leaves a profile-scoped setting
     * open shows what its NPCs inherit: the NPC defaults profile's value
     * (source npc_defaults), else Global. The NPC defaults profile itself
     * shows its own value with source npc_defaults, else Global. Without a
     * profile ID only the metadata and Global count, as before.
     *
     * @param array<string, mixed>|null $metadata
     * @return array{key: string, value: mixed, source: string, profile_id: int|null}
     */
    public function explainProfile(string $key, ?int $profileId, ?array $metadata): array
    {
        if (self::isNamedProfileConsent($key)) {
            return $this->namedProfileConsentOf(self::normalizeKey($key), $profileId, $metadata);
        }
        $key = self::normalizeKey($key);
        $profileScoped = in_array(self::SCOPE_PROFILE, self::SETTINGS[$key]['scopes'], true);
        $ownDefaults = $profileScoped && $profileId !== null && $profileId === $this->npcDefaults()['id'];
        if (self::isExactLayeredFlag($key)) {
            // The NPC defaults profile never sets it: a value stored there is ignored, then Global.
            return $this->exactLayeredProfile($key, $profileId, $metadata, !$ownDefaults);
        }
        $overrides = self::overridesOf($metadata);
        $value = $profileScoped ? $this->overrideValue($key, $overrides) : null;
        if ($value !== null) {
            return $ownDefaults
                ? ['key' => $key, 'value' => $value, 'source' => self::SOURCE_NPC_DEFAULTS, 'profile_id' => $profileId, 'npc_defaults_profile_id' => $profileId]
                : ['key' => $key, 'value' => $value, 'source' => self::SCOPE_PROFILE, 'profile_id' => $profileId];
        }
        $ignored = $profileScoped && array_key_exists($key, $overrides) ? [$ownDefaults ? self::SOURCE_NPC_DEFAULTS : self::SCOPE_PROFILE] : [];
        if ($profileScoped && $profileId !== null && !$ownDefaults) {
            $defaults = $this->npcDefaultsLevel($key, $profileId, $ignored);
            if ($defaults !== null) {
                return $defaults;
            }
        }

        return $this->explain($key) + ($ignored === [] ? [] : ['ignored' => $ignored]);
    }

    /**
     * Returns the server-owned NPC defaults profile's ID; read once per instance.
     */
    public function npcDefaultsProfileId(): ?int
    {
        return $this->npcDefaults()['id'];
    }

    /**
     * Returns explain()'s result from the NPC defaults profile for a profile-scoped key, or null when it leaves the key open.
     *
     * An invalid stored value is skipped (npc_defaults is added to $ignored),
     * so Global decides, as for any override.
     *
     * @param list<string> $ignored
     */
    private function npcDefaultsLevel(string $key, ?int $profileId, array &$ignored): ?array
    {
        if (!in_array(self::SCOPE_PROFILE, self::SETTINGS[$key]['scopes'], true) || self::isExactLayeredFlag($key)) {
            return null;
        }
        $defaults = $this->npcDefaults();
        if (!array_key_exists($key, $defaults['overrides'])) {
            return null;
        }
        $value = $this->overrideValue($key, $defaults['overrides']);
        if ($value === null) {
            $ignored[] = self::SOURCE_NPC_DEFAULTS;

            return null;
        }

        return ['key' => $key, 'value' => $value, 'source' => self::SOURCE_NPC_DEFAULTS, 'profile_id' => $profileId,
            'npc_defaults_profile_id' => $defaults['id']] + ($ignored === [] ? [] : ['ignored' => $ignored]);
    }

    /** Reads the exact NPC override, then the NPC's assigned named profile and Global. */
    private function exactLayeredForNpc(string $key, int $characterId): array
    {
        $npc = Npc::findByCharacterId($characterId);
        if ($npc === null) {
            return ['key' => $key, 'value' => self::SETTINGS[$key]['default'], 'source' => self::SOURCE_DEFAULT, 'profile_id' => null];
        }
        $owner = $this->ownerOf($characterId);
        $profileId = $owner['follower'] ? $owner['profile_id'] : $npc->getProfileId();
        $overrides = self::overridesOf($npc->getMetadata());
        $value = $this->overrideValue($key, $overrides);
        if ($value !== null) {
            return ['key' => $key, 'value' => $value, 'source' => self::SCOPE_NPC, 'profile_id' => $profileId];
        }
        // Profile::findById excludes the protected NPC Defaults profile.
        $profile = $profileId === null ? null : Profile::findById($profileId);
        $effective = $this->exactLayeredProfile($key, $profileId, $profile?->getMetadata());
        if ($owner['follower'] && $effective['source'] === self::SCOPE_PROFILE) {
            $effective['source'] = self::SOURCE_FOLLOWER_PROFILE;
        }
        if (array_key_exists($key, $overrides)) {
            $effective['ignored'] = [self::SCOPE_NPC, ...($effective['ignored'] ?? [])];
        }

        return $effective;
    }

    /** Uses a named profile's exact override when present, then Global. */
    private function exactLayeredProfile(string $key, ?int $profileId, ?array $metadata, bool $readable = true): array
    {
        $overrides = self::overridesOf($metadata);
        $value = $readable ? $this->overrideValue($key, $overrides) : null;
        if ($value !== null) {
            return ['key' => $key, 'value' => $value, 'source' => self::SCOPE_PROFILE, 'profile_id' => $profileId];
        }
        $effective = $this->explain($key);
        $effective['profile_id'] = $profileId;
        if (array_key_exists($key, $overrides)) {
            $effective['ignored'] = [$readable ? self::SCOPE_PROFILE : self::SOURCE_NPC_DEFAULTS, ...($effective['ignored'] ?? [])];
        }

        return $effective;
    }

    /**
     * Returns the NPC defaults profile's overrides and ID, read on first use and kept by this instance, as ownerOf() keeps an NPC's.
     *
     * @return array{overrides: array<string, mixed>, id: int|null}
     */
    private function npcDefaults(): array
    {
        if ($this->npcDefaults === null) {
            $profile = Profile::findNpcDefaults();
            $this->npcDefaults = ['overrides' => self::overridesOf($profile?->getMetadata()), 'id' => $profile?->getId()];
        }

        return $this->npcDefaults;
    }

    /**
     * Resolve character and profile overrides once per instance. A follower profile
     * temporarily replaces the assigned profile while the NPC is in the party.
     *
     * @return array{npc: array<string, mixed>, enrollment: mixed, profile: array<string, mixed>, profile_id: int|null, follower: bool}
     */
    private function ownerOf(int $characterId): array
    {
        if (!isset($this->owners[$characterId])) {
            $npc = Npc::findByCharacterId($characterId);
            $follower = $npc === null ? null : $this->followerProfileOf($characterId);
            $profileId = $npc?->getProfileId();
            [$profile, $profileId] = match (true) {
                $follower !== null => [self::overridesOf($this->jsonObject($follower['metadata'])), $follower['id']],
                $profileId === null => [[], null],
                default => [self::overridesOf(Profile::findById($profileId)?->getMetadata()), $profileId],
            };
            $this->owners[$characterId] = [
                'npc' => self::overridesOf($npc?->getMetadata()),
                'enrollment' => $npc?->getMetadata()[BglEnrollment::MARKER] ?? null,
                'profile' => $profile,
                'profile_id' => $profileId,
                'follower' => $follower !== null,
            ];
        }

        return $this->owners[$characterId];
    }

    /**
     * Returns the follower profile's ID and raw metadata while this NPC is in the player's party, else null.
     *
     * The party is the one the newest game event of the active playthrough
     * carries, if that event is at most FOLLOWER_PARTY_MAX_AGE_SECONDS old.
     * A missing profile, or the NPC defaults row, gives null.
     *
     * @return array{id: int, metadata: mixed}|null
     */
    private function followerProfileOf(int $characterId): ?array
    {
        $profileId = $this->get(self::FOLLOWER_PROFILE_ID);
        $playthroughId = is_int($profileId) ? Playthrough::findActiveId() : null;
        if ($playthroughId === null || !ContextEventDAO::latestPartyHas(
            $playthroughId, $characterId, self::FOLLOWER_PARTY_EVENT_TYPES, self::FOLLOWER_PARTY_MAX_AGE_SECONDS, self::PLAYER_RID
        )) {
            return null;
        }
        $metadata = Database::getEntityManager()->getConnection()->fetchOne(
            'SELECT metadata FROM core_profiles WHERE id = ? AND settings_role IS NULL', [$profileId]
        );

        return $metadata === false ? null : ['id' => $profileId, 'metadata' => $metadata];
    }

    /**
     * Puts the follower profile in place of a live inheritance row's joined profile while the NPC is in the player's party.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withFollowerProfile(array $row, int $characterId): array
    {
        $follower = $this->followerProfileOf($characterId);

        return $follower === null ? $row
            : ['npc_profile_id' => $follower['id'], 'profile_metadata' => $follower['metadata'], 'profile_role' => null] + $row;
    }

    /**
     * Tells whether a setting is explicit named-profile consent: the latest diary context alone.
     *
     * Only the exact key holding a JSON boolean on the named profile an NPC
     * is assigned to counts. Presets neither capture nor apply this consent.
     */
    public static function isNamedProfileConsent(string $key): bool
    {
        return in_array(self::normalizeKey($key), [self::DIARY_LATEST_CONTEXT_ENABLED, self::DIARY_PHYSICAL_ENABLED], true);
    }

    /**
     * Returns the exact stored consent value of named profile metadata, or null when the exact key holds no JSON boolean.
     *
     * @param array<string, mixed>|null $metadata
     */
    public static function namedProfileConsentValue(?array $metadata, string $key = self::DIARY_LATEST_CONTEXT_ENABLED): ?bool
    {
        $overrides = $metadata[self::OVERRIDES_FIELD] ?? null;
        $value = is_array($overrides) && array_key_exists($key, $overrides)
            ? $overrides[$key] : null;

        return is_bool($value) ? $value : null;
    }

    /**
     * Returns explain()'s result for named-profile consent: the NPC's assigned named profile's exact value, else the default.
     *
     * @param array{npc: array<string, mixed>, enrollment: mixed, profile: array<string, mixed>, profile_id: int|null} $owner
     * @return array{key: string, value: mixed, source: string, profile_id: int|null}
     */
    private function namedProfileConsent(string $key, int $characterId, array $owner): array
    {
        $profileId = $owner['profile_id'];
        // A temporary follower profile must never put a permanent item in someone's inventory.
        if ($key === self::DIARY_PHYSICAL_ENABLED) {
            $assigned = Npc::findByCharacterId($characterId)?->getProfileId();

            return $this->namedProfileConsentOf($key, $assigned, $assigned === null ? null : Profile::findById($assigned)?->getMetadata());
        }
        // Only the current follower profile or assigned profile can grant consent.
        $assigned = $owner['follower'] ? $profileId : Npc::findByCharacterId($characterId)?->getProfileId();
        // Profile::findById() never returns the NPC defaults profile.
        $profile = $assigned !== null && $assigned === $profileId ? Profile::findById($assigned) : null;
        $value = $profile === null ? null : self::namedProfileConsentValue($profile->getMetadata(), $key);
        if ($value !== null) {
            return ['key' => $key, 'value' => $value, 'source' => $owner['follower'] ? self::SOURCE_FOLLOWER_PROFILE : self::SCOPE_PROFILE,
                'profile_id' => $profileId];
        }
        $ignored = [];
        foreach ([self::SCOPE_NPC => $owner['npc'], self::SCOPE_PROFILE => $owner['profile'],
            self::SOURCE_NPC_DEFAULTS => $this->npcDefaults()['overrides']] as $level => $overrides) {
            if (array_key_exists($key, $overrides)) {
                $ignored[] = $level;
            }
        }

        return ['key' => $key, 'value' => self::SETTINGS[$key]['default'], 'source' => self::SOURCE_DEFAULT, 'profile_id' => $profileId]
            + ($ignored === [] ? [] : ['ignored' => $ignored]);
    }

    /**
     * Returns explainProfile()'s result for named-profile consent: the exact value of a named profile, else the default.
     *
     * The NPC defaults profile never holds it, and a named profile does not inherit it from there.
     *
     * @param array<string, mixed>|null $metadata
     * @return array{key: string, value: mixed, source: string, profile_id: int|null}
     */
    private function namedProfileConsentOf(string $key, ?int $profileId, ?array $metadata): array
    {
        $ownDefaults = $profileId !== null && $profileId === $this->npcDefaults()['id'];
        $value = $ownDefaults ? null : self::namedProfileConsentValue($metadata, $key);
        if ($value !== null) {
            return ['key' => $key, 'value' => $value, 'source' => self::SCOPE_PROFILE, 'profile_id' => $profileId];
        }

        return ['key' => $key, 'value' => self::SETTINGS[$key]['default'], 'source' => self::SOURCE_DEFAULT, 'profile_id' => $profileId]
            + (array_key_exists($key, self::overridesOf($metadata)) ? ['ignored' => [$ownDefaults ? self::SOURCE_NPC_DEFAULTS : self::SCOPE_PROFILE]] : []);
    }

    /**
     * Tells whether an NPC's or a profile's own metadata turns a boolean setting on, read as its overrides are read:
     * any spelling that normalizes to the key, and boolean words except for an exact layered flag. Inherited values
     * never count; this is the record's own choice only.
     *
     * @param array<string, mixed>|null $metadata
     */
    public static function ownOverrideIsOn(?array $metadata, string $key): bool
    {
        $key = self::normalizeKey($key);
        if (self::SETTINGS[$key]['type'] !== 'bool') {
            throw new InvalidArgumentException("Setting '{$key}' is not a boolean.");
        }
        $overrides = self::overridesOf($metadata);
        if (!array_key_exists($key, $overrides)) {
            return false;
        }
        $value = $overrides[$key];
        if ((is_string($value) || is_int($value)) && !self::isExactLayeredFlag($key)) {
            $value = in_array(strtolower(trim((string) $value)), self::TRUE_WORDS, true);
        }

        return $value === true;
    }

    /**
     * Returns the "settings" object of a profile's or an NPC's metadata, or an empty list when it has none.
     *
     * @param array<string, mixed>|null $metadata
     * @return array<string, mixed>
     */
    private static function overridesOf(?array $metadata): array
    {
        $overrides = $metadata[self::OVERRIDES_FIELD] ?? null;

        if (!is_array($overrides)) {
            return [];
        }
        // A dotted key takes priority over its historical spelling.
        foreach ($overrides as $alias => $value) {
            try {
                $key = self::normalizeKey((string) $alias);
            } catch (InvalidArgumentException) {
                continue;
            }
            if (!array_key_exists($key, $overrides) && !self::isExactLayeredFlag($key)) {
                $overrides[$key] = $value;
            }
        }

        return $overrides;
    }

    /**
     * Returns an override checked like a global value, or null when it is missing or not valid.
     *
     * Booleans may also be written as words, such as "1" or "off", as other
     * profile metadata already is, except for an exact layered flag, whose
     * runtime reader takes JSON booleans alone.
     *
     * @param array<string, mixed> $overrides
     */
    private function overrideValue(string $key, array $overrides): mixed
    {
        if (!array_key_exists($key, $overrides)) {
            return null;
        }
        $value = $overrides[$key];
        if (self::SETTINGS[$key]['type'] === 'bool' && (is_string($value) || is_int($value)) && !self::isExactLayeredFlag($key)) {
            $word = strtolower(trim((string) $value));
            $value = in_array($word, self::TRUE_WORDS, true) ? true : (in_array($word, self::FALSE_WORDS, true) ? false : $value);
        }
        try {
            return $this->validateValue($key, $value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Returns the JSON Schema of a list of excludable event types: the admitted built-ins, or a well-formed plugin type.
     *
     * @return array<string, mixed>
     */
    private static function eventTypeListSchema(): array
    {
        return [
            'type' => 'array',
            'maxItems' => self::MAX_HISTORY_EXCLUDED_EVENT_TYPES,
            'uniqueItems' => true,
            'items' => [
                'type' => 'string',
                'anyOf' => [
                    ['enum' => self::HISTORY_EXCLUDABLE_EVENT_TYPES],
                    ['pattern' => self::PLUGIN_EVENT_TYPE_REGEX],
                ],
            ],
        ];
    }

    /**
     * Tells whether a name is an excludable event type: an admitted built-in, or a well-formed plugin type.
     *
     * A plugin type need not be installed or enabled now; one that is not simply matches no history line.
     */
    private static function isExcludableEventType(mixed $type): bool
    {
        if (!is_string($type)) {
            return false;
        }
        if (in_array($type, self::HISTORY_EXCLUDABLE_EVENT_TYPES, true)) {
            return true;
        }

        return preg_match('/' . self::PLUGIN_EVENT_TYPE_REGEX . '/', $type) === 1;
    }

    /**
     * Returns the JSON Schema of dialogue.event_comments.rules: an object keyed by game event, each with a chance and a cooldown.
     *
     * @return array<string, mixed>
     */
    private static function eventCommentRulesSchema(): array
    {
        $rule = [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'chance' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 100],
                'cooldown_seconds' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_EVENT_COMMENT_COOLDOWN],
            ],
        ];
        $defaults = [];
        foreach (EventCommentCatalog::EVENTS as $event => $row) {
            // An overheard remark's chance is dialogue.interjections.chance; its row keeps only the wait.
            $defaults[$event] = $event === EventCommentCatalog::OVERHEARD
                ? ['label' => $row['label'], 'cooldown_seconds' => $row['cooldown']]
                : ['label' => $row['label'], 'chance' => $row['chance'], 'cooldown_seconds' => $row['cooldown']];
        }
        $properties = array_fill_keys(EventCommentCatalog::ids(), $rule);
        unset($properties[EventCommentCatalog::OVERHEARD]['properties']['chance']);

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => $properties,
            // Read by the settings page to show each event's built-in values next to its override.
            'x-event-defaults' => $defaults,
        ];
    }

    /**
     * Checks dialogue.event_comments.rules and returns it with whole numbers only and the events in catalog order.
     *
     * @return array<string, array{chance?: int, cooldown_seconds?: int}>
     */
    private static function checkEventCommentRules(string $key, mixed $value): array
    {
        if ($value === []) {
            return [];
        }
        if (!is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException("Configuration '{$key}' must be an object keyed by game event.");
        }
        $rules = [];
        // Older settings may contain the retired release reaction. Keep the other overrides.
        unset($value['release_item']);
        foreach ($value as $event => $rule) {
            if (!EventCommentCatalog::has($event)) {
                throw new InvalidArgumentException("Configuration '{$key}': '{$event}' is not a game event that can get a comment. Use "
                    . implode(', ', EventCommentCatalog::ids()) . '.');
            }
            if (!is_array($rule) || ($rule !== [] && array_is_list($rule)) || array_diff(array_keys($rule), ['chance', 'cooldown_seconds']) !== []) {
                throw new InvalidArgumentException("Configuration '{$key}': '{$event}' takes only chance and cooldown_seconds.");
            }
            // Overheard chance uses dialogue.interjections.chance. Ignore the old file's copy.
            if ($event === EventCommentCatalog::OVERHEARD) {
                unset($rule['chance']);
            }
            if (array_key_exists('chance', $rule) && (!is_int($rule['chance']) || $rule['chance'] < 0 || $rule['chance'] > 100)) {
                throw new InvalidArgumentException("Configuration '{$key}': the chance of '{$event}' must be an integer from 0 to 100.");
            }
            if (array_key_exists('cooldown_seconds', $rule) && (!is_int($rule['cooldown_seconds'])
                || $rule['cooldown_seconds'] < 0 || $rule['cooldown_seconds'] > self::MAX_EVENT_COMMENT_COOLDOWN)) {
                throw new InvalidArgumentException("Configuration '{$key}': the cooldown of '{$event}' must be an integer from 0 to "
                    . self::MAX_EVENT_COMMENT_COOLDOWN . ' seconds.');
            }
            if ($rule !== []) {
                $rules[$event] = $rule;
            }
        }

        return array_intersect_key(array_merge(array_fill_keys(EventCommentCatalog::ids(), null), $rules), $rules);
    }

    /**
     * The chance and cooldown of one game event comment: dialogue.event_comments.rules over the catalog's defaults.
     *
     * @return array{chance: int, cooldown_seconds: int}
     */
    public function eventCommentRule(string $event): array
    {
        $row = EventCommentCatalog::row($event);
        $rules = $this->get(self::EVENT_COMMENTS_RULES);
        $rule = is_array($rules) && is_array($rules[$event] ?? null) ? $rules[$event] : [];

        return [
            'chance' => is_int($rule['chance'] ?? null) ? $rule['chance'] : $row['chance'],
            'cooldown_seconds' => is_int($rule['cooldown_seconds'] ?? null) ? $rule['cooldown_seconds'] : $row['cooldown'],
        ];
    }

    /**
     * Returns the JSON Schema of a list of pronunciation rules, with the limits PronunciationDictionary checks.
     *
     * @return array<string, mixed>
     */
    private static function pronunciationSchema(): array
    {
        $text = static fn (int $maxLength): array => ['type' => 'string', 'minLength' => 1, 'maxLength' => $maxLength];

        return [
            'type' => 'array',
            'maxItems' => PronunciationDictionary::MAX_RULES,
            'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['source', 'spoken'],
                'properties' => [
                    'source' => $text(PronunciationDictionary::MAX_SOURCE_CHARACTERS),
                    'spoken' => $text(PronunciationDictionary::MAX_SPOKEN_CHARACTERS),
                    'enabled' => ['type' => 'boolean', 'default' => true],
                ],
            ],
        ];
    }

    /**
     * The accepted llm.conversation_mode values: every chat mode key, in list order, then rotate, with their names.
     *
     * @return array{type: string, enum: list<string>, enumNames: list<string>}
     */
    private static function conversationModeSchema(): array
    {
        $modes = NpcDialogueModel::modes();

        return [
            'type' => 'string',
            'enum' => [...array_keys($modes), NpcDialogueModel::ROTATE],
            'enumNames' => [...array_column($modes, 'name'), 'Rotate'],
        ];
    }

    /**
     * Checks a value against the setting's type and range, and returns it as it is stored.
     */
    private function validateValue(string $key, mixed $value): mixed
    {
        $type = self::SETTINGS[$key]['type'];
        if ($type === 'conversation_mode' && $value !== NpcDialogueModel::ROTATE
            && !(is_string($value) && isset(NpcDialogueModel::modes()[$value]))) {
            throw new InvalidArgumentException('Choose one of the chat modes, or Rotate.');
        }
        if ($type === 'history_mode' && !in_array($value, self::HISTORY_MODES, true)) {
            throw new InvalidArgumentException('Choose Standard or Compact.');
        }
        if ($key === 'conversations.next_speaker' && self::isDecisionTurnPolicy($value)) {
            $value = self::DECISION_TURN_POLICY;
        }
        if ($type === 'choice' && !in_array($value, self::SETTINGS[$key]['choices'], true)) {
            throw new InvalidArgumentException('Choose one of: ' . implode(', ', self::SETTINGS[$key]['choices']) . '.');
        }
        if ($type === 'setting_key_list') {
            // Global settings that the catalog lists, each once, stored without spaces in the order given. A key that
            // is no longer a listed global setting is dropped, not refused, so a star saved earlier never blocks a save.
            if (!is_string($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a comma-separated list of setting keys.");
            }
            $keys = array_values(array_unique(array_filter(array_map('trim', explode(',', $value)),
                static fn (string $item): bool => $item !== $key && isset(self::SETTINGS[$item]) && self::isPublished($item)
                    && in_array(self::SCOPE_GLOBAL, self::SETTINGS[$item]['scopes'], true))));
            if (count($keys) > self::MAX_FAVORITE_SETTINGS) {
                throw new InvalidArgumentException("Configuration '{$key}' lists more than " . self::MAX_FAVORITE_SETTINGS . ' settings.');
            }
            $value = implode(',', $keys);
        }
        // Exact selectable IDs only; the internal book reading treatment is not one.
        if ($type === 'voice_filter' && (!is_string($value) || !VoiceFilterCatalog::isKnown($value))) {
            throw new InvalidArgumentException('Choose one of the voice filters: ' . implode(', ', VoiceFilterCatalog::ids()) . '.');
        }
        if ($type === 'dialogue_language' && (!is_string($value) || !isset(self::DIALOGUE_LANGUAGES[$value]))) {
            throw new InvalidArgumentException('Choose a supported reply language or Automatic.');
        }
        if ($type === 'bool' && !is_bool($value)) {
            throw new InvalidArgumentException("Configuration '{$key}' must be a boolean.");
        }
        if ($type === 'int') {
            [$minimum, $maximum] = self::SETTINGS[$key]['range'];
            if (!is_int($value) || $value < $minimum || $value > $maximum) {
                throw new InvalidArgumentException("Configuration '{$key}' must be an integer from {$minimum} to {$maximum}.");
            }
            // A positive decision ID must already be a decision connector. Zero and empty are not looked up. A stored chat ID is not rewritten here.
            if (self::isDecisionConnectorKey($key) && $value > 0 && self::usableDecisionConnectorId($value) === null) {
                $connector = LlmConnector::findById($value);
                throw new InvalidArgumentException($connector === null
                    ? 'The selected connector does not exist.'
                    : 'Choose a decision connector.');
            }
        }
        if ($key === 'bard.singing_voice' && (!is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{0,128}$/D', $value))) {
            throw new InvalidArgumentException('Enter an ElevenLabs voice ID or leave the singing voice blank.');
        }
        if ($type === 'multiline_text') {
            if (!is_string($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' must be plain text.");
            }
            $value = str_replace("\r\n", "\n", $value);
            // Allow tabs and line feeds in multiline text, but reject other control characters and invalid UTF-8.
            if (preg_match('/[\x00-\x08\x0B-\x1F\x7F-\x{009F}]/u', $value) !== 0) {
                throw new InvalidArgumentException("Configuration '{$key}' contains invalid text or control characters.");
            }
            if (mb_strlen($value, 'UTF-8') > self::MAX_ROLEPLAY_GUIDANCE_LENGTH) {
                throw new InvalidArgumentException("Configuration '{$key}' is longer than " . self::MAX_ROLEPLAY_GUIDANCE_LENGTH . ' characters.');
            }
        }
        if ($type === 'voice') {
            // Provider voice IDs can be case-sensitive.
            if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException("Configuration '{$key}' must be printable text.");
            }
            $value = trim($value);
            if (mb_strlen($value) > self::MAX_VOICE_ID_LENGTH) {
                throw new InvalidArgumentException("Configuration '{$key}' is longer than " . self::MAX_VOICE_ID_LENGTH . ' characters.');
            }
        }
        if ($type === 'audio_device') {
            // Used exactly as Windows reports it; only surrounding spaces are removed. '' means not chosen.
            if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException("Configuration '{$key}' must be printable text.");
            }
            $value = trim($value);
            if (strlen($value) > self::MAX_AUDIO_DEVICE_ID_LENGTH) {
                throw new InvalidArgumentException("Configuration '{$key}' is longer than " . self::MAX_AUDIO_DEVICE_ID_LENGTH . ' bytes.');
            }
        }
        if ($type === 'place' || $type === 'item') {
            // A location or item name, matched to the location catalog or to the game's items when used; stored trimmed.
            if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException("Configuration '{$key}' must be printable text.");
            }
            $value = trim($value);
            if (mb_strlen($value) > self::MAX_PLACE_LENGTH) {
                throw new InvalidArgumentException("Configuration '{$key}' is longer than " . self::MAX_PLACE_LENGTH . ' characters.');
            }
        }
        if ($type === 'url') {
            // '' means no URL; anything else must be an http(s) address, stored without a trailing slash.
            $value = is_string($value) ? rtrim(trim($value), '/') : $value;
            if (!is_string($value) || strlen($value) > self::MAX_URL_LENGTH
                || ($value !== '' && preg_match('#^https?://\S+$#', $value) !== 1)) {
                throw new InvalidArgumentException("Configuration '{$key}' must be an http or https URL, or empty.");
            }
        }
        if ($type === 'skyrim_datetime') {
            // Stored exactly as given, so a saved value always reads back the same; Reset restores the default start.
            if (!WorldManager::isStartDate($value)) {
                throw new InvalidArgumentException('Enter a real Skyrim date and time as YYYY-MM-DD HH:MM:SS, for example '
                    . WorldManager::DEFAULT_START_DATE . '. The calendar has no leap years.');
            }
        }
        if ($type === 'float') {
            // JSON has one number type, so whole numbers such as 1 are accepted too.
            [$minimum, $maximum] = self::SETTINGS[$key]['range'];
            if ((!is_float($value) && !is_int($value)) || $value < $minimum || $value > $maximum) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a number from {$minimum} to {$maximum}.");
            }
            $value = (float) $value;
        }
        if ($type === 'event_type_list') {
            // Exact names only: no trimming, case folding, aliases or comma lists.
            if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_HISTORY_EXCLUDED_EVENT_TYPES) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a list of at most " . self::MAX_HISTORY_EXCLUDED_EVENT_TYPES . ' event types.');
            }
            foreach ($value as $item) {
                if (!self::isExcludableEventType($item)) {
                    throw new InvalidArgumentException("Configuration '{$key}': " . (is_string($item) ? "'{$item}'" : 'a non-text item')
                        . ' is not an excludable event type. Use ' . implode(', ', self::HISTORY_EXCLUDABLE_EVENT_TYPES) . ' or plugin.<plugin>.<event>.');
                }
            }
            if (count(array_unique($value)) !== count($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' lists an event type twice.");
            }
        }
        if ($type === 'spell_name_list') {
            // Whole names, stored trimmed as written; two names that differ only in case are one name.
            if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_IGNORED_SPELLS) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a list of at most " . self::MAX_IGNORED_SPELLS . ' spell names.');
            }
            $value = array_map(static fn (mixed $name): mixed => is_string($name) ? trim($name) : $name, $value);
            foreach ($value as $name) {
                if (!is_string($name) || $name === '' || mb_strlen($name, 'UTF-8') > self::MAX_SPELL_NAME_LENGTH
                    || preg_match('/[\x00-\x1F\x7F]/u', $name) !== 0) {
                    throw new InvalidArgumentException("Configuration '{$key}': each spell name must be printable text of 1 to "
                        . self::MAX_SPELL_NAME_LENGTH . ' characters.');
                }
            }
            if (count(array_unique(array_map(static fn (string $name): string => mb_strtolower($name, 'UTF-8'), $value))) !== count($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' lists a spell twice.");
            }
        }
        if ($type === 'emotion_list') {
            // Exact lowercase words, as the prompt lists them; no trimming, case folding or comma lists.
            if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_DIALOGUE_EMOTIONS) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a list of at most " . self::MAX_DIALOGUE_EMOTIONS . ' emotion words.');
            }
            foreach ($value as $item) {
                if (!is_string($item) || preg_match('/' . self::DIALOGUE_EMOTION_REGEX . '/', $item) !== 1) {
                    throw new InvalidArgumentException("Configuration '{$key}': " . (is_string($item) ? "'{$item}'" : 'a non-text item')
                        . ' is not an emotion word. Use one lowercase word of letters, hyphens or underscores, up to 32 characters.');
                }
            }
            if (count(array_unique($value)) !== count($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' lists an emotion twice.");
            }
        }
        if ($type === 'prompt_section_list') {
            // Exact identifiers from the allowlist only, each once; a retired section saved earlier is dropped, not refused.
            if (!is_array($value) || !array_is_list($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a list of prompt sections.");
            }
            $value = array_values(array_filter($value, static fn (mixed $item): bool => !in_array($item, self::RETIRED_PROMPT_SECTIONS, true)));
            foreach ($value as $item) {
                if (!is_string($item) || !array_key_exists($item, self::PROMPT_EXCLUDABLE_SECTIONS)) {
                    throw new InvalidArgumentException("Configuration '{$key}': " . (is_string($item) ? "'{$item}'" : 'a non-text item')
                        . ' is not a prompt section that can be left out. Use ' . implode(', ', array_keys(self::PROMPT_EXCLUDABLE_SECTIONS)) . '.');
                }
            }
            if (count(array_unique($value)) !== count($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' lists a section twice.");
            }
        }
        if ($type === 'event_comment_type_list') {
            // Exact event names from the allowlist only, each once; an old name (word_learned) is stored as the event it now is.
            if (!is_array($value) || !array_is_list($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a list of game events.");
            }
            $value = array_filter($value, static fn (mixed $event): bool => $event !== 'release_item');
            $value = array_values(array_unique(array_map(EventCommentCatalog::canonical(...), $value), SORT_REGULAR));
            foreach ($value as $item) {
                if (!is_string($item) || !array_key_exists($item, self::EVENT_COMMENT_TYPES)) {
                    throw new InvalidArgumentException("Configuration '{$key}': " . (is_string($item) ? "'{$item}'" : 'a non-text item')
                        . ' is not a game event that can get a comment. Use ' . implode(', ', array_keys(self::EVENT_COMMENT_TYPES)) . '.');
                }
            }
            if (count(array_unique($value)) !== count($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' lists a game event twice.");
            }
        }
        if ($type === 'event_comment_rules') {
            $value = self::checkEventCommentRules($key, $value);
        }
        if ($type === 'dynamic_biography_field_list' && NpcDynamicBiography::selectionOf($value, true) === null) {
            // Exact keys from the allowlist only, each once; stored as written.
            throw new InvalidArgumentException("Configuration '{$key}' must be a list of distinct fields from: "
                . implode(', ', array_keys(NpcDynamicBiography::FIELDS)) . '.');
        }
        if ($type === 'name_list') {
            // Printable names, stored trimmed; the same name twice, ignoring ASCII case as the match does, is refused.
            if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_PROMPT_EXCLUDED_NAMES) {
                throw new InvalidArgumentException("Configuration '{$key}' must be a list of at most " . self::MAX_PROMPT_EXCLUDED_NAMES . ' names.');
            }
            foreach ($value as $index => $item) {
                $printable = is_string($item) && mb_check_encoding($item, 'UTF-8') && preg_match('/[\x00-\x1F\x7F]/', $item) !== 1;
                $name = $printable ? trim($item) : '';
                if ($name === '' || mb_strlen($name, 'UTF-8') > self::MAX_PROMPT_EXCLUDED_NAME_LENGTH) {
                    throw new InvalidArgumentException("Configuration '{$key}': each name must be printable text of 1 to "
                        . self::MAX_PROMPT_EXCLUDED_NAME_LENGTH . ' characters.');
                }
                $value[$index] = $name;
            }
            if (count(array_unique(array_map('strtolower', $value))) !== count($value)) {
                throw new InvalidArgumentException("Configuration '{$key}' lists a name twice.");
            }
        }
        if ($type === 'pronunciation') {
            // Stored trimmed, with "enabled" always set; the dictionary's own checks name the rule at fault.
            try {
                $value = PronunciationDictionary::normalizeRules($value);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException("Configuration '{$key}': {$exception->getMessage()}", 0, $exception);
            }
        }

        return $value;
    }
}
