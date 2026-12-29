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
    var parts = window.ChimBglMapParts;
    var MAP = parts.MAP, SKYRIM_WORLD = parts.SKYRIM_WORLD, project = parts.project, element = parts.element;
    // The town view: game units of ground around the buildings, including their doors.
    var TOWN_PAD = 1400;
    // An NPC within this many game units of a building's door is drawn at that building.
    var SNAP_UNITS = 600;
    var STATE_NAMES = {travel: 'Travelling', stay: 'Staying', own: 'Own Routine'};

    // Why an NPC has no pin, or '' when it has one. otherMap is the map it is on when that is not the one shown.
    function notDrawn(npc, point, otherMap) {
        if (otherMap) { return 'On ' + otherMap.name; }
        if (npc.pos.map === 'other') { return npc.pos.worldspace ? 'On ' + npc.pos.worldspace : 'Not on this map'; }
        if (npc.pos.map === 'none') { return 'No position yet'; }
        if (!point) { return 'Not on this map'; }
        return '';
    }

    // Wire the map's controls, drawing layers and input to the Background Life page.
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
        var npcs = [];
        // The projected places and NPCs used for drawing and keyboard navigation.
        var scene = {placed: [], markers: [], towns: [], townItems: []};
        // The registry's maps native code sent ({id, name, world, cells, levels, grid, regions}), the one shown, the
        // places as sent (every map's), and whether the player picked a map (then the NPCs no longer choose it).
        var maps = [], shownMap = null, allPlaces = null, pickedMap = false;
        var viewport = parts.createViewport(frame, canvas, draw);
        var terrain = parts.createTerrain(viewport, context, building, captureNote, {
            draw: draw, shownWorld: shownWorld, onTerrain: onTerrain
        });
        var renderer = parts.createRenderer(viewport, context, layers, terrain, scene);
        renderer.readPalette(section);
        renderChrome();
        var interaction = parts.createInteraction({
            canvas: canvas, card: card, crumbWorld: crumbWorld, zoomIn: zoomIn, zoomOut: zoomOut, fit: fit
        }, viewport, scene, renderer, {
            draw: draw, renderChrome: renderChrome, townNpcs: townNpcs, onOpen: onOpen, onHistory: onHistory
        });

        // Draw pins before locating the focus ring and its card.
        function draw() {
            if (!viewport.width || !viewport.height) { return; }
            renderer.draw();
            interaction.showFocus();
        }

        // Measure only when the map is visible.
        if (typeof ResizeObserver === 'function') {
            new ResizeObserver(function () {
                if (!section.hidden && viewport.measure()) {
                    if (viewport.mode === 'town') { viewport.clampTown(); } else { viewport.clampView(); }
                    draw();
                }
            }).observe(frame);
        }

        // The breadcrumb, Fit's title and the canvas label follow the view.
        function renderChrome() {
            var inTown = viewport.mode === 'town';
            var mapName = shownMap ? shownMap.name : 'Skyrim';
            crumbWorld.textContent = mapName;
            crumbWorld.title = 'Back to the map of ' + mapName + ' (Backspace)';
            // The switcher stands in for the map's name on the world view when there is a choice.
            var choose = !inTown && maps.length > 1;
            crumbMaps.hidden = !choose;
            crumbWorld.hidden = choose;
            crumbWorld.disabled = !inTown;
            crumbSep.hidden = crumbTown.hidden = crumbNote.hidden = !inTown;
            crumbTown.textContent = inTown ? viewport.town.name : '';
            crumbNote.textContent = '';
            fit.title = inTown ? 'Show the whole town' : 'Show the whole map';
            canvas.setAttribute('aria-label', inTown
                ? 'Local map of ' + viewport.town.name + '. Arrow keys pan, plus and minus zoom, Tab moves between buildings and NPCs, Enter opens one, Backspace returns to ' + mapName + '.'
                : 'Map of ' + mapName + '. Arrow keys pan, plus and minus zoom, Tab moves between NPCs and towns, Enter opens one' + (onHistory ? ' and H shows an NPC\'s History.' : '.'));
        }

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

        // Match a refreshed town by its displayed name.
        function townNamed(name) {
            for (var i = 0; i < scene.towns.length; i++) { if (scene.towns[i].name === name) { return scene.towns[i]; } }
            return null;
        }

        // The NPCs of the town view: those on its ground; an indoor one at the building whose door is nearest.
        function townNpcs() {
            var result = [], box = viewport.box;
            npcs.forEach(function (npc) {
                if (npc.pos.map !== shownWorld() || npc.pos.x < box.x0 || npc.pos.x > box.x1 || npc.pos.y < box.y0 || npc.pos.y > box.y1) { return; }
                var home = null, best = SNAP_UNITS;
                viewport.town.buildings.forEach(function (building) {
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

        // ---- List beside the map ----

        // Keep NPCs on other maps and those with no position reachable from the list.
        function renderList() {
            list.textContent = '';
            var hidden = 0;
            npcs.forEach(function (npc) {
                var item = scene.placed.filter(function (entry) { return entry.npc === npc; })[0] || null;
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
                        var found = scene.placed.filter(function (entry) { return entry.npc.id === npc.id; })[0];
                        if (found) { interaction.centreOn(found); }
                    } else if (item) {
                        interaction.centreOn(item);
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

        // ---- Maps ----

        // Skyrim is the default until the map registry arrives.
        function shownWorld() {
            return shownMap ? shownMap.world : SKYRIM_WORLD;
        }

        // Find the map to open for an NPC on another world.
        function mapOfWorld(world) {
            for (var i = 0; i < maps.length; i++) { if (maps[i].world === world) { return maps[i]; } }
            return null;
        }

        // The NPCs drawn on the map shown, at their projected points.
        function placeNpcs() {
            scene.placed = [];
            npcs.forEach(function (npc) {
                if (npc.pos.map !== shownWorld()) { return; }
                var point = project(npc.pos.x, npc.pos.y);
                if (point.x >= 0 && point.x <= MAP.width && point.y >= 0 && point.y <= MAP.height) {
                    scene.placed.push({npc: npc, point: point});
                }
            });
        }

        // Every marker and town of the map shown, discovered or not; a place without a map field is Skyrim's.
        function placePlaces() {
            var order = {place: 0, town: 1, capital: 2};
            var world = shownWorld();
            var here = function (entry) { return (entry.map || SKYRIM_WORLD) === world; };
            if (!allPlaces) {
                scene.markers = [];
                scene.towns = [];
                return;
            }
            scene.markers = allPlaces.markers.filter(here).map(function (marker) {
                var icon = window.ChimPlaceIcons && typeof marker.icon === 'number' ? window.ChimPlaceIcons.kindOfMarker(marker.icon) : null;
                return {name: marker.name, kind: marker.kind, icon: icon, iconType: typeof marker.icon === 'number' ? marker.icon : null,
                    discovered: marker.discovered, point: project(marker.x, marker.y)};
            }).filter(function (marker) {
                return marker.point.x >= 0 && marker.point.x <= MAP.width && marker.point.y >= 0 && marker.point.y <= MAP.height;
            }).sort(function (a, b) {
                // Capitals are drawn last, so their pins sit on top.
                return order[a.kind] - order[b.kind];
            });
            scene.towns = prepareTowns(allPlaces.towns.filter(here));
        }

        // Shows another map: its frame, terrain grid and places, at the fitted zoom.
        function setMap(next) {
            if (!next || (shownMap && shownMap.world === next.world && shownMap.id === next.id)) { return; }
            shownMap = next;
            crumbMaps.value = next.id;
            parts.setFrame(next);
            terrain.setMap(next);
            viewport.reset();
            scene.townItems = [];
            interaction.clear();
            placePlaces();
            placeNpcs();
            renderList();
            renderChrome();
            if (viewport.width > 0 && !section.hidden) { viewport.fitView(); }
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
                if (viewport.mode === 'town') { scene.townItems = townNpcs(); }
                interaction.resetFocus();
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
                if (viewport.mode === 'town') {
                    var same = townNamed(viewport.town.name);
                    if (same) {
                        viewport.town = same;
                        viewport.box = same.box;
                        scene.townItems = townNpcs();
                    } else {
                        interaction.leaveTown();
                    }
                }
                interaction.resetFocus();
                renderChrome();
                draw();
            },
            // Called when the tab is shown: the frame has a size only once it is visible.
            show: function () {
                renderer.readPalette(section);
                viewport.measure();
                if (!viewport.fitted) {
                    viewport.fitView();
                } else {
                    if (viewport.mode === 'town') { viewport.clampTown(); } else { viewport.clampView(); }
                    draw();
                }
            },
            // A new opening: no NPCs and the world map. The places stay; they come from the game, not the save.
            // The maps come again with the opening, and until the player picks one the NPCs choose it again.
            clear: function () {
                pickedMap = false;
                npcs = [];
                scene.placed = [];
                renderer.clear();
                viewport.reset();
                scene.townItems = [];
                terrain.clearUnanswered();
                renderChrome();
                list.textContent = '';
                hiddenNote.textContent = '';
                interaction.clear();
                draw();
            },
            screenOf: renderer.screenOf,
            // Open a town by name when it has a local map.
            openTown: function (name) {
                var found = townNamed(name);
                interaction.openTown(found);
                return !!found;
            },
            // Centre the world camera on a game position.
            zoomTo: function (x, y, zoom) {
                interaction.leaveTown();
                viewport.view.s = viewport.fitScale * zoom;
                viewport.clampView();
                var point = project(x, y);
                viewport.view.ox = viewport.width / 2 - point.x * viewport.view.s;
                viewport.view.oy = viewport.height / 2 - point.y * viewport.view.s;
                viewport.clampView();
                draw();
            },
            // Report the visible map and keyboard target.
            state: function () {
                return {
                    mode: viewport.mode, town: viewport.town ? viewport.town.name : null,
                    zoom: viewport.mode === 'town' ? viewport.tview.s / viewport.tview.fit : viewport.worldZoom(), focus: interaction.focusIndex(),
                    towns: scene.towns.map(function (entry) { return entry.name + ' (' + entry.buildings.length + ')'; }), markers: scene.markers.length
                };
            },
            setTerrain: terrain.setTerrain,
            setMapIcons: terrain.setMapIcons,
            setLocalMaps: terrain.setLocalMaps,
            localMapState: terrain.localMapState,
            terrainState: terrain.terrainState
        };
        // Kept on the section for checks of the projection; nothing in the page reads it.
        section.chimBglMap = api;
        return api;
    }

    window.ChimBglMap = {
        create: create, project: project, MAP: MAP, TERRAIN_SRC: parts.TERRAIN_SRC, LOCALMAP_SRC: parts.LOCALMAP_SRC
    };
}());
