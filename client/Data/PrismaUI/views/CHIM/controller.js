// Keep ordinary keyboard and cursor input until the host's directional helper is attached.
(function () {
    'use strict';
    var pad = window.magelight && window.magelight.gamepad;
    if (!pad || typeof pad.attachNavigation !== 'function') { return; }

    // Settings can replace the current list or open a dialog without reloading the page.
    function activeRoot() {
        // An open dropdown list (dropdown.js) sits on the page body above every window.
        var dropdown = document.querySelector('.chim-dropdown');
        if (dropdown) { return dropdown; }
        // The Chat profile dialog is a sibling of the main chat window.
        var profile = document.getElementById('profile-panel');
        if (profile && profile.getClientRects().length) { return profile; }
        var dialogs = document.querySelectorAll('[role="alertdialog"], [aria-modal="true"]');
        var root = document.body;
        for (var i = 0; i < dialogs.length; i++) {
            if (dialogs[i].getClientRects().length) {
                root = dialogs[i];
                break;
            }
        }
        return root;
    }

    function controls() {
        return activeRoot().querySelectorAll('button, input, select, textarea, a[href], [tabindex], [role="tab"]');
    }

    pad.attachNavigation({
        root: document.body,
        getCandidates: controls,
        initialFocus: function () {
            var keep = document.getElementById('unsaved-keep');
            if (keep && keep.getClientRects().length) { return keep; }
            var no = document.getElementById('mcm-confirm-no');
            if (no && no.getClientRects().length) { return no; }
            return document.getElementById('chim-chat-button') || document.activeElement;
        },
        onAction: function (event) {
            // The host's shoulder shortcuts otherwise search the entire page for tabs behind a dialog.
            return (event.action === 'previousTab' || event.action === 'nextTab') && activeRoot() !== document.body;
        },
        onBack: function () {
            // Let the page unwind its current dialog before closing the window.
            (document.activeElement || document.body).dispatchEvent(new KeyboardEvent('keydown', {
                key: 'Escape', code: 'Escape', bubbles: true, cancelable: true
            }));
        }
    });
    window.chimPadReady = true;
}());
