// Handle the in-game Mod Configuration Menu, including key capture and faction export polling.
window.ChimSettings.createMcm = function (session, definitions, sendCommand, render) {
    'use strict';

    var {byId, el, clear, nextNumber, isNewer, NUMBER_PATTERN} = window.ChimSettings;
    var {MCM_PAGES, SCAN_CODES, SCAN_CODES_BY_KEY_CODE, KEY_NAMES} = definitions;

    // Longest the Send All Factions row follows the export, as the MCM's wait, in milliseconds; and
    // how often it asks for the progress.
    var MCM_FACTION_WAIT = 300000;
    var MCM_FACTION_POLL = 500;
    var MCM_NOT_SAVED = 'Could not save. Check chim.ini is not read-only.';
    var MCM_NEXT_START = 'Saved. Restart the game to apply.';
    // Game units per metre, for the ranges shown in metres.
    var UNITS_PER_METRE = 70;
    // The CHIM MCM tab: see newMcm().
    var mcm = newMcm();

    // A fresh opening cannot inherit a polling timer or a pending key capture.
    function reset() {
        stopMcmFactions();
        mcm = newMcm();
    }

    // Leaving the tab stops following the export. The game continues sending factions.
    function leave() {
        mcm.capture = '';
        mcm.confirm = null;
        stopMcmFactions();
    }

    // Esc cancels an open MCM question before the shell handles window closing.
    function cancelQuestion() {
        if (!mcm.confirm) { return false; }
        mcm.confirm = null;
        render();
        return true;
    }

    // The tab's state for one opening: the last values, which MCM page is shown, the command numbers,
    // the key being captured, the question asked, a note per setting and the Send All Factions wait.
    function newMcm() {
        return {status: 'idle', values: null, group: 'controls', write: '', applied: '', capture: '', confirm: null, notes: {},
            faction: {waiting: false, startedAt: 0, timer: 0, text: '', note: '', noteKind: ''}};
    }

    // Every row of the MCM pages, for finding a setting's label.
    function mcmRows() {
        var rows = [];
        MCM_PAGES.forEach(function (group) {
            group.columns.forEach(function (column) {
                rows = rows.concat(column.rows);
                (column.extra || []).forEach(function (extra) { rows = rows.concat(extra.rows); });
            });
        });
        return rows;
    }

    // The row of one chim.ini setting.
    function mcmRow(setting) { return mcmRows().filter(function (row) { return row.setting === setting; })[0]; }

    // Sends one command of the tab with the next command number. Returns false when it was not sent.
    function sendMcm(op, extra) {
        var command = extra || {};
        command.action = 'mcm';
        command.op = op;
        command.write = nextNumber(mcm.write);
        mcm.write = command.write;
        return sendCommand(command);
    }

    // Reads every value of the tab again, the status rows included.
    function readMcm() {
        mcm.capture = '';
        mcm.status = sendMcm('read') ? 'loading' : 'error';
        render();
    }

    // Sends one setting change. The answer brings the stored values and the code the MCM would get.
    function setMcm(op, row, value) {
        mcm.notes[row.setting] = {text: 'Saving...', kind: ''};
        if (!sendMcm(op, {setting: row.setting, value: value})) {
            mcm.notes[row.setting] = {text: 'The plugin could not be reached. Close and open Settings again.', kind: 'error'};
        }
        render();
    }

    // Asks a yes or no question over the tab, as the MCM's message boxes do; Yes runs onYes.
    function askMcm(title, text, yesText, onYes) {
        mcm.confirm = {title: title, text: text, yesText: yesText, onYes: onYes};
        render();
        var no = byId('mcm-confirm-no');
        if (no) { no.focus(); }
    }

    // The CHIM key other than argSetting that has argCode, or null.
    function mcmKeyOwner(argCode, argSetting) {
        if (argCode <= 0 || !mcm.values) { return null; }
        return mcmRows().filter(function (row) {
            return row.kind === 'key' && row.setting !== argSetting && mcm.values.keys[row.setting].value === argCode;
        })[0] || null;
    }

    // Gives a key row a new code (0 unbinds it) after the MCM's questions: another CHIM key with that
    // code is unbound once the player agrees, and a key of the game's own controls asks first too.
    function requestMcmKey(row, argCode) {
        mcm.capture = '';
        var current = mcm.values ? mcm.values.keys[row.setting].value : -1;
        if (argCode === current || (argCode === 0 && current <= 0)) {
            render();
            return;
        }
        var send = function () { setMcm('setKey', row, argCode); };
        var owner = mcmKeyOwner(argCode, row.setting);
        var control = argCode > 0 && mcm.values && mcm.values.controls ? mcm.values.controls[String(argCode)] : '';
        if (owner) {
            // "CHIM Menu" already names CHIM; the other labels get it in front.
            var ownerName = owner.label.indexOf('CHIM') === 0 ? owner.label : 'CHIM ' + owner.label;
            var rowName = row.label.indexOf('CHIM') === 0 ? row.label : 'CHIM ' + row.label;
            askMcm('Key Already In Use', 'This key is already used by ' + ownerName + '. Use it for ' + rowName + ' and unbind ' + ownerName + '?', 'Use Key', send);
        } else if (control) {
            askMcm('Key Already In Use', 'Skyrim uses this key for ' + control + '. Use it anyway?', 'Use Anyway', send);
        } else {
            send();
        }
    }

    // The scan code of a key press, or 0 when the key has none the game knows.
    function scanCodeOf(event) {
        if (event.code && SCAN_CODES[event.code]) { return SCAN_CODES[event.code]; }
        return SCAN_CODES_BY_KEY_CODE[event.keyCode] || 0;
    }

    // What a key row shows for a scan code.
    function keyName(argCode) {
        if (!(argCode > 0)) { return 'Unbound'; }
        if (KEY_NAMES[argCode]) { return KEY_NAMES[argCode]; }
        var codeName = Object.keys(SCAN_CODES).filter(function (name) { return SCAN_CODES[name] === argCode; })[0];
        if (codeName) { return codeName.replace(/^Key|^Digit/, ''); }
        return 'Key ' + argCode;
    }

    // A number as the MCM's slider shows it: its zero text, or the value with its decimals and unit.
    function mcmNumberText(row, value) {
        if (row.mode) { return ['Auto', 'Manual', 'Off'][value]; }
        if (row.zero && value === 0) { return row.zero; }
        if (row.metres) { return Math.round(value / UNITS_PER_METRE) + ' m'; }
        return value.toFixed(row.decimals) + row.unit;
    }

    // The help tip of a row: its help plus when the change applies. An empty row help adds no leading space.
    function mcmHelp(row) {
        var ending = 'Restart to apply.';
        if (row.noEnding) {
            ending = '';
        } else if (row.mode) {
            ending = 'Auto: AI on. Manual: press Activate NPC. Off: ignored. Restart to apply.';
        } else if (row.kind === 'key' || row.live) {
            ending = 'Applies now.';
        } else if (row.kind === 'address') {
            ending = 'Press Save after typing. Restart to apply.';
        }
        if (!row.help) { return ending; }
        return ending ? row.help + ' ' + ending : row.help;
    }

    // How an address shows: the empty Live Updates address is made from the Server address.
    function addressText(value) { return value === '' ? 'Same as Server' : value; }

    // A small button of a row.
    function mcmButton(text, className, onClick, disabled) {
        var button = el('button', 'button secondary compact' + (className ? ' ' + className : ''), text);
        button.type = 'button';
        button.disabled = !!disabled;
        button.addEventListener('click', onClick);
        return button;
    }

    // One setting row: label, control, Default and the help and outcome lines.
    function mcmSettingRow(row) {
        var values = mcm.values;
        var box = el('div', 'field mcm-row');
        var caption = el('span', '', row.label);
        box.dataset.help = mcmHelp(row);
        caption.setAttribute('aria-description', row.help);
        var line = el('div', 'mcm-control');
        var stored;
        var defaultValue;
        if (row.kind === 'key') {
            stored = values.keys[row.setting];
            var capturing = mcm.capture === row.setting;
            var keyButton = mcmButton(capturing ? 'Press a key. Esc to cancel.' : keyName(stored.value), 'mcm-key' + (capturing ? ' capturing' : ''), function () {
                mcm.capture = capturing ? '' : row.setting;
                render();
            });
            keyButton.setAttribute('data-fid', 'mcm|' + row.setting);
            line.appendChild(keyButton);
            var unbind = line.appendChild(mcmButton('Unbind', '', function () { requestMcmKey(row, 0); }, !(stored.value > 0)));
            if (row.setting === 'Voice.OpenMicKey') { unbind.title = 'Restart the game after unbinding.'; }
            line.appendChild(mcmButton('Default', '', function () { if (stored.default >= 0) { requestMcmKey(row, stored.default); } },
                stored.default < 0 || stored.default === stored.value));
        } else if (row.kind === 'flag') {
            stored = values.flags[row.setting];
            var toggle = el('label', 'toggle-field mcm-toggle');
            var check = el('input');
            check.type = 'checkbox';
            check.checked = stored.value === true;
            check.setAttribute('data-fid', 'mcm|' + row.setting);
            check.addEventListener('change', function () { setMcm('setFlag', row, check.checked); });
            toggle.appendChild(check);
            toggle.appendChild(el('span', '', stored.value ? 'On' : 'Off'));
            line.appendChild(toggle);
            line.appendChild(mcmButton('Default', '', function () { setMcm('setFlag', row, stored.default === true); }, stored.default === stored.value));
        } else if (row.kind === 'number' && row.mode) {
            // Auto, Manual or Off as a list; the saved value stays the number 0, 1 or 2.
            stored = values.numbers[row.setting];
            var modeList = el('select', 'mcm-mode');
            ['Auto', 'Manual', 'Off'].forEach(function (label, index) { modeList.appendChild(el('option', '', label)).value = String(index); });
            if (!(stored.value >= 0 && stored.value <= 2)) { modeList.appendChild(el('option', '', String(stored.value) + ' (stored)')).value = String(stored.value); }
            modeList.value = String(stored.value);
            modeList.setAttribute('data-fid', 'mcm|' + row.setting);
            modeList.setAttribute('aria-label', row.label);
            modeList.addEventListener('change', function () { setMcm('setNumber', row, Number(modeList.value)); });
            line.appendChild(modeList);
            defaultValue = stored.default;
            line.appendChild(mcmButton('Default', '', function () { setMcm('setNumber', row, defaultValue); }, !(defaultValue >= 0) || defaultValue === stored.value));
        } else if (row.kind === 'number') {
            stored = values.numbers[row.setting];
            // The range takes in a chim.ini value outside it, so drawing the slider never changes the value.
            var slider = el('input', 'mcm-slider');
            slider.type = 'range';
            slider.min = String(Math.min(row.min, stored.value));
            slider.max = String(Math.max(row.max, stored.value));
            slider.step = String(row.step);
            slider.value = String(stored.value);
            slider.setAttribute('data-fid', 'mcm|' + row.setting);
            var shownValue = el('output', 'mcm-value', mcmNumberText(row, stored.value));
            slider.addEventListener('input', function () { shownValue.textContent = mcmNumberText(row, Number(slider.value)); });
            slider.addEventListener('change', function () { setMcm('setNumber', row, Number(slider.value)); });
            line.appendChild(slider);
            line.appendChild(shownValue);
            defaultValue = stored.default;
            line.appendChild(mcmButton('Default', '', function () { setMcm('setNumber', row, defaultValue); }, !(defaultValue >= 0) || defaultValue === stored.value));
        } else if (row.kind === 'address') {
            stored = values.texts[row.setting];
            var input = el('input');
            input.type = 'text';
            input.maxLength = 512;
            input.value = stored.value;
            input.placeholder = row.setting === 'Connection.SocketUrl' ? 'Same as Server' : 'http://127.0.0.1';
            input.setAttribute('data-fid', 'mcm|' + row.setting);
            var saveAddress = function () {
                if (input.value.trim() === stored.value) { return; }
                setMcm('setText', row, input.value.trim());
            };
            input.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.keyCode === 13) {
                    event.preventDefault();
                    saveAddress();
                }
            });
            line.appendChild(input);
            line.appendChild(mcmButton('Save', '', saveAddress));
            line.appendChild(mcmButton('Default', '', function () {
                askMcm('Reset Address?', 'Set ' + row.label + ' back to ' + addressText(stored.default) + '? Restart the game to apply.', 'Use Default',
                    function () { setMcm('setText', row, stored.default); });
            }, stored.default === stored.value));
        }
        box.appendChild(caption);
        box.appendChild(line);
        var rowNote = mcm.notes[row.setting];
        if (rowNote && rowNote.text) {
            box.appendChild(el('p', 'field-note' + (rowNote.kind ? ' ' + rowNote.kind : ''), rowNote.text));
        }
        return box;
    }

    // The status rows: what the plugin reported with the last read of the tab.
    function mcmStatusRows(section) {
        var status = mcm.values.status;
        // The version shows without its build number; the full string stays in the tip. PrismaUI is not
        // listed: this page is drawn by PrismaUI, so it could never show Not Loaded.
        var version = status.version.replace(/\s*\(build[^)]*\)\s*$/i, '');
        [['CHIM Plugin', version, 'Running plugin version: ' + status.version + '.'],
            ['Server Connection', status.connected ? 'Connected' : 'Not connected', 'Whether the game is linked to the CHIM server.'],
            ['Better Facial Animations', status.betterFacialAnimations ? 'Loaded' : 'Not loaded', 'Optional plugin that animates faces for AI lines.'],
            ['DCMF', status.dcmf ? 'Loaded' : 'Not loaded', 'Optional plugin that shows NPC emotions with DCMF Emotions on.']
        ].forEach(function (item) {
            var box = el('div', 'field mcm-row');
            box.appendChild(el('span', '', item[0]));
            box.appendChild(el('strong', 'mcm-status-value' + (/^Not /.test(item[1]) ? ' off' : ''), item[1]));
            box.dataset.help = item[2] + ' Press Refresh to check again.';
            section.appendChild(box);
        });
    }

    // The Send All Factions row: its button shows the progress while this tab follows the export.
    function mcmFactionRow(section) {
        var progress = mcm.values.faction;
        var running = Array.isArray(progress) && progress.length === 6 && progress[0] === 1;
        var box = el('div', 'field mcm-row');
        box.appendChild(el('span', '', 'Send All Factions'));
        box.dataset.help = 'Use after installing mods that add factions.';
        var line = el('div', 'mcm-control');
        var label = mcm.faction.text || (running ? 'Running' : 'Send');
        line.appendChild(mcmButton(label, 'mcm-action', function () {
            askMcm('Send All Factions?', 'Send all factions to the server? Stay on this page until it finishes.', 'Send', startMcmFactions);
        }, mcm.faction.waiting));
        box.appendChild(line);
        if (mcm.faction.note) {
            box.appendChild(el('p', 'field-note' + (mcm.faction.noteKind ? ' ' + mcm.faction.noteKind : ''), mcm.faction.note));
        }
        section.appendChild(box);
    }

    // Starts the faction export and follows it on this page, as the MCM's Send All Factions does.
    function startMcmFactions() {
        stopMcmFactions();
        mcm.faction.note = '';
        mcm.faction.text = 'Starting...';
        mcm.faction.waiting = true;
        mcm.faction.startedAt = Date.now();
        if (!sendMcm('factionStart')) {
            mcm.faction.waiting = false;
            mcm.faction.text = '';
            mcm.faction.note = 'The plugin could not be reached. Close and open Settings again.';
            mcm.faction.noteKind = 'error';
        }
        render();
    }

    // Stops only the waiting: the export goes on, and the plugin notifies its end.
    function stopMcmFactions() {
        clearTimeout(mcm.faction.timer);
        mcm.faction.timer = 0;
        mcm.faction.waiting = false;
        mcm.faction.text = '';
    }

    // Takes the progress an answer brought while this page waits for the export: asks again in a
    // moment while it runs, and shows the final result once it ended or the wait ran out.
    function followMcmFactions(values) {
        if (!mcm.faction.waiting) { return; }
        if (session.page !== 'mcm' || mcm.group !== 'status') {
            stopMcmFactions();
            return;
        }
        var progress = values.faction;
        if (!Array.isArray(progress) || progress.length !== 6) {
            stopMcmFactions();
            mcm.faction.note = 'Factions may not have sent. Press Send again.';
            mcm.faction.noteKind = 'error';
            return;
        }
        if (progress[0] === 1 && Date.now() - mcm.faction.startedAt < MCM_FACTION_WAIT) {
            mcm.faction.text = progress[2] + ' of ' + progress[1];
            clearTimeout(mcm.faction.timer);
            mcm.faction.timer = setTimeout(function () {
                if (mcm.faction.waiting && !sendMcm('factionProgress')) { stopMcmFactions(); render(); }
            }, MCM_FACTION_POLL);
            return;
        }
        stopMcmFactions();
        if (progress[0] === 1) {
            mcm.faction.text = 'Running';
            mcm.faction.note = 'Still sending (' + progress[2] + ' of ' + progress[1] + '). A notification shows when done.';
            mcm.faction.noteKind = '';
        } else {
            mcm.faction.text = progress[5] === 1 ? 'Done' : 'Failed';
            mcm.faction.note = String(values.factionMessage || '');
            mcm.faction.noteKind = progress[5] === 1 ? 'ok' : 'error';
        }
    }

    // The line an answer leaves under its row, as the MCM's message for the same code.
    function mcmOutcomeNote(result) {
        var row = mcmRow(result.setting);
        if (result.outcome === 'not_sent') { return {text: 'Not saved. Close any game menu and try again.', kind: 'error'}; }
        if (result.outcome !== 'done') { return {text: 'The plugin did not accept this change. Press Refresh and try again.', kind: 'error'}; }
        var code = result.code;
        if (result.op === 'setKey') {
            if (code < 0) { return {text: 'Key not accepted. Try another key.', kind: 'error'}; }
            return code === 0 ? {text: 'Key works until you quit, but could not be saved.', kind: 'error'}
                : {text: 'Saved. Applies now.', kind: 'ok'};
        }
        if (result.op === 'setFlag') {
            if (code !== 1) { return {text: MCM_NOT_SAVED, kind: 'error'}; }
            return row && row.live ? {text: 'Saved. Applies now.', kind: 'ok'} : {text: MCM_NEXT_START, kind: 'ok'};
        }
        if (result.op === 'setNumber') {
            if (code < 0) { return {text: 'Value not accepted. Try another value.', kind: 'error'}; }
            if (code === 0) { return {text: MCM_NOT_SAVED, kind: 'error'}; }
            return row && row.live ? {text: 'Saved. Applies now.', kind: 'ok'} : {text: MCM_NEXT_START, kind: 'ok'};
        }
        if (code === -2) { return {text: 'Use http:// or ws://, not https:// or wss://.', kind: 'error'}; }
        if (code < 0) { return {text: 'Enter a server address such as http://server-host:8100/chim', kind: 'error'}; }
        return code === 0 ? {text: MCM_NOT_SAVED, kind: 'error'} : {text: 'Saved. Restart the game to apply.', kind: 'ok'};
    }

    // True when values hold every setting of the tab with a value of its kind, and the status.
    function isValidMcm(values) {
        if (!values || typeof values !== 'object' || !values.keys || !values.flags || !values.numbers || !values.texts || !values.status
            || typeof values.controls !== 'object') {
            return false;
        }
        var types = {key: ['keys', 'number'], flag: ['flags', 'boolean'], number: ['numbers', 'number'], menu: ['texts', 'string'], address: ['texts', 'string']};
        return mcmRows().every(function (row) {
            var type = types[row.kind];
            if (!type) { return true; }
            var entry = values[type[0]][row.setting];
            // Older plugins omit Perception. Keep the other settings available on those builds.
            if (row.optional && entry === undefined) { return true; }
            return !!entry && typeof entry.value === type[1] && typeof entry.default === type[1];
        }) && typeof values.status.version === 'string';
    }

    // Takes the answer of a command of the tab: the values it brought, newest first, and the outcome
    // of a change under its row.
    window.chimConfigMcmResult = function (json) {
        var result;
        try { result = JSON.parse(json); } catch (error) { return; }
        if (!result || !session.active || session.retired || result.opening !== session.opening || typeof result.write !== 'string' || !NUMBER_PATTERN.test(result.write)) {
            return;
        }
        var valid = isValidMcm(result.values);
        if (valid && isNewer(result.write, mcm.applied)) {
            mcm.applied = result.write;
            mcm.values = result.values;
            mcm.status = 'ready';
        } else if (!valid && result.op === 'read') {
            mcm.status = 'error';
        }
        if (result.op === 'setKey' || result.op === 'setFlag' || result.op === 'setNumber' || result.op === 'setText') {
            if (typeof result.setting === 'string') { mcm.notes[result.setting] = mcmOutcomeNote(result); }
        } else if ((result.op === 'factionStart' || result.op === 'factionProgress') && valid) {
            followMcmFactions(result.values);
        } else if (result.op === 'factionStart' && !valid) {
            stopMcmFactions();
            mcm.faction.note = 'Factions may not have sent. Press Send again.';
            mcm.faction.noteKind = 'error';
        }
        if (session.page === 'mcm') { render(); }
    };

    // The CHIM MCM tab: one sub-tab per MCM page, its two columns of cards, and the question box.
    function renderMcm() {
        var tabs = byId('mcm-tabs');
        var sections = byId('mcm-sections');
        var box = byId('mcm-confirm');
        clear(tabs);
        clear(sections);
        clear(box);
        box.hidden = !mcm.confirm;
        if (mcm.confirm) {
            var question = mcm.confirm;
            if (question.title) { box.appendChild(el('h2', '', question.title)); }
            box.appendChild(el('p', '', question.text));
            var actions = el('div', 'mcm-confirm-actions');
            var yes = mcmButton(question.yesText, 'primary', function () {
                mcm.confirm = null;
                question.onYes();
            });
            yes.id = 'mcm-confirm-yes';
            var no = mcmButton('Cancel', '', function () { mcm.confirm = null; render(); });
            no.id = 'mcm-confirm-no';
            actions.appendChild(no);
            actions.appendChild(yes);
            box.appendChild(actions);
        }
        MCM_PAGES.forEach(function (group) {
            var tab = el('button', 'sub-tab' + (group.id === mcm.group ? ' active' : ''), group.label);
            tab.type = 'button';
            tab.id = 'mcm-tab-' + group.id;
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-selected', group.id === mcm.group ? 'true' : 'false');
            tab.addEventListener('click', function () {
                if (mcm.group === group.id) { return; }
                // Leaving the Status page stops following the export, as leaving the MCM page does.
                if (mcm.faction.waiting) { stopMcmFactions(); }
                mcm.group = group.id;
                mcm.capture = '';
                render();
            });
            tabs.appendChild(tab);
        });
        if (mcm.status !== 'ready' || !mcm.values) {
            sections.appendChild(el('p', 'loading-row', mcm.status === 'error' ? 'The CHIM MCM settings could not be read. Press Refresh to try again.' : 'Loading the CHIM MCM settings...'));
            return;
        }
        var shownGroup = MCM_PAGES.filter(function (group) { return group.id === mcm.group; })[0] || MCM_PAGES[0];
        shownGroup.columns.forEach(function (column) {
            var holder = el('div', 'mcm-column');
            [column].concat(column.extra || []).forEach(function (card) {
                var section = el('section', 'settings-section');
                section.appendChild(el('h2', '', card.title));
                card.rows.forEach(function (row) {
                    if (row.optional && (row.kind === 'number' ? mcm.values.numbers : mcm.values.flags)[row.setting] === undefined) { return; }
                    if (row.kind === 'status') {
                        mcmStatusRows(section);
                    } else if (row.kind === 'factions') {
                        mcmFactionRow(section);
                    } else {
                        section.appendChild(mcmSettingRow(row));
                    }
                });
                holder.appendChild(section);
            });
            sections.appendChild(holder);
        });
    }

    // A key press while a key row waits for one: Esc cancels, any other key the game knows is taken.
    function captureMcmKey(event) {
        event.preventDefault();
        event.stopPropagation();
        var row = mcmRow(mcm.capture);
        if (event.key === 'Escape' || event.keyCode === 27 || !row) {
            mcm.capture = '';
            render();
            return;
        }
        var code = scanCodeOf(event);
        if (!code) {
            mcm.notes[row.setting] = {text: 'This key cannot be used for a CHIM key. Press another key, or Esc to cancel.', kind: 'error'};
            render();
            return;
        }
        requestMcmKey(row, code);
    }

    // Install before the document keyboard handlers, in the capture phase.
    function bindKeys() {
        // A key row of the CHIM MCM tab that waits for a key takes the next press before anything else,
        // Esc and Tab included; Esc then only cancels the capture.
        window.addEventListener('keydown', function (event) {
            if (mcm.capture && session.page === 'mcm') { captureMcmKey(event); }
        }, true);
    }

    return {
        reset, leave, cancelQuestion, bindKeys, readMcm, renderMcm,
        // The shell shows the MCM's status instead of the server read status on this tab.
        get status() { return mcm.status; }
    };
};
