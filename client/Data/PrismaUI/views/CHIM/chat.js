/*
 * CHIM chat window behaviour.
 *
 * Web -> native: window.chimChatCommand(json), registered by the plugin, with
 *   {"action": "send", "text", "token", "page", "request", "opening"}  the player's line (Enter or Send)
 *   {"action": "query", "page", "request", "opening"}  asks again for the outcome of a line still waited on
 *   {"action": "close", "opening"}     Esc or the close button
 *   {"action": "cancel", "token", "opening"}  the Cancel reply button
 *   {"action": "menu", "opening"}      the title: the chat closes and the CHIM menu opens
 *   {"action": "soulgaze", "token", "opening"}  the Soulgaze button: Describe Scene (page version 14)
 *   {"action": "continue", "token", "opening"}  Continue Speaking: the NPC keeps talking (page version 30)
 *   {"action": "hypnosis", "text", "token", "opening"}  Hypnosis: rewrites the answering NPC's core, backstory, occupation, personality, speech style and goals
 *     from text, sent only after a second Enter on the same text (page version 32)
 *   {"action": "hypnosisUndo", "token", "opening"}  puts back that NPC's profile from before the last Hypnosis
 * The target's "hypnosis" {"offered", "reason", "listener", "undo", "busy"} says whether Hypnosis is offered (and why
 * not) and whether Undo is; window.chimChatSetHypnosis(json) sends the same with "page", "opening" and "message"
 * (a status line, "" for none) whenever it changes.
 *   {"action": "smartWait", "text", "token", "page", "request", "opening"}  Smart Wait (page version 32, below)
 *   {"action": "perform", "text", "token", "page", "request", "opening"}  Perform: the player's character sings a song about
 *     text (one line, at most 300 bytes). Armed and settled like Smart Wait; chimChatSetTarget carries "perform"
 *     {"offered", "reason"}. On "accepted" the chat closes and the server composes the song.
 *   {"action": "soulgaze", "token", "opening"}  the Soulgaze button: Describe Scene (page version 14); from page
 *     version 30 it may carry "kind": "describe", "capture" or "portrait" (see below)
 * token is the opaque load token of the last chimChatSetTarget; the plugin refuses a line or cancel
 * whose token is not the game being played, so text typed for a previous game is never sent. opening
 * is the one given by the last chimChatSetTarget; a command of an earlier opening is ignored. page is
 * this page's random id and request a number that only grows within the page; each request is decided
 * at most once, so a repeated or late line is never sent twice.
 * Native -> web:
 *   window.chimChatAddLine(json)   {"speaker", "text", "kind": "player" | "npc" | "system", "context"}
 *   window.chimChatSetTarget(json) {"name", "token", "opening", "page"}  who answers, shown when the window opens;
 *     opening is a whole number above 0 as text and token "" or such a number; a target that is malformed
 *     or not of a newer opening than the last is ignored
 *   window.chimChatSetStatus(json) {"text"}  a status line such as "Waiting for Lydia..."; "" hides it
 *   window.chimChatSendResult(json) {"page", "request", "opening", "outcome"}  outcome of a send:
 *     "accepted" (queued for the server, not yet answered), "not_ready", "not_sent", "other_game" or
 *     "not_received" (it never reached the game and never will). An optional "refusal" gives the reason for "not_sent".
 * The target's narrator data carries "selected" (null when no narrator is selected), "object" (the id of a narrator
 * talked to without selecting it, or "") and optionally "addressed" {"id", "history"}.
 * Layout (page version 12): the page follows the original CHIM chatbox. While closed only the Recent Context
 * viewer shows, bottom left by default, with the public lines of chimChatAddLine. chimChatSetTarget opens the focused
 * window and moves that same panel under it; chimChatClearNarrator, sent when the game closes the chat, moves
 * it back. The private narrator, its status and its transcripts appear only in the focused window, never in
 * the viewer. Original controls CHIM lacks are disabled in the page and have no handlers.
 * Recent Context of one game (page version 13): "context" is the local load epoch a line is shown in, a
 * whole number as text. window.chimChatClearContext(json) {"context"}, sent when a load or a new
 * game starts, empties the public Recent Context and its Jump To Latest button; a line of an earlier context
 * that arrives afterwards is dropped. window.chimChatSetContextVisible(json) {"page", "visible"} shows or
 * hides the idle viewer only: the focused window always includes the Recent Context. Neither touches the
 * private narrator, its cue or a typed draft. A newer load clears only the previous game's send warning.
 * Soulgaze (page version 14): chimChatSetTarget carries "soulgaze" {"offered", "reason", "listener"}. The
 * Soulgaze button is enabled only when offered is true; listener names the NPC who would answer the scene,
 * read when the window opened, and reason says why Soulgaze is not offered. The button is the original's
 * Describe Scene, the one Soulgaze action CHIM offers, and is sent at most once per opening. The plugin
 * closes the chat and starts the capture once the game runs again, for that NPC only; when it refuses, the
 * chat stays open and the status line says why.
 * Group conversation (page version 15): window.chimChatSetGroup(json) {"page", "opening", "token", "limit",
 * "choices": [{"rid", "name", "selected"}], "connection", "cell", "target"} lists the NPCs nearby who can join,
 * members first, and who would answer now. A list for another page, opening or token is ignored. Each NPC is a
 * checkbox; pressing it sends {"action": "group", "rid", "selected", "token", "opening", "connection",
 * "cell"}, with the list's server connection and player cell, and waits for the next list,
 * which the plugin sends after checking the NPC again. While it waits the group is aria-busy and takes no
 * presses; with no list after a few seconds the roster takes presses again. A refusal the plugin shows on
 * the status line during the wait is cleared by a later choice that succeeds, if still shown. Only members answer and follow up; the plugin ends the
 * group when the player changes cell, the game is loaded or the server connection is replaced.
 * Standing scene note (page version 39): the Scene Note popout holds the playthrough's one standing note, which every
 * NPC reads until it is cleared. Web -> native: {"action": "standingNoteSave", "text", "token", "opening"} and
 * {"action": "standingNoteClear", "token", "opening"}. Native -> web: window.chimChatSetStandingNote(json) {"page",
 * "opening", "status": "ready" | "error", "text" (string or null), "director" (whether Director Mode is on)}, sent
 * when the window opens and after each save or clear. The short-lived notes below are now only Inject & Chat's.
 * Continue Speaking sits in the title bar beside who answers and closes the chat once the plugin queued it.
 * Who answers tabs (page version 38): the Scene drawer's NPCs tab holds the group conversation and its Narrator tab
 * lists the narrators. Pressing one sends {"action": "narratorPick", "narrator", "token", "opening", "checkpoint"}:
 * the plugin addresses it, and the chat stays open. The full narrator editor sits under Manage narrators in that tab.
 * Private talk (page version 46): pressing a narrator other than the selected one talks to it in private without
 * selecting it. The target's narrator "object" then names that ordinary narrator and
 * "addressed" carries its own history; "selected" stays the active narrator, which keeps its automatic lines.
 * The Talking badge follows "object" when set, else "selected". Make active ({"action": "narratorSelect"}) is the
 * only way the page changes the selected narrator.
 * Narrator chorus (page version 47): the narrator data's "chorus" lists the chorus members (the selected narrator,
 * shown as the lead voice, then the narrators invited on the Narrators page) and is empty unless the server takes
 * the chorus. With two or more members the Narrator tab adds "Everyone in the chorus", which sends
 * {"action": "narratorPick", "narrator": "group", ...}. While "group" is true the chorus is addressed: lines go with
 * "target": "group", the server picks the member each line is for (the lead voice by default) and others may add a
 * reaction. "chorusHistory" holds the chorus's shared lines, each with its speaker, for the transcript.
 * Direct (page version 17): {"action": "direct", "text", "token", "page", "request", "opening"} sends the line as a
 *   Director instruction to the NPCs, settled by chimChatSendResult like a typed line. No narrator change.
 * Director scene note (page version 20 on its own branch, merged in 21): a public note, written in its own box
 * behind the Scene Note button, never the message box or a narrator draft. Web -> native: {"action": "sceneNote",
 * "text", "token", "page", "request", "opening"} and {"action": "sceneNoteQuery", "page", "request", "opening"},
 * numbered apart from lines. Native -> web:
 * window.chimChatSceneNoteResult(json) {"page", "request", "opening", "outcome", "message"}, outcome "posting"
 * (queued, not answered yet), "posted" (the server confirmed it), "refused", "unavailable", "unconfirmed" (no clear
 * answer), "not_sent", "not_ready", "other_game" or "not_received". Only "posted" is shown as a success.
 * Page version 43 removes local conversation controls. The server owns turn policy.
 * Page version 44 removes the local web editor pairing and its staged-edit review. Narrator settings are
 * edited on the server's Narrators page and reach the game when a save loads. The narrator form's Profile is a choice
 * of the server's profiles: window.chimChatSetNarratorProfiles(json) {"page", "opening", "token", "profiles":
 * [{"id", "label"}]} is sent once per opening; until it arrives, or when the read fails, the choice holds Default and
 * the narrator's stored profile ID.
 * One-line shortcuts (page version 28): "@text" sends once the game confirms the private narrator,
 *   ">text" sends a Director instruction and "((text))" fills the Scene Note box.
 * Line delivery (page version 29): chimChatSetTarget also carries "speechMode" ("whisper", "normal" or "shout") and
 * "playerMood" ("neutral" or one of MOODS below), how the player's next ordinary typed or spoken line is delivered.
 * Web -> native: {"action": "lineDelivery", "speech" | "mood", "opening"} for the Speech and Mood controls, answered by
 * window.chimChatSetLineDelivery(json) {"page", "opening", "speech", "mood"} with what is in use, which is only then
 * shown. Speech mode and Mood are the original chatbox's dropdowns, and so is LLM Model: the plugin
 * Spectator (page version 45): the plugin sends window.chimChatSetSpectator(json) {"page", "opening", "enabled", "problem"}
 * when the window opens and after a change; enabled is true, false or null while the server has not reported it. A press
 * sends {"action": "spectator", "enabled", "opening"} with the value wanted. While it is on, a line to the NPCs is not
 * sent, except a Cheat Mode line or Inject & Chat; the server refuses one anyway.
 * sends window.chimChatSetModel(json) {"page", "opening", "mode", "modes", "problem"} when the window opens and after
 * {"action": "llmMode", "mode", "opening"}; modes is the server's chat modes [{"key", "name", "icon", "color"}], whose
 * tiles go before the fixed Rotate tile, mode is one of their keys, "rotate", or "" while the server has not said, and
 * problem says why a choice did not apply. A line typed as "!!text" or "%text" to the NPCs is sent with "speech"
 * ("shout" or "whisper") in its send command, for that line alone. The Position buttons move the window to the
 * top, centre or bottom; the choice is kept in this page's storage, never sent. The plugin also sends it unasked when a line used a whisper or shout, since Speech then returns to Normal;
 * Mood stays until the player changes it. Push-to-talk lines use the same choice. Neither is sent to the server for a
 * Soulgaze scene, an observation, a book summary, Rechat or the narrator.
 * Delete Events (page version 30): the original chatbox's "Last 5/10/20/50/100" choice and Delete button, and a delete
 * button on each player and NPC line of the focused window's Recent Context. Each sends only on a second press within
 * DELETE_CONFIRM_MS. Web -> native: {"action": "deleteEvents", "count", "token", "opening", "request"} and {"action":
 * "deleteLine", "kind", "text", "lineKey", "token", "opening", "request"}. The plugin looks up the line by its
 * event, player chain or NPC message in this game's saved history. The server deletes
 * only what it allows and keeps lines from before the loaded save or still used by a memory. It answers once with
 * window.chimChatDeleteResult(json) {"page", "opening", "request", "mode", "outcome", "deleted": [{"kind", "text"}],
 * "message", ...} and adds the message to the Recent Context as a system line; the deleted lines are taken out of it.
 * One delete runs at a time.
 * Soulgaze menu and Vanilla Dialogue (page version 30): the Soulgaze button is the original's dropdown again. Its
 * "soulgaze" data also carries "capture" and "portrait" (booleans) with "captureReason" and "portraitReason"; each
 * action is enabled only when offered. {"action": "soulgaze", "kind", "token", "opening"} sends Capture Visual
 * Description ("capture", the player's location), Update Targeted NPC Portrait ("portrait", the NPC who would
 * answer, named by "listener") or Describe Scene ("describe", the same as no kind). Any of them closes the chat, so
 * one is sent at most once per opening. window.chimChatSetVisualContext(json) {"page", "opening", "state":
 * "stored" | "missing" | "unknown", "location"} sets the dot on the trigger: filled when the location has a stored
 * visual description, a hollow ring when it has none, dim while the server has not said. chimChatSetTarget also
 * carries "vanillaDialogue" (true, false or null while unknown), the per-save Vanilla Dialogue switch. Its button
 * stays disabled until a boolean is reported; a press sends {"action": "vanillaDialogue", "enabled", "opening"} with
 * the value wanted, and the button waits, disabled, for window.chimChatSetVanillaDialogue(json) {"page", "opening",
 * "enabled"} with the value in use.
 * Smart Wait (page version 32): the Mode dropdown's Smart Wait arms the next Enter only. chimChatSetTarget carries
 * "smartWait" {"offered", "reason"}; a press while it is not offered shows the reason. The line is sent as
 * {"action": "smartWait", "text", "token", "page", "request", "opening"} (one line, at most 500 bytes) and settled by
 * chimChatSendResult like a typed line, so a refusal keeps the text. Once sent the mode returns to Standard. On
 * "accepted" the plugin closes the chat and opens the game's Wait menu; the scene goes with that wait's time.skip,
 * and once the wait has finished the selected private narrator tells only the player what happened.
 * Streamlined layout (page version 31): no new command. The focused Recent Context moves into #chat-log-slot inside
 * the window instead of under it. The Scene drawer (targets, group, Profile menu, Add BGL, Wait Here) and the Advanced
 * drawer (LLM Model, Vanilla Dialogue, private narrator, position, Delete Events, Halt AI Actions) open
 * from the title bar buttons, Ctrl+[ and Ctrl+]; this page keeps which were open in its own storage,
 * never sent. More holds Direct, Scene Note and Cancel reply. A chip set away from its default is lit.
 * Close, Custom mood, Group and Random (page version 30): "speechMode" and "speech" may also be "close", the original's
 * close-range talk the nearby group hears, and a line typed as "%%text" sends "speech": "close". "playerMood" and
 * "mood" may be "custom", a mood the player typed, whose text is "playerMoodCustom" in chimChatSetTarget and
 * "customMood" in chimChatSetLineDelivery ("" for any other mood). The Custom tile opens a text box; Use sends
 * {"action": "lineDelivery", "mood": "custom", "customMood", "opening"} with the text as one line of 1 to
 * CUSTOM_MOOD_MAX characters.
 * Icon toolbar (no protocol change, so the page version stays): Speech mode, Mode and Mood are icon-only chips that
 * show the icon of the choice in use, copied from its tile; the name is the chip's tooltip and screen-reader text,
 * and a click opens the same list, each tile with its icon and name. Standard mode reads "Talk". The message box
 * says "Whisper something to ..." (or close, or shout) while that speech mode is set for the next line. Continue Speaking, Soulgaze and More are icon buttons with accessible names.
 * Cheat Mode (page version 32): chimChatSetTarget also carries "playerCompliance", true when the server takes Cheat
 * Mode lines. While the Mode dropdown's Cheat Mode is chosen, or for one line typed as "#text", a send to the NPCs
 * carries "compliance": "obey": the line is a direction the NPC acts out ("Alva feels hot"), with an offered action or,
 * where the server offers it, a console command the game runs (no protocol change for that: the plugin adds it). The
 * server never voices, shows or records it as the player's words. "playerCompliance" is only a hint, since the server may answer after the window opened: the page still sends
 * the line, and the plugin, which knows the current connection, refuses it with a status line and the text kept.
 * Auto Chat (page version 32): chimChatSetTarget also carries "autoChat", true while the server writes Auto Chat lines.
 * A send to the NPCs may then carry "autoChat": "1" (the Auto Chat mode, or a line typed as "**text"): the server
 * turns the typed instruction into the player character's line and the NPC answers that line.
 * Version 33 joined Cheat Mode, Auto Chat and Hypnosis, which each shipped as version 32 alone, and version 34 added
 * Smart Wait to that join. Neither changed the narrator protocol.
 * Narrator review fixes (page version 35): the target's "narrator" data also carries "automaticProblem" ("" or one line
 * the Private narrator panel shows while the game lacks the player update hook every automatic narrator feature needs)
 * and "retire" (true when the server takes retire). Retire, beside Select narrator, is shown only with "retire" true and
 * never for the shipped default narrator; it asks in the panel first and then sends {"action": "narratorRetire",
 * "narrator", "checkpoint", "token", "opening"}. The chat closes once the retire is queued; the next opening shows the
 * manifest without that entry. The transcript is labelled with the narrator whose history it is.
 * In-game assistant (page version 36): chimChatSetTarget carries "assistant" {"offered", "active", "name"}; name is the
 * one the server configured, or "" when it sent none. Only with "offered" true does the page show the Assistant mode
 * tile, and read "?text" as a line for the assistant. The tile sends
 * {"action": "assistantTarget", "target": "assistant" | "npc", "token", "opening"}; the plugin switches and the chat
 * stays open. While "active" is true the draft target is "assistant" and a send carries "target":
 * "assistant". A "?text" line is sent with "target": "assistant" whoever is addressed, and the plugin keeps the
 * assistant as the target afterwards. Without "offered", "?" stays plain text. The answer arrives as a
 * chimChatAddLine of kind "assistant", shown like a system line under the server's name and never deletable.
 * Page version 41: Make this an NPC moved to the CHIM menu; the scene description is the Scene drawer's Description tab
 * (the standing scene note above); Delete Events and Halt AI Actions sit under the message box.
 */
(function () {
    'use strict';

    // An opening, or a token other than "", as the plugin writes it: a whole number above 0 as text.
    var NUMBER_PATTERN = /^[1-9][0-9]*$/;

    // A context as the plugin writes it: the local load epoch, a whole number as text (0 before any game).
    var CONTEXT_PATTERN = /^(0|[1-9][0-9]{0,19})$/;

    var input = document.getElementById('chat-input');
    var closeButton = document.getElementById('chat-close');
    var status = document.getElementById('chat-status');
    var statusSource = '';
    var waitButton = document.getElementById('chat-wait');
    var followButton = document.getElementById('chat-follow');
    var haltButton = document.getElementById('chat-halt');
    // Halt asks for a second press within this time; the first press only arms it.
    var HALT_CONFIRM_MS = 4000;
    var HALT_LABEL = 'Halt AI Actions';
    var haltArmTimer = 0;
    // The focused window; hidden while the game has the keyboard.
    var chat = document.getElementById('focus-chatbox-modal');

    // Keep native IDs as strings. All callbacks read the current opening and draft, even on re-entry.
    var session = {pageId: makePageId(), opening: '', draftToken: '', draftTarget: 'npc'};
    window.chimChatPageId = session.pageId;

    // A random id for this page load; crypto when the browser has it.
    function makePageId() {
        var id = '';
        if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
            var bytes = new Uint32Array(4);
            window.crypto.getRandomValues(bytes);
            for (var i = 0; i < bytes.length; i++) {
                id += bytes[i].toString(16);
            }
        } else {
            id = Math.random().toString(16).slice(2) + Date.now().toString(16);
        }
        return id.slice(0, 64);
    }

    // Sends a command to the plugin. Returns 'sent', 'missing' when the plugin's function is absent (a
    // browser preview: the command is only logged), or 'failed' when the call threw, so it is unknown
    // whether the plugin got it.
    function sendCommand(command) {
        if (typeof window.chimChatCommand !== 'function') {
            if (command.action !== 'direct' && command.action !== 'sceneNote' && !command.action.startsWith('narrator') && !(command.action === 'send' && command.target !== 'npc')) {
                console.log('chimChatCommand', command);
            }
            return 'missing';
        }
        try {
            window.chimChatCommand(JSON.stringify(command));
            return 'sent';
        } catch (error) {
            console.log('chimChatCommand failed');
            return 'failed';
        }
    }

    // Puts Halt back to its first press: the label and the armed look go, and nothing is sent.
    function disarmHalt() {
        clearTimeout(haltArmTimer);
        haltArmTimer = 0;
        haltButton.classList.remove('is-confirming');
        haltButton.textContent = HALT_LABEL;
    }

    // Track which notice is visible so a late reply cannot clear a newer, unrelated one.
    function showStatus(text, source = '') {
        if (!chat.hidden) { window.chimAnnounce('status', session.opening + ':' + text, text, true); }
        status.textContent = text;
        statusSource = source;
    }

    // Only a successful send or a change of draft context retires the send warning.
    function clearSendWarning() {
        if (statusSource === 'send') {
            showStatus('');
        }
    }

    // Reads the plugin's JSON argument; anything malformed is ignored.
    function parse(json) {
        try {
            var value = JSON.parse(json);
            return value && typeof value === 'object' ? value : null;
        } catch (error) {
            return null;
        }
    }

    // True when newOpening is a later opening than current ('' before the first). Compared as text, by
    // length and then digit by digit, so numbers too large for JavaScript keep their precision.
    function isNewerOpening(newOpening, current) {
        if (newOpening.length !== current.length) {
            return newOpening.length > current.length;
        }
        return newOpening > current;
    }

    // UTF-8 length of text, counted by hand so an engine without TextEncoder still checks it.
    function utf8Length(text) {
        var length = 0;
        for (var i = 0; i < text.length; i++) {
            var code = text.charCodeAt(i);
            if (code < 0x80) {
                length += 1;
            } else if (code < 0x800) {
                length += 2;
            } else if (code >= 0xD800 && code <= 0xDBFF && i + 1 < text.length) {
                length += 4;
                i++;
            } else {
                length += 3;
            }
        }
        return length;
    }

    // Factories install the native callbacks. Cross-feature events run after all owners exist.
    var components = window.ChimChat;
    var controls = components.createControls(session, {
        chat, parse, sendCommand, showStatus, updatePlaceholder
    });
    var {setDrawerOpen, bindTileSelector, showTileChoice, modeSelector, deleteSelector} = controls;
    var targets = components.createTargets(session, {
        chat, parse, sendCommand, showStatus, status, CONTEXT_PATTERN, syncReplies,
        refreshTargetName: function (name, chosen, targetsOnly) { composer.refreshTargetName(name, chosen, targetsOnly); },
        setReplyTarget: function (rid, role) { composer.setReplyTarget(rid, role); }
    });
    var {targetTabs, showTargetTab} = targets;
    var narrator = components.createNarrator(session, {
        chat, parse, sendCommand, showStatus, NUMBER_PATTERN, isNewerOpening, setDrawerOpen,
        refreshFoldSummaries: controls.refreshFoldSummaries, targetTabs, showTargetTab
    });
    var notes = components.createSceneNotes(session, {
        parse, sendCommand, showStatus, utf8Length, input, clearDraft, setDrawerOpen, targetTabs, showTargetTab,
        updateTalkControls: function () { composer.updateTalkControls(); },
        requestContinue: function (request) { composer.requestContinue(request); }
    });
    var modes = components.createModes(session, {
        parse, sendCommand, showStatus, input, clearDraft, syncReplies, updatePlaceholder, modeSelector, showTileChoice,
        armDirector: function () { composer.armDirector(); },
        chooseNarrator: narrator.chooseNarrator, narratorCommand: narrator.narratorCommand,
        setSceneNoteOpen: notes.setSceneNoteOpen
    });
    var composer = components.createInput(session, {
        chat, input, parse, sendCommand, showStatus, clearSendWarning, utf8Length, npcTab: targetTabs[0],
        speechPrefix: controls.speechPrefix, lineMode: modes.lineMode, setDirectArmed: modes.setDirectArmed,
        submitHypnosis: modes.submitHypnosis, finishAction: modes.finishAction,
        draftRecipient: narrator.draftRecipient, narratorCommand: narrator.narratorCommand,
        reviewNote: notes.reviewNote, injectAndChat: notes.injectAndChat
    });

    // Keep the original event order across the Scene tabs, narrator editor and public log.
    targets.bindGroup();
    targets.bindTabs();
    narrator.bindEditor();
    var transcript = components.createTranscript(session, {
        chat, parse, sendCommand, showStatus, isNewerOpening, CONTEXT_PATTERN, clearSendWarning,
        historyChanged: composer.historyChanged, deleteSelector, bindTileSelector, showTileChoice,
        closeTileMenu: controls.closeTileMenu
    });

    // Recheck suggestions when the active tab or mode changes.
    function syncReplies() {
        composer.syncReplies();
    }

    // Mode and speech changes both affect the next line.
    function updatePlaceholder() {
        composer.updatePlaceholder();
    }

    // A note or a hypnosis instruction consumes the draft just like a manual edit.
    function clearDraft() {
        composer.clearDraft();
    }

    // Reject late closes before hiding the current conversation or clearing a draft switch.
    window.chimChatClearNarrator = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || typeof data.opening !== 'string' || !NUMBER_PATTERN.test(data.opening) ||
            (data.opening !== session.opening && !isNewerOpening(data.opening, session.opening))) {
            return;
        }
        session.opening = data.opening;
        // The game closed the chat: only the public Recent Context stays, back in the idle viewer.
        narrator.setNarratorPanelOpen(false, false);
        controls.closeSoulgaze();
        chat.hidden = true;
        composer.cancelSwitch();
        composer.clearReplyTarget();
        targets.stopRefresh();
        transcript.setContextPlacement(false);
        narrator.showNarrator(null);
        narrator.acknowledgeCueOffer();
    };

    // Shows who will answer and puts the cursor in the text box. A draft typed for another load is
    // cleared, with any line still waited on; a draft of the same load is kept when the window is
    // closed and opened again, and a line still waited on is asked about again. A malformed, repeated
    // or late target is ignored before anything changes, so it never clears a newer draft or moves the
    // page back to an earlier opening, whose commands the plugin would ignore.
    window.chimChatSetTarget = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || typeof data.opening !== 'string' || !NUMBER_PATTERN.test(data.opening) || !isNewerOpening(data.opening, session.opening)
            || typeof data.token !== 'string' || (data.token !== '' && !NUMBER_PATTERN.test(data.token))) {
            return;
        }
        transcript.updatePortrait(data);
        narrator.hideCue();
        chat.hidden = false;
        composer.clearReplyTarget();
        targets.startRefresh();
        transcript.setContextPlacement(true);
        var token = data.token;
        var currentTarget = 'npc';
        // The assistant is shown before the narrator data, so the Mode badge and the toggle agree from the start.
        if (modes.showAssistant(data.assistant)) {
            currentTarget = 'assistant';
        } else if (data.narrator && data.narrator.active && data.narrator.group === true) {
            currentTarget = 'group';
        } else if (data.narrator && data.narrator.active) {
            // An addressed object answers instead of the selected narrator, which stays selected.
            var activeId = typeof data.narrator.object === 'string' && data.narrator.object !== '' ? data.narrator.object : data.narrator.selected;
            var definition = typeof activeId === 'string' ? data.narrator.definitions[activeId] : null;
            currentTarget = definition ? activeId + '/' + definition.definition_id : '';
        }
        // A scene note belongs to one game: another game's note is cleared and no longer waited on. Within the
        // same game it survives a target change, since it is not addressed to anyone.
        if (token !== session.draftToken) {
            notes.resetNotes();
        }
        var switching = composer.changeDraft(token, currentTarget);
        session.opening = data.opening;
        disarmHalt();
        transcript.disarmDeleteEvents();
        // The game's own target, shown in the Current Target tile and the read-only Targets rail. It also
        // decides whether Send and Direct have anyone to answer.
        composer.showTargetName(typeof data.name === 'string' && data.name !== '' ? data.name : '', currentTarget === 'npc');
        targets.resetPicking();
        modes.startActions(data);
        var waitName = typeof data.waitListener === 'string' ? data.waitListener : '';
        waitButton.disabled = waitName === '';
        waitButton.title = waitName === '' ? 'Look at an AI-enabled NPC, then open the chat' : 'Tell ' + waitName + ' to wait here';
        followButton.disabled = waitName === '';
        followButton.title = waitName === '' ? 'Look at an AI-enabled NPC, then open the chat' : 'Tell ' + waitName + ' to follow you';
        controls.startDelivery(data);
        modes.startChatModes(data);
        notes.checkPendingNote();
        narrator.startNarrator(data);
        controls.startSoulgaze(data);
        modes.startHypnosis(data);
        transcript.showVanillaDialogue(data.vanillaDialogue);
        if (data.narratorStatus) {
            showStatus(data.narratorStatus, 'narrator');
        } else if (statusSource === 'narrator') {
            showStatus('');
        }
        targets.resetGroup();
        composer.resumeDraft(switching);
    };

    // Shows or hides the status line under the conversation.
    window.chimChatSetStatus = function (json) {
        var data = parse(json);
        var text = data && typeof data.text === 'string' ? data.text : '';
        // A refused target change reports its reason here instead of opening the narrator.
        composer.refuseSwitch(text);
        showStatus(text);
        targets.recordGroupStatus(text);
    };

    targets.bindList();
    composer.bindEdits();
    notes.bindEditor();
    composer.bindSend();

    // Escape dismisses one layer at a time, using key codes for the in-game browser.
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            if (controls.closeActiveMenu() || narrator.closeActivePanel()) {
                return;
            }
            sendCommand({action: 'close', opening: session.opening});
        }
    });

    narrator.bindPanel();
    document.addEventListener('click', function (event) {
        narrator.closeOutsidePanel(event);
        controls.closeOutsideMenus(event);
    });

    controls.bindSoulgaze();
    transcript.bindVanilla();
    transcript.bindPrivateThoughts();
    modes.bindSpectator();

    closeButton.addEventListener('click', function () {
        sendCommand({action: 'close', opening: session.opening});
    });

    // The title opens the CHIM menu: the plugin closes the chat first. A typed draft is kept as on close.
    document.getElementById('chat-menu').addEventListener('click', function () {
        sendCommand({action: 'menu', opening: session.opening});
    });

    // Wait Here closes the chat once the plugin took it; Halt keeps it open and says what happens.
    followButton.addEventListener('click', function () {
        sendCommand({action: 'follow', token: session.draftToken, opening: session.opening});
    });
    waitButton.addEventListener('click', function () {
        sendCommand({action: 'wait', token: session.draftToken, opening: session.opening});
    });
    // Halt ends every order CHIM gave an NPC, so the first press only arms it and says so; a second press
    // within HALT_CONFIRM_MS sends it. Focus stays on the button, so Enter twice also confirms.
    haltButton.addEventListener('click', function () {
        if (!haltButton.classList.contains('is-confirming')) {
            haltButton.classList.add('is-confirming');
            haltButton.textContent = 'Confirm';
            haltArmTimer = setTimeout(disarmHalt, HALT_CONFIRM_MS);
            showStatus('Press Confirm to stop all AI replies and orders.');
            return;
        }
        disarmHalt();
        sendCommand({action: 'halt', token: session.draftToken, opening: session.opening});
        input.focus();
    });
    haltButton.addEventListener('blur', disarmHalt);

    transcript.bindDeletion();
    bindTileSelector(modeSelector, modes.chooseMode);
    composer.bindContinue();
    controls.bindDelivery();
    modes.bindUndo();
    controls.bindDrawers();

    // Report compatibility only after the page can receive commands and handle Escape.
    window.chimChatVersion = 50;
}());
