/**
 * CHIM Diaries: one NPC's entries at a time, from three sources (asked for by the player, automatic after a wait or
 * sleep when enabled, and read-only Background Life entries). The diarist and source filter are toolbar selects, as on
 * Background Life History. The diary shows as a book (the shared journal book, journal-book.js: oldest entry first,
 * opened where the newest entry begins) or as a list (newest first). Export PDF prints the open diary as A5 journal
 * pages through the browser's print dialog.
 * The page requests speech only on Play; entry text is always set as text, never as HTML.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const mount = document.querySelector('[data-requested-diary]');
    if (!mount) return;
    const find = name => mount.querySelector(`[data-rd-${name}]`);
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
    const validCharacter = value => /^[1-9][0-9]{0,9}$/.test(value) && Number(value) <= 2147483647;
    const positive = value => Number.isSafeInteger(value) && value > 0;
    const {apiRoot, authorSource, playthroughId, sessionId} = mount.dataset;
    // Automatic after_wait/after_sleep entries are asked for only when the shell grants them (ServerBuild::TIME_SKIP_NEARBY).
    const includeAutomatic = mount.dataset.includeAutomatic === '1';
    // Where an entry came from: the tag it shows and the filter it belongs to.
    const SOURCES = {
        requested: {label: 'Asked by you', filter: 'requested'},
        after_wait: {label: 'After a wait', filter: 'automatic'},
        after_sleep: {label: 'After sleep', filter: 'automatic'},
        background_life: {label: 'Background Life', filter: 'background_life'},
    };
    const FILTERS = [['all', 'All entries'], ['requested', 'Asked by you'], ['automatic', 'Waits and sleep'], ['background_life', 'Background Life']];
    // The book and the export read the whole diary, up to the server's highest page offset (RequestedDiaryDAO::MAX_BOOK_OFFSET).
    const MAX_OFFSET = 1000;

    const status = find('status'), alertBox = find('alert');
    const book = find('book'), pickButton = find('pick'), title = find('title');
    const sub = find('sub'), filterSelect = find('filter');
    const entriesBody = find('entries'), refreshButton = find('refresh'), exportButton = find('export'), bglLink = find('bgl-link');
    const viewButtons = [...mount.querySelectorAll('[data-rd-view]')];

    /** Builds an element; string and number children become text nodes, so no value is ever parsed as HTML. */
    const el = (tag, attributes = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attributes)) {
            if (value === false || value === null || value === undefined) continue;
            if (key === 'text') node.textContent = String(value);
            else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
            else node.setAttribute(key, value === true ? '' : String(value));
        }
        for (const child of children.flat()) {
            if (child === null || child === undefined || child === false) continue;
            node.append(child instanceof Node ? child : document.createTextNode(String(child)));
        }
        return node;
    };
    const announce = message => { status.textContent = message; };
    const showAlert = message => { alertBox.replaceChildren(...(message ? [el('p', {class: 'error', text: message})] : [])); };
    const localTime = iso => {
        const date = iso ? new Date(iso) : null;
        return date && !Number.isNaN(date.getTime())
            ? el('time', {datetime: iso, title: 'Local time'}, date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'})) : 'time unknown';
    };
    const entryCount = count => `${count} ${count === 1 ? 'entry' : 'entries'}`;

    const state = {
        character: null, name: '',
        view: new URLSearchParams(window.location.search).get('view') === 'list' ? 'list' : 'book',
        // True once the loaded game changed: nothing more is read until the page reloads.
        stale: false,
        entriesLoaded: false, entriesRead: 0,
        // The chosen NPC's diary: the entries read so far (newest first), whether older ones exist, and the source filter.
        book: {entries: [], more: false, filter: 'all'},
        diarists: [], diaristsLoaded: false, diaristsRead: 0,
        // The entries the open book was laid out for, so a refresh with the same entries keeps the reader's place.
        bookKey: null,
    };

    if (!UUID.test(playthroughId || '') || !UUID.test(sessionId || '')) {
        showAlert('The page did not receive the active playthrough. Reload the page.');
        return;
    }

    // ---- Diary API ----
    const call = async (route, body) => {
        let response;
        try {
            response = await fetch(`${apiRoot}/diary/${route}`, {
                method: 'POST', cache: 'no-store', credentials: 'same-origin',
                headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-Chim-Request': 'requested-diary'},
                body: JSON.stringify(body),
            });
        } catch {
            throw Object.assign(new Error('No answer from the server.'), {code: 'network'});
        }
        const data = await response.json().catch(() => null);
        if (response.ok && data && typeof data === 'object' && !Array.isArray(data)) return data;
        const code = data && typeof data.code === 'string' ? data.code : 'unknown_answer';
        const message = data && typeof data.error === 'string' ? data.error : `The server answered ${response.status} without a diary answer.`;
        throw Object.assign(new Error(message), {code, status: response.status});
    };
    const loadScope = () => (includeAutomatic ? {playthrough_id: playthroughId, session_id: sessionId, include_automatic: true}
        : {playthrough_id: playthroughId, session_id: sessionId});
    const validBookEntry = entry => entry && typeof entry === 'object' && positive(entry.id) && typeof entry.text === 'string'
        && Object.hasOwn(SOURCES, entry.provenance) && typeof entry.game_date === 'string';
    const validDiarist = item => item && positive(item.character_id) && typeof item.name === 'string' && positive(item.entries)
        && typeof item.latest_date === 'string';
    // A load that is no longer current stops the page; the player reloads it for the game now loaded.
    const stop = message => {
        playback.stop();
        state.stale = true;
        showAlert(message);
        entriesBody.replaceChildren(el('a', {href: window.location.href, class: 'button'}, 'Reload the page'));
        setControls();
    };

    // The book clones its measured pages. Delegate clicks to the stable container.
    const playback = window.ChimDiaryAudio.create(apiRoot, (message, code) => {
        if (code === 'no_loaded_game') stop(message);
        else showAlert(message);
    });
    const playButton = id => el('button', {type: 'button', class: 'rd-play', 'data-rd-play': id,
        title: 'Read this entry aloud using the author’s voice service'}, 'Play');
    entriesBody.addEventListener('click', event => {
        const button = event.target.closest('[data-rd-play]');
        if (!button || state.stale || !state.entriesLoaded || button.closest('.rd-leaf')) return;
        showAlert('');
        playback.toggle(button, {author_kind: 'npc', character_id: state.character, entry_id: button.dataset.rdPlay,
            playthrough_id: playthroughId, session_id: sessionId});
    });

    // ---- The head: the diarist, its count and the toolbar ----
    const shownEntries = () => state.book.entries.filter(entry => state.book.filter === 'all' || SOURCES[entry.provenance].filter === state.book.filter);
    const setControls = () => {
        pickButton.disabled = state.stale || !state.diaristsLoaded;
        refreshButton.disabled = state.stale || state.character === null;
        exportButton.disabled = state.stale || !state.entriesLoaded || shownEntries().length === 0;
        for (const button of viewButtons) button.setAttribute('aria-pressed', String(button.dataset.rdView === state.view));
    };
    const lookupName = async character => {
        try {
            const response = await fetch(`${authorSource}/${character}`, {cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}});
            const data = await response.json().catch(() => null);
            const npc = data && (data.item ?? data);
            if (response.ok && npc && npc.character_id === character && typeof npc.canonical_name === 'string' && state.character === character && !state.name) {
                state.name = npc.canonical_name;
                renderCurrent();
                // The book's title page was drawn with the fallback name; redraw it at the same place.
                if (state.entriesLoaded) renderEntries({keepPlace: true});
            }
        } catch { /* The name is cosmetic; the title falls back to the NPC number. */ }
    };

    const displayName = () => state.name || `NPC #${state.character}`;
    // The author's name in already rendered text; renderCurrent refreshes it when the name arrives later.
    const authorName = () => el('span', {'data-rd-name': ''}, displayName());
    const renderCurrent = () => {
        if (state.character === null) {
            title.textContent = 'Diaries';
        } else {
            title.textContent = state.name ? `${state.name}’s diary` : `Diary of NPC #${state.character}`;
            for (const node of mount.querySelectorAll('[data-rd-name]')) node.textContent = displayName();
        }
        const link = new URL(bglLink.getAttribute('href'), window.location.href);
        if (state.character === null) link.searchParams.delete('character');
        else link.searchParams.set('character', String(state.character));
        bglLink.setAttribute('href', link.pathname + link.search);
        renderDiaristSelect();
        setControls();
    };
    // The diarist select: everyone who has written, most recent first, plus an NPC named in the address that has not.
    const renderDiaristSelect = () => {
        const options = state.diarists.map(item => el('option', {value: String(item.character_id)}, `${item.name} (${item.entries})`));
        if (state.character !== null && !state.diarists.some(item => item.character_id === state.character)) {
            options.unshift(el('option', {value: String(state.character)}, displayName()));
        }
        if (state.character === null) options.unshift(el('option', {value: ''}, state.diaristsLoaded ? 'No diaries yet' : 'Loading diarists…'));
        pickButton.replaceChildren(...options);
        pickButton.value = state.character === null ? '' : String(state.character);
    };
    const setUrl = (key, value) => {
        const url = new URL(window.location.href);
        if (value === null) url.searchParams.delete(key);
        else url.searchParams.set(key, value);
        window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
    };

    const chooseAuthor = (character, name = '', {updateUrl = true} = {}) => {
        if (state.stale) return;
        state.character = character;
        state.name = name || state.diarists.find(item => item.character_id === character)?.name || '';
        state.entriesLoaded = false;
        state.book = {entries: [], more: false, filter: 'all'};
        showAlert('');
        if (updateUrl) setUrl('character', String(character));
        renderCurrent();
        loadEntries();
        if (!state.name) lookupName(character);
        announce(`Showing the diary of ${displayName()}.`);
    };

    // ---- Entry pieces shared by the list, the book and the export ----
    // An entry splits into paragraphs at blank lines.
    const paragraphs = text => text.split(/\n\s*\n/).map(part => part.trim()).filter(Boolean);
    const entryMeta = entry => el('div', {class: 'rd-meta'},
        typeof entry.game_time === 'string' ? el('span', {class: 'rd-time'}, entry.game_time) : null,
        el('span', {class: 'rd-src', 'data-source': entry.provenance}, SOURCES[entry.provenance].label));

    // ---- List view: newest first, grouped under game dates ----
    const renderList = shown => {
        const nodes = [];
        const list = el('div', {class: 'rd-list', role: 'region', 'aria-label': 'Diary entries'});
        let day = null;
        for (const entry of shown) {
            if (!day || day.date !== entry.game_date) {
                day = {date: entry.game_date, node: el('section', {class: 'rd-day'}, el('h3', {}, entry.game_date))};
                list.append(day.node);
            }
            const meta = entryMeta(entry);
            meta.append(el('span', {}, 'Written ', localTime(entry.written_at)), playButton(entry.id));
            day.node.append(el('div', {class: 'rd-entry', 'data-source': entry.provenance}, meta,
                el('div', {class: 'rd-text'}, paragraphs(entry.text).map(part => el('p', {text: part})))));
        }
        nodes.push(list);
        if (state.book.more) nodes.push(el('button', {type: 'button', class: 'secondary-button rd-older', onclick: () => loadEntries({older: true})}, 'Older entries'));
        entriesBody.replaceChildren(...nodes);
    };

    // ---- Book view: the shared journal book (journal-book.js) ----
    let journal = null;
    const closeBook = () => { journal?.destroy(); journal = null; state.bookKey = null; };
    // The shown entries as journal entries, oldest first.
    const journalOptions = shown => ({
        name: displayName(), kicker: 'The diary of', noun: ['entry', 'entries'], label: `Diary of ${displayName()}`, announce,
        entries: [...shown].reverse().map(entry => ({id: entry.id, date: entry.game_date, time: typeof entry.game_time === 'string' ? entry.game_time : null,
            paragraphs: paragraphs(entry.text)})),
    });
    // Opens the book at the newest entry. Laid out again for the same entries (a diarist list refresh) it keeps its place.
    const renderBookView = (shown, {keepPlace = false} = {}) => {
        const key = `${state.character}|${displayName()}|${state.book.filter}|${shown.map(entry => entry.id).join(',')}`;
        if (keepPlace && journal && state.bookKey === key && entriesBody.querySelector('.rd-bookview')) return;
        closeBook();
        state.bookKey = key;
        journal = window.ChimJournalBook.mount(entriesBody, {...journalOptions(shown), open: shown[0].id,
            entryAction: playButton, onLeavePage: playback.stop});
    };

    const renderEntries = ({keepPlace = false} = {}) => {
        playback.stop();
        const {entries, more, filter} = state.book;
        const present = new Set(entries.map(entry => SOURCES[entry.provenance].filter));
        // The source filter keeps its place in the toolbar; it lists only the sources this diary has.
        filterSelect.hidden = entries.length === 0;
        filterSelect.replaceChildren(...FILTERS.filter(([key]) => key === 'all' || present.has(key)).map(([key, label]) => el('option', {value: key}, label)));
        filterSelect.value = filter;
        filterSelect.disabled = present.size < 2;
        const shown = shownEntries();
        const known = state.diarists.find(item => item.character_id === state.character);
        if (entries.length === 0) sub.textContent = '';
        else if (known) sub.textContent = `${entryCount(known.entries)} · latest ${known.latest_date}`;
        else sub.textContent = `${entries.length}${more ? '+' : ''} ${entries.length === 1 ? 'entry' : 'entries'}`;
        setControls();
        if (entries.length === 0) {
            closeBook();
            entriesBody.replaceChildren(el('p', {class: 'activity-empty'}, authorName(), ' has not written anything in this playthrough yet.'));
        } else if (shown.length === 0) {
            closeBook();
            entriesBody.replaceChildren(el('p', {class: 'activity-empty'}, 'No loaded entry matches this filter.'));
        } else if (state.view === 'book') {
            renderBookView(shown, {keepPlace});
        } else {
            closeBook();
            renderList(shown);
        }
    };

    // Reads the chosen NPC's entries, newest first: one page for the list, the whole diary for the book or the export.
    const loadEntries = async ({older = false, all = state.view === 'book'} = {}) => {
        if (state.character === null || state.stale) return false;
        playback.stop();
        const read = ++state.entriesRead;
        const character = state.character;
        book.setAttribute('aria-busy', 'true');
        refreshButton.disabled = true;
        if (!older) entriesBody.replaceChildren(el('p', {class: 'activity-empty', role: 'status'}, 'Loading entries…'));
        announce('Loading entries…');
        try {
            let entries = older ? state.book.entries : [];
            let more = false;
            do {
                const offset = entries.length;
                const data = await call('book', {...loadScope(), character_id: character, offset});
                if (read !== state.entriesRead || character !== state.character) return false;
                if (data.type !== 'diary.book' || data.character_id !== character || data.offset !== offset || typeof data.more !== 'boolean'
                    || !Array.isArray(data.entries) || !data.entries.every(validBookEntry)) {
                    throw Object.assign(new Error('The server returned an invalid diary page.'), {code: 'unknown_answer'});
                }
                entries = [...entries, ...data.entries];
                more = data.more;
            } while (all && more && entries.length <= MAX_OFFSET);
            state.entriesLoaded = true;
            state.book.entries = entries;
            state.book.more = more;
            if (!older) state.book.filter = 'all';
            renderEntries({keepPlace: older});
            announce(`Entries loaded: ${entries.length}.`);
            return true;
        } catch (error) {
            if (read !== state.entriesRead || character !== state.character) return false;
            if (error.code === 'no_loaded_game') { stop(error.message); return false; }
            const message = error.code === 'network' ? 'No answer from the server; the entries could not be loaded.' : error.message;
            const failure = [el('p', {class: 'error', role: 'alert'}, message),
                el('button', {type: 'button', class: 'secondary-button', onclick: () => loadEntries({older, all})}, 'Try again')];
            if (older) entriesBody.append(...failure);
            else entriesBody.replaceChildren(...failure);
            announce('');
            return false;
        } finally {
            if (read === state.entriesRead) {
                book.setAttribute('aria-busy', 'false');
                setControls();
            }
        }
    };

    // ---- Export: the open diary as A5 parchment pages, saved as a PDF from the browser's print dialog ----
    const exportPdf = async () => {
        if (state.character === null || state.stale) return;
        exportButton.disabled = true;
        if (state.book.more && !(await loadEntries({older: true, all: true}))) return;
        const shown = shownEntries();
        if (!shown.length) { setControls(); return; }
        announce('The print dialog is open; choose Save as PDF.');
        await window.ChimJournalBook.print({...journalOptions(shown), fileName: `Diary of ${displayName()}`, done: setControls});
    };

    // ---- Diarists: the NPCs who have written, most recent first ----
    const loadDiarists = async () => {
        const read = ++state.diaristsRead;
        try {
            const data = await call('diarists', loadScope());
            if (read !== state.diaristsRead) return;
            if (data.type !== 'diary.diarists' || !Array.isArray(data.diarists) || !data.diarists.every(validDiarist)) {
                throw Object.assign(new Error('The server returned an invalid diarist list.'), {code: 'unknown_answer'});
            }
            state.diarists = data.diarists;
        } catch (error) {
            if (read !== state.diaristsRead) return;
            if (error.code === 'no_loaded_game') { stop(error.message); return; }
            state.diarists = [];
            showAlert(`The list of diarists could not be read: ${error.code === 'network' ? 'no answer from the server' : error.message}`);
        }
        state.diaristsLoaded = true;
        if (state.character === null && state.diarists.length) {
            chooseAuthor(state.diarists[0].character_id, state.diarists[0].name, {updateUrl: false});
        } else if (state.character === null) {
            sub.textContent = '';
            filterSelect.hidden = true;
            entriesBody.replaceChildren(el('p', {class: 'activity-empty'}, 'No NPC has written a diary entry in this playthrough yet.'));
            renderCurrent();
        } else {
            if (!state.name) state.name = state.diarists.find(item => item.character_id === state.character)?.name ?? '';
            renderCurrent();
            if (state.entriesLoaded) renderEntries({keepPlace: true});
        }
    };

    // ---- Wiring ----
    pickButton.addEventListener('change', () => {
        const value = pickButton.value;
        if (validCharacter(value) && Number(value) !== state.character) chooseAuthor(Number(value));
    });
    filterSelect.addEventListener('change', () => { state.book.filter = filterSelect.value; renderEntries(); });
    for (const button of viewButtons) {
        button.addEventListener('click', () => {
            const view = button.dataset.rdView;
            if (view === state.view) return;
            state.view = view;
            setUrl('view', view === 'list' ? 'list' : null);
            // The book reads the whole diary; the list already holds the newest page.
            if (view === 'book' && state.book.more) loadEntries({older: true});
            else if (state.entriesLoaded) renderEntries();
            setControls();
        });
    }
    refreshButton.addEventListener('click', () => { loadEntries(); loadDiarists(); });
    exportButton.addEventListener('click', exportPdf);
    const initial = new URLSearchParams(window.location.search).get('character');
    if (initial !== null && validCharacter(initial)) chooseAuthor(Number(initial), '', {updateUrl: false});
    else if (initial !== null) showAlert('The NPC in the address is not a valid character ID. Choose a diarist instead.');
    renderCurrent();
    loadDiarists();
})();
