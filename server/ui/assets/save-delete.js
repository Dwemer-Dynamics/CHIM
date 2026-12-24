/**
 * Control Panel › Playthrough Management › Delete a save (advanced).
 * GET /edit/save-delete lists {active, backup_ready, saves:[{playthrough_id, short_id, label, created_at, updated_at,
 * last_gamets, events, memories, diaries, save_points}]}, the inactive saves only. POST /edit/save-delete with
 * {playthrough_id, confirm} deletes one after the server has made a database backup; confirm is the save's label or
 * short ID, typed in the dialog. Every request sends X-Chim-Request: save-delete with a JSON Content-Type, as the
 * route's same-origin check requires. The list is read when the section is first opened and after every delete.
 * Each save shows the shared server label (SaveLabel: save name, else character name, else "New game") with its
 * label_detail and short ID. The confirmation is the short ID, or the save or character name when the game reported one.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.control-page[data-control-tab="storage"]');
    const section = root?.querySelector('[data-save-delete]');
    const details = section?.querySelector('[data-sd-details]');
    const content = section?.querySelector('[data-sd-content]');
    const statusLine = section?.querySelector('[data-sd-status]');
    const errorLine = section?.querySelector('[data-sd-error]');
    if (!root || !section || !details || !content || !statusLine || !errorLine) return;
    const PATH = root.dataset.apiBase + '/save-delete';
    const MARKER = 'save-delete';
    const GAMETS_PER_DAY = 10000000;

    const el = (tag, props = {}, ...children) => {
        const node = document.createElement(tag);
        Object.entries(props).forEach(([key, value]) => {
            if (value === null || value === undefined || value === false) return;
            if (key === 'text') node.textContent = String(value);
            else if (key === 'className') node.className = value;
            else node.setAttribute(key, value === true ? '' : String(value));
        });
        children.flat().forEach(child => { if (child !== null && child !== undefined && child !== false) node.append(child); });
        return node;
    };
    const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
    const count = value => Number.isInteger(value) && value >= 0;
    const validSave = item => isObject(item) && typeof item.playthrough_id === 'string' && typeof item.short_id === 'string'
        && typeof item.label === 'string' && typeof item.created_at === 'string' && typeof item.updated_at === 'string'
        && (item.last_gamets === null || Number.isFinite(item.last_gamets))
        && count(item.events) && count(item.memories) && count(item.diaries) && count(item.save_points);
    const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
    const ERRORS = {
        active: 'That save is the one you are playing now, so it cannot be deleted. Load another save first.',
        not_found: 'That save no longer exists.',
        confirm_mismatch: 'The confirmation did not match the save. Nothing was deleted.',
        no_active_playthrough: 'No save is playing right now, so the delete has nowhere to be recorded. Load a save first.',
        not_ready: 'The backup folder is missing or not writable, so no backup could be made. Nothing was deleted.',
        job_running: 'A database restore is running. Try again when it has finished. Nothing was deleted.',
        busy: 'Another backup is running. Try again in a moment. Nothing was deleted.',
    };

    let busy = false;
    let loaded = false;
    let dialog = null;

    const say = message => { errorLine.textContent = ''; statusLine.textContent = message; };
    const alarm = message => { statusLine.textContent = ''; errorLine.textContent = message; };

    async function request(body) {
        const write = body !== undefined;
        let reply;
        try {
            reply = await fetch(PATH, {
                method: write ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': MARKER},
                ...(write ? {body: JSON.stringify(body)} : {}),
            });
        } catch {
            throw new Error('The server could not be reached.');
        }
        const value = await reply.json().catch(() => null);
        if (!reply.ok) {
            const code = isObject(value) && typeof value.error === 'string' ? value.error : '';
            if (reply.status === 403) throw new Error('The server refused this request. Reload the page and try again.');
            if (ERRORS[code]) throw new Error(ERRORS[code]);
            throw new Error('The server answered HTTP ' + reply.status + '. Nothing was deleted unless the list says so.');
        }
        if (!isObject(value)) throw new Error('The server sent an answer this page cannot read.');
        return value;
    }

    const when = value => {
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return String(value);
        return `${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0')} ${date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0')}`;
    };
    // Same wording as the Saves table in Manage Saves when nothing has been saved yet.
    const day = gamets => (Number.isFinite(gamets) && gamets >= 0 ? `Day ${Math.floor(gamets / GAMETS_PER_DAY) + 1}` : 'Not saved yet');
    const loses = save => `${plural(save.events, 'event', 'events')}, ${plural(save.memories, 'memory', 'memories')}, ${plural(save.diaries, 'diary entry', 'diary entries')}`;
    const text = value => (typeof value === 'string' ? value.trim() : '');
    // A save has a name to type only once the game reported a character or the player named the save.
    const named = save => text(save.save_name) !== '' || text(save.character_name) !== '';
    const accepts = (save, typed) => {
        const value = typed.trim().toLowerCase();
        return value !== '' && [save.short_id, save.playthrough_id, text(save.save_name), text(save.character_name)]
            .some(name => name !== '' && name.toLowerCase() === value);
    };

    function render(data) {
        content.replaceChildren();
        content.setAttribute('aria-busy', 'false');
        if (!data.backup_ready) {
            content.append(el('p', {className: 'pt-copy-reason', text: 'Deleting needs a backup first, and the backup folder is missing or not writable. Check Control Panel › Database.'}));
        }
        if (data.saves.length === 0) {
            content.append(el('p', {className: 'empty-state', text: 'No saves to delete. The save you are playing now is never listed.'}));
            return;
        }
        const rows = data.saves.map(save => {
            const remove = el('button', {type: 'button', className: 'btn-base pt-copy-danger-quiet', text: 'Delete…',
                'aria-label': `Delete ${save.label} (${save.short_id})`, disabled: !data.backup_ready});
            remove.addEventListener('click', () => confirmDelete(save, remove));
            // Race, level and day only: Last Played has its own column.
            const detail = text(save.label_detail);
            // Same rule as the Saves lists' "Show empty saves" (save-label.js): no save point and under 5 events.
            const empty = save.save_points === 0 && save.events < 5;
            // The short save ID stays out of view; it is the name's tooltip.
            const name = [el('span', {text: window.SaveLabel.name(save), title: `Save ID ${save.short_id}`}),
                empty ? el('span', {className: 'status-pill pt-copy-inactive sd-empty', text: 'Empty'}) : null,
                detail ? el('div', {className: 'pt-copy-muted sd-detail', text: detail}) : null];
            return el('tr', {},
                el('th', {scope: 'row', className: 'chim-keep-case'}, name),
                el('td', {text: when(save.last_played_at || save.updated_at)}),
                el('td', {text: day(save.last_gamets)}),
                el('td', {text: loses(save)}),
                el('td', {text: String(save.save_points)}),
                el('td', {}, remove));
        });
        content.append(el('div', {className: 'table-container pt-copy-table-container', tabindex: '0', role: 'region', 'aria-labelledby': 'sd-title'},
            el('table', {className: 'pt-copy-table'},
                el('caption', {className: 'visually-hidden', text: 'Saves that can be deleted'}),
                el('thead', {}, el('tr', {},
                    el('th', {scope: 'col', text: 'Save'}),
                    el('th', {scope: 'col', text: 'Last Played'}),
                    el('th', {scope: 'col', text: 'Reached'}),
                    el('th', {scope: 'col', text: 'Would Lose'}),
                    el('th', {scope: 'col', text: 'Save Points'}),
                    el('th', {scope: 'col', text: 'Delete'}))),
                el('tbody', {}, rows))));
    }

    async function load() {
        content.setAttribute('aria-busy', 'true');
        try {
            const data = await request();
            if (!Array.isArray(data.saves) || !data.saves.every(validSave) || typeof data.backup_ready !== 'boolean') {
                throw new Error('The server sent an answer this page cannot read.');
            }
            loaded = true;
            render(data);
        } catch (error) {
            content.replaceChildren(el('p', {className: 'empty-state', text: 'Saves could not be loaded.'}));
            content.setAttribute('aria-busy', 'false');
            alarm(error.message);
        }
    }

    function closeDialog(returnTo) {
        dialog?.close();
        dialog?.remove();
        dialog = null;
        if (returnTo) (returnTo.isConnected ? returnTo : details).focus();
    }

    // The delete button acts only once the typed text names this save; Cancel has the focus first.
    function confirmDelete(save, opener) {
        if (busy) return;
        closeDialog();
        const current = el('dialog', {className: 'control-payload-dialog pt-copy-dialog', 'aria-labelledby': 'sd-dialog-title', 'aria-describedby': 'sd-dialog-body'});
        dialog = current;
        const inputId = 'sd-confirm-input';
        const input = el('input', {type: 'text', id: inputId, autocomplete: 'off', spellcheck: 'false', maxlength: '200', className: 'sd-confirm-input'});
        const cancel = el('button', {type: 'button', className: 'btn-base', text: 'Cancel'});
        const confirm = el('button', {type: 'button', className: 'btn-base btn-danger', text: 'Delete Save', disabled: true});
        const title = named(save) ? save.label : 'this save';
        // A named save is confirmed by its name; an unnamed one by its short ID. The server accepts either.
        const confirmText = named(save) ? save.label : save.short_id;
        const close = el('button', {type: 'button', className: 'chim-dialog-close', 'aria-label': 'Close', text: '×'});
        current.append(
            el('div', {className: 'modal-head chim-dialog-head'}, el('h2', {id: 'sd-dialog-title', className: 'modal-title chim-keep-case', text: 'Delete this save for good?'}), close),
            el('div', {className: 'modal-body'},
                el('div', {id: 'sd-dialog-body'},
                    el('p', {}, 'Deleting ', el('strong', {text: title}), ' removes ', el('strong', {text: `${loses(save)}, ${plural(save.save_points, 'save point', 'save points')}`}),
                        ' and everything else stored for it: NPC states, timelines, sentiments, quests and Background Life.'),
                    el('p', {className: 'pt-copy-warning', text: 'A database backup is made first. Restoring it from Control Panel › Database brings back the whole database as it was, not only this save. The save you are playing now is not changed.'}),
                    el('p', {}, el('label', {for: inputId, className: 'sd-confirm-label'}, 'Type ', el('strong', {className: named(save) ? null : 'mono', text: confirmText}), ' to confirm')),
                    input),
                el('div', {className: 'log-actions pt-copy-dialog-actions chim-dialog-foot'}, cancel, confirm)));
        const dismiss = () => closeDialog(opener);
        input.addEventListener('input', () => { confirm.disabled = !accepts(save, input.value); });
        input.addEventListener('keydown', event => { if (event.key === 'Enter' && !confirm.disabled) { event.preventDefault(); confirm.click(); } });
        cancel.addEventListener('click', dismiss);
        close.addEventListener('click', dismiss);
        current.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
        current.addEventListener('click', event => { if (event.target === current) dismiss(); });
        confirm.addEventListener('click', () => {
            if (busy || !accepts(save, input.value)) return;
            const typed = input.value;
            closeDialog();
            remove(save, typed);
        });
        root.append(current);
        current.showModal();
        cancel.focus();
    }

    async function remove(save, typed) {
        busy = true;
        section.setAttribute('aria-busy', 'true');
        say('Making a database backup, then deleting the save… This can take a minute.');
        statusLine.focus();
        try {
            const result = await request({playthrough_id: save.playthrough_id, confirm: typed});
            say(typeof result.message === 'string' ? result.message : 'The save was deleted.');
        } catch (error) {
            alarm(error.message);
            errorLine.focus();
        } finally {
            busy = false;
            section.removeAttribute('aria-busy');
            await load();
        }
    }

    details.addEventListener('toggle', () => { if (details.open && !loaded) load(); });
    if (details.open) load();
})();
