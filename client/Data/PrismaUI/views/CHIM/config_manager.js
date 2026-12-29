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

    var PAGES = ['globals', 'profiles', 'npcs', 'mcm'];

    var settings = window.ChimSettings;
    var {byId, el, clear, NUMBER_PATTERN, isNewer, nextNumber} = settings;

    // One opening and its current server read. The last successful data for each page
    // stays available while another page is loading.
    var session = {
        opening: '', request: '', active: false, retired: false, canSave: false,
        page: 'globals', view: {status: 'loading', what: 'globals', id: 0}, store: {},
        isLoading, isBroken
    };
    // With [Npcs] EditKey the editor opens directly and closing it closes the whole window.
    var editor = {id: 0, direct: false, tab: 'roleplay', saved: false};

    // The control that had the keyboard before the unsaved-changes question opened.
    var focusBeforeUnsaved = null;
    // How many changed fields the question lists before Show more.
    var UNSAVED_FIRST = 3;
    // What the unsaved-changes question leads to when its discard button is pressed: '' to close the
    // window, or 'visit' to go on with a Visit.
    var unsavedThen = '';

    // The shell coordinates redraws and navigation. Each feature keeps its own pending work.
    var edits = settings.createEdits(session, sendCommand, render, reload, function () { editor.saved = true; });
    var controls = settings.createControls(session, edits, render);
    var profiles = settings.createProfiles(session, edits, controls, sendCommand, requestRead, render);
    var npcTabs = settings.createNpcTabs(session, editor, edits, sendCommand, render, function () {
        unsavedThen = 'visit';
        openUnsaved();
    });
    var npcs = settings.createNpcs(session, editor, npcTabs, edits, controls, requestRead, render, closeWindow);
    var mcm = settings.createMcm(session, settings.mcmDefinitions, sendCommand, render);

    // Sends one command of this opening to the plugin. Outside the game the function is missing.
    function sendCommand(command) {
        if (!session.active || session.retired || typeof window.chimConfigCommand !== 'function') { return false; }
        command.opening = session.opening;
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
        if (edits.saving) { return; }
        // The plugin forgets the side tabs with every read of an NPC, and so does the page.
        if (what === 'npc') { npcTabs.resetSideTabs(); }
        var command = extra || {};
        command.action = 'read';
        command.what = what;
        command.request = nextNumber(session.request);
        session.request = command.request;
        session.view = {status: sendCommand(command) ? 'loading' : 'error', what: what, id: command.id || 0};
        render();
    }

    // ---- Drawing -------------------------------------------------------------------------------

    // Whether the newest read is of the given kind and still running, or failed.
    function isLoading(what) { return session.view.status === 'loading' && session.view.what === what; }
    function isBroken(what) { return session.view.status === 'error' && session.view.what === what; }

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
        edits.beginRender();
        try {
            renderShell();
            if (session.page === 'globals') { controls.renderGlobals(); }
            if (session.page === 'profiles') { profiles.renderProfiles(); }
            if (session.page === 'npcs') { npcs.renderNpcs(); }
            if (session.page === 'mcm') { mcm.renderMcm(); }
            npcs.renderEditor();
            var shownPage = byId(session.page + '-page');
            shownPage.classList.toggle('page-scrolls', shownPage.scrollHeight > shownPage.clientHeight + 1);
        } catch (error) {
            // Data the page cannot draw is treated as a failed read, never shown half drawn.
            session.view.status = 'error';
            renderShell();
        }
        edits.markScopes(['globals', 'profile:' + profiles.selectedId, 'npc:' + editor.id]);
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
            var isActive = name === session.page;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
            tab.tabIndex = isActive ? 0 : -1;
            byId(name + '-page').hidden = !isActive;
            byId(name + '-page').classList.toggle('active', isActive);
        });
        var line = byId('status-line');
        byId('reload-button').disabled = edits.saving || (session.page === 'mcm' ? mcm.status === 'loading' : session.view.status === 'loading');
        if (session.page === 'mcm') {
            line.parentNode.classList.toggle('error', mcm.status === 'error');
            line.textContent = mcm.status === 'loading' ? 'Loading the CHIM MCM settings...'
                : mcm.status === 'error' ? 'The CHIM MCM settings could not be read. Press Refresh to try again.'
                : '';
            line.parentNode.hidden = line.textContent === '';
            if (session.active) { window.chimAnnounce('settings', session.opening + ':mcm:' + mcm.status, line.textContent, mcm.status === 'error'); }
            byId('editor-reload').disabled = edits.saving || session.view.status === 'loading';
            byId('save-notice').hidden = session.canSave;
            return;
        }
        var names = {globals: 'global settings', profiles: 'profiles', profile: 'profile', npcs: 'NPCs', npc: 'NPC'};
        line.parentNode.classList.toggle('error', session.view.status === 'error');
        line.textContent = session.view.status === 'loading' ? 'Loading ' + names[session.view.what] + '...'
            : session.view.status === 'error' ? 'The CHIM server could not be read. Press Refresh to try again.'
            : edits.saving ? 'Saving...'
            : session.canSave ? '' : 'Read-only.';
        // An empty status row would leave a blank strip between the tabs and the page.
        line.parentNode.hidden = line.textContent === '';
        if (session.active) { window.chimAnnounce('settings', session.opening + ':' + line.textContent, line.textContent, session.view.status === 'error'); }
        byId('editor-reload').disabled = edits.saving || session.view.status === 'loading';
        byId('save-notice').hidden = session.canSave;
    }

    // ---- Navigation ----------------------------------------------------------------------------

    // Reads again what the visible page shows. Edits are kept. Nothing is unblocked here: a record
    // that needs a reload stays blocked until its read ends well (see chimConfigSetState), so a
    // failed read never makes saving possible again.
    function reload() {
        if (session.page === 'globals') {
            requestRead('globals');
        } else if (session.page === 'profiles') {
            requestRead('profiles');
        } else if (session.page === 'npcs' && editor.id) {
            requestRead('npc', {id: editor.id});
        } else if (session.page === 'npcs') {
            npcs.readNpcs();
        } else if (session.page === 'mcm') {
            mcm.readMcm();
        }
    }

    // Shows a top page and reads it; edits of the other pages stay in memory.
    function showPage(name) {
        if (edits.saving || name === session.page) { return; }
        if (session.page === 'mcm') { mcm.leave(); }
        session.page = name;
        reload();
    }

    // ---- Closing with unsaved edits ----------------------------------------------------------

    // Writes one changed field as a list line: the field, then the record it belongs to.
    function unsavedItem(entry) {
        var item = el('li', '', entry.field);
        item.appendChild(el('span', 'unsaved-scope', ' · ' + entry.scope));
        return item;
    }

    // Fills the question from the edits and the save in progress: the first three changed fields
    // are listed, the others wait behind Show more, which keeps its open or closed state.
    function fillUnsaved() {
        var list = edits.unsavedFields();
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
        var editSummary = list.length === 1 ? '1 unsaved change' : list.length + ' unsaved changes';
        var title = 'Close Settings?';
        var discard = 'Close';
        if (list.length) {
            title = 'Discard Unsaved Changes?';
            discard = 'Discard And Close';
        } else if (edits.saving) {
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
        byId('unsaved-summary').textContent = (list.length ? editSummary + ' will be lost.' : '')
            + (edits.saving ? (list.length ? ' ' : '') + 'A save is still running. Its result will not show.' : '')
            + (!list.length && !edits.saving ? 'Nothing is left unsaved.' : '');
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
        if (!session.active || session.retired) {
            return;
        }
        if (edits.hasEdits() || edits.saving) {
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
            session.retired = !destination;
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
        if (isNewer(state.opening, session.opening)) {
            if (state.status !== 'loading') { return; }
            session.opening = state.opening;
            session.request = '';
            session.active = true;
            session.retired = false;
            session.store = {};
            edits.reset();
            session.page = 'globals';
            editor.id = 0;
            npcs.resetQuery();
            hideUnsaved(false);
            npcTabs.resetOpening();
            profiles.reset();
            mcm.reset();
            byId('search-input').value = '';
            ['globals', 'profile:0', 'npc:0'].forEach(function (scope) { edits.note(scope, '', ''); });
            // The NPC editor key opens with a read of one NPC: the editor is shown over the NPCs page.
            editor.direct = state.what === 'npc' && Number(state.id) > 0;
            if (editor.direct) {
                session.page = 'npcs';
                editor.id = Number(state.id);
                editor.tab = document.querySelector('.editor-tab[data-tab="' + (/^[a-z]+$/.test(state.tab) ? state.tab : '') + '"]')
                    ? state.tab : 'roleplay';
                editor.saved = false;
            } else {
                byId('tab-globals').focus();
            }
        } else if (state.opening !== session.opening || !session.active || (session.retired && state.status !== 'closed')) {
            return;
        }
        if (isNewer(session.request, state.request)) { return; }
        session.request = state.request;
        edits.syncWrite(state.write);
        session.canSave = state.canSave === true;
        if (state.status === 'closed') {
            session.active = false;
            hideUnsaved(false);
            return;
        }
        session.view = {status: state.status, what: String(state.what), id: Number(state.id) || 0};
        // Data that is not what this read should return is a failed read: what was shown before is
        // not replaced by it, and nothing can be saved over it.
        if (state.status === 'ready') {
            if (isValidData(session.view.what, session.view.id, state.data)) {
                session.store[session.view.what] = state.data;
            } else {
                session.view.status = 'error';
            }
        }
        var scope = session.view.what === 'globals' ? 'globals' : '';
        if ((session.view.what === 'profile' || session.view.what === 'npc') && session.view.id) {
            scope = session.view.what + ':' + session.view.id;
        }
        edits.reviewRead(scope, state.fenced);
        render();
        if (session.view.status === 'ready' && session.view.what === 'npc' && editor.id === session.view.id) {
            window.chimAnnounce('profile', state.opening + ':' + state.request, 'NPC profile: ' + byId('editor-title').textContent);
        }
        if (editor.direct && state.status === 'loading' && editor.id && !document.querySelector('#editor-modal :focus')) {
            document.querySelector('.editor-tab').focus();
        }
        // An NPC read that ended while its History or Schedules tab is shown is followed by that tab's read.
        npcTabs.startSideTab();
        profiles.afterRead();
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
    arrowKeys('.editor-tab', function (tab) { npcs.showEditorTab(tab.getAttribute('data-tab')); });
    // A group tab is drawn again when chosen, so the keyboard moves to its new element.
    arrowKeys('.sub-tab', function (tab) {
        tab.click();
        return byId(tab.id);
    });

    Array.prototype.forEach.call(document.querySelectorAll('.editor-tab'), function (tab) {
        tab.addEventListener('click', function () { npcs.showEditorTab(tab.getAttribute('data-tab')); });
    });

    npcTabs.bindActions();

    byId('reload-button').addEventListener('click', function () {
        if (edits.saving) { return; }
        profiles.retryPresets();
        reload();
    });
    // The footer Refresh reads the NPC, and History and Schedules read again with it.
    byId('editor-reload').addEventListener('click', function () {
        if (edits.saving || !editor.id) { return; }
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
        if (!link || !session.active || session.retired || edits.saving || profiles.pending || npcTabs.moving) { return; }
        unsavedThen = 'web:' + link.dataset.web;
        if (edits.hasEdits()) { openUnsaved(); } else { sendClose(); }
    });
    byId('close-button').addEventListener('click', closeWindow);
    byId('unsaved-keep').addEventListener('click', function () { hideUnsaved(true); });
    byId('unsaved-discard').addEventListener('click', function () {
        // The question asked before a Visit goes on with the Visit, which closes the window itself.
        if (unsavedThen === 'visit') {
            unsavedThen = '';
            hideUnsaved(false);
            npcTabs.sendMove('visit');
            return;
        }
        sendClose();
    });
    byId('unsaved-more').addEventListener('click', function () {
        var more = byId('unsaved-more');
        more.setAttribute('aria-expanded', more.getAttribute('aria-expanded') === 'true' ? 'false' : 'true');
        fillUnsaved();
    });
    byId('editor-close').addEventListener('click', npcs.closeEditor);
    byId('cancel-button').addEventListener('click', npcs.closeEditor);
    byId('globals-form').addEventListener('submit', function (event) {
        event.preventDefault();
        edits.startSave('globals');
    });
    byId('profile-form').addEventListener('submit', function (event) {
        event.preventDefault();
        if (profiles.selectedId) { edits.startSave('profile:' + profiles.selectedId); }
    });
    byId('npc-form').addEventListener('submit', function (event) {
        event.preventDefault();
        if (editor.id) { edits.startSave('npc:' + editor.id); }
    });

    profiles.bindActions();
    npcs.bindList();
    mcm.bindKeys();

    document.addEventListener('keydown', function (event) {
        // The key code is checked as well: the in-game browser does not always report the key name.
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            // Esc answers No to a question of the CHIM MCM tab.
            if (session.page === 'mcm' && mcm.cancelQuestion()) { return; }
            // In the unsaved-changes question Esc is Keep editing: nothing is discarded by a key alone.
            if (isUnsavedOpen()) { hideUnsaved(true); } else if (editor.id) { npcs.closeEditor(); } else { closeWindow(); }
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
        if (event.key === 'Tab' && editor.id) {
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

    // The host may give this page focus only after its state receiver and Escape handler are ready.
    window.chimConfigVersion = 15;
}());
