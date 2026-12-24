/**
 * Deleting events: select rows or the latest N, preview what depends on them, delete, Undo, and Recently deleted.
 *
 * Runs on the Events page after roleplay-events.js shows a page (event chim:eventlog-page). Every write goes to
 * /edit/event-edits/{playthrough} with X-Chim-Request: event-edit. A delete is always previewed first: the dialog
 * names the events the server would keep (and why), the memories made from them (they stay), and the diary entries
 * written from them, which go only when ticked. Deletes are kept by the server for 30 days, so Undo works from the
 * toast and from Recently deleted, including lines deleted in game.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.roleplay-page');
    if (!root || root.dataset.activityTab !== 'events') return;
    const MARKER = 'event-edit';
    const LATEST = [5, 10, 20, 50, 100];
    // A stored timestamp in the UI's one date format, in local time: "Dec 21, 2026 5:58 PM".
    const when = iso => { const date = new Date(iso); return date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}); };
    // A larger delete must be confirmed by typing.
    const TYPED_FROM = 50;
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const KEPT = {
        in_progress: 'the game is still answering it',
        diary: 'has a diary entry (tick the diary box below to include it)',
    };

    /** Same-origin JSON call to the event edit routes; errors carry the server's message and status. */
    const call = async (scope, path, body = null) => {
        let response;
        let data = null;
        try {
            response = await fetch(`${root.dataset.apiBase}/event-edits/${scope}/${path}`, {
                method: body === null ? 'GET' : 'POST', cache: 'no-store', credentials: 'same-origin',
                // SameOriginRequest wants the JSON type on every method, reads included.
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': MARKER},
                ...(body === null ? {} : {body: JSON.stringify(body)}),
            });
            data = await response.json().catch(() => null);
        } catch {
            throw new Error('The server could not be reached. Nothing was changed.');
        }
        if (!response.ok) {
            const error = new Error(typeof data?.error === 'string' ? data.error : `The server answered HTTP ${response.status}.`);
            error.status = response.status;
            error.data = data;
            throw error;
        }
        return data;
    };

    const toastHost = () => {
        let host = document.querySelector('.event-edit-toasts');
        if (!host) {
            host = document.createElement('div');
            host.className = 'event-edit-toasts';
            host.setAttribute('role', 'status');
            host.setAttribute('aria-live', 'polite');
            document.body.append(host);
        }
        return host;
    };
    const toast = (text, action = null) => {
        const item = document.createElement('div');
        item.className = 'event-edit-toast';
        item.innerHTML = `<span>${escape(text)}</span>`;
        if (action) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = action.label;
            button.addEventListener('click', () => { item.remove(); action.run(); });
            item.append(button);
        }
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'event-edit-toast-close';
        close.setAttribute('aria-label', 'Dismiss');
        close.textContent = '×';
        close.addEventListener('click', () => item.remove());
        item.append(close);
        toastHost().append(item);
        setTimeout(() => item.remove(), 20000);
    };

    /** A modal of this script: header, body and the action row; Escape and Cancel close it and return focus. */
    const modal = (title, opener, closeLabel = 'Cancel') => {
        document.querySelector('.event-edit-dialog')?.remove();
        const dialog = document.createElement('dialog');
        dialog.className = 'event-dialog event-edit-dialog';
        dialog.setAttribute('aria-labelledby', 'event-edit-title');
        dialog.innerHTML = `<header class="chim-dialog-head"><h2 id="event-edit-title">${escape(title)}</h2><button type="button" class="chim-dialog-close" data-close aria-label="Close">&times;</button></header><div class="event-edit-body"><p role="status">Loading…</p></div><footer class="event-actions chim-dialog-foot"><button type="button" data-cancel>${escape(closeLabel)}</button></footer>`;
        const close = () => { dialog.close(); dialog.remove(); (opener?.isConnected ? opener : root).focus(); };
        dialog.querySelector('[data-cancel]').addEventListener('click', close);
        dialog.querySelector('[data-close]').addEventListener('click', close);
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        root.append(dialog);
        dialog.showModal();
        return {dialog, body: dialog.querySelector('.event-edit-body'), footer: dialog.querySelector('footer'), close};
    };

    const undo = async (scope, branchId, after) => {
        try {
            const result = await call(scope, `undo/${branchId}`, {});
            const restored = Object.values(result.restored ?? {}).reduce((sum, n) => sum + n, 0);
            toast(`Undone: ${restored} row${restored === 1 ? '' : 's'} put back. Reloading the page…`);
            setTimeout(() => location.reload(), 900);
            after?.();
        } catch (error) {
            const reasons = {
                rewound: 'A later load went back before these events, so they cannot come back into this timeline.',
                conflict: 'Something with the same id exists again, or a row it needs is gone. Nothing was changed.',
                restored: 'This delete was already undone.',
                not_found: 'This delete is no longer kept.',
            };
            toast(reasons[error.message] ?? error.message);
        }
    };

    // The server's preview never blocks for diaries (it previews with them); without the diary box an event a diary
    // was written from is kept, exactly as the delete will decide.
    const keptReason = (item, withDiaries) => item.blocked || (item.diaries > 0 && !withDiaries ? 'diary' : null);
    const eventList = (items, withDiaries) => items.length ? `<ul class="event-edit-list">${items.map(item => {
            const reason = keptReason(item, withDiaries);
            return `<li${reason ? ' class="event-edit-kept"' : ''}><span class="activity-tag">${escape(item.event_type)}</span> #${escape(item.id)} ${escape(item.text || '(no text)')}
            ${reason ? `<br><small>Kept: ${escape(KEPT[reason] ?? reason)}</small>` : ''}</li>`;
        }).join('')}</ul>` : '<p>None of these events exist in this playthrough any more.</p>';

    /** Previews a delete, then deletes the confirmed events. */
    const confirmDelete = async (scope, request, opener, onDeleted) => {
        const view = modal('Delete Events', opener);
        let preview;
        try {
            preview = await call(scope, 'preview', request);
        } catch (error) {
            view.body.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p>`;
            return;
        }
        const ids = preview.events.map(item => item.id);
        const diaryCount = preview.diaries.length;
        const typed = ids.length >= TYPED_FROM;
        view.body.innerHTML = `
            <p><span data-intro></span> A delete can be undone for 30 days from Recently Deleted.</p>
            <div data-events>${eventList(preview.events, false)}</div>
            ${preview.memories.length ? `<details><summary>${preview.memories.length} memor${preview.memories.length === 1 ? 'y was' : 'ies were'} made from these events. They stay.</summary>
                <ul class="event-edit-list">${preview.memories.map(m => `<li>${m.private ? '<span class="activity-tag">private</span> ' : ''}#${escape(m.id)} ${escape(m.text)}</li>`).join('')}</ul>
                <p class="muted">To make the NPCs forget them, use Forget on the Memories page.</p></details>` : ''}
            ${diaryCount ? `<div class="event-edit-diaries"><label class="event-edit-check"><input type="checkbox" data-diaries> Also delete ${diaryCount} diary entr${diaryCount === 1 ? 'y' : 'ies'} written from these events:</label>
                <ul class="event-edit-list">${preview.diaries.map(d => `<li><span class="activity-tag">${escape(d.kind === 'npc' ? 'NPC diary' : 'Player diary')}</span> #${escape(d.id)} ${escape(d.text)}</li>`).join('')}</ul></div>` : ''}
            ${preview.private_thoughts || preview.observations ? `<p class="muted">${preview.private_thoughts} private thought(s) and ${preview.observations} observation(s) of these events go with them and come back on Undo.</p>` : ''}
            ${typed ? `<label class="event-edit-check">Type <strong>delete</strong> to confirm <input type="text" data-typed autocomplete="off" spellcheck="false"></label>` : ''}
            <p role="status" data-result></p>`;
        if (!ids.length) return;
        const go = document.createElement('button');
        go.type = 'button';
        go.className = 'btn-danger';
        const diaries = view.body.querySelector('[data-diaries]');
        const typedInput = view.body.querySelector('[data-typed]');
        const deletable = () => preview.events.filter(item => !keptReason(item, Boolean(diaries?.checked))).length;
        const refresh = () => {
            view.body.querySelector('[data-events]').innerHTML = eventList(preview.events, Boolean(diaries?.checked));
            const n = deletable();
            go.textContent = `Delete ${n} Event${n === 1 ? '' : 's'}`;
            // The selection and the button count differ when events are kept, so the intro says both.
            const kept = ids.length - n;
            const selected = `${ids.length} event${ids.length === 1 ? '' : 's'} selected in this playthrough.`;
            view.body.querySelector('[data-intro]').textContent = kept ? `${selected} ${n} will be deleted; ${kept} kept, as marked below.` : selected;
            go.disabled = n === 0 || (typed && typedInput.value.trim().toLowerCase() !== 'delete');
        };
        diaries?.addEventListener('change', refresh);
        typedInput?.addEventListener('input', refresh);
        refresh();
        view.footer.append(go);
        go.addEventListener('click', async () => {
            go.disabled = true;
            const status = view.body.querySelector('[data-result]');
            status.textContent = 'Deleting…';
            try {
                const result = await call(scope, 'delete', {event_ids: ids, include_diaries: Boolean(diaries?.checked)});
                view.close();
                onDeleted(result);
                const kept = result.kept.length ? ` ${result.kept.length} kept.` : '';
                toast(`Deleted ${result.deleted.length} event${result.deleted.length === 1 ? '' : 's'}.${kept}`,
                    result.branch ? {label: 'Undo', run: () => undo(scope, result.branch.branch_id)} : null);
            } catch (error) {
                status.className = 'error';
                status.textContent = error.message + ' Nothing was changed.';
                go.disabled = false;
            }
        });
    };

    const CHANNEL = {web: 'Events', game: 'In game', mcp: 'MCP'};
    const showRecent = async (scope, opener) => {
        const view = modal('Recently Deleted', opener, 'Close');
        try {
            const {items} = await call(scope, 'recent');
            if (!items.length) {
                view.body.innerHTML = '<p>Nothing was deleted in this playthrough in the last 30 days.</p>';
                return;
            }
            const extra = item => Object.entries(item.tables).filter(([table]) => table !== 'core_context_event')
                .map(([table, n]) => `${n} ${escape(table.replace(/^core_/, '').replace(/_/g, ' '))}`).join(', ');
            view.body.innerHTML = `<ul class="event-edit-recent">${items.map(item => `<li>
                    <div><strong>${item.events} event${item.events === 1 ? '' : 's'}</strong>${extra(item) ? ` <small>+ ${extra(item)}</small>` : ''}
                    <br><small>${escape(when(item.created_at))} · ${escape(CHANNEL[item.channel] ?? item.channel ?? '')}${item.undoable ? '' : ' · undone'}</small></div>
                    ${item.undoable ? `<button type="button" data-undo="${escape(item.branch_id)}">Undo</button>` : ''}</li>`).join('')}</ul>
                <p class="muted">Deletes are kept for 30 days, at most 200 per playthrough.</p>`;
            view.body.querySelectorAll('[data-undo]').forEach(button => button.addEventListener('click', () => {
                button.disabled = true;
                undo(scope, button.dataset.undo, () => view.close());
            }));
        } catch (error) {
            view.body.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p>`;
        }
    };

    document.addEventListener('chim:eventlog-page', ({detail}) => {
        const {scope, content, list} = detail;
        const pager = content.querySelector('.activity-pager');
        if (!pager || !scope) return;
        const bar = document.createElement('div');
        bar.className = 'event-actions event-edit-bar';
        bar.innerHTML = `<button type="button" data-delete-selected disabled>Delete Selected</button>
            <label class="event-edit-latest">Newest <select data-latest aria-label="How many of the newest events">${LATEST.map(n => `<option value="${n}">${n}</option>`).join('')}</select></label>
            <button type="button" data-delete-latest>Delete Newest…</button>
            <button type="button" data-recent>Recently Deleted</button>`;
        pager.prepend(bar);
        const selected = () => [...list.querySelectorAll('[data-select]:checked')].map(box => box.dataset.select);
        const deleteSelected = bar.querySelector('[data-delete-selected]');
        const sync = () => {
            const n = selected().length;
            deleteSelected.disabled = n === 0;
            deleteSelected.textContent = n ? `Delete Selected (${n})` : 'Delete Selected';
            const all = list.querySelector('[data-select-all]');
            const boxes = list.querySelectorAll('[data-select]');
            if (all) { all.checked = n > 0 && n === boxes.length; all.indeterminate = n > 0 && n < boxes.length; }
        };
        list.addEventListener('change', event => {
            if (event.target.matches('[data-select-all]')) list.querySelectorAll('[data-select]').forEach(box => { box.checked = event.target.checked; });
            sync();
        });
        const removeRows = result => {
            for (const id of result.deleted) list.querySelector(`tr[data-row="${CSS.escape(id)}"]`)?.remove();
            const summary = content.querySelector('.activity-summary');
            const shown = summary?.textContent.match(/^(\d+) events/);
            if (shown) summary.textContent = summary.textContent.replace(/^\d+ events/, `${Math.max(0, Number(shown[1]) - result.deleted.length)} events`);
            sync();
        };
        list.querySelectorAll('.event-record [data-event]').forEach(view => {
            const id = view.dataset.event;
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn-linklike';
            button.textContent = 'Delete';
            button.setAttribute('aria-label', 'Delete event #' + id);
            button.addEventListener('click', () => confirmDelete(scope, {event_ids: [id]}, button, removeRows));
            view.after(button);
        });
        deleteSelected.addEventListener('click', () => confirmDelete(scope, {event_ids: selected()}, deleteSelected, removeRows));
        bar.querySelector('[data-delete-latest]').addEventListener('click', event => confirmDelete(scope, {latest: Number(bar.querySelector('[data-latest]').value)}, event.currentTarget, removeRows));
        bar.querySelector('[data-recent]').addEventListener('click', event => showRecent(scope, event.currentTarget));
    });
})();
