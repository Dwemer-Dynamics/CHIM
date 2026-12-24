/**
 * Shared list chrome of the paged library pages (NPC Biographies, Oghma Infinium, Descriptions), so all of them read
 * the same: one count line above the table and one numbered pager below it.
 *
 *   ChimLibraryList.countHtml({first, last, total, noun, extra})  "Showing 1–50 of 1,293 biographies   Page 1 of 26"
 *   ChimLibraryList.pagerHtml({offset, size, total, hrefFor, label})  « Previous  1 2 3 … 26  Next »
 *
 * hrefFor(offset) returns the escaped-later URL of the page that starts at that offset. Numbers use the reader's
 * locale grouping. Styles are .catalog-pagination-bar and .catalog-pagination in herika/shell-pilot.css.
 */
(() => {
    'use strict';
    const escape = value => String(value ?? '').replace(/[&<>"']/g, character => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[character]));
    const number = value => Number(value).toLocaleString();

    // extra: optional trusted HTML after the page number (e.g. a Refresh link).
    const countHtml = ({first, last, total, noun, size, offset, extra = ''}) => {
        const pages = Math.max(1, Math.ceil(total / size)), page = Math.floor(offset / size) + 1;
        return `<div class="catalog-pagination-bar"><span>Showing <strong>${number(first)}&ndash;${number(last)}</strong> of <strong>${number(total)}</strong> ${escape(noun)}</span>`
            + `<span>Page <strong>${number(page)}</strong> of <strong>${number(pages)}</strong>${extra}</span></div>`;
    };

    // A page past the end (a stale link, or after the last rows were removed) marks no page current and keeps
    // Previous and every page number as links, so there is always a way back.
    const pagerHtml = ({offset, size, total, hrefFor, label}) => {
        const pages = Math.max(1, Math.ceil(total / size)), current = Math.floor(offset / size) + 1;
        const page = Math.min(pages, current), beyond = current > pages;
        if (pages <= 1 && offset === 0) return '';
        const link = (n, text, extra = '') => `<a href="${escape(hrefFor((n - 1) * size))}"${extra}>${text}</a>`;
        const start = Math.max(1, page - 2), end = Math.min(pages, page + 2), items = [];
        for (let n = start; n <= end; n++) items.push(n);
        if (start > 1) { if (start > 2) items.unshift('gap'); items.unshift(1); }
        if (end < pages) { if (end < pages - 1) items.push('gap'); items.push(pages); }
        const numbers = items.map(n => {
            if (n === 'gap') return '<span class="catalog-pagination-gap" aria-hidden="true">&hellip;</span>';
            if (n === page && !beyond) return `<span aria-current="page">${number(n)}</span>`;
            return link(n, number(n), ` aria-label="Go to page ${n}"`);
        }).join('');
        return `<nav class="catalog-pagination" aria-label="${escape(label)}">`
            + (current > 1 ? link(Math.min(current - 1, pages), '&laquo; Previous', ' rel="prev"') : '<span aria-disabled="true">&laquo; Previous</span>')
            + numbers
            + (current < pages ? link(current + 1, 'Next &raquo;', ' rel="next"') : '<span aria-disabled="true">Next &raquo;</span>')
            + '</nav>';
    };

    window.ChimLibraryList = Object.freeze({countHtml, pagerHtml});
})();
