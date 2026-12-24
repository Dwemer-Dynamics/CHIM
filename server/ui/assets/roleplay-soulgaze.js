/*
 * Roleplay › Soulgaze (roleplay-soulgaze.twig): lists the stored looks of NPCs and places and edits them.
 *
 * Reads GET {apiBase}/playthrough/{id}/looks and GET {apiRoot}/vision/policy. Writes with
 * PUT {apiBase}/playthrough/{id}/looks/{kind}/{subject_id} {"authored", "locked", "expected"} and
 * DELETE on the same path (forget the described text), both as same-origin JSON with X-Chim-Request: vision-looks.
 * The playthrough is ?playthrough= when given, else the active one. A 409 means the look changed since it was read:
 * the list reloads and the edit stays in the box.
 */
(function () {
    'use strict';
    var root = document.querySelector('[data-soulgaze-looks]');
    if (!root) {
        return;
    }
    var apiBase = root.dataset.apiBase;
    var apiRoot = root.dataset.apiRoot;
    var MARKER = 'vision-looks';
    var MAX_TEXT = 1024;
    var playthrough = root.dataset.playthrough || '';
    var items = [];
    var filter = 'all';
    var query = '';
    var list = root.querySelector('[data-sg-list]');
    var empty = root.querySelector('[data-sg-empty]');
    var loading = root.querySelector('[data-sg-loading]');
    var alertBox = root.querySelector('[data-sg-alert]');

    function showAlert(text) {
        alertBox.textContent = text || '';
        alertBox.hidden = !text;
    }

    function request(method, path, body) {
        var options = {method: method, cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}};
        if (method !== 'GET') {
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-Chim-Request'] = MARKER;
            options.body = JSON.stringify(body || {});
        }
        return fetch(path, options).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok) {
                    var error = new Error(typeof data.error === 'string' ? data.error : 'The request failed (' + response.status + ').');
                    error.status = response.status;
                    throw error;
                }
                return data;
            });
        });
    }

    function activePlaythrough() {
        if (playthrough) {
            return Promise.resolve(playthrough);
        }
        return request('GET', apiBase + '/playthrough?limit=2&filter[active]=true').then(function (data) {
            var rows = Array.isArray(data.items) ? data.items : [];
            if (rows.length !== 1 || typeof rows[0].playthrough_id !== 'string') {
                throw new Error('No playthrough is active. Load a save in Skyrim, then reload this page.');
            }
            playthrough = rows[0].playthrough_id;
            return playthrough;
        });
    }

    function lookPath(item) {
        return apiBase + '/playthrough/' + encodeURIComponent(playthrough) + '/looks/' + item.kind + '/' + item.subject_id;
    }

    function shownText(item) {
        return item.authored && item.authored.trim() !== '' ? item.authored : item.description;
    }

    function matches(item) {
        if (filter !== 'all' && item.kind !== filter) {
            return false;
        }
        if (query === '') {
            return true;
        }
        var haystack = [item.name || '', item.description || '', item.authored || ''].join('\n').toLowerCase();
        return haystack.indexOf(query) !== -1;
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined && text !== null) {
            node.textContent = text;
        }
        return node;
    }

    function when(value) {
        if (!value) {
            return '';
        }
        // PostgreSQL writes "2026-12-03 01:01:18.49138+01": ISO wants a T, at most milliseconds and a "+01:00" offset.
        var iso = String(value).replace(' ', 'T').replace(/(\.\d{3})\d+/, '$1').replace(/([+-]\d{2})$/, '$1:00');
        var date = new Date(iso);
        return isNaN(date.getTime()) ? String(value) : date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'});
    }

    function renderItem(item) {
        var li = el('li', 'sg-item' + (item.locked ? ' is-locked' : ''));
        var head = el('div', 'sg-item-head');
        head.appendChild(el('span', 'sg-kind', item.kind === 'npc' ? 'NPC' : 'Place'));
        head.appendChild(el('b', 'sg-name', item.name || (item.kind === 'npc' ? 'NPC #' : 'Place #') + item.subject_id));
        if (item.locked) {
            head.appendChild(el('span', 'sg-badge', 'Locked'));
        }
        if (item.authored) {
            head.appendChild(el('span', 'sg-badge sg-badge-authored', 'Authored'));
        }
        li.appendChild(head);

        var shown = shownText(item);
        li.appendChild(el('p', 'sg-text' + (shown ? '' : ' is-empty'), shown || 'No text yet.'));
        if (item.authored && item.description) {
            var details = el('details', 'sg-described');
            details.appendChild(el('summary', null, 'Described from a frame' + (item.described_at ? ' · ' + when(item.described_at) : '')));
            details.appendChild(el('p', 'sg-text', item.description));
            li.appendChild(details);
        } else if (item.described_at) {
            li.appendChild(el('p', 'sg-meta', 'Described ' + when(item.described_at)));
        }

        var actions = el('div', 'sg-actions');
        var edit = el('button', 'secondary', 'Edit');
        edit.type = 'button';
        var lock = el('button', 'secondary', item.locked ? 'Unlock' : 'Lock');
        lock.type = 'button';
        lock.title = item.locked ? 'Let new frames change this description again' : 'Keep this description: new frames will not change it';
        var forget = el('button', 'secondary', 'Forget description');
        forget.type = 'button';
        forget.title = 'Drop the text described from a frame, so the next frame describes it again';
        forget.disabled = item.locked || !item.description;
        actions.appendChild(edit);
        actions.appendChild(lock);
        actions.appendChild(forget);
        li.appendChild(actions);

        lock.addEventListener('click', function () {
            save(item, item.authored, !item.locked, [lock, edit, forget]);
        });
        forget.addEventListener('click', function () {
            if (!window.confirm('Forget the description of ' + (item.name || 'this subject') + '? The next frame describes it again.')) {
                return;
            }
            busy([lock, edit, forget], true);
            request('DELETE', lookPath(item)).then(load, function (error) {
                showAlert(error.message);
                busy([lock, edit, forget], false);
            });
        });
        edit.addEventListener('click', function () {
            openEditor(li, item);
        });
        return li;
    }

    function busy(buttons, on) {
        buttons.forEach(function (button) { button.disabled = on; });
    }

    function save(item, authored, locked, buttons) {
        showAlert('');
        busy(buttons, true);
        return request('PUT', lookPath(item), {authored: authored, locked: locked, expected: item.updated_at}).then(load, function (error) {
            showAlert(error.status === 409 ? 'This description changed in the meantime; the list was reloaded. Check it and try again.' : error.message);
            if (error.status === 409) {
                load();
            }
            busy(buttons, false);
            throw error;
        });
    }

    function openEditor(li, item) {
        if (li.querySelector('.sg-editor')) {
            return;
        }
        var form = el('form', 'sg-editor');
        var label = el('label', null, 'Authored description (shown in prompts instead of the described text; empty uses the described text)');
        var area = el('textarea');
        area.rows = 4;
        area.maxLength = MAX_TEXT;
        area.value = item.authored || item.description || '';
        label.appendChild(area);
        var lockBox = el('label', 'sg-lock');
        var check = el('input');
        check.type = 'checkbox';
        check.checked = item.locked || !item.authored;
        lockBox.appendChild(check);
        lockBox.appendChild(document.createTextNode(' Lock, so frames do not change it'));
        var buttons = el('div', 'sg-actions');
        var submit = el('button', 'save-button', 'Save');
        submit.type = 'submit';
        var cancel = el('button', 'secondary', 'Cancel');
        cancel.type = 'button';
        buttons.appendChild(submit);
        buttons.appendChild(cancel);
        form.appendChild(label);
        form.appendChild(lockBox);
        form.appendChild(buttons);
        li.appendChild(form);
        area.focus();
        cancel.addEventListener('click', function () { form.remove(); });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var text = area.value.trim();
            save(item, text === '' ? null : text, check.checked, [submit, cancel]).catch(function () {});
        });
    }

    function render() {
        list.textContent = '';
        var shown = items.filter(matches);
        shown.forEach(function (item) { list.appendChild(renderItem(item)); });
        list.hidden = shown.length === 0;
        empty.hidden = shown.length !== 0;
        empty.textContent = items.length === 0
            ? 'No descriptions are stored yet. Use Soulgaze in game, or turn on Background Vision in Settings → World & Lore.'
            : 'No descriptions match.';
    }

    function load() {
        return activePlaythrough().then(function (id) {
            return request('GET', apiBase + '/playthrough/' + encodeURIComponent(id) + '/looks');
        }).then(function (data) {
            items = Array.isArray(data.items) ? data.items : [];
            loading.hidden = true;
            render();
        }).catch(function (error) {
            loading.hidden = true;
            showAlert(error.message);
        });
    }

    function loadVisionStatus() {
        var target = root.querySelector('[data-sg-vision]');
        request('GET', apiRoot + '/vision/policy').then(function (policy) {
            target.textContent = policy.enabled ? 'Background Vision: On' : 'Background Vision: Off';
        }).catch(function () {
            target.textContent = '';
        });
    }

    root.querySelectorAll('[data-sg-filter]').forEach(function (button) {
        button.addEventListener('click', function () {
            filter = button.dataset.sgFilter;
            root.querySelectorAll('[data-sg-filter]').forEach(function (other) {
                other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
            });
            render();
        });
    });
    root.querySelector('[data-sg-search]').addEventListener('input', function (event) {
        query = event.target.value.trim().toLowerCase();
        render();
    });

    // What each NPC last saw from its own eyes (GET .../perception), read-only.
    function loadPerception() {
        var list = root.querySelector('[data-sg-perception]');
        var none = root.querySelector('[data-sg-perception-empty]');
        activePlaythrough().then(function (id) {
            return request('GET', apiBase + '/playthrough/' + encodeURIComponent(id) + '/perception');
        }).then(function (data) {
            var rows = Array.isArray(data.items) ? data.items : [];
            list.textContent = '';
            rows.forEach(function (row) {
                var li = el('li', 'sg-item');
                var head = el('div', 'sg-item-head');
                head.appendChild(el('span', 'sg-kind', 'NPC'));
                head.appendChild(el('b', 'sg-name', row.name || 'NPC #' + row.character_id));
                head.appendChild(el('span', 'sg-meta', (row.cell ? row.cell + ' · ' : '') + when(row.scanned_at)));
                li.appendChild(head);
                li.appendChild(el('p', 'sg-text', (row.lines || []).join('\n') || 'Nothing in sight.'));
                // The description of a picture from the NPC's point of view, with the picture when the gallery kept it.
                if (row.pov_text) {
                    var view = el('p', 'sg-text', 'How it looks from there: ' + row.pov_text);
                    if (row.pov_image_id) {
                        var link = el('a', null, ' (picture)');
                        link.href = root.dataset.apiRoot + '/gallery/file/' + encodeURIComponent(row.pov_image_id);
                        link.target = '_blank';
                        link.rel = 'noopener';
                        view.appendChild(link);
                    }
                    li.appendChild(view);
                }
                list.appendChild(li);
            });
            list.hidden = rows.length === 0;
            none.hidden = rows.length !== 0;
            none.textContent = data.enabled === false ? 'NPC Sight is turned off in Settings → Context & Memory.' : 'No scans yet.';
        }).catch(function () {
            none.textContent = 'Scans could not be read.';
        });
    }

    load();
    loadVisionStatus();
    loadPerception();
}());
