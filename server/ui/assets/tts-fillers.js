// Edit one library row at a time. Only the server decides which rows are built in.
(() => {
    'use strict';
    const root = document.getElementById('tts-fillers');
    if (!root) return;
    const field = name => document.getElementById('filler-' + name);
    const input = field('text');
    const status = field('status');
    let editing = null;
    let busy = false;

    // Keep the revision shown when editing began, even after another row is toggled.
    function edit(row) {
        editing = row;
        field('label').textContent = row ? 'Edit Custom Line' : 'New Line';
        field('save').textContent = row ? 'Save Changes' : 'Add Line';
        field('cancel').hidden = !row;
        input.value = row?.line ?? '';
        input.focus();
    }

    function show(lines) {
        const active = lines.filter(row => row.enabled).length;
        status.textContent = active ? active + ' of ' + lines.length + ' lines enabled.' : 'All lines disabled. NPCs will wait silently.';
        field('custom').replaceChildren();
        field('shipped').replaceChildren();
        for (const row of lines) {
            const item = document.createElement('div');
            item.className = 'filler-row';
            const label = document.createElement('label');
            const toggle = document.createElement('input');
            toggle.type = 'checkbox';
            toggle.checked = row.enabled;
            toggle.id = 'filler-toggle-' + row.id;
            toggle.addEventListener('change', () => {
                request('toggle', row, toggle.checked);
            });
            const text = document.createElement('span');
            text.className = 'filler-line-text';
            text.textContent = row.line;
            label.append(toggle, text);
            item.append(label);
            if (!row.shipped) {
                for (const action of ['Edit', 'Delete']) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn-linklike';
                    button.textContent = action;
                    button.setAttribute('aria-label', action + ' ' + row.line);
                    button.addEventListener('click', () => {
                        if (action === 'Edit') {
                            if (editing?.id === row.id) input.focus();
                            else if (!input.value || confirm('Discard the unsaved line?')) edit(row);
                        } else if (confirm('Delete this custom line?\n' + row.line)) {
                            request('delete', row);
                        }
                    });
                    item.append(button);
                }
            }
            field(row.shipped ? 'shipped' : 'custom').append(item);
        }
    }

    // Serialize writes and leave the current draft intact when a save fails.
    async function request(action, row = null, value = null) {
        if (busy) return;
        busy = true;
        root.querySelectorAll('button,input').forEach(control => { control.disabled = true; });
        status.textContent = action ? 'Saving…' : 'Loading lines…';
        status.classList.remove('tts-error');
        let focus;
        try {
            const response = await fetch(root.dataset.url, {
                method: action ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin',
                headers: action ? {'Content-Type': 'application/json', 'X-Chim-Request': 'tts-studio'} : {},
                body: action ? JSON.stringify({action, id: row?.id ?? null, revision: row?.revision ?? null, value}) : undefined,
            });
            const result = await response.json();
            if (!response.ok || !Array.isArray(result.lines)) throw new Error(result.error || 'Reload the library and try again.');
            show(result.lines);
            if (action === 'add' || action === 'edit' || (action === 'delete' && row.id === editing?.id)) {
                edit(null);
                focus = input;
            } else if (action === 'toggle') {
                if (editing?.id === row.id && editing.revision === row.revision) {
                    editing = {...editing, revision: row.revision + 1};
                }
                focus = field('toggle-' + row.id);
            }
        } catch (error) {
            if (action === 'toggle') {
                field('toggle-' + row.id).checked = row.enabled;
            }
            status.textContent = error.message || 'Could not load the library. Reload the page.';
            status.classList.add('tts-error');
            status.scrollIntoView({block: 'nearest'});
        } finally {
            busy = false;
            root.querySelectorAll('button,input').forEach(control => { control.disabled = false; });
            focus?.focus();
        }
    }

    field('form').addEventListener('submit', event => {
        event.preventDefault();
        request(editing ? 'edit' : 'add', editing, input.value.trim());
    });
    field('cancel').addEventListener('click', () => edit(null));
    input.addEventListener('keydown', event => {
        if (event.key === 'Escape' && editing) edit(null);
    });
    request();
})();
