/**
 * Pilot shell behaviour: the navbar brand dropdown the donor opened with bootstrap.bundle
 * (data-bs-toggle="dropdown", data-bs-display="static", data-bs-auto-close="true").
 * Click toggles it, a click outside or on an item closes it, Escape closes it and returns
 * focus to the brand button, and ArrowDown/ArrowUp move between the items.
 */
(() => {
    'use strict';
    for (const root of document.querySelectorAll('[data-herika-dropdown]')) {
        const toggle = root.querySelector('.dropdown-toggle');
        const menu = root.querySelector('.dropdown-menu');
        if (!toggle || !menu) continue;
        const items = () => [...menu.querySelectorAll('.dropdown-item')];
        const isOpen = () => menu.classList.contains('show');
        const setOpen = (open) => {
            menu.classList.toggle('show', open);
            toggle.classList.toggle('show', open);
            toggle.setAttribute('aria-expanded', String(open));
            if (open) menu.setAttribute('data-bs-popper', 'static');
            else menu.removeAttribute('data-bs-popper');
        };
        toggle.addEventListener('click', () => setOpen(!isOpen()));
        toggle.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                setOpen(true);
                const list = items();
                (event.key === 'ArrowDown' ? list[0] : list[list.length - 1])?.focus();
            }
        });
        menu.addEventListener('keydown', (event) => {
            const list = items();
            const at = list.indexOf(document.activeElement);
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const next = event.key === 'ArrowDown' ? (at + 1) % list.length : (at - 1 + list.length) % list.length;
                list[next]?.focus();
            }
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && isOpen()) {
                event.preventDefault();
                setOpen(false);
                toggle.focus();
            }
        });
        document.addEventListener('click', (event) => {
            if (isOpen() && !toggle.contains(event.target) && (!menu.contains(event.target) || event.target.closest('.dropdown-item'))) setOpen(false);
        });
        root.addEventListener('focusout', (event) => {
            if (isOpen() && event.relatedTarget && !root.contains(event.relatedTarget)) setOpen(false);
        });
    }
})();
