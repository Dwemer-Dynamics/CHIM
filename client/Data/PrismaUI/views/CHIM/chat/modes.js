// CHIM mode choices, assistant availability, spectator state and one-opening actions.
'use strict';

window.ChimChat.createModes = function (session, {
    parse, sendCommand, showStatus, input, clearDraft, syncReplies, updatePlaceholder, armDirector,
    modeSelector, showTileChoice, chooseNarrator, narratorCommand, setSceneNoteOpen
}) {
    // Only the flags needed to compose a line cross into the input handlers.
    var lineMode = {
        directArmed: false, hypnosisArmed: false, injectChat: false, smartWait: false, perform: false,
        cheatMode: false, autoChat: false, autoChatAvailable: false, suggestionsAvailable: false,
        assistantState: {offered: false, active: false, name: ''}, spectating: null
    };
    // The Mode badge's colour for each mode that can be in use. Event Inject only opens the Scene Note, so it is never shown.
    var MODE_BADGES = {standard: 'standard', narrator: 'narrator', assistant: 'narrator', director: 'director', inject_chat: 'director', cheat: 'cheat', auto_chat: 'autochat', hypnosis: 'hypnosis', smart_wait: 'director', perform: 'director'};
    // Hypnosis: whether the plugin offers it for this opening's NPC ({offered, reason, listener, undo, busy}), whether it
    // is chosen, and the text a first Enter armed; a second Enter on that same text sends it, then Standard is back.
    var hypnosisState = {offered: false, reason: '', listener: '', undo: false, busy: false};
    var hypnosisConfirmText = '';
    var HYPNOSIS_MAX = 500;
    var hypnosisUndoButton = document.getElementById('chat-hypnosis-undo');
    var smartWaitOffer = {offered: false, reason: ''};
    var performOffer = {offered: false, reason: ''};
    // Whether the server took Cheat Mode lines when the window opened. Only a hint: the plugin decides at send time.
    var playerCompliance = false;
    var directorChip = document.getElementById('chat-director-chip');
    var spectatorButton = document.getElementById('chat-spectator');
    var spectatorStateChip = document.getElementById('chat-spectator-state');

    // The Mode badge follows what is in use: the private narrator as the target, an armed Direct, or Inject & Chat.
    function showMode() {
        var mode = 'standard';
        if (lineMode.smartWait) {
            mode = 'smart_wait';
        } else if (lineMode.perform) {
            mode = 'perform';
        } else if (session.draftTarget === 'assistant') {
            mode = 'assistant';
        } else if (session.draftTarget !== 'npc') {
            mode = 'narrator';
        } else if (lineMode.directArmed) {
            mode = 'director';
        } else if (lineMode.injectChat) {
            mode = 'inject_chat';
        } else if (lineMode.cheatMode) {
            mode = 'cheat';
        } else if (lineMode.autoChat) {
            mode = 'auto_chat';
        } else if (lineMode.hypnosisArmed) {
            mode = 'hypnosis';
        }
        showTileChoice(modeSelector, mode, MODE_BADGES[mode]);
        syncReplies();
        modeSelector.tiles.forEach(function (tile) {
            if (tile.dataset.chatmode === 'assistant') {
                tile.hidden = !lineMode.assistantState.offered;
                tile.disabled = !lineMode.assistantState.offered;
            }
            if (tile.dataset.chatmode === 'auto_chat') {
                tile.disabled = !lineMode.autoChatAvailable;
                tile.title = lineMode.autoChatAvailable
                    ? 'Type what you want to say; your character says it in their own words and the NPC answers that (** for one line, ** alone to continue the conversation)'
                    : 'Auto Chat needs a newer server. Update CHIM in DwemerDistro.';
            }
        });
    }

    // A Mode choice. Narrator, Director and Event Inject use the controls that already do them; Inject & Chat and
    // Cheat Mode stay chosen until another mode is. The badge changes only once the choice is in use.
    function chooseMode(mode) {
        if (mode === 'smart_wait') {
            chooseSmartWait();
            return;
        }
        if (mode === 'perform') {
            choosePerform();
            return;
        }
        if (lineMode.smartWait || lineMode.perform) {
            lineMode.smartWait = false;
            lineMode.perform = false;
            updatePlaceholder();
            showMode();
        }
        if (mode === 'event_inject') {
            setSceneNoteOpen(true, false);
            return;
        }
        if (mode === 'narrator') {
            if (session.draftTarget === 'npc' || session.draftTarget === 'assistant') {
                chooseNarrator();
            }
            return;
        }
        if (mode === 'assistant') {
            if (session.draftTarget !== 'assistant') {
                assistantCommand('assistant');
            }
            return;
        }
        if (mode === 'hypnosis' && !hypnosisState.offered) {
            showStatus(hypnosisState.reason || 'Hypnosis is not offered here.');
            return;
        }
        // Every other mode talks to the NPCs: a private narrator target is left first.
        if (session.draftTarget !== 'npc') {
            narratorCommand('narratorTarget', {target: 'npc'});
        }
        if (mode === 'auto_chat' && !lineMode.autoChatAvailable) {
            showStatus('Auto Chat needs a newer server. Update CHIM in DwemerDistro.');
            return;
        }
        lineMode.injectChat = mode === 'inject_chat';
        lineMode.cheatMode = mode === 'cheat';
        lineMode.autoChat = mode === 'auto_chat';
        setHypnosisArmed(mode === 'hypnosis');
        if (mode === 'director') {
            armDirector();
        } else if (lineMode.directArmed) {
            setDirectArmed(false);
        }
        if (lineMode.injectChat) {
            showStatus('Inject & Chat: type an event. The NPC reacts.');
        }
        if (lineMode.cheatMode) {
            showStatus(playerCompliance
                ? 'Cheat Mode: the NPC acts out what you type. Your text is not spoken or remembered.'
                : 'Cheat Mode may not be ready. Your line is kept.');
        }
        updatePlaceholder();
        if (lineMode.autoChat) {
            showStatus(lineMode.suggestionsAvailable ? 'Choose a reply or type what you want to say.'
                : 'Auto Chat: type the gist. Your character phrases it.');
        }
        if (lineMode.hypnosisArmed) {
            showStatus('Hypnosis: describe who ' + hypnosisState.listener + ' becomes.');
        }
        showMode();
    }

    // Chooses or leaves Hypnosis. Leaving it forgets a first Enter that was waiting for its confirmation.
    function setHypnosisArmed(armed) {
        lineMode.hypnosisArmed = armed && hypnosisState.offered;
        hypnosisConfirmText = '';
    }

    // Hypnosis on Enter: the first press arms the text, a second press on the same text sends it to the plugin.
    function submitHypnosis(text) {
        if (hypnosisState.busy) {
            showStatus('Hypnosis is still waiting for the server.');
            return;
        }
        if (text.length > HYPNOSIS_MAX) {
            showStatus('Keep the instruction under ' + HYPNOSIS_MAX + ' characters.');
            return;
        }
        if (hypnosisConfirmText !== text) {
            hypnosisConfirmText = text;
            showStatus('Press Enter again to hypnotise ' + hypnosisState.listener + '.');
            return;
        }
        hypnosisConfirmText = '';
        if (sendCommand({action: 'hypnosis', text: text, token: session.draftToken, opening: session.opening}) !== 'sent') {
            showStatus('Hypnosis did not reach the game.');
            return;
        }
        // One instruction, as in the original: the mode goes back to Standard and the box is emptied.
        clearDraft();
        setHypnosisArmed(false);
        showMode();
    }

    // Shows what the plugin says about Hypnosis for this opening: offered or not, Undo, and the busy state.
    function showHypnosis(data) {
        var value = data && typeof data === 'object' ? data : {};
        hypnosisState = {
            offered: value.offered === true,
            reason: typeof value.reason === 'string' ? value.reason : '',
            listener: typeof value.listener === 'string' ? value.listener : '',
            undo: value.undo === true,
            busy: value.busy === true
        };
        if (!hypnosisState.offered && lineMode.hypnosisArmed) {
            setHypnosisArmed(false);
            showMode();
        }
        hypnosisUndoButton.hidden = !hypnosisState.undo;
        hypnosisUndoButton.disabled = hypnosisState.busy;
        hypnosisUndoButton.title = hypnosisState.undo ? 'Put back ' + hypnosisState.listener + "'s core, backstory, occupation, personality, speech style and goals from before the Hypnosis" : '';
    }

    // Smart Wait: the next Enter sends what happens during the wait; the plugin opens the Wait menu and afterwards the
    // private narrator tells the player what happened. It needs no NPC to answer; the plugin offers it only when the
    // server takes it and a private narrator is chosen.
    function chooseSmartWait() {
        if (!smartWaitOffer.offered) {
            showStatus(smartWaitOffer.reason || 'Smart Wait is not available right now.');
            return;
        }
        if (lineMode.directArmed) {
            setDirectArmed(false);
        }
        lineMode.injectChat = false;
        lineMode.perform = false;
        lineMode.smartWait = true;
        updatePlaceholder();
        showMode();
        showStatus('Smart Wait: describe the wait, then press Enter.');
    }

    // Perform: the next Enter sends what the player's song is about; the plugin closes the chat and the server
    // composes the song, which the player's character then sings. It needs no NPC to answer.
    function choosePerform() {
        if (!performOffer.offered) {
            showStatus(performOffer.reason || 'Perform is not available right now.');
            return;
        }
        if (lineMode.directArmed) {
            setDirectArmed(false);
        }
        lineMode.injectChat = false;
        lineMode.smartWait = false;
        lineMode.perform = true;
        updatePlaceholder();
        showMode();
        showStatus('Perform: say what your song is about, then press Enter.');
    }

    // After a refusal, rearm the original action only if the same game still offers it.
    function finishAction(kind, retry) {
        if (kind === 'smartWait') {
            lineMode.smartWait = retry && smartWaitOffer.offered;
        } else {
            lineMode.perform = retry && performOffer.offered;
        }
        updatePlaceholder();
        showMode();
    }

    // Asks the plugin to address the in-game assistant ('assistant') or the NPCs again ('npc'). The plugin checks that
    // the server still offers the assistant; the chat stays open on the new target.
    function assistantCommand(choice) {
        if (session.draftToken === '') {
            showStatus('Load a game before asking the assistant.');
            return;
        }
        if (choice === 'assistant' && !lineMode.assistantState.offered) {
            showStatus('The assistant needs a newer server. Update CHIM in DwemerDistro.');
            return;
        }
        if (sendCommand({action: 'assistantTarget', target: choice, token: session.draftToken, opening: session.opening}) !== 'sent') {
            showStatus('The assistant choice did not reach CHIM.');
        }
    }

    // Shows what the plugin says about the in-game assistant for this opening: offered or not, addressed or not, and
    // the name the server configured. Without a name the toggle describes it instead of naming it.
    function showAssistant(data) {
        var value = data && typeof data === 'object' ? data : {};
        lineMode.assistantState = {
            offered: value.offered === true,
            active: value.offered === true && value.active === true,
            name: typeof value.name === 'string' ? value.name : ''
        };
        return lineMode.assistantState.active;
    }

    // Shows Spectator mode as the plugin reported it; anything but a boolean leaves the button pending and disabled.
    function showSpectator(enabled) {
        lineMode.spectating = enabled === true || enabled === false ? enabled : null;
        syncReplies();
        var pending = lineMode.spectating === null;
        var description = pending ? 'Waiting for the current setting.' : lineMode.spectating ?
            'On. NPCs act as if you were not there and do not hear your lines.' : 'Off. NPCs see and hear you as usual.';
        var spectatorChipText = '';
        if (lineMode.spectating === true) {
            spectatorChipText = 'On';
        } else if (lineMode.spectating === false) {
            spectatorChipText = 'Off';
        }
        spectatorStateChip.textContent = spectatorChipText;
        spectatorButton.className = 'focus-btn focus-btn-capture ' + (pending ? 'is-pending' : (lineMode.spectating ? 'is-on' : 'is-off'));
        spectatorButton.setAttribute('aria-pressed', pending ? 'mixed' : String(lineMode.spectating));
        spectatorButton.disabled = pending;
        spectatorButton.title = 'Spectator. ' + description;
        spectatorButton.setAttribute('aria-label', 'Spectator. ' + description);
    }

    // Asks the plugin for the other value and waits, disabled, for the value the server then holds.
    function toggleSpectator() {
        if (lineMode.spectating === null) {
            return;
        }
        var wanted = !lineMode.spectating;
        showSpectator(null);
        var result = sendCommand({action: 'spectator', enabled: wanted, opening: session.opening});
        if (result !== 'sent') {
            showSpectator(!wanted);
            showStatus(result === 'missing' ? 'The chat is not connected to the game.' : 'Spectator did not reach CHIM. Press it again to retry.');
        }
    }

    // Arms or disarms Director Mode for this opening: Enter then gives a Director instruction, as the chip shows.
    function setDirectArmed(armed) {
        lineMode.directArmed = armed;
        directorChip.hidden = !armed;
        input.classList.toggle('is-director', armed);
        updatePlaceholder();
        if (armed) {
            lineMode.injectChat = false;
            lineMode.cheatMode = false;
            lineMode.autoChat = false;
            setHypnosisArmed(false);
        }
        showMode();
        if (armed) {
            showStatus('Director: Enter sends an instruction. Send sends a normal line.');
        }
    }

    // Wait, Perform and Director last at most one opening.
    function startActions(data) {
        lineMode.smartWait = false;
        smartWaitOffer = data.smartWait && typeof data.smartWait === 'object'
            ? {offered: data.smartWait.offered === true, reason: typeof data.smartWait.reason === 'string' ? data.smartWait.reason : ''}
            : {offered: false, reason: 'This CHIM version does not offer Smart Wait.'};
        lineMode.perform = false;
        performOffer = data.perform && typeof data.perform === 'object'
            ? {offered: data.perform.offered === true, reason: typeof data.perform.reason === 'string' ? data.perform.reason : ''}
            : {offered: false, reason: 'This CHIM version does not offer Perform.'};
        // Director Mode lasts for this opening only and needs the NPCs as the target.
        setDirectArmed(false);
    }

    // Refresh server capabilities while retaining choices that survive reopening.
    function startChatModes(data) {
        // Whether the server takes Cheat Mode lines right now. Cheat Mode stays chosen: the plugin refuses a line the
        // server cannot take, so a late handshake never needs the window reopened.
        playerCompliance = data.playerCompliance === true;
        // Auto Chat is offered only while the server writes the line; a mode chosen earlier is dropped otherwise.
        lineMode.autoChatAvailable = data.autoChat === true;
        lineMode.suggestionsAvailable = lineMode.autoChatAvailable && data.autoChatSuggestions === true;
        if (!lineMode.autoChatAvailable) {
            lineMode.autoChat = false;
        }
        showMode();
    }

    // Forget any partially confirmed instruction on reopening.
    function startHypnosis(data) {
        setHypnosisArmed(false);
        showHypnosis(data.hypnosis);
        showMode();
    }

    // Spectator mode, when the window opens and after a change; problem says why a change did not apply.
    window.chimChatSetSpectator = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || data.opening !== session.opening) {
            return;
        }
        showSpectator(data.enabled);
        if (typeof data.problem === 'string' && data.problem !== '') {
            showStatus(data.problem);
        }
    };

    window.chimChatSetHypnosis = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || data.opening !== session.opening) {
            return;
        }
        showHypnosis(data);
        if (typeof data.message === 'string' && data.message !== '') {
            showStatus(data.message);
        }
    };

    // The spectator toggle waits for the server setting.
    function bindSpectator() {
        spectatorButton.addEventListener('click', toggleSpectator);
    }

    // Undo uses the opening and listener the plugin last confirmed.
    function bindUndo() {
        hypnosisUndoButton.addEventListener('click', function () {
            if (hypnosisState.busy || !hypnosisState.undo) {
                return;
            }
            if (sendCommand({action: 'hypnosisUndo', token: session.draftToken, opening: session.opening}) !== 'sent') {
                showStatus('Undo did not reach the game.');
            }
        });
    }

    return {
        lineMode, chooseMode, setDirectArmed, showAssistant, startActions, startChatModes, startHypnosis,
        submitHypnosis, finishAction, bindSpectator, bindUndo
    };
};
