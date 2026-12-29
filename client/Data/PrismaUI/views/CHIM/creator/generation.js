// Basic review, advanced mode, prompt and section generation for a single draft.

// Share the advanced form values with the review and ignore discarded form replies.
ChimCreatorModules.createGeneration = function ({root,status,get,inputs,identity},draft,list,advanced,
    {request,run,update,fill,ensureSearch,outfitPreview}) {
    const {button,replaceContents} = ChimCreatorModules.controls;
    const {portrait} = ChimCreatorModules;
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
        const [race,sex,faceName] = draft.catalog.faces[draft.recipe.face] || ['Missing Face',''];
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
        add('strong',[race,sex,draft.recipe.face.includes(':') && faceName,inputs.occupation.value].filter(Boolean).join(' · '));
        add('p',inputs.npc_static_bio.value);
        add('p',inputs.personality.value);
        if (inputs.goal.value) add('p',inputs.goal.value);
        const face = portrait(draft.catalog,draft.recipe.face,race+' portrait');
        const clothing = document.createElement('div');
        clothing.className = 'cc-current';
        clothing.textContent = draft.catalog.outfits[outfit]?.[0] || 'Custom Outfit';
        if (outfit) clothing.prepend(outfitPreview(outfit));
        replaceContents(review,face,bio,clothing);
    }

    // Both modes share one draft and keep the prompt and locks intact.
    const setMode = advanced => {
        root.classList.toggle('cc-basic',!advanced);
        list.hidden = !advanced && !draft.id;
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

    // Delay the first item search until the inventory becomes visible.
    function openAdvanced() {
        setMode(true);
        status.textContent = draft.changed ? 'Unsaved changes. Press Save to keep them.' : '';
        update();
        ensureSearch();
    }
    modes[1].onclick = openAdvanced;
    setMode(advanced);
    tools.hidden = !!draft.id;
    const generate = button('Generate Random',() => generateDraft('all'));
    tools.querySelector('.cc-idea').append(generate);
    idea.oninput = () => { generate.textContent = idea.value.trim() ? 'Generate Character' : 'Generate Random'; };
    for (const section of ['biography','appearance','equipment']) {
        tools.querySelector('.cc-sections').append(button(section,() => generateDraft(section)));
    }
    // No profile is written until Save. Ignore replies belonging to a discarded form.
    function generateDraft(section) {
        run(async () => {
            status.textContent = 'Generating character...';
            const values = {};
            for (const [key,input] of Object.entries(inputs)) values[key] = input.value;
            const result = await request('generate',{section,prompt:idea.value.trim(),fields:values,creation:draft.recipe,
                locks:Array.from(locks.querySelectorAll(':checked'),box => box.value)});
            if (!root.isConnected) return;
            await fill(result.creation.items.map(row => row.id));
            if (!root.isConnected) return;
            draft.applyDraft(result);
            if (root.classList.contains('cc-basic')) showReview();
            status.textContent = 'Draft ready. Review before saving.';
        });
    }
    return {review,tools,edit,locks,idea};
};
