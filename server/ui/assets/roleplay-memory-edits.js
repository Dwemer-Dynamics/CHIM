/**
 * Memories page edits: edit, forget and restore memories, clear what one NPC remembers, forget all, History with Undo,
 * and edit or regenerate the latest middle-term digest.
 *
 * roleplay-memories.js only reads; it announces each rendered list, memory and digest list with chim:memory-list,
 * chim:memory-detail and chim:memory-digests, and this script adds the controls. Memory writes go to
 * /edit/memory-edits/{playthrough} (X-Chim-Request: memory-edit); digest writes use the existing guarded
 * /edit/playthrough/{playthrough}/memory-digests/{character} routes (X-Chim-Request: npc-middle-term-edit).
 * Forgetting keeps the memory's row, so no worker writes it again; private memories are an NPC's own and are
 * edited in full like shared ones.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.roleplay-page');
    if (!root) return;
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    // A stored timestamp in the UI's one date format, in local time: "Dec 21, 2026 5:58 PM".
    const when = iso => { const date = new Date(iso); return date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}); };
    // Memory::EMOTIONS and Memory::TYPES; the server refuses anything else.
    const EMOTIONS = ['', 'happy', 'sad', 'angry', 'fearful', 'surprised', 'disgusted', 'calm', 'amused', 'proud', 'grateful', 'hopeful', 'worried', 'ashamed', 'affectionate', 'curious'];
    const TYPES = ['experience', 'relationship', 'conflict', 'loss', 'achievement', 'discovery', 'promise', 'routine'];
    const ACTIONS = {
        'memory.edit': 'Edited', 'memory.forget': 'Forgot', 'memory.restore': 'Restored', 'memory.clear_npc': 'Cleared an NPC',
        'memory.forget_all': 'Forgot all', 'memory.undo': 'Undid a change',
    };
    let current = null;

    const call = async (path, method, body = null, marker = 'memory-edit') => {
        let response;
        let data = null;
        try {
            response = await fetch(root.dataset.apiBase + path, {
                method, cache: 'no-store', credentials: 'same-origin',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': marker},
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
    const edits = (scope, path, method, body) => call(`/memory-edits/${scope}/${path}`, method, body);
    const MESSAGES = {
        conflict: 'Someone changed this memory meanwhile. It was reloaded; make the change again.',
        confirm_mismatch: 'The confirmation did not match. Nothing was changed.',
        undone: 'That change was already undone.',
        not_found: 'That memory or change no longer exists in this playthrough.',
    };
    const message = error => MESSAGES[error.message] ?? error.message;

    const toast = (text, action = null) => {
        let host = document.querySelector('.event-edit-toasts');
        if (!host) {
            host = document.createElement('div');
            host.className = 'event-edit-toasts';
            host.setAttribute('role', 'status');
            host.setAttribute('aria-live', 'polite');
            document.body.append(host);
        }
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
        host.append(item);
        setTimeout(() => item.remove(), 20000);
    };

    const modal = (title, opener, closeLabel = 'Cancel') => {
        document.querySelector('.memory-edit-dialog')?.remove();
        const dialog = document.createElement('dialog');
        dialog.className = 'event-dialog event-edit-dialog memory-edit-dialog';
        dialog.setAttribute('aria-labelledby', 'memory-edit-title');
        dialog.innerHTML = `<header class="chim-dialog-head"><h2 id="memory-edit-title">${escape(title)}</h2><button type="button" class="chim-dialog-close" data-close aria-label="Close">&times;</button></header><div class="event-edit-body"></div><p role="status" data-result></p><footer class="event-actions chim-dialog-foot"><button type="button" data-cancel>${escape(closeLabel)}</button></footer>`;
        const close = () => { dialog.close(); dialog.remove(); (opener?.isConnected ? opener : root).focus(); };
        dialog.querySelector('[data-cancel]').addEventListener('click', close);
        dialog.querySelector('[data-close]').addEventListener('click', close);
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        root.append(dialog);
        dialog.showModal();
        return {dialog, body: dialog.querySelector('.event-edit-body'), footer: dialog.querySelector('footer'), result: dialog.querySelector('[data-result]'), close};
    };
    const dangerButton = (label) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn-danger';
        button.textContent = label;
        return button;
    };

    const undo = async (scope, auditId) => {
        try {
            const result = await edits(scope, `undo/${auditId}`, 'POST', {});
            toast(`Undone: ${result.changed} memor${result.changed === 1 ? 'y' : 'ies'} put back.`);
            current?.reload();
        } catch (error) {
            toast(message(error));
        }
    };
    const done = (scope, text, auditId) => {
        toast(text, auditId ? {label: 'Undo', run: () => undo(scope, auditId)} : null);
        current?.reload();
    };

    /** The inspector: Edit, Forget or Restore for the memory shown. */
    document.addEventListener('chim:memory-detail', ({detail}) => {
        const {scope, item, body, reopen} = detail;
        const bar = document.createElement('div');
        bar.className = 'event-actions memory-edit-actions';
        const forgotten = item.status === 'forgotten';
        bar.innerHTML = `${forgotten ? '<p class="memory-forgotten-note"><span class="memory-forgotten">Forgotten</span> No NPC recalls this memory. Restore makes it remembered again.</p>' : ''}
            <button type="button" data-edit>Edit</button>
            <button type="button" data-status>${forgotten ? 'Restore' : 'Forget'}</button>`;
        body.prepend(bar);
        bar.querySelector('[data-status]').addEventListener('click', async event => {
            event.currentTarget.disabled = true;
            try {
                const result = await edits(scope, forgotten ? 'restore' : 'forget', 'POST', {memory_ids: [item.memory_id]});
                done(scope, forgotten ? 'Memory restored.' : 'Memory forgotten. No NPC will recall it.', result.audit_id);
            } catch (error) {
                event.currentTarget.disabled = false;
                toast(message(error));
            }
        });
        bar.querySelector('[data-edit]').addEventListener('click', event => {
            const view = modal('Edit memory', event.currentTarget);
            view.body.innerHTML = `<p class="muted">${item.owner_character_id === null ? 'Shared memory' : 'Private memory: only its owner remembers it, and it is shown in full.'} Changed text is embedded again for recall.</p>
                <label class="memory-edit-field">Text<textarea data-field="text" rows="6" maxlength="8000">${escape(item.text)}</textarea></label>
                <label class="memory-edit-field">Tags<input data-field="tags" maxlength="1000" value="${escape(item.tags)}"></label>
                <div class="memory-edit-row">
                <label>Emotion<select data-field="emotion">${EMOTIONS.map(e => `<option value="${e}"${e === item.emotion ? ' selected' : ''}>${e || 'none'}</option>`).join('')}</select></label>
                <label>Type<select data-field="memory_type">${TYPES.map(t => `<option${t === item.memory_type ? ' selected' : ''}>${t}</option>`).join('')}</select></label>
                <label>Importance<input data-field="importance" type="number" min="0" max="1" step="0.05" value="${escape(Number(item.importance).toFixed(2))}"></label></div>`;
            const save = document.createElement('button');
            save.type = 'button';
            save.className = 'btn-save';
            save.textContent = 'Save';
            view.footer.append(save);
            save.addEventListener('click', async () => {
                const field = name => view.body.querySelector(`[data-field="${name}"]`).value;
                const changes = {};
                if (field('text') !== item.text) changes.text = field('text');
                if (field('tags') !== item.tags) changes.tags = field('tags');
                if (field('emotion') !== item.emotion) changes.emotion = field('emotion');
                if (field('memory_type') !== item.memory_type) changes.memory_type = field('memory_type');
                const importance = Number(field('importance'));
                if (Math.abs(importance - Number(item.importance)) > 0.0005) changes.importance = importance;
                if (!Object.keys(changes).length) { view.close(); return; }
                save.disabled = true;
                view.result.textContent = 'Saving…';
                try {
                    const result = await edits(scope, `memories/${item.memory_id}`, 'PATCH', {expected_revision: item.revision ?? 0, ...changes});
                    view.close();
                    toast('Memory saved.', {label: 'Undo', run: () => undo(scope, result.audit_id)});
                    current?.reload();
                    reopen();
                } catch (error) {
                    view.result.className = 'error';
                    view.result.textContent = message(error);
                    save.disabled = false;
                    if (error.message === 'conflict') reopen();
                }
            });
        });
    });

    /** The list: a toolbar with Forget/Restore selected, Clear NPC (with an NPC chosen), Forget all and History. */
    document.addEventListener('chim:memory-list', ({detail}) => {
        current = detail;
        const {scope, knownBy, npcName, timeline} = detail;
        const bar = document.createElement('div');
        bar.className = 'event-actions memory-edit-bar';
        bar.innerHTML = `<button type="button" data-forget-selected disabled>Forget selected</button>
            <button type="button" data-restore-selected disabled>Restore selected</button>
            ${knownBy ? `<button type="button" data-clear-npc>Make ${escape(npcName || 'this NPC')} forget everything…</button>` : ''}
            <button type="button" data-forget-all>Forget All…</button>
            <button type="button" data-history>History</button>
            <button type="button" data-sync>Sync Now…</button>`;
        const manage = document.createElement('details');
        manage.className = 'memory-manage';
        manage.innerHTML = '<summary>Manage memories</summary>';
        manage.append(bar);
        timeline.querySelector('.memory-summary').after(manage);
        const selected = () => [...timeline.querySelectorAll('[data-select]:checked')].map(box => box.dataset.select);
        const sync = () => {
            const n = selected().length;
            if (n) manage.open = true;
            for (const [key, label] of [['forget', 'Forget'], ['restore', 'Restore']]) {
                const button = bar.querySelector(`[data-${key}-selected]`);
                button.disabled = n === 0;
                button.textContent = n ? `${label} selected (${n})` : `${label} selected`;
            }
        };
        timeline.addEventListener('change', event => { if (event.target.matches('[data-select]')) sync(); });
        for (const key of ['forget', 'restore']) {
            bar.querySelector(`[data-${key}-selected]`).addEventListener('click', async event => {
                event.currentTarget.disabled = true;
                try {
                    const result = await edits(scope, key, 'POST', {memory_ids: selected()});
                    const n = result.changed.length;
                    done(scope, `${key === 'forget' ? 'Forgot' : 'Restored'} ${n} memor${n === 1 ? 'y' : 'ies'}.`, result.audit_id);
                } catch (error) {
                    toast(message(error));
                    sync();
                }
            });
        }
        bar.querySelector('[data-clear-npc]')?.addEventListener('click', async event => {
            const view = modal('Make an NPC forget everything', event.currentTarget);
            view.body.innerHTML = '<p role="status">Counting…</p>';
            try {
                const preview = await edits(scope, 'clear-npc/preview', 'POST', {character_id: Number(knownBy)});
                view.body.innerHTML = `<p>${escape(preview.name)} forgets ${preview.private} private memor${preview.private === 1 ? 'y' : 'ies'} and is taken off ${preview.shared} shared one${preview.shared === 1 ? '' : 's'} (others who were there keep them). Diaries, events and recollections are not changed. History can undo this.</p>
                    <label class="event-edit-check">Type <strong>${escape(preview.name)}</strong> to confirm <input type="text" data-typed autocomplete="off" spellcheck="false"></label>`;
                const go = dangerButton('Forget everything');
                go.disabled = true;
                view.footer.append(go);
                const typed = view.body.querySelector('[data-typed]');
                typed.addEventListener('input', () => { go.disabled = typed.value.trim().toLowerCase() !== preview.name.trim().toLowerCase(); });
                go.addEventListener('click', async () => {
                    go.disabled = true;
                    try {
                        const result = await edits(scope, 'clear-npc', 'POST', {character_id: Number(knownBy), confirm_name: typed.value});
                        view.close();
                        done(scope, `${preview.name} forgot ${result.forgotten} and was taken off ${result.unlisted} shared memories.`, result.audit_id);
                    } catch (error) {
                        view.result.className = 'error';
                        view.result.textContent = message(error);
                        go.disabled = false;
                    }
                });
            } catch (error) {
                view.body.innerHTML = `<p class="error" role="alert">${escape(message(error))}</p>`;
            }
        });
        bar.querySelector('[data-forget-all]').addEventListener('click', async event => {
            const view = modal('Forget All Memories', event.currentTarget);
            try {
                const preview = await edits(scope, 'forget-all/preview', 'POST', {});
                view.body.innerHTML = `<p>Every NPC forgets all ${preview.active} memor${preview.active === 1 ? 'y' : 'ies'} of this playthrough. You can undo this from History until a memory changes.</p>
                    <label class="event-edit-check">Type <strong>forget all</strong> to confirm <input type="text" data-typed autocomplete="off" spellcheck="false"></label>`;
                const go = dangerButton(`Forget ${preview.active} Memor${preview.active === 1 ? 'y' : 'ies'}`);
                go.disabled = true;
                view.footer.append(go);
                const typed = view.body.querySelector('[data-typed]');
                typed.addEventListener('input', () => { go.disabled = preview.active === 0 || typed.value.trim().toLowerCase() !== 'forget all'; });
                go.addEventListener('click', async () => {
                    go.disabled = true;
                    try {
                        const result = await edits(scope, 'forget-all', 'POST', {confirm: typed.value});
                        view.close();
                        done(scope, `Forgot ${result.changed} memories.`, result.audit_id);
                    } catch (error) {
                        view.result.className = 'error';
                        view.result.textContent = message(error);
                        go.disabled = false;
                    }
                });
            } catch (error) {
                view.body.innerHTML = `<p class="error" role="alert">${escape(message(error))}</p>`;
            }
        });
        bar.querySelector('[data-sync]').addEventListener('click', async event => {
            const view = modal('Sync Memories Now', event.currentTarget);
            view.body.innerHTML = '<p role="status">Reading what is waiting…</p>';
            try {
                const status = await edits(scope, 'sync', 'GET');
                const supervisor = {running: '', stopped: 'Background processing has stopped. Restart CHIM in DwemerDistro to start it, then sync.',
                    not_running: 'Background processing is not running. Restart CHIM in DwemerDistro to start it, then sync.'}[status.supervisor] ?? '';
                if (!status.active) {
                    view.body.innerHTML = '<p>Memories are written for the playthrough the game has loaded. Load this playthrough in game to sync it.</p>';
                    return;
                }
                view.body.innerHTML = `<p>Processes new events, diaries and memories now instead of waiting for the next run.</p>
                    <ul class="event-edit-list">${status.workers.map(w => `<li>${escape(w.label)}: ${w.pending === null ? 'unknown' : escape(w.pending)} waiting</li>`).join('')}</ul>
                    ${supervisor ? `<p class="error">${escape(supervisor)}</p>` : ''}`;
                const go = document.createElement('button');
                go.type = 'button';
                go.className = 'btn-secondary';
                go.textContent = 'Sync Now';
                // Nothing would run the queued work, so the button stays off until processing is running.
                go.disabled = Boolean(supervisor);
                view.footer.append(go);
                go.addEventListener('click', async () => {
                    go.disabled = true;
                    try {
                        await edits(scope, 'sync', 'POST', {});
                        view.close();
                        toast('Sync started. Refresh in a minute to see new memories.');
                    } catch (error) {
                        view.result.className = 'error';
                        view.result.textContent = error.message === 'not_active' ? 'This playthrough is no longer the loaded one.' : message(error);
                        go.disabled = false;
                    }
                });
            } catch (error) {
                view.body.innerHTML = `<p class="error" role="alert">${escape(message(error))}</p>`;
            }
        });
        bar.querySelector('[data-history]').addEventListener('click', async event => {
            const view = modal('Memory History', event.currentTarget, 'Close');
            try {
                const {items} = await edits(scope, 'history?limit=50', 'GET');
                const undone = new Set(items.filter(item => item.action === 'memory.undo').map(item => String(item.after?.undoes ?? '')));
                view.body.innerHTML = items.length ? `<ul class="event-edit-recent">${items.map(item => {
                    const n = item.entity_ids.length;
                    const canUndo = item.action !== 'memory.undo' && !undone.has(item.id);
                    return `<li><div><strong>${escape(ACTIONS[item.action] ?? item.action)}</strong> ${n} memor${n === 1 ? 'y' : 'ies'}
                        <br><small>${escape(when(item.created_at))} · ${escape(item.channel === 'web' ? 'Memories page' : item.channel)}${undone.has(item.id) ? ' · undone' : ''}</small></div>
                        ${canUndo ? `<button type="button" data-undo="${escape(item.id)}">Undo</button>` : ''}</li>`;
                }).join('')}</ul>` : '<p>No memory was edited or forgotten in this playthrough yet.</p>';
                view.body.querySelectorAll('[data-undo]').forEach(button => button.addEventListener('click', () => {
                    button.disabled = true;
                    view.close();
                    undo(scope, button.dataset.undo);
                }));
            } catch (error) {
                view.body.innerHTML = `<p class="error" role="alert">${escape(message(error))}</p>`;
            }
        });
    });

    /** The digests: edit the latest text, remove it so the middle-term worker writes it again (Regenerate), or remove them all (Rebuild). */
    document.addEventListener('chim:memory-digests', ({detail}) => {
        const {scope, characterId, digests, panel, reload} = detail;
        const latest = digests[0];
        const path = `/playthrough/${encodeURIComponent(scope)}/memory-digests/${encodeURIComponent(characterId)}`;
        const marker = 'npc-middle-term-edit';
        const bar = document.createElement('div');
        bar.className = 'event-actions memory-edit-actions';
        bar.innerHTML = latest
            ? '<button type="button" data-digest-edit>Edit latest</button><button type="button" data-digest-regenerate>Regenerate latest…</button><button type="button" data-digest-rebuild>Rebuild all…</button>'
            : '<button type="button" data-digest-create>Write initial recollections</button>';
        panel.querySelector('h2')?.after(bar);
        const editor = (title, text, opener, send) => {
            const view = modal(title, opener);
            view.body.innerHTML = `<label class="memory-edit-field">Recollections<textarea data-text rows="10">${escape(text)}</textarea></label>`;
            const save = document.createElement('button');
            save.type = 'button';
            save.className = 'btn-save';
            save.textContent = 'Save';
            view.footer.append(save);
            save.addEventListener('click', async () => {
                save.disabled = true;
                try {
                    await send(view.body.querySelector('[data-text]').value);
                    view.close();
                    toast('Recollections saved.');
                    reload();
                } catch (error) {
                    view.result.className = 'error';
                    view.result.textContent = error.status === 409 ? 'The latest version changed meanwhile. Close and open it again.' : error.message;
                    save.disabled = false;
                }
            });
        };
        bar.querySelector('[data-digest-edit]')?.addEventListener('click', event => editor('Edit latest recollections', latest.text, event.currentTarget,
            text => call(path, 'PATCH', {expected_gamets: String(latest.gamets), expected_text: latest.text, text}, marker)));
        bar.querySelector('[data-digest-create]')?.addEventListener('click', event => editor('Write initial recollections', '', event.currentTarget,
            text => call(path, 'POST', {text}, marker)));
        bar.querySelector('[data-digest-rebuild]')?.addEventListener('click', event => {
            const view = modal('Rebuild all recollections', event.currentTarget);
            view.body.innerHTML = `<p>All ${digests.length} stored version${digests.length === 1 ? '' : 's'} of this NPC’s recollections will be removed, and the Recollections worker writes a new one on its next run, as for an NPC that never had one. It reads at most 100 memories per version and leaves forgotten memories out. This uses the Recollections connector.</p>
                <p class="muted">The removed texts are kept in the edit audit, not in the NPC.</p>`;
            const go = dangerButton('Remove all and rebuild');
            view.footer.append(go);
            go.addEventListener('click', async () => {
                go.disabled = true;
                try {
                    const result = await edits(scope, `digests/${encodeURIComponent(characterId)}/rebuild`, 'POST', {expected_gamets: String(latest.gamets)});
                    view.close();
                    toast(`Removed ${result.removed} version${result.removed === 1 ? '' : 's'}; the worker writes a new one on its next run.`);
                    reload();
                } catch (error) {
                    view.result.className = 'error';
                    view.result.textContent = error.status === 409 ? (error.message === 'not_active' ? 'Recollections can only be rebuilt for the loaded playthrough.' : 'The recollections changed meanwhile. Nothing was removed.') : message(error);
                    go.disabled = false;
                }
            });
        });
        bar.querySelector('[data-digest-regenerate]')?.addEventListener('click', event => {
            const view = modal('Regenerate latest recollections', event.currentTarget);
            view.body.innerHTML = `<p>The latest version of this NPC’s recollections is removed. The Recollections worker then writes it again on its next run from the memories after the previous version, leaving out forgotten memories. This uses the Recollections connector.</p>
                <p class="muted">The removed text is not kept; copy it first if you may want it back.</p>`;
            const go = dangerButton('Remove and regenerate');
            view.footer.append(go);
            go.addEventListener('click', async () => {
                go.disabled = true;
                try {
                    await call(path, 'DELETE', {expected_gamets: String(latest.gamets), expected_text: latest.text}, marker);
                    // Wake the memory workers so the new digest does not wait for the next turn; failure only delays it.
                    edits(scope, 'sync', 'POST', {}).catch(() => {});
                    view.close();
                    toast('Latest version removed; the worker writes a new one on its next run.');
                    reload();
                } catch (error) {
                    view.result.className = 'error';
                    view.result.textContent = error.status === 409 ? 'The latest version changed meanwhile. Nothing was removed.' : error.message;
                    go.disabled = false;
                }
            });
        });
    });
})();
