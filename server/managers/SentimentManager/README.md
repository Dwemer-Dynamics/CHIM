# SentimentManager: sentiments

CHIM's sentiment system, ported from the sentiments proof of concept and on by default. Phase 1 learns
**NPC → player** only. Between NPCs, only the start feelings from the NPCs' bio seeds are stored (see
[Bio seeds](#bio-seeds-npc--npc-start)); learning between NPCs (Phase 2) is not built yet.

Each directed pair has a vector of 17 independent feelings, 0 to 100: Love, Affection, Desire, Trust, Respect,
Gratitude, Loyalty, Protectiveness, Admiration, Submission, Rivalry, Fear, Distrust, Resentment, Hate, Contempt
and Jealousy. A decision model scores how each piece of history moves every feeling; `SentimentClassifier`
turns the vector, plus explicit evidence, into labels such as "Close Ally", "Competitive Rival" or "Bedmate".

## Switches

| Setting | Scope | Default | Meaning |
| --- | --- | --- | --- |
| `sentiments.enabled` | Global, profile, NPC | on | The worker learns the NPC's feelings toward the player, and its labels reach the dialogue prompt. |
| `sentiments.connector_id` | Global | empty | Decision connector of the worker. Empty uses `llm.decisions_connector_id`; 0 is Off. A chat connector is never used. |

## Settings

Read by `SentimentParameters::forCharacter()` (the NPC's own value, else its profile's, NPC defaults, then Global) and
shown on the NPC page as **Effective settings**. They change no request body, so a recalculation after a change is
answered from the reply cache.

| Setting | Scope | Default | Meaning |
| --- | --- | --- | --- |
| `sentiments.reaction_strength` | every | 4.0 | Multiplier of the first interaction; later ones divide it by `sqrt(n + 1)`. New evaluations only; recalculate for the past. |
| `sentiments.min_reaction` | every | 0.9 | The multiplier never falls below this. New evaluations only. |
| `sentiments.fade_days` | every | 90 | In-game days to fade to zero without contact; 0 never fades. Applies at once (computed from the anchor). |
| `sentiments.prompt_min_feeling` | every | 15 | Feelings below this stay out of the prompt. |
| `sentiments.prompt_feelings` | every | 5 | Strongest feelings named in the prompt; 0 names only the labels. |
| `sentiments.evaluations_per_pass` | Global | 20 | Model requests of one NPC per worker run (cached answers do not count). |
| `sentiments.requests_per_hour` | Global | 200 | Model requests of the worker in any hour (rows of `decision.worker.sentiments` in `core_llm_request_log`), recalculations included; 0 = no limit. |
| `sentiments.backfill` | Global | `all` | Where an NPC never evaluated starts: `all` (whole history), `days` (the last `backfill_days`), `now`. |
| `sentiments.backfill_days` | Global | 30 | Days read with `backfill` = `days`. |

`SentimentParameters` also carries combat strength, combat recovery, the repeated-diary weight and the Hirer fade
(today the POC constants). To make one of them a setting, add the ConfigManager key, read it in `forCharacter()` and
list it in `settings.js`; `SentimentRules`, `SentimentEngine` and `classifier()` already take it from the object. A
threshold sensitivity slider would scale `SentimentClassifier::DEFAULT_THRESHOLDS` in `classifier()` the same way.

## Pieces

| Class | Role |
| --- | --- |
| `SentimentClassifier` | Labels from a vector and evidence records (the POC's `classifyWithStrength()`; its divergent `classify()` was not ported). Pure. |
| `SentimentRules` | Arithmetic: score deltas, reaction multiplier, combat, combat recovery, silence decay. Pure. |
| `SentimentQuestions` | The decision questions and states (the POC's texts) and reading the answers. |
| `SentimentEvaluator` | Asks `DecisionModelDriver::askMany()` with the decision reply cache in front. |
| `SentimentSources` | Turns one NPC's events and diary entries into ordered items. |
| `SentimentEngine` | Advances the stored state item by item. |
| `SentimentParameters` | The tunable numbers of one NPC, from its settings, with the POC constants as defaults. |
| `SentimentManager` | Reads the current feelings for the prompt and the editor; the backfill start. |
| `SentimentRecalculation` | Estimates and queues a recalculation. |
| `SentimentSeeds` | Writes the NPC → NPC start states from bio seeds (`core_npc.sentiments`). |
| `SentimentReport` | Replays one NPC's history step by step and renders the detailed HTML report (script and editor). |
| `workers/Sentiments/SentimentWorker` | The `sentiments` background worker. |

## What is read

All through CHIM DAOs, for the active playthrough only, after the pair's cursor:

- `ContextEventDAO::findSentimentSources()`: spoken `dialogue`, `menu_dialogue` and `bgl.conversation` lines
  the NPC said or heard, its `bgl.thought` events, and `npc.action` `combat_start` / `items_transferred` where it is
  actor or target. Barks, greetings, companion comments, pending or cancelled lines and short-lived events are left out.
- `RequestedDiaryDAO::findWrittenAfter()`: written `core_npc_diary` entries of every source (not the `core_memory` copies).
- The player's name as CHIM names the player (`SentimentManager::playerNamesFor()`, `PlayerName::forSave()`): the
  configured `player_name`, else the character name the game reported for that save. The generic words the DLL writes
  ("the player") count as a mention of the player and are replaced by that name, as `PlayerName::substitute()` does in
  prompts. While no name is known, only those words mark a diary or thought as being about the player.
- The NPC's name from `core_npc`.
- Game time in CHIM units: `WorldManager::GAMETS_PER_DAY` per in-game day (the POC read gamets as seconds).

Items:

| Item | Source | Model | Effect |
| --- | --- | --- | --- |
| chain | lines sharing `chain_id` with at least one NPC → player line | 17 scores + Enthralled | The NPC's lines to the player are judged together; the other lines are context only. |
| reflection | a diary entry or thought that names the player | 17 scores + 14 diary evidence questions | Private feelings; a reflection within one in-game day of the previous one counts half. Attitude labels need two consecutive entries. |
| combat | `combat_start`, NPC actor, player target | friendly or hostile | Hostile: +Distrust, Resentment, Hate, Contempt, −Trust and Foe evidence; friendly: +Rivalry. |
| transfer | trade or gold between the NPC and the player | none | Transactional evidence. |

A chain is evaluated only once its last line is at least 120 seconds old, so a running conversation is judged
whole. Feelings fade linearly to zero over `fade_days` (90) in-game days without contact (computed from the stored
anchor, so nothing is written while nothing happens).

An NPC never evaluated starts where `backfill` says. With `days` or `now` the worker stores a first snapshot at once,
with a zero vector and the cursor on the newest event at or before the start (`ContextEventDAO::findLatestEventAtOrBefore()`);
`state.start` keeps that point for recalculations.

## Bio seeds: NPC → NPC start

An NPC's bio seed (`core_npc.sentiments`, a `chim-sentiment-seed-1` document checked by
`NpcProfileValues::validateSentimentSeed()`) holds its authored start feelings toward other named NPCs. It never
names the player, so NPC → player feelings still start empty and are only learned. The bundled bios, CSV imports
and biography templates fill it.

`SentimentSeeds` turns each seed target into an NPC → NPC row (`target_kind = 'npc'`) of `core_npc_sentiment_snapshot`:

- **Used:** the 17-feeling vector, unchanged, as the engine anchor; the Context or History evidence records,
  unchanged and without a game time (so they never fade); the labels the classifier gives them with the NPC's
  thresholds; the relation text, the target's name and a digest of the target (in `state.seed`). Interactions start at 0.
- **Not used:** the note, best and worst texts (they stay in the seed), and every target whose name is not the
  canonical name of exactly one other NPC (compared without case): unknown, ambiguous and self names start nothing.

It runs when an NPC is registered (`npc.add`), in the active save, for the NPC's own seed and for every seed that
names it, while `sentiments.enabled` is on for the seed's NPC. A seed-only row is replaced when its target changes in
the seed and removed when the target leaves it. A snapshot must name a cursor, so the rows sit on the save's oldest
event: loading an older save keeps them, and a save with no event yet gets them at the next registration. Nothing
learns between NPCs yet, so seeded feelings do not fade or change, and they are not in the dialogue prompt.

The NPC → player worker, prompt, report and recalculation read and write only `target_kind = 'player'` rows, so they
never see these.

## Storage

- `core_npc_sentiment_snapshot` (release baseline, mapped read-only by
  `AbstractNpcSentimentSnapshot`, written by `NpcSentimentDAO::append()`, read through `NpcSentiment`): one row per
  worker run that moved a pair, with the engine state, the vector, the labels and the cursor. The newest 50 rows of
  a pair are kept. `cursor_event_id` and `cursor_diary_id` cascade: a load that deletes newer events removes the
  snapshots built on them and the worker resumes from the newest surviving one. `target_kind` / `target_character_id`
  are also used by the seeded NPC → NPC rows.
- `core_npc_sentiment_recalculation` (release baseline, mapped read-only by
  `AbstractNpcSentimentRecalculation`, owned by `NpcSentimentRecalculationDAO`): one pending recalculation per pair,
  with its own engine state and progress. Its cursor columns are `ON DELETE SET NULL`: when a load removes them the
  worker starts the job over from `state.start`.
- `tmp_sentiment_decision_cache` (release baseline, owned by `SentimentDecisionCacheDAO`, not a `core_` table):
  checked answers keyed by the SHA-256 of the request body (model, state and questions), as the POC keyed its cache
  files. A hit makes no request, no `core_llm_request_log` row and no cost. The cache is permanent: entries never
  expire, and any change to the prompt or the model is a miss.

## Requests and cost

The worker spends at most `evaluations_per_pass` requests on one NPC per run and stays idle
(`hourly_request_budget_used`) once `requests_per_hour` rows were logged in the last hour; a unit stops mid-way
when the budget runs out and keeps its progress. Cached answers count for neither.

A cache miss goes through `DecisionModelDriver::askMany()`, which logs it in `core_llm_request_log` with purpose
`decision.worker.sentiments` (background priority in `ModelSlot`) and, since this change, the provider's usage:
`input_tokens`/`output_tokens` become `prompt_tokens`/`completion_tokens`/`total_tokens` and `cost` is stored, so the
usual CHIM cost views count it. Every other decision request now records its cost too. A request is limited by the
model's request cap (16 KB); the engine first drops context lines, then shortens the text.

## Prompt

For the player's line to an enabled NPC, `api/v1/dialogue/request.php` adds one private, ephemeral user message
(right after the existing attitude message) with the labels and the `prompt_feelings` (5) strongest feelings of at
least `prompt_min_feeling` (15), faded to the request's game time with the NPC's fade time. Nothing is added when the NPC has no snapshot or nothing to say.

## UI

`GET /edit/playthrough/{playthrough}/sentiments/{source}/player` (capability `player_sentiments`)
returns `enabled`, `settings` (the effective values), `recalculation` (a pending job's progress, or null),
`status` (`learned` or `none`), the vector, the labels without evidence text, the evaluation count and up to 12
earlier vectors, plus `fade` (`SentimentReport::fade()`): the vector and labels at the last evaluation (the last
interaction, with the player present) and now (the newest event of the save), the game time between them, the
share of the NPC's Fade Time it used (`faded_percent`) and `fade_days`. The card draws a faded feeling as a pale bar
of its old value behind the current one with "old→now", and a line with the time apart, the percentage and the old
labels when they differ. The NPC page shows it as **Feelings Toward The Player** in Sentiments. The same answer's
`toward_npcs` (each other NPC's newest row: target, relation, seeded, evaluations, vector and labels without evidence
text) is shown below it as **Feelings Toward Others (Seeded)**. The switch is
**Sentiments** in the NPC's General tab (Memory & Behaviour) and in Global and profile settings; the model
is **Sentiments Model** with the other decision connectors.

## Recalculating

From the UI: **Recalculate** on Feelings Toward The Player. `GET .../player-recalculation` (capability
`sentiments_recalculation`) counts the items a replay would evaluate without asking a model (an upper bound of its
requests) and the hourly budget left; the page asks for confirmation; `POST {"confirm": true}` queues the job and
`DELETE` cancels it, both same-origin with `X-Chim-Request: sentiments-recalculation`. The worker runs
jobs before ordinary units, from where the pair's history starts, with the current settings, within the same budget.
While a job waits its NPC is not evaluated the ordinary way and the old snapshots answer; when it catches up,
`NpcSentimentRecalculationDAO::finish()` replaces the snapshots with the result and deletes the job in one
transaction.

## Detailed report

**Detailed Report** on Feelings Toward The Player opens the step-by-step replay in a new browser tab.
`GET .../player-report` (capability `sentiments_report`) answers a self-contained HTML page (no script,
every text escaped, `Content-Security-Policy: default-src 'none'`). It replays from where the pair's history starts
with the NPC's current settings, answering **only from the reply cache** (`SentimentEvaluator` cache-only mode,
`SentimentNotCached`): it costs nothing and, with unchanged settings, ends where the learned feelings are. When the
cache lacks an answer the page stops there and `X-Chim-Sentiment-Uncached` counts what follows; the page then asks
whether to ask the model for it. `POST {"confirm": true}` (same-origin, `X-Chim-Request:
sentiments-report`) also asks the decision model, within the hourly budget and at most
`EntityEditor::REPORT_MAX_REQUESTS` (60) requests, and stores only the request log and the cache.

Like the proof of concept's "before last silence decay" card, a complete replay shows **Fading Since The Last
Interaction**: each feeling at the last interaction beside its value now (faded to the newest event of the save with
the NPC's Fade Time), the difference, the time apart, how far the fade has gone and the labels then and now. A replay
that stopped early does not show it. `tests/sentiments-recalculate.php` prints the same "Now, … after the last
interaction" line.

## Recalculating from a shell

`php tests/sentiments-recalculate.php --from=<NPC> [--to=player]` replays a save from the start with the same
pieces and the same decision connector, prints and reports every step, and with `--write` replaces the stored
snapshots. See [tests/README.md](../../tests/README.md#sentiments-recalculatephp).

## Phase 2 (not built): NPC → NPC

1. **Pairs.** The worker also evaluates chains whose evaluated lines go from an enabled NPC to another NPC
   (`by_npc` and a resolved NPC listener), and reflections naming another NPC, writing `target_kind = 'npc'` rows.
   `SentimentSources` already keeps the listener of each line; the engine state is per pair, so the unit becomes
   (source, target). Mentions of NPCs in diaries need a stricter match than the POC's regex (full names, aliases
   from `core_npc_actor`, no short names).
2. **Vanilla seed.** Bio seeds already start the NPC → NPC rows (see Bio seeds); learning would continue
   from them, from their cursor on the save's oldest event. The first time an NPC speaks to another NPC (typically in Multichat) the server asks the game,
   through `GameRpc`, for `GetRelationshipRank`, `GetFactionRank` of shared factions, `HasFamilyRelationship`,
   `HasAssociation` (spouse, courting, sibling) and whether one is the other's follower, and turns them into a start
   vector and evidence (for example rank 4 "Lover" → Love 60, Affection 50; rank 1 "Friend" → Affection 30, Trust 25;
   rank −4 "Archnemesis" → Hate 60; family → `Familial` evidence; shared faction → `Colleague`). This needs a new
   server route and a client change (a `GameRpc` method in the DLL) in the same PR.
3. **Cost.** NPC → NPC chains are many more; keep the cache and add a per-hour budget like `bgl.budget.calls_per_hour`.
