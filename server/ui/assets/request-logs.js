/** Request Logs in the HerikaServer request_logs.php layout: button row, meta line, table and payload modal, for the LLM log or the speech, transcription and vision log. Read-only; nothing is sent or replayed. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.control-page');
    const content = document.querySelector('#control-content');
    const params = new URLSearchParams(window.location.search);
    const limit = params.get('limit') === '200' ? 200 : 100;
    const value = Number(params.get('offset'));
    const offset = Number.isSafeInteger(value) && value >= 0 ? value : 0;
    const STATUSES = ['completed', 'failed', 'running', 'cancelled'];
    // Display names for stored values: statuses, and connector drivers when a log has no connector label.
    const STATUS_LABELS = {completed:'Completed', failed:'Failed', running:'Running', cancelled:'Cancelled'};
    const DRIVER_LABELS = {openai:'OpenAI', openrouter:'OpenRouter', anthropic:'Anthropic', llamacpp:'llama.cpp', 'llama.cpp':'llama.cpp', nanogpt:'Nano-GPT', 'nano-gpt':'Nano-GPT',
        pockettts:'PocketTTS', 'xtts-fastapi':'XTTS', chatterbox:'Chatterbox', omnivoice:'OmniVoice', higgs:'Higgs', cartesia:'Cartesia', inworld:'Inworld'};
    const capitalised = value => { const text = String(value ?? ''); return text.charAt(0).toUpperCase() + text.slice(1); };
    const driverLabel = driver => DRIVER_LABELS[String(driver ?? '').toLowerCase()] ?? capitalised(driver);
    // Which log is shown: the language-model log, or the speech, transcription or vision log (one kind of media-request-log).
    const LOGS = {'':'Language model', tts:'Speech (TTS)', stt:'Transcription (STT)', vision:'Vision'};
    const log = Object.hasOwn(LOGS, params.get('log') ?? '') ? (params.get('log') ?? '') : '';
    const textParam = name => (params.get(name) ?? '').trim().slice(0, 200);
    // Filters the edit API accepts on this entity: exact status, exact request (correlation) ID and its text search.
    // The purpose filter applies to the language-model log only; the other logs have no purpose.
    const filters = {status: STATUSES.includes(params.get('status')) ? params.get('status') : '', purpose: log ? '' : textParam('purpose'), q: textParam('q'), request: textParam('request')};
    const filtered = Object.values(filters).some(Boolean);
    const escape = value => String(value ?? '').replace(/[&<>"']/g,c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const build = (tab, values) => {
        const query = new URLSearchParams({section:'control', tab});
        Object.entries(values).forEach(([key, item]) => { if (item !== '' && item !== null && item !== undefined) query.set(key, String(item)); });
        return root.dataset.uiBase + '/?' + query;
    };
    const url = (values = {}) => build('requests', {limit:String(limit), log, ...filters, ...values});
    const clearUrl = () => url({status:'', purpose:'', q:'', request:''});
    const validId = id => /^[1-9][0-9]*$/.test(String(id)) && Number.isSafeInteger(Number(id));
    const api = async path => {
        const response = await fetch(root.dataset.apiBase + (log ? '/media-request-log' : '/llm-request-log') + path,{cache:'no-store',headers:{Accept:'application/json'}});
        const data = await response.json().catch(() => null);
        if (!response.ok || data === null || typeof data !== 'object') throw new Error(data?.error || 'Request logs could not be loaded.');
        return data;
    };
    // Times in the viewer's local time as "Dec 21, 2026 5:58 PM". The full recorded value stays in the cell title.
    const time = value => { const match = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|\+00:00)$/.exec(String(value ?? '')); if (!match) return String(value ?? ''); const date = new Date(`${match[1]}-${match[2]}-${match[3]}T${match[4]}Z`); return `${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0')} ${date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0')}`; };
    // Donor tokens cell: prompt / completion / total with "-" for a missing part, empty when nothing was recorded.
    // The prompt tokens the provider read from its prompt cache follow, when it reported them.
    const cached = item => { const n = item.usage?.prompt_tokens_details?.cached_tokens; return typeof n === 'number' ? ` (${escape(n)} cached)` : ''; };
    const tokens = item => [item.prompt_tokens, item.completion_tokens, item.total_tokens].some(n => n !== null && n !== undefined)
        ? [item.prompt_tokens, item.completion_tokens, item.total_tokens].map(n => n ?? '-').map(escape).join(' / ') + cached(item) : '';
    // Donor status pill colours: completed reads as ok, failed as an error, any other recorded state stays neutral.
    const statusClass = status => 'status-pill ' + (status === 'completed' ? 'status-ok' : status === 'failed' ? 'status-error' : 'status-unknown');
    let disposed = false;
    let dialog = null;
    let readSequence = 0;
    const closeDialog = () => { readSequence++; dialog?.close(); dialog?.remove(); dialog = null; };
    window.addEventListener('pagehide',event => { if (!event.persisted) { disposed = true; closeDialog(); } });

    // The open record is kept in the address, so reload reopens it and Close returns to the same filtered page.
    const remember = (id, kind) => history.replaceState(null, '', url({offset: offset ? String(offset) : '', record: id ? String(id) : '', payload: id ? kind : ''}));
    const markSelected = id => content.querySelectorAll('tr[data-record]').forEach(row => row.classList.toggle('is-selected', row.dataset.record === String(id)));
    const payloadOf = (item, kind) => log ? (kind === 'request'
        ? {created_at:item.created_at ?? null,kind:item.kind,input_text:item.input_text,details:item.details,correlation_id:item.correlation_id}
        : {created_at:item.created_at ?? null,status:item.status,output_text:item.output_text,duration_ms:item.duration_ms,error_message:item.error_message})
        : kind === 'request'
        ? {created_at:item.created_at ?? null,request:item.request,request_body:item.request_body,connector_settings:item.connector_settings,purpose:item.purpose,correlation_id:item.correlation_id,replay_of_id:item.replay_of_id}
        : {created_at:item.created_at ?? null,status:item.status,http_status:item.http_status,response_content:item.response_content,response_data:item.response_data,response_envelope:item.response_envelope,finish_reason:item.finish_reason,usage:item.usage,cost:item.cost,error_class:item.error_class,error_message:item.error_message};
    // A few recorded facts above the payload; the request ID links to the queued lines of the same dialogue request.
    const summaryOf = item => {
        const request = typeof item.correlation_id === 'string' && item.correlation_id !== '' ? item.correlation_id : null;
        const rows = [
            ['Status', `<span class="${statusClass(item.status)}">${escape(STATUS_LABELS[item.status] ?? item.status)}</span> HTTP ${escape(item.http_status ?? '—')}`],
            ['Time', escape(time(item.created_at))],
            ['Connector / Model', log ? `${escape(driverLabel(item.driver))}${item.connector_id ? ' #' + escape(item.connector_id) : ''} · <span class="mono">${escape(item.model || '—')}</span>`
                : `${escape(item.connector_settings?.label || (item.driver ? driverLabel(item.driver) : item.connector_id === null || item.connector_id === undefined ? 'No connector' : 'Unnamed connector'))} · <span class="mono">${escape(item.model)}</span>`],
            log ? ['Type', escape(LOGS[item.kind] ?? item.kind)] : ['Purpose', escape(item.purpose ? capitalised(item.purpose) : '—')],
            ['Duration', item.duration_ms === null || item.duration_ms === undefined ? '—' : escape(item.duration_ms) + ' ms'],
            ['Request ID', request ? `<span class="mono">${escape(request)}</span> <a href="${escape(build('responses', {request}))}">Queued responses</a>` : '—'],
        ];
        return rows.map(([label, html]) => `<div><dt>${label}</dt><dd>${html}</dd></div>`).join('');
    };

    // Donor modal-panel: title and Close in the head, recorded payload in the scrolling body. The selected row is read afresh;
    // closing or selecting another row invalidates late payload responses. Escape, Close and a backdrop click all close it.
    const openPayload = async (id,kind,opener = null) => {
        if (!validId(id) || !['request','result'].includes(kind)) throw new Error('Invalid request log link.');
        closeDialog();
        const sequence = ++readSequence;
        const current = document.createElement('dialog');
        dialog = current;
        current.className = 'control-payload-dialog';
        current.setAttribute('aria-labelledby','log-payload-title');
        current.innerHTML = `<div class="modal-head chim-dialog-head"><h2 id="log-payload-title" class="modal-title"></h2><button type="button" class="chim-dialog-close" data-close aria-label="Close">&times;</button></div><div class="modal-body"><p role="status">Loading payload…</p><dl class="control-record-summary" hidden></dl><div class="control-toggle" role="group" aria-label="Payload shown"><button type="button" data-kind="request">Request</button><button type="button" data-kind="result">Result</button></div><pre class="modal-pre"></pre></div><div class="chim-dialog-foot"><button type="button" class="btn-base" data-close>Close</button></div>`;
        root.append(current);
        let item = null;
        // Switching between Request and Result reuses the record already read; nothing is sent again.
        const show = shown => {
            kind = shown;
            const title = current.querySelector('h2');
            title.textContent = (kind === 'request' ? 'Request' : 'Result') + ' Payload';
            title.title = 'Log ID ' + Number(id);
            current.querySelectorAll('[data-kind]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.kind === kind)));
            if (item) current.querySelector('pre').textContent = JSON.stringify(payloadOf(item, kind),null,2);
            remember(id, kind);
        };
        const close = () => { closeDialog(); remember(null); (opener?.isConnected ? opener : root).focus(); };
        current.querySelectorAll('[data-kind]').forEach(button => button.addEventListener('click',() => show(button.dataset.kind)));
        current.querySelectorAll('[data-close]').forEach(button => button.addEventListener('click',close));
        current.addEventListener('cancel',event => { event.preventDefault(); close(); });
        current.addEventListener('click',event => { if (event.target === current) close(); });
        markSelected(id);
        show(kind);
        current.showModal();
        try {
            const read = (await api('/' + Number(id))).item;
            if (disposed || sequence !== readSequence) return;
            if (!read || !validId(read.id) || Number(read.id) !== Number(id)) throw new Error('The returned log does not match this request.');
            item = read;
            const summary = current.querySelector('.control-record-summary');
            summary.innerHTML = summaryOf(item);
            summary.hidden = false;
            show(kind);
            current.querySelector('[role="status"]').hidden = true;
        } catch (error) { if (!disposed && sequence === readSequence) current.querySelector('[role="status"]').textContent = error.message; }
    };

    // Donor button row (Previous, Next, Limit 100, Limit 200), then the GET filter form on the same line, ending with Refresh.
    // Empty filter fields are left out of the address and a new filter starts at the first page.
    const toolbar = () => `<div class="control-toolbar"><nav class="btn-row" aria-label="Log pages">${offset > 0 ? `<a class="btn-base btn-secondary" data-page="previous" href="${escape(url({offset:String(Math.max(0,offset - limit))}))}">Previous</a>` : ''}<a class="btn-base btn-secondary" href="${escape(url({limit:'100'}))}"${limit === 100 ? ' aria-current="true"' : ''}>Limit 100</a><a class="btn-base btn-secondary" href="${escape(url({limit:'200'}))}"${limit === 200 ? ' aria-current="true"' : ''}>Limit 200</a></nav>
            <form class="control-filters" method="get" action="${escape(root.dataset.uiBase)}/" role="search" aria-label="Filter request logs">
            <label>Log<select name="log">${Object.entries(LOGS).map(([value, label]) => `<option value="${value}"${value === log ? ' selected' : ''}>${label}</option>`).join('')}</select></label>
            ${log ? '' : `<label>Purpose<select name="purpose"><option value="">All</option>${filters.purpose ? `<option value="${escape(filters.purpose)}" selected>${escape(capitalised(filters.purpose))}</option>` : ''}</select></label>`}
            <label>Status<select name="status"><option value="">All</option>${STATUSES.map(status => `<option value="${status}"${status === filters.status ? ' selected' : ''}>${STATUS_LABELS[status]}</option>`).join('')}</select></label>
            <label>Search<input type="search" name="q" maxlength="200" value="${escape(filters.q)}" placeholder="${log ? 'Model, driver, text or error' : 'Model, driver, purpose, error or reply'}"></label>
            <label>Request ID<input type="text" name="request" maxlength="200" value="${escape(filters.request)}" spellcheck="false" autocomplete="off"></label>
            <button type="submit" class="btn-base btn-secondary">Apply</button>${filtered ? `<a class="btn-base btn-secondary" href="${escape(clearUrl())}">Clear filters</a>` : ''}<a class="btn-base btn-secondary" href="${escape(url({offset:offset ? String(offset) : ''}))}">Refresh</a></form></div>`;
    // The toolbar is rendered once and stays in place from loading to settled, so a filter draft and its focus survive a
    // slow list read; only this region below it is replaced.
    const results = () => content.querySelector('.control-results');
    const bindFilters = () => {
        const form = content.querySelector('.control-filters');
        const submit = () => {
            const data = new FormData(form);
            window.location.assign(url({log:String(data.get('log') ?? ''), status:String(data.get('status') ?? ''), purpose:String(data.get('purpose') ?? ''), q:String(data.get('q') ?? '').trim(), request:String(data.get('request') ?? '').trim()}));
        };
        form.addEventListener('submit',event => { event.preventDefault(); submit(); });
        // Another log opens at once, keeping the filters typed so far.
        form.querySelector('[name="log"]').addEventListener('change',submit);
    };
    // Fills the Purpose list with every recorded purpose. A failed read leaves only All (and any chosen purpose).
    const loadPurposes = async () => {
        const select = content.querySelector('select[name="purpose"]');
        if (!select) return;
        try {
            const data = await api('/roleplay/purposes');
            if (disposed || !Array.isArray(data.purposes)) return;
            select.insertAdjacentHTML('beforeend', data.purposes.filter(purpose => typeof purpose === 'string' && purpose !== filters.purpose)
                .map(purpose => `<option value="${escape(purpose)}">${escape(capitalised(purpose))}</option>`).join(''));
        } catch { /* The list is a convenience; filtering by a typed address still works. */ }
    };
    const listQuery = () => {
        const query = new URLSearchParams({limit:String(limit),offset:String(offset),order:'-id'});
        if (log) query.set('filter[kind]', log);
        if (filters.status) query.set('filter[status]', filters.status);
        if (filters.purpose) query.set('filter[purpose]', filters.purpose);
        if (filters.request) query.set('filter[correlation_id]', filters.request);
        if (filters.q) query.set('q', filters.q);
        return query;
    };

    // Donor columns and order. Prompts and replies are private playthrough text, so Request and Result show only their View
    // control here (the donor's 140-character previews are left out); the payload opens in the dialog.
    // The speech, transcription and vision log has no tokens or URL; its duration takes their place.
    // URL and Error appear only when a row on the page has one.
    let showUrl = true;
    let showError = true;
    const columns = () => (log ? ['ID','Time','Connector / Model','Status','Duration','Request','Result','Error']
        : ['ID','Time','Connector / Model','Status','Tokens','URL','Request','Result','Error'])
        .filter(label => (label !== 'URL' || showUrl) && (label !== 'Error' || showError));
    const row = item => {
        const errorCell = showError ? `<td class="mono log-error">${escape(item.error_message ?? '')}</td>` : '';
        const urlCell = showUrl ? `<td class="mono cell-url">${escape(item.connector_settings?.url ?? '')}</td>` : '';
        const id = validId(item.id) ? Number(item.id) : null;
        const view = kind => id ? `<button type="button" class="btn-linklike" data-payload="${kind}" data-id="${id}" aria-label="View ${kind} payload for log ${id}">View</button>` : '';
        if (log) return `<tr${id ? ` data-record="${id}"` : ''}><td class="mono">${escape(item.id)}</td><td title="${escape(item.created_at)}">${escape(time(item.created_at))}</td><td><div>${escape(driverLabel(item.driver))}${item.connector_id ? ' #' + escape(item.connector_id) : ''}</div><div class="mono">${escape(item.model)}</div></td><td><span class="${statusClass(item.status)}">${escape(STATUS_LABELS[item.status] ?? item.status)}</span></td><td class="mono">${escape(item.duration_ms)} ms</td><td>${view('request')}</td><td>${view('result')}</td>${errorCell}</tr>`;
        return `<tr${id ? ` data-record="${id}"` : ''}><td class="mono">${escape(item.id)}</td><td title="${escape(item.created_at)}">${escape(time(item.created_at))}</td><td><div>${escape(item.connector_settings?.label || driverLabel(item.driver))}</div><div class="mono">${escape(item.model)}</div></td><td><span class="${statusClass(item.status)}">${escape(STATUS_LABELS[item.status] ?? item.status)}</span></td><td class="mono">${tokens(item)}</td>${urlCell}<td>${view('request')}</td><td>${view('result')}</td>${errorCell}</tr>`;
    };
    const render = list => {
        showUrl = !log && list.items.some(item => item.connector_settings?.url);
        showError = list.items.some(item => item.error_message);
        const pageCount = Math.max(1, Math.ceil(list.total / limit));
        const pageText = pageCount > 1 ? ` Page ${Math.floor(offset / limit) + 1} / ${pageCount}.` : '';
        const empty = offset > 0 ? '<div class="empty-state">No records on this page. Use Previous to return.</div>'
            : filtered ? `<div class="empty-state">No request logs match these filters. <a href="${escape(clearUrl())}">Clear filters</a></div>` : `<div class="empty-state">No ${log ? escape(LOGS[log].toLowerCase()) : 'language-model request'} logs yet.</div>`;
        const meta = list.items.length ? `<p class="meta-line">Showing ${list.items.length} of ${list.total} ${filtered ? 'matching ' : ''}${list.total === 1 ? 'record' : 'records'}.${pageText}</p>` : '';
        results().innerHTML = `${meta}
            <div class="table-container" role="region" tabindex="0" aria-label="${escape(LOGS[log])} request logs">${list.items.length ? `<table class="request-log-table"><colgroup><col class="col-id"><col class="col-time"><col class="col-connector"><col class="col-status"><col class="col-tokens">${showUrl ? '<col class="col-url">' : ''}<col class="col-view"><col class="col-view">${showError ? '<col class="col-error">' : ''}</colgroup><thead><tr>${columns().map(label => (label === 'Tokens' ? '<th scope="col" title="Prompt / completion / total (cached prompt tokens)">Tokens (In / Out / Total)</th>' : `<th scope="col">${label}</th>`)).join('')}</tr></thead><tbody>${list.items.map(row).join('')}</tbody></table>` : empty}</div>`;
        // Next joins the button row in the donor position (after Previous); the rest of the toolbar is left as it was.
        if (offset + list.items.length < list.total) {
            const pages = content.querySelector('.control-toolbar .btn-row');
            const previous = pages.querySelector('[data-page="previous"]');
            const next = `<a class="btn-base btn-secondary" data-page="next" href="${escape(url({offset:String(offset + limit)}))}">Next</a>`;
            if (previous) previous.insertAdjacentHTML('afterend', next); else pages.insertAdjacentHTML('afterbegin', next);
        }
        content.querySelectorAll('[data-payload]').forEach(button => button.addEventListener('click',() => { openPayload(button.dataset.id,button.dataset.payload,button); }));
    };

    const start = async () => {
        content.innerHTML = `${toolbar()}<div class="control-results"><p role="status" class="meta-line">Loading requests…</p></div>`;
        bindFilters();
        loadPurposes();
        try {
            const list = await api('?' + listQuery());
            if (disposed) return;
            if (!Array.isArray(list.items) || !Number.isSafeInteger(list.total)) throw new Error('Request logs could not be loaded.');
            render(list);
        } catch (error) {
            if (disposed) return;
            results().innerHTML = `<p class="error" role="alert">${escape(error.message)}</p><p class="btn-row"><a class="btn-base btn-secondary" href="${escape(url({offset:offset ? String(offset) : ''}))}">Retry</a>${filtered ? `<a class="btn-base btn-secondary" href="${escape(clearUrl())}">Clear filters</a>` : ''}</p>`;
        }
        if (!params.has('record')) return;
        if (!validId(params.get('record')) || (params.has('payload') && !['request','result'].includes(params.get('payload')))) {
            content.querySelector('.control-toolbar').insertAdjacentHTML('afterend','<p class="error" role="alert">Invalid record link. Select a record from the list.</p>');
            return;
        }
        // A linked record opens even when it is not on this page; Close then returns focus to the page.
        const kind = params.get('payload') || 'request';
        await openPayload(params.get('record'),kind,content.querySelector('[data-payload="' + kind + '"][data-id="' + Number(params.get('record')) + '"]'));
    };
    start();
})();
