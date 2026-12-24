/*
 * Themed dropdown list shared by every page with a <select>. The game's web view draws the open list of
 * a native select as a plain white system list that ignores the page styles, so this script opens its
 * own list instead. The <select> stays in the page and keeps its ID, value and change events, so page
 * scripts and the plugin read it as before; only the open list is replaced.
 *
 * The list is placed on the page body, because a window centred with a CSS transform would move a fixed
 * box with it. It opens below the select, or above it when there is more room there. Mouse, keyboard
 * (arrows, Home, End, Enter, Space, Escape, Tab, typing a name) and the controller (through controller.js)
 * all work. The character creator keeps its own list. A theme pack styles .chim-dropdown and
 * .chim-dropdown-option.
 *
 * Because the list sits on the body, it would only see the page-wide theme colours. A theme may give one
 * window its own palette (Parchment's light CHIM menu, for one), so the list takes the theme colours its
 * select sees, and a solid fill and hover made from them, so it always matches the window it opened from.
 */
(function () {
    'use strict';

    // Space kept between the list and its select, and between the list and the screen edge, in pixels.
    var GAP = 2;
    var EDGE = 8;
    var MAX_HEIGHT = 320;

    var list = null;
    var owner = null;
    var typed = '';
    var typedAt = 0;

    // Theme colours and faces the list copies from its select (see the note above).
    var THEME_TOKENS = ['--chim-text', '--chim-text-strong', '--chim-text-dim', '--chim-accent', '--chim-frame',
        '--chim-frame-bright', '--chim-primary-fill', '--chim-focus', '--chim-focus-halo', '--chim-font-control',
        '--chim-font-body', '--chim-font-display'];

    // A themed scrollbar for long lists. It goes first in the head, so the theme and pack stylesheets still win.
    var scrollbarStyle = document.createElement('style');
    scrollbarStyle.textContent = '.chim-dropdown::-webkit-scrollbar{width:8px}' +
        '.chim-dropdown::-webkit-scrollbar-track{background:transparent}' +
        '.chim-dropdown::-webkit-scrollbar-thumb{background:var(--chim-frame);border-radius:4px}' +
        '.chim-dropdown::-webkit-scrollbar-thumb:hover{background:var(--chim-accent)}';
    document.head.insertBefore(scrollbarStyle, document.head.firstChild);

    // Reads a CSS colour as [r, g, b, a] through the list's computed style; null when it is not a plain colour.
    function readColour(value) {
        list.style.color = '';
        list.style.color = value;
        // A value the browser refuses (a gradient, say) leaves the inline colour empty.
        var match = value && list.style.color ? /rgba?\(([^)]+)\)/.exec(window.getComputedStyle(list).color) : null;
        if (!match) { return null; }
        var parts = match[1].split(',').map(Number);
        return [parts[0], parts[1], parts[2], parts.length > 3 ? parts[3] : 1];
    }

    // Lays colour "top" over the solid colour "bottom" and returns the solid result.
    function blend(top, bottom) {
        return [0, 1, 2].map(function (i) { return Math.round(top[i] * top[3] + bottom[i] * (1 - top[3])); }).concat(1);
    }

    // Writes a solid colour as CSS rgb().
    function rgb(colour) {
        return 'rgb(' + colour.slice(0, 3).join(', ') + ')';
    }

    // Gives the list the theme colours of the window its select is in, with a solid fill (the window surface
    // over the option fill) and a hover tint of the text colour, so options stay readable in light themes too.
    function applyTheme(style) {
        THEME_TOKENS.forEach(function (name) {
            var value = style.getPropertyValue(name).trim();
            if (value) { list.style.setProperty(name, value); }
        });
        var surface = readColour(style.getPropertyValue('--chim-surface').trim());
        var base = readColour(style.getPropertyValue('--chim-option-fill').trim()) || [21, 22, 26, 1];
        var text = readColour(style.getPropertyValue('--chim-text').trim());
        list.style.color = '';
        if (!surface) { return; }
        var fill = blend(surface, blend(base, [0, 0, 0, 1]));
        list.style.setProperty('--chim-option-fill', rgb(fill));
        if (text) {
            list.style.setProperty('--chim-surface-raised-hover', rgb(blend([text[0], text[1], text[2], 0.16], fill)));
        }
    }

    function themed(select) {
        return select && select.tagName === 'SELECT' && !select.disabled && !select.multiple && !(select.size > 1) &&
            !select.closest('#creator-panel');
    }

    function close(refocus) {
        if (!list) { return; }
        var select = owner;
        list.parentNode.removeChild(list);
        list = null;
        owner = null;
        select.setAttribute('aria-expanded', 'false');
        if (refocus && select.isConnected) { select.focus(); }
    }

    // The page may disable, remove or refill the select while its list is open; then the pick is dropped.
    function choose(select, option, index) {
        close(true);
        if (!select.isConnected || select.disabled || select.options[index] !== option || select.selectedIndex === index) { return; }
        select.selectedIndex = index;
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function addOption(select, option, index) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'chim-dropdown-option';
        button.setAttribute('role', 'option');
        button.setAttribute('aria-selected', index === select.selectedIndex ? 'true' : 'false');
        button.textContent = option.label || option.text;
        button.disabled = option.disabled || (option.parentNode.tagName === 'OPTGROUP' && option.parentNode.disabled);
        // The list is outside the window, so page handlers would read the click as one outside it.
        button.addEventListener('click', function (event) {
            event.stopPropagation();
            choose(select, option, index);
        });
        list.appendChild(button);
        return button;
    }

    // Sizes the list to the select and keeps it on screen, flipping it above the select when needed.
    function place(select) {
        var box = select.getBoundingClientRect();
        var below = window.innerHeight - box.bottom - GAP - EDGE;
        var above = box.top - GAP - EDGE;
        var up = below < Math.min(MAX_HEIGHT, list.scrollHeight) && above > below;
        var room = Math.max(80, Math.min(MAX_HEIGHT, up ? above : below));
        list.style.maxHeight = room + 'px';
        list.style.minWidth = box.width + 'px';
        list.style.maxWidth = Math.max(box.width, window.innerWidth - 2 * EDGE) + 'px';
        var left = Math.min(box.left, window.innerWidth - list.offsetWidth - EDGE);
        list.style.left = Math.max(EDGE, left) + 'px';
        list.style.top = (up ? box.top - GAP - list.offsetHeight : box.bottom + GAP) + 'px';
    }

    function open(select) {
        close(false);
        owner = select;
        list = document.createElement('div');
        list.className = 'chim-dropdown';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-modal', 'true');
        if (select.id) { list.id = select.id + '-dropdown'; }
        var label = select.getAttribute('aria-label') || (select.labels && select.labels[0] && select.labels[0].textContent);
        if (label) { list.setAttribute('aria-label', label.trim()); }
        var style = window.getComputedStyle(select);
        list.style.fontFamily = style.fontFamily;
        list.style.fontSize = style.fontSize;

        var current = null;
        var group = null;
        for (var i = 0; i < select.options.length; i++) {
            var option = select.options[i];
            if (option.hidden) { continue; }
            var parent = option.parentNode;
            if (parent.tagName === 'OPTGROUP' && parent !== group) {
                group = parent;
                var heading = document.createElement('div');
                heading.className = 'chim-dropdown-group';
                heading.textContent = parent.label;
                list.appendChild(heading);
            }
            var button = addOption(select, option, i);
            if (i === select.selectedIndex) { current = button; }
        }
        document.body.appendChild(list);
        applyTheme(style);
        select.setAttribute('aria-expanded', 'true');
        place(select);

        var first = current && !current.disabled ? current : list.querySelector('.chim-dropdown-option:not(:disabled)');
        if (first) {
            first.focus();
            list.scrollTop = Math.max(0, first.offsetTop - (list.clientHeight - first.offsetHeight) / 2);
        }
    }

    function step(delta, toEnd, key) {
        var buttons = Array.prototype.slice.call(list.querySelectorAll('.chim-dropdown-option:not(:disabled)'));
        if (!buttons.length) { return; }
        var at = buttons.indexOf(document.activeElement);
        var next;
        if (key) {
            var now = Date.now();
            typed = (now - typedAt < 750 ? typed : '') + key.toLowerCase();
            typedAt = now;
            next = -1;
            for (var i = 0; i < buttons.length && next < 0; i++) {
                if (buttons[i].textContent.toLowerCase().indexOf(typed) === 0) { next = i; }
            }
            if (next < 0) { return; }
        } else if (toEnd) {
            next = delta < 0 ? 0 : buttons.length - 1;
        } else {
            next = Math.max(0, Math.min(buttons.length - 1, at + delta));
        }
        buttons[next].focus();
        buttons[next].scrollIntoView({ block: 'nearest' });
    }

    // Stops the native list: the game draws it as a white system list.
    document.addEventListener('mousedown', function (event) {
        if (themed(event.target) && event.button === 0) {
            event.preventDefault();
            event.target.focus();
        }
    }, true);

    // The click opens the themed list, also when the controller's confirm button sends it.
    document.addEventListener('click', function (event) {
        var select = event.target;
        if (!themed(select)) { return; }
        event.preventDefault();
        if (owner === select) {
            close(true);
        } else {
            open(select);
        }
    }, true);

    // The game's web view does not always name a key, so the pages also read keyCode; so does this list.
    var KEY_CODES = { 9: 'Tab', 13: 'Enter', 27: 'Escape', 32: ' ', 33: 'PageUp', 34: 'PageDown', 35: 'End', 36: 'Home',
        38: 'ArrowUp', 40: 'ArrowDown', 115: 'F4' };

    function keyName(event) {
        return KEY_CODES[event.keyCode] || event.key;
    }

    // Captured on the window, so the page's own Escape (close the window) waits until the list is shut.
    window.addEventListener('keydown', function (event) {
        var key = keyName(event);
        if (list) {
            switch (key) {
            case 'Escape':
                close(true);
                break;
            case 'Tab':
                close(true);
                return;
            case 'ArrowDown':
                step(1, false);
                break;
            case 'ArrowUp':
                step(-1, false);
                break;
            case 'Home':
            case 'PageUp':
                step(-1, true);
                break;
            case 'End':
            case 'PageDown':
                step(1, true);
                break;
            default:
                if (!key || key.length !== 1 || key === ' ' || event.ctrlKey || event.altKey || event.metaKey) {
                    return;
                }
                step(0, false, key);
            }
            event.preventDefault();
            event.stopPropagation();
            return;
        }
        var select = event.target;
        if (!themed(select)) { return; }
        var opens = key === 'Enter' || key === ' ' || key === 'F4' ||
            (event.altKey && (key === 'ArrowDown' || key === 'ArrowUp'));
        if (opens) {
            event.preventDefault();
            event.stopPropagation();
            open(select);
        }
    }, true);

    // A press outside the list, a scroll that moves its select or a resize closes it without a change.
    document.addEventListener('mousedown', function (event) {
        if (list && !list.contains(event.target) && event.target !== owner) { close(false); }
    }, true);
    document.addEventListener('scroll', function (event) {
        var target = event.target;
        if (list && target !== list && (target === document || (target.contains && target.contains(owner)))) { close(false); }
    }, true);
    window.addEventListener('resize', function () { close(false); });
    window.addEventListener('blur', function () { close(false); });
    document.addEventListener('focusin', function (event) {
        if (list && !list.contains(event.target) && event.target !== owner) { close(false); }
    });

    window.chimDropdown = { close: close };
}());
