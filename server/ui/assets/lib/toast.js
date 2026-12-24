/**
 * ChimUi.status and ChimUi.toast: the two ways chim pages report progress.
 * - status(node, text, kind): writes a status line in place. kind 'error' makes it role="alert", anything else role="status".
 * - toast(text, {scope, duration}): the donor showToast() used by the library pages. It fills #toast .message inside scope
 *   (default: the document), adds 'show', and removes it after duration milliseconds (default 5000). A newer toast restarts
 *   the timer. It does nothing when the page has no #toast.
 */
(() => {
    'use strict';
    const ChimUi = window.ChimUi = window.ChimUi || {};

    const status = (node, text, kind = 'status') => {
        if (!node) return node;
        node.setAttribute('role', kind === 'error' ? 'alert' : 'status');
        node.textContent = text;
        return node;
    };

    const timers = new WeakMap();
    const toast = (text, {scope = document, duration = 5000} = {}) => {
        const box = scope.querySelector('#toast');
        if (!box) return;
        box.querySelector('.message').textContent = text;
        box.classList.add('show');
        clearTimeout(timers.get(box));
        timers.set(box, setTimeout(() => box.classList.remove('show'), duration));
    };

    ChimUi.status = status;
    ChimUi.toast = toast;
})();
