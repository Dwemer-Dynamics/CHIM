/**
 * The Factions page: the factions the game reported, filtered and paged by the server. Visibility saves as soon as it is
 * chosen, the name and description in a dialog, and one reviewed bulk change sets every faction the filters find.
 */
ChimUi.page('factions', ctx => {
    'use strict';
    const root = ctx.root;
    const PAGE = 50, MARKER = 'factions-edit';
    const LABEL = {public: 'Public', secret: 'Secret', hidden: 'Hidden'};
    const SOURCE = {user: 'your choice', shipped: 'CHIM list', automatic: 'automatic'};
    const escape = ctx.escape;
    const find = selector => root.querySelector(selector);
    const el = {
        filters: find('[data-faction-filters]'), clear: find('[data-faction-clear]'), status: find('[data-faction-status]'),
        list: find('[data-faction-list]'), prev: find('[data-faction-prev]'), next: find('[data-faction-next]'), range: find('[data-faction-range]'),
        bulk: find('[data-faction-bulk]'), bulkValue: find('[data-faction-bulk-value]'), dialog: find('[data-faction-dialog]'),
        form: find('[data-faction-form]'), title: find('[data-faction-title]'), record: find('[data-faction-record]'),
        formStatus: find('[data-faction-form-status]'), close: find('[data-faction-close]'),
    };
    const state = {filters: {q: '', plugin: '', visibility: '', source: '', used: '', order: 'name'}, offset: 0, total: 0, items: [], sequence: 0, busy: false, open: null};

    const api = (path, options = {}) => ctx.api.json(ctx.url.edit(path), {...options, purpose: options.body !== undefined ? MARKER : undefined});
    const describe = error => ({
        forbidden: 'Factions can be changed only from a browser on the server machine (localhost) or by a user the web server has logged in.',
        invalid_origin: 'The server refused a request it could not confirm came from this page.',
        list_changed: 'The factions found changed while you were reviewing. The list was read again; check it and apply once more.',
        unknown_faction: 'This faction is no longer stored.',
    }[error.code] || error.message);

    const controls = () => {
        el.prev.disabled = state.busy || state.offset === 0;
        el.next.disabled = state.busy || state.offset + PAGE >= state.total;
        el.bulk.disabled = state.busy || state.total === 0;
        for (const select of el.list.querySelectorAll('select')) select.disabled = state.busy;
    };
    // The first option keeps the default, naming what the default currently is while no choice of the user is saved.
    const visibilitySelect = item => {
        const chosen = item.source === 'user' ? item.visibility : '';
        const fallback = item.source === 'user' ? 'Default' : 'Default: ' + LABEL[item.visibility];
        return `<select data-faction-visibility="${item.id}" aria-label="Visibility of ${escape(item.name || item.local_formid)}">`
            + [['', fallback], ...Object.entries(LABEL)].map(([value, label]) => `<option value="${value}"${value === chosen ? ' selected' : ''}>${escape(label)}</option>`).join('')
            + '</select>';
    };
    const row = item => `<tr class="factions-row-${item.visibility}"><td><strong>${item.name ? escape(item.name) : '<span class="factions-muted">No name</span>'}</strong>`
        + (item.vendor ? ' <span class="factions-badge">Vendor</span>' : '')
        + (item.game_name && item.game_name !== item.name ? `<small>Game name: ${escape(item.game_name)}</small>` : '')
        + (item.description ? `<small>${escape(item.description)}</small>` : '')
        + `</td><td><code>${escape(item.plugin)}|${escape(item.local_formid)}</code>${item.editor_id ? `<small>${escape(item.editor_id)}</small>` : ''}</td><td>${item.members}</td>`
        + `<td>${visibilitySelect(item)}<small>${escape(SOURCE[item.source] || '')}</small></td>`
        + `<td><button type="button" data-faction-edit="${item.id}">Edit</button></td></tr>`;

    const paint = (plugins, counts) => {
        el.list.innerHTML = state.items.map(row).join('');
        el.range.textContent = state.items.length ? (state.offset + 1) + '–' + (state.offset + state.items.length) + ' of ' + state.total : '';
        // With no rows, the empty table head and the pager are hidden; the status line says why.
        el.list.closest('.factions-table').hidden = state.items.length === 0;
        // Setting every faction found means nothing while none are found.
        el.bulk.closest('.factions-bulk').hidden = state.items.length === 0;
        el.range.closest('.factions-pages').hidden = state.total <= PAGE;
        const select = el.filters.elements.plugin;
        const names = plugins.includes(state.filters.plugin) || !state.filters.plugin ? plugins : [...plugins, state.filters.plugin];
        select.innerHTML = '<option value="">Any plugin</option>' + names.map(name => `<option value="${escape(name)}">${escape(name)}</option>`).join('');
        select.value = state.filters.plugin;
        const stored = counts.public + counts.secret + counts.hidden;
        el.status.textContent = stored === 0
            ? 'No factions yet. They arrive when the game registers an NPC, or all at once with Send All Factions in the CHIM MCM.'
            : `${state.total} found of ${stored} (${counts.public} public, ${counts.secret} secret, ${counts.hidden} hidden).`;
    };
    const load = async (note = '') => {
        const sequence = ++state.sequence;
        state.busy = true; controls();
        try {
            const value = await api('?' + ChimUi.url.query({...state.filters, limit: PAGE, offset: state.offset}), {signal: ctx.signal});
            if (sequence !== state.sequence) return;
            if (!Number.isSafeInteger(value.total) || !Array.isArray(value.items) || !Array.isArray(value.plugins) || !value.counts) throw new Error('The faction list could not be read.');
            if (value.total > 0 && state.offset >= value.total) {
                state.offset = Math.floor((value.total - 1) / PAGE) * PAGE;
                load(note);
                return;
            }
            state.total = value.total; state.items = value.items; state.busy = false;
            paint(value.plugins, value.counts);
            if (note) el.status.textContent = note + ' ' + el.status.textContent;
        } catch (error) {
            if (sequence !== state.sequence || error.name === 'AbortError') return;
            state.busy = false;
            el.status.textContent = describe(error) + ' Search again to retry.';
        }
        controls();
    };
    const save = async (path, method, body, done) => {
        state.busy = true; controls();
        try {
            const value = await api(path, {method, body, signal: ctx.signal});
            await load(done(value));
            return true;
        } catch (error) {
            if (error.name === 'AbortError') return false;
            await load(describe(error));
            return false;
        }
    };

    el.filters.addEventListener('submit', event => {
        event.preventDefault();
        for (const key of Object.keys(state.filters)) state.filters[key] = el.filters.elements[key].value.trim();
        state.offset = 0;
        load();
    });
    el.filters.addEventListener('change', event => { if (event.target.matches('select')) el.filters.requestSubmit(); });
    el.clear.addEventListener('click', () => { el.filters.reset(); el.filters.elements.plugin.value = ''; el.filters.requestSubmit(); });
    el.prev.addEventListener('click', () => { state.offset = Math.max(0, state.offset - PAGE); load(); });
    el.next.addEventListener('click', () => { state.offset += PAGE; load(); });
    el.list.addEventListener('change', event => {
        const id = event.target.dataset.factionVisibility;
        if (id) save('/' + id, 'PATCH', {visibility: event.target.value || null}, () => 'Saved.');
    });
    el.list.addEventListener('click', event => {
        const id = Number(event.target.closest('[data-faction-edit]')?.dataset.factionEdit);
        const item = state.items.find(candidate => candidate.id === id);
        if (!item) return;
        state.open = item;
        el.title.textContent = item.name || 'Unnamed faction';
        el.record.textContent = item.plugin + '|' + item.local_formid + (item.editor_id ? ' (' + item.editor_id + ')' : '') + (item.game_name ? ' · Game name: ' + item.game_name : ' · The game gives it no name');
        el.form.elements.name.value = item.custom_name || '';
        el.form.elements.name.placeholder = item.custom_name ? '' : item.name;
        el.form.elements.description.value = item.custom_description || '';
        el.form.elements.description.placeholder = item.custom_description ? '' : item.description;
        el.formStatus.textContent = '';
        el.dialog.showModal();
    });
    el.close.addEventListener('click', () => el.dialog.close());
    el.dialog.querySelector('[data-faction-x]').addEventListener('click', () => el.dialog.close());
    el.form.addEventListener('submit', async event => {
        event.preventDefault();
        if (state.busy) return;
        el.formStatus.textContent = 'Saving…';
        state.busy = true;
        try {
            await api('/' + state.open.id, {method: 'PATCH', body: {name: el.form.elements.name.value, description: el.form.elements.description.value}, signal: ctx.signal});
            el.dialog.close();
            await load('Saved.');
        } catch (error) {
            state.busy = false; controls();
            if (error.name !== 'AbortError') el.formStatus.textContent = describe(error);
        }
    });
    el.bulk.addEventListener('click', () => {
        const value = el.bulkValue.value;
        const target = value ? LABEL[value] : 'their default';
        if (!window.confirm(`Set the visibility of ${state.total} faction${state.total === 1 ? '' : 's'} found by the current filters to ${target}?`)) return;
        const {order, ...filters} = state.filters;
        save('/bulk', 'POST', {...filters, set: value || null, expected: state.total}, answer => `Updated ${answer.updated}.`);
    });

    load();
});
