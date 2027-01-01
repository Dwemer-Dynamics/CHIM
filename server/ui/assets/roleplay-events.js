/** Shared read-only Activity scope filters, numbered paging and detail dialogs. Loaded once by every Activity tab, ahead of that tab's own script. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.roleplay-page');
    const content = document.querySelector('#roleplay-content');
    const form = document.querySelector('#activity-filters');
    const tab = root?.dataset.activityTab;
    if (!content || !form || !tab) return;
    const params = new URLSearchParams(location.search);
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const validScope = value => typeof value === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
    const count = value => Number.isSafeInteger(value) && value >= 0;
    // The Adventure view is the Adventure subtab of Events, so its links name tab=events&view=adventure.
    const route = tab === 'adventure' ? {tab:'events', view:'adventure'} : {tab};
    const url = values => root.dataset.uiBase + '/?' + new URLSearchParams({section:'roleplay', ...route, ...values});
    const routeInputs = Object.entries(route).map(([name, value]) => `<input type="hidden" name="${name}" value="${escape(value)}">`).join('');
    let dialog = null;
    let sequence = 0;

    // Closing a detail invalidates any reply still in flight for it.
    const closeDetail = () => { sequence++; dialog?.close(); dialog?.remove(); dialog = null; };

    // Retire in-flight reads on navigation. A page kept for the back/forward cache is emptied first, so the restored
    // snapshot never paints old records or status before it reloads.
    const requests = new AbortController();
    window.addEventListener('pagehide', event => {
        requests.abort();
        closeDetail();
        if (event.persisted) content.replaceChildren();
    });
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });

    // Switching scope or filters removes the previous records before the next page arrives. Reads stay retired, so if
    // the navigation is stopped or opens elsewhere, the reload link is the way back to the current view.
    form.addEventListener('submit', () => {
        requests.abort();
        closeDetail();
        content.innerHTML = `<p role="status">Loading activity…</p><p class="activity-recover">Still here? <a href="${escape(location.pathname + location.search)}">Reload this page</a></p>`;
    });

    // Reads never reuse a cached reply, and failures become messages a person can act on.
    const api = async path => {
        let response;
        let data = null;
        try {
            response = await fetch(root.dataset.apiBase + path, {
                cache:'no-store', headers:{Accept:'application/json'}, signal:requests.signal
            });
            data = await response.json().catch(error => { if (requests.signal.aborted) throw error; return null; });
        } catch (error) {
            if (requests.signal.aborted) throw error;
            throw new Error('The server could not be reached. Check that it is running, then retry.');
        }
        if (!response.ok) {
            throw new Error(typeof data?.error === 'string' && data.error ? data.error : `Activity could not be loaded (HTTP ${response.status}).`);
        }
        if (data === null || typeof data !== 'object') throw new Error('The server sent an unreadable reply. Retry.');
        return data;
    };

    // The explicit playthrough never falls back to another one; only an absent selection uses the active playthrough.
    const loadFilters = async (fields = '', allowNoScope = false) => {
        const explicit = params.get('playthrough')?.toLowerCase() ?? null;
        if (explicit !== null && !validScope(explicit)) throw new Error('Invalid save ID.');
        const [first, active] = await Promise.all([
            api('/playthrough?limit=500'), api('/playthrough?limit=1&filter[active]=true')
        ]);
        if (!Array.isArray(first.items) || !count(first.total) || first.items.length > first.total
            || !Array.isArray(active.items) || active.items.length > 1) throw new Error('Invalid playthrough list.');
        const choices = [...first.items];
        while (choices.length < first.total) {
            const next = await api('/playthrough?limit=500&offset=' + choices.length);
            if (!Array.isArray(next.items) || !next.items.length || next.total !== first.total
                || choices.length + next.items.length > first.total) throw new Error('Playthroughs changed. Reload this page.');
            choices.push(...next.items);
        }
        if (choices.some(item => !validScope(item?.playthrough_id))
            || new Set(choices.map(item => item.playthrough_id)).size !== choices.length) throw new Error('Invalid playthrough list.');
        const scope = explicit ?? active.items[0]?.playthrough_id ?? null;
        const known = scope === null || choices.some(item => item.playthrough_id === scope);
        if (requests.signal.aborted) return null;
        const filtered = /<(label|select)\b/.test(fields);
        form.innerHTML = `<input type="hidden" name="section" value="roleplay">${routeInputs}
            <label>Save<select name="playthrough"${allowNoScope ? '' : ' required'}>${window.SaveLabel.options(choices, known ? scope : null)}</select></label>
            ${fields}${filtered ? '<button type="submit">Apply</button>' : ''}`;
        // With no visible filter besides the save (Adventure) there is nothing to apply, so choosing a save opens it directly.
        if (!filtered) form.elements.namedItem('playthrough').addEventListener('change', () => form.requestSubmit());
        // The chosen save shows as a chip; "Switch save" reveals the select (save-label.js).
        window.SaveLabel.collapse(form.elements.namedItem('playthrough'), choices, {apiBase:root.dataset.apiBase});
        form.hidden = false;
        if (!known) throw new Error('The selected save no longer exists. Choose another save.');
        if (scope === null && !allowNoScope) {
            content.innerHTML = `<p role="status">${choices.length ? 'No save is playing now. Choose a save.' : 'No save has been made yet.'}</p>`;
        }
        return scope ?? (allowNoScope ? '' : null);
    };

    // A bookmarked offset snaps to its page, and one past the end is corrected once to the last page.
    const readPage = async (limit, read, pageUrl) => {
        const raw = params.get('offset') ?? '0';
        let offset = Number(raw);
        if (!/^(0|[1-9][0-9]*)$/.test(raw) || !count(offset)) throw new Error('Invalid page offset.');
        offset -= offset % limit;
        const checkedRead = async () => {
            const result = await read(offset);
            if (!count(result.total) || !Array.isArray(result.items) || result.items.length > limit) {
                throw new Error('Invalid activity page. Reload to try again.');
            }
            return result;
        };
        let result = await checkedRead();
        if (offset > 0 && offset >= result.total) {
            offset = Math.max(0, Math.ceil(result.total / limit) - 1) * limit;
            result = await checkedRead();
            if (offset > 0 && offset >= result.total) throw new Error('Activity changed while loading. Reload to try again.');
        }
        if (!requests.signal.aborted && String(offset) !== raw) history.replaceState(null, '', pageUrl(offset));
        return {result, offset};
    };

    // Up to ten pages are all listed; longer logs show the first, the last and two neighbors each side.
    const pagination = (label, offset, total, limit, pageUrl) => {
        const current = offset / limit + 1;
        const last = Math.max(1, Math.ceil(total / limit));
        const pages = new Set([1, last]);
        const start = last <= 10 ? 1 : Math.max(1, current - 2);
        const end = last <= 10 ? last : Math.min(last, current + 2);
        for (let page = start; page <= end; page++) pages.add(page);
        const sorted = [...pages].sort((a, b) => a - b);
        const numbered = sorted.map((page, index) => {
            const gap = index > 0 && page > sorted[index - 1] + 1 ? '<span aria-hidden="true">…</span>' : '';
            return gap + (page === current
                ? `<span aria-current="page"><span class="visually-hidden">Page </span>${page}</span>`
                : `<a href="${escape(pageUrl((page - 1) * limit))}" aria-label="Page ${page}">${page}</a>`);
        }).join('');
        const paging = last > 1 ? `${numbered}${current < last ? `<a href="${escape(pageUrl(offset + limit))}">Next</a>` : ''}
            <span class="activity-page-count">Page ${current} of ${last}</span>` : '';
        return `<nav class="event-actions activity-pages" aria-label="${escape(label)}">${current > 1 ? `<a href="${escape(pageUrl(offset - limit))}">Previous</a>` : ''}
            ${paging}<a href="${escape(pageUrl(offset))}">Refresh</a></nav>`;
    };

    // A failed view offers the same request again or a clean start; an abandoned page shows nothing.
    const showError = error => {
        if (requests.signal.aborted) return;
        closeDetail();
        content.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p><p class="activity-recover"><a href="${escape(location.href)}">Retry</a> · <a href="${escape(url({}))}">Reset filters</a></p>`;
    };

    // The address names the open record and its validated playthrough, so a reloaded or shared link reopens the same detail
    // on the same timeline even after the active playthrough changes. Closing drops the record but keeps the playthrough.
    const syncRecord = (record, scope) => {
        const next = new URLSearchParams(location.search);
        next.delete('record');
        next.delete('view');
        if (validScope(scope)) next.set('playthrough', scope);
        for (const [key, value] of Object.entries(record ?? {})) next.set(key, value);
        history.replaceState(null, '', location.pathname + '?' + next);
    };

    // One modal detail at a time. Close, Escape and the backdrop return focus to the control that opened it.
    // Opening never writes a malformed link to the address, and closing its error clears the selectors it arrived with.
    const openDetail = ({title, loading, record = null, scope = null, opener = null}) => {
        closeDetail();
        const read = ++sequence;
        const current = document.createElement('dialog');
        dialog = current;
        current.className = 'event-dialog';
        current.setAttribute('aria-labelledby', 'activity-detail-title');
        current.innerHTML = '<header class="chim-dialog-head"><h2 id="activity-detail-title"></h2><div class="event-actions"></div><button type="button" class="chim-dialog-close" aria-label="Close">&times;</button></header><p role="status"></p><pre></pre><footer class="chim-dialog-foot"><button type="button" class="btn-cancel" data-close>Close</button></footer>';
        const heading = current.querySelector('h2');
        const status = current.querySelector('[role=status]');
        heading.textContent = title;
        status.textContent = loading;
        const live = () => !requests.signal.aborted && read === sequence && current.isConnected;
        const dismiss = () => {
            if (dialog !== current) return;
            closeDetail();
            syncRecord(null, scope);
            (opener?.isConnected ? opener : root).focus();
        };
        for (const close of current.querySelectorAll('.chim-dialog-close, [data-close]')) close.addEventListener('click', dismiss);
        current.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
        // Only a pointer press and release that both land outside the dialog box count as a backdrop click, so the
        // dialog's own padding and a text selection dragged past its edge never dismiss it.
        const outside = event => {
            const box = current.getBoundingClientRect();
            return event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom;
        };
        let pressedOutside = false;
        current.addEventListener('pointerdown', event => { pressedOutside = event.target === current && outside(event); });
        current.addEventListener('click', event => {
            const backdrop = pressedOutside && event.target === current && outside(event);
            pressedOutside = false;
            if (backdrop) dismiss();
        });
        root.append(current);
        current.showModal();
        if (record) syncRecord(record, scope);
        return {
            node:current, heading, status, body:current.querySelector('pre'), actions:current.querySelector('header div'), live,
            fail:(error, suffix = '') => { if (live()) { status.className = 'error'; status.textContent = error.message + suffix; } }
        };
    };

    // Page actions join the filter bar once a playthrough is chosen: at its right by default, or first in the row where the
    // donor puts them (Events' Auto Refresh). They are buttons or links, never submit controls, so they cannot change the filters.
    const addTools = (html, start = false) => {
        if (requests.signal.aborted || !html) return null;
        form.querySelector('.activity-tools')?.remove();
        form.insertAdjacentHTML(start ? 'afterbegin' : 'beforeend', `<div class="activity-tools${start ? ' activity-tools-start' : ''}">${html}</div>`);
        return form.querySelector('.activity-tools');
    };

    // A donor operation with no CHIM contract is named with its reason, and offers no control.
    const unavailable = (label, items) => `<details class="activity-unavailable"><summary>${escape(label)}</summary><ul>${items.map(([name, reason]) => `<li><strong>${escape(name)}</strong>: ${escape(reason)}</li>`).join('')}</ul></details>`;

    window.ChimRoleplayActivity = {addTools, api, count, escape, loadFilters, openDetail, pagination, params, readPage, showError, unavailable, url, signal:requests.signal};
})();

/**
 * Lists and inspects recorded events only within the selected playthrough, with each event's status for prompts,
 * a live view of the newest events and the reference of every event type. Runs on the Events tab only.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    if (document.querySelector('.roleplay-page')?.dataset.activityTab !== 'events') return;
    const content = document.querySelector('#roleplay-content');
    if (!window.ChimRoleplayActivity) {
        content.innerHTML = '<p class="error" role="alert">The Activity script did not load, so no events were requested. Reload this page.</p>';
        return;
    }
    const {addTools, api, escape, loadFilters, openDetail, pagination, params, readPage, showError, url, signal} = window.ChimRoleplayActivity;
    const validId = id => /^[1-9][0-9]*$/.test(String(id)) && Number.isSafeInteger(Number(id));
    let scope = null;
    // Deleting is done by roleplay-event-edits.js on the paged view (select rows, Delete latest, Recently deleted).
    const pageRoot = document.querySelector('.roleplay-page');
    const preferenceKey = pageRoot.dataset.uiBase + ':event-log:hidden-types';
    const thoughtsPreferenceKey = pageRoot.dataset.uiBase + ':event-log:show-private-thoughts';
    let hidden = [];
    let showThoughts = true;
    try {
        const saved = JSON.parse(localStorage.getItem(preferenceKey));
        if (Array.isArray(saved)) hidden = [...new Set(saved.filter(name => typeof name === 'string' && name.trim()))];
        const savedThoughts = localStorage.getItem(thoughtsPreferenceKey);
        if (savedThoughts === '0') showThoughts = false;
    } catch { /* Storage can be disabled. Keep the log readable. */ }
    pageRoot.classList.toggle('thoughts-hidden', !showThoughts);

    // Restart at the newest page so live polling, totals and row selection all use the same filter.
    const changeHidden = names => {
        try {
            if (names.length) localStorage.setItem(preferenceKey, JSON.stringify(names));
            else localStorage.removeItem(preferenceKey);
        } catch {
            document.querySelector('[data-hide-error]').textContent = 'Allow browser storage to save hidden event types.';
            return;
        }
        const next = new URL(location.href);
        next.searchParams.set('playthrough', scope);
        next.searchParams.delete('offset');
        next.searchParams.delete('record');
        if (names.includes(next.searchParams.get('event_type'))) next.searchParams.delete('event_type');
        location.replace(next);
    };

    // Filter the detail read itself by both event ID and timeline; never fetch an unscoped record first.
    const openEvent = async (id, opener = null) => {
        const valid = validId(id);
        const view = openDetail({title:valid ? 'Event #' + Number(id) : 'Event', loading:'Loading event…', record:valid ? {record:String(Number(id))} : null, scope, opener});
        try {
            if (!valid) throw new Error('Invalid event link.');
            const result = await api('/context-event?' + new URLSearchParams({limit:'1', 'filter[id]':String(id), 'filter[playthrough_id]':scope}));
            if (!view.live()) return;
            const item = result.items?.[0];
            if (!item || item.playthrough_id !== scope || Number(item.id) !== Number(id)) throw new Error('Event not found in the selected playthrough.');
            view.status.textContent = '';
            view.node.classList.add('event-detail-dialog');
            view.body.before(eventSummary(item));
            const raw = document.createElement('details');
            raw.className = 'event-raw';
            raw.innerHTML = '<summary>Raw Data</summary>';
            view.body.before(raw);
            raw.append(view.body);
            view.body.textContent = JSON.stringify(item, null, 2);
            view.raw = raw;
            showThought(view, item, scope);
        } catch (error) { view.fail(error); }
    };

    // The private thought behind one spoken NPC line is read separately, only after its event was confirmed on the
    // selected playthrough. The server decides who may see it; this only skips rows that can never have one (other
    // types, a line not yet or never spoken, or no NPC speaker). Any refusal, absence or failure shows nothing.
    const thoughtEligible = item => item.event_type === 'dialogue' && item.dialogue_status === 'spoken'
        && Array.isArray(item.characters_present)
        && item.characters_present.some(entry => entry?.role === 'speaker' && !entry.player && Number.isSafeInteger(entry.character_id));
    const showThought = async (view, item, owner) => {
        if (!thoughtEligible(item) || !validId(item.id)) return;
        let thought;
        try {
            thought = await api(`/context-event/${Number(item.id)}/private-thought?` + new URLSearchParams({playthrough_id:owner}));
        } catch { return; }
        if (!view.live() || owner !== scope || typeof thought?.text !== 'string' || !thought.text.trim()) return;
        const block = document.createElement('section');
        block.className = 'event-private-thought';
        block.setAttribute('aria-labelledby', 'activity-thought-title');
        block.style.cssText = 'margin:0 0 12px;padding:8px 10px;border-left:3px solid rgba(230,183,108,.7);background:rgba(19,24,31,.72);border-radius:4px';
        const title = document.createElement('h3');
        title.id = 'activity-thought-title';
        title.style.cssText = 'margin:0 0 4px;font-size:1rem';
        const name = typeof thought.owner === 'string' && thought.owner.trim() ? thought.owner.trim() : '';
        title.textContent = name ? `Private Thought · ${name}` : 'Private Thought';
        const text = document.createElement('p');
        text.style.cssText = 'margin:0;white-space:pre-wrap;overflow-wrap:anywhere';
        text.textContent = thought.text;
        block.append(title, text);
        (view.raw ?? view.body).before(block);
    };

    // Loads private thoughts for every eligible spoken NPC dialogue row on the current page in one batch call,
    // attaching each as a subtle subtext line under its spoken text. Refusals or failures stay silent.
    let thoughtBatchGen = 0;
    let lastShownList = null;
    let lastShownItems = [];
    const loadRowThoughts = async (list, items, owner, missingOnly = false) => {
        if (!showThoughts || !list || !owner || !Array.isArray(items) || !items.length) return;
        const ids = [];
        for (const item of items) {
            if (!item || !thoughtEligible(item) || !validId(item.id)) continue;
            const id = Number(item.id);
            if (missingOnly && list.querySelector(`tr[data-row="${id}"] .event-row-thought`)) continue;
            ids.push(id);
        }
        if (!ids.length) return;
        const gen = ++thoughtBatchGen;
        let result;
        try {
            const query = new URLSearchParams({playthrough_id:owner, ids:ids.slice(0, 100).join(',')});
            result = await api('/context-event/private-thoughts?' + query);
        } catch { return; }
        if (signal.aborted || gen !== thoughtBatchGen || owner !== scope || !result?.items || typeof result.items !== 'object') return;
        for (const [rawId, entry] of Object.entries(result.items)) {
            if (!validId(rawId) || typeof entry?.text !== 'string' || !entry.text.trim()) continue;
            const cell = list.querySelector(`tr[data-row="${Number(rawId)}"] td.event-text-cell`);
            if (!cell || cell.querySelector('.event-row-thought')) continue;
            const block = document.createElement('div');
            block.className = 'event-row-thought';
            const ownerName = typeof entry.owner === 'string' && entry.owner.trim() ? entry.owner.trim() : '';
            block.title = ownerName ? `Private Thought · ${ownerName}: ${entry.text}` : `Private Thought: ${entry.text}`;
            const icon = document.createElement('span');
            icon.className = 'event-row-thought-icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = '\u{1F4AD}';
            const text = document.createElement('span');
            text.className = 'event-row-thought-text';
            text.textContent = entry.text;
            block.append(icon, text);
            cell.append(block);
        }
    };

    // What the server worked out for the event: whether prompts are offered it, and the reason when they are not.
    const STATUS_LABELS = {stored:'Stored', filtered:'Filtered', expired:'Expired'};
    const statusCell = item => {
        const status = item._display?.status;
        // The reason is a tooltip so the column stays narrow; View shows it in full.
        return `<strong title="${escape(status?.reason ?? 'The server sent no status for this event.')}">${escape(STATUS_LABELS[status?.state] ?? 'Unknown')}</strong>`;
    };

    // The donor's Events column: a payload's own text when it has one (with its speaker), otherwise the start of the
    // stored payload JSON. Either way it is a preview; View shows the whole record.
    const payloadPreview = payload => {
        if (payload && typeof payload === 'object' && !Array.isArray(payload) && typeof payload.text === 'string' && payload.text.trim()) {
            const name = [payload.speaker_name, payload.speaker].find(value => typeof value === 'string' && value.trim());
            const speaker = name ? name.trim() + ': ' : '';
            const text = speaker + payload.text;
            return {text:Array.from(text).length > 400 ? Array.from(text).slice(0, 400).join('') + '…' : text, json:false};
        }
        return {text:(JSON.stringify(payload, null, 2) ?? '').slice(0, 400), json:true};
    };

    // The readable part of the event dialog: the same facts as its table row, as labelled values.
    // The viewer's local date and time in the UI's one format, ["Dec 20, 2026", "11:44 PM"], or the stored value when it does not parse.
    const timeParts = value => {
        const date = new Date(Date.parse(value));
        if (!Number.isFinite(date.getTime())) return [value, ''];
        return [date.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'}), date.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'})];
    };
    const timeText = value => timeParts(value).filter(Boolean).join(' ');
    const eventSummary = item => {
        const people = [item._display?.people, item.characters_present].find(Array.isArray) ?? [];
        const names = people.map(person => person?.name || (person?.player ? 'Player' : 'NPC #' + person?.character_id)).join(', ');
        const clock = [item._display?.clock?.date, item._display?.clock?.time].filter(Boolean).join(', ');
        const facts = [
            ['Type', item.event_type],
            ['Text', payloadPreview(item.payload).text],
            ['People Present', names || 'None'],
            ['Tamrielic Time', clock || 'Not recorded'],
            ['Time', timeText(item.recorded_at)],
            ['Location', item._display?.location || 'Not recorded'],
            ['Prompt Status', [STATUS_LABELS[item._display?.status?.state] ?? 'Unknown', item._display?.status?.reason].filter(Boolean).join(': ')],
        ];
        const list = document.createElement('dl');
        list.className = 'response-facts';
        list.style.marginBottom = '12px';
        list.innerHTML = facts.map(([term, value]) => `<div><dt>${escape(term)}</dt><dd>${escape(value ?? '')}</dd></div>`).join('');
        return list;
    };

    const {apiRoot, uiBase} = document.querySelector('.roleplay-page').dataset;
    const personRow = person => {
        const name = person?.name || (person?.player ? 'Player' : 'NPC #' + person?.character_id);
        const id = person?.portrait_image_id;
        const fallback = uiBase + '/assets/npc-default.png';
        const src = /^[0-9a-f-]{36}$/i.test(id) ? apiRoot + '/gallery/file/' + id + '?npc_portrait=1' : fallback;
        return `<span class="event-person"><img src="${escape(src)}" alt="" width="22" height="22" onload="this.classList.toggle('saved-headshot',(this.naturalWidth===768 || this.naturalWidth===576) &amp;&amp; this.naturalHeight===768)" loading="lazy" decoding="async" data-fallback="${escape(fallback)}" onerror="this.onerror=null;this.src=this.dataset.fallback"><span>${escape(name)}</span></span>`;
    };

    // Missing optional display fields degrade to their stored IDs instead of failing the whole page.
    const row = (item, fresh, selectable) => {
        const people = [item._display?.people, item.characters_present].find(Array.isArray) ?? [];
        const preview = payloadPreview(item.payload);
        const [utcDate, utcTime] = timeParts(item.recorded_at);
        const select = selectable ? `<td class="event-select">${validId(item.id) ? `<input type="checkbox" data-select="${Number(item.id)}" aria-label="Select event #${Number(item.id)}">` : ''}</td>` : '';
        return `<tr${fresh ? ' class="activity-fresh"' : ''} data-row="${escape(item.id)}">${select}<td>${fresh ? '<strong class="activity-new">New</strong><br>' : ''}<span class="activity-tag">${escape(item.event_type)}</span><br><small class="muted">${escape(item.dialogue_status)}</small></td>
            <td class="event-text-cell">${preview.json ? `<pre>${escape(preview.text)}</pre>` : `<span class="activity-text">${escape(preview.text)}</span>`}</td>
            <td>${people.map(personRow).join('')}</td>
            <td class="event-clock">${escape(item._display?.clock?.date)}<br><small class="muted" title="gamets ${escape(item.gamets)}">${escape(item._display?.clock?.time)}</small></td><td class="event-utc" title="${escape(item.recorded_at)}">${escape(utcDate)}${utcTime ? `<br><small class="muted">${escape(utcTime)}</small>` : ''}</td>
            <td>${escape(item._display?.location || (item.location_id === null ? 'Not recorded' : '#' + item.location_id))}</td>
            <td>${statusCell(item)}</td>
            <td><div class="event-record"><span>#${escape(item.id)}</span>${validId(item.id) ? `<button type="button" class="btn-linklike" data-event="${Number(item.id)}" aria-label="View full record #${Number(item.id)}">View</button>` : '<small>ID exceeds safe range</small>'}</div></td></tr>`;
    };

    // The table of one page of events in the donor's column order; a row the live view sees for the first time is marked New.
    // The paged view adds a selection column for deleting; the live view never offers it.
    const table = (items, emptyText, fresh = () => false, selectable = false) => items.length
        ? `<div class="table-container" tabindex="0" role="region" aria-label="Events"><table class="activity-table"><thead><tr>${selectable ? '<th scope="col" class="event-select"><input type="checkbox" data-select-all aria-label="Select every event on this page"></th>' : ''}${['Type','Text','People Present','Tamrielic Time','Time','Location','Prompt Status','Record'].map(label => `<th scope="col">${label}</th>`).join('')}</tr></thead><tbody>${items.map(item => row(item, fresh(item), selectable)).join('')}</tbody></table></div>`
        : `<p class="activity-empty">${escape(emptyText)}</p>`;

    // Replaces only the list, so the controls and the open reference stay as they are. Keyboard focus returns to the
    // same row's button, or to the table region when that row is gone, and the table keeps its scroll position.
    const showList = (list, html) => {
        const active = list.contains(document.activeElement) ? document.activeElement : null;
        const focused = active?.dataset?.event;
        const region = list.querySelector('.table-container');
        const scroll = region ? [region.scrollTop, region.scrollLeft] : null;
        list.innerHTML = html;
        // Include historical plugin types and keep Hide usable if the registry is unavailable.
        const picker = document.querySelector('[data-hide-type]');
        const known = new Set([...picker.options].map(option => option.value));
        for (const tag of list.querySelectorAll('.activity-tag')) {
            const name = tag.textContent;
            if (name && !known.has(name)) {
                picker.add(new Option(name, name));
                known.add(name);
            }
        }
        list.querySelectorAll('[data-event]').forEach(button => button.addEventListener('click', () => { openEvent(button.dataset.event, button); }));
        const next = list.querySelector('.table-container');
        if (next && scroll) [next.scrollTop, next.scrollLeft] = scroll;
        if (active) (focused && list.querySelector(`[data-event="${Number(focused)}"]`) || next)?.focus({preventScroll:true});
    };

    // The reference of every event type, read once when it is first opened: it is the same for every playthrough.
    const fieldLine = field => `<code>${escape(field.name)}</code> ${escape(field.type)}${field.options ? ' (' + escape(field.options.join(', ')) + ')' : ''}${field.required ? ', required' : ''}${field.description ? ': ' + escape(field.description) : ''}`;
    const SEEN_BY = {present:'NPCs present', present_or_party:'NPCs taking part and the party', everyone:'Every NPC', own_npc:'Only its own NPC', never:'Nobody'};
    const referenceRow = type => `<tr><td><code>${escape(type.name)}</code><br><small>${type.source === 'plugin' ? 'Plugin ' + escape(type.plugin_id) : 'Core'} · recorded by the ${escape(type.recorded_by)}</small></td>
        <td>${escape(type.description)}${type.roles?.length ? '<br><small>Needs a character with the role: ' + escape(type.roles.join(', ')) + '</small>' : ''}</td>
        <td>${(type.fields ?? []).map(fieldLine).join('<br>')}</td><td>${escape(SEEN_BY[type.visible_to] ?? type.visible_to)}</td>
        <td>${type.include_switch ? '<code>' + escape(type.include_switch) + '</code>' + (type.included === false ? '<br><small>Off</small>' : '') : 'None'}</td>
        <td>${type.lifetime_hours === null ? 'Never expires' : escape(type.lifetime_hours) + ' game hours'}</td></tr>`;
    // The registry is the same for every playthrough, so one successful read serves the type filter and the reference.
    let registry = null;
    const readRegistry = () => registry ??= api('/event-types/registry').then(reference => {
        if (!Array.isArray(reference.items)) throw new Error('The server sent an unreadable event type reference.');
        return reference;
    }).catch(error => { registry = null; throw error; });
    // The exact type filter lists the registered types; an unreadable registry falls back to typing the exact name.
    const typeField = (eventType, reference) => {
        const names = reference ? [...new Set(reference.items.map(type => type?.name).filter(name => typeof name === 'string' && name))].sort() : null;
        if (!names) return `<label>Type<input name="event_type" value="${escape(eventType)}" placeholder="Any type"></label>`;
        if (eventType && !names.includes(eventType)) names.unshift(eventType);
        return `<label>Type<select name="event_type"><option value="">All types</option>${names.map(name => `<option value="${escape(name)}"${name === eventType ? ' selected' : ''}>${escape(name)}</option>`).join('')}</select></label>`;
    };
    const loadReference = async panel => {
        const body = panel.querySelector('div');
        if (panel.dataset.loaded || !panel.open) return;
        panel.dataset.loaded = '1';
        try {
            const reference = await readRegistry();
            body.innerHTML = `<div class="table-container" tabindex="0" role="region" aria-label="Event type reference"><table><thead><tr>${['Type','Meaning','Payload fields','Seen by','Include switch','Lifetime'].map(label => `<th scope="col">${label}</th>`).join('')}</tr></thead><tbody>${reference.items.map(referenceRow).join('')}</tbody></table></div>`;
        } catch (error) {
            if (signal.aborted) return;
            delete panel.dataset.loaded;
            body.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p>`;
        }
    };
    const referencePanel = '<details class="activity-note" data-event-reference><summary>Event Type Reference</summary><div><p role="status">Loading event types…</p></div></details>';

    // Reads one page of the selected playthrough; the live view asks for the most recently recorded events instead of a page of the log.
    const readEvents = async (q, eventType, order) => {
        const query = new URLSearchParams({limit:'50', 'filter[playthrough_id]':scope, q, ...order});
        if (eventType) query.set('filter[event_type]', eventType);
        for (const name of hidden) query.append('hide_type[]', name);
        const result = await api('/context-event?' + query);
        if (!Array.isArray(result.items) || result.items.some(item => item?.playthrough_id !== scope)) throw new Error('The API returned an event outside the selected playthrough.');
        return result;
    };

    // Live: the 50 most recently recorded events are read again every five seconds. There is no cursor, so an event
    // that commits late still shows as long as it is among them. Reading stops while paused, while the tab is hidden
    // and while a record is open, and one failed read pauses it with the reason.
    const LIVE_INTERVAL = 5000;
    // Only one read is in flight at a time. Pausing, hiding the tab or opening a record discards a read still in
    // flight, and a refresh asked for meanwhile runs as soon as it settles. The time of the last update sits outside
    // the status region, so screen readers hear a change in the counts, not every five-second update.
    const runLive = (q, eventType, list, button, status, updated) => {
        const firstSeen = new Map();
        let tick = 0;
        let paused = false;
        let timer = null;
        let reading = false;
        let again = false;
        let generation = 0;
        let shown = null;
        const waiting = () => paused || document.hidden || document.querySelector('.event-dialog') !== null;
        const schedule = () => { clearTimeout(timer); timer = null; if (!signal.aborted) timer = setTimeout(refresh, LIVE_INTERVAL); };
        const announce = (text, time = '') => {
            if (status.textContent !== text) status.textContent = text;
            updated.textContent = time;
        };
        const setPaused = (value, note) => {
            paused = value;
            if (paused) { generation++; clearTimeout(timer); timer = null; }
            button.textContent = paused ? 'Resume' : 'Pause';
            button.setAttribute('aria-pressed', String(paused));
            if (note) announce(note);
        };
        const refresh = async () => {
            clearTimeout(timer);
            timer = null;
            if (signal.aborted) return;
            if (reading) { again = true; return; }
            if (waiting()) { schedule(); return; }
            reading = true;
            again = false;
            const read = generation;
            try {
                const result = await readEvents(q, eventType, {offset:'0', order:'-id'});
                if (signal.aborted) return;
                if (read === generation && !waiting()) {
                    for (const item of result.items) if (!firstSeen.has(item.id)) firstSeen.set(item.id, tick);
                    // A row stays marked for three reads after it first appeared; nothing is marked on the first read.
                    const html = table(result.items, q || eventType || hidden.length ? 'No events in this playthrough match these filters.' : 'No events are recorded in this playthrough yet.',
                        item => firstSeen.get(item.id) > 0 && tick - firstSeen.get(item.id) < 3);
                    const changed = html !== shown;
                    if (changed) { showList(list, html); shown = html; }
                    lastShownList = list;
                    lastShownItems = result.items;
                    loadRowThoughts(list, result.items, scope, !changed);
                    announce(`Live · ${result.total} events · newest ${result.items.length} by recording order`, ` · updated ${new Date().toLocaleTimeString()}`);
                    tick++;
                } else again = true;
            } catch (error) {
                if (signal.aborted) return;
                if (read === generation) setPaused(true, 'Paused: ' + error.message);
                else again = true;
            } finally {
                reading = false;
            }
            if (signal.aborted) return;
            // A discarded or overlapped read tries again now; refresh waits on its own while paused, hidden or a record is open.
            if (again && !paused) refresh(); else schedule();
        };
        button.addEventListener('click', () => {
            setPaused(!paused, paused ? 'Resuming…' : 'Paused. Events are still recorded; Resume shows them.');
            if (!paused) refresh();
        });
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) generation++;
            else if (!paused) refresh();
        }, {signal});
        signal.addEventListener('abort', () => { clearTimeout(timer); timer = null; });
        return refresh();
    };

    const render = async () => {
        const q = params.get('q') || '';
        const eventType = params.get('event_type') || '';
        const live = params.get('live') === '1';
        const types = await readRegistry().catch(() => null);
        if (signal.aborted) return;
        scope = await loadFilters(`${typeField(eventType, types)}<label>Search<input name="q" type="search" value="${escape(q)}"></label>${live ? '<input type="hidden" name="live" value="1">' : ''}`);
        if (signal.aborted || !scope) return;
        const pageUrl = (offset, record) => url({playthrough:scope, q, event_type:eventType, offset:String(offset), ...(record ? {record} : {})});
        // The donor toolbar starts with Auto Refresh, or Stop Live and the LIVE marker while it runs; Pause sits by the pages.
        addTools(live
            ? `<a class="button btn-secondary activity-button" href="${escape(pageUrl(0))}">Stop Live</a><span class="activity-live-indicator">Live</span>`
            : `<a class="button btn-secondary activity-button" href="${escape(url({playthrough:scope, q, event_type:eventType, live:'1'}))}" title="Toggle live monitoring">Auto Refresh</a>`, true);
        const form = document.querySelector('#activity-filters');
        const options = [...(form.elements.event_type.options ?? [])].filter(option => option.value && !hidden.includes(option.value));
        // Hide Type sits beside Type, so both type filters stay on the first toolbar row.
        const typeLabel = form.elements.event_type?.closest('label');
        (typeLabel ?? form).insertAdjacentHTML(typeLabel ? 'afterend' : 'beforeend', `
            <label>Hide Type<select data-hide-type><option value="">None</option>${options.map(option => `<option>${escape(option.value)}</option>`).join('')}</select></label>
            <label class="event-thoughts-toggle"><input type="checkbox" data-show-thoughts${showThoughts ? ' checked' : ''}><span>Private Thoughts</span></label>
            ${hidden.map(name => `<button type="button" data-show-type="${escape(name)}">Show <span class="chim-keep-case">${escape(name)}</span></button>`).join('')}
            ${hidden.length > 1 ? '<button type="button" data-clear-hidden>Show all types</button>' : ''}
            <span role="alert" data-hide-error></span>`);
        const thoughtsToggle = form.querySelector('[data-show-thoughts]');
        thoughtsToggle?.addEventListener('change', () => {
            showThoughts = thoughtsToggle.checked;
            pageRoot.classList.toggle('thoughts-hidden', !showThoughts);
            try { localStorage.setItem(thoughtsPreferenceKey, showThoughts ? '1' : '0'); } catch { /* Storage can be disabled. */ }
            if (showThoughts && lastShownList) loadRowThoughts(lastShownList, lastShownItems, scope, true);
        });
        const picker = form.querySelector('[data-hide-type]');
        picker.addEventListener('change', () => {
            if (picker.value) changeHidden([...hidden, picker.value]);
            picker.value = '';
        });
        form.querySelectorAll('[data-show-type]').forEach(button => {
            button.addEventListener('click', () => changeHidden(hidden.filter(name => name !== button.dataset.showType)));
        });
        form.querySelector('[data-clear-hidden]')?.addEventListener('click', () => changeHidden([]));
        if (live) {
            content.innerHTML = `<div class="activity-pager"><div class="event-actions"><button type="button" data-live-pause aria-pressed="false">Pause</button></div></div>
                <p class="activity-summary"><span role="status" data-live-status>Loading events…</span><span data-live-updated></span></p>${referencePanel}<div data-event-list></div>`;
        } else {
            const {result:list, offset} = await readPage(50, offset => readEvents(q, eventType, {offset:String(offset), event_order:'log'}),
                offset => pageUrl(offset, validId(params.get('record')) ? params.get('record') : null));
            if (signal.aborted) return;
            content.innerHTML = `<div class="activity-pager">${pagination('Event pages', offset, list.total, 50, pageUrl)}</div>
                <p class="activity-summary">${list.total} events</p>${referencePanel}<div data-event-list></div>`;
            const listEl = content.querySelector('[data-event-list]');
            showList(listEl, table(list.items, q || eventType || hidden.length ? 'No events in this playthrough match these filters.' : 'No events are recorded in this playthrough.', () => false, true));
            lastShownList = listEl;
            lastShownItems = list.items;
            loadRowThoughts(listEl, list.items, scope, false);
            // roleplay-event-edits.js adds the delete controls to this page of events.
            document.dispatchEvent(new CustomEvent('chim:eventlog-page', {detail:{scope, content, list:listEl, total:list.total}}));
        }
        // Auto Refresh (or Stop Live) sits with the page's Refresh link, or before Pause while live.
        const tools = form.querySelector('.activity-tools');
        const pages = content.querySelector('.activity-pager > nav.activity-pages, .activity-pager > .event-actions:not(.event-edit-bar)');
        if (tools && pages) {
            tools.classList.remove('activity-tools-start');
            if (live) pages.prepend(tools);
            else pages.lastElementChild.before(tools);
        }
        const reference = content.querySelector('[data-event-reference]');
        reference.addEventListener('toggle', () => { loadReference(reference); });
        if (live) {
            await runLive(q, eventType, content.querySelector('[data-event-list]'), content.querySelector('[data-live-pause]'), content.querySelector('[data-live-status]'), content.querySelector('[data-live-updated]'));
        }
        if (params.has('record')) {
            const id = params.get('record');
            await openEvent(id, validId(id) ? content.querySelector(`[data-event="${Number(id)}"]`) : null);
        }
    };
    render().catch(showError);
})();
