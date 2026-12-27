# Companion orders: Follow, Wait, Sit and Release

The player asks the NPC answering a typed or spoken line to follow them, to wait at the spot
where it stands when the order is carried out, to sit down (see [Sit](#sit)), or to end CHIM's order. The NPC still answers
in its own words; the order is applied by the game, never by the server.

Code: `src/features/orders/CompanionOrders` (offer, binding, lifecycle) and
`src/features/orders/OrderQuest` (the only code that changes the order quest).
Records: inside `CHIM.esp`, generated at build time by `plugin/build_companion_orders.py`
(earlier builds shipped them as the separate `CHIM_CompanionOrders.esp`, which existing installs
keep; see [Record sets and upgrades](#record-sets-and-upgrades)). Server side: chim
`managers/ActionsManager/README.md`.

## Records

Five new records per order slot, overriding nothing. Each slot lets one NPC hold one order, so
several NPCs can hold orders at once (see [Order slots](#order-slots)). The first slot's records
exist in two record sets with different local IDs:

| Record | CHIM.esp | CHIM_CompanionOrders.esp (legacy) | Purpose |
| --- | --- | --- | --- |
| `CHIM_OrderMode` (GLOB) | 0x802 | 0x800 | 0 no order, 1 follow, 2 wait, 3 sit |
| `CHIM_OrderFollow` (PACK) | 0x803 | 0x801 | Follow the player while the mode is 1 |
| `CHIM_OrderWait` (PACK) | 0x804 | 0x802 | Stay within 64 units of alias 1 while the mode is 2 |
| `CHIM_OrderQuest` (QUST) | 0x805 | 0x803 | Alias 0 `OrderedActor` carries the three packages; alias 1 `WaitPoint` holds the Wait marker or the seat, with no package |
| `CHIM_OrderSit` (PACK) | 0x806 | 0x804 | Sit on the furniture in alias 1 while the mode is 3 |

`CHIM.esp` also holds slots 2 to 5: the same five records again for each slot, named with the
slot number (`CHIM_OrderMode2`, `CHIM_OrderFollow2`, `CHIM_OrderWait2`, `CHIM_OrderQuest2`,
`CHIM_OrderSit2`, ...) at 0x807 to 0x80B, 0x80C to 0x810, 0x811 to 0x815 and 0x816 to 0x81A, in
the same order (mode, follow, wait, quest, sit). Each slot's packages read only its own mode
global and target only its own quest's alias 1. The legacy plugin keeps its single slot.

Slots 6 to 20 are at 0xB80 to 0xBF7, the first free IDs after the character presets, eight IDs per
slot in the order mode, follow, wait, quest, sit, follow actor, sleep, nearby sleep.
`append_order_slots()` adds them in the last build step, after the schedule slots, and refuses the
result unless every earlier record is byte for byte the same; the header's next object ID becomes
0xBF8. With a `CHIM.esp` built before them chim.dll uses the first five and logs the others as
unavailable.

Each slot also has `CHIM_OrderFollowActor` (PACK), mode 4, which follows alias 1. Those FormIDs
are 0x86B to 0x86F, after the Background Life block, so 0x802 to 0x86A do not move. A plugin
built before that package has no record there: Follow, Wait, Sit and Release still run, and an
explicit player target can still use the existing Follow Player route. A different record at that ID refuses the slot.

`CHIM.esp` keeps its own records unchanged: `CHIM_MCMQuest` (QUST 0x800) and
`CHIM_SilentVoiceType` (VTYP 0x801). It stays a light (ESL-flagged) plugin with Skyrim.esm as
its only master; the order records take the next free light IDs, 0x802 to 0x81A. The Background
Life slots follow at 0x81B to 0x86A (see [bgl-drive.md](bgl-drive.md)). Follow-actor packages
are 0x86B to 0x86F and the two Sleep packages of each slot are 0x870 to 0x879. The schedule
quest is the next four IDs, 0x87A to 0x87D (see [npc-schedule.md](npc-schedule.md)), and the
header's next object ID becomes 0x87E. A light plugin's own records must use 0x800 to 0xFFF.
`plugin/build_interact_records.py` then adds the Interact records at 0x87E to 0x8B0 (next object
ID 0x8B1; see [interact-records.md](interact-records.md)). Later build steps use 0x8B1 to 0x8B4,
the schedule slots 0x8C0 to 0x8E3, the character presets 0x900 to 0xB7F and the order slots 6 to 20
0xB80 to 0xBF7, so 0xBF8 to 0xFFF stay free for later records. Anyone editing the base `plugin/CHIM.esp` in a plugin editor
must not use 0x802 to 0x87D: the build refuses a base that already uses them or whose next
object ID is above 0x802, and the IDs cannot move later without breaking saves.

The Sit package was added after the other four records, so in each set it takes the next free ID
and none of the earlier IDs move. Plugins built before it hold the four records only: the
original `CHIM_CompanionOrders.esp` (header count 7, next object ID 0x804) and a `CHIM.esp`
generated before Sit (next object ID 0x806). chim.dll still runs Follow, Wait and Release from
them and only leaves Sit out; see [Record sets and upgrades](#record-sets-and-upgrades).

`CHIM_OrderQuest` has priority 100 in both sets (the build checks it), above DialogueFollower and
the usual follower frameworks, so CHIM's alias packages are evaluated before a follower's while an
order lasts. Every plugin written before this change keeps the quest at its earlier priority, 10:
the original four-record `CHIM_CompanionOrders.esp`, a `CHIM.esp` generated before Sit, and
five-record copies of either set generated before the change. chim.dll reads the selected
quest's priority (`TESQuest::data.priority`, DNAM) at `kDataLoaded` and never writes it. Such a
plugin still qualifies: Follow, Wait and Release (and Sit, when the set has it) keep working for
an NPC in no other quest's alias. The player teammate exception (below) applies only at priority
100 or more; under priority 10 no player teammate is offered orders, whether or not a follower
quest's alias holds it, and an order ends if its NPC becomes a player teammate or enters another
quest's alias, because a follower
quest above priority 10 could keep its own package running instead of CHIM's. The log shows
`companion_orders_teammates_unavailable reason=quest_priority` and `teammates=0` on the
qualified line. Only regenerating the plugin raises the priority; see
[Record sets and upgrades](#record-sets-and-upgrades).

Every package also needs the actor out of combat and out of a scene. Their procedure trees are
copied from three Skyrim.esm packages (`HowlSummonedWolfFollowPlayer`,
`DefaultHoldPositionCurrentLoc64`, and `CWFinaleEnemyLeaderSitThrone` for its SitTarget template,
with the target changed to alias 1), so the build reads the user's own Skyrim.esm and the
generated plugin is not committed. Each template must match a known SHA-256 of its record
data; any other Skyrim.esm stops the build. Before writing, the script parses the finished
plugin again and refuses it unless it holds exactly the expected records and every
safety-bearing field is as expected: neutral general and interrupt flags, the "any time"
schedule, the owner quest, exactly the three conditions, the template and input count
(PKCU), the player as Follow target with distances 96 and 192, alias 1 with radius 64 as the
Wait location, no idle or topic, no script, and the alias flags and packages of both aliases.

For `CHIM.esp` (`--base`) it also refuses the result unless:

- the base is a light plugin whose header count matches its records and groups, has no GLOB or
  PACK group yet, and uses none of 0x802 to 0x806 (next object ID at most 0x802);
- every base record is present byte for byte, in its original group and order, and every base
  group keeps its header apart from its size;
- the header differs from the base only in the HEDR record count (+106: eight records for each of
  the five order slots, six for each of the ten Background Life slots, four schedule records, and
  the new GLOB and PACK groups) and next object ID (0x87E);
- the added records are exactly the bytes the script generates for the CHIM.esp IDs. The order
  quest goes into the existing QUST group; groups are GLOB, QUST, PACK, VTYP, the game's order.
  The packages are Follow, Wait, Sit and FollowActor in the PACK group and in alias 0. Within each group the
  slots follow each other, slot 1 first; slot 1's records are byte for byte those of a
  `CHIM.esp` generated before the slots existed.

Against a `CHIM.esp` generated before Sit, the MCM quest, voice type, mode global and Follow and
Wait packages are byte for byte the same; the quest differs by the Sit package added to alias 0
and by its priority (100 instead of 10).

The base file is only read; the script refuses to write over it. `--legacy` writes
`CHIM_CompanionOrders.esp` with the legacy IDs, the Sit package at 0x804 and the follow-actor
package at 0x805. That is six records, header count 9 (six records and three groups) and next
object ID 0x806. A plugin built before the follow-actor package keeps next object ID 0x805 and
simply has no record at 0x805. Its mode global and Follow and Wait packages are byte for byte
those of the original four-record plugin from the same Skyrim.esm, and its quest differs by the
Sit package and, when the follow-actor package is present, by that package on alias 0. The build
and deploy do not use the legacy file.

`cmake --build <dir> --target deploy` (or the `companion_orders_plugin` target) writes
`<build>/plugin/CHIM.esp` from the base the deploy step would otherwise ship (`Data/`, which is
copied last and so wins, then the repository root, then `plugin/`) and packages it as `CHIM.esp`. The same inputs always give the same
bytes; the script prints the SHA-256. When this configure can generate it, a missing generated
file, or one without `CHIM_OrderQuest` or `CHIM_OrderSit`, stops the deploy; the base `CHIM.esp` is never shipped in
its place. These checks run before the deploy clears, creates or copies anything, so a stopped
deploy leaves the destination (including the build-tree deploy folder) unchanged.

Fallback without Python 3, Skyrim.esm or a base `CHIM.esp`: configure and deploy print a CMake
warning and the deploy ships the base `CHIM.esp` (MCM quest and voice type only). Orders are then
unavailable (`companion_orders_unavailable reason=records_missing`) unless the legacy plugin is
installed. The fallback is only for folders that do not already have the order records: when the
destination `CHIM.esp` contains `CHIM_OrderQuest` or `CHIM_OrderSit` and the base would not, the
deploy stops before changing anything, because the base copy would remove 0x802 to 0x806 from
saves that use them. The generated file always has the Sit package, so no deploy replaces a
`CHIM.esp` that has it with one that does not. No
file there is replaced or removed, including `CHIM_CompanionOrders.esp`. Configure with Python 3
and Skyrim.esm so `CHIM.esp` is generated, or deploy to another folder.

No record touches DialogueFollower, a faction, an actor base, another quest's alias or
package, or any per-NPC data.

### Record sets and upgrades

`CompanionOrders::install()` selects exactly one record set for the first slot before
`OrderQuest::qualify()` reads any record:

- `CHIM_CompanionOrders.esp` loaded (as a full or light plugin): the legacy set, 0x800 to 0x804
  in that plugin (0x804, the Sit package, is absent from the original four-record copy). The order
  records inside `CHIM.esp` stay dormant: never started, read or written; their mode global
  stays 0, so their packages cannot run.
- Otherwise: the set in `CHIM.esp`, 0x802 to 0x806 (0x806 absent from a copy generated
  before Sit).

Slots 2 to 20 always come from `CHIM.esp`, with either first slot. A slot whose records are
missing (a `CHIM.esp` generated before the slots) is logged as
`companion_orders_slot_unavailable reason=records_missing` and simply not used; one that fails a
check is not used either. The first slot decides whether orders are available at all;
`companion_orders_slots usable=N` says how many slots qualified.

A selected set that is missing or fails any check leaves orders unavailable for the session. It
never falls through to the other set, so a broken legacy install is not silently replaced by
records with different ownership. The log line names the set: `record_set=legacy` or
`record_set=consolidated`, and `sit=true` or `sit=false`. Every later check (onlyFrom, package
shape, aliases, runtime version and helper fingerprints, the alias entries after each fill, the
save/load scrub and release) is the same for both sets and reads only the selected records.

A selected set without the Sit package (no record at its Sit ID) still offers Follow, Wait and
Release. Its requests carry `companion_orders` but not `seat_orders`, a reply with the verb `sit`
is refused (`companion_order_rejected reason=sit_unsupported`), and no Sit, seat search, ground
seat or Sit fallback runs. Its alias entries must then hold exactly Follow and Wait. A record of
any kind at the Sit ID that is not the exact Sit package refuses the whole set; it is never
treated as absent.

Upgrading an existing install:

1. Keep `CHIM_CompanionOrders.esp` installed and enabled. Saves made with it name its records,
   including any quest alias fill, mode value and Wait marker; CHIM never remaps those saves.
2. Install the new `CHIM.esp` over the old one. Its own records keep their IDs, so saves that
   use the MCM quest or the silent voice type are unaffected. Deploying into an existing mod
   folder replaces `CHIM.esp` by content and never removes `CHIM_CompanionOrders.esp`.
3. While both are loaded, chim.dll uses only the legacy set. An original four-record legacy
   plugin keeps Follow, Wait and Release without Sit. To add Sit there, replace it with the
   `--legacy` output: the four earlier records keep their IDs and Follow, Wait and the mode
   global keep their bytes. Replacing it is also the only way to give the legacy quest priority
   100; a kept original plugin stays at priority 10, so it serves non-teammates only (see
   [Records](#records)).

New installs get `CHIM.esp` only and use the set in it. Do not add the legacy plugin to an
install that never had it, and do not remove it from one that has it.

### Trust boundary

The generated plugin is required unchanged; only the build checks it completely. The split is:

- Build: the three Skyrim.esm templates must match their known SHA-256, and the finished
  plugin is parsed again and refused unless it has exactly the five order records (plus the
  preserved base records, for `CHIM.esp`) and the schema listed above, including the Follow
  target and distances, the Wait location and radius, the Sit target and the alias packages.
- Runtime (`OrderQuest::qualify()`): refuses any other plugin's override of the order records
  and checks only the fields the pinned SDK describes (listed below). The quest priority is
  read only to decide the teammate exception, never to refuse the set. It does not read the
  package data inputs (Follow target, distances, Wait location, radius) or the aliases'
  authored package lists: the pinned SDK exposes neither, and CHIM does not guess their
  offsets. The packages an alias really gives an actor are instead checked after each fill,
  from the actor's alias list, and a mismatch fails closed.

A copy of the plugin with the same name whose records were edited in place is unsupported.
Edits to the fields the runtime reads
refuse orders; edits to the fields only the build checks are not detected in game.

## When orders are available

At `kDataLoaded`, once, `OrderQuest::qualify()` requires:

- the plugin of the selected record set, and each of its order records coming from that plugin
  alone (another plugin's override of any of them refuses orders). The Sit ID may hold no record
  at all (a set built before Sit: Follow, Wait and Release only); any record there must be the
  exact Sit package, or the whole set is refused (`reason=sit_record_differs`);
- the Follow and Wait packages, and the Sit package when the set has it, in the exact generated
  shape the runtime exposes: owner quest, package type,
  zero general and interrupt flags, "any time" schedule, Skyrim.esm template and input count,
  and exactly the conditions "mode is 1 (2, 3)", "not in combat", "not in a scene", in that
  order. The Follow target, distances, Wait location and radius and the Sit target are data
  inputs the pinned SDK does not describe, so they are checked by the build only;
- exactly two aliases, each a reference alias owned by the quest, with its exact ID and flags
  (their authored package lists are checked by the build only);
- Skyrim SE 1.6.1170 or 1.5.97 (the rest of the executable file may differ, for example a copy
  unpacked with Steamless for debugging; only the two helpers below are called and checked);
- the alias fill and clear helpers at their known offsets, each matching its unwind entry,
  size and byte hash. No other runtime is supported by these qualified helpers.

The alias packages are checked where they are used: after each fill, CHIM's entry in the
actor's alias list must hold exactly the selected set's packages, the Follow, Wait and Sit
packages' FormIDs (Follow and Wait for a set without Sit, plus FollowActor when that record
exists) once each, all owned by the quest; the marker's (or seat's, or follow target's) entry
must hold none. A save from before FollowActor still scrubs the shorter list.

The player update hook (the qualified 1.6.1170, 1.5.97 or VR 1.4.15 `PlayerCharacter::Update` slot) must
also install. It is installed at data load in any case; only push-to-talk and open mic polling
need push-to-talk to have started. Journal, companion and post-combat comment, combat bark and
game call polling run whenever the hook is installed.

## One line, one order

1. `DialogueRequests::sendTo()` calls `CompanionOrders::offer()` for every typed or spoken
   line. A new line closes the previous offer and drops an order not yet applied, and takes
   a cancellation ticket. The line carries `"companion_orders": 1` only when the session is
   ready, no world change is pending, the NPC is a managed registered NPC within listening
   range, and either the NPC already holds an order in a slot (with no change or cleanup of it
   pending), or a free slot (no order, nothing to clean up, quest running and clean) exists, the
   NPC is in no other slot's alias and runs no other slot's package, and it is eligible. The offer is published only if no
   cancellation or disconnect raised the ticket meanwhile; no lock is held during game calls.
2. Eligible means: loaded with an AI process, enabled, not deleted or dead, not a commanded
   actor, not in combat or a scene, in no other quest's alias, and running no CHIM package.
   A player teammate (a follower) is the exception to the alias rule only when the selected
   quest has priority 100 or more: its follower framework (DialogueFollower or a mod's own
   quest) holds an alias, and that is allowed. At priority 100 CHIM_OrderQuest is above
   DialogueFollower and the usual follower quests, so CHIM's package is expected to win while
   the order lasts (not verified in game); when the order is released the mode is 0 and the
   follower package runs again. A follower quest of priority above 100 is not detected and may
   still outrank CHIM. A plugin generated before this change keeps priority 10 and gets no
   teammate exception: every player teammate is refused there, with or without another quest's
   alias (see [Records](#records)). Under a priority-100 quest an NPC another quest holds is
   offered orders too (a home mod such as My Home Is Your Home keeps its NPCs in an alias):
   the engine looks for an alias package in the order of the actor's alias list
   (`ExtraAliasInstanceArray`), not by quest priority (tested in game with Background Life), so
   CHIM's entry is moved to the front of that list on bind, on every mode change and on each
   supervision pass (`companion_orders_put_first`). Under priority 10 such an NPC is never
   offered orders.
3. The server returns at most one `companion_order` (`follow`, `wait` or `release`) on the
   first line of the NPC's reply, with the line's `chain_id`, the NPC's rid and character ID.
   The server binds the offer to the exact original line text, so an extension that rewrites
   the line removes it.
4. `DialogueResults` passes an NPC reply that survived the session, reply-fence and Rechat
   checks to `CompanionOrders::takeReplyOrder()` (API worker). A reply that is not an object or
   names another chain leaves the open offer alone. A reply of the offered chain closes the
   offer, then must match it exactly, each field with its JSON type: string verb, `chain_id`
   and `owner_rid`, integer `character_id` and `speaker_character_id`, a `segment` object
   with integer `index` 0, the NPC FormID, session and the two-minute lifetime. Nothing
   there throws; any mismatch refuses the order, which is taken at most once.
5. The order is queued only when SpeakerManager accepted the line for playback. Cancel reply,
   a push-to-talk press, a new line, a disconnect or a load drop it until it is applied.
6. On the next player update the game thread checks it again (cancellation count, session,
   the exact actor handle and FormID, distance, eligibility) and applies it through
   `OrderQuest`. Each applied order gets a new generation. The cancellation count, session,
   actor and generation are checked once more right before the bind, also for an order that
   waited on a cleanup.

The network threads only write CompanionOrders' own queued data and atomics; every game
object is read and changed on the canonical player update. With no order and no cleanup, a
player update costs a few atomic reads. While an order or cleanup exists, the checks run at
most every 250 ms; no file, hash or network work happens on the update.

## What each verb does

| Order now | follow | wait | sit | release |
| --- | --- | --- | --- | --- |
| none | fill alias 0, mode 1 | fill alias 0, new marker in alias 1, mode 2 | fill alias 0, seat in alias 1, mode 3 | nothing |
| follow (this NPC) | nothing | release, then fill alias 0, new marker, mode 2 | release, then sit; follows again when it stands up | release |
| wait (this NPC) | release, then fill alias 0, mode 1 | release, then fill alias 0, new marker, mode 2 | release, then sit | release |
| sit (this NPC) | release, then fill alias 0, mode 1 | release, then fill alias 0, new marker, mode 2 | nothing | release |

### Follow on a follower

Follow is left to the follower system when the NPC is a follower, so CHIM never puts its own
Follow package over a follower framework's (AFT, EFF, NFF and the like replace
DialogueFollowerScript but keep its factions, global and `WaitingForPlayer`):

- **Active follower** (in `CurrentFollowerFaction` with rank 0 or more, or a player teammate such
  as a quest companion): no CHIM package. Any CHIM order on it (Wait, Sit, an earlier Follow) is
  released, and a set `WaitingForPlayer` is cleared, as `DialogueFollowerScript.FollowerFollow()`
  does, so its own follow package runs again. Logged as
  `companion_order_applied verb=follow route=own_follower_package`.
- **Any other NPC**, including a potential follower: CHIM's temporary Follow package, as in the
  table above. An explicit Make Follower action recruits a new party member through the stock
  follower quest.

An active follower resuming its own package needs no CHIM order slot. Dead, commanded or fighting NPCs are refused
(`actor_not_eligible`). Wait and Sit are unchanged for followers.

### Reset key

`[Npcs] ResetKey` (no key by default; for example 75, Numpad 4) ends everything CHIM holds on the NPC
under the crosshair: Cancel reply is applied first (the open offer and any order not yet
applied are dropped), then on the next player update every slot whose order, pending change,
alias or package names that NPC is released (`player_reset`) or, when nothing is active,
quarantined so its cleanup removes what is left. A slot blocked by state CHIM did not write only
has its mode turned off. The NPC then chooses its own package again, and a notification says
whether anything was reset (`companion_orders_reset slots=N other_released=B`). A key equal to the chat,
Utilities or activate key is ignored at load.

The key also releases the NPC's Background Life slot at once (`bgl_drive_released
reason=player_reset`) and marks the NPC, so a drive the server decided earlier (for example one
refused with `has_order` while it followed) is refused with `player_released` instead of taking
it again; see `docs/design/bgl-drive.md`. The input sink only matches and logs the key-down
(`npc_key_pressed key=reset`); the crosshair, the menus and the release are read in a game-thread
task (`npc_key_target` or `npc_key_ignored reason=paused|confirmation`). The activate key works
the same way. Load logs `npc_keys_registered activate=N reset=N`.

### Buttons: Wait Here, Follow Me, Halt AI Actions

These give the player's own order without a line, as the original's buttons did; the server is not
asked and no receipt is posted.

- **Wait Here** and **Follow Me** (CHIM Chat's Scene drawer, for the NPC who would answer when the
  chat opened) call
  `queuePlayerOrder()`. The NPC must pass the checks of a Director scene order (`sceneEligible`):
  managed in this game's session, near, eligible, a slot free. The command is queued with the
  current cancellation ticket and applied on the next player update by the usual `apply()`, so
  a line, Cancel reply, push-to-talk press or load before then drops it. A refusal at click time or
  at apply time shows a notification (`companion_order_not_queued source=player`,
  `companion_order_refused ... chain_id=player`). The window closes first, so the order applies as
  soon as the game runs again.
- **Halt AI Actions** (both windows) does what Cancel reply does, then `requestHalt()` drops offers
  and orders not yet applied and, on the next player update, ends the order or pending change of
  every slot through the usual release (`player_halt`), with one notification for all of them
  (`companion_orders_halted slots=N`). CHIM Chat stays open. The first press only arms the button ("Press again to halt"); a second press within four
  seconds sends it, and moving focus away disarms it.

Another NPC's order does not matter: each NPC has its own slot. An NPC with no order takes the
first free slot; with all slots in use the line is offered nothing
(`companion_orders_not_offered reason=no_free_order_slot`, after `companion_orders_slots_busy`, which
names what each slot is doing and for which NPC).

A change of order is never made in place. The old order is released completely (below) and
the same NPC is bound again for the new one. When the release needs later frames (the AI has
not dropped CHIM's package yet), the new order waits as
a pending transition for at most 5 seconds; it is logged as `transition_pending` and only
`companion_order_applied` means it took effect. A pending transition is an order not yet
applied: Cancel reply, a push-to-talk press, a new line, a disconnect or a load drops it,
while the release of the old order still finishes. It goes on only if, immediately before
the bind, its cancellation ticket, session, exact actor and generation are still current, no
disconnect came, and the NPC is eligible again. Otherwise the NPC stays released and
`companion_order_refused` is logged. The same last check guards an order applied at once.
A cancellation that arrives after that check is ordered after the order and does not undo
it; a disconnect at that point still ends it, as for any order applied before the drop. No
new order is accepted for that NPC, and its slot takes no other NPC, while a transition or
cleanup of that slot is pending; the other slots are not affected.

Release follows the checked sequence: mode 0; clear alias 0 only while it holds the actor
recorded when CHIM filled it (FormID too), with exactly CHIM's entry, other quests'
entries left as they are; let the AI choose again; while the actor is loaded, wait until the
selected, current and run-once package slots hold no CHIM package; clear alias 1; then disable and
delete the marker. Neither the actor nor the marker has to be loaded, as in Background Life. An applied order is not undone by Cancel reply.

## Sit

A line offers Sit with `"seat_orders": 1` next to `"companion_orders": 1`, and the server answers
with the verb `sit`. The model never names a seat: on the player update that applies the order,
`SeatFinder` (`src/skyrim/SeatFinder`) looks for one and `SeatOrder`
(`src/features/orders/SeatOrder`) watches the order from then on.

Sit is offered to a living, conscious NPC that is not in bed, going to bed or getting out of it. It
does not matter whether it stands, sits or is between the two: a seated NPC often stands up to talk
and is still on its way back (`kWaitingForSitAnim`) when the player speaks again. A standing NPC may
still have furniture recorded by the game, for example a bench it left; that does not withhold the
offer, and it does not count as seated there. `seat_offer` logs the posture and the furniture
when Sit is left out of a line, or offered to an NPC with furniture recorded.

**Finding a seat.** The loaded references within `[Seat] SearchRadius` of the player are visited
(bounded to 4096 references and 4 ms). A reference is a seat when its base is furniture, it is
enabled, loaded, in the player's worldspace (or interior cell), not a workbench, without an
excluded keyword (Skyrim's mining and wounded floor markers, plus `[Seat] ExcludeKeywords`), in no
quest alias, within `MaxHeightDifference` of the player's height, and its loaded model
(`BSFurnitureMarkerNode`) has at least one marker of animation type Sit enabled in the furniture
record. Recognising seats by their model is what makes furniture from other mods, such as
Campfire's camp seats, count. Each sitting marker is free unless another actor (the player
included) occupies it or holds a reservation on it (`ExtraReservedMarkers`); an occupant whose
marker is unknown takes one marker away. Seats with a free marker are sorted by their distance to
the player plus their height difference; the first five are kept. Every search is logged as
`seat_scan` (with a count for each refusal) and one `seat_candidate` line per seat.

**Already sitting.** When the order arrives while the NPC already sits on furniture (the player
seated it with a favor, or its own AI did), that furniture is kept: `OrderQuest::sit()` takes it
into alias 1 (`seat_keep`), unless a free seat is nearer to the player by at least 64 units, counting
distance plus height difference; then the NPC moves to that one. An NPC already seated by a Sit order,
also one that reached its seat and stands for a moment, is compared the same way when it is asked
again (`seat_compare`): with a nearer seat the order is released and starts again, keeping any
Follow it was going to resume; without one nothing changes and the order reports `already_sitting`.
Seats that could not be reached in the last 10 minutes do not count. For the kept seat distance,
height and ownership are not checked, since the NPC is already there; workbenches, excluded markers,
furniture without a sitting marker and furniture in a quest alias are not kept and the search runs
as usual. If the kept seat then fails, the order goes on with the search below.

**The walk.** `OrderQuest::sit()` puts the seat in alias 1 and sets the mode to 3; the Sit package
does the rest. Every 250 ms `SeatOrder` checks the walk:

- the seat was disabled, deleted or unloaded: `seat_gone` (a point still without its 3D gets 5
  seconds to load it first, since a ground seat CHIM just placed loads its model a few frames later);
- no free marker is left for the NPC (someone sat down or reserved it): `seat_taken`;
- the NPC got no closer by 64 units in `NoProgressSeconds`: `no_progress`;
- the NPC stands within 128 units and has not sat down after 5 seconds: `not_seated`;
- the walk took longer than `MaxWalkSeconds`: `walk_timeout`.

Each of these (`seat_retry`) clears alias 1 (`OrderQuest::clearPoint()`, mode 0 first) and sends
the NPC to the next seat; alias 0 keeps the NPC. A seat the NPC could not reach is skipped by later
searches for 10 minutes. After `MaxAttempts` seats, or when none is left, the NPC sits on the
ground where it stands: CHIM places Skyrim's `SitCrossLeggedMarker` there, owns and deletes it like
the Wait marker (`seat_fallback_ground`). If that fails too, or `GroundFallback=0`, the NPC waits
where it stands (`seat_fallback_wait`). The NPC is never moved by teleport. A Sit order that ended
in Wait does not count as sitting: asking the NPC to sit again starts a new search instead of being
ignored as `already_sitting`.

**Standing up.** Whatever happens first ends the order (`seat_end`): `DurationGameHours` (6 hours of
game time, read from the in-game calendar, so waiting or sleeping counts) since the order was
applied, another order, combat, a scene, or a load. Before the NPC has sat down, the player going
farther than `LeaveDistance` or into another cell while either is indoors also ends it
(`player_left`). Once seated (or in the Wait fallback) it does not: the NPC stays until its time is
up even when the player leaves the cell. If the NPC's cell unloads meanwhile, the order keeps its
alias and mode (CHIM's Sit package outranks the follower's, so the NPC is not pulled after the
player) and only the time is watched; when it runs out while unloaded the order is released
(`seat_end ... unloaded=true`). When the NPC was following
before it sat down, it follows again (alias 1 cleared, mode 1); otherwise the order is released as
usual. Once seated, the NPC may stand for a moment to talk; its package seats it again and the
order is not considered failed.

Several NPCs can sit at once, one per slot. Two slots never pick the same furniture: a seat in
use is in its slot's alias 1, and the search leaves out furniture in any quest alias.

## Order slots

`CompanionOrders` keeps one `OrderQuest` per slot (`OrderQuest::SLOTS`, twenty), each with its own
quest, mode global, packages, ledger, `SeatOrder`, active order, pending transition, cleanup and
blocked state. A slot never reads or writes another slot's records. An NPC is in at most one
slot: a slot binds an NPC only when no other slot has it in its alias 0 or runs one of its
packages (`in_other_order_slot`), and later orders to that NPC go to the slot that holds it. A
slot whose release failed is blocked until the next load; the others keep working. A disconnect
ends every order applied before it, in every slot. A load scrubs every slot. All log lines that
concern one slot name it (`slot=N`).

## Ownership ledger

`OrderQuest` keeps a ledger of what it wrote in the current world: the actor it filled into
alias 0, the actor whose package slots it still waits on, and the marker reference it created.
Each entry stays until its removal is confirmed, also through a pending or quarantined
cleanup.

- Alias 0 is cleared only while it holds the recorded actor. If another writer put another
  reference there, nothing is cleared and orders stay unavailable until the next load.
- A loaded actor that still runs a CHIM package keeps the cleanup pending. An unloaded actor does
  not: its alias entry is removed and confirmed, so it chooses another package when the engine next
  runs its AI, and no slot binds it while it still runs one of CHIM's. An actor that no longer exists
  only has its alias cleared (`companion_orders_actor_gone`).
- A cleanup that has to wait logs each new reason once: `companion_orders_cleanup_pending slot=N npc=... reason=...`.
- Only the marker CHIM created in this world, recorded the moment it was created (also when a
  later check or the alias fill fails), is ever disabled and deleted. Alias 1 may be cleared
  whatever it holds, but a marker without that record is never disabled or deleted.

## Ending and quarantine

- The NPC unloads, is disabled or deleted: the mode goes to 0 at once and the next check empties
  the slot, without waiting for the NPC to load again. A Follow order therefore ends when the
  player leaves the NPC behind or takes a load door before the NPC is checked again.
- The NPC dies, enters combat or a scene, becomes a commanded actor, or (under a priority-10
  set only) another quest puts it in an alias: CHIM's order ends with the mode set to 0 first, and only CHIM's own alias is
  removed. Under a priority-100 quest a player teammate's other aliases are taken as its follower
  framework's, so becoming or being a teammate does not end it; under a priority-10 set
  becoming a player teammate ends it even with no other quest's alias, and other aliases count
  like any other quest's, so an NPC recruited during an order ends it. The same rule is
  applied when the order is offered, bound and supervised. This covers only these known states;
  CHIM does not detect other packages a foreign framework may give the NPC, or a follower quest
  whose priority is above CHIM's.
- The server link drops: the order applied before the drop is released, and a pending
  transition does not go on; an order applied later is kept.
- Any failed or unconfirmed step turns the mode off and leaves the rest to the cleanup. A step
  that finds state CHIM did not write is not retried; orders stay unavailable until the next
  load.

## Followers left behind

A Sit, Sleep or Wait order keeps its NPC where it is also when the player leaves. Two things could
pull a follower away, and both are handled:

- **Its cell unloads.** The order keeps its alias and mode instead of being quarantined
  (`actor_unloaded` is only used for Follow orders and a Sit still walking to its seat), so CHIM's
  package keeps outranking the follower package. Only a Sit order's `DurationGameHours` is watched
  while unloaded.
- **A follower framework warps it to the player.** Nether's Follower Framework (with "Allow Warp")
  and similar mods move every follower to the player on a location change, unless the follower's
  `WaitingForPlayer` actor value is not 0. When an active follower (player teammate or current
  follower) gets a stay-in-place order and its `WaitingForPlayer` is 0, CHIM sets it to 1
  (`companion_order_follower_held`) and sets it back to 0 when the order ends or a Sit turns into
  Follow, only if it is still 1 (`companion_order_follower_released`). A wait the player or another
  mod gave is never touched. The note that CHIM set it is kept in the co-save with the order. An NPC
  script's sit holds no follower, since a save does not keep that order; a Sit the player gives on
  that seat takes the order over and holds it then.

## Saves and loads

The engine saves the quest state, both alias fills, the mode global and the marker reference
with the game. CHIM also writes the settled order of each slot to the co-save (record `CORD`,
version 1, `companion_orders_saved count=N`): the slot, the actor, alias 1's reference, the point
CHIM placed (Wait marker, ground seat, sleep anchor), the mode, and for Sit the seat kind, the
game hour the order began, whether it was seated and whether it resumes Follow; for sleep, exact or
fallback and whether it was proven. A slot with a cleanup, a pending change or a block is not
written. On load (`companion_orders_loaded`), the slots the co-save names keep the save's mode at
`kPostLoadGame`, and the first player update, right after the scrub below is set up, takes each one
back with `OrderQuest::adopt()` when the loaded aliases still hold exactly that order: the actor in
alias 0 with CHIM's exact entry, and alias 1 holding the saved point (nothing for Follow). The
ledger then names those references again, the scrub ends for that slot, and the NPC keeps sitting,
sleeping, waiting or following without getting up (`companion_order_restored`). A Sit order keeps
its seat and its start time, so `DurationGameHours` still counts from when it was given; a proven
sleep stays proven and an unproven one gets a new proof time. Receipts are not carried over. When the
aliases no longer match (`companion_order_restore_refused reason=...`), the mode goes off and the
slot is scrubbed as before. The actor may be unloaded at that moment; the order then waits as it
does after a cell change.

- `kPreLoadGame` may arrive off the game thread, so it only raises the fences: pending offers
  and orders are dropped and every game change waits until the outcome of the load is known.
  The ledger is kept.
- `kNewGame` and a successful `kPostLoadGame` mark the world as replaced. If the message comes
  on the game thread the mode is set to 0 at once (on any runtime) except in slots with a saved
  order to take back; the next player update
  sets it to 0 again, drops the ledger (its handles named the old world), and scrubs the saved
  aliases before any order is offered: alias 0 is cleared only for an actor that holds exactly
  CHIM's entry; alias 1 is cleared too, neither waiting for its cell to load, and that saved marker
  is never disabled or deleted. It stays in the save as an unused XMarker. This does not wait
  for the server or the session's ready handler.
- A failed `kPostLoadGame` keeps the old world: the mode goes to 0, the order and any pending
  transition end, and the ledger is cleaned up as usual while commands stay unavailable (the
  session is not ready again until a new load). This assumes the engine really kept that world,
  which was not tested.

Known gaps:

- A save made while an order was active, loaded without chim.dll or on another runtime, lets
  the saved order run again; on another runtime chim.dll only turns the mode off, and only
  when the load message comes on the game thread.
- Removing the plugin from a save that has an order leaves the engine's own handling of the
  missing records. This includes removing `CHIM_CompanionOrders.esp` after the upgrade.
- A save made with a four-record plugin during an order, loaded after that plugin was replaced
  by the five-record one, may hold CHIM's alias 0 entry with Follow and Wait only. The scrub
  after the load also accepts that exact entry (CHIM's own quest and alias, Follow and Wait once
  each, nothing else) and clears it; any other entry fails closed and orders stay unavailable
  for that save. Going back from five records to four with a saved order whose entry names the
  Sit package also fails closed the same way. Other quests' aliases are never cleared.
- The record set not selected is never touched. A save made with CHIM.esp's set active and then
  loaded with the legacy plugin added keeps any saved order of CHIM.esp's set as the engine
  stored it; chim.dll neither turns its mode off nor scrubs its aliases.

## Not proven

The records and the exact fill and clear calls match a fixture that was exercised on this
runtime in an unsaved session: Follow, Follow to Wait, Wait, release with the actor loaded, a
higher-priority quest taking over, and mode-off fencing while the actor was unloaded.
Cleanup after re-entry remained unqualified.
In-game testing of this code was waived for this source delivery. Not exercised and not tested
in game:

- the runtime qualification of the generated records (flags, schedule, conditions, template)
  and whether alias package entries carry the packages' own FormIDs; if not, binding fails
  closed and orders never apply;
- every change of order (release then rebind), pending transitions and their timeout;
- deleting the Wait marker (`Disable` and `SetDelete`) and clearing alias 1, also while its cell is unloaded;
- emptying a slot whose actor is unloaded, and slots 6 to 20;
- following through load doors, combat, scenes, sleeping or fast travel;
- the scrub after a load, the failed-load cleanup, any save made during an order, and a cold
  load on another runtime;
- the generated plugin loading in game, other load orders, and other mods or follower
  frameworks using these NPCs;
- orders given to a player teammate: whether priority 100 puts CHIM's packages ahead of
  DialogueFollower and each follower framework, whether the follower package resumes after the
  release, and that every player teammate is refused (and a recruited NPC's order
  ends) under a plugin generated before the change (priority 10);
- the consolidated `CHIM.esp` loading in game (light-plugin IDs 0x802 to 0x806), the record-set
  selection with the legacy plugin present, absent or both loaded, a selected set with or
  without the Sit package, the scrub of a saved Follow and Wait entry, and any existing save
  after the upgrade. Native and in-game checks were not run for this change;
- the model choosing the right action.

The Sit order (seat search, walk supervision, retries, the ground seat and the return to Follow)
has not been run in game either, and neither has the generated Sit package.

The logged `companion_order_applied` and `companion_orders_cleanup outcome=done` describe the
alias and mode state CHIM checked, not that the NPC physically follows or waits, and not that
the NPC's ordinary AI state was restored.

## Action receipts

A two-step order (the order on `dialogue.action`, not the order on the spoken line) is reported
only when that message's top-level `action_receipt` is the integer `1`. The request advertised
`action_receipts` on the direct line, on a Director instruction that also offered sleep, or on the
Rechat continuation that offered sleep for its pinned responder.
The speech gate is unchanged: a reply-line order is still
queued only after the line is accepted for playback, and it is not reported. A `dialogue.action`
order is still queued when the message is taken.

The outcome words and the reason codes are in [Dialogue actions](dialogue-actions.md#action-receipts).
For an order, `applied` is only `order_bound`, `already_following`, `already_sitting`,
`own_follower_package`, or `released`. `released` waits until an explicit
Release has actually finished, including one whose cleanup was still pending. A load, a failed
load, or a disconnect drops a report that has not been sent and does not send it afterwards.
Nothing of the order is saved, and a dropped report is not rebuilt from the save.

## Go To Sleep

The game offers `sleep_orders: 1` alongside the companion order, dialogue action and action receipt
capabilities on an eligible direct player line. It binds that offer to the actor, load and server
connection. The server sends one receipt-bearing `dialogue.action` for `go_to_sleep` with companion verb
`sleep` in either action resolution mode. The model supplies no bed or destination.

The companion slot first tries an exact free bed near the player. Mode 5 binds that bed in alias 1.
After a complete search with no bed, mode 6 uses a temporary actor-location marker as the anchor for
the nearby sleep package. The fallback takes ownership of the marker only. Cleanup clears the exact
bed's alias without deleting the bed. Existing companion plugins without sleep records omit the offer.

The receipt waits up to three minutes for the same active order to observe the actor fully asleep.
It verifies the actor, package and target still belong to the order. Exact sleep also matches the
selected bed handle and form ID to the occupied bed. Fallback requires a resolved occupied bed.
Explicit player cancel, supersession, disconnect and load changes use the companion lifecycle.
Starting another voice turn leaves an already assigned sleep order running.
A Director instruction offers sleep for that one eligible listener only, and only while
`action_receipts` and `sleep_orders` are the same live handshake generation. Both flags are
removed before the request is written if the generation changed. The receipt and the bed
execution are the same `dialogue.action` path as a direct line. A multi-actor scene offers the same receipt-bearing `go_to_sleep` for each eligible actor when `director_scene_sleep`, `sleep_orders` and `action_receipts` are the same live handshake generation, that actor's roster can send `companion_orders` with those sleep flags, and the actor can be sent to bed. A missing `director_scene_sleep` leaves the scene's other offers in place and does not put Sleep on that roster. The scene rechecks that frozen generation on ordinary sleep, receipts and `directorSceneSleepGeneration()`, and queues with `queueIfIdle`, so another actor's waiting order stays queued. The queued command keeps that exact scene ticket and the socket epoch and capability generation captured with it. `apply` and `start` read the live socket, ordinary sleep, receipt and scene-sleep generations, then ask whether that ticket is still remembered. Those locks are not held together, and the companion-order mutex is not held for that read. A missing ticket, a different socket epoch, or a stored generation that is no longer the live value of all three capabilities refuses that command with `cancelled` / `superseded` before any alias or quest change. `DirectorSceneRequest::abort`, `cancel`, and a new `arm` remove the ticket. A scene that finishes normally leaves it, so the sleep can still be applied. The refusal does not cancel another actor or a direct, Rechat, or other companion order. SleepOrder still chooses the bed.

The exact-ticket check matches the scene, chain, line, action, actor, and load. The scene gate applies only to scene Sleep orders.

A Rechat continuation offers sleep for the pinned responder only. The request sends integer
`sleep_orders` and `action_receipts` when both are the same live generation, that actor can be
sent to bed, and that actor would pass the same distance, slot and quest checks as a direct offer.
It does not send `companion_orders`, so Follow, Wait, Sit, Release and targeted follow stay on the
direct line. The offer stores that responder, chain, load, exact parent request and the cancellation
fence from the moment it was stored. Taking the order uses that fence, so a newer line cannot lend
the action its own ticket. The offer does not replace a direct offer or a queued direct order.
Each parent of the chain keeps its own offer until that parent's action is taken, it times out, or
the offer is invalidated. A later continuation does not remove an earlier parent's offer. A normal
end does not either. The last turn, an answer with no next speaker, and a rejected later
continuation leave earlier delivered offers until they are taken or expire, because the spoken lines
and the sleep action are acquired separately. A rejected or unsent continuation withdraws only that
latest parent. Reset, a new root, new input, push-to-talk, a fence change, player cancellation,
disconnect, a changed load, and an unsafe break drop the remaining offers on the chain. A new
line does that by resetting the exchange. An order already taken under an older fence is refused
when that fence has moved. An unsafe break
is unproven or interrupted speech, a changed turn, a missing speaker, no hearers, a departed group
member, sneaking, or a spoken receipt that was withdrawn or rejected. At most
1000 of these offers wait at once. That is the upper bound accepted for `RechatMaxTurns` and for
the server's `rechat_max_turns`. A setting of 0 still allows unlimited turns, and sleep offers stop
at this bound. A timed-out offer is removed when another one is stored, so it does not keep the
bound full. When 1000 are already waiting, the new continuation is not offered sleep and the earlier
offers stay. Before the body is written, both integers are removed
if the generation changed, the stored fence is no longer current, or the offer is no longer that
parent. Only that parent is withdrawn. A direct order that is queued while a Rechat sleep is
already waiting replaces it and reports that sleep as `cancelled` / `superseded`. A `go_to_sleep`
result whose verb is missing or not `sleep` does not use up the matching offer. Any action other
than `go_to_sleep` keeps its ordinary handling. A companion order in that result is refused as
`binding_mismatch`, and both the direct offer and the Rechat sleep offer stay stored. The server echoes
`result.rechat_parent_request_id` with the existing owner, character, chain and session on one
receipt-bearing `go_to_sleep` result. The parent and actor are checked before the order is taken.
Bed search, proof and cleanup stay on the companion sleep path. Turn budget, speaker selection and
speech proof are unchanged. An older server ignores the two fields. Group text, group voice,
instruction, welcome, cheatmode and a responder who is not the pinned one do not use this offer.

## Paired protocol

This client needs a chim server that understands `companion_orders` and returns
`companion_order` (chim `managers/ActionsManager/README.md`).

- New client, older server: the flag is ignored and no reply carries an order.
- Older client, new server: no request carries the flag, so the actions are never offered.
