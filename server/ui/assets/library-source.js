/** Where a library row comes from, named the same way on every library page (Oghma, Dynamic Oghma, NPC Biographies,
    Descriptions, Animations): Stock (shipped with this install), Custom (stored from an uploaded file) or Manual (typed in
    an editor). Each page asks its server for one source (?source=stock|custom|manual, empty for all) and shows the
    filter buttons and the row badge from here. Every value is escaped; nothing from a row becomes markup. */
(() => {
    'use strict';
    const LABELS = {stock: 'Stock', custom: 'Custom', manual: 'Manual'};
    const HINTS = {stock: 'Shipped with this install', custom: 'Added by uploading a file', manual: 'Typed in the editor'};
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    // A source a link or bookmark names, or '' (all) for anything else.
    const read = value => Object.hasOwn(LABELS, value ?? '') ? value : '';
    // The "Source:" filter buttons as links: hrefFor(source) gives each link's address ('' is All); counts, when given, by source.
    const filterHtml = (current, hrefFor, counts = null) => [['', 'All'], ...Object.entries(LABELS)].map(([source, label]) => {
        const count = counts && source && Number.isInteger(counts[source]) ? ` <span class="library-source-count" aria-hidden="true">${counts[source]}</span>` : '';
        return `<a class="alphabet-button" href="${escape(hrefFor(source))}"${current === source ? ' aria-current="page"' : ''}${source ? ` title="${escape(HINTS[source])}"` : ''}>${escape(label)}${count}</a>`;
    }).join('');
    // The row badge; note (for example "replaces stock") is shown under it.
    const badgeHtml = (source, note = '') => {
        const known = Object.hasOwn(LABELS, source) ? source : 'stock';
        return `<span class="library-source library-source--${known}" title="${escape(HINTS[known])}">${escape(LABELS[known])}</span>`
            + (note ? `<small class="library-source-note">${escape(note)}</small>` : '');
    };
    window.ChimLibrarySource = Object.freeze({LABELS, HINTS, read, filterHtml, badgeHtml});
})();
