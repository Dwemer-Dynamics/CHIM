/** Oghma Audit: recent knowledge retrieval decisions, read-only. Each row is one recorded decision: when, its status, the
    dialogue request it served, the routing outcome and, behind a disclosure, why each topic was considered and what access
    it got. Player lines, NPC tags, provider payloads and article text are never read from the record or shown. */
ChimUi.page('oghma-audit', ctx => {
    'use strict';
    const root = ctx.root;
    const content = document.querySelector('#control-content');
    if (!content) return;

    // API contract: GET /edit/oghma-audit returns items and has_more.
    const CONTRACT = {
        path: '/oghma-audit',
        query: {limit: 'limit', offset: 'offset', outcome: 'filter[outcome]', request: 'filter[request_id]'},
        limit: 50,
        // Routing outcomes, in filter order. Unknown recorded values are shown as written.
        outcomes: {
            native: 'Built-in matching',
            routed: 'Topic routed',
            not_attempted: 'Not attempted',
            no_connector: 'No routing connector',
            no_match: 'No routed topic',
        },
        reasons: {
            named: 'Named in the player’s line',
            routed: 'Chosen by topic routing',
            location: 'Current location',
            forced: 'Forced location, hold or race',
        },
        decisions: {included: 'Included', no_accessible_text: 'No accessible text', missing_article: 'Article unavailable',
            article_limit: 'Article limit reached', character_budget: 'Character budget reached', duplicate_text: 'Duplicate text',
            own_subject: "The speaker's own article"},
        statuses: {included: 'Topics included', excluded: 'All topics excluded', no_candidates: 'No topics matched',
            disabled: 'Oghma disabled', catalog_missing: 'Catalog missing'},
        sources: {factory: 'Supplied', 'factory+custom': 'Supplied + authored', custom: 'Authored'},
        access: {basic: 'Basic', advanced: 'Advanced', denied: 'Denied', none: 'None'},
        // Only these whitelisted, non-content fields leave the record.
        record: raw => {
            return {
                time: str(raw?.created_at),
                status: str(raw?.status),
                request: str(raw?.request_id),
                outcome: str(raw?.routing_outcome),
                topics: (Array.isArray(raw?.topics) ? raw.topics : []).map(topic => ({
                    topic: str(topic?.topic), reason: str(topic?.reason), decision: str(topic?.decision),
                    source: str(topic?.source), access: str(topic?.access),
                })),
            };
        },
        page: data => ({
            items: Array.isArray(data?.items) ? data.items : null,
            more: data?.has_more === true,
        }),
    };
    function str(value) { return typeof value === 'string' || typeof value === 'number' ? String(value) : ''; }
    /* ---- end of API mapping. ------------------------------------------------------------------------------------- */

    const params = new URLSearchParams(window.location.search);
    const limit = CONTRACT.limit;
    const number = Number(params.get('offset'));
    const offset = Number.isSafeInteger(number) && number >= 0 && number <= 1000 ? number : 0;
    const textParam = name => (params.get(name) ?? '').trim().slice(0, 36).toLowerCase();
    const filters = {
        outcome: Object.hasOwn(CONTRACT.outcomes, params.get('outcome') ?? '') ? params.get('outcome') : '',
        request: textParam('request'),
    };
    const filtered = Boolean(filters.outcome || filters.request);
    const build = (tab, values) => ctx.url.ui('/', {section: 'control', tab, ...values});
    const url = (values = {}) => build('oghmaaudit', {...filters, ...values});
    const clearUrl = () => url({outcome: '', request: ''});
    const label = (table, value) => (value !== '' && Object.hasOwn(table, value) ? table[value] : value) || '—';
    // Same local time text as Request Logs ("Dec 21, 2026 5:58 PM"); the full recorded value stays in the cell title.
    const time = value => { const match = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|\+00:00)$/.exec(value); if (!match) return String(value ?? ''); const date = new Date(`${match[1]}-${match[2]}-${match[3]}T${match[4]}Z`); return `${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0')} ${date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0')}`; };

    // Safe DOM (ChimUi.h): every recorded value enters the page as a text node or an attribute value, never as markup.
    const h = ctx.h;
    const pillClass = status => status === 'included' ? 'status-ok' : status === 'catalog_missing' ? 'status-error' : 'status-unknown';

    let disposed = false;
    let controller = null;

    const load = async () => {
        const query = new URLSearchParams({[CONTRACT.query.limit]: String(limit), [CONTRACT.query.offset]: String(offset)});
        if (filters.outcome) query.set(CONTRACT.query.outcome, filters.outcome);
        if (filters.request) query.set(CONTRACT.query.request, filters.request);
        controller = new AbortController();
        // A connection failure is shown with the browser's own message, as before: the original fetch error is rethrown.
        const response = await ctx.api.send(ctx.url.edit(CONTRACT.path + '?' + query), {signal: controller.signal}).catch(error => { throw error.cause || error; });
        const data = response.data;
        if (response.status === 403) throw new Error('Open Oghma Audit from this server or sign in to view it.');
        if (response.status === 404 && !data?.error) throw new Error('The Oghma audit is not available on this server.');
        if (!response.ok || data === null || typeof data !== 'object') throw new Error(typeof data?.error === 'string' && data.error ? data.error : 'The Oghma audit could not be loaded.');
        const page = CONTRACT.page(data);
        if (page.items === null) throw new Error('The Oghma audit could not be loaded.');
        return page;
    };

    // Compact toolbar: paging on the donor button row, then the supported filters on the same line, ending with Refresh.
    const toolbar = () => {
        const pages = h('nav', {class: 'btn-row', 'aria-label': 'Audit pages'},
            offset > 0 ? h('a', {class: 'btn-base btn-secondary', 'data-page': 'previous', href: url({offset: Math.max(0, offset - limit) || ''}), text: 'Newer'}) : null);
        const form = h('form', {class: 'control-filters', method: 'get', action: root.dataset.uiBase + '/', role: 'search', 'aria-label': 'Filter Oghma decisions'});
        const select = h('select', {name: 'outcome'}, h('option', {value: '', text: 'All'}),
            Object.entries(CONTRACT.outcomes).map(([value, text]) => h('option', {value, selected: value === filters.outcome, text})));
        form.append(h('label', {}, 'Routing', select),
            h('label', {}, 'Request ID', h('input', {type: 'text', name: 'request', maxlength: 36, value: filters.request,
                spellcheck: 'false', autocomplete: 'off'})),
            h('button', {type: 'submit', class: 'btn-base btn-secondary', text: 'Apply'}));
        if (filtered) form.append(h('a', {class: 'btn-base btn-secondary', href: clearUrl(), text: 'Clear filters'}));
        form.append(h('a', {class: 'btn-base btn-secondary', href: url({offset: offset || ''}), text: 'Refresh'}));
        form.addEventListener('submit', event => {
            event.preventDefault();
            const data = new FormData(form);
            window.location.assign(url({
                outcome: String(data.get('outcome') ?? ''),
                request: String(data.get('request') ?? '').trim().toLowerCase(),
                offset: '',
            }));
        });
        return h('div', {class: 'control-toolbar'}, pages.childElementCount ? pages : null, form);
    };

    // One decision row plus its hidden detail row; the toggle is a real button with aria-expanded/aria-controls.
    const COLUMNS = ['Time', 'Status', 'Routing', 'Topics', 'Request ID'];
    let rowSequence = 0;
    const rows = raw => {
        const item = CONTRACT.record(raw);
        const detailId = `oghma-audit-detail-${++rowSequence}`;
        const names = item.topics.map(topic => topic.topic).filter(Boolean);
        const topicCount = `${item.topics.length} ${item.topics.length === 1 ? 'topic' : 'topics'}`;
        const toggle = h('button', {type: 'button', class: 'oghma-audit-toggle', 'aria-expanded': 'false',
            'aria-controls': detailId, 'aria-label': `${topicCount} for the decision at ${time(item.time) || 'unknown time'}`},
            h('span', {class: 'oghma-audit-chevron', 'aria-hidden': 'true'}), topicCount);
        const request = item.request
            ? h('td', {class: 'mono'}, h('a', {href: build('requests', {request: item.request}), title: 'Request logs for this request', text: item.request}))
            : h('td', {class: 'muted', text: '—'});
        const summary = h('tr', {class: 'oghma-audit-row'},
            h('td', {title: item.time, text: time(item.time) || '—'}),
            h('td', {}, item.status ? h('span', {class: `status-pill ${pillClass(item.status)}`, text: label(CONTRACT.statuses, item.status)}) : '—'),
            h('td', {title: item.outcome, text: label(CONTRACT.outcomes, item.outcome)}),
            h('td', {class: 'oghma-audit-topics'}, toggle, names.length ? h('span', {class: 'oghma-audit-names', text: names.join(', ')}) : null),
            request);
        const detail = h('tr', {class: 'oghma-audit-detail', id: detailId, hidden: true}, h('td', {colspan: COLUMNS.length}, details(item)));
        toggle.addEventListener('click', () => {
            const open = toggle.getAttribute('aria-expanded') !== 'true';
            toggle.setAttribute('aria-expanded', String(open));
            detail.hidden = !open;
            summary.classList.toggle('is-open', open);
        });
        return [summary, detail];
    };
    const details = item => {
        return item.topics.length
            ? h('table', {class: 'oghma-audit-topic-table'},
                h('thead', {}, h('tr', {}, ['Topic', 'Why considered', 'Decision', 'Source', 'Access'].map(text => h('th', {scope: 'col', text})))),
                h('tbody', {}, item.topics.map(topic => h('tr', {},
                    h('td', {class: 'mono', text: topic.topic || '—'}),
                    h('td', {title: topic.reason, text: label(CONTRACT.reasons, topic.reason)}),
                    h('td', {text: label(CONTRACT.decisions, topic.decision)}),
                    h('td', {title: topic.source, text: label(CONTRACT.sources, topic.source)}),
                    h('td', {title: topic.access, text: label(CONTRACT.access, topic.access)})))))
            : h('p', {class: 'empty-state', text: 'No topics were considered for this decision.'});
    };

    const results = () => content.querySelector('.control-results');
    const status = (text, cls = 'meta-line') => h('p', {class: cls, role: 'status', text});
    const render = page => {
        const area = results();
        area.replaceChildren();
        const count = page.items.length;
        const first = count ? offset + 1 : 0;
        const range = count ? `${first}–${offset + count}` : '0';
        if (!count) {
            const text = offset > 0 ? 'No decisions on this page. Use Newer to return.' : filtered ? 'No decisions match these filters. ' : 'No Oghma decisions have been recorded yet.';
            area.append(h('div', {class: 'empty-state', role: 'status'}, text, filtered && offset === 0 ? h('a', {href: clearUrl(), text: 'Clear Filters'}) : null));
            return;
        }
        area.append(h('p', {class: 'meta-line', role: 'status', text: `Showing ${range} ${filtered ? 'matching ' : ''}decisions, newest first.`}));
        const table = h('table', {class: 'oghma-audit-table'},
            h('colgroup', {}, ['time', 'status', 'routing', 'topics', 'request'].map(name => h('col', {class: `col-${name}`}))),
            h('thead', {}, h('tr', {}, COLUMNS.map(text => h('th', {scope: 'col', text})))),
            h('tbody', {}, page.items.map(rows)));
        area.append(h('div', {class: 'table-container', role: 'region', tabindex: 0, 'aria-label': 'Oghma decisions'}, table));
        if (page.more) {
            const pager = content.querySelector('.control-toolbar .btn-row');
            const older = h('a', {class: 'btn-base btn-secondary', 'data-page': 'next', href: url({offset: offset + limit}), text: 'Older'});
            const newer = pager.querySelector('[data-page="previous"]');
            if (newer) newer.after(older); else pager.prepend(older);
        }
    };

    const start = async () => {
        content.replaceChildren(toolbar(), h('div', {class: 'control-results'}, status('Loading decisions…')));
        try {
            const page = await load();
            if (!disposed) render(page);
        } catch (error) {
            if (disposed || error?.name === 'AbortError') return;
            results().replaceChildren(
                h('p', {class: 'error', role: 'alert', text: error?.message || 'The Oghma audit could not be loaded.'}),
                h('p', {class: 'btn-row'}, h('a', {class: 'btn-base btn-secondary', href: url({offset: offset || ''}), text: 'Retry'}),
                    filtered ? h('a', {class: 'btn-base btn-secondary', href: clearUrl(), text: 'Clear filters'}) : null));
        }
    };
    start();
    return () => { disposed = true; controller?.abort(); };
}, {root: '.control-page'});
