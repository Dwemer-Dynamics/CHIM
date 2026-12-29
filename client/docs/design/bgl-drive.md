# Background Life drive mode: Travel, Stay, Sleep and Eat (phase 5)

Status: built (records, game side); server side in progress. Background: `docs/design/background-life.md` (roster, package watcher,
positions) and chim `managers/BglManager/README.md`.

An NPC whose `bgl.control` is `drive` can be sent by the server to a place (Travel) and kept there
(Stay). Everything else stays vanilla. The NPC is moved only by packages of CHIM-owned quest aliases,
the same way as the companion orders, so releasing the slot gives the NPC back to its own AI at once.

## Records: Background Life slots in CHIM.esp

`plugin/build_companion_orders.py` (consolidated mode) also writes `BGL_SLOTS = 10` Background Life
slots after the first five order slots. Each slot has a block of 8 light IDs, so later packages (Sleep,
Eat, Work, Find) can be added without moving any ID:

| Offset | Record | Type | Purpose |
| --- | --- | --- | --- |
| +0 | `CHIM_BglMode{n}` | GLOB | 0 off, 1 travel, 2 stay, 3 sleep, 4 eat. chim.dll sets it. |
| +1 | `CHIM_BglQuest{n}` | QUST | Alias 0 `BglActor` (optional, actors only) carries the packages; alias 1 `BglTarget` (optional) holds the destination marker. Priority 99: below the order quest (100), so a companion order always wins, and above other mods' quests that keep an NPC in an alias (`My Home Is Your Home` uses 98). Its packages run only while the mode global is 1 to 4, so with the mode off the other quest drives the NPC again. The priority alone is not enough: the engine looks for an alias package in the order of the actor's alias list (`ExtraAliasInstanceArray`), and a mod that filled its alias first won (tested in game: `My Home Is Your Home` kept its Sandbox until its quest was stopped). So `bgl.drive` moves the slot's entry to the front of that list before `EvaluatePackage`, and `bgl.drive.list` (each `bgl-track` pass) moves it back to the front and re-evaluates when a load or another mod put it behind (`bgl_drive_put_first`). |
| +2 | `CHIM_BglTravel{n}` | PACK | Travel to alias 1 while the mode is 1. Copied from `DA05RunilStart` (00035EBB, Travel template 00016FAA, 3 inputs). |
| +3 | `CHIM_BglStay{n}` | PACK | Sandbox within 512 units of alias 1 while the mode is 2. Copied from `HildeLoiter8x12` (0008B828, Sandbox template 0001C254, 12 inputs). |
| +4 | `CHIM_BglSleep{n}` | PACK | Sleep in a bed within 2048 units of alias 1 while the mode is 3. Copied from `HroggarSleep0x7` (000EAB3E, Sleep template 00019717, 17 inputs). Its bed selector (PTDA: any reference of object type 1A, a bed) is kept. |
| +5 | `CHIM_BglEat{n}` | PACK | Eat within 2048 units of alias 1 while the mode is 4. Copied from `EmbryEat7x1` (0008AFC5, Eat template 00019714, 21 inputs). Its food and chair selectors (object types 0F and 1B) are kept. |
| +6, +7 | reserved | | Not written. |

Slot 1 starts at 0x81B (the first free ID after the order slots), slot n at 0x81B + 8 × (n − 1);
slot 10 ends at 0x86A. Follow-actor packages use 0x86B to 0x86F and the order Sleep packages use
0x870 to 0x879. The schedule quest uses 0x87A to 0x87D, so the header's next object ID is 0x87E
(see [npc-schedule.md](npc-schedule.md)). Both templates are pinned by
the SHA-256 of their uncompressed record data, as the order templates are:

- `DA05RunilStart`: `12e6c918fa16961129a68e3f86e2835e2e5df94876bb02e9e5bc4e4cbe2915c9`
- `HildeLoiter8x12`: `c6773fb649a615b4dc9e7493def2ae2b1c8ceec524e5969fbef5ecdcb96b601f`
- `HroggarSleep0x7`: `7e7ba3f9418804d0920361454148b5da13f59aebce8a16284eaa61417a85bbc1`
- `EmbryEat7x1`: `674e3f6314671f203be367ff95f3e8ef61d287ff7815180cff2a5007c73b6f22`

The four were chosen among the stock packages of their template for having no conditions, owner
quest, script, idle or topic.

Each copy gets what the order packages get: general and interrupt flags cleared, the "any time"
schedule, CHIM's owner quest and exactly three conditions (`GetGlobalValue(CHIM_BglMode{n}) == mode`,
not in combat, not in a scene). Its location input (PLDT) becomes alias 1: `(8, 1, 0)` for Travel,
`(8, 1, 512)` for Stay, `(8, 1, 2048)` for Sleep and Eat. The verifier checks the new records like
the order records: template, input count, PLDT, conditions, aliases and flags, and that every order
record and base record is unchanged. Travel and Stay have no target (PTDA); Sleep and Eat have exactly
their object-type selectors, never a specific reference. A `CHIM.esp` generated before the Background Life slots has none of them; chim.dll then
logs `bgl_drive_unavailable reason=records_missing` and drive mode is off. One generated before
Sleep and Eat has no record at +4 and +5: its slots still drive travel and stay, `bgl_drive_qualified`
logs `sleep_eat=false`, and `bgl.drive` answers `mode_unavailable` to sleep and eat (the server then
sends a plain stay).

## Game side: `BglDrive`

`src/features/bgl/BglDrive` owns the slots, as `OrderQuest` owns the order slots. The alias fill and
clear helpers and their fingerprint checks are shared with `OrderQuest` (moved to one place), so
both run on 1.6.1170 and 1.5.97 with the same checks. Drive is not allowed on VR.

At `kDataLoaded` each slot is qualified: records only from CHIM.esp, the two packages matching
(owner quest, template, input count, the three conditions), the two aliases with the expected
flags. Unlike the order slots, an actor does not have to be loaded: Background Life sends NPCs who
are away from the player, and the engine runs their Travel package off screen.

Game-thread calls:

| Method | Params | Result |
| --- | --- | --- |
| `bgl.drive` | `actor` (`plugin` + `refid`, or `rid`), `mode` (`travel`, `stay`, `sleep` or `eat`), `target`: `{location: {plugin, baseid}}` or `{reference: {plugin, refid}}`. Required: `playthrough_id` and `session_id` of the load being played (lowercase UUIDs). Optional: `assignment_id` | `{slot, target_rid, distance, kept_slot}`. A successful scoped call also echoes those three ids plus `actor_rid` and `mode`. After the named load matches, every outcome is sent only on the original connection and load. A call without the load is `scope_required`, a malformed id is `bad_params` and another load is `session_mismatch`; none of them changes the slot. A call with an assignment whose actor still has a dialogue request on its slot returns `dialogue_owned` and does not change that slot. A call without `assignment_id` still drives, clears any remembered assignment, and clears a dialogue request on the slot it takes. |
| `bgl.drive.for_dialogue` | One `actor` identity as above, `mode: "travel"`, `target: {location: {plugin, baseid}}`, `playthrough_id`, `session_id`, `request_id` | Same slot result and actor checks as `bgl.drive`, and it records its own dialogue request on the slot. A mismatched load is refused. The result is sent only on the original connection and load. The assigned slot reports `dialogue_request_id` in `bgl.drive.list` until replaced, cleared or loaded again. |
| `bgl.release` | `actor`, `playthrough_id`, `session_id` (required, as for `bgl.drive`) | `{released, player_release_cleared}`: `released` is false when it held no slot; `player_release_cleared` is true when it cleared a reset key mark |
| `bgl.release.for_dialogue` | `actor_rid`, `playthrough_id`, `session_id`, `request_id` | `{released, dialogue_request_id}`. Releases only the slot still owned by that request. A missing or replaced slot returns `released: false`. |
| `bgl.drive.list` | none, or together `playthrough_id`, `session_id` and a unique `request_id` | `{available, slots, player_released}`. A return-home slot still includes `dialogue_request_id`. A scoped call echoes the three ids and adds `assignment_id` on a slot only when that slot's stored assignment is still the same actor, mode and target in that load. Before it reorders aliases, the list drops a stored assignment when the actor is dead, disabled, deleted, commanded, a player teammate, or holding a companion order, or when the stored actor, mode or target changed, and it does not reorder aliases in those actor states. An unscoped list never includes `assignment_id`. A bare actor, mode and target is not assignment evidence. |
| `bgl.arrive` | `actor`, `target`, `playthrough_id`, `session_id` (as for `bgl.drive`) | `{moved: true, target_rid}`: the actor is moved (`MoveTo`) to its slot's travel target. Refusals: `not_travelling`, `target_differs`, `actor_loaded`, `target_loaded` |

`bgl.arrive` is for a travel the engine did not finish while game time passed at once (a wait, a
sleep, fast travel): the server calls it when the walking estimate is well past and the NPC is
away from the player. Only the slot's own target is accepted, and neither the actor nor the
target may have its 3D loaded, so the player never sees anyone vanish or appear. The mode stays
travel; the server then switches to stay or releases the slot (a return home).

- A location target uses its world location marker (`BGSLocation::worldLocMarker`); a location
  without one is refused with `no_marker`. A reference target is used as it is.
- The actor keeps its slot from one call to the next: travel then stay changes only the mode and,
  when the target changed, alias 1. A free slot is taken otherwise; none free gives `no_free_slot`.
- Refusals: `bad_params`, `actor_not_found`, `actor_unavailable` (dead, disabled, deleted, the
  player), `commanded`, `has_order` (it holds a companion order), `player_teammate` (a follower
  with the player follows the player, not Background Life), `player_released` (the player reset it
  with the reset key; see below), `dialogue_owned` (a scoped drive will not replace a slot that
  still carries a dialogue request), `no_marker`, `target_not_found`, `no_free_slot`,
  `drive_unavailable`, `mode_unavailable` (sleep or eat without their packages).
- `bgl.drive.for_dialogue` carries what the NPC agreed to with the player, so it skips `has_order`,
  `player_teammate` and the schedule task refusal: it ends those orders and takes the NPC. A follower
  follows again once the slot is released.
- `go_through` takes a slot of the plugin's own (`startLocal`; see dialogue-actions.md, Go through).
  `bgl.drive.list` leaves it out, `bgl.drive` answers `has_order` and `bgl.release` does not empty it.
- Companion orders win: when the player gives an order to an NPC in a Background Life slot,
  `CompanionOrders` releases that slot first.
- The player wins too: `[Npcs] ResetKey` releases the NPC's slot (`reason=player_reset`) and
  marks the NPC (at most 32, oldest dropped first; a load clears them). While marked, `bgl.drive`
  refuses it with `player_released`, and `bgl.drive.list` names it under `player_released`. The
  server records the reset as a release (reason `player`) instead of sending the old drive again,
  and acknowledges with `bgl.release`, which clears the mark so a later decision can drive the
  NPC again.
- Package evaluation is asked again (`EvaluatePackage`) when the actor has a process; an unloaded
  actor picks the package up when the engine next runs its AI.
- Saves keep the alias fills and mode globals like any quest state. After a load the server asks
  `bgl.drive.list` and releases every slot whose NPC it does not drive at that point of the
  timeline.

## Server side (chim)

- `bgl.control = drive` (standard NPCs) adds two actions to the run: `travel` with a destination
  from a short list of known places (cities and towns of the location catalog, plus the places
  named in open standing orders), and `stay` (keep to the current place). The server checks them
  (known game location, not the current one, the NPC not near the player unless Run now) and calls
  `bgl.drive` after the run is stored, with nothing locked. Each proposal and its outcome is a row
  of `core_bgl_history` (`proposed`, `rejected`, `executed`, `failed`).
- Arrival: positions of drive NPCs are read every game hour (`bgl.track.drive_max_age_hours`). When
  the newest position is in the destination (or a location inside it), the NPC switches to stay
  there; the next run sees it is in the new place (and a sale there can go through).
- A travel that is not done after twice its estimated time (straight-line distance at walking
  speed) is marked `stuck` and released. Placing the NPC at the destination (`bgl.arrive`) comes
  later, with the time-skip handling.
- Setting `bgl.control` back to `observe`, or taking the NPC off the roster, releases its slot at
  the next pass.
