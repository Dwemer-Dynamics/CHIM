# NPC plans

An NPC plan is an errand the distro assistant writes for one NPC: up to 12 steps the NPC carries out in the
game, one after another, while the player keeps playing. For example: walk to the Bannered Mare, say "Drinks
are on me tonight!", stay an hour, walk to Dragonsreach, hand a guard a note, come back to the player and
follow them.

| File | Does |
|---|---|
| `NpcPlanValidator.php` | Checks the assistant's steps and resolves places; every refusal is a message the assistant reads. |
| `NpcPlanStore.php` | Reads and writes `core_npc_plan`. |
| `NpcPlanRunner.php` | Moves one plan forward from what the game reports. |
| `NpcPlans.php` | Create, report and cancel, for the assistant tools. |
| `../../workers/NpcPlan/NpcPlanWorker.php` | The `npc-plan` worker: one clock reading, then up to 10 plans or scripts per run. |
| `client/src/features/schedule/NpcPlanRpc.{h,cpp}` | The game side of `follow_player`, `approach`, `give` and a script's `sit`. |
| `NpcScriptValidator.php`, `NpcScriptInterpreter.php`, `NpcScripts.php`, `script-help.md`, `NpcScriptAsks.php`, `../../bin/npc-script-ask.php` | NPC scripts; see [NPC scripts](#npc-scripts). |
| `NpcScriptLibrary.php`, `NpcScriptTriggers.php` | Saved scripts and triggers; see [Saved scripts](#saved-scripts) and [Triggers](#triggers). |
| `client/src/features/script/ScriptRpc.{h,cpp}` | The game side of NPC scripts (`script.*`). |

## Assistant tools

Available on the web and in game (`AssistantTools`). `npc_plan`, `npc_script` and `npc_trigger` are one tool each
with an `action` argument: `npc_plan create {npc, ...}` below means `npc_plan` with `action: "create"` and those arguments.

- `npc_plan create {npc, steps[], replace?}`: stores the plan and wakes the worker. Answers the plan id and one
  sentence per step. Refused when no game load is active, the NPC is unknown or ambiguous, is not exactly one
  placed actor, already has an active plan (unless `replace`), or a step is not valid. A player follower is
  refused by the game at the first moving step other than an `approach` to the player (`player_teammate`), which
  ends the plan.
- `npc_plan status {plan_id | npc}`: the plan's status and each step's state, attempt and reason.
- `npc_plan cancel {plan_id | npc}`: ends the plan and lets its current game task go (now when the game answers,
  otherwise on the worker's next run).

## Steps

| Type | Fields | Done when |
|---|---|---|
| `travel` | `place` | The game reports the NPC loaded, on the Travel package and at the marker (schedule slot). |
| `stay` | `place`, `minutes` (1-2880) | Travels there first, then a timed Stay at the same marker is reported `stayed` and the clock passed its end. |
| `wait` | `minutes` (1-2880) | The game clock passed the end. The NPC goes about its own day. |
| `say` | `text` (1-300), `mode` `line` or `improvise` | `line`: `plugin.say` was taken and the words had time to be spoken. `improvise`: a short turn (up to 40 words) about the text was spoken. |
| `follow_player` | none | The CHIM Follow order applied (`CompanionOrders::queuePlanFollow`, up to 4096 units from the player) and held for 12 seconds. It is the player's own Follow: it stays after the plan and saves keep it. An order ended within those 12 seconds fails the step with `follow_not_held` (see below). |
| `approach` | `actor_name` (or `player`) | The NPC walked to within 300 units of the actor of that name nearest to it. An actor other than the player more than 1024 units from the NPC is refused (`target_too_far`): put a `travel` step to their place first. An NPC and target on two sides of a load door (one indoors, the other outside, in another building or not loaded) fail the step at once with `target_other_cell`: put a `travel` step to the target's place first. |
| `give` | `actor_name`, and `item` + `count` or `note {title, body}` | The NPC walked to within 350 units, then the recipient holds the item or the named note. Same 1024-unit limit as `approach`. |

`approach` and `give` do not replace an order the player (or a reply) gave the NPC: while it holds Wait, Sit,
Sleep, Follow Actor, or Follow when the walk is not to the player, the step is refused or fails with
`player_order_held`, and `on_fail` decides (by default a retry 10 game minutes later, then skip). The player's
Follow carries a walk to the player as it is.

`follow_player` gives the same CHIM Follow the player gives in dialogue, so it ends the same way: combat, a
scene or another quest taking the NPC releases it (`actor_taken_over`; the game log line
`companion_order_taken_over` names which). In an inn an ambient scene can pick up a patron within seconds, so the
step waits 12 seconds with the order held before it reports done; an order ended in that time fails the step
with `follow_not_held` and `on_fail` decides (by default a retry 10 game minutes later). A Follow taken over
after the step is done is not given again.

Places are names from the location catalogue: a game location with a usable marker, or a curated or player
place with its own position. An exact name wins; otherwise the one name that contains the text. Several
matches are refused with their names.

Every step also takes `on_fail` (`skip`, `abort` or `retry`), `retries` (0-3) and, for steps that move,
`timeout_minutes` of game time. Defaults: moving steps retry twice, then skip; `wait` and `say` skip.
Timeouts default to 360 game minutes for `travel` and `stay`, 60 for `approach` and `give`, 30 for
`follow_player`. A retry waits 10 game minutes first, so combat or a busy slot can end. A `player_teammate`
refusal ends the whole plan whatever `on_fail` says.

## How the worker runs a plan

- One clock reading per run (`ScheduleBroker::clock`), then each pending plan, least recently advanced first,
  under the schedule worker's advisory lock (`ScheduleWorker::LOCK_NAMESPACE/LOCK_SCHEDULE`).
- `travel` and `stay` use `schedule.task.apply/status/release` exactly as a destination task does. The token is
  `plan:<plan_id>:<step>:<attempt>` (`:stay` added for a Stay) and is written to the plan's `release` column
  before the call is sent; a step that ends lets it go before the next step starts.
- A daily schedule occurrence holding the NPC gives way: its token is released and the occurrence interrupted.
  The schedule worker starts no new occurrence for an NPC with an active plan, but still settles one already
  running. A pending destination task makes the plan wait.
- A retry starts the step over: a new token, the full marker list, a new improvised turn and new end times.
  A Stay's end is counted from when the Stay is sent, not from arrival.
- A fixed `say` is voiced inside the run, so a slow voice service holds the shared schedule lock meanwhile.
- `follow_player`, `approach` and `give` use `npc_plan.step.apply/status/release` (notify-server allows them
  for the newest game only, and the answer must repeat the load and token).
- An `approach` or `give` walk uses a plan-owned CHIM order package: Follow toward the player, Follow Actor toward
  an actor within 1024 units. The package stands a seated NPC up with its animation and walks it over. On the rig a
  seated NPC kept its seat under that order, so an NPC still seated 6 seconds into the walk also gets the game's
  own get-up package (`npc_plan_get_up`), asked for again every 3 seconds, on either walk route. On the rig,
  `KeepOffsetFromActor` and `PathToReference` did not move an NPC held by its own package. An actor farther
  away is refused at apply with `target_too_far` (a 2000-3500 unit `PlanApproach` walk never arrived on the rig).
  A walk whose order could not be queued or was not in effect 6 seconds after it was first queued, is walked by
  the `PlanApproach` script after a seated NPC was stood up by a plan-owned Follow order; that helper is asked for
  again only after the previous one returned.
- A plan-owned order is ended by the game itself on arrival, on failure and on `npc_plan.step.release` (done,
  timeout, cancel, retry), whatever the player's distance, also while it is still queued or waiting on its slot.
  Its refusal is not shown to the player, and saves do not keep it, so a load leaves no plan walk behind.
- Limit: `PlanApproach` cannot stop a `PathToReference` it already started (to the marker beside the target, or
  to the target itself, after the offset alone did not move the NPC). Release clears the offset; that path still
  runs until the NPC arrives or the path fails. No proven way to cancel a running `PathToReference` exists in this
  codebase.
- `say` is pushed under the plugin id `chim-npc-plan`; no plugin is installed with that id.
- Nothing is simulated for an NPC the game does not have loaded. A step that cannot finish runs into its timeout.
  The exception is an `approach` or `give` whose NPC and target are on two sides of a load door: the game fails it
  at once with `target_other_cell` (no plan walk crosses a door), so `on_fail` decides without waiting. One of them
  not loaded while the other is indoors counts as the other side of a door too.

## Saves and loads

A plan remembers the load session it last ran in and the game time it was made. After another load:

- the held game task is forgotten (the load dropped it);
- a load from before the plan was made marks it `rewound`;
- otherwise the first step finished after the loaded time, and every later step, run again.

A plan or script of an earlier load that has not moved for 2 minutes was left behind by a game that closed or went to
the main menu while it ran (the worker moves every active one while a game answers, and none without). The first
worker run of the next load ends it `cancelled` with reason `game_closed` (`NpcPlanStore::endStale`, through the same
finish and tidy-up path as Stop), so Running now and the 5-script cap are right again. A quick load inside a running
game still rewinds as above.

`core_npc_plan` rows go with their playthrough (foreign key and `PlaythroughDeleteDAO`).

## Statuses

Plan: `active`, `completed`, `failed`, `cancelled`, `rewound`. Step: `pending`, `active`, `completed`,
`skipped`, `failed`, with the last reason (for example `timeout`, `actor_busy`, `stay_unobserved`,
`target_not_found`, `player_order_held`, `say_not_delivered`).

Server log lines use the channel `NpcPlan` (`npc_plan_created`, `npc_plan_step_started`,
`npc_plan_dispatched`, `npc_plan_step_done`, `npc_plan_step_failed`, `npc_plan_rewound`, `npc_plan_ended`).
The game logs `npc_plan_step_applied`, `npc_plan_walk_ordered`, `npc_plan_walk_order_failed`, `npc_plan_stand_up`,
`npc_plan_stand_order_released`, `npc_plan_walk_issued`, `npc_plan_walk_helper_returned`, `npc_plan_step_handover`, `npc_plan_step_done` and
`npc_plan_step_failed`.

## NPC scripts

An NPC script is an open program the assistant writes: any Papyrus function, console lines and the plan steps above,
with variables, if/else, loops, waiting for a condition and several NPCs acting in parallel. For example: two NPCs walk
up to each other, start a brawl and stop when one is nearly beaten; a summoned guard walks to the player, speaks and
vanishes; an NPC dances until the player walks up. The language, its limits and examples are in [`script-help.md`](script-help.md),
which the assistant reads through `npc_script help`.

### Assistant tools

- `npc_script run {program, name?, actors?, cleanup?, replace?}`: checks the whole program, stores it and wakes the
  worker. Refusals name the node by its path (`program[2].then[0].args[1]: ...`).
- `npc_script status {script_id | name}`: status, each thread's place and wait, the variables and the script's log;
  with nothing, the playthrough's scripts.
- `npc_script cancel {script_id | name}`.
- `npc_script help {topic}`: `language`, `powers`, `papyrus` (about 25 common signatures), `examples`, `saved`, `triggers` or `share`.
- Saved scripts and triggers: see below.
- `papyrus_describe {script, function?}`: live signatures from the running game, mods' scripts included.

`npc_plan_*` are unchanged.

### Storage

Scripts are rows of `core_npc_plan` with `kind = 'script'`: `program` (the checked
nodes), `threads`, `vars` (the script's variables, plus its own bookkeeping under keys starting with `$`: placed
references, log, call counter, player controls it took, cleanup), `checkpoints`, `actors` (every NPC it names, plus
`actors` from the tool), `name` and `executed`. `character_id` is null for a script. The one active plan per NPC rule
holds for plans only. The schedule workers (`ScheduleWorker`, `NpcScheduleWorker`) start no occurrence for an NPC an
active plan or script claims (`character_id = ? OR actors @> ARRAY[?]::bigint[]`, served by the GIN index).

### How a script runs

- `NpcPlanRunner::advance` hands a script row to `NpcScriptInterpreter` under its own advisory lock
  (`LOCK_NAMESPACE`/`LOCK_SCRIPT`); `travel` and `stay` take the schedule lock (`LOCK_SCHEDULE`) only while they run.
- The plan steps run through `NpcPlanRunner::runLeaf`, the same code plans use, with the actor, the held game task and a
  save callback passed in: a plan passes its own row, a script the thread's own `release`. Their tokens are
  `script:<id>:<thread>:<n>:<attempt>`. A script's `approach`, `follow_player`, `sit` and `stand` may take
  `{actor: {var}}`: the variable's form (such as an NPC the script placed) is sent as the step's actor in place of the
  character's one placed actor; the game uses the same CHIM order walk, which needs the NPC to be one CHIM manages.
- A script's `approach` with a `{form}` or `{var}` target, and `sit`, send the object as `target_ref` (`{plugin, id}`)
  instead of `target_name`. The game walks to an object with `CHIM_Helpers.PlanWalkTo` (PathToReference); a follower
  walks there by a plan-owned CHIM order whose package travels to a point beside the object (the exact Sleep package,
  ended on arrival), then by PlanWalkTo when that brings it no nearer within 15 seconds, and the step fails with
  `no_progress` when neither does. `sit` is a
  plan-owned CHIM Sit order pinned to that one seat (`CompanionOrders::queuePlanSit`); it is done once the NPC sits.
  Its held task then moves to the script's `$seated` list instead of being released, so the NPC stays seated; `stand`
  for that NPC, or the script's end in the same load (`tidyUp`), releases it and the NPC gets up. A load drops the
  order anyway. A follower is not refused for these two, nor for an `approach` to the player, which its own follow
  package carries out (no walk is issued; done once near). `player_teammate` stays for the other steps. The Sit order
  holds a follower in place (WaitingForPlayer) and lets it follow again.
- A run executes at most 64 instructions in 2.5 seconds. A Papyrus call (`script.call.apply`) or a condition is asked
  about for up to 0.4 seconds in the same run, so quick calls finish at once; longer ones are asked about on the next
  runs (the worker runs again after 2 seconds while work is pending). A call is written to the row before it is sent;
  a lost reply sends the same call id again, never a second call. A console line is written as sent before it is
  sent, so a lost reply moves on instead of running it twice. When a reply is lost the run still saves what it settled.
  A game that answers `busy` (all its call or watch slots taken) leaves the call or condition unsent for a later run.
- Conditions are evaluated by the game: an `if` or `repeat until` sends `script.watch.start` with `timeout_s` 0 (checked
  once), `wait_until` one the game checks every `poll_ms`.
- `parallel` starts a thread per branch; `join any` stops the others (their calls, watches and game tasks are let go).
- Limits: 200 nodes, depth 6, 6 branches, `times` 100, `until` 500 rounds, 5000 instructions, 8 calls running per script
  (32 in the game), 5 active scripts per playthrough, 2 hours, 20 placed references.
- Power leaves (topic `powers`): `decide` and `ask` write their request to `cache/npc-script-asks/` and launch
  `bin/npc-script-ask.php` (`NpcScriptAsks`), which asks the decision model (`TypedChoice`) or the Global dialogue
  connector (as a plugin talk ask does) and writes the answer file; later runs read it (decide: 20 s, then its first
  option; ask: 60 s, then `model_timeout`). `remember` adds a `core_memory` copy with `source_type` `script` at the run's
  game time (key `<script id>:m<n>`, so a repeat is skipped); `event` records `npc.action`, `player.action` or a plugin
  type through `ContextManager::record`; `narrate` uses the narrator say or short turn of `HostGameService` (id
  `chim-npc-plan`); `state` calls `ActorStates::set` (a bare key becomes `script.<key>`). Per script: 4 model calls (2
  started per run), 8 memories, 8 events, 20 narrations and 20 state changes, counted in `vars.$used`.
- Deny-list (checked when the script is stored and again with variables resolved before each call): `Delete`,
  `Disable`, `DisableNoWait`, `SetRace` and `Kill` on the player, `Debug.QuitGame`, `Game.QuitToMainMenu`; console
  `qqq`, `quitgame`, `save`, `load`, and `disable`/`markfordelete` on the player. `SetStage` and `Delete` on a plugin's
  reference are allowed and logged (`npc_script_risky_call`).
- When a script ends (`completed`, `failed`, `cancelled`, `rewound`) its `release` is set to `script_end`; the worker lets
  every call, watch and game task go, runs `EnablePlayerControls` and `Game.SetPlayerAIDriven(false)` when the script took
  them, and with `cleanup` disables and deletes the references it placed with `PlaceAtMe`/`PlaceActorAtMe` that
  `script.refs.check` still finds with the same base (`ok` or `disabled`). A `rewound` script only lets its game tasks go:
  the loaded game never had its changes.

### Saves and loads

A checkpoint is kept at every top-level node (its index, the game time and the variables). After another load a script
goes back to its last checkpoint at or before the loaded time; `script.refs.check` tells which references in its
variables the game no longer has (missing, deleted, or an FF id now used by a form of another base), and those
variables become stale: a node that uses one fails with `stale_ref`. A load from before the script marks it `rewound`.
A script the game closed on ends `cancelled` with reason `game_closed` instead (see [Saves and loads](#saves-and-loads)).

### Game side

`script.call.apply/status/release` (generic static or method call: the live signature is checked, arguments are typed
from JSON, the return value is read when the call returns, latent calls included), `script.console` (one line with an
optional selected reference; `placeatme` with a selected reference is refused, since compiling it crashed the game),
`script.describe`, `script.watch.start/status/release` and `script.refs.check`. notify-server allows them for the
newest game only and checks that the answer repeats the load and the call or watch id. The game logs
`script_call_applied`, `script_call_returned`, `script_call_refused`, `script_call_released`, `script_console_run`,
`script_watch_started`, `script_watch_met`, `script_watch_timeout` and `script_watch_failed`. Server log lines use the
channel `NpcScript` (`npc_script_created`, `npc_script_call`, `npc_script_condition`, `npc_script_step_*`,
`npc_script_node_failed`, `npc_script_rewound`, `npc_script_ended`, `npc_script_tidied`).

### Saved scripts

A saved script is a named program with typed parameters that runs again, with other arguments, in any playthrough
(`NpcScriptLibrary.php`, table `core_npc_script_def`). Saved scripts are global, not per playthrough: they hold no world
state, only the program, and the point is to reuse them across saves. Each run checks the program again against the
playthrough it runs in.

- `npc_script save {name, description, params, program, replace?}`: `params` lists up to 10 `{name, type, default,
  description?}`; `type` is `string`, `int`, `float`, `bool`, `actor`, `form` or `place`. Saving needs a loaded game: the
  whole program is checked by `NpcScriptValidator` with the defaults put in. A name (1-40 characters, unique without
  case) is overwritten only with `replace`. There is no limit on how many scripts are saved.
- `{"param": "x"}` stands for an argument anywhere in the program. An `actor` or `form` argument goes in as its text under
  the keys `actor`, `target`, `actor_name`, `form` and `place`, and as `{actor: name}` or `{form: text}` elsewhere, so
  one parameter serves as a step's actor and as a Papyrus argument. Other types go in as they are.
- `npc_script run {use, args}` runs it in place of an inline `program`; missing arguments take their default, unknown or
  mistyped ones are refused. The script is named after the saved one unless `name` is given.
- `npc_script list`, `npc_script show {name}`, `npc_script delete {name}` (deletes its triggers in every playthrough too).

### Triggers

A trigger runs a saved script with its arguments when something happens in one playthrough (`NpcScriptTriggers.php`,
table `core_npc_script_trigger`, deleted with its playthrough and with its saved script). Tools: `npc_trigger add {event,
filter, script, args?, once?, cooldown_minutes?}`, `npc_trigger list`, `npc_trigger edit {trigger_id, args?, once?,
cooldown_minutes?, filter?}` (`NpcScriptTriggers::edit`, the Automations page's Edit), `npc_trigger remove {trigger_id}`. Adding one checks
the filter, and the saved script with these arguments, at once. The player, the assistant and each plugin may have any number of triggers.

| Event | Filter | Seen from |
|---|---|---|
| `enter` | `{place}`, a catalogue place, or `{place_type}`, a type tag (`LocationManager::allowedTags()`) | A `location` context event of this playthrough at that `location_id`, or with that name; or at a location whose tags (`core_location_custom.tags`, else `core_location.tags`) hold the type. |
| `dialogue` | `{text}` | A `dialogue` context event the player speaks (`characters_present` holds `{player: true, role: speaker}`) whose text contains it, any case. |
| `time` | `{hour, minute?}` | The worker's clock reading (`ScheduleBroker::clock`): the time of day passed since the last reading. The first reading and a clock that went back (a load) only remember the time. |
| `combat_start`, `combat_end` | none | A `script.watch` in the game on the player's `Actor.IsInCombat`. |
| `sees` | `{npc}`, one placed NPC | A `script.watch` in the game on that NPC's `Actor.HasLOS(player)`. |
| `event` | `{type, where?, actor?}` | A context event of that type (`EventTypeRegistry`: core types and enabled plugins' `plugin.<id>.<name>`). `where` maps up to 5 declared, non-list payload fields to a value of the field's type: text compares with `lower(payload->>field)`, other values as JSON. `actor` (an NPC) must be in `characters_present`. |
| `memory` | `{npc?}` | `CoreEvents::memoriesStored`: one queued row per stored memory; `npc` matches its owner or any of its characters. |
| `diary` | `{npc?, source?}` | `CoreEvents::diaryWritten`; `npc: "player"` is the player's diary; `source` `player`, `requested` or `wait`. |
| `script_finished` | `{script?, status?}` | `CoreEvents::planFinished` for `kind = 'script'`; `script` is a saved script, matched by run name (its own name, or `<name> t<id>` from a trigger); `status` one of `NpcPlanStore::FINAL_STATES`. |

- Event sources: the game already sends location changes and the player's lines (`core_context_event`), and the worker
  already reads the clock, so those three need nothing new. The context events report combat per NPC near the player,
  not the player's own fight state, and nothing reports line of sight, so `combat_*` and `sees` use the phase 1
  `script.watch.*` calls (checked every second, an hour per watch, renewed) only while such a trigger is active. No new
  game protocol.
- The game holds 16 condition watches, which scripts share, so triggers hold at most 6 (`TRIGGER_WATCHES`). Triggers
  waiting for the same condition share one watch: its id is made from the condition (`trigger:<sha1 of it>`), so every
  `combat_start` and `combat_end` trigger uses at most two watches, and `sees` triggers two per NPC. When more conditions
  are wanted than that, the others queue (`state.queued_at`, the longest waiting first), and while one waits a
  watch running 60 seconds (`WATCH_TURN_SECONDS`) gives way, one per pass, so every trigger gets its turn. A moment that comes and goes
  while its condition waits is missed. `releaseWatch()` keeps a watch another active trigger still holds.
- `enter`, `dialogue` and `event` keep a cursor on `core_context_event.id`, starting at the newest event when the trigger
  is added. Each worker run reads the events after it (an index range on the primary key).
- Core happenings: `countActive()` (every worker run) keeps one empty marker file per happening kind with an active
  trigger in `cache/npc-triggers/`. `CoreEvents` checks the marker (no query) and, only when it exists, inserts the
  happening into `core_npc_trigger_happening` after the happening was committed, then wakes the worker. The pass reads
  that table with the same cursor pattern (50 rows at a time) and deletes rows older than an hour once per pass. Scripts
  are never started on the publishing path. A stale marker only queues rows nobody reads until the next worker run.
  A script's `remember` publishes its memory too (`CoreEvents::memoriesStored` with the run's name); a `memory`
  trigger skips memories its own script stored, so it cannot restart itself.
- Arguments: `args` values may hold `{{field}}` placeholders, filled at firing from the event's values (an argument
  that is one placeholder keeps the value's type; a missing value leaves the parameter's default). Adding checks each
  placeholder against the event's values and checks the program with the defaults in their place. An `event` trigger
  also reads the row's `characters_present`: `{{actor.<role>}}` for the event type's declared roles and `present`
  (witnesses), the first NPC with that role (or `player`). In an `actor` argument alone it is the character id as text,
  which `NpcPlans::npc` resolves by id (a step's `target` turns it into the canonical name, which the game
  searches); elsewhere the canonical name.
- `script_finished` refuses a filter on its own script, and without a `script` filter ignores its own script's end.
  Two triggers that start each other are not refused; the 5-script cap, the same-name check and cooldowns bound them.
- A watch trigger first waits for the opposite state (arm), then for the firing state (fire), so a fight already going
  when the trigger is added, or an NPC already looking, is not an event. After a load it arms again. A watch that failed
  (an NPC not loaded) is sent again after 30 seconds; one the game had no slot for (`busy`), after 2.
- Firing calls `NpcScripts::run` with the bound program: a normal `kind = 'script'` row named `<saved name> t<first 8 of the
  trigger id>`, origin `trigger:<id>`, run by the interpreter as any other. A firing is skipped and logged
  (`npc_trigger_skipped`), never queued, when 5 scripts are active, when this trigger's previous script still runs (same
  name), within `cooldown_minutes` of game time after its last firing, or when the program refuses the arguments. The
  trigger keeps the reason in `last_result`, and each firing, started or skipped, in `history` (the last 10). `once` makes it `spent` after the first firing that started a script.
- Triggers fire only while a game is loaded: the worker runs the trigger pass after the game answered
  `schedule.clock.get`, which a closed game and the main menu do not. Nothing missed meanwhile is replayed: on the first
  pass of each load (`state.session_id`), `enter`, `dialogue`, `event` and happening triggers move their cursor to the
  newest row, so events and happenings recorded while the game was closed, in the main menu or loading never fire. A
  `time` trigger counts only game time that passes while the game runs, and a watch arms again.
- The worker keeps running every 2 seconds while a trigger is active and a game is loaded (its pending count includes
  the active triggers). Each run reads every active trigger (the partial index `core_npc_script_trigger_active`) and
  costs one query per event or happening trigger (each a key range over what happened since its cursor), one max-id
  read per table, a prune when a happening trigger is active, and one `script.watch.status` per watch held.
- Log lines: `npc_trigger_added`, `npc_trigger_edited`, `npc_trigger_fired`, `npc_trigger_skipped`, `npc_trigger_removed`,
  `npc_trigger_watch_failed` (debug); `npc_script_saved`, `npc_script_deleted`.
- Limits: a `once` trigger stays spent after loading an earlier save. `enter` may fire when a load puts the player in
  the place, if the game reports the location after the worker's first run of that load. A trigger fires at most once
  per worker run.

### Plugin scripts and triggers

A plugin can ship saved scripts and triggers in its `content.scripts` and `content.triggers` files
(`PluginManager/PluginScripts.php`; format in
[`client/docs/plugins/layout.md`](../../../client/docs/plugins/layout.md#content)). The manifest reader checks them with
`NpcScriptLibrary::check()` and `NpcScriptTriggers::filter()` without a database: NPC and place names are checked only
as names there (`NpcScriptValidator` and `NpcPlanValidator` take a null connection for that), and resolved when a
trigger is added and each time a script runs.

- Scripts are stored as `<plugin id>.<name>` with `plugin_id` set. The assistant lists and runs them, but
  `npc_script save` refuses names with a dot and `npc_script delete` refuses a plugin's script.
- Triggers carry `plugin_id` and `plugin_key` (which file entry they came from). `PluginScripts::sync()` runs on every
  registry rebuild (enable, disable, install) and after a load: it adds each missing trigger to the active playthrough
  through `NpcScriptTriggers::addTo()`, so the normal checks apply; one that does not pass them is
  skipped and logged (`plugin_trigger_skipped`) and tried again next time.
- A plugin's PHP makes its own at run time through `core()->automations()` (`Api/Core/Automations.php`): scripts with
  `plugin_runtime` true and triggers whose `plugin_key` starts with `rt:`. Sync keeps them, hides and shows them with
  the plugin, and `forget()` deletes them.
- Role actors (`NpcRoles`): `{"role": "innkeeper"}` passes saving and trigger checks as a stand-in NPC; `NpcScripts::run`
  replaces it with the nearest NPC of that role around the player (`bgl.nearby.get`) before it checks the program.
- A disabled plugin's scripts and triggers get `plugin_hidden`: left out of the lists and the worker pass, and
  restored as they were on enable. A plugin that no longer ships one deletes it. Uninstall with delete-data deletes them.
- `npc_trigger list` shows `plugin`. `npc_trigger remove` on a plugin trigger sets status `off` instead of deleting it,
  so the next sync does not add it back.
- The assistant turns its own saved scripts and triggers into a plugin draft with `POST
  /api/v1/plugins/drafts/<id>/from-library` (`PluginDrafts::fromLibrary()`): scripts as stored, triggers by id from the
  active playthrough with the resolved filter keys (`condition`, `location_id`, `character_id`) dropped, and with
  `include_dependencies` the scripts the triggers run or watch. `to-library` saves a draft's scripts back through
  `NpcScriptLibrary::save()`. Help topic `share`.

Why new tables: `core_npc_plan` rows are runs with progress, one playthrough each, and every query on it (pending work,
the one-active-plan index, schedule claims) treats a row as something running. A saved script is a global definition
with no progress, and a trigger is a per-playthrough listener with its own cursor or watch; keeping either there would
put non-running rows in all of those queries.

### Automations page

Settings → Automations (`/ui/configuration?tab=automations`, `ui/templates/automations.twig`,
`ui/assets/automations.js`, `GET/POST /api/v1/automations`; the old Control Panel link redirects there) shows the
player what the assistant and plugins set up in the active playthrough, in plain words:

- **Running now**: a strip at the top that refreshes every few seconds while the page is visible. Active plans and
  scripts (`NpcPlanStore::active`) with their NPCs, the current step as a sentence (a script's `now` lists the node
  each thread is at), when it started and who started it (the assistant, the player, or a trigger's owner: its plugin,
  or `added_by`: `player` for a starter, else `assistant`). Stop calls
  `NpcPlans::cancel` or `NpcScripts::cancel` at once.
- **Triggers**: every trigger (`NpcScriptTriggers::overview`) as a sentence ("When you enter The Bannered Mare → Tavern
  toast runs (Hulda)"). `automations.js` words every event type; an unknown one shows its name and filter values. The
  on/off switch uses `NpcScriptTriggers::switchTo`: off keeps the row, of the assistant or a plugin; on starts it again
  from now. Remove (assistant triggers only, after a confirmation) is `npc_trigger remove`.
- **Saved scripts**: `NpcScriptLibrary::list` as cards. View steps shows the program as sentences, with the raw JSON
  on request. Delete is offered for the assistant's own, after a confirmation.
- **Run now** on a script card (`POST /api/v1/automations/script/run {name, args?}`): the same path as `npc_script run
  {use, args}` (`NpcScriptLibrary::program`, then `NpcScripts::run`), so the argument checks, the program check, the
  5-running cap and the one-run-per-name rule are the same. It needs a loaded game, and a game that answers
  (`BglGameState::waitReason`): a closed game or the main menu is refused; a paused one is not. A script with NPC or place
  parameters asks for them first, defaults filled in. The run's origin is `player:automations`, shown as "by you".
- **Edit** in the ⋯ menu of the player's own triggers (`POST /api/v1/automations/trigger/edit`,
  `NpcScriptTriggers::edit`): the NPC, place and text arguments, run once, and the rest time (`cooldown_minutes`).
  New arguments are checked as `npc_trigger add` checks them. A plugin's trigger is refused; it only switches. The
  assistant's "Change with assistant" uses the same method through `npc_trigger edit`, which may also change the filter.
- **Recent runs** on a trigger card: `core_npc_script_trigger.history`, the last
  `NpcScriptTriggers::HISTORY_KEEP` (10) firings, newest first, written by the worker pass with the trigger row. Each
  has the game time, real time, what matched, started or skipped with the reason, and the script id;
  `overview()` adds how that script ended (`outcome`), read from `core_npc_plan`.
- **New automation**: a template list and a When / Who / What form. The templates are `automation-starters.json`
  (`NpcScriptStarters`, `GET /api/v1/automations/starters`); none names an NPC or place, so the player fills those
  in, with suggestions from the edit API's NPC and location searches (`/api/v1/edit/npc?q=`,
  `/api/v1/edit/locations?q=`). Picking one fills the form. Add (`POST /api/v1/automations/starter {id, args}`, no
  assistant) is offered while only the names changed: it saves the script as the player's own with those values as
  its defaults (or reuses a saved script of the same name with the same program) and adds its trigger through
  `NpcScriptTriggers::add`, so the normal caps apply; an empty NPC or place is refused, and a trigger that is refused
  removes the script it just saved. Send to assistant writes the form as a request into the assistant chat, for a
  changed template or "Describe your own". The plugin event box lists the event types enabled plugins declare
  (`GET /api/v1/automations/plugin-events`); any name can still be typed. Templates use only the events and steps
  above.

Search and filter chips (All, On, Off, From plugins, Mine) narrow the cards. With nothing set up, the page explains
automations in a sentence with short examples and points to New automation. The page adds no automation by itself.

Changes need a page of this server (`X-Chim-Request: automations`); nothing is limited to one machine.

## Not built

- Moving an NPC who follows the player to another actor, or by `travel` (needs new CHIM.esp order packages). A
  script's `sit` and `approach` to an object do move a follower.
- Using a bed or bedroll from a script: `sit` takes seats only.
- A UI page for plans; the assistant tools are the only way in.
- Unique note titles. A plan note shares the letter-note text store, so a title already used by another letter
  rewrites that letter's text. A recipient already holding a note of that title is refused (`note_title_taken`).
