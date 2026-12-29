// Carried and worn pieces, missing-item replacement, and catalog search.
ChimCreatorModules.slotNames = ['Head','Hair','Body','Hands','Forearms','Amulet','Ring','Feet','Calves','Shield','Tail','Long Hair','Circlet','Ears'];

// Keep the search sequence and item cache for the lifetime of this form.
ChimCreatorModules.createInventory = function ({root,get,status},draft,details,request,dirty,report,showOutfit) {
    const {button,options} = ChimCreatorModules.controls;
    const {slotNames} = ChimCreatorModules;
    const slots = mask => slotNames.filter((_,i) => mask & (1 << i)).join(', ');
    const descriptions = Object.create(null);
    let serial = 0;
    let replacing = null;
    const missingItems = () => draft.recipe?.items.filter(row => !details[row.id]) || [];

    // Loading an existing recipe may leave gaps for the player to repair.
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

    // Keep the current replacement and matching preset in sync with the worn pieces.
    function inventory() {
        const list = get('inventory');
        list.textContent = '';
        if (replacing && !draft.recipe.items.includes(replacing)) {
            replacing = null;
            get('results').textContent = '';
            search().catch(report);
        }
        get('replacement').hidden = !replacing;
        if (replacing) get('replacement').textContent = 'Choose a replacement for the '+(details[replacing.id]?.[0] || 'missing item')+' below.';
        for (const row of draft.recipe.items) {
            const line = document.createElement('div'), title = document.createElement('span');
            const remove = button('Remove',() => {
                draft.recipe.items.splice(draft.recipe.items.indexOf(row),1);
                dirty(); inventory();
            });
            if (!details[row.id]) {
                line.className = 'cc-unavailable';
                title.textContent = 'Missing Item · '+(row.equip ? 'Worn' : 'Carried')+' × '+row.count; title.title = row.id;
                line.append(title);
                if (!draft.saved.locked) {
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
        get('total').textContent = draft.recipe.items.length+(draft.recipe.items.length === 1 ? ' item' : ' items')+' (max 64)';
        const worn = draft.recipe.items.filter(row => row.equip);
        const matches = key => {
            const ids = draft.catalog.outfits[key][1];
            return worn.length === ids.length && worn.every(row => ids.includes(row.id));
        };
        // Some vanilla outfits share every piece. Keep the chosen label until the set changes.
        const key = get('outfit').value;
        if (!key || !matches(key)) get('outfit').value = Object.keys(draft.catalog.outfits).find(matches) || '';
        showOutfit();
    }

    // Report the first worn item that occupies any of the requested slots.
    function conflict(mask) {
        const overlap = draft.recipe.items.find(row => row.equip && (details[row.id]?.[2] & mask));
        if (overlap) status.textContent = 'Already wearing '+details[overlap.id][0]+'. Select Worn to move it to the bag first.';
        return overlap;
    }

    // Check the complete outfit and available inventory space before changing worn items.
    async function outfit(key) {
        if (!key) { inventory(); return; }
        const ids = draft.catalog.outfits[key][1];
        try { await fill(ids); }
        catch (error) { inventory(); throw error; }
        const kept = draft.recipe.items.filter(row => !row.equip || ids.includes(row.id));
        for (const item of ids) {
            if (!kept.some(row => row.id === item)) kept.push({id:item,count:1,equip:true});
        }
        if (kept.length > 64) {
            inventory();
            throw new Error('Make room in the inventory first.');
        }
        for (const row of kept) if (ids.includes(row.id)) row.equip = true;
        get('outfit').value = key;
        draft.recipe.items = kept;
        dirty(); inventory();
    }

    // Only the latest query on the current form may replace the results.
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
                if (draft.recipe.items.some(row => row.id === key)) { status.textContent = 'Already added. Change the quantity in the inventory.'; return; }
                if (replacing) {
                    if (replacing.equip && (!mask || conflict(mask))) return;
                    replacing.id = key;
                    replacing = null;
                    dirty(); inventory();
                    search().catch(report);
                    return;
                }
                if (draft.recipe.items.length >= 64) { status.textContent = 'Remove an item first.'; return; }
                if (equip && conflict(mask)) return;
                draft.recipe.items.push({id:key,count:1,equip}); dirty(); inventory();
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

    // Keep the debounce timer local to the search box being bound.
    function bindInventory() {
        get('clear').onclick = () => { draft.recipe.items = draft.recipe.items.filter(row => !row.equip); dirty(); inventory(); };
        let timer;
        get('search').oninput = () => { ++serial; clearTimeout(timer); timer = setTimeout(() => search().catch(report),200); };
        get('search').onkeydown = event => { if (event.key === 'Enter') { event.preventDefault(); clearTimeout(timer); search().catch(report); } };
        options(get('category'),[['','All Items'],...draft.catalog.categories.map(value => [value,value])]);
        options(get('slot'),[[-1,'All Slots'],...slotNames.map((value,i) => [i,value])]);
        get('slot').onchange = () => {
            if (get('slot').value !== '-1') get('category').value = 'Apparel';
            search().catch(report);
        };
        get('category').onchange = () => {
            if (get('category').value !== 'Apparel') get('slot').value = '-1';
            search().catch(report);
        };
    }

    // Switching to Advanced starts the initial search only once.
    function ensureSearch() {
        if (!serial) search().catch(report);
    }

    return {fill,missingItems,inventory,outfit,search,ensureSearch,bindInventory,
        resetReplacement:() => { replacing = null; }};
};
