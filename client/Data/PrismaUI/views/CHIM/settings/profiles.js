// Manage profile selection, editing, presets and actions, including copy confirmation.
window.ChimSettings.createProfiles = function (session, edits, controls, sendCommand, requestRead, render) {
    'use strict';

    var {byId, el, clear, nextNumber, labelOf, WEB_NOTE, READ_ONLY_NOTE, OUTCOME_TEXT} = window.ChimSettings;
    var {isLoading, isBroken} = session;
    var {shown, editable, draftCount, note} = edits;
    var {fieldRow, overrideRow} = controls;

    var selectedProfile = 0;
    // Profile actions: the number of the last one sent and of the one awaited, what box is open
    // ("new", "delete", "presetSave", "presetOverwrite", "copy"), the reviewed copy, the presets as
    // last listed, and the line that says how the last action ended.
    var profileWrite = '';
    var profileAct = newProfileAct();

    // Reset the selection and pending action, keeping the last command number.
    function reset() {
        selectedProfile = 0;
        profileAct = newProfileAct();
    }

    // Refresh retries a failed preset list along with the profile.
    function retryPresets() {
        if (profileAct.presetsStatus === 'error') { profileAct.presetsStatus = 'idle'; profileAct.presetNote = ''; }
    }

    // A list refresh may have removed the selected profile.
    function afterRead() {
        startPresets();
        // The profile list is followed by the selected profile, so the editor never shows old values.
        if (session.view.status === 'ready' && session.view.what === 'profiles' && session.page === 'profiles' && selectedProfile) {
            var exists = session.store.profiles.profiles.some(function (profile) { return profile.id === selectedProfile; });
            if (exists) { requestRead('profile', {id: selectedProfile}); } else { selectedProfile = 0; render(); }
        }
    }

    // Profiles: the list; the editor beside it is drawn by renderProfile().
    function renderProfiles() {
        var list = byId('profile-list');
        clear(list);
        var data = session.store.profiles;
        if (!data || isLoading('profiles') || isBroken('profiles')) {
            list.appendChild(el('p', 'loading-row', isBroken('profiles') ? 'Profiles are unavailable.' : 'Loading profiles...'));
        } else {
            data.profiles.forEach(function (profile) {
                var card = el('button', 'profile-card' + (profile.id === selectedProfile ? ' active' : ''));
                card.type = 'button';
                card.id = 'profile-card-' + profile.id;
                card.setAttribute('aria-pressed', profile.id === selectedProfile ? 'true' : 'false');
                card.disabled = edits.saving;
                var title = el('span', 'profile-card-title');
                title.appendChild(el('strong', '', profile.label));
                card.appendChild(title);
                if (draftCount('profile:' + profile.id)) { card.appendChild(el('small', '', 'Unsaved')); }
                card.addEventListener('click', function () {
                    if (edits.saving) { return; }
                    selectedProfile = profile.id;
                    requestRead('profile', {id: profile.id});
                });
                list.appendChild(card);
            });
            if (!data.complete) { list.appendChild(el('p', 'field-note', 'Only the first 100 profiles are listed.')); }
        }
        renderProfile();
        renderProfileActions();
    }

    // ---- Profile actions -----------------------------------------------------------------------

    // The profile actions before anything was asked.
    function newProfileAct() {
        return {pending: '', op: '', mode: '', copy: null, presets: null, presetsStatus: 'idle', note: '', noteKind: '', presetNote: '', presetKind: '', draftName: ''};
    }

    // The profile the editor shows after a completed read, or null.
    function shownProfile() {
        return session.store.profile && session.store.profile.id === selectedProfile && session.view.status === 'ready' && session.view.what === 'profile' ? session.store.profile : null;
    }

    // Sends one profile action with the next number; the answer comes to chimConfigProfileResult.
    function startProfileAction(op, extra) {
        if (profileAct.pending || edits.saving || !session.canSave) { return; }
        var profile = shownProfile();
        var command = {action: 'profileAction', op: op, write: nextNumber(profileWrite)};
        if (profile) { command.id = profile.id; }
        Object.keys(extra || {}).forEach(function (key) { command[key] = extra[key]; });
        profileWrite = command.write;
        profileAct.pending = command.write;
        profileAct.op = op;
        if (op !== 'presets') {
            profileAct.note = 'Working...';
            profileAct.noteKind = '';
        }
        if (!sendCommand(command)) {
            profileAct.pending = '';
            profileAct.note = OUTCOME_TEXT.not_sent;
            profileAct.noteKind = 'error';
        }
        render();
    }

    // Lists the presets once the Profiles page shows a profile; Apply and the others need it.
    function startPresets() {
        if (session.page === 'profiles' && shownProfile() && session.canSave && profileAct.presetsStatus === 'idle' && !profileAct.pending && !edits.saving) {
            profileAct.presetsStatus = 'loading';
            startProfileAction('presets');
        }
    }

    // A one-line name box with a confirm and a cancel button, for New and Save as new.
    function nameBox(box, label, maxLength, confirmText, onConfirm) {
        var field = el('label', 'form-field');
        field.appendChild(el('span', '', label));
        var input = el('input');
        input.type = 'text';
        input.maxLength = maxLength;
        input.id = box.id + '-name';
        // What was typed survives a redraw of the box.
        input.value = profileAct.draftName;
        field.appendChild(input);
        box.appendChild(field);
        var buttons = el('div', 'profile-action-buttons');
        var cancel = el('button', 'button secondary compact', 'Cancel');
        cancel.type = 'button';
        cancel.addEventListener('click', function () { profileAct.mode = ''; render(); });
        var confirm = el('button', 'button primary compact', confirmText);
        confirm.type = 'button';
        confirm.id = box.id + '-confirm';
        confirm.disabled = input.value.trim() === '';
        input.addEventListener('input', function () {
            profileAct.draftName = input.value;
            confirm.disabled = input.value.trim() === '';
        });
        input.addEventListener('keydown', function (event) {
            if ((event.key === 'Enter' || event.keyCode === 13) && input.value.trim() !== '') {
                event.preventDefault();
                onConfirm(input.value.trim());
            }
        });
        confirm.addEventListener('click', function () { onConfirm(input.value.trim()); });
        buttons.appendChild(cancel);
        buttons.appendChild(confirm);
        box.appendChild(buttons);
    }

    // A question with a confirm and a cancel button, for Delete, Overwrite and Copy.
    function confirmBox(box, text, confirmText, isDanger, onConfirm) {
        box.appendChild(el('p', '', text));
        var buttons = el('div', 'profile-action-buttons');
        var cancel = el('button', 'button secondary compact', 'Cancel');
        cancel.type = 'button';
        cancel.addEventListener('click', function () { profileAct.mode = ''; profileAct.copy = null; render(); });
        var confirm = el('button', 'button compact ' + (isDanger ? 'danger' : 'primary'), confirmText);
        confirm.type = 'button';
        confirm.id = box.id + '-confirm';
        confirm.addEventListener('click', onConfirm);
        buttons.appendChild(cancel);
        buttons.appendChild(confirm);
        box.appendChild(buttons);
    }

    // Draws New, Delete, the preset row and the copy question from the current state.
    function renderProfileActions() {
        var profile = shownProfile();
        var busy = !!profileAct.pending || edits.saving;
        var listReady = !!session.store.profiles && !isLoading('profiles') && !isBroken('profiles');
        byId('profile-new').disabled = !session.canSave || busy || !listReady;
        byId('profile-delete').disabled = !session.canSave || busy || !profile;
        var note = byId('profile-action-note');
        note.textContent = session.canSave ? profileAct.note : READ_ONLY_NOTE;
        note.className = 'field-note ' + profileAct.noteKind;

        var box = byId('profile-action-box');
        clear(box);
        box.hidden = profileAct.mode !== 'new' && profileAct.mode !== 'delete';
        if (profileAct.mode === 'new') {
            nameBox(box, 'New profile name', 128, 'Create', function (name) { startProfileAction('create', {label: name}); });
        } else if (profileAct.mode === 'delete' && profile) {
            confirmBox(box, 'Delete the profile "' + profile.label.value + '"? Move its NPCs to another profile first. This cannot be undone.',
                'Delete', true, function () { startProfileAction('delete'); });
        }

        var select = byId('profile-preset-select');
        var presets = profileAct.presets || [];
        var chosen = select.value;
        clear(select);
        if (!presets.length) {
            select.appendChild(el('option', '', profileAct.presetsStatus === 'loading' ? 'Loading presets...' : 'No presets'));
        }
        presets.forEach(function (preset) {
            var option = el('option', '', preset.name);
            option.value = String(preset.id);
            select.appendChild(option);
        });
        if (presets.some(function (preset) { return String(preset.id) === chosen; })) { select.value = chosen; }
        var hasPreset = presets.length > 0;
        var unsaved = profile && draftCount('profile:' + profile.id) > 0;
        select.disabled = !hasPreset || busy;
        // presetsUsable is false when the profile's settings read could not be named back to the server.
        var usable = !!profile && profile.presetsUsable === true;
        byId('profile-preset-apply').disabled = !session.canSave || busy || !usable || !hasPreset || unsaved;
        byId('profile-preset-overwrite').disabled = !session.canSave || busy || !usable || !hasPreset || unsaved;
        byId('profile-preset-save').disabled = !session.canSave || busy || !usable || unsaved;
        var status = byId('profile-preset-status');
        status.textContent = profileAct.presetNote || (unsaved ? 'Save or undo this profile\'s edits before using presets.'
            : profile && !usable ? 'Presets cannot be used with this profile here: a stored setting is malformed. ' + WEB_NOTE
            : '');
        status.className = 'profile-preset-status ' + profileAct.presetKind;
        var presetBox = byId('profile-preset-box');
        clear(presetBox);
        presetBox.hidden = !profile || ['presetSave', 'presetOverwrite', 'presetApply'].indexOf(profileAct.mode) < 0;
        var presetName = (presets.filter(function (preset) { return String(preset.id) === select.value; })[0] || {}).name;
        if (profile && profileAct.mode === 'presetSave') {
            nameBox(presetBox, 'New preset name', 60, 'Save preset', function (name) { startProfileAction('presetSave', {name: name}); });
        } else if (profile && profileAct.mode === 'presetApply' && presetName) {
            confirmBox(presetBox, 'Apply the preset "' + presetName + '" to "' + profile.label.value + '"? The preset\'s settings replace this profile\'s overrides.',
                'Apply', false, function () { startProfileAction('presetApply', {preset: Number(select.value)}); });
        } else if (profile && profileAct.mode === 'presetOverwrite' && presetName) {
            confirmBox(presetBox, 'Replace the preset "' + presetName + '" with the saved overrides of "' + profile.label.value + '"?', 'Overwrite', true,
                function () { startProfileAction('presetOverwrite', {preset: Number(select.value)}); });
        }

        var copyBox = byId('profile-copy-box');
        clear(copyBox);
        copyBox.hidden = !(profile && profileAct.mode === 'copy' && profileAct.copy);
        if (!copyBox.hidden) {
            var copy = profileAct.copy;
            var names = copy.names.join(', ') + (copy.count > copy.names.length ? ' and ' + (copy.count - copy.names.length) + ' more' : '');
            confirmBox(copyBox, (copy.present ? 'Copy the saved value of ' : 'Remove the override of ') + labelOf(copy.key) + ' '
                + (copy.present ? 'to ' : 'from ') + copy.count + (copy.count === 1 ? ' profile' : ' profiles') + (names ? ': ' + names : '') + '.',
                copy.present ? 'Copy To All' : 'Remove From All', false, function () { startProfileAction('copy', {key: copy.key}); });
        }
    }

    // Takes how a profile action ended. Only the action awaited counts.
    window.chimConfigProfileResult = function (json) {
        var result;
        try { result = JSON.parse(json); } catch (error) { return; }
        if (!result || !session.active || session.retired || result.opening !== session.opening || !profileAct.pending || result.write !== profileAct.pending
            || typeof result.outcome !== 'string') {
            return;
        }
        var op = profileAct.op;
        var data = result.data && typeof result.data === 'object' ? result.data : {};
        var message = typeof result.message === 'string' && result.message ? ' ' + result.message : '';
        profileAct.pending = '';
        if (result.outcome !== 'done') {
            var why = (result.outcome === 'conflict' ? 'It changed on the server meanwhile. Press Refresh and try again.'
                : OUTCOME_TEXT[result.outcome] || OUTCOME_TEXT.unknown) + message;
            if (op === 'presets') {
                profileAct.presetsStatus = 'error';
                profileAct.presetNote = 'The presets could not be listed.' + message;
                profileAct.presetKind = 'error';
            } else if (op.indexOf('preset') === 0) {
                profileAct.presetNote = 'Not done. ' + why;
                profileAct.presetKind = 'error';
            } else {
                profileAct.note = 'Not done. ' + why;
                profileAct.noteKind = 'error';
            }
            profileAct.mode = '';
            profileAct.copy = null;
            render();
            return;
        }
        profileAct.mode = '';
        if (op === 'presets') {
            var list = Array.isArray(data.presets) ? data.presets.filter(function (preset) {
                return preset && typeof preset.id === 'number' && typeof preset.name === 'string';
            }) : [];
            profileAct.presets = list;
            profileAct.presetsStatus = 'ready';
            profileAct.note = '';
        } else if (op === 'create') {
            profileAct.note = 'Profile created.';
            profileAct.noteKind = 'ok';
            if (typeof data.id === 'number') { selectedProfile = data.id; }
            requestRead('profiles');
        } else if (op === 'delete') {
            profileAct.note = 'Profile deleted.';
            profileAct.noteKind = 'ok';
            edits.discardDrafts('profile:' + selectedProfile);
            selectedProfile = 0;
            requestRead('profiles');
        } else if (op === 'copyPreview') {
            if (typeof data.count === 'number' && Array.isArray(data.names) && typeof data.key === 'string' && typeof data.present === 'boolean') {
                profileAct.copy = data;
                profileAct.mode = 'copy';
                profileAct.note = '';
            } else {
                profileAct.note = 'Not done. ' + OUTCOME_TEXT.unknown;
                profileAct.noteKind = 'error';
            }
        } else if (op === 'copy') {
            profileAct.copy = null;
            profileAct.note = 'Copied to ' + data.destinations + (data.destinations === 1 ? ' profile' : ' profiles') + ' (' + data.changed + ' changed).';
            profileAct.noteKind = 'ok';
            requestRead('profile', {id: selectedProfile});
        } else {
            profileAct.presetNote = op === 'presetApply' ? 'Preset applied: ' + data.updated + ' settings updated.'
                : op === 'presetSave' ? 'Preset saved.' : 'Preset overwritten.';
            profileAct.presetKind = 'ok';
            profileAct.presetsStatus = 'idle';
            if (op === 'presetApply') { requestRead('profile', {id: selectedProfile}); }
        }
        render();
        // The copy question appears at the top of the overrides; bring it into view with its button focused.
        if (op === 'copyPreview' && profileAct.mode === 'copy' && byId('profile-copy-box-confirm')) {
            byId('profile-copy-box').scrollIntoView({block: 'center'});
            byId('profile-copy-box-confirm').focus();
        }
        startPresets();
    };

    // Only profile overrides offer a preview of copying to all profiles.
    function appendCopyButton(box, scope, setting, name) {
        // An inherited setting copies the absence of an override. CSS reveals its button on hover or focus.
        var copy = el('button', 'override-copy', 'Copy To All');
        copy.type = 'button';
        copy.setAttribute('aria-label', 'Copy ' + name + ' To All Profiles');
        copy.setAttribute('data-copy', setting.key);
        copy.disabled = !session.canSave || edits.saving || !!profileAct.pending || draftCount(scope) > 0;
        copy.title = draftCount(scope) > 0 ? 'Save or undo this profile\'s edits first.' : '';
        copy.addEventListener('click', function () { startProfileAction('copyPreview', {key: setting.key}); });
        box.appendChild(copy);
    }

    // The profile editor: name, prompt, connector choices and setting overrides.
    function renderProfile() {
        var body = byId('profile-body');
        var empty = byId('profile-empty');
        var profile = session.store.profile && session.store.profile.id === selectedProfile ? session.store.profile : null;
        var busy = isLoading('profile') || isBroken('profile');
        body.hidden = !profile || busy;
        empty.hidden = !!profile && !busy;
        empty.textContent = isBroken('profile') ? 'This profile is unavailable.' : isLoading('profile') ? 'Loading profile...'
            : 'Select a profile to see its settings.';
        byId('profile-editor-name').textContent = profile ? (shown('profile:' + profile.id, 'c:label', profile.label.value) || 'Profile ' + profile.id) : 'Select A Profile';
        if (!profile || busy) {
            byId('profile-save').disabled = true;
            return;
        }
        var scope = 'profile:' + profile.id;
        var canEdit = editable(scope);
        var core = byId('profile-core');
        clear(core);
        core.appendChild(fieldRow(scope, 'c:label', {control: 'text', label: 'Name', maxLength: 128, maxBytes: 128, required: true,
            note: profile.label.editable ? '' : 'Too long to edit here. ' + WEB_NOTE}, profile.label.value, canEdit && profile.label.editable));
        var prompt = byId('profile-prompt');
        clear(prompt);
        prompt.appendChild(fieldRow(scope, 'c:prompt', {control: 'multiline', rows: 7, label: 'Prompt',
            note: profile.prompt.editable ? '' : 'Too long to edit here. ' + WEB_NOTE}, profile.prompt.value, canEdit && profile.prompt.editable));

        var connectors = byId('profile-connectors');
        clear(connectors);
        profile.connectors.forEach(function (connector) {
            // The connector's name labels its list, so the card needs no title of its own.
            var card = el('section', 'settings-section');
            var options = [{value: null, label: 'Use Global Settings'}].concat(connector.options.map(function (option) {
                return {value: option.id, label: option.label + (option.model ? ' (' + option.model + ')' : '')};
            }));
            card.appendChild(fieldRow(scope, 'c:' + connector.column, {control: 'select', label: connector.label, options: options}, connector.value, canEdit));
            connectors.appendChild(card);
        });
        if (!profile.connectors.length) { connectors.appendChild(el('p', 'field-note', 'No connectors set up. Add one on the web.')); }

        var overrides = byId('profile-override-sections');
        clear(overrides);
        profile.settings.forEach(function (setting) { overrides.appendChild(overrideRow(scope, setting, appendCopyButton)); });
        if (!session.canSave) { note(scope, READ_ONLY_NOTE, ''); }
    }

    // Wire the persistent controls once. The action boxes are rebuilt during rendering.
    function bindActions() {
        byId('profile-new').addEventListener('click', function () {
            profileAct.mode = profileAct.mode === 'new' ? '' : 'new';
            profileAct.draftName = '';
            profileAct.note = '';
            render();
            if (byId('profile-action-box-name')) { byId('profile-action-box-name').focus(); }
        });
        byId('profile-delete').addEventListener('click', function () {
            profileAct.mode = profileAct.mode === 'delete' ? '' : 'delete';
            profileAct.note = '';
            render();
        });
        byId('profile-preset-apply').addEventListener('click', function () {
            // Apply replaces overrides, so it asks first, like Overwrite and Delete.
            if (Number(byId('profile-preset-select').value)) { profileAct.mode = 'presetApply'; profileAct.presetNote = ''; render(); }
        });
        byId('profile-preset-save').addEventListener('click', function () {
            profileAct.mode = 'presetSave';
            profileAct.draftName = '';
            profileAct.presetNote = '';
            render();
            if (byId('profile-preset-box-name')) { byId('profile-preset-box-name').focus(); }
        });
        byId('profile-preset-overwrite').addEventListener('click', function () {
            profileAct.mode = 'presetOverwrite';
            profileAct.presetNote = '';
            render();
        });
        byId('profile-preset-select').addEventListener('change', function () { profileAct.mode = ''; render(); });
    }

    return {
        renderProfiles, bindActions, reset, afterRead, retryPresets,
        // The shell marks this record and submits its edits.
        get selectedId() { return selectedProfile; },
        // A pending profile action blocks a web handoff.
        get pending() { return !!profileAct.pending; }
    };
};
