/**
 * Schedules and persistent tasks of one NPC in one chosen playthrough, on their own local editor APIs:
 * /edit/npc-schedules/{playthrough_id}/{character_id} (managers/ScheduleManager/README.md) and
 * /edit/npc-tasks (core/entities/NPC_TASKS.md). Nothing here is part of the NPC record form or its Save.
 * Every write names the exact playthrough and character and the revision it was based on; a lost answer
 * keeps the draft and holds the section until it is read again.
 */
(() => {
    'use strict';
    const UUID = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
    const DECIMAL = /^[1-9][0-9]{0,18}$/;
    const PAGE = 50;
    const NO_GAME_SCHEDULE = 'No game schedule known for this NPC.';
    let active = null;

    const el = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attrs)) {
            if (value === null || value === undefined || value === false) continue;
            if (key === 'class') node.className = value;
            else if (key === 'text') node.textContent = value;
            else if (key === 'hidden') node.hidden = true;
            else node.setAttribute(key, value === true ? '' : value);
        }
        node.append(...children.filter(child => child !== null && child !== undefined && child !== false));
        return node;
    };
    const clock = minute => String(Math.floor(minute / 60)).padStart(2, '0') + ':' + String(minute % 60).padStart(2, '0');
    const isInt = (value, min, max) => Number.isSafeInteger(value) && value >= min && value <= max;
    const codePoints = text => Array.from(text).length;
    // A fresh client-chosen task key; the same key is sent again when a creation is retried, so a replay creates nothing twice.
    const newTaskId = () => {
        if (typeof crypto?.randomUUID === 'function') return crypto.randomUUID().toLowerCase();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40; bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = [...bytes].map(byte => byte.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    };

    const mount = (container, {characterId, name, apiBase, editable}) => {
        unmount();
        if (!container || !isInt(characterId, 1, 2147483647) || typeof apiBase !== 'string') return null;
        const npcName = typeof name === 'string' && name.trim() ? name : `NPC #${characterId}`;
        const controllers = new Set();
        let alive = true, scope = null, generation = 0;
        const locationNames = new Map();

        // One JSON request; answers {status, body, ok} or {unknown: true} when no readable answer came back.
        const call = async (path, {method = 'GET', body, marker} = {}) => {
            const controller = new AbortController(); controllers.add(controller);
            try {
                const headers = {Accept: 'application/json'};
                if (body !== undefined) { headers['Content-Type'] = 'application/json'; headers['X-Chim-Request'] = marker; }
                const response = await fetch(apiBase + path, {method, cache: 'no-store', signal: controller.signal, headers, body: body === undefined ? undefined : JSON.stringify(body)});
                let data = null;
                try { data = await response.json(); } catch { data = null; }
                if (data === null || typeof data !== 'object' || Array.isArray(data)) return {unknown: true, status: response.status};
                return {status: response.status, ok: response.ok, body: data};
            } catch (error) {
                return {unknown: true, aborted: error?.name === 'AbortError'};
            } finally { controllers.delete(controller); }
        };
        const current = token => alive && container.isConnected && token === generation;

        const root = el('section', {class: 'npc-plans', 'aria-labelledby': 'npc-plans-title', 'aria-describedby': 'npc-plans-about'});
        root.append(
            el('h2', {id: 'npc-plans-title', class: 'visually-hidden', text: 'Schedules & Tasks'}),
            el('p', {id: 'npc-plans-about', class: 'visually-hidden', text: `Schedules and tasks of ${npcName} are kept per save. Each section reads and saves on its own; Save on the NPC form does not include them.`}),
        );
        // Playthrough scope: the active playthrough when the tab is first shown and one exists, named on screen; another
        // saved playthrough (paged list) or a typed UUID can be opened instead. Nothing is read before the tab is shown.
        const scopeName = el('span', {class: 'npc-plans-scope-name save-scope-chip', text: 'Save: not chosen'});
        const choices = el('details', {class: 'npc-plans-choices'}, el('summary', {text: 'Switch Save'}));
        const list = el('select', {'aria-label': 'Saves'}, el('option', {value: '', text: 'Choose a save'}));
        const previous = el('button', {type: 'button', class: 'secondary', text: 'Previous'});
        const next = el('button', {type: 'button', class: 'secondary', text: 'Next'});
        const range = el('span', {role: 'status', text: 'Open to load 50 saves.'});
        const idInput = el('input', {autocomplete: 'off', spellcheck: 'false', placeholder: 'Save ID'});
        const open = el('button', {type: 'button', text: 'Open Save'});
        const scopeStatus = el('span', {role: 'status', class: 'npc-plans-scope-status'});
        // The save ID box lives under Details: the list is the normal way to switch.
        const idDetails = el('details', {class: 'save-scope-details npc-plans-scope-id'}, el('summary', {text: 'Details'}),
            el('label', {}, 'Save ID', idInput), open);
        choices.append(el('label', {}, 'Saves', list), el('div', {class: 'pagination'}, previous, range, next), idDetails);
        root.append(el('div', {class: 'npc-plans-scope'}, scopeName, scopeStatus, choices));
        const sections = el('div', {class: 'npc-plans-sections'});
        root.append(sections);
        container.replaceChildren(root);

        let listOffset = 0, listTotal = 0, listed = false, listing = false;
        const listControls = () => { previous.disabled = listing || listOffset === 0; next.disabled = listing || listOffset + PAGE >= listTotal; list.disabled = listing; };
        const loadPlaythroughs = async requested => {
            if (listing || !alive) return;
            listing = true; listControls(); range.textContent = 'Loading saves…';
            const answer = await call('/playthrough?' + new URLSearchParams({limit: String(PAGE), offset: String(requested), order: 'playthrough_id'}));
            if (!alive) return;
            listing = false;
            const body = answer.body;
            const valid = answer.ok && Array.isArray(body.items) && Number.isSafeInteger(body.total) && body.total >= 0
                && body.items.every(item => item && UUID.test(item.playthrough_id) && typeof item.active === 'boolean');
            if (!valid) { range.textContent = 'Saves could not be listed. A typed save ID under Details still works.'; listControls(); return; }
            list.replaceChildren(el('option', {value: '', text: 'Choose a save'}),
                ...body.items.map(item => el('option', {value: item.playthrough_id, text: window.SaveLabel.full(item)})));
            listOffset = requested; listTotal = body.total; listed = true;
            range.textContent = body.total ? `${requested + 1}–${requested + body.items.length} of ${body.total}` : 'No saves yet.';
            const activeItem = body.items.find(item => item.active);
            if (activeItem && !idInput.value) { list.value = activeItem.playthrough_id; idInput.value = activeItem.playthrough_id; }
            listControls();
        };
        choices.addEventListener('toggle', () => { if (choices.open && !listed) loadPlaythroughs(0); });
        previous.addEventListener('click', () => loadPlaythroughs(Math.max(0, listOffset - PAGE)));
        next.addEventListener('click', () => loadPlaythroughs(listOffset + PAGE));
        list.addEventListener('change', () => { if (list.value) { idInput.value = list.value; openScope(); } });
        listControls();

        let schedules = null, tasks = null;
        const sectionsDirty = () => Boolean(schedules?.dirty() || tasks?.dirty());
        let opening = false;
        const openScope = async () => {
            if (opening || !alive) return;
            const selected = idInput.value.trim().toLowerCase();
            if (!UUID.test(selected)) { choices.open = true; scopeStatus.textContent = 'Choose a save.'; idInput.focus(); return; }
            if (sectionsDirty() && !window.confirm('Open another save? Your schedule or task draft here, including a save with an unknown outcome, will be left.')) return;
            opening = true; open.disabled = true; scopeStatus.textContent = 'Reading the save…';
            const token = ++generation;
            schedules?.stop(); tasks?.stop(); schedules = tasks = null; sections.replaceChildren();
            const answer = await call('/playthrough/' + encodeURIComponent(selected));
            if (!alive) return;
            opening = false; open.disabled = false;
            if (token !== generation) return;
            const item = answer.body?.item;
            if (!answer.ok || item?.playthrough_id !== selected || typeof item.active !== 'boolean') {
                scopeStatus.textContent = answer.status === 404 ? 'That save was not found.' : 'The save could not be read. Try again.';
                return;
            }
            scope = {playthroughId: selected, active: item.active, token};
            scopeName.textContent = 'Save: ' + window.SaveLabel.chip(item);
            scopeName.title = window.SaveLabel.full(item) + ' · Save ID ' + selected;
            scopeStatus.textContent = item.active ? '' : 'Not the save you are playing now: tasks cannot be marked complete.';
            choices.open = false;
            schedules = scheduleSection(scope); tasks = taskSection(scope);
            sections.replaceChildren(schedules.node, tasks.node);
            schedules.load(); tasks.load();
        };
        open.addEventListener('click', openScope);
        // First showing: open the active playthrough, as Sentiments does; without one, the choices open instead.
        let shown = false;
        const show = async () => {
            if (shown || !alive) return;
            shown = true;
            scopeStatus.textContent = 'Finding the save you are playing…';
            const answer = await call('/playthrough?' + new URLSearchParams({limit: '1', 'filter[active]': 'true'}));
            if (!alive || scope || opening) return;
            const item = answer.ok && Array.isArray(answer.body.items) ? answer.body.items[0] : null;
            if (item && UUID.test(item.playthrough_id) && item.active === true && !idInput.value) {
                idInput.value = item.playthrough_id;
                await openScope();
                return;
            }
            scopeStatus.textContent = answer.ok ? 'No save is playing now. Choose one.' : 'The save you are playing could not be read. Choose one.';
            choices.open = true;
        };

        // A destination picker over GET /edit/locations?kind=…: pages of 50 by name; the server still checks every choice.
        const locationPicker = (input, kinds, help, playthroughId = null) => {
            const box = el('details', {class: 'npc-plans-locations'}, el('summary', {text: 'Choose a location'}));
            const kind = el('select', {'aria-label': 'Location kind'}, ...kinds.map(([value, label]) => el('option', {value, text: label})));
            const pick = el('select', {'aria-label': 'Locations'}, el('option', {value: '', text: 'Choose a location'}));
            const back = el('button', {type: 'button', class: 'secondary', text: 'Previous'});
            const forward = el('button', {type: 'button', class: 'secondary', text: 'Next'});
            const status = el('span', {role: 'status'});
            if (kinds.length > 1) box.append(el('label', {}, 'Kind', kind));
            box.append(el('label', {}, 'Location', pick), el('div', {class: 'pagination'}, back, status, forward), el('p', {class: 'muted npc-plans-hint', text: help}));
            let offset = 0, total = 0, busy = false, loaded = false;
            const sync = () => { back.disabled = busy || offset === 0; forward.disabled = busy || offset + PAGE >= total; pick.disabled = busy; kind.disabled = busy; };
            const load = async requested => {
                if (busy || !alive) return;
                busy = true; sync(); status.textContent = 'Loading locations…';
                const answer = await call('/locations?' + new URLSearchParams({kind: kind.value, limit: String(PAGE), offset: String(requested)}));
                if (!alive) return;
                busy = false;
                const body = answer.body;
                if (!answer.ok || !Array.isArray(body.items) || !Number.isSafeInteger(body.total)
                    || !body.items.every(item => item && DECIMAL.test(item.location_id) && typeof item.name === 'string')) {
                    status.textContent = 'Locations could not be listed. You can still type a location ID.'; sync(); return;
                }
                if (kind.value === 'named' && body.playthrough_id !== playthroughId) {
                    pick.replaceChildren(el('option', {value: '', text: 'Choose a location'}));
                    offset = total = 0;
                    status.textContent = 'Named places are unavailable for the selected save.';
                    sync();
                    return;
                }
                for (const item of body.items) locationNames.set(item.location_id, item.name);
                pick.replaceChildren(el('option', {value: '', text: 'Choose a location'}),
                    ...body.items.map(item => el('option', {value: item.location_id, text: `${item.name} (#${item.location_id})${item.kind ? ' · ' + item.kind : ''}`})));
                offset = requested; total = body.total; loaded = true;
                status.textContent = total ? `${offset + 1}–${offset + body.items.length} of ${total}` : 'No locations of this kind.';
                sync();
            };
            box.addEventListener('toggle', () => { if (box.open && !loaded) load(0); });
            kind.addEventListener('change', () => {
                pick.replaceChildren(el('option', {value: '', text: 'Choose a location'}));
                offset = total = 0;
                load(0);
            });
            back.addEventListener('click', () => load(Math.max(0, offset - PAGE)));
            forward.addEventListener('click', () => load(offset + PAGE));
            pick.addEventListener('change', () => { if (pick.value) { input.value = pick.value; input.dispatchEvent(new Event('input', {bubbles: true})); } });
            sync();
            return box;
        };
        const locationText = id => (locationNames.has(id) ? `${locationNames.get(id)} (#${id})` : `Location #${id}`);

        // ----- Schedules -----
        const scheduleSection = ({playthroughId, token}) => {
            const base = `/npc-schedules/${encodeURIComponent(playthroughId)}/${characterId}`;
            const node = el('section', {class: 'npc-plans-section', 'aria-labelledby': 'npc-schedules-title'});
            const status = el('p', {role: 'status', class: 'npc-plans-status'});
            const rows = el('ul', {class: 'npc-plans-list', 'aria-label': 'Schedules'});
            const add = el('button', {type: 'button', class: 'secondary', text: 'Add schedule'});
            const reload = el('button', {type: 'button', class: 'secondary', text: 'Refresh', 'aria-label': 'Refresh schedules'});
            const editorHost = el('div');
            node.append(el('div', {class: 'npc-plans-head'}, el('h3', {id: 'npc-schedules-title', text: 'Schedules'}), el('div', {class: 'npc-plans-head-actions'}, reload, editable ? add : null)),
                el('p', {class: 'muted npc-plans-hint', text: 'Choose when the NPC visits or stays at a place, or waits once to meet the player or another NPC there until the end of its time. Dates use the Skyrim calendar and refer to arrival, even if travel starts the night before. Refresh to see the last reported activity. Travel requires a reachable marker within the destination. Turn a schedule off to stop it; a meetup with another NPC can only be turned off, and that turns it off for both; once it is decided or off, Edit reuses its slot.'}),
                status, rows, editorHost);
            let gameDate = '', items = [], skyrim = [], availability = "", max = 12, reading = false, draft = null;
            const live = () => current(token) && node.isConnected;
            const validItem = item => item && DECIMAL.test(item.schedule_id) && DECIMAL.test(item.revision) && typeof item.name === 'string'
                && ['visit', 'stay'].includes(item.kind) && DECIMAL.test(item.destination_location_id)
                && isInt(item.arrive_minute, 0, 1439) && isInt(item.travel_minutes, 0, 720) && isInt(item.duration_minutes, 1, 1440)
                && typeof item.enabled === 'boolean' && [undefined, null, 'player', 'npc'].includes(item.meeting);
            const held = () => Boolean(draft && (draft.phase === 'saving' || draft.phase === 'unknown'));
            const controls = () => {
                add.disabled = reading || Boolean(draft) || items.length >= max;
                reload.disabled = reading || draft?.phase === 'saving';
                for (const button of rows.querySelectorAll('button')) button.disabled = reading || Boolean(draft);
            };
            const render = () => {
                const timetable = items.map(item => ({minute: item.arrive_minute, item}))
                    .concat(skyrim.map(native => ({minute: native.minute, native}))).sort((a, b) => a.minute - b.minute);
                rows.replaceChildren(...timetable.map(({item, native}) => {
                    if (native) {
                        return el('li', {class: 'npc-plans-row'},
                            el('div', {class: 'npc-plans-row-head'}, el('strong', {text: native.label}),
                                el('span', {class: 'npc-plans-chip', text: 'Skyrim'})),
                            el('p', {class: 'npc-plans-row-detail', text: native.detail}));
                    }
                    const row = el('li', {class: 'npc-plans-row' + (item.enabled ? '' : ' is-off')});
                    const partner = item.meeting === 'npc' ? (typeof item.meet_partner === 'string' && item.meet_partner ? item.meet_partner : 'another NPC') : null;
                    let what = `${item.kind === 'stay' ? 'stays' : 'visit window'} ${item.duration_minutes} min`;
                    if (item.meeting === 'player') what = `waits for the player ${clock(item.arrive_minute)}–${clock((item.arrive_minute + item.duration_minutes) % 1440)}`;
                    if (partner) what = `meets ${partner} ${clock(item.arrive_minute)}–${clock((item.arrive_minute + item.duration_minutes) % 1440)}`;
                    row.append(el('div', {class: 'npc-plans-row-head'},
                        el('strong', {text: item.name}),
                        el('span', {class: 'npc-plans-chip', text: partner ? `Meeting · ${partner}` : (item.meeting ? 'Meeting' : (item.kind === 'visit' ? 'Visit' : 'Stay'))}),
                        el('span', {class: 'npc-plans-chip' + (item.enabled ? ' is-on' : ''), text: 'CHIM · ' + (item.runtime_status || (item.enabled ? 'On' : 'Off'))})),
                    el('p', {class: 'npc-plans-row-detail', text: `Arrives ${clock(item.arrive_minute)} · travel ${item.travel_minutes} min · ${what} · ${locationText(item.destination_location_id)}${item.destination_key ? ' · ' + item.destination_key : ''} · revision ${item.revision}`}));
                    if (item.conflict) row.append(el('p', {class: 'npc-plans-row-detail', text: item.conflict}));
                    if (typeof item.route?.text === 'string') row.append(el('p', {class: 'npc-plans-row-detail' + (item.route.fits === false ? ' npc-plans-error' : ''), text: item.route.text}));
                    if (editable && partner) {
                        // A meetup agreed between two NPCs is never edited one-sided: it can only be turned off, for both.
                        // Once decided or off, Edit reuses its slot as an ordinary schedule (the server checks the other half).
                        const actions = [];
                        if (item.enabled) {
                            const off = el('button', {type: 'button', class: 'secondary', text: 'Turn off', 'aria-label': `Turn off meetup ${item.name} for both NPCs`});
                            off.addEventListener('click', () => quickToggle(item));
                            actions.push(off);
                        }
                        if (!item.enabled || item.meeting_outcome) {
                            const edit = el('button', {type: 'button', class: 'secondary', text: 'Edit', 'aria-label': `Reuse meetup ${item.name} as a new schedule`});
                            edit.addEventListener('click', () => openEditor(item));
                            actions.push(edit);
                        }
                        if (actions.length) row.append(el('div', {class: 'npc-plans-actions'}, ...actions));
                    } else if (editable) {
                        const edit = el('button', {type: 'button', class: 'secondary', text: 'Edit', 'aria-label': `Edit schedule ${item.name}`});
                        const toggle = el('button', {type: 'button', class: 'secondary', text: item.enabled ? 'Turn off' : 'Turn on', 'aria-label': `${item.enabled ? 'Turn off' : 'Turn on'} schedule ${item.name}`});
                        edit.addEventListener('click', () => openEditor(item));
                        toggle.addEventListener('click', () => quickToggle(item));
                        row.append(el('div', {class: 'npc-plans-actions'}, edit, toggle));
                    }
                    return row;
                }));
                // With nothing listed at all, one empty line says so instead of a second "no game schedule" line.
                if (availability && (timetable.length || availability !== NO_GAME_SCHEDULE)) rows.prepend(el('li', {class: 'muted', text: availability}));
                if (!timetable.length) rows.append(el('li', {class: 'muted', text: 'No schedules for this NPC in this save.'}));
                controls();
            };
            const load = async (note = '') => {
                if (!live() || reading) return;
                reading = true; controls(); status.textContent = 'Loading schedules…';
                const answer = await call(base);
                if (!live()) return;
                reading = false;
                const body = answer.body;
                if (answer.ok && body.playthrough_id === playthroughId && body.character_id === characterId && Array.isArray(body.items)
                    && body.items.every(validItem) && isInt(body.max, 1, 1000)) {
                    items = body.items; max = body.max; gameDate = body.game_date || '';
                    skyrim = Array.isArray(body.skyrim) ? body.skyrim : [];
                    availability = body.availability || '';
                    // The server's no-routine note is written for the model; the page says it plainly.
                    if (availability.startsWith('Skyrim routines unavailable.')) availability = NO_GAME_SCHEDULE;
                    if (draft?.phase === 'unknown' && draft.revision !== null) { draft.phase = 'reviewed'; draft.sync(); }
                    // An empty list already says so below; the count line appears once there is something to count.
                    status.textContent = (note ? note + ' ' : '') + (items.length ? `${items.length} of ${max} schedules.` : '') + (items.length >= max ? ' Edit an existing entry to reuse its slot.' : '');
                } else if (answer.status === 404) status.textContent = 'This save or NPC is not known to the schedule editor.';
                else if (answer.status === 403) status.textContent = 'The server refused the schedule request.';
                else status.textContent = 'Schedules could not be read. Reload schedules to retry.';
                render();
            };
            reload.addEventListener('click', () => load());
            add.addEventListener('click', () => openEditor(null));
            const refusal = (answer, item) => {
                const body = answer.body || {};
                const reason = body.error;
                if (answer.status === 400) return `Not saved: ${typeof reason === 'string' ? reason : 'the values were refused.'}`;
                if (answer.status === 403) return 'Not saved: the server refused the change.';
                if (reason === 'not_found') return 'Not saved: the schedule, save or NPC no longer exists. Reload schedules.';
                if (reason === 'stale_revision') return `Not saved: this schedule changed elsewhere${validItem(body.item) ? ` and is now at revision ${body.item.revision}` : ''}. Your draft is kept.`;
                if (reason === 'limit_reached') return Number.isSafeInteger(body.character_id) && body.character_id !== characterId
                    ? `Not saved: the other NPC already has ${max} schedules.` : `Not saved: this NPC already has ${max} schedules.`;
                if (reason === 'overlap' && Number.isSafeInteger(body.character_id) && body.character_id !== characterId)
                    return 'Not saved: the time overlaps another enabled schedule of the other NPC. Change the times.';
                if (reason === 'expired') return 'That appointment has already ended or travel starts before the game begins. Choose a later time.';
                if (reason === 'overlap') return `Not saved: the travel or activity time overlaps another enabled schedule${DECIMAL.test(body.conflict_schedule_id || '') ? ` (#${body.conflict_schedule_id})` : ''}. Change the times or turn one off.`;
                if (reason === 'invalid_destination') return 'Not saved: that location cannot be a destination (it needs a named game location with a marker, or a named place with its own centre). Only turning the schedule off is accepted until you choose another.';
                if (reason === 'destination_changed') return 'Not saved: the location behind this ID changed since the schedule was written.';
                if (reason === 'revision_exhausted') return 'Not saved: this schedule cannot take more revisions.';
                if (reason === 'meeting_rules') return 'Not saved: a meeting is a stay on one date. Choose Once, or change the kind.';
                if (reason === 'linked') return 'Not saved: a meetup with another NPC can only be turned off, which turns it off for both, or reused with Edit once both halves are decided or off. Reload schedules.';
                const other = Number.isSafeInteger(body.character_id) && body.character_id !== characterId ? ' (for the other NPC)' : '';
                return `Not saved${other} (${typeof reason === 'string' ? reason : 'HTTP ' + answer.status}).`;
            };
            const fieldsOf = item => ({name: item.name, kind: item.kind, destination_location_id: item.destination_location_id,
                arrive_minute: item.arrive_minute, travel_minutes: item.travel_minutes, duration_minutes: item.duration_minutes, recurrence: item.recurrence, meeting: item.meeting ?? null, enabled: item.enabled});
            const quickToggle = async item => {
                if (!live() || draft || reading) return;
                reading = true; controls(); status.textContent = `${item.enabled ? 'Turning off' : 'Turning on'} ${item.name}…`;
                const answer = await call(`${base}/${item.schedule_id}`, {method: 'PUT', marker: 'npc-schedules',
                    body: {...fieldsOf(item), enabled: !item.enabled, expected_revision: item.revision, rebind_key: null}});
                if (!live()) return;
                reading = false;
                if (answer.unknown || answer.status >= 500) { await load(`The change to ${item.name} has an unknown outcome; the list below was read again to show what is stored.`); return; }
                if (answer.ok) { await load(answer.body.changed ? `${item.name} is ${item.enabled ? 'off' : 'on'}.` : `${item.name} was already so.`); return; }
                if (answer.status === 404 || answer.body?.error === 'stale_revision') { await load(refusal(answer, item)); return; }
                status.textContent = refusal(answer, item); controls();
            };
            const openEditor = item => {
                if (!live() || draft) return;
                const isNew = !item;
                const form = el('form', {class: 'npc-plans-editor', novalidate: true, 'aria-label': isNew ? 'New schedule' : `Edit schedule ${item.name}`});
                const nameInput = el('input', {name: 'name', maxlength: '80', required: true, autocomplete: 'off'});
                const kind = el('select', {name: 'kind'}, el('option', {value: 'visit', text: 'Visit (released on arrival)'}), el('option', {value: 'stay', text: 'Stay (kept there until the end)'}),
                    el('option', {value: 'meet', text: 'Meet the player (waits there once, until the end)'}),
                    isNew ? el('option', {value: 'meetnpc', text: 'Meet another NPC (both wait there once, until the end)'}) : null);
                // The other NPC of a new meetup: a name search over GET /edit/npc, pages of 20; the server checks the choice.
                const partnerFind = el('input', {type: 'search', autocomplete: 'off', placeholder: 'Type a name', 'aria-label': 'Find the other NPC'});
                const partnerPick = el('select', {name: 'partner', 'aria-label': 'Other NPC'}, el('option', {value: '', text: 'Choose an NPC'}));
                const partnerSearch = el('button', {type: 'button', class: 'secondary', text: 'Find'});
                const partnerStatus = el('span', {role: 'status'});
                const partnerRow = el('div', {class: 'npc-plans-times', hidden: true},
                    el('label', {}, 'Meet with', partnerFind), partnerSearch, el('label', {}, 'Other NPC', partnerPick), partnerStatus);
                let partnerToken = 0;
                // Enter in the box searches instead of saving the form, and new text drops a stale choice so it can never be saved.
                partnerFind.addEventListener('keydown', event => {
                    if (event.key === 'Enter') { event.preventDefault(); partnerSearch.click(); }
                });
                partnerFind.addEventListener('input', () => {
                    partnerPick.replaceChildren(el('option', {value: '', text: 'Choose an NPC'}));
                });
                partnerSearch.addEventListener('click', async () => {
                    const query = partnerFind.value.trim();
                    if (query.length < 2) { partnerStatus.textContent = 'Type at least 2 letters of a name.'; return; }
                    const asked = ++partnerToken; partnerSearch.disabled = true; partnerStatus.textContent = 'Searching…';
                    const answer = await call('/npc?' + new URLSearchParams({q: query, limit: '20', offset: '0'}));
                    if (!live() || asked !== partnerToken) return;
                    partnerSearch.disabled = false;
                    const found = answer.ok && Array.isArray(answer.body.items) ? answer.body.items.filter(npc => isInt(npc?.character_id, 1, 2147483647)
                        && npc.character_id !== characterId && typeof npc.canonical_name === 'string') : null;
                    if (!found) { partnerStatus.textContent = 'NPCs could not be listed. Try again.'; return; }
                    partnerPick.replaceChildren(el('option', {value: '', text: 'Choose an NPC'}),
                        ...found.map(npc => el('option', {value: String(npc.character_id), text: `${npc.canonical_name.trim() || 'NPC'} (#${npc.character_id})`})));
                    partnerStatus.textContent = found.length ? `${found.length} found.` : `No other NPC matches "${query}".`;
                });
                const destination = el('input', {name: 'destination', inputmode: 'numeric', autocomplete: 'off', placeholder: 'Location ID'});
                const arrive = el('input', {name: 'arrive', type: 'time', step: '60', required: true});
                const travel = el('input', {name: 'travel', type: 'number', min: '0', max: '720', step: '1', required: true});
                const duration = el('input', {name: 'duration', type: 'number', min: '1', max: '1440', step: '1', required: true});
                const enabled = el('input', {name: 'enabled', type: 'checkbox'});
                const rebind = el('input', {type: 'checkbox'});
                const rebindRow = el('label', {class: 'npc-plans-check', hidden: true}, rebind, el('span', {}));
                const error = el('p', {role: 'alert', class: 'npc-plans-error'});
                const save = el('button', {type: 'submit', class: 'btn-save', text: isNew ? 'Create schedule' : 'Save schedule'});
                const cancel = el('button', {type: 'button', class: 'secondary', text: 'Cancel'});
                const adopt = el('button', {type: 'button', class: 'secondary', hidden: true});
                // Fills the travel field from the stored entry's route; only a save writes it.
                const routeMinutes = item?.route?.minutes;
                const useRoute = isInt(routeMinutes, 1, 720) && routeMinutes !== item.travel_minutes
                    ? el('button', {type: 'button', class: 'secondary', text: `Use route time (${routeMinutes} min)`}) : null;
                const values = item || {name: '', kind: 'visit', destination_location_id: '', arrive_minute: 480, travel_minutes: 30, duration_minutes: 60, enabled: true};
                const [mode, days, anchor] = (values.recurrence || 'daily').split(':');
                const repeat = el('select', {name: 'repeat'},
                    ...Object.entries({daily: 'Every day', once: 'Once', weekly: 'Selected weekdays', every: 'Every N days', monthly: 'Days of the month'})
                        .map(([value, text]) => el('option', {value, text})));
                repeat.value = mode;
                const date = el('input', {name: 'date', placeholder: '0201-08-18', value: (mode === 'once' ? days : anchor) || gameDate});
                const interval = el('input', {type: 'number', min: '1', max: '999', value: mode === 'every' ? days : '2'});
                const month = el('input', {placeholder: '1,15,31', value: mode === 'monthly' ? days : ''});
                const week = ['sun', 'mon', 'tue', 'wed', 'thu', 'fri', 'sat'].map(day =>
                    el('input', {type: 'checkbox', value: day, checked: mode === 'weekly' && days.split(',').includes(day)}));
                const options = el('div', {class: 'npc-plans-times'});
                const showRule = () => {
                    options.replaceChildren();
                    if (repeat.value === 'every') options.append(el('label', {}, 'Interval in game days', interval));
                    if (['once', 'every'].includes(repeat.value)) {
                        options.append(el('label', {}, (repeat.value === 'once' ? 'Arrival' : 'First arrival') + ' date (YYYY-MM-DD)', date));
                    }
                    if (repeat.value === 'weekly') {
                        for (const box of week) options.append(el('label', {class: 'npc-plans-check'}, box, box.value.toUpperCase()));
                    }
                    if (repeat.value === 'monthly') options.append(el('label', {}, 'Dates separated by commas (skip missing dates)', month));
                };
                // A meeting happens on one date: the other repeat rules are off while Meet the player is chosen.
                const meetRule = () => {
                    const meeting = kind.value === 'meet' || kind.value === 'meetnpc';
                    for (const option of repeat.options) option.disabled = meeting && option.value !== 'once';
                    if (meeting && repeat.value !== 'once') { repeat.value = 'once'; showRule(); }
                    partnerRow.hidden = kind.value !== 'meetnpc';
                    // A meetup can never be turned on later, so it is always created on.
                    if (kind.value === 'meetnpc') enabled.checked = true;
                    enabled.disabled = kind.value === 'meetnpc';
                };
                showRule();
                repeat.addEventListener('change', showRule);
                kind.addEventListener('change', meetRule);
                const recurrence = () => {
                    switch (repeat.value) {
                        case 'once': return 'once:' + date.value.trim();
                        case 'every': return 'every:' + interval.value + ':' + date.value.trim();
                        case 'weekly': return 'weekly:' + week.filter(box => box.checked).map(box => box.value).join(',');
                        case 'monthly': return 'monthly:' + month.value.split(',').map(value => value.trim()).join(',');
                        default: return 'daily';
                    }
                };
                nameInput.value = values.name; kind.value = values.meeting === 'player' ? 'meet' : values.kind; destination.value = values.destination_location_id;
                arrive.value = clock(values.arrive_minute); travel.value = String(values.travel_minutes); duration.value = String(values.duration_minutes); enabled.checked = values.enabled;
                meetRule();
                form.append(
                    el('label', {}, 'Name', nameInput), el('label', {}, 'Kind', kind), partnerRow,
                    el('label', {}, 'Destination location ID', destination), locationPicker(destination, [['game', 'Game locations'], ['named', 'Named places']],
                        'Named places follow the active save. The server accepts a game location with an enabled marker, a curated place, or a player place of this save.', playthroughId),
                    el('div', {class: 'npc-plans-times'}, el('label', {}, 'Arrive at (game time)', arrive), el('label', {}, 'Travel minutes before', travel), el('label', {}, 'Minutes there', duration)),
                    el('label', {}, 'Repeat', repeat), options,
                    gameDate ? el('p', {class: 'muted', text: 'Last known game date ' + gameDate}) : el('span'),
                    el('label', {class: 'npc-plans-check'}, enabled, el('span', {text: 'On'})),
                    rebindRow, error, el('div', {class: 'npc-plans-actions'}, save, cancel, adopt, useRoute));
                useRoute?.addEventListener('click', () => {
                    if (destination.value.trim() !== item.destination_location_id) { error.textContent = 'The route is for the saved destination. Save the new destination, then edit again to see its route.'; return; }
                    travel.value = String(routeMinutes); error.textContent = ''; travel.focus();
                });
                const snapshot = () => JSON.stringify([nameInput.value, kind.value, partnerPick.value, destination.value, arrive.value, travel.value, duration.value, enabled.checked, rebind.checked, recurrence()]);
                const initial = snapshot();
                draft = {phase: 'editing', revision: item?.revision ?? null, rebindKey: null,
                    dirty: () => draft.phase === 'saving' || draft.phase === 'unknown' || snapshot() !== initial,
                    sync: () => {
                        save.disabled = draft.phase === 'saving' || draft.phase === 'unknown';
                        cancel.disabled = draft.phase === 'saving';
                        if (draft.phase === 'unknown') error.textContent = isNew
                            ? 'The schedule may have been created. Reload schedules to check, then close this draft. This draft cannot be submitted again.'
                            : 'The save outcome is unknown. Reload schedules and compare the stored values before trying again.';
                        if (draft.phase === 'reviewed') { draft.phase = 'editing'; save.disabled = false; error.textContent = 'Schedules were read again. Compare them with your draft before saving.'; }
                    }};
                const close = () => { draft = null; editorHost.replaceChildren(); controls(); (isNew ? add : rows.querySelector('button'))?.focus(); };
                cancel.addEventListener('click', () => {
                    if (draft.dirty() && !window.confirm('Discard this schedule draft?')) return;
                    close();
                });
                const read = () => {
                    const minutes = /^([01][0-9]|2[0-3]):([0-5][0-9])$/.exec(arrive.value);
                    const travelValue = Number(travel.value), durationValue = Number(duration.value), title = nameInput.value;
                    if (!title.trim() || codePoints(title) > 80 || /[\r\n]/.test(title)) return [nameInput, 'Give a name of 1 to 80 characters on one line.'];
                    if (!DECIMAL.test(destination.value.trim())) return [destination, 'Enter or choose a location ID.'];
                    if (!minutes) return [arrive, 'Choose the arrival time.'];
                    if (!isInt(travelValue, 0, 720) || travel.value.trim() === '') return [travel, 'Travel is 0 to 720 minutes.'];
                    if (!isInt(durationValue, 1, 1440) || duration.value.trim() === '') return [duration, 'Time there is at least 1 minute.'];
                    if (travelValue + durationValue > 1440) return [duration, 'Travel and time there together are at most 1440 minutes (one day).'];
                    if (['once', 'every'].includes(repeat.value)) {
                        const [year, m, day] = date.value.trim().split('-').map(Number);
                        if (!/^\d{4}-\d\d-\d\d$/.test(date.value.trim()) || !year || m < 1 || m > 12 || day < 1 ||
                            day > [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][m - 1]) return [date, 'Enter a Skyrim date as YYYY-MM-DD.'];
                    }
                    if (['meet', 'meetnpc'].includes(kind.value) && repeat.value !== 'once') return [repeat, 'A meeting happens once: choose Once and its date.'];
                    if (kind.value === 'meetnpc' && !DECIMAL.test(partnerPick.value)) return [partnerFind, 'Find and choose the other NPC.'];
                    if (repeat.value === 'every' && !/^[1-9]\d{0,2}$/.test(interval.value)) return [interval, 'Choose 1 to 999 days.'];
                    if (repeat.value === 'weekly' && !week.some(box => box.checked)) return [week[0], 'Choose at least one weekday.'];
                    if (repeat.value === 'monthly') {
                        const list = month.value.split(',').map(value => value.trim());
                        if (list.some(value => !/^([1-9]|[12]\d|3[01])$/.test(value)) || new Set(list).size !== list.length)
                            return [month, 'List days from 1 to 31 without duplicates.'];
                    }
                    const times = {destination_location_id: destination.value.trim(), arrive_minute: Number(minutes[1]) * 60 + Number(minutes[2]),
                        travel_minutes: travelValue, duration_minutes: durationValue, enabled: enabled.checked};
                    // Both NPCs get a linked stay; the server names the other NPC's row and works out its travel.
                    if (kind.value === 'meetnpc') return {name: title, recurrence: recurrence(), kind: 'stay', meet_partner_id: partnerPick.value, ...times};
                    const meeting = kind.value === 'meet';
                    return {name: title, recurrence: recurrence(), kind: meeting ? 'stay' : kind.value, meeting: meeting ? 'player' : null, ...times};
                };
                form.addEventListener('input', () => { if (draft?.phase === 'editing') error.textContent = ''; });
                adopt.addEventListener('click', () => {
                    if (!draft || !adopt.dataset.revision) return;
                    draft.revision = adopt.dataset.revision; adopt.hidden = true;
                    error.textContent = `Your draft will be saved over revision ${draft.revision}. Save again to replace what is stored.`; save.focus();
                });
                form.addEventListener('submit', async event => {
                    event.preventDefault();
                    if (!live() || !draft || draft.phase === 'saving' || draft.phase === 'unknown') return;
                    const fields = read();
                    if (Array.isArray(fields)) { error.textContent = fields[1]; fields[0].focus(); return; }
                    draft.phase = 'saving'; draft.sync(); error.textContent = ''; status.textContent = 'Saving schedule…';
                    const answer = isNew
                        ? await call(base, {method: 'POST', marker: 'npc-schedules', body: fields})
                        : await call(`${base}/${item.schedule_id}`, {method: 'PUT', marker: 'npc-schedules',
                            body: {...fields, expected_revision: draft.revision, rebind_key: rebind.checked && draft.rebindKey ? draft.rebindKey : null}});
                    if (!live() || !draft) return;
                    if (answer.unknown || answer.status >= 500 || (answer.ok && (!validItem(answer.body.item) || typeof answer.body.changed !== 'boolean'))) { draft.phase = 'unknown'; draft.sync(); status.textContent = 'Schedule save outcome unknown.'; reload.disabled = false; reload.focus(); return; }
                    if (answer.ok && validItem(answer.body.item)) {
                        const changed = answer.body.changed;
                        close(); await load(changed ? `Saved ${answer.body.item.name}.` : 'Nothing changed: the schedule already had these values.');
                        return;
                    }
                    draft.phase = 'editing'; draft.sync();
                    error.textContent = refusal(answer, item); status.textContent = '';
                    const body = answer.body || {};
                    if (body.error === 'stale_revision' && validItem(body.item)) {
                        adopt.hidden = false; adopt.dataset.revision = body.item.revision;
                        adopt.textContent = `Keep my draft over revision ${body.item.revision}`;
                        error.textContent += ` Stored now: ${body.item.name}, ${body.item.enabled ? 'on' : 'off'}, arrives ${clock(body.item.arrive_minute)}, ${locationText(body.item.destination_location_id)}.`;
                    }
                    if (!isNew && body.error === 'destination_changed' && typeof body.destination?.key === 'string' && body.destination.key) {
                        draft.rebindKey = body.destination.key; rebind.checked = false; rebindRow.hidden = false;
                        rebindRow.querySelector('span').textContent = `Move this schedule to the location as it is now: ${typeof body.destination.name === 'string' ? body.destination.name + ' · ' : ''}${body.destination.key}`;
                    }
                    error.focus?.();
                });
                editorHost.replaceChildren(el('h4', {text: isNew ? 'New schedule' : `Edit ${item.name}`}), form);
                controls(); draft.sync(); nameInput.focus();
            };
            return {node, load, dirty: () => Boolean(draft?.dirty()) || held(), stop: () => { draft = null; }};
        };

        // ----- Tasks -----
        const taskSection = ({playthroughId, token}) => {
            const node = el('section', {class: 'npc-plans-section', 'aria-labelledby': 'npc-tasks-title'});
            const status = el('p', {role: 'status', class: 'npc-plans-status'});
            const rows = el('ul', {class: 'npc-plans-list', 'aria-label': 'Tasks'});
            const add = el('button', {type: 'button', class: 'secondary', text: 'Add task'});
            const reload = el('button', {type: 'button', class: 'secondary', text: 'Refresh', 'aria-label': 'Refresh tasks'});
            const editorHost = el('div');
            node.append(el('div', {class: 'npc-plans-head'}, el('h3', {id: 'npc-tasks-title', text: 'Persistent Tasks'}), el('div', {class: 'npc-plans-head-actions'}, reload, editable ? add : null)),
                el('p', {class: 'muted npc-plans-hint', text: 'Reminders and destinations for this NPC. Open reminders reach its prompt when the player speaks to it directly while this save is active; destinations are stored only and move no one. Nothing completes a task by itself: mark it complete here. Loading an older save reopens a task completed after that save.'}),
                status, rows, editorHost);
            let items = [], witness = null, limit = 8, reading = false, draft = null, busy = false;
            const live = () => current(token) && node.isConnected;
            const validTask = task => task && UUID.test(task.task_id) && task.character_id === characterId && isInt(task.revision, 1, Number.MAX_SAFE_INTEGER)
                && task.task && ((task.task.kind === 'reminder' && typeof task.task.text === 'string') || (task.task.kind === 'destination' && task.task.destination && typeof task.task.destination === 'object'))
                && task.progress && ['open', 'completed'].includes(task.progress.state);
            const controls = () => {
                add.disabled = reading || busy || Boolean(draft) || items.length >= limit;
                reload.disabled = reading || busy || draft?.phase === 'saving';
                for (const button of rows.querySelectorAll('button')) button.disabled = reading || busy || Boolean(draft);
            };
            const describe = task => {
                if (task.task.kind === 'reminder') return task.task.text;
                const place = task.task.destination;
                if (place.resolved === true && typeof place.name === 'string') return `Go to ${place.name}${place.location_id ? ` (#${place.location_id})` : ''}`;
                return `Destination no longer in the location catalog (${place.plugin || '?'}:${place.baseid || '?'})`;
            };
            const render = () => {
                rows.replaceChildren(...items.map(task => {
                    const done = task.progress.state === 'completed';
                    const row = el('li', {class: 'npc-plans-row' + (done ? ' is-off' : '')});
                    row.append(el('div', {class: 'npc-plans-row-head'},
                        el('span', {class: 'npc-plans-chip', text: task.task.kind === 'reminder' ? 'Reminder' : 'Destination'}),
                        el('span', {class: 'npc-plans-chip' + (done ? '' : ' is-on'), text: done ? 'Completed' : 'Open'}),
                        el('span', {class: 'muted', text: `revision ${task.revision}`})),
                    el('p', {class: 'npc-plans-row-detail npc-plans-text', text: describe(task)}));
                    if (editable) {
                        const actions = el('div', {class: 'npc-plans-actions'});
                        if (!done) {
                            const edit = el('button', {type: 'button', class: 'secondary', text: 'Edit'});
                            edit.addEventListener('click', () => openEditor(task)); actions.append(edit);
                            if (witness) {
                                const complete = el('button', {type: 'button', class: 'secondary', text: 'Mark complete'});
                                complete.addEventListener('click', () => change(task, 'complete')); actions.append(complete);
                            }
                        }
                        const withdraw = el('button', {type: 'button', class: 'secondary', text: 'Withdraw'});
                        withdraw.addEventListener('click', () => change(task, 'cancel')); actions.append(withdraw);
                        row.append(actions);
                    }
                    return row;
                }));
                if (!items.length) rows.append(el('li', {class: 'muted', text: 'No open or completed tasks for this NPC in this save.'}));
                controls();
            };
            const load = async (note = '') => {
                if (!live() || reading) return;
                reading = true; controls(); status.textContent = 'Loading tasks…';
                const answer = await call('/npc-tasks?' + new URLSearchParams({playthrough_id: playthroughId, character_id: String(characterId)}));
                if (!live()) return;
                reading = false;
                const body = answer.body;
                const witnessOk = body?.witness === null || (body?.witness && typeof body.witness === 'object' && body.witness.playthrough_id === playthroughId);
                if (answer.ok && body.playthrough_id === playthroughId && Array.isArray(body.tasks) && body.tasks.every(validTask) && witnessOk
                    && isInt(body.limits?.per_character, 1, 1000)) {
                    items = body.tasks; witness = body.witness; limit = body.limits.per_character;
                    if (draft?.phase === 'unknown') {
                        const stored = items.find(item => item.task_id === draft.id);
                        if (draft.revision !== null && stored?.revision === draft.revision && stored.progress.state === 'open') {
                            draft.phase = 'reviewed';
                        } else if (stored || draft.revision !== null) {
                            draft.phase = 'check-stored';
                        }
                        draft.sync();
                    }
                    status.textContent = (note ? note + ' ' : '') + (items.length ? `${items.length} of ${limit} assigned tasks.` : '')
                        + (witness ? '' : ' This save is not the active one, so tasks cannot be marked complete.')
                        + (body.truncated ? ' The list is incomplete.' : '');
                } else if (answer.status === 404) status.textContent = 'This save is not known to the task editor.';
                else if (answer.status === 403) status.textContent = 'The server refused the task request.';
                else status.textContent = 'Tasks could not be read. Reload tasks to retry.';
                render();
            };
            reload.addEventListener('click', () => load());
            add.addEventListener('click', () => openEditor(null));
            const refusal = answer => {
                const reason = answer.body?.error;
                const messages = {
                    not_found: 'the task, save or NPC was not found. Reload tasks.',
                    unknown_character: 'this NPC is not registered.',
                    unresolved_destination: 'that location ID is not a game location in the catalog.',
                    unsupported_destination: 'only game locations can be task destinations for now.',
                    task_exists: 'a task with this key already exists with other values. Reload tasks.',
                    task_limit: 'the task limit for this NPC or save is reached.',
                    stale_revision: 'the task changed elsewhere. Reload tasks to see it.',
                    withdrawn: 'the task was withdrawn.',
                    completed: 'the task is marked complete on this timeline.',
                    revision_exhausted: 'the task cannot take more revisions.',
                    stale_load: 'a save or load happened since the list was read. Reload tasks and try again.',
                    inactive_playthrough: 'this save is not the active one.',
                    busy: 'the NPC was being changed. Nothing was written; try again.',
                };
                if (answer.status === 400) return `Not saved: ${typeof reason === 'string' ? reason : 'the values were refused.'}`;
                if (answer.status === 403) return 'Not saved: the server refused the change.';
                if (answer.status === 413 || answer.status === 415) return 'Not saved: the request was refused.';
                return 'Not saved: ' + (messages[reason] || `the server refused it (${typeof reason === 'string' ? reason : 'HTTP ' + answer.status}).`);
            };
            const change = async (task, operation) => {
                if (!live() || draft || busy || reading) return;
                const question = operation === 'complete'
                    ? 'Mark this task complete on the current timeline? Loading a save from before now reopens it.'
                    : 'Withdraw this task? It is kept in storage but no longer listed, counted or given to the NPC.';
                if (!window.confirm(question)) return;
                busy = true; controls(); status.textContent = operation === 'complete' ? 'Marking complete…' : 'Withdrawing…';
                const body = {playthrough_id: playthroughId, task_id: task.task_id, character_id: characterId, expected_revision: task.revision};
                if (operation === 'complete') body.witness = witness;
                const answer = await call('/npc-tasks/' + operation, {method: 'POST', marker: 'npc-tasks', body});
                if (!live()) return;
                busy = false;
                if (answer.unknown || answer.status >= 500) { await load('The outcome is unknown; the list below was read again to show what is stored.'); return; }
                if (answer.ok) { await load(answer.body.changed ? (operation === 'complete' ? 'Marked complete.' : 'Withdrawn.') : 'It was already so.'); return; }
                status.textContent = refusal(answer); controls();
            };
            const openEditor = task => {
                if (!live() || draft) return;
                const isNew = !task;
                const taskId = isNew ? newTaskId() : task.task_id;
                const form = el('form', {class: 'npc-plans-editor', novalidate: true, 'aria-label': isNew ? 'New task' : 'Edit task'});
                const kind = el('select', {name: 'kind'}, el('option', {value: 'reminder', text: 'Reminder'}), el('option', {value: 'destination', text: 'Destination'}));
                const text = el('textarea', {name: 'text', rows: '3', maxlength: '1000'});
                const count = el('span', {class: 'muted', 'aria-live': 'polite'});
                const destination = el('input', {name: 'destination', inputmode: 'numeric', autocomplete: 'off', placeholder: 'Game location ID'});
                const reminderPart = el('div', {}, el('label', {}, 'Reminder text', text), count);
                const destinationPart = el('div', {}, el('label', {}, 'Game location ID', destination),
                    locationPicker(destination, [['game', 'Game locations']], 'Only game locations of the catalog are accepted; named places are refused for tasks for now.'));
                const error = el('p', {role: 'alert', class: 'npc-plans-error'});
                const save = el('button', {type: 'submit', class: 'btn-save', text: isNew ? 'Assign task' : 'Save task'});
                const cancel = el('button', {type: 'button', class: 'secondary', text: 'Cancel'});
                if (task) {
                    kind.value = task.task.kind; kind.disabled = true;
                    if (task.task.kind === 'reminder') text.value = task.task.text;
                    else destination.value = task.task.destination.location_id || '';
                }
                const showKind = () => { reminderPart.hidden = kind.value !== 'reminder'; destinationPart.hidden = kind.value !== 'destination'; count.textContent = `${codePoints(text.value)} / 500 characters`; };
                form.append(el('label', {}, 'Kind', kind), reminderPart, destinationPart, error, el('div', {class: 'npc-plans-actions'}, save, cancel));
                const snapshot = () => JSON.stringify([kind.value, text.value, destination.value]);
                const initial = snapshot();
                draft = {phase: 'editing', id: taskId, revision: task?.revision ?? null,
                    dirty: () => draft.phase !== 'editing' || snapshot() !== initial,
                    sync: () => {
                        const unknown = draft.phase === 'unknown', checkStored = draft.phase === 'check-stored';
                        const held = unknown || checkStored || draft.phase === 'saving';
                        kind.disabled = !isNew || held;
                        text.readOnly = destination.readOnly = held;
                        destinationPart.querySelector('details').hidden = held;
                        save.disabled = draft.phase === 'saving' || checkStored || (unknown && !isNew);
                        cancel.disabled = draft.phase === 'saving';
                        if (unknown) error.textContent = isNew
                            ? 'Outcome unknown. Reload to check the task, or retry this same assignment without changes.'
                            : 'Outcome unknown. Reload tasks to check the saved revision.';
                        if (checkStored) error.textContent = 'The task state changed. Close this draft and review the current task before making another change.';
                        if (draft.phase === 'reviewed') { draft.phase = 'editing'; error.textContent = 'Tasks were read again. Compare them with your draft before saving.'; }
                    }};
                const close = () => { draft = null; editorHost.replaceChildren(); controls(); add.focus(); };
                cancel.addEventListener('click', () => { if (draft.dirty() && !window.confirm('Discard this task draft?')) return; close(); });
                kind.addEventListener('change', showKind); text.addEventListener('input', showKind);
                form.addEventListener('submit', async event => {
                    event.preventDefault();
                    if (!live() || !draft || save.disabled) return;
                    let definition;
                    if (kind.value === 'reminder') {
                        const value = text.value.replace(/\r\n?/g, '\n');
                        if (!value.trim() || codePoints(value) > 500 || /[\u0000-\u0008\u000b-\u001f\u007f]/.test(value)) { error.textContent = 'A reminder is 1 to 500 characters, not only spaces, without control characters.'; text.focus(); return; }
                        definition = {format_version: 1, kind: 'reminder', text: value};
                    } else {
                        if (!DECIMAL.test(destination.value.trim())) { error.textContent = 'Enter or choose a game location ID.'; destination.focus(); return; }
                        definition = {format_version: 1, kind: 'destination', destination: {location_id: destination.value.trim()}};
                    }
                    draft.phase = 'saving'; draft.sync(); error.textContent = ''; status.textContent = 'Saving task…';
                    const body = {playthrough_id: playthroughId, task_id: taskId, character_id: characterId, task: definition};
                    if (!isNew) body.expected_revision = task.revision;
                    const answer = await call('/npc-tasks/' + (isNew ? 'assign' : 'edit'), {method: 'POST', marker: 'npc-tasks', body});
                    if (!live() || !draft) return;
                    if (answer.unknown || answer.status >= 500 || (answer.ok && (!validTask(answer.body.task) || answer.body.task.task_id !== taskId || typeof answer.body.changed !== 'boolean'))) { draft.phase = 'unknown'; draft.sync(); status.textContent = 'Task save outcome unknown.'; reload.disabled = false; return; }
                    if (answer.ok && validTask(answer.body.task)) { close(); await load(answer.body.changed ? (isNew ? 'Task assigned.' : 'Task saved.') : 'Nothing changed: the task already had these values.'); return; }
                    if (answer.body?.error === 'task_exists' || answer.body?.error === 'stale_revision') {
                        draft.phase = 'check-stored'; draft.sync();
                        await load(refusal(answer));
                        return;
                    }
                    draft.phase = 'editing'; draft.sync(); status.textContent = '';
                    error.textContent = refusal(answer);
                });
                showKind();
                editorHost.replaceChildren(el('h4', {text: isNew ? 'New task' : 'Edit task'}), form);
                controls(); draft.sync(); (task ? (task.task.kind === 'reminder' ? text : destination) : kind).focus();
            };
            return {node, load, dirty: () => Boolean(draft?.dirty()), stop: () => { draft = null; }};
        };

        active = {
            show,
            dirty: () => alive && container.isConnected && sectionsDirty(),
            stop: () => { alive = false; generation++; for (const controller of controllers) controller.abort(); controllers.clear(); schedules?.stop(); tasks?.stop(); },
        };
        return active;
    };
    function unmount() { active?.stop(); active = null; }
    window.ChimNpcPlans = {mount, unmount, dirty: () => Boolean(active?.dirty())};
})();
