/** Response Queue in the HerikaServer responselog embed layout: title over a dense table. Inspects stored outbound messages through the edit API without consuming a delivery. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.control-page');
    const content = document.querySelector('#control-content');
    const params = new URLSearchParams(window.location.search);
    const limit = params.get('limit') === '200' ? 200 : 100;
    const number = Number(params.get('offset'));
    const offset = Number.isSafeInteger(number) && number >= 0 ? number : 0;
    const meanings = {pending:'Work is pending.',completed:'Ready and waiting for the game to collect it.',delivered:'Retrieved by the game. This does not prove speech finished.',cancelled:'Cancelled; no longer available for delivery.',expired:'Expired; no longer available for delivery.'};
    // Display names for stored values: "completed" reads "Completed", "dialogue.reply" reads "Dialogue reply".
    const label = value => { const text = String(value ?? '').replace(/[._]+/g, ' ').trim(); return text.charAt(0).toUpperCase() + text.slice(1); };
    const textParam = name => (params.get(name) ?? '').trim().slice(0, 200);
    // Filters the edit API accepts here: exact state and request ID, text search and ID order (the donor lists oldest first).
    const filters = {status: Object.hasOwn(meanings, params.get('status') ?? '') ? params.get('status') : '', q: textParam('q'), request: textParam('request'), order: params.get('order') === 'newest' ? 'newest' : ''};
    const filtered = Boolean(filters.status || filters.q || filters.request);
    const escape = value => String(value ?? '').replace(/[&<>"']/g,c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const validId = id => /^[1-9][0-9]*$/.test(String(id)) && Number.isSafeInteger(Number(id));
    const build = (tab, values) => {
        const query = new URLSearchParams({section:'control', tab});
        Object.entries(values).forEach(([key, item]) => { if (item !== '' && item !== null && item !== undefined) query.set(key, String(item)); });
        return root.dataset.uiBase + '/?' + query;
    };
    const url = (values = {}) => build('responses', {limit:String(limit), ...filters, ...values});
    const clearUrl = () => url({status:'', q:'', request:''});
    const api = async path => {
        const response = await fetch(root.dataset.apiBase + '/message-queue' + path,{cache:'no-store',headers:{Accept:'application/json'}});
        const data = await response.json().catch(() => null);
        if (!response.ok || data === null || typeof data !== 'object') throw new Error(data?.error || 'The response queue could not be loaded.');
        return data;
    };
    // Same local time text as Request Logs ("Dec 21, 2026 5:58 PM"); the full recorded value stays in the cell title.
    const time = value => { const match = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|\+00:00)$/.exec(String(value ?? '')); if (!match) return String(value ?? ''); const date = new Date(`${match[1]}-${match[2]}-${match[3]}T${match[4]}Z`); return `${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0')} ${date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0')}`; };
    let disposed = false;
    let dialog = null;
    let sequence = 0;
    const closeDialog = () => { sequence++; dialog?.close(); dialog?.remove(); dialog = null; };
    window.addEventListener('pagehide',event => { if (!event.persisted) { disposed = true; closeDialog(); } });

    // The open message is kept in the address, so reload reopens it and Close returns to the same filtered page.
    const remember = id => history.replaceState(null, '', url({offset: offset ? String(offset) : '', record: id ? String(id) : ''}));
    const markSelected = id => content.querySelectorAll('tr[data-record]').forEach(row => row.classList.toggle('is-selected', row.dataset.record === String(id)));
    // Delivery facts above the stored record; the request ID links to the model calls of the same dialogue request.
    const summaryOf = item => {
        const request = typeof item.request_id === 'string' && item.request_id !== '' ? item.request_id : null;
        const rows = [
            ['State', `${escape(label(item.status))}: <span class="muted">${escape(meanings[item.status] || 'Unknown recorded state.')}</span>`],
            ['Type', escape(label(item.message_type))],
            ['Created', escape(item.created_at ? time(item.created_at) : '—')],
            ['Completed', escape(item.completed_at ? time(item.completed_at) : '—')],
            ['Delivered', escape(item.delivered_at ? time(item.delivered_at) : '—')],
            ['Cancelled', escape(item.cancelled_at ? time(item.cancelled_at) : '—')],
            ['Expires', escape(item.expires_at ? time(item.expires_at) : '—')],
            ['Notification Attempts', escape(item.notify_attempts ?? '—')],
            ['Request ID', request ? `<span class="mono">${escape(request)}</span> · <a href="${escape(build('requests', {request}))}">Request Logs</a>` : '—'],
            ['Scope', escape(item.request_scope ? label(item.request_scope) : '—')],
        ];
        return rows.map(([label, html]) => `<div><dt>${label}</dt><dd>${html}</dd></div>`).join('');
    };

    // Request Logs' modal-panel layout for the stored record. The inspection route preserves status, notification attempts
    // and both request/result payloads. Escape, Close and a backdrop click all close it and return focus to its View control.
    const openMessage = async (id,opener = null) => {
        if (!validId(id)) throw new Error('Invalid message ID.');
        closeDialog();
        const read = ++sequence;
        const current = document.createElement('dialog');
        dialog = current;
        current.className = 'control-payload-dialog';
        current.setAttribute('aria-labelledby','queue-message-title');
        current.innerHTML = `<div class="modal-head chim-dialog-head"><h2 id="queue-message-title" class="modal-title" title="Message ID ${Number(id)}">Queued Response</h2><button type="button" class="chim-dialog-close" data-close aria-label="Close">&times;</button></div><div class="modal-body"><p role="status">Loading message…</p><dl class="control-record-summary" hidden></dl><details class="control-raw-data"><summary>Raw Data</summary><pre class="modal-pre"></pre></details></div><div class="chim-dialog-foot"><button type="button" class="btn-base" data-close>Close</button></div>`;
        root.append(current);
        const close = () => { closeDialog(); remember(null); (opener?.isConnected ? opener : root).focus(); };
        current.querySelectorAll('[data-close]').forEach(button => button.addEventListener('click',close));
        current.addEventListener('cancel',event => { event.preventDefault(); close(); });
        current.addEventListener('click',event => { if (event.target === current) close(); });
        markSelected(id);
        remember(id);
        current.showModal();
        try {
            const item = (await api('/' + Number(id))).item;
            if (disposed || read !== sequence) return;
            if (!item || !validId(item.id) || Number(item.id) !== Number(id)) throw new Error('The returned message does not match this ID.');
            const summary = current.querySelector('.control-record-summary');
            summary.innerHTML = summaryOf(item);
            summary.hidden = false;
            current.querySelector('pre').textContent = JSON.stringify(item,null,2);
            current.querySelector('[role="status"]').hidden = true;
        } catch (error) { if (!disposed && read === sequence) current.querySelector('[role="status"]').textContent = error.message; }
    };

    // Request Logs' button row and filter line; the donor embed has no controls, so these are chim's bounded reads.
    const toolbar = () => `<div class="control-toolbar"><nav class="btn-row" aria-label="Queue pages">${offset > 0 ? `<a class="btn-base btn-secondary" data-page="previous" href="${escape(url({offset:String(Math.max(0,offset - limit))}))}">Previous</a>` : ''}<a class="btn-base btn-secondary" href="${escape(url({limit:'100'}))}"${limit === 100 ? ' aria-current="true"' : ''}>Limit 100</a><a class="btn-base btn-secondary" href="${escape(url({limit:'200'}))}"${limit === 200 ? ' aria-current="true"' : ''}>Limit 200</a></nav>
            <form class="control-filters" method="get" action="${escape(root.dataset.uiBase)}/" role="search" aria-label="Filter the response queue">
            <label>State<select name="status"><option value="">All</option>${Object.keys(meanings).map(state => `<option value="${state}"${state === filters.status ? ' selected' : ''}>${label(state)}</option>`).join('')}</select></label>
            <label>Search<input type="search" name="q" maxlength="200" value="${escape(filters.q)}" placeholder="Type, request ID, scope or error"></label>
            <label>Request ID<input type="text" name="request" maxlength="200" value="${escape(filters.request)}" spellcheck="false" autocomplete="off"></label>
            <label>Order<select name="order"><option value="">Oldest first</option><option value="newest"${filters.order ? ' selected' : ''}>Newest first</option></select></label>
            <button type="submit" class="btn-base btn-secondary">Apply</button>${filtered ? `<a class="btn-base btn-secondary" href="${escape(clearUrl())}">Clear filters</a>` : ''}<a class="btn-base btn-secondary" href="${escape(url({offset:offset ? String(offset) : ''}))}">Refresh</a></form></div>`;
    // The toolbar is rendered once and stays in place from loading to settled, so a filter draft and its focus survive a
    // slow list read; only this region below it is replaced.
    const results = () => content.querySelector('.control-results');
    const bindFilters = () => {
        const form = content.querySelector('.control-filters');
        form.addEventListener('submit',event => {
            event.preventDefault();
            const data = new FormData(form);
            window.location.assign(url({status:String(data.get('status') ?? ''), q:String(data.get('q') ?? '').trim(), request:String(data.get('request') ?? '').trim(), order:String(data.get('order') ?? '')}));
        });
    };
    const listQuery = () => {
        const query = new URLSearchParams({limit:String(limit),offset:String(offset),order:filters.order ? '-id' : 'id'});
        if (filters.status) query.set('filter[status]', filters.status);
        if (filters.request) query.set('filter[request_id]', filters.request);
        if (filters.q) query.set('q', filters.q);
        return query;
    };

    // Stored line text and payloads are private playthrough content, so the table lists delivery facts only; View opens the record.
    const COLUMNS = ['ID','Time','Type','State','Request ID','Scope','Notification attempts','Error',''];
    const row = item => {
        const id = validId(item.id) ? Number(item.id) : null;
        return `<tr${id ? ` data-record="${id}"` : ''}><td class="mono">${escape(item.id)}</td><td title="${escape(item.created_at)}">${escape(time(item.created_at))}</td><td>${escape(label(item.message_type))}</td><td title="${escape(meanings[item.status] || 'Unknown recorded state')}">${escape(label(item.status))}</td><td class="mono">${escape(item.request_id)}</td><td>${escape(label(item.request_scope))}</td><td>${escape(item.notify_attempts)}</td><td class="log-error">${escape(item.last_error ?? '')}</td><td>${id ? `<button type="button" class="btn-linklike" data-message="${id}" aria-label="View message ${id}">View</button>` : ''}</td></tr>`;
    };
    const render = list => {
        const empty = offset > 0 ? '<div class="empty-state">No messages on this page. Use Previous to return.</div>'
            : filtered ? `<div class="empty-state">No messages match these filters. <a href="${escape(clearUrl())}">Clear filters</a></div>` : '<div class="empty-state">No queued responses yet.</div>';
        results().innerHTML = `<div class="meta-line">Showing ${list.items.length} of ${list.total} ${filtered ? 'matching ' : ''}${list.total === 1 ? 'message' : 'messages'}.${Math.ceil(list.total / limit) > 1 ? ` Page ${Math.floor(offset / limit) + 1} / ${Math.ceil(list.total / limit)}.` : ''}
            <details class="control-states"><summary>Message States</summary><dl>${Object.entries(meanings).map(([state,meaning]) => `<dt>${label(state)}</dt><dd>${meaning}</dd>`).join('')}</dl></details></div>
            <div class="table-container" role="region" tabindex="0" aria-label="Response Queue">${list.items.length ? `<table class="queue-table"><colgroup><col class="col-id"><col class="col-time"><col class="col-type"><col class="col-state"><col class="col-request"><col class="col-scope"><col class="col-attempts"><col class="col-error"><col class="col-view"></colgroup><thead><tr>${COLUMNS.map(label => label ? `<th scope="col">${label}</th>` : '<th scope="col"><span class="visually-hidden">Record</span></th>').join('')}</tr></thead><tbody>${list.items.map(row).join('')}</tbody></table>` : empty}</div>`;
        // Next joins the button row in the donor position (after Previous); the rest of the toolbar is left as it was.
        if (offset + list.items.length < list.total) {
            const pages = content.querySelector('.control-toolbar .btn-row');
            const previous = pages.querySelector('[data-page="previous"]');
            const next = `<a class="btn-base btn-secondary" data-page="next" href="${escape(url({offset:String(offset + limit)}))}">Next</a>`;
            if (previous) previous.insertAdjacentHTML('afterend', next); else pages.insertAdjacentHTML('afterbegin', next);
        }
        content.querySelectorAll('[data-message]').forEach(button => button.addEventListener('click',() => { openMessage(button.dataset.message,button); }));
    };

    const start = async () => {
        content.innerHTML = `${toolbar()}<div class="control-results"><p role="status" class="meta-line">Loading responses…</p></div>`;
        bindFilters();
        try {
            const list = await api('?' + listQuery());
            if (disposed) return;
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('The response queue could not be loaded.');
            render(list);
        } catch (error) {
            if (disposed) return;
            results().innerHTML = `<p class="error" role="alert">${escape(error.message)}</p><p class="btn-row"><a class="btn-base btn-secondary" href="${escape(url({offset:offset ? String(offset) : ''}))}">Retry</a>${filtered ? `<a class="btn-base btn-secondary" href="${escape(clearUrl())}">Clear filters</a>` : ''}</p>`;
        }
        if (!params.has('record')) return;
        if (!validId(params.get('record'))) {
            content.querySelector('.control-toolbar').insertAdjacentHTML('afterend','<p class="error" role="alert">Invalid record link. Select a record from the list.</p>');
            return;
        }
        // A linked message opens even when it is not on this page; Close then returns focus to the page.
        await openMessage(params.get('record'),content.querySelector('[data-message="' + Number(params.get('record')) + '"]'));
    };
    start();
})();
