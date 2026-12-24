/* The CHIM confirmation dialog: Buy/Cancel for a confirmed purchase, Give gold/Cancel for a payment,
   Submit/Resist for an arrest (the close control dismisses), Keep/Delete/Later for an archived save rollback,
   Allow/Cancel for an NPC action, Allow/Cancel for a typed narrator action or for a plugin's CHIM_API.Confirm question. Native code pushes the question and its kind in; the page sends back one answer per
   opening and stores, fetches and schedules nothing. */
(function () {
    'use strict';
    window.chimConfirmationVersion = 13;

    var NUMBER = /^[1-9][0-9]{0,19}$/;
    var MAX_JSON_LENGTH = 8192;
    var MAX_MESSAGE_LENGTH = 1024;
    // A click or key that was already on its way when the dialog appeared must not buy, give, submit,
    // resist, keep, delete or allow anything.
    var ARM_DELAY_MS = 400;

    var root = document.getElementById('chim-confirmation');
    var title = document.getElementById('confirmation-title');
    var message = document.getElementById('confirmation-message');
    var cancelButton = document.getElementById('confirmation-cancel');
    var acceptButton = document.getElementById('confirmation-accept');
    var giveButton = document.getElementById('confirmation-give');
    var submitButton = document.getElementById('confirmation-submit');
    var resistButton = document.getElementById('confirmation-resist');
    var keepButton = document.getElementById('confirmation-keep');
    var deleteButton = document.getElementById('confirmation-delete');
    var confirmButton = document.getElementById('confirmation-confirm');
    var allowButton = document.getElementById('confirmation-allow');
    var closeButton = document.getElementById('confirmation-close');

    // What each kind of question shows. Tab order: Cancel first, so the harmless answer is the
    // resting choice; then the effectful buttons in reading order; then the header's close control.
    // dismiss is what Cancel, Escape and the close control send; effectful answers wait for the arm delay.
    // cancelText names the Cancel button; a rollback calls it Later, because a dismissed rollback stays
    // pending on the server and can still be answered on the Control Panel. hideCancel drops Cancel; the close
    // control and Escape still dismiss.
    var KINDS = {
        purchase: {
            title: 'Confirm Purchase',
            closeLabel: 'Cancel Purchase',
            dismiss: 'cancel',
            shown: [acceptButton],
            controls: [cancelButton, acceptButton, closeButton],
            effectful: {buy: true}
        },
        payment: {
            title: 'Give Gold',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [giveButton],
            controls: [cancelButton, giveButton, closeButton],
            effectful: {give: true}
        },
        arrest: {
            title: 'Arrest',
            closeLabel: 'Cancel',
            dismiss: 'dismiss',
            hideCancel: true,
            shown: [submitButton, resistButton],
            controls: [submitButton, resistButton, closeButton],
            effectful: {submit: true, resist: true}
        },
        rollback: {
            title: 'Dragon Break Warning',
            closeLabel: 'Decide Later',
            cancelText: 'Decide Later',
            dismiss: 'dismiss',
            shown: [deleteButton, keepButton],
            controls: [cancelButton, deleteButton, keepButton, closeButton],
            effectful: {keep: true, 'delete': true}
        },
        rollbackDelete: {
            title: 'Delete History?',
            closeLabel: 'Cancel',
            dismiss: 'dismiss',
            shown: [deleteButton],
            controls: [cancelButton, deleteButton, closeButton],
            effectful: {confirmDelete: true}
        },
        action: {
            title: 'Allow Action?',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [confirmButton],
            controls: [cancelButton, confirmButton, closeButton],
            effectful: {confirm: true}
        },
        narrator: {
            title: 'Allow Action?',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [allowButton],
            controls: [cancelButton, allowButton, closeButton],
            effectful: {allow: true}
        },
        version: {
            title: 'Version Mismatch',
            closeLabel: 'Dismiss', cancelText: 'OK', dismiss: 'dismiss',
            shown: [], controls: [cancelButton, closeButton], effectful: {}
        },
        incompatible: {
            title: 'Incompatible Versions',
            closeLabel: 'Dismiss', cancelText: 'OK', dismiss: 'dismiss',
            shown: [], controls: [cancelButton, closeButton], effectful: {}
        },
        connection: {
            title: 'CHIM Connection Warning',
            closeLabel: 'Dismiss', cancelText: 'OK', dismiss: 'dismiss',
            shown: [], controls: [cancelButton, closeButton], effectful: {}
        },
        pluginIssues: {
            title: 'CHIM Plugin Warning',
            closeLabel: 'Dismiss', cancelText: 'OK', dismiss: 'dismiss',
            shown: [], controls: [cancelButton, closeButton], effectful: {}
        },
        plugin: {
            title: 'Allow Action?',
            closeLabel: 'Cancel',
            dismiss: 'cancel',
            shown: [allowButton],
            controls: [cancelButton, allowButton, closeButton],
            effectful: {allow: true}
        }
    };
    var ANSWER_BUTTONS = [acceptButton, giveButton, submitButton, resistButton, deleteButton, keepButton, confirmButton, allowButton];

    var opening = '', active = false, openedAt = 0, kind = KINDS.purchase;

    // Decimal receipts stay exact even beyond JavaScript's integer precision.
    function newer(left, right) {
        return left.length !== right.length ? left.length > right.length : left > right;
    }

    // Lower case without punctuation or spaces, to compare a message's first line with the title.
    function plain(text) {
        return text.toLowerCase().replace(/[^a-z0-9]+/g, '');
    }

    // Removes the question, so a closed dialog never keeps an earlier question on the page.
    function hide() {
        active = false;
        root.hidden = true;
        message.textContent = '';
    }

    // Shows only the buttons of nextKind and names the dialog for it. data-kind names the question
    // on the root, so a theme can style one kind apart from the others.
    function applyKind(nextKind, kindName) {
        kind = nextKind;
        root.setAttribute('data-kind', kindName);
        title.textContent = kind.title;
        closeButton.setAttribute('aria-label', kind.closeLabel);
        closeButton.title = kind.closeLabel + ' (Esc)';
        cancelButton.textContent = kind.cancelText || 'Cancel';
        cancelButton.hidden = kind.hideCancel === true;
        if (kind === KINDS.rollback || kind === KINDS.rollbackDelete) {
            deleteButton.textContent = kind === KINDS.rollback ? 'Delete History' : 'Delete';
        }
        ANSWER_BUTTONS.forEach(function (button) { button.hidden = kind.shown.indexOf(button) < 0; });
    }

    // Sends the one answer of this opening. The dialog is retired first, so a double click or a
    // second key press finds nothing to answer; native code checks the echoed opening and kind again.
    function answer(choice) {
        if (!active) { return; }
        if (kind.effectful[choice] === true && Date.now() - openedAt < ARM_DELAY_MS) { return; }
        var echoed = opening;
        hide();
        if (typeof window.chimConfirmationAnswer === 'function') {
            window.chimConfirmationAnswer(JSON.stringify({opening: echoed, answer: choice}));
        }
    }

    // Native state entry point: {"opening", "status": "open" | "closed", "kind": "purchase" |
    // "payment" | "arrest" | "rollback" | "rollbackDelete" | "action" | "narrator" | "plugin" | "version" | "incompatible" | "pluginIssues" | "connection", "message"}. Only a newer opening can show the dialog, and only the current one can
    // close it. A state without a known kind shows nothing.
    window.chimConfirmationSetState = function (json) {
        var state;
        if (typeof json !== 'string' || json.length > MAX_JSON_LENGTH) { return; }
        try { state = JSON.parse(json); } catch (error) { return; }
        if (!state || typeof state.opening !== 'string' || !NUMBER.test(state.opening)) { return; }
        if (state.status === 'closed') {
            if (state.opening === opening) { hide(); }
            return;
        }
        if (state.status !== 'open' || !newer(state.opening, opening)
            || !Object.prototype.hasOwnProperty.call(KINDS, state.kind)
            || typeof state.message !== 'string' || state.message.length === 0
            || state.message.length > MAX_MESSAGE_LENGTH) { return; }
        opening = state.opening;
        applyKind(KINDS[state.kind], state.kind);
        // Keep the action or count prominent and all supplied names as plain text.
        if (state.kind === 'connection' || state.kind === 'version' || state.kind === 'incompatible' || state.kind === 'pluginIssues' ||
            kind === KINDS.rollback || kind === KINDS.rollbackDelete) {
            var lead = document.createElement('strong');
            lead.textContent = state.message.split('\n', 1)[0];
            var rest = state.message.slice(lead.textContent.length);
            message.textContent = '';
            // A first line that only repeats the title is dropped rather than shown twice.
            if (plain(lead.textContent) === plain(kind.title) && rest.trim() !== '') {
                message.textContent = rest.replace(/^\s+/, '');
            } else {
                message.appendChild(lead);
                message.appendChild(document.createTextNode(rest));
            }
        } else {
            message.textContent = state.message;
        }
        root.hidden = false;
        active = true;
        openedAt = Date.now();
        // An arrest has no Cancel button, so its close control is the resting choice.
        (kind.hideCancel ? closeButton : cancelButton).focus();
        // The safe button receives focus. Read the question too, once per accepted opening.
        var reader = window.magelight && window.magelight.a11y;
        if (reader && typeof reader.announce === 'function') {
            reader.announce(state.message, {assertive: true});
        }
    };

    // Cancel and the close control send the harmless answer of the open kind.
    cancelButton.addEventListener('click', function () { answer(kind.dismiss); });
    closeButton.addEventListener('click', function () { answer(kind.dismiss); });
    acceptButton.addEventListener('click', function () { answer('buy'); });
    giveButton.addEventListener('click', function () { answer('give'); });
    submitButton.addEventListener('click', function () { answer('submit'); });
    resistButton.addEventListener('click', function () { answer('resist'); });
    keepButton.addEventListener('click', function () { answer('keep'); });
    deleteButton.addEventListener('click', function () { answer(kind === KINDS.rollbackDelete ? 'confirmDelete' : 'delete'); });
    confirmButton.addEventListener('click', function () { answer('confirm'); });
    allowButton.addEventListener('click', function () { answer('allow'); });

    // A click beside the panel must not take the keyboard away from the buttons.
    root.addEventListener('mousedown', function (event) {
        if (kind.controls.indexOf(event.target) < 0) { event.preventDefault(); }
    });

    // Escape always sends the harmless answer. Tab and the arrow keys stay inside the shown
    // controls; Enter and Space press the focused one, which is Cancel unless the player moved.
    document.addEventListener('keydown', function (event) {
        if (!active) { return; }
        var key = event.key;
        if (key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            answer(kind.dismiss);
            return;
        }
        var step = key === 'Tab' ? (event.shiftKey ? -1 : 1)
            : (key === 'ArrowRight' || key === 'ArrowDown') ? 1
            : (key === 'ArrowLeft' || key === 'ArrowUp') ? -1 : 0;
        if (step === 0) { return; }
        event.preventDefault();
        var controls = kind.controls;
        var index = controls.indexOf(document.activeElement);
        var next = index < 0 ? 0 : (index + step + controls.length) % controls.length;
        controls[next].focus();
    });
}());
