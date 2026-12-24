/**
 * Provider tabs and Fallback Voices of Voice Management (tts-studio-providers.twig), after HerikaServer
 * origin/aiagent ui/xtts_clone.php.
 *
 * Tabs: Voice Samples (tts-studio.js), PocketTTS, Chatterbox, XTTS, Higgs TTS 3, OmniVoice, Cartesia, Inworld,
 * and Fallback Voices switch in place (?tab=… in the address, Back and Forward work); Pronunciations is its own page.
 *
 * Traffic: opening the page or a tab reads only this server (the sample list and the saved connectors, and the
 * fallback matrix when that tab opens). Nothing reaches a provider until Check Status, Load Libraries, Refresh,
 * a voice button, Batch or Clear is pressed. Removal, forgetting, rebuilding a cloud voice and clearing the
 * voice-ID cache ask first. The chosen connector is the only thing a request names; the server uses its stored
 * address and key, and this page never shows or sends either.
 *
 * Every provider call goes through `api` below, the one place that names the Studio admin routes and their
 * bodies.
 */
(() => {
    'use strict';

    const panel = document.querySelector('#tts-provider');
    const fallbackPanel = document.querySelector('#tts-fallbacks');
    const samplesPanel = document.querySelector('#tts-studio');
    const tabStrip = document.querySelector('[data-studio-tabs]');
    if (!panel || !fallbackPanel || !tabStrip) return;

    const apiRoot = String(panel.dataset.apiRoot || '').replace(/\/+$/, '');
    const MARKER = 'tts-studio';
    const LIST_LIMIT = 500;
    // StudioCatalog::TEST_TEXT, the donor's test sentence; the server speaks it, the page only shows it.
    const TEST_TEXT = 'CHIM has been described as the secret syllable of royalty, and can be considered a form of Apotheosis';
    // The donor waits 2 seconds between cloud clones to stay under the provider's rate limit.
    const CLOUD_BATCH_GAP_MS = 2000;
    const RESULT_LIMIT = 6;
    const STORAGE_KEY = (() => {
        let path = apiRoot;
        try { path = new URL(apiRoot || '.', window.location.href).pathname; } catch { /* used as written */ }
        return `chim.tts-studio.providers:${path}`;
    })();

    // ----- Catalog (mirrors managers/TtsStudio/StudioCatalog.php; the server's inventory replaces it) -------------

    const OPS = (list) => Object.fromEntries(['list_speakers', 'sync', 'resync', 'unsync', 'delete', 'clear_cache', 'libraries', 'test'].map((op) => [op, list.includes(op)]));
    const LOCAL = OPS(['list_speakers', 'sync', 'resync', 'delete', 'test']);
    const CATALOG = {
        pockettts: { label: 'PocketTTS', driver: 'pockettts', family: 'local', modes: { standard: LOCAL, audio_cpp: OPS(['list_speakers', 'test']) } },
        chatterbox: { label: 'Chatterbox', driver: 'chatterbox', family: 'local', modes: { standard: LOCAL } },
        xtts: { label: 'XTTS', driver: 'xtts-fastapi', family: 'local', modes: { standard: LOCAL } },
        higgs: { label: 'Higgs TTS 3', driver: 'higgs', family: 'reference', modes: { reference: OPS(['list_speakers', 'test']) }, pending: true },
        omnivoice: { label: 'OmniVoice', driver: 'omnivoice', family: 'local', modes: { standard: { ...LOCAL, libraries: true } } },
        cartesia: { label: 'Cartesia', driver: 'cartesia', family: 'cloud', modes: { account: OPS(['list_speakers', 'sync', 'resync', 'unsync', 'delete', 'clear_cache', 'test']) } },
        inworld: { label: 'Inworld', driver: 'inworld', family: 'cloud', modes: { account: OPS(['list_speakers', 'sync', 'resync', 'unsync', 'delete', 'clear_cache', 'test']) } },
    };
    const PROVIDER_KEYS = Object.keys(CATALOG);
    const PANEL_OF = (tab) => (tab === 'samples' ? 'samples' : tab === 'fallbacks' ? 'fallbacks' : PROVIDER_KEYS.includes(tab) ? 'provider' : null);
    const MODE_LABEL = { standard: 'standard API', audio_cpp: 'audio.cpp', account: 'account', reference: 'reference audio' };
    const OP_LABEL = {
        list_speakers: 'List server voices', sync: 'Sync a local sample', resync: 'Resync (upload again)', unsync: 'Unlink a voice',
        delete: 'Remove provider copy', clear_cache: 'Unlink all voices', libraries: 'Language libraries', test: 'Test a voice',
    };

    const CLOUD_OP_LABEL = { sync: 'Clone or link a local sample', resync: 'Rebuild from the local sample', delete: 'Delete a clone this server made' };

    // Built-in race voices (StudioFallbackOverrides::RACES), used for "Fill Built-in Voices" when the server sends none.
    const BUILTIN_FALLBACKS = {
        NordRace: ['Nord', 'malenord', 'femalenord'], ImperialRace: ['Imperial', 'maleeventoned', 'femaleeventoned'],
        BretonRace: ['Breton', 'maleeventoned', 'femaleeventoned'], RedguardRace: ['Redguard', 'maleeventonedaccented', 'femaleeventoned'],
        HighElfRace: ['High Elf', 'maleelfhaughty', 'femaleelfhaughty'], WoodElfRace: ['Wood Elf', 'maleyoungeager', 'femaleyoungeager'],
        DarkElfRace: ['Dark Elf', 'maledarkelf', 'femaledarkelf'], OrcRace: ['Orc', 'maleorc', 'femaleorc'],
        ArgonianRace: ['Argonian', 'maleargonian', 'femaleargonian'], KhajiitRace: ['Khajiit', 'malekhajiit', 'femalekhajiit'],
        ElderRace: ['Elder', 'maleoldkindly', 'femaleoldkindly'], NordRaceChild: ['Nord Child', 'malechild', 'femalechild'],
        ImperialRaceChild: ['Imperial Child', 'malechild', 'femalechild'], BretonRaceChild: ['Breton Child', 'malechild', 'femalechild'],
        RedguardRaceChild: ['Redguard Child', 'malechild', 'femalechild'],
    };

    // ----- Requests --------------------------------------------------------------------------------------------

    // Routes are named as api/index.php sees them (tts/studio/...); data-api-root already ends in /api/v1/tts.
    const request = (method, route, body, { signal, accept = 'application/json' } = {}) => fetch(`${apiRoot}/${route.replace(/^tts\//, '')}`, {
        method,
        headers: { Accept: accept, ...(body === undefined ? {} : { 'Content-Type': 'application/json', 'X-Chim-Request': MARKER }) },
        body: body === undefined ? undefined : JSON.stringify(body),
        cache: 'no-store',
        credentials: 'same-origin',
        signal,
    });

    const failure = async (response) => {
        const body = await response.json().catch(() => null);
        const code = body && typeof body.code === 'string' ? body.code : '';
        let message = body && typeof body.error === 'string' && body.error.trim() !== '' ? body.error.trim() : `The server answered HTTP ${response.status}.`;
        // A route the server does not have yet (TtsStudio "not_found"/"method_not_allowed") is told apart from a provider failure.
        if (response.status === 404 && (code === 'not_found' || code === '')) message = 'This Studio action is not available on this server yet.';
        if (response.status === 405) message = 'This Studio action is not available on this server yet.';
        return Object.assign(new Error(message), { status: response.status, code: code || (response.status === 404 ? 'not_found' : '') });
    };
    const json = async (promise) => {
        const response = await promise;
        if (!response.ok) throw await failure(response);
        const body = await response.json().catch(() => null);
        if (!body || typeof body !== 'object') throw new Error('The server sent an answer the studio cannot read.');
        return body;
    };
    const missingRoute = (error) => error && (error.code === 'not_found' || error.status === 405);

    // The one place that names the Studio admin routes and their bodies (TtsStudio::maxBodyBytes()). StudioAdmin
    // reads bodies with an exact key set, so every key is always sent; `language` is null except for OmniVoice.
    const api = {
        overview: (signal) => json(request('GET', 'tts/studio', undefined, { signal })),
        inventory: (signal) => json(request('GET', 'tts/studio/providers', undefined, { signal })),
        status: (connectorId) => json(request('POST', 'tts/studio/provider/status', { connector_id: connectorId })),
        speakers: (connectorId, language) => json(request('POST', 'tts/studio/speakers', { connector_id: connectorId, language })),
        libraries: (connectorId, language) => json(request('POST', 'tts/studio/libraries', { connector_id: connectorId, language })),
        voice: (connectorId, voiceId, operation, language) => json(request('POST', 'tts/studio/voice', { connector_id: connectorId, voice_id: voiceId, operation, language })),
        clearCache: (connectorId) => json(request('POST', 'tts/studio/cache', { connector_id: connectorId })),
        test: async (connectorId, voiceId, language, signal) => {
            const response = await request('POST', 'tts/studio/provider-test', { connector_id: connectorId, voice_id: voiceId, language }, { signal, accept: 'audio/wav' });
            if (!response.ok) throw await failure(response);
            const type = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
            if (!['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'].includes(type)) throw new Error('The server did not send WAV audio.');
            const blob = await response.blob();
            if (blob.size === 0) throw new Error('The server sent empty audio.');
            return { blob, prepared: response.headers.get('X-Chim-Studio-Prepared') || 'none' };
        },
        fallbacks: () => json(request('GET', 'tts/studio/fallbacks')),
        saveFallbacks: (matrix) => json(request('POST', 'tts/studio/fallbacks', { fallbacks: matrix })),
    };

    // ----- Shared state ----------------------------------------------------------------------------------------

    const remembered = (() => {
        try { const value = JSON.parse(window.sessionStorage.getItem(STORAGE_KEY) || 'null'); return value && typeof value === 'object' ? value : {}; } catch { return {}; }
    })();
    const remember = () => {
        try {
            const connectors = {};
            const libraries = {};
            PROVIDER_KEYS.forEach((key) => {
                if (providers[key].connectorId) connectors[key] = providers[key].connectorId;
                if (providers[key].library) libraries[key] = providers[key].library;
            });
            window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify({ connectors, libraries }));
        } catch { /* storage may be off */ }
    };

    const fresh = (key) => ({
        key,
        connectorId: typeof remembered.connectors?.[key] === 'string' ? remembered.connectors[key] : '',
        library: typeof remembered.libraries?.[key] === 'string' ? remembered.libraries[key] : '',
        libraries: null,
        librariesBusy: false,
        status: null,
        statusBusy: false,
        report: null,
        reportBusy: false,
        reportError: '',
        busyVoice: null,
        batch: { running: false, stop: false, done: 0, total: 0, started: 0, log: [], status: '' },
        results: [],
        token: 0,
    });
    const providers = Object.fromEntries(PROVIDER_KEYS.map((key) => [key, fresh(key)]));
    const shared = { loaded: false, loading: null, samples: [], connectors: [], inventory: null, loadError: '' };
    let activeTab = new URLSearchParams(window.location.search).get('tab') || (document.querySelector('a.tab-btn.active')?.dataset.studioTab ?? 'samples');
    if (!PANEL_OF(activeTab)) activeTab = 'samples';

    const p = {};
    panel.querySelectorAll('[data-p]').forEach((element) => { p[element.dataset.p.replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = element; });
    const f = {};
    fallbackPanel.querySelectorAll('[data-f]').forEach((element) => { f[element.dataset.f.replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = element; });

    const make = (tag, props = {}, ...children) => {
        const element = document.createElement(tag);
        Object.entries(props).forEach(([name, value]) => {
            if (value === undefined || value === null || value === false) return;
            if (name === 'class') element.className = value;
            else if (name === 'text') element.textContent = value;
            else if (name === 'dataset') Object.assign(element.dataset, value);
            else if (name.startsWith('on')) element.addEventListener(name.slice(2), value);
            else if (value === true) element.setAttribute(name, '');
            else element.setAttribute(name, String(value));
        });
        children.flat().forEach((child) => { if (child !== null && child !== undefined && child !== false) element.append(child); });
        return element;
    };
    const showError = (element, message) => { element.textContent = message || ''; element.hidden = !message; };
    const byName = (a, b) => a.localeCompare(b, undefined, { sensitivity: 'base', numeric: true });
    const sleep = (ms) => new Promise((resolve) => { window.setTimeout(resolve, ms); });

    const current = () => (PROVIDER_KEYS.includes(activeTab) ? providers[activeTab] : null);
    const info = (key) => {
        const base = CATALOG[key];
        const served = Array.isArray(shared.inventory?.providers) ? shared.inventory.providers.find((row) => row && row.id === key) : null;
        return {
            ...base,
            served: Boolean(served),
            // A server inventory without this provider means the Studio backend does not handle it yet.
            pending: shared.inventory ? !served : Boolean(base.pending),
            modes: served && served.operations && typeof served.operations === 'object' ? served.operations : base.modes,
        };
    };
    const connectorsFor = (key) => shared.connectors.filter((connector) => connector.provider === key || connector.driver === CATALOG[key].driver);
    const chosenConnector = (state) => connectorsFor(state.key).find((connector) => connector.id === state.connectorId) || null;
    // The mode decides what a provider supports: the status or voice list tells it; before that only a single-mode
    // provider is known. PocketTTS waits for Check Status or Refresh (a saved hint is used meanwhile).
    const modeOf = (state) => {
        const modes = Object.keys(info(state.key).modes);
        const told = state.report?.mode || state.status?.mode || chosenConnector(state)?.hintedMode || '';
        if (modes.includes(told)) return told;
        return modes.length === 1 ? modes[0] : null;
    };
    const supports = (state, op) => {
        const mode = modeOf(state);
        return mode ? Boolean(info(state.key).modes[mode]?.[op]) : false;
    };
    const languageOf = (state) => (state.key === 'omnivoice' ? (state.library || null) : null);

    const normalizeConnector = (row) => {
        if (!row || (typeof row.id !== 'number' && typeof row.id !== 'string')) return null;
        return {
            id: String(row.id),
            raw: typeof row.id === 'number' ? row.id : Number(row.id),
            label: String(row.label ?? '').trim(),
            driver: String(row.driver ?? '').trim().toLowerCase(),
            provider: typeof row.provider === 'string' ? row.provider : null,
            endpointPresent: typeof row.endpoint_present === 'boolean' ? row.endpoint_present : null,
            credentialPresent: typeof row.credential_present === 'boolean' ? row.credential_present : null,
            workspacePresent: typeof row.workspace_present === 'boolean' ? row.workspace_present : null,
            hintedMode: typeof row.hinted_mode === 'string' ? row.hinted_mode : '',
        };
    };
    // The #id is shown only when another connector of the same driver has the same label.
    const connectorText = (connector, choices = shared.connectors.filter((item) => item.driver === connector.driver)) => choices.filter((item) => item.label === connector.label).length > 1
        ? `${connector.label || 'Unnamed'}${connector.driver ? ` (${connector.driver})` : ''}`
        : connector.label || 'Unnamed';

    // ----- Loading this server's lists (no provider traffic) ---------------------------------------------------

    const loadShared = () => {
        if (shared.loading) return shared.loading;
        shared.loading = (async () => {
            try {
                const overview = await api.overview();
                shared.samples = (Array.isArray(overview.samples) ? overview.samples : [])
                    .map((sample) => (sample && typeof sample.voice_id === 'string' && sample.voice_id !== '' ? sample.voice_id : null))
                    .filter(Boolean).sort(byName);
                let rows = Array.isArray(overview.connectors) ? overview.connectors : [];
                // StudioAdmin::inventory(): the provider list and connector flags; an older server has only the overview.
                try {
                    const inventory = await api.inventory();
                    shared.inventory = inventory;
                    if (Array.isArray(inventory.connectors)) rows = inventory.connectors;
                } catch (error) {
                    if (!missingRoute(error)) throw error;
                    shared.inventory = null;
                }
                shared.connectors = rows.map(normalizeConnector).filter(Boolean);
                shared.loadError = '';
                shared.loaded = true;
            } catch (error) {
                shared.loadError = error instanceof TypeError ? 'The server could not be reached. Reload the page to try again.' : error.message;
            } finally {
                shared.loading = null;
            }
            PROVIDER_KEYS.forEach((key) => {
                const state = providers[key];
                const choices = connectorsFor(key);
                if (!choices.some((connector) => connector.id === state.connectorId)) state.connectorId = choices[0]?.id ?? '';
            });
            renderBadges();
            render();
        })();
        return shared.loading;
    };

    // ----- Tab badges ------------------------------------------------------------------------------------------

    const badgeFor = (key) => {
        const state = providers[key];
        if (!shared.loaded) return ['Not checked', 'unconfigured', 'Status is checked only when you press Check Status.'];
        if (info(key).pending) return ['Pending', 'unconfigured', `${CATALOG[key].label} Studio actions are not on this server yet.`];
        if (connectorsFor(key).length === 0) return ['No Connector', 'unconfigured', `No saved TTS connector uses the ${CATALOG[key].label} driver.`];
        if (state.statusBusy) return ['Checking', 'unconfigured', 'Checking status…'];
        const status = state.status;
        if (!status) return ['Not checked', 'unconfigured', 'Status is checked only when you press Check Status.'];
        if (status.error) return ['Unknown', 'unconfigured', status.error];
        if (status.reachable === true) return ['Connected', 'connected', status.message];
        if (status.reachable === null && status.configured) return ['Configured', 'configured', status.message];
        return [status.configured === false ? 'Not Configured' : 'Not Connected', 'disconnected', status.message];
    };
    const renderBadges = () => {
        tabStrip.querySelectorAll('[data-provider-status]').forEach((chip) => {
            const key = chip.dataset.providerStatus;
            if (!providers[key]) return;
            const [label, kind, title] = badgeFor(key);
            const batch = providers[key].batch;
            chip.textContent = batch.running ? `Batch ${batch.done}/${batch.total}` : label;
            chip.className = `tab-status ${batch.running ? 'configured' : kind}`;
            chip.closest('a').title = `${CATALOG[key].label}: ${title || label}`;
        });
    };

    // ----- Tabs ------------------------------------------------------------------------------------------------

    const showTab = (tab, { push = false, focus = false } = {}) => {
        const target = PANEL_OF(tab);
        if (!target) return;
        activeTab = tab;
        tabStrip.querySelectorAll('a.tab-btn').forEach((link) => {
            const on = link.dataset.studioTab === tab;
            link.classList.toggle('active', on);
            if (on) link.setAttribute('aria-current', 'page'); else link.removeAttribute('aria-current');
        });
        [[samplesPanel, 'samples'], [panel, 'provider'], [fallbackPanel, 'fallbacks']].forEach(([element, name]) => {
            if (!element) return;
            element.hidden = name !== target;
            element.classList.toggle('active', name === target);
        });
        if (push) {
            const url = new URL(window.location.href);
            if (tab === 'samples') url.searchParams.delete('tab'); else url.searchParams.set('tab', tab);
            if (tab !== 'samples') url.hash = '';
            try { window.history.pushState({ studioTab: tab }, '', url); } catch { /* the address only loses the tab */ }
        }
        if (target === 'provider') {
            hideConfirm();
            p.filter.value = '';
            // The local sample list may have changed in Voice Samples; this reads only this server.
            loadShared();
            render();
            if (focus) p.title.focus();
        } else if (target === 'fallbacks') {
            loadShared().then(() => renderFallbackSuggestions());
            if (!fallback.loaded && !fallback.loading) loadFallbacks();
            if (focus) fallbackPanel.querySelector('.tts-section-title').focus();
        }
    };

    tabStrip.addEventListener('click', (event) => {
        const link = event.target.closest('a.tab-btn[data-studio-tab]');
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const tab = link.dataset.studioTab;
        if (!PANEL_OF(tab) || (tab === 'samples' && !samplesPanel)) return;
        event.preventDefault();
        if (tab !== activeTab) showTab(tab, { push: true });
    });
    window.addEventListener('popstate', () => {
        const tab = new URLSearchParams(window.location.search).get('tab') || 'samples';
        showTab(PANEL_OF(tab) ? tab : 'samples');
    });

    // ----- Provider panel --------------------------------------------------------------------------------------

    const TEXT = {
        local: (label) => ({
            intro: `Voices are uploaded to ${label} from Voice Samples. After changing a local sample, resync it.`,
            cache: `Each local sample, and whether the ${label} server has a copy. Server-only voices are listed too.`,
            batch: `Upload the local samples the ${label} server does not have yet, one at a time.`,
            test: `Speaks the test sentence with the chosen connector. If the server has no copy of the voice, the test uploads the local sample first. Saved pronunciations are not applied.`,
            cost: 'A test, sync or removal is a request to your own TTS server; nothing is sent to a paid service.',
        }),
        audio_cpp: {
            intro: 'This PocketTTS server is an audio.cpp service: it speaks a local sample by reference with each request, so there is nothing to upload, resync or delete on it.',
            cache: 'The local samples this connector can speak by reference.',
            batch: 'audio.cpp PocketTTS has no provider copy to fill in.',
        },
        higgs: {
            intro: 'Higgs TTS 3 reads the local sample with each request, so nothing is uploaded, resynced or deleted. Named voices on the Higgs host appear after Refresh.',
            cache: 'Local samples (spoken by reference) and the named voices of the Higgs host.',
            batch: 'Higgs TTS 3 has no provider copy to fill in.',
            test: 'Speaks the test sentence with the chosen Higgs connector and the voice\'s local sample, or the host\'s named voice. Saved pronunciations are not applied.',
            cost: 'A test is a request to your Higgs TTS 3 service.',
        },
        cloud: (label) => ({
            intro: `Sync clones a local sample on ${label}, or links an account voice with the same name. Delete removes only voices CHIM created. The local sample always stays.`,
            cache: `Each local sample, and whether ${label} has a voice for it. Voices in the ${label} account without a local sample are listed too.`,
            batch: `Clone the local samples that have no ${label} voice yet, one at a time with a 2 second pause.`,
            test: `Speaks the test sentence with the voice's cached ${label} ID. A voice without one is cloned or linked first. Saved pronunciations are not applied.`,
            cost: `Every clone, rebuild and test is a ${label} API request on your account and may be billed.`,
        }),
    };
    const textFor = (state) => {
        const base = CATALOG[state.key];
        if (state.key === 'higgs') return TEXT.higgs;
        if (base.family === 'cloud') return TEXT.cloud(base.label);
        const local = TEXT.local(base.label);
        return modeOf(state) === 'audio_cpp' ? { ...local, ...TEXT.audio_cpp, test: 'Speaks the test sentence with the chosen connector and the local sample. Saved pronunciations are not applied.' } : local;
    };

    // Joins the local samples and the provider's voices into one list of rows.
    const rowsFor = (state) => {
        const local = new Set(state.report ? state.report.local : shared.samples);
        const remote = state.report ? new Set(state.report.remote) : null;
        const names = new Set([...local, ...(remote ?? [])]);
        return [...names].sort(byName).map((voice) => ({
            voice,
            local: local.has(voice),
            remote: remote ? remote.has(voice) : null,
            binding: state.report?.bindings?.[voice] ?? null,
        }));
    };
    const missingFor = (state) => (state.report && state.report.remoteSupported ? rowsFor(state).filter((row) => row.local && row.remote === false).map((row) => row.voice) : []);

    const normalizeReport = (body) => {
        const ids = (list) => (Array.isArray(list) ? list.map((item) => (typeof item === 'string' ? item : item && typeof item.voice_id === 'string' ? item.voice_id : null)).filter((id) => id) : []);
        const bindings = {};
        if (body.bindings && typeof body.bindings === 'object') {
            Object.entries(body.bindings).forEach(([voice, binding]) => {
                if (binding && typeof binding === 'object') bindings[voice] = { id: typeof binding.provider_voice_id === 'string' ? binding.provider_voice_id : '', managed: binding.managed === true };
            });
        }
        return {
            mode: typeof body.mode === 'string' ? body.mode : '',
            language: typeof body.language === 'string' ? body.language : null,
            source: typeof body.speaker_source === 'string' ? body.speaker_source : 'provider',
            remoteSupported: body.remote_supported !== false,
            local: ids(body.local_samples),
            remote: ids(body.remote_speakers),
            truncated: body.truncated === true,
            bindings,
            bindingsKnown: body.bindings !== null && typeof body.bindings === 'object',
            at: new Date(),
        };
    };

    const renderConnector = (state) => {
        const choices = connectorsFor(state.key);
        const label = CATALOG[state.key].label;
        p.connector.replaceChildren(...(choices.length === 0
            ? [make('option', { value: '', text: shared.loaded ? `No saved ${label} connector` : 'Loading…' })]
            : choices.map((connector) => make('option', { value: connector.id, text: connectorText(connector, choices), selected: connector.id === state.connectorId }))));
        p.connector.disabled = choices.length < 2 || state.batch.running;
        p.connectorHelp.replaceChildren();
        if (shared.loaded && choices.length === 0) {
            p.connectorHelp.append(`No ${label} connector yet. `,
                make('a', { href: panel.dataset.connectorsUrl, text: 'Add one in Connectors' }), '.');
        } else if (choices.length > 0) {
            const connector = chosenConnector(state);
            const flags = [];
            if (connector?.endpointPresent === false && CATALOG[state.key].family !== 'cloud') flags.push('no service address stored');
            if (connector?.credentialPresent === false && CATALOG[state.key].family === 'cloud') flags.push('no API key chosen (Global default may still apply)');
            if (connector?.workspacePresent === false && state.key === 'inworld') flags.push('no workspace stored');
            p.connectorHelp.textContent = flags.length ? `Saved connector: ${flags.join(', ')}.` : '';
        }
    };

    const renderStatus = (state) => {
        const [label, kind, title] = badgeFor(state.key);
        p.statusChip.textContent = label;
        p.statusChip.className = `tab-status ${kind}`;
        const mode = modeOf(state);
        const parts = [];
        if (state.status && !state.status.error && state.status.message) parts.push(state.status.message);
        if (state.status?.error) parts.push(state.status.error);
        if (state.key === 'pockettts') if (mode) parts.push(`Protocol: ${MODE_LABEL[mode]}${state.status || state.report ? '' : ' (from the saved connector; Check Status confirms it)'}.`);
        if (CATALOG[state.key].family === 'cloud' && state.status && !state.status.error) parts.push(`${CATALOG[state.key].label} is not contacted by Check Status; only the saved connector is read.`);
        p.statusText.textContent = parts.join(' ');
        p.statusCheck.disabled = !chosenConnector(state) || state.statusBusy || info(state.key).pending;
        p.statusCheck.textContent = state.statusBusy ? 'Checking…' : 'Check Status';
    };

    const renderLibrary = (state) => {
        const show = state.key === 'omnivoice';
        p.libraryField.hidden = !show;
        if (!show) return;
        const libraries = state.libraries || [];
        const options = libraries.map((library) => make('option', { value: library.id, text: `${library.name} (${library.id})${library.active ? ' · active on the service' : ''}`, selected: library.id === state.library }));
        if (state.library && !libraries.some((library) => library.id === state.library)) options.unshift(make('option', { value: state.library, text: `${state.library} (chosen earlier)`, selected: true }));
        options.unshift(make('option', { value: '', text: 'Saved language', selected: !state.library }));
        p.library.replaceChildren(...options);
        p.library.disabled = state.librariesBusy || state.batch.running || !chosenConnector(state);
        p.librariesLoad.disabled = state.librariesBusy || !chosenConnector(state) || info(state.key).pending;
        p.librariesLoad.textContent = state.librariesBusy ? 'Loading…' : 'Load Libraries';
        p.libraryHelp.textContent = state.libraries === null
            ? 'Uploads, sync, removal and tests use this library. Load Libraries asks the OmniVoice service which ones it has.'
            : libraries.length === 0 ? 'The service listed no language libraries.' : 'Uploads, sync, removal and tests use this library. Choosing one does not switch the service\'s active library.';
    };

    const renderOps = (state) => {
        const mode = modeOf(state);
        const pending = info(state.key).pending;
        const ops = mode ? info(state.key).modes[mode] : null;
        // With no saved connector nothing on the tab can run, so no action shows as available.
        const noConnector = !chosenConnector(state);
        const opState = (on) => {
            if (pending) return ['is-pending', '…', ': pending on the server'];
            if (noConnector) return ['is-unknown', '○', ': needs a connector'];
            if (on === null) return ['is-unknown', '○', ': known after Check Status'];
            if (on) return ['is-on', '✓', ': supported'];
            return ['is-off', '—', ': not supported'];
        };
        // List only the actions some mode of this provider can run, so Higgs never offers Sync or Resync.
        const offered = Object.values(info(state.key).modes).filter((list) => list && typeof list === 'object');
        p.ops.replaceChildren(...Object.keys(OP_LABEL).filter((op) => offered.some((list) => Boolean(list[op]))).map((op) => {
            const [cls, glyph, spoken] = opState(ops ? Boolean(ops[op]) : null);
            return make('li', { class: `tts-prov-op ${cls}` },
                make('span', { 'aria-hidden': 'true', text: glyph }), ` ${CATALOG[state.key].family === 'cloud' && CLOUD_OP_LABEL[op] ? CLOUD_OP_LABEL[op] : OP_LABEL[op]}`,
                make('span', { class: 'tts-visually-hidden', text: spoken }));
        }));
        // The ○ mark gets a visible key; otherwise its meaning is only in the screen-reader text.
        if (!pending && (noConnector || !ops)) {
            const why = noConnector ? 'needs a saved connector' : 'known after Check Status';
            p.ops.append(make('li', { class: 'tts-prov-op tts-prov-op-key', text: `○ ${why}` }));
        }
        if (pending) {
            p.ops.append(make('li', { class: 'tts-prov-op is-pending tts-prov-op-note', text: `The ${CATALOG[state.key].label} Studio routes are not on this server yet; the voices below are the local samples only.` }));
        }
    };

    const tileButton = (cls, glyph, label, onclick, disabled = false) => make('button', { type: 'button', class: cls, title: label, 'aria-label': label, disabled, onclick }, glyph);

    const renderVoices = (state) => {
        const label = CATALOG[state.key].label;
        const rows = rowsFor(state);
        const needle = p.filter.value.trim().toLocaleLowerCase();
        const matches = needle ? rows.filter((row) => row.voice.toLocaleLowerCase().includes(needle)) : rows;
        const shown = matches.slice(0, LIST_LIMIT);
        const connector = chosenConnector(state);
        const usable = Boolean(connector) && !info(state.key).pending;
        const busy = state.busyVoice !== null || state.batch.running;
        const remoteKnown = Boolean(state.report);
        const byReference = state.key === 'higgs' || modeOf(state) === 'audio_cpp';
        const cloud = CATALOG[state.key].family === 'cloud';
        p.voices.setAttribute('aria-busy', state.reportBusy ? 'true' : 'false');
        p.voices.replaceChildren(...shown.map((row) => {
            const item = make('li', { class: 'voice-status-item tts-prov-tile', dataset: { voiceId: row.voice } });
            const name = make('span', { class: 'voice-name', text: row.voice });
            let mark;
            if (byReference) {
                mark = row.local ? ['✓', 'cloned', 'Local sample, spoken by reference'] : ['✓', 'cloned', `Named voice on the ${label} host`];
            } else if (!remoteKnown) {
                mark = ['?', 'unknown', `Not known whether ${label} has a copy: press Refresh`];
            } else if (!state.report.remoteSupported) {
                mark = ['?', 'unknown', `${label} does not list its voices`];
            } else {
                mark = row.remote ? ['✓', 'cloned', `${label} has a copy`] : ['✗', 'not-cloned', `${label} has no copy`];
            }
            const icon = make('span', { class: `status-icon ${mark[1]}`, role: 'img', 'aria-label': mark[2], title: mark[2], text: mark[0] });
            const where = row.local && row.remote ? 'local + server' : row.local ? 'local' : 'server';
            const tagTitle = row.local ? (row.remote ? `Local sample on this server and a ${label} copy` : 'Local sample on this server') : `Only on ${label}; no local sample`;
            const tag = make('span', { class: `voice-id tts-prov-where is-${row.local ? (row.remote ? 'both' : 'local') : 'server'}`, title: tagTitle, text: row.binding?.id ? `${row.binding.id.slice(0, 15)}${row.binding.id.length > 15 ? '…' : ''}` : where });
            if (row.binding?.id) tag.title = `${tagTitle}. ${label} voice ID ${row.binding.id}${row.binding.managed ? ' (created by this server)' : ' (linked; not created by this server)'}`;
            const buttons = make('div', { class: 'button-container' });
            const off = !usable || busy;
            // A cloud test of a voice without a cached ID clones it first (billed), so it waits for Refresh as in the donor.
            const canTest = supports(state, 'test') && (cloud ? row.remote === true : row.local || row.remote || byReference);
            if (canTest) buttons.append(tileButton('play-btn', '▶', `Test ${row.voice} on ${label}`, () => runTest(state, row.voice), !usable || state.busyVoice !== null));
            if (!byReference && row.local) {
                if (row.remote === false && supports(state, 'sync')) buttons.append(tileButton('sync-btn', '↻', `Sync ${row.voice} to ${label}`, () => runVoice(state, row.voice, 'sync'), off));
                if (row.remote === true && supports(state, 'resync')) {
                    buttons.append(tileButton('resync-btn', '⟳', cloud ? `Rebuild ${row.voice} on ${label} from the local sample…` : `Upload ${row.voice} to ${label} again…`, () => confirmVoice(state, row.voice, 'resync'), off));
                }
                if (row.remote === null && !cloud && supports(state, 'sync') && !remoteKnown) buttons.append(tileButton('sync-btn', '↻', `Sync ${row.voice} to ${label}`, () => runVoice(state, row.voice, 'sync'), off));
            }
            if (!byReference && row.remote === true) {
                const linkedOnly = state.key === 'inworld' && row.binding?.managed === false;
                if (cloud && (row.local || linkedOnly) && supports(state, 'unsync')) buttons.append(tileButton('unsync-btn', '×', `Unlink ${row.voice} from its ${label} voice…`, () => confirmVoice(state, row.voice, 'unsync'), off));
                if (supports(state, 'delete') && (!cloud || row.binding?.managed || !state.report?.bindingsKnown)) {
                    buttons.append(tileButton('delete-provider-btn', cloud ? '🗑' : '×', cloud ? `Delete the ${label} voice of ${row.voice}…` : `Remove ${row.voice} from ${label}…`, () => confirmVoice(state, row.voice, 'delete'), off));
                }
            }
            if (state.busyVoice === row.voice) item.setAttribute('aria-busy', 'true');
            item.append(name, icon, tag, buttons);
            return item;
        }));
        const counts = [];
        if (rows.length) {
            const localCount = rows.filter((row) => row.local).length;
            counts.push(`${localCount} local sample${localCount === 1 ? '' : 's'}`);
            if (remoteKnown && state.report.remoteSupported && !byReference) {
                const on = rows.filter((row) => row.local && row.remote).length;
                const only = rows.filter((row) => !row.local).length;
                counts.push(`${on} on ${label}`, `${only} only on ${label}`);
            } else if (state.key === 'higgs' && remoteKnown) {
                counts.push(`${rows.filter((row) => !row.local).length} named host voices`);
            }
            if (needle) counts.push(`${matches.length} match the filter`);
            if (matches.length > LIST_LIMIT) counts.push(`first ${LIST_LIMIT} shown`);
        }
        p.count.textContent = state.reportBusy ? `Asking ${label}…` : counts.join(' · ');
        let empty = '';
        if (!shared.loaded && !shared.loadError) empty = 'Loading local samples…';
        else if (rows.length === 0) empty = state.report ? `No local samples and no ${label} voices.` : 'No voice samples are stored on this server. Upload some in Voice Samples first.';
        else if (matches.length === 0) empty = 'No voice matches the filter.';
        p.voicesEmpty.replaceChildren(empty);
        if (rows.length === 0 && !state.report && shared.loaded) {
            p.voicesEmpty.replaceChildren('No voice samples are stored on this server. ', make('a', { href: panel.dataset.samplesUrl, text: 'Upload some in Voice Samples' }), ' first.');
        }
        p.voicesEmpty.hidden = empty === '';
    };

    const renderLegend = (state) => {
        const label = CATALOG[state.key].label;
        const entries = state.key === 'higgs' || modeOf(state) === 'audio_cpp'
            ? [['✓', 'cloned', 'speakable (local sample by reference, or a named host voice)']]
            : [['✓', 'cloned', `${label} has a copy`], ['✗', 'not-cloned', `${label} has no copy`], ['?', 'unknown', 'not refreshed yet']];
        p.legend.replaceChildren(...entries.map(([glyph, cls, text]) => make('li', {}, make('span', { class: `status-icon ${cls}`, 'aria-hidden': 'true', text: glyph }), ` ${text}`)),
            make('li', {}, make('span', { class: 'voice-id tts-prov-where is-local', text: 'local' }), ' sample on this server only'),
            make('li', {}, make('span', { class: 'voice-id tts-prov-where is-server', text: 'server' }), ` only on ${label}`));
    };

    const renderBatch = (state) => {
        const label = CATALOG[state.key].label;
        const byReference = state.key === 'higgs' || modeOf(state) === 'audio_cpp';
        const cloud = CATALOG[state.key].family === 'cloud';
        p.batchTitle.textContent = cloud ? 'Batch Generate Missing Voices' : state.key === 'omnivoice' ? 'Batch Import Missing Voices' : 'Batch Process Missing Voices';
        p.batchIntro.textContent = textFor(state).batch;
        const missing = missingFor(state);
        const batch = state.batch;
        const can = !byReference && supports(state, 'sync') && Boolean(chosenConnector(state)) && !info(state.key).pending;
        if (byReference) p.batchCount.textContent = '';
        else if (!state.report) p.batchCount.textContent = `Press Refresh to find the local samples ${label} does not have.`;
        else if (!state.report.remoteSupported) p.batchCount.textContent = `${label} does not list its voices, so missing ones cannot be found.`;
        else p.batchCount.textContent = missing.length ? `Found ${missing.length} voice(s) not yet on ${label}${state.key === 'omnivoice' && state.report.language ? ` for ${state.report.language}` : ''}.` : `✓ All local voices are already on ${label}.`;
        p.batchStart.hidden = byReference;
        p.batchStart.textContent = `${cloud ? 'Batch Generate' : state.key === 'omnivoice' ? 'Batch Import' : 'Batch Upload'} Missing Voices${missing.length ? ` (${missing.length})` : ''}`;
        p.batchStart.disabled = !can || batch.running || missing.length === 0 || state.busyVoice !== null;
        p.batchCancel.hidden = !batch.running;
        p.batchCancel.disabled = batch.stop;
        p.batchCancel.textContent = batch.stop ? 'Stopping after this voice…' : 'Stop After This Voice';
        p.batchProgress.hidden = batch.total === 0;
        p.batchLine.textContent = `Progress: ${batch.done} / ${batch.total}`;
        p.batchBar.max = Math.max(batch.total, 1);
        p.batchBar.value = batch.done;
        let eta = '';
        if (batch.running && batch.done > 0) {
            const per = (Date.now() - batch.started) / batch.done;
            const left = Math.round((per * (batch.total - batch.done)) / 1000);
            eta = `About ${left < 60 ? `${left} s` : `${Math.round(left / 60)} min`} left`;
        }
        p.batchEta.textContent = eta;
        p.batchStatus.textContent = batch.status;
        p.batchLog.replaceChildren(...batch.log.map((entry) => make('li', { dataset: { result: entry.result }, text: entry.text })));
    };

    const renderTests = (state) => {
        p.testIntro.replaceChildren(`${textFor(state).test} Test sentence: `, make('q', { text: TEST_TEXT }));
        p.testCost.textContent = textFor(state).cost;
        p.testResults.replaceChildren(...state.results.map((result) => make('li', { dataset: { result: result.ok ? 'saved' : 'refused' } },
            make('span', { text: `${result.voice} · ${result.connector} · ${result.ok ? `${result.seconds.toFixed(1)} s${result.prepared !== 'none' ? ` · ${result.prepared === 'uploaded' ? 'uploaded first' : result.prepared === 'cloned' ? 'cloned first' : result.prepared === 'linked' ? 'linked first' : result.prepared}` : ''}` : result.error}` }),
            result.url ? make('button', { type: 'button', class: 'action-button tts-prov-replay', 'aria-label': `Play the ${result.voice} test again`, onclick: () => replay(result) }, '▶ Play') : null)));
    };

    const render = () => {
        const state = current();
        if (!state) { renderBadges(); return; }
        const label = CATALOG[state.key].label;
        p.title.textContent = state.key === 'pockettts' && modeOf(state) ? `PocketTTS (${MODE_LABEL[modeOf(state)]})` : label;
        showError(p.loadError, shared.loadError);
        p.intro.textContent = textFor(state).intro;
        p.cacheTitle.textContent = state.key === 'higgs' ? 'Higgs TTS 3 Voices' : `${label} Voice Cache`;
        p.cacheIntro.textContent = `${textFor(state).cache}${state.report ? ` Last refreshed ${state.report.at.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'})}${state.report.truncated ? '; the provider listed more voices than are shown' : ''}.` : ''}`;
        renderConnector(state);
        renderLibrary(state);
        renderStatus(state);
        renderOps(state);
        p.refresh.textContent = state.reportBusy ? 'Refreshing…' : state.key === 'higgs' ? 'Refresh Higgs TTS 3 Voices' : CATALOG[state.key].family === 'cloud' ? `Refresh ${label} Voices` : `Refresh ${label} Server Voices`;
        p.refresh.disabled = !chosenConnector(state) || state.reportBusy || state.batch.running || info(state.key).pending || !supports(state, 'list_speakers') && modeOf(state) !== null;
        p.clearCache.hidden = !(CATALOG[state.key].family === 'cloud');
        p.clearCache.disabled = !chosenConnector(state) || state.busyVoice !== null || state.batch.running || info(state.key).pending || !supports(state, 'clear_cache');
        if (state.reportError) showError(p.actionError, state.reportError);
        renderLegend(state);
        renderVoices(state);
        renderBatch(state);
        renderTests(state);
        renderBadges();
    };

    // ----- Provider actions ------------------------------------------------------------------------------------

    const announce = (state, message) => { if (current() === state) { p.actionStatus.textContent = message; } };
    const fail = (state, message) => { if (current() === state) showError(p.actionError, message); };
    const clearMessages = () => { p.actionStatus.textContent = ''; showError(p.actionError, ''); };
    const errorText = (error) => (error instanceof TypeError ? 'The server could not be reached; it is not known whether the provider changed.' : error.message);

    const checkStatus = async (state) => {
        const connector = chosenConnector(state);
        if (!connector) return;
        const token = ++state.token;
        state.statusBusy = true;
        render();
        try {
            const body = await api.status(connector.raw);
            if (token !== state.token) return;
            state.status = {
                configured: typeof body.configured === 'boolean' ? body.configured : null,
                reachable: typeof body.reachable === 'boolean' ? body.reachable : null,
                mode: typeof body.mode === 'string' ? body.mode : '',
                code: typeof body.code === 'string' ? body.code : '',
                message: typeof body.message === 'string' ? body.message : '',
            };
        } catch (error) {
            if (token !== state.token) return;
            state.status = { error: errorText(error) };
        } finally {
            if (token === state.token) state.statusBusy = false;
            render();
        }
    };

    const refreshVoices = async (state, { quiet = false } = {}) => {
        const connector = chosenConnector(state);
        if (!connector) return;
        const token = ++state.token;
        state.reportBusy = true;
        state.reportError = '';
        if (!quiet) clearMessages();
        render();
        try {
            const body = await api.speakers(connector.raw, languageOf(state));
            if (token !== state.token) return;
            state.report = normalizeReport(body);
            if (state.report.local.length) shared.samples = [...state.report.local].sort(byName);
            if (!quiet) announce(state, state.report.remoteSupported ? `${CATALOG[state.key].label} voices refreshed.` : 'Local samples refreshed; this provider does not list its own voices.');
        } catch (error) {
            if (token !== state.token) return;
            state.reportError = `Refresh failed: ${errorText(error)} Local samples are still shown.`;
        } finally {
            if (token === state.token) state.reportBusy = false;
            render();
        }
    };

    const loadLibraries = async (state) => {
        const connector = chosenConnector(state);
        if (!connector) return;
        state.librariesBusy = true;
        render();
        try {
            // language null: only list; the service's active library is not switched from here.
            const body = await api.libraries(connector.raw, null);
            state.libraries = (Array.isArray(body.libraries) ? body.libraries : [])
                .filter((library) => library && typeof library.id === 'string' && library.id !== '')
                .map((library) => ({ id: library.id, name: typeof library.name === 'string' && library.name ? library.name : library.id.toUpperCase(), active: library.active === true }));
            if (!state.library && typeof body.selected === 'string' && state.libraries.some((library) => library.id === body.selected)) state.library = body.selected;
            remember();
            announce(state, `${state.libraries.length} language librar${state.libraries.length === 1 ? 'y' : 'ies'} listed.`);
        } catch (error) {
            fail(state, `Libraries were not loaded: ${errorText(error)}`);
        } finally {
            state.librariesBusy = false;
            render();
        }
    };

    // Applies a voice result locally, so the grid follows without asking the provider again.
    const applyResult = (state, voice, operation, body) => {
        if (!state.report || body.success !== true) return;
        const remote = new Set(state.report.remote);
        if (operation === 'sync' || operation === 'resync') remote.add(voice);
        if (operation === 'delete' || operation === 'unsync') {
            // Forgetting a cloud ID keeps the account voice; it is no longer bound to this sample.
            if (operation === 'delete' || state.key !== 'inworld' || state.report.local.includes(voice)) remote.delete(voice);
            delete state.report.bindings[voice];
        }
        if ((operation === 'sync' || operation === 'resync') && typeof body.managed === 'boolean') {
            state.report.bindings[voice] = { id: state.report.bindings[voice]?.id ?? '', managed: body.managed };
        }
        state.report.remote = [...remote];
    };

    const VERB = { sync: 'Sync', resync: 'Resync', unsync: 'Unlink', delete: 'Removal' };
    const runVoice = async (state, voice, operation) => {
        const connector = chosenConnector(state);
        if (!connector || state.busyVoice !== null) return null;
        state.busyVoice = voice;
        clearMessages();
        announce(state, `${VERB[operation]} of ${voice} running…`);
        render();
        try {
            const body = await api.voice(connector.raw, voice, operation, languageOf(state));
            applyResult(state, voice, operation, body);
            const message = typeof body.message === 'string' && body.message ? body.message : body.success ? 'Done.' : 'The provider refused it.';
            if (body.success === true) announce(state, `${voice}: ${message}`);
            else { announce(state, ''); fail(state, `${voice}: ${message}${body.outcome === 'unknown' ? ' Refresh to see what the provider has.' : ''}`); }
            return body;
        } catch (error) {
            announce(state, '');
            fail(state, `${voice}: ${errorText(error)}`);
            return { success: false, error };
        } finally {
            state.busyVoice = null;
            render();
        }
    };

    // ----- Confirmations ---------------------------------------------------------------------------------------

    let pendingConfirm = null;
    const hideConfirm = () => { pendingConfirm = null; p.confirm.hidden = true; };
    const askConfirm = (text, yesLabel, action, returnFocus) => {
        pendingConfirm = { action, returnFocus };
        p.confirmText.textContent = text;
        p.confirmYes.textContent = yesLabel;
        p.confirm.hidden = false;
        p.confirmText.focus();
    };
    const confirmVoice = (state, voice, operation) => {
        const label = CATALOG[state.key].label;
        const cloud = CATALOG[state.key].family === 'cloud';
        const connector = chosenConnector(state);
        const where = `${connector ? connectorText(connector) : label}${state.key === 'omnivoice' ? `, library ${state.library || 'from the connector'}` : ''}`;
        const texts = {
            delete: cloud
                ? [`Delete the ${label} voice of "${voice}" from the account (${where})? Only a voice this server created can be deleted. The local sample stays.`, 'Delete Cloud Voice']
                : [`Remove "${voice}" from the ${label} server (${where})? The local sample on this server stays and can be synced again.`, 'Remove Provider Copy'],
            unsync: [`Unlink "${voice}" from its ${label} voice? The ${label} account voice is not deleted; the next sync or in-game line links or clones it again.`, 'Unlink Voice'],
            resync: cloud
                ? [`Clone "${voice}" again on ${label} from the local sample (${where})? The new voice is tested, then replaces the cached ID; a voice this server created before is deleted. This is a billed request.`, 'Rebuild Voice']
                : [`Upload the local sample of "${voice}" to the ${label} server again (${where}), replacing its copy?`, 'Upload Again'],
        };
        const returnFocus = document.activeElement;
        askConfirm(texts[operation][0], texts[operation][1], () => runVoice(state, voice, operation), returnFocus);
    };
    p.confirmYes.addEventListener('click', () => {
        const confirm = pendingConfirm;
        hideConfirm();
        if (confirm) { confirm.action(); p.actionStatus.focus(); }
    });
    p.confirmNo.addEventListener('click', () => {
        const confirm = pendingConfirm;
        hideConfirm();
        const back = confirm?.returnFocus;
        if (back && back.isConnected && !back.disabled) back.focus(); else p.voices.querySelector('button')?.focus();
    });
    p.confirm.addEventListener('keydown', (event) => { if (event.key === 'Escape') { event.preventDefault(); p.confirmNo.click(); } });

    // ----- Batch -----------------------------------------------------------------------------------------------

    const runBatch = async (state) => {
        const voices = missingFor(state);
        if (!voices.length || state.batch.running) return;
        const cloud = CATALOG[state.key].family === 'cloud';
        state.batch = { running: true, stop: false, done: 0, total: voices.length, started: Date.now(), log: [], status: '' };
        render();
        p.batchCancel.focus();
        let stopped = '';
        for (const voice of voices) {
            if (state.batch.stop) { stopped = 'Stopped. The remaining voices were not sent.'; break; }
            const body = await runVoice(state, voice, 'sync');
            state.batch.done += 1;
            const ok = body && body.success === true;
            const error = body?.error;
            state.batch.log.unshift({ result: ok ? 'saved' : body?.outcome === 'unknown' || error instanceof TypeError ? 'unknown' : 'refused', text: `${ok ? '✓' : '✗'} ${voice}: ${ok ? body.message || 'Done.' : error ? errorText(error) : body?.message || 'Refused.'}` });
            // A rate limit, an unknown outcome or a server failure stops the run; a refused voice does not.
            if (error && (error.status === 429 || error.code === 'rate_limited')) { stopped = 'Stopped: the provider asked to slow down. Wait, then start the batch again.'; break; }
            if ((error && (error instanceof TypeError || error.status >= 500 || missingRoute(error))) || body?.outcome === 'unknown') { stopped = 'Stopped: the last result is unknown or the server failed. Refresh before going on.'; break; }
            render();
            if (cloud && state.batch.done < state.batch.total && !state.batch.stop) await sleep(CLOUD_BATCH_GAP_MS);
        }
        const saved = state.batch.log.filter((entry) => entry.result === 'saved').length;
        state.batch.running = false;
        state.batch.status = `${stopped ? `${stopped} ` : ''}${saved} of ${state.batch.total} voice(s) synced.`;
        render();
        if (current() === state) p.batchStatus.focus?.();
    };

    // ----- Tests -----------------------------------------------------------------------------------------------

    const replay = (result) => {
        p.testAudio.src = result.url;
        p.testAudio.hidden = false;
        p.testAudio.play().catch(() => { p.testStatus.textContent = 'Press play on the player to hear it.'; });
        p.testStatus.textContent = `Playing ${result.voice} (${result.connector}).`;
    };
    let testController = null;
    const runTest = async (state, voice) => {
        const connector = chosenConnector(state);
        if (!connector || state.busyVoice !== null) return;
        testController?.abort();
        testController = new AbortController();
        state.busyVoice = voice;
        const started = performance.now();
        if (current() === state) p.testStatus.textContent = `Testing ${voice} with ${connectorText(connector)}…`;
        render();
        let result;
        try {
            const { blob, prepared } = await api.test(connector.raw, voice, languageOf(state), testController.signal);
            result = { voice, connector: connectorText(connector), ok: true, seconds: (performance.now() - started) / 1000, prepared, url: URL.createObjectURL(blob) };
            if (prepared === 'linked') applyResult(state, voice, 'sync', { success: true, managed: false });
            else if (prepared === 'uploaded' || prepared === 'cloned') applyResult(state, voice, 'sync', { success: true });
        } catch (error) {
            if (error.name === 'AbortError') { state.busyVoice = null; render(); return; }
            result = { voice, connector: connectorText(connector), ok: false, error: errorText(error) };
        }
        state.busyVoice = null;
        state.results.unshift(result);
        state.results.splice(RESULT_LIMIT).forEach((old) => { if (old.url) URL.revokeObjectURL(old.url); });
        render();
        if (current() !== state) return;
        if (result.ok) replay(result);
        else p.testStatus.textContent = `${voice} test failed: ${result.error}`;
    };

    // ----- Provider events -------------------------------------------------------------------------------------

    p.connector.addEventListener('change', () => {
        const state = current();
        if (!state || state.batch.running) return;
        state.connectorId = p.connector.value;
        state.token += 1;
        Object.assign(state, { status: null, statusBusy: false, report: null, reportBusy: false, reportError: '', libraries: null });
        clearMessages();
        hideConfirm();
        remember();
        render();
    });
    p.library.addEventListener('change', () => {
        const state = current();
        if (!state || state.batch.running) return;
        state.library = p.library.value;
        state.token += 1;
        Object.assign(state, { report: null, reportBusy: false, reportError: '' });
        remember();
        render();
    });
    p.librariesLoad.addEventListener('click', () => { const state = current(); if (state) loadLibraries(state); });
    p.statusCheck.addEventListener('click', () => { const state = current(); if (state) checkStatus(state); });
    p.refresh.addEventListener('click', () => { const state = current(); if (state) refreshVoices(state); });
    p.filter.addEventListener('input', () => { const state = current(); if (state) renderVoices(state); });
    p.batchStart.addEventListener('click', () => { const state = current(); if (state) runBatch(state); });
    p.batchCancel.addEventListener('click', () => { const state = current(); if (state && state.batch.running) { state.batch.stop = true; render(); } });
    p.clearCache.addEventListener('click', () => {
        const state = current();
        const connector = state && chosenConnector(state);
        if (!connector) return;
        const label = CATALOG[state.key].label;
        askConfirm(`Unlink every ${label} voice of ${connectorText(connector)}? Account voices and local samples are not deleted; voices are linked or cloned again when next used.`, 'Unlink All Voices', async () => {
            clearMessages();
            try {
                const body = await api.clearCache(connector.raw);
                if (state.report) { state.report.remote = []; state.report.bindings = {}; state.report = null; }
                announce(state, typeof body.message === 'string' && body.message ? body.message : 'Voices were unlinked.');
            } catch (error) {
                fail(state, `Cache not cleared: ${errorText(error)}`);
            }
            render();
        }, p.clearCache);
    });

    // ----- Fallback Voices -------------------------------------------------------------------------------------

    const fallback = { loaded: false, loading: false, saving: false, saved: null, draft: null, consumed: null, order: [] };
    const cellKey = (race, gender) => `${race}:${gender}`;
    const matrixOf = (body) => {
        const races = Array.isArray(body.races) ? body.races : [];
        const saved = {};
        const order = [];
        races.forEach((row) => {
            if (!row || typeof row.race !== 'string') return;
            order.push({ race: row.race, label: typeof row.label === 'string' ? row.label : BUILTIN_FALLBACKS[row.race]?.[0] ?? row.race });
            ['male', 'female'].forEach((gender, index) => {
                const cell = row[gender] && typeof row[gender] === 'object' ? row[gender] : {};
                saved[cellKey(row.race, gender)] = {
                    voice: typeof cell.voice_id === 'string' ? cell.voice_id : '',
                    source: cell.source === 'override' ? 'override' : 'builtin',
                    builtin: typeof cell.builtin === 'string' ? cell.builtin : BUILTIN_FALLBACKS[row.race]?.[index + 1] ?? '',
                };
            });
        });
        return { saved, order, consumed: typeof body.consumed_by_runtime === 'boolean' ? body.consumed_by_runtime : null };
    };
    const dirtyCells = () => (fallback.draft ? Object.keys(fallback.draft).filter((key) => fallback.draft[key] !== fallback.saved[key].voice) : []);

    const renderFallbacks = () => {
        f.loadStatus.textContent = fallback.loading ? 'Loading fallback voices…' : '';
        f.form.hidden = !fallback.loaded;
        // The normal case repeats the card's own text, so only the not-yet-used warning shows.
        f.runtime.hidden = fallback.consumed !== false || !fallback.loaded;
        f.runtime.textContent = fallback.consumed === false
            ? 'Saved overrides are kept on this server, but runtime speech does not read them yet; NPCs still use the built-in race voices.'
            : 'Saved overrides apply to NPC speech on every TTS connector at once.';
        f.runtime.className = fallback.consumed === false ? 'tts-cost' : 'tts-hint';
        const dirty = dirtyCells();
        f.save.disabled = fallback.saving || dirty.length === 0;
        f.save.textContent = fallback.saving ? 'Saving…' : 'Save Fallback Voices';
        f.discard.disabled = fallback.saving || dirty.length === 0;
        f.builtin.disabled = fallback.saving || !fallback.loaded;
        f.unsaved.hidden = dirty.length === 0;
        f.unsaved.textContent = `${dirty.length} unsaved change${dirty.length === 1 ? '' : 's'}`;
        f.grid.querySelectorAll('input[data-cell]').forEach((input) => {
            const cell = fallback.saved[input.dataset.cell];
            const value = fallback.draft[input.dataset.cell];
            if (input.value !== value) input.value = value;
            input.disabled = fallback.saving;
            const changed = value !== cell.voice;
            input.classList.toggle('is-changed', changed);
            const hint = f.grid.querySelector(`[data-hint="${CSS.escape(input.dataset.cell)}"]`);
            const parts = [];
            // A built-in voice left as it is needs no note; only blanks, overrides and edits explain themselves.
            const custom = cell.source === 'override' || changed;
            if (value.trim() === '') parts.push('Blank: skips the race voice; the connector fallback applies.');
            else if (custom && shared.loaded && !shared.samples.includes(value.trim().toLowerCase())) parts.push('No local sample has this ID.');
            if (cell.source === 'override') parts.push(`Saved override. Built-in: ${cell.builtin || 'none'}.`);
            if (changed) parts.push('Changed, not saved.');
            hint.textContent = parts.filter(Boolean).join(' ');
        });
    };
    const renderFallbackSuggestions = () => {
        f.voiceids.replaceChildren(...shared.samples.map((voice) => make('option', { value: voice })));
        if (fallback.loaded) renderFallbacks();
    };
    const buildFallbackGrid = () => {
        f.grid.replaceChildren(...fallback.order.map(({ race, label }) => make('section', { class: 'fallback-race-card', 'aria-labelledby': `fallback-${race}-title` },
            // The game's race ID stays available on hover instead of as a line on every card.
            make('h2', { id: `fallback-${race}-title`, text: label, title: race }),
            make('div', { class: 'fallback-gender-grid' }, ...['male', 'female'].map((gender) => {
                const id = `fallback-${race}-${gender}`;
                const key = cellKey(race, gender);
                return make('div', {},
                    make('label', { for: id, text: gender === 'male' ? 'Male' : 'Female' }),
                    make('input', { id, type: 'text', list: 'tts-fallback-voiceids', autocomplete: 'off', spellcheck: 'false', maxlength: '128', 'aria-describedby': `${id}-hint`, dataset: { cell: key } }),
                    make('p', { class: 'tts-hint tts-fallback-hint', id: `${id}-hint`, dataset: { hint: key } }));
            })))));
    };
    const loadFallbacks = async () => {
        fallback.loading = true;
        showError(f.loadError, '');
        f.loadError.hidden = true;
        renderFallbacks();
        try {
            const body = await api.fallbacks();
            const { saved, order, consumed } = matrixOf(body);
            if (!order.length) throw new Error('The server sent no races.');
            Object.assign(fallback, { saved, order, consumed, loaded: true, draft: Object.fromEntries(Object.entries(saved).map(([key, cell]) => [key, cell.voice])) });
            buildFallbackGrid();
        } catch (error) {
            f.loadErrorText.textContent = `Fallback voices were not loaded: ${error instanceof TypeError ? 'the server could not be reached.' : error.message}`;
            f.loadError.hidden = false;
        } finally {
            fallback.loading = false;
            renderFallbacks();
        }
    };
    f.retry.addEventListener('click', () => loadFallbacks());
    f.grid.addEventListener('input', (event) => {
        const input = event.target.closest('input[data-cell]');
        if (!input || !fallback.draft) return;
        fallback.draft[input.dataset.cell] = input.value;
        f.saveStatus.textContent = '';
        renderFallbacks();
    });
    f.discard.addEventListener('click', () => {
        Object.keys(fallback.draft).forEach((key) => { fallback.draft[key] = fallback.saved[key].voice; });
        f.saveStatus.textContent = 'Changes discarded.';
        renderFallbacks();
    });
    f.builtin.addEventListener('click', () => {
        Object.keys(fallback.draft).forEach((key) => { fallback.draft[key] = fallback.saved[key].builtin; });
        f.saveStatus.textContent = 'Built-in voices filled in. Save to keep them.';
        renderFallbacks();
    });
    f.form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (fallback.saving || dirtyCells().length === 0) return;
        const matrix = {};
        fallback.order.forEach(({ race }) => {
            matrix[race] = { male: fallback.draft[cellKey(race, 'male')].trim(), female: fallback.draft[cellKey(race, 'female')].trim() };
        });
        fallback.saving = true;
        showError(f.saveError, '');
        f.saveStatus.textContent = 'Saving…';
        renderFallbacks();
        try {
            const body = await api.saveFallbacks(matrix);
            const { saved, order, consumed } = matrixOf(body);
            if (order.length) Object.assign(fallback, { saved, order, consumed, draft: Object.fromEntries(Object.entries(saved).map(([key, cell]) => [key, cell.voice])) });
            f.saveStatus.textContent = 'Fallback voices saved.';
        } catch (error) {
            f.saveStatus.textContent = '';
            showError(f.saveError, `Not saved: ${error instanceof TypeError ? 'the server could not be reached; reload to see what is stored.' : error.message} Your changes are still here.`);
        } finally {
            fallback.saving = false;
            renderFallbacks();
            (f.saveError.hidden ? f.saveStatus : f.saveError).focus();
        }
    });

    window.addEventListener('beforeunload', (event) => {
        const running = PROVIDER_KEYS.some((key) => providers[key].batch.running || providers[key].busyVoice !== null);
        if (running || dirtyCells().length > 0 || fallback.saving) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    // ----- Start: this server's lists only --------------------------------------------------------------------

    loadShared();
    showTab(activeTab);
})();
