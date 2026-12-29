// CHIM chat dropdowns, line delivery, Soulgaze and remembered drawer and window settings.
'use strict';

window.ChimChat = window.ChimChat || {};
window.ChimChat.createControls = function (session, {
    chat, parse, sendCommand, showStatus, updatePlaceholder
}) {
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
    var modeSelector = tileSelector('mode', 'chatmode');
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
    var narratorToggleName = document.getElementById('narrator-toggle-name');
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

    // Enables one Soulgaze action tile, or disables it with the reason as its tooltip.
    function showSoulgazeAction(tile, offered, text, reason) {
        tile.disabled = !offered;
        tile.title = offered ? text : (reason || SOULGAZE_UNAVAILABLE);
    }

    // Shows which Soulgaze actions this opening offers, as the plugin read them when the window opened.
    // Anything malformed counts as not offered, and an opening that already sent an action offers none again.
    function showSoulgaze(data) {
        var fresh = !!data && soulgazeSentOpening !== session.opening;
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
        if (SOULGAZE_KINDS.indexOf(kind) < 0 || tile.disabled || soulgazeButton.disabled || soulgazeSentOpening === session.opening) {
            return;
        }
        var result = sendCommand({action: 'soulgaze', kind: kind, token: session.draftToken, opening: session.opening});
        if (result === 'sent') {
            soulgazeSentOpening = session.opening;
            soulgazeButton.disabled = true;
            return;
        }
        showStatus(result === 'missing' ? 'The chat is not connected to the game.' : 'Soulgaze did not reach CHIM. Press Soulgaze to try again.');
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
        var willOpen = selector.list.classList.contains('hidden');
        closeAllTileMenus(willOpen ? selector : null);
        // A dropdown takes the place of the Custom mood's text box, which keeps the mood in use.
        moodCustomForm.classList.add('hidden');
        if (!willOpen) {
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
            sendCommand({action: 'lineDelivery', mood: CUSTOM_MOOD, customMood: text, opening: session.opening});
        }
    }

    // Use the confirmed speech setting when the composer describes the next line.
    function speechPrefix() {
        return SPEECH_PLACEHOLDERS[speechMode];
    }

    // Close any custom editor from the last opening before applying the game settings.
    function startDelivery(data) {
        moodCustomForm.classList.add('hidden');
        showLineDelivery(data.speechMode, data.playerMood, data.playerMoodCustom);
    }

    // Discard the previous location until the plugin reports this one's snapshot.
    function startSoulgaze(data) {
        visualContextState = 'unknown';
        visualContextLocation = '';
        showSoulgaze(data.soulgaze);
    }

    // Do not accept a capture while the chat is closed.
    function closeSoulgaze() {
        closeTileMenu(soulgazeSelector, false);
        soulgazeButton.disabled = true;
    }

    // Escape closes one open menu before it can dismiss the chat.
    function closeActiveMenu() {
        // An open dropdown closes first, and its trigger keeps the keyboard.
        var openSelector = TILE_SELECTORS.filter(function (selector) {
            return !selector.list.classList.contains('hidden');
        })[0];
        if (openSelector) {
            closeTileMenu(openSelector, true);
            return true;
        }
        if (!moodCustomForm.classList.contains('hidden')) {
            setMoodCustomOpen(false, true);
            return true;
        }
        return false;
    }

    // Keep the menu containing the click, including its custom editor.
    function closeOutsideMenus(event) {
        TILE_SELECTORS.forEach(function (selector) {
            if (!selector.list.classList.contains('hidden') && !selector.list.parentNode.contains(event.target)) {
                closeTileMenu(selector, false);
            }
        });
        if (!moodCustomForm.classList.contains('hidden') && !moodSelector.list.parentNode.contains(event.target)) {
            setMoodCustomOpen(false, false);
        }
    }

    // Soulgaze tiles are actions, so they do not select a persistent value.
    function bindSoulgaze() {
        bindTileSelector(soulgazeSelector, sendSoulgaze);
    }

    // Bind the delivery and model menus once the mode and delete menus are ready.
    function bindDelivery() {
        bindTileSelector(speechSelector, function (speech) {
            if (speechMode !== '' && speech !== speechMode) {
                deliveryAsked = true;
                sendCommand({action: 'lineDelivery', speech: speech, opening: session.opening});
            }
        });
        bindTileSelector(modelSelector, function (mode) {
            if (modelMode !== '' && mode !== modelMode) {
                modelAsked = true;
                sendCommand({action: 'llmMode', mode: mode, opening: session.opening});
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
                sendCommand({action: 'lineDelivery', mood: mood, opening: session.opening});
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
    }

    // The plugin's speech mode and mood, after a press or after a line used a whisper, close talk or shout.
    window.chimChatSetLineDelivery = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || data.opening !== session.opening) {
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

    // The plugin's LLM mode, when the window opens and after a choice; problem says why a choice did not apply.
    window.chimChatSetModel = function (json) {
        var data = parse(json);
        if (!data || data.page !== session.pageId || data.opening !== session.opening) {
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
        if (!data || data.page !== session.pageId || data.opening !== session.opening) {
            return;
        }
        visualContextState = data.state === 'stored' || data.state === 'missing' ? data.state : 'unknown';
        visualContextLocation = typeof data.location === 'string' ? data.location.trim() : '';
        renderSoulgazeStatus();
    };

    // Restore saved drawers and install shortcuts after the other keyboard handlers.
    function bindDrawers() {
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
    }

    return {
        modeSelector, deleteSelector, bindTileSelector, showTileChoice, closeTileMenu, setDrawerOpen,
        refreshFoldSummaries, speechPrefix, startDelivery, startSoulgaze, closeSoulgaze, closeActiveMenu,
        closeOutsideMenus, bindSoulgaze, bindDelivery, bindDrawers
    };
};
