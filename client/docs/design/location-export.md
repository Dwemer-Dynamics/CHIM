# Location export (Utilities window)

Status: implemented 2026-11-09 (`features/locations/LocationExport`, `ui/UtilitiesView`). Not built or tested in game yet.
Server side: `POST /api/v1/locations/batch` and `POST /api/v1/locations/upsert` in chim
(`managers/LocationManager/README.md`).

## Why

NPCs need to know where they are and where other places are: the location, its parents (the dungeon inside a hold),
its hold and a position on the world map. The previous CHIM plugin sent locations with `sendLocationFast` and placed
them with `getLocationCenterMarker` (Plugin/Papyrus.cpp), keyed by load-order FormIDs. The new catalog on the server
is built only from this export; nothing is imported from the old table.

## What the export does

1. The **Send locations** button in the Utilities window lists every loaded `BGSLocation` with a full name on the
   game thread. Unnamed locations are never sent (the server refuses them too): a child of one gets the nearest
   named ancestor as `parent_rid` instead, so the hierarchy skips over it.
2. Batches of 100 records are built on the game thread and posted to `/api/v1/locations/batch`; the next batch is
   built only after the server answered, as in the voice export. Each batch carries a random `export_id`, a
   `sequence` and `final` on the last one.
3. A record holds what the game knows, with `rid` references so the server can store them by plugin and local
   FormID (independent of the load order):

   ```json
   {"rid": "...", "name": "Bleak Falls Barrow", "editor_id": "BleakFallsBarrowLocation",
    "parent_rid": "...", "keywords": ["LocTypeDungeon", "LocTypeDraugrCrypt"], "cleared": false,
    "markers": [{"type": "map_marker", "rid": "...", "cell_rid": "...", "interior": false,
                 "worldspace": {"rid": "0000003C", "editor_id": "Tamriel", "name": "Skyrim", "uses_parent_map": false},
                 "position": [x, y, z], "disabled": false}]}
   ```

   Markers come from the location's special references (`BGSLocationRefType` 0x1BDF1 location center, 0x130FC
   inside entrance, 0x130F9 boss treasure, 0x130FB outside entrance, 0x10F63C map marker) plus the world and horse
   markers, and up to 4 `outside_door` markers: the persistent load doors in a worldspace whose other side is an
   interior cell of this location (every load door is persistent, so the worldspaces' persistent cells hold them all).
   A reference that is not in memory is sent by `rid` only. `cell_rid` and `interior` come from the reference's
   parent cell, or from the cell the save keeps for it when that cell is not loaded (its interior, or its worldspace's
   persistent cell); the server places a location by an outdoor marker only when `interior` is `false`, so an
   unloaded house door still counts. Worldspaces say whether they use their
   parent's map (the walled cities in Tamriel), so the server can compare positions across them.
4. The server works out parents, the hold, tags and the map position, and answers with stored and refused counts.
   The window shows them; Stop ends the export after the batch on its way. A notification gives the summary.

## Automatic sync

Status: implemented 2026-12-01. Not tested in game yet. Server side: `GET /api/v1/locations/sync-status` in chim.

1. Each load or new game sends the plugin manifest from SaveState's ready handler. Once the server accepted that
   manifest (200), `LocationExport::onManifestAccepted` asks `GET /api/v1/locations/sync-status`, at most once per
   `LoadEpoch`, tied to that epoch so a newer load withdraws it.
2. When the answer says `needs_sync: true` (`reason` `empty`, `never_exported` or `load_order_changed`) and no export
   is running, the same export as the button starts. The Utilities window, when open, shows its progress; it is not
   opened. The usual summary notification ends it.
3. Any other answer (not 200, unreachable, malformed) is logged once as `location_sync_status_unknown`; nothing is
   retried in that load.
4. A load or new game stops an automatic export after the batch on its way, without a notification, so the server
   never gets `final: true` for it and the next load asks again. A manual export is not stopped by a load.
5. `[Utilities] AutoSyncLocations=0` in `chim.ini` turns the check off; **Send locations** works either way.

`final: true` goes only on the batch that empties the queue. Stop clears the queue, so no later batch is sent; a stop
that arrives while the last batch is already on its way still lets that batch (with `final: true`) complete the export.
After any batch the server did not store (a non-200 answer), no later batch claims `final`, so an incomplete export is
never recorded as complete and the next load asks again.

## First entry

The first time the player enters a named location in a game session (process), `ContextEvents` sends that one location to
`/api/v1/locations/upsert` before the location event that names it. `ApiClient` keeps the order, so the server can
give the event its stable location ID even for locations added by a mod after the last full export. The upsert also
carries the cleared flag for the current playthrough.

## Custom locations (named places)

Status: implemented 2026-11-20 (`features/locations/NamedPlaces`, the Custom location card of `ui/UtilitiesView`);
types and description added 2026-12-01.
Not tested in game yet. Server side: `POST /api/v1/locations/place` (`managers/LocationManager/README.md`).

1. The Utilities window has a **Custom location** card: a name (up to 80 characters), a size (512, 1024, 2048 or
   4096 game units), **Type** chips (Home, Camp, Town, City, Inn, Shop, Farm, Landmark), an optional description (up to 1000
   characters) and **Keep for every playthrough**. Unticked, the place belongs to the current playthrough
   (`kind: "player"`); ticked, every playthrough sees it (`kind: "curated"`).
2. The DLL reads the player's position on the game thread (`ActorPosition::mapPosition`) and sends it with the
   worldspace, in the shape a location marker uses, and the current named location as `location_rid` (sent first
   with the first-entry upsert, so the server knows the parent). Indoors nothing is sent and the card says so.
3. Opening the window sends `look`, so the card shows the custom location the player stands in, its types, the game
   location and hold the server hung it from, and whether Background Life can send NPCs there (typed Home, Town or
   City and under a game location). Standing in a place fills the fields with its values; **Save changes** sends
   `update` with the name, types and description typed above, and **Remove** removes it. One request is on its way at a time; a request made before a load is withdrawn.
4. The DLL decides nothing about places: the server keeps them, checks names and caps, and answers which place
   holds the position.

Every `dialogue.request` made outdoors also carries `location.position = {"worldspace_rid", "x", "y", "z"}`, so
the server can tell the NPC "At <place>", "Near <location>" and so on. An older server ignores the key; an older
server without the place route answers `404`, and the card says the server must be updated. A server older than
the Custom Locations change ignores `tags` and `description` on `create` and refuses `update`.

## Not done yet

Interior custom locations: a place needs a map position, which an interior does not have.
