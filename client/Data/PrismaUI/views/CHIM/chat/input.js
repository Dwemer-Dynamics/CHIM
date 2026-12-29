// CHIM message drafts, suggestions, keyboard shortcuts and guarded send receipts.
'use strict';

window.ChimChat.createInput = function (session, {
    chat, input, parse, sendCommand, showStatus, clearSendWarning, utf8Length, npcTab, speechPrefix,
    lineMode, setDirectArmed, submitHypnosis, finishAction, draftRecipient, narratorCommand, reviewNote,
    injectAndChat
}) {
    // Outcomes the plugin may report; anything else is ignored and the line stays waited on.
    var OUTCOMES = ['accepted', 'not_ready', 'not_sent', 'other_game', 'not_received'];
    var sendButton = document.getElementById('chat-send');
    // Director instructions (> or Director Mode) need an NPC target and someone listening.
    var directBlocked = true;
    var target = document.getElementById('chat-target');
    var continueButton = document.getElementById('chat-continue');
    var SMART_WAIT_MAX_BYTES = 500;
    var PERFORM_MAX_BYTES = 300;
    var suggestions = document.getElementById('chat-suggestions');
    var replies = document.getElementById('chat-replies');
    var refresh = document.getElementById('chat-refresh');
    var replyRid = '';
    var replyRole = '';
    var replyTimer;
    var replyRequest = '';
    var replyKey = '';
    var cachedKey = '';
    var cachedPair = [];
    var historyRevision = 0;
    // Continue Speaking ignores presses closer together than this, so a double click asks only once.
    var CONTINUE_REPEAT_MS = 1500;
    var lastContinueAt = 0;
    // True while the NPCs are the target and the plugin named nobody who would answer.
    var nobodyListening = false;
    // The target name last shown, for the message box's placeholder.
    var targetLabel = '';
    // Next request number; requests are strings on the wire.
    var nextRequest = 1;
    // Counts every edit of the box: a line is cleared only if the player has not typed since sending it.
    var editRevision = 0;
    // True from an Enter that sent the line until the next key: the line break that key types is not an edit.
    var enterSent = false;
    // The one line sent and not yet answered, or null. While set, no other line is sent.
    var pending = null;
    // An @ line waits for the game's target change before it can use the normal send and receipt path.
    var narratorDraft = null;
    var NARRATOR_SWITCH_MS = 5000;

    // Keep the header, announcement and composer in sync with the game.
    function showTargetName(name, automatic) {
        var label = automatic && name ? 'Auto' : name;
        if (!chat.hidden && session.draftTarget === 'npc') {
            var spoken = 'Nobody';
            if (label && automatic) {
                spoken = 'Auto';
            } else if (label) {
                spoken = 'Talking to ' + label;
            }
            window.chimAnnounce('target', session.opening + ':' + label, spoken);
        }
        target.textContent = label || 'Nobody';
        target.classList.toggle('no-target', !name);
        // The title bar's presence dot is dimmed while nobody would answer.
        target.parentElement.classList.toggle('is-empty', !name);
        target.title = label;
        nobodyListening = !name && session.draftTarget === 'npc';
        targetLabel = automatic ? '' : name;
        updateTalkControls();
        updatePlaceholder();
    }

    // The empty message box says who is listening and what Enter does.
    function updatePlaceholder() {
        if (lineMode.smartWait) {
            input.placeholder = 'Describe what happens while you wait. Enter opens the Wait menu.';
        } else if (lineMode.perform) {
            input.placeholder = 'Say what your song is about. Enter starts composing it.';
        } else if (nobodyListening) {
            input.placeholder = 'Nobody nearby can hear you. Look at an NPC and open the chat again.';
        } else if (lineMode.directArmed) {
            input.placeholder = 'Give the NPCs a Director instruction. Enter sends it; Send sends a normal line.';
        } else if (session.draftTarget === 'npc' && speechPrefix()) {
            // A whisper, close talk or shout for the next line says so where you type it.
            input.placeholder = speechPrefix() + (targetLabel || 'the NPCs') + '...';
        } else if (lineMode.cheatMode && session.draftTarget === 'npc') {
            input.placeholder = 'Cheat Mode: say what ' + (targetLabel || 'the NPC') + ' feels, says or does. Enter sends.';
        } else if (session.draftTarget === 'npc' && !targetLabel) {
            input.placeholder = 'Say something...';
        } else if (session.draftTarget === 'assistant') {
            input.placeholder = 'Ask ' + (lineMode.assistantState.name || 'the assistant') + ' about CHIM or DwemerDistro. Enter sends.';
        } else {
            input.placeholder = 'Say something to ' + (targetLabel || 'the narrator') + '...';
        }
    }

    // These shortcuts have their own destination even when the NPC list is empty.
    function worksWithoutNpc(shortcut) {
        return shortcut && (shortcut.kind === 'narrator' || shortcut.kind === 'sceneNote' ||
            (shortcut.kind === 'assistant' && lineMode.assistantState.offered));
    }

    // A line still waited on keeps Send, which then asks about it. Director always needs an NPC.
    function updateTalkControls() {
        var silent = nobodyListening && !pending;
        sendButton.disabled = silent && !worksWithoutNpc(readShortcut(input.value.replace(/[\r\n]+/g, ' ').trim()));
        directBlocked = session.draftTarget !== 'npc' || silent;
        continueButton.disabled = session.draftTarget !== 'npc' || nobodyListening;
        if (directBlocked && lineMode.directArmed) {
            setDirectArmed(false);
        }
    }

    // Director needs a listener. Check the same block used by shortcuts and Enter.
    function armDirector() {
        if (directBlocked) {
            showStatus(session.draftTarget === 'npc' ? 'Nobody nearby can hear you.' : 'Switch back to the NPCs first.');
        } else {
            setDirectArmed(true);
        }
    }

    // Avoid announcing an unchanged listener on every periodic snapshot.
    function refreshTargetName(name, chosen, targetsOnly) {
        if (!targetsOnly || targetLabel !== (chosen ? name : '') || nobodyListening !== !name) {
            showTargetName(name, !chosen);
        }
    }

    // Repeated Scene snapshots must not spend tokens. Retain one pair across unchanged openings.
    function syncReplies(force) {
        var enabled = lineMode.suggestionsAvailable && !chat.hidden && lineMode.autoChat && session.draftTarget === 'npc' && !lineMode.smartWait && !lineMode.perform &&
            !lineMode.spectating && !nobodyListening && !pending && !input.value && npcTab.getAttribute('aria-selected') === 'true';
        var key = enabled && replyRid ? [session.draftToken, replyRid, historyRevision].join(':') : '';
        if (!force && key === replyKey) { return; }
        replyKey = key;
        if (replyRequest && !chat.hidden) {
            sendCommand({action: 'cancelSuggestions', opening: session.opening});
        }
        clearTimeout(replyTimer);
        replyRequest = '';
        suggestions.hidden = !key;
        replies.textContent = '';
        if (!key) { return; }
        if (!force && key === cachedKey) {
            showReplies(cachedPair);
            return;
        }
        refresh.disabled = true;
        replies.textContent = 'Thinking...';
        // Let a rapid sequence of target changes settle before asking the model.
        replyTimer = setTimeout(function () {
            replyRequest = String(nextRequest++);
            var result = sendCommand({action: 'suggest', request: replyRequest, page: session.pageId, opening: session.opening,
                token: session.draftToken, rid: replyRid, role: replyRole, previous: key === cachedKey ? cachedPair.join('\n') : ''});
            if (result !== 'sent') {
                showReplies([]);
            } else if (replyRequest) {
                replyTimer = setTimeout(function () { showReplies([]); }, 10000);
            }
        }, 350);
    }

    // Only offer a complete, distinct pair for the current suggestion request.
    function showReplies(pair) {
        clearTimeout(replyTimer);
        replyRequest = '';
        refresh.disabled = false;
        replies.textContent = '';
        if (!Array.isArray(pair) || pair.length !== 2 || !pair.every(function (line) {
            return typeof line === 'string' && line.trim() && utf8Length(line) <= 480 && !/[\r\n]/.test(line);
        }) || pair[0] === pair[1]) {
            replies.textContent = 'No replies available.';
            return;
        }
        cachedKey = replyKey;
        cachedPair = pair;
        pair.forEach(function (line) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'focus-btn';
            button.textContent = line;
            button.addEventListener('click', function () {
                if (pending || input.value || !replyKey || !replies.contains(button)) { return; }
                submitLine('send', line);
                syncReplies();
            });
            replies.appendChild(button);
        });
    }

    refresh.addEventListener('click', function () { syncReplies(true); });
    window.chimChatSuggestions = function (json) {
        var data = parse(json);
        if (data && replyRequest && data.request === replyRequest && data.page === session.pageId &&
            data.opening === session.opening && data.rid === replyRid) {
            showReplies(data.replies);
        }
    };

    // A line added or removed changes the history used to suggest the next reply.
    function historyChanged() {
        historyRevision++;
        syncReplies();
    }

    // Suggestions belong to the NPC who will answer next.
    function setReplyTarget(rid, role) {
        replyRid = rid;
        replyRole = role;
        syncReplies();
    }

    // An opening has no suggestion target until its first snapshot.
    function clearReplyTarget() {
        replyRid = '';
        syncReplies();
    }

    // Sends the Smart Wait scene like a line, so the box keeps the text until the plugin accepts it. The mode returns to
    // Standard once it is sent; a refusal keeps the text and the plugin says why.
    function submitSmartWait(text) {
        if (pending) {
            showStatus('Still waiting for the game to take your last line.');
            return;
        }
        if (text === '') {
            showStatus('Describe what happens while you wait, then press Enter.');
            return;
        }
        if (new Blob([text]).size > SMART_WAIT_MAX_BYTES) {
            showStatus('Wait scene is too long. Shorten it.');
            return;
        }
        var sent = {kind: 'smartWait', request: String(nextRequest++), value: input.value, token: session.draftToken, revision: editRevision, needsCheck: false};
        pending = sent;
        var result = sendCommand({action: 'smartWait', text: text, token: sent.token, page: session.pageId, request: sent.request, opening: session.opening});
        if (pending === sent && result !== 'sent') {
            pending = null;
            showStatus('Smart Wait did not reach the game. Your scene was kept.');
            return;
        }
        finishAction('smartWait', false);
    }

    // Sends the song topic like a line, so the box keeps the text until the plugin accepts it. The mode returns to
    // Standard once it is sent; a refusal keeps the text and the plugin says why.
    function submitPerform(text) {
        if (pending) {
            showStatus('Still waiting for the game to take your last line.');
            return;
        }
        if (text === '') {
            showStatus('Say what your song is about, then press Enter.');
            return;
        }
        if (new Blob([text]).size > PERFORM_MAX_BYTES) {
            showStatus('Song topic is too long. Shorten it.');
            return;
        }
        var sent = {kind: 'perform', request: String(nextRequest++), value: input.value, token: session.draftToken, revision: editRevision, needsCheck: false};
        pending = sent;
        var result = sendCommand({action: 'perform', text: text, token: sent.token, page: session.pageId, request: sent.request, opening: session.opening});
        if (pending === sent && result !== 'sent') {
            pending = null;
            showStatus('Perform did not reach the game. Your topic was kept.');
            return;
        }
        finishAction('perform', false);
    }

    // Continue Speaking: the NPC a typed line would reach keeps talking. The plugin says why when it cannot.
    // afterNote is the request of the scene note Inject & Chat just posted: the plugin names that note to the
    // server, so the NPC reacts to it instead of only carrying on the conversation.
    function requestContinue(afterNote) {
        if (session.draftTarget !== 'npc') {
            showStatus('Continue Speaking is for NPCs. Switch back to the NPCs first.');
            return;
        }
        if (nobodyListening) {
            showStatus('Nobody nearby can hear you. Look at an NPC and open the chat again.');
            return;
        }
        var now = Date.now();
        if (!afterNote && now - lastContinueAt < CONTINUE_REPEAT_MS) {
            return;
        }
        lastContinueAt = now;
        var command = {action: 'continue', token: session.draftToken, opening: session.opening};
        if (afterNote) {
            command.page = session.pageId;
            command.note = afterNote;
        }
        if (sendCommand(command) !== 'sent') {
            showStatus('Continue Speaking did not reach the game.');
        }
    }

    // Asks the plugin again for the outcome of the line still waited on. Only asks; never sends the
    // line again. Repeated answers are harmless. The plugin may answer, or the window be opened again,
    // before the call returns: only a line still waited on is then marked.
    function queryPending() {
        var asked = pending;
        var result = sendCommand({action: 'query', page: session.pageId, request: asked.request, opening: session.opening});
        if (pending !== asked) {
            return;
        }
        asked.needsCheck = result !== 'sent';
        if (result !== 'sent') {
            showStatus('Not sure your line arrived. Press Send to check.', 'send');
        }
    }

    // Programmatic edits also invalidate any pending draft revision.
    function clearDraft() {
        input.value = '';
        editRevision++;
    }

    // Return a matching switch only to this opening, even if the plugin calls back immediately.
    function changeDraft(token, currentTarget) {
        // Only the requested narrator in this game may receive the line. Consume the switch once,
        // even if the game picked someone else or the player edited the draft in the meantime.
        var switching = narratorDraft;
        narratorDraft = null;
        var matched = switching && token === session.draftToken && currentTarget === switching.target;
        if (matched) {
            session.draftTarget = currentTarget;
        } else if (token !== session.draftToken || currentTarget !== session.draftTarget) {
            clearDraft();
            pending = null;
            clearSendWarning();
            session.draftToken = token;
            session.draftTarget = currentTarget;
        }
        return matched ? switching : null;
    }

    // Check an outstanding receipt before sending a matched narrator draft.
    function resumeDraft(switching) {
        if (pending) {
            queryPending();
        } else if (switching && switching.revision === editRevision && Date.now() < switching.expires &&
            withoutLineBreaks(input.value) === withoutLineBreaks(switching.value)) {
            // Enter can insert a break mid-word after keydown. Send the text as it was at submission.
            input.value = switching.value;
            submitLine('send');
        }
        input.focus();
    }

    // Closing the chat cancels the automatic send after a narrator switch.
    function cancelSwitch() {
        narratorDraft = null;
    }

    // A refusal expires the switch but keeps the original text for a retry.
    function refuseSwitch(text) {
        if (text && narratorDraft) {
            narratorDraft.expires = 0;
        }
    }

    // Settles the line waited on. Only an outcome for this page, this opening and the waited request
    // counts; anything else, malformed or late, is ignored and the line stays waited on. The box is
    // cleared only on acceptance, and only if the player has not edited it since sending. A refusal says
    // the line was kept only while the box still holds it unedited; after an edit it
    // says only that the line was not sent.
    window.chimChatSendResult = function (json) {
        var data = parse(json);
        if (!data || !pending || data.page !== session.pageId || data.request !== pending.request || data.opening !== session.opening
            || OUTCOMES.indexOf(data.outcome) < 0) {
            return;
        }
        var sent = pending;
        pending = null;
        if (data.outcome !== 'accepted') { syncReplies(); }
        var unedited = editRevision === sent.revision && withoutLineBreaks(input.value) === withoutLineBreaks(sent.value) && session.draftToken === sent.token;
        if (data.outcome === 'accepted') {
            clearSendWarning();
            if (unedited) {
                input.value = '';
            }
        } else if (sent.kind === 'smartWait') {
            // Armed again, so the kept scene is never sent to the NPCs as a line. The plugin's reason follows.
            finishAction(sent.kind, session.draftToken === sent.token);
            showStatus(unedited ? 'Your Smart Wait scene was kept. Press Enter to try again.' : 'Your last Smart Wait scene was not sent.');
        } else if (sent.kind === 'perform') {
            // Armed again, so the kept topic is never sent to the NPCs as a line. The plugin's reason follows.
            finishAction(sent.kind, session.draftToken === sent.token);
            showStatus(unedited ? 'Your song topic was kept. Press Enter to try again.' : 'Your last song topic was not sent.');
        } else if (data.outcome === 'not_sent' && typeof data.refusal === 'string' && data.refusal) {
            showStatus(data.refusal, 'send');
        } else if (sent.kind === 'direct' && (data.outcome === 'not_ready' || data.outcome === 'not_sent' || data.outcome === 'not_received')) {
            showStatus(unedited ? 'Your instruction was kept. Press Direct to try again.' : 'Your last instruction was not sent.');
        } else if (data.outcome === 'not_ready') {
            showStatus(unedited ? 'The game is not ready yet. Your line was kept; press Send to try again.'
                : 'The game was not ready yet, so your last line was not sent.', 'send');
        } else if (data.outcome === 'not_sent' || data.outcome === 'not_received') {
            showStatus(unedited ? 'Your line was not sent. It was kept; press Send to try again.' : 'Your last line was not sent.', 'send');
        }
        updateTalkControls();
    };

    // Reads a one-line shortcut at the start of a typed line, as in the original chatbox. Only the safe
    // ones are kept: ((text)) opens a Scene Note, (text) posts one and lets the NPC react, @text talks to the
    // private narrator, >text gives a Director instruction, #text is one Cheat Mode line and **text is an Auto
    // Chat instruction ("**" alone continues the conversation). ?text asks the in-game assistant (page version 36); submitLine keeps it plain text while the
    // server does not offer the assistant. Any other symbol, and a prefix with nothing after it, stays plain text.
    function readShortcut(text) {
        // The original's Auto Chat: **text is an instruction the server turns into the player's line, this line only.
        // A line with another ** after it (Markdown bold such as "**Hello** there") stays plain text.
        // "**" alone asks for a line that continues the conversation: it is sent as the short instruction "...",
        // which the server answers with its continuation prompt (fewer than five characters).
        if (text.trim() === '**') {
            return {kind: 'autoChat', text: '...'};
        }
        var auto = /^\*\*\s*(\S[\s\S]*)$/.exec(text);
        if (auto && auto[1].indexOf('**') < 0) {
            return {kind: 'autoChat', text: auto[1].trim()};
        }
        var note = /^\(\((.*)\)\)$/.exec(text);
        if (note && note[1].trim() !== '') {
            return {kind: 'sceneNote', text: note[1].trim()};
        }
        // The original's Inject & Chat: (text) is posted as a scene note, then the NPC reacts to it.
        var inject = /^\((?!\()(.*)\)$/.exec(text);
        if (inject && inject[1].trim() !== '') {
            return {kind: 'injectChat', text: inject[1].trim()};
        }
        // The original's one-line speech shortcuts: !! shouts, %% talks close (the nearby group hears) and %
        // whispers this line only. %% is read first, so it never becomes a whisper of "%text".
        var loud = /^!!\s*(\S[\s\S]*)$/.exec(text);
        if (loud) {
            return {kind: 'speech', speech: 'shout', text: loud[1].trim()};
        }
        var close = /^%%\s*(\S[\s\S]*)$/.exec(text);
        if (close) {
            return {kind: 'speech', speech: 'close', text: close[1].trim()};
        }
        var quiet = /^%(?!%)\s*(\S[\s\S]*)$/.exec(text);
        if (quiet) {
            return {kind: 'speech', speech: 'whisper', text: quiet[1].trim()};
        }
        var rest = text.slice(1).trim();
        if (rest === '') {
            return null;
        }
        if (text.charAt(0) === '@') {
            return {kind: 'narrator', text: rest};
        }
        if (text.charAt(0) === '>') {
            return {kind: 'direct', text: rest};
        }
        if (text.charAt(0) === '#') {
            return {kind: 'cheat', text: rest};
        }
        if (text.charAt(0) === '?') {
            return {kind: 'assistant', text: rest};
        }
        return null;
    }

    // Return true when the shortcut handles the draft itself instead of sending to the current target.
    function routeShortcut(shortcut) {
        if (shortcut.kind === 'sceneNote') {
            reviewNote(shortcut.text);
            return true;
        }
        if (shortcut.kind === 'injectChat') {
            injectAndChat(shortcut.text);
            return true;
        }
        if (shortcut.kind === 'narrator') {
            if (session.draftTarget !== 'npc' && session.draftTarget !== 'assistant') {
                // Already talking to the narrator: the line is sent as it is, without the @.
                return false;
            }
            var recipient = draftRecipient();
            if (!recipient) {
                return true;
            }
            // Keep the original @ in the box until acceptance, so the body is never parsed as another shortcut.
            narratorDraft = {target: recipient,
                revision: editRevision, value: input.value, expires: Date.now() + NARRATOR_SWITCH_MS};
            if (!narratorCommand('narratorTarget', {target: 'narrator'})) {
                narratorDraft = null;
            }
            return true;
        }
        if (shortcut.kind === 'direct' && directBlocked) {
            showStatus(session.draftTarget === 'npc' ? 'Nobody nearby can hear you.' : 'Switch back to the NPCs first.');
            return true;
        }
        return false;
    }

    // Sends the line; empty lines are not sent. The box keeps the text until the plugin reports that
    // it accepted it. While a line is waited on nothing else is sent. Line breaks pasted into the box
    // become spaces. If the plugin answers (or the window is opened again) before the call returns,
    // that answer stands, even when the call then throws.
    function submitLine(kind, suggestion) {
        if (narratorDraft && Date.now() < narratorDraft.expires) {
            return;
        }
        narratorDraft = null;
        var text = suggestion || input.value.replace(/[\r\n]+/g, ' ').trim();
        if (lineMode.smartWait && (kind === 'send' || kind === 'direct')) {
            submitSmartWait(text);
            return;
        }
        if (lineMode.perform && (kind === 'send' || kind === 'direct')) {
            submitPerform(text);
            return;
        }
        // Who the line goes to: the draft target, or the in-game assistant for a ?text line. A ? line is read even while
        // nobody nearby would hear an NPC line, and the plugin keeps the assistant as the target afterwards.
        var lineTarget = session.draftTarget;
        var typedLine = !suggestion && !pending && (kind === 'send' || kind === 'direct');
        var shortcut = typedLine ? readShortcut(text) : null;
        if (shortcut && shortcut.kind === 'assistant' && kind === 'send' && lineMode.assistantState.offered) {
            text = shortcut.text;
            lineTarget = 'assistant';
        } else if (typedLine && (!nobodyListening || worksWithoutNpc(shortcut))) {
            if (shortcut && routeShortcut(shortcut)) {
                return;
            }
            if (!shortcut && lineMode.hypnosisArmed && kind === 'send' && session.draftTarget === 'npc' && text !== '') {
                submitHypnosis(text);
                input.focus();
                return;
            }
            if (!shortcut && lineMode.injectChat && kind === 'send' && session.draftTarget === 'npc' && text !== '') {
                injectAndChat(text);
                input.focus();
                return;
            }
            if (shortcut) {
                text = shortcut.text;
                if (shortcut.kind === 'direct') {
                    kind = 'direct';
                }
                if (shortcut.kind === 'autoChat' && (kind !== 'send' || session.draftTarget !== 'npc' || !lineMode.autoChatAvailable)) {
                    // Only a line to the NPCs, on a server that writes it, is Auto Chat; elsewhere ** is kept as typed.
                    text = input.value.replace(/[\r\n]+/g, ' ').trim();
                    shortcut = null;
                }
                if (shortcut && (shortcut.kind === 'speech' || shortcut.kind === 'cheat') && (kind !== 'send' || session.draftTarget !== 'npc')) {
                    // Only a line to the NPCs is whispered, shouted or a Cheat Mode line; elsewhere the symbols are kept as typed.
                    text = input.value.replace(/[\r\n]+/g, ' ').trim();
                    shortcut = null;
                }
                if (shortcut && shortcut.kind === 'assistant') {
                    // The assistant is not offered here, or this is Direct, so ? is kept as typed.
                    text = input.value.replace(/[\r\n]+/g, ' ').trim();
                    shortcut = null;
                }
            }
        }
        if (pending) {
            if (pending.needsCheck) {
                queryPending();
            } else {
                showStatus('Still waiting for the game to take your last line. Reopen the chat to check.', 'send');
            }
        } else if (nobodyListening && lineTarget !== 'assistant') {
            showStatus('Nobody nearby can hear you. Look at an NPC and open the chat again.');
        } else if (kind === 'direct' && directBlocked) {
            showStatus('Switch back to the NPCs first.');
        } else if (lineMode.spectating && kind === 'send' && lineTarget === 'npc' && text !== '' && !lineMode.cheatMode && !(shortcut && shortcut.kind === 'cheat')) {
            showStatus('Spectator is on. NPCs can\'t hear you.');
        } else if (text !== '') {
            var sent = {kind: kind, request: String(nextRequest++), value: input.value, token: session.draftToken, revision: editRevision, needsCheck: false};
            pending = sent;
            var command = {action: kind, target: lineTarget, text: text, token: sent.token, page: session.pageId, request: sent.request, opening: session.opening};
            if (shortcut && shortcut.kind === 'speech') {
                command.speech = shortcut.speech;
            }
            // Cheat Mode, chosen or for this "#" line, goes only with an ordinary line to the NPCs.
            var cheatLine = (shortcut && shortcut.kind === 'cheat') || (lineMode.cheatMode && (!shortcut || shortcut.kind === 'speech'));
            if (cheatLine && kind === 'send' && lineTarget === 'npc') {
                command.compliance = 'obey';
            }
            // Auto Chat: a ** line, or any line to the NPCs while the mode is chosen (a % or !! line included).
            var lineAutoChat = shortcut ? shortcut.kind === 'autoChat' || (lineMode.autoChat && shortcut.kind === 'speech') : lineMode.autoChat;
            if (suggestion) {
                command.suggestedRid = replyRid;
            } else if (lineAutoChat && lineMode.autoChatAvailable && kind === 'send' && lineTarget === 'npc') {
                command.autoChat = '1';
            }
            var result = sendCommand(command);
            if (pending === sent && result === 'missing') {
                pending = null;
                showStatus('The chat is not connected to the game. Your line was kept.', 'send');
            } else if (pending === sent && result === 'failed') {
                sent.needsCheck = true;
                showStatus('Not sure your line arrived. Press Send to check.', 'send');
            }
        }
        input.focus();
    }

    // The text without its line breaks, wherever the cursor was when Enter typed one.
    function withoutLineBreaks(text) {
        return text.replace(/[\r\n]+/g, '');
    }

    // Track edits independently of the key that caused them.
    function bindEdits() {
        // Every edit counts, even one that brings back the same text, except the line break of the Enter that sent it.
        input.addEventListener('input', function () {
            var waiting = pending || narratorDraft;
            if (enterSent && waiting && withoutLineBreaks(input.value) === withoutLineBreaks(waiting.value)) {
                return;
            }
            editRevision++;
            if (nobodyListening) {
                updateTalkControls();
            }
            syncReplies();
        });
    }

    // Handle keydown and the separate in-game character event together.
    function bindSend() {
        // The Send button sends the typed line.
        sendButton.addEventListener('click', function () { submitLine('send'); });

        // Enter sends and Shift+Enter starts a new line, as in the original chatbox; in an opening that
        // Director Mode made, Enter gives the Director instruction instead. The key code is checked as well
        // because the in-game browser does not always report the key name.
        input.addEventListener('keydown', function (event) {
            enterSent = (event.key === 'Enter' || event.keyCode === 13) && !event.shiftKey && !event.isComposing;
            if (enterSent) {
                event.preventDefault();
                submitLine(lineMode.directArmed && !directBlocked ? 'direct' : 'send');
            }
        });
        // The in-game browser gets a key's character apart from its keydown, so preventing the keydown does not stop
        // Enter from typing a line break. Left in, it would count as an edit and the sent line would stay in the box.
        input.addEventListener('keypress', function (event) {
            if (enterSent) {
                event.preventDefault();
            }
        });
    }

    // An explicit Continue has no injected note attached.
    function bindContinue() {
        continueButton.addEventListener('click', function () {
            requestContinue(false);
        });
    }

    return {
        showTargetName, refreshTargetName, updateTalkControls, updatePlaceholder, armDirector,
        syncReplies, historyChanged, setReplyTarget, clearReplyTarget, clearDraft, changeDraft,
        resumeDraft, cancelSwitch, refuseSwitch, requestContinue, bindEdits, bindSend, bindContinue
    };
};
