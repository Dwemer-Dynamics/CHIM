// Keep drafts and their original values across reads, then save one change at a time.
window.ChimSettings.createEdits = function (session, sendCommand, render, reload, onNpcSaved) {
    'use strict';

    var {byId, el, same, findSetting, labelOf, humanize, CONNECTOR_LABELS, SETTING_LABELS,
        NUMBER_PATTERN, isNewer, nextNumber, OUTCOME_TEXT} = window.ChimSettings;

    // Save numbers continue across openings, even when all drafts are cleared.
    var write = '';

    // Unsaved edits, client-side problems, server refusals and "reload first" marks, by scope
    // ("globals", "profile:3", "npc:12") and then by field. bases holds, for each edit, the stored
    // value it was made over; moved marks an edit whose stored value changed in a later read.
    var drafts = {};
    var bases = {};
    var moved = {};
    var invalid = {};
    var failed = {};
    var blocked = {};
    // The wrappers of the fields drawn for each scope, to mark them without drawing again.
    var wrappers = {};
    // Saves of one Save press that still wait, the one in flight, and the tally for the note.
    var queue = [];
    var saving = null;
    var tally = null;

    // The labels the page drew for each edited field, by scope and field, so the unsaved-changes
    // question can name a field whose form is no longer on screen. Kept until the next opening.
    var captions = {};

    // A fresh opening forgets all edits and any outstanding batch.
    function reset() {
        drafts = {};
        bases = {};
        moved = {};
        invalid = {};
        failed = {};
        blocked = {};
        queue = [];
        saving = null;
        tally = null;
        captions = {};
    }

    // Continue from the plugin's last save, which survives a page reload.
    function syncWrite(receipt) {
        if (typeof receipt === 'string' && NUMBER_PATTERN.test(receipt) && isNewer(receipt, write)) { write = receipt; }
    }

    // A fenced read cannot unblock a save, even if the data looks current.
    function reviewRead(scope, fenced) {
        if (scope && fenced === true) {
            blocked[scope] = true;
        } else if (scope && session.view.status === 'ready') {
            // Only a read that ended well lifts a "reload first" mark; then every kept edit is
            // compared with what is stored now.
            if (blocked[scope]) {
                delete blocked[scope];
                delete failed[scope];
            }
            review(scope);
        }
    }

    // ---- Edits ---------------------------------------------------------------------------------

    // The fields kept for one scope in one of the maps above, created on first use.
    function bucket(map, scope) { return map[scope] || (map[scope] = {}); }

    // The value a field shows: its unsaved edit when there is one, else the stored value.
    function shown(scope, field, stored) {
        var edits = drafts[scope];
        return edits && Object.prototype.hasOwnProperty.call(edits, field) ? edits[field] : stored;
    }

    // Keeps or drops an edit: an edit equal to the stored value is no edit. result is what the
    // control read: {ok, value} or {ok: false, message}.
    function edit(scope, field, stored, result) {
        delete bucket(failed, scope)[field];
        if (!result.ok) {
            bucket(invalid, scope)[field] = result.message;
        } else {
            delete bucket(invalid, scope)[field];
            // A new edit, and an edit made again after its stored value changed, is made over the
            // value stored now. An edit that is only continued keeps the value it started from.
            var edits = bucket(drafts, scope);
            var isFresh = !Object.prototype.hasOwnProperty.call(edits, field) || !!bucket(moved, scope)[field];
            delete bucket(moved, scope)[field];
            if (same(result.value, stored)) {
                delete edits[field];
                delete bucket(bases, scope)[field];
            } else {
                edits[field] = result.value;
                if (isFresh) { bucket(bases, scope)[field] = storedOf(scope, field); }
            }
        }
        mark(scope);
    }

    // What the server holds for one field, as far as the last read of its record told: the value, and
    // for a setting also whether it is stored and its revision. undefined when the read did not show it.
    function storedOf(scope, field) {
        var parts = scope.split(':');
        if (scope === 'globals') {
            var setting = session.store.globals ? findSetting(session.store.globals.settings, field) : null;
            return setting ? {present: setting.present, value: setting.value} : undefined;
        }
        var record = session.store[parts[0]];
        if (!record || record.id !== Number(parts[1])) { return undefined; }
        if (field === 'fav') { return record.favorite; }
        if (field.indexOf('s:') === 0) {
            var override = findSetting(record.settings, field.slice(2));
            return override ? {present: override.present, value: override.present ? override.value : null, revision: override.revision} : undefined;
        }
        var column = field.slice(2);
        if (parts[0] === 'profile') {
            if (column === 'label' || column === 'prompt') { return record[column].value; }
            var connector = connectorOf(column);
            return connector ? connector.value : undefined;
        }
        if (column === 'profile_id') { return record.profileId; }
        if (column === 'lock_profile') { return record.locked; }
        if (column === 'voicefilter') { return record.voiceFilter.value; }
        return record.texts[column] ? record.texts[column].value : undefined;
    }

    // True for the edit that puts a connector choice back to the server's default.
    function isReset(value) { return !!value && typeof value === 'object' && value.reset === true; }

    // After a read: compares each kept edit of the scope with what is stored now. An edit whose
    // stored value is unchanged stays as it is. One that now equals the stored value is no edit any
    // more. Any other is kept on screen but cannot be saved until it is changed again, so a value
    // nobody looked at is never written over.
    function review(scope) {
        var edits = drafts[scope] || {};
        Object.keys(edits).forEach(function (field) {
            var now = storedOf(scope, field);
            var base = bucket(bases, scope)[field];
            // A reset of a value that is no longer stored has nothing left to do.
            if (scope === 'globals' && isReset(edits[field]) && now !== undefined && !now.present) {
                delete edits[field];
                delete bucket(bases, scope)[field];
                delete bucket(moved, scope)[field];
                return;
            }
            var plain = now && typeof now === 'object' ? (now.present ? now.value : null) : now;
            var wanted = edits[field] && typeof edits[field] === 'object' ? (edits[field].present ? edits[field].value : null) : edits[field];
            var isSetting = field.indexOf('s:') === 0;
            if (now !== undefined && (scope !== 'globals' || now.present) && same(wanted, plain)
                && (!isSetting || edits[field].present === now.present)) {
                delete edits[field];
                delete bucket(bases, scope)[field];
                delete bucket(moved, scope)[field];
            } else if (now === undefined) {
                bucket(moved, scope)[field] = 'This value can no longer be edited here. Your edit is kept but cannot be saved.';
            } else if (!same(now, base)) {
                var text = scope === 'globals' ? now.value : plain;
                bucket(moved, scope)[field] = 'The stored value changed' +
                    (text === null || text === undefined || text === '' ? '' : ' to "' + String(text).slice(0, 60) + '"') +
                    '. Your edit is kept but not saved: change this field again to save over the new value.';
            } else {
                delete bucket(moved, scope)[field];
            }
        });
    }

    // How many fields of a scope a map holds.
    function count(map, scope) { return map[scope] ? Object.keys(map[scope]).length : 0; }

    // True while any scope has an unsaved edit.
    function hasEdits() {
        return Object.keys(drafts).some(function (scope) { return count(drafts, scope) > 0; });
    }

    // Registers the wrapper of a field so mark() can show its state, and keeps its label for the
    // unsaved-changes question.
    function track(scope, field, wrapper) {
        bucket(wrappers, scope)[field] = wrapper;
        var caption = wrapper && wrapper.querySelector ? wrapper.querySelector('span') : null;
        if (caption && caption.textContent.trim() !== '') {
            bucket(captions, scope)[field] = caption.textContent.trim();
        }
        return wrapper;
    }

    // Shows which fields are edited or were refused, and whether Save can be pressed, for one scope.
    function mark(scope) {
        var fields = wrappers[scope] || {};
        Object.keys(fields).forEach(function (field) {
            var wrapper = fields[field];
            var problem = (invalid[scope] || {})[field] || (moved[scope] || {})[field] || (failed[scope] || {})[field] || '';
            wrapper.classList.toggle('is-dirty', !problem && Object.prototype.hasOwnProperty.call(drafts[scope] || {}, field));
            wrapper.classList.toggle('has-error', !!problem);
            var note = wrapper.querySelector('.field-problem');
            if (problem && !note) {
                note = el('small', 'field-note error field-problem');
                wrapper.appendChild(note);
            }
            if (note) {
                note.textContent = problem;
                note.hidden = !problem;
            }
        });
        var button = saveButton(scope);
        if (button) {
            button.disabled = !session.canSave || session.view.status !== 'ready' || !!saving || !!blocked[scope] ||
                count(drafts, scope) === 0 || count(invalid, scope) > 0 || count(moved, scope) > 0;
        }
    }

    // The Save button that belongs to a scope.
    function saveButton(scope) {
        return byId(scope === 'globals' ? 'globals-save' : scope.indexOf('profile:') === 0 ? 'profile-save' : 'save-button');
    }

    // The line beside a Save button: what the last save did, or why saving is not possible.
    function note(scope, text, kind) {
        var node = byId(scope === 'globals' ? 'globals-save-note' : scope.indexOf('profile:') === 0 ? 'profile-save-note' : 'save-status');
        node.textContent = text;
        node.className = (node.id === 'save-status' ? '' : 'save-note ') + (kind || '');
    }

    // Values of a scope can be edited while saving is possible and no save or reload is pending.
    function editable(scope) { return session.canSave && !blocked[scope] && !saving; }

    // Replace the field references on each redraw, keeping the captions of off-screen drafts.
    function beginRender() {
        wrappers = {};
    }

    // Refresh each Save button, including scopes whose fields are no longer on screen.
    function markScopes(scopes) {
        scopes.concat(Object.keys(wrappers)).forEach(mark);
    }

    // Removing a profile drops its pending edits.
    function discardDrafts(scope) {
        delete drafts[scope];
    }

    // Cards and profile actions need the number of unsaved fields for this record.
    function draftCount(scope) {
        return count(drafts, scope);
    }

    // ---- Saving --------------------------------------------------------------------------------

    // Turns the edits of one scope into single saves: one per setting, and one for all changed
    // columns of a record. Each lists the fields it covers, to mark them by the outcome. What the
    // server compares is the value each edit was made over, not whatever a later read brought.
    function changesOf(scope) {
        var edits = drafts[scope] || {};
        var base = bases[scope] || {};
        var parts = scope.split(':');
        var id = Number(parts[1]);
        var changes = [];
        var columns = {};
        var expected = {};
        var columnFields = [];
        Object.keys(edits).forEach(function (field) {
            var value = edits[field];
            if (scope === 'globals') {
                var before = {present: base[field].present, value: base[field].present ? base[field].value : null};
                changes.push({fields: [field], command: isReset(value) ? {kind: 'globalReset', key: field, expected: before}
                    : {kind: 'global', key: field, value: value, expected: before}});
            } else if (field === 'fav') {
                changes.push({fields: [field], command: {kind: 'npcFavorite', id: id, favorite: value, expected: base[field]}});
            } else if (field.indexOf('s:') === 0) {
                var key = field.slice(2);
                changes.push({fields: [field], command: {kind: parts[0] + 'Setting', id: id, key: key, present: value.present,
                    value: value.present ? value.value : null, expected: base[field].revision}});
            } else {
                var column = field.slice(2);
                columns[column] = value;
                columnFields.push(field);
                if (parts[0] === 'profile' && /^llm_/.test(column)) { expected[column] = base[field]; }
            }
        });
        if (columnFields.length) {
            changes.unshift({fields: columnFields, command: {kind: parts[0], id: id, columns: columns, expected: expected}});
        }
        return changes;
    }

    // The connector choice of the loaded profile for one column.
    function connectorOf(column) {
        return session.store.profile.connectors.filter(function (connector) { return connector.column === column; })[0];
    }

    // Save was pressed: nothing is sent for a scope with a typing problem or without edits.
    function startSave(scope) {
        if (saving || !session.canSave || blocked[scope] || session.view.status !== 'ready' || count(invalid, scope) > 0 || count(moved, scope) > 0) { return; }
        queue = changesOf(scope);
        if (!queue.length) { return; }
        failed[scope] = {};
        tally = {scope: scope, total: queue.length, saved: 0};
        note(scope, 'Saving...', '');
        sendNext();
    }

    // Sends the next waiting save; the page waits for its result before the one after.
    function sendNext() {
        var change = queue.shift();
        if (!change) {
            finishSave('');
            return;
        }
        var command = JSON.parse(JSON.stringify(change.command));
        command.action = 'save';
        // The read that showed this record: the plugin saves nothing for any other.
        command.request = session.request;
        command.write = nextNumber(write);
        write = command.write;
        saving = {write: command.write, change: change};
        render();
        // Count the same UTF-8 bytes as the native listener, including the opening and JSON escaping.
        command.opening = session.opening;
        if (encodeURIComponent(JSON.stringify(command)).replace(/%[0-9A-F]{2}/g, 'x').length > 64 * 1024) {
            takeResult('too_large');
        } else if (!sendCommand(command)) {
            takeResult('not_sent');
        }
    }

    // Only "saved" turns an edit into the stored value. Anything else keeps the edit on screen, says
    // why on its field, and stops the saves still waiting so nothing is sent blindly after a failure.
    function takeResult(outcome) {
        var scope = tally.scope;
        var change = saving.change;
        saving = null;
        if (outcome === 'saved') {
            change.fields.forEach(function (field) {
                applySaved(scope, field, drafts[scope][field]);
                delete drafts[scope][field];
                delete bucket(bases, scope)[field];
            });
            tally.saved++;
            if (scope.indexOf('npc:') === 0) { onNpcSaved(); }
            sendNext();
            return;
        }
        change.fields.forEach(function (field) { bucket(failed, scope)[field] = 'Not saved. ' + (OUTCOME_TEXT[outcome] || OUTCOME_TEXT.unknown); });
        if (outcome === 'unknown' || outcome === 'unreconciled' || outcome === 'conflict' || outcome === 'invalid') { blocked[scope] = true; }
        queue = [];
        finishSave(OUTCOME_TEXT[outcome] || OUTCOME_TEXT.unknown);
    }

    // Writes the tally beside the Save button. After a confirmed save the scope is read again, so the
    // page shows what the server holds and has the revisions the next save needs.
    function finishSave(problem) {
        var done = tally;
        tally = null;
        var text = problem ? 'Saved ' + done.saved + ' of ' + done.total + '. ' + problem + ' Your edits are kept.'
            : 'Saved ' + done.saved + (done.saved === 1 ? ' change.' : ' changes.');
        if (done.saved > 0 && !blocked[done.scope]) {
            reload();
        } else {
            render();
        }
        note(done.scope, text, problem ? 'error' : 'ok');
    }

    // Puts a confirmed value where the page keeps the stored ones, until the next read replaces it.
    function applySaved(scope, field, value) {
        if (scope === 'globals') {
            var setting = findSetting(session.store.globals.settings, field);
            // After a reset nothing is stored and the default is the value in use.
            setting.value = isReset(value) ? setting.default : value;
            setting.present = !isReset(value);
            return;
        }
        var record = session.store[scope.split(':')[0]];
        if (field === 'fav') {
            record.favorite = value;
        } else if (field.indexOf('s:') === 0) {
            var override = findSetting(record.settings, field.slice(2));
            override.present = value.present;
            override.value = value.value;
            // The revision of the new override is only known after the next read.
            override.revision = null;
        } else if (field === 'c:label' || field === 'c:prompt') {
            record[field.slice(2)].value = value;
        } else if (field === 'c:profile_id') {
            record.profileId = value;
        } else if (field === 'c:lock_profile') {
            record.locked = value;
        } else if (field === 'c:voicefilter') {
            record.voiceFilter.value = value;
        } else if (scope.indexOf('profile:') === 0) {
            connectorOf(field.slice(2)).value = value;
        } else {
            record.texts[field.slice(2)].value = value;
        }
    }

    // Takes the outcome of the save this page is waiting for; any other is ignored.
    window.chimConfigSaveResult = function (json) {
        var result;
        try { result = JSON.parse(json); } catch (error) { return; }
        if (!result || !session.active || session.retired || result.opening !== session.opening || !saving || result.write !== saving.write
            || typeof result.outcome !== 'string') {
            return;
        }
        takeResult(result.outcome);
    };

    // What the question calls the record a scope belongs to: its name when a read showed it.
    function scopeName(scope) {
        if (scope === 'globals') { return 'Global Settings'; }
        var parts = scope.split(':');
        var id = Number(parts[1]);
        if (parts[0] === 'profile') {
            if (session.store.profile && session.store.profile.id === id && session.store.profile.label.value) { return session.store.profile.label.value; }
            var listed = session.store.profiles ? session.store.profiles.profiles.filter(function (profile) { return profile.id === id; })[0] : null;
            return listed && listed.label ? listed.label : 'Profile ' + id;
        }
        if (session.store.npc && session.store.npc.id === id) { return session.store.npc.name; }
        var npc = session.store.npcs ? session.store.npcs.npcs.filter(function (candidate) { return candidate.id === id; })[0] : null;
        return npc ? npc.name : 'NPC ' + id;
    }

    // What the question calls one edited field: the label the page drew for it, else a name made
    // from its key.
    function fieldName(scope, field) {
        var drawn = (captions[scope] || {})[field];
        if (drawn) { return drawn; }
        if (scope === 'globals') { return CONNECTOR_LABELS[field] || SETTING_LABELS[field] || labelOf(field); }
        if (field === 'fav') { return 'Favourite'; }
        var key = field.indexOf('s:') === 0 ? field.slice(2) : field.replace(/^c:/, '');
        var text = (key.split('.').pop() || key).replace(/_/g, ' ');
        return humanize(text);
    }

    // Every unsaved edit, global settings first, as {scope, field} names in the order they were made.
    function unsavedFields() {
        var scopes = Object.keys(drafts).sort(function (left, right) {
            return (left === 'globals' ? 0 : 1) - (right === 'globals' ? 0 : 1);
        });
        var list = [];
        scopes.forEach(function (scope) {
            Object.keys(drafts[scope] || {}).forEach(function (field) {
                list.push({scope: scopeName(scope), field: fieldName(scope, field)});
            });
        });
        return list;
    }

    return {
        reset, syncWrite, reviewRead, shown, edit, editable, hasEdits, draftCount, discardDrafts, unsavedFields,
        beginRender, track, markScopes, note, startSave,
        // The in-flight command and its original fields stay private.
        get saving() { return !!saving; }
    };
};
