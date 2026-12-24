/**
 * ChimUi.url: page and API URL builders from the data-ui-base, data-api-base and data-api-root
 * attributes the templates already write on each page root.
 */
(() => {
    'use strict';
    const ChimUi = window.ChimUi = window.ChimUi || {};

    // Query values that are '', null or undefined are left out, so optional filters never appear as empty parameters.
    const query = (params = {}) => {
        const search = new URLSearchParams();
        Object.entries(params).forEach(([key, value]) => { if (value !== '' && value !== null && value !== undefined) search.set(key, String(value)); });
        return search.toString();
    };

    /*
     * for(root) binds the builders to one page root:
     * - ui(path, params): data-ui-base + path, plus '?' and the query when any parameter is left.
     *   ui('/', {section: 'control', tab: 'requests'}) gives '<ui-base>/?section=control&tab=requests'.
     * - edit(path): data-api-base + path. On most pages data-api-base is /api/v1/edit; Locations and Action Catalog append a sub-path.
     * - root(path): data-api-root + path (the API root, for routes outside /edit).
     */
    const bind = root => {
        const data = root?.dataset || {};
        return Object.freeze({
            ui: (path = '/', params = {}) => {
                const search = query(params);
                return (data.uiBase || '') + path + (search ? '?' + search : '');
            },
            edit: (path = '') => (data.apiBase || '') + path,
            root: (path = '') => (data.apiRoot || '') + path,
        });
    };

    ChimUi.url = Object.freeze({query, for: bind});
})();
