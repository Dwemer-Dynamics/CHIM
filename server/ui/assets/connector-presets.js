/**
 * Service presets for the TTS and STT configuration tabs: one fixed entry per service this server runs, in place of the
 * free New / Import / Clone / Delete / Export workflow. It loads before the family controller (tts-connectors.js or
 * connectors.js + stt-connectors.js) and the workbench, and never writes a record itself:
 *   - Every running service is listed with its icon (the workbench catalog and art), configured or not.
 *   - A service's primary preset is one saved record, chosen deterministically: assigned in Settings first, then used
 *     by profiles (TTS), then the lowest ID. Every other saved record (a duplicate, or a service this server does not
 *     run) stays as it is and opens by its own record link (not listed in the sidebar); the existing generic
 *     editor still manages them. Where a record is used or assigned is not shown. Nothing is deleted, merged, overwritten or retargeted.
 *   - Opening an unconfigured service shows the controller's own new draft for that service only (?new=1&preset=<id>);
 *     nothing is written until its Configure button. Configure re-reads every saved record first, refuses when the
 *     service already has one or the list could not be read completely, and holds a per-service browser lock until the
 *     controller's save finishes, so two tabs cannot both create it. A plain ?new=1 opens no draft here.
 *   - A preset keeps its service: the Service label and tile row are hidden, and a save whose endpoint now names another service
 *     (Parakeet and OpenAI Whisper share a driver) is refused.
 *   - A card shows the service only, plus a status when it is known to be true: "API key" for a cloud service whose
 *     pinned key the server's read-only readiness check reports as usable, and "Connected" for a local service after an
 *     explicit test succeeded on this page (kept 30 minutes, dropped when the connector is saved or its saved
 *     values differ). Nothing here contacts a provider; without such a signal no status is shown.
 *   - A preset's editor is titled by its service and hides the Name field; the stored label is kept as it is (new
 *     presets take it from the existing initialization). Other saved connectors keep their Name field.
 * Saved IDs, fields, dirty tracking, tests and API key handling stay the controller's own.
 */
(() => {
    'use strict';
    const root = document.querySelector('.connectors-page');
    const entity = root?.dataset.entity;
    if (!root || !['tts-connector','stt-connector'].includes(entity)) return;
    const content = root.querySelector('#connector-content');
    const panel = root.querySelector('.connector-list-panel');
    if (!content || !panel) return;
    const isTts = entity === 'tts-connector';
    const noun = isTts ? 'TTS' : 'STT';
    const tab = root.dataset.tab;
    const uiBase = root.dataset.uiBase;
    const apiBase = root.dataset.apiBase;
    const SERVICE_ID = /^[a-z0-9-]{1,40}$/;
    const PAGE = 50;
    const MAX_PAGES = 40;
    const validId = (value) => Number.isSafeInteger(value) && value > 0 && value <= 2147483647;
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g,(c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const pageUrl = (values = {}) => uiBase + '/configuration?' + new URLSearchParams({tab,...values});
    const recordUrl = (id) => pageUrl({record:String(id)});
    const presetUrl = (service) => pageUrl({new:'1',preset:service});
    const legacyEditor = `${uiBase}/entity/${entity}`;

    // A plain New (?new=1 without a service preset) opens no draft: the page shows the services instead.
    const params = new URLSearchParams(window.location.search);
    let presetId = '';
    let plainNewRefused = false;
    if (params.get('new') === '1') {
        presetId = String(params.get('preset') || '');
        if (!SERVICE_ID.test(presetId)) {
            presetId = '';
            plainNewRefused = true;
            params.delete('new');
            params.delete('preset');
            window.history.replaceState(window.history.state,'',window.location.pathname + '?' + params + window.location.hash);
        }
    }
    const currentRecord = () => {
        const value = new URLSearchParams(window.location.search);
        const id = Number(value.get('record'));
        return value.get('new') === '1' || !validId(id) ? null : id;
    };

    const getJson = async (path) => {
        const response = await fetch(apiBase + path,{cache:'no-store',headers:{Accept:'application/json'}});
        let data = null;
        try { data = await response.json(); } catch { /* handled below */ }
        if (!response.ok || !data) throw Object.assign(new Error(data?.error || 'The saved connectors could not be read.'),{status:response.status});
        return data;
    };
    const optional = async (path) => {
        try {
            const response = await fetch(apiBase + path,{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(4000)});
            return response.ok ? await response.json() : null;
        } catch { return null; }
    };
    // Every saved record, page by page. Complete only when the pages add up to the reported total without repeats.
    const readAll = async () => {
        const items = [];
        let total = NaN;
        for (let page = 0; page < MAX_PAGES; page++) {
            const list = await getJson(`/${entity}?` + new URLSearchParams({limit:String(PAGE),offset:String(page * PAGE)}));
            if (!Array.isArray(list.items)) throw new Error('Invalid connector list.');
            total = Number(list.total);
            items.push(...list.items.filter((item) => validId(item?.id)));
            if (!Number.isSafeInteger(total) || list.items.length === 0 || items.length >= total) break;
        }
        const unique = new Set(items.map((item) => item.id)).size === items.length;
        return {items,complete:Number.isSafeInteger(total) && unique && items.length === total};
    };
    // Settings assignments (and TTS profile references) by connector ID; null when they could not be read.
    const readUsage = async () => {
        const key = isTts ? 'tts.npc_connector_id' : 'stt.connector_id';
        const [assigned,profiles] = await Promise.all([optional('/config/' + encodeURIComponent(key)),isTts ? optional('/profile?limit=500') : null]);
        if (!assigned || typeof assigned.connectors !== 'object') return null;
        const settings = new Map();
        for (const [name,entry] of Object.entries(assigned.connectors || {})) {
            if (entry?.type !== (isTts ? 'tts' : 'stt') || !validId(entry.connector_id) || entry.missing) continue;
            settings.set(entry.connector_id,[...(settings.get(entry.connector_id) || []),name + (entry.enabled === false ? ' (Off)' : '')]);
        }
        const profileCounts = new Map();
        for (const profile of Array.isArray(profiles?.items) ? profiles.items : []) {
            if (validId(profile?.tts_connector_id)) profileCounts.set(profile.tts_connector_id,(profileCounts.get(profile.tts_connector_id) || 0) + 1);
        }
        return {settings,profileCounts};
    };

    // ---- Status signals: only what is known to be true, never inferred from a saved row ----
    // Local "Connected": a successful explicit test on this page session, tied to the saved values it tested.
    const TESTED_TTL = 30 * 60 * 1000;
    const stable = (value) => Array.isArray(value) ? value.map(stable)
        : value && typeof value === 'object' ? Object.fromEntries(Object.keys(value).sort().map((key) => [key,stable(value[key])])) : value;
    const fingerprint = (record) => JSON.stringify(stable(record || {}));
    const tested = {};
    const forgetTested = (id) => { delete tested[id]; };
    const testedAt = (record) => {
        const entry = tested[record.id];
        const age = Date.now() - Number(entry?.at);
        return entry && age >= 0 && age < TESTED_TTL && entry.fp === fingerprint(record) ? Number(entry.at) : 0;
    };
    // Cloud "API key": the readiness check (saved values only, no provider request, no secret) reports a usable key for
    // this connector: its pinned badge, or on Global default the server's global_key_configured flag where the server
    // reports it. A server without that flag gets no status for Global default.
    const keyState = new Map();     // connector ID -> true when verified
    const checkKey = async (record) => {
        keyState.delete(record.id);
        const data = await optional(`/${entity}/${record.id}/readiness`);
        const connector = data?.connector;
        const pinned = validId(record.api_badge_id);
        const badge = connector?.badge;
        if (pinned ? badge && badge.configured === true && badge.id === record.api_badge_id
            : !badge && connector?.global_key_configured === true) keyState.set(record.id,true);
    };
    const statusOf = (service,record) => {
        if (!record) return null;
        if (service.local) return testedAt(record) ? {kind:'connected',text:'Connected',title:'A test succeeded on this page.'} : null;
        return keyState.get(record.id) ? {kind:'key',text:'API key',title:'The server reports a usable API key for this connector.'} : null;
    };
    const readRecord = async (id) => {
        const data = await getJson(`/${entity}/${id}`);
        if (!validId(data?.item?.id) || data.item.id !== id) throw new Error('Invalid connector response.');
        return data.item;
    };
    const replaceRow = (item) => {
        for (const records of state.groups.values()) {
            const index = records.findIndex((record) => record.id === item.id);
            if (index >= 0) records[index] = item;
        }
        for (const entry of state.legacy) if (entry.record.id === item.id) entry.record = item;
    };
    let expiryTimer = 0;
    const scheduleExpiry = () => {
        clearTimeout(expiryTimer);
        const ends = Object.values(tested).map((entry) => Number(entry?.at) + TESTED_TTL - Date.now()).filter((left) => left > 0);
        if (ends.length) expiryTimer = setTimeout(() => { if (state && !state.failed) renderPanel(); },Math.min(...ends) + 50);
    };

    const ready = new Promise((resolve) => {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',resolve,{once:true});
        else resolve();
    });
    let state = null;       // {services, drivers, groups, legacy, complete, usage, error}
    const catalog = () => root.connectorCatalog || {services:[],detect:(driver) => driver};
    const serviceOf = (record) => state && record.driver && state.drivers.includes(record.driver)
        ? catalog().detect(record.driver,record.url) : null;

    const build = (setup,listed,usage) => {
        const drivers = Array.isArray(setup?.drivers) ? setup.drivers : [];
        const known = catalog().services;
        // Catalog services this server runs, then any other running driver under its own name (as the Setup tiles do).
        const services = [...known.filter((service) => drivers.includes(service.driver)),
            ...drivers.filter((driver) => !known.some((service) => service.driver === driver)).map((driver) => ({id:driver,driver,name:driver}))];
        const rank = (record) => usage?.settings.has(record.id) ? 0 : usage?.profileCounts.has(record.id) ? 1 : 2;
        const groups = new Map(services.map((service) => [service.id,[]]));
        const legacy = [];
        for (const record of listed.items) {
            const service = record.driver && drivers.includes(record.driver) ? catalog().detect(record.driver,record.url) : null;
            if (service && groups.has(service)) groups.get(service).push(record);
            else legacy.push({record,reason:record.driver ? 'Service not available on this server' : 'No service'});
        }
        for (const [service,records] of groups) {
            records.sort((a,b) => rank(a) - rank(b) || a.id - b.id);
            const name = services.find((entry) => entry.id === service).name;
            for (const record of records.slice(1)) legacy.push({record,reason:`Additional ${name} connector`,service});
        }
        legacy.sort((a,b) => a.record.id - b.record.id);
        return {services,drivers,groups,legacy,complete:listed.complete,usage};
    };

    // ---- Sidebar: the service presets (other saved records open by their own link) ----
    const box = document.createElement('div');
    box.className = 'cp-presets';
    box.setAttribute('aria-labelledby','cp-title');
    box.setAttribute('role','region');
    box.innerHTML = `<h2 class="group-title cp-title" id="cp-title">Services</h2><p class="connector-list-status" role="status">Loading services…</p>`;
    (panel.querySelector('[data-active-summary]') || panel.querySelector('.connector-transfer-status'))?.after(box);
    if (!box.isConnected) panel.prepend(box);

    const icon = (driver,url,known,name) => `<span class="conn-badge" data-cw-service data-driver="${escape(driver)}" data-url="${escape(url)}" data-known="${known ? 1 : 0}" data-name="${escape(name)}"></span>`;
    let renderedFor = null;
    const renderPanel = () => {
        const current = currentRecord();
        renderedFor = current;
        const notes = [];
        if (!state.complete) notes.push('Not every saved connector could be read, so services without a preset cannot be set up now. Reload to try again.');
        const cards = state.services.map((service,index) => {
            const primary = state.groups.get(service.id)[0] || null;
            const active = primary ? current === primary.id : presetId === service.id && !current;
            // Every service opens: its preset, or its new draft (which says why it cannot be set up when that applies).
            const href = primary ? recordUrl(primary.id) : presetUrl(service.id);
            const shown = statusOf(service,primary);
            const ids = shown ? `cp-status-${index}` : '';
            const name = escape(service.name);
            return `<li><div class="conn-card cp-card${active ? ' active' : ''}" data-cp-service="${escape(service.id)}">
                <div class="conn-head">${icon(service.driver,primary ? primary.url || '' : service.url || '',true,service.name)}
                <a class="conn-link conn-name" href="${escape(href)}"${ids ? ` aria-describedby="${ids}"` : ''}${active ? ' aria-current="page"' : ''}>${name}</a>
                ${shown ? `<span class="cp-status" data-status="${shown.kind}" id="cp-status-${index}" title="${escape(shown.title)}">${escape(shown.text)}</span>` : ''}</div>
            </div></li>`;
        }).join('');
        box.innerHTML = `<h2 class="group-title cp-title" id="cp-title">Services</h2>
            ${notes.map((note) => `<p class="cp-note" role="${note === notes[0] && !state.complete ? 'alert' : 'note'}">${escape(note)}</p>`).join('')}
            ${state.services.length ? `<ul class="list-wrap cp-list" aria-label="${noun} services">${cards}</ul>` : `<p class="cp-note" role="alert">This server reports no ${noun} services.</p>`}`;
        root.classList.add('cp-on');
        scheduleExpiry();
    };
    const renderFailure = (error) => {
        // The controller's own list stays visible, so every saved record can still be opened.
        box.innerHTML = `<h2 class="group-title cp-title" id="cp-title">Services</h2>
            <p class="cp-note" role="alert">The services could not be loaded (${escape(error?.message || 'unknown error')}). Saved connectors are listed below; no service can be set up until the page reloads. <a href="${escape(pageUrl())}">Reload</a></p>`;
    };

    // ---- Editor: fixed service, preset initialization and the guarded Configure ----
    const status = (form,text,link) => {
        const target = form.querySelector('[data-save-status]');
        if (!target) return;
        target.textContent = text;
        if (link) { target.append(' '); target.append(Object.assign(document.createElement('a'),{href:link[0],textContent:link[1]})); }
    };
    const fire = (control,value) => {
        if (!control || control.value === value) return;
        control.value = value;
        control.dispatchEvent(new Event('input',{bubbles:true}));
        control.dispatchEvent(new Event('change',{bubbles:true}));
    };
    const detectForm = (form) => catalog().detect(form.elements.namedItem('driver')?.value,form.elements.namedItem('url')?.value);
    const serviceName = (id) => state?.services.find((service) => service.id === id)?.name || catalog().services.find((service) => service.id === id)?.name || id;

    // Actions the simplified page does not offer leave the form before the workbench moves them into its header.
    const strip = (form) => {
        if (form.dataset.cpStripped) return;
        form.dataset.cpStripped = '1';
        for (const action of form.querySelectorAll('[data-clone],[data-delete],[data-export]')) action.remove();
    };
    const banner = (form,html,kind = 'note') => {
        const note = document.createElement('div');
        note.className = 'notice cp-banner';
        note.dataset.kind = kind;
        note.setAttribute('role',kind === 'alert' ? 'alert' : 'note');
        note.innerHTML = html;
        (form.querySelector('.cw-head') || form.firstChild)?.after(note);
        if (!note.isConnected) form.prepend(note);
    };
    const lockService = (form,expected) => {
        const tiles = [...form.querySelectorAll('.service-icon[data-service]')];
        for (const tile of tiles) tile.hidden = tile.dataset.service !== expected;
        // The preset's service is fixed and named in the heading, so the Service label and its tile row are redundant;
        // the tiles stay in the DOM for the existing selection logic. The service notes (help, drift warning) stay.
        // A legacy record (no offered service) keeps its label, which names the stored driver; its tile row is empty.
        const field = form.querySelector('.cw-service');
        const hide = (part,yes) => { if (part) { part.hidden = yes; part.style.display = yes ? 'none' : ''; } };
        hide(field?.querySelector('.cw-service-label'),Boolean(expected));
        hide(field?.querySelector('.cw-svc-tiles'),true);
        const notes = form.querySelector('.cw-service-notes');
        if (!expected && notes && !notes.querySelector('.cp-fixed')) {
            const note = document.createElement('p');
            note.className = 'orm-note cp-fixed';
            note.textContent = 'This connector\'s service is not offered here. It is kept as saved; the existing editor can change it.';
            notes.prepend(note);
        }
    };
    // A preset is named by its service: the Name field is hidden (its value stays as stored, or as the existing
    // initialization sets it for a new preset) and the heading shows the service name.
    const presetTitle = (form,name) => {
        const label = form.elements.namedItem('label');
        const block = label?.closest('.cw-field, .field-block');
        if (block) block.classList.add('cp-name-hidden');
        form.dataset.cpPreset = name;
        const title = form.querySelector('#cw-title');
        if (!title) return;
        const keep = () => { if (title.textContent !== name) title.textContent = name; };
        keep();
        new MutationObserver(keep).observe(title,{childList:true,characterData:true,subtree:true});
    };
    const bindEditor = (form) => {
        if (!state || form.dataset.cpBound || !form.dataset.workbench) return;
        form.dataset.cpBound = '1';
        const creating = Boolean(form.dataset.cwCreating);
        const submit = form.querySelector('button[type=submit]');
        const current = currentRecord();
        let expected;
        if (creating) {
            expected = presetId;
            const service = state.services.find((entry) => entry.id === presetId);
            const existing = state.groups.get(presetId)?.[0];
            const tile = [...form.querySelectorAll('.service-icon[data-service]')].find((entry) => entry.dataset.service === presetId);
            if (!service || !tile) {
                form.dataset.cpBlocked = `${presetId} is not a ${noun} service this server runs.`;
                banner(form,`${escape(form.dataset.cpBlocked)} Nothing can be set up from this link. <a href="${escape(pageUrl())}">Back to services</a>`,'alert');
            } else {
                // Named before the service is filled, so the workbench footer names this button.
                if (submit) submit.textContent = `Configure ${service.name}`;
                if (tile.getAttribute('aria-pressed') !== 'true') tile.click();
                const label = form.elements.namedItem('label');
                if (label && (label.value.trim() === '' || label.value === 'New TTS Connector')) fire(label,service.name);
                const setupNote = form.querySelector('[data-preset-note]');
                if (setupNote) setupNote.textContent = setupNote.textContent.replace('choose Create',`choose Configure ${service.name}`);
                presetTitle(form,service.name);
                if (existing) {
                    form.dataset.cpBlocked = `${service.name} is already set up.`;
                    banner(form,`${escape(service.name)} is already set up as “${escape(existing.label || 'Unnamed connector')}”. <a href="${escape(recordUrl(existing.id))}">Open it</a>`,'alert');
                } else if (!state.complete) {
                    form.dataset.cpBlocked = 'Not every saved connector could be read, so this service cannot be set up now.';
                    banner(form,`${escape(form.dataset.cpBlocked)} <a href="${escape(pageUrl())}">Reload the services</a>`,'alert');
                } else {
                    banner(form,`Setting up the ${escape(service.name)} preset. Nothing is saved until you choose Configure ${escape(service.name)}.`);
                }
            }
        } else {
            expected = detectForm(form);
            if (!state.services.some((service) => service.id === expected)) expected = null;
            const entry = state.legacy.find(({record}) => record.id === current);
            // The service's primary preset: titled by its service, without the Name field (its label is kept as stored).
            if (!entry && expected && state.groups.get(expected)?.[0]?.id === current) presetTitle(form,serviceName(expected));
            if (entry) {
                const primary = entry.service ? state.groups.get(entry.service)[0] : null;
                banner(form,`${escape(entry.reason)}. It is kept as saved.`
                    + (primary ? ` The ${escape(serviceName(entry.service))} preset is “<a href="${escape(recordUrl(primary.id))}">${escape(primary.label || 'Unnamed connector')}</a>”.` : '')
                    + ` <a href="${escape(legacyEditor)}">Manage it in the existing editor</a>`);
            }
        }
        form.cpExpected = expected;
        lockService(form,expected);
        // A changed endpoint can name another service (Parakeet and OpenAI Whisper share a driver): say so as it happens.
        const drift = document.createElement('p');
        drift.className = 'cp-drift orm-note';
        drift.setAttribute('role','status');
        drift.hidden = true;
        form.querySelector('.cw-service-notes')?.append(drift);
        const check = () => {
            const now = detectForm(form);
            drift.hidden = !expected || now === expected;
            if (!drift.hidden) drift.textContent = `This endpoint belongs to ${serviceName(now)}, not ${serviceName(expected)}. Restore the ${serviceName(expected)} endpoint to save; that service has its own preset.`;
        };
        form.addEventListener('input',check);
        form.addEventListener('change',check);
        check();
    };

    // Per-service lock across this browser's tabs: the Web Locks API, else a short localStorage lease.
    const withLock = async (name,work) => {
        if (navigator.locks?.request) {
            return navigator.locks.request(name,{ifAvailable:true},async (lock) => {
                if (!lock) throw new Error('Another tab is setting up this service. Wait for it, then reload.');
                return work();
            });
        }
        const key = 'chim.' + name;
        try {
            const lease = Number(window.localStorage.getItem(key));
            if (lease && Date.now() - lease < 90000) throw new Error('Another tab is setting up this service. Wait for it, then reload.');
            window.localStorage.setItem(key,String(Date.now()));
        } catch (error) { if (error.message.startsWith('Another tab')) throw error; }
        try { return await work(); } finally { try { window.localStorage.removeItem(key); } catch { /* storage unavailable */ } }
    };
    let configuring = false;
    content.addEventListener('submit',(event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.id !== 'connector-form') return;
        if (form.dataset.cpPass === '1') { delete form.dataset.cpPass; return; }
        const creating = Boolean(form.dataset.cwCreating);
        const refuse = (text,link) => { event.preventDefault(); event.stopPropagation(); status(form,text,link); };
        if (!form.dataset.cpBound) { refuse('The services are still loading. Nothing was saved; try again in a moment.'); return; }
        const expected = form.cpExpected;
        const now = detectForm(form);
        if (expected && now !== expected) {
            refuse(`Not saved: this endpoint belongs to ${serviceName(now)}. Restore the ${serviceName(expected)} endpoint, or open the ${serviceName(now)} preset under Services.`);
            return;
        }
        if (!creating) return;
        // Initialization: refused outright when blocked; otherwise re-read every saved record under the service lock.
        if (form.dataset.cpBlocked) { refuse('Nothing was saved. ' + form.dataset.cpBlocked); return; }
        if (!state.complete) { refuse('Nothing was saved: not every saved connector could be read. Reload, then try again.'); return; }
        refuse('Checking for an existing preset…');
        if (configuring) return;
        configuring = true;
        const submitter = event.submitter instanceof HTMLButtonElement ? event.submitter : form.querySelector('button[type=submit]');
        if (submitter) submitter.disabled = true;
        withLock(`connector-preset:${entity}:${presetId}`,async () => {
            const fresh = await readAll();
            if (!fresh.complete) throw new Error('Not every saved connector could be read. Reload, then try again.');
            const existing = fresh.items.filter((record) => serviceOf(record) === presetId).sort((a,b) => a.id - b.id)[0];
            if (existing) {
                const error = new Error(`${serviceName(presetId)} was set up meanwhile as “${existing.label || 'Unnamed connector'}”.`);
                error.link = [recordUrl(existing.id),'Open it'];
                throw error;
            }
            if (!form.isConnected) throw new Error('The draft was closed.');
            if (submitter) submitter.disabled = false;
            form.dataset.cpPass = '1';
            form.requestSubmit(submitter);
            delete form.dataset.cpPass;
            // The controller locks its controls while its save runs; an unlocked button means it refused the draft.
            if (!submitter || !submitter.disabled) return;
            await new Promise((resolve) => {
                const timer = setTimeout(resolve,60000);
                root.addEventListener('connector-unlocked',() => { clearTimeout(timer); resolve(); },{once:true});
            });
        }).catch((error) => {
            if (submitter?.isConnected) submitter.disabled = false;
            status(form,'Nothing was saved. ' + (error?.message || 'The saved connectors could not be checked.'),error?.link);
        }).finally(() => { configuring = false; });
    },true);

    // The controller's empty editor points at the services instead of New.
    const tidyPlaceholder = () => {
        const placeholder = content.querySelector('.placeholder:not([role=alert])');
        if (!placeholder || placeholder.dataset.cp || !/No (connector selected|\w+ connector is open)/.test(placeholder.textContent)) return;
        placeholder.dataset.cp = '1';
        const text = placeholder.querySelector('p');
        if (text) text.textContent = 'Choose a service on the left to set it up or change it.';
    };
    const scan = () => {
        // STT opens the connector in use by rewriting the URL after its own reads; mark that record once it shows.
        if (state && !state.failed && renderedFor !== currentRecord() && !box.contains(document.activeElement)) renderPanel();
        const form = content.querySelector('#connector-form');
        if (form) { strip(form); bindEditor(form); }
        tidyPlaceholder();
    };
    new MutationObserver(scan).observe(content,{childList:true,subtree:true});

    // Cloud primaries: one read-only readiness check each for the API key status.
    const checkKeys = async () => {
        const cloud = state.services.filter((service) => !service.local).map((service) => state.groups.get(service.id)[0]).filter(Boolean);
        await Promise.all(cloud.map((record) => checkKey(record).catch(() => keyState.delete(record.id))));
        if (!state.failed) renderPanel();
    };
    // A save changes what was tested and may change the key: forget the test, re-read the saved row and its key check.
    root.addEventListener('connector-saved',() => {
        const id = currentRecord();
        if (!id) return;
        forgetTested(id);
        keyState.delete(id);
        if (!state || state.failed) return;
        renderPanel();
        readRecord(id).then(async (item) => {
            replaceRow(item);
            const service = state.services.find((entry) => state.groups.get(entry.id)[0]?.id === id);
            if (service && !service.local) await checkKey(item).catch(() => keyState.delete(id));
            renderPanel();
        }).catch(() => { /* the list keeps its earlier row; the status stays cleared */ });
    });
    // A successful explicit test (the controller's own inline test) of the saved connector, as the server holds it now.
    root.addEventListener('connector-tested',(event) => {
        const id = event.detail?.id;
        if (!validId(id)) return;
        if (!state || state.failed) return;
        const previous = [...state.groups.values()].flat().find((item) => item.id === id);
        if (!previous) return;
        const before = fingerprint(previous);
        readRecord(id).then((item) => {
            if (fingerprint(item) !== before) return;
            tested[id] = {at:Date.now(),fp:before};
            replaceRow(item);
            renderPanel();
        }).catch(() => { /* not confirmed against the saved row: no status */ });
    });

    Promise.all([ready,getJson(`/${entity}/_setup`),readAll(),readUsage()]).then(([,setup,listed,usage]) => {
        state = build(setup,listed,usage);
        renderPanel();
        scan();
        void checkKeys();
    }).catch(async (error) => {
        console.error(error);
        renderFailure(error);
        // Saved connectors keep their fixed service and can still be saved; no service can be set up (fail closed).
        await ready;
        const services = catalog().services;
        state = {services,drivers:[],groups:new Map(services.map((service) => [service.id,[]])),legacy:[],complete:false,usage:null,failed:true};
        scan();
    });
})();
