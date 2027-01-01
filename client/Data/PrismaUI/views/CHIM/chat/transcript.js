// CHIM public context, player portraits, vanilla dialogue and deletion of displayed lines.
'use strict';

window.ChimChat.createTranscript = function (session, {
    chat, parse, sendCommand, showStatus, isNewerOpening, CONTEXT_PATTERN, clearSendWarning,
    historyChanged, deleteSelector, bindTileSelector, showTileChoice, closeTileMenu
}) {
    // Oldest lines are removed beyond this many, so the page never grows without limit.
    var MAX_LINES = 100;
    var log = document.getElementById('chat-log');
    var logEmpty = document.getElementById('focus-chatbox-story-empty');
    var logNewButton = document.getElementById('focus-chatbox-story-new');
    // Delete Events: the count chosen, the button, and the group that is marked busy while a delete runs.
    var deleteGroup = document.querySelector('.chat-delete-events');
    var deleteButton = document.getElementById('chat-delete-events');
    var DELETE_COUNTS = ['5', '10', '20', '50', '100'];
    var DELETE_LABEL = 'Delete';
    // A delete, of the chosen count or of one line, asks for a second press within this time.
    var DELETE_CONFIRM_MS = 4000;
    // With no answer after this long the controls take presses again; the plugin still refuses a second
    // delete while the first runs.
    var DELETE_WAIT_MS = 30000;
    var deleteCount = '5';
    var deleteArmTimer = 0;
    // The delete waiting for its answer: {request, row (the line, for a line delete), timer}, or null.
    var deletePending = null;
    var deleteRequest = 0;
    var chatLogSlot = document.getElementById('chat-log-slot');
    // The Recent Context panel and the idle viewer it lives in while the chat is closed.
    var context = document.getElementById('chim-chatbox');
    var contextViewer = document.getElementById('chim-chatbox-viewer');
    var contextToggle = document.getElementById('focus-chatbox-context-toggle');
    // Minimised only for this page load and only while focused, as in the original; never stored.
    var contextCollapsed = false;
    // Newest accepted public context; older lines and resets are no longer shown.
    var contextToken = '0';
    var vanillaButton = document.getElementById('chat-vanilla-dialogue');
    var vanillaStateChip = document.getElementById('chat-vanilla-dialogue-state');
    // The per-save Vanilla Dialogue switch as the plugin reported it; null while unknown or while a change waits.
    var vanillaEnabled = null;
    var thoughtsButton = document.getElementById('chat-private-thoughts');
    var thoughtsStateChip = document.getElementById('chat-private-thoughts-state');
    var THOUGHTS_STORAGE_KEY = 'chim:chat:show-private-thoughts';
    var thoughtsVisible = true;
    try {
        if (localStorage.getItem(THOUGHTS_STORAGE_KEY) === '0') {
            thoughtsVisible = false;
        }
    } catch (error) { /* Storage may be disabled. */ }
    var playerPortrait = '';

    // Applies the local visibility preference for private thought subtext across both focused and idle Recent Context.
    function applyThoughtsVisibility(visible) {
        thoughtsVisible = !!visible;
        context.classList.toggle('thoughts-hidden', !thoughtsVisible);
        if (!thoughtsButton || !thoughtsStateChip) {
            return;
        }
        var description = thoughtsVisible
            ? 'On. Private NPC thoughts show as subtle subtext under NPC lines.'
            : 'Off. Private NPC thoughts stay hidden in Recent Context.';
        thoughtsStateChip.textContent = thoughtsVisible ? 'On' : 'Off';
        thoughtsButton.className = 'focus-btn focus-btn-capture ' + (thoughtsVisible ? 'is-on' : 'is-off');
        thoughtsButton.setAttribute('aria-pressed', String(thoughtsVisible));
        thoughtsButton.title = 'Private Thoughts. ' + description;
        thoughtsButton.setAttribute('aria-label', 'Private Thoughts. ' + description);
    }

    // Attaches or updates the subtle unspoken thought subtext outside .story-entry-text so line matching stays exact.
    function attachThoughtElement(row, thoughtText) {
        if (!row || !row.classList.contains('npc') || typeof thoughtText !== 'string') {
            return false;
        }
        var clean = thoughtText.trim();
        if (!clean) {
            return false;
        }
        var block = row.querySelector('.story-entry-thought');
        if (!block) {
            block = document.createElement('div');
            block.className = 'story-entry-thought';
            var icon = document.createElement('span');
            icon.className = 'story-entry-thought-icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = '\u{1F4AD}';
            var text = document.createElement('span');
            text.className = 'story-entry-thought-text';
            block.appendChild(icon);
            block.appendChild(text);
            row.appendChild(block);
        }
        block.title = clean;
        block.querySelector('.story-entry-thought-text').textContent = clean;
        return true;
    }

    // Native owns the Vanilla Dialogue value, so anything but a boolean leaves the button pending and disabled.
    function showVanillaDialogue(enabled) {
        vanillaEnabled = enabled === true || enabled === false ? enabled : null;
        var pending = vanillaEnabled === null;
        // Wait for the confirmed setting. Both views share these bounded transcript rows.
        if (!pending) {
            log.querySelectorAll('.vanilla').forEach(function (row) { row.hidden = !vanillaEnabled; });
            logEmpty.hidden = !!log.querySelector('.story-entry:not([hidden])');
            scrollLogToBottom();
        }
        var description = 'Waiting for the current setting.';
        if (vanillaEnabled === true) {
            description = 'On. Game dialogue and NPC chatter show in chat, and the AI uses them.';
        } else if (vanillaEnabled === false) {
            description = 'Off. Game dialogue and NPC chatter stay out of chat and the AI.';
        }
        var chipText = '';
        var stateClass = 'is-pending';
        if (vanillaEnabled === true) {
            chipText = 'On';
            stateClass = 'is-on';
        } else if (vanillaEnabled === false) {
            chipText = 'Off';
            stateClass = 'is-off';
        }
        vanillaStateChip.textContent = chipText;
        vanillaButton.className = 'focus-btn focus-btn-capture ' + stateClass;
        // 'mixed' is the honest ARIA value while the value in use is unknown.
        vanillaButton.setAttribute('aria-pressed', pending ? 'mixed' : String(vanillaEnabled));
        vanillaButton.disabled = pending;
        vanillaButton.title = 'Vanilla Dialogue. ' + description;
        vanillaButton.setAttribute('aria-label', 'Vanilla Dialogue. ' + description);
    }

    // Asks the plugin for the other value and waits, disabled, for the value it then uses; nothing is assumed.
    function toggleVanillaDialogue() {
        if (vanillaEnabled === null) {
            return;
        }
        var wanted = !vanillaEnabled;
        showVanillaDialogue(null);
        var result = sendCommand({action: 'vanillaDialogue', enabled: wanted, opening: session.opening});
        if (result !== 'sent') {
            showVanillaDialogue(!wanted);
            showStatus(result === 'missing' ? 'The chat is not connected to the game.' : 'Vanilla Dialogue did not reach CHIM. Press it again to retry.');
        }
    }

    // Puts the Recent Context in the focused window or back in the idle viewer. The viewer always shows
    // it whole; the minimised state applies only while focused, as in the original chatbox.
    function setContextPlacement(focused) {
        var destination = focused ? chatLogSlot : contextViewer;
        if (context.parentElement !== destination) {
            destination.appendChild(context);
        }
        contextViewer.classList.toggle('context-attached', focused);
        applyContextCollapsed(focused && contextCollapsed);
        scrollLogToBottom();
    }

    // Shows the Recent Context minimised to its header, or whole, and labels its toggle to match.
    function applyContextCollapsed(collapsed) {
        context.classList.toggle('collapsed', collapsed);
        contextToggle.textContent = collapsed ? '+' : '\u2212';
        contextToggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        contextToggle.title = collapsed ? 'Expand recent context' : 'Minimise recent context';
    }

    // Shows the newest line and drops the Jump To Latest button, which only points there.
    function scrollLogToBottom() {
        log.scrollTop = log.scrollHeight;
        log.classList.toggle('has-older', log.scrollTop > 0);
        logNewButton.hidden = true;
    }

    // Puts Delete back to its first press, and every armed line delete too; nothing is sent.
    function disarmDeleteEvents() {
        clearTimeout(deleteArmTimer);
        deleteArmTimer = 0;
        deleteButton.classList.remove('is-confirming');
        deleteButton.textContent = DELETE_LABEL;
        Array.prototype.forEach.call(log.querySelectorAll('.story-entry-delete.confirm-delete'), disarmLineDelete);
    }

    // Puts one line's delete button back to its first press.
    function disarmLineDelete(button) {
        clearTimeout(button.armTimer);
        button.classList.remove('confirm-delete');
        button.title = 'Delete this line';
    }

    // Marks the delete controls busy, or free again, while a delete waits for its answer.
    function setDeleteBusy(busy) {
        deleteGroup.setAttribute('aria-busy', busy ? 'true' : 'false');
        deleteButton.disabled = busy;
        deleteSelector.toggle.disabled = busy;
        if (busy) {
            closeTileMenu(deleteSelector, false);
        }
    }

    // Sends one delete and waits for its answer. Returns false, saying why, when it could not be sent.
    function sendDelete(command, row) {
        if (deletePending) {
            showStatus('The last delete is still waiting for the server.');
            return false;
        }
        deleteRequest++;
        command.token = session.draftToken;
        command.opening = session.opening;
        command.request = String(deleteRequest);
        var sent = sendCommand(command);
        if (sent !== 'sent') {
            showStatus(sent === 'missing' ? 'Deleting needs the game.' : 'The delete could not be sent. Try again.');
            return false;
        }
        // The controls can time out before the answer arrives, even on a retry of the same row.
        if (row) {
            if (!row.deleteRequests) row.deleteRequests = new Set();
            row.deleteRequests.add(command.request);
        }
        deletePending = {request: command.request, row: row, timer: setTimeout(endDeleteWait, DELETE_WAIT_MS)};
        setDeleteBusy(true);
        return true;
    }

    // Frees the delete controls once the answer came, or after DELETE_WAIT_MS without one.
    function endDeleteWait() {
        if (!deletePending) {
            return;
        }
        clearTimeout(deletePending.timer);
        if (deletePending.row && deletePending.row.parentNode) {
            deletePending.row.querySelector('.story-entry-delete').disabled = false;
        }
        deletePending = null;
        setDeleteBusy(false);
    }

    // Text of a shown line, compared without surrounding spaces as the plugin compares it.
    function lineText(row) {
        var text = row.querySelector('.story-entry-text');
        return text ? text.textContent.trim() : '';
    }

    // A Recent Context line's delete button. The first press only arms it; a second press within
    // DELETE_CONFIRM_MS asks the plugin to delete that line from this game's saved history.
    function createLineDeleteButton(row) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'story-entry-delete';
        button.textContent = '\u00d7';
        button.title = 'Delete this line';
        button.setAttribute('aria-label', 'Delete this line');
        button.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            if (button.disabled) {
                return;
            }
            if (!button.classList.contains('confirm-delete')) {
                disarmDeleteEvents();
                button.classList.add('confirm-delete');
                button.title = 'Press × again to delete this line';
                button.armTimer = setTimeout(function () { disarmLineDelete(button); }, DELETE_CONFIRM_MS);
                showStatus('Press × again to delete this line.');
                return;
            }
            disarmLineDelete(button);
            if (sendDelete({action: 'deleteLine', kind: row.dataset.kind, text: lineText(row), lineKey: row.dataset.lineKey}, row)) {
                button.disabled = true;
            }
        });
        return button;
    }

    // Takes the newest shown line of this kind and text out of the Recent Context, if there is one.
    function removeShownLine(kind, text) {
        var wanted = String(text).trim();
        for (var row = log.lastElementChild; row; row = row.previousElementSibling) {
            if (row.dataset.kind === kind && lineText(row) === wanted) {
                removeRow(row);
                return;
            }
        }
    }

    // Hidden vanilla lines do not count towards the empty state.
    function removeRow(row) {
        log.removeChild(row);
        historyChanged();
        logEmpty.hidden = !!log.querySelector('.story-entry:not([hidden])');
    }

    // The single answer to a delete. Deleted lines leave the Recent Context even when the window was closed
    // and opened again meanwhile; the plugin has already added its message there as a system line.
    window.chimChatDeleteResult = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || typeof data.request !== 'string' || !Array.isArray(data.deleted)) {
            return;
        }
        // Only the original row can accept this answer. A load or an eviction drops its requests too.
        var pendingRow = null;
        if (data.mode === 'line') {
            for (var row = log.lastElementChild; row; row = row.previousElementSibling) {
                if (row.deleteRequests && row.deleteRequests.delete(data.request)) {
                    pendingRow = row;
                    break;
                }
            }
        }
        data.deleted.forEach(function (line) {
            if (!line || (line.kind !== 'player' && line.kind !== 'npc') || typeof line.text !== 'string') {
                return;
            }
            // A late answer must never remove a different copy of the same words.
            if (data.mode === 'line') {
                if (pendingRow && pendingRow.parentNode) removeRow(pendingRow);
                return;
            }
            removeShownLine(line.kind, line.text);
        });
        if (deletePending && deletePending.request === data.request) {
            endDeleteWait();
        }
    };

    // Append the speaker and dialogue as text, never HTML. The idle viewer follows the newest
    // line; when focused, a player who scrolled up keeps their place and gets the Jump To Latest button.
    window.chimChatAddLine = function (json) {
        var line = parse(json);
        if (!line || typeof line.text !== 'string') {
            return;
        }
        // A line of a game that ended before the last clear arrived late: it is not shown.
        if (typeof line.context !== 'string' || !CONTEXT_PATTERN.test(line.context) || isNewerOpening(contextToken, line.context)) {
            return;
        }
        if (isNewerOpening(line.context, contextToken)) {
            clearPublicContext(line.context);
        }
        var following = chat.hidden || log.scrollHeight - log.scrollTop - log.clientHeight < 24;
        var row = document.createElement('div');
        // An assistant answer looks like a system line, keeps its own class and is never offered for deletion.
        var rowKind = line.kind === 'player' || line.kind === 'npc' ? line.kind : 'system';
        row.className = 'story-entry ' + rowKind + (line.kind === 'assistant' ? ' assistant' : '');
        // Vanilla events have no editable conversation record. Keep them out of delete matching.
        if (line.kind === 'vanilla-player' || line.kind === 'vanilla-npc') {
            // Replay can arrive before the first opening reports the loaded save's setting.
            var confirmed = session.draftToken === line.context && vanillaEnabled !== null;
            row.hidden = confirmed ? !vanillaEnabled : line.vanillaDialogue === false;
            row.className = 'story-entry vanilla ' + (line.kind === 'vanilla-player' ? 'player' : 'npc');
        }
        var body = document.createElement('div');
        body.className = 'story-entry-line';
        if (row.classList.contains('player') && line.context === session.draftToken) showPlayerPortrait(body);
        if (typeof line.speaker === 'string' && line.speaker !== '') {
            var speaker = document.createElement('span');
            speaker.className = 'story-entry-speaker';
            speaker.textContent = line.speaker;
            body.appendChild(speaker);
        }
        var text = document.createElement('span');
        text.className = 'story-entry-text';
        text.textContent = line.text;
        body.appendChild(text);
        row.appendChild(body);
        if (line.kind === 'player' || line.kind === 'npc') {
            row.dataset.kind = line.kind;
            if (typeof line.lineKey === 'string' && line.lineKey) {
                row.dataset.lineKey = line.lineKey;
                row.classList.add('has-delete');
                row.appendChild(createLineDeleteButton(row));
            }
            if (line.kind === 'npc' && typeof line.thought === 'string' && line.thought.trim()) {
                attachThoughtElement(row, line.thought);
            }
        }
        log.appendChild(row);
        historyChanged();
        if (!row.hidden && row.classList.contains('npc') && !line.history && (!chat.hidden || !contextViewer.classList.contains('context-hidden'))) {
            var spoken = (typeof line.speaker === 'string' && line.speaker ? line.speaker + ': ' : '') + line.text;
            window.chimAnnounce('dialogue', line.context + ':' + spoken, spoken);
        }
        while (log.children.length > MAX_LINES) {
            log.removeChild(log.firstChild);
        }
        if (row.hidden) {
            logEmpty.hidden = !!log.querySelector('.story-entry:not([hidden])');
            return;
        }
        logEmpty.hidden = true;
        if (following) {
            scrollLogToBottom();
        } else {
            logNewButton.hidden = false;
        }
    };

    // Attaches a private thought subtext to an already-rendered NPC line matching lineKey.
    window.chimChatAttachThought = function (json) {
        var data = parse(json);
        if (!data || typeof data.lineKey !== 'string' || !data.lineKey || typeof data.thought !== 'string' || !data.thought.trim()) {
            return;
        }
        if (typeof data.context !== 'string' || !CONTEXT_PATTERN.test(data.context) || data.context !== contextToken) {
            return;
        }
        var following = chat.hidden || log.scrollHeight - log.scrollTop - log.clientHeight < 24;
        for (var row = log.lastElementChild; row; row = row.previousElementSibling) {
            if (row.dataset.kind === 'npc' && row.dataset.lineKey === data.lineKey) {
                attachThoughtElement(row, data.thought);
                if (following) {
                    scrollLogToBottom();
                }
                return;
            }
        }
    };

    // Advances to the game the plugin reports. A reset cannot remove lines already received for that
    // game or a newer one, even if it was delayed behind them.
    window.chimChatClearContext = function (json) {
        var data = parse(json);
        if (!data || typeof data.context !== 'string' || !CONTEXT_PATTERN.test(data.context) || !isNewerOpening(data.context, contextToken)) {
            return;
        }
        clearPublicContext(data.context);
    };

    // A newer line and a load reset both advance the public log; a delayed reset cannot erase newer lines.
    function clearPublicContext(token) {
        contextToken = token;
        // History for the current draft can arrive after a refusal. Only a newer load invalidates it.
        if (isNewerOpening(token, session.draftToken)) {
            clearSendWarning();
        }
        historyChanged();
        log.textContent = '';
        logEmpty.hidden = false;
        logNewButton.hidden = true;
    }

    // Shows or hides the idle viewer. The panel itself is untouched, so the focused window still has it.
    window.chimChatSetContextVisible = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || typeof data.visible !== 'boolean') {
            return;
        }
        contextViewer.dataset.corner = ['tl', 'tr', 'bl', 'br'][data.corner] || 'bl';
        contextViewer.classList.toggle('context-hidden', !data.visible);
        if (data.visible) {
            scrollLogToBottom();
        }
    };

    // The Jump To Latest button jumps back to the newest line.
    logNewButton.addEventListener('click', scrollLogToBottom);
    // Scrolling back down to the newest line by hand also drops the Jump To Latest button.
    log.addEventListener('scroll', function () {
        if (log.scrollHeight - log.scrollTop - log.clientHeight < 24) {
            logNewButton.hidden = true;
        }
    });
    // Minimises the docked Recent Context to its header or restores it, showing the newest line again.
    contextToggle.addEventListener('click', function () {
        contextCollapsed = !context.classList.contains('collapsed');
        applyContextCollapsed(contextCollapsed);
        if (!contextCollapsed) {
            scrollLogToBottom();
        }
    });

    // Portraits are only applied to lines from the same game.
    function showPlayerPortrait(body) {
        if (!playerPortrait) return;
        var image = document.createElement('img');
        image.alt = '';
        image.style.cssText = 'width:2em;height:2em;object-fit:cover;border-radius:50%;margin-right:.5em;vertical-align:middle';
        image.onerror = function () { image.remove(); };
        image.src = playerPortrait;
        body.prepend(image);
    }

    // Refresh already displayed player lines on each opening.
    function updatePortrait(data) {
        playerPortrait = /^https?:\/\/[^\s"'<>]+\/api\/v1\/gallery\/file\/[a-f0-9-]{36}$/.test(data.playerPortrait) ? data.playerPortrait : '';
        log.querySelectorAll('.story-entry.player .story-entry-line').forEach(function (body) {
            var old = body.querySelector('img');
            if (old) old.remove();
            if (data.token === contextToken) showPlayerPortrait(body);
        });
    }

    // The plugin's answer to the Vanilla Dialogue button: the value now in use, for this page and opening.
    window.chimChatSetVanillaDialogue = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || data.opening !== session.opening) {
            return;
        }
        showVanillaDialogue(data.enabled);
    };

    // The toggle waits for native confirmation before changing the transcript.
    function bindVanilla() {
        vanillaButton.addEventListener('click', toggleVanillaDialogue);
    }

    // Local display toggle for private NPC thought subtext in Recent Context.
    function bindPrivateThoughts() {
        applyThoughtsVisibility(thoughtsVisible);
        if (!thoughtsButton) {
            return;
        }
        thoughtsButton.addEventListener('click', function () {
            applyThoughtsVisibility(!thoughtsVisible);
            try {
                localStorage.setItem(THOUGHTS_STORAGE_KEY, thoughtsVisible ? '1' : '0');
            } catch (error) { /* Storage may be disabled. */ }
            scrollLogToBottom();
        });
    }

    // Bind the count selector before the confirmation button.
    function bindDeletion() {
        // Delete Events deletes the newest saved conversation lines of this game, so the first press only arms it
        // and says what is kept; a second press within DELETE_CONFIRM_MS sends it.
        showTileChoice(deleteSelector, deleteCount, 'off');
        bindTileSelector(deleteSelector, function (count) {
            if (DELETE_COUNTS.indexOf(count) >= 0) {
                deleteCount = count;
                disarmDeleteEvents();
                showTileChoice(deleteSelector, count, 'off');
            }
        });
        deleteButton.addEventListener('click', function () {
            if (!deleteButton.classList.contains('is-confirming')) {
                disarmDeleteEvents();
                deleteButton.classList.add('is-confirming');
                deleteButton.textContent = 'Confirm';
                deleteArmTimer = setTimeout(disarmDeleteEvents, DELETE_CONFIRM_MS);
                showStatus('Press Confirm to delete the last ' + deleteCount + ' events.');
                return;
            }
            disarmDeleteEvents();
            sendDelete({action: 'deleteEvents', count: Number(deleteCount)}, null);
        });
        deleteButton.addEventListener('blur', function () {
            if (deleteButton.classList.contains('is-confirming')) {
                disarmDeleteEvents();
            }
        });
    }

    return {
        setContextPlacement, showVanillaDialogue, updatePortrait, disarmDeleteEvents, bindVanilla,
        bindPrivateThoughts, bindDeletion
    };
};
