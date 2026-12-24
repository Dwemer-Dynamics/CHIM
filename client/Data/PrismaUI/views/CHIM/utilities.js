/*
 * CHIM Utilities window behaviour. The window is laid out like the original CHIM master menu:
 * the two exports and the Custom location card are shown at once, and the footer shows help for the control in
 * use; a compact tip beside the control repeats it.
 * The footer keeps one height: a longer help text scrolls inside it one line at a time, with
 * Page Up / Page Down from any control but the name field and the size picker, with the mouse wheel
 * over the footer, or with the arrow keys once Tab reaches the footer.
 *
 * Web -> native: window.chimUtilitiesCommand(json), registered by the plugin, with
 *   {"action": "initialize"}       the Initialize CHIM button
 *   {"action": "stop_initialize"}  the Initialize CHIM Stop button
 *   {"action": "export_voices"}  the Export game voices button
 *   {"action": "stop_voices"}    the game voices Stop button
 *   {"action": "export_locations"}  the Send locations button
 *   {"action": "stop_locations"}    the locations Stop button
 *   {"action": "build_map_tiles"}   the Build map tiles button
 *   {"action": "stop_map_tiles"}    the map tiles Stop button
 *   {"action": "create_place", "name", "radius", "shared", "tags", "description"}  Save location
 *   {"action": "update_place", "location_id", "name", "radius"?, "tags", "description"}  Save changes, with the place ID as text;
 *                                                            radius only when the player changed Size
 *   {"action": "remove_place", "location_id"}                Remove, pressed a second time to confirm
 *   {"action": "stop_ai_quests"}    Stop all AI quests, pressed a second time to confirm
 *   {"action": "close", "opening"}  Esc or the close button
 *   {"action": "menu", "opening"}   the title: the window closes and the CHIM menu opens
 * Native -> web:
 *   window.chimUtilitiesSetInitialize(json)
 *     {"running", "step", "steps", "message"}  progress of Initialize CHIM: the step running and its line
 *   window.chimUtilitiesSetVoiceExport(json)
 *     {"running", "total", "stored", "failed", "missing", "message"}  progress of the voice export
 *   window.chimUtilitiesSetLocationExport(json)
 *     {"running", "total", "sent", "stored", "refused", "message"}  progress of the location export
 *   window.chimUtilitiesSetMapTiles(json)
 *     {"running", "total", "done", "ready", "missing", "uploaded", "refused", "message"}  progress of Build map tiles
 *   window.chimUtilitiesSetNamedPlace(json)
 *     {"busy", "outdoors", "has_place", "place_id", "name", "kind", "tags", "description", "parent", "hold",
 *      "bgl_place", "count", "limit", "message"}
 *     the named place at the player's spot and the last answer
 *   window.chimUtilitiesSetQuestStop(json)
 *     {"busy", "message"}  a stop of every AI quest on its way, and the last answer
 * Everything the plugin sends is shown as plain text, never as markup.
 */
(function () {
    'use strict';

    // Checked by the plugin before it opens the window: a page of another version is never focused.
    window.chimUtilitiesVersion = 11;
    var opening = '';

    // Navigation belongs to one native opening; late updates cannot revive an older receipt.
    window.chimUtilitiesSetOpening = function (json) {
        var data;
        try {
            data = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (!data || typeof data.opening !== 'string' || !/^[1-9][0-9]{0,19}$/.test(data.opening)
            || data.opening.length < opening.length
            || (data.opening.length === opening.length && data.opening < opening)) {
            return;
        }
        if (data.opening !== opening) {
            // A new opening may follow a load: a removal asked for in the last one is not carried over.
            disarmRemove(false);
            disarmQuestStop(false);
        }
        opening = data.opening;
        // A wake-up may show the surface before the next tool has been selected.
        document.body.style.visibility = data.closed ? 'hidden' : 'visible';
        if (data.closed) { return; }
        // The menu's Custom Location shows only that card; Utilities shows every other tool.
        var placeOnly = data.place === true;
        document.body.classList.toggle('utilities-place', placeOnly);
        var title = document.getElementById('utilities-group-title');
        if (title) {
            title.textContent = placeOnly ? 'Custom Location' : 'Utilities';
        }
    };

    // The footer stays empty until a control with help is under the mouse or has focus.
    var DEFAULT_HELP = '';

    var modal = document.getElementById('utilities-modal');
    var closeButton = document.getElementById('tools-close');
    var helpFooter = document.getElementById('help-footer');
    var footerHelp = document.getElementById('hover-description');
    var initStartButton = document.getElementById('init-start');
    var initStopButton = document.getElementById('init-stop');
    var initBar = document.getElementById('init-bar');
    var initCounts = document.getElementById('init-counts');
    var initStatus = document.getElementById('init-status');
    var exportButton = document.getElementById('voices-export');
    var stopButton = document.getElementById('voices-stop');
    var bar = document.getElementById('voices-bar');
    var counts = document.getElementById('voices-counts');
    var status = document.getElementById('voices-status');
    var locationsExportButton = document.getElementById('locations-export');
    var locationsStopButton = document.getElementById('locations-stop');
    var locationsBar = document.getElementById('locations-bar');
    var locationsCounts = document.getElementById('locations-counts');
    var locationsStatus = document.getElementById('locations-status');
    var mapTilesBuildButton = document.getElementById('map-tiles-build');
    var mapTilesStopButton = document.getElementById('map-tiles-stop');
    var mapTilesBar = document.getElementById('map-tiles-bar');
    var mapTilesCounts = document.getElementById('map-tiles-counts');
    var mapTilesStatus = document.getElementById('map-tiles-status');
    var placeName = document.getElementById('place-name');
    var placeSize = document.getElementById('place-size');
    var placeShared = document.getElementById('place-shared');
    var placeCreateButton = document.getElementById('place-create');
    var placeRenameButton = document.getElementById('place-rename');
    var placeRemoveButton = document.getElementById('place-remove');
    var placeHere = document.getElementById('place-here');
    var placeDetail = document.getElementById('place-detail');
    var placeBgl = document.getElementById('place-bgl');
    var placeDescription = document.getElementById('place-description');
    var placeTypeBoxes = Array.prototype.slice.call(document.querySelectorAll('input[name="place-type"]'));
    // The place whose values were last put in the fields, so a new answer for the same place keeps what is being typed.
    var placeFilledFor = '';
    // True once the player picks a Size after the fields were filled, so Save Changes also sends it.
    var placeSizeChanged = false;
    var placeStatus = document.getElementById('place-status');
    var placeUsage = document.getElementById('place-usage');
    // The server ID of the named place the player stands in, as text; '' when there is none.
    var placeId = '';
    // How that place is shown and whether it is kept for all saves, for the confirmation.
    var placeShown = '';
    var placeIsShared = false;
    // Removal cannot be undone, so Remove asks first. The ID of the place a first press asked about;
    // '' when no removal waits for a second press.
    var removeArmedFor = '';
    // When the first press came, so the second click of a double click does not count as the answer.
    var removeArmedAt = 0;
    // The status line before Remove asked, shown again when the question is dropped.
    var statusBeforeRemove = '';
    // Enter is held down on Remove: its repeats must not answer the question the first press asked.
    var removeEnterHeld = false;
    // A mouse button is down; pressKeepsQuestion is true when it started in the question's own area.
    var pointerPressed = false;
    var pressKeepsQuestion = false;
    var pressKeepsQuestStop = false;
    // The question's own area: the Saved place here label, Rename and Remove, the place and the status line.
    var placeReadback = placeStatus.parentNode;
    var REMOVE_LABEL = 'Remove';
    var REMOVE_CONFIRM_LABEL = 'Confirm Remove';
    var REMOVE_CONFIRM_DELAY_MS = 400;
    var questStopButton = document.getElementById('quests-stop');
    var questStopStatus = document.getElementById('quests-status');
    var questStopCard = questStopButton.parentNode;
    var QUEST_STOP_LABEL = 'Stop All';
    var QUEST_STOP_CONFIRM_LABEL = 'Confirm Stop';
    var QUEST_STOP_IDLE = 'Press twice to stop every AI quest.';
    // Idle status lines: when each tool should be run.
    var INIT_IDLE = 'Runs by itself once. Run again after adding mods.';
    var LOCATIONS_IDLE = 'Run again after adding location mods.';
    var MAP_TILES_IDLE = 'Run once in each world.';
    var VOICES_IDLE = 'Run again after adding voice mods.';
    // Stopping cannot be undone in game, so the first press only asks, like Remove. True while the
    // question waits for its second press; when it was asked, so a double click is not an answer.
    var questStopArmed = false;
    var questStopArmedAt = 0;
    var statusBeforeQuestStop = '';

    // The compact help beside the control; help_tip.js is missing only in a broken install.
    var helpTip = typeof window.ChimHelpTip === 'function' ? new window.ChimHelpTip(modal) : null;
    // The control with keyboard focus. It stays recorded while focus is on the footer itself, so
    // the help being read there is not lost.
    var focusedControl = null;

    // Sends a command to the plugin; outside the game (a browser preview) it only logs it.
    function sendCommand(command) {
        if (command.action === 'menu' || command.action === 'close') {
            if (opening === '') {
                return;
            }
            command.opening = opening;
        }
        if (typeof window.chimUtilitiesCommand === 'function') {
            window.chimUtilitiesCommand(JSON.stringify(command));
        } else {
            console.log('chimUtilitiesCommand', command);
        }
    }

    // Reads a count from the plugin's progress, treating anything else as zero.
    function count(value) {
        return typeof value === 'number' && value >= 0 ? Math.floor(value) : 0;
    }

    // "1 voice without a sample" or "N voices without a sample".
    function voicesWithoutSample(missing) {
        return missing + (missing === 1 ? ' voice' : ' voices') + ' without a sample';
    }

    // The plugin's status line in the window's words: "stored" reads "saved" and "refused" reads "skipped".
    // With no message the tool's idle hint (when to run it) is shown.
    function statusText(message, idle) {
        if (typeof message !== 'string' || message === '') {
            return idle;
        }
        return message.replace(/\bstored\b/g, 'saved').replace(/\brefused\b/g, 'skipped');
    }

    // Finds the help text of an element: its own, or that of the nearest element around it.
    function helpFor(element) {
        while (element && element !== document) {
            var helpId = element.getAttribute ? element.getAttribute('data-help-id') : null;
            var help = helpId ? document.getElementById(helpId) : null;
            if (help) {
                return help.textContent;
            }
            element = element.parentNode;
        }
        return '';
    }

    // The control the compact tip sits beside: the button, field or label the help came from, else the
    // tool card around it.
    function tipAnchor(element) {
        var control = element && element.closest ? element.closest('button, input, select, label') : null;
        while (!control && element && element !== document) {
            if (element.getAttribute && element.getAttribute('data-help-id')) {
                return element;
            }
            element = element.parentNode;
        }
        return control;
    }

    // Shows help for the given element in the footer, as the original menu does. An element without
    // help falls back to the control with keyboard focus, and only then to the resting line, so
    // moving the mouse away never hides the help of the focused control. The state classes give the
    // line its colour from the theme, which a theme pack can change.
    function showHelpFor(element) {
        var text = helpFor(element);
        var anchor = element;
        if (text === '') {
            text = helpFor(focusedControl);
            anchor = focusedControl;
        }
        if (helpTip) {
            var control = text !== '' ? tipAnchor(anchor) : null;
            var owner = control && control.closest('[data-help-id]');
            var description = owner ? document.getElementById(owner.getAttribute('data-help-id')) : null;
            helpTip.show(control, description && description.getAttribute('data-tip') || text);
        }
        var shown = text !== '' ? text : DEFAULT_HELP;
        if (footerHelp.textContent !== shown) {
            // A new text starts at its first line, wherever the previous one was scrolled to.
            footerHelp.textContent = shown;
            helpFooter.scrollTop = 0;
        }
        footerHelp.classList.toggle('is-help-active', text !== '');
        footerHelp.classList.toggle('is-help-idle', text === '');
        // The footer starts collapsed and opens with the first help text. It then keeps its height,
        // so the centred window does not jump, and move the control under the mouse, on every hover.
        if (shown !== '') {
            helpFooter.classList.remove('is-empty');
        }
    }

    // Scrolls the footer help by whole lines and says whether there was anything to scroll.
    // The line height is measured from the text itself, so every step shows a full line even in
    // the short footer, which has room for one line only.
    function scrollHelpByLines(lines) {
        if (helpFooter.scrollHeight <= helpFooter.clientHeight) {
            return false;
        }
        var range = document.createRange();
        range.selectNodeContents(footerHelp);
        var rects = range.getClientRects();
        var lineHeight = 0;
        for (var i = 1; i < rects.length && lineHeight < 1; i++) {
            lineHeight = rects[i].top - rects[0].top;
        }
        if (lineHeight < 1) {
            return false;
        }
        helpFooter.scrollTop = (Math.round(helpFooter.scrollTop / lineHeight) + lines) * lineHeight;
        return true;
    }

    // Drops a removal that waits for its second press and gives Remove its usual label back.
    // restoreStatus puts back the status line the question replaced; a new state brings its own.
    function disarmRemove(restoreStatus) {
        if (removeArmedFor === '') {
            return;
        }
        removeArmedFor = '';
        placeRemoveButton.textContent = REMOVE_LABEL;
        if (restoreStatus) {
            placeStatus.textContent = statusBeforeRemove;
        }
    }

    // Drops a stop that waits for its second press and gives the button its usual label back.
    // restoreStatus puts back the status line the question replaced; a new state brings its own.
    function disarmQuestStop(restoreStatus) {
        if (!questStopArmed) {
            return;
        }
        questStopArmed = false;
        questStopButton.textContent = QUEST_STOP_LABEL;
        if (restoreStatus) {
            questStopStatus.textContent = statusBeforeQuestStop;
        }
    }

    // Shows whether a stop is on its way and the server's last answer.
    window.chimUtilitiesSetQuestStop = function (json) {
        var state;
        try {
            state = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (!state || typeof state !== 'object') {
            return;
        }
        disarmQuestStop(false);
        questStopStatus.textContent = typeof state.message === 'string' && state.message !== '' ? state.message : QUEST_STOP_IDLE;
        questStopButton.disabled = state.busy === true;
    };

    // The first press only asks, in the status line; the stop is sent on a second press after a moment.
    questStopButton.addEventListener('click', function () {
        if (questStopButton.disabled) {
            disarmQuestStop(true);
            return;
        }
        if (!questStopArmed) {
            questStopArmed = true;
            questStopArmedAt = Date.now();
            statusBeforeQuestStop = questStopStatus.textContent;
            questStopButton.textContent = QUEST_STOP_CONFIRM_LABEL;
            questStopStatus.textContent = 'Press ' + QUEST_STOP_CONFIRM_LABEL + ' to stop every AI quest.';
            if (typeof questStopStatus.scrollIntoView === 'function') {
                questStopStatus.scrollIntoView({block: 'nearest'});
            }
            return;
        }
        if (Date.now() - questStopArmedAt < REMOVE_CONFIRM_DELAY_MS) {
            return;
        }
        disarmQuestStop(false);
        sendCommand({action: 'stop_ai_quests'});
    });

    // A held Enter or Space repeats its key press: only the first press counts, so the answer needs a new press.
    questStopButton.addEventListener('keydown', function (event) {
        if ((event.key === 'Enter' || event.keyCode === 13 || event.key === ' ' || event.keyCode === 32) && event.repeat === true) {
            event.preventDefault();
        }
    });

    // Shows Initialize CHIM: the bar fills by step, "Step N of M" above the plugin's line for the step.
    window.chimUtilitiesSetInitialize = function (json) {
        var state;
        try {
            state = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (!state || typeof state !== 'object') {
            return;
        }
        var steps = count(state.steps);
        var step = Math.min(count(state.step), steps);
        var running = state.running === true;
        var finished = running ? step - 1 : step;
        initBar.style.width = (steps > 0 ? Math.round(Math.max(0, finished) * 100 / steps) : 0) + '%';
        initCounts.textContent = running && steps > 0 ? 'Step ' + step + ' of ' + steps : '';
        initStatus.textContent = statusText(state.message, INIT_IDLE);
        initStartButton.disabled = running;
        initStopButton.disabled = !running;
        initStopButton.closest('.layout-card').classList.toggle('running', running);
    };

    // Shows the export progress: the bar, the counts, the message and which buttons can be used.
    window.chimUtilitiesSetVoiceExport = function (json) {
        var state;
        try {
            state = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (!state || typeof state !== 'object') {
            return;
        }
        var total = count(state.total);
        var done = count(state.stored) + count(state.failed);
        bar.style.width = (total > 0 ? Math.min(100, Math.round(done * 100 / total)) : 0) + '%';
        var voiceParts = [done + ' of ' + total];
        if (count(state.failed) > 0) {
            voiceParts.push(count(state.failed) + ' failed');
        }
        if (count(state.missing) > 0) {
            voiceParts.push(voicesWithoutSample(count(state.missing)));
        }
        var message = typeof state.message === 'string' ? state.message : '';
        // The plugin's running line ("Sending {id} (N of M)...") and its result ("Done. N stored, F failed,
        // M without a sample.") already count, so the counts line shows only when the message does not.
        counts.textContent = (total > 0 || done > 0) && !/\d/.test(message) ? voiceParts.join(' \u00b7 ') : '';
        status.textContent = statusText(message.replace(/\b(\d+) without a sample\b/, function (match, missing) {
            return voicesWithoutSample(Number(missing));
        }), VOICES_IDLE);
        exportButton.disabled = state.running === true;
        stopButton.disabled = state.running !== true;
        stopButton.closest('.layout-card').classList.toggle('running', state.running === true);
    };

    // Shows the location export progress, like the voice export.
    window.chimUtilitiesSetLocationExport = function (json) {
        var state;
        try {
            state = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (!state || typeof state !== 'object') {
            return;
        }
        var total = count(state.total);
        var sent = count(state.sent);
        locationsBar.style.width = (total > 0 ? Math.min(100, Math.round(sent * 100 / total)) : 0) + '%';
        var message = typeof state.message === 'string' ? state.message : '';
        // A finished export says its result once: the plugin's "Stopped. N of M locations stored, K refused."
        // becomes "Stopped. N of M locations saved (K skipped).", and the counts line under it is left empty.
        // "of M" is kept only while some locations were neither saved nor skipped.
        var finished = /^(.*?)\s*\d+ of \d+ locations stored, \d+ refused\.$/.exec(message);
        if (state.running !== true && total > 0 && (finished || message === '' || /^Done\./.test(message))) {
            var lead = '';
            if (finished && finished[1] !== '') {
                lead = finished[1] + ' ';
            } else if (/^Done\./.test(message)) {
                lead = 'Done. ';
            }
            var stored = count(state.stored);
            var skipped = count(state.refused);
            var savedText;
            if (stored + skipped < total) {
                savedText = stored + ' of ' + total + ' locations saved';
            } else {
                savedText = stored + (stored === 1 ? ' location saved' : ' locations saved');
            }
            locationsCounts.textContent = '';
            locationsStatus.textContent = lead + savedText + (skipped > 0 ? ' (' + skipped + ' skipped).' : '.');
        } else {
            // The plugin's running line already counts ("Sending locations (N of M)..."); counts show only when it does not.
            locationsCounts.textContent = total > 0 && !/\d/.test(message) ? sent + ' of ' + total + ' sent' : '';
            locationsStatus.textContent = statusText(message, LOCATIONS_IDLE);
        }
        locationsExportButton.disabled = state.running === true;
        locationsStopButton.disabled = state.running !== true;
        locationsStopButton.closest('.layout-card').classList.toggle('running', state.running === true);
    };

    // Shows the map tile build progress, like the exports: "Built N of M tiles" and what the server took.
    window.chimUtilitiesSetMapTiles = function (json) {
        var state;
        try {
            state = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (!state || typeof state !== 'object') {
            return;
        }
        var total = count(state.total);
        var done = count(state.done);
        mapTilesBar.style.width = (total > 0 ? Math.min(100, Math.round(done * 100 / total)) : 0) + '%';
        // "N of M tiles · K without terrain · U sent · J skipped", like the other cards; zero parts are left out.
        var tileParts = [done + ' of ' + total + ' tiles'];
        if (count(state.missing) > 0) {
            tileParts.push(count(state.missing) + ' without terrain');
        }
        if (count(state.uploaded) > 0) {
            tileParts.push(count(state.uploaded) + ' sent');
        }
        if (count(state.refused) > 0) {
            tileParts.push(count(state.refused) + ' skipped');
        }
        mapTilesCounts.textContent = total > 0 ? tileParts.join(' · ') : '';
        mapTilesStatus.textContent = statusText(state.message, MAP_TILES_IDLE);
        mapTilesBuildButton.disabled = state.running === true;
        mapTilesStopButton.disabled = state.running !== true;
        mapTilesStopButton.closest('.layout-card').classList.toggle('running', state.running === true);
    };

    // The ticked types, in the order of the chips.
    function chosenTypes() {
        return placeTypeBoxes.filter(function (box) { return box.checked; }).map(function (box) { return box.value; });
    }

    // Marks each chip as ticked or not; the page's browser has no :has() selector.
    function paintTypes() {
        placeTypeBoxes.forEach(function (box) {
            box.parentNode.classList.toggle('is-checked', box.checked);
        });
    }

    placeTypeBoxes.forEach(function (box) {
        box.addEventListener('change', paintTypes);
    });

    // Shows the custom location at the player's spot and the last answer, and which place buttons can be used.
    window.chimUtilitiesSetNamedPlace = function (json) {
        var state;
        try {
            state = JSON.parse(json);
        } catch (error) {
            return;
        }
        if (!state || typeof state !== 'object') {
            return;
        }
        var busy = state.busy === true;
        var hasPlace = state.has_place === true && typeof state.name === 'string' && state.name !== ''
            && typeof state.place_id === 'string' && /^[1-9][0-9]{0,17}$/.test(state.place_id);
        // Any new state may mean another place, a request under way or a different game: a removal
        // waiting for its second press is dropped, and Remove must be pressed twice again.
        disarmRemove(false);
        placeId = hasPlace ? state.place_id : '';
        placeShown = hasPlace ? state.name : '';
        placeIsShared = hasPlace && state.kind === 'curated';
        var tags = Array.isArray(state.tags) ? state.tags.filter(function (tag) { return typeof tag === 'string' && tag !== ''; }) : [];
        var parent = typeof state.parent === 'string' ? state.parent : '';
        var hold = typeof state.hold === 'string' ? state.hold : '';
        if (hasPlace) {
            placeHere.textContent = state.name + (placeIsShared ? ' (all saves)' : ' (this save)');
            var where = parent !== '' ? parent : hold;
            if (parent !== '' && hold !== '' && hold !== parent) { where += ', ' + hold; }
            // Types are shown capitalised whatever case the server stored them in.
            var typeText = tags.length > 0 ? tags.map(function (tag) { return tag.charAt(0).toUpperCase() + tag.slice(1); }).join(', ') : 'No type';
            placeDetail.textContent = [typeText, where].filter(function (part) { return part !== ''; }).join(' · ');
            // Only a problem is shown: a place Background Life can already use needs no note.
            placeBgl.hidden = state.bgl_place === true;
            placeBgl.classList.toggle('is-ready', state.bgl_place === true);
            placeBgl.textContent = state.bgl_place === true
                ? ''
                : (parent === '' ? 'Not near a game location, so NPCs cannot visit.'
                    : 'Add Home, Town or City so NPCs can visit.');
            // Standing in another place fills the fields with its values, so Save changes edits it.
            if (placeFilledFor !== state.place_id) {
                placeFilledFor = state.place_id;
                placeName.value = state.name;
                placeSizeChanged = false;
                placeDescription.value = typeof state.description === 'string' ? state.description : '';
                // A type ticks its box whatever case the server stored it in, so Save changes keeps it.
                var lowerTags = tags.map(function (tag) { return tag.toLowerCase(); });
                placeTypeBoxes.forEach(function (box) { box.checked = lowerTags.indexOf(box.value.toLowerCase()) !== -1; });
                paintTypes();
            }
        } else {
            // Leaving a place whose values filled the fields clears them, so a new save starts empty, not as a copy of it.
            if (placeFilledFor !== '') {
                placeSizeChanged = false;
                placeName.value = '';
                placeDescription.value = '';
                placeTypeBoxes.forEach(function (box) { box.checked = false; });
                paintTypes();
            }
            placeFilledFor = '';
            placeHere.textContent = state.outdoors === true ? 'No custom location here.' : 'Go outdoors to save a location.';
            placeDetail.textContent = '';
            placeBgl.hidden = true;
            placeBgl.textContent = '';
        }
        var limit = count(state.limit);
        // How many custom locations this save holds sits next to the button that adds one.
        placeUsage.textContent = limit > 0 ? count(state.count) + ' of ' + limit + ' used in this save' : '';
        placeStatus.textContent = typeof state.message === 'string' ? state.message : '';
        // Standing in a saved location, Save changes leads and a new location is a quieter, separate action.
        placeCreateButton.parentNode.classList.toggle('has-place', hasPlace);
        placeCreateButton.textContent = hasPlace ? 'Add As New Location' : 'Save Location';
        placeCreateButton.disabled = busy;
        placeRenameButton.disabled = busy || !hasPlace;
        placeRemoveButton.disabled = busy || !hasPlace;
    };

    placeCreateButton.addEventListener('click', function () {
        disarmRemove(true);
        sendCommand({action: 'create_place', name: placeName.value, radius: Number(placeSize.value), shared: placeShared.checked === true,
            tags: chosenTypes(), description: placeDescription.value});
    });

    placeSize.addEventListener('change', function () {
        placeSizeChanged = true;
    });

    placeRenameButton.addEventListener('click', function () {
        disarmRemove(true);
        if (placeId !== '') {
            var update = {action: 'update_place', location_id: placeId, name: placeName.value, tags: chosenTypes(), description: placeDescription.value};
            // The page is not told a saved place's size, so Size is sent only when the player changed it.
            if (placeSizeChanged) {
                update.radius = Number(placeSize.value);
            }
            sendCommand(update);
        }
    });

    // The first press only asks, in the status line, which screen readers announce. The removal is
    // sent on a second press for the same place, after a moment, so a double click is not an answer.
    placeRemoveButton.addEventListener('click', function () {
        if (placeId === '' || placeRemoveButton.disabled) {
            disarmRemove(true);
            return;
        }
        if (removeArmedFor !== placeId) {
            removeArmedFor = placeId;
            removeArmedAt = Date.now();
            statusBeforeRemove = placeStatus.textContent;
            placeRemoveButton.textContent = REMOVE_CONFIRM_LABEL;
            placeStatus.textContent = 'Press ' + REMOVE_CONFIRM_LABEL + ' to delete ' + placeShown
                + (placeIsShared ? ' from all saves.' : '.');
            // In a short or narrow window the question may sit below the visible part of the content.
            if (typeof placeStatus.scrollIntoView === 'function') {
                placeStatus.scrollIntoView({block: 'nearest'});
            }
            return;
        }
        if (Date.now() - removeArmedAt < REMOVE_CONFIRM_DELAY_MS) {
            return;
        }
        var removedId = removeArmedFor;
        disarmRemove(false);
        sendCommand({action: 'remove_place', location_id: removedId});
    });

    // A held Enter repeats its key press, and each repeat would press the button again: only the first
    // press counts, so the answer needs Enter released and pressed again. The held state is kept as
    // well as the repeat flag, for an engine that does not set the flag.
    placeRemoveButton.addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.keyCode !== 13) {
            return;
        }
        if (event.repeat === true || removeEnterHeld) {
            event.preventDefault();
        }
        removeEnterHeld = true;
    });

    placeRemoveButton.addEventListener('keyup', function (event) {
        if (event.key === 'Enter' || event.keyCode === 13) {
            removeEnterHeld = false;
        }
    });

    // A key released elsewhere is not seen here, so leaving Remove ends a held Enter.
    placeRemoveButton.addEventListener('blur', function () {
        removeEnterHeld = false;
    });

    // Enter in the name field saves the place, as the button does.
    placeName.addEventListener('keydown', function (event) {
        if ((event.key === 'Enter' || event.keyCode === 13) && !placeCreateButton.disabled) {
            event.preventDefault();
            placeCreateButton.click();
        }
    });

    initStartButton.addEventListener('click', function () {
        sendCommand({action: 'initialize'});
    });

    initStopButton.addEventListener('click', function () {
        sendCommand({action: 'stop_initialize'});
    });

    locationsExportButton.addEventListener('click', function () {
        sendCommand({action: 'export_locations'});
    });

    locationsStopButton.addEventListener('click', function () {
        sendCommand({action: 'stop_locations'});
    });

    mapTilesBuildButton.addEventListener('click', function () {
        sendCommand({action: 'build_map_tiles'});
    });

    mapTilesStopButton.addEventListener('click', function () {
        sendCommand({action: 'stop_map_tiles'});
    });

    exportButton.addEventListener('click', function () {
        sendCommand({action: 'export_voices'});
    });

    stopButton.addEventListener('click', function () {
        sendCommand({action: 'stop_voices'});
    });

    closeButton.addEventListener('click', function () {
        disarmRemove(true);
        disarmQuestStop(true);
        sendCommand({action: 'close'});
    });

    // The title opens the CHIM menu: the plugin closes this window first. A running export goes on.
    document.getElementById('utilities-menu').addEventListener('click', function () {
        sendCommand({action: 'menu'});
    });

    // Footer help follows the mouse over the whole panel. The footer itself is skipped: the text
    // shown there stays while the mouse is on it, so it can be scrolled and read.
    modal.addEventListener('mouseover', function (event) {
        if (!helpFooter.contains(event.target)) {
            showHelpFor(event.target);
        }
    });

    // When the mouse leaves the panel the footer shows the help of the focused control, if any.
    modal.addEventListener('mouseleave', function () {
        showHelpFor(null);
    });

    // Keyboard focus on a control shows its help. Focus on the footer keeps the help it shows, so
    // the arrow keys can scroll it. Focus moving off Remove, to another control or to the footer,
    // keeps the place: a waiting removal is dropped. Focus taken by a mouse press is left to the
    // mouseup below, so the layout does not move under the pointer before its click.
    modal.addEventListener('focusin', function (event) {
        if (event.target !== placeRemoveButton && !pointerPressed) {
            disarmRemove(true);
        }
        if (event.target !== questStopButton && !pointerPressed) {
            disarmQuestStop(true);
        }
        if (!helpFooter.contains(event.target)) {
            focusedControl = event.target;
            showHelpFor(event.target);
        }
    });

    // Focus leaving a control ends its help, unless focus only moved to the footer to read it.
    // Focus moving to another control is shown by the focusin that follows.
    modal.addEventListener('focusout', function (event) {
        if (event.relatedTarget && helpFooter.contains(event.relatedTarget)) {
            return;
        }
        focusedControl = null;
        showHelpFor(null);
    });

    // A mouse press outside the question's own area, on another control, the footer or an empty part
    // of the window, drops a waiting removal. A press inside it keeps the question, as the question
    // moves Remove a little and a second press may miss it. Rename drops it with its own click.
    // It is dropped on the release, not the press: the question's longer label and text move the
    // controls, and the browser has already found the targets that decide where the click goes.
    document.addEventListener('mousedown', function (event) {
        pointerPressed = true;
        pressKeepsQuestion = placeReadback.contains(event.target) && !placeRenameButton.contains(event.target);
        pressKeepsQuestStop = questStopCard.contains(event.target);
    }, true);

    document.addEventListener('mouseup', function () {
        if (pointerPressed && !pressKeepsQuestion) {
            disarmRemove(true);
        }
        if (pointerPressed && !pressKeepsQuestStop) {
            disarmQuestStop(true);
        }
        pointerPressed = false;
    }, true);

    // Esc closes the window anywhere on the page. The key code is checked as well because the
    // in-game browser does not always report the key name for Esc, as in the chat.
    // Page Up and Page Down scroll a help text that is longer than the footer, as the up and down
    // arrows do while the footer has focus; with a short help text the keys keep their usual meaning.
    document.addEventListener('keydown', function (event) {
        // A key press means the keyboard moves focus from here on, even if a mouse release was missed.
        pointerPressed = false;
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            disarmRemove(true);
            disarmQuestStop(true);
            sendCommand({action: 'close'});
            return;
        }
        // Page and arrow keys keep their meaning inside the name field, the size picker and the description.
        if (event.target === placeName || event.target === placeSize || event.target === placeDescription) {
            return;
        }
        var onFooter = event.target === helpFooter;
        var lines = 0;
        if (event.key === 'PageDown' || event.keyCode === 34
            || (onFooter && (event.key === 'ArrowDown' || event.keyCode === 40))) {
            lines = 1;
        } else if (event.key === 'PageUp' || event.keyCode === 33
            || (onFooter && (event.key === 'ArrowUp' || event.keyCode === 38))) {
            lines = -1;
        }
        if (lines !== 0 && scrollHelpByLines(lines)) {
            event.preventDefault();
        }
    });

    // The wheel over the footer moves its help one line per notch: the usual wheel step is taller
    // than the footer and would skip lines.
    helpFooter.addEventListener('wheel', function (event) {
        if (event.deltaY !== 0 && scrollHelpByLines(event.deltaY > 0 ? 1 : -1)) {
            event.preventDefault();
        }
    });
}());
