/**
 * STT connector page additions (HerikaServer ui/stt_connectors.php and ui/tests/stt-test.php), loaded only on
 * /ui/configuration?tab=sttcfg after connectors.js. connectors.js owns the list, the saved record, its fields and Save;
 * this file only works on the form it renders:
 *   - provider settings per service: donor titles and help, the Deepgram model list, chim-only limits as hints, and
 *     fields Local Whisper refuses hidden unless they hold a value (then they are flagged);
 *   - donor service switch: an endpoint left at the previous service's default follows the new service, and a chosen
 *     key is cleared when the endpoint changes (a key is never guessed from a label);
 *   - named setups for every donor service this server runs (new connectors only);
 *   - the donor test, inline on the workbench Test tab, for the saved record only, through POST /api/v1/speech/test;
 * Each changed control dispatches input and change, so connectors.js tracks the draft and saves only changed fields.
 */
(() => {
    'use strict';
    const root = document.querySelector('.connectors-page[data-entity="stt-connector"]');
    const content = root?.querySelector('#connector-content');
    if (!root || !content) return;

    const DEEPGRAM_URL = 'https://api.deepgram.com/v1/listen';
    const IDENTIFIER = /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/;
    // Expected words of the bundled, locally synthesized test recording.
    const EXPECTED = "The road across the valley is clear. Meet me by the stone bridge before sunset.";
    const TEST_TIMEOUT_MS = 45000;
    const defaults = {
        openai: 'https://api.openai.com/v1/audio/transcriptions',
        localwhisper: 'http://127.0.0.1:9876/api/v0/transcribe',
        deepgram: DEEPGRAM_URL,
        inworld: 'https://api.inworld.ai/stt/v1/transcribe',
    };
    const PARAKEET_URL = 'http://127.0.0.1:8022/v1/audio/transcriptions';
    const knownEndpoints = new Set([...Object.values(defaults), PARAKEET_URL]);
    const vocabularyHelp = 'Optional JSON list of names to spell correctly, e.g. ["Dragonborn", "Whiterun"]. The listener\'s name is added when a recording names one.';
    // Donor conf_schema.json STT.<PROVIDER>: _title, field order and descriptions, mapped to chim's metadata keys.
    const providers = {
        openai: {title: "OpenAI's Whisper", order: ['language', 'model', 'vocabulary'],
            help: {language: 'Language to detect for STT. Optional code such as en; blank lets Whisper detect it.', model: 'Required. The Whisper model, such as whisper-1.'},
            note: 'Speech is transcribed in the language spoken; translation to English is not supported.'},
        parakeet: {title: 'parakeet-api-server', order: ['model', 'language', 'vocabulary'], quiet: ['language', 'vocabulary'],
            help: {model: 'Parakeet uses whatever model it has loaded; this name is only a label.',
                language: 'Parakeet detects the language itself and ignores this.', vocabulary: 'Parakeet ignores this.'},
            note: 'Uses the OpenAI-compatible driver with the DwemerDistro Parakeet endpoint. No API key is needed.'},
        localwhisper: {title: 'Local Whisper', order: [], refused: ['model', 'language', 'vocabulary'],
            note: 'The recording is sent as audio_file. Model, language, translation and text transformations are set in the Local Whisper service\'s own configuration.'},
        deepgram: {title: "Deepgram's Whisper Speech-to-Text", order: ['language', 'model', 'vocabulary'],
            models: ['nova-3', 'nova-2', 'whisper-medium', 'enhanced', 'nova', 'base'],
            help: {language: 'Language. Optional plain code such as en; blank lets Deepgram detect it.',
                model: 'Model to use. Default is nova-3; only nova-3 models receive the vocabulary as key terms.'}},
        inworld: {title: 'Inworld STT', order: ['model', 'language', 'vocabulary'],
            help: {model: 'Required. Model identifier in provider/model format, e.g. inworld/inworld-stt-1.',
                language: 'Language code in BCP-47 format, e.g. en-US. Leave blank for auto-detect.'}},
    };
    const names = {openai: 'Whisper', localwhisper: 'Local Whisper', inworld: 'Inworld', deepgram: 'Deepgram'};
    // Named setups in the donor's service order and groups; each is offered only when its driver runs here.
    const setups = [
        {id: 'deepgram', group: 'Recommended', name: 'Deepgram', values: {label: 'Deepgram', driver: 'deepgram', url: DEEPGRAM_URL}, metadata: {model: 'nova-3'},
            note: 'Filled the Deepgram endpoint with the nova-3 model. Choose the badge that holds your Deepgram key; a language is optional.'},
        {id: 'parakeet', group: 'Recommended', name: 'Parakeet', values: {label: 'Parakeet', driver: 'openai', url: PARAKEET_URL}, metadata: {model: 'parakeet-tdt-0.6b-v3'},
            note: 'Filled the local parakeet-api-server endpoint. No API key is needed; Parakeet detects the language itself.'},
        {id: 'whisper', group: 'Other Services', name: 'OpenAI Whisper', values: {label: 'OpenAI Whisper', driver: 'openai', url: defaults.openai}, metadata: {model: 'whisper-1'},
            note: 'Filled the OpenAI transcription endpoint with whisper-1. Choose the badge that holds your OpenAI key; a language is optional.'},
        {id: 'localwhisper', group: 'Other Services', name: 'Local Whisper', values: {label: 'Local Whisper', driver: 'localwhisper', url: defaults.localwhisper}, metadata: {},
            note: 'Filled the local Whisper service endpoint. No key is sent; the model and language are set in that service.'},
        {id: 'inworld', group: 'Other Services', name: 'Inworld', values: {label: 'Inworld', driver: 'inworld', url: defaults.inworld}, metadata: {model: 'inworld/inworld-stt-1'},
            note: 'Filled the Inworld endpoint with inworld/inworld-stt-1. Choose the badge that holds your Inworld Basic credential; a language such as en-US is optional.'},
    ];

    const apiRoot = String(root.dataset.apiBase || '').replace(/\/edit\/?$/, '');
    let form = null;
    let snapshot = new Map();
    let applied = {grid: null, profile: null};
    let previousDriver = '';
    let fillingSetup = false;
    let setupFilled = {label: null, metadata: {}};

    const el = (tag, attributes = {}, text = '') => {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(attributes)) node.setAttribute(name, value);
        if (text) node.textContent = text;
        return node;
    };
    const control = (name) => form?.elements.namedItem(name);
    const recordId = () => {
        const id = Number(new URLSearchParams(window.location.search).get('record'));
        return Number.isSafeInteger(id) && id > 0 && form?.querySelector('button[type=submit]')?.textContent.trim() === 'Save' ? id : null;
    };
    const setValue = (field, next) => {
        if (!field || field.value === next) return false;
        field.value = next;
        field.dispatchEvent(new Event('input', {bubbles: true}));
        field.dispatchEvent(new Event('change', {bubbles: true}));
        return true;
    };
    const readMetadata = () => {
        const field = control('metadata');
        if (!field) return null;
        try {
            const value = field.value === '' ? {} : JSON.parse(field.value);
            return value && typeof value === 'object' && !Array.isArray(value) ? value : null;
        } catch { return null; }
    };
    const writeMetadata = (next) => {
        const field = control('metadata');
        if (!field) return;
        field.value = JSON.stringify(next, null, 2);
        field.dispatchEvent(new Event('input', {bubbles: true}));
        // connectors.js rebuilds the provider fields on change.
        field.dispatchEvent(new Event('change', {bubbles: true}));
    };
    // Parakeet runs through the OpenAI-compatible driver; its local endpoint names it.
    const profileOf = (driver, url) => driver === 'openai' && /:8022\/|parakeet/i.test(url || '') ? 'parakeet' : driver;
    const takeSnapshot = () => { snapshot = new Map([...form.elements].filter((field) => field.name).map((field) => [field.name, field.value])); };
    const unsaved = () => [...form.elements].some((field) => field.name && snapshot.has(field.name) && snapshot.get(field.name) !== field.value);

    // ---- Provider settings ----
    const checkUrl = (driver, value) => {
        if (!value) return 'Enter the full http:// or https:// endpoint URL.';
        let parsed;
        try { parsed = new URL(value); } catch { return 'Enter the full http:// or https:// endpoint URL.'; }
        if (!['http:', 'https:'].includes(parsed.protocol) || !parsed.hostname || parsed.username || parsed.password) return 'Enter the full http:// or https:// endpoint URL, without credentials.';
        if (driver === 'deepgram' && value.trim() !== DEEPGRAM_URL) return `Deepgram needs exactly ${DEEPGRAM_URL}; speech input refuses any other URL so the key is never sent elsewhere.`;
        return '';
    };
    const checkField = (driver, profile, name, raw) => {
        const value = raw.trim();
        if (providers[driver]?.refused?.includes(name)) return value && value !== '[]' ? 'Local Whisper refuses this setting. Clear it, or speech input answers 503 for this connector.' : '';
        if (name === 'model') {
            if (!value && (driver === 'openai' || driver === 'inworld')) return 'Required: speech input refuses this connector without a model.';
            if (value && driver === 'deepgram' && !IDENTIFIER.test(value)) return 'Use a plain model code: letters, digits, dot, underscore or hyphen, at most 64 characters.';
        }
        if (name === 'language' && value && driver === 'deepgram' && !IDENTIFIER.test(value)) return 'Use a plain language code such as en.';
        if (name === 'vocabulary' && value) {
            let list;
            try { list = JSON.parse(value); } catch { return ''; }
            if (list !== null && (!Array.isArray(list) || list.some((term) => typeof term !== 'string'))) return 'Must be a JSON list of names, such as ["Whiterun"].';
            if (Array.isArray(list) && list.length > 64) return 'At most 64 entries are accepted.';
        }
        if (profile === 'parakeet' && value && (name === 'language' || name === 'vocabulary')) return 'Parakeet ignores this value.';
        return '';
    };
    const hint = (container, key, message, describes) => {
        let node = container.querySelector(`[data-stt-check="${key}"]`);
        if (!message) {
            if (node) { node.remove(); describes?.setAttribute('aria-describedby', (describes.getAttribute('aria-describedby') || '').replace(`stt-check-${key}`, '').trim()); }
            return;
        }
        if (!node) {
            node = el('div', {class: 'field-help stt-check', id: `stt-check-${key}`, 'data-stt-check': key, 'data-stt-added': ''});
            container.append(node);
            if (describes) describes.setAttribute('aria-describedby', `${describes.getAttribute('aria-describedby') || ''} stt-check-${key}`.trim());
        }
        if (node.textContent !== message) node.textContent = message;
    };
    const updateChecks = () => {
        if (!form) return;
        const driver = control('driver')?.value || '';
        const url = control('url');
        const profile = profileOf(driver, url?.value);
        const urlBlock = form.querySelector('#url_block');
        if (urlBlock && url) hint(urlBlock, 'url', providers[driver] ? checkUrl(driver, url.value.trim()) : '', url);
        const key = control('api_badge_id');
        const keyBlock = form.querySelector('#api_badge_block');
        if (keyBlock && key) {
            const needsKey = driver === 'deepgram' || driver === 'inworld';
            hint(keyBlock, 'key', needsKey && key.value === '' ? `${names[driver]} needs an API badge that holds its key; speech input refuses this connector without one.` : '', key);
        }
        const grid = form.querySelector('[data-provider-options]');
        if (!grid) return;
        for (const name of ['model', 'language', 'vocabulary']) {
            const input = grid.querySelector(`#meta-${name}`);
            if (!input) continue;
            const visible = input.hidden ? grid.querySelector(`[data-stt-for="${name}"]`) || input : input;
            hint(input.closest('.field-block'), name, providers[driver] ? checkField(driver, profile, name, input.value) : '', visible);
        }
    };
    const applyProvider = () => {
        const driver = control('driver')?.value || '';
        const profile = profileOf(driver, control('url')?.value);
        const definition = providers[profile] || providers[driver];
        const title = form.querySelector('[data-provider-title]');
        const heading = (definition ? definition.title : driver ? (names[driver] || driver) : 'STT') + ' Settings';
        if (title && title.textContent !== heading) title.textContent = heading;
        const grid = form.querySelector('[data-provider-options]');
        if (!grid || (applied.grid === grid && applied.profile === profile)) { updateChecks(); return; }
        // Undo the previous service's changes, then lay out this one.
        for (const added of grid.parentElement.querySelectorAll('[data-stt-added]')) added.remove();
        for (const hidden of grid.querySelectorAll('[data-stt-hidden]')) { hidden.hidden = false; hidden.removeAttribute('data-stt-hidden'); }
        for (const label of grid.querySelectorAll('label[data-stt-label]')) { label.htmlFor = label.dataset.sttLabel; label.removeAttribute('data-stt-label'); }
        applied = {grid, profile};
        if (!definition) { updateChecks(); return; }
        const blocks = new Map([...grid.querySelectorAll(':scope > .field-block')].map((block) => [block.querySelector('input, textarea, select')?.id?.replace(/^meta-/, ''), block]));
        const order = [...definition.order, ...(definition.refused || [])];
        for (const name of order) if (blocks.has(name)) grid.append(blocks.get(name));
        for (const [name, block] of blocks) if (!order.includes(name)) grid.append(block);
        for (const [name, block] of blocks) {
            const input = block.querySelector('input, textarea, select');
            if (!input) continue;
            const quiet = (definition.refused || definition.quiet || []).includes(name) && input.value.trim() === '';
            if (quiet) { block.hidden = true; block.setAttribute('data-stt-hidden', ''); continue; }
            const text = definition.help?.[name] || (name === 'vocabulary' ? vocabularyHelp : '');
            if (text && !block.querySelector('.field-help:not([data-stt-added])')) {
                const note = el('div', {class: 'field-help', id: `stt-help-${name}`, 'data-stt-added': ''}, text);
                block.append(note);
                input.setAttribute('aria-describedby', `${input.getAttribute('aria-describedby') || ''} stt-help-${name}`.trim());
            }
            if (name === 'model' && definition.models) {
                // Donor MODEL select. A saved model outside the list stays selected and is named as saved.
                const select = el('select', {id: 'stt-model-select', 'data-stt-for': 'model', 'data-stt-added': '', 'aria-describedby': `stt-help-model`});
                select.add(new Option(`Default (${definition.models[0]})`, ''));
                const stored = input.value.trim();
                if (stored && !definition.models.includes(stored)) select.add(new Option(`${stored} (saved value)`, input.value));
                for (const model of definition.models) select.add(new Option(model, model));
                select.value = stored && definition.models.includes(stored) ? stored : input.value;
                select.addEventListener('change', () => setValue(input, select.value));
                input.hidden = true;
                input.setAttribute('data-stt-hidden', '');
                input.after(select);
                const label = block.querySelector('label');
                if (label) { label.dataset.sttLabel = label.htmlFor; label.htmlFor = select.id; }
            }
        }
        if (definition.note) grid.after(el('p', {class: 'field-help stt-provider-note', 'data-stt-added': ''}, definition.note));
        updateChecks();
    };

    // ---- Donor service switch: endpoint defaults follow the service; a key never follows a changed endpoint ----
    const onDriverChange = () => {
        const driver = control('driver')?.value || '';
        if (fillingSetup) { previousDriver = driver; return; }
        const url = control('url');
        const key = control('api_badge_id');
        const next = defaults[driver] || '';
        // Like the donor, only an empty endpoint or one still at a service default follows; a typed endpoint is kept.
        if (url && next && driver !== previousDriver && (url.value.trim() === '' || knownEndpoints.has(url.value.trim()))) {
            const changed = setValue(url, next);
            if (changed && key && key.value !== '') {
                setValue(key, '');
                const status = form.querySelector('[data-save-status]');
                if (status) status.textContent = `The endpoint changed to the ${names[driver] || driver} default, so the API badge was cleared. Choose the key for this service.`;
            }
        }
        previousDriver = driver;
    };

    // ---- Named setups (new connectors) ----
    const bindSetups = () => {
        const select = form.querySelector('[data-preset]');
        const note = form.querySelector('[data-preset-note]');
        if (!select || !note) return;
        const running = new Set([...(control('driver')?.options || [])].map((option) => option.value).filter(Boolean));
        const offered = setups.filter((setup) => running.has(setup.values.driver));
        const custom = select.options[0];
        select.replaceChildren(custom);
        for (const group of ['Recommended', 'Other Services']) {
            const entries = offered.filter((setup) => setup.group === group);
            if (!entries.length) continue;
            const optgroup = el('optgroup', {label: group});
            for (const setup of entries) optgroup.append(new Option(setup.name, setup.id));
            select.append(optgroup);
        }
        // Capture on the form so connectors.js's single-setup handler on the select does not also run.
        form.addEventListener('change', (event) => {
            if (event.target !== select) return;
            event.stopImmediatePropagation();
            const setup = offered.find((entry) => entry.id === select.value);
            if (!setup) { note.textContent = 'Custom setup: the fields are kept as they are.'; return; }
            const url = control('url');
            const key = control('api_badge_id');
            let message = setup.note;
            if (url && url.value !== setup.values.url && key && key.value !== '' && setValue(key, '')) message += ' The API badge was cleared because the endpoint changed.';
            fillingSetup = true;
            try {
                for (const [name, next] of Object.entries(setup.values)) {
                    const field = control(name);
                    if (!field) continue;
                    if (name === 'label' && field.value !== '' && field.value !== setupFilled.label) continue;
                    setValue(field, next);
                }
            } finally { fillingSetup = false; }
            setupFilled.label = setup.values.label;
            const metadata = readMetadata();
            if (!metadata) message += ' Metadata JSON is invalid, so its provider values were not filled.';
            else {
                // Replace only values an earlier setup filled; a value typed by hand is kept.
                for (const [name, filled] of Object.entries(setupFilled.metadata)) {
                    if (JSON.stringify(metadata[name]) === JSON.stringify(filled) && !Object.hasOwn(setup.metadata, name)) delete metadata[name];
                }
                const kept = [];
                for (const [name, next] of Object.entries(setup.metadata)) {
                    if (!Object.hasOwn(metadata, name) || JSON.stringify(metadata[name]) === JSON.stringify(setupFilled.metadata[name])) metadata[name] = next;
                    else kept.push(name);
                }
                setupFilled.metadata = {...setup.metadata};
                writeMetadata(metadata);
                if (kept.length) message += ` Your ${kept.join(' and ')} was kept.`;
            }
            note.textContent = message + ' Nothing is saved until you choose Create.';
        }, true);
    };

    // ---- Test (donor stt-test.php) ----
    const similarity = (expected, actual) => {
        // Donor: levenshtein on lower-cased text over the longer length, as a percentage.
        const a = expected.toLowerCase();
        const b = actual.toLowerCase();
        const longest = Math.max(a.length, b.length);
        if (!longest) return 0;
        let row = Array.from({length: b.length + 1}, (_, index) => index);
        for (let i = 1; i <= a.length; i++) {
            const next = [i];
            for (let j = 1; j <= b.length; j++) next[j] = Math.min(row[j] + 1, next[j - 1] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
            row = next;
        }
        return (1 - row[b.length] / longest) * 100;
    };
    // Inline test (workbench Test tab) for the saved record, with the same Request / Result layout and status words as
    // the LLM, TTS and ITT tests. Nothing is sent until Run test (or Save and test after a successful save), and nothing
    // is retried automatically. Results stay while switching tabs; a save clears them, and leaving the page aborts the
    // request. API details (connector-workbench.js) show the JSON sent to chim and its parsed JSON answer.
    const mountTest = (host, id) => {
        // The saved state may change through "Save and test", so these are read when the test runs.
        const saved = (name) => snapshot.get(name) ?? control(name)?.value ?? '';
        const testForm = form;
        host.classList.add('cw-inline-test');
        host.innerHTML = '<div class="cw-run"><section class="cw-run-card" aria-labelledby="stt-run-title"><h3 class="cw-run-title" id="stt-run-title">Request</h3>'
            + '<dl class="cw-run-facts"><dt>Connector</dt><dd data-fact-connector></dd><dt>Service</dt><dd data-fact-service></dd></dl>'
            + '<p class="cw-run-label">Test recording</p><p class="cw-run-note" data-expected></p>'
            + '<div class="btn-row cw-run-actions" data-actions></div><p class="cw-run-status" data-save-note role="status"></p></section>'
            + '<section class="cw-run-card cw-run-result" aria-labelledby="stt-result-title"><h3 class="cw-run-title" id="stt-result-title">Result</h3>'
            + '<div data-test-result aria-live="polite"></div></section></div>';
        host.querySelector('[data-expected]').append('Expected: "', el('em', {}, EXPECTED), '"');
        host.querySelector('[data-expected]').after(el('audio', {controls: '', preload: 'none', 'aria-label': 'Test recording', src: root.dataset.uiBase + '/assets/stt-test.wav'}));
        const result = host.querySelector('[data-test-result]');
        let details = null;
        const apiDetails = () => (details ||= window.ChimApiDetails?.mount(host.querySelector('.cw-run-result')) || null);
        const actions = host.querySelector('[data-actions]');
        const saveNote = host.querySelector('[data-save-note]');
        const runTest = el('button', {type: 'button', class: 'btn-secondary'}, 'Run test');
        // The donor saved before testing; here the choice is explicit.
        const saveAndTest = el('button', {type: 'button', class: 'btn-save save-button'}, 'Save and test');
        const savedOnly = el('button', {type: 'button', class: 'btn-primary'}, 'Test saved settings');
        actions.append(runTest, saveAndTest, savedOnly);
        let request = null;
        let saving = false;
        let generation = 0;
        const describe = () => {
            const driver = saved('driver');
            host.querySelector('[data-fact-connector]').textContent = saved('label') || `Connector #${id}`;
            host.querySelector('[data-fact-service]').textContent = names[driver] || driver || 'Not set';
        };
        const idle = (text) => { result.replaceChildren(el('p', {class: 'cw-run-empty'}, text)); };
        // One status chip, one message and optional detail nodes, all as plain text.
        const show = (state, heading, message, ...details) => {
            const chip = el('p', {class: 'cw-run-outcome', 'data-outcome': state}, heading);
            result.replaceChildren(chip, el('p', {class: 'cw-run-message'}, message), ...details.filter(Boolean));
        };
        const sync = () => {
            if (!testForm.isConnected) return;
            const dirty = unsaved();
            const blocked = Boolean(request) || saving || root.dataset.connectorBusy === '1';
            runTest.hidden = dirty;
            saveAndTest.hidden = savedOnly.hidden = !dirty;
            runTest.disabled = savedOnly.disabled = blocked;
            saveAndTest.disabled = blocked || Boolean(testForm.querySelector('button[type=submit]')?.disabled);
        };
        const run = async () => {
            if (request) return;
            const mine = ++generation;
            saveNote.textContent = '';
            describe();
            show('busy', 'Testing…', 'Obtaining transcription from the STT service…');
            details?.clear();
            const endpoint = apiRoot + '/speech/test';
            const sent = {connector_id: id};
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort('timeout'), TEST_TIMEOUT_MS);
            request = controller;
            sync();
            let response = null;
            let data = null;
            let answer = null;
            try {
                response = await fetch(endpoint, {method: 'POST', cache: 'no-store', signal: controller.signal,
                    headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': 'stt-test'},
                    body: JSON.stringify(sent)});
                answer = window.ChimApiDetails
                    ? await window.ChimApiDetails.readJson(response)
                    : {status: response.status, body: await response.json().catch(() => undefined)};
                data = answer.body ?? null;
            } catch {
                if (mine !== generation) return;
                apiDetails()?.show({method: 'POST', url: endpoint, body: sent, response: null, failure: controller.signal.reason === 'timeout'
                    ? `No response within ${TEST_TIMEOUT_MS / 1000} seconds, so the browser stopped waiting.` : undefined});
                show('fail', controller.signal.reason === 'timeout' ? 'Timed out' : 'No result', controller.signal.reason === 'timeout'
                    ? `No answer within ${TEST_TIMEOUT_MS / 1000} seconds. The provider may still have been called; nothing was retried.`
                    : 'No answer came back from the server. The provider may still have been called; nothing was retried.');
                return;
            } finally {
                clearTimeout(timer);
                if (request === controller) request = null;
                sync();
            }
            if (mine !== generation) return;
            apiDetails()?.show({method: 'POST', url: endpoint, body: sent, response: answer});
            const text = typeof data?.text === 'string' ? data.text : null;
            const said = typeof data?.error === 'string' && data.error ? data.error.slice(0, 300) : '';
            const code = typeof data?.code === 'string' ? data.code : '';
            if (response.ok && text !== null && text.trim() !== '') {
                // An explicit test that returned a transcript; the service list may show it for this page session.
                root.dispatchEvent(new CustomEvent('connector-tested', {detail: {id}}));
                show('pass', 'Passed', 'Transcription successful.',
                    el('p', {class: 'cw-run-label'}, 'Output'), el('div', {class: 'cw-run-response'}, text),
                    el('p', {class: 'cw-run-timing'}, `Similarity: ${similarity(EXPECTED, text).toFixed(2)}%`),
                    el('p', {class: 'cw-run-note'}, 'If speech input still fails in game, check that your microphone is the default recording device.'));
            } else if (response.ok && text !== null) {
                show('fail', 'Failed', 'The provider answered with an empty transcript: it heard nothing in the test recording.');
            } else if (response.ok) {
                show('fail', 'No result', 'The server answered, but not with a transcript. Nothing was retried.');
            } else if (!code && [404, 405].includes(response.status)) {
                // No STT test route on this server (its answers always carry a code).
                show('warn', 'Not available', 'This server has no STT connector test. Nothing was sent to the provider.');
            } else if (response.status === 429 || code === 'busy') {
                // Speech input (or another test) holds cache/stt.lock; nothing was sent.
                show('warn', 'Busy', `${said || 'Speech input is busy.'} Nothing was sent to the provider; run the test again when it finishes.`);
            } else if (code === 'provider_failed') {
                show('fail', 'Failed', said || 'The speech provider failed.');
            } else if (code === 'not_configured' || code === 'fixture_unavailable') {
                show('warn', 'Not ready', `${said || 'That STT connector cannot be used.'}${code === 'not_configured' ? ' The saved configuration check names what is missing.' : ''}`);
            } else if (response.status >= 400 && response.status < 500) {
                show('fail', 'Refused', `${said || (response.status === 401 ? 'Sign in to the web server, then reload this page.' : `The server refused the test (HTTP ${response.status}).`)} Nothing was sent to the provider.`);
            } else {
                show('fail', 'Failed', said || `The server could not run the test (HTTP ${response.status}).`);
            }
        };
        runTest.addEventListener('click', () => { void run(); });
        savedOnly.addEventListener('click', () => { void run(); });
        // Save first; the test runs only when that save reported success.
        saveAndTest.addEventListener('click', () => {
            const submit = testForm.querySelector('button[type=submit]');
            const feedback = testForm.querySelector('[data-save-status]');
            if (!submit || submit.disabled) { saveNote.textContent = `Not saved: ${feedback?.textContent || 'the connector cannot be saved now.'} Nothing was tested.`; return; }
            saving = true;
            sync();
            const settled = () => {
                saving = false;
                if (!testForm.isConnected) return;
                if (feedback?.textContent === 'Saved.') { sync(); void run(); return; }
                sync();
                saveNote.textContent = `Not saved: ${feedback?.textContent || 'unknown result'} Nothing was tested.`;
            };
            root.addEventListener('connector-unlocked', settled, {once: true});
            testForm.requestSubmit(submit);
            // A refused draft (invalid values) never starts a save, so no unlock follows.
            if (feedback?.textContent !== 'Saving…') { root.removeEventListener('connector-unlocked', settled); settled(); }
        });
        // A save makes any result stale: a request still waiting is abandoned and the result cleared.
        root.addEventListener('connector-saved', () => {
            if (!testForm.isConnected) return;
            generation++;
            request?.abort('replaced');
            request = null;
            saveNote.textContent = '';
            details?.clear();
            idle('Saved. Earlier results were cleared.');
            sync();
        });
        window.addEventListener('pagehide', (event) => {
            if (event.persisted) return;
            request?.abort('closed');
            for (const audio of host.querySelectorAll('audio')) audio.pause();
        });
        testForm.addEventListener('input', sync);
        testForm.addEventListener('change', sync);
        root.addEventListener('connector-unlocked', () => { sync(); describe(); });
        describe();
        idle('No test has run yet.');
        sync();
    };

    // ---- Binding ----
    const bindForm = () => {
        form.dataset.sttBound = '1';
        takeSnapshot();
        previousDriver = control('driver')?.value || '';
        const id = recordId();
        // The saved-record test; the workbench shows it on the Test tab.
        if (id) {
            const host = el('section', {'data-stt-test': '', 'data-cw-test-host': '', 'aria-label': 'Test the saved connector'});
            form.append(host);
            mountTest(host, id);
        }
        control('driver')?.addEventListener('change', onDriverChange);
        form.addEventListener('input', updateChecks);
        form.addEventListener('change', updateChecks);
        bindSetups();
    };
    // A completed save becomes the new saved state the test uses.
    root.addEventListener('connector-unlocked', () => {
        if (form?.isConnected && form.querySelector('[data-save-status]')?.textContent === 'Saved.') takeSnapshot();
    });
    let scheduled = false;
    const observer = new MutationObserver(() => {
        if (scheduled) return;
        scheduled = true;
        queueMicrotask(() => { scheduled = false; apply(); });
    });
    const observe = () => observer.observe(content, {childList: true, subtree: true, characterData: true});
    const apply = () => {
        observer.disconnect();
        try {
            const current = content.querySelector('#connector-form');
            if (current !== form) { form = current; applied = {grid: null, profile: null}; setupFilled = {label: null, metadata: {}}; if (form) bindForm(); }
            if (form) applyProvider();
        } finally { observe(); }
    };
    apply();
})();
