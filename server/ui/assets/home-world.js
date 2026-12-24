/*
  Home's world blocks (home.twig): the Background Life board, the latest Adventure log chapter, the newest NPC diary
  entry, the Chronicle of counts,
  rumors, the Civil War holds, the newest letter, Soulgaze picture and bard song. Each one reads what its own page reads (Background Life,
  the Adventure view in Events, Dynamic Oghma, Gallery, Songs) and draws that page's markup, so the page's own CSS styles
  it. A block stays hidden until it has something to show; a failed read leaves it hidden, and its page shows why.
  Every request is a GET: nothing here changes data, calls an AI provider or asks the game.
*/
(() => {
    'use strict';
    const root = document.querySelector('.home-page');
    if (!root) return;
    const apiRoot = root.dataset.apiRoot, apiBase = root.dataset.apiBase, uiBase = root.dataset.uiBase;
    const controller = new AbortController();
    let map = null;
    window.addEventListener('pagehide', () => { controller.abort(); map?.destroy(); }, {once: true});

    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const query = values => new URLSearchParams(values).toString();
    const block = name => root.querySelector(`[data-home-${name}]`);
    // One GET; a refused answer throws with the server's message.
    const get = async url => {
        const response = await fetch(url, {signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}});
        const data = await response.json().catch(() => ({}));
        if (!response.ok) throw new Error(data.error || 'The request failed.');
        return data;
    };
    // Writes a block's body and shows it.
    const fill = (name, html) => {
        const section = block(name);
        section.querySelector('[data-body]').innerHTML = html;
        section.hidden = false;
        return section;
    };
    const ignore = () => {};
    const GAME_DAY = 10000000;
    const dayOf = gamets => Math.floor(Number(gamets) / GAME_DAY);
    // "the player", capitalised at the start of a sentence (Dynamic Oghma's wording for {{player}}).
    const playerText = text => String(text ?? '').split('{{player}}')
        .reduce((out, part) => out + (/(^|[.!?])\s*$/.test(out) ? 'The player' : 'the player') + part);

    // ---- Background Life board (roleplay-bgl.js): the same map, roster rows and Recent feed. ----
    const STAY_WORDS = {sleep: 'sleeping at', eat: 'eating at', work: 'working at', socialize: 'with others at', relax: 'staying at'};
    const KINDS = {thought: 'Thought', diary: 'Diary', letter: 'Letter', deal: 'Deal', move: 'Move', conversation: 'Conversation', inception: 'Inception'};
    const stateOf = npc => !npc.drive ? 'own' : npc.drive.action === 'travel' ? 'travel' : 'stay';
    const doing = npc => npc.drive ? `${npc.drive.action === 'travel' ? (npc.drive.home ? 'going home to' : 'travelling to') : (STAY_WORDS[npc.drive.intent] || 'staying at')} ${npc.drive.place || '?'}${npc.drive.status === 'proposed' ? ' (sending)' : ''}` : 'on its own routine';
    const when = entry => entry.date ? `${escape(entry.date)}, ${escape(entry.time)}` : '';
    const rosterPanel = (roster, entries) => `<h2>Roster</h2>
        ${roster.length === 0 ? '<p class="bgl-muted">No NPC is on the Background Life roster yet. An NPC joins when its own Background Life setting is on in the NPC editor.</p>'
            : `<ul class="bgl-roster">${roster.map(npc => `<li><button type="button" class="bgl-row" data-npc="${escape(npc.character_id)}">
                <span class="bgl-dot bgl-${stateOf(npc)}" aria-hidden="true"></span><span class="bgl-row-name">${escape(npc.name)}</span>
                <span class="bgl-row-where">${escape(npc.place || 'Not on the map')} · ${escape(doing(npc))}</span></button></li>`).join('')}</ul>`}
        <h3>Recent</h3>
        ${entries.length === 0 ? '<p class="bgl-muted">Nothing written yet.</p>'
            : `<ul class="bgl-feed">${entries.slice(0, 5).map(entry => `<li><span class="bgl-feed-kind">${escape(KINDS[entry.kind] || entry.kind)}</span> ${entry.name ? `${escape(entry.name)}: ` : ''}${escape(String(entry.kind === 'letter' && entry.title ? entry.title : entry.text ?? '').slice(0, 220))} <span class="bgl-muted">${when(entry)}</span></li>`).join('')}</ul>`}`;

    const showBoard = async journal => {
        const roster = Array.isArray(journal.roster) ? journal.roster : [];
        const entries = Array.isArray(journal.entries) ? journal.entries : [];
        const maps = (await get(apiRoot + '/bgl/maps')).maps || [];
        // The map where most roster NPCs are, else Skyrim's (as the Background Life page picks it).
        const counts = new Map();
        for (const npc of roster) if (npc.map?.map_id) counts.set(npc.map.map_id, (counts.get(npc.map.map_id) || 0) + 1);
        const first = [...maps].sort((a, b) => (counts.get(b.id) || 0) - (counts.get(a.id) || 0))[0];
        const wanted = first && counts.get(first.id) ? first.id : 'skyrim';
        const mapData = await get(apiRoot + '/bgl/map?' + query({map: wanted}));
        const mapId = mapData.map?.id || wanted;
        const quiet = roster.length === 0 && entries.length === 0;
        const section = fill('bgl', quiet
            ? `<div class="bgl-board hd-bgl-solo"><section class="bgl-map" aria-label="Background Life map"></section></div>
                <p class="bgl-muted hd-bgl-note">No NPC is on the Background Life roster yet. An NPC joins when its own Background Life setting is on in the NPC editor.</p>`
            : `<div class="bgl-board"><section class="bgl-map" aria-label="Background Life map"></section>
                <aside class="bgl-panel" aria-label="Background Life roster">${rosterPanel(roster, entries)}</aside></div>`);
        map = window.ChimBglMap.create(section.querySelector('.bgl-map'), {
            map: mapData.map || null,
            maps: maps.filter(item => item.id === mapId).map(item => ({id: item.id, name: item.name})),
            places: Array.isArray(mapData.places) ? mapData.places : [],
            terrain: Array.isArray(mapData.terrain) ? mapData.terrain : [],
            apiRoot,
            tileUrl: name => apiRoot + '/bgl/map-tile/' + encodeURIComponent(mapId) + '/' + encodeURIComponent(name),
            onSelect: ignore,
        });
        map.setNpcs(roster.map(npc => {
            const here = npc.map?.map_id === mapId;
            return {id: npc.character_id, name: npc.name, state: stateOf(npc), doing: doing(npc), x: here ? npc.map.x : null, y: here ? npc.map.y : null,
                locationId: here && Number.isInteger(npc.location_id) ? npc.location_id : null};
        }));
        // A roster row shows its NPC on the map.
        section.querySelector('.bgl-panel')?.addEventListener('click', event => {
            const row = event.target.closest('[data-npc]');
            if (row) map.focusNpc(Number(row.dataset.npc), true);
        });
    };

    // ---- A letter came: the newest Background Life letter in the journal. ----
    const showLetter = journal => {
        const letter = (Array.isArray(journal.entries) ? journal.entries : []).find(entry => entry.kind === 'letter');
        if (!letter) return;
        const from = letter.character_id ? letter.name : 'You';
        const to = letter.recipient_character_id ? letter.recipient_name : (letter.character_id ? 'you' : '');
        fill('letter', `<div class="hd-letter">${letter.title ? `<p class="hd-letter-title">${escape(letter.title)}</p>` : ''}
            <p class="hd-letter-text">${escape(String(letter.text ?? '').slice(0, 600))}${String(letter.text ?? '').length > 600 ? '…' : ''}</p>
            <p class="hd-letter-sign">— ${escape(from)}${to ? ` to ${escape(to)}` : ''}<span>${when(letter)}</span></p></div>`);
    };

    // ---- The tale so far: the last moments of the newest game day, as the Adventure subtab tells them. ----
    const DIALOGUE = new Set(['dialogue', 'ambient_dialogue', 'menu_dialogue']);
    const ACTIONS = new Set(['npc.action', 'player.action']);
    const nameOf = person => person.player ? 'You' : (person.name || (person.character_id ? 'NPC #' + person.character_id : 'Someone'));
    const placeOf = item => item.location_name || (item.location_id === null ? null : 'Location #' + item.location_id);
    // roleplay-adventure.js chapter(): dialogue as quoted lines, places as headings, quest and Background Life notes in
    // the margin; small NPC or player actions are left out, as the Adventure subtab does by default.
    const chapter = items => {
        let html = '', place;
        for (const item of items) {
            const people = Array.isArray(item.people) ? item.people : [];
            const text = escape(item.text);
            const where = placeOf(item);
            const time = item.game_clock ? item.game_clock.time : '';
            if (item.event_type === 'quest.objective_displayed') {
                html += `<aside class="journal-aside journal-quest"><b>Journal updated</b><span>${text || 'A quest objective was shown.'}</span></aside>`;
                continue;
            }
            if (['bgl.thought', 'bgl.travel', 'bgl.diary', 'bgl.conversation', 'bgl.trade'].includes(item.event_type)) {
                const who = people[0] ? nameOf(people[0]) : 'Someone';
                html += `<aside class="journal-aside journal-elsewhere"><b>${item.event_type === 'bgl.thought' ? `Unspoken · ${escape(who)}` : 'Background Life'}</b><span>${text}</span></aside>`;
                continue;
            }
            if (ACTIONS.has(item.event_type) || item.event_type === 'location') continue;
            if (where !== null && where !== place) {
                place = where;
                html += `<h4 class="journal-place">${escape(where)}${time ? ` <time>${escape(time)}</time>` : ''}</h4>`;
            }
            if (DIALOGUE.has(item.event_type)) {
                const speaker = people.find(person => person.role === 'speaker') ?? null;
                html += `<p class="journal-say${item.event_type === 'ambient_dialogue' ? ' journal-overheard' : ''}${speaker?.player ? ' journal-you' : ''}">${speaker ? `<b>${escape(nameOf(speaker))}</b>: ` : ''}“${text}”</p>`;
            } else html += `<p class="journal-note">${text}</p>`;
        }
        return html;
    };
    const TALE_MOMENTS = 40;
    const showTale = async scope => {
        const days = await get(apiBase + '/event-calendar/days?' + query({playthrough: scope, clock: 'game', limit: 1}));
        const day = Array.isArray(days.days) ? days.days[0] : null;
        if (!day) return;
        const base = {playthrough: scope, clock: 'game', day: day.game_day};
        const head = await get(apiBase + '/event-calendar/day?' + query({...base, limit: 1, offset: 0}));
        const offset = Math.max(0, Number(head.total_events || 0) - TALE_MOMENTS);
        const records = await get(apiBase + '/event-calendar/day?' + query({...base, limit: TALE_MOMENTS, offset}));
        const html = chapter(Array.isArray(records.items) ? records.items : []);
        if (!html) return;
        const section = fill('tale', `<div class="journal-page hd-journal"><div class="journal-head"><span class="journal-title">${escape(records.label || day.label)}</span>
            <p class="journal-sub">The latest moments of the day</p></div><div class="journal-body">${html}</div></div>`);
        section.querySelector('[data-tale-link]').href = uiBase + '/?' + query({section: 'roleplay', tab: 'events', view: 'adventure', ...base});
        // The newest moment is last, so the capped page opens at its end.
        const page = section.querySelector('.hd-journal');
        page.scrollTop = page.scrollHeight;
    };

    // ---- Whispers in the holds: live and spreading rumors (Dynamic Oghma). ----
    const HOLDS = new Set(['haafingar', 'hjaalmarch', 'pale', 'winterhold', 'eastmarch', 'rift', 'falkreath', 'reach', 'whiterun', 'solstheim', 'common']);
    const tagName = tag => tag.split('_').filter(Boolean).map(word => word[0].toUpperCase() + word.slice(1)).join(' ');
    const showRumors = async () => {
        const data = await get(apiBase + '/oghma-updates/rumors?' + query({limit: 4, offset: 0, 'filter[status]': 'live,pending'}));
        counted('rumors', data.summary?.states?.live);
        const items = Array.isArray(data.items) ? data.items : [];
        if (!items.length) return;
        const now = Number.isSafeInteger(data.now_gamets) ? dayOf(data.now_gamets) : null;
        const ago = gamets => {
            if (now === null || !Number.isSafeInteger(gamets)) return '';
            const days = now - dayOf(gamets);
            return days <= 0 ? 'today' : days === 1 ? 'yesterday' : `${days} days ago`;
        };
        fill('rumors', `<ul class="hd-rumors">${items.map(item => {
            const heard = (Array.isArray(item.witnesses) ? item.witnesses : []).filter(tag => !HOLDS.has(tag)).map(tagName);
            const facts = [item.reason?.place, heard.length ? `heard by ${heard.slice(0, 3).join(', ')}${heard.length > 3 ? ` +${heard.length - 3}` : ''}` : '', ago(item.gamets)].filter(Boolean);
            return `<li><span class="hd-rumor-text">${escape(playerText(item.text))}</span>${facts.length ? `<span class="hd-rumor-meta">${escape(facts.join(' · '))}</span>` : ''}</li>`;
        }).join('')}</ul>`);
    };

    // ---- The war: Civil War hold control (Dynamic Oghma World State), the same hold chips. ----
    const SIDES = {imperial: 'Imperial', sons: 'Stormcloak'};
    const showWar = async () => {
        const data = await get(apiBase + '/oghma-updates/world-state');
        const holds = Array.isArray(data.holds) ? data.holds : [];
        if (!data.playthrough_active || !holds.length) return;
        const count = side => holds.filter(hold => hold.side === side).length;
        fill('war', `<div class="oghma-ws"><p class="hd-war-count"><span class="oghma-ws-side is-imperial">${count('imperial')} Imperial</span> · <span class="oghma-ws-side is-sons">${count('sons')} Stormcloak</span></p>
            <ul class="oghma-ws-holds">${holds.map(hold => {
                const side = SIDES[hold.side] ? hold.side : '';
                const taken = Number.isSafeInteger(hold.gamets) ? `${hold.changed ? 'Taken' : 'Retaken'} day ${dayOf(hold.gamets)}` : '';
                return `<li class="oghma-ws-hold${side ? ' is-' + side : ''}${hold.changed ? ' is-changed' : ''}" title="${escape(playerText(hold.text) || `${hold.name}: ${SIDES[side] || 'unknown'}`)}">
                    <span class="oghma-ws-hold-name">${escape(hold.name)}</span><span class="oghma-ws-hold-side">${escape(taken || SIDES[side] || 'Unknown')}</span>
                    ${hold.jarl ? `<span class="oghma-ws-hold-jarl">${escape(hold.jarl.name ? 'Jarl ' + hold.jarl.name : 'No Jarl')}</span>` : ''}</li>`;
            }).join('')}</ul></div>`);
    };

    // ---- Soulgaze: the newest picture an NPC or the player captured in this playthrough (Gallery). Automatic NPC
    // portraits are captures too, so the newest few are read and the first that is not a portrait is shown. ----
    const showSoulgaze = async scope => {
        const data = await get(apiBase + '/gallery?' + query({limit: 12, offset: 0, playthrough: scope, media: 'image', source: 'captures'}));
        // The tile counts every picture in the Soulgaze library (captures, portraits and the rest), not only captures.
        const library = await get(apiBase + '/gallery?' + query({limit: 1, offset: 0, playthrough: scope, media: 'image'}));
        counted('soulgaze', library.total);
        const item = (Array.isArray(data.items) ? data.items : []).find(entry => entry.source !== 'portrait') ?? null;
        if (!item?.image_id) return;
        const title = item.subject_name || item.location_name || 'Soulgaze';
        fill('soulgaze', `<figure class="hd-soulgaze"><img src="${escape(apiRoot + '/gallery/file/' + encodeURIComponent(item.image_id))}" alt="${escape(item.description || title)}" loading="lazy">
            <figcaption><b>${escape(title)}</b>${item.location_name && item.location_name !== title ? ` · ${escape(item.location_name)}` : ''}${item.description ? `<span>${escape(String(item.description).slice(0, 160))}</span>` : ''}</figcaption></figure>`);
    };

    // ---- Last song: the newest bard performance of this playthrough (Songs), with its recording. ----
    const showSong = async scope => {
        const data = await get(apiRoot + '/music/songs?' + query({offset: 0, playthrough_id: scope}));
        counted('songs', data.total);
        const song = Array.isArray(data.items) ? data.items[0] : null;
        if (!song) return;
        const lines = String(song.lyrics ?? '').split('\n').map(line => line.trim()).filter(Boolean).slice(0, 3);
        const facts = [song.performer, song.location, song.game_date].filter(Boolean);
        fill('song', `<div class="hd-song"><p class="hd-song-title">${escape(song.title || 'Untitled song')}</p>
            ${facts.length ? `<p class="hd-song-meta">${escape(facts.join(' · '))}</p>` : ''}
            ${lines.length ? `<p class="hd-song-lyrics">${lines.map(escape).join('<br>')}</p>` : ''}
            <audio controls preload="none" src="${escape(apiRoot + '/music/songs?' + query({audio: song.id}))}"></audio></div>`);
    };

    // ---- Chronicle: this playthrough in numbers, from counts CHIM already keeps. Home's summary read (home.js,
    // chimhome:summary) gives the recorded events, memories, diary pages, books and deaths; the calendar, NPC and
    // dialogue reads give their totals; rumors, Soulgaze and songs report theirs as their cards load. A count the server
    // does not report stays out, and so does a zero, except the three that describe any playthrough. Drawn once, after
    // every count has answered or failed. ----
    const counts = {};
    const counted = (key, value) => { if (Number.isSafeInteger(Number(value)) && value !== null && value !== '') counts[key] = Number(value); };
    const summary = new Promise(resolve => {
        root.addEventListener('chimhome:summary', event => resolve(event.detail ?? null), {once: true});
        window.setTimeout(() => resolve(null), 15000);
    });
    const STATS = [
        ['days', 'Days in Skyrim', '/?section=roleplay&tab=events&view=adventure'],
        ['npcs', 'CHIM NPCs', '/configuration?tab=npc#entity/npc'],
        ['lines', 'Conversation lines', '/?section=roleplay&tab=events'],
        ['player', 'Your words', '/?section=roleplay&tab=events'],
        ['memories', 'Memories', '/?section=roleplay&tab=memory'],
        ['diary', 'Player diary pages', '/configuration?tab=player'],
        ['books', 'Books read', '/?section=roleplay&tab=events'],
        ['deaths', 'Deaths seen', '/?section=roleplay&tab=events'],
        ['rumors', 'Rumors spreading', '/configuration?tab=oghma&view=gameplay&list=rumors#entries'],
        ['soulgaze', 'Soulgaze pictures', '/?section=roleplay&tab=soulgaze'],
        ['songs', 'Songs sung', '/?section=roleplay&tab=bardsongs'],
    ];
    const showChronicle = async (scope, cards) => {
        const total = url => get(url).then(data => data.total);
        const reads = [
            get(apiBase + '/event-calendar/days?' + query({playthrough: scope, clock: 'game', limit: 100}))
                .then(data => counted('days', Array.isArray(data.days) ? data.days.length : null)),
            total(apiBase + '/npc?' + query({limit: 1})).then(value => counted('npcs', value)),
            total(apiBase + '/context-event?' + query({'filter[playthrough_id]': scope, 'filter[event_type]': 'dialogue', limit: 1})).then(value => counted('lines', value)),
            summary.then(data => {
                if (!data) return;
                counted('player', data.events?.player_input);
                counted('books', data.events?.book_read);
                counted('deaths', data.events?.death);
                counted('memories', data.memory?.count);
                counted('diary', data.diary?.eligible_count);
            }),
            ...cards,
        ];
        await Promise.allSettled(reads);
        const always = new Set(['days', 'npcs', 'lines']);
        const shown = STATS.filter(([key]) => Object.hasOwn(counts, key) && (counts[key] > 0 || always.has(key)));
        // The tiles join the Chronicle's grid after its four detail counts (home.js).
        block('chronicle').querySelector('[data-chronicle]').insertAdjacentHTML('beforeend', shown.map(([key, label, href]) => `<a class="hd-chronicle-tile" href="${escape(uiBase + href)}">
            <span class="hd-chronicle-value">${escape(counts[key].toLocaleString())}</span><span class="hd-chronicle-label">${escape(label)}</span></a>`).join(''));
    };

    // The newest NPC diary entry on a small parchment page; the arrows step through each diarist's newest entry, most
    // recent writer first (api/v1/diary diarists and book, the reads CHIM Diaries makes, with its request marker).
    // Automatic wait and sleep entries exist only on builds that write them, so asking for them is harmless elsewhere.
    const showNpcDiary = async (scope, session) => {
        if (!session) return;
        const post = async (route, body) => {
            const response = await fetch(apiRoot + '/diary/' + route, {method: 'POST', signal: controller.signal, cache: 'no-store', credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-Chim-Request': 'requested-diary'},
                body: JSON.stringify({playthrough_id: scope, session_id: session, include_automatic: true, ...body})});
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw new Error(data.error || 'The request failed.');
            return data;
        };
        const diarists = (await post('diarists', {})).diarists ?? [];
        if (!diarists.length) return;
        const section = fill('npc-diary', '<div class="hd-npc-diary"><div class="hd-npc-diary-page" data-page></div><div class="hd-npc-diary-nav"><button type="button" class="hd-btn hd-btn-small" data-step="-1" aria-label="Newer diarist">‹</button><span data-where></span><button type="button" class="hd-btn hd-btn-small" data-step="1" aria-label="Older diarist">›</button></div></div>');
        const page = section.querySelector('[data-page]'), where = section.querySelector('[data-where]'), link = section.querySelector('[data-npc-diary-link]');
        const newest = new Map();
        let at = 0;
        const show = async () => {
            const diarist = diarists[at];
            where.textContent = `${at + 1} of ${diarists.length}`;
            section.querySelector('[data-step="-1"]').disabled = at === 0;
            section.querySelector('[data-step="1"]').disabled = at === diarists.length - 1;
            link.href = uiBase + '/?' + query({section: 'roleplay', tab: 'diaries', character: diarist.character_id});
            if (!newest.has(diarist.character_id)) newest.set(diarist.character_id, (await post('book', {character_id: diarist.character_id, offset: 0})).entries?.[0] ?? null);
            if (diarists[at] !== diarist) return;
            const entry = newest.get(diarist.character_id);
            const text = String(entry?.text ?? '').split(/\n\s*\n/).map(part => part.trim()).filter(Boolean);
            page.innerHTML = `<p class="hd-npc-diary-name">${escape(diarist.name)}</p><p class="hd-npc-diary-date">${escape([entry?.game_date, entry?.game_time].filter(Boolean).join(' · '))}</p>
                <div class="hd-npc-diary-text">${text.map(part => `<p>${escape(part)}</p>`).join('')}</div>`;
        };
        section.querySelectorAll('[data-step]').forEach(button => button.addEventListener('click', () => {
            const next = at + Number(button.dataset.step);
            if (next < 0 || next >= diarists.length) return;
            at = next;
            show().catch(ignore);
        }));
        await show();
    };

    // Every block waits for Home's playthrough read (home.js), so all of them describe the same playthrough.
    root.addEventListener('chimhome:playthrough', event => {
        const scope = event.detail?.scope;
        if (!scope || controller.signal.aborted) return;
        const journal = get(apiRoot + '/bgl/journal?' + query({limit: 200}));
        journal.then(showBoard).catch(ignore);
        journal.then(showLetter).catch(ignore);
        showTale(scope).catch(ignore);
        showNpcDiary(scope, event.detail?.session).catch(ignore);
        showWar().catch(ignore);
        const cards = [showRumors(), showSoulgaze(scope), showSong(scope)];
        for (const card of cards) card.catch(ignore);
        showChronicle(scope, cards).catch(ignore);
    }, {once: true});
})();
