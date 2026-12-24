/** The top bar's menus (components/top-nav.twig), in both page shells: one open at a time, closed by Escape or a click outside; a double-click on a title opens its first page. */
(() => {
    'use strict';
    // On narrow screens the row of the current menu's pages, or the Settings bar's pages, scrolls sideways; start it at the current page.
    const current = document.querySelector('.chim-subnav .tab-button.active, .chim-settings-nav-link.active');
    const strip = current?.closest('.tab-buttons, .chim-settings-nav-groups');
    if (strip && strip.scrollWidth > strip.clientWidth) {
        const left = current.getBoundingClientRect().left - strip.getBoundingClientRect().left + strip.scrollLeft;
        strip.scrollLeft = left - (strip.clientWidth - current.offsetWidth) / 2;
    }
    const menus = [...document.querySelectorAll('[data-chim-menu]')];
    if (!menus.length) return;
    for (const menu of menus) {
        menu.addEventListener('toggle', () => {
            if (menu.open) for (const other of menus) if (other !== menu) other.open = false;
        });
        // A choice closes its menu, also when the page handles it in place (Settings categories).
        menu.addEventListener('click', (event) => { if (event.target.closest('a')) menu.open = false; });
        // Double-clicking a menu title opens the menu's first page. The link is clicked, not followed, so the Settings
        // page's in-place switch and unsaved-changes guard still apply.
        menu.querySelector('summary')?.addEventListener('dblclick', (event) => {
            event.preventDefault();
            menu.open = false;
            menu.querySelector('.chim-top-item')?.click();
        });
    }
    document.addEventListener('click', (event) => {
        for (const menu of menus) if (menu.open && !menu.contains(event.target)) menu.open = false;
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        const open = menus.find((menu) => menu.open);
        if (!open) return;
        event.stopPropagation();
        open.open = false;
        open.querySelector('summary').focus();
    });
})();
