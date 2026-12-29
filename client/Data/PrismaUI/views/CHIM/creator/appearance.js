// Face portraits, race and sex filters, protection options and placement controls.

// Text choices stay usable even when an asset is missing.
ChimCreatorModules.unavailable = function () {
    const message = document.createElement('small');
    message.textContent = 'Preview unavailable';
    return message;
};

// Pack portraits must stay inside their own local asset folder.
ChimCreatorModules.portrait = function (catalog,key,label) {
    const {unavailable} = ChimCreatorModules;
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
};

// Bind each new set of fields and keep the face selectors in sync after generation.
ChimCreatorModules.bindAppearance = function ({get,status},draft,faces,{showOutfit,drawWardrobe},dirty) {
    const {pick,button,replaceContents,options} = ChimCreatorModules.controls;
    const {portrait} = ChimCreatorModules;
    const {catalog} = draft;
    const races = [...new Set(faces.map(([,face]) => face[0]))];
    for (const [field,values] of Object.entries({race:races,sex:['Male','Female'],disposition:['neutral','friendly','hostile'],protection:['normal','protected','essential']})) {
        options(get(field),values.map(value => [value,value]));
    }
    const faceList = () => faces.filter(([,face]) => face[0] === get('race').value && face[1] === get('sex').value);
    [get('race').value,get('sex').value] = catalog.faces[draft.recipe.face] || faces[0][1];

    // Keep unsupported saved protection visible until the player chooses a replacement.
    const protectionOptions = () => {
        const variants = catalog.faces[draft.recipe.face]?.[6];
        const modes = ['normal','protected','essential'].filter(mode => !variants || variants[mode]);
        options(get('protection'),modes.map(mode => [mode,mode]));
        if (!modes.includes(draft.recipe.protection)) {
            get('protection').add(new Option('Unavailable · '+draft.recipe.protection,draft.recipe.protection));
        }
        get('protection').value = draft.recipe.protection;
    };

    // A face change can affect both protection and every visible outfit preview.
    const selectFace = key => {
        if (!catalog.faces[key]) return;
        draft.recipe.face = get('face').value = key;
        const variants = catalog.faces[key][6];
        const resetProtection = variants && !variants[draft.recipe.protection];
        if (resetProtection) draft.recipe.protection = 'normal';
        protectionOptions();
        for (const card of get('portraits').children) card.setAttribute('aria-pressed',String(card.dataset.faceKey === key));
        showOutfit();
        drawWardrobe();
        dirty();
        if (resetProtection) status.textContent = 'Protection changed to normal for this face.';
    };

    // Build the dropdown and portrait cards from the same filtered list.
    const refresh = () => {
        const faces = faceList();
        options(get('face'),faces.map(([key,face]) => [key,face[6] ? face[2]+' · '+face[4] : 'Preset '+face[2],key]));
        if (!catalog.faces[draft.recipe.face]) { const option = new Option('Missing Face',draft.recipe.face); option.title = draft.recipe.face; get('face').add(option); }
        get('random').disabled = faces.length < 2;
        replaceContents(get('portraits'),...faces.map(([key,face]) => {
            const card = button(face[6] ? face[2]+' · '+face[4] : 'Preset '+face[2],() => selectFace(key));
            if (face[6]) card.title = [face[2],face[3],key].filter(Boolean).join(' · ');
            card.dataset.faceKey = key;
            card.setAttribute('aria-pressed',String(key === draft.recipe.face));
            card.prepend(portrait(catalog,key,''));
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
        const choices = faceList().map(([key]) => key).filter(key => key !== draft.recipe.face);
        if (choices.length) { selectFace(pick(choices)); }
        else status.textContent = 'Only one preset for this selection.';
    };
    for (const field of ['location','destination']) {
        options(get(field),[['',field === 'location' ? 'Near Player' : 'Stay Here'],...Object.entries(catalog.locations).map(([key,name]) => [key,name,key])]);
        if (draft.recipe[field] && !catalog.locations[draft.recipe[field]]) {
            const option = new Option('Unavailable Place',draft.recipe[field]);
            option.title = draft.recipe[field];
            get(field).add(option);
        }
    }
    for (const field of ['disposition','protection','location','destination']) {
        get(field).value = draft.recipe[field] || '';
        get(field).onchange = () => { draft.recipe[field] = get(field).value || null; dirty(); };
    }
    get('face').value = draft.recipe.face;
    get('face').onchange = () => selectFace(get('face').value);
    get('background').checked = draft.recipe.background;
    get('background').onchange = () => { draft.recipe.background = get('background').checked; dirty(); };
    return {refresh,protectionOptions};
};
