/* Background Life map: world projection, town and world cameras, and canvas sizing. */
(function () {
    'use strict';
    // The world view's frame: a grid of width x height map pixels over these game coordinates of the map
    // shown. x grows to the east (right) and y to the north (up), so the grid's y is inverted. Skyrim's is
    // the in-game world map's; another map's is its cells from the registry (setFrame changes it in place).
    var SKYRIM_FRAME = {width: 1950, height: 1625, xMin: -225242, xMax: 217068, yMin: -164195, yMax: 204675};
    var MAP = {width: 1950, height: 1625, xMin: -225242, xMax: 217068, yMin: -164195, yMax: 204675};
    // Skyrim's map root, as native code names worldspaces: the runtime FormID in eight hex digits.
    var SKYRIM_WORLD = '0000003C';
    // The closest zoom, as a multiple of the zoom that fits the whole map.
    var MAX_ZOOM = 8;
    // Zooms, as multiples of the fitted map, from which towns, other places and their names appear.
    var DETAIL = {town: 1.4, place: 2.5, label: 3.2};
    // Town zoom is relative to the fitted town. A world cell spans 4096 game units.
    var TOWN_MIN = 0.6;
    var TOWN_MAX = 6;
    var CELL = 4096;

    // Where Tamriel coordinates fall on the world view's frame, in map pixels.
    function project(x, y) {
        return {
            x: (x - MAP.xMin) / (MAP.xMax - MAP.xMin) * MAP.width,
            y: (MAP.yMax - y) / (MAP.yMax - MAP.yMin) * MAP.height
        };
    }

    // Change the shared frame in place so existing references to ChimBglMap.MAP stay current.
    function setFrame(next) {
        var frameBox = SKYRIM_FRAME;
        var cells = next.cells;
        if (next.world !== SKYRIM_WORLD && cells) {
            var xMin = cells.x0 * CELL, xMax = (cells.x1 + 1) * CELL;
            var yMin = cells.y0 * CELL, yMax = (cells.y1 + 1) * CELL;
            frameBox = {width: 1950, height: Math.max(200, Math.round(1950 * (yMax - yMin) / (xMax - xMin))), xMin: xMin, xMax: xMax, yMin: yMin, yMax: yMax};
        }
        MAP.width = frameBox.width;
        MAP.height = frameBox.height;
        MAP.xMin = frameBox.xMin;
        MAP.xMax = frameBox.xMax;
        MAP.yMin = frameBox.yMin;
        MAP.yMax = frameBox.yMax;
    }

    // Each canvas has its own transforms and remembers the world view behind an open town.
    function createViewport(frame, canvas, draw) {
        var view = {s: 1, ox: 0, oy: 0}, tview = {s: 1, ox: 0, oy: 0, fit: 1};
        var worldBefore = null;
        var viewport = {
            width: 0, height: 0, ratio: 1, mode: 'world', town: null, box: null,
            view: view, tview: tview, fitScale: 1, fitted: false,
            measure: measure, clampView: clampView, clampTown: clampTown, fitView: fitView,
            zoomAt: zoomAt, panBy: panBy, toScreen: toScreen, townScreen: townScreen,
            worldZoom: worldZoom, visibleUnits: visibleUnits, reveal: reveal,
            openTown: openTown, leaveTown: leaveTown, reset: reset
        };

        // Size the backing canvas in device pixels, keeping input coordinates in CSS pixels.
        function measure() {
            var rect = frame.getBoundingClientRect();
            var nextWidth = Math.max(1, Math.round(rect.width));
            var nextHeight = Math.max(1, Math.round(rect.height));
            viewport.ratio = window.devicePixelRatio || 1;
            if (nextWidth === viewport.width && nextHeight === viewport.height && canvas.width === Math.round(nextWidth * viewport.ratio)) { return false; }
            viewport.width = nextWidth;
            viewport.height = nextHeight;
            canvas.width = Math.round(viewport.width * viewport.ratio);
            canvas.height = Math.round(viewport.height * viewport.ratio);
            canvas.style.width = viewport.width + 'px';
            canvas.style.height = viewport.height + 'px';
            return true;
        }

        // Keeps the zoom between the fitted map and MAX_ZOOM, and the map inside the frame: an axis
        // that is smaller than the frame is centred, a larger one may not show empty space at an edge.
        function clampView() {
            viewport.fitScale = Math.min(viewport.width / MAP.width, viewport.height / MAP.height);
            view.s = Math.min(viewport.fitScale * MAX_ZOOM, Math.max(viewport.fitScale, view.s));
            var w = MAP.width * view.s, h = MAP.height * view.s;
            view.ox = w <= viewport.width ? (viewport.width - w) / 2 : Math.min(0, Math.max(viewport.width - w, view.ox));
            view.oy = h <= viewport.height ? (viewport.height - h) / 2 : Math.min(0, Math.max(viewport.height - h, view.oy));
        }

        // Keeps the town's zoom in range and its middle on screen.
        function clampTown() {
            tview.fit = Math.min(viewport.width / (viewport.box.x1 - viewport.box.x0), viewport.height / (viewport.box.y1 - viewport.box.y0));
            tview.s = Math.min(tview.fit * TOWN_MAX, Math.max(tview.fit * TOWN_MIN, tview.s));
            var middleX = (viewport.box.x1 - viewport.box.x0) / 2 * tview.s, middleY = (viewport.box.y1 - viewport.box.y0) / 2 * tview.s;
            tview.ox = Math.min(viewport.width - middleX, Math.max(-middleX, tview.ox));
            tview.oy = Math.min(viewport.height - middleY, Math.max(-middleY, tview.oy));
        }

        // Fit the active map to the measured frame.
        function fitView() {
            measure();
            if (viewport.mode === 'town') {
                tview.s = Math.min(viewport.width / (viewport.box.x1 - viewport.box.x0), viewport.height / (viewport.box.y1 - viewport.box.y0));
                tview.ox = (viewport.width - (viewport.box.x1 - viewport.box.x0) * tview.s) / 2;
                tview.oy = (viewport.height - (viewport.box.y1 - viewport.box.y0) * tview.s) / 2;
                clampTown();
            } else {
                view.s = Math.min(viewport.width / MAP.width, viewport.height / MAP.height);
                viewport.fitted = true;
                clampView();
            }
            draw();
        }

        // Zooms by factor, keeping the point under (cx, cy) in place.
        function zoomAt(factor, cx, cy) {
            var current = viewport.mode === 'town' ? tview : view;
            var before = current.s;
            current.s = before * factor;
            if (viewport.mode === 'town') { clampTown(); } else { clampView(); }
            var applied = current.s / before;
            current.ox = cx - (cx - current.ox) * applied;
            current.oy = cy - (cy - current.oy) * applied;
            if (viewport.mode === 'town') { clampTown(); } else { clampView(); }
            draw();
        }

        // Move the active camera within its limits.
        function panBy(dx, dy) {
            if (viewport.mode === 'town') {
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
            return {x: tview.ox + (x - viewport.box.x0) * tview.s, y: tview.oy + (viewport.box.y1 - y) * tview.s};
        }

        // Zoom thresholds are multiples of the fitted world.
        function worldZoom() {
            return view.s / viewport.fitScale;
        }

        // The game units on the canvas and game units per CSS pixel. On the world map only the frame's extent
        // counts: the terrain never shows past its edges.
        function visibleUnits() {
            if (viewport.mode === 'town') {
                return {x0: viewport.box.x0 - tview.ox / tview.s, x1: viewport.box.x0 + (viewport.width - tview.ox) / tview.s,
                    y0: viewport.box.y1 - (viewport.height - tview.oy) / tview.s, y1: viewport.box.y1 + tview.oy / tview.s, perPx: 1 / tview.s};
            }
            var ux = (MAP.xMax - MAP.xMin) / MAP.width, uy = (MAP.yMax - MAP.yMin) / MAP.height;
            var left = Math.max(0, -view.ox / view.s), right = Math.min(MAP.width, (viewport.width - view.ox) / view.s);
            var top = Math.max(0, -view.oy / view.s), bottom = Math.min(MAP.height, (viewport.height - view.oy) / view.s);
            return {x0: MAP.xMin + left * ux, x1: MAP.xMin + right * ux, y0: MAP.yMax - bottom * uy, y1: MAP.yMax - top * uy, perPx: ux / view.s};
        }

        // Keeps the focused entry on screen, panning only when it is not. A town that is hidden at the
        // current zoom brings the zoom up to where towns show.
        function reveal(entry) {
            if (viewport.mode === 'town') {
                var x = entry.building ? entry.building.x : entry.npc.pos.x, y = entry.building ? entry.building.y : entry.npc.pos.y;
                var at = townScreen(x, y);
                if (at.x < 24 || at.y < 24 || at.x > viewport.width - 24 || at.y > viewport.height - 24) {
                    tview.ox += viewport.width / 2 - at.x;
                    tview.oy += viewport.height / 2 - at.y;
                    clampTown();
                }
                return;
            }
            var point = entry.item ? entry.item.point : entry.town.point;
            if (entry.town && !entry.town.capital && worldZoom() < DETAIL.town) {
                var before = toScreen(point);
                view.s = viewport.fitScale * DETAIL.town;
                clampView();
                view.ox = before.x - point.x * view.s;
                view.oy = before.y - point.y * view.s;
                clampView();
            }
            var screen = toScreen(point);
            if (screen.x < 24 || screen.y < 24 || screen.x > viewport.width - 24 || screen.y > viewport.height - 24) {
                view.ox += viewport.width / 2 - screen.x;
                view.oy += viewport.height / 2 - screen.y;
                clampView();
            }
        }

        // Save the world camera only when crossing into a town.
        function openTown(next) {
            if (viewport.mode === 'world') { worldBefore = {s: view.s, ox: view.ox, oy: view.oy}; }
            viewport.mode = 'town';
            viewport.town = next;
            viewport.box = next.box;
        }

        // Back to the world as it was before the town opened.
        function leaveTown() {
            if (viewport.mode !== 'town') { return null; }
            var left = viewport.town;
            viewport.mode = 'world';
            viewport.town = null;
            viewport.box = null;
            if (worldBefore) {
                view.s = worldBefore.s;
                view.ox = worldBefore.ox;
                view.oy = worldBefore.oy;
            } else {
                view.s = viewport.fitScale * 4;
                view.ox = viewport.width / 2 - left.point.x * view.s;
                view.oy = viewport.height / 2 - left.point.y * view.s;
            }
            clampView();
            return left;
        }

        // A new opening or a world change needs a fresh fit.
        function reset() {
            viewport.fitted = false;
            viewport.mode = 'world';
            viewport.town = null;
            viewport.box = null;
            worldBefore = null;
        }

        return viewport;
    }

    window.ChimBglMapParts = {
        MAP: MAP, SKYRIM_WORLD: SKYRIM_WORLD, CELL: CELL, MAX_ZOOM: MAX_ZOOM, TOWN_MIN: TOWN_MIN, DETAIL: DETAIL,
        project: project, setFrame: setFrame, createViewport: createViewport
    };
}());
