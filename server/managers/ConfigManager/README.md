# ConfigManager

`ConfigManager` owns persisted settings that alter application behaviour.
Every setting is declared once in the manager's registry (`SETTINGS`), with
its type, accepted range, default, scopes and a short description. Global
values are stored in `core_config_setting` as JSON values and validated
against that registry.

## Keys and groups

Keys are dotted and lowercase. The first part is the setting's group:

| Group | Settings |
| --- | --- |
| `player` | `player.tts`, `player.tts_connector_id`, `player.voice_id`, `player.tts_filter_preset` |
| `director` | `llm.director_connector_id` is global. Director Mode is always on. It uses Standard when unassigned in Single Model Mode. The retired `director.enabled` switch is no longer defined. `director.auto.enabled` (off by default), `director.auto.chance`, `director.auto.min_gap_seconds`, `director.auto.max_per_hour`, `director.auto.max_judgements_per_hour` and `director.auto.quiet_seconds` set the automatic director. |
| `dialogue` | `dialogue.reply_language`, `dialogue.reply_word_target`, `dialogue.emotions`, `dialogue.rechat.*` |
| `context` | `context.max_events`, `context.max_tokens`, `context.history_mode`, `context.include.*` |
| `memory` | `memory.compact_scene_history`, `memory.compact_scene_history.limit`, `memory.gap_memories.limit`, `memory.summary.enabled`, `memory.middle_term.*`, `memory.recall.enabled`, `memory.recall.limit` |
| `minime` | `minime.enabled`, `minime.url` |
| `llm.single_model_mode` | Global, off by default. Settings → Models saves the switch without editing connectors. Unassigned text roles can use Standard after existing fallbacks. Explicit Off choices stay off. Player voice uses the original line when rewriting would hold the dialogue model. Requests sharing an endpoint and model run one at a time. Combat, player turns and ongoing conversations take priority in that order. Named vision requests share the same queue. Greetings, automatic narration and background pictures can skip a busy model or yield mid-request. Repeatable workers yield and retry. Combat and player requests can interrupt automatic diaries. A sent diary is never repeated. NPC script calls and quest checks wait behind conversations. Other models stay independent. |
| `quickstart` | `quickstart.prompt_size` (global only): the prompt size Quickstart last applied, `recommended` (default), `reduced`, `simple` or `custom`. A label only; see [Quickstart](../../api/v1/editing/README.md#quickstart). |
| `stt` | `stt.connector_id` |
| `tts` | `tts.pronunciation.rules`, `tts.pronunciation.defaults` |
| `decisions` | `decisions.enabled`, `decisions.confidence_floor`. The time limit is fixed at 1500 ms. |
| `bgl` | `bgl.enabled`, `bgl.schedule`, `bgl.control`, `bgl.relation`, `bgl.letters`, `bgl.llm_enabled`, `bgl.llm_connector_id`, `bgl.courier.*`, `bgl.track.*`, `bgl.standard.period_hours`, `bgl.budget.calls_per_hour`, `bgl.economy`, `bgl.job`, `bgl.trade.*`, `bgl.anomaly.gold_delta` |
| `quest` | `quest.engine.enabled`, `quest.engine.connector_id`, `quest.dialogue_intent.enabled`, `quest.ai_progression.enabled`, `quest.player_only_advancement`, `quest.vanilla.enabled`, `quest.vanilla.shadow`, `quest.npc_comments.chance`, `quest.npc_comments.cooldown_minutes` |
| `location` | `location.vicinity`, `location.near_radius`, `location.around_radius` |
| `sentiments` | `sentiments.enabled` (every scope, on), `sentiments.connector_id` (global decision connector), the sentiment numbers `reaction_strength`, `min_reaction`, `fade_days`, `prompt_min_feeling`, `prompt_feelings` (every scope) and the worker's `evaluations_per_pass`, `requests_per_hour`, `backfill`, `backfill_days` (global); see [SentimentManager](../SentimentManager/README.md) |
| `interact` | `interact.freetext`, `interact.max_range`, `interact.max_steps`, `interact.npc_reaction`, `interact.rate_per_minute` (all global) |

The old UPPER_SNAKE names (`CONTEXT_MAX_EVENTS` and so on) are still
accepted by `get()`, `set()` and the edit API, and mean the same setting.

In PHP, use the constants: `ConfigManager::CONTEXT_MAX_EVENTS` is
`'context.max_events'`.

## Scopes and resolution order

A setting lists the levels where it may be set:

- `global`: every setting; `core_config_setting`, or the default.
- `profile`: the `settings` object of a profile's metadata.
- `npc`: the `settings` object of an NPC's metadata.

The value that applies to an NPC is the first valid one of:

1. the NPC's own value (`npc` scope);
2. its assigned profile's value (`profile` scope), if present;
3. the hidden Global profile's value (the NPC defaults row), for a setting
   with `profile` scope;
4. the stored global value;
5. the default.

### Follower profile

The Global setting `profiles.follower_profile_id` (`ConfigManager::FOLLOWER_PROFILE_ID`,
none by default) names one named profile. While an NPC is in the player's party, that
profile takes the place of its own profile at level 2 above. The NPC's own value
still wins, and NPC defaults and Global follow as usual. When the NPC leaves the party
it reads its own profile again. Nothing is written: the switch happens when settings
are read, so no NPC row, snapshot or history changes.

- The party is the one the newest game event of the active playthrough carries
  (types `ambient_dialogue`, `menu_dialogue`, `location`, `npc.action`, `player.action`
  and `time.skip`, as the plugin API's `party()` reads it). The server stores no other
  follower state. That event must have been recorded in the last hour (real time), so a
  party seen before the game was closed stops counting after an hour.
- The plugin decides who is in that party (`PlayerFollowers::isFollower()`): an NPC the
  game flags as the player's teammate (vanilla followers, quest companions and follower
  frameworks that set the flag), or one in `CurrentFollowerFaction` with a rank of 0 or
  more. Summoned creatures, reanimated thralls and other commanded actors are left out.
  A follower that is not loaded, such as one told to wait at home, is still listed: the
  plugin remembers up to 16 followers until one is seen and is no longer a follower,
  another save is loaded, or, when the game no longer holds it in memory, 3 game days
  pass without seeing it.
- When the followers change (a recruit or a dismissal), the plugin sends one
  `player.action` with `action` `party_changed` within a few seconds, naming who joined
  and who left. Like any event it carries the party, so the follower profile switches at
  once and the hour above starts again. In the first seconds after a load the plugin
  sends none, because the load's own events carry its party.
- A `ConfigManager` instance reads the party once per NPC with the rest of that NPC's
  levels (`ownerOf()`); the live readers (`valuesForCharacterNow()`,
  `effectiveValuesForCharacter()`, `rechatActionsEnabled()` and the live Prompt sections
  checks) read it again each call.
- It applies to every setting the resolver reads for an NPC, including Private NPC
  thoughts and Include Latest Diary Entry (the follower profile's own value counts as
  the named profile's).
- `explain()` reports `source` `follower_profile` with that profile's ID.
- Writing it accepts only the ID of an existing named profile; the NPC defaults row and
  unknown IDs are refused. A follower profile deleted later is simply not used.
- SQL readers that resolve profiles themselves do not see it and keep using the NPC's
  assigned profile: Recollections (middle-term memory) eligibility and capture
  (`MemoryDAO`, `NpcDAO`), Dynamic profile fields and switches
  (`NpcDynamicBiographyDAO`), and the profile's connector columns (Diary Connector in
  `RequestedDiaryDAO` and `PlayerDiaryDAO`, TTS, ITT and the dialogue model), which are
  profile columns rather than settings.

An override that is not valid for the setting is skipped, so the next level
decides. The resolver still accepts legacy boolean strings such as `"1"`, `"on"`,
and `"off"`. New writes use JSON booleans.

### Starter profiles

**Starter profiles** on the Profiles page creates ready-made named profiles on
request; nothing is created on install and no migration adds them. One starter
ships: **Companion**. It stores only the settings whose value differs from the
built-in default, so every other setting still follows NPC defaults and Global:

| Key | Companion | Default |
|---|---|---|
| `context.max_events` | 120 | 80 |
| `memory.gap_memories.limit` | 3 | 2 |
| `dialogue.companion_comments.chance` | 20 | 10 |
| `dialogue.interjections.chance` | 15 | 10 |
| `quest.npc_comments.chance` | 25 | 10 |
| `dialogue.event_comments.chance` | 60 | 50 |
| `dialogue.auto_greeting.enabled` | true | false |
| `dialogue.rechat.allow_actions` | true | false |
| `bgl.relation` | companion | detached |
| `dialogue.private_thoughts.enabled` | true | false |
| `diary.auto.nearby` | false | true |

Auto Diary (`diary.auto.enabled`) stays off because off is its default, so it is
not stored; `diary.auto.nearby` off means that if the user turns Auto Diary on,
only waits in the party write. Private thoughts add no model call. A starter sets
no prompt, connector, slot, Diary Connector, dynamic profile or Background Life
control. Its rule "Possible followers" (`Skyrim.esm|0005C84D`, priority 100)
assigns it at registration, so the assigned-profile readers listed above see it
too, and Create sets the follower profile to it only when that is empty. The
hidden Global profile stays the fallback; no starter is a default. Each starter
carries `metadata.starter = {key, version}`; the routes and statuses are in
`api/v1/editing/README.md`, "Starter profiles". Quickstart's prompt-size check
reports Companion's history overrides as a profile override, as for any profile.

### Hidden Global profile

The release schema reserves ID 1 for Global (`ConfigManager::GLOBAL_PROFILE_ID`).
Unassigned NPCs inherit directly from Global.

The NPC defaults profile is one protected `core_profiles` row with the
immutable role `npc_defaults` (`ConfigManager::NPC_DEFAULTS_ROLE`, column
`settings_role`). Its
`settings` object is read per key, like any profile's: a key it leaves open,
or holds an invalid value for, falls through to Global. It is not a named or
assignable profile: profile lists, `Profile::findById()`, new NPCs, narrators
and assignment rules never use it, its role and ID cannot change and it cannot
be deleted. PHP runtime code reads it only through `Profile::findNpcDefaults()`; the
generic editor still opens it by ID, for its settings and prompt. The
Recollections (internally middle-term) SQL (`MemoryDAO::npcDefaultsOverride()`) reads it at the same
level; the worker's capture and publication compare its value only when
neither the NPC nor the profile holds a valid override, so editing it does not
cancel work an explicit override decides.

Its `prompt` column remains stored text, edited on its own (a profile `PATCH`
of exactly `prompt` and `expected_prompt`), not a setting. Dialogue prompt
construction does not read it. An NPC's `<group>` guidance is the prompt of
its assigned named profile. No assigned profile, a null or blank named prompt,
and a direct assignment of this protected profile ID leave that block out.
The stored text stays on the row. Profile and NPC settings on this row are
still read as above.

The Settings UI is Global first: it has no NPC Defaults page. A value this
record still stores is shown as a **kept NPC exception** under the Global row
it overrides, where it can be removed (Use Global) or moved to Global (Copy to
Global). The resolver still reads this record for kept settings (see
`ui/README.md`).

`dialogue.rechat.follow_up_limit`, `dialogue.rechat.follow_up_chance`,
`dialogue.bored_event.chance` and `biography.dynamic.fields` have the scopes
`global` and `profile`. Without a stored Global value they resolve as when they
were profile only. `biography.dynamic.fields` reads Global last in
`NpcDynamicBiography::resolveFields()`, in the prompt and in the worker's
captured state (`NpcDynamicBiographyDAO`), and then falls back to its default,
`personality`, `occupation`, `speechstyle` and `goals` (`core` and `appearance`
must be picked). Its write check refuses the retired `skills`; a stored list
that still holds it drops it when read. The dynamic profile also has the
Global-only `biography.dynamic.min_events` (30), `min_update_events` (5,
the fewest new events for any update but Force update; 0 turns it off), `max_events` (60),
`max_event_tokens` (4000) and `min_interval_hours` (24, game hours);
`biography.dynamic.min_memories` is retired and ignored when stored.
`biography.dynamic.enabled` is off by default. A saved Global value takes
precedence on upgrade. Biography autofill stays on by default.
`biography.dynamic.npc_default` (bool, Global and profile scopes, off by
default) gives a dynamic profile to NPCs whose own `core_npc.dynamic_profile`
is NULL ("Inherit"); an NPC set to 1 or 0 keeps its own choice. It resolves
profile, NPC defaults, Global, default like other profile settings, and
`NpcDynamicBiographyDAO` repeats that resolution in SQL with
`SettingOverrideSql` for the worker. `diary.latest_context.enabled`
stays profile only. `dialogue.private_thoughts.enabled` is global, profile and
NPC, and only an exact JSON boolean counts: the NPC, then the named profile
assigned to that NPC, then Global, then off. NPC Defaults, the fallback
profile and compatibility do not turn it on. The settings projection still
leaves that key out.

Example metadata of a profile, or of one NPC, that keeps book
reads out of its context and turns recollections on:

```json
{"settings": {"context.include.book_read": false, "memory.middle_term.enabled": true}}
```

Methods:

- `get($key)` returns the global value.
- `getForCharacter($key, $characterId)` returns the value that applies to an NPC.
- `getForProfile($key, $profileMetadata)` returns the value with a profile but no NPC.
- `isOn($key, $characterId = null)` tells whether a boolean is on for an NPC, or globally.
- `explain($key, $characterId = null)` returns the value and where it came
  from: `{"key", "value", "source": "npc" | "profile" | "npc_defaults" | "global" | "default", "profile_id"}`,
  with `npc_defaults_profile_id` when the NPC defaults profile decides.
- `definitions()` lists each setting's `key`, `group`, `type`, `default`,
  `scopes`, `description` and `json_schema`.

## Current settings

`oghma.enabled` and `oghma.max_articles` support global, profile and NPC scopes.
They default to on and 3. The article limit accepts integers from 1 to 5.
While Oghma is on, the current location is always considered, and every topic
the player's line names is considered, under the same visibility, conditions
and caps. See
[Oghma retrieval settings](../OghmaManager/README.md#retrieval-settings).

`oghma.routing_connector_id` (decision connector ID, default empty) is
global only. Empty inherits Decisions. Zero keeps built-in matching only.
Built-in matching runs first. A usable connector is asked only for an eligible
explicit lore question that names no known topic, and only among a shortlist
of topics that share a content word with the line, for a fixed 2500 ms. A
failure, an empty shortlist or a saved chat ID keeps native matching and does
not rewrite the stored ID. The connector ID is a checked connector reference,
so it is left out of global presets and remapped on settings import. See
[Lore question routing](../OghmaManager/README.md#lore-question-routing).

`oghma.implicit_location`, `oghma.topic_count`, `oghma.multilingual_routing`,
`oghma.extractor_fallback` and `oghma.extractor_timeout_ms` are retired. They
are not definitions, connector settings or readable values. Rows and old
global, profile or NPC values that name them exactly stay stored and are
skipped. A fresh write that names one is refused. Retrieval does not read them.

`oghma.force_location` and `oghma.force_race` (booleans, default `false`)
support global, profile and NPC scopes
([Forced admissions](../OghmaManager/README.md#forced-admissions)).

`oghma.updates.enabled` (boolean, default `true`) and `oghma.updates.shadow`
(boolean, default `false`) are global only
([Dynamic Oghma](../OghmaManager/README.md#dynamic-oghma)). Enabled, the game
reports only the quest stages the bundled rules name, and each reached one
appends to existing articles for that playthrough. Off, the watch the game
reads is empty and nothing is reported or merged. Shadow records milestones
and appends but keeps them out of prompts. A value someone saved is kept.

### Player

`player.tts` is a boolean and defaults to `false`. It controls only the
player's voice, never the subtitle: `POST /api/v1/dialogue/request` always
queues the player's line as a `dialogue.result` so the DLL shows it, and adds
synthesized audio when `player.tts` is enabled. `POST /api/v1/user/input`
queues the line only when `player.tts` is enabled. The NPC/LLM response
remains a separate queued result.

`player.tts_connector_id` is a global integer setting. Set it to the ID of
an existing TTS connector. It defaults to `4` for the player's own lines.
That default is not an NPC voice route. An unavailable or invalid connector produces no
player audio. Dialogue still delivers the player's text and handles the
NPC reply separately. Standalone input cancels its failed audio item.

`player.voice_id` is a string. A nonempty value selects the voice on both
routes. Values are trimmed, keep their case, and may be up to 128 characters.
With the default `''`, dialogue checks for a stored speaker voice and
standalone input checks its request voice. If neither route has a voice
from its respective fallback, it uses the selected connector's default voice.

`player.tts_filter_preset` is a global-only string, shown as **Voice Filter**
under Settings > Player > Global voice defaults. It accepts one of the
selectable `VoiceFilterCatalog` IDs (`none`, labelled "None (default)", is
Off and the default); any other value is rejected and the saved choice is
kept. Once
synthesis completes on either player route (`POST /api/v1/dialogue/request`
and `POST /api/v1/user/input`), the filtered copy is delivered under its own
key, path and size; the voice, provider request and subtitle are unchanged.
`none` or an unknown stored value delivers the dry audio without logging.
If the setting cannot be read or the filter fails, the error is logged and
the dry audio is delivered; a failed synthesis still fails as before. It does not affect
NPC, Narrator or book reading voices, and is not a per-playthrough setting.

Saved `player.elevenlabs.*` values are retained for compatibility. No supported speech driver uses them.

### Dialogue

Set **Reply language** and **Reply word target** in global, profile, or NPC
settings. An NPC inherits from its assigned profile and then Global.

- `dialogue.reply_language` accepts `auto` (Automatic), `en` (English),
  `de` (German), `es` (Spanish), `fr` (French), `ja` (Japanese), `it`
  (Italian), `pt` (Portuguese), `pl` (Polish), `ru` (Russian), `zh` (Chinese,
  Mandarin) or `ko` (Korean). The default is `auto`. Automatic can override an
  inherited language.
- `dialogue.reply_language_from_voice` defaults to Off. Turn it on to
  use the selected voice connector’s configured language when Reply language
  is Automatic. An explicit Reply language takes precedence. If the connector
  has no supported language configured, the model chooses as usual. Regional
  voice codes map to these: XTTS `zh-cn` to `zh`, OmniVoice `pt-br` to `pt`,
  and Inworld's regional codes (such as `it-IT`, `pt-BR` or `ko-KR`) to their
  base code.
- `dialogue.reply_word_target` is no longer read: replies have no extra word target. It stays defined (0 to 200) so a stored value is still readable, and Settings shows no row for it.
  Set an explicit 0 to turn off an inherited target.

These settings guide ordinary NPC replies and automatic Rechat. Voice-based
language also applies to companion and quest comments, combat barks, and
greetings. Each turn uses the responding NPC's settings. The model can vary the length, and the
target leaves the provider's output limits in place. The NPC keeps its
selected model and voice. Language selection guides the spoken text.
Pronunciation and language support still depend on the selected voice and
provider. Scene observations use their usual prompt. Book passages and
comments use the voice connector's language behavior when a reply language
is selected.

**Action resolution** has no setting any more. `dialogue.action_resolution`
is retired: a stored `single` or `two_step` row, at any scope or in a preset,
stays in the table and is ignored. Every direct player line from a game that
sends `dialogue_actions: 1` lets the reply name its intent in free text, and a
short second call resolves it (see
[Two-step actions](../ActionsManager/README.md#two-step-actions)). An older
game keeps the single-call path.

**Clean up NPC emotes** (`dialogue.inline_narration.strip_npc_marks`) is Global only
and on by default.

**Private thoughts** (`dialogue.private_thoughts.enabled`, default off) may be
set in Global, on a named profile, or on an NPC. The value that applies is
the first exact JSON `true` or `false`: the NPC's own, then the named profile
assigned to that NPC, then Global. A word, a number or another spelling of
the key does not count. An unknown
NPC stays off. `GET /api/v1/config` includes the global value, and `set()`
accepts only a boolean. The settings projection does not compare, pin or copy
this key. `PrivateThoughts::ownerName()` uses the same resolution and returns
no name when the read fails.

Spoken lines are cut at ReplyChunker's built-in lengths (30, 120, 200 and 30
characters). Stored `dialogue.lines.first_min_characters`,
`dialogue.lines.later_min_characters`, `dialogue.lines.max_characters` and
`dialogue.lines.min_cut_characters` rows are ignored and are not settings.
See [Long replies](../ListenerManager/README.md#long-replies).

**Markdown prompt headings** (`dialogue.compact_prompt_info`, global, on) writes
generated outer dialogue information sections as Markdown: headings, with
one-line fields as list lines. Managed templates and individual standard
history messages keep their format. Off writes the XML-style tags.

**Reply emotions** (`dialogue.emotions`, global, profile or NPC) is a JSON
list of up to 32 unique lowercase words (letters, `-` and `_`, up to 32
characters each), `[]` by default. A nonempty list adds "For emotion, use
exactly one of these words: ..." to the reply preferences of ordinary NPC
replies and Rechat follow-ups, for the responding NPC. `[]` at a level clears
an inherited list; an absent value inherits. Only the prompt changes: the
answer's `emotion` is parsed, stored and sent to the game as before, and is
not checked against the list. Scene observations, book summaries and
post-combat comments keep their prompts.

**Rechat** applies to an exchange the game opened with `rechat_mode`. The
player enables Rechat in `chim.ini`. The MCM Dialogue page shows the game
mode and edits the game's maximum follow-ups (`rechat_max_turns`). These
values are read once, when the root line is admitted, and stored with it.
Follow-ups use the stored values. None of them changes the first reply.

The two old Rechat decision settings (`ConfigManager::OLD_DECISION_SETTING_KEYS`) and
`dialogue.rechat.end_conversation_cooldown` are retired. They are not
definitions, connector settings or readable values. Rows and old global or
profile presets that name them exactly stay stored and are skipped. A fresh
preset write that names one is refused. Rechat order, strict replies and
in-game authority are unchanged.

- Settings → Global → Conversations controls NPC turns and nearby groups.
  Mode, follow-up limit and chance rows remain stored for rollback.
  See [Conversations](../../../client/docs/design/multi-conversation.md).
- `conversations.interrupt` and `conversations.overlap_enabled` (global, on by
  default) let the decision model time a follow-up reply. Interrupt cuts the
  line before it off, for danger or words a listener cannot let pass, such as
  an objection, a correction or a lie called out. Overlap starts a quick
  reaction over the last words, such as a laugh or eager agreement. Off, the
  decision model is not offered that timing and the reply waits. With both
  off, no timing question is asked. `conversations.overlap` (chance) and
  `conversations.overlap_ms` still shape overlaps in the game.
- `dialogue.rechat.strict_reply` (global, off by default) stores
  `rechat_strict: true` with the root line. Each follow-up is then asked to
  answer the NPC it answers directly, and all its lines and its Rechat
  address go to that NPC whatever listener the model names. An invited next
  speaker is still kept. Off, nothing is stored and routing is unchanged.
- `dialogue.rechat.allow_actions` is profile-only and off by default. It
  allows Go To Sleep and Toast when the game offers the corresponding action
  for the current responder. Chim reads the setting again before publishing
  either action. HerikaServer's seeded Default Profile enabled its broader
  action list. The Chim setting starts off and the follow-up budget uses the
  NPC that answered the player. HerikaServer used the first follow-up
  responder and also read arbitrary NPC metadata overrides.

### Companion reading

Set **Companion reading comments** (`book.comments_enabled`, on by default)
and **Passages before a comment** (`book.passages_before_comment`, 1 to 10,
default 3) in the book group of global, profile or NPC settings. The reader
picks up the effective values when starting or explicitly resuming a book.
See [Companion reading](../BookManager/README.md#companion-reading).

### Context

**History event limit** (`context.max_events`) accepts 1 to 200 and defaults
to 80. **Approximate history token budget** (`context.max_tokens`) accepts 1
to 100000 and defaults to 10000. It counts an event's text, not its stored payload. Set either in the context group of global,
profile, or NPC settings. An NPC inherits from its assigned profile and then Global. Scene
prompts use global values.

The event limit counts past events in ordinary dialogue. Pending lines in the
current chain count toward the token budget and are kept even if they exceed it. Selecting
a different history window can move the memory recall cutoff. Automatic
Rechat and book comments keep their own prompt paths. The segments of one
NPC reply count as one event, and the three newest location changes are
always kept outside the limit (they still count toward the token budget).

**History mode** (`context.history_mode`, every scope) is `compact`
(default) or `standard`. Compact writes the whole history as one user message,
`## Conversation history` with one `- ` line per event and the NPC's own lines
as plain text. Standard writes one message per history line, with the
answering NPC's own replies as assistant messages holding the JSON answer it
gave. See [PromptManager](../PromptManager/README.md#history).

**Short-Term Memory (Compact)** (`memory.compact_scene_history`,
boolean, every scope, default `true`) adds recent scene summaries before the
Compact history. **`memory.compact_scene_history.limit`** (integer 1 to 50,
every scope, default `10`) caps how many; 10 was the fixed cap before the
setting existed.

**Memories between recollections and history** (`memory.gap_memories.limit`,
integer 0 to 10, every scope, default `2`) is the standard-history
counterpart: the newest memories between the Recollections summary and the
first history line, added to the memories section right after the summary.
0 adds none. See [MemoryManager](../MemoryManager/README.md#the-memories-section).

**Exact timestamps** (`context.exact_timestamps`, boolean, every scope,
default `true`) adds Markdown date and time headers to the conversation
history, built only from each row's stored game time so the history stays a
stable cached prefix. See [PromptManager](../PromptManager/README.md#history).

**Rough timestamps** (`context.rough_timestamps`, boolean, every scope,
default `false`) labels the history with rough in-game "how long ago" ages,
read for the answering NPC (the global value for a scene). It is not used
while `context.exact_timestamps` applies; off, the prompt is unchanged. The
Settings page shows it under Context & Knowledge, "History and event context".
See [PromptManager](../PromptManager/README.md#history).

The `context.include.*` switches decide whether an event type reaches the
dialogue context. They are booleans, default `true`, with every scope. When
one is off the events stay stored but are left out: of a scene's context by
the global value, of an NPC's by the value that applies to it.

| Key | Event type |
| --- | --- |
| `context.include.ambient_dialogue` | `ambient_dialogue` |
| `context.include.book_read` | `book.read` |
| `context.include.npc_action` | `npc.action` |
| `context.include.player_action` | `player.action` |
| `context.include.location` | `location` |
| `context.include.time_skip` | `time.skip` |
| `context.include.bgl_thought` | `bgl.thought` (only ever in its own NPC's context) |
| `context.include.bgl_travel` | `bgl.travel` (only ever in its own NPC's context) |
| `context.include.bgl_diary` | `bgl.diary` (only ever in its own NPC's context) |
| `context.include.bgl_trade` | `bgl.trade` (only in the context of the NPC and the merchant it traded with) |

The first-meeting note is not an event type: the `first_meeting` entry of
`context.prompt_excluded_sections` (every scope) leaves out the note that an
NPC has never spoken with the player (see `managers/ContextManager/README.md`,
"First meeting"). Leave it out for an NPC the player already knew before any
recorded conversation.
`context.first_meeting.exchanges` (integer 1 to 50, default `5`, every scope)
is how many exchanges, counting the first, the NPC is still told it has only
just met the player.

**Speech tag context** (`context.include.speech_tags`, boolean, every scope,
default `false`) lets the answering NPC start an ordinary reply or Rechat line
with one sound its voice connector supports. The prompt offers up to eight
sounds from that connector. The existing Inworld connector dictionary supplies
its sounds. Books, observations, and scene lines keep their existing prompts.

The allowed opening sound reaches the NPC voice after pronunciation rules run.
Subtitles, lip-sync, history, and narrator audio use the dialogue without sound
tags. Settings exposes the switch for Global and Profiles. The NPC settings API
uses the same override precedence as other context settings.

A new context event type gets its own switch here when it may be left out;
see the rules in `managers/ContextManager/README.md`.

**Excluded history event types** (`context.history_excluded_event_types`,
type `event_type_list`, every scope, default `[]`) is a JSON list of exact
event types left out of the dialogue prompt history only. Accepted items are
the admitted built-ins `ambient_dialogue`, `menu_dialogue`, `location`,
`npc.action`, `player.action`, `book.read`, `time.skip`, `bgl.thought`,
`bgl.travel` and `bgl.diary`, or a plugin type `plugin.<plugin id>.<event name>` (id
`[a-z][a-z0-9]*(-[a-z0-9]+)*` of at most 64 characters, name
`[a-z][a-z0-9_]{0,31}`). Direct conversation (`dialogue`) is protected and
refused; ambient and menu dialogue may be listed. Names are exact:
no trimming, case folding, aliases or comma lists; duplicates and more than 32
items are refused. A well-formed plugin type that is not installed or
enabled is kept and matches nothing until it is. `[]` at the profile or NPC
level clears an inherited list; an absent key inherits. Its `json_schema` is an
array (`maxItems` 32, `uniqueItems`) of strings that match the built-in `enum`
or the plugin `pattern`, the same expression the backend checks (the id
length is bounded by a lookahead and a final newline is refused).
`get()` and `explain()` return a stored global value as it is stored;
ContextManager validates the effective list and treats a malformed one as `[]`. The Settings page shows it under Context &
Knowledge, "History and event context", with the JSON list editor.

**Hide ambient combat** (`context.hide_ambient_combat`, global, off by
default, as HerikaServer's `HIDE_AMBIENT_COMBAT`) leaves out of the dialogue
prompt history, after the exclusions above, each happened `npc.action` whose
payload `action` is exactly `killed` and whose `ambient_combat` is the JSON
literal `true`. The game sets that marker only for NPC-to-NPC kills without
the player, a companion or a commanded actor. Other deaths, kills without the
marker, pending lines, storage, memories and the history window are unchanged.

**Skyrim start date** (`context.skyrim_start_date`, type `skyrim_datetime`,
global only, default `0201-08-17 00:00:00`) is the in-game date and time at
gamets 0, for an alternate start that begins on another date. The value is
exactly `YYYY-MM-DD HH:MM:SS` and a real date of the Skyrim calendar, which
has no leap years; it is stored as given, and anything else (blank, `T`,
missing seconds, spaces, `02-29`) is refused. Its `json_schema` is a string
with that `pattern`; the backend also checks the date. Every written game
date counts from it while stored game times stay the same. Global presets
hold it. The Settings page shows it under Context & Knowledge, "History and
event context", after Exact timestamps. See
[Skyrim start date](../WorldManager/README.md#skyrim-start-date).

Two global settings decide which spell casts are recorded at all (the old
CHIM's Detect Magic Event and Magic Event Blacklist). The game reports a cast
as `npc.action` or `player.action` with `action` `cast_spell` and the spell's
name in `spell`; `POST /api/v1/context/event` answers a cast left out with
`200 context.event.ignored` and stores nothing. Events already stored are kept.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `context.record.npc_spell_casts` | boolean | `true` | Off, new NPC casts are not stored. The player's casts are, as in the old CHIM. |
| `context.record.ignored_spells` | `spell_name_list` | `[]` | JSON list of spells whose casts, by an NPC or the player, are not stored. |

A spell name matches only the whole `spell` field, ignoring case and
surrounding spaces: `"Healing"` leaves out Healing, not Healing Hands. The old
CHIM looked for each comma-separated term anywhere in the logged line, so a
term could also match an actor's or a target's name; here it cannot. Names
are trimmed when stored; an empty name, a control character, more than 128
characters, two names that differ only in case, or more than 64 names are
refused. Its `json_schema` is an array (`maxItems` 64, `uniqueItems`) of
strings of 1 to 128 characters. A malformed stored list ignores nothing. The
Settings page shows both under Context & Knowledge, "History and event
context".

**Excluded prompt sections** (`context.prompt_excluded_sections`, type
`prompt_section_list`, every scope, default `["nearby_actors.equipment_descriptions", "first_meeting"]`,
so nearby NPCs' equipped items keep their names without descriptions and the
first-meeting note is left out) is a JSON list of prompt
sections and `<character>` fields that NPC dialogue prompts leave out, read
for the answering NPC like the history exclusions (`[]` clears an inherited
list; an absent key inherits). Only the keys of
`ConfigManager::PROMPT_EXCLUDABLE_SECTIONS` are accepted, each once: `roleplay_instructions`, `shared_roleplay_guidance`, `world` (and, inside it,
`world.location`, `world.place`, `world.location_look`, `world.interior`,
`world.hold`, `world.weather`, `world.date` and `world.time`), `knowledge`,
`nearby_actors`, `nearby_creatures`, `nearby_actors.power_awareness`, `nearby_items` (the crosshair object only),
`nearby_items.item_descriptions` (descriptions of both the crosshair object
and the admitted loose objects), `nearby_items.crosshair_description` (the
crosshair object's description only), `ground_items.item_descriptions` (the
admitted loose objects' descriptions only), `adventuring_party`,
`points_of_interest`, `attitude_to_player` (the NPC's feelings toward the player), `player_background`, `player_condition`, `standing_orders`,
`letter_correspondence`,
`task_reminders` (the author's open reminders on a direct line; Rechat has none),
`action_outcomes` (what the game did with the NPC's recent actions, and actions it named that were never carried out; direct lines only),
`current_quest` (the answering NPC's quest
briefing, read only when included), `quest_topics` (the authored quest topics
the answering NPC gives, apart from `current_quest`), `inventory` (also its descriptions-only
form), `character.group` (the `<group>` block of the NPC's profile guidance)
and `character.basic_summary`, `character.personality`, `character.appearance`,
`character.speech_style`, `character.equipment`, `character.activity`,
`character.condition`, `character.spells`, `character.listener_skills` (only the private
current-turn level and skills message; the turn stays private),
`character.occupation`, `character.home`, `character.groups`, `character.goals`, `character.recent_developments`
(what has changed lately, noted from the NPC's memories), and `character.observed_appearance` (the stored look,
apart from the written appearance), `character.in_sight` (what the NPC can see from its own eyes, from the game's
point-of-view scan) and `character.middle_term_memory`
(the NPC's recollections), `scene_notes` (the Director's scene notes for the current load), and
`dialogue_target.equipment` (the equipped items the game read for the NPC the
player addresses, independent of `nearby_actors` and its keys),
and `nearby_actors.custom_state` (a short public fact a plugin attached to
one admitted nearby actor; `nearby_actors` leaves those facts out as well, see
Plugins, "Nearby actor custom state" (CHIM [`client/docs/plugins/`](../../../client/docs/plugins/README.md))).
`character.equipment` still controls only the NPC's existing stored equipment
and inventory text, independently of `dialogue_target.equipment`: leaving out
either one never leaves out the other. The three description keys only remove description text: names,
which loose objects are admitted (including the descriptions-only choice
`context.include.nearby_items_descriptions_only`) and grouping are unchanged.
`nearby_items.item_descriptions` keeps its earlier meaning and covers both
places, so listing it in the list that applies to the NPC (the first valid
one of the NPC's, its profile's, the NPC defaults profile's and the global
list) removes both kinds of description whatever the two narrower keys say.
Each narrower key covers only its own place, so either can be listed alone
or both together. The answer format, action list, recalled memories and
history keep their existing rules. `character.group` removes only that block;
which profile's guidance applies (the NPC's assigned profile, a blank one
adding nothing, otherwise the NPC defaults profile's) and the prompt head,
shared roleplay guidance and every other section are unchanged. Its
`json_schema` is an array (`uniqueItems`) of that `enum`.

Before rolling back to a server older than these two narrower keys, remove
`nearby_items.crosshair_description` and `ground_items.item_descriptions`
from every saved list, or replace them with `nearby_items.item_descriptions`
where hiding both kinds of description is wanted. The older server rejects a
list with a key it does not know as a whole, so that scope's other exclusions
would be lost and the next level would decide. The same applies to
`scene_notes` before rolling back to a server without Director scene notes,
and to `dialogue_target.equipment` before rolling back to a server without it.
The same applies to `nearby_actors.custom_state` before rolling back to a
server that does not list it. The same applies to `shared_roleplay_guidance`, `player_background`,
`player_condition`, `standing_orders`, `letter_correspondence`, `nearby_creatures`,
`task_reminders`, `action_outcomes`, every `world.*` key, `character.observed_appearance`, `character.in_sight`,
`character.identity`, `nearby_actors.identity`, `player_identity`, `player_identity.equipment` and
`character.recent_developments` before rolling
back to a server that does not list them.

**Player race and visible gear** (the `player_identity` part of
`context.prompt_excluded_sections`, kept by default) adds the player's row at the top of `<nearby_actors>`: race, sex,
visibly worn and wielded gear and whether they sneak, as the game read them
for that line (`scene_observation`, see the ContextManager's
`SCENE-OBSERVATION.md`). The background
and appearance the player wrote are separate and unchanged. The
`player_identity` and `player_identity.equipment` exclusion keys leave out the
block or its gear lines; `character.identity` and `nearby_actors.identity`
leave out the stored sex and race of the speaking NPC and of the actors
around it.

**Power awareness** allows qualitative comparisons for the answering NPC in
direct dialogue. `nearby_actors.power_awareness` is left out by default;
removing it from an NPC's `context.prompt_excluded_sections` turns it on, and
excluding `nearby_actors` omits it too.

The six old `context.include` switches for the first-meeting note, nearby
items, player identity, power awareness and own and nearby factions are
retired (`RETIRED_SETTING_KEYS`).

**Transformation detection** (`context.include.transformation_state`, global,
on by default, as HerikaServer's `TRANSFORMATION_DETECTION`) tells the
answering NPC, in a private `current_form` block, that it is currently a
werewolf or vampire lord. Only the `listener_voice_state` or
`responder_voice_state` that `ActorVoiceState` validated for that NPC and
turn counts, on a direct player line or a Rechat follow-up. A normal,
missing or stale form leaves the prompt unchanged. The block is kept out of
prompt hooks, stored prompts and payload logs. Voice effects use the actor
state separately.

**Group repeated nearby items** (`context.group_nearby_items`, every scope,
default on) combines matching loose objects in the answering NPC’s admitted
dialogue sample and shows their count and nearest distance.

**Item Blacklist** (`context.prompt_excluded_items`) and **Location
Blacklist** (`context.prompt_excluded_locations`) are type `name_list`,
global only: JSON lists of at most 64 printable names of 1 to
100 characters, stored trimmed; the same name twice, ignoring ASCII case, is
refused. As HerikaServer's `ITEM_BLACKLIST`, an item is hidden when its whole
trimmed name matches a listed one, ignoring ASCII case; as its
`LOCATION_BLACKLIST`, a point of interest is hidden when its text contains a
listed name, ignoring ASCII case. There are no comma lists or aliases.
The item list defaults to `[]`. The location list defaults to
`["Dark Brotherhood Sanctuary", "Twilight Sepulcher"]`, as in HerikaServer, so
those two places are not given away; an empty list shows every place.

**Minimum pickup value** (`context.pickup_min_value`, global, default `500`,
as HerikaServer's `CHIM_ITEM_PICKUP_EVENTLOG_MIN_VALUE`) is the lowest total
base gold value of a stack the player picks up from the world that is
recorded. `0` records every pickup. It applies from the next game load.

All three change only what `PromptManager` writes (see
[PromptManager, "Prompt selection"](../PromptManager/README.md#prompt-selection));
`PromptContextSelection` checks the effective values again and treats a
malformed one as `[]`. The Settings page shows them under Context &
Knowledge → Prompt sections → Context selections. Narrator turns keep using the existing goals, knowledge and nearby-actors keys.

### Memory

The memory workers read these settings (see `workers/README.md`):

| Key | Type | Default | Scopes | Meaning |
| --- | --- | --- | --- | --- |
| `memory.summary.enabled` | boolean | `true` | global | Allows new memory summaries when a legacy connector is assigned. `false` pauses generation and keeps the assignment. |
| `memory.middle_term.enabled` | boolean | `true` | global, profile, npc | Keeps a running summary of the NPC's recent memories. Missing means on. An explicit false at that level turns it off. |
| `memory.middle_term.llm_connector_id` | integer | empty | global | Connector that writes the recollections. Empty uses the large tasks model; `0` leaves the worker idle. |
| `memory.middle_term.min_memories` | integer | `10` | global | New memories needed before a summary is updated. |
| `memory.middle_term.keep` | integer | `5` | global | Summaries kept per NPC. |

`memory.middle_term.enabled` lives in `settings`. `memory.middle_term.llm_enabled` is
retired: a stored row, including `false`, stays unused and does not pause
summaries. The NPC's value wins, then the profile, then the NPC defaults
profile, then global.

Context windows are fixed at 1000000 gamets, a minimum of 5 events and a
settle time of 416667 gamets. `memory.window.gamets`,
`memory.window.min_events` and `memory.window.settle_gamets` are retired, as
is `memory.summary.llm_connector_id`. Settings and preset imports skip these
keys. Existing rows and preset snapshots stay stored. New preset writes
that name these keys are refused.

A saved `memory.summary.llm_connector_id` row still decides, including
older IDs stored as digit strings: a positive ID is used, and zero keeps
summaries off. Without that row the large background model
(`llm.background.large_connector_id`) writes the summaries, as it writes the
recollections (`ConfigManager::memorySummaryConnectorId()`).
Connector status is visible in Background work. The `memory.summary.enabled`
switch pauses generation while keeping the saved assignment.
To delete its connector, pause Memory summaries first. Deleting the connector
then also clears the saved assignment.

### MiniMe and memory recall

These settings drive `MemoryManager` (see `managers/MemoryManager/README.md`).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `minime.enabled` | boolean | `true` | Uses MiniMe. On, player lines and memories use the installed 384-number embedding (`minime-384`). Off, or with an empty URL, MiniMe is not called, and memory search is full-text only. Actions are always offered. |
| `minime.url` | URL | `http://127.0.0.1:8092` | Base address of MiniMe v2; http or https, trailing `/` removed. On by default because memory recall is best with its vectors (`tests/memory-eval.php`); without a MiniMe at the address each call fails at once and the line uses full-text search. |
| `dialogue.actions.family_lines` | boolean | `false` | Two-step player lines only: the NPC prompt lists related actions as one line per family (schedule, task, reading, order, move, look, give, exchange, crime) instead of one line per action; a family with one offered action keeps its own line (`DialogueActions::familyRows()`). The decision options, action IDs, receipts, gates and cooldowns are unchanged. A user-edited summary of a folded action is not shown while it is on. Off until benchmarked. |
| `memory.recall.enabled` | boolean | `true` | Recalls long-term memories into the prompt and keeps the one recalled after a reply. Off adds no recalled memories. |
| `memory.recall.limit` | integer 1 to 20 | `3` | Most memories the search for the player's line adds to a prompt. |

`minime.timeout_ms` is retired. It is not a definition or a readable value.
Rows already stored under that exact name, and old global or profile presets
and imports that name it, stay stored and are skipped. A fresh preset write
that names it is refused. `minime.action_trigger` is retired the same way:
MiniMe no longer decides actions. A misspelling is still unknown. Dialogue calls use a 400 ms budget
(`MiniMeClient::DIALOGUE_BUDGET_MS`). A caller may pass a tighter remaining
limit or a longer background timeout; the curl limit still ends the call.
While MiniMe is on, a `NO_TRIGGER` answer from `/memory-trigger` skips the
memory search for the player's line. This applies only to lines ending in `.` or `!`
without a `?`. Questions, unpunctuated speech and missing answers still search.
MiniMe is not called while it is off.

The hybrid cutoffs (0.45 before the reply, 0.65 after it, both raised with a
memory's age), the full-text cutoff (0.55), the bonus weights (recency 0.10,
people 0.10, place 0.05 with half credit for the same hold, mood 0.05,
importance 0.10) and the 30-game-day recency half-life are fixed in
`MemoryManager`. Recalled memories always say when they happened. History
timestamps stay on `context.exact_timestamps` and `context.rough_timestamps`.

Stored rows and preset entries under the old keys are left in place and
ignored: `memory.recall.threshold`, `memory.recall.post_threshold`,
`memory.recall.trigger_floor`, `memory.fts.threshold`,
`memory.recall.weight.*`, `memory.recall.recency_half_life_days`,
`memory.recall.time_labels`, and the old `MEMORY_RECALL_THRESHOLD`,
`MEMORY_POST_RECALL_THRESHOLD` and `MEMORY_FTS_THRESHOLD` spellings. The
settings API does not list or accept them. `memory.recall.enabled` and
`memory.recall.limit` stay global settings.

`memory.embedding.dimensions` and `memory.embedding.enabled` are retired. Rows
already stored under those names, and the old `MEMORY_EMBEDDING_DIMENSIONS`
alias, stay in the database and are not read. There is no separate embedding
switch: MiniMe on uses the installed 384-number model, and MiniMe off makes
no MiniMe call. A 768-number model would need its own column, with a stable
name, kept apart from `minime-384`.

### Typed choices

These settings drive `TypedChoice` (see `managers/DecisionManager/README.md`).
Both are global. The dedicated `llm.decisions_connector_id` is optional.
When missing or unavailable, Small background (`llm.background.small_connector_id`)
answers through chat. A saved chat ID in a decision slot is never used as
a dedicated model. Explicit role Off and the global switch disable both routes.
See [model selection](../DecisionManager/README.md#model-selection).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `decisions.enabled` | boolean | `true` | Enables dedicated and Small background choices. Off, every choice is the fallback its caller names. |
| `decisions.confidence_floor` | number 0 to 1 | `0.5` | Lowest probability the most likely option needs; below it, the fallback is used. |
| `llm.action_fallback_always` | boolean | `false` | On, two-step action resolution always asks the chat fallback connector (`llm.action_fallback_connector_id`) and never the decision model. It covers choosing an action only: the group decisions (`group_plan`, `group_willingness`) still ask the decision model first. An empty backup uses Small background. Without either the switch has no effect. |
| `llm.action_option_pruning` | boolean | `true` | On, the action resolver drops the people, item stacks and places the turn does not name, keeping named ones plus a short floor (`ActionOptionPruning`), so most turns need one decision call. Off offers every option as before. |

The default whole-call limit is 1500 ms (`TypedChoice::TIMEOUT_MS`). A caller
can supply a limit for its question. Older settings and presets skip the
retired `decisions.timeout_ms` key. A fresh preset write that names it is
refused. Tune the confidence floor from the `decision.*` entries of the LLM
request log.

Voice targeting uses a unique local name match first. For unresolved lines,
`POST /api/v1/speech/target` uses `speech.target_connector_id` or inherits
`llm.decisions_connector_id` if unset. Small can cover either route. A zero or disabling
`decisions.enabled` keeps targeting local.
`speech.target_enabled` is not a setting. A stored row of that exact key is
ignored. The built-in time limit and the confidence floor above still apply
to that call.

### Scene classification

These settings drive `SceneClassifier` (see
`managers/DecisionManager/README.md#scene-classification`). Both are
global. The switch defaults on and the connector inherits Decisions. The
connector is an LLM connector reference (checked on save, mapped on settings
import, left out of global presets). A cue is added only when
`decisions.enabled` and `scene.classifier.enabled` are both on and a decision
connector is usable: `scene.classifier.connector_id` when that row is one,
otherwise `llm.decisions_connector_id` or Small background. A saved chat ID is left as stored and
is not asked. Stored `scene.classifier.legacy_enabled` and
`scene.classifier.legacy_connector_id` rows are ignored and are not settings.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `scene.classifier.enabled` | boolean | `true` | With Decisions on, lets the scene connector give NPC dialogue a short scene tone cue. Off, or with Decisions off, no cue is added. |
| `scene.classifier.connector_id` | integer, LLM connector ID | unset | Decision override while both gates are on. Empty uses the Decisions connector. A saved chat connector is left as stored and is not asked. |
| `scene.mood.expiry_minutes` | integer 1-1440 | `120` | Game minutes a scene mood lasts after its reply while the player stays at the same location, for any NPC. |
| `scene.mood.instructions.<genre>` | multiline text, up to 4,000 characters | blank; `chill` has a default | One per genre (`horror`, `action`, `thriller`, `mystery`, `romance`, `comedy`, `chill`, `drama`, `nsfw`). Added after the mood cue while that mood holds. Blank adds nothing. |

### Interact

These settings drive the Interact power and its free-text planner
(`managers/InteractManager`, `GET /api/v1/interact/config` and
`POST /api/v1/interact/plan`, see `api/v1/HEALTH.md`, `interact_plan`). All
are global. The planner asks the Director model when it names a chat
connector, else the default background model. The Interact power is always
given; the retired `interact.enabled` switch is no longer defined.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `interact.freetext` | boolean | `true` | Lets the player describe an action in their own words. Off, the game hides the describe box and the plan route answers `interact_disabled`. |
| `interact.max_range` | integer 0–8192 | `2048` | Farthest object Interact may target, in game units. 0 keeps the activate reach. |
| `interact.max_steps` | integer 1–5 | `5` | Most effects one described action may apply. |
| `interact.npc_reaction` | boolean | `true` | After the Narrator tells what happened, a registered NPC target says a short reaction. |
| `interact.rate_per_minute` | integer 1–30 | `6` | Most described actions planned per minute in one playthrough. |

### Background Life

These settings drive `BglManager` (see `managers/BglManager/README.md`).
A `choice` setting takes one of a fixed list of strings.

`bgl.encounter.participate`, `bgl.encounter.initiate`, `bgl.encounter.lethal` and
`bgl.encounter.loot` are NPC-only booleans and default to off. Edit each
participant separately. Initiation also needs Auto Actions. Lethal permission
belongs to the victim and loot permission belongs to the winner. See
[encounters](../BglManager/README.md#encounter-consent).

| Key | Type | Default | Scopes | Meaning |
| --- | --- | --- | --- | --- |
| `bgl.enabled` | boolean | `false` | npc | Puts the NPC on the Background Life roster. |
| `bgl.schedule` | choice `standard`, `daily` | `standard` | global, profile, npc | Every 8 game hours with follow-ups, or once a game day. |
| `bgl.control` | choice `observe`, `drive` | `observe` | global, profile, npc | Vanilla packages observed, or AI-driven packages. |
| `bgl.relation` | choice `detached`, `companion` | `detached` | global, profile, npc | A companion's prompt carries the recent conversation with the player, and only a companion may write letters to the player. |
| `bgl.letters` | boolean | `true` | npc | Send Letters for this NPC. On when unset. Off stops its scheduled letters and new letter requests, and cancels a letter still waiting. |
| `bgl.courier.fee` | integer 0 to 10000 | `10` | global | Gold the courier takes from the player for each letter to a Background Life NPC. 0 is free. |
| `bgl.courier.delay_hours` | integer 1 to 168 | `6` | global | Game hours a letter from the player travels before its NPC receives it. |
| `bgl.courier.timeout_seconds` | integer 30 to 3600 | `180` | global | Real seconds the game's courier may take to reach the player; after that the letters are sent without a courier and without the fee. |
| `bgl.courier.daily_limit` | integer 0 to 100 | `0` | global | Most letters the player may send in one game day. 0 is no limit. |
| `bgl.llm_enabled` | boolean | `true` | global | Master switch of Background Life's model requests. Off, `bgl-life` reports nothing pending and stays idle; the connector, the roster (`bgl.enabled`), every other BGL setting and queued Run now tasks are kept and resume when it is on again. |
| `bgl.llm_connector_id` | integer | empty | global | Background Life's own connector. Empty uses the large tasks model; `0` leaves its LLM worker idle. |
| `bgl.track.max_age_hours` | integer 1 to 168 | `24` | global | Game hours before an observed NPC's position is read again. |
| `bgl.track.drive_max_age_hours` | integer 1 to 24 | `1` | global | Game hours before a driven NPC's position is read again. |
| `bgl.track.hourly` | boolean | `false` | npc | Hourly tracking for this NPC. On caps its refresh age at one game hour and never lengthens a shorter one. Off uses the observed or driven age. |
| `bgl.standard.period_hours` | integer 1 to 72 | `8` | global | Game hours between two `bgl-life` runs of a standard NPC; daily NPCs run once a game day. |
| `bgl.budget.calls_per_hour` | integer 1 to 10000 | `60` | global | Most LLM calls all Background Life workers send in one real hour (counted from `core_llm_request_log`, purpose `worker.bgl*`). |
| `bgl.economy` | `off`, `simulate` | `off` | every scope | Simulate lets a standard Background Life NPC work or sell one thing per run; the server checks it and writes it to `core_bgl_ledger`, nothing changes in the game. |
| `bgl.job` | `none` or a key of `BglJobs` (`laborer`, `farmer`, `miner`, `hunter`, `smith`, `merchant`, `innkeeper`, `guard`, `scribe`, `bard`) | `none` | every scope | The job the NPC works at; the server draws a shift's gold from the job's range. |
| `bgl.trade.sell_factor` | number 0 to 1 | `0.5` | global | Share of an item's base value the NPC gets for it at the market. |
| `bgl.trade.max_value` | integer 1 to 100000 | `1000` | global | Most gold one sale may be worth. |
| `bgl.trade.max_per_day` | integer 1 to 1000000 | `2000` | global | Most gold of sales per NPC in one game day. |
| `bgl.anomaly.gold_delta` | integer 1 to 1000000 | `3000` | global | Most net gold change of an NPC's deals in one game day; past it the deal is refused and trading is suspended for a game day. |

### Quest Engine

The Quest Engine settings below are global. The Quest Engine works only on CHIM quests the player activated.
AI quest progression needs three switches on, `quest.engine.enabled`,
`quest.dialogue_intent.enabled` and `quest.ai_progression.enabled`, and a
usable decision model. An unset `quest.engine.connector_id` inherits
`llm.decisions_connector_id` or Small background. An explicit `0` is off. A saved chat ID is not
a connector and is not rewritten. Turning off `decisions.enabled` also stops quest progression through dialogue without changing the quest settings.

The Settings page shows the engine switch and connector in Connectors, "Quest
Engine"; quest dialogue intent in Connectors, "Decisions"; AI quest progression
and player-only quest advancement in Memory & Others, "Quests".

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `quest.engine.enabled` | boolean | `true` | Turns on the Quest Engine for CHIM quests the player activated. Turning it off keeps the chosen connector. |
| `quest.engine.connector_id` | integer | unset | decision connector for the Quest Engine. Empty inherits the Decisions connector. `0` (Off) asks no model. A saved chat connector is left as stored and is not asked. |
| `quest.dialogue_intent.enabled` | boolean | `true` | Reads supported dialogue for quest intent with the Quest Engine connector. |
| `quest.ai_progression.enabled` | boolean | `true` | Moves an activated CHIM quest to its next step from supported dialogue. |
| `quest.player_only_advancement` | boolean | `true` | On by default: only dialogue from the player can move a quest forward. Turn it off to let an NPC deliver an eligible quest step. |
| `quest.vanilla.enabled` | boolean | `true` | On by default: lets the game ask, through `POST /api/v1/quests/vanilla-decide`, which offered vanilla or modded quest line the player meant. Uses the Quest Engine connector; the other Quest Engine switches do not gate it. |
| `quest.vanilla.shadow` | boolean | `true` | On by default: a vanilla decision is logged in `core_vanilla_quest_decision` and the game is never told to run the line. |

The connector is a checked connector reference, so it is left out of global
presets.

NPC quest comments are set at every scope, so each NPC resolves them through
its own value, its profile, the NPC defaults profile, Global and the default
(see [Scopes and resolution order](#scopes-and-resolution-order)). The Settings
page shows both in Memory & Others, "Quests".

| Key | Type | Default | Scopes | Meaning |
| --- | --- | --- | --- | --- |
| `quest.npc_comments.chance` | integer 0 to 100 | `10` | global, profile, npc | Percent chance that the NPC chosen to comment on a quest speaks: `0` never picks this NPC, `100` always speaks. |
| `quest.npc_comments.cooldown_minutes` | integer 0 to 60 | `3` | global | Minimum real minutes between two NPC quest comments in a playthrough. `0` means no cooldown. |

`QuestCommentSpeaker::choose()` takes at most 16 positive character IDs the
caller has already authenticated and resolved, counts duplicates once, picks
one enabled NPC with equal odds and rolls its chance with the same single
draw. When no NPC is enabled or the chance misses, the result only makes the
quest eligible for the narrator's comment, which its own settings still gate.
The NPC cooldown counts from the last NPC quest comment the playthrough
delivered (the newest completed `dialogue.quest_comment` request with an NPC
speaker; narrator quest comments write no such request, so they never start
it); while it
runs nothing is drawn and the quest falls to the narrator as if the chance had
missed. The narrator's own `quest_comment_cooldown`, shared by both speakers,
still applies on top.

### Named places

Used by `ContextManager` for the place line of the dialogue scene; see
`../LocationManager/README.md`.

| Key | Values | Default | Scope | Meaning |
| --- | --- | --- | --- | --- |
| `location.vicinity` | `true` / `false` | `true` | global | Tell NPCs which named place the player is at, or which location is near when the game names none. |
| `location.near_radius` | integer 256 to 65536 | `4096` | global | Game units within which the player is "near" a location. |
| `location.around_radius` | integer 256 to 262144 | `12288` | global | Game units within which the player is "in the surroundings of" a location; further out only the hold is named. |

### Background vision

All Global. See [`VisionManager`](../VisionManager/README.md).

| Key | Default | Range | Meaning |
| --- | --- | --- | --- |
| `actions.use_soulgaze.authorized` | `false` | | Allow the Use Soul Gaze action when the listener already has a vision connector. Off until this is turned on. The game flag alone does not offer it or call the provider. |
| `vision.background.enabled` | `false` | | Describe NPCs and places from game frames in the background |
| `vision.background.interval_seconds` | 120 | 30 to 3600 | Lowest time between two background descriptions |
| `vision.background.calls_per_hour` | 12 | 1 to 60 | Background descriptions per real hour |
| `vision.background.subjects_per_session` | 40 | 1 to 500 | Subjects described per game session |
| `vision.background.npc_refresh_hours` | 6 | 1 to 720 | Real hours before an NPC is described again |
| `vision.background.location_refresh_hours` | 720 | 1 to 720 | Real hours before a place is described again (30 days) |
| `vision.gallery.keep_images` | true | | Keep frames the player asked for in the Soulgaze gallery (never background frames) |
| `vision.gallery.max_megabytes` | 2048 | 64 to 102400 | Space the gallery may use; new files are refused once full |
| `vision.items.enabled` | true | | The one switch of item descriptions: the crosshair item and, in the background, items the player and nearby NPCs carry or wear get a look from a Phantasm picture plus the game's own text (see VisionManager "Item descriptions"). Off: no pictures, nothing stored |
| `vision.items.calls_per_hour` | 20 | 1 to 120 | Items described from pictures per real hour |
| `vision.portrait_appearance.mode` | all | off, created, all | Fill an empty NPC appearance from its new automatic portrait (one vision call each): Character Creator characters only, every NPC except objects and locked profiles, or none |
| `vision.portrait_appearance.calls_per_hour` | 20 | 1 to 120 | Appearances described from portraits per real hour |
| `vision.auto_portrait.mode` | off | off, favorites, all | Auto NPC Portraits: a styled copy of each game NPC headshot, for favourites only or every NPC (favourites first); one image tool call per NPC |
| `vision.auto_portrait.tool` | auto | auto, none, reimagine_comfy, reimagine_gpt, reimagine_kontext, reimagine_klein, reimagine_grok, reimagine_openrouter | Gallery tool that draws them; auto follows the default vision connector's provider (openrouter, openai, local or llamacpp to ComfyUI, none without one); none draws nothing |
| `vision.auto_portrait.style` | painted_fantasy | painted_fantasy, fantasy_cartoon, semi_realistic, ink_watercolour, custom | Art style; only portraits made afterwards change |
| `vision.auto_portrait.custom_prompt` | empty | up to 4,000 characters | Style instruction for custom; blank uses painted_fantasy |
| `vision.auto_portrait.per_hour` | 6 | 1 to 30 | Auto NPC Portraits per real hour |
| `perception.enabled` | true | | Read the game's point-of-view scan of what an NPC sees into that NPC's prompt |
| `perception.max_age_minutes` | 30 | 1 to 1440 | Game minutes a scan stays in the prompt |
| `perception.image.mode` | off | off, shared, blink | A described picture of the NPC view (one vision call each); blink is experimental |
| `perception.image.cooldown_minutes` | 10 | 1 to 1440 | Game minutes before the same NPC view picture is taken again |
| `perception.image.calls_per_hour` | 6 | 1 to 120 | NPC view pictures described per real hour |
| `perception.notice.enabled` | true | | Private history note when an NPC notices a body, a hostile or a drawn weapon; once per game day each |

### Speech input

The push-to-talk route `POST /api/v1/speech/transcribe` reads this setting
once per request.

| Key | Type | Default | Scopes | Meaning |
| --- | --- | --- | --- | --- |
| `stt.connector_id` | integer | `0` | global | STT connector (`stt-connector` entity) that turns recordings into text; `0` turns speech input off. A chosen connector that does not exist is an error, not a fallback. |

### TTS pronunciation

`TTSWrapper` respells words before a line is spoken, so the voice says them
right while subtitles keep the written word.

| Key | Type | Default | Scopes | Meaning |
| --- | --- | --- | --- | --- |
| `tts.pronunciation.rules` | list of rules | `[]` | global | Words spoken as another spelling. |
| `tts.pronunciation.defaults` | boolean | `true` | global | Applies the built-in Skyrim spellings, such as Jarl as Yarl. |

A rule is `{"source": "Jarl", "spoken": "Yarl", "enabled": true}`; `enabled`
may be left out, but not set to `null`. The source has 1 to 120 characters,
starts and ends with a letter or digit, and has no control or invisible
characters; its runs of spaces are stored as one. The spoken text has 1 to 240
characters. A list holds at most 256 rules, and two of them may not name the
same word (case ignored). A rule replaces the built-in spelling of its word; one
with `"enabled": false` keeps the word as written, which turns off a single
built-in spelling.

The list is set with `PATCH /api/v1/edit/config/tts.pronunciation.rules` and
`{"value": [...]}`; it replaces the whole list.

### Starred settings

`ui.favorite_settings` (global only) holds the settings the Common tab of both
settings windows shows, the web Settings page and the in-game Settings window,
as comma-separated keys in order. A star on either one adds or removes a key.
It is text, not a list, so the in-game window can save it like any other
value. A save keeps only keys that are listed global settings, each once, so a
key a later version removes never blocks the next save. The default is a short
list of settings players often change during play.

### Diagnostics

The server ignores `timing` in older `dialogue.spoken` receipts.

`diagnostics.reply_trace.enabled` stays retired: it is not a definition and
it is not read. A stored global row, or an old preset that names that exact
key, stays stored and is skipped. A fresh preset write that names it is
refused. A different spelling is still unknown.

`bin/message-maintenance.php` still deletes finished queue rows older than
`message_retention_days` (7 by default). It does not clear dialogue-request
columns. A message that is still pending is not deleted. Request rows, their
text and their payloads stay. `core_llm_request_log.first_token_ms` belongs
to the LLM request log and is written with every logged request.

## API

Global values are listed and changed through the edit API,
`GET /api/v1/edit/config` and `PATCH /api/v1/edit/config/{key}` (see
`api/v1/editing/README.md`). Profile and NPC overrides are edited in the
metadata of those entities.

`GET /api/v1/config/player-tts` returns the effective value:

```json
{"key":"player.tts","value":false}
```

`PUT /api/v1/config/player-tts` accepts:

```json
{"value":true}
```

The route returns `400` for malformed or unsupported values. Configuration
changes take effect on the next request.

## Design rules

- Each setting is declared once, with its scopes.
- Keys are dotted, lowercase, and start with their group.
- Values are validated before persistence; invalid overrides are skipped.
- Unknown keys are rejected; there are no silent fallback settings.
- The manager does not depend on HTTP globals or provider-specific drivers.


The edit API validates changed profile and NPC overrides against this
registry. Inheriting removes the stored key. An assigned profile still
determines the NPC's profile-level settings even if that profile has no
override for a key.

Profile connectors are separate from behavior settings. The NPC's profile
chooses the dialogue model of each mode, voice connector, and vision connector.
For chat, a named profile can override each mode independently. An empty
choice inherits that mode's connector. If neither is set, the same order
applies to Standard. Rotate uses the assigned profile's choices too.

For voice and vision, explicit profile choices take precedence. Empty
choices inherit the Global setting. Explicit connector IDs are kept.
Vision is disabled when nothing chooses it. Speech input is selected globally.
Player speech uses its own connector setting, which defaults to 4, and stays
off on a fresh database.

## LLM connector routing

Conversation and background tasks use separate settings.

Conversation uses the global llm.conversation_mode setting. Standard is the
default. The other modes are Fast, Powerful and Experimental. Each selects
the corresponding profile slot. A new exchange reads the mode once. The
server stores the mode with the request so Rechat can keep the origin mode
while resolving the responder's own profile.

Under Background models, categories can set a Default model or inherit the
Default background model (llm.background.default_connector_id). A missing row
means inherit. Player respeech uses its own model selection, then Small,
Characters & World, and the default background model. It requires Player TTS.
Auto Chat (llm.player_auto_chat_connector_id) resolves the same way and runs
only while player.auto_chat is on; it does not need Player TTS. Memory
continues to use its existing settings and is read-only in the routing panel.

Existing profile connector IDs are kept. Earlier draft keys
llm.default_connector_id and llm.conversation_connector_id are outside the
new routing contract. Any rows written by that draft are left in storage and
are never copied to the background default or the conversation mode.

`llm.background.small_connector_id` and `llm.background.large_connector_id`
are Size rows on the connectors page. Small supplies player respeech and Auto Chat.
Large supplies Recollections, biography generation and autofill,
dynamic biography, quest creation and Background Life. Explicit task choices
take precedence. A supported explicit Off value remains Off.
A fresh database sets Small to Gemini 3.1 Flash Lite and Large to DeepSeek V4 Pro. DeepSeek V4 Pro is
added to the LLM catalog on that same fresh run, with a generated id, so
Existing databases do not gain the row automatically.

The release baseline stores fresh values in
[`defaults.sql`](../../core/dbmanager/schema/defaults.sql). Updates preserve
the user's selections.

## Shared roleplay guidance

Set `dialogue.roleplay_guidance` in global or profile behavior settings.
An override on the responding NPC's assigned profile replaces the global
value. An explicit blank override suppresses guidance. Inherit removes only
this key, so the global value applies again. The built-in default is blank.

The setting accepts up to 4,000 Unicode code points. CRLF is stored as LF.
Tabs and line feeds are allowed. Invalid UTF-8 and other C0 and C1 control
characters are rejected. The editor saves through the existing guarded
settings routes. This setting does not read or migrate existing profile or
NPC prompt fields. Its scopes stay global and profile. The character
`prompt_head` column is a different text and is not read here.

## NPC roleplay guidance

`dialogue.npc_roleplay_guidance` is the same kind of text, stored only on the
NPC. Ordinary dialogue and Rechat read it once. A valid value, including a
blank one, is the only guidance sent. Blank suppresses the guidance section.
When the NPC value is missing or not valid text, the shared value above is
sent instead. An explicit blank on the profile still suppresses guidance.

Copy Current stages the inherited value in the NPC editor. The ordinary Save
writes it with the current metadata revision. Inherit removes this override
from the draft. The NPC settings read exposes the inherited value under
`dialogue.roleplay_guidance`, even when the NPC has a saved override. Copy
Current can also use a different named profile selected in the draft. Save
first if you clear the profile assignment, so the server can resolve the
unassigned NPC's fallback.

## NPC auto greeting

`dialogue.auto_greeting.enabled` (off by default) is a profile and NPC boolean.
An explicit NPC Off replaces the profile. It does not follow the bored-line or
post-combat comment settings.

## Auto Diary

`diary.auto.enabled` (Auto Diary, off by default), `diary.auto.wait` (Auto Diary
Wait, on by default) and `diary.auto.nearby` (Nearby waits & sleeps, on by
default) are global, profile and NPC booleans (NPC, then profile, then NPC
Defaults, then Global). Auto Diary is the master switch for every playthrough;
the other two choose when an NPC writes while it is on: after a wait in the
party, and after a wait or sleep it is near.
See [Automatic NPC diaries, "Auto Diary settings"](../Diary/WAIT.md#auto-diary-settings).

## Post-combat companion comments

`dialogue.companion_comments.chance` (0–100, default 10, `0` off) can be set
through the existing editing API at the global, profile, or NPC scope. Post-combat
comments, game event comments and bored lines share the unprompted-speech
limits below. A refusal is logged and returned with its reason (`stale`,
`no_model`, `disabled`, `gap_or_budget`, `busy`, `chance`).

The prompts of comments, bored lines, greetings and barks ask for one brief
sentence, but the answer is spoken however long it is; only an empty one is
dropped (`UnpromptedLine`). A plugin's line keeps the limit its plugin set.

Occasional comments share one control: a plain percent chance per kind of
line, where `0` is off. After-fight comments
(`dialogue.companion_comments.chance`), overheard conversation remarks
(`dialogue.interjections.chance`) and quest comments
(`quest.npc_comments.chance`) each default to 10. A chance of 0 turns a switch off. An older export or preset
that still carries a switch is mapped the same way on import
(`ConfigManager::withRetiredCommentSwitches()`). The one exception is
`dialogue.event_comments.chance`, which scales each event's own chance (`50` as
set per event) rather than being a percent.

## Unprompted speech limits

| Setting | Type | Default | Scopes | Meaning |
| --- | --- | --- | --- | --- |
| `dialogue.unprompted.min_gap_seconds` | int 10–600 | `30` | global | Seconds between two unprompted lines (post-combat and event comments, interjections, bored lines), counted from the admitted attempt. Replaces the fixed 30 seconds. |
| `dialogue.unprompted.max_per_10_minutes` | int 0–60 | `3` | global | Most unprompted lines admitted in any 10 real minutes of a playthrough. A failed or cancelled attempt does not count. `0` sets no cap. With a low cap, one bored line can use up the place of the comments that follow it. |

Combat barks keep their own `dialogue.combat_barks.cooldown_seconds`, and NPC
quest comments keep `quest.npc_comments.cooldown_minutes`.

`dialogue.combat_barks.enabled` (bool, default `true`, every scope) turns combat
barks on or off for the NPC that would speak. Off skips the bark with reason
`disabled` before anything is stored or a model is called.

## Game event comments

A nearby NPC may comment once on a game event. Every event is one row of
`managers/ContextManager/EventCommentCatalog.php`: its label, the fact the line
is about, its rank, who may say it and its default chance and cooldown.

| Event | Default chance | Default cooldown | Who may say it |
| --- | --- | --- | --- |
| `mighty_kill` (ranked first; guaranteed, see below) | 100 | 2 min | followers |
| `shout_learned` (also a new Word of Power; `word_learned` is an alias), `dragon_soul` | 30 | 2 min | followers first, then any registered NPC nearby |
| `level_up` | 20 | 5 min | followers first, then nearby |
| `bleedout` | 20 | 5 min | followers |
| `woke_up` | 15 | 1 h | followers |
| `fast_travel_arrival` (also vanilla and hired carriages) | 10 | 10 min | followers |
| `location_entered` | 5 | 15 min | followers |
| `lockpick` | 5 | 30 min | followers |
| `overheard_conversation` (ranked last) | `dialogue.interjections.chance` | 5 min | followers who heard both speakers, never one of the speakers |

The game records each event in context whatever these settings say. Once the
player is out of combat and nobody is speaking, it offers up to eight idle
NPCs nearby (`candidates`, with distance and whether each follows the player)
and the server picks the speaker (`EventCommentSpeaker`):

1. the unprompted-speech gap and budget above;
2. the event's cooldown in this playthrough;
3. the NPCs who have the event on (`dialogue.event_comments.types`; an
   overheard conversation needs `dialogue.interjections.chance` above 0), followers
   only for a party event;
4. the per-NPC cooldown;
5. a score: follower +3, the last unprompted speaker −2, up to −2 for distance,
   +0.5 when it sees the player;
6. **one chance roll** of the event's chance, scaled by the top-scored NPC's
   readiness; an overheard conversation rolls that NPC's
   `dialogue.interjections.chance` as is. Most events end here;
7. **The decision model picks.** Only when the roll hit, and when a decision connector is
   saved and decisions are on, the decision model is asked with the four best
   NPCs. It answers with one of them, or with nobody. It sees what happened and
   what the top NPC recently witnessed. When it gives no usable answer (timeout,
   error or low confidence) the top-scored NPC speaks.

`mighty_kill` follows a fight in which the party brought down a dragon or a far
stronger foe, and is guaranteed: the budget, the per-NPC cooldown, the chance
roll, readiness and the decision model are skipped. A follower may say it when
`dialogue.event_comments.types` lists it (the default) or
`dialogue.companion_comments.chance` is above 0, since the game asks for it in place
of that fight's post-combat comment. The gap, the event's own cooldown and a rule
chance of `0` still hold it back.

Each refusal is logged with its reason (`gap`, `budget`, `cooldown`, `disabled`,
`npc_cooldown`, `decision_none`, `chance`, `busy`, `stale`) and returned as
`{"status": "skipped", "reason"}`. A cooldown counts only an admitted line; a
failed or cancelled attempt does not start one. The line sees the speaker's
last six witnessed context lines, so it can mention where they are or what was
said.

| Setting | Type | Default | Scopes | Meaning |
| --- | --- | --- | --- | --- |
| `dialogue.event_comments.types` | `event_comment_type_list` | every event except `overheard_conversation` | global, profile, NPC | Events this NPC may comment on. `[]` comments on none. |
| `dialogue.event_comments.chance` | int 0–100 | `50` | global, profile, NPC | How readily this NPC comments: `50` keeps each event's chance, `0` never, `100` doubles it (at most 100%). |
| `dialogue.event_comments.rules` | `event_comment_rules` | `{}` | global | Per-event overrides `{"event": {"chance": 0–100, "cooldown_seconds": 0–86400}}`; an event left out uses the table above. `overheard_conversation` takes only `cooldown_seconds`; a chance there is dropped. |
| `dialogue.event_comments.npc_cooldown_seconds` | int 0–3600 | `90` | global | Seconds after an NPC's event comment before the same NPC gives another. |
| `dialogue.interjections.chance` | int 0–100 | `10` | global, profile, NPC | Percent chance that this follower remarks on two NPCs' conversation it overheard. `0` is off. Its wait is the `overheard_conversation` row. |

An older game that sends one `speaker_rid` and `speaker_character_id` still
works: that NPC is the only candidate and counts as a follower. An event
comment shares the post-combat comment's place: the same refusal while the
player speaks, a narrator reply is pending or a companion reading is open, the
same 15-second start limit, and the same cancellation by new input, a load or
a lost connection. Its prompt is the whole dialogue prompt of the chosen NPC, as
a bored line's (`unpromptedLinePrompt()`): the profile as dialogue shows it
(dynamic biography and recent developments included), the NPC's feelings toward the
player, middle-term memory, the scene and the ordinary history
(`context.max_events`, `context.max_tokens`, without idle actions), with the
event in place of a player's line and no actions. Its wording is the Prompts
Manager entry **NPC game event comment** (`npc_event_comment`). The event itself is a `player.action`, so
`context.include.player_action` still decides whether it reaches the NPCs'
context.
