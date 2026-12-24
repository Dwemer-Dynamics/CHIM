# Background Life maps

The Background Life page (Roleplay → Background Life) can draw any worldspace the location catalog knows. Each map
is described by one small JSON file. The file is text only: chim never ships or stores a map image in Git. Terrain
pictures are built by the CHIM plugin from the player's own game files and stay on the player's machine.

## Where maps come from

| Source | Folder | Notes |
| --- | --- | --- |
| Shipped | `data/maps/*.json` | Skyrim and Solstheim. Versioned with chim. |
| User or mod | `cache/bgl-map/maps/*.json` | Git and updates leave this folder alone. A file with the id of a shipped map replaces it. |
| Automatic | none | Any other worldspace that is its own map and has placed catalog places. Its id is `ws-<plugin>-<form id>`, it is named after the worldspace and sized to its places, and it has no holds. |

A map whose worldspace is not in the location catalog is hidden: its plugin is not loaded, or **Send locations** has
not run yet. Skyrim is the exception and is always listed. `GET /api/v1/bgl/maps` lists what the page offers.

## Add a map for your mod

1. Run **Send locations** in game (CHIM Utilities) so the catalog has your worldspace and its places. The page
   already shows an automatic map at this point.
2. Optionally, to give the map a name, an order, exact bounds or hold regions, save a manifest as
   `cache/bgl-map/maps/<id>.json` on the server:

```json
{
  "id": "my-island",
  "name": "My Island",
  "order": 50,
  "worldspace": {"plugin": "MyIsland.esp", "baseid": "00000D62", "editor_id": "MyIslandWorld"},
  "cells": {"x0": -32, "y0": -32, "x1": 31, "y1": 31},
  "levels": [32, 16, 8, 4],
  "regions": "none",
  "attribution": "Terrain built from your own game files"
}
```

3. Open the map in game, or press **Build map tiles** on the CHIM Utilities page while standing in the worldspace.
   The plugin builds terrain tiles from the worldspace's terrain LOD and sends them to the server
   (`POST /api/v1/bgl/map-tiles`). A worldspace without terrain LOD gets no tiles. Its map is then drawn from the
   catalog alone, under a faint cell grid.

## Fields

| Field | Required | Meaning |
| --- | --- | --- |
| `id` | yes | Lower-case letters, digits and dashes, at most 64. It is also the tile folder name. |
| `name` | yes | Shown in the map switcher. At most 80 characters. |
| `worldspace.plugin`, `worldspace.baseid` | yes | The worldspace's plugin file and its local FormID (8 hex digits, without the load-order prefix). Maps are matched on these, never on names, because mods reuse vanilla editor IDs. |
| `worldspace.editor_id` | no | For people reading the file. |
| `order` | no | Lower first in the switcher; Skyrim is 10, Solstheim 20, and the default is 100. |
| `enabled` | no | `false` hides the map, for example to hide a shipped map you do not use. |
| `cells` | no | Cell bounds `x0`, `y0`, `x1`, `y1`, inclusive, at most 1024 cells from the origin. Without it, the bounds come from the places. |
| `levels` | no | The tile levels to draw, from 32, 16, 8 and 4. Without it, they come from the game's LOD settings. |
| `regions` | no | `holds` draws hold tints, borders and names (the catalog's hold locations); `none` (default) draws one colour. |
| `attribution` | no | One line of credit, at most 200 characters. |

A manifest that is malformed, larger than 16 KB or out of range is skipped. At most 64 user manifests are read.

## Tiles

Tiles are kept in `cache/bgl-map/<map id>/terrain/`; Skyrim's stay in `cache/bgl-map/terrain/`. Each is a JPEG named
`<level>.<x>.<y>.<sig16>.jpg` after its south-west cell and a content signature, and a newer tile of the same place
replaces the older one. They are served to any browser that reaches the server (`GET /api/v1/bgl/map-tile/<map id>/<name>`).
Tiles built while the server was unreachable can be copied in by hand:

```
php bin/bgl-map-import.php --map <id> <PrismaUI/views/CHIM/cache/terrain/<editor id>>   # Skyrim: cache/terrain itself
```
