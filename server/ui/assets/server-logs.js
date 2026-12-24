/**
 * Server Logs: one log viewer for every server log source, read through the edit API. Read-only.
 *
 * A sticky toolbar picks the source (GET /server-logs?discover=1, or the built-in list), the time range, the levels
 * (chips, sent to the server as severity=a,b) and a search (sent as q; matches are highlighted here). Only the selected
 * source is read, newest first, at most the chosen row count (and 512 KiB of file) per read; Load older follows the
 * cursor. Live mode asks for the entries appended since the last read (after=<tail>) every few seconds while the page is
 * visible, and stops on its own after a quiet period or repeated failures. New lines that arrive while the list is
 * scrolled are held behind a "new lines" button. Repeated lines collapse into one row with a count. Errors can be
 * stepped through with Previous/Next error. Rows can be copied, and the loaded rows downloaded as text.
 *
 * Every value from the server is escaped before it is shown. The server redacts credentials before it answers.
 * An exact correlation ID search (Match: Exact correlation ID, Trace on a row, or ?id=) reads the whole journal for that
 * ID. Request log, queue and request IDs link to Request Logs and Response Queue.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.control-page');
    const content = document.querySelector('#control-content');
    if (!root || !content) return;

    const MAX_ROWS = 1500;                 // rows kept in the page; past this the oldest are dropped
    const LIVE_INTERVAL = 4000;            // ms between live reads
    const LIVE_IDLE_LIMIT = 15 * 60 * 1000; // live mode pauses itself after this long without interaction
    const LIVE_MAX_FAILURES = 3;
    const SEARCH_DELAY = 400;
    const MAX_SOURCES = 32;
    const SEVERITIES = ['error', 'warn', 'info', 'debug'];
    const SEVERITY_NAMES = {error:'Error', warn:'Warning', info:'Info', debug:'Debug'};
    const SEVERITY_SHORT = {error:'ERR', warn:'WRN', info:'INF', debug:'DBG'};
    const BUILTIN_SOURCES = ['server', 'core', 'service', 'delivery', 'llm', 'stt', 'vision', 'application', 'php', 'php-fpm', 'apache-error', 'apache-access'];
    const SOURCE_NAMES = {server:'All server events', core:'CHIM', service:'Service', delivery:'Plugin delivery', llm:'Model outcomes',
        stt:'Speech to text', vision:'Vision', application:'Application', php:'PHP errors', 'php-fpm':'PHP-FPM',
        'apache-error':'Apache errors', 'apache-access':'Apache access', notify:'Notifications', workers:'Workers'};
    const SOURCE_FILES = {server:'events.jsonl', core:'chim.log', service:'service.log', delivery:'output_to_plugin.log', llm:'output_from_llm.log',
        stt:'stt.log', vision:'vision.log', application:'php-errors.log', php:'php-errors.log', 'php-fpm':'php-fpm.log',
        'apache-error':'apache-error.log', 'apache-access':'apache-access.log'};
    const RUNTIME_SOURCES = ['application', 'php', 'php-fpm', 'apache-error', 'apache-access', 'notify-server', 'worker-supervisor'];
    // "All logs" merges these into one timeline. The journal views are parts of "server", so they are not repeated.
    const MIX_SOURCES = ['server', 'application', 'php', 'php-fpm', 'apache-error', 'notify-server', 'worker-supervisor', 'apache-access'];
    const MIX_DEFAULT = ['server', 'application', 'php', 'php-fpm', 'apache-error'];
    const MIX_SHORT = {server:'CHIM', application:'App', php:'PHP', 'php-fpm':'FPM', 'apache-error':'Apache', 'apache-access':'Access', 'notify-server':'Notify', 'worker-supervisor':'Workers'};
    const MIX_LABELS = {server:'Server Events', application:'Application', php:'PHP Errors', 'php-fpm':'PHP-FPM', 'apache-error':'Apache Errors', 'apache-access':'Apache Access', 'notify-server':'Notification Server', 'worker-supervisor':'Worker Supervisor'};
    const SOURCE_NOTES = {
        server: 'Every diagnostic event CHIM recorded, from all of the views below.',
        application: 'CHIM application log lines (component, file:line and message). Credentials are redacted.',
        php: 'PHP warnings, notices and fatal errors with their stack traces. Credentials are redacted.',
        'php-fpm': 'PHP-FPM pool messages. Credentials are redacted.',
        'apache-error': 'Apache error log. Credentials are redacted.',
        'apache-access': 'Apache requests: method, path and HTTP status.',
    };
    // Older page addresses (?source=notify) open the view that now holds those events.
    const SOURCE_ALIASES = {notify:'service', workers:'service'};
    const RANGES = [['', 'All retained'], ['900', 'Last 15 minutes'], ['3600', 'Last hour'], ['21600', 'Last 6 hours'], ['86400', 'Last 24 hours'], ['604800', 'Last 7 days']];
    const LIMITS = ['100', '200', '500'];
    const SOURCE_ID = /^[a-z][a-z0-9-]{0,31}$/;
    const FILE_NAME = /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/;
    const COMPONENT = /^[a-z][a-z0-9_-]{0,31}$/;
    const SEARCH = /^[^\u0000-\u001F\u007F]{1,80}$/u;
    const CORRELATION = /^[A-Za-z0-9_.:-]{1,80}$/;
    const ID_FIELDS = [['request_id', 'Request'], ['message_id', 'Message'], ['chain_id', 'Chain'], ['session_id', 'Session'], ['llm_log_id', 'LLM log'], ['connector_id', 'Connector'], ['worker', 'Worker'], ['role', 'Role'], ['version', 'Version'], ['count', 'Count'], ['suppressed_count', 'Suppressed repeats']];
    const TRACE_FIELDS = ['request_id', 'chain_id', 'session_id'];
    // Runtime reasons that only repeat the level, so the row does not show them twice.
    const PLAIN_REASONS = ['error', 'warn', 'warning', 'info', 'debug', 'notice', 'runtime'];
    const PREFS = {timezone:'chim.serverLogs.timezone', wrap:'chim.serverLogs.wrap', collapse:'chim.serverLogs.collapse', source:'chim.serverLogs.source', mix:'chim.serverLogs.mix'};
    const FAILURES = {
        400: 'Check the server log filters and try again.',
        403: 'You are not allowed to read the server logs from this browser.',
        409: 'The log was rotated since this list was read. Select Refresh to start again from the newest entries.',
        503: 'This log is unavailable right now. Try again in a moment.',
    };

    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const validId = id => /^[1-9][0-9]*$/.test(String(id)) && Number.isSafeInteger(Number(id));
    const plural = (count, one, many) => `${count.toLocaleString()} ${count === 1 ? one : many}`;
    const pref = (key, fallback) => { try { return localStorage.getItem(key) ?? fallback; } catch { return fallback; } };
    const savePref = (key, value) => { try { localStorage.setItem(key, value); } catch { /* storage may be unavailable */ } };
    const build = (tab, values) => {
        const query = new URLSearchParams({section:'control', tab});
        Object.entries(values).forEach(([key, item]) => { if (item !== '' && item !== null && item !== undefined) query.set(key, String(item)); });
        return root.dataset.uiBase + '/?' + query;
    };
    const address = new URLSearchParams(window.location.search);

    // Times: "Dec 21, 2026 5:58:31 PM" in the browser's local time by default, or in UTC. The choice is kept in this browser.
    let useLocalTime = pref(PREFS.timezone, 'local') !== 'utc';
    const UTC_TIME = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2}:\d{2})(\.\d+)?(?:Z|\+00:00)$/;
    const isoOf = value => { const match = UTC_TIME.exec(String(value ?? '')); return match ? `${match[1]}-${match[2]}-${match[3]}T${match[4]}Z` : null; };
    const timeText = value => {
        const iso = isoOf(value);
        const date = iso ? new Date(iso) : null;
        if (!date || Number.isNaN(date.getTime())) return String(value ?? '');
        const zone = useLocalTime ? {} : {timeZone: 'UTC'};
        return `${date.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric', ...zone})} ${date.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit', second:'2-digit', ...zone})}`;
    };

    // ---- state -----------------------------------------------------------------------------------------------------
    let sources = [];
    let state = {
        source: '', levels: new Set(SEVERITIES), q: '', id: '', component: '', range: '', limit: '200',
        mix: new Set(pref(PREFS.mix, MIX_DEFAULT.join(',')).split(',').filter(id => MIX_SOURCES.includes(id))),
    };
    if (state.mix.size === 0) state.mix = new Set(MIX_DEFAULT);
    // The merged view's own reading state: every entry read per source, each source's cursor and tail token, and errors.
    let mix = {pool:{}, cursors:{}, tails:{}, errors:{}};
    let rows = [];            // loaded entries, newest first
    let held = [];            // live entries held while the list is scrolled away from the top
    let nextCursor = null;
    let tailToken = null;
    let trimmed = false;
    let loading = false;
    let sequence = 0;
    let controller = null;
    let live = false;
    let liveTimer = null;
    let liveFailures = 0;
    let lastInteraction = Date.now();
    let disposed = false;
    let wrap = pref(PREFS.wrap, 'on') !== 'off';
    let collapse = pref(PREFS.collapse, 'on') !== 'off';
    let errorCursor = -1;

    class LogReadError extends Error {
        constructor(message, status, setup = false) { super(message); this.status = status; this.setup = setup; }
    }

    // ---- markup ----------------------------------------------------------------------------------------------------
    const chip = level => `<button type="button" class="slv-chip lvl-${level}" data-level="${level}" aria-pressed="true"><span class="slv-chip-dot" aria-hidden="true"></span>${SEVERITY_NAMES[level]}<span class="slv-chip-count" data-count="${level}"></span></button>`;
    content.innerHTML = `<div class="slv">
        <div class="slv-bar" role="toolbar" aria-label="Server log controls">
            <div class="slv-bar-row">
                <label class="slv-field slv-source"><span>Log</span><select name="source" aria-describedby="slv-source-note"></select></label>
                <label class="slv-field"><span>Time</span><select name="range">${RANGES.map(([value, label]) => `<option value="${value}">${label}</option>`).join('')}</select></label>
                <form class="slv-search" role="search" novalidate>
                    <label class="slv-field slv-grow"><span data-search-label>Search</span>
                    <input type="search" name="q" maxlength="80" spellcheck="false" autocomplete="off" placeholder="Message, event or ID" title="Press / to search" aria-describedby="slv-search-help"></label>
                </form>
                <div class="slv-actions">
                    <button type="button" class="slv-btn slv-live" data-live aria-pressed="false" title="Show new lines as they are written"><span class="slv-live-dot" aria-hidden="true"></span><span data-live-label>Live</span></button>
                    <button type="button" class="slv-btn" data-refresh title="Read the newest entries again">Refresh</button>
                    <button type="button" class="slv-btn slv-diagnose" data-assist-open aria-controls="slv-assist" aria-expanded="false" title="Ask the diagnostics assistant about these logs">Diagnose</button>
                </div>
                <div class="slv-out">
                    <button type="button" class="slv-btn" data-download aria-describedby="slv-download-help">Download .txt</button>
                    <a class="slv-btn" href="${escape(build('requests', {}))}" title="Request and response payloads sent to LLM services">Request Logs</a>
                </div>
            </div>
            <div class="slv-bar-row slv-bar-row-2">
                <div class="slv-chips" role="group" aria-label="Levels">${SEVERITIES.map(chip).join('')}</div>
                <div class="slv-toggles">
                    <button type="button" class="slv-btn slv-toggle" data-collapse aria-pressed="true" title="Fold identical consecutive lines into one row with a count">Collapse Repeats</button>
                    <button type="button" class="slv-btn slv-toggle" data-wrap aria-pressed="true" title="Wrap long lines">Wrap</button>
                    <button type="button" class="slv-btn" data-timezone title="Switch between UTC and local browser time"></button>
                </div>
                <div class="slv-jump" role="group" aria-label="Errors">
                    <button type="button" class="slv-btn" data-jump="-1" title="Previous error (Shift+N)">&#8593; Previous Error</button>
                    <button type="button" class="slv-btn" data-jump="1" title="Next error (N)">&#8595; Next Error</button>
                </div>
            </div>
            <div class="slv-mix" role="group" aria-label="Logs in the merged view" data-mix hidden><span class="slv-mix-label">Logs</span>${MIX_SOURCES.map(id =>
                `<button type="button" class="slv-chip slv-mix-chip src-${id}" data-mix-source="${id}" aria-pressed="false"><span class="slv-chip-dot" aria-hidden="true"></span>${MIX_LABELS[id]}<span class="slv-chip-count" data-mix-count="${id}"></span></button>`).join('')}</div>
            <details class="slv-more">
                <summary>More filters</summary>
                <div class="slv-more-body">
                    <label class="slv-field"><span>Component</span><input type="text" name="component" maxlength="32" spellcheck="false" autocomplete="off" placeholder="e.g. dialogue" aria-describedby="slv-component-help"></label>
                    <label class="slv-field"><span>Match</span><select name="mode"><option value="text">Message, event or ID text</option><option value="id">Exact correlation ID</option></select></label>
                    <label class="slv-field"><span>Rows per read</span><select name="limit">${LIMITS.map(value => `<option value="${value}">${value}</option>`).join('')}</select></label>
                    <button type="button" class="slv-btn" data-clear>Clear filters</button>
                    <p id="slv-component-help" class="slv-help">Start with a letter. Letters, digits, dashes or underscores.</p>
                </div>
            </details>
            <p id="slv-search-help" class="visually-hidden">Searches the selected log on the server, newest first. Matches are highlighted.</p>
            <p id="slv-download-help" class="visually-hidden">Saves the rows already shown as a text file. Nothing more is read from the server.</p>
        </div>
        <div class="slv-head">
            <p class="slv-note" id="slv-source-note" data-note></p>
            <p class="slv-status" role="status" tabindex="-1" data-status>Finding server logs…</p>
        </div>
        <div class="slv-trace" data-trace-banner hidden><span>Correlation ID <code data-trace-id></code> across the whole server journal</span>
            <button type="button" class="slv-btn" data-end-trace>Show all logs</button></div>
        <div class="slv-failure" data-failure hidden><p class="error" role="alert"></p><button type="button" class="slv-btn" data-retry>Try again</button></div>
        <div class="slv-view">
            <button type="button" class="slv-new" data-new hidden></button>
            <div class="slv-scroll" role="log" aria-live="off" tabindex="0" aria-label="Log lines, newest first" data-scroll>
                <ol class="slv-lines" data-lines></ol>
                <div class="slv-empty" data-empty hidden></div>
            </div>
        </div>
        <div class="slv-foot"><button type="button" class="slv-btn" data-older hidden>Load older</button><span data-foot></span></div>
        <aside class="slv-assist" id="slv-assist" aria-labelledby="slv-assist-title" hidden>
            <div class="slv-assist-head chim-dialog-head">
                <h2 id="slv-assist-title">Diagnose</h2>
                <button type="button" class="chim-dialog-close slv-assist-close" data-assist-close aria-label="Close diagnosis">&times;</button>
            </div>
            <p class="slv-assist-model" data-assist-model></p>
            <div class="slv-assist-log" data-assist-log aria-live="polite">
                <div class="slv-assist-intro">
                    <p>Ask what is wrong. The assistant reads these logs and recent LLM requests (read-only), then explains what it finds.</p>
                    <div class="slv-assist-prompts">
                        <button type="button" class="slv-prompt" data-prompt="Why are NPCs not replying, or replying slowly?">NPCs not replying</button>
                        <button type="button" class="slv-prompt" data-explain>Explain the errors in view</button>
                        <button type="button" class="slv-prompt" data-prompt="Are text-to-speech and speech-to-text working? If not, why?">Voice / STT problems</button>
                        <button type="button" class="slv-prompt" data-prompt="What failed in the most recent LLM requests, and how do I fix it?">Failed LLM requests</button>
                    </div>
                </div>
            </div>
            <div class="slv-assist-pins" data-assist-pins hidden></div>
            <form class="slv-assist-form" data-assist-form novalidate>
                <label class="visually-hidden" for="slv-assist-input">Question</label>
                <textarea id="slv-assist-input" name="question" rows="2" maxlength="2000" placeholder="Describe the problem…"></textarea>
                <div class="slv-assist-actions">
                    <button type="submit" class="slv-btn slv-assist-send" data-assist-send>Send</button>
                    <button type="button" class="slv-btn" data-assist-stop hidden>Stop</button>
                    <button type="button" class="slv-btn" data-assist-new title="Start a new conversation">New</button>
                </div>
            </form>
            <p class="slv-assist-note">Enter sends, Shift+Enter adds a line. Each question is listed in Request Logs.</p>
        </aside>
    </div>`;

    const $ = selector => content.querySelector(selector);
    const sourceSelect = $('select[name="source"]');
    const rangeSelect = $('select[name="range"]');
    const searchForm = $('.slv-search');
    const search = $('input[name="q"]');
    const searchLabel = $('[data-search-label]');
    const component = $('input[name="component"]');
    const componentHelp = $('#slv-component-help');
    const mode = $('select[name="mode"]');
    const limitSelect = $('select[name="limit"]');
    const liveButton = $('[data-live]');
    const liveLabel = $('[data-live-label]');
    const collapseButton = $('[data-collapse]');
    const wrapButton = $('[data-wrap]');
    const timezoneButton = $('[data-timezone]');
    const downloadButton = $('[data-download]');
    const status = $('[data-status]');
    const note = $('[data-note]');
    const failure = $('[data-failure]');
    const failureText = failure.querySelector('[role="alert"]');
    const retryButton = $('[data-retry]');
    const traceBanner = $('[data-trace-banner]');
    const traceId = $('[data-trace-id]');
    const scroller = $('[data-scroll]');
    const list = $('[data-lines]');
    const empty = $('[data-empty]');
    const newButton = $('[data-new]');
    const olderButton = $('[data-older]');
    const foot = $('[data-foot]');
    const view = $('.slv');
    const mixRow = $('[data-mix]');

    // ---- reading ---------------------------------------------------------------------------------------------------
    const tracing = () => state.id !== '';
    const severityParam = () => state.levels.size === SEVERITIES.length ? '' : SEVERITIES.filter(level => state.levels.has(level)).join(',');
    // The time-range start is fixed when the newest page is read; older pages reuse it, because the server binds it
    // into each cursor and refuses a cursor read with a different start.
    let sinceValue = '';
    const computeSince = () => {
        if (!state.range) return '';
        const date = new Date(Date.now() - Number(state.range) * 1000);
        return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
    };
    const sinceParam = () => sinceValue;
    const filtered = () => Boolean(severityParam() || state.q || state.id || state.component || state.range);
    const allMode = () => !tracing() && state.source === 'all';
    const readSource = () => tracing() ? 'server' : state.source;

    const request = async (params, signal) => {
        const query = new URLSearchParams({source: readSource()});
        Object.entries(params).forEach(([key, item]) => { if (item) query.set(key, item); });
        let response;
        try {
            response = await fetch(root.dataset.apiBase + '/server-logs?' + query, {cache:'no-store', headers:{Accept:'application/json'}, signal});
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw new LogReadError('The server could not be reached. Check that CHIM is running, then try again.', 0);
        }
        const data = await response.json().catch(() => null);
        if (response.status === 503 && data && data.error === 'not_configured') {
            throw new LogReadError(`${sourceName(readSource())} is not set up on this server. Select Refresh after it is available.`, 503, true);
        }
        if (!response.ok) throw new LogReadError(FAILURES[response.status] ?? `This log could not be loaded (HTTP ${response.status}).`, response.status);
        if (!validPage(data)) throw new LogReadError('The server log answer could not be verified.', response.status);
        return data;
    };
    // Every field of an answer is checked before any of it is shown.
    const isText = value => typeof value === 'string';
    const optional = value => value === undefined || value === null || isText(value) || Number.isSafeInteger(value);
    const validItem = item => item !== null && typeof item === 'object' && ['timestamp', 'severity', 'component', 'event'].every(key => isText(item[key]))
        && ['reason', 'message', 'detail'].every(key => item[key] === undefined || item[key] === null || isText(item[key]))
        && ID_FIELDS.every(([key]) => optional(item[key]));
    const validPage = data => Boolean(data) && typeof data === 'object' && Array.isArray(data.items) && data.items.every(validItem)
        && (data.next_cursor === null || data.next_cursor === undefined || (isText(data.next_cursor) && data.next_cursor !== ''))
        && (data.tail === undefined || isText(data.tail)) && (data.gap === undefined || typeof data.gap === 'boolean');

    // ---- merged "All logs" reading ---------------------------------------------------------------------------------
    // One request reads every chosen log (GET ?sources=...). Entries are merged newest first. An entry is shown only when
    // no log that still has older entries could hold a newer one: the newest "oldest entry read" among those logs is the
    // line below which the merge waits for Load older, so the timeline never skips.
    const timeKey = item => { const value = Date.parse(item.timestamp); return Number.isNaN(value) ? 0 : value; };
    const requestMulti = async (params, signal) => {
        const query = new URLSearchParams({sources:[...state.mix].join(',')});
        Object.entries(params).forEach(([key, item]) => { if (item) query.set(key, item); });
        let response;
        try {
            response = await fetch(root.dataset.apiBase + '/server-logs?' + query, {cache:'no-store', headers:{Accept:'application/json'}, signal});
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw new LogReadError('The server could not be reached. Check that CHIM is running, then try again.', 0);
        }
        const data = await response.json().catch(() => null);
        if (!response.ok) throw new LogReadError(FAILURES[response.status] ?? `The logs could not be loaded (HTTP ${response.status}).`, response.status);
        if (!data || typeof data !== 'object' || !data.sources || typeof data.sources !== 'object') throw new LogReadError('The server log answer could not be verified.', response.status);
        const answers = {};
        for (const [id, answer] of Object.entries(data.sources)) {
            if (!MIX_SOURCES.includes(id)) continue;
            if (answer && typeof answer === 'object' && isText(answer.error)) { answers[id] = {error:answer.error}; continue; }
            if (!validPage(answer)) throw new LogReadError('The server log answer could not be verified.', response.status);
            answers[id] = answer;
        }
        return answers;
    };
    const tag = (id, items) => items.map(item => ({...item, source:id}));
    const mixWatermark = () => {
        let mark = -Infinity;
        for (const id of state.mix) {
            const pool = mix.pool[id] ?? [];
            if (mix.cursors[id] && pool.length) mark = Math.max(mark, timeKey(pool[pool.length - 1]));
        }
        return mark;
    };
    const mixVisible = () => {
        const mark = mixWatermark();
        const all = [];
        for (const id of state.mix) (mix.pool[id] ?? []).forEach(item => { if (timeKey(item) >= mark) all.push(item); });
        return all.sort((a, b) => timeKey(b) - timeKey(a));
    };
    const mixHasOlder = () => [...state.mix].some(id => mix.cursors[id]) || mixVisible().length < [...state.mix].reduce((sum, id) => sum + (mix.pool[id]?.length ?? 0), 0);
    // Reads the newest entries of every chosen log, or the next older entries of the logs the merge is waiting for.
    const mixPage = async (older, signal) => {
        const params = filterParams();
        const before = older ? mixVisible().length : 0;
        if (older) {
            const mark = mixWatermark();
            [...state.mix].filter(id => mix.cursors[id] && timeKey((mix.pool[id] ?? []).at(-1) ?? {timestamp:''}) >= mark)
                .forEach(id => { params['c_' + id] = mix.cursors[id]; });
            if (!Object.keys(params).some(key => key.startsWith('c_'))) [...state.mix].filter(id => mix.cursors[id]).forEach(id => { params['c_' + id] = mix.cursors[id]; });
        }
        const answers = await requestMulti(params, signal);
        if (!older) mix = {pool:{}, cursors:{}, tails:{}, errors:{}};
        for (const [id, answer] of Object.entries(answers)) {
            if (answer.error) { mix.errors[id] = answer.error; mix.cursors[id] = null; continue; }
            delete mix.errors[id];
            mix.pool[id] = [...(older ? mix.pool[id] ?? [] : []), ...tag(id, answer.items)];
            mix.cursors[id] = answer.next_cursor ?? null;
            if (!older) mix.tails[id] = answer.tail ?? null;
            trimPool(id);
        }
        const visible = mixVisible();
        return {replace:visible, items:visible.slice(before), next_cursor:mixHasOlder() ? 'mix' : null, tail:'mix'};
    };
    // Keeps each log's read entries within MAX_ROWS; dropping the oldest ends that log's older pages, as for the list.
    const trimPool = id => {
        const pool = mix.pool[id];
        if (pool && pool.length > MAX_ROWS) { pool.length = MAX_ROWS; mix.cursors[id] = null; trimmed = true; }
    };
    // Reads what every chosen log appended since the last read, merged newest first. Nothing is stored until the
    // caller commits, so an answer that arrives after the filters changed cannot mix into the new reading.
    const mixTail = async () => {
        const params = {...filterParams(), since:''};
        [...state.mix].forEach(id => { if (mix.tails[id]) params['t_' + id] = mix.tails[id]; });
        if (!Object.keys(params).some(key => key.startsWith('t_'))) return {items:[], gap:false, tail:'mix'};
        const answers = await requestMulti(params, undefined);
        let incoming = [];
        let gap = false;
        const updates = [];
        for (const [id, answer] of Object.entries(answers)) {
            if (answer.error === 'refresh') throw new LogReadError(FAILURES[409], 409);
            if (answer.error) { updates.push(() => { mix.errors[id] = answer.error; }); continue; }
            gap = gap || answer.gap === true;
            const fresh = tag(id, answer.items);
            updates.push(() => {
                mix.tails[id] = answer.tail ?? mix.tails[id];
                mix.pool[id] = [...fresh, ...(mix.pool[id] ?? [])];
                trimPool(id);
            });
            incoming = incoming.concat(fresh);
        }
        return {items:incoming.sort((a, b) => timeKey(b) - timeKey(a)), gap, tail:'mix', commit:() => updates.forEach(update => update())};
    };
    const filterParams = () => tracing()
        ? {severity: severityParam(), component: state.component, id: state.id, since: sinceParam(), limit: state.limit}
        : {severity: severityParam(), component: state.component, q: state.q, since: sinceParam(), limit: state.limit};

    const discover = async signal => {
        let data;
        try {
            const response = await fetch(root.dataset.apiBase + '/server-logs?discover=1', {cache:'no-store', headers:{Accept:'application/json'}, signal});
            if (!response.ok) return null;
            data = await response.json();
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            return null;
        }
        if (!data || typeof data !== 'object' || !Array.isArray(data.sources)) return null;
        const seen = new Set();
        const found = [];
        for (const item of data.sources) {
            if (found.length >= MAX_SOURCES) break;
            if (!item || typeof item !== 'object' || typeof item.id !== 'string' || !SOURCE_ID.test(item.id) || seen.has(item.id)) continue;
            seen.add(item.id);
            const label = typeof item.label === 'string' ? item.label.replace(/\s+/g, ' ').trim() : '';
            const usable = label !== '' && label.length <= 80 && !/[\u0000-\u001F\u007F؜‎‏‪-‮⁦-⁩]/.test(label);
            found.push({id:item.id, label:usable ? label : (SOURCE_NAMES[item.id] ?? item.id),
                filename:typeof item.filename === 'string' && FILE_NAME.test(item.filename) ? item.filename : ''});
        }
        if (found.length && !seen.has('server')) found.unshift({id:'server', label:SOURCE_NAMES.server, filename:SOURCE_FILES.server});
        return found.length ? found : null;
    };
    const sourceName = id => sources.find(source => source.id === id)?.label ?? SOURCE_NAMES[id] ?? id;

    // Reads the newest page (fresh) or the next older one. Rows already shown stay until the read settles.
    const load = async older => {
        if (older && !nextCursor) return;
        controller?.abort();
        if (!older) sinceValue = computeSince();
        const mine = ++sequence;
        const current = new AbortController();
        controller = current;
        loading = true;
        view.setAttribute('aria-busy', 'true');
        status.textContent = older ? 'Loading older entries…' : `Reading ${tracing() ? 'the server journal' : allMode() ? plural(state.mix.size, 'log', 'logs') : sourceName(state.source)}…`;
        olderButton.disabled = true;
        let page = null;
        let failed = null;
        try {
            page = allMode() ? await mixPage(older, current.signal) : await request({...filterParams(), cursor: older ? nextCursor : ''}, current.signal);
        } catch (error) {
            failed = error;
        }
        if ((failed && failed.name === 'AbortError') || disposed || mine !== sequence) return;
        loading = false;
        view.setAttribute('aria-busy', 'false');
        olderButton.disabled = false;
        if (page) {
            failure.hidden = true;
            if (older) {
                if (page.replace) {
                    // The merged list is rebuilt from every entry read, held new lines included, so none is held twice.
                    rows = page.replace.slice();
                    held = [];
                } else {
                    rows.push(...page.items);
                }
            } else {
                rows = (page.replace ?? page.items).slice();
                held = [];
                trimmed = false;
                errorCursor = -1;
                tailToken = page.tail ?? null;
                scroller.scrollTop = 0;
            }
            nextCursor = page.next_cursor ?? null;
            if (rows.length > MAX_ROWS) { rows.length = MAX_ROWS; nextCursor = null; trimmed = true; }
            render();
            const loaded = older ? `Loaded ${plural(page.items.length, 'older entry', 'older entries')}. ` : '';
            status.textContent = loaded + describe();
        } else {
            if (!older) { rows = []; held = []; nextCursor = null; tailToken = null; render(); }
            if (failed.status === 409 || failed.setup) nextCursor = null;
            failureText.textContent = failed.message;
            failureText.classList.toggle('error', !failed.setup);
            retryButton.hidden = failed.setup || [400, 403, 409].includes(failed.status);
            retryButton.onclick = () => load(older);
            failure.hidden = false;
            status.textContent = failed.setup ? `${sourceName(readSource())} is not set up.` : `${sourceName(readSource())} could not be read.`;
            olderButton.hidden = !nextCursor;
            if (live && !tailToken) setLive(false, 'Live paused: the log could not be read.');
        }
        updateFoot();
    };

    // Live mode: a bounded read of what was appended since the last read.
    const liveTick = async () => {
        liveTimer = null;
        if (!live || disposed) return;
        if (document.hidden || loading) { scheduleLive(); return; }
        if (Date.now() - lastInteraction > LIVE_IDLE_LIMIT) { setLive(false, 'Live paused after 15 minutes without activity. Select Live to continue.'); return; }
        if (!tailToken) { setLive(false, 'Live paused: select Refresh, then Live.'); return; }
        const mine = sequence;
        let page;
        try {
            page = allMode() ? await mixTail() : await request({...filterParams(), since: '', after: tailToken}, undefined);
        } catch (error) {
            if (disposed || mine !== sequence || !live) return;
            if (error.status === 409) { status.textContent = 'The log rotated; reading the newest entries.'; await load(false); scheduleLive(); return; }
            liveFailures++;
            if (liveFailures >= LIVE_MAX_FAILURES) { setLive(false, `Live paused: ${error.message}`); return; }
            scheduleLive(liveFailures);
            return;
        }
        if (disposed || mine !== sequence || !live) return;
        page.commit?.();
        liveFailures = 0;
        tailToken = page.tail ?? tailToken;
        if (page.items.length || page.gap) {
            const incoming = page.gap ? [...page.items, {gap:true}] : page.items;
            if (scroller.scrollTop > 24 || document.activeElement?.closest?.('.slv-row')) {
                held = [...incoming, ...held].slice(0, MAX_ROWS);
                updateNew();
            } else {
                prepend(incoming);
            }
        }
        scheduleLive();
    };
    const scheduleLive = (backoff = 0) => {
        clearTimeout(liveTimer);
        if (live) liveTimer = setTimeout(liveTick, LIVE_INTERVAL * (1 + backoff));
    };
    const setLive = (on, message = '') => {
        live = on;
        liveFailures = 0;
        liveButton.setAttribute('aria-pressed', String(on));
        liveButton.classList.toggle('is-live', on);
        liveLabel.textContent = on ? 'Live · pause' : 'Live';
        liveButton.title = on ? 'Pause live updates' : 'Show new lines as they are written';
        clearTimeout(liveTimer);
        if (on) { lastInteraction = Date.now(); scheduleLive(); }
        if (message) status.textContent = message;
        else status.textContent = on ? 'Live: new lines appear at the top every few seconds.' : 'Live paused. ' + describe();
    };
    const prepend = incoming => {
        rows = [...incoming, ...rows];
        if (rows.length > MAX_ROWS) { rows.length = MAX_ROWS; nextCursor = null; trimmed = true; }
        errorCursor = -1;
        render(incoming.length);
    };
    const updateNew = () => {
        const count = held.filter(item => !item.gap).length;
        newButton.hidden = held.length === 0;
        newButton.textContent = `↑ ${plural(count, 'new line', 'new lines')}`;
    };
    newButton.addEventListener('click', () => {
        const incoming = held;
        held = [];
        updateNew();
        prepend(incoming);
        scroller.scrollTop = 0;
        scroller.focus();
    });
    scroller.addEventListener('scroll', () => {
        if (scroller.scrollTop <= 4 && held.length && !document.activeElement?.closest?.('.slv-row')) newButton.click();
    }, {passive:true});

    // ---- rendering -------------------------------------------------------------------------------------------------
    const severityKey = severity => SEVERITIES.includes(severity) ? severity : 'other';
    const highlightTerm = () => tracing() ? state.id : state.q;
    const highlight = value => {
        const text = String(value ?? '');
        const term = highlightTerm();
        if (!term) return escape(text);
        const lower = text.toLowerCase();
        const needles = [...new Set([term.toLowerCase(), term.toLowerCase().replace(/ /g, '.')])];
        let out = '';
        let index = 0;
        while (index < text.length) {
            let at = -1;
            let size = 0;
            for (const needle of needles) {
                const found = lower.indexOf(needle, index);
                if (found !== -1 && (at === -1 || found < at)) { at = found; size = needle.length; }
            }
            if (at === -1 || size === 0) break;
            out += escape(text.slice(index, at)) + '<mark>' + escape(text.slice(at, at + size)) + '</mark>';
            index = at + size;
        }
        return out + escape(text.slice(index));
    };
    // IDs found in an application log message's JSON context, so those lines link like journal rows.
    const messageIds = item => {
        const found = {};
        const message = String(item.message ?? '');
        const llm = /"(?:llm_log_id|llm_request_log_id)"\s*:\s*(\d{1,10})/.exec(message);
        if (llm && item.llm_log_id === undefined) found.llm_log_id = Number(llm[1]);
        const req = /"request_id"\s*:\s*"([A-Za-z0-9_.:-]{1,80})"/.exec(message);
        if (req && item.request_id === undefined) found.request_id = req[1];
        return found;
    };
    const idEntries = item => ID_FIELDS.filter(([key]) => item[key] !== undefined && item[key] !== null && item[key] !== '');
    const idsMarkup = item => {
        const merged = {...messageIds(item), ...item};
        const parts = idEntries(merged).map(([key, label]) => {
            const value = String(merged[key]);
            let html = `<span class="mono">${highlight(value)}</span>`;
            if (key === 'request_id') html = `<a class="mono" href="${escape(build('requests', {request:value}))}" title="Open in Request Logs">${highlight(value)}</a>`;
            if (key === 'llm_log_id' && validId(value)) html = `<a class="mono" href="${escape(build('requests', {record:value, payload:'request'}))}" title="Open this LLM request">#${escape(value)}</a>`;
            if (key === 'message_id' && validId(value)) html = `<a class="mono" href="${escape(build('responses', {record:value}))}" title="Open in Response Queue">${escape(value)}</a>`;
            if (TRACE_FIELDS.includes(key) && CORRELATION.test(value) && value !== state.id) {
                html += ` <button type="button" class="slv-trace-btn" data-trace="${escape(value)}" aria-label="Trace ${escape(label.toLowerCase())} ID ${escape(value)} across all logs">Trace</button>`;
            }
            return `<span class="slv-id"><span class="slv-id-key">${label}</span> ${html}</span>`;
        });
        return parts.length ? `<span class="slv-ids">${parts.join('')}</span>` : '';
    };
    const sameLine = (a, b) => a && b && !a.gap && !b.gap && a.source === b.source && a.severity === b.severity && a.component === b.component && a.event === b.event
        && (a.reason ?? '') === (b.reason ?? '') && (a.message ?? '') === (b.message ?? '') && (a.detail ?? '') === (b.detail ?? '')
        && idEntries(a).length === 0 && idEntries(b).length === 0;
    // Groups of identical consecutive lines when Collapse repeats is on: [{item, count, last}] newest first.
    const groups = () => {
        const out = [];
        rows.forEach((item, index) => {
            const previous = out[out.length - 1];
            if (collapse && previous && sameLine(previous.item, item)) { previous.count++; previous.oldest = item; return; }
            out.push({item, count:1, oldest:item, index});
        });
        return out;
    };
    const rowMarkup = (group, fresh) => {
        const {item, count, oldest, index} = group;
        if (item.gap) return `<li class="slv-row slv-gap" data-index="${index}">Some new lines were skipped because too many arrived at once. Select Refresh to read them all.</li>`;
        const level = severityKey(item.severity);
        const iso = isoOf(item.timestamp);
        const repeats = count > 1 ? `<span class="slv-rep" title="Repeated ${count} times, from ${escape(timeText(oldest.timestamp))}">×${count}</span>` : '';
        const suppressed = Number.isSafeInteger(item.suppressed_count) && item.suppressed_count > 0 ? `<span class="slv-rep" title="The server folded ${item.suppressed_count} repeats">+${item.suppressed_count}</span>` : '';
        const itemSource = item.source ?? readSource();
        const showEvent = !RUNTIME_SOURCES.includes(itemSource) || !/^(application|php|php-fpm|apache)\./.test(item.event);
        const badge = item.source ? `<span class="slv-src src-${escape(item.source)}" title="${escape(MIX_LABELS[item.source] ?? item.source)}">${escape(MIX_SHORT[item.source] ?? item.source)}</span>` : '';
        // The reason is skipped when it only repeats the shown event's last part ("save.recorded" + "recorded").
        let showReason = Boolean(item.reason);
        if (showReason && !showEvent && (PLAIN_REASONS.includes(item.reason) || /^http_\d{3}$/.test(item.reason))) showReason = false;
        if (showReason && showEvent && String(item.event ?? '').endsWith('.' + item.reason)) showReason = false;
        const detail = item.detail ? `<details class="slv-detail"><summary>Stack trace / more (${item.detail.split('\n').length} lines)</summary><pre>${highlight(item.detail)}</pre></details>` : '';
        return `<li class="slv-row lvl-${level}${fresh ? ' is-fresh' : ''}" data-index="${index}">
            <time class="slv-time"${iso ? ` datetime="${iso}" data-utc` : ''} data-recorded="${escape(item.timestamp)}" title="${escape(item.timestamp)}">${escape(timeText(item.timestamp))}</time>
            <span class="slv-lvl" title="${escape(SEVERITY_NAMES[item.severity] ?? item.severity)}">${escape(SEVERITY_SHORT[item.severity] ?? item.severity)}</span>
            <span class="slv-comp" title="Component">${highlight(item.component)}</span>
            <div class="slv-body"><div class="slv-text">${badge}${showEvent ? `<span class="slv-event">${highlight(item.event)}</span> ` : ''}${showReason ? `<span class="slv-reason">${highlight(item.reason)}</span> ` : ''}<span class="slv-msg">${highlight(item.message ?? '')}</span>${repeats}${suppressed}${idsMarkup(item)}</div>${detail}</div>
            <span class="slv-row-tools"><button type="button" class="slv-copy" data-ask title="Ask Diagnose about this line" aria-label="Ask Diagnose about this line">Ask</button><button type="button" class="slv-copy" data-copy title="Copy this line" aria-label="Copy this line">Copy</button></span>
        </li>`;
    };
    const render = (freshCount = 0) => {
        const grouped = groups();
        let freshLeft = freshCount;
        list.innerHTML = grouped.map(group => {
            const fresh = freshLeft > 0;
            freshLeft -= group.count;
            return rowMarkup(group, fresh);
        }).join('');
        list.classList.toggle('is-nowrap', !wrap);
        empty.hidden = rows.length !== 0 || loading;
        if (tracing()) empty.textContent = 'No events with this exact ID in the retained server journal.';
        else if (!filtered()) empty.textContent = 'No entries yet.';
        else if (nextCursor) empty.textContent = 'No matches in the part of the log read so far. Select Load older to keep looking.';
        else if (state.range) empty.textContent = 'No matching entries in this time range. Choose a wider range or fewer filters.';
        else empty.textContent = 'No entries match these filters in the retained log.';
        updateCounts();
        updateFoot();
        updateNew();
        downloadButton.disabled = rows.length === 0;
    };
    const updateCounts = () => {
        const counts = {error:0, warn:0, info:0, debug:0};
        const perSource = {};
        rows.forEach(item => {
            if (counts[item.severity] !== undefined) counts[item.severity]++;
            if (item.source) perSource[item.source] = (perSource[item.source] ?? 0) + 1;
        });
        SEVERITIES.forEach(level => { const node = $(`[data-count="${level}"]`); node.textContent = rows.length ? String(counts[level]) : ''; });
        MIX_SOURCES.forEach(id => {
            const node = $(`[data-mix-count="${id}"]`);
            node.textContent = mix.errors[id] ? '!' : (allMode() && state.mix.has(id) && rows.length ? String(perSource[id] ?? 0) : '');
            node.closest('button').title = mix.errors[id] ? `${MIX_LABELS[id]} could not be read (${mix.errors[id]}).` : '';
        });
    };
    const describe = () => {
        if (!rows.length) return filtered() ? 'No matching entries in the part of the log that was read.' : 'No entries.';
        const what = plural(rows.filter(item => !item.gap).length, filtered() ? 'matching entry' : 'entry', filtered() ? 'matching entries' : 'entries');
        return `${what}, newest first.${nextCursor ? ' Older entries are available.' : ' No older entries.'}${trimmed ? ' The oldest rows were dropped; select Refresh to start again.' : ''}`;
    };
    const updateFoot = () => {
        olderButton.hidden = !nextCursor;
        const range = RANGES.find(([value]) => value === state.range)?.[1] ?? '';
        foot.textContent = rows.length ? `${describe()}${state.range ? ` Range: ${range.toLowerCase()}.` : ''}` : '';
    };

    // ---- applying filters ------------------------------------------------------------------------------------------
    const remember = () => {
        try {
            const query = new URLSearchParams(window.location.search);
            const set = (key, value) => { if (value) query.set(key, value); else query.delete(key); };
            set('source', state.source === 'all' ? '' : state.source);
            set('logs', state.source === 'all' && [...state.mix].join(',') !== MIX_DEFAULT.join(',') ? MIX_SOURCES.filter(id => state.mix.has(id)).join(',') : '');
            set('id', state.id);
            set('q', state.q);
            set('level', severityParam());
            set('range', state.range);
            history.replaceState(history.state, '', window.location.pathname + '?' + query + window.location.hash);
        } catch { /* the address is a convenience only */ }
    };
    const showSource = () => {
        const id = state.source;
        const source = sources.find(item => item.id === id);
        const file = source?.filename || SOURCE_FILES[id] || '';
        if (tracing()) note.textContent = 'Every event in the server journal with this exact ID, newest first.';
        else if (allMode()) note.textContent = 'Credentials are redacted.';
        else note.innerHTML = `<span class="slv-file mono">${escape(file)}</span> ${escape(SOURCE_NOTES[id] ?? 'Diagnostic events recorded by CHIM for this view.')}`;
        mixRow.hidden = !allMode();
        traceBanner.hidden = !tracing();
        traceId.textContent = state.id;
        sourceSelect.disabled = tracing();
    };
    const reload = () => {
        showSource();
        remember();
        load(false);
    };
    const syncControls = () => {
        sourceSelect.value = state.source;
        rangeSelect.value = state.range;
        limitSelect.value = state.limit;
        mode.value = tracing() ? 'id' : 'text';
        search.value = tracing() ? state.id : state.q;
        component.value = state.component;
        updateMode();
        content.querySelectorAll('[data-level]').forEach(button => button.setAttribute('aria-pressed', String(state.levels.has(button.dataset.level))));
        content.querySelectorAll('[data-mix-source]').forEach(button => button.setAttribute('aria-pressed', String(state.mix.has(button.dataset.mixSource))));
    };
    // Choosing the logs of the merged view reads again; Alt/Ctrl-click keeps only that log. At least one stays on.
    content.querySelectorAll('[data-mix-source]').forEach(button => button.addEventListener('click', event => {
        const id = button.dataset.mixSource;
        if (event.altKey || event.ctrlKey || event.metaKey) state.mix = new Set([id]);
        else if (state.mix.has(id)) state.mix.delete(id);
        else state.mix.add(id);
        if (state.mix.size === 0) state.mix = new Set([id]);
        state.mix = new Set(MIX_SOURCES.filter(source => state.mix.has(source)));
        savePref(PREFS.mix, [...state.mix].join(','));
        syncControls();
        reload();
    }));
    const updateMode = () => {
        const exact = mode.value === 'id';
        searchLabel.textContent = exact ? 'Correlation ID' : 'Search';
        search.placeholder = exact ? 'Request, chain or session ID' : 'Message, event or ID';
        search.classList.toggle('mono', exact);
    };
    // Reads the search box. Returns false and marks the field when the value cannot be sent.
    const takeSearch = () => {
        const term = search.value.trim();
        const exact = mode.value === 'id';
        const invalid = exact ? term !== '' && !CORRELATION.test(term) : term !== '' && !SEARCH.test(term);
        search.setAttribute('aria-invalid', String(invalid));
        if (invalid) {
            status.textContent = exact ? 'A correlation ID is one value without spaces: letters, digits, dots, colons, dashes or underscores.' : 'Search for up to 80 characters.';
            return false;
        }
        state.q = exact ? '' : term;
        state.id = exact ? term : '';
        return true;
    };
    const takeComponent = () => {
        const value = component.value.trim().toLowerCase();
        component.value = value;
        const invalid = value !== '' && !COMPONENT.test(value);
        component.setAttribute('aria-invalid', String(invalid));
        componentHelp.classList.toggle('error', invalid);
        if (invalid) { status.textContent = 'Component must start with a letter and use letters, digits, dashes or underscores.'; return false; }
        state.component = value;
        return true;
    };
    let searchTimer = null;
    search.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => { if (takeSearch()) reload(); }, SEARCH_DELAY);
    });
    searchForm.addEventListener('submit', event => { event.preventDefault(); clearTimeout(searchTimer); if (takeSearch()) reload(); });
    mode.addEventListener('change', () => { updateMode(); search.removeAttribute('aria-invalid'); if (search.value.trim() && takeSearch()) reload(); });
    component.addEventListener('change', () => { if (takeComponent()) reload(); });
    component.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); if (takeComponent()) reload(); } });
    sourceSelect.addEventListener('change', () => { state.source = sourceSelect.value; savePref(PREFS.source, state.source); reload(); });
    rangeSelect.addEventListener('change', () => { state.range = rangeSelect.value; reload(); });
    limitSelect.addEventListener('change', () => { state.limit = LIMITS.includes(limitSelect.value) ? limitSelect.value : '200'; reload(); });
    content.querySelectorAll('[data-level]').forEach(button => button.addEventListener('click', event => {
        const level = button.dataset.level;
        // Alt/Ctrl/Meta-click shows only this level.
        if (event.altKey || event.ctrlKey || event.metaKey) state.levels = new Set([level]);
        else if (state.levels.has(level)) state.levels.delete(level);
        else state.levels.add(level);
        if (state.levels.size === 0) state.levels = new Set(SEVERITIES);
        syncControls();
        reload();
    }));
    $('[data-clear]').addEventListener('click', () => {
        state = {...state, levels:new Set(SEVERITIES), q:'', id:'', component:'', range:''};
        component.removeAttribute('aria-invalid');
        componentHelp.classList.remove('error');
        search.removeAttribute('aria-invalid');
        syncControls();
        reload();
    });
    $('[data-end-trace]').addEventListener('click', () => { state.id = ''; syncControls(); reload(); search.focus(); });
    $('[data-refresh]').addEventListener('click', () => reload());
    liveButton.addEventListener('click', () => {
        if (live) { setLive(false); return; }
        if (!tailToken) { load(false).then(() => { if (tailToken) setLive(true); }); return; }
        setLive(true);
    });
    collapseButton.addEventListener('click', () => { collapse = !collapse; savePref(PREFS.collapse, collapse ? 'on' : 'off'); collapseButton.setAttribute('aria-pressed', String(collapse)); errorCursor = -1; render(); });
    wrapButton.addEventListener('click', () => { wrap = !wrap; savePref(PREFS.wrap, wrap ? 'on' : 'off'); wrapButton.setAttribute('aria-pressed', String(wrap)); list.classList.toggle('is-nowrap', !wrap); });
    collapseButton.setAttribute('aria-pressed', String(collapse));
    wrapButton.setAttribute('aria-pressed', String(wrap));
    // The button names what a click switches to.
    const updateTimezone = () => { timezoneButton.textContent = useLocalTime ? 'Show UTC' : 'Show Local Time'; };
    updateTimezone();
    timezoneButton.addEventListener('click', () => {
        useLocalTime = !useLocalTime;
        savePref(PREFS.timezone, useLocalTime ? 'local' : 'utc');
        updateTimezone();
        content.querySelectorAll('.slv-time[data-utc]').forEach(node => { node.textContent = timeText(node.dataset.recorded); });
        status.textContent = useLocalTime ? 'Times are shown in local browser time.' : 'Times are shown in UTC.';
    });

    // Trace an ID from a row: the exact correlation search over the whole journal.
    content.addEventListener('click', event => {
        const trace = event.target.closest('[data-trace]');
        if (trace && content.contains(trace)) {
            state.id = trace.dataset.trace;
            state.q = '';
            syncControls();
            reload();
            status.focus();
            return;
        }
        const copy = event.target.closest('[data-copy]');
        if (copy && content.contains(copy)) copyRow(copy.closest('.slv-row'), copy);
        const ask = event.target.closest('[data-ask]');
        if (ask && content.contains(ask)) {
            const index = Number(ask.closest('.slv-row')?.dataset.index);
            const group = groups().find(item => item.index === index);
            if (group) { assist.pin(entryText(group.item, group.count)); assist.open(); }
        }
    });

    // ---- jump to error ---------------------------------------------------------------------------------------------
    const jump = direction => {
        const errors = [...list.querySelectorAll('.slv-row.lvl-error')];
        list.querySelector('.slv-row.is-target')?.classList.remove('is-target');
        if (!errors.length) {
            status.textContent = nextCursor ? 'No errors in the loaded rows. Select Load older to read further back.' : 'No errors in the loaded rows.';
            return;
        }
        errorCursor += direction;
        if (errorCursor >= errors.length) {
            errorCursor = errors.length - 1;
            status.textContent = nextCursor ? 'That was the oldest error loaded. Select Load older to read further back.' : 'That was the oldest error.';
        } else if (errorCursor < 0) {
            errorCursor = 0;
            status.textContent = 'That was the newest error.';
        } else {
            status.textContent = `Error ${errorCursor + 1} of ${errors.length} loaded.`;
        }
        const target = errors[errorCursor];
        target.classList.add('is-target');
        const top = target.offsetTop - scroller.offsetTop - 8;
        scroller.scrollTo({top: Math.max(0, top), behavior: 'smooth'});
        target.tabIndex = -1;
        target.focus({preventScroll:true});
    };
    content.querySelectorAll('[data-jump]').forEach(button => button.addEventListener('click', () => jump(Number(button.dataset.jump))));
    document.addEventListener('keydown', event => {
        lastInteraction = Date.now();
        const typing = event.target.closest?.('input, select, textarea, [contenteditable="true"]');
        if (typing || event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.key === '/') { event.preventDefault(); search.focus(); search.select(); }
        else if (event.key === 'n') jump(1);
        else if (event.key === 'N') jump(-1);
    });
    ['pointerdown', 'wheel', 'touchstart'].forEach(type => window.addEventListener(type, () => { lastInteraction = Date.now(); }, {capture:true, passive:true}));

    // ---- copy and download -----------------------------------------------------------------------------------------
    const plainText = value => String(value ?? '').replace(/\r\n?/g, '\n').replace(/[\u0000-\u0008\u000B-\u001F\u007F؜‎‏‪-‮⁦-⁩]/g, '');
    const entryText = (item, count = 1) => {
        if (item.gap) return '[some new lines were skipped]';
        const head = [timeText(item.timestamp) + (useLocalTime ? '' : ' UTC'), (SEVERITY_NAMES[item.severity] ?? item.severity).toUpperCase(),
            ...(item.source ? [`[${MIX_LABELS[item.source] ?? item.source}]`] : []), item.component, item.event];
        if (item.reason) head.push(item.reason);
        let line = plainText(head.join('  ')) + (count > 1 ? `  (x${count})` : '');
        if (item.message) line += '\n    ' + plainText(item.message).replace(/\n/g, '\n    ');
        if (item.detail) line += '\n    ' + plainText(item.detail).replace(/\n/g, '\n    ');
        const ids = idEntries(item).map(([key, label]) => `${label}=${item[key]}`).join(' ');
        if (ids) line += '\n    ' + plainText(ids);
        return line;
    };
    const copyText = async text => {
        try { await navigator.clipboard.writeText(text); return true; } catch { /* fall back below */ }
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        let done = false;
        try { done = document.execCommand('copy'); } catch { done = false; }
        area.remove();
        return done;
    };
    const copyRow = async (row, button) => {
        const index = Number(row?.dataset.index);
        const group = groups().find(item => item.index === index);
        if (!group) return;
        const ok = await copyText(entryText(group.item, group.count));
        button.textContent = ok ? 'Copied' : 'Copy failed';
        setTimeout(() => { if (button.isConnected) button.textContent = 'Copy'; }, 1500);
    };
    downloadButton.addEventListener('click', () => {
        if (!rows.length) { status.textContent = 'Nothing to download yet.'; return; }
        const now = new Date();
        const pad = value => String(value).padStart(2, '0');
        const stamp = `${now.getUTCFullYear()}${pad(now.getUTCMonth() + 1)}${pad(now.getUTCDate())}${pad(now.getUTCHours())}${pad(now.getUTCMinutes())}${pad(now.getUTCSeconds())}`;
        const filters = [['level', severityParam()], ['component', state.component], ['q', state.q], ['id', state.id], ['since', sinceParam()]]
            .filter(([, value]) => value).map(([key, value]) => `${key}=${value}`).join(' ') || 'none';
        let title = `${sourceName(state.source)} [${SOURCE_FILES[state.source] ?? state.source}]`;
        if (tracing()) title = `Correlation ID ${state.id}, server journal`;
        else if (allMode()) title = `All logs: ${[...state.mix].map(id => MIX_LABELS[id]).join(', ')}`;
        const chunks = [`CHIM Server Logs, saved ${now.toISOString()}`, plainText(`Log: ${title}. Times: ${useLocalTime ? 'local browser time' : 'UTC'}. Filters: ${filters}. Newest first. Credentials redacted by the server.`), ''];
        groups().forEach(group => chunks.push(entryText(group.item, group.count)));
        if (nextCursor) chunks.push('', '[older entries were not loaded]');
        const link = document.createElement('a');
        const url = URL.createObjectURL(new Blob([chunks.join('\n') + '\n'], {type:'text/plain;charset=utf-8'}));
        link.href = url;
        link.download = `chim_server_logs_${tracing() ? 'trace' : state.source}_${stamp}.txt`;
        link.hidden = true;
        document.body.appendChild(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 30_000);
        status.textContent = `Saved ${plural(rows.length, 'entry', 'entries')}.`;
    });
    olderButton.addEventListener('click', () => load(true));

    // ---- Diagnose assistant ----------------------------------------------------------------------------------------
    // POST /server-logs/assist runs a bounded, read-only tool loop on the server with the configured background model.
    // Nothing is sent until the reader asks; the connector status is read the first time the drawer opens.
    const assist = (() => {
        const MAX_PINS = 8;
        const MAX_PIN_CHARS = 1500;
        const panel = $('#slv-assist');
        const log = $('[data-assist-log]');
        const pins = $('[data-assist-pins]');
        const form = $('[data-assist-form]');
        const input = $('#slv-assist-input');
        const send = $('[data-assist-send]');
        const stop = $('[data-assist-stop]');
        const model = $('[data-assist-model]');
        const opener = $('[data-assist-open]');
        let pinned = [];
        let history = [];
        let controller = null;
        let statusRead = false;
        const url = root.dataset.apiBase + '/server-logs/assist';
        const configUrl = root.dataset.uiBase + '/configuration?tab=settings&settings_tab=global-connectors';

        // Escaped text with a few safe touches: `code`, **bold**, list bullets, line breaks and request log links.
        const format = text => {
            let html = escape(text);
            html = html.replace(/`([^`\n]{1,200})`/g, '<code>$1</code>').replace(/\*\*([^*\n]{1,200})\*\*/g, '<strong>$1</strong>');
            html = html.replace(/(request(?:\s+log)?\s*)#(\d{1,10})/gi, (all, label, id) => `${label}<a href="${escape(build('requests', {record:id, payload:'request'}))}">#${id}</a>`);
            return html.split(/\n/).filter(line => !/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/.test(line)).map(line => {
                if (/^\s*#{1,4}\s+/.test(line)) return `<strong>${line.replace(/^\s*#{1,4}\s+/, '')}</strong>`;
                return /^\s*[-*]\s+/.test(line) ? `<span class="slv-li">${line.replace(/^\s*[-*]\s+/, '')}</span>` : line;
            }).join('<br>').replace(/(<br>){3,}/g, '<br><br>');
        };
        const stepLink = link => {
            if (!link) return '';
            if (link.request_log && validId(link.request_log)) return ` <a href="${escape(build('requests', {record:link.request_log, payload:'request'}))}">open</a>`;
            return ` <button type="button" class="slv-step-link" data-step-link="${escape(JSON.stringify(link))}">show</button>`;
        };
        const add = (role, html, extra = '') => {
            log.querySelector('.slv-assist-intro')?.remove();
            const node = document.createElement('div');
            node.className = `slv-msg-${role}`;
            node.innerHTML = html + extra;
            log.appendChild(node);
            log.scrollTop = log.scrollHeight;
            return node;
        };
        const renderPins = () => {
            pins.hidden = pinned.length === 0;
            pins.innerHTML = pinned.length ? `<span class="slv-pins-label">${plural(pinned.length, 'line', 'lines')} attached</span>` + pinned.map((text, index) =>
                `<span class="slv-pin" title="${escape(text)}"><span>${escape(text.split('\n')[0].slice(0, 70))}</span><button type="button" data-unpin="${index}" aria-label="Remove attached line">&#10005;</button></span>`).join('') : '';
        };
        const pin = text => {
            const clean = String(text).slice(0, MAX_PIN_CHARS);
            if (!pinned.includes(clean)) pinned = [...pinned, clean].slice(-MAX_PINS);
            renderPins();
        };
        const readStatus = async () => {
            if (statusRead) return;
            statusRead = true;
            try {
                const response = await fetch(url, {cache:'no-store', headers:{Accept:'application/json'}});
                const data = await response.json();
                if (data && data.available && data.connector) {
                    const showModel = data.connector.model && data.connector.model !== data.connector.label;
                    model.textContent = `Answers with ${showModel ? `${data.connector.label} · ${data.connector.model}` : data.connector.label}`;
                    model.title = 'The background model set in Models. Change it there.';
                } else {
                    model.innerHTML = `No model set. <a href="${escape(configUrl)}">Choose a background model</a>`;
                }
            } catch { statusRead = false; model.textContent = ''; }
        };
        // The shell's banner sits in a higher stacking context, so the drawer starts below the scrolling frame's top edge.
        // It is measured with the drawer out of the way: whatever covers the top of the window is the banner. The drawer
        // also starts no higher than the page header bar, so it never covers the Control Panel tab row.
        const place = () => {
            const wasHidden = panel.hidden;
            panel.hidden = true;
            const cover = document.elementFromPoint(Math.round(window.innerWidth / 2), 1);
            panel.hidden = wasHidden;
            const banner = cover && !root.contains(cover) ? cover.closest('header, nav, .container-fluid') ?? cover : null;
            const head = root.querySelector('.chim-page-head');
            const below = Math.max(banner ? banner.getBoundingClientRect().bottom : 0, head ? head.getBoundingClientRect().top : 0);
            const top = Math.max(0, Math.min(Math.round(below), Math.round(window.innerHeight / 3)));
            const gap = window.innerWidth <= 600 ? 0 : 12;
            panel.style.top = `${top + gap}px`;
        };
        window.addEventListener('resize', () => { if (!panel.hidden) place(); }, {passive:true});
        const open = () => {
            place();
            panel.hidden = false;
            opener.setAttribute('aria-expanded', 'true');
            view.classList.add('has-assist');
            readStatus();
            input.focus();
        };
        const close = () => {
            panel.hidden = true;
            opener.setAttribute('aria-expanded', 'false');
            view.classList.remove('has-assist');
            opener.focus();
        };
        const busy = on => {
            send.disabled = on;
            stop.hidden = !on;
            input.disabled = on;
            panel.setAttribute('aria-busy', String(on));
        };
        const FAIL = {
            no_connector: `No background model is set, so the assistant cannot run. <a href="${escape(configUrl)}">Choose one in Models</a>.`,
            busy: 'Another question is still being answered. Try again in a moment.',
            assistant_unavailable: 'The model could not be reached or failed. Check the model in Models and the LLM request in Request Logs.',
            json_required: 'The request could not be sent.',
            too_large: 'That question is too long.',
        };
        const ask = async question => {
            const text = question.trim();
            if (!text || controller) return;
            const sentPins = pinned.slice();
            add('user', escape(text) + (sentPins.length ? `<span class="slv-msg-meta">${plural(sentPins.length, 'attached line', 'attached lines')}</span>` : ''));
            const waiting = add('assistant', '<span class="slv-thinking">Reading the logs…</span>');
            input.value = '';
            pinned = [];
            renderPins();
            busy(true);
            controller = new AbortController();
            try {
                const response = await fetch(url, {method:'POST', cache:'no-store', signal:controller.signal,
                    headers:{'Content-Type':'application/json', Accept:'application/json'},
                    body:JSON.stringify({question:text, history:history.slice(-8), pinned:sentPins, source:tracing() ? 'server' : state.source})});
                const data = await response.json().catch(() => null);
                if (!response.ok || !data || typeof data.answer !== 'string') {
                    const code = data && typeof data.error === 'string' ? data.error : '';
                    const detail = data && typeof data.message === 'string' ? escape(data.message) : '';
                    waiting.className = 'slv-msg-error';
                    waiting.innerHTML = FAIL[code] ?? (detail || `The assistant could not answer (HTTP ${response.status}).`);
                    return;
                }
                const steps = Array.isArray(data.steps) ? data.steps.filter(step => step && typeof step.summary === 'string').slice(0, 12) : [];
                const checked = steps.length ? `<details class="slv-steps"><summary>Checked ${plural(steps.length, 'source', 'sources')}</summary><ul>${steps.map(step =>
                    `<li>${escape(step.summary)}${stepLink(step.link && typeof step.link === 'object' ? step.link : null)}</li>`).join('')}</ul></details>` : '';
                waiting.innerHTML = `<div class="slv-answer">${format(data.answer)}</div>${checked}<button type="button" class="slv-copy slv-answer-copy" data-copy-answer>Copy</button>`;
                waiting.dataset.answer = data.answer;
                history = [...history, {role:'user', text}, {role:'assistant', text:data.answer.slice(0, 3000)}].slice(-8);
            } catch (error) {
                waiting.className = 'slv-msg-error';
                waiting.textContent = error.name === 'AbortError' ? 'Stopped. The server may still finish this question in the background.' : 'The server could not be reached.';
            } finally {
                controller = null;
                busy(false);
                input.focus();
                log.scrollTop = log.scrollHeight;
            }
        };
        opener.addEventListener('click', () => (panel.hidden ? open() : close()));
        $('[data-assist-close]').addEventListener('click', close);
        panel.addEventListener('keydown', event => { if (event.key === 'Escape') { event.stopPropagation(); close(); } });
        form.addEventListener('submit', event => { event.preventDefault(); ask(input.value); });
        input.addEventListener('keydown', event => { if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) { event.preventDefault(); ask(input.value); } });
        stop.addEventListener('click', () => controller?.abort());
        $('[data-assist-new]').addEventListener('click', () => {
            if (controller) return;
            history = [];
            pinned = [];
            renderPins();
            log.innerHTML = '<div class="slv-assist-intro"><p>New conversation. Ask what is wrong.</p></div>';
            input.focus();
        });
        panel.addEventListener('click', event => {
            const prompt = event.target.closest('[data-prompt]');
            if (prompt) { ask(prompt.dataset.prompt); return; }
            if (event.target.closest('[data-explain]')) {
                const errors = groups().filter(group => !group.item.gap && group.item.severity === 'error').slice(0, MAX_PINS);
                const warnings = errors.length ? [] : groups().filter(group => !group.item.gap && group.item.severity === 'warn').slice(0, MAX_PINS);
                [...errors, ...warnings].forEach(group => pin(entryText(group.item, group.count)));
                ask(errors.length || warnings.length ? 'Explain these errors from the log I am viewing and tell me how to fix them.' : 'There are no errors in view. Check the main logs for anything wrong.');
                return;
            }
            const unpin = event.target.closest('[data-unpin]');
            if (unpin) { pinned.splice(Number(unpin.dataset.unpin), 1); renderPins(); return; }
            const copyAnswer = event.target.closest('[data-copy-answer]');
            if (copyAnswer) {
                copyText(copyAnswer.closest('[data-answer]')?.dataset.answer ?? '').then(ok => { copyAnswer.textContent = ok ? 'Copied' : 'Copy failed'; });
                return;
            }
            const stepButton = event.target.closest('[data-step-link]');
            if (stepButton) {
                let link = {};
                try { link = JSON.parse(stepButton.dataset.stepLink); } catch { link = {}; }
                if (typeof link.id === 'string' && CORRELATION.test(link.id)) { state.id = link.id; state.q = ''; }
                else {
                    state.id = '';
                    if (typeof link.source === 'string' && sources.some(source => source.id === link.source)) state.source = link.source;
                    const levels = typeof link.level === 'string' ? link.level.split(',').filter(level => SEVERITIES.includes(level)) : [];
                    state.levels = new Set(levels.length ? levels : SEVERITIES);
                    state.q = typeof link.q === 'string' && SEARCH.test(link.q) ? link.q : '';
                }
                syncControls();
                reload();
            }
        });
        return {pin, open};
    })();

    // ---- start -----------------------------------------------------------------------------------------------------
    const discovery = new AbortController();
    window.addEventListener('pagehide', event => { if (!event.persisted) { disposed = true; discovery.abort(); controller?.abort(); clearTimeout(liveTimer); } });
    document.addEventListener('visibilitychange', () => { if (!document.hidden && live) scheduleLive(); });

    const start = found => {
        sources = found;
        const option = source => `<option value="${escape(source.id)}">${escape(source.label)}${source.filename ? ` — ${escape(source.filename)}` : ''}</option>`;
        const journal = sources.filter(source => !RUNTIME_SOURCES.includes(source.id));
        const runtime = sources.filter(source => RUNTIME_SOURCES.includes(source.id));
        sourceSelect.innerHTML = `<option value="all">All logs (one timeline)</option><optgroup label="CHIM journal">${journal.map(option).join('')}</optgroup>${runtime.length ? `<optgroup label="Web server and PHP">${runtime.map(option).join('')}</optgroup>` : ''}`;
        const ids = ['all', ...sources.map(source => source.id)];
        const wanted = address.get('source');
        const pick = [wanted, SOURCE_ALIASES[wanted], pref(PREFS.source, ''), 'all'].find(id => id && ids.includes(id)) ?? 'all';
        const logs = (address.get('logs') ?? '').split(',').filter(id => MIX_SOURCES.includes(id));
        if (logs.length) state.mix = new Set(logs);
        state.source = pick;
        const levels = (address.get('level') ?? '').split(',').filter(level => SEVERITIES.includes(level));
        if (levels.length) state.levels = new Set(levels);
        const range = address.get('range') ?? '';
        if (RANGES.some(([value]) => value === range)) state.range = range;
        const q = (address.get('q') ?? '').trim();
        if (q && SEARCH.test(q)) state.q = q;
        const linked = (address.get('id') ?? '').trim();
        if (linked && CORRELATION.test(linked)) { state.id = linked; state.q = ''; }
        syncControls();
        reload();
    };
    discover(discovery.signal).then(found => {
        if (disposed) return;
        start(found ?? BUILTIN_SOURCES.map(id => ({id, label:SOURCE_NAMES[id], filename:SOURCE_FILES[id] ?? ''})));
        if (!found) status.textContent = 'The log list could not be read, so the standard logs are shown.';
    }).catch(() => { /* aborted on page exit */ });
})();
