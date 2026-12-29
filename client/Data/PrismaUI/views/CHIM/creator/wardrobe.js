// Outfit recommendations, paged browsing and static or Phantasm previews.

// The selected outfit and gallery share the same rendering and zoom controls.
ChimCreatorModules.createWardrobe = function ({get,inputs},draft,details,{phantasm,wornStill,enlarge},dirty,equipOutfit) {
    const {pick,button,replaceContents,options} = ChimCreatorModules.controls;
    const {unavailable,slotNames} = ChimCreatorModules;
    const suggestions = [
        [/chef|cook/,'01BC5E'], [/smith|armorer/,'057C4C'], [/miner/,'09595B'], [/barkeep|innkeeper|tavern/,'05FB81'],
        [/merchant|trader|vendor/,'045C34'], [/noble|bard|steward/,'09D5E0'], [/jarl/,'06DEB9'], [/beggar/,'028B60'],
        [/monk|priest|healer/,'0C2A5A'], [/mage|wizard|sorcerer|alchemist/,'0B7A3E'], [/thief|rogue/,'057A34'],
        [/hunter|scout|ranger/,'057A2D'], [/guard|warrior|soldier|mercenary/,'0B1FAF'], [/farmer|laborer/,'01DC10']
    ];
    const slotCount = mask => slotNames.filter((_,i) => mask & (1 << i)).length;

    // A picture of pieces as worn by the face's sex, drawn by Phantasm. Without one it shows fallback() instead.
    function wornPreview(label,outfit,pieces,card,fallback) {
        const sex = draft.catalog.faces[draft.recipe.face][1] === 'Female' ? 'female' : 'male';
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
        const zoom = button('',() => enlarge(zoom,label,frame));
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
        if (!phantasm().stills || !draft.catalog.faces[draft.recipe.face]) return staticOutfitPreview(key,card);
        const [label,items] = draft.catalog.outfits[key];
        return wornPreview(label,key,items,card,() => staticOutfitPreview(key,card));
    }
    // Compose only visible presets. The offline renderer clips each head against the outfit.
    function staticOutfitPreview(key,card) {
        const custom = key.includes(':');
        const [label,items,,file] = draft.catalog.outfits[key];
        const face = draft.catalog.faces[draft.recipe.face];
        if (!face) return card || unavailable();
        const [race,sex,preset] = face;
        // A portrait is not an outfit head sheet. Label the matching vanilla mannequin explicitly.
        const reference = draft.recipe.face.includes(':');
        const portraitStem = reference && /^[A-Za-z0-9_-]{1,48}$/.test(face[4]) &&
            /^([A-Za-z0-9_-]{1,41})-layers\.png$/.exec(face[5]);
        const headKey = reference ? Object.keys(draft.catalog.faces).find(id => !id.includes(':') &&
            draft.catalog.faces[id][0] === race && draft.catalog.faces[id][1] === sex && draft.catalog.faces[id][2] === 1) : draft.recipe.face;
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
            pieces.textContent = items.map(id => details[id]?.[0] || draft.catalog.pieceNames?.[id] || id).join(' · ');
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
        const zoom = button('',() => enlarge(zoom,label+(usingReference ? ' · Outfit reference' : ''),frame));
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

    // Build previews only for the visible page of matching outfits.
    function drawWardrobe() {
        const grid = get('wardrobe');
        if (get('browser').hidden) return;
        const filter = get('filter').value.trim().toLowerCase();
        const matches = sortedOutfits().filter(option => {
            const [, , tags = '', , description = ''] = draft.catalog.outfits[option.value];
            return [option.text,option.value,tags,description].join(' ').toLowerCase().includes(filter);
        });
        const start = outfitPage * pageSize;
        get('earlier').disabled = start === 0;
        get('later').disabled = start+pageSize >= matches.length;
        get('range').textContent = matches.length ? (start+1)+'–'+Math.min(matches.length,start+pageSize)+' of '+matches.length : 'No outfits found';
        get('earlier').hidden = get('later').hidden = !matches.length;
        grid.textContent = '';
        for (const option of matches.slice(start,start+pageSize)) {
            const card = button(option.text,() => equipOutfit(option.value));
            card.dataset.preset = option.value;
            card.title = [option.text,option.value,draft.catalog.outfits[option.value][4]].filter(Boolean).join(' · ');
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
        const worn = key || !phantasm().stills || !draft.catalog.faces[draft.recipe.face] ? [] :
            draft.recipe.items.filter(row => row.equip && details[row.id]?.[2]);
        const main = worn.sort((a,b) => (details[b.id][2] & 4) - (details[a.id][2] & 4) ||
            slotCount(details[b.id][2]) - slotCount(details[a.id][2]))[0];
        if (current.dataset.selection !== draft.recipe.face+key+(main?.id || '')) {
            current.dataset.selection = draft.recipe.face+key+(main?.id || '');
            const label = key ? draft.catalog.outfits[key][0] : 'Custom Pieces';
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

    // A source change starts a fresh page, just like typing in the filter.
    function resetWardrobe() {
        outfitPage = 0;
        drawWardrobe();
    }

    // Rebind after reload so suggestions track the current occupation and catalog.
    function bindWardrobe() {
        const recommend = () => {
            const role = inputs.occupation?.value ?? draft.saved.occupation;
            suggestion = suggestions.find(([pattern,key]) => draft.catalog.outfits[key] && pattern.test(String(role).toLowerCase()))?.[1] || '01DC10';
            get('default').textContent = 'Use '+draft.catalog.outfits[suggestion][0];
            get('default').hidden = get('outfit').value === suggestion;
        };
        if (!draft.id) inputs.occupation.oninput = () => { dirty(); recommend(); };
        options(get('outfit'),[['','Custom Pieces'],...Object.entries(draft.catalog.outfits).map(([key,[label]]) => [key,key.includes(':') ? label+' · '+key.split(':')[0] : label]).sort((a,b) => a[1].localeCompare(b[1]))]);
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
        get('filter').oninput = resetWardrobe;
        get('filter').onkeydown = event => { if (event.key === 'Enter') event.preventDefault(); };
        get('earlier').onclick = () => { outfitPage--; drawWardrobe(); };
        get('later').onclick = () => { outfitPage++; drawWardrobe(); };
        recommend();
        get('default').onclick = () => equipOutfit(suggestion);
        get('shuffle').onclick = () => equipOutfit(pick(Object.keys(draft.catalog.outfits)));
        get('outfit').onchange = () => equipOutfit(get('outfit').value);
        return {recommend,initialOutfit:suggestion};
    }
    return {outfitPreview,showOutfit,drawWardrobe,resetWardrobe,bindWardrobe};
};
