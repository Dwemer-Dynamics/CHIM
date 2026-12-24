/* Background Life map: a Canvas 2D map of one worldspace (Skyrim, Solstheim or a mod's) drawn only from the location catalog (GET /bgl/map) and the roster's
   positions. chim ships no map image. The ground is the land the catalogued places cover, tinted by hold; the hold
   borders fall halfway between places of different holds.
   Views follow the camera, like a web map: Skyrim, a hold, a town (its buildings at their doors). Clicking a hold or
   town opens it; clicking a building selects it, so the panel shows who is there. The breadcrumb, Escape or Backspace
   step back out. Wheel or pinch zooms around the pointer, dragging pans, the arrow keys pan and + and - zoom when the
   map has focus. Interiors are not drawn: an NPC indoors stands at its building's door.
   In a town, only a building with an outdoor position of its own is drawn, where it stands; the panel lists the rest.
   Colours, zoom levels and pin grouping follow the in-game Background Life map (CHIM bgl_map.js): travelling
   orange, kept by Background Life blue, own routine grey; NPCs close together share one pin.
   Where the player's own terrain tiles were imported (bin/bgl-map-import.php), the game's hill-shaded ground lies under
   the hold tints, as on the in-game map; without them the map is drawn from the catalog alone.
   Each map says its cell bounds, tile levels and whether it has holds (GET /bgl/maps); a map without holds is drawn
   untinted, under a faint cell grid when it has no terrain, and its breadcrumb starts at the map.
   window.ChimBglMap.create(host, {map, maps, onMap, places, terrain, tileUrl, apiRoot, onSelect}) returns {setNpcs, select, focusNpc, openPlace, setFilter,
   destroy}. places are bgl/map rows; npcs are {id, name, state, x, y, locationId, doing, route} with x and y null when
   the NPC is not on this map, and route the [[x, y], ...] line of a travel's navmesh route (or null): the part still
   ahead of the NPC is drawn as a dashed line behind its pin. maps lists [{id, name}] for the switcher; onMap(id) is called when another is picked. onSelect receives {kind: 'npc'|'group'|'place'|'trip', ...} or null.
   setTrips(list) (optional; Home never calls it) draws scheduled trips in purple: {id, name, label, phase: 'upcoming'|'travel'|'activity',
   toId (the destination's location id), from {x, y}|null, to {x, y}, at {x, y, pin?}|null (the NPC's pin, when it has one here; pin: true draws a small purple dot there, for a seen position of an NPC off the roster), route [[x, y], ...]|null}. A trip under way is a
   dashed line along its cached route (else straight from its last stop), a coming one a faint dotted line, and the destination a ring
   (filled while the NPC is there). focusTrip(id) centres its destination. */
(() => {
    'use strict';
    // Tamriel's frame when the catalog has nothing placed yet (the in-game map's MAP constant).
    const DEFAULT_BOUNDS = {x0: -225242, x1: 217068, y0: -164195, y1: 204675};
    const PAD_UNITS = 20000;
    // Land: every placed location claims ground within LAND_UNITS, blurred into a coast.
    const LAND_UNITS = 15000;
    const LAND_PX = 760;
    // Multiples of the fitted zoom: hold names until HOLD_NAMES; towns from TOWN_MARKS, other places from PLACE_MARKS and
    // their names from PLACE_NAMES; a hold is the view from HOLD_VIEW; a town opens its buildings from TOWN_VIEW.
    const ZOOM = {holdNames: 3.2, townMarks: 1.3, townNames: 2.2, placeMarks: 4, placeNames: 7, holdView: 1.8, townView: 26, max: 90};
    const GROUP_PX = 14;
    // A building belongs to the town view within this many units of the median of the town's buildings (Whiterun's
    // Dragonsreach is about 9,500 from it; its farms and the meadery, 12,000 and more).
    const TOWN_UNITS = 11000;
    const PIN = 7;
    const STATE_COLOURS = {travel: '#f27c11', stay: '#50aaff', own: '#c9ccd1'};
    // Scheduled trips (setTrips), apart from Background Life's own travel.
    const TRIP_COLOUR = '#b48cff';
    // A destination ring's radius: outside a city icon (11 plus its 13.5 outer ring), so the icon stays visible inside it.
    const TRIP_RING = 17;
    const HOLD_TINTS = ['#5b7397', '#5f8270', '#7f8a99', '#93a6bd', '#93714f', '#a6924f', '#875f78', '#4f8455', '#a86d3a', '#6f6a9a', '#7a8f4a', '#9a5f5f'];
    // Terrain tiles from the player's own game (bgl/map terrain, served by bgl/map-tile): level L covers L x L cells of
    // 4096 units in 256 pixels, named after its south-west cell. A level is used while its pixels are at most 1.5 times
    // larger than the screen's; coarser tiles stand in while finer ones load.
    const TERRAIN = {cell: 4096, px: 256, levels: [32, 16, 8, 4], slack: 1.5, loading: 12};
    // Skyrim's cells, for a page that gives no map.
    const SKYRIM_MAP = {id: 'skyrim', name: 'Skyrim', cells: {x0: -96, y0: -96, x1: 95, y1: 95}, levels: [32, 16, 8, 4], regions: 'holds'};
    // Place icons: chim's own glyphs, shared with the Locations page (place-icons.js).
    const {FAMILIES, KINDS, kindOf, kindOfMarker, gameImage} = window.ChimPlaceIcons;
    const GLYPHS = new Map(KINDS.map(kind => [kind, new Path2D(kind.path)]));
    // Draws a place's icon: the game's own map icon when the place's map marker has one (drawn from the player's
    // map.swf), else a dark disc ringed in its family colour with CHIM's glyph inside.
    const drawIcon = (context, x, y, r, kind, highlight, mapIcon = null) => {
        const image = Number.isInteger(mapIcon) ? gameImage(mapIcon) : null;
        if (image) {
            const height = r * 2.4, width = image.naturalHeight > 0 ? height * image.naturalWidth / image.naturalHeight : height;
            context.save();
            if (highlight) { context.beginPath(); context.arc(x, y, r + 2, 0, Math.PI * 2); context.lineWidth = 2; context.strokeStyle = '#fff'; context.stroke(); }
            context.drawImage(image, x - width / 2, y - height / 2, width, height);
            context.restore();
            return;
        }
        const colour = FAMILIES[kind.family];
        context.save();
        context.beginPath(); context.arc(x, y, r, 0, Math.PI * 2);
        context.fillStyle = 'rgba(12, 14, 18, 0.88)'; context.fill();
        context.lineWidth = highlight ? 2 : 1.2; context.strokeStyle = highlight ? '#fff' : colour; context.stroke();
        if (kind.key === 'city') { context.beginPath(); context.arc(x, y, r + 2.5, 0, Math.PI * 2); context.lineWidth = 1; context.strokeStyle = colour; context.stroke(); }
        const s = r * 1.25 / 16;
        context.translate(x - 8 * s, y - 8 * s); context.scale(s, s);
        context.lineCap = 'round'; context.lineJoin = 'round'; context.lineWidth = 1.6;
        if (kind.fill) { context.fillStyle = colour; context.fill(GLYPHS.get(kind)); } else { context.strokeStyle = colour; context.stroke(GLYPHS.get(kind)); }
        context.restore();
    };
    const reducedMotion = () => window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const create = (host, options) => {
        const onSelect = options.onSelect || (() => {});
        const map = options.map && options.map.cells ? options.map : SKYRIM_MAP;
        const cells = map.cells, withHolds = map.regions === 'holds';
        const levels = TERRAIN.levels.filter(level => !Array.isArray(map.levels) || !map.levels.length || map.levels.includes(level));
        const maps = Array.isArray(options.maps) ? options.maps.filter(m => m && typeof m.id === 'string') : [];
        // A map without holds is small and has few towns, so every place shows from the fitted view, named a little closer.
        const marks = withHolds ? ZOOM : {...ZOOM, placeMarks: 1, placeNames: 1.8};
        // ---- Catalog
        const places = (Array.isArray(options.places) ? options.places : []).filter(p => p && Number.isInteger(p.id) && typeof p.name === 'string').map(p => ({
            ...p, labels: Array.isArray(p.tags) ? p.tags.map(String) : [], tags: Array.isArray(p.tags) ? p.tags.map(t => String(t).toLowerCase()) : [],
            placed: Number.isFinite(p.x) && Number.isFinite(p.y),
        }));
        const byId = new Map(places.map(p => [p.id, p]));
        // The game's own map icon when the place's map marker sent one, else the icon its types give.
        for (const p of places) p.kind = (Number.isInteger(p.map_icon) && kindOfMarker(p.map_icon)) || kindOf(p.tags);
        const has = (p, tag) => p.tags.includes(tag);
        const isHold = p => p.hold === p.id;
        const isTown = p => !isHold(p) && (has(p, 'city') || has(p, 'town') || has(p, 'settlement'));
        const kids = new Map();
        for (const p of places) if (p.parent !== null && byId.has(p.parent) && p.parent !== p.id) (kids.get(p.parent) || kids.set(p.parent, []).get(p.parent)).push(p);
        const childrenOf = id => kids.get(id) || [];
        // The places inside a town at any depth (Solitude files most houses under sub-locations also named Solitude),
        // without other towns and without those sub-locations named like the town.
        const buildingsOf = town => {
            const found = [], stack = [...childrenOf(town.id)], visited = new Set([town.id]);
            while (stack.length && found.length < 400) {
                const p = stack.pop();
                if (visited.has(p.id) || isHold(p) || isTown(p)) continue;
                visited.add(p.id);
                if (p.name !== town.name) found.push(p);
                stack.push(...childrenOf(p.id));
            }
            return found.sort((a, b) => a.name.localeCompare(b.name));
        };
        const holds = places.filter(isHold).sort((a, b) => a.name.localeCompare(b.name));
        const towns = places.filter(p => isTown(p) && p.placed);
        const townOf = p => { for (let c = p, n = 0; c && n < 12; c = byId.get(c.parent), n++) if (isTown(c)) return c; return null; };
        const holdOf = p => p && p.hold !== null && byId.has(p.hold) ? byId.get(p.hold) : null;
        // A hold named like its capital (Whiterun) reads "Whiterun Hold"; Winterhold already says it.
        const holdName = h => !/hold$/i.test(h.name) && towns.some(t => t.hold === h.id && t.name === h.name) ? h.name + ' Hold' : h.name;
        const nameOf = p => isHold(p) ? holdName(p) : p.name;
        const own = places.filter(p => p.placed && p.own && !isHold(p));
        for (const h of holds) {
            const members = own.filter(p => p.hold === h.id);
            const capital = towns.filter(t => t.hold === h.id).sort((a, b) => (has(b, 'city') - has(a, 'city')) || (childrenOf(b.id).length - childrenOf(a.id).length))[0];
            const centre = capital || (members.length ? {x: members.reduce((s, p) => s + p.x, 0) / members.length, y: members.reduce((s, p) => s + p.y, 0) / members.length} : null);
            h.label = centre ? {x: centre.x, y: centre.y - 9000} : null;
            h.members = members;
        }
        // Terrain tiles by level, each {x, y, name, img, state}.
        const tiles = new Map(levels.map(level => [level, []]));
        for (const row of Array.isArray(options.terrain) ? options.terrain : []) {
            if (Array.isArray(row) && tiles.has(row[0]) && Number.isInteger(row[1]) && Number.isInteger(row[2]) && typeof row[3] === 'string') {
                tiles.get(row[0]).push({level: row[0], x: row[1], y: row[2], name: row[3], img: null, state: 'idle'});
            }
        }
        const hasTerrain = [...tiles.values()].some(list => list.length > 0);
        const tileIndex = new Map(levels.map(level => [level, new Map(tiles.get(level).map(tile => [tile.x + ',' + tile.y, tile]))]));
        let loadingTiles = 0;
        // Only the places the player has been to: the catalog marks them unless the global setting bgl.map_reveal_all
        // is on (or the game has reported no visit yet), and then every place is shown.
        const shown = p => p.discovered !== false;

        const B = (() => {
            if (!own.length) return map.id === 'skyrim' ? {...DEFAULT_BOUNDS}
                : {x0: cells.x0 * TERRAIN.cell, x1: (cells.x1 + 1) * TERRAIN.cell, y0: cells.y0 * TERRAIN.cell, y1: (cells.y1 + 1) * TERRAIN.cell};
            const xs = own.map(p => p.x), ys = own.map(p => p.y);
            return {x0: Math.min(...xs) - PAD_UNITS, x1: Math.max(...xs) + PAD_UNITS, y0: Math.min(...ys) - PAD_UNITS, y1: Math.max(...ys) + PAD_UNITS};
        })();

        // ---- Land, built once from the catalog.
        const land = (() => {
            const W = LAND_PX, H = Math.max(1, Math.round(W * (B.y1 - B.y0) / (B.x1 - B.x0))), upp = (B.x1 - B.x0) / W;
            // Without holds every placed place claims land, drawn in one colour.
            const anchors = withHolds ? own.filter(p => p.hold !== null && byId.has(p.hold)) : own;
            const holdIndex = new Map(holds.map((h, i) => [h.id, i + 1]));
            const idx = new Uint8Array(W * H), cover = new Float32Array(W * H);
            if (!anchors.length) return {canvas: null, holdAt: () => null};
            const grid = new Map(), key = (i, j) => i + ',' + j;
            for (const a of anchors) { const k = key(Math.floor(a.x / LAND_UNITS), Math.floor(a.y / LAND_UNITS)); (grid.get(k) || grid.set(k, []).get(k)).push(a); }
            for (let py = 0; py < H; py++) {
                for (let px = 0; px < W; px++) {
                    const x = B.x0 + (px + 0.5) * upp, y = B.y1 - (py + 0.5) * upp, ci = Math.floor(x / LAND_UNITS), cj = Math.floor(y / LAND_UNITS);
                    let best = null, bestD = Infinity;
                    for (let di = -1; di <= 1; di++) for (let dj = -1; dj <= 1; dj++) for (const a of grid.get(key(ci + di, cj + dj)) || []) {
                        const d = (a.x - x) ** 2 + (a.y - y) ** 2;
                        if (d < bestD) { bestD = d; best = a; }
                    }
                    if (!best) continue;
                    idx[py * W + px] = holdIndex.get(best.hold) || 0;
                    cover[py * W + px] = bestD < LAND_UNITS * LAND_UNITS ? 1 : 0;
                }
            }
            const blur = (src, r) => {
                const tmp = new Float32Array(W * H), out = new Float32Array(W * H), n = r * 2 + 1;
                const at = (row, col) => src[row * W + Math.min(W - 1, Math.max(0, col))];
                for (let y = 0; y < H; y++) { let s = 0; for (let x = -r; x <= r; x++) s += at(y, x); for (let x = 0; x < W; x++) { tmp[y * W + x] = s / n; s += at(y, x + r + 1) - at(y, x - r); } }
                const atT = (row, col) => tmp[Math.min(H - 1, Math.max(0, row)) * W + col];
                for (let x = 0; x < W; x++) { let s = 0; for (let y = -r; y <= r; y++) s += atT(y, x); for (let y = 0; y < H; y++) { out[y * W + x] = s / n; s += atT(y + r + 1, x) - atT(y - r, x); } }
                return out;
            };
            const soft = blur(blur(cover, 9), 9);
            const canvas = document.createElement('canvas');
            canvas.width = W; canvas.height = H;
            const g = canvas.getContext('2d'), image = g.createImageData(W, H);
            const rgb = hex => [1, 3, 5].map(i => parseInt(hex.slice(i, i + 2), 16));
            const tints = [[110, 110, 110], ...holds.map((h, i) => rgb(HOLD_TINTS[i % HOLD_TINTS.length]))];
            for (let i = 0; i < W * H; i++) {
                const a = Math.min(1, Math.max(0, (soft[i] - 0.42) / 0.12));
                if (!a) { idx[i] = 0; continue; }
                const h = idx[i], t = tints[h] || tints[0], x = i % W;
                const edge = (x + 1 < W && idx[i + 1] && idx[i + 1] !== h) || (i + W < W * H && idx[i + W] && idx[i + W] !== h);
                const colour = edge ? [16, 18, 22] : [34, 40, 48].map((b, k) => b * 0.74 + t[k] * 0.26);
                image.data.set([colour[0], colour[1], colour[2], Math.round(255 * a)], i * 4);
            }
            g.putImageData(image, 0, 0);
            return {canvas, holdAt(x, y) {
                const px = Math.floor((x - B.x0) / upp), py = Math.floor((B.y1 - y) / upp);
                if (px < 0 || py < 0 || px >= W || py >= H) return null;
                const h = idx[py * W + px];
                return h ? holds[h - 1] : null;
            }};
        })();

        // ---- DOM
        host.replaceChildren();
        const canvas = document.createElement('canvas');
        canvas.className = 'bgl-map-canvas';
        canvas.tabIndex = 0;
        canvas.setAttribute('role', 'application');
        canvas.setAttribute('aria-roledescription', 'map');
        const crumbs = document.createElement('nav');
        crumbs.className = 'bgl-map-crumbs';
        crumbs.setAttribute('aria-label', 'Map location');
        const zoom = document.createElement('div');
        zoom.className = 'bgl-map-zoom';
        zoom.innerHTML = '<button type="button" data-zoom="in" title="Zoom in" aria-label="Zoom in">+</button><button type="button" data-zoom="out" title="Zoom out" aria-label="Zoom out">−</button><button type="button" data-zoom="fit" title="Whole map" aria-label="Show the whole map">⤢</button>';
        const legend = document.createElement('div');
        legend.className = 'bgl-map-legend';
        const LEGEND = '<span><span class="bgl-dot bgl-travel"></span>Travelling</span><span><span class="bgl-dot bgl-stay"></span>Kept by Background Life</span><span><span class="bgl-dot bgl-own"></span>Own routine</span>';
        legend.innerHTML = LEGEND;
        const hint = document.createElement('p');
        hint.className = 'bgl-map-hint';
        const tip = document.createElement('div');
        tip.className = 'bgl-map-tip';
        tip.hidden = true;
        host.append(canvas, crumbs, zoom, legend, hint, tip);
        const ctx = canvas.getContext('2d');

        // ---- View
        let width = 0, height = 0, ratio = 1, fitScale = 1;
        let view = null;
        let townId = null;
        // The hold the player opened, named in the breadcrumb while the camera stays over it.
        let openedHold = null, openedTown = null;
        let npcs = [], trips = [], filter = 'all', selected = null, frame = 0;
        // The places a trip ring is drawn round; their names move out past the ring.
        let ringed = new Set();
        const hits = [];
        const activeView = () => view;
        const zoomLevel = () => view.s / fitScale;
        const toScreen = (x, y) => {
            const v = activeView();
            return [width / 2 + (x - v.x) * v.s, height / 2 - (y - v.y) * v.s];
        };
        const toWorld = (sx, sy) => [view.x + (sx - width / 2) / view.s, view.y - (sy - height / 2) / view.s];
        const clampScale = s => Math.max(fitScale * 0.8, Math.min(fitScale * ZOOM.max, s));
        const fitAll = () => ({x: (B.x0 + B.x1) / 2, y: (B.y0 + B.y1) / 2, s: fitScale});
        const fitPoints = (points, pad, minSpan) => {
            const xs = points.map(p => p.x), ys = points.map(p => p.y);
            const span = Math.max(Math.max(...xs) - Math.min(...xs), Math.max(...ys) - Math.min(...ys), minSpan) * pad;
            return {x: (Math.min(...xs) + Math.max(...xs)) / 2, y: (Math.min(...ys) + Math.max(...ys)) / 2, s: clampScale(Math.min(width, height) / span)};
        };
        const measure = () => {
            const rect = host.getBoundingClientRect();
            ratio = window.devicePixelRatio || 1;
            width = Math.max(1, rect.width);
            height = Math.max(1, rect.height);
            canvas.width = Math.round(width * ratio);
            canvas.height = Math.round(height * ratio);
            const previousFit = fitScale;
            fitScale = Math.min(width / (B.x1 - B.x0), height / (B.y1 - B.y0)) * 0.96;
            if (view === null) view = fitAll(); else view.s *= fitScale / previousFit;
        };
        let animation = 0;
        const animateTo = (target, after) => {
            cancelAnimationFrame(animation);
            const from = {...view}, started = performance.now(), duration = reducedMotion() ? 0 : 520;
            const step = now => {
                const k = duration ? Math.min(1, (now - started) / duration) : 1;
                const e = k < 0.5 ? 4 * k * k * k : 1 - (-2 * k + 2) ** 3 / 2;
                view = {x: from.x + (target.x - from.x) * e, y: from.y + (target.y - from.y) * e, s: Math.exp(Math.log(from.s) + (Math.log(target.s) - Math.log(from.s)) * e)};
                followCamera();
                draw();
                if (k < 1) animation = requestAnimationFrame(step); else if (after) after();
            };
            animation = requestAnimationFrame(step);
        };
        // Which town the camera is over once zoomed close enough.
        const followCamera = () => {
            townId = null;
            if (zoomLevel() >= ZOOM.townView) {
                // The town the player opened stays while the camera is over its buildings, so centring on an outer
                // building (Dragonsreach) does not hand the view to a nearby farm.
                const opened = openedTown !== null ? byId.get(openedTown) : null;
                if (opened && Math.hypot(layoutOf(opened).centre.x - view.x, layoutOf(opened).centre.y - view.y) < TOWN_UNITS) {
                    townId = opened.id;
                } else {
                    let best = null, bestD = Infinity;
                    for (const t of towns) { const c = layoutOf(t).centre, d = Math.hypot(c.x - view.x, c.y - view.y); if (d < bestD && shown(t)) { bestD = d; best = t; } }
                    if (best && bestD < Math.min(width, height) / view.s * 0.7) townId = best.id;
                }
            }
            renderCrumbs();
        };
        const currentHold = () => {
            if (townId !== null) return holdOf(byId.get(townId));
            if (openedHold !== null && zoomLevel() > 1.1) {
                const hold = byId.get(openedHold), m = hold.members;
                if (m.length && view.x >= Math.min(...m.map(p => p.x)) && view.x <= Math.max(...m.map(p => p.x))
                    && view.y >= Math.min(...m.map(p => p.y)) && view.y <= Math.max(...m.map(p => p.y))) return hold;
            }
            return zoomLevel() < ZOOM.holdView ? null : land.holdAt(view.x, view.y);
        };

        // ---- Town layout
        const layouts = new Map();
        const layoutOf = town => {
            if (layouts.has(town.id)) return layouts.get(town.id);
            const buildings = buildingsOf(town);
            // Only a building with an outdoor position of its own (its door) is drawn, where it is; the map does not
            // invent a place for the others, and the panel lists them. A town's map marker often stands at its gate or
            // docks, so the town is centred on the median of its buildings, and those within TOWN_UNITS of that centre
            // make the town. Outlying ones (farms, a meadery) stay ordinary places on the map.
            const placed = buildings.filter(b => b.own && b.placed);
            const median = values => { const v = [...values].sort((a, b) => a - b); return v.length ? v[Math.floor(v.length / 2)] : 0; };
            const centre = placed.length ? {x: median(placed.map(b => b.x)), y: median(placed.map(b => b.y))} : {x: town.x, y: town.y};
            const spots = new Map();
            for (const b of placed) if (Math.hypot(b.x - centre.x, b.y - centre.y) < TOWN_UNITS) spots.set(b.id, {x: b.x, y: b.y});
            const layout = {buildings, spots, centre};
            layouts.set(town.id, layout);
            return layout;
        };
        const spotOf = npc => {
            const place = npc.locationId !== null ? byId.get(npc.locationId) : null;
            if (place && townId !== null && place.id !== townId) {
                const town = townOf(place);
                if (town && town.id === townId) { const spot = layoutOf(town).spots.get(place.id); if (spot) return spot; }
            }
            return {x: npc.x, y: npc.y};
        };

        // ---- Drawing
        const font = (px, weight = 500) => `${weight} ${px}px system-ui, "Segoe UI", sans-serif`;
        const label = (text, x, y, o = {}) => {
            ctx.font = o.font || font(12);
            ctx.textAlign = o.align || 'left';
            ctx.textBaseline = 'middle';
            ctx.lineWidth = 3.5;
            ctx.strokeStyle = 'rgba(12, 14, 17, 0.92)';
            ctx.strokeText(text, x, y);
            ctx.fillStyle = o.colour || '#e8e4da';
            ctx.fillText(text, x, y);
        };
        // What this frame already drew (icons and names), as [left, top, right, bottom] in CSS pixels.
        const taken = [];
        const collides = box => taken.some(t => box[0] < t[2] && box[2] > t[0] && box[1] < t[3] && box[3] > t[1]);
        // Writes a name only where it covers nothing drawn before it; returns whether it was written.
        const placeLabel = (text, x, y, o = {}) => {
            ctx.font = o.font || font(12);
            const w = ctx.measureText(text).width, left = o.align === 'center' ? x - w / 2 : x;
            const box = [left - 2, y - 8, left + w + 2, y + 8];
            if (collides(box)) return false;
            label(text, x, y, o);
            taken.push(box);
            return true;
        };
        // Buildings that belong to a town's own view; outside it the town's icon stands for them.
        let townBuildings = null;
        const isTownBuilding = id => {
            if (townBuildings === null) {
                townBuildings = new Set();
                for (const t of towns) for (const b of layoutOf(t).spots.keys()) townBuildings.add(b);
            }
            return townBuildings.has(id);
        };
        const visibleNpcs = () => npcs.filter(n => filter === 'all' || n.state === filter);
        // Draws the rest of each travelling NPC's route: from the NPC through the route's points after the one nearest
        // to it, so the part already walked is left out.
        const drawRoutes = items => {
            ctx.save();
            ctx.strokeStyle = STATE_COLOURS.travel; ctx.globalAlpha = 0.85; ctx.lineWidth = 2; ctx.setLineDash([6, 4]);
            for (const n of items) {
                if (n.state !== 'travel' || !Array.isArray(n.route) || n.route.length < 2) continue;
                let nearest = 0;
                n.route.forEach(([x, y], i) => { if (Math.hypot(x - n.x, y - n.y) < Math.hypot(n.route[nearest][0] - n.x, n.route[nearest][1] - n.y)) nearest = i; });
                ctx.beginPath();
                ctx.moveTo(...toScreen(n.x, n.y));
                for (const [x, y] of n.route.slice(nearest + 1)) ctx.lineTo(...toScreen(x, y));
                ctx.stroke();
            }
            ctx.restore();
        };
        // Draws each scheduled trip's way still ahead on this map: dashed while under way, dotted before it starts.
        // Drawn under the places; the destination rings (drawTripRings) go over them.
        const drawTripLines = () => {
            ctx.save();
            ctx.strokeStyle = TRIP_COLOUR; ctx.fillStyle = TRIP_COLOUR;
            for (const t of trips) {
                if (!t.to || !Number.isFinite(t.to.x) || !Number.isFinite(t.to.y)) continue;
                const chosen = Boolean(selected && selected.kind === 'trip' && selected.id === t.id);
                let path = Array.isArray(t.route) && t.route.length >= 2 ? t.route : t.from ? [[t.from.x, t.from.y], [t.to.x, t.to.y]] : null;
                if (path && t.phase !== 'activity') {
                    // Under way with a pin here: only the part after the route point nearest the NPC, from the NPC.
                    if (t.phase === 'travel' && t.at) {
                        let nearest = 0;
                        path.forEach(([x, y], i) => { if (Math.hypot(x - t.at.x, y - t.at.y) < Math.hypot(path[nearest][0] - t.at.x, path[nearest][1] - t.at.y)) nearest = i; });
                        path = [[t.at.x, t.at.y], ...path.slice(nearest + 1)];
                    }
                    ctx.globalAlpha = t.phase === 'upcoming' ? 0.5 : 0.9;
                    ctx.lineWidth = chosen ? 3.5 : 2;
                    ctx.setLineDash(t.phase === 'upcoming' ? [2, 5] : [6, 4]);
                    ctx.beginPath();
                    path.forEach(([x, y], i) => { const [sx, sy] = toScreen(x, y); if (i) ctx.lineTo(sx, sy); else ctx.moveTo(sx, sy); });
                    ctx.stroke();
                }
            }
            ctx.restore();
        };
        // Draws a ring round each trip's destination, over the place icon there (filled while the NPC is there), and
        // returns the rings as click targets. A ring takes a click only on its band, so the place inside still opens.
        const drawTripRings = () => {
            const targets = [];
            ctx.save();
            ctx.strokeStyle = TRIP_COLOUR; ctx.fillStyle = TRIP_COLOUR;
            for (const t of trips) {
                // A seen position of an NPC with no roster pin here: a small dot that also selects the trip.
                if (t.at && t.at.pin && Number.isFinite(t.at.x) && Number.isFinite(t.at.y)) {
                    const [px, py] = toScreen(t.at.x, t.at.y);
                    ctx.beginPath(); ctx.arc(px, py, 4.5, 0, Math.PI * 2); ctx.fill();
                    ctx.lineWidth = 1.5; ctx.strokeStyle = '#fff'; ctx.stroke(); ctx.strokeStyle = TRIP_COLOUR;
                    targets.push({kind: 'trip', trip: t, x: px, y: py, r: 7});
                }
                if (!t.to || !Number.isFinite(t.to.x) || !Number.isFinite(t.to.y)) continue;
                const chosen = Boolean(selected && selected.kind === 'trip' && selected.id === t.id);
                const [sx, sy] = toScreen(t.to.x, t.to.y), r = TRIP_RING;
                ctx.beginPath(); ctx.arc(sx, sy, r, 0, Math.PI * 2);
                if (t.phase === 'activity') { ctx.globalAlpha = 0.3; ctx.fill(); ctx.globalAlpha = 1; }
                ctx.lineWidth = chosen ? 3.5 : 2.5; ctx.stroke();
                if (chosen) { ctx.beginPath(); ctx.arc(sx, sy, r + 5, 0, Math.PI * 2); ctx.strokeStyle = '#fff'; ctx.lineWidth = 2; ctx.stroke(); ctx.strokeStyle = TRIP_COLOUR; }
                targets.push({kind: 'trip', trip: t, x: sx, y: sy, r: r + 5, inner: r - 3});
            }
            ctx.restore();
            return targets;
        };
        // Draws NPC pins; with names (first pass: the names claim their space, the pins become clickable) or without
        // (second pass, after the places: the pins are painted again on top of any place icon).
        const drawPins = (items, withNames = true) => {
            const groups = [];
            for (const item of items) {
                const group = groups.find(g => Math.hypot(g.x - item.x, g.y - item.y) < GROUP_PX);
                if (group) group.npcs.push(item.npc); else groups.push({x: item.x, y: item.y, npcs: [item.npc]});
            }
            for (const g of groups) {
                const r = g.npcs.length > 1 ? PIN + 2 : PIN;
                ctx.beginPath(); ctx.arc(g.x, g.y, r + 3, 0, Math.PI * 2); ctx.fillStyle = 'rgba(10, 12, 15, 0.85)'; ctx.fill();
                g.npcs.forEach((n, i) => {
                    const a0 = -Math.PI / 2 + i / g.npcs.length * Math.PI * 2;
                    ctx.beginPath(); ctx.moveTo(g.x, g.y); ctx.arc(g.x, g.y, r, a0, a0 + Math.PI * 2 / g.npcs.length); ctx.closePath();
                    ctx.fillStyle = STATE_COLOURS[n.state] || STATE_COLOURS.own; ctx.fill();
                });
                if (selected && ((selected.kind === 'npc' && g.npcs.some(n => n.id === selected.id)) || (selected.kind === 'group' && g.npcs.some(n => selected.ids.includes(n.id))))) {
                    ctx.beginPath(); ctx.arc(g.x, g.y, r + 6, 0, Math.PI * 2); ctx.strokeStyle = '#fff'; ctx.lineWidth = 2; ctx.stroke();
                }
                if (!withNames) continue;
                // An NPC's name goes right of its pin, or left when that is taken; the pin itself always shows.
                const text = g.npcs.length > 2 ? `${g.npcs[0].name} +${g.npcs.length - 1}` : g.npcs.map(n => n.name).join(', ');
                taken.push([g.x - r - 3, g.y - r - 3, g.x + r + 3, g.y + r + 3]);
                if (!placeLabel(text, g.x + r + 6, g.y, {font: font(12, 600), colour: '#fff'})) {
                    ctx.font = font(12, 600);
                    placeLabel(text, g.x - r - 6 - ctx.measureText(text).width, g.y, {font: font(12, 600), colour: '#fff'});
                }
                hits.push({kind: 'npcs', npcs: g.npcs, x: g.x, y: g.y, r: r + 6});
            }
        };
        const terrainLevel = () => {
            const perDevicePixel = 1 / (view.s * ratio);
            return levels.find(level => level * TERRAIN.cell / TERRAIN.px <= perDevicePixel * TERRAIN.slack) || levels[levels.length - 1];
        };
        // The game's terrain LOD keeps flat, dark patches where city meshes stand in game (the ground under walled
        // Whiterun) and a few black holes in snow. Detailed tiles (levels 8 and 4, where they show) are repainted where
        // a small group of blocks is flat, not bluish and far darker than the ground around it, and where pixels are
        // near black inside bright snow: those pixels are filled smoothly from their surroundings. Sea and large lakes
        // make big groups and are left alone, water is bluish, and rivers are dark but not black.
        const CLEAN = {maxLevel: 8, ratio: 0.6, spread: 7, edge: 2.6, snow: 80, hole: 0.35, speck: 260, speckSpan: 28, snowChroma: 24, passes: 90, cluster: {8: 14, 4: 60}};
        const cleanTile = (img, level) => {
            if (!(level <= CLEAN.maxLevel)) return img;
            const n = img.naturalWidth || img.width, m = img.naturalHeight || img.height;
            const canvas = document.createElement('canvas');
            canvas.width = n; canvas.height = m;
            const g = canvas.getContext('2d', {willReadFrequently: true});
            g.drawImage(img, 0, 0);
            let image;
            try { image = g.getImageData(0, 0, n, m); } catch (error) { return img; }
            const d = image.data, Q = 16, qw = Math.ceil(n / Q), qh = Math.ceil(m / Q);
            const lum = i => (d[i] + d[i + 1] + d[i + 2]) / 3;
            const mean = new Float32Array(qw * qh), spread = new Float32Array(qw * qh), edge = new Float32Array(qw * qh), blue = new Float32Array(qw * qh), chroma = new Float32Array(qw * qh);
            for (let qy = 0; qy < qh; qy++) {
                for (let qx = 0; qx < qw; qx++) {
                    let s = 0, s2 = 0, e = 0, count = 0, bluish = 0, colour = 0;
                    for (let y = qy * Q; y < Math.min(m, qy * Q + Q); y++) {
                        for (let x = qx * Q; x < Math.min(n, qx * Q + Q); x++) {
                            const i = (y * n + x) * 4, l = lum(i);
                            s += l; s2 += l * l; count++; bluish += d[i + 2] - d[i];
                            colour += Math.max(d[i], d[i + 1], d[i + 2]) - Math.min(d[i], d[i + 1], d[i + 2]);
                            if (x > qx * Q) e += Math.abs(l - lum((y * n + x - 1) * 4));
                        }
                    }
                    const k = qy * qw + qx, mu = s / count;
                    mean[k] = mu; spread[k] = Math.sqrt(Math.max(0, s2 / count - mu * mu)); edge[k] = e / count; blue[k] = bluish / count; chroma[k] = colour / count;
                }
            }
            // A block's surroundings: the upper-quartile brightness of the blocks up to three steps around it, so a block
            // in the middle of a wide patch still measures against the ground beyond the patch.
            const around = (qx, qy) => {
                const values = [];
                for (let dy = -3; dy <= 3; dy++) for (let dx = -3; dx <= 3; dx++) {
                    const x = qx + dx, y = qy + dy;
                    if ((dx || dy) && x >= 0 && y >= 0 && x < qw && y < qh) values.push(mean[y * qw + x]);
                }
                values.sort((a, b) => a - b);
                return values.length ? values[Math.floor(values.length * 0.75)] : 0;
            };
            const mask = new Uint8Array(n * m);
            let flagged = 0;
            const ground = new Float32Array(qw * qh), dark = new Uint8Array(qw * qh), speck = new Uint8Array(n * m);
            for (let qy = 0; qy < qh; qy++) {
                for (let qx = 0; qx < qw; qx++) {
                    const k = qy * qw + qx;
                    ground[k] = around(qx, qy);
                    // Holes in snow: pixels far darker than bright, nearly colourless ground (kept only as small blobs below).
                    if (ground[k] >= CLEAN.snow && chroma[k] <= CLEAN.snowChroma) {
                        for (let y = qy * Q; y < Math.min(m, qy * Q + Q); y++) for (let x = qx * Q; x < Math.min(n, qx * Q + Q); x++) {
                            if (lum((y * n + x) * 4) < ground[k] * CLEAN.hole) speck[y * n + x] = 1;
                        }
                    }
                    dark[k] = ground[k] >= 30 && mean[k] <= ground[k] * CLEAN.ratio && spread[k] <= CLEAN.spread && edge[k] <= CLEAN.edge && blue[k] <= 4 ? 1 : 0;
                }
            }
            // A hole in snow is a small blob of dark pixels; a river or a cliff shadow is long and stays.
            const speckSeen = new Uint8Array(n * m);
            for (let start = 0; start < n * m; start++) {
                if (!speck[start] || speckSeen[start]) continue;
                const blob = [start], stack = [start];
                speckSeen[start] = 1;
                let x0 = n, x1 = 0, y0 = m, y1 = 0;
                while (stack.length) {
                    const i = stack.pop(), x = i % n, y = (i - x) / n;
                    x0 = Math.min(x0, x); x1 = Math.max(x1, x); y0 = Math.min(y0, y); y1 = Math.max(y1, y);
                    const visit = j => { if (speck[j] && !speckSeen[j]) { speckSeen[j] = 1; blob.push(j); stack.push(j); } };
                    if (x > 0) visit(i - 1);
                    if (x < n - 1) visit(i + 1);
                    if (y > 0) visit(i - n);
                    if (y < m - 1) visit(i + n);
                }
                if (blob.length > CLEAN.speck || Math.max(x1 - x0, y1 - y0) > CLEAN.speckSpan) continue;
                for (const i of blob) if (!mask[i]) { mask[i] = 1; flagged++; }
            }
            // Only small groups of dark blocks are patches; sea and large lakes make big groups.
            const seen = new Uint8Array(qw * qh), limit = CLEAN.cluster[level] || 12;
            for (let start = 0; start < qw * qh; start++) {
                if (!dark[start] || seen[start]) continue;
                const group = [start], stack = [start];
                seen[start] = 1;
                while (stack.length) {
                    const k = stack.pop(), qx = k % qw, qy = (k - qx) / qw;
                    for (const [x, y] of [[qx - 1, qy], [qx + 1, qy], [qx, qy - 1], [qx, qy + 1]]) {
                        const j = y * qw + x;
                        if (x >= 0 && y >= 0 && x < qw && y < qh && dark[j] && !seen[j]) { seen[j] = 1; group.push(j); stack.push(j); }
                    }
                }
                if (group.length > limit) continue;
                for (const k of group) {
                    const qx = k % qw, qy = (k - qx) / qw;
                    // The block and the dark pixels of the blocks next to it (a patch rarely follows the block grid).
                    for (let y = Math.max(0, (qy - 1) * Q); y < Math.min(m, (qy + 2) * Q); y++) {
                        for (let x = Math.max(0, (qx - 1) * Q); x < Math.min(n, (qx + 2) * Q); x++) {
                            const inside = x >= qx * Q && x < qx * Q + Q && y >= qy * Q && y < qy * Q + Q;
                            if (inside || lum((y * n + x) * 4) < ground[k] * 0.68) { if (!mask[y * n + x]) flagged++; mask[y * n + x] = 1; }
                        }
                    }
                }
            }
            if (!flagged) return img;
            // Grow the mask by two pixels so the patch's soft rim goes too.
            for (let pass = 0; pass < 2; pass++) {
                const grown = mask.slice();
                for (let y = 0; y < m; y++) for (let x = 0; x < n; x++) {
                    if (mask[y * n + x]) continue;
                    if ((x > 0 && mask[y * n + x - 1]) || (x < n - 1 && mask[y * n + x + 1]) || (y > 0 && mask[(y - 1) * n + x]) || (y < m - 1 && mask[(y + 1) * n + x])) grown[y * n + x] = 1;
                }
                mask.set(grown);
            }
            // Fill: every masked pixel becomes the average of its four neighbours, many times over, so the colour of
            // the ground around the patch flows in smoothly.
            const holes = [];
            for (let i = 0; i < n * m; i++) if (mask[i]) holes.push(i);
            const rgb = new Float32Array(n * m * 3);
            for (let i = 0; i < n * m; i++) { rgb[i * 3] = d[i * 4]; rgb[i * 3 + 1] = d[i * 4 + 1]; rgb[i * 3 + 2] = d[i * 4 + 2]; }
            // Start the fill from the average ground colour around the masked area, so it settles quickly.
            let x0 = n, y0 = m, x1 = 0, y1 = 0;
            for (const i of holes) { const x = i % n, y = (i - x) / n; x0 = Math.min(x0, x); x1 = Math.max(x1, x); y0 = Math.min(y0, y); y1 = Math.max(y1, y); }
            let sr = 0, sg = 0, sb = 0, sc = 0;
            for (let y = Math.max(0, y0 - Q); y <= Math.min(m - 1, y1 + Q); y++) for (let x = Math.max(0, x0 - Q); x <= Math.min(n - 1, x1 + Q); x++) {
                const i = y * n + x;
                if (!mask[i]) { sr += d[i * 4]; sg += d[i * 4 + 1]; sb += d[i * 4 + 2]; sc++; }
            }
            if (sc) for (const i of holes) { rgb[i * 3] = sr / sc; rgb[i * 3 + 1] = sg / sc; rgb[i * 3 + 2] = sb / sc; }
            // Each hole's neighbours, worked out once (-1 off the tile), then plain index reads in the passes.
            const near = new Int32Array(holes.length * 4);
            holes.forEach((i, h) => {
                const x = i % n, y = (i - x) / n;
                near[h * 4] = x > 0 ? i - 1 : -1; near[h * 4 + 1] = x < n - 1 ? i + 1 : -1;
                near[h * 4 + 2] = y > 0 ? i - n : -1; near[h * 4 + 3] = y < m - 1 ? i + n : -1;
            });
            for (let pass = 0; pass < CLEAN.passes; pass++) {
                for (let h = 0; h < holes.length; h++) {
                    let r = 0, gg = 0, b = 0, c = 0;
                    for (let t = 0; t < 4; t++) {
                        const j = near[h * 4 + t];
                        if (j < 0) continue;
                        r += rgb[j * 3]; gg += rgb[j * 3 + 1]; b += rgb[j * 3 + 2]; c++;
                    }
                    const i = holes[h];
                    rgb[i * 3] = r / c; rgb[i * 3 + 1] = gg / c; rgb[i * 3 + 2] = b / c;
                }
            }
            // A little of the ground's grain over the fill, so it does not read as a smooth blur.
            for (const i of holes) {
                const grain = ((i * 2654435761) >>> 24) / 255 * 8 - 4;
                d[i * 4] = rgb[i * 3] + grain; d[i * 4 + 1] = rgb[i * 3 + 1] + grain; d[i * 4 + 2] = rgb[i * 3 + 2] + grain;
            }
            g.putImageData(image, 0, 0);
            return canvas;
        };
        const loadTile = tile => {
            if (tile.state !== 'idle' || loadingTiles >= TERRAIN.loading) return;
            tile.state = 'loading';
            loadingTiles++;
            tile.img = new Image();
            tile.img.decoding = 'async';
            tile.img.onload = () => {
                // The repair is tuned on Skyrim's terrain; other worlds' seabeds are flat and grey, so their tiles stay as made.
                if (map.id === 'skyrim') { try { tile.img = cleanTile(tile.img, tile.level); } catch (error) { /* the tile as the game made it */ } }
                tile.state = 'ready'; loadingTiles--; draw();
            };
            tile.img.onerror = () => { tile.state = 'failed'; loadingTiles--; draw(); };
            tile.img.src = options.tileUrl(tile.name);
        };
        // The tiles of one level the view needs, or null when one inside Tamriel's grid is missing: a level is drawn
        // whole or not at all, so finer patches never sit on coarser ground.
        const tilesInView = level => {
            const size = level * TERRAIN.cell, [wx0, wy1] = toWorld(0, 0), [wx1, wy0] = toWorld(width, height), list = [];
            const index = tileIndex.get(level);
            for (let x = Math.floor(wx0 / size) * level; x * TERRAIN.cell <= wx1; x += level) {
                for (let y = Math.floor(wy0 / size) * level; y * TERRAIN.cell <= wy1; y += level) {
                    if (x + level <= cells.x0 || y + level <= cells.y0 || x > cells.x1 || y > cells.y1) continue;
                    const tile = index.get(x + ',' + y);
                    if (!tile) return null;
                    list.push(tile);
                }
            }
            return list;
        };
        const drawTiles = (level, list) => {
            const size = level * TERRAIN.cell;
            for (const tile of list) {
                if (tile.state !== 'ready') continue;
                const [x0, y0] = toScreen(tile.x * TERRAIN.cell, tile.y * TERRAIN.cell + size), [x1, y1] = toScreen(tile.x * TERRAIN.cell + size, tile.y * TERRAIN.cell);
                // One pixel of overlap hides the hairline seams between neighbouring tiles.
                const left = Math.floor(x0), top = Math.floor(y0);
                ctx.drawImage(tile.img, left, top, Math.ceil(x1) - left + 1, Math.ceil(y1) - top + 1);
            }
        };
        const drawTerrain = () => {
            const wanted = terrainLevel();
            let level = null, list = null;
            for (const candidate of levels) {
                if (candidate < wanted) break;
                const found = tilesInView(candidate);
                if (found) { level = candidate; list = found; }
            }
            if (level === null) return false;
            ctx.save();
            ctx.imageSmoothingEnabled = true;
            ctx.imageSmoothingQuality = 'high';
            if (list.some(tile => tile.state !== 'ready')) {
                // While the chosen level loads, the next coarser complete level lies under it.
                const coarser = levels.filter(candidate => candidate > level).reverse().map(candidate => [candidate, tilesInView(candidate)]).find(([, found]) => found);
                if (coarser) { coarser[1].forEach(loadTile); drawTiles(coarser[0], coarser[1]); }
            }
            list.forEach(loadTile);
            drawTiles(level, list);
            ctx.restore();
            return true;
        };
        // When no level covers the whole view (the game has not built every tile yet), the tiles of the coarsest level
        // that has any in view, drawn over the catalog land.
        const drawPartialTerrain = () => {
            for (const level of levels) {
                const size = level * TERRAIN.cell, [wx0, wy1] = toWorld(0, 0), [wx1, wy0] = toWorld(width, height);
                const list = tiles.get(level).filter(t => t.x * TERRAIN.cell <= wx1 && (t.x * TERRAIN.cell + size) >= wx0 && t.y * TERRAIN.cell <= wy1 && (t.y * TERRAIN.cell + size) >= wy0);
                if (!list.length) continue;
                list.forEach(loadTile);
                ctx.save();
                ctx.imageSmoothingEnabled = true;
                ctx.imageSmoothingQuality = 'high';
                drawTiles(level, list);
                ctx.restore();
                return;
            }
        };
        const drawLand = () => {
            if (!land.canvas) return;
            const [x0, y0] = toScreen(B.x0, B.y1), [x1, y1] = toScreen(B.x1, B.y0);
            ctx.save();
            ctx.imageSmoothingEnabled = true;
            ctx.drawImage(land.canvas, x0, y0, x1 - x0, y1 - y0);
            ctx.restore();
        };
        // A map with neither holds nor terrain: a faint grid every few cells, so distance still reads.
        const drawGrid = () => {
            const [wx0, wy1] = toWorld(0, 0), [wx1, wy0] = toWorld(width, height);
            let step = TERRAIN.cell;
            while ((wx1 - wx0) / step > 24) step *= 2;
            ctx.save();
            ctx.strokeStyle = 'rgba(201, 204, 209, 0.07)';
            ctx.lineWidth = 1;
            ctx.beginPath();
            for (let x = Math.ceil(wx0 / step) * step; x <= wx1; x += step) { const sx = Math.round(toScreen(x, 0)[0]) + 0.5; ctx.moveTo(sx, 0); ctx.lineTo(sx, height); }
            for (let y = Math.ceil(wy0 / step) * step; y <= wy1; y += step) { const sy = Math.round(toScreen(0, y)[1]) + 0.5; ctx.moveTo(0, sy); ctx.lineTo(width, sy); }
            ctx.stroke();
            ctx.restore();
        };
        const drawWorld = () => {
            ctx.fillStyle = '#10141a'; ctx.fillRect(0, 0, width, height);
            // The game's terrain when it covers the view; otherwise the catalog-drawn land, tinted by hold, with any
            // terrain tiles there are on top of it.
            if (!hasTerrain || !drawTerrain()) {
                drawLand();
                if (hasTerrain) drawPartialTerrain();
                else if (!withHolds) drawGrid();
            }
            const z = zoomLevel(), town = townId !== null ? byId.get(townId) : null;
            if (town) drawTown(town);
            drawTripLines();
            drawRoutes(visibleNpcs().filter(n => Number.isFinite(n.x) && Number.isFinite(n.y)));
            // NPC pins and their names come before the places, so a place name gives way to an NPC's.
            const pinHits = hits.length;
            const pinItems = visibleNpcs().filter(n => Number.isFinite(n.x) && Number.isFinite(n.y)).map(n => { const s = spotOf(n); const [x, y] = toScreen(s.x, s.y); return {npc: n, x, y}; });
            drawPins(pinItems);
            const pins = hits.slice(pinHits);
            // Places, most important first: cities, then towns, then the rest. A lesser icon that would cover one
            // already drawn is left out, and a name that would cover an icon or another name is not written.
            const candidates = [];
            for (const p of places) {
                if (!p.placed || !p.own || isHold(p) || !shown(p) || isTownBuilding(p.id)) continue;
                const city = has(p, 'city'), townLike = isTown(p);
                if (!city && !(townLike && z >= ZOOM.townMarks) && z < marks.placeMarks) continue;
                const [sx, sy] = toScreen(p.x, p.y);
                if (sx < -60 || sy < -60 || sx > width + 60 || sy > height + 60) continue;
                candidates.push({p, city, townLike, sx, sy, rank: city ? 0 : townLike ? 1 : 2});
            }
            candidates.sort((a, b) => a.rank - b.rank);
            for (const {p, city, townLike, sx, sy, rank} of candidates) {
                // Cities always, towns and settlements from TOWN_MARKS, everything else from PLACE_MARKS (smaller until named).
                const size = city ? 11 : townLike ? 9.5 : z >= marks.placeNames ? 9 : 7.5;
                const iconBox = [sx - size - 1, sy - size - 1, sx + size + 1, sy + size + 1];
                if (rank === 2 && collides(iconBox)) continue;
                drawIcon(ctx, sx, sy, size, p.kind, selected && selected.kind === 'place' && selected.id === p.id, p.map_icon);
                taken.push(iconBox);
                if (city || (townLike && z >= ZOOM.townNames) || z >= marks.placeNames) {
                    // A trip's destination ring is wider than the icon, so the name starts past the ring.
                    placeLabel(p.name, sx + (ringed.has(p.id) ? TRIP_RING + 6 : size + 5), sy, {font: font(city ? 13 : 11, city ? 600 : 500), colour: city || townLike ? '#f1c86d' : '#e2d8bf'});
                }
                hits.push({kind: 'place', place: p, x: sx, y: sy, r: size + 3});
            }
            if (z < ZOOM.holdNames && !town) {
                for (const h of holds) {
                    if (!h.label || !shown(h)) continue;
                    const [sx, sy] = toScreen(h.label.x, h.label.y);
                    placeLabel(holdName(h).toUpperCase(), sx, sy, {font: font(z < 1.6 ? 11 : 13, 600), align: 'center', colour: 'rgba(221, 181, 116, 0.8)'});
                }
            }
            const tripHits = drawTripRings();
            // The pins on top of any place icon, and clicks reach them first (hits are tested from the end).
            drawPins(pinItems, false);
            hits.push(...tripHits, ...pins);
            const units =[500, 1000, 5000, 10000, 50000].find(u => u * view.s > 60) || 50000, px = units * view.s;
            // The scale bar reads in metres (one Skyrim unit is about 1.43 cm), and only once there is a map to measure.
            if (places.length) {
                ctx.fillStyle = 'rgba(232, 228, 218, 0.8)'; ctx.fillRect(width - 20 - px, height - 40, px, 2);
                label(`≈ ${Math.round(units * 0.0142875)} m`, width - 20 - px / 2, height - 50, {font: font(10), align: 'center', colour: '#aaa69e'});
            }
            // Two short lines so the empty-map note fits a phone-width canvas.
            if (!places.length) {
                label('No places yet.', width / 2, height / 2 - 9, {align: 'center', colour: '#aaa69e'});
                label('The map fills as you explore.', width / 2, height / 2 + 9, {align: 'center', colour: '#aaa69e'});
            }
        };
        const drawTown = town => {
            const layout = layoutOf(town), c = layout.centre, [cx, cy] = toScreen(c.x, c.y);
            let radius = 1800;
            for (const s of layout.spots.values()) radius = Math.max(radius, Math.hypot(s.x - c.x, s.y - c.y) + 700);
            ctx.beginPath(); ctx.arc(cx, cy, radius * view.s, 0, Math.PI * 2);
            // A light veil over the game's ground marks the town without hiding it.
            ctx.fillStyle = hasTerrain ? 'rgba(16, 20, 26, 0.28)' : 'rgba(29, 36, 48, 0.82)'; ctx.fill(); ctx.strokeStyle = 'rgba(241, 200, 109, 0.4)'; ctx.lineWidth = 1.5; ctx.stroke();
            placeLabel(town.name, cx, cy - radius * view.s - 12, {font: font(15, 700), align: 'center', colour: '#f1c86d'});
            // Every building's icon first, then the names that fit; the selected building's name always comes first.
            const drawn = [];
            for (const b of layout.buildings) {
                const spot = layout.spots.get(b.id);
                if (!spot || !shown(b)) continue;
                const [sx, sy] = toScreen(spot.x, spot.y), isSelected = Boolean(selected && selected.kind === 'place' && selected.id === b.id);
                drawIcon(ctx, sx, sy, 10, b.kind, isSelected, b.map_icon);
                taken.push([sx - 11, sy - 11, sx + 11, sy + 11]);
                drawn.push({b, sx, sy, isSelected});
                hits.push({kind: 'building', place: b, x: sx, y: sy, r: 12});
            }
            drawn.sort((a, b) => b.isSelected - a.isSelected);
            for (const {b, sx, sy, isSelected} of drawn) placeLabel(b.name, sx, sy + (ringed.has(b.id) ? TRIP_RING + 12 : 20), {font: font(11, isSelected ? 700 : 500), align: 'center', colour: isSelected ? '#fff' : '#e8e4da'});
        };
        const draw = () => {
            cancelAnimationFrame(frame);
            frame = requestAnimationFrame(() => {
                hits.length = 0;
                taken.length = 0;
                ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
                drawWorld();
                hint.textContent = townId !== null ? 'Click a building to see who is there.' : `Scroll or pinch to zoom, drag to pan. Click a ${withHolds ? 'hold, ' : ''}town or NPC.`;
            });
        };

        // The game's own map icons arrive after the first frame; the map is drawn again with them.
        let destroyed = false;
        if (options.apiRoot) window.ChimPlaceIcons.loadGame(options.apiRoot).then(found => { if (found && !destroyed) draw(); });

        // ---- Breadcrumb
        const renderCrumbs = () => {
            const parts = [{text: map.name || 'Map', go: () => goWorld(), root: true}];
            const hold = currentHold();
            if (hold) parts.push({text: holdName(hold), go: () => openPlace(hold.id)});
            const town = townId !== null ? byId.get(townId) : null;
            if (town) parts.push({text: town.name, go: () => openPlace(town.id)});
            crumbs.replaceChildren();
            parts.forEach((part, i) => {
                if (i) { const sep = document.createElement('span'); sep.className = 'bgl-map-sep'; sep.textContent = '›'; sep.setAttribute('aria-hidden', 'true'); crumbs.append(sep); }
                // At the top of a page with several maps, the root is the switcher.
                if (part.root && parts.length === 1 && maps.length > 1 && options.onMap) {
                    const select = document.createElement('select');
                    select.className = 'bgl-map-switch';
                    select.setAttribute('aria-label', 'Map');
                    for (const m of maps) { const option = document.createElement('option'); option.value = m.id; option.textContent = m.name; option.selected = m.id === map.id; select.append(option); }
                    select.addEventListener('change', () => options.onMap(select.value));
                    crumbs.append(select);
                    return;
                }
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = part.text;
                if (i === parts.length - 1) button.setAttribute('aria-current', 'location'); else button.addEventListener('click', part.go);
                crumbs.append(button);
            });
            canvas.setAttribute('aria-label', `Map of ${parts.map(p => p.text).join(', ')}. Arrow keys pan, plus and minus zoom, Escape steps out. The roster beside the map lists every NPC.`);
        };

        // ---- Navigation
        const goWorld = () => { openedHold = null; openedTown = null; animateTo(fitAll()); };
        // The view of a town: centred on its buildings, wide enough to show them all.
        const townTarget = town => {
            openedTown = town.id;
            const layout = layoutOf(town), spots = [...layout.spots.values()];
            const span = spots.length ? Math.max(...spots.map(s => Math.hypot(s.x - layout.centre.x, s.y - layout.centre.y))) * 2 + 2000 : 7000;
            return {x: layout.centre.x, y: layout.centre.y, s: clampScale(Math.max(fitScale * (ZOOM.townView + 4), Math.min(width, height) / Math.max(span, 3000)))};
        };
        // The town's view, centred on the building's door when the building has one in the town.
        const doorTarget = (town, place) => {
            const target = townTarget(town), spot = layoutOf(town).spots.get(place.id);
            return spot ? {...target, x: spot.x, y: spot.y} : target;
        };
        // Opens a place: a hold or town zooms to it. A building opens its town and is selected there, so the panel shows
        // who is in it; any other place is centred.
        const openPlace = (id, quiet) => {
            const place = byId.get(id);
            if (!place) return;
            if (!quiet) onSelect({kind: 'place', id});
            selected = {kind: 'place', id};
            if (isHold(place)) {
                openedHold = place.id;
                openedTown = null;
                if (place.members.length) animateTo(fitPoints(place.members, 1.15, 30000));
                return;
            }
            if (isTown(place) && place.placed) {
                animateTo(townTarget(place));
                return;
            }
            const town = townOf(place);
            if (town && town.id !== place.id && town.placed) {
                animateTo(doorTarget(town, place));
                return;
            }
            if (place.placed) animateTo({x: place.x, y: place.y, s: clampScale(Math.max(view.s, fitScale * 10))});
        };
        const focusNpc = (id, quiet) => {
            const npc = npcs.find(n => n.id === id);
            if (!npc) return;
            selected = {kind: 'npc', id};
            if (!quiet) onSelect({kind: 'npc', id});
            const place = npc.locationId !== null ? byId.get(npc.locationId) : null;
            const town = place ? townOf(place) : null;
            // Indoors in a town: the town opens and the NPC's pin stands at its building's door.
            if (place && town && town.id !== place.id && town.placed && shown(place)) { animateTo(doorTarget(town, place)); return; }
            if (!Number.isFinite(npc.x) || !Number.isFinite(npc.y)) { draw(); return; }
            animateTo({x: npc.x, y: npc.y, s: clampScale(Math.max(view.s, fitScale * 8))});
        };
        // Selects a scheduled trip and centres its destination.
        const focusTrip = (id, quiet) => {
            const trip = trips.find(t => t.id === id);
            if (!trip) return;
            selected = {kind: 'trip', id};
            if (!quiet) onSelect({kind: 'trip', id});
            if (!trip.to || !Number.isFinite(trip.to.x) || !Number.isFinite(trip.to.y)) { draw(); return; }
            animateTo({x: trip.to.x, y: trip.to.y, s: clampScale(Math.max(view.s, fitScale * 4))});
        };
        const stepOut = () => {
            const back = crumbs.querySelectorAll('button:not([aria-current])');
            if (back.length) back[back.length - 1].click();
        };

        // ---- Input
        const pointers = new Map();
        let dragFrom = null, moved = false, pinch = 0;
        const zoomAt = (factor, sx, sy) => {
            cancelAnimationFrame(animation);
            const v = activeView(), wx = v.x + (sx - width / 2) / v.s, wy = v.y - (sy - height / 2) / v.s;
            const next = clampScale(v.s * factor);
            v.x = wx - (sx - width / 2) / next;
            v.y = wy + (sy - height / 2) / next;
            v.s = next;
            followCamera();
            draw();
        };
        const local = event => { const rect = canvas.getBoundingClientRect(); return [event.clientX - rect.left, event.clientY - rect.top]; };
        // The topmost target under the point; a target with an inner radius (a trip ring) is hit only on its band.
        const hitAt = (x, y) => {
            for (let i = hits.length - 1; i >= 0; i--) {
                const d = Math.hypot(hits[i].x - x, hits[i].y - y);
                if (d <= hits[i].r && d >= (hits[i].inner || 0)) return hits[i];
            }
            return null;
        };
        const hover = (x, y) => {
            const hit = hitAt(x, y);
            canvas.style.cursor = hit ? 'pointer' : '';
            let text = '';
            if (hit && hit.kind === 'npcs') text = hit.npcs.map(n => `${n.name}: ${n.doing}`).join(' · ');
            else if (hit && hit.kind === 'trip') text = `${hit.trip.name}: ${hit.trip.label}`;
            else if (hit) text = hit.place.name;
            else if (zoomLevel() < ZOOM.holdView) { const h = land.holdAt(...toWorld(x, y)); if (h && shown(h)) text = holdName(h); }
            tip.hidden = text === '';
            if (text) { tip.textContent = text; tip.style.left = `${x}px`; tip.style.top = `${y}px`; }
        };
        const click = (x, y) => {
            const hit = hitAt(x, y);
            if (hit && hit.kind === 'npcs') {
                if (hit.npcs.length === 1) focusNpc(hit.npcs[0].id);
                else { selected = {kind: 'group', ids: hit.npcs.map(n => n.id)}; onSelect(selected); draw(); }
                return;
            }
            if (hit && hit.kind === 'trip') { selected = {kind: 'trip', id: hit.trip.id}; onSelect(selected); draw(); return; }
            if (hit) { openPlace(hit.place.id); return; }
            if (zoomLevel() < ZOOM.holdView) { const h = land.holdAt(...toWorld(x, y)); if (h && shown(h)) openPlace(h.id); }
        };
        canvas.addEventListener('wheel', event => { event.preventDefault(); zoomAt(event.deltaY < 0 ? 1.2 : 1 / 1.2, ...local(event)); }, {passive: false});
        canvas.addEventListener('pointerdown', event => {
            canvas.setPointerCapture(event.pointerId);
            pointers.set(event.pointerId, {x: event.clientX, y: event.clientY});
            cancelAnimationFrame(animation);
            moved = false;
            dragFrom = {x: event.clientX, y: event.clientY};
            if (pointers.size === 2) { const [a, b] = [...pointers.values()]; pinch = Math.hypot(a.x - b.x, a.y - b.y); }
        });
        canvas.addEventListener('pointermove', event => {
            if (!pointers.has(event.pointerId)) { hover(...local(event)); return; }
            const previous = pointers.get(event.pointerId);
            pointers.set(event.pointerId, {x: event.clientX, y: event.clientY});
            if (pointers.size === 2 && pinch) {
                const [a, b] = [...pointers.values()], d = Math.hypot(a.x - b.x, a.y - b.y), rect = canvas.getBoundingClientRect();
                zoomAt(d / pinch, (a.x + b.x) / 2 - rect.left, (a.y + b.y) / 2 - rect.top);
                pinch = d;
                moved = true;
                return;
            }
            if (Math.hypot(event.clientX - dragFrom.x, event.clientY - dragFrom.y) > 4) moved = true;
            if (!moved) return;
            canvas.classList.add('dragging');
            tip.hidden = true;
            const v = activeView();
            v.x -= (event.clientX - previous.x) / v.s;
            v.y += (event.clientY - previous.y) / v.s;
            followCamera();
            draw();
        });
        canvas.addEventListener('pointerup', event => {
            pointers.delete(event.pointerId);
            canvas.classList.remove('dragging');
            if (pointers.size < 2) pinch = 0;
            if (!moved && pointers.size === 0) click(...local(event));
        });
        canvas.addEventListener('pointercancel', event => { pointers.delete(event.pointerId); pinch = 0; canvas.classList.remove('dragging'); });
        canvas.addEventListener('pointerleave', () => { tip.hidden = true; });
        canvas.addEventListener('keydown', event => {
            const v = activeView(), step = 80 / v.s;
            if (event.key === 'ArrowLeft') v.x -= step;
            else if (event.key === 'ArrowRight') v.x += step;
            else if (event.key === 'ArrowUp') v.y += step;
            else if (event.key === 'ArrowDown') v.y -= step;
            else if (event.key === '+' || event.key === '=') { event.preventDefault(); zoomAt(1.25, width / 2, height / 2); return; }
            else if (event.key === '-') { event.preventDefault(); zoomAt(0.8, width / 2, height / 2); return; }
            else if (event.key === 'Escape' || event.key === 'Backspace') { event.preventDefault(); stepOut(); return; }
            else return;
            event.preventDefault();
            followCamera();
            draw();
        });
        zoom.addEventListener('click', event => {
            const button = event.target.closest('[data-zoom]');
            if (!button) return;
            if (button.dataset.zoom === 'fit') goWorld(); else zoomAt(button.dataset.zoom === 'in' ? 1.5 : 1 / 1.5, width / 2, height / 2);
        });
        const observer = new ResizeObserver(() => { measure(); draw(); });
        observer.observe(host);

        measure();
        renderCrumbs();
        draw();

        return {
            setNpcs(list) { npcs = Array.isArray(list) ? list : []; draw(); },
            setTrips(list) {
                trips = Array.isArray(list) ? list : [];
                ringed = new Set(trips.filter(t => t.to).map(t => t.toId));
                legend.innerHTML = LEGEND + (trips.length ? '<span><span class="bgl-dot bgl-trip"></span>Scheduled trip</span>' : '');
                draw();
            },
            focusTrip,
            setFilter(state) { filter = state; draw(); },
            select(next) { selected = next; draw(); },
            focusNpc,
            openPlace,
            shownPlace: id => { const p = byId.get(id); return !p || shown(p); },
            place: id => byId.get(id) || null,
            nameOf: id => { const p = byId.get(id); return p ? nameOf(p) : null; },
            townOf: id => { const p = byId.get(id); const t = p ? townOf(p) : null; return t ? t.id : null; },
            holdOf: id => { const p = byId.get(id); const h = p ? holdOf(p) : null; return h ? h.id : null; },
            childrenOf: id => {
                const p = byId.get(id);
                if (!p) return [];
                const list = isHold(p) ? towns.filter(t => t.hold === p.id) : isTown(p) ? buildingsOf(p) : childrenOf(p.id);
                return list.filter(shown).map(c => c.id);
            },
            isHold: id => { const p = byId.get(id); return Boolean(p && isHold(p)); },
            holdAt: (x, y) => { const h = land.holdAt(x, y); return h ? h.id : null; },
            destroy() { destroyed = true; observer.disconnect(); cancelAnimationFrame(animation); cancelAnimationFrame(frame); },
        };
    };

    window.ChimBglMap = {create};
})();
