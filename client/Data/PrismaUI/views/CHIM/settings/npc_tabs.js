// Handle the NPC history, schedules and travel requests and their independent replies.
window.ChimSettings.createNpcTabs = function (session, editor, edits, sendCommand, render, confirmVisit) {
    'use strict';

    var {byId, el, clear, nextNumber, OUTCOME_TEXT} = window.ChimSettings;
    var {hasEdits} = edits;

    // The number of the newest side read of each kind in this opening; an answer with any other
    // number is ignored.
    var sideReceipts = {history: '', schedules: ''};
    // The Schedules tab of the NPC editor: the NPC's schedules as last read.
    var schedulesTab = {status: 'idle', data: null};
    // The number of the last history event sent; it is not reset with an opening, because the
    // plugin forgets it only on a close or page reload, after which this page starts again too.
    var injectWrite = '';
    // Visit, Teleport and Return: the number of the last one sent, the one awaited and its outcome.
    var moveWrite = '';
    var npcMove = {pending: '', note: '', kind: ''};
    // What is said for each way a move can end.
    var MOVE_TEXT = {
        absent: 'This NPC is not in the world right now.',
        blocked: 'This NPC cannot be moved right now.',
        no_return: 'Nothing to send back. This NPC was not brought here.',
        full: 'Too many NPCs are away from home. Send some of them back first.',
        busy: 'A save is still running. Try again in a moment.'
    };
    // The History tab of the NPC editor: one page of events and the type shown. The filter only hides
    // events of the page already read; the server is asked for every type.
    var historyTab = newHistory();
    // What each history event type is called.
    var HISTORY_LABELS = {dialogue: 'Dialogue', ambient_dialogue: 'Ambient Dialogue', menu_dialogue: 'Menu Dialogue', location: 'Location',
        'npc.action': 'NPC Action', 'player.action': 'Player Action', 'book.read': 'Book Read', 'time.skip': 'Time Skip',
        'editor.event': 'Editor Note', other: 'Other'};

    // Only a new opening restarts side-read numbering. Changing NPCs keeps it monotonic.
    function resetOpening() {
        resetSideTabs();
        sideReceipts = {history: '', schedules: ''};
    }

    // ---- Side tabs ---------------------------------------------------------------------------

    // Forgets what the History, Schedules and Actions tabs showed. Used when the editor closes or
    // reads its NPC: an answer still on its way then finds nothing waiting for it.
    function resetSideTabs() {
        historyTab = newHistory();
        byId('history-type').value = '';
        byId('history-inject-text').value = '';
        npcMove = {pending: '', note: '', kind: ''};
        schedulesTab = {status: 'idle', data: null};
    }

    // Sends one side read with the next number of its kind. It names the NPC read the editor
    // shows, so the plugin can tell a read asked for an earlier NPC from this one.
    function sendSideRead(what, command) {
        command.action = 'relation';
        command.what = what;
        command.read = session.request;
        command.request = nextNumber(sideReceipts[what]);
        sideReceipts[what] = command.request;
        return sendCommand(command);
    }

    // The first time a side tab is shown for an NPC, its first read starts: the newest events for
    // History, the schedules for Schedules.
    function startSideTab() {
        var isLoaded = editor.id && session.store.npc && session.store.npc.id === editor.id && session.view.status === 'ready' && session.view.what === 'npc';
        if (isLoaded && editor.tab === 'history' && historyTab.status === 'idle') { readHistory(); }
        if (isLoaded && editor.tab === 'schedules' && schedulesTab.status === 'idle') { readSchedules(); }
    }

    // ---- Visit, Teleport and Return -------------------------------------------------------------

    // Sends one move of the NPC the editor shows.
    function startMove(op) {
        if (npcMove.pending || edits.saving || !editor.id || !session.store.npc || session.store.npc.id !== editor.id) { return; }
        // Visit closes the window, so unsaved edits are asked about first, as when closing.
        if (op === 'visit' && hasEdits()) {
            confirmVisit();
            return;
        }
        sendMove(op);
    }

    // Sends one move of the NPC the editor shows, without asking anything.
    function sendMove(op) {
        var command = {action: 'npcMove', op: op, id: editor.id, write: nextNumber(moveWrite)};
        moveWrite = command.write;
        npcMove = {pending: command.write, note: 'Working...', kind: ''};
        if (!sendCommand(command)) {
            npcMove = {pending: '', note: OUTCOME_TEXT.not_sent, kind: 'error'};
        }
        render();
    }

    // Draws the three move buttons and the line that says how the last move ended.
    function renderMoves(npc) {
        var travel = npc.travel;
        var busy = !!npcMove.pending || edits.saving;
        byId('npc-visit').disabled = busy || !travel.present;
        byId('npc-teleport').disabled = busy || !travel.present;
        byId('npc-return').disabled = busy || !travel.present || !travel.canReturn;
        var status = byId('npc-move-status');
        status.textContent = npcMove.note || (travel.present ? '' : MOVE_TEXT.absent);
        status.className = 'action-status ' + npcMove.kind;
    }

    // Takes how a move ended. Only the move awaited counts.
    window.chimConfigMoveResult = function (json) {
        var result;
        try { result = JSON.parse(json); } catch (error) { return; }
        if (!result || !session.active || session.retired || result.opening !== session.opening || !npcMove.pending || result.write !== npcMove.pending
            || typeof result.outcome !== 'string') {
            return;
        }
        if (session.store.npc && typeof result.canReturn === 'boolean') { session.store.npc.travel.canReturn = result.canReturn; }
        var done = {visit: 'You travelled to this NPC.', teleport: 'This NPC was brought to you.', 'return': 'This NPC was moved back.'};
        npcMove = result.outcome === 'done' ? {pending: '', note: done[result.op] || 'Done.', kind: 'ok'}
            : {pending: '', note: 'Not moved. ' + (MOVE_TEXT[result.outcome] || OUTCOME_TEXT[result.outcome] || OUTCOME_TEXT.invalid), kind: 'error'};
        render();
    };

    // ---- Schedules -----------------------------------------------------------------------------

    // Reads the NPC's schedules. What was shown leaves the screen.
    function readSchedules() {
        if (!editor.id) { return; }
        schedulesTab = {status: sendSideRead('schedules', {}) ? 'loading' : 'error', data: null};
        render();
    }

    // A minute of the game day as a 24-hour clock time.
    function clockOf(minute) {
        var hours = Math.floor(minute / 60);
        var minutes = minute % 60;
        return (hours < 10 ? '0' : '') + hours + ':' + (minutes < 10 ? '0' : '') + minutes;
    }

    // A length in game minutes, in hours and minutes.
    function lengthOf(minutes) {
        var hours = Math.floor(minutes / 60);
        var rest = minutes % 60;
        return hours ? hours + ' h' + (rest ? ' ' + rest + ' min' : '') : rest + ' min';
    }

    // Draws the Schedules tab: one card per schedule, in the order the server keeps them.
    function renderSchedules() {
        var list = byId('schedules-list');
        clear(list);
        var data = schedulesTab.status === 'ready' ? schedulesTab.data : null;
        byId('schedules-count').textContent = data ? data.schedules.length + ' of ' + data.max + ' CHIM schedules used' : 'Schedules';
        byId('schedules-refresh').disabled = schedulesTab.status === 'loading';
        if (schedulesTab.status === 'loading' || schedulesTab.status === 'idle') {
            list.appendChild(el('p', 'loading-row', 'Loading schedules...'));
            return;
        }
        if (!data) {
            list.appendChild(el('p', 'field-note error', schedulesTab.status === 'malformed' ? 'Could not show this. Press Refresh to try again.'
                : 'The schedules could not be read. Press Refresh to try again.'));
            return;
        }
        if (data.availability) list.appendChild(el('p', 'field-note', data.availability));
        if (!data.schedules.length && !(data.skyrim || []).length) {
            list.appendChild(el('p', 'field-note', 'This NPC has no schedules in this playthrough.'));
        }
        data.schedules.concat(data.skyrim || []).sort(function (a, b) { return a.arrive - b.arrive; }).forEach(function (schedule) {
            var row = el('article', 'history-event');
            row.setAttribute('role', 'listitem');
            if (schedule.label) {
                var nativeHead = el('div', 'history-event-head');
                nativeHead.appendChild(el('span', 'pill', 'Skyrim'));
                nativeHead.appendChild(el('strong', '', schedule.label));
                row.appendChild(nativeHead);
                row.appendChild(el('p', 'history-event-text', schedule.detail));
                list.appendChild(row);
                return;
            }
            row.id = 'schedule-' + schedule.id;
            var head = el('div', 'history-event-head');
            head.appendChild(el('span', 'pill', 'CHIM'));
            var statusText = schedule.status || (schedule.enabled ? 'On' : 'Off');
            var statusClass = 'pill';
            if (schedule.enabled && !/^completed$/i.test(statusText)) { statusClass = 'pill good'; }
            head.appendChild(el('span', statusClass, statusText));
            head.appendChild(el('span', 'pill nearby', schedule.kind === 'stay' ? 'Stay' : 'Visit'));
            head.appendChild(el('strong', '', schedule.name));
            row.appendChild(head);
            if (schedule.conflict) row.appendChild(el('p', 'history-event-text', schedule.conflict));
            // Sets out "travel" minutes before arriving, and leaves once the stay is over. The place key
            // (a form or place id) is not shown.
            var setsOut = (schedule.arrive - schedule.travel + 1440) % 1440;
            var leaves = (schedule.arrive + schedule.duration) % 1440;
            var place = schedule.name ? '' : ' at an unnamed place';
            row.appendChild(el('p', 'history-event-text', 'Sets out at ' + clockOf(setsOut) + ' (' + lengthOf(schedule.travel) + ' of travel), arrives at '
                + clockOf(schedule.arrive) + place + (schedule.kind === 'stay' ? ', stays until ' : ', leaves by ') + clockOf(leaves) + '.'));
            list.appendChild(row);
        });
    }

    // True when data has the parts the Schedules tab draws.
    function isValidSchedules(data) {
        return !!data && Array.isArray(data.schedules) && typeof data.max === 'number' && data.schedules.every(function (schedule) {
            return schedule && typeof schedule.id === 'string' && typeof schedule.name === 'string' && typeof schedule.destination === 'string'
                && (schedule.kind === 'visit' || schedule.kind === 'stay') && typeof schedule.enabled === 'boolean'
                && [schedule.arrive, schedule.travel, schedule.duration].every(function (value) { return typeof value === 'number' && value >= 0; });
        });
    }

    // ---- History -------------------------------------------------------------------------------

    // The History tab before anything was read.
    function newHistory() {
        return {status: 'idle', data: null, offset: 0, injecting: '', note: '', noteKind: ''};
    }

    // Sends the typed event for the NPC on screen. The text stays in the box until it is stored.
    function injectHistory() {
        var text = byId('history-inject-text').value;
        if (!editor.id || !session.canSave || historyTab.injecting || !text.trim()) { return; }
        var command = {action: 'historyInject', read: session.request, write: nextNumber(injectWrite), text: text};
        injectWrite = command.write;
        historyTab.injecting = command.write;
        historyTab.note = 'Adding...';
        historyTab.noteKind = '';
        if (!sendCommand(command)) {
            historyTab.injecting = '';
            historyTab.note = 'Not added. ' + OUTCOME_TEXT.not_sent;
            historyTab.noteKind = 'error';
        }
        render();
    }

    // How an injected event ended. A stored one clears the box and reads the newest page again.
    function takeInject(answer) {
        if (!historyTab.injecting || answer.request !== historyTab.injecting || typeof answer.status !== 'string') { return; }
        historyTab.injecting = '';
        if (answer.status === 'saved') {
            byId('history-inject-text').value = '';
            historyTab.note = 'Added. This NPC will remember it.';
            historyTab.noteKind = 'ok';
            historyTab.offset = 0;
            readHistory();
            return;
        }
        historyTab.note = 'Not added. ' + (answer.status === 'refused'
            ? 'Talk to this NPC in game first, then try again.'
            : OUTCOME_TEXT[answer.status] || OUTCOME_TEXT.unknown);
        historyTab.noteKind = 'error';
        render();
    }

    // Reads one page of the NPC's events at the current offset. What was shown leaves the screen.
    function readHistory() {
        if (!editor.id) { return; }
        historyTab.status = sendSideRead('history', {offset: historyTab.offset}) ? 'loading' : 'error';
        historyTab.data = null;
        render();
    }

    // Draws the History tab: the events of the page read that match the chosen type, and paging.
    function renderHistory() {
        var list = byId('history-list');
        var wanted = byId('history-type').value;
        clear(list);
        if (historyTab.status === 'loading' || historyTab.status === 'idle') {
            list.appendChild(el('p', 'loading-row', 'Loading history...'));
        } else if (historyTab.status === 'error') {
            list.appendChild(el('p', 'field-note error', 'The history could not be read. Press Refresh to try again.'));
        } else if (historyTab.status === 'missing') {
            list.appendChild(el('p', 'field-note error', 'Missing: the CHIM server does not have the playthrough of this game or this NPC.'));
        } else if (historyTab.status === 'malformed') {
            list.appendChild(el('p', 'field-note error', 'Could not show this. Press Refresh to try again.'));
        } else {
            var shownEvents = historyTab.data.events.filter(function (event) { return !wanted || event.type === wanted; });
            if (!historyTab.data.events.length) {
                list.appendChild(el('p', 'field-note', 'No events are stored for this NPC.'));
            } else if (!shownEvents.length) {
                list.appendChild(el('p', 'field-note', 'No events of this type on this page.'));
            }
            shownEvents.forEach(function (event) {
                var row = el('article', 'history-event');
                row.setAttribute('role', 'listitem');
                row.id = 'history-event-' + event.id;
                var head = el('div', 'history-event-head');
                head.appendChild(el('span', 'pill' + (event.type === 'editor.event' ? ' nearby' : ''), HISTORY_LABELS[event.type] || HISTORY_LABELS.other));
                if (event.time) {
                    // Cut after the hour and minute, wherever they sit: "4E 201-08-17 19:05:12" -> "4E 201-08-17 19:05".
                    head.appendChild(el('span', '', event.time.replace('T', ' ').replace(/(\d{1,2}:\d{2})(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/, '$1')));
                }
                if (event.recipients) { head.appendChild(el('span', '', 'Shared with ' + event.recipients + (event.recipients === 1 ? ' NPC' : ' NPCs'))); }
                row.appendChild(head);
                row.appendChild(el('p', 'history-event-text', event.text === null ? '(No text)' : event.text));
                list.appendChild(row);
            });
        }
        var data = historyTab.status === 'ready' ? historyTab.data : null;
        var pages = data ? Math.max(1, Math.ceil(data.total / data.pageSize)) : 1;
        var current = data ? Math.floor(data.offset / data.pageSize) + 1 : 1;
        byId('history-page-label').textContent = 'Page ' + current + ' of ' + pages + (data ? ' (' + data.total + ' events)' : '');
        byId('history-previous').disabled = !data || current <= 1;
        byId('history-next').disabled = !data || current >= pages;
        byId('history-refresh').disabled = historyTab.status === 'loading';
        var injectNote = byId('history-inject-note');
        injectNote.textContent = historyTab.note;
        injectNote.className = 'save-note' + (historyTab.noteKind ? ' ' + historyTab.noteKind : '');
        byId('history-inject-send').disabled = !session.canSave || !!historyTab.injecting;
    }

    // True when data has the parts the History tab draws.
    function isValidHistory(data) {
        return !!data && Array.isArray(data.events) && typeof data.total === 'number' && typeof data.offset === 'number' && data.pageSize > 0
            && data.events.every(function (event) {
                return event && typeof event.id === 'number' && typeof event.type === 'string' && typeof event.time === 'string'
                    && (event.text === null || typeof event.text === 'string') && (event.recipients === null || typeof event.recipients === 'number');
            });
    }

    // Takes the answer of a side read. Only the newest read of its kind in this opening is waited for.
    window.chimConfigSetRelation = function (json) {
        var answer;
        try { answer = JSON.parse(json); } catch (error) { return; }
        if (answer && session.active && !session.retired && answer.opening === session.opening && answer.what === 'historyInject') {
            takeInject(answer);
            return;
        }
        if (!answer || !session.active || session.retired || answer.opening !== session.opening || !editor.id
            || ['history', 'schedules'].indexOf(answer.what) < 0 || answer.request !== sideReceipts[answer.what]
            || ['ready', 'missing', 'malformed', 'error'].indexOf(answer.status) < 0) {
            return;
        }
        if (answer.what === 'schedules') {
            if (schedulesTab.status !== 'loading') { return; }
            var isSchedules = answer.status === 'ready' && isValidSchedules(answer.data);
            schedulesTab = {status: answer.status === 'ready' && !isSchedules ? 'malformed' : answer.status, data: isSchedules ? answer.data : null};
        } else {
            if (historyTab.status !== 'loading') { return; }
            var isPage = answer.status === 'ready' && isValidHistory(answer.data) && answer.data.offset === historyTab.offset;
            historyTab.status = answer.status === 'ready' && !isPage ? 'malformed' : answer.status;
            historyTab.data = isPage ? answer.data : null;
        }
        render();
    };

    // The side tabs keep their buttons while the NPC changes.
    function bindActions() {
        // History: the type filter only redraws; Refresh, Newer and Older read a page.
        byId('history-type').addEventListener('change', function () { render(); });
        byId('history-refresh').addEventListener('click', readHistory);
        byId('history-inject-send').addEventListener('click', injectHistory);
        byId('schedules-refresh').addEventListener('click', readSchedules);
        byId('npc-visit').addEventListener('click', function () { startMove('visit'); });
        byId('npc-teleport').addEventListener('click', function () { startMove('teleport'); });
        byId('npc-return').addEventListener('click', function () { startMove('return'); });
        byId('history-previous').addEventListener('click', function () {
            historyTab.offset = Math.max(0, historyTab.offset - historyTab.data.pageSize);
            readHistory();
        });
        byId('history-next').addEventListener('click', function () {
            historyTab.offset += historyTab.data.pageSize;
            readHistory();
        });
    }

    return {
        bindActions, resetOpening, resetSideTabs, startSideTab, renderHistory, renderSchedules, renderMoves, sendMove,
        // The shell waits for travel before handing off to the web settings.
        get moving() { return !!npcMove.pending; }
    };
};
