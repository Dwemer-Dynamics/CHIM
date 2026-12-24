/**
 * Home service status, alerts and the overall status pill. Reads cheap server checks and saved settings only: it
 * never calls an AI provider, the game or a worker on load. Test Reply Models is the one live check and runs only when pressed.
 * Optional services that are not set up show as "Not set up" or "Off", never as errors.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.home-page');
    const grid = root?.querySelector('[data-home-health]');
    if (!grid) return;
    const list = root.querySelector('[data-home-actions]');
    const overall = root.querySelector('[data-home-overall]');
    const activity = root.querySelector('[data-home-activity]');
    const ui = root.dataset.uiBase, apiRoot = root.dataset.apiRoot, apiEdit = root.dataset.apiBase;
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const controller = new AbortController();
    let disposed = false;
    window.addEventListener('pagehide', event => { if (!event.persisted) { disposed = true; controller.abort(); } });

    // A failed read resolves to {ok:false}; only an aborted page resolves to null.
    const read = async url => {
        const response = await fetch(url, {signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}});
        let data = null;
        try { data = await response.json(); } catch { /* non-JSON answer: treated as unavailable */ }
        return {ok: response.ok, status: response.status, data};
    };
    const quiet = promise => promise.catch(error => (error.name === 'AbortError' ? null : {ok: false, status: 0, data: null}));

    const tiles = new Map([...grid.querySelectorAll('[data-health]')].map(tile => [tile.dataset.health, tile]));
    const set = (key, state, value, sub = '') => {
        const tile = tiles.get(key);
        if (!tile || disposed) return;
        tile.dataset.state = state;
        tile.querySelector('[data-value]').textContent = value;
        tile.querySelector('[data-sub]').textContent = sub;
        // The note is clipped to one line; the tooltip keeps the full text readable.
        tile.querySelector('[data-sub]').title = sub;
    };

    // Alerts: problems and setup gaps, most urgent first, each with the page that fixes it.
    const actions = new Map();
    const rank = {error: 0, warn: 1, info: 2};
    let settled = false;
    const action = (key, state, title, detail, href, label) => { actions.set(key, {state, title, detail, href, label}); paint(); };
    const clear = key => { if (actions.delete(key)) paint(); };
    const paint = () => {
        if (disposed) return;
        const items = [...actions.values()].sort((a, b) => rank[a.state] - rank[b.state]);
        list.hidden = items.length === 0;
        list.innerHTML = items.map(item => `<li data-state="${item.state}"><div><strong>${escape(item.title)}</strong><span>${escape(item.detail)}</span></div>`
            + (item.href ? `<a class="hd-btn hd-btn-small" href="${escape(ui + item.href)}">${escape(item.label)}</a>` : '') + '</li>').join('');
        // One overall verdict for the hero: problems first, then setup suggestions, then all good.
        const problems = items.filter(item => item.state !== 'info').length;
        let state = 'pending', text = 'Checking…';
        if (items.some(item => item.state === 'error')) { state = 'error'; text = problems === 1 ? '1 problem' : problems + ' problems'; }
        else if (problems) { state = 'warn'; text = problems === 1 ? '1 thing needs attention' : problems + ' things need attention'; }
        else if (settled) { state = 'ok'; text = items.length ? 'Ready · ' + items.length + (items.length === 1 ? ' tip' : ' tips') : 'All Systems Nominal'; }
        overall.dataset.state = state;
        overall.querySelector('[data-overall-text]').textContent = text;
    };

    // The same wording as every save list ("4 minutes ago"), from save-label.js.
    const ago = iso => {
        if (!Number.isFinite(Date.parse(iso))) return null;
        return window.SaveLabel?.relative(iso) || null;
    };

    // Server tile: the application and database health routes together.
    const server = Promise.all([quiet(read(apiRoot + '/health')), quiet(read(apiRoot + '/health/db'))]).then(([app, db]) => {
        if (!app || !db) return;
        const appOk = app.ok && app.data?.status === 'ok', dbOk = db.ok && db.data?.database === 'ok';
        const build = typeof app.data?.server?.version === 'string' ? app.data.server.version : '';
        if (appOk && dbOk) set('server', 'ok', 'Online', 'Database connected');
        else if (!appOk) {
            set('server', 'error', 'Not responding', build);
            action('server', 'error', 'The CHIM server is not answering', 'Check that DwemerDistro services are running.', '/?section=control&tab=srvlogs', 'Server Logs');
        } else {
            set('server', 'error', 'Database down', 'PostgreSQL unavailable');
            action('database', 'error', 'The database is unavailable', 'CHIM cannot read or save anything until PostgreSQL is running.', '/?section=control&tab=srvlogs', 'Server Logs');
        }
    });

    // Saved settings decide the connector tiles. A missing optional connector is "Not set up", not an error.
    const connector = async (entity, id) => {
        if (id === null || id === undefined || id === '' || Number(id) <= 0) return null;
        const result = await quiet(read(apiEdit + '/' + entity + '/' + encodeURIComponent(String(id))));
        return result?.ok && result.data?.item ? result.data.item : false;
    };
    // Voice and microphone drivers are stored as lowercase ids; the tiles show the product name instead.
    const DRIVER_NAMES = {pockettts: 'PocketTTS', 'xtts-fastapi': 'XTTS', omnivoice: 'OmniVoice', chatterbox: 'Chatterbox', higgs: 'Higgs', cartesia: 'Cartesia',
        inworld: 'Inworld', openai: 'OpenAI', openaijson: 'OpenAI', deepgram: 'Deepgram', localwhisper: 'Local Whisper', local: 'Local', llamacpp: 'llama.cpp'};
    const driverName = driver => {
        const text = String(driver ?? '');
        return DRIVER_NAMES[text] ?? (text.charAt(0).toUpperCase() + text.slice(1));
    };
    let llmSelected = null, outcomes = null, turboNote = '';
    const paintLlm = () => {
        if (!llmSelected || !outcomes) return;
        const day = outcomes.periods?.['24h'];
        if (!day || !Number.isSafeInteger(day.total)) return;
        if (day.total === 0) { set('llm', 'set', llmSelected, 'No requests today' + turboNote); clear('llm-failures'); return; }
        const sub = (Number(day.completed) || 0) + ' of ' + day.total + (day.total === 1 ? ' request' : ' requests') + ' completed today' + turboNote;
        // A few failures are normal; a high share that did not complete (failed, cancelled or unknown, not still
        // running) means the model or its key is not working, so the tile never shows green at 0% ok.
        const unfinished = day.total - (Number(day.completed) || 0) - (Number(day.running) || 0);
        if (unfinished > 0 && unfinished / day.total >= .2) {
            set('llm', 'warn', llmSelected, sub);
            action('llm-failures', 'warn', unfinished + (unfinished === 1 ? ' AI request' : ' AI requests') + ' did not complete today', 'Open the request log to see what the provider returned.', '/?section=control&tab=requests', 'Request Logs');
        } else {
            set('llm', 'ok', llmSelected, sub);
            clear('llm-failures');
        }
    };
    root.addEventListener('chimhome:outcomes', event => { outcomes = event.detail; paintLlm(); });

    const connectors = quiet(read(apiEdit + '/config')).then(async result => {
        if (!result) return;
        if (!result.ok || !Array.isArray(result.data?.items)) {
            for (const key of ['llm', 'tts', 'stt', 'bgl']) set(key, 'off', 'Unknown', 'Settings could not be read');
            return;
        }
        const settings = new Map(result.data.items.map(entry => [entry.key, entry.value]));
        // Chat modes are user-defined: the server reports each mode's resolved connector (llm_routing.conversation, keyed by
        // mode key). Rotate, or a saved mode that no longer exists, reads as Standard.
        const conversation = result.data.llm_routing?.conversation || {};
        const mode = String(settings.get('llm.conversation_mode') ?? 'standard');
        const slot = mode !== 'rotate' && conversation[mode] ? mode : 'standard';
        const route = conversation[slot] || null;
        const [llm, tts, stt, powerful] = await Promise.all([
            connector('llm-connector', route?.connector_id),
            connector('tts-connector', settings.get('tts.npc_connector_id')),
            connector('stt-connector', settings.get('stt.connector_id')),
            connector('llm-connector', conversation.powerful?.connector_id),
        ]);
        if (disposed) return;
        // Turbo races a line across providers, so say which reply modes use it.
        const racing = [[conversation.standard?.connector_id === route?.connector_id ? llm : await connector('llm-connector', conversation.standard?.connector_id), 'Standard'], [powerful, 'Powerful']]
            .filter(([row]) => Number(row?.turbo) === 1).map(([, label]) => label);
        if (disposed) return;
        turboNote = racing.length ? ' · Turbo: ' + racing.join(', ') : '';
        if (llm) {
            llmSelected = llm.model || llm.label || 'Connector ' + llm.id;
            set('llm', 'set', llmSelected, (mode === 'rotate' ? 'Rotate' : route?.mode_name || slot) + ' mode' + turboNote);
            paintLlm();
        } else {
            set('llm', 'warn', 'Not set up', 'NPCs cannot reply');
            action('llm', 'warn', 'Choose an AI model', 'NPCs cannot answer until a dialogue model is selected.', '/configuration?tab=settings&settings_tab=global-connectors', 'AI Models');
        }
        if (tts) set('tts', 'set', tts.label || driverName(tts.driver), driverName(tts.driver));
        else {
            set('tts', 'off', 'Not set up', 'Text only');
            action('tts', 'info', 'Give your NPCs a voice', 'No voice service is selected, so NPC lines are text only. PocketTTS is recommended.', '/configuration?tab=ttscfg', 'Voices');
        }
        if (stt) set('stt', 'set', stt.label || driverName(stt.driver), driverName(stt.driver));
        else set('stt', 'off', 'Not set up', 'Optional');
        const bglOn = settings.get('bgl.enabled') === true || settings.get('bgl.enabled') === 'true';
        set('bgl', bglOn ? 'ok' : 'off', bglOn ? 'On' : 'Off', bglOn ? 'NPCs live between visits' : 'Optional');
        if (bglOn) root.addEventListener('chimhome:summary', event => {
            const count = event.detail?.bgl_roster?.count;
            if (Number.isSafeInteger(count)) set('bgl', count > 0 ? 'ok' : 'warn', 'On', count + ' NPCs enrolled');
        });
    });

    // Game: the latest recorded event of the active playthrough. Recorded activity, not a live connection.
    const game = new Promise(resolve => {
        root.addEventListener('chimhome:playthrough', event => {
            const detail = event.detail ?? {};
            if (detail.error) set('game', 'off', 'Unknown', 'Playthrough not read');
            else if (!detail.scope) {
                set('game', 'off', 'Not running', 'No playthrough yet');
                action('game', 'info', 'Start Skyrim', 'Load a save with the CHIM plugin installed; Home fills in as you play.', null, '');
            } else {
                const when = detail.lastRecordedAt ? ago(detail.lastRecordedAt) : null;
                const minutes = detail.lastRecordedAt ? (Date.now() - Date.parse(detail.lastRecordedAt)) / 60000 : Infinity;
                if (minutes <= 10) {
                    set('game', 'ok', 'Playing', 'Last event ' + when);
                    if (activity) { activity.textContent = 'Playing now'; activity.dataset.state = 'ok'; }
                } else if (when) {
                    set('game', 'set', 'Idle', 'Last event ' + when);
                    if (activity) { activity.textContent = 'Last played ' + when; activity.dataset.state = 'idle'; }
                } else set('game', 'off', 'No events yet', 'Load a save');
            }
            resolve();
        }, {once: true});
    });
    const gameTimeout = new Promise(resolve => setTimeout(() => {
        if (tiles.get('game')?.dataset.state === 'pending') set('game', 'off', 'Unknown', 'Playthrough not read');
        resolve();
    }, 15000));

    // Only a confirmed missing import explains blocked dialogue. Older servers may lack the status route.
    const catalog = quiet(read(apiEdit + '/oghma-catalog/status')).then(result => {
        if (result?.ok && result.data?.status === 'oghma_catalog_not_imported') {
            action('oghma', 'error', 'The Oghma catalog is missing', 'NPCs may receive your lines without replying. Open Oghma Infinium and use Sync Stock Catalog to review and import it.', '/configuration?tab=oghma', 'Oghma Infinium');
        }
    });

    // Initialize CHIM: what the game still has to send for this load order. The game runs it by itself on load.
    const init = quiet(read(apiRoot + '/init-status')).then(result => {
        if (!result?.ok || !result.data?.needs_init) return;
        const steps = [['locations', 'locations'], ['factions', 'factions'], ['voices', 'voice samples']]
            .filter(([key]) => result.data[key]?.needs_sync).map(([, label]) => label);
        action('init', 'warn', 'CHIM is not initialized for this load order', 'Still to send: ' + steps.join(', ')
            + '. Load a save to start it, or use Initialize CHIM in the in-game Utilities window.', null, '');
    });

    Promise.all([server, connectors, catalog, init, Promise.race([game, gameTimeout])]).finally(() => { settled = true; paint(); });

    // Keep the last report available without sending another paid request.
    const test = root.querySelector('[data-health-test]'), report = root.querySelector('[data-health-test-result]');
    const dialog = root.querySelector('.home-models');
    const summary = dialog.querySelector('[role=status]'), rows = dialog.querySelector('ul');
    report.addEventListener('click', () => dialog.showModal());
    test.addEventListener('click', async () => {
        if (disposed || test.disabled) return;
        test.disabled = true;
        report.hidden = false;
        report.textContent = 'Testing…';
        summary.textContent = 'Testing each active connector once…';
        rows.replaceChildren();
        dialog.showModal();
        try {
            const response = await fetch(apiRoot + '/health/llm', {
                method: 'POST', signal: controller.signal, body: '{}',
                headers: {'Content-Type': 'application/json', 'X-Chim-Request': 'reply-models'},
            });
            if (response.status === 429) {
                report.textContent = 'Test busy';
                summary.textContent = 'Another connector test is running. Try again shortly.';
                return;
            }
            const data = response.ok && await response.json();
            if (!Array.isArray(data?.results) || !data.results.length) throw new Error();
            const results = data.results;
            const passed = results.filter(row => row.status === 'pass').length;
            const failed = results.filter(row => row.status === 'fail').length;
            const skipped = results.length - passed - failed;
            const missing = !data.dialogue_ready;
            report.textContent = failed ? `${failed} failed` : missing ? 'Check dialogue' : `${passed} passed`;
            summary.textContent = `${passed} passed · ${failed} failed · ${skipped} skipped`;
            rows.innerHTML = results.map(row => {
                const status = {pass: '✓ Passed', fail: '✗ Failed', skip: 'Skipped'}[row.status];
                const model = [row.name, row.model].filter(Boolean).join(' · ');
                return `<li><strong>${escape(row.roles.join(' · '))}</strong>
                    <span data-outcome="${escape(row.status)}">${escape(status)}${Number.isFinite(row.ms) ? ' · ' + row.ms + ' ms' : ''}</span>
                    ${model ? `<div>${escape(model)}</div>` : ''}
                    ${row.message ? `<div>${escape(row.message)}</div>` : ''}</li>`;
            }).join('');
            if (failed || missing) {
                action('llm-test', 'error', missing ? 'The main dialogue model did not answer' : 'A reply model did not answer',
                    'Open the test results for details.', '/configuration?tab=settings&settings_tab=global-connectors', 'AI Models');
            } else {
                clear('llm-test');
            }
        } catch {
            report.textContent = 'Test unavailable';
            summary.textContent = 'Could not run the test. Check the server connection and retry.';
        } finally {
            test.disabled = false;
        }
    });
})();
