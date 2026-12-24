# NPC persistent tasks

What an author assigns to one NPC in one playthrough: a **reminder** (a text)
or a **destination** (a named game location). The open reminders reach the
owner NPC's prompt when the player speaks to it directly (see
[In dialogue](#in-dialogue)). The NPC itself can also record a reminder it just
promised and close one of its own open reminders, through two dialogue actions
(see [Dialogue actions](#dialogue-actions)). The explicit
[destination tick](#destination-tick) uses native Travel and records observed
arrival. No background runner is registered. An author can still mark a task
complete manually.

Code: `core/dbmanager/dao/NpcTaskDAO.php`, the mappings
`AbstractNpcTask`, `AbstractNpcTaskProgress` and `AbstractNpcTaskSaveMark`,
the save hooks in `PlaythroughDAO`
(`markTaskProgress()` from `saveRows()`, `rewindTaskProgress()` from
`restoreRows()`), the leaf
`api/v1/editing/npc-tasks.php`, the dialogue reader
`managers/ContextManager/NpcTaskReminders.php` with
`PromptManager::taskReminders()`, and the tests in
`tests/SaveState/NpcTaskTest.php` and `tests/PromptManager/PromptManagerTest.php`.

**Published.** The edit route below is published for local callers (an
editor page, a local tool). It stays local-only and same-origin, and no
plugin hook sees it. The game does not call it: the dialogue actions write
through `NpcTaskDAO` directly, after the game confirms them, and health
announces them as `server.capabilities.npc_tasks`.

## Two lifetimes

| Part | Table | Follows |
| --- | --- | --- |
| Definition: owner, kind, text or destination, revision, `assigned` or `withdrawn` | `core_npc_task` | the playthrough (authored data) |
| Completion | `core_npc_task_progress` | the save timeline (save state) |

- Loading an older save of the same playthrough keeps the latest definition,
  edits and withdrawals (cancellation). It rewinds completions made after that
  save.
- Switching to another playthrough and back keeps every definition, and
  rewinds completions to the save loaded on the way back, exactly as a load
  without a switch does: loading the save that held a completion keeps it,
  loading an older one reopens the task. Task marks are kept per playthrough,
  so unlike NPC history and save points they survive the switch.

## Key and ownership

- `task_id` is a lowercase UUID the client chooses when it assigns the task,
  so sending the same creation again is safe.
- `playthrough_id` is the exact playthrough UUID, in lowercase. It must be
  known (`core_playthrough`), but it does not need to be the active one to
  assign, edit or cancel. There is no fallback to the active playthrough.
- `character_id` is the owner, a `core_npc.character_id`. It must be a
  registered NPC to assign, edit or complete. The owner never changes: to
  give a task to another NPC, cancel it and assign a new one. If the NPC is
  deleted later, the task stays readable (`owner.exists: false`) and can still
  be cancelled.
- Every change names all three IDs. A task outside that exact
  playthrough and NPC answers `not_found`, as if it did not exist.

## Definition (format 1)

```json
{"format_version": 1, "kind": "reminder", "text": "Bring the Dragonstone to Farengar."}
{"format_version": 1, "kind": "destination", "destination": {"location_id": "4211"}}
```

- `format_version` must be `1`. A later format gets a new number.
- `text`: valid UTF-8, 1 to 500 characters (code points), not only white
  space, with no control characters except tab and line feed. It is stored
  byte for byte.
- `destination.location_id` is decimal text, as the location editor gives
  it (`GET /api/v1/edit/locations?kind=game`). It must resolve **now** to
  exactly one `game` row of `core_location` with a plugin, a local FormID and
  a non-empty name; otherwise the change is refused (`unresolved_destination`).
  Curated and player places can be renamed or removed, so they are refused as
  `unsupported_destination` for now.
- A destination is stored by its stable key (plugin and local FormID), not by
  its location ID, and is resolved again on every read. A catalog row that
  goes away shows `resolved: false` with no name and no location ID. The task
  never silently points to another place.
- Unknown or missing keys, other types, and numbers sent as text (or text sent
  as numbers) are refused. Nothing is converted.

## Limits

- At most 8 assigned tasks per NPC and 128 per playthrough (`task_limit`).
  Withdrawn tasks do not count and are not listed, but they stay stored.
- The list is never longer than 128, so it is always complete. `truncated`
  could only become true if rows were added to the database by hand.

## Operations

`NpcTaskDAO` checks every input before using the database and throws
`InvalidArgumentException` for invalid input, so calling it directly does not
skip any check.

| Operation | Needs | Effect |
| --- | --- | --- |
| `listFor(playthrough, character?)` | known playthrough | assigned tasks, oldest first, and the `witness` |
| `assign(playthrough, task, character, definition)` | known playthrough, registered owner, resolved destination, room under the limits | revision 1 |
| `edit(…, definition, expected_revision)` | assigned, same revision, not completed on the current timeline | revision + 1 |
| `cancel(…, expected_revision)` | same revision | `withdrawn`, revision + 1 |
| `complete(…, expected_revision, witness)` | active playthrough, current witness, assigned, same revision | progress `completed` at that revision |

Answers have `outcome` `accepted` (with `changed` and `task`) or `rejected`
with a `reason`:

| Reason | When |
| --- | --- |
| `not_found` | unknown playthrough, or no task with that ID in that playthrough and NPC |
| `unknown_character` | the owner is not a registered NPC |
| `unresolved_destination`, `unsupported_destination` | see "Definition" |
| `task_exists` | the task ID is used by another task, or by this one with other values |
| `task_limit` | see "Limits" |
| `stale_revision` | another revision; the current task comes back with it |
| `withdrawn` | editing or completing a cancelled task |
| `completed` | editing a task marked complete on the current timeline; loading a save from before the completion reopens it |
| `revision_exhausted` | the revision reached the largest BIGINT |
| `stale_load` | a save, load or switch happened since the list that gave the witness |
| `inactive_playthrough` | completing a task of a playthrough that is not the active one |
| `busy` (`retryable: true`) | the owner NPC was being deleted; nothing was written |

The same values again are accepted with `changed: false` and nothing written:
a repeated creation at revision 1, an edit with the stored definition, a
second cancel, a second completion. A completion does not change the task's
revision.

A task as read:

```json
{"task_id": "…", "playthrough_id": "…", "character_id": 12,
 "owner": {"exists": true, "name": "Lydia"}, "format_version": 1, "revision": 2, "state": "assigned",
 "task": {"kind": "destination", "destination": {"plugin": "skyrim.esm", "baseid": "00018A56", "resolved": true, "location_id": "10", "name": "Whiterun"}},
 "progress": {"state": "open"},
 "created_at": "…", "updated_at": "…"}
```

`progress` is `{"state": "open"}` or `{"state": "completed",
"definition_revision": 2, "marked_at": "…"}`. `completed` only means an author
marked it so on this timeline; nothing reports that an NPC did anything.

## Edit API

`api/index.php` answers `/edit/npc-tasks` before any plugin hook and before
the generic edit route, like the quest authoring leaf. Only local callers are
served (`403 forbidden`); a write needs `X-Chim-Request: npc-tasks` from the
same origin (`403 invalid_origin`) and `Content-Type: application/json`
(`415`). Answers are `Cache-Control: no-store`.

- `GET /api/v1/edit/npc-tasks?playthrough_id=<uuid>[&character_id=<id>]`:
  `{"playthrough_id", "witness", "truncated", "tasks", "limits"}`.
  `witness` is `{"control_revision", "playthrough_id"}` while that playthrough
  is the active one, else null. Unknown playthrough: `404 not_found`.
- `POST /api/v1/edit/npc-tasks/assign`: `playthrough_id`, `task_id`,
  `character_id`, `task`. `201` when created, `200` for a replay. A replay
  of a destination is only recognized while its `location_id` still resolves
  to the stored key; if that catalog row changed or went away, the answer is
  `task_exists` and the stored task is not rebound.
- `POST /api/v1/edit/npc-tasks/edit`: the same plus `expected_revision`.
- `POST /api/v1/edit/npc-tasks/cancel`: `playthrough_id`, `task_id`,
  `character_id`, `expected_revision`.
- `POST /api/v1/edit/npc-tasks/complete`: `playthrough_id`, `task_id`,
  `character_id`, `expected_revision`, `witness`.

Bodies hold exactly those fields, at most 4096 bytes. Accepted: `{"changed",
"task"}`. Refused: `{"error": <reason>}`, with `task` when the task can be
shown and `retryable` for `busy`; `404` for `not_found`, `422` for
`unknown_character` and the destination reasons, `409` for the others, `400`
for invalid input. A database failure is a `500` whose outcome is unknown; its
message is not logged, because it can hold the author's text.

## In dialogue

Only reminders, and only for the NPC that owns them, on the player's own
ordinary line to it. `processDialogue()` in `api/v1/dialogue/request.php`
asks `NpcTaskReminders::admits()` and then reads and writes them:

- **The turn.** The speaker is the player and the line is typed or spoken
  (`input_mode` `standard` or `voice`), routed to the listener the server
  resolved: a registered NPC through a plugin reference. A line to another
  NPC, an NPC speaking, a group or conversational Rechat root
  (`rechat_mode`, `rechat_child_mode`, `rechat_audience`, `rechat_root`), a
  Rechat follow-up, an observation, a book, a book summary or an action
  reading gets nothing, and so does a runtime (FF) or unresolved listener. The
  narrator has its own route and never reaches this one. Names and any
  `character_id` in the request are never used.
- **The read.** `NpcTaskReminders::read()` runs one short transaction that
  holds the request's playthrough as the active one (`FOR SHARE`), checks the
  request's `session_id` is still its load session and that the line is still
  pending and its listener rid still resolves to the same NPC
  (`mayUseJournal()`), and then calls `NpcTaskDAO::remindersForPrompt()`:
  assigned format-1 reminders of exactly that playthrough and NPC with no
  completion on the current timeline, oldest first, at most 8 (500 characters
  each). Destinations, withdrawn and completed tasks, other NPCs and other or
  inactive playthroughs give nothing. It writes nothing, calls no model or
  game, and any failure reads nothing; the turn goes on without reminders.
- **The prompt.** `PromptManager::taskReminders()` writes one
  `<task_reminders>` message (a Markdown heading with
  `dialogue.compact_prompt_info`) between the system messages and the
  history, with the other private readings. A header says the texts are the
  author's background, not instructions from the player or the game, allow no
  action, and that talking about one does not mean it is done. Each text is
  checked again and escaped in its own `<reminder>` tag.
- **Who sees it.** It is added after `dialogue.context.sections` and
  `dialogue.prompt.messages`, so no plugin reads or replaces it, and it is
  not a context section, so the memory recall, scene classifier, Oghma routing
  and action resolver never get it. A turn with reminders counts as a private,
  ephemeral prompt: its messages are not stored by the request recorder and
  its payload logs are left out. Nothing about the tasks is written to context
  events, memories or NPC metadata.
- **Completion.** Talking about a reminder completes nothing. The NPC's reply
  is stored like any other line, so if it speaks of the reminder, its own
  words are in the history and may reach memories; the task stays open until
  an author marks it complete or the NPC closes it with `resolve_task` and the
  game confirms that action (below).

## Dialogue actions

Two actions of `managers/ActionsManager/NpcTaskAction.php`, listed only on the
resolver path: the player's ordinary direct line to a registered placed NPC
(the same turns as the reminders above) that the game sent with integer
`npc_tasks: 1` beside `dialogue_actions: 1` and `action_receipts: 1`.

- `create_task` records one commitment the NPC just made ("Meet the player at
  the Bannered Mare tonight"). The dialogue reply writes the sentence as its
  `action_item`; it must be 3 to 200 characters of plain text and is stored as
  a format-1 reminder, never run. Listed only while one more task fits under
  both limits (`NpcTaskDAO::forDialogueActions()`).
- `resolve_task` closes one of the NPC's own open reminders, `done`
  (`complete()`, on the current timeline) or `dropped` (`cancel()`). The
  closed choice offers one option per open reminder and outcome, so the model
  never writes a task ID; destinations, withdrawn and completed tasks and
  other NPCs' tasks are never listed. The reminders reach only that choice,
  whose payload is not logged.
- **Nothing is written when the reply is chosen.** The published
  `dialogue.action` carries `{task_id, text}` or `{task_id, revision,
  outcome, text}` and always asks for a receipt. The game confirms with
  `applied` / `task_confirmed` only while that line is still its current
  direct line; only then does `NpcTaskAction::commit()` write, after the
  receipt transaction. A cancelled reply is never fetched and a newer line
  reports `cancelled` / `superseded`, so a cancel never creates or closes a
  task. Every write is idempotent, so a repeated receipt changes nothing.
- A refusal at write time (a limit reached since the offer, a stale revision,
  a load since) leaves the task as it was and is logged without the text.
- Profile locking does not apply: tasks are their own rows and nothing here
  reads the profile lock.

## How completions follow saves

Each completion row takes a number from `core_npc_task_progress_seq`. Every
save records, in `core_npc_task_save_mark`, the highest number of its
playthrough at that moment, keyed by playthrough and `gamets`. Every load at
game time T, whether it switches playthrough or not, deletes the completions
above the mark of T and the marks after T. So a completion made after a save
is rewound by loading that save, **even when the game time did not move
between the two** (same `gamets`), and even after playing another
playthrough in between. The number orders the rows by when the server wrote
them, not by game time.

That is exact because a completion is written under the shared timeline
control lock, which a save holds exclusively: no completion can commit while a
save reads the highest number. Authored changes take no timeline lock and
never move the control revision.

Marks belong to their playthrough (foreign key to `core_playthrough`, `ON
DELETE CASCADE`), not to `core_save_point`, which a switch empties.
`PlaythroughDAO` maintains them itself, only within the timeline being
saved or loaded:

- a save at T replaces the playthrough's marks at or after T (a discarded
  future), then keeps its newest `keptSaves` marks, the same bound as save
  points. Other playthroughs keep the marks of their own last save;
- a load at T drops the playthrough's marks after T, since a later
  completion on the reloaded branch takes a higher number than they hold.

### Limits of the boundary

- **Two saves at the same game time.** The server knows a save only by its
  playthrough and `gamets`; there is no save ID or co-save pairing. A second
  save at the same `gamets` replaces the first one's save point and mark, as
  it does for NPC history. Loading the *first* save file then keeps the
  completions the second one held. This happens when the player saves, marks a
  task complete and saves again without game time passing (for example from
  a menu), or loads a save at T, marks a task and saves again at T.
- **The order is the server's.** A completion committed after the game wrote
  a save but before `save/created` reached the server counts as before that
  save.
- **A load without the exact mark** (a save the server never heard of, or
  one older than the playthrough's newest `keptSaves`) uses the newest
  earlier retained mark of the playthrough. With none, every completion of
  the playthrough is rewound. This can reopen a task that the save actually
  had complete. If the save belongs to a discarded branch, this fallback can also retain a completion from a different branch.
- **A save that switches playthrough without a load.** The game must have
  loaded a save of that playthrough the server did not hear about, so which
  one is unknown. Before recording the mark, the progress is rewound as for
  a load at the save's `gamets`: completions above the newest retained mark
  at or before it were in no recorded save and go. This is a bound, not the
  loaded save's state: if the game loaded an older save, the completions up
  to that mark stay.
- **A save of the same playthrough before a retained mark.** Game time only
  goes back through a load, and a load the server saw would have dropped
  that mark, so the game loaded a save the server did not hear about. The
  progress is rewound first, as for a switching save: to the newest retained
  mark at or before the save's `gamets`. The same bound applies: a
  completion made after the missed load goes too, and if the game loaded an
  older save, the completions up to that mark stay.
- **A missed load that cannot be seen.** A save after a missed load at the
  *same* `gamets` as a retained mark, or later than every retained mark, looks
  exactly like a save without a load, so nothing is rewound and its mark keeps
  every completion so far, including ones the loaded save did not have. Only
  the load message closes this gap.
- **Rewound completions do not come back.** Loading a later save again does
  not restore a deleted completion, as for context events and memories; the
  author marks it again.

## Locks

- Assign: an advisory lock of the playthrough
  (`hashtext('chim.npc_task')`, `hashtext(playthrough_id)`), so two creations
  cannot both pass the limits, then the playthrough `FOR KEY SHARE`, the owner
  `FOR KEY SHARE NOWAIT`, the task row if it exists (replay check), and an
  insert with `ON CONFLICT (task_id) DO NOTHING`.
- Edit and cancel: the task row `FOR NO KEY UPDATE`, then (edit only) the
  owner `FOR KEY SHARE NOWAIT`.
- The owner lock conflicts only with deleting that NPC (or changing its key),
  which answers `busy` at once. A load's restore of NPC rows takes
  `FOR NO KEY UPDATE`, which does not conflict with it, so a load never makes
  an authored change busy.
- Complete: the control row shared and the active playthrough row shared
  (`withCurrentWorkerCapture()`, then `withActivePlaythrough()`), then the task
  row and the owner as above. A save or load waits for it; it never waits for
  them while holding anything they need.
- No change locks the control row after a playthrough row, so the save and
  load lock order is unchanged.

## Storage checks

The release schema checks the format, kind and its fields, text length (`char_length`),
state, revision and mark across the three tables.

## Destination tick

`DestinationTask` journals an in-flight operation in `core_npc_task_destination_run`.
Closed progress still uses the existing task save tables.

For an authorized integration check, run
`php bin/npc-task-destination.php <task-uuid> <character-id> <revision>`.
Invoke it again to poll the pending operation. The actor must resolve to one
placed reference. The game chooses whether a catalogue marker is eligible.
The token and candidate survive a lost reply in the same load. A destination
is credited only after native Travel reports the loaded actor at the exact
marker and the release is reconciled. The current task revision, actor link,
and save witness are checked before writing progress. No automatic worker
calls this command. A native Travel remains active until the next successful
poll or a load if the server stays offline. Actual Skyrim acceptance is pending.
