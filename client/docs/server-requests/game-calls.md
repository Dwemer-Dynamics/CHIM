# Game calls from the server (`rpc.request`)

Status: implemented on both sides, 2026-11-03. Not yet tested in game.

The server can call the plugin and wait for the answer. It replaces the old
ScriptProxy, which could only send commands. The server's side is described in
chim `managers/GameRpc/README.md`.

## Messages

The server sends, on the WebSocket:

```json
{"type": "rpc.request", "id": "rpc-42", "method": "actor.inventory.get", "params": {"plugin": "Skyrim.esm", "refid": "0001A694"}, "timeout_ms": 3000}
```

The plugin answers on the same WebSocket, with the same `id`:

```json
{"type": "rpc.response", "id": "rpc-42", "ok": true, "result": {"actor": {"rid": "0001A694", "name": "Lydia"}, "items": [{"rid": "00012EB7", "plugin": "Skyrim.esm", "name": "Iron Sword", "type": "WEAP", "count": 1, "equipped": true, "value": 25, "weight": 9.0}], "gold": 120, "truncated": false}}
{"type": "rpc.response", "id": "rpc-42", "ok": false, "error": {"code": "actor_not_found", "message": "..."}}
```

Error codes: `unknown_method`, `bad_params`, `actor_not_found`, `not_in_game`
(no loaded game or the required player update service is unavailable), `busy` (more than 16 game calls waiting),
`internal_error`.

## How the plugin handles a call

1. `ServerSocket` reads the frame and `GameEvents::onServerMessage` hands it to
   `RpcDispatcher` (socket thread).
2. `RpcDispatcher` refuses bad calls at once. Most game calls use `AddTask`.
   Bound calls for the player summary, quest progress, active quests and the
   dialogue journal are served one per qualified player update, including with
   push-to-talk disabled. If the hook is unavailable or the update is rejected
   by the actor-thread guard, those calls answer `not_in_game`. A call past its
   `timeout_ms` is skipped, because the server has already given up on it.
3. The answer goes through `ServerSocket::send`, which only queues it. A
   separate sender thread writes it, so the game thread never waits on the
   network.

## Methods

| Method | Runs on | Code |
|---|---|---|
| `ping` | socket thread | `RpcDispatcher` |
| `actor.inventory.get` | game thread | `InventoryRpc` → `ReferenceResolver::findActor` + `ActorInventory` |
| `bgl.position.get` | game thread | `BglPositionRpc` → `ReferenceResolver::findActor` + `ActorPosition` |
| `game.state` | game thread | `GameStateRpc` → `{paused, menus}` from `UI::GameIsPaused`; it times out while the system pauses the game, which the server also reads as paused (Background Life runs wait) |
| `bgl.merchant.get` | game thread | `BglEconomyRpc` → vendor faction, merchant container + `ActorInventory` (see `docs/design/bgl-economy.md`) |
| `bgl.merchant.list` | game thread | `BglEconomyRpc` → every merchant in the form map with its home location, hours and buy flags, paged (see `docs/design/bgl-economy.md`) |
| `bgl.transfer` | game thread | `BglEconomyRpc` → checked item and gold moves of one deal, or a work shift's produced item and pay (see `docs/design/bgl-economy.md`) |
| `bgl.item.find` | game thread | `BglEconomyRpc` → producible items (misc, ingredient, food) by display name from the form map (see `docs/design/bgl-economy.md`) |
| `bgl.nearby.get` | game thread | `BglNearbyRpc` → people near an NPC from every process list, low process included (see `docs/design/bgl-conversations.md`) |
| `bgl.npc.register` | game thread | `BglNearbyRpc` → `NpcRegistration::registerActor` at any distance (see `docs/design/bgl-conversations.md`) |
| `bgl.actor.find` | game thread | `BglNearbyRpc` → actors by display name from the form map, loaded or not (see `docs/design/bgl-conversations.md`) |
| `ai_quest.progress.get` | game thread, bound | `QuestProgressRpc` → `QuestProgress::read` |
| `ai_quest.progress.advance` | game thread, bound | `QuestProgressRpc` → `QuestProgress::advance` |
| `quests.active.get` | game thread, bound | `ActiveQuestsRpc` → `QuestJournal::readActive` |
| `book.lookup` | game thread | `BookLookupRpc` |
| `ai_quest.assets.sync` | game thread | `QuestAssets` → places an AI quest step's NPCs, items and letters (see `docs/design/quest-assets.md`) |
| `ai_quest.assets.retain` | game thread | `QuestAssets` → deletes the world objects of quests no longer activated |

`ActorInventory` is the generic reader: it knows nothing about calls or
sockets, so a later inventory sync can reuse it. Gold is reported apart, and
non-playable weapons and armor are left out. At most 500 stacks are sent;
`truncated` says when more were left out.

`DialogueRequests::sendTo` also reads the listener's inventory once for every
typed and push-to-talk player line, on the game thread, and sends a reduced
copy as `dialogue.request` `listener_inventory` (no call is involved):
`owner_rid` (the same rid as `routing.listener_rid`), at most 64 items of
`{name, count, equipped}`, `gold` and `truncated`, in at most 16384 bytes of
compact JSON. Names have invalid UTF-8 replaced by U+FFFD and control
characters removed, are trimmed and cut to 160 bytes, and become
`Unnamed item` when empty. Items are sorted equipped first, then by name and
FormID. When the reader stopped at 500 stacks, `gold` is `null` (unknown)
and `truncated` is true; `truncated` is also true when items were left out
to stay within the limits. Reading the inventory is not bounded in frame
time: `GetInventory` builds the whole engine inventory first.

The actor is named by `plugin` + `refid`, the FormID local to the plugin, as
the server stores actors; `TESDataHandler::LookupForm` places it in the
current load order. A runtime `FF` reference is named by `rid` instead.

## Book lookup

`book.lookup` copies the text of one book or note the reader or the player
already holds. It does not open the book menu or change what anyone carries.
Params are `session_id`, `reader.rid` and `title`. An optional `base_rid` is
that book's base FormID as eight uppercase hexadecimal digits, never
`00000000`. Any other value is `bad_params`. An optional `query` is a JSON
boolean. Any other type is `bad_params`. `query` true together with
`base_rid` is `bad_params`, including when that base RID would itself be
invalid. `query` false, or no `query` field, keeps the exact title and
`base_rid` search and does not add `query` to the answer.

Without `base_rid`, the title is compared as before: the reader first, then
the player, and only stacks with a positive count. With `base_rid`, those
same walks keep only a book or note whose base FormID is exactly that value,
and the title is compared after that. A different form is never used, and
the id is never used to read a form that nobody holds. A same-titled item
that is not that form does not make the outcome `nonbook`; the outcome is
`missing` unless that exact book or note is held. More than 4096 inventory
entries is still `incomplete`, and the other holder is not searched.

With `query` true, `title` is the admitted request text, still required and
still at most 512 bytes. The plugin does not rewrite that text. The answer
repeats `"query": true` on every successful outcome (`found`, `missing`,
`ambiguous`, `incomplete`). Error responses are unchanged and do not add
`query`. Not yet tested in game.

The reader inventory is walked first, then the player. Only a book or note
with a positive count and a name is eligible. Items that are not books or
notes are ignored, so a query does not return `nonbook`. No world reference
and no global form lookup is used. A held entry answers to two names: its
inventory display name (the name the dialogue inventory shows, such as a quest
or custom name) and its base object name. Both the exact search and the query
compare against either one. Spaces, tabs and line breaks at either end, and a
leading read marker (any "*" characters and the spaces after them, which
book-tracking mods add to books the player has read), are ignored on both the
requested title and the held names. The `book.title` in a `found` answer is the
base name without that marker. Each lookup logs one `book_lookup` line with the
requested title, outcome, the matched name and up to 12 held book names. Exact name matches are preferred to word matches, and those exact
matches must still be one base FormID. When no exact name matches, the text
is split into words on every byte that is not an ASCII
letter or digit. The words "a", "aloud", "an", "book", "can", "could", "it",
"me", "please", "read", "that", "the", "this", "to", "will", "would" and
"you" are dropped, and a repeated word counts once. A held name matches when
it contains every remaining word. Admitted text that leaves no word does not
match by words.

The matches that are used must be a single base FormID across the reader and
the player. The same form in both inventories is one book, and the holder is
the reader. Two forms are `ambiguous` even when their names are the same, as
are two different names that both contain the words. More than 4096 inventory
entries on the reader is `incomplete`, and the player is not searched. The
same bound on the player is `incomplete` as well, and no book is chosen.

The answer fields stay `outcome`, `holder` and, when found, `book` (`rid`,
`plugin`, `title`, `kind`, `content`). A handled query also has `query` set
to true. The load is checked before the actors are read and again before the
answer is returned (`stale_session`).

## AI quest progress

Status: implemented 2026-11-23, built only. Not yet tested in game.

`ai_quest.progress.get` reads up to 32 CHIM AI quests and
`ai_quest.progress.advance` moves one. The progress is plugin data in the
co-save; Skyrim quests, forms and the journal are never read or written. The
server side is chim
`managers/QuestEngine/QuestProgressRpc.php`.

Both calls run on the game thread. The dispatcher refuses calls from an
earlier load and drops calls from a replaced connection. It sends a
successful reply only while the load is current.

`get` params are exactly `playthrough_id`, `session_id` (lowercase UUIDs) and
`quests`: an array of 1 to 32 objects of exactly `quest_id` (lowercase UUID)
and `revision` (integer, 1 to 2147483647), each `quest_id` at most once.
`advance` params are exactly `playthrough_id`, `session_id`, `quest_id`,
`revision`, `expected_step` (integer 0 to 31), `action_id` (lowercase UUID)
and `event_id` (positive decimal string with no leading zero, at most
9223372036854775807). Missing or unexpected fields and repeated quest IDs
return `bad_params`.

```json
{"playthrough_id": "…", "session_id": "…", "last_consumed_event_id": "4190", "quests": [{"quest_id": "…", "revision": 3, "current_step": 1, "last_event_id": "4182"}]}
{"playthrough_id": "…", "session_id": "…", "quest_id": "…", "revision": 3, "current_step": 2, "last_event_id": "4190", "action_id": "…", "outcome": "applied"}
```

Every answer repeats the scope. `get` answers every requested quest, in
request order, with its `quest_id`, `revision`, `current_step` (0 to 32; 32
means all 32 steps are done) and `last_event_id` (`"0"` before the first
step). Its `last_consumed_event_id` is the newest event applied to any quest
of the checkpoint (`"0"` when none); an `advance` succeeds only with a newer
event. It is the largest stored `last_event_id`, so the co-save record does
not carry it. All quests and `last_consumed_event_id` come from one view of
the checkpoint, and a quest that never advanced is reported, not created.
`advance` gives the quest's `current_step` and `last_event_id`, repeats
`action_id` and gives `outcome`:

- `applied`: the quest was at `expected_step` and below the 32-step wire
  limit. The event was newer than every event already applied to any quest
  of the save. The plugin moved one step and recorded the action and event.
- `already_applied`: the call repeats the last applied action with the same
  `expected_step` and `event_id`. Nothing changes.
- `refused`: anything else, including the same `action_id` with another
  payload, a wrong step or an old or repeated event. Nothing changes.

Errors: `bad_params`, `not_in_game`, `session_mismatch` (the call or the
checkpoint names another load), `revision_mismatch` (this playthrough holds
progress for another revision of a named quest; one such quest fails the
whole `get`), `capacity_full` (512 quests are stored; a new quest is
refused, none is dropped) and
`progress_unavailable` (no co-save interface, or the loaded record was
invalid). The checks run before anything changes.

The co-save record `QPRG` version 1 is: state (`u32`, 1 valid, 2 invalid),
quest count (`u32`, at most 512), then per quest in ID order the quest ID (36
bytes), revision (`u32`), current step (`u32`, 1 to 32), last action ID (36
bytes) and last event ID (`u64`). Nothing is written while no quest has
advanced. A record of another version, wrong length, bad field, repeated
quest or a second record makes the checkpoint invalid: every call is then
`progress_unavailable`, and a save keeps it invalid. A new game or another
load starts from the record of that save; a record still being read when its
load ends is dropped and never reaches the next load. Loading a save restores
each quest to the step it had when the save was made.

## Active quests

Status: implemented 2026-11-23, built only. Not yet tested in game.

`quests.active.get` reads, on demand, the displayed objectives of the Skyrim
quests the player tracks in the journal. It only reads: nothing is cached,
written to the game or kept between calls, and quest stage text and journal
history are never read. It does not reuse the private dialogue journal call;
both share only `QuestJournal`'s scan of the journal array.

The call runs on the game thread, bound like the AI quest calls. Params are
exactly `playthrough_id`, `session_id` and `request_id`, all lowercase UUIDs;
anything else is `bad_params`. The call must name the ready load
(`not_in_game` when none is ready, `session_mismatch` when it names another).
The load is checked again after the read, and the answer is sent only while
that same load is still the one being played, before the call's deadline and
on the connection it arrived on.

```json
{"playthrough_id": "…", "session_id": "…", "request_id": "…", "complete": true, "quests": [{"plugin": "Skyrim.esm", "form_id": "0001A2B3", "name": "Example Quest", "objectives": ["Example objective"]}]}
```

The answer repeats the three params. A quest is reported when:

- it owns a row of the player's journal objective array in the `kDisplayed`
  instance state, with its text expanded for that instance (alias names
  filled in) as the journal shows it;
- the engine flags it as tracked (`kActive`, `TESQuest::IsActive`), whatever
  its HUD visibility;
- it is enabled and running, not starting, stopping or stopped, and not
  completed;
- it is a quest form that is not deleted. Its `QUEST_DATA::Type` is not
  checked: the displayed journal row already shows it in the journal, so a
  type None or modded category quest is reported like any other.

Quests keep the order of their first objective in the journal, and
objectives keep journal order. `plugin` is the plugin that owns the quest's
FormID prefix and `form_id` the FormID local to that plugin as eight
uppercase hexadecimal digits (`ReferenceResolver`), never `00000000`. `name` is the quest's
display name.

Bounds: at most 10 objectives in total, 512 bytes per objective and 2500
objective bytes together; at most 256 bytes for a quest name and for a plugin
name. All text must be valid UTF-8 (checked once by Windows
`MultiByteToWideChar` with `MB_ERR_INVALID_CHARS`), hold no ASCII control
character, no C1 control (U+0080 to U+009F) and no `<` or `>`, and not be
blank (only spaces or Unicode white space). Other Unicode characters, such as localized text, are kept as they are. The scan stops after 256 journal rows or 4 ms, like the dialogue
reading. `complete` is false when a bound was reached or a row was left out:
a row without a quest or text, text that is not plain, a quest whose name or
plugin cannot be given, a quest whose local FormID is 0, or a runtime (`FF`)
quest. A quest left with no
objective is not listed.

The journal array and alias expansion are read only on runtime 1.6.1170, the
build they were checked against. Another runtime is `unsupported_runtime`; a
journal array that cannot be read, or no player, is `quests_unavailable`.
