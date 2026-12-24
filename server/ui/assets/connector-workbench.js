/**
 * Connector workbench (LLM, TTS, STT and ITT configuration tabs): arranges the editor that the family controller
 * (connectors.js, tts-connectors.js, stt-connectors.js, itt-connector.js) renders into a selection header, a
 * Setup / Test tab pair and a footer holding Save or Create. It never writes records or calls providers itself:
 *   - Setup is the first and default tab and holds the controller's own fields; optional tuning goes under Advanced.
 *   - Test holds the saved-configuration check and the controller's own test, inline (inputs, Run and the result; no
 *     dialog). Tests only ever use the saved connector, and nothing reaches a provider until Run test (or a test's own
 *     Save and test) is chosen; showing the tab only fires "cw-test-shown" on the test, which the LLM test answers with
 *     its no-provider availability check. LLM and TTS add "Save and test", which submits the controller's own Save and
 *     readies the test only after that save succeeded; STT and ITT offer the same choice inside their own tests.
 *   - The API key becomes one dropdown: Global default (no badge saved) or Custom key, which reveals the controller's
 *     own badge select. A saved badge ID stays pinned.
 *   - LLM Setup is regrouped into a connector block, one field grid, the API key and a single Advanced accordion.
 *   - List cards (and the ITT service rows) show a compact service icon instead of the raw driver badge, chosen from
 *     the saved driver and URL with the same catalog, detection and art as the Setup tiles.
 *   - LLM and ITT New open a two-step Service -> Model dialog. It writes nothing: Continue to Setup fills the real new
 *     draft through the controller's own service tiles and fields, and Create stays the only save.
 *   - Shared shell (connector-workbench.css): the open list row stays in view, and at 900px and below the sidebar folds
 *     behind one picker button so the editor comes first. TTS Imported Voice Map sits under Advanced, and a known
 *     keyless local service (Parakeet, local TTS) shows no missing-key state while a Custom key stays available.
 * Every moved control stays inside the controller's form, so its locks, dirty tracking and unknown-outcome handling
 * still cover it. Controllers publish the draft state in root.dataset.connectorDirty (connectorBusy while a write is in
 * flight or its outcome is unknown) and fire "connector-saved".
 */
// API details for the four inline connector tests (window.ChimApiDetails). A test calls mount(resultCard) once and
// show(exchange) only after an explicit Run test; clear() on a new run or a save. Everything is set as plain text:
// the JSON body the browser sent to chim, chim's HTTP status, MIME type and size, and its response only when it
// parsed as JSON. Header values are never read. Members named like a credential are hidden, strings, lists and
// nesting are capped, and a body that is not JSON is never shown. Binary audio is summarised and never rendered.
window.ChimApiDetails = window.ChimApiDetails || (() => {
    'use strict';
    const MAX_TEXT = 12000;
    const MAX_STRING = 4000;
    const MAX_ITEMS = 50;
    const MAX_DEPTH = 6;
    const SECRET = new Set(['key', 'api_key', 'apikey', 'x_api_key', 'secret', 'client_secret', 'token', 'access_token',
        'refresh_token', 'id_token', 'bearer', 'password', 'passwd', 'authorization', 'auth', 'credential', 'credentials', 'cookie']);
    const hidden = (name) => SECRET.has(String(name).toLowerCase().replace(/-/g, '_'));
    const safe = (value, depth = 0) => {
        if (value === null || typeof value === 'boolean') return value;
        if (typeof value === 'number') return Number.isFinite(value) ? value : null;
        if (typeof value === 'string') return value.length > MAX_STRING ? value.slice(0, MAX_STRING) + ` … (${value.length - MAX_STRING} more characters)` : value;
        if (typeof value !== 'object') return null;
        if (depth >= MAX_DEPTH) return '[nested data not shown]';
        if (Array.isArray(value)) {
            const list = value.slice(0, MAX_ITEMS).map((entry) => safe(entry, depth + 1));
            if (value.length > MAX_ITEMS) list.push(`… ${value.length - MAX_ITEMS} more items`);
            return list;
        }
        const out = {};
        const entries = Object.entries(value);
        for (const [name, entry] of entries.slice(0, MAX_ITEMS)) out[name] = hidden(name) ? '[hidden]' : safe(entry, depth + 1);
        if (entries.length > MAX_ITEMS) out['…'] = `${entries.length - MAX_ITEMS} more members`;
        return out;
    };
    const pretty = (value) => {
        const json = JSON.stringify(safe(value), null, 2) ?? 'null';
        return json.length > MAX_TEXT ? json.slice(0, MAX_TEXT) + '\n… (truncated)' : json;
    };
    // Reads a JSON answer: {status, mime, bytes, body}; body is undefined when the answer is not JSON.
    const readJson = async (response) => {
        const mime = (response.headers.get('Content-Type') || '').split(';')[0].trim().slice(0, 100);
        const raw = await response.text().catch(() => '');
        let body;
        try { body = JSON.parse(raw); } catch { body = undefined; }
        return {status:response.status, mime, bytes:new TextEncoder().encode(raw).length, body};
    };
    const plainPath = (url) => {
        try { const parsed = new URL(url, window.location.href); return parsed.pathname + parsed.search; } catch { return ''; }
    };
    const node = (tag, className, text) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    };
    let copies = 0;
    // A scrollable, focusable text block with its own Copy button.
    const block = (label, text) => {
        const id = `cw-api-code-${++copies}`;
        const wrap = node('div', 'cw-api-code');
        const tools = node('div', 'cw-api-tools');
        const pre = node('pre', 'cw-api-pre', text);
        pre.id = id;
        pre.tabIndex = 0;
        pre.setAttribute('aria-label', label);
        const copy = node('button', 'btn-cancel cw-api-copy', 'Copy');
        copy.type = 'button';
        copy.setAttribute('aria-label', `Copy ${label}`);
        copy.setAttribute('aria-controls', id);
        const said = node('span', 'cw-api-copied');
        said.setAttribute('role', 'status');
        let timer;
        copy.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(text);
                said.textContent = 'Copied.';
            } catch {
                const range = document.createRange();
                range.selectNodeContents(pre);
                window.getSelection()?.removeAllRanges();
                window.getSelection()?.addRange(range);
                said.textContent = 'Selected. Press Ctrl+C to copy.';
            }
            clearTimeout(timer);
            timer = setTimeout(() => { said.textContent = ''; }, 2500);
        });
        tools.append(copy, said);
        wrap.append(tools, pre);
        return wrap;
    };
    const part = (title, ...children) => {
        const section = node('section', 'cw-api-part');
        section.append(node('h4', 'cw-api-heading', title), ...children.filter(Boolean));
        return section;
    };
    const line = (text, extra = '') => node('p', 'cw-api-line' + extra, text);
    const note = (text) => node('p', 'cw-api-note', text);

    // exchange: {method, url, body?, response: null | {status, mime, bytes, body?, binary?}, failure?, omit?,
    //            provider?: {request, response}, providerNote?, notes?: string[]}
    // A null response means no HTTP answer came back. omit names the one response member shown as provider data.
    const render = (exchange) => {
        const method = String(exchange.method || 'GET').toUpperCase();
        const parts = [part('Browser request to chim', line(`${method} ${plainPath(exchange.url)}`),
            exchange.body === undefined ? note('No body.') : block('request JSON sent to chim', pretty(exchange.body)))];
        const answer = exchange.response;
        if (!answer) {
            parts.push(part('chim response', line('No response', ' cw-api-none'),
                note(exchange.failure || 'The request failed before chim answered (network error, timeout or stopped request).')));
        } else {
            const facts = [`HTTP ${answer.status}`, answer.mime || 'no content type', Number.isSafeInteger(answer.bytes) ? `${answer.bytes} bytes` : 'size unknown'].join(' · ');
            let shown;
            if (answer.binary) shown = note(answer.binary);
            else if (answer.body === undefined) shown = note('The response was not JSON, so its content is not shown.');
            else {
                let body = answer.body;
                if (exchange.omit && body && typeof body === 'object' && !Array.isArray(body) && Object.hasOwn(body, exchange.omit)) {
                    body = {...body, [exchange.omit]:'[shown under Provider exchange]'};
                }
                shown = block('response JSON from chim', pretty(body));
            }
            parts.push(part('chim response', line(facts), shown));
        }
        if (exchange.provider) {
            const provider = part('Provider exchange (reported by chim)',
                note('What chim sent to the provider and the bounded answer it kept. The browser never contacts the provider.'),
                node('p', 'cw-api-sub', 'Request'), block('provider request reported by chim', pretty(exchange.provider.request ?? null)),
                node('p', 'cw-api-sub', 'Response'), block('provider response reported by chim', pretty(exchange.provider.response ?? null)));
            provider.classList.add('cw-api-provider');
            parts.push(provider);
        } else if (exchange.providerNote) {
            parts.push(part('Provider exchange', note(exchange.providerNote)));
        }
        for (const text of exchange.notes || []) parts.push(note(text));
        return parts;
    };
    // Adds a closed "API details" disclosure at the end of the result card; its open state is kept across runs.
    const mount = (card) => {
        const details = node('details', 'cw-api');
        details.hidden = true;
        const body = node('div', 'cw-api-body');
        details.append(node('summary', 'cw-api-summary', 'API details'), body);
        card.append(details);
        return {
            show(exchange) { body.replaceChildren(...render(exchange)); details.hidden = false; },
            clear() { body.replaceChildren(); details.hidden = true; },
        };
    };
    return {mount, readJson};
})();

(() => {
    'use strict';
    const root = document.querySelector('.connectors-page');
    if (!root || window.ChimEditorRedirecting) return;
    const content = root.querySelector('#connector-content');
    const listBox = root.querySelector('#connector-list');
    if (!content) return;
    const entity = root.dataset.entity;
    const families = {
        'llm-connector': {noun:'LLM',saveAndTest:true,
            lead:'Run test sends one short prompt. Provider charges may apply.'},
        'tts-connector': {noun:'TTS',saveAndTest:true,
            lead:'Run test speaks your line through the saved connector. Provider charges may apply.'},
        'stt-connector': {noun:'STT',saveAndTest:false,
            lead:'Run test sends the bundled recording to the saved connector and compares the transcript with the expected words. Provider charges may apply.'},
        'itt-connector': {noun:'ITT',saveAndTest:false,lead:''},
    };
    const fam = families[entity];
    if (!fam) return;
    // The controller's inline test (connectors.js with llm-connector-test.js, tts-connectors.js, stt-connectors.js, itt-connector.js).
    const hostSelector = '[data-cw-test-host]';
    let seen = null;
    let disconnect = () => {};

    const el = (tag,attributes = {},text = '') => {
        const node = document.createElement(tag);
        for (const [name,value] of Object.entries(attributes)) node.setAttribute(name,value);
        if (text) node.textContent = text;
        return node;
    };
    const flatText = (node) => [...node.childNodes].map((child) => child.textContent.trim()).filter(Boolean).join(' · ');

    const build = (form) => {
        if (form.dataset.workbench) return;
        form.dataset.workbench = '1';
        const submit = form.querySelector('button[type=submit]');
        if (!submit) return;
        const creating = submit.textContent.trim() === 'Create';
        if (creating) form.dataset.cwCreating = '1';
        const actionRow = submit.closest('.btn-row');
        const feedback = form.querySelector('[data-save-status]');
        const cancel = actionRow?.querySelector('[data-cancel]');
        const actions = actionRow ? [...actionRow.querySelectorAll('[data-clone],[data-export],[data-delete]')] : [];
        // Notes about testing and the saved configuration check belong on the Test tab.
        const notes = [...form.querySelectorAll('.connector-readiness')];
        // A reminder to save before testing is replaced by the Test tab's own draft state.
        for (const note of notes.filter((entry) => !entry.matches('[data-readiness]') && !entry.querySelector('[data-readiness]'))) {
            note.remove();
            notes.splice(notes.indexOf(note),1);
        }
        if (entity === 'itt-connector' && actionRow?.nextElementSibling?.matches('.orm-note:not(.connector-readiness)')) actionRow.nextElementSibling.remove();

        // Selection header: name, service and saved state, assignments, and the actions on the saved record.
        const head = el('div',{class:'cw-head'});
        const titleBox = el('div',{class:'cw-title-box'});
        const title = el('h2',{class:'cw-title',id:'cw-title'});
        const meta = el('p',{class:'cw-meta'});
        const usage = el('p',{class:'cw-usage'});
        titleBox.append(title,meta,usage);
        head.append(titleBox);
        if (actions.length) {
            const group = el('div',{class:'cw-actions',role:'group','aria-label':'Saved connector actions'});
            group.append(...actions);
            head.append(group);
        }
        const labelInput = form.elements.namedItem('label');
        const describe = () => {
            title.textContent = labelInput?.value.trim() || (creating ? `New ${fam.noun} Connector` : `${fam.noun} Connector`);
            meta.textContent = '';
            meta.hidden = true;
        };
        const describeUsage = () => {
            const line = !creating && listBox?.querySelector(':scope [data-id].active .conn-usage.in-use');
            usage.textContent = line ? flatText(line) : '';
            usage.hidden = !line;
        };

        // Tabs and panels.
        const tabs = el('div',{class:'cw-tabs',role:'tablist','aria-label':`${fam.noun} connector sections`});
        const makeTab = (name,text) => el('button',{type:'button',role:'tab',class:'cw-tab',id:`cw-tab-${name}`,'aria-controls':`cw-panel-${name}`},text);
        const setupTab = makeTab('setup','Setup');
        const testTab = makeTab('test','Test');
        tabs.append(setupTab,testTab);
        const setupPanel = el('div',{class:'cw-panel',role:'tabpanel',id:'cw-panel-setup','aria-labelledby':'cw-tab-setup'});
        const testPanel = el('div',{class:'cw-panel cw-test',role:'tabpanel',id:'cw-panel-test','aria-labelledby':'cw-tab-test',tabindex:'0'});
        setupPanel.append(...form.childNodes);
        let testHost = null;
        const select = (name,focus = false) => {
            for (const [tab,panel] of [[setupTab,setupPanel],[testTab,testPanel]]) {
                const on = tab.id === `cw-tab-${name}`;
                tab.setAttribute('aria-selected',String(on));
                tab.tabIndex = on ? 0 : -1;
                panel.hidden = !on;
                if (on && focus) tab.focus();
            }
            // Showing the tab never sends anything to a provider; the LLM test only checks the saved connector here.
            if (name === 'test') testHost?.dispatchEvent(new CustomEvent('cw-test-shown'));
        };
        for (const tab of [setupTab,testTab]) tab.addEventListener('click',() => select(tab === setupTab ? 'setup' : 'test'));
        tabs.addEventListener('keydown',(event) => {
            const order = ['setup','test'];
            const current = order.indexOf(event.target.id.replace('cw-tab-',''));
            if (current < 0) return;
            const next = {ArrowRight:(current + 1) % order.length,ArrowLeft:(current + order.length - 1) % order.length,Home:0,End:order.length - 1}[event.key];
            if (next === undefined) return;
            event.preventDefault();
            select(order[next],true);
        });

        // Test tab: what the real test does, whether the draft differs from what it would test, and the controller's own
        // inline test (its inputs, Run and the result). The test stays inside the form, so the controller's locks cover it.
        const lead = el('p',{class:'cw-test-lead'});
        const state = el('p',{class:'cw-test-state',role:'status',tabindex:'-1'});
        const testActions = el('div',{class:'btn-row cw-test-actions'});
        const saveTest = fam.saveAndTest && !creating && setupPanel.querySelector(hostSelector) ? el('button',{type:'button',class:'btn-save save-button','data-save-test':''},'Save and test') : null;
        if (saveTest) testActions.append(saveTest);
        testPanel.append(lead,state,testActions,...notes);
        // The STT controller may add its test after this runs; it is adopted whenever it appears.
        const adopt = () => {
            const found = form.querySelector(hostSelector) || setupPanel.querySelector(hostSelector);
            if (!found || found.dataset.cwAdopted) return false;
            found.dataset.cwAdopted = '1';
            testHost = found;
            testPanel.append(testHost);
            return true;
        };
        adopt();
        const runButton = () => testHost?.querySelector('[data-cw-run]');
        const saveFirst = Boolean(testHost?.querySelector('[data-save-first]'));
        if (entity === 'itt-connector') {
            lead.textContent = saveFirst
                ? 'Run test sends the bundled sample image to the saved connector, as default vision. Provider charges may apply.'
                : 'Default vision does not use this connector, so the test only checks its saved configuration and sends nothing. Choose it for default vision in Settings to test it with the sample image.';
        } else lead.textContent = fam.lead;

        // Footer: draft state, save feedback, Cancel for a new draft, and Save or Create.
        const foot = el('div',{class:'cw-foot'});
        const draft = el('span',{class:'cw-draft'});
        const footText = el('div',{class:'cw-foot-text'});
        footText.append(draft);
        if (feedback) footText.append(feedback);
        const footButtons = el('div',{class:'cw-foot-buttons'});
        if (cancel) footButtons.append(cancel);
        footButtons.append(submit);
        foot.append(footText,footButtons);
        actionRow?.remove();
        form.prepend(head,tabs);
        form.append(setupPanel,testPanel,foot);
        // Saving from the Test tab returns to Setup, where any refused value is named and focused.
        submit.addEventListener('click',() => select('setup'));

        const update = () => {
            const dirty = root.dataset.connectorDirty === '1';
            draft.textContent = creating ? `New connector: nothing is saved until you choose ${submit.textContent.trim() || 'Create'}.` : dirty ? 'Unsaved changes.' : 'No unsaved changes.';
            draft.dataset.state = creating || dirty ? 'dirty' : 'clean';
            if (creating) state.textContent = `Save the connector first (${submit.textContent.trim() || 'Create'}). Tests run on saved connectors only; a draft is never tested.`;
            else if (dirty) state.textContent = saveFirst ? 'Unsaved changes. Test saves them first, then tests the saved connector.'
                : fam.saveAndTest ? 'Unsaved changes are not tested. Save and test, or test the settings as they were last saved.'
                : entity === 'stt-connector' ? 'Unsaved changes are not tested. The test lets you save them first or test the saved settings.'
                : 'Unsaved changes are not checked; the check uses the saved configuration.';
            else state.textContent = '';
            state.hidden = !creating && !dirty;
            if (saveTest) saveTest.hidden = !dirty;
            // STT names its own buttons (Run test, or Save and test and Test saved settings).
            const run = runButton();
            if (run) {
                run.textContent = entity === 'itt-connector' && !saveFirst ? 'Check saved settings'
                    : entity === 'itt-connector' && dirty ? 'Save and test' : dirty ? 'Test saved settings' : 'Run test';
            }
            describe();
            picker?.describe();
        };

        // Save and test: the controller's own Save. Only when that save reported success does the test get ready for the
        // saved settings; Run test still sends it, as it did in the test dialog.
        saveTest?.addEventListener('click',() => {
            if (submit.disabled) {
                state.textContent = 'This draft cannot be saved now. Nothing was tested. ' + (feedback?.textContent || '');
                return;
            }
            let saved = false;
            const onSaved = () => { saved = true; };
            const onUnlocked = () => {
                root.removeEventListener('connector-saved',onSaved);
                if (saved && testHost?.isConnected) {
                    select('test');
                    state.hidden = false;
                    state.textContent = 'Saved. Choose Run test to test the saved connector.';
                    const run = runButton();
                    if (run && !run.disabled) { run.focus(); return; }
                    // The LLM test re-checks the saved connector first; Run takes focus once it is enabled, if focus is still here.
                    state.focus();
                    if (!run) return;
                    const watch = new MutationObserver(() => {
                        if (run.disabled) return;
                        watch.disconnect();
                        if (document.activeElement === state) run.focus();
                    });
                    watch.observe(run,{attributes:true,attributeFilter:['disabled']});
                    setTimeout(() => watch.disconnect(),30000);
                    return;
                }
                state.textContent = 'Not saved, so nothing was tested. ' + (feedback?.textContent || '');
            };
            root.addEventListener('connector-saved',onSaved,{once:true});
            root.addEventListener('connector-unlocked',onUnlocked,{once:true});
            form.requestSubmit(submit);
            // A refused draft never starts a save (its controls are not locked), so no unlock follows.
            if (!submit.disabled) {
                root.removeEventListener('connector-saved',onSaved);
                root.removeEventListener('connector-unlocked',onUnlocked);
                state.textContent = 'Not saved, so nothing was tested. ' + (feedback?.textContent || '');
            }
        });

        advanced(form);
        const listeners = new AbortController();
        badgeChoice(form,listeners.signal);
        form.addEventListener('input',update);
        form.addEventListener('change',update);
        root.addEventListener('connector-unlocked',update,{signal:listeners.signal});
        root.addEventListener('connector-saved',update,{signal:listeners.signal});
        const usageObserver = new MutationObserver(describeUsage);
        if (listBox) usageObserver.observe(listBox,{childList:true,subtree:true,characterData:true});
        new MutationObserver(() => { if (adopt()) update(); }).observe(form,{childList:true,subtree:true});
        describeUsage();
        update();
        select('setup');
        disconnect = () => { listeners.abort(); usageObserver.disconnect(); };
        // A choice handed over from the New dialog on another page fills this new draft once.
        if (creating && new URLSearchParams(window.location.hash.slice(1)).has('cw_service')) {
            window.history.replaceState(window.history.state,'',window.location.pathname + window.location.search);
            if (wizard && handoff) {
                const choice = handoff;
                handoff = null;
                wizard.apply(form,choice);
            }
        }
    };

    // Provider-specific optional tuning goes under one Advanced disclosure; nothing is hidden that holds an error.
    const advanced = (form) => {
        if (entity === 'llm-connector') { layoutLlm(form); openOnError(form.querySelector('.cw-advanced')); return; }
        if (entity === 'tts-connector') {
            const inner = form.querySelector('.tts-advanced .collapsible-content');
            // The default voices stay on Setup (layoutFamily); other stored values go under Advanced.
            const groups = ['[data-other-group]'].map((selector) => form.querySelector(selector)).filter(Boolean);
            if (inner && groups.length) inner.prepend(...groups);
            if (inner) voiceMapToAdvanced(form,inner);
        }
        layoutFamily(form);
        openOnError(form.querySelector('.cw-advanced'));
    };

    // TTS Imported Voice Map: only connectors imported from CHIM use it, so it sits first under Advanced instead of in the
    // provider grid. The controller rebuilds its provider fields on every service change; each rebuild's map field is
    // moved again (the same element, ID and listeners) and a map from an earlier service is dropped with its rebuild.
    const VOICE_MAP = 'imported_chim_voice_compat';
    const voiceMapToAdvanced = (form,inner) => {
        const box = form.querySelector('[data-provider-fields]');
        if (!box) return;
        const holder = el('div',{class:'cw-voice-map'});
        inner.prepend(holder);
        const move = () => holder.replaceChildren(...[...box.querySelectorAll(`[data-meta-key="${VOICE_MAP}"]`)]
            .map((control) => control.closest('.field-block')).filter((block) => block && box.contains(block)));
        // Only a rebuild (added fields) moves anything; the removal this causes is not a rebuild.
        new MutationObserver((records) => { if (records.some((record) => record.addedNodes.length)) move(); }).observe(box,{childList:true});
        move();
    };
    // A closed Advanced never hides a refused value: it opens when a field inside is marked invalid.
    const openOnError = (details) => {
        if (!(details instanceof HTMLDetailsElement)) return;
        const check = () => { if (!details.open && details.querySelector('[aria-invalid="true"]')) details.open = true; };
        new MutationObserver(check).observe(details,{subtree:true,childList:true,attributes:true,attributeFilter:['aria-invalid']});
        check();
    };

    // ---- Service tiles (TTS, STT, ITT) ----
    // One tile per service or named setup the server runs. Setups that share a driver stay distinct and are told apart by
    // their endpoint, as the controllers do (Parakeet vs OpenAI Whisper, Nano-GPT vs OpenAI, LLM Studio vs Custom).
    // Approved provider images are the LLM picker's own assets; the speech services use official project or publisher art
    // stored locally under assets/connector-icons (no hotlinking). A service with no art keeps a local monogram tile.
    const PARAKEET_URL = 'http://127.0.0.1:8022/v1/audio/transcriptions';
    const WHISPER_URL = 'https://api.openai.com/v1/audio/transcriptions';
    const STUDIO_URL = 'http://127.0.0.1:1234/v1/chat/completions';
    const NANO_URL = 'https://api.nano-gpt.com/api/v1/chat/completions';
    const OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';
    const OPENAI_CHAT_URL = 'https://api.openai.com/v1/chat/completions';
    const catalogs = {
        'tts-connector': [
            {id:'pockettts',driver:'pockettts',name:'PocketTTS',mono:'Pk',hue:174,local:true,keyless:true,localMark:true,icon:'connector-icon-pockettts.png'},
            {id:'chatterbox',driver:'chatterbox',name:'Chatterbox',mono:'Cb',hue:280,local:true,keyless:true,localMark:true,icon:'connector-icon-chatterbox.png'},
            {id:'xtts-fastapi',driver:'xtts-fastapi',name:'XTTS',mono:'XT',hue:212,local:true,keyless:true,localMark:true,icon:'connector-icon-xtts.png'},
            {id:'higgs',driver:'higgs',name:'Higgs TTS 3',mono:'Hg',hue:206,local:true,keyless:true,localMark:true},
            {id:'omnivoice',driver:'omnivoice',name:'OmniVoice',mono:'Ov',hue:140,local:true,keyless:true,localMark:true,icon:'connector-icon-omnivoice.png'},
            {id:'cartesia',driver:'cartesia',name:'Cartesia',mono:'Ca',hue:16,icon:'connector-icon-cartesia.png'},
            {id:'inworld',driver:'inworld',name:'Inworld',mono:'In',hue:248,icon:'connector-icon-inworld.png'},
        ],
        'stt-connector': [
            {id:'deepgram',driver:'deepgram',name:'Deepgram',mono:'Dg',hue:158,icon:'connector-icon-deepgram.png'},
            {id:'parakeet',driver:'openai',url:PARAKEET_URL,name:'Parakeet',mono:'Pa',hue:96,local:true,keyless:true,localMark:true,icon:'connector-icon-nvidia.png'},
            {id:'whisper',driver:'openai',url:WHISPER_URL,name:'OpenAI Whisper',icon:'llm-icon-openai.jpg'},
            {id:'localwhisper',driver:'localwhisper',name:'Local Whisper',mono:'LW',hue:36,local:true,keyless:true,localMark:true,icon:'llm-icon-openai.jpg'},
            {id:'inworld',driver:'inworld',name:'Inworld',mono:'In',hue:248,icon:'connector-icon-inworld.png'},
        ],
        'itt-connector': [
            {id:'openrouter',driver:'openrouter',url:OPENROUTER_URL,name:'OpenRouter',icon:'llm-icon-openrouter.jpg'},
            {id:'local',driver:'local',url:STUDIO_URL,name:'DwemerDistro LLM Studio',icon:'llm-icon-dwemerdistro.webp',local:true},
            {id:'openai',driver:'openai',url:OPENAI_CHAT_URL,name:'OpenAI',icon:'llm-icon-openai.jpg'},
            {id:'nanogpt',driver:'openai',url:NANO_URL,name:'Nano-GPT',icon:'llm-icon-nanogpt.jpg'},
            {id:'custom',driver:'local',url:'',name:'Custom',icon:'llm-icon-custom.jpg'},
            {id:'llamacpp',driver:'llamacpp',name:'llama.cpp',mono:'Ll',hue:220,sat:12,local:true,localMark:true},
        ],
    };
    // keyless: a local service that needs no API key (the key choice stays available for a server that asks for one).
    // Which tile a driver and endpoint stand for (the controllers' own rules).
    const detectors = {
        'stt-connector': (driver,url) => driver === 'openai' ? (/:8022\/|parakeet/i.test(url) ? 'parakeet' : 'whisper') : driver,
        'itt-connector': (driver,url) => driver === 'openai' ? (/nano-gpt\.com/i.test(url) ? 'nanogpt' : 'openai')
            : driver === 'local' ? (/\/\/(127\.0\.0\.1|localhost):1234\//i.test(url) ? 'local' : 'custom') : driver,
    };
    // The service presets (connector-presets.js) list the same services, told apart by the same rules.
    root.connectorCatalog = {services:catalogs[entity] || [],detect:(driver,url) => (detectors[entity] || ((value) => value))(String(driver || ''),String(url || '').trim())};
    const svgNs = 'http://www.w3.org/2000/svg';
    const LOCAL_MARK = '<path d="M44 12.5l5-4.2 5 4.2V18h-10z" fill="rgb(242,124,17)" stroke="#1a1a1a" stroke-width="1"/>';
    // Monogram tile: a flat colour square, the initials and a small mark (sound waves for TTS, a microphone for STT,
    // a lens for ITT). Local services carry a house mark in the corner. Colours are presentation only.
    const monogram = (service,suffix = '') => {
        const svg = document.createElementNS(svgNs,'svg');
        svg.setAttribute('viewBox','0 0 56 56');
        svg.setAttribute('aria-hidden','true');
        svg.setAttribute('focusable','false');
        const sat = service.sat ?? 46;
        const top = `hsl(${service.hue} ${sat}% 34%)`;
        const bottom = `hsl(${service.hue} ${sat}% 20%)`;
        const glyph = {'tts-connector':'<path d="M21 45h3M26 43v4M31 41v8M36 43v4" stroke="#fff" stroke-opacity=".55" stroke-width="2" stroke-linecap="round"/>',
            'stt-connector':'<rect x="25.5" y="39" width="5" height="8" rx="2.5" fill="#fff" fill-opacity=".55"/><path d="M22.5 44a5.5 5.5 0 0 0 11 0M28 49.5v1.5" stroke="#fff" stroke-opacity=".55" stroke-width="1.6" fill="none" stroke-linecap="round"/>',
            'itt-connector':'<circle cx="28" cy="44" r="4" stroke="#fff" stroke-opacity=".55" stroke-width="2" fill="none"/>'}[entity] || '';
        const id = 'cw-g-' + service.id.replace(/[^a-z0-9-]/gi,'') + suffix;
        svg.innerHTML = `<defs><linearGradient id="${id}" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="${top}"/><stop offset="1" stop-color="${bottom}"/></linearGradient></defs>`
            + `<rect width="56" height="56" fill="url(#${id})"/>`
            + `<text x="28" y="33" text-anchor="middle" font-family="Segoe UI, Arial, sans-serif" font-size="${service.mono.length > 2 ? 15 : 19}" font-weight="700" fill="#fff" letter-spacing=".5">${service.mono.replace(/[<&>"']/g,'')}</text>`
            + glyph
            + (service.local ? LOCAL_MARK : '');
        return svg;
    };
    // Service art: the service's stored image (an SVG wrapper adds the local house mark where the catalog asks for it),
    // otherwise the monogram. Setup tiles, list icons and the New connector dialog all draw from here.
    const art = (service,suffix = '') => {
        if (!service.icon) return monogram(service,suffix);
        const src = `${root.dataset.uiBase}/assets/${service.icon}`;
        if (!service.localMark) return el('img',{src,alt:'',width:'56',height:'56',decoding:'async'});
        const svg = document.createElementNS(svgNs,'svg');
        svg.setAttribute('viewBox','0 0 56 56');
        svg.setAttribute('aria-hidden','true');
        svg.setAttribute('focusable','false');
        const image = document.createElementNS(svgNs,'image');
        for (const [name,value] of Object.entries({href:src,width:'56',height:'56',preserveAspectRatio:'xMidYMid meet'})) image.setAttribute(name,value);
        svg.append(image);
        // Same house, lifted into the corner so it clears wordmarks near the top of the artwork.
        svg.insertAdjacentHTML('beforeend',LOCAL_MARK.replace('M44 12.5l5-4.2 5 4.2V18h-10z','M45.5 5l5-4.2 5 4.2v5.3h-10z'));
        return svg;
    };

    // Name, Service, the primary field grid, API key, one Advanced, footer: the LLM Setup order. Every moved control stays
    // in the controller's form with its own ID, name and listeners; the original Service and Named setup selects stay as
    // the saved controls, hidden under the tiles that drive them.
    const layoutFamily = (form) => {
        const q = (selector) => form.querySelector(selector);
        const editorGrid = q('.editor-grid');
        const driver = form.elements.namedItem('driver');
        if (!editorGrid || !(driver instanceof HTMLSelectElement)) return;
        const urlInput = form.elements.namedItem('url');
        const key = form.elements.namedItem('api_badge_id');
        const preset = q('select[data-preset]');
        const presetNote = q('[data-preset-note]');
        const nameBlock = form.elements.namedItem('label')?.closest('.field-block');
        const driverBlock = driver.closest('.field-block');
        const urlBlock = q('#url_block');
        const keyBlock = q('#api_badge_block');
        const providerBox = q('[data-provider-fields], [data-provider-options]');
        const providerGroup = providerBox?.closest('.meta-group');

        const stack = el('div',{class:'cw-llm cw-stack'});
        const identity = el('div',{class:'cw-llm-identity'});
        if (nameBlock) { nameBlock.classList.add('cw-field'); identity.append(nameBlock); }

        // Service: tiles for the services this server runs, the current service in the label, and the service notes.
        const serviceField = el('div',{class:'cw-field cw-service'});
        const serviceLabel = el('div',{class:'cw-service-label',id:'cw-service-label'});
        const picker = el('div',{class:'service-picker cw-svc-tiles'});
        const icons = el('div',{class:'service-icons',role:'group','aria-labelledby':'cw-service-label'});
        picker.append(icons);
        const notes = el('div',{class:'cw-service-notes'});
        const status = el('p',{class:'cw-service-status orm-note',role:'status','aria-live':'polite'});
        status.hidden = true;
        serviceField.append(serviceLabel,picker,notes);
        for (const note of [presetNote,q('[data-voice-help]'),q('#custom_note')]) if (note) notes.append(note);
        notes.append(status);
        identity.append(serviceField);

        const running = new Set([...driver.options].filter((option) => option.value && !option.textContent.startsWith('Unavailable')).map((option) => option.value));
        const known = catalogs[entity] || [];
        const services = known.filter((service) => running.has(service.driver));
        // A driver the server runs that the catalog does not know still gets a tile, named as the select names it.
        for (const option of driver.options) {
            if (!running.has(option.value) || known.some((service) => service.driver === option.value)) continue;
            const name = option.textContent.trim() || option.value;
            services.push({id:option.value,driver:option.value,name,mono:name.replace(/[^A-Za-z0-9]/g,'').slice(0,2) || '?',hue:220,sat:12});
        }
        const detect = () => (detectors[entity] || ((value) => value))(driver.value,String(urlInput?.value || '').trim());
        const tiles = services.map((service) => {
            const local = service.local ? ' · local service' : '';
            const tile = el('button',{type:'button',class:'service-icon','data-service':service.id,'aria-pressed':'false','aria-label':service.name,title:service.name + local});
            if (service.icon) tile.dataset.icon = service.icon.replace(/^llm-icon-|\..*$/g,'');
            tile.append(art(service));
            tile.addEventListener('click',() => choose(service));
            icons.append(tile);
            return tile;
        });

        const fire = (control,value) => {
            if (!control || control.value === value) return false;
            control.value = value;
            control.dispatchEvent(new Event('input',{bubbles:true}));
            control.dispatchEvent(new Event('change',{bubbles:true}));
            return true;
        };
        const endpoints = new Set(known.map((service) => service.url).filter(Boolean));
        const choose = (service) => {
            status.hidden = true;
            if (detect() === service.id) return;
            // A new connector's named setup fills its own fields (endpoint, driver, label, metadata defaults).
            if (preset && [...preset.options].some((option) => option.value === service.id)) {
                preset.value = service.id;
                preset.dispatchEvent(new Event('change',{bubbles:true}));
                sync();
                return;
            }
            if (preset) preset.value = '';
            fire(driver,service.driver);
            // Setups sharing a driver differ by endpoint. Like the controllers, the endpoint follows only when it is empty or
            // still a known service default; a typed endpoint is kept. A key never follows a changed endpoint.
            if (urlInput && service.url !== undefined) {
                const current = urlInput.value.trim();
                if (current !== service.url && (current === '' || endpoints.has(current))) {
                    fire(urlInput,service.url);
                    const cleared = key instanceof HTMLSelectElement && fire(key,'');
                    if (cleared) { status.textContent = 'The endpoint changed, so the API key was set back to Global default. Choose the key for this service.'; status.hidden = false; }
                } else if (detect() !== service.id && current !== service.url) {
                    status.textContent = `Your endpoint ${current} was kept. ${service.name} uses ${service.url || 'an endpoint you enter'}; change the URL to switch.`;
                    status.hidden = false;
                }
                if (service.url === '' && urlInput.value === '') urlInput.focus();
            }
            sync();
        };
        const sync = () => {
            const current = detect();
            const definition = services.find((service) => service.id === current);
            for (const tile of tiles) {
                const on = tile.dataset.service === current;
                tile.classList.toggle('active',on);
                tile.setAttribute('aria-pressed',String(on));
            }
            const stored = driver.selectedOptions[0]?.textContent.replace(/^Unavailable:\s*/,'') || driver.value;
            serviceLabel.textContent = 'Service: ' + (definition ? definition.name : driver.value ? `${stored} (not available on this server)` : 'none selected');
        };
        form.addEventListener('input',sync);
        form.addEventListener('change',sync);
        sync();

        // Primary fields: URL and the service's own settings in one grid; the controllers keep rebuilding their field box.
        const grid = el('div',{class:'cw-grid'});
        if (urlBlock) { urlBlock.classList.add('cw-field'); grid.append(urlBlock); }
        if (providerBox) {
            const holder = el('div',{class:'cw-provider-fields'});
            holder.append(providerBox);
            grid.append(holder);
        }
        // Anything else the controller placed in its grid (other than the hidden selects) stays, in order.
        for (const leftover of [...editorGrid.children]) if (leftover !== driverBlock && leftover !== preset?.closest('.field-block')) grid.append(leftover);
        stack.append(identity,grid);
        if (keyBlock) { keyBlock.classList.add('cw-field','cw-key-block'); stack.append(keyBlock); }
        // TTS default voices (fallback_male / fallback_female metadata) are a visible pair on Setup, not Advanced.
        const voices = q('[data-fallback-group]');
        if (voices) { voices.classList.add('cw-default-voices'); stack.append(voices); }

        // The original selects stay in the form as the saved controls; the tiles above drive them.
        const presetBlock = preset?.closest('.field-block');
        const hiddenControls = el('div',{class:'cw-hidden-controls',hidden:''});
        hiddenControls.append(...[driverBlock,presetBlock].filter(Boolean));
        stack.append(hiddenControls);
        editorGrid.replaceWith(stack);

        // One Advanced: the controller's own disclosure (TTS voice field, fallbacks, metadata; STT/ITT metadata JSON).
        const details = q('.tts-advanced, .connector-metadata');
        if (details) {
            details.classList.add('cw-advanced');
            const summary = details.querySelector(':scope > summary');
            if (summary) {
                summary.textContent = 'Advanced';
                // Only TTS has more than one thing inside; elsewhere a second name would just repeat Advanced.
                if (entity === 'tts-connector') summary.append(el('span',{class:'cw-advanced-count'},'Voice Map, Voice Field, Extra Options'));
            }
            const unused = providerGroup?.querySelector('.itt-unused-note');
            if (unused) details.querySelector('.collapsible-content')?.prepend(unused);
            stack.after(details);
        }
        // The provider heading repeats the Service label; it stays in the form (controllers rewrite it) but is not shown.
        if (providerGroup) providerGroup.hidden = true;
    };

    // LLM Setup: the controller's own controls (same elements, IDs and names) regrouped into a connector block, one field
    // grid, the API key row and a single Advanced accordion. Rows the controller shows or hides by ID keep their IDs.
    const layoutLlm = (form) => {
        const columns = form.querySelector('.two-col-llm');
        if (!columns) return;
        const q = (selector) => form.querySelector(selector);
        const field = (...nodes) => {
            const box = el('div',{class:'cw-field'});
            box.append(...nodes.filter(Boolean));
            return box;
        };
        // A donor slider pair (label cell, slider cell holding the number box) becomes one field: label, slider, number.
        const rangeField = (name) => {
            const range = q(`#rng_${name}`);
            const number = form.elements.namedItem(name);
            if (!range || !number) return null;
            const label = q(`label[for="rng_${name}"]`);
            const cells = [label?.parentElement,range.parentElement].filter((cell) => cell && cell !== form && cell.closest('.kv-grid'));
            const row = el('div',{class:'cw-range'});
            row.append(range,number);
            const box = field(label,row);
            box.dataset.cwRange = name;
            for (const cell of cells) cell.remove();
            return box;
        };
        const tidy = (row) => { if (row) { row.removeAttribute('style'); row.classList.add('cw-field'); } return row; };

        const main = el('div',{class:'cw-llm'});
        // Connector: name and service, with the service's own notes.
        const nameLabel = q('label[for="c-label"]');
        const identity = el('div',{class:'cw-llm-identity'});
        if (nameLabel) identity.append(field(nameLabel,form.elements.namedItem('label')));
        const serviceLabel = q('#service_label');
        if (serviceLabel) {
            identity.append(field(serviceLabel,q('.service-picker'),q('#service_input'),q('#service_signup_link'),q('#service_tos_warning'),q('[data-service-note]'),q('#custom_note')));
        }
        // A new connector's decision presets sit with the service choice they replace.
        const decisionPresets = q('.decision-presets');
        if (decisionPresets) identity.append(decisionPresets);
        // Model settings: one grid, so hidden rows (URL, provider, driver) leave no gaps.
        const grid = el('div',{class:'cw-grid'});
        const maxLabel = q('label[for="c-max_tokens"]');
        maxLabel?.removeAttribute('style');
        const maxTokens = maxLabel ? field(maxLabel,form.elements.namedItem('max_tokens')) : null;
        grid.append(...[q('#model_row'),q('#provider_row'),maxTokens,rangeField('temperature'),q('#url_row'),q('#driver_row')].filter(Boolean).map(tidy));
        const keyRow = tidy(q('#api_key_row'));

        // Advanced: one accordion holding response switches, sampling overrides and metadata, without nested headings.
        const box = el('details',{class:'collapsible cw-advanced'});
        const summary = el('summary',{class:'collapsible-header'},'Advanced');
        const count = el('span',{class:'cw-advanced-count'});
        summary.append(count);
        const inner = el('div',{class:'collapsible-content cw-advanced-body'});
        const flags = el('div',{class:'cw-flags',role:'group','aria-label':'Response handling'});
        flags.append(...form.querySelectorAll('#reasoning_row > .label-with-toggle, #json_toggles > .label-with-toggle'));
        if (flags.children.length) inner.append(flags);
        const sampling = q('.advanced-box');
        if (sampling) {
            sampling.classList.add('cw-sampling');
            q('#advanced-title')?.classList.add('cw-sr-only');
            const names = ['presence_penalty','frequency_penalty','repetition_penalty','top_p','top_k','min_p','top_a'];
            const fields = names.map(rangeField).filter(Boolean);
            const samplingGrid = sampling.querySelector('.kv-grid') || el('div');
            samplingGrid.className = 'cw-grid cw-grid-compact';
            samplingGrid.replaceChildren(...fields);
            sampling.append(samplingGrid);
            const clear = q('[data-clear-advanced]');
            if (clear) {
                const clearRow = clear.parentElement;
                const actions = el('div',{class:'cw-sampling-actions'});
                actions.append(clear);
                sampling.append(actions);
                if (clearRow && !clearRow.children.length) clearRow.remove();
            }
            inner.append(sampling);
        }
        // Metadata and any field without its own control: the controller's nested disclosure is flattened into this one.
        const metadata = q('.connector-metadata');
        if (metadata) {
            const flat = el('div',{class:'cw-metadata'});
            flat.append(...(metadata.querySelector('.collapsible-content')?.childNodes || []));
            metadata.replaceWith(flat);
            inner.append(flat);
        }
        box.append(summary,inner);

        main.append(identity,grid);
        if (keyRow) main.append(keyRow);
        // Anything the controller rendered that is not placed above stays visible, in its original order.
        for (const leftover of [...columns.querySelectorAll(':scope > div > *')]) {
            if (leftover.matches('#reasoning_row, #json_toggles, .kv-grid') && !leftover.querySelector('input, select, textarea, button')) { leftover.remove(); continue; }
            if (!leftover.closest('.cw-llm')) main.append(leftover);
        }
        if (inner.children.length) main.append(box);
        columns.replaceWith(main);

        const names = ['presence_penalty','frequency_penalty','repetition_penalty','top_p','top_k','min_p','top_a'];
        const tally = () => {
            const set = names.filter((name) => String(form.elements.namedItem(name)?.value ?? '') !== '').length;
            count.textContent = set ? `${set} sampling override${set === 1 ? '' : 's'} set` : 'Provider defaults';
        };
        form.addEventListener('input',tally);
        tally();
    };

    // API key: one dropdown, Global default (no badge saved) or Custom key. Custom key reveals the controller's own badge
    // select, which stays the saved control; a pinned ID is never changed here unless the user picks Global default, and
    // choosing Custom key again restores the badge chosen before.
    const badgeChoice = (form,signal) => {
        const key = form.querySelector('select#api_badge_id');
        if (!key) return;
        const label = form.querySelector('label[for="api_badge_id"]');
        const source = el('select',{id:'cw-key-source',class:'cw-key-source'});
        source.append(new Option('Global default','global'),new Option('Custom key','pinned'));
        const row = el('div',{class:'cw-key-row'});
        key.before(row);
        row.append(source,key);
        if (label) { label.htmlFor = 'cw-key-source'; label.textContent = 'API key'; }
        else source.setAttribute('aria-label','API key');
        key.setAttribute('aria-label','Key badge');
        // The badge select's blank entry means Global default; in Custom key mode it asks for a badge instead.
        const blank = [...key.options].find((entry) => entry.value === '' && !entry.disabled);
        const blankText = blank?.textContent || '';
        let lastPinned = key.value;
        let mode = key.value === '' ? 'global' : 'pinned';
        // Donor 🟢 / 🔴 on the two choices, from status booleans only (never a key value). Custom key: the badge's
        // own `configured` flag, as the controller marks its option (data-empty); a missing record is 🔴. Global
        // default: the saved record's read-only readiness `global_key_configured`, shown only while the service and
        // endpoint still match what was checked. Without a reported flag the choice has no dot.
        const [globalOption,pinnedOption] = source.options;
        const dot = (on) => on === true ? '🟢 ' : on === false ? '🔴 ' : '';
        const badgeState = (value) => {
            if (value === '') return false;
            const option = [...key.options].find((entry) => entry.value === value && !entry.disabled);
            return option ? option.dataset.empty === '0' : false;
        };
        const driverControl = form.elements.namedItem('driver');
        const urlControl = form.elements.namedItem('url');
        const where = () => [driverControl?.value ?? '',String(urlControl?.value ?? '').trim(),
            entity === 'llm-connector' ? form.elements.namedItem('model')?.value ?? '' : ''].join('\n');
        let globalKey = null;   // {at: where() when checked, configured: boolean}
        // A known keyless local service (Parakeet, local TTS servers) never shows a missing Global key: it needs none. The
        // choice stays, so a server that does ask for a key can still be given one, and a Custom key keeps its own dot.
        const keylessService = () => {
            if (entity !== 'stt-connector' && entity !== 'tts-connector') return null;
            const id = (detectors[entity] || ((value) => value))(String(driverControl?.value ?? ''),String(urlControl?.value ?? '').trim());
            return (catalogs[entity] || []).find((service) => service.id === id && service.keyless) || null;
        };
        const keylessNote = el('p',{class:'cw-key-keyless',id:'cw-key-keyless'});
        keylessNote.hidden = true;
        row.after(keylessNote);
        source.setAttribute('aria-describedby','cw-key-keyless');
        const notice = form.querySelector('#api_key_notice');
        const help = form.querySelector('#help-api_badge_id');
        const paintDots = () => {
            const free = keylessService();
            const pinnedOn = badgeState(mode === 'pinned' ? key.value : lastPinned);
            const globalOn = free ? null : globalKey && globalKey.at === where() ? globalKey.configured : null;
            globalOption.textContent = dot(globalOn) + 'Global default';
            pinnedOption.textContent = dot(pinnedOn) + 'Custom key';
            const shown = mode === 'pinned' ? pinnedOn : globalOn;
            row.dataset.keyState = free && mode === 'global' ? 'not-needed' : shown === true ? 'configured' : shown === false ? 'missing' : 'unknown';
            keylessNote.textContent = free ? `${free.name} runs locally and needs no API key. Choose Custom key only if your server asks for one.` : '';
            keylessNote.hidden = !(free && mode === 'global');
            // The family's "cloud services need a key" help and the Global notice do not apply; a help with links stays.
            notice?.toggleAttribute('data-cw-keyless-hidden',Boolean(free && mode === 'global'));
            if (help && !help.querySelector('a')) help.toggleAttribute('data-cw-keyless-hidden',Boolean(free));
            source.title = mode === 'pinned'
                ? (pinnedOn === true ? 'The chosen key badge has a key.' : pinnedOn === false ? 'The chosen key badge has no usable key.' : 'Choose a key badge.')
                : free ? `${free.name} needs no API key.` : (globalOn === true ? 'The server reports a Global key for this saved service.' : globalOn === false ? 'The server reports no Global key for this saved service.' : 'Global key status is not reported for this draft.');
        };
        const recordId = () => {
            if (form.dataset.cwCreating) return 0;
            const fromUrl = Number(new URLSearchParams(window.location.search).get('record'));
            const id = Number.isSafeInteger(fromUrl) && fromUrl > 0 ? fromUrl : Number(listBox?.querySelector('[data-id].active')?.dataset.id);
            return Number.isSafeInteger(id) && id > 0 ? id : 0;
        };
        let keyCheck = 0;
        const checkGlobalKey = async () => {
            const check = ++keyCheck;
            const id = recordId();
            const at = where();
            globalKey = null;
            paintDots();
            if (!id || !root.dataset.apiBase) return;
            try {
                const response = await fetch(`${root.dataset.apiBase}/${entity}/${id}/readiness`,{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(6000)});
                const data = response.ok ? await response.json() : null;
                const flag = data?.connector?.global_key_configured;
                // Only an answer for this draft's saved state, read while nothing changed, counts.
                if (check !== keyCheck || !form.isConnected || typeof flag !== 'boolean' || at !== where()) return;
                globalKey = {at,configured:flag};
            } catch { /* no status shown */ }
            if (check === keyCheck) paintDots();
        };
        const sync = () => {
            source.value = mode;
            key.hidden = mode === 'global';
            row.dataset.mode = mode;
            if (blank) blank.textContent = mode === 'pinned' ? 'Choose a key badge' : blankText;
            if (key.value !== '') lastPinned = key.value;
            paintDots();
        };
        const set = (value) => {
            if (key.value === value) return;
            key.value = value;
            key.dispatchEvent(new Event('input',{bubbles:true}));
            key.dispatchEvent(new Event('change',{bubbles:true}));
        };
        source.addEventListener('change',() => {
            if (source.value === 'global') { mode = 'global'; set(''); sync(); return; }
            mode = 'pinned';
            sync();
            if (lastPinned && [...key.options].some((entry) => entry.value === lastPinned && !entry.disabled)) set(lastPinned);
        });
        // A badge picked in the list, or cleared by a service change (a key never follows a changed endpoint).
        key.addEventListener('change',() => { mode = key.value === '' ? 'global' : 'pinned'; sync(); });
        // A changed service or endpoint drops the Global dot until it is saved and checked again.
        form.addEventListener('input',paintDots);
        form.addEventListener('change',paintDots);
        root.addEventListener('connector-saved',checkGlobalKey,{signal});
        sync();
        void checkGlobalKey();
    };

    // ---- Service icons on the list cards and the ITT service rows ----
    // Controllers mark each card's service badge with the record's driver and URL (never its label); the icon comes from
    // the Setup catalog, detection and art. A driver this server does not run, or no driver, gets a neutral "?" tile.
    const genericService = (driver,name) => ({id:'x-' + driver,driver,name:name || driver,mono:String(name || driver).replace(/[^A-Za-z0-9]/g,'').slice(0,2) || '?',hue:220,sat:12});
    const serviceFor = (driver,url) => {
        if (entity === 'llm-connector') {
            const id = typeof root.llmServiceFor === 'function' ? root.llmServiceFor(url,driver) : '';
            return (root.llmServices || []).find((service) => service.id === id) || null;
        }
        const id = (detectors[entity] || ((value) => value))(driver,url);
        return (catalogs[entity] || []).find((service) => service.id === id) || null;
    };
    let iconCount = 0;
    const decorate = (badge) => {
        const {driver = '',url = '',known = '1',name = ''} = badge.dataset;
        const key = [driver,url,known,name].join('\n');
        if (badge.dataset.cwIcon === key) return;
        const available = driver !== '' && known !== '0';
        const service = available ? serviceFor(driver,url) || genericService(driver,name) : null;
        const label = service ? service.name : driver ? `${name || driver} (not available on this server)` : 'No service';
        badge.dataset.cwIcon = key;
        badge.dataset.cwState = service ? 'ok' : 'unknown';
        if (service?.icon) badge.dataset.icon = service.icon.replace(/^llm-icon-|\..*$/g,''); else delete badge.dataset.icon;
        badge.classList.add('cw-list-icon');
        badge.title = label + (service?.local ? ' · local service' : '');
        // Inside a button or link (ITT service rows, service presets) the row already names the service, so the icon stays out of its name.
        if (badge.closest('button, a')) { badge.setAttribute('aria-hidden','true'); badge.removeAttribute('role'); badge.removeAttribute('aria-label'); }
        else { badge.setAttribute('role','img'); badge.setAttribute('aria-label','Service: ' + label); }
        badge.replaceChildren(art(service || {id:'unknown',name:'?',mono:'?',hue:0,sat:0},'-l' + (++iconCount)));
    };
    const listPanel = root.querySelector('.connector-list-panel');

    // ---- Sidebar: the open row stays in view, and a folding picker on narrow screens ----
    // At 900px and below (connector-workbench.css) the sidebar folds behind one button that names the open connector or
    // service, so a phone reaches the editor first. The list, New, Import and Search stay in the page and unfold in
    // place; wide screens never show the button. A newly opened connector folds the list again.
    let picker = null;
    if (listPanel) {
        const toggle = el('button',{type:'button',class:'cw-list-toggle','aria-expanded':'true'});
        const toggleLabel = el('span',{class:'cw-list-toggle-label'});
        const toggleCurrent = el('span',{class:'cw-list-toggle-current'});
        toggle.append(toggleLabel,toggleCurrent,el('span',{class:'cw-list-toggle-icon','aria-hidden':'true'},'▾'));
        listPanel.prepend(toggle);
        const setOpen = (open) => {
            toggle.setAttribute('aria-expanded',String(open));
            listPanel.toggleAttribute('data-cw-collapsed',!open);
        };
        const describe = () => {
            const presets = root.classList.contains('cp-on');
            const label = presets ? 'Services' : 'Connectors';
            // ITT also marks its service tiles active, so a saved connector card wins over a service tile.
            const active = listPanel.querySelector(':is(.conn-li, .conn-card):not([data-driver-card]).active :is(.conn-name, .title)')
                || listPanel.querySelector(':is(.conn-li, .conn-card).active :is(.conn-name, .title)');
            const name = (active?.textContent || content.querySelector('#cw-title')?.textContent || '').trim() || (presets ? 'Choose a service' : 'Choose a connector');
            if (toggleLabel.textContent !== label) toggleLabel.textContent = label;
            if (toggleCurrent.textContent !== name) toggleCurrent.textContent = name;
        };
        toggle.addEventListener('click',() => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
        setOpen(!content.querySelector('#connector-form, #itt_connector_form'));
        let revealed = null;
        const reveal = () => {
            const row = listPanel.querySelector(':is(.conn-li, .conn-card).active');
            const scroller = row?.closest('.connector-list, .cp-list');
            if (!row || row === revealed || !scroller || scroller.scrollHeight <= scroller.clientHeight) return;
            revealed = row;
            const top = row.getBoundingClientRect().top - scroller.getBoundingClientRect().top + scroller.scrollTop;
            if (top < scroller.scrollTop || top + row.offsetHeight > scroller.scrollTop + scroller.clientHeight) scroller.scrollTop = Math.max(0,top - 8);
        };
        const decorateAll = () => { for (const badge of listPanel.querySelectorAll('[data-cw-service]')) decorate(badge); describe(); reveal(); };
        new MutationObserver(decorateAll).observe(listPanel,{childList:true,subtree:true,attributes:true,attributeFilter:['data-driver','data-url','data-known','data-name','class']});
        decorateAll();
        let shownFor = null;
        picker = {
            // Called for each editor form: a different connector (or a new draft) folds the list; a rebuild of the same one does not.
            opened() {
                describe();
                const at = window.location.search;
                if (at !== shownFor) setOpen(false);
                shownFor = at;
            },
            describe,
        };
    }

    // ---- New connector dialog: Service, then Model (LLM and ITT) ----
    // Starting points only; nothing here is saved or sent anywhere. Services without a list take a typed model ID.
    // browse: the public catalog the Model step can list in full and price the picks from; link: the service's own model page.
    const picks = {
        'llm-connector': {
            openrouter:{models:[['deepseek/deepseek-v4.1-flash','DeepSeek V4.1 Flash'],['deepseek/deepseek-v4.1-flash-1214','DeepSeek V4.1 Flash 1214'],
                ['google/gemma-4-31b-it','Gemma 4 31B'],['minimax/minimax-m3','MiniMax M3'],['xiaomi/mimo-v2.6-pro','MiMo 2.6 Pro']],
                start:'deepseek/deepseek-v4.1-flash',browse:'openrouter',link:['https://openrouter.ai/models','Browse models on OpenRouter']},
            openai:{note:'Type an OpenAI model ID.',link:['https://developers.openai.com/api/docs/models','OpenAI models']},
            groq:{models:[['openai/gpt-oss-120b','GPT OSS 120B'],['qwen/qwen3.8-27b','Qwen 3.8 27B'],['llama-3.3-70b-versatile','Llama 3.3 70B']],start:'openai/gpt-oss-120b',
                link:['https://console.groq.com/docs/models','Groq models']},
            ploofy:{models:[['sage','Sage'],['novelist','Novelist'],['bard','Bard'],['swift','Swift']],
                note:'Ploofy lists these models. Which ones you can use depends on your Ploofy account.'},
            nanogpt:{models:[['deepseek/deepseek-v4.1-flash','DeepSeek V4.1 Flash'],['deepseek/deepseek-v4.1-flash-1214','DeepSeek V4.1 Flash 1214'],
                ['google/gemma-4-31b-it','Gemma 4 31B'],['minimax/minimax-m3','MiniMax M3'],['xiaomi/mimo-v2.6-pro','MiMo 2.6 Pro']],
                start:'deepseek/deepseek-v4.1-flash',browse:'nanogpt',link:['https://nano-gpt.com/models','Browse models on Nano-GPT']},
            dwemerdistro:{note:'Type the exact ID of the model loaded in DwemerDistro LLM Studio.'},
            google:{note:'Type a Gemini model ID from Google AI Studio.',link:['https://ai.google.dev/gemini-api/docs/models','Gemini models']},
            koboldcpp:{note:'Type the name of the model loaded in KoboldCpp.'},
            llamacpp:{note:'Type the name of the model loaded in llama-server.'},
            custom:{endpoint:true,note:'Type the model ID your endpoint expects. Choose the driver under Setup.'},
        },
        'itt-connector': {
            openrouter:{models:[['google/gemma-4-31b-it','Gemma 4 31B'],['qwen/qwen4-35b-a3b','Qwen4 35B A3B'],['deepseek/deepseek-v4.1-flash','DeepSeek V4.1 Flash'],
                ['xiaomi/mimo-v2.6-flash','MiMo 2.6 Flash']],start:'google/gemma-4-31b-it',browse:'openrouter',images:true,link:['https://openrouter.ai/models?input_modalities=image','Browse image models on OpenRouter']},
            openai:{note:'Type the ID of an OpenAI model that accepts images.',link:['https://developers.openai.com/api/docs/models','OpenAI models']},
            nanogpt:{models:[['google/gemma-4-31b-it','Gemma 4 31B'],['deepseek/deepseek-v4.1-flash','DeepSeek V4.1 Flash'],['xiaomi/mimo-v2.6-flash','MiMo 2.6 Flash']],
                start:'google/gemma-4-31b-it',browse:'nanogpt',images:true,link:['https://nano-gpt.com/models','Browse models on Nano-GPT']},
            local:{note:'Type the exact ID of a vision model loaded in DwemerDistro LLM Studio. It must accept image input.'},
            custom:{endpoint:true,note:'Type the ID of a model on your endpoint that accepts images.'},
        },
    }[entity];
    const esc = (value) => String(value ?? '').replace(/[&<>"']/g,(character) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[character]));
    const endpointProblem = (value) => {
        try {
            const parsed = new URL(value);
            if (!['http:','https:'].includes(parsed.protocol) || parsed.username || parsed.password || parsed.hash) throw new Error();
            return '';
        } catch { return 'Enter a full http(s) URL, without a user name or #fragment.'; }
    };
    // Public model catalogs for Browse all models, read from the browser with no key, cookie or referrer.
    // OpenRouter prices per token and Nano-GPT per million tokens; both are shown per million.
    const catalogSources = {
        openrouter:{url:'https://openrouter.ai/api/v1/models',perMillion:1000000,name:'OpenRouter'},
        nanogpt:{url:'https://nano-gpt.com/api/v1/models?detailed=true',perMillion:1,name:'Nano-GPT'},
    };
    const catalogCache = {};
    // One shared request per catalog; a failure is not kept, so the next open tries again.
    const loadCatalog = (key) => {
        if (!catalogCache[key]) catalogCache[key] = (async () => {
            const source = catalogSources[key];
            const response = await fetch(source.url,{credentials:'omit',referrerPolicy:'no-referrer',headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(15000)});
            if (!response.ok) throw new Error('HTTP ' + response.status);
            const json = await response.json();
            const money = (value) => { const amount = Number.parseFloat(value); return Number.isFinite(amount) && amount >= 0 ? amount * source.perMillion : null; };
            const text = (value) => typeof value === 'string' ? value : '';
            return (Array.isArray(json?.data) ? json.data : []).filter((model) => {
                const outputs = model?.architecture?.output_modalities;
                return !Array.isArray(outputs) || outputs.includes('text');
            }).map((model) => ({id:text(model?.id),name:text(model?.name) || text(model?.id),created:Number(model?.created) || 0,
                input:money(model?.pricing?.prompt),output:money(model?.pricing?.completion),
                context:Number(model?.top_provider?.context_length || model?.context_length) || 0,
                images:Array.isArray(model?.architecture?.input_modalities) ? model.architecture.input_modalities.includes('image') : Boolean(model?.capabilities?.vision)}))
                .filter((model) => model.id !== '' && model.id.length <= 256 && !/:batch$/.test(model.id));
        })().catch((error) => { delete catalogCache[key]; throw error; });
        return catalogCache[key];
    };
    // A catalog price per million tokens, as short as it stays readable.
    const cost = (value) => value === null ? '?' : '$' + (value < 1 ? value.toFixed(3) : value.toFixed(2));
    const priceText = (model) => model.input === null ? 'Price varies' : `${cost(model.input)} in · ${cost(model.output)} out per 1M tokens`;
    let handoff = null;
    const wizard = !picks ? null : (() => {
        const wizardServices = () => {
            const drivers = root.connectorDrivers;
            if (!Array.isArray(drivers)) return null;
            if (entity === 'llm-connector') return (root.llmServices || []).filter((service) => service.id === 'custom' || drivers.includes(service.driver));
            const known = catalogs[entity] || [];
            return [...known.filter((service) => drivers.includes(service.driver)),
                ...drivers.filter((driver) => !known.some((service) => service.driver === driver)).map((driver) => genericService(driver,driver))];
        };
        const pickOf = (id) => picks[id] || {note:'Type the model ID this service expects.'};
        const modelControl = (form) => entity === 'llm-connector' ? form.elements.namedItem('model') : form.querySelector('#meta-model');
        const fire = (control,value) => {
            if (!control || control.value === value) return;
            control.value = value;
            control.dispatchEvent(new Event('input',{bubbles:true}));
            control.dispatchEvent(new Event('change',{bubbles:true}));
        };
        // Fill the real new draft through the controller's own tiles and fields; Create stays the only save.
        const apply = (form,choice) => {
            const tile = [...form.querySelectorAll('.service-icon[data-service]')].find((entry) => entry.dataset.service === choice.service);
            const status = form.querySelector('[data-save-status]');
            if (!tile || tile.disabled) { if (status) status.textContent = 'The chosen service is not available here. Choose one under Setup.'; return false; }
            if (tile.getAttribute('aria-pressed') !== 'true') tile.click();
            const urlInput = form.elements.namedItem('url');
            if (choice.url && urlInput) fire(urlInput,choice.url);
            fire(modelControl(form),choice.model);
            const label = form.elements.namedItem('label');
            const name = tile.getAttribute('aria-label') || choice.service;
            if (entity === 'itt-connector' && label && label.value.trim() === '') fire(label,name);
            // Setup keeps an endpoint the user typed (it says so under Service), so the service may not have switched.
            const switched = tile.getAttribute('aria-pressed') === 'true';
            const definition = (wizardServices() || []).find((service) => service.id === choice.service);
            const kept = definition?.url && urlInput && urlInput.value.trim() !== definition.url ? urlInput.value.trim() : '';
            if (status) status.textContent = !switched ? `Model set to ${choice.model}. The service stayed as it was because the draft has its own endpoint; see Service under Setup. Nothing is saved yet.`
                : kept ? `Filled from New: ${name} · ${choice.model}. Your endpoint ${kept} was kept; change the URL under Setup to use ${definition.url}. Nothing is saved yet.`
                : `Filled from New: ${name} · ${choice.model}. Review Setup, then choose Create. Nothing is saved yet.`;
            (label || tile).focus();
            return true;
        };

        const open = (services,opener) => {
            const form = content.querySelector('#connector-form, #itt_connector_form');
            const inPlace = Boolean(form?.dataset.workbench && form.dataset.cwCreating);
            const current = inPlace ? form.querySelector('.service-icon[aria-pressed="true"]')?.dataset.service : '';
            const state = {service:services.some((service) => service.id === current) ? current : '',models:{},urls:{}};
            if (state.service) {
                state.models[current] = String(modelControl(form)?.value || '').trim();
                state.urls[current] = String(form.elements.namedItem('url')?.value || '').trim();
            }
            const dialog = el('dialog',{class:'cw-wizard','aria-labelledby':'cw-wiz-title'});
            dialog.innerHTML = `<form novalidate>
                <div class="cw-wiz-head chim-dialog-head"><h2 id="cw-wiz-title">New ${esc(fam.noun)} connector</h2>
                <ol class="cw-wiz-steps" aria-label="Progress"><li data-step="1"><span aria-hidden="true">1</span>Service</li><li data-step="2"><span aria-hidden="true">2</span>Model</li></ol>
                <button type="button" class="chim-dialog-close" aria-label="Close" data-wiz-close>×</button></div>
                <p class="cw-wiz-progress cw-sr-only" aria-live="polite"></p>
                <div class="cw-wiz-panel" data-panel="1"><fieldset><legend class="chim-keep-case">Which service runs this connector?</legend>
                    <div class="cw-wiz-services">${services.map((service) => `<label class="cw-wiz-service" data-service="${esc(service.id)}"${service.icon ? ` data-icon="${esc(service.icon.replace(/^llm-icon-|\..*$/g,''))}"` : ''}>
                        <input type="radio" name="cw-wiz-service" value="${esc(service.id)}"${service.id === state.service ? ' checked' : ''}><span class="cw-wiz-art"></span>
                        <span class="cw-wiz-name">${esc(service.name)}${service.local ? '<small>Local service</small>' : ''}</span></label>`).join('')}</div></fieldset></div>
                <div class="cw-wiz-panel" data-panel="2" hidden></div>
                <p class="cw-wiz-error" role="alert"></p>
                <p class="cw-wiz-guard" hidden></p>
                <div class="cw-wiz-foot chim-dialog-foot"><button type="button" class="btn-cancel" data-wiz-cancel>Cancel</button>
                <span class="cw-wiz-foot-end"><button type="button" class="btn-secondary" data-wiz-back hidden>Back</button><button type="submit" class="btn-save save-button" data-wiz-next>Next: Model</button></span></div></form>`;
            const artSlots = dialog.querySelectorAll('.cw-wiz-service .cw-wiz-art');
            services.forEach((service,index) => artSlots[index].append(art(service,'-w')));
            const wizardForm = dialog.querySelector('form');
            const panels = [...dialog.querySelectorAll('[data-panel]')];
            const errorBox = dialog.querySelector('.cw-wiz-error');
            const guard = dialog.querySelector('.cw-wiz-guard');
            const progress = dialog.querySelector('.cw-wiz-progress');
            const back = dialog.querySelector('[data-wiz-back]');
            const next = dialog.querySelector('[data-wiz-next]');
            let step = 1;
            let continuing = false;
            const busy = () => root.dataset.connectorBusy === '1';
            const dirty = root.dataset.connectorDirty === '1';
            const draftTitle = content.querySelector('#cw-title')?.textContent || 'This connector';
            const showGuard = () => {
                guard.hidden = false;
                if (busy()) { guard.dataset.kind = 'block'; guard.textContent = 'A save is still running or its outcome is unknown. Wait for it, or reload to check, before starting a new connector.'; }
                else if (inPlace && dirty) { guard.dataset.kind = 'info'; guard.textContent = 'Your new draft keeps its other changes; only the service, endpoint and model are replaced.'; }
                else if (!inPlace && dirty) { guard.dataset.kind = 'warn'; guard.textContent = `“${draftTitle}” has unsaved changes. Continuing opens a new draft and leaves them; your browser asks before discarding them.`; }
                else guard.hidden = true;
            };
            const fail = (text,control) => { errorBox.textContent = text; control?.focus(); };
            const chosen = () => services.find((service) => service.id === state.service);
            const renderModels = () => {
                const service = chosen();
                const pick = pickOf(service.id);
                const list = pick.models || [];
                const stored = state.models[service.id];
                const start = stored !== undefined && stored !== '' ? stored : pick.start || '';
                const listed = list.some(([id]) => id === start);
                panels[1].innerHTML = `<p class="cw-wiz-chosen">Service: <strong>${esc(service.name)}</strong></p>
                    ${pick.endpoint ? `<div class="cw-wiz-field"><label for="cw-wiz-url">Endpoint URL</label><input type="url" id="cw-wiz-url" autocomplete="off" spellcheck="false" placeholder="http://192.168.1.20:8080/v1/chat/completions" aria-describedby="cw-wiz-url-help" value="${esc(state.urls[service.id] || '')}"><div class="cw-wiz-help" id="cw-wiz-url-help">The full chat completions URL of your OpenAI-compatible service.</div></div>` : ''}
                    <fieldset><legend>Which model?</legend>
                    ${pick.note ? `<p class="cw-wiz-help" id="cw-wiz-model-note">${esc(pick.note)}</p>` : ''}
                    ${list.length ? `<div class="cw-wiz-models">${list.map(([id,name]) => `<label class="cw-wiz-model"><input type="radio" name="cw-wiz-model" value="${esc(id)}"${id === start ? ' checked' : ''}><span><strong>${esc(name)}</strong> <code>${esc(id)}</code>${pick.browse ? `<small data-price="${esc(id)}"></small>` : ''}</span></label>`).join('')}
                        <label class="cw-wiz-model"><input type="radio" name="cw-wiz-model" value="" data-other${start !== '' && !listed ? ' checked' : ''}><span><strong>Another model</strong><small>Type its exact ID below</small></span></label></div>` : ''}
                    <div class="cw-wiz-field"><label for="cw-wiz-model-id"${list.length ? ' class="cw-sr-only"' : ''}>${list.length ? 'Another model ID' : 'Model ID'}</label><input type="text" id="cw-wiz-model-id" maxlength="256" autocomplete="off" spellcheck="false" placeholder="${list.length ? 'Another model ID' : 'Exact model ID'}"${pick.note ? ' aria-describedby="cw-wiz-model-note"' : ''} value="${esc(listed ? '' : start)}"></div>
                    ${pick.browse ? `<details class="cw-wiz-browse"><summary>Browse all ${esc(catalogSources[pick.browse].name)} models</summary>
                        <div class="cw-wiz-browse-tools"><input type="search" data-browse-search maxlength="100" autocomplete="off" spellcheck="false" placeholder="Search by name or ID" aria-label="Search models">
                        <select data-browse-sort aria-label="Sort models"><option value="new">Newest first</option><option value="cheap">Cheapest first</option><option value="name">Name</option></select>
                        ${pick.images ? '<label class="cw-wiz-browse-check"><input type="checkbox" data-browse-images checked> Accepts images</label>' : ''}</div>
                        <p class="cw-wiz-help" data-browse-status role="status"></p><div class="cw-wiz-browse-list" data-browse-list></div></details>` : ''}
                    ${pick.link ? `<p class="cw-wiz-help cw-wiz-link"><a href="${esc(pick.link[0])}" target="_blank" rel="noopener noreferrer">${esc(pick.link[1])} ↗</a></p>` : ''}</fieldset>`;
                const typed = panels[1].querySelector('#cw-wiz-model-id');
                const other = panels[1].querySelector('[data-other]');
                const remember = () => {
                    const radio = panels[1].querySelector('[name="cw-wiz-model"]:checked');
                    state.models[service.id] = radio && radio !== other ? radio.value : typed.value.trim();
                };
                typed.addEventListener('input',() => { if (other && typed.value !== '') other.checked = true; remember(); });
                for (const radio of panels[1].querySelectorAll('[name="cw-wiz-model"]')) radio.addEventListener('change',() => {
                    remember();
                    if (radio === other) typed.focus();
                });
                panels[1].querySelector('#cw-wiz-url')?.addEventListener('input',(event) => { state.urls[service.id] = event.target.value.trim(); });
                if (pick.browse) loadCatalog(pick.browse).then((catalog) => {
                    for (const slot of panels[1].querySelectorAll('[data-price]')) {
                        const model = catalog.find((entry) => entry.id === slot.dataset.price);
                        if (model) slot.textContent = priceText(model);
                    }
                }).catch(() => {});
                const browse = panels[1].querySelector('.cw-wiz-browse');
                if (browse) {
                    const search = browse.querySelector('[data-browse-search]');
                    const sort = browse.querySelector('[data-browse-sort]');
                    const images = browse.querySelector('[data-browse-images]');
                    const status = browse.querySelector('[data-browse-status]');
                    const rows = browse.querySelector('[data-browse-list]');
                    const LIMIT = 150;
                    let models = null;
                    // Lists the models that match the search, newest, cheapest or by name; a choice fills the model.
                    const draw = () => {
                        if (!models) return;
                        const words = search.value.toLowerCase().split(/\s+/).filter(Boolean);
                        const found = models.filter((model) => (!images?.checked || model.images)
                            && words.every((word) => model.id.toLowerCase().includes(word) || model.name.toLowerCase().includes(word)));
                        const price = (model) => model.input === null ? Infinity : model.input + model.output * 3;
                        let order = (a,b) => b.created - a.created || a.name.localeCompare(b.name);
                        if (sort.value === 'cheap') order = (a,b) => price(a) - price(b) || a.name.localeCompare(b.name);
                        if (sort.value === 'name') order = (a,b) => a.name.localeCompare(b.name);
                        found.sort(order);
                        const picked = panels[1].querySelector('[name="cw-wiz-model"]:checked');
                        const chosenId = picked && picked !== other ? picked.value : typed.value.trim();
                        rows.innerHTML = found.slice(0,LIMIT).map((model) => `<button type="button" class="cw-wiz-browse-row" data-id="${esc(model.id)}" aria-pressed="${model.id === chosenId}">
                            <span><strong>${esc(model.name)}</strong> <code>${esc(model.id)}</code></span>
                            <small>${priceText(model)}${model.context ? ` · ${Math.round(model.context / 1000).toLocaleString('en-US')}K context` : ''}${model.images ? ' · images' : ''}</small></button>`).join('');
                        status.textContent = found.length === 0 ? 'No models match.'
                            : found.length > LIMIT ? `Showing ${LIMIT} of ${found.length} models. Search to narrow the list.` : `${found.length} models.`;
                    };
                    browse.addEventListener('toggle',() => {
                        if (!browse.open || models) return;
                        status.textContent = 'Loading models…';
                        loadCatalog(pick.browse).then((list) => { models = list; if (browse.isConnected) draw(); })
                            .catch(() => { if (browse.isConnected) status.textContent = `Could not load the ${catalogSources[pick.browse].name} list. Check your connection, or type a model ID above.`; });
                        search.focus();
                    });
                    search.addEventListener('input',draw);
                    // Enter in the search box filters; it never submits the dialog.
                    search.addEventListener('keydown',(event) => { if (event.key === 'Enter') event.preventDefault(); });
                    sort.addEventListener('change',draw);
                    images?.addEventListener('change',draw);
                    rows.addEventListener('click',(event) => {
                        const row = event.target.closest('.cw-wiz-browse-row');
                        if (!row) return;
                        const listedRadio = [...panels[1].querySelectorAll('[name="cw-wiz-model"]')].find((radio) => radio !== other && radio.value === row.dataset.id);
                        if (listedRadio) { listedRadio.checked = true; typed.value = ''; }
                        else { typed.value = row.dataset.id; if (other) other.checked = true; }
                        remember();
                        errorBox.textContent = '';
                        for (const entry of rows.querySelectorAll('.cw-wiz-browse-row')) entry.setAttribute('aria-pressed',String(entry === row));
                    });
                }
            };
            const show = (number) => {
                step = number;
                errorBox.textContent = '';
                panels.forEach((panel,index) => { panel.hidden = index !== number - 1; });
                for (const item of dialog.querySelectorAll('[data-step]')) {
                    if (Number(item.dataset.step) === number) item.setAttribute('aria-current','step'); else item.removeAttribute('aria-current');
                    item.classList.toggle('done',Number(item.dataset.step) < number);
                }
                progress.textContent = number === 1 ? 'Step 1 of 2: Service' : `Step 2 of 2: Model for ${chosen().name}`;
                back.hidden = number === 1;
                next.textContent = number === 1 ? 'Next: Model' : 'Continue to Setup';
                if (number === 2) renderModels();
                showGuard();
                next.disabled = number === 2 && busy();
                const focusTarget = number === 1 ? dialog.querySelector('[name="cw-wiz-service"]:checked') || dialog.querySelector('[name="cw-wiz-service"]')
                    : panels[1].querySelector('#cw-wiz-url:placeholder-shown') || panels[1].querySelector('[name="cw-wiz-model"]:checked') || panels[1].querySelector('[name="cw-wiz-model"]') || panels[1].querySelector('#cw-wiz-model-id');
                focusTarget?.focus();
            };
            for (const radio of dialog.querySelectorAll('[name="cw-wiz-service"]')) radio.addEventListener('change',() => { state.service = radio.value; });
            // A correction clears the last refusal.
            wizardForm.addEventListener('input',() => { errorBox.textContent = ''; });
            wizardForm.addEventListener('change',() => { errorBox.textContent = ''; });
            // A double click on a service tile goes straight to its models.
            dialog.querySelector('.cw-wiz-services').addEventListener('dblclick',(event) => { if (event.target.closest('.cw-wiz-service') && chosen()) show(2); });
            back.addEventListener('click',() => show(1));
            dialog.querySelector('[data-wiz-cancel]').addEventListener('click',() => dialog.close());
            dialog.querySelector('[data-wiz-close]').addEventListener('click',() => dialog.close());
            dialog.addEventListener('close',() => { dialog.remove(); if (!continuing && opener?.isConnected) opener.focus(); },{once:true});
            wizardForm.addEventListener('submit',(event) => {
                event.preventDefault();
                if (step === 1) {
                    if (!chosen()) { fail('Choose a service to continue.',dialog.querySelector('[name="cw-wiz-service"]')); return; }
                    show(2);
                    return;
                }
                const service = chosen();
                const pick = pickOf(service.id);
                const typed = panels[1].querySelector('#cw-wiz-model-id');
                const radio = panels[1].querySelector('[name="cw-wiz-model"]:checked');
                const other = panels[1].querySelector('[data-other]');
                const model = (radio && radio !== other ? radio.value : typed.value).trim();
                let endpoint = '';
                if (pick.endpoint) {
                    const field = panels[1].querySelector('#cw-wiz-url');
                    endpoint = field.value.trim();
                    if (endpoint === '') { fail('Enter the endpoint URL of your service.',field); return; }
                    const problem = endpointProblem(endpoint);
                    if (problem) { fail(problem,field); return; }
                }
                if (model === '') {
                    fail(pick.models ? 'Choose a model, or type another model ID.' : 'Type the model ID.',radio === other || !pick.models ? typed : panels[1].querySelector('[name="cw-wiz-model"]'));
                    return;
                }
                if (busy()) { showGuard(); next.disabled = true; fail('Nothing was changed. ' + guard.textContent); return; }
                const choice = {service:service.id,model,url:endpoint};
                continuing = true;
                if (inPlace && content.querySelector('#connector-form, #itt_connector_form') === form) {
                    dialog.close();
                    if (!apply(form,choice)) opener?.focus();
                    return;
                }
                dialog.close();
                const link = new URL(opener.href,window.location.href);
                // A URL fragment carries the draft locally without including a custom endpoint in the HTTP request.
                const draft = new URLSearchParams({cw_service:choice.service,cw_model:choice.model});
                if (choice.url) draft.set('cw_url',choice.url);
                link.hash = draft.toString();
                // If the browser's leave prompt keeps this page, focus returns to New.
                window.addEventListener('focus',() => { if (opener?.isConnected && !document.querySelector('dialog[open]')) opener.focus(); },{once:true});
                opener.focus();
                window.location.assign(link.href);
            });
            root.append(dialog);
            dialog.showModal();
            show(1);
        };

        // A plain New link (a new tab, a modified click, or a page whose services are still loading) keeps working as before.
        const newLink = root.querySelector('a[data-new]');
        newLink?.setAttribute('aria-haspopup','dialog');
        newLink?.addEventListener('click',(event) => {
            if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            const services = wizardServices();
            if (!services?.length || typeof HTMLDialogElement !== 'function' || root.querySelector('dialog.cw-wizard')) return;
            event.preventDefault();
            open(services,newLink);
        });

        // Choices handed over in the New link (cw_service, cw_model, cw_url) fill the new draft once it is built.
        const params = new URLSearchParams(window.location.hash.slice(1));
        if (new URLSearchParams(window.location.search).get('new') === '1' && params.get('cw_service')) {
            const id = String(params.get('cw_service'));
            const model = String(params.get('cw_model') || '').trim();
            const url = String(params.get('cw_url') || '').trim();
            const endpoint = Boolean(pickOf(id).endpoint);
            if (/^[a-z0-9-]{1,40}$/i.test(id) && model !== '' && model.length <= 256 && (endpoint ? url !== '' && !endpointProblem(url) : url === '')) handoff = {service:id,model,url};
        }
        return {apply};
    })();

    const scan = () => {
        const form = content.querySelector('#connector-form, #itt_connector_form');
        if (form === seen) return;
        disconnect();
        seen = form;
        if (form) { build(form); picker?.opened(); }
    };
    let scheduled = false;
    // Family controllers bind their forms synchronously or in a microtask; arrange the form after they are done.
    new MutationObserver(() => {
        if (scheduled) return;
        scheduled = true;
        setTimeout(() => { scheduled = false; scan(); },0);
    }).observe(content,{childList:true,subtree:true});
    setTimeout(scan,0);
})();
