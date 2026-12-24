// The master menu owns focus, the loaded game and the native HTTP bridge.
window.ChimCharacterCreator = (() => {
    const host = document.getElementById('creator-editor');
    const list = document.getElementById('creator-list');
    const message = document.getElementById('creator-message');
    const panel = document.getElementById('creator-panel');
    const popup = document.getElementById('creator-options');
    const scrollPanel = panel.closest('.modal-content');
    let owner = null, active = -1, prefix = '', lastTyped = 0, openedAt = 0;

    function closeOptions() {
        if (!owner) return;
        owner.removeAttribute('aria-expanded');
        owner.removeAttribute('aria-controls');
        owner.removeAttribute('aria-activedescendant');
        owner = null;
        popup.hidden = true;
        popup.textContent = '';
    }

    // Keep keyboard navigation separate from the saved selection until the player confirms.
    function highlight(index) {
        const row = popup.children[index];
        if (!row) return;
        popup.children[active]?.classList.remove('active');
        active = index;
        row.classList.add('active');
        owner.setAttribute('aria-activedescendant',row.id);
        if (row.offsetTop < popup.scrollTop) popup.scrollTop = row.offsetTop;
        else if (row.offsetTop + row.offsetHeight > popup.scrollTop + popup.clientHeight) {
            popup.scrollTop = row.offsetTop + row.offsetHeight - popup.clientHeight;
        }
    }

    function selectOption(index) {
        const control = owner;
        closeOptions();
        if (control.matches(':disabled') || index === control.selectedIndex) return;
        control.selectedIndex = index;
        control.dispatchEvent(new Event('input',{bubbles:true}));
        control.dispatchEvent(new Event('change',{bubbles:true}));
    }

    // Render the open list in the game view so both UI hosts use the selected theme.
    function openOptions(control) {
        if (!control.options.length || control.matches(':disabled')) return;
        control.focus();
        owner = control;
        active = -1;
        prefix = '';
        const rect = control.getBoundingClientRect();
        openedAt = scrollPanel.scrollTop;
        const bounds = scrollPanel.getBoundingClientRect();
        const above = rect.top - Math.max(0,bounds.top);
        const below = Math.min(window.innerHeight,bounds.bottom) - rect.bottom;
        const width = Math.min(window.innerWidth - 24,Math.max(rect.width,220));
        popup.style.width = width+'px';
        popup.style.left = Math.max(12,Math.min(rect.left,window.innerWidth - width - 12))+'px';
        popup.style.maxHeight = Math.max(48,Math.min(400,Math.max(above,below) - 10))+'px';
        popup.style.textTransform = getComputedStyle(control).textTransform;
        popup.setAttribute('aria-label',control.getAttribute('aria-label') || control.parentNode.firstChild.textContent);
        const rows = document.createDocumentFragment();
        for (const option of control.options) {
            const row = document.createElement('div');
            row.id = 'creator-option-'+option.index;
            row.dataset.index = option.index;
            row.setAttribute('role','option');
            row.setAttribute('aria-selected',String(option.selected));
            row.textContent = option.text;
            if (option.title) row.title = option.title;
            rows.appendChild(row);
        }
        popup.appendChild(rows);
        popup.hidden = false;
        const upwards = below < popup.offsetHeight + 10 && above > below;
        popup.style.top = upwards ? 'auto' : rect.bottom + 5+'px';
        popup.style.bottom = upwards ? window.innerHeight - rect.top + 5+'px' : 'auto';
        popup.scrollTop = 0;
        control.setAttribute('aria-expanded','true');
        control.setAttribute('aria-controls',popup.id);
        highlight(Math.max(0,control.selectedIndex));
    }

    document.addEventListener('mousedown',event => {
        if (popup.contains(event.target)) {
            event.preventDefault();
            return;
        }
        const same = event.target === owner;
        closeOptions();
        if (event.button !== 0 || !panel.contains(event.target) || event.target.tagName !== 'SELECT') return;
        event.preventDefault();
        if (!same) openOptions(event.target);
    });
    popup.onmousemove = event => {
        if (owner && event.target.parentNode === popup) highlight(Number(event.target.dataset.index));
    };
    popup.onclick = event => {
        if (owner && event.target.parentNode === popup) selectOption(Number(event.target.dataset.index));
    };
    panel.addEventListener('focusout',event => { if (owner === event.target) closeOptions(); });
    scrollPanel.addEventListener('scroll',() => {
        if (owner && scrollPanel.scrollTop !== openedAt) closeOptions();
    });
    window.addEventListener('resize',closeOptions);
    window.addEventListener('blur',closeOptions);
    panel.addEventListener('keydown',event => {
        if (event.target.tagName !== 'SELECT') return;
        const key = event.keyCode === 27 ? 'Escape' : event.key;
        if (!owner) {
            if (key === 'Enter' || key === ' ' || key === 'F4' || (event.altKey && key === 'ArrowDown')) {
                event.preventDefault();
                openOptions(event.target);
            }
            return;
        }
        if (key === 'Tab') { closeOptions(); return; }
        event.stopPropagation();
        event.preventDefault();
        const last = owner.options.length - 1;
        if (key === 'Escape' || key === 'F4') closeOptions();
        else if (key === 'Enter' || key === ' ') selectOption(active);
        else if (key === 'Home') highlight(0);
        else if (key === 'End') highlight(last);
        else if (key === 'ArrowUp' || key === 'PageUp') highlight(Math.max(0,active - (key === 'ArrowUp' ? 1 : 8)));
        else if (key === 'ArrowDown' || key === 'PageDown') highlight(Math.min(last,active + (key === 'ArrowDown' ? 1 : 8)));
        else if (key && key.length === 1 && !event.ctrlKey && !event.metaKey) {
            const now = Date.now();
            prefix = (now - lastTyped < 750 ? prefix : '') + key.toLowerCase();
            lastTyped = now;
            // Typing an ID also finds an option whose ID is only in its tooltip.
            highlight(Array.from(owner.options).findIndex(option => option.text.toLowerCase().startsWith(prefix) || option.title.toLowerCase().startsWith(prefix)));
        }
    });

    // Keep the enlarged model outside the scrolling menu and return focus to its trigger.
    const viewer = document.getElementById('creator-zoom');
    const dismiss = viewer.querySelector('button');
    let zoomTrigger;
    function closePreview() {
        viewer.hidden = true;
        viewer.querySelector('.cc-model')?.remove();
        zoomTrigger?.focus({preventScroll:true});
        zoomTrigger = null;
    }
    dismiss.onclick = closePreview;
    // Keep keyboard events inside the preview when the player clicks its title or padding.
    viewer.onmousedown = event => { if (event.target !== dismiss) event.preventDefault(); };
    viewer.onclick = event => {
        if (event.target === viewer || event.target.closest('.cc-model')) closePreview();
    };
    viewer.onkeydown = event => {
        if (event.key === 'Tab') event.preventDefault();
        if (event.key === 'Escape' || event.keyCode === 27) {
            event.preventDefault();
            event.stopPropagation();
            closePreview();
        }
    };

    const requests = new Map();
    let opening = '', sequence = 0, selected = '', dirtyForm, discard = false;
    const request = (operation,payload = {}) => new Promise((resolve,reject) => {
        if (!opening || typeof window.chimMasterMenuCommand !== 'function') {
            reject(new Error('Open this menu in a loaded game.'));
            return;
        }
        const key = String(++sequence);
        const data = JSON.stringify({action:'creator',opening,sequence:key,operation,payload});
        if (data.length > 655360 || encodeURIComponent(data).replace(/%[0-9A-F]{2}/g,'x').length > 655360) {
            reject(new Error('The imported character is too large.'));
            return;
        }
        const timer = setTimeout(() => {
            requests.delete(key);
            reject(new Error('No reply from CHIM. Check saved characters before retrying.'));
        },operation === 'generate' ? 115000 : 20000);
        requests.set(key,{resolve,reject,timer});
        try { window.chimMasterMenuCommand(data); }
        catch {
            requests.delete(key);
            clearTimeout(timer);
            reject(new Error('CHIM could not send the request.'));
        }
    });
    window.chimCreatorReply = json => {
        let reply;
        try { reply = JSON.parse(json); } catch { return; }
        const pending = requests.get(reply.sequence);
        if (!pending || reply.opening !== opening) return;
        clearTimeout(pending.timer);
        requests.delete(reply.sequence);
        if (reply.status === 200 && reply.body) pending.resolve(reply.body);
        else pending.reject(new Error(reply.body?.error || 'CHIM is unavailable. Check your server connection.'));
    };
    // Phantasm pictures: worn outfit stills kept for this opening, and one full-body picture of a placed character.
    const phantasm = () => window.chimCreatorPhantasm || {};
    const stills = new Map(), stillWaiters = new Map();
    let figureShown = null;
    const preview = (op,data = {}) => {
        if (!opening || typeof window.chimMasterMenuCommand !== 'function') return;
        try { window.chimMasterMenuCommand(JSON.stringify({action:'creatorPreview',opening,op,...data})); } catch {}
    };
    // Resolves with a picture of the outfit's main piece as worn, or '' to keep the static artwork.
    function wornStill(outfit,pieces,sex) {
        const key = outfit+'|'+sex;
        if (stills.has(key)) return Promise.resolve(stills.get(key));
        return new Promise(resolve => {
            if (!stillWaiters.has(key)) {
                stillWaiters.set(key,[]);
                preview('still',{outfit,pieces,sex});
            }
            stillWaiters.get(key).push(resolve);
        });
    }
    window.chimCreatorStill = json => {
        let reply;
        try { reply = JSON.parse(json); } catch { return; }
        const key = reply.outfit+'|'+reply.sex;
        const url = typeof reply.url === 'string' && reply.url.startsWith('data:image/jpeg;base64,') ? reply.url : '';
        // A missing picture is asked again on the next draw; the plugin remembers the armours that never draw.
        if (url) stills.set(key,url);
        for (const resolve of stillWaiters.get(key) || []) resolve(url);
        stillWaiters.delete(key);
    };
    window.chimCreatorFigure = json => {
        let reply;
        try { reply = JSON.parse(json); } catch { return; }
        figureShown?.(reply);
    };
    const mayLeave = () => {
        if (!dirtyForm?.() || discard) return true;
        discard = true;
        message.textContent = 'Unsaved changes. Press again to discard them.';
        return false;
    };
    const close = () => {
        closePreview();
        closeOptions();
        figureShown = null;
        stills.clear();
        stillWaiters.clear();
        opening = '';
        for (const pending of requests.values()) {
            clearTimeout(pending.timer);
            pending.reject(new Error('Menu closed.'));
        }
        requests.clear();
        host.textContent = '';
        dirtyForm = null;
    };
    function choose(id,documentData = {},advanced = false) {
        message.textContent = '';
        selected = list.value = String(id || '');
        discard = false;
        figureShown = null;
        dirtyForm = mount(host,Number(selected),documentData,advanced);
        host.closest('.modal-content').scrollTop = 0;
    }
    function open(token) {
        close();
        opening = token;
        replaceContents(list,new Option('New Character',''));
        choose(0);
        request('list').then(({profiles}) => {
            for (const row of profiles) {
                if (!Array.from(list.options).some(option => option.value === String(row.character_id))) {
                    const option = new Option(row.canonical_name,row.character_id);
                    option.title = '#'+row.character_id;
                    list.add(option);
                }
            }
        }).catch(error => { if (opening === token) message.textContent = error.message; });
    }
    list.onchange = () => {
        if (mayLeave()) choose(list.value);
        else list.value = selected;
    };
    host.addEventListener('input',() => { discard = false; message.textContent = ''; });
    const suggestions = [
        [/chef|cook/,'01BC5E'], [/smith|armorer/,'057C4C'], [/miner/,'09595B'], [/barkeep|innkeeper|tavern/,'05FB81'],
        [/merchant|trader|vendor/,'045C34'], [/noble|bard|steward/,'09D5E0'], [/jarl/,'06DEB9'], [/beggar/,'028B60'],
        [/monk|priest|healer/,'0C2A5A'], [/mage|wizard|sorcerer|alchemist/,'0B7A3E'], [/thief|rogue/,'057A34'],
        [/hunter|scout|ranger/,'057A2D'], [/guard|warrior|soldier|mercenary/,'0B1FAF'], [/farmer|laborer/,'01DC10']
    ];
    const pick = list => list[Math.floor(Math.random() * list.length)];
    const button = (label, action) => {
        const node = document.createElement('button');
        node.type = 'button';
        node.className = 'secondary';
        node.textContent = label;
        node.onclick = action;
        return node;
    };
    // Some embedded WebKit builds predate Element.replaceChildren.
    function replaceContents(element,...nodes) {
        element.textContent = '';
        element.append(...nodes);
    }
    // An optional third value is the option's tooltip, such as an ID kept out of the visible label.
    const options = (select, pairs) => replaceContents(select,...pairs.map(([id,label,tip]) => {
        const option = new Option(label,id);
        if (tip) option.title = tip;
        return option;
    }));
    const slotNames = ['Head','Hair','Body','Hands','Forearms','Amulet','Ring','Feet','Calves','Shield','Tail','Long Hair','Circlet','Ears'];
    const slots = mask => slotNames.filter((_,i) => mask & (1 << i)).join(', ');
    const slotCount = mask => slotNames.filter((_,i) => mask & (1 << i)).length;
    const state = id => request('state',{id});

    function mount(panel,id,imported,advanced) {
        panel.innerHTML = '<div class="char-create"><p role="status"></p><fieldset hidden></fieldset><div class="cc-actions"></div></div>';
        // The action row follows Placement, the last field, so Save sits after everything it saves.
        const root = panel.firstChild, status = root.firstChild, fields = root.children[1], actions = root.lastChild;
        const get = name => fields.querySelector('[data-'+name+']');
        const identity = document.createElement('div');
        identity.className = 'cc-identity';
        root.insertBefore(identity,status);
        const inputs = {};
        const review = document.createElement('section');
        review.className = 'cc-review';
        review.hidden = true;
        root.insertBefore(review,status);
        const tools = document.createElement('div');
        tools.className = 'cc-generator';
        tools.innerHTML = '<div class="cc-mode"><button type="button" aria-pressed="true">Basic</button><button type="button" aria-pressed="false">Advanced</button></div>'+
            '<div class="cc-idea"><label>Describe Your Character<textarea rows="3" maxlength="1500" placeholder="A retired Imperial courier who runs a Riften inn and still delivers letters in secret..."></textarea></label>'+
            '<small>Leave blank for a random character.</small></div>'+
            '<details class="cc-advanced"><summary>Regenerate with AI</summary>'+
            '<div class="cc-sections"><span>Regenerate</span></div><div class="cc-locks"></div></details>';
        root.insertBefore(tools,identity);
        const idea = tools.querySelector('textarea'), modes = tools.querySelectorAll('.cc-mode button');
        const locks = tools.querySelector('.cc-locks');
        const lockNames = {npc_name:'Name',occupation:'Occupation',npc_static_bio:'Backstory',personality:'Personality',
            speechstyle:'Speech Style',goal:'Current Goal',race:'Race',sex:'Sex',face:'Face And Race/Sex',voiceid:'Voice',
            outfit:'Outfit',inventory:'Carried Items',disposition:'Disposition',location:'Starting Location'};
        for (const [key,label] of Object.entries(lockNames)) {
            const wrap = document.createElement('label'), box = document.createElement('input');
            box.type = 'checkbox';
            box.value = key;
            wrap.append(box,' '+label);
            locks.append(wrap);
        }
        const edit = button('Edit Character',() => {
            openAdvanced();
            inputs.npc_name.focus();
        });
        // Basic only presents a prompt and a read-only view of the same draft edited in Advanced.
        function showReview() {
            review.hidden = !inputs.npc_name?.value.trim();
            if (review.hidden) return;
            const [race,sex,faceName] = catalog.faces[recipe.face] || ['Missing Face',''];
            const outfit = get('outfit').value;
            const bio = document.createElement('div');
            const add = (tag,text) => {
                if (!text) return;
                const node = document.createElement(tag);
                node.textContent = text;
                bio.append(node);
            };
            const heading = document.createElement('div');
            heading.className = 'cc-review-heading';
            const name = document.createElement('h3');
            name.textContent = inputs.npc_name.value;
            heading.append(name,edit);
            bio.append(heading);
            add('strong',[race,sex,recipe.face.includes(':') && faceName,inputs.occupation.value].filter(Boolean).join(' · '));
            add('p',inputs.npc_static_bio.value);
            add('p',inputs.personality.value);
            if (inputs.goal.value) add('p',inputs.goal.value);
            const face = portrait(recipe.face,race+' portrait');
            const clothing = document.createElement('div');
            clothing.className = 'cc-current';
            clothing.textContent = catalog.outfits[outfit]?.[0] || 'Custom Outfit';
            if (outfit) clothing.prepend(outfitPreview(outfit));
            replaceContents(review,face,bio,clothing);
        }
        const setMode = advanced => {
            root.classList.toggle('cc-basic',!advanced);
            list.hidden = !advanced && !id;
            if (!advanced) showReview();
            if (advanced) review.hidden = true;
            modes[0].setAttribute('aria-pressed',String(!advanced));
            modes[1].setAttribute('aria-pressed',String(advanced));
        };
        modes[0].onclick = () => {
            setMode(false);
            status.textContent = review.hidden ? '' : 'Review your draft or generate another character.';
            update();
        };
        function openAdvanced() {
            setMode(true);
            status.textContent = changed ? 'Unsaved changes. Press Save to keep them.' : '';
            update();
            if (!serial) search().catch(report);
        }
        modes[1].onclick = openAdvanced;
        setMode(advanced || !!id || !!imported.export_version);
        tools.hidden = !!id;
        const generate = button('Generate Random',() => generateDraft('all'));
        tools.querySelector('.cc-idea').append(generate);
        idea.oninput = () => { generate.textContent = idea.value.trim() ? 'Generate Character' : 'Generate Random'; };
        for (const section of ['biography','appearance','equipment']) {
            tools.querySelector('.cc-sections').append(button(section,() => generateDraft(section)));
        }
        let applyDraft, goalEdited = false;
        // No profile is written until Save. Ignore replies belonging to a discarded form.
        function generateDraft(section) {
            run(async () => {
                status.textContent = 'Generating character...';
                const values = {};
                for (const [key,input] of Object.entries(inputs)) values[key] = input.value;
                const result = await request('generate',{section,prompt:idea.value.trim(),fields:values,creation:recipe,
                    locks:Array.from(locks.querySelectorAll(':checked'),box => box.value)});
                if (!root.isConnected) return;
                await fill(result.creation.items.map(row => row.id));
                if (!root.isConnected) return;
                applyDraft(result);
                if (root.classList.contains('cc-basic')) showReview();
                status.textContent = 'Draft ready. Review before saving.';
            });
        }
        let saved, catalog, recipe, pending = false, changed = false, serial = 0;
        const details = Object.create(null), descriptions = Object.create(null);
        let replacing = null;
        const missingItems = () => recipe?.items.filter(row => !details[row.id]) || [];
        const warning = document.createElement('div');
        warning.className = 'cc-missing';
        warning.setAttribute('role','alert');
        warning.hidden = true;
        root.insertBefore(warning,actions);
        // A placed character of this game gets one full-body picture from Phantasm on CHIM's star field. It is taken
        // again on Spawn and on Reload Saved, so it shows the current look.
        const figure = document.createElement('section');
        figure.className = 'cc-figure';
        figure.hidden = true;
        figure.innerHTML = '<div class="cc-figure-frame"><img alt=""></div><small role="status"></small>';
        root.insertBefore(figure,fields);
        const figureImage = figure.querySelector('img'), figureNote = figure.lastChild;
        // Right after Spawn the actor may not be drawable yet; these answers are asked again a few times.
        const retryReasons = ['not-loaded','not-drawn','busy','timed-out','missing','cancelled'];
        function showFigure(attempt = 0) {
            if (!phantasm().figures || !saved?.confirmed || typeof saved.rid !== 'string' || !root.isConnected) return;
            const rid = saved.rid, name = saved.name;
            figure.hidden = false;
            figureImage.alt = 'Full-body picture of '+name;
            if (!figureImage.getAttribute('src')) figureImage.style.visibility = 'hidden';
            figureNote.textContent = 'Drawing '+name+'...';
            figureShown = reply => {
                if (!root.isConnected || reply.rid !== rid) return;
                figureShown = null;
                const url = typeof reply.url === 'string' && reply.url.startsWith('data:image/jpeg;base64,') ? reply.url : '';
                if (url) {
                    figureImage.src = url;
                    figureImage.style.visibility = 'visible';
                    figureNote.textContent = '';
                } else if (attempt < 3 && retryReasons.includes(reply.reason)) {
                    setTimeout(() => showFigure(attempt + 1),1500);
                } else {
                    figureNote.textContent = 'No preview for '+name+'. Press Reload Saved to try again.';
                }
            };
            preview('figure',{rid});
        }
        const report = error => { status.textContent = error.message || 'Could not load the creator.'; };
        const update = () => {
            const missing = missingItems();
            const missingFace = recipe && catalog && !catalog.faces[recipe.face];
            const variants = recipe && catalog && catalog.faces[recipe.face]?.[6];
            const unsupported = variants && !variants[recipe.protection];
            const blocked = missing.length > 0 || missingFace || unsupported;
            warning.hidden = !blocked;
            if (missing.length) {
                const plugins = [...new Set(missing.map(row => row.id.split(':')[0]))];
                warning.textContent = 'Unavailable items from '+plugins.join(', ')+'. Restore the plugin and asset pack, then reopen Create Character.'+
                    (saved?.locked ? ' This placement is locked.' : ' Or replace or remove the missing items in Advanced before saving.');
            }
            if (unsupported) warning.textContent = 'Restore the original face pack or choose a supported protection level.';
            if (missingFace) {
                warning.textContent = saved?.locked ? 'This face is unavailable. Restore its pack. This placement is locked.' : 'This face is unavailable. Restore its pack or pick another face in Advanced.';
            }
            fields.disabled = pending || !!saved?.locked;
            const basic = root.classList.contains('cc-basic');
            actions.hidden = (basic && review.hidden) || !!(saved?.linked && !saved.locked);
            reload.hidden = basic;
            edit.hidden = !!id;
            edit.disabled = pending || !applyDraft;
            for (const control of tools.querySelectorAll('input,textarea,button')) control.disabled = pending || blocked || !applyDraft;
            saveSpawn.disabled = blocked || pending || !recipe || !!saved?.locked;
            saveSpawn.hidden = !!id;
            for (const input of identity.querySelectorAll('input,textarea,button')) input.disabled = pending;
            if (root.isConnected) list.disabled = pending;
            save.hidden = basic && !!id;
            save.disabled = blocked || pending || !recipe || (id > 0 && !changed && !!saved?.recipe) || !!saved?.locked;
            reload.disabled = pending;
            spawn.hidden = !id;
            spawn.disabled = blocked || !id || pending || !saved?.session || changed || !saved?.recipe || saved.confirmed;
            spawn.textContent = saved?.confirmed ? 'In Game' : saved?.locked ? 'Retry Spawn' : 'Spawn Character';
        };
        locks.onchange = () => update();
        const dirty = () => { discard = false; changed = true; status.textContent = 'Unsaved changes. Press Save to keep them.'; update(); };
        const fill = async (ids,allowMissing = false) => {
            const missing = ids.filter(key => !details[key]);
            if (missing.length) {
                const data = await request('pieces',{ids:missing});
                Object.assign(details,data.items);
                Object.assign(descriptions,data.descriptions);
            }
            const absent = ids.find(key => !details[key]);
            if (absent && !allowMissing) throw new Error('An item from '+absent.split(':')[0]+' is missing. Restore its pack and plugin, then reopen Create Character.');
        };
        // Text choices stay usable even when an asset is missing.
        function unavailable() {
            const message = document.createElement('small');
            message.textContent = 'Preview unavailable';
            return message;
        }
        function portrait(key,label) {
            const image = document.createElement('img');
            image.alt = label;
            image.onerror = () => image.replaceWith(unavailable());
            if (key.includes(':')) {
                const face = catalog.faces[key];
                if (!face || !/^[A-Za-z0-9_-]{1,48}$/.test(face[4]) || !/^[A-Za-z0-9_-]{1,48}\.png$/.test(face[5])) return unavailable();
                image.src = 'creator/packs/'+face[4]+'/'+face[5];
            } else {
                image.src = 'creator/face-'+key+'.png';
            }
            return image;
        }
        // A picture of pieces as worn by the face's sex, drawn by Phantasm. Without one it shows fallback() instead.
        function wornPreview(label,outfit,pieces,card,fallback) {
            const sex = catalog.faces[recipe.face][1] === 'Female' ? 'female' : 'male';
            const preview = document.createElement('span');
            preview.className = 'cc-outfit';
            const frame = document.createElement('span');
            frame.className = 'cc-model';
            frame.setAttribute('role','img');
            frame.setAttribute('aria-label',label+', worn by a '+(sex === 'female' ? 'woman' : 'man'));
            const image = document.createElement('img');
            image.alt = '';
            image.className = 'cc-worn';
            frame.append(image);
            const zoom = button('',() => {
                zoomTrigger = zoom;
                document.getElementById('creator-zoom-title').textContent = label;
                viewer.querySelector('.cc-zoom-panel').append(frame.cloneNode(true));
                viewer.hidden = false;
                dismiss.focus();
            });
            zoom.className = 'cc-enlarge';
            zoom.title = 'Enlarge outfit preview';
            zoom.setAttribute('aria-label','Enlarge '+frame.getAttribute('aria-label'));
            zoom.setAttribute('aria-haspopup','dialog');
            zoom.hidden = true;
            if (card) card.prepend(frame);
            preview.append(card || frame,zoom);
            wornStill(outfit,pieces,sex).then(url => {
                if (!preview.isConnected) return;
                if (!url) {
                    frame.remove();
                    preview.replaceWith(fallback());
                    return;
                }
                image.onload = () => {
                    frame.classList.add('cc-ready');
                    zoom.hidden = false;
                };
                image.src = url;
            });
            return preview;
        }
        // With Phantasm every preset shows its main piece as worn, mod outfits included.
        function outfitPreview(key,card) {
            if (!phantasm().stills || !catalog.faces[recipe.face]) return staticOutfitPreview(key,card);
            const [label,items] = catalog.outfits[key];
            return wornPreview(label,key,items,card,() => staticOutfitPreview(key,card));
        }
        // Compose only visible presets. The offline renderer clips each head against the outfit.
        function staticOutfitPreview(key,card) {
            const custom = key.includes(':');
            const [label,items,,file] = catalog.outfits[key];
            const face = catalog.faces[recipe.face];
            if (!face) return card || unavailable();
            const [race,sex,preset] = face;
            // A portrait is not an outfit head sheet. Label the matching vanilla mannequin explicitly.
            const reference = recipe.face.includes(':');
            const portraitStem = reference && /^[A-Za-z0-9_-]{1,48}$/.test(face[4]) &&
                /^([A-Za-z0-9_-]{1,41})-layers\.png$/.exec(face[5]);
            const headKey = reference ? Object.keys(catalog.faces).find(id => !id.includes(':') &&
                catalog.faces[id][0] === race && catalog.faces[id][1] === sex && catalog.faces[id][2] === 1) : recipe.face;
            const type = sex.toLowerCase();
            const assets = window.ChimCreatorPreviews;
            const outfit = assets?.outfits[type+'-'+key];
            const heads = assets?.heads[headKey];
            const pack = custom && /^([A-Za-z0-9_-]{1,48}):[A-Za-z0-9_-]{1,48}$/.exec(key);
            const imageName = pack && typeof file === 'string' && /^([A-Za-z0-9_-]{1,48})\.(png|layers)$/.exec(file);
            const layered = imageName && imageName[2] === 'layers';
            const fallback = () => {
                if (!custom) return unavailable();
                const pieces = document.createElement('small');
                pieces.textContent = items.map(id => details[id]?.[0] || catalog.pieceNames?.[id] || id).join(' · ');
                return pieces;
            };
            if (custom ? !imageName : !outfit || !heads) {
                const note = fallback();
                if (card) card.append(note);
                return card || note;
            }

            const preview = document.createElement('span');
            preview.className = 'cc-outfit';
            const frame = document.createElement('span');
            frame.className = 'cc-model';
            frame.setAttribute('role','img');
            frame.setAttribute('aria-label',custom && !layered ? label+' reference' : race+' '+sex+', preset '+preset+', '+label);
            // Gallery cards still equip on click. Their separate magnifier only previews.
            let usingReference = reference;
            const zoom = button('',() => {
                zoomTrigger = zoom;
                document.getElementById('creator-zoom-title').textContent = label+(usingReference ? ' · Outfit reference' : '');
                viewer.querySelector('.cc-zoom-panel').append(frame.cloneNode(true));
                viewer.hidden = false;
                dismiss.focus();
            });
            zoom.className = 'cc-enlarge';
            zoom.title = 'Enlarge outfit preview';
            zoom.setAttribute('aria-label','Enlarge '+frame.getAttribute('aria-label'));
            zoom.setAttribute('aria-haspopup','dialog');
            zoom.hidden = true;
            if (card) card.prepend(frame);
            preview.append(card || frame,zoom);
            const showReference = () => {
                usingReference = true;
                const note = document.createElement('small');
                note.textContent = 'Outfit reference · '+race+' '+sex;
                preview.append(note);
            };
            // Reveal the stack together so a partially loaded mannequin never flashes on screen.
            let pending = 0;
            const layer = (name,columns = 1,index = 0) => {
                const strip = document.createElement('span');
                const image = document.createElement('img');
                image.alt = '';
                image.style.width = (columns*100)+'%';
                image.style.left = -(index%columns)*100+'%';
                image.style.top = -Math.floor(index/columns)*100+'%';
                pending++;
                image.onload = () => {
                    if (--pending === 0) {
                        frame.classList.add('cc-ready');
                        zoom.hidden = false;
                    }
                };
                image.onerror = () => frame.replaceWith(fallback());
                strip.append(image);
                frame.append(strip);
                image.src = 'creator/'+name+'.png';
                return strip;
            };
            // A pack may supply clipped head tiles. Missing tiles fall back to a labelled reference.
            const addHead = (suffix,standard,columns = 1,index = 0) => {
                if (!portraitStem) {
                    if (reference) showReference();
                    layer(standard,columns,index).className = 'cc-head';
                    return;
                }
                usingReference = false;
                const strip = layer('packs/'+face[4]+'/'+portraitStem[1]+'-'+suffix);
                strip.className = 'cc-head';
                strip.firstChild.onerror = () => {
                    strip.remove();
                    --pending;
                    showReference();
                    layer(standard,columns,index).className = 'cc-head';
                };
            };
            // Resolve only local PNGs under the validated pack name. Static artwork can use any aspect ratio.
            if (custom) {
                const path = 'packs/'+pack[1]+'/'+imageName[1];
                if (layered) {
                    layer(path+'-'+type);
                    addHead(pack[1]+'-'+key.split(':')[1],path+'-'+headKey);
                } else {
                    layer(path).className = 'cc-reference';
                }
                return preview;
            }
            const [base,skin] = outfit;
            layer(type+'-'+base);
            const tone = assets.tones[race];
            if (skin && tone !== undefined) layer('skin-'+skin,Object.keys(assets.tones).length,tone);
            // Full helmets have no visible head. Other head sheets use four columns.
            if (heads[base] !== undefined) addHead(base,'head-'+headKey,4,heads[base]);
            return preview;
        }
        let outfitPage = 0;
        const pageSize = 8;
        const sortedOutfits = () => {
            const source = get('outfitSource').value;
            return Array.from(get('outfit').options).filter(({value}) =>
                value && (!source || value.includes(':') === (source === 'custom')));
        };
        function drawWardrobe() {
            const grid = get('wardrobe');
            if (get('browser').hidden) return;
            const filter = get('filter').value.trim().toLowerCase();
            const matches = sortedOutfits().filter(option => {
                const [, , tags = '', , description = ''] = catalog.outfits[option.value];
                return [option.text,option.value,tags,description].join(' ').toLowerCase().includes(filter);
            });
            const start = outfitPage * pageSize;
            get('earlier').disabled = start === 0;
            get('later').disabled = start+pageSize >= matches.length;
            get('range').textContent = matches.length ? (start+1)+'–'+Math.min(matches.length,start+pageSize)+' of '+matches.length : 'No outfits found';
            get('earlier').hidden = get('later').hidden = !matches.length;
            grid.textContent = '';
            for (const option of matches.slice(start,start+pageSize)) {
                const card = button(option.text,() => run(() => outfit(option.value)));
                card.dataset.preset = option.value;
                card.title = [option.text,option.value,catalog.outfits[option.value][4]].filter(Boolean).join(' · ');
                card.setAttribute('aria-pressed',String(option.value === get('outfit').value));
                grid.append(outfitPreview(option.value,card));
            }
        }
        // The outfit load() recommends for the occupation; its button hides while that outfit is chosen.
        let suggestion;
        function showOutfit() {
            const key = get('outfit').value;
            get('default').hidden = !!suggestion && key === suggestion;
            const current = get('current');
            // Without a preset, Phantasm can still show the worn body piece, else the one covering the most slots.
            const worn = key || !phantasm().stills || !catalog.faces[recipe.face] ? [] :
                recipe.items.filter(row => row.equip && details[row.id]?.[2]);
            const main = worn.sort((a,b) => (details[b.id][2] & 4) - (details[a.id][2] & 4) ||
                slotCount(details[b.id][2]) - slotCount(details[a.id][2]))[0];
            if (current.dataset.selection !== recipe.face+key+(main?.id || '')) {
                current.dataset.selection = recipe.face+key+(main?.id || '');
                const label = key ? catalog.outfits[key][0] : 'Custom Pieces';
                const title = document.createElement('strong');
                title.textContent = label;
                replaceContents(current,title);
                const note = document.createElement('small');
                note.textContent = 'Only complete presets have previews.';
                if (key) current.prepend(outfitPreview(key));
                else if (main) current.prepend(wornPreview(label,'piece:'+main.id,[main.id],null,() => note));
                else current.append(note);
            }
            for (const card of get('wardrobe').querySelectorAll('[data-preset]')) card.setAttribute('aria-pressed',String(card.dataset.preset === key));
        }
        // Keep the original row until a compatible replacement is chosen or the user removes it.
        function selectReplacement(row) {
            replacing = row;
            if (row) {
                get('search').value = '';
                get('category').value = row.equip ? 'Apparel' : '';
                get('slot').value = '-1';
                get('itemSource').value = '';
                get('search').focus();
            }
            inventory();
            get('results').textContent = '';
            search().catch(report);
        }
        function inventory() {
            const list = get('inventory');
            list.textContent = '';
            if (replacing && !recipe.items.includes(replacing)) {
                replacing = null;
                get('results').textContent = '';
                search().catch(report);
            }
            get('replacement').hidden = !replacing;
            if (replacing) get('replacement').textContent = 'Choose a replacement for the '+(details[replacing.id]?.[0] || 'missing item')+' below.';
            for (const row of recipe.items) {
                const line = document.createElement('div'), title = document.createElement('span');
                const remove = button('Remove',() => {
                    recipe.items.splice(recipe.items.indexOf(row),1);
                    dirty(); inventory();
                });
                if (!details[row.id]) {
                    line.className = 'cc-unavailable';
                    title.textContent = 'Missing Item · '+(row.equip ? 'Worn' : 'Carried')+' × '+row.count; title.title = row.id;
                    line.append(title);
                    if (!saved.locked) {
                        const active = replacing === row;
                        line.append(button(active ? 'Cancel' : 'Replace',() => selectReplacement(active ? null : row)),remove);
                    }
                    list.append(line);
                    continue;
                }
                const [label,,mask,,,ed] = details[row.id];
                title.textContent = label + (mask ? ' · '+slots(mask) : '');
                title.title = ed+' · '+row.id;
                if (descriptions[row.id]) {
                    const note = document.createElement('small');
                    note.textContent = descriptions[row.id];
                    title.append(note);
                }
                const count = document.createElement('input');
                count.type = 'number'; count.min = 1; count.max = row.id === '00000F' ? 1000000 : 1000;
                count.value = row.count; count.setAttribute('aria-label',label+' quantity');
                count.oninput = () => { row.count = count.valueAsNumber; dirty(); };
                const toggle = button(row.equip ? 'Worn' : 'Carried',() => {
                    if (!row.equip && conflict(mask)) return;
                    row.equip = !row.equip; dirty(); inventory();
                });
                toggle.disabled = !mask;
                toggle.setAttribute('aria-pressed',String(row.equip));
                line.append(title,count,toggle,remove);
                list.append(line);
            }
            get('total').textContent = recipe.items.length+(recipe.items.length === 1 ? ' item' : ' items')+' (max 64)';
            const worn = recipe.items.filter(row => row.equip);
            const matches = key => {
                const ids = catalog.outfits[key][1];
                return worn.length === ids.length && worn.every(row => ids.includes(row.id));
            };
            // Some vanilla outfits share every piece. Keep the chosen label until the set changes.
            const key = get('outfit').value;
            if (!key || !matches(key)) get('outfit').value = Object.keys(catalog.outfits).find(matches) || '';
            showOutfit();
        }
        function conflict(mask) {
            const overlap = recipe.items.find(row => row.equip && (details[row.id]?.[2] & mask));
            if (overlap) status.textContent = 'Already wearing '+details[overlap.id][0]+'. Select Worn to move it to the bag first.';
            return overlap;
        }
        async function outfit(key) {
            if (!key) { inventory(); return; }
            const ids = catalog.outfits[key][1];
            try { await fill(ids); }
            catch (error) { inventory(); throw error; }
            const kept = recipe.items.filter(row => !row.equip || ids.includes(row.id));
            for (const item of ids) {
                if (!kept.some(row => row.id === item)) kept.push({id:item,count:1,equip:true});
            }
            if (kept.length > 64) {
                inventory();
                throw new Error('Make room in the inventory first.');
            }
            for (const row of kept) if (ids.includes(row.id)) row.equip = true;
            get('outfit').value = key;
            recipe.items = kept;
            dirty(); inventory();
        }
        async function search(offset = 0) {
            const current = ++serial;
            if (!root.isConnected) return;
            const query = {q:get('search').value,category:get('category').value,slot:get('slot').value,source:get('itemSource').value,offset};
            const data = await request('catalog',query);
            if (serial !== current || !root.isConnected) return;
            Object.assign(details,data.items);
            Object.assign(descriptions,data.descriptions);
            const results = get('results');
            results.textContent = '';
            get('summary').textContent = data.total ? (offset+1)+'–'+Math.min(offset+30,data.total)+' of '+data.total : 'No matches';
            // No results: hide the pager row; the empty list says enough.
            get('summary').parentElement.hidden = !data.total;
            get('prev').disabled = !offset;
            get('next').disabled = offset+30 >= data.total;
            get('prev').onclick = () => search(offset-30).catch(report);
            get('next').onclick = () => search(offset+30).catch(report);
            for (const [key,[label,kind,mask,weight,value,ed]] of Object.entries(data.items)) {
                const line = document.createElement('div'), info = document.createElement('span');
                info.textContent = details[key][7] ? label+' · '+details[key][7] : label;
                const note = document.createElement('small');
                note.textContent = [slots(mask) || kind,weight != null && weight+' wt',value != null && value+' gold'].filter(Boolean).join(' · ');
                line.title = [ed,key].filter(Boolean).join(' · ');
                info.append(note);
                const add = equip => {
                    if (recipe.items.some(row => row.id === key)) { status.textContent = 'Already added. Change the quantity in the inventory.'; return; }
                    if (replacing) {
                        if (replacing.equip && (!mask || conflict(mask))) return;
                        replacing.id = key;
                        replacing = null;
                        dirty(); inventory();
                        search().catch(report);
                        return;
                    }
                    if (recipe.items.length >= 64) { status.textContent = 'Remove an item first.'; return; }
                    if (equip && conflict(mask)) return;
                    recipe.items.push({id:key,count:1,equip}); dirty(); inventory();
                };
                line.append(info,button('Info',async () => {
                    if (data.descriptions) {
                        note.textContent = descriptions[key] || 'No description';
                        return;
                    }
                    try { const {description} = await request('catalog',{item:key}); note.textContent = description || 'No description'; }
                    catch (error) { report(error); }
                }));
                if (replacing) {
                    const target = replacing;
                    if (!target.equip || mask) line.append(button('Use Instead',() => {
                        if (replacing === target) add(target.equip);
                    }));
                } else {
                    line.append(button('Carry',() => add(false)));
                    if (mask) line.append(button('Wear',() => add(true)));
                }
                results.append(line);
            }
        }
        async function run(action) {
            if (pending) return;
            pending = true; update();
            try { await action(); } catch (error) { report(error); }
            finally { pending = false; update(); }
        }
        async function load() {
            applyDraft = null;
            goalEdited = false;
            saved = id ? await state(id) : {name:'',occupation:imported.occupation || '',revision:0,recipe:imported.creation || null};
            if (!root.isConnected) return;
            identity.textContent = '';
            if (!id) {
                // Import only portable biography fields. The server validates the recipe and assigns new IDs.
                for (const [key,label] of [['npc_name','Name'],['occupation','Occupation'],['voiceid','Voice'],
                    ['npc_static_bio','Backstory'],['personality','Personality'],['speechstyle','Speech Style'],['goal','Current Goal']]) {
                    const field = document.createElement('label');
                    field.textContent = label;
                    if (['voiceid','speechstyle','goal'].includes(key)) field.className = 'cc-advanced';
                    const input = document.createElement(['npc_static_bio','personality','speechstyle','goal'].includes(key) ? 'textarea' : 'input');
                    input.maxLength = key === 'npc_name' ? 120 : input.tagName === 'INPUT' ? 255 : 20000;
                    input.value = typeof imported[key] === 'string' ? imported[key] : '';
                    input.oninput = dirty;
                    if (key === 'goal') {
                        input.value = imported.chim_goals?.[0]?.text || imported.goals?.[0]?.text || '';
                        input.oninput = () => { goalEdited = true; dirty(); };
                    }
                    input.dataset.field = key;
                    inputs[key] = input;
                    field.append(input);
                    identity.append(field);
                }
                const transfer = document.createElement('details');
                transfer.className = 'cc-advanced';
                transfer.innerHTML = '<summary>Import</summary><textarea aria-label="Character Export" placeholder="Paste a character export"></textarea>';
                transfer.append(button('Load Into Form',() => {
                    try {
                        // Text that is not JSON gets the same what-to-do message as a wrong export.
                        const doc = (() => { try { return JSON.parse(transfer.querySelector('textarea').value); } catch (_) { return null; } })();
                        if (doc?.export_version !== '1.0' || typeof doc.npc_name !== 'string') throw new Error('Paste a CHIM character export.');
                        if (doc.creation && (!catalog?.faces[doc.creation.face] || !Array.isArray(doc.creation.items)
                            || doc.creation.items.length > 64 || doc.creation.items.some(item => typeof item?.id !== 'string'))) {
                            throw new Error('Check the imported face and inventory.');
                        }
                        choose(0,doc);
                    } catch (error) { report(error); }
                }));
                identity.append(transfer);
            } else identity.textContent = saved.name;
            if (saved.linked && !saved.locked) {
                actions.hidden = fields.hidden = true;
                status.textContent = 'This character is already in your game. Create a new character to place one.';
                return;
            }
            if (!catalog) catalog = await request('catalog');
            if (!root.isConnected) return;
            // Numeric-looking form IDs sort ahead of other object keys in JavaScript.
            const faces = Object.entries(catalog.faces).sort(([,a],[,b]) =>
                a[0].localeCompare(b[0]) || a[1].localeCompare(b[1]) || Number(!!a[6])-Number(!!b[6]) || String(a[2]).localeCompare(String(b[2])));
            recipe = JSON.parse(JSON.stringify(saved.recipe)) || {face:catalog.faces['073FBE'] ? '073FBE' : faces[0][0],disposition:'neutral',protection:'normal',location:null,destination:null,background:false,items:[]};
            replacing = null;
            await fill(recipe.items.map(row => row.id),true);
            fields.innerHTML = '<legend>Appearance</legend><div class="cc-preview"><div class="cc-options"><label>Race<select data-race></select></label><label>Sex<select data-sex></select></label><label>Face<select data-face></select></label><button type="button" data-random>Random Face</button><label>Disposition<select data-disposition></select></label><label>Protection<select data-protection></select></label></div>'+
                '<div class="cc-faces" data-portraits role="group" aria-label="Face presets"></div><div class="cc-current" data-current></div></div>'+
                '<small>Colours and fit may vary in game.</small>'+
                '<div class="cc-advanced"><h3>Outfit & Inventory</h3><details data-packs hidden><summary>Asset Packs</summary></details><div class="cc-actions"><button type="button" data-browse aria-expanded="false">Browse Outfits</button><select aria-label="Outfit" data-outfit></select><button type="button" data-default></button><button type="button" data-shuffle>Random Outfit</button><button type="button" data-clear>Clear Worn</button></div>'+
                '<div data-browser hidden><div class="cc-actions"><select data-outfitSource aria-label="Outfit source" hidden></select><input type="search" data-filter placeholder="Search outfits" aria-label="Search outfits"><button type="button" data-earlier>Previous Outfits</button><span data-range aria-live="polite"></span><button type="button" data-later>Next Outfits</button></div>'+
                '<div class="cc-wardrobe" data-wardrobe role="group" aria-label="Outfit presets"></div></div><div class="cc-list" data-inventory></div><small data-total></small><small data-replacement hidden></small>'+
                '<div class="cc-actions"><select data-itemSource aria-label="Item source" hidden></select><input data-search type="search" aria-label="Find items" placeholder="Name, description or ID" maxlength="100"><select data-category aria-label="Category"></select><select data-slot aria-label="Wearable slot"></select></div><div class="cc-actions"><button type="button" data-prev>Previous</button><span data-summary></span><button type="button" data-next>Next</button></div><div class="cc-list" data-results></div>'+
                '<h3>Placement</h3><div class="cc-grid"><label>Start<select data-location></select></label><label>Travel To<select data-destination></select></label></div><small>Placement is fixed once saved.</small><label class="cc-check"><input type="checkbox" data-background> Start Background Life When Spawned</label></div>';
            if (catalog.packs?.length || catalog.skippedPacks || catalog.itemSkips) {
                const packs = get('packs');
                packs.hidden = false;
                const errors = catalog.packs.filter(pack => pack.error).length;
                const overflow = catalog.skippedPacks || 0;
                const skipped = catalog.itemSkips;
                packs.open = errors + overflow > 0;
                packs.querySelector('summary').textContent = 'Asset Packs · '+(catalog.packs.length-errors)+' active'
                    + (errors + overflow ? ' · '+(errors + overflow)+' skipped' : '')
                    + (skipped ? ' · '+skipped.count+(skipped.count === 1 ? ' item skipped' : ' items skipped') : '');
                const note = text => {
                    const line = document.createElement('small');
                    line.textContent = text;
                    packs.append(line);
                };
                if (overflow) note('Too many asset packs. Disable unused packs and refresh.');
                for (const pack of catalog.packs) note(pack.name+' · '+(pack.error || 'Loaded'));
                if (skipped) {
                    const rows = Object.entries(skipped.examples);
                    if (rows.length < skipped.count) note('Showing the first '+rows.length+' skipped items. Custom entries are checked first.');
                    for (const [key,reason] of rows) note(key+' · '+reason);
                }
                for (const name of ['outfitSource','itemSource']) {
                    const filter = get(name);
                    filter.hidden = false;
                    options(filter,[['','All Sources'],['vanilla','Vanilla'],['custom','Custom']]);
                }
                get('outfitSource').onchange = () => { outfitPage = 0; drawWardrobe(); };
                get('itemSource').onchange = () => search().catch(report);
            }
            const races = [...new Set(faces.map(([,face]) => face[0]))];
            for (const [field,values] of Object.entries({race:races,sex:['Male','Female'],disposition:['neutral','friendly','hostile'],protection:['normal','protected','essential']})) {
                options(get(field),values.map(value => [value,value]));
            }
            const faceList = () => faces.filter(([,face]) => face[0] === get('race').value && face[1] === get('sex').value);
            [get('race').value,get('sex').value] = catalog.faces[recipe.face] || faces[0][1];
            const protectionOptions = () => {
                const variants = catalog.faces[recipe.face]?.[6];
                const modes = ['normal','protected','essential'].filter(mode => !variants || variants[mode]);
                options(get('protection'),modes.map(mode => [mode,mode]));
                if (!modes.includes(recipe.protection)) {
                    get('protection').add(new Option('Unavailable · '+recipe.protection,recipe.protection));
                }
                get('protection').value = recipe.protection;
            };
            const selectFace = key => {
                if (!catalog.faces[key]) return;
                recipe.face = get('face').value = key;
                const variants = catalog.faces[key][6];
                const resetProtection = variants && !variants[recipe.protection];
                if (resetProtection) recipe.protection = 'normal';
                protectionOptions();
                for (const card of get('portraits').children) card.setAttribute('aria-pressed',String(card.dataset.faceKey === key));
                showOutfit();
                drawWardrobe();
                dirty();
                if (resetProtection) status.textContent = 'Protection changed to normal for this face.';
            };
            const refresh = () => {
                const faces = faceList();
                options(get('face'),faces.map(([key,face]) => [key,face[6] ? face[2]+' · '+face[4] : 'Preset '+face[2],key]));
                if (!catalog.faces[recipe.face]) { const option = new Option('Missing Face',recipe.face); option.title = recipe.face; get('face').add(option); }
                get('random').disabled = faces.length < 2;
                replaceContents(get('portraits'),...faces.map(([key,face]) => {
                    const card = button(face[6] ? face[2]+' · '+face[4] : 'Preset '+face[2],() => selectFace(key));
                    if (face[6]) card.title = [face[2],face[3],key].filter(Boolean).join(' · ');
                    card.dataset.faceKey = key;
                    card.setAttribute('aria-pressed',String(key === recipe.face));
                    card.prepend(portrait(key,''));
                    return card;
                }));
            };
            refresh();
            protectionOptions();
            get('race').onchange = get('sex').onchange = () => {
                refresh();
                selectFace(get('face').value);
            };
            get('random').onclick = () => {
                const choices = faceList().map(([key]) => key).filter(key => key !== recipe.face);
                if (choices.length) { selectFace(pick(choices)); }
                else status.textContent = 'Only one preset for this selection.';
            };
            for (const field of ['location','destination']) {
                options(get(field),[['',field === 'location' ? 'Near Player' : 'Stay Here'],...Object.entries(catalog.locations).map(([key,name]) => [key,name,key])]);
                if (recipe[field] && !catalog.locations[recipe[field]]) {
                    const option = new Option('Unavailable Place',recipe[field]);
                    option.title = recipe[field];
                    get(field).add(option);
                }
            }
            for (const field of ['disposition','protection','location','destination']) {
                get(field).value = recipe[field] || '';
                get(field).onchange = () => { recipe[field] = get(field).value || null; dirty(); };
            }
            get('face').value = recipe.face;
            get('face').onchange = () => selectFace(get('face').value);
            get('background').checked = recipe.background;
            get('background').onchange = () => { recipe.background = get('background').checked; dirty(); };
            const recommend = () => {
                const role = inputs.occupation?.value ?? saved.occupation;
                suggestion = suggestions.find(([pattern,key]) => catalog.outfits[key] && pattern.test(String(role).toLowerCase()))?.[1] || '01DC10';
                get('default').textContent = 'Use '+catalog.outfits[suggestion][0];
                get('default').hidden = get('outfit').value === suggestion;
            };
            if (!id) inputs.occupation.oninput = () => { dirty(); recommend(); };
            options(get('outfit'),[['','Custom Pieces'],...Object.entries(catalog.outfits).map(([key,[label]]) => [key,key.includes(':') ? label+' · '+key.split(':')[0] : label]).sort((a,b) => a[1].localeCompare(b[1]))]);
            get('browse').onclick = () => {
                const browser = get('browser');
                browser.hidden = !browser.hidden;
                get('browse').setAttribute('aria-expanded',String(!browser.hidden));
                get('browse').textContent = browser.hidden ? 'Browse Outfits' : 'Hide Outfits';
                if (browser.hidden) { get('wardrobe').textContent = ''; return; }
                get('filter').value = '';
                const index = sortedOutfits().findIndex(option => option.value === get('outfit').value);
                outfitPage = Math.floor(Math.max(0,index)/pageSize);
                drawWardrobe();
                get('filter').focus();
            };
            get('filter').oninput = () => { outfitPage = 0; drawWardrobe(); };
            get('filter').onkeydown = event => { if (event.key === 'Enter') event.preventDefault(); };
            get('earlier').onclick = () => { outfitPage--; drawWardrobe(); };
            get('later').onclick = () => { outfitPage++; drawWardrobe(); };
            recommend();
            // Refresh the same controls in place so mode, locks and the player's prompt survive.
            applyDraft = result => {
                for (const [key,value] of Object.entries(result.fields)) {
                    if (inputs[key]) inputs[key].value = value;
                    if (key === 'goal') goalEdited = true;
                }
                recipe = result.creation;
                [get('race').value,get('sex').value] = catalog.faces[recipe.face];
                refresh();
                protectionOptions();
                get('face').value = recipe.face;
                get('location').value = recipe.location || '';
                get('disposition').value = recipe.disposition;
                recommend();
                inventory();
                drawWardrobe();
                dirty();
            };
            get('default').onclick = () => run(() => outfit(suggestion));
            get('shuffle').onclick = () => run(() => outfit(pick(Object.keys(catalog.outfits))));
            get('outfit').onchange = () => run(() => outfit(get('outfit').value));
            get('clear').onclick = () => { recipe.items = recipe.items.filter(row => !row.equip); dirty(); inventory(); };
            let timer;
            get('search').oninput = () => { ++serial; clearTimeout(timer); timer = setTimeout(() => search().catch(report),200); };
            get('search').onkeydown = event => { if (event.key === 'Enter') { event.preventDefault(); clearTimeout(timer); search().catch(report); } };
            options(get('category'),[['','All Items'],...catalog.categories.map(value => [value,value])]);
            options(get('slot'),[[-1,'All Slots'],...slotNames.map((value,i) => [i,value])]);
            get('slot').onchange = () => {
                if (get('slot').value !== '-1') get('category').value = 'Apparel';
                search().catch(report);
            };
            get('category').onchange = () => {
                if (get('category').value !== 'Apparel') get('slot').value = '-1';
                search().catch(report);
            };
            changed = false;
            if (!saved.recipe) {
                await outfit(suggestion);
                changed = false;
            }
            inventory();
            fields.hidden = false;
            status.textContent = saved.confirmed ? 'Character is in your game.' : saved.locked ? 'Spawn not confirmed. Press Retry Spawn.' :
                saved.recipe ? 'Creation settings saved.' : 'Review the suggested outfit and save creation settings.';
            if (!id) {
                changed = !!imported.export_version;
                status.textContent = changed ? 'Imported into this draft. Review before saving.' : '';
            }
            showFigure();
            if (!saved.locked && !root.classList.contains('cc-basic')) await search();
        }
        async function saveDraft() {
            if (missingItems().length) throw new Error('Resolve missing items before saving.');
            if (recipe.items.some(row => !Number.isInteger(row.count) || row.count < 1 || row.count > (row.id === '00000F' ? 1000000 : 1000))) throw new Error('Check item quantities.');
            if (!id) {
                const doc = {...imported,export_version:'1.0',creation:recipe};
                for (const [key,input] of Object.entries(inputs)) {
                    if (key === 'goal') {
                        if (goalEdited) {
                            const goals = doc.chim_goals || doc.goals;
                            const rest = Array.isArray(goals) ? goals.slice(1) : [];
                            doc.chim_goals = input.value.trim() ? [{text:input.value.trim(),status:'active'},...rest] : rest;
                            delete doc.goals;
                        }
                        continue;
                    }
                    if (input.value.trim()) doc[key] = input.value.trim();
                    else delete doc[key];
                }
                if (!doc.npc_name) throw new Error('Enter a character name.');
                saved = await request('create',{name:doc.npc_name,document:doc});
                if (!root.isConnected) return;
                id = saved.id;
                tools.hidden = true;
                list.hidden = false;
                identity.textContent = saved.name;
                const option = new Option(saved.name,id);
                option.title = '#'+id;
                list.add(option,1);
                selected = list.value = String(id);
            } else saved = await request('save',{id,recipe,revision:saved.revision});
            changed = false;
            status.textContent = 'Character saved. Spawn when ready.';
        }
        async function spawnSaved() {
            if (!id || changed || !saved.recipe || missingItems().length) return;
            status.textContent = 'Waiting for Skyrim...';
            let result;
            try {
                result = await request('spawn',{id,revision:saved.revision,name:saved.name});
            } catch (error) {
                if (root.isConnected) await load();
                throw error;
            }
            saved = result;
            for (let i = 0; i < 4 && !saved.confirmed && root.isConnected; i++) {
                await new Promise(resolve => setTimeout(resolve,500));
                if (root.isConnected) saved = await state(id);
            }
            status.textContent = (saved.confirmed ? 'Character is in your game.' : 'Spawn not confirmed. Press Retry Spawn.')+
                (result.complete ? '' : ' Some placement steps could not be verified.');
            showFigure();
        }
        const save = button('Save',() => run(saveDraft));
        const spawn = button('Spawn Character',() => run(spawnSaved));
        const saveSpawn = button('Save And Spawn',() => run(async () => {
            await saveDraft();
            if (root.isConnected && id && saved.session) await spawnSaved();
        }));
        const reload = button('Reload Saved',() => {
            if (mayLeave()) {
                discard = false;
                if (!id) choose(0,{},true);
                else choose(id,{},true);
            }
        });
        actions.append(save,saveSpawn,spawn,reload);
        run(load);
        return () => changed || pending || (!id && !!idea.value.trim());
    }
    return {open,close,mayLeave};
})();
