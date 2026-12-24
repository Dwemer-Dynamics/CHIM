/**
 * Active quests: asks the server which quests the save loaded in Skyrim tracks (GET `${apiRoot}/quests/active`) and
 * shows them with their journal objectives. Read-only and never stored; Refresh asks the game again.
 *
 * Two places use it:
 *   Home (home.twig)    a compact card: the first few quests with their first objective, and a link to the rest.
 *   Player (app.js)     the full list: every tracked quest, all its objectives, its quest ID and plugin.
 *
 * window.ChimActiveQuests.mount(container, options) draws into the container and returns nothing;
 * unmount() stops a read in flight and empties the last container. Options:
 *   apiRoot      required: the API root (data-api-root)
 *   uiBase       the UI base path, for links
 *   compact      true for the Home card
 *   limit        compact only: how many quests to show (default 3)
 *   historical   true when the page shows a playthrough other than the loaded one: no read, only a note
 *   headingLevel the heading tag for the full panel (default h2); compact draws no heading of its own
 *
 * Game and server text is only ever set as textContent, and each failure code has fixed wording here.
 */
(() => {
    'use strict';
    const TIMEOUT_MS = 15000;
    const FORM_ID = /^00(?!000000$)[0-9A-F]{6}$/;
    const REASONS = {
        no_active_session: 'No save is loaded in Skyrim.',
        not_connected: 'Skyrim is not connected.',
        session_changed: 'The loaded save changed during the read.',
        timeout: 'The game did not answer in time.',
        unsupported: 'The installed CHIM mod cannot report quests.',
        game_error: 'The game could not read the journal.',
        invalid_reply: 'The game sent an answer that could not be used.',
    };
    // The game is simply not running a save yet: a normal state, not a failure.
    const WAITING = new Set(['no_active_session', 'not_connected']);
    let current = null;
    let mounts = 0;

    const element = (tag, text, className) => {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        if (className) node.className = className;
        return node;
    };

    const nonEmpty = value => typeof value === 'string' && value.trim() !== '';

    // Accepts only the documented answer shape; anything else counts as unavailable rather than as an empty list.
    const validAnswer = data => {
        if (!data || typeof data !== 'object' || Array.isArray(data)) return false;
        if (typeof data.checked_at !== 'string' || Number.isNaN(new Date(data.checked_at).getTime())) return false;
        if (typeof data.complete !== 'boolean' || !Array.isArray(data.quests)) return false;
        return data.quests.every(quest => quest && typeof quest === 'object'
            && nonEmpty(quest.plugin)
            && typeof quest.form_id === 'string' && FORM_ID.test(quest.form_id)
            && nonEmpty(quest.name)
            && Array.isArray(quest.objectives) && quest.objectives.length > 0 && quest.objectives.every(nonEmpty));
    };

    const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;

    const playerHref = uiBase => `${uiBase}/configuration?tab=player#active-quests`;

    // The moment the game was asked, in the browser's own time with the exact UTC value in the tooltip.
    const asOf = iso => {
        const line = element('p', 'As of ', 'muted active-quests-asof');
        const when = new Date(iso);
        const time = element('time', when.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + when.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}));
        time.dateTime = iso;
        time.title = `${iso} (UTC)`;
        line.append(time);
        return line;
    };

    // One quest: its name, then (full) quest ID and plugin, then its objectives (compact: the first one only).
    const questItem = (quest, compact) => {
        const name = quest.name.trim();
        const item = element('li', undefined, 'active-quests-item');
        const title = element('p', undefined, 'active-quests-name');
        title.append(element('strong', name));
        if (!compact) {
            const id = element('span', undefined, 'active-quests-id');
            id.append(element('code', quest.form_id), document.createTextNode(' '), element('small', quest.plugin));
            title.append(document.createTextNode(' '), id);
        }
        item.append(title);
        const objectives = compact ? quest.objectives.slice(0, 1) : quest.objectives;
        const list = element('ul', undefined, 'active-quests-objectives');
        list.setAttribute('aria-label', `Objectives of ${name}`);
        for (const objective of objectives) list.append(element('li', objective.trim()));
        item.append(list);
        if (compact && quest.objectives.length > 1) {
            item.append(element('p', `+${plural(quest.objectives.length - 1, 'more objective')}`, 'muted active-quests-more-objectives'));
        }
        return item;
    };

    const draw = (state, data) => {
        const {view, compact, limit, uiBase} = state;
        const count = data.quests.length;
        view.results.replaceChildren();
        view.status.className = 'muted';
        view.status.setAttribute('role', 'status');
        if (!data.complete) {
            view.status.className = 'error';
            view.status.textContent = count === 0
                ? 'The journal read was incomplete. No tracked quest could be confirmed.'
                : `The journal read was incomplete. Showing ${plural(count, 'tracked quest')}. Others may be missing.`;
        } else {
            view.status.textContent = count === 0 ? 'No tracked quests with visible objectives.' : `${plural(count, 'tracked quest')}.`;
        }
        if (count === 0) {
            view.results.append(asOf(data.checked_at));
            return;
        }
        const shown = compact ? data.quests.slice(0, limit) : data.quests;
        const list = element('ul', undefined, 'active-quests-list');
        list.setAttribute('aria-label', 'Tracked quests');
        for (const quest of shown) list.append(questItem(quest, compact));
        view.results.append(list, asOf(data.checked_at));
        if (compact) {
            const more = element('a', count > shown.length ? `${plural(count - shown.length, 'more quest')} on the Player page` : 'Objectives and quest IDs on the Player page', 'hd-link active-quests-more');
            more.href = playerHref(uiBase);
            view.results.append(more);
        }
    };

    // No list is available. Waiting for the game is a quiet status; a real failure is an alert and the button says Retry.
    const unavailable = (state, message, waiting = false) => {
        const {view} = state;
        view.results.replaceChildren();
        if (waiting) {
            view.status.className = 'muted';
            view.status.setAttribute('role', 'status');
            view.status.textContent = `${message} Load a save in Skyrim, then press Refresh.`;
            return;
        }
        view.status.className = 'error';
        view.status.setAttribute('role', 'alert');
        view.status.textContent = `Active quests are unavailable. ${message}`;
        view.refresh.textContent = 'Retry';
    };

    // Maps a non-200 answer to fixed wording; the body is read only for the documented reason code.
    const failure = async response => {
        if (response.status === 403) return {message: 'This browser is not allowed to read quests.'};
        if (response.status === 503) {
            const data = await response.json().catch(() => null);
            const code = data && typeof data.code === 'string' ? data.code : '';
            if (Object.hasOwn(REASONS, code)) return {message: REASONS[code], waiting: WAITING.has(code)};
        }
        return {message: 'The server could not read quests.'};
    };

    // Asks the server once. Old rows are cleared first and any earlier read of this mount is cancelled.
    const load = async state => {
        if (state.controller) state.controller.abort();
        const controller = new AbortController();
        state.controller = controller;
        const {view} = state;
        const timer = setTimeout(() => controller.abort('timeout'), TIMEOUT_MS);
        view.results.replaceChildren();
        view.status.className = 'muted';
        view.status.setAttribute('role', 'status');
        view.status.textContent = 'Reading the journal…';
        view.refresh.textContent = 'Refresh';
        view.refresh.setAttribute('aria-disabled', 'true');
        view.results.setAttribute('aria-busy', 'true');
        const stale = () => current !== state || state.controller !== controller;
        try {
            const response = await fetch(state.apiRoot + '/quests/active', {signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}});
            if (response.status !== 200) {
                const reason = await failure(response);
                if (!stale()) unavailable(state, reason.message, reason.waiting);
                return;
            }
            const data = await response.json().catch(() => null);
            if (stale()) return;
            if (!validAnswer(data)) {
                unavailable(state, 'The server sent an answer that could not be used.');
                return;
            }
            draw(state, data);
        } catch (error) {
            if (stale()) return;
            if (controller.signal.aborted && controller.signal.reason !== 'timeout') return;
            unavailable(state, controller.signal.reason === 'timeout' ? REASONS.timeout : 'The server could not be reached.');
        } finally {
            clearTimeout(timer);
            if (state.controller === controller) {
                state.controller = null;
                view.refresh.removeAttribute('aria-disabled');
                view.results.removeAttribute('aria-busy');
            }
        }
    };

    const unmount = () => {
        const state = current;
        if (!state) return;
        current = null;
        if (state.controller) state.controller.abort();
        if (state.container.isConnected) state.container.replaceChildren();
    };

    // What the journal read cannot show; the old Active Quests page listed the same.
    const limitsNote = uiBase => {
        const details = element('details', undefined, 'active-quests-limits');
        details.append(element('summary', 'What the journal read does not include'));
        const list = element('ul');
        const line = (label, text) => {
            const item = element('li');
            item.append(element('strong', label), document.createTextNode(`: ${text}`));
            return item;
        };
        list.append(
            line('Untracked quests', 'only quests the journal marks as tracked (active) are listed.'),
            line('Briefing, stages and quest data', 'the game reports the quest name, plugin, quest ID and visible objectives only.'),
            line('Earlier saves or other playthroughs', 'the journal is read live from the loaded save; no quest snapshot is stored per playthrough.'),
        );
        const chim = line('AI-authored CHIM quests', 'these are not Skyrim journal quests. Their progress is in ');
        const link = element('a', 'AI Quests');
        link.href = `${uiBase}/?section=roleplay&tab=questgen`;
        chim.append(link, document.createTextNode('.'));
        list.append(chim);
        details.append(list);
        return details;
    };

    const mount = (container, {apiRoot, uiBase = '', compact = false, limit = 3, historical = false, headingLevel = 'h2'} = {}) => {
        // Home and Player never show two lists at once, so one mount at a time is enough.
        unmount();
        if (!container) return;
        const id = `active-quests-${++mounts}`;
        container.replaceChildren();
        let host = container;
        if (!compact) {
            host = element('section', undefined, 'panel active-quests active-quests-full');
            host.id = 'active-quests';
            host.setAttribute('aria-labelledby', `${id}-title`);
            const heading = element(headingLevel, 'Active quests');
            heading.id = `${id}-title`;
            host.append(heading, element('p', 'The quests the save loaded in Skyrim tracks, with the objectives its journal shows. Read live from the game and never stored.', 'muted player-card-note'));
            container.append(host);
        } else {
            host.classList.add('active-quests', 'active-quests-compact');
        }
        if (historical) {
            const note = element('p', 'The journal is read from the loaded save only, so this playthrough has no quest list. ', 'muted');
            const link = element('a', 'Open the loaded playthrough');
            link.href = playerHref(uiBase);
            note.append(link);
            host.append(note);
            if (!compact) host.append(limitsNote(uiBase));
            return;
        }
        if (!nonEmpty(apiRoot)) {
            host.append(element('p', 'This page did not receive its API address. Reload the page.', 'error'));
            return;
        }
        const toolbar = element('div', undefined, 'active-quests-toolbar');
        const refresh = element('button', 'Refresh', compact ? 'home-textbutton' : 'secondary');
        refresh.type = 'button';
        const status = element('span', 'Reading the journal…', 'muted');
        status.setAttribute('role', 'status');
        const results = element('div', undefined, 'active-quests-results');
        results.id = `${id}-results`;
        refresh.setAttribute('aria-controls', results.id);
        toolbar.append(status, refresh);
        host.append(toolbar, results);
        if (!compact) host.append(limitsNote(uiBase));
        const state = {container, apiRoot, uiBase, compact, limit: Math.max(1, Number(limit) || 3), controller: null, view: {refresh, status, results}};
        current = state;
        refresh.addEventListener('click', () => {
            if (refresh.getAttribute('aria-disabled') === 'true') return;
            load(state);
        });
        load(state);
    };

    // Leaving the page drops the rows, so Back never restores an outdated snapshot; returning reads again.
    window.addEventListener('pagehide', () => {
        if (!current) return;
        if (current.controller) current.controller.abort();
        current.controller = null;
        current.view.results.replaceChildren();
        current.view.status.textContent = 'Reading the journal…';
    });
    window.addEventListener('pageshow', event => { if (event.persisted && current) load(current); });

    window.ChimActiveQuests = {mount, unmount};
})();
