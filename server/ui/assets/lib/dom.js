/**
 * ChimUi.dom: HTML escaping and a small DOM builder shared by the chim pages.
 * Classic script, no dependencies; the shells load it first of the ui/assets/lib files.
 */
(() => {
    'use strict';
    const ChimUi = window.ChimUi = window.ChimUi || {};

    const ENTITIES = {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'};
    // The pages' shared escape: null and undefined become '', everything else is stringified, and & < > " ' are replaced.
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ENTITIES[c]);

    /*
     * h(tag, attrs, ...children) builds an element. Every value enters as a text node or an attribute value, never as markup.
     * attrs: 'class' sets className, 'text' sets textContent, true writes an empty attribute, and false, null and undefined
     * (and an empty 'title') are skipped; anything else is written with setAttribute as a string.
     * children: nested arrays are flattened; null, undefined and false are skipped; Nodes are appended; other values become text.
     */
    const h = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        Object.entries(attrs).forEach(([key, value]) => {
            if (value === false || value === null || value === undefined || (key === 'title' && value === '')) return;
            if (key === 'class') node.className = value; else if (key === 'text') node.textContent = value; else node.setAttribute(key, value === true ? '' : String(value));
        });
        children.flat(Infinity).forEach(child => { if (child !== null && child !== undefined && child !== false) node.append(child instanceof Node ? child : String(child)); });
        return node;
    };

    const qs = (selector, scope = document) => scope.querySelector(selector);
    const qsa = (selector, scope = document) => [...scope.querySelectorAll(selector)];

    ChimUi.dom = Object.freeze({escape, h, el: h, qs, qsa});
    ChimUi.escape = escape;
    ChimUi.h = h;
})();
