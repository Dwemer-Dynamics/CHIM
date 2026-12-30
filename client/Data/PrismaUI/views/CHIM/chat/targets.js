// CHIM Scene tabs, nearby listeners, target refresh and confirmed group membership.
'use strict';

window.ChimChat.createTargets = function (session, {
    chat, parse, sendCommand, showStatus, status, CONTEXT_PATTERN, syncReplies, refreshTargetName,
    setReplyTarget
}) {
    var targetTimer;
    var picking = false;
    var awaitingPick = false;
    // Scene tabs change the visible panel independently of who answers.
    var targetTabs = [document.getElementById('chat-tab-npcs'), document.getElementById('chat-tab-narrator'), document.getElementById('chat-tab-description')];
    var targetPanels = {'chat-tab-npcs': document.getElementById('chat-tabpanel-npcs'), 'chat-tab-narrator': document.getElementById('chat-tabpanel-narrator'),
        'chat-tab-description': document.getElementById('chat-tabpanel-description')};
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
    var targetList = document.getElementById('chat-target-list');
    var autoButton = document.getElementById('scene-auto');
    var pickButton = document.getElementById('scene-pick');
    var UNITS_PER_METRE = 70;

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
    function bindGroup() {
        groupEnd.addEventListener('click', function () {
            var first = groupChoices.find(function (choice) { return choice.selected; });
            if (!groupBusy && first) {
                groupEnding = true;
                groupEnd.disabled = true;
                chooseGroupMember(first.rid, false);
            }
        });
    }

    // Only one membership change can wait for confirmation at a time.
    function chooseGroupMember(rid, selected) {
        if (groupBusy) { return; }
        setGroupWaiting(true);
        if (sendCommand({action: 'group', rid: rid, selected: selected, token: session.draftToken, opening: session.opening,
            connection: groupConnection, cell: groupCell}) !== 'sent') {
            groupWaitStatus = GROUP_SEND_FAILED;
            showStatus(GROUP_SEND_FAILED);
            groupWaitExpired();
        }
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

    // Tab movement changes the visible panel without choosing a listener.
    function bindTabs() {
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
    }

    // Keep the two target buttons in sync while waiting for a pick.
    function showModeChoice() {
        autoButton.setAttribute('aria-pressed', String(!picking));
        pickButton.setAttribute('aria-pressed', String(picking));
    }

    // Keep the delegated listener on the list as rows move between snapshots.
    function bindList() {
        autoButton.addEventListener('click', function () {
            awaitingPick = false;
            picking = false;
            showModeChoice();
            sendCommand({action: 'chooseTarget', rid: '', token: session.draftToken, opening: session.opening});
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
                sendCommand({action: 'chooseTarget', rid: button.parentNode.dataset.rid, token: session.draftToken, opening: session.opening});
            } else if (event.target.matches('.scene-member')) {
                // Prevent speculative ticks. Membership comes from the next confirmed list.
                event.preventDefault();
                chooseGroupMember(event.target.parentNode.dataset.rid, event.target.checked);
            }
        });
    }

    // Keep controls and loaded portraits alive across distance and speaker changes.
    function showTargets(targets, data) {
        var chosen = targets.some(function (entry) { return entry.chosen; });
        if (chosen) { awaitingPick = false; }
        picking = chosen || awaitingPick;
        showModeChoice();
        if (session.draftTarget === 'npc' && typeof data.target === 'string') {
            refreshTargetName(data.target, chosen, data.targetsOnly);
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
            menu.hidden = !!entry.object || !!entry.groupOnly || session.draftTarget !== 'npc' || typeof entry.eligible !== 'boolean';
            if (menu.hidden && menu.getAttribute('aria-expanded') === 'true') { menu.click(); }
            menu.title = 'NPC Settings for ' + entry.name;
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
        if (!data || chat.hidden || data.page !== session.pageId || data.opening !== session.opening || data.token !== session.draftToken) {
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
        var replyRid = typeof data.answerRid === 'string' && RID_PATTERN.test(data.answerRid) ? data.answerRid : '';
        var listener = targets.find(function (row) { return row.rid === replyRid; });
        setReplyTarget(replyRid, listener && typeof listener.role === 'string' ? listener.role : '');
    };

    // Only the visible NPC list needs periodic updates.
    function startRefresh() {
        clearInterval(targetTimer);
        targetTimer = setInterval(function () {
            if (session.draftTarget === 'npc' && !targetList.closest('[hidden]')) {
                sendCommand({action: 'refreshTargets', token: session.draftToken, opening: session.opening});
            }
        }, 750);
    }

    // The idle viewer has no active target list.
    function stopRefresh() {
        clearInterval(targetTimer);
    }

    // A new opening starts in automatic targeting until its list arrives.
    function resetPicking() {
        awaitingPick = false;
        picking = false;
    }

    // Never offer membership from the previous opening.
    function resetGroup() {
        groupConnection = '';
        groupCell = '';
        groupStatus = '';
        groupEnding = false;
        groupChoices = [];
        groupLimit = 0;
        setGroupWaiting(false);
        showTargets([], {});
    }

    // Remember a refusal that arrives before the matching roster.
    function recordGroupStatus(text) {
        if (groupBusy) {
            groupWaitStatus = text;
        }
    }

    return {
        showTargetTab, targetTabs, startRefresh, stopRefresh, resetPicking, resetGroup,
        recordGroupStatus, bindGroup, bindTabs, bindList
    };
};
