/**
 * Journal book: entries laid out as handwritten Skyrim journal pages on parchment, with a title page, animated page
 * turns (buttons, arrow keys, page edges, swipe) and an A5 print copy for Save as PDF. Shared by CHIM Diaries
 * (roleplay-diaries.js) and the Memories book (roleplay-memories.js); styles in journal-book.css.
 *
 *   ChimJournalBook.mount(container, options) → {destroy()}   replaces the container's content with the book
 *   ChimJournalBook.print(options) → Promise                   opens the print dialog with the book's pages at A5
 *
 * options: {name, kicker ('The diary of'), noun (['entry', 'entries']), label (region label), announce(message)?,
 *           entries: [{id, date, time?, paragraphs: [string]}] oldest first, open: id of the entry to open at}
 * All text is set as text, never as HTML.
 */
(() => {
    'use strict';
    // Below this width the book shows one page at a time.
    const SPREAD_MIN_WIDTH = 760;
    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
    // Pages are laid out only once the journal fonts have loaded, or a later swap would overflow them.
    const fontsReady = Promise.all([document.fonts.load('1em DiaryHand'), document.fonts.load('1em DiaryTitle')]).catch(() => null);

    /** Builds an element; string and number children become text nodes, so no value is ever parsed as HTML. */
    const el = (tag, attributes = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attributes)) {
            if (value === false || value === null || value === undefined) continue;
            if (key === 'text') node.textContent = String(value);
            else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
            else node.setAttribute(key, value === true ? '' : String(value));
        }
        for (const child of children.flat()) {
            if (child === null || child === undefined || child === false) continue;
            node.append(child instanceof Node ? child : document.createTextNode(String(child)));
        }
        return node;
    };
    // A short ink flourish between entries.
    const flourish = () => el('div', {class: 'rd-page-rule', 'aria-hidden': 'true'});
    const blankPage = () => el('div', {class: 'rd-page rd-page-blank'}, el('div', {class: 'rd-page-body'}));
    const count = (options, n) => `${n} ${n === 1 ? options.noun[0] : options.noun[1]}`;
    const dateSpan = entries => {
        const first = entries[0].date, last = entries[entries.length - 1].date;
        return first === last ? first : `${first} to ${last}`;
    };
    const titlePage = options => el('div', {class: 'rd-page rd-title-page'},
        el('div', {class: 'rd-page-body'},
            el('p', {class: 'rd-title-kicker'}, options.kicker),
            el('h2', {class: 'rd-title-name'}, options.name),
            flourish(),
            el('p', {class: 'rd-title-span'}, dateSpan(options.entries)),
            el('p', {class: 'rd-title-count'}, count(options, options.entries.length))));

    // Lays the entries out on pages of the stage's size; a paragraph that does not fit splits between words. Each page
    // records the entries on it (ids) and the entries that begin on it (starts).
    const paginate = (options, stage) => {
        const pages = [{node: titlePage(options), ids: [], starts: []}];
        let page = null;
        const body = () => page.node.firstChild;
        const fits = () => body().scrollHeight <= body().clientHeight + 1;
        const fresh = () => {
            page = {node: el('div', {class: 'rd-page'}, el('div', {class: 'rd-page-body'}), el('div', {class: 'rd-page-no'}, String(pages.length))), ids: [], starts: []};
            pages.push(page);
            stage.replaceChildren(page.node);
        };
        const mark = id => { if (!page.ids.includes(id)) page.ids.push(id); };
        // Places nodes that must stay together, on a new page when they do not fit on this one.
        const place = (nodes, id) => {
            if (!page) fresh();
            body().append(...nodes);
            if (!fits() && body().childElementCount > nodes.length) {
                nodes.forEach(node => node.remove());
                fresh();
                body().append(...nodes);
            }
            mark(id);
            page.starts.push(id);
        };
        // The date and time of the entry being placed, moved along when not even its first words fit under them.
        let head = null;
        const placeText = (text, id) => {
            if (!page) fresh();
            let words = text.split(/\s+/);
            while (words.length) {
                const p = el('p', {text: words.join(' ')});
                body().append(p);
                mark(id);
                if (fits()) { head = null; return; }
                // The most words that fit here, found by halving.
                let low = 0, high = words.length;
                while (low < high) {
                    const mid = Math.ceil((low + high) / 2);
                    p.textContent = words.slice(0, mid).join(' ');
                    if (fits()) low = mid; else high = mid - 1;
                }
                if (low === 0 && head && head.every(node => node.parentNode === body()) && body().childElementCount > head.length + 1) {
                    p.remove();
                    head.forEach(node => node.remove());
                    page.starts = page.starts.filter(start => start !== id);
                    fresh();
                    body().append(...head);
                    mark(id);
                    page.starts.push(id);
                    head = null;
                    continue;
                }
                head = null;
                if (low === 0) p.remove();
                else p.textContent = words.slice(0, low).join(' ');
                words = words.slice(low);
                if (low === 0 && body().childElementCount === 0) {
                    // Not even one word fits an empty page; keep it anyway rather than loop.
                    body().append(el('p', {text: words.shift()}));
                }
                fresh();
            }
        };
        let date = null;
        for (const entry of options.entries) {
            const nodes = [];
            if (entry.date !== date) {
                date = entry.date;
                nodes.push(el('h3', {class: 'rd-page-date'}, date));
            }
            if (entry.time) nodes.push(el('p', {class: 'rd-page-time'}, entry.time));
            if (options.entryAction) nodes.push(options.entryAction(entry.id));
            place(nodes, entry.id);
            head = nodes;
            for (const part of entry.paragraphs) placeText(part, entry.id);
            if (page) body().append(flourish());
            if (page && !fits()) body().lastChild.remove();
        }
        return pages;
    };

    const mount = (container, options) => {
        const book = {pages: [], at: 0, wide: false, width: 0, height: 0, turning: false, render: 0, destroyed: false};
        const announce = options.announce ?? (() => {});
        let view = null;
        const pageAt = index => (book.pages[index] ? book.pages[index].node.cloneNode(true) : blankPage());
        const step = () => (book.wide ? 2 : 1);
        const lastStart = () => (book.wide ? Math.floor((book.pages.length - 1) / 2) * 2 : book.pages.length - 1);
        // Where the reader is: the title page, or the numbered pages on show, out of the numbered pages.
        const spreadLabel = () => {
            const total = book.pages.length - 1;
            const first = book.at;
            const last = book.wide ? Math.min(book.at + 1, total) : book.at;
            if (first === 0 && last === 0) return 'Title page';
            if (first === 0) return `Title page and page 1 of ${total}`;
            return first === last ? `Page ${first} of ${total}` : `Pages ${first}–${last} of ${total}`;
        };

        // Shows the pages from book.at, without animation, with the page-edge turn zones on top.
        const showSpread = () => {
            if (!view) return;
            const spread = view.querySelector('.rd-spread');
            const slots = book.wide ? [pageAt(book.at), pageAt(book.at + 1)] : [pageAt(book.at)];
            slots[0].classList.add('rd-left');
            if (slots[1]) slots[1].classList.add('rd-right');
            const edges = [];
            if (book.at > 0) edges.push(el('div', {class: 'rd-edge is-prev', title: 'Previous page', 'aria-hidden': 'true', onclick: () => turn(-1)}));
            if (book.at < lastStart()) edges.push(el('div', {class: 'rd-edge is-next', title: 'Next page', 'aria-hidden': 'true', onclick: () => turn(1)}));
            spread.replaceChildren(...slots, ...edges);
            view.querySelector('[data-rd-counter]').textContent = spreadLabel();
            view.querySelector('[data-rd-prev]').disabled = book.at <= 0;
            view.querySelector('[data-rd-next]').disabled = book.at >= lastStart();
            view.querySelector('.rd-book-nav').hidden = lastStart() === 0;
        };

        // Turns the page forward (1) or back (-1): a leaf with the old page on its front and the new one on its back folds over.
        const turn = direction => {
            const target = book.at + direction * step();
            if (book.turning || target < 0 || target > lastStart()) return;
            options.onLeavePage?.();
            const spread = view?.querySelector('.rd-spread');
            if (!spread || reducedMotion.matches) {
                book.at = target;
                showSpread();
                announce(`${spreadLabel()}.`);
                return;
            }
            book.turning = true;
            spread.querySelectorAll('.rd-edge').forEach(edge => edge.remove());
            const forward = direction > 0;
            let front, back;
            if (book.wide) {
                // The page under the turning leaf already shows what will be there when it has turned.
                const under = forward ? spread.querySelector('.rd-right') : spread.querySelector('.rd-left');
                const next = pageAt(forward ? target + 1 : target);
                next.classList.add(forward ? 'rd-right' : 'rd-left');
                under.replaceWith(next);
                front = pageAt(forward ? book.at + 1 : book.at);
                back = pageAt(forward ? target : target + 1);
            } else {
                const next = pageAt(target);
                next.classList.add('rd-left');
                spread.querySelector('.rd-left').replaceWith(next);
                front = pageAt(book.at);
                back = blankPage();
            }
            back.classList.add('rd-leaf-back');
            const leaf = el('div', {class: `rd-leaf ${forward ? 'is-forward' : 'is-back'}${book.wide ? '' : ' is-single'}`, 'aria-hidden': 'true'}, front, back);
            spread.append(leaf);
            leaf.getBoundingClientRect();
            leaf.classList.add('is-turning');
            let finished = false;
            const finish = () => {
                if (finished) return;
                finished = true;
                book.turning = false;
                book.at = target;
                showSpread();
                announce(`${spreadLabel()}.`);
            };
            leaf.addEventListener('transitionend', finish, {once: true});
            setTimeout(finish, 900);
        };

        // Lays the book out for the container width and window height. It opens where options.open begins, or, when
        // laid out again, where the reader was.
        const layout = async (keepPlace = false) => {
            options.onLeavePage?.();
            const current = book.pages[book.at];
            const anchor = keepPlace && current ? current.starts[0] ?? current.ids[0] ?? null : options.open ?? null;
            const render = ++book.render;
            await fontsReady;
            if (render !== book.render || book.destroyed) return;
            const width = container.clientWidth;
            book.wide = width >= SPREAD_MIN_WIDTH;
            book.width = width;
            book.height = window.innerHeight;
            const spread = el('div', {class: `rd-spread${book.wide ? ' is-wide' : ''}`});
            view = el('div', {class: 'rd-bookview', tabindex: '0', role: 'region', 'aria-label': `${options.label}. Use the arrow keys to turn the pages.`},
                spread,
                el('div', {class: 'rd-book-nav'},
                    el('button', {type: 'button', class: 'secondary-button', 'data-rd-prev': '', 'aria-label': 'Previous page', onclick: () => turn(-1)}, '‹'),
                    el('span', {class: 'rd-counter', 'data-rd-counter': ''}),
                    el('button', {type: 'button', class: 'secondary-button', 'data-rd-next': '', 'aria-label': 'Next page', onclick: () => turn(1)}, '›')));
            container.replaceChildren(view);
            // The spread and its page buttons fit the window below the toolbar when there is room; a page stays taller than wide.
            const top = view.getBoundingClientRect().top + window.scrollY;
            const room = Math.max(440, window.innerHeight - top - 76);
            let pageWidth = book.wide ? Math.min(440, Math.floor((width - 24) / 2)) : Math.min(460, width - 28);
            let pageHeight = Math.min(Math.round(pageWidth * 1.4), room);
            if (book.wide && pageHeight < pageWidth * 1.25) pageWidth = Math.round(pageHeight / 1.25);
            if (!book.wide) pageHeight = Math.round(pageWidth * 1.4);
            view.style.setProperty('--rd-page-w', `${pageWidth}px`);
            view.style.setProperty('--rd-page-h', `${pageHeight}px`);
            // Pages are measured in a hidden copy of one page slot, then shown as copies.
            const stage = el('div', {class: 'rd-spread rd-measure', 'aria-hidden': 'true'});
            view.append(stage);
            book.pages = paginate(options, stage);
            stage.remove();
            let index = anchor === null ? -1 : book.pages.findIndex(page => page.starts.includes(anchor));
            if (index < 0 && anchor !== null) index = book.pages.findIndex(page => page.ids.includes(anchor));
            if (index < 0) index = book.pages.length - 1;
            book.at = book.wide ? Math.floor(index / 2) * 2 : index;
            book.turning = false;
            showSpread();
            // A horizontal swipe turns the page on touch screens.
            let swipe = null;
            spread.addEventListener('pointerdown', event => { if (event.pointerType !== 'mouse') swipe = {x: event.clientX, y: event.clientY}; });
            spread.addEventListener('pointerup', event => {
                if (!swipe) return;
                const dx = event.clientX - swipe.x, dy = event.clientY - swipe.y;
                swipe = null;
                if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy) * 1.5) turn(dx < 0 ? 1 : -1);
            });
            spread.addEventListener('pointercancel', () => { swipe = null; });
            view.addEventListener('keydown', event => {
                if (event.key === 'ArrowRight' || event.key === 'PageDown') { event.preventDefault(); turn(1); }
                else if (event.key === 'ArrowLeft' || event.key === 'PageUp') { event.preventDefault(); turn(-1); }
                else if (event.key === 'Home') { event.preventDefault(); book.at = 0; showSpread(); }
                else if (event.key === 'End') { event.preventDefault(); book.at = lastStart(); showSpread(); }
            });
        };

        // The book is laid out again when its width or the window height changes enough to change the page size.
        let resizeTimer = 0;
        const relayout = () => {
            clearTimeout(resizeTimer);
            resizeTimer = setTimeout(() => {
                if (book.destroyed || !book.pages.length || !container.contains(view)) return;
                if (Math.abs(container.clientWidth - book.width) > 8 || Math.abs(window.innerHeight - book.height) > 24) layout(true);
            }, 150);
        };
        const observer = new ResizeObserver(relayout);
        observer.observe(container);
        window.addEventListener('resize', relayout);
        layout();
        return {
            destroy: () => {
                book.destroyed = true;
                clearTimeout(resizeTimer);
                observer.disconnect();
                window.removeEventListener('resize', relayout);
            },
        };
    };

    // Lays the book's pages out at A5 in an off-screen print copy, opens the print dialog and removes the copy afterwards.
    const print = async options => {
        await fontsReady;
        const stage = el('div', {class: 'rd-spread rd-measure', 'aria-hidden': 'true'});
        const root = el('div', {class: 'rd-print', style: '--rd-page-w: 148mm; --rd-page-h: 210mm'}, stage);
        document.body.append(root);
        const pages = paginate(options, stage);
        stage.remove();
        root.append(...pages.map(page => page.node));
        const previousTitle = document.title;
        const cleanUp = () => {
            root.remove();
            document.documentElement.classList.remove('rd-printing');
            document.title = previousTitle;
            window.removeEventListener('afterprint', cleanUp);
            options.done?.();
        };
        document.documentElement.classList.add('rd-printing');
        // The browser offers the document title as the PDF's file name.
        document.title = options.fileName ?? options.name;
        window.addEventListener('afterprint', cleanUp);
        window.print();
    };

    window.ChimJournalBook = {mount, print, fontsReady};
})();
