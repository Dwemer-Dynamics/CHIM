/* Background Life page. Every value comes from the native view through chimBglSetState,
   chimBglSetWrite, chimBglSetRun, chimBglSetHistory, chimBglSetPlaces (the map's places, read
   from the game once per opening), chimBglSetLocalMaps (the game's own local maps saved on the
   player's visits, once per opening) and chimBglSetTerrain (terrain tiles built from the game's own
   textures, as they become ready or are dropped); every action goes back through
   chimBglCommand. The page makes no requests and keeps no storage. Commands from an earlier opening,
   and answers to an earlier read, are ignored. Server text is only ever set as plain text.

   Commands, each with the opening of the last state:
     {"action": "close"}                            close the page
     {"action": "refresh", "request"}               read the roster again
     {"action": "enrol", "write"}                   enrol the NPC under the crosshair
     {"action": "remove", "write", "id"}            take NPC id off the roster
     {"action": "run", "run", "id"}                 queue a Run now for NPC id
     {"action": "history", "history", "id", "offset"}  read a page of NPC id's History ("0" is the first)
     {"action": "server" | "serverHistory"}         close and open the server's page (or its History)
     {"action": "terrain", "level", "x0", "y0", "x1", "y1"}  build or find the terrain tiles of one level,
                                                    south-west cells x0..x1, y0..y1 (numbers)
*/
(function () {
    'use strict';
    var STATES = {travel: 'Travelling', stay: 'Staying', own: 'Own Routine'};
    var STAY_WORDS = {sleep: 'Sleeping at', eat: 'Eating at', work: 'Working at', socialize: 'With others at'};
    // The roster's routine words for the server's schedule, control and relation tokens (its NPC editor's terms).
    var SCHEDULE_WORDS = {standard: 'Standard schedule', daily: 'Daily schedule'};
    var CONTROL_WORDS = {observe: 'Observe', drive: 'Drive'};
    var RELATION_WORDS = {companion: 'Companion', detached: 'Detached'};
    var MESSAGES = {
        error: 'Background Life is unavailable.',
        stale: 'The server follows another game. Load the save again, then press Refresh.',
        unsupported: "This server doesn't offer the in-game roster yet. Update CHIM in DwemerDistro, or press Open On Server."
    };
    // The web History's names for each kind of entry.
    // The inception entry is shown as Start; the kind itself stays inception.
    var KINDS = {thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move', conversation: 'Conversation', encounter: 'Encounter', inception: 'Start'};
    var HISTORY_MESSAGES = {
        error: "History couldn't be read.",
        stale: 'The server follows another game. Load the save again, then press Refresh.',
        unsupported: "This server doesn't offer in-game History yet. Update CHIM in DwemerDistro, or press Open On Server."
    };
    var number = /^(0|[1-9][0-9]{0,19})$/;
    var characterId = /^[1-9][0-9]{0,18}$/;
    var opening = '', request = '', write = '0', active = false, retired = false, pendingWrite = '';
    var npcs = [], target = null, selectedId = '', currentTab = 'roster';
    // Run now: the newest receipt, and per NPC id the pending receipt or the last outcome shown in its row.
    var runSerial = '0', runs = {};
    // History: the NPC shown, its entries so far, the next page and the newest read asked for.
    var historySerial = '0', history = {id: '', name: '', entries: [], keys: {}, nextOffset: null, capped: false, pending: '', status: ''};
    var panel = document.getElementById('bgl-panel');
    var rows = document.getElementById('bgl-rows');
    var status = document.getElementById('bgl-status');
    var enrol = document.getElementById('bgl-enrol');
    var tabs = Array.prototype.slice.call(document.querySelectorAll('.bgl-tab'));
    var sections = {roster: document.getElementById('bgl-roster'), map: document.getElementById('bgl-map'), history: document.getElementById('bgl-history')};
    // The map tab's renderer (bgl_map.js), when this build ships it.
    var map = window.ChimBglMap ? window.ChimBglMap.create(sections.map, {onOpen: openInRoster, onHistory: openHistory, onTerrain: askTerrain}) : null;
    var historyNpc = document.getElementById('bgl-history-npc');
    var historyList = document.getElementById('bgl-history-list');
    var historyState = document.getElementById('bgl-history-state');
    var historyMore = document.getElementById('bgl-history-more');
    var historyCount = document.getElementById('bgl-history-count');

    // Decimal receipts stay exact even beyond JavaScript's integer precision.
    function newer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // The next decimal receipt after value, or '' past the 64-bit range.
    function next(value) {
        var digits = (value || '0').split(''), i = digits.length - 1;
        while (i >= 0 && digits[i] === '9') { digits[i--] = '0'; }
        if (i < 0) { digits.unshift('1'); } else { digits[i] = String(Number(digits[i]) + 1); }
        var result = digits.join('');
        return result.length > 20 || newer(result, '18446744073709551615') ? '' : result;
    }

    function command(action, extra) {
        if (active && typeof window.chimBglCommand === 'function') {
            var message = {action: action, opening: opening};
            Object.keys(extra || {}).forEach(function (key) { message[key] = extra[key]; });
            window.chimBglCommand(JSON.stringify(message));
        }
    }

    function element(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function sentence(text) {
        return text ? text.charAt(0).toUpperCase() + text.slice(1) : '';
    }

    // What Background Life has the NPC do now, in words; '' when the state badge already says it all.
    // The badge already says Travelling or Staying, so a plain trip reads "To Riverwood" and a plain
    // stay only names the place; going home, sleeping, eating, working and company keep their words.
    function doing(npc) {
        var drive = npc.drive;
        if (!drive || !drive.action) { return ''; }
        var place = drive.place || 'An unknown place';
        if (drive.action === 'travel') {
            if (drive.home) { return 'Going home to ' + (drive.place || 'an unknown place'); }
            return 'To ' + (drive.place || 'an unknown place');
        }
        var words = STAY_WORDS[drive.intent];
        if (!words) {
            // A plain stay at the Last Seen place would show the place twice in the row.
            if (drive.place && drive.place === npc.place) { return ''; }
            return place;
        }
        return words + ' ' + (drive.place || 'an unknown place');
    }

    // Where the game says the NPC is now, when that adds to the server's last-seen place.
    function now(npc) {
        if (!npc.found) { return 'Not found in this game'; }
        var pos = npc.pos;
        if (pos.interior && pos.cell && pos.cell !== npc.place) { return 'Now indoors: ' + pos.cell; }
        if (pos.interior) { return 'Now indoors'; }
        if (pos.map === 'other' && pos.worldspace) { return 'Now in ' + pos.worldspace; }
        return '';
    }

    // An in-game date and time; the era and year ("4E 201") never break across lines.
    function when(clock) {
        return clock && clock.date ? clock.date.replace(/(\d+E) (\d+)/, '$1\u00a0$2') + (clock.time ? ', ' + clock.time : '') : '';
    }

    // A map root as native code names it: the worldspace's runtime FormID in eight hex digits.
    var worldKey = /^[0-9A-F]{8}$/;

    // Checks one row as the native view builds it; a page never shows a row of another shape.
    function validNpc(npc) {
        return npc && typeof npc.id === 'string' && characterId.test(npc.id) && typeof npc.name === 'string'
            && typeof STATES[npc.state] === 'string' && typeof npc.found === 'boolean' && typeof npc.runPending === 'boolean'
            && npc.pos && (['other', 'none'].indexOf(npc.pos.map) >= 0 || worldKey.test(npc.pos.map)) && typeof npc.pos.x === 'number'
            && typeof npc.pos.y === 'number' && isFinite(npc.pos.x) && isFinite(npc.pos.y) && typeof npc.pos.interior === 'boolean'
            && typeof npc.pos.cell === 'string' && typeof npc.pos.worldspace === 'string' && typeof npc.pos.source === 'string'
            && (npc.place === null || typeof npc.place === 'string')
            && (npc.seen === null || (typeof npc.seen === 'object' && typeof npc.seen.near === 'boolean'))
            && (npc.lastRun === null || typeof npc.lastRun === 'object')
            && (npc.drive === null || typeof npc.drive === 'object');
    }

    function showMessage(text, retry) {
        document.getElementById('bgl-message-text').textContent = text;
        document.getElementById('bgl-retry').hidden = !retry;
        document.getElementById('bgl-message').hidden = false;
    }

    function setBusy(busy) {
        panel.classList.toggle('is-stale', busy);
        if (busy) { panel.setAttribute('aria-busy', 'true'); } else { panel.removeAttribute('aria-busy'); }
    }

    function renderTarget() {
        var line = document.getElementById('bgl-target');
        line.textContent = '';
        enrol.hidden = true;
        if (!target) {
            line.textContent = 'To enrol an NPC, look at them, then open this page.';
            return;
        }
        line.appendChild(document.createTextNode(target.fromWheel ? 'Selected NPC: ' : 'Under the crosshair: '));
        line.appendChild(element('strong', '', target.name || 'Unnamed NPC'));
        if (target.enrolled) {
            line.appendChild(document.createTextNode(' (on the roster)'));
            return;
        }
        enrol.hidden = false;
        enrol.disabled = pendingWrite !== '';
        enrol.textContent = 'Enrol ' + (target.name || 'NPC');
    }

    function renderRows() {
        rows.textContent = '';
        npcs.forEach(function (npc) {
            var row = element('tr');
            row.dataset.id = npc.id;
            if (npc.id === selectedId) { row.className = 'is-selected'; }
            var name = element('td', 'bgl-name');
            var title = element('strong', '', npc.name);
            title.title = npc.name;
            title.tabIndex = -1;
            // Every row keeps the rounded frame; the silhouette shows when there is no picture or it fails.
            var frame = element('span', 'list-portrait');
            frame.setAttribute('aria-hidden', 'true');
            frame.innerHTML = '<svg viewBox="0 0 44 44"><path d="M22 7a9 9 0 1 1 0 18 9 9 0 1 1 0-18z M5 44q1-16 17-16t17 16z"/></svg>';
            if (typeof npc.portrait === 'string' && npc.portrait.startsWith('http://')) {
                var portrait = document.createElement('img');
                portrait.alt = '';
                portrait.loading = 'lazy';
                portrait.addEventListener('error', function () {
                    if (!this.onerror) { this.remove(); }
                });
                window.chimPortrait(portrait, npc.livePortrait, npc.portrait);
                frame.appendChild(portrait);
            }
            name.appendChild(frame);
            name.appendChild(title);
            row.appendChild(name);

            var modes = element('td', 'bgl-routine');
            // Every NPC here is on Background Life, so that word is left out of the routine.
            // A routine of only "Background Life" leaves nothing to say, shown as a dash, not a blank cell.
            // The relation stays one short word ("Friendly", not "friendly to the player") so rows keep to one line.
            var relation = RELATION_WORDS[npc.relation] || sentence(String(npc.relation || '').split(' ')[0]);
            modes.textContent = [SCHEDULE_WORDS[npc.schedule] || sentence(npc.schedule), CONTROL_WORDS[npc.control] || sentence(npc.control),
                relation].filter(function (part) {
                return part && String(part).toLowerCase() !== 'background life';
            }).join(' · ') || '—';
            row.appendChild(modes);

            var state = element('td');
            var badge = element('span', 'bgl-state-badge bgl-' + npc.state, STATES[npc.state]);
            state.appendChild(badge);
            if (doing(npc)) { state.appendChild(element('small', '', doing(npc))); }
            row.appendChild(state);

            var seen = element('td');
            seen.appendChild(element('span', '', npc.seen === null ? 'No position yet' : (npc.place || 'Unknown place')));
            if (npc.seen !== null) {
                // The date and time stay on one line; only "near the player" may wrap after them.
                var seenWhen = element('small');
                seenWhen.appendChild(element('span', 'bgl-when', when(npc.seen)));
                if (npc.seen.near) { seenWhen.appendChild(document.createTextNode(' · near the player')); }
                seen.appendChild(seenWhen);
            }
            if (now(npc)) { seen.appendChild(element('small', 'bgl-now', now(npc))); }
            row.appendChild(seen);

            var run = element('td');
            if (npc.lastRun === null) {
                run.textContent = 'Never';
            } else {
                var label = 'Failed';
                if (npc.lastRun.status === 'done') {
                    label = npc.lastRun.trigger === 'manual' ? 'Done (manual)' : 'Done';
                }
                run.appendChild(element('span', '', label));
                run.appendChild(element('small', 'bgl-when', when(npc.lastRun)));
            }
            row.appendChild(run);

            var actions = element('td', 'bgl-actions');
            var buttons = element('div', 'bgl-action-buttons');
            var runState = runs[npc.id] || null;
            var sending = !!(runState && runState.pending);
            var runNow = element('button', 'btn-action', sending ? 'Queuing...' : (npc.runPending ? 'Queued' : 'Run'));
            runNow.type = 'button';
            runNow.disabled = sending || npc.runPending;
            runNow.title = npc.runPending ? 'A run is already queued. Runs at the next update.'
                : 'Queue a Background Life run for ' + npc.name + ' now';
            runNow.addEventListener('click', function () { startRun(npc); });
            buttons.appendChild(runNow);
            var historyButton = element('button', 'btn-action', 'History');
            historyButton.type = 'button';
            historyButton.title = 'Show what ' + npc.name + ' thought, wrote and did';
            historyButton.addEventListener('click', function () { openHistory(npc.id); });
            buttons.appendChild(historyButton);
            actions.appendChild(buttons);
            // Only the confirming Remove inside the row is red.
            var remove = element('button', 'btn-action', 'Remove');
            remove.type = 'button';
            remove.disabled = !npc.found || pendingWrite !== '';
            remove.title = npc.found ? 'Take ' + npc.name + ' off the Background Life roster' : 'This NPC is not in this game.';
            remove.addEventListener('click', function () { askRemove(actions, npc); });
            buttons.appendChild(remove);
            if (runState && runState.message) {
                var note = element('small', 'bgl-run-note' + (runState.outcome === 'queued' || runState.pending ? '' : ' is-refused'), runState.message);
                note.setAttribute('role', 'status');
                actions.appendChild(note);
            }
            row.appendChild(actions);
            rows.appendChild(row);
        });
        document.getElementById('bgl-roster').querySelector('.bgl-table-wrap').hidden = npcs.length === 0;
        // An empty roster is said in the Roster tab only, so the Map and History tabs stay usable.
        document.getElementById('bgl-empty').hidden = npcs.length !== 0;
    }

    // Remove asks once, inside the row; Cancel or Escape puts the buttons back.
    function askRemove(cell, npc) {
        cell.textContent = '';
        cell.classList.add('is-confirming');
        cell.appendChild(element('span', 'bgl-confirm-text', 'Remove ' + npc.name + '?'));
        var yes = element('button', 'btn-danger', 'Remove');
        yes.type = 'button';
        var no = element('button', 'btn-action', 'Cancel');
        no.type = 'button';
        yes.addEventListener('click', function () { startWrite('remove', npc); });
        no.addEventListener('click', function () { renderRows(); focusRow(npc.id); });
        cell.appendChild(yes);
        cell.appendChild(no);
        no.focus();
    }

    function startWrite(action, npc) {
        if (!active || retired || pendingWrite !== '') { return; }
        var serial = next(write);
        if (!serial) { return; }
        write = serial;
        pendingWrite = serial;
        status.textContent = action === 'enrol' ? 'Enrolling ' + (target ? target.name : 'NPC') + '...' : 'Removing ' + npc.name + '...';
        renderRows();
        renderTarget();
        command(action, action === 'remove' ? {write: serial, id: npc.id} : {write: serial});
    }

    function focusRow(id) {
        var row = rows.querySelector('tr[data-id="' + id + '"] strong');
        if (row) { row.focus(); }
    }

    // Run now for one NPC. Rows of other NPCs stay usable while it is sent.
    function startRun(npc) {
        if (!active || retired || (runs[npc.id] && runs[npc.id].pending) || npc.runPending) { return; }
        var serial = next(runSerial);
        if (!serial) { return; }
        runSerial = serial;
        // The button says Queuing... meanwhile; the row's note waits for the answer.
        runs[npc.id] = {serial: serial, pending: true, outcome: '', message: ''};
        renderRows();
        focusRun(npc.id);
        command('run', {run: serial, id: npc.id});
    }

    function focusRun(id) {
        var button = rows.querySelector('tr[data-id="' + id + '"] .bgl-action-buttons button');
        if (button && !button.disabled) { button.focus(); } else { focusRow(id); }
    }

    function npcById(id) {
        for (var i = 0; i < npcs.length; i++) { if (npcs[i].id === id) { return npcs[i]; } }
        return null;
    }

    // The NPC picker lists the roster; an NPC chosen before a refresh stays chosen while still listed.
    function renderHistoryPicker() {
        historyNpc.textContent = '';
        npcs.forEach(function (npc) {
            var option = element('option', '', npc.name);
            option.value = npc.id;
            historyNpc.appendChild(option);
        });
        historyNpc.disabled = npcs.length === 0;
        if (history.id && npcById(history.id)) { historyNpc.value = history.id; }
    }

    function setHistoryState(text) {
        historyState.textContent = text;
        historyState.hidden = !text;
    }

    function renderHistory() {
        historyList.textContent = '';
        history.entries.forEach(function (entry) {
            var item = element('li', 'bgl-entry bgl-entry-' + entry.kind);
            var head = element('div', 'bgl-entry-head');
            head.appendChild(element('span', 'bgl-kind bgl-kind-' + entry.kind, KINDS[entry.kind]));
            head.appendChild(element('span', 'bgl-entry-time', when(entry) || 'Unknown time'));
            item.appendChild(head);
            if (entry.title) { item.appendChild(element('strong', 'bgl-entry-title', entry.title)); }
            if (entry.text) { item.appendChild(element('p', 'bgl-entry-text', entry.text)); }
            if (entry.note) { item.appendChild(element('small', 'bgl-entry-note', entry.note)); }
            historyList.appendChild(item);
        });
        var loading = history.pending !== '';
        historyMore.hidden = history.nextOffset === null || !!history.status;
        historyMore.disabled = loading;
        historyMore.textContent = loading && history.entries.length > 0 ? 'Loading...' : 'Load More';
        var name = history.name || (npcById(history.id) || {}).name || 'this NPC';
        if (history.status) {
            setHistoryState(HISTORY_MESSAGES[history.status] || HISTORY_MESSAGES.error);
        } else if (loading && history.entries.length === 0) {
            setHistoryState('Loading...');
        } else if (!history.id) {
            setHistoryState(npcs.length === 0 ? 'No NPCs yet. Look at an NPC, then press Enrol.' : 'Choose an NPC to see their history.');
        } else if (history.entries.length === 0) {
            setHistoryState(name + ' has no Background Life entries yet.');
        } else if (history.nextOffset === null && history.capped) {
            setHistoryState('Showing the newest 200. Press Open On Server for more.');
        } else {
            setHistoryState('');
        }
    }

    // Reads the first page (more false) or the next page of the chosen NPC's History.
    function loadHistory(id, more) {
        if (!active || retired || !id) { return; }
        if (more && (history.pending !== '' || history.nextOffset === null || history.id !== id)) { return; }
        var serial = next(historySerial);
        if (!serial) { return; }
        historySerial = serial;
        if (!more) {
            history = {id: id, name: (npcById(id) || {}).name || '', entries: [], keys: {}, nextOffset: null, capped: false, pending: '', status: ''};
        }
        history.pending = serial;
        history.status = '';
        var offset = more ? history.nextOffset : '0';
        renderHistory();
        command('history', {history: serial, id: id, offset: offset});
    }

    // A roster row, a map pin or its card opens that NPC's History.
    function openHistory(id) {
        if (!npcById(id)) { return; }
        selectedId = id;
        // Loaded first, so the tab does not also load its default NPC.
        loadHistory(id, false);
        selectTab('history');
        historyNpc.value = id;
        historyNpc.focus();
    }

    function validEntry(entry) {
        return entry && typeof entry.key === 'string' && typeof KINDS[entry.kind] === 'string' && typeof entry.text === 'string'
            && (entry.date === null || typeof entry.date === 'string') && (entry.time === null || typeof entry.time === 'string')
            && (entry.title === null || typeof entry.title === 'string') && (entry.note === null || typeof entry.note === 'string');
    }

    // The map asks for terrain tiles; native code answers through chimBglSetTerrain.
    function askTerrain(range) {
        if (!retired) { command('terrain', range); }
    }

    // A pin or list entry of the map opens that NPC's row in the roster.
    function openInRoster(id) {
        selectedId = id;
        selectTab('roster');
        renderRows();
        var row = rows.querySelector('tr[data-id="' + id + '"]');
        if (row) {
            row.scrollIntoView({block: 'nearest'});
            focusRow(id);
        }
    }

    function selectTab(name, focus) {
        currentTab = name;
        tabs.forEach(function (tab) {
            var on = tab.dataset.tab === name;
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
            if (on && focus) { tab.focus(); }
        });
        Object.keys(sections).forEach(function (key) { sections[key].hidden = key !== name || !document.getElementById('bgl-message').hidden; });
        // One header Open On Server button stays in place; on the History tab it opens the server's History.
        document.getElementById('bgl-server').title = name === 'history'
            ? "Close this page and open the server's History" : "Close this page and open the server's Background Life page";
        if (name === 'map' && map) { map.show(); }
        // The History tab shows the chosen NPC, else the first on the roster.
        if (name === 'history' && !history.id && npcs.length > 0 && active && !retired) {
            var first = selectedId && npcById(selectedId) ? selectedId : npcs[0].id;
            historyNpc.value = first;
            loadHistory(first, false);
        }
    }

    window.chimBglSetState = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || typeof data.opening !== 'string' || !number.test(data.opening)
            || typeof data.request !== 'string' || !number.test(data.request)
            || ['loading', 'ready', 'error', 'stale', 'unsupported', 'closed'].indexOf(data.status) < 0) { return; }
        if (newer(data.opening, opening)) {
            if (data.status !== 'loading') { return; }
            opening = data.opening;
            request = '';
            active = true;
            retired = false;
            pendingWrite = '';
            npcs = [];
            target = null;
            selectedId = '';
            runSerial = '0';
            runs = {};
            historySerial = '0';
            history = {id: '', name: '', entries: [], keys: {}, nextOffset: null, capped: false, pending: '', status: ''};
            status.textContent = '';
            rows.textContent = '';
            historyNpc.textContent = '';
            historyList.textContent = '';
            historyCount.textContent = '';
            if (map) { map.clear(); }
            selectTab('roster');
            document.getElementById('bgl-tab-roster').focus();
        } else if (data.opening !== opening || !active || (retired && data.status !== 'closed')) { return; }
        if (newer(request, data.request)) { return; }
        request = data.request;
        document.getElementById('bgl-loading').hidden = true;
        document.getElementById('bgl-message').hidden = true;
        if (data.status === 'closed') {
            active = false;
            rows.textContent = '';
            historyList.textContent = '';
            if (map) { map.clear(); }
            return;
        }
        if (data.status === 'loading') {
            // Rows already shown stay, dimmed, until the answer replaces them.
            if (npcs.length > 0) {
                setBusy(true);
            } else {
                document.getElementById('bgl-loading').hidden = false;
            }
            return;
        }
        setBusy(false);
        var payload = data.data;
        if (data.status !== 'ready' || !payload || !Array.isArray(payload.npcs) || payload.npcs.length > 200
            || !payload.npcs.every(validNpc)
            || (payload.target !== null && (typeof payload.target !== 'object' || typeof payload.target.name !== 'string'))) {
            npcs = [];
            rows.textContent = '';
            if (map) { map.clear(); }
            showMessage(MESSAGES[data.status] || MESSAGES.error, true);
            selectTab(currentTab);
            return;
        }
        var firstRoster = target === null;
        npcs = payload.npcs;
        target = payload.target;
        document.getElementById('bgl-truncated').hidden = payload.truncated !== true;
        renderTarget();
        renderRows();
        renderHistoryPicker();
        renderHistory();
        if (map) { map.setNpcs(npcs); }
        selectTab(currentTab);
        if (firstRoster && target && target.fromWheel && currentTab === 'roster') {
            if (npcById(target.id)) { openInRoster(target.id); }
            else if (!enrol.hidden && !enrol.disabled) { enrol.focus(); }
        }
    };

    // The map's places as BglPlaces builds them; the limits are its own.
    function finiteNumber(value) {
        return typeof value === 'number' && isFinite(value);
    }

    function validPlaceName(value) {
        return typeof value === 'string' && value.length > 0 && value.length <= 200;
    }

    function validPlaces(places) {
        return !!places && Array.isArray(places.markers) && places.markers.length <= 4000 && Array.isArray(places.towns) && places.towns.length <= 400
            && places.markers.every(function (marker) {
                return marker && validPlaceName(marker.name) && ['capital', 'town', 'place'].indexOf(marker.kind) >= 0 && finiteNumber(marker.x) && finiteNumber(marker.y)
                    && typeof marker.discovered === 'boolean' && worldKey.test(marker.map);
            })
            && places.towns.every(function (town) {
                return town && validPlaceName(town.name) && typeof town.capital === 'boolean' && typeof town.discovered === 'boolean' && worldKey.test(town.map)
                    && finiteNumber(town.x) && finiteNumber(town.y)
                    && Array.isArray(town.buildings) && town.buildings.length <= 120 && town.buildings.every(function (building) {
                        return building && validPlaceName(building.name) && finiteNumber(building.x) && finiteNumber(building.y)
                            && Array.isArray(building.doors) && building.doors.length >= 1 && building.doors.length <= 8 && building.doors.every(function (door) {
                                return Array.isArray(door) && door.length === 2 && finiteNumber(door[0]) && finiteNumber(door[1]);
                            });
                    });
            });
    }

    window.chimBglSetPlaces = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || data.opening !== opening || !active || retired || !map || !validPlaces(data.places)) { return; }
        map.setPlaces(data.places);
    };

    // Terrain tiles as BackgroundLifeView::sendTerrain builds them, all of one worldspace: ready [level, x, y, src];
    // missing and retry (dropped from native code's full queue, to ask for again) [level, x, y]. A worldspace's
    // grid may start at any cell, so the cells are only checked to be whole numbers in range.
    function validTile(entry, withSource) {
        if (!Array.isArray(entry) || entry.length !== (withSource ? 4 : 3) || [4, 8, 16, 32].indexOf(entry[0]) < 0) { return false; }
        for (var i = 1; i <= 2; i++) {
            if (typeof entry[i] !== 'number' || entry[i] % 1 !== 0 || entry[i] < -1024 || entry[i] > 1024) { return false; }
        }
        return !withSource || (typeof entry[3] === 'string' && window.ChimBglMap.TERRAIN_SRC.test(entry[3])
            && entry[3].indexOf('/' + entry[0] + '.' + entry[1] + '.' + entry[2] + '.') > 0);
    }

    // A saved local map as BglLocalMap::payload builds it.
    function validPoint(point) {
        return Array.isArray(point) && point.length === 2 && point.every(function (value) {
            return typeof value === 'number' && isFinite(value) && Math.abs(value) < 1e6;
        });
    }

    function validLocalMap(entry) {
        return !!entry && typeof entry.town === 'string' && entry.town.length > 0 && entry.town.length <= 96
            && typeof entry.src === 'string' && window.ChimBglMap.LOCALMAP_SRC.test(entry.src)
            && validPoint(entry.nw) && validPoint(entry.ne) && validPoint(entry.sw)
            && [entry.w, entry.h].every(function (side) { return typeof side === 'number' && side % 1 === 0 && side > 0 && side <= 4096; })
            && typeof entry.day === 'number' && isFinite(entry.day) && typeof entry.date === 'string' && entry.date.length <= 64;
    }

    // The game's own map icons, converted by the server from this game's map.swf: {"opening", "icons": {type: svg}}.
    window.chimBglSetMapIcons = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || data.opening !== opening || !active || retired || !map || !data.icons || typeof data.icons !== 'object'
            || Object.keys(data.icons).length > 100) { return; }
        map.setMapIcons(data.icons);
    };

    window.chimBglSetLocalMaps = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        var maps = data && data.localMaps;
        if (!data || data.opening !== opening || !active || retired || !map || !maps || !maps.now || !Array.isArray(maps.maps) || maps.maps.length > 200
            || typeof maps.now.day !== 'number' || !isFinite(maps.now.day) || typeof maps.now.date !== 'string' || maps.now.date.length > 64
            || !maps.maps.every(validLocalMap)) { return; }
        map.setLocalMaps(maps.maps, maps.now);
    };

    window.chimBglSetTerrain = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || data.opening !== opening || !active || retired || !map || !Array.isArray(data.tiles) || !Array.isArray(data.missing)
            || !Array.isArray(data.retry) || data.tiles.length + data.missing.length + data.retry.length > 64
            || !data.tiles.every(function (entry) { return validTile(entry, true); })
            || !data.missing.every(function (entry) { return validTile(entry, false); })
            || !data.retry.every(function (entry) { return validTile(entry, false); })) { return; }
        map.setTerrain(data.tiles, data.missing, data.retry, worldKey.test(data.world) ? data.world : null);
    };

    // The registry's maps as BackgroundLifeView::readMaps sends them, for the map switcher.
    function validCells(cells) {
        return !!cells && ['x0', 'y0', 'x1', 'y1'].every(function (key) {
            return typeof cells[key] === 'number' && cells[key] % 1 === 0 && Math.abs(cells[key]) <= 1024;
        }) && cells.x0 <= cells.x1 && cells.y0 <= cells.y1;
    }

    function validMap(entry) {
        return !!entry && typeof entry.id === 'string' && /^[a-z0-9][a-z0-9-]{0,63}$/.test(entry.id) && typeof entry.name === 'string'
            && entry.name.length > 0 && entry.name.length <= 128 && worldKey.test(entry.world) && validCells(entry.cells)
            && Array.isArray(entry.levels) && entry.levels.length > 0 && entry.levels.every(function (level) { return [4, 8, 16, 32].indexOf(level) >= 0; })
            && (!entry.grid || (typeof entry.grid.x0 === 'number' && typeof entry.grid.y0 === 'number' && entry.grid.x0 % 1 === 0 && entry.grid.y0 % 1 === 0));
    }

    window.chimBglSetMaps = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || data.opening !== opening || !active || retired || !map || !Array.isArray(data.maps) || data.maps.length > 32) { return; }
        // A malformed entry is left out rather than losing every map.
        var maps = data.maps.filter(validMap);
        if (maps.length > 0) { map.setMaps(maps); }
    };

    window.chimBglSetWrite = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || data.opening !== opening || !active || retired || typeof data.write !== 'string' || data.write !== pendingWrite
            || ['done', 'refused', 'unknown', 'not_sent'].indexOf(data.outcome) < 0 || typeof data.message !== 'string') { return; }
        pendingWrite = '';
        status.textContent = data.outcome === 'done' ? 'Saved. Reading the roster again...' : data.message;
        renderRows();
        renderTarget();
    };

    window.chimBglSetRun = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || data.opening !== opening || !active || retired || typeof data.run !== 'string' || typeof data.id !== 'string'
            || !runs[data.id] || runs[data.id].serial !== data.run || !runs[data.id].pending
            || ['queued', 'refused', 'unknown', 'not_sent'].indexOf(data.outcome) < 0 || typeof data.message !== 'string') { return; }
        var hadFocus = rows.contains(document.activeElement);
        runs[data.id] = {serial: data.run, pending: false, outcome: data.outcome, message: data.message};
        renderRows();
        if (hadFocus) { focusRun(data.id); }
    };

    window.chimBglSetHistory = function (json) {
        var data;
        try { data = JSON.parse(json); } catch (error) { return; }
        if (!data || data.opening !== opening || !active || retired || typeof data.history !== 'string' || data.history !== history.pending
            || ['loading', 'ready', 'error', 'stale', 'unsupported'].indexOf(data.status) < 0) { return; }
        if (data.status === 'loading') { return; }
        history.pending = '';
        var payload = data.data;
        if (data.status !== 'ready' || !payload || payload.id !== history.id || !Array.isArray(payload.entries) || payload.entries.length > 50
            || !payload.entries.every(validEntry) || (payload.nextOffset !== null && (typeof payload.nextOffset !== 'string' || !number.test(payload.nextOffset)))) {
            history.status = data.status === 'ready' ? 'error' : data.status;
            renderHistory();
            return;
        }
        if (typeof payload.name === 'string' && payload.name) { history.name = payload.name; }
        // A page read after new entries arrived can repeat older ones; each is shown once.
        payload.entries.forEach(function (entry) {
            if (!history.keys[entry.key]) {
                history.keys[entry.key] = true;
                history.entries.push(entry);
            }
        });
        history.nextOffset = payload.nextOffset;
        history.capped = payload.capped === true;
        history.status = '';
        renderHistory();
    };

    function refresh() {
        if (!active || retired) { return; }
        var serial = next(request);
        if (!serial) { return; }
        request = serial;
        if (npcs.length > 0) {
            setBusy(true);
        } else {
            document.getElementById('bgl-message').hidden = true;
            document.getElementById('bgl-loading').hidden = false;
        }
        command('refresh', {request: serial});
        // On the History tab the shown NPC is read again from the newest entry.
        if (currentTab === 'history' && history.id) { loadHistory(history.id, false); }
    }

    function closePage() {
        command('close');
        retired = true;
        rows.textContent = '';
        historyList.textContent = '';
        if (map) { map.clear(); }
    }

    function openServer(history) {
        command(history ? 'serverHistory' : 'server');
        retired = true;
    }

    document.getElementById('bgl-refresh').addEventListener('click', refresh);
    document.getElementById('bgl-retry').addEventListener('click', refresh);
    document.getElementById('bgl-close').addEventListener('click', closePage);
    document.getElementById('bgl-server').addEventListener('click', function () { openServer(currentTab === 'history'); });
    enrol.addEventListener('click', function () { startWrite('enrol', null); });
    historyNpc.addEventListener('change', function () {
        if (historyNpc.value) {
            selectedId = historyNpc.value;
            loadHistory(historyNpc.value, false);
        }
    });
    historyMore.addEventListener('click', function () { loadHistory(history.id, true); });
    tabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { selectTab(tab.dataset.tab); });
        tab.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
                event.preventDefault();
                var step = event.key === 'ArrowRight' ? 1 : tabs.length - 1;
                selectTab(tabs[(index + step) % tabs.length].dataset.tab, true);
            }
        });
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' && event.keyCode !== 27) { return; }
        event.preventDefault();
        var confirming = rows.querySelector('.is-confirming');
        if (confirming) {
            var id = confirming.parentNode.dataset.id;
            renderRows();
            focusRow(id);
            return;
        }
        closePage();
    });

    // The host may give this page focus only after its state receiver and Escape handler are ready.
    window.chimBglVersion = 8;
}());
