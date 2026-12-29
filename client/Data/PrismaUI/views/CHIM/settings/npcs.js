// Draw the NPC list and editor and keep the list search and filters across editor visits.
window.ChimSettings.createNpcs = function (session, editor, tabs, edits, controls, requestRead, render, closeWindow) {
    'use strict';

    var {byId, el, clear, byteLength, WEB_NOTE, READ_ONLY_NOTE} = window.ChimSettings;
    var {isLoading, isBroken} = session;
    var {shown, edit, track, editable, draftCount, note} = edits;
    var {featureCard, fieldRow, overrideRow} = controls;
    var {renderHistory, renderMoves, renderSchedules, startSideTab, resetSideTabs} = tabs;

    var npcQuery = {offset: 0, search: '', profile: 0};
    var searchTimer = 0;

    // A new opening starts at the unfiltered first page.
    function resetQuery() {
        npcQuery = {offset: 0, search: '', profile: 0};
    }

    // CHIM NPCs: the filter choices, the count, the page of cards and the paging buttons.
    function renderNpcs() {
        var grid = byId('npc-grid');
        var data = session.store.npcs;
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
        byId('previous-page').disabled = !data || loading || edits.saving || current <= 1;
        byId('next-page').disabled = !data || loading || edits.saving || current >= pages;
        filter.disabled = edits.saving;
        byId('search-input').disabled = edits.saving;
        byId('refresh-button').disabled = edits.saving;
        if (!data || loading || broken) { return; }
        if (!data.npcs.length) {
            grid.appendChild(el('div', 'empty-state', 'No NPCs match.'));
            return;
        }
        data.npcs.forEach(function (npc) {
            var card = el('button', 'npc-card');
            card.type = 'button';
            card.id = 'npc-card-' + npc.id;
            card.disabled = edits.saving;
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
            if (draftCount('npc:' + npc.id)) { flags.appendChild(el('span', 'pill nearby', 'Unsaved')); }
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
        var source = session.store.npcs || session.store.npc;
        var match = source ? source.profiles.filter(function (profile) { return profile.id === id; })[0] : null;
        return match ? match.label : 'Profile ' + id;
    }

    // The NPC editor: its tabs, and the values of the NPC it was opened for.
    function renderEditor() {
        var backdrop = byId('editor-backdrop');
        backdrop.classList.toggle('hidden', !editor.id);
        byId('settings-shell').classList.toggle('direct-editor', editor.direct && !!editor.id);
        byId('settings-shell').setAttribute('aria-hidden', editor.id ? 'true' : 'false');
        if (!editor.id) { return; }
        var npc = session.store.npc && session.store.npc.id === editor.id ? session.store.npc : null;
        var busy = isLoading('npc') || isBroken('npc') || !npc;
        var scope = 'npc:' + editor.id;
        Array.prototype.forEach.call(document.querySelectorAll('.editor-tab'), function (tab) {
            var isActive = tab.getAttribute('data-tab') === editor.tab;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
            tab.tabIndex = isActive ? 0 : -1;
        });
        Array.prototype.forEach.call(document.querySelectorAll('.tab-panel'), function (panel) {
            var isActive = !busy && panel.getAttribute('data-panel') === editor.tab;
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
        byId('save-button').hidden = editor.tab === 'actions' || editor.tab === 'schedules' || editor.tab === 'history';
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
        if (!session.canSave) { note(scope, READ_ONLY_NOTE, ''); }
        renderHistory();
        renderMoves(npc);
        renderSchedules();
    }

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

    // Shows one tab of the NPC editor.
    function showEditorTab(name) {
        editor.tab = name;
        render();
        startSideTab();
    }

    // Reads one page of NPCs with the current search text and profile filter.
    function readNpcs() {
        var command = {offset: npcQuery.offset, search: npcQuery.search};
        if (npcQuery.profile) { command.profile = npcQuery.profile; }
        requestRead('npcs', command);
    }

    // Opens the NPC editor over the list and reads that NPC.
    function openEditor(id) {
        if (edits.saving) { return; }
        editor.id = id;
        editor.tab = 'roleplay';
        editor.saved = false;
        note('npc:' + id, '', '');
        requestRead('npc', {id: id});
        document.querySelector('.editor-tab').focus();
    }

    // Closing the editor keeps its unsaved edits in memory; the list is read again after a save.
    function closeEditor() {
        if (edits.saving) { return; }
        // Opened by the NPC editor key: there is no list to go back to, so the window closes (asking
        // first about unsaved edits).
        if (editor.direct) {
            closeWindow();
            return;
        }
        var id = editor.id;
        editor.id = 0;
        resetSideTabs();
        if (editor.saved) {
            readNpcs();
        } else {
            session.view = {status: 'ready', what: 'npcs', id: 0};
            render();
        }
        var card = byId('npc-card-' + id);
        if (card) { card.focus(); } else { byId('tab-npcs').focus(); }
    }

    // Paging and search operate on the list, even after the editor redraws.
    function bindList() {
        byId('refresh-button').addEventListener('click', function () { if (!edits.saving) { readNpcs(); } });
        byId('previous-page').addEventListener('click', function () {
            if (edits.saving) { return; }
            npcQuery.offset = Math.max(0, npcQuery.offset - session.store.npcs.pageSize);
            readNpcs();
        });
        byId('next-page').addEventListener('click', function () {
            if (edits.saving) { return; }
            npcQuery.offset += session.store.npcs.pageSize;
            readNpcs();
        });
        byId('profile-filter').addEventListener('change', function (event) {
            if (edits.saving) { return; }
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
                if (session.active && !session.retired && session.page === 'npcs' && !editor.id && !edits.saving) { readNpcs(); }
            }, 350);
        });
    }

    return {bindList, resetQuery, readNpcs, renderNpcs, renderEditor, showEditorTab, closeEditor};
};
