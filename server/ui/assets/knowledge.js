/**
 * Oghma Infinium entries, after HerikaServer 47eaae92 ui/oghma_upload.php: the entries section (the shared library toolbar
 * with category and sort filters above Add New Entry and search, the article table and its pagination) and the Edit / Add New Oghma Entry modals.
 * Stock (supplied) articles (oghma-article) never change: their Edit saves a Manual addition (oghma-custom) beside them,
 * as the donor saved a custom override beside a factory row. Removal is reviewed on the Custom & Manual entries page.
 */
(() => {
    'use strict';
    const root = document.querySelector('.knowledge-page');
    const content = document.querySelector('#knowledge-content');
    if (!root || !content) return;
    // Old #entity/... bookmarks still open the generic editor, as chim-shell.js does on the other hub pages.
    const legacyEntity = window.location.hash.match(/^#entity\/([^/?#]+)/);
    if (legacyEntity) {
        try { window.location.replace(root.dataset.uiBase + '/entity/' + encodeURIComponent(decodeURIComponent(legacyEntity[1])) + window.location.hash); }
        catch { content.textContent = 'Invalid editor link. Choose a destination from the navigation above.'; }
        return;
    }
    const PAGE = 50;
    const params = new URLSearchParams(window.location.search);
    // One list of stock articles and your entries, filtered by Source (library-source.js). An older ?view=custom link
    // (the authored-only list) still opens its ?topic= entry as yours.
    const custom = params.get('view') === 'custom';
    const sources = window.ChimLibrarySource;
    const creating = params.get('new') === '1';
    const topic = params.get('topic');
    const offsetValue = Number(params.get('offset'));
    const offset = Number.isSafeInteger(offsetValue) && offsetValue >= 0 ? offsetValue : 0;
    const filters = {
        q: params.get('q') || '',
        category: params.get('category') || '',
        source: sources.read(params.get('source')),
        order: params.get('order') === 'desc' ? 'desc' : 'asc'
    };
    const fields = ['advanced_text', 'advanced_tags', 'basic_text', 'basic_tags'];
    const validTopic = value => Array.from(value).length <= 128 && /^[\p{Ll}\p{Lo}\p{N}][\p{Ll}\p{Lo}\p{N}_'\-]*$/u.test(value);
    let dirty = false, pending = false, uncertain = false, disposed = false;
    // The open entry modal, and whether a save in it changed what the list shows.
    let entry = null, listSequence = 0, toastTimer = 0;
    // Supplied categories from /oghma-catalog/status: undefined while that read is pending, null when it failed or an
    // older server omitted them (the exact-name field is used instead), else the server's sorted distinct names.
    let categories;
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const url = values => root.dataset.uiBase + '/configuration?' + new URLSearchParams({tab: 'oghma', ...values});
    const listState = {...filters, ...(offset ? {offset: String(offset)} : {})};
    const api = async (entity, path = '', body = null, method = 'PATCH') => {
        const response = await fetch(root.dataset.apiBase + '/' + entity + path, {cache: 'no-store', headers: {Accept: 'application/json', ...(body ? {'Content-Type': 'application/json'} : {})}, ...(body ? {method, body: JSON.stringify(body)} : {})});
        let data;
        try { data = await response.json(); } catch { throw Object.assign(new Error('The server returned an unreadable response.'), {status: response.status}); }
        if (!response.ok) throw Object.assign(new Error(data.error || 'Knowledge could not be loaded or saved.'), {status: response.status});
        return data;
    };
    window.addEventListener('beforeunload', event => { if (dirty || pending || uncertain) event.preventDefault(); });
    window.addEventListener('pagehide', event => { if (!event.persisted) disposed = true; });

    // Donor showToast(): a transient notice after a save, announced politely.
    const showToast = (message, duration = 5000) => {
        const toast = root.querySelector('#toast');
        if (!toast) return;
        toast.querySelector('.message').textContent = message;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toast.classList.remove('show'), duration);
    };

    // Database Management names the installed supplied catalog, as the donor named the table to verify.
    // The same read lists the supplied categories, as the donor listed DISTINCT category for its filter buttons.
    api('oghma-catalog', '/status').then(status => {
        if (disposed) return;
        const target = root.querySelector('[data-oghma-catalog-version]');
        if (target) target.textContent = typeof status.catalog_version === 'string' && status.catalog_version
            ? status.catalog_version + ' · ' + Number(status.stored_articles).toLocaleString() + ' articles'
            : 'not imported yet. Use Sync Stock Catalog to review and import it.';
        setCategories(Array.isArray(status.categories) ? [...new Set(status.categories.filter(name => typeof name === 'string' && name.trim()))] : null);
    }, () => {
        const target = root.querySelector('[data-oghma-catalog-version]');
        if (!disposed && target) target.textContent = 'status unavailable';
        if (!disposed) setCategories(null);
    });

    // The donor's modal covered only its iframe; this native modal dialog is placed over the same content frame.
    const frame = () => root.closest('#main-content') || document.documentElement;
    const fitFrame = dialog => {
        const box = frame().getBoundingClientRect();
        // Keep the dialog inside the viewport so the editor's Save and Cancel stay reachable where the frame is taller
        // than the window (narrow layouts); a frame mostly scrolled away falls back to the whole viewport.
        let top = Math.max(0, box.top), height = Math.min(window.innerHeight, box.bottom) - top;
        if (height < 320) { top = 0; height = window.innerHeight; }
        Object.assign(dialog.style, {top: top + 'px', left: box.left + 'px', width: box.width + 'px', height: height + 'px'});
        // The donor's 100vh was the iframe's height; the modal body is sized against the frame the same way.
        dialog.style.setProperty('--frame-height', height + 'px');
    };
    window.addEventListener('resize', () => { if (entry) fitFrame(entry.dialog); });

    const chips = (value, basic, empty = 'Everyone') => {
        const list = String(value ?? '').split(',').map(item => item.trim()).filter(Boolean);
        if (!list.length && empty === 'common') list.push('common');
        return list.length ? list.map(item => `<span class="oghma-class${basic ? ' oghma-class-basic' : ''}">${escape(item)}</span>`).join('') : `<span class="oghma-muted">${escape(empty)}</span>`;
    };
    const authoredChips = (row, level) => chips(row[level + '_tags'], level === 'basic',
        row.kind === 'addition' ? 'Stock tags' : (row[level + '_text']?.trim() ? 'common' : 'None'));

    // Copy for the edit modes, after the donor's EDIT_MODAL_MODES; CHIM adds text beside a supplied article instead of replacing it.
    // Wording of the four editor modes: a stock article (your text is added after it), your addition to one, your own
    // topic, and a new topic. One short note says what saving does; the fields say the rest.
    const MODES = {
        factory: {
            title: 'Add to stock article',
            note: 'This article ships with CHIM and stays as it is. What you write here is saved as your own <strong>Manual</strong> text and added after the stock text.',
            save: 'Save my addition'
        },
        override: {
            title: 'Edit your addition',
            note: 'Your text is added after this stock article. The stock text stays as shipped; delete your addition to go back to it.',
            save: 'Save changes'
        },
        custom: {title: 'Edit Oghma entry', note: 'Your own topic. Topics cannot be renamed; to rename one, add a new entry and delete this one.', save: 'Save changes'},
        new: {title: 'Add Oghma entry', note: 'A new topic NPCs can know about. Your entry is saved as <strong>Manual</strong>.', save: 'Add entry'}
    };
    // Per-level help. Standalone entries save a blank "who knows it" as common (every NPC); an addition's blank keeps the stock list.
    const levelHelp = {
        basic: {
            legend: 'Basic knowledge',
            what: 'What most people know about it.',
            text: 'A few sentences, written as general knowledge.',
            tags: 'Knowledge classes, comma-separated. <code>common</code> means every NPC.',
            backedTags: 'Leave blank to keep the stock list. <code>common</code> means every NPC.'
        },
        advanced: {
            legend: 'Advanced knowledge',
            what: 'Deeper detail only some people know. Optional.',
            text: 'The full detail, for NPCs with the right knowledge class.',
            tags: 'Knowledge classes, comma-separated, for example <code>scholar, mage</code>. Leave as <code>common</code> for every NPC.',
            backedTags: 'Leave blank to keep the stock list, for example <code>scholar, mage</code>. Do not use <code>common</code> here.'
        }
    };

    const modalMarkup = (mode, item, supplied) => {
        const m = MODES[mode];
        const backed = mode === 'factory' || mode === 'override';
        const readOnly = (label, value) => `<div class="chim-edit-ro"><span>${label}</span>${value ? escape(value) : '<span class="oghma-none">None</span>'}</div>`;
        // One knowledge level: the stock text (read-only) if any, your text, then who knows it.
        const level = key => {
            const help = levelHelp[key];
            const textName = key + '_text', tagsName = key + '_tags';
            const stockText = supplied && supplied[textName] ? `<div class="chim-edit-stock" aria-label="Stock ${help.legend} (read-only)">${escape(String(supplied[textName]).trim())}</div>` : '';
            const stockTags = supplied && supplied[tagsName] ? ` <span class="chim-edit-stock-tags">${escape(supplied[tagsName])}</span>` : '';
            return `<fieldset class="chim-edit-section"><legend>${help.legend}${key === 'advanced' ? ' <span class="chim-edit-optional">optional</span>' : ''}</legend><small>${help.what}</small>
                ${stockText ? '<span class="chim-edit-sublabel">Stock Text</span>' + stockText : ''}
                <label for="oghma_${textName}">${backed ? 'Your text (added after the stock text)' : 'Text'}</label><small>${help.text}</small>
                <textarea name="${textName}" id="oghma_${textName}" rows="${mode === 'new' ? 4 : 6}" maxlength="40000"${mode === 'new' && key === 'basic' ? ' aria-describedby="oghma_text_rule"' : ''}></textarea>
                <label for="oghma_${tagsName}">Who knows it</label><small>${backed ? help.backedTags : help.tags}${stockTags}</small>
                <input type="text" name="${tagsName}" id="oghma_${tagsName}" placeholder="${backed ? 'Stock list' : 'common'}"></fieldset>`;
        };
        return `<form novalidate>
            <p class="chim-edit-intro">${m.note}</p>
            <fieldset class="chim-edit-section"><legend>Topic</legend>
                <label for="oghma_topic" class="visually-hidden">Topic</label>
                <small id="oghma_topic_hint">${mode === 'new' ? 'The name NPCs look it up by, such as <code>whiterun</code> or <code>dragon_priests</code>.' : 'Topics cannot be renamed.'}</small>
                <input type="text" name="topic" id="oghma_topic" maxlength="256" aria-describedby="oghma_topic_hint" value="${escape(item.topic)}"${mode === 'new' ? ' required' : ' readonly aria-readonly="true" class="is-readonly"'}>
                ${mode === 'new' ? '<small id="oghma_text_rule">A new topic needs basic or advanced text.</small>' : ''}
            </fieldset>
            ${level('basic')}
            ${level('advanced')}
            ${backed ? `<details class="chim-edit-details"><summary>Stock details (read-only)</summary>${readOnly('Aliases', supplied?.aliases)}${readOnly('Tags', supplied?.keywords)}${readOnly('Category', supplied?.category)}</details>` : ''}
            <p class="oghma-status" role="status"></p>
            <div class="modal-footer chim-dialog-foot">
                ${mode === 'override' || mode === 'custom' ? `<button type="button" class="btn-danger" data-delete>${mode === 'override' ? 'Delete my addition' : 'Delete'}</button>` : ''}
                <button type="button" class="btn-cancel" data-cancel>Cancel</button>
                <button type="submit" class="btn-save">${escape(m.save)}</button>
            </div>
        </form>`;
    };

    // Only fields that differ from the loaded row are sent; supplied text is never writable.
    const bindEditor = (form, item, mode, current) => {
        const status = form.querySelector('.oghma-status');
        const isCreate = mode === 'new' || mode === 'factory';
        const editable = fields.filter(name => form.elements.namedItem(name));
        const baseline = {};
        // A new standalone entry starts its access at common, the same value the server applies to a blank level with text.
        const show = name => { form.elements.namedItem(name).value = item[name] ?? (mode === 'new' && name.endsWith('_tags') ? 'common' : ''); };
        const read = name => form.elements.namedItem(name).value;
        // An emptied text field is sent as null.
        const sent = name => read(name) || null;
        for (const name of editable) { show(name); baseline[name] = read(name); }
        const topicBaseline = form.elements.namedItem('topic').value;
        const changes = () => Object.fromEntries(editable.filter(name => read(name) !== baseline[name]).map(name => [name, sent(name)]));
        const track = () => { dirty = Object.keys(changes()).length > 0 || (mode === 'new' && form.elements.namedItem('topic').value !== topicBaseline); };
        form.addEventListener('input', track);
        form.addEventListener('change', track);
        form.querySelector('[data-cancel]').addEventListener('click', closeEntry);
        // Delete asks once, then removes exactly this one entry: the server reviews it (preview digest) and the
        // removal applies only to that reviewed row. Stock articles are never removed.
        form.querySelector('[data-delete]')?.addEventListener('click', async () => {
            if (pending || uncertain) return;
            const question = mode === 'override'
                ? 'Delete your addition to ' + item.topic + '? The stock article stays as shipped.'
                : 'Delete ' + item.topic + '? This cannot be undone.';
            if (!window.confirm(question)) return;
            pending = true;
            const controls = [...form.querySelectorAll('button,input,textarea')];
            controls.forEach(control => { control.disabled = true; });
            status.setAttribute('role', 'status');
            status.textContent = 'Deleting…';
            try {
                const selection = {operation: 'one', topic: item.topic};
                const preview = await api('oghma-custom-transfer', '/remove/preview', selection, 'POST');
                if (preview.removed !== 1 || !/^[0-9a-f]{64}$/.test(preview.preview_digest || '')) throw new Error('The entry to delete could not be confirmed.');
                const result = await api('oghma-custom-transfer', '/remove', {...selection, preview_digest: preview.preview_digest}, 'POST');
                if (result.applied !== true || result.removed !== 1) throw new Error('The delete could not be confirmed.');
                if (disposed || entry !== current) return;
                // Not busy any more, so the dialog can close; it reloads the list and shows the toast.
                pending = false;
                dirty = false;
                current.changed = true;
                current.message = mode === 'override' ? 'Your addition to ' + item.topic + ' was deleted.' : item.topic + ' was deleted.';
                closeEntry();
                return;
            } catch (error) {
                if (disposed || entry !== current) return;
                if (!(error.status >= 400 && error.status < 500)) uncertain = true;
                status.setAttribute('role', 'alert');
                status.textContent = uncertain ? 'The outcome is unknown. Reload the page before another change.' : error.message;
            } finally {
                pending = false;
                if (!disposed && entry === current && current.dialog.open) {
                    controls.forEach(control => { control.disabled = uncertain; });
                    form.querySelector('[data-cancel]').disabled = false;
                }
            }
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (pending || uncertain) return;
            status.setAttribute('role', 'status');
            const body = changes();
            if (mode === 'new') {
                body.topic = form.elements.namedItem('topic').value.trim();
                if (!body.topic) { status.setAttribute('role', 'alert'); status.textContent = 'Enter a topic.'; form.elements.namedItem('topic').focus(); return; }
            } else if (mode === 'factory') body.topic = item.topic;
            if (!Object.keys(body).filter(name => name !== 'topic').length && mode !== 'new') { status.textContent = 'No changes to save.'; return; }
            pending = true;
            const focused = document.activeElement;
            status.textContent = 'Saving…';
            const controls = [...form.querySelectorAll('input,textarea,button')];
            const previous = controls.map(control => control.disabled);
            controls.forEach(control => { control.disabled = true; });
            let saved = null;
            try {
                const result = await api('oghma-custom', isCreate ? '' : '/' + encodeURIComponent(item.topic), body, isCreate ? 'POST' : 'PATCH');
                if (disposed) return;
                saved = result?.item;
                if (typeof saved?.topic !== 'string' || !saved.topic || (mode !== 'new' && saved.topic !== item.topic)
                    || fields.some(name => saved[name] !== null && typeof saved[name] !== 'string')) {
                    saved = null;
                    throw new Error('The save response could not be verified.');
                }
            } catch (error) {
                if (disposed) return;
                // Any 4xx status, readable or not, is a refusal that wrote nothing; anything else leaves the outcome unknown.
                status.setAttribute('role', 'alert');
                if (!(error.status >= 400 && error.status < 500)) {
                    uncertain = true;
                    status.textContent = 'Save outcome unknown. Your draft is retained. Open the saved entry in another tab and compare before reloading; this form will not retry.';
                } else status.textContent = error.message;
            } finally {
                pending = false;
                if (!disposed && !saved) {
                    controls.forEach((control, index) => { control.disabled = previous[index] || (uncertain && control.type === 'submit'); });
                    const now = document.activeElement;
                    if (!(now && now !== document.body && now.isConnected && !now.disabled)) (form.contains(focused) && !focused.disabled ? focused : form.querySelector('[data-cancel]')).focus();
                }
            }
            if (!saved || disposed) return;
            // As the donor's POST and reload did: the modal closes, a toast confirms, and the list shows the saved row.
            dirty = false;
            current.changed = true;
            current.topic = saved.topic;
            current.message = mode === 'new'
                ? 'Saved new entry ' + saved.topic + '.' + ' It is listed as Manual.'
                : 'Saved your text for ' + saved.topic + '.';
            current.dialog.close();
            current.finish();
        });
    };

    // Closes the entry modal unless a write is pending or the user keeps an unsaved draft; the list URL comes back.
    function closeEntry() {
        if (!entry || pending) return;
        if ((dirty || uncertain) && !window.confirm(uncertain ? 'The save outcome is unknown. Close this entry without checking it?' : 'Discard unsaved Oghma changes?')) return;
        dirty = false;
        const closing = entry;
        closing.dialog.close();
        closing.finish();
    }

    // Opens one topic (or a new entry) over the list; Cancel or Escape returns focus to the row's Edit button.
    const openEntry = async (request, opener) => {
        if (entry || pending) return;
        const dialog = document.createElement('dialog');
        dialog.className = 'oghma-modal';
        dialog.setAttribute('aria-labelledby', 'oghma-modal-title');
        dialog.innerHTML = '<div class="modal-container"><div class="modal-header"><div class="chim-dialog-head"><h2 class="modal-title" id="oghma-modal-title" tabindex="-1"></h2><button type="button" class="chim-dialog-close" aria-label="Close" data-dialog-close>&times;</button></div><p class="modal-subtitle" hidden></p></div><div class="modal-body"><p role="status">Loading entry…</p></div></div>';
        const title = dialog.querySelector('.modal-title');
        title.textContent = request.creating ? MODES.new.title : 'Edit Oghma Entry';
        const current = entry = {dialog, opener, topic: request.topic, changed: false, message: ''};
        window.history.replaceState(null, '', url(request.creating ? {...listState, new: '1', ...(request.topic ? {topic: request.topic} : {})} : {...listState, topic: request.topic}));
        dialog.addEventListener('cancel', event => { event.preventDefault(); closeEntry(); });
        dialog.querySelector('[data-dialog-close]').addEventListener('click', () => closeEntry());
        // A click on the dimmed frame outside the modal closes it, as the donor's backdrop click did on Descriptions.
        dialog.addEventListener('click', event => { if (event.target === dialog) closeEntry(); });
        // The cleanup runs once, from closeEntry() directly or from the dialog's close event (Escape, backdrop),
        // whichever comes first: some browsers do not deliver the close event reliably.
        let finished = false;
        current.finish = async () => {
            if (finished) return;
            finished = true;
            dialog.remove();
            entry = null;
            uncertain = false;
            if (disposed) return;
            window.history.replaceState(null, '', url(listState));
            if (current.changed) {
                showToast(current.message);
                await repaintAfterSave();
            }
            if (disposed) return;
            // The row may have been redrawn; find its Edit button again by topic, then fall back to Add New Entry.
            const target = (current.opener?.isConnected ? current.opener : null)
                || (current.topic ? [...content.querySelectorAll('[data-entry-topic]')].find(button => button.dataset.entryTopic === current.topic) : null)
                || content.querySelector('[data-entry-new]');
            target?.focus();
            target?.scrollIntoView({block: 'nearest'});
            const failure = content.querySelector('[data-list-error]');
            if (failure) failure.scrollIntoView({block: 'nearest'});
        };
        dialog.addEventListener('close', current.finish, {once: true});
        root.append(dialog);
        fitFrame(dialog);
        dialog.showModal();
        title.focus();
        const body = dialog.querySelector('.modal-body');
        try {
            let mode, item, supplied = null;
            if (request.creating) {
                mode = 'new';
                item = {topic: request.topic || ''};
            } else if (request.source === 'custom') {
                item = (await api('oghma-custom', '/' + encodeURIComponent(request.topic))).item;
                if (item.kind === 'addition') supplied = (await api('oghma-article', '/' + encodeURIComponent(request.topic))).item;
                mode = item.kind === 'addition' ? 'override' : 'custom';
            } else {
                supplied = (await api('oghma-article', '/' + encodeURIComponent(request.topic))).item;
                // A supplied article with an authored addition edits that addition rather than failing to create a duplicate.
                try { item = (await api('oghma-custom', '/' + encodeURIComponent(request.topic))).item; }
                catch (error) { if (error.status !== 404) throw error; item = null; }
                mode = item ? 'override' : 'factory';
                item = item || {topic: supplied.topic};
            }
            if (disposed || entry !== current) return;
            title.textContent = MODES[mode].title;
            current.topic = item.topic || null;
            body.innerHTML = modalMarkup(mode, item, supplied ? {advanced_text: supplied.advanced_text, advanced_tags: supplied.advanced_tags ? 'Stock: ' + supplied.advanced_tags : '', basic_text: supplied.basic_text, basic_tags: supplied.basic_tags ? 'Stock: ' + supplied.basic_tags : '', aliases: supplied.aliases, keywords: supplied.keywords, category: supplied.category} : null);
            const form = body.querySelector('form');
            bindEditor(form, item, mode, current);
            // Land on the first field the user can actually change, as the donor did.
            (mode === 'new' ? form.elements.namedItem('topic') : form.elements.namedItem('basic_text')).focus({preventScroll: true});
            body.scrollTop = 0;
            dialog.scrollTop = 0;
        } catch (error) {
            if (disposed || entry !== current) return;
            body.innerHTML = '<p class="oghma-status" role="alert">' + escape(error.message) + '</p><div class="modal-footer"><button type="button" class="btn-cancel" data-cancel>Cancel</button></div>';
            body.querySelector('[data-cancel]').addEventListener('click', closeEntry);
            body.querySelector('[data-cancel]').focus();
        }
    };

    // Shared numbered pager (library-list.js), as on every paged library page.
    const pageLinks = total => window.ChimLibraryList.pagerHtml({offset, size: PAGE, total, label: 'Oghma Infinium entries pagination',
        hrefFor: start => url({...filters, ...(start > 0 ? {offset: String(start)} : {})}) + '#entries'});

    // The controls after "All Categories": donor-style links once the categories are known, the exact-name field when
    // they cannot be listed, and a short notice while the status read is still pending.
    // Categories read as words ("locationother" as "Other Locations"); the stored key stays in links and tooltips.
    const categoryLabel = name => {
        const special = {locationother: 'Other Locations', npcs: 'NPCs'};
        if (special[name]) return special[name];
        return String(name).replace(/[_-]+/g, ' ').replace(/\b\w/g, letter => letter.toUpperCase());
    };
    const categoryOptions = () => {
        if (categories === undefined) return '<span class="oghma-muted" data-category-pending>Loading categories&hellip;</span>';
        if (categories === null) return `<input type="text" name="category" value="${escape(filters.category)}" placeholder="Exact category, e.g. whiterun" aria-labelledby="oghma-category-label"><button type="submit" class="alphabet-button"${filters.category ? ' aria-current="page"' : ''}>Filter</button>`;
        // A bookmarked category the catalog no longer lists stays visible as the active choice.
        const names = filters.category && !categories.includes(filters.category) ? [filters.category, ...categories] : categories;
        return names.map(name => `<a class="alphabet-button" href="${escape(url({...filters, category: name}) + '#entries')}"${name === filters.category ? ' aria-current="page"' : ''} title="${escape(name)}">${escape(categoryLabel(name))}</a>`).join('');
    };
    // The status read can settle before or after the list is drawn; a drawn list swaps only the pending notice, so the
    // focusable "All Categories" link before it is never replaced. A later redraw reads the settled value directly.
    const setCategories = value => {
        if (categories !== undefined) return;
        categories = value;
        const pendingNotice = content.querySelector('[data-category] [data-category-pending]');
        if (pendingNotice) pendingNotice.outerHTML = categoryOptions();
    };

    // A stock row is a supplied article (Edit saves your addition beside it); a custom or manual row is your entry,
    // either added to a stock article or a topic of its own.
    // Stock keywords can carry stray spaces before commas ("Sheogorath ,Hircine"), which wrapped a comma onto the next line.
    const keywordList = value => String(value ?? '').split(',').map(word => word.trim()).filter(Boolean).join(', ');
    // Some stock texts start with a line break, which pushed the cell text a line below its neighbours.
    const cellText = value => String(value ?? '').trim();
    const stockRow = row => `<tr><td>${escape(row.topic)}</td><td>${row.aliases ? escape(row.aliases) : '<span class="oghma-none">None</span>'}</td><td>${escape(cellText(row.advanced_text))}</td><td class="oghma-class-cell">${chips(row.advanced_tags, false)}</td><td>${escape(cellText(row.basic_text))}</td><td class="oghma-class-cell">${chips(row.basic_tags, true)}</td><td>${escape(keywordList(row.keywords))}</td><td>${escape(row.category ? categoryLabel(row.category) : '')}</td><td>${sources.badgeHtml('stock')}</td><td><button type="button" class="action-button edit" data-entry-topic="${escape(row.topic)}" data-entry-source="catalog" title="Editing this stock article saves your text as a separate Manual entry. The stock article stays unchanged." aria-label="Edit stock article ${escape(row.topic)} and save your addition">Edit</button></td></tr>`;
    const yourRow = row => `<tr><td>${escape(row.topic)}</td><td><span class="oghma-none">${row.kind === 'addition' ? 'Adds to the stock article' : 'Own topic'}</span></td><td>${escape(cellText(row.advanced_text))}</td><td class="oghma-class-cell">${authoredChips(row, 'advanced')}</td><td>${escape(cellText(row.basic_text))}</td><td class="oghma-class-cell">${authoredChips(row, 'basic')}</td><td><span class="oghma-none">None</span></td><td>${escape(row.category ? categoryLabel(row.category) : '')}</td><td>${sources.badgeHtml(row.source, row.kind === 'addition' ? 'adds to stock' : '')}</td><td><button type="button" class="action-button edit" data-entry-topic="${escape(row.topic)}" data-entry-source="custom" aria-label="Edit your entry ${escape(row.topic)}">Edit</button></td></tr>`;

    const renderList = async () => {
        const read = ++listSequence;
        const query = new URLSearchParams({limit: String(PAGE), offset: String(offset), order: filters.order, q: filters.q});
        if (filters.category) query.set('category', filters.category);
        if (filters.source) query.set('source', filters.source);
        const list = await api('oghma-library', '?' + query);
        if (disposed || read !== listSequence) return;
        const first = list.items.length ? offset + 1 : 0, last = offset + list.items.length;
        const filtered = Boolean(filters.q || filters.category || filters.source || offset);
        const empty = filtered ? 'No entries found.' : 'No articles are stored. Use Sync Stock Catalog to review and import the stock catalog.';
        const sortLink = order => escape(url({...filters, order}) + '#entries');
        content.innerHTML = `<h2 id="entries" class="chim-library-database-title visually-hidden" tabindex="-1">Oghma Infinium Entries</h2>
            <div class="chim-library-toolbar">
                <div class="chim-library-filters">
                    <div class="chim-library-filter"><strong class="chim-library-filter-label" id="oghma-category-label">Filter By Category:</strong>
                        <form class="filter-buttons" role="group" aria-labelledby="oghma-category-label" data-category><a class="alphabet-button" href="${escape(url({...filters, category: ''}) + '#entries')}"${filters.category ? '' : ' aria-current="page"'}>All Categories</a>${categoryOptions()}</form></div>
                    <div class="chim-library-filter chim-library-filter--fixed"><strong class="chim-library-filter-label" id="oghma-source-label">Source:</strong><div class="filter-buttons" role="group" aria-labelledby="oghma-source-label">${sources.filterHtml(filters.source, value => url({...filters, source: value}) + '#entries')}</div></div>
                    <div class="chim-library-filter chim-library-filter--fixed"><strong class="chim-library-filter-label" id="oghma-sort-label">Sort Order:</strong><div class="filter-buttons" role="group" aria-labelledby="oghma-sort-label"><a class="alphabet-button" href="${sortLink('asc')}"${filters.order === 'asc' ? ' aria-current="page"' : ''}>Ascending</a><a class="alphabet-button" href="${sortLink('desc')}"${filters.order === 'desc' ? ' aria-current="page"' : ''}>Descending</a></div></div>
                </div>
                <div class="action-container">
                    <button type="button" class="action-button add-new" data-entry-new>Add Entry</button>
                    <form class="search-container" role="search" data-search><input type="text" id="searchBox" name="q" value="${escape(filters.q)}" placeholder="Search topics, aliases, or tags..." aria-label="Search entries" maxlength="256"><button type="submit" class="action-button edit">Search</button></form>
                </div>
            </div>
            ${list.total > 0 ? window.ChimLibraryList.countHtml({first, last, total: list.total, noun: list.total === 1 ? 'entry' : 'entries', size: PAGE, offset}) : ''}
            <div class="table-container" tabindex="0" role="region" aria-label="Oghma Infinium entries"><table class="oghma-entries"><thead><tr>${['Topic', 'Aliases', 'Topic Description (Advanced)', 'Knowledge Class (Advanced)', 'Topic Description (Basic)', 'Knowledge Class (Basic)', 'Tags', 'Category', 'Source', 'Actions'].map(head => '<th scope="col">' + head + '</th>').join('')}</tr></thead>
            <tbody>${list.items.map(row => row.source === 'stock' ? stockRow(row) : yourRow(row)).join('')}</tbody></table></div>
            ${list.items.length ? '' : '<p>' + escape(empty) + '</p>' + (filtered ? `<p><a href="${escape(url({order: filters.order}) + '#entries')}">Clear search and filters</a></p>` : '')}
            ${pageLinks(list.total)}`;
        content.querySelector('[data-search]').addEventListener('submit', event => {
            event.preventDefault();
            // A new search changes the result set, so it starts again at the first page.
            window.location.assign(url({...filters, q: event.currentTarget.elements.namedItem('q').value.trim()}) + '#entries');
        });
        // Only the exact-name fallback submits; the category links navigate on their own.
        content.querySelector('[data-category]')?.addEventListener('submit', event => {
            event.preventDefault();
            const field = event.currentTarget.elements.namedItem('category');
            if (field) window.location.assign(url({...filters, category: field.value.trim()}) + '#entries');
        });
    };

    // After a save the list is read again; when that read fails the existing rows stay, marked out of date, with a retry.
    const repaintAfterSave = async () => {
        try {
            await renderList();
            return true;
        } catch (error) {
            if (disposed) return false;
            let notice = content.querySelector('[data-list-error]');
            if (!notice) {
                notice = document.createElement('div');
                notice.className = 'knowledge-list-error';
                notice.dataset.listError = '';
                notice.innerHTML = '<p role="alert"></p><button type="button" class="action-button edit" data-list-retry>Reload List</button>';
                content.prepend(notice);
            }
            notice.querySelector('[role="alert"]').textContent = 'Your save was stored, but the list could not be read again: ' + error.message + ' The rows below may be out of date.';
            return false;
        }
    };

    content.addEventListener('click', async event => {
        const retry = event.target.closest('[data-list-retry]');
        if (retry) {
            if (retry.disabled) return;
            retry.disabled = true;
            const ok = await repaintAfterSave();
            if (disposed) return;
            (ok ? content.querySelector('#entries') : retry)?.focus();
            retry.disabled = false;
            return;
        }
        const button = event.target.closest('button[data-entry-topic],button[data-entry-new]');
        if (!button) return;
        if (button.hasAttribute('data-entry-new')) openEntry({creating: true, topic: null}, button);
        else openEntry({creating: false, topic: button.dataset.entryTopic, source: button.dataset.entrySource === 'custom' ? 'custom' : 'catalog'}, button);
    });

    const start = async () => {
        if (topic !== null && !validTopic(topic)) throw new Error('Invalid topic.');
        // A list that cannot be read still lets a direct entry link open.
        const listed = await renderList().then(() => true, error => {
            if (!disposed) content.innerHTML = '<p class="error" role="alert">' + escape(error.message) + '</p><a href="' + escape(url({})) + '">Back To Oghma Infinium</a>';
            return false;
        });
        if (disposed) return;
        if (listed && window.location.hash === '#entries') content.querySelector('#entries')?.scrollIntoView({block: 'start'});
        if (!listed && !creating && topic === null) return;
        // A direct link or reload with an entry opens it over its list.
        if (creating) openEntry({creating: true, topic}, content.querySelector('[data-entry-new]'));
        else if (topic !== null) openEntry({creating: false, topic, source: custom ? 'custom' : 'catalog'}, [...content.querySelectorAll('[data-entry-topic]')].find(button => button.dataset.entryTopic === topic) || null);
    };
    start().catch(error => { if (!disposed) content.innerHTML = '<p class="error" role="alert">' + escape(error.message) + '</p><a href="' + escape(url({})) + '">Back To Oghma Infinium</a>'; });
})();
