# Background Life (game side)

Background Life (BGL) lets chosen NPCs live their own day while the player is
elsewhere. The server decides and stores; the plugin keeps a copy of the
roster, watches the roster NPCs' AI packages and reads positions. The server API is
in `managers/BglManager/README.md` in the chim repository. This is phase 1: observing only.

## Roster

- `BglRoster` keeps the roster as a set of actor FormIDs. The set is replaced as
  a whole and read without a lock, because package events can come from any
  thread.
- The co-save record `BGLR` (version 1) holds the FormIDs. It is
  published as soon as the save loads, so the package watcher filters from the
  first frame, before the server answers. SKSE's `ResolveFormID` fixes the IDs
  after a load order change.
- When a session becomes ready (`SaveState` ready handler), and when the server
  socket reconnects, the plugin posts `bgl.roster` to `/api/v1/bgl/roster` with
  the copy as `{plugin, refid}` pairs (the plugin is empty for runtime `FF`
  actors, whose refid is the full rid).
- The request is queued after `save/loaded`. The server restores its NPC rows
  before it answers that call, so no fixed wait is needed (the old system
  waited about 15 seconds). A `409 restoring` is asked again after 3 seconds,
  at most 5 times in all. A newer load withdraws the request.
- The server's list wins: its actors are looked up in the current load order
  and replace the set. Actors whose plugin is not loaded are counted and
  skipped.

## Package watcher

`TESPackageEvent` fires constantly. `GameEvents` passes only the plain IDs to
`BglRoster::onPackageEvent`, which:

1. returns at once unless the actor is on the roster (one atomic load and one
   hash lookup); events of roster NPCs are logged as `bgl_package_event`;
2. ignores package ends, because the next package's start follows;
3. during a wait or sleep, only counts the change;
4. otherwise reports a new package, and a change (type 1) of the same package, at most
   once per 10 real seconds per NPC. A change is a package state change, not an arrival
   marker: in game (2026-11-30) Orianne's CHIM travel package changed once 6 minutes into
   a trip and once 3 seconds after another trip started. The server decides arrivals from
   the reported positions.
   The position is read on the game thread and posted to
   `/api/v1/bgl/positions` with `source = package`.

The layout of `TESPackageEvent` is defined in `skyrim/MissingEvents.h`. It
follows powerof3's CommonLibSSE and has not been checked in game yet.

## Waits and sleeps

Most package trouble in the old system came from waits. When a wait or sleep
starts, package reports stop and only the log keeps them. When it ends, the log
says how many changes happened (`bgl_time_skip_ended`), the debounce starts
over, and every roster NPC is read once and posted with `source = request`.

## Positions

`ActorPosition::read` returns the raw sample the server expects:

- `rid`, `gamets`, `loaded`, `interior`;
- `worldspace_rid` (null indoors), `cell_rid`, `location_rid`;
- `x`, `y`, `z`;
- `package` with its `rid`, the `procedure` name (for example `Sandbox` or
  `Sleep`) and its `editor_id` (null unless a plugin such as po3 Tweaks keeps editor
  IDs in memory). A package built from a Creation Kit template reports `Package` as its
  own type; the procedure is then read from its procedure tree (its own, else its
  template's), each step named by its class without the `BGSProcedure` prefix (`Travel`,
  `Sandbox`, `Sleep`, `Eat`...). Most templates first travel to their place and then do
  the real activity, so the procedure is the last step that is not `Travel`; a tree of
  Travel only is `Travel`, and one that names no step is `Package`.

The cell is the live parent cell, or else the cell the save keeps for an
unloaded persistent actor. Nothing is resolved in the plugin; the server turns
the sample into a place.

## Game call `bgl.position.get`

The server's `bgl-track` worker calls this for NPCs whose newest position is
too old.

- **Params:** `{"actors": [...]}` with 1 to 20 entries, each `{plugin, refid}`
  or `{rid}`.
- **Answer:** `{"samples": [...], "missing": [index, ...]}`, where `missing`
  lists the actors not found in this game.
- **Errors:** a malformed list answers `bad_params`.

## Background Life page

`BackgroundLifeView` (`Data/PrismaUI/views/CHIM/background_life.*`) is the
in-game page. The CHIM menu opens it; **Open on server** closes it
and opens the server's own page in the Server browser. It has three tabs:

- **Roster**: each NPC with its modes (schedule, control, relation), its state
  (Travelling, Kept by Background Life or Own routine, with what it is doing),
  where and when it was last seen, where the game says it is now, and its last
  run. **Enrol** adds the NPC under the crosshair when the page opened, and
  **Remove** (confirmed in the row) takes one off; both write `enabled` through
  `POST /api/v1/bgl/npc-rules`, then ask for the roster again
  (`BglRoster::synchronize`) so the package watcher follows. **Run now** queues a
  run of that NPC through `POST /api/v1/bgl/game-run`; the row shows the outcome
  (Queued, Already queued, or why not: off the roster, model requests turned off,
  this hour's budget used up) and the roster is read again, so the button reads
  Queued while the run waits. **History** opens the NPC's History tab.
- **Map** (`bgl_map.js`): a Canvas 2D view of Skyrim. CHIM ships no map
  image; every picture on it comes from the player's own game. Its frame is a
  1950 x 1625 grid over Tamriel x from -225242 to 217068 left to right and y
  from 204675 to -164195 top to bottom, the projection of the server's web map.
  One pin per NPC, filled with its state colour and
  ringed in gold; pins within 12 screen pixels share one, split by state. The
  wheel zooms around the cursor (from the fitted map to 8x), dragging pans and
  the view never leaves the map; **Fit** shows it all. On the focused map the
  arrow keys pan, + and - zoom, Home fits, Tab and Shift+Tab move through the
  pins, Enter opens the NPC's roster row and H its History; a click opens the row
  (a shared pin zooms in first). Hovering or focusing a pin shows a card with the
  name, place, indoors, what the NPC is doing and when it was last seen, and a
  **History** button for each NPC on the pin. The list beside the
  map names every NPC; one on another worldspace or without a position is
  listed as "Not drawn: <worldspace>".
  The map also shows the places of the load order the player has discovered
  (`BglPlaces`, below); NPCs are drawn wherever they are, discovered or not:
  capitals always, towns and settlements from 1.4 times the fitted zoom, other
  map markers from 2.5 times and their names from 3.2 times. Labels are placed
  right of their pin, else left, above or below, and left out when none fits.
  Clicking a town, or zooming in past 8x over it, opens its **local map**: each
  building at its door with its name, a dashed outline of the ground they cover,
  a compass and a 1,000-unit scale bar, and the
  NPCs at their building (an indoor NPC at the building whose door is within
  600 units), fanned out when several share one. The breadcrumb "Skyrim ›
  Whiterun", Backspace or Escape return to the world. In a town Tab moves
  through the buildings (west to east) and then the NPCs; on the world map it
  moves through the NPC pins and then the towns. Enter opens a town, moves from
  a building to its NPCs, or opens an NPC's roster row.
  The ground is hill-shaded tiles built from the player's own terrain textures
  (`BglTerrain`, below) over a plain dark ground, which shows wherever a tile is
  missing or not built yet; "Building terrain from your game…" shows over the
  map's bottom-right corner while tiles are being built. The zoom picks the level:
  32 for the whole map, then 16, 8 and 4 close in; a coarser tile stands in
  while a finer one loads, and at most 160 tiles stay loaded. A town's local map
  shows level 4 at half strength under the diagram, with the ground the
  buildings cover faded, which hides the flat dark patch the game keeps under a
  walled city. When the player has opened the game's own local map in that town
  (`BglLocalMap`, below), that image lies over the terrain instead, placed by
  its saved world corners, with "From your last visit · <game date>" over the
  map's bottom-right corner ("· may be out of date" after 30 game days). A
  missing or unreadable image falls back to the terrain silently.
- **History**: one roster NPC at a time, chosen in the NPC list, from a roster
  row or from a map pin. Entries come newest first, each with its kind (Thought,
  Diary, Letter, Deal, Move, Conversation, Inception), its in-game date and time,
  its text, a letter's title and the server's short note ("To the player ·
  stored", "Reason: ..."). **Load more** reads the next 20, up to the newest 200
  the server lets a page reach; **Open on server** opens the server's History.
  Every text is set as plain text.

The page never calls the server. Native code reads the roster with
`POST /api/v1/bgl/game-roster` (`{"type": "bgl.game.roster", "playthrough_id",
"session_id"}`), which the server answers only for the load it follows. On the
game thread it then finds each NPC's actor from its `{plugin, refid}` and reads
where it is: outdoors its own worldspace and x/y; indoors the outside end of a
door out of its cell, else the map marker of its location (or a parent location).
Unloaded persistent actors keep the cell and position the save holds. An NPC the
game can't place keeps the server's newest map position. Tamriel and the
worldspaces that share its coordinates (see `BglPlaces`) are drawn; any other
worldspace, such as Blackreach or Sovngarde, is named instead. Every answer is fenced by the load session, the
opening and the request number, and closing the page releases its focus.

Run now posts `{"type": "bgl.game.run", "playthrough_id", "session_id",
"character_id"}` to `/api/v1/bgl/game-run`, only for an NPC of the last roster
read. The answer's `outcome` (`queued`, `already_pending`, `not_on_roster`,
`model_requests_off`, `budget`, `no_game_time`) becomes a fixed message; a
`409` means the server follows another game. History posts
`{"type": "bgl.game.journal", "playthrough_id", "session_id", "character_id",
"limit": 20, "offset"}` to `/api/v1/bgl/game-journal`. Native code keeps only
the known entry kinds and copies each entry's fields into a fixed shape with
length limits; the page also skips an entry it already shows. Run now and
History each carry their own receipt, which starts again with each opening.

### Places (`BglPlaces`)

The first opening of the page in a process walks the persistent references of
every worldspace below Tamriel on the game thread. A worldspace shares Tamriel's
coordinates when it uses Tamriel's map data or has a load door that lands in
Tamriel within 8192 units of itself (Riften and Markarth have no map flag; their
gates find them). From the shared worldspaces it keeps the named map markers
(name, marker type, x/y) and the exterior load doors whose other side is an
interior cell with a named location (the building, named after the location).
Towns are the capital (city and hold capitol icons), town and settlement
markers. A capital whose marker is in its own worldspace takes every door of
that worldspace; any other door joins the nearest town in reach (6000 units for
a capital, 4500 for a town; Tamriel doors only join towns in Tamriel). Doors of
one name within 3072 units are one building. The walk keeps at most 64
worldspaces, 2000 markers, 8000 doors, 200 towns and 120 buildings a town.
Load doors that are not persistent are only in memory with their cell: the walk
adds those of the cells loaded at that moment, and the cell attach event adds
the rest as their cells load (`bgl_places_loaded_door`). The page gets the places
through `chimBglSetPlaces` with each opening's first state.
Every marker and town carries `discovered`: the marker's map data flag that lets
the world map fast travel there (a marker only heard of, greyed on the world
map, is not discovered). It is read again for each opening, so places
discovered since the last opening appear when the page is reopened; the page
draws only discovered places, and a town that is not hides its pin and its
local map.

### Terrain (`BglTerrain`)

CHIM ships no terrain images. Each tile is built in game, on demand, from the
terrain LOD textures of the player's own game:
`textures/terrain/tamriel/tamriel.<level>.<x>.<y>.dds` and its `_n.dds` normal
map, for levels 4, 8, 16 and 32. A tile covers level x level cells (4096 units
each) and is named after its south-west cell, a multiple of the level; Tamriel's
cover cells -96 to 95. The vanilla tiles are 256 pixels.

- The page sends `{"action": "terrain", "level", "x0", "y0", "x1", "y1"}` for at
  most 64 tiles of one level. Native code checks the range and answers known
  tiles at once through `chimBglSetTerrain` (`{"opening", "tiles": [[level, x,
  y, src]], "missing": [[level, x, y]], "retry": [[level, x, y]]}`), and the
  others as they are built, only while the page is open.
- On the game thread only the two textures are read, through
  `RE::BSResourceNiBinaryStream`, so archives and loose files of texture mods
  both count: about 2 MB of textures per task (always at least one tile), and
  only while the page is open. Closing the page cancels the reads still
  waiting (`BglTerrain::cancel`); a reopened page asks again.
- The worker thread signs the bytes (FNV-1a with a builder version). A tile
  whose JPEG already exists is answered from it, and its file is touched.
- One worker thread decodes the textures with DirectXTex (any DDS format,
  BC1 to BC7 or uncompressed), shades the colour with the normal map (light from
  the north-west), and writes a JPEG through WIC to
  `Data/PrismaUI/views/CHIM/cache/terrain/<level>.<x>.<y>.<signature>.jpg`,
  removing older builds of the same tile. The page loads it as
  `cache/terrain/...`. A changed texture has another signature, so its tile is
  built again. A failed write removes its partial file. The newest requests
  are built first; past 256 waiting tiles the oldest are dropped and sent to the
  page as `retry`, so it asks again while they are in view.
- The cache keeps at most 1,200 tiles and 32 MB. When the worker's queue
  empties, the least recently used tiles (oldest file time) go first, and
  evicted tiles are built again when next asked for.

### The game's local map (`BglLocalMap`)

Skyrim keeps no image of a local map: it draws one when the player opens the
local map, top-down and orthographic, into a render target that the map menu
shows through Scaleform as `img://Local_Map`. CHIM never asks the engine to draw
one. It saves the image the player's own map opening drew, once per visit:

- **When.** Only while Background Life is in use in the loaded game: its roster
  has NPCs, or its page was opened since the load. The map menu opens (menu
  open/close event) while the player is in an exterior of a discovered town with
  buildings (`BglPlaces::townAt`: the walled city of the worldspace, else the
  nearest town marker in reach), not in combat, and the town has no capture of
  this playthrough younger than 3 game days. The map hook never walks the
  places: until the page has read them once in this process, nothing is
  captured (`places_not_read`). Each frame while the
  menu stays open, a game-thread task reads the local map camera
  (`MapMenu` → `LocalMapMenu::localCullingProcess` → `LocalMapCamera` and its
  `NiCamera`: position, ortho frustum, north rotation). The engine moves that
  camera when it draws the local map, so a change followed by 350 ms of
  stillness means a finished image. Nothing is read while a loading screen, the
  main menu, the console, the journal or a message box is open, past 120
  seconds, or once combat starts. A view zoomed closer than 6000 units, or panned more
  than three cells from the player, waits for the next camera change.
- **Which image.** The render target the menu's external texture names
  (`LocalMapMenu` runtime data at +0x00, `BSScaleformExternalTexture::renderTarget`),
  when it is `kLOCAL_MAP` (16) or `kLOCAL_MAP_SWAP` (17); otherwise
  `kLOCAL_MAP`. The log says which (`source=menu|default`).
- **Bounds.** Three world points around the camera are projected through the
  engine's own `NiCamera::WorldPtToScreenPt3` with the camera's `worldToCam`
  and viewport; the inverse gives the world position of the copied region's
  top-left, top-right and bottom-left corners, so a turned or offset view still
  lands under the right doors. The region is the camera's viewport in the target.
- **Readback.** The region is copied into a staging texture with
  `CopySubresourceRegion` and mapped on a later frame with
  `D3D11_MAP_FLAG_DO_NOT_WAIT`, so the game never waits for the GPU (at most 120
  frames, then dropped). The immediate context is not thread-safe and SKSE tasks
  can run on an engine job thread on 1.6.1170 (see `GameTask`), so it is used
  only when the device's multithread protection is on (inside its
  `ID3D11Multithread` lock) or when the task runs on the engine's main thread;
  otherwise the watch waits for a frame that does (`access=protected|main`).
- **Saving.** One worker thread converts the pixels to 8-bit colour (alpha is
  applied over the page's ground colour only when it varies), refuses a flat
  image (`encode_blank`), scales to at most 1024 pixels and writes a JPEG
  through WIC to
  `Data/PrismaUI/views/CHIM/cache/localmap/<playthrough>/<worldspace>/<town>.<time>.jpg`, with
  `<town>.json` beside it: the town, the file, the corners, the size, the game
  day and date, and the capture facts. Older images of the town are removed, and
  past 120 captures or 48 MB the oldest go. The page loads the image as
  `cache/localmap/...`. Captures are keyed by playthrough, worldspace and town:
  a save is sent only its own playthrough's captures (the newest per town name),
  so another character's fog of war never shows.
- **Page.** With the places, `chimBglSetLocalMaps` sends `{"opening",
  "localMaps": {"now": {"day", "date"}, "maps": [{"town", "src", "nw", "ne",
  "sw", "w", "h", "day", "date"}]}}`. The page refuses the whole message when any
  entry is malformed or its `src` is not a `cache/localmap/...jpg` path.
  `PAGE_VERSION` is 7.
- **Fog of war.** The image is what the menu displayed, so whatever the game
  hides on the player's local map is hidden in it too; only towns the player
  has discovered and stands in are saved. The log's alpha range shows whether
  the target carries fog in alpha. VR is skipped.

## Log lines

`bgl_places_walk` (worldspaces, shared worldspaces, references, markers,
persistent, loaded and unresolved doors, milliseconds), `bgl_places_payload`
(towns, buildings, markers, discovered markers, bytes; written when the payload
is built again) and `bgl_places_loaded_door`.

`bgl_terrain_cache` (the cache folder and its caps, once), `bgl_terrain_read`
(tiles and bytes read from the game and the average milliseconds, after each
batch), `bgl_terrain_read_cancelled` (reads dropped when the page closed),
`bgl_terrain_built` (tiles built, tiles found in the cache, average and longest
milliseconds, JPEG bytes, and the cache's files and bytes, when the worker's
queue empties), `bgl_terrain_evicted` (tiles and bytes removed by the cap),
`bgl_terrain_dropped` (tiles dropped from a full queue),
`bgl_terrain_tile` (debug, each tile), `bgl_terrain_tile_problem` (a texture
that could not be read, shaded or written) and `bgl_terrain_worker_failed`.

`bgl_localmap_index` (captures found, milliseconds; once), `bgl_localmap_watch`
(a map opening in a town without a fresh capture), `bgl_localmap_capture` (town,
worldspace folder, render target and its source, context access, format, size,
span in units, cell range, north up, copy, read and encode milliseconds, frames
waited, JPEG bytes, alpha range, cache files and bytes) and
`bgl_localmap_capture_skipped` (the reason, once per process per reason:
`places_not_read`, `no_playthrough`, `combat`, `thread`, `gpu_wait`, `no_camera`, `no_target`, `projection`,
`copy_<reason>`, `read_<reason>`, `worker_busy`, `vr`; `encode_<reason>` and
`write` each time). `bgl_localmap_fresh` and `bgl_localmap_bounds` are debug.

`bgl_roster_loaded`, `bgl_roster_synchronized`, `bgl_roster_applied`,
`bgl_roster_retry`, `bgl_roster_failed`, `bgl_position_read`,
`bgl_positions_refused`, `bgl_positions_failed`, `bgl_time_skip_started`,
`bgl_package_sink_alive` (first package event of any actor), `bgl_package_event`
(every event of a roster NPC),
`bgl_time_skip_ended` and `bgl_roster_applied` (with package event counters),
`bgl_package_debounced`. RPC reads also write `bgl_position_read source=rpc`.

## Not yet

- Roster changes made in the server UI reach the game on the next load or
  reconnection. A push message comes with phase 2.
- Package targets (`target_rid`) are not read yet.
