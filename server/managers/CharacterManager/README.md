# CharacterManager

Returns the profile of an NPC for the dialogue prompt through
`CharacterManagerInterface::profile(int $characterId, bool $includeAuthoredSkills = true)`.

The static texts come from the `Npc` entity (`prompt_head`, `bio`,
`personality`, `occupation`, `appearance`, `speech_style`, `goals`,
`oghma_tags`). The `sentiments` seeds are not used yet. There is no `skills` entry:
text still stored in the retired `skills` column follows `bio` as
`Expertise:` (the form the biography import writes into the background),
and only active structured `goals` are returned, one `- text` line each
(completed and abandoned goals stay stored and editable); goals stored as free
text before they were structured are returned as they were.
`short_description` is the stored `core` text (which the biography import
fills), separate from the background. `custom` is the
NPC's Custom text from `core_npc_custom`, or null; the prompt writes it once
as `<author_guidance>`.

With `$includeAuthoredSkills` false (the `character.skills` prompt exclusion),
`bio` leaves out only that separately stored retired `skills` text. The raw
background stays.
Expertise already flattened into the background (older imports, or typed into
the editable background) has no separate source and stays. Nothing stored
changes.

`recent_developments` is the text the `dynamic-biography` worker keeps in
`extended_data.dynamic_biography`, or null when there is none or the
NPC has no dynamic profile (`workers/README.md`). `Npc::hasDynamicProfile()` is
its own `dynamic_profile` when 0 or 1, else `biography.dynamic.npc_default` as
ConfigManager resolves it for the NPC. While it is on, the
evolved value the worker keeps there for a field the NPC still selects
(`personality`, `occupation`, `speech_style`, `goals`, `short_description`,
`appearance`) replaces the authored text of that key
(`NpcDynamicBiography::project()`); the authored columns themselves are never
written. The former per-field notes ("Lately, generated from your own
memories ...") are retired and no longer shown.

`home` is the NPC's `bgl.home` setting (its own, else its profile's, else the
global one), added by `Npc::getProfileTexts()`; the key is absent when none is set.

## Dynamic profile controls

`DynamicProfileControl` serves the NPC editor: `status()`, `refresh()` ("Update
profile now", which queues `core_npc_biography_request`, clears the retry delay
and writes the worker's wake signal) and `revert()` (puts back the newest copy
of `core_npc_dynamic_profile_history`, at the revision the page read). Refusals
are `DynamicProfileRefused` with a reason; see `api/v1/editing/README.md`.

## Generating a first biography

`BiographyGenerator::generate()` writes `core`, `npc_static_bio`,
`personality`, `occupation` and `speechstyle` for a registered NPC that has
no biography, from its name, base description and its actor's race, gender
and class, with one JSON call to the connector the author picked in the
Generate Biography dialog, else `biography.generation.connector_id`, else the
large background model (`llm.background.large_connector_id`), else
`llm.character_connector_id` (never the default background model). The
biography-autofill worker and objects use it. It throws `BiographyGenerationRefused`, before any
call, when no connector
is chosen, the profile is locked, there is no actor link, any authored text,
appearance, expertise or goal exists, or an enabled biography template
matches the actor or its base. All five texts are stored in one conditional
`UPDATE` that requires every authored field to be still empty and the profile
unlocked; otherwise nothing is stored (`changed_meanwhile`).

`BiographyGenerator::rewrite()` is the NPC editor's Generate biography
(`POST /api/v1/edit/npc/{id}/biography/generate`). For an NPC that is not an
object it may replace an existing biography or one a template would give. The
prompt also holds the current character sheet, the latest middle-term memory
and the newest events (10 to 200, default 100) the NPC was present for in the
active playthrough, read like the dynamic profile reads them
(`DynamicBiographyWorker::eventLines()`). The author picks which of the five
fields to rewrite; the others stay as they are. Custom instructions
(at most 1000 characters) go to the model in their own section, steer the
content only and are never stored. The picked texts are written through the NPC
editor with the profile hash read before the model call, so the previous
profile is saved in Profile versions and a profile changed meanwhile is refused
(`changed_meanwhile`); the profile lock is checked again under the row lock. An
object goes through `generate()` instead.

## Profile evolution report

`NpcProfileEvolutionReport::report()` reads one NPC's retained profile
versions and the current profile, keeps biography (`npc_static_bio`) and
`personality` only, and asks the Recollections connector once for a plain-text report.
Only Single Model Mode allows an unset connector to inherit Large, then Standard.
An explicit Off prevents the call. Repeated pairs are sent once and nothing is written. The HTTP answer, the `409` reasons
`no_connector` and `insufficient_versions`, and the generic `502` are in
`api/v1/editing/README.md` under profile versions.

## NPC Hypnosis

The chat's Hypnosis mode sends `POST /api/v1/npc/hypnosis` for the NPC who
would answer. `npc.hypnosis.apply` names the target as the in-game NPC view
does (`playthrough_id`, `session_id`, `rid`, `character_id`, checked by
`NpcHypnosis::targets()`) plus `instruction` (1 to 500 characters).
`NpcHypnosis::apply()` asks the Generate biography model chain
(`biography.generation.connector_id`, else `llm.background.large_connector_id`,
else `llm.character_connector_id`) once for Core (`short_description` to `core`),
Backstory (`background` to `npc_static_bio`), Occupation (`occupation`),
Personality (`personality`), Speech Style (`speech_style` to `speechstyle`)
and 1 to 5 active goals. All six are required even when initially blank.
Backstory stays outside automatic dynamic updates. Completed and abandoned
goals are kept and new goals get ids `hypnosis-N`. The write is the ordinary NPC edit with
`expected_profile_hash`, so the previous profile is stored in
`core_npc_profile_revision` in the same transaction, and an edit made while
the model answered refuses it (`changed_meanwhile`). A locked profile is
refused (`profile_locked`), as is a second Hypnosis of the same NPC still
waiting for the model (`in_progress`). The model call is bounded at 90 s, under
the game's 120 s wait. The save, a second profile-lock check (a lock set while
the model answered refuses it) and the Undo witness happen in one transaction
holding the NPC row's write lock, so the Undo token always names this save.
`NpcHypnosisRequest` maps the request to its status and answer.

The answer (`npc.hypnosis.result`) carries `changed`, `fields`, `shadowed`
(Hypnosis fields a dynamic profile currently shows its own evolved value
for) and `undo`: `revision_id`, `expected_revision` and
`expected_profile_hash`. `npc.hypnosis.undo` sends those back with the same
target (`revision_id` must equal `expected_revision`) and restores the profile through `EntityEditor::restoreNpcProfile()`,
refused when anything changed since (`changed_meanwhile`), when the profile
is locked, or when the revision is gone (`nothing_to_undo`). Health reports
the route as `server.capabilities.npc_hypnosis`.

## Current state

The current state is read from `Npc.extended_data.state`; every key is always
returned, empty when missing:

```json
{
  "state": {
    "equipment": { "slots": { "armor": "Pure Tavern Clothes" }, "weapons": [] },
    "activity": "Idle",
    "condition": { "health": "Near full health", "magicka": "Strong", "stamina": "Well-rested" },
    "spells": []
  }
}
```

`state` is a copy of game state, so it lives in `extended_data` (the key names
are in `NpcDataKeys`); `metadata` keeps only what the server decides, such as
`active`.

`NpcGameState::record()` is the writer. After a dialogue line to an NPC is
admitted, it stores the checked readings that line carries for that NPC (see
the observations below) in one `UPDATE` (`NpcDAO::storeGameState()`):

- `extended_data.inventory`: `{actor: {rid}, items: [{name, count, equipped}], gold, truncated, gamets}`.
- `state.equipment`: the equipped items, filed under a body slot (`body`,
  `head`, `hands`, `feet`, `shield`, ...) from the item's `wear_slots`; an
  equipped item without slots but with a base form is a weapon, one without
  either is filed as `other`.
- `state.condition`: the listener's condition words from `describe()`.
- `state.level` and `state.skills` (`{skill: {base?, current?}}`).
- `state.known_spells`: `{complete, names}`. It is not `state.spells`, which
  goes into every prompt of the NPC.
- `state.gamets`: when the readings were taken.

A reading the line does not carry leaves that part as it was; other
`extended_data` keys, `state.activity` and `state.spells` are never written.
`state` and `inventory` follow the playthrough like the other runtime keys
(`PlaythroughDAO`). A failure to store is logged and never stops the line.

`InventoryObservation` checks the `listener_inventory` a `dialogue.request`
carries (the listener's items, gold and `truncated` flag, read by the DLL when
the player spoke) and returns its canonical form. It is
a value check; `NpcGameState` stores the checked copy as described above. While a valid snapshot is in the prompt, `PromptManager` leaves the
stored `equipment` out of `<character>`.

`ConditionObservation` checks the `condition_snapshot` a `dialogue.request`
carries (the player's health and stamina and the listener's health, stamina
and magicka, each as `current` and `max`, read by the DLL when the player
spoke) and returns its canonical form. `describe()` turns one actor's values into words by share of the maximum,
limited to 0..1 for the words only:

| Share | Health | Stamina | Magicka |
| --- | --- | --- | --- |
| at least 75% | near full | little exertion | strong |
| at least 50% | wounded | winded | middling |
| at least 25% | badly wounded | exhausted | low |
| below 25% | critically low | spent | nearly depleted |

A value the snapshot does not hold is unknown and gets no word. The prompt
never uses the stored `state.condition`: `ContextManager` replaces the
profile copy's `condition` with these words, or with nothing, on every
dialogue, including NPC-to-NPC lines and lines without a snapshot. The words
are stored in `state.condition` only for the NPC editor.


## Live NPC skills in typed dialogue

A direct typed turn can include the selected NPC's live Skyrim level and up to
18 skill readings. Each reading labels base and current separately; equal ones
are written once, and Novice skills with equal readings share one closing line
with their range ("All other skills" only when every skill was read). A missing
measurement is unknown. Zero, fractions and values above 100 are valid. The
bands are Novice below 25, Apprentice from 25, Adept from 50, Expert from 75,
and Master from 100. The labels do not explain why values differ or establish
trainer eligibility, crafting effectiveness, spell knowledge or item ownership.
Existing condition context and authored Expertise remain available. The
`character.listener_skills` prompt exclusion leaves out only this message; the
turn stays private and admission and Oghma routing are unchanged.

The server strips the snapshot before request hooks and stores no raw copy;
`NpcGameState` keeps only the checked level and skill values in `state`.
Only the original admitted NPC's main prompt receives the readings after prompt
hooks run. Full prompt replay and outbound payload logging are disabled for
that call. The selected provider receives the readings, and spoken answers
follow normal history and memory handling.

Capture requires a current load and Skyrim's main thread. The client emits
skills for typed dialogue only. Voice dialogue works through its existing path
while a safe unpaused push-to-talk capture route is unresolved. Stage the
compatible server first and roll back the client first. An older server can
store a field it does not recognize.

## Idle bored line instruction

`NpcBoredInstruction` makes the one Director model call behind an idle NPC's bored line
(`dialogue.npc_bored`). It sends the chosen NPC's name, the
profile fields a companion comment uses as dialogue shows them, the scene and the recent history, and asks for `character`, `listener` and `instruction`
(`BoredInstructionParser`, strict schema). The NPC's exact name and `player` are the only allowed
values; a different actor or listener, an empty, multi-line or over-300-character instruction, a failure
or a cancellation returns null, and the caller then says nothing. It is never retried.

## Silent game line voice

`SilentLineVoice` speaks game dialogue lines that have no voice file (mostly mod dialogue) with the speaking
NPC's own voice: the connector, voice and filter its AI lines use (`NpcVoice`, `Npc::findVoiceId()`,
`Npc::findVoiceFilter()`, synthesized through `NpcDialogueAudio`). It runs only when `npc.silent_voice` is on.
The game decides which lines are silent: it sends only lines for which no voice file exists, loose or in an
archive, so a voiced line is never voiced again. The game uses three POST routes (`api/v1/npc-voice/silent.php`):

| Route | When | Answer |
| --- | --- | --- |
| `npc-voice/silent-prefetch` | The dialogue menu lists choices whose NPC replies are silent, or (scope `menu_and_scenes`) a silent scene line began. Body: `session_id`, `chain_id`, `lines` (up to 12 of `{speaker_rid, text}`, text up to 500 characters). | 202 at once: `enabled`, `scope`, `cold_wait_ms`, `hold_next_choice` and one item per line (`ready` with `audio_file`, `text`, `duration_ms`; `queued`; `missing`; or `skipped` with a reason). The missing lines are then made one at a time after the answer. |
| `npc-voice/silent-line` | A silent line began. Body: `session_id`, `speaker_rid`, `text`. | 200: the same settings and `ready`, `queued`, `missing` or `skipped`. It never synthesizes. |
| `npc-voice/silent-cancel` | The conversation ends. Body: `session_id`, `chain_id`. | 200 `cancelled`. |

- The session must be the server's active load session, or the answer is 409 `inactive_session`.
- The speaker is resolved from its runtime ID by the server. A speaker the server does not know, or one with no voice connector, is `skipped` (`unknown_speaker`, `voice_unavailable`); the player is `not_an_npc`.
- A bracketed note at either end of a line, such as `(whispers)`, is not spoken.
- The index lives in `cache/silent-voice` (`line-*.json` per line and voice, `session-*.json` per load session); the audio is in the shared audio cache.

## Dialogue-menu player voice

`PlayerMenuVoice` speaks the choice the player picks in the vanilla dialogue menu with the player's TTS
voice (connector, voice, provider options and voice filter of Speak my lines). It runs only when both
`player.tts` and `player.menu_voice` are on. The game uses three POST routes (`api/v1/player-voice/menu.php`):

| Route | When | Answer |
| --- | --- | --- |
| `player-voice/menu-prefetch` | The menu opens or its list changes. Body: `session_id`, `chain_id` (one per menu opening), `lines` (up to 12 choices of up to 300 characters, in menu order). | 202 at once: `enabled`, `wait`, `cold_wait_ms` and one item per line (`ready` with `audio_file`, `queued`, `missing` or `skipped` with a reason). The missing lines are then made one at a time after the answer. |
| `player-voice/menu-line` | The player clicks a choice. Body: `session_id`, `text`. | 200: the same settings and `ready` (`audio_file` under `/cache/audio/`, the spoken `text` for lip sync and `duration_ms`), `queued`, `missing` or `skipped`. It never synthesizes, so it is safe on the game's ordered request queue. |
| `player-voice/menu-cancel` | The menu closes. Body: `session_id`, `chain_id`. | 200 `cancelled`. Preparation stops before its next line. |

- The session must be the server's active load session, or the answer is 409 `inactive_session`; the playthrough is never taken from the request.
- Tags such as `(Persuade)`, `[Intimidate]`, `(25 gold)` or `<Alias=…>` at either end are removed before speaking; a choice left without letters or digits is not voiced. Back and Never mind choices are never voiced, and Goodbye choices only with `player.menu_voice_skip_goodbye` off.
- `player.menu_voice_mode` `in_character` rewords the line with `PlayerRespeech` (its model route, background, speech style and wording, without needing `player.respeech`). A failed rewording is spoken as written. The menu text, history and subtitles always keep the original.
- `cache/menu-voice/line-*.json` maps a line in one voice and wording to its audio file, so a line made once is reused in every later conversation and playthrough until the voice, provider options, filter or rewording inputs change. `session-*.json` holds the current chain, its queue and the prefetch count of the last minute (at most 30 per session); files untouched for a day are removed.
- A changed voice sample under the same voice ID keeps the earlier menu audio until `cache/menu-voice` is cleared.

## Speech expression

`SpeechExpression::resolve($mood, $intensity)` turns the mood and `emotion_intensity` a dialogue model gave a
line into the facial expression the game can show: `name` (game expression), `emotion` (one of `happy`, `sad`,
`angry`, `fearful`, `surprised`, `puzzled`, `disgusted`, `neutral`), `intensity` (0 to 1), `strength` (for the
expression override) and `clear_on_end`. It returns null for an empty or unknown mood. `api/v1/dialogue/request.php`
sends the result as `speech.expression`. Add new mood words to its `MOODS`
table; a cap there keeps sly moods (`sarcastic`, `smug`) to a smirk.
