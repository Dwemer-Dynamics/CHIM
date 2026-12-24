/**
 * Animations (Configuration > World & Behavior): filters the server-rendered gesture catalog, one row per variant.
 * Filters the combined catalog. The category buttons (one per router-supplied cue category plus Unmapped, as Oghma's
 * Filter by Category) show one category or all, matching each row's data-category; data-cue keeps the precise dialogue
 * cue. The search matches the category label, the cue key and label, or a variant's identity, donor event, EditorID, plugin, local FormID (leading
 * zeros kept), or plugin:FormID. Both apply together. The catalog-eligible
 * total follows the rows' data-playable, which animations-enabled.js updates after a saved Enabled switch
 * (it dispatches "anim:enabled-change" on the page).
 */
(() => {
    'use strict';
    const page = document.querySelector('.animations-page');
    const form = page?.querySelector('[data-anim-search]');
    if (!page || !form) return;

    const input = form.querySelector('input[name="q"]');
    const count = page.querySelector('[data-anim-count]');
    const wrap = page.querySelector('[data-anim-table]');
    const none = page.querySelector('[data-anim-none]');
    const noneText = page.querySelector('[data-anim-none-text]');
    const categoryButtons = [...page.querySelectorAll('[data-anim-category]')];
    // Source, as on every library page: Stock ships with the install; Manual is a variant whose Enabled switch you
    // changed from its stock default (read from each row, so it follows each toggle); Custom shows imported clips.
    const sourceButtons = [...page.querySelectorAll('[data-anim-source]')];
    const SOURCE_NAMES = {stock: 'Stock', custom: 'Custom', manual: 'Manual'};
    const norm = (value) => String(value ?? '').toLowerCase().replace(/[_\s]+/g, ' ').trim();
    const totals = { categories: Number(count.dataset.categories), variants: Number(count.dataset.variants), playable: Number(count.dataset.playable) };
    const playableRows = () => page.querySelectorAll('[data-anim-variant][data-playable="1"]').length;
    const labels = new Map(categoryButtons.map((button) => [button.dataset.animCategory, button.textContent.trim()]));

    const rows = [...page.querySelectorAll('[data-anim-variant]')].map((row) => ({ row, category: row.dataset.category, cue: row.dataset.cue, hay: norm(row.dataset.search) }));
    let category = '';
    let source = '';

    const strong = (text) => { const node = document.createElement('strong'); node.textContent = String(text); return node; };

    const apply = () => {
        const raw = input.value.trim();
        const query = norm(raw);
        const families = new Set();
        let shown = 0;
        let previousCue = null;
        let previousFamily = null;
        let group = -1;
        for (const item of rows) {
            const show = (category === '' || item.category === category) && (source === '' || (item.row.dataset.source || 'stock') === source) && (query === '' || item.hay.includes(query));
            item.row.hidden = !show;
            if (!show) continue;
            shown++;
            families.add(item.category);
            // Striping and the dividers follow the visible cue and family groups, so hidden rows never break the pattern.
            const familyStart = item.category !== previousFamily;
            const start = familyStart || item.cue !== previousCue;
            if (start) group++;
            item.row.classList.toggle('is-group-start', start);
            item.row.classList.toggle('is-family-start', familyStart && shown > 1);
            item.row.classList.toggle('is-alt', group % 2 === 1);
            previousCue = item.cue;
            previousFamily = item.category;
        }
        const filtered = query !== '' || category !== '' || source !== '';
        const scope = [source !== '' ? `from ${SOURCE_NAMES[source]}` : '', category !== '' ? `in ${labels.get(category) ?? category}` : '', raw !== '' ? `matching “${raw}”` : ''].filter(Boolean).join(' and ');
        count.replaceChildren(...(filtered
            ? ['Showing ', strong(shown), ` of ${totals.variants} variants`, ...(category === '' ? [' · ', strong(families.size), ` of ${totals.categories} categories`] : []), ` ${scope}`]
            : [strong(totals.variants), ' variants · ', strong(totals.categories), ' categories · ', strong(totals.playable), ' playable']));
        const empty = shown === 0;
        wrap.hidden = empty;
        none.hidden = !empty;
        if (empty) {
            let text = `No variants ${scope}. Try All categories, another category, a cue such as applause, an event such as IdleWave or a FormID such as 000D8730.`;
            if (source === 'custom') {
                text = `No variants ${scope}. Add a pack with Batch Upload.`;
            } else if (source === 'manual' && query === '' && category === '') {
                text = 'No variants from Manual. Switch a variant on or off to make your own choice; the stock default stays as shipped.';
            }
            noneText.textContent = text;
        }
    };

    const setCategory = (key) => {
        category = labels.has(key) ? key : '';
        for (const button of categoryButtons) button.setAttribute('aria-pressed', button.dataset.animCategory === category ? 'true' : 'false');
        apply();
    };
    for (const button of categoryButtons) button.addEventListener('click', () => setCategory(button.dataset.animCategory));
    const setSource = (key) => {
        source = Object.hasOwn(SOURCE_NAMES, key) ? key : '';
        for (const button of sourceButtons) button.setAttribute('aria-pressed', button.dataset.animSource === source ? 'true' : 'false');
        apply();
    };
    for (const button of sourceButtons) button.addEventListener('click', () => setSource(button.dataset.animSource));
    page.addEventListener('anim:enabled-change', () => { totals.playable = playableRows(); apply(); });

    let timer = 0;
    const run = () => { clearTimeout(timer); apply(); };
    input.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(run, 150); });
    input.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && input.value !== '') {
            event.preventDefault();
            input.value = '';
            run();
        }
    });
    form.addEventListener('submit', (event) => { event.preventDefault(); run(); });
    for (const button of page.querySelectorAll('[data-anim-reset]')) {
        button.addEventListener('click', () => {
            input.value = '';
            clearTimeout(timer);
            source = '';
            for (const sourceButton of sourceButtons) sourceButton.setAttribute('aria-pressed', sourceButton.dataset.animSource === '' ? 'true' : 'false');
            setCategory('');
            input.focus();
        });
    }
})();
