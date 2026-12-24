// Both the in-game browser and Roleplay use the same confirmed narrator and diary history.
(() => {
    'use strict';
    const panel = document.getElementById('narrator-diary');
    if (!panel || window.ChimEditorRedirecting) return;
    const {apiRoot, playthroughId, sessionId} = panel.closest('[data-requested-diary]').dataset;
    const scope = {playthrough_id: playthroughId, session_id: sessionId};
    const ui = Object.fromEntries([...panel.querySelectorAll('[data-nd]')].map(node => [node.dataset.nd, node]));
    const controls = panel.querySelectorAll('select, button, input');
    let page, offset = 0, fingerprint, serial = 0;
    const embedded = location.hash.startsWith('#narrator/');
    const wrongLoad = embedded && location.hash !== '#narrator/' + playthroughId + '/' + sessionId;

    // Clear the old author's text and permission before switching to a different page.
    function clear() {
        page = null;
        ui.entries.replaceChildren();
        ui.entries.className = '';
        ui.author.replaceChildren();
        ui.enabled.parentElement.hidden = ui.preview.hidden = ui.older.hidden = ui.newer.hidden = true;
    }

    function dismiss() {
        fingerprint = null;
        ui.sources.textContent = ui.destination.textContent = '';
        ui.review.hidden = true;
    }

    // Keep the original name on each entry, even if the narrator has since been renamed.
    function render(book) {
        page = book;
        for (const [id, name] of Object.entries(book.authors)) {
            const label = name + (id === book.active ? ' (active)' : '');
            ui.author.add(new Option(label, id, false, id === book.author));
        }
        const active = book.active && book.active === book.author;
        ui.enabled.parentElement.hidden = !active;
        ui.enabled.checked = book.enabled;
        ui.preview.hidden = !active || !book.enabled;
        ui.newer.hidden = !offset;
        ui.older.hidden = !book.more;
        ui.status.textContent = !book.active ? 'Select a narrator in game to write an entry.'
            : !active ? 'Only the active narrator can write a new entry.'
            : !book.enabled ? 'Allow requests to write entries manually. Nothing is sent automatically.'
            : book.entries.length ? '' : 'No entries yet. Preview the events before sending them.';
        ui.entries.className = book.entries.length ? 'rd-list' : '';
        for (const entry of book.entries) {
            const article = document.createElement('article');
            article.className = 'rd-day';
            article.dataset.entryId = entry.entry_id;
            const title = document.createElement('h3');
            title.textContent = [entry.author_name, entry.game_date, entry.game_time].join(' · ');
            const body = document.createElement('div');
            body.className = 'rd-entry rd-text';
            const text = document.createElement('p');
            text.textContent = entry.text;
            body.append(text);
            article.append(title, body);
            ui.entries.append(article);
        }
    }

    // A late answer cannot repopulate a closed panel. Previewing never contacts a model.
    async function run(action, values = {}, start = 0) {
        const request = ++serial;
        dismiss();
        if (action === 'book') clear();
        if (wrongLoad) {
            ui.status.textContent = 'The loaded game changed. Reopen Diaries.';
            return;
        }
        controls.forEach(control => { control.disabled = true; });
        ui.status.textContent = action === 'request' ? 'Writing diary entry…' : 'Loading…';
        try {
            const response = await fetch(apiRoot + '/narrator-diary/' + action, {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-Chim-Request': 'narrator-diary'},
                body: JSON.stringify({...scope, ...values}),
            });
            const answer = await response.json();
            if (request !== serial) return;
            if (!response.ok) {
                if (action === 'settings' || answer.code === 'no_loaded_game' || answer.code === 'stale_author') clear();
                ui.status.textContent = answer.error || 'Refresh the diary and try again.';
                return;
            }
            if (action === 'preview') {
                fingerprint = answer.source_fingerprint;
                ui.review.hidden = false;
                ui.sources.textContent = [answer.instructions, ...answer.lines].join('\n\n');
                ui.destination.textContent = 'Send these events and narrator details to '
                    + [answer.connector_label, answer.connector_host].filter(Boolean).join(' · ') + ' for one entry?';
                ui.status.textContent = '';
                ui.review.querySelector('summary').focus();
            } else {
                clear();
                offset = start;
                render(answer);
            }
        } catch {
            if (request === serial) {
                if (action === 'settings') clear();
                ui.status.textContent = 'Could not read the diary. Try Refresh.';
            }
        } finally {
            if (request === serial) {
                controls.forEach(control => { control.disabled = false; });
                ui.author.disabled = !page?.author;
            }
        }
    }

    function read(start) {
        run('book', {narrator_id: ui.author.value, offset: start}, start);
    }

    ui.author.onchange = () => read(0);
    ui.newer.onclick = () => read(offset - 10);
    ui.older.onclick = () => read(offset + 10);
    ui.refresh.onclick = () => run('book');
    ui.enabled.onchange = () => run('settings', {
        narrator_id: page.author, revision: page.revision, enabled: ui.enabled.checked,
    });
    ui.preview.onclick = () => run('preview', {narrator_id: page.author});
    ui.cancel.onclick = () => { dismiss(); ui.preview.focus(); };
    ui.write.onclick = () => run('request', {narrator_id: page.author, consent: true, source_fingerprint: fingerprint});
    panel.ontoggle = () => {
        if (panel.open) {
            run('book');
        } else {
            ++serial;
            clear();
            dismiss();
        }
    };
    if (embedded) {
        panel.closest('[data-requested-diary]').classList.add('nd-embedded');
        panel.open = true;
        panel.scrollIntoView();
    }
})();
