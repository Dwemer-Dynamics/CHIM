# SaveState: DLL contract

What the DLL has to do so the server's NPC data follows the save the player
is playing. Also the server's answer to the DLL proposal "support runtime
(FF) references" of 2026-10-28.

## How the server sees time

The server keeps **one timeline per playthrough**:

- When the player saves, the server records each NPC's runtime at that save.
- When the player loads a save, that runtime goes back to the save.
  Everything after it on that playthrough is discarded and never happened:
  NPCs registered later are kept but made inactive, and dialogue still waiting
  to be delivered is cancelled.
  Example: the player dies, the game reloads the last save, and the server
  drops whatever happened between that save and the death.

Another playthrough keeps its own history and save points. The authored NPC
profile, NPC settings and global settings are shared. The actor map is shared
too and is not rewound.

## What the DLL has to do

1. Create and keep a `playthrough_id`.
2. Call `save/created` every time the game saves.
3. Call `save/loaded` every time a save finishes loading.
4. Send `gamets` in every `npc.add`. **This is a breaking change:** `npc.add`
   without `gamets` now answers `400`.
5. Create a new `session_id` for every load and new game, send it with
   dialogue and `npc.add`, and drop every result that echoes another one
   (see "Session ID" below).

### 1. Playthrough ID

When a new game starts, create a random UUID and store it in the SKSE
co-save, so every save of that character carries it and loading restores
it. A save without a stored ID (made before this feature, or by a test
setup without the plugin) gets a UUID made from its save file name, so
loading the same file again, even after the game restarts, keeps one
playthrough (2026-12-16).

Lowercase or uppercase both work; the server stores it lowercase.

### 2. Save

`POST /api/v1/save/created`, sent after every save: manual, quick, and auto
saves.

```json
{ "type": "save.created", "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77", "gamets": 123456 }
```

`gamets` is the in-game time of the save, the same value and scale as in
`dialogue.request`: `GameDaysPassed` × 10,000,000 as an integer, not seconds.

Response `200`:

```json
{ "type": "save.recorded", "playthrough_switched": false, "npcs_copied": 3 }
```

The `save/created` a new game sends at its start, before any save exists,
carries `"new_game": true` (2026-12-16). The server then makes the
playthrough active but records no save point and copies no NPC, because
there is no save on disk to load and the game clock may still hold the
previous game's time. An older server ignores the field.

### 3. Load

`POST /api/v1/save/loaded`, sent after a save has finished loading and
**before** any other request for that game, with the `gamets` stored in the
loaded save. It must be exactly the value sent with `save/created` for that
save, so store it in the co-save at save time.

```json
{ "type": "save.loaded", "playthrough_id": "3f2b8c1e-6a4d-4f7e-9b1a-2c5d8e0f4a77", "gamets": 120000 }
```

Response `200`:

```json
{
  "type": "save.restored",
  "playthrough_switched": false,
  "npcs_restored": 2,
  "npcs_deleted": 1,
  "messages_cancelled": 0,
  "context_events_discarded": 0
}
```

Both endpoints finish their work before answering: once the `200` arrives,
the server data matches the save. When the `save/loaded` of the game being
played, or a new game's `save/created`, cannot reach the server at all, the
DLL sends it again when the link comes back, before anything else it sends
then (2026-12-16). A request the server answered, even with an error, is not
repeated. Wait for it before sending `npc.add` or
dialogue for the loaded game. Errors: `400 {"error": ...}` for a malformed
request (nothing changed), `503` for a server failure.

After a load:

- **NPCs registered after the save point are kept, inactive.** They keep
  their authored data and actor links but lose their activation and
  Recollections (internally middle-term), so meeting the same placed actor again reuses its
  `character_id`.
- **Actor links are not rewound.** The server never saves or restores which
  NPC a refid belongs to (`core_npc_actor`): after a load a refid, above all
  a runtime (`FF`) one, may name another actor. Links stay as they were
  before the load, including renames and relinks made after the save. Send
  `npc.add` for every actor that appears after the load; it corrects the
  link (a reused `FF` rid with another name gets a new NPC). Do not trust a
  `character_id` the DLL cached for a refid before the load.
- **Pending dialogue is cancelled.** Messages announced before the load may
  answer as cancelled when fetched; drop them.
- **Context events after the save point are discarded**, so NPCs will not
  remember them. `context_events_discarded` says how many.
- **A large rollback is archived, not lost.** When the discarded rows span at
  least `timeline.rollback_prompt_days` in-game days (default 1), the answer
  also carries a `rollback` object (below). The live data is the same either
  way; the player only decides whether the archive is kept.
- **Loading a save from a kept timeline puts it back.** When the loaded
  `gamets` matches a save the archive of a kept or unanswered branch holds,
  and no live save point has it, the server returns to that timeline: what
  was played since the branch's starting save is cut (and archived as a new
  branch when it is long enough, which the answer's `rollback` then names),
  the archived rows go back with their own ids, and the load to `gamets`
  follows. The answer carries `timeline_returned: {branch_id, events,
  memories}` and the branch becomes `restored`. The return is skipped, and
  the load runs as a plain one, when a later cut already removed the
  branch's starting save point or a row cannot be put back. Rows outside the
  archived tables (plugin save stores, schedule outcomes, Background Life
  positions) follow the load as usual.

#### `rollback` and the player's answer (2026-12-02)

```json
"rollback": {
  "branch_id": "b3c1…", "status": "pending",
  "from_gamets": 120000, "to_gamets": 30120000, "days": 3.0,
  "events": 41, "memories": 6,
  "decision_path": "/api/v1/save/rollback-decision"
}
```

Show it to the player once the game world is free, for example "You went
back 3 days. 41 events and 6 memories happened after this save. Keep them as
another timeline, or delete them?", then post the answer:

`POST /api/v1/save/rollback-decision`

```json
{ "type": "save.rollback_decision", "playthrough_id": "3f2b8c1e-…", "branch_id": "b3c1…", "decision": "keep" }
```

`decision` is `keep` or `delete`. `200 {outcome, changed, branch}`; `404
not_found` for a branch of another playthrough; `409 discarded` when a
deleted branch is kept, and `409 restored` for a branch a load put back. The same answer again is accepted unchanged. Nothing
waits for it: an ignored prompt leaves the branch pending, which keeps it, and
the Control Panel lists it for later. A `save/created` answer can carry the
same field when a save made earlier than recorded events (a missed load) is
archived.

### Another playthrough

If `playthrough_id` differs from the one the server is following (new game,
or another character), the server switches to it and answers
`"playthrough_switched": true`. The previous playthrough's history and save
points stay. Its runtime is parked. A load then applies the entered
playthrough's runtime at that save, or an empty runtime when that
playthrough has no earlier copy. The shared profile, NPC settings and global
settings stay. Actor links are still not rewound. On a brand-new
playthrough the live activation, generated documents, plugin data and
creation time are cleared so the previous game does not leak in; loading a
save of an NPC first met after that save still clears those of that NPC.

A new game is noticed at its first save or load, so send `save/created` (or
`save/loaded`) as early as the game allows.

### Server-side playthrough copies

`Playthrough::copyNpcRuntime()` returns a version 2 copy of one playthrough:
its NPC runtime, retained NPC history and save points, the rows of every
`PlaythroughDAO::COPY_TABLES` table (events, memories, diaries, private
thoughts, dynamic profiles, task and schedule progress and
marks, AI quests, milestones, vanilla quest decisions, Oghma, Background Life,
narrator checkpoints and transcripts, places visited, character creation and
plugin data) and the player's background, speech style and appearance. Rows
keep their ids; memory embeddings are left out and rebuilt by the embedding
worker. Logs, queues, per-load leases, Background Life positions and prices,
vision descriptions, assistant chats and the copies themselves stay out.

`Playthrough::restoreNpcRuntime()` accepts a server-created copy for its
original inactive playthrough and replaces all of that in one transaction. A
version 2 copy carries its own save points and marks, so it restores whatever
was saved since. A version 1 copy (runtime, history and save points only) is
still restored only while the playthrough's save points match it exactly. A
copied row whose parent is gone, such as an NPC deleted since, refuses the
whole restore. Load a game save after restoring to project the copied runtime.
Global settings, shared authored NPC fields, task and schedule definitions and
actor links stay as stored. The copy does not include the Skyrim save itself.

### Session ID (2026-11-06)

The DLL drops stale work after a load:

- On every load and every new game the DLL creates a random lowercase UUID,
  `session_id`. It identifies that one load of the game, not the playthrough:
  loading the same save twice gives two sessions.
- It sends `session_id` at the top level of every `dialogue.request`,
  `user.input` and `npc.add`. There it is **required** (`400` without it).
  The server keeps the value unchanged, never fills it in from anything
  else, and echoes it at the top level of every result it pushes:
  `dialogue.result` (player line and NPC lines) and `npc.add.result`
  (managed, rejected and failed). `npc.add` also carries a `request_id` the
  DLL makes for each attempt; it is echoed the same way. See
  `../NpcRegistration/README.md`.
- It may send `session_id` with `save/created` and `save/loaded` too; there
  it is optional. Reuse the same ID when retrying a load.
- The DLL drops any result whose `session_id` is not the current one, and an
  `npc.add.result` whose `request_id` is not the agent's latest attempt.

The server does not use `session_id` as a general timeline gate. Automatic companion comments check a separate witness on the active playthrough row.

If the active playthrough last loaded the same session and game time, a retry
returns zero counts without changing the timeline, cancelling dialogue or
notifying plugins again. A lost rollback question is not shown again.
Its branch stays archived. A save alone never marks a load complete.
Restoring a runtime copy clears the last load session.

Every save and each new or sessionless load advances the internal
`control_revision` that background workers compare before publishing.

`dialogue.request` also names the `playthrough_id` the line was spoken in.
It is admitted only while that playthrough is the active one:
`409 {"error": "inactive_playthrough"}` otherwise. The active playthrough is
never used in its place.

The fields of the retired guarded protocol are refused with a `400` naming
the field: `operation_id`, `client_load_id`, `expected_control_revision`,
`load_generation`, `starts_load` and `registration_protocol` on save/load,
and `load_generation` and `client_load_id` on `dialogue.request`.
`GET /api/v1/save/state` and `GET /api/v1/npc/receipt` were removed (`404`).

**Paired release.** This contract needs the matching DLL, and both must be
updated together:

- An older DLL with this server: it reads `save/state` first, gets `404` and
  stops with "unsupported server". Its guarded saves and loads, and its
  dialogue and `npc.add` without `session_id`, would be refused with `400`.
  The player gets no chat and nothing is corrupted.
- The new DLL with an older server: dialogue is refused
  (`409 origin_required`, or `400` for the missing fence fields), saves and
  loads get `upgrade_required` on a database already in guarded mode, and
  results carry no `session_id`, so the DLL drops them.

The release schema omits the retired guarded protocol tables and columns.

### Player background (2026-11-05)

Each playthrough keeps one background the player writes about their
character, up to 4000 characters, stored exactly as written. It belongs to the
`playthrough_id`, not to a save, so the DLL sends nothing for it:

- Loading an older save of the same playthrough keeps the current background.
- Switching to another playthrough and back keeps both backgrounds.
- A playthrough seen for the first time starts with an empty background.

It is edited in the configuration UI (View on a playthrough) or through
`GET`/`PUT /api/v1/edit/playthrough/{playthrough_id}/background`, which call
`Playthrough::readBackground()` and `Playthrough::updateBackground()` with
the revision last read; see `api/v1/editing/README.md`.

### Player info on save and load (2026-12-08)

`save/created` and `save/loaded` may carry an optional `player` object with
the character the game is playing. The UI shows a playthrough as a "save"
labelled from these values:

```json
{ "type": "save.created", "playthrough_id": "…", "gamets": 123, "session_id": "…",
  "player": { "name": "Varek", "race": "Nord", "level": 23, "location": "Whiterun",
              "save_file": "Save 12 - Varek  Whiterun  03.10.12" } }
```

- Every key is optional, and an empty string means unknown.
  - `name` and `race` are UTF-8 text of at most 64 bytes, and `location` of at most 128 bytes.
  - `save_file` is the SKSE save name of the save made or loaded, at most 256 bytes.
  - `level` is an integer from 1 to 1000.
- Race is the display name ("Nord"), and location is the current cell's or location's display name.
- Text is trimmed. Unknown keys are ignored.
- The values are stored on `core_playthrough` (`character_name`, `character_race`, `character_level`,
  `last_location`, `last_save_file`) in the same transaction as the save or load.
  A missing key, or an empty one, keeps the stored value.
- **A malformed `player` never fails the save or load.** That covers a non-object, a value of the wrong type,
  text over its limit, invalid UTF-8, a control character, or a level out of range. The server logs one
  `SaveState` warning, ignores the whole object, and applies the signal as before.
  A signal without `player` behaves exactly as it did before this field existed.
- Every applied save or load sets `last_played_at`, with or without `player`.
- The request body limit is 8192 bytes, and JSON may nest at most 8 levels deep.

The player's own name for a save (`save_name`) is never sent by the DLL. It is set only through
`POST /api/v1/edit/save-name` (see `api/v1/editing/README.md`).

### 4. `npc.add` with `gamets`

`gamets` goes at the top level, as in `dialogue.request`, with `session_id`
and `request_id`:

```json
{
  "type": "npc.add",
  "session_id": "5b0c3e2a-7d41-4f6e-9a2b-1c3d5e7f9a0b",
  "request_id": "c1d2e3f4-a5b6-4c7d-8e9f-0a1b2c3d4e5f",
  "gamets": 123456,
  "npc": { "rid": "0001A694", "plugin": "Skyrim.esm", "name": "Lydia" }
}
```

It places the NPC in the timeline: loading a save older than this moment
makes it inactive again. Everything else in `npc.add` is unchanged; see
`../NpcRegistration/README.md`.

## Answer to the FF (runtime reference) proposal

Accepted with these changes. **Implemented (2026-11-05)**, but without the
playthrough scope: the database holds a single playthrough, so an `FF` actor
is identified by its rid alone and `playthrough_id` is not needed. The
contract is in `../NpcRegistration/README.md` ("Runtime (`FF`) actors").
Loading a save from before the game reused an `FF` rid keeps the rid linked
to the newer NPC (since 2026-11-06 the link is not given back to the previous
one); the next `npc.add` for that rid corrects it.

- **Identity:** `(playthrough_id, rid)`, as proposed. `playthrough_id` goes
  inside `npc` for `FF` rids; it is ignored for normal rids, so it may always
  be sent.
- **Reused IDs are detected by name**, not by template. RealNames Extended
  gives every spawned NPC its own name ("Buck Rogers [Bandit]"). If an `FF`
  rid arrives with a different name than the NPC stored for it, the old one
  is marked deleted and a new NPC is created (`created: true`). Template
  fields are still welcome, for information. Known limits: two NPCs with the
  same name reusing the same rid count as one, and an `FF` actor renamed in
  game counts as a new NPC.
- **Branched saves:** not an issue, because loading always returns to one
  timeline (see above). `FF` NPCs created after a loaded save are kept,
  inactive, with their links; an `FF` rid the game hands out again after a
  reload is matched by name at its next `npc.add`.
- **Cleanup:** not decided yet; history is already limited to the last saves.
- **Scope field:** explicit `playthrough_id` in each request, as proposed.
- **`reference_type`** stays `actor` for `FF` references too. The `FF` prefix
  already tells it is a runtime actor.
- **New rejection reason:** `missing_playthrough_id`.

So on the DLL side, the playthrough ID from this document is the same one
the `FF` work will use.
