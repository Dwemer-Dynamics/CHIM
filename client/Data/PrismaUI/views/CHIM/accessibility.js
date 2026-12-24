// The host supplies speech through the player's reader. Keep ordinary live regions on other hosts.
(function () {
    'use strict';
    var reader = window.magelight && window.magelight.a11y;
    var enabled = reader && typeof reader.announce === 'function';
    var last = Object.create(null);
    var lastLineAt = 0;
    if (enabled) {
        // Announce just the new message, never the transcript, timestamps or delete controls.
        document.querySelectorAll('[data-chim-announce]').forEach(function (node) {
            node.setAttribute('aria-live', 'off');
            node.setAttribute('role', 'region');
        });
    }

    // One receipt per channel. A refresh of the same selection should not interrupt speech.
    window.chimAnnounce = function (channel, receipt, text, urgent) {
        if (!enabled) { return; }
        // Repeated dialogue may be intentional later in the same game.
        if (last[channel] === receipt && (channel !== 'dialogue' || Date.now() - lastLineAt < 1000)) { return; }
        if (channel === 'dialogue') { lastLineAt = Date.now(); }
        last[channel] = receipt;
        if (text) {
            // A reader disconnect must never interrupt the window's normal state update.
            try { reader.announce(text.slice(0, 1000), {assertive: !!urgent}); } catch (_) { return; }
        }
    };

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Tab' || (event.key && event.key.indexOf('Arrow') === 0)) {
            document.body.classList.add('chim-keyboard');
        }
    }, true);
    document.addEventListener('mousedown', function () {
        document.body.classList.remove('chim-keyboard');
    }, true);
}());
