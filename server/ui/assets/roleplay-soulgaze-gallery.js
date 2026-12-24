/*
 * Roleplay › Soulgaze › Gallery (roleplay-soulgaze.twig): the Soulgaze gallery and the NPC portrait picker.
 *
 * Reads GET {apiBase}/gallery and serves files from {apiRoot}/gallery/file/<id>. Writes (all with
 * X-Chim-Request: soulgaze-gallery): POST {apiBase}/gallery (raw picture), PATCH/DELETE {apiBase}/gallery/<id>,
 * PUT .../portrait, POST .../appearance, .../location-look and .../tools/<tool> ({hint, traits}: traits asks the server
 * to read the character's distinctive features with ITT first; the choice is remembered in localStorage). Pictures above 7 MB, or of another
 * type, are re-encoded to JPEG in the browser before upload. ?portrait_for=<character_id>&npc=<name> opens the picker:
 * choosing a picture makes it that NPC's portrait. Also switches the page between Gallery and Descriptions (?view=looks).
 */
(function () {
    'use strict';
    var shell = document.querySelector('[data-soulgaze]');
    var root = document.querySelector('[data-sg-gallery]');
    if (!shell || !root) {
        return;
    }
    var params = new URLSearchParams(window.location.search);

    // Gallery / Descriptions switch; the choice is kept in the address so a reload stays on it.
    function showView(view, push) {
        shell.querySelectorAll('[data-sg-view]').forEach(function (button) {
            button.setAttribute('aria-pressed', button.dataset.sgView === view ? 'true' : 'false');
        });
        shell.querySelectorAll('[data-sg-panel]').forEach(function (panel) {
            panel.hidden = panel.dataset.sgPanel !== view;
        });
        if (push) {
            var next = new URLSearchParams(window.location.search);
            if (view === 'looks') { next.set('view', 'looks'); } else { next.delete('view'); }
            window.history.replaceState(null, '', window.location.pathname + '?' + next.toString());
        }
    }
    shell.querySelectorAll('[data-sg-view]').forEach(function (button) {
        button.addEventListener('click', function () { showView(button.dataset.sgView, true); });
    });
    showView(params.get('view') === 'looks' ? 'looks' : 'gallery', false);

    var apiBase = root.dataset.apiBase;
    var apiRoot = root.dataset.apiRoot;
    var MARKER = 'soulgaze-gallery';
    var UPLOAD_MAX = 7340032;
    var PAGE = 60;
    var items = [];
    var total = 0;
    var tools = {};
    var source = '';
    var query = '';
    var current = -1;
    var pickFor = /^[1-9][0-9]{0,9}$/.test(params.get('portrait_for') || '') ? params.get('portrait_for') : null;
    var pickName = params.get('npc') || '';
    var grid = root.querySelector('[data-sg-grid]');
    var empty = root.querySelector('[data-sg-empty]');
    var loading = root.querySelector('[data-sg-loading]');
    var more = root.querySelector('[data-sg-more]');
    var alertBox = root.querySelector('[data-sg-alert]');
    var viewer = root.querySelector('[data-sg-viewer]');
    var status = root.querySelector('[data-sg-viewer-status]');
    var npcInput = root.querySelector('[data-sg-npc]');
    var npcList = root.querySelector('[data-sg-npc-list]');
    var npcChoices = new Map();
    var descriptionDrafts = new Map();
    var pendingAppearances = new Set();
    var traitsBox = root.querySelector('[data-sg-traits]');
    var TRAITS_KEY = 'chim.soulgaze.readTraits';
    try { traitsBox.checked = window.localStorage.getItem(TRAITS_KEY) === '1'; } catch (ignore) {}
    traitsBox.addEventListener('change', function () {
        try { window.localStorage.setItem(TRAITS_KEY, traitsBox.checked ? '1' : '0'); } catch (ignore) {}
    });

    // Traits only help tools that make a picture; Animate ignores them.
    function syncTraits() {
        var info = tools[viewer.querySelector('[data-sg-tool]').value];
        traitsBox.disabled = (info && info.makes !== 'image') || (item() && isVideo(item()));
    }

    function showAlert(text) {
        alertBox.textContent = text || '';
        alertBox.hidden = !text;
    }

    function fileUrl(item, download) {
        return apiRoot + '/gallery/file/' + encodeURIComponent(item.image_id) + (download ? '?download=1' : '');
    }

    function request(method, path, body, raw) {
        var options = {method: method, cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}};
        if (method !== 'GET') {
            options.headers['X-Chim-Request'] = MARKER;
            if (raw) {
                options.headers['Content-Type'] = raw.type;
                options.body = raw;
            } else {
                options.headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(body || {});
            }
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

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    function when(value) {
        var iso = String(value || '').replace(' ', 'T').replace(/(\.\d{3})\d+/, '$1').replace(/([+-]\d{2})$/, '$1:00');
        var date = new Date(iso);
        return isNaN(date.getTime()) ? '' : date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'});
    }

    // A readable size: whole MB, one decimal below 10 MB, and GB from 1 GB up ("2 GB", not "2048 MB").
    function megabytes(bytes) {
        if (bytes >= 1073741824) return String(Number((bytes / 1073741824).toFixed(1))) + ' GB';
        if (!bytes) return '0 MB';
        return (bytes / 1048576).toFixed(bytes < 10485760 ? 1 : 0) + ' MB';
    }

    var SOURCE_LABELS = {player: 'Player portrait', scene: 'Scene', capture: 'Place', portrait: 'Portrait', action: 'NPC Soulgaze', upload: 'Upload', reimagine: 'Reimagined', animate: 'Animated', perception: 'NPC view'};

    function title(item) {
        return item.subject_name || item.location_name || SOURCE_LABELS[item.source] || 'Gallery item';
    }

    function isVideo(item) {
        return item.mime === 'video/mp4';
    }

    function renderCard(item, index) {
        var li = el('li', 'sg-card');
        var button = el('button', 'sg-thumb');
        if (item.source === 'portrait' || item.source === 'player' || item.portrait_of?.length) {
            li.classList.add('sg-portrait');
        }
        button.type = 'button';
        button.setAttribute('aria-label', 'Open ' + title(item));
        if (isVideo(item)) {
            var video = el('video');
            video.src = fileUrl(item);
            video.muted = true;
            video.loop = true;
            video.preload = 'metadata';
            video.playsInline = true;
            button.addEventListener('mouseenter', function () { video.play().catch(function () {}); });
            button.addEventListener('mouseleave', function () { video.pause(); video.currentTime = 0; });
            button.appendChild(video);
        } else {
            var img = el('img');
            img.src = fileUrl(item);
            img.alt = '';
            img.loading = 'lazy';
            img.decoding = 'async';
            button.appendChild(img);
        }
        button.addEventListener('click', function () {
            if (pickFor) {
                choosePortrait(item);
            } else {
                openViewer(index);
            }
        });
        li.appendChild(button);
        var caption = el('div', 'sg-caption');
        caption.appendChild(el('span', 'sg-kind', SOURCE_LABELS[item.source] || item.source));
        caption.appendChild(el('b', 'sg-name', title(item)));
        (item.portrait_of || []).forEach(function (npc) {
            caption.appendChild(el('span', 'sg-badge', 'Portrait: ' + npc.name));
        });
        li.appendChild(caption);
        return li;
    }

    function render() {
        grid.textContent = '';
        items.forEach(function (item, index) { grid.appendChild(renderCard(item, index)); });
        grid.hidden = items.length === 0;
        empty.hidden = items.length !== 0;
        empty.textContent = source || query ? 'Nothing matches.' : 'The gallery is empty. Use Soulgaze in game, or upload a picture.';
        more.hidden = items.length >= total;
    }

    function listPath(offset) {
        var query2 = new URLSearchParams({limit: String(PAGE), offset: String(offset)});
        if (source === 'video') { query2.set('media', 'video'); } else if (source) { query2.set('source', source); }
        if (query) { query2.set('q', query); }
        return apiBase + '/gallery?' + query2.toString();
    }

    function load(append) {
        showAlert('');
        return request('GET', listPath(append ? items.length : 0)).then(function (data) {
            items = append ? items.concat(data.items || []) : (data.items || []);
            total = data.total || 0;
            tools = data.tools || {};
            var usage = data.usage || {};
            root.querySelector('[data-sg-usage]').textContent = usage.count + (usage.count === 1 ? ' file · ' : ' files · ') + megabytes(usage.bytes || 0) + ' of '
                + megabytes(usage.max_bytes || 0) + ' used' + (data.keep_images ? '' : ' · new frames are not kept');
            loading.hidden = true;
            render();
            fillTools();
        }).catch(function (error) {
            loading.hidden = true;
            showAlert(error.message);
        });
    }

    function fillTools() {
        var select = root.querySelector('[data-sg-tool]');
        var chosen = select.value;
        select.textContent = '';
        select.appendChild(new Option('Choose a tool…', ''));
        Object.keys(tools).forEach(function (id) {
            var info = tools[id];
            var option = new Option(info.label + (info.available ? '' : ' (needs a ' + info.provider.replace('+', ' and ') + ' key)'), id);
            option.disabled = !info.available;
            select.appendChild(option);
        });
        select.value = chosen;
        syncTraits();
    }

    // NPC suggestions for Use as portrait and Describe appearance, from the NPC list.
    var npcTimer = null;
    npcInput.addEventListener('input', function () {
        clearTimeout(npcTimer);
        var text = npcInput.value.trim();
        if (text.length < 2) { return; }
        npcTimer = setTimeout(function () {
            request('GET', apiBase + '/npc?limit=15&q=' + encodeURIComponent(text)).then(function (data) {
                npcList.textContent = '';
                (data.items || []).forEach(function (npc) {
                    npcChoices.set(npc.canonical_name, npc.character_id);
                    npcList.appendChild(new Option(npc.canonical_name));
                });
            }).catch(function () {});
        }, 200);
    });

    function chosenNpc() {
        var name = npcInput.value.trim();
        var id = npcChoices.get(name);
        if (!id) {
            status.textContent = 'Pick an NPC from the suggestions first.';
            return null;
        }
        return {id: id, name: name};
    }

    function item() {
        return items[current];
    }

    function setBusy(on) {
        viewer.querySelectorAll('button, select, textarea, input').forEach(function (control) { control.disabled = on; });
        viewer.querySelector('[data-sg-close]').disabled = false;
        if (!on && item()) {
            viewer.querySelector('[data-sg-player]').disabled = isVideo(item()) || !playerId;
            viewer.querySelector('[data-sg-portrait]').disabled = isVideo(item());
            viewer.querySelector('[data-sg-appearance]').disabled = isVideo(item()) || pendingAppearances.has(item().image_id);
            viewer.querySelector('[data-sg-location]').disabled = item().subject_kind !== 'location';
            viewer.querySelector('[data-sg-prev]').disabled = current <= 0;
            viewer.querySelector('[data-sg-next]').disabled = current >= items.length - 1;
            syncTraits();
        }
    }

    function openViewer(index) {
        current = index;
        var it = item();
        var media = viewer.querySelector('[data-sg-media]');
        media.textContent = '';
        if (isVideo(it)) {
            var video = el('video');
            video.src = fileUrl(it);
            video.controls = true;
            video.autoplay = true;
            video.loop = true;
            media.appendChild(video);
        } else {
            var img = el('img');
            img.src = fileUrl(it);
            img.alt = it.description || title(it);
            media.appendChild(img);
        }
        viewer.querySelector('[data-sg-copy-player]').hidden = it.source !== 'player';
        viewer.querySelector('[data-sg-title]').textContent = title(it);
        var meta = [SOURCE_LABELS[it.source] || it.source, when(it.created_at)];
        if (it.width && it.height) { meta.push(it.width + '×' + it.height); }
        meta.push(megabytes(it.bytes));
        if (it.location_name && it.location_name !== title(it)) { meta.push(it.location_name); }
        viewer.querySelector('[data-sg-meta]').textContent = meta.join(' · ');
        viewer.querySelector('[data-sg-description]').value = descriptionDrafts.has(it.image_id)
            ? descriptionDrafts.get(it.image_id) : (it.description || '');
        viewer.querySelector('[data-sg-saved]').textContent = descriptionDrafts.has(it.image_id) ? 'Description not saved.' : '';
        var portraits = viewer.querySelector('[data-sg-portraits]');
        portraits.textContent = (it.portrait_of || []).length ? 'Portrait of ' + it.portrait_of.map(function (npc) { return npc.name; }).join(', ') : '';
        viewer.querySelector('[data-sg-open]').href = fileUrl(it);
        viewer.querySelector('[data-sg-download]').href = fileUrl(it, true);
        status.textContent = it.prompt ? 'Made with: ' + it.prompt : '';
        setBusy(false);
        viewer.querySelector('[data-sg-location]').title = it.subject_kind === 'location'
            ? 'Store this as the description of ' + (it.location_name || 'this place') + ' and lock it'
            : 'Only a place capture knows its location';
        if (!viewer.open) { viewer.showModal(); }
    }

    function replaceItem(updated) {
        var index = updated ? items.findIndex(function (entry) { return entry.image_id === updated.image_id; }) : -1;
        if (index >= 0) {
            var showing = viewer.open && item() && item().image_id === updated.image_id;
            items[index] = updated;
            render();
            if (showing) { openViewer(index); }
        }
    }

    viewer.querySelector('[data-sg-close]').addEventListener('click', function () { viewer.close(); });
    viewer.querySelector('[data-sg-prev]').addEventListener('click', function () { if (current > 0) { openViewer(current - 1); } });
    viewer.querySelector('[data-sg-next]').addEventListener('click', function () { if (current < items.length - 1) { openViewer(current + 1); } });
    viewer.addEventListener('keydown', function (event) {
        if (event.target.matches('textarea, input, select')) { return; }
        if (event.key === 'ArrowLeft' && current > 0) { openViewer(current - 1); }
        if (event.key === 'ArrowRight' && current < items.length - 1) { openViewer(current + 1); }
    });
    viewer.querySelector('[data-sg-media]').addEventListener('click', function () { window.open(fileUrl(item()), '_blank', 'noopener'); });

    viewer.querySelector('[data-sg-description]').addEventListener('input', function (event) {
        if (descriptionDrafts.has(item().image_id)) {
            descriptionDrafts.set(item().image_id, event.target.value);
        }
    });

    viewer.querySelector('[data-sg-save]').addEventListener('click', function () {
        var draft = viewer.querySelector('[data-sg-description]').value;
        var text = draft.trim();
        var imageId = item().image_id;
        setBusy(true);
        request('PATCH', apiBase + '/gallery/' + imageId, {description: text === '' ? null : text}).then(function (data) {
            if (!data.item || data.item.image_id !== imageId) {
                throw new Error('The saved picture was not returned.');
            }
            if (descriptionDrafts.get(imageId) === draft) { descriptionDrafts.delete(imageId); }
            replaceItem(data.item);
            if (viewer.open && item() && item().image_id === imageId) {
                viewer.querySelector('[data-sg-saved]').textContent = descriptionDrafts.has(imageId) ? 'Description not saved.' : 'Saved.';
            }
        }).catch(function (error) {
            if (viewer.open && item() && item().image_id === imageId) {
                status.textContent = error.message;
                setBusy(false);
            } else {
                showAlert('Could not save the picture description: ' + error.message);
            }
        });
    });

    viewer.querySelector('[data-sg-copy-player]').addEventListener('click', function () {
        var picture = item();
        if (!picture || picture.source !== 'player') return;
        setBusy(true);
        request('POST', apiBase + '/gallery/player/' + picture.playthrough_id, {action: 'copy', image_id: picture.image_id})
            .then(function () { status.textContent = 'Permanent copy saved to Uploads.'; })
            .catch(function (error) { status.textContent = error.message; })
            .finally(function () { setBusy(false); });
    });
    var playerId = root.dataset.playthrough;
    if (!/^[a-f0-9-]{36}$/.test(playerId)) {
        playerId = '';
        request('GET', apiBase + '/playthrough?limit=1&filter[active]=true').then(function (result) {
            playerId = result.items[0] && result.items[0].playthrough_id || '';
            if (playerId && item()) viewer.querySelector('[data-sg-player]').disabled = isVideo(item());
        }).catch(function () { viewer.querySelector('[data-sg-player]').disabled = true; });
    }
    viewer.querySelector('[data-sg-player]').addEventListener('click', function () {
        if (!playerId || isVideo(item())) return;
        var selected = item().image_id;
        request('GET', apiBase + '/gallery/player/' + playerId).then(function (profile) {
            if (!window.confirm('Use this picture for ' + (profile.character_name || 'this player') + '? Automatic updates will keep this choice.')) return;
            return request('POST', apiBase + '/gallery/player/' + playerId, {action: 'choose', image_id: selected}).then(function () {
                status.textContent = 'Player portrait selected.';
            });
        }).catch(function (error) { status.textContent = error.message; });
    });
    viewer.querySelector('[data-sg-portrait]').addEventListener('click', function () {
        var npc = chosenNpc();
        if (!npc) { return; }
        setBusy(true);
        request('PUT', apiBase + '/gallery/' + item().image_id + '/portrait', {character_id: npc.id}).then(function () {
            return load(false);
        }).then(function () {
            status.textContent = 'This is now ' + npc.name + '’s portrait.';
        }).catch(function (error) { status.textContent = error.message; setBusy(false); });
    });

    viewer.querySelector('[data-sg-appearance]').addEventListener('click', function () {
        var npc = chosenNpc();
        if (!npc) { return; }
        var imageId = item().image_id;
        if (pendingAppearances.has(imageId)) { return; }
        if (!window.confirm('Describe ' + npc.name + ' with their vision connector and replace their appearance text? '
            + 'The result also replaces the picture description in this editor; use Save to keep it.')) { return; }
        var previousDescription = viewer.querySelector('[data-sg-description]').value;
        pendingAppearances.add(imageId);
        setBusy(true);
        status.textContent = 'Describing…';
        request('POST', apiBase + '/gallery/' + imageId + '/appearance', {character_id: npc.id}).then(function (data) {
            if (typeof data.text !== 'string' || !data.text.trim()) {
                throw new Error('The appearance response did not contain a description.');
            }
            var showing = viewer.open && item() && item().image_id === imageId;
            if (!showing) {
                descriptionDrafts.set(imageId, data.text);
                showAlert('Appearance saved for ' + npc.name + '. Open the picture and save its generated description.');
            } else if (viewer.querySelector('[data-sg-description]').value === previousDescription) {
                descriptionDrafts.set(imageId, data.text);
                viewer.querySelector('[data-sg-description]').value = data.text;
                viewer.querySelector('[data-sg-saved]').textContent = 'Description not saved.';
                status.textContent = 'Appearance of ' + data.name + ' saved. Save the description to keep it on this picture.';
            } else {
                status.textContent = 'Appearance of ' + data.name + ' saved. Your description changed while waiting and was kept. Generated text: ' + data.text;
            }
        }).catch(function (error) {
            if (viewer.open && item() && item().image_id === imageId) {
                status.textContent = error.message;
            } else {
                showAlert('Appearance for ' + npc.name + ': ' + error.message);
            }
        }).finally(function () {
            pendingAppearances.delete(imageId);
            if (viewer.open && item() && item().image_id === imageId) { setBusy(false); }
        });
    });

    viewer.querySelector('[data-sg-location]').addEventListener('click', function () {
        var it = item();
        if (!window.confirm('Store this as the description of ' + (it.location_name || 'this place') + ' and lock it? Prompts in every playthrough show it.')) { return; }
        setBusy(true);
        request('POST', apiBase + '/gallery/' + it.image_id + '/location-look', {locked: true}).then(function (data) {
            status.textContent = 'Stored and locked as the description of ' + (data.location || 'this place') + '. See the Descriptions tab.';
            setBusy(false);
        }).catch(function (error) { status.textContent = error.message; setBusy(false); });
    });

    viewer.querySelector('[data-sg-tool]').addEventListener('change', syncTraits);

    viewer.querySelector('[data-sg-run]').addEventListener('click', function () {
        var tool = viewer.querySelector('[data-sg-tool]').value;
        if (!tool || !tools[tool]) { status.textContent = 'Choose a tool first.'; return; }
        var info = tools[tool];
        var readTraits = info.makes === 'image' && traitsBox.checked && !traitsBox.disabled;
        var notice = info.provider === 'comfyui'
            ? ' sends this picture to ComfyUI on the server at localhost:8188.'
            : ' sends this picture to ' + info.provider.replace('+', ' and ') + ' and is billed to your key.';
        if (!window.confirm(info.label + notice
            + (readTraits ? ' Its distinctive traits are read first with your vision connector (one more call).' : '')
            + ' The result is added to the gallery. Continue?')) { return; }
        var hint = window.prompt('Anything to add for the tool? (optional)', '');
        if (hint === null) { return; }
        setBusy(true);
        status.textContent = (readTraits ? 'Reading traits, then running ' : 'Running ') + info.label + '… this can take a few minutes.';
        request('POST', apiBase + '/gallery/' + item().image_id + '/tools/' + tool, {hint: hint, traits: readTraits}).then(function (data) {
            return load(false).then(function () {
                var index = items.findIndex(function (it) { return it.image_id === data.item.image_id; });
                if (index >= 0) { openViewer(index); }
                status.textContent = 'Done: the result was added to the gallery.'
                    + (readTraits ? (data.traits ? ' Traits kept: ' + data.traits : ' No distinctive traits were found.') : '');
            });
        }).catch(function (error) { status.textContent = error.message; setBusy(false); });
    });

    viewer.querySelector('[data-sg-delete]').addEventListener('click', function () {
        var it = item();
        var users = (it.portrait_of || []).map(function (npc) { return npc.name; });
        if (!window.confirm('Delete this ' + (isVideo(it) ? 'video' : 'picture') + ' for good? There is no recycle bin.'
            + (users.length ? ' It is the portrait of ' + users.join(', ') + '; they show their race art again.' : ''))) { return; }
        setBusy(true);
        request('DELETE', apiBase + '/gallery/' + it.image_id).then(function () {
            descriptionDrafts.delete(it.image_id);
            viewer.close();
            return load(false);
        }).catch(function (error) { status.textContent = error.message; setBusy(false); });
    });

    // The portrait picker opened from an NPC: one click makes the picture that NPC's portrait.
    function choosePortrait(it) {
        if (isVideo(it)) { showAlert('A video cannot be a portrait.'); return; }
        request('PUT', apiBase + '/gallery/' + it.image_id + '/portrait', {character_id: Number(pickFor)}).then(function () {
            var banner = root.querySelector('[data-sg-picker]');
            banner.textContent = 'Portrait set for ' + (pickName || 'the NPC') + '. ';
            var back = el('a', null, 'Back to the NPC');
            back.href = root.dataset.uiBase + '/configuration?tab=npc#entity/npc/' + encodeURIComponent(pickFor);
            banner.appendChild(back);
            pickFor = null;
            return load(false);
        }).catch(function (error) { showAlert(error.message); });
    }
    if (pickFor) {
        var banner = root.querySelector('[data-sg-picker]');
        banner.hidden = false;
        banner.textContent = 'Choose a picture to be the portrait of ' + (pickName || 'this NPC') + '.';
    }

    // Uploads: a picture the server accepts as it is goes unchanged; any other, or one above 7 MB, becomes a JPEG here.
    function toUploadable(file) {
        if (['image/jpeg', 'image/png', 'image/webp'].indexOf(file.type) !== -1 && file.size <= UPLOAD_MAX) {
            return Promise.resolve(file);
        }
        return createImageBitmap(file).then(function (bitmap) {
            var scale = Math.min(1, 4096 / Math.max(bitmap.width, bitmap.height));
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(bitmap.width * scale);
            canvas.height = Math.round(bitmap.height * scale);
            canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            var tryQuality = function (quality) {
                return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', quality); }).then(function (blob) {
                    if (blob && blob.size <= UPLOAD_MAX) { return blob; }
                    if (quality > 0.5) { return tryQuality(quality - 0.15); }
                    throw new Error(file.name + ' is too large even as a JPEG.');
                });
            };
            return tryQuality(0.9);
        });
    }
    root.querySelector('[data-sg-upload]').addEventListener('change', function (event) {
        var files = Array.from(event.target.files || []);
        event.target.value = '';
        var chain = Promise.resolve();
        files.forEach(function (file) {
            chain = chain.then(function () {
                showAlert('Uploading ' + file.name + '…');
                return toUploadable(file).then(function (blob) {
                    return request('POST', apiBase + '/gallery', null, blob);
                });
            });
        });
        chain.then(function () { showAlert(''); return load(false); }).catch(function (error) { showAlert(error.message); load(false); });
    });

    root.querySelectorAll('[data-sg-source]').forEach(function (button) {
        button.addEventListener('click', function () {
            source = button.dataset.sgSource;
            root.querySelectorAll('[data-sg-source]').forEach(function (other) {
                other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
            });
            load(false);
        });
    });
    var searchTimer = null;
    root.querySelector('[data-sg-search]').addEventListener('input', function (event) {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { query = event.target.value.trim(); load(false); }, 250);
    });
    more.addEventListener('click', function () { load(true); });

    load(false);
}());
