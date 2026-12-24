/*
 * Compact help tip shared by Settings and Utilities. It shows the help text of the
 * control under the mouse, or of the control with keyboard focus, in a small box right beside that
 * control, so the player does not have to look down at the footer. Each page still decides which
 * text belongs to which control and keeps its footer line; the tip only repeats that text close to
 * the control. The tip is hidden from screen readers, because each control already announces its
 * help, and it never takes the mouse: clicks pass through it.
 *
 * The tip is placed on the page body rather than inside the window, because a window that is centred
 * with a CSS transform would move a fixed box with it. Its ID is the window's ID with "-help-tip"
 * added (for example #master-modal-help-tip), so a theme pack can still style each page's tip alone.
 *
 * Use: var tip = new ChimHelpTip(rootElement); tip.show(control, text); tip.hide();
 */
(function () {
    'use strict';

    // Space kept between the tip and its control, and between the tip and the window edge, in pixels.
    var GAP = 6;
    var EDGE = 8;

    // Creates the hidden tip for the window root. It is named after the window, so a theme pack can
    // style it under its own ID.
    function ChimHelpTip(root, allowOverlap) {
        this.allowOverlap = !!allowOverlap;
        this.root = root;
        this.anchor = null;
        this.moving = false;
        this.node = document.createElement('div');
        this.node.id = root.id + '-help-tip';
        this.node.className = 'chim-help-tip';
        this.node.setAttribute('aria-hidden', 'true');
        this.node.hidden = true;
        document.body.appendChild(this.node);
        var self = this;
        // Recheck when an opening animation, scroll or resize moves the control.
        root.addEventListener('animationstart', function (event) {
            if (event.target !== root) { return; }
            self.moving = true;
            self.node.style.visibility = 'hidden';
        });
        function finishAnimation(event) {
            if (event.target !== root) { return; }
            self.moving = false;
            self.place();
        }
        root.addEventListener('animationend', finishAnimation);
        root.addEventListener('animationcancel', finishAnimation);
        root.addEventListener('transitionend', function () { self.place(); });
        root.addEventListener('scroll', function () { self.place(); }, true);
        window.addEventListener('resize', function () { self.place(); });
        // A dialog that opens, or a re-render that removes the control, hides the tip without a mouse move.
        new MutationObserver(function (records) {
            if (self.node.hidden) { return; }
            var outside = records.some(function (record) { return record.target !== self.node; });
            if (outside) { self.place(); }
        }).observe(document.body, {
            subtree: true, childList: true, attributes: true, attributeFilter: ['hidden', 'class', 'open']
        });
    }

    // True when an open dialog that does not hold the control covers the page.
    function coveredByDialog(control) {
        var dialogs = document.querySelectorAll('[role="dialog"], [role="alertdialog"], dialog[open]');
        return Array.prototype.some.call(dialogs, function (dialog) {
            return !dialog.contains(control) && !dialog.hidden && dialog.getClientRects().length > 0;
        });
    }

    // Shows text beside control. Without a control or a text the tip is hidden instead.
    ChimHelpTip.prototype.show = function (control, text) {
        if (!control || !text || !control.getBoundingClientRect) {
            this.hide();
            return;
        }
        this.anchor = control;
        if (this.node.textContent !== text) {
            this.node.textContent = text;
        }
        this.node.hidden = false;
        this.place();
    };

    // Hides the tip and forgets its control.
    ChimHelpTip.prototype.hide = function () {
        this.anchor = null;
        this.node.hidden = true;
    };

    // Puts the tip beside its control wherever it fits without covering controls or progress. Keeps it inside the
    // window. A control that is no longer shown (scrolled out or hidden) hides the tip.
    ChimHelpTip.prototype.place = function () {
        if (!this.anchor || this.node.hidden || this.moving) {
            return;
        }
        if (!this.anchor.isConnected || coveredByDialog(this.anchor)) {
            this.hide();
            return;
        }
        var box = this.anchor.getBoundingClientRect();
        var scroller = this.anchor.closest('.modal-content');
        var bounds = (scroller || this.root).getBoundingClientRect();
        if (!box.width || !box.height || box.left < bounds.left || box.right > bounds.right ||
            box.top < bounds.top || box.bottom > bounds.bottom) {
            this.node.style.visibility = 'hidden';
            return;
        }
        var viewWidth = document.documentElement.clientWidth;
        var viewHeight = document.documentElement.clientHeight;
        this.node.style.left = EDGE + 'px';
        var tipWidth = this.node.offsetWidth;
        var tipHeight = this.node.offsetHeight;
        var left = box.left + Math.min(box.width, 240) / 2 - tipWidth / 2;
        left = Math.max(EDGE, Math.min(left, viewWidth - EDGE - tipWidth));
        var below = box.bottom + GAP;
        var above = box.top - GAP - tipHeight;
        var protectedElements = this.root.querySelectorAll(
            'button, input, select, h1, h2, h3, .menu-footer, .tool-progress, .tool-counts, .tool-status, .layout-label'
        );
        var fits = function (left, top) {
            if (left < EDGE || left + tipWidth > viewWidth - EDGE ||
                top < EDGE || top + tipHeight > viewHeight - EDGE) { return false; }
            return !Array.prototype.some.call(protectedElements, function (element) {
                var area = element.getBoundingClientRect();
                return area.width && area.height && left < area.right && left + tipWidth > area.left &&
                    top < area.bottom && top + tipHeight > area.top;
            });
        };
        var middle = box.top + (box.height - tipHeight) / 2;
        var position = [[left, below], [left, above], [box.right + GAP, middle], [box.left - GAP - tipWidth, middle]]
            .find(function (point) { return fits(point[0], point[1]); });
        // Dense Settings rows have no footer. Overlap neighbouring rows only as a last resort.
        if (!position && this.allowOverlap) {
            position = [left, below + tipHeight <= viewHeight - EDGE ? below : Math.max(EDGE, above)];
        }
        this.node.style.visibility = position ? '' : 'hidden';
        if (position) {
            this.node.style.left = Math.round(position[0]) + 'px';
            this.node.style.top = Math.round(position[1]) + 'px';
        }
    };

    window.ChimHelpTip = ChimHelpTip;
}());
