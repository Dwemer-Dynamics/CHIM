// CHIM narrator selection, editor, private history and idle cue acknowledgements.
'use strict';

window.ChimChat.createNarrator = function (session, {
    chat, parse, sendCommand, showStatus, NUMBER_PATTERN, isNewerOpening, setDrawerOpen,
    refreshFoldSummaries, targetTabs, showTargetTab
}) {
    var narratorCue = document.getElementById('narrator-cue');
    // Clear also advances the receipt so a delayed show cannot resurrect a retired cue.
    var latestCue = '';
    var offeredCue = '';
    var cueTimer = 0;
    var cueTicket = null;
    var narratorPanel = document.getElementById('narrator-panel');
    var narratorToggle = document.getElementById('narrator-toggle');
    var narratorToggleName = document.getElementById('narrator-toggle-name');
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

    // Include the checkpoint for the definition the player saw.
    function narratorCommand(action, data) {
        if (session.draftToken === '') {
            showStatus('Load a game before using the narrator.');
            return false;
        }
        var checkpoint = narratorState && typeof narratorState.checkpoint === 'string' ? narratorState.checkpoint : '';
        var command = Object.assign({action: action, token: session.draftToken, opening: session.opening, checkpoint: checkpoint}, data);
        if (sendCommand(command) !== 'sent') {
            showStatus('The narrator action did not reach CHIM.');
            return false;
        }
        return true;
    }

    // The mode tile can switch to the selected narrator only when one is available.
    function chooseNarrator() {
        if (narratorTarget.disabled || !narratorState || narratorState.active) {
            showStatus('No narrator selected. Pick one under Edit Narrators.');
        } else {
            narratorCommand('narratorTarget', {target: 'narrator'});
        }
    }

    // Pin an @ draft to the exact definition that must answer the switch.
    function draftRecipient() {
        var selected = narratorState && narratorState.definitions[narratorState.selected];
        if (narratorTarget.disabled || !selected || !selected.definition_id || narratorState.active) {
            showStatus('No narrator selected. Pick one under Edit Narrators.');
            return null;
        }
        return narratorState.selected + '/' + selected.definition_id;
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

    // Changing definitions also changes which history and profile can be edited.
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

    // A fresh selection must never inherit another narrator's retirement prompt.
    function hideRetireConfirm() {
        narratorRetireConfirm.hidden = true;
        narratorRetireQuestion.textContent = '';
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

    // Rebuild the list and editor from the same snapshot, including any private addressee.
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

    // Drops text as well as visibility. Pending frame callbacks recheck the same cue identity.
    function hideCue() {
        cueTicket = null;
        offeredCue = '';
        clearTimeout(cueTimer);
        narratorCue.hidden = true;
        narratorCue.textContent = '';
    }

    // Ends a cue for good and tells the plugin, which may hide the idle page again.
    function dropCue(cue) {
        hideCue();
        sendCommand({action: 'narratorCueHidden', page: session.pageId, cue: cue});
    }

    // Cue IDs are bounded decimal strings belonging to one page.
    function readCue(json) {
        var data = parse(json);
        return data && data.page === session.pageId && typeof data.cue === 'string' &&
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
            dropCue(data.cue);
        }
    };

    // Only the idle viewer can accept a pending cue.
    function acknowledgeCueOffer() {
        if (chat.hidden && offeredCue) {
            sendCommand({action: 'narratorCueReady', page: session.pageId, cue: offeredCue});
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
        // Recheck after each animation frame because the chat may have reopened.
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
                    dropCue(ticket.id);
                }
            }, Math.max(0, data.expires - Date.now()));
            requestAnimationFrame(function () {
                if (isCurrentCue() && !narratorCue.hidden && narratorCue.textContent === data.text) {
                    sendCommand({action: 'narratorCueRendered', page: session.pageId, cue: data.cue});
                }
            });
        });
    };

    // Bind definition changes and edits after the Scene tabs are ready.
    function bindEditor() {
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
    }

    // Fill the addressed object's saved history without changing focus, the target or a typed draft.
    window.chimChatSetObjectHistory = function (json) {
        var data = parse(json);
        if (!data || chat.hidden || data.page !== session.pageId || data.opening !== session.opening || data.token !== session.draftToken
            || !narratorState || data.checkpoint !== narratorState.checkpoint || data.object !== narratorState.object
            || !Array.isArray(data.history) || data.history.length > 32) {
            return;
        }
        narratorState.addressed = {id: data.object, history: data.history};
        var id = narratorDefinition.value;
        showNarratorHistory(id, narratorState.definitions[id]);
    };

    // The server's profiles for the narrator form's Profile choice, for this page, opening and game only.
    window.chimChatSetNarratorProfiles = function (json) {
        var data = parse(json);
        if (!data || chat.hidden || data.page !== session.pageId || data.opening !== session.opening || data.token !== session.draftToken ||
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

    // Profile choices are supplied separately for each opening.
    function startNarrator(data) {
        narratorProfiles = [];
        showNarrator(data.narrator);
    }

    // Escape returns focus to the button that opened the editor.
    function closeActivePanel() {
        if (!narratorPanel.hidden) {
            setNarratorPanelOpen(false, true);
            return true;
        }
        return false;
    }

    // An outside click dismisses only a floating editor.
    function closeOutsidePanel(event) {
        // In the Advanced drawer (page version 31) the narrator editor is a section of the drawer, so an
        // outside click leaves it open; only its toggle, close button or Esc closes it.
        if (!narratorPanel.hidden && !narratorPanel.closest('.chat-drawer') && !narratorPanel.contains(event.target) &&
            !narratorToggle.contains(event.target)) {
            setNarratorPanelOpen(false, false);
        }
    }

    // Keep the toggle and close button focus behaviour distinct.
    function bindPanel() {
        // The Current Target sub-button opens the private narrator popover, or closes it when open; focus stays on
        // the sub-button as before.
        narratorToggle.addEventListener('click', function () {
            setNarratorPanelOpen(narratorPanel.hidden, false);
        });
        // The popover's close button closes it and returns focus to the sub-button that opened it.
        document.getElementById('narrator-close').addEventListener('click', function () {
            setNarratorPanelOpen(false, true);
        });
    }

    return {
        showNarrator, startNarrator, setNarratorPanelOpen, closeOutsidePanel, closeActivePanel,
        bindEditor, bindPanel, hideCue, acknowledgeCueOffer, chooseNarrator, draftRecipient, narratorCommand
    };
};
