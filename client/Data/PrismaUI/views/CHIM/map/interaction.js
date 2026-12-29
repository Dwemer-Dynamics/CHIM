/* Background Life map: keyboard and pointer input, focus, town navigation and hover cards. */
(function () {
    'use strict';
    var parts = window.ChimBglMapParts;
    var MAX_ZOOM = parts.MAX_ZOOM, TOWN_MIN = parts.TOWN_MIN, PIN_RADIUS = parts.PIN_RADIUS;
    // How far an arrow key pans and how much one wheel notch or +/- zooms.
    var PAN_STEP = 80;
    var ZOOM_STEP = 1.25;
    // A wheel past the closest zoom opens the town whose marker is this close to the cursor, in CSS pixels.
    var OPEN_TOWN_PX = 160;
    var STAY_WORDS = {sleep: 'sleeping at', eat: 'eating at', work: 'working at', socialize: 'with others at', relax: 'staying at'};

    // Build a map control or a piece of the hover card.
    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    // Describe the NPC's current destination or activity on its card.
    function doing(npc) {
        var drive = npc.drive;
        if (!drive || !drive.action) { return ''; }
        var words = drive.action === 'travel' ? (drive.home ? 'Going home to' : 'Travelling to') : (STAY_WORDS[drive.intent] || 'staying at');
        words = words.charAt(0).toUpperCase() + words.slice(1);
        return words + ' ' + (drive.place || 'an unknown place');
    }

    // Bind a single set of listeners for the lifetime of this map.
    function createInteraction(controls, viewport, scene, renderer, actions) {
        var canvas = controls.canvas, card = controls.card;
        var onOpen = actions.onOpen, onHistory = actions.onHistory, draw = actions.draw;
        var view = viewport.view, tview = viewport.tview;
        var fitView = viewport.fitView, zoomAt = viewport.zoomAt, panBy = viewport.panBy;
        var clampTown = viewport.clampTown, clampView = viewport.clampView, reveal = viewport.reveal;
        var hitTest = renderer.hitTest;
        // Keyboard focus: an index into focusables(), or -1.
        var focusIndex = -1, hoverTarget = null, drag = null, cardKey = '';

        // Old hover and focus targets no longer refer to the refreshed roster or places.
        function resetFocus() {
            focusIndex = -1;
            hoverTarget = null;
        }

        // The card belongs to the previous map or opening.
        function clear() {
            resetFocus();
            cardKey = '';
            card.hidden = true;
        }

        // Rebuild the town's roster before fitting it and drawing the first frame.
        function openTown(next) {
            if (!next) { return; }
            viewport.openTown(next);
            scene.townItems = actions.townNpcs();
            resetFocus();
            cardKey = '';
            actions.renderChrome();
            fitView();
        }

        // Back to the world as it was before the town opened, with the town focused for the keyboard.
        function leaveTown() {
            var left = viewport.leaveTown();
            if (!left) { return; }
            scene.townItems = [];
            hoverTarget = null;
            cardKey = '';
            var entries = focusables();
            focusIndex = -1;
            for (var i = 0; i < entries.length; i++) {
                if (entries[i].town === left) { focusIndex = i; }
            }
            actions.renderChrome();
            draw();
        }

        // What Tab moves through: NPC pins and towns on the world map; buildings and NPCs in a town.
        function focusables() {
            if (viewport.mode === 'town') {
                var entries = viewport.town.buildings.map(function (building) { return {building: building}; });
                return entries.concat(scene.townItems.map(function (item) { return {item: item, npc: item.npc}; }));
            }
            return scene.placed.map(function (item) { return {item: item, npc: item.npc}; })
                .concat(scene.towns.map(function (entry) { return {town: entry}; }));
        }

        // Mouse hover takes over when keyboard focus leaves the canvas.
        function showFocus() {
            var entries = focusables();
            var focused = focusIndex >= 0 && focusIndex < entries.length && document.activeElement === canvas ? entries[focusIndex] : null;
            var target = renderer.highlight(focused);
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
                var inside = scene.townItems.filter(function (item) { return item.building === target.building; });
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
            if (left + cardWidth > viewport.width - 8) { left = target.x - r - 12 - cardWidth; }
            card.style.left = Math.max(8, Math.min(viewport.width - cardWidth - 8, left)) + 'px';
            card.style.top = Math.max(8, Math.min(viewport.height - cardHeight - 8, top)) + 'px';
        }

        // Show at most four NPCs with optional History buttons.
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

        // Shows the NPC and focuses its pin: in the open town when it is there, else on the world map at
        // three times the fitted zoom or more.
        function centreOn(item) {
            if (viewport.mode === 'town') {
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
            view.s = Math.max(view.s, viewport.fitScale * 3);
            clampView();
            view.ox = viewport.width / 2 - item.point.x * view.s;
            view.oy = viewport.height / 2 - item.point.y * view.s;
            clampView();
            focusIndex = scene.placed.indexOf(item);
            canvas.focus();
            draw();
        }

        // The town with buildings whose marker is nearest a screen point, within OPEN_TOWN_PX.
        function townNear(x, y) {
            var best = null, distance = OPEN_TOWN_PX;
            scene.towns.forEach(function (entry) {
                var at = viewport.toScreen(entry.point), d = Math.hypot(at.x - x, at.y - y);
                if (d < distance) {
                    distance = d;
                    best = entry;
                }
            });
            return best;
        }

        // Pointer coordinates stay in CSS pixels regardless of backing canvas size.
        function pointer(event) {
            var rect = canvas.getBoundingClientRect();
            return {x: event.clientX - rect.left, y: event.clientY - rect.top};
        }

        // ---- Input ----

        canvas.addEventListener('wheel', function (event) {
            event.preventDefault();
            var at = pointer(event);
            var factor = Math.pow(ZOOM_STEP, -event.deltaY / 100);
            if (viewport.mode === 'world' && factor > 1 && view.s >= viewport.fitScale * MAX_ZOOM * 0.999) {
                // Past the closest zoom: the local map of the town under the cursor.
                openTown(townNear(at.x, at.y));
                return;
            }
            if (viewport.mode === 'town' && factor < 1 && tview.s <= tview.fit * TOWN_MIN * 1.001) {
                leaveTown();
                return;
            }
            zoomAt(factor, at.x, at.y);
        }, {passive: false});
        canvas.addEventListener('pointerdown', function (event) {
            if (event.button !== 0) { return; }
            var at = pointer(event);
            var current = viewport.mode === 'town' ? tview : view;
            drag = {x: at.x, y: at.y, ox: current.ox, oy: current.oy, moved: false, id: event.pointerId};
            if (canvas.setPointerCapture) { canvas.setPointerCapture(event.pointerId); }
        });
        canvas.addEventListener('pointermove', function (event) {
            var at = pointer(event);
            if (drag) {
                if (!drag.moved && Math.hypot(at.x - drag.x, at.y - drag.y) > 4) { drag.moved = true; }
                if (drag.moved) {
                    var current = viewport.mode === 'town' ? tview : view;
                    current.ox = drag.ox + at.x - drag.x;
                    current.oy = drag.oy + at.y - drag.y;
                    if (viewport.mode === 'town') { clampTown(); } else { clampView(); }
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
        // Only a completed click can activate a target.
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
            if (viewport.mode === 'world' && target.items.length > 1 && view.s < viewport.fitScale * MAX_ZOOM) {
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
                zoomAt(ZOOM_STEP, viewport.width / 2, viewport.height / 2);
            } else if (key === '-' || key === '_' || key === 'Subtract') {
                event.preventDefault();
                zoomAt(1 / ZOOM_STEP, viewport.width / 2, viewport.height / 2);
            } else if (key === 'Home') {
                event.preventDefault();
                fitView();
            } else if ((key === 'Backspace' || key === 'Escape' || event.keyCode === 27) && viewport.mode === 'town') {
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
        controls.crumbWorld.addEventListener('click', function () {
            leaveTown();
            canvas.focus();
        });
        controls.zoomIn.addEventListener('click', function () { zoomAt(ZOOM_STEP, viewport.width / 2, viewport.height / 2); });
        controls.zoomOut.addEventListener('click', function () {
            if (viewport.mode === 'town' && tview.s <= tview.fit * TOWN_MIN * 1.001) {
                leaveTown();
                return;
            }
            zoomAt(1 / ZOOM_STEP, viewport.width / 2, viewport.height / 2);
        });
        controls.fit.addEventListener('click', fitView);

        return {
            openTown: openTown, leaveTown: leaveTown, centreOn: centreOn, showFocus: showFocus,
            clear: clear, resetFocus: resetFocus,
            // Expose the current index for the map's state check.
            focusIndex: function () { return focusIndex; }
        };
    }

    parts.element = element;
    parts.createInteraction = createInteraction;
}());
