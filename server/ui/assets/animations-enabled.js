/**
 * Animations (Configuration > World & Behavior): the per-row Enabled switch of the gesture catalog.
 *
 *   PATCH data-api-base + /gesture-variants/enabled   {key, enabled} -> {key, enabled, chosen}
 *
 * The choice is stored apart from the stock row: "chosen" says it now differs from the stock default, so the row
 * lists as Manual; switching back to the default makes it Stock again.
 *
 * Only an explicit press writes. Turning a variant off is always allowed; turning it on needs data-can-enable="1"
 * (set by the template from v.can_enable). An unavailable switch keeps focus (aria-disabled, not disabled) so its
 * reason stays reachable, and a press only repeats that reason. The switch changes only after the server answers,
 * and shows the state the server returned. A write whose outcome is unknown locks every switch until a reload.
 */
(() => {
    'use strict';
    const root = document.querySelector('.animations-page');
    const switches = root ? [...root.querySelectorAll('[data-anim-toggle]')] : [];
    const status = root?.querySelector('[data-anim-toggle-status]');
    if (!root || !status || switches.length === 0) return;

    const busyKeys = new Set();
    let uncertain = false, disposed = false;
    window.addEventListener('beforeunload', (event) => { if (busyKeys.size > 0) event.preventDefault(); });
    window.addEventListener('pagehide', (event) => { if (!event.persisted) disposed = true; });

    const say = (message, kind = 'info') => { status.dataset.kind = kind; status.textContent = message; };
    const nameOf = (button) => button.dataset.key;

    function renderSource(row, chosen, enabled) {
        const cell = row.querySelector('[data-anim-source-cell]');
        row.dataset.source = chosen ? 'manual' : 'stock';
        if (!cell) return;
        const badge = document.createElement('span');
        badge.className = 'library-source library-source--' + (chosen ? 'manual' : 'stock');
        badge.title = chosen ? 'Your own Enabled choice' : 'Shipped with this install';
        badge.textContent = chosen ? 'Manual' : 'Stock';
        const parts = [badge];
        if (chosen) {
            const note = document.createElement('span');
            note.className = 'library-source-note';
            note.textContent = 'stock is ' + (enabled ? 'off' : 'on');
            parts.push(note);
        }
        cell.replaceChildren(...parts);
    }

    function render(button, enabled, chosen = null) {
        const row = button.closest('[data-anim-variant]');
        const canEnable = button.dataset.canEnable === '1';
        button.setAttribute('aria-checked', enabled ? 'true' : 'false');
        button.querySelector('[data-anim-toggle-text]').textContent = enabled ? 'Enabled' : 'Disabled';
        const unavailable = uncertain || (!enabled && !canEnable);
        if (unavailable) button.setAttribute('aria-disabled', 'true'); else button.removeAttribute('aria-disabled');
        if (row) {
            const playable = enabled && row.dataset.eligibleWhenOn === '1';
            row.dataset.playable = playable ? '1' : '0';
            if (chosen !== null && row.dataset.source !== 'custom') renderSource(row, chosen, enabled);
        }
    }

    function lockAll() {
        uncertain = true;
        for (const button of switches) button.setAttribute('aria-disabled', 'true');
        say('The outcome of the last change is unknown. ', 'error');
        const link = document.createElement('a');
        link.href = window.location.href.split('#')[0];
        link.textContent = 'Reload the catalog';
        status.append(link, ' before changing another variant.');
    }

    async function save(key, enabled) {
        let response;
        try {
            response = await fetch(root.dataset.apiBase + '/gesture-variants/enabled', {
                method: 'PATCH', cache: 'no-store', credentials: 'same-origin',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': 'gesture-variants'},
                body: JSON.stringify({key, enabled}),
            });
        } catch {
            throw Object.assign(new Error('The server could not be reached.'), {status: 0});
        }
        let data = null;
        try { data = await response.json(); } catch { /* reported below */ }
        if (!response.ok) throw Object.assign(new Error((data && typeof data.error === 'string' && data.error) || ('Request failed (HTTP ' + response.status + ').')), {status: response.status});
        if (!data || data.key !== key || typeof data.enabled !== 'boolean' || typeof data.chosen !== 'boolean') throw Object.assign(new Error('The server returned an unreadable response.'), {status: response.status});
        return data;
    }

    for (const button of switches) {
        button.addEventListener('click', async () => {
            const key = nameOf(button);
            if (busyKeys.has(key) || disposed) return;
            if (uncertain) { lockAll(); return; }
            const current = button.getAttribute('aria-checked') === 'true';
            const target = !current;
            if (target && button.dataset.canEnable !== '1') {
                say(key + ' can’t be enabled: ' + button.dataset.reason + '.', 'error');
                return;
            }
            busyKeys.add(key);
            button.setAttribute('aria-busy', 'true');
            say((target ? 'Enabling ' : 'Disabling ') + key + '…');
            try {
                const result = await save(key, target);
                const saved = result.enabled;
                if (disposed) return;
                render(button, saved, result.chosen);
                root.dispatchEvent(new CustomEvent('anim:enabled-change', {detail: {key, enabled: saved}}));
                say(key + (saved ? ' enabled' : ' disabled') + (key.startsWith('custom:') ? '.' : result.chosen ? ' (your choice; stock stays as shipped).' : ' (back to stock).') + (!saved && button.dataset.canEnable !== '1' ? ' It can’t be enabled again: ' + button.dataset.reason + '.' : ''));
            } catch (error) {
                if (disposed) return;
                if (error.status >= 400 && error.status < 500) {
                    render(button, current);
                    say(key + ' was not changed: ' + error.message, 'error');
                } else {
                    lockAll();
                }
            } finally {
                busyKeys.delete(key);
                button.setAttribute('aria-busy', 'false');
            }
        });
    }
})();

// Import and export one mod at a time. The patch always covers the whole catalog.
(() => {
    const panel = document.querySelector('.animations-page .chim-library-cards');
    if (!panel) return;
    const review = panel.querySelector('[data-pack-review]');
    let reviewedCsv = null;
    const preset = panel.querySelector('[data-preset]');
    const mod = panel.querySelector('[data-mod]');
    const upload = panel.querySelector('[data-upload]');
    const endpoint = panel.closest('[data-api-base]').dataset.apiBase + '/gesture-variants/packs';
    const transfer = async (action, value) => {
        const response = await fetch(endpoint, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'X-Chim-Request': 'gesture-variants'},
            body: JSON.stringify({action, value}),
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'Animation pack request failed.');
        return data;
    };

    // Download generated data without embedding user-provided paths in the request URL.
    function download(name, content, type) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([content], {type}));
        link.download = name;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    }

    // Keep the reviewed bytes until the user explicitly imports or changes the selection.
    function clearReview() {
        reviewedCsv = null;
        review.hidden = true;
        review.querySelector('ol').replaceChildren();
    }

    async function run(button) {
        const action = button.dataset.pack;
        const status = button.closest('details').querySelector('[data-pack-status]');
        const file = upload.files[0];
        if (action === 'remove' && !confirm('Remove all custom clips from ' + mod.value + '?')) return;
        const controls = panel.querySelectorAll('button, input, select');
        controls.forEach(control => control.disabled = true);
        status.textContent = 'Working...';
        try {
            if (action === 'cancel') {
                clearReview();
                status.textContent = 'Import cancelled.';
                return;
            }
            if (action === 'upload' || action === 'preset') {
                clearReview();
                if (action === 'upload' && !file) throw new Error('Choose a CSV file first.');
                // A valid 128-row pack is at most about 68 KB, and about 83 KB once JSON-escaped (backslashes in clip
                // paths, quotes, line breaks). 96 KiB fits any accepted pack and stays under the 128 KiB request body.
                if (action === 'upload' && file.size > 98304) throw new Error('Choose a CSV up to 96 KiB.');
                const csv = action === 'upload' ? await file.text() : (await transfer('preset', preset.value)).csv;
                const {rows, removed} = await transfer('preview', csv);
                for (const row of rows) {
                    const item = document.createElement('li');
                    item.textContent = [row.update ? 'Update' : 'Add', row.name, row.id, row.category, row.gender,
                        row.enabled ? 'enabled' : 'disabled', row.animation].join(' · ');
                    review.querySelector('ol').append(item);
                }
                for (const row of removed) {
                    const item = document.createElement('li');
                    item.textContent = ['Remove', row.name, row.id, row.category].join(' · ');
                    review.querySelector('ol').append(item);
                }
                reviewedCsv = csv;
                review.hidden = false;
                status.textContent = rows[0].mod + ' · ' + rows.length + ' animations to review'
                    + (removed.length ? ', ' + removed.length + ' to remove.' : '.');
                return;
            }
            if (action === 'patch') {
                const {zip} = await transfer('patch', '');
                download('CHIM-Gestures.zip', Uint8Array.from(atob(zip), c => c.charCodeAt(0)), 'application/zip');
            } else if (action === 'export' || action === 'sample') {
                const sample = action === 'sample';
                const {csv} = await transfer(sample ? 'preset' : 'export', sample ? preset.value : mod.value);
                download(sample ? preset.value : mod.value + '.csv', csv, 'text/csv');
            } else {
                if (action === 'remove') {
                    await transfer('remove', mod.value);
                } else if (action === 'import' && reviewedCsv !== null) {
                    await transfer('import', reviewedCsv);
                }
                location.reload();
                return;
            }
            status.textContent = 'Download prepared.';
        } catch (error) {
            status.textContent = error.message;
        } finally {
            controls.forEach(control => control.disabled = false);
        }
    }

    upload.addEventListener('change', clearReview);
    preset.addEventListener('change', clearReview);
    panel.querySelectorAll('[data-pack]').forEach(button => button.addEventListener('click', () => run(button)));
})();
