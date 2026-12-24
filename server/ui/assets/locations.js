/**
 * The Locations page: one list of game locations (from the game's Send locations export) and custom locations, with
 * Source, search, hold, type and cleared filters, the game sync state, and a record modal that edits a custom location
 * (name, radius, description, type, parent, promotion to shared, delete) or a game location's overrides (shown name,
 * description, type, hidden from prompts). New custom locations are placed by clicking Skyrim's map or at a roster NPC's
 * newest position. The list follows HerikaServer 47eaae92 ui/home.php "Available Locations"; a record opens in the same
 * donor modal, placed over the content frame, and Close, Cancel or Escape returns focus to its row.
 */
// Old #entity/... bookmarks still open the generic editor (ChimUi.page legacyRedirect), as chim-shell.js does on the other hub pages.
ChimUi.page('locations', ctx => {
    'use strict';
    const root = ctx.root;
    // NAME_MAX matches LocationPlaceInput::MAX_NAME_LENGTH, DESCRIPTION_MAX LocationEditor::MAX_DESCRIPTION.
    const PAGE = 50, NAME_MAX = 80, DESCRIPTION_MAX = 1000, RADIUS_MIN = 256, RADIUS_MAX = 8192, RADIUS_DEFAULT = 1024, MARKER = 'locations-edit';
    // The map image the Background Life page uses (bgl-skyrim-map.png, 1950 x 1625) and the Tamriel coordinates of its
    // edges: x grows to the east (right), y to the north (up, so the image's y is inverted). Same values as roleplay-bgl.js.
    const MAP = {width: 1950, height: 1625, xMin: -225242, xMax: 217068, yMin: -164195, yMax: 204675};
    const SOURCES = {all: 'All', game: 'Game', custom: 'Custom', shared: 'Custom (Shared)', playthrough: 'Custom (This Save)'};
    const KIND_LABEL = {game: 'Game', curated: 'Custom (Shared)', player: 'Custom (This Save)'};
    // Types that make a custom location a Background Life destination and a valid bgl.home (LocationTags::BGL_PLACE_TAGS).
    const BGL_TAGS = ['City', 'Town', 'Home'];
    const NAME_FORBIDDEN = /[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u;
    const cleanName = name => name.replace(/\s+/gu, ' ').trim();
    const escape = ctx.escape;
    // Location IDs stay decimal strings from the server to the URL and back; they are never turned into numbers.
    const isId = value => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value) && BigInt(value) <= 9223372036854775807n;
    const el = {
        sources: [...root.querySelectorAll('[data-location-source]')],
        filters: root.querySelector('[data-location-filters]'),
        clearFilters: root.querySelector('[data-location-clear-filters]'),
        syncSummary: root.querySelector('[data-location-sync-summary]'),
        syncWarning: root.querySelector('[data-location-sync-warning]'),
        scope: root.querySelector('[data-location-scope]'),
        add: root.querySelector('[data-location-add]'),
        refresh: root.querySelector('[data-location-refresh]'),
        listStatus: root.querySelector('[data-location-list-status]'),
        retry: root.querySelector('[data-location-retry]'),
        list: root.querySelector('[data-location-list]'),
        heading: root.querySelector('#locations-list-heading'),
        dialog: root.querySelector('[data-location-dialog]'),
        close: root.querySelector('[data-location-close]'),
        prev: root.querySelector('[data-location-prev]'),
        next: root.querySelector('[data-location-next]'),
        range: root.querySelector('[data-location-range]'),
        editor: root.querySelector('[data-location-editor]'),
    };
    const list = {filters: {source: 'all', q: '', hold: '', tag: '', cleared: ''}, offset: 0, total: 0, items: [], playthroughId: undefined,
        holds: [], tags: [], customTags: [], sync: null, limits: null, loading: false, sequence: 0, controller: null};
    // The open record (or the create form): its saved item, the playthrough it was read with, the draft and what blocks a save.
    let record = null, detailSequence = 0, detailController = null, disposed = false;

    const focusRests = control => [control, document.body, null].includes(document.activeElement);
    // Only writes carry the X-Chim-Request marker. data-api-base is the shared /api/v1/edit base of the library pages.
    const api = (path, options = {}) => ctx.api.json(ctx.url.edit('/locations' + path), {...options, purpose: options.body !== undefined ? MARKER : undefined});
    const describe = error => ({
        stale_revision: 'This location was changed elsewhere since you opened it.',
        inactive_playthrough: 'The save this location was opened with is no longer the current one, or no save is active.',
        name_taken: 'This name is already used by another custom location.',
        place_limit: 'The limit of custom locations of this kind is reached. Delete one first.',
        no_map_position: 'That point is on no map the location catalog knows yet. Send locations from the game first, or pick an NPC with a tracked position.',
        unknown_parent: 'The chosen parent is not a game location any more.',
        unknown_tag: 'One of the types is not known to the server.',
        invalid_kind: 'A shared custom location cannot be moved back into one save.',
        invalid_origin: 'The server refused a request it could not confirm came from this page.',
        forbidden: 'Locations can be changed only from a browser on the server machine (localhost) or by a user the web server has logged in.',
        not_found: 'This location is not visible in the current scope any more.',
        unknown_location: 'This location is not visible in the current scope any more.',
    }[error.code] || error.message);
    const editable = item => item !== null && typeof item.revision === 'string';
    const isCustom = item => item.kind === 'curated' || item.kind === 'player';
    const tagsText = tags => tags.length ? tags.join(', ') : '—';
    const when = iso => {
        const date = new Date(iso);
        if (Number.isNaN(date.getTime())) return iso;
        return date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'});
    };

    // Keeps the source, filters, page and open record in the address, so reload and Back return to the same view.
    const writeUrl = () => {
        const url = new URL(window.location.href);
        const set = (key, value) => { if (value) url.searchParams.set(key, value); else url.searchParams.delete(key); };
        url.searchParams.delete('location_kind');
        set('location_source', list.filters.source === 'all' ? '' : list.filters.source);
        for (const key of ['q', 'hold', 'tag', 'cleared']) set('location_' + key, list.filters[key]);
        set('location_offset', list.offset > 0 ? String(list.offset) : '');
        set('location', record && record.id ? record.id : '');
        window.history.replaceState(window.history.state, '', url);
    };

    const paintSync = () => {
        const sync = list.sync;
        if (!sync) return;
        const count = sync.game_locations === 1 ? '1 game location' : sync.game_locations + ' game locations';
        // With nothing synced yet, the warning below says it once; the summary line stays empty.
        if (sync.last_full_export_at) el.syncSummary.textContent = `${count} · last full sync ${when(sync.last_full_export_at)}.`;
        else if (sync.game_locations > 0) el.syncSummary.textContent = `${count} · no full sync recorded yet.`;
        else el.syncSummary.textContent = '';
        const warning = {
            empty: 'No game locations yet. CHIM sends them automatically after a save loads; you can also press Send Locations in the Utilities window in game.',
            never_exported: 'No full sync has finished yet, so some game locations may be missing. CHIM resyncs automatically after a save loads, or press Send Locations in the Utilities window.',
            load_order_changed: 'Load order changed — resync needed. CHIM resyncs automatically after a save loads, or press Send Locations in the Utilities window.',
        }[sync.reason];
        el.syncWarning.hidden = !warning;
        el.syncWarning.textContent = warning || '';
    };
    const paintScope = () => {
        const source = list.filters.source;
        el.heading.textContent = ['custom', 'shared', 'playthrough'].includes(source) ? 'Custom locations' : (source === 'game' ? 'Game locations' : 'All locations');
        el.scope.textContent = source !== 'game' && list.playthroughId === null
            ? 'No save is active: custom locations of a save are not listed, and custom locations cannot be changed until one is.'
            : '';
    };
    const paintControls = () => {
        el.prev.disabled = list.loading || list.offset === 0;
        el.next.disabled = list.loading || list.offset + PAGE >= list.total;
        el.refresh.disabled = list.loading;
        el.retry.disabled = list.loading;
        el.add.disabled = list.playthroughId === null;
        el.add.title = list.playthroughId === null ? 'Load a save first: custom locations are created for the active save.' : '';
        const source = list.filters.source;
        for (const button of el.sources) {
            const chosen = button.dataset.locationSource === source;
            button.classList.toggle('active', chosen);
            button.setAttribute('aria-pressed', String(chosen));
        }
        const form = el.filters;
        form.elements.q.value = list.filters.q;
        fillSelect(form.elements.hold, 'Any hold', list.holds.map(hold => [hold.location_id, hold.name]), list.filters.hold);
        fillSelect(form.elements.tag, 'Any type', list.tags.map(tag => [tag, tag]), list.filters.tag);
        form.elements.cleared.value = list.filters.cleared;
    };
    // Refills a filter select, keeping a chosen value that is not (or no longer) among the choices.
    const fillSelect = (select, anyLabel, choices, value) => {
        const known = choices.some(([key]) => key === value);
        select.innerHTML = `<option value="">${escape(anyLabel)}</option>`
            + choices.map(([key, label]) => `<option value="${escape(key)}">${escape(label)}</option>`).join('')
            + (value && !known ? `<option value="${escape(value)}">${escape(value)}</option>` : '');
        select.value = value;
    };
    const markSelected = () => {
        for (const button of el.list.querySelectorAll('[data-location-id]')) {
            const row = button.closest('tr');
            const chosen = record !== null && button.dataset.locationId === record.id;
            row.toggleAttribute('aria-current', chosen);
            if (chosen) row.setAttribute('aria-current', 'true');
        }
    };
    const badges = item => (item.overridden ? ' <span class="locations-badge locations-badge-override" title="Has overrides from this page">Edited</span>' : '')
        + (item.hidden ? ' <span class="locations-badge locations-badge-hidden" title="Left out of prompts">Hidden</span>' : '');
    // The game's own map icon (drawn from the player's map.swf) when the location's map marker has one, else
    // CHIM's glyph for that icon type, else the glyph its location types give.
    const iconHtml = item => {
        const icons = window.ChimPlaceIcons;
        const kind = (Number.isInteger(item.map_icon) && icons.kindOfMarker(item.map_icon)) || icons.kindOf(item.tags.map(tag => tag.toLowerCase()));
        const game = Number.isInteger(item.map_icon) ? icons.gameIconHtml(item.map_icon, 22, kind.label) : null;
        return `<span class="locations-icon" title="${escape(kind.label)}">${game ?? icons.svgHtml(kind)}</span>`;
    };
    // Where a location sits, so same-named places read apart (as NPCs are told it): the interior of a same-named
    // place, or the place it is in. A parent that is the hold says nothing the Hold column does not.
    const whereText = item => {
        const parent = item.parent;
        if (!parent || (item.hold && item.hold.location_id === parent.location_id)) return '';
        return parent.name.trim().toLowerCase() === item.name.trim().toLowerCase() ? 'Inside ' + parent.name : 'In ' + parent.name;
    };
    const paintList = () => {
        const focused = document.activeElement?.closest?.('[data-location-id]')?.dataset.locationId;
        el.list.innerHTML = list.items.map(item => {
            const cleared = item.cleared === null ? '—' : (item.cleared ? 'Yes' : 'No');
            const where = whereText(item);
            const renamed = (where ? `<small class="locations-muted">${escape(where)}</small>` : '')
                + (item.kind === 'game' && item.game_name !== item.name ? `<small class="locations-muted">Game name: ${escape(item.game_name)}</small>` : '');
            return `<tr><td>${iconHtml(item)}<button type="button" class="location-open" data-location-id="${escape(item.location_id)}">${escape(item.name)}</button>${badges(item)}${renamed}</td>`
                + `<td><span class="locations-badge locations-badge-${escape(item.kind)}">${escape(KIND_LABEL[item.kind] || item.kind)}</span></td>`
                + `<td>${escape(item.hold ? item.hold.name : '—')}</td><td>${escape(tagsText(item.tags))}</td><td>${escape(cleared)}</td></tr>`;
        }).join('');
        markSelected();
        el.range.textContent = list.items.length ? (list.offset + 1) + '–' + (list.offset + list.items.length) + ' of ' + list.total : '';
        if (focused !== undefined) el.list.querySelector('[data-location-id="' + focused + '"]')?.focus();
    };
    const emptyText = () => {
        const filtered = list.filters.q || list.filters.hold || list.filters.tag || list.filters.cleared;
        if (filtered) return 'No location matches these filters.';
        return {
            game: 'No game locations yet. They arrive with the game\'s location sync.',
            shared: 'No shared custom locations yet. Use Add Custom Location, or Save this place in the game.',
            playthrough: list.playthroughId === null ? 'No save is active, so there are no custom locations of a save to show.' : 'No custom locations in this save yet. Use Add Custom Location, or Save this place in the game.',
            custom: 'No custom locations yet. Use Add Custom Location, or Save this place in the game.',
        }[list.filters.source] || (list.sync?.reason === 'empty' ? 'No custom locations either. Use Add Custom Location to add one.' : 'No locations yet.');
    };

    // Loads one page with the current filters; an answer for an older request is dropped.
    const loadList = async (offset, trigger = null) => {
        if (disposed) return;
        const generation = ++list.sequence;
        list.controller?.abort(); list.controller = new AbortController();
        const held = trigger !== null && document.activeElement === trigger;
        list.loading = true; el.retry.hidden = true; paintControls();
        el.listStatus.textContent = 'Loading locations…';
        try {
            const query = new URLSearchParams({source: list.filters.source, limit: String(PAGE), offset: String(offset)});
            for (const key of ['q', 'hold', 'tag', 'cleared']) if (list.filters[key]) query.set(key, list.filters[key]);
            const value = await api('?' + query, {signal: list.controller.signal});
            if (disposed || generation !== list.sequence) return;
            if (!Number.isSafeInteger(value.total) || value.total < 0 || !Array.isArray(value.items) || !Array.isArray(value.holds) || !Array.isArray(value.tags)
                || value.items.some(item => !item || !isId(item.location_id) || typeof item.name !== 'string' || !Array.isArray(item.tags))) {
                throw new Error('The location page could not be verified. No partial page is shown.');
            }
            Object.assign(list, {offset, total: value.total, items: value.items, playthroughId: value.playthrough_id ?? null, holds: value.holds,
                tags: value.tags, customTags: Array.isArray(value.custom_tags) ? value.custom_tags : [], sync: value.sync || null, limits: value.limits || null});
            paintList(); paintScope(); paintSync(); writeUrl();
            if (value.total === 0) el.listStatus.textContent = emptyText();
            else if (value.items.length === 0) el.listStatus.textContent = 'This page is past the end of the list, which now has ' + value.total + ' locations. Use Previous.';
            else el.listStatus.textContent = 'Showing ' + el.range.textContent + ' locations.';
        } catch (error) {
            if (disposed || generation !== list.sequence || error.name === 'AbortError') return;
            el.listStatus.textContent = describe(error) + (list.items.length ? ' The page shown is from the earlier read.' : '');
            el.retry.hidden = false;
        } finally {
            if (!disposed && generation === list.sequence) {
                list.loading = false; paintControls();
                if (held && focusRests(trigger)) (trigger.disabled || trigger.hidden ? (el.retry.hidden ? el.listStatus : el.retry) : trigger).focus();
            }
        }
    };
    const applyFilters = (changes, trigger = null) => {
        Object.assign(list.filters, changes);
        list.offset = 0;
        paintControls(); paintScope();
        loadList(0, trigger);
    };

    // ---------- Record modal ----------
    const fitFrame = () => {
        // Over the content frame, but never taller than the window, so the form scrolls inside and its footer stays in view.
        const box = (root.closest('#main-content') || document.documentElement).getBoundingClientRect();
        let top = Math.max(0, box.top), height = Math.min(window.innerHeight, box.bottom) - top;
        if (height < 320) { top = 0; height = window.innerHeight; }
        Object.assign(el.dialog.style, {top: top + 'px', left: box.left + 'px', width: box.width + 'px', height: height + 'px'});
    };
    window.addEventListener('resize', () => { if (el.dialog.open) fitFrame(); });
    const openDialog = () => {
        if (el.dialog.open) return;
        fitFrame();
        el.dialog.showModal();
        el.dialog.scrollTop = 0;
        el.editor.querySelector('#locations-editor-heading')?.focus();
    };
    const editorStatus = text => {
        const status = el.editor.querySelector('[data-location-editor-status]');
        if (status && text !== undefined) status.textContent = text;
        return status;
    };
    // The draft of the open form, read from its fields.
    const readDraft = form => {
        const draft = {};
        for (const field of ['name', 'radius', 'description', 'parent', 'kind', 'where', 'x', 'y', 'npc']) if (form.elements[field]) draft[field] = form.elements[field].value;
        draft.tags = [...form.querySelectorAll('input[name="tags"]:checked')].map(input => input.value);
        if (form.elements.hidden) draft.hidden = form.elements.hidden.checked;
        return draft;
    };
    // Tags are a set: the same tags in another order are no change (the game keeps its keyword order, the chips their own).
    const sameTags = (a, b) => a.length === b.length && [...a].sort().every((tag, index) => tag === [...b].sort()[index]);
    const dirty = () => {
        if (record === null || record.form === null) return false;
        const form = el.editor.querySelector('[data-location-form]');
        if (!form) return false;
        const draft = readDraft(form);
        if (record.creating) return draft.name.trim() !== '' || draft.description.trim() !== '' || draft.tags.length > 0;
        const item = record.item;
        if (item.kind === 'game') {
            return draft.name.trim() !== (item.name === item.game_name ? '' : item.name) || draft.description !== (item.description || '')
                || !sameTags(draft.tags, item.tags) || draft.hidden !== item.hidden;
        }
        return draft.name !== item.name || Number(draft.radius) !== item.radius || draft.description !== (item.description || '')
            || !sameTags(draft.tags, item.tags) || draft.parent !== (item.parent ? item.parent.location_id : '');
    };
    // The eight custom types as checkboxes, in their own order, then any other type the record already has (such as a game
    // location's Draugr Crypt), so none is lost on save.
    const tagChoices = selected => {
        const all = [...new Set([...list.customTags, ...selected])];
        return `<fieldset class="locations-tags"><legend>Type:</legend><small>Background Life sends NPCs to custom locations typed ${BGL_TAGS.join(', ')} and accepts them as bgl.home.</small><div>`
            + all.map(tag => `<label><input type="checkbox" name="tags" value="${escape(tag)}"${selected.includes(tag) ? ' checked' : ''}> ${escape(tag)}</label>`).join('')
            + '</div></fieldset>';
    };
    const descriptionField = value => `<label for="location-description">Description:</label>
        <small id="location-description-hint">Up to ${DESCRIPTION_MAX} characters. NPCs read it in the scene when the player is here.</small>
        <textarea id="location-description" name="description" rows="4" maxlength="${DESCRIPTION_MAX}" aria-describedby="location-description-hint">${escape(value || '')}</textarea>`;
    const parentField = item => {
        const current = item && item.parent ? `<option value="${escape(item.parent.location_id)}" selected>${escape(item.parent.name)}</option>` : '';
        return `<label for="location-parent">Parent location (sets the hold):</label>
            <small id="location-parent-hint">${item ? 'A game location this place belongs to.' : 'Leave empty to use the nearest game location (or its hold).'} Find one by name, then pick it.</small>
            <div class="locations-parent-row"><input type="search" data-parent-search aria-label="Find a parent location by name" placeholder="Find a game location…" maxlength="80"><button type="button" data-parent-find>Find</button></div>
            <select id="location-parent" name="parent" aria-describedby="location-parent-hint"><option value=""${current ? '' : ' selected'}>${item ? 'No parent' : 'Nearest game location'}</option>${current}</select>`;
    };
    // The shared dialog title row: the heading the dialog is labelled by, and one × that closes like Cancel.
    const editorHead = html => `<div class="chim-dialog-head"><h3 id="locations-editor-heading" tabindex="-1">${html}</h3><button type="button" class="chim-dialog-close" aria-label="Close" data-location-cancel>&times;</button></div>`;
    const footer = buttons => `<div class="locations-block" data-location-block hidden><p role="alert" data-location-block-text></p><button type="button" data-location-reload>Reload saved values</button></div>
        <p data-location-editor-status role="status" tabindex="-1"></p><div class="modal-footer chim-dialog-foot"><button type="button" class="btn-cancel" data-location-cancel>Cancel</button>${buttons}</div>`;
    const factsTable = facts => '<table class="locations-facts"><tbody>' + facts.map(([key, value]) => `<tr><th scope="row">${escape(key)}</th><td>${escape(value)}</td></tr>`).join('') + '</tbody></table>';
    const positionText = item => item.position ? `${item.position.x}, ${item.position.y} (${item.position.source === 'manual' ? 'placed by hand' : item.position.source.replace(/_/g, ' ')})` : 'none';

    const renderEditor = () => {
        if (record === null) {
            el.editor.innerHTML = editorHead('No location selected') + '<p data-location-editor-status role="status" tabindex="-1"></p>';
            return;
        }
        if (record.creating) { renderCreate(); return; }
        const item = record.item;
        if (item === null) {
            el.editor.innerHTML = `${editorHead('Location ID ' + escape(record.id))}
                <p data-location-editor-status role="status" tabindex="-1">${escape(record.loading ? 'Opening location ' + record.id + '…' : record.loadError)}</p>
                <div class="modal-footer chim-dialog-foot"><button type="button" data-location-open-again${record.loading ? ' hidden' : ''}>Retry opening this location</button><button type="button" class="btn-cancel" data-location-cancel>Close</button></div>`;
            record.form = null;
            return;
        }
        const facts = [['Source', KIND_LABEL[item.kind] || item.kind], ['Location ID', item.location_id]];
        if (item.kind === 'game') facts.push(['Game name', item.game_name], ['Plugin', item.plugin], ['Local FormID', item.baseid], ['Editor ID', item.editor_id || '—'], ['Game types', tagsText(item.game_tags || [])]);
        else facts.push(['Radius', item.radius + ' game units']);
        facts.push(['Parent', item.parent ? item.parent.name : '—'], ['Hold', item.hold ? item.hold.name : '—'], ['Cleared', item.cleared === null ? 'not observed' : (item.cleared ? 'yes' : 'no')], ['Map position', positionText(item)]);
        const head = `${editorHead(escape(item.name))}<p><span class="locations-badge locations-badge-${escape(item.kind)}">${escape(KIND_LABEL[item.kind] || item.kind)}</span>${badges(item)}</p>`;
        if (!editable(item)) {
            el.editor.innerHTML = head + factsTable(facts) + `<p class="hint">No save is active, so custom locations are read-only. Load a save to edit this location.</p>
                <p data-location-editor-status role="status" tabindex="-1"></p><div class="modal-footer chim-dialog-foot"><button type="button" class="btn-cancel" data-location-cancel>Close</button></div>`;
            record.form = null;
            return;
        }
        let form;
        if (item.kind === 'game') {
            form = `<form class="locations-form" data-location-form novalidate aria-labelledby="locations-editor-heading">
                <p class="hint">The game's own data is never changed here. These overrides are kept apart and survive every resync.</p>
                <label for="location-name">Shown name:</label>
                <small id="location-name-hint">Leave empty to use the game's name (${escape(item.game_name)}). Up to ${NAME_MAX} characters.</small>
                <input id="location-name" name="name" type="text" autocomplete="off" spellcheck="false" aria-describedby="location-name-hint location-name-error">
                <p class="locations-field-error" id="location-name-error" data-error="name"></p>
                ${descriptionField(item.description)}
                ${tagChoices(item.tags)}
                <label class="locations-check"><input type="checkbox" name="hidden"${item.hidden ? ' checked' : ''}> Hide from prompts</label>
                <small>A hidden location is not named in scenes, is never "near" or "at" anything, and Background Life does not send NPCs there.</small>
                ${footer('<button type="submit" class="btn-save" data-location-save>Save Overrides</button><button type="button" data-location-reset>Use Game Values</button>')}
            </form>`;
        } else {
            const promote = item.kind === 'player' ? '<button type="button" data-location-promote title="Every save will see this location">Share With All Saves</button>' : '';
            form = `<form class="locations-form" data-location-form novalidate aria-labelledby="locations-editor-heading">
                <label for="location-name">Name</label>
                <small id="location-name-hint">Up to ${NAME_MAX} characters. Must not be a name another custom location already uses. <span data-name-count></span></small>
                <input id="location-name" name="name" type="text" autocomplete="off" spellcheck="false" required aria-describedby="location-name-hint location-name-error">
                <p class="locations-field-error" id="location-name-error" data-error="name"></p>
                <label for="location-radius">Radius In Game Units</label>
                <small id="location-radius-hint">From ${RADIUS_MIN} to ${RADIUS_MAX}. The location covers this distance around its centre.</small>
                <input id="location-radius" name="radius" type="number" inputmode="decimal" min="${RADIUS_MIN}" max="${RADIUS_MAX}" step="any" required aria-describedby="location-radius-hint location-radius-error">
                <p class="locations-field-error" id="location-radius-error" data-error="radius"></p>
                ${descriptionField(item.description)}
                ${tagChoices(item.tags)}
                ${parentField(item)}
                ${footer('<button type="submit" class="btn-save" data-location-save>Save changes</button>' + promote + '<button type="button" class="danger" data-location-delete>Delete</button>')}
            </form>`;
        }
        el.editor.innerHTML = head + factsTable(facts) + form;
        const element = el.editor.querySelector('[data-location-form]');
        element.elements.name.value = item.kind === 'game' ? (item.name === item.game_name ? '' : item.name) : item.name;
        if (element.elements.radius) element.elements.radius.value = String(item.radius);
        record.form = true;
        refreshEditor();
    };

    const renderCreate = () => {
        const shared = record.draftKind === 'curated';
        el.editor.innerHTML = `${editorHead('Add Custom Location')}
            <form class="locations-form" data-location-form novalidate aria-labelledby="locations-editor-heading">
            <fieldset class="locations-choice"><legend>Who Sees It</legend>
                <label><input type="radio" name="kind" value="player"${shared ? '' : ' checked'}> This save only</label>
                <label><input type="radio" name="kind" value="curated"${shared ? ' checked' : ''}> Every save (shared)</label></fieldset>
            <label for="location-name">Name</label>
            <small id="location-name-hint">Up to ${NAME_MAX} characters, not used by another custom location. <span data-name-count></span></small>
            <input id="location-name" name="name" type="text" autocomplete="off" spellcheck="false" required aria-describedby="location-name-hint location-name-error">
            <p class="locations-field-error" id="location-name-error" data-error="name"></p>
            <label for="location-radius">Radius In Game Units</label>
            <small id="location-radius-hint">From ${RADIUS_MIN} to ${RADIUS_MAX}. About 1024 covers a camp or a house and its yard.</small>
            <input id="location-radius" name="radius" type="number" inputmode="decimal" min="${RADIUS_MIN}" max="${RADIUS_MAX}" step="any" required value="${RADIUS_DEFAULT}" aria-describedby="location-radius-hint location-radius-error">
            <p class="locations-field-error" id="location-radius-error" data-error="radius"></p>
            <fieldset class="locations-choice"><legend>Where It Is</legend>
                <label><input type="radio" name="where" value="map" checked> A point on the map</label>
                <label><input type="radio" name="where" value="npc"> Where an NPC is now</label></fieldset>
            <div data-where="map">
                <small>Click the map to place the centre. Drag or scroll inside the frame to move around.</small>
                <div class="locations-map-frame" tabindex="0" role="region" aria-label="Map of Skyrim: click to place the location">
                    <div class="locations-map" data-location-map style="aspect-ratio:${MAP.width} / ${MAP.height}"><img src="${escape(root.dataset.uiBase + '/assets/bgl-skyrim-map.png')}" width="${MAP.width}" height="${MAP.height}" alt="Map of Skyrim" draggable="false"><span class="locations-map-pin" data-location-pin hidden aria-hidden="true"></span></div>
                </div>
                <div class="locations-xy"><label>X <input name="x" type="number" step="any" inputmode="decimal" aria-label="Map X (east)"></label><label>Y <input name="y" type="number" step="any" inputmode="decimal" aria-label="Map Y (north)"></label></div>
                <p class="locations-field-error" data-error="where"></p>
            </div>
            <div data-where="npc" hidden>
                <label for="location-npc">NPC:</label>
                <small id="location-npc-hint">Background Life roster NPCs with a tracked position on a map; the newest position is used.</small>
                <select id="location-npc" name="npc" aria-describedby="location-npc-hint"><option value="">Loading NPCs…</option></select>
                <p class="locations-field-error" data-error="npc"></p>
            </div>
            ${descriptionField('')}
            ${tagChoices([])}
            ${parentField(null)}
            <p data-location-editor-status role="status" tabindex="-1"></p>
            <div class="modal-footer chim-dialog-foot"><button type="button" class="btn-cancel" data-location-cancel>Cancel</button><button type="submit" class="btn-save" data-location-save>Add location</button></div>
            </form>`;
        record.form = true;
        refreshEditor();
    };

    const draftErrors = () => {
        const form = el.editor.querySelector('[data-location-form]');
        const errors = {};
        if (!form) return errors;
        const draft = readDraft(form);
        const custom = record.creating || isCustom(record.item);
        const name = draft.name;
        if (NAME_FORBIDDEN.test(name)) errors.name = 'Remove line breaks, tabs and other control characters.';
        else if (custom && cleanName(name) === '') errors.name = 'Enter a name.';
        else if ([...cleanName(name)].length > NAME_MAX) errors.name = 'Use at most ' + NAME_MAX + ' characters.';
        else if (record.nameTaken !== null && name === record.nameTaken) errors.name = 'This name is already used by another custom location. Choose a different one.';
        if (custom) {
            const radius = String(draft.radius).trim();
            if (radius === '' || !Number.isFinite(Number(radius))) errors.radius = 'Enter the radius as a number of game units.';
            else if (Number(radius) < RADIUS_MIN || Number(radius) > RADIUS_MAX) errors.radius = 'Use a radius from ' + RADIUS_MIN + ' to ' + RADIUS_MAX + '.';
        }
        if (record.creating) {
            if (draft.where === 'map' && (draft.x === '' || draft.y === '' || !Number.isFinite(Number(draft.x)) || !Number.isFinite(Number(draft.y)))) errors.where = 'Click the map, or type X and Y.';
            if (draft.where === 'npc' && !isId(draft.npc)) errors.npc = 'Choose an NPC.';
        }
        return errors;
    };
    const refreshEditor = () => {
        if (record === null || !record.form) return;
        const form = el.editor.querySelector('[data-location-form]');
        if (!form) return;
        const busy = record.saving || record.reading, errors = draftErrors();
        for (const node of form.querySelectorAll('[data-error]')) {
            const field = node.dataset.error;
            const message = record.touched || dirty() ? errors[field] || '' : '';
            node.textContent = message;
            form.elements[field]?.setAttribute?.('aria-invalid', String(message !== ''));
        }
        for (const field of form.querySelectorAll('input, textarea, select')) field.disabled = busy;
        const count = form.querySelector('[data-name-count]');
        if (count) count.textContent = '(' + [...cleanName(form.elements.name.value)].length + ' / ' + NAME_MAX + ')';
        if (record.creating) {
            const where = form.elements.where.value;
            form.querySelector('[data-where="map"]').hidden = where !== 'map';
            form.querySelector('[data-where="npc"]').hidden = where !== 'npc';
            paintPin(form);
        }
        const block = form.querySelector('[data-location-block]');
        if (block) {
            const blockText = {
                conflict: 'This location was changed elsewhere since you opened it. Your draft is kept and has not been saved. Reload the saved values to continue; this discards your draft.',
                scope: 'The current save changed, so the server refused this change. Your draft is kept. Reload the saved values to continue; this discards your draft.',
                missing: 'This location is not visible in the current scope any more. Your draft is kept and was not saved. Reload the saved values to check again.',
                unknown: 'The outcome of the last change is unknown: it may or may not have been stored. Your draft is kept and nothing is retried. Reload the saved values to check.',
            }[record.blocked];
            block.hidden = !blockText;
            if (blockText) block.querySelector('[data-location-block-text]').textContent = blockText;
            block.querySelector('[data-location-reload]').disabled = busy;
        }
        for (const button of form.querySelectorAll('.modal-footer button:not([data-location-cancel])')) button.disabled = busy || (record.blocked !== null && !button.hasAttribute('data-location-reload'));
    };

    // ---------- Map picking ----------
    const mapToPercent = (x, y) => ({left: (x - MAP.xMin) / (MAP.xMax - MAP.xMin) * 100, top: (MAP.yMax - y) / (MAP.yMax - MAP.yMin) * 100});
    const paintPin = form => {
        const pin = form.querySelector('[data-location-pin]');
        if (!pin) return;
        const x = Number(form.elements.x.value), y = Number(form.elements.y.value);
        const valid = form.elements.x.value !== '' && form.elements.y.value !== '' && Number.isFinite(x) && Number.isFinite(y);
        const point = valid ? mapToPercent(x, y) : null;
        pin.hidden = !point || point.left < 0 || point.left > 100 || point.top < 0 || point.top > 100;
        if (!pin.hidden) Object.assign(pin.style, {left: point.left.toFixed(3) + '%', top: point.top.toFixed(3) + '%'});
    };
    const pickOnMap = event => {
        const map = event.target.closest('[data-location-map]');
        if (!map || record === null || !record.creating || record.saving) return;
        const box = map.getBoundingClientRect();
        const fx = (event.clientX - box.left) / box.width, fy = (event.clientY - box.top) / box.height;
        if (fx < 0 || fx > 1 || fy < 0 || fy > 1) return;
        const form = el.editor.querySelector('[data-location-form]');
        form.elements.x.value = String(Math.round(MAP.xMin + fx * (MAP.xMax - MAP.xMin)));
        form.elements.y.value = String(Math.round(MAP.yMax - fy * (MAP.yMax - MAP.yMin)));
        refreshEditor();
        editorStatus('Centre placed at ' + form.elements.x.value + ', ' + form.elements.y.value + '.');
    };
    const loadNpcs = async () => {
        const form = el.editor.querySelector('[data-location-form]');
        const select = form?.elements.npc;
        if (!select || record.npcsLoaded) return;
        record.npcsLoaded = true;
        try {
            const value = await api('/npcs', {signal: detailController?.signal});
            if (disposed || !el.editor.contains(select)) return;
            const npcs = Array.isArray(value.npcs) ? value.npcs.filter(npc => isId(npc.character_id) && typeof npc.name === 'string') : [];
            select.innerHTML = npcs.length
                ? '<option value="">Choose an NPC</option>' + npcs.map(npc => `<option value="${escape(npc.character_id)}">${escape(npc.name)}</option>`).join('')
                : '<option value="">No NPC with a tracked position</option>';
        } catch (error) {
            if (error.name === 'AbortError' || disposed) return;
            record.npcsLoaded = false;
            select.innerHTML = '<option value="">NPCs could not be read</option>';
            editorStatus(describe(error));
        }
    };
    // Fills the parent select with game locations whose name matches the search text; the chosen parent stays.
    const findParent = async () => {
        const form = el.editor.querySelector('[data-location-form]');
        const text = form?.querySelector('[data-parent-search]')?.value.trim() || '';
        if (!form || text === '') { editorStatus('Type part of a game location name first.'); return; }
        editorStatus('Searching game locations…');
        try {
            const value = await api('?' + new URLSearchParams({source: 'game', q: text, limit: '25'}), {signal: detailController?.signal});
            if (disposed || !el.editor.contains(form)) return;
            const select = form.elements.parent, chosen = select.value, keep = select.options[select.selectedIndex];
            const found = (Array.isArray(value.items) ? value.items : []).filter(item => isId(item.location_id) && item.location_id !== record.id);
            select.innerHTML = select.options[0].outerHTML + found.map(item => `<option value="${escape(item.location_id)}">${escape(item.name)}${item.hold && item.hold.location_id !== item.location_id ? ' (' + escape(item.hold.name) + ')' : ''}</option>`).join('');
            if (chosen && !found.some(item => item.location_id === chosen) && keep) select.append(keep);
            select.value = chosen;
            editorStatus(found.length ? found.length + ' game locations found; pick one in the list.' : 'No game location matches.');
        } catch (error) {
            if (error.name === 'AbortError' || disposed) return;
            editorStatus(describe(error));
        }
    };

    // ---------- Open, close, save ----------
    const closeRecord = () => {
        if (record === null) { if (el.dialog.open) el.dialog.close(); return; }
        if (record.saving) { editorStatus('Wait for the change to finish before closing.'); return; }
        if (dirty() && !window.confirm('Discard your unsaved changes?')) return;
        const id = record.id;
        detailSequence++; detailController?.abort();
        record = null;
        markSelected(); writeUrl(); renderEditor();
        if (el.dialog.open) el.dialog.close();
        ((id && el.list.querySelector('[data-location-id="' + id + '"]')) || el.listStatus).focus();
    };
    el.dialog.addEventListener('cancel', event => { event.preventDefault(); closeRecord(); });
    el.dialog.addEventListener('click', event => { if (event.target === el.dialog) closeRecord(); });
    el.close.addEventListener('click', closeRecord);

    const newRecord = fields => ({id: null, item: null, playthroughId: undefined, form: null, creating: false, loading: false, reading: false, saving: false,
        blocked: null, nameTaken: null, touched: false, loadError: '', npcsLoaded: false, draftKind: 'player', ...fields});
    const readRecord = async (id, signal) => {
        const value = await api('/' + encodeURIComponent(id), {signal});
        if (!value.item || value.item.location_id !== id || typeof value.item.name !== 'string') throw new Error('The saved location could not be verified.');
        return value;
    };
    const adopt = value => {
        Object.assign(record, {item: value.item, playthroughId: value.playthrough_id ?? null, loading: false, reading: false, blocked: null, nameTaken: null, touched: false, loadError: ''});
        const index = list.items.findIndex(item => item.location_id === record.id);
        if (index >= 0) { list.items[index] = value.item; paintList(); }
        renderEditor();
    };
    const select = async id => {
        if (disposed) return;
        if (record?.saving) { editorStatus('Wait for the change to finish before opening another location.'); return; }
        if (record !== null && record.id === id && (record.item !== null || record.loading)) return;
        if (dirty() && !window.confirm('Discard your unsaved changes?')) return;
        const generation = ++detailSequence;
        detailController?.abort(); detailController = new AbortController();
        record = newRecord({id, loading: true});
        markSelected(); writeUrl(); renderEditor(); openDialog();
        try {
            const value = await readRecord(id, detailController.signal);
            if (disposed || generation !== detailSequence) return;
            const lead = el.dialog.contains(document.activeElement) || focusRests(null);
            adopt(value);
            editorStatus('Opened ' + (editable(value.item) ? 'for editing.' : 'read-only.'));
            if (lead) el.editor.querySelector('#locations-editor-heading')?.focus();
        } catch (error) {
            if (disposed || generation !== detailSequence || error.name === 'AbortError') return;
            record.loading = false; record.loadError = describe(error) + ' Nothing was changed.';
            renderEditor();
        }
    };
    const startCreate = () => {
        if (disposed || list.playthroughId === null) return;
        if (record?.saving) return;
        if (dirty() && !window.confirm('Discard your unsaved changes?')) return;
        detailSequence++; detailController?.abort(); detailController = new AbortController();
        record = newRecord({creating: true, playthroughId: list.playthroughId, draftKind: list.filters.source === 'shared' ? 'curated' : 'player'});
        markSelected(); writeUrl(); renderEditor(); openDialog();
        el.editor.querySelector('#location-name')?.focus();
    };
    const reloadSaved = async button => {
        if (disposed || record === null || record.item === null || record.saving || record.reading) return;
        if (dirty() && !window.confirm('Discard your draft and load the saved values?')) return;
        const current = record, generation = ++detailSequence;
        detailController?.abort(); detailController = new AbortController();
        current.reading = true; refreshEditor(); editorStatus('Reading the saved values…');
        try {
            const value = await readRecord(current.id, detailController.signal);
            if (disposed || generation !== detailSequence || record !== current) return;
            adopt(value);
            editorStatus('Saved values loaded. Your draft was discarded.');
        } catch (error) {
            if (disposed || generation !== detailSequence || record !== current || error.name === 'AbortError') return;
            current.reading = false; refreshEditor();
            editorStatus(describe(error) + ' Your draft is kept.');
            if (focusRests(button)) button.focus();
        }
    };
    // Turns a refused or unknown write into the blocked state or a field error; the draft is always kept.
    const refuse = (current, error) => {
        if (error.code === 'stale_revision') current.blocked = 'conflict';
        else if (error.code === 'inactive_playthrough') current.blocked = current.creating ? null : 'scope';
        else if (error.code === 'unknown_location' || error.status === 404) current.blocked = 'missing';
        else if (error.code === 'name_taken') current.nameTaken = el.editor.querySelector('[data-location-form]')?.elements.name.value ?? null;
        else if (error.unknown && !current.creating) current.blocked = 'unknown';
        refreshEditor();
        editorStatus(current.blocked === 'unknown' ? 'Outcome unknown. Your draft is kept.' : describe(error) + ' Nothing was changed; your draft is kept.');
    };
    // Sends one write and, on success, shows the saved location (or closes after a delete) and reloads the list.
    const send = async (method, path, body, success) => {
        const current = record;
        current.saving = true; refreshEditor(); editorStatus('Saving…');
        try {
            const value = await api(path, {method, body});
            if (disposed || record !== current) return;
            current.saving = false;
            await success(value);
            loadList(list.offset);
        } catch (error) {
            if (disposed || record !== current) return;
            current.saving = false;
            refuse(current, error);
        }
    };
    const save = () => {
        if (disposed || record === null || record.saving || record.reading || record.blocked !== null) return;
        const form = el.editor.querySelector('[data-location-form]');
        record.touched = true;
        const errors = draftErrors();
        refreshEditor();
        const first = Object.keys(errors)[0];
        if (first) {
            editorStatus('Nothing was saved. Correct the marked field first.');
            (form.elements[first] || form.querySelector('[data-error="' + first + '"]'))?.focus?.();
            return;
        }
        const draft = readDraft(form);
        const description = draft.description.trim() === '' ? null : draft.description;
        if (record.creating) {
            const position = draft.where === 'npc' ? {source: 'npc', character_id: draft.npc} : {source: 'map', x: Number(draft.x), y: Number(draft.y)};
            const body = {playthrough_id: record.playthroughId, kind: draft.kind, name: draft.name, radius: Number(draft.radius), position, description, tags: draft.tags,
                parent_location_id: draft.parent === '' ? null : draft.parent};
            send('POST', '', body, async value => {
                if (!value.item || !isId(value.item.location_id)) throw Object.assign(new Error('The answer could not be verified.'), {unknown: true});
                record = newRecord({id: value.item.location_id});
                adopt(value);
                writeUrl();
                editorStatus('Added. NPCs and Background Life use it from their next turn.');
            });
            return;
        }
        if (!dirty()) { editorStatus('Nothing to save: the draft matches the saved values.'); return; }
        const item = record.item;
        const body = item.kind === 'game'
            ? {playthrough_id: record.playthroughId, expected_revision: item.revision, name: draft.name.trim() === '' ? null : draft.name, description, tags: draft.tags, hidden: draft.hidden}
            : {playthrough_id: record.playthroughId, expected_revision: item.revision, name: draft.name, radius: Number(draft.radius), description, tags: draft.tags,
                parent_location_id: draft.parent === '' ? null : draft.parent};
        send('PATCH', '/' + encodeURIComponent(record.id), body, async value => { adopt(value); editorStatus('Saved.'); });
    };
    const resetOverrides = () => {
        const item = record?.item;
        if (!item || item.kind !== 'game' || record.saving) return;
        if (!window.confirm('Remove the shown name, description, types and hidden flag set here, and use the game\'s values again?')) return;
        send('PATCH', '/' + encodeURIComponent(record.id), {playthrough_id: record.playthroughId, expected_revision: item.revision, name: null, description: null, tags: null, hidden: false},
            async value => { adopt(value); editorStatus('The game\'s values are used again.'); });
    };
    const promote = () => {
        const item = record?.item;
        if (!item || item.kind !== 'player' || record.saving) return;
        if (!window.confirm('Share “' + item.name + '” with every save? It cannot be moved back into this save afterwards.')) return;
        send('PATCH', '/' + encodeURIComponent(record.id), {playthrough_id: record.playthroughId, expected_revision: item.revision, kind: 'curated'},
            async value => { adopt(value); editorStatus('Shared with every save.'); });
    };
    const remove = () => {
        const item = record?.item;
        if (!item || !isCustom(item) || record.saving) return;
        if (!window.confirm('Delete “' + item.name + '”? This cannot be undone.')) return;
        send('DELETE', '/' + encodeURIComponent(record.id), {playthrough_id: record.playthroughId, expected_revision: item.revision}, async () => {
            const name = item.name;
            record = null;
            renderEditor(); writeUrl();
            if (el.dialog.open) el.dialog.close();
            el.listStatus.textContent = 'Deleted “' + name + '”.';
            el.listStatus.focus();
        });
    };

    el.editor.addEventListener('input', event => {
        if (disposed || record === null || !event.target.form) return;
        if (event.target.name === 'where' && event.target.value === 'npc') loadNpcs();
        refreshEditor();
    });
    el.editor.addEventListener('change', event => {
        if (disposed || record === null || !event.target.form) return;
        if (event.target.name === 'where' && event.target.value === 'npc') loadNpcs();
        refreshEditor();
    });
    el.editor.addEventListener('submit', event => { event.preventDefault(); save(); });
    el.editor.addEventListener('keydown', event => {
        if (event.key === 'Enter' && event.target.matches('[data-parent-search]')) { event.preventDefault(); findParent(); }
    });
    el.editor.addEventListener('click', event => {
        if (event.target.closest('[data-location-map]')) { pickOnMap(event); return; }
        const button = event.target.closest('button');
        if (!button || disposed || button.disabled || record === null) return;
        if (button.hasAttribute('data-location-reload')) reloadSaved(button);
        else if (button.hasAttribute('data-location-open-again')) { const id = record.id; record = null; select(id); }
        else if (button.hasAttribute('data-location-cancel')) closeRecord();
        else if (button.hasAttribute('data-location-reset')) resetOverrides();
        else if (button.hasAttribute('data-location-promote')) promote();
        else if (button.hasAttribute('data-location-delete')) remove();
        else if (button.hasAttribute('data-parent-find')) findParent();
    });

    // ---------- List controls ----------
    el.list.addEventListener('click', event => {
        const button = event.target.closest('[data-location-id]');
        if (button && isId(button.dataset.locationId)) select(button.dataset.locationId);
    });
    el.list.addEventListener('keydown', event => {
        const rows = [...el.list.querySelectorAll('[data-location-id]')], index = rows.indexOf(document.activeElement);
        if (index < 0) return;
        const target = {ArrowDown: index + 1, ArrowUp: index - 1, Home: 0, End: rows.length - 1}[event.key];
        if (target === undefined || !rows[target]) return;
        event.preventDefault(); rows[target].focus();
    });
    for (const button of el.sources) button.addEventListener('click', () => applyFilters({source: button.dataset.locationSource}, button));
    el.filters.addEventListener('submit', event => {
        event.preventDefault();
        const form = el.filters;
        applyFilters({q: form.elements.q.value.trim(), hold: form.elements.hold.value, tag: form.elements.tag.value, cleared: form.elements.cleared.value}, form.querySelector('[type="submit"]'));
    });
    for (const name of ['hold', 'tag', 'cleared']) el.filters.elements[name].addEventListener('change', event => applyFilters({[name]: event.target.value}, event.target));
    el.clearFilters.addEventListener('click', () => applyFilters({q: '', hold: '', tag: '', cleared: ''}, el.clearFilters));
    el.prev.addEventListener('click', () => {
        if (list.offset === 0) return;
        const last = list.total > 0 ? Math.floor((list.total - 1) / PAGE) * PAGE : 0;
        loadList(Math.min(Math.max(0, list.offset - PAGE), last), el.prev);
    });
    el.next.addEventListener('click', () => { if (list.offset + PAGE < list.total) loadList(list.offset + PAGE, el.next); });
    el.refresh.addEventListener('click', () => loadList(list.offset, el.refresh));
    el.retry.addEventListener('click', () => loadList(list.offset, el.retry));
    el.add.addEventListener('click', startCreate);
    ctx.guard(() => dirty() || record?.saving);

    // Starts from the address: source, filters, page and an open record survive reload; the older location_kind still works.
    const params = new URLSearchParams(window.location.search);
    const legacyKind = params.get('location_kind');
    const startSource = params.get('location_source') || (legacyKind === 'named' ? 'custom' : (legacyKind === 'game' ? 'game' : 'all'));
    list.filters.source = Object.hasOwn(SOURCES, startSource) ? startSource : 'all';
    list.filters.q = (params.get('location_q') || '').slice(0, NAME_MAX);
    list.filters.hold = isId(params.get('location_hold')) ? params.get('location_hold') : '';
    list.filters.tag = (params.get('location_tag') || '').slice(0, 40);
    list.filters.cleared = ['cleared', 'not_cleared'].includes(params.get('location_cleared')) ? params.get('location_cleared') : '';
    const startOffset = Number(params.get('location_offset') ?? '0'), startId = params.get('location');
    list.offset = Number.isSafeInteger(startOffset) && startOffset >= 0 && startOffset % PAGE === 0 ? startOffset : 0;
    paintControls(); paintScope();
    loadList(list.offset);
    window.ChimPlaceIcons.loadGame(root.dataset.apiRoot || '').then(found => { if (found && !disposed && list.items.length) paintList(); });
    if (isId(startId)) select(startId);
    return () => { disposed = true; list.sequence++; detailSequence++; list.controller?.abort(); detailController?.abort(); };
}, {root: '.locations-page', legacyRedirect: {
    invalid: root => { root.querySelector('[data-location-list-status]').textContent = 'Invalid editor link. Choose a destination from the navigation above.'; },
}});
