/*
 * Tests the saved LLM connector open in the editor through the same bounded service as Settings, inline on the
 * connector's Test tab (connector-workbench.js moves the host there). When the tab is shown, it checks whether the
 * saved connector can be tested and reads its revision; no provider is contacted. One short request goes to the
 * provider only when Run test is chosen, with the revision checked, so a connector changed since the check is refused
 * (409). Another test already running is refused (429) before anything is sent; the checked revision is kept, so Run
 * test can simply be chosen again. Nothing is retried automatically. A save clears the result and the checked
 * revision. Leaving the page aborts any request still waiting.
 *
 * Same Request / Result layout and status words as the TTS, STT and ITT tests. Server and provider text is only ever
 * set as plain text. After Run test, API details (connector-workbench.js) show the JSON sent to chim, chim's status
 * and JSON answer, and, apart from that, the provider request and bounded answer chim reports in its "diagnostic"
 * member. The automatic availability check is not shown there.
 */
window.ChimLlmConnectorTest = (() => {
    'use strict';

    // Status chip of a 200 answer, by its fixed outcome (GlobalConnectorTest::testConnector()).
    const OUTCOMES = {
        success: ['pass', 'Passed'],
        rejected: ['fail', 'Rejected'],
        timeout: ['fail', 'Timed out'],
        failure: ['fail', 'Failed'],
        not_ready: ['warn', 'Not ready'],
        unsupported: ['warn', 'Not supported'],
    };
    const text = (value, limit = 300) => String(value ?? '').slice(0, limit);

    // describeOf() returns {label, service} for the saved record (a plain label string is also accepted).
    function mount(host, root, id, describeOf) {
        const endpoint = root.dataset.apiBase.replace(/\/edit\/?$/, '') + '/connectors/test';
        host.classList.add('cw-inline-test');
        host.innerHTML = '<div class="cw-run">'
            + '<section class="cw-run-card" aria-labelledby="llm-run-title"><h3 class="cw-run-title" id="llm-run-title">Request</h3>'
            + '<dl class="cw-run-facts"><dt>Connector</dt><dd data-fact-connector></dd><dt>Service</dt><dd data-fact-service></dd>'
            + '<dt>Sends</dt><dd>One short test prompt</dd><dt>Recent health</dt><dd data-fact-health>Not checked yet</dd></dl>'
            + '<p class="cw-run-status" data-test-check role="status"></p>'
            + '<div class="btn-row cw-run-actions"><button type="button" class="btn-secondary" data-cw-run disabled>Run test</button>'
            + '<button type="button" class="btn-cancel" data-check-again hidden>Check again</button></div></section>'
            + '<section class="cw-run-card cw-run-result" aria-labelledby="llm-result-title"><h3 class="cw-run-title" id="llm-result-title">Result</h3>'
            + '<div data-test-result aria-live="polite"></div></section></div>';
        const connectorFact = host.querySelector('[data-fact-connector]');
        const serviceFact = host.querySelector('[data-fact-service]');
        const healthFact = host.querySelector('[data-fact-health]');
        const check = host.querySelector('[data-test-check]');
        const run = host.querySelector('[data-cw-run]');
        const again = host.querySelector('[data-check-again]');
        const result = host.querySelector('[data-test-result]');
        let details = null;
        const apiDetails = () => (details ||= window.ChimApiDetails?.mount(host.querySelector('.cw-run-result')) || null);
        const lifetime = new AbortController();
        window.addEventListener('pagehide', (event) => { if (!event.persisted) lifetime.abort(); });
        let revision = null;
        let checked = false;
        let busy = null;
        let generation = 0;

        const describe = () => {
            const facts = describeOf();
            const {label, service} = typeof facts === 'string' ? {label:facts, service:''} : (facts || {});
            connectorFact.textContent = text(label, 128) || 'Unnamed connector';
            serviceFact.textContent = text(service, 128) || 'Not set';
        };
        const p = (className, value) => Object.assign(document.createElement('p'), {className, textContent:value});
        const empty = (value) => { result.replaceChildren(p('cw-run-empty', value)); };
        // One status chip, one message and optional detail lines, all as plain text.
        const show = (outcome, heading, message, ...details) => {
            const chip = p('cw-run-outcome', heading);
            chip.dataset.outcome = outcome;
            result.replaceChildren(chip, p('cw-run-message', message), ...details.filter(Boolean));
        };
        // Run needs a checked revision and no save in flight; the editor's save lock may have changed it meanwhile.
        const sync = () => { run.disabled = Boolean(busy) || !revision || root.dataset.connectorBusy === '1'; };
        // Answers {status, mime, bytes, body, json}; body is null and json undefined when the answer is not JSON.
        // Network failures and timeouts throw.
        const request = async (url, signal, body) => {
            const response = await fetch(url, {
                method:body ? 'POST' : 'GET', mode:'same-origin', credentials:'same-origin', cache:'no-store', redirect:'error',
                headers:body ? {Accept:'application/json', 'Content-Type':'application/json', 'X-Chim-Request':'connector-test'} : {Accept:'application/json'},
                signal:AbortSignal.any([lifetime.signal, signal, AbortSignal.timeout(body ? 30000 : 15000)]),
                ...(body ? {body:JSON.stringify(body)} : {}),
            });
            const read = window.ChimApiDetails?.readJson
                || (async (answer) => ({status:answer.status, body:await answer.json().catch(() => undefined)}));
            const answer = await read(response);
            return {...answer, json:answer.body, body:answer.body ?? null};
        };
        const isRecord = (value) => Boolean(value) && typeof value === 'object' && !Array.isArray(value);
        // API details of one explicit run. The provider data comes only from a 200 answer's "diagnostic" member.
        const report = (sent, answer) => {
            if (!answer) { apiDetails()?.show({method:'POST', url:endpoint, body:sent, response:null}); return; }
            const {status, mime, bytes, json, body} = answer;
            const exchange = {method:'POST', url:endpoint, body:sent, response:{status, mime, bytes, body:json}};
            const diagnostic = status === 200 && isRecord(body) ? body.diagnostic : undefined;
            if (diagnostic !== undefined) {
                exchange.omit = 'diagnostic';
                const valid = isRecord(diagnostic) && ['request', 'response'].every((name) => diagnostic[name] == null || isRecord(diagnostic[name]));
                if (valid) exchange.provider = {request:diagnostic.request ?? null, response:diagnostic.response ?? null};
                else exchange.providerNote = 'chim reported provider data in an unexpected shape, so it is not shown.';
            } else if (status === 200 && body?.provider_tested === true) {
                exchange.providerNote = 'chim did not report the provider request or answer for this run.';
            } else if (status === 200 || (status >= 400 && status < 500)) {
                exchange.providerNote = 'Nothing was sent to the provider.';
            }
            apiDetails()?.show(exchange);
        };
        const serverText = (body, fallback) => (typeof body?.error === 'string' && body.error ? text(body.error) : fallback);

        // Availability and revision of the saved connector; no provider is contacted.
        const checkSaved = async () => {
            if (busy) return;
            const mine = ++generation;
            busy = new AbortController();
            revision = null;
            again.hidden = true;
            check.textContent = 'Checking the saved connector…';
            sync();
            try {
                const {status, body:state} = await request(endpoint + '?' + new URLSearchParams({connector_id:String(id)}), busy.signal);
                if (mine !== generation) return;
                // Access refusals show the server's own message; a 401 without one comes from the web server's login.
                if (status === 401 || status === 403) {
                    check.textContent = serverText(state, status === 401 ? 'Sign in to the web server, then reload this page.' : 'The server refused the check (HTTP 403).') + ' Nothing was sent to the provider.';
                    again.hidden = false;
                    return;
                }
                if (status !== 200 || state?.connector_id !== id || !/^[0-9a-f]{64}$/.test(state.revision || '') || typeof state.live?.available !== 'boolean') {
                    throw new Error('Invalid connector test status.');
                }
                checked = true;
                // Read from the requests this connector already served (ConnectorHealth); no provider was contacted.
                healthFact.textContent = window.ChimConnectorHealth?.describe(state.health) || 'Not available';
                check.textContent = text(state.live.message);
                if (state.live.available) revision = state.revision;
                else again.hidden = false;
            } catch {
                if (mine !== generation || lifetime.signal.aborted) return;
                check.textContent = 'Could not check the saved connector. Nothing was sent to the provider.';
                again.hidden = false;
            } finally {
                if (mine === generation) { busy = null; sync(); }
            }
        };

        run.addEventListener('click', async () => {
            if (busy || !revision || root.dataset.connectorBusy === '1') return;
            const mine = ++generation;
            busy = new AbortController();
            sync();
            show('busy', 'Testing…', 'Waiting for the provider…');
            details?.clear();
            const sent = {connector_id:id, revision};
            let answer;
            try {
                answer = await request(endpoint, busy.signal, sent);
            } catch {
                if (mine !== generation || lifetime.signal.aborted) return;
                report(sent, null);
                show('fail', 'No result', 'No answer came back from the server. The provider may still have been called; nothing was retried.');
                return;
            } finally {
                if (mine === generation) { busy = null; sync(); }
            }
            if (mine !== generation) return;
            const {status, body} = answer;
            report(sent, answer);
            if (status === 200) {
                const [state, heading] = OUTCOMES[body?.outcome] || [];
                if (body?.connector_id !== id || !state || typeof body.message !== 'string') {
                    show('fail', 'No result', 'The server answered, but not with a test result. The provider may have been called; nothing was retried.');
                    return;
                }
                const time = Number.isSafeInteger(body.elapsed_ms) && body.provider_tested === true ? p('cw-run-timing', `Time: ${(body.elapsed_ms / 1000).toFixed(2)} s`) : null;
                const untouched = body.provider_tested === false ? p('cw-run-note', 'Nothing was sent to the provider.') : null;
                show(state, heading, text(body.message), untouched, time);
            } else if (status === 429) {
                // Another test holds the installation's test lock. Nothing was sent; the checked revision still applies.
                show('warn', 'Busy', 'Another connector test is running, so nothing was sent to the provider. Run test again when it finishes.');
            } else if (status === 409) {
                revision = null;
                checked = false;
                again.hidden = false;
                check.textContent = 'The saved connector changed since it was checked.';
                show('warn', 'Changed', 'The saved connector changed, so nothing was sent. Check again, then run the test.');
                sync();
            } else if (status >= 400 && status < 500) {
                show('fail', 'Refused', serverText(body, status === 401 ? 'Sign in to the web server, then reload this page.' : `The server refused the test (HTTP ${status}).`) + ' Nothing was sent to the provider.');
            } else {
                show('fail', 'Failed', serverText(body, `The server could not run the test (HTTP ${status}).`));
            }
        });
        again.addEventListener('click', () => { void checkSaved(); });

        // Shown on the Test tab: check once per saved revision. Results stay while switching tabs.
        host.addEventListener('cw-test-shown', () => { if (!checked && !busy) void checkSaved(); });
        // A save makes the checked revision and any result stale; a request still waiting is abandoned.
        root.addEventListener('connector-saved', () => {
            generation++;
            busy?.abort();
            busy = null;
            revision = null;
            checked = false;
            again.hidden = true;
            describe();
            check.textContent = '';
            details?.clear();
            empty('Saved. Earlier results were cleared.');
            sync();
            if (host.isConnected && !host.closest('[hidden]')) void checkSaved();
        });
        root.addEventListener('connector-unlocked', sync);
        describe();
        empty('No test has run yet.');
        sync();
    }
    return {mount};
})();
