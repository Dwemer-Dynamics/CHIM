<?php

/**
 * Lists shipped templates and their feature owners for the Prompts Manager page.
 *
 * The set of templates is fixed here; nothing from a request ever names a file. The text
 * always comes from the same templates/*.txt files PromptManager renders, so this class holds no copy of the shipped wording.
 * Worker text also comes from checked-in files. Placeholders stay literal: no NPC, player,
 * history or other game data is filled in. Two templates accept a server-wide addition
 * (see PromptTemplateOverrides); the shipped text itself is never changed.
 *
 * The prompt fragments of enabled plugins (PluginPromptFragments) are listed under Plugins with IDs that
 * start with "plugin_"; their text comes from the plugin's own files and they leave the list with the plugin.
 */
declare(strict_types=1);

namespace Chim\Managers\PromptManager;

use Chim\Managers\PluginManager\PluginPromptFragments;

final class PromptTemplateCatalog
{
    // The largest template file that is read; a bigger one is reported as unavailable.
    private const MAX_SOURCE_BYTES = 16384;

    // A {{name}} placeholder as PromptManager replaces it.
    private const PLACEHOLDER = '/\{\{([a-z_]+)\}\}/';

    /**
     * The original nine dialogue template IDs served by the additions API.
     */
    private const TEMPLATES = [
        'roleplay_instructions' => [
            'label' => 'Roleplay instructions',
            'part' => 'system',
            'use' => 'Opens the system message of every dialogue request: who the NPC is and how to play them.',
        ],
        'first_meeting' => [
            'editable' => true,
            'label' => 'First meeting',
            'part' => 'system',
            'use' => 'Written in the first_meeting section when the NPC talks with the player for the first time.',
        ],
        'new_acquaintance' => [
            'editable' => true,
            'label' => 'Recent acquaintance',
            'part' => 'system',
            'use' => 'Written in the first_meeting section during the next few conversations after the first.',
        ],
        'general_instructions' => [
            'label' => 'General instructions',
            'part' => 'system',
            'use' => 'The general_instructions section of every dialogue request: grounding and spoken-only rules.',
        ],
        'turn' => [
            'label' => 'Dialogue turn',
            'part' => 'turn',
            'use' => 'Starts the turn message of ordinary dialogue; the line being answered is quoted after it.',
        ],
        'rechat_turn' => [
            'label' => 'Rechat turn',
            'part' => 'turn',
            'use' => 'Starts the turn message when an NPC answers speech another NPC just delivered.',
        ],
        'response_format' => [
            'label' => 'Response format',
            'part' => 'format',
            'use' => 'The JSON answer format with gesture and full action fields, for a game that does not read dialogue.action and for a Cheat Mode console line.',
        ],
        'response_format_two_step' => [
            'label' => 'Response format, two-step',
            'part' => 'format',
            'use' => 'The JSON answer format for ordinary dialogue: the reply names a free-text intent and a second step resolves the action.',
        ],
        'rechat_response_format' => [
            'label' => 'Rechat response format',
            'part' => 'format',
            'use' => 'The JSON answer format for Rechat follow-ups: speech only, no gesture or action.',
        ],
    ];

    /** Additional dialogue templates with editable wording and protected format guidance. */
    private const ADDITIONAL_TEMPLATES = [
        'general_instructions_inline_narration' => [
            'feature' => 'narration',
            'label' => 'Inline narration instructions',
            'part' => 'system',
            'use' => 'Sets reply wording for eligible NPC turns with inline narration. The stage-direction format and character grounding stay required. A saved edit here still applies to both mode templates until that mode has its own edit.',
        ],
        'general_instructions_inline_narration_narrator' => [
            'feature' => 'narration',
            'label' => 'Inline narration, narrator voice',
            'part' => 'system',
            'use' => 'Optional wording when the narrator voice says the leading direction. If this prompt has no saved wording, the shared override applies when saved. Otherwise this template uses its default. The stage-direction format and character grounding stay required.',
        ],
        'general_instructions_inline_narration_npc' => [
            'feature' => 'narration',
            'label' => 'Inline narration, NPC and text only',
            'part' => 'system',
            'use' => 'Optional wording when the NPC says the direction or the direction is text only. If this prompt has no saved wording, the shared override applies when saved. Otherwise this template uses its default. The stage-direction format and character grounding stay required.',
        ],
        'standing_orders' => [
            'feature' => 'background_life',
            'label' => 'Standing orders',
            'part' => 'system',
            'use' => 'Introduces the NPC’s currently open Background Life orders when dialogue includes them.',
        ],
        'letter_correspondence' => [
            'feature' => 'background_life',
            'label' => 'Letter correspondence',
            'part' => 'system',
            'use' => 'Introduces the letters the player and the NPC exchanged by courier and have not talked through face to face yet.',
        ],
        'interact_planner' => [
            'feature' => 'actions',
            'label' => 'Interact planner',
            'part' => 'system',
            'use' => 'Turns what the player describes doing in the Interact menu into checked game effects. The answer format, the effect bounds and the effect list stay required.',
        ],
        'scene_notes' => [
            'feature' => 'director',
            'label' => 'Scene notes',
            'part' => 'system',
            'use' => 'Introduces unexpired Director scene notes from the current load when dialogue includes them.',
        ],
    ];

    /** Describes other prompt owners. Files name checked-in worker templates in their order of use. */
    private const RELATED = [
        'grounding_and_private_context' => [
            'feature' => 'dialogue',
            'label' => 'Grounding and private turn context',
            'use' => 'Dialogue assembles nearby facts, history, reminders and tool offers as needed. Live observations and conversation content stay out of this editor.',
        ],
        'crosshair_observation' => [
            'feature' => 'dialogue',
            'label' => 'Crosshair observation',
            'use' => 'The observation route asks the NPC for a short reply about the object being inspected. It uses the profile, situation and reply language.',
        ],
        'combat_bark' => [
            'feature' => 'dialogue',
            'label' => 'Combat bark',
            'use' => 'During an eligible fight the bark route requests a short in-character line using bounded combat context and profile details.',
        ],
        'companion_comment' => [
            'feature' => 'dialogue',
            'label' => 'Companion comment (after a fight)',
            'use' => 'When a fight quiets down, a companion makes one brief remark to the player. It also sees the scene and the last lines '
                . 'it witnessed. Request logs list this call as companion_comment. The length and spoken-only rules stay required.',
        ],
        'npc_event_comment' => [
            'feature' => 'dialogue',
            'label' => 'NPC game event comment',
            'use' => 'A nearby NPC comments once on a game event such as a player level-up, a learned Word of Power or a notable kill. '
                . 'It gets the whole dialogue prompt (profile, memories, scene and history) with the event in place of a player\'s line.',
        ],
        'npc_quest_comment' => [
            'feature' => 'quests',
            'label' => 'NPC quest comment',
            'use' => 'The quest comment route asks the NPC to respond to the current quest event. Quest facts and still-open objectives are supplied by the game.',
        ],
        'narrator_checkpoints' => [
            'feature' => 'narration',
            'label' => 'Checkpoint narration',
            'use' => 'Narration composes a spoken line from the eligible scene, history or object. Each mode has its own grounding rules.',
        ],
        'narrated_books' => [
            'feature' => 'books',
            'label' => 'Narrated book excerpt',
            'use' => 'The narrator uses a bounded book excerpt or text and returns spoken narration. The book text is treated as game data.',
        ],
        'companion_reading' => [
            'feature' => 'books',
            'label' => 'Companion reading reaction',
            'use' => 'The reading sequence can ask a companion to react briefly to an excerpt. The dialogue parser expects speech without actions.',
        ],
        'idle_npc_directive' => [
            'feature' => 'dialogue',
            'label' => 'Idle NPC directive (bored NPC)',
            'use' => 'When the player is idle, the game director gives one nearby NPC an instruction for a bored line to the player. '
                . 'The generated directive becomes input to a later dialogue turn. Request logs list this call as npc_bored.instruction. '
                . 'The actor and listener binding and the answer fields stay required.',
        ],
        'player_respeech' => [
            'feature' => 'dialogue',
            'label' => 'Player respeech',
            'use' => 'Restyles the spoken line using optional player background and speech style. If rewriting fails, the original line is used.',
            'owner_url' => 'configuration?tab=player',
            'owner_label' => 'Open Player settings',
        ],
        'player_auto_chat' => [
            'feature' => 'dialogue',
            'label' => 'Player Auto Chat',
            'use' => 'Turns a chat Auto Chat instruction into the line the player character says. The NPC answers the generated line. This text decides what the line says and its language. If writing fails, the line is refused.',
            'owner_url' => 'configuration?tab=player',
            'owner_label' => 'Open Player settings',
        ],
        'player_auto_chat_continue' => [
            'feature' => 'dialogue',
            'label' => 'Player Auto Chat (short input)',
            'use' => 'Used instead of Player Auto Chat when the typed Auto Chat text has fewer than five characters: the player character says a line that continues the current conversation. The line is in the language of the conversation unless you replace this text: your text then decides the language. If writing fails, the line is refused.',
            'owner_url' => 'configuration?tab=player',
            'owner_label' => 'Open Player settings',
        ],
        'player_auto_chat_suggestions' => [
            'feature' => 'dialogue',
            'label' => 'Player Auto Chat suggestions',
            'use' => 'Offers two lines for the player to choose from while Auto Chat is open. Only the chosen line is spoken.',
            'owner_url' => 'configuration?tab=player',
            'owner_label' => 'Open Player settings',
        ],
        'scene_classifier' => [
            'feature' => 'decisions',
            'label' => 'Scene classifier',
            'use' => 'Classifies a short dialogue window against a fixed set of scene categories. The chosen cue can influence ordinary dialogue.',
        ],
        'quest_progression' => [
            'feature' => 'quests',
            'label' => 'Quest progression choice',
            'use' => 'The authored quest definition controls the available progression choices. The quest engine validates the chosen transition.',
            'owner_url' => '?section=roleplay&tab=questgen',
            'owner_label' => 'Open AI Quest Manager',
        ],
        'quest_draft' => [
            'feature' => 'quests',
            'label' => 'Quest draft generation',
            'use' => 'The quest authoring tool turns an author brief and cast into a structured quest draft for review.',
            'owner_url' => '?section=roleplay&tab=questgen',
            'owner_label' => 'Open AI Quest Manager',
        ],
        'oghma_topic' => [
            'feature' => 'lore',
            'label' => 'Oghma topic routing',
            'use' => 'The router asks for one English lore topic when the selected dialogue lane enables Oghma. The library owns entries and tags.',
            'owner_url' => 'configuration?tab=oghma',
            'owner_label' => 'Open Oghma Library',
        ],
        'vision_scene' => [
            'feature' => 'vision',
            'label' => 'Scene and crosshair description',
            'use' => 'The vision route sends an image and a fixed description request to the image-to-text connector. The result becomes scene context.',
        ],
        'vision_background' => [
            'feature' => 'vision',
            'label' => 'NPC background description',
            'use' => 'The background vision route chooses wording for an NPC or place, then saves the resulting description for eligible dialogue.',
        ],
        'biography_draft' => [
            'feature' => 'biography',
            'label' => 'Biography draft and autofill',
            'use' => 'The NPC editor and the autofill worker share one biography generator. Its structured output is checked before saving or review.',
            'owner_url' => 'configuration?tab=npc',
            'owner_label' => 'Open NPCs',
        ],
        'dynamic_biography' => [
            'feature' => 'biography',
            'label' => 'Dynamic profile',
            'use' => 'Rewrites the selected profile fields, one model call each, and the recent developments from the NPC\'s recollections and recent events.',
        ],
        'context_episodes' => [
            'feature' => 'memory',
            'label' => 'Context episode summarization',
            'use' => 'The memory worker converts bounded context windows to classified scene episodes for recall.',
        ],
        'middle_term_memory' => [
            'feature' => 'memory',
            'label' => 'Recollections',
            'use' => 'The worker combines eligible episodes with a prior digest for later dialogue recall.',
        ],
        'requested_npc_diary' => [
            'feature' => 'diaries',
            'label' => 'Requested NPC diary',
            'use' => 'Writes a private NPC diary from sources approved for that request. The diary’s preview and consent stay on the diary page.',
            'owner_url' => '?section=roleplay&tab=diaries',
            'owner_label' => 'Open Diaries',
        ],
        'wait_npc_diary' => [
            'feature' => 'diaries',
            'label' => 'Wait-triggered NPC diary',
            'use' => 'An eligible wait can trigger a diary. Blank wording uses the default. It accepts #HERIKA_NAME# and #PLAYER_NAME#.',
            // Edited on this page as the existing setting: Global or one named profile, through the settings edit API.
            'setting_key' => 'diary.prompt',
            'setting_blank' => 'default',
            'setting_variables' => ['#HERIKA_NAME#', '#PLAYER_NAME#'],
        ],
        'player_diary' => [
            'feature' => 'diaries',
            'label' => 'Player diary',
            'use' => 'Writes a private entry using the player’s settings and approved sources. The diary page owns consent and preview.',
            'owner_url' => '?section=roleplay&tab=diaries',
            'owner_label' => 'Open Diaries',
        ],
        'background_life_simulation' => [
            'feature' => 'background_life',
            'label' => 'Daily and standard simulation',
            'use' => 'Background Life simulates an NPC’s day using the shared system text and the active simulation mode.',
        ],
        'background_life_letters' => [
            'feature' => 'background_life',
            'label' => 'Background Life letters',
            'use' => 'The simulation uses this wording when an NPC may write a letter.',
        ],
        'background_life_conversation' => [
            'feature' => 'background_life',
            'label' => 'Background Life conversations',
            'use' => 'Writes a short conversation between a Background Life NPC and someone near it, or a merchant it traded with, from both profiles.',
        ],
        'smart_wait' => [
            'feature' => 'narration',
            'label' => 'Smart Wait narration',
            'use' => 'After a Smart Wait, the narrator privately tells the player what happened, from how long the wait lasted, what the player described and who was nearby. The faithfulness rules and the reply format stay fixed.',
        ],
        'narrator_reply' => [
            'feature' => 'narration',
            'label' => 'Narrator reply',
            'use' => 'What a private narrator is asked to do when the player talks to it.',
        ],
        'narrator_commentary' => [
            'feature' => 'narration',
            'label' => 'Narrator scene commentary',
            'use' => 'What a private narrator is asked to do when the player requests a comment on the current scene.',
        ],
        'narrator_reply_style' => [
            'feature' => 'narration',
            'label' => 'Narrator reply style',
            'use' => 'The length and voice rule of every private narrator reply. Grounding, the untrusted-data rules and the reply format stay fixed.',
        ],
        'narrator_welcome' => [
            'feature' => 'narration',
            'label' => 'Narrator welcome',
            'use' => 'How a narrator welcomes the player back on load. A welcome prompt set on the Narrators page goes before it.',
        ],
        'narrator_random' => [
            'feature' => 'narration',
            'label' => 'Narrator random scene',
            'use' => 'The length and form of a random scene description. A random prompt set on the Narrators page goes before it; the rule to use only the supplied scene stays fixed.',
        ],
        'narrator_bored' => [
            'feature' => 'narration',
            'label' => 'Narrator bored remark',
            'use' => 'The length and form of a bored remark. A bored prompt set on the Narrators page goes before it; the scene-only and no-question rules stay fixed.',
        ],
        'npc_greeting' => [
            'feature' => 'dialogue',
            'label' => 'NPC greeting',
            'use' => 'An NPC greets the player who comes back after some time away. The word limit and the rule against invented facts stay fixed.',
        ],
        'npc_drunk' => [
            'feature' => 'dialogue',
            'label' => 'Drunk NPC',
            'use' => 'What an NPC who drank too much is told about itself, in its <drunk> section, while Drunk NPCs (Settings > World) says it is drunk.',
        ],
        'npc_drunk_turn' => [
            'feature' => 'dialogue',
            'label' => 'Drunk NPC turn reminder',
            'use' => 'A short reminder at the end of the dialogue turn, while the NPC is drunk, so its line stays drunk. {{npc}} is the NPC\'s name.',
        ],
        'interact_reaction' => [
            'feature' => 'actions',
            'label' => 'Interact reaction',
            'use' => 'The NPC reacts aloud after the player used Interact on it. The word limit and the rules about recorded outcomes stay fixed.',
        ],
        'npc_bored_line' => [
            'feature' => 'dialogue',
            'label' => 'NPC bored line',
            'use' => 'An idle NPC speaks up on its own, following the idle directive. The word limit, the directive and the spoken-only rules stay fixed.',
        ],
        'npc_overheard_comment' => [
            'feature' => 'dialogue',
            'label' => 'Overheard comment',
            'use' => 'A companion remarks on something another character just said nearby. The word limit and the rules against repeating or answering for them stay fixed.',
        ],
        'narrated_book_ending' => [
            'feature' => 'books',
            'label' => 'Narrated book ending',
            'use' => 'The narrator closes a reading using the portion already heard.',
        ],
        'narrated_book_summary' => [
            'feature' => 'books',
            'label' => 'Narrated book summary',
            'use' => 'The narrator summarizes available book text. The book and its title remain separate.',
        ],
        'vision_place' => [
            'feature' => 'vision',
            'label' => 'Place background description',
            'use' => 'The image-to-text connector describes a place from a game frame.',
        ],
        'rechat_strict_turn' => [
            'feature' => 'rechat',
            'label' => 'Strict Rechat turn',
            'use' => 'This wording guides the NPC when Rechat must address the most recent speaker.',
        ],
        'npc_book_summary' => [
            'feature' => 'books',
            'label' => 'NPC book summary',
            'use' => 'This wording guides the NPC when the player asks what a book is about.',
        ],
        'background_life_inception' => [
            'feature' => 'background_life',
            'label' => 'Inception',
            'use' => 'The simulation uses this wording when an NPC has an Inception thought.',
        ],
        'requested_npc_diary_style' => [
            'feature' => 'diaries',
            'label' => 'Requested NPC diary style',
            'use' => 'How a requested NPC diary entry is written: person, length and voice. The speaker rules, the evidence rule and the plain-text format stay fixed.',
        ],
        'player_diary_style' => [
            'feature' => 'diaries',
            'label' => 'Player diary style',
            'use' => 'How a player diary entry is written: person, length and voice. The notes-only rule and the plain-text format stay fixed.',
        ],
        'bard_song' => [
            'feature' => 'dialogue',
            'label' => 'Bard song',
            'use' => 'The style of a bard\'s song. The title plus four lines format stays fixed, because the song is checked and sung from it.',
        ],
        'individual_memory' => [
            'feature' => 'memory',
            'label' => 'Individual memory',
            'use' => 'Writes an NPC\'s own memory of the events it witnessed. The character reference block stays fixed.',
        ],
        'continue_speaking' => [
            'feature' => 'dialogue',
            'label' => 'Continue speaking',
            'use' => 'The turn when the player waits silently for the NPC to go on.',
        ],
        'inject_react' => [
            'feature' => 'dialogue',
            'label' => 'Inject and Chat reaction',
            'use' => 'The turn when the NPC reacts to a scene note the player injected. The observation stays separate.',
        ],
        'npc_interrupt' => [
            'feature' => 'dialogue',
            'label' => 'Interruption',
            'use' => 'Guidance when an NPC cuts in before the speaker finishes. The word limit stays fixed.',
        ],
        'npc_overlap' => [
            'feature' => 'dialogue',
            'label' => 'Overlap',
            'use' => 'Guidance when an NPC starts talking over the last few words. The word limit stays fixed.',
        ],
        'bounty_added_reaction' => [
            'feature' => 'actions',
            'label' => 'Bounty added reaction',
            'use' => 'A guard reacts after adding a bounty. The rules about further guard actions and taken items stay fixed.',
        ],
        'bounty_paid_reply' => [
            'feature' => 'actions',
            'label' => 'Bounty paid reply',
            'use' => 'A guard confirms the bounty is paid. The rules about further actions and taken items stay fixed.',
        ],
        'check_inventory_reply' => [
            'feature' => 'actions',
            'label' => 'Check inventory reply',
            'use' => 'The NPC talks about its inventory result. The no-follow-up-question rule stays fixed.',
        ],
        'inspect_surroundings_reply' => [
            'feature' => 'actions',
            'label' => 'Inspect surroundings reply',
            'use' => 'The NPC talks about what it saw around it. The rules against repeating its earlier line and against follow-up questions stay fixed.',
        ],
        'soulgaze_reply' => [
            'feature' => 'actions',
            'label' => 'Soulgaze reply',
            'use' => 'The NPC describes its Soulgaze vision. The untrusted-evidence rule stays fixed.',
        ],
        'look_over_reply' => [
            'feature' => 'actions',
            'label' => 'Look over reply',
            'use' => 'The NPC says what it noticed after walking up to someone ({{target}}). The observation-only rules stay fixed.',
        ],
        'narrator_joining' => [
            'feature' => 'narration',
            'label' => 'Narrator joining',
            'use' => 'How a second narrator chimes in after the last one. The rule against speaking for others or repeating stays fixed.',
        ],
        'narrator_quest_comment' => [
            'feature' => 'narration',
            'label' => 'Narrator quest comment',
            'use' => 'The length of a narrator quest comment. A quest comment prompt set on the Narrators page goes before it; the quest-facts and objective rules stay fixed.',
        ],
        'director_scene' => [
            'feature' => 'director',
            'label' => 'Director scene',
            'use' => 'The opening of the Director scene planner. The beat rules, cast, limits and JSON schema stay fixed.',
        ],
        'director_spoken_line' => [
            'feature' => 'director',
            'label' => 'Director spoken line',
            'use' => 'How an NPC is told to act out a direction for the player. The direction itself, length and grounding rules stay fixed.',
        ],
        'director_scene_line' => [
            'feature' => 'director',
            'label' => 'Director scene line',
            'use' => 'How each NPC plays its beat in a Director scene ({{npc}}). The direction, the never-quote rule and length stay fixed.',
        ],
        'character_draft' => [
            'feature' => 'biography',
            'label' => 'Character draft',
            'use' => 'The opening of the new NPC generator. The relationship, item and JSON rules stay fixed.',
        ],
        'npc_hypnosis' => [
            'feature' => 'biography',
            'label' => 'Hypnosis',
            'use' => 'What hypnosis asks the model to rewrite. The fields to keep, the field limits and the JSON answer stay fixed.',
        ],
        'vision_npc_appearance' => [
            'feature' => 'vision',
            'label' => 'NPC appearance description',
            'use' => 'What an NPC appearance description from a picture covers. The background, interface and name rules stay fixed.',
        ],
        'vision_item' => [
            'feature' => 'vision',
            'label' => 'Item picture description',
            'use' => 'How an item is described from its picture. The not-visible answer and the no-instructions rule stay fixed.',
        ],
        'biography_field_core' => [
            'feature' => 'biography',
            'label' => 'Biography: core identity',
            'use' => 'Dynamic Biography rules for the core identity field.',
        ],
        'biography_field_appearance' => [
            'feature' => 'biography',
            'label' => 'Biography: appearance',
            'use' => 'Dynamic Biography rules for the appearance field.',
        ],
        'biography_field_occupation' => [
            'feature' => 'biography',
            'label' => 'Biography: occupation',
            'use' => 'Dynamic Biography rules for the occupation field.',
        ],
        'biography_field_personality' => [
            'feature' => 'biography',
            'label' => 'Biography: personality',
            'use' => 'Dynamic Biography rules for the personality field.',
        ],
        'biography_field_speechstyle' => [
            'feature' => 'biography',
            'label' => 'Biography: speech style',
            'use' => 'Dynamic Biography rules for the speech style field.',
        ],
        'biography_field_goals' => [
            'feature' => 'biography',
            'label' => 'Biography: goals',
            'use' => 'The opening line of the goals update. The operations format stays fixed.',
        ],
        'biography_field_rules' => [
            'feature' => 'biography',
            'label' => 'Biography: shared field rules',
            'use' => 'Rules added to every rewritten text field: present tense, lasting traits, plain text.',
        ],
        'biography_recent_developments' => [
            'feature' => 'biography',
            'label' => 'Biography: recent developments',
            'use' => 'What the recent developments note covers and how long it is. The unchanged answer and the evidence rule stay fixed.',
        ],
        'context_episodes_request' => [
            'feature' => 'memory',
            'label' => 'Memory episodes request',
            'use' => 'What the memory episodes should keep. The JSON shape, counts and conversation numbering stay fixed.',
        ],
        'middle_term_request' => [
            'feature' => 'memory',
            'label' => 'Middle-term memory request',
            'use' => 'The sections and length of the middle-term summary. The opening line and the required first heading stay fixed.',
        ],
        'rumor_scan' => [
            'feature' => 'lore',
            'label' => 'Rumor scanner',
            'use' => 'What counts as a rumor worth spreading. The log, the existing rumors, the field rules and the JSON answer stay fixed.',
        ],
        'background_life_thought' => [
            'feature' => 'background_life',
            'label' => 'Background Life thought',
            'use' => 'The thought asked for in a standard run.',
        ],
        'background_life_diary' => [
            'feature' => 'background_life',
            'label' => 'Background Life diary',
            'use' => 'The diary entry asked for in a standard run.',
        ],
        'background_life_daily_thought' => [
            'feature' => 'background_life',
            'label' => 'Background Life daily thought',
            'use' => 'The thought asked for in a daily run.',
        ],
        'background_life_daily_diary' => [
            'feature' => 'background_life',
            'label' => 'Background Life daily diary',
            'use' => 'The optional diary entry asked for in a daily run.',
        ],
        'background_life_letter_reply' => [
            'feature' => 'background_life',
            'label' => 'Background Life letter reply',
            'use' => 'How the NPC answers letters from the player. The required or expected marker and the letter format stay fixed.',
        ],
        'rated_reply_insights' => [
            'feature' => 'review',
            'label' => 'Rated reply insights',
            'use' => 'Summarizes feedback on rated dialogue. Author remarks and recorded dialogue stay private.',
        ],
    ];

    private const FEATURES = [
        'dialogue' => 'Dialogue',
        'rechat' => 'Rechat',
        'narration' => 'Narration',
        'director' => 'Director',
        'actions' => 'Actions',
        'decisions' => 'Decisions',
        'quests' => 'Quests',
        'books' => 'Books',
        'lore' => 'Lore',
        'vision' => 'Vision',
        'biography' => 'Biography',
        'memory' => 'Memory',
        'diaries' => 'Diaries',
        'background_life' => 'Background Life',
        'review' => 'Reply Review',
        'plugins' => 'Plugins',
    ];

    // Names for the three places a template can appear, used to group the list.
    private const PARTS = [
        'system' => 'System message',
        'turn' => 'Turn message',
        'format' => 'Answer format',
    ];

    /**
     * Uses the directory PromptManager renders from; tests may pass another one.
     */
    public function __construct(private readonly string $templateDirectory = __DIR__ . '/templates')
    {
    }

    /**
     * Returns the editor directory. Existing API callers keep the original template IDs.
     *
     * @return array{parts: array<string, string>, features: array<string, string>, templates: list<array<string, mixed>>}
     */
    public function catalog(): array
    {
        $templates = [];
        foreach (self::TEMPLATES + self::ADDITIONAL_TEMPLATES as $id => $meta) {
            $feature = $meta['feature'] ?? match ($id) {
                'rechat_turn', 'rechat_response_format' => 'rechat',
                'response_format_two_step' => 'actions',
                default => 'dialogue',
            };
            $templates[] = $this->entry($id, $meta) + ['feature' => $feature];
        }
        foreach (self::RELATED as $id => $meta) {
            $entry = $this->relatedEntry($id, $meta);
            if ($id !== 'background_life_inception' || $entry['available']) {
                $templates[] = $entry;
            }
        }
        foreach (PluginPromptFragments::all() as $pluginId => $plugin) {
            foreach ($plugin['fragments'] as $fragment) {
                $templates[] = self::fragmentEntry(['plugin_id' => (string) $pluginId, 'plugin_name' => $plugin['name']] + $fragment);
            }
        }

        return ['parts' => self::PARTS, 'features' => self::FEATURES, 'templates' => $templates];
    }

    /**
     * Returns one listed template, or null when the ID is not one of the nine.
     *
     * @return array<string, mixed>|null
     */
    public function detail(string $id): ?array
    {
        if (($limit = PromptTokenLimits::definition($id)) !== null) {
            $source = (string) $limit['default'];

            return ['id' => $id, 'source' => $source, 'placeholders' => [], 'digest' => hash('sha256', $source)];
        }
        // A plugin fragment may itself end in __fixed; only templates have a fixed-instructions entry.
        if (str_ends_with($id, PromptWording::FIXED_SUFFIX) && PluginPromptFragments::find($id) === null) {
            return $this->fixedDetail(substr($id, 0, -strlen(PromptWording::FIXED_SUFFIX)));
        }
        $files = self::TEMPLATES + self::ADDITIONAL_TEMPLATES;
        if (isset($files[$id])) {
            return $this->entry($id, $files[$id]);
        }

        if (isset(self::RELATED[$id])) {
            return $this->relatedEntry($id, self::RELATED[$id]);
        }
        $fragment = PluginPromptFragments::find($id);

        return $fragment === null ? null : self::fragmentEntry($fragment);
    }

    /** Identifies entries that save wording in the common store. */
    public static function isEditable(string $id): bool
    {
        if (PromptTokenLimits::definition($id) !== null) {
            return true;
        }
        // A plugin fragment may itself end in __fixed; only templates have a fixed-instructions entry.
        if (str_ends_with($id, PromptWording::FIXED_SUFFIX) && PluginPromptFragments::find($id) === null) {
            // Fixed instructions come only from template files; fixedDetail() says whether this one has any.
            $base = substr($id, 0, -strlen(PromptWording::FIXED_SUFFIX));

            return isset(self::TEMPLATES[$base]) || isset(self::ADDITIONAL_TEMPLATES[$base]) || isset(PromptWording::WORKER_FILES[$base]);
        }

        return isset(self::TEMPLATES[$id]) || isset(self::ADDITIONAL_TEMPLATES[$id])
            || array_key_exists($id, PromptWording::DEFAULTS) || isset(PromptWording::WORKER_FILES[$id])
            || PluginPromptFragments::find($id) !== null;
    }

    /** Checks the allowlist before accepting an ID from the route. */
    public static function isListed(string $id): bool
    {
        return isset(self::TEMPLATES[$id]) || isset(self::ADDITIONAL_TEMPLATES[$id]) || isset(self::RELATED[$id])
            || PluginPromptFragments::find($id) !== null;
    }

    /** Uses the owning feature's default for revision validation. */
    public function sourceDigest(string $id): ?string
    {
        return $this->detail($id)['digest'] ?? null;
    }

    /** Lists editor metadata without exposing saved text. */
    public function summaries(): array
    {
        $catalog = $this->catalog();
        foreach ($catalog['templates'] as &$entry) {
            $entry['has_fixed'] = ($entry['fixed_text'] ?? '') !== '';
            unset($entry['source'], $entry['protected_format'], $entry['fixed_text']);
        }
        unset($entry);

        return $catalog;
    }

    /**
     * Describes a template's fixed instructions as a stored entry of their own, or null when it has none.
     *
     * The digest covers only the fixed text, so a saved edit goes stale when a shipped update changes it.
     *
     * @return array{id: string, source: string, placeholders: list<string>, digest: string}|null
     */
    private function fixedDetail(string $id): ?array
    {
        $fixed = self::isEditable($id . PromptWording::FIXED_SUFFIX) ? ($this->detail($id)['fixed_text'] ?? '') : '';
        if ($fixed === '') {
            return null;
        }
        preg_match_all(self::PLACEHOLDER, $fixed, $matches);

        return ['id' => $id . PromptWording::FIXED_SUFFIX, 'source' => $fixed,
            'placeholders' => array_values(array_unique($matches[1])), 'digest' => hash('sha256', $fixed)];
    }

    /**
     * Builds one entry: its description, the shipped text and the placeholders it uses, as written.
     *
     * @return array<string, mixed>
     */
    private function entry(string $id, array $meta): array
    {
        // Read exactly the template that PromptManager uses.
        $shipped = $this->readSource($id);
        [$before, $source, $after] = $shipped === null ? ['', null, ''] : PromptWording::templateParts($id, $shipped);
        $entry = [
            'id' => $id,
            'label' => $meta['label'],
            'part' => $meta['part'],
            'part_label' => self::PARTS[$meta['part']],
            'use' => $meta['use'],
            'editable' => true,
            'wording_mode' => 'replace',
            'protected_format' => $before . $after,
            'fixed_text' => $shipped === null ? '' : PromptWording::fixedText($id, $shipped),
            'available' => $source !== null,
            'source' => $source,
            'placeholders' => [],
            'digest' => null,
            'characters' => 0,
        ];
        if ($source === null) {
            return $entry;
        }

        preg_match_all(self::PLACEHOLDER, $source, $matches);
        $entry['placeholders'] = array_values(array_unique($matches[1]));
        // A digest of the shown text, so a later reader can tell when the shipped text changed.
        $entry['digest'] = hash('sha256', $shipped);
        $entry['characters'] = mb_strlen($source, 'UTF-8');

        return $entry;
    }

    /**
     * Describes generated prompts without pulling in any current game or configuration values.
     * Worker templates are shown as shipped, with separate headings where a mode selects among them.
     */
    private function relatedEntry(string $id, array $meta): array
    {
        $file = PromptWording::WORKER_FILES[$id] ?? null;
        $source = PromptWording::DEFAULTS[$id] ?? null;
        $protected = PromptWording::OWNED_RULES[$id] ?? '';
        $fixed = '';
        if ($file !== null) {
            [$worker, $filename] = explode('/', $file, 2);
            $extension = str_contains($filename, '.') ? '' : '.txt';
            $text = self::readTextFile(dirname(__DIR__, 2) . "/workers/{$worker}/templates/{$filename}{$extension}");
            if ($text !== null) {
                [$before, $source, $after] = PromptWording::templateParts($id, $text);
                $protected = $before . $after;
                $fixed = PromptWording::fixedText($id, $text);
            }
        }
        $placeholders = $meta['placeholders'] ?? [];
        if ($source !== null) {
            preg_match_all(self::PLACEHOLDER, $source, $matches);
            $placeholders = array_values(array_unique($matches[1]));
        }

        return [
            'id' => $id,
            'label' => $meta['label'],
            'feature' => $meta['feature'],
            'part' => 'composition',
            'part_label' => $file === null ? 'Wording' : 'Worker wording',
            'use' => $meta['use'],
            'editable' => self::isEditable($id),
            'wording_mode' => 'replace',
            'owner_edit' => in_array($id, PromptWording::OWNER_IDS, true),
            'available' => $file === null || $source !== null,
            'protected_format' => $protected,
            'fixed_text' => $fixed,
            'source' => $source,
            'placeholders' => $placeholders,
            'digest' => $source === null ? null : hash('sha256', $source),
            'characters' => $source === null ? 0 : mb_strlen($source, 'UTF-8'),
        ] + array_intersect_key($meta, ['owner_url' => true, 'owner_label' => true,
            'setting_key' => true, 'setting_blank' => true, 'setting_variables' => true]);
    }

    /**
     * Describes one plugin prompt fragment: the plugin's text, editable with every fragment value as a placeholder.
     *
     * @param array{plugin_id: string, plugin_name: string, id: string, anchor: string, text: string, kinds?: list<string>} $fragment
     * @return array<string, mixed>
     */
    private static function fragmentEntry(array $fragment): array
    {
        $id = PluginPromptFragments::templateId($fragment['plugin_id'], $fragment['id']);

        return [
            'id' => $id,
            'label' => $fragment['plugin_name'] . ': ' . str_replace('_', ' ', $fragment['id']),
            'feature' => 'plugins',
            'part' => 'system',
            'part_label' => self::PARTS['system'],
            'use' => 'Added by the plugin ' . $fragment['plugin_name'] . ' after the ' . $fragment['anchor']
                . ' section of the prompts of these turn kinds when its conditions match: '
                . implode(', ', $fragment['kinds'] ?? PluginPromptFragments::DEFAULT_KINDS) . '. At most '
                . number_format(PluginPromptFragments::MAX_TURN_CHARACTERS) . ' characters of one plugin\'s text go into a prompt.',
            'editable' => true,
            'wording_mode' => 'replace',
            'available' => true,
            'protected_format' => '',
            'source' => $fragment['text'],
            'placeholders' => PluginPromptFragments::PLACEHOLDERS,
            'digest' => hash('sha256', $fragment['text']),
            'characters' => mb_strlen($fragment['text'], 'UTF-8'),
            'plugin_id' => $fragment['plugin_id'],
        ];
    }

    /**
     * Reads a template file as PromptManager would, without its surrounding whitespace;
     * a missing, oversized or non-UTF-8 file gives null.
     */
    private function readSource(string $id): ?string
    {
        // IDs passed here are fixed class constants, or checked against them by the caller.
        return self::readTextFile("{$this->templateDirectory}/{$id}.txt");
    }

    private static function readTextFile(string $path): ?string
    {
        // Read only bounded UTF-8 text from a shipped file.
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || $size > self::MAX_SOURCE_BYTES) {
            return null;
        }
        $text = file_get_contents($path);
        if ($text === false || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        // PromptManager trims each template after filling it in, so the page shows the same span.
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
