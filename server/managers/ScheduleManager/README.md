# ScheduleManager: NPC schedules

Each schedule sends one NPC to visit or stay at a destination on selected game days. The editor API saves definitions.
The schedule worker uses the game clock for the active playthrough. The game owns Travel,
switches to Stay and releases assignments at the deadline even if the server disconnects.
[Native behaviour](../../../client/docs/design/npc-schedule.md) describes the required plugin.

Code:

- `ScheduleClock.php`: when occurrences happen, from the game clock only.
- `ScheduleOutcome.php`: what became of a meeting with the player or a meetup between NPCs, see
  [Meetings with the player](#meetings-with-the-player) and [Meetups between NPCs](#meetups-between-npcs).
- `ScheduleEditor.php` and `api/v1/editing/npc-schedules.php`: the editor
  API, see [Editor API](#editor-api).
- `core/entities/system/NpcSchedule.php`: what other code calls to read,
  write and check schedules.
- `core/entities/system/NpcScheduleOccurrence.php`: reservations, see
  [Reservations](#reservations).
- `core/dbmanager/dao/NpcScheduleDAO.php` and `NpcScheduleOccurrenceDAO.php`:
  checks and SQL. Both are built with the shared connection and are not
  listed in `Database::DAOS`.
- `core/entities/base/AbstractNpcSchedule.php` and
  `AbstractNpcScheduleOccurrence.php`: read-only mappings.
- Storage in `core_npc_schedule` and `core_npc_schedule_occurrence`.

## Arrival rules

In the NPC editor, choose **Repeat**
and set one arrival time per entry. For two arrivals per day, use two entries. These are game calendar
rules, independent of host time and Unix cron. The same rules apply to the optional seventh field
of a dialogue or Background Life proposal, e.g. `new|stay|Riverwood|13:30|45|Gather herbs|weekly:mon,fri`.

| Repeat | Stored recurrence | Meaning |
| --- | --- | --- |
| Every day | `daily` | Default for new schedules |
| Once | `once:0201-08-18` | One visit or stay on 18 Last Seed, 4E 201 |
| Selected weekdays | `weekly:mon,wed,fri` | Game day zero is Sundas, then Morndas through Loredas |
| Every N days | `every:3:0201-08-18` | Start on this date and repeat every 1–999 game days |
| Days of the month | `monthly:1,15,31` | Skip missing dates in shorter months |

NPCs can say `once:today` or `once:tomorrow` in a proposal. The server fixes the date before confirmation.
Travel can start on the previous day. A missed appointment never moves to a later day. An expired
entry remains available to edit, and counts toward the same 12-entry limit. Disable or reuse an old
entry if it would conflict on an earlier save. Omitted recurrence preserves the current rule on edits.

## Meetings with the player

A meeting is a one-time Stay with `meeting = 'player'`, `meeting_outcome` and
`meeting_outcome_at`. The NPC travels to the place, waits there from the arrival
time and stays until the planned end, like any Stay: the game ends it at `ends_at` even without the server.
There is no extra cap: travel plus waiting is at most 1440 minutes, as for every schedule.

- **Rules.** `NpcScheduleDAO` refuses a meeting that is not a Stay with a `once:` rule (`meeting_rules`).
  Writers may only set `meeting` to `null` or `'player'`; only `writeLinked()` starts a meetup between NPCs
  (`'npc'`), and a write may send `'npc'` back only for a row that already is one.
  A write without the `meeting` key keeps the row's meeting, as an omitted recurrence keeps the rule, so
  a toggle from an older editor never turns a meeting into a plain Stay.
- **Dialogue and Background Life.** `create_schedule` takes `new|meet|PLACE|HH:MM|MINUTES|PURPOSE|once:...`
  (`once:today` and `once:tomorrow` are fixed when proposed). `propose()` turns every meeting proposal,
  and every update of a meeting, into a Stay with `meeting = 'player'` and refuses one without a `once:`
  rule, so the DAO never has to. The default name is `Meet {Player} at {place}`, cut to 80 characters.
  Background Life may create or change meetings through the same path.
- **Outcome.** `met` (the player came), `no_show` (the NPC waited the whole window and the player never
  came) or `npc_missed` (the NPC did not get there), stored once per revision by
  `NpcScheduleDAO::recordMeetingOutcome()`. `ScheduleOutcome::record()` writes it in one transaction,
  fenced to the active playthrough and load session, with an `editor.event` addressed to the NPC and a
  private memory (`schedule_outcome`). The timetable in the NPC's prompt shows it, and so do the editor's
  status and the Background Life trip. Player no-shows stay private to the NPC (no gossip).
- **Met as soon as seen.** The schedule runner records `met` when the waiting NPC is loaded at its
  marker inside the window and, for a game location, the player's newest location is that place or a
  place inside it (one way up the parents; a city does not count for its inn). Curated and player places
  have no location events, so the loaded NPC at its marker is enough there, and also while the player's
  location is unknown (a save loaded inside the place sends no location until the player moves). A follower (the game refuses
  the Stay as `player_teammate`, or preempts it as `player_follower`) is with the player, so that is
  `met` too, but only from the arrival time on: a follower dismissed before then still has to go. When
  the game preempts the Stay as `player_follower`, the time is kept on the occurrence (`follower_at`),
  and `closeDue()` counts it as `met` only when it falls inside the meeting time. Being seen changes nothing else:
  the Stay runs to its end.
- **Closed after the window.** At the end of every `npc-schedule` run, even one a stuck NPC cut short,
  `ScheduleOutcome::closeDue()` decides up to 20 ended meetings that no execution row still owns, oldest
  window first, with no age limit. Dialogue with the NPC inside the window counts as `met`. The player's
  location inside the place counts only from when the NPC was there: its proven arrival, or the first
  time the run saw it holding the Stay at its marker (`stay_seen`), since a Stay the game ends when the
  player walks up has no native proof. The runner decides that case itself when the game ends the Stay;
  when it cannot yet, it keeps `stay_seen` on the occurrence (`seen_at`) for `closeDue()`, with the time
  the run ended (`left_at`); without a completed Stay, the player's location counts only until then. A
  plan or destination task that takes the NPC over keeps `stay_seen` the same way. Being seen at
  the marker outranks an earlier refused off-screen arrival.
  Otherwise an NPC that was there is `no_show`, and one that never got there `npc_missed`.
- **Player already waiting.** The game refuses to move a distant NPC to a loaded marker
  (`target_loaded`), so it must walk. When a run's last off-screen arrival was refused that way and the
  window ends without evidence, the outcome is still `npc_missed` but the NPC's memory says
  "I could not reach {place} in time to meet {Player}." instead of blaming itself.
- **Edits and loads.** Switching a meeting off or renaming it keeps its outcome; a new time, place, kind
  or rule clears it with the new revision. Loading an earlier save clears outcomes decided after the save
  point (their event and memory are deleted with the rest of that future) so they are decided again. An
  outcome decided at or before the save point stays with its event and memory, even when the save's
  routine snapshot was taken before it was decided: it is carried onto the restored row whenever the
  meeting terms match, whatever the revision, so a later rename or switch-off never decides it twice.

## Unified NPC timetable

ScheduleManager combines read-only Skyrim package observations with CHIM commitments. Only CHIM
entries count toward the limit of 12. The editor and the in-game view show both sources in clock order.
An NPC can change any of its own commitments through dialogue or Background Life. The recorded origin
of the last write distinguishes these paths for diagnostics. Player edits transfer ownership to the player.

The game thread reads the active package when loaded, the base list and packages supplied by quest
aliases. The client sends at most 48 distinct rows. Fixed reference inputs can identify a place.
Actor targets, conflicting destinations and unsupported bindings remain unnamed. A procedure such as
Sandbox does not by itself establish a job. Conditions are reported as conditional, never predicted as true.
An unrestricted package has no assumed start or duration.

The current timetable takes precedence over earlier dialogue, diary entries and thoughts. A new NPC
commitment can include a short activity name as the optional sixth field after duration. Time changes
preserve the name. Disabled commitments remain visible as inactive. A plan does not prove attendance.

Direct conversation carries an actor-bound snapshot. The editor and opted-in Drive reflection ask
schedule.routines.get for one placed reference in the active load. These observations expire with the
request. An old client, missing actor, ambiguous reference or stale session leaves the CHIM list usable.
The combined gap calculation includes travel, wraps midnight and excludes known timed windows for the current game day,
including possible conditional routines. Without a date it conservatively includes every day. It does not promise availability. Both NPC entry
points reject overlap with a fixed unconditional daily Sleep, Eat, Guard or KeepAnEyeOn window.
Other Skyrim overlaps are advisory. An explicit editor change can override a routine.
The existing native execution guards continue to defer to combat, quest packages and explicit orders.

- schedules.dialogue enables management and timetable context on eligible direct lines by default.
  The dialogue reply proposes a one-time or repeating visit or stay. Decisions selects the action. Only a confirmed
  first receipt can apply it. A spoken agreement alone does not establish success.
- schedules.notify shows proposal notifications by default.
- schedules.author defaults off. Enabling it allows an NPC to take over player-authored entries.
- schedules.background defaults off. With Drive and automatic actions on, the first standard reflection
  each game day may propose a routine using the same place, 24-hour time and duration format as dialogue.
  Decisions can approve or keep. Unavailable decisions leave the timetable unchanged.

Save marks retain NPC
routines alongside closed outcomes. Loading restores the matching mark. Player edits take priority
and overlapping restored routines are disabled. Stop new NPC changes via the settings above before
rolling back. Preserve the database columns and saved history.

## Travel routes

`ScheduleTravel.php` works out the walk to an entry from its previous stop: the enabled entry that arrives
last before it, up to a week earlier, on a day both happen. A weekly entry so finds last week's stop. The walk is the navmesh route
Background Life travel uses (`BglDrive::route()`). Two places in one town need no route. No route (no graph,
different maps, a search that gave up) is unknown, and the stored travel time stays; there is no
straight-line guess. Route times are read when needed and never stored, so a load-order change cannot
leave a stale value.

- The editor list adds `route` to each enabled entry with a previous stop: `from`, `from_location_id`,
  `here`, `minutes`, `gap_minutes`, `fits` and `text`, e.g. "Route from Riverwood is ~10 h; not enough
  time after the previous stop." **Use route time** only fills the form's travel field. Nothing rewrites
  a stored entry by itself.
- The timetable in the prompt adds the same text, so the NPC can explain a refusal.
- An NPC proposal (dialogue or Background Life) with a known route takes the route's minutes as its
  travel time. It is refused when the route is longer than 720 minutes or does not fit after the
  previous stop. It is also refused when a known route on to the next stop (the first one after it,
  up to a week later) no longer fits after it ends.

## What is authored

A schedule belongs to exactly one owner: a playthrough UUID (lowercase) and a
`core_npc.character_id`. There is no global schedule, no fallback to the
active playthrough and no lookup by name. Every write sends seven required
fields and may include a recurrence. A missing or unknown field, or a value of the wrong type, is refused
before the database is used.

| Field | Value |
| --- | --- |
| `name` | 1 to 80 characters on one line, not blank |
| `kind` | `visit` or `stay` |
| `destination_location_id` | a `core_location` ID, see [Destination](#destination) |
| `arrive_minute` | minute of the game day the NPC should be there, 0 to 1439 |
| `travel_minutes` | game minutes of travel before arriving, 0 to 720 |
| `duration_minutes` | game minutes of the activity after arriving, at least 1 |
| `enabled` | `true` or `false` |
| `recurrence` | Optional arrival rule from the table above |

`travel_minutes + duration_minutes` is at most 1440, so an occurrence never
reaches the next day's occurrence of the same schedule. An NPC may have at
most 12 schedules per playthrough, disabled ones included. There is no delete.

Times are game minutes on the clock the prompt shows (`WorldManager::clock()`),
so the start date setting (`context.skyrim_start_date`) moves them with the
calendar. Nothing uses the wall clock, and no wall-clock time is stored.

## Destination

Only a named, placed location of the catalog, never coordinates:

- a game location (`kind` `game`) with at least one enabled marker. Its
  stable key is `game:<plugin>:<baseid>`;
- a named place with its own centre (`position_source` `manual`): a curated
  one, which every playthrough sees (`curated:<id>`), or a player place of
  exactly this playthrough (`player:<id>`).

The key is stored with the schedule. A rename of a named place keeps it.

When a change keeps the destination ID but that location no longer qualifies
(`invalid_destination`) or now has another key (`destination_changed`, which
also returns the location as it is now), only two writes are accepted. Both
keep the stored key:

- switching an enabled schedule off with every other field unchanged;
- the exact stored values (`changed: false`).

Anything else is refused, including renaming a schedule that is already
off. The ID never takes up a new key during an unrelated edit. To move the
schedule to the location as it is now, pass that key on purpose:
`NpcSchedule::update(..., $expectedRevision, $rebindKey)`. If `$rebindKey`
is not the key the location has at that moment, the write is
`destination_changed`.

## Revisions

The first write gives revision 1, and every change adds exactly 1. A write
names the revision it was based on. Another revision is `stale_revision`,
even for the same values. The same values are accepted with `changed: false`
and nothing written.

| Answer | When |
| --- | --- |
| `accepted` | written (`changed: true`) or already so (`changed: false`) |
| `not_found` | no schedule with this owner, or, for a new one, the playthrough or NPC is missing |
| `stale_revision` | the schedule has another revision |
| `limit_reached` | the NPC already has 12 schedules |
| `invalid_destination` | see [Destination](#destination) |
| `destination_changed` | the destination ID now has another key, or `$rebindKey` is not its key, see [Destination](#destination) |
| `expired` | one-time window ended or travel would begin before game time zero |
| `overlap` | an enabled schedule would overlap another enabled one of the NPC (`conflict_schedule_id`) |
| `revision_exhausted` | the revision reached the largest BIGINT |

Writes of one NPC through `NpcSchedule` wait for each other (advisory lock
`hashtext('chim.npc_schedule'), character_id`), so two writes cannot both
pass the overlap and count checks. Those checks read every row of the owner.
They never use the capped `listForCharacter()`, which is for display only.
Writes lock no playthrough, NPC or location row and never wait for a save or
load.

## Overlap

The travel window (`arrive − travel` to `arrive`) and the activity window
(`arrive` to `arrive + duration`) of one enabled schedule must not overlap
either window of another enabled schedule of the same NPC on any day. Windows
that cross midnight are compared with the day before and after. Touching
windows are allowed: one may end at the minute the next begins. Enabling a
disabled schedule runs the check again.

## Occurrences

`ScheduleClock::occurrenceAt($times, $gamets, WorldManager::startOffset())`
returns the occurrence running at `$gamets`, or the next one when none is
running, or `null` for an exhausted one-time entry. An occurrence whose travel would start before gamets 0 is never
returned, so at game start every time is at least 0 and `day` is never
negative. An occurrence has:

- `day`: the calendar day of its arrival. Schedule ID, revision and `day`
  together name the occurrence;
- `travel_starts_at`, `arrives_at`, `ends_at`: gamets, each the first gamets
  whose clock shows that minute;
- `phase`: `upcoming`, `travel` or `activity`.

It depends only on the game time, never on what happened before:

- **Time jumps.** After waiting, sleeping or fast travel, occurrences that
  ended in between are skipped. They are not caught up, and the schedule
  carries on from the new time.
- **Loading an older save.** The definition is not part of saves and stays as
  last written. Occurrences are worked out again from the loaded game time.
  Reservations are not part of saves either; what a load does to them is in
  [Reservations](#reservations). Each retained save records the closed schedule outcomes.

## Missed and deferred

- An occurrence may be assigned while `travel_starts_at <= gamets < ends_at`.
- **Deferred:** when the NPC cannot be sent at `travel_starts_at` (not
  loaded, in combat, in dialogue), the assignment may wait and be made later,
  but only before `ends_at`. A late start does not move the window.
- **Missed:** an occurrence whose `ends_at` passed without an observed arrival
  is missed for good. It is never made up, never moved to another day and never
  extends into the next schedule's window. Windows stay where they are,
  so deferring can never create an overlap.

## Assignment and observed arrival

- An **assignment** means the server asked the game to send the NPC to the
  destination for one occurrence. It says nothing about where the NPC is.
- An **observed arrival** means the game reported the NPC at the
  destination. It is the only thing that counts as arriving.

`ScheduleClock::outcome($occurrence, $gamets, $arrivedAt)` applies this.
`$arrivedAt` is the game time of an observed arrival, or null. An arrival
outside the occurrence's travel and activity windows, or after `$gamets`, is
ignored.

| Kind | Before `ends_at` | At or after `ends_at` |
| --- | --- | --- |
| `visit` | `completed` once arrived, else `pending` | `completed` if arrived, else `missed` |
| `stay` | `present` once arrived, else `pending` | `completed` if arrived, else `missed` |

The runtime records a visit after observed Travel arrival. For Stay it keeps the
occurrence open after Travel arrival and records it only after the native terminal
Stay result. Passage of time alone does not supply that result.

## Checks on use

`NpcSchedule::checkUse($playthroughId, $characterId, $scheduleId, $revision)`
is an advisory read. It runs two statements: the schedule with its
playthrough and NPC, then the destination. It opens no transaction and takes
no lock, so a write, save, load or location edit can land between the two
reads or right after them. Its answer describes the moment it was read and
promises nothing about the moment of use. It answers `usable: true` with the
schedule and destination only when all of these held:

- the schedule has exactly this owner (`not_found`);
- the playthrough is the active one (`inactive_playthrough`);
- the NPC exists with `metadata.active` the JSON `true`
  (`character_inactive`);
- the revision is the current one (`stale_revision`);
- the schedule is enabled (`disabled`);
- the destination still qualifies (`destination_unavailable`) and has the
  stored key (`destination_changed`).

Writes refuse an enabled schedule that overlaps another enabled one of the
same NPC at the moment of writing. On its own, `checkUse()` guarantees
nothing at the moment of use. Acting on a schedule goes through a
reservation instead, and even inside a reservation's lock only the revision
is held (see [Reservations](#reservations)).

## Reservations

`NpcScheduleOccurrence` (`core_npc_schedule_occurrence`) holds the
occurrences a scheduler has reserved. One row is one occurrence: schedule,
revision and calendar `day`, with the window and destination key it had when
it was reserved, and a **token**. The token is a random lowercase UUID, made
once when the occurrence is reserved and kept for as long as that
reservation lives. Every command to the game and every report back must
carry it. Every call names the exact playthrough and character. A token of
another owner reads as `not_found`.

`claim($playthroughId, $characterId, $scheduleId, $revision, $gamets)` runs
under the same per-character lock as schedule writes, in one transaction:

1. `checkUse()` must answer usable. Its reason is the refusal otherwise.
   The lock holds only the schedule revision: no schedule write can change
   it until the transaction ends. The rest of the answer is still advisory.
   Saves, loads, NPC changes and location edits take no schedule lock, so
   the active playthrough, the NPC's `metadata.active` and the destination
   can change right after the check, inside the same transaction. See
   [Before runtime wiring](#before-runtime-wiring).
2. The NPC's open occurrences that `$gamets` puts behind or ahead of them are
   closed: `missed` when their window ended, `cancelled` as `rewound` when
   they were reserved or deferred after `$gamets`.
3. The occurrence must be due: `travel_starts_at <= $gamets < ends_at`
   (`not_due`, with the window).
4. If this occurrence is still open, the answer is `changed: false` with the
   same token. If it already arrived or was missed, the answer is `closed`.
   If another occurrence of the NPC is open, the answer is `npc_busy`.
   Otherwise a new one is reserved.

The database holds the same rules: a revision has at most one occurrence per
day that is not cancelled, and an NPC has at most one open occurrence per
playthrough (partial unique indexes). A schedule write that changes anything
cancels the open occurrence of the older revision as `superseded`, in the
same transaction. The new revision can then claim the same day with a new
token.

| State | Meaning |
| --- | --- |
| `reserved` | held for this occurrence. Nothing has been sent to the game. |
| `deferred` | the NPC could not be sent (`not_loaded`, `in_combat`, `in_dialogue`). The window does not move. |
| `dispatched` | the command carrying the token was issued to the game, at `dispatched_at`, in one exact load session |
| `arrived` | a native report carrying the token, in the dispatch's session, put the NPC at the destination inside the window |
| `missed` | the window ended without that report. The occurrence is never made up or moved. |
| `cancelled` | `superseded` by a newer revision, or `rewound` because the game time went back before the reservation, deferral or dispatch, as after loading an older save |

`reserved`, `deferred` and `dispatched` are open. `defer(..., $token,
$gamets, $reason)` sweeps the NPC at `$gamets` first, so a deferral after the
window ended answers `closed` and leaves the occurrence `missed`. A
dispatched occurrence cannot be deferred (`dispatched`).

Reserving and deferring are advisory and know nothing of the game session.
Native authority is separate, in two methods:

- `recordNativeDispatch(..., $token, $session, $revision, $gamets)` is the
  only way an occurrence becomes `dispatched`.
- `recordNativeArrival(..., $token, $session, $revision, $arrivedAt,
  $gamets)` is the only way an occurrence arrives, and only from
  `dispatched`: a `reserved` or `deferred` one answers `not_dispatched`,
  because nothing was issued for it.

Both run inside `PlaythroughDAO::withActivePlaythrough()`, which holds the
active playthrough row shared until they commit, so a save, load or switch
waits for them and cannot change the playthrough or its load session between
the check and the write (`inactive_playthrough`). Under that fence, `$session`
must be exactly the load session the playthrough records now
(`companionCommentSessionMatches()`). An older session, another one, or no
recorded session answers `stale_session` and writes nothing. Then, under the
character's lock, the token must name an occurrence of exactly this owner and
`$revision` (`not_found`, `stale_revision`) that `checkUse()` still finds
usable. The NPC is swept at the report's `$gamets`, and the occurrence must
still be open (`closed`). An arrival also needs the dispatch to have happened
in the same `$session` (`stale_session`). A new session never takes over an
older dispatch. `$arrivedAt` must lie from the dispatch up to the report
(`outside_window`). Dispatching again in the same session is `changed:
false`. Both methods do only this database work. The worker records the
dispatch, commits, and only then sends the command; nothing is sent under the
lock. A command that then fails to send leaves the occurrence `dispatched`
until its window ends and it is `missed`. The session is stored but never
part of a view, so no answer includes it.

**Late arrival is refused.** Because the NPC is swept at the report's
`$gamets`, a report at or after `ends_at` leaves the occurrence `missed` and
answers `closed`, even for an arrival observed inside the window. The last
game time that counts is `ends_at - 1`, reported then. The server cannot tell
a late report from a replayed or reordered one, and counting it could credit
a visit the game did not finish. A missed occurrence is never made up, so
refusing only loses that credit.

Loading an older save restores the closed outcomes from that retained save
and invalidates open dispatches. Each NPC keeps at most 48 closed occurrences
per playthrough. Older ones are deleted on its next claim.

## Meetups between NPCs

Two NPCs agree to meet at a place, once. Each gets a one-time Stay with
`meeting = 'npc'`, the other NPC as `meet_partner_id` and one shared `meet_link` UUID. Both rows have the same
place, arrival, duration and `once:` date; each keeps its own travel time and name ("Meet {other}"). Each runs as
an ordinary Stay that the game ends at `ends_at`. No client change.

- **Writing.** `NpcScheduleDAO::writeLinked()` writes both rows in one transaction, with both NPCs locked lowest
  ID first, through every check of `write()` (count, destination, once-expiry, overlap). The first refusal writes
  nothing and is returned with the `character_id` it belongs to. A new meetup must be enabled. Nothing else sets
  `meeting = 'npc'`, the partner or the link; a write that omits them keeps them.
- **Turn off only.** A change of a meetup row other than switching it off is refused as `linked`. Switching one
  half off switches the other off too, in the same transaction, so no NPC waits for a partner who cancelled. The
  partner is read before the transaction and both NPCs are locked lowest ID first (`lockForChange()`, also used by
  `ScheduleManager::apply()`), then checked again under the locks; a mismatch is `stale_revision`. The partner row
  takes the switch-off's origin too, so both halves stay author-owned (a load keeps them) or both are restored from
  the same save mark. A load or save locks every NPC whose schedule rows it touches, lowest ID first, before its first schedule write, and switches off a restored half whose
  other half was not restored or is off.
- **Reuse.** A decided or switched-off meetup row, whose partner row is not enabled and undecided, may be rewritten
  without `meeting = 'npc'` (the editor's Edit, or dialogue's `update_schedule`): it becomes an ordinary schedule,
  its partner and link cleared, so the slot is freed.
- **Who arranges one.** Background Life: a conversation answer may carry
  `"meet": {place, time: "HH:MM", minutes, day: "today"|"tomorrow"}` (an optional line of the
  `background_life_conversation` template, the same model call). With a partner CHIM knows,
  `schedules.background` on both NPCs, and `bgl.auto_actions` on and `bgl.control` `drive` for the roster NPC (as
  for a routine review), each side is checked as its own `create_schedule` proposal (route fit,
  overlap, Skyrim routines), a Decisions question (`schedule.meetup`, keep or accept, decision model only) gates
  it, and `writeLinked()` writes both with origin `background` under the run's capture. The partner need not be on
  the roster. The NPC editor: a new entry of kind "Meet another NPC" sends `meet_partner_id` and is written with
  origin `author` (the editor writes like every editor change, without an NPC permission). Player dialogue cannot
  arrange a meetup, and dialogue or Background Life may only cancel one, or reuse it once it is decided or off (`propose()` refuses every other change).
- **Background Life drive.** From `BglDrive::MEETUP_LEAD_GAMETS` (one game hour) before a meetup sets off until it
  ends, `supervise()` lets a driven NPC go (release reason `meetup`) and `propose()` refuses new drives
  (`meetup_due`), since the game refuses a schedule while another CHIM activity holds the NPC.
- **Outcome.** `ScheduleOutcome::closeDue()` decides each half once both windows have ended and no execution row
  owns either. Each NPC's presence comes from its occurrence of that revision and day, as for a meeting with the
  player: from the earliest of `arrived_at` and `seen_at`, not before arrival, until the end, or until `left_at`
  when the Stay was never completed. They met only when both were there at the same time. Each NPC gets its own outcome and memory: `met` ("I met {partner} at {place} as
  we agreed."), `no_show` ("I waited for {partner} at {place} from … to …, but they never came.") or `npc_missed`
  ("I did not make it to {place} to meet {partner}."). A missing or disabled partner row (half a pair restored by
  a load) counts as a partner who did not come. When a run ends after the game refused to move a distant NPC there
  (`target_loaded`, the player is near the place), the occurrence keeps `reach_refused_at`. Such an absent NPC
  remembers "I could not reach {place} in time to meet {partner}.", and its partner's `no_show` reads "…, but they
  could not get here in time." with no gossip. A partner who was at the place, but not at the same time (it came
  late, or the game ended its Stay first), is no one's fault: that `no_show` reads "…, but we missed each other."
  with no gossip.
- **Gossip.** After a `no_show` is stored, an `npc.action` with action `stood_up` (the waiting NPC as actor) is
  recorded outside the transaction, unless the partner's absence came from such a refusal or the two missed each
  other; the rumor scanner counts it as notable. It is stamped at the game time the outcome is decided, not the
  window end, so it never lands in a day the scanner has already scanned. No relationship or affinity changes.
- **Shown.** The timetable prompt ("meet {partner}", cancel only, or update to reuse once over), the editor (chip
  "Meeting · {partner}", Turn off while on, Edit to reuse once decided or off; Enabled stays on for a new one) and the Background Life trip (`meeting: {with: 'npc', partner_id, partner, outcome}`).

## Editor API

Local editor routes under `/api/v1/edit/npc-schedules/{playthrough_id}/{character_id}`.
The owner is always in the path: a lowercase UUID and a character ID, with
no fallback to the active playthrough and no lookup by name. Schedule IDs,
revisions and `destination_location_id` are decimal text, so a browser
cannot round them.

| Method | Path | Body | Answer |
| --- | --- | --- | --- |
| GET | `…/{character_id}` | | 200 `{playthrough_id, character_id, items, max}` |
| POST | `…/{character_id}` | seven fields plus optional `recurrence`, `meeting`, or `meet_partner_id` (decimal text) for a meetup with that NPC | 201 `{item, changed: true}` |
| GET | `…/{schedule_id}` | | 200 `{item}` |
| PUT | `…/{schedule_id}` | seven fields, optional `recurrence`, `expected_revision`, `rebind_key` (null or a key) | 200 `{item, changed}` |
| GET | `…/occurrences` | | 200 `{playthrough_id, character_id, items}`: the 50 newest reservations |

Checks run before any database work, in this order: `LocalAccess` (403
`forbidden`), the path (404), the method (405 with `Allow`), and for a write
`SameOriginRequest` with `X-Chim-Request: npc-schedules` (403
`invalid_origin`). Then query options (none are accepted) and the body (a
flat JSON object of at most 4096 bytes) are checked (400). A value the DAO
refuses is 400. `not_found` is 404. Every other refusal is 409 with the
reason as `error`, plus `item`, `destination`, `conflict_schedule_id` or (for a
meetup) the refused NPC's `character_id` when the DAO returns them. Answers are `no-store`. A 500 logs only
`npc_schedule_edit_failed` with the exception class. No route claims, defers
or marks an arrival.

An occurrence is listed without its `token`. The token is only for commands
to the game and reports back, so no editor or user answer ever includes it.

## Schedule execution

`workers/NpcSchedule/NpcScheduleWorker.php` selects active and due characters in a bounded
batch. Travel and Stay use one token. The server records completion from a matching terminal
receipt for the same character, marker, schedule revision and load. A socket failure preserves
the pending token. A new load drops its authority.

The game accepts up to ten NPCs at once. Additional NPCs defer within their original windows.
A Visit ends on observed arrival. A Stay requires continuous native observations through its
end. Crossing the deadline by waiting cannot supply missing observations. The editor shows
the latest outcome or pending reason when refreshed.

Game locations use their enabled markers. A named place uses exterior markers in its own
worldspace and radius. Up to eight candidates are checked. No usable marker means no movement.
A distant NPC is never seen arriving. Once its whole walk has passed (from `arrives_at`, or from a late
start plus the walk), the worker calls `schedule.task.arrive` and the game moves the NPC to its marker
off-screen, as Background Life does, only while neither is near the player. A refusal is asked again
after ten game minutes. A Visit then counts as arrived. A Stay is watched by position while the NPC stays unloaded. An older game answers
`unknown_method`, and that operation stops asking.

The old `bin/npc-schedule-tick.php` command remains a manual compatibility check for the
two-token path. Use the worker for the single-token path. Both share the same character journal.

## Retention

The authored schedule and live occurrence tables are separate from NPC history. Save marks have a playthrough foreign key and follow retained save limits.
A schedule whose NPC, playthrough or destination is gone stays readable by its
exact owner, and `checkUse()` refuses it.
