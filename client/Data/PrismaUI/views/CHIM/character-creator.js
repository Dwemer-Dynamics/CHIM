// The master menu owns focus, the loaded game and the native HTTP bridge.
window.ChimCharacterCreator = (() => {
    const host = document.getElementById('creator-editor');
    const list = document.getElementById('creator-list');
    const message = document.getElementById('creator-message');
    // Some modules are first called when a character opens. Check them before the menu hands off focus.
    if (typeof ChimCreatorModules === 'undefined') return null;
    const {bindControls,createWardrobe,createInventory,createGeneration,bindAppearance} = ChimCreatorModules;
    if (!bindControls || !createWardrobe || !createInventory || !createGeneration || !bindAppearance) return null;
    const {button,replaceContents,options} = ChimCreatorModules.controls;
    const {closeOptions,closePreview,enlarge} = bindControls();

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
    const state = id => request('state',{id});

    // Keep draft state and pending work scoped to the selected character.
    function mount(panel,characterId,imported,advanced) {
        panel.innerHTML = '<div class="char-create"><p role="status"></p><fieldset hidden></fieldset><div class="cc-actions"></div></div>';
        // The action row follows Placement, the last field, so Save sits after everything it saves.
        const root = panel.firstChild, status = root.firstChild, fields = root.children[1], actions = root.lastChild;
        const get = name => fields.querySelector('[data-'+name+']');
        const identity = document.createElement('div');
        identity.className = 'cc-identity';
        root.insertBefore(identity,status);
        const inputs = {};
        const form = {root,status,get,inputs,identity};
        // Each form owns its draft. Loading or generating replaces the recipe seen by all controls.
        const draft = {id:characterId,changed:false};
        let pending = false, goalEdited = false;
        const report = error => { status.textContent = error.message || 'Could not load the creator.'; };
        const details = Object.create(null);
        // Wardrobe clicks equip items through the inventory, which redraws the selected outfit.
        const wardrobe = createWardrobe(form,draft,details,{phantasm,wornStill,enlarge},dirty,
            key => run(() => outfit(key)));
        const {outfitPreview,drawWardrobe,resetWardrobe,bindWardrobe} = wardrobe;
        const {fill,missingItems,inventory,outfit,search,ensureSearch,bindInventory,resetReplacement} =
            createInventory(form,draft,details,request,dirty,report,wardrobe.showOutfit);
        const {review,tools,edit,locks,idea} = createGeneration(form,draft,list,
            advanced || !!draft.id || !!imported.export_version,{request,run,update,fill,ensureSearch,outfitPreview});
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
            if (!phantasm().figures || !draft.saved?.confirmed || typeof draft.saved.rid !== 'string' || !root.isConnected) return;
            const rid = draft.saved.rid, name = draft.saved.name;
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
        // Keep save, spawn and edit availability consistent throughout pending requests.
        function update() {
            const {id,saved,catalog,recipe,changed,applyDraft} = draft;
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
        }
        locks.onchange = () => update();

        // Any edit cancels a previous request to discard this form.
        function dirty() {
            discard = false;
            draft.changed = true;
            status.textContent = 'Unsaved changes. Press Save to keep them.';
            update();
        }

        // Only one action may change the form while a request is pending.
        async function run(action) {
            if (pending) return;
            pending = true; update();
            try { await action(); } catch (error) { report(error); }
            finally { pending = false; update(); }
        }

        // Rebuild the controls for a fresh draft or a saved character, including after a failed spawn.
        async function load() {
            draft.applyDraft = null;
            goalEdited = false;
            draft.saved = draft.id ? await state(draft.id) : {name:'',occupation:imported.occupation || '',revision:0,recipe:imported.creation || null};
            if (!root.isConnected) return;
            identity.textContent = '';
            if (!draft.id) {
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
                        if (doc.creation && (!draft.catalog?.faces[doc.creation.face] || !Array.isArray(doc.creation.items)
                            || doc.creation.items.length > 64 || doc.creation.items.some(item => typeof item?.id !== 'string'))) {
                            throw new Error('Check the imported face and inventory.');
                        }
                        choose(0,doc);
                    } catch (error) { report(error); }
                }));
                identity.append(transfer);
            } else identity.textContent = draft.saved.name;
            if (draft.saved.linked && !draft.saved.locked) {
                actions.hidden = fields.hidden = true;
                status.textContent = 'This character is already in your game. Create a new character to place one.';
                return;
            }
            if (!draft.catalog) draft.catalog = await request('catalog');
            if (!root.isConnected) return;
            // Numeric-looking form IDs sort ahead of other object keys in JavaScript.
            const faces = Object.entries(draft.catalog.faces).sort(([,a],[,b]) =>
                a[0].localeCompare(b[0]) || a[1].localeCompare(b[1]) || Number(!!a[6])-Number(!!b[6]) || String(a[2]).localeCompare(String(b[2])));
            draft.recipe = JSON.parse(JSON.stringify(draft.saved.recipe)) || {face:draft.catalog.faces['073FBE'] ? '073FBE' : faces[0][0],disposition:'neutral',protection:'normal',location:null,destination:null,background:false,items:[]};
            resetReplacement();
            await fill(draft.recipe.items.map(row => row.id),true);
            fields.innerHTML = '<legend>Appearance</legend><div class="cc-preview"><div class="cc-options"><label>Race<select data-race></select></label><label>Sex<select data-sex></select></label><label>Face<select data-face></select></label><button type="button" data-random>Random Face</button><label>Disposition<select data-disposition></select></label><label>Protection<select data-protection></select></label></div>'+
                '<div class="cc-faces" data-portraits role="group" aria-label="Face presets"></div><div class="cc-current" data-current></div></div>'+
                '<div class="cc-advanced"><h3>Outfit & Inventory</h3><details data-packs hidden><summary>Asset Packs</summary></details><div class="cc-actions"><button type="button" data-browse aria-expanded="false">Browse Outfits</button><select aria-label="Outfit" data-outfit></select><button type="button" data-default></button><button type="button" data-shuffle>Random Outfit</button><button type="button" data-clear>Clear Worn</button></div>'+
                '<div data-browser hidden><div class="cc-actions"><select data-outfitSource aria-label="Outfit source" hidden></select><input type="search" data-filter placeholder="Search outfits" aria-label="Search outfits"><button type="button" data-earlier>Previous Outfits</button><span data-range aria-live="polite"></span><button type="button" data-later>Next Outfits</button></div>'+
                '<div class="cc-wardrobe" data-wardrobe role="group" aria-label="Outfit presets"></div></div><div class="cc-list" data-inventory></div><small data-total></small><small data-replacement hidden></small>'+
                '<div class="cc-actions"><select data-itemSource aria-label="Item source" hidden></select><input data-search type="search" aria-label="Find items" placeholder="Name, description or ID" maxlength="100"><select data-category aria-label="Category"></select><select data-slot aria-label="Wearable slot"></select></div><div class="cc-actions"><button type="button" data-prev>Previous</button><span data-summary></span><button type="button" data-next>Next</button></div><div class="cc-list" data-results></div>'+
                '<h3>Placement</h3><div class="cc-grid"><label>Start<select data-location></select></label><label>Travel To<select data-destination></select></label></div><small>Placement is fixed once saved.</small><label class="cc-check"><input type="checkbox" data-background> Start Background Life When Spawned</label></div>';
            if (draft.catalog.packs?.length || draft.catalog.skippedPacks || draft.catalog.itemSkips) {
                const packs = get('packs');
                packs.hidden = false;
                const errors = draft.catalog.packs.filter(pack => pack.error).length;
                const overflow = draft.catalog.skippedPacks || 0;
                const skipped = draft.catalog.itemSkips;
                packs.open = errors + overflow > 0;
                packs.querySelector('summary').textContent = 'Asset Packs · '+(draft.catalog.packs.length-errors)+' active'
                    + (errors + overflow ? ' · '+(errors + overflow)+' skipped' : '')
                    + (skipped ? ' · '+skipped.count+(skipped.count === 1 ? ' item skipped' : ' items skipped') : '');
                const note = text => {
                    const line = document.createElement('small');
                    line.textContent = text;
                    packs.append(line);
                };
                if (overflow) note('Too many asset packs. Disable unused packs and refresh.');
                for (const pack of draft.catalog.packs) note(pack.name+' · '+(pack.error || 'Loaded'));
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
                get('outfitSource').onchange = resetWardrobe;
                get('itemSource').onchange = () => search().catch(report);
            }
            const {refresh,protectionOptions} = bindAppearance(form,draft,faces,wardrobe,dirty);
            const {recommend,initialOutfit} = bindWardrobe();
            // Refresh the same controls in place so mode, locks and the player's prompt survive.
            draft.applyDraft = result => {
                for (const [key,value] of Object.entries(result.fields)) {
                    if (inputs[key]) inputs[key].value = value;
                    if (key === 'goal') goalEdited = true;
                }
                draft.recipe = result.creation;
                [get('race').value,get('sex').value] = draft.catalog.faces[draft.recipe.face];
                refresh();
                protectionOptions();
                get('face').value = draft.recipe.face;
                get('location').value = draft.recipe.location || '';
                get('disposition').value = draft.recipe.disposition;
                recommend();
                inventory();
                drawWardrobe();
                dirty();
            };
            bindInventory();
            draft.changed = false;
            if (!draft.saved.recipe) {
                await outfit(initialOutfit);
                draft.changed = false;
            }
            inventory();
            fields.hidden = false;
            status.textContent = draft.saved.confirmed ? 'Character is in your game.' : draft.saved.locked ? 'Spawn not confirmed. Press Retry Spawn.' :
                draft.saved.recipe ? 'Creation settings saved.' : 'Review the suggested outfit and save creation settings.';
            if (!draft.id) {
                draft.changed = !!imported.export_version;
                status.textContent = draft.changed ? 'Imported into this draft. Review before saving.' : '';
            }
            showFigure();
            if (!draft.saved.locked && !root.classList.contains('cc-basic')) await search();
        }

        // Create a character from portable fields or update its existing creation settings.
        async function saveDraft() {
            if (missingItems().length) throw new Error('Resolve missing items before saving.');
            if (draft.recipe.items.some(row => !Number.isInteger(row.count) || row.count < 1 || row.count > (row.id === '00000F' ? 1000000 : 1000))) throw new Error('Check item quantities.');
            if (!draft.id) {
                const doc = {...imported,export_version:'1.0',creation:draft.recipe};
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
                draft.saved = await request('create',{name:doc.npc_name,document:doc});
                if (!root.isConnected) return;
                draft.id = draft.saved.id;
                tools.hidden = true;
                list.hidden = false;
                identity.textContent = draft.saved.name;
                const option = new Option(draft.saved.name,draft.id);
                option.title = '#'+draft.id;
                list.add(option,1);
                selected = list.value = String(draft.id);
            } else draft.saved = await request('save',{id:draft.id,recipe:draft.recipe,revision:draft.saved.revision});
            draft.changed = false;
            status.textContent = 'Character saved. Spawn when ready.';
        }

        // Poll the saved state until the game confirms placement or the retry window ends.
        async function spawnSaved() {
            if (!draft.id || draft.changed || !draft.saved.recipe || missingItems().length) return;
            status.textContent = 'Waiting for Skyrim...';
            let result;
            try {
                result = await request('spawn',{id:draft.id,revision:draft.saved.revision,name:draft.saved.name});
            } catch (error) {
                if (root.isConnected) await load();
                throw error;
            }
            draft.saved = result;
            for (let i = 0; i < 4 && !draft.saved.confirmed && root.isConnected; i++) {
                await new Promise(resolve => setTimeout(resolve,500));
                if (root.isConnected) draft.saved = await state(draft.id);
            }
            status.textContent = (draft.saved.confirmed ? 'Character is in your game.' : 'Spawn not confirmed. Press Retry Spawn.')+
                (result.complete ? '' : ' Some placement steps could not be verified.');
            showFigure();
        }
        const save = button('Save',() => run(saveDraft));
        const spawn = button('Spawn Character',() => run(spawnSaved));
        const saveSpawn = button('Save And Spawn',() => run(async () => {
            await saveDraft();
            if (root.isConnected && draft.id && draft.saved.session) await spawnSaved();
        }));
        const reload = button('Reload Saved',() => {
            if (mayLeave()) {
                discard = false;
                if (!draft.id) choose(0,{},true);
                else choose(draft.id,{},true);
            }
        });
        actions.append(save,saveSpawn,spawn,reload);
        run(load);
        return () => draft.changed || pending || (!draft.id && !!idea.value.trim());
    }
    return {open,close,mayLeave};
})();
