# BglManager: Background Life

Background Life (BGL) lets chosen NPCs live their own day while the player is
elsewhere. This file
describes what is built: phase 1, the roster and position tracking, and
phase 2, the inner life (thoughts, diaries and letters). Nearby participants can fight
and take loot when their encounter rules allow it. Letters stay stored; courier handoff
is a separate receipt and only for letters written after courier capability.
The player can write to a roster NPC too: a courier carries the letter, and
the NPC reads it and may write back (see "Letters from the player").

## Automatic Background Life

In Global Settings → World rules → Background Life, Auto Observe is on by
default at 200 shared events. Existing saved switches are respected. The NPC
must have spoken to the player in this playthrough. Turning it off stops new
enrollments. An NPC explicitly switched off stays out.

Auto Drive is experimental and off by default. At 300 shared events it can
move an automatically enrolled NPC. Both thresholds must be met. A personal
Observe or Drive choice wins over automation. Disabling Auto Drive returns
automatic NPCs to Observe and the next connected tracking pass releases their
movement. Manually enrolled NPCs keep their usual control settings.

**Warning** — Movement can interrupt AI packages, quests and other mods.
Make a separate save first. Automatic moves use the existing drive calls with
an `auto_` mode prefix so older clients refuse them. They do not force arrivals
or move aliases to the front. The plugin checks for competing quest packages
at assignment and during slot checks. The BGAD co-save record remembers which
slots are automatic. These checks cannot identify every scripted routine.

## Roster

An NPC is on the roster when it is active and its own `bgl.enabled` setting is
on (NPC scope only, so it is never switched on for everyone). Three more
settings shape how it lives; they resolve global, then profile, then NPC:

| Key | Values | Default | Meaning |
| --- | --- | --- | --- |
| `bgl.enabled` | boolean | `false` | NPC scope only. Puts the NPC on the roster. |
| `bgl.schedule` | `standard`, `daily` | `standard` | Every 8 game hours with follow-ups, or once a game day. |
| `bgl.control` | `observe`, `drive` | `observe` | Vanilla packages, observed only; or AI-driven packages. |
| `bgl.relation` | `detached`, `companion` | `detached` | Only a companion reads standing orders from its recent history (every roster NPC's prompt carries that history). |
| `bgl.letters` | boolean | `true` | NPC scope only. Send Letters. On when unset. Any roster NPC may write, whatever its schedule and relation (a standard NPC is offered one letter a game day at most), except while the player is close (see "No letters while the player is close"). Off stops scheduled letters and new letter requests, and cancels a waiting letter without cancelling a Run now. |
| `bgl.courier.fee` | 0 to 10000 | `10` | Global. Gold the courier takes for each letter from the player. 0 is free. |
| `bgl.courier.delay_hours` | 1 to 168 | `6` | Global. Game hours a letter from the player travels after the courier took it. |
| `bgl.courier.timeout_seconds` | 30 to 3600 | `180` | Global. Real seconds the game's courier may take to reach the player; after that the letters go without it and without the fee. |
| `bgl.courier.daily_limit` | 0 to 100 | `0` | Global. Most letters the player may write in one game day (the 24 game hours before the newest position). 0 is no limit. |
| `bgl.llm_enabled` | boolean | `true` | Global. Off pauses every BGL model request (`bgl-life`) and keeps the connector, the roster and queued Run now tasks. |
| `bgl.llm_connector_id` | integer | empty | Global. BGL's own connector. Empty uses the large tasks model; `0` leaves the BGL LLM worker idle. |
| `bgl.track.max_age_hours` | 1 to 168 | `24` | Game hours before an observed NPC's position is read again. |
| `bgl.track.drive_max_age_hours` | 1 to 24 | `1` | The same for a driven NPC. |
| `bgl.track.hourly` | boolean | `false` | NPC scope only. On, that NPC is read again after at most one game hour. Off uses the age above. On never makes a shorter age longer. |
| `bgl.standard.period_hours` | 1 to 72 | `8` | Global. Game hours between two runs of a standard NPC. |
| `bgl.budget.calls_per_hour` | 1 to 10000 | `60` | Global. Most LLM calls all BGL workers send in one real hour. |
| `context.include.bgl_thought` | boolean | `true` | Puts the NPC's own thoughts in its dialogue context. |

### Encounter consent

Four NPC-only settings default to off. Each one is a separate consent:

| Key | Default | Meaning |
| --- | --- | --- |
| `bgl.encounter.participate` | `false` | The NPC may be selected for an encounter. |
| `bgl.encounter.initiate` | `false` | The NPC may start an encounter. |
| `bgl.encounter.lethal` | `false` | Death may be authorized for this NPC. |
| `bgl.encounter.loot` | `false` | The NPC may be authorized to take eligible belongings afterwards. |

Set these under Background Life in Edit NPC or in the game's NPC settings.
Existing explicit NPC overrides apply. Both NPCs need Background Life and Combat
Participation. The attacker also needs Auto Actions and Initiate Combat. The
worker may offer an attack during a manual run. A scheduled run near the
player requires a verified pair and only decides whether to fight. It leaves
ordinary away tasks alone. The worker asks the model to resolve
only that pair, then observes them again. A proposed death without the victim's
permission becomes incapacitation. The game applies the injuries directly.
It never starts an uncontrolled fight. Minor wounds, serious wounds and
incapacitation cap health at 65%, 35% and 10% without healing. Escape,
surrender and unhurt leave health alone.

Each NPC must resolve to one stable placed actor. Both must be loaded, within
4096 units, in the same interior or world, and outside the player's party.
Protected, essential, child, summoned, quest alias, scene and combat actors
are excluded. The ledger holds both actors against overlapping scheduled work.
A winner with Loot Encounters may take plain, unequipped items from a dead,
incapacitated or surrendered opponent. The game checks the stack before the
fight and again at transfer. It skips quest items, gold, keys, enchanted items
and ambiguous stacks. The journal uses confirmed receipts for each participant.

The final observation id is the outcome operation id. The game retains the last
64 observations for up to six game hours and up to 2048 write receipts per load.
A retry returns the original receipt. Missing observations and full receipt
storage refuse new writes. Reload cuts future evidence and closes outstanding
writes. Unclaimed loot from a previous load cannot be dispatched. If a save
contains an effect whose receipt never arrived, that effect stays in the save
and may be absent from history. No compensating grant or removal is attempted.

`BglManager::roster()` returns each NPC with its actors (`plugin`, `refid` as
in `core_npc_actor`; `plugin` is empty for a runtime `FF` actor, whose refid
is the full rid) and its resolved schedule, control and relation.

### `POST /api/v1/bgl/roster`

The game keeps a copy of the roster in its cosave so the package watcher can
filter before the server answers. After a load it sends that copy; the
server's list wins.

```json
{"type": "bgl.roster", "playthrough_id": "...", "npcs": [{"plugin": "Skyrim.esm", "refid": "000A2C94"}]}
```

- `200 {"type": "bgl.roster", "npcs": [...], "differences": {"added": [...], "removed": [...]}}`.
  The game replaces its copy with `npcs`. Differences are logged.
- `409 {"error": "restoring"}`: the server does not follow that playthrough
  yet. `save/loaded` restores NPC rows before it answers, so the game sends
  the roster after that answer and retries on 409. There is no fixed wait
  (the old system waited about 15 seconds).
- `400` for a malformed request, `503` for a server failure.

### `POST /api/v1/bgl/npc-rules`

The in-game Background Life dashboard enrols its targeted NPC and sets that
NPC's own rules. `BglNpcRules` writes each rule through the NPC editor's
one-key settings write (`EntityEditor::updateSetting`), the path the browser's
On/Off button uses, so the roster and the rules stay the NPC's `bgl.*`
settings. Off is stored as an explicit `false`, so automatic enrollment never
adds the NPC back. Answered from `api/index.php` before the plugin host,
like `skyrim/stats`.

```json
{"type": "bgl.npc.rules", "playthrough_id": "<uuid>", "session_id": "<uuid>", "rid": "0001A694",
 "rules": {"enabled": true, "letters": false, "schedule": "daily"}}
```

Rules: `enabled`, `letters`, `auto_actions`, `track_hourly`,
`dialogue_return_home` (booleans); `schedule`, `control`, `relation`,
`economy` (their listed words). An empty `rules` object only reads. The body
is JSON, at most 1024 bytes, with no query string. Only the active
playthrough's current load session may write; the session check, the actor
lookup and the writes share one transaction, so one refused rule leaves all
unchanged.

- `200 {"type": "bgl.npc.rules", "playthrough_id", "character_id", "changed": [...], "rules": {...}}`:
  `changed` lists the rules written; `rules` is every rule's value now.
- `400 {"error": "bad_request"}`, `405 {"error": "method_not_allowed"}`.
- `409 {"error": "inactive_playthrough"|"inactive_session"|"unknown_actor"|"ambiguous_actor"|"conflict"}`:
  `conflict` when the NPC's settings changed under the write or are stored in
  a shape the editor will not edit.
- `503 {"error": "unavailable"}`.

### `POST /api/v1/bgl/game-roster`

The in-game Background Life page reads the roster of its own load.
`BglGameRoster` reads `BglManager::overview()` and keeps, for each NPC, its
modes, what Background Life has it do now (`state`: `travel`, `stay` or
`own`, the web map's three colours), its place, when it was last seen, its
map position, its last run and whether a Run now is pending, plus its actor
references, so the game can read its live position. No thought, letter or
inception text is sent. Nothing is written. Answered from `api/index.php`
before the plugin host, like `npc-rules`, and to any browser that reaches the server.

```json
{"type": "bgl.game.roster", "playthrough_id": "<uuid>", "session_id": "<uuid>"}
```

The body is JSON, at most 256 bytes, with no query string. The active
playthrough and its load session are read before and after the roster, so a
save or load during the read refuses it.

- `200 {"type": "bgl.game.roster", "playthrough_id", "session_id", "npcs": [...], "truncated": bool}`:
  at most 200 NPCs; `truncated` says more were left out.
- `400 {"error": "bad_request"}`, `403 {"error": "forbidden"}`, `405 {"error": "method_not_allowed"}`.
- `409 {"error": "inactive_session"}`: not, or no longer, the load the server follows.
- `503 {"error": "unavailable"}`.

### `POST /api/v1/bgl/game-run`

The in-game page's Run now for one roster NPC. `BglGameRun` queues it with
`BglManager::requestRun()`, the queue the web page's Run now uses, so the
`bgl-life` worker runs it on its next pass. Nothing is queued, and the answer
says why, when the NPC is not on the roster, a Run now already waits,
`bgl.llm_enabled` pauses the model requests or this hour's
`bgl.budget.calls_per_hour` is used up. The task is written inside
`Playthrough::withActivePlaythrough()` only while the named load session is
the active playthrough's, so a save or load cannot let it through. No model
is called. Same routing and access as `game-roster`.

```json
{"type": "bgl.game.run", "playthrough_id": "<uuid>", "session_id": "<uuid>", "character_id": 14}
```

`actor: {"plugin", "refid"}` (as `game-roster` lists them) may name the NPC
instead of `character_id`; exactly one of the two. At most 512 bytes.

- `200 {"type": "bgl.game.run", "playthrough_id", "session_id", "character_id", "outcome"}`, where `outcome` is
  `queued`, `already_pending`, `not_on_roster`, `model_requests_off`, `budget` or `no_game_time`
  (the playthrough has no game time yet).
- `400`, `403`, `405`, `409 {"error": "inactive_session"}` and `503` as for `game-roster`.

### `POST /api/v1/bgl/game-journal`

The in-game History tab: one roster NPC's entries from `BglManager::journal()`,
newest first, a page at a time. Every kind the web History shows is sent
(thought, diary, letter, deal, move, conversation, inception) with the same
texts; `BglGameJournal` keeps each entry's kind, id, game time, text (at most
1,000 characters), a letter's title and a note in the web page's words
("To the player · stored", "Reason: …", "With Belethor", "Planted by the
player · followed"). Ledger columns, drive arguments and a conversation's
lines are not sent. Read-only; the load is checked before and after the read.

```json
{"type": "bgl.game.journal", "playthrough_id": "<uuid>", "session_id": "<uuid>", "character_id": 14, "limit": 20, "offset": 0}
```

`limit` is 1 to 50 (20 when left out) and `offset` 0 or more, with
`offset + limit` at most 200: like the web read, only the newest 200 entries
can be paged.

- `200 {"type": "bgl.game.journal", "playthrough_id", "session_id", "character_id", "name", "on_roster", "offset", "entries": [...], "next_offset", "capped"}`:
  `on_roster` false sends no entries; `next_offset` is null on the last page;
  `capped` says the 200-entry window ended before the entries did.
  Each entry is `{"kind", "id", "gamets", "date", "time", "text", "title", "note"}`.
- `400`, `403`, `405`, `409 {"error": "inactive_session"}` and `503` as for `game-roster`.

## Positions

A position sample is stored raw in `core_bgl_position` and resolved at once
into a place by `BglPositionResolver`. A sample of an NPC that is not on the
roster, of an unknown actor, or outdoors without a worldspace is refused
alone; the others in the same request are stored.

Sample, as the game sends it:

```json
{
  "rid": "000A2C94", "gamets": 2083335, "loaded": false, "interior": false,
  "worldspace_rid": "0000003C", "cell_rid": "0000D74D", "location_rid": "00018A56",
  "x": 20100.5, "y": -9900.0, "z": 1200.0,
  "package": {"rid": "0001F1B5", "procedure": "Sandbox", "target_rid": null}
}
```

`*_rid` values are load-order form ids, decoded with the load order.
`package` is optional; package changes are stored as samples with
`source = package`, so they need no context event type of their own.

| Source | Sent by |
| --- | --- |
| `package` | The DLL's package watcher, after a roster NPC's package changes (filtered and debounced in the DLL). |
| `request` | The DLL, when it sends a position on its own. |
| `rpc` | The `bgl-track` worker, from the game's answer to `bgl.position.get`. |
| `predicted` | Reserved for positions the server works out itself. |

### Resolution

The first rule that matches wins:

1. The reported location is in the catalog: that location, confidence `reported`.
2. Outdoors in a worldspace that has a map (walled cities use Tamriel's): the
   sample's x and y are the map position, and the nearest catalog location
   within 8192 units is the place, confidence `near`.
3. Indoors with a known location: that location's map position.
4. Otherwise no place and confidence `none`. An interior's own coordinates are
   never used as a map position, and nothing is guessed at (0, 0).

A move faster than about 120000 units per game hour (and longer than 20000) is
flagged `jump`, so the map and the guardrails can treat it with care.

### `POST /api/v1/bgl/positions`

```json
{"type": "bgl.positions", "playthrough_id": "...", "source": "package", "samples": [ ... ]}
```

- `200 {"type": "bgl.positions.stored", "stored": 1, "refused": [{"index": 2, "reason": "not_on_roster"}]}`
- `409 {"error": "inactive_playthrough"}` when the playthrough is not the active one.
- At most 100 samples per request.

Refusal reasons: `not_an_object`, `unknown_actor`, `invalid_gamets`,
`invalid_position`, `missing_worldspace`, `invalid_worldspace`, `invalid_cell`,
`invalid_location`, `invalid_package`, `not_on_roster`.

### `POST /api/v1/bgl/position-refresh`

The NPC editor's Update Location request. It reads one roster NPC's live
position. It does not refresh the roster and does not add a game method: the
call is the same `bgl.position.get` the track worker uses, for that one actor,
and the sample is accepted or refused by `BglManager::recordPositions`.

```json
{"playthrough_id": "0f8e6b9a-2c41-4d1e-9b7a-5c3d2e1f0a9b", "character_id": 12}
```

The route is answered in `api/index.php` before plugin filters, with the
other local game reads. The body is at most 256 bytes and has those two
fields and no others; either key may come first. `playthrough_id` is a
lowercase UUID. `character_id` is a JSON integer from 1 to 2147483647.
Nothing else is filled in from the active playthrough. A query string is
refused. `Content-Length` is required and is checked against 256 bytes
before the body is read.

Guards, in order:

1. `POST` only. Anything else is `405 {"error":"method_not_allowed"}` with
   header `Allow: POST`.
2. `LocalAccess`, or `403 {"error":"forbidden"}`.
3. Same-origin JSON with header `X-Chim-Request: npc-bgl-position-refresh`,
   or `403 {"error":"invalid_origin"}`.
4. No query string, and a declared body of at most 256 bytes, or
   `400 {"error":"bad_request"}` before the body is read. The body above is
   the same refusal. No database or game call has happened yet.
5. The worker capture's active playthrough must be exactly this id, or
   `409 {"error":"inactive_playthrough"}`.
6. The id must be one roster NPC. `409 {"error":"not_on_roster"}`,
   `409 {"error":"no_actor"}` when it has none, or
   `409 {"error":"ambiguous_actor"}` when it has more than one or that
   reference is not uniquely its own.
7. The playthrough must already have a witnessed game time (a context event),
   or `409 {"error":"unwitnessed_sample"}`.
8. The `bgl-track` lock must be free, or `409 {"error":"tracking"}`. The
   refresh holds that lock until it finishes, so a scheduled run does not ask
   for positions at the same time.
9. One `bgl.position.get` call, 5 seconds, `actors` holding that one actor
   (`{plugin, refid}`, or `{rid}` for a runtime actor). The game's error text
   is not returned: `504 {"error":"game_timeout"}`,
   `502 {"error":"game_unavailable"}`, or `502 {"error":"<code>"}` for a
   game code of letters, digits and underscores.
10. The capture must still be current, or `409 {"error":"timeline_moved"}`
    and nothing is stored.
11. The answer's `samples` must be a list of exactly one sample.
    `502 {"error":"invalid_reply"}` otherwise, except an empty list, which is
    `409 {"error":"unwitnessed_sample"}`. A sample whose actor is not the one
    asked for is `409 {"error":"unrelated_sample"}`. An ambiguous rid is
    `409 {"error":"ambiguous_actor"}`. A sample whose `gamets` is an integer
    older than the newest witnessed game time is
    `409 {"error":"unwitnessed_sample"}`. None of these write.
12. The sample must pass the same field checks as `recordPositions`. A failure
    is that check's refusal and stores nothing.
13. When this NPC's newest stored sample has a later `gamets`, the answer is
    `409 {"error":"stale_sample"}`. Nothing is written, and the older sample
    is not returned as stored or current.
14. A sample already stored as that newest row is not written again. Actor,
    `gamets`, x, y, z, interior, loaded, worldspace, cell, reported location
    and package must all agree after the field checks. A difference in any
    of those is a new sample.
15. Otherwise `recordPositions` stores that one sample with source `rpc`, or
    refuses it with one of the position refusal reasons and stores nothing.

`200 {"type":"bgl.position.refreshed","playthrough_id":"...","character_id":12,"gamets":2083335,"stored":true}`

`stored` is false when step 14 skipped the write. `503 {"error":"service_unavailable"}`
is any other failure. A failure here does not mark the NPC as a failed track unit.

## Tracking worker

`bgl-track` (see `workers/README.md`) fills the gaps between package changes.
An NPC is due when it has no sample or its newest one is older than its max
age, measured against the playthrough's newest game time. It asks the game
with `bgl.position.get`, 20 NPCs per call.

It also reads NPCs off the roster while the game runs one of their schedule
windows (a live `core_npc_schedule_execution` row of the current load, other
than `blocked` or `travel_no_marker`): due with no sample, a sample older than
the trip's start, or one older than a quarter game hour while travelling and
one game hour while staying (`BglManager::dueScheduledPositions()`). They go
in batches of their own, without the `roster` flag (so the game never
resynchronizes its roster for them), at most one such batch per run, and
`recordPositions` stores their samples for those NPCs only. A failure is
logged at INFO. Their samples then count like any stored position (seen
places, Locations NPC lists). `GET /api/v1/bgl/trips` gives each trip `at`,
the newest sample since the trip set off, and leaves it null when the
destination or the sample's place is undiscovered; the map draws it as a
small purple pin with a Seen line in the trip panel.

After a successful auto-enrollment batch, `bgl-enroll` asks the game once
to synchronize the roster (`bgl.roster.sync`). A roster position read also
requests a sync if a resolved actor is absent from the plugin roster.

## Inner life

`bgl-life` (see `workers/README.md`) gives each roster NPC one run per slot:
the slot is `floor(newest gamets / period)`, 8 game hours
(`bgl.standard.period_hours`) for `standard` NPCs and one game day for
`daily` ones. Game time must move for a new slot, so a paused game costs
nothing. Except for the nearby encounter decision above, a loaded sighting
defers scheduled work for up to one game hour.
Before generating, the worker asks `bgl.position.get` for the NPC's actors.
Every reference must resolve and report `loaded: false`. A timeout, missing
actor or nearby actor leaves the slot open. This presence check does not
change the map tracking interval. Manual runs and letter requests bypass it.

Runs also wait, Run now and inception included, while the game cannot answer:
before a pass with due NPCs the worker asks `game.state` (`BglGameState`, 2 s).
A pausing menu open (`paused: true`), no answer in time (the system pauses the
game while its window has no focus, and game-thread calls do not run), no game
connected, or the main menu or a loading screen (`not_in_game`) make the pass
idle with the reason, and no LLM call is spent on a run whose inventory and
merchant reads would fail. A chim.dll or notify-server that does not know
`game.state` yet counts as running.

| Mode | The model writes |
| --- | --- |
| `standard` | A thought; the first run of each game day also writes the day's diary entry (`BglLifeWorker::diaryDue()`: no entry yet, or none this game day), and the others are told not to. |
| `daily` | The same, plus at most one letter to the player, never while the player is close. With `bgl.control = drive` it may also travel or stay (see Drive mode), but never trade. |

The prompt has the NPC's profile, latest Recollections (internally middle-term), last 3 thoughts
and diary entries, its place (from its newest position), the game date and
time and its current package. The thought is three to six sentences that end
with what the NPC means to do next; an action, when one is offered, carries
that out and comes right after the thought, with the diary last. The answer is JSON
`{"thought": "...", "diary": "...", "letter": {"title": "...", "body": "..."}}`;
only `thought` is required, long texts are cut (thought 1600, diary 3000,
letter title 120 and body 4000 characters).

What a run stores:

| Table or place | What |
| --- | --- |
| `core_bgl_run` | One row per run: slot, mode, trigger (`schedule` or `manual`), status (`done` or `invalid`), the thought or the error. |
| `core_context_event` | The thought as `bgl.thought`, with the NPC as its only character (`actor`) and no party, so only that NPC's history has it. Payload: `text` ("Lydia thought, alone at Whiterun: ..."), `thought`, `run_id`. The diary entry is also there as `bgl.diary`, and `BglDrive` adds a `bgl.travel` line when a trip starts, arrives or is given up; both are just as private. A purchase or sale with a merchant CHIM knows is a `bgl.trade` event once it is simulated or the game carried it out (`BglEconomy::recordTrade()`), with the NPC and the merchant as its only characters (`buyer`, `seller`), so only those two have it. Payload: `text` ("Lydia sold 1 Ruby to Belethor for 150 gold."), `action`, `item`, `count`, `gold`, `ledger_id`. Market sales and work have nobody on the other side and are not recorded. |
| `core_npc_diary` | The diary entry, as a row of source `background_life`, with the NPC's location. The table also holds the NPC's other diary entries (see `managers/Diary/README.md`). |
| `core_bgl_letter` | The letter; `recipient_character_id` null is the player (an author of null will be the player too). `delivery` stays `stored`. Courier handoff is a row in `core_bgl_letter_courier_receipt`, not a change to this row. |

`memory-sources` copies NPC diary entries of every source into `core_memory`
as private memories of their author (`npc_diary`) and letters as memories shared by the NPCs
involved (`bgl_letter`). Thoughts are not copied: they are context events,
and `memory-context` leaves them out of its windows.

### Recent history, and standing orders for companions

Every roster NPC's prompt has what it lived through lately, with the
player and alone (only the events it was present for, so a detached NPC
remembers its last talk with the player too): the same history its dialogue prompt would show
(`ContextManager::recentHistory`), cut by the NPC's own `context.max_events`
and `context.max_tokens`. Its own `bgl.thought` events count in that window,
so after much Background Life activity the last talk with the player drops out
of it, just as it would in a dialogue. With a history the separate list of
last thoughts is left out, since the history already has them.

From that history a `companion`'s model also lists standing orders: lasting orders the
player gave (`"new_orders": ["Sell the gems at the Whiterun market."]`, at most
3 per run, 300 characters each; follow, wait and sit are left out) and the
numbers of open orders that are done or called off (`"done_orders": [12]`).
Each new order becomes a `core_bgl_task` row of kind `order`
(`args = {text, source: "player"}`), skipped when an open order has the same
text; a done one moves to state `done`. A sale the server carries out also
closes the order it fulfils: the one the action names (`"order": 3`), or, when
none is named and everything of the item was sold, the only open order that
asks to sell something (`BglLifeWorker::soldOrder()`). Open orders are shown in the next
run's prompt, numbered, so they last after the talk leaves the window, and
they follow saves and loads like every task. A `detached` NPC gets neither the
history nor orders.

With an economy (`simulate` or `real`), an order to buy or sell
(`BglLifeWorker::isTradeOrder()`: buy, purchase, compr..., sell, vend...) is
closed only by the deal that carries it out. A `done_orders` number of such an
order is ignored and logged ("trade orders kept open without a deal"), and the
prompt says so and that what the NPC carries is exactly the list it shows: in
testing the model often wrote in its diary that it had bought the goods and
then closed the order without buying anything. Without an economy the model
still closes these orders itself, since no deal could.

The dialogue prompt shows the answering NPC's open orders in a
`standing_orders` section (see `managers/PromptManager/README.md`), so the NPC
remembers what it was told while it talks with the player. Orders are read
only when `bgl-life` runs for the NPC, and it skips an NPC near the player: a
follower picks up its orders at its next run away from the player.

An answer without a thought is stored as an `invalid` run; the NPC then waits
like any failed unit (the wait doubles up to one hour) and its slot stays open.
Every BGL LLM call counts toward `bgl.budget.calls_per_hour`, read from
`core_llm_request_log` (purpose `worker.bgl*`); past it the worker is idle. An
NPC that ran 6 times in 2 real minutes waits.

### `POST /api/v1/bgl/run`

Run now: `{"character_id": N}` queues a `manual_run` task in `core_bgl_task`.
The next `bgl-life` pass runs that NPC first, ignoring the period and the
player's presence. A second request while one is pending answers the same
task. Only for the UI: `X-Chim-Request: bgl-run` from a page of this server
(SameOriginRequest). Like the edit API, neither route needs a login, so the UI
also works through the WSL address.

- `202 {"type": "bgl.run.queued", "task_id": 7, "created": true}`
- `409 {"error": "no_playthrough" | "not_on_roster" | "no_game_time"}`
- `400` malformed, `403` not sent from a page of this server, `503` server failure.

### `POST /api/v1/bgl/letter`

The NPC editor sends `{"playthrough_id": "<uuid>", "character_id": N}` from the same journal read that enabled Send Letter. Any roster NPC whose own `bgl.letters` is on may request one. That setting is NPC scope only and on when unset. The worker stores the letter for the player and closes the task with `args.letter_id` and `args.run_id` in the same transaction. A duplicate request returns the pending task. Run now stays separate. If Send Letters is turned off after the model answers and before publish, the letter is not stored and the letter task is cancelled; a Run now in that same pass still finishes. The route requires local access and `X-Chim-Request: bgl-letter`, before plugins. It accepts no query string and a JSON body of at most 256 bytes. Letters remain `delivery` `stored`. Storing one does not send it.

`workers/BglLife/BglLifeWorker.php` (`resumeCourier`) may then ask the game to carry one letter per pass, method `bgl.letter.queue` (allowed in `bin/notify-server.php`, `RPC_METHODS`). The author must have `bgl.enabled` and `bgl.letters` on. `bgl.llm_enabled` off is checked before a new handoff, and that letter stays stored with no new receipt; a letter that already has a `queued` receipt in the active load is still reconciled. The first pass writes `bgl.letter.courier_capability_at` into `core_config_setting`. That key is not a setting in `ConfigManager::SETTINGS` and is not edited by hand. A letter whose `created_at` is earlier stays stored and is not newly dispatched. One that already has a queued receipt is still reconciled. `core/dbmanager/dao/BglDAO.php` (`acknowledgeCourier`) inserts with `ON CONFLICT (letter_id, state) DO NOTHING`, so a repeated confirmation does not add a second receipt. `core/dbmanager/dao/PlaythroughDAO.php` (`discardEventsAfter`) deletes `core_bgl_letter_courier_receipt` rows with `gamets` after the loaded save and leaves the letter. A receipt removed that way is not created again for a letter from before courier capability.

- `202 {"type": "bgl.letter.queued", "playthrough_id": "<uuid>", "character_id": N, "task_id": 8, "created": true}`
- `409 {"error": "inactive_playthrough" | "not_on_roster" | "no_game_time" | "may_not_write"}`
- `400` a query string or a bad body, `403` not sent from a page of this server, `405` not POST, `411`/`413` a missing or oversized body, `503` server failure.

### No letters while the player is close

A run offers no letter, and does not answer the player's letters, while the
player is close to the NPC (`BglDrive::isPlayerClose()`). Close means the NPC's
newest position and the player's newest `location` event are the same place, or
one place holds the other (the player outside Elysium Estate, the NPC in the
house), or the two places are at most 4096 units apart on the map (a house and
its cellar). The same hold alone is not close, and an unknown place never
blocks a letter. A letter written anyway is not stored. Send Letter in the NPC
editor still writes one, since the player asked for it.

### Letters from the player

`managers/BglManager/BglLetters.php` carries letters the other way, as the old
plugin did. The NPC editor's Write a Letter sends
`POST /api/v1/bgl/letter/write` (`api/v1/bgl/letter-write.php`) with
`{"playthrough_id": "<uuid>", "character_id": N, "body": "...", "in_reply_to": M}`.
`in_reply_to` is optional and must be a letter that NPC wrote to the player.
The body is 1 to 2000 characters after trimming. The NPC must be on the
roster, the playthrough must have a game time, only one letter to that NPC may
wait for the courier, and `bgl.courier.daily_limit` caps one game day. The
letter is a `core_bgl_letter` row with `author_character_id` null, the NPC as
recipient, the fee of that moment (`fee`), and the title "A letter from
<player> to <NPC> (<date>)", with " 2", " 3"... when the playthrough has it
already. The route requires local access and `X-Chim-Request:
bgl-letter-write`, before plugins, accepts no query string and a body of at
most 16 KiB, and wakes the `bgl-letters` worker.

- `201 {"type": "bgl.letter.written", "playthrough_id", "character_id", "letter_id", "title", "fee", "delay_hours"}`
- `409 {"error": "inactive_playthrough" | "not_on_roster" | "no_game_time" | "letter_pending" | "daily_limit"}`
- `400` a query string, a bad body, an empty or too long letter, or a bad `in_reply_to`; `403`, `405`, `411`/`413`, `503` as above.

The `bgl-letters` worker (`workers/BglLetters/BglLettersWorker.php`, no LLM)
moves it on with receipts in `core_bgl_letter_courier_receipt`, each with the
game time it happened and its real `created_at`:

1. `requested`: the first pass that asks the game's courier, method
   `bgl.letter.collect` (see `managers/GameRpc/README.md`). Every letter
   waiting goes in one call, so one courier takes them all with the summed fee.
2. `collected`: the game said the courier took it. The letters go without a
   courier and without the fee when the game says the courier `failed`, when
   it has no courier (`unknown_method`, `bad_params`, a notify-server without
   the method, or no `internal_api`), or when the oldest request is older than
   `bgl.courier.timeout_seconds`. While no game answers, or it is paused, the
   worker waits.
3. `received`: `bgl.courier.delay_hours` game hours after `collected`, or the
   walk along the navmesh route from where the player was when the courier
   took it to where the NPC was last seen when that is longer, dated
   the arrival. The letter then becomes a `bgl_letter` memory, and when the NPC
   is on the roster with `bgl.letters` on, a `letter` task asks it to write
   back. That run's prompt has "# Letters <player> sent <NPC>" (the last 3
   unanswered, template `workers/BglLife/templates/reply.txt`), the reply is
   allowed even for a standard or detached NPC, and it is stored with
   `in_reply_to` set to the newest letter it answers. A letter with an answer
   is no longer unanswered. While the player is close to the NPC no task is
   queued and the runs leave the letter unanswered, until one finds the player
   away.

Two more receipts belong to letters in either direction: `read` (the game
showed the player a note with the title of an unread letter from an NPC; see
`managers/BookManager`) and `discussed` (the letter came up in a conversation
face to face). Until a letter is discussed, and for one game hour after, the
dialogue prompt of that NPC shows it in `<letter_correspondence>` (at most 6,
oldest first). Every receipt is trimmed on load like the others, so loading an
earlier save takes the step back. The physical note in the NPC's inventory is
the game's part.

The journal gives each letter `fee`, `in_reply_to`, `recipient_name` for a
letter to an NPC, and `letter_status`: `awaiting_courier`, `in_transit`,
`received` or `answered` for a letter from the player; `stored`, `queued`,
`delivered` or `read` for a letter from an NPC.

### Inception: `POST /api/v1/bgl/inception`

Plants a thought in a roster NPC so its next run follows it, instead of waiting
for the NPC to decide on its own: `{"character_id": N, "thought": "..."}`
(1 to 500 characters; runs of white space become one space). It stores a
`core_bgl_task` row of kind `inception` (`args = {text, source: "ui"}`),
cancels the NPC's older pending inception, and queues a Run now
(`requestRun`), so the run ignores the period and the player's presence.

The run puts the thought last in its request, as the NPC's own idea, and asks
that its thought and, when one is offered (economy or drive mode), its action
carry it out now, before standing orders and needs. An NPC with neither has no
action to take, so the thought only shapes what it thinks and writes. The run
that uses it marks it `done` and keeps its `run_id` in the args; an invalid
answer leaves it pending for the next run. Like every task it follows saves
and loads. The overview has `inception` (the pending text or null) and the
journal lists inceptions as kind `inception` with their `status` (`pending`,
`done`, or `cancelled` when a newer one replaced it). Only for the UI:
`X-Chim-Request: bgl-inception` from a page of this server.

- `202 {"type": "bgl.inception.queued", "inception_id": 9, "task_id": 7}`
- `400` malformed, or a thought that is empty or too long; `403` not sent from a page of this server
- `409 {"error": "no_playthrough" | "not_on_roster" | "no_game_time"}`, `503` server failure

### `GET /api/v1/bgl/journal`

`?character_id=N&limit=50` (both optional; limit 1 to 200). The active
playthrough's thoughts, diary entries and letters, newest first. Diary entries
are every written `core_npc_diary` row, whatever wrote it, each with its
`source` (`requested`, `after_wait`, `after_sleep` or `background_life`); the
page tags them as the diary book does. Within one
game time a run's thought comes before its diary entry, letter and deal. A
deal (`kind: "deal"`) is a `core_bgl_ledger` row (action, status, item_name,
count, unit_price, gold_delta, refusal, reason...) with a `text` such as "Lydia
sold 3 Iron Ingot at the market for 9 gold.":

```json
{"type": "bgl.journal", "entries": [
  {"kind": "thought", "id": 3, "character_id": 12, "name": "Lydia", "gamets": 4166670,
   "date": "...", "time": "...", "text": "..."},
  {"kind": "letter", "id": 1, "character_id": 12, "recipient_character_id": null,
   "title": "...", "text": "...", "delivery": "stored", "...": "..."}
]}
```

The answer also has `roster`, from `BglManager::overview()`: each roster NPC
with its modes, `place`, `seen` (date, time, `near_player`) from its newest
position, `last_run` (date, time, status, trigger, error), `run_pending`,
`may_write` (true for every roster NPC), `letter_consent`
(the NPC's own `bgl.letters`, true when unset), `letter_pending`,
`inception`, `economy`, `job`, `trading_suspended`, `track_hours` (the
observed or driven refresh age), `track_hours_effective` (that age after
this NPC's `bgl.track.hourly` cap) and `map`: where that
newest position is on a map, `{"skyrim": true, "map_id": "skyrim", "x": 21038.9,
"y": -7458.8, "interior": true, "confidence": "reported"}` or null. `map_id` is
the Background Life map that draws it (`GET /bgl/maps`), or null when none does;
the game roster (`POST /bgl/game-roster`) passes it on, so the in-game map can
switch to it. `x` and `y` are game
units of the map worldspace (`core_bgl_position.map_x`/`map_y`: outdoors the
sample's own position, indoors the map position of its resolved location);
`skyrim` is true when that map is Tamriel's (`skyrim.esm` `0000003C`), which
walled cities and other worldspaces using its map share. A letter is written
only when `may_write` and `letter_consent` are both true.

### `POST /api/v1/bgl/refresh`

Refresh positions on the map: reads every roster NPC's position from the game
now with `bgl.position.get` (in batches of 20, as `bgl-track` does,
`BglTrackWorker::refreshAll()`), due or not, and stores the answer like the
worker's. Drive mode is not settled here. An NPC the game sends nothing for is
listed in `missing`, keeps its older position and is not marked failed. Body
`{}`. Only for the UI: `X-Chim-Request: bgl-refresh` from a page of this
server.

- `200 {"type": "bgl.refresh.done", "asked": 3, "stored": 2, "missing": [213]}`
- `409 {"error": "no_playthrough" | "busy" | "stale"}`: `busy` while a `bgl-track`
  run holds the lock, `stale` when a save or load happened during the read
  (the batches stored before it are kept)
- `502 {"error": "<game code>" | "game_unavailable"}`, `503` server failure

### UI

Roleplay → World & Quests → Background Life (`/ui/?section=roleplay&tab=backgroundlife`)
is a map with a side panel. `ui/assets/roleplay-bgl-map.js` draws the map;
`ui/assets/roleplay-bgl.js` reads `GET /bgl/maps`, `GET /bgl/map?map=<id>` and
`GET /bgl/journal` and fills the panel. The header bar carries the roster count by state and
**Refresh positions** (`POST /api/v1/bgl/refresh`, then the pins move).

- **Map.** chim ships no map image. The ground is the land the catalogued
  places cover, tinted by hold, with hold borders halfway between places of
  different holds. Where terrain tiles were imported (below), the player's own
  hill-shaded terrain lies under the tints. Every place has an icon of chim's
  own (`KINDS` in `roleplay-bgl-map.js`): 27 kinds picked from its catalog
  tags, most specific first (an inn before a house), coloured by family
  (settled, sacred, military, work, hostile, dungeon, Dwarven, dragon, water,
  wild); a place whose map marker has the game's own icon shows that instead. The view
  follows the camera like a web map: Skyrim, a hold, a town. Clicking a hold or
  town opens it; clicking a building selects it, and the panel shows who is
  there. Interiors are not drawn: an NPC indoors stands at its building's door.
  The breadcrumb, Escape or Backspace step back out; wheel or pinch zooms,
  dragging pans. In a town, only a building with its own outdoor position
  (usually its `outside_door`) is drawn, where it stands. The town is centred on
  the median of those buildings, and the ones within 11,000 units of it make
  the town view; outlying farms stay ordinary map places. A building with no
  outdoor position is not placed; the panel lists it. Pin colours follow the
  in-game map: travelling, kept by a stay, own routine. NPCs close together
  share one pin.
- **Maps.** Skyrim, Solstheim and any other worldspace with placed places
  (`BglMapRegistry`; see `data/maps/README.md` to add one for a mod). The page
  opens on the map where most roster NPCs are, else Skyrim; the breadcrumb root
  is a switcher when there is more than one map. Selecting an NPC who is on
  another map opens that map. A map without holds is drawn in one colour, and
  under a faint cell grid when it has no terrain tiles.
- **Panel.** By default it shows the roster (filter by state), the five newest
  journal entries and a link to the History. An NPC shows where it is (place,
  town, hold), what it does, when it was seen, its last run and modes, with
  **Run now**, **Plant a thought** (Inception), and **Re-send** / **Release…**
  for a driven NPC, then its five newest entries. A place shows its tags, its
  hold and town, the NPCs there and the towns or places in it.
- **Discovery.** The game reports the locations the player has been to
  (`POST /api/v1/locations/visited`: every location with a fast-travel map
  marker after each load, and each location on entry). `GET /bgl/map` then marks
  each place `discovered` when the player has been to it or to a place it lies
  in, the map hides the rest, and an NPC in one reads "An undiscovered place in
  <hold>". The global setting `bgl.map_reveal_all` (off by default) leaves the
  field out, as does a playthrough with no visit reported yet, and everything is
  shown.
- **History** (`&bgl_tab=history`, or `&character=N`, `&kind=` or `&q=`) is the
  journal table with its NPC, type and text filters, as before.

### `GET /api/v1/bgl/maps`

`BglMapRegistry::maps()`: the manifests shipped in `data/maps` (Skyrim and
Solstheim), those in `cache/bgl-map/maps` (user and mod maps; a user file with a
shipped id replaces it), then an automatic map (`ws-<plugin>-<form id>`) for any
other worldspace that is its own map and has placed places. Each entry:
`{id, name, order, source, worldspace, worldspace_id, cells, levels, regions,
attribution, places, tiles}`. A manifest's worldspace that the catalog does not
know is left out, except Skyrim. Maps are keyed on plugin + FormID, never names.

### `GET /api/v1/bgl/map?map=<id>`

`map` defaults to `skyrim`; an unknown id is a 404. `BglManager::mapCatalog()`:
every place the active playthrough sees on that map (game, curated and its own
custom places, not hidden), and, on a map with `regions: holds`, every hold even
without a position: `{id, name, tags, parent, hold, x, y, own}`. `own` is false
when the place took its parent's position (`position_source` parent). `map` is
the registry entry. `terrain` lists the map's tiles as `[level, x, y, name]`,
for any browser that reaches the server. The roster's
`location_id` pins an NPC at its building's door in a town, and its
`map.map_id` says which map draws its position (null when none does).

### Terrain tiles from the player's game

`BglMapTiles` keeps each map's tiles in `cache/bgl-map/<map id>/terrain`
(Skyrim's in `cache/bgl-map/terrain`), which Git ignores, so game pictures
never leave the machine. The CHIM plugin builds them from the player's own
terrain LOD textures of a worldspace, sized by its LOD settings (the location
export now sends them; `core_worldspace.lod`), while the in-game map is open or
when **Build map tiles** runs, and sends them:

`POST /api/v1/bgl/map-tiles` `{"type": "bgl.map.tiles", "worldspace": {"rid",
"editor_id"}, "tiles": [{"level", "x", "y", "sig", "jpeg"}]}`, at most 8 tiles
(base64 JPEG, at most 256 KB each), body at most 3 MB. The worldspace resolves
to the map that draws it; `404 unknown_map` when none does. Answer:
`200 {"type": "bgl.map.tiles.stored", "map", "stored", "unchanged", "refused"}`
(counts). Like the other game routes it needs no login; tiles only land in a
listed map's folder, at most 4,000 per map.

Tiles can also be copied in by hand:

```sh
php bin/bgl-map-import.php [--map <id>] "<MO2 overwrite>/PrismaUI/views/CHIM/cache/terrain[/<editor id>]"
```

Only files named `<level>.<x>.<y>.<sig16>.jpg` (level 32, 16, 8 or 4), at most
256 KB, that start like a JPEG are kept. A newer tile of the same place and
level replaces the older one. `GET /api/v1/bgl/map-tile/<map id>/<name>` (or
the older `/bgl/map-tile/<name>` for Skyrim) serves one tile to any browser that reaches the server (404 for any other name).

## Economy (simulated)

Phase 4, server side. With `bgl.economy = simulate` (per NPC, profile or
global; default `off`) a **standard** NPC may do one thing for money per run:
`work` at its `bgl.job`, or `sell` some of what it carries at the market of
its place. Daily NPCs never trade. Nothing changes in the game yet: each
proposal is checked and written to `core_bgl_ledger` as `simulated` or
`refused`, so the model's choices and the caps can be watched before gold
really moves (the `bgl.transfer` game call comes next).

Before a run, with nothing locked, the worker reads the NPC's inventory with
`actor.inventory.get` (5 s timeout). The prompt shows the job, the gold, up to
30 stacks that can be sold (not equipped, worth something; most valuable
first) and the last 3 deals. The model answers
`"action": {"name": "work" | "sell", "item": "...", "count": N, "reason": "..."}`
or leaves it out. It never sets a price or an amount; anything else it writes
is ignored.

**Jobs that bring back items.** `miner` and `farmer` bring back the NPC's
`bgl.job_item` (npc, profile or global; an item name such as `Iron Ore` or
`Wheat`) instead of gold: 2–5 or 3–8 per shift (`BglJobs::PRODUCES`). Before
the run, with nothing locked, the worker looks the name up with
`bgl.item.find` (CHIM; exact name, any case, only items the game can create
plainly). The ledger row is a `work` with that item and count and no gold; in
`real` mode `bgl.transfer` carries `"produce": {"item": {"rid"}, "count"}`
and the game adds the items to the NPC's inventory, which it can then sell.
An empty or unknown name, or no answer, pays the shift in gold. `service` and
the other jobs earn gold only. notify-server must list `bgl.item.find`.

Every Background Life write names its load: `bgl.transfer` carries the ledger
row's `playthrough_id` and the live `session_id`, and `bgl.drive`,
`bgl.release` and `bgl.arrive` carry the active playthrough and its live
session (`BglDrive::withLoadScope()`, unless a scoped assignment already names
them). The game refuses a write without them (`scope_required`) or for another
load (`session_mismatch`, retried for a deal). It moves at most 10000 gold
and 50 units per transfer, and at most 30 transfers and 30000 gold per load in
any 60 s; past that it answers `busy` and the deal stays proposed.

**Driven NPCs work by staying.** With `bgl.control` = `drive`, a shift comes
from the NPC's own plan, not from the `work` action: every
`BglJobs::SHIFT_HOURS` (6) game hours of stays with the intent `work`, counted
from its executed `core_bgl_history` rows since its last accepted `work` ledger
row (at most `BglNeeds::WINDOW_HOURS` back), the next run settles one shift
(`"reason": "worked N hours"`), paid in gold or in its job item as above. The
prompt tells a driven NPC not to use the `work` action, and one it uses anyway
is logged and not settled, so a shift is never paid twice. Where it stays to
work is not checked yet.

`BglEconomy::settle()` decides, inside the run's save/load guard:

| Check | Refusal |
| --- | --- |
| The action is `work` or `sell` | `unknown_action` |
| Work: the NPC has a job (`bgl.job`, not `none`); the gold is drawn from the job's range in `BglJobs` | `no_job` |
| Sale: the game's inventory was read | `no_inventory` |
| Sale: one item of that exact name (any case) | `unknown_item` |
| Sale: not only equipped copies | `equipped` |
| Sale: a whole count from 1 to the loose copies | `bad_count` |
| Sale: unit price = floor(base value × `bgl.trade.sell_factor` (0.5)) is at least 1 | `worthless` |
| Sale: count × unit price ≤ `bgl.trade.max_value` (1000) | `over_trade_cap` |
| Sale: the NPC's sales in the last game day stay ≤ `bgl.trade.max_per_day` (2000) | `over_daily_cap` |
| No `anomaly` refusal for the NPC in the last game day | `suspended` |
| The NPC's net gold change in the last game day stays ≤ `bgl.anomaly.gold_delta` (3000) | `anomaly` |

Jobs earn gold only for now (laborer 10–20, farmer 8–16, miner 12–24, hunter
10–25, smith 20–40, merchant 15–35, innkeeper 15–30, guard 15–25, scribe
20–40, bard 8–30 per shift); jobs that make items need item FormIDs and come
with the game transfer. Buying from merchants is described in the next
section. A ledger row keeps the server's numbers (`unit_price`,
`gold_delta`) and the game's counts before the deal (`gold_before`,
`item_count_before`). While an anomaly refusal is in the last game day,
`trading_suspended` is true in the overview and the UI flags the NPC.
Simulated means the next run reads the game's inventory again, not the
ledger's.

## Economy (real) and buying from merchants

`bgl.economy = real` runs the same checks, and an accepted deal is stored as
`proposed` instead of `simulated`. Once the run is stored, with nothing
locked, `BglEconomy::execute()` asks the game to carry it out with
`bgl.transfer` (CHIM `docs/design/bgl-economy.md`): a wage adds gold, a
sale removes the item and adds gold (the market), a purchase moves the item
from the merchant's container to the NPC and the gold the other way. The
transfer id is `ledger-<row id>`; the DLL remembers it, so asking again after
a lost answer never moves twice.

| Game outcome | Ledger status |
| --- | --- |
| Done | `executed`, with the game's counts in `transfer.result` |
| `busy` (an inventory menu is open), `not_in_game`, no connection, no answer in time | stays `proposed`; `bgl-track` sends it again on each pass (`retryPending()`) and fails it as `expired` after 6 game hours |
| `uncertain` (the game could not prove what moved) | `uncertain`, never sent again; counts toward the caps |
| Any other refusal (`no_item`, `no_funds`, `merchant_no_item`, `item_not_plain`, `gold_not_moved`, ...) | `failed`, with the code as `refusal` |

Simulated and pending deals are not in the game's inventory yet, so the next
prompt takes their sales off the stacks and adds their gold
(`BglLedger::unappliedGold()`); executed ones are already in what the game
reads. A standing order a real deal fulfils is noted on the row
(`transfer.order`) and closed only when the game carries the deal out.

**Chained decisions.** A driven NPC that sells or buys does not idle in the
stay it had before the deal until its next period: once the game has settled
the run's real deals (none postponed), `BglLifeWorker::chain()` asks the model
again at the same game moment, up to `CHAIN_STEPS` (3) times. A chained step
writes no thought and no diary (an earlier full follow-up run only repeated
the thought): its prompt (template `chain.txt`) says what the last step came
to (`BglEconomy::describe()` of each deal, done or refused) and shows the
inventory as the deals left it, and it must answer one `action`. Another sale
or purchase leads to another step; a travel, `return_home`, `find` or stay
ends the chain, and so does a refused stay. A refused travel or find is told
to the next step. The last step offers no deal, and a step without a usable
action ends the chain with a stay to rest (`relax`) where the NPC is. A
postponed deal, a pause, `bgl.auto_actions` turned off or the LLM budget stop
it. The ledger rows of the chain carry the run's `run_id`; only the run itself
is a `core_bgl_run` row. An arrival still gets a run of its own.

**Buying.** For an NPC with `simulate` or `real`, the worker reads before the
run, with nothing locked, the goods of at most 2 merchants that are here (last
seen in the NPC's place or one that holds it, `BglDrive::peopleHere()`) and
that its open orders name or that it is staying beside (a find in the same
place). `bgl.merchant.get` answers the merchant's vendor faction and the items
and gold of its merchant container; an NPC without one is left out. The game
refills that container first when its vendor refill is due, since Skyrim
itself only does that when the container's cell loads
(`client/docs/design/bgl-economy.md`, "Restock"). A merchant whose gold is less than
the sale price of anything the NPC carries is marked "too little to buy
anything ... carries". The
prompt lists `Merchants here` with up to 25 goods each, the ones whose names
share the most words with the open orders first, at the price the NPC pays:
base value × `bgl.trade.buy_factor` (1.5), rounded up. The model answers
`{"name": "buy", "item": "...", "count": N, "from": "Merchant"}` (and
`"order": N`). Refusals besides the sale ones: `merchant_not_here` (no
merchant read by that name, or without a name not exactly one holding the
item), `no_funds` (the NPC's gold, with pending deals, is less than the cost).
Count is 1 to 100 and at most what the merchant has. A purchase counts toward
the trade caps like a sale, and its `gold_delta` is negative. Without a name
the only open order asking to buy (`buy`, `purchase`, `compr...`) is the one
it fulfils. The journal says "Lydia bought 3 Iron Ingot from Adrianne
Avenicci for 33 gold." The row keeps `counterpart = merchant` and
`merchant_character_id`.

**Selling to a merchant.** A sale may name one of the merchants read here:
`{"name": "sell", "item": "...", "count": N, "from": "Merchant"}`. The row
keeps `counterpart = merchant` and `merchant_character_id`, and in real mode
`bgl.transfer` sends that merchant, so the item goes into its merchant
container and the gold comes out of it. Without `from` the sale goes to the
market of the place as before. Refusals besides the sale ones:
`merchant_not_here` and `merchant_no_funds` (the sale pays more than the
merchant's gold). The vendor's `buys_non_stolen` flag is stored but not
checked: the game reads it as false for almost every ordinary merchant.

**Shop hours.** `bgl.merchant.get` answers the vendor hours; a purchase or a
sale with a merchant outside them is refused as `merchant_closed` (no hours,
or the same start and end, means always open; an end before the start runs
past midnight). The prompt marks a closed merchant and says how much gold an
open one has to buy with.

**Merchant catalog.** `core_bgl_merchant` keeps, per playthrough, the
merchants NPCs know of (`BglMerchants`). Once per bgl-life pass, and at most
every 6 real hours, the worker asks the game for its merchants with
`bgl.merchant.list` (CHIM `docs/design/bgl-economy.md`; up to 4 pages of
300): reference, name, vendor faction, editor location (matched to the
location catalog by plugin and FormID), hours and what goods it buys. Dead
and disabled merchants are left out. Every `bgl.merchant.get` read also
stores what that merchant held (up to 40 goods, each with its name, count and
value, plus `plugin` and `baseid` when the game names the owning plugin; its
gold) and, for a merchant the game had not listed, the NPC's place. Rows
stored before counts were kept hold names only, and readers take both. An
older game without `bgl.merchant.list` leaves the catalog to these reads.
A read the game answers `not_a_merchant` deletes that row with its goods; a
merchant merely missing from a later list (its cell unloaded) stays.

**Price cache.** `core_bgl_item_price` keeps, per playthrough, the value the
game last read for each item by lower-cased plugin and local base id (name,
value, game time). Every merchant read and every NPC inventory read of a
trading NPC write to it (at most 200 items per read; items created while the
game runs have no stable key and are left out). It prices the goods of the
older name-only rows, by name.

The NPC's plans rank the catalog: its open orders, the thought planted from
the UI (inception) and its last 3 thoughts. A merchant they name comes first,
then those whose goods or vendor share words with them. A trading NPC in
drive mode sees up to 8 merchants in other places (`Merchants <name> knows
of in other places`): name, place, up to 5 goods with the price of one
(base value times `bgl.trade.buy_factor`) when known, and hours, ranked that way
and then by map distance. Their places join the travel destinations after
the places the orders name, and `find` accepts a catalog merchant by name: a
merchant without a recorded position is found at its shop (a trip there, or
a stay at its side inside it). Once the NPC is at a merchant's place, the
catalog merchants there fill the run's merchant reads (still at most 2) after
the people its orders name or that it stays beside: the one it stays beside
first, then by its plans. The others at that place are named under `Other
merchants here`, so it can go over to one with `find`.

**Find asks the game.** When `find` names someone CHIM has no place for (no
recorded position, not in the merchant catalog), the worker asks the game
after the model answered and before the run is stored, with nothing locked
(`BglDrive::locate()`). A registered NPC of that exact name is asked for by
its own actors; otherwise `bgl.actor.find` (CHIM) lists the actors of that
name, dead and disabled ones left out, at most 5. `bgl.position.get` then
says where they are, and the first one whose sample resolves to a catalog
place is the target. The sample is resolved like a tracked one
(`BglManager::placeOfSample()`) but not stored, since the person need not be
on the roster. notify-server must list `bgl.actor.find`. A catalog merchant CHIM does not know yet is
registered first (`bgl.npc.register`), so its deals have a
`merchant_character_id`; plugin names are kept lower-cased, as in
`core_npc_actor`, so an NPC CHIM already knows is matched without asking, and
at most limit + 1 registrations are tried per run. At a place, the merchant
the NPC stays beside or came to find (a trip with `find` keeps that name as
`came_for` on the stay it ends in) comes first, then the one whose own shop
it is in. The catalog is world data and is not cut back on a
load.

**Several items in one action.** A sale or purchase may name
`"items": [{"item": "...", "count": n}, ...]` (at most
`BglEconomy::MAX_ITEMS`, an item named twice counts once) instead of `item`
and `count`. Each item is settled as its own ledger row, checked against what
the rows before it left (`BglEconomy::lines()`, `afterDeal()`: sold stacks
come off, gold moves between the NPC and the merchant, so a merchant's gold
runs out). The real deals go to the game in order; once one is postponed the
rest wait for `retryPending()`. An order the sale fulfils is noted on the last
real deal. The trade talk that follows describes every deal carried out with
that merchant. No extra run follows a deal (it only repeated the thought
seconds later); the NPC goes on at its next period.

**Arrivals.** While a driven NPC's travel is under way its position is due
every quarter game hour (`BglManager::TRAVEL_TRACK_GAMETS`) instead of its
track age, and the worker wakes bgl-track (`WorkerWake`) when a travel starts,
so the arrival is noticed soon after it happens instead of up to a game hour
plus the tracker's idle wait later.

notify-server must list `bgl.merchant.get`, `bgl.merchant.list` and
`bgl.transfer` in `RPC_METHODS` (restart it after an update), and the game
needs a chim.dll with those calls; an older one answers `unknown_method`,
which fails the deal (or, for the list, leaves the catalog to the reads).

## Drive mode: travel and stay

Phase 5a. With `bgl.control = drive` an NPC may also go somewhere
(one action per run, so instead of working or selling). This holds for both
schedules: a `daily` NPC is offered travel, return home, find and stay on its
one run a game day (it still never trades), and its arrival queues a run as for
a standard NPC:
`"action": {"name": "travel", "place": "...", "reason": "..."}` or
`{"name": "stay"}`. The prompt lists up to 25 places it knows the way to:
its home first (see Return home; left out while it is there), then the places
named in its open standing orders (companions only), its Background Life goals
(`background_life_goals`), a pending thought planted from the UI or a letter from
the player it received in the last 168 game hours, answered or not, even when
such a place is no city or town (a farm it works at), then every city and town of
the location catalog (`LocTypeCity`, `LocTypeTown`) and the custom locations
typed City, Town or Home on the Locations page that the playthrough sees and
that hang from a game location (the trip goes to that game location and keeps
the custom name); the place it is in, and those holding it, are left out, and
so is any location hidden from prompts on that page. The inns (`LocTypeInn`)
of the town the NPC is in are offered too, so eating or resting out in town
needs no trip, and every place of that town comes first. Each place says where
it is (`BglDrive::placeDetail()`): "here in Whiterun" for the town the NPC is
in, else the city or town that holds it and the walk, as travel estimates it
("Windpeak Inn (Dawnstar, ~8 h away)": the navmesh route when there is one,
else the straight line); a town is the nearest city or town
among the places really holding it (a house a mod hangs under a city far
outside it is in none). The merchants in other places say the same after their
place. It also says where the NPC is heading or keeping to, and its last 3 moves.

Place names may carry typos. `PlaceNameMatcher` scores a written name against
each catalog name from 0 to 1 (1 minus the typos divided by the length, without
case, accents or punctuation) and takes the best one from 0.82 up. It is used
for the texts above, for the place the model answers (among the places the
prompt offered, and only when the answer is not the exact name of another
place) and for `bgl.home`; those last two need a clear winner, 0.05 over the
next. Names of fewer than six letters must be written exactly.

**Home in prompts.** A set `bgl.home` is also named in the NPC's dialogue and other
prompts, whether or not Background Life is on (see PromptManager).

**Return home.** The NPC's `bgl.home` setting (npc, profile or global; a
location name such as `Elysium Estate`, matched to the catalog in any case;
a custom location typed City, Town or Home counts too, as the game location it
hangs from) names its home. The NPC editor's Background Life tab sets this NPC's
own value (Rules > Home Place, a search box over the location catalog, saved at once; an empty field removes it). Empty, or a name the catalog does not know, means where the
drive started. Every travel and stay row keeps `home_location_id`: that home,
or where the NPC was when the drive started (the first travel or stay after a
release). While the NPC is driven and away from it, the prompt names that
home and offers `{"name": "return_home"}`. It is stored as a `travel` with
`args.return_home = true` (refusals `no_home`, `already_home`), and on arrival
the slot is released (reason `home`) instead of switching to stay, so the
NPC's own AI and its mods' packages take over again. While that return is
under way the prompt still names the home (as the trip already in progress),
the destination list is empty so no detour is offered, and a `travel` to any
other place is refused as `going_home`. Drives stored before
this take their home from the NPC's position just before they started.

**Run on arrival.** When a travel ends and the NPC is staying there, a
manual run is queued for it (`BglTask::addManualRun`), so it acts where it
got to (sell at this market, find someone, eat) without waiting for its next
period. A return home does not queue one.

**Find.** `{"name": "find", "npc": "Name"}` sends a driven NPC to the place
where another NPC of the roster was last seen (its newest position). It is
stored as a travel with `args.find` and then stays there like any travel. The
prompt lists the others as `Where others were last seen`, but only people the
NPC has a reason to know (`BglDrive::seen()`): those it met or dealt with
(`BglConversation::findAcquaintances()`: in `characters_present` of a context
event together, a Background Life conversation, a letter between them, or a
relationship in `core_npc_sentiment_snapshot` either way), those last seen at
its home (neighbours) or in the place it is in now (strangers it can see), and
those its open orders, goals, planted thought or the player's recent letters
name (the name without its `[title]`, as a whole word). Nobody else's
whereabouts reach the prompt, so an NPC never sets out after someone it never
heard of. When several people share the name a find gives (a shopkeeper in
town and a follower of the same name far away), the one meant is, in order:
the one in the NPC's place (or one holding it, or held by it), one it knows,
one at its home, then the nearest on the map; a tie keeps recorded positions
before catalog shops. A catalog merchant whose actor CHIM registered counts as
that NPC (its `core_npc_actor` link is read when `character_id` is empty).
When the other NPC
was last seen in the place the NPC is already in (or one that holds it), the
find is a stay beside that person instead: a `stay` row with `args.find`,
`args.near` (the person's first actor, `{plugin, refid}`) and intent
`socialize` unless the model gave one. `bgl.drive` then targets the person's
reference (`{"reference": {...}}`) instead of the location's marker, so the
stay package walks the NPC over to them and keeps it within 512 units, and
resends keep that target. The prompt says the NPC is with that person, the
same find again is `already_staying`, and a plain stay leaves their side.
Refusals: `unknown_npc` (not on the roster, or the NPC itself),
`already_there` (the person in the same place has no actor the game knows),
`already_staying`, `too_tired`, `no_place`.

**Needs: the 8/8/8 day.** A stay carries an intent:
`{"name": "stay", "intent": "sleep|eat|work|socialize|relax"}` (none, or an
unknown one, is `relax`), kept in `args.intent`. Sleep and eat ask the game
for the slot's sleep and eat packages (`bgl.drive` modes `sleep` and `eat`);
work, socialize and relax keep the plain stay package. A game that answers
`mode_unavailable` or `bad_params` to sleep or eat (an older CHIM.esp or DLL)
gets a plain stay instead, and `args.mode` keeps what the game ran so resends
ask for the same mode. A stay at the same place with another intent is a new
stay; only the same intent is `already_staying`.

`BglNeeds` counts the NPC's last 48 game hours from its executed travel, stay
and release rows (each lasts until the next one): travel, each intent, and
`own` for a release (its own routine, which includes its sleep). Hours awake
run from the end of the last sleep or own stretch. The prompt then says when
it is night (22:00 to 06:00), when the NPC has been awake 16 hours or more,
how its 48 hours went, and that a day is roughly 8 hours of sleep, 8 of work
and 8 of meals, company and rest. This is advice; the one hard rule is
`bgl.needs.max_awake_hours` (global, 12 to 72, default 30): past it a new
travel is refused as `too_tired`, while `return_home` and stays still work.

**Sleep.** A driven `standard` NPC whose newest executed drive row is a sleep
stay gets no scheduled run until it has slept `BglNeeds::SLEEP_HOURS` (6)
game hours without a break (`BglNeeds::asleepSince()`: a refused
`already_staying` does not restart the stretch). Then one run is due whatever
its slot, and its prompt says the NPC slept N hours and wakes up now. If it
sleeps on after that run, its slots and the one-hour gap count again. The
check comes with every pass of the worker; a manual run, a letter request or
an arrival still runs while it sleeps. A stay refused as `already_staying` is
told as carrying on ("kept sleeping at ..."), not as a failure.

`BglDrive::propose()` checks the action inside the run's guard and writes a
`core_bgl_history` row (`proposed`, or `rejected` with `not_driven`,
`unknown_place`, `already_there`, `already_staying`, `no_place`, `too_tired` or `going_home`). The same
travel proposed again while it runs is not refused: it is sent to the game
once more (args `repeat: true`, the first start kept), so a lost slot is filled
and the package re-evaluated. Once the run is stored, with nothing locked,
`BglDrive::execute()` calls `bgl.drive` with the location's plugin and FormID;
the row becomes `executed` (with the slot, the distance and the walking
estimate: the navmesh route's hours when the game uploaded its graph (see
"Travel routes on the navmesh"), else distance ÷ 14 400 units per game hour,
at least 1 hour, 12 when nothing is known; a known route wins over the game's
straight distance) or `failed` with the game's code (`no_free_slot`,
`has_order`, `player_teammate`, `in_other_quest_alias`, ...). When the game
cannot be reached (not connected, paused, busy, or notify-server refusing the
call) nothing is decided: the row stays `proposed`, each `bgl-track` pass asks
the game again, and after 6 game hours unsent it fails as `expired` (or
`not_driven` when the NPC is no longer driven). notify-server must list
`bgl.drive`, `bgl.release`, `bgl.drive.list`, `bgl.arrive`, `bgl.drive.for_dialogue` and
`bgl.release.for_dialogue` in `RPC_METHODS` (restart it
after an update). The NPC's drive
state is its newest `travel`, `stay` or `release` row that is proposed or
executed.

An ordinary drive on a load names `playthrough_id`, `session_id` and a new
`assignment_id`. notify-server forwards that scope only when all three are
lowercase UUIDs, and only from the socket it sent the call to while that
socket is still the newest game. A legacy answer that leaves the scope out
still completes the drive and stores no proof. A partial answer is dropped.
Proof is kept only when a later `bgl.drive.list` repeats the same token,
actor, mode, target and slot. A slot that is missing those fields, or whose
assignment id is not a token, is not treated as proof that the id is gone.
The dialogue prompt may repeat a listed proof only for the answering
listener's runtime id, on an ordinary direct line, and only while that load
is still active. The sentence uses the mode stored on the row (`travel`,
`stay`, `sleep` or `eat`). A sleep or eat that fell back to stay is told as
a stay, without the proposed reason. A permitted reason is quoted data in
that system instruction; `arrived` is omitted. A newer failed drive hides an
older proof. Return home from dialogue does not use this proof.

When an enrolled, driven NPC enables `bgl.dialogue_return_home`, direct dialogue can
propose a trip to its known home. The proposal carries the actor, request, closing
message and load in `args.dialogue`. The worker waits for confirmed closing-line
playback, claims the trip once, and can prove a lost reply from the matching game
slot. Dialogue travel finishes by walking. It uses a scoped release after arrival
and does not use the ordinary out-of-sight arrival shortcut.

Each `bgl-track` run then settles drive mode (`BglDrive::supervise()`):

- a postponed proposal is sent again;
- a travelling NPC whose newest position (read every game hour for driven
  NPCs) is in its destination, or a place inside it, switches to `stay`
  there (reason `arrived`);
- a travel still not done after 1.5 times its estimate, with the NPC away
  from the player (its newest position not loaded) and on a CHIM.esp package,
  is finished by `bgl.arrive`: the game moves the NPC to the target marker,
  as a wait, a sleep or fast travel passes the hours at once and the engine
  does not walk it there. The game refuses when the NPC or the target is near
  the player (`actor_loaded`, `target_loaded`); the travel then goes on;
- a travel not done after twice its estimate (at least 6 game hours, as a
  wait or sleep passes hours at once) is released as `stuck` when the NPC was
  seen on a CHIM.esp package; when it never was, the game did not take the
  order, so it is sent once more, and released as `not_started` the next time;
- an NPC whose control went back to `observe`, or that left the roster, is
  released (`not_driven`, `off_roster`), except on a travel it agreed to in conversation
  (`travel_to`, `args.requested`): that one runs for any NPC, its position is read every quarter
  game hour when it is off the roster, and at the destination the NPC is released (`arrived`);
- an NPC whose meetup with another NPC sets off within one game hour, or is
  under way, is released (`meetup`), and a new drive for it is refused
  (`meetup_due`) until the meetup ends, so the game can hand it to its schedule
  (see ScheduleManager, Meetups between NPCs);
- `bgl.drive.list` is compared with the drive states, and every slot held by
  an NPC the server does not drive at this point of the timeline (an older
  save) is released, and an executed travel or stay that no slot holds (the
  game lost it, for example on loading a save made before it) is sent again;
  nothing is compared while the game answers `available: false`;
- an NPC the player reset in the game with the CHIM reset key (`player_released` in
  `bgl.drive.list`) is not sent again: its drive ends with a `release` row (reason `player`), and
  `bgl.release` tells the game the reset was seen. Until then the game refuses `bgl.drive` for
  it with `player_released`, so a drive decided before the reset never takes the NPC again.

### `POST /api/v1/bgl/drive`

Debug commands for a driven NPC, shown on the roster as **Re-send** and
**Release** next to Run now: `{"character_id": N, "operation": "resend"}` sends
the NPC's travel or stay to the game again (the DLL re-evaluates its package),
and `"operation": "release"` frees its slot and writes a `release` row (reason
`manual`). Only for the UI: `X-Chim-Request: bgl-drive` from a page of this
server.

- `200 {"type": "bgl.drive.done", "done": "resent"|"released", "state": {...}|null}`
- `409 {"error": "no_playthrough"|"no_game_time"|"no_actor"|"not_driven"}`
- `502 {"error": "<game code>"|"game_unavailable"}`

Moves show in the journal (kind `move`) and the overview has `drive`
(`{action, place, status}` or null). The game side and the records are in
CHIM `docs/design/bgl-drive.md`.

## Travel routes on the navmesh

The CHIM plugin builds the navmesh graph of the player's load order at game
start: every navmesh of the game's navigation map as a node (its approximate
centre and its worldspace or interior cell), joined by the navigation map's
links, the edge links of each navmesh record in the plugin files and doors
(CHIM `client/docs/design/bgl-nav-graph.md`). It uploads the graph once per
load order. `BglRoutes` keeps it; `BglRouteFinder` finds routes on it in
memory.

| Table | What it holds |
| --- | --- |
| `core_bgl_nav_graph` | One graph per signature: the load order (`plugins`), each frame as uploaded (`frames`: runtime id and interior flag, resolved to plugin and FormID when the graph is loaded, so a load order that arrives after the graph still counts), the nodes and edges as JSON text, and `last_seen_at`. The graph a game reported last is the one routes use. At most 3 are kept (`BglNavDAO::KEEP_GRAPHS`). |
| `core_bgl_nav_route` | The route between two catalog locations on one graph: the map points it was found for (`ends`), its `length` in game units (null when the graph joins no nodes near both) and its line (`points`, at most 200). Cached once found, also when there is none, but not when the search gave up at its step limit; found again when a place's map position moved or the worldspace maps changed (`ends` carries a digest of them, so a route searched while a location export moved a worldspace is never reused). |

Neither table belongs to a playthrough: a graph describes the game files.

**Routes.** `BglDrive::route()` takes two catalog locations, their map points
(an interior takes the point of the nearest place holding it, as before) and
asks `BglRoutes::between()`. Each end snaps to one of the 8 nearest navmeshes
of that map, the pair in the same connected part with the shortest snaps
wins, then A* finds the path (steps inside a frame cost the distance between
navmesh centres, a step through a door 256 units; at most 200,000 steps).
The length counts the snaps too; hours are length ÷ 14,400, at least 1. The
first route of a process loads the graph (about 25 ms for 15,000 navmeshes);
a route takes about 5 ms and is then cached, so travel, prompts and the
courier read it from the database.

- **Travel.** `execute()` stores the route's hours as `eta_hours`, or the old
  straight estimate when there is no route. A travel sent again keeps its
  first estimate unless the route now says it takes longer: once a travel
  started its estimate may grow, never shrink, so the 1.5x arrival and the
  stuck release never come sooner. Without a route a travel sent again keeps
  its first estimate as before. `args.from_location_id` records where a
  proposed travel starts, so a postponed one still finds its route;
  `args.route_from_location_id` records where an executed travel's route starts.
- **Prompts.** `placeDetail()` says "~N h away" from the route's length.
- **Map.** The roster's `drive.route` is a travel's cached route line; the map
  draws the part still ahead of the NPC as a dashed line behind its pin. It
  never searches for a route.
- **Courier.** A letter from the player arrives after the walk from where the
  player was when the courier took it to where the NPC was last seen, at
  least `bgl.courier.delay_hours`.

Without a graph, or for places the graph does not join, everything keeps the
straight distance. A failed route lookup is logged and counts as no route.

### `POST /api/v1/bgl/nav-graph`

From the game, no login, body at most 8 MB:

- `{"type": "bgl.nav.graph.check", "signature"}` →
  `200 {"type": "bgl.nav.graph.status", "signature", "known"}`. A known graph
  becomes the one routes use.
- `{"type": "bgl.nav.graph", "signature", "plugins", "frames": [{"rid",
  "interior"}], "nodes": [frame, x, y, z, ...], "edges": [a, b, ...]}` →
  `200 {"type": "bgl.nav.graph.stored", "signature", "known": true, "nodes",
  "edges"}`. At most 100,000 nodes, 400,000 edges and 20,000 frames; frame
  rids are resolved through the current load order.
- `400` malformed, `413` too large, `503` server failure.

## Conversations between NPCs

Phase 6. After a run, a roster NPC may talk with one person
(`BglConversation`, called by `BglLifeWorker::converse()` with nothing locked;
a failure never fails the run):

- **After a deal.** When the run's real deal with a merchant was carried out
  in the game (ledger `executed` with a `merchant_character_id`), the NPC and
  that merchant have a short exchange about it: the prompt gets the deal as
  `BglEconomy::describe()` words it. Sales at the market have no merchant and
  get none.
- **While staying.** Otherwise, when the NPC's drive state is a `stay` to
  rest or for company (`relax` or `socialize`; not to sleep, eat or work),
  the game lists the people near it
  (`bgl.nearby.get`, radius 4800 units outdoors, the whole cell indoors, at
  most 20, on the roster or not; see CHIM `docs/design/bgl-conversations.md`).
  A person the NPC talked with less than 4 game hours ago, in either
  direction, is left out. The person the NPC went to find (the stay's
  `args.find`), when near, comes first; then people on the roster, then
  people CHIM knows, then the rest; one of them is picked at random. A person CHIM does
  not know is registered first: `bgl.npc.register` makes the game send its
  `npc.add`, and the server waits up to 3 seconds for its `character_id`
  (without it the conversation still happens, but only the roster NPC
  remembers it).

At most one conversation per run, or with a chain one with the merchant after
the deal and one near where the NPC settles, within the Background Life budget of LLM
calls (purpose `worker.bgl-conversation`, counted with the runs), and none
while `bgl.llm_enabled` pauses requests. One model call writes it from the
template `workers/BglLife/templates/conversation.txt` (prompt wording
`background_life_conversation`): both profiles (the CHIM profile texts and the
last two thoughts; for a person without a profile, what the game said: sex,
race, class, guard, merchant), the scene (date, time, place, what the NPC is
doing, the deal and, for a catalog merchant among the two, up to 15 goods it
held when last read with count and price) and `dialogue.reply_language`. The answer is
`{"lines": [{"speaker", "text"}], "summary"}`: 2 to 8 lines said by the two
people (other speakers and empty lines are dropped; a name may be given by its
first word), each at most 400 characters. An optional
`"meet": {"place", "time": "HH:MM", "minutes", "day": "today"|"tomorrow"}` is a
meetup they agreed on; with a partner CHIM knows it may become linked schedules
for both (ScheduleManager README, Meetups between NPCs). An unusable `meet` is
ignored and never fails the conversation.

It is stored in `core_bgl_conversation` (`character_id` the roster NPC,
`partner_character_id` or null, `partner_name`, the partner's plugin and
FormID, `location_id`, `kind` `stay` or `trade`, `ledger_id` of the deal,
`lines`, `summary`) and as a `bgl.conversation` context event whose
characters are the people CHIM knows, with no party: only they have it in
their history, and it is summarized into their memories. The journal lists it
as kind `conversation` (`partner_character_id`, `partner_name`, `occasion`,
`lines`, `text` = the summary) for both people, and the History shows it with
its lines. notify-server must list `bgl.nearby.get` and `bgl.npc.register` in
`RPC_METHODS`.

## Timeline

`core_bgl_position`, `core_bgl_history`, `core_bgl_run`, `core_npc_diary` (every source),
`core_bgl_letter`, `core_bgl_letter_courier_receipt`, `core_bgl_task` (Run now requests and standing orders), `core_bgl_ledger` and `core_bgl_conversation` are trimmed on load like every other
timeline table: rows after the save point are deleted, and their memories with
them. `core_bgl_history` is filled from phase 3, one row per proposed action
with its status.
