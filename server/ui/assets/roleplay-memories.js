/**
 * Memories: what NPCs remember in one playthrough, as a book or as a list.
 * Book (the default): the chosen NPC's memories as a handwritten journal, oldest first (journal-book.js), with Export PDF;
 * without a chosen NPC it offers the NPCs who own recent memories. List (?layout=list): the memories manager below.
 *
 * Memories manager: a read-only NPC timeline of native memory records within one playthrough.
 * A named NPC picker narrows the timeline to the memories that NPC knows (known_by, applied server-side); without it
 * the administrator view of every record remains. Administrative scope filters stay under a Filters disclosure and keep
 * their URL parameters. The inspector shows stored text, origin and captured recall evidence; Digests lists stored
 * middle-term digest versions for the chosen NPC when that scoped read exists. This script only reads; editing,
 * forgetting, Undo and digest changes are added by roleplay-memory-edits.js through the chim:memory-* events below.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.roleplay-page'), content = document.querySelector('#roleplay-content');
    if (!root || !content) return;
    const params = new URLSearchParams(window.location.search);
    const uiBase = root.dataset.uiBase || '';
    const PAGE = 50;
    // The book reads at most this many memories of one NPC, newest first, then lays them out oldest first.
    const BOOK_LIMIT = 500;
    // List rows carry at most this many characters of text (MemoryRecordDAO); a longer memory is read whole for the book.
    const PREVIEW_CHARS = 400;
    const escape = value => String(value ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const validScope = value => /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
    const validCharacter = value => /^[1-9][0-9]*$/.test(value) && value.length <= 10 && Number(value) <= 2147483647;
    const validId = value => typeof value === 'string' && /^[1-9][0-9]*$/.test(value) && (value.length < 19 || (value.length === 19 && value <= '9223372036854775807'));
    const validGamets = value => (typeof value === 'string' && /^(0|-?[1-9][0-9]{0,18})$/.test(value)) || Number.isSafeInteger(value);
    const textLimit = value => Array.from(value).length <= 128 && !value.includes('\0');
    const narrow = window.matchMedia('(max-width: 900px)');
    const pageController = new AbortController();
    let disposed = false;

    /** GET only; errors carry the HTTP status so 404 "unavailable" differs from a retryable failure. */
    const api = async (path,signal=pageController.signal) => {
        const response = await fetch(root.dataset.apiBase + path,{signal,cache:'no-store',headers:{Accept:'application/json'}});
        let data = null;
        try { data = await response.json(); } catch { data = null; }
        if (!response.ok || data === null || typeof data !== 'object') {
            const error = new Error((data && typeof data.error === 'string' && data.error) || (response.ok ? 'The server answered with unreadable data.' : 'Memory records could not be loaded (HTTP ' + response.status + ').'));
            error.status = response.status; throw error;
        }
        return data;
    };
    const aborted = error => error?.name === 'AbortError';

    // Only same-origin links under this UI prefix are offered as source links.
    const safeUiLink = value => {
        if (typeof value !== 'string' || value === '' || value.length > 2048) return null;
        try {
            const url = new URL(value,window.location.href);
            if (url.origin !== window.location.origin || !['http:','https:'].includes(url.protocol)) return null;
            return url.pathname === uiBase + '/' || url.pathname.startsWith(uiBase + '/') ? url.href : null;
        } catch { return null; }
    };
    const sourceLabel = type => ({context:'Scene episode',events:'Scene episode',individual:'Reflection',bgl_diary:'Diary',npc_diary:'Diary',diary:'Diary',bgl_letter:'Letter',letter:'Letter',editor_event:'Injected event'}[type] || (type ? 'Source: ' + type : 'Unknown source'));
    const scopeLabel = item => item.owner_character_id === null
        ? 'Shared' + (item.character_count === null ? '' : ' · ' + item.character_count + (item.character_count === 1 ? ' person' : ' people'))
        : 'Private to ' + (item.owner_name || 'character #' + item.owner_character_id);
    const compareGamets = (a,b) => { try { const x = BigInt(a), y = BigInt(b); return x < y ? 1 : x > y ? -1 : 0; } catch { return 0; } };
    window.addEventListener('pagehide',event=>{ if (!event.persisted) { disposed = true; pageController.abort(); } });

    const render = async () => {
        const explicit = params.has('playthrough') ? params.get('playthrough').toLowerCase() : null;
        if (explicit !== null && explicit !== '' && !validScope(explicit)) throw new Error('Invalid playthrough ID.');
        const filters = {owner:params.get('owner') ?? 'all',character:params.get('character') ?? '',q:params.get('q') ?? '',source:params.get('source') ?? '',status:params.get('status') ?? 'active'};
        if (!['active','forgotten','all'].includes(filters.status)) filters.status = 'active';
        const knownBy = params.get('known_by') ?? '';
        if ((!['all','public'].includes(filters.owner) && !validCharacter(filters.owner)) || (filters.character && !validCharacter(filters.character))) throw new Error('Enter a valid private owner or participant NPC ID.');
        if (knownBy && !validCharacter(knownBy)) throw new Error('Choose a valid NPC.');
        if (![filters.q,filters.source].every(textLimit)) throw new Error('Search/source filters must be at most 128 characters without NUL.');
        const rawOffset = params.get('offset') ?? '0';
        if (!/^(0|[1-9][0-9]*)$/.test(rawOffset) || Number(rawOffset) > 1000000) throw new Error('Invalid memory page offset.');
        const offset = Number(rawOffset);
        // The NPC name in the URL is only a label for the chosen ID; it is confirmed against the catalog below.
        let npcName = knownBy ? Array.from(params.get('npc') ?? '').slice(0,200).join('') : '';
        const requestedMemory = validId(params.get('memory') ?? '') ? params.get('memory') : null;
        let view = params.get('view') === 'digests' && knownBy ? 'digests' : 'timeline';
        const layout = params.get('layout') === 'list' ? 'list' : 'book';

        const [first,active] = await Promise.all([api('/playthrough?limit=500'),api('/playthrough?limit=2&filter[active]=true')]);
        const choices = [...first.items];
        while (choices.length < first.total) {
            const next = await api('/playthrough?limit=500&offset=' + choices.length);
            if (!next.items.length) throw new Error('Playthroughs changed while loading. Reload this page.');
            choices.push(...next.items);
        }
        if (disposed) return;
        if (new Set(choices.map(item=>item.playthrough_id)).size !== choices.length) throw new Error('Playthroughs changed while loading. Reload this page.');
        const scope = explicit || (active.total === 1 ? active.items[0]?.playthrough_id : null) || null;
        if (scope && !validScope(scope)) throw new Error('Invalid saved playthrough ID.');
        const unknownScope = scope && !choices.some(item=>item.playthrough_id === scope);
        const privateOwner = !['all','public'].includes(filters.owner);
        const adminFilterCount = [filters.owner !== 'all', filters.character !== '', filters.source !== '', filters.status !== 'active'].filter(Boolean).length;
        const npcChip = () => knownBy
            ? `<span class="memory-npc-chosen"><span data-npc-name>${escape(npcName || 'Character')}</span> <small>#${escape(knownBy)}</small></span><button type="button" class="memory-npc-clear" data-npc-clear>Show all NPCs</button>`
            : '<span class="memory-npc-chosen memory-npc-all">All NPCs</span>';

        content.innerHTML = `<div class="memory-overview${layout === 'book' ? ' is-book' : ''}">
<form class="memory-filters" action="${escape(uiBase + '/')}" method="get" novalidate>
<input type="hidden" name="section" value="roleplay"><input type="hidden" name="tab" value="memory">
<input type="hidden" name="known_by" value="${escape(knownBy)}"><input type="hidden" name="npc" value="${escape(npcName)}">
<div class="memory-filter-row">
<div class="memory-modebar"><div class="rd-views" role="group" aria-label="View">
<button type="button" class="btn-secondary" data-layout="book" aria-pressed="${layout === 'book'}">Book</button><button type="button" class="btn-secondary" data-layout="list" aria-pressed="${layout === 'list'}">List</button></div>
<button type="button" class="secondary-button" data-memory-export hidden disabled title="Opens the print dialog; choose Save as PDF">Export PDF</button></div>
<label>Save<select name="playthrough" required>${window.SaveLabel.options(choices, scope)}</select></label>
<div class="memory-npc" role="group" aria-labelledby="memory-npc-label"><span class="memory-npc-label" id="memory-npc-label">Showing</span><span class="memory-npc-current" data-npc-current>${npcChip()}</span>
<div class="memory-npc-search"><input type="search" data-npc-query maxlength="128" autocomplete="off" placeholder="Find an NPC by name" aria-label="Find an NPC by name" aria-controls="memory-npc-results" aria-describedby="memory-npc-hint"><span class="visually-hidden" id="memory-npc-hint">Results appear below as you type. Press Down to move into them.</span>
<ul class="memory-npc-results" id="memory-npc-results" aria-label="Matching NPCs" hidden></ul></div></div>
</div>
<div class="memory-filter-row">
<label class="memory-search"><input type="search" aria-label="Search text or tags" placeholder="Search text or tags" name="q" maxlength="128" value="${escape(filters.q)}"></label><button type="submit">Search</button>
<details class="memory-more-filters"${adminFilterCount ? ' open' : ''}><summary>Filters${adminFilterCount ? ` <span class="memory-filter-count chim-keep-case">(${adminFilterCount} active)</span>` : ''}</summary><div class="memory-more-body">
<label>Visibility<select name="owner_mode"><option value="all">All, including private</option><option value="public"${filters.owner === 'public' ? ' selected' : ''}>Public records only</option><option value="private"${privateOwner ? ' selected' : ''}>One private owner</option></select></label>
<label data-owner>Private Owner NPC ID<input name="owner_id" type="number" min="1" max="2147483647" value="${privateOwner ? escape(filters.owner) : ''}"></label>
<label>Show<select name="status"><option value="active">Remembered</option><option value="forgotten"${filters.status === 'forgotten' ? ' selected' : ''}>Forgotten</option><option value="all"${filters.status === 'all' ? ' selected' : ''}>Remembered and forgotten</option></select></label>
<details class="memory-advanced-filters"${filters.character || filters.source ? ' open' : ''}><summary>Advanced</summary><div class="memory-more-body">
<label>Involving NPC ID<input name="character" type="number" min="1" max="2147483647" value="${escape(filters.character)}"></label>
<label>Source Type<input name="source" maxlength="128" value="${escape(filters.source)}" placeholder="Any source"></label></div></details></div></details>
</div>
<p role="alert" data-filter-error></p>
</form></div>
<p class="memory-live" role="status" data-memory-status></p>`;

        const form = content.querySelector('form.memory-filters');
        // The chosen save shows as a chip; "Switch save" reveals the select (save-label.js).
        window.SaveLabel.collapse(form.elements.namedItem('playthrough'), choices, {apiBase:root.dataset.apiBase});
        const status = content.querySelector('[data-memory-status]');
        const filterError = form.querySelector('[data-filter-error]');
        const syncOwner = () => { const selected = form.elements.namedItem('owner_mode').value === 'private'; form.querySelector('[data-owner]').hidden = !selected; const input = form.elements.namedItem('owner_id'); input.disabled = !selected; input.required = selected; };
        form.elements.namedItem('owner_mode').addEventListener('change',syncOwner); syncOwner();
        form.addEventListener('submit',event=>{
            event.preventDefault();
            filterError.textContent = '';
            const owner = form.elements.namedItem('owner_mode').value === 'private' ? form.elements.namedItem('owner_id').value : form.elements.namedItem('owner_mode').value;
            const character = form.elements.namedItem('character').value, selectedScope = form.elements.namedItem('playthrough').value;
            const npcId = form.elements.namedItem('known_by').value, q = form.elements.namedItem('q').value, source = form.elements.namedItem('source').value;
            if (!validScope(selectedScope)) { filterError.textContent = 'Choose a save.'; form.elements.namedItem('playthrough').focus(); return; }
            if ((!['all','public'].includes(owner) && !validCharacter(owner)) || (character && !validCharacter(character)) || (npcId && !validCharacter(npcId))) { filterError.textContent = 'Use whole positive character IDs in Filters.'; return; }
            if (![q,source].every(textLimit)) { filterError.textContent = 'Search and source type must be at most 128 characters.'; return; }
            const next = {section:'roleplay',tab:'memory',playthrough:selectedScope,owner,character,q,source,status:form.elements.namedItem('status').value};
            if (npcId) { next.known_by = npcId; next.npc = form.elements.namedItem('npc').value; }
            if (layout === 'list') next.layout = 'list';
            window.location.assign(uiBase + '/?' + new URLSearchParams(next));
        });

        // ---- Named NPC picker: catalog search in the selected playthrough; stable IDs, duplicates disambiguated. ----
        const query = form.querySelector('[data-npc-query]'), results = form.querySelector('#memory-npc-results');
        let npcController = null, npcSequence = 0, npcTimer = 0;
        const characterPath = selected => '/playthrough/' + encodeURIComponent(selected) + '/memory-characters?';
        const readCharacters = data => {
            if (!data || !Array.isArray(data.characters)) throw new Error('The NPC list could not be read.');
            return data.characters.map(item=>({id:String(item?.id ?? ''),name:typeof item?.name === 'string' ? item.name : ''}))
                .filter(item=>validCharacter(item.id));
        };
        const choose = (id,name) => { form.elements.namedItem('known_by').value = id; form.elements.namedItem('npc').value = name; form.requestSubmit(); };
        const hideResults = () => { results.hidden = true; results.replaceChildren(); };
        const searchNpcs = async () => {
            const selected = form.elements.namedItem('playthrough').value, term = query.value.trim();
            npcController?.abort(); const token = ++npcSequence;
            if (!term) { hideResults(); status.textContent = ''; return; }
            if (!validScope(selected)) { hideResults(); status.textContent = 'Choose a save before finding an NPC.'; return; }
            if (!textLimit(term)) { status.textContent = 'NPC names are searched by up to 128 characters.'; return; }
            npcController = new AbortController();
            status.textContent = 'Finding NPCs…';
            try {
                const found = readCharacters(await api(characterPath(selected) + new URLSearchParams({q:term}),npcController.signal));
                if (disposed || token !== npcSequence) return;
                const counts = new Map(); for (const item of found) counts.set(item.name.toLowerCase(),(counts.get(item.name.toLowerCase()) || 0) + 1);
                const shown = found.slice(0,50);
                results.replaceChildren(...shown.map(item=>{
                    const li = document.createElement('li'), button = document.createElement('button');
                    button.type = 'button'; button.className = 'memory-npc-option'; button.dataset.npcId = item.id;
                    button.innerHTML = `<span>${escape(item.name || 'Unnamed NPC')}</span> <small>#${escape(item.id)}${counts.get(item.name.toLowerCase()) > 1 ? ' · same name as another NPC' : ''}</small>`;
                    button.addEventListener('click',()=>choose(item.id,item.name));
                    li.append(button); return li;
                }));
                if (!shown.length) { const li = document.createElement('li'); li.className = 'memory-npc-none'; li.textContent = 'No NPC in this playthrough matches.'; results.append(li); }
                results.hidden = false;
                // The catalog answers at most 50 names; a full page may hide more, so ask for a narrower name.
                status.textContent = shown.length ? `${shown.length}${found.length >= 50 ? '+' : ''} matching NPC${shown.length === 1 ? '' : 's'}${found.length >= 50 ? '; type more of the name to narrow the list' : ''}.` : 'No NPC in this playthrough matches.';
            } catch (error) {
                if (aborted(error) || disposed || token !== npcSequence) return;
                hideResults();
                status.textContent = error.status === 404 ? 'NPC lookup is not available for this playthrough.' : 'NPCs could not be found: ' + error.message;
            }
        };
        query.addEventListener('input',()=>{ clearTimeout(npcTimer); npcTimer = setTimeout(searchNpcs,250); });
        query.addEventListener('keydown',event=>{
            if (event.key === 'Enter') { event.preventDefault(); clearTimeout(npcTimer); searchNpcs(); }
            else if (event.key === 'ArrowDown') { const firstOption = results.querySelector('button'); if (firstOption) { event.preventDefault(); firstOption.focus(); } }
            else if (event.key === 'Escape' && !results.hidden) { event.preventDefault(); hideResults(); }
        });
        results.addEventListener('keydown',event=>{
            const options = [...results.querySelectorAll('button')], index = options.indexOf(document.activeElement);
            if (index < 0) return;
            if (event.key === 'ArrowDown') { event.preventDefault(); options[Math.min(options.length - 1,index + 1)].focus(); }
            else if (event.key === 'ArrowUp') { event.preventDefault(); (index === 0 ? query : options[index - 1]).focus(); }
            else if (event.key === 'Escape') { event.preventDefault(); hideResults(); query.focus(); }
        });
        form.querySelector('[data-npc-clear]')?.addEventListener('click',()=>choose('',''));

        if (!scope || unknownScope) {
            const notice = document.createElement('p'); notice.className = 'memory-notice';
            notice.textContent = unknownScope ? 'The selected save no longer exists. Choose another save.' : active.total > 1 ? 'More than one save is marked as playing now. Choose one explicitly.' : 'No save is playing now. Choose a save.';
            if (unknownScope) notice.setAttribute('role','alert');
            content.append(notice); return;
        }

        // ---- Book view (the default): the chosen NPC's memories as a handwritten journal ----
        const modeButtons = content.querySelectorAll('[data-layout]');
        modeButtons.forEach(button => button.addEventListener('click', () => {
            if (button.dataset.layout === layout) return;
            const next = new URLSearchParams(window.location.search);
            if (button.dataset.layout === 'list') next.set('layout', 'list'); else next.delete('layout');
            window.location.assign(uiBase + '/?' + next);
        }));
        if (layout === 'book') {
            const shelf = document.createElement('div');
            shelf.className = 'memory-book';
            content.append(shelf);
            const scopedMemories = '/playthrough/' + encodeURIComponent(scope) + '/memories';
            const listQuery = values => new URLSearchParams({owner:'all',character:'',q:'',source:'',status:'active',limit:String(PAGE),...values});
            if (!knownBy) {
                // Without an NPC the book offers the owners of the newest private memories; the NPC search above finds anyone.
                shelf.innerHTML = '<p class="memory-loading">Looking for NPCs who remember…</p>';
                try {
                    const recent = await api(scopedMemories + '?' + listQuery({offset:'0'}));
                    if (disposed) return;
                    const owners = new Map();
                    for (const item of recent.items ?? []) {
                        if (item.owner_character_id !== null && !owners.has(item.owner_character_id)) owners.set(item.owner_character_id, item.owner_name || 'Character #' + item.owner_character_id);
                    }
                    shelf.innerHTML = owners.size
                        ? `<div class="memory-book-chooser"><p>Whose recollections?</p><div class="memory-book-names">${[...owners].slice(0, 12).map(([id, name]) => `<button type="button" class="btn-secondary" data-book-npc="${escape(id)}" data-book-name="${escape(name)}">${escape(name)}</button>`).join('')}</div><p class="memory-note">Or find any NPC with the search above.</p></div>`
                        : '<p class="memory-empty">No NPC has a memory of its own yet. Find an NPC above, or switch to List to see shared records.</p>';
                    shelf.querySelectorAll('[data-book-npc]').forEach(button => button.addEventListener('click', () => choose(button.dataset.bookNpc, button.dataset.bookName)));
                } catch (error) {
                    if (aborted(error) || disposed) return;
                    shelf.innerHTML = `<p class="error" role="alert">${escape('Memories could not be read: ' + error.message)}</p>`;
                }
                return;
            }
            const exportButton = content.querySelector('[data-memory-export]');
            exportButton.hidden = false;
            shelf.innerHTML = `<p class="memory-loading">Reading what ${escape(npcName || 'this NPC')} remembers…</p>`;
            try {
                const items = [];
                let total = Infinity;
                while (items.length < total && items.length < BOOK_LIMIT) {
                    const page = await api(scopedMemories + '?' + listQuery({known_by:knownBy, offset:String(items.length)}));
                    if (disposed) return;
                    total = page.total;
                    if (!page.items?.length) break;
                    items.push(...page.items);
                }
                // A memory longer than a list row is read whole, a few at a time.
                const full = new Map();
                const long = items.filter(item => Array.from(item.text_preview ?? '').length >= PREVIEW_CHARS);
                for (let index = 0; index < long.length; index += 4) {
                    const batch = await Promise.all(long.slice(index, index + 4).map(item =>
                        api(scopedMemories + '/' + encodeURIComponent(item.memory_id) + '?' + new URLSearchParams({known_by:knownBy})).then(data => [item.memory_id, data.item?.text]).catch(() => [item.memory_id, null])));
                    if (disposed) return;
                    for (const [id, text] of batch) if (typeof text === 'string') full.set(id, text);
                }
                if (!items.length) {
                    shelf.innerHTML = `<p class="memory-empty">${escape(npcName || 'This NPC')} remembers nothing in this playthrough yet.</p>`;
                    return;
                }
                const book = {
                    name: npcName || 'Character #' + knownBy, kicker: 'The recollections of', noun: ['memory', 'memories'],
                    label: `Memories of ${npcName || 'character #' + knownBy}`, announce: message => { status.textContent = message; },
                    entries: [...items].reverse().map(item => ({
                        id: item.memory_id, date: item.clock?.date ?? 'Game time ' + item.gamets, time: item.clock?.time ?? null,
                        paragraphs: String(full.get(item.memory_id) ?? item.text_preview ?? '').split(/\n\s*\n/).map(part => part.trim()).filter(Boolean),
                    })),
                };
                window.ChimJournalBook.mount(shelf, {...book, open: items[0].memory_id});
                status.textContent = items.length < total ? `The book holds the newest ${items.length} of ${total} memories.` : '';
                exportButton.disabled = false;
                exportButton.addEventListener('click', () => {
                    exportButton.disabled = true;
                    status.textContent = 'The print dialog is open; choose Save as PDF.';
                    window.ChimJournalBook.print({...book, fileName: `Memories of ${book.name}`, done: () => { exportButton.disabled = false; }});
                });
            } catch (error) {
                if (aborted(error) || disposed) return;
                shelf.innerHTML = `<p class="error" role="alert">${escape('Memories could not be read: ' + error.message)}</p>`;
            }
            return;
        }

        // ---- Views: Timeline and, when the scoped digest read exists for the chosen NPC, Digests. ----
        content.insertAdjacentHTML('beforeend',`<div class="memory-views" role="tablist" aria-label="Memory views" hidden>
<button type="button" role="tab" id="memory-tab-timeline" aria-controls="memory-panel-timeline" data-view="timeline">Timeline</button>
<button type="button" role="tab" id="memory-tab-digests" aria-controls="memory-panel-digests" data-view="digests" hidden>Recollections</button></div>
<p class="memory-note memory-digest-note" data-digest-note hidden></p>
<div class="memory-layout" id="memory-panel-timeline" role="tabpanel" aria-labelledby="memory-tab-timeline">
<section class="memory-timeline" aria-labelledby="memory-timeline-title"><h2 class="visually-hidden" id="memory-timeline-title">Timeline${knownBy ? ' of memories ' + escape(npcName || 'this NPC') + ' knows' : ''}</h2><div data-timeline tabindex="-1"><p class="memory-loading">Loading memories…</p></div></section>
<aside class="memory-inspector" id="memory-inspector" aria-labelledby="memory-inspector-title" tabindex="-1"><h2 class="memory-inspector-title" id="memory-inspector-title">Memory details</h2><p class="memory-inspector-empty">Choose a memory to read its full text, source and prompt evidence.</p></aside>
</div>
<section class="memory-digests" id="memory-panel-digests" role="tabpanel" aria-labelledby="memory-tab-digests" hidden></section>`);
        const tabs = content.querySelector('.memory-views'), timeline = content.querySelector('[data-timeline]');
        const inspector = content.querySelector('#memory-inspector'), digestPanel = content.querySelector('#memory-panel-digests');
        const digestNote = content.querySelector('[data-digest-note]');
        const timelinePanel = content.querySelector('#memory-panel-timeline');
        const scopedPath = '/playthrough/' + encodeURIComponent(scope) + '/memories';
        const apiFilters = knownBy ? {...filters,known_by:knownBy} : {...filters};
        const pageState = knownBy ? {...filters,known_by:knownBy,npc:npcName} : {...filters};
        const url = (next,extra={}) => uiBase + '/?' + new URLSearchParams({section:'roleplay',tab:'memory',layout,playthrough:scope,...pageState,offset:String(next),...extra});
        const remember = changes => {
            const next = new URLSearchParams(window.location.search);
            for (const [key,value] of Object.entries(changes)) { if (value === null || value === '') next.delete(key); else next.set(key,value); }
            history.replaceState(history.state,'',window.location.pathname + '?' + next);
        };

        // The playthrough choice scopes everything below; a change clears stale detail and the NPC at once.
        form.elements.namedItem('playthrough').addEventListener('change',()=>{
            detailController?.abort(); detailSequence++;
            inspector.innerHTML = '<h2 class="memory-inspector-title" id="memory-inspector-title">Memory details</h2><p class="memory-inspector-empty">Save changed. Press Search to load its memories.</p>';
            timelinePanel.classList.add('memory-stale'); timeline.setAttribute('aria-hidden','true'); tabs.hidden = true; digestPanel.hidden = true; digestNote.hidden = true;
            form.elements.namedItem('known_by').value = ''; form.elements.namedItem('npc').value = '';
            form.querySelector('[data-npc-current]').innerHTML = '<span class="memory-npc-chosen memory-npc-all">All NPCs</span>';
            hideResults();
            status.textContent = 'Save changed. The previous results and NPC were cleared; press Search to load this save.';
        });

        const selectView = (name,focus=false,persist=true) => {
            if (persist) view = name;
            for (const tab of tabs.querySelectorAll('[role=tab]')) { const on = tab.dataset.view === name; tab.setAttribute('aria-selected',String(on)); tab.tabIndex = on ? 0 : -1; if (on && focus) tab.focus(); }
            timelinePanel.hidden = name !== 'timeline'; digestPanel.hidden = name !== 'digests';
            if (persist) remember({view:name === 'digests' ? 'digests' : null});
        };
        tabs.addEventListener('click',event=>{ const tab = event.target.closest('[role=tab]'); if (tab && !tab.hidden) selectView(tab.dataset.view); });
        tabs.addEventListener('keydown',event=>{
            if (!['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
            const visible = [...tabs.querySelectorAll('[role=tab]')].filter(tab=>!tab.hidden), index = visible.indexOf(document.activeElement);
            if (index < 0) return; event.preventDefault();
            const target = event.key === 'Home' ? 0 : event.key === 'End' ? visible.length - 1 : (index + (event.key === 'ArrowRight' ? 1 : -1) + visible.length) % visible.length;
            selectView(visible[target].dataset.view,true);
        });

        // ---- Digests: stored middle-term versions for the chosen NPC. 404 means no scoped read, so the tab stays hidden. ----
        const loadDigests = async () => {
            if (!knownBy) return;
            try {
                const data = await api('/playthrough/' + encodeURIComponent(scope) + '/memory-digests/' + encodeURIComponent(knownBy));
                if (disposed) return;
                if (!Array.isArray(data.digests) || data.digests.some(item=>!validGamets(item?.gamets) || typeof item?.text !== 'string')) throw new Error('Recollections could not be read.');
                const digests = [...data.digests].sort((a,b)=>compareGamets(String(a.gamets),String(b.gamets)));
                const tab = tabs.querySelector('[data-view=digests]'); tab.hidden = false; tab.textContent = `Recollections (${digests.length})`;
                digestPanel.innerHTML = `<h2 class="memory-section-title">Recollections for ${escape(npcName || 'character #' + knownBy)}</h2>
<p class="memory-note">Stored rolling summaries, newest first, each labelled by the last game time it covers. A prompt uses the latest eligible version subject to memory settings; that a version is stored does not show it was used, or exactly which events it covers.</p>
${digests.length ? `<ol class="memory-digest-list">${digests.map((item,index)=>`<li class="memory-digest"><h3>${index === 0 ? 'Latest stored version' : 'Earlier version'} <small>· covers to game time ${escape(item.gamets)}</small></h3><p class="memory-full-text">${escape(item.text)}</p></li>`).join('')}</ol>`
    : '<p class="memory-empty">No recollections are stored for this NPC in this playthrough.</p>'}`;
                selectView(view);
                tabs.hidden = false;
                document.dispatchEvent(new CustomEvent('chim:memory-digests',{detail:{scope,characterId:knownBy,npcName,digests,panel:digestPanel,reload:loadDigests}}));
            } catch (error) {
                if (aborted(error) || disposed) return;
                if (error.status === 404) {
                    // Digests live on the current NPC row, so only the active playthrough has them.
                    digestNote.hidden = false;
                    digestNote.textContent = 'Recollections can be read for the active playthrough only, and only for an NPC it knows.';
                    if (view === 'digests') selectView('timeline');
                    return;
                }
                // A failed read is retryable, unlike "unavailable": keep the tab and explain inside it.
                const tab = tabs.querySelector('[data-view=digests]'); tab.hidden = false; tab.textContent = 'Recollections';
                digestPanel.innerHTML = '<h2 class="memory-section-title">Recollections</h2><p class="memory-error" role="alert"></p><button type="button" data-digest-retry>Retry loading recollections</button>';
                digestPanel.querySelector('[role=alert]').textContent = 'Recollections could not be loaded: ' + error.message;
                digestPanel.querySelector('[data-digest-retry]').addEventListener('click',event=>{ event.currentTarget.disabled = true; event.currentTarget.textContent = 'Retrying…'; loadDigests(); });
                tabs.hidden = false; selectView(view);
            }
        };

        // ---- Inspector: detail and evidence load lazily per memory; out-of-order answers are dropped. ----
        let detailController = null, detailSequence = 0, items = [], rowButtons = [];
        const matchesOwner = item => filters.owner === 'all' || (filters.owner === 'public' ? item.owner_character_id === null : String(item.owner_character_id) === filters.owner);
        const markSelected = id => { for (const button of rowButtons) { const on = button.dataset.memoryId === id; button.setAttribute('aria-pressed',String(on)); button.closest('li').classList.toggle('is-selected',on); } };
        const renderOrigin = (box,evidence,item) => {
            const origin = evidence?.origin;
            const note = item.source_type === 'context' ? '<p class="memory-note">The first and last event IDs bound the scene window. They do not prove every line in it was given to the summary worker.</p>' : '';
            if (!origin || typeof origin !== 'object') {
                box.innerHTML = `<p class="memory-missing"><strong>Origin missing.</strong> The source record is no longer stored or could not be resolved. The text above is what the memory kept.</p>${note}`;
                return;
            }
            const link = safeUiLink(origin.url);
            const kind = typeof origin.kind === 'string' ? origin.kind : '';
            const label = typeof origin.label === 'string' && origin.label ? origin.label : sourceLabel(kind || item.source_type);
            let events = '';
            if (Number.isSafeInteger(origin.events)) events = `<p>${escape(origin.events)} stored event${origin.events === 1 ? '' : 's'} in this window.</p>`;
            else if (Array.isArray(origin.events)) {
                const shown = origin.events.slice(0,12);
                events = origin.events.length ? `<p>${origin.events.length} stored event${origin.events.length === 1 ? '' : 's'} in this window${origin.events.length > shown.length ? '; first ' + shown.length + ' shown' : ''}:</p><ol class="memory-origin-events">${shown.map(event=>{
                    const text = typeof event === 'string' ? event : event && typeof event === 'object' ? (event.text ?? event.summary ?? event.type ?? event.event_type ?? '') : '';
                    const when = event && typeof event === 'object' && validGamets(event.gamets) ? `<small>game time ${escape(event.gamets)}</small> ` : '';
                    const id = event && typeof event === 'object' && validId(String(event.id ?? '')) ? `<small class="muted">#${escape(event.id)}</small> ` : '';
                    return `<li>${when}${id}${escape(String(text).slice(0,600))}</li>`;
                }).join('')}</ol>` : '<p>No events from this window are still stored.</p>';
            }
            const preview = typeof origin.preview === 'string'
                ? `${origin.title ? '<h4>' + escape(origin.title) + '</h4>' : ''}<p class="memory-full-text">${escape(origin.preview)}</p>` : '';
            box.innerHTML = `<p><span class="memory-kind">${escape(sourceLabel(kind || item.source_type))}</span>${label === sourceLabel(kind || item.source_type) ? '' : ' · ' + escape(label)}</p>${preview}${link ? `<p><a class="memory-origin-link" href="${escape(link)}">${escape(item.source_type === 'context' ? 'Events in this scene' : 'Browse Background Life history')}<span aria-hidden="true"> ↗</span></a></p>` : ''}${events}${!link && !events && !preview ? '<p class="memory-missing">This memory keeps its stored text above.</p>' : ''}${note}`;
        };
        const renderRecalls = (box,evidence) => {
            const recalls = evidence?.recalls;
            if (!Array.isArray(recalls) || !recalls.length) { box.innerHTML = '<p>No captured use available.</p>'; return; }
            const valid = recalls.filter(item=>validId(String(item?.id ?? '')) && validGamets(item?.gamets));
            box.innerHTML = `<p class="memory-note">Retained recall events tied to this memory ID. A recall can carry into the next prompt. Prompt inclusion requires its own evidence.</p><ul class="memory-recalls">${valid.map(item=>`<li><strong>Recalled after reply</strong> · game time ${escape(item.gamets)}${Number.isFinite(Number(item.score)) && item.score !== null ? ' · score ' + escape(Number(item.score).toFixed(3)) : ''} <small class="muted">event #${escape(item.id)}</small></li>`).join('')}</ul>${valid.length < recalls.length ? '<p class="memory-note">Some recall entries were unreadable and are not shown.</p>' : ''}`;
        };
        const backButton = opener => {
            const button = document.createElement('button'); button.type = 'button'; button.className = 'memory-back'; button.textContent = 'Back to results';
            button.addEventListener('click',()=>{ (opener && opener.isConnected ? opener : rowButtons[0] || timeline).focus(); });
            return button;
        };
        const openDetail = async (id,opener=null,{moveFocus=false}={}) => {
            if (disposed) return;
            detailController?.abort(); const token = ++detailSequence; detailController = new AbortController();
            const signal = detailController.signal;
            const listed = items.find(item=>item.memory_id === id) || null;
            markSelected(id); remember({memory:id});
            inspector.innerHTML = `<h2 class="memory-inspector-title" id="memory-inspector-title"></h2><p class="memory-inspector-status" role="status">Loading stored memory…</p><div data-detail></div>`;
            inspector.querySelector('h2').textContent = listed ? `${sourceLabel(listed.source_type)} · ${listed.clock?.date ?? 'game time ' + listed.gamets}` : 'Memory #' + id;
            inspector.prepend(backButton(opener));
            const inspectorStatus = inspector.querySelector('[role=status]'), body = inspector.querySelector('[data-detail]');
            if (moveFocus) { inspector.focus({preventScroll:true}); inspector.scrollIntoView({block:'start',behavior:'smooth'}); }
            // known_by limits recalls to the chosen NPC's own memory.recall events.
            const evidencePath = '/playthrough/' + encodeURIComponent(scope) + '/memory-evidence/' + encodeURIComponent(id) + (knownBy ? '?' + new URLSearchParams({known_by:knownBy}) : '');
            const [detailResult,evidenceResult] = await Promise.allSettled([api(scopedPath + '/' + encodeURIComponent(id) + '?' + new URLSearchParams(apiFilters),signal),api(evidencePath,signal)]);
            if (disposed || token !== detailSequence) return;
            if (detailResult.status === 'rejected') {
                if (aborted(detailResult.reason)) return;
                inspectorStatus.textContent = '';
                body.innerHTML = '<p class="memory-error" role="alert"></p>';
                body.firstChild.textContent = detailResult.reason.status === 404 ? 'This memory is no longer in this timeline or no longer matches the NPC and filters.' : 'The memory could not be loaded: ' + detailResult.reason.message;
                if (detailResult.reason.status !== 404) { const retry = document.createElement('button'); retry.type = 'button'; retry.textContent = 'Retry'; retry.addEventListener('click',()=>openDetail(id,opener)); body.append(retry); }
                return;
            }
            const detail = detailResult.value, item = detail.item;
            if (detail.playthrough_id !== scope || item?.playthrough_id !== scope || item.memory_id !== id || !matchesOwner(item)) {
                inspectorStatus.textContent = ''; body.innerHTML = '<p class="memory-error" role="alert">The memory no longer matches this timeline or owner.</p>'; return;
            }
            inspector.querySelector('h2').textContent = `${sourceLabel(item.source_type)} · ${item.clock?.date ?? 'game time ' + item.gamets}`;
            body.innerHTML = `<p class="memory-inspector-meta"><span class="memory-scope ${item.owner_character_id === null ? 'is-shared' : 'is-private'}"></span> <span data-when></span></p>
<p class="memory-full-text" data-text></p>
<details class="memory-details"><summary>Source</summary><div class="memory-origin" data-origin></div></details>
<details class="memory-details"><summary>Prompt evidence</summary><div class="memory-evidence" data-recalls></div></details>
<details class="memory-details"><summary>Details</summary><dl class="memory-facts"></dl><h4>Tags</h4><pre data-tags></pre><h4>Stored participant IDs (JSON)</h4><pre data-characters></pre><h4>Recorded fields</h4><pre data-record></pre></details>`;
            body.querySelector('.memory-scope').textContent = scopeLabel(item);
            const when = [item.clock?.time, item.location_name || (item.location_id ? 'location #' + item.location_id : '')].filter(Boolean).join(' · ');
            body.querySelector('[data-when]').textContent = when ? '· ' + when : '';
            body.querySelector('[data-text]').textContent = item.text;
            body.querySelector('[data-tags]').textContent = item.tags || '(none)';
            body.querySelector('[data-characters]').textContent = item.character_ids_json ?? '(not recorded)';
            const facts = [['Memory ID','#' + item.memory_id],['Episode',item.episode],['Source type',item.source_type],['Source key',item.source_key],['Source IDs',item.source_id_from || item.source_id_to ? `${item.source_id_from ?? '?'} – ${item.source_id_to ?? '?'}` : 'not recorded'],['Game time',`${item.gamets} (tick ${item.gametm})`],['Type',item.memory_type],['Emotion',item.emotion || 'none'],['Importance',Number(item.importance).toFixed(2)],['Stored at',Number.isFinite(Date.parse(item.created_at)) ? new Date(item.created_at).toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'}) + ' ' + new Date(item.created_at).toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit'}) : item.created_at]];
            body.querySelector('.memory-facts').replaceChildren(...facts.flatMap(([term,value])=>{ const dt = document.createElement('dt'), dd = document.createElement('dd'); dt.textContent = term; dd.textContent = String(value ?? ''); return [dt,dd]; }));
            const {text,tags,character_ids_json,...record} = item; body.querySelector('[data-record]').textContent = JSON.stringify(record,null,2);
            const originBox = body.querySelector('[data-origin]'), recallBox = body.querySelector('[data-recalls]');
            if (evidenceResult.status === 'fulfilled') {
                const evidence = evidenceResult.value;
                renderOrigin(originBox,evidence,item); renderRecalls(recallBox,evidence);
            } else if (!aborted(evidenceResult.reason)) {
                const missing = evidenceResult.reason.status === 404;
                originBox.innerHTML = `<p class="memory-missing">${missing ? 'No source lookup is available for this memory. The text above is what the memory kept.' : 'The source could not be read.'}</p>`;
                recallBox.innerHTML = `<p>${missing ? 'No captured use available.' : 'Prompt evidence could not be read.'}</p>`;
                if (!missing) {
                    const retry = document.createElement('button'); retry.type = 'button'; retry.textContent = 'Retry source and evidence';
                    retry.addEventListener('click',async ()=>{
                        retry.disabled = true; retry.textContent = 'Retrying…';
                        try { const evidence = await api(evidencePath,signal); if (token !== detailSequence) return; renderOrigin(originBox,evidence,item); renderRecalls(recallBox,evidence); retry.remove(); }
                        catch (error) { if (aborted(error) || token !== detailSequence) return; retry.disabled = false; retry.textContent = 'Retry source and evidence'; originBox.querySelector('p').textContent = 'The source could not be read: ' + error.message; }
                    });
                    originBox.append(retry);
                }
            }
            inspectorStatus.classList.add('visually-hidden');
            inspectorStatus.textContent = 'Stored memory loaded. Names are current catalog labels.';
            document.dispatchEvent(new CustomEvent('chim:memory-detail',{detail:{scope,item,body,reopen:()=>openDetail(id,opener)}}));
        };

        // ---- Timeline list: one page, grouped under real day headings; each row is a focusable button. ----
        let listSequence = 0;
        const narrowed = filters.q !== '' || adminFilterCount > 0;
        const loadList = async retry => {
            const token = ++listSequence;
            status.textContent = 'Loading memories…';
            timeline.setAttribute('aria-busy','true');
            try {
                const list = await api(scopedPath + '?' + new URLSearchParams({...apiFilters,limit:String(PAGE),offset:String(offset)}));
                if (disposed || token !== listSequence) return;
                if (list.playthrough_id !== scope || !Array.isArray(list.items) || list.items.length > PAGE || !Number.isSafeInteger(list.total) || list.total < list.items.length
                    || list.items.some(item=>item.playthrough_id !== scope || !validId(item.memory_id) || !matchesOwner(item))) throw new Error('Memory records outside the selected timeline or owner were refused.');
                items = list.items;
                const who = knownBy ? escape(npcName || 'this NPC') : '';
                const pages = `<nav class="event-actions activity-pages memory-pages" aria-label="Memory pages">${offset ? `<a href="${escape(url(Math.max(0,offset-PAGE)))}">Previous</a>` : ''}${offset+items.length < list.total ? `<a href="${escape(url(offset+PAGE))}">Next</a>` : ''}<a href="${escape(url(offset))}">Refresh</a></nav>`;
                const pageCount = Math.max(1, Math.ceil(list.total / PAGE));
                const pageNote = pageCount > 1 ? ` · Page ${Math.floor(offset / PAGE) + 1} of ${pageCount}` : '';
                const summary = `<p class="memory-summary" role="status">${list.total} memor${list.total === 1 ? 'y' : 'ies'}${knownBy ? ' known by ' + who : ''}${pageNote} · newest first</p>`;
                if (!items.length) {
                    const clear = url(0,{q:'',owner:'all',character:'',source:'',status:'active'});
                    timeline.innerHTML = summary + (list.total > 0
                        ? `<p class="memory-empty">This page is past the last record. <a href="${escape(url(0))}">Go to the first page</a></p>`
                        : narrowed ? `<p class="memory-empty">No records match these filters${knownBy ? ' for ' + who : ''}. <a href="${escape(clear)}">Clear search and filters</a></p>`
                        : `<p class="memory-empty">${knownBy ? who + ' knows no stored memories in this playthrough yet.' : 'No memories are stored in this playthrough yet.'}</p>`);
                    status.textContent = 'No memories to show.';
                } else {
                    const groups = [];
                    for (const [index,item] of items.entries()) {
                        const day = item.clock?.date || 'Game time not recorded';
                        if (!groups.length || groups[groups.length-1].day !== day) groups.push({day,rows:[]});
                        groups[groups.length-1].rows.push(`<li${item.status === 'forgotten' ? ' class="is-forgotten"' : ''}><input type="checkbox" class="memory-select" data-select="${escape(item.memory_id)}" aria-label="Select memory #${escape(item.memory_id)}"><button type="button" class="memory-row" data-memory-index="${index}" data-memory-id="${escape(item.memory_id)}" aria-pressed="false" aria-controls="memory-inspector">
<span class="memory-row-meta"><span class="memory-row-time">${escape(item.clock?.time || '')}</span>${item.status === 'forgotten' ? '<span class="memory-forgotten">Forgotten</span>' : ''}${escape(scopeLabel(item))}</span>
<span class="memory-row-text">${escape(item.text_preview)}</span></button></li>`);
                    }
                    timeline.innerHTML = `${summary}<div class="memory-timeline-list" role="region" aria-label="Memory timeline" tabindex="-1">${groups.map(group=>`<h3 class="memory-day">${escape(group.day)}</h3><ol class="memory-rows">${group.rows.join('')}</ol>`).join('')}</div>${pages}`;
                    status.textContent = '';
                }
                if (retry) timeline.focus();
                if (!items.length) timeline.insertAdjacentHTML('beforeend',pages);
                rowButtons = [...timeline.querySelectorAll('.memory-row')];
                document.dispatchEvent(new CustomEvent('chim:memory-list',{detail:{scope,knownBy,npcName,timeline,items,total:list.total,reload:()=>loadList(true)}}));
                for (const button of rowButtons) button.addEventListener('click',()=>openDetail(button.dataset.memoryId,button,{moveFocus:narrow.matches}));
                timeline.querySelector('.memory-timeline-list')?.addEventListener('keydown',event=>{
                    const index = rowButtons.indexOf(document.activeElement);
                    if (index < 0 || !['ArrowDown','ArrowUp','Home','End'].includes(event.key)) return;
                    event.preventDefault();
                    const target = event.key === 'Home' ? 0 : event.key === 'End' ? rowButtons.length - 1 : Math.max(0,Math.min(rowButtons.length - 1,index + (event.key === 'ArrowDown' ? 1 : -1)));
                    rowButtons[target].focus();
                });
                if (requestedMemory) {
                    const row = rowButtons.find(button=>button.dataset.memoryId === requestedMemory);
                    openDetail(requestedMemory,row || null);
                    row?.scrollIntoView({block:'nearest'});
                }
            } catch (error) {
                if (aborted(error) || disposed || token !== listSequence) return;
                const unavailableList = error.status === 404;
                timeline.innerHTML = `<div class="memory-error-box"><p class="memory-error" role="alert"></p>${unavailableList ? '' : '<button type="button" data-list-retry>Retry</button>'}</div>`;
                timeline.querySelector('[role=alert]').textContent = unavailableList ? 'Memories are unavailable for this playthrough or NPC.' : 'Memories could not be loaded: ' + error.message;
                status.textContent = '';
                const retryButton = timeline.querySelector('[data-list-retry]');
                retryButton?.addEventListener('click',()=>{ retryButton.disabled = true; retryButton.textContent = 'Retrying…'; loadList(true); });
                if (retry) retryButton?.focus();
            } finally {
                if (token === listSequence) timeline.removeAttribute('aria-busy');
            }
        };

        // Confirm the NPC label against the scoped catalog; an unconfirmed name falls back to the ID.
        const confirmNpc = async () => {
            if (!knownBy) return;
            try {
                const found = readCharacters(await api(characterPath(scope) + new URLSearchParams({q:npcName || knownBy})));
                if (disposed) return;
                const match = found.find(item=>item.id === knownBy);
                if (match) npcName = match.name || npcName;
                else npcName = '';
                const nameNode = form.querySelector('[data-npc-name]'); if (nameNode) nameNode.textContent = npcName || 'Character';
                form.elements.namedItem('npc').value = npcName;
            } catch (error) { if (!aborted(error) && !disposed) { const nameNode = form.querySelector('[data-npc-name]'); if (nameNode && !npcName) nameNode.textContent = 'Character'; } }
        };

        selectView('timeline',false,false);
        await Promise.all([loadList(false),loadDigests(),confirmNpc()]);
    };
    render().catch(error=>{
        if (disposed || aborted(error)) return;
        const notice = document.createElement('p'); notice.setAttribute('role','alert'); notice.className = 'memory-error'; notice.textContent = error.message;
        const reset = document.createElement('a'); reset.textContent = 'Reset memory filters'; reset.href = uiBase + '/?section=roleplay&tab=memory';
        content.append(notice,reset);
    });
})();
