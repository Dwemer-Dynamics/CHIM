/* Interact chooser. Native code pushes a small view model in through window.chimInteract.setModel and the
   page sends back at most one choice, one described action or one cancel per request through
   window.chimInteractCommand. The page decides nothing about what an action does: it shows what it is given,
   as plain text, and native code checks the echoed request, action, item and magic keys again before acting.
   It stores, fetches and schedules nothing; only the last unsent description is kept in memory for the next opening. */
(function () {
    'use strict';

    // The page version the plugin checks before opening, apart from the version of the messages below.
    var VIEW_VERSION = 4;
    var PROTOCOL_VERSION = 1;
    var COMMAND_FUNCTION = 'chimInteractCommand';
    var TOKEN = /^[A-Za-z0-9_.:-]{1,64}$/;
    var MAX_JSON_LENGTH = 65536;
    var MAX_ACTIONS = 16;
    var MAX_TARGET_LENGTH = 96;
    // Native code sends an action's description as its row text, so a label may be as long as one.
    var MAX_LABEL_LENGTH = 280;
    var MAX_DESCRIPTION_LENGTH = 280;
    var MAX_MESSAGE_LENGTH = 600;
    var MAX_INTENT_BYTES = 1000;
    var MAX_PICKER_ROWS = 300;
    var MAX_ITEM_COUNT = 100;
    // An Enter press that was already on its way, or is still held, when a state appears must not act on
    // it: not pick an action from a fresh list, and not close an outcome before it can be read.
    var SELECT_ARM_DELAY_MS = 350;

    // States that may start a new request; the others only update the request already on screen.
    var OPENING_STATES = {opening: true, choosing: true, unavailable: true};
    var KNOWN_STATES = {opening: true, choosing: true, awaiting: true, result: true, unavailable: true, closed: true};
    var OUTCOME_LABELS = {succeeded: 'Done', failed: 'Could not complete', skipped: 'Nothing happened', cancelled: 'Cancelled'};
    var TARGET_WORDS = {living: '', dead: ' (dead)', object: '', self: ''};

    var root = document.getElementById('chim-interact');
    var targetText = document.getElementById('interact-target');
    var statusText = document.getElementById('interact-status');
    var actionList = document.getElementById('interact-actions');
    var outcomeBox = document.getElementById('interact-outcome');
    var outcomeLabel = document.getElementById('interact-outcome-label');
    var outcomeMessage = document.getElementById('interact-outcome-message');
    var hintText = root.querySelector('.interact-hint');
    var cancelButton = document.getElementById('interact-cancel');
    var sendButton = document.getElementById('interact-send');
    var describeBox = document.getElementById('interact-describe');
    var intentField = document.getElementById('interact-intent');
    var itemButton = document.getElementById('interact-item');
    var magicButton = document.getElementById('interact-magic');
    var countWrap = document.getElementById('interact-count-wrap');
    var countField = document.getElementById('interact-count');
    var bytesText = document.getElementById('interact-bytes');
    var pickerBox = document.getElementById('interact-picker');
    var pickerSearch = document.getElementById('interact-picker-search');
    var pickerList = document.getElementById('interact-picker-list');

    var requestId = '';
    var viewState = 'closed';
    var actionIds = [];
    var shownActions = [];
    var chosenActionId = '';
    var chosenLabel = '';
    var choiceSent = false;
    var describeSent = false;
    var describeEnabled = false;
    var armedAt = 0;
    // The Item and Magic choices for this request, and the rows native code last sent for each picker.
    var chosenItem = null;
    var chosenMagic = null;
    var pickerKind = '';
    var pickerRows = {item: null, magic: null};
    // A description that was not carried out is offered again at the next opening.
    var keptDraft = '';

    // Keeps a native string only when it is present, short enough and not blank.
    function boundedText(value, maxLength) {
        if (typeof value !== 'string' || value.length > maxLength) { return null; }
        var trimmed = value.trim();
        return trimmed.length > 0 ? trimmed : null;
    }

    // UTF-8 length of a string, the unit the server counts the description in.
    function utf8Bytes(value) {
        if (typeof TextEncoder === 'function') { return new TextEncoder().encode(value).length; }
        return unescape(encodeURIComponent(value)).length;
    }

    // Reads the action list. Any malformed, oversized or repeated entry rejects the whole model, so the
    // player never sees a partial list that hides the action they expected.
    function readActions(list) {
        if (list === undefined) { return []; }
        if (!Array.isArray(list) || list.length > MAX_ACTIONS) { return null; }
        var seen = {};
        var actions = [];
        for (var index = 0; index < list.length; index += 1) {
            var entry = list[index];
            if (!entry || typeof entry !== 'object') { return null; }
            var label = boundedText(entry.label, MAX_LABEL_LENGTH);
            if (typeof entry.id !== 'string' || !TOKEN.test(entry.id) || seen[entry.id] || label === null) { return null; }
            var description = null;
            if (entry.description !== undefined && entry.description !== null && entry.description !== '') {
                description = boundedText(entry.description, MAX_DESCRIPTION_LENGTH);
                if (description === null) { return null; }
            }
            seen[entry.id] = true;
            actions.push({id: entry.id, label: label, description: description});
        }
        return actions;
    }

    // Reads an outcome. An unrecognised status is kept as "unknown" rather than dropped, so the player still
    // learns that something answered.
    function readResult(result) {
        if (!result || typeof result !== 'object') { return {status: 'unknown', message: null}; }
        var status = typeof result.status === 'string' && OUTCOME_LABELS.hasOwnProperty(result.status)
            ? result.status : 'unknown';
        return {status: status, message: boundedText(result.message, MAX_MESSAGE_LENGTH)};
    }

    // Validates and normalises a model. Accepts the object itself or its JSON text; returns null when
    // anything required is missing or out of bounds.
    function readModel(input) {
        var model = input;
        if (typeof input === 'string') {
            if (input.length > MAX_JSON_LENGTH) { return null; }
            try { model = JSON.parse(input); } catch (error) { return null; }
        }
        if (!model || typeof model !== 'object' || model.v !== PROTOCOL_VERSION) { return null; }
        if (typeof model.requestId !== 'string' || !TOKEN.test(model.requestId)) { return null; }
        if (typeof model.state !== 'string' || !KNOWN_STATES.hasOwnProperty(model.state)) { return null; }
        var actions = readActions(model.actions);
        if (actions === null) { return null; }
        var selected = typeof model.selectedActionId === 'string' && TOKEN.test(model.selectedActionId)
            ? model.selectedActionId : '';
        var describe = Boolean(model.describe && typeof model.describe === 'object' && model.describe.enabled === true);
        var targetKind = typeof model.targetKind === 'string' && TARGET_WORDS.hasOwnProperty(model.targetKind) ? model.targetKind : 'object';
        return {
            requestId: model.requestId,
            state: model.state,
            targetLabel: boundedText(model.targetLabel, MAX_TARGET_LENGTH),
            targetKind: targetKind,
            actions: actions,
            describe: describe,
            selectedActionId: selected,
            message: boundedText(model.message, MAX_MESSAGE_LENGTH),
            result: model.state === 'result' ? readResult(model.result) : null
        };
    }

    // Sends one small message to native code through the PrismaUI listener it registered.
    function send(message) {
        if (typeof window[COMMAND_FUNCTION] !== 'function') { return; }
        message.v = PROTOCOL_VERSION;
        message.requestId = requestId;
        window[COMMAND_FUNCTION](JSON.stringify(message));
    }

    function closePicker() {
        pickerKind = '';
        pickerBox.hidden = true;
        pickerList.textContent = '';
        pickerSearch.value = '';
    }

    // Removes everything from the panel, so a closed chooser never keeps an earlier target on the page.
    function hide() {
        if (describeEnabled && !describeSent && intentField.value.trim()) { keptDraft = intentField.value; }
        viewState = 'closed';
        root.hidden = true;
        root.setAttribute('data-state', 'closed');
        targetText.textContent = '';
        statusText.textContent = '';
        actionList.textContent = '';
        outcomeLabel.textContent = '';
        outcomeMessage.textContent = '';
        describeBox.hidden = true;
        closePicker();
        actionIds = [];
    }

    // The list entries currently on screen, in order.
    function options() {
        return Array.prototype.slice.call(actionList.querySelectorAll('.interact-action'));
    }

    // Moves keyboard focus to one list entry and marks it as the current choice for screen readers.
    function focusOption(option) {
        var all = options();
        for (var index = 0; index < all.length; index += 1) {
            var current = all[index] === option;
            all[index].setAttribute('aria-selected', current ? 'true' : 'false');
            all[index].tabIndex = current ? 0 : -1;
        }
        option.focus();
        if (typeof option.scrollIntoView === 'function') { option.scrollIntoView({block: 'nearest'}); }
    }

    // Builds the action list with text nodes only; labels and descriptions are never parsed as markup.
    function renderActions(actions) {
        actionList.textContent = '';
        actionIds = [];
        actions.forEach(function (action, index) {
            var item = document.createElement('li');
            item.className = 'interact-action';
            item.id = 'interact-action-' + index;
            item.setAttribute('role', 'option');
            item.setAttribute('aria-selected', 'false');
            item.setAttribute('data-action-index', String(index));
            item.tabIndex = -1;
            var label = document.createElement('span');
            label.className = 'interact-action-label';
            label.textContent = action.label;
            item.appendChild(label);
            if (action.description) {
                var description = document.createElement('span');
                description.className = 'interact-action-description';
                description.textContent = action.description;
                item.appendChild(description);
            }
            actionList.appendChild(item);
            actionIds.push(action.id);
        });
    }

    // The label of the chosen action, for the waiting and outcome lines.
    function actionLabel(id) {
        for (var index = 0; index < shownActions.length; index += 1) {
            if (shownActions[index].id === id) { return shownActions[index].label; }
        }
        return id === chosenActionId ? chosenLabel : '';
    }

    // ---- Describe box and pickers ----

    function updateChoices() {
        itemButton.textContent = chosenItem ? 'Item: ' + chosenItem.name : 'No Item';
        magicButton.textContent = chosenMagic ? 'Spell: ' + chosenMagic.name : 'No Spell';
        countWrap.hidden = !chosenItem || chosenItem.count <= 1;
        if (chosenItem) {
            var most = Math.min(MAX_ITEM_COUNT, chosenItem.count);
            countField.max = String(most);
            var current = Number(countField.value);
            if (!(current >= 1 && current <= most)) { countField.value = '1'; }
        }
    }

    function updateBytes() {
        var used = utf8Bytes(intentField.value);
        bytesText.textContent = used > MAX_INTENT_BYTES * 0.8 ? used + ' of ' + MAX_INTENT_BYTES : '';
        bytesText.setAttribute('data-over', used > MAX_INTENT_BYTES ? 'true' : 'false');
    }

    function resetDescribe() {
        chosenItem = null;
        chosenMagic = null;
        pickerRows = {item: null, magic: null};
        countField.value = '1';
        intentField.value = keptDraft;
        keptDraft = '';
        updateChoices();
        updateBytes();
    }

    // Draws the rows of the open picker that match the search, with a "None" row first.
    function renderPicker() {
        pickerList.textContent = '';
        var rows = pickerRows[pickerKind] || [];
        var filter = pickerSearch.value.trim().toLowerCase();
        var none = document.createElement('li');
        none.className = 'interact-picker-row';
        none.setAttribute('role', 'option');
        none.setAttribute('data-key', '');
        none.tabIndex = -1;
        none.textContent = 'None';
        pickerList.appendChild(none);
        rows.forEach(function (row) {
            if (filter && row.name.toLowerCase().indexOf(filter) < 0) { return; }
            var item = document.createElement('li');
            item.className = 'interact-picker-row';
            item.setAttribute('role', 'option');
            item.setAttribute('data-key', row.key);
            item.tabIndex = -1;
            var name = document.createElement('span');
            name.className = 'interact-picker-name';
            name.textContent = row.count > 1 ? row.name + ' (' + row.count + ')' : row.name;
            item.appendChild(name);
            if (row.detail) {
                var detail = document.createElement('span');
                detail.className = 'interact-picker-detail';
                detail.textContent = row.detail;
                item.appendChild(detail);
            }
            pickerList.appendChild(item);
        });
    }

    function openPicker(kind) {
        if (viewState !== 'choosing' || !describeEnabled || describeSent) { return; }
        pickerKind = kind;
        pickerBox.hidden = false;
        pickerSearch.value = '';
        statusText.textContent = kind === 'item' ? 'Loading your inventory...' : 'Loading your magic...';
        renderPicker();
        pickerSearch.focus();
        send({kind: 'picker', picker: kind});
    }

    function pickRow(key) {
        var rows = pickerRows[pickerKind] || [];
        var found = null;
        rows.forEach(function (row) { if (row.key === key) { found = row; } });
        if (pickerKind === 'item') { chosenItem = found; } else { chosenMagic = found; }
        closePicker();
        updateChoices();
        statusText.textContent = '';
        intentField.focus();
    }

    // Native entry for picker rows. A malformed row rejects the whole list.
    function setPicker(model) {
        if (!model || typeof model !== 'object' || model.v !== PROTOCOL_VERSION || model.requestId !== requestId) { return false; }
        if (model.picker !== 'item' && model.picker !== 'magic') { return false; }
        if (!Array.isArray(model.rows) || model.rows.length > MAX_PICKER_ROWS) { return false; }
        var rows = [];
        for (var index = 0; index < model.rows.length; index += 1) {
            var entry = model.rows[index];
            if (!entry || typeof entry.key !== 'string' || !TOKEN.test(entry.key)) { return false; }
            var name = boundedText(entry.name, MAX_TARGET_LENGTH);
            if (name === null) { return false; }
            var count = typeof entry.count === 'number' && entry.count >= 1 ? Math.floor(entry.count) : 1;
            rows.push({key: entry.key, name: name, count: count, detail: boundedText(entry.detail, MAX_DESCRIPTION_LENGTH)});
        }
        pickerRows[model.picker] = rows;
        if (pickerKind === model.picker) {
            renderPicker();
            statusText.textContent = rows.length === 0 ? 'Nothing to choose.' : '';
        }
        return true;
    }

    // Sends the description with the chosen item and magic. Native code checks every key again.
    function submitDescribe() {
        if (viewState !== 'choosing' || !describeEnabled || describeSent || choiceSent) { return; }
        if (Date.now() - armedAt < SELECT_ARM_DELAY_MS) { return; }
        var intent = intentField.value.replace(/\r/g, '').trim();
        if (!intent) {
            statusText.textContent = 'Describe what you do first.';
            return;
        }
        if (utf8Bytes(intent) > MAX_INTENT_BYTES) {
            statusText.textContent = 'Too long. Shorten your description.';
            return;
        }
        var item = null;
        if (chosenItem) {
            var amount = Math.floor(Number(countField.value));
            if (!(amount >= 1 && amount <= Math.min(MAX_ITEM_COUNT, chosenItem.count))) { amount = 1; }
            item = {key: chosenItem.key, count: amount};
        }
        var magic = chosenMagic ? {key: chosenMagic.key} : null;
        describeSent = true;
        keptDraft = intentField.value;
        send({kind: 'describe', intent: intent, item: item, magic: magic});
        render({state: 'awaiting', targetLabel: targetText.textContent, actions: [], selectedActionId: '', message: 'Finding what you can do...'});
    }

    // Draws one state. Each state names its text, which part of the panel shows and where focus rests.
    function render(model) {
        var previousState = viewState;
        viewState = model.state;
        root.setAttribute('data-state', model.state);
        // data-busy only drives the pulse. aria-busy is not used: it can hold back the live status line.
        root.setAttribute('data-busy', model.state === 'opening' || model.state === 'awaiting' ? 'true' : 'false');
        if (previousState !== model.state) { armedAt = Date.now(); }
        var label = model.targetLabel || '';
        if (label && model.targetKind) { label += TARGET_WORDS[model.targetKind] || ''; }
        targetText.textContent = label;
        targetText.hidden = !label;
        outcomeBox.hidden = true;
        outcomeBox.removeAttribute('data-outcome');
        outcomeLabel.textContent = '';
        outcomeMessage.textContent = '';
        actionList.hidden = true;
        cancelButton.textContent = 'Cancel';
        sendButton.hidden = true;
        describeBox.hidden = true;
        // Every state has a Cancel or Close button, so only the description box keeps a key hint.
        hintText.textContent = '';

        if (model.state === 'opening') {
            statusText.textContent = model.message || 'Finding what you can do...';
            if (previousState !== 'opening') { cancelButton.focus(); }
            return;
        }
        if (model.state === 'unavailable') {
            statusText.textContent = model.message || 'Nothing to do here right now.';
            cancelButton.textContent = 'Close';
            cancelButton.focus();
            return;
        }
        if (model.state === 'choosing') {
            describeEnabled = model.describe === true;
            describeSent = false;
            shownActions = model.actions;
            renderActions(model.actions);
            // Interact is the text box alone (view 4): the listed actions are never shown.
            describeBox.hidden = !describeEnabled;
            if (!describeEnabled) {
                statusText.textContent = model.message || 'Nothing to do with this right now.';
                cancelButton.textContent = 'Close';
                cancelButton.focus();
                return;
            }
            statusText.textContent = model.message || '';
            hintText.textContent = 'Shift+Enter for a new line';
            sendButton.hidden = false;
            intentField.focus();
            return;
        }

        var chosen = actionLabel(model.selectedActionId || chosenActionId);
        // The choice has been sent. A described action can still be cancelled with Esc; a listed action carries on.
        if (model.state === 'awaiting') {
            if (describeSent) {
                statusText.textContent = model.message || 'Working...';
                cancelButton.textContent = 'Cancel';
            } else {
                statusText.textContent = model.message
                    || (chosen ? chosen + '...' : 'Working...') + ' Closing this will not stop the action.';
                cancelButton.textContent = 'Close';
            }
            if (previousState !== 'awaiting') { cancelButton.focus(); }
            return;
        }
        // Outcome: the label comes from a fixed table, the message only from native code.
        var outcome = model.result;
        var outcomeWord = outcome.status === 'unknown' ? 'Outcome unknown' : OUTCOME_LABELS[outcome.status];
        if (describeSent && outcome.status === 'succeeded') { keptDraft = ''; }
        outcomeBox.hidden = false;
        outcomeBox.setAttribute('data-outcome', outcome.status);
        outcomeLabel.textContent = outcomeWord;
        outcomeMessage.textContent = outcome.message
            || (outcome.status === 'unknown' ? "Something happened, but CHIM couldn't tell what." : '');
        outcomeMessage.hidden = !outcomeMessage.textContent;
        // The outcome heading already says Done (or the like); the status line only names a listed action.
        statusText.textContent = chosen;
        cancelButton.textContent = 'Close';
        cancelButton.focus();
    }

    // Sends the player's one choice for this request. Further presses find nothing to send; the panel
    // shows the waiting line at once and native code replaces it with its own awaiting or result state.
    function choose(index) {
        if (viewState !== 'choosing' || choiceSent || describeSent || index < 0 || index >= actionIds.length) { return; }
        if (Date.now() - armedAt < SELECT_ARM_DELAY_MS) { return; }
        choiceSent = true;
        chosenActionId = actionIds[index];
        chosenLabel = shownActions[index].label;
        send({kind: 'select', actionId: chosenActionId});
        render({state: 'awaiting', targetLabel: targetText.textContent, actions: [], selectedActionId: '', message: null});
    }

    // Asks native code to close the chooser, then retires the page so a second press sends nothing.
    function cancel() {
        if (viewState === 'closed') { return; }
        send({kind: 'cancel'});
        hide();
    }

    // Native entry point. A different request replaces the one on screen only when it opens a chooser;
    // awaiting, result and closed models must name the request already shown, so a late answer from an
    // earlier request can never land on a new one. A request the player closed stays closed. Once a listed
    // choice is sent the same request cannot be shown as a fresh list again; a refused description can.
    function setModel(input) {
        var model = readModel(input);
        if (model === null) { return false; }
        var sameRequest = model.requestId === requestId;
        if (!sameRequest && !OPENING_STATES[model.state]) { return false; }
        if (sameRequest && viewState === 'closed') { return false; }
        if (sameRequest && choiceSent && (model.state === 'opening' || model.state === 'choosing')) { return false; }
        if (model.state === 'closed') {
            hide();
            return true;
        }
        if (!sameRequest) {
            armedAt = Date.now();
            requestId = model.requestId;
            shownActions = [];
            chosenActionId = '';
            chosenLabel = '';
            choiceSent = false;
            describeSent = false;
            closePicker();
            resetDescribe();
        }
        root.hidden = false;
        render(model);
        return true;
    }

    window.chimInteract = {version: VIEW_VERSION, setModel: setModel, setPicker: setPicker};
    window.chimInteractVersion = VIEW_VERSION;

    actionList.addEventListener('click', function (event) {
        var option = event.target.closest ? event.target.closest('.interact-action') : null;
        if (option) { choose(Number(option.getAttribute('data-action-index'))); }
    });
    actionList.addEventListener('mousemove', function (event) {
        var option = event.target.closest ? event.target.closest('.interact-action') : null;
        if (option && document.activeElement !== option && document.activeElement !== intentField) { focusOption(option); }
    });
    pickerList.addEventListener('click', function (event) {
        var row = event.target.closest ? event.target.closest('.interact-picker-row') : null;
        if (row) { pickRow(row.getAttribute('data-key')); }
    });
    pickerSearch.addEventListener('input', renderPicker);
    intentField.addEventListener('input', updateBytes);
    itemButton.addEventListener('click', function () { openPicker('item'); });
    magicButton.addEventListener('click', function () { openPicker('magic'); });
    cancelButton.addEventListener('click', cancel);
    sendButton.addEventListener('click', submitDescribe);

    // A click beside the panel must not take the keyboard away from the chooser.
    root.addEventListener('mousedown', function (event) {
        var target = event.target;
        var interactive = target.closest && target.closest('.interact-action, .interact-picker-row, button, textarea, input');
        if (!interactive) {
            event.preventDefault();
        }
    });

    // Escape closes an open picker first, then the panel; before a choice is sent that is a true cancel, and a
    // described action is cancelled too. In the description box Enter sends and Shift+Enter adds a line. Arrows,
    // Home and End move through the list or the picker; Tab moves between the parts without leaving the panel.
    // While the panel is opening or waiting Enter does nothing, and a key repeat or a press within the arm delay
    // of a new state is ignored, so a held select cannot close the outcome it produced.
    document.addEventListener('keydown', function (event) {
        if (viewState === 'closed') { return; }
        var key = event.key;
        var active = document.activeElement;
        if (key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            if (pickerKind) {
                closePicker();
                statusText.textContent = '';
                intentField.focus();
                return;
            }
            cancel();
            return;
        }
        if (active === intentField) {
            if (key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                if (!event.repeat) { submitDescribe(); }
            }
            return;
        }
        if (pickerKind && (active === pickerSearch || pickerList.contains(active))) {
            var rows = Array.prototype.slice.call(pickerList.querySelectorAll('.interact-picker-row'));
            var at = rows.indexOf(active);
            if (key === 'ArrowDown' || key === 'ArrowUp') {
                event.preventDefault();
                var nextRow = key === 'ArrowDown' ? Math.min(rows.length - 1, at + 1) : Math.max(0, at - 1);
                if (rows[nextRow]) { rows[nextRow].focus(); }
                return;
            }
            if (key === 'Enter' && at >= 0) {
                event.preventDefault();
                pickRow(rows[at].getAttribute('data-key'));
            }
            return;
        }
        if (active === countField || active === itemButton || active === magicButton) {
            return;
        }
        var all = actionList.hidden ? [] : options();
        var focusedIndex = all.indexOf(active);
        if (key === 'Enter' || key === ' ' || key === 'Spacebar') {
            event.preventDefault();
            if (viewState === 'opening' || viewState === 'awaiting') { return; }
            if (event.repeat || Date.now() - armedAt < SELECT_ARM_DELAY_MS) { return; }
            if (focusedIndex >= 0) { choose(focusedIndex); }
            else if (active === cancelButton) { cancel(); }
            else if (active === sendButton) { submitDescribe(); }
            else if (viewState !== 'choosing') { cancel(); }
            return;
        }
        if (all.length > 0 && (key === 'ArrowDown' || key === 'ArrowUp' || key === 'Home' || key === 'End')) {
            event.preventDefault();
            var next = 0;
            if (key === 'End') {
                next = all.length - 1;
            } else if (key === 'Home') {
                next = 0;
            } else if (focusedIndex < 0) {
                next = key === 'ArrowDown' ? 0 : all.length - 1;
            } else {
                next = (focusedIndex + (key === 'ArrowDown' ? 1 : -1) + all.length) % all.length;
            }
            focusOption(all[next]);
            return;
        }
        if (key === 'Tab') {
            event.preventDefault();
            var current = all.filter(function (option) { return option.tabIndex === 0; })[0] || all[0];
            var stops = [];
            if (!describeBox.hidden) { stops.push(intentField, itemButton, magicButton); }
            if (current) { stops.push(current); }
            stops.push(cancelButton);
            if (!sendButton.hidden) { stops.push(sendButton); }
            var index = stops.indexOf(active);
            var target = stops[index < 0 ? 0 : (index + (event.shiftKey ? -1 : 1) + stops.length) % stops.length];
            if (all.indexOf(target) >= 0) { focusOption(target); } else { target.focus(); }
        }
    });
}());
