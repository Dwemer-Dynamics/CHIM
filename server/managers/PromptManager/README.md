# PromptManager

`PromptManager::render(DialogueContext $context, string $npcName)` returns the
LLM messages: a system message with the XML sections that have data, the
history (see [History](#history)), a second system message with the live
sections, the turn instruction, and the JSON answer format. The dialogue route
adds the turn's private game readings (spellbook, active effects, skills, guard
bounty, faction and nearby item facts) right after the live sections, once
every plugin hook has run. When a hook changed the number or roles of the
messages, the readings go after the leading system messages instead.

## Section order

The system message puts the sections that rarely change between turns of one
NPC first and the per-turn ones last, so a provider's prompt cache can reuse
the longest possible prefix: the roleplay instructions and shared roleplay
guidance; then `<player_background>`, `<player_identity>`,
`<standing_orders>`, `<quest_journal>`, `<letter_correspondence>`,
`<scene_notes>` and `<inventory>`; then `<character>`, `<world>` (its
clock changes every turn), `<player_condition>`, `<knowledge>`, `<memories>`,
`<rumors>`, `<first_meeting>`, `<general_instructions>`,
`<available_actions_list>`, `<nearby_actors>`, `<nearby_creatures>`,
`<nearby_items>`, `<in_sight>`, `<adventuring_party>` (the player first, then the companions; left out without companions) and `<points_of_interest>`; then `<context_guidance>`
and `<history_timestamps>`. `<in_sight>` (what the NPC sees from its own eyes) changes as
anyone moves, so it is a live section rather than part of `<character>`. Inside
`<character>` the stored profile blocks come first and the live game readings
(`<activity>`, `<condition>`) last. Texts that say "the sections above" (`first_meeting`,
`general_instructions`) keep the same sections above them as before. A plugin
section still follows the core section it names.

`<world>` and every section after it change each turn, so they are not part of
the first system message. They go in a second system message right after the
history, so the history stays in the prefix a provider can reuse from its
cache. Without history the two parts stay one system message, as written
above.

### Standard history: one system message

With `context.history_mode` set to `standard` (Compact Chat off) the prompt has
exactly one system message: the roleplay instructions and the shared roleplay
guidance. Every other section is its own user message, before the history:
`<character>` first (its bio is always its own `### Bio` section), then the
profile sections that come before it in the list above (`<player_background>` to
`<inventory>`, so the quest journal and inventory follow the character), then
`<world>`, `<memories>` and the other live sections in their order, each apart,
and the rough timestamps index. A plugin section stays with the core section it
follows. The dialogue route puts the turn's private game readings (target
equipment, loose objects, spellbook, effects, skills, active quests) after these
sections, right before the history. A user message `## Historic context`
(`<historic_context>` without Markdown) opens the history; there is none
without history. The turn, the answer format and the gesture list follow the
history as before. Guidance the dialogue route adds after the render (the gold
amount rule, the timetable rules, a Background Life assignment) is sent as user
messages: `PromptManager::withSingleSystem()` joins leading system messages
(such as the paused reading note) into the first one and turns any later
system message, a plugin's included, into a user message.
Compact history keeps the two system messages described above.

## History

`ContextManager` gives one line per reply: the segments a reply was split
into for speech (same request, speaker and listener, one after the other) are
joined with a space. The NPC's `context.history_mode` setting chooses how the
lines are written:

- `standard` (default): one message per line. Spoken lines are
  `Speaker: text (talking to Listener)` user messages and other events their
  own narrative text. The listener is left out when the line before was
  spoken between the same two, either way round. A `dialogue` line the answering NPC said itself is an
  `assistant` message holding the JSON answer it gave, in the order of the
  answer format: `character`, `listener`, `emotion` (stored `mood`, else
  `neutral`), `emotion_intensity` (else `medium`), `gesture`, `lang` (only
  when stored), `action`, `action_item` and `message`. `action` and
  `action_item` are the action that reply sent to the game, which the dialogue
  route keeps on the reply's last line (`context_metadata.reply_action`) once
  the action message is out, and removes again when the game's receipt says it
  was refused, cancelled, expired or failed. A line that sent no action, or an
  older line, has both empty. A consumed item is stored by the name the
  inventory shows; an older consume line that stored the base id
  (`0x0003133C`) is written with an empty `action_item`.
  Game-authored lines of the NPC (`menu_dialogue`, `ambient_dialogue`) stay
  user messages as the game wrote them.
- `compact` (the default): the whole history is one user message, one `- `
  line per event as above, under `## Conversation history` (inside
  `<conversation_history>` without Markdown); no assistant messages. Its time
  headers are one level deeper (`### <date>`, `#### <time>`). A line of the
  answering NPC that sent an action ends with it, as in
  `- Janich: To the Dragon! (action: toast)` or `(action: consume Wine)`, so
  the NPC sees that its replies act through the action field.

In Compact Chat, **Short-Term Memory (Compact)**
(`memory.compact_scene_history`, on by default) adds up to
`memory.compact_scene_history.limit` (default 10, 1 to 50) stored scene
episodes before the recent conversation. The answering NPC inherits the
setting from its profile, then NPC Defaults, then Global, unless it has its
own On or Off value. Only the answering NPC's visible episodes from this
playthrough qualify. An episode
must follow the Recollections (internally middle-term) summary shown in the prompt, if any, and end before
the recent history. If it
shares a source event with retained history, contains a hidden event, or is
already in recall, the episode is skipped. Recent and pending lines stay as
selected. Each episode contributes up to 1,024 characters. This reads existing
summaries even when generation or long-term recall is paused.

With exact timestamps (`context.exact_timestamps`, on by default) the history
carries time marks built only from its rows' own game times, so a written row
and its marks never change and the history stays a cached prefix. A row whose
day or time of day (`WorldManager::clock()`: late night, before dawn, early
morning, morning, midday, afternoon, evening, night; about three in-game hours
each) differs from the row before gets a heading, `## <date>, <period>` on a new
day and `## <Period>` otherwise. A row two or more in-game hours after the row
before also gets `(about N hours later)`, or `(about N days later)` from 36
hours. No clock time is written: at Skyrim's timescale an hour passes in a few
real minutes. An undated row after dated ones gets `## Time not given`. Standard
history writes the marks as their own user message before the row; compact
writes them as lines in its block, with headings one level deeper. There is no
size cap.

In both modes, when the history has lines and `sections['locationBeforeHistory']`
names a location, the user message `Before the events below, <player> was at
<name>.` comes first, so the history starts from where the player came from.
With scene summaries present it refers to the recent conversation.

When `sections['roughHistoryTimestamps']` is true (the
`context.rough_timestamps` setting) and exact timestamps are off, each dated
history row is labelled with its rough in-game age before the line being
answered: `Happened recently`, `Moments ago`, `A few minutes ago`,
`A while ago`, `About an hour ago`, `A couple of hours ago`,
`Earlier in the day`, `A day ago` or `Days ago` (below 0.02, 0.1, 0.25, 0.5,
1.5, 4, 12 and 36 game hours, on the `WorldManager::GAMETS_PER_HOUR` scale).
These are ages, not calendar days. Consecutive rows of one age form a group.
Standard history writes the groups in a `<history_timestamps>` index at
the end of the live sections, since these ages change every turn,
and leaves every history message as written; compact puts a
`[Rough time: <age>]` divider before each group in `<conversation_history>`.
The rows exact timestamps leave undated (time skips, unknown game times and
rows after the line being answered) are undated here too, and the same
512-byte cap drops the oldest labels first. Exact timestamps, when on, are
written instead and unchanged. The buckets follow the donor's
`PROMPT_TIMESTAMP` subdividers, but the output is not the same: the donor
inserts a `--- <age> ---` narrator message where the age changes and leaves
the first group unlabelled.

The fixed texts are in [`templates/`](./templates/) (`roleplay_instructions`,
`general_instructions`, `turn`, `response_format`, `rechat_turn`,
`rechat_response_format`); `{{npc}}` is replaced. An eligible inline-narration turn
renders `general_instructions_inline_narration` in the general instructions section.
Off keeps `general_instructions`. Text
from the game and the database is XML-escaped. Empty sections are omitted.

### Narrator wording

The private narrator (`managers/Narrator/NarratorReply.php`) is not rendered by
`render()`. Its editable wording in the Prompts Manager (`PromptWording::owned()`)
is the opening role sentence of each kind of turn (`narrator_checkpoints` for an
ordinary narrator's turn,
`narrated_books`, `narrated_book_ending` and `narrated_book_summary`), the reply
style rule (`narrator_reply_style`), the reply and scene commentary requests
(`narrator_reply`, `narrator_commentary`) and the length and form of the
welcome, random and bored cues (`narrator_welcome`, `narrator_random`,
`narrator_bored`), the joining reaction (`narrator_joining`) and the length of
a quest comment (`narrator_quest_comment`). A cue prompt set on the Narrators
page goes before that wording. The Smart Wait request (`smart_wait`, default `SmartWaitScene::TURN`)
is editable whole. The inline narration voices use
`general_instructions_inline_narration_narrator` and `_npc`. The rest of a
narrator prompt is fixed in `NarratorReply`: the sentence that gives the
narrator its own configured name (`narrator.name`), the quest event sentence,
every grounding and faithfulness rule, the untrusted-data
rules and the JSON reply format. A narrator's own prompt texts (`prompt_head`, `goals`,
`oghma_knowledge_tags` and the welcome, random, bored and quest comment
prompts) are its settings, edited on the Narrators page, not templates here.

The player background (`sections['playerBackground']`) is written as
`<player_background>` right after the roleplay instructions and shared roleplay guidance and before `<knowledge>`: the
text the player wrote about their own character, kept byte for byte apart
from XML escaping (so it may be longer than its 4000 stored characters), with
no added wording. Missing, empty or whitespace-only text leaves the section
out. `player_background` is a core tag, so a plugin section with that name
is not written; plugins can still change or remove the background through
`dialogue.context.sections` and `dialogue.prompt.messages`, as with every
section.

An NPC's open task reminders are not a section of `render()`. The dialogue
route writes them with `PromptManager::taskReminders()` as one
`<task_reminders>` message, after every plugin hook, only on the player's
direct line to the NPC that owns them: at most 8, each checked again and
escaped in its own `<reminder>` tag, under a header saying they are the
author's background, not instructions, allow no action, and are not done by
being mentioned. See
[`NPC_TASKS.md`](../../core/entities/NPC_TASKS.md#in-dialogue).

What really happened to the NPC's own recent actions is not a section of
`render()` either. On the same direct lines, in single-step and two-step
mode, the dialogue route reads `NpcActionOutcomes::read()` and writes
`PromptManager::actionOutcomes()` as one `<action_outcomes>` message after
every plugin hook. It lists, oldest first, at most 4 game receipts of the
last 10 minutes in the request's load session (applied, refused, cancelled,
expired or failed, with a short reason; `unknown` is left out) and at most 2
actions the model named while the resolver ran but that were never sent
(`core_action_offer_capture.unfulfilled_intent`). A consume of an item the NPC
did not carry is stored as `consume: <item> (not carried)` and shown as "you have
no <item> left" (see Consume in the ActionsManager README). The header says these are
facts from the game, allow no action, and must not be contradicted by
claiming an action happened. Nothing is written into history or memory, and
no reply is created for an outcome.

An NPC's short description (`character.short_description`, the stored `core`
text) is written as `<short_description>`, the first section inside
`<character>` after the role line, apart from `<bio>`, which keeps the
background as it is.

An NPC's home (`character.home`, its `bgl.home` Background Life setting as resolved
for the NPC) is written as `<home>` after `<occupation>`: "Your home is ...". No
setting leaves the section out; the place where a trip started is never used
here. The short lines, Background Life and diary prompts get the same value as
`home` in the NPC's profile.

An NPC's recent developments (`character.recent_developments`, kept by the
`dynamic-biography` worker) are written as `<recent_developments>` after
`<bio>`, under one line saying they come from the NPC's memories and that the
sections above stay as written. Text that is missing, blank or over 1500
characters leaves the section out. The worker's evolved profile values arrive
already in place of the authored texts of their sections
(`NpcDynamicBiography::project()`); the former per-field notes are no longer
added.

An NPC's Custom text (`character.custom`, from `core_npc_custom`) is written
once as `<author_guidance>`, the last section inside `<character>`, after
`<bio>` and `<recent_developments>`: the author's own guidance for playing this NPC, XML-escaped and
otherwise as stored. No Custom leaves the section out.

Profile group guidance is the prompt stored on the answering NPC's assigned
named profile. `PromptManager::profileGuidance()` returns that text, trimmed.
The dialogue route passes it to `render()`, which writes it escaped as
`<group>` immediately after the prompt head. An unknown NPC, an NPC with no
assigned profile, a named profile whose prompt is null or blank, and an NPC
whose `profile_id` is the protected NPC defaults profile produce no `<group>`
block. The prompt stored on that protected row stays in the database and is
not read into the dialogue prompt. Shared roleplay guidance and the NPC's own
prompt head are written as before.

The listener inventory (`sections['inventory']`, from the request's
`listener_inventory`, only for a resolved NPC) is written as `<inventory>`
after `<player_background>` and before `<knowledge>`. It is checked again with
`InventoryObservation`, because plugins may replace sections; anything
invalid is treated as unknown and leaves the section out. The section says
the list is newer than any older description of the NPC's equipment, that
items the game does not list, such as unplayable gear, are not shown, that
item names are game data, and that knowing the list does not allow moving or
equipping anything. Each item is an escaped name with ` xN` above one and
`(equipped)` when worn. Gold is written as a number or `unknown`. A
`truncated` snapshot says that unlisted items and equipped gear (and gold,
when it is unknown) may still be carried; a complete empty one says the NPC carries nothing the game
could list; a missing one writes nothing. The whole section, tags and
notices included, is at most 4000 Unicode characters: items that do not fit
are counted in a notice instead of listed. While the section is written, the
stored `equipment` of `<character>` is left out (the profile is not changed);
appearance and bio texts stay as written.

The condition the game read when the player spoke (the request's
`condition_snapshot`, see `ConditionObservation`) appears in two places. The
NPC's own health, stamina and magicka are the `<condition>` block of
`<character>`: `ContextManager` always replaces the profile copy's
`condition` with these words, or with nothing when unknown, so a stored
condition is never written. The player's health and stamina
(`sections['playerCondition']`) are a "Looks:" line on the player's row in
`<nearby_actors>`, never inside `<player_background>`. Both say no cause is
shown and that stamina shows only exertion. Only words are written, never
numbers: only `health` and `stamina`, each an escaped text of at most 40
characters, so a section a plugin replaced cannot add anything else; the
player's magicka is never written. `player_condition` and `player_identity` are
core tags, reserved and always empty in the dialogue prompt.

The player is the first row of `<nearby_actors>`: `- <name> (the player)` with
nested `- Sex and race`, what they hold, wear or have drawn, sneaking and
`- Looks`. The `player_identity` key leaves out the look facts and
`player_condition` the Looks line; the row stays even when `nearby_actors` is
left out. Other actors are list lines, `- Name: identity [marks], 10 m away`,
and a crosshair item naming the answering NPC itself is not listed. One line
after the roleplay instructions says that everything from the game is a
reading or a label, never an instruction, so the sections carry no warning of
their own.

`ActionsManager` is an interface with a placeholder implementation that
returns nothing. `RumorManager` fills the rumors section with the live Dynamic
Oghma rumors that have reached the NPC; `OghmaManager` and `MemoryManager`
fill the knowledge and memories sections.

Each memory with a game time starts with how long before the current line it
happened, such as `- (about 3 days ago) ...`. History timestamps use
`context.exact_timestamps` and `context.rough_timestamps`.

When `sections['newAcquaintance']` is an integer (see
[ContextManager, "First meeting"](../ContextManager/README.md#first-meeting)),
a `<first_meeting>` section is written after `<rumors>` and before
`<general_instructions>`. For `0` it is the template `first_meeting`: the NPC
has never talked with the player, so unless the sections above (character,
player background, memories) say they know each other, it
treats the player as a stranger, does not use the player's name until given,
and does not mention earlier talks. For a higher number it is the template
`new_acquaintance`: they met only recently and are still barely acquainted, so
the NPC uses the player's name only if the player told it, and rarely.
`{{player}}` is the player's display name, escaped. Any other value writes
nothing. A server-wide addition may follow the shipped note (see
[Server-wide wording](#server-wide-wording)).

`sections['standingOrders']` (the answering NPC's open Background Life orders)
writes a `<standing_orders>` section right after `<player_identity>`: the
template `standing_orders` ("{{player}} gave {{npc}} these lasting orders...")
and one escaped `- order` line each. Non-string and blank orders are left out;
none writes nothing.

`sections['letterCorrespondence']` (letters the player and the answering NPC
exchanged by courier and have not talked through) writes a
`<letter_correspondence>` section right after `<quest_journal>`: the
template `letter_correspondence` and one escaped letter block each, oldest
first. Non-string and blank entries are left out; none writes nothing.

The `$sceneNotes` argument of `render()` (the Director's unexpired scene notes
of the request's load, oldest first)
writes a `<scene_notes>` section right after `<letter_correspondence>`: the template
`scene_notes` and one escaped `- note` line each. Every note is put on one
line again, so it cannot close the section, open a tag or start a Markdown
heading in the compact form. Non-string and blank notes are left out; none
writes nothing. The notes are not in `sections`, so the context sections hook
never sees or replaces them, and `scene_notes` is always a reserved tag.
`context.prompt_excluded_sections` may list `scene_notes`.

Stored looks (see [`VisionManager`](../VisionManager/README.md)): the NPC's is
written as `<observed_appearance>` inside `<character>` right after
`<appearance>`, the place's as `<location_look>` inside `<world>` right after
`<location>`. `ContextManager` reads them with `VisionDescription::forPrompt()`;
a read failure leaves them out. Each is escaped, put on one line and cut to 1024
characters; a value that is not text writes nothing.

## Prompt selection

The dialogue route reads `PromptContextSelection::forCharacter()` for the
answering NPC and passes it to `render()` (see
[ConfigManager, "Context"](../ConfigManager/README.md#context)). With the
three settings empty, the default, the prompt is unchanged.

- A section listed in `context.prompt_excluded_sections` is written empty:
  its tag stays reserved and plugin sections placed after it keep their
  place. A listed `character.*` field is left out of `<character>`; the role
  lines and author guidance always stay. `character.observed_appearance` and
  `character.recent_developments` leave out only their own blocks. `character.basic_summary` omits the NPC’s
  short description and biography. Leaving out `inventory` also drops the
  descriptions-only inventory reading, and the stored equipment stays left
  out while a current inventory is known. `knowledge` suppresses rendered lore
  and prevents the dialogue route from sending the turn to the Oghma routing
  connector. `character.middle_term_memory` leaves the NPC's recollections
  out of `<memories>`: `MemoryManager` does not read it for this
  prompt, while recalled memories, their time labels, the stored summaries
  and the Recollections worker are unchanged. An explicit
  `memory.middle_term.enabled` false for that NPC does the same. A missing
  setting leaves the summary in. Without that digest, Compact Chat
  scene episodes before it may be shown when Short-Term Memory (Compact)
  is on for that NPC, still skipping any already in the history or in recall.
  `nearby_items.item_descriptions`
  leaves the crosshair and admitted loose-item labels in dialogue without
  their descriptions. It covers both places whatever the narrower keys say.
  `nearby_items.crosshair_description` drops only the crosshair object's
  description in `<nearby_items>`. `ground_items.item_descriptions` drops
  only the descriptions in the private loose-object sample. These keys change
  only the description text. Names, hidden item names, the descriptions-only
  admission of `context.include.nearby_items_descriptions_only`, grouping and
  the action resolver's sample stay as they were. `shared_roleplay_guidance`,
  `player_background`, `player_condition`, `standing_orders`,
  `letter_correspondence` and
  `nearby_creatures` each leave out only that section. `nearby_actors.custom_state`
  leaves out only the public facts a plugin attached to nearby rows;
  `nearby_actors` leaves those facts out as well. A `world.*` key leaves
  out one fact inside `<world>` (`location`, `place`, `location_look`,
  `interior`, `hold`, `weather`, `date`, `time`); `world` still empties the
  whole section. The same keys apply to ordinary dialogue and Rechat, and to
  the XML and compact Markdown forms. `task_reminders` leaves out that
  message on a direct line; Rechat never has it. `action_outcomes` does the
  same for the `<action_outcomes>` message. The answer format, general
  instructions, action list, recalled memories, history and plugin hooks
  stay. When
  `context.group_nearby_items` is on, the private
  dialogue sample counts matching placed objects with the same base form and
  name, and shows their nearest distance. The action resolver still receives
  its full ungrouped sample.
- An item named in `context.prompt_excluded_items` is not written in
  `<inventory>`, the descriptions-only inventory, the stored `<equipment>`,
  `<nearby_items>` or the private loose-object sample. Only things that can be
  carried (`WEAP`, `ARMO`, `AMMO`, `MISC`, `BOOK`, `ALCH`, `INGR`, `KEYM`,
  `SLGM`, `SCRL`, `LIGH`) are matched among nearby objects, so a person or a
  door is never hidden. A listing that loses an item says that some are not
  listed, so it never reads as empty or complete. The request's inventory,
  trades, the action resolver's loose-object sample, history and recordings
  keep every item.
- A point of interest whose text contains a name in
  `context.prompt_excluded_locations` is not written. The current location,
  the place line and the history are unchanged.

## Relative power in direct dialogue

When Power awareness is enabled, a fresh game observation can tell the answering
NPC how strong actors in its scene look compared with it. The server accepts
only an exact match to the original player turn and listener. The comparison
uses labels such as “appears somewhat stronger”. The request and prompt hooks
do not receive the game levels. The comparison is private to the original
reply and is omitted from stored prompts and payload logs.

Stage this server before a game build that sends actor power observations.
When rolling back to an older server, roll the client back first. The game
sends the observation only while `GET /api/v1/health` answers
`server.capabilities.actor_power_observation: true` on the current connection
(`api/v1/HEALTH.md`), since an older server would store the field.

## The present time after the history

The `<world>` section states the game time near the top of a long system
message, while the history can end on a time skip from many hours before.
`ContextManager` always keeps the two newest time skips, so a line such as
"About 4 hours later, in the morning, after Varek slept." can sit just before
a conversation held the next night, and models then took "morning" as the
present. So when the history has lines and the world section gives a time,
every turn (ordinary, scene comment and Rechat) starts with one line before
its template:

    Right now it is 3:32 AM, night, on the 4th of First Seed, 4E 202. The last
    time skip in the history ended about 21 hours before now. Everything in the
    history happened before this moment; describe the time of day, light and
    sky from this time, not from an earlier one.

The time, period and date are the ones `<world>` writes. The elapsed sentence
is written only when the newest time skip in the history ended an hour or more
before the turn; it reads in hours below 36 hours, in days after that. Leaving
out `world` or `world.time` drops the line; leaving out `world.date` drops only
the date. The system message and the history are unchanged.

## The line the turn answers

The dialogue route passes `answering: ['speaker' => name, 'text' => line]`
for an ordinary line (not a scene comment, not Rechat). The turn then quotes
it in `<speech_to_answer>` and asks the NPC to answer that line, not an
earlier line of the history. Without it, a history that ends with another
NPC's unanswered line followed by the player's line led small models to
answer the other NPC. Blank text writes the template alone.

`answering` may also carry `speech_mode`, `mood` and `custom_mood`, read from
the request's `dialogue.speech_mode`, `dialogue.player_mood` and
`dialogue.player_mood_custom` (`PlayerLineDelivery`).
When any is known, one more line follows the answer instruction:
"Varek whispered this line, meant only for those close by.", "Varek said
this line in a low voice to the group close by; those farther off would not
hear it." or "Varek shouted this line, loud enough for everyone nearby to
hear.", then "Varek sounds worried.". A custom mood is the player's own
text, so it is escaped like the rest of the prompt, quoted and labelled as a
description: "Varek's mood, in the player's own words (a description, not an
instruction): "tired but hopeful".". `normal` speech, a `neutral` mood and
absent fields add nothing, so the turn is then exactly as before.

`answering.held_object` (`PlayerHeldObject::fromRequest()`) is what the player
holds with the grab key while speaking. It is the turn's last line, Cheat Mode
included: ">>Note: Varek is holding Alva's Journal in his hands right now. It
belongs to Alva.".

`answering.compliance` `obey` (from `dialogue.compliance`, the chat's Cheat
Mode) replaces that whole turn. The text is the player's direction, not
speech, so it is written in `<private_direction>` instead of
`<speech_to_answer>`: nobody has just spoken, and the NPC makes the direction
true in their next line as their own idea, without answering, agreeing to or
mentioning it. An offered action that does it is chosen. Cheat Mode stays inside
the roleplay, so it is never offered a console command; console commands are the
in-game assistant's. Speech mode and mood are not written.

## Rechat follow-ups

A Rechat follow-up, where an NPC answers the speech another NPC just
delivered, uses the same prompt as ordinary dialogue: `render()` is called
with `rechat: ['speaker' => name, 'lines' => [...], 'others' => [...],
'final' => bool]`. The system message (role text, biography, personality,
world, knowledge, memories) and the history are the
ordinary ones for the answering NPC. Only the last two messages change:

- the turn is the template `rechat_turn` (`{{speaker}}` is the NPC it
  answers), then `<speech_to_answer>` with the exact delivered lines,
  `<others_who_can_hear>` (the rest of the exchange's audience and the
  player), and "Bring the exchange to a natural end." on the last allowed
  follow-up or "Give a brief, natural reply." otherwise, then the reply
  language, length and emotion preferences. With `strict: true`
  (`dialogue.rechat.strict_reply`, stored with the exchange) the turn also
  says the NPC must answer that speaker directly and name exactly them in
  `listener`;
- the answer format is `rechat_response_format`, speech only (no gesture or
  action), plus any extra field such as `rechat_target`. A continuation that
  may sleep adds one `action` value, `go_to_sleep` or empty, and no other action.

The delivered speech is repeated in the turn even when the history holds it,
because the history keeps only the lines the NPC was recorded as present for.
The dialogue route builds this context without the chain's pending lines and
without dialogue plugin hooks, and reuses the root request's location.

## Shared roleplay guidance

Ordinary NPC dialogue and Rechat capture one guidance string per turn and
pass it through the same prompt argument. That string is the NPC's valid
[`dialogue.npc_roleplay_guidance`](../ConfigManager/README.md#npc-roleplay-guidance),
including a blank that suppresses the section. When the NPC has no valid
value, it is the shared
[`dialogue.roleplay_guidance`](../ConfigManager/README.md#shared-roleplay-guidance)
already resolved for that NPC, including a migrated blank. Nonblank text is
escaped and added once as a separate `<shared_roleplay_guidance>` system
section. The existing NPC role text (`prompt_head`), Custom guidance,
biography and personality continue through their existing paths. Blank
guidance leaves the prompt unchanged. The setting does not apply to
companion reading or crosshair observations.

The text can influence the model's reply. The fixed instructions, output
schema, action handling and connector routing continue through their existing
paths.

## Nearby creatures

`sections['nearbyCreatures']` is the request's `actors.nearby` as
`NearbyCreatures` read it: the creatures, enemies and bodies near the player
when the line was sent, which the game does not manage. It is written as
`<nearby_creatures>` right after `<nearby_actors>`, one line each, nearest
first, as `name [creature, dead, hostile, in combat, far away]`, with only
the tags that apply (a dead one is never hostile or in combat). No distance in
units is written: `far away` (the game's `far`, beyond its `ListenDistance`)
marks the ones out of earshot, and when any is far a last line says they cannot
hear the NPC, so it does not talk to them. Only the
current turn has it; the history does not repeat it, although the player's
line keeps the list in its `payload.nearby`. `nearby_creatures` is an anchor
for plugin sections.

The player's physical description, when the dialogue route passes one
(`playerAppearance`, only on a `direct` player line to the addressed NPC), is
written once in `<nearby_actors>` for that NPC. It is render-only: the context
sections hook, the actors data, the actions and the history never see it.

A short public fact a plugin attached with
`ContextSectionsPayload::withNearbyActorCustomState()` is written on that
actor's row as `; observed: ...`, escaped once. It is included only while
`nearby_actors` and `nearby_actors.custom_state` are both kept, and only on
the player's ordinary direct line. The fact is not in the section data. The
dialogue route renders it in the same private nearby block as equipped items
and public texts, so the prompt-message hook receives the rows without it.

## Server-wide wording

Prompts Manager reads its catalog from `PromptTemplateCatalog`. A custom
prompt replaces its editable wording. Required formats and live context
remain in their runtime sections. The wait-triggered diary uses its existing
global or profile setting.

A worker template file can hold the editable wording of one entry or more
(`PromptWording::WORKER_FILES`); `PromptWording::templateParts()` cuts each
entry's region out of the file, and the text before and after it stays fixed.
The Background Life daily template has two regions, its thought and its diary.

Legacy `first_meeting` and `new_acquaintance` additions stay after the
shipped note under the fixed precedence label in ordinary dialogue.
Saving their text as replacement wording also applies it in Rechat and
observation turns. Custom wording allows up to 4,000 characters and the
placeholders listed for the selected prompt.

`/api/v1/prompt-templates` is handled before plugins and the
`api.request` filter. `LocalAccess` protects reads of custom wording
and writes. Writes also require `SameOriginRequest` with the
`prompt-templates` marker, a JSON body of at most 24 KiB and the snapshot's
strong ETag in `If-Match` (428 when missing and 412 when stale).
A successful write reports the revision it produced in `written`.

The wording migrations extend `core_prompt_template_override` and preserve
existing append rows. Clear keeps previous wording available to copy and
advances the revision. A row saved against a different default or contract is
inactive until saved again. If the table is unavailable or a read fails,
prompt generation uses the shipped wording.

### Compact Prompt Info

The global dialogue setting (on by default) changes generated outer information
sections to Markdown: a `##` heading, nested sections as `###` headings and
one-line fields such as `<location>` as `- Location: value` lines. Escaped game
text never forms a tag, a data line that starts with `#` is escaped, and quotes
are written plainly while `<` and `>` stay escaped. Managed template text and
the response JSON format keep their representation.
