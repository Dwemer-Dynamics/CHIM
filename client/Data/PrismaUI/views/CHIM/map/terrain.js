/* Background Life map: terrain requests and tile cache, saved town images and map icons. */
(function () {
    'use strict';
    var parts = window.ChimBglMapParts;
    var MAP = parts.MAP, project = parts.project, SKYRIM_WORLD = parts.SKYRIM_WORLD;
    // Terrain tiles, built by native code from the player's own terrain LOD textures (CHIM ships none). A tile
    // of level L covers L x L cells of 4096 game units in TILE_PX pixels and is named after its south-west
    // cell, a multiple of L; Tamriel's tiles cover cells -96 to 95.
    var TERRAIN = {
        // The map shown sets levels, the cell range and the grid origin (a tile's south-west cell is the origin
        // plus a multiple of its level); these are Skyrim's.
        levels: [32, 16, 8, 4], cell: parts.CELL, minCell: -96, maxCell: 96, minCellY: -96, maxCellY: 96, gridX: 0, gridY: 0, tilePx: 256,
        // A level is used while its pixels are at most this many times larger than the screen's.
        slack: 1.5,
        // Tiles kept loaded; tiles a side in one request; requests per flush; the wait after the view changes.
        maxImages: 160, block: 8, maxRequests: 12, delayMs: 120,
        // How strongly the terrain shows under a town's local map, and how much the flat patch the game
        // keeps under a walled city (the ground the buildings cover) is faded.
        townAlpha: 0.5, patchFade: 0.72
    };
    // Tamriel's tiles sit in cache/terrain itself, another worldspace's in a folder named after its editor ID.
    var TERRAIN_SRC = /^cache\/terrain\/(?:[a-z0-9_-]{1,128}\/)?(4|8|16|32)\.-?\d{1,4}\.-?\d{1,4}\.[0-9a-f]{16}\.jpg$/;
    // The game's own local map of a town, saved by native code when the player opened it there (CHIM ships
    // none): cache/localmap/<playthrough>/<worldspace>/<town>.<time>.jpg. Older than staleDays game days, its
    // note says so.
    var LOCALMAP_SRC = /^cache\/localmap\/[a-z0-9-]{1,60}\/[a-z0-9-]{1,60}\/[a-z0-9-]{1,60}\.\d{1,12}\.jpg$/;
    var LOCALMAP = {alpha: 0.92, staleDays: 30};

    // Keep images and queued work with this canvas across tab changes and page openings.
    function createTerrain(viewport, context, building, captureNote, callbacks) {
        var draw = callbacks.draw, onTerrain = callbacks.onTerrain, shownWorld = callbacks.shownWorld;
        var view = viewport.view;
        // Terrain tiles by "level.x.y": {state: wanted | asked | loading | ready | missing | failed, level, x, y,
        // src, img, used}. Tiles come from the game's textures, so they stay across openings.
        var terrain = {}, terrainFrame = 0, terrainTimer = 0, redrawQueued = false;
        // The game's local maps by town name: {src, nw, ne, sw, w, h, day, date, state: none | loading | ready |
        // failed, img}; and the game's day and date when they were sent.
        var localMaps = {}, localNow = {day: 0, date: ''};

        // Whether native code builds terrain tiles for this page.
        function terrainOn() {
            return !!onTerrain;
        }

        // The coarsest level whose pixels are not much larger than the screen's: 32 for the whole map, 4 close in.
        function terrainLevel(perPx) {
            var device = perPx / viewport.ratio;
            for (var i = 0; i < TERRAIN.levels.length; i++) {
                var level = TERRAIN.levels[i];
                if (level * TERRAIN.cell / TERRAIN.tilePx <= device * TERRAIN.slack) { return level; }
            }
            return TERRAIN.levels[TERRAIN.levels.length - 1];
        }

        // Where a tile is on screen: from its north-west to its south-east corner.
        function tileRect(level, x, y) {
            var west = x * TERRAIN.cell, east = (x + level) * TERRAIN.cell, south = y * TERRAIN.cell, north = (y + level) * TERRAIN.cell;
            var a = viewport.mode === 'town' ? viewport.townScreen(west, north) : viewport.toScreen(project(west, north));
            var b = viewport.mode === 'town' ? viewport.townScreen(east, south) : viewport.toScreen(project(east, south));
            var left = Math.floor(a.x), top = Math.floor(a.y);
            return {x: left, y: top, w: Math.ceil(b.x) - left, h: Math.ceil(b.y) - top};
        }

        // The south-west cells of the tiles of one level that cover the units.
        function tileRange(level, units) {
            // South-west cells on the map's grid: its origin plus a multiple of the level.
            var snapX = function (cells) { return Math.floor((cells - TERRAIN.gridX) / level) * level + TERRAIN.gridX; };
            var snapY = function (cells) { return Math.floor((cells - TERRAIN.gridY) / level) * level + TERRAIN.gridY; };
            return {
                x0: Math.max(snapX(TERRAIN.minCell), snapX(units.x0 / TERRAIN.cell)), x1: Math.min(snapX(TERRAIN.maxCell - 1), snapX(units.x1 / TERRAIN.cell)),
                y0: Math.max(snapY(TERRAIN.minCellY), snapY(units.y0 / TERRAIN.cell)), y1: Math.min(snapY(TERRAIN.maxCellY - 1), snapY(units.y1 / TERRAIN.cell))
            };
        }

        // Draws the loaded tiles over the units: coarser levels first, standing in while finer ones load, then
        // the chosen level. Tiles of the chosen level not known yet are asked for. Returns how many are pending.
        function drawTerrain(units, level, alpha) {
            terrainFrame += 1;
            var pending = 0;
            context.save();
            context.globalAlpha = alpha;
            context.imageSmoothingEnabled = true;
            context.imageSmoothingQuality = 'high';
            TERRAIN.levels.forEach(function (current) {
                if (current < level) { return; }
                var range = tileRange(current, units);
                for (var x = range.x0; x <= range.x1; x += current) {
                    for (var y = range.y0; y <= range.y1; y += current) {
                        var key = current + '.' + x + '.' + y, tile = terrain[key];
                        if (!tile && current === level) {
                            terrain[key] = {state: 'wanted', level: current, x: x, y: y};
                            pending += 1;
                        } else if (tile && tile.state === 'ready') {
                            var rect = tileRect(current, x, y);
                            context.drawImage(tile.img, rect.x, rect.y, rect.w, rect.h);
                            tile.used = terrainFrame;
                        } else if (tile && current === level && (tile.state === 'wanted' || tile.state === 'asked' || tile.state === 'loading')) {
                            pending += 1;
                        }
                    }
                }
            });
            context.restore();
            if (pending > 0) { scheduleTerrain(); }
            return pending;
        }

        // Coalesce nearby requests as the player pans.
        function scheduleTerrain() {
            if (!terrainTimer && onTerrain) { terrainTimer = setTimeout(flushTerrain, TERRAIN.delayMs); }
        }

        // Asks native code for the wanted tiles in blocks of at most TERRAIN.block tiles a side, a few blocks at a time.
        function flushTerrain() {
            terrainTimer = 0;
            var blocks = {}, count = 0, left = false;
            Object.keys(terrain).forEach(function (key) {
                var tile = terrain[key];
                if (tile.state !== 'wanted') { return; }
                var span = tile.level * TERRAIN.block;
                var id = tile.level + ':' + Math.floor((tile.x - TERRAIN.gridX) / span) + ':' + Math.floor((tile.y - TERRAIN.gridY) / span);
                var block = blocks[id];
                if (!block) {
                    if (count >= TERRAIN.maxRequests) {
                        left = true;
                        return;
                    }
                    count += 1;
                    block = blocks[id] = {level: tile.level, x0: tile.x, x1: tile.x, y0: tile.y, y1: tile.y, tiles: []};
                }
                block.x0 = Math.min(block.x0, tile.x);
                block.x1 = Math.max(block.x1, tile.x);
                block.y0 = Math.min(block.y0, tile.y);
                block.y1 = Math.max(block.y1, tile.y);
                block.tiles.push(tile);
            });
            Object.keys(blocks).forEach(function (id) {
                var block = blocks[id];
                block.tiles.forEach(function (tile) { tile.state = 'asked'; });
                onTerrain({world: shownWorld(), level: block.level, x0: block.x0, y0: block.y0, x1: block.x1, y1: block.y1});
            });
            if (left) { scheduleTerrain(); }
        }

        // Keeps at most TERRAIN.maxImages tiles loaded, forgetting those drawn longest ago. A forgotten tile is
        // asked for again when it is needed; native code answers from its cache at once.
        function trimTerrain() {
            var loaded = Object.keys(terrain).filter(function (key) { return terrain[key].state === 'ready'; });
            if (loaded.length <= TERRAIN.maxImages) { return; }
            loaded.sort(function (a, b) { return (terrain[a].used || 0) - (terrain[b].used || 0); });
            loaded.slice(0, loaded.length - TERRAIN.maxImages).forEach(function (key) {
                if ((terrain[key].used || 0) < terrainFrame) { delete terrain[key]; }
            });
        }

        // One draw for any number of tiles that finish loading in the same frame.
        function redraw() {
            if (redrawQueued) { return; }
            redrawQueued = true;
            var later = window.requestAnimationFrame || function (callback) { return setTimeout(callback, 16); };
            later(function () {
                redrawQueued = false;
                draw();
            });
        }

        // Show the loading note only while visible tiles are pending.
        function setBuilding(pending) {
            if (building.hidden === !pending) { return; }
            building.hidden = !pending;
        }

        // Clip world terrain to the map frame, leaving gaps on the plain ground.
        function drawWorld(palette) {
            setCaptureNote(null);
            // The plain ground inside the frame's edges, then the terrain over it; where a tile is missing or
            // not built yet the ground shows.
            var gradient = context.createLinearGradient(0, view.oy, 0, view.oy + MAP.height * view.s);
            gradient.addColorStop(0, palette.groundTop);
            gradient.addColorStop(1, palette.groundBottom);
            context.fillStyle = gradient;
            context.fillRect(view.ox, view.oy, MAP.width * view.s, MAP.height * view.s);
            var pending = 0;
            if (terrainOn()) {
                var units = viewport.visibleUnits();
                if (units.x1 > units.x0 && units.y1 > units.y0) {
                    context.save();
                    context.beginPath();
                    context.rect(view.ox, view.oy, MAP.width * view.s, MAP.height * view.s);
                    context.clip();
                    pending = drawTerrain(units, terrainLevel(units.perPx), 1);
                    context.restore();
                }
            }
            setBuilding(pending > 0);
        }

        // A saved local map replaces the faded patch under a town.
        function drawTown(ground, tracePath, palette) {
            // The finest terrain, soft, under the diagram. The game keeps a flat dark patch under a walled
            // city; fading the ground the buildings cover hides it and keeps the buildings readable. The game's
            // own local map of the town, when saved, lies over the terrain instead and needs no fade.
            var pending = 0;
            var capture = townCapture();
            var captured = !!capture && capture.state === 'ready';
            if (terrainOn()) {
                pending = drawTerrain(viewport.visibleUnits(), TERRAIN.levels[TERRAIN.levels.length - 1], TERRAIN.townAlpha);
                if (ground.length && !captured) {
                    tracePath(ground);
                    context.globalAlpha = TERRAIN.patchFade;
                    context.fillStyle = palette.groundTop;
                    context.fill();
                    context.globalAlpha = 1;
                }
            }
            if (captured) { drawCapture(capture); }
            setBuilding(pending > 0);
            setCaptureNote(captured ? capture : null);
        }

        // ---- The game's local map ----

        // The open town's saved local map, loading its image the first time; null when there is none.
        function townCapture() {
            var capture = viewport.mode === 'town' && viewport.town ? localMaps[viewport.town.name] : null;
            if (!capture || capture.state === 'failed') { return null; }
            if (capture.state === 'none') {
                capture.state = 'loading';
                capture.img = new Image();
                capture.img.onload = function () {
                    if (capture.img && capture.state === 'loading') {
                        capture.state = 'ready';
                        redraw();
                    }
                };
                capture.img.onerror = function () {
                    if (capture.state !== 'loading') { return; }
                    capture.state = 'failed';
                    capture.img = null;
                    redraw();
                };
                capture.img.src = capture.src;
            }
            return capture;
        }

        // The image placed by the world positions of its top-left, top-right and bottom-left corners, so a
        // map the game drew turned or offset still lies under the right doors.
        function drawCapture(capture) {
            var nw = viewport.townScreen(capture.nw[0], capture.nw[1]);
            var ne = viewport.townScreen(capture.ne[0], capture.ne[1]);
            var sw = viewport.townScreen(capture.sw[0], capture.sw[1]);
            context.save();
            context.globalAlpha = LOCALMAP.alpha;
            context.imageSmoothingEnabled = true;
            context.imageSmoothingQuality = 'high';
            context.transform((ne.x - nw.x) / capture.w, (ne.y - nw.y) / capture.w, (sw.x - nw.x) / capture.h, (sw.y - nw.y) / capture.h, nw.x, nw.y);
            context.drawImage(capture.img, 0, 0, capture.w, capture.h);
            context.restore();
        }

        // Warn when the player last saw the town more than a month ago.
        function captureText(capture) {
            var text = 'From your last visit · ' + (capture.date || 'an earlier day');
            if (localNow.day - capture.day > LOCALMAP.staleDays) { text += ' · may be out of date'; }
            return text;
        }

        // Hide the date when no capture is drawn.
        function setCaptureNote(capture) {
            var text = capture ? captureText(capture) : '';
            captureNote.hidden = !capture;
            if (captureNote.textContent !== text) { captureNote.textContent = text; }
        }

        // A different map uses a different grid and a separate set of tiles.
        function setMap(next) {
            var cells = next.cells;
            TERRAIN.levels = Array.isArray(next.levels) && next.levels.length ? next.levels.slice().sort(function (a, b) { return b - a; }) : [32, 16, 8, 4];
            TERRAIN.minCell = cells ? cells.x0 : -96;
            TERRAIN.maxCell = cells ? cells.x1 + 1 : 96;
            TERRAIN.minCellY = cells ? cells.y0 : -96;
            TERRAIN.maxCellY = cells ? cells.y1 + 1 : 96;
            TERRAIN.gridX = next.grid ? next.grid.x0 : 0;
            TERRAIN.gridY = next.grid ? next.grid.y0 : 0;
            // Tiles belong to one worldspace; the new map asks for its own.
            terrain = {};
        }

        // Keep loaded, loading and missing tiles. Reissue unanswered and failed requests on reopening.
        function clearUnanswered() {
            Object.keys(terrain).forEach(function (key) {
                var state = terrain[key].state;
                if (state === 'wanted' || state === 'asked' || state === 'failed') { delete terrain[key]; }
            });
        }

        return {
            setMap: setMap, clearUnanswered: clearUnanswered, drawWorld: drawWorld, drawTown: drawTown,
            // Terrain tiles from native code: ready as [level, x, y, src], missing as [level, x, y] and retry as
            // [level, x, y] (dropped before it was built), already checked by background_life.js. A missing or
            // unloadable tile leaves the plain ground showing; a dropped one is asked for again if still in view.
            setTerrain: function (ready, missing, retry, world) {
                // Tiles of another map (asked for before a switch, or built by Build map tiles) are not this map's.
                if ((world || SKYRIM_WORLD) !== shownWorld()) { return; }
                ready.forEach(function (entry) {
                    var key = entry[0] + '.' + entry[1] + '.' + entry[2], known = terrain[key];
                    if (known && known.src === entry[3] && (known.state === 'ready' || known.state === 'loading')) { return; }
                    var tile = {state: 'loading', level: entry[0], x: entry[1], y: entry[2], src: entry[3], used: terrainFrame, img: new Image()};
                    terrain[key] = tile;
                    tile.img.onload = function () {
                        if (terrain[key] !== tile) { return; }
                        tile.state = 'ready';
                        trimTerrain();
                        redraw();
                    };
                    tile.img.onerror = function () {
                        if (terrain[key] !== tile) { return; }
                        tile.state = 'failed';
                        tile.img = null;
                        redraw();
                    };
                    tile.img.src = entry[3];
                });
                missing.forEach(function (entry) {
                    terrain[entry[0] + '.' + entry[1] + '.' + entry[2]] = {state: 'missing', level: entry[0], x: entry[1], y: entry[2]};
                });
                (retry || []).forEach(function (entry) {
                    var key = entry[0] + '.' + entry[1] + '.' + entry[2];
                    if (terrain[key] && (terrain[key].state === 'asked' || terrain[key].state === 'wanted')) { delete terrain[key]; }
                });
                redraw();
            },
            // The game's own map icons ({type: svg}); each one is drawn as soon as it has loaded.
            setMapIcons: function (icons) {
                if (window.ChimPlaceIcons) { window.ChimPlaceIcons.setGame(icons, redraw); }
                redraw();
            },
            // The game's local maps from native code, already checked by background_life.js: [{town, src, nw, ne,
            // sw, w, h, day, date}] and the game's {day, date} now. An image already loaded for the same file is kept.
            setLocalMaps: function (maps, now) {
                var next = {};
                maps.forEach(function (entry) {
                    var known = localMaps[entry.town];
                    var keep = known && known.src === entry.src;
                    next[entry.town] = {src: entry.src, nw: entry.nw, ne: entry.ne, sw: entry.sw, w: entry.w, h: entry.h, day: entry.day,
                        date: entry.date, state: keep ? known.state : 'none', img: keep ? known.img : null};
                });
                localMaps = next;
                localNow = {day: now.day, date: now.date};
                redraw();
            },
            // For checks: the open town's local map and its note.
            localMapState: function () {
                var capture = viewport.mode === 'town' && viewport.town ? localMaps[viewport.town.name] : null;
                return {town: viewport.town ? viewport.town.name : null, capture: capture ? capture.state : 'none', note: captureNote.hidden ? '' : captureNote.textContent,
                    count: Object.keys(localMaps).length};
            },
            // For checks: whether terrain is built, the level the view uses and the tiles by state.
            terrainState: function () {
                var counts = {};
                Object.keys(terrain).forEach(function (key) { counts[terrain[key].state] = (counts[terrain[key].state] || 0) + 1; });
                var units = viewport.width && viewport.height && (viewport.mode === 'world' || viewport.box) ? viewport.visibleUnits() : null;
                return {enabled: !!onTerrain, level: units ? (viewport.mode === 'town' ? 4 : terrainLevel(units.perPx)) : null, tiles: counts};
            }
        };
    }

    parts.TERRAIN_SRC = TERRAIN_SRC;
    parts.LOCALMAP_SRC = LOCALMAP_SRC;
    parts.createTerrain = createTerrain;
}());
