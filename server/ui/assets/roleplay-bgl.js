/** Background Life: a map of the roster NPCs over the location catalog, with a side panel for the roster, one NPC (Run now, Inception, Re-send, Release, its recent entries) or one place; and the History of what the NPCs thought, wrote, sent and traded. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.roleplay-page'), content = document.querySelector('#roleplay-content');
    const params = new URLSearchParams(window.location.search);
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const validCharacter = value => /^[1-9][0-9]{0,9}$/.test(value) && Number(value) <= 2147483647;
    const STAY_WORDS = {sleep: 'sleeping at', eat: 'eating at', work: 'working at', socialize: 'with others at', relax: 'staying at'};
    const KINDS = {thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move', conversation: 'Conversation', encounter: 'Encounter', inception: 'Inception'};
    const INCEPTION_STATES = {pending: 'waiting for the next run', done: 'followed', cancelled: 'replaced before a run'};
    // What wrote a diary entry (core_npc_diary.source), with the labels the diary book uses.
    const DIARY_SOURCES = {requested: 'Asked by you', after_wait: 'After a wait', after_sleep: 'After sleep', background_life: 'Background Life'};
    // On this page a Background Life entry needs no badge saying so; only the other sources are marked.
    const diarySource = entry => entry.kind === 'diary' && entry.source !== 'background_life' && Object.hasOwn(DIARY_SOURCES, entry.source)
        ? ` <span class="bgl-diary-src" data-source="${escape(entry.source)}">${DIARY_SOURCES[entry.source]}</span>` : '';
    // A letter's progress (letter_status in the journal); any other value shows its delivery column as before.
    const LETTER_STATUS = {awaiting_courier: 'waiting for the courier', in_transit: 'with the courier', received: 'received', answered: 'answered', stored: 'stored', queued: 'with the courier', delivered: 'delivered', read: 'read by the player'};
    const STATES = {travel: 'Travelling', stay: 'Kept by Background Life', own: 'Own routine'};
    // Tags every house or settlement carries, left off the place chips.
    const QUIET_TAGS = ['dwelling', 'habitation', 'habitation has inn'];
    // BglManager::MAX_INCEPTION.
    const INCEPTION_MAX = 500;
    const RUN_ERRORS = {
        no_playthrough: 'There is no active playthrough. Load a save in the game first.',
        not_on_roster: 'This NPC is no longer on the Background Life roster.',
        no_game_time: 'The playthrough has no game time yet. Play a little and try again.',
        invalid_origin: 'Run now must be sent from this page.',
        no_actor: 'The game has not reported this NPC yet.',
        not_driven: 'This NPC has no travel or stay to resend or release.',
        game_unavailable: 'The game is not answering. Load the save and try again.',
        busy: 'The bgl-track worker is reading positions right now. Try again in a few seconds.',
        stale: 'A save or load happened during the read. Refresh again.',
    };
    const controller = new AbortController();
    window.addEventListener('pagehide', event => { if (!event.persisted) controller.abort(); });

    // The map is the page itself; bgl_tab=history (or a character, type or search filter) opens the History.
    const pageUrl = (character, filters = {}, bglTab = 'history') => root.dataset.uiBase + '/?' + new URLSearchParams({section: 'roleplay', tab: 'backgroundlife', ...(bglTab === 'map' ? {} : {bgl_tab: bglTab}), ...(character ? {character} : {}), ...filters});
    const LIMIT = 100;
    // A request that never got an answer may still have run, so the next step is a fresh read, not a second command.
    const UNKNOWN = 'No answer from the server, so the outcome is unknown. Refresh to see the current state before trying again.';
    const when = clock => clock ? `${escape(clock.date)}, ${escape(clock.time)}` : '';
    // When the entry was written, in the browser's own time zone, next to the in-game date.
    const local = iso => {
        const date = iso ? new Date(iso) : null;
        return date && !Number.isNaN(date.getTime())
            ? ` · <time datetime="${escape(iso)}" title="Local time">${escape(date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}))}</time>` : '';
    };
    // What Background Life has the NPC do now: travelling, kept somewhere, or on its own packages.
    const stateOf = npc => !npc.drive ? 'own' : npc.drive.action === 'travel' ? 'travel' : 'stay';
    const doing = npc => npc.drive ? `${npc.drive.action === 'travel' ? (npc.drive.home ? 'going home to' : 'travelling to') : (STAY_WORDS[npc.drive.intent] || 'staying at')} ${npc.drive.place || '?'}${npc.drive.status === 'proposed' ? ' (sending)' : ''}` : 'on its own routine';
    // Why an NPC has no pin, or '' when it has one.
    const offMap = npc => {
        if (npc.seen === null) return 'no position yet';
        if (!npc.map) return 'no map position';
        if (npc.map.map_id === state.mapId) return '';
        const other = state.maps.find(m => m.id === npc.map.map_id);
        return other ? `on ${other.name}` : 'in a worldspace without a map';
    };

    const post = async (path, marker, body) => {
        const response = await fetch(root.dataset.apiRoot + path, {
            method: 'POST', signal: controller.signal, cache: 'no-store',
            headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-Chim-Request': marker},
            body: JSON.stringify(body),
        }).catch(error => { if (!controller.signal.aborted) error.message = UNKNOWN; throw error; });
        return {status: response.status, data: await response.json().catch(() => ({}))};
    };

    // ---------------------------------------------------------------- History (bgl_tab=history, or a character, type or search)
    const activity = entry => `<span class="bgl-kind bgl-${escape(entry.kind)}${(entry.kind === 'deal' && ['refused', 'failed', 'uncertain'].includes(entry.status)) || (entry.kind === 'move' && ['rejected', 'failed'].includes(entry.status)) ? ' bgl-refused' : ''}">${escape(KINDS[entry.kind] || entry.kind)}</span>${diarySource(entry)}`
        + (entry.kind === 'letter' ? ` <strong>${escape(entry.title)}</strong><br><small class="bgl-meta">${entry.character_id === null ? 'From the player · ' : ''}To ${entry.recipient_character_id === null ? 'the player' : escape(entry.recipient_name || '#' + entry.recipient_character_id)} · ${escape(LETTER_STATUS[entry.letter_status] || entry.delivery)}</small>` : '')
        + ((entry.kind === 'deal' || entry.kind === 'move') && entry.reason ? `<br><small class="bgl-meta">Reason: ${escape(entry.reason)}</small>` : '')
        + (entry.kind === 'inception' ? ` <small class="bgl-meta">Planted by the player · ${escape(INCEPTION_STATES[entry.status] || entry.status)}</small>` : '')
        + (entry.kind === 'conversation' ? ` <small class="bgl-meta">with ${escape(entry.partner_name)}${entry.occasion === 'trade' ? ' · after a deal' : ''}</small>` : '')
        + `<p class="bgl-text">${escape(entry.text)}</p>`
        // A conversation's lines, each with its speaker, under its summary.
        + (entry.kind === 'conversation' && Array.isArray(entry.lines) && entry.lines.length
            ? `<details class="bgl-conversation"><summary>Show the conversation (${entry.lines.length} lines)</summary><ul>${entry.lines.map(line => `<li><strong>${escape(line.speaker)}:</strong> ${escape(line.text)}</li>`).join('')}</ul></details>` : '');

    const renderHistory = async character => {
        const kind = Object.hasOwn(KINDS, params.get('kind') ?? '') ? params.get('kind') : '';
        const q = (params.get('q') ?? '').slice(0, 128);
        const query = new URLSearchParams({limit: String(LIMIT), ...(character ? {character_id: character} : {})});
        const response = await fetch(root.dataset.apiRoot + '/bgl/journal?' + query, {signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}});
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'Background Life could not be loaded.');
        const roster = Array.isArray(data.roster) ? data.roster : [], entries = Array.isArray(data.entries) ? data.entries : [];
        const chosen = roster.find(npc => String(npc.character_id) === character);
        // Type and text filters apply to the entries this read returned, never to older ones it left out.
        const needle = q.trim().toLocaleLowerCase();
        const shown = entries.filter(entry => (!kind || entry.kind === kind)
            && (!needle || [entry.text, entry.title, entry.name, entry.reason].some(value => typeof value === 'string' && value.toLocaleLowerCase().includes(needle))));
        const filtered = kind !== '' || needle !== '';
        content.innerHTML = `<p class="bgl-back"><a href="${escape(pageUrl(null, {}, 'map'))}">← Map</a></p>
            <section class="bgl-history" aria-labelledby="bgl-history-title"><div class="bgl-history-header"><h2 id="bgl-history-title">History${chosen ? ` of ${escape(chosen.name)}` : character ? ` of NPC #${escape(character)}` : ''}</h2>
                <p class="bgl-history-status">${filtered ? `${shown.length} of ` : ''}${entries.length} newest entries${entries.length >= LIMIT ? ` (at most ${LIMIT} are loaded)` : ''}${filtered ? ' match the filters' : ''}</p></div>
            <form class="bgl-history-toolbar bgl-filters" method="get" action="${escape(root.dataset.uiBase + '/')}" aria-label="History filters"><input type="hidden" name="section" value="roleplay"><input type="hidden" name="tab" value="backgroundlife"><input type="hidden" name="bgl_tab" value="history">
                <select name="character" aria-label="Filter by NPC"><option value="">All NPCs</option>${roster.map(npc => `<option value="${escape(npc.character_id)}"${String(npc.character_id) === character ? ' selected' : ''}>${escape(npc.name)}</option>`).join('')}${character && !chosen ? `<option value="${escape(character)}" selected>NPC #${escape(character)}</option>` : ''}</select>
                <select name="kind" aria-label="Filter by type"><option value="">All types</option>${Object.entries(KINDS).map(([value, label]) => `<option value="${value}"${value === kind ? ' selected' : ''}>${label}</option>`).join('')}</select>
                <input name="q" type="search" maxlength="128" value="${escape(q)}" placeholder="Search" aria-label="Search these entries">
                <button type="submit">Apply</button>${filtered || character ? `<a class="button" href="${escape(pageUrl(null))}">Clear filters</a>` : ''}</form>
            ${shown.length === 0 ? `<p class="activity-empty">${filtered && entries.length ? 'No loaded entry matches these filters.' : 'Nothing written yet.'}</p>`
                : `<div class="bgl-history-table-wrap" tabindex="0" role="region" aria-label="Background Life history"><table class="bgl-history-table"><thead><tr><th scope="col">Tamrielic Time</th><th scope="col">NPC</th><th scope="col">Activity</th></tr></thead><tbody>${shown.map(entry => `<tr><td>${entry.date ? `${escape(entry.date)}<br>${escape(entry.time)}` : '—'}<br><small class="muted">${local(entry.created_at).replace(/^ · /, '')}</small></td><td>${escape(entry.name || entry.recipient_name || 'Unknown')}</td><td>${activity(entry)}</td></tr>`).join('')}</tbody></table></div>`}</section>`;
    };

    // ---------------------------------------------------------------- Map and panel
    const state = {roster: [], entries: [], trips: [], tripsAsOf: null, tripsError: '', map: null, maps: [], mapId: null, selected: null, filter: 'all'};
    const summary = document.querySelector('[data-bgl-summary]');
    const refreshButton = document.querySelector('[data-refresh-positions]');
    // Refresh Positions needs at least one roster NPC; the tooltip says why it is off.
    const syncRefreshButton = () => {
        if (!refreshButton) return;
        refreshButton.disabled = state.roster.length === 0;
        refreshButton.title = refreshButton.disabled ? 'No NPC is on the roster yet' : "Ask the game for every roster NPC's position now";
    };
    const refreshStatus = document.querySelector('[data-refresh-status]');

    const npcOf = id => state.roster.find(npc => npc.character_id === id);
    const placeLink = id => {
        const name = state.map.nameOf(id);
        return name === null ? '' : `<button type="button" class="bgl-link" data-place="${id}">${escape(name)}</button>`;
    };
    // Where an NPC is, in words. While the map shows discovered places only, an undiscovered place is not named.
    const whereText = npc => {
        const reason = offMap(npc);
        if (reason) return npc.place ? `${npc.place} (not on the map: ${reason})` : `Not on the map: ${reason}`;
        if (npc.location_id !== null && !state.map.shownPlace(npc.location_id)) {
            const hold = state.map.holdOf(npc.location_id);
            return 'An undiscovered place' + (hold !== null ? ` in ${state.map.nameOf(hold)}` : '');
        }
        const town = npc.location_id !== null ? state.map.townOf(npc.location_id) : null;
        if (npc.place) return npc.place + (town !== null && town !== npc.location_id ? `, ${state.map.nameOf(town)}` : '') + (npc.map.interior ? ' (indoors)' : '');
        const hold = state.map.holdAt(npc.map.x, npc.map.y);
        return 'Outdoors' + (hold !== null ? ` in ${state.map.nameOf(hold)}` : '');
    };
    const pathLinks = id => {
        const hold = state.map.holdOf(id), town = state.map.townOf(id);
        return [hold !== null && hold !== id ? placeLink(hold) : '', town !== null && town !== id ? placeLink(town) : ''].filter(Boolean).join(' › ');
    };
    const npcRow = npc => `<li><button type="button" class="bgl-row${state.selected && state.selected.kind === 'npc' && state.selected.id === npc.character_id ? ' selected' : ''}" data-npc="${npc.character_id}">
            <span class="bgl-dot bgl-${stateOf(npc)}" aria-hidden="true"></span><span class="bgl-row-name">${escape(npc.name)}</span>
            <span class="bgl-row-where">${escape(whereText(npc))} · ${escape(doing(npc))}</span></button></li>`;
    const feed = (entries, withName) => entries.length === 0 ? '<p class="bgl-muted">Nothing written yet.</p>'
        : `<ul class="bgl-feed">${entries.map(entry => `<li><span class="bgl-feed-kind">${escape(KINDS[entry.kind] || entry.kind)}</span>${diarySource(entry)} ${withName && entry.character_id ? `<button type="button" class="bgl-link" data-npc="${escape(entry.character_id)}">${escape(entry.name)}</button>: ` : ''}${escape(String(entry.kind === 'letter' && entry.title ? entry.title : entry.text ?? '').slice(0, 220))} <span class="bgl-muted">${when(entry)}</span></li>`).join('')}</ul>`;

    const rosterPanel = () => {
        const list = state.roster.filter(npc => state.filter === 'all' || stateOf(npc) === state.filter);
        const filters = [['all', 'All'], ['travel', 'Travelling'], ['stay', 'Kept'], ['own', 'Own routine']];
        return `<h2>Roster</h2>
            ${state.roster.length === 0 ? '<p class="bgl-muted">No NPC is on the Background Life roster in this playthrough. An NPC joins when its own Background Life setting is on in the NPC editor.</p>'
                : `<div class="bgl-state-filter" role="group" aria-label="Show NPCs">${filters.map(([key, label]) => `<button type="button" data-filter="${key}" aria-pressed="${state.filter === key}">${label}</button>`).join('')}</div>
                <ul class="bgl-roster">${list.map(npcRow).join('') || '<li class="bgl-muted">No NPC matches.</li>'}</ul>`}
            ${tripsSection()}
            <h3>Recent</h3>${feed(state.entries.slice(0, 5), true)}
            <p><a href="${escape(pageUrl(null))}">All history →</a></p>
            <p class="bgl-muted bgl-panel-foot">Background Life settings are in <a href="${escape(root.dataset.uiBase + '/configuration?tab=settings&settings_tab=world')}">Settings → World &amp; Lore</a>.</p>`;
    };
    const npcPanel = npc => {
        const index = state.roster.indexOf(npc);
        const run = npc.last_run;
        const pkg = npc.package ? `${npc.package.editor_id || npc.package.procedure || 'Package'}${npc.package.bgl ? ' (Background Life)' : ''}` : '';
        const path = npc.location_id !== null && state.map.shownPlace(npc.location_id) ? pathLinks(npc.location_id) : '';
        return `<button type="button" class="bgl-link bgl-back-link" data-back>← Roster</button>
            <h2>${escape(npc.name)}</h2><span class="bgl-chip bgl-${stateOf(npc)}">${STATES[stateOf(npc)]}</span>
            <dl class="bgl-facts">
                <dt>Where</dt><dd>${escape(whereText(npc))}${path ? `<br><small>${path}</small>` : ''}</dd>
                <dt>Doing</dt><dd>${escape(doing(npc))}${pkg ? `<br><small class="bgl-muted">${escape(pkg)}</small>` : ''}</dd>
                <dt>Seen</dt><dd>${npc.seen ? `${when(npc.seen)}${npc.seen.near_player ? ' · near the player' : ''}` : 'No position yet'}</dd>
                <dt>Last run</dt><dd>${run === null ? 'Never' : `${run.status === 'done' ? (run.trigger === 'manual' ? 'Done (Run now)' : 'Done') : 'Invalid answer'}, ${when(run)}${run.error ? `<br><small>${escape(run.error)}</small>` : ''}`}</dd>
                <dt>Lives</dt><dd class="bgl-muted">${[npc.schedule, npc.control, npc.relation].map(escape).join(' · ')}${npc.economy && npc.economy !== 'off' ? ` · economy ${escape(npc.economy)}${npc.job && npc.job !== 'none' ? ` (${escape(npc.job)})` : ''}` : ''}${npc.trading_suspended ? '<br><span class="bgl-warn">Trading suspended (anomaly)</span>' : ''}</dd>
            </dl>
            <div class="bgl-actions"><button type="button" class="primary" data-run="${index}"${npc.run_pending ? ' disabled' : ''}>${npc.run_pending ? 'Queued' : 'Run now'}</button>
                <button type="button" data-thought-toggle aria-expanded="false" aria-controls="bgl-thought">Plant a thought…</button>
                ${npc.drive ? `<button type="button" data-drive="resend" data-index="${index}" title="Send the travel or stay to the game again and re-evaluate the package">Re-send</button><button type="button" class="danger" data-drive="release" data-index="${index}" title="Free the game slot and drop the travel or stay">Release…</button>` : ''}</div>
            <form id="bgl-thought" class="bgl-thought" data-inception="${index}" hidden><label for="bgl-thought-text">A thought ${escape(npc.name)} takes as its own. Its next run follows it.</label>
                <textarea id="bgl-thought-text" name="thought" rows="3" maxlength="${INCEPTION_MAX}" placeholder="I should go to Whiterun and sell the gems to Belethor."></textarea><button type="submit" class="primary">Plant and run</button></form>
            ${npc.inception ? `<p class="bgl-planted">Planted: “${escape(npc.inception)}”</p>` : ''}
            <p role="status" class="bgl-status" data-run-status></p>
            <h3>Recent</h3>${feed(state.entries.filter(entry => entry.character_id === npc.character_id).slice(0, 5), false)}
            <p><a href="${escape(pageUrl(String(npc.character_id)))}">All of ${escape(npc.name)}'s history →</a></p>`;
    };
    const placePanel = id => {
        const place = state.map.place(id);
        if (!place) return rosterPanel();
        const isHold = state.map.isHold(id);
        const here = state.roster.filter(npc => {
            if (npc.location_id === null) return isHold && npc.map && npc.map.map_id === state.mapId && state.map.holdAt(npc.map.x, npc.map.y) === id;
            return npc.location_id === id || state.map.townOf(npc.location_id) === id || (isHold && state.map.holdOf(npc.location_id) === id);
        });
        const children = state.map.childrenOf(id);
        const tags = place.labels.filter(tag => !QUIET_TAGS.includes(tag.toLowerCase()));
        return `<button type="button" class="bgl-link bgl-back-link" data-back>← Roster</button>
            <h2>${escape(state.map.nameOf(id))}</h2>${tags.length ? `<div>${tags.map(tag => `<span class="bgl-chip">${escape(tag)}</span>`).join('')}</div>` : ''}
            ${pathLinks(id) ? `<p class="bgl-muted">${pathLinks(id)}</p>` : ''}
            <h3>NPCs here</h3>${here.length ? `<ul class="bgl-roster">${here.map(npcRow).join('')}</ul>` : '<p class="bgl-muted">No roster NPC here now.</p>'}
            ${children.length ? `<h3>${isHold ? 'Towns' : 'Places'} (${children.length})</h3><ul class="bgl-places">${children.map(child => `<li>${placeLink(child)}</li>`).join('')}</ul>` : ''}`;
    };
    const groupPanel = ids => `<button type="button" class="bgl-link bgl-back-link" data-back>← Roster</button><h2>${ids.length} NPCs here</h2>
        <ul class="bgl-roster">${ids.map(npcOf).filter(Boolean).map(npcRow).join('')}</ul>`;

    // ---------------------------------------------------------------- Scheduled trips (GET /bgl/trips)
    const tripOf = id => state.trips.find(trip => trip.character_id === id);
    // A stop's name, or 'an undiscovered place' when the server left it out (the player has not found it, on any map).
    const stopName = (discovered, name) => !discovered ? 'an undiscovered place' : (name || 'an unknown place');
    // What the NPC is doing on this trip, in words, e.g. "on the way to Riverwood, arrives 2:00 PM".
    const tripText = trip => {
        const to = stopName(trip.to_discovered, trip.to);
        if (trip.phase === 'travel') return `on the way to ${to}, arrives ${trip.arrives.time}`;
        if (trip.phase === 'activity' && trip.meeting && trip.meeting.with === 'npc') return `meeting ${trip.meeting.partner || 'another NPC'} at ${to} until ${trip.ends.time}`;
        if (trip.phase === 'activity' && trip.meeting) return `waiting for you at ${to} until ${trip.ends.time}`;
        if (trip.phase === 'activity') return `${trip.kind === 'stay' ? 'staying at' : 'visiting'} ${to} until ${trip.ends.time}`;
        return `leaves for ${to} at ${trip.starts.time}`;
    };
    // A stop's point on this map, or null when it has none here or the map hides it.
    const stopPoint = id => {
        const place = Number.isInteger(id) && state.map.shownPlace(id) ? state.map.place(id) : null;
        return place && place.placed ? {x: place.x, y: place.y} : null;
    };
    // Where the trip's NPC is on this map: its roster pin, else its seen position (trip.at) drawn as a small trip pin.
    const tripAt = (trip, npc) => {
        if (npc && onThisMap(npc)) return {x: npc.map.x, y: npc.map.y};
        if (trip.at && trip.at.map_id === state.mapId) return {x: trip.at.x, y: trip.at.y, pin: true};
        return null;
    };
    const tripsForMap = () => state.trips.map(trip => {
        const npc = npcOf(trip.character_id);
        return {
            id: trip.character_id, name: trip.name, label: tripText(trip), phase: trip.phase, toId: trip.to_location_id,
            from: stopPoint(trip.from_location_id), to: stopPoint(trip.to_location_id), route: trip.route,
            at: tripAt(trip, npc),
        };
    });
    const asOf = () => state.tripsAsOf ? `As of ${escape(state.tripsAsOf.time)}, ${escape(state.tripsAsOf.date)}: the newest game time the server has seen.` : '';
    const tripRow = trip => `<li><button type="button" class="bgl-row${state.selected && state.selected.kind === 'trip' && state.selected.id === trip.character_id ? ' selected' : ''}" data-trip="${trip.character_id}">
            <span class="bgl-dot bgl-trip" aria-hidden="true"></span><span class="bgl-row-name">${escape(trip.name)}</span>
            <span class="bgl-row-where">${escape(trip.title)} · ${escape(tripText(trip))}</span></button></li>`;
    const tripsSection = () => {
        if (state.tripsError) return `<h3>Scheduled trips</h3><p class="bgl-muted">${escape(state.tripsError)}</p>`;
        if (!state.trips.length) return '';
        return `<h3>Scheduled trips</h3><ul class="bgl-roster">${state.trips.map(tripRow).join('')}</ul><p class="bgl-muted">${asOf()}</p>`;
    };
    // A meetup's other NPC: a link to that NPC's trip when it is listed, else the name.
    const meetingPartner = trip => {
        if (!trip.meeting || trip.meeting.with !== 'npc') return '';
        const name = escape(trip.meeting.partner || 'another NPC');
        const partner = Number.isInteger(trip.meeting.partner_id) ? tripOf(trip.meeting.partner_id) : null;
        return `<dt>Meeting</dt><dd>${partner ? `<button type="button" class="bgl-link" data-trip="${partner.character_id}">${name}</button>` : name}</dd>`;
    };
    const tripPanel = trip => {
        const npc = npcOf(trip.character_id);
        let route = 'Not worked out yet: the map shows a straight line';
        if (trip.here) route = 'Same town, no route needed';
        else if (trip.from_location_id === null) route = 'No stop before it';
        else if (!trip.to_discovered || !trip.from_discovered) route = 'Hidden: it touches an undiscovered place';
        else if (Array.isArray(trip.route)) route = 'Shown on the map (navmesh route)';
        return `<button type="button" class="bgl-link bgl-back-link" data-back>← Roster</button>
            <h2>${escape(trip.name)}</h2><span class="bgl-chip bgl-trip">${escape(trip.title)}</span>
            <dl class="bgl-facts">
                <dt>Now</dt><dd>${escape(tripText(trip))}${trip.status ? `<br><small class="bgl-muted">${escape(trip.status)}</small>` : ''}</dd>
                <dt>From</dt><dd>${trip.from_location_id === null ? 'No stop before it' : escape(stopName(trip.from_discovered, trip.from))}</dd>
                <dt>To</dt><dd>${escape(stopName(trip.to_discovered, trip.to))} (${trip.meeting ? 'meeting' : (trip.kind === 'stay' ? 'stay' : 'visit')})</dd>
                <dt>Leaves</dt><dd>${when(trip.starts)}</dd>
                <dt>Arrives</dt><dd>${when(trip.arrives)}</dd>
                <dt>Ends</dt><dd>${when(trip.ends)}</dd>
                <dt>Route</dt><dd>${route}</dd>
                ${trip.at ? `<dt>Seen</dt><dd>${when(trip.at)}</dd>` : ''}
                ${meetingPartner(trip)}
            </dl>
            <p class="bgl-muted">The stop before is where the schedule had the NPC, not a seen position. ${asOf()}</p>
            ${npc ? `<p><button type="button" class="bgl-link" data-npc="${npc.character_id}">${escape(npc.name)} on the roster →</button></p>` : ''}`;
    };

    const panel = () => content.querySelector('.bgl-panel');
    const renderPanel = () => {
        const s = state.selected;
        let html;
        if (s && s.kind === 'npc' && npcOf(s.id)) html = npcPanel(npcOf(s.id));
        else if (s && s.kind === 'group') html = groupPanel(s.ids);
        else if (s && s.kind === 'place') html = placePanel(s.id);
        else if (s && s.kind === 'trip' && tripOf(s.id)) html = tripPanel(tripOf(s.id));
        else html = rosterPanel();
        panel().innerHTML = html;
    };
    // quiet: the map chose it already, so only the panel follows.
    const select = (next, quiet) => {
        state.selected = next;
        if (!quiet) state.map.select(next);
        renderPanel();
    };

    const runNow = async (button, status, npc) => {
        button.disabled = true;
        status.textContent = 'Queuing…';
        try {
            const {status: code, data} = await post('/bgl/run', 'bgl-run', {character_id: npc.character_id});
            if (code !== 202) throw new Error(RUN_ERRORS[data.error] || data.error || 'Run now failed.');
            npc.run_pending = true;
            button.textContent = 'Queued';
            status.textContent = (data.created ? 'Queued.' : 'Already queued.') + ' The next bgl-life pass runs it.';
        } catch (error) {
            if (controller.signal.aborted) return;
            button.disabled = false;
            status.textContent = error.message;
        }
    };
    // Plants a thought in the NPC (inception) and queues a run now, so its next thought and action follow it.
    const plantThought = async (form, status, npc) => {
        const field = form.elements.thought, button = form.querySelector('button[type="submit"]');
        const thought = field.value.trim();
        if (thought === '') {
            status.textContent = 'Write the thought first.';
            field.focus();
            return;
        }
        button.disabled = true;
        status.textContent = 'Planting…';
        try {
            const {status: code, data} = await post('/bgl/inception', 'bgl-inception', {character_id: npc.character_id, thought});
            if (code !== 202) throw new Error(RUN_ERRORS[data.error] || data.error || 'Inception failed.');
            npc.inception = thought;
            npc.run_pending = true;
            renderPanel();
            const fresh = panel().querySelector('[data-run-status]');
            if (fresh) fresh.textContent = 'Thought planted. The next bgl-life pass runs the NPC with it.';
        } catch (error) {
            if (controller.signal.aborted) return;
            status.textContent = error.message;
            button.disabled = false;
        }
    };
    const driveCommand = async (button, status, npc, operation) => {
        // Release drops the NPC's travel or stay in the game at once, so it is confirmed first; Re-send only repeats it.
        if (operation === 'release' && !window.confirm(`Release ${npc.name || 'this NPC'}? The game drops its current travel or stay and the NPC goes back to its own packages.`)) {
            button.focus();
            return;
        }
        const buttons = panel().querySelectorAll('[data-drive]');
        for (const other of buttons) other.disabled = true;
        status.textContent = operation === 'resend' ? 'Sending to the game…' : 'Releasing…';
        try {
            const {status: code, data} = await post('/bgl/drive', 'bgl-drive', {character_id: npc.character_id, operation});
            if (code !== 200) throw new Error(RUN_ERRORS[data.error] || data.error || 'The command failed.');
            status.textContent = data.done === 'released' ? 'Released. The NPC is back on its own packages.' : 'Resent. The game re-evaluated its package.';
        } catch (error) {
            if (controller.signal.aborted) return;
            status.textContent = error.message;
        } finally {
            for (const other of buttons) other.disabled = false;
        }
    };

    const onThisMap = npc => Boolean(npc.map && npc.map.map_id === state.mapId);
    const npcsForMap = () => state.roster.map(npc => ({
        id: npc.character_id, name: npc.name, state: stateOf(npc), doing: doing(npc),
        x: onThisMap(npc) ? npc.map.x : null, y: onThisMap(npc) ? npc.map.y : null,
        locationId: onThisMap(npc) && Number.isInteger(npc.location_id) ? npc.location_id : null,
        route: onThisMap(npc) && npc.drive && Array.isArray(npc.drive.route) ? npc.drive.route : null,
    }));
    const renderSummary = () => {
        if (!summary) return;
        const count = key => state.roster.filter(npc => stateOf(npc) === key).length;
        summary.innerHTML = state.roster.length === 0 ? '' : `${state.roster.length} NPC${state.roster.length === 1 ? '' : 's'} · <span class="bgl-dot bgl-travel" title="Travelling"></span> ${count('travel')} <span class="bgl-dot bgl-stay" title="Kept by Background Life"></span> ${count('stay')} <span class="bgl-dot bgl-own" title="Own routine"></span> ${count('own')}`;
    };
    const readJournal = async () => {
        const response = await fetch(root.dataset.apiRoot + '/bgl/journal?limit=' + LIMIT, {signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}});
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'Background Life could not be loaded.');
        state.roster = Array.isArray(data.roster) ? data.roster : [];
        state.entries = Array.isArray(data.entries) ? data.entries : [];
    };

    // Reads the scheduled trips. A failure only empties the trips section; the map and roster still load.
    const readTrips = async () => {
        try {
            const data = await getJson('/bgl/trips', 'Scheduled trips could not be loaded.');
            state.trips = Array.isArray(data.trips) ? data.trips : [];
            state.tripsAsOf = data.as_of || null;
            state.tripsError = '';
        } catch (error) {
            if (controller.signal.aborted) throw error;
            state.trips = [];
            state.tripsAsOf = null;
            state.tripsError = error.message;
        }
    };
    const getJson = async (path, fallback) => {
        const response = await fetch(root.dataset.apiRoot + path, {signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}});
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || fallback);
        return data;
    };
    // Draws one map in place of the one shown; the panel and the roster stay.
    let mapRequest = 0;
    const showMap = async id => {
        const request = ++mapRequest;
        const mapData = await getJson('/bgl/map?map=' + encodeURIComponent(id), 'The map could not be loaded.');
        // A later pick won while this one loaded.
        if (request !== mapRequest) return;
        if (state.map) state.map.destroy();
        state.mapId = mapData.map && mapData.map.id ? mapData.map.id : id;
        state.map = window.ChimBglMap.create(content.querySelector('.bgl-map'), {
            map: mapData.map || null,
            maps: state.maps.map(m => ({id: m.id, name: m.name})),
            onMap: next => {
                select(null, true);
                showMap(next).catch(error => { if (!controller.signal.aborted && refreshStatus) refreshStatus.textContent = error.message; });
            },
            places: Array.isArray(mapData.places) ? mapData.places : [],
            terrain: Array.isArray(mapData.terrain) ? mapData.terrain : [],
            apiRoot: root.dataset.apiRoot,
            tileUrl: name => root.dataset.apiRoot + '/bgl/map-tile/' + encodeURIComponent(state.mapId) + '/' + encodeURIComponent(name),
            onSelect: (next, refreshOnly) => { if (refreshOnly) renderPanel(); else select(next, true); },
        });
        state.map.setNpcs(npcsForMap());
        state.map.setTrips(tripsForMap());
        renderPanel();
    };
    // Selecting an NPC on another map opens that map first, then the NPC.
    const followNpc = async id => {
        const npc = npcOf(id), target = npc && npc.map ? npc.map.map_id : null;
        if (target && target !== state.mapId && state.maps.some(m => m.id === target)) await showMap(target);
        select({kind: 'npc', id}, true);
        state.map.focusNpc(id, true);
    };

    const renderMap = async () => {
        const [mapList] = await Promise.all([getJson('/bgl/maps', 'The maps could not be listed.'), readJournal(), readTrips()]);
        state.maps = Array.isArray(mapList.maps) ? mapList.maps : [];
        // The map where most roster NPCs are, else Skyrim's.
        const counts = new Map();
        for (const npc of state.roster) if (npc.map && npc.map.map_id) counts.set(npc.map.map_id, (counts.get(npc.map.map_id) || 0) + 1);
        const first = [...state.maps].sort((a, b) => (counts.get(b.id) || 0) - (counts.get(a.id) || 0))[0];
        const start = first && (counts.get(first.id) || 0) > 0 ? first.id : 'skyrim';
        content.innerHTML = '<div class="bgl-board"><section class="bgl-map" aria-label="Background Life map"></section><aside class="bgl-panel" aria-label="Background Life details" aria-live="polite"></aside></div>';
        await showMap(start);
        renderSummary();
        syncRefreshButton();

        panel().addEventListener('click', event => {
            const target = event.target.closest('[data-npc],[data-trip],[data-place],[data-filter],[data-back],[data-thought-toggle],[data-run],[data-drive]');
            if (!target) return;
            if (target.dataset.trip) { const id = Number(target.dataset.trip); select({kind: 'trip', id}, true); state.map.focusTrip(id, true); return; }
            if (target.dataset.npc) {
                followNpc(Number(target.dataset.npc)).catch(error => { if (!controller.signal.aborted && refreshStatus) refreshStatus.textContent = error.message; });
                return;
            }
            if (target.dataset.place) { const id = Number(target.dataset.place); select({kind: 'place', id}, true); state.map.openPlace(id, true); return; }
            if (target.dataset.filter) { state.filter = target.dataset.filter; state.map.setFilter(state.filter); renderPanel(); return; }
            if (target.hasAttribute('data-back')) { select(null); return; }
            const status = panel().querySelector('[data-run-status]');
            if (target.hasAttribute('data-thought-toggle')) {
                const form = panel().querySelector('[data-inception]');
                form.hidden = !form.hidden;
                target.setAttribute('aria-expanded', String(!form.hidden));
                if (!form.hidden) form.elements.thought.focus();
                return;
            }
            if (target.dataset.run !== undefined) { runNow(target, status, state.roster[Number(target.dataset.run)]); return; }
            if (target.dataset.drive) driveCommand(target, status, state.roster[Number(target.dataset.index)], target.dataset.drive);
        });
        panel().addEventListener('submit', event => {
            const form = event.target.closest('[data-inception]');
            if (!form) return;
            event.preventDefault();
            plantThought(form, panel().querySelector('[data-run-status]'), state.roster[Number(form.dataset.inception)]);
        });
    };

    // Reads every roster NPC's position from the game now, then reads the roster again and moves the pins.
    const refreshPositions = async () => {
        refreshButton.disabled = true;
        refreshStatus.textContent = 'Asking the game…';
        try {
            const {status, data} = await post('/bgl/refresh', 'bgl-refresh', {});
            if (status !== 200) throw new Error(RUN_ERRORS[data.error] || data.error || 'Refresh positions failed.');
            await Promise.all([readJournal(), readTrips()]);
            state.map.setNpcs(npcsForMap());
            state.map.setTrips(tripsForMap());
            renderSummary();
            renderPanel();
            refreshStatus.textContent = `Updated ${data.stored} of ${data.asked}.` + (Array.isArray(data.missing) && data.missing.length ? ` The game sent nothing for ${data.missing.length}; they keep their older position.` : '');
        } catch (error) {
            if (controller.signal.aborted) return;
            refreshStatus.textContent = error.message;
        } finally {
            syncRefreshButton();
        }
    };

    const start = async () => {
        const rawCharacter = params.get('character');
        const character = rawCharacter === '' ? null : rawCharacter;
        if (character !== null && !validCharacter(character)) throw new Error('Invalid character ID.');
        const history = params.get('bgl_tab') === 'history' || character !== null || params.has('kind') || params.has('q');
        if (history) {
            for (const node of document.querySelectorAll('.bgl-head-actions')) node.hidden = true;
            await renderHistory(character);
            return;
        }
        if (refreshButton) refreshButton.addEventListener('click', refreshPositions);
        await renderMap();
    };

    start().catch(error => {
        if (controller.signal.aborted) return;
        const notice = document.createElement('p');
        notice.setAttribute('role', 'alert');
        notice.textContent = error.message;
        content.replaceChildren(notice);
    });
})();
