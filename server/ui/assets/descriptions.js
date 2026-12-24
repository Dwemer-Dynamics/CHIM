/**
 * Descriptions, after HerikaServer 47eaae92 ui/description_upload.php: Batch Upload, Database Management, the
 * Descriptions Database table and the Edit / Add New Item modals. Writes go through the guarded domain API:
 * a save names the revision it read, and uploads and the removal of all your items are reviewed (preview digest) before applying.
 */
(() => {
    'use strict';
    const root = document.querySelector('.descriptions-page');
    if (!root) return;
    const content = root.querySelector('#description-content');
    // Old #entity/... bookmarks still open the generic editor, as chim-shell.js does on the other hub pages.
    const legacyEntity = window.location.hash.match(/^#entity\/([^/?#]+)/);
    if (legacyEntity) {
        try { window.location.replace(root.dataset.uiBase + '/entity/' + encodeURIComponent(decodeURIComponent(legacyEntity[1])) + window.location.hash); }
        catch { content.textContent = 'Invalid editor link. Choose a destination from the navigation above.'; }
        return;
    }
    const notice = root.querySelector('#desc-global-status'), transfer = window.ChimDescriptionTransfer;
    const params = new URLSearchParams(location.search), escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const sources = window.ChimLibrarySource;
    const options = {q: params.get('q') ?? '', letter: params.get('letter') ?? '', source: sources.read(params.get('source')), offset: params.get('offset') ?? '0', order: params.get('order') === 'desc' ? 'desc' : 'asc'};
    const PAGE = 50;
    const reads = new Set();
    let disposed = false, pending = false, uncertain = false, dirty = false, listSequence = 0, toastTimer = 0, openModal = null;
    const blocked = () => disposed || pending || uncertain;
    // Controls disabled during a request drop keyboard focus; return it once they are usable again.
    const refocus = (...targets) => {
        const current = document.activeElement;
        if (current && current !== document.body && current.isConnected && !current.disabled) return;
        targets.find(target => target?.isConnected && !target.disabled && !target.hidden)?.focus();
    };
    const url = changes => root.dataset.uiBase + '/configuration?' + new URLSearchParams({tab: 'items', ...options, ...changes});
    const knownRejection = error => error.status >= 400 && error.status < 500;
    window.addEventListener('beforeunload', event => { if (dirty || pending || uncertain) event.preventDefault(); });
    window.addEventListener('pagehide', event => { if (!event.persisted) { disposed = true; for (const controller of reads) controller.abort(); } });

    // Donor showToast(): a transient confirmation after a save, upload or reset.
    const showToast = (message, duration = 5000) => {
        const toast = root.querySelector('#toast');
        toast.querySelector('.message').textContent = message;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toast.classList.remove('show'), duration);
    };

    // Read requests may be retired; writes are never retried or aborted on a guessed outcome.
    async function api(path = '', body = null, method = 'GET', controller = null) {
        if (disposed) throw new Error('This page is no longer active.');
        if (controller) reads.add(controller);
        try {
            const response = await fetch(root.dataset.apiBase + '/item-descriptions' + path, {method, cache: 'no-store', headers: {Accept: 'application/json', ...(body === null ? {} : {'Content-Type': 'application/json'})}, ...(body === null ? {} : {body: JSON.stringify(body)}), ...(controller ? {signal: controller.signal} : {})});
            let data; try { data = await response.json(); } catch { throw Object.assign(new Error('The server returned an unreadable response.'), {status: response.status}); }
            if (!response.ok) throw Object.assign(new Error(data.error || 'Item request failed.'), {status: response.status});
            return data;
        } finally { if (controller) reads.delete(controller); }
    }
    function unknownWrite() {
        uncertain = true;
        notice.textContent = 'Write outcome unknown. Check the saved items and reload this page before another write.';
        root.querySelectorAll('[data-desc-new],[data-desc-import],[data-desc-reset],[data-edit]').forEach(button => { button.disabled = true; });
    }

    // The donor's modal covered only its iframe; this native modal dialog is placed over the same content frame, keeps
    // focus inside, closes with Cancel, Escape or a click on the dimmed frame, and returns focus to its opener.
    const frame = () => root.closest('#main-content') || document.documentElement;
    const fitFrame = dialog => {
        const box = frame().getBoundingClientRect();
        // Keep the dialog inside the viewport so the editor's Save and Cancel stay reachable where the frame is taller
        // than the window (narrow layouts); a frame mostly scrolled away falls back to the whole viewport.
        let top = Math.max(0, box.top), height = Math.min(window.innerHeight, box.bottom) - top;
        if (height < 320) { top = 0; height = window.innerHeight; }
        Object.assign(dialog.style, {top: top + 'px', left: box.left + 'px', width: box.width + 'px', height: height + 'px'});
        dialog.style.setProperty('--frame-height', height + 'px');
    };
    window.addEventListener('resize', () => { if (openModal) fitFrame(openModal); });
    function modal(title, opener, wide = false) {
        const dialog = document.createElement('dialog'), controller = new AbortController();
        dialog.className = 'desc-modal' + (wide ? ' desc-modal-wide' : '');
        dialog.setAttribute('aria-labelledby', 'desc-modal-title');
        dialog.innerHTML = '<div class="modal-container"><div class="modal-header chim-dialog-head"><h2 class="modal-title" id="desc-modal-title" tabindex="-1">' + escape(title) + '</h2><button type="button" class="chim-dialog-close" aria-label="Close" data-dialog-close>&times;</button></div><div class="modal-body"><p class="desc-status" role="status">Loading…</p></div></div>';
        let alive = true;
        const m = {dialog, body: dialog.querySelector('.modal-body'), controller, live: () => alive && !disposed, returnTo: opener};
        m.status = (text, alert = false) => {
            const status = dialog.querySelector('.desc-status');
            if (!status) return;
            status.setAttribute('role', alert ? 'alert' : 'status');
            status.textContent = text;
        };
        m.close = () => { if (!pending && (!dirty || window.confirm('Discard unsaved item changes?'))) { dirty = false; dialog.close(); } };
        dialog.addEventListener('cancel', event => { event.preventDefault(); m.close(); });
        dialog.querySelector('[data-dialog-close]').addEventListener('click', () => m.close());
        dialog.addEventListener('click', event => { if (event.target === dialog) m.close(); });
        dialog.addEventListener('close', () => {
            alive = false; controller.abort(); dialog.remove(); openModal = null;
            if (!disposed && m.returnTo?.isConnected && !m.returnTo.disabled) m.returnTo.focus();
        }, {once: true});
        root.append(dialog);
        fitFrame(dialog);
        openModal = dialog;
        dialog.showModal();
        dialog.querySelector('.modal-title').focus();
        return m;
    }

    // Filter links, after the donor's A-Z buttons. A legacy ?scope= link is ignored, so it shows every description.
    root.querySelector('[data-desc-letters]').innerHTML = ['', ...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'].map(letter => '<a class="alphabet-button" href="' + escape(url({letter, offset: '0'}) + '#entries') + '"' + (options.letter === letter ? ' aria-current="page"' : '') + (letter ? '' : ' aria-label="All names"') + '>' + escape(letter || 'All') + '</a>').join('');
    // Oghma's Sort Order links: changing the order keeps search and letter and starts at the first page.
    root.querySelector('[data-desc-sort]').innerHTML = [['asc', 'Ascending'], ['desc', 'Descending']].map(([order, label]) => '<a class="alphabet-button" href="' + escape(url({order, offset: '0'}) + '#entries') + '"' + (options.order === order ? ' aria-current="page"' : '') + '>' + label + '</a>').join('');
    // Source, as on every library page: Stock (supplied), Custom (an override from an upload) or Manual (typed here).
    root.querySelector('[data-library-source]').innerHTML = sources.filterHtml(options.source, source => url({source, offset: '0'}) + '#entries');
    root.querySelector('#searchBox').value = options.q;
    root.querySelector('[data-desc-search]').addEventListener('submit', event => {
        event.preventDefault();
        const q = event.currentTarget.elements.namedItem('q').value.trim();
        if ([...q].length > 128 || q.includes('\0')) { notice.textContent = 'Search supports up to 128 characters without null characters.'; return; }
        location.assign(url({q, offset: '0'}) + '#entries');
    });

    // Runtime precedence, as ItemDescription::preferredText: nonblank custom text, then nonblank supplied text. Its PHP
    // /\S/u is Unicode-aware; this is the whitespace set the list API strips (ItemDescriptionAdminDAO).
    const nonblank = text => typeof text === 'string' && /[^\t\n\v\f\r \u0085\u00A0\u1680\u180E\u2000-\u200A\u2028\u2029\u202F\u205F\u3000]/.test(text);
    // A list that reports effective_source chose it from the complete text. Without it, a 200-character preview still
    // decides unless it is all whitespace; then the full text is unknown here and the row keeps the earlier display.
    const decided = text => text === null || text === undefined || nonblank(text) || [...text].length < 200;
    function listedText(item) {
        let source, preview;
        if ('effective_source' in item) {
            source = item.effective_source;
            preview = item.effective_preview;
        } else {
            if (!decided(item.has_custom ? item.custom_preview : null) || (!nonblank(item.has_custom ? item.custom_preview : null) && !decided(item.has_supplied ? item.supplied_preview : null))) {
                return '<td class="desc-text">' + escape(item.has_custom ? item.custom_preview : item.supplied_preview) + '</td>';
            }
            source = item.has_custom && nonblank(item.custom_preview) ? 'custom' : item.has_supplied && nonblank(item.supplied_preview) ? 'supplied' : null;
            preview = source === 'custom' ? item.custom_preview : source === 'supplied' ? item.supplied_preview : null;
        }
        return '<td class="desc-text">' + (source && nonblank(preview) ? escape(preview) : '<span class="desc-none">No description</span>') + '</td>';
    }
    // Supplied text CHIM wrote itself (ItemVision) is labelled Generated, with where it came from, so it never reads as
    // the shipped catalog. An override keeps the usual badge.
    const GENERATED = {picture: ['from a picture', 'Described by the vision model from a picture of the item, followed by the game\'s own text when it has some'], game_text: ['from game text', 'The game\'s own description of the item']};
    function sourceHtml(item) {
        const generated = item.source === 'stock' ? GENERATED[item.supplied_origin] : null;
        if (!generated) return sources.badgeHtml(item.source, item.replaces_stock ? 'replaces stock' : '');
        return '<span class="library-source library-source--stock" title="' + escape(generated[1]) + '">Generated</span><small class="library-source-note">' + escape(generated[0]) + '</small>';
    }

    async function loadList(focusAfter = null) {
        const sequence = ++listSequence, controller = new AbortController();
        try {
            const result = await api('?' + new URLSearchParams({...options, limit: String(PAGE)}), null, 'GET', controller);
            if (disposed || sequence !== listSequence) return;
            const offset = Number(options.offset), first = result.items.length ? offset + 1 : 0, last = offset + result.items.length;
            const filtered = Boolean(offset || options.q || options.letter || options.source);
            const lists = window.ChimLibraryList;
            content.innerHTML = (result.total > 0 ? lists.countHtml({first, last, total: result.total, noun: result.total === 1 ? 'item' : 'items', size: PAGE, offset}) : '')
                + '<div id="item-table-container" class="table-container" tabindex="0" role="region" aria-label="Items database"><table><thead><tr><th scope="col">Form ID</th><th scope="col">Plugin</th><th scope="col">Name</th><th scope="col">Description</th><th scope="col">Source</th><th scope="col">Actions</th></tr></thead><tbody>'
                + result.items.map((item, index) => '<tr><td>' + escape(item.baseid) + '</td><td>' + escape(item.plugin) + '</td><td>' + (item.name ? escape(item.name) : '<span class="desc-none">(unnamed)</span>') + (item.tags ? '<br><small>' + escape(item.tags) + '</small>' : '') + '</td>' + listedText(item) + '<td>' + sourceHtml(item) + '</td><td><button type="button" class="action-button edit" data-edit="' + index + '" aria-label="Edit ' + escape(item.name || item.baseid) + ' (' + escape(item.plugin) + ' ' + escape(item.baseid) + ')">Edit</button></td></tr>').join('')
                + '</tbody></table></div>'
                + (!result.items.length ? '<p>' + (filtered ? 'No items found.' : 'No items are stored yet. Use Add Item or Upload Items to add your own.') + '</p>' + (filtered ? '<p><a href="' + escape(url({q: '', letter: '', source: '', offset: '0'}) + '#entries') + '">Clear search and show all</a></p>' : '') : '')
                + lists.pagerHtml({offset, size: PAGE, total: result.total, label: 'Item pages', hrefFor: start => url({offset: String(start)}) + '#entries'});
            content.querySelectorAll('[data-edit]').forEach(button => { button.disabled = uncertain; button.addEventListener('click', () => openEditor(button, result.items[Number(button.dataset.edit)])); });
            // After a save the edited row keeps focus when it is still on this page; otherwise Add New Entry does.
            if (focusAfter && !root.querySelector('dialog[open]')) {
                const index = focusAfter === true ? -1 : result.items.findIndex(row => row.plugin === focusAfter.plugin && row.baseid === focusAfter.baseid);
                const target = index >= 0 ? content.querySelector('[data-edit="' + index + '"]') : root.querySelector('[data-desc-new]');
                if (target && !target.disabled) { target.focus(); target.scrollIntoView({block: 'nearest'}); } else root.focus();
            }
        } catch (error) { if (!disposed && sequence === listSequence && error.name !== 'AbortError') content.innerHTML = '<p role="alert">' + escape(error.message) + '</p><a href="' + escape(url({q: '', letter: '', source: '', offset: '0', order: 'asc'})) + '">Reset item filters</a>'; }
    }

    // Same button order as the other library editors: any remove button, then Cancel, then the save button last.
    const footer = (save, extra = '') => '<p class="desc-status" role="status"></p><div class="modal-footer chim-dialog-foot">' + extra + '<button type="button" class="btn-cancel" data-cancel>Cancel</button><button type="submit" class="btn-save">' + save + '</button></div>';

    // Edit Item (key fixed, current revision read first) or Add New Item (key typed, then checked).
    async function openEditor(opener, key = null) {
        if (blocked()) return;
        const m = modal(key ? 'Edit item' : 'Add item', opener);
        if (!key) {
            // Two steps: which item, then what NPCs know about it. Saved as your own (Manual) description.
            m.body.innerHTML = '<form data-new novalidate>'
                + '<p class="chim-edit-intro">Enter the plugin and local Form ID. Name, description and tags are optional.</p>'
                + '<fieldset class="chim-edit-section"><legend>1. Which item</legend>'
                + '<div class="chim-edit-row"><div><label for="new_plugin">Plugin file</label><small>For example <code>Skyrim.esm</code></small><input type="text" name="plugin" id="new_plugin" required maxlength="510" autocomplete="off" placeholder="Skyrim.esm"></div>'
                + '<div><label for="new_baseid">Form ID</label><small>8 characters starting with 00</small><input type="text" name="baseid" id="new_baseid" required pattern="00[0-9A-Fa-f]{6}" maxlength="8" autocomplete="off" placeholder="00012EB7"></div></div>'
                + '<small>Find both in xEdit. Use the item\'s own Form ID without its load-order number in front.</small></fieldset>'
                + '<fieldset class="chim-edit-section"><legend>2. What NPCs know</legend>'
                + '<label for="new_name">Name <span class="chim-edit-optional">optional</span></label><small>The item\'s name as NPCs say it.</small><input type="text" name="name" id="new_name" maxlength="510">'
                + '<label for="new_tags">Tags <span class="chim-edit-optional">optional</span></label><small>Separate inventory hints with |, for example merchant|trader. Up to 120 characters.</small><input type="text" name="tags" id="new_tags" maxlength="120">'
                + '<label for="new_description">Description</label><small>One or two sentences: what it looks like and anything notable about it.</small><textarea name="description" id="new_description" rows="5" maxlength="8000"></textarea></fieldset>'
                + footer('Add item') + '</form>';
            const form = m.body.querySelector('form');
            form.querySelector('[data-cancel]').addEventListener('click', m.close);
            form.addEventListener('input', () => { dirty = true; });
            form.elements.namedItem('plugin').focus();
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (blocked()) return;
                const plugin = form.elements.namedItem('plugin').value.trim(), baseid = form.elements.namedItem('baseid').value.trim();
                const name = form.elements.namedItem('name').value, description = form.elements.namedItem('description').value;
                if (!plugin) { m.status('Enter the plugin file, for example Skyrim.esm.', true); form.elements.namedItem('plugin').focus(); return; }
                if (!/^00[0-9A-Fa-f]{6}$/.test(baseid)) { m.status('Enter the Form ID as 8 characters starting with 00, for example 00012EB7.', true); form.elements.namedItem('baseid').focus(); return; }
                const tags = form.elements.namedItem('tags').value;
                if (new TextEncoder().encode(tags).length > 120) { m.status('Tags support up to 120 characters.', true); return; }
                if ([...name].length > 255 || [...description].length > 4000) { m.status('Name supports up to 255 characters; description supports up to 4000.', true); return; }
                const controls = [...form.querySelectorAll('input,textarea,button')];
                const focused = document.activeElement;
                controls.forEach(control => { control.disabled = true; });
                m.status('Checking this item…');
                let item;
                try {
                    item = (await api('/entry?' + new URLSearchParams({plugin, baseid}), null, 'GET', m.controller)).item;
                } catch (error) {
                    if (!m.live() || error.name === 'AbortError') return;
                    m.status(error.message, true);
                    controls.forEach(control => { control.disabled = false; });
                    refocus(focused, form.querySelector('[data-cancel]'));
                    return;
                }
                if (!m.live()) return;
                if (item.custom) {
                    // An override already exists: Add New never replaces it silently.
                    m.status('You already have an entry for ' + item.plugin + ' ' + item.baseid + '. Cancel, then use Edit on its row to change it. Your draft is kept.', true);
                    controls.forEach(control => { control.disabled = false; });
                    refocus(focused, form.querySelector('[data-cancel]'));
                    return;
                }
                await save(m, form, item, {name: name === '' ? null : name, description: description === '' ? null : description, tags}, controls, focused);
            });
            return;
        }
        m.status('Loading the item…');
        let item;
        try {
            item = (await api('/entry?' + new URLSearchParams({plugin: key.plugin, baseid: key.baseid}), null, 'GET', m.controller)).item;
        } catch (error) {
            if (m.live() && error.name !== 'AbortError') {
                m.body.innerHTML = '<p class="desc-status" role="alert">' + escape(error.message) + '</p><div class="modal-footer"><button type="button" class="btn-cancel" data-cancel>Cancel</button></div>';
                m.body.querySelector('[data-cancel]').addEventListener('click', m.close);
                m.body.querySelector('[data-cancel]').focus();
            }
            return;
        }
        if (!m.live()) return;
        const source = item.custom || item.supplied || {name: '', description: ''};
        const title = item.custom?.name || item.supplied?.name || '(unnamed item)';
        // The item, then the stock text (read-only, if any), then your version. Saving never changes the stock text.
        let yours = 'Saving makes your own copy (<strong>Manual</strong>). NPCs use it instead of the stock text, which stays as shipped.';
        if (item.custom && item.supplied) yours = 'NPCs use your version instead of the stock text. Remove it to go back to the stock text.';
        else if (item.custom) yours = 'There is no stock text for this item, so NPCs use only your description.';
        let removeButton = '';
        if (item.custom) removeButton = '<button type="button" class="btn-danger" data-remove>' + (item.supplied ? 'Remove my version' : 'Delete') + '</button>';
        m.body.innerHTML = '<form data-editor novalidate>'
            + '<p class="chim-edit-item"><strong>' + escape(title) + '</strong><span>' + escape(item.plugin) + ' &middot; ' + escape(item.baseid) + '</span></p>'
            + (item.supplied ? '<fieldset class="chim-edit-section chim-edit-section--stock"><legend>Stock text <span class="chim-edit-optional">read-only</span></legend>'
                + '<div class="chim-edit-stock"><strong>' + (item.supplied.name ? escape(item.supplied.name) : '(no name)') + '</strong>'
                + (item.supplied.description === null || item.supplied.description === '' ? '<span class="desc-none">(no description)</span>' : escape(item.supplied.description)) + '</div></fieldset>' : '')
            + '<fieldset class="chim-edit-section"><legend>Your version' + (item.custom ? ' ' + sources.badgeHtml(item.source ?? 'manual') : '') + '</legend><small>' + yours + '</small>'
            + '<label for="edit_name">Name <span class="chim-edit-optional">optional</span></label><small>The item\'s name as NPCs say it.</small><input type="text" name="name" id="edit_name" maxlength="510">'
            + '<label for="edit_tags">Tags <span class="chim-edit-optional">optional</span></label><small>Separate inventory hints with |, for example merchant|trader. Up to 120 characters.</small><input type="text" name="tags" id="edit_tags" maxlength="120">'
            + '<label for="edit_description">Description</label><small>One or two sentences: what it looks like and anything notable about it.' + (item.supplied ? ' Leave it blank to use the stock description.' : '') + '</small>'
            + '<textarea name="description" id="edit_description" rows="5" maxlength="8000"></textarea></fieldset>'
            + footer('Save changes', removeButton) + '</form>';
        const form = m.body.querySelector('form'), baseline = {};
        for (const field of ['name', 'description', 'tags']) {
            form.elements.namedItem(field).value = source[field] ?? '';
            baseline[field] = form.elements.namedItem(field).value;
        }
        const synchronize = () => { for (const field of ['name', 'description', 'tags']) form.elements.namedItem(field).disabled = pending || uncertain; };
        synchronize();
        form.addEventListener('input', () => { dirty = true; });
        form.querySelector('[data-cancel]').addEventListener('click', m.close);
        form.querySelector('[data-remove]')?.addEventListener('click', () => removeOwn(m, form, item, synchronize));
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (blocked() || form.dataset.conflict) return;
            // An untouched field resends its exact original (null, blank or full text); an edited one, even emptied, is sent as typed.
            const values = {};
            for (const field of ['name', 'description', 'tags']) values[field] = form.elements.namedItem(field).value === baseline[field] ? (source[field] ?? (field === 'tags' ? '' : null)) : form.elements.namedItem(field).value;
            // Browser maxlength counts UTF-16 units; the domain limits count Unicode characters.
            if (new TextEncoder().encode(values.tags).length > 120) { m.status('Tags support up to 120 characters.', true); return; }
            if ((values.name !== null && [...values.name].length > 255) || (values.description !== null && [...values.description].length > 4000)) { m.status('Name supports up to 255 characters; description supports up to 4000.', true); return; }
            const focused = document.activeElement;
            await save(m, form, item, values, [...form.querySelectorAll('input:not([readonly]),textarea,button')], focused, synchronize);
        });
        form.elements.namedItem('name').focus();
    }

    // Removes your own description of one item, after a confirmation; a stock item goes back to its stock text.
    async function removeOwn(m, form, item, synchronize) {
        if (blocked() || form.dataset.conflict) return;
        const question = item.supplied ? 'Remove your version? NPCs will use the stock text again.' : 'Delete this item? This cannot be undone.';
        if (!window.confirm(question)) return;
        const controls = [...form.querySelectorAll('input:not([readonly]),textarea,button')];
        pending = true;
        controls.forEach(control => { control.disabled = true; });
        m.status('Removing…');
        try {
            await api('/entry', {plugin: item.plugin, baseid: item.baseid, expected_revision: item.revision}, 'DELETE');
            if (!m.live()) return;
            pending = false; dirty = false;
            m.returnTo = null;
            m.close();
            showToast(item.supplied ? 'Your version was removed; the stock text is used again.' : 'Item deleted.');
            loadList({plugin: item.plugin, baseid: item.baseid});
        } catch (error) {
            if (!m.live()) return;
            if (!knownRejection(error)) unknownWrite();
            if (error.status === 409) form.dataset.conflict = '1';
            m.status(uncertain ? notice.textContent : error.message + (error.status === 409 ? ' Cancel and reopen this entry first.' : ''), true);
        } finally {
            pending = false;
            if (m.live()) {
                controls.forEach(control => { control.disabled = uncertain; });
                form.querySelector('[data-cancel]').disabled = false;
                synchronize();
                form.querySelector('button[type="submit"]').disabled = uncertain || Boolean(form.dataset.conflict);
            }
        }
    }

    // One revision-checked PUT; a verified save closes the modal, confirms with a toast and returns to the row.
    async function save(m, form, item, values, controls, focused, synchronize = () => {}) {
        const body = {plugin: item.plugin, baseid: item.baseid, expected_revision: item.revision, ...values};
        pending = true;
        controls.forEach(control => { control.disabled = true; });
        m.status('Saving…');
        try {
            const result = await api('/entry', body, 'PUT');
            if (!m.live()) return;
            if (result.item?.plugin !== body.plugin || result.item?.baseid !== body.baseid || !/^[0-9a-f]{64}$/.test(result.item?.revision || '') || result.item.custom?.name !== body.name || result.item.custom?.description !== body.description || result.item.custom?.tags !== body.tags) throw new Error('The save response could not be verified.');
            pending = false; dirty = false;
            m.returnTo = null;
            m.close();
            showToast((form.matches('[data-new]') ? 'New entry added: ' : 'Item saved: ') + (body.name ?? item.supplied?.name ?? body.baseid) + '.');
            loadList({plugin: item.plugin, baseid: item.baseid});
        } catch (error) {
            if (!m.live()) return;
            if (!knownRejection(error)) unknownWrite();
            if (error.status === 409) form.dataset.conflict = '1';
            m.status(uncertain ? notice.textContent : error.message + (error.status === 409 ? ' Cancel and reopen this entry before saving. Your draft remains here to copy.' : ''), true);
        } finally {
            pending = false;
            if (m.live()) {
                controls.forEach(control => { control.disabled = uncertain; });
                form.querySelector('[data-cancel]').disabled = false;
                synchronize();
                form.querySelector('button[type="submit"]').disabled = uncertain || Boolean(form.dataset.conflict);
                refocus(focused, form.querySelector('[data-cancel]'));
            }
        }
    }

    // Reviewed upload or removal of all your items: the complete affected rows, a JSON backup, and an explicit confirmation.
    async function reviewTransfer(opener, input = null) {
        if (blocked()) return;
        const reset = input === null, m = modal(reset ? 'Remove all Custom & Manual items' : 'Review item upload', opener, true);
        m.status('Loading complete review…');
        try {
            const body = reset ? {} : input.body;
            const preview = await api(reset ? '/reset/preview' : '/import/preview', body, 'POST', m.controller);
            if (!m.live()) return;
            const rows = reset ? preview.backup?.rows : preview.rows;
            if (!Array.isArray(rows) || rows.length > transfer.MAX_ROWS || !/^[0-9a-f]{64}$/.test(preview.preview_digest || '') || preview.backup?.format !== transfer.FORMAT) throw new Error('The complete review could not be verified.');
            const old = new Map(preview.backup.rows.map(row => [row.plugin + '|' + row.baseid, row]));
            const kept = new Set((Array.isArray(preview.protected_keys) ? preview.protected_keys : []).map(key => key.plugin + '|' + key.baseid));
            m.body.innerHTML = (input ? '<p>' + escape(input.kind) + ' upload. ' + escape(input.warnings.join(' ')) + '</p>' : '<p>This permanently removes all your Custom and Manual items. Stock descriptions remain. Download the JSON backup before applying.</p>')
                + (reset ? (rows.length ? '<p>' + preview.removed + ' to remove.</p>' : '') : '<p>' + preview.inserted + ' new · ' + preview.updated + ' replaced · ' + preview.unchanged + ' unchanged · ' + preview.removed + ' removed · ' + preview.kept + ' other overrides kept.</p>')
                + (!reset && preview.protected > 0 ? '<p>' + preview.protected + ' of your Manual items differ from this upload and are kept as you typed them (marked below).</p>' : '')
                + (!reset && (preview.protected > 0 || preview.replace_manual === true) ? '<label class="desc-check"><input type="checkbox" data-replace-manual' + (preview.replace_manual === true ? ' checked' : '') + '> Also replace my Manual items with the uploaded values (reviews again)</label>' : '')
                + '<div data-review></div><div class="desc-review-pages"><button type="button" data-prev>Previous</button><span data-page></span><button type="button" data-next>Next</button></div>'
                + '<p class="desc-status" role="status"></p>'
                + '<div class="modal-footer chim-dialog-foot"><label class="desc-check"' + (reset && !rows.length ? ' hidden' : '') + '><input type="checkbox" data-confirm> I reviewed the affected rows' + (reset ? ' and want to remove all custom items.' : ' and want to apply this upload.') + '</label>'
                + '<button type="button" class="btn-cancel" data-cancel>Cancel</button><button type="button" data-backup>Download JSON Backup</button><button type="button" data-again hidden>Review Again</button><button type="button" class="' + (reset ? 'btn-danger' : 'btn-save') + '" data-apply disabled>' + (reset ? 'Remove All' : 'Apply Upload') + '</button></div>';
            let offset = 0, backupRequested = false, expired = false;
            const apply = m.body.querySelector('[data-apply]'), confirm = m.body.querySelector('[data-confirm]');
            const page = () => {
                m.body.querySelector('[data-review]').innerHTML = '<div class="desc-review-table" tabindex="0" role="region" aria-label="Reviewed rows"><table><thead><tr><th scope="col">Plugin / Form ID</th><th scope="col">Reviewed Text</th></tr></thead><tbody>' + rows.slice(offset, offset + 50).map(row => '<tr><td>' + escape(row.plugin) + '<br>' + escape(row.baseid) + (kept.has(row.plugin + '|' + row.baseid) ? '<br><span class="library-source library-source--manual" title="Typed in the editor">Manual</span> <small>kept, not replaced</small>' : '') + '</td><td><details><summary>' + escape(row.name ?? '(null name)') + '</summary><p>Name: ' + escape(JSON.stringify(row.name)) + '</p><p>Tags: ' + escape(JSON.stringify(row.tags)) + '</p><pre>' + escape(JSON.stringify(row.description)) + '</pre>' + (!reset && old.has(row.plugin + '|' + row.baseid) ? '<strong>Current saved item</strong><p>' + escape(JSON.stringify(old.get(row.plugin + '|' + row.baseid).name)) + '</p><p>Tags: ' + escape(JSON.stringify(old.get(row.plugin + '|' + row.baseid).tags)) + '</p><pre>' + escape(JSON.stringify(old.get(row.plugin + '|' + row.baseid).description)) + '</pre>' : '') + '</details></td></tr>').join('') + '</tbody></table></div>';
                m.body.querySelector('[data-page]').textContent = rows.length ? (offset + 1) + '–' + Math.min(offset + 50, rows.length) + ' of ' + rows.length : '';
                // Nothing to review: the status line says so once, without an empty table and pager.
                m.body.querySelector('[data-review]').hidden = !rows.length;
                m.body.querySelector('.desc-review-pages').hidden = !rows.length;
                m.body.querySelector('[data-prev]').disabled = pending || offset === 0; m.body.querySelector('[data-next]').disabled = pending || offset + 50 >= rows.length;
            };
            const ready = () => { apply.disabled = blocked() || expired || !confirm.checked || (reset && (!backupRequested || !rows.length)); };
            m.body.querySelector('[data-prev]').addEventListener('click', () => { offset = Math.max(0, offset - 50); page(); });
            m.body.querySelector('[data-next]').addEventListener('click', () => { offset += 50; page(); });
            m.body.querySelector('[data-cancel]').addEventListener('click', m.close);
            m.body.querySelector('[data-backup]').addEventListener('click', () => { try { transfer.download(transfer.encode(preview.backup, 'json'), 'json', 'items-backup'); backupRequested = true; ready(); m.status('Backup download requested. Confirm that you have the file before a reset.'); } catch (error) { m.status(error.message, true); } });
            confirm.addEventListener('change', ready);
            m.body.querySelector('[data-again]').addEventListener('click', () => { m.returnTo = null; m.close(); reviewTransfer(opener, input); });
            // Replacing Manual items is opt-in and changes the review, so the choice reviews the upload again.
            m.body.querySelector('[data-replace-manual]')?.addEventListener('change', event => {
                m.returnTo = null; m.close();
                reviewTransfer(opener, {...input, body: {...input.body, replace_manual: event.currentTarget.checked}});
            });
            apply.addEventListener('click', async () => {
                if (blocked() || expired || !confirm.checked || (reset && (!backupRequested || !rows.length))) return;
                pending = true; m.dialog.querySelectorAll('button,input').forEach(control => { control.disabled = true; }); m.status('Applying reviewed changes…');
                try {
                    const result = await api(reset ? '/reset' : '/import', {...body, preview_digest: preview.preview_digest}, 'POST');
                    if (!m.live()) return;
                    if (result.applied !== true || result.preview_digest !== preview.preview_digest || ['inserted', 'updated', 'unchanged', 'protected', 'removed', 'kept'].some(field => result[field] !== preview[field])) throw new Error('The apply response could not be verified.');
                    pending = false; m.close();
                    showToast(reset ? 'All your items were removed (' + result.removed + '). Stock descriptions are unchanged.' : 'Upload applied: ' + result.inserted + ' new, ' + result.updated + ' replaced, ' + result.unchanged + ' unchanged' + (result.protected > 0 ? ', ' + result.protected + ' Manual kept as you typed them.' : '.'));
                    if (!reset) root.querySelector('[data-desc-file]').value = '';
                    loadList(true);
                } catch (error) {
                    if (!m.live()) return;
                    expired = true; if (!knownRejection(error)) unknownWrite();
                    m.status(uncertain ? notice.textContent : error.message + ' Review again before applying.', true); m.body.querySelector('[data-again]').hidden = uncertain;
                } finally { pending = false; if (m.live()) { m.dialog.querySelectorAll('button,input').forEach(control => { control.disabled = uncertain; }); m.body.querySelector('[data-cancel]').disabled = false; page(); ready(); refocus(m.body.querySelector('[data-again]'), m.body.querySelector('[data-cancel]')); } }
            });
            page(); ready(); m.status(reset && !rows.length ? 'There are no custom items to remove.' : 'Review every affected row. No changes have been applied.');
        } catch (error) {
            if (m.live() && error.name !== 'AbortError') {
                m.body.innerHTML = '<p class="desc-status" role="alert">' + escape(error.message) + '</p><div class="modal-footer"><button type="button" class="btn-cancel" data-cancel>Cancel</button></div>';
                m.body.querySelector('[data-cancel]').addEventListener('click', m.close);
                m.body.querySelector('[data-cancel]').focus();
            }
        }
    }

    root.querySelector('[data-desc-new]').addEventListener('click', event => openEditor(event.currentTarget));
    root.querySelector('[data-desc-reset]').addEventListener('click', event => reviewTransfer(event.currentTarget));
    root.querySelector('[data-desc-import]').addEventListener('click', async event => {
        if (blocked()) return;
        const opener = event.currentTarget, input = root.querySelector('[data-desc-file]'), file = input.files?.[0];
        notice.textContent = '';
        if (!file) { notice.textContent = 'Select a .csv (or chim JSON) file to upload first.'; input.focus(); return; }
        try {
            if (file.size > transfer.MAX_BYTES) throw new Error('Choose a file no larger than 4 MiB.');
            const decoded = transfer.decode(await file.arrayBuffer());
            if (!blocked()) reviewTransfer(opener, decoded);
        } catch (error) { if (!disposed) notice.textContent = error.message; }
    });
    root.querySelectorAll('[data-desc-export]').forEach(button => button.addEventListener('click', async () => {
        if (disposed || button.disabled) return;
        button.disabled = true;
        try {
            const body = await api('/export', null, 'GET', new AbortController());
            if (disposed) return;
            const kind = button.dataset.descExport;
            if (kind === 'csv' && !window.confirm(transfer.csvWarning + ' Download CSV?')) return;
            transfer.download(transfer.encode(body, kind), kind);
            showToast('Complete custom ' + kind.toUpperCase() + ' download requested.');
        } catch (error) { if (!disposed) notice.textContent = error.message; }
        finally { if (!disposed) button.disabled = false; }
    }));
    root.querySelector('[data-desc-example]').addEventListener('click', () => { if (!disposed) transfer.download(transfer.example(), 'csv', 'example-items'); });
    if (Object.keys(options).some(key => params.getAll(key).length > 1) || !/^(?:0|[1-9][0-9]{0,6})$/.test(options.offset) || Number(options.offset) > 1000000 || !/^[A-Z]?$/.test(options.letter) || [...options.q].length > 128 || options.q.includes('\0')) {
        content.innerHTML = '<p role="alert">Invalid item filters.</p><a href="' + escape(url({q: '', letter: '', source: '', offset: '0', order: 'asc'})) + '">Reset item filters</a>';
    } else loadList().then(() => { if (location.hash === '#entries') root.querySelector('#entries')?.scrollIntoView({block: 'start'}); });
})();
