/*
 * CHIM Settings behaviour. The page never contacts the server: the plugin reads what is shown, field
 * by field, and is the only one that can save. Edits stay on the page until Save is pressed, and an
 * edit is only taken as saved when the plugin reports that the server stored it.
 *
 * Web -> native: window.chimConfigCommand(json), registered by the plugin, with
 *   {"action": "close", "opening"}
 *   {"action": "read", "opening", "request", "what": "globals" | "profiles" | "profile" | "npcs" | "npc",
 *    "id", "offset", "search", "profile"}       id for one profile or NPC; the last three for "npcs"
 *   {"action": "save", "opening", "write", "request", "kind", ...}   one change, with the read that
 *     showed the values it replaces; kind is
 *     "global"          {"key", "value", "expected": {"present", "value"}}
 *     "globalReset"     {"key", "expected": {"present", "value"}}   a stored connector choice back
 *                       to the server's default
 *     "profile"         {"id", "columns": {...}, "expected": {slot column: previous value}}
 *     "npc"             {"id", "columns": {...}}        only the changed columns, never metadata
 *     "profileSetting"  {"id", "key", "present", "value", "expected": revision}
 *     "npcSetting"      the same for an NPC
 *     "npcFavorite"     {"id", "favorite", "expected"}
 *   {"action": "mcm", "opening", "write", "op": "read" | "setKey" | "setFlag" | "setNumber" | "setText" |
 *    "factionStart" | "factionProgress", "setting", "value"}   the CHIM MCM tab: reads or changes one
 *     setting of CHIM's MCM page through the natives the MCM calls, or starts and follows Send All
 *     Factions. "write" counts every command of the tab in this opening.
 *   {"action": "historyInject", "opening", "read", "write", "text"}   adds an event to the history of the
 *     NPC the editor shows; that NPC also remembers it. "read" is the completed NPC read on screen.
 *   {"action": "relation", "opening", "request", "read", "what": "history" | "schedules", ...}
 *     the read-only side reads of the History and Schedules tabs. Each kind counts its own "request".
 *     "read" is the "request" of the completed NPC read the editor shows; the plugin ignores the
 *     command when that is no longer its current read.
 * Native -> web:
 *   window.chimConfigSetState(json) {"opening", "request", "write", "status", "what", "id", "tab", "canSave",
 *     "fenced", "data"}
 *     status is "loading", "ready", "error" or "closed"; data of "ready" is what the read named by
 *     "what" returned. canSave is false while the plugin cannot save. fenced is true while an earlier
 *     save of the record being read has an unknown outcome; only a read that ends well clears it.
 *     When the first state of a new opening is a read of one NPC ("what": "npc", the NPC editor key),
 *     the page opens that NPC's editor at once, and closing the editor closes the window. Its "tab" names
 *     the editor tab to show first (the CHIM menu's NPC wheel); an unknown or empty one shows Roleplay.
 *   window.chimConfigSaveResult(json) {"opening", "write", "outcome"}
 *     outcome is "saved", "conflict", "refused", "not_sent", "unknown", "unreconciled", "unavailable",
 *     "busy" or "invalid".
 *   window.chimConfigSetRelation(json) {"opening", "request", "what", "status", "data"}
 *     what is "history" or "schedules"; status is "ready", "missing", "malformed" or "error".
 *     what "historyInject" answers an added event: "request" is its "write" and status is "saved",
 *     "refused", "not_sent", "unknown", "busy" or "invalid".
 *   window.chimConfigMcmResult(json) {"opening", "write", "op", "setting", "outcome", "code", "values"}
 *     the answer of every "mcm" command. outcome is "done", "not_sent" or "invalid"; code is what the
 *     native returned to the change, as the MCM gets it. values holds "keys", "flags", "numbers" and
 *     "texts" by chim.ini name, each {"value", "default"}, "controls" (keyboard codes the game's own
 *     controls use, with their names), "status" {"version", "connected", "prisma",
 *     "betterFacialAnimations", "dcmf"}, "faction" ([running, total, sent, stored, refused, succeeded]) and
 *     "factionMessage".
 * A state of an earlier opening or read, and a result of another save, are ignored.
 *
 * A global setting with the control "connector" is a choice among "options" [{"value", "label"}],
 * the connectors the server lists for it; "allowsNone" adds 0 for none. The setting with the control
 * "favorites" holds the comma-separated keys of the starred settings the Common tab shows.
 *
 * What a save is checked against: a global setting, an override, the favorite switch and a profile's
 * chat model slots carry the value the edit was made over, and the server refuses the save when that
 * value changed. The other columns of a profile or NPC have no such check on the server: the last
 * save wins. The page only notices a change it sees in a later read.
 */
(function () {
    'use strict';

    // Checked by the plugin before it opens the window: a page of another version is never focused.
    window.chimConfigVersion = 15;

    // A receipt as the plugin writes it: a whole number above 0 as text, never longer than 20 digits.
    var NUMBER_PATTERN = /^[1-9][0-9]{0,19}$/;
    var PAGES = ['globals', 'profiles', 'npcs', 'mcm'];
    var MAX_TEXT_BYTES = 8000;
    var WEB_NOTE = 'Edit it in the CHIM web settings.';
    var READ_ONLY_NOTE = 'Read-only: this plugin version cannot save settings.';
    // The edit of a connector choice that removes the stored value, so the server's default applies.
    var RESET = {reset: true};
    // What the two connector choices are called; the full key stays in the tooltip.
    var CONNECTOR_LABELS = {'tts.npc_connector_id': 'NPC Voice', 'vision.connector_id': 'NPC Vision',
        'llm.dialogue_fallback_connector_id': 'Dialogue Fallback', 'bgl.llm_connector_id': 'Background Life Model',
        'stt.connector_id': 'Speech-To-Text Connector', 'player.tts_connector_id': 'Player Text-To-Speech Connector'};
    // Names of global settings whose key alone reads badly, such as the one switch of automatic item descriptions.
    var SETTING_LABELS = {'vision.items.enabled': 'Item Descriptions', 'background_life.runs.interval_minutes': 'Run Every (Minutes)',
        'context.history.ambient': 'Include Ambient Dialogue'};
    // Hints shown in empty text boxes whose empty value has a meaning.
    var SETTING_PLACEHOLDERS = {'stt.open_mic.device': 'Default microphone'};
    // What is said for each way a save can end without being stored for certain.
    var OUTCOME_TEXT = {
        conflict: 'It changed on the server meanwhile. Press Refresh, check the value and save again.',
        refused: 'The server refused this value.',
        not_sent: 'The request was not sent. Press Save to try again.',
        too_large: 'This batch is too large. Shorten or undo some edits, then save again.',
        unknown: 'Not sure the save worked. Press Refresh to check.',
        unreconciled: 'An earlier save was not confirmed. Press Refresh to see the stored value first.',
        unavailable: 'This plugin version cannot save settings.',
        busy: 'Another save was still running. Press Save to try again.',
        invalid: 'The plugin did not accept this change. Press Refresh and try again.'
    };

    // Receipts of the plugin; '' before the first opening.
    var opening = '';
    var request = '';
    var write = '';
    var active = false;
    var retired = false;
    var canSave = false;
    // The last state of the newest read, and the last "ready" data of each kind of read.
    var view = {status: 'loading', what: 'globals', id: 0};
    var store = {};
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
    var page = 'globals';
    var globalGroup = '';
    var selectedProfile = 0;
    var editorNpc = 0;
    // True when this opening came from [Npcs] EditKey: the plugin opened the editor of one NPC, and
    // closing that editor closes the whole window.
    var direct = false;
    var editorTab = 'roleplay';
    var editorSaved = false;
    var npcQuery = {offset: 0, search: '', profile: 0};
    var searchTimer = 0;
    // The labels the page drew for each edited field, by scope and field, so the unsaved-changes
    // question can name a field whose form is no longer on screen. Kept until the next opening.
    var captions = {};
    // The control that had the keyboard before the unsaved-changes question opened.
    var focusBeforeUnsaved = null;
    // How many changed fields the question lists before Show more.
    var UNSAVED_FIRST = 3;
    // The number of the newest side read of each kind in this opening; an answer with any other
    // number is ignored.
    var sideReceipts = {history: '', schedules: ''};
    // The Schedules tab of the NPC editor: the NPC's schedules as last read.
    var schedulesTab = {status: 'idle', data: null};
    // The number of the last history event sent; it is not reset with an opening, because the
    // plugin forgets it only on a close or page reload, after which this page starts again too.
    var injectWrite = '';
    // Profile actions: the number of the last one sent and of the one awaited, what box is open
    // ("new", "delete", "presetSave", "presetOverwrite", "copy"), the reviewed copy, the presets as
    // last listed, and the line that says how the last action ended.
    var profileWrite = '';
    // Visit, Teleport and Return: the number of the last one sent, the one awaited and its outcome.
    var moveWrite = '';
    // What the unsaved-changes question leads to when its discard button is pressed: '' to close the
    // window, or 'visit' to go on with a Visit.
    var unsavedThen = '';
    var npcMove = {pending: '', note: '', kind: ''};
    // What is said for each way a move can end.
    var MOVE_TEXT = {
        absent: 'This NPC is not in the world right now.',
        blocked: 'This NPC cannot be moved right now.',
        no_return: 'Nothing to send back. This NPC was not brought here.',
        full: 'Too many NPCs are away from home. Send some of them back first.',
        busy: 'A save is still running. Try again in a moment.'
    };
    var profileAct = newProfileAct();
    // The History tab of the NPC editor: one page of events and the type shown. The filter only hides
    // events of the page already read; the server is asked for every type.
    var historyTab = newHistory();
    // The CHIM MCM tab: see newMcm().
    var mcm = newMcm();
    // What each history event type is called.
    var HISTORY_LABELS = {dialogue: 'Dialogue', ambient_dialogue: 'Ambient Dialogue', menu_dialogue: 'Menu Dialogue', location: 'Location',
        'npc.action': 'NPC Action', 'player.action': 'Player Action', 'book.read': 'Book Read', 'time.skip': 'Time Skip',
        'editor.event': 'Editor Note', other: 'Other'};

    // Finds one element of the page by its ID.
    function byId(id) { return document.getElementById(id); }

    // Creates an element with a class and plain text; data is never written as markup.
    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    // Empties an element before it is drawn again.
    function clear(node) { while (node.firstChild) { node.removeChild(node.firstChild); } }

    // True when left is a later receipt than right; compared as text so large numbers stay exact.
    function isNewer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // The receipt after argNumber, as text; '1' after ''.
    function nextNumber(argNumber) {
        var digits = argNumber.split('');
        var index = digits.length - 1;
        while (index >= 0 && digits[index] === '9') { digits[index--] = '0'; }
        if (index < 0) { digits.unshift('1'); } else { digits[index] = String(Number(digits[index]) + 1); }
        return digits.join('');
    }

    // True when two plain values are equal, compared as JSON.
    function same(left, right) { return JSON.stringify(left) === JSON.stringify(right); }

    // Bytes of a text in UTF-8, the unit of the plugin's length limit.
    function byteLength(text) {
        var bytes = 0;
        for (var index = 0; index < text.length; index++) {
            var code = text.charCodeAt(index);
            bytes += code < 0x80 ? 1 : code < 0x800 ? 2 : (code >= 0xD800 && code <= 0xDFFF) ? 2 : 3;
        }
        return bytes;
    }

    // "context.max_events" -> "Max Events"; the full key stays in the tooltip.
    function labelOf(key) {
        if (key === 'bgl.encounter.participate') return 'Combat Participation';
        if (key === 'bgl.encounter.initiate') return 'Initiate Combat';
        if (key === 'bgl.encounter.lethal') return 'Lethal Outcomes';
        if (key === 'bgl.encounter.loot') return 'Loot Encounters';
        if (key === 'memory.middle_term.enabled') return 'Recollections';
        if (key === 'memory.middle_term.llm_connector_id') return 'Recollections Model';
        if (key === 'memory.middle_term.min_memories') return 'New Memories Per Recollections Update';
        if (key === 'memory.middle_term.keep') return 'Recollections Versions Kept Per NPC';
        var text = key.split('.').slice(1).join(' ').replace(/_/g, ' ') || key;
        return humanize(text);
    }

    // Product names written as their makers write them.
    var BRAND_NAMES = {elevenlabs: 'ElevenLabs', openai: 'OpenAI', openrouter: 'OpenRouter', xtts: 'XTTS', pockettts: 'PocketTTS'};

    // A group or card id as a title: "background_life" -> "Background Life", "tts" -> "TTS".
    function humanize(id) {
        var words = String(id).replace(/[_.]+/g, ' ').trim().split(/\s+/);
        return words.map(function (word) {
            var lower = word.toLowerCase();
            if (lower === 'bgl') { return 'Background Life'; }
            if (lower === 'npcs') { return 'NPCs'; }
            if (BRAND_NAMES.hasOwnProperty(lower)) { return BRAND_NAMES[lower]; }
            if (/^(tts|stt|fts|llm|npc|hud|ui|api|ai|mcm|id|url)$/.test(lower)) { return lower.toUpperCase(); }
            return word.charAt(0).toUpperCase() + word.slice(1);
        }).join(' ');
    }

    // Sends one command of this opening to the plugin. Outside the game the function is missing.
    function sendCommand(command) {
        if (!active || retired || typeof window.chimConfigCommand !== 'function') { return false; }
        command.opening = opening;
        try {
            window.chimConfigCommand(JSON.stringify(command));
            return true;
        } catch (error) {
            return false;
        }
    }

    // Asks the plugin for one read. The page shows "loading" at once, so the values of the previous
    // read leave the screen and its late answer is ignored.
    function requestRead(what, extra) {
        // The answer of a save belongs to the record on screen, so that record stays until it came.
        if (saving) { return; }
        // The plugin forgets the side tabs with every read of an NPC, and so does the page.
        if (what === 'npc') { resetSideTabs(); }
        var command = extra || {};
        command.action = 'read';
        command.what = what;
        command.request = nextNumber(request);
        request = command.request;
        view = {status: sendCommand(command) ? 'loading' : 'error', what: what, id: command.id || 0};
        render();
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
            var setting = store.globals ? findSetting(store.globals.settings, field) : null;
            return setting ? {present: setting.present, value: setting.value} : undefined;
        }
        var record = store[parts[0]];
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
            button.disabled = !canSave || view.status !== 'ready' || !!saving || !!blocked[scope] ||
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

    // Values of a scope can be edited while saving is possible and no save or reload is pending.
    function editable(scope) { return canSave && !blocked[scope] && !saving; }

    // An override of a profile or NPC: a switch that says whether it overrides, and the value. With
    // the switch off the value in use is shown and the stored override is removed on Save.
    function overrideRow(scope, setting) {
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
        if (scope.indexOf('profile:') === 0 && typeof setting.revision === 'string') {
            // Copies the stored override (or its absence) of this profile to every other profile.
            // Compact; config_manager.css shows it on a row whose override is off only on hover or focus.
            var copy = el('button', 'override-copy', 'Copy To All');
            copy.type = 'button';
            copy.setAttribute('aria-label', 'Copy ' + name + ' To All Profiles');
            copy.setAttribute('data-copy', setting.key);
            copy.disabled = !canSave || !!saving || !!profileAct.pending || count(drafts, scope) > 0;
            copy.title = count(drafts, scope) > 0 ? 'Save or undo this profile\'s edits first.' : '';
            copy.addEventListener('click', function () { startProfileAction('copyPreview', {key: setting.key}); });
            box.appendChild(copy);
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

    // The setting of a list with the given key.
    function findSetting(settings, key) {
        return settings.filter(function (setting) { return setting.key === key; })[0];
    }

    // The connector choice of the loaded profile for one column.
    function connectorOf(column) {
        return store.profile.connectors.filter(function (connector) { return connector.column === column; })[0];
    }

    // Save was pressed: nothing is sent for a scope with a typing problem or without edits.
    function startSave(scope) {
        if (saving || !canSave || blocked[scope] || view.status !== 'ready' || count(invalid, scope) > 0 || count(moved, scope) > 0) { return; }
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
        command.request = request;
        command.write = nextNumber(write);
        write = command.write;
        saving = {write: command.write, change: change};
        render();
        // Count the same UTF-8 bytes as the native listener, including the opening and JSON escaping.
        command.opening = opening;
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
            if (scope.indexOf('npc:') === 0) { editorSaved = true; }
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
            var setting = findSetting(store.globals.settings, field);
            // After a reset nothing is stored and the default is the value in use.
            setting.value = isReset(value) ? setting.default : value;
            setting.present = !isReset(value);
            return;
        }
        var record = store[scope.split(':')[0]];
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

    // ---- Drawing -------------------------------------------------------------------------------

    // Whether the newest read is of the given kind and still running, or failed.
    function isLoading(what) { return view.status === 'loading' && view.what === what; }
    function isBroken(what) { return view.status === 'error' && view.what === what; }

    // Dynamic settings are rebuilt on a read. Keep help on the shell and clear stale anchors.
    var settingsTip = new window.ChimHelpTip(byId('settings-shell'), true);
    var editorTip = new window.ChimHelpTip(byId('editor-modal'), true);
    [settingsTip, editorTip].forEach(function (tip) {
        ['mouseover', 'focusin'].forEach(function (eventName) {
            tip.root.addEventListener(eventName, function (event) {
                var field = event.target.closest('[data-help]');
                if (field) { tip.show(field, field.dataset.help); } else { tip.hide(); }
            });
        });
        ['mouseleave', 'focusout'].forEach(function (eventName) {
            tip.root.addEventListener(eventName, function () { tip.hide(); });
        });
    });

    // Draws every part again from the last state and the kept edits, and keeps the keyboard where it
    // was when the same control still exists.
    function render() {
        settingsTip.hide();
        editorTip.hide();
        var focused = document.activeElement;
        var focusKey = focused && focused.getAttribute ? (focused.getAttribute('data-fid') || focused.id) : '';
        wrappers = {};
        try {
            renderShell();
            if (page === 'globals') { renderGlobals(); }
            if (page === 'profiles') { renderProfiles(); }
            if (page === 'npcs') { renderNpcs(); }
            if (page === 'mcm') { renderMcm(); }
            renderEditor();
            var shownPage = byId(page + '-page');
            shownPage.classList.toggle('page-scrolls', shownPage.scrollHeight > shownPage.clientHeight + 1);
        } catch (error) {
            // Data the page cannot draw is treated as a failed read, never shown half drawn.
            view.status = 'error';
            renderShell();
        }
        ['globals', 'profile:' + selectedProfile, 'npc:' + editorNpc].concat(Object.keys(wrappers)).forEach(mark);
        // A save result or a read can change what the unsaved-changes question lists.
        if (isUnsavedOpen()) { fillUnsaved(); }
        if (focusKey && (!document.activeElement || document.activeElement === document.body)) {
            var again = document.querySelector('[data-fid="' + focusKey.replace(/["\\]/g, '\\$&') + '"]') || byId(focusKey);
            if (again && !again.disabled) { again.focus(); }
        }
    }

    // The tabs, the status line and which page is visible.
    function renderShell() {
        PAGES.forEach(function (name) {
            var tab = byId('tab-' + name);
            var isActive = name === page;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
            tab.tabIndex = isActive ? 0 : -1;
            byId(name + '-page').hidden = !isActive;
            byId(name + '-page').classList.toggle('active', isActive);
        });
        var line = byId('status-line');
        byId('reload-button').disabled = !!saving || (page === 'mcm' ? mcm.status === 'loading' : view.status === 'loading');
        if (page === 'mcm') {
            line.parentNode.classList.toggle('error', mcm.status === 'error');
            line.textContent = mcm.status === 'loading' ? 'Loading the CHIM MCM settings...'
                : mcm.status === 'error' ? 'The CHIM MCM settings could not be read. Press Refresh to try again.'
                : '';
            line.parentNode.hidden = line.textContent === '';
            if (active) { window.chimAnnounce('settings', opening + ':mcm:' + mcm.status, line.textContent, mcm.status === 'error'); }
            byId('editor-reload').disabled = !!saving || view.status === 'loading';
            byId('save-notice').hidden = canSave;
            return;
        }
        var names = {globals: 'global settings', profiles: 'profiles', profile: 'profile', npcs: 'NPCs', npc: 'NPC'};
        line.parentNode.classList.toggle('error', view.status === 'error');
        line.textContent = view.status === 'loading' ? 'Loading ' + names[view.what] + '...'
            : view.status === 'error' ? 'The CHIM server could not be read. Press Refresh to try again.'
            : saving ? 'Saving...'
            : canSave ? '' : 'Read-only.';
        // An empty status row would leave a blank strip between the tabs and the page.
        line.parentNode.hidden = line.textContent === '';
        if (active) { window.chimAnnounce('settings', opening + ':' + line.textContent, line.textContent, view.status === 'error'); }
        byId('editor-reload').disabled = !!saving || view.status === 'loading';
        byId('save-notice').hidden = canSave;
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
        var data = store.globals;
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
        if (!canSave) { note('globals', READ_ONLY_NOTE, ''); }
    }

    // Profiles: the list; the editor beside it is drawn by renderProfile().
    function renderProfiles() {
        var list = byId('profile-list');
        clear(list);
        var data = store.profiles;
        if (!data || isLoading('profiles') || isBroken('profiles')) {
            list.appendChild(el('p', 'loading-row', isBroken('profiles') ? 'Profiles are unavailable.' : 'Loading profiles...'));
        } else {
            data.profiles.forEach(function (profile) {
                var card = el('button', 'profile-card' + (profile.id === selectedProfile ? ' active' : ''));
                card.type = 'button';
                card.id = 'profile-card-' + profile.id;
                card.setAttribute('aria-pressed', profile.id === selectedProfile ? 'true' : 'false');
                card.disabled = !!saving;
                var title = el('span', 'profile-card-title');
                title.appendChild(el('strong', '', profile.label));
                card.appendChild(title);
                if (count(drafts, 'profile:' + profile.id)) { card.appendChild(el('small', '', 'Unsaved')); }
                card.addEventListener('click', function () {
                    if (saving) { return; }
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
        return store.profile && store.profile.id === selectedProfile && view.status === 'ready' && view.what === 'profile' ? store.profile : null;
    }

    // Sends one profile action with the next number; the answer comes to chimConfigProfileResult.
    function startProfileAction(op, extra) {
        if (profileAct.pending || saving || !canSave) { return; }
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
        if (page === 'profiles' && shownProfile() && canSave && profileAct.presetsStatus === 'idle' && !profileAct.pending && !saving) {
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
        var busy = !!profileAct.pending || !!saving;
        var listReady = !!store.profiles && !isLoading('profiles') && !isBroken('profiles');
        byId('profile-new').disabled = !canSave || busy || !listReady;
        byId('profile-delete').disabled = !canSave || busy || !profile;
        var note = byId('profile-action-note');
        note.textContent = canSave ? profileAct.note : READ_ONLY_NOTE;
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
        var unsaved = profile && count(drafts, 'profile:' + profile.id) > 0;
        select.disabled = !hasPreset || busy;
        // presetsUsable is false when the profile's settings read could not be named back to the server.
        var usable = !!profile && profile.presetsUsable === true;
        byId('profile-preset-apply').disabled = !canSave || busy || !usable || !hasPreset || unsaved;
        byId('profile-preset-overwrite').disabled = !canSave || busy || !usable || !hasPreset || unsaved;
        byId('profile-preset-save').disabled = !canSave || busy || !usable || unsaved;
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
        if (!result || !active || retired || result.opening !== opening || !profileAct.pending || result.write !== profileAct.pending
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
            delete drafts['profile:' + selectedProfile];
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

    // The profile editor: name, prompt, connector choices and setting overrides.
    function renderProfile() {
        var body = byId('profile-body');
        var empty = byId('profile-empty');
        var profile = store.profile && store.profile.id === selectedProfile ? store.profile : null;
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
        profile.settings.forEach(function (setting) { overrides.appendChild(overrideRow(scope, setting)); });
        if (!canSave) { note(scope, READ_ONLY_NOTE, ''); }
    }

    // CHIM NPCs: the filter choices, the count, the page of cards and the paging buttons.
    function renderNpcs() {
        var grid = byId('npc-grid');
        var data = store.npcs;
        clear(grid);
        var filter = byId('profile-filter');
        if (data) {
            var chosen = String(npcQuery.profile || '');
            clear(filter);
            filter.appendChild(el('option', '', 'All Profiles')).value = '';
            data.profiles.forEach(function (profile) { filter.appendChild(el('option', '', profile.label)).value = String(profile.id); });
            filter.value = chosen;
        }
        var loading = isLoading('npcs');
        var broken = isBroken('npcs');
        byId('status-text').textContent = broken ? 'NPCs are unavailable.' : loading || !data ? 'Loading NPCs...' : '';
        byId('status-text').parentNode.hidden = byId('status-text').textContent === '';
        byId('result-count').textContent = data && !loading && !broken ? data.total + (data.total === 1 ? ' NPC' : ' NPCs') : '';
        var pages = data ? Math.max(1, Math.ceil(data.total / data.pageSize)) : 1;
        var current = data ? Math.floor(data.offset / data.pageSize) + 1 : 1;
        byId('page-label').textContent = 'Page ' + current + ' of ' + pages;
        byId('previous-page').disabled = !data || loading || !!saving || current <= 1;
        byId('next-page').disabled = !data || loading || !!saving || current >= pages;
        filter.disabled = !!saving;
        byId('search-input').disabled = !!saving;
        byId('refresh-button').disabled = !!saving;
        if (!data || loading || broken) { return; }
        if (!data.npcs.length) {
            grid.appendChild(el('div', 'empty-state', 'No NPCs match.'));
            return;
        }
        data.npcs.forEach(function (npc) {
            var card = el('button', 'npc-card');
            card.type = 'button';
            card.id = 'npc-card-' + npc.id;
            card.disabled = !!saving;
            var cardPortrait = card.appendChild(el('span', 'npc-card-portrait'));
            cardPortrait.setAttribute('aria-hidden', 'true');
            showPortrait(cardPortrait, npc);
            var copy = el('span', 'npc-card-copy');
            copy.appendChild(el('span', 'npc-card-name', npc.name || 'NPC ' + npc.id)).style.display = 'block';
            copy.appendChild(el('span', 'npc-card-meta', npc.occupation || 'NPC ' + npc.id)).style.display = 'block';
            copy.appendChild(el('span', 'npc-card-profile', profileLabel(npc.profileId))).style.display = 'block';
            var flags = el('span', 'npc-card-flags');
            if (npc.favorite) { flags.appendChild(el('span', 'pill good', 'Favourite')); }
            if (npc.locked) { flags.appendChild(el('span', 'pill', 'Locked')); }
            if (count(drafts, 'npc:' + npc.id)) { flags.appendChild(el('span', 'pill nearby', 'Unsaved')); }
            copy.appendChild(flags);
            card.appendChild(copy);
            card.addEventListener('click', function () { openEditor(npc.id); });
            grid.appendChild(card);
        });
    }

    // The name of a profile for an NPC card; an NPC without one uses Global Settings.
    function profileLabel(id) {
        if (id === null) { return 'Global Settings'; }
        // The NPC list's profiles, else the NPC read's own (the editor key opens without the list).
        var source = store.npcs || store.npc;
        var match = source ? source.profiles.filter(function (profile) { return profile.id === id; })[0] : null;
        return match ? match.label : 'Profile ' + id;
    }

    // The NPC editor: its tabs, and the values of the NPC it was opened for.
    function renderEditor() {
        var backdrop = byId('editor-backdrop');
        backdrop.classList.toggle('hidden', !editorNpc);
        byId('settings-shell').classList.toggle('direct-editor', direct && !!editorNpc);
        byId('settings-shell').setAttribute('aria-hidden', editorNpc ? 'true' : 'false');
        if (!editorNpc) { return; }
        var npc = store.npc && store.npc.id === editorNpc ? store.npc : null;
        var busy = isLoading('npc') || isBroken('npc') || !npc;
        var scope = 'npc:' + editorNpc;
        Array.prototype.forEach.call(document.querySelectorAll('.editor-tab'), function (tab) {
            var isActive = tab.getAttribute('data-tab') === editorTab;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
            tab.tabIndex = isActive ? 0 : -1;
        });
        Array.prototype.forEach.call(document.querySelectorAll('.tab-panel'), function (panel) {
            var isActive = !busy && panel.getAttribute('data-panel') === editorTab;
            panel.classList.toggle('active', isActive);
            panel.hidden = !isActive;
        });
        var loading = byId('editor-loading');
        loading.hidden = !busy;
        loading.textContent = isBroken('npc') ? 'This NPC is unavailable. Press Refresh to try again.' : 'Loading NPC...';
        byId('editor-title').textContent = npc ? npc.name || 'NPC ' + npc.id : 'NPC Profile';
        byId('editor-subtitle').textContent = npc ? [npc.shown.race, profileLabel(npc.profileId)].filter(Boolean).join(' · ') : '';
        showPortrait(byId('editor-portrait'), npc);
        // Actions, Schedules and History save through their own buttons, so their footer has no Save.
        byId('save-button').hidden = editorTab === 'actions' || editorTab === 'schedules' || editorTab === 'history';
        if (busy) {
            byId('save-button').disabled = true;
            return;
        }
        var canEdit = editable(scope);
        byId('npc-name').value = npc.name;
        byId('npc-base').value = npc.shown.base;
        // From the game; an older plugin sends none of the three.
        byId('npc-gender').value = typeof npc.shown.gender === 'string' ? npc.shown.gender : '';
        byId('npc-race').value = typeof npc.shown.race === 'string' ? npc.shown.race : '';
        byId('npc-ref').value = typeof npc.shown.refId === 'string' ? npc.shown.refId : '';
        byId('npc-goals').value = npc.shown.goals;

        // The voice filter is a choice among the filters the server lists; a stored filter outside
        // that list is shown as it is and can only be replaced by a listed one.
        var filterField = byId('npc-voicefilter-field');
        var filter = fieldRow(scope, 'c:voicefilter', {control: 'select', label: 'Voice Filter', options: npc.voiceFilter.options,
            className: 'form-field', note: npc.voiceFilter.editable ? '' : 'Not editable here. ' + WEB_NOTE},
            npc.voiceFilter.value, canEdit && npc.voiceFilter.editable);
        filter.id = 'npc-voicefilter-field';
        filterField.parentNode.replaceChild(filter, filterField);

        var profileField = byId('npc-profile-field');
        var options = [{value: null, label: 'Global Settings'}].concat(npc.profiles.map(function (profile) {
            return {value: profile.id, label: profile.label};
        }));
        var replacement = fieldRow(scope, 'c:profile_id', {control: 'select', label: 'Profile', options: options, className: 'form-field'},
            npc.profileId, canEdit && npc.profileEditable);
        replacement.id = 'npc-profile-field';
        profileField.parentNode.replaceChild(replacement, profileField);

        [['npc-favorite', 'fav', npc.favorite, npc.favoriteEditable], ['npc-locked', 'c:lock_profile', npc.locked, npc.lockedEditable]].forEach(function (flag) {
            var box = byId(flag[0]);
            box.checked = shown(scope, flag[1], flag[2]);
            box.disabled = !canEdit || !flag[3];
            box.setAttribute('data-fid', scope + '|' + flag[1]);
            box.onchange = function () { edit(scope, flag[1], flag[2], {ok: true, value: box.checked}); };
            track(scope, flag[1], byId(flag[0] + '-field'));
        });

        var toggles = byId('feature-toggles');
        var others = byId('npc-settings');
        clear(toggles);
        clear(others);
        npc.settings.forEach(function (setting) {
            if (setting.control === 'bool') { toggles.appendChild(featureCard(scope, setting)); } else { others.appendChild(overrideRow(scope, setting)); }
        });
        if (!npc.settings.length) { toggles.appendChild(el('p', 'field-note', 'No settings can be overridden for an NPC.')); }

        Array.prototype.forEach.call(document.querySelectorAll('[data-text]'), function (holder) {
            var column = holder.getAttribute('data-text');
            var text = npc.texts[column];
            // data-line marks a one-line value with its longest length in bytes.
            var line = Number(holder.getAttribute('data-line')) || 0;
            clear(holder);
            holder.appendChild(fieldRow(scope, 'c:' + column, {control: line ? 'text' : 'multiline', rows: Number(holder.getAttribute('data-rows')),
                maxBytes: line || undefined, label: holder.getAttribute('data-label'), className: 'form-field',
                note: text.editable ? '' : 'Too long or not text: not editable here. ' + WEB_NOTE}, text.value, canEdit && text.editable));
        });
        if (!canSave) { note(scope, READ_ONLY_NOTE, ''); }
        renderHistory();
        renderMoves(npc);
        renderSchedules();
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
        command.read = request;
        command.request = nextNumber(sideReceipts[what]);
        sideReceipts[what] = command.request;
        return sendCommand(command);
    }

    // The first time a side tab is shown for an NPC, its first read starts: the newest events for
    // History, the schedules for Schedules.
    function startSideTab() {
        var isLoaded = editorNpc && store.npc && store.npc.id === editorNpc && view.status === 'ready' && view.what === 'npc';
        if (isLoaded && editorTab === 'history' && historyTab.status === 'idle') { readHistory(); }
        if (isLoaded && editorTab === 'schedules' && schedulesTab.status === 'idle') { readSchedules(); }
    }

    // ---- Visit, Teleport and Return -------------------------------------------------------------

    // Sends one move of the NPC the editor shows.
    function startMove(op) {
        if (npcMove.pending || saving || !editorNpc || !store.npc || store.npc.id !== editorNpc) { return; }
        // Visit closes the window, so unsaved edits are asked about first, as when closing.
        if (op === 'visit' && hasEdits()) {
            unsavedThen = 'visit';
            openUnsaved();
            return;
        }
        sendMove(op);
    }

    // Sends one move of the NPC the editor shows, without asking anything.
    function sendMove(op) {
        var command = {action: 'npcMove', op: op, id: editorNpc, write: nextNumber(moveWrite)};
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
        var busy = !!npcMove.pending || !!saving;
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
        if (!result || !active || retired || result.opening !== opening || !npcMove.pending || result.write !== npcMove.pending
            || typeof result.outcome !== 'string') {
            return;
        }
        if (store.npc && typeof result.canReturn === 'boolean') { store.npc.travel.canReturn = result.canReturn; }
        var done = {visit: 'You travelled to this NPC.', teleport: 'This NPC was brought to you.', 'return': 'This NPC was moved back.'};
        npcMove = result.outcome === 'done' ? {pending: '', note: done[result.op] || 'Done.', kind: 'ok'}
            : {pending: '', note: 'Not moved. ' + (MOVE_TEXT[result.outcome] || OUTCOME_TEXT[result.outcome] || OUTCOME_TEXT.invalid), kind: 'error'};
        render();
    };

    // ---- Schedules -----------------------------------------------------------------------------

    // Reads the NPC's schedules. What was shown leaves the screen.
    function readSchedules() {
        if (!editorNpc) { return; }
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
        if (!editorNpc || !canSave || historyTab.injecting || !text.trim()) { return; }
        var command = {action: 'historyInject', read: request, write: nextNumber(injectWrite), text: text};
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
        if (!editorNpc) { return; }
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
        byId('history-inject-send').disabled = !canSave || !!historyTab.injecting;
    }

    // True when data has the parts the History tab draws.
    function isValidHistory(data) {
        return !!data && Array.isArray(data.events) && typeof data.total === 'number' && typeof data.offset === 'number' && data.pageSize > 0
            && data.events.every(function (event) {
                return event && typeof event.id === 'number' && typeof event.type === 'string' && typeof event.time === 'string'
                    && (event.text === null || typeof event.text === 'string') && (event.recipients === null || typeof event.recipients === 'number');
            });
    }

    // Shows one tab of the NPC editor.
    // The NPC's picture from the CHIM server (its gallery portrait or race art); its initial while there is none or it
    // does not load.
    var PORTRAIT_PATTERN = /^http:\/\/[^\s"'<>]+$/;
    function showPortrait(holder, npc) {
        var initial = npc && npc.name ? npc.name.charAt(0).toUpperCase() : (npc ? '?' : '');
        var placeholder = document.createTextNode(initial);
        holder.replaceChildren(placeholder);
        if (!npc || typeof npc.portrait !== 'string' || !PORTRAIT_PATTERN.test(npc.portrait)) {
            return;
        }
        var image = document.createElement('img');
        image.alt = '';
        image.className = 'npc-portrait-image';
        image.addEventListener('load', function () {
            // A late gallery response must not replace the next NPC in the shared editor.
            if (placeholder.parentNode === holder) { holder.replaceChild(image, placeholder); }
        });
        window.chimPortrait(image, npc.livePortrait, npc.portrait);
    }

    function showEditorTab(name) {
        editorTab = name;
        render();
        startSideTab();
    }

    // Takes the answer of a side read. Only the newest read of its kind in this opening is waited for.
    window.chimConfigSetRelation = function (json) {
        var answer;
        try { answer = JSON.parse(json); } catch (error) { return; }
        if (answer && active && !retired && answer.opening === opening && answer.what === 'historyInject') {
            takeInject(answer);
            return;
        }
        if (!answer || !active || retired || answer.opening !== opening || !editorNpc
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

    // ---- Navigation ----------------------------------------------------------------------------

    // Reads again what the visible page shows. Edits are kept. Nothing is unblocked here: a record
    // that needs a reload stays blocked until its read ends well (see chimConfigSetState), so a
    // failed read never makes saving possible again.
    function reload() {
        if (page === 'globals') {
            requestRead('globals');
        } else if (page === 'profiles') {
            requestRead('profiles');
        } else if (page === 'npcs' && editorNpc) {
            requestRead('npc', {id: editorNpc});
        } else if (page === 'npcs') {
            readNpcs();
        } else if (page === 'mcm') {
            readMcm();
        }
    }

    // Reads one page of NPCs with the current search text and profile filter.
    function readNpcs() {
        var command = {offset: npcQuery.offset, search: npcQuery.search};
        if (npcQuery.profile) { command.profile = npcQuery.profile; }
        requestRead('npcs', command);
    }

    // Shows a top page and reads it; edits of the other pages stay in memory.
    function showPage(name) {
        if (saving || name === page) { return; }
        // Leaving the CHIM MCM tab stops a key capture and the wait for Send All Factions; the export goes on.
        if (page === 'mcm') {
            mcm.capture = '';
            mcm.confirm = null;
            stopMcmFactions();
        }
        page = name;
        reload();
    }

    // Opens the NPC editor over the list and reads that NPC.
    function openEditor(id) {
        if (saving) { return; }
        editorNpc = id;
        editorTab = 'roleplay';
        editorSaved = false;
        note('npc:' + id, '', '');
        requestRead('npc', {id: id});
        document.querySelector('.editor-tab').focus();
    }

    // Closing the editor keeps its unsaved edits in memory; the list is read again after a save.
    function closeEditor() {
        if (saving) { return; }
        // Opened by the NPC editor key: there is no list to go back to, so the window closes (asking
        // first about unsaved edits).
        if (direct) {
            closeWindow();
            return;
        }
        var id = editorNpc;
        editorNpc = 0;
        resetSideTabs();
        if (editorSaved) {
            readNpcs();
        } else {
            view = {status: 'ready', what: 'npcs', id: 0};
            render();
        }
        var card = byId('npc-card-' + id);
        if (card) { card.focus(); } else { byId('tab-npcs').focus(); }
    }

    // ---- Closing with unsaved edits ----------------------------------------------------------

    // What the question calls the record a scope belongs to: its name when a read showed it.
    function scopeName(scope) {
        if (scope === 'globals') { return 'Global Settings'; }
        var parts = scope.split(':');
        var id = Number(parts[1]);
        if (parts[0] === 'profile') {
            if (store.profile && store.profile.id === id && store.profile.label.value) { return store.profile.label.value; }
            var listed = store.profiles ? store.profiles.profiles.filter(function (profile) { return profile.id === id; })[0] : null;
            return listed && listed.label ? listed.label : 'Profile ' + id;
        }
        if (store.npc && store.npc.id === id) { return store.npc.name; }
        var npc = store.npcs ? store.npcs.npcs.filter(function (candidate) { return candidate.id === id; })[0] : null;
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

    // Writes one changed field as a list line: the field, then the record it belongs to.
    function unsavedItem(entry) {
        var item = el('li', '', entry.field);
        item.appendChild(el('span', 'unsaved-scope', ' · ' + entry.scope));
        return item;
    }

    // Fills the question from the edits and the save in progress: the first three changed fields
    // are listed, the others wait behind Show more, which keeps its open or closed state.
    function fillUnsaved() {
        var list = unsavedFields();
        var first = byId('unsaved-first');
        var rest = byId('unsaved-rest');
        var more = byId('unsaved-more');
        clear(first);
        clear(rest);
        list.slice(0, UNSAVED_FIRST).forEach(function (entry) { first.appendChild(unsavedItem(entry)); });
        list.slice(UNSAVED_FIRST).forEach(function (entry) { rest.appendChild(unsavedItem(entry)); });
        var extra = list.length - UNSAVED_FIRST;
        var expanded = extra > 0 && more.getAttribute('aria-expanded') === 'true';
        more.hidden = extra <= 0;
        more.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        more.textContent = expanded ? 'Show Fewer' : 'Show ' + extra + ' More';
        rest.hidden = !expanded;
        first.hidden = list.length === 0;
        var edits = list.length === 1 ? '1 unsaved change' : list.length + ' unsaved changes';
        var title = 'Close Settings?';
        var discard = 'Close';
        if (list.length) {
            title = 'Discard Unsaved Changes?';
            discard = 'Discard And Close';
        } else if (saving) {
            title = 'Close While Saving?';
            discard = 'Close Anyway';
        }
        byId('unsaved-title').textContent = title;
        if (unsavedThen === 'visit') {
            discard = list.length ? 'Discard And Go To NPC' : 'Go To NPC';
        }
        if (unsavedThen.indexOf('web:') === 0) { discard = 'Discard And Open'; }
        byId('unsaved-discard').textContent = discard;
        // A save that ended while the question was open can leave nothing to lose.
        byId('unsaved-summary').textContent = (list.length ? edits + ' will be lost.' : '')
            + (saving ? (list.length ? ' ' : '') + 'A save is still running. Its result will not show.' : '')
            + (!list.length && !saving ? 'Nothing is left unsaved.' : '');
    }

    // True while the unsaved-changes question is shown.
    function isUnsavedOpen() { return !byId('unsaved-backdrop').hidden; }

    // Shows the question with Keep editing focused, the safe answer.
    function openUnsaved() {
        focusBeforeUnsaved = document.activeElement;
        byId('unsaved-more').setAttribute('aria-expanded', 'false');
        fillUnsaved();
        byId('unsaved-backdrop').hidden = false;
        byId('unsaved-keep').focus();
    }

    // Hides the question. Keep editing gives the keyboard back to the control that had it.
    function hideUnsaved(restoreFocus) {
        if (!isUnsavedOpen()) { return; }
        unsavedThen = '';
        byId('unsaved-backdrop').hidden = true;
        var target = focusBeforeUnsaved;
        focusBeforeUnsaved = null;
        if (restoreFocus && target && target.focus && document.contains(target) && !target.disabled) {
            target.focus();
        } else if (restoreFocus) {
            byId('close-button').focus();
        }
    }

    // Esc and the close button give the keyboard back to the game through the plugin. Unsaved edits
    // or a running save ask first, because closing discards what is on the page. A window that already
    // asked to close, or that no opening has filled, asks nothing more.
    function closeWindow() {
        unsavedThen = '';
        if (!active || retired) {
            return;
        }
        if (hasEdits() || saving) {
            openUnsaved();
            return;
        }
        sendClose();
    }

    // Asks the plugin to close. When it cannot take the command the window stays and says so.
    function sendClose() {
        var destination = unsavedThen.indexOf('web:') === 0 ? unsavedThen.slice(4) : '';
        hideUnsaved(false);
        if (sendCommand(destination ? {action: 'web', destination: destination} : {action: 'close'})) {
            // A refused handoff leaves this page usable. Native close retires the opening.
            retired = !destination;
        } else {
            byId('status-line').textContent = 'The window could not be closed. Press Esc to try again.';
        }
    }

    // Takes the state the plugin sends. A newer opening starts the window afresh; a closed or older
    // opening, or an older read, can never fill it again.
    window.chimConfigSetState = function (json) {
        var state;
        try { state = JSON.parse(json); } catch (error) { return; }
        if (!state || typeof state.opening !== 'string' || !NUMBER_PATTERN.test(state.opening)
            || typeof state.request !== 'string' || !NUMBER_PATTERN.test(state.request)
            || ['loading', 'ready', 'error', 'closed'].indexOf(state.status) < 0) {
            return;
        }
        if (isNewer(state.opening, opening)) {
            if (state.status !== 'loading') { return; }
            opening = state.opening;
            request = '';
            active = true;
            retired = false;
            store = {};
            drafts = {};
            bases = {};
            moved = {};
            invalid = {};
            failed = {};
            blocked = {};
            queue = [];
            saving = null;
            tally = null;
            page = 'globals';
            selectedProfile = 0;
            editorNpc = 0;
            npcQuery = {offset: 0, search: '', profile: 0};
            captions = {};
            hideUnsaved(false);
            resetSideTabs();
            sideReceipts = {history: '', schedules: ''};
            profileAct = newProfileAct();
            stopMcmFactions();
            mcm = newMcm();
            byId('search-input').value = '';
            ['globals', 'profile:0', 'npc:0'].forEach(function (scope) { note(scope, '', ''); });
            // The NPC editor key opens with a read of one NPC: the editor is shown over the NPCs page.
            direct = state.what === 'npc' && Number(state.id) > 0;
            if (direct) {
                page = 'npcs';
                editorNpc = Number(state.id);
                editorTab = document.querySelector('.editor-tab[data-tab="' + (/^[a-z]+$/.test(state.tab) ? state.tab : '') + '"]')
                    ? state.tab : 'roleplay';
                editorSaved = false;
            } else {
                byId('tab-globals').focus();
            }
        } else if (state.opening !== opening || !active || (retired && state.status !== 'closed')) {
            return;
        }
        if (isNewer(request, state.request)) { return; }
        request = state.request;
        // The plugin's save number outlives a page reload, so the page continues from it.
        if (typeof state.write === 'string' && NUMBER_PATTERN.test(state.write) && isNewer(state.write, write)) { write = state.write; }
        canSave = state.canSave === true;
        if (state.status === 'closed') {
            active = false;
            hideUnsaved(false);
            return;
        }
        view = {status: state.status, what: String(state.what), id: Number(state.id) || 0};
        // Data that is not what this read should return is a failed read: what was shown before is
        // not replaced by it, and nothing can be saved over it.
        if (state.status === 'ready') {
            if (isValidData(view.what, view.id, state.data)) { store[view.what] = state.data; } else { view.status = 'error'; }
        }
        var scope = view.what === 'globals' ? 'globals' : (view.what === 'profile' || view.what === 'npc') && view.id ? view.what + ':' + view.id : '';
        if (scope && state.fenced === true) {
            blocked[scope] = true;
        } else if (scope && view.status === 'ready') {
            // Only a read that ended well lifts a "reload first" mark; then every kept edit is
            // compared with what is stored now.
            if (blocked[scope]) {
                delete blocked[scope];
                delete failed[scope];
            }
            review(scope);
        }
        render();
        if (view.status === 'ready' && view.what === 'npc' && editorNpc === view.id) {
            window.chimAnnounce('profile', state.opening + ':' + state.request, 'NPC profile: ' + byId('editor-title').textContent);
        }
        if (direct && state.status === 'loading' && editorNpc && !document.querySelector('#editor-modal :focus')) {
            document.querySelector('.editor-tab').focus();
        }
        // An NPC read that ended while its History or Schedules tab is shown is followed by that tab's read.
        startSideTab();
        startPresets();
        // The profile list is followed by the selected profile, so the editor never shows old values.
        if (view.status === 'ready' && view.what === 'profiles' && page === 'profiles' && selectedProfile) {
            var exists = store.profiles.profiles.some(function (profile) { return profile.id === selectedProfile; });
            if (exists) { requestRead('profile', {id: selectedProfile}); } else { selectedProfile = 0; render(); }
        }
    };

    // True when data has the parts the page draws for a read of the given kind, with the right record.
    function isValidData(what, id, data) {
        var isList = Array.isArray;
        if (!data || typeof data !== 'object') { return false; }
        var hasSettings = isList(data.settings) && data.settings.every(function (setting) {
            return setting && typeof setting.key === 'string' && typeof setting.control === 'string';
        });
        var hasProfiles = isList(data.profiles) && data.profiles.every(function (profile) {
            return profile && typeof profile.id === 'number' && typeof profile.label === 'string';
        });
        if (what === 'globals') {
            // A connector may start unset. Every available choice needs a number and a name.
            return hasSettings && data.settings.every(function (setting) {
                return typeof setting.group === 'string' && typeof setting.present === 'boolean' && (setting.control !== 'connector'
                    || ((setting.value === null || typeof setting.value === 'number') && isList(setting.options) && setting.options.every(function (option) {
                        return option && typeof option.value === 'number' && typeof option.label === 'string';
                    })));
            });
        }
        if (what === 'profiles') { return hasProfiles; }
        if (what === 'profile') {
            return data.id === id && hasSettings && isList(data.connectors) && !!data.label && !!data.prompt
                && typeof data.label.value === 'string' && typeof data.prompt.value === 'string'
                && data.connectors.every(function (connector) { return connector && typeof connector.column === 'string' && isList(connector.options); });
        }
        if (what === 'npcs') {
            return hasProfiles && isList(data.npcs) && typeof data.total === 'number' && typeof data.offset === 'number' && data.pageSize > 0
                && data.npcs.every(function (npc) { return npc && typeof npc.id === 'number' && typeof npc.name === 'string'; });
        }
        if (what === 'npc') {
            return data.id === id && hasSettings && hasProfiles && typeof data.name === 'string' && !!data.shown && !!data.texts
                && typeof data.favorite === 'boolean' && typeof data.locked === 'boolean'
                && !!data.travel && typeof data.travel.present === 'boolean' && typeof data.travel.canReturn === 'boolean'
                && !!data.voiceFilter && typeof data.voiceFilter.value === 'string' && typeof data.voiceFilter.editable === 'boolean'
                && isList(data.voiceFilter.options) && data.voiceFilter.options.every(function (option) {
                    return option && typeof option.value === 'string' && typeof option.label === 'string';
                })
                && Object.keys(data.texts).every(function (column) { return data.texts[column] && typeof data.texts[column].value === 'string'; });
        }
        return false;
    }

    // Takes the outcome of the save this page is waiting for; any other is ignored.
    window.chimConfigSaveResult = function (json) {
        var result;
        try { result = JSON.parse(json); } catch (error) { return; }
        if (!result || !active || retired || result.opening !== opening || !saving || result.write !== saving.write
            || typeof result.outcome !== 'string') {
            return;
        }
        takeResult(result.outcome);
    };

    // ---- CHIM MCM tab ------------------------------------------------------------------------
    //
    // The options of CHIM's page in SkyUI's Mod Configuration Menu (papyrus/Source/CHIM_MCMConfig.psc),
    // with the same pages, labels, ranges and help. The plugin reads and writes each value through the
    // natives the MCM calls, so a change here is checked, saved and applied exactly as one made there:
    // keys apply at once, the rest from the next time the game starts. Each change
    // is sent as soon as it is made; there is no Save button, as in the MCM.

    // The MCM's pages in its order. Each row: kind ("key", "flag", "number", "menu", "address"),
    // label, chim.ini name and help; numbers add the slider range and step, the decimals and unit of
    // the shown value, and the text shown for 0 when 0 has its own meaning.
    var MCM_PAGES = [
        {id: 'controls', label: 'Controls', columns: [
            {title: 'Chat & Tools', rows: [
                {kind: 'key', label: 'CHIM Menu', setting: 'Menu.ToggleKey', help: 'Opens and closes the CHIM menu.'},
                {kind: 'key', label: 'Chat', setting: 'Chat.ToggleKey', help: 'Opens the CHIM chat window.'},
                {kind: 'key', label: 'Recent Context', setting: 'Chat.ContextKey', help: 'Shows or hides the Recent Context viewer.'},
                {kind: 'key', label: 'Push-To-Talk', setting: 'Voice.PushToTalkKey', help: 'Hold to speak to the targeted or nearest NPC.'},
                {kind: 'key', label: 'Open Mic', setting: 'Voice.OpenMicKey', noEnding: true, help: 'Press to mute or unmute; hold to calibrate. Restart after unbinding.'},
                {kind: 'key', label: 'Soulgaze', setting: 'Soulgaze.Key', help: 'Lets NPCs see your screen.'},
                {kind: 'flag', label: 'Soulgaze Gestures', setting: 'Soulgaze.Gestures', help: 'Tap: remember this view. Double-tap: remember your target. Hold: your target comments.'}
            ]},
            {title: 'NPC Controls', rows: [
                {kind: 'key', label: 'Activate NPC', setting: 'Npcs.ActivateKey', help: 'Turns AI on or off for the NPC you target.'},
                {kind: 'key', label: 'Release CHIM Orders', setting: 'Npcs.ResetKey', help: 'Ends CHIM orders and Background Life tasks on your target.'},
                {kind: 'key', label: 'Interact', setting: 'Interact.Key', help: 'Opens Interact on what you target.'},
                {kind: 'key', label: 'Configure CHIM NPC', setting: 'Npcs.EditKey', help: 'Opens the editor for the NPC you target.'}
            ]}
        ]},
        {id: 'voice', label: 'Voice & Audio', columns: [
            {title: 'Playback', rows: [
                {kind: 'number', label: 'Main Volume', setting: 'Audio.Volume', min: 0, max: 200, step: 5, decimals: 0, unit: '%', zero: '', help: 'Volume of every AI voice.'},
                {kind: 'number', label: 'Narrator & Player Volume', setting: 'Audio.HeadVoiceVolume', min: 0, max: 200, step: 5, decimals: 0, unit: '%', zero: '', help: 'Narrator and your lines, added to Main Volume.'},
                {kind: 'flag', label: 'Directional Audio', setting: 'Audio.Spatial', help: 'Plays each voice from the speaker. Off plays it centred.'},
                {kind: 'number', label: 'Interior Playback Dropoff', setting: 'Audio.InteriorPlaybackDropoff', optional: true, min: 25, max: 200, step: 1, decimals: 0, unit: '%', zero: '', help: 'How quickly NPC voices fade with distance indoors. Higher fades faster. Requires Directional Audio.'},
                {kind: 'number', label: 'Exterior Playback Dropoff', setting: 'Audio.ExteriorPlaybackDropoff', optional: true, min: 25, max: 200, step: 1, decimals: 0, unit: '%', zero: '', help: 'How quickly NPC voices fade with distance outdoors. Higher fades faster. Requires Directional Audio.'},
                {kind: 'flag', label: 'Lower Music During Speech', setting: 'Audio.DuckMusic', help: 'Lowers music while NPCs speak or bards sing.'},
                {kind: 'flag', label: 'Muffle Obstructed Voices', setting: 'Audio.Muffle', help: 'Softens NPC voices out of sight or underwater.'},
                {kind: 'flag', label: 'Pause In Menus', setting: 'Audio.PauseWithMenus', help: 'Pauses speech while a menu pauses the game.'}
            ]},
            {title: 'Voice & Face', rows: [
                {kind: 'number', label: 'Max Recording Time', setting: 'Voice.MaxSeconds', min: 1, max: 30, step: 0.5, decimals: 1, unit: ' s', zero: '', help: 'Longer push-to-talk recordings are discarded.'},
                {kind: 'number', label: 'Lip-Sync Intensity', setting: 'LipSync.Intensity', min: 0, max: 5, step: 0.1, decimals: 1, unit: '', zero: '', help: 'Strength of mouth movement while NPCs speak.'},
                {kind: 'flag', label: 'Better Facial Animations', setting: 'LipSync.BetterFacialAnimations', help: 'Lets Better Facial Animations animate faces when installed.'},
                {kind: 'flag', label: 'DCMF Emotions', setting: 'LipSync.DCMFEmotions', help: 'Lets DCMF show NPC emotions. Needs DCMF; not in VR.'}
            ]}
        ]},
        {id: 'dialogue', label: 'Dialogue & HUD', columns: [
            {title: 'Scenes', rows: [
                {kind: 'flag', label: 'Scene Safety', setting: 'Dialogue.SceneSafety', help: 'Leaves NPCs alone during game scenes and vanilla dialogue.'}
            ]},
            {title: 'HUD', rows: [
                {kind: 'flag', label: 'Recent Context At Startup', setting: 'Chat.ShowRecentContext', help: 'Shows the Recent Context viewer when a game loads.'},
                {kind: 'flag', label: 'Info HUD At Startup', setting: 'Menu.ShowInfoHud', help: 'Shows the Info HUD when a game loads.'},
                {kind: 'number', label: 'Menu Scale', setting: 'Menu.UiScale', min: 100, max: 200, step: 10, decimals: 0, unit: '%', zero: '', live: true, help: 'Makes every CHIM window bigger.'}
            ]}
        ]},
        {id: 'activation', label: 'NPC Activation', columns: [
            {title: 'Actor Categories', rows: [
                {kind: 'number', label: 'Humanoids', setting: 'Npcs.Humanoids', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Followers & Teammates', setting: 'Npcs.Followers', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Undead', setting: 'Npcs.Undead', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Daedra', setting: 'Npcs.Daedra', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Dragons', setting: 'Npcs.Dragons', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Dwarven Automatons', setting: 'Npcs.Automatons', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Other Creatures', setting: 'Npcs.Creatures', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Animals & Wildlife', setting: 'Npcs.Wildlife', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Pets & Mounts', setting: 'Npcs.Pets', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
                {kind: 'number', label: 'Children', setting: 'Npcs.Children', min: 0, max: 2, step: 1, optional: true, mode: true, help: ''},
            ]},
            {title: 'Restrictions', rows: [
                {kind: 'number', label: 'Guards', setting: 'Npcs.Guards', min: 0, max: 2, step: 1, optional: true, mode: true, help: 'Off skips them even when their category is on.'},
                {kind: 'flag', label: 'Named NPCs Only', setting: 'Npcs.NamedOnly', optional: true, help: 'Skips generic unnamed NPCs.'}
            ]}
        ]},
        {id: 'world', label: 'NPCs & World', columns: [
            // Ranges stay stored in game units; metres: true shows them in metres (about 70 units each).
            {title: 'Ranges', rows: [
                {kind: 'number', label: 'NPC Discovery Range', setting: 'Npcs.AddDistance', min: 0, max: 16384, step: 256, metres: true, zero: 'No limit', help: 'NPCs join CHIM once this close. No limit adds every loaded NPC.'},
                {kind: 'number', label: 'Hearing Range', setting: 'Context.ListenDistance', min: 256, max: 16384, step: 128, metres: true, zero: '', help: 'Ambient dialogue farther than this is ignored.'},
                {kind: 'number', label: 'Nearby NPC Range', setting: 'Context.NearbyDistance', min: 512, max: 32768, step: 256, metres: true, zero: '', help: 'NPCs this close can be mentioned by name.'},
                {kind: 'flag', label: 'Perception', setting: 'Perception.Enabled', optional: true, help: 'Lets NPCs use what they see. Also turn it on in server settings.'}
            ]},
            {title: 'Seats', rows: [
                {kind: 'number', label: 'Seat Search Range', setting: 'Seat.SearchRadius', min: 100, max: 8100, step: 100, metres: true, zero: '', help: 'How far an NPC looks for a seat.'},
                {kind: 'number', label: 'Seat Duration', setting: 'Seat.DurationGameHours', min: 0.5, max: 72, step: 0.5, decimals: 1, unit: ' h', zero: '', help: 'How many game hours a seated NPC stays seated.'}
            ]}
        ]},
        {id: 'status', label: 'Status', columns: [
            {title: 'Plugin', rows: [{kind: 'status'}], extra: [
                {title: 'Factions', rows: [{kind: 'factions'}]}
            ]},
            {title: 'Server Address', rows: [
                {kind: 'address', label: 'Server', setting: 'Connection.ApiUrl', help: 'CHIM defaults to http://127.0.0.1:8100/chim. For a separate server, use its address and port.'},
                {kind: 'address', label: 'Live Updates', setting: 'Connection.SocketUrl', help: 'Leave empty to use the Server address.'}
            ]}
        ]}
    ];
    // Longest the Send All Factions row follows the export, as the MCM's wait, in milliseconds; and
    // how often it asks for the progress.
    var MCM_FACTION_WAIT = 300000;
    var MCM_FACTION_POLL = 500;
    var MCM_NOT_SAVED = 'Could not save. Check chim.ini is not read-only.';
    var MCM_NEXT_START = 'Saved. Restart the game to apply.';
    // Game units per metre, for the ranges shown in metres.
    var UNITS_PER_METRE = 70;
    // DirectX scan codes (the codes chim.ini and SkyUI use) by KeyboardEvent.code.
    var SCAN_CODES = {
        Escape: 1, Digit1: 2, Digit2: 3, Digit3: 4, Digit4: 5, Digit5: 6, Digit6: 7, Digit7: 8, Digit8: 9, Digit9: 10, Digit0: 11,
        Minus: 12, Equal: 13, Backspace: 14, Tab: 15, KeyQ: 16, KeyW: 17, KeyE: 18, KeyR: 19, KeyT: 20, KeyY: 21, KeyU: 22, KeyI: 23,
        KeyO: 24, KeyP: 25, BracketLeft: 26, BracketRight: 27, Enter: 28, ControlLeft: 29, KeyA: 30, KeyS: 31, KeyD: 32, KeyF: 33,
        KeyG: 34, KeyH: 35, KeyJ: 36, KeyK: 37, KeyL: 38, Semicolon: 39, Quote: 40, Backquote: 41, ShiftLeft: 42, Backslash: 43,
        KeyZ: 44, KeyX: 45, KeyC: 46, KeyV: 47, KeyB: 48, KeyN: 49, KeyM: 50, Comma: 51, Period: 52, Slash: 53, ShiftRight: 54,
        NumpadMultiply: 55, AltLeft: 56, Space: 57, CapsLock: 58, F1: 59, F2: 60, F3: 61, F4: 62, F5: 63, F6: 64, F7: 65, F8: 66,
        F9: 67, F10: 68, NumLock: 69, ScrollLock: 70, Numpad7: 71, Numpad8: 72, Numpad9: 73, NumpadSubtract: 74, Numpad4: 75,
        Numpad5: 76, Numpad6: 77, NumpadAdd: 78, Numpad1: 79, Numpad2: 80, Numpad3: 81, Numpad0: 82, NumpadDecimal: 83,
        IntlBackslash: 86, F11: 87, F12: 88, NumpadEnter: 156, ControlRight: 157, NumpadDivide: 181, PrintScreen: 183, AltRight: 184,
        Pause: 197, Home: 199, ArrowUp: 200, PageUp: 201, ArrowLeft: 203, ArrowRight: 205, End: 207, ArrowDown: 208, PageDown: 209,
        Insert: 210, Delete: 211, MetaLeft: 219, MetaRight: 220, ContextMenu: 221
    };
    // The same by Windows virtual-key code, for a browser that leaves KeyboardEvent.code empty. Keys
    // whose left and right sides share one code (Shift, Ctrl, Alt) are taken as the left one.
    var SCAN_CODES_BY_KEY_CODE = {
        8: 14, 9: 15, 13: 28, 16: 42, 17: 29, 18: 56, 19: 197, 20: 58, 27: 1, 32: 57, 33: 201, 34: 209, 35: 207, 36: 199, 37: 203,
        38: 200, 39: 205, 40: 208, 45: 210, 46: 211, 48: 11, 49: 2, 50: 3, 51: 4, 52: 5, 53: 6, 54: 7, 55: 8, 56: 9, 57: 10,
        65: 30, 66: 48, 67: 46, 68: 32, 69: 18, 70: 33, 71: 34, 72: 35, 73: 23, 74: 36, 75: 37, 76: 38, 77: 50, 78: 49, 79: 24,
        80: 25, 81: 16, 82: 19, 83: 31, 84: 20, 85: 22, 86: 47, 87: 17, 88: 45, 89: 21, 90: 44, 91: 219, 92: 220, 93: 221,
        96: 82, 97: 79, 98: 80, 99: 81, 100: 75, 101: 76, 102: 77, 103: 71, 104: 72, 105: 73, 106: 55, 107: 78, 109: 74, 110: 83,
        111: 181, 112: 59, 113: 60, 114: 61, 115: 62, 116: 63, 117: 64, 118: 65, 119: 66, 120: 67, 121: 68, 122: 87, 123: 88,
        144: 69, 145: 70, 186: 39, 187: 13, 188: 51, 189: 12, 190: 52, 191: 53, 192: 41, 219: 26, 220: 43, 221: 27, 222: 40
    };
    // Names of the keys the tab shows, by key code; other codes show as "Key <code>".
    var KEY_NAMES = {
        1: 'Esc', 14: 'Backspace', 15: 'Tab', 28: 'Enter', 29: 'Left Ctrl', 42: 'Left Shift', 54: 'Right Shift', 55: 'Num *',
        56: 'Left Alt', 57: 'Space', 58: 'Caps Lock', 69: 'Num Lock', 70: 'Scroll Lock', 71: 'Num 7', 72: 'Num 8', 73: 'Num 9',
        74: 'Num -', 75: 'Num 4', 76: 'Num 5', 77: 'Num 6', 78: 'Num +', 79: 'Num 1', 80: 'Num 2', 81: 'Num 3', 82: 'Num 0',
        83: 'Num .', 86: '\\ (102nd key)', 156: 'Num Enter', 157: 'Right Ctrl', 181: 'Num /', 183: 'Print Screen', 184: 'Right Alt',
        197: 'Pause', 199: 'Home', 200: 'Up', 201: 'Page Up', 203: 'Left', 205: 'Right', 207: 'End', 208: 'Down', 209: 'Page Down',
        210: 'Insert', 211: 'Delete', 219: 'Left Win', 220: 'Right Win', 221: 'Menu',
        266: 'D-Pad Up', 267: 'D-Pad Down', 268: 'D-Pad Left', 269: 'D-Pad Right', 270: 'Gamepad Start', 271: 'Gamepad Back',
        272: 'Left Stick Click', 273: 'Right Stick Click', 274: 'Left Bumper', 275: 'Right Bumper', 276: 'Gamepad A',
        277: 'Gamepad B', 278: 'Gamepad X', 279: 'Gamepad Y', 280: 'Left Trigger', 281: 'Right Trigger'
    };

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
        if (page !== 'mcm' || mcm.group !== 'status') {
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
        if (result.op === 'setFlag') { return code === 1 ? {text: MCM_NEXT_START, kind: 'ok'} : {text: MCM_NOT_SAVED, kind: 'error'}; }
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
        if (!result || !active || retired || result.opening !== opening || typeof result.write !== 'string' || !NUMBER_PATTERN.test(result.write)) {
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
        if (page === 'mcm') { render(); }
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

    // ---- Wiring --------------------------------------------------------------------------------

    PAGES.forEach(function (name) {
        byId('tab-' + name).addEventListener('click', function () { showPage(name); });
    });

    // Left and Right move between tabs of a tab row, as in a tab list.
    function arrowKeys(selector, choose) {
        document.addEventListener('keydown', function (event) {
            var tabs = Array.prototype.slice.call(document.querySelectorAll(selector));
            var index = tabs.indexOf(document.activeElement);
            if (index < 0 || (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft')) { return; }
            event.preventDefault();
            var next = tabs[(index + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            (choose(next) || next).focus();
        });
    }
    arrowKeys('.top-tab', function (tab) { showPage(tab.getAttribute('data-page')); });
    arrowKeys('.editor-tab', function (tab) { showEditorTab(tab.getAttribute('data-tab')); });
    // A group tab is drawn again when chosen, so the keyboard moves to its new element.
    arrowKeys('.sub-tab', function (tab) {
        tab.click();
        return byId(tab.id);
    });

    Array.prototype.forEach.call(document.querySelectorAll('.editor-tab'), function (tab) {
        tab.addEventListener('click', function () { showEditorTab(tab.getAttribute('data-tab')); });
    });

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

    byId('reload-button').addEventListener('click', function () {
        if (saving) { return; }
        // A preset list that failed is asked for again with the profile.
        if (profileAct.presetsStatus === 'error') { profileAct.presetsStatus = 'idle'; profileAct.presetNote = ''; }
        reload();
    });
    // The footer Refresh reads the NPC, and History and Schedules read again with it.
    byId('editor-reload').addEventListener('click', function () {
        if (saving || !editorNpc) { return; }
        reload();
    });
    // Collapsing Overrides changes the page height outside render(), so the Save fade is worked out again.
    document.querySelector('.profile-overrides').addEventListener('toggle', function () {
        var p = byId('profiles-page');
        p.classList.toggle('page-scrolls', p.scrollHeight > p.clientHeight + 1);
    });
    // Keep the existing discard guard when leaving Settings for a server page.
    document.addEventListener('click', function (event) {
        var link = event.target.closest('[data-web]');
        if (!link || !active || retired || saving || profileAct.pending || npcMove.pending) { return; }
        unsavedThen = 'web:' + link.dataset.web;
        if (hasEdits()) { openUnsaved(); } else { sendClose(); }
    });
    byId('close-button').addEventListener('click', closeWindow);
    byId('unsaved-keep').addEventListener('click', function () { hideUnsaved(true); });
    byId('unsaved-discard').addEventListener('click', function () {
        // The question asked before a Visit goes on with the Visit, which closes the window itself.
        if (unsavedThen === 'visit') {
            unsavedThen = '';
            hideUnsaved(false);
            sendMove('visit');
            return;
        }
        sendClose();
    });
    byId('unsaved-more').addEventListener('click', function () {
        var more = byId('unsaved-more');
        more.setAttribute('aria-expanded', more.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
        fillUnsaved();
    });
    byId('editor-close').addEventListener('click', closeEditor);
    byId('cancel-button').addEventListener('click', closeEditor);
    byId('globals-form').addEventListener('submit', function (event) {
        event.preventDefault();
        startSave('globals');
    });
    byId('profile-form').addEventListener('submit', function (event) {
        event.preventDefault();
        if (selectedProfile) { startSave('profile:' + selectedProfile); }
    });
    byId('npc-form').addEventListener('submit', function (event) {
        event.preventDefault();
        if (editorNpc) { startSave('npc:' + editorNpc); }
    });

    byId('profile-new').addEventListener('click', function () { profileAct.mode = profileAct.mode === 'new' ? '' : 'new'; profileAct.draftName = ''; profileAct.note = ''; render();
        if (byId('profile-action-box-name')) { byId('profile-action-box-name').focus(); }
    });
    byId('profile-delete').addEventListener('click', function () { profileAct.mode = profileAct.mode === 'delete' ? '' : 'delete'; profileAct.note = ''; render(); });
    byId('profile-preset-apply').addEventListener('click', function () {
        // Apply replaces overrides, so it asks first, like Overwrite and Delete.
        if (Number(byId('profile-preset-select').value)) { profileAct.mode = 'presetApply'; profileAct.presetNote = ''; render(); }
    });
    byId('profile-preset-save').addEventListener('click', function () { profileAct.mode = 'presetSave'; profileAct.draftName = ''; profileAct.presetNote = ''; render();
        if (byId('profile-preset-box-name')) { byId('profile-preset-box-name').focus(); }
    });
    byId('profile-preset-overwrite').addEventListener('click', function () { profileAct.mode = 'presetOverwrite'; profileAct.presetNote = ''; render(); });
    byId('profile-preset-select').addEventListener('change', function () { profileAct.mode = ''; render(); });

    byId('refresh-button').addEventListener('click', function () { if (!saving) { readNpcs(); } });
    byId('previous-page').addEventListener('click', function () {
        if (saving) { return; }
        npcQuery.offset = Math.max(0, npcQuery.offset - store.npcs.pageSize);
        readNpcs();
    });
    byId('next-page').addEventListener('click', function () {
        if (saving) { return; }
        npcQuery.offset += store.npcs.pageSize;
        readNpcs();
    });
    byId('profile-filter').addEventListener('change', function (event) {
        if (saving) { return; }
        npcQuery.profile = Number(event.target.value) || 0;
        npcQuery.offset = 0;
        readNpcs();
    });
    // The search waits for a pause in typing, then reads the first page of matches.
    byId('search-input').addEventListener('input', function (event) {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            npcQuery.search = event.target.value.trim().slice(0, 64);
            while (byteLength(npcQuery.search) > 64) { npcQuery.search = npcQuery.search.slice(0, -1); }
            npcQuery.offset = 0;
            if (active && !retired && page === 'npcs' && !editorNpc && !saving) { readNpcs(); }
        }, 350);
    });

    // A key row of the CHIM MCM tab that waits for a key takes the next press before anything else,
    // Esc and Tab included; Esc then only cancels the capture.
    window.addEventListener('keydown', function (event) {
        if (mcm.capture && page === 'mcm') { captureMcmKey(event); }
    }, true);

    document.addEventListener('keydown', function (event) {
        // The key code is checked as well: the in-game browser does not always report the key name.
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            // Esc answers No to a question of the CHIM MCM tab.
            if (mcm.confirm && page === 'mcm') {
                mcm.confirm = null;
                render();
                return;
            }
            // In the unsaved-changes question Esc is Keep editing: nothing is discarded by a key alone.
            if (isUnsavedOpen()) { hideUnsaved(true); } else if (editorNpc) { closeEditor(); } else { closeWindow(); }
            return;
        }
        // Tab stays inside the unsaved-changes question while it is shown.
        if (event.key === 'Tab' && isUnsavedOpen()) {
            var choices = Array.prototype.filter.call(byId('unsaved-dialog').querySelectorAll('button'), function (item) {
                return !item.hidden;
            });
            var at = choices.indexOf(document.activeElement);
            event.preventDefault();
            choices[at < 0 ? 0 : (at + (event.shiftKey ? choices.length - 1 : 1)) % choices.length].focus();
            return;
        }
        // Tab stays inside the NPC editor while it is open.
        if (event.key === 'Tab' && editorNpc) {
            var items = Array.prototype.filter.call(byId('editor-modal').querySelectorAll('button, input, select, textarea'), function (item) {
                return !item.disabled && item.tabIndex !== -1 && item.offsetParent !== null;
            });
            if (!items.length) { return; }
            var first = items[0];
            var last = items[items.length - 1];
            if (items.indexOf(document.activeElement) < 0 || (event.shiftKey && document.activeElement === first) ||
                (!event.shiftKey && document.activeElement === last)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            }
        }
    });

    render();
}());
