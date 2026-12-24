# NPC schedules

The game qualifies up to ten independent quests from the generated `CHIM.esp`. Each NPC has
one movement owner. The server stores daily definitions and checks the load, actor and revision
before dispatch. See [ScheduleManager](../../../server/managers/ScheduleManager/README.md).

## Records

`plugin/build_companion_orders.py` appends one quest after every record it already writes. The
last of those is the final order Sleep package at local ID `0x879`. The schedule IDs do not move
any older FormID:

| ID | Record | Type | What is checked before the plugin is written |
| --- | --- | --- | --- |
| 0x87A | `CHIM_ScheduleMode1` | GLOB | Float, value 0. 0 off, 1 travel, 2 stay. |
| 0x87B | `CHIM_ScheduleQuest1` | QUST | Priority 99. Alias 0 `ScheduleActor` (flags `0x40002`) lists Travel then Stay. Alias 1 `ScheduleTarget` (flags `0x2`) has no package. |
| 0x87C | `CHIM_ScheduleTravel1` | PACK | Travel template `0x16FAA`, 3 inputs, location alias 1 radius 0, no target selector, owned by this quest, mode 1, not in combat, not in a scene. |
| 0x87D | `CHIM_ScheduleStay1` | PACK | Sandbox template `0x1C254`, 12 inputs, location alias 1 radius 512, no target selector, owned by this quest, mode 2, not in combat, not in a scene. |

The original slot ends at `0x87D`. Slots 2–10 occupy `0x8C0` through `0x8E3` between the creator item list and character presets. The creator build sets the next object ID. Legacy `CHIM_CompanionOrders.esp` does not contain this quest.
`chim.dll` still checks owner, template, input count, conditions, alias names and flags. It cannot
read the location input through the pinned SDK, so a plugin that skips the generator can pass the
runtime check with a wrong radius. The generator refuses that plugin before it is written.

## Calls

All five run on the game thread and require the ready load's `playthrough_id` and `session_id`.

| Method | Extra params | Result |
| --- | --- | --- |
| `schedule.clock.get` | none | `{gamets}` from `SaveState::exactGamets()`. No actor is moved. |
| `schedule.task.apply` | `operation_token`, `actor {plugin, refid}`, `target {plugin, refid}`, `mode` (`travel` or `stay`), `until_gamets` | Fills an available slot. Legacy travel sends a null deadline. Daily schedules send the end time and `stay_at` (null for Visit or the activity start for Stay). For stay it is an integer after the current gamets and at most two game days ahead (`20,000,000`). |
| `schedule.task.status` | `operation_token` | The observed state. |
| `schedule.task.release` | `operation_token` | Empties the slot only for the owning token. |
| `schedule.task.arrive` | `operation_token` | Finishes a scheduled Travel off-screen, see below. |

The target must be an enabled, persistent, placed XMarker (`0x3B`) or XMarkerHeading (`0x34`) with
a parent cell. `refid` must be exactly the resolved form's local id. A longer hex value is not
accepted when lookup would keep only the low 24 bits, or the low 12 for a light plugin, and bind
a different record. The actor must be a placed NPC that is not the player, dead, disabled, commanded,
an active follower, already held by a companion order or Background Life alias, or already in
another quest's movement package.

`stay_complete` is stored when the Stay ends, and later calls report that stored value. It becomes
true only when the NPC is first seen on the Stay package at its marker before the deadline and
within 2000 gamets of apply (about seventeen game seconds). For daily schedules the game observes Travel, then switches to Stay on the same aliases when the NPC is at the marker and the activity has started. The original token covers both phases. A Visit releases on observed arrival. The terminal receipt includes the actor, marker and observed arrival time.
From that first sample to the deadline every subsequent sample must
still see the NPC on the Stay package at the marker. A lost observation, backwards game clock,
or gap greater than 2000 gamets permanently disqualifies that operation. The NPC cannot earn
credit by returning before the deadline. A missing marker or unavailable game clock releases
the task without credit. A wait or sleep that jumps across the deadline releases the NPC and
reports `expired`. `stayed` is reported only with stored completion. While the watch is still
running, `state` is `staying` or `unobserved`. Travel still reports `arrived` only when its own
package is current, the NPC's 3D is loaded, and the NPC is within 256 units in the same area.
That arrival is not a Stay.

Nobody sees a distant NPC arrive, so `schedule.task.arrive` finishes a scheduled Travel the way
Background Life does: the server calls it once the whole walk has passed, and the game moves the NPC
to its marker with `MoveTo` only while neither is 3D loaded. It refuses `actor_loaded`,
`target_loaded`, `actor_busy`, `not_travelling`, or `too_early` before a Stay's activity starts. A
Visit then ends as `arrived` with the move time as its arrival. A Stay switches to the Stay package
on the same token. While that NPC stays unloaded, each Stay sample counts it by position within
512 units and accepts no running package, but never another package. Once it loads, the normal
loaded rules apply.

The player update clears the Stay at `until_gamets` whether or not `stay_complete` is true, so a
missed server does not leave the NPC sandboxing. The same update drops an actor a companion order
or another quest has taken. A new game or a successful load still clears a saved fill; a failed
load changes nothing.

The same token with the same actor, marker, mode and `until_gamets` answers `unchanged: true` and
the stored `stay_complete`. Any difference is `token_conflict`. Other actors may use the remaining free slots. A token whose task ended is remembered for 10 minutes of real time, up to 32 entries per slot. A later apply does not fill the slot. It answers `token_retired: true` with that token's
stored `stay_complete`. Status and release of the ended token answer the same stored value.

## Who wins

An admitted companion order, an admitted own-follower Follow, or a recruit that has joined the
stock follower faction releases this slot and does not touch the other system's package. A refused
order does not. The schedule quest priority is 99, below an order quest. Alias packages are chosen
by list order, not by that priority, so apply does not move this alias ahead of a quest that
owns the current package or supplies alias packages. A tracking alias alone is allowed.
A schedule can release automatic Background Life movement for the same actor. Dialogue and
direct assignments keep ownership. Background Life waits until the schedule releases the actor. `OrderQuest` does not count this quest as foreign, so the NPC can still be offered an order.

On a new game or a successful load the mode is set to 0 and a saved alias fill is cleared before
another apply. A failed load changes nothing. The owner and the ended-token list are not saved.

## Replaced connection

`schedule.clock.get`, `schedule.task.apply`, `schedule.task.status`, `schedule.task.release` and
`schedule.task.arrive` are bound tasks. The dispatcher keeps the connection the call arrived on and skips the handler
before it runs when that connection has been replaced. The JSON fields, the save and load checks,
and the player update are unchanged.

The player update releases Travel and Stay at the authored deadline, even during a disconnect.
Legacy travel without a deadline expires after two game days. Clock rollback or an unavailable
clock also releases the assignment. A load clears cached receipts and saved alias fills.
