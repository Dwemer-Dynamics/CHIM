// Build settings fields and draw Global Settings, including the Common tab and starred keys.
window.ChimSettings.createControls = function (session, edits, render) {
    'use strict';

    var {byId, el, clear, byteLength, same, findSetting, labelOf, humanize, CONNECTOR_LABELS, SETTING_LABELS,
        WEB_NOTE, READ_ONLY_NOTE} = window.ChimSettings;
    var {shown, edit, track, editable, note} = edits;
    var {isLoading, isBroken} = session;

    var MAX_TEXT_BYTES = 8000;
    // The edit of a connector choice that removes the stored value, so the server's default applies.
    var RESET = {reset: true};
    // Hints shown in empty text boxes whose empty value has a meaning.
    var SETTING_PLACEHOLDERS = {'stt.open_mic.device': 'Default microphone'};
    var globalGroup = '';

    // ---- Controls ------------------------------------------------------------------------------

    // Builds the control of one value: a checkbox, number, list, line or text box, as the server
    // describes the setting. read() checks what was typed before it can become an edit.
    function makeControl(spec, onChange) {
        var kind = spec.control;
        var isNumber = kind === 'int' || kind === 'float';
        var node = el(kind === 'select' ? 'select' : kind === 'multiline' ? 'textarea' : 'input');
        if (kind === 'bool') {
            node.type = 'checkbox';
        } else if (kind === 'select') {
            spec.options.forEach(function (option) {
                var item = el('option', '', option.label || String(option.value));
                item.value = JSON.stringify(option.value);
                node.appendChild(item);
            });
        } else if (kind === 'multiline') {
            node.rows = spec.rows || 4;
        } else {
            node.type = isNumber ? 'number' : 'text';
            if (isNumber) {
                if (typeof spec.min === 'number') { node.min = spec.min; }
                if (typeof spec.max === 'number') { node.max = spec.max; }
                node.step = kind === 'int' ? '1' : 'any';
            }
            node.readOnly = kind === 'readonly';
        }
        if (typeof spec.maxLength === 'number' && (kind === 'text' || kind === 'multiline')) { node.maxLength = spec.maxLength; }
        if (spec.placeholder && kind === 'text') { node.placeholder = spec.placeholder; }
        var control = {node: node};
        control.set = function (value) {
            if (kind === 'bool') {
                node.checked = value === true;
            } else if (kind === 'select') {
                var wanted = JSON.stringify(value);
                var found = Array.prototype.some.call(node.options, function (item) { return item.value === wanted; });
                if (!found) {
                    // A stored value outside the list is shown as it is, never silently replaced.
                    var extra = el('option', '', value === null || value === undefined ? 'Not set' : String(value) + ' (stored)');
                    extra.value = value === null || value === undefined ? '' : wanted;
                    node.insertBefore(extra, node.firstChild);
                }
                node.value = found || (value !== null && value !== undefined) ? wanted : '';
            } else if (kind === 'readonly') {
                node.value = value === null || value === undefined ? '' : String(value);
                node.placeholder = 'Not set';
            } else {
                node.value = value === null || value === undefined ? '' : String(value);
            }
        };
        control.read = function () {
            if (kind === 'bool') { return {ok: true, value: node.checked}; }
            if (kind === 'select') {
                return node.value === '' ? {ok: false, message: 'Choose a value.'} : {ok: true, value: JSON.parse(node.value)};
            }
            if (isNumber) {
                var text = node.value.trim();
                var number = Number(text);
                if (text === '' || !isFinite(number) || (kind === 'int' && Math.floor(number) !== number)) {
                    return {ok: false, message: kind === 'int' ? 'Enter a whole number.' : 'Enter a number.'};
                }
                if ((typeof spec.min === 'number' && number < spec.min) || (typeof spec.max === 'number' && number > spec.max)) {
                    return {ok: false, message: 'Use a value from ' + spec.min + ' to ' + spec.max + '.'};
                }
                return {ok: true, value: number};
            }
            if (byteLength(node.value) > (spec.maxBytes || MAX_TEXT_BYTES)) {
                return {ok: false, message: 'This text is too long to save here.'};
            }
            return spec.required && node.value.trim() === '' ? {ok: false, message: 'This cannot be empty.'} : {ok: true, value: node.value};
        };
        if (kind !== 'readonly') {
            node.addEventListener(kind === 'bool' || kind === 'select' ? 'change' : 'input', function () { onChange(control.read()); });
        }
        return control;
    }

    // One labelled value in a form: label, control, optional help line. The wrapper is tracked so an
    // edit, a refusal or a typing problem shows on it. spec.note explains a control that is disabled.
    function fieldRow(scope, field, spec, stored, enabled) {
        var isCheck = spec.control === 'bool';
        var wrapper = el('label', spec.className || (isCheck ? 'toggle-field' : 'field'));
        var control = makeControl(spec, function (result) { edit(scope, field, stored, result); });
        var caption = el('span', '', spec.label);
        if (spec.title) { caption.title = spec.title; }
        control.node.setAttribute('data-fid', scope + '|' + field);
        control.set(shown(scope, field, stored));
        control.node.disabled = !enabled && spec.control !== 'readonly';
        if (isCheck) {
            wrapper.appendChild(control.node);
            wrapper.appendChild(caption);
        } else {
            wrapper.appendChild(caption);
            wrapper.appendChild(control.node);
        }
        if (spec.description) { wrapper.dataset.help = spec.description; }
        var help = spec.note;
        if (help) {
            var box = isCheck ? el('div', 'field') : wrapper;
            if (isCheck) {
                box.appendChild(wrapper);
                box.appendChild(el('small', '', help));
                track(scope, field, box);
                return box;
            }
            if (help.endsWith(WEB_NOTE)) {
                var link = el('button', 'button compact', 'Edit On Web');
                link.type = 'button';
                link.dataset.web = scope === 'globals' ? (/connector_id|^llm\./.test(field) ? 'models' : 'settings')
                    : scope.indexOf('profile:') === 0 ? 'profiles' : 'npcs';
                var detail = help.slice(0, -WEB_NOTE.length).trim();
                if (detail) { box.appendChild(el('small', '', detail)); }
                var group = el('div', 'field');
                group.appendChild(box);
                group.appendChild(link);
                return track(scope, field, group);
            }
            box.appendChild(el('small', '', help));
        }
        return track(scope, field, wrapper);
    }

    // The spec of a setting for fieldRow: its label, help and why it may be shown only.
    function settingSpec(setting, extraNote) {
        var spec = {control: setting.control, label: labelOf(setting.key), description: setting.description,
            min: setting.min, max: setting.max, maxLength: setting.maxLength, options: setting.options || []};
        if (setting.control === 'readonly') {
            spec.note = (setting.description ? setting.description + ' ' : '') + (setting.withheld ? 'Not shown in the game. ' : '') + WEB_NOTE;
        }
        if (extraNote) { spec.note = spec.note ? spec.note + ' ' + extraNote : extraNote; }
        return spec;
    }

    // The control of a global connector choice: the connectors the server lists, "Off" where 0 means
    // none, the value in use even when no listed connector has it, and, over a stored value, the way
    // back to the server's default. A value outside the list is shown as it is, never replaced.
    function connectorSpec(setting) {
        function nameOf(id) {
            if (id === 0 && setting.allowsNone) { return 'Off'; }
            var match = setting.options.filter(function (option) { return option.value === id; })[0];
            return match ? (match.label || 'Connector ' + id) : 'Connector ' + id + ' (not in the list)';
        }
        var options = [];
        if (setting.present && !setting.mode) {
            options.push({value: RESET, label: 'Use Default' + (typeof setting.default === 'number' ? ': ' + nameOf(setting.default) : '')});
        }
        if (setting.value === null) { options.push({value: null, label: ['bgl.llm_connector_id', 'memory.middle_term.llm_connector_id'].indexOf(setting.key) >= 0 ? 'Use Large Tasks Model' : 'Not Selected'}); }
        if (setting.allowsNone) {
            options.push({value: 0, label: setting.mode ? (setting.standard ? 'Not Selected' : 'Use Standard') : 'Off'});
        }
        setting.options.forEach(function (option) { options.push({value: option.value, label: nameOf(option.value)}); });
        var isListed = options.some(function (option) { return option.value === setting.value; });
        if (!isListed) { options.push({value: setting.value, label: nameOf(setting.value)}); }
        var spec = settingSpec(setting, isListed ? '' : 'The connector in use is not among the connectors the server lists.');
        spec.control = 'select';
        spec.label = setting.mode ? 'NPC chat · ' + setting.mode : CONNECTOR_LABELS[setting.key] || spec.label;
        spec.options = options;
        return spec;
    }

    // An override of a profile or NPC: a switch that says whether it overrides, and the value. With
    // the switch off the value in use is shown and the stored override is removed on Save.
    function overrideRow(scope, setting, appendCopyButton) {
        var field = 's:' + setting.key;
        var stored = {present: setting.present, value: setting.present ? setting.value : null};
        var current = shown(scope, field, stored);
        var canEdit = editable(scope) && setting.control !== 'readonly' && typeof setting.revision === 'string';
        var row = el('div', 'override-field' + (current.present ? '' : ' disabled'));
        var spec = settingSpec(setting);
        // A switch override is captioned by what it switches ("Memory"), since its value already says On or Off.
        var name = spec.control === 'bool' ? labelOf(setting.key).replace(/ Enabled$/, '') : labelOf(setting.key);
        var enable = el('label', 'override-enable');
        var toggle = el('input');
        toggle.type = 'checkbox';
        toggle.checked = current.present;
        toggle.disabled = !canEdit;
        toggle.setAttribute('data-fid', scope + '|' + field + '|on');
        enable.appendChild(toggle);
        var caption = el('span', '', name);
        enable.appendChild(caption);
        row.appendChild(enable);
        // The value in use while the override is off, as "Global: 0.85".
        var effective = String(setting.effective);
        if (setting.effective === null) {
            effective = 'Not set';
        } else if (setting.effective === true) {
            effective = 'On';
        } else if (setting.effective === false) {
            effective = 'Off';
        }
        var source = setting.source === 'profile' ? 'this profile' : String(setting.source || '');
        var inherited = el('small', 'override-inherited', source ? source.charAt(0).toUpperCase() + source.slice(1) + ': ' + effective : effective);
        inherited.hidden = current.present;
        spec.label = 'Value';
        spec.className = spec.control === 'bool' ? 'toggle-field' : 'field';
        var control = makeControl(spec, function (result) {
            edit(scope, field, stored, result.ok ? {ok: true, value: {present: true, value: result.value}} : result);
        });
        control.node.setAttribute('data-fid', scope + '|' + field);
        control.node.setAttribute('aria-label', name + ' Value');
        control.set(current.present ? current.value : setting.effective);
        control.node.disabled = !canEdit || !current.present;
        var box = el('div', 'field');
        if (spec.control === 'bool') {
            // A checkbox alone beside the override switch reads as a second switch, so it is captioned.
            var valueLabel = el('label', 'toggle-field override-value');
            valueLabel.appendChild(control.node);
            var valueText = valueLabel.appendChild(el('span', '', control.node.checked ? 'On' : 'Off'));
            control.node.addEventListener('change', function () { valueText.textContent = control.node.checked ? 'On' : 'Off'; });
            box.appendChild(valueLabel);
        } else {
            box.appendChild(control.node);
        }
        box.appendChild(inherited);
        if (spec.description) { row.dataset.help = spec.description; }
        if (spec.note) { box.appendChild(el('small', '', spec.note)); }
        row.appendChild(box);
        if (appendCopyButton && typeof setting.revision === 'string') {
            appendCopyButton(box, scope, setting, name);
        }
        toggle.addEventListener('change', function () {
            row.classList.toggle('disabled', !toggle.checked);
            control.node.disabled = !toggle.checked;
            inherited.hidden = toggle.checked;
            if (toggle.checked) {
                var result = control.read();
                edit(scope, field, stored, result.ok ? {ok: true, value: {present: true, value: result.value}} : result);
            } else {
                control.set(setting.effective);
                if (valueText) { valueText.textContent = control.node.checked ? 'On' : 'Off'; }
                edit(scope, field, stored, {ok: true, value: {present: false, value: null}});
            }
        });
        return track(scope, field, row);
    }

    // An on/off setting of an NPC as in the original's Profile Features: the switch and an Inherit
    // button that removes the NPC's own value so its profile decides again.
    function featureCard(scope, setting) {
        var field = 's:' + setting.key;
        var stored = {present: setting.present, value: setting.present ? setting.value : null};
        var current = shown(scope, field, stored);
        var canEdit = editable(scope) && typeof setting.revision === 'string';
        var card = el('div', 'toggle-card');
        var toggle = el('input');
        toggle.type = 'checkbox';
        toggle.checked = current.present ? current.value === true : setting.effective === true;
        toggle.disabled = !canEdit;
        toggle.setAttribute('data-fid', scope + '|' + field);
        toggle.setAttribute('aria-label', labelOf(setting.key));
        var caption = el('span', 'toggle-label', labelOf(setting.key));
        if (setting.description) { card.dataset.help = setting.description; }
        // Encounter permissions belong only to this NPC. Removing a value always turns it off.
        var encounter = setting.key.indexOf('bgl.encounter.') === 0;
        var resetLabel = encounter ? 'Reset' : 'Inherit';
        var defaultLabel = encounter ? 'Default' : 'Inherited';
        var inherit = el('button', 'inherit-button' + (current.present ? '' : ' inherited'), current.present ? resetLabel : defaultLabel);
        inherit.type = 'button';
        inherit.disabled = !canEdit || !current.present;
        inherit.setAttribute('aria-label', encounter ? 'Reset ' + labelOf(setting.key) + ' to Off' : 'Inherit ' + labelOf(setting.key) + ' from the profile');
        inherit.setAttribute('data-fid', scope + '|' + field + '|inherit');
        function update(value) {
            edit(scope, field, stored, {ok: true, value: value});
            inherit.textContent = value.present ? resetLabel : defaultLabel;
            inherit.classList.toggle('inherited', !value.present);
            inherit.disabled = !value.present;
        }
        toggle.addEventListener('change', function () { update({present: true, value: toggle.checked}); });
        inherit.addEventListener('click', function () {
            toggle.checked = !encounter && setting.effective === true;
            update({present: false, value: null});
        });
        card.appendChild(toggle);
        card.appendChild(caption);
        card.appendChild(inherit);
        return track(scope, field, card);
    }

    // The Common tab of Global Settings shows the starred settings: the comma-separated keys of this
    // setting, shared with the web Settings page. A star is an edit of it, saved with the other edits.
    var FAVORITES_KEY = 'ui.favorite_settings';
    var COMMON_GROUP = 'common';

    // The starred keys as the page shows them: the unsaved edit when there is one.
    function starredKeys(favorites) {
        var value = favorites ? shown('globals', FAVORITES_KEY, favorites.value) : '';
        return typeof value === 'string' && value !== '' ? value.split(',') : [];
    }

    // Global Settings: the Common tab, then one tab per group, one card per part of the key, one row per setting.
    function renderGlobals() {
        var tabs = byId('global-tabs');
        var sections = byId('global-sections');
        clear(tabs);
        clear(sections);
        var data = session.store.globals;
        if (isLoading('globals') || isBroken('globals') || !data) {
            sections.appendChild(el('p', 'loading-row', isBroken('globals') ? 'Global settings are unavailable.' : 'Loading global settings...'));
            return;
        }
        var favorites = findSetting(data.settings, FAVORITES_KEY);
        // Starring needs the list as text the plugin can save; an older plugin shows no stars.
        var canStar = !!favorites && favorites.control === 'favorites' && typeof favorites.value === 'string';
        var starred = canStar ? starredKeys(favorites) : [];
        var settings = data.settings.filter(function (setting) { return setting.key !== FAVORITES_KEY; });
        var groups = canStar ? [COMMON_GROUP] : [];
        settings.forEach(function (setting) { if (groups.indexOf(setting.group) < 0) { groups.push(setting.group); } });
        if (groups.indexOf(globalGroup) < 0) { globalGroup = groups[0] || ''; }
        groups.forEach(function (group) {
            var tab = el('button', 'sub-tab' + (group === globalGroup ? ' active' : ''), humanize(group));
            tab.type = 'button';
            tab.id = 'global-tab-' + group;
            tab.setAttribute('role', 'tab');
            tab.setAttribute('aria-selected', group === globalGroup ? 'true' : 'false');
            tab.addEventListener('click', function () {
                globalGroup = group;
                render();
            });
            tabs.appendChild(tab);
        });
        var isCommon = globalGroup === COMMON_GROUP;
        var shownSettings = isCommon
            ? starred.map(function (key) { return findSetting(settings, key); }).filter(Boolean)
            : settings.filter(function (setting) { return setting.group === globalGroup; });
        if (isCommon) {
            var intro = el('div', 'settings-section common-intro');
            intro.appendChild(el('span', '', 'Starred settings'));
            intro.appendChild(el('small', 'field-note', shownSettings.length
                ? 'Press a star to add or remove one.'
                : 'No starred settings yet. Press the star beside any setting on the other tabs, then Save.'));
            sections.appendChild(track('globals', FAVORITES_KEY, intro));
        }
        // Settings of a group are gathered in cards by the second part of their key; on Common, by group.
        function cardOf(setting) {
            var parts = setting.key.split('.');
            return isCommon ? setting.group : parts.length > 2 ? parts[1].replace(/_/g, ' ') : 'general';
        }
        // Within a card an "enabled" switch comes first; cards keep the order of their first setting.
        var cardOrder = [];
        shownSettings.forEach(function (setting) { if (cardOrder.indexOf(cardOf(setting)) < 0) { cardOrder.push(cardOf(setting)); } });
        function isSwitch(setting) { return setting.control === 'bool' && /(^|\.)enabled$/.test(setting.key); }
        shownSettings = shownSettings.map(function (setting, index) { return {setting: setting, index: index}; }).sort(function (left, right) {
            return (cardOrder.indexOf(cardOf(left.setting)) - cardOrder.indexOf(cardOf(right.setting)))
                || ((isSwitch(left.setting) ? 0 : 1) - (isSwitch(right.setting) ? 0 : 1)) || (left.index - right.index);
        }).map(function (entry) { return entry.setting; });
        var cards = {};
        shownSettings.forEach(function (setting) {
            var parts = setting.key.split('.');
            var name = cardOf(setting);
            if (!cards[name]) {
                cards[name] = el('section', 'settings-section');
                cards[name].appendChild(el('h2', '', humanize(name)));
                sections.appendChild(cards[name]);
            }
            var spec = setting.control === 'connector' ? connectorSpec(setting) : settingSpec(setting, '');
            if (parts.length > 2 && !CONNECTOR_LABELS[setting.key]) { spec.label = SETTING_LABELS[setting.key] || labelOf(parts.slice(1).join('.')); }
            if (SETTING_PLACEHOLDERS[setting.key]) { spec.placeholder = SETTING_PLACEHOLDERS[setting.key]; }
            var row = fieldRow('globals', setting.key, spec, setting.value, editable('globals'));
            // A small mark beside the label when the stored value differs from the default; nothing when default.
            if (setting.present && setting.default !== null && setting.default !== undefined && !same(setting.value, setting.default)) {
                var caption = row.querySelector('span');
                var changed = el('span', 'changed-mark', 'Custom');
                changed.title = 'Default: ' + (setting.default === true ? 'On' : setting.default === false ? 'Off' : String(setting.default));
                if (caption) { caption.appendChild(changed); }
            }
            if (!canStar || setting.mode) {
                cards[name].appendChild(row);
                return;
            }
            var isStarred = starred.indexOf(setting.key) >= 0;
            var star = el('button', 'star-button' + (isStarred ? ' active' : ''), isStarred ? '★' : '☆');
            star.type = 'button';
            star.disabled = !editable('globals');
            star.title = isStarred ? 'Remove from Common' : 'Add to Common';
            star.setAttribute('aria-label', star.title + ': ' + spec.label);
            star.setAttribute('aria-pressed', isStarred ? 'true' : 'false');
            star.setAttribute('data-star', setting.key);
            star.addEventListener('click', function () {
                var keys = starredKeys(favorites).filter(function (key) { return key !== setting.key; });
                if (!isStarred) { keys.push(setting.key); }
                edit('globals', FAVORITES_KEY, favorites.value, {ok: true, value: keys.join(',')});
                render();
                var again = sections.querySelector('[data-star="' + setting.key + '"]');
                if (again) { again.focus(); }
            });
            var line = el('div', 'starred-line');
            line.appendChild(row);
            line.appendChild(star);
            cards[name].appendChild(line);
        });
        if (!session.canSave) { note('globals', READ_ONLY_NOTE, ''); }
    }

    return {fieldRow, overrideRow, featureCard, renderGlobals};
};
