/*
 * Plugins window. The native view (PluginsView) owns every server request; this page only names what to
 * read or save and draws what it receives.
 *
 * Web -> native: window.chimPluginsCommand(json), each with the current "opening":
 *   {"action": "list", "request"}                       read the installed plugins
 *   {"action": "form", "request", "plugin"}             read one plugin's settings form
 *   {"action": "author", "request", "plugin"}           show the plugin's own in-game page
 *   {"action": "save", "write", "plugin", "values"}     save the changed settings; null resets one (clears a secret)
 *   {"action": "toggle", "write", "plugin", "enabled"}  switch a plugin on or off
 *   {"action": "route", "plugin", "call", "method", "path", "query", "body"}  a call of the shown plugin page
 *   {"action": "fullPage", "plugin"}                    close and open the plugin's web page in the server browser
 *   {"action": "close"}
 * Native -> web: window.chimPluginsSetState(json) {"opening", "request", "write", "kind", "status", "fenced", "data"}.
 *   kind "list" | "form" | "author" answer the newest "request"; "save" and "toggle" the newest "write";
 *   "route" names the page's own "call"; "closed" retires the opening.
 *
 * A secret setting is write-only: its field is never filled, and what is typed is sent once and cleared.
 * A plugin's own page runs in a sandboxed frame and talks to this window only through plugin_bridge.js.
 */
(function () {
    'use strict';

    window.chimPluginsVersion = 1;

    var number = /^(0|[1-9][0-9]{0,19})$/;
    var STATE_LABELS = {
        enabled: 'Enabled', disabled: 'Disabled', auto_disabled: 'Disabled After Errors', needs_upgrade: 'Needs Upgrade',
        invalid: 'Invalid', incompatible: 'Incompatible', missing: 'Missing'
    };
    var PROBLEM_STATES = ['auto_disabled', 'needs_upgrade', 'invalid', 'incompatible', 'missing'];
    var OUTCOME_TEXT = {
        not_sent: "The change didn't reach the CHIM server. Check the server and try again.",
        unknown: "CHIM couldn't confirm the change. Refresh before changing it again.",
        busy: 'Another change is still saving. Try again in a moment.',
        invalid: "These values can't be saved here."
    };
    // How long a plugin page waits for an answer before its call fails.
    var BRIDGE_TIMEOUT_MS = 60000;

    var opening = '', request = '', write = '', active = false;
    // "list", "form" or "author", and the plugin the form or page belongs to.
    var screen = 'list', current = '';
    var plugins = [];
    // The form as read, its rows by key, the unsaved edits by key and the server's messages by key.
    var form = null, rows = {}, edits = {}, errors = {};
    var saving = false, fenced = false, toggling = '';
    // A plugin page: its frame, the bridge calls waiting for an answer, and the route calls by number.
    var frame = null, waitingForm = [], waitingSave = null, routeCalls = {}, nextCall = 0;
    // What to do once the player discards unsaved edits.
    var afterDiscard = null;

    function byId(id) { return document.getElementById(id); }
    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = String(text); }
        return node;
    }

    var shell = byId('settings-shell');
    var tip = new window.ChimHelpTip(shell, true);
    ['mouseover', 'focusin'].forEach(function (name) {
        shell.addEventListener(name, function (event) {
            var field = event.target.closest('[data-help]');
            if (field) { tip.show(field, field.dataset.help); } else { tip.hide(); }
        });
    });
    ['mouseleave', 'focusout'].forEach(function (name) { shell.addEventListener(name, function () { tip.hide(); }); });

    // ---- Receipts -------------------------------------------------------------------------------

    // Decimal receipts stay exact even beyond JavaScript's integer precision.
    function isNewer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // The receipt after argValue, counted as decimal text; '' when it would overflow.
    function after(value) {
        var digits = (value || '0').split(''), i = digits.length - 1;
        while (i >= 0 && digits[i] === '9') { digits[i--] = '0'; }
        if (i < 0) { digits.unshift('1'); } else { digits[i] = String(Number(digits[i]) + 1); }
        var next = digits.join('');
        return next.length > 20 || isNewer(next, '18446744073709551615') ? '' : next;
    }

    // Sends one command of this opening. A read takes the next request receipt, a write the next write
    // receipt, so the answer to an older one is stale.
    var MAX_COMMAND_BYTES = 64 * 1024;

    function command(action, extra) {
        if (!active || typeof window.chimPluginsCommand !== 'function') { return false; }
        var message = {action: action, opening: opening};
        if (['list', 'form', 'author'].indexOf(action) >= 0) {
            var next = after(request);
            if (!next) { return false; }
            request = message.request = next;
        } else if (action === 'save' || action === 'toggle') {
            var nextWrite = after(write);
            if (!nextWrite) { return false; }
            write = message.write = nextWrite;
        }
        Object.keys(extra || {}).forEach(function (key) { message[key] = extra[key]; });
        var json = JSON.stringify(message);
        // The game drops a command over 64 KiB (PluginsView::MAX_COMMAND_LENGTH, counted in UTF-8 bytes).
        if (unescape(encodeURIComponent(json)).length > MAX_COMMAND_BYTES) { return false; }
        window.chimPluginsCommand(json);
        return true;
    }

    // ---- Status lines ---------------------------------------------------------------------------

    function status(text, kind) {
        var line = byId('status-line');
        line.textContent = text || '';
        line.parentNode.className = 'status-line' + (kind ? ' ' + kind : '');
        line.parentNode.hidden = !text;
        if (text && window.chimAnnounce) { window.chimAnnounce('plugins', opening + ':' + text, text, kind === 'error'); }
    }

    function saveNote(text, kind) {
        var note = byId('save-status');
        note.textContent = text || '';
        note.className = kind || '';
    }

    // ---- Screens --------------------------------------------------------------------------------

    function picture(node, item) {
        node.textContent = '';
        node.appendChild(document.createTextNode((item.name || item.id || '?').trim().charAt(0).toUpperCase()));
        if (typeof item.image === 'string' && /^http:\/\/[^\s"'<>]+\/api\/v1\/plugins\/[a-z0-9-]+\/image$/.test(item.image)) {
            var image = el('img');
            image.alt = '';
            image.hidden = true;
            image.onload = function () { image.hidden = false; };
            image.onerror = function () { image.remove(); };
            image.src = item.image;
            node.appendChild(image);
        }
    }

    // Shows one screen and the header and footer parts it uses.
    function show(name, plugin) {
        screen = name;
        byId('list-page').hidden = name !== 'list';
        byId('form-page').hidden = name !== 'form';
        byId('author-page').hidden = name !== 'author';
        byId('back-button').hidden = name === 'list';
        byId('footer-close').hidden = name !== 'list';
        byId('save-button').hidden = name !== 'form';
        byId('reset-all-button').hidden = name !== 'form';
        byId('refresh-button').hidden = name === 'author';
        var head = byId('plugins-picture');
        head.hidden = name === 'list' || !plugin;
        byId('plugins-title').textContent = name === 'list' || !plugin ? 'Plugins' : plugin.name || plugin.id;
        var subtitle = byId('plugins-subtitle');
        subtitle.hidden = name === 'list' || !plugin;
        subtitle.textContent = plugin && plugin.version ? 'Version ' + plugin.version : '';
        if (plugin && name !== 'list') { picture(head, plugin); }
        saveNote('');
        tip.hide();
    }

    function listed(id) { return plugins.filter(function (item) { return item.id === id; })[0] || null; }

    function drawList() {
        var list = byId('plugin-list');
        list.textContent = '';
        byId('plugins-empty').hidden = plugins.length > 0;
        plugins.forEach(function (item) {
            var row = el('div', 'settings-section plugin-row');
            row.setAttribute('role', 'listitem');
            var image = el('span', 'plugin-picture');
            image.setAttribute('aria-hidden', 'true');
            picture(image, item);
            row.appendChild(image);

            var info = el('div', 'plugin-info');
            var name = el('div', 'plugin-name');
            name.appendChild(el('h2', '', item.name));
            if (item.version) { name.appendChild(el('span', 'plugin-version', 'Version ' + item.version)); }
            var problem = PROBLEM_STATES.indexOf(item.state) >= 0;
            name.appendChild(el('span', 'plugin-state' + (item.enabled ? ' is-on' : problem ? ' is-problem' : ''),
                STATE_LABELS[item.state] || item.state.replace(/_/g, ' ').replace(/\b[a-z]/g, function (c) { return c.toUpperCase(); })));
            info.appendChild(name);
            if (item.problem) { info.appendChild(el('p', 'plugin-problem', item.problem)); }
            row.appendChild(info);

            var actions = el('div', 'plugin-actions');
            var toggle = el('label', 'toggle-field');
            var check = el('input');
            check.type = 'checkbox';
            check.checked = item.enabled;
            check.disabled = toggling !== '' || saving;
            check.setAttribute('data-fid', 'enabled|' + item.id);
            check.addEventListener('change', function () {
                // The switch shows the server's answer, not the wish.
                check.checked = item.enabled;
                if (command('toggle', {plugin: item.id, enabled: !item.enabled})) {
                    toggling = item.id;
                    status((item.enabled ? 'Turning off ' : 'Turning on ') + item.name + '...');
                    drawList();
                }
            });
            toggle.appendChild(check);
            toggle.appendChild(el('span', '', toggling === item.id ? 'Changing...' : item.enabled ? 'On' : 'Off'));
            toggle.dataset.help = 'Turn ' + item.name + ' on or off.';
            actions.appendChild(toggle);
            if (item.hasIngamePage || item.hasSettings) {
                var open = el('button', 'button secondary compact', item.hasIngamePage ? 'Open' : 'Settings');
                open.type = 'button';
                open.setAttribute('data-fid', 'open|' + item.id);
                open.addEventListener('click', function () { openPlugin(item); });
                actions.appendChild(open);
            }
            if (item.enabled && item.pageTitle) {
                var web = el('button', 'button secondary compact', 'Open ' + item.pageTitle + ' ↗');
                web.type = 'button';
                web.dataset.help = 'Close this window and open the plugin\'s web page in the server browser.';
                web.addEventListener('click', function () { command('fullPage', {plugin: item.id}); });
                actions.appendChild(web);
            }
            row.appendChild(actions);
            list.appendChild(row);
        });
    }

    function openPlugin(item) {
        clearForm();
        current = item.id;
        show(item.hasIngamePage ? 'author' : 'form', item);
        status(item.hasIngamePage ? 'Opening page...' : 'Loading settings...');
        command(item.hasIngamePage ? 'author' : 'form', {plugin: item.id});
    }

    function backToList() {
        clearForm();
        current = '';
        show('list');
        status('Loading plugins...');
        command('list');
    }

    // Leaves the form or page, asking first when the form has unsaved edits.
    function leave(then) {
        if (screen === 'form' && Object.keys(edits).length) {
            afterDiscard = then;
            var count = Object.keys(edits).length;
            byId('unsaved-summary').textContent = count + (count === 1 ? ' setting has' : ' settings have') + ' changed and not been saved.';
            byId('unsaved-backdrop').hidden = false;
            byId('unsaved-keep').focus();
            return;
        }
        then();
    }

    function keepEditing() {
        byId('unsaved-backdrop').hidden = true;
        afterDiscard = null;
        var first = byId('form-sections').querySelector('.is-dirty input, .is-dirty select, .is-dirty textarea, .is-dirty button');
        if (first) { first.focus(); }
    }

    function closeWindow() { leave(function () { command('close'); }); }

    // ---- Settings form --------------------------------------------------------------------------

    function clearForm() {
        form = null;
        rows = {};
        edits = {};
        errors = {};
        removeFrame();
        byId('form-sections').textContent = '';
    }

    function same(left, right) { return JSON.stringify(left) === JSON.stringify(right); }

    // The value a row shows now: an unsaved edit (null = the default), else the saved value.
    function shownValue(setting) {
        if (Object.prototype.hasOwnProperty.call(edits, setting.key)) {
            return edits[setting.key] === null ? setting.default : edits[setting.key];
        }
        return setting.value;
    }

    // Records the value a control holds now; going back to the saved value drops the edit.
    function setEdit(setting, value) {
        delete errors[setting.key];
        if (setting.type !== 'secret' && same(value, setting.value)) {
            delete edits[setting.key];
        } else {
            edits[setting.key] = value;
        }
        refreshForm();
    }

    function button(text, onClick) {
        var node = el('button', 'button secondary compact', text);
        node.type = 'button';
        node.addEventListener('click', onClick);
        return node;
    }

    function rangeText(setting) {
        var min = typeof setting.min === 'number', max = typeof setting.max === 'number';
        return min && max ? setting.min + ' to ' + setting.max : min ? 'At least ' + setting.min : max ? 'At most ' + setting.max : '';
    }

    // Builds one setting's row: label, control, Default (or Clear for a secret) and its message line.
    function settingRow(setting) {
        var box = el('div', 'field mcm-row');
        var caption = el('span', '', setting.label);
        box.appendChild(caption);
        if (setting.description) { box.dataset.help = setting.description; }
        var line = el('div', 'mcm-control');
        var row = {setting: setting, box: box, parse: null};
        var type = setting.type;
        var node;
        if (type === 'boolean') {
            var toggle = el('label', 'toggle-field mcm-toggle');
            node = el('input');
            node.type = 'checkbox';
            var state = el('span');
            toggle.appendChild(node);
            toggle.appendChild(state);
            line.appendChild(toggle);
            node.addEventListener('change', function () { setEdit(setting, node.checked); });
            row.set = function (value) { node.checked = value === true; state.textContent = value === true ? 'On' : 'Off'; };
        } else if (type === 'enum' || /_connector$/.test(type)) {
            node = el('select');
            var choices = type === 'enum' ? setting.options : [{value: 0, label: 'Global Default'}].concat(
                ((form.connectors || {})[setting.connectorKind] || []).map(function (item) { return {value: item.id, label: item.label}; }));
            choices.forEach(function (choice) {
                var option = el('option', '', choice.label);
                option.value = JSON.stringify(choice.value);
                node.appendChild(option);
            });
            node.setAttribute('aria-label', setting.label);
            line.appendChild(node);
            node.addEventListener('change', function () { setEdit(setting, JSON.parse(node.value)); });
            row.set = function (value) {
                var wanted = JSON.stringify(value);
                var found = Array.prototype.some.call(node.options, function (item) { return item.value === wanted; });
                if (!found && value !== null && value !== undefined) {
                    // A saved value outside the list is shown as it is, never silently replaced.
                    var extra = el('option', '', String(value) + ' (Saved)');
                    extra.value = wanted;
                    node.insertBefore(extra, node.firstChild);
                }
                node.value = wanted;
            };
        } else if (type === 'integer' || type === 'number') {
            var slider = typeof setting.min === 'number' && typeof setting.max === 'number' && typeof setting.step === 'number';
            node = el('input', slider ? 'mcm-slider' : '');
            node.type = slider ? 'range' : 'number';
            if (typeof setting.min === 'number') { node.min = String(setting.min); }
            if (typeof setting.max === 'number') { node.max = String(setting.max); }
            node.step = typeof setting.step === 'number' ? String(setting.step) : type === 'integer' ? '1' : 'any';
            node.setAttribute('aria-label', setting.label);
            line.appendChild(node);
            var output = slider ? el('output', 'mcm-value') : null;
            if (output) { line.appendChild(output); }
            if (!slider && rangeText(setting)) { line.appendChild(el('span', 'plugin-range', rangeText(setting))); }
            row.parse = function () {
                var text = node.value.trim(), value = Number(text);
                if (text === '' || !isFinite(value) || (type === 'integer' && Math.floor(value) !== value)) {
                    return {message: type === 'integer' ? 'Enter a whole number.' : 'Enter a number.'};
                }
                return {value: value};
            };
            node.addEventListener('input', function () {
                if (output) { output.textContent = node.value; }
                var parsed = row.parse();
                row.typing = parsed.message || '';
                if (!parsed.message) { setEdit(setting, parsed.value); } else { refreshForm(); }
            });
            row.set = function (value) {
                if (slider) {
                    // The range takes in a saved value outside it, so drawing never changes the value.
                    node.min = String(Math.min(setting.min, value));
                    node.max = String(Math.max(setting.max, value));
                }
                node.value = value === null || value === undefined ? '' : String(value);
                if (output) { output.textContent = node.value; }
            };
        } else if (type === 'secret') {
            node = el('input');
            node.type = 'password';
            node.autocomplete = 'new-password';
            node.spellcheck = false;
            if (typeof setting.maxLength === 'number') { node.maxLength = setting.maxLength; }
            node.setAttribute('aria-label', setting.label);
            var secretState = el('span', 'secret-state');
            line.appendChild(node);
            line.appendChild(secretState);
            node.addEventListener('input', function () {
                if (node.value !== '') { setEdit(setting, node.value); } else { delete edits[setting.key]; refreshForm(); }
            });
            row.clear = button('Clear', function () { node.value = ''; setEdit(setting, null); });
            row.clear.dataset.help = 'Remove the saved ' + setting.label + ' when you save.';
            line.appendChild(row.clear);
            row.set = function () {
                var clearing = edits[setting.key] === null, typed = typeof edits[setting.key] === 'string';
                secretState.textContent = clearing ? 'Clears On Save' : typed ? 'Replaces On Save' : setting.isSet ? 'Saved' : 'Not Set';
                secretState.className = 'secret-state' + (setting.isSet && !clearing ? ' is-set' : '');
                node.placeholder = setting.isSet ? 'Type a new value to replace it' : 'Not set';
                if (!typed) { node.value = ''; }
                row.clear.hidden = !setting.isSet || clearing;
            };
        } else {
            node = el(type === 'text' ? 'textarea' : 'input');
            if (type === 'text') { node.rows = 4; } else { node.type = 'text'; }
            node.maxLength = typeof setting.maxLength === 'number' ? setting.maxLength : type === 'text' ? 8000 : 500;
            node.spellcheck = false;
            node.setAttribute('aria-label', setting.label);
            line.appendChild(node);
            node.addEventListener('input', function () { setEdit(setting, node.value); });
            row.set = function (value) { node.value = value === null || value === undefined ? '' : String(value); };
        }
        node.setAttribute('data-fid', 'setting|' + setting.key);
        row.control = node;
        if (type !== 'secret') {
            row.reset = button('Default', function () { row.typing = ''; setEdit(setting, null); row.set(setting.default); refreshForm(); });
            row.reset.dataset.help = 'Use the default value when you save.';
            line.appendChild(row.reset);
        }
        box.appendChild(line);
        row.note = el('p', 'field-note');
        box.appendChild(row.note);
        row.set(shownValue(setting));
        rows[setting.key] = row;
        return box;
    }

    function drawForm(data) {
        form = data;
        rows = {};
        var holder = byId('form-sections');
        holder.textContent = '';
        var count = 0;
        form.sections.forEach(function (section) {
            if (!section.settings.length) { return; }
            var box = el('section', 'settings-section');
            box.appendChild(el('h2', '', section.title));
            section.settings.forEach(function (setting) { box.appendChild(settingRow(setting)); count++; });
            holder.appendChild(box);
        });
        if (!count) { holder.appendChild(el('p', 'plugins-empty', 'This plugin has no settings to change in game.')); }
        refreshForm();
    }

    // Whether a setting shows now: its visibility rule's setting must hold one of the listed values.
    function visible(setting) {
        var rule = setting.visibleIf;
        var target = rule && rows[rule.setting];
        if (!target) { return true; }
        var value = shownValue(target.setting);
        return rule['in'].some(function (item) { return same(item, value); });
    }

    // Updates marks, visibility, messages and buttons without rebuilding the controls being typed in.
    function refreshForm() {
        var keys = Object.keys(rows);
        var typing = false;
        keys.forEach(function (key) {
            var row = rows[key], setting = row.setting;
            var dirty = Object.prototype.hasOwnProperty.call(edits, key);
            var message = errors[key] || row.typing || '';
            row.box.hidden = !visible(setting);
            row.box.classList.toggle('is-dirty', dirty && !message);
            row.box.classList.toggle('has-error', !!message);
            row.note.textContent = message;
            row.note.className = 'field-note' + (message ? ' error' : '');
            row.note.hidden = !message;
            if (row.reset) {
                row.reset.disabled = saving || edits[key] === null || (!dirty && same(setting.value, setting.default));
            }
            if (setting.type === 'secret' && row.set) { row.set(); }
            if (setting.type === 'boolean') { row.set(shownValue(setting)); }
            row.control.disabled = saving;
            if (row.clear) { row.clear.disabled = saving; }
            typing = typing || !!row.typing;
        });
        var changed = Object.keys(edits).length;
        byId('save-button').disabled = saving || fenced || typing || !changed;
        byId('reset-all-button').disabled = saving || !keys.length;
        if (!saving && !fenced) {
            saveNote(changed ? changed + (changed === 1 ? ' unsaved change' : ' unsaved changes') : '');
        }
    }

    function resetAll() {
        Object.keys(rows).forEach(function (key) {
            var setting = rows[key].setting;
            if (setting.type === 'secret' ? setting.isSet : !same(setting.value, setting.default)) {
                edits[key] = null;
                rows[key].typing = '';
                if (setting.type !== 'secret') { rows[key].set(setting.default); }
            } else {
                delete edits[key];
            }
        });
        refreshForm();
        saveNote('Every setting goes back to its default when you save.');
    }

    function save() {
        if (!form || saving || fenced || !Object.keys(edits).length) { return; }
        // A field that still shows a typing error blocks the save, as it disables the Save button.
        if (Object.keys(rows).some(function (key) { return !!rows[key].typing; })) { return; }
        var values = {};
        Object.keys(edits).forEach(function (key) { values[key] = edits[key]; });
        if (!command('save', {plugin: current, values: values})) {
            saveNote("The settings weren't sent. Shorten long texts and try again.", 'error');
            return;
        }
        saving = true;
        refreshForm();
        saveNote('Saving...');
    }

    // The outcome of a save, from the window's own Save or from a plugin page.
    function saveResult(state) {
        var data = state.data || {};
        saving = false;
        // A late answer for a plugin the window has since left belongs to no open form.
        if (!waitingSave && data.plugin && data.plugin !== current) { return; }
        fenced = state.fenced === true;
        var outcome = state.status;
        if (['saved', 'refused', 'unknown'].indexOf(outcome) >= 0) {
            // A secret reached the server or was turned down; it is typed again, never kept.
            Object.keys(edits).forEach(function (key) { if (typeof edits[key] === 'string' && rows[key] && rows[key].setting.type === 'secret') { delete edits[key]; } });
        }
        if (waitingSave) {
            var reply = waitingSave;
            waitingSave = null;
            reply({outcome: outcome, error: data.error || '', fields: data.fields || {}, form: data.form || null});
            if (data.form) { form = data.form; }
            status(outcome === 'saved' ? '' : data.error || OUTCOME_TEXT[outcome] || '', outcome === 'saved' ? '' : 'error');
            return;
        }
        if (screen !== 'form') { return; }
        if (outcome === 'saved' && data.form) {
            edits = {};
            errors = {};
            drawForm(data.form);
            saveNote('Saved.', 'ok');
            status('');
            return;
        }
        if (outcome === 'refused') {
            errors = data.fields || {};
            refreshForm();
            saveNote(data.error || "The server didn't save the settings.", 'error');
            var first = Object.keys(errors).map(function (key) { return rows[key]; }).filter(function (row) { return row && !row.box.hidden; })[0];
            if (first) { first.control.focus(); }
            return;
        }
        if (outcome === 'unknown' && data.form) {
            edits = {};
            drawForm(data.form);
        } else {
            refreshForm();
        }
        saveNote(OUTCOME_TEXT[outcome] || OUTCOME_TEXT.unknown, 'error');
    }

    // ---- A plugin's own page --------------------------------------------------------------------

    function removeFrame() {
        if (frame) { frame.remove(); }
        frame = null;
        waitingForm.forEach(function (reply) { reply(null); });
        waitingForm = [];
        if (waitingSave) { waitingSave({outcome: 'not_sent', error: '', fields: {}, form: null}); }
        waitingSave = null;
        Object.keys(routeCalls).forEach(function (call) { routeCalls[call]({httpStatus: 0, routeStatus: 0, body: null}); });
        routeCalls = {};
        byId('author-slot').textContent = '';
    }

    function showFrame(url) {
        removeFrame();
        frame = el('iframe');
        frame.title = byId('plugins-title').textContent;
        // Scripts and forms only: the page cannot reach this window's document, only post messages to it.
        frame.setAttribute('sandbox', 'allow-scripts allow-forms');
        frame.referrerPolicy = 'no-referrer';
        frame.addEventListener('load', function () { status(''); });
        frame.src = url;
        byId('author-slot').appendChild(frame);
        // The bridge's settings calls use the form this window reads now.
        command('form', {plugin: current});
    }

    // Answers one message of the plugin page. Only the shown frame's own messages count.
    window.addEventListener('message', function (event) {
        if (!frame || event.source !== frame.contentWindow || screen !== 'author') { return; }
        var message = event.data;
        if (!message || message.chimPlugin !== 1 || typeof message.id !== 'number' || typeof message.type !== 'string') { return; }
        var source = frame.contentWindow;
        var replied = false;
        var timer = 0;
        var reply = function (answer) {
            if (replied) { return; }
            replied = true;
            window.clearTimeout(timer);
            if (frame && frame.contentWindow === source) {
                source.postMessage({chimPlugin: 1, reply: message.id, answer: answer}, '*');
            }
        };
        timer = window.setTimeout(function () { reply(null); }, BRIDGE_TIMEOUT_MS);
        if (message.type === 'getSettings') {
            if (form) { reply(form); } else { waitingForm.push(reply); }
        } else if (message.type === 'saveSettings') {
            if (waitingSave || !form || !message.values || typeof message.values !== 'object' ||
                !command('save', {plugin: current, values: message.values})) {
                reply({outcome: waitingSave ? 'busy' : 'invalid', error: '', fields: {}, form: null});
                return;
            }
            waitingSave = reply;
        } else if (message.type === 'callRoute') {
            var call = String(++nextCall);
            routeCalls[call] = reply;
            if (!command('route', {plugin: current, call: call, method: String(message.method || ''), path: String(message.path || ''),
                query: message.query || null, body: message.body === undefined ? null : message.body})) {
                delete routeCalls[call];
                reply({httpStatus: 0, routeStatus: 0, body: null});
            }
        } else if (message.type === 'back') {
            reply(true);
            backToList();
        } else if (message.type === 'close') {
            reply(true);
            command('close');
        } else {
            reply(null);
        }
    });

    // ---- Native state ---------------------------------------------------------------------------

    function retire() {
        active = false;
        saving = false;
        fenced = false;
        toggling = '';
        clearForm();
        plugins = [];
        byId('plugin-list').textContent = '';
        byId('unsaved-backdrop').hidden = true;
        afterDiscard = null;
        shell.hidden = true;
        tip.hide();
        if (window.chimDropdown) { window.chimDropdown.close(false); }
    }

    window.chimPluginsSetState = function (json) {
        var state;
        try { state = typeof json === 'string' ? JSON.parse(json) : json; } catch (error) { return; }
        if (!state || !number.test(state.opening) || !number.test(state.request) || !number.test(state.write) || typeof state.kind !== 'string') { return; }
        if (isNewer(state.opening, opening) || !active) {
            // Only the first state of a new opening starts it; anything else of an unknown opening is stale.
            if (state.kind !== 'list' || state.status !== 'loading' || !isNewer(state.opening, opening)) { return; }
            retire();
            opening = state.opening;
            request = state.request;
            write = state.write;
            active = true;
            shell.hidden = false;
            show('list');
            // The native view reads the list itself under the receipt this state carries.
            status('Loading plugins...');
            byId('close-button').focus();
            return;
        }
        if (state.opening !== opening) { return; }
        var data = state.data || {};
        if (state.kind === 'closed') {
            retire();
            return;
        }
        if (state.kind === 'route') {
            var waiting = routeCalls[data.call];
            if (waiting && data.plugin === current) {
                delete routeCalls[data.call];
                waiting(state.status === 'ready' ? {httpStatus: data.httpStatus, routeStatus: data.routeStatus, body: data.body} : {httpStatus: 0, routeStatus: 0, body: null});
            }
            return;
        }
        if (state.kind === 'save' || state.kind === 'toggle') {
            if (state.write !== write) { return; }
            if (state.kind === 'save') {
                saveResult(state);
                return;
            }
            var item = listed(data.plugin);
            toggling = '';
            if (state.status === 'saved' && item) {
                status(item.name + (item.enabled ? ' is off.' : ' is on.'));
            } else {
                status(data.error || OUTCOME_TEXT[state.status] || OUTCOME_TEXT.unknown, 'error');
            }
            if (screen === 'list') { command('list'); }
            return;
        }
        if (state.request !== request) { return; }
        if (state.kind === 'list' && screen === 'list') {
            if (state.status === 'error') {
                status("Can't load plugins. Check the CHIM server, then press Refresh.", 'error');
                return;
            }
            if (state.status !== 'ready' || !Array.isArray(data.plugins)) { return; }
            plugins = data.plugins;
            if (byId('status-line').textContent === 'Loading plugins...') { status(''); }
            drawList();
        } else if (state.kind === 'form' && data.plugin && (data.plugin.id || data.plugin) === current) {
            if (state.status !== 'ready') {
                status("Can't load this plugin's settings. Check the CHIM server, then press Refresh.", 'error');
                waitingForm.forEach(function (reply) { reply(null); });
                waitingForm = [];
                return;
            }
            fenced = state.fenced === true;
            if (screen === 'author') {
                form = data;
                waitingForm.forEach(function (reply) { reply(form); });
                waitingForm = [];
                return;
            }
            if (screen !== 'form') { return; }
            edits = {};
            errors = {};
            status('');
            show('form', data.plugin);
            drawForm(data);
            var first = byId('form-sections').querySelector('input, select, textarea');
            if (first) { first.focus(); }
        } else if (state.kind === 'author' && data.plugin === current && screen === 'author') {
            if (state.status !== 'ready' || typeof data.url !== 'string' || !/^\.\.\/\.\.\/\.\.\/CHIM\/Plugins\/[a-z0-9-]+\/ingame\/[A-Za-z0-9._\/-]+$/.test(data.url)) {
                status("Can't open this plugin's page. Check that its mod is installed.", 'error');
                return;
            }
            showFrame(data.url);
        }
    };

    // ---- Buttons and keys -----------------------------------------------------------------------

    byId('close-button').addEventListener('click', closeWindow);
    byId('footer-close').addEventListener('click', closeWindow);
    byId('back-button').addEventListener('click', function () { leave(backToList); });
    byId('save-button').addEventListener('click', save);
    byId('reset-all-button').addEventListener('click', resetAll);
    byId('refresh-button').addEventListener('click', function () {
        if (screen === 'list') {
            status('Loading plugins...');
            command('list');
        } else if (screen === 'form') {
            leave(function () {
                clearForm();
                fenced = false;
                status('Loading settings...');
                command('form', {plugin: current});
            });
        }
    });
    byId('form-page').addEventListener('submit', function (event) { event.preventDefault(); save(); });
    byId('unsaved-keep').addEventListener('click', keepEditing);
    byId('unsaved-discard').addEventListener('click', function () {
        var then = afterDiscard;
        byId('unsaved-backdrop').hidden = true;
        afterDiscard = null;
        edits = {};
        if (then) { then(); }
    });
    document.addEventListener('keydown', function (event) {
        if (!active || shell.hidden) { return; }
        var dialog = !byId('unsaved-backdrop').hidden;
        if (event.key === 'Escape') {
            event.preventDefault();
            if (dialog) { keepEditing(); } else if (screen === 'list') { closeWindow(); } else { leave(backToList); }
        } else if (dialog && event.key === 'Tab') {
            event.preventDefault();
            (document.activeElement === byId('unsaved-keep') ? byId('unsaved-discard') : byId('unsaved-keep')).focus();
        } else if (event.key === 'Enter' && screen === 'form' && event.target.tagName === 'INPUT' && event.target.type !== 'checkbox') {
            // Enter in a field saves, as a form does; text areas keep their new line.
            event.preventDefault();
            save();
        }
    });
}());
