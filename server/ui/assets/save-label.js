/**
 * window.SaveLabel: the one way every page names a save (a playthrough row) in the UI.
 *
 * The server builds `label` (save name, else character name, else "New game") and `label_detail` (race, level, day; see
 * core/entities/system/SaveLabel.php) on GET /edit/playthrough. This helper adds " · last played <relative time>" from
 * `last_played_at`, marks the active save "(playing now)", and falls back to a short ID only when `label` is missing.
 *
 * collapse(select, items, options) turns a page's save <select> into a compact chip "<label> (playing now)" with a
 * "Switch save" button (only when more than one save is listed) that reveals the select, plus a Details disclosure that
 * holds the save ID. Inactive saves with no save point and fewer than 5 events are hidden from the select behind a
 * "Show empty saves" toggle; the counts come from GET /edit/save-delete, and when that read is refused (for example a
 * remote browser) every save stays listed. The UUID never appears in a primary control.
 */
(() => {
    'use strict';
    const EMPTY_EVENTS = 5;
    const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
    const text = value => (typeof value === 'string' ? value.trim() : '');
    const shortId = id => text(id).slice(0, 8);

    // "just now", "5 minutes ago", "yesterday", "2 days ago", "3 months ago", in the viewer's language.
    const relative = value => {
        const date = new Date(value);
        if (!value || Number.isNaN(date.getTime())) return '';
        const seconds = Math.round((date.getTime() - Date.now()) / 1000);
        if (Math.abs(seconds) < 60) return 'just now';
        const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]];
        const format = new Intl.RelativeTimeFormat(undefined, {numeric: 'auto'});
        for (const [unit, size] of units) {
            if (Math.abs(seconds) >= size) return format.format(Math.round(seconds / size), unit);
        }
        return 'just now';
    };

    const name = item => {
        if (!isObject(item)) return 'Save';
        const label = text(item.label);
        if (label) return label;
        const id = shortId(item.playthrough_id);
        return id ? 'Save ' + id : 'Save';
    };
    const detail = item => {
        if (!isObject(item)) return '';
        const parts = [];
        if (text(item.label_detail)) parts.push(text(item.label_detail));
        const when = relative(item.last_played_at);
        if (when) parts.push('last played ' + when);
        return parts.join(' · ');
    };
    const playing = item => (isObject(item) && item.active === true ? ' (playing now)' : '');
    // The chip: "Varek (playing now)".
    const chip = item => name(item) + playing(item);
    // A select option or list row: "Varek · Nord · Level 23 · Day 168 · last played 2 days ago (playing now)".
    const full = item => [name(item), detail(item)].filter(Boolean).join(' · ') + playing(item);

    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    // Option HTML for a save select; `selected` is the chosen playthrough_id.
    const options = (items, selected, placeholder = 'Choose a save') => `<option value="">${escape(placeholder)}</option>`
        + items.map(item => `<option value="${escape(item.playthrough_id)}"${item.playthrough_id === selected ? ' selected' : ''}>${escape(full(item))}</option>`).join('');

    // Inactive saves with no save point and fewer than 5 events, read once per page from the delete list.
    let emptyRead = null;
    const emptySaves = apiBase => {
        if (!apiBase) return Promise.resolve(new Set());
        emptyRead ??= fetch(apiBase + '/save-delete', {
            cache: 'no-store', credentials: 'same-origin',
            headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': 'save-delete'},
        }).then(reply => (reply.ok ? reply.json() : null)).then(data => {
            const empty = new Set();
            if (!isObject(data) || !Array.isArray(data.saves)) return empty;
            data.saves.forEach(save => {
                if (isObject(save) && Number.isInteger(save.events) && Number.isInteger(save.save_points)
                    && save.save_points === 0 && save.events < EMPTY_EVENTS) empty.add(save.playthrough_id);
            });
            return empty;
        }).catch(() => new Set());
        return emptyRead;
    };

    // Every listed save by playthrough_id, read once per page from GET /edit/playthrough (pages of 500). Pages whose own
    // API lists bare IDs use it to name them; a failed read gives an empty map and callers fall back to the short ID.
    let listRead = null;
    const load = apiBase => {
        listRead ??= (async () => {
            const saves = new Map();
            for (let offset = 0; offset < 5000;) {
                const reply = await fetch(apiBase + '/playthrough?limit=500&offset=' + offset, {cache: 'no-store', headers: {Accept: 'application/json'}});
                const data = reply.ok ? await reply.json() : null;
                if (!isObject(data) || !Array.isArray(data.items)) break;
                data.items.forEach(item => { if (isObject(item) && typeof item.playthrough_id === 'string') saves.set(item.playthrough_id, item); });
                offset += data.items.length;
                if (!data.items.length || !Number.isInteger(data.total) || offset >= data.total) break;
            }
            return saves;
        })().catch(() => new Map());
        return listRead;
    };
    // The name of a save known only by its ID: its label when listed, else "Save 1a2b3c4d".
    const nameOf = (saves, id) => (saves instanceof Map && saves.has(String(id)) ? name(saves.get(String(id))) : name({playthrough_id: String(id)}));

    const node = (tag, className, textContent) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (textContent !== undefined) element.textContent = textContent;
        return element;
    };

    /**
     * Collapses a save select into a chip. `items` are the /playthrough items in the select. The select's label (its
     * closest <label>, or the select itself) is hidden until "Switch save" is pressed. Nothing collapses while no save
     * is selected, so a page with no active save still shows its picker.
     */
    const collapse = (select, items, {apiBase = '', onEmptyToggle = null} = {}) => {
        if (!(select instanceof HTMLSelectElement) || !Array.isArray(items)) return null;
        const field = select.closest('label') ?? select;
        const labelText = field.firstChild?.nodeType === Node.TEXT_NODE ? field.firstChild : null;
        if (labelText) labelText.textContent = 'Save';
        const bar = node('div', 'save-scope');
        const current = items.find(item => item.playthrough_id === select.value) ?? null;
        const chipNode = node('span', 'save-scope-chip', current ? chip(current) : '');
        chipNode.title = current ? full(current) : '';
        bar.append(chipNode);
        const switchButton = node('button', 'save-scope-switch btn-base', 'Switch Save');
        switchButton.type = 'button';
        switchButton.setAttribute('aria-expanded', 'false');
        if (items.length > 1) bar.append(switchButton);
        const details = node('details', 'save-scope-details');
        details.append(node('summary', '', 'Details'));
        const idLine = node('span', 'mono', current ? 'Save ID: ' + current.playthrough_id : '');
        details.append(idLine);
        bar.append(details);
        const toggle = node('label', 'save-scope-empty');
        const box = document.createElement('input');
        box.type = 'checkbox';
        toggle.append(box, ' Show empty saves');
        toggle.hidden = true;
        field.after(toggle);
        field.before(bar);
        const reveal = open => {
            field.hidden = !open;
            toggle.hidden = !open || toggle.dataset.hiddenCount === undefined;
            switchButton.setAttribute('aria-expanded', String(open));
            if (open) select.focus();
        };
        switchButton.addEventListener('click', () => reveal(field.hidden));
        if (current) {
            field.hidden = true;
        } else {
            bar.hidden = true;
        }
        emptySaves(apiBase).then(empty => {
            const hide = [...select.options].filter(option => option.value && option.value !== select.value
                && empty.has(option.value) && !items.find(item => item.playthrough_id === option.value)?.active);
            if (!hide.length) return;
            const apply = () => {
                hide.forEach(option => { option.hidden = !box.checked; option.disabled = !box.checked; });
                if (typeof onEmptyToggle === 'function') onEmptyToggle(box.checked);
            };
            toggle.dataset.hiddenCount = String(hide.length);
            toggle.lastChild.textContent = ` Show empty saves (${hide.length})`;
            box.addEventListener('change', apply);
            apply();
            toggle.hidden = field.hidden;
        });
        return {bar, field, reveal};
    };

    window.SaveLabel = {chip, collapse, detail, emptySaves, full, load, name, nameOf, options, relative, shortId};
})();
