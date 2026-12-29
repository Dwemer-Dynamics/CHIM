/* Background Life map: canvas layers, NPC pins, place labels and hit testing. */
(function () {
    'use strict';
    var parts = window.ChimBglMapParts;
    var DETAIL = parts.DETAIL;
    // Pins closer than this on screen, in CSS pixels, are drawn as one.
    var GROUP_PX = 12;
    // Opacity of the pin of a place the player has not discovered.
    var UNDISCOVERED_ALPHA = 0.5;
    var PIN_RADIUS = 7;
    // How far fanned NPC pins sit from their building, in CSS pixels.
    var FAN_PX = 17;
    var BUILDING_PX = 6;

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

    // Keep labels clear of occupied screen rectangles.
    function overlaps(box, taken) {
        for (var i = 0; i < taken.length; i++) {
            var other = taken[i];
            if (box.x < other.x + other.w && other.x < box.x + box.w && box.y < other.y + other.h && other.y < box.y + box.h) { return true; }
        }
        return false;
    }

    // Keep the pin and place targets from the last draw for pointer and keyboard input.
    function createRenderer(viewport, context, layers, terrain, scene) {
        var groups = [], spots = [], palette = {};
        var townScreen = viewport.townScreen, toScreen = viewport.toScreen, worldZoom = viewport.worldZoom;

        // Read theme colours again whenever the map tab is shown.
        function readPalette(section) {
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

        // Whether a world marker of this kind is drawn at the current zoom.
        function shown(kind) {
            if (kind === 'capital') { return true; }
            return worldZoom() >= (kind === 'town' ? DETAIL.town : DETAIL.place);
        }

        // Places a label clear of earlier ones: right of its pin, then left, above, below. When none fits,
        // the label is left out.
        function placeLabel(text, x, y, r, font, color, taken) {
            context.font = font;
            var w = context.measureText(text).width, h = parseFloat(/(\d+(\.\d+)?)px/.exec(font)[1]) + 4;
            var tries = [[x + r + 5, y - h / 2], [x - r - 5 - w, y - h / 2], [x - w / 2, y - r - 4 - h], [x - w / 2, y + r + 4]];
            for (var i = 0; i < tries.length; i++) {
                var labelBox = {x: tries[i][0], y: tries[i][1], w: w, h: h};
                if (labelBox.x < 2 || labelBox.y < 2 || labelBox.x + w > viewport.width - 2 || labelBox.y + h > viewport.height - 2 || overlaps(labelBox, taken)) { continue; }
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

        // Fall back to a haloed dot for places without a usable icon.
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
            scene.placed.forEach(function (item) {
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

        // Locate the pin containing a focused roster entry.
        function groupOf(item) {
            for (var i = 0; i < groups.length; i++) {
                if (groups[i].items.indexOf(item) >= 0) { return groups[i]; }
            }
            return null;
        }

        // Find the focused building or town even when its icon is hidden.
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

        // The pin's coloured wedges reflect its NPCs' states.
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

        // Shared pins show the first name and a count of the others.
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

        // Paint terrain before places, pins and names.
        function drawWorld() {
            terrain.drawWorld(palette);
            spots = [];
            var labels = {capital: [], town: [], place: []};
            var markerSpots = [];
            var zoom = worldZoom();
            scene.markers.forEach(function (marker) {
                if (!shown(marker.kind)) { return; }
                var at = toScreen(marker.point);
                if (at.x < -40 || at.y < -40 || at.x > viewport.width + 40 || at.y > viewport.height + 40) { return; }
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
            scene.towns.forEach(function (entry) {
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

        // Place buildings, NPCs and labels over the town ground.
        function drawTown() {
            var gradient = context.createLinearGradient(0, 0, 0, viewport.height);
            gradient.addColorStop(0, palette.groundTop);
            gradient.addColorStop(1, palette.groundBottom);
            context.fillStyle = gradient;
            context.fillRect(0, 0, viewport.width, viewport.height);
            spots = viewport.town.buildings.map(function (building) {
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
            terrain.drawTown(ground, tracePath, palette);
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
            buildTownGroups(scene.townItems);
            groups.forEach(drawPin);
            // Names of buildings with roster NPCs first, then the NPCs, then the other buildings, each clear
            // of the pins, the buildings and earlier names.
            var taken = pinBoxes().concat(spots.map(function (spot) {
                return {x: spot.x - BUILDING_PX - 1, y: spot.y - BUILDING_PX - 1, w: BUILDING_PX * 2 + 2, h: BUILDING_PX * 2 + 2};
            }));
            var occupied = function (spot) { return scene.townItems.some(function (item) { return item.building === spot.building; }); };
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

        // North stays fixed while the player pans the town.
        function drawCompass() {
            context.save();
            context.translate(viewport.width - 34, 46);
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

        // Start each frame in CSS pixels before drawing the active map.
        function draw() {
            context.setTransform(viewport.ratio, 0, 0, viewport.ratio, 0, 0);
            context.textAlign = 'left';
            context.fillStyle = palette.frame;
            context.fillRect(0, 0, viewport.width, viewport.height);
            if (viewport.mode === 'town') { drawTown(); } else { drawWorld(); }
        }

        // Ring the keyboard target and return its position for the card.
        function highlight(focused) {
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
            return target;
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

        return {
            readPalette: readPalette, draw: draw, highlight: highlight, hitTest: hitTest,
            // Forget hit targets even when a hidden canvas cannot redraw yet.
            clear: function () {
                groups = [];
                spots = [];
            },
            // Where an NPC's pin is on the canvas, in CSS pixels, or null: for checks of the projection.
            screenOf: function (id) {
                for (var i = 0; i < groups.length; i++) {
                    for (var j = 0; j < groups[i].items.length; j++) {
                        if (groups[i].items[j].npc.id === id) { return {x: groups[i].x, y: groups[i].y}; }
                    }
                }
                return null;
            }
        };
    }

    parts.PIN_RADIUS = PIN_RADIUS;
    parts.createRenderer = createRenderer;
}());
