// Shared dialog frame (page-shell.css): the title and a × in one head band, the action row as the footer.
// The × does what the dialog's Cancel button does, or what Escape does when it has none.
function chimFrameDialog(dialog, {foot = null, cancel = null} = {}) {
    const title = dialog.querySelector('h2, h3');
    if (title && !title.parentElement.classList.contains('chim-dialog-head')) {
        const head = document.createElement('div');
        head.className = 'chim-dialog-head';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'chim-dialog-close';
        close.setAttribute('aria-label', 'Close');
        close.textContent = '×';
        close.addEventListener('click', () => {
            if (cancel) { cancel.click(); return; }
            if (dialog.dispatchEvent(new Event('cancel', {cancelable: true}))) dialog.close();
        });
        title.replaceWith(head);
        head.append(title, close);
    }
    if (foot) foot.classList.add('chim-dialog-foot');
}

/**
 * Test Global Connectors dialog: tests every global route with its saved connector and marks each one.
 *
 * window.ChimGlobalConnectorTest.bind(button, apiRoot) opens the dialog from `button`; apiRoot is the
 * prefix-aware /api/v1 base. It returns a disposer. Opening reads GET {apiRoot}/connectors/test, then
 * sends POST {route, revision} for each testable route, one at a time; identical chat probes share a result.
 * Voice and decision probes exercise their own saved settings. Saved values only: drafts are never read. Test Again repeats the run.
 * Server strings are set as textContent.
 */
window.ChimGlobalConnectorTest = (() => {
    'use strict';
    const MARKER = 'connector-test';
    const READ_TIMEOUT_MS = 15000;
    // The server bounds a test to 20 seconds; past this the outcome is unknown, never retried.
    const TEST_TIMEOUT_MS = 30000;
    const ROUTE_ID = /^[a-z0-9._]{1,64}$/;
    const REVISION = /^[0-9a-f]{64}$/;
    // Keep the named roles, then include extra saved models only when they need their own test.
    const extra = (route) => route.id.startsWith('saved.') || ['background.default', 'background.characters'].includes(route.id);
    const probe = (route) => route.type === 'llm'
        ? (route.decision || route.id === 'background.decisions' ? 'decision:' : 'chat:') + route.connector_id : route.id;
    function visibleRoutes(routes) {
        const visible = routes.filter((route) => !extra(route));
        const seen = new Set(visible.filter((route) => route.live.available).map(probe));
        for (const route of routes) {
            if (!extra(route) || !route.connector_id || seen.has(probe(route))) continue;
            visible.push(route);
            seen.add(probe(route));
        }
        return visible;
    }
    const MARKS = {pass: '✓', fail: '✗', skip: '–', wait: '…'};

    const text = (value, fallback = '') => (typeof value === 'string' && value.trim() !== '' ? value : fallback);
    const validRoute = (route) => route && typeof route === 'object' && typeof route.id === 'string' && ROUTE_ID.test(route.id)
        && typeof route.revision === 'string' && REVISION.test(route.revision) && typeof route.label === 'string'
        && route.live && typeof route.live === 'object';

    // One same-origin JSON request; status 0 means no answer arrived (network, timeout or abort).
    const request = async (url, signal, body) => {
        try {
            const response = await fetch(url, {
                method: body ? 'POST' : 'GET', mode: 'same-origin', credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal,
                headers: body ? {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': MARKER} : {Accept: 'application/json'},
                ...(body ? {body: JSON.stringify(body)} : {}),
            });
            let data = null;
            try { data = JSON.parse(await response.text()); } catch { data = null; }
            return {status: response.status, data: data && typeof data === 'object' && !Array.isArray(data) ? data : null};
        } catch {
            return {status: 0, data: null};
        }
    };
    const fixedError = (data) => typeof data?.error === 'string' && typeof data?.code === 'string' && /^[a-z_]{1,40}$/.test(data.code)
        ? data.error.slice(0, 300) : '';

    const labels = {
        'background.default': 'Background', 'background.characters': 'Characters & World',
        'dialogue.active': 'Dialogue', 'background.player_respeech': 'Player Respeech',
        'background.biography': 'Biographies',
        'speech.input': 'Speech Input', 'voice.player': 'Player Voice', 'voice.npc_default': 'NPC Voice',
        'vision.default': 'Vision',
    };
    const label = (route) => labels[route.id] || route.label.replace(/^Chat mode: /, '');
    const unavailable = (route) => {
        if (route.live.reason === 'missing') return 'Missing connector';
        if (route.live.reason === 'disabled') return 'Unassigned';
        if (route.live.reason === 'incomplete') return text(route.readiness?.message, 'Check settings');
        return text(route.live.message, 'Unavailable');
    };

    function bind(button, apiRoot) {
        if (!(button instanceof HTMLElement)) throw new TypeError('ChimGlobalConnectorTest.bind needs a launcher button.');
        if (typeof apiRoot !== 'string' || apiRoot === '') throw new TypeError('ChimGlobalConnectorTest.bind needs the /api/v1 base.');
        const url = new URL(apiRoot.replace(/\/+$/, '') + '/connectors/test', window.location.href);
        if (url.origin !== window.location.origin) throw new TypeError('The connector test API must be on this server.');
        let dialog = null;
        let disposed = false;

        const open = () => {
            if (disposed || dialog) return;
            dialog = document.createElement('dialog');
            const current = dialog;
            current.className = 'chim-settings transfer-dialog global-connector-test-dialog';
            current.setAttribute('aria-label', 'Connector Tests');
            current.innerHTML = `<h2>Connector Tests</h2>
<p class="setting-desc">Tests saved connectors, including those marked Off. Provider charges may apply.</p>
<ul class="gct-list" data-list></ul>
<p role="alert" class="error" data-error hidden></p>
<p role="status" data-status></p>
<div class="transfer-actions"><button type="button" class="btn-secondary" data-again>Test Again</button><button type="button" data-close>Close</button></div>`;
            const $ = (name) => current.querySelector('[data-' + name + ']');
            const list = $('list'), error = $('error'), status = $('status'), again = $('again');
            chimFrameDialog(current, {foot: current.querySelector('.transfer-actions'), cancel: $('close')});
            let controller = null;   // The one request in flight.

            const showError = (message) => { error.hidden = message === ''; error.textContent = message; };
            // One row per route: mark, name, connector and model, then the result.
            const addRow = (route, active) => {
                const row = document.createElement('li');
                const mark = document.createElement('span');
                mark.className = 'gct-mark';
                const name = document.createElement('span');
                name.className = 'gct-name';
                name.textContent = label(route);
                if (active || (route.feature_enabled === false && route.connector_id)) {
                    const tag = document.createElement('small');
                    tag.textContent = active ? 'Active' : 'Off';
                    name.append(tag);
                }
                const what = document.createElement('span');
                what.className = 'gct-what';
                what.textContent = text(route.model) || text(route.connector_label) || '—';
                what.title = text(route.connector_label);
                const result = document.createElement('span');
                result.className = 'gct-result';
                row.append(mark, name, what, result);
                list.append(row);
                return (kind, message) => {
                    row.dataset.result = kind;
                    mark.textContent = MARKS[kind];
                    mark.setAttribute('aria-label', {pass: 'Passed', fail: 'Failed', skip: 'Not tested', wait: 'Testing'}[kind]);
                    result.textContent = message;
                };
            };

            const run = async () => {
                if (controller || disposed) return;
                again.disabled = true;
                showError('');
                list.replaceChildren();
                status.textContent = 'Loading connectors…';
                controller = new AbortController();
                const timer = window.setTimeout(() => controller?.abort(), READ_TIMEOUT_MS);
                const answer = await request(url, controller.signal);
                window.clearTimeout(timer);
                if (dialog !== current || !current.open) return;
                const routes = answer.status === 200 && Array.isArray(answer.data?.routes) && answer.data.routes.every(validRoute)
                    ? visibleRoutes(answer.data.routes) : null;
                if (!routes) {
                    controller = null;
                    again.disabled = false;
                    status.textContent = '';
                    showError(fixedError(answer.data) || 'The saved routes could not be loaded. Use Test Again.');
                    return;
                }
                // Show the active mode once, retaining a separate row if the two assignments differ.
                const active = routes.find((route) => route.id === 'dialogue.active');
                const mode = active && routes.find((route) => route.id === 'dialogue.' + active.effective_mode
                    && route.connector_id === active.connector_id);
                const rows = routes.filter((route) => !mode || route !== active)
                    .map((route) => [route, addRow(route, route === mode)]);
                for (const [route, mark] of rows) {
                    if (route.live.available === true) mark('wait', ''); else mark('skip', unavailable(route));
                }
                // A chat reply cannot prove that a typed choice or a specific voice works.
                const done = new Map();
                let passed = 0, failed = 0;
                for (const [route, mark] of rows) {
                    if (route.live.available !== true) continue;
                    const key = probe(route);
                    if (!done.has(key)) {
                        mark('wait', 'Testing');
                        status.textContent = 'Testing ' + label(route) + '…';
                        controller = new AbortController();
                        const timer2 = window.setTimeout(() => controller?.abort(), TEST_TIMEOUT_MS);
                        const reply = await request(url, controller.signal, {route: route.id, revision: route.revision});
                        window.clearTimeout(timer2);
                        if (dialog !== current || !current.open) return;
                        const data = reply.data;
                        if (reply.status === 200 && data?.route === route.id && typeof data.message === 'string') {
                            const timing = Number.isFinite(data.elapsed_ms) ? data.elapsed_ms + ' ms' : 'Passed';
                            done.set(key, data.outcome === 'success' ? ['pass', timing] : ['fail', data.message]);
                        } else if (reply.status === 0) {
                            done.set(key, ['fail', 'No answer in time.']);
                        } else {
                            done.set(key, ['fail', fixedError(data) || 'The test was refused (HTTP ' + reply.status + ').']);
                        }
                    }
                    const [kind, message] = done.get(key);
                    mark(kind, message);
                    if (kind === 'pass') passed++; else failed++;
                }
                controller = null;
                again.disabled = false;
                const skipped = rows.length - passed - failed;
                status.textContent = [passed && passed + ' passed', failed && failed + ' failed', skipped && skipped + ' skipped']
                    .filter(Boolean).join(' · ') || 'No connectors assigned.';
            };

            again.addEventListener('click', run);
            $('close').addEventListener('click', () => current.close());
            current.addEventListener('close', () => {
                // A test already sent still finishes on the server; the rest are not sent.
                controller?.abort();
                controller = null;
                current.remove();
                if (dialog === current) dialog = null;
                if (!disposed && button.isConnected) button.focus();
            }, {once: true});
            (button.closest('.chim-settings') || document.body).append(current);
            current.showModal();
            $('close').focus();
            run();
        };

        button.addEventListener('click', open);
        return () => {
            if (disposed) return;
            disposed = true;
            button.removeEventListener('click', open);
            if (dialog?.open) dialog.close(); else dialog?.remove();
            dialog = null;
        };
    }

    return Object.freeze({bind});
})();
