/**
 * ChimUi.page(key, init, options): the page-module bootstrap. Load it last of the ui/assets/lib files.
 *
 * 1. Finds the page root: options.root (a selector) or [data-page="<key>"]. No root: nothing runs.
 * 2. Stops when the shared shell script (chim-shell.js) is already sending a legacy #entity/ bookmark to the editor.
 * 3. With options.legacyRedirect, sends an #entity/<name> bookmark to <data-ui-base>/entity/<name> itself; an undecodable
 *    name calls options.legacyRedirect.invalid(root) instead. Either way the page does not start.
 * 4. Calls init(ctx) once. ctx: {key, root, data (a copy of root.dataset), signal, url, api, guard, status, toast, h, escape}.
 * 5. On a real page exit (pagehide that is not a back/forward-cache entry), aborts ctx.signal and calls the dispose
 *    function init returned, if any.
 */
(() => {
    'use strict';
    const ChimUi = window.ChimUi = window.ChimUi || {};

    const redirectLegacy = (root, options) => {
        const legacyEntity = window.location.hash.match(/^#entity\/([^/?#]+)/);
        if (!legacyEntity) return false;
        window.ChimEditorRedirecting = true;
        try { window.location.replace(root.dataset.uiBase + '/entity/' + encodeURIComponent(decodeURIComponent(legacyEntity[1])) + window.location.hash); }
        catch { options.invalid?.(root); }
        return true;
    };

    const page = (key, init, options = {}) => {
        const root = document.querySelector(options.root || '[data-page="' + key + '"]');
        if (!root) return null;
        if (window.ChimEditorRedirecting) return null;
        if (options.legacyRedirect && redirectLegacy(root, options.legacyRedirect)) return null;
        const controller = new AbortController();
        const ctx = Object.freeze({
            key, root, data: {...root.dataset}, signal: controller.signal,
            url: ChimUi.url.for(root), api: ChimUi.api, guard: ChimUi.guard,
            status: ChimUi.status, toast: ChimUi.toast, h: ChimUi.dom.h, escape: ChimUi.dom.escape,
        });
        const dispose = init(ctx);
        window.addEventListener('pagehide', event => {
            if (event.persisted) return;
            controller.abort();
            if (typeof dispose === 'function') dispose();
        });
        return ctx;
    };

    ChimUi.page = page;
})();
