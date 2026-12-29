// CHIM standing scene notes and one-shot Inject & Chat posts, each with its own receipt rules.
'use strict';

window.ChimChat.createSceneNotes = function (session, {
    parse, sendCommand, showStatus, utf8Length, input, clearDraft, updateTalkControls, requestContinue,
    setDrawerOpen, targetTabs, showTargetTab
}) {
    // The scene note request Inject & Chat posted; once that note is posted the NPC is asked to go on.
    var injectNoteRequest = '';
    // Director scene note: its own box, requests and outcome, so a message or narrator draft never goes with it.
    var sceneNotePanel = document.getElementById('chat-tabpanel-description');
    var sceneNoteInput = document.getElementById('scene-note-input');
    var sceneNoteSave = document.getElementById('scene-note-save');
    var sceneNoteClear = document.getElementById('scene-note-clear');
    var sceneNoteStatus = document.getElementById('scene-note-status');
    // Inject & Chat posts each line as a short-lived note of its own; these number and track that one.
    var nextNoteRequest = 1;
    // The one Inject & Chat note sent and not yet settled by the server, or null. While set, no other is posted.
    var notePending = null;
    // The standing scene note (page version 39): true while a save or clear waits for the plugin's answer.
    var standingBusy = false;
    // Outcomes of a scene note. "posting" means queued and not yet answered; only "posted" is a success.
    var NOTE_OUTCOMES = ['posting', 'posted', 'refused', 'unavailable', 'unconfirmed', 'not_sent', 'not_ready', 'other_game', 'not_received'];

    // Inject & Chat: the line goes into the scene note box and is posted from there, so it keeps the note's own
    // checks and receipt. The NPC is asked to go on only once the server confirmed the note.
    function injectAndChat(text) {
        if (session.draftTarget !== 'npc') {
            showStatus('Switch back to the NPCs first.');
            return;
        }
        if (notePending) {
            showStatus('Still waiting for the server to confirm your last scene note.');
            return;
        }
        clearDraft();
        postInjectNote(text);
        injectNoteRequest = notePending ? notePending.request : '';
        if (notePending) {
            showStatus('Posting your scene note...');
        } else if (input.value === '') {
            // Not sent: the line goes back into the message box, so it is not lost.
            input.value = text;
        }
    }

    // Shows the scene note status; tone is 'posted', 'problem' or '' for a neutral notice.
    function showNoteStatus(text, tone) {
        sceneNoteStatus.textContent = text;
        sceneNoteStatus.classList.toggle('is-posted', tone === 'posted');
        sceneNoteStatus.classList.toggle('is-problem', tone === 'problem');
    }

    // While a save or clear waits for the plugin, the buttons take no presses and the panel says it is busy.
    function setStandingBusy(busy) {
        standingBusy = busy;
        sceneNoteSave.disabled = busy;
        sceneNoteClear.disabled = busy;
        sceneNotePanel.setAttribute('aria-busy', busy ? 'true' : 'false');
    }

    // Shows the scene description: the Scene drawer opens on its Description tab and the box takes the keyboard.
    function setSceneNoteOpen(open) {
        if (!open) {
            return;
        }
        setDrawerOpen('scene', true);
        showTargetTab(targetTabs[2], false);
        sceneNoteInput.focus();
    }

    // Saves the box as the standing scene note: one line every NPC of this game reads until it is cleared. The box
    // keeps the text; the plugin's answer shows what the server holds.
    function saveStandingNote() {
        if (standingBusy) {
            return;
        }
        var text = sceneNoteInput.value.replace(/[\r\n]+/g, ' ').trim();
        if (text === '') {
            showNoteStatus('Write the scene note first, or press Clear to remove it.', 'problem');
            sceneNoteInput.focus();
            return;
        }
        if (utf8Length(text) > 500) {
            showNoteStatus('Scene note is too long. Shorten it.', 'problem');
            sceneNoteInput.focus();
            return;
        }
        if (sendCommand({action: 'standingNoteSave', text: text, token: session.draftToken, opening: session.opening}) !== 'sent') {
            showNoteStatus('The scene note did not reach the game. Your text was kept.', 'problem');
            return;
        }
        setStandingBusy(true);
        showNoteStatus('Saving...', '');
    }

    // Clears the standing scene note; NPCs stop reading it at once.
    function clearStandingNote() {
        if (standingBusy) {
            return;
        }
        if (sendCommand({action: 'standingNoteClear', token: session.draftToken, opening: session.opening}) !== 'sent') {
            showNoteStatus('The scene note did not reach the game.', 'problem');
            return;
        }
        setStandingBusy(true);
        showNoteStatus('Clearing...', '');
    }

    // The Description tab shows whether a scene description is set.
    function updateSceneNoteBadge(text) {
        targetTabs[2].classList.toggle('has-note', !!text);
    }

    // The plugin's answer: {"page", "opening", "status": "ready" | "error", "text", "director"}. It comes when the
    // window opens and after each save or clear; the box then shows what the server holds.
    window.chimChatSetStandingNote = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || data.opening !== session.opening || (data.status !== 'ready' && data.status !== 'error')) {
            return;
        }
        var wasBusy = standingBusy;
        setStandingBusy(false);
        if (data.status === 'error' || !(data.text === null || typeof data.text === 'string') || typeof data.director !== 'boolean') {
            showNoteStatus(wasBusy ? 'The scene note could not be saved. Your text was kept.' : 'The scene note could not be read.', 'problem');
            return;
        }
        sceneNoteInput.value = data.text || '';
        var off = data.director ? '' : ' Director Mode is off in Global Settings, so NPCs do not read it yet.';
        if (data.text) {
            showNoteStatus(((wasBusy ? 'Saved.' : '') + off).trim(), wasBusy ? 'posted' : '');
        } else {
            showNoteStatus(wasBusy ? 'Scene note cleared.' : 'No scene note. Write one and press Save.', wasBusy ? 'posted' : '');
        }
        updateSceneNoteBadge(data.text);
    };

    // Asks the plugin again for the outcome of the Inject & Chat note still waited on; never posts it again.
    function queryNote() {
        var asked = notePending;
        var result = sendCommand({action: 'sceneNoteQuery', page: session.pageId, request: asked.request, opening: session.opening});
        if (notePending === asked && result !== 'sent') {
            asked.needsCheck = true;
            showStatus('Not sure the note arrived. Reopen the chat to check.');
        }
    }

    // Inject & Chat: posts one line as a short-lived public note, never the message box or the standing note.
    function postInjectNote(text) {
        text = text.replace(/[\r\n]+/g, ' ').trim();
        if (text === '' || utf8Length(text) > 500) {
            showStatus('Scene note is too long. Shorten it.');
            return;
        }
        var sent = {request: String(nextNoteRequest++), value: text, token: session.draftToken, needsCheck: false};
        notePending = sent;
        var result = sendCommand({action: 'sceneNote', text: text, token: sent.token, page: session.pageId, request: sent.request, opening: session.opening});
        if (notePending === sent && result === 'missing') {
            notePending = null;
            showStatus('The chat is not connected to the game.');
        } else if (notePending === sent && result === 'failed') {
            sent.needsCheck = true;
            showStatus('Not sure the note arrived. Reopen the chat to check.');
        }
    }

    // Settles the Inject & Chat note waited on. Only an outcome for this page, opening and request counts. Once it is
    // posted the NPC is asked to react; otherwise the line goes back into an empty message box.
    window.chimChatSceneNoteResult = function (json) {
        var data = parse(json);
        if (!data || !notePending || data.page !== session.pageId || data.request !== notePending.request || data.opening !== session.opening
            || NOTE_OUTCOMES.indexOf(data.outcome) < 0) {
            return;
        }
        var sent = notePending;
        var message = typeof data.message === 'string' ? data.message : '';
        if (data.outcome === 'posting') {
            sent.needsCheck = false;
            return;
        }
        notePending = null;
        var injected = sent.request === injectNoteRequest;
        injectNoteRequest = '';
        if (data.outcome === 'posted') {
            showStatus('Scene note posted. Asking the NPC to react...');
            if (injected) {
                requestContinue(sent.request);
            }
            return;
        }
        if (input.value === '' && session.draftToken === sent.token) {
            input.value = sent.value;
        }
        if (data.outcome === 'refused') {
            showStatus('The server refused the scene note' + (message ? ': ' + message : '.'));
        } else if (data.outcome === 'unavailable') {
            showStatus('Scene notes need a newer server. Update CHIM in DwemerDistro.');
        } else if (data.outcome === 'other_game') {
            showStatus('The game changed, so the scene note was not posted.');
        } else {
            showStatus((message ? message + ' ' : '') + 'The scene note was not posted.');
        }
    };

    // Move a double-parenthesised draft to the editor without saving it.
    function reviewNote(text) {
        sceneNoteInput.value = text;
        clearDraft();
        updateTalkControls();
        setSceneNoteOpen(true, false);
        showNoteStatus('Check the note, then press Save (Ctrl+Enter).', '');
    }

    // A note survives a target change but cannot follow the player into another game.
    function resetNotes() {
        notePending = null;
        setStandingBusy(false);
        showNoteStatus('', '');
    }

    // Reopening can recover a missing acknowledgement without posting twice.
    function checkPendingNote() {
        if (notePending) {
            queryNote();
        }
    }

    // Keep editor keys separate from the main message box.
    function bindEditor() {
        sceneNoteSave.addEventListener('click', saveStandingNote);
        sceneNoteClear.addEventListener('click', clearStandingNote);
        // Ctrl+Enter saves; plain Enter is left alone so a note is never saved by the key that sends a message.
        sceneNoteInput.addEventListener('keydown', function (event) {
            if ((event.key === 'Enter' || event.keyCode === 13) && event.ctrlKey && !event.isComposing) {
                event.preventDefault();
                saveStandingNote();
            }
        });
    }

    return {
        setSceneNoteOpen, reviewNote, injectAndChat, resetNotes, checkPendingNote, bindEditor
    };
};
