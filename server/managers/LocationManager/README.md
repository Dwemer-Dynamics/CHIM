# LocationManager

The location catalog: every `BGSLocation` the DLL exports, stored by plugin and
local FormID so it survives load-order changes, with its markers, its parent
and hold, and its position on a global map.

## What is stored

| Table | Holds |
|---|---|
| `core_location` | One row per location. `kind` is `game` (a `BGSLocation`, unique by `plugin` + `baseid`), `curated` or `player` (places named in the game, with no FormID of their own; see "Named places"). |
| `core_location_marker` | The markers of each location as the game reported them: plugin + baseid of the reference, cell, interior flag, worldspace, position, disabled. |
| `core_worldspace` | Each worldspace by plugin + baseid, its parent and the map worldspace whose coordinates it uses. |
| `core_location_state` | Whether a location is cleared, per playthrough. Last observation wins. |
| `core_location_custom` | What the Locations page writes over a location: a shown name, a description, type tags and hidden from prompts. A custom location keeps its description here. No export touches it. |
| `core_location_catalog_state` | One row: when the last complete export finished and the plugins loaded then (see "Keeping the catalog in sync"). |

The server computes, after every batch and over the whole catalog:

- `parent_location_id` from the parent FormID the game reported (a parent may
  arrive after its child);
- `hold_location_id`: the first location, itself included, with the
  `LocTypeHold` keyword;
- `map_worldspace_id`, `map_x`, `map_y` and `position_source`, with the rule in
  `LocationPositionResolver`: an enabled map marker, else the world marker, then
  the horse marker, in a worldspace with a map; else the location center or
  outside entrance outdoors; else an outside door (a house or shop stands at
  its door); else the nearest ancestor's position (`parent`, up
  to 16 links); else none. Never `(0, 0)`;
- `tags` from the `LocType*` keywords (`LocationTags`).

Walled-city worldspaces share Tamriel's coordinates: the DLL says so with
`uses_parent_map`, and the five vanilla ones are known to the server anyway.

## DLL contract

Send the load order first (`../ReferenceResolver/README.md`): every rid
is decoded with it.

### Location record

```json
{
  "rid": "000C342D",
  "name": "Hall of the Vigilant",
  "editor_id": "HallOfTheVigilantLocation",
  "parent_rid": "00016772",
  "keywords": ["LocTypeDwelling"],
  "cleared": false,
  "markers": [
    {
      "type": "map_marker",
      "rid": "000C342A",
      "cell_rid": "00009C1E",
      "interior": false,
      "worldspace": {"rid": "0000003C", "editor_id": "Tamriel", "name": "Skyrim", "parent_rid": null, "uses_parent_map": false},
      "position": [20037.6, 67241.6, 9800.0],
      "disabled": false,
      "map_icon": 8
    },
    {
      "type": "location_center",
      "rid": "0010F7BD",
      "cell_rid": "000C3430",
      "interior": true,
      "position": [1024.0, -512.0, 64.0]
    }
  ]
}
```

| Field | Required | Notes |
|---|---|---|
| `rid` | yes | Runtime FormID of the `BGSLocation`, hex text. |
| `name` | yes | Full name, at most 255 characters. A record without a name is refused (`invalid_record`): the DLL does not send unnamed locations and points their children at the nearest named ancestor. |
| `editor_id` | no | When the game keeps it. |
| `parent_rid` | no | `parentLoc`. |
| `keywords` | no | Keyword editor IDs, at most 64. |
| `cleared` | no | `IsCleared()`. Stored for the playthrough named in the request, if it is the active one. |
| `markers` | no | At most 32. `type` is `location_center`, `inside_entrance`, `boss_treasure`, `outside_entrance`, `map_marker` (the five `BGSLocationRefType` special refs), `world_marker` (`worldLocMarker`), `horse_marker` (`horseLocMarker`) or `outside_door`: a load door outside, in a worldspace, that leads into an interior of this location (at most 4 per location). A location with no other outdoor marker takes its first enabled `outside_door` as its own position (`position_source` `outside_door`), so a house or shop stands at its door instead of at its town. Only markers with `interior` `false` count as outdoors for the center, outside entrance and outside door rules; the DLL reads `interior` from the cell the save keeps for a reference whose cell is not loaded. `rid` is the reference. `worldspace` is null or absent in an interior. `position` is `[x, y, z]` in the worldspace or cell. `map_icon` (optional, a map marker's `ExtraMapMarker` icon type, 0–65) is the icon the game shows on its map; the Locations page draws it next to the location. |

A record is the whole truth about its location: it replaces the stored name,
keywords and markers. Send no computed coordinates, flags or tags. A marker
whose rid is a runtime (`FF`) form, or whose plugin is not loaded, is skipped
(`skipped_markers`).

### Endpoints

`POST /api/v1/locations/batch`, from the Utilities window export:

```json
{"type": "locations.batch", "playthrough_id": "<uuid>", "export_id": "<uuid>", "sequence": 3, "final": false, "locations": [ ... ]}
```

At most 200 records per call. `export_id` and `sequence` are logged only.
`final: true` marks the last batch of a complete export: the server records it
(see "Keeping the catalog in sync"); a stopped export never sends it. Send the
next batch after the answer.

`POST /api/v1/locations/upsert`, the first time in a game session that the
player enters a location, before its `location` context event:

```json
{"type": "locations.upsert", "playthrough_id": "<uuid>", "location": { ... }}
```

Both answer `200`:

```json
{"type": "locations.stored", "inserted": 2, "updated": 0, "unchanged": 0,
 "refused": [{"rid": "FF000123", "reason": "runtime_form"}], "skipped_markers": 1, "recomputed": 2}
```

`reason` is `invalid_record` (with `error`), `runtime_form` or
`unknown_plugin_prefix`. A refused record does not stop the others. A body
that is not the expected type, too large (2 MB) or holds more than 200
records answers `400`; a server failure `503`.

## Custom locations (named places)

The Locations page calls these **Custom Locations**: *Custom (shared)* is
kind `curated`, *Custom (this playthrough)* is kind `player`. They are created
in the game (the Utilities window, below) or on the page (see "Location editor
API"). The player can name the spot they stand on. A named place is a row of
`core_location` with a centre (`map_worldspace_id`, `map_x`, `map_y`,
`position_source` `manual`), a `radius` in game units and `source`
`utilities`:

- `player`: belongs to one playthrough (`playthrough_id`). Only that
  playthrough sees, renames or removes it. It belongs to the playthrough, not
  to a save: loading an older save keeps it, and it is back whenever its
  playthrough is the active one.
- `curated`: `playthrough_id` is null; every playthrough sees it.

Its parent is the game location the player was in, when the catalog knows it,
and its hold is the parent's. Places exist outdoors only: an interior has no
map position. A game location is never changed through this request, and a
worldspace the catalog already has is used as it is; one it does not have yet
is inserted with its map, so a place can be named before the first export.

Changes take one advisory lock (`pg_advisory_xact_lock(27, 1)`) for their
transaction, so two requests cannot both pass the count and name checks. A
player place's name must not repeat the curated places or its own
playthrough's places. A curated place is seen by every playthrough, so its
name must not repeat any place of any playthrough.

`POST /api/v1/locations/place`, from the Utilities window:

```json
{"type": "locations.place", "action": "create", "playthrough_id": "<uuid>",
 "kind": "player", "name": "Hunter's Camp", "radius": 1024,
 "position": {"x": 17412.5, "y": -11381.7, "z": 0.0,
   "worldspace": {"rid": "0000003C", "editor_id": "Tamriel", "name": "Skyrim", "parent_rid": null, "uses_parent_map": false}},
 "location_rid": "00018A56"}
```

| Field | Required | Notes |
|---|---|---|
| `action` | yes | `look` (which place is here), `create`, `rename`, `update` or `remove`. |
| `playthrough_id` | yes | Lowercase UUID; must be the active playthrough (`409 inactive_playthrough`). |
| `position` | yes | The player's `x`, `y` (and `z`, unused) with the `worldspace` they stand in, in the shape a marker reports it. |
| `kind` | create | `player` or `curated`. |
| `name` | create, rename | 1 to 80 characters once runs of spaces are joined; no control characters or line breaks. Unique, ignoring case, among the places the playthrough sees. |
| `radius` | create; no (update) | 256 to 8192 game units. |
| `location_id` | rename, update, remove | A place the playthrough sees. |
| `tags` | no (create, update) | Types, as on the Locations page: at most 12, each one of `LocationTags::CUSTOM_TAGS` or a tag the game's keywords give (`409 unknown_tag`). |
| `description` | no (create, update) | Up to 1000 characters; line breaks kept; null or empty clears it on `update`. |
| `location_rid` | no | The `BGSLocation` the player is in; becomes the parent when it is in the catalog. |

Answer `200`:

```json
{"type": "locations.place.result", "outcome": "created",
 "here": {"location_id": 4211, "name": "Hunter's Camp", "kind": "player", "radius": 1024.0,
   "tags": ["Camp", "Home"], "description": "…", "parent": "Riverwood", "hold": "Whiterun Hold", "bgl_place": true},
 "count": 3, "limit": 100}
```

`update` changes any of `name`, `tags` and `description` (at least one) of the
place with `location_id`. A place created in the wilds, where the game names no
location or only the hold, hangs from the nearest game location (or that
location's hold), as on the Locations page.

`outcome` is `found`, `none`, `created`, `renamed`, `updated` or `removed`. `here` is the
named place whose radius holds the position after the action (the nearest
centre when several do), or null; `parent` and `hold` are names, and
`bgl_place` says whether Background Life can send NPCs there (typed City, Town
or Home and hanging from a game location). `count` and `limit` are the playthrough's own
places and how many it may have (100; curated places are capped at 500).

Errors change nothing: `400` for a malformed request, `404
{"error": "unknown_place"}` for an ID that is not a place this playthrough may
change, `409` with `inactive_playthrough`, `place_limit`, `name_taken` or
`no_map_position` (the worldspace's plugin is not in the manifest), `503` for a
server failure.

## Location editor API

`LocationEditor` serves the configuration UI from
`api/v1/editing/locations.php`, a self-contained leaf: `api/index.php`
matches `/edit/locations` and `/edit/locations/…` before any plugin hook
and before the generic edit route, includes the leaf and calls
`handleLocationEdit($method, $key)` with the decoded path segments after
`/edit/locations`. No `api.request` or `api.response` filter sees these
requests. The page is Configuration → World & Behavior → Locations
(`/ui/configuration?tab=locations`): one list of game and custom locations,
with the tabs **All Locations** and **Custom Locations** and a **Source: All |
Game | Custom (shared) | Custom (this playthrough)** filter. It needs only the
shared `sendJsonResponse()` and answers every outcome itself, never through
`editing/index.php`. Checks run in this order, all before any database work:
for any method but `GET`, `LocalAccess` (`403 forbidden`, even for a
malformed path; reads answer any browser, like the generic edit routes, so the
list also loads over a LAN address, a hostname or a proxy), the path (`404`
for more than one segment), the method (`405` with `Allow`), then for a change
`SameOriginRequest` with `X-Chim-Request: locations-edit` and
`Content-Type: application/json` (`403 invalid_origin`), then the query, ID
and the body read with a bound of 8 KB (`400`). Answers are
`Cache-Control: no-store`.

IDs and revisions are decimal text, so a browser never rounds them. A path ID
must be `1` to `9223372036854775807` with no sign, spaces or leading zeros.

| Route | Does |
|---|---|
| `GET /edit/locations?source=&q=&hold=&tag=&cleared=&limit=&offset=` | One page of the list. |
| `GET /edit/locations/{id}` | One location: `{"playthrough_id", "item"}`, or `404 unknown_location`. |
| `GET /edit/locations/npcs` | The NPCs with a tracked map position in the active playthrough (`core_bgl_position`), newest first, at most 100. |
| `POST /edit/locations` | Creates a custom location; `201` answers like `GET` of one. |
| `PATCH /edit/locations/{id}` | Changes a custom location, or a game location's overrides. |
| `DELETE /edit/locations/{id}` | Deletes a custom location: `{"deleted": "<id>"}`. |

### The list

`source` is `all` (default), `game`, `custom` (both custom kinds), `shared`
(curated) or `playthrough` (player places of the active playthrough); the
older `kind=game|named` is still read as `game` / `custom`. `q` (at most 80
characters) matches the shown name, the game's name or the editor ID, ignoring
case. `hold` is a location ID; `tag` one type tag; `cleared` is `cleared` or
`not_cleared` (never observed counts as not cleared) for the active
playthrough. `limit` 1 to 200 (default 50), `offset` 0 to 1000000. Ordered by
shown name, then ID. The active playthrough, the total, the page, the filter
choices and the sync state are read in one read-only snapshot (`REPEATABLE
READ, READ ONLY` on PostgreSQL, one transaction on SQLite).

```json
{"playthrough_id": "<uuid>|null", "total": 2, "items": [ … ],
 "holds": [{"location_id": "1", "name": "Whiterun Hold"}], "tags": ["City", "Town"],
 "custom_tags": ["Camp", "City", "…"], "sync": { …as locations/sync-status… },
 "limits": {"player": 100, "curated": 500}}
```

An item:

```json
{"location_id": "4", "kind": "game", "name": "Riverwood Village", "game_name": "Riverwood",
 "plugin": "skyrim.esm", "baseid": "00018A5A", "editor_id": "RiverwoodLocation", "radius": null,
 "tags": ["Town", "Farm"], "game_tags": ["Town"], "description": "…", "hidden": false, "overridden": true,
 "parent": {"location_id": "1", "name": "Whiterun Hold", "kind": "game"}, "hold": {"location_id": "1", "name": "Whiterun Hold"},
 "cleared": null, "position": {"map_worldspace_id": "1", "x": 18000.0, "y": -60000.0, "source": "map_marker"},
 "revision": "1796171300904589"}
```

`name`, `tags` and `hidden` are the shown values: the override over the
location's own. `game_name` and `game_tags` are the game's own (null for a
custom location). A custom location's `revision` is its row's `updated_at`
(null while no playthrough is active: it is then read only); a game
location's is its overrides' `updated_at`, or `"1"` before the first one.

### Custom locations

`POST` takes `playthrough_id` (the active one), `kind` (`player` or
`curated`), `name`, `radius` and `position`, and optionally `description`,
`tags` and `parent_location_id`:

```json
{"playthrough_id": "<uuid>", "kind": "player", "name": "Hunter's Camp", "radius": 1024,
 "position": {"source": "map", "x": 25000, "y": 15000},
 "description": "A smoky camp of hides by the stream.", "tags": ["Camp"], "parent_location_id": null}
```

`position` is `{"source": "map", "x", "y"}`, a point picked on the page's map
of Skyrim (Tamriel units, at most 400000 from the origin), or
`{"source": "npc", "character_id": "<id>"}`, that NPC's newest tracked map
position. Without `parent_location_id` the parent is the nearest game location
with a position of its own on the same map when it is within 12288 units and
not a hold, else that nearest location's hold; the hold follows the parent.
A chosen parent must be a game location. The same name, count and lock rules
as naming a place in the game apply.

`PATCH` on a custom location takes `playthrough_id` and `expected_revision`
and any of `name`, `radius`, `description`, `tags`, `parent_location_id` and
`kind: "curated"`, which shares a player place with every playthrough (its
name is then checked against every place and the curated cap applies; a
shared place never moves back). `DELETE` takes exactly `playthrough_id` and
`expected_revision`. Both run inside `Playthrough::withActivePlaythrough()`
for that playthrough, under the place lock, which covers the lookup, the
revision check, the name check and the write. The earlier body of this route
(`name` and `radius` only) is still a valid custom change.

A description is at most 1000 characters; line breaks are kept, other
control characters refused, and empty text means none. Tags are at most 12,
each a short word or phrase, and must be one of `LocationTags::CUSTOM_TAGS`
(Home, Camp, Town, City, Inn, Shop, Farm, Landmark) or a tag the game's
location keywords already give (`409 unknown_tag`). The pages offer only the
eight, plus any tag the location already has.

### Game location overrides

A game location's own row belongs to the export and is never changed here.
`PATCH` on it takes exactly `playthrough_id` (may be null),
`expected_revision`, `name` (null for the game's own), `description`, `tags`
(null for the game's own) and `hidden`, and writes them to
`core_location_custom`, which no export touches, so they survive every
re-export. A name or tag list equal to the game's own is stored as none. The
row is never deleted ("Use Game Values" writes it empty), so its revision only
grows.

Refusals change nothing: `400` malformed (or fields that do not fit the
location), `403 forbidden|invalid_origin`, `404 unknown_location` (unknown ID
or another playthrough's place alike), `409 inactive_playthrough`,
`stale_revision`, `name_taken` (which place has the name is never said),
`place_limit`, `no_map_position`, `unknown_parent`, `unknown_tag` or
`invalid_kind`.

A non-null revision is microseconds since 1970 (UTC). Every change writes the
later of now and the stored value plus one microsecond, under the place lock,
so it always moves forward, even when a rename returns to an old name.

### Where the overrides are read

`Location::allLocations()`, `findRow()` and `positionedInMap()` return the
shown name and tags, the description and `hidden`. So:

- the dialogue scene names the current game location by its shown name, says
  nothing of a hidden one, and adds a `<location_about>` line (prompt section
  `world.location_about`) with the description of the current location, or of
  the custom location the player stands at;
- the vicinity (`At`, `Near`, `In the surroundings of`, `In the wilds of`)
  uses shown names and never names a hidden location;
- Background Life uses shown names, never offers a hidden location as a
  destination, and treats custom locations typed **City**, **Town** or
  **Home** (`LocationTags::BGL_PLACE_TAGS`) that the playthrough sees and that
  hang from a game location as destinations and as valid `bgl.home` values.
  The game can only send an NPC to a game location, so such a trip goes to
  the game location the custom one hangs from and keeps the custom name in
  `args.place` (`args.custom_location_id` names it). The Background Life map
  page draws them (`places` in `GET /api/v1/bgl/journal`).

## Keeping the catalog in sync

A batch with `"final": true` (the last batch of a complete Send locations
export) records in `core_location_catalog_state` when it finished, its
`export_id`, the number of game locations and a fingerprint of the loaded
plugins: the SHA-256 of the sorted canonical names the latest manifest has
loaded. Only which plugins are loaded matters, not their order: rows are kept
by plugin and local FormID.

`GET /api/v1/locations/sync-status`, no query, answers:

```json
{"type": "locations.sync_status", "game_locations": 0, "last_full_export_at": null,
 "load_order_changed": false, "needs_sync": true, "reason": "empty"}
```

`reason` is `empty` (no game location), `never_exported` (some, from
first-entry upserts, but no export ever reached its final batch),
`load_order_changed` (the loaded plugins differ from those of the last
complete export) or null. The game asks after its manifest for the session was
accepted and runs the export on its own when `needs_sync` is true; the page
shows the same state above the list.

## Map icons

Each map marker's `map_icon` (its `ExtraMapMarker` type) picks the icon the
Locations page and both Background Life maps draw. The art is the game's own,
taken from the player's game and never shipped with CHIM:

- Once per session, after the load order is accepted, the DLL (`MapIconSync`)
  reads `interface/map.swf`, and SkyUI's `interface/skyui/mapmarkerart.swf` when
  the load order has it, through the game's archives and loose files.
- It posts `{"type": "locations.map_icons", "sig"}` to
  `POST /api/v1/locations/map-icons`, where `sig` is a 64-bit FNV-1a of the two
  files. When the server does not know that signature (`"known": false`), it
  posts again with `map_swf` and `marker_art` in base64.
- `MapIcons` converts each marker type's sprite (`DwemerMarker`, or SkyUI's
  `MapMarkerArt` frame `type + 1`) to an SVG of solid-colour paths and caches
  them in `cache/map-icons/icons.json`.
- `GET /api/v1/locations/map-icons` serves them to any browser that reaches the server. The DLL passes the same SVGs to the in-game map.
- Until the icons exist, and for a marker type the file lacks, pages draw CHIM's
  own glyph (`place-icons.js`).

## Where a position is

`LocationManager::vicinity()` turns an outdoor position into
`{location_id, name, kind, relation, distance, hold}` (`VicinityFinder`), from
the locations of the same map that have a position of their own and that the
playthrough sees. First match wins:

1. inside the radius of a named place: `at` (the nearest centre among them);
2. else nothing, when the game already names a location there. A reported
   location that is itself a hold (its `hold_location_id` is its own ID)
   does not count: in open country the game is expected to report the hold,
   which says nothing about what is close. A reported location the catalog
   does not know yet still counts. (How wilderness reports its location is
   still to be confirmed in game.)
3. else the nearest location: `near` within `location.near_radius` (4096),
   `around` within `location.around_radius` (12288), further `wilds` with
   that location's hold, and nothing when it has no hold.

A `dialogue.request` may carry the player's position, outdoors only, as
`location.position = {"worldspace_rid", "x", "y", "z"}`. The scene an NPC gets
then has one more line, written by the PromptManager from the vicinity: `At
<name>`, `Near <name>`, `In the surroundings of <name>` or `In the wilds of
<hold>`. The `location.vicinity` setting is on by default, so existing setups
get the line once the DLL sends positions; turning it off removes it. Background Life
matches game locations, and custom locations typed City, Town or Home (see
"Where the overrides are read").

## Uses

- `location` context events: `payload.location_rid` gives the event its
  `location_id`. An unknown location is kept as an unresolved reference (field
  `location`) and filled in once the location is stored.
- Dialogue requests: `location.location_rid` gives the context its
  `locationId` (the "same location" score) and, when the game sent no hold,
  the hold from the catalog.
- `LocationManager::describe()` returns a location's name, tags, parents,
  hold, position and cleared flag.
