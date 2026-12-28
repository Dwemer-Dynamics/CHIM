# Workers

Background jobs that need no player interaction, such as building NPC
memories. The supervisor (`bin/worker-supervisor.php`) launches them; each run
does a bounded amount of work and exits.

## Rules every worker follows

1. **One run, bounded work.** A run handles at most `--max-units` units or
   `--max-seconds` seconds, then exits. It never loops or sleeps; repeating is
   the supervisor's job.
2. **Progress comes from the data.** A worker keeps no cursor of its own. Each
   run compares its sources with what it already produced and does only what
   is missing, so running twice, or stopping halfway, leaves the database as
   one complete run would.
3. **Results are written once.** A result is written at the end of its unit,
   in one short statement or transaction, under a condition that rejects
   duplicates (a unique key, or "only if nothing changed meanwhile"). If a
   save was loaded while an LLM was answering, the answer is discarded.
4. **One run per unit.** Units are locked with PostgreSQL advisory locks
   (`WorkerUnit::tryLock()`), so the same LLM call is never paid for twice. A
   crashed run releases its locks when its connection closes.
5. **No work, no cost.** Without new source data nothing is pending, so no LLM
   is called.
6. **Failures wait.** A failing unit is recorded in `core_worker_unit` and is
   retried after 1, 2, 4… minutes, up to one hour. That table only slows
   retries down: deleting it changes no result.
7. **Results follow the timeline.** Everything a worker produces carries its
   `playthrough_id` and game time, and loading a save at T deletes what comes
   after T (or restores it with the NPC row). The worker then redoes what is
   missing.
8. **Capture, call, publish.** The four memory workers read a unit's inputs
   together with the timeline control values, the control revision and the
   active playthrough (`Playthrough::captureWorkerControl()`, one short
   shared-control transaction), call the LLM or MiniMe with no transaction
   or row lock open (only the worker's own advisory session lock), and write
   the result, and any `core_worker_unit` clear or failure, only inside
   `Playthrough::withCurrentWorkerCapture()`. That requires the same active
   playthrough and the exact control revision, so any save, load or switch
   since the capture makes the result stale. Each unit's
   inputs are compared again under the same locks before the write. A stale
   result is dropped, never recorded as a failure, never retried under the
   newer load, and the run stops; the next run recomputes. The LLM call may
   still finish (and cost) after a load; only its publication is prevented.

## Command

```text
php bin/worker.php list
php bin/worker.php <name> --check
php bin/worker.php <name> [--max-units=N] [--max-seconds=S]
```

`--check` counts the pending units without calling an LLM or writing
anything. A run prints one JSON line:

```json
{"worker":"middle-term","status":"more_pending","units_done":1,"units_skipped":0,"units_failed":0,"units_pending":4,"duration_ms":8123,"errors":[]}
```

| Exit code | Status | Meaning |
|---|---|---|
| 0 | `done` | Nothing is left. |
| 3 | `more_pending` | Work is left: run again soon. `--check` also exits 3 when work is pending. |
| 4 | `idle` | Nothing could be done now: disabled, no connector, no active playthrough, locked, or waiting to retry. The JSON has a `reason` when the run could not start. |
| 1 | `failed` | The run itself failed (unknown worker, database down). |

Defaults: `--max-units=1`, `--max-seconds=120`. The time limit only stops
starting new units. Errors are also logged through `Chim\Lib\Logger`.
The supervisor journals each child's outcome (`worker.failed` / `worker.recovered`) and
marks its children with `CHIM_WORKER_SUPERVISED=1`; a run started any other way (cron, by
hand) journals its own outcome.

In PHP a worker implements `WorkerInterface` (`name()`, `description()`,
`pendingUnits()`, `run(WorkerLimits): WorkerReport`) and is listed in
`WorkerRegistry`. Enabled server plugins add their own workers, listed
after the core ones as `<plugin id>:<name>`. LLM calls go through `TextCompletion`; the default
`LlmTextCompletion` uses a connector ID and records every request in
`core_llm_request_log` with `purpose = worker.<name>`. Tests pass a scripted
completion instead.

## Supervisor

```text
php bin/worker-supervisor.php [--workers=a,b] [--idle-seconds=30] [--max-idle-seconds=300] [--max-seconds=120]
```

A long-running process, started like `bin/notify-server.php`, that runs
`bin/worker.php <name>` for one worker at a time, each as its own PHP process,
so a crash or a memory leak in a run never stops it. Without `--workers` it
runs every listed worker, the memory chain first (`memory-context`,
`memory-sources`, `memory-embedding`, `middle-term`), then the others.

`bin/chim-services.sh start|stop|restart|status` starts and stops the
supervisor together with `bin/notify-server.php` (output in `log/<name>.out`).

`WorkerScheduler` plans each worker's next run from how its last one ended:

- `more_pending`: again after 2 seconds;
- `done`, `idle` or `failed`: after `--idle-seconds`, doubled each time it
  again does nothing, up to `--max-idle-seconds`;
- a run that completed units makes every worker after it in the list due at
  once, so new memories are embedded and summarized without waiting.

Only one supervisor runs per installation (an `flock` on
`cache/worker-supervisor.lock`; a second one exits with code 2). It stops on
SIGTERM or Ctrl+C after the run in progress, and needs the `pcntl`
plugin. Every 30 seconds, and after every run, it writes
`cache/worker-supervisor.json` with each worker's last report and next run;
the status page (`ServerStatus`, group "Memories") reads it to show whether
the supervisor is alive, what is pending and which worker failed, together
with the memory LLM connectors and whether MiniMe answers `/embed` (that call
also makes MiniMe load its embedding model). Runs that did something or
failed are logged in `log/WorkerSupervisor.log`; quiet runs are not.

## `assistant`

Moves distro assistant turns through the DwemerDistro assistant (`AssistantRelay`): one unit is one open turn.
Each run makes one pass (submit queued turns to Core, finish those Core answered) and exits. While Core is still
working it reports `more_pending` without having produced anything (`WorkerReport::waiting`), so the supervisor
checks again two seconds later; the web and game routes wake it at once. It calls no LLM: Core runs the model.

## `plugin-events`

Delivers deferred plugin events (`dialogue.reply.completed`,
`game.event.recorded`, `npc.registered`, `playthrough.started`) from
`core_plugin_events`, oldest first. Each row is one event for one
plugin and one unit, locked with `WorkerUnit::tryLock()`. A delivered row
is deleted; a failed one waits 1, 2, 4… minutes (at most one hour) and is
given up after 5 failures, keeping its last error. Queuing an event
(`DatabaseEventQueue`) wakes the worker (`WorkerWake`), so it runs within
seconds instead of waiting out its idle backoff. See
CHIM [`client/docs/plugins/`](../../client/docs/plugins/README.md).

## `item-pictures`

Describes the item pictures the game sent for [item descriptions](../managers/VisionManager/README.md#item-descriptions)
with the default vision connector, so the game's upload never waits for the model. One unit is one queued picture in
`cache/item-pictures/`, oldest first, one at a time (`WorkerUnit::tryLock()` on the worker). A described, refused or
replaced picture is deleted; nothing is called for an item that got text meanwhile. A provider failure keeps the
picture and waits 1, 2, 4… minutes; a picture older than 24 hours is dropped. With `vision.items.enabled` off or no
vision connector the run is idle and the pictures wait. A deploy that adds this worker needs a supervisor restart,
because the supervisor reads the worker list only when it starts.

## `auto-portraits`

Draws [Auto NPC Portraits](../managers/VisionManager/README.md#auto-npc-portraits): one unit is one NPC whose
portrait is still the game's headshot and was never styled, favourites first, one per run. It shares the Soulgaze
gallery tool lock (busy: idle until later), is held to `vision.auto_portrait.per_hour` (over it: idle with
`hourly_cap`) and records a failing NPC in `core_worker_unit`. With the mode off, no tool or no key the run is idle.
A deploy that adds this worker needs a supervisor restart.

## `npc-schedule`

Checks [NPC schedules](../managers/ScheduleManager/README.md) for the active playthrough.
One unit covers one bounded batch. The supervisor polls active schedules on its pending interval.
It checks for a new load every ten idle seconds and wakes on editor changes.
Use the matching client, generated plugin and per-character journal migration.

## `npc-plan`

Advances [NPC plans](../managers/NpcPlanManager/README.md), the assistant's multi-step NPC errands, for the
active playthrough: one game clock reading per run, then up to 10 plans. It reports `more_pending` while any plan
is active or still holds a game task, so the supervisor polls it on the pending interval; it checks every ten idle
seconds and wakes when a plan is created or cancelled.

## `bgl-track`

Reads from the game the positions of Background Life NPCs whose newest one is
too old; it never calls an LLM. Package changes report positions for free, so
this worker only fills the gaps. An NPC is due when it has no sample, or when
its newest one is older than `bgl.track.max_age_hours` (observed) or
`bgl.track.drive_max_age_hours` (driven) of game time. An NPC with its own
`bgl.track.hourly` on is due after at most one of those game hours, and never
later than the age above. The age is measured against the
playthrough's newest context event. A unit is a batch of 20 due NPCs asked
for in one `bgl.position.get` call (5 second deadline).

NPCs off the roster whose schedule window the game runs now, or that are on a
travel they agreed to in conversation (`travel_to`), are read too, in
separate batches sent without the `roster` flag: at most one such batch of 20
per run, so each run asks the game at most once more. Each of those NPCs is
read at most every quarter game hour while travelling and every game hour
while staying, and only while its window is live; a game that has no actor
for one logs at INFO and the NPC waits like any failed unit.

A new sample carries the current game time, so a paused game costs nothing.
The answer is stored inside the save/load guard: after a save or load
meanwhile nothing is stored and the next run asks again. An NPC the game sends
no usable sample for waits like a failed unit (`npc:<character_id>`). Without
a connected game, or when the game does not answer in time (paused or in the
background), the run is `idle` and nothing is marked failed. One run
tracks at a time. The NPC editor's Update Location
(`POST /api/v1/bgl/position-refresh`) takes that same lock and asks for one
actor only, so it does not run beside this worker. See `managers/BglManager/README.md`.

## `bgl-life`

Writes the inner life of Background Life NPCs with the `bgl.llm_connector_id`
connector, else the large tasks model (idle while it is 0, or while `bgl.llm_enabled` is off, which keeps
due NPCs and queued Run now tasks for later). A unit is (NPC, slot), where the slot is
`floor(newest gamets / period)`: `bgl.standard.period_hours` (8) for standard
NPCs, 24 game hours for daily ones. A slot runs once; a paused game has no new
slot. An NPC whose newest position is `loaded` is near the player and waits.
Run now (`POST /api/v1/bgl/run`) queues a `manual_run` task that ignores the
period and the player's presence; manual runs go first. An explicit letter
(`POST /api/v1/bgl/letter`) queues a separate `letter` task with the same
priority and does not use up the scheduled slot. The letter stays stored for
the player. A missing required letter is an invalid run and leaves the task pending.

Each run reads the NPC's profile, latest Recollections (internally middle-term), last 3 thoughts
and diary entries, place, time and package, asks for JSON
`{thought, diary?, letter?{title, body}}` and stores it inside the save/load
guard: the run in `core_bgl_run`, the thought as a private `bgl.thought`
context event, the diary entry in `core_npc_diary` (source `background_life`) and a letter to the player
in `core_bgl_letter`. Only daily NPCs that are companions, and whose own
`bgl.letters` is on (it is on when unset), may write a letter; a detached
NPC never writes to the player. An explicit off is read again before publish,
so a letter the model already returned is not stored. An answer without a thought is stored as an
`invalid` run, the NPC waits like a failed unit and its slot stays open.
A companion's prompt also has its recent history (the dialogue history window,
by its `context.max_events`/`context.max_tokens`) and its open standing orders;
it answers `new_orders` and `done_orders`, kept as `core_bgl_task` rows of kind
`order`.
With `bgl.economy = simulate`, a standard NPC's inventory is read from the game
before the run and the model may propose one `work` or `sell`; `BglEconomy`
checks it and writes it to `core_bgl_ledger` (nothing changes in the game).
With `bgl.control = drive`, standard and daily NPCs alike may travel, return
home, find someone or stay (daily ones once a game day).
Guards: `bgl.budget.calls_per_hour` (60) for all BGL workers, and an NPC that
ran 6 times in 2 real minutes waits. See `managers/BglManager/README.md`.

## `bgl-letters`

Carries the letters the player writes to Background Life NPCs
(`POST /api/v1/bgl/letter/write`), with no LLM. A pass first lets every
collected letter whose `bgl.courier.delay_hours` passed reach its NPC
(`BglLetters::deliver`: a `received` receipt and, when the NPC still has Send
Letters on, a `letter` task for `bgl-life` to write back). Then it offers the
letters still waiting to the game in one `bgl.letter.collect` call, up to 20,
and stores `requested` and `collected` receipts from the answer. With no game,
a paused game or no answer it waits. When the game has no courier, the
courier failed, or it took longer than `bgl.courier.timeout_seconds`, the
letters are collected without it. The write route wakes the worker at once.
See `managers/BglManager/README.md`, "Letters from the player".

## NPC memory

Three layers, as in the old server:

```text
SOURCES (own tables)          LONG TERM                     RECOLLECTIONS
core_context_event ── memory-context (LLM) ──┐
diaries, thoughts, ── memory-sources (copy) ─┼─> core_memory ── middle-term (LLM) ──> core_npc.extended_data
letters                                      ┘      │                                  .middle_term_memory
                                                    └── memory-embedding (MiniMe) ──> core_memory.embedding_384 (minime-384)
```

### `memory-context`

Summarizes context events into long-term memories (the old `compact`).
Events after the last stored window are split by `ContextWindows`: a new
segment at every `location` event, at every 1000000-gamets time
bucket, and at 12000 estimated tokens; segments with fewer than
5 events join the next ones. A bucket change does not cut a conversation
whose last spoken line is under 30 game minutes old. A window is closed when
the next segment has started and it ended at least
416667 gamets before the newest event. Those three sizes are fixed.
Stored `memory.window.*` rows are ignored. Only spoken lines and
events without a dialogue status count.

A closed window in which nothing was said (no `dialogue`, `menu_dialogue` or
`bgl.conversation` line with text; barks in `ambient_dialogue` do not count),
such as NPCs moving around while the player slept, is not summarized: no LLM
is called and one marker row is stored instead, `source_type = context`,
`status = 'skipped'`, empty text and no characters. The marker closes the
window, so the next run continues after it, and loading an earlier save
deletes it like any memory. It is never recalled, embedded, edited, listed on
the Memories page or counted as an individual-memory window, and the next
window still gets the newest summarized window as its previous memory. Quest
lines of such a window are still stored as their own memory.

Every memory belongs to one NPC. The NPCs of a closed window are grouped by
the exact events each could see or hear, by the same rule as the individual
bank (`MemoryContextWorker::visibility()`: spoken lines by presence, actions,
locations and other switched types by presence or party, time skips for
everyone). Each group that heard something said is sent once, with only its
own events and recent memories every member remembers,
to the memory summary connector, with a `--- Conversation N: ... ---` line
before each conversation of the group's history: a spoken line starts one
after 30 game minutes of silence, or when none of its speaking or listening
NPCs spoke or listened in the conversation before. The summary writes one
episode per conversation and names the conversations each episode covers;
that episode's `character_ids` are then the NPCs present in those
conversations. The connector is a saved `memory.summary.llm_connector_id`
row, else the large background model (`ConfigManager::memorySummaryConnectorId()`).
At most 6 groups are sent per window, the ones that saw the most first; NPCs
past that get no memory of the window. A saved zero, or no row and no large
background model, leaves the run idle. The summary connector answers
1 to 12 episodes as JSON. Every member of the group gets its own copy of each
episode, stored as `source_type = context`,
`source_key = <first event id>-<last event id>`, with the member as
`owner_character_id` and the group as `character_ids`, so only that member
recalls it. An NPC that arrived late is in a different group and never owns
what was said before it came. Windows are stored in order, so the whole
playthrough is one unit lock and a failing window stops the run.

`memory.summary.enabled` (default true) switches new summaries off when it is
stored as `false`; a missing row counts as on. It is read fresh, with no lock,
when the run starts (idle while off) and again after each window is captured,
just before its LLM call, the first one included. Switching it off before any
call makes the run idle; switching it off later stops before the next paid
call: windows already stored stay, a call already sent finishes and is stored
normally, and the run reports what it did with the rest still pending. A failed
read in the loop is reported as a failure of `memory.summary.enabled` and stops
the run without a retry delay on the window. Waiting units and their retry
times are kept; nothing is cleaned up.

Both memory workers ask for five 0–10 ratings in the existing summary request.
The server weights personal stakes 30%, consequences 30%, emotional intensity
15%, relationship impact 20% and novelty 5%. It stores the result as a
single 0–1 importance value. Incomplete or invalid ratings fall back to the
older numeric importance field or 0.5. Existing memories keep their values.

New episodes use the known location of their cited conversations. If no
location is available there, the worker considers only events visible to
that group. Quest summaries use their own events and individual memories
use their visible batch. Conflicting locations leave the location unset.

For a numbered conversation, a bystander receives 75% of the participants'
score. Individual summaries use the NPC's biography.

The shared worker considers up to 96 recent active rows, keeping at most
16,000 characters of whole summaries known to the group. An individual bank
uses up to eight prior summaries within 4,000 characters. A follow-up can
link to an earlier summary already in that request.
The model must supply a unique excerpt from the NPC's own previous memory
and an exact new player line or action visible to the NPC, both at least 12
characters. The server requires two distinct shared topic words of at
least five characters after filtering common terms and participant names.
A commitment mentioned in both quotes can count once alongside a shared
topic, so a short oath can still be recognized. This check
can miss paraphrases and cannot prove the model's interpretation. NPC speech and recall events cannot
supply the player evidence. No extra completion or embedding is requested.

Each episode also carries an `emotion` (one of `Memory::EMOTIONS`, or empty),
an `importance` from 0 to 1 and a `type` (one of `Memory::TYPES`), which memory
search uses to order what it finds. They are read leniently: the emotion is
mapped onto the list with `Memory::emotionOf()` (a synonym such as `furious`
counts as `angry`) and any other word becomes empty, an unknown type becomes
`experience`, the importance is
kept between 0 and 1 and a missing one becomes 0.5, so a wrong field never
fails the window. A spoken line that stored its mood is sent as
`Speaker (to Listener) [mood]: text`, so the model can judge the emotion.

### `memory-sources`

Copies the entries of written sources into `core_memory`, without an LLM
(the old `PackIntoSummary(true)`). Each subsystem keeps its own table and
provides a `MemorySourceInterface` adapter, registered in
`MemorySourcesWorker::defaultSources()`. A diary or inner
thought is private (`owner_character_id` = its author); a letter is shared by
the characters it lists. Two exist: `npc_diary` (NPC diary entries of every
source in `core_npc_diary`, private to their author) and `bgl_letter` (Background Life letters,
shared by the NPCs they involve; the player is implied).

### Recollections

Keeps a running summary per NPC in `core_npc.extended_data.middle_term_memory`,
keyed by the gamets of the last memory it includes; the newest
`memory.middle_term.keep` are kept. Because it is part of the NPC row, `SaveState`
restores it on load.

An NPC is updated when it is active, recollections are enabled for it,
and it remembers at least `memory.middle_term.min_memories` memories newer than its
last summary (half that for the first one). A missing setting is on:

```text
COALESCE(npc.metadata.settings."memory.middle_term.enabled",
         profile.metadata.settings."memory.middle_term.enabled",
         npc defaults profile,
         global memory.middle_term.enabled, true)
```

The profile is the NPC's assigned profile, if any. Each level is read as
ConfigManager reads it: key spellings that trim and lowercase to the key, and
trimmed boolean words. An NPC remembers the shared memories that list it
and its own private ones. Up to 100 memories, with the previous summary, go to
the `memory.middle_term.llm_connector_id` connector. The new summary is written with
one `UPDATE` that only changes `middle_term_memory`, and only if the newest
key is still the one read before the LLM call. Connector `0` leaves the
worker idle and keeps the assignment. A stored `memory.middle_term.llm_enabled`
value is retired and ignored, including a stale `false`.

`MemoryManager::memoriesFor()` gives the dialogue the newest summary that does
not reach past the dialogue's game time, followed by the recalled long-term
memories (`managers/MemoryManager/README.md`).

### `memory-embedding`

Gives each long-term memory the installed MiniMe embedding that memory search
uses (`managers/MemoryManager/README.md`): 384 numbers stored as
`minime-384`, made from the memory's text and, when it has any, a `Tags:`
line with its tags. A text or tag edit meanwhile stores nothing. A memory is
pending while `embedding_384` is empty and `embedding_model` is either empty
or already `minime-384`. A row named for another model is not embedded again
and is not searched as `minime-384`.
Saved `memory.embedding.dimensions` and `memory.embedding.enabled` rows are
ignored. A unit is a batch of 50 memories, newest first. A memory MiniMe
cannot embed waits like any failed unit (`memory:<id>`) and ends the run.
Idle while MiniMe is off, before any memory is read and before any MiniMe
call; turned off during a run, it stops before the next memory and keeps the
stored vectors. A 768-number model is not used until one exists with a stable
name and storage kept apart from `minime-384`.

`memory-context` skips `memory.recall` context events: they are memories
recalled for a conversation, and summarizing them would copy them again.

### Settings (ConfigManager)

| Key | Default | Purpose |
|---|---|---|
| `memory.summary.enabled` | true | Turns `memory-context` summaries on; only a stored `false` turns them off. |
| `memory.middle_term.llm_connector_id` | empty (large tasks model) | Connector of `middle-term` (old `CORE_CONNECTOR_MEDIUMTERM`). `0` is off. |
| `memory.middle_term.min_memories` | 10 | New memories needed for the next summary. |
| `memory.middle_term.keep` | 5 | Summaries kept per NPC. |
| `memory.middle_term.enabled` | true | Recollections. Missing means on. An explicit false at global, NPC defaults, profile or NPC turns that level off. |

`memory.middle_term.enabled` can be set globally, on the NPC defaults
profile, in a profile's `metadata.settings` and in an NPC's
`metadata.settings`. The NPC's value wins, then the profile's, then the NPC
defaults profile, then the global value. A missing level is not an off.

`memory-context` reads its saved summary connector and the
`memory.summary.enabled` switch without locking them. The other workers read the global values above
(except the connectors) with `ConfigManager::getLocked()`, straight from
`core_config_setting` rather than the entity manager's cached setting, both
when they capture a unit and again inside its guarded publication; a value
changed meanwhile, by any connection, stores nothing. Within those
transactions the keys are held (advisory key lock shared, rows `FOR SHARE`),
so `ConfigManager::set()`, also of a key with no row yet, waits until the
publication commits.

### Timeline

- Loading a save at T deletes `core_memory` rows after T, together with the
  context events (`PlaythroughDAO`); a save at an earlier point does the same.
- The NPC's recollections are restored by `SaveState` with the rest of
  that playthrough's runtime. The `memory.middle_term.enabled` override is an
  NPC setting and stays as currently stored.
- Switching playthroughs parks each one's recollections and shows the
  ones that belong to the active playthrough. A playthrough seen for the
  first time starts without any.
- What each worker rechecks at publication: `middle-term` the exact actor
  endpoint it chose (key and owner; another body of the same NPC
  does not count), the NPC's name, profile, settings, stored summaries and
  cursor, every input memory's ID, time and text, and the global enabled,
  minimum and keep settings; `memory-context` every event of the window (all
  stored fields), the names, affinities and earlier episodes used; `memory-embedding`
  the memory row's playthrough and text, so a
  deleted memory is never recreated and an edited one gets no stale vector
  (that memory counts as skipped, not done, and the run stops);
  `memory-sources` that every entry names the captured playthrough and the
  source. Sources have no adapter yet; one added later must give stable
  source keys and be revalidated before it is registered.
- Recollections candidates need a current `core_npc_actor` link, checked
  before the candidate limit; it does not prove the actor is in the current
  load. The protocol-2 rule (a binding at the current load fence) was
  removed with the guarded registration (2026-11-06).

Not done yet: the individual memory banks of the old server (the table
already allows them through `owner_character_id`) and the source subsystems
themselves.

## `dynamic-biography`

Keeps each opted-in NPC's **dynamic profile**: evolved values of its selected
profile fields and a short "recent developments" text, in
`core_npc.extended_data.dynamic_biography`:

```json
{"text": "...", "profile": {"personality": "...", "goals": [{"id": "...", "status": "active", "text": "..."}]},
 "event_gamets": 0, "middle_term_key": 0, "updated_gamets": 0,
 "prompts": {"personality": 1234, "recent_developments": 1238}}
```

It uses `llm.background.large_connector_id`, else `llm.character_connector_id`
(idle without either). Authored columns of `core_npc` are never written: the
document is runtime data, so each playthrough keeps its own and a load
restores the one of the loaded moment. The backstory (`npc_static_bio`) is
never a field.

**Fields.** `personality`, `occupation`, `speechstyle`, `goals`, `core` and
`appearance`; the first four by default. The NPC's own
`metadata.dynamic_biography_fields` decides, else its profile level's
`biography.dynamic.fields`, else the NPC defaults profile's, else Global, else
the default (`NpcDynamicBiography::resolveFields()`). A stored retired
`skills` entry is dropped when read.

**When.** `biography.dynamic.enabled` is off by default. Once enabled,
an NPC takes part if it has a dynamic profile, its `lock_profile` is 0 and it is active
with an actor link. It has a dynamic profile when its own `dynamic_profile` is
1; when it is NULL ("Inherit") it follows `biography.dynamic.npc_default`: its
profile level, then the NPC defaults profile, then Global, else off; 0 is an
explicit No. The worker reads that in SQL as ConfigManager resolves it
(`SettingOverrideSql`), and the capture holds the profile, NPC defaults and
Global rows, so a change there during the model calls voids the publication.
`dynamic_profile` allows NULL, 0 or 1. New NPCs start on NULL. It is due when "Update profile now" queued it
(`core_npc_biography_request`), or when the NPC's recollections are newer than
`middle_term_key`, or at least `biography.dynamic.min_events` (30) events it
was present for came after `event_gamets`. Except for a queued request, at
least `biography.dynamic.min_interval_hours` (24) game hours must have passed
since `updated_gamets`. Any update also needs at least
`biography.dynamic.min_update_events` (5; 0 turns it off) new events, so a
newer summary alone does not make an NPC due, and "Update profile now" is
refused with `too_few_events` (a request queued before is dropped by the
worker without a model call). **Force update** queues the request with
`forced` set (`core_npc_biography_request.forced`), which skips that check; with few events the
events section then tells the model that little happened and to change only
what the lines show. Queued requests go first. The retired
`biography.dynamic.min_memories` is ignored when stored.

**Inputs**, captured once per update: the race, gender and class of its actor,
the current sheet (evolved values over
authored ones, the backstory marked fixed), the latest version of the NPC's recollections,
the NPC's events since `event_gamets` through `ContextManager::recentHistory()`
(at most `biography.dynamic.max_events`, 60, and
`biography.dynamic.max_event_tokens`, 4000; furniture, drawn or sheathed
weapons and hidden menu topics are left out),
how it feels about the player now (`SentimentManager::promptBlock()`, the
sentiment block dialogue uses; left out when Sentiments is off for
the NPC or nothing was learned yet) and the previous recent developments.

**A new text replaces the old one whole.** It describes who the NPC is today,
in the form of the authored text (its rules, lists, labels and example
phrases), and never tells what changed: that belongs in the recent
developments. So each text field's call shows the authored text as the form to
follow, on every update, and the last evolved text for facts only. A last text
that tells changes is left out when there is an authored one, since models copy
its wording; `UNCHANGED` then drops it and the authored text applies again. The common rules are in `templates/field-rules.txt`.
`ChangeWording` then looks for English sentences that compare with another time
("still", "no longer", "has softened"), except those the author wrote and
quoted phrases; when it finds any, one more call
(`templates/field-correction.txt`, same `request_id`) asks for the whole text
without them. The second answer is used when it is usable and tells fewer
changes, else the first one stays, so this check never fails an update.

**Automatic updates.** With Decisions enabled and a usable decision connector, one request
asks which selected fields have evidence of a lasting change. A field goes to its writer
at an update probability of 50% or higher. Skipped fields keep their values. Recent
developments always runs, even when every field is skipped. The same history, event
and summary markers advance only when the whole update is saved. Manual requests
bypass screening. The decision request omits repeated timestamps while preserving event
order and text. Field writers still receive the full timestamps. Disabled or unavailable
Decisions, a request over 16 KiB, a five-second timeout
or an invalid answer leave all eligible fields selected.

**Calls.** One model call per remaining field (`templates/field-<field>.txt`,
`request_id` `npc:<id>:<field>`), answering the whole new text or `UNCHANGED`.
Lengths are asked for in words; the stored limits are 1000 characters, `core`
300, `speechstyle` 2000 and `personality` 2500. A longer answer is cut at its
last whole sentence or line and logged, and only one over twice the limit, or
with nowhere to cut, is unusable. A part with no text yet
(`templates/field-empty.txt`) is written for the first time when the summary
and events show enough. Personality is asked for as three paragraphs of third-person prose: temperament and character, how
the NPC treats others, and what it values, wants and fears; its call gets
a larger answer budget (3000 tokens). Goals answer `{"ops": [...]}` with
`add`, `complete` and `abandon`; goals are never removed, at most five are
added and only active goals the sheet shows can change. An operation that
breaks those rules (an unknown or inactive id, an unknown op, an empty or too
long text, a sixth add or a full list) is skipped and logged, and the rest of
the update goes on; with no valid operation left goals count as `UNCHANGED`. One more call
(`templates/request.txt`, `npc:<id>:recent_developments`) writes the text, at
most 1500 characters; `UNCHANGED` keeps the previous note when nothing new
happened. The global switch is read again before each call;
turning it off stops the run with nothing written.

**All or nothing.** Any unusable answer throws: nothing is written and the
unit waits to retry (`core_worker_unit`). Otherwise one guarded transaction
inside `Playthrough::withCurrentWorkerCapture()` checks that the NPC, its
field selection, document, Recollections key and request state are exactly as
captured, copies the replaced document to `core_npc_dynamic_profile_history`
(per playthrough, the newest 10 per NPC are kept), writes the new document
with an `UPDATE` that also requires the flag and the unlocked profile, and
deletes the NPC's request. A save or load at game time T deletes that
playthrough's copies made after T; loads and playthrough switches drop every
queued request.

**Prompts kept.** `prompts` maps each call of the last update (each field
asked, and `recent_developments`) to its `core_llm_request_log` row, found by
purpose `worker.dynamic-biography` and correlation `npc:<id>:<call>` among the
rows written during that update. The log already keeps the whole messages and
the answer for this purpose and is not pruned, so nothing is copied; a revert
puts back the prompts of the restored version. A call the log did not record
is left out.

**Prompt and editor.** While the flag is 1 the prompt shows an evolved value
instead of the authored one for each field the NPC still selects, and the
text as `<recent_developments>` (`managers/PromptManager/README.md`). The NPC
editor shows both values and offers "Update profile now" and "Revert last
update" (`api/v1/editing/README.md`). "Update profile now" writes the wake
signal `cache/worker-wake/dynamic-biography`, which the supervisor turns into
an immediate run (`WorkerWake`, `WorkerScheduler::wake()`).

## Sentiments (trial)

The `sentiments` worker learns, for NPCs with `sentiments.enabled`, a 17-feeling vector toward the
player from their dialogue chains, diaries, thoughts, combat starts and trades. A unit is one NPC; it makes at
most `sentiments.evaluations_per_pass` (20) model requests per run with the decision connector
(`sentiments.connector_id`, else the Decisions connector; idle without one), behind a temporary reply
cache, and appends a snapshot only while its worker-control capture still holds. All its requests share
`sentiments.requests_per_hour` (200); when they are used up it reports idle
`hourly_request_budget_used`. Pending recalculations (`core_npc_sentiment_recalculation`) run before ordinary units. NPCs take turns: the least recently advanced (or never evaluated) NPC goes first, so one NPC's
long backlog does not hold the others back. See
[SentimentManager](../managers/SentimentManager/README.md).
