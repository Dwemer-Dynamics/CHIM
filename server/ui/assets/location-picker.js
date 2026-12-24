/**
 * A search box over the location catalog, for a setting that stores a place by its name (bgl.home in the NPC editor).
 *
 *   const picker = ChimLocationPicker.attach(input, {apiBase, label});
 *   picker.element                 the wrapper that now holds the input and its list
 *   await picker.resolve(name)     {ok, name}: the listed name it matches, '' for none, ok false when the list could not be read
 *
 * It reads GET {apiBase}/locations?q= (managers/LocationManager/README.md) while typing and writes only the input's value.
 * It offers what BglDrive::placeNamed() accepts: game locations, and custom ones typed City, Town or Home that lie in
 * another location; places hidden from prompts are left out. The stored value is a name, so places sharing one are
 * offered once, as the one the server takes: a game location first, then the lowest ID.
 */
window.ChimLocationPicker = (() => {
    'use strict';
    const LIMIT = 200, SHOWN = 50, QUERY_MAX = 80, TYPING_MS = 200, WAIT_MS = 10000;
    const PLACE_TAGS = ['City', 'Town', 'Home']; // LocationTags::BGL_PLACE_TAGS
    let nextId = 0;

    const fold = text => String(text ?? '').trim().replace(/\s+/g, ' ').toLowerCase();
    const usable = item => item && typeof item.name === 'string' && item.name.trim() !== '' && !item.hidden
        && (item.kind === 'game' || (item.parent && Array.isArray(item.tags) && item.tags.some(tag => PLACE_TAGS.includes(tag))));
    const serverOrder = (a, b) => (a.kind === 'game' ? 0 : 1) - (b.kind === 'game' ? 0 : 1) || Number(a.location_id) - Number(b.location_id);
    const oncePerName = items => {
        const seen = new Map();
        for (const item of items.filter(usable).sort(serverOrder)) if (!seen.has(fold(item.name))) seen.set(fold(item.name), item);
        return [...seen.values()];
    };
    // Where the place is and what it is, to tell similar names apart.
    const detail = item => [
        [...new Set([item.parent?.name, item.hold?.name].filter(name => name && fold(name) !== fold(item.name)))].join(', '),
        (Array.isArray(item.tags) ? item.tags : []).slice(0, 3).join(', '),
    ].filter(Boolean).join(' · ');

    const attach = (input, {apiBase, label = 'Locations'}) => {
        const id = 'location-picker-' + (++nextId);
        const element = document.createElement('div');
        element.className = 'location-picker';
        const list = document.createElement('ul');
        list.id = id; list.className = 'location-picker-list'; list.hidden = true;
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', label);
        const note = document.createElement('p');
        note.className = 'location-picker-note'; note.hidden = true;
        note.setAttribute('role', 'status');
        const popup = document.createElement('div');
        popup.className = 'location-picker-popup'; popup.hidden = true;
        popup.append(list, note);
        element.append(input, popup);
        for (const [key, value] of Object.entries({role: 'combobox', autocomplete: 'off', spellcheck: 'false',
            'aria-autocomplete': 'list', 'aria-expanded': 'false', 'aria-controls': id})) input.setAttribute(key, value);

        let options = [], active = -1, timer = null, request = 0, abort = null;
        const read = async (query, signal) => {
            const response = await fetch(apiBase + '/locations?' + new URLSearchParams({q: Array.from(query).slice(0, QUERY_MAX).join(''), limit: String(LIMIT)}),
                {cache: 'no-store', headers: {Accept: 'application/json'}, signal});
            const data = await response.json();
            if (!response.ok || !Array.isArray(data?.items)) throw new Error('unreadable location list');
            return data;
        };
        const close = () => {
            clearTimeout(timer); abort?.abort(); abort = null; ++request;
            popup.hidden = true; active = -1;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        };
        const say = text => { note.textContent = text; note.hidden = text === ''; };
        const setActive = index => {
            active = index;
            [...list.children].forEach((row, at) => row.setAttribute('aria-selected', String(at === index)));
            const row = list.children[index];
            if (!row) { input.removeAttribute('aria-activedescendant'); return; }
            input.setAttribute('aria-activedescendant', row.id);
            row.scrollIntoView({block: 'nearest'});
        };
        const choose = index => {
            if (!options[index] || input.disabled) return;
            input.value = options[index].name;
            close();
        };
        const draw = (data, query) => {
            const wanted = fold(query);
            const rank = item => { const name = fold(item.name); return name === wanted ? 0 : name.startsWith(wanted) ? 1 : name.includes(wanted) ? 2 : 3; };
            const found = oncePerName(data.items).sort((a, b) => rank(a) - rank(b) || a.name.localeCompare(b.name));
            options = found.slice(0, SHOWN);
            list.replaceChildren(...options.map((item, index) => {
                const row = document.createElement('li'), name = document.createElement('span'), where = document.createElement('small');
                row.id = `${id}-${index}`;
                row.setAttribute('role', 'option');
                name.textContent = item.name; where.textContent = detail(item);
                row.append(name, where);
                return row;
            }));
            list.hidden = options.length === 0;
            setActive(-1);
            say(!options.length ? (wanted ? 'No location matches.' : 'No locations yet. Send them from the game first (see the Locations page).')
                : found.length > SHOWN || data.total > data.items.length ? 'Type to narrow the list.' : '');
        };
        const search = async query => {
            clearTimeout(timer); abort?.abort();
            const mine = ++request, controller = abort = new AbortController();
            const limit = setTimeout(() => controller.abort(), WAIT_MS);
            popup.hidden = false;
            input.setAttribute('aria-expanded', 'true');
            if (!options.length) say('Loading locations…');
            try {
                const data = await read(query, controller.signal);
                if (mine !== request) return;
                draw(data, query);
                popup.scrollIntoView({block: 'nearest'});
            } catch {
                if (mine !== request) return;
                options = []; list.replaceChildren(); list.hidden = true; setActive(-1);
                say('The locations could not be read. You can still type the name.');
            } finally { clearTimeout(limit); }
        };
        // Opening shows every place, not only those matching the name already chosen, and marks that name so typing replaces it.
        const open = () => {
            if (!popup.hidden || input.disabled || input.readOnly) return;
            input.select();
            search('');
        };

        input.addEventListener('click', open);
        input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(() => search(input.value), TYPING_MS); });
        input.addEventListener('blur', close);
        input.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                if (popup.hidden) { open(); return; }
                if (!options.length) return;
                const step = event.key === 'ArrowDown' ? 1 : -1;
                setActive(active < 0 ? (step > 0 ? 0 : options.length - 1) : (active + step + options.length) % options.length);
            } else if (event.key === 'Enter' && !popup.hidden && active >= 0) {
                // Enter takes the marked place; the owner's own Enter (save) waits for the next press.
                event.preventDefault(); event.stopImmediatePropagation();
                choose(active);
            } else if (event.key === 'Escape' && !popup.hidden) {
                // Only the list closes, not the dialog around it.
                event.preventDefault(); event.stopPropagation();
                close();
            }
        });
        // Keep the focus in the box, so a press on the list or its scroll bar does not close it.
        popup.addEventListener('mousedown', event => event.preventDefault());
        list.addEventListener('click', event => {
            const row = event.target.closest('[role="option"]');
            if (row) choose([...list.children].indexOf(row));
        });

        const resolve = async name => {
            const wanted = fold(name), controller = new AbortController();
            const limit = setTimeout(() => controller.abort(), WAIT_MS);
            try {
                const items = (await read(name, controller.signal)).items;
                const shown = oncePerName(items).find(item => fold(item.name) === wanted);
                // A renamed game location still answers to the game's own name (BglDrive::namedAs()).
                const own = shown ?? items.filter(usable).find(item => fold(item.game_name) === wanted);
                return {ok: true, name: own ? own.name : ''};
            } catch { return {ok: false, name: ''}; } finally { clearTimeout(limit); }
        };
        return {element, resolve, close};
    };
    return {attach};
})();
