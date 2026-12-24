/*
 * CHIM chat edits the profile of the Scene row named by rid. Background Life stays
 * bound to the NPC who answers when the chat opens.
 * Profile commands and responses carry rid as well as the opening and game token.
 * Native -> web (sent when the window opens and after each change):
 *   window.chimChatSetProfile(json) {"page", "opening", "token", "state": "none" | "loading" | "ready" | "error",
 *     "reason" (why there is no menu, for "none"), "problem" (why the last change did not apply, or ""), "writing",
 *     "data"} where data, for "ready", is {"target", "locked", "rotateMode", "profile": {"id", "assigned", "label"},
 *     "profiles": [{"id", "label"}], "random": {"on", "source"}, "middleTerm": {"on", "source"},
 *     "connectors": [{"role", "label"}]}.
 *   window.chimChatSetBgl(json) {"page", "opening", "token", "state": "none" | "ready" | "busy" | "unregistered" |
 *     "unsupported", "name", "enrolled", "message" (the outcome of the last press, or "")}.
 * Web -> native: {"action": "profileAssign", "profile"}, {"action": "profileSetting", "setting": "random" |
 *   "middleTerm", "enabled"}, {"action": "profileRefresh"} and {"action": "bgl", "enabled"}, each with "token"
 *   and "opening". The menu and the button change only when the plugin answers with what the server holds.
 * Random LLM is the switch of the profile the NPC uses (dialogue.connector.rotate), which applies while Model
 * is Random (the rotate mode); Middle Term Memory is the NPC's own switch. Automatic diaries need consent on the server's Diaries
 * page, which the chat does not give.
 * The menu opens as a popup over the chat with a dimmed backdrop. ×, Esc and a backdrop click close it, Tab stays
 * inside it, and the Scene row's Profile button takes the keyboard back.
 */
(function () {
    'use strict';

    var NUMBER_PATTERN = /^[1-9][0-9]*$/;
    var STATE_LABELS = {on: 'On', off: 'Off'};

    // The Scene row's Profile button that opened the popup; null while it is closed.
    var toggle = null;
    var dialog = document.getElementById('profile-dialog');
    var panel = document.getElementById('profile-panel');
    var title = document.getElementById('profile-panel-target');
    var slotLine = document.getElementById('profile-panel-slot');
    var problemLine = document.getElementById('profile-problem');
    var select = document.getElementById('profile-select');
    var assignHint = document.getElementById('profile-assign-hint');
    var randomToggle = document.getElementById('profile-random');
    var randomHint = document.getElementById('profile-random-hint');
    var middleToggle = document.getElementById('profile-middle-term');
    var middleHint = document.getElementById('profile-middle-term-hint');
    var connectorList = document.getElementById('profile-connectors');
    var refreshButton = document.getElementById('profile-refresh');
    var bglButton = document.getElementById('chat-bgl');
    var chat = document.getElementById('focus-chatbox-modal');
    var chatStatus = document.getElementById('chat-status');

    // The opening and game token the plugin last named; commands carry them back.
    var opening = '';
    var token = '';
    // The last menu state and data shown, and whether a change is waiting for the plugin's answer.
    var profileState = 'none';
    var profileData = null;
    var profileWriting = false;
    // The last Background Life state, and the direction of a press still waiting.
    var bglState = 'none';
    var bglEnrolled = false;
    var bglName = '';
    var bglAsked = null;

    // Reads the plugin's JSON argument; anything malformed is ignored.
    function parse(json) {
        try {
            var value = JSON.parse(json);
            return value && typeof value === 'object' ? value : null;
        } catch (error) {
            return null;
        }
    }

    // True when newOpening is a later opening than current; both are whole numbers as text.
    function isNewerOpening(newOpening, current) {
        if (newOpening.length !== current.length) {
            return newOpening.length > current.length;
        }
        return newOpening > current;
    }

    // Takes a message of this page and of the current or a newer opening; a newer one closes the menu first.
    function acceptOpening(data) {
        if (!data || data.page !== window.chimChatPageId || typeof data.opening !== 'string' || !NUMBER_PATTERN.test(data.opening) ||
            typeof data.token !== 'string') {
            return false;
        }
        if (data.opening !== opening) {
            if (opening !== '' && !isNewerOpening(data.opening, opening)) {
                return false;
            }
            opening = data.opening;
            setPanelOpen(false, false);
            profileWriting = false;
            bglAsked = null;
            showProblem('');
        }
        token = data.token;
        return true;
    }

    // Sends one command to the plugin; returns false when it did not get there.
    function sendCommand(command) {
        if (command.action !== 'bgl') {
            if (!toggle) { return false; }
            command.rid = toggle.parentNode.dataset.rid;
        }
        command.opening = opening;
        command.token = token;
        if (typeof window.chimChatCommand !== 'function') {
            console.log('chimChatCommand', command);
            return false;
        }
        try {
            window.chimChatCommand(JSON.stringify(command));
            return true;
        } catch (error) {
            return false;
        }
    }

    // Shows why the last change did not apply; '' hides it.
    function showProblem(text) {
        problemLine.textContent = text;
        problemLine.hidden = text === '';
    }

    // Opens or closes the Profile popup; with returnFocus its toggle takes the keyboard back. An opened popup puts
    // the keyboard on its first usable control.
    function setPanelOpen(open, returnFocus) {
        if (!toggle) { return; }
        var wasOpen = !dialog.hidden;
        dialog.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open && !wasOpen) {
            (focusableControls()[0] || document.getElementById('profile-close')).focus();
        } else if (!open && wasOpen && returnFocus) {
            toggle.focus();
        }
        if (!open) {
            toggle = null;
        }
    }

    // The popup's controls the keyboard can reach now, in page order.
    function focusableControls() {
        return Array.prototype.filter.call(panel.querySelectorAll('button, select'), function (control) {
            return !control.disabled && !control.hidden && control.offsetParent !== null;
        });
    }

    // Marks one switch on or off and enables it only when the plugin can change it now.
    function showSwitch(button, on, enabled) {
        button.classList.toggle('on', on);
        button.classList.toggle('off', !on);
        button.setAttribute('aria-checked', on ? 'true' : 'false');
        button.querySelector('.profile-default-state').textContent = on ? STATE_LABELS.on : STATE_LABELS.off;
        button.disabled = !enabled;
    }

    // Fills the assigned profile select with every profile, plus the one in use when the list does not hold it.
    function showProfileChoices(data, enabled) {
        select.replaceChildren();
        var inUse = data.profile && typeof data.profile.id === 'number' ? data.profile.id : 0;
        var profiles = Array.isArray(data.profiles) ? data.profiles : [];
        var listed = profiles.some(function (item) { return item.id === inUse; });
        if (!listed) {
            var current = document.createElement('option');
            current.value = '';
            current.textContent = inUse === 0 ? 'No profile' : data.profile.label || 'Profile ' + inUse;
            select.appendChild(current);
        }
        profiles.forEach(function (item) {
            var option = document.createElement('option');
            option.value = String(item.id);
            option.textContent = item.label || 'Profile ' + item.id;
            option.selected = item.id === inUse;
            select.appendChild(option);
        });
        select.disabled = !enabled || profiles.length === 0 || data.locked === true;
        if (data.locked === true) {
            assignHint.textContent = 'This NPC\'s profile is locked on the NPC page.';
        } else if (profiles.length === 0) {
            assignHint.textContent = 'No profiles yet. Create one on the server\'s Profiles page.';
        } else {
            assignHint.textContent = 'Only affects ' + (data.target || 'this NPC') + '.';
        }
    }

    // Lists the connectors the profile in use resolves to.
    function showConnectors(data) {
        connectorList.replaceChildren();
        var connectors = data && Array.isArray(data.connectors) ? data.connectors : [];
        if (connectors.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'profile-connector-empty';
            empty.textContent = data ? 'No services are configured for this profile.' : 'Select a single NPC to see its services.';
            connectorList.appendChild(empty);
            return;
        }
        connectors.forEach(function (connector) {
            var row = document.createElement('div');
            row.className = 'profile-connector-row';
            row.setAttribute('role', 'listitem');
            var role = document.createElement('div');
            role.className = 'profile-connector-slot';
            role.textContent = typeof connector.role === 'string' ? connector.role : '';
            var name = document.createElement('div');
            name.className = 'profile-connector-name';
            name.textContent = typeof connector.label === 'string' ? connector.label : '';
            name.title = name.textContent;
            row.append(role, name);
            connectorList.appendChild(row);
        });
    }

    // Draws the popup from the last state the plugin sent.
    function renderProfile(reason) {
        var data = profileState === 'ready' ? profileData : null;
        var random = data && data.random ? data.random : {on: false, source: ''};
        var middle = data && data.middleTerm ? data.middleTerm : {on: false, source: ''};
        var editable = !!data && !profileWriting;
        // Before the profile is read the popup names the Scene row it was opened from.
        var rowName = toggle && toggle.parentNode.querySelector('.scene-name');
        title.textContent = data && data.target ? data.target : (rowName && rowName.textContent) || 'no NPC';
        // The profile select already names an assigned profile, so the subtitle only flags the server default.
        slotLine.hidden = false;
        if (data && data.profile && data.profile.id) {
            slotLine.textContent = (data.profile.label || 'Profile ' + data.profile.id) + ' (server default)';
            slotLine.hidden = !!data.profile.assigned;
        } else if (profileState === 'loading') {
            slotLine.textContent = 'Reading the profile...';
        } else {
            slotLine.textContent = profileState === 'error' ? 'The profile could not be read. Press Read Again.' : 'No profile in use';
        }
        if (data) {
            showProfileChoices(data, editable);
        } else {
            select.replaceChildren(new Option('No profile available', ''));
            select.disabled = true;
            assignHint.textContent = profileState === 'none' ? reason : 'Select a single NPC to assign a profile.';
        }
        // Random model is the profile's switch; an NPC that overrides it keeps its own, set on the NPC page.
        var npcOwnsRandom = random.source === 'npc';
        showSwitch(randomToggle, random.on, editable && !npcOwnsRandom && !!(data.profile && data.profile.id));
        if (!data) {
            randomHint.textContent = 'Select a single NPC to change this.';
        } else if (profileWriting) {
            randomHint.textContent = 'Saving the last change...';
        } else if (npcOwnsRandom) {
            randomHint.textContent = 'Change this on the NPC page.';
        } else if (!(data.profile && data.profile.id)) {
            randomHint.textContent = 'Assign a profile to use this.';
        } else if (!data.rotateMode) {
            randomHint.textContent = 'Set Model to Random to use this.';
        } else {
            randomHint.textContent = 'Picks a random model each reply. Affects the whole profile.';
        }
        showSwitch(middleToggle, middle.on, editable);
        if (!data) {
            middleHint.textContent = 'Select a single NPC to change this.';
        } else if (profileWriting) {
            middleHint.textContent = 'Saving the last change...';
        } else {
            middleHint.textContent = 'Adds a summary of recent conversations.';
        }
        showConnectors(data);
        refreshButton.hidden = profileState !== 'error';
    }

    window.chimChatSetProfile = function (json) {
        var data = parse(json);
        if (!acceptOpening(data) || ['none', 'loading', 'ready', 'error'].indexOf(data.state) < 0) {
            return;
        }
        if (!toggle) { profileWriting = data.writing === true; return; }
        if (data.rid !== toggle.parentNode.dataset.rid) { return; }
        profileState = data.state;
        profileWriting = data.writing === true;
        if (data.state === 'ready') {
            profileData = data.data && typeof data.data === 'object' ? data.data : null;
            if (!profileData) {
                profileState = 'error';
            }
        } else if (data.state !== 'loading') {
            profileData = null;
        }
        // A problem stays shown until the next change or opening, across the read that follows it.
        if (typeof data.problem === 'string' && data.problem !== '') {
            showProblem(data.problem);
        }
        renderProfile(typeof data.reason === 'string' ? data.reason : '');
    };

    window.chimChatSetBgl = function (json) {
        var data = parse(json);
        if (!acceptOpening(data) || ['none', 'ready', 'busy', 'unregistered', 'unsupported'].indexOf(data.state) < 0) {
            return;
        }
        bglState = data.state;
        bglEnrolled = data.enrolled === true;
        bglName = typeof data.name === 'string' ? data.name : '';
        if (data.state !== 'busy') {
            bglAsked = null;
        }
        if (typeof data.message === 'string' && data.message !== '') {
            chatStatus.textContent = data.message;
        }
        renderBgl();
    };

    // Shows Join or Leave Background Life for the NPC target, or why neither can be pressed.
    function renderBgl() {
        var label = bglEnrolled ? 'Leave Background Life' : 'Join Background Life';
        var text = bglEnrolled ? 'Remove ' + bglName + ' from Background Life.' : 'Add ' + bglName + ' to Background Life.';
        if (bglState === 'busy') {
            label = bglAsked === false ? 'Leaving...' : 'Joining...';
            text = 'Waiting for the server.';
        } else if (bglState === 'unregistered') {
            text = 'The server has no CHIM record for ' + bglName + ' in this game yet. Talk to them once, then reopen the chat.';
        } else if (bglState === 'unsupported') {
            text = 'This CHIM server has no Background Life.';
        }
        bglButton.hidden = bglState === 'none';
        bglButton.textContent = label;
        bglButton.disabled = bglState !== 'ready';
        bglButton.classList.toggle('busy', bglState === 'busy');
        bglButton.classList.toggle('enrolled', bglEnrolled && bglState === 'ready');
        bglButton.title = text;
    }

    // Keep one popup and bind every read and write to the Scene row that opened it.
    document.getElementById('chat-target-list').addEventListener('click', function (event) {
        var button = event.target.closest('.scene-profile');
        if (!button) { return; }
        var same = button === toggle;
        if (profileWriting && !same) {
            showProblem('Wait for the current profile change to finish.');
            return;
        }
        setPanelOpen(false, false);
        if (same) { return; }
        toggle = button;
        profileState = 'loading';
        profileData = null;
        showProblem('');
        renderProfile('');
        setPanelOpen(true, false);
        if (!sendCommand({action: 'profileRefresh'})) {
            profileState = 'error';
            renderProfile('');
            showProblem('The profile request did not reach CHIM.');
        }
    });
    dialog.querySelector('.profile-dialog-backdrop').addEventListener('click', function () {
        setPanelOpen(false, true);
    });
    // Tab and Shift+Tab cycle inside the popup while it is open.
    panel.addEventListener('keydown', function (event) {
        if (event.key !== 'Tab' && event.keyCode !== 9) {
            return;
        }
        var controls = focusableControls();
        if (controls.length === 0) {
            event.preventDefault();
            return;
        }
        var index = controls.indexOf(document.activeElement);
        var next = event.shiftKey ? (index <= 0 ? controls.length - 1 : index - 1) : (index + 1) % controls.length;
        event.preventDefault();
        controls[next].focus();
    });
    document.getElementById('profile-close').addEventListener('click', function () {
        setPanelOpen(false, true);
    });
    refreshButton.addEventListener('click', function () {
        showProblem('');
        sendCommand({action: 'profileRefresh'});
    });
    select.addEventListener('change', function () {
        var profile = Number(select.value);
        if (!profileData || !profile) {
            return;
        }
        showProblem('');
        select.disabled = true;
        if (!sendCommand({action: 'profileAssign', profile: profile})) {
            showProblem('The change did not reach CHIM. Try again.');
            renderProfile('');
        }
    });
    [randomToggle, middleToggle].forEach(function (button) {
        button.addEventListener('click', function () {
            if (button.disabled) {
                return;
            }
            showProblem('');
            button.disabled = true;
            if (!sendCommand({action: 'profileSetting', setting: button.dataset.setting, enabled: button.getAttribute('aria-checked') !== 'true'})) {
                showProblem('The change did not reach CHIM. Try again.');
                renderProfile('');
            }
        });
    });
    bglButton.addEventListener('click', function () {
        if (bglButton.disabled) {
            return;
        }
        bglAsked = !bglEnrolled;
        if (sendCommand({action: 'bgl', enabled: bglAsked})) {
            bglState = 'busy';
        } else {
            bglAsked = null;
            chatStatus.textContent = 'Background Life did not reach CHIM. Try again.';
        }
        renderBgl();
    });

    // Esc closes the popup before chat.js would close the chat: this listener runs first, in the capture phase.
    document.addEventListener('keydown', function (event) {
        if ((event.key === 'Escape' || event.keyCode === 27) && !dialog.hidden) {
            event.preventDefault();
            event.stopPropagation();
            setPanelOpen(false, true);
        }
    }, true);
    // The menu belongs to one opening: it closes with the chat window.
    new MutationObserver(function () {
        if (chat.hidden) {
            setPanelOpen(false, false);
        }
    }).observe(chat, {attributes: true, attributeFilter: ['hidden']});

    renderProfile('Look at an AI-enabled NPC, then open the chat.');
    renderBgl();
}());
