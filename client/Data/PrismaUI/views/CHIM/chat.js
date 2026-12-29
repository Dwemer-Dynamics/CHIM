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

    // Oldest lines are removed beyond this many, so the page never grows without limit.
    var MAX_LINES = 100;
    // Outcomes the plugin may report; anything else is ignored and the line stays waited on.
    var OUTCOMES = ['accepted', 'not_ready', 'not_sent', 'other_game', 'not_received'];
    // An opening, or a token other than "", as the plugin writes it: a whole number above 0 as text.
    var NUMBER_PATTERN = /^[1-9][0-9]*$/;

    // A context as the plugin writes it: the local load epoch, a whole number as text (0 before any game).
    var CONTEXT_PATTERN = /^(0|[1-9][0-9]{0,19})$/;

    var log = document.getElementById('chat-log');
    var logEmpty = document.getElementById('focus-chatbox-story-empty');
    var logNewButton = document.getElementById('focus-chatbox-story-new');
    var sendButton = document.getElementById('chat-send');
    // Director instructions (> or Director Mode) need an NPC target and someone listening.
    var directBlocked = true;
    var input = document.getElementById('chat-input');
    var target = document.getElementById('chat-target');
    var closeButton = document.getElementById('chat-close');
    var status = document.getElementById('chat-status');
    var statusSource = '';
    var waitButton = document.getElementById('chat-wait');
    var followButton = document.getElementById('chat-follow');
    var haltButton = document.getElementById('chat-halt');
    // The original chatbox's dropdowns: a trigger showing the choice in use as a badge, and a list of tiles.
    // attribute is the data attribute that names each tile's value.
    function tileSelector(key, attribute) {
        var list = document.getElementById('chat-' + key + '-options');
        return {
            toggle: document.getElementById('chat-' + key + '-toggle'),
            badge: document.getElementById('chat-' + key + '-current'),
            list: list,
            tiles: Array.prototype.slice.call(list.querySelectorAll('.chatbox-option-tile')),
            attribute: attribute
        };
    }
    var speechSelector = tileSelector('speech', 'speech');
    var moodSelector = tileSelector('mood', 'mood');
    var modelSelector = tileSelector('model', 'model');
    var deleteSelector = tileSelector('delete', 'count');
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
    var modeSelector = tileSelector('mode', 'chatmode');
    var continueButton = document.getElementById('chat-continue');
    // The Mode badge's colour for each mode that can be in use. Event Inject only opens the Scene Note, so it is never shown.
    var MODE_BADGES = {standard: 'standard', narrator: 'narrator', assistant: 'narrator', director: 'director', inject_chat: 'director', cheat: 'cheat', auto_chat: 'autochat', hypnosis: 'hypnosis', smart_wait: 'director', perform: 'director'};
    // The in-game assistant (page version 36): whether the server offers it, whether it is the target, and the name the
    // server configured ('' when none). The toggle and the mode tile stay hidden unless it is offered.
    var assistantState = {offered: false, active: false, name: ''};
    // Hypnosis: whether the plugin offers it for this opening's NPC ({offered, reason, listener, undo, busy}), whether it
    // is chosen, and the text a first Enter armed; a second Enter on that same text sends it, then Standard is back.
    var hypnosisState = {offered: false, reason: '', listener: '', undo: false, busy: false};
    var hypnosisArmed = false;
    var hypnosisConfirmText = '';
    var HYPNOSIS_MAX = 500;
    var hypnosisUndoButton = document.getElementById('chat-hypnosis-undo');
    // True while Inject & Chat is chosen: Enter posts the line as a scene note, then the NPC reacts. Kept for this page.
    var injectChat = false;
    // Smart Wait (page version 32): the next Enter sends a scene description for the Wait menu, once.
    var smartWait = false;
    var smartWaitOffer = {offered: false, reason: ''};
    var SMART_WAIT_MAX_BYTES = 500;
    // Perform: the next Enter sends what the player's song is about, once.
    var perform = false;
    var performOffer = {offered: false, reason: ''};
    var PERFORM_MAX_BYTES = 300;
    // The scene note request Inject & Chat posted; once that note is posted the NPC is asked to go on.
    var injectNoteRequest = '';
    // True while Cheat Mode is chosen: each line to the NPCs carries "compliance": "obey". Kept for this page.
    var cheatMode = false;
    // Whether the server took Cheat Mode lines when the window opened. Only a hint: the plugin decides at send time.
    var playerCompliance = false;
    // True while Auto Chat is chosen: each line to the NPCs is an instruction the server turns into the player's line.
    var autoChat = false;
    // Whether the server writes Auto Chat lines, as the plugin last reported; the mode and ** are offered only then.
    var autoChatAvailable = false;
    var suggestions = document.getElementById('chat-suggestions');
    var replies = document.getElementById('chat-replies');
    var refresh = document.getElementById('chat-refresh');
    var suggestionsAvailable = false;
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
    // The Soulgaze menu uses the same dropdown; its tiles are actions, never a choice that stays selected.
    var soulgazeSelector = tileSelector('soulgaze', 'soulgazeAction');
    // Every dropdown, so opening one closes the others and Esc or an outside click closes any.
    var TILE_SELECTORS = [speechSelector, modeSelector, moodSelector, modelSelector, deleteSelector, soulgazeSelector];
    // Until the plugin reports a choice, each line chip shows its default icon (the disabled chip is dimmed), never a blank circle.
    [[speechSelector, 'normal'], [modeSelector, 'standard'], [moodSelector, 'neutral']].forEach(function (pair) {
        var slot = pair[0].toggle.querySelector('.chat-chip-icon');
        var fallback = pair[0].list.querySelector('[data-' + pair[0].attribute + '="' + pair[1] + '"] svg');
        if (slot && fallback && slot.innerHTML === '') {
            slot.innerHTML = fallback.outerHTML;
        }
    });
    // The window position buttons, and the key this page keeps the choice under in its own storage.
    var positionButtons = Array.prototype.slice.call(document.querySelectorAll('.focus-chatbox-position-btn'));
    var POSITION_STORAGE_KEY = 'chim_chat_position';
    var POSITIONS = ['top', 'center', 'bottom'];
    var directorChip = document.getElementById('chat-director-chip');
    // Halt asks for a second press within this time; the first press only arms it.
    var HALT_CONFIRM_MS = 4000;
    var HALT_LABEL = 'Halt AI Actions';
    var haltArmTimer = 0;
    // True while the NPCs are the target and the plugin named nobody who would answer.
    var nobodyListening = false;
    // The target name last shown, for the message box's placeholder.
    var targetLabel = '';
    var targetTimer;
    var picking = false;
    var awaitingPick = false;
    // True for an opening Director Mode made: Enter sends a Director instruction instead of a line.
    var directArmed = false;
    // The chat modes the server lists, [{key, name, icon, color}], in its order; Rotate is the fixed tile after them.
    var modelModes = [];
    // The mode in use; '' until the plugin reports it.
    var modelMode = '';
    // Tile icons by the icon names the server accepts for a chat mode; another name shows the chat icon.
    var MODEL_ICONS = {
        chat: '<path d="M4 5h16v10H9.5L4 19.2z"/>',
        bolt: '<path d="M13 2 4 14h7l-1 8 9-12h-7z"/>',
        shield: '<path d="M12 3 4 7v5c0 4.6 3.4 8.2 8 9 4.6-.8 8-4.4 8-9V7z"/><path d="M8.5 12.5 11 15l4.5-5"/>',
        flask: '<path d="M9 3h6M10 3v6L4.6 18.6A1.6 1.6 0 0 0 6 21h12a1.6 1.6 0 0 0 1.4-2.4L14 9V3"/><path d="M7.5 15h9"/>',
        star: '<path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1-4.4-4.3 6.1-.9z"/>',
        feather: '<path d="M20 4C13 4 8 9 8 16l-3 4"/><path d="M8 16h6M11 12h6"/>',
        crown: '<path d="m3 8 4.5 4L12 5l4.5 7L21 8l-2 11H5z"/>',
        scroll: '<path d="M7 4h11v13a3 3 0 0 1-3 3H6a3 3 0 0 1-3-3v-1h11v1a3 3 0 0 0 3 3"/><path d="M7 4a3 3 0 0 0-3 3v1h3"/>'
    };
    // Badge colours of the modes the page styles; any other mode uses its own colour, if it has one.
    var MODEL_BADGES = {standard: 'standard', fast: 'fast', powerful: 'powerful', experimental: 'experimental', rotate: 'rotate'};
    // True from an LLM Model choice until the plugin answers, so only that answer writes the status line.
    var modelAsked = false;
    // The speech modes and moods the plugin accepts, with their labels. The server compares them exactly.
    var SPEECH_LABELS = {whisper: 'Whisper', close: 'Close', normal: 'Normal', shout: 'Shout'};
    // The message box's placeholder while a speech mode other than Standard is set for the next line.
    var SPEECH_PLACEHOLDERS = {whisper: 'Whisper something to ', close: 'Say something close to ', shout: 'Shout something to '};
    var MOODS = ['neutral', 'happy', 'sad', 'angry', 'fearful', 'surprised', 'disgusted', 'calm', 'amused', 'proud',
        'grateful', 'hopeful', 'worried', 'ashamed', 'affectionate', 'curious'];
    // The mood the plugin reports while a typed mood is in use, and the most characters that mood may have.
    var CUSTOM_MOOD = 'custom';
    var CUSTOM_MOOD_MAX = 80;
    // The speech mode and mood the plugin last said are in use; '' before it said. customMood is the typed
    // mood's text while playerMood is CUSTOM_MOOD, '' otherwise.
    var speechMode = '';
    var playerMood = '';
    var customMood = '';
    var moodCustomForm = document.getElementById('chat-mood-custom');
    var moodCustomInput = document.getElementById('chat-mood-custom-text');
    var moodCustomError = document.getElementById('chat-mood-custom-error');
    // True from a press of Speech or Mood until the plugin answers, so only that answer writes the status line.
    var deliveryAsked = false;
    // Game token the text in the box was typed for; kept as a string, never as a number.
    var draftToken = '';
    var draftTarget = 'npc';
    // Opening given by the plugin when the window last opened; '' before the first opening.
    var opening = '';
    // Random id of this page load, so outcomes meant for an earlier page never match.
    var pageId = makePageId();
    window.chimChatPageId = pageId;
    // The focused window; hidden while the game has the keyboard.
    var chat = document.getElementById('focus-chatbox-modal');
    var chatShell = document.getElementById('focus-chatbox-shell');
    // The open chat owns the conversation and both drawer toggles.
    var chatLogSlot = document.getElementById('chat-log-slot');
    var DRAWERS = {
        scene: {
            panel: document.getElementById('chat-scene-drawer'),
            opener: document.getElementById('chat-scene-toggle'),
            storageKey: 'chim_chat_drawer_scene'
        },
        advanced: {
            panel: document.getElementById('chat-advanced-drawer'),
            opener: document.getElementById('chat-advanced-toggle'),
            storageKey: 'chim_chat_drawer_advanced'
        }
    };
    // The Recent Context panel and the idle viewer it lives in while the chat is closed.
    var context = document.getElementById('chim-chatbox');
    var contextViewer = document.getElementById('chim-chatbox-viewer');
    var contextToggle = document.getElementById('focus-chatbox-context-toggle');
    // Minimised only for this page load and only while focused, as in the original; never stored.
    var contextCollapsed = false;
    // Newest accepted public context; older lines and resets are no longer shown.
    var contextToken = '0';
    var narratorCue = document.getElementById('narrator-cue');
    // Clear also advances the receipt so a delayed show cannot resurrect a retired cue.
    var latestCue = '';
    var offeredCue = '';
    var cueTimer = 0;
    var cueTicket = null;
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

    var narratorPanel = document.getElementById('narrator-panel');
    var narratorToggle = document.getElementById('narrator-toggle');
    var narratorToggleName = document.getElementById('narrator-toggle-name');
    // The NPCs and Narrator tabs of Who answers (page version 38), and the Narrator tab's list of narrators to talk to.
    var targetTabs = [document.getElementById('chat-tab-npcs'), document.getElementById('chat-tab-narrator'), document.getElementById('chat-tab-description')];
    var targetPanels = {'chat-tab-npcs': document.getElementById('chat-tabpanel-npcs'), 'chat-tab-narrator': document.getElementById('chat-tabpanel-narrator'),
        'chat-tab-description': document.getElementById('chat-tabpanel-description')};
    var narratorList = document.getElementById('chat-narrator-list');
    var narratorNote = document.getElementById('chat-narrator-note');
    // Whether the narrator answered when the list was last drawn, so the tab follows only a change.
    var narratorWasActive = null;
    var narratorToggleMode = document.getElementById('narrator-toggle-mode');
    var narratorSlot = document.getElementById('narrator-panel-slot');
    var narratorPanelTitle = document.getElementById('narrator-panel-title');
    var narratorForm = document.getElementById('narrator-form');
    var narratorSelect = document.getElementById('narrator-select');
    var narratorDefinition = document.getElementById('narrator-definition');
    var narratorTarget = document.getElementById('narrator-target');
    var narratorComment = document.getElementById('narrator-comment');
    var narratorHistory = document.getElementById('narrator-history');
    var narratorProfile = document.getElementById('narrator-profile');
    // The server's profiles for the narrator form's Profile choice, as {id, label}; empty until the plugin sends them.
    var narratorProfiles = [];
    var narratorUpdate = document.getElementById('narrator-update-profile');
    var narratorRetire = document.getElementById('narrator-retire');
    var narratorRetireConfirm = document.getElementById('narrator-retire-confirm');
    var narratorRetireQuestion = document.getElementById('narrator-retire-question');
    var narratorRetireYes = document.getElementById('narrator-retire-yes');
    var narratorRetireNo = document.getElementById('narrator-retire-no');
    var narratorAutomatic = document.getElementById('narrator-automatic');
    var narratorHistoryLabel = document.getElementById('narrator-history-label');
    // The shipped default narrator; the server refuses to retire it, so Retire is never offered for it.
    var DEFAULT_NARRATOR_ID = '6e617272-6174-4f72-8d65-6661756c7401';
    var narratorFields = ['name', 'personality', 'background', 'style', 'voice'];
    var narratorState = null;

    var soulgazeButton = soulgazeSelector.toggle;
    var soulgazeNote = document.getElementById('chat-soulgaze-note');
    var soulgazeDot = document.getElementById('chat-soulgaze-status-dot');
    var soulgazeStatusText = document.getElementById('chat-soulgaze-status-text');
    var soulgazeCaptureTile = document.getElementById('chat-soulgaze-capture');
    var soulgazePortraitTile = document.getElementById('chat-soulgaze-portrait');
    var soulgazeDescribeTile = document.getElementById('chat-soulgaze-describe');
    var SOULGAZE_UNAVAILABLE = 'Soulgaze is unavailable here.';
    var SOULGAZE_KINDS = ['capture', 'portrait', 'describe'];
    // The opening whose Soulgaze action was sent; every action closes the chat, so that opening sends no second one.
    var soulgazeSentOpening = '';
    // What the plugin last said about the current location's stored snapshot.
    var visualContextState = 'unknown';
    var visualContextLocation = '';
    // Why no Soulgaze action is offered in this opening, or '' when one is.
    var soulgazeUnavailable = SOULGAZE_UNAVAILABLE;

    var vanillaButton = document.getElementById('chat-vanilla-dialogue');
    var vanillaStateChip = document.getElementById('chat-vanilla-dialogue-state');
    // The per-save Vanilla Dialogue switch as the plugin reported it; null while unknown or while a change waits.
    var vanillaEnabled = null;
    var spectatorButton = document.getElementById('chat-spectator');
    var spectatorStateChip = document.getElementById('chat-spectator-state');
    // Spectator mode as the server reported it; null while unknown or while a change waits.
    var spectating = null;

    var groupBox = document.getElementById('chat-group');
    var groupCount = document.getElementById('chat-group-count');
    var groupEnd = document.getElementById('chat-group-end');
    var groupEnding = false;
    var groupChoices = [];
    var groupLimit = 0;
    var GROUP_NO_ANSWER = 'The game did not answer the group choice. Press it again to retry.';
    var GROUP_SEND_FAILED = 'The group conversation could not be changed. Reopen the chat to try again.';
    // How long a choice waits for the plugin's next list before the roster takes presses again. A choice
    // names the state wanted, so pressing again after this only repeats the same request.
    var GROUP_WAIT_MS = 4000;
    var RID_PATTERN = /^[0-9A-Fa-f]{1,8}$/;
    // True from a toggle until the plugin's next list, so one press is never sent twice.
    var groupBusy = false;
    var groupWaitTimer = 0;
    // A status line the plugin showed while a choice waited: its reason for refusing that choice.
    var groupWaitStatus = '';
    // The status line last shown for a refused group choice. A later choice that succeeds clears it, but
    // only while it is still the status shown, so a newer, unrelated status line is never wiped.
    var groupStatus = '';
    // The server connection and player cell of the list shown, sent back with a choice so the plugin can
    // refuse one made in the list of a replaced connection or another cell.
    var groupConnection = '';
    var groupCell = '';

    // Keep the header, announcement and composer in sync with the game.
    function showTargetName(name, automatic) {
        var label = automatic && name ? 'Auto' : name;
        if (!chat.hidden && draftTarget === 'npc') {
            var spoken = 'Nobody';
            if (label && automatic) {
                spoken = 'Auto';
            } else if (label) {
                spoken = 'Talking to ' + label;
            }
            window.chimAnnounce('target', opening + ':' + label, spoken);
        }
        target.textContent = label || 'Nobody';
        target.classList.toggle('no-target', !name);
        // The title bar's presence dot is dimmed while nobody would answer.
        target.parentElement.classList.toggle('is-empty', !name);
        target.title = label;
        nobodyListening = !name && draftTarget === 'npc';
        targetLabel = automatic ? '' : name;
        updateTalkControls();
        updatePlaceholder();
    }

    // The empty message box says who is listening and what Enter does.
    function updatePlaceholder() {
        if (smartWait) {
            input.placeholder = 'Describe what happens while you wait. Enter opens the Wait menu.';
        } else if (perform) {
            input.placeholder = 'Say what your song is about. Enter starts composing it.';
        } else if (nobodyListening) {
            input.placeholder = 'Nobody nearby can hear you. Look at an NPC and open the chat again.';
        } else if (directArmed) {
            input.placeholder = 'Give the NPCs a Director instruction. Enter sends it; Send sends a normal line.';
        } else if (draftTarget === 'npc' && SPEECH_PLACEHOLDERS[speechMode]) {
            // A whisper, close talk or shout for the next line says so where you type it.
            input.placeholder = SPEECH_PLACEHOLDERS[speechMode] + (targetLabel || 'the NPCs') + '...';
        } else if (cheatMode && draftTarget === 'npc') {
            input.placeholder = 'Cheat Mode: say what ' + (targetLabel || 'the NPC') + ' feels, says or does. Enter sends.';
        } else if (draftTarget === 'npc' && !targetLabel) {
            input.placeholder = 'Say something...';
        } else if (draftTarget === 'assistant') {
            input.placeholder = 'Ask ' + (assistantState.name || 'the assistant') + ' about CHIM or DwemerDistro. Enter sends.';
        } else {
            input.placeholder = 'Say something to ' + (targetLabel || 'the narrator') + '...';
        }
    }

    // These shortcuts have their own destination even when the NPC list is empty.
    function worksWithoutNpc(shortcut) {
        return shortcut && (shortcut.kind === 'narrator' || shortcut.kind === 'sceneNote' ||
            (shortcut.kind === 'assistant' && assistantState.offered));
    }

    // A line still waited on keeps Send, which then asks about it. Director always needs an NPC.
    function updateTalkControls() {
        var silent = nobodyListening && !pending;
        sendButton.disabled = silent && !worksWithoutNpc(readShortcut(input.value.replace(/[\r\n]+/g, ' ').trim()));
        directBlocked = draftTarget !== 'npc' || silent;
        continueButton.disabled = draftTarget !== 'npc' || nobodyListening;
        if (directBlocked && directArmed) {
            setDirectArmed(false);
        }
    }

    // The Mode badge follows what is in use: the private narrator as the target, an armed Direct, or Inject & Chat.
    // Repeated Scene snapshots must not spend tokens. Retain one pair across unchanged openings.
    function syncReplies(force) {
        var enabled = suggestionsAvailable && !chat.hidden && autoChat && draftTarget === 'npc' && !smartWait && !perform &&
            !spectating && !nobodyListening && !pending && !input.value && targetTabs[0].getAttribute('aria-selected') === 'true';
        var key = enabled && replyRid ? [draftToken, replyRid, historyRevision].join(':') : '';
        if (!force && key === replyKey) { return; }
        replyKey = key;
        if (replyRequest && !chat.hidden) {
            sendCommand({action: 'cancelSuggestions', opening: opening});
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
            var result = sendCommand({action: 'suggest', request: replyRequest, page: pageId, opening: opening,
                token: draftToken, rid: replyRid, role: replyRole, previous: key === cachedKey ? cachedPair.join('\n') : ''});
            if (result !== 'sent') {
                showReplies([]);
            } else if (replyRequest) {
                replyTimer = setTimeout(function () { showReplies([]); }, 10000);
            }
        }, 350);
    }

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
        if (data && replyRequest && data.request === replyRequest && data.page === pageId &&
            data.opening === opening && data.rid === replyRid) {
            showReplies(data.replies);
        }
    };

    function showMode() {
        var mode = 'standard';
        if (smartWait) {
            mode = 'smart_wait';
        } else if (perform) {
            mode = 'perform';
        } else if (draftTarget === 'assistant') {
            mode = 'assistant';
        } else if (draftTarget !== 'npc') {
            mode = 'narrator';
        } else if (directArmed) {
            mode = 'director';
        } else if (injectChat) {
            mode = 'inject_chat';
        } else if (cheatMode) {
            mode = 'cheat';
        } else if (autoChat) {
            mode = 'auto_chat';
        } else if (hypnosisArmed) {
            mode = 'hypnosis';
        }
        showTileChoice(modeSelector, mode, MODE_BADGES[mode]);
        syncReplies();
        modeSelector.tiles.forEach(function (tile) {
            if (tile.dataset.chatmode === 'assistant') {
                tile.hidden = !assistantState.offered;
                tile.disabled = !assistantState.offered;
            }
            if (tile.dataset.chatmode === 'auto_chat') {
                tile.disabled = !autoChatAvailable;
                tile.title = autoChatAvailable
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
        if (smartWait || perform) {
            smartWait = false;
            perform = false;
            updatePlaceholder();
            showMode();
        }
        if (mode === 'event_inject') {
            setSceneNoteOpen(true, false);
            return;
        }
        if (mode === 'narrator') {
            if (draftTarget === 'npc' || draftTarget === 'assistant') {
                if (narratorTarget.disabled || !narratorState || narratorState.active) {
                    showStatus('No narrator selected. Pick one under Edit Narrators.');
                } else {
                    narratorCommand('narratorTarget', {target: 'narrator'});
                }
            }
            return;
        }
        if (mode === 'assistant') {
            if (draftTarget !== 'assistant') {
                assistantCommand('assistant');
            }
            return;
        }
        if (mode === 'hypnosis' && !hypnosisState.offered) {
            showStatus(hypnosisState.reason || 'Hypnosis is not offered here.');
            return;
        }
        // Every other mode talks to the NPCs: a private narrator target is left first.
        if (draftTarget !== 'npc') {
            narratorCommand('narratorTarget', {target: 'npc'});
        }
        if (mode === 'auto_chat' && !autoChatAvailable) {
            showStatus('Auto Chat needs a newer server. Update CHIM in DwemerDistro.');
            return;
        }
        injectChat = mode === 'inject_chat';
        cheatMode = mode === 'cheat';
        autoChat = mode === 'auto_chat';
        setHypnosisArmed(mode === 'hypnosis');
        if (mode === 'director') {
            if (directBlocked) {
                showStatus(draftTarget === 'npc' ? 'Nobody nearby can hear you.' : 'Switch back to the NPCs first.');
            } else {
                setDirectArmed(true);
            }
        } else if (directArmed) {
            setDirectArmed(false);
        }
        if (injectChat) {
            showStatus('Inject & Chat: type an event. The NPC reacts.');
        }
        if (cheatMode) {
            showStatus(playerCompliance
                ? 'Cheat Mode: the NPC acts out what you type. Your text is not spoken or remembered.'
                : 'Cheat Mode may not be ready. Your line is kept.');
        }
        updatePlaceholder();
        if (autoChat) {
            showStatus(suggestionsAvailable ? 'Choose a reply or type what you want to say.'
                : 'Auto Chat: type the gist. Your character phrases it.');
        }
        if (hypnosisArmed) {
            showStatus('Hypnosis: describe who ' + hypnosisState.listener + ' becomes.');
        }
        showMode();
    }

    // Chooses or leaves Hypnosis. Leaving it forgets a first Enter that was waiting for its confirmation.
    function setHypnosisArmed(armed) {
        hypnosisArmed = armed && hypnosisState.offered;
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
        if (sendCommand({action: 'hypnosis', text: text, token: draftToken, opening: opening}) !== 'sent') {
            showStatus('Hypnosis did not reach the game.');
            return;
        }
        // One instruction, as in the original: the mode goes back to Standard and the box is emptied.
        input.value = '';
        editRevision++;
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
        if (!hypnosisState.offered && hypnosisArmed) {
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
        if (directArmed) {
            setDirectArmed(false);
        }
        injectChat = false;
        perform = false;
        smartWait = true;
        updatePlaceholder();
        showMode();
        showStatus('Smart Wait: describe the wait, then press Enter.');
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
        var sent = {kind: 'smartWait', request: String(nextRequest++), value: input.value, token: draftToken, revision: editRevision, needsCheck: false};
        pending = sent;
        var result = sendCommand({action: 'smartWait', text: text, token: sent.token, page: pageId, request: sent.request, opening: opening});
        if (pending === sent && result !== 'sent') {
            pending = null;
            showStatus('Smart Wait did not reach the game. Your scene was kept.');
            return;
        }
        smartWait = false;
        updatePlaceholder();
        showMode();
    }

    // Perform: the next Enter sends what the player's song is about; the plugin closes the chat and the server
    // composes the song, which the player's character then sings. It needs no NPC to answer.
    function choosePerform() {
        if (!performOffer.offered) {
            showStatus(performOffer.reason || 'Perform is not available right now.');
            return;
        }
        if (directArmed) {
            setDirectArmed(false);
        }
        injectChat = false;
        smartWait = false;
        perform = true;
        updatePlaceholder();
        showMode();
        showStatus('Perform: say what your song is about, then press Enter.');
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
        var sent = {kind: 'perform', request: String(nextRequest++), value: input.value, token: draftToken, revision: editRevision, needsCheck: false};
        pending = sent;
        var result = sendCommand({action: 'perform', text: text, token: sent.token, page: pageId, request: sent.request, opening: opening});
        if (pending === sent && result !== 'sent') {
            pending = null;
            showStatus('Perform did not reach the game. Your topic was kept.');
            return;
        }
        perform = false;
        updatePlaceholder();
        showMode();
    }

    // Continue Speaking: the NPC a typed line would reach keeps talking. The plugin says why when it cannot.
    // afterNote is the request of the scene note Inject & Chat just posted: the plugin names that note to the
    // server, so the NPC reacts to it instead of only carrying on the conversation.
    function requestContinue(afterNote) {
        if (draftTarget !== 'npc') {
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
        var command = {action: 'continue', token: draftToken, opening: opening};
        if (afterNote) {
            command.page = pageId;
            command.note = afterNote;
        }
        if (sendCommand(command) !== 'sent') {
            showStatus('Continue Speaking did not reach the game.');
        }
    }

    // Inject & Chat: the line goes into the scene note box and is posted from there, so it keeps the note's own
    // checks and receipt. The NPC is asked to go on only once the server confirmed the note.
    function injectAndChat(text) {
        if (draftTarget !== 'npc') {
            showStatus('Switch back to the NPCs first.');
            return;
        }
        if (notePending) {
            showStatus('Still waiting for the server to confirm your last scene note.');
            return;
        }
        input.value = '';
        editRevision++;
        postInjectNote(text);
        injectNoteRequest = notePending ? notePending.request : '';
        if (notePending) {
            showStatus('Posting your scene note...');
        } else if (input.value === '') {
            // Not sent: the line goes back into the message box, so it is not lost.
            input.value = text;
        }
    }

    // Keep the confirmed membership until the plugin replies.
    function setGroupWaiting(waiting) {
        clearTimeout(groupWaitTimer);
        groupWaitTimer = 0;
        groupBusy = waiting;
        groupBox.setAttribute('aria-busy', waiting ? 'true' : 'false');
        if (waiting) {
            groupWaitStatus = '';
            groupCount.dataset.idle = groupCount.textContent;
            groupCount.textContent = 'Updating...';
            groupWaitTimer = setTimeout(groupWaitExpired, GROUP_WAIT_MS);
        }
    }

    // No list came back, as when the plugin refuses a choice made after the game changed. The roster takes
    // presses again as it was drawn; the plugin's reason stays on the status line, or one is shown.
    function groupWaitExpired() {
        var reason = groupWaitStatus;
        // A removal that got no answer stops End; the members left stay listed.
        groupEnding = false;
        groupEnd.disabled = false;
        setGroupWaiting(false);
        if (chat.hidden) {
            return;
        }
        groupCount.textContent = groupCount.dataset.idle || '';
        if (reason === '') {
            reason = GROUP_NO_ANSWER;
            showStatus(reason);
        }
        groupStatus = reason;
    }

    // Settles a group-local status line when the plugin's list answers a choice: a status shown during the
    // wait was the plugin's refusal and stays; with none the choice succeeded, so an earlier refusal still
    // on the status line is cleared.
    function settleGroupStatus() {
        if (!groupBusy) {
            return;
        }
        if (groupWaitStatus !== '') {
            groupStatus = groupWaitStatus;
        } else if (groupStatus !== '') {
            if (status.textContent === groupStatus) {
                showStatus('');
            }
            groupStatus = '';
        }
    }

    // End removes one confirmed member per reply. Stop on refusal or timeout.
    groupEnd.addEventListener('click', function () {
        var first = groupChoices.find(function (choice) { return choice.selected; });
        if (!groupBusy && first) {
            groupEnding = true;
            groupEnd.disabled = true;
            chooseGroupMember(first.rid, false);
        }
    });

    function chooseGroupMember(rid, selected) {
        if (groupBusy) { return; }
        setGroupWaiting(true);
        if (sendCommand({action: 'group', rid: rid, selected: selected, token: draftToken, opening: opening,
            connection: groupConnection, cell: groupCell}) !== 'sent') {
            groupWaitStatus = GROUP_SEND_FAILED;
            showStatus(GROUP_SEND_FAILED);
            groupWaitExpired();
        }
    }

    function narratorCommand(action, data) {
        if (draftToken === '') {
            showStatus('Load a game before using the narrator.');
            return false;
        }
        var checkpoint = narratorState && typeof narratorState.checkpoint === 'string' ? narratorState.checkpoint : '';
        var command = Object.assign({action: action, token: draftToken, opening: opening, checkpoint: checkpoint}, data);
        if (sendCommand(command) !== 'sent') {
            showStatus('The narrator action did not reach CHIM.');
            return false;
        }
        return true;
    }

    // Asks the plugin to address the in-game assistant ('assistant') or the NPCs again ('npc'). The plugin checks that
    // the server still offers the assistant; the chat stays open on the new target.
    function assistantCommand(choice) {
        if (draftToken === '') {
            showStatus('Load a game before asking the assistant.');
            return;
        }
        if (choice === 'assistant' && !assistantState.offered) {
            showStatus('The assistant needs a newer server. Update CHIM in DwemerDistro.');
            return;
        }
        if (sendCommand({action: 'assistantTarget', target: choice, token: draftToken, opening: opening}) !== 'sent') {
            showStatus('The assistant choice did not reach CHIM.');
        }
    }

    // Shows what the plugin says about the in-game assistant for this opening: offered or not, addressed or not, and
    // the name the server configured. Without a name the toggle describes it instead of naming it.
    function showAssistant(data) {
        var value = data && typeof data === 'object' ? data : {};
        assistantState = {
            offered: value.offered === true,
            active: value.offered === true && value.active === true,
            name: typeof value.name === 'string' ? value.name : ''
        };
    }

    // Shows the selected narrator's transcript, or the own transcript of a narrator talked to in private
    // once the game has sent it. Only those histories are ever sent, so another ordinary definition chosen in the list
    // still shows the selected one's, and the label names whose transcript it is.
    function showNarratorHistory(id, entry) {
        narratorHistory.textContent = '';
        narratorHistoryLabel.textContent = 'History';
        // While the chorus is addressed its shared lines show instead, each with its speaker.
        if (narratorState && narratorState.active && narratorState.group && Array.isArray(narratorState.chorusHistory)) {
            narratorHistoryLabel.textContent = 'Chorus History';
            narratorState.chorusHistory.forEach(function (line) {
                var rows = typeof line === 'string' ? line.split('\n') :
                    (line && typeof line.speaker === 'string' && typeof line.body === 'string' ? [line.speaker + ': ' + line.body] : []);
                rows.forEach(function (text) {
                    var row = document.createElement('p');
                    row.textContent = text.replace(/^Player to /, 'You to ');
                    narratorHistory.appendChild(row);
                });
            });
            return;
        }
        var speaker = narratorState && narratorState.definitions[narratorState.selected];
        var lines = narratorState && Array.isArray(narratorState.history) ? narratorState.history : [];
        var addressed = narratorState && narratorState.addressed;
        var talkedTo = !!(entry && addressed && addressed.id === id && id !== narratorState.selected);
        if (talkedTo) {
            speaker = entry;
            lines = addressed && addressed.id === id && Array.isArray(addressed.history) ? addressed.history : [];
        }
        if (!speaker || !speaker.settings) {
            return;
        }
        lines.forEach(function (line) {
            if (line && typeof line.body === 'string') {
                var row = document.createElement('p');
                row.textContent = (line.role === 'player' ? 'You' : speaker.settings.name) + ': ' + line.body;
                narratorHistory.appendChild(row);
            }
        });
    }

    // Fills the narrator form's Profile choice: Server Default (no profile, so the server's fallback applies), then
    // the server's profiles, with selected (a profile ID or null) chosen. A stored ID the list lacks is still offered,
    // so saving never changes it unasked.
    function showNarratorProfileChoices(selected) {
        var choices = [{id: null, label: 'Server Default'}].concat(narratorProfiles);
        if (Number.isInteger(selected) && !narratorProfiles.some(function (item) { return item.id === selected; })) {
            choices.push({id: selected, label: ''});
        }
        narratorProfile.textContent = '';
        choices.forEach(function (item) {
            var option = document.createElement('option');
            option.value = item.id === null ? '' : String(item.id);
            option.textContent = item.label === '' ? 'Profile ' + item.id : item.label;
            narratorProfile.appendChild(option);
        });
        narratorProfile.value = Number.isInteger(selected) ? String(selected) : '';
    }

    function populateNarratorDefinition() {
        var id = narratorDefinition.value;
        var entry = narratorState && narratorState.definitions[id];
        var settings = entry ? entry.settings : {};
        narratorFields.forEach(function (field) {
            var value = settings[field];
            document.getElementById('narrator-' + field).value = typeof value === 'string' ? value : '';
        });
        showNarratorProfileChoices(Number.isInteger(settings.profile_id) ? settings.profile_id : null);
        narratorSelect.disabled = !id || id === (narratorState && narratorState.selected);
        narratorUpdate.hidden = !entry || id !== narratorState.selected;
        var saved = document.getElementById('narrator-dynamic-values');
        saved.textContent = '';
        var profile = !narratorUpdate.hidden && narratorState.dynamicProfile;
        saved.hidden = !profile || Object.keys(profile).length === 0;
        if (!saved.hidden) {
            saved.textContent = 'Last dynamic update in this save. Only enabled fields are used.';
            ['personality', 'style', 'goals'].forEach(function (key) {
                if (!profile[key]) return;
                var line = document.createElement('div');
                line.textContent = key.charAt(0).toUpperCase() + key.slice(1) + ': ' + profile[key];
                saved.appendChild(line);
            });
        }
        narratorRetire.hidden = !(narratorState && narratorState.retire === true && entry && id !== DEFAULT_NARRATOR_ID);
        hideRetireConfirm();
        showNarratorHistory(id, entry);
    }

    function hideRetireConfirm() {
        narratorRetireConfirm.hidden = true;
        narratorRetireQuestion.textContent = '';
    }

    // Shows one tab of Who answers; the tab is only where the player looks, who answers changes on a pick.
    function showTargetTab(tab, focus) {
        var menu = targetList && targetList.querySelector('.scene-profile[aria-expanded="true"]');
        if (menu && tab !== targetTabs[0]) { menu.click(); }
        targetTabs.forEach(function (each) {
            var on = each === tab;
            each.setAttribute('aria-selected', on ? 'true' : 'false');
            each.tabIndex = on ? 0 : -1;
            targetPanels[each.id].hidden = !on;
        });
        syncReplies();
        if (focus) {
            tab.focus();
        }
    }

    // The Narrator tab: one button per narrator. Pressing one talks
    // to it without making it the active narrator; pressing the one answering goes back to the NPCs. The chat
    // stays open.
    function showNarratorList() {
        narratorList.textContent = '';
        var group = !!(narratorState && narratorState.active && narratorState.group);
        var answering = narratorState && narratorState.active && !group ? (narratorState.object || narratorState.selected) : null;
        var ids = narratorState ? Object.keys(narratorState.definitions).filter(function (id) {
            var entry = narratorState.definitions[id];
            return entry && entry.settings && typeof entry.settings.name === 'string';
        }) : [];
        // The whole chorus comes first, once two narrators are in it.
        var chorus = narratorState && Array.isArray(narratorState.chorus) ? narratorState.chorus : [];
        var entries = (chorus.length >= 2 ? ['group'] : []).concat(ids);
        entries.forEach(function (id) {
            var entry = id === 'group' ? {settings: {name: 'Everyone in the chorus'}} : narratorState.definitions[id];
            var talking = id === 'group' ? group : answering === id;
            var item = document.createElement('li');
            var button = document.createElement('button');
            var name = document.createElement('span');
            var badge = document.createElement('span');
            button.type = 'button';
            button.className = 'chatbox-target-item chatbox-group-member';
            button.setAttribute('aria-pressed', talking ? 'true' : 'false');
            button.title = talking ? 'Talk to the NPCs again' : (id === 'group' ? 'Talk to every narrator in the chorus' : 'Talk to ' + entry.settings.name);
            name.className = 'chatbox-target-name';
            name.textContent = entry.settings.name;
            badge.className = 'chatbox-target-distance';
            badge.setAttribute('aria-hidden', 'true');
            badge.textContent = talking ? '✓ Talking' : 'Talk';
            button.appendChild(name);
            button.appendChild(badge);
            button.addEventListener('click', function () {
                if (talking) {
                    narratorCommand('narratorTarget', {target: 'npc'});
                } else {
                    narratorCommand('narratorPick', {narrator: id});
                }
            });
            item.appendChild(button);
            narratorList.appendChild(item);
        });
        if (!narratorState) {
            narratorNote.textContent = 'Load a game to talk to a narrator.';
        } else if (ids.length === 0) {
            narratorNote.textContent = 'No narrator yet. Create one under Edit Narrators.';
        } else {
            narratorNote.textContent = '';
        }
        narratorNote.hidden = narratorNote.textContent === '';
        // A switch to or from the narrator brings its tab along; otherwise the tab the player chose stays.
        var anyActive = !!(narratorState && narratorState.active);
        if (narratorWasActive !== anyActive) {
            showTargetTab(anyActive ? targetTabs[1] : targetTabs[0], false);
        }
        narratorWasActive = anyActive;
    }

    function showNarrator(data) {
        narratorState = data && typeof data.definitions === 'object' && data.definitions ? data : null;
        narratorDefinition.textContent = '';
        narratorDefinition.add(new Option('New Narrator', ''));
        var shown = '';
        if (narratorState) {
            Object.keys(narratorState.definitions).forEach(function (id) {
                var entry = narratorState.definitions[id];
                if (entry && entry.settings && typeof entry.settings.name === 'string') {
                    narratorDefinition.add(new Option(entry.settings.name, id));
                }
            });
            var addressedObject = narratorState.active && !narratorState.group && typeof narratorState.object === 'string' ? narratorState.object : '';
            shown = addressedObject || (typeof narratorState.selected === 'string' ? narratorState.selected : '');
        }
        narratorDefinition.value = shown;
        var hasSelected = !!(narratorState && typeof narratorState.selected === 'string');
        narratorTarget.disabled = !narratorState || (!narratorState.active && !hasSelected);
        narratorTarget.textContent = narratorState && narratorState.active ? 'Talk To NPCs' : 'Talk To Narrator';
        narratorComment.disabled = !hasSelected;
        // The Current Target sub-button and the popover header name the selected narrator and who answers.
        var selectedEntry = hasSelected ? narratorState.definitions[narratorState.selected] : null;
        var selectedName = selectedEntry && selectedEntry.settings && typeof selectedEntry.settings.name === 'string' ?
            selectedEntry.settings.name : '';
        var active = !!(narratorState && narratorState.active);
        narratorToggleName.textContent = selectedName || 'None selected';
        refreshFoldSummaries();
        narratorToggleMode.textContent = active ? 'Narrator' : 'NPCs';
        narratorToggleMode.classList.toggle('random', active);
        // The badge stays hidden: the narrator list row already says who is talking.
        narratorToggleMode.hidden = true;
        // An addressed narrator answers in place of the selected one, which stays selected.
        var addressedEntry = active && narratorState.object ? narratorState.definitions[narratorState.object] : null;
        var addressedName = addressedEntry && addressedEntry.settings && typeof addressedEntry.settings.name === 'string' ?
            addressedEntry.settings.name : '';
        var answeringNote = active ? 'Answering now' : '';
        if (addressedName) {
            answeringNote = 'Talking to ' + addressedName;
        }
        if (active && narratorState.group) {
            answeringNote = 'Talking to the chorus';
        }
        // The editor below already names the selected narrator, so the header keeps the panel name and the line
        // under it says only who answers, or what is missing.
        narratorPanelTitle.textContent = 'Narrator';
        if (!narratorState) {
            narratorSlot.textContent = 'Load a game to use the narrator';
        } else if (!selectedName) {
            narratorSlot.textContent = 'No narrator selected' + (answeringNote ? '. ' + answeringNote : '');
        } else {
            narratorSlot.textContent = answeringNote;
        }
        var automatic = narratorState && typeof narratorState.automaticProblem === 'string' ? narratorState.automaticProblem : '';
        narratorAutomatic.textContent = automatic;
        narratorAutomatic.hidden = automatic === '';
        populateNarratorDefinition();
        showNarratorList();
    }

    targetTabs.forEach(function (tab, index) {
        tab.addEventListener('click', function () { showTargetTab(tab, false); });
        tab.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
                event.preventDefault();
                var step = event.key === 'ArrowRight' ? 1 : targetTabs.length - 1;
                showTargetTab(targetTabs[(index + step) % targetTabs.length], true);
            }
        });
    });

    // Opens or closes the CHIM private narrator popover. Closing by keyboard or its close button gives
    // focus back to the Current Target sub-button; an outside click leaves focus where the player clicked.
    function setNarratorPanelOpen(open, returnFocus) {
        if (open) {
            setDrawerOpen('advanced', true);
            var fold = narratorPanel.closest('details');
            if (fold) {
                fold.open = true;
            }
        }
        narratorPanel.hidden = !open;
        narratorToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (!open && returnFocus) {
            narratorToggle.focus();
        }
    }

    // Enables one Soulgaze action tile, or disables it with the reason as its tooltip.
    function showSoulgazeAction(tile, offered, text, reason) {
        tile.disabled = !offered;
        tile.title = offered ? text : (reason || SOULGAZE_UNAVAILABLE);
    }

    // Shows which Soulgaze actions this opening offers, as the plugin read them when the window opened.
    // Anything malformed counts as not offered, and an opening that already sent an action offers none again.
    function showSoulgaze(data) {
        var fresh = !!data && soulgazeSentOpening !== opening;
        var describe = fresh && data.offered === true;
        var capture = fresh && data.capture === true;
        var portrait = fresh && data.portrait === true;
        var listener = fresh && typeof data.listener === 'string' ? data.listener : '';
        var reason = data && typeof data.reason === 'string' && data.reason !== '' ? data.reason : SOULGAZE_UNAVAILABLE;
        showSoulgazeAction(soulgazeDescribeTile, describe, 'Describe Scene: closes the chat and describes what you are looking at' +
            (listener ? ', for ' + listener + ' to comment on.' : '.'), reason);
        showSoulgazeAction(soulgazeCaptureTile, capture, 'Closes the chat and stores a snapshot of the current location.',
            data && typeof data.captureReason === 'string' ? data.captureReason : '');
        showSoulgazeAction(soulgazePortraitTile, portrait, 'Closes the chat and refreshes the portrait of ' +
            (listener || 'the NPC you are looking at') + '.', data && typeof data.portraitReason === 'string' ? data.portraitReason : '');
        var any = describe || capture || portrait;
        if (!any) {
            closeTileMenu(soulgazeSelector, false);
        }
        soulgazeButton.disabled = !any;
        soulgazeUnavailable = any ? '' : reason;
        renderSoulgazeStatus();
    }

    // The trigger always reads "Soulgaze"; the dot, its tooltip and the announced text carry whether the current
    // location has a stored snapshot. While no action is offered the tooltip says why instead.
    function renderSoulgazeStatus() {
        var place = visualContextLocation || 'the current location';
        var status = 'Snapshot status unknown for ' + place + '.';
        if (visualContextState === 'stored') {
            status = 'Snapshot stored for ' + place + '. Capture again to refresh it.';
        } else if (visualContextState === 'missing') {
            status = 'No snapshot stored for ' + place + '.';
        }
        soulgazeDot.className = 'soulgaze-status-dot is-' + visualContextState;
        soulgazeStatusText.textContent = status;
        soulgazeCaptureTile.textContent = visualContextState === 'stored' ? 'Refresh Snapshot' : 'Capture Snapshot';
        var text = soulgazeUnavailable || 'Soulgaze. ' + status;
        soulgazeButton.title = text;
        soulgazeNote.textContent = text;
    }

    // Sends one Soulgaze action once for this opening. The plugin closes the chat when it goes on; when the
    // command did not reach it, the chat stays as it was and the status line says so.
    function sendSoulgaze(kind) {
        var tile = soulgazeDescribeTile;
        if (kind === 'capture') {
            tile = soulgazeCaptureTile;
        } else if (kind === 'portrait') {
            tile = soulgazePortraitTile;
        }
        if (SOULGAZE_KINDS.indexOf(kind) < 0 || tile.disabled || soulgazeButton.disabled || soulgazeSentOpening === opening) {
            return;
        }
        var result = sendCommand({action: 'soulgaze', kind: kind, token: draftToken, opening: opening});
        if (result === 'sent') {
            soulgazeSentOpening = opening;
            soulgazeButton.disabled = true;
            return;
        }
        showStatus(result === 'missing' ? 'The chat is not connected to the game.' : 'Soulgaze did not reach CHIM. Press Soulgaze to try again.');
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
        var result = sendCommand({action: 'vanillaDialogue', enabled: wanted, opening: opening});
        if (result !== 'sent') {
            showVanillaDialogue(!wanted);
            showStatus(result === 'missing' ? 'The chat is not connected to the game.' : 'Vanilla Dialogue did not reach CHIM. Press it again to retry.');
        }
    }

    // Shows Spectator mode as the plugin reported it; anything but a boolean leaves the button pending and disabled.
    function showSpectator(enabled) {
        spectating = enabled === true || enabled === false ? enabled : null;
        syncReplies();
        var pending = spectating === null;
        var description = pending ? 'Waiting for the current setting.' : spectating ?
            'On. NPCs act as if you were not there and do not hear your lines.' : 'Off. NPCs see and hear you as usual.';
        var spectatorChipText = '';
        if (spectating === true) {
            spectatorChipText = 'On';
        } else if (spectating === false) {
            spectatorChipText = 'Off';
        }
        spectatorStateChip.textContent = spectatorChipText;
        spectatorButton.className = 'focus-btn focus-btn-capture ' + (pending ? 'is-pending' : (spectating ? 'is-on' : 'is-off'));
        spectatorButton.setAttribute('aria-pressed', pending ? 'mixed' : String(spectating));
        spectatorButton.disabled = pending;
        spectatorButton.title = 'Spectator. ' + description;
        spectatorButton.setAttribute('aria-label', 'Spectator. ' + description);
    }

    // Asks the plugin for the other value and waits, disabled, for the value the server then holds.
    function toggleSpectator() {
        if (spectating === null) {
            return;
        }
        var wanted = !spectating;
        showSpectator(null);
        var result = sendCommand({action: 'spectator', enabled: wanted, opening: opening});
        if (result !== 'sent') {
            showSpectator(!wanted);
            showStatus(result === 'missing' ? 'The chat is not connected to the game.' : 'Spectator did not reach CHIM. Press it again to retry.');
        }
    }

    // Empties the message being typed and puts the cursor back in it. Counts as an edit, so a line
    // still waited on keeps being waited on but its outcome no longer clears the box.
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

    window.chimChatClearNarrator = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || typeof data.opening !== 'string' || !NUMBER_PATTERN.test(data.opening) ||
            (data.opening !== opening && !isNewerOpening(data.opening, opening))) {
            return;
        }
        opening = data.opening;
        // The game closed the chat: only the public Recent Context stays, back in the idle viewer.
        setNarratorPanelOpen(false, false);
        // The Soulgaze menu belongs to the opening just closed; the next opening enables it again.
        closeTileMenu(soulgazeSelector, false);
        soulgazeButton.disabled = true;
        chat.hidden = true;
        narratorDraft = null;
        replyRid = '';
        syncReplies();
        clearInterval(targetTimer);
        setContextPlacement(false);
        showNarrator(null);
        acknowledgeCueOffer();
    };

    // Drops text as well as visibility. Pending frame callbacks recheck the same cue identity.
    function hideCue() {
        cueTicket = null;
        offeredCue = '';
        clearTimeout(cueTimer);
        narratorCue.hidden = true;
        narratorCue.textContent = '';
    }

    function readCue(json) {
        var data = parse(json);
        return data && data.page === pageId && typeof data.cue === 'string' &&
            NUMBER_PATTERN.test(data.cue) && data.cue.length <= 20 ? data : null;
    }

    window.chimChatClearCue = function (json) {
        var data = readCue(json);
        if (!data) {
            return;
        }
        if (isNewerOpening(data.cue, latestCue)) {
            latestCue = data.cue;
        }
        if (data.cue === offeredCue || (cueTicket && data.cue === cueTicket.id)) {
            hideCue();
        }
    };

    function acknowledgeCueOffer() {
        if (chat.hidden && offeredCue) {
            sendCommand({action: 'narratorCueReady', page: pageId, cue: offeredCue});
        }
    }

    window.chimChatOfferCue = function (json) {
        var data = readCue(json);
        if (!data || !isNewerOpening(data.cue, latestCue)) {
            return;
        }
        latestCue = data.cue;
        hideCue();
        offeredCue = data.cue;
        acknowledgeCueOffer();
    };

    window.chimChatShowCue = function (json) {
        var data = readCue(json);
        if (!data || !chat.hidden || data.cue !== offeredCue || !Number.isSafeInteger(data.expires) ||
            typeof data.text !== 'string' || !data.text || data.text.length > 256) {
            return;
        }
        hideCue();
        // The ticket identity also distinguishes an exact clear from a second show of the same ID.
        var ticket = {id: data.cue};
        cueTicket = ticket;
        function isCurrentCue() {
            return cueTicket === ticket && chat.hidden && Date.now() < data.expires;
        }
        requestAnimationFrame(function () {
            if (!isCurrentCue()) {
                return;
            }
            narratorCue.textContent = data.text;
            narratorCue.hidden = false;
            cueTimer = setTimeout(function () {
                if (cueTicket === ticket) {
                    hideCue();
                }
            }, Math.max(0, data.expires - Date.now()));
            requestAnimationFrame(function () {
                if (isCurrentCue() && !narratorCue.hidden && narratorCue.textContent === data.text) {
                    sendCommand({action: 'narratorCueRendered', page: pageId, cue: data.cue});
                }
            });
        });
    };

    narratorDefinition.addEventListener('change', populateNarratorDefinition);
    document.getElementById('narrator-new').addEventListener('click', function () {
        narratorDefinition.value = '';
        populateNarratorDefinition();
        document.getElementById('narrator-name').focus();
    });
    narratorTarget.addEventListener('click', function () {
        narratorCommand('narratorTarget', {target: narratorState.active ? 'npc' : 'narrator'});
    });
    narratorComment.addEventListener('click', function () {
        var selected = narratorState && narratorState.definitions[narratorState.selected];
        if (selected) {
            narratorCommand('narratorCommentary', {target: narratorState.selected + '/' + selected.definition_id});
        }
    });
    narratorUpdate.addEventListener('click', function () {
        if (!narratorState || narratorDefinition.value !== narratorState.selected) return;
        var selected = narratorState.definitions[narratorState.selected];
        narratorCommand('narratorUpdateProfile', {target: narratorState.selected + '/' + selected.definition_id});
    });
    narratorSelect.addEventListener('click', function () {
        narratorCommand('narratorSelect', {narrator: narratorDefinition.value});
    });
    // Retire asks in the panel first; only Retire in that question sends, for the definition it named.
    narratorRetire.addEventListener('click', function () {
        var id = narratorDefinition.value;
        var entry = narratorState && narratorState.definitions[id];
        if (!entry || !entry.settings || id === DEFAULT_NARRATOR_ID) {
            return;
        }
        narratorRetireQuestion.textContent = 'Retire ' + entry.settings.name + '? It is removed from this save\'s narrators. ' +
            'Its history is kept, and loading an older save brings it back.';
        narratorRetireConfirm.setAttribute('data-narrator', id);
        narratorRetireConfirm.hidden = false;
        narratorRetireNo.focus();
    });
    narratorRetireNo.addEventListener('click', function () {
        hideRetireConfirm();
        narratorRetire.focus();
    });
    narratorRetireYes.addEventListener('click', function () {
        var id = narratorRetireConfirm.getAttribute('data-narrator') || '';
        hideRetireConfirm();
        if (id === '' || id !== narratorDefinition.value || id === DEFAULT_NARRATOR_ID) {
            return;
        }
        narratorCommand('narratorRetire', {narrator: id});
    });
    narratorForm.addEventListener('submit', function (event) {
        event.preventDefault();
        var settings = {profile_id: narratorProfile.value === '' ? null : Number(narratorProfile.value)};
        narratorFields.forEach(function (field) {
            settings[field] = document.getElementById('narrator-' + field).value;
        });
        narratorCommand('narratorEdit', {narrator: narratorDefinition.value, settings: settings});
    });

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

    // Arms or disarms Director Mode for this opening: Enter then gives a Director instruction, as the chip shows.
    function setDirectArmed(armed) {
        directArmed = armed;
        directorChip.hidden = !armed;
        input.classList.toggle('is-director', armed);
        updatePlaceholder();
        if (armed) {
            injectChat = false;
            cheatMode = false;
            autoChat = false;
            setHypnosisArmed(false);
        }
        showMode();
        if (armed) {
            showStatus('Director: Enter sends an instruction. Send sends a normal line.');
        }
    }

    // Marks value as the choice in use: its tile is selected and the trigger's badge shows its label in the
    // original's colour (badgeClass). The dropdown takes presses from the first value the plugin reports.
    function showTileChoice(selector, value, badgeClass) {
        var label = '';
        var activeTile = null;
        selector.toggle.disabled = false;
        selector.tiles.forEach(function (tile) {
            var active = tile.dataset[selector.attribute] === value;
            tile.disabled = false;
            tile.classList.toggle('is-active', active);
            tile.setAttribute('aria-selected', active ? 'true' : 'false');
            if (active) {
                label = tile.textContent.trim();
                activeTile = tile;
            }
        });
        selector.badge.textContent = label;
        selector.badge.className = 'mode-badge ' + badgeClass + (selector.badge.classList.contains('sr-only') ? ' sr-only' : '');
        showChipIcon(selector, activeTile, label);
        // A chip for the next line is lit while it is set away from its default.
        var defaults = {speech: 'normal', mood: 'neutral', chatmode: 'standard'};
        if (Object.prototype.hasOwnProperty.call(defaults, selector.attribute)) {
            selector.toggle.classList.toggle('is-set', value !== defaults[selector.attribute]);
        }
        refreshFoldSummaries();
    }

    // Icon chips: the trigger shows the icon of the tile in use (its label stays as screen-reader text in the badge),
    // and an icon-only chip's tooltip names the control and the choice.
    function showChipIcon(selector, tile, label) {
        var slot = selector.toggle.querySelector('.chat-chip-icon');
        if (!slot) {
            return;
        }
        var icon = tile ? tile.querySelector('svg') : null;
        slot.innerHTML = icon ? icon.outerHTML : '';
        if (selector.badge.classList.contains('sr-only')) {
            var name = document.getElementById(selector.list.getAttribute('aria-labelledby'));
            selector.toggle.title = (name ? name.textContent + ': ' : '') + label;
        }
    }

    // Opens or closes one drawer, marks its openers and keeps the choice for the next opening. Storage can
    // be missing or refuse access; the drawer then simply starts closed next time.
    function setDrawerOpen(name, open) {
        var drawer = DRAWERS[name];
        var active = document.activeElement;
        drawer.panel.hidden = !open;
        drawer.opener.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (!open && active && drawer.panel.contains(active)) {
            drawer.opener.focus();
        }
        try {
            window.localStorage.setItem(drawer.storageKey, open ? '1' : '0');
        } catch (error) {
            // Only the remembered state is lost.
        }
    }

    // Whether a drawer was left open last time; closed when storage has nothing or refuses access.
    function drawerWasOpen(name) {
        try {
            return window.localStorage.getItem(DRAWERS[name].storageKey) === '1';
        } catch (error) {
            return false;
        }
    }

    // Writes the one-line summary each folded Advanced section shows: what is set inside it.
    function refreshFoldSummaries() {
        var conversation = document.getElementById('chat-fold-conversation');
        var narrator = document.getElementById('chat-fold-narrator');
        var windowFold = document.getElementById('chat-fold-window');
        if (conversation) {
            conversation.textContent = modelSelector.badge.textContent;
        }
        if (narrator) {
            narrator.textContent = narratorToggleName.textContent;
        }
        if (windowFold) {
            var active = positionButtons.filter(function (button) {
                return button.classList.contains('active');
            })[0];
            windowFold.textContent = active ? active.title.replace('Move chat to ', '').replace('Centre chat', 'centre') : '';
        }
    }

    // The tile of the choice in use, or the first tile when none is selected yet.
    function selectedTile(selector) {
        for (var index = 0; index < selector.tiles.length; index++) {
            if (selector.tiles[index].getAttribute('aria-selected') === 'true') {
                return selector.tiles[index];
            }
        }
        return selector.tiles[0];
    }

    // Closes one dropdown; with returnFocus its trigger takes the keyboard again.
    function closeTileMenu(selector, returnFocus) {
        selector.toggle.setAttribute('aria-expanded', 'false');
        selector.list.classList.add('hidden');
        if (returnFocus) {
            selector.toggle.focus();
        }
    }

    // Closes every dropdown but argExcept; returns true when one was open.
    function closeAllTileMenus(argExcept) {
        var closed = false;
        TILE_SELECTORS.forEach(function (selector) {
            if (selector !== argExcept && !selector.list.classList.contains('hidden')) {
                closeTileMenu(selector, false);
                closed = true;
            }
        });
        return closed;
    }

    // Opens a dropdown (closing the others) with the choice in use focused, or closes it when open.
    function toggleTileMenu(selector) {
        if (selector.toggle.disabled) {
            return;
        }
        var opening = selector.list.classList.contains('hidden');
        closeAllTileMenus(opening ? selector : null);
        // A dropdown takes the place of the Custom mood's text box, which keeps the mood in use.
        moodCustomForm.classList.add('hidden');
        if (!opening) {
            closeTileMenu(selector, false);
            return;
        }
        selector.toggle.setAttribute('aria-expanded', 'true');
        selector.list.classList.remove('hidden');
        selectedTile(selector).focus();
        // A dropdown in a drawer opens in place, so scroll the drawer until every choice clears the footer,
        // without pushing the trigger out of view.
        var drawerBody = selector.list.closest('.chat-drawer-body');
        if (drawerBody) {
            var bodyBox = drawerBody.getBoundingClientRect();
            var hiddenBelow = selector.list.getBoundingClientRect().bottom + 8 - bodyBox.bottom;
            var room = selector.toggle.getBoundingClientRect().top - bodyBox.top;
            if (hiddenBelow > 0 && room > 0) {
                drawerBody.scrollTop += Math.min(hiddenBelow, room);
            }
        }
    }

    // Wires one dropdown: the trigger opens it, the arrow keys move between tiles, Esc or Tab closes it, and a
    // tile press closes it and hands the value to onChoose.
    function bindTileSelector(selector, onChoose) {
        selector.onChoose = onChoose;
        selector.toggle.addEventListener('click', function () {
            toggleTileMenu(selector);
        });
        selector.toggle.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.keyCode === 40) {
                event.preventDefault();
                if (selector.list.classList.contains('hidden')) {
                    toggleTileMenu(selector);
                }
            }
        });
        selector.tiles.forEach(function (tile) {
            bindTile(selector, tile);
        });
    }

    // Binds one tile's choice and arrow keys. Tiles added later (the LLM Model's chat modes) are bound the same way.
    function bindTile(selector, tile) {
            tile.addEventListener('click', function () {
                closeTileMenu(selector, true);
                selector.onChoose(tile.dataset[selector.attribute]);
            });
            tile.addEventListener('keydown', function (event) {
                var index = selector.tiles.indexOf(tile);
                var step = 0;
                if (event.key === 'ArrowDown' || event.key === 'ArrowRight' || event.keyCode === 40 || event.keyCode === 39) {
                    step = 1;
                } else if (event.key === 'ArrowUp' || event.key === 'ArrowLeft' || event.keyCode === 38 || event.keyCode === 37) {
                    step = -1;
                } else if (event.key === 'Tab' || event.keyCode === 9) {
                    closeTileMenu(selector, false);
                    return;
                }
                if (step !== 0) {
                    event.preventDefault();
                    var count = selector.tiles.length;
                    selector.tiles[(index + step + count) % count].focus();
                }
            });
    }

    // Rebuilds the LLM Model's chat mode tiles, before the fixed Rotate tile, when the server's list changed.
    function setModelModes(modes) {
        var list = (Array.isArray(modes) ? modes : []).filter(function (mode) {
            return mode && typeof mode.key === 'string' && mode.key !== '' && mode.key !== 'rotate' && typeof mode.name === 'string';
        }).slice(0, 8);
        if (JSON.stringify(list) === JSON.stringify(modelModes)) {
            return;
        }
        modelModes = list;
        var rotateTile = modelSelector.list.querySelector('[data-model="rotate"]');
        modelSelector.tiles.forEach(function (tile) {
            if (tile !== rotateTile) {
                tile.remove();
            }
        });
        var tiles = list.map(function (mode) {
            var tile = document.createElement('button');
            tile.className = 'chatbox-option-tile';
            tile.type = 'button';
            tile.setAttribute('role', 'option');
            tile.setAttribute('aria-selected', 'false');
            tile.dataset.model = mode.key;
            tile.disabled = true;
            tile.innerHTML = '<svg class="chat-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" '
                + 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'
                + (Object.prototype.hasOwnProperty.call(MODEL_ICONS, mode.icon) ? MODEL_ICONS[mode.icon] : MODEL_ICONS.chat) + '</svg>';
            if (/^#[0-9a-fA-F]{6}$/.test(mode.color || '')) {
                tile.querySelector('svg').style.color = mode.color;
            }
            tile.appendChild(document.createTextNode(mode.name.trim() || mode.key));
            modelSelector.list.insertBefore(tile, rotateTile);
            bindTile(modelSelector, tile);
            return tile;
        });
        modelSelector.tiles = rotateTile ? tiles.concat([rotateTile]) : tiles;
    }

    // Shows the LLM mode the plugin reported. "" means the server has not said, so the control is disabled
    // rather than showing a guess.
    function showModelMode(mode) {
        var offered = mode === 'rotate' || modelModes.some(function (item) {
            return item.key === mode;
        });
        if (offered) {
            modelMode = mode;
            showTileChoice(modelSelector, mode, Object.prototype.hasOwnProperty.call(MODEL_BADGES, mode) ? MODEL_BADGES[mode] : 'custom');
            return;
        }
        modelMode = '';
        closeTileMenu(modelSelector, false);
        modelSelector.toggle.disabled = true;
        modelSelector.badge.textContent = 'Unknown';
        modelSelector.badge.className = 'mode-badge off';
    }

    // Moves the window to the top, centre or bottom of the screen and marks that button pressed.
    function applyPosition(position) {
        var chosen = POSITIONS.indexOf(position) >= 0 ? position : 'center';
        POSITIONS.forEach(function (name) {
            chat.classList.toggle('focus-position-' + name, name === chosen);
        });
        positionButtons.forEach(function (button) {
            var active = button.dataset.position === chosen;
            button.classList.toggle('active', active);
            button.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        refreshFoldSummaries();
    }

    // The position kept by this page, or centre. Storage can be missing or refuse access; the window then
    // simply opens in the centre.
    function loadPosition() {
        try {
            return window.localStorage.getItem(POSITION_STORAGE_KEY) || 'center';
        } catch (error) {
            return 'center';
        }
    }

    // Keeps the position for the next opening; a refusal only means it is not remembered.
    function savePosition(position) {
        try {
            window.localStorage.setItem(POSITION_STORAGE_KEY, position);
        } catch (error) {
            // Nothing else depends on it.
        }
    }

    // Shows the speech mode and mood the plugin reported; a value it does not know leaves that control as it was.
    // A typed mood shows its own text in the badge (as text, never markup); without its text it is not shown.
    function showLineDelivery(speech, mood, custom) {
        if (Object.prototype.hasOwnProperty.call(SPEECH_LABELS, speech)) {
            speechMode = speech;
            showTileChoice(speechSelector, speech, speech === 'normal' ? 'standard' : speech);
        }
        if (mood === CUSTOM_MOOD && typeof custom === 'string' && custom !== '') {
            playerMood = mood;
            customMood = custom;
            showTileChoice(moodSelector, mood, 'mood custom');
            moodSelector.badge.textContent = custom;
            moodSelector.badge.title = custom;
            moodSelector.toggle.title = 'Mood: ' + custom;
        } else if (MOODS.indexOf(mood) >= 0) {
            playerMood = mood;
            customMood = '';
            showTileChoice(moodSelector, mood, mood === 'neutral' ? 'off' : 'mood');
            moodSelector.badge.removeAttribute('title');
        }
        updatePlaceholder();
    }

    // The typed mood as the plugin will keep it: runs of whitespace become one space and the ends are trimmed.
    function normalizeCustomMood(text) {
        return String(text || '').replace(/\s+/g, ' ').trim();
    }

    // Opens the Custom mood's text box with the typed mood in use, or closes it; with returnFocus the Mood
    // trigger takes the keyboard again.
    function setMoodCustomOpen(open, returnFocus) {
        moodCustomForm.classList.toggle('hidden', !open);
        moodCustomInput.setAttribute('aria-invalid', 'false');
        moodCustomError.hidden = true;
        if (open) {
            closeAllTileMenus(null);
            moodCustomInput.value = customMood;
            moodCustomInput.focus();
            moodCustomInput.select();
        } else if (returnFocus) {
            moodSelector.toggle.focus();
        }
    }

    // Use: asks the plugin for the typed mood. An empty or too long text is shown as an error and not sent.
    function applyCustomMood() {
        var text = normalizeCustomMood(moodCustomInput.value);
        // Characters are counted as the plugin counts them, so a pair of UTF-16 halves is one character.
        if (text === '' || text.replace(/[\uD800-\uDBFF][\uDC00-\uDFFF]/g, '_').length > CUSTOM_MOOD_MAX) {
            moodCustomInput.setAttribute('aria-invalid', 'true');
            moodCustomError.hidden = false;
            moodCustomInput.focus();
            return;
        }
        setMoodCustomOpen(false, true);
        if (playerMood !== '' && (playerMood !== CUSTOM_MOOD || text !== customMood)) {
            deliveryAsked = true;
            sendCommand({action: 'lineDelivery', mood: CUSTOM_MOOD, customMood: text, opening: opening});
        }
    }

    // Puts Halt back to its first press: the label and the armed look go, and nothing is sent.
    function disarmHalt() {
        clearTimeout(haltArmTimer);
        haltArmTimer = 0;
        haltButton.classList.remove('is-confirming');
        haltButton.textContent = HALT_LABEL;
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
        command.token = draftToken;
        command.opening = opening;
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
        historyRevision++;
        syncReplies();
        logEmpty.hidden = !!log.querySelector('.story-entry:not([hidden])');
    }

    // The single answer to a delete. Deleted lines leave the Recent Context even when the window was closed
    // and opened again meanwhile; the plugin has already added its message there as a system line.
    window.chimChatDeleteResult = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || typeof data.request !== 'string' || !Array.isArray(data.deleted)) {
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

    // Track which notice is visible so a late reply cannot clear a newer, unrelated one.
    function showStatus(text, source = '') {
        if (!chat.hidden) { window.chimAnnounce('status', opening + ':' + text, text, true); }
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

    // Asks the plugin again for the outcome of the line still waited on. Only asks; never sends the
    // line again. Repeated answers are harmless. The plugin may answer, or the window be opened again,
    // before the call returns: only a line still waited on is then marked.
    function queryPending() {
        var asked = pending;
        var result = sendCommand({action: 'query', page: pageId, request: asked.request, opening: opening});
        if (pending !== asked) {
            return;
        }
        asked.needsCheck = result !== 'sent';
        if (result !== 'sent') {
            showStatus('Not sure your line arrived. Press Send to check.', 'send');
        }
    }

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
            var confirmed = draftToken === line.context && vanillaEnabled !== null;
            row.hidden = confirmed ? !vanillaEnabled : line.vanillaDialogue === false;
            row.className = 'story-entry vanilla ' + (line.kind === 'vanilla-player' ? 'player' : 'npc');
        }
        var body = document.createElement('div');
        body.className = 'story-entry-line';
        if (row.classList.contains('player') && line.context === draftToken) showPlayerPortrait(body);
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
        }
        log.appendChild(row);
        historyRevision++;
        syncReplies();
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
        if (isNewerOpening(token, draftToken)) {
            clearSendWarning();
        }
        historyRevision++;
        syncReplies();
        log.textContent = '';
        logEmpty.hidden = false;
        logNewButton.hidden = true;
    }

    // Shows or hides the idle viewer. The panel itself is untouched, so the focused window still has it.
    window.chimChatSetContextVisible = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || typeof data.visible !== 'boolean') {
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

    // Shows who will answer and puts the cursor in the text box. A draft typed for another load is
    // cleared, with any line still waited on; a draft of the same load is kept when the window is
    // closed and opened again, and a line still waited on is asked about again. A malformed, repeated
    // or late target is ignored before anything changes, so it never clears a newer draft or moves the
    // page back to an earlier opening, whose commands the plugin would ignore.
    var playerPortrait = '';
    function showPlayerPortrait(body) {
        if (!playerPortrait) return;
        var image = document.createElement('img');
        image.alt = '';
        image.style.cssText = 'width:2em;height:2em;object-fit:cover;border-radius:50%;margin-right:.5em;vertical-align:middle';
        image.onerror = function () { image.remove(); };
        image.src = playerPortrait;
        body.prepend(image);
    }
    window.chimChatSetTarget = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || typeof data.opening !== 'string' || !NUMBER_PATTERN.test(data.opening) || !isNewerOpening(data.opening, opening)
            || typeof data.token !== 'string' || (data.token !== '' && !NUMBER_PATTERN.test(data.token))) {
            return;
        }
        playerPortrait = /^https?:\/\/[^\s"'<>]+\/api\/v1\/gallery\/file\/[a-f0-9-]{36}$/.test(data.playerPortrait) ? data.playerPortrait : '';
        log.querySelectorAll('.story-entry.player .story-entry-line').forEach(function (body) {
            var old = body.querySelector('img');
            if (old) old.remove();
            if (data.token === contextToken) showPlayerPortrait(body);
        });
        hideCue();
        chat.hidden = false;
        replyRid = '';
        syncReplies();
        clearInterval(targetTimer);
        targetTimer = setInterval(function () {
            if (draftTarget === 'npc' && !targetList.closest('[hidden]')) {
                sendCommand({action: 'refreshTargets', token: draftToken, opening: opening});
            }
        }, 750);
        setContextPlacement(true);
        var token = data.token;
        var currentTarget = 'npc';
        // The assistant is shown before the narrator data, so the Mode badge and the toggle agree from the start.
        showAssistant(data.assistant);
        if (assistantState.active) {
            currentTarget = 'assistant';
        } else if (data.narrator && data.narrator.active && data.narrator.group === true) {
            currentTarget = 'group';
        } else if (data.narrator && data.narrator.active) {
            // An addressed object answers instead of the selected narrator, which stays selected.
            var activeId = typeof data.narrator.object === 'string' && data.narrator.object !== '' ? data.narrator.object : data.narrator.selected;
            var narrator = typeof activeId === 'string' ? data.narrator.definitions[activeId] : null;
            currentTarget = narrator ? activeId + '/' + narrator.definition_id : '';
        }
        // A scene note belongs to one game: another game's note is cleared and no longer waited on. Within the
        // same game it survives a target change, since it is not addressed to anyone.
        if (token !== draftToken) {
            notePending = null;
            setStandingBusy(false);
            showNoteStatus('', '');
        }
        // Only the requested narrator in this game may receive the line. Consume the switch once,
        // even if the game picked someone else or the player edited the draft in the meantime.
        var switching = narratorDraft;
        narratorDraft = null;
        var matched = switching && token === draftToken && currentTarget === switching.target;
        if (matched) {
            draftTarget = currentTarget;
        } else if (token !== draftToken || currentTarget !== draftTarget) {
            input.value = '';
            editRevision++;
            pending = null;
            clearSendWarning();
            draftToken = token;
            draftTarget = currentTarget;
        }
        opening = data.opening;
        disarmHalt();
        disarmDeleteEvents();
        // The game's own target, shown in the Current Target tile and the read-only Targets rail. It also
        // decides whether Send and Direct have anyone to answer.
        showTargetName(typeof data.name === 'string' && data.name !== '' ? data.name : '', currentTarget === 'npc');
        awaitingPick = false;
        picking = false;
        // Smart Wait lasts until it is used or the window closes; the plugin says whether this opening offers it.
        smartWait = false;
        smartWaitOffer = data.smartWait && typeof data.smartWait === 'object'
            ? {offered: data.smartWait.offered === true, reason: typeof data.smartWait.reason === 'string' ? data.smartWait.reason : ''}
            : {offered: false, reason: 'This CHIM version does not offer Smart Wait.'};
        perform = false;
        performOffer = data.perform && typeof data.perform === 'object'
            ? {offered: data.perform.offered === true, reason: typeof data.perform.reason === 'string' ? data.perform.reason : ''}
            : {offered: false, reason: 'This CHIM version does not offer Perform.'};
        // Director Mode lasts for this opening only and needs the NPCs as the target.
        setDirectArmed(false);
        var waitName = typeof data.waitListener === 'string' ? data.waitListener : '';
        waitButton.disabled = waitName === '';
        waitButton.title = waitName === '' ? 'Look at an AI-enabled NPC, then open the chat' : 'Tell ' + waitName + ' to wait here';
        followButton.disabled = waitName === '';
        followButton.title = waitName === '' ? 'Look at an AI-enabled NPC, then open the chat' : 'Tell ' + waitName + ' to follow you';
        // A new opening starts with the Custom mood's text box closed; the mood in use is shown as reported.
        moodCustomForm.classList.add('hidden');
        showLineDelivery(data.speechMode, data.playerMood, data.playerMoodCustom);
        // Whether the server takes Cheat Mode lines right now. Cheat Mode stays chosen: the plugin refuses a line the
        // server cannot take, so a late handshake never needs the window reopened.
        playerCompliance = data.playerCompliance === true;
        // Auto Chat is offered only while the server writes the line; a mode chosen earlier is dropped otherwise.
        autoChatAvailable = data.autoChat === true;
        suggestionsAvailable = autoChatAvailable && data.autoChatSuggestions === true;
        if (!autoChatAvailable) {
            autoChat = false;
        }
        showMode();
        // Scene notes are for the NPC scene; while a private narrator is the target the panel stays closed.
        if (notePending) {
            queryNote();
        }
        // The previous opening's profile list is dropped; the plugin sends this one's next.
        narratorProfiles = [];
        showNarrator(data.narrator);
        // The dot of the previous opening may be of another place; the plugin sends this one's next.
        visualContextState = 'unknown';
        visualContextLocation = '';
        showSoulgaze(data.soulgaze);
        // Hypnosis is chosen for one opening at most; each opening says whether it is offered for its NPC.
        setHypnosisArmed(false);
        showHypnosis(data.hypnosis);
        showMode();
        showVanillaDialogue(data.vanillaDialogue);
        if (data.narratorStatus) {
            showStatus(data.narratorStatus, 'narrator');
        } else if (statusSource === 'narrator') {
            showStatus('');
        }
        // The list of an earlier opening is never offered; this opening's list follows from the plugin.
        groupConnection = '';
        groupCell = '';
        groupStatus = '';
        groupEnding = false;
        groupChoices = [];
        groupLimit = 0;
        setGroupWaiting(false);
        showTargets([], {});
        if (pending) {
            queryPending();
        } else if (matched && switching.revision === editRevision && Date.now() < switching.expires &&
            withoutLineBreaks(input.value) === withoutLineBreaks(switching.value)) {
            // Enter can insert a break mid-word after keydown. Send the text as it was at submission.
            input.value = switching.value;
            submitLine('send');
        }
        input.focus();
    };

    // Fill the addressed object's saved history without changing focus, the target or a typed draft.
    window.chimChatSetObjectHistory = function (json) {
        var data = parse(json);
        if (!data || chat.hidden || data.page !== pageId || data.opening !== opening || data.token !== draftToken
            || !narratorState || data.checkpoint !== narratorState.checkpoint || data.object !== narratorState.object
            || !Array.isArray(data.history) || data.history.length > 32) {
            return;
        }
        narratorState.addressed = {id: data.object, history: data.history};
        var id = narratorDefinition.value;
        showNarratorHistory(id, narratorState.definitions[id]);
    };

    var targetList = document.getElementById('chat-target-list');
    var autoButton = document.getElementById('scene-auto');
    var pickButton = document.getElementById('scene-pick');
    var UNITS_PER_METRE = 70;

    function showModeChoice() {
        autoButton.setAttribute('aria-pressed', String(!picking));
        pickButton.setAttribute('aria-pressed', String(picking));
    }

    autoButton.addEventListener('click', function () {
        awaitingPick = false;
        picking = false;
        showModeChoice();
        sendCommand({action: 'chooseTarget', rid: '', token: draftToken, opening: opening});
    });
    pickButton.addEventListener('click', function () {
        awaitingPick = !targetList.querySelector('.picked');
        picking = true;
        showModeChoice();
        var first = targetList.querySelector('.scene-person:not(:disabled)');
        if (first) { first.focus(); }
    });
    targetList.addEventListener('click', function (event) {
        var button = event.target.closest('.scene-person');
        if (button) {
            sendCommand({action: 'chooseTarget', rid: button.parentNode.dataset.rid, token: draftToken, opening: opening});
        } else if (event.target.matches('.scene-member')) {
            // Prevent speculative ticks. Membership comes from the next confirmed list.
            event.preventDefault();
            chooseGroupMember(event.target.parentNode.dataset.rid, event.target.checked);
        }
    });

    // Keep controls and loaded portraits alive across distance and speaker changes.
    function showTargets(targets, data) {
        var chosen = targets.some(function (entry) { return entry.chosen; });
        if (chosen) { awaitingPick = false; }
        picking = chosen || awaitingPick;
        showModeChoice();
        if (draftTarget === 'npc' && typeof data.target === 'string' && (!data.targetsOnly || targetLabel !== (chosen ? data.target : '') || nobodyListening !== !data.target)) {
            showTargetName(data.target, !chosen);
        }
        var members = groupChoices.filter(function (choice) { return choice.selected; });
        // A group member can be outside the current speech range. Keep removal available.
        groupChoices.forEach(function (choice) {
            if (choice.selected && !targets.some(function (entry) { return entry.rid === choice.rid; })) {
                targets.push({rid: choice.rid, name: choice.name, distance: choice.distance || 0, groupOnly: true});
            }
        });
        targets.sort(function (a, b) { return a.distance - b.distance; });
        var focus = document.activeElement;
        var oldIndex = Array.prototype.indexOf.call(targetList.children, focus.closest('.scene-row'));
        var rows = new Map();
        Array.prototype.forEach.call(targetList.children, function (row) { rows.set(row.dataset.rid, row); });
        targets.forEach(function (entry, index) {
            var row = rows.get(entry.rid);
            if (!row) {
                row = document.getElementById('scene-row').content.firstElementChild.cloneNode(true);
                row.dataset.rid = entry.rid;
            }
            rows.delete(entry.rid);
            if (targetList.children[index] !== row) { targetList.insertBefore(row, targetList.children[index] || null); }
            var choice = groupChoices.find(function (item) { return item.rid === entry.rid; });
            var member = !!choice && choice.selected;
            var answering = entry.rid === data.answerRid;
            var person = row.querySelector('.scene-person');
            var checkbox = row.querySelector('.scene-member');
            var menu = row.querySelector('.scene-profile');
            var detail = [entry.looking && 'Looking at you', answering && 'Answers next'].filter(Boolean).join(' · ');
            var distance = Math.max(1, Math.round(entry.distance / UNITS_PER_METRE)) + ' m';
            row.classList.toggle('picked', !!entry.chosen);
            row.classList.toggle('will-answer', !chosen && answering);
            if (answering) { row.setAttribute('aria-current', 'true'); } else { row.removeAttribute('aria-current'); }
            person.disabled = !!entry.groupOnly;
            person.setAttribute('aria-pressed', String(!!entry.chosen));
            person.title = entry.groupOnly ? 'In the group, but out of range to talk' : 'Talk to ' + entry.name;
            var signature = JSON.stringify([entry.name, member, entry.object, entry.role, detail, distance]);
            if (row.dataset.signature !== signature) {
                row.dataset.signature = signature;
                row.querySelector('.scene-name').textContent = entry.name;
                var tag = '';
                if (member) {
                    tag = 'Group';
                } else if (entry.object) {
                    tag = 'Object';
                }
                row.querySelector('.scene-tag').textContent = tag;
                row.querySelector('.scene-role').textContent = entry.role || '';
                row.querySelector('.scene-status').textContent = detail;
                row.querySelector('.scene-detail').hidden = !tag && !entry.role && !detail;
                row.querySelector('.scene-distance').textContent = distance;
            }
            menu.hidden = !!entry.object || !!entry.groupOnly || draftTarget !== 'npc' || typeof entry.eligible !== 'boolean';
            if (menu.hidden && menu.getAttribute('aria-expanded') === 'true') { menu.click(); }
            menu.title = 'Profile for ' + entry.name;
            menu.setAttribute('aria-label', menu.title);
            checkbox.checked = member;
            var eligible = member || (typeof entry.eligible === 'boolean' ? entry.eligible : !!choice);
            checkbox.disabled = !eligible || (!member && members.length >= groupLimit);
            checkbox.title = !eligible ? 'Cannot join this group' : checkbox.disabled ? 'Group full' : 'Group conversation';
            checkbox.setAttribute('aria-label', 'Include ' + entry.name + ' in group conversation');
            var avatar = row.querySelector('.scene-avatar');
            var key = JSON.stringify([entry.name, entry.portrait, entry.portraitUrl]);
            if (avatar.dataset.key !== key) {
                avatar.dataset.key = key;
                avatar.textContent = Array.from(entry.name)[0] || '?';
                var url = /^https?:\/\/[^\s"'<>]+$/.test(entry.portraitUrl) ? entry.portraitUrl : '';
                if (entry.portrait || url) {
                    var image = document.createElement('img');
                    image.alt = '';
                    image.hidden = true;
                    image.onload = function () { image.hidden = false; };
                    avatar.appendChild(image);
                    window.chimPortrait(image, entry.portrait, url);
                }
            }
        });
        rows.forEach(function (row) {
            var open = row.querySelector('.scene-profile[aria-expanded="true"]');
            if (open) { open.click(); }
            row.remove();
        });
        if (oldIndex >= 0 && document.activeElement !== focus) {
            var fallback = targetList.children[Math.min(oldIndex, targets.length - 1)];
            (focus.isConnected && !focus.disabled ? focus : fallback && fallback.querySelector('button:not(:disabled):not([hidden]),input:enabled') || autoButton).focus();
        }
        document.getElementById('scene-empty').hidden = targets.length > 0;
        // With nobody listed the group row and its help have nothing to describe.
        var noScene = targets.length === 0 && members.length === 0;
        document.querySelector('#chat-group .scene-footer').hidden = noScene;
        document.querySelector('#chat-group .scene-help').hidden = noScene;
        if (groupBusy) { return; }
        var count = 'Group · ' + members.length + ' of ' + groupLimit;
        if (groupCount.textContent !== count) { groupCount.textContent = count; }
        groupEnd.hidden = !members.length;
        groupEnding = groupEnding && members.length > 0 && !groupWaitStatus;
        groupEnd.disabled = groupEnding;
        if (groupEnding && !data.targetsOnly) { chooseGroupMember(members[0].rid, false); }
    }

    window.chimChatSetGroup = function (json) {
        var data = parse(json);
        if (!data || chat.hidden || data.page !== pageId || data.opening !== opening || data.token !== draftToken) {
            return;
        }
        var roster = !data.targetsOnly || Array.isArray(data.choices);
        if (roster && (typeof data.limit !== 'number' || data.limit < 1 || data.limit > 8 || Math.floor(data.limit) !== data.limit
            || !Array.isArray(data.choices) || data.choices.length > 8
            || typeof data.connection !== 'string' || !CONTEXT_PATTERN.test(data.connection)
            || typeof data.cell !== 'string' || !CONTEXT_PATTERN.test(data.cell))) {
            return;
        }
        var valid = !roster || data.choices.every(function (choice) {
            return choice && typeof choice.rid === 'string' && RID_PATTERN.test(choice.rid) && typeof choice.name === 'string'
                && typeof choice.selected === 'boolean';
        });
        if (!valid) {
            return;
        }
        var targets = Array.isArray(data.targets) && data.targets.length <= 42 ? data.targets.filter(function (target) {
            return target && typeof target.rid === 'string' && RID_PATTERN.test(target.rid) && typeof target.name === 'string'
                && typeof target.distance === 'number' && typeof target.chosen === 'boolean';
        }) : [];
        // A periodic snapshot cannot acknowledge a pending checkbox command.
        if (roster && (!data.targetsOnly || !groupBusy)) {
            groupConnection = data.connection;
            groupCell = data.cell;
            settleGroupStatus();
            setGroupWaiting(false);
            groupChoices = data.choices;
            groupLimit = data.limit;
        }
        showTargets(targets, data);
        replyRid = typeof data.answerRid === 'string' && RID_PATTERN.test(data.answerRid) ? data.answerRid : '';
        var listener = targets.find(function (row) { return row.rid === replyRid; });
        replyRole = listener && typeof listener.role === 'string' ? listener.role : '';
        syncReplies();
    };

    // The server's profiles for the narrator form's Profile choice, for this page, opening and game only.
    window.chimChatSetNarratorProfiles = function (json) {
        var data = parse(json);
        if (!data || chat.hidden || data.page !== pageId || data.opening !== opening || data.token !== draftToken ||
            !Array.isArray(data.profiles) || data.profiles.length > 100) {
            return;
        }
        var valid = data.profiles.every(function (item) {
            return !!item && Number.isSafeInteger(item.id) && item.id > 0 && typeof item.label === 'string' && item.label.length <= 128;
        });
        if (!valid) {
            return;
        }
        narratorProfiles = data.profiles.map(function (item) { return {id: item.id, label: item.label}; });
        showNarratorProfileChoices(narratorProfile.value === '' ? null : Number(narratorProfile.value));
    };

    // Shows or hides the status line under the conversation.
    window.chimChatSetStatus = function (json) {
        var data = parse(json);
        var text = data && typeof data.text === 'string' ? data.text : '';
        // A refused target change reports its reason here instead of opening the narrator.
        if (text && narratorDraft) {
            narratorDraft.expires = 0;
        }
        showStatus(text);
        // Shown while a group choice waits: the plugin's reason for refusing it, which it sends before its list.
        if (groupBusy) {
            groupWaitStatus = text;
        }
    };

    // Settles the line waited on. Only an outcome for this page, this opening and the waited request
    // counts; anything else, malformed or late, is ignored and the line stays waited on. The box is
    // cleared only on acceptance, and only if the player has not edited it since sending. A refusal says
    // the line was kept only while the box still holds it unedited; after an edit it
    // says only that the line was not sent.
    window.chimChatSendResult = function (json) {
        var data = parse(json);
        if (!data || !pending || data.page !== pageId || data.request !== pending.request || data.opening !== opening
            || OUTCOMES.indexOf(data.outcome) < 0) {
            return;
        }
        var sent = pending;
        pending = null;
        if (data.outcome !== 'accepted') { syncReplies(); }
        var unedited = editRevision === sent.revision && withoutLineBreaks(input.value) === withoutLineBreaks(sent.value) && draftToken === sent.token;
        if (data.outcome === 'accepted') {
            clearSendWarning();
            if (unedited) {
                input.value = '';
            }
        } else if (sent.kind === 'smartWait') {
            // Armed again, so the kept scene is never sent to the NPCs as a line. The plugin's reason follows.
            smartWait = smartWaitOffer.offered && draftToken === sent.token;
            updatePlaceholder();
            showMode();
            showStatus(unedited ? 'Your Smart Wait scene was kept. Press Enter to try again.' : 'Your last Smart Wait scene was not sent.');
        } else if (sent.kind === 'perform') {
            // Armed again, so the kept topic is never sent to the NPCs as a line. The plugin's reason follows.
            perform = performOffer.offered && draftToken === sent.token;
            updatePlaceholder();
            showMode();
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
            sceneNoteInput.value = shortcut.text;
            input.value = '';
            editRevision++;
            updateTalkControls();
            setSceneNoteOpen(true, false);
            showNoteStatus('Check the note, then press Save (Ctrl+Enter).', '');
            return true;
        }
        if (shortcut.kind === 'injectChat') {
            injectAndChat(shortcut.text);
            return true;
        }
        if (shortcut.kind === 'narrator') {
            if (draftTarget !== 'npc' && draftTarget !== 'assistant') {
                // Already talking to the narrator: the line is sent as it is, without the @.
                return false;
            }
            var selected = narratorState && narratorState.definitions[narratorState.selected];
            if (narratorTarget.disabled || !selected || !selected.definition_id || narratorState.active) {
                showStatus('No narrator selected. Pick one under Edit Narrators.');
                return true;
            }
            // Keep the original @ in the box until acceptance, so the body is never parsed as another shortcut.
            narratorDraft = {target: narratorState.selected + '/' + selected.definition_id,
                revision: editRevision, value: input.value, expires: Date.now() + NARRATOR_SWITCH_MS};
            if (!narratorCommand('narratorTarget', {target: 'narrator'})) {
                narratorDraft = null;
            }
            return true;
        }
        if (shortcut.kind === 'direct' && directBlocked) {
            showStatus(draftTarget === 'npc' ? 'Nobody nearby can hear you.' : 'Switch back to the NPCs first.');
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
        if (smartWait && (kind === 'send' || kind === 'direct')) {
            submitSmartWait(text);
            return;
        }
        if (perform && (kind === 'send' || kind === 'direct')) {
            submitPerform(text);
            return;
        }
        // Who the line goes to: the draft target, or the in-game assistant for a ?text line. A ? line is read even while
        // nobody nearby would hear an NPC line, and the plugin keeps the assistant as the target afterwards.
        var lineTarget = draftTarget;
        var typedLine = !suggestion && !pending && (kind === 'send' || kind === 'direct');
        var shortcut = typedLine ? readShortcut(text) : null;
        if (shortcut && shortcut.kind === 'assistant' && kind === 'send' && assistantState.offered) {
            text = shortcut.text;
            lineTarget = 'assistant';
        } else if (typedLine && (!nobodyListening || worksWithoutNpc(shortcut))) {
            if (shortcut && routeShortcut(shortcut)) {
                return;
            }
            if (!shortcut && hypnosisArmed && kind === 'send' && draftTarget === 'npc' && text !== '') {
                submitHypnosis(text);
                input.focus();
                return;
            }
            if (!shortcut && injectChat && kind === 'send' && draftTarget === 'npc' && text !== '') {
                injectAndChat(text);
                input.focus();
                return;
            }
            if (shortcut) {
                text = shortcut.text;
                if (shortcut.kind === 'direct') {
                    kind = 'direct';
                }
                if (shortcut.kind === 'autoChat' && (kind !== 'send' || draftTarget !== 'npc' || !autoChatAvailable)) {
                    // Only a line to the NPCs, on a server that writes it, is Auto Chat; elsewhere ** is kept as typed.
                    text = input.value.replace(/[\r\n]+/g, ' ').trim();
                    shortcut = null;
                }
                if (shortcut && (shortcut.kind === 'speech' || shortcut.kind === 'cheat') && (kind !== 'send' || draftTarget !== 'npc')) {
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
        } else if (spectating && kind === 'send' && lineTarget === 'npc' && text !== '' && !cheatMode && !(shortcut && shortcut.kind === 'cheat')) {
            showStatus('Spectator is on. NPCs can\'t hear you.');
        } else if (text !== '') {
            var sent = {kind: kind, request: String(nextRequest++), value: input.value, token: draftToken, revision: editRevision, needsCheck: false};
            pending = sent;
            var command = {action: kind, target: lineTarget, text: text, token: sent.token, page: pageId, request: sent.request, opening: opening};
            if (shortcut && shortcut.kind === 'speech') {
                command.speech = shortcut.speech;
            }
            // Cheat Mode, chosen or for this "#" line, goes only with an ordinary line to the NPCs.
            var cheatLine = (shortcut && shortcut.kind === 'cheat') || (cheatMode && (!shortcut || shortcut.kind === 'speech'));
            if (cheatLine && kind === 'send' && lineTarget === 'npc') {
                command.compliance = 'obey';
            }
            // Auto Chat: a ** line, or any line to the NPCs while the mode is chosen (a % or !! line included).
            var lineAutoChat = shortcut ? shortcut.kind === 'autoChat' || (autoChat && shortcut.kind === 'speech') : autoChat;
            if (suggestion) {
                command.suggestedRid = replyRid;
            } else if (lineAutoChat && autoChatAvailable && kind === 'send' && lineTarget === 'npc') {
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

    // Outcomes of a scene note. "posting" means queued and not yet answered; only "posted" is a success.
    var NOTE_OUTCOMES = ['posting', 'posted', 'refused', 'unavailable', 'unconfirmed', 'not_sent', 'not_ready', 'other_game', 'not_received'];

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
        if (sendCommand({action: 'standingNoteSave', text: text, token: draftToken, opening: opening}) !== 'sent') {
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
        if (sendCommand({action: 'standingNoteClear', token: draftToken, opening: opening}) !== 'sent') {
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
        if (!data || data.page !== pageId || data.opening !== opening || (data.status !== 'ready' && data.status !== 'error')) {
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
        var result = sendCommand({action: 'sceneNoteQuery', page: pageId, request: asked.request, opening: opening});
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
        var sent = {request: String(nextNoteRequest++), value: text, token: draftToken, needsCheck: false};
        notePending = sent;
        var result = sendCommand({action: 'sceneNote', text: text, token: sent.token, page: pageId, request: sent.request, opening: opening});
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
        if (!data || !notePending || data.page !== pageId || data.request !== notePending.request || data.opening !== opening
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
        if (input.value === '' && draftToken === sent.token) {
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

    sceneNoteSave.addEventListener('click', saveStandingNote);
    sceneNoteClear.addEventListener('click', clearStandingNote);
    // Ctrl+Enter saves; plain Enter is left alone so a note is never saved by the key that sends a message.
    sceneNoteInput.addEventListener('keydown', function (event) {
        if ((event.key === 'Enter' || event.keyCode === 13) && event.ctrlKey && !event.isComposing) {
            event.preventDefault();
            saveStandingNote();
        }
    });

    // The Send button sends the typed line.
    sendButton.addEventListener('click', function () { submitLine('send'); });

    // Enter sends and Shift+Enter starts a new line, as in the original chatbox; in an opening that
    // Director Mode made, Enter gives the Director instruction instead. The key code is checked as well
    // because the in-game browser does not always report the key name.
    input.addEventListener('keydown', function (event) {
        enterSent = (event.key === 'Enter' || event.keyCode === 13) && !event.shiftKey && !event.isComposing;
        if (enterSent) {
            event.preventDefault();
            submitLine(directArmed && !directBlocked ? 'direct' : 'send');
        }
    });
    // The in-game browser gets a key's character apart from its keydown, so preventing the keydown does not stop
    // Enter from typing a line break. Left in, it would count as an edit and the sent line would stay in the box.
    input.addEventListener('keypress', function (event) {
        if (enterSent) {
            event.preventDefault();
        }
    });

    // Esc anywhere on the page closes the private narrator popover first, then the chat. The key code
    // is checked as well because the in-game browser does not always report the key name for Esc.
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            // An open dropdown closes first, and its trigger keeps the keyboard.
            var openSelector = TILE_SELECTORS.filter(function (selector) {
                return !selector.list.classList.contains('hidden');
            })[0];
            if (openSelector) {
                closeTileMenu(openSelector, true);
                return;
            }
            if (!moodCustomForm.classList.contains('hidden')) {
                setMoodCustomOpen(false, true);
                return;
            }
            if (!narratorPanel.hidden) {
                setNarratorPanelOpen(false, true);
                return;
            }
            sendCommand({action: 'close', opening: opening});
        }
    });

    // The Current Target sub-button opens the private narrator popover, or closes it when open; focus stays on
    // the sub-button as before.
    narratorToggle.addEventListener('click', function () {
        setNarratorPanelOpen(narratorPanel.hidden, false);
    });
    // The popover's close button closes it and returns focus to the sub-button that opened it.
    document.getElementById('narrator-close').addEventListener('click', function () {
        setNarratorPanelOpen(false, true);
    });
    // A click outside the popover and its button closes it, as the original's menus do.
    document.addEventListener('click', function (event) {
        // In the Advanced drawer (page version 31) the narrator editor is a section of the drawer, so an
        // outside click leaves it open; only its toggle, close button or Esc closes it.
        if (!narratorPanel.hidden && !narratorPanel.closest('.chat-drawer') && !narratorPanel.contains(event.target) &&
            !narratorToggle.contains(event.target)) {
            setNarratorPanelOpen(false, false);
        }
        TILE_SELECTORS.forEach(function (selector) {
            if (!selector.list.classList.contains('hidden') && !selector.list.parentNode.contains(event.target)) {
                closeTileMenu(selector, false);
            }
        });
        if (!moodCustomForm.classList.contains('hidden') && !moodSelector.list.parentNode.contains(event.target)) {
            setMoodCustomOpen(false, false);
        }
    });

    // The Soulgaze menu sends its actions; Vanilla Dialogue asks for the other value.
    bindTileSelector(soulgazeSelector, sendSoulgaze);
    vanillaButton.addEventListener('click', toggleVanillaDialogue);
    spectatorButton.addEventListener('click', toggleSpectator);

    closeButton.addEventListener('click', function () {
        sendCommand({action: 'close', opening: opening});
    });

    // The title opens the CHIM menu: the plugin closes the chat first. A typed draft is kept as on close.
    document.getElementById('chat-menu').addEventListener('click', function () {
        sendCommand({action: 'menu', opening: opening});
    });

    // Wait Here closes the chat once the plugin took it; Halt keeps it open and says what happens.
    followButton.addEventListener('click', function () {
        sendCommand({action: 'follow', token: draftToken, opening: opening});
    });
    waitButton.addEventListener('click', function () {
        sendCommand({action: 'wait', token: draftToken, opening: opening});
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
        sendCommand({action: 'halt', token: draftToken, opening: opening});
        input.focus();
    });
    haltButton.addEventListener('blur', disarmHalt);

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

    // Each choice asks the plugin; the badge changes only when it answers with what is in use.
    bindTileSelector(modeSelector, chooseMode);
    continueButton.addEventListener('click', function () {
        requestContinue(false);
    });
    bindTileSelector(speechSelector, function (speech) {
        if (speechMode !== '' && speech !== speechMode) {
            deliveryAsked = true;
            sendCommand({action: 'lineDelivery', speech: speech, opening: opening});
        }
    });
    bindTileSelector(modelSelector, function (mode) {
        if (modelMode !== '' && mode !== modelMode) {
            modelAsked = true;
            sendCommand({action: 'llmMode', mode: mode, opening: opening});
        }
    });
    positionButtons.forEach(function (button) {
        button.addEventListener('click', function () {
            applyPosition(button.dataset.position);
            savePosition(button.dataset.position);
        });
    });
    applyPosition(loadPosition());
    bindTileSelector(moodSelector, function (mood) {
        // Custom asks for the text first; it is sent only from the text box.
        if (mood === CUSTOM_MOOD) {
            if (playerMood !== '') {
                setMoodCustomOpen(true, false);
            }
            return;
        }
        if (playerMood !== '' && mood !== playerMood && MOODS.indexOf(mood) >= 0) {
            deliveryAsked = true;
            sendCommand({action: 'lineDelivery', mood: mood, opening: opening});
        }
    });

    moodCustomForm.addEventListener('submit', function (event) {
        event.preventDefault();
        applyCustomMood();
    });
    document.getElementById('chat-mood-custom-cancel').addEventListener('click', function () {
        setMoodCustomOpen(false, true);
    });
    // Enter in the box uses the mood and never reaches the message box's own keys.
    moodCustomInput.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' || event.keyCode === 13) {
            event.preventDefault();
            event.stopPropagation();
            applyCustomMood();
        }
    });
    moodCustomInput.addEventListener('input', function () {
        moodCustomInput.setAttribute('aria-invalid', 'false');
        moodCustomError.hidden = true;
    });

    // The plugin's speech mode and mood, after a press or after a line used a whisper, close talk or shout.
    window.chimChatSetLineDelivery = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || data.opening !== opening) {
            return;
        }
        showLineDelivery(data.speech, data.mood, data.customMood);
        if (!deliveryAsked) {
            return;
        }
        deliveryAsked = false;
        var speechText = speechMode === 'normal' ? 'Normal' : SPEECH_LABELS[speechMode] + ' (next line only)';
        showStatus('Speech mode: ' + speechText + '. Mood: ' + moodSelector.badge.textContent + '.');
    };

    // Spectator mode, when the window opens and after a change; problem says why a change did not apply.
    window.chimChatSetSpectator = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || data.opening !== opening) {
            return;
        }
        showSpectator(data.enabled);
        if (typeof data.problem === 'string' && data.problem !== '') {
            showStatus(data.problem);
        }
    };

    // The plugin's LLM mode, when the window opens and after a choice; problem says why a choice did not apply.
    window.chimChatSetModel = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || data.opening !== opening) {
            return;
        }
        setModelModes(data.modes);
        showModelMode(data.mode);
        if (typeof data.problem === 'string' && data.problem !== '') {
            modelAsked = false;
            showStatus(data.problem);
        } else if (modelAsked && modelMode !== '') {
            modelAsked = false;
            showStatus('Model: ' + modelSelector.badge.textContent + '. Applies from the next line.');
        }
    };

    // Whether the player's current location has a stored visual description, for this page and opening.
    window.chimChatSetVisualContext = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || data.opening !== opening) {
            return;
        }
        visualContextState = data.state === 'stored' || data.state === 'missing' ? data.state : 'unknown';
        visualContextLocation = typeof data.location === 'string' ? data.location.trim() : '';
        renderSoulgazeStatus();
    };

    // The plugin's answer to the Vanilla Dialogue button: the value now in use, for this page and opening.
    window.chimChatSetVanillaDialogue = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || data.opening !== opening) {
            return;
        }
        showVanillaDialogue(data.enabled);
    };

    window.chimChatSetHypnosis = function (json) {
        var data = parse(json);
        if (!data || data.page !== pageId || data.opening !== opening) {
            return;
        }
        showHypnosis(data);
        if (typeof data.message === 'string' && data.message !== '') {
            showStatus(data.message);
        }
    };

    hypnosisUndoButton.addEventListener('click', function () {
        if (hypnosisState.busy || !hypnosisState.undo) {
            return;
        }
        if (sendCommand({action: 'hypnosisUndo', token: draftToken, opening: opening}) !== 'sent') {
            showStatus('Undo did not reach the game.');
        }
    });

    // The title bar and keyboard shortcuts share the remembered drawer state.
    Object.keys(DRAWERS).forEach(function (name) {
        DRAWERS[name].opener.addEventListener('click', function () {
            setDrawerOpen(name, DRAWERS[name].panel.hidden);
        });
        setDrawerOpen(name, drawerWasOpen(name));
    });
    Array.prototype.slice.call(document.querySelectorAll('.chat-drawer-close')).forEach(function (button) {
        button.addEventListener('click', function () {
            setDrawerOpen(button.dataset.drawer, false);
            DRAWERS[button.dataset.drawer].opener.focus();
        });
    });
    document.addEventListener('keydown', function (event) {
        if (!event.ctrlKey || event.altKey || event.metaKey) {
            return;
        }
        var name = event.key === '[' || event.keyCode === 219 ? 'scene' : (event.key === ']' || event.keyCode === 221 ? 'advanced' : '');
        if (name !== '') {
            event.preventDefault();
            setDrawerOpen(name, DRAWERS[name].panel.hidden);
        }
    });
    refreshFoldSummaries();

    // Report compatibility only after the page can receive commands and handle Escape.
    window.chimChatVersion = 49;
}());
