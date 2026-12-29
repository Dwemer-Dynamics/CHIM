/*
 * CHIM menu behaviour. The menu is laid out like the original CHIM master menu and lists only what
 * CHIM offers. It runs nothing itself: every button asks the plugin, which decides.
 *
 * Web -> native: window.chimMasterMenuCommand(json), registered by the plugin, with
 *   {"action": "chat", "opening"}       the CHIM Chat button: the menu closes and the chat opens
 *   {"action": "utilities", "opening"}  the Utilities button under Tools: the menu closes and the
 *                                       Utilities window opens
 *   {"action": "browserHome", "opening"}  the Server Home button: the menu closes and the server
 *                                       home page opens in the in-game browser
 *   {"action": "plugins", "opening"}  the Plugins button: the menu closes and the in-game
 *                                       Plugins window opens
 *   {"action": "customLocation", "opening"}  the Custom Location button: the menu closes and the
 *                                       Utilities window opens on its Custom location card alone
 *   {"action": "diaries", "opening"}    the Diaries button: the menu closes and CHIM's read-only
 *                                       Diaries page opens
 *   {"action": "backgroundLife", "opening"}  the Background Life button: the menu closes and CHIM's
 *                                       Background Life page opens
 *   {"action": "infoHud", "opening"}    the Info HUD switch: the passive Info HUD is turned on or
 *                                       off; the menu stays open and shows the new state
 *   {"action": "interact", "opening"}   the Interact button: the menu closes and the plugin opens the
 *                                       chooser for the reference under the crosshair
 *   {"action": "settings", "opening"}   the Settings button: the menu closes and Settings opens
 *   {"action": "context", "opening"}   the Context Window switch: shows or hides the passive Recent
 *                                       Context viewer; the menu stays open
 *   {"action": "close", "opening"}      Esc or the close button
 *   {"action": "npcTab", "tab": "roleplay", "opening"}  open the wheel NPC's Profile
 *   {"action": "npcBackgroundLife", "opening"}  open Background Life for the wheel NPC
 *   {"action": "contextCorner" | "infoHudCorner", "value": "0".."3", "opening"}  save a HUD position
 *   {"action": "npcActivate" | "npcDeactivate", "opening"}  set AI for the wheel NPC
 *   {"action": "npcPortrait", "opening"}  the NPC wheel's New portrait: the menu closes and a new headshot is taken
 * opening is the one given by the last chimMasterMenuSetState; the plugin ignores a command of an
 * earlier opening, so a click that arrives after the menu closed does nothing.
 * Native -> web:
 *   {"action": "objectNpcCreate", "opening", "item", "name", "bio", "voice", "private"}  Make this an NPC's button:
 *                                       the item at list position item (a whole number) becomes an NPC; voice is a
 *                                       vanilla voice type, or empty for a random one; private (a boolean) keeps it
 *                                       heard by the player only. The menu closes once it is queued
 *   window.chimMasterMenuSetState(json) {"opening", "contextVisible", "infoHudVisible", "server", "version",
 *     "objectNpc": {"items", "reason", "open"}, "npc", "phantasm"}: the names of the items Make this an NPC offers (the aimed one
 *     first, then nearby ones), or why there is none, and whether the menu opens on that section (the power).
 *     npc is null for the full menu, or the NPC whose wheel opens:
 *     {"name", "race", "location", "managed", "active", "follower", "dead", "portrait", "portraitUrl", "canRefresh"};
 *     managed means the server has a record of them to edit in this load, active that CHIM drives them. portrait is
 *     this session's live picture, portraitUrl the stored portrait (or race art) on the server, and canRefresh says
 *     whether New portrait can take a headshot.
 *     phantasm is {"stills", "figures"}: whether Create Character may ask the Phantasm renderer for worn outfit
 *     pictures and for a full-body picture of a placed character; missing or false keeps its static pictures.
 *     server is true while the plugin is connected to the CHIM server; it is shown under the title.
 *     sent when the menu opens and after the switch changed; opening is a whole number above 0 as
 *     text, the two flags say whether the Recent Context and the Info HUD are on, and version is the
 *     plugin version for the footer. A malformed state, or one of an earlier opening, is ignored.
 */
(function () {
    'use strict';

    // Checked by the plugin before it opens the menu: a page of another version is never focused.
    window.chimMasterMenuVersion = 23;

    // An opening as the plugin writes it: a whole number above 0 as text, never longer than 20 digits.
    var NUMBER_PATTERN = /^[1-9][0-9]{0,19}$/;
    // Longest version text shown; the plugin's is far shorter ("1.2.3.0 (abc1234)").
    var MAX_VERSION_LENGTH = 64;

    var modal = document.getElementById('master-modal');
    var closeButton = document.getElementById('menu-close');
    var chatButton = document.getElementById('chim-chat-button');
    var contextButton = document.getElementById('context-window-button');
    var contextState = document.getElementById('context-window-state');
    var contextHelp = document.getElementById('context-help');
    var utilitiesButton = document.getElementById('utilities-button');
    var footerHelp = document.getElementById('hover-description');
    var versionLine = document.getElementById('plugin-version');
    var serverLine = document.getElementById('master-menu-server');
    // Make this an NPC: its section replaces the menu's buttons until Back.
    var menuGroup = document.querySelector('#master-modal .modal-content > .settings-group');
    var objectPanel = document.getElementById('object-npc-panel');
    var objectItem = document.getElementById('object-npc-item');
    var objectItemField = document.getElementById('object-npc-item-field');
    var objectMissing = document.getElementById('object-npc-missing');
    var objectName = document.getElementById('object-npc-name');
    var objectBio = document.getElementById('object-npc-bio');
    var objectVoice = document.getElementById('object-npc-voice');
    var objectPrivate = document.getElementById('object-npc-private');
    var objectCreate = document.getElementById('object-npc-create');
    var objectStatus = document.getElementById('object-npc-status');
    var objectState = {items: [], reason: ''};
    // Most items the list shows, as the plugin sends at most this many.
    var MAX_OBJECT_ITEMS = 24;

    // Fills the item list for a new opening; the first entry (the aimed item, else the nearest) is chosen.
    function fillObjectItems() {
        objectItem.textContent = '';
        objectState.items.forEach(function (name, index) {
            var option = document.createElement('option');
            option.value = String(index);
            option.textContent = name;
            objectItem.appendChild(option);
        });
    }

    // Shows the Make this an NPC section, or the menu's buttons again.
    function showObjectNpc(open) {
        objectPanel.hidden = !open;
        menuGroup.hidden = open;
        if (open) {
            var any = objectState.items.length > 0;
            objectItemField.hidden = !any;
            objectMissing.hidden = any;
            objectMissing.textContent = any ? '' : objectState.reason;
            objectCreate.disabled = !any;
            (any ? objectName : document.getElementById('object-npc-back')).focus();
        } else {
            document.getElementById('object-npc-button').focus();
        }
    }
    // The passive displays besides the Recent Context, each with its On/Off word and spoken help.
    var displayButtons = {
        infoHud: {
            button: document.getElementById('info-hud-button'),
            state: document.getElementById('info-hud-state'),
            help: document.getElementById('info-hud-help'),
            name: 'Info HUD'
        }
    };

    // Opening given by the plugin when the menu last opened; '' before the first opening.
    var opening = '';

    // NPC wheel. The slots sit clockwise from the top. All except Activate, Talk and Interact need an
    // NPC the server manages. Each slot names its help, with the NPC's name put in for {name}.
    var wheel = document.getElementById('npc-wheel');
    var wheelRing = document.getElementById('npc-wheel-ring');
    var wheelSector = document.getElementById('npc-wheel-sector');
    var wheelSectorEdge = document.getElementById('npc-wheel-sector-edge');
    var allSlots = Array.prototype.slice.call(wheel.querySelectorAll('.npc-slot'));
    var wheelSlots = [], slotAngle, inOther = false;
    var primarySlot = 'talk';
    var wheelRefresh = document.getElementById('npc-wheel-refresh');
    var WHEEL_HELP = {
        npcDeactivate: 'Turn CHIM off for {name}.',
        npcActivate: 'Turn CHIM on for {name}.',
        talk: '',
        interact: 'Give, show or do something with {name}.',
        roleplay: "Edit {name}'s personality, background and way of speaking.",
        npcDiary: 'Have {name} write a diary entry now.',
        other: 'More actions for {name}.',
        npcUpdate: "Update {name}'s profile from recent events now.",
        npcFollow: 'Tell {name} to follow you.',
        npcWait: 'Tell {name} to wait here.',
        back: 'Return to the main wheel.',
        npcBackgroundLife: 'Open Background Life for {name}.'
    };
    var wheelNpc = null;
    var wheelIndex = 0;

    // Point on the ring at radius r (in the art's 400-unit box) for slot i, clockwise from the top.
    function ringPoint(r, i) {
        var angle = i * slotAngle - Math.PI / 2;
        return [r * Math.cos(angle), r * Math.sin(angle)];
    }

    // Switch rings without reopening the menu or changing the captured NPC and settings.
    function layoutWheel(other, selected) {
        inOther = other;
        document.getElementById('wheel-escape').textContent = other ? 'Back' : 'Close';
        wheelSlots = allSlots.filter(function (slot) {
            var primary = slot.dataset.slot === 'talk' || slot.dataset.slot === 'npcActivate';
            slot.hidden = slot.hasAttribute('data-other') !== other || (primary && slot.dataset.slot !== primarySlot)
                || (slot.dataset.slot === 'npcDeactivate' && (!wheelNpc.active || !wheelNpc.settingsId));
            return !slot.hidden;
        });
        slotAngle = 2 * Math.PI / wheelSlots.length;
        var ticks = '';
        for (var i = 0; i < wheelSlots.length; i++) {
            var inner = ringPoint(117, i - 0.5);
            var outer = ringPoint(183, i - 0.5);
            ticks += '<line x1="' + inner[0] + '" y1="' + inner[1] + '" x2="' + outer[0] + '" y2="' + outer[1] + '"/>';
            var centre = ringPoint(150, i);
            wheelSlots[i].style.left = (50 + centre[0] / 4) + '%';
            wheelSlots[i].style.top = (50 + centre[1] / 4) + '%';
        }
        document.getElementById('npc-wheel-ticks').innerHTML = ticks;
        selectSlot(wheelSlots.indexOf(wheel.querySelector('[data-slot="' + selected + '"]')));
    }

    // True when the slot cannot act for this NPC; it still shows why when selected.
    function slotDisabled(slot) {
        if (slot.dataset.slot === 'npcActivate') { return primarySlot !== 'npcActivate'; }
        if (slot.dataset.slot === 'back') { return false; }
        if (slot.dataset.slot === 'npcDiary' || slot.dataset.slot === 'other' || slot.hasAttribute('data-other')) { return !wheelNpc || !wheelNpc.settingsId; }
        var editor = slot.getAttribute('data-slot') !== 'talk' && slot.getAttribute('data-slot') !== 'interact';
        return editor && !(wheelNpc && wheelNpc.managed);
    }

    // Lights slot i: its sector, its focus and the caption that says what it does.
    function selectSlot(i) {
        wheelIndex = (i + wheelSlots.length) % wheelSlots.length;
        var slot = wheelSlots[wheelIndex];
        wheelSlots.forEach(function (item, j) { item.classList.toggle('is-selected', j === wheelIndex); });
        var start = ringPoint(183, wheelIndex - 0.47);
        var end = ringPoint(183, wheelIndex + 0.47);
        var endIn = ringPoint(117, wheelIndex + 0.47);
        var startIn = ringPoint(117, wheelIndex - 0.47);
        var sector = 'M' + start + ' A183 183 0 0 1 ' + end + ' L' + endIn + ' A117 117 0 0 0 ' + startIn + 'Z';
        [wheelSector, wheelSectorEdge].forEach(function (path) {
            path.setAttribute('d', sector);
            path.classList.toggle('is-disabled', slotDisabled(slot));
        });
        document.getElementById('npc-wheel-title').textContent = slot.textContent.trim();
        var name = wheelNpc ? wheelNpc.name : '';
        var help = WHEEL_HELP[slot.getAttribute('data-slot')].replace('{name}', name);
        if (slotDisabled(slot)) {
            if (wheelNpc && wheelNpc.dead) {
                help = 'Not available for dead characters.';
            } else if (wheelNpc && wheelNpc.managed) {
                help = 'Not ready yet. Reopen the wheel.';
            } else {
                help = 'Activate ' + name + ' first.';
            }
        }
        document.getElementById('npc-wheel-help').textContent = help;
        // A slot with no caption (Talk) shows its title alone, without the empty caption line.
        document.querySelector('.npc-wheel-caption').classList.toggle('is-title-only', !help);
        if (document.activeElement !== slot) { slot.focus(); }
    }

    // Asks the plugin for the selected slot's window, once per opening.
    function chooseSlot(slot) {
        if (handedOver || slot.hidden || slotDisabled(slot)) { return; }
        var name = slot.getAttribute('data-slot');
        if (name === 'other') { layoutWheel(true, 'back'); return; }
        if (name === 'back') { layoutWheel(false, 'other'); return; }
        if (name === 'npcActivate' || name === 'npcDeactivate') { handOver(name); return; }
        if (name === 'talk') { handOver('chat'); return; }
        if (name === 'interact' || name === 'npcBackgroundLife') { handOver(name); return; }
        handedOver = true;
        if (typeof window.chimMasterMenuCommand === 'function' && opening !== '') {
            var command = name === 'npcDiary' || inOther
                ? {action: inOther ? name : 'diaryWrite', id: wheelNpc.settingsId, opening: opening}
                : {action: 'npcTab', tab: name, opening: opening};
            window.chimMasterMenuCommand(JSON.stringify(command));
        }
    }

    var switches = document.getElementById('npc-switches');
    var buttons = Array.prototype.slice.call(switches.querySelectorAll('button'));
    var notice = switches.querySelector('small');
    var saved = null;
    var pending = null;
    var timer;

    // Keep the confirmed snapshot intact until the server returns the next one.
    function paintSwitches(message) {
        notice.textContent = message;
        buttons.forEach(function (button) {
            var key = button.dataset.key;
            var field = saved && saved[key];
            var saving = pending === key;
            var on = field && (saving ? !field.on : field.on);
            button.disabled = !field || !!field.reason;
            button.setAttribute('aria-disabled', button.disabled || (pending && !saving) ? 'true' : 'false');
            button.setAttribute('aria-checked', on ? 'true' : 'false');
            // An inherited value is the NPC's profile or default until a switch press sets its own.
            var label = '\u2014';
            if (field) {
                label = (field.inherited && !saving && !field.reason ? 'Inherited: ' : '') + (on ? 'On' : 'Off');
                if (saving) { label += '...'; } else if (field.reason) { label += ' \u00b7 ' + field.reason; }
            }
            button.querySelector('span').textContent = label;
        });
    }

    // A timeout has an unknown outcome. Don't repeat the write with a stale revision.
    function failSwitches() {
        clearTimeout(timer);
        pending = null;
        paintSwitches(saved ? 'Save unconfirmed. Reopen to check.' : 'Settings unavailable. Reopen to retry.');
        buttons.forEach(function (button) {
            button.disabled = true;
            button.setAttribute('aria-disabled', 'true');
        });
    }

    function requestSwitches(key) {
        if (pending !== null || handedOver || !wheelNpc) { return; }
        pending = key;
        var request = {action: 'wheelSettings', opening: opening, id: wheelNpc.settingsId, key: key};
        if (key) {
            request.on = !saved[key].on;
            request.expected = saved[key].expected;
        }
        paintSwitches(key ? '' : 'Loading settings...');
        timer = setTimeout(failSwitches, 15000);
        try { window.chimMasterMenuCommand(JSON.stringify(request)); }
        catch (error) { failSwitches(); }
    }

    window.chimWheelSettings = function (json) {
        var reply;
        try { reply = JSON.parse(json); } catch (error) { return; }
        if (!reply || !wheelNpc || reply.opening !== opening || pending === null || reply.key !== pending) { return; }
        clearTimeout(timer);
        var data = reply.settings && reply.settings.wheel;
        if (reply.settings && data === null) {
            switches.hidden = true;
            wheel.classList.remove('has-switches');
            pending = null;
            return;
        }
        if (!data || !buttons.every(function (button) {
            var key = button.dataset.key;
            var field = data[key];
            return field && typeof field.on === 'boolean' && typeof field.inherited === 'boolean' && typeof field.reason === 'string' &&
                (key === 'dynamic_profile' ? [null, 0, 1].indexOf(field.expected) !== -1
                    : key === 'individual_memory_enabled' ? typeof field.expected === 'boolean' : /^[a-f0-9]{64}$/.test(field.expected));
        }) || (pending && data[pending].on === saved[pending].on)) {
            failSwitches();
            return;
        }
        saved = data;
        pending = null;
        paintSwitches('');
    };

    buttons.forEach(function (button) {
        button.addEventListener('click', function () { requestSwitches(button.dataset.key); });
    });

    // Shows the wheel for the plugin's NPC, or the full menu when there is none.
    function showWheel(npc) {
        clearTimeout(timer);
        pending = saved = null;
        wheelNpc = npc;
        switches.hidden = !npc || !npc.settingsId;
        wheel.classList.toggle('has-switches', !switches.hidden);
        if (!switches.hidden) { requestSwitches(''); }
        wheel.hidden = !npc;
        modal.hidden = !!npc;
        if (!npc) { return; }
        document.getElementById('npc-wheel-name').textContent = npc.name || 'Someone';
        document.getElementById('npc-wheel-detail').textContent = [npc.race, npc.location].filter(Boolean).join(' \u00b7 ');
        var chips = document.getElementById('npc-wheel-chips');
        chips.textContent = '';
        [[npc.dead, 'Dead', ''], [npc.active, 'CHIM On', 'is-good'], [npc.managed && !npc.active, 'CHIM Off', ''],
            [!npc.managed, 'Not in CHIM', ''], [npc.follower, 'Follower', 'is-gold']].forEach(function (chip) {
            if (!chip[0]) { return; }
            var item = document.createElement('span');
            item.className = chip[2];
            item.textContent = chip[1];
            chips.appendChild(item);
        });
        primarySlot = npc.active || npc.dead ? 'talk' : 'npcActivate';
        wheelRefresh.hidden = !npc.canRefresh;
        var portrait = document.getElementById('npc-wheel-portrait');
        portrait.removeAttribute('src');
        // A stored portrait that cannot load leaves the silhouette, never a broken picture.
        portrait.onerror = function () { portrait.onerror = null; portrait.removeAttribute('src'); };
        // Only old renderer-sized gallery headshots need a matte. Leave window screenshots and live textures alone.
        portrait.classList.remove('saved-headshot');
        portrait.onload = function () {
            this.classList.toggle('saved-headshot', this.src.indexOf('/gallery/file/') !== -1 &&
                (this.naturalWidth === 768 || this.naturalWidth === 576) && this.naturalHeight === 768);
        };
        if (typeof window.chimPortrait === 'function') { window.chimPortrait(portrait, npc.portrait, npc.portraitUrl); }
        allSlots.forEach(function (slot) { slot.setAttribute('aria-disabled', slotDisabled(slot) ? 'true' : 'false'); });
        layoutWheel(false, primarySlot);
    }

    // Checks the NPC the plugin sent; anything malformed is treated as no NPC.
    function readWheelNpc(npc) {
        if (!npc || typeof npc !== 'object' || typeof npc.name !== 'string') { return null; }
        var text = function (value, length) { return typeof value === 'string' ? value.slice(0, length) : ''; };
        return {name: text(npc.name, 128), race: text(npc.race, 64), location: text(npc.location, 96),
            managed: npc.managed === true, active: npc.active === true, follower: npc.follower === true,
            settingsId: npc.managed && !npc.dead && typeof npc.settingsId === 'string' && /^[1-9][0-9]{0,18}$/.test(npc.settingsId) ? npc.settingsId : '',
            dead: npc.dead === true, portrait: text(npc.portrait, 256),
            portraitUrl: /^http:\/\/[^\s"'<>]+$/.test(npc.portraitUrl) ? text(npc.portraitUrl, 512) : '', canRefresh: npc.canRefresh === true};
    }

    allSlots.forEach(function (slot) {
        slot.addEventListener('focus', function () {
            if (wheelSlots[wheelIndex] !== slot) { selectSlot(wheelSlots.indexOf(slot)); }
        });
        slot.addEventListener('click', function () { chooseSlot(slot); });
    });

    // Pointing anywhere around the ring picks the slot in that direction, as a game wheel does.
    wheel.addEventListener('mousemove', function (event) {
        // Only real pointer movement should change the selection after switching rings.
        var hovered = event.target.closest && event.target.closest('.npc-slot');
        if (hovered) {
            if (hovered !== wheelSlots[wheelIndex]) { selectSlot(wheelSlots.indexOf(hovered)); }
            return;
        }
        var box = wheelRing.getBoundingClientRect();
        var x = event.clientX - (box.left + box.width / 2);
        var y = event.clientY - (box.top + box.height / 2);
        if (event.target.closest && event.target.closest('button, #npc-switches') || x * x + y * y < Math.pow(box.width * 0.27, 2)) { return; }
        var slot = Math.round((Math.atan2(y, x) + Math.PI / 2) / slotAngle);
        if ((slot + wheelSlots.length) % wheelSlots.length !== wheelIndex) { selectSlot(slot); }
    });
    // A click on the ring's open ground acts on the slot pointed at, so the mouse never has to land on a label.
    wheel.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('button, #npc-switches')) { return; }
        var box = wheelRing.getBoundingClientRect();
        var x = event.clientX - (box.left + box.width / 2);
        var y = event.clientY - (box.top + box.height / 2);
        if (x * x + y * y >= Math.pow(box.width * 0.27, 2)) { chooseSlot(wheelSlots[wheelIndex]); }
    });
    wheelRefresh.addEventListener('click', function () {
        if (handedOver) { return; }
        handedOver = true;
        sendCommand('npcPortrait');
    });
    // Keep the same opening when switching to the full menu.
    document.getElementById('npc-wheel-menu').addEventListener('click', function () {
        showWheel(null);
        chatButton.focus();
    });
    wheel.addEventListener('keydown', function (event) {
        var step = {ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1}[event.key];
        if (step && event.target.classList.contains('npc-slot')) {
            event.preventDefault();
            event.stopPropagation();
            selectSlot(wheelIndex + step);
        }
    });
    var creator = document.getElementById('creator-panel');
    var creatorButton = document.getElementById('creator-button');
    if (!window.ChimCharacterCreator) creatorButton.disabled = true;

    function closeCreator() {
        if (creator.hidden) return;
        window.ChimCharacterCreator.close();
        creator.hidden = true;
        modal.classList.remove('creating-character');
        menuGroup.hidden = false;
        creatorButton.focus();
    }

    function leaveCreator() {
        if (!window.ChimCharacterCreator.mayLeave()) return;
        sendCommand('creatorBack');
        closeCreator();
    }

    creatorButton.addEventListener('click', function () {
        if (handedOver || !opening || !window.ChimCharacterCreator) return;
        menuGroup.hidden = true;
        creator.hidden = false;
        modal.classList.add('creating-character');
        window.ChimCharacterCreator.open(opening);
        showHelpFor(null);
    });
    document.getElementById('creator-back').addEventListener('click', leaveCreator);
    // True once this opening asked for the chat or the Utilities window. Further clicks on the panel
    // buttons are then dropped, so a double click never asks twice. Closing always stays possible.
    var handedOver = false;
    // The control with keyboard focus, whose help shows when the mouse is not on another control.
    var focusedControl = null;

    // Sends one action of this opening to the plugin. Outside the game (a browser preview) the
    // plugin's function is missing and the action is only logged.
    function sendCommand(action, value) {
        if (typeof window.chimMasterMenuCommand !== 'function') {
            console.log('chimMasterMenuCommand', action);
            return;
        }
        if (opening === '') {
            return;
        }
        try {
            window.chimMasterMenuCommand(JSON.stringify({action: action, opening: opening, value: value}));
        } catch (error) {
            console.log('chimMasterMenuCommand failed');
        }
    }

    // Asks for the chat or the Utilities window, once per opening.
    function handOver(action) {
        if (handedOver) {
            return;
        }
        handedOver = true;
        sendCommand(action);
    }

    // True when newOpening is a later opening than current ('' before the first). Compared as text, by
    // length and then digit by digit, so numbers too large for JavaScript keep their precision.
    function isNewerOpening(newOpening, current) {
        if (newOpening.length !== current.length) {
            return newOpening.length > current.length;
        }
        return newOpening > current;
    }

    // Shows whether the passive Recent Context viewer is on, as the plugin reported it.
    function showContextVisible(visible) {
        contextButton.setAttribute('aria-pressed', visible ? 'true' : 'false');
        contextState.textContent = visible ? 'On' : 'Off';
        contextHelp.textContent = (visible ? 'Hide' : 'Show') + ' Recent Context';
    }

    // Shows whether a passive display is on, as the plugin reported it. Pressing the button still
    // closes the menu and switches the display, so the word tells the player what the press will undo.
    function showDisplayVisible(display, visible) {
        display.button.setAttribute('aria-pressed', visible ? 'true' : 'false');
        display.state.textContent = visible ? 'On' : 'Off';
        display.help.textContent = (visible ? 'Hide' : 'Show') + ' ' + display.name;
    }

    // Finds the element that owns the help of an element: itself, or the nearest element around it.
    function helpOwner(element) {
        while (element && element !== document) {
            var helpId = element.getAttribute ? element.getAttribute('data-help-id') : null;
            if (helpId && document.getElementById(helpId)) {
                return element;
            }
            element = element.parentNode;
        }
        return null;
    }

    // Keep the footer on the focused control when the pointer leaves a button.
    function showHelpFor(element) {
        var owner = helpOwner(element) || helpOwner(focusedControl);
        var text = owner ? document.getElementById(owner.getAttribute('data-help-id')).textContent : '';
        footerHelp.textContent = text;
        footerHelp.classList.toggle('is-help-active', !!text);
        footerHelp.classList.toggle('is-help-idle', !text);
    }

    var startup = document.getElementById('startup');
    var apiAddress = document.getElementById('startup-api');
    var socketAddress = document.getElementById('startup-url');
    var check = document.getElementById('startup-check');
    var startupNotice = '';
    document.getElementById('startup-close').onclick = function () { sendCommand('close'); };
    check.onclick = function () { sendCommand('check'); };
    document.getElementById('startup-save-api').onclick = function () { sendCommand('saveApi', apiAddress.value); };
    document.getElementById('startup-save-url').onclick = function () { sendCommand('saveSocket', socketAddress.value); };

    // Refreshing health must never overwrite an address the player is editing.
    function showConnection(data) {
        var fresh = isNewerOpening(data.opening, opening);
        if (!fresh && (data.opening !== opening || startup.hidden)) { return; }
        var states = {
            checking: ['Checking...', 'Contacting the current server.'],
            offline: ['Offline', 'Start the CHIM server and check the Server Address.'],
            compatible: ['Connected', data.socket ? 'Ready to load a save.' : 'Live updates are offline. Check the Live Updates Address.'],
            mismatch: ['Incompatible', 'Update the CHIM mod and server to match.'],
            malformed: ['Unexpected Reply', 'Check that the Server Address points to the CHIM server.'],
            legacy: ['Older Server', 'Update CHIM in DwemerDistro.']
        };
        var state = states[data.health] || states.offline;
        modal.hidden = true;
        startup.hidden = false;
        // The mod version only matters when the player has to compare it with the server version.
        var showBuild = data.health === 'mismatch' || data.health === 'legacy';
        document.getElementById('startup-build').textContent = showBuild && data.build ? data.build : '';
        document.getElementById('startup-health').textContent = state[0];
        document.getElementById('startup-health').dataset.state = data.health;
        document.getElementById('startup-socket').dataset.state = data.socket ? 'connected' : 'offline';
        document.getElementById('startup-socket').textContent = data.socket ? 'Connected' : 'Offline';
        document.getElementById('startup-version').textContent = data.version || '—';
        document.getElementById('startup-guide').textContent = state[1];
        check.disabled = data.health === 'checking';
        window.chimAnnounce('connection', data.opening + ':' + data.health + ':' + data.socket,
            'Server: ' + state[0] + '. ' + state[1], data.health !== 'compatible' && !check.disabled);
        if (fresh) {
            opening = data.opening;
            apiAddress.value = data.apiUrl;
            socketAddress.value = data.socketUrl;
            document.getElementById('startup-close').focus();
        }
        if (fresh) { startupNotice = ''; }
        if (data.notice) { startupNotice = data.notice; }
        // The load-a-save hint only helps once the server is ready; a native notice always shows.
        document.getElementById('startup-notice').textContent = startupNotice
            || (data.health === 'compatible' ? 'Load a save to manage characters.' : '');
    }

    // The menu and the overlays use the same corner order as chim.ini.
    var corners = document.querySelectorAll('#hud-layout select');
    corners.forEach(function (select) {
        ['Top Left', 'Top Right', 'Bottom Left', 'Bottom Right'].forEach(function (label, index) {
            var option = document.createElement('option');
            option.value = String(index);
            option.textContent = label;
            select.appendChild(option);
        });
        select.addEventListener('change', function () { sendCommand(select.id, select.value); });
    });
    // HUD Layout opens and folds in place; it starts folded and keeps the player's choice while the page lives.
    var hudToggle = document.getElementById('hud-layout-toggle');
    hudToggle.addEventListener('click', function () {
        var open = hudToggle.getAttribute('aria-expanded') !== 'true';
        hudToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        document.getElementById('hud-layout-body').hidden = !open;
    });

    // Takes the state the plugin sends. A newer opening starts the menu afresh: the panel buttons work
    // again and the first button has the keyboard.
    window.chimMasterMenuSetState = function (json) {
        var data;
        try {
            data = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (data && data.startup === true && typeof data.opening === 'string' && NUMBER_PATTERN.test(data.opening)) {
            showConnection(data);
            return;
        }
        if (!data || typeof data !== 'object' || typeof data.opening !== 'string' || !NUMBER_PATTERN.test(data.opening)
            || typeof data.contextVisible !== 'boolean' || typeof data.infoHudVisible !== 'boolean' || typeof data.server !== 'boolean'
            || typeof data.version !== 'string' || !data.objectNpc || !Array.isArray(data.objectNpc.items)
            || data.objectNpc.items.length > MAX_OBJECT_ITEMS
            || !data.objectNpc.items.every(function (name) { return typeof name === 'string'; })
            || typeof data.objectNpc.reason !== 'string' || typeof data.objectNpc.open !== 'boolean') {
            return;
        }
        var npc = readWheelNpc(data.npc);
        var phantasm = data.phantasm && typeof data.phantasm === 'object' ? data.phantasm : {};
        window.chimCreatorPhantasm = {stills: phantasm.stills === true, figures: phantasm.figures === true};
        if (isNewerOpening(data.opening, opening)) {
            // The list belongs to one opening: a later state of the same opening keeps the player's choice.
            objectState = {items: data.objectNpc.items.map(function (name) { return name.slice(0, 128); }),
                reason: data.objectNpc.reason.slice(0, 200)};
            fillObjectItems();
            closeCreator();
            opening = data.opening;
            startup.hidden = true;
            modal.hidden = false;
            handedOver = false;
            objectName.value = '';
            objectBio.value = '';
            objectVoice.value = '';
            objectPrivate.checked = false;
            objectStatus.hidden = true;
            chatButton.focus();
            showObjectNpc(data.objectNpc.open);
            showWheel(data.objectNpc.open ? null : npc);
        } else if (data.opening !== opening) {
            return;
        }
        document.getElementById('hud-layout').hidden = !Number.isInteger(data.contextCorner) || !Number.isInteger(data.infoHudCorner);
        corners.forEach(function (select) { select.value = String(data[select.id]); });
        document.getElementById('hud-layout-error').hidden = !data.cornerSaveFailed;
        showContextVisible(data.contextVisible);
        showDisplayVisible(displayButtons.infoHud, data.infoHudVisible);
        serverLine.textContent = data.server ? 'Connected' : 'Not connected';
        serverLine.classList.toggle('is-offline', !data.server);
        // Shown as text only; an empty or over-long value leaves the line blank. The build hash in brackets is dropped,
        // and so is a fourth version part, so the footer reads "4.0.0".
        var version = data.version.replace(/\s*\([^)]*\)\s*$/, '').replace(/^(\d+\.\d+\.\d+)\.\d+$/, '$1');
        versionLine.textContent = version !== '' && data.version.length <= MAX_VERSION_LENGTH ? version : '';
        showHelpFor(focusedControl);
    };

    document.getElementById('object-npc-button').addEventListener('click', function () { showObjectNpc(true); });
    document.getElementById('object-npc-back').addEventListener('click', function () { showObjectNpc(false); });
    objectName.addEventListener('input', function () { objectStatus.hidden = true; });
    objectCreate.addEventListener('click', function () {
        var index = Number(objectItem.value);
        if (handedOver || objectState.items.length === 0 || !(index >= 0 && index < objectState.items.length)) {
            return;
        }
        if (objectName.value.trim() === '') {
            objectStatus.textContent = 'Type a name first.';
            objectStatus.hidden = false;
            objectName.focus();
            return;
        }
        objectStatus.hidden = true;
        if (typeof window.chimMasterMenuCommand !== 'function' || opening === '') {
            return;
        }
        window.chimMasterMenuCommand(JSON.stringify({action: 'objectNpcCreate', opening: opening, item: index,
            name: objectName.value.trim(), bio: objectBio.value.trim(), voice: objectVoice.value, private: objectPrivate.checked}));
    });

    chatButton.addEventListener('click', function () {
        handOver('chat');
    });

    utilitiesButton.addEventListener('click', function () {
        handOver('utilities');
    });
    // Custom Location opens the Utilities window on its Custom location card alone.
    document.getElementById('custom-location-button').addEventListener('click', function () { handOver('customLocation'); });


    // Server Home is a server page, handed over once per opening like the panels above.
    document.getElementById('browser-home-button').addEventListener('click', function () { handOver('browserHome'); });
    // Plugins opens the in-game Plugins window.
    document.getElementById('plugins-button').addEventListener('click', function () { handOver('plugins'); });
    // Diaries and Background Life are CHIM's own pages, each handed over once per opening like the panels above.
    document.getElementById('diaries-button').addEventListener('click', function () { handOver('diaries'); });
    document.getElementById('background-life-button').addEventListener('click', function () { handOver('backgroundLife'); });
    // The Info HUD is a passive overlay: like the Context Window switch it waits for the plugin's answer and
    // the menu stays open.
    document.getElementById('info-hud-button').addEventListener('click', function () {
        if (!handedOver) {
            sendCommand('infoHud');
        }
    });
    // Settings is a child window, handed over once per opening like the panels above.
    // Interact hands over once per opening; the plugin reads the crosshair reference and opens the chooser.
    document.getElementById('interact-button').addEventListener('click', function () { handOver('interact'); });
    document.getElementById('player-button').addEventListener('click', function () { handOver('player'); });
    document.getElementById('settings-button').addEventListener('click', function () { handOver('settings'); });

    // The switch waits for the plugin's answer before it shows the new state.
    contextButton.addEventListener('click', function () {
        if (!handedOver) {
            sendCommand('context');
        }
    });

    closeButton.addEventListener('click', function () {
        if (!creator.hidden && !window.ChimCharacterCreator.mayLeave()) return;
        sendCommand('close');
    });

    // Footer help follows the mouse over the panel and the control with keyboard focus.
    modal.addEventListener('mouseover', function (event) {
        showHelpFor(event.target);
    });

    // Leaving the panel restores help for the keyboard's focused control.
    modal.addEventListener('mouseleave', function () {
        showHelpFor(null);
    });

    // Keyboard navigation exposes the same help as the mouse.
    modal.addEventListener('focusin', function (event) {
        focusedControl = event.target;
        showHelpFor(event.target);
    });

    // A control that lost focus no longer supplies the footer fallback.
    modal.addEventListener('focusout', function () {
        focusedControl = null;
        showHelpFor(null);
    });

    // Esc goes back from creation or closes the launcher. The key code is checked as well because the in-game
    // browser does not always report the key name for Esc, as in the chat.
    document.addEventListener('keydown', function (event) {
        // Do not intercept editing keys in the connection fields or the NPC form.
        if (event.target.tagName === 'BUTTON' && !event.defaultPrevented &&
            ['Home', 'End', 'ArrowUp', 'ArrowDown'].indexOf(event.key) !== -1) {
            var panel = startup.hidden ? modal : startup;
            var choices = Array.prototype.filter.call(panel.querySelectorAll('button, input, select, textarea'), function (item) {
                return !item.disabled && item.tabIndex >= 0 && item.getClientRects().length;
            });
            var index = choices.indexOf(event.target);
            if (index < 0) { return; }
            var next = event.key === 'Home' ? 0 : event.key === 'End' ? choices.length - 1 :
                index + (event.key === 'ArrowDown' ? 1 : -1);
            event.preventDefault();
            choices[Math.max(0, Math.min(next, choices.length - 1))].focus();
            return;
        }
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            if (!wheel.hidden && inOther) { layoutWheel(false, 'other'); return; }
            if (!creator.hidden) { leaveCreator(); return; }
            sendCommand('close');
        }
    });
}());
