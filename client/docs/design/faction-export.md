# Faction export (Send All Factions)

Status: implemented 2026-12-10 (`features/factions/FactionExport`, MCM Status page). Built, not tested in game yet.

## Why

`npc.add` reports only the factions of NPCs the game has registered. The server's Factions page should list every faction of
the load order, so the player can name, describe or hide them before meeting a member. The previous CHIM plugin did this from
its MCM (`sendAllfactions`, one log line per faction, no acknowledgement).

## How it runs

1. **Start.** The MCM's Status page has **Send All Factions**, or the automatic check below starts it.
2. **List.** On the game thread, every `TESFaction` in `TESDataHandler` that is not a run-time form is queued by FormID.
3. **Send.** Batches of 200 go to `POST /api/v1/factions/batch`, one at a time. Each record is
   `{rid, plugin, name, vendor?, editor_id?}`: the same rid, owning plugin, display name and vendor flag `npc.add` sends for a
   membership, so both write the same server row. The editor ID is included only when the game has one.
4. **Acknowledge.** The next batch is built only after the server's answer (`factions.stored` with inserted, updated,
   unchanged and refused counts) is back on the game thread.
   - A 503 or a lost connection sends the same batch once more.
   - A batch that still fails counts as refused, and the export then never sends `final`.
   - If the server cannot be reached, the export ends with a failure message.
5. **Close.** The last batch carries `"final": true`. The server then records the export together with the load-order
   fingerprint.
6. **Report.** The MCM option shows `sent / total` while it waits (up to 300 s of menu time), then a message box with the
   summary.
   - Leaving the page or the menu stops only the waiting.
   - A notification (`CHIM factions: …`) always reports the end.

## Automatic run

After the plugin manifest of a load is accepted, the plugin asks `GET /api/v1/factions/sync-status` once. It starts the
export when `needs_sync` is true:

- never fully exported, or
- the loaded plugins changed since the last complete export.

Other details:

- A load or new game stops an automatic export quietly after the batch on its way.
- A manual export keeps going.
- `[Utilities] AutoSyncFactions=0` in `chim.ini` turns the check off. The MCM option works either way.

## Server

The server side is described in chim `managers/FactionManager/README.md`, "Send All Factions". It never writes the user's
name, description or visibility.
