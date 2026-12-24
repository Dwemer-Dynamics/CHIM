# Inventory grab

Status: prototype (2026-12-12). Tested in game on SE/AE: the engine grab works (carrot, mead). First test
found two problems, fixed after it: the Tab menu stayed open, and a bow was refused (see below).

Inside the inventory, `[Inventory] GrabKey` takes one of the selected item out of the pack and puts it in
the player's hands with the vanilla grab. From then on nothing is CHIM's: the player carries, drops or
throws it like any object grabbed in the world. The point is to bring an item that lives in the pack into
the world, for example to show it to an NPC or to let one take it (`TakeHeldItem` already reads what the
player holds).

Code: `src/features/interact/InventoryGrab` (the feature) and `PlayerGrab::startGrabKey` in
`src/skyrim/PlayerGrab` (the engine call).

## Flow

1. **Key (input thread).** The sink in `GameEvents` matches a keyboard press of `GrabKey` and queues a game
   task. It does nothing else.
2. **Drop (game task).** Only while `InventoryMenu` is open, and never on VR. Reads the selected entry of
   the menu's item list. Refuses a quest item, and an item whose only copies are worn ("unequip it first").
   Drops **one** copy that is not worn, 70 units in front of the player and 100 units up, with
   `RemoveItem(kDropping)`, then closes the inventory with a hide message. An inventory opened from the Tab
   menu leaves that menu open, hidden and pausing the game (the cursor stays and the grab waits until Tab
   is pressed), so the Tab menu is closed too when it is open. The dropped reference is kept with the
   load epoch.
3. **Grab (player update).** The player update runs only while the game is not paused, which is also when
   physics runs. Each update checks: same load, reference still there and enabled, no inventory open, 3D
   loaded, then two more updates so the physics body is in the world. After 300 updates without 3D it
   gives up. Then it tries every third update for up to 1.5 seconds, because the engine can refuse an item
   that has just appeared (a single try 33 to 59 ms after the drop was refused in game on 2026-12-13):
   - If the player already holds something, the item stays on the ground with a notice.
   - Otherwise `PlayerGrab::startGrabKey` points the crosshair's grab pick (`grabPickRef`, the collision
     point and the item's rigid body, found on the root or a child node up to four levels down) at the item and calls the engine's
     `PlayerCharacter::StartGrabObject()`. It succeeds when `PlayerGrab::grabKeyRef()` then reports the item.
   - When the last try fails the item stays on the ground, the player is told, and the log line carries the
     number of tries, whether a physics body was found, the distance and whether a weapon was drawn.

A second press before the first item is grabbed replaces it; the first one stays on the ground.

## Settings

| INI key | Default | Meaning |
|---|---|---|
| `[Inventory] GrabKey` | 0 (off) | DirectInput code; 34 is G. Read at startup. |

It is not one of the MCM `Hotkey`s yet: it acts only inside the inventory, so it is left out of the key
conflict checks, and changing it needs a restart.

## Assumptions to check in game

- `StartGrabObject()` takes its object from `CrosshairPickData`: confirmed in the first test.
- A bow was refused (`engine_refused`) although it could be grabbed by hand afterwards. Its collision is
  probably on a child node, and only the root was searched; the body is now searched in the children too.
  To be checked again.
- The grab distance comes from where the item is when the grab starts. Dropping it in front of the player at
  chest height should give a normal hold; if it snaps or flies, the drop point needs tuning.
- Items without a Havok body cannot be grabbed; they stay on the ground (`engine_refused`).
- Skyrim 1.7.99: `grabKeyRef()` already reads the moved offset, but the pinned CommonLib's
  `StartGrabObject` relocation and `CrosshairPickData` layout are unverified there.

## Log lines

`inventory_grab_dropped`, `inventory_grab_started`, `inventory_grab_refused` (`quest_item`, `only_worn`),
`inventory_grab_failed` (`drop_failed`, `reference_gone`, `no_3d`, `already_holding`, `engine_refused`),
`inventory_grab_dropped_by_load`, `inventory_grab_replaced`, `inventory_grab_ignored` (`vr`,
`no_selection`, `no_task_interface`).

## Later

- VR: HIGGS's API has `GrabObject(ref, isLeft)` (slot 7 of revision 1, already declared in `PlayerGrab`), so
  the same key could put the item in a VR hand.
- A context event when the player holds an item near an NPC ("the player shows X"), if the existing held-item
  context is not enough.
- Make it an MCM key.
