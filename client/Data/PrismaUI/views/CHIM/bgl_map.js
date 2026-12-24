/* Background Life map: a Canvas 2D view of Skyrim with one pin per roster NPC and every place of the
   load order, and a local map of each city and town. Places the player has not discovered are drawn
   dimmed, as the game's own world map greys them. NPCs are drawn wherever they are. CHIM ships no map image: every picture on the map comes
   from the player's own game.
   World view: wheel zooms around the cursor, dragging pans, Fit shows the whole map. Capitals are
   always shown, towns from 1.4 times the fitted zoom and other places from 2.5 times; their names
   from 3.2 times. Zooming in past the closest zoom over a town, or clicking it, opens its local map.
   Town view: each building at its door with its name, the ground the buildings cover, a compass,
   and NPC pins at their building, fanned out when several share one. The
   breadcrumb, Backspace or Escape return to Skyrim.
   On the focused map the arrow keys pan, + and - zoom, Home fits, Tab moves between NPCs and towns
   (or buildings and NPCs in a town), Enter opens a town, a building's NPCs or an NPC's roster row, and
   H an NPC's History. NPCs close together on the world map share one pin, coloured by their states.
   The ground is hill-shaded terrain tiles that native code builds from the player's own terrain LOD
   textures: level 32 for the whole map down to level 4 close in, coarser tiles standing in while finer
   ones load, and level 4 softly under a town's local map. A town the player opened the game's local map
   in lies on that image instead. Where nothing is ready yet the plain dark ground shows, with a note
   while tiles are being built.
   One map at a time: the maps of the server's registry (Skyrim, Solstheim, a mod's land) whose worldspace
   is loaded, each named by its map root (the worldspace whose coordinates it shares). With more than one,
   the breadcrumb's first entry picks the map; the page opens on the map where most roster NPCs are, and
   choosing an NPC on another map in the list opens that map. NPCs on other maps, in a worldspace without
   a map, or without a position, are listed beside the map as not drawn. The page passes rows and places
   as background_life.js validated them. */
(function () {
    'use strict';
    // The world view's frame: a grid of width x height map pixels over these game coordinates of the map
    // shown. x grows to the east (right) and y to the north (up), so the grid's y is inverted. Skyrim's is
    // the in-game world map's; another map's is its cells from the registry (setMap changes it in place).
    var SKYRIM_FRAME = {width: 1950, height: 1625, xMin: -225242, xMax: 217068, yMin: -164195, yMax: 204675};
    var MAP = {width: 1950, height: 1625, xMin: -225242, xMax: 217068, yMin: -164195, yMax: 204675};
    // Skyrim's map root, as native code names worldspaces: the runtime FormID in eight hex digits.
    var SKYRIM_WORLD = '0000003C';
    // Pins closer than this on screen, in CSS pixels, are drawn as one.
    var GROUP_PX = 12;
    // The closest zoom, as a multiple of the zoom that fits the whole map.
    var MAX_ZOOM = 8;
    // Zooms, as multiples of the fitted map, from which towns, other places and their names appear.
    var DETAIL = {town: 1.4, place: 2.5, label: 3.2};
    // Opacity of the pin of a place the player has not discovered.
    var UNDISCOVERED_ALPHA = 0.5;
    // How far an arrow key pans and how much one wheel notch or +/- zooms.
    var PAN_STEP = 80;
    var ZOOM_STEP = 1.25;
    var PIN_RADIUS = 7;
    // A wheel past the closest zoom opens the town whose marker is this close to the cursor, in CSS pixels.
    var OPEN_TOWN_PX = 160;
    // The town view: game units of ground around the buildings, and its zoom range as multiples of the fitted town.
    var TOWN_PAD = 1400;
    var TOWN_MIN = 0.6;
    var TOWN_MAX = 6;
    // An NPC within this many game units of a building's door is drawn at that building.
    var SNAP_UNITS = 600;
    // How far fanned NPC pins sit from their building, in CSS pixels.
    var FAN_PX = 17;
    var BUILDING_PX = 6;
    // Terrain tiles, built by native code from the player's own terrain LOD textures (CHIM ships none). A tile
    // of level L covers L x L cells of 4096 game units in TILE_PX pixels and is named after its south-west
    // cell, a multiple of L; Tamriel's tiles cover cells -96 to 95.
    var TERRAIN = {
        // The map shown sets levels, the cell range and the grid origin (a tile's south-west cell is the origin
        // plus a multiple of its level); these are Skyrim's.
        levels: [32, 16, 8, 4], cell: 4096, minCell: -96, maxCell: 96, minCellY: -96, maxCellY: 96, gridX: 0, gridY: 0, tilePx: 256,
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
    var STATE_NAMES = {travel: 'Travelling', stay: 'Staying', own: 'Own Routine'};
    var STAY_WORDS = {sleep: 'sleeping at', eat: 'eating at', work: 'working at', socialize: 'with others at', relax: 'staying at'};

    // Where Tamriel coordinates fall on the world view's frame, in map pixels.
    function project(x, y) {
        return {
            x: (x - MAP.xMin) / (MAP.xMax - MAP.xMin) * MAP.width,
            y: (MAP.yMax - y) / (MAP.yMax - MAP.yMin) * MAP.height
        };
    }

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function doing(npc) {
        var drive = npc.drive;
        if (!drive || !drive.action) { return ''; }
        var words = drive.action === 'travel' ? (drive.home ? 'Going home to' : 'Travelling to') : (STAY_WORDS[drive.intent] || 'staying at');
        words = words.charAt(0).toUpperCase() + words.slice(1);
        return words + ' ' + (drive.place || 'an unknown place');
    }

    // Why an NPC has no pin, or '' when it has one. otherMap is the map it is on when that is not the one shown.
    function notDrawn(npc, point, otherMap) {
        if (otherMap) { return 'On ' + otherMap.name; }
        if (npc.pos.map === 'other') { return npc.pos.worldspace ? 'On ' + npc.pos.worldspace : 'Not on this map'; }
        if (npc.pos.map === 'none') { return 'No position yet'; }
        if (!point) { return 'Not on this map'; }
        return '';
    }

    // The convex hull of screen points (monotone chain), in order around the outline.
    function hull(points) {
        var sorted = points.slice().sort(function (a, b) { return a.x - b.x || a.y - b.y; });
        var cross = function (o, a, b) { return (a.x - o.x) * (b.y - o.y) - (a.y - o.y) * (b.x - o.x); };
        var lower = [], upper = [], i;
        for (i = 0; i < sorted.length; i++) {
            while (lower.length >= 2 && cross(lower[lower.length - 2], lower[lower.length - 1], sorted[i]) <= 0) { lower.pop(); }
            lower.push(sorted[i]);
        }
        for (i = sorted.length - 1; i >= 0; i--) {
            while (upper.length >= 2 && cross(upper[upper.length - 2], upper[upper.length - 1], sorted[i]) <= 0) { upper.pop(); }
            upper.push(sorted[i]);
        }
        return lower.slice(0, -1).concat(upper.slice(0, -1));
    }

    function overlaps(box, taken) {
        for (var i = 0; i < taken.length; i++) {
            var other = taken[i];
            if (box.x < other.x + other.w && other.x < box.x + box.w && box.y < other.y + other.h && other.y < box.y + box.h) { return true; }
        }
        return false;
    }

    function create(section, options) {
        var onOpen = options && typeof options.onOpen === 'function' ? options.onOpen : function () {};
        var onHistory = options && typeof options.onHistory === 'function' ? options.onHistory : null;
        // Asks native code for a range of terrain tiles; without it the map is the plain ground.
        var onTerrain = options && typeof options.onTerrain === 'function' ? options.onTerrain : null;
        section.textContent = '';
        var layout = element('div', 'bgl-map-layout');
        var main = element('div', 'bgl-map-main');
        var toolbar = element('div', 'bgl-map-toolbar');
        // Skyrim › Town: where the map is; Skyrim returns to the world.
        var crumb = element('nav', 'bgl-map-crumb');
        crumb.setAttribute('aria-label', 'Map level');
        crumb.setAttribute('aria-live', 'polite');
        // With more than one map, the world view's first entry picks the map.
        var crumbMaps = element('select', 'bgl-map-crumb-maps');
        crumbMaps.setAttribute('aria-label', 'Map');
        crumbMaps.hidden = true;
        crumb.appendChild(crumbMaps);
        var crumbWorld = element('button', 'bgl-map-crumb-world', 'Skyrim');
        crumbWorld.type = 'button';
        crumbWorld.title = 'Back to the map of Skyrim (Backspace)';
        var crumbSep = element('span', 'bgl-map-crumb-sep', '›');
        crumbSep.setAttribute('aria-hidden', 'true');
        var crumbTown = element('strong', 'bgl-map-crumb-town');
        var crumbNote = element('small', 'bgl-map-crumb-note');
        crumb.appendChild(crumbWorld);
        crumb.appendChild(crumbSep);
        crumb.appendChild(crumbTown);
        crumb.appendChild(crumbNote);
        toolbar.appendChild(crumb);
        var legend = element('div', 'bgl-map-legend');
        ['travel', 'stay', 'own'].forEach(function (state) {
            var key = element('span', 'bgl-map-legend-item');
            key.appendChild(element('span', 'bgl-map-key bgl-' + state));
            key.appendChild(document.createTextNode(STATE_NAMES[state]));
            legend.appendChild(key);
        });
        legend.setAttribute('aria-label', 'Pin colours');
        toolbar.appendChild(legend);
        // Notes over the map's bottom-right corner: while tiles are still being built, and a town's capture date.
        var layers = element('div', 'bgl-map-layers');
        var building = element('small', 'bgl-map-building', 'Loading map...');
        building.hidden = true;
        // Over a town drawn from the game's own local map: when the player saw it.
        var captureNote = element('small', 'bgl-map-building bgl-map-capture');
        captureNote.hidden = true;
        layers.appendChild(captureNote);
        layers.appendChild(building);
        var zoomOut = element('button', 'btn-action', '−');
        var zoomIn = element('button', 'btn-action', '+');
        var fit = element('button', 'btn-action', 'Fit');
        zoomOut.type = zoomIn.type = fit.type = 'button';
        zoomOut.setAttribute('aria-label', 'Zoom out');
        zoomIn.setAttribute('aria-label', 'Zoom in');
        fit.title = 'Show the whole map';
        toolbar.appendChild(zoomOut);
        toolbar.appendChild(zoomIn);
        toolbar.appendChild(fit);
        main.appendChild(toolbar);
        var frame = element('div', 'bgl-map-frame');
        var canvas = element('canvas', 'bgl-map-canvas');
        canvas.tabIndex = 0;
        canvas.setAttribute('role', 'application');
        canvas.setAttribute('aria-roledescription', 'map');
        // The card names the NPCs of the hovered or focused pin and holds their History buttons.
        var card = element('div', 'bgl-map-card');
        card.setAttribute('role', 'group');
        card.setAttribute('aria-label', 'NPCs at this pin');
        card.id = 'bgl-map-card';
        card.hidden = true;
        canvas.setAttribute('aria-describedby', card.id);
        frame.appendChild(canvas);
        frame.appendChild(card);
        frame.appendChild(layers);
        main.appendChild(frame);
        var help = element('p', 'bgl-map-help');
        main.appendChild(help);
        var side = element('aside', 'bgl-map-side');
        side.setAttribute('aria-label', 'NPCs');
        side.appendChild(element('h3', '', 'NPCs'));
        var list = element('ul', 'bgl-map-list');
        side.appendChild(list);
        var hiddenNote = element('p', 'bgl-map-note');
        side.appendChild(hiddenNote);
        layout.appendChild(main);
        layout.appendChild(side);
        section.appendChild(layout);

        var context = canvas.getContext('2d');
        var npcs = [], placed = [], groups = [], spots = [];
        // The places of the load order: map markers and the towns with their buildings.
        var markers = [], towns = [];
        // The registry's maps native code sent ({id, name, world, cells, levels, grid, regions}), the one shown, the
        // places as sent (every map's), and whether the player picked a map (then the NPCs no longer choose it).
        var maps = [], shownMap = null, allPlaces = null, pickedMap = false;
        // The world view: s screen pixels per map pixel, and where the frame's top-left corner is on screen.
        var view = {s: 1, ox: 0, oy: 0}, fitScale = 1, fitted = false;
        // The town view: the town shown, its ground in game units, and s screen pixels per game unit.
        var mode = 'world', town = null, box = null, tview = {s: 1, ox: 0, oy: 0, fit: 1}, worldBefore = null;
        // The town's NPCs, each with the building it is drawn at; rebuilt when the town, NPCs or places change.
        var townItems = [];
        var width = 0, height = 0, ratio = 1;
        // Keyboard focus: an index into focusables(), or -1.
        var focusIndex = -1, hoverTarget = null, drag = null, cardKey = '';
        var palette = {};
        // Terrain tiles by "level.x.y": {state: wanted | asked | loading | ready | missing | failed, level, x, y,
        // src, img, used}. Tiles come from the game's textures, so they stay across openings.
        var terrain = {}, terrainFrame = 0, terrainTimer = 0, redrawQueued = false;
        // The game's local maps by town name: {src, nw, ne, sw, w, h, day, date, state: none | loading | ready |
        // failed, img}; and the game's day and date when they were sent.
        var localMaps = {}, localNow = {day: 0, date: ''};

        readPalette();
        renderChrome();

        function readPalette() {
            var style = getComputedStyle(section);
            var read = function (name, fallback) { return (style.getPropertyValue(name) || '').trim() || fallback; };
            palette = {
                frame: read('--bgl-map-frame', '#1b2026'),
                gold: read('--bgl-map-gold', '#f1c86d'),
                halo: read('--bgl-map-label-halo', 'rgba(12, 14, 17, 0.92)'),
                text: read('--bgl-map-text', '#e8e4da'),
                place: read('--bgl-map-place', '#8a7440'),
                groundTop: read('--bgl-map-ground-top', '#1d2430'),
                groundBottom: read('--bgl-map-ground-bottom', '#10141b'),
                building: read('--bgl-map-building', '#2b3442'),
                travel: read('--bgl-travel', 'rgb(242, 124, 17)'),
                stay: read('--bgl-stay', 'rgb(80, 170, 255)'),
                own: read('--bgl-own', '#c9ccd1'),
                focus: read('--chim-focus', '#ffffff')
            };
        }

        // The breadcrumb, Fit's title, the help line and the canvas label follow the view.
        function renderChrome() {
            var inTown = mode === 'town';
            var mapName = shownMap ? shownMap.name : 'Skyrim';
            crumbWorld.textContent = mapName;
            crumbWorld.title = 'Back to the map of ' + mapName + ' (Backspace)';
            // The switcher stands in for the map's name on the world view when there is a choice.
            var choose = !inTown && maps.length > 1;
            crumbMaps.hidden = !choose;
            crumbWorld.hidden = choose;
            crumbWorld.disabled = !inTown;
            crumbSep.hidden = crumbTown.hidden = crumbNote.hidden = !inTown;
            crumbTown.textContent = inTown ? town.name : '';
            crumbNote.textContent = '';
            fit.title = inTown ? 'Show the whole town' : 'Show the whole map';
            help.textContent = inTown ? 'Press Esc or Backspace to go back.' : 'Use + and − to zoom. Select a town to open it.';
            canvas.setAttribute('aria-label', inTown
                ? 'Local map of ' + town.name + '. Arrow keys pan, plus and minus zoom, Tab moves between buildings and NPCs, Enter opens one, Backspace returns to ' + mapName + '.'
                : 'Map of ' + mapName + '. Arrow keys pan, plus and minus zoom, Tab moves between NPCs and towns, Enter opens one' + (onHistory ? ' and H shows an NPC\'s History.' : '.'));
        }

        function measure() {
            var rect = frame.getBoundingClientRect();
            var nextWidth = Math.max(1, Math.round(rect.width));
            var nextHeight = Math.max(1, Math.round(rect.height));
            ratio = window.devicePixelRatio || 1;
            if (nextWidth === width && nextHeight === height && canvas.width === Math.round(nextWidth * ratio)) { return false; }
            width = nextWidth;
            height = nextHeight;
            canvas.width = Math.round(width * ratio);
            canvas.height = Math.round(height * ratio);
            canvas.style.width = width + 'px';
            canvas.style.height = height + 'px';
            return true;
        }

        // Keeps the zoom between the fitted map and MAX_ZOOM, and the map inside the frame: an axis
        // that is smaller than the frame is centred, a larger one may not show empty space at an edge.
        function clampView() {
            fitScale = Math.min(width / MAP.width, height / MAP.height);
            view.s = Math.min(fitScale * MAX_ZOOM, Math.max(fitScale, view.s));
            var w = MAP.width * view.s, h = MAP.height * view.s;
            view.ox = w <= width ? (width - w) / 2 : Math.min(0, Math.max(width - w, view.ox));
            view.oy = h <= height ? (height - h) / 2 : Math.min(0, Math.max(height - h, view.oy));
        }

        // Keeps the town's zoom in range and its middle on screen.
        function clampTown() {
            tview.fit = Math.min(width / (box.x1 - box.x0), height / (box.y1 - box.y0));
            tview.s = Math.min(tview.fit * TOWN_MAX, Math.max(tview.fit * TOWN_MIN, tview.s));
            var middleX = (box.x1 - box.x0) / 2 * tview.s, middleY = (box.y1 - box.y0) / 2 * tview.s;
            tview.ox = Math.min(width - middleX, Math.max(-middleX, tview.ox));
            tview.oy = Math.min(height - middleY, Math.max(-middleY, tview.oy));
        }

        function fitView() {
            measure();
            if (mode === 'town') {
                tview.s = Math.min(width / (box.x1 - box.x0), height / (box.y1 - box.y0));
                tview.ox = (width - (box.x1 - box.x0) * tview.s) / 2;
                tview.oy = (height - (box.y1 - box.y0) * tview.s) / 2;
                clampTown();
            } else {
                view.s = Math.min(width / MAP.width, height / MAP.height);
                fitted = true;
                clampView();
            }
            draw();
        }

        // Zooms by factor, keeping the point under (cx, cy) in place.
        function zoomAt(factor, cx, cy) {
            var current = mode === 'town' ? tview : view;
            var before = current.s;
            current.s = before * factor;
            if (mode === 'town') { clampTown(); } else { clampView(); }
            var applied = current.s / before;
            current.ox = cx - (cx - current.ox) * applied;
            current.oy = cy - (cy - current.oy) * applied;
            if (mode === 'town') { clampTown(); } else { clampView(); }
            draw();
        }

        function panBy(dx, dy) {
            if (mode === 'town') {
                tview.ox += dx;
                tview.oy += dy;
                clampTown();
            } else {
                view.ox += dx;
                view.oy += dy;
                clampView();
            }
            draw();
        }

        // World view: map pixels to screen.
        function toScreen(point) {
            return {x: view.ox + point.x * view.s, y: view.oy + point.y * view.s};
        }

        // Town view: game units to screen.
        function townScreen(x, y) {
            return {x: tview.ox + (x - box.x0) * tview.s, y: tview.oy + (box.y1 - y) * tview.s};
        }

        function worldZoom() {
            return view.s / fitScale;
        }

        // Whether a world marker of this kind is drawn at the current zoom.
        function shown(kind) {
            if (kind === 'capital') { return true; }
            return worldZoom() >= (kind === 'town' ? DETAIL.town : DETAIL.place);
        }

        // ---- Terrain ----

        // Whether native code builds terrain tiles for this page.
        function terrainOn() {
            return !!onTerrain;
        }

        // The game units on the canvas and game units per CSS pixel. On the world map only the frame's extent
        // counts: the terrain never shows past its edges.
        function visibleUnits() {
            if (mode === 'town') {
                return {x0: box.x0 - tview.ox / tview.s, x1: box.x0 + (width - tview.ox) / tview.s,
                    y0: box.y1 - (height - tview.oy) / tview.s, y1: box.y1 + tview.oy / tview.s, perPx: 1 / tview.s};
            }
            var ux = (MAP.xMax - MAP.xMin) / MAP.width, uy = (MAP.yMax - MAP.yMin) / MAP.height;
            var left = Math.max(0, -view.ox / view.s), right = Math.min(MAP.width, (width - view.ox) / view.s);
            var top = Math.max(0, -view.oy / view.s), bottom = Math.min(MAP.height, (height - view.oy) / view.s);
            return {x0: MAP.xMin + left * ux, x1: MAP.xMin + right * ux, y0: MAP.yMax - bottom * uy, y1: MAP.yMax - top * uy, perPx: ux / view.s};
        }

        // The coarsest level whose pixels are not much larger than the screen's: 32 for the whole map, 4 close in.
        function terrainLevel(perPx) {
            var device = perPx / ratio;
            for (var i = 0; i < TERRAIN.levels.length; i++) {
                var level = TERRAIN.levels[i];
                if (level * TERRAIN.cell / TERRAIN.tilePx <= device * TERRAIN.slack) { return level; }
            }
            return TERRAIN.levels[TERRAIN.levels.length - 1];
        }

        // Where a tile is on screen: from its north-west to its south-east corner.
        function tileRect(level, x, y) {
            var west = x * TERRAIN.cell, east = (x + level) * TERRAIN.cell, south = y * TERRAIN.cell, north = (y + level) * TERRAIN.cell;
            var a = mode === 'town' ? townScreen(west, north) : toScreen(project(west, north));
            var b = mode === 'town' ? townScreen(east, south) : toScreen(project(east, south));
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

        function setBuilding(pending) {
            if (building.hidden === !pending) { return; }
            building.hidden = !pending;
        }

        // ---- Places ----

        // Towns that have buildings can open; their ground covers every door and the town's marker.
        function prepareTowns(entries) {
            return entries.filter(function (entry) { return entry.buildings.length > 0; }).map(function (entry) {
                var xs = [entry.x], ys = [entry.y];
                entry.buildings.forEach(function (building) {
                    xs.push(building.x);
                    ys.push(building.y);
                    building.doors.forEach(function (door) { xs.push(door[0]); ys.push(door[1]); });
                });
                return {
                    name: entry.name, capital: entry.capital, x: entry.x, y: entry.y, point: project(entry.x, entry.y),
                    // West to east, so Tab moves across the town.
                    buildings: entry.buildings.slice().sort(function (a, b) { return a.x - b.x || b.y - a.y; }),
                    box: {x0: Math.min.apply(null, xs) - TOWN_PAD, x1: Math.max.apply(null, xs) + TOWN_PAD,
                        y0: Math.min.apply(null, ys) - TOWN_PAD, y1: Math.max.apply(null, ys) + TOWN_PAD}
                };
            }).sort(function (a, b) {
                if (a.capital !== b.capital) { return a.capital ? -1 : 1; }
                return a.name < b.name ? -1 : (a.name > b.name ? 1 : 0);
            });
        }

        function townNamed(name) {
            for (var i = 0; i < towns.length; i++) { if (towns[i].name === name) { return towns[i]; } }
            return null;
        }

        function openTown(next) {
            if (!next) { return; }
            if (mode === 'world') { worldBefore = {s: view.s, ox: view.ox, oy: view.oy}; }
            mode = 'town';
            town = next;
            box = next.box;
            townItems = townNpcs();
            focusIndex = -1;
            hoverTarget = null;
            cardKey = '';
            renderChrome();
            fitView();
        }

        // Back to the world as it was before the town opened, with the town focused for the keyboard.
        function leaveTown() {
            if (mode !== 'town') { return; }
            var left = town;
            mode = 'world';
            town = null;
            box = null;
            townItems = [];
            hoverTarget = null;
            cardKey = '';
            if (worldBefore) {
                view.s = worldBefore.s;
                view.ox = worldBefore.ox;
                view.oy = worldBefore.oy;
            } else {
                view.s = fitScale * 4;
                view.ox = width / 2 - left.point.x * view.s;
                view.oy = height / 2 - left.point.y * view.s;
            }
            clampView();
            var entries = focusables();
            focusIndex = -1;
            for (var i = 0; i < entries.length; i++) {
                if (entries[i].town === left) { focusIndex = i; }
            }
            renderChrome();
            draw();
        }

        // The NPCs of the town view: those on its ground; an indoor one at the building whose door is nearest.
        function townNpcs() {
            var result = [];
            npcs.forEach(function (npc) {
                if (npc.pos.map !== shownWorld() || npc.pos.x < box.x0 || npc.pos.x > box.x1 || npc.pos.y < box.y0 || npc.pos.y > box.y1) { return; }
                var home = null, best = SNAP_UNITS;
                town.buildings.forEach(function (building) {
                    building.doors.concat([[building.x, building.y]]).forEach(function (door) {
                        var distance = Math.hypot(door[0] - npc.pos.x, door[1] - npc.pos.y);
                        if (distance < best) {
                            best = distance;
                            home = building;
                        }
                    });
                });
                // Outdoors, only an NPC right at a door counts as at the building.
                result.push({npc: npc, building: npc.pos.interior || best < SNAP_UNITS / 3 ? home : null});
            });
            return result;
        }

        // What Tab moves through: NPC pins and towns on the world map; buildings and NPCs in a town.
        function focusables() {
            if (mode === 'town') {
                var entries = town.buildings.map(function (building) { return {building: building}; });
                return entries.concat(townItems.map(function (item) { return {item: item, npc: item.npc}; }));
            }
            return placed.map(function (item) { return {item: item, npc: item.npc}; })
                .concat(towns.map(function (entry) { return {town: entry}; }));
        }

        // ---- Drawing ----

        // Places a label clear of earlier ones: right of its pin, then left, above, below. When none fits,
        // the label is left out.
        function placeLabel(text, x, y, r, font, color, taken) {
            context.font = font;
            var w = context.measureText(text).width, h = parseFloat(/(\d+(\.\d+)?)px/.exec(font)[1]) + 4;
            var tries = [[x + r + 5, y - h / 2], [x - r - 5 - w, y - h / 2], [x - w / 2, y - r - 4 - h], [x - w / 2, y + r + 4]];
            for (var i = 0; i < tries.length; i++) {
                var labelBox = {x: tries[i][0], y: tries[i][1], w: w, h: h};
                if (labelBox.x < 2 || labelBox.y < 2 || labelBox.x + w > width - 2 || labelBox.y + h > height - 2 || overlaps(labelBox, taken)) { continue; }
                taken.push(labelBox);
                context.textBaseline = 'middle';
                context.lineJoin = 'round';
                context.lineWidth = 4;
                context.strokeStyle = palette.halo;
                context.strokeText(text, labelBox.x, labelBox.y + h / 2);
                context.fillStyle = color;
                context.fillText(text, labelBox.x, labelBox.y + h / 2);
                return true;
            }
            return false;
        }

        function dot(x, y, r, fill) {
            context.beginPath();
            context.arc(x, y, r + 1.5, 0, Math.PI * 2);
            context.fillStyle = palette.halo;
            context.fill();
            context.beginPath();
            context.arc(x, y, r, 0, Math.PI * 2);
            context.fillStyle = fill;
            context.fill();
        }

        // Groups the placed NPCs by screen distance at the current zoom, in roster order.
        function buildGroups() {
            groups = [];
            placed.forEach(function (item) {
                var at = toScreen(item.point);
                var group = null;
                for (var i = 0; i < groups.length; i++) {
                    if (Math.abs(groups[i].x - at.x) < GROUP_PX && Math.abs(groups[i].y - at.y) < GROUP_PX) { group = groups[i]; break; }
                }
                if (group) {
                    group.items.push(item);
                } else {
                    groups.push({x: at.x, y: at.y, items: [item]});
                }
            });
            groups.forEach(function (group) { group.r = PIN_RADIUS + Math.min(3, group.items.length - 1); });
        }

        // Town view: one pin per NPC; those of one building fan out around it, starting above it.
        function buildTownGroups(items) {
            groups = [];
            var byBuilding = [];
            items.forEach(function (item) {
                if (!item.building) {
                    var at = townScreen(item.npc.pos.x, item.npc.pos.y);
                    groups.push({x: at.x, y: at.y, r: PIN_RADIUS, items: [item]});
                    return;
                }
                var entry = byBuilding.filter(function (other) { return other.building === item.building; })[0];
                if (!entry) {
                    entry = {building: item.building, items: []};
                    byBuilding.push(entry);
                }
                entry.items.push(item);
            });
            byBuilding.forEach(function (entry) {
                var at = townScreen(entry.building.x, entry.building.y), count = entry.items.length;
                entry.items.forEach(function (item, index) {
                    var angle = -Math.PI / 2 + (count > 1 ? index * Math.PI * 2 / count : 0);
                    var distance = count > 1 ? FAN_PX + Math.max(0, count - 6) * 2 : FAN_PX;
                    groups.push({x: at.x + Math.cos(angle) * distance, y: at.y + Math.sin(angle) * distance, r: PIN_RADIUS - 1, items: [item], anchor: at});
                });
            });
        }

        function groupOf(item) {
            for (var i = 0; i < groups.length; i++) {
                if (groups[i].items.indexOf(item) >= 0) { return groups[i]; }
            }
            return null;
        }

        function spotOf(entry) {
            for (var i = 0; i < spots.length; i++) {
                if ((entry.town && spots[i].town === entry.town) || (entry.building && spots[i].building === entry.building)) { return spots[i]; }
            }
            if (entry.town) {
                // A town hidden at this zoom still shows where the focus is.
                var at = toScreen(entry.town.point);
                return {x: at.x, y: at.y, r: 10, town: entry.town};
            }
            return null;
        }

        function drawPin(group) {
            var counts = {travel: 0, stay: 0, own: 0};
            group.items.forEach(function (item) { counts[item.npc.state] += 1; });
            var total = group.items.length, start = -Math.PI / 2;
            if (group.anchor) {
                // A fanned pin keeps a thin line to its building.
                context.beginPath();
                context.moveTo(group.anchor.x, group.anchor.y);
                context.lineTo(group.x, group.y);
                context.lineWidth = 1;
                context.strokeStyle = palette.gold;
                context.globalAlpha = 0.5;
                context.stroke();
                context.globalAlpha = 1;
            }
            context.beginPath();
            context.arc(group.x, group.y, group.r + 3, 0, Math.PI * 2);
            context.fillStyle = palette.halo;
            context.fill();
            ['travel', 'stay', 'own'].forEach(function (state) {
                if (!counts[state]) { return; }
                var end = start + Math.PI * 2 * counts[state] / total;
                context.beginPath();
                context.moveTo(group.x, group.y);
                context.arc(group.x, group.y, group.r, start, end);
                context.closePath();
                context.fillStyle = palette[state];
                context.fill();
                start = end;
            });
            context.beginPath();
            context.arc(group.x, group.y, group.r, 0, Math.PI * 2);
            context.lineWidth = 2;
            context.strokeStyle = palette.gold;
            context.stroke();
        }

        function labelOf(group) {
            var first = group.items[0].npc.name;
            return group.items.length > 1 ? first + ' +' + (group.items.length - 1) : first;
        }

        // Screen boxes of the NPC pins and of the notes in the corner, which labels keep a few pixels clear of.
        function pinBoxes() {
            var boxes = groups.map(function (group) { return {x: group.x - group.r - 5, y: group.y - group.r - 5, w: group.r * 2 + 10, h: group.r * 2 + 10}; });
            if (layers.offsetWidth > 0) { boxes.push({x: layers.offsetLeft - 4, y: layers.offsetTop - 4, w: layers.offsetWidth + 8, h: layers.offsetHeight + 8}); }
            return boxes;
        }

        // Moves a pin that would cover a capital or town marker to just above it, tied to it by a thin line,
        // so the marker's icon stays whole.
        function clearMarkers(markerSpots) {
            groups.forEach(function (group) {
                for (var i = 0; i < markerSpots.length; i++) {
                    var marker = markerSpots[i];
                    if (Math.hypot(group.x - marker.x, group.y - marker.y) >= marker.r + group.r + 3) { continue; }
                    group.x = marker.x;
                    group.y = marker.y - marker.r - group.r - 6;
                    group.anchor = {x: marker.x, y: marker.y - marker.r};
                    return;
                }
            });
        }

        function drawWorld() {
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
                var units = visibleUnits();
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
            spots = [];
            var labels = {capital: [], town: [], place: []};
            var markerSpots = [];
            var zoom = worldZoom();
            markers.forEach(function (marker) {
                if (!shown(marker.kind)) { return; }
                var at = toScreen(marker.point);
                if (at.x < -40 || at.y < -40 || at.x > width + 40 || at.y > height + 40) { return; }
                var r = 2.5;
                if (marker.kind === 'capital') { r = 5; } else if (marker.kind === 'town') { r = 3.5; }
                // An undiscovered place is drawn dimmed, with its name in the place colour.
                if (!marker.discovered) { context.globalAlpha = UNDISCOVERED_ALPHA; }
                // The game's own map icon, else CHIM's glyph for it; a marker without one, or a browser that cannot
                // draw either, keeps the dot.
                var iconR = marker.kind === 'capital' ? 8 : (marker.kind === 'town' ? 6.5 : 5.5);
                if (marker.iconType !== null && window.ChimPlaceIcons && window.ChimPlaceIcons.drawGame(context, at.x, at.y, iconR, marker.iconType)) {
                    r = iconR;
                } else if (marker.icon && window.ChimPlaceIcons.draw(context, at.x, at.y, iconR, marker.icon)) {
                    r = iconR;
                } else {
                    dot(at.x, at.y, r, marker.kind === 'place' ? palette.place : palette.gold);
                }
                context.globalAlpha = 1;
                if (marker.kind !== 'place') { markerSpots.push({x: at.x, y: at.y, r: r}); }
                if (marker.kind !== 'place' || zoom >= DETAIL.label) {
                    labels[marker.kind].push({text: marker.name, x: at.x, y: at.y, r: r, color: marker.discovered ? palette.text : palette.place});
                }
            });
            towns.forEach(function (entry) {
                if (!shown(entry.capital ? 'capital' : 'town')) { return; }
                var at = toScreen(entry.point);
                spots.push({x: at.x, y: at.y, r: 10, town: entry});
            });
            buildGroups();
            clearMarkers(markerSpots);
            groups.forEach(drawPin);
            // NPC names first, then capitals, towns and other places, each clear of the pins and earlier names.
            var taken = pinBoxes();
            groups.forEach(function (group) { placeLabel(labelOf(group), group.x, group.y, group.r, '600 13px "Segoe UI", sans-serif', palette.gold, taken); });
            labels.capital.forEach(function (label) { placeLabel(label.text, label.x, label.y, label.r, '600 14px "Segoe UI", sans-serif', label.color, taken); });
            labels.town.forEach(function (label) { placeLabel(label.text, label.x, label.y, label.r, '600 12px "Segoe UI", sans-serif', label.color, taken); });
            labels.place.forEach(function (label) { placeLabel(label.text, label.x, label.y, label.r, '12px "Segoe UI", sans-serif', label.color, taken); });
        }

        function drawTown() {
            var gradient = context.createLinearGradient(0, 0, 0, height);
            gradient.addColorStop(0, palette.groundTop);
            gradient.addColorStop(1, palette.groundBottom);
            context.fillStyle = gradient;
            context.fillRect(0, 0, width, height);
            spots = town.buildings.map(function (building) {
                var at = townScreen(building.x, building.y);
                return {x: at.x, y: at.y, r: BUILDING_PX + 4, building: building};
            });
            // The ground the buildings cover: their hull, pushed out a little.
            var ground = [];
            if (spots.length > 2) {
                var outline = hull(spots), middleX = 0, middleY = 0;
                outline.forEach(function (point) {
                    middleX += point.x / outline.length;
                    middleY += point.y / outline.length;
                });
                ground = outline.map(function (point) {
                    var dx = point.x - middleX, dy = point.y - middleY, grow = 1 + 30 / Math.max(1, Math.hypot(dx, dy));
                    return {x: middleX + dx * grow, y: middleY + dy * grow};
                });
            }
            var tracePath = function (points) {
                context.beginPath();
                points.forEach(function (point, index) {
                    if (index) {
                        context.lineTo(point.x, point.y);
                    } else {
                        context.moveTo(point.x, point.y);
                    }
                });
                context.closePath();
            };
            // The finest terrain, soft, under the diagram. The game keeps a flat dark patch under a walled
            // city; fading the ground the buildings cover hides it and keeps the buildings readable. The game's
            // own local map of the town, when saved, lies over the terrain instead and needs no fade.
            var pending = 0;
            var capture = townCapture();
            var captured = !!capture && capture.state === 'ready';
            if (terrainOn()) {
                pending = drawTerrain(visibleUnits(), TERRAIN.levels[TERRAIN.levels.length - 1], TERRAIN.townAlpha);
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
            // The ground's outline, dashed.
            if (ground.length) {
                tracePath(ground);
                context.globalAlpha = 0.07;
                context.fillStyle = palette.gold;
                context.fill();
                context.globalAlpha = 0.45;
                context.setLineDash([8, 6]);
                context.lineWidth = 2;
                context.strokeStyle = palette.gold;
                context.stroke();
                context.setLineDash([]);
                context.globalAlpha = 1;
            }
            spots.forEach(function (spot) {
                context.beginPath();
                if (context.roundRect) {
                    context.roundRect(spot.x - BUILDING_PX, spot.y - BUILDING_PX, BUILDING_PX * 2, BUILDING_PX * 2, 3);
                } else {
                    context.rect(spot.x - BUILDING_PX, spot.y - BUILDING_PX, BUILDING_PX * 2, BUILDING_PX * 2);
                }
                context.fillStyle = palette.building;
                context.fill();
                context.lineWidth = 1.5;
                context.strokeStyle = palette.gold;
                context.stroke();
            });
            buildTownGroups(townItems);
            groups.forEach(drawPin);
            // Names of buildings with roster NPCs first, then the NPCs, then the other buildings, each clear
            // of the pins, the buildings and earlier names.
            var taken = pinBoxes().concat(spots.map(function (spot) {
                return {x: spot.x - BUILDING_PX - 1, y: spot.y - BUILDING_PX - 1, w: BUILDING_PX * 2 + 2, h: BUILDING_PX * 2 + 2};
            }));
            var occupied = function (spot) { return townItems.some(function (item) { return item.building === spot.building; }); };
            // A building's name sits beside its own icon on a side its pins leave free; only when every side is
            // taken does an occupied building's name move out past its fanned pins.
            var buildingLabel = function (spot) {
                var font = '12.5px "Segoe UI", sans-serif';
                if (placeLabel(spot.building.name, spot.x, spot.y, BUILDING_PX, font, palette.text, taken)) { return; }
                if (occupied(spot)) { placeLabel(spot.building.name, spot.x, spot.y, FAN_PX + PIN_RADIUS, font, palette.text, taken); }
            };
            spots.filter(occupied).forEach(buildingLabel);
            groups.forEach(function (group) { placeLabel(group.items[0].npc.name, group.x, group.y, group.r, '600 12.5px "Segoe UI", sans-serif', palette.gold, taken); });
            spots.filter(function (spot) { return !occupied(spot); }).forEach(buildingLabel);
            drawCompass();
        }

        // ---- The game's local map ----

        // The open town's saved local map, loading its image the first time; null when there is none.
        function townCapture() {
            var capture = mode === 'town' && town ? localMaps[town.name] : null;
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
            var nw = townScreen(capture.nw[0], capture.nw[1]);
            var ne = townScreen(capture.ne[0], capture.ne[1]);
            var sw = townScreen(capture.sw[0], capture.sw[1]);
            context.save();
            context.globalAlpha = LOCALMAP.alpha;
            context.imageSmoothingEnabled = true;
            context.imageSmoothingQuality = 'high';
            context.transform((ne.x - nw.x) / capture.w, (ne.y - nw.y) / capture.w, (sw.x - nw.x) / capture.h, (sw.y - nw.y) / capture.h, nw.x, nw.y);
            context.drawImage(capture.img, 0, 0, capture.w, capture.h);
            context.restore();
        }

        function captureText(capture) {
            var text = 'From your last visit · ' + (capture.date || 'an earlier day');
            if (localNow.day - capture.day > LOCALMAP.staleDays) { text += ' · may be out of date'; }
            return text;
        }

        function setCaptureNote(capture) {
            var text = capture ? captureText(capture) : '';
            captureNote.hidden = !capture;
            if (captureNote.textContent !== text) { captureNote.textContent = text; }
        }

        function drawCompass() {
            context.save();
            context.translate(width - 34, 46);
            context.beginPath();
            context.moveTo(0, -20);
            context.lineTo(6, 0);
            context.lineTo(0, 20);
            context.lineTo(-6, 0);
            context.closePath();
            context.fillStyle = palette.halo;
            context.fill();
            context.lineWidth = 1.5;
            context.strokeStyle = palette.gold;
            context.stroke();
            context.beginPath();
            context.moveTo(0, -20);
            context.lineTo(6, 0);
            context.lineTo(-6, 0);
            context.closePath();
            context.fillStyle = palette.gold;
            context.fill();
            context.font = '600 12px "Segoe UI", sans-serif';
            context.textAlign = 'center';
            context.textBaseline = 'bottom';
            context.fillText('N', 0, -23);
            context.restore();
        }

        function draw() {
            if (!width || !height) { return; }
            context.setTransform(ratio, 0, 0, ratio, 0, 0);
            context.textAlign = 'left';
            context.fillStyle = palette.frame;
            context.fillRect(0, 0, width, height);
            if (mode === 'town') { drawTown(); } else { drawWorld(); }
            var entries = focusables();
            var focused = focusIndex >= 0 && focusIndex < entries.length && document.activeElement === canvas ? entries[focusIndex] : null;
            var target = null;
            if (focused) { target = focused.item ? groupOf(focused.item) : spotOf(focused); }
            if (target) {
                context.beginPath();
                context.arc(target.x, target.y, (target.r || PIN_RADIUS) + 6, 0, Math.PI * 2);
                context.lineWidth = 2;
                context.setLineDash([4, 3]);
                context.strokeStyle = palette.focus;
                context.stroke();
                context.setLineDash([]);
            }
            showCard(target || hoverTarget, target ? focused : null);
        }

        // ---- Card ----

        // The card of an NPC pin, a town or a building, beside it. It is rebuilt only when what it shows
        // changes, so a History button under the pointer stays the same button.
        function showCard(target, focused) {
            if (!target) {
                card.hidden = true;
                cardKey = '';
                return;
            }
            var key, fill;
            if (target.items) {
                var items = focused && focused.item && target.items.indexOf(focused.item) >= 0
                    ? [focused.item].concat(target.items.filter(function (item) { return item !== focused.item; })) : target.items;
                key = 'npc:' + items.map(function (item) { return item.npc.id; }).join(',');
                fill = function () {
                    var keys = '';
                    if (focused) { keys = onHistory ? 'Press Enter for the roster row, H for History' : 'Press Enter for the roster row'; }
                    fillCard(items, null, keys);
                };
            } else if (target.town) {
                var count = target.town.buildings.length;
                key = 'town:' + target.town.name;
                fill = function () {
                    fillCard([], {title: target.town.name, lines: [count + (count === 1 ? ' building' : ' buildings')]},
                        focused ? 'Press Enter to open its town map' : '');
                };
            } else {
                var inside = townItems.filter(function (item) { return item.building === target.building; });
                key = 'building:' + target.building.name + ':' + inside.map(function (item) { return item.npc.id; }).join(',');
                fill = function () {
                    var doors = target.building.doors.length;
                    var line = doors + (doors === 1 ? ' door' : ' doors') + (inside.length ? ' · ' + inside.length + ' on the roster here' : '');
                    fillCard(inside, {title: target.building.name, lines: [line]}, focused && inside.length ? 'Press Enter for their cards' : '');
                };
            }
            key += focused ? '|focus' : '';
            if (key !== cardKey || card.hidden) {
                cardKey = key;
                fill();
            }
            card.hidden = false;
            var cardWidth = card.offsetWidth, cardHeight = card.offsetHeight, r = target.r || PIN_RADIUS;
            var left = target.x + r + 12, top = target.y - cardHeight / 2;
            if (left + cardWidth > width - 8) { left = target.x - r - 12 - cardWidth; }
            card.style.left = Math.max(8, Math.min(width - cardWidth - 8, left)) + 'px';
            card.style.top = Math.max(8, Math.min(height - cardHeight - 8, top)) + 'px';
        }

        function fillCard(items, heading, keys) {
            card.textContent = '';
            if (heading) {
                var head = element('div', 'bgl-map-card-entry bgl-map-card-place');
                head.appendChild(element('strong', '', heading.title));
                heading.lines.forEach(function (line) { head.appendChild(element('span', '', line)); });
                card.appendChild(head);
            }
            items.slice(0, 4).forEach(function (item) {
                var npc = item.npc;
                var entry = element('div', 'bgl-map-card-entry');
                var title = element('strong');
                title.appendChild(element('span', 'bgl-map-key bgl-' + npc.state));
                title.appendChild(document.createTextNode(npc.name));
                entry.appendChild(title);
                var place = npc.place || 'Unknown place';
                if (npc.pos.interior) { place += npc.pos.cell && npc.pos.cell !== npc.place ? ' · indoors: ' + npc.pos.cell : ' · indoors'; }
                entry.appendChild(element('span', '', place));
                if (doing(npc)) { entry.appendChild(element('span', '', doing(npc))); }
                // As in the roster: the era and year ("4E 201") never break across lines.
                var seenText = 'No position yet';
                if (npc.seen && npc.seen.date) {
                    seenText = 'Last seen ' + npc.seen.date.replace(/(\d+E) (\d+)/, '$1 $2') + (npc.seen.time ? ', ' + npc.seen.time : '');
                }
                entry.appendChild(element('small', '', seenText));
                if (onHistory) {
                    var history = element('button', 'btn-action bgl-map-card-history', 'History');
                    history.type = 'button';
                    history.tabIndex = -1;
                    history.title = 'Show what ' + npc.name + ' thought, wrote and did';
                    history.addEventListener('click', function () { onHistory(npc.id); });
                    entry.appendChild(history);
                }
                card.appendChild(entry);
            });
            if (items.length > 4) { card.appendChild(element('small', '', 'And ' + (items.length - 4) + ' more')); }
            if (keys) { card.appendChild(element('small', 'bgl-map-card-keys', keys)); }
        }

        // Whether a canvas point lies over the hovered target, its card or the gap between them, so the
        // pointer can reach the card's buttons.
        function nearCard(x, y) {
            if (!hoverTarget || card.hidden) { return false; }
            var r = hoverTarget.r || PIN_RADIUS;
            var left = Math.min(hoverTarget.x - r, card.offsetLeft) - 4;
            var right = Math.max(hoverTarget.x + r, card.offsetLeft + card.offsetWidth) + 4;
            var top = Math.min(hoverTarget.y - r, card.offsetTop) - 4;
            var bottom = Math.max(hoverTarget.y + r, card.offsetTop + card.offsetHeight) + 4;
            return x >= left && x <= right && y >= top && y <= bottom;
        }

        // ---- List beside the map ----

        function renderList() {
            list.textContent = '';
            var hidden = 0;
            npcs.forEach(function (npc) {
                var item = placed.filter(function (entry) { return entry.npc === npc; })[0] || null;
                var otherMap = npc.pos.map !== shownWorld() ? mapOfWorld(npc.pos.map) : null;
                var reason = notDrawn(npc, item, otherMap);
                if (reason) { hidden += 1; }
                var row = element('li');
                var button = element('button', 'bgl-map-entry');
                button.type = 'button';
                button.appendChild(element('span', 'bgl-map-key bgl-' + npc.state));
                var text = element('span', 'bgl-map-entry-text');
                text.appendChild(element('strong', '', npc.name));
                text.appendChild(element('small', '', (npc.place || 'Unknown place') + (npc.pos.interior ? ' · indoors' : '')));
                if (reason) { text.appendChild(element('small', 'bgl-map-off', reason)); }
                button.appendChild(text);
                button.title = otherMap ? 'Show ' + npc.name + ' on the map of ' + otherMap.name
                    : (reason ? 'Open ' + npc.name + ' in the roster' : 'Show ' + npc.name + ' on the map');
                button.addEventListener('click', function () {
                    if (otherMap) {
                        // The NPC's map opens, then its pin.
                        pickedMap = true;
                        setMap(otherMap);
                        var found = placed.filter(function (entry) { return entry.npc.id === npc.id; })[0];
                        if (found) { centreOn(found); }
                    } else if (item) {
                        centreOn(item);
                    } else {
                        onOpen(npc.id);
                    }
                });
                row.appendChild(button);
                list.appendChild(row);
            });
            hiddenNote.textContent = hidden > 0 ? hidden + ' of ' + npcs.length + ' not on this map.' : '';
            if (npcs.length === 0) { list.appendChild(element('li', 'bgl-map-note', 'No NPCs yet. Look at an NPC, then press Enrol.')); }
        }

        // Shows the NPC and focuses its pin: in the open town when it is there, else on the world map at
        // three times the fitted zoom or more.
        function centreOn(item) {
            if (mode === 'town') {
                var inTown = focusables();
                for (var i = 0; i < inTown.length; i++) {
                    if (inTown[i].npc === item.npc) {
                        focusIndex = i;
                        reveal(inTown[i]);
                        canvas.focus();
                        draw();
                        return;
                    }
                }
                leaveTown();
            }
            view.s = Math.max(view.s, fitScale * 3);
            clampView();
            view.ox = width / 2 - item.point.x * view.s;
            view.oy = height / 2 - item.point.y * view.s;
            clampView();
            focusIndex = placed.indexOf(item);
            canvas.focus();
            draw();
        }

        // Keeps the focused entry on screen, panning only when it is not. A town that is hidden at the
        // current zoom brings the zoom up to where towns show.
        function reveal(entry) {
            if (mode === 'town') {
                var x = entry.building ? entry.building.x : entry.npc.pos.x, y = entry.building ? entry.building.y : entry.npc.pos.y;
                var at = townScreen(x, y);
                if (at.x < 24 || at.y < 24 || at.x > width - 24 || at.y > height - 24) {
                    tview.ox += width / 2 - at.x;
                    tview.oy += height / 2 - at.y;
                    clampTown();
                }
                return;
            }
            var point = entry.item ? entry.item.point : entry.town.point;
            if (entry.town && !entry.town.capital && worldZoom() < DETAIL.town) {
                var before = toScreen(point);
                view.s = fitScale * DETAIL.town;
                clampView();
                view.ox = before.x - point.x * view.s;
                view.oy = before.y - point.y * view.s;
                clampView();
            }
            var screen = toScreen(point);
            if (screen.x < 24 || screen.y < 24 || screen.x > width - 24 || screen.y > height - 24) {
                view.ox += width / 2 - screen.x;
                view.oy += height / 2 - screen.y;
                clampView();
            }
        }

        // NPC pins first, then the towns or buildings under the point.
        function hitTest(x, y) {
            var i;
            for (i = groups.length - 1; i >= 0; i--) {
                if (Math.hypot(groups[i].x - x, groups[i].y - y) <= groups[i].r + 5) { return groups[i]; }
            }
            for (i = spots.length - 1; i >= 0; i--) {
                if (Math.hypot(spots[i].x - x, spots[i].y - y) <= spots[i].r) { return spots[i]; }
            }
            return null;
        }

        // The town with buildings whose marker is nearest a screen point, within OPEN_TOWN_PX.
        function townNear(x, y) {
            var best = null, distance = OPEN_TOWN_PX;
            towns.forEach(function (entry) {
                var at = toScreen(entry.point), d = Math.hypot(at.x - x, at.y - y);
                if (d < distance) {
                    distance = d;
                    best = entry;
                }
            });
            return best;
        }

        function pointer(event) {
            var rect = canvas.getBoundingClientRect();
            return {x: event.clientX - rect.left, y: event.clientY - rect.top};
        }

        // ---- Input ----

        canvas.addEventListener('wheel', function (event) {
            event.preventDefault();
            var at = pointer(event);
            var factor = Math.pow(ZOOM_STEP, -event.deltaY / 100);
            if (mode === 'world' && factor > 1 && view.s >= fitScale * MAX_ZOOM * 0.999) {
                // Past the closest zoom: the local map of the town under the cursor.
                openTown(townNear(at.x, at.y));
                return;
            }
            if (mode === 'town' && factor < 1 && tview.s <= tview.fit * TOWN_MIN * 1.001) {
                leaveTown();
                return;
            }
            zoomAt(factor, at.x, at.y);
        }, {passive: false});
        canvas.addEventListener('pointerdown', function (event) {
            if (event.button !== 0) { return; }
            var at = pointer(event);
            var current = mode === 'town' ? tview : view;
            drag = {x: at.x, y: at.y, ox: current.ox, oy: current.oy, moved: false, id: event.pointerId};
            if (canvas.setPointerCapture) { canvas.setPointerCapture(event.pointerId); }
        });
        canvas.addEventListener('pointermove', function (event) {
            var at = pointer(event);
            if (drag) {
                if (!drag.moved && Math.hypot(at.x - drag.x, at.y - drag.y) > 4) { drag.moved = true; }
                if (drag.moved) {
                    var current = mode === 'town' ? tview : view;
                    current.ox = drag.ox + at.x - drag.x;
                    current.oy = drag.oy + at.y - drag.y;
                    if (mode === 'town') { clampTown(); } else { clampView(); }
                    hoverTarget = null;
                    canvas.classList.add('is-dragging');
                    draw();
                    return;
                }
            }
            var target = hitTest(at.x, at.y);
            canvas.classList.toggle('is-over-pin', !!target);
            if (!target && nearCard(at.x, at.y)) { return; }
            if (target !== hoverTarget) {
                hoverTarget = target;
                draw();
            }
        });
        function endDrag(event) {
            if (!drag) { return; }
            var moved = drag.moved;
            drag = null;
            canvas.classList.remove('is-dragging');
            if (moved || event.type === 'pointercancel') { return; }
            var target = hitTest(pointer(event).x, pointer(event).y);
            if (!target) { return; }
            if (target.town) {
                openTown(target.town);
                return;
            }
            if (!target.items) { return; }
            // A shared pin zooms in to split it; at the closest zoom, or for one NPC, it opens the first.
            if (mode === 'world' && target.items.length > 1 && view.s < fitScale * MAX_ZOOM) {
                zoomAt(2, target.x, target.y);
                return;
            }
            onOpen(target.items[0].npc.id);
        }
        canvas.addEventListener('pointerup', endDrag);
        canvas.addEventListener('pointercancel', endDrag);
        canvas.addEventListener('pointerleave', function (event) {
            if (event.relatedTarget && card.contains(event.relatedTarget)) { return; }
            if (!drag && hoverTarget) {
                hoverTarget = null;
                draw();
            }
        });
        card.addEventListener('pointerleave', function (event) {
            if (event.relatedTarget === canvas || !hoverTarget) { return; }
            hoverTarget = null;
            draw();
        });
        canvas.addEventListener('focus', function () { draw(); });
        canvas.addEventListener('blur', function () { draw(); });
        canvas.addEventListener('keydown', function (event) {
            var key = event.key;
            var entries = focusables();
            var focused = focusIndex >= 0 && focusIndex < entries.length ? entries[focusIndex] : null;
            if (key === 'ArrowLeft' || key === 'ArrowRight' || key === 'ArrowUp' || key === 'ArrowDown') {
                event.preventDefault();
                var dx = 0, dy = 0;
                if (key === 'ArrowLeft') { dx = PAN_STEP; } else if (key === 'ArrowRight') { dx = -PAN_STEP; }
                if (key === 'ArrowUp') { dy = PAN_STEP; } else if (key === 'ArrowDown') { dy = -PAN_STEP; }
                panBy(dx, dy);
            } else if (key === '+' || key === '=' || key === 'Add') {
                event.preventDefault();
                zoomAt(ZOOM_STEP, width / 2, height / 2);
            } else if (key === '-' || key === '_' || key === 'Subtract') {
                event.preventDefault();
                zoomAt(1 / ZOOM_STEP, width / 2, height / 2);
            } else if (key === 'Home') {
                event.preventDefault();
                fitView();
            } else if ((key === 'Backspace' || key === 'Escape' || event.keyCode === 27) && mode === 'town') {
                // Back to the world; Escape on the world map still closes the page.
                event.preventDefault();
                event.stopPropagation();
                leaveTown();
            } else if (key === 'Tab' && entries.length > 0) {
                // Tab moves through the entries; past the last (or before the first) it leaves the map.
                var nextIndex = focusIndex + (event.shiftKey ? -1 : 1);
                if (focusIndex < 0 && event.shiftKey) { nextIndex = entries.length - 1; }
                if (nextIndex < 0 || nextIndex >= entries.length) {
                    focusIndex = -1;
                    draw();
                    return;
                }
                event.preventDefault();
                focusIndex = nextIndex;
                reveal(entries[focusIndex]);
                draw();
            } else if (key === 'Enter' && focused) {
                event.preventDefault();
                if (focused.town) {
                    openTown(focused.town);
                } else if (focused.building) {
                    // A building's NPCs: the focus moves to the first of them, which shows their card.
                    for (var i = 0; i < entries.length; i++) {
                        if (entries[i].item && entries[i].item.building === focused.building) {
                            focusIndex = i;
                            draw();
                            return;
                        }
                    }
                } else {
                    onOpen(focused.npc.id);
                }
            } else if ((key === 'h' || key === 'H') && focused && focused.npc && onHistory) {
                event.preventDefault();
                onHistory(focused.npc.id);
            }
        });
        crumbWorld.addEventListener('click', function () {
            leaveTown();
            canvas.focus();
        });
        zoomIn.addEventListener('click', function () { zoomAt(ZOOM_STEP, width / 2, height / 2); });
        zoomOut.addEventListener('click', function () {
            if (mode === 'town' && tview.s <= tview.fit * TOWN_MIN * 1.001) {
                leaveTown();
                return;
            }
            zoomAt(1 / ZOOM_STEP, width / 2, height / 2);
        });
        fit.addEventListener('click', fitView);
        if (typeof ResizeObserver === 'function') {
            new ResizeObserver(function () {
                if (!section.hidden && measure()) {
                    if (mode === 'town') { clampTown(); } else { clampView(); }
                    draw();
                }
            }).observe(frame);
        }

        // ---- Maps ----

        function shownWorld() {
            return shownMap ? shownMap.world : SKYRIM_WORLD;
        }

        function mapOfWorld(world) {
            for (var i = 0; i < maps.length; i++) { if (maps[i].world === world) { return maps[i]; } }
            return null;
        }

        // The NPCs drawn on the map shown, at their projected points.
        function placeNpcs() {
            placed = [];
            npcs.forEach(function (npc) {
                if (npc.pos.map !== shownWorld()) { return; }
                var point = project(npc.pos.x, npc.pos.y);
                if (point.x >= 0 && point.x <= MAP.width && point.y >= 0 && point.y <= MAP.height) {
                    placed.push({npc: npc, point: point});
                }
            });
        }

        // Every marker and town of the map shown, discovered or not; a place without a map field is Skyrim's.
        function placePlaces() {
            var order = {place: 0, town: 1, capital: 2};
            var world = shownWorld();
            var here = function (entry) { return (entry.map || SKYRIM_WORLD) === world; };
            if (!allPlaces) {
                markers = [];
                towns = [];
                return;
            }
            markers = allPlaces.markers.filter(here).map(function (marker) {
                var icon = window.ChimPlaceIcons && typeof marker.icon === 'number' ? window.ChimPlaceIcons.kindOfMarker(marker.icon) : null;
                return {name: marker.name, kind: marker.kind, icon: icon, iconType: typeof marker.icon === 'number' ? marker.icon : null,
                    discovered: marker.discovered, point: project(marker.x, marker.y)};
            }).filter(function (marker) {
                return marker.point.x >= 0 && marker.point.x <= MAP.width && marker.point.y >= 0 && marker.point.y <= MAP.height;
            }).sort(function (a, b) {
                // Capitals are drawn last, so their pins sit on top.
                return order[a.kind] - order[b.kind];
            });
            towns = prepareTowns(allPlaces.towns.filter(here));
        }

        // Shows another map: its frame, terrain grid and places, at the fitted zoom.
        function setMap(next) {
            if (!next || (shownMap && shownMap.world === next.world && shownMap.id === next.id)) { return; }
            shownMap = next;
            crumbMaps.value = next.id;
            var frameBox = SKYRIM_FRAME;
            var cells = next.cells;
            if (next.world !== SKYRIM_WORLD && cells) {
                var xMin = cells.x0 * TERRAIN.cell, xMax = (cells.x1 + 1) * TERRAIN.cell;
                var yMin = cells.y0 * TERRAIN.cell, yMax = (cells.y1 + 1) * TERRAIN.cell;
                frameBox = {width: 1950, height: Math.max(200, Math.round(1950 * (yMax - yMin) / (xMax - xMin))), xMin: xMin, xMax: xMax, yMin: yMin, yMax: yMax};
            }
            MAP.width = frameBox.width;
            MAP.height = frameBox.height;
            MAP.xMin = frameBox.xMin;
            MAP.xMax = frameBox.xMax;
            MAP.yMin = frameBox.yMin;
            MAP.yMax = frameBox.yMax;
            TERRAIN.levels = Array.isArray(next.levels) && next.levels.length ? next.levels.slice().sort(function (a, b) { return b - a; }) : [32, 16, 8, 4];
            TERRAIN.minCell = cells ? cells.x0 : -96;
            TERRAIN.maxCell = cells ? cells.x1 + 1 : 96;
            TERRAIN.minCellY = cells ? cells.y0 : -96;
            TERRAIN.maxCellY = cells ? cells.y1 + 1 : 96;
            TERRAIN.gridX = next.grid ? next.grid.x0 : 0;
            TERRAIN.gridY = next.grid ? next.grid.y0 : 0;
            // Tiles belong to one worldspace; the new map asks for its own.
            terrain = {};
            mode = 'world';
            town = null;
            box = null;
            townItems = [];
            worldBefore = null;
            focusIndex = -1;
            hoverTarget = null;
            cardKey = '';
            card.hidden = true;
            placePlaces();
            placeNpcs();
            renderList();
            renderChrome();
            fitted = false;
            if (width > 0 && !section.hidden) { fitView(); }
        }

        // The map where most NPCs are, else Skyrim's, else the first.
        function busiestMap() {
            var best = null, bestCount = 0;
            maps.forEach(function (entry) {
                var count = npcs.filter(function (npc) { return npc.pos.map === entry.world; }).length;
                if (count > bestCount) {
                    best = entry;
                    bestCount = count;
                }
            });
            return best || mapOfWorld(SKYRIM_WORLD) || maps[0] || null;
        }

        crumbMaps.addEventListener('change', function () {
            for (var i = 0; i < maps.length; i++) {
                if (maps[i].id === crumbMaps.value) {
                    pickedMap = true;
                    setMap(maps[i]);
                    canvas.focus();
                    return;
                }
            }
        });

        var api = {
            // Replaces the NPCs. The view keeps its zoom, pan and open town across a refresh. Until the player
            // picks a map, the map shown follows the NPCs: the one where most of them are.
            setNpcs: function (rows) {
                npcs = rows.slice();
                if (!pickedMap && maps.length > 1) {
                    var busiest = busiestMap();
                    if (busiest && (!shownMap || busiest.world !== shownMap.world)) {
                        setMap(busiest);
                        return;
                    }
                }
                placeNpcs();
                if (mode === 'town') { townItems = townNpcs(); }
                focusIndex = -1;
                hoverTarget = null;
                renderList();
                draw();
            },
            // The registry's maps for this opening: [{id, name, world, cells, levels, grid, regions}], already
            // checked by background_life.js. The map shown stays when it is still offered.
            setMaps: function (list) {
                maps = list.slice();
                crumbMaps.textContent = '';
                maps.forEach(function (entry) {
                    var option = element('option', '', entry.name);
                    option.value = entry.id;
                    crumbMaps.appendChild(option);
                });
                var keep = shownMap ? maps.filter(function (entry) { return entry.id === shownMap.id; })[0] : null;
                var next = keep || busiestMap();
                if (next && next !== keep) {
                    setMap(next);
                } else if (keep) {
                    // Still the same map: only its entry (name, cells) may be new.
                    shownMap = keep;
                    crumbMaps.value = keep.id;
                    renderList();
                    renderChrome();
                }
            },
            // For checks: the maps offered and the one shown.
            mapState: function () {
                return {maps: maps.map(function (entry) { return entry.id; }), shown: shownMap ? shownMap.id : null, world: shownWorld()};
            },
            // Replaces the places: {markers: [{name, kind, x, y, discovered}], towns: [{name, capital, discovered, x, y,
            // buildings: [{name, x, y, doors}]}]}. Every place is kept; a town that is gone from the new list
            // takes its local map with it, and an open one goes back to the world.
            setPlaces: function (places) {
                allPlaces = places;
                placePlaces();
                if (mode === 'town') {
                    var same = townNamed(town.name);
                    if (same) {
                        town = same;
                        box = same.box;
                        townItems = townNpcs();
                    } else {
                        leaveTown();
                    }
                }
                focusIndex = -1;
                hoverTarget = null;
                renderChrome();
                draw();
            },
            // Called when the tab is shown: the frame has a size only once it is visible.
            show: function () {
                readPalette();
                measure();
                if (!fitted) {
                    fitView();
                } else {
                    if (mode === 'town') { clampTown(); } else { clampView(); }
                    draw();
                }
            },
            // A new opening: no NPCs and the world map. The places stay; they come from the game, not the save.
            // The maps come again with the opening, and until the player picks one the NPCs choose it again.
            clear: function () {
                pickedMap = false;
                npcs = [];
                placed = [];
                groups = [];
                spots = [];
                focusIndex = -1;
                hoverTarget = null;
                fitted = false;
                mode = 'world';
                town = null;
                box = null;
                townItems = [];
                worldBefore = null;
                // Loaded and missing tiles stay; tiles still unanswered are asked for again, since native code
                // sends tiles only to an open page and answers known ones from its cache at once.
                Object.keys(terrain).forEach(function (key) {
                    var state = terrain[key].state;
                    if (state === 'wanted' || state === 'asked' || state === 'failed') { delete terrain[key]; }
                });
                renderChrome();
                list.textContent = '';
                hiddenNote.textContent = '';
                card.hidden = true;
                cardKey = '';
                draw();
            },
            // Where an NPC's pin is on the canvas, in CSS pixels, or null: for checks of the projection.
            screenOf: function (id) {
                for (var i = 0; i < groups.length; i++) {
                    for (var j = 0; j < groups[i].items.length; j++) {
                        if (groups[i].items[j].npc.id === id) { return {x: groups[i].x, y: groups[i].y}; }
                    }
                }
                return null;
            },
            // For checks: opens a town by name, zooms the world map to a game position, reads the view.
            openTown: function (name) {
                var found = townNamed(name);
                openTown(found);
                return !!found;
            },
            zoomTo: function (x, y, zoom) {
                leaveTown();
                view.s = fitScale * zoom;
                clampView();
                var point = project(x, y);
                view.ox = width / 2 - point.x * view.s;
                view.oy = height / 2 - point.y * view.s;
                clampView();
                draw();
            },
            state: function () {
                return {mode: mode, town: town ? town.name : null, zoom: mode === 'town' ? tview.s / tview.fit : worldZoom(), focus: focusIndex,
                    towns: towns.map(function (entry) { return entry.name + ' (' + entry.buildings.length + ')'; }), markers: markers.length};
            },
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
            // The game's local maps from native code, already checked by background_life.js: [{town, src, nw, ne,
            // sw, w, h, day, date}] and the game's {day, date} now. An image already loaded for the same file is kept.
            // The game's own map icons ({type: svg}); each one is drawn as soon as it has loaded.
            setMapIcons: function (icons) {
                if (window.ChimPlaceIcons) { window.ChimPlaceIcons.setGame(icons, redraw); }
                redraw();
            },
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
                var capture = mode === 'town' && town ? localMaps[town.name] : null;
                return {town: town ? town.name : null, capture: capture ? capture.state : 'none', note: captureNote.hidden ? '' : captureNote.textContent,
                    count: Object.keys(localMaps).length};
            },
            // For checks: whether terrain is built, the level the view uses and the tiles by state.
            terrainState: function () {
                var counts = {};
                Object.keys(terrain).forEach(function (key) { counts[terrain[key].state] = (counts[terrain[key].state] || 0) + 1; });
                var units = width && height && (mode === 'world' || box) ? visibleUnits() : null;
                return {enabled: !!onTerrain, level: units ? (mode === 'town' ? 4 : terrainLevel(units.perPx)) : null, tiles: counts};
            }
        };
        // Kept on the section for checks of the projection; nothing in the page reads it.
        section.chimBglMap = api;
        return api;
    }

    window.ChimBglMap = {create: create, project: project, MAP: MAP, TERRAIN_SRC: TERRAIN_SRC, LOCALMAP_SRC: LOCALMAP_SRC};
}());
