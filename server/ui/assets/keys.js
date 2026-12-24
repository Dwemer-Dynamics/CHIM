/** Lists masked DwemerDistro keys and edits each credential in place. Custom keys use CHIM badge records. */
(() => {
    'use strict';
    const root = document.querySelector('.keys-page');
    if (!root) return;
    const status = document.querySelector('#keys-status');
    const retry = document.querySelector('#keys-retry');
    const providerList = document.querySelector('#provider-list');
    const globalState = document.querySelector('#keys-global-state');
    const customGrid = document.querySelector('#custom-keys');
    const addCustom = document.querySelector('#keys-add-custom');
    const base = root.dataset.apiBase + '/api-keys';
    const globalUrl = root.dataset.globalApi;
    const csrf = root.dataset.globalCsrf;
    const KINDS = {llm:'LLM', tts:'TTS', stt:'STT', itt:'ITT'};
    const TAB_KINDS = {llm:'LLM', ttscfg:'TTS', sttcfg:'STT', ittcfg:'ITT'};
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
    const SECRET = /^[\x21-\x7E]{1,4096}$/;
    const UNKNOWN = 'Outcome unknown: it may have been saved. Reload the page before changing this key.';
    const STALE = 'Changed elsewhere. Load latest; your draft stays.';
    // The provider rows are server-rendered in the donor order; their slug, name and links are read from the page.
    const rowEls = [...document.querySelectorAll('.key-provider[data-provider]')];
    const PRESET = new Map(rowEls.map((row) => [row.dataset.provider, row.dataset.providerName]));
    // Drivers that call only one provider's service; OpenAI-compatible drivers serve many providers and are not used for grouping.
    const DEDICATED = {openrouterjson:'openrouter', decision_openrouter:'openrouter', openrouter:'openrouter', deepgram:'deepgram',
        elevenlabs:'elevenlabs', cartesia:'cartesia', inworld:'inworld'};
    const records = new Map();
    const providers = new Map();
    const drafts = new Set();
    const globalRows = new Map();
    const linkedBadges = new Map();
    let loaded = false;
    let disposed = false;
    let uid = 0;

    // Builds elements from text only, so names from the server never become markup.
    const el = (tag, props = {}, ...children) => {
        const {attrs, ...rest} = props;
        const node = Object.assign(document.createElement(tag), rest);
        for (const [name, value] of Object.entries(attrs || {})) node.setAttribute(name, value);
        node.append(...children.filter((child) => child !== null && child !== false && child !== undefined));
        return node;
    };
    const button = (text, className = 'button', props = {}) => el('button', {type:'button', className, textContent:text, ...props});
    const isId = (value) => Number.isSafeInteger(value) && value > 0;
    const tokens = (text) => String(text).toLowerCase().split(/[^a-z0-9]+/).filter(Boolean);

    // Writes carry the page marker; a failure is "unknown" only when a write may have been stored.
    const call = async (url, body = null, method = body ? 'POST' : 'GET') => {
        let response;
        try {
            response = await fetch(url, {method, cache:'no-store', headers:{Accept:'application/json',
                ...(method !== 'GET' ? {'X-Chim-Request':'api-keys'} : {}), ...(body ? {'Content-Type':'application/json'} : {})},
            ...(body ? {body:JSON.stringify(body)} : {})});
        } catch {
            throw Object.assign(new Error('The server could not be reached.'), {status:0});
        }
        const data = await response.json().catch(() => null);
        if (!response.ok || !data || typeof data !== 'object') {
            throw Object.assign(new Error(typeof data?.error === 'string' ? data.error : 'The server answered unexpectedly.'), {status:response.ok ? 0 : response.status});
        }
        return data;
    };
    const api = (path, body = null, method) => call(base + path, body, method);
    const mayBeStored = (error) => error.status === 0 || (error.status >= 500 && error.status !== 503);
    const codeOf = (error) => /^([a-z_]+): /.exec(String(error.message))?.[1] || null;
    // Server errors start with a code; the known ones get page wording, others keep the server's sentence.
    const errorText = (error) => {
        const message = String(error.message);
        const code = codeOf(error);
        if (code === 'stale_revision') return STALE;
        if (code === 'linked_key_incompatible') return 'This Global key no longer fits. Choose another.';
        if (code === 'label_taken') return 'Another key already has this name. Choose a different name.';
        if (message === 'invalid_origin') return 'Refused: open this page from this server and try again.';
        if (error.status === 404 && !code) return 'This key no longer exists. Reload the page.';
        return code ? message.slice(code.length + 2) : message;
    };
    const validConnector = (item) => item && Object.hasOwn(KINDS, item.type) && isId(item.id);
    const validBadge = (badge) => badge && isId(badge.id) && typeof badge.label === 'string'
        && Number.isSafeInteger(badge.revision) && badge.revision >= 0 && typeof badge.local_configured === 'boolean'
        && Array.isArray(badge.connectors) && badge.connectors.every(validConnector)
        && (badge.source === 'local' ? badge.global === null
            : badge.source === 'global' && UUID.test(badge.global?.key_id) && typeof badge.global.status === 'string');
    const needsAttention = (badge) => !badge.local_configured && badge.connectors.length > 0;
    const nameTaken = (text, exceptId = null) => [...records.values(), ...linkedBadges.values()].find((record) => record.id !== exceptId
        && record.badge.label.trim().toLowerCase() === text.trim().toLowerCase()) || null;

    // Display grouping for a record with no key saved: its name, then a dedicated connector driver; null is Custom Keys.
    const groupOf = (badge) => {
        const words = tokens(badge.label);
        let best = null;
        for (const [slug, name] of PRESET) {
            const want = tokens(name);
            for (let at = 0; at + want.length <= words.length; at++) {
                if (want.every((word, offset) => words[at + offset] === word) && (best === null || at < best.at)) best = {slug, at};
            }
            if (best === null && words.join('') === slug.replace(/[^a-z0-9]/g, '')) best = {slug, at:0};
        }
        if (best) return best.slug;
        const dedicated = new Set(badge.connectors.map((item) => DEDICATED[String(item.driver || '').toLowerCase()]).filter(Boolean));
        return dedicated.size === 1 ? [...dedicated][0] : null;
    };
    // Keeps preset rows visible even when the store has no key for that provider.
    const addProvider = (card) => {
        const host = card.querySelector('[data-key-rows]');
        const empty = el('span', {className:'key-status key-none', textContent:'No key saved'});
        host.replaceChildren(empty);
        const provider = {card, host, empty};
        providers.set(card.dataset.provider, provider);
        return provider;
    };
    for (const card of rowEls) addProvider(card);

    // Keys from providers without a preset get a row with the provider's name.
    const providerFor = (slug) => {
        if (providers.has(slug)) return providers.get(slug);
        const titleId = 'provider-x' + (++uid) + '-title';
        const card = el('div', {tabIndex:-1, className:'key-row key-provider', attrs:{
            role:'group', 'aria-labelledby':titleId, 'data-provider':slug, 'data-provider-name':slug}},
            el('div', {className:'key-row-name'}, el('h3', {className:'key-row-title', id:titleId, textContent:slug})),
            el('div', {className:'key-row-body', attrs:{'data-key-rows':''}}));
        providerList.append(card);
        return addProvider(card);
    };
    const refreshAdd = () => { addCustom.disabled = !loaded || [...drafts].some((draft) => draft.uncertain); };

    // ---- Shared record behaviour ------------------------------------------------------------------------------

    // Places a record line by ID order, ahead of unsaved new-key forms.
    const place = (host, node, id) => {
        const before = [...host.querySelectorAll(':scope > [data-id]')].find((row) => Number(row.dataset.id) > id)
            || host.querySelector(':scope > .key-create');
        host.insertBefore(node, before);
    };
    // The record state and controls every line has: message, Load latest, the unknown-outcome lock.
    const recordBase = (initial) => {
        const id = initial.id;
        const record = {id, badge:initial, pending:false, uncertain:false, stale:false};
        records.set(id, record);
        record.title = el('span', {className:'key-record-title', id:'key-' + id + '-title'});
        record.summary = el('span', {className:'key-status', id:'key-' + id + '-status'});
        record.save = button('Save', 'button btn-save key-small', {attrs:{'aria-describedby':record.summary.id}});
        record.latest = button('Load latest', 'button key-small', {hidden:true});
        record.message = el('p', {className:'key-message', attrs:{role:'status'}});
        record.say = (text) => { record.message.textContent = text; };
        record.lock = () => { record.uncertain = true; record.say(UNKNOWN); record.redraw(); };
        // Reads this record again after a stale write; the drafts stay.
        record.latest.addEventListener('click', async () => {
            record.pending = true;
            record.refresh();
            record.say('Loading latest…');
            let ok = false;
            try {
                const result = await api('/badges/' + id);
                if (disposed) return;
                if (!validBadge(result.badge) || result.badge.id !== id) throw new Error('Invalid response.');
                record.pending = false;
                record.reload(result.badge);
                record.say(record.dirty() ? 'Latest loaded. Your draft is kept; press Save.' : 'Latest loaded.');
                ok = true;
            } catch (error) {
                if (!disposed) record.say(errorText(error));
            } finally {
                record.pending = false;
                if (!disposed) { record.refresh(); refreshAdd(); }
            }
            if (disposed) return;
            if (ok) (record.save.hidden || record.save.disabled ? record.focusTarget() : record.save).focus();
            else record.latest.focus();
        });
        return record;
    };

    const validSharedKey = (key) => key && UUID.test(key.key_id) && /^[a-z0-9_]{1,32}$/.test(key.provider)
        && typeof key.label === 'string' && isId(key.revision) && typeof key.preview === 'string'
        && /^(?:\*{8}(?:.{4})?)?$/u.test(key.preview);

    // Replaces the secret on the Dashboard's own key record. No badge bindings are written here.
    const addSharedKey = (initial) => {
        const provider = providerFor(initial.provider);
        let key = initial;
        let pending = false;
        let locked = false;
        const preview = el('code', {className:'key-preview', textContent:key.preview || '—'});
        const edit = button('Edit', 'button key-small', {attrs:{'aria-label':'Edit ' + key.label}});
        const field = keyInput('global-key-' + key.key_id);
        field.setAttribute('aria-label', 'Replacement key for ' + key.label);
        const save = button('Save', 'button btn-save key-small', {disabled:true});
        const cancel = button('Cancel', 'button key-small');
        const message = el('p', {className:'key-message', attrs:{role:'status'}});
        const form = el('form', {className:'key-line', hidden:true}, field, save, cancel);
        const panel = el('div', {className:'key-panel key-record', tabIndex:-1, attrs:{role:'group', 'aria-label':key.label}},
            el('div', {className:'key-line'}, preview, el('div', {className:'key-actions'}, edit)), form, message);
        globalRows.set(key.key_id, {panel, dirty:() => pending || field.value !== ''});
        provider.empty.hidden = true;
        provider.host.append(panel);

        const close = () => {
            form.hidden = true;
            field.value = '';
            edit.hidden = false;
            edit.focus();
        };
        edit.addEventListener('click', () => {
            message.textContent = '';
            edit.hidden = true;
            form.hidden = false;
            save.disabled = true;
            field.focus();
        });
        cancel.addEventListener('click', () => { if (!pending) close(); });
        form.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !pending) { event.preventDefault(); close(); }
        });
        field.addEventListener('input', () => {
            save.disabled = !SECRET.test(field.value);
            message.textContent = '';
        });
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (pending || locked || !SECRET.test(field.value)) return;
            pending = field.readOnly = save.disabled = cancel.disabled = true;
            message.textContent = 'Saving…';
            try {
                const result = await call(globalUrl, {op:'edit', csrf, key_id:key.key_id, revision:key.revision, secret:field.value});
                if (disposed) return;
                if (result.ok && validSharedKey(result.key) && result.key.key_id === key.key_id && result.key.provider === key.provider) {
                    key = result.key;
                    preview.textContent = key.preview || '—';
                    message.textContent = 'Saved.';
                    close();
                } else if (result.outcome === 'conflict' || result.outcome === 'missing') {
                    locked = true;
                    message.textContent = 'This key changed elsewhere. Reload the page before editing.';
                } else if (result.outcome === 'unknown' || result.ok) {
                    locked = true;
                    message.textContent = UNKNOWN;
                } else {
                    message.textContent = 'Could not save this key.';
                }
            } catch (error) {
                if (disposed) return;
                locked = mayBeStored(error);
                message.textContent = locked ? UNKNOWN : 'Could not save this key.';
            } finally {
                pending = field.readOnly = cancel.disabled = false;
                if (locked) field.value = '';
                save.disabled = locked || !SECRET.test(field.value);
                edit.disabled = field.disabled = locked;
            }
        });
        // The same explicit Save control submits mouse and keyboard actions.
        save.type = 'submit';
    };

    const loadSharedKeys = async () => {
        if (!globalUrl || !csrf) {
            globalState.textContent = 'DwemerDistro keys are unavailable here.';
            globalState.hidden = false;
            return;
        }
        try {
            const result = await call(globalUrl, {op:'status', csrf});
            if (disposed) return;
            if (!result.ok || !Array.isArray(result.keys) || !result.keys.every(validSharedKey)) throw new Error();
            for (const key of result.keys) addSharedKey(key);
            focusHash();
        } catch {
            if (disposed) return;
            globalState.textContent = 'Could not load DwemerDistro keys.';
            globalState.hidden = false;
        }
    };

    // ---- Custom Keys ------------------------------------------------------------------------------------------

    const customRow = (attrs, nameCell, ...body) => el('div', {className:'key-row key-custom-row', ...attrs},
        el('div', {className:'key-row-name'}, el('span', {className:'key-row-icon key-custom-icon', textContent:'🧩', attrs:{'aria-hidden':'true'}}), nameCell),
        el('div', {className:'key-row-body'}, ...body));
    const keyInput = (id) => el('input', {type:'password', id, autocomplete:'new-password', spellcheck:false, maxLength:4096, placeholder:'Paste API key'});
    const nameInput = (id, value = '') => el('input', {type:'text', id, maxLength:128, autocomplete:'off', value, placeholder:'Name (e.g., MyService)'});
    // Validates the name of a Custom key.
    const nameProblem = (text, exceptId = null) => {
        if (text === '') return 'Enter a name.';
        const taken = nameTaken(text, exceptId);
        return taken ? `Another key already has the name “${taken.badge.label}”.` : null;
    };

    // A saved Custom key (or a record no provider row claims): editable name, masked write-only key, explicit Save.
    function addCustomRecord(initial) {
        const record = recordBase(initial);
        const id = record.id;
        const {title, summary, save, latest, message} = record;
        title.classList.add('visually-hidden');
        const label = nameInput('key-' + id + '-label', initial.label);
        const secret = keyInput('key-' + id + '-secret');
        record.root = customRow({id:'key-record-' + id, tabIndex:-1, attrs:{role:'group', 'aria-labelledby':title.id, 'data-id':String(id)}},
            el('span', {className:'key-name-cell'}, title, label),
            el('div', {className:'key-line'}, secret, summary, el('div', {className:'key-actions'}, save, latest)), message);
        record.root.classList.add('key-panel');

        const keyDirty = () => secret.value !== '';
        const nameDirty = () => label.value !== record.badge.label;
        record.dirty = () => record.pending || record.uncertain || keyDirty() || nameDirty();
        const writable = () => record.badge.source === 'local';
        const summaryText = () => {
            const badge = record.badge;
            if (record.uncertain) return 'Outcome unknown · reload the page';
            if (record.stale) return 'Changed elsewhere';
            if (keyDirty() || nameDirty()) return 'Not saved';
            if (!writable()) return 'Now Global · reload the page';
            return badge.local_configured ? 'Key saved' : 'No key saved';
        };
        const renderInfo = () => {
            const badge = record.badge;
            title.textContent = badge.label;
            label.setAttribute('aria-label', 'Name for ' + badge.label);
            secret.setAttribute('aria-label', 'API key for ' + badge.label + (badge.local_configured ? '; leave blank to keep the saved key' : ''));
            secret.placeholder = badge.local_configured ? 'Saved · paste to replace' : 'Paste API key';
            record.root.classList.toggle('key-attention', needsAttention(badge));
        };
        record.refresh = () => {
            label.disabled = secret.disabled = record.uncertain || !writable();
            // A draft being sent is read-only, so what is sent is what is shown.
            label.readOnly = secret.readOnly = record.pending;
            save.hidden = record.uncertain;
            save.disabled = record.pending || record.stale || !writable() || !(keyDirty() || nameDirty());
            latest.hidden = !record.stale || record.uncertain;
            latest.disabled = record.pending;
            summary.textContent = summaryText();
            summary.classList.toggle('key-dirty', keyDirty() || nameDirty() || record.stale);
            record.root.classList.toggle('key-dirty', keyDirty() || nameDirty());
        };
        record.focusTarget = () => (secret.disabled ? record.root : secret);
        record.redraw = () => { renderInfo(); record.refresh(); };
        record.reload = (badge) => {
            const keepName = nameDirty();
            record.badge = badge;
            record.stale = false;
            if (!keepName) label.value = badge.label;
            record.redraw();
        };
        const fail = (text, field) => { record.say('Not saved: ' + text); field.setAttribute('aria-invalid', 'true'); field.focus(); };
        // Writes the edited fields together at the revision on screen.
        const patch = async () => {
            const withKey = keyDirty();
            const withName = nameDirty();
            if (save.disabled || (!withKey && !withName)) return;
            const body = {expected_revision:record.badge.revision};
            if (withName) {
                const problem = nameProblem(label.value.trim(), id);
                if (problem) return fail(problem, label);
                body.label = label.value.trim();
            }
            if (withKey) {
                if (!SECRET.test(secret.value)) return fail('use printable characters without spaces.', secret);
                body.secret = secret.value;
            }
            record.pending = true;
            record.refresh();
            record.say('Saving…');
            let after = null;
            try {
                const result = await call(base + '/badges/' + id, body, 'PATCH');
                if (disposed) return;
                if (!validBadge(result.badge) || result.badge.id !== id) throw Object.assign(new Error('Invalid response.'), {status:0});
                // Only the drafts this write sent are cleared; the saved key is never put back in the field.
                if (body.secret !== undefined && secret.value === body.secret) secret.value = '';
                if (body.label !== undefined) label.value = result.badge.label;
                record.pending = false;
                record.reload(result.badge);
                record.say('Saved.');
                after = withKey ? secret : label;
            } catch (error) {
                if (disposed) return;
                if (mayBeStored(error)) { record.pending = false; record.lock(); return; }
                record.say(errorText(error));
                if (codeOf(error) === 'stale_revision') { record.stale = true; after = latest; }
                else if (codeOf(error) === 'label_taken') { label.setAttribute('aria-invalid', 'true'); after = label; }
            } finally {
                record.pending = false;
                if (!disposed) { record.refresh(); refreshAdd(); }
            }
            after?.focus();
        };
        save.addEventListener('click', () => { void patch(); });
        for (const field of [label, secret]) {
            field.addEventListener('input', () => { field.removeAttribute('aria-invalid'); record.say(''); record.refresh(); });
            field.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') { event.preventDefault(); void patch(); }
                if (event.key !== 'Escape' || record.pending || record.uncertain) return;
                // Escape discards this field's draft; the saved values are untouched and focus stays.
                if (field === secret ? !keyDirty() : !nameDirty()) return;
                event.preventDefault();
                event.stopPropagation();
                if (field === secret) secret.value = ''; else label.value = record.badge.label;
                field.removeAttribute('aria-invalid');
                record.say(field === secret ? 'Draft cleared.' : 'Name edit discarded.');
                record.refresh();
            });
        }
        place(customGrid, record.root, id);
        record.redraw();
        return record;
    }

    // A new Custom Key: name and key, saved only by its own Save; Cancel or Escape discards it locally.
    function createCustomDraft() {
        const id = 'key-new-' + (++uid);
        const label = nameInput(id + '-label');
        label.setAttribute('aria-label', 'Name for the new custom key');
        const secret = keyInput(id + '-secret');
        secret.setAttribute('aria-label', 'API key for the new custom key');
        const summary = el('span', {className:'key-status'});
        const save = button('Save', 'button btn-save key-small');
        const cancel = button('Cancel', 'button key-small');
        const message = el('p', {className:'key-message', attrs:{role:'status'}});
        const panel = customRow({attrs:{role:'group', 'aria-label':'New custom key'}}, el('span', {className:'key-name-cell'}, label),
            el('div', {className:'key-line'}, secret, summary, el('div', {className:'key-actions'}, save, cancel)), message);
        panel.classList.add('key-create');
        const draft = {panel, pending:false, uncertain:false};
        const say = (text) => { message.textContent = text; };
        draft.dirty = () => draft.pending || draft.uncertain || label.value.trim() !== '' || secret.value !== '';
        const refresh = () => {
            const locked = draft.pending || draft.uncertain;
            label.disabled = secret.disabled = draft.uncertain;
            label.readOnly = secret.readOnly = draft.pending;
            cancel.disabled = locked;
            save.disabled = locked || !loaded || label.value.trim() === '' || secret.value === '';
            summary.textContent = draft.uncertain ? '' : draft.dirty() ? 'Not saved' : 'Enter a name and key.';
            summary.classList.toggle('key-dirty', draft.dirty() && !draft.uncertain);
        };
        draft.refresh = refresh;
        const close = () => { drafts.delete(draft); panel.remove(); addCustom.focus(); };
        cancel.addEventListener('click', () => { if (!draft.pending && !draft.uncertain) close(); });
        const fail = (text, field) => { say(text); field.setAttribute('aria-invalid', 'true'); field.focus(); };
        // Creates exactly one record; it is never assigned to a connector here.
        const submit = async () => {
            if (save.disabled) return;
            const text = label.value.trim();
            const problem = nameProblem(text);
            if (problem) return fail(problem, label);
            if (!SECRET.test(secret.value)) return fail('The key must be printable characters without spaces.', secret);
            draft.pending = true;
            refresh();
            say('Saving…');
            try {
                const result = await api('/badges', {label:text, secret:secret.value});
                if (disposed) return;
                if (!validBadge(result.badge)) throw Object.assign(new Error('Invalid response.'), {status:0});
                draft.pending = false;
                drafts.delete(draft);
                const record = addCustomRecord(result.badge);
                panel.remove();
                refreshAdd();
                record.say('Saved.');
                record.focusTarget().focus();
            } catch (error) {
                if (disposed) return;
                draft.uncertain = mayBeStored(error);
                if (draft.uncertain) refreshAdd();
                say(draft.uncertain ? 'Outcome unknown: it may have been saved. Reload the page before trying again.' : errorText(error));
                if (codeOf(error) === 'label_taken') label.setAttribute('aria-invalid', 'true');
            } finally {
                draft.pending = false;
                if (!disposed) refresh();
            }
        };
        save.addEventListener('click', () => { void submit(); });
        panel.addEventListener('input', (event) => { event.target.removeAttribute?.('aria-invalid'); say(''); refresh(); });
        panel.addEventListener('keydown', (event) => {
            if (event.defaultPrevented) return;
            if (event.key === 'Enter' && event.target.tagName === 'INPUT') { event.preventDefault(); void submit(); }
            if (event.key === 'Escape' && !draft.pending && !draft.uncertain) { event.preventDefault(); event.stopPropagation(); close(); }
        });
        drafts.add(draft);
        refresh();
        return draft;
    }

    const addRecord = (badge) => {
        if (badge.source === 'global') {
            linkedBadges.set(badge.id, {id:badge.id, badge});
            return;
        }
        addCustomRecord(badge);
    };

    // ---- Return link, deep links and loading ------------------------------------------------------------------

    // Return path: an explicit connector origin in the URL, else a same-origin connector page that linked here.
    const bindReturn = () => {
        const link = document.querySelector('#keys-return');
        const params = new URLSearchParams(window.location.search);
        let tab = params.get('from');
        let id = params.get('from_record');
        if (!Object.hasOwn(TAB_KINDS, tab || '')) {
            tab = null;
            try {
                const referrer = new URL(document.referrer);
                const back = new URLSearchParams(referrer.search);
                if (referrer.origin === window.location.origin && referrer.pathname === root.dataset.uiBase + '/configuration'
                    && Object.hasOwn(TAB_KINDS, back.get('tab') || '')) {
                    tab = back.get('tab');
                    id = back.get('record');
                }
            } catch { /* no usable referrer */ }
        }
        if (!tab) return;
        const record = /^[1-9][0-9]{0,9}$/.test(id || '') ? id : null;
        link.href = root.dataset.uiBase + '/configuration?' + new URLSearchParams({tab, ...(record ? {record} : {})});
        link.textContent = '← Back to ' + TAB_KINDS[tab];
        link.hidden = false;
    };
    // A #key-record-ID link (a connector's "Open in API Keys") brings that record's line into view and focuses it.
    const focusHash = () => {
        const match = /^#key-record-([1-9][0-9]*)$/.exec(window.location.hash);
        const id = match ? Number(match[1]) : null;
        const linked = linkedBadges.get(id)?.badge;
        const target = records.get(id)?.root || (linked && (
            globalRows.get(linked.global.key_id)?.panel || providers.get(linked.global.provider || groupOf(linked))?.card));
        if (!target) return;
        target.scrollIntoView({block:'center'});
        target.focus({preventScroll:true});
    };

    window.addEventListener('beforeunload', (event) => {
        if ([...records.values()].some((record) => record.dirty()) || [...drafts].some((draft) => draft.dirty())
            || [...globalRows.values()].some((row) => row.dirty())) event.preventDefault();
    });
    window.addEventListener('pagehide', (event) => { if (!event.persisted) disposed = true; });
    window.addEventListener('hashchange', focusHash);

    // Add Custom Key appends a new row; it is saved only by its own Save.
    addCustom.addEventListener('click', () => {
        const draft = createCustomDraft();
        customGrid.append(draft.panel);
        draft.panel.querySelector('input').focus();
    });
    bindReturn();

    // Reading the overview is safe to retry; records already on the page keep their drafts. It never writes.
    const load = async () => {
        if (document.activeElement === retry) status.focus();
        retry.disabled = true;
        status.classList.remove('visually-hidden');
        status.textContent = 'Loading keys…';
        try {
            const data = await api('');
            if (disposed) return;
            if (!Array.isArray(data.badges) || !data.badges.every(validBadge)) throw new Error('Invalid key list.');
            loaded = true;
            for (const badge of [...data.badges].sort((a, b) => a.id - b.id)) {
                if (records.has(badge.id)) records.get(badge.id).reload(badge);
                else addRecord(badge);
            }
            for (const record of records.values()) record.redraw();
            for (const draft of drafts) draft.refresh();
            refreshAdd();
            status.textContent = 'Keys loaded.';
            status.classList.add('visually-hidden');
            retry.hidden = true;
            focusHash();
        } catch {
            if (disposed) return;
            status.textContent = loaded ? 'Could not reload keys. Nothing changed; showing the last load.' : 'Could not load keys. Nothing changed.';
            retry.hidden = false;
            retry.disabled = false;
            refreshAdd();
        }
    };
    retry.addEventListener('click', load);
    refreshAdd();
    void load();
    void loadSharedKeys();
})();
