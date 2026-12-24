# Background Life navmesh graph: real travel times

Status: built (slice 1). Server side: chim `managers/BglManager/README.md`, "Travel routes on the navmesh".

Background Life used to estimate a trip as the straight line between two places at 14,400 units per game hour. That
crosses mountains and lakes: Riverwood to Ivarstead is 4.0 h in a straight line and about 10 h on foot round the
Throat of the World. chim.dll now gives the server the navmesh graph of the player's load order, and the server finds
real walking routes on it. The engine still walks the NPC with CHIM.esp's Travel package; only the estimate, the
prompt's "~N h away", the map's route line and the courier delay change.

## What the graph is

Everything is read from the plugin files with skqe. The game's own copy of the navigation map
(`TES::navMeshInfoMap`, `RE::NavMeshInfoMap`) is not used: the engine builds it on first use, so it is still empty at
kDataLoaded (Game Lab run 20261216T221520901Z-f269da8e: `bgl_nav_graph_unavailable reason=no_navigation_map` on
1.6.1170), and its layout differs on VR.

- **Nodes**: every navmesh of the navigation map (`NAVI.NVMI`). Each plugin's NAVI record lists only the navmeshes it
  adds or changes (Skyrim.esm 15,462; Update.esm 251, of which 37 new; Dawnguard.esm 1,873; HearthFires.esm 132;
  Dragonborn.esm 1,732), so the entries are merged by navmesh in load order and the last one wins. Each node keeps the
  navmesh's approximate centre and its frame: the worldspace outdoors, the cell indoors. Navmeshes of plugins removed
  from the load order are not in it.
- **Edges**, undirected:
  - the navigation map's own links between navmeshes (`NVMI` edge links);
  - the edge links of each navmesh record (`NAVM.NVNM`). The game decodes these only for loaded cells, and without them
    Tamriel splits into about 3,000 islands (Riverwood cannot reach Ivarstead). The record that wins is the last one in
    the load order; a deleted record removes its links;
  - doors: a navmesh with a door (`NVMI` door links) is joined to the navmesh of the door that one leads to (the door
    reference's `REFR.XTEL`, last copy in the load order; a deleted copy or one without XTEL leads nowhere).
  Links to a navmesh that is not in the navigation map are dropped.

On Skyrim.esm the result has 15,462 nodes and joins Tamriel into one part of about 9,300 navmeshes (9,140 without the
door links); with the four DLC files, 18,760 nodes.

## Threads

1. **Game thread, kDataLoaded** (`BglNavGraph::start()`): lists the load order with each plugin's FormID slot
   (`PluginForms::formId`, light plugins and VR included). Plain data only leaves this step.
2. **Worker thread**: reads the NAVI, NAVM and REFR records of every plugin (`NavmeshLinks`, about 34 s for Skyrim.esm
   and the four DLC files), or takes the result from the cache; builds the graph; then waits for a compatible server.
3. **Each compatible handshake** (`ServerHandshake` calls `onServerReady()`): the worker sends
   `{"type": "bgl.nav.graph.check", "signature"}`; when the server answers `known: false` it sends the graph. Both go
   through `ApiClient::postNavGraph`, outside the ordered request queue, so dialogue never waits behind them.

kDataLoaded is never blocked by the files. Any failure (no navmeshes, a plugin that cannot be read, a server that
refuses) leaves the server without this graph, and travel keeps the straight distance.

## Cache

`chim_navmesh_links.bin` in the SKSE log folder holds the navmeshes of one load order with all their links (NAVI,
NAVM and doors), version 2. Its key is the plugin names in load order with each file's size and write time; any change
reads the files again. A version 1 file (NAVM links only) is ignored and replaced. A load order with a plugin that could
not be read is not cached.

## Upload

`POST /api/v1/bgl/nav-graph`:

```json
{"type": "bgl.nav.graph", "signature": "<16 hex>", "plugins": ["Skyrim.esm", "..."],
 "frames": [{"rid": "0000003C", "interior": false}, "..."],
 "nodes": [frame, x, y, z, "..."], "edges": [a, b, "..."]}
```

Nodes are in FormID order, coordinates rounded to whole units; edges are sorted node index pairs. The signature is a
64-bit FNV-1a hash of everything after it, so the same load order always gives the same signature. Skyrim.esm alone
gives about 0.5 MB (15,462 nodes); with the DLC and a large mod list about 1 MB. Limits on both sides: 100,000 nodes,
400,000 edges, 20,000 frames, 8 MB body.

## Log lines

- `bgl_nav_graph_start plugins= ms=`: the game-thread step.
- `bgl_nav_links_read plugins= failed_plugins= navmeshes= navmesh_records= failed_records= load_doors= door_links= ms=`
  or `bgl_nav_links_cached navmeshes= ms=`: the plugin files or the cache.
- `bgl_nav_graph_built nodes= frames= edges= door_links= components= largest= tamriel_largest= tamriel_nodes=`:
  `tamriel_largest` should be close to `tamriel_nodes`.
- `bgl_nav_graph_ready signature= bytes= ms=`, then `bgl_nav_graph_known` or `bgl_nav_graph_uploaded`.

## Third-party code

skqe (Cecell, GPL-3.0) is linked into chim.dll as a library, with the bsa-reader and beth-asset-metadata libraries it
builds (GPL-3.0) and SQLite (public domain); see `THIRD_PARTY_NOTICES.md`. Only the NAVM.NVNM, NAVI.NVMI and REFR.XTEL
patterns of skqe's catalog are built into the DLL, at configure time.
