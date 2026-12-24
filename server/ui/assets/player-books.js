/**
 * Books read: the book.read events of the playthrough the Player page shows, newest game time first, with each
 * book's current text from the shared catalog. This replaces the retired Roleplay > Books tab.
 *
 * app.js calls window.ChimPlayerBooks.mount(container, { playthroughId, apiBase }) for the playthrough it shows
 * and unmount() when it leaves the record. Reads are GET `${apiBase}/context-event` (filtered to the playthrough and
 * book.read) and GET `${apiBase}/book/<id>` when a book is opened. Read-only; every reply is checked against the
 * playthrough before it is shown, and recorded or catalog text is only ever set as textContent.
 */
(() => {
    'use strict';
    const LIMIT = 25;
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
    const BOOK_ID = /^[1-9][0-9]*$/;
    let current = null;
    let mounts = 0;

    const element = (tag, text, className) => {
        const node = document.createElement(tag);
        if (text !== undefined && text !== null) node.textContent = text;
        if (className) node.className = className;
        return node;
    };

    const count = value => Number.isSafeInteger(value) && value >= 0;

    // One GET; any failure becomes fixed wording, so no server text reaches the page.
    const api = async (state, path) => {
        let response;
        try {
            response = await fetch(state.apiBase + path, {cache: 'no-store', headers: {Accept: 'application/json'}, signal: state.controller.signal});
        } catch (error) {
            if (state.controller.signal.aborted) throw error;
            throw new Error('The server could not be reached. Check that it is running, then retry.');
        }
        const data = await response.json().catch(() => null);
        if (!response.ok) throw new Error(`Book reads could not be loaded (HTTP ${response.status}).`);
        if (data === null || typeof data !== 'object') throw new Error('The server sent an unreadable reply. Retry.');
        return data;
    };

    // Opens one book's current catalog text inside its row, the first time the row is opened.
    const loadText = async (state, item, box) => {
        const id = String(item.payload?.book_id ?? '');
        box.replaceChildren(element('p', 'Loading the current shared text…', 'muted'));
        try {
            if (!BOOK_ID.test(id)) throw new Error('This read has no valid catalog book ID.');
            const book = (await api(state, '/book/' + encodeURIComponent(id))).item;
            if (current !== state) return;
            if (!book || typeof book.content !== 'string') throw new Error('The catalog returned no text for this book.');
            box.replaceChildren(
                element('p', 'Current shared catalog text, not a snapshot from when it was read. Game markup is shown as text.', 'muted player-books-note'),
                element('div', book.content, 'player-books-text'),
            );
        } catch (error) {
            if (current !== state || state.controller.signal.aborted) return;
            const message = element('p', error.message, 'error');
            message.setAttribute('role', 'alert');
            box.replaceChildren(message);
            box.dataset.loaded = '';
        }
    };

    const row = (state, item) => {
        const details = element('details', undefined, 'player-books-item');
        const summary = element('summary');
        const title = element('strong', item.payload?.title || 'Title not recorded');
        const meta = element('span', undefined, 'muted player-books-meta');
        const clock = item._display?.clock;
        const bits = [clock?.date && clock?.time ? `${clock.date}, ${clock.time}` : clock?.date, item.payload?.read_from ? `from ${item.payload.read_from}` : null,
            BOOK_ID.test(String(item.payload?.book_id ?? '')) ? `Book #${item.payload.book_id}` : null].filter(Boolean);
        meta.textContent = bits.join(' · ');
        if (item.recorded_at) {
            const at = new Date(item.recorded_at);
            const when = Number.isFinite(at.getTime()) ? at.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + at.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}) : item.recorded_at;
            meta.title = `Recorded ${when}, event #${item.id}`;
        }
        summary.append(title, meta);
        const box = element('div', undefined, 'player-books-body');
        details.append(summary, box);
        details.addEventListener('toggle', () => {
            if (!details.open || box.dataset.loaded) return;
            box.dataset.loaded = '1';
            loadText(state, item, box);
        });
        return details;
    };

    const limitsNote = () => {
        const details = element('details', undefined, 'player-books-limits');
        details.append(element('summary', 'What this list does not include'));
        const list = element('ul');
        for (const [label, text] of [
            ['Deleting a read or a book', 'shared catalog text is used by every read of that book; deleting a read needs its own recovery contract.'],
            ['NPC book summaries and physical diaries', 'no CHIM producer records them in this list.'],
            ['Text as it was when read', 'only the current shared catalog text is stored, not a snapshot per read.'],
        ]) {
            const item = element('li');
            item.append(element('strong', label), document.createTextNode(`: ${text}`));
            list.append(item);
        }
        details.append(list);
        return details;
    };

    const load = async (state, offset) => {
        const {view, playthroughId} = state;
        view.status.classList.replace('error', 'muted');
        view.status.textContent = 'Loading book reads…';
        view.list.setAttribute('aria-busy', 'true');
        try {
            const query = new URLSearchParams({limit: String(LIMIT), offset: String(offset), order: '-gamets',
                'filter[playthrough_id]': playthroughId, 'filter[event_type]': 'book.read'});
            const result = await api(state, '/context-event?' + query);
            if (current !== state) return;
            if (!Array.isArray(result.items) || !count(result.total)
                || result.items.some(item => !item || item.playthrough_id !== playthroughId || item.event_type !== 'book.read')) {
                throw new Error('Book reads outside this playthrough were refused.');
            }
            // An offset past the end (the list shrank) goes back once to the last page.
            if (result.items.length === 0 && result.total > 0 && offset > 0) {
                load(state, Math.floor((result.total - 1) / LIMIT) * LIMIT);
                return;
            }
            state.offset = offset;
            const end = offset + result.items.length;
            view.list.replaceChildren(...result.items.map(item => row(state, item)));
            if (result.total === 0) {
                view.status.textContent = 'No book reads are recorded in this playthrough.';
            } else {
                view.status.textContent = `${result.total} recorded read${result.total === 1 ? '' : 's'}` + (result.total > LIMIT ? ` · showing ${offset + 1}–${end}` : '') + ' · newest game time first.';
            }
            view.prev.hidden = view.next.hidden = result.total <= LIMIT;
            view.prev.disabled = offset === 0;
            view.next.disabled = end >= result.total;
        } catch (error) {
            if (current !== state || state.controller.signal.aborted) return;
            view.list.replaceChildren();
            view.status.classList.replace('muted', 'error');
            view.status.textContent = error.message;
        } finally {
            if (current === state) view.list.removeAttribute('aria-busy');
        }
    };

    const unmount = () => {
        const state = current;
        if (!state) return;
        current = null;
        state.controller.abort();
        if (state.container.isConnected) state.container.replaceChildren();
    };

    const mount = (container, {playthroughId, apiBase} = {}) => {
        unmount();
        if (!container) return;
        const id = `player-books-${++mounts}`;
        const section = element('section', undefined, 'panel player-books');
        section.id = 'player-books';
        section.setAttribute('aria-labelledby', `${id}-title`);
        const heading = element('h2', 'Books read');
        heading.id = `${id}-title`;
        section.append(heading, element('p', 'Books your character read in this playthrough. Open one to read its current text.', 'muted player-card-note'));
        container.replaceChildren(section);
        if (typeof apiBase !== 'string' || apiBase === '' || !UUID.test(String(playthroughId ?? ''))) {
            section.append(element('p', 'This playthrough cannot be read here. Reload the page.', 'error'));
            return;
        }
        const status = element('p', 'Loading book reads…', 'muted player-books-status');
        status.setAttribute('role', 'status');
        const list = element('div', undefined, 'player-books-list');
        const pager = element('div', undefined, 'player-books-pager');
        const prev = element('button', 'Newer', 'secondary');
        const next = element('button', 'Older', 'secondary');
        prev.type = next.type = 'button';
        prev.hidden = next.hidden = true;
        pager.append(prev, next);
        section.append(status, list, pager, limitsNote());
        const state = {container, apiBase, playthroughId: playthroughId.toLowerCase(), offset: 0, controller: new AbortController(), view: {status, list, prev, next}};
        current = state;
        prev.addEventListener('click', () => load(state, Math.max(0, state.offset - LIMIT)));
        next.addEventListener('click', () => load(state, state.offset + LIMIT));
        load(state, 0);
    };

    window.addEventListener('pagehide', unmount);
    window.ChimPlayerBooks = {mount, unmount};
})();
