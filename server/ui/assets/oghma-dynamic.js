/** Playthrough Oghma (Control Panel): the active playthrough's World Oghma appends to Oghma articles and the quest
    milestones that caused them, and the Dynamic Oghma rows (who knows whom, witnessed facts and their rumor spread). Appends are never edited here;
    an author can only suppress one (it leaves prompts) or restore it. Every value enters the page as a text node or an
    attribute value, never as markup. */
ChimUi.page('oghma-dynamic', ctx => {
    'use strict';
    const root = ctx.root;
    const content = document.querySelector('#control-content');
    if (!content) return;

    // API contract: GET /edit/oghma-updates and /edit/oghma-updates/milestones return items and has_more;
    // POST /edit/oghma-updates/<id>/suppress|restore with the same-page marker changes one append's status.
    const CONTRACT = {
        appends: '/oghma-updates',
        milestones: '/oghma-updates/milestones',
        marker: 'oghma-updates',
        limit: 50,
        statuses: {active: 'Active', suppressed: 'Suppressed', pending: 'Pending'},
        detected: {live: 'While playing', snapshot: 'Load check'},
        sources: {rule: 'Quest rule', manual: 'Manual', model: 'Model draft', gameplay: 'Gameplay'},
        systems: {quest: 'World Oghma', gameplay: 'Dynamic Oghma'},
        kinds: {knows: 'Who knows whom', fact: 'Fact', spread: 'Rumor spread'},
        rules: {talk: 'Talked', party: 'Travelled together', relationship: 'Strong relationship', heard_of: 'Heard of in a line',
            death: 'Death', crime: 'Witnessed crime', spread: 'Rumor reached'},
        steps: {witness: 'the witnesses', hold: 'the hold', faction: 'their factions', neighbour: 'the neighbouring holds', common: 'all of Skyrim'},
    };
    const str = value => typeof value === 'string' || typeof value === 'number' ? String(value) : '';

    const params = new URLSearchParams(window.location.search);
    const view = params.get('view') === 'milestones' ? 'milestones' : 'appends';
    const number = Number(params.get('offset'));
    const offset = Number.isSafeInteger(number) && number >= 0 && number <= 100000 ? number : 0;
    const status = Object.hasOwn(CONTRACT.statuses, params.get('status') ?? '') ? params.get('status') : '';
    const system = Object.hasOwn(CONTRACT.systems, params.get('system') ?? '') ? params.get('system') : '';
    const kind = Object.hasOwn(CONTRACT.kinds, params.get('kind') ?? '') ? params.get('kind') : '';
    const url = (values = {}) => ctx.url.ui('/', {section: 'control', tab: 'oghmadynamic', view: view === 'milestones' ? 'milestones' : '', status, system, kind, ...values});
    const label = (table, value) => (value !== '' && Object.hasOwn(table, value) ? table[value] : value) || '—';
    const h = ctx.h;
    let disposed = false;
    let controller = null;

    const load = async () => {
        const query = new URLSearchParams({limit: String(CONTRACT.limit), offset: String(offset)});
        if (view === 'appends' && status) query.set('filter[status]', status);
        if (view === 'appends' && system) query.set('filter[source]', system);
        if (view === 'appends' && kind) query.set('filter[kind]', kind);
        controller = new AbortController();
        const response = await ctx.api.send(ctx.url.edit((view === 'milestones' ? CONTRACT.milestones : CONTRACT.appends) + '?' + query), {signal: controller.signal})
            .catch(error => { throw error.cause || error; });
        const data = response.data;
        if (response.status === 403) throw new Error('The server refused this request. Reload the page or sign in, then try again.');
        if (!response.ok || data === null || typeof data !== 'object' || !Array.isArray(data.items)) {
            throw new Error(typeof data?.error === 'string' && data.error ? data.error : 'Playthrough Oghma could not be loaded.');
        }
        return {items: data.items, more: data.has_more === true, playthrough: str(data.playthrough_id)};
    };

    const toolbar = () => {
        const views = h('nav', {class: 'btn-row', 'aria-label': 'Playthrough Oghma views'},
            h('a', {class: 'btn-base btn-secondary', href: ctx.url.ui('/', {section: 'control', tab: 'oghmadynamic'}),
                'aria-current': view === 'appends' ? 'true' : null, text: 'Appends'}),
            h('a', {class: 'btn-base btn-secondary', href: ctx.url.ui('/', {section: 'control', tab: 'oghmadynamic', view: 'milestones'}),
                'aria-current': view === 'milestones' ? 'true' : null, text: 'Quest Milestones'}),
            offset > 0 ? h('a', {class: 'btn-base btn-secondary', 'data-page': 'previous', href: url({offset: Math.max(0, offset - CONTRACT.limit) || ''}), text: 'Newer'}) : null);
        // Refresh ends the filter row, or the view row when this view has no filters.
        const refresh = h('a', {class: 'btn-base btn-secondary', href: url({offset: offset || ''}), text: 'Refresh'});
        if (view !== 'appends') {
            views.append(refresh);
            return h('div', {class: 'control-toolbar'}, views);
        }
        const form = h('form', {class: 'control-filters', method: 'get', action: root.dataset.uiBase + '/', role: 'search', 'aria-label': 'Filter appends'});
        const select = h('select', {name: 'status'}, h('option', {value: '', text: 'All'}),
            Object.entries(CONTRACT.statuses).map(([value, text]) => h('option', {value, selected: value === status, text})));
        const choose = (name, table, current) => h('select', {name}, h('option', {value: '', text: 'All'}),
            Object.entries(table).map(([value, text]) => h('option', {value, selected: value === current, text})));
        form.append(h('label', {}, 'Status', select), h('label', {}, 'System', choose('system', CONTRACT.systems, system)),
            h('label', {}, 'Gameplay Kind', choose('kind', CONTRACT.kinds, kind)),
            h('button', {type: 'submit', class: 'btn-base btn-secondary', text: 'Apply'}), refresh);
        form.addEventListener('submit', event => {
            event.preventDefault();
            const values = new FormData(form);
            window.location.assign(url({status: String(values.get('status') ?? ''), system: String(values.get('system') ?? ''),
                kind: String(values.get('kind') ?? ''), offset: ''}));
        });
        return h('div', {class: 'control-toolbar'}, views, form);
    };

    // A hold_owner milestone keeps the side as its stage: 1 Imperial Legion, 2 Stormcloaks.
    const HOLD_SIDES = {1: 'Imperial Legion', 2: 'Stormcloaks'};
    const holdSide = stage => HOLD_SIDES[stage] || str(stage);
    // Why a gameplay row was written: its rule and the counts that made it, such as "Talked · 3 days".
    const gameplayCause = item => {
        const g = item.gameplay;
        const reason = g.reason && typeof g.reason === 'object' ? g.reason : {};
        const parts = [label(CONTRACT.rules, str(reason.rule))];
        if (reason.days !== undefined) parts.push(`${str(reason.days)} ${Number(reason.days) === 1 ? 'day' : 'days'}`);
        if (reason.death) parts.push(str(reason.death));
        if (reason.crime) parts.push(str(reason.crime));
        if (reason.step) parts.push(`to ${label(CONTRACT.steps, str(reason.step))}`);
        if (g.parent_update_id) parts.push(`of #${str(g.parent_update_id)}`);
        return h('span', {}, h('span', {text: parts.filter(Boolean).join(' · ')}),
            h('span', {class: 'muted', text: ` · ${label(CONTRACT.kinds, str(g.kind))}`}));
    };
    const cause = item => {
        if (item.gameplay && typeof item.gameplay === 'object') return gameplayCause(item);
        const m = item.milestone;
        if (!m || typeof m !== 'object') return h('span', {class: 'muted', text: label(CONTRACT.sources, str(item.source))});
        const subject = str(m.editor_id) || `${str(m.plugin)}:${str(m.form_id)}`;
        let stage = ' died';
        if (m.kind === 'quest_stage') stage = ` stage ${str(m.stage)}${m.log_entry === null || m.log_entry === undefined ? '' : ` (entry ${str(m.log_entry)})`}`;
        if (m.kind === 'hold_owner') stage = ` held by the ${holdSide(m.stage)}`;
        return h('span', {title: `${str(m.plugin)}:${str(m.form_id)} · rule ${str(item.rule_id)}`}, h('span', {class: 'mono', text: subject}), stage,
            h('span', {class: 'muted', text: ` · ${label(CONTRACT.detected, str(m.detected_by))}`}));
    };
    const appended = item => {
        const parts = [];
        for (const level of ['basic', 'advanced']) {
            const text = str(item[`${level}_text`]);
            const tags = str(item[`${level}_tags`]);
            if (!text && !tags) continue;
            parts.push(h('div', {class: 'oghma-dynamic-level'}, h('span', {class: 'oghma-dynamic-level-name', text: level === 'basic' ? 'Basic' : 'Advanced'}),
                text ? h('span', {text}) : null, tags ? h('span', {class: 'oghma-dynamic-tags', text: ` + ${tags}`}) : null));
        }
        // A gameplay fact is read only by its audience; a spread step names who it reaches next.
        const audience = item.gameplay && typeof item.gameplay === 'object' ? str(item.gameplay.audience) : '';
        if (item.gameplay?.kind === 'fact' || item.gameplay?.kind === 'spread') {
            parts.push(h('div', {class: 'oghma-dynamic-level'}, h('span', {class: 'oghma-dynamic-level-name', text: item.gameplay.kind === 'fact' ? 'Known to' : 'Reaches'}),
                h('span', {class: 'oghma-dynamic-tags', text: audience || 'no one yet'})));
        }
        return parts;
    };

    const setStatus = async (item, button, row) => {
        const next = item.status === 'suppressed' ? 'restore' : 'suppress';
        button.disabled = true;
        try {
            const result = await ctx.api.json(ctx.url.edit(`${CONTRACT.appends}/${encodeURIComponent(str(item.update_id))}/${next}`),
                {method: 'POST', body: {}, purpose: CONTRACT.marker});
            item.status = str(result.status) || (next === 'suppress' ? 'suppressed' : 'active');
            row.replaceWith(appendRow(item));
        } catch (error) {
            button.disabled = false;
            button.after(h('span', {class: 'error', role: 'alert', text: ` ${error?.message || 'The change was not saved.'}`}));
        }
    };
    const appendRow = item => {
        const button = item.status === 'pending' ? null
            : h('button', {type: 'button', class: 'btn-base btn-secondary oghma-dynamic-action', text: item.status === 'suppressed' ? 'Restore' : 'Suppress',
                'aria-label': `${item.status === 'suppressed' ? 'Restore' : 'Suppress'} the append to ${str(item.topic)}`});
        const row = h('tr', {class: item.status === 'suppressed' ? 'is-suppressed' : null},
            h('td', {class: 'mono', text: str(item.gamets)}),
            h('td', {class: 'mono', text: str(item.topic)}),
            h('td', {class: 'oghma-dynamic-text'}, appended(item)),
            h('td', {}, cause(item)),
            h('td', {}, h('span', {class: `status-pill ${item.status === 'active' ? 'status-ok' : 'status-unknown'}`, text: label(CONTRACT.statuses, str(item.status))})),
            h('td', {}, button));
        button?.addEventListener('click', () => setStatus(item, button, row));
        return row;
    };
    const milestoneRow = item => h('tr', {},
        h('td', {class: 'mono', text: str(item.gamets)}),
        h('td', {text: {quest_stage: 'Quest stage', hold_owner: 'Hold captured'}[item.kind] || 'Death'}),
        h('td', {class: 'mono', title: `${str(item.plugin)}:${str(item.form_id)}`, text: str(item.editor_id) || `${str(item.plugin)}:${str(item.form_id)}`}),
        h('td', {text: item.kind === 'quest_stage' ? str(item.stage) : item.kind === 'hold_owner' ? holdSide(item.stage) : '—'}),
        h('td', {text: item.log_entry === null || item.log_entry === undefined ? '—' : str(item.log_entry)}),
        h('td', {text: label(CONTRACT.detected, str(item.detected_by))}),
        h('td', {text: str(item.appends)}));

    const results = () => content.querySelector('.control-results');
    const render = page => {
        const area = results();
        area.replaceChildren();
        const noun = view === 'milestones' ? 'milestones' : 'appends';
        if (!page.playthrough) {
            area.append(h('div', {class: 'empty-state', text: 'No save is active yet. Load a save in the game first.'}));
            return;
        }
        const count = page.items.length;
        area.append(h('p', {class: 'meta-line', role: 'status', text: count ? `Showing ${offset + 1}–${offset + count} ${noun} of the active save, newest first.` : ''}));
        if (!count) {
            area.append(h('div', {class: 'empty-state', text: offset > 0 ? 'Nothing on this page. Use Newer to return.'
                : view === 'milestones' ? 'No watched quest stage has been reached in this save yet.' : 'Nothing has been added to Oghma in this save yet.'}));
            return;
        }
        const columns = view === 'milestones'
            ? ['Game time', 'Kind', 'Quest or actor', 'Stage', 'Journal entry', 'Detected', 'Appends']
            : ['Game time', 'Topic', 'Appended', 'Cause', 'Status', ''];
        const table = h('table', {class: `oghma-dynamic-table oghma-dynamic-${view}`},
            h('thead', {}, h('tr', {}, columns.map(text => h('th', {scope: 'col', text})))),
            h('tbody', {}, page.items.map(view === 'milestones' ? milestoneRow : appendRow)));
        area.append(h('div', {class: 'table-container', role: 'region', tabindex: 0, 'aria-label': view === 'milestones' ? 'Quest milestones' : 'Playthrough Oghma appends'}, table));
        if (page.more) {
            const pager = content.querySelector('.control-toolbar .btn-row');
            pager.append(h('a', {class: 'btn-base btn-secondary', 'data-page': 'next', href: url({offset: offset + CONTRACT.limit}), text: 'Older'}));
        }
    };

    const start = async () => {
        content.replaceChildren(toolbar(), h('div', {class: 'control-results'}, h('p', {class: 'meta-line', role: 'status', text: 'Loading dynamic Oghma…'})));
        try {
            const page = await load();
            if (!disposed) render(page);
        } catch (error) {
            if (disposed || error?.name === 'AbortError') return;
            results().replaceChildren(h('p', {class: 'error', role: 'alert', text: error?.message || 'Playthrough Oghma could not be loaded.'}),
                h('p', {class: 'btn-row'}, h('a', {class: 'btn-base btn-secondary', href: url({offset: offset || ''}), text: 'Retry'})));
        }
    };
    start();
    return () => { disposed = true; controller?.abort(); };
}, {root: '.control-page'});
