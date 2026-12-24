// Accept only the host's own bounded CHIM texture slots. An unavailable texture falls back to the gallery.
(function () {
    'use strict';
    window.chimPortrait = function (image, url, fallback) {
        var host = window.__MAGELIGHT__;
        var root = host && typeof host.runtimeUrl === 'string' ? host.runtimeUrl + 'images/' : '';
        if (root && typeof url === 'string' && url.indexOf(root) === 0 &&
            /^CHIM\.portrait[0-7]\.imgsrc$/.test(url.slice(root.length))) {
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
