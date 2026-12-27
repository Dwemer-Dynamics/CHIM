// Accept only the host's own bounded CHIM texture slots. An unavailable texture falls back to the gallery.
(function () {
    'use strict';
    window.chimPortrait = function (image, url, fallback) {
        var host = window.__MAGELIGHT__;
        var root = host && typeof host.runtimeUrl === 'string' ? host.runtimeUrl + 'images/' : '';
        if (root && typeof url === 'string' && url.indexOf(root) === 0 &&
            /^CHIM\.portrait[0-7]\.imgsrc$/.test(url.slice(root.length))) {
            // The local texture is always the headshot. Use it if the selected server portrait is unavailable.
            if (fallback && /\?npc_portrait=1$/.test(fallback)) {
                image.onerror = function () {
                    image.onerror = null;
                    image.src = url;
                };
                image.src = fallback;
                return;
            }
            image.onerror = function () {
                image.onerror = null;
                if (fallback) { image.src = fallback; } else { image.remove(); }
            };
            image.src = url;
        } else if (fallback) {
            image.src = fallback;
        }
    };
}());
