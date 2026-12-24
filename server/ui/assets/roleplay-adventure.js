/**
 * The Adventure subtab of Events: the selected playthrough as a journal, one chapter per day. The chapter's date steps
 * to the previous or next day with events, and opens a month calendar in a popup to jump anywhere. The chapter reads one
 * bounded page of that day's stored narrative in game-time order, with a heading for each place. Read-only.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.roleplay-page');
    const content = document.querySelector('#roleplay-content');
    if (!window.ChimRoleplayActivity) {
        content.innerHTML = '<p class="error" role="alert">The Activity script did not load, so no journal was requested. Reload this page.</p>';
        return;
    }
    const {api, count, escape, loadFilters, pagination, params, readPage, showError, url:link, signal} = window.ChimRoleplayActivity;
    const PAGE = 100;
    const gameMaximum = 922337203623;

    // Strict dates avoid browser normalization into another day or month.
    const validDate = value => typeof value === 'string' && /^[0-9]{4}-[0-9]{2}-[0-9]{2}$/.test(value)
        && Number(value.slice(0, 4)) >= 1 && Number(value.slice(0, 4)) <= 9998
        && !Number.isNaN(Date.parse(value + 'T00:00:00Z'))
        && new Date(value + 'T00:00:00Z').toISOString().slice(0, 10) === value;
    const validGameDay = value => typeof value === 'string' && /^(0|[1-9][0-9]{0,11})$/.test(value);
    const english = (value, options) => new Intl.DateTimeFormat('en-GB', {timeZone:'UTC', ...options}).format(new Date(value + 'T00:00:00Z'));

    const DIALOGUE = new Set(['dialogue', 'ambient_dialogue', 'menu_dialogue']);
    const ACTIONS = new Set(['npc.action', 'player.action']);
    // People are named the way the player reads them: the player is "You", an unnamed NPC keeps its catalog number.
    const nameOf = person => person.player ? 'You' : (person.name || (person.character_id ? 'NPC #' + person.character_id : 'Someone'));
    const speakerOf = item => item.people.find(person => person.role === 'speaker') ?? null;
    const placeOf = item => item.location_name || (item.location_id === null ? null : 'Location #' + item.location_id);

    // One chapter. Dialogue becomes quoted lines, places become headings, quest updates and Background Life become
    // margin notes, and NPC or player actions are small moments shown only when asked for.
    const chapter = (records, small) => {
        let html = '';
        let place;
        let hidden = 0;
        for (const item of records.items) {
            const text = escape(item.text) + (item.text_truncated ? ' <small class="muted">(shortened)</small>' : '');
            const where = placeOf(item);
            const time = item.game_clock ? item.game_clock.time : '';
            if (item.event_type === 'quest.objective_displayed') {
                const told = text || 'A quest objective was shown.';
                html += `<aside class="journal-aside journal-quest"><b>Journal updated</b><span>${told}${time ? ` <small class="muted">${escape(time)}</small>` : ''}</span></aside>`;
                continue;
            }
            if (['bgl.thought', 'bgl.travel', 'bgl.diary', 'bgl.conversation', 'bgl.trade'].includes(item.event_type)) {
                const who = item.people[0] ? nameOf(item.people[0]) : 'Someone';
                const label = item.event_type === 'bgl.thought' ? `Unspoken · ${escape(who)} <span class="journal-private">private thought</span>` : 'Background Life';
                html += `<aside class="journal-aside journal-elsewhere"><b>${label}</b><span>${text}${where ? ` <small class="muted">${escape(where)}</small>` : ''}</span></aside>`;
                continue;
            }
            if (ACTIONS.has(item.event_type) && !small) { hidden++; continue; }
            // A place heading is written only once something is told there, so hidden moments leave no empty heading.
            if (item.event_type === 'location' || where === place || where === null) {
                if (item.event_type === 'location') continue;
            } else {
                place = where;
                html += `<h4 class="journal-place">${escape(where)}${time ? ` <time>${escape(time)}</time>` : ''}</h4>`;
            }
            if (DIALOGUE.has(item.event_type)) {
                const speaker = speakerOf(item);
                const name = speaker ? nameOf(speaker) : null;
                html += `<p class="journal-say${item.event_type === 'ambient_dialogue' ? ' journal-overheard' : ''}${speaker?.player ? ' journal-you' : ''}">${name ? `<b>${escape(name)}</b>: ` : ''}“${text}”</p>`;
            } else {
                html += `<p class="${ACTIONS.has(item.event_type) ? 'journal-small' : 'journal-note'}">${text}</p>`;
            }
        }
        return {html, hidden};
    };

    // The month calendar popup. It reads one month at a time in place; a day with events is a link to that day's chapter.
    // Its own Tamrielic or real-date switch changes which calendar it shows; the chosen day opens on that clock.
    const WEEKDAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    const openCalendar = (opener, context) => {
        const {scope, small} = context;
        const view = {clock:context.clock, anchor:context.clock === 'game' ? context.selected : context.selected.slice(0, 7)};
        const dialog = document.createElement('dialog');
        dialog.className = 'journal-calendar';
        dialog.setAttribute('aria-labelledby', 'journal-calendar-title');
        dialog.innerHTML = `<header class="chim-dialog-head"><h2 id="journal-calendar-title">Choose A Day</h2><button type="button" class="chim-dialog-close" data-close aria-label="Close">×</button></header>
            <div class="journal-switch" role="group" aria-label="Calendar"><button type="button" data-clock="game">Tamrielic</button><button type="button" data-clock="utc">Real Dates</button></div>
            <div class="journal-month" aria-live="polite"><p role="status">Loading the month…</p></div>`;
        document.body.append(dialog);
        let sequence = 0;
        const close = () => { sequence++; dialog.close(); dialog.remove(); opener.focus({preventScroll:true}); };
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        // Only a press and release that both land on the backdrop close it, so a drag out of the box does not.
        let downOutside = false;
        dialog.addEventListener('pointerdown', event => { downOutside = event.target === dialog; });
        dialog.addEventListener('click', event => { if (downOutside && event.target === dialog) close(); });
        dialog.querySelector('[data-close]').addEventListener('click', close);
        const month = dialog.querySelector('.journal-month');

        const show = async () => {
            const mine = ++sequence;
            dialog.querySelectorAll('[data-clock]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.clock === view.clock)));
            month.innerHTML = '<p role="status">Loading the month…</p>';
            try {
                const query = new URLSearchParams({playthrough:scope, clock:view.clock});
                query.set(view.clock === 'game' ? 'day' : 'month', view.anchor);
                const calendar = await api('/event-calendar?' + query);
                if (mine !== sequence) return;
                if (calendar.playthrough_id !== scope || calendar.clock !== view.clock || !Array.isArray(calendar.days)
                    || calendar.days.length < 28 || calendar.days.length > 31 || typeof calendar.month !== 'string' || !count(calendar.total_events)
                    || calendar.days.some((day, index) => day?.day !== index + 1 || typeof day.available !== 'boolean' || (day.available && !count(day.events))
                        || (view.clock === 'game' && (!Number.isSafeInteger(day.game_day) || !Number.isSafeInteger(calendar.first_game_day))))) throw new Error('Invalid calendar response.');
                const game = view.clock === 'game';
                const dayKey = game ? 'day' : 'date';
                const valueOf = day => game ? String(day.game_day) : view.anchor + '-' + String(day.day).padStart(2, '0');
                const current = value => view.clock === context.clock && value === context.selected;
                const lead = game ? 0 : new Date(view.anchor + '-01T00:00:00Z').getUTCDay();
                const cells = [...Array(lead).fill('<span class="journal-cell" aria-hidden="true"></span>'), ...calendar.days.map(day => {
                    if (!day.available || !day.events) return `<span class="journal-cell journal-quiet${day.available && current(valueOf(day)) ? ' journal-picked' : ''}">${day.day}</span>`;
                    const value = valueOf(day);
                    const label = (game ? day.label : english(value, {weekday:'long', day:'numeric', month:'long'})) + ': ' + day.events + (day.events === 1 ? ' moment' : ' moments');
                    return `<a class="journal-cell journal-busy${current(value) ? ' journal-picked' : ''}" href="${escape(link({playthrough:scope, clock:view.clock, [dayKey]:value, ...(small ? {small:'1'} : {})}))}" aria-label="${escape(label)}"${current(value) ? ' aria-current="date"' : ''}>${day.day}<small>${day.events}</small></a>`;
                })];
                const title = game ? calendar.month : english(view.anchor + '-01', {month:'long', year:'numeric'});
                // Earlier and later months: game months step from the month's first day, real months by calendar month.
                let earlier = null, later = null;
                if (game) {
                    if (calendar.first_game_day > 0) earlier = String(calendar.first_game_day - 1);
                    if (calendar.first_game_day + calendar.days.length <= gameMaximum) later = String(calendar.first_game_day + calendar.days.length);
                } else {
                    const index = Number(view.anchor.slice(0, 4)) * 12 + Number(view.anchor.slice(5)) - 1;
                    const at = value => String(Math.floor(value / 12)).padStart(4, '0') + '-' + String(value % 12 + 1).padStart(2, '0');
                    if (index > 12) earlier = at(index - 1);
                    if (index < 9998 * 12 + 11) later = at(index + 1);
                }
                const step = (target, text, label) => `<button type="button" class="journal-x" data-month="${escape(target ?? '')}" aria-label="${label}"${target === null ? ' disabled' : ''}>${text}</button>`;
                month.innerHTML = `<div class="journal-month-head">${step(earlier, '‹', 'Earlier month')}<span><b>${escape(title)}</b><small>${calendar.total_events} ${calendar.total_events === 1 ? 'moment' : 'moments'}</small></span>${step(later, '›', 'Later month')}</div>
                    <div class="journal-grid">${game ? '' : WEEKDAYS.map(day => `<span class="journal-weekday" aria-hidden="true">${day}</span>`).join('')}${cells.join('')}</div>
                    ${calendar.total_events ? '' : '<p class="journal-none">No moments were recorded this month.</p>'}`;
                month.querySelectorAll('[data-month]').forEach(button => button.addEventListener('click', () => { view.anchor = button.dataset.month; show(); }));
                (month.querySelector('[aria-current]') ?? month.querySelector('a') ?? dialog.querySelector('[data-close]')).focus({preventScroll:true});
            } catch (error) {
                if (mine === sequence) month.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p>`;
            }
        };
        // Switching calendars opens the month of that calendar's newest day with events.
        dialog.querySelectorAll('[data-clock]').forEach(button => button.addEventListener('click', async () => {
            if (button.dataset.clock === view.clock) return;
            const mine = ++sequence;
            view.clock = button.dataset.clock;
            try {
                const latest = await api('/event-calendar/days?' + new URLSearchParams({playthrough:scope, clock:view.clock, limit:'1'}));
                if (mine !== sequence) return;
                const newest = latest.days?.[0];
                if (view.clock === 'game') view.anchor = newest && Number.isSafeInteger(newest.game_day) ? String(newest.game_day) : '0';
                else view.anchor = newest && validDate(newest.date) ? newest.date.slice(0, 7) : new Date().toISOString().slice(0, 7);
            } catch { view.anchor = view.clock === 'game' ? '0' : new Date().toISOString().slice(0, 7); }
            show();
        }));
        dialog.showModal();
        show();
    };

    const render = async () => {
        const clock = params.get('clock') || 'game';
        if (!['utc', 'game'].includes(clock)) throw new Error('Choose Tamrielic or real dates.');
        const key = clock === 'game' ? 'day' : 'date';
        const valid = value => clock === 'game' ? validGameDay(value) && Number(value) <= gameMaximum : validDate(value);
        const chosen = params.get(key);
        if (chosen !== null && !valid(chosen)) throw new Error('Invalid day in the address. Open the newest day instead.');
        const small = params.get('small') === '1';
        const scope = await loadFilters(`<input type="hidden" name="clock" value="${clock}">`);
        if (signal.aborted || !scope) return;

        // One neighbouring day with events, before or after a day; the newest day when no day is given.
        const dayKey = day => String(clock === 'game' ? day?.game_day : day?.date);
        const neighbour = async extra => {
            const list = await api('/event-calendar/days?' + new URLSearchParams({playthrough:scope, clock, limit:'1', ...extra}));
            if (list.playthrough_id !== scope || list.clock !== clock || !Array.isArray(list.days) || list.days.length > 1
                || (list.days[0] && !valid(dayKey(list.days[0])))) throw new Error('Invalid day list.');
            return list.days[0] ? dayKey(list.days[0]) : null;
        };
        const selected = chosen ?? await neighbour({});
        if (signal.aborted) return;
        if (selected === null) {
            content.innerHTML = '<p class="activity-empty">Nothing has happened in this playthrough yet. Its story starts with the first recorded event.</p>';
            return;
        }
        const [previous, next] = await Promise.all([neighbour({before:selected}), neighbour({after:selected})]);
        if (signal.aborted) return;

        const keep = small ? {small:'1'} : {};
        const dayState = {playthrough:scope, clock, [key]:selected, ...keep};
        const dayLink = value => link({playthrough:scope, clock, [key]:value, ...keep});
        const exportUrl = extra => root.dataset.apiBase + '/event-calendar/export?' + new URLSearchParams({playthrough:scope, clock, ...extra});
        const step = (value, text, label) => value === null
            ? `<span class="journal-step" aria-hidden="true">${text}</span>`
            : `<a class="journal-step" href="${escape(dayLink(value))}" aria-label="${label}" rel="${text === '‹' ? 'prev' : 'next'}">${text}</a>`;
        const calendarIcon = '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/></svg>';
        // The chapter's head: the date between the previous and next day, with the downloads tucked into a small menu.
        content.innerHTML = `<article class="journal-page"><header class="journal-head">
                <div class="journal-nav">${step(previous, '‹', 'Previous day with events')}<button type="button" class="journal-date" aria-haspopup="dialog" title="Choose a day">${calendarIcon}<span class="journal-title">${escape(clock === 'game' ? 'Loading…' : english(selected, {weekday:'long', day:'numeric', month:'long', year:'numeric'}))}</span></button>${step(next, '›', 'Next day with events')}</div>
                <details class="journal-menu"><summary>Download</summary><div><a href="${escape(exportUrl({range:'day', [key]:selected}))}">This Day (CSV)</a><a href="${escape(exportUrl({range:'all'}))}">The Whole Adventure (CSV)</a></div></details>
                <p class="journal-sub" role="status">Loading the day…</p></header>
            <div class="journal-chapter" aria-live="polite"></div></article>`;
        const page = content.querySelector('.journal-page');
        const title = page.querySelector('.journal-title');
        const sub = page.querySelector('.journal-sub');
        const chapterNode = page.querySelector('.journal-chapter');
        const opener = page.querySelector('.journal-date');
        opener.addEventListener('click', () => openCalendar(opener, {scope, clock, selected, small}));

        const dayUrl = offset => link({...dayState, offset:String(offset)});
        try {
            const {result:records, offset} = await readPage(PAGE, async offset => {
                const dayQuery = new URLSearchParams({playthrough:scope, clock, limit:String(PAGE), offset:String(offset), [key]:selected});
                const records = await api('/event-calendar/day?' + dayQuery);
                if (records.offset !== offset || !count(records.total_events)) throw new Error('Invalid day response.');
                return {...records, total:records.total_events};
            }, dayUrl);
            if (signal.aborted) return;
            if (records.playthrough_id !== scope || records.clock !== clock || records.selection !== 'happened_observations'
                || (clock === 'game' ? String(records.game_day) !== selected : records.date !== selected)
                || !Array.isArray(records.items) || records.items.length > PAGE) throw new Error('Invalid day response.');
            for (const item of records.items) {
                if (typeof item?.event_type !== 'string' || typeof item.text !== 'string' || typeof item.text_truncated !== 'boolean'
                    || !Array.isArray(item.people) || (item.location_id !== null && typeof item.location_id !== 'string')
                    || (item.location_name !== null && typeof item.location_name !== 'string')
                    || (item.game_clock !== null && typeof item.game_clock?.time !== 'string')
                    || item.people.some(person => typeof person?.player !== 'boolean' || (person.name !== null && typeof person.name !== 'string')
                        || (person.role !== null && typeof person.role !== 'string'))) throw new Error('Invalid day record.');
            }
            if (clock === 'game' && typeof records.label === 'string') title.textContent = records.label;
            else if (clock === 'game') title.textContent = 'Game day ' + selected;
            const {html, hidden} = chapter(records, small);
            const places = [...new Set(records.items.filter(item => !item.event_type.startsWith('bgl.')).map(placeOf).filter(Boolean))];
            sub.textContent = `${records.total_events} ${records.total_events === 1 ? 'moment' : 'moments'}${places.length ? ' · ' + places.slice(0, 6).join(' · ') + (places.length > 6 ? ' …' : '') : ''}`;
            const others = {...dayState};
            delete others.small;
            const moments = hidden
                ? `<p class="journal-hidden">${hidden} small ${hidden === 1 ? 'moment' : 'moments'} (doors, chairs, trades) left out. <a href="${escape(link({...others, small:'1'}))}">Show them</a></p>`
                : (small ? `<p class="journal-hidden">Small moments are shown. <a href="${escape(link(others))}">Hide them</a></p>` : '');
            chapterNode.innerHTML = `${records.total_events > PAGE ? pagination('Pages of this day', offset, Math.min(records.total_events, 1000000 + PAGE), PAGE, dayUrl) : ''}
                <div class="journal-body">${html || '<p class="journal-note">Only small moments were recorded on this day.</p>'}</div>${moments}
                <p class="journal-foot muted"><a href="${escape(root.dataset.uiBase + '/?' + new URLSearchParams({section:'roleplay', tab:'events', playthrough:scope}))}">See every event in the Events table</a>.</p>`;
        } catch (error) {
            if (!signal.aborted) { sub.textContent = ''; chapterNode.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p><a href="${escape(link(dayState))}">Retry this day</a>`; }
        }
    };
    render().catch(showError);
})();
