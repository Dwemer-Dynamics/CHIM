/** Groups existing NPC controls without changing their forms, values or write contracts. */
(() => {
    'use strict';
    // Donor tab order and icons, with Info last; the icon is decorative, so each tab is still named by its title alone.
    const categories = [['general','General','\u{1F9ED}'],['roleplay','Roleplay','\u{1F4D6}'],['sentiments','Sentiments','\u{1F91D}'],['actions','Actions','\u26A1'],['background-life','Background Life','\u{1F30D}'],['plans','Schedules','\u{1F4C5}'],['oghma-map','Oghma Map','\u{1F578}\u{FE0F}'],['history','History','\u{1F4DC}'],['info','Info','\u{1F6E0}\u{FE0F}']];
    const general = new Set(['canonical_name','profile_id','lock_profile','npc_favorite','base','oghma_knowledge_tags','voiceid','voicefilter','dynamic_profile','individual_memory_enabled','prompt_head']);
    // HerikaServer's per-NPC Background Life Goals: one ordinary NPC field, read only by Background Life decisions,
    // so it sits in the Background Life tab and never joins the Roleplay Goals field.
    const backgroundLifeFields = new Set(['background_life_goals']);
    const roleplay = new Set(['core','npc_static_bio','appearance','public_summary','public_appearance','personality','occupation','speechstyle','goals','custom']);
    // Donor field labels where the native field means the same; native-only meanings keep their own names.
    const labels = {canonical_name:'NPC Name',profile_id:'Profile ID',lock_profile:'Lock This NPC',npc_favorite:'Favorite',base:'Base description',oghma_knowledge_tags:'Oghma tags',voiceid:'Voice ID',voicefilter:'Voice Filter',dynamic_profile:'Dynamic Profile',individual_memory_enabled:'Individual Memory Bank',prompt_head:'Prompt Head',core:'Core',npc_static_bio:'Backstory',appearance:'Appearance',public_summary:'Public summary',public_appearance:'Observable appearance',personality:'Personality',occupation:'Occupation',speechstyle:'Speech Style',goals:'Goals',custom:'Custom guidance',background_life_goals:'Background Life Goals',emote_moods:'Emote Moods',created_gamets:'Created game time',gamets_last_updated:'Last updated game time',character_id:'Character ID',plugins_data:'Plugin-owned data',metadata:'Metadata',tags:'Tags',extended_data:'Extended data'};
    // Donor control order: General runs name, profile, lock, favorite, base, tags, voice, filter, dynamic, prompt head;
    // Roleplay runs core, backstory, appearance, public summary, observable appearance, personality, occupation, speech style, goals.
    // Info runs the donor's Emote Moods first, then the stored data, then the server-set record facts. Other fields keep their order.
    const fieldOrder = ['canonical_name','profile_id','lock_profile','npc_favorite','base','oghma_knowledge_tags','voiceid','voicefilter','dynamic_profile','individual_memory_enabled','prompt_head',
        'core','npc_static_bio','appearance','public_summary','public_appearance','personality','occupation','speechstyle','goals','custom','background_life_goals',
        'emote_moods','tags','metadata','extended_data','plugins_data','character_id','created_gamets','gamets_last_updated'];
    // Server-set record facts shown side by side at the end of Info.
    const recordFacts = ['character_id','created_gamets','gamets_last_updated'];
    // Integer 0/1 flags shown as switches; the original number box stays the submitted control.
    // Dynamic Profile is not a switch: it is the three-way Inherit / Yes / No choice drawn below.
    const flagFields = ['lock_profile','npc_favorite'];
    // One short donor-style hint under each field. The donor's wording is kept where it is true here; where this server
    // behaves differently (base text, Oghma tags, emote moods), the hint says what this server does.
    const fieldNotes = {
        canonical_name:'The character\'s name, as it appears in Skyrim.',
        lock_profile:'Stops biography imports from changing this NPC.',
        base:'A short description such as "Nord, male". Generate biography reads it.',
        oghma_knowledge_tags:'Includes catalog tags. Remove a tag with × or type one and press Enter.',
        voiceid:'Voice ID for TTS.',
        voicefilter:'Audio effect applied to everything this NPC says. Presets are fixed and cannot be edited.',
        dynamic_profile:'Yes updates the picked profile fields of this NPC from what it lived and keeps a short "recent developments" note in its prompt; the Backstory is never changed. Inherit follows "Dynamic profile for NPCs" of its Profile, then NPC defaults, then Global (off unless set).',
        individual_memory_enabled:'When enabled, this NPC will build and recall memories from their own scoped memory bank instead of global memory summaries. Set for this NPC only, never inherited from its profile or Global.',
        core:'Core NPC description. 1-2 sentences describing the character.',
        npc_static_bio:'Historical facts and background information.',
        appearance:'Physical appearance. Keep it limited to character cosmetics, not equipment.',
        public_summary:'Nearby NPCs may read this when filled.',
        public_appearance:'Nearby NPCs may see this when filled.',
        personality:'Traits and quirks that guide tone and behavior.',
        occupation:'Primary role or job. Include relevant guilds or factions.',
        speechstyle:'How the NPC speaks their dialogue.',
        background_life_goals:'Used only for Background Life decisions. This content is not included in regular dialogue prompts.',
        emote_moods:'Mood and emote cues for this NPC (e.g., calm, angry, playful). Stored with the NPC; this server does not use them in prompts yet.',
    };
    // Donor glyphs before a few General labels; decorative, so the accessible name stays the title alone.
    const labelIcons = {dynamic_profile:'♻️',individual_memory_enabled:'\u{1F9E0}',canonical_name:'\u{1FAAA}',base:'\u{1F4DD}',lock_profile:'\u{1F512}',
        voiceid:'\u{1F50A}',voicefilter:'\u{1F39A}\u{FE0F}',oghma_knowledge_tags:'\u{1F3F7}\u{FE0F}'};
    // Donor placeholders, set only where the field has none of its own.
    const fieldPlaceholders = {background_life_goals:'Goals or plans for this NPC\'s Background Life.'};
    // Background Life answers of /bgl/run and /bgl/inception (the Roleplay > Background Life page's wording).
    const BGL_ERRORS = {
        no_playthrough:'There is no active save. Load a save in the game first.',
        not_on_roster:'This NPC is not on the Background Life roster.',
        no_game_time:'The save has no game time yet. Play a little and try again.',
        invalid_origin:'This request must be sent from this page.',
    };
    // Error codes of POST /bgl/position-refresh (Update Location, BglPositionRefresh); none of them stored a position.
    // Game codes (GameRpc) come back as the error itself. Other codes, such as recordPositions refusals, use a fallback.
    const BGL_POSITION_ERRORS = {
        game_unavailable:'The game is not connected. Start the game with a save loaded, then try again.',
        game_timeout:'The game did not answer in time (it may be paused or in the background). Nothing was updated.',
        not_in_game:'No save is loaded in the game. Load a save and try again.',
        inactive_playthrough:'The active save changed. The status below was read again; try again for the new one.',
        timeline_moved:'The game loaded or saved meanwhile, so the answer was not kept. Nothing was updated.',
        not_on_roster:'This NPC is not on the Background Life roster, so its location is not tracked.',
        no_actor:'This NPC has no game reference, so the game cannot be asked for its position.',
        ambiguous_actor:'This NPC\'s game reference is not its alone, so its position cannot be asked for. Nothing was updated.',
        unwitnessed_sample:'The game has no current position for this NPC yet (play a little first). Nothing was updated.',
        unrelated_sample:'The game answered for another actor, so the answer was not kept. Nothing was updated.',
        actor_not_found:'The game could not find this NPC right now. Nothing was updated.',
        tracking:'Background Life is updating positions right now. Try again in a moment.',
        busy:'The game is busy. Try again in a moment.',
        unknown_method:'The game\'s plugin cannot report a position on request. Nothing was updated.',
        invalid_reply:'The game\'s answer could not be read. Nothing was updated.',
        forbidden:'Update Location works only from a browser on the server\'s computer.',
        invalid_origin:'This request must be sent from this page.',
        bad_request:'The request was not accepted (bad request). Nothing was updated.',
    };
    // How long the page waits for Update Location before it stops waiting (the server's game limit is about 6 seconds).
    const BGL_POSITION_WAIT_MS = 15000;
    // Error codes of POST /bgl/letter (Send Letter); none of them queued a letter.
    const BGL_LETTER_ERRORS = {
        no_playthrough:'There is no active save, so no letter was queued.',
        inactive_playthrough:'The active save changed, so no letter was queued. The status below was read again.',
        not_on_roster:'This NPC is not on the Background Life roster, so no letter was queued.',
        no_game_time:'The save has no game time yet, so no letter was queued. Play a little and try again.',
        may_not_write:'Letters is Off for this NPC, so no letter was queued.',
        invalid_origin:'This request must be sent from this page. No letter was queued.',
        forbidden:'Send Letter works only from a browser on the server\'s computer. No letter was queued.',
        bad_request:'The request was not accepted (bad request). No letter was queued.',
    };
    // How long the page waits for Send Letter to be queued (queuing needs no game or model call).
    const BGL_LETTER_WAIT_MS = 15000;
    // Write a Letter: POST /bgl/letter/write {playthrough_id, character_id, body}. BglLetters::MAX_BODY, and its refusals.
    const BGL_WRITE_MAX = 2000;
    const BGL_WRITE_ERRORS = {
        inactive_playthrough:'The active save changed, so the letter was not sent. The status below was read again.',
        not_on_roster:'This NPC is not on the Background Life roster, so the letter was not sent.',
        no_game_time:'The save has no game time yet, so the letter was not sent. Play a little and try again.',
        letter_pending:'Your last letter to this NPC is still waiting for the courier. Send this one once it has been collected.',
        daily_limit:'The courier takes no more letters today (bgl.courier.daily_limit). Try again tomorrow in game.',
        invalid_origin:'This request must be sent from this page. The letter was not sent.',
        forbidden:'Writing letters works only from a browser on the server\'s computer. The letter was not sent.',
    };
    // A letter's progress as the journal reports it (letter_status); letters from the player first, then from an NPC.
    const BGL_LETTER_STATUS_LABELS = {awaiting_courier:'Waiting for the courier',in_transit:'With the courier',received:'Received',
        answered:'Answered',read:'Read by the player'};
    // Background Life On/Off: this NPC's own bgl.enabled override (NPC scope only), written at once through the existing
    // PATCH /npc/{id}/settings/bgl.enabled. Off is stored as an explicit false, never as inherit, so automatic enrollment
    // (which only takes an NPC with no bgl.enabled value of its own) never turns it back on.
    const BGL_ENROLL_KEY = 'bgl.enabled', BGL_AUTO_KEY = 'bgl.auto_enroll.enabled', BGL_ENROLL_WAIT_MS = 15000;
    // Background Life Rules > Letters: this NPC's own bgl.letters (NPC scope only, default On), written the same way
    // through PATCH /npc/{id}/settings/bgl.letters. It is consent only: a letter is still written only by a daily
    // companion (bgl.schedule daily, bgl.relation companion). Offered only when the settings read defines the key.
    const BGL_LETTERS_KEY = 'bgl.letters';
    // Background Life Rules > Hourly Tracking: this NPC's own bgl.track.hourly (NPC scope only, default Off), written the
    // same way. On makes this NPC's position due once it is a game hour old; Off leaves its Observe or Drive age
    // (bgl.track.max_age_hours, bgl.track.drive_max_age_hours) in charge, which may already be one game hour. The bgl-track
    // worker's next pass still reads it, as the game connection and worker limits allow: the toggle itself reads no
    // position. Offered only when the settings read defines the key.
    const BGL_HOURLY_KEY = 'bgl.track.hourly';
    // Background Life Rules > Home Place: this NPC's own bgl.home (a place name, every scope, default empty), written through
    // PATCH /npc/{id}/settings/bgl.home on its own Save button. An empty field removes the NPC's override, so the profile or
    // Global value (or, with none, where the trip started) applies again. The server matches the name to the location catalog
    // when it is used; a name that matches nothing is stored and ignored. Offered only when the settings read defines the key.
    const BGL_HOME_KEY = 'bgl.home', BGL_HOME_MAX = 100;
    // Background Life Rules > Job Item: this NPC's own bgl.job_item (an item's in-game name, every scope, default empty), what a
    // miner or farmer brings back from a shift. Written like the Home Place, on its own Save button, as free text: the server
    // looks the name up in the game when a shift is paid, and an unknown name pays gold instead. Offered only when a settings
    // read defines the key. The Job itself is a choice, shown with Economy and Relation.
    const BGL_JOB_ITEM_KEY = 'bgl.job_item', BGL_JOB_ITEM_MAX = 100;
    // Background Life Rules > Auto Actions: this NPC's own bgl.auto_actions (NPC scope only, default On, so chim keeps
    // its earlier behaviour), written the same way. Off stops new scheduled Background Life action proposals (travel or
    // trade, as the other rules allow); thoughts and letters stay possible and nothing already under way is cancelled. On
    // changes no Control, Economy or Schedule choice and runs nothing in game itself. Offered only when the settings read
    // defines the key.
    const BGL_AUTO_ACTIONS_KEY = 'bgl.auto_actions';
    // Background Life Rules > encounter consents, in the donor's order after Hourly Tracking: four separate NPC-only
    // booleans (default Off), each written alone through PATCH /npc/{id}/settings/{key} the same way as Auto Actions.
    // Storing one starts no encounter. A rule is offered only once a settings read defines its key; until then it is
    // read-only "Not offered" with no toggle and nothing to write.
    const BGL_ENCOUNTER_RULES = [
        {key:'bgl.encounter.participate',slug:'participate',title:'Combat Participation',sub:'Allow this NPC to be selected for Background Life combat'},
        {key:'bgl.encounter.initiate',slug:'initiate',title:'Initiate Combat',sub:'Allow this NPC to choose Attack NPC'},
        {key:'bgl.encounter.lethal',slug:'lethal',title:'Lethal Outcomes',sub:'Allow this NPC to die in a resolved encounter'},
        {key:'bgl.encounter.loot',slug:'loot',title:'Loot Encounters',sub:'Allow this NPC to take eligible loot after winning'},
    ];
    // A stored letter's courier receipt as the journal reports it (courier_state); any other value, or none, shows no label.
    const BGL_COURIER_LABELS = {queued:'Courier queued',delivered:'Delivered by courier'};
    const BGL_KINDS = {thought:'Thought',diary:'Diary',letter:'Letter',deal:'Deal',move:'Move',inception:'Inception'};
    // BglManager::MAX_INCEPTION.
    const BGL_INCEPTION_MAX = 500;
    // The loaded game, for the live NPC readings in Info (npc-info). ui/public/index.php gives the NPC page's script tag
    // the active playthrough and its load session: data-diary-state local-active | remote | inactive | unavailable, with
    // data-diary-playthrough-id and data-diary-session-id when local-active. Read once, while this script is the current one.
    const LOADED_GAME = (() => {
        const data = document.currentScript?.dataset ?? {};
        const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
        const state = ['local-active','remote','inactive','unavailable'].includes(data.diaryState) ? data.diaryState : 'missing';
        if (state !== 'local-active') return {state};
        return uuid.test(data.diaryPlaythroughId || '') && uuid.test(data.diarySessionId || '')
            ? {state,playthroughId:data.diaryPlaythroughId,sessionId:data.diarySessionId} : {state:'missing'};
    })();
    // The enabled plugins' NPC editor tabs (manifest npc_tab) as {id, plugin, title, icon, url}, from the script tag
    // ui/public/index.php writes. Read once, while this script is the current one.
    const PLUGIN_TABS = (() => {
        try {
            const tabs = JSON.parse(document.currentScript?.dataset.pluginNpcTabs || '[]');
            return Array.isArray(tabs) ? tabs.filter(tab => tab && /^[a-z][a-z0-9-]*$/.test(tab.id) && typeof tab.title === 'string' && typeof tab.url === 'string') : [];
        } catch { return []; }
    })();
    // Shows a stored value so unset, blank, false and zero stay distinguishable.
    const literal = value => {
        if (value === null || value === undefined) return 'None yet';
        if (value === '') return 'Blank';
        if (typeof value === 'object') return JSON.stringify(value);
        return String(value);
    };
    // A stored time as every page shows it: "Dec 21, 2026 5:58 PM", in the viewer's zone.
    const shownDateTime = value => {
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return String(value);
        return date.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})+' '+date.toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit'});
    };
    // A save's name as every page shows it ("Dovahkiin (playing now)"); the short ID only when no label is known.
    const saveChip = item => {
        if (window.SaveLabel) return window.SaveLabel.chip(item);
        const label = typeof item?.label === 'string' ? item.label.trim() : '';
        return (label || 'Save '+String(item?.playthrough_id ?? '').slice(0,8))+(item?.active === true ? ' (playing now)' : '');
    };
    const connectorSource = connector => {
        if (connector.source === 'npc_profile') return 'from the NPC profile';
        if (connector.source === 'global') return 'from Global';
        if (connector.source === 'fallback') return 'built-in fallback connector';
        return 'no profile or Global NPC voice connector chooses one';
    };
    // metadataHost (Edit NPC): base() is the metadata Save would send expected_metadata from, rebase() moves it to a newer
    // record read that differs only in a key written apart from Save (Background Life On/Off).
    const mount = (page,{item = null,mode = 'edit',catalogTags = [],reload = null,voiceFilters = null,metadataHost = null} = {}) => {
        const form = page.querySelector('#record-form');
        if (!form || form.querySelector('[data-npc-editor-panel]')) return null;
        const controls = new Map(), panels = new Map(), buttons = new Map();
        // Set by Profile Versions: whether a restore holds the host Save (exposed as restoreHeld).
        let versionsHeld = () => false;
        // Set by Recent Middle Term Memory (History): memoryDirty while its draft differs or its save is not known to
        // be stored; memoryHeld while its PATCH is out or of unknown outcome, which also holds the NPC Save.
        let memoryDirty = () => false, memoryHeld = () => false, memoryPhase = () => null;
        let profileSaveWitness = null;
        // Set by Background Life: names the write that is out (On/Off or the Letters rule), which also holds the NPC Save; '' when none.
        let bglHeld = () => '';
        let saved = mode === 'create' || !item ? null : item;
        // Under the header only feedback that needs attention shows: unsaved changes, save progress, unknown save
        // outcomes and failed reads. The saved profile, voice and connector (as read until an acknowledged save
        // reloads the record) sit in the Info tab.
        const summary = document.createElement('section');
        summary.className = 'npc-editor-summary'; summary.setAttribute('aria-labelledby','npc-editor-summary-title');
        summary.innerHTML = '<h2 id="npc-editor-summary-title" class="visually-hidden">'+(saved ? 'Save status' : 'New NPC')+'</h2>'
            +(saved ? '<p class="npc-saved-note" data-npc-saved-note hidden></p>' : '')
            +'<p class="npc-draft-status" role="status" data-npc-draft-status></p><div data-npc-outcome></div>';
        const savedBox = document.createElement('section');
        savedBox.className = 'npc-saved-values'; savedBox.setAttribute('aria-labelledby','npc-saved-values-title');
        savedBox.innerHTML = '<h3 id="npc-saved-values-title">Saved values</h3><dl class="npc-saved"><div><dt>Profile</dt><dd data-saved="profile"></dd></div><div><dt>Voice</dt><dd data-saved="voice"></dd></div>'
            +'<div><dt>Voice connector</dt><dd data-saved="connector">Loading…</dd></div></dl>';
        const savedText = name => savedBox.querySelector('[data-saved="'+name+'"]');
        const draftStatus = summary.querySelector('[data-npc-draft-status]'), outcome = summary.querySelector('[data-npc-outcome]');
        const savedNote = summary.querySelector('[data-npc-saved-note]');
        const pageHeading = page.querySelector('.page-heading');
        const heading = page.querySelector('h1');
        // The entity's generic description is replaced by the notes beside each field.
        pageHeading?.classList.add('npc-editor-heading');
        pageHeading?.querySelector('p.muted')?.remove();
        // The title names the NPC under a small "Edit NPC" line, so every tab shows whose record is open; the
        // heading also names the dialog. The character ID is in the Info tab.
        const showTitle = () => {
            if (!heading) return;
            if (!saved && mode === 'create') { heading.textContent = 'Create NPC'; return; }
            if (!saved) return;
            const eyebrow = document.createElement('span'); eyebrow.className = 'npc-editor-eyebrow'; eyebrow.textContent = mode === 'view' ? 'View NPC' : 'Edit NPC';
            const gap = document.createElement('span'); gap.className = 'visually-hidden'; gap.textContent = ': ';
            // The title font has no space glyph, so each word is its own span and the stylesheet spaces them.
            const name = document.createElement('span'); name.className = 'npc-editor-name';
            literal(saved.canonical_name).split(/(\s+)/).filter(Boolean).forEach(part => {
                if (/^\s+$/.test(part)) { name.append(' '); return; }
                const word = document.createElement('span'); word.textContent = part; name.append(word);
            });
            heading.replaceChildren(eyebrow,gap,name);
        };
        showTitle();
        // The NPC's portrait beside the title: the Soulgaze picture chosen for it, else the art on its card in the list
        // under the dialog, else the default art. A picture that does not load (gallery files are served to this
        // machine only) falls back to the default art. The Soulgaze picture is also the face of the Oghma map's centre.
        let soulgazePortrait = '';
        if (heading && saved) {
            const bases = (page.closest('.shell') ?? document.querySelector('.shell[data-api-root]'))?.dataset ?? {};
            const fallback = (bases.uiBase ?? '') + '/assets/npc-default.png';
            const cardArt = page.ownerDocument.querySelector(`.npc-card[data-character-id="${CSS.escape(String(saved.character_id))}"] img.npc-race-art`);
            let source = cardArt?.getAttribute('src') || fallback;
            if (typeof saved.portrait_image_id === 'string' && /^[0-9a-f-]{36}$/.test(saved.portrait_image_id) && bases.apiRoot) {
                source = soulgazePortrait = bases.apiRoot + '/gallery/file/' + saved.portrait_image_id + '?npc_portrait=1';
            }
            const portrait = document.createElement('img');
            portrait.className = 'npc-editor-portrait'; portrait.alt = ''; portrait.width = 52; portrait.height = 52; portrait.decoding = 'async';
            portrait.addEventListener('error',() => { if (!portrait.src.endsWith('/npc-default.png')) portrait.src = fallback; },{once:true});
            portrait.src = source;
            const titleRow = document.createElement('div'); titleRow.className = 'npc-editor-title';
            heading.before(titleRow); titleRow.append(portrait,heading);
        }
        let voiceInfo, observed = null;
        const tabs = document.createElement('div');
        tabs.className = 'npc-editor-tabs'; tabs.setAttribute('role','tablist'); tabs.setAttribute('aria-label','NPC editor categories');
        // The tab row above the form; it holds My tags and the Favorite star only when the header cannot.
        const nav = document.createElement('div'); nav.className = 'npc-editor-nav'; nav.append(tabs);
        form.before(summary,nav);
        form.classList.add('npc-editor-form');
        const footer = form.querySelector('.form-actions');
        footer?.classList.add('npc-editor-actions');
        const rank = label => { const index = fieldOrder.indexOf(label.querySelector('[name]')?.name); return index < 0 ? fieldOrder.length : index; };
        const fields = [...form.children].filter(child => child.tagName === 'LABEL').sort((left,right) => rank(left)-rank(right));
        // An Item NPC (metadata.kind "object", a talking item) gets the Item tab after General, and the tabs that never apply
        // to an item are built but hidden, so every panel the code below fills still exists.
        const itemNpc = (() => {
            let metadata = saved?.metadata;
            if (typeof metadata === 'string') { try { metadata = JSON.parse(metadata); } catch { metadata = null; } }
            return metadata !== null && typeof metadata === 'object' && metadata.kind === 'object';
        })();
        const notForItems = new Set(['sentiments','background-life','plans']);
        // Plugin tabs come after core's own, with Info still last.
        const tabList = [categories[0],...(itemNpc ? [['item','Item','\u{1F3FA}']] : []),...categories.slice(1,-1),
            ...PLUGIN_TABS.map(tab => ['plugin-'+tab.id,tab.title,tab.icon || '']),categories.at(-1)];
        for (const [key,title,glyph] of tabList) {
            const button = document.createElement('button'), icon = document.createElement('span');
            icon.className = 'npc-editor-tab-icon'; icon.setAttribute('aria-hidden','true'); icon.textContent = glyph;
            button.type = 'button'; button.className = 'npc-editor-tab chim-btn-ghost chim-btn-sm';
            // The title and its dirty marker share one label, so eight tabs can stack the icon above whole words.
            const text = document.createElement('span'); text.className = 'npc-editor-tab-label'; text.append(title); if (glyph) button.append(icon); button.append(text); button.id = 'npc-editor-tab-'+key; button.dataset.npcEditorTab = key;
            button.setAttribute('role','tab'); button.setAttribute('aria-controls','npc-editor-panel-'+key); tabs.append(button); buttons.set(key,button);
            const marker = document.createElement('span'); marker.className = 'npc-tab-dirty'; marker.hidden = true;
            marker.innerHTML = ' <span aria-hidden="true">•</span><span class="visually-hidden">(unsaved changes)</span>'; text.append(marker);
            const panel = document.createElement('section');
            panel.id = 'npc-editor-panel-'+key; panel.dataset.npcEditorPanel = key; panel.setAttribute('role','tabpanel'); panel.setAttribute('aria-labelledby',button.id);
            // The selected tab already shows the category, so its heading is for assistive technology only.
            const heading = document.createElement('h2'); heading.className = 'visually-hidden'; heading.textContent = title; panel.append(heading);
            form.insertBefore(panel,footer); panels.set(key,panel);
            if (itemNpc && notForItems.has(key)) button.hidden = true;
        }
        // Save, Cancel and Delete sit beside the title. The buttons stay form-owned (form attribute), so
        // submit, Enter, save-time disabling and the leave guard behave as before.
        if (footer && pageHeading) {
            if (!form.id) form.id = 'record-form';
            for (const control of footer.querySelectorAll('button')) control.setAttribute('form',form.id);
            pageHeading.append(footer);
        }
        // In the dialog the heading sticks under the dialog's own bar, whose height follows its notices.
        const dialog = page.closest('dialog'), bar = dialog?.querySelector('.npc-editor-dialog-bar');
        if (bar && !dialog.dataset.npcBarObserved && typeof ResizeObserver === 'function') {
            dialog.dataset.npcBarObserved = '1';
            new ResizeObserver(() => dialog.style.setProperty('--npc-dialog-bar-h',bar.offsetHeight+'px')).observe(bar);
        }
        for (const label of fields) {
            const control = label.querySelector('[name]');
            if (!control) { panels.get('info').append(label); continue; }
            const key = control.name;
            let group = 'info';
            // Individual Memory Bank joins General only as the schema's boolean (the form's own checkbox); otherwise it stays in Info.
            if (general.has(key) && (key !== 'individual_memory_enabled' || control.type === 'checkbox')) group = 'general';
            else if (roleplay.has(key)) group = 'roleplay';
            else if (backgroundLifeFields.has(key)) group = 'background-life';
            controls.set(key,{control,group});
            if (fieldPlaceholders[key] && 'placeholder' in control && !control.placeholder) control.placeholder = fieldPlaceholders[key];
            if (labels[key] && label.firstChild?.nodeType === 3) label.firstChild.textContent = labels[key]+(label.firstChild.textContent.includes('*') ? ' * ' : ' ');
            // Emptying a field still clears it; the repeated "(leave empty to clear)" hint is dropped. Hints about
            // permissions, such as "(set by the server)", stay.
            for (const hint of label.querySelectorAll(':scope > span.muted')) if (hint.textContent.trim() === '(leave empty to clear)') hint.remove();
            if (group === 'general') {
                // Notes, pickers and previews added beside a General field later land in its cell, so each stays with its field.
                const cell = document.createElement('div'); cell.className = 'npc-field-cell';
                cell.dataset.npcField = key; cell.append(label);
                panels.get(group).append(cell);
            } else panels.get(group).append(label);
            if (labelIcons[key] && label.firstChild?.nodeType === 3) {
                const glyph = document.createElement('span'); glyph.className = 'npc-label-icon'; glyph.setAttribute('aria-hidden','true'); glyph.textContent = labelIcons[key];
                label.prepend(glyph);
            }
        }
        // Info's server-set record facts, grouped where the stored data is placed after them; each read-only number is one line
        // tall. The card layout shows them as Record chips and moves the fields to Advanced › Record times.
        const factLabels = recordFacts.map(key => controls.get(key)?.control).filter(control => control && controls.get(control.name).group === 'info').map(control => {
            if (control.tagName === 'TEXTAREA') { control.rows = 1; control.classList.add('npc-name-input'); }
            return control.closest('label');
        });
        if (factLabels.length) {
            const facts = document.createElement('div'); facts.className = 'npc-info-facts'; facts.setAttribute('role','group'); facts.setAttribute('aria-label','Record details');
            factLabels[0].before(facts);
            // Each fact keeps the editor's field look through the same cell wrapper as General.
            facts.append(...factLabels.map(label => { const cell = document.createElement('div'); cell.className = 'npc-field-cell'; cell.append(label); return cell; }));
        }
        // Donor "Metadata (JSON)" fold (npc_master.php, after Spells): the raw Metadata, Extended data and Plugin-owned
        // data fields move into one closed <details>, each still its own form control with its own label and notes, so
        // Save, the draft check and every write stay as they were. reveal() opens it for native validation and parse errors.
        const rawKeys = ['metadata','extended_data','plugins_data'].filter(key => controls.get(key)?.group === 'info');
        let rawFoldMarker = null;
        if (rawKeys.length) {
            const rawFold = document.createElement('details'); rawFold.className = 'npc-metadata-collapse'; rawFold.dataset.npcMetadataFold = '';
            const rawSummary = document.createElement('summary'); rawSummary.textContent = 'Metadata (JSON)';
            rawFoldMarker = document.createElement('span'); rawFoldMarker.className = 'npc-tab-dirty npc-metadata-dirty'; rawFoldMarker.hidden = true;
            rawFoldMarker.innerHTML = ' <span aria-hidden="true">•</span><span class="visually-hidden">(unsaved changes)</span>'; rawSummary.append(rawFoldMarker);
            const rawBody = document.createElement('div'); rawBody.className = 'npc-metadata-collapse-body';
            const rawLabels = rawKeys.map(key => controls.get(key).control.closest('label'));
            rawLabels[0].before(rawFold);
            rawBody.append(...rawLabels);
            rawFold.append(rawSummary,rawBody);
        }
        // Flags read as switches. Only a stored 0 or 1 gets one; any other stored value keeps its number box as is.
        // Dynamic Profile is not one of them: blank there means Inherit, so it gets its own three-way choice below.
        const flagSwitches = new Map();
        // Other on-screen proxies (header Tags and star, Voice Filter choice) follow their submitted control here too.
        const proxySyncs = [];
        function syncFlags() {
            for (const {box,control,label,tabIndex} of flagSwitches.values()) {
                const usable = ['0','1'].includes(control.value);
                box.hidden = !usable; control.classList.toggle('npc-flag-raw',usable);
                control.tabIndex = usable ? -1 : tabIndex;
                label.htmlFor = usable ? box.id : control.id;
                if (usable) box.checked = control.value === '1';
                box.disabled = control.disabled || control.readOnly;
                const described = control.getAttribute('aria-describedby');
                if (described) box.setAttribute('aria-describedby',described); else box.removeAttribute('aria-describedby');
            }
            for (const sync of proxySyncs) sync();
        }
        for (const key of flagFields) {
            const control = controls.get(key)?.control;
            if (control?.tagName !== 'INPUT' || control.type !== 'number' || !['0','1'].includes(control.value)) continue;
            const label = control.closest('label');
            const box = document.createElement('input'); box.type = 'checkbox'; box.id = 'npc-flag-switch-'+key; box.className = 'npc-flag-switch';
            box.dataset.npcFlagSwitch = key;
            // The label names the switch; the number box it writes is hidden and is what the form sends.
            const tabIndex = control.tabIndex;
            if (!control.id) control.id = 'npc-flag-value-'+key;
            label.htmlFor = box.id; label.classList.add('npc-flag-label'); control.classList.add('npc-flag-raw'); control.tabIndex = -1;
            control.before(box);
            // Written on the switch's own input event, before that event reaches the form and redraws the draft summary.
            const flag = {box,control,label,tabIndex};
            const write = () => {
                if (box.hidden || box.disabled) return;
                const value = box.checked ? '1' : '0';
                if (control.value === value) return;
                control.value = value;
                control.dispatchEvent(new Event('input',{bubbles:true}));
            };
            box.addEventListener('input',write);
            box.addEventListener('change',write);
            new MutationObserver(syncFlags).observe(control,{attributes:true,attributeFilter:['disabled','readonly']});
            control.addEventListener('input',syncFlags);
            flagSwitches.set(key,flag);
        }
        // Individual Memory Bank is the record's own boolean checkbox, drawn like the switches above. It shows the row's
        // top-level individual_memory_enabled (never Extended data); Save sends it only when it differs from the loaded state.
        const memoryBank = controls.get('individual_memory_enabled');
        if (memoryBank?.group === 'general') {
            memoryBank.control.classList.add('npc-flag-switch'); memoryBank.control.dataset.npcIndividualMemory = '';
            memoryBank.control.closest('label').classList.add('npc-flag-label');
        }
        // Dynamic Profile is a three-way choice: empty inherits biography.dynamic.npc_default (Profile, NPC defaults,
        // Global), 1 is Yes and 0 is No. The select keeps the field's name, so saving and the dirty check read it as before.
        const dynamicInput = controls.get('dynamic_profile');
        if (dynamicInput && dynamicInput.control.tagName === 'INPUT' && !dynamicInput.control.readOnly && !dynamicInput.control.disabled) {
            const select = document.createElement('select'); select.name = dynamicInput.control.name; select.dataset.npcDynamicChoice = '';
            for (const [value,text] of [['','Inherit from Profile'],['1','On'],['0','Off']]) {
                const option = document.createElement('option'); option.value = value; option.textContent = text; select.append(option);
            }
            const current = dynamicInput.control.value;
            select.value = current === '1' ? '1' : current === '0' ? '0' : '';
            for (const option of select.options) option.defaultSelected = option.value === select.value;
            dynamicInput.control.replaceWith(select);
            dynamicInput.control = select;
        }
        for (const [key,text] of Object.entries(fieldNotes)) {
            const found = controls.get(key); if (!found) continue;
            const note = document.createElement('p'); note.className = 'muted npc-field-note'; note.id = 'npc-field-note-'+key; note.textContent = text;
            found.control.closest('label').after(note);
            found.control.setAttribute('aria-describedby',[found.control.getAttribute('aria-describedby'),note.id].filter(Boolean).join(' '));
        }
        // Donor header row: "Tags:" and the Favorite star, in the header beside Save. Both are proxies: the record's own tags and
        // npc_favorite controls stay the submitted ones, so Save, the draft check and the leave guard are unchanged.
        const headerProxies = new Map();
        const meta = document.createElement('div'); meta.className = 'npc-editor-meta';
        const tagsControl = controls.get('tags')?.control;
        // A stored multi-line value cannot be shown in one line, so it stays in Info as it is.
        if (tagsControl && !/[\r\n]/.test(tagsControl.value)) {
            const tagsLabel = document.createElement('label'); tagsLabel.className = 'npc-meta-tags'; tagsLabel.htmlFor = 'npc-meta-tags'; tagsLabel.textContent = 'My tags:';
            // Not the Oghma Tags in General: these are the user's own labels for the record.
            const tagsInput = document.createElement('input'); tagsInput.type = 'text'; tagsInput.id = 'npc-meta-tags'; tagsInput.placeholder = 'Add your own tags';
            tagsInput.autocomplete = 'off'; tagsInput.spellcheck = false; tagsInput.dataset.npcTagsProxy = '';
            tagsInput.title = 'Your own labels for this NPC; stored with the record.';
            tagsInput.value = tagsControl.value;
            const write = () => {
                if (tagsInput.disabled || tagsControl.value === tagsInput.value) return;
                tagsControl.value = tagsInput.value;
                tagsControl.dispatchEvent(new Event('input',{bubbles:true}));
            };
            tagsInput.addEventListener('input',write);
            tagsInput.addEventListener('change',write);
            tagsControl.closest('label').hidden = true;
            controls.get('tags').group = 'header';
            meta.append(tagsLabel,tagsInput);
            headerProxies.set('tags',tagsInput);
            proxySyncs.push(() => {
                tagsInput.disabled = tagsControl.disabled || tagsControl.readOnly;
                if (document.activeElement !== tagsInput && tagsInput.value !== tagsControl.value) tagsInput.value = tagsControl.value;
            });
        }
        const favorite = flagSwitches.get('npc_favorite');
        if (favorite) {
            const star = document.createElement('button'); star.type = 'button'; star.className = 'npc-meta-star'; star.dataset.npcFavoriteStar = '';
            star.setAttribute('aria-label','Favorite'); star.title = 'Pin this NPC for quick access.';
            star.innerHTML = '<span aria-hidden="true">★</span>';
            star.addEventListener('click',() => {
                if (favorite.box.hidden || favorite.box.disabled) return;
                favorite.box.checked = !favorite.box.checked;
                favorite.box.dispatchEvent(new Event('input',{bubbles:true}));
            });
            const cell = favorite.label.closest('.npc-field-cell');
            meta.append(star);
            headerProxies.set('npc_favorite',star);
            controls.get('npc_favorite').group = 'header';
            // The star stands in for the Favorite switch, as in the donor's dialog; a stored value other than 0 or 1
            // keeps the Favorite field in General instead.
            proxySyncs.push(() => {
                const usable = !favorite.box.hidden;
                star.hidden = !usable; if (cell) cell.hidden = usable;
                controls.get('npc_favorite').group = usable ? 'header' : 'general';
                star.disabled = favorite.box.disabled;
                star.setAttribute('aria-pressed',String(usable && favorite.box.checked));
            });
        }
        // My tags and the star sit in the header beside Save, so the tab row keeps its whole width.
        if (meta.childElementCount) {
            if (pageHeading && footer?.parentElement === pageHeading) footer.before(meta);
            else nav.append(meta);
        }
        // Voice Filter: the donor's preset select over the server's catalogue (schema voice_filter.options). It writes
        // the existing voicefilter field: None clears it (or keeps a stored "none"). A stored value that is not a
        // catalogue ID keeps its text box, as the server reads an unknown value as none.
        const filterControl = controls.get('voicefilter')?.control;
        const filterOptions = Array.isArray(voiceFilters) ? voiceFilters.filter(option => option && typeof option.id === 'string' && option.id !== '' && typeof option.label === 'string') : [];
        if (filterControl && filterOptions.some(option => option.id === 'none')) {
            const select = document.createElement('select'); select.id = 'npc-voicefilter-choice'; select.className = 'npc-voicefilter-choice'; select.dataset.npcVoicefilterChoice = '';
            for (const option of filterOptions) {
                const choice = new Option(option.label,option.id);
                choice.dataset.description = typeof option.description === 'string' ? option.description : '';
                select.append(choice);
            }
            const description = document.createElement('p'); description.className = 'muted npc-field-note npc-voicefilter-desc'; description.id = 'npc-voicefilter-desc';
            description.setAttribute('role','status'); description.setAttribute('aria-live','polite');
            const label = filterControl.closest('label');
            if (!filterControl.id) filterControl.id = 'npc-voicefilter-value';
            filterControl.before(select);
            (document.getElementById('npc-field-note-voicefilter') || label).after(description);
            select.setAttribute('aria-describedby',['npc-field-note-voicefilter',description.id].filter(id => document.getElementById(id)).join(' '));
            const known = new Set(filterOptions.map(option => option.id));
            const tabIndex = filterControl.tabIndex;
            const write = () => {
                if (select.hidden || select.disabled) return;
                const value = select.value === 'none' ? (filterControl.defaultValue === 'none' ? 'none' : '') : select.value;
                if (filterControl.value === value) return;
                filterControl.value = value;
                filterControl.dispatchEvent(new Event('input',{bubbles:true}));
            };
            select.addEventListener('input',write);
            select.addEventListener('change',write);
            proxySyncs.push(() => {
                const value = filterControl.value;
                const usable = value === '' || known.has(value);
                select.hidden = !usable; filterControl.classList.toggle('npc-flag-raw',usable);
                filterControl.tabIndex = usable ? -1 : tabIndex;
                label.htmlFor = usable ? select.id : filterControl.id;
                select.disabled = filterControl.disabled || filterControl.readOnly;
                if (usable) select.value = value === '' ? 'none' : value;
                description.textContent = usable ? select.selectedOptions[0]?.dataset.description || '' : 'Stored value "'+value+'" is not a preset ID, so no filter is applied. Clear it to choose a preset.';
            });
            label.classList.add('npc-voicefilter-label');
            filterControl.addEventListener('input',syncFlags);
            // The voice preview's "Apply to form" writes the field and announces it with change, not input.
            filterControl.addEventListener('change',syncFlags);
            new MutationObserver(syncFlags).observe(filterControl,{attributes:true,attributeFilter:['disabled','readonly']});
            headerProxies.set('voicefilter',select);
        }
        if (tagsControl) {
            tagsControl.addEventListener('input',syncFlags);
            new MutationObserver(syncFlags).observe(tagsControl,{attributes:true,attributeFilter:['disabled','readonly']});
        }
        syncFlags();
        // Dynamic Profile fields:an inherit/override choice that edits only metadata.dynamic_biography_fields inside the
        // existing Metadata draft, so its stale-change check, dirty state and unrelated keys stay as they are. The key
        // absent means the NPC follows its assigned Profile, then Global; a list (even an empty one) is this NPC's own choice.
        const metadataControl = controls.get('metadata')?.control;
        const dynamicFlag = controls.get('dynamic_profile')?.control;
        if (metadataControl?.tagName === 'TEXTAREA' && dynamicFlag) {
            const dynamicKey = 'dynamic_biography_fields';
            const choices = [['personality','Personality'],['occupation','Occupation'],['speechstyle','Speech Style'],['goals','Goals'],['core','Core'],['appearance','Appearance']];
            const known = new Set(choices.map(([key]) => key));
            const readOnly = mode === 'view' || metadataControl.readOnly || metadataControl.disabled;
            const uid = 'npc-dynamic-fields-'+Math.random().toString(36).slice(2,8);
            const box = document.createElement('fieldset'); box.className = 'npc-dynamic-fields'; box.setAttribute('data-npc-dynamic-fields','');
            box.style.cssText = 'margin:0 0 1rem;padding:.4rem .75rem .5rem';
            // The summary names the group on screen; the legend still names it for assistive technology.
            const legend = document.createElement('legend'); legend.className = 'visually-hidden'; legend.textContent = 'Dynamic Profile fields';
            const explain = document.createElement('p'); explain.className = 'muted npc-field-note'; explain.id = uid+'-note'; explain.style.margin = '0 0 .35rem';
            explain.textContent = 'Picked fields are updated from what this NPC lived while Dynamic Profile is 1. The Backstory is never changed, and each update can be reverted below.';
            const sourceRow = document.createElement('div'); sourceRow.setAttribute('role','radiogroup'); sourceRow.setAttribute('aria-label','Which fields to update');
            sourceRow.style.cssText = 'display:flex;flex-direction:column;gap:.2rem;margin:0 0 .35rem';
            const radio = (value,text) => {
                const option = document.createElement('label'); option.style.cssText = 'display:inline-flex;align-items:center;gap:.4rem;margin:0;width:auto';
                const input = document.createElement('input'); input.type = 'radio'; input.name = uid+'-source'; input.value = value; input.dataset.npcDynamicSource = value;
                option.append(input,text); sourceRow.append(option); return input;
            };
            const inheritRadio = radio('inherit','Use the assigned Profile\'s choice, else Global');
            const overrideRadio = radio('override','Choose fields for this NPC');
            const list = document.createElement('div'); list.id = uid+'-list'; list.setAttribute('role','group'); list.setAttribute('aria-label','Fields for this NPC');
            list.style.cssText = 'display:flex;flex-wrap:wrap;gap:.25rem 1rem;margin:0 0 0 1.4rem';
            overrideRadio.setAttribute('aria-controls',list.id);
            const boxes = new Map();
            for (const [key,title] of choices) {
                const option = document.createElement('label'); option.style.cssText = 'display:inline-flex;align-items:center;gap:.35rem;margin:0;width:auto';
                const input = document.createElement('input'); input.type = 'checkbox'; input.value = key; input.dataset.npcDynamicField = key;
                option.append(input,title); list.append(option); boxes.set(key,input);
            }
            const status = document.createElement('p'); status.className = 'muted npc-field-note'; status.id = uid+'-status'; status.setAttribute('role','status'); status.style.margin = '.35rem 0 0';
            box.setAttribute('aria-describedby',explain.id+' '+status.id);
            box.append(legend,explain,sourceRow,list,status);
            // Keep advanced choices folded unless the metadata needs attention.

            const disclosure = document.createElement('details'); disclosure.className = 'npc-more'; disclosure.dataset.npcDynamicDisclosure = '';
            const disclosureSummary = document.createElement('summary'); disclosureSummary.textContent = 'Dynamic Profile fields';
            disclosure.append(disclosureSummary,box);
            (document.getElementById('npc-field-note-dynamic_profile') || dynamicFlag.closest('label')).after(disclosure);
            // Metadata text: '' is no metadata ({}); anything that is not a JSON object cannot be edited from here.
            const parse = text => {
                if (text.trim() === '') return {value:{}};
                try { const value = JSON.parse(text); return value && typeof value === 'object' && !Array.isArray(value) ? {value} : {error:'The Metadata field (Info tab) is not a JSON object'}; }
                catch { return {error:'The Metadata field (Info tab) is not valid JSON'}; }
            };
            // Absent: inherit. A list of known field names, each once, even empty: this NPC's override. Anything else
            // (null, unknown, repeated or non-text entries) is rejected by the server too, so it freezes the selector and
            // is left untouched for the user to correct in Metadata.
            const stateOf = metadata => {
                if (!Object.prototype.hasOwnProperty.call(metadata,dynamicKey)) return {inherit:true,keys:[]};
                // "skills" was offered before; the server drops it when reading, so it is dropped here too.
                const value = Array.isArray(metadata[dynamicKey]) ? metadata[dynamicKey].filter(entry => entry !== 'skills') : metadata[dynamicKey];
                return Array.isArray(value) && value.every(entry => known.has(entry)) && new Set(value).size === value.length ? {inherit:false,keys:value}
                    : {error:'In Metadata (Info tab), "'+dynamicKey+'" must list only '+[...known].join(', ')+', each at most once, or be removed to use the Profile\'s choice'};
            };
            const read = text => { const parsed = parse(text); return parsed.error ? parsed : {...stateOf(parsed.value),metadata:parsed.value}; };
            const others = metadata => JSON.stringify(Object.keys(metadata).filter(name => name !== dynamicKey).sort().map(name => [name,metadata[name]]));
            const sameSet = (left,right) => left.length === right.length && left.every(key => right.includes(key)) && right.every(key => left.includes(key));
            const sync = () => {
                const state = read(metadataControl.value), problem = state.error;
                const inherit = !problem && state.inherit;
                inheritRadio.checked = inherit; overrideRadio.checked = !problem && !inherit;
                inheritRadio.disabled = overrideRadio.disabled = readOnly || Boolean(problem);
                if (!problem && !inherit) for (const [key,input] of boxes) input.checked = state.keys.includes(key);
                list.hidden = Boolean(problem) || inherit;
                for (const input of boxes.values()) input.disabled = readOnly || Boolean(problem) || inherit;
                const picked = problem || inherit ? [] : state.keys;
                let text;
                if (problem) text = problem+'. Fix it there to use these choices; your Metadata text is kept as typed.';
                else if (inherit) text = 'This NPC follows its assigned Profile\'s Dynamic profile fields setting; a Profile that does not set it uses the Global setting, by default Personality, Occupation, Speech Style and Goals.';
                else if (!picked.length) text = 'This NPC updates no fields, even if its Profile or Global pick some: only recent developments are kept.';
                else text = 'This NPC uses its own choice instead of its Profile\'s or Global: '+choices.filter(([key]) => picked.includes(key)).map(([,title]) => title).join(', ')+'.';
                if (readOnly) text = 'Read-only here. '+text;
                status.textContent = text;
                if (problem) disclosure.open = true;
            };
            const write = () => {
                const state = read(metadataControl.value);
                // A draft that cannot be read is never replaced; the controls return to what it says.
                if (state.error) { sync(); return; }
                const next = {...state.metadata};
                const inherit = inheritRadio.checked;
                if (inherit) delete next[dynamicKey];
                else next[dynamicKey] = choices.map(([key]) => key).filter(key => boxes.get(key).checked);
                // Back to what was loaded (same other keys, same inherit/override and choices): the loaded text returns,
                // so an untouched legacy value, including a missing key, is written back exactly and nothing is unsaved.
                const base = read(metadataControl.defaultValue);
                const restored = !base.error && others(base.metadata) === others(next)
                    && (inherit ? base.inherit : !base.inherit && sameSet(base.keys,next[dynamicKey]));
                metadataControl.value = restored ? metadataControl.defaultValue : JSON.stringify(next,null,2);
                metadataControl.dispatchEvent(new Event('input',{bubbles:true}));
            };
            inheritRadio.addEventListener('change',write);
            overrideRadio.addEventListener('change',write);
            for (const input of boxes.values()) input.addEventListener('change',write);
            // Typing in Metadata, or a draft put back after a check, updates the controls.
            metadataControl.addEventListener('input',sync);
            metadataControl.addEventListener('change',sync);
            sync();
        }
        // Item NPC settings: metadata.private and metadata.talk_while_carried (absent means on). Like Dynamic Profile fields,
        // each switch edits only its own key inside the Metadata draft, so the ordinary Save stores it with expected_metadata,
        // and the server then passes the new values to the game at once. Switching back to the saved state puts back the
        // saved text, so the draft is clean again.
        const itemPanel = panels.get('item');
        if (itemPanel && metadataControl?.tagName === 'TEXTAREA') {
            const objectOf = text => {
                if (text.trim() === '') return {};
                try { const value = JSON.parse(text); return value && typeof value === 'object' && !Array.isArray(value) ? value : null; }
                catch { return null; }
            };
            const sorted = value => JSON.stringify(value,(key,entry) => entry && typeof entry === 'object' && !Array.isArray(entry)
                ? Object.fromEntries(Object.keys(entry).sort().map(name => [name,entry[name]])) : entry);
            const intro = document.createElement('p'); intro.className = 'muted npc-field-note';
            intro.textContent = 'Settings for this talking item. Saved changes reach the game straight away.';
            itemPanel.append(intro);
            const syncs = [];
            for (const [key,title,note,fallback] of [
                ['private','Private','Only you hear it. Other NPCs never know it exists.',false],
                ['talk_while_carried','Talk while carried','When off, it only talks while it lies in the world, never from your inventory.',true]]) {
                const cell = document.createElement('div'); cell.className = 'npc-field-cell'; cell.dataset.npcItemSetting = key;
                const label = document.createElement('label'); label.className = 'npc-flag-label';
                const box = document.createElement('input'); box.type = 'checkbox'; box.className = 'npc-flag-switch'; box.id = 'npc-item-'+key;
                const hint = document.createElement('p'); hint.className = 'muted npc-field-note'; hint.id = box.id+'-note'; hint.textContent = note;
                box.setAttribute('aria-describedby',hint.id);
                label.htmlFor = box.id; label.append(box,title);
                cell.append(label,hint); itemPanel.append(cell);
                const isOn = metadata => fallback ? metadata[key] !== false : metadata[key] === true;
                const sync = () => {
                    const draft = objectOf(metadataControl.value);
                    box.disabled = mode === 'view' || metadataControl.readOnly || metadataControl.disabled || !draft;
                    box.checked = draft ? isOn(draft) : fallback;
                };
                box.addEventListener('change',() => {
                    const draft = objectOf(metadataControl.value), loaded = objectOf(metadataControl.defaultValue);
                    if (!draft || box.disabled) return;
                    if (loaded && isOn(loaded) === box.checked) {
                        if (Object.hasOwn(loaded,key)) draft[key] = loaded[key]; else delete draft[key];
                    } else draft[key] = box.checked;
                    metadataControl.value = loaded && sorted(loaded) === sorted(draft) ? metadataControl.defaultValue : JSON.stringify(draft,null,2);
                    metadataControl.dispatchEvent(new Event('input',{bubbles:true}));
                });
                syncs.push(sync); sync();
            }
            for (const type of ['input','change']) metadataControl.addEventListener(type,() => { for (const sync of syncs) sync(); });
        }
        // Also Heard As: how speech recognition mishears this NPC's name, as a comma list in metadata.heard_as. A transcript
        // spoken near this NPC has each one replaced by the name. Like Item NPC settings it edits only its own key inside
        // the Metadata draft, so the ordinary Save stores it with expected_metadata; going back to the saved list puts
        // back the saved text.
        const nameCell = panels.get('general')?.querySelector(':scope > [data-npc-field="canonical_name"]');
        if (nameCell && metadataControl?.tagName === 'TEXTAREA') {
            const objectOf = text => {
                if (text.trim() === '') return {};
                try { const value = JSON.parse(text); return value && typeof value === 'object' && !Array.isArray(value) ? value : null; }
                catch { return null; }
            };
            const sorted = value => JSON.stringify(value,(key,entry) => entry && typeof entry === 'object' && !Array.isArray(entry)
                ? Object.fromEntries(Object.keys(entry).sort().map(name => [name,entry[name]])) : entry);
            const listOf = metadata => Array.isArray(metadata?.heard_as) ? metadata.heard_as.filter(entry => typeof entry === 'string' && entry.trim()) : [];
            const cell = document.createElement('div'); cell.className = 'npc-field-cell'; cell.dataset.npcHeardAs = '';
            const label = document.createElement('label'); label.htmlFor = 'npc-heard-as';
            label.append('Also Heard As ');
            const input = document.createElement('input'); input.type = 'text'; input.id = 'npc-heard-as'; input.maxLength = 600;
            input.placeholder = 'Mary, Neary';
            const hint = document.createElement('p'); hint.className = 'muted npc-field-note'; hint.id = 'npc-heard-as-note';
            hint.textContent = 'Words speech recognition writes instead of this name, separated by commas. They are replaced by the name when this NPC is nearby.';
            input.setAttribute('aria-describedby',hint.id);
            label.append(input); cell.append(label,hint); nameCell.after(cell);
            const sync = () => {
                const draft = objectOf(metadataControl.value);
                input.disabled = mode === 'view' || metadataControl.readOnly || metadataControl.disabled || !draft;
                if (document.activeElement !== input) input.value = listOf(draft).join(', ');
            };
            input.addEventListener('input',() => {
                const draft = objectOf(metadataControl.value), loaded = objectOf(metadataControl.defaultValue);
                if (!draft || input.disabled) return;
                const list = [...new Set(input.value.split(',').map(entry => entry.trim()).filter(Boolean))];
                if (loaded && JSON.stringify(listOf(loaded)) === JSON.stringify(list)) {
                    if (Object.hasOwn(loaded,'heard_as')) draft.heard_as = loaded.heard_as; else delete draft.heard_as;
                } else if (list.length) draft.heard_as = list; else delete draft.heard_as;
                metadataControl.value = loaded && sorted(loaded) === sorted(draft) ? metadataControl.defaultValue : JSON.stringify(draft,null,2);
                metadataControl.dispatchEvent(new Event('input',{bubbles:true}));
            });
            for (const type of ['input','change']) metadataControl.addEventListener(type,sync);
            input.addEventListener('blur',sync);
            sync();
        }
        // Middle Term Memory and Auto Greeting, the donor's compact General toggles: Inherit, On or Off for this NPC's own
        // memory.middle_term.enabled and dialogue.auto_greeting.enabled in metadata.settings. Like Dynamic Profile fields
        // each edits only its own key inside the existing Metadata draft, so the ordinary Save sends it with
        // expected_metadata and every other key stays as typed. Inherit removes the key (and any other spelling the server
        // reads as it), so the assigned Profile and the levels after it decide. The saved value and its source come from
        // the existing settings GET (setSettings).
        const memoryKey = 'memory.middle_term.enabled', greetingKey = 'dialogue.auto_greeting.enabled';
        const thoughtsKey = 'dialogue.private_thoughts.enabled';
        const autoDiaryKey = 'diary.auto.enabled';
        const sentimentsKey = 'sentiments.enabled';
        // One entry per toggle: {key,name,settings,reported,shown(),sync(),changed()}. settings is undefined while the settings
        // GET is not read yet, null when the read failed or had no usable entry, else {effective,override}.
        const settingToggles = [];
        // The toggles' share of a Metadata change: names of the shown toggles whose choice changed, and whether anything
        // else in the Metadata changed too.
        let settingChange = () => ({names:[],others:false});
        if (metadataControl?.tagName === 'TEXTAREA' && saved && panels.get('general')) {
            const plain = value => value !== null && typeof value === 'object' && !Array.isArray(value);
            // Metadata text or a stored value: '', null and an empty list (the server's legacy empty metadata) are no
            // metadata ({}); anything else but a JSON object cannot be edited here.
            const emptyList = value => Array.isArray(value) && !value.length;
            const parseMetadata = value => {
                if (value === null || value === undefined || emptyList(value)) return {value:{}};
                if (typeof value !== 'string') return plain(value) ? {value} : {error:'The saved metadata is not a JSON object'};
                if (value.trim() === '') return {value:{}};
                try { const parsed = JSON.parse(value); return plain(parsed) || emptyList(parsed) ? {value:plain(parsed) ? parsed : {}} : {error:'The Metadata field (Info tab) is not a JSON object'}; }
                catch { return {error:'The Metadata field (Info tab) is not valid JSON'}; }
            };
            // PHP's trim() and strtolower(), as ConfigManager::normalizeKey and its boolean words use them: only ASCII
            // space, tab, newline, return, NUL and vertical tab are trimmed (never NBSP), and only A-Z are lowered.
            const phpNormal = text => text.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g,'').replace(/[A-Z]/g,letter => letter.toLowerCase());
            // As the server reads a key: any spelling that normalizes to it; the exact key wins, else the first.
            const spellingsOf = (settings,key) => Object.keys(settings).filter(name => phpNormal(name) === key);
            // The server's boolean words (ConfigManager TRUE_WORDS/FALSE_WORDS); anything else is ignored there.
            const asBool = value => {
                if (value === true || value === false) return value;
                if (value === 1 || value === 0) return value === 1;
                if (typeof value !== 'string') return null;
                const word = phpNormal(value);
                return ['1','true','yes','on'].includes(word) ? true : ['0','false','no','off'].includes(word) ? false : null;
            };
            const stable = value => JSON.stringify(value,(key,entry) => plain(entry) ? Object.fromEntries(Object.keys(entry).sort().map(name => [name,entry[name]])) : entry);
            // Everything in the metadata except these settings, so a toggle-only change can be told from other Metadata edits.
            const othersOf = (metadata,keys) => {
                const copy = {...metadata};
                if (plain(copy.settings)) {
                    const settings = {...copy.settings};
                    for (const key of keys) for (const name of spellingsOf(settings,key)) delete settings[name];
                    if (Object.keys(settings).length) copy.settings = settings; else delete copy.settings;
                } else if (Array.isArray(copy.settings) && !copy.settings.length) delete copy.settings;
                return stable(copy);
            };
            const locked = () => mode === 'view' || metadataControl.readOnly || metadataControl.disabled;
            const onOff = value => value ? 'On' : 'Off';
            const levelNames = {npc:'this NPC',profile:'its profile',npc_defaults:'NPC defaults'};
            const sourceText = effective => {
                const id = effective.profile_id;
                if (effective.source === 'npc') return 'set for this NPC';
                if (effective.source === 'profile') {
                    if (!Number.isSafeInteger(id)) return 'from its profile';
                    // Named as the saved Profile row names it: the picker's label, else Profile #id.
                    const name = profileName(id);
                    return name ? 'from profile '+name : 'from Profile #'+id;
                }
                if (effective.source === 'follower_profile') {
                    const name = Number.isSafeInteger(effective.profile_id) ? profileName(effective.profile_id) : '';
                    return 'from the follower profile'+(name ? ' '+name : '')+' (while in your party)';
                }
                if (effective.source === 'npc_defaults') return 'from NPC defaults';
                if (effective.source === 'global') return 'from Global';
                if (effective.source === 'default') return 'built-in default';
                return 'from '+String(effective.source);
            };
            const generalPanel = panels.get('general');
            // Both bard fields share the existing Metadata draft and its conflict-checked Save.
            for (const [key,name] of [['bard.performer','Bard capability'],['bard.singing_voice','ElevenLabs singing voice']]) {
                const singer = key === 'bard.singing_voice';
                const cell = document.createElement('div');
                cell.className = 'npc-field-cell'; cell.dataset.npcBard = key;
                const label = document.createElement('label');
                const field = document.createElement(singer ? 'input' : 'select');
                if (singer) {
                    field.placeholder = 'Original singer';
                    field.maxLength = 128;
                    field.pattern = '[a-zA-Z0-9_\\x2d]*';
                    field.autocomplete = 'off';
                } else {
                    for (const [value,text] of [['','Inherit'],['auto','Follow Only bards sing'],['allow','Always'],['deny','Never']]) {
                        field.add(new Option(text,value));
                    }
                }
                const hint = document.createElement('p');
                hint.className = 'muted npc-field-note';
                label.append(name,field);
                cell.append(label,hint);
                generalPanel.append(cell);
                const read = raw => {
                    const parsed = parseMetadata(raw);
                    const settings = parsed.value?.settings;
                    if (parsed.error || (settings !== undefined && !plain(settings) && !emptyList(settings))) return null;
                    const keys = spellingsOf(settings ?? {},key);
                    const value = keys.length ? settings[Object.hasOwn(settings,key) ? key : keys[0]] : '';
                    return {metadata:parsed.value,value,keys};
                };
                const entry = {key,name,reported:false,shown:() => !cell.hidden,
                    changed:() => read(metadataControl.value)?.value !== read(saved.metadata)?.value,
                    take:response => {
                        const setting = response?.settings?.find(item => item.key === key);
                        entry.reported = !!setting;
                        hint.textContent = setting?.description ?? '';
                    },
                    sync:() => {
                        const draft = read(metadataControl.value);
                        cell.hidden = !entry.reported;
                        field.disabled = locked() || !draft;
                        const value = typeof draft?.value === 'string' ? draft.value : '';
                        if (field.value !== value) field.value = value;
                    }};
                field.addEventListener('input',() => {
                    const draft = read(metadataControl.value);
                    if (!draft || locked() || field.disabled) return;
                    const settings = {...draft.metadata.settings};
                    for (const spelling of draft.keys) delete settings[spelling];
                    if (field.value) settings[key] = field.value;
                    if (Object.keys(settings).length) draft.metadata.settings = settings;
                    else delete draft.metadata.settings;
                    const loaded = parseMetadata(metadataControl.defaultValue);
                    metadataControl.value = !loaded.error && stable(loaded.value) === stable(draft.metadata)
                        ? metadataControl.defaultValue : JSON.stringify(draft.metadata,null,2);
                    metadataControl.dispatchEvent(new Event('input',{bubbles:true}));
                });
                settingToggles.push(entry);
                entry.sync();
            }
            // Shared roleplay guidance for this NPC (the donor's Prompt Head Override with Copy Current): this NPC's own
            // dialogue.npc_roleplay_guidance text in metadata.settings, up to 4,000 characters. No key inherits the shared
            // dialogue.roleplay_guidance of its profile or Global; an explicit blank suppresses it. Copy Current reads what this
            // NPC inherits now (the settings GET's dialogue.roleplay_guidance, which ignores this override) and only stages it
            // in the Metadata draft; the ordinary Save stores it with expected_metadata. Inherit removes the key. For a changed
            // Profile choice it reads that profile's settings; with the profile cleared it asks for a Save first.
            const guidanceEditor = () => {
                const key = 'dialogue.npc_roleplay_guidance', readKey = 'dialogue.roleplay_guidance', MAX = 4000, WAIT_MS = 15000;
                const editBase = page.closest('.shell')?.dataset.apiBase;
                const count = text => [...text].length;
                // ConfigManager's multiline_text rule: tabs and line breaks only; other control characters are refused.
                const badText = text => /[\x00-\x08\x0B-\x1F\x7F-\x9F]/.test(text.replace(/\r\n/g,'\n'));
                const number = value => value.toLocaleString('en-US');
                // kind: inherit (no key), text (a string, '' suppresses), invalid (anything else); error: the draft cannot be edited here.
                const stateOf = parsed => {
                    if (parsed.error) return {error:parsed.error};
                    const metadata = parsed.value, settings = metadata.settings;
                    if (!Object.hasOwn(metadata,'settings') || (Array.isArray(settings) && !settings.length)) return {kind:'inherit',metadata};
                    if (!plain(settings)) return {error:'In Metadata (Info tab), "settings" is not a JSON object'};
                    const names = spellingsOf(settings,key);
                    if (!names.length) return {kind:'inherit',metadata};
                    const raw = settings[Object.hasOwn(settings,key) ? key : names[0]];
                    return {kind:typeof raw === 'string' ? 'text' : 'invalid',raw,metadata,spellings:names.length};
                };
                const same = (left,right) => left.kind === right.kind && (left.kind === 'inherit' || stable(left.raw) === stable(right.raw));
                const draftState = () => stateOf(parseMetadata(metadataControl.value));
                const savedState = () => stateOf(parseMetadata(saved?.metadata));
                const self = {key,name:'Shared roleplay guidance',settings:undefined,reported:false};
                self.changed = () => {
                    const draft = draftState(), base = savedState();
                    return !draft.error && !base.error && !same(draft,base);
                };
                const uid = 'npc-guidance-'+Math.random().toString(36).slice(2,8);
                const cell = document.createElement('div'); cell.className = 'npc-field-cell npc-field-wide npc-memory-cell npc-guidance-cell'; cell.dataset.npcRoleplayGuidance = '';
                const row = document.createElement('div'); row.className = 'npc-memory-row npc-guidance-row'; row.setAttribute('role','group');
                const title = document.createElement('span'); title.className = 'npc-memory-title'; title.id = uid+'-title';
                const titleIcon = document.createElement('span'); titleIcon.className = 'npc-label-icon'; titleIcon.setAttribute('aria-hidden','true'); titleIcon.textContent = '\u{1F51D} ';
                title.append(titleIcon,self.name);
                const hint = document.createElement('span'); hint.className = 'visually-hidden'; hint.id = uid+'-hint';
                hint.textContent = 'Shared guidance placed before the character in this NPC\'s dialogue prompt (Prompt head in Settings). Inherit uses its profile\'s or Global text; Copy Current copies that text here to edit for this NPC; blank text turns it off for this NPC.';
                title.title = hint.textContent;
                const actions = document.createElement('div'); actions.className = 'npc-guidance-actions';
                const button = (text,attr) => { const element = document.createElement('button'); element.type = 'button'; element.className = 'secondary npc-guidance-button'; element.textContent = text; element.dataset[attr] = ''; return element; };
                const copyButton = button('Copy Current','npcGuidanceCopy'), inheritButton = button('Inherit','npcGuidanceInherit');
                actions.append(copyButton,inheritButton);
                const status = document.createElement('p'); status.className = 'muted npc-field-note npc-memory-status'; status.id = uid+'-status';
                status.setAttribute('aria-live','polite'); status.dataset.npcGuidanceStatus = '';
                row.setAttribute('aria-labelledby',title.id); row.setAttribute('aria-describedby',hint.id+' '+status.id);
                row.append(hint,title,actions,status);
                const editor = document.createElement('div'); editor.className = 'npc-guidance-editor'; editor.hidden = true;
                const textLabel = document.createElement('label'); textLabel.className = 'visually-hidden'; textLabel.htmlFor = uid+'-text'; textLabel.textContent = 'Shared roleplay guidance for this NPC';
                const text = document.createElement('textarea'); text.id = uid+'-text'; text.rows = 4; text.className = 'npc-guidance-text'; text.dataset.npcGuidanceText = '';
                text.spellcheck = true; text.placeholder = 'Blank: no shared roleplay guidance for this NPC.';
                const counter = document.createElement('p'); counter.className = 'muted npc-field-note npc-guidance-count'; counter.id = uid+'-count'; counter.dataset.npcGuidanceCount = '';
                text.setAttribute('aria-describedby',counter.id+' '+status.id);
                editor.append(textLabel,text,counter);
                cell.append(row,editor);
                // Shown once the settings read reports the inherited setting, or whenever this NPC (saved or draft) holds an override.
                self.shown = () => {
                    if (self.reported) return true;
                    const draft = draftState(), base = savedState();
                    return draft.kind === 'text' || draft.kind === 'invalid' || base.kind === 'text' || base.kind === 'invalid';
                };
                const place = () => {
                    const after = generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                    if (after) after.after(cell); else generalPanel.append(cell);
                };
                // Copy Current's own read: reads counts them (a newer one, a write or a new record drops an older answer);
                // note is its last outcome, kept until the draft or the read changes.
                let reads = 0, reading = null, note = null;
                const say = (words,kind = '') => { note = {words,kind}; self.sync(); };
                const sourceOf = sourceText;
                const inheritedText = () => {
                    const effective = self.settings?.effective;
                    if (!effective) return self.settings === undefined ? 'Loading what it inherits…' : 'What it inherits could not be read.';
                    return effective.value === '' ? 'Inherits no shared guidance ('+sourceOf(effective)+(effective.source === 'profile' || effective.source === 'npc_defaults' ? ', blank there' : '')+').'
                        : 'Inherits '+number(count(effective.value))+' characters '+sourceOf(effective)+'.';
                };
                const ownText = value => value === '' ? 'blank, so no shared guidance for this NPC' : number(count(value))+' characters for this NPC';
                const profileDraft = () => {
                    const control = controls.get('profile_id')?.control;
                    return !control || control.value === String(saved.profile_id ?? '') ? null : control.value;
                };
                // Why Copy Current cannot run now ('' when it can).
                const copyBlock = draft => {
                    if (locked()) return 'Read-only here.';
                    if (draft.error) return draft.error+'.';
                    if (reading) return 'Reading the current shared guidance…';
                    if (!editBase) return 'This page cannot read settings.';
                    const chosen = profileDraft();
                    if (chosen === '') return 'Save the profile change first: with no profile chosen, Copy Current cannot read what this NPC would inherit until it is saved.';
                    if (chosen !== null && !/^[1-9][0-9]*$/.test(chosen)) return 'The chosen profile cannot be read.';
                    return '';
                };
                const setDisabled = (element,why) => {
                    if (why) { element.setAttribute('aria-disabled','true'); element.title = why; }
                    else { element.removeAttribute('aria-disabled'); element.removeAttribute('title'); }
                };
                const describe = (draft,base) => {
                    if (draft.error) return draft.error+'. Fix it there to use this; your Metadata text is kept as typed.';
                    if (base.error) return base.error+', so the saved guidance cannot be shown.';
                    const parts = [];
                    const chosen = profileDraft();
                    const chosenName = chosen === null ? '' : chosen === '' ? 'no profile' : (profileName(chosen) ? 'profile '+profileName(chosen) : 'Profile #'+chosen);
                    if (draft.kind === 'invalid') parts.push('Stored value '+JSON.stringify(draft.raw)+' is not text'+(same(draft,base) ? ', so it is ignored.' : ', so Save would be refused.')+' Choose Inherit to remove it.');
                    else if (draft.kind === 'text') {
                        const length = count(draft.raw);
                        if (length > MAX) parts.push('Unsaved: '+number(length)+' of '+number(MAX)+' characters, so Save would be refused. Shorten it or choose Inherit.');
                        else if (badText(draft.raw) && !same(draft,base)) parts.push('Unsaved: the text has control characters (other than tabs and line breaks), so Save would be refused. Remove them or choose Inherit.');
                        else if (draft.spellings > 1 && !same(draft,base)) parts.push('Unsaved: the Metadata has more than one spelling of this setting. Edit the text here or choose Inherit to keep one.');
                        else if (same(draft,base)) parts.push('Set: '+ownText(draft.raw)+'.');
                        else parts.push('Unsaved: '+ownText(draft.raw)+' after Save.');
                    } else if (same(draft,base)) parts.push(inheritedText());
                    else parts.push('Unsaved: after Save this NPC inherits again. '+inheritedText());
                    if (!same(draft,base) && base.kind === 'text') parts.push('Saved: '+ownText(base.raw)+'.');
                    if (chosen !== null && draft.kind === 'inherit') parts.push('With '+chosenName+' chosen, its guidance applies after Save.');
                    return parts.join(' ');
                };
                self.sync = () => {
                    if (!form.isConnected) return;
                    if (!self.shown()) { cell.remove(); return; }
                    if (!cell.isConnected) place();
                    const draft = draftState(), base = savedState(), readOnly = locked();
                    cell.dataset.state = draft.error ? 'error' : draft.kind;
                    cell.setAttribute('aria-busy',String(Boolean(reading) || self.settings === undefined));
                    const editing = !draft.error && draft.kind === 'text';
                    editor.hidden = !editing;
                    if (editing && text.value !== draft.raw) text.value = draft.raw;
                    text.readOnly = readOnly;
                    const length = editing ? count(draft.raw) : 0, over = length > MAX;
                    if (over) text.setAttribute('aria-invalid','true'); else text.removeAttribute('aria-invalid');
                    counter.textContent = number(length)+' / '+number(MAX)+' characters'+(editing && draft.raw === '' ? ' · blank turns shared guidance off for this NPC' : '');
                    counter.dataset.kind = over ? 'problem' : '';
                    copyButton.hidden = readOnly;
                    inheritButton.hidden = readOnly || draft.error || draft.kind === 'inherit';
                    setDisabled(copyButton,copyBlock(draft));
                    setDisabled(inheritButton,readOnly ? 'Read-only here.' : '');
                    let words = (readOnly && mode === 'view' ? 'Read-only here. ' : '')+describe(draft,base), kind = '';
                    if (note) { words = note.words+' '+words; kind = note.kind; }
                    else if (reading) { words = 'Reading the current shared guidance… '+words; kind = 'busy'; }
                    const blocked = !draft.error && draft.kind === 'inherit' && !reading && profileDraft() === '' && !readOnly;
                    if (blocked && !note) words += ' Save the profile change first to copy what it would inherit.';
                    if (!note) kind = draft.error || over || (draft.kind === 'invalid') || (editing && badText(draft.raw) && !same(draft,base)) ? 'problem' : self.changed() ? 'draft' : '';
                    status.dataset.kind = kind;
                    if (status.textContent !== words) status.textContent = words;
                };
                // Writes this NPC's override (a string) or removes it (null) in the Metadata draft, as the toggles do: other
                // keys stay as typed, and returning to the loaded value with the same other keys restores the loaded text.
                const stage = value => {
                    const draft = draftState();
                    if (draft.error || locked()) return false;
                    const next = {...draft.metadata};
                    const settings = plain(next.settings) ? {...next.settings} : {};
                    for (const name of spellingsOf(settings,key)) delete settings[name];
                    if (value !== null) settings[key] = value;
                    const loaded = parseMetadata(metadataControl.defaultValue), loadedSettings = loaded.error ? undefined : loaded.value.settings;
                    const loadedEmpty = loaded.error ? false : Object.hasOwn(loaded.value,'settings') && (emptyList(loadedSettings) || (plain(loadedSettings) && !Object.keys(loadedSettings).length));
                    if (Object.keys(settings).length || loadedEmpty) next.settings = settings; else delete next.settings;
                    const loadedState = stateOf(loaded), nextState = stateOf({value:next});
                    const restored = !loadedState.error && !nextState.error && same(loadedState,nextState) && othersOf(loadedState.metadata,[key]) === othersOf(next,[key]);
                    metadataControl.value = restored ? metadataControl.defaultValue : JSON.stringify(next,null,2);
                    metadataControl.dispatchEvent(new Event('input',{bubbles:true}));
                    return true;
                };
                text.addEventListener('input',() => { note = null; if (!stage(text.value)) self.sync(); });
                inheritButton.addEventListener('click',() => {
                    if (inheritButton.getAttribute('aria-disabled') === 'true' || inheritButton.hidden) return;
                    const refocus = document.activeElement === inheritButton || cell.contains(document.activeElement);
                    note = null;
                    if (stage(null) && refocus && !copyButton.hidden) copyButton.focus();
                });
                // The inherited setting from a settings answer: {effective} when usable, else null.
                const usable = (response,check) => {
                    const entry = Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === readKey) : null;
                    const effective = entry?.effective;
                    if (!effective || typeof effective !== 'object' || typeof effective.value !== 'string' || typeof effective.source !== 'string') return null;
                    return check(effective) ? {effective} : false;
                };
                // An NPC answer must describe the profile this editor holds as saved; a profile answer must be that profile's.
                const npcMatches = effective => effective.source !== 'profile' || saved.profile_id === null || saved.profile_id === undefined || saved.profile_id === ''
                    || String(effective.profile_id) === String(saved.profile_id);
                copyButton.addEventListener('click',async () => {
                    const draft = draftState(), why = copyBlock(draft);
                    if (copyButton.hidden) return;
                    if (why) { if (!reading) say(why,'problem'); return; }
                    const chosen = profileDraft(), mine = ++reads, record = saved, typed = metadataControl.value;
                    const url = editBase+(chosen === null ? '/npc/'+encodeURIComponent(saved.character_id) : '/profile/'+encodeURIComponent(chosen))+'/settings';
                    reading = {mine}; note = null; self.sync();
                    let data = null, ok = false;
                    try {
                        const response = await fetch(url,{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(WAIT_MS)});
                        data = await response.json().catch(() => null); ok = response.ok;
                    } catch { data = null; }
                    if (mine !== reads) return;
                    reading = null;
                    if (!form.isConnected || !page.isConnected) return;
                    const refocus = document.activeElement === copyButton || document.activeElement === document.body;
                    // The editor moved on during the read: another record, a save, a draft edit or a new Profile choice.
                    if (saved !== record || saved?.character_id !== record?.character_id) { say('The NPC was saved or reloaded while reading, so nothing was copied. Copy Current again.','problem'); return; }
                    if (metadataControl.value !== typed) { say('The draft changed while reading, so nothing was copied.','problem'); return; }
                    if (profileDraft() !== chosen) { say('The Profile choice changed while reading, so nothing was copied. Copy Current again.','problem'); return; }
                    const taken = ok ? usable(data,chosen === null ? npcMatches : effective => effective.source !== 'profile' || String(effective.profile_id) === chosen) : null;
                    if (taken === false) { say(chosen === null ? 'The saved profile changed since this NPC was opened, so nothing was copied. Reopen it to copy the current text.' : 'The answer was for another profile, so nothing was copied.','problem'); return; }
                    if (!taken) { say('The current shared guidance could not be read, so nothing was copied.'+(chosen === null ? '' : ' Save the Profile choice first, then try again.'),'problem'); return; }
                    if (chosen === null) { self.settings = taken; self.reported = true; }
                    const value = taken.effective.value;
                    if (!stage(value)) { say('Nothing was copied: the Metadata draft cannot be edited here.','problem'); return; }
                    const from = chosen === null ? sourceOf(taken.effective) : 'from '+(profileName(chosen) ? 'profile '+profileName(chosen) : 'Profile #'+chosen)+(taken.effective.source === 'profile' ? '' : ' ('+sourceOf(taken.effective)+')');
                    say(value === '' ? 'Copied: the inherited guidance is blank ('+from+'), so this stays blank for this NPC.' : 'Copied '+number(count(value))+' characters '+from+'. Edit here; Save stores it for this NPC.','done');
                    if (refocus && !editor.hidden) text.focus();
                });
                // A draft edited elsewhere clears Copy Current's last outcome.
                const touched = () => { if (note && note.kind !== 'busy' && document.activeElement !== copyButton) note = null; self.sync(); };
                metadataControl.addEventListener('input',touched);
                metadataControl.addEventListener('change',touched);
                const profileMoved = () => { if (!reading) note = null; self.sync(); };
                controls.get('profile_id')?.control.addEventListener('input',profileMoved);
                controls.get('profile_id')?.control.addEventListener('change',profileMoved);
                // setSettings hands this entry the settings answer (null when the read failed).
                self.take = response => {
                    const taken = usable(response,() => true);
                    self.settings = taken || null;
                    const entry = Array.isArray(response?.settings) ? response.settings.some(setting => setting?.key === key) : null;
                    if (entry) self.reported = true; else if (Array.isArray(response?.settings)) self.reported = false;
                };
                settingToggles.push(self);
            };
            // spec: key, name, icon, attrs (dataset names for the cell, its status and its choices), place(cell),
            // inheritHint and follows (what Inherit falls back to), offNote (after an NPC Off), hint (described, not shown),
            // optional: hidden unless the settings GET reports the key and the Metadata field is editable here.
            const toggle = spec => {
                const key = spec.key;
                const spellings = settings => spellingsOf(settings,key);
                // kind: inherit (no key), on, off, or invalid (a stored value the server ignores); error: the text cannot be edited here.
                const stateOf = parsed => {
                    if (parsed.error) return {error:parsed.error};
                    const metadata = parsed.value, settings = metadata.settings;
                    // An empty settings object can come back from the server as [].
                    if (!Object.hasOwn(metadata,'settings') || (Array.isArray(settings) && !settings.length)) return {kind:'inherit',metadata};
                    if (!plain(settings)) return {error:'In Metadata (Info tab), "settings" is not a JSON object'};
                    const names = spellings(settings);
                    const hasExactKey = Object.hasOwn(settings,key);
                    if (!names.length || (spec.exactBoolean && !hasExactKey)) return {kind:'inherit',metadata};
                    const raw = settings[hasExactKey ? key : names[0]];
                    const value = spec.exactBoolean && typeof raw !== 'boolean' ? null : asBool(raw);
                    return {kind:value === null ? 'invalid' : value ? 'on' : 'off',raw,metadata};
                };
                // The same choice holds the same stored value: a typed word or number is not the same as a JSON boolean.
                const sameChoice = (left,right) => left.kind === right.kind && (left.kind === 'inherit' || stable(left.raw) === stable(right.raw));
                // Why Save would refuse this setting in the draft, as ConfigManager::validateMetadata decides: a spelling whose
                // value is new or changed must hold a JSON boolean (only an untouched stored word or number is kept), and two
                // spellings may not disagree unless both are untouched. '' when Save would accept it.
                const refusal = (draft,base) => {
                    if (draft.error || base.error || !plain(draft.metadata.settings)) return '';
                    const settings = draft.metadata.settings, previous = plain(base.metadata.settings) ? base.metadata.settings : null;
                    if (previous && JSON.stringify(settings) === JSON.stringify(previous)) return '';
                    let first = null;
                    for (const name of spellings(settings)) {
                        const value = settings[name], unchanged = Boolean(previous) && Object.hasOwn(previous,name) && JSON.stringify(previous[name]) === JSON.stringify(value);
                        if (!unchanged && typeof value !== 'boolean') return 'Unsaved: '+JSON.stringify(value)+' is not JSON true or false, so Save would be refused. Choose On or Off here to store it as one, or Inherit to remove it.';
                        if (first && JSON.stringify(first.value) !== JSON.stringify(value) && (!unchanged || !first.unchanged)) return 'Unsaved: the Metadata has differing spellings of this setting, so Save would be refused. Choose Inherit, On or Off here to keep one.';
                        first ??= {value,unchanged};
                    }
                    return '';
                };
                const draftState = () => stateOf(parseMetadata(metadataControl.value));
                const savedState = () => stateOf(parseMetadata(saved?.metadata));
                const self = {key,name:spec.name,settings:undefined,reported:false};
                // Whether this toggle's own choice differs from the saved one (or would be refused by Save).
                self.changed = () => {
                    const draft = draftState(), base = savedState();
                    if (draft.error || base.error) return false;
                    return !sameChoice(draft,base) || Boolean(refusal(draft,base));
                };
                const uid = spec.uid+'-'+Math.random().toString(36).slice(2,8);
                const cell = document.createElement('div'); cell.className = 'npc-field-cell npc-field-wide npc-memory-cell'+(spec.cellClass ? ' '+spec.cellClass : ''); cell.dataset[spec.attrs.cell] = '';
                const row = document.createElement('div'); row.className = 'npc-memory-row';
                const title = document.createElement('span'); title.className = 'npc-memory-title'; title.id = uid+'-title';
                const titleIcon = document.createElement('span'); titleIcon.className = 'npc-label-icon'; titleIcon.setAttribute('aria-hidden','true'); titleIcon.textContent = spec.icon+' ';
                title.append(titleIcon,spec.name);
                const status = document.createElement('p'); status.className = 'muted npc-field-note npc-memory-status'; status.id = uid+'-status';
                status.setAttribute('aria-live','polite'); status.dataset[spec.attrs.status] = '';
                const choice = document.createElement('div'); choice.className = 'npc-memory-choice'; choice.setAttribute('role','radiogroup');
                choice.setAttribute('aria-labelledby',title.id);
                let describedBy = status.id;
                if (spec.hint) {
                    // What the setting does, for the title's tooltip and for screen readers; the compact row shows only its status.
                    const hint = document.createElement('span'); hint.className = 'visually-hidden'; hint.id = uid+'-hint'; hint.textContent = spec.hint;
                    title.title = spec.hint; describedBy = hint.id+' '+status.id; row.append(hint);
                }
                choice.setAttribute('aria-describedby',describedBy);
                const radios = new Map();
                for (const [value,text] of [['inherit','Inherit'],['on','On'],['off','Off']]) {
                    const option = document.createElement('label'); option.className = 'npc-memory-option';
                    const input = document.createElement('input'); input.type = 'radio'; input.name = uid+'-choice'; input.value = value; input.dataset[spec.attrs.choice] = value;
                    const label = document.createElement('span'); label.textContent = text;
                    option.append(input,label); choice.append(option); radios.set(value,input);
                }
                row.prepend(title,choice,status); cell.append(row);
                // An optional toggle shows only once the server reports its setting, and only where the Metadata can be saved.
                // Until then it is kept out of General, so the rows around it stay as they were.
                self.shown = () => !spec.optional || (self.reported && !locked());
                if (self.shown()) spec.place(cell);
                const savedText = (skipOwn = false) => {
                    const effective = self.settings.effective;
                    const skipped = (Array.isArray(effective.ignored) ? effective.ignored : []).filter(level => !(skipOwn && level === 'npc') && levelNames[level]);
                    return onOff(effective.value)+(effective.source === 'default' ? '' : ' · '+sourceText(effective))+(skipped.length ? ' (an invalid value in '+skipped.map(level => levelNames[level]).join(' and ')+' is skipped)' : '');
                };
                // The settings read must describe the metadata this editor holds as saved; otherwise it is out of date.
                const readMatches = base => {
                    const override = self.settings.override;
                    if (!plain(override)) return true;
                    if (base.kind === 'inherit') return override.present === false;
                    if (base.kind === 'invalid') return override.present === true && override.valid === false;
                    return override.present === true && override.valid === true && asBool(override.value) === (base.kind === 'on');
                };
                const describe = (draft,base) => {
                    if (draft.error) return draft.error+'. Fix it there to use this choice; your Metadata text is kept as typed.';
                    if (base.error) return base.error+', so the saved choice cannot be shown. Choosing here edits only this setting in the Metadata draft.';
                    let known = false, unknown = '';
                    if (self.settings === undefined) unknown = 'Loading the saved status…';
                    else if (self.settings === null) unknown = 'The saved status could not be read.';
                    else if (!readMatches(base)) unknown = 'Saved settings changed since this NPC was opened; reopen it to see the current status.';
                    else known = true;
                    const profileControl = controls.get('profile_id')?.control;
                    const profileChanged = profileControl && profileControl.value !== String(saved.profile_id ?? '');
                    // The chosen profile is named as the Profile field's saved summary names one.
                    const chosenProfile = profileChanged ? (profileControl.value === '' ? 'no profile' : (profileName(profileControl.value) ? 'profile '+profileName(profileControl.value) : 'Profile #'+profileControl.value)) : '';
                    const refused = refusal(draft,base);
                    if (refused) return refused+(known ? ' Saved: '+savedText(base.kind === 'invalid')+'.' : ' '+unknown);
                    const raw = draft.kind === 'invalid' ? JSON.stringify(draft.raw) : '';
                    const offNote = draft.kind === 'off' && spec.offNote ? ' '+spec.offNote : '';
                    if (sameChoice(draft,base)) {
                        if (draft.kind === 'inherit') return (known ? 'Inherited: '+savedText() : spec.inheritHint+' '+unknown)
                            +(profileChanged ? (known ? '. ' : ' ')+'With '+chosenProfile+' chosen, its value applies after Save.' : '');
                        if (draft.kind === 'invalid') return 'Stored value '+raw+' is not On or Off, so it is ignored'+(known ? ': '+savedText(true) : '')+'. Choose Inherit to remove it.'+(known ? '' : ' '+unknown);
                        return onOff(draft.kind === 'on')+' · set for this NPC.'+offNote+(known ? '' : ' '+unknown);
                    }
                    const was = known ? ' Saved: '+savedText(base.kind === 'invalid')+'.' : ' '+unknown;
                    if (draft.kind === 'invalid') return 'Unsaved: '+raw+' is not On or Off, so Save would be refused. Choose Inherit, On or Off.';
                    if (draft.kind !== 'inherit') return 'Unsaved: '+onOff(draft.kind === 'on')+' for this NPC after Save.'+offNote+was;
                    if (base.kind === 'invalid') return 'Unsaved: removes the ignored stored value.'+was;
                    return 'Unsaved: after Save this NPC follows '+spec.follows+'.'+was;
                };
                self.sync = () => {
                    if (!form.isConnected) return;
                    if (spec.optional) {
                        if (!self.shown()) { cell.remove(); return; }
                        if (!cell.isConnected) spec.place(cell);
                    } else if (!cell.isConnected) return;
                    const draft = draftState(), base = savedState();
                    // A value Save would refuse checks no choice, so any choice can replace it with a JSON boolean.
                    const refused = Boolean(refusal(draft,base));
                    for (const [value,input] of radios) { input.checked = !draft.error && !refused && draft.kind === value; input.disabled = locked() || Boolean(draft.error); }
                    cell.dataset.state = draft.error ? 'error' : refused ? 'refused' : draft.kind;
                    cell.setAttribute('aria-busy',String(self.settings === undefined));
                    const stale = !draft.error && !base.error && self.settings && !readMatches(base);
                    status.dataset.kind = draft.error || stale || refused ? 'problem' : self.changed() ? 'draft' : '';
                    const text = (mode === 'view' ? 'Read-only here. ' : '')+describe(draft,base);
                    if (status.textContent !== text) status.textContent = text;
                };
                const write = event => {
                    const draft = draftState();
                    // A draft that cannot be read is never replaced; the choice returns to what it says.
                    if (draft.error || locked() || !self.shown() || !event.target.checked) { self.sync(); return; }
                    const picked = event.target.value;
                    // input and change both arrive for one pick; the second finds the draft already written.
                    if (draft.kind === picked && !refusal(draft,savedState())) { self.sync(); return; }
                    const next = {...draft.metadata};
                    const settings = plain(next.settings) ? {...next.settings} : {};
                    for (const name of spellings(settings)) delete settings[name];
                    if (picked !== 'inherit') settings[key] = picked === 'on';
                    const loaded = parseMetadata(metadataControl.defaultValue), loadedSettings = loaded.error ? undefined : loaded.value.settings;
                    // An emptied settings object stays only when the NPC was opened with an empty one ({} or the legacy []);
                    // one emptied by clearing its last override is dropped, so the metadata returns to having no settings.
                    const loadedEmpty = loaded.error ? false : Object.hasOwn(loaded.value,'settings') && (emptyList(loadedSettings) || (plain(loadedSettings) && !Object.keys(loadedSettings).length));
                    if (Object.keys(settings).length || loadedEmpty) next.settings = settings;
                    else delete next.settings;
                    // Back to the loaded choice with the same other keys (the other toggle's included): the loaded text
                    // returns exactly, so nothing is unsaved.
                    const loadedState = stateOf(loaded), nextState = stateOf({value:next});
                    const restored = !loadedState.error && !nextState.error && sameChoice(loadedState,nextState) && othersOf(loadedState.metadata,[key]) === othersOf(next,[key]);
                    metadataControl.value = restored ? metadataControl.defaultValue : JSON.stringify(next,null,2);
                    metadataControl.dispatchEvent(new Event('input',{bubbles:true}));
                    self.sync();
                };
                // Written on the radio's own input event, before that event reaches the form and redraws the editor.
                for (const input of radios.values()) { input.addEventListener('input',write); input.addEventListener('change',write); }
                metadataControl.addEventListener('input',() => self.sync());
                metadataControl.addEventListener('change',() => self.sync());
                settingToggles.push(self);
                return self;
            };
            toggle({key:memoryKey,name:'Recollections',icon:'\u{1F4C3}',uid:'npc-memory',
                attrs:{cell:'npcMemoryToggle',status:'npcMemoryStatus',choice:'npcMemoryChoice'},
                hint:'Keeps a short running summary of what this NPC remembers lately, refreshed in the background from its memory summaries.',
                inheritHint:'Inherits from its profile, NPC defaults, then Global.',follows:'its profile, then NPC defaults, then Global',
                place: cell => {
                    const after = generalPanel.querySelector(':scope > [data-npc-field="dynamic_profile"]'), before = generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                    if (after) after.after(cell); else if (before) before.before(cell); else generalPanel.append(cell);
                }});
            // Short-Term Memory (Compact) (memory.compact_scene_history), named as Settings names it: recent scene
            // summaries before the recent conversation, only when this NPC is in Compact Chat. Shown once the settings GET
            // reports it for this NPC. It sits right after the Middle Term Memory | Individual Memory Bank pair (never between
            // them, which would break the wide-screen pair), so it comes before the Auto Diary rows and Auto Greeting and their
            // order is kept. Off is kept as an explicit false.
            toggle({key:'memory.compact_scene_history',name:'Short-Term Memory (Compact)',icon:'\u{1F5DE}\u{FE0F}',uid:'npc-compact-history',cellClass:'npc-compact-history-cell',optional:true,
                attrs:{cell:'npcCompactHistory',status:'npcCompactHistoryStatus',choice:'npcCompactHistoryChoice'},
                hint:'Adds recent scene summaries before the recent conversation, only in Compact Chat. Other chat modes are unchanged.',
                inheritHint:'Inherits from its profile, NPC defaults, then Global; On by default.',follows:'its profile, then NPC defaults, then Global',
                offNote:'No scene summaries in Compact Chat, even when its profile or Global adds them.',
                place: cell => {
                    const after = generalPanel.querySelector(':scope > [data-npc-field="individual_memory_enabled"]') || generalPanel.querySelector(':scope > [data-npc-memory-toggle]')
                        || generalPanel.querySelector(':scope > [data-npc-field="dynamic_profile"]');
                    const before = generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                    if (after) after.after(cell); else if (before) before.before(cell); else generalPanel.append(cell);
                }});
            // Auto diary card: Auto Diary (diary.auto.enabled), the master switch, then Auto Diary Wait (diary.auto.wait) and
            // Nearby waits & sleeps (diary.auto.nearby), which choose when. Each is this NPC's choice for every playthrough over
            // its profile, NPC Defaults and Global. Placed before Auto Greeting, in this order.
            const beforeGreeting = cell => {
                const before = generalPanel.querySelector(':scope > [data-npc-auto-greeting]') ?? generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                if (before) before.before(cell); else generalPanel.append(cell);
            };
            toggle({key:autoDiaryKey,name:'Auto Diary',icon:'\u{1F4D9}',uid:'npc-auto-diary-setting',cellClass:'npc-auto-diary-setting-cell',optional:true,
                attrs:{cell:'npcAutoDiarySetting',status:'npcAutoDiarySettingStatus',choice:'npcAutoDiarySettingChoice'},
                hint:'Lets this NPC write automatic diary entries in every save. On sends its name and up to 30 of its lines to you to the Diary Connector of its profile (Settings > Profiles), or the global Diary model when the profile has none.',
                inheritHint:'Inherits from its profile, NPC defaults, then Global; Off by default.',follows:'its profile, then NPC defaults, then Global',
                offNote:'Writes no automatic diary, even when its profile is On.',place:beforeGreeting});
            toggle({key:'diary.auto.wait',name:'Auto Diary Wait',icon:'\u{23F3}',uid:'npc-auto-diary-wait',cellClass:'npc-auto-diary-wait-cell',optional:true,
                attrs:{cell:'npcAutoDiaryWait',status:'npcAutoDiaryWaitStatus',choice:'npcAutoDiaryWaitChoice'},
                hint:'While Auto Diary is On: a diary entry after a finished wait with this NPC in your party.',
                inheritHint:'Inherits from its profile, NPC defaults, then Global; On by default.',follows:'its profile, then NPC defaults, then Global',
                offNote:'No diary after waits in your party.',place:beforeGreeting});
            toggle({key:'diary.auto.nearby',name:'Nearby waits & sleeps',icon:'\u{1F9ED}',uid:'npc-auto-diary-nearby',cellClass:'npc-auto-diary-nearby-cell',optional:true,
                attrs:{cell:'npcAutoDiaryNearby',status:'npcAutoDiaryNearbyStatus',choice:'npcAutoDiaryNearbyChoice'},
                hint:'While Auto Diary is On: a diary entry after a finished wait or sleep with this NPC near you but not in your party.',
                inheritHint:'Inherits from its profile, NPC defaults, then Global; On by default.',follows:'its profile, then NPC defaults, then Global',
                offNote:'No diary after waits or sleeps it is only near.',place:beforeGreeting});
            // Auto Greeting (donor salutation_after_a_while): after the Auto Diary rows and before Prompt Head, as in the donor.
            // Profile and NPC scopes
            // only, Off by default; an NPC set to Off stays quiet even when its profile is On.
            toggle({key:greetingKey,name:'Auto Greeting',icon:'\u{1F44B}',uid:'npc-greeting',cellClass:'npc-greeting-cell',optional:true,
                attrs:{cell:'npcAutoGreeting',status:'npcGreetingStatus',choice:'npcGreetingChoice'},
                hint:'Lets this NPC greet you after two full game days apart.',
                inheritHint:'Inherits from its profile, then NPC defaults; Off by default.',follows:'its profile, then NPC defaults, else Off',
                offNote:'Stays quiet even when its profile is On.',
                place: cell => {
                    const before = generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                    if (before) before.before(cell); else generalPanel.append(cell);
                }});
            // Private NPC Thoughts (dialogue.private_thoughts.enabled), right after Auto Greeting: this NPC's own choice over
            // its assigned named profile and Global (Settings > Prompt & Rechat > Dialogue), Off by default. The server never
            // uses NPC defaults for this setting.
            toggle({key:thoughtsKey,name:'Private NPC Thoughts',icon:'\u{1F4AD}',uid:'npc-private-thoughts',cellClass:'npc-private-thoughts-cell',optional:true,exactBoolean:true,
                attrs:{cell:'npcPrivateThoughts',status:'npcPrivateThoughtsStatus',choice:'npcPrivateThoughtsChoice'},
                hint:'Asks for a short private thought during eligible dialogue. The thought is unspoken and can appear in later prompts for this NPC.',
                inheritHint:'Inherits from its assigned profile, then Global; Off by default.',follows:'its assigned profile, then Global, else Off',
                offNote:'Stays off even when its profile or Global is On.',
                place: cell => {
                    const greeting = generalPanel.querySelector(':scope > [data-npc-auto-greeting]');
                    const before = generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                    if (greeting) greeting.after(cell); else if (before) before.before(cell); else generalPanel.append(cell);
                }});
            // Sentiments (sentiments.enabled), the NPC-to-player feelings, right after Private
            // NPC Thoughts: this NPC's own choice over its profile, NPC defaults and Global, On by default. Its learned
            // feelings show in Sentiments > Feelings Toward The Player.
            toggle({key:sentimentsKey,name:'Sentiments',icon:'\u{1F49E}',uid:'npc-sentiments',cellClass:'npc-sentiments-cell',optional:true,exactBoolean:true,
                attrs:{cell:'npcSentiments',status:'npcSentimentsStatus',choice:'npcSentimentsChoice'},
                hint:'Learns 17 feelings toward you from this NPC\'s lines, diaries, thoughts, fights and trades, and adds its sentiment labels to its replies.',
                inheritHint:'Inherits from its profile, NPC defaults, then Global; On by default.',follows:'its profile, then NPC defaults, then Global',
                offNote:'Stays off even when its profile or Global is On.',
                place: cell => {
                    const thoughts = generalPanel.querySelector(':scope > [data-npc-private-thoughts]');
                    const before = generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                    if (thoughts) thoughts.after(cell); else if (before) before.before(cell); else generalPanel.append(cell);
                }});
            guidanceEditor();
            // Context Selections (context.prompt_excluded_sections), the Global and Profile grouped section cards for this NPC.
            // The whole grid is one choice: Inherit (no key in metadata.settings, so its profile, NPC defaults, then Global
            // decide) or Set for this NPC (a list of left-out sections; [] shows every section). A ticked card is shown in the
            // prompt. Like the toggles above it edits only its own key inside the Metadata draft, so the ordinary Save sends it
            // with expected_metadata, Background Life's rebase keeps it and every other key stays as typed; an untouched list
            // keeps its saved order, and going back to the loaded choice puts the loaded text back. The offered sections come
            // only from the settings GET (the setting's json_schema enum). The titles, groups and parent rule below are
            // presentation only, copied from settings.js (sectionCatalog, sectionMask) so the cards read as on Global and
            // Profile; they offer or allow nothing, and an offered section they do not name is shown under "Other sections".
            {
                const make = (tag,attrs = {},...children) => {
                    const node = document.createElement(tag);
                    for (const [name,value] of Object.entries(attrs)) {
                        if (name === 'class') node.className = value; else if (name === 'text') node.textContent = value; else node.setAttribute(name,value);
                    }
                    node.append(...children);
                    return node;
                };
                const contextKey = 'context.prompt_excluded_sections';
                const catalog = [
                    ['Top-level sections',[
                        ['roleplay_instructions','Roleplay instructions','The shared roleplay preamble.'],
                        ['shared_roleplay_guidance','Prompt head','The shared Prompt head from settings.'],
                        ['world','World','Location, place, interior, hold, weather, date and time.'],
                        ['knowledge','Knowledge','The lore selected for the prompt.'],
                        ['first_meeting','First meeting','The note that the NPC and the player have only just met.'],
                        ['nearby_actors','Nearby actors','The people near the NPC.'],
                        ['nearby_creatures','Nearby creatures','Creatures, enemies and bodies near the player.'],
                        ['nearby_items','Crosshair object','The object under the crosshair.'],
                        ['adventuring_party','Adventuring party','The player\'s companions.'],
                        ['points_of_interest','Points of interest','The doors and passages the game lists.'],
                        ['scene_notes','Scene notes','The Director\'s scene notes for the current load.'],
                        ['player_background','Player background','The background the player wrote for their own character.'],
                        ['player_condition','Player condition','How the player looks, judged from the game when they spoke.'],
                        ['player_identity','Player race and gear','The player\'s race, sex and visible gear, read from the game.'],
                        ['player_identity.equipment','Player visible gear','What the player is visibly wearing and wielding.'],
                    ]],
                    ['World details',[
                        ['world.location','Location','The named location.'],
                        ['world.place','Place','Where the player stands relative to a place.'],
                        ['world.location_look','Location look','The stored look of the place.'],
                        ['world.interior','Interior','Whether the scene is indoors.'],
                        ['world.hold','Hold','The hold.'],
                        ['world.weather','Weather','The weather.'],
                        ['world.date','Date','The game date.'],
                        ['world.time','Time of day','The game time of day.'],
                    ]],
                    ['Character subsections',[
                        ['character.basic_summary','Basic summary','The NPC\'s short description and biography.'],
                        ['character.group','Group','The group guidance of the NPC\'s profile.'],
                        ['character.personality','Personality','The NPC\'s personality.'],
                        ['attitude_to_player','Feelings Toward The Player','The feelings toward the player the NPC learned (Sentiments), when it weighs a group order.'],
                        ['character.occupation','Occupation','The NPC\'s occupation.'],
                        ['character.home','Home','The NPC\'s home, as set in Background Life.'],
                        ['character.groups','Factions','The factions the game says the NPC belongs to.'],
                        ['character.listener_skills','Level and skills reading','The game\'s private reading of the NPC\'s own level and skills.'],
                        ['character.speech_style','Speech style','The NPC\'s speech style.'],
                        ['character.goals','Goals','The NPC\'s goals.'],
                        ['character.recent_developments','Recent developments','What has changed for the NPC lately, noted from its memories.'],
                        ['character.middle_term_memory','Recollections','What this NPC remembers lately. Recalled memories stay.'],
                        ['current_quest','Current quest','Title and briefing of an active quest the author cast the NPC in.'],
                        ['quest_topics','Quest topics','Authored topics of an active quest that the NPC gives.'],
                    ]],
                    ['Appearance / state subsections',[
                        ['character.appearance','Appearance','The NPC\'s written appearance.'],
                        ['character.observed_appearance','Observed appearance','The stored look of the NPC, apart from its written appearance.'],
                        ['character.in_sight','In sight','What the NPC can see from its own eyes, from the game scan of its line of sight.'],
                        ['character.equipment','Stored equipment','The NPC\'s stored equipment. Already left out while a current inventory is known.'],
                        ['dialogue_target.equipment','Target equipment','Equipped items the game read for the NPC the player addresses.'],
                        ['inventory','Inventory','The current inventory, with its descriptions-only form.'],
                        ['character.identity','Sex and race','The NPC\'s sex and race.'],
                        ['character.activity','Activity','What the NPC is doing.'],
                        ['character.condition','Condition','The NPC\'s health, stamina and magicka words.'],
                        ['character.spells','Spells','The NPC\'s stored spells.'],
                    ]],
                    ['General instruction subsections',[
                        ['standing_orders','Standing orders','Lasting orders the player gave the NPC that it is still carrying out.'],
                        ['letter_correspondence','Letter correspondence','Letters the player and the NPC exchanged by courier and have not talked through yet.'],
                        ['task_reminders','Task reminders','The author\'s open reminders for the NPC on a direct line.'],
                        ['action_outcomes','Action outcomes','What the game did with the NPC\'s recent actions, and actions it named that were never carried out.'],
                    ]],
                    ['Nearby actor details',[
                        ['nearby_actors.basic_summary','Actor summaries','The player\'s background when known to all, and nearby NPCs\' public summaries.'],
                        ['nearby_actors.appearance','Actor appearance','The player\'s written description for the NPC spoken to, and nearby NPCs\' observable appearance.'],
                        ['nearby_actors.equipment','Actor equipment','Nearby NPCs\' equipped items, with their descriptions.'],
                        ['nearby_actors.equipment_descriptions','Actor equipment descriptions','Descriptions of nearby NPCs\' equipped items. The names stay.'],
                        ['nearby_actors.identity','Actor sex and race','The sex and race of nearby actors.'],
                        ['nearby_actors.current_activity','Actor states','Observed combat and other states of nearby actors.'],
                        ['nearby_actors.power_awareness','Actor power awareness','How strong nearby actors look to the NPC.'],
                    ]],
                    ['Nearby item details',[
                        ['nearby_items.item_descriptions','Item descriptions','Descriptions of the crosshair object and nearby loose objects. The names stay.'],
                        ['nearby_items.crosshair_description','Crosshair description','The description of the object under the crosshair. Its name stays.'],
                        ['ground_items.item_descriptions','Ground item descriptions','Descriptions of nearby loose objects. Their names stay.'],
                    ]],
                ];
                const sectionInfo = new Map(catalog.flatMap(([,items]) => items.map(([id,label,text]) => [id,{label,text}])));
                const sectionLabel = id => sectionInfo.get(id)?.label || id;
                // A parent can hide a section while the child's checkbox keeps the preference for when the parent is shown.
                const maskOf = (id,omitted) => {
                    const parents = [];
                    if (id.startsWith('world.')) parents.push('world');
                    if (id.startsWith('nearby_actors.')) parents.push('nearby_actors');
                    if (id === 'player_background') parents.push('nearby_actors','nearby_actors.basic_summary');
                    if (id === 'nearby_actors.equipment_descriptions') parents.push('nearby_actors.equipment');
                    if (id === 'nearby_items.crosshair_description') parents.push('nearby_items');
                    if (id === 'nearby_items.crosshair_description' || id === 'ground_items.item_descriptions') parents.push('nearby_items.item_descriptions');
                    return parents.find(parent => omitted.includes(parent));
                };
                // The schema's enum, each text entry once, in its order; [] when the read gives none.
                const offeredOf = entry => {
                    const ids = entry?.json_schema?.items?.enum;
                    return Array.isArray(ids) ? [...new Set(ids.filter(id => typeof id === 'string' && id !== ''))] : [];
                };
                // Why the server ignores a stored list (or Save refuses a new one), as ConfigManager validates a
                // prompt_section_list; '' for a list of offered sections, each once.
                const listProblem = (value,ids) => {
                    if (!Array.isArray(value)) return 'is not a list';
                    if (value.some(id => typeof id !== 'string')) return 'has an entry that is not text';
                    if (new Set(value).size !== value.length) return 'names a section twice';
                    const unknown = value.filter(id => !ids.includes(id));
                    return unknown.length ? 'names '+unknown.map(id => JSON.stringify(id)).join(', ')+', not offered by this server' : '';
                };
                const sameSet = (left,right) => left.length === right.length && left.every(id => right.includes(id));
                // The last section list read; kept while a later read is out, so the cards do not flicker.
                let offered = null, builtFor = '';
                // True once a good read lists the settings without this one: the server does not offer it, so the card is left out.
                let absent = false;
                const self = {key:contextKey,name:'Context Selections',settings:undefined,reported:false};
                const uid = 'npc-context-'+Math.random().toString(36).slice(2,8);
                const cell = make('div',{class:'npc-field-cell npc-field-wide npc-context-cell','data-npc-context-selections':''});
                const disclosure = make('details',{class:'npc-more npc-context-more','data-npc-context-disclosure':''});
                const badge = make('span',{class:'npc-context-badge','data-npc-context-badge':''});
                const summaryRow = make('summary',{},make('span',{class:'npc-memory-title',id:uid+'-title'},make('span',{class:'npc-label-icon','aria-hidden':'true',text:'\u{1F9E9} '}),'Context Selections'),' ',badge);
                const explain = make('p',{class:'muted npc-field-note npc-context-note',id:uid+'-note',
                    text:'Clear a checkbox to leave that section out of this NPC\'s dialogue and Rechat prompts. Narrator turns use the narrator\'s own profile instead.'});
                const status = make('p',{class:'muted npc-field-note npc-memory-status npc-context-status',id:uid+'-status','aria-live':'polite','data-npc-context-status':''});
                const choice = make('div',{class:'npc-memory-choice',role:'radiogroup','aria-labelledby':uid+'-title','aria-describedby':explain.id+' '+status.id});
                const radios = new Map();
                for (const [value,text] of [['inherit','Inherit'],['set','Set for this NPC']]) {
                    const input = make('input',{type:'radio',name:uid+'-choice',value,'data-npc-context-choice':value});
                    choice.append(make('label',{class:'npc-memory-option'},input,make('span',{text})));
                    radios.set(value,input);
                }
                const gridSummary = make('p',{class:'npc-context-summary','data-npc-context-summary':''});
                const grid = make('div',{class:'npc-context-wrap',id:uid+'-grid',role:'group','aria-label':'Context Selections: ticked sections are shown','aria-describedby':status.id,'data-npc-context-grid':''},gridSummary);
                radios.get('set').setAttribute('aria-controls',grid.id);
                disclosure.append(summaryRow,make('div',{class:'npc-context-body'},explain,make('div',{class:'npc-memory-row'},choice,status),grid));
                cell.append(disclosure);
                const place = () => {
                    const after = generalPanel.querySelector(':scope > [data-npc-field="prompt_head"]');
                    if (after) after.after(cell); else generalPanel.append(cell);
                };
                const boxes = new Map();
                const buildGrid = () => {
                    for (const node of [...grid.children]) if (node !== gridSummary) node.remove();
                    boxes.clear();
                    const ids = new Set(offered);
                    const groups = [...catalog.map(([title,items]) => [title,items.map(([id]) => id).filter(id => ids.has(id))]),
                        ['Other sections',offered.filter(id => !sectionInfo.has(id))]].filter(([,list]) => list.length);
                    let index = 0;
                    for (const [title,list] of groups) {
                        const cards = make('div',{class:'npc-context-grid'});
                        for (const id of list) {
                            const boxId = uid+'-part-'+(index++);
                            const input = make('input',{type:'checkbox',id:boxId,value:id,'data-npc-context-section':id,'aria-describedby':boxId+'-desc '+boxId+'-mask'});
                            const mask = make('span',{class:'npc-context-desc npc-context-mask',id:boxId+'-mask','data-npc-context-mask':''});
                            cards.append(make('label',{class:'npc-context-card',for:boxId},input,make('span',{},
                                make('span',{class:'npc-context-label',text:sectionLabel(id)}),
                                make('span',{class:'npc-context-desc',id:boxId+'-desc',text:sectionInfo.get(id)?.text || 'A prompt section this server offers.'}),mask)));
                            // Written on the box's own input event, before that event reaches the form and redraws the editor.
                            input.addEventListener('input',pickBox); input.addEventListener('change',pickBox);
                            boxes.set(id,{input,mask});
                        }
                        grid.append(make('fieldset',{class:'npc-context-group'},make('legend',{class:'npc-context-title',text:title}),cards));
                    }
                    builtFor = JSON.stringify(offered);
                };
                const stateOf = parsed => {
                    if (parsed.error) return {error:parsed.error};
                    const metadata = parsed.value, settings = metadata.settings;
                    if (!Object.hasOwn(metadata,'settings') || emptyList(settings)) return {kind:'inherit',metadata};
                    if (!plain(settings)) return {error:'In Metadata (Info tab), "settings" is not a JSON object'};
                    const names = spellingsOf(settings,contextKey);
                    if (!names.length) return {kind:'inherit',metadata};
                    // As the server reads it: the exact key wins, else the first spelling.
                    const raw = settings[Object.hasOwn(settings,contextKey) ? contextKey : names[0]];
                    // Before the first read only the shape can be checked; the server's enum decides the rest.
                    const problem = listProblem(raw,offered || (Array.isArray(raw) ? raw : []));
                    return problem ? {kind:'invalid',raw,problem,metadata} : {kind:'set',raw,metadata};
                };
                const draftState = () => stateOf(parseMetadata(metadataControl.value));
                const savedState = () => stateOf(parseMetadata(saved?.metadata));
                const loadedState = () => stateOf(parseMetadata(metadataControl.defaultValue));
                // The same choice holds the same stored list, in the same order.
                const sameChoice = (left,right) => left.kind === right.kind && (left.kind === 'inherit' || stable(left.raw) === stable(right.raw));
                // Why Save would refuse this setting in the draft, as ConfigManager::validateMetadata decides; '' when it would accept it.
                const refusal = (draft,base) => {
                    if (draft.error || base.error || !plain(draft.metadata.settings)) return '';
                    const settings = draft.metadata.settings, previous = plain(base.metadata.settings) ? base.metadata.settings : null;
                    if (previous && JSON.stringify(settings) === JSON.stringify(previous)) return '';
                    let first = null;
                    for (const name of spellingsOf(settings,contextKey)) {
                        const value = settings[name], unchanged = Boolean(previous) && Object.hasOwn(previous,name) && JSON.stringify(previous[name]) === JSON.stringify(value);
                        const problem = offered ? listProblem(value,offered) : '';
                        if (!unchanged && problem) return 'Unsaved: the list in Metadata '+problem+', so Save would be refused. Choose Inherit, or Set for this NPC to store a clean list.';
                        if (first && JSON.stringify(first.value) !== JSON.stringify(value) && (!unchanged || !first.unchanged)) return 'Unsaved: the Metadata has differing spellings of this setting, so Save would be refused. Choose Inherit or Set for this NPC to keep one.';
                        first ??= {value,unchanged};
                    }
                    return '';
                };
                self.changed = () => {
                    const draft = draftState(), base = savedState();
                    return !draft.error && !base.error && (!sameChoice(draft,base) || Boolean(refusal(draft,base)));
                };
                self.shown = () => self.reported;
                // The settings read must describe the metadata this editor holds as saved; otherwise it is out of date.
                const readMatches = base => {
                    const override = self.settings?.override;
                    if (!plain(override)) return true;
                    if (base.kind === 'inherit') return override.present === false;
                    if (base.kind === 'invalid') return override.present === true && override.valid === false;
                    return override.present === true && override.valid === true && stable(override.value) === stable(base.raw);
                };
                const profileDraft = () => {
                    const control = controls.get('profile_id')?.control;
                    if (!control || control.value === String(saved.profile_id ?? '')) return '';
                    return control.value === '' ? 'no profile' : profileName(control.value) ? 'profile '+profileName(control.value) : 'Profile #'+control.value;
                };
                // What this NPC inherits, only where the read reports exactly that: the saved metadata has no usable list
                // of this NPC's own, the read is current and its value does not come from this NPC. Otherwise null: the
                // effective value would be this NPC's own list, or out of date, so it is never shown as inherited.
                // A stored list the server cannot use leaves nothing out (PromptContextSelection), shown as such.
                const inheritedOf = base => {
                    const read = self.settings;
                    if (!read || !offered || base.error || base.kind === 'set' || !readMatches(base) || read.effective.source === 'npc') return null;
                    const problem = listProblem(read.effective.value,offered);
                    return {omitted:problem ? [] : read.effective.value,problem};
                };
                const count = omitted => {
                    const shown = offered.filter(id => !omitted.includes(id) && !maskOf(id,omitted)).length;
                    return shown+' of '+offered.length+' sections shown';
                };
                const savedText = base => {
                    const effective = self.settings.effective, problem = listProblem(effective.value,offered);
                    const skipped = (Array.isArray(effective.ignored) ? effective.ignored : []).filter(level => !(base.kind === 'invalid' && level === 'npc') && levelNames[level]);
                    return count(problem ? [] : effective.value)+' · '+sourceText(effective)+(problem ? ' (that list '+problem+', so nothing is left out)' : '')
                        +(skipped.length ? ' (an invalid value in '+skipped.map(level => levelNames[level]).join(' and ')+' is skipped)' : '');
                };
                const editable = () => !locked() && Boolean(offered) && !(plain(self.settings) && self.settings.override === null);
                const describe = (draft,base) => {
                    const read = self.settings;
                    if (draft.error) return draft.error+'. Fix it there to use this choice; your Metadata text is kept as typed.';
                    if (base.error) return base.error+', so the saved choice cannot be shown. Choosing here edits only this setting in the Metadata draft.';
                    if (!offered) return read === undefined ? 'Loading the sections this server offers…'
                        : 'The sections this server offers could not be read, so this choice cannot be shown or changed here. Your Metadata text is kept as typed.';
                    let known = false, unknown = '';
                    if (read === undefined) unknown = 'Loading the saved status…';
                    else if (read === null) unknown = 'The saved status could not be read.';
                    else if (!readMatches(base)) unknown = 'Saved settings changed since this NPC was opened; reopen it to see the current status.';
                    else known = true;
                    if (known && read.override === null) return 'This server does not let an NPC set its own Context Selections. Applies: '+savedText(base)+'.';
                    const refused = refusal(draft,base);
                    if (refused) return refused+(known ? ' Saved: '+savedText(base)+'.' : ' '+unknown);
                    const chosen = profileDraft(), after = chosen ? ' With '+chosen+' chosen, its selection applies after Save.' : '';
                    const all = list => list.length ? '' : ' Every section is shown, even where its profile or Global leave some out.';
                    if (sameChoice(draft,base)) {
                        if (draft.kind === 'inherit') return (known ? 'Inherited: '+savedText(base)+'.' : 'Inherits from its profile, NPC defaults, then Global. '+unknown)+after;
                        if (draft.kind === 'invalid') return 'The stored list '+draft.problem+', so it is ignored'+(known ? '. Applies: '+savedText(base) : '')
                            +'. Choose Inherit to remove it, or Set for this NPC to replace it.'+(known ? '' : ' '+unknown);
                        return 'Set for this NPC: '+count(draft.raw)+'.'+all(draft.raw)+(known ? '' : ' '+unknown);
                    }
                    const was = known ? ' Saved: '+savedText(base)+'.' : ' '+unknown;
                    if (draft.kind === 'invalid') return 'Unsaved: the list in Metadata '+draft.problem+'. Choose Inherit, or Set for this NPC.'+was;
                    if (draft.kind === 'set') return 'Unsaved: '+count(draft.raw)+' for this NPC after Save.'+all(draft.raw)+was;
                    if (base.kind === 'invalid') return 'Unsaved: removes the ignored stored list, so this NPC inherits.'+was+after;
                    // The read reports this NPC's own list, so what it would inherit is not known until Save.
                    return 'Unsaved: after Save this NPC follows its profile, NPC defaults, then Global; the inherited sections are shown once saved.'+was+after;
                };
                let wasProblem = false;
                self.sync = () => {
                    if (!form.isConnected) return;
                    if (absent) { cell.remove(); return; }
                    if (!cell.isConnected) place();
                    if (offered && builtFor !== JSON.stringify(offered)) buildGrid();
                    const draft = draftState(), base = savedState(), read = self.settings;
                    const refused = refusal(draft,base), canWrite = editable();
                    // A choice Save would refuse checks neither option, so either can replace it.
                    const kind = draft.error || refused ? null : draft.kind;
                    for (const [value,input] of radios) { input.checked = kind === value; input.disabled = !canWrite || Boolean(draft.error); }
                    // The cards show this NPC's list in the draft, else the inherited one the read reports (read-only), else nothing.
                    const inherited = kind === 'inherit' && offered ? inheritedOf(base) : null;
                    const omitted = kind === 'set' && offered ? draft.raw : inherited ? inherited.omitted : null;
                    grid.hidden = !omitted;
                    grid.dataset.mode = kind === 'set' ? 'set' : 'inherited';
                    for (const [id,{input,mask}] of boxes) {
                        input.checked = omitted ? !omitted.includes(id) : true;
                        input.disabled = !(kind === 'set' && canWrite);
                        const parent = omitted ? maskOf(id,omitted) : null;
                        mask.textContent = parent ? 'Hidden by '+sectionLabel(parent)+'.' : ''; mask.hidden = !parent;
                    }
                    gridSummary.textContent = omitted ? (kind === 'set' ? 'This NPC: ' : 'Inherited, read-only here: ')+count(omitted)+'.' : '';
                    cell.setAttribute('aria-busy',String(read === undefined));
                    const stale = !draft.error && !base.error && plain(read) && !readMatches(base);
                    const problem = Boolean(draft.error || base.error || refused || stale || kind === 'invalid' || (read === null && !offered));
                    const changed = self.changed();
                    cell.dataset.state = draft.error ? 'error' : refused ? 'refused' : draft.kind;
                    status.dataset.kind = problem ? 'problem' : changed ? 'draft' : '';
                    const text = (locked() ? 'Read-only here. ' : '')+describe(draft,base);
                    if (status.textContent !== text) status.textContent = text;
                    badge.textContent = problem ? 'Needs attention' : !offered ? 'Loading…' : changed ? 'Unsaved' : kind === 'set' ? 'Set for this NPC' : 'Inherited';
                    badge.dataset.kind = status.dataset.kind;
                    // Opens once when it needs attention; the user can fold it again.
                    if (problem && !wasProblem) disclosure.open = true;
                    wasProblem = problem;
                };
                // Writes the draft with this setting's list (null: Inherit). An existing exact key keeps its place; other
                // spellings go. Back to the loaded choice with the same other keys, the loaded text returns exactly.
                const commit = (draft,list) => {
                    const next = {...draft.metadata};
                    const settings = plain(next.settings) ? {...next.settings} : {};
                    for (const name of spellingsOf(settings,contextKey)) if (list === null || name !== contextKey) delete settings[name];
                    if (list !== null) settings[contextKey] = list;
                    const loaded = parseMetadata(metadataControl.defaultValue), loadedSettings = loaded.error ? undefined : loaded.value.settings;
                    const loadedEmpty = !loaded.error && Object.hasOwn(loaded.value,'settings') && (emptyList(loadedSettings) || (plain(loadedSettings) && !Object.keys(loadedSettings).length));
                    if (Object.keys(settings).length || loadedEmpty) next.settings = settings; else delete next.settings;
                    const before = loadedState(), after = stateOf({value:next});
                    const restored = !before.error && !after.error && before.kind === after.kind
                        && (before.kind === 'inherit' || (before.kind === 'set' && sameSet(before.raw,after.raw)))
                        && othersOf(before.metadata,[contextKey]) === othersOf(next,[contextKey]);
                    metadataControl.value = restored ? metadataControl.defaultValue : JSON.stringify(next,null,2);
                    metadataControl.dispatchEvent(new Event('input',{bubbles:true}));
                    self.sync();
                };
                const pickChoice = event => {
                    const draft = draftState();
                    if (!event.target.checked || draft.error || !editable()) { self.sync(); return; }
                    const picked = event.target.value;
                    // input and change both arrive for one pick; the second finds the draft already written.
                    if (draft.kind === picked && !refusal(draft,savedState())) { self.sync(); return; }
                    if (picked === 'inherit') { commit(draft,null); return; }
                    // Set starts from this NPC's loaded list, else the inherited one the read reports for the saved profile,
                    // else the usable part of an ignored list, else [] (every section shown).
                    const loaded = loadedState(), inherited = profileDraft() ? null : inheritedOf(savedState());
                    let start = [];
                    if (draft.kind === 'set') start = [...draft.raw];
                    else if (!loaded.error && loaded.kind === 'set') start = [...loaded.raw];
                    else if (inherited && !inherited.problem) start = [...inherited.omitted];
                    else if (draft.kind === 'invalid' && Array.isArray(draft.raw)) start = [...new Set(draft.raw.filter(id => typeof id === 'string' && offered.includes(id)))];
                    commit(draft,start);
                };
                // A cleared card adds its section at the end of the list; a ticked one leaves, so the rest keep their order.
                function pickBox(event) {
                    const draft = draftState(), id = event.target.value;
                    if (draft.error || draft.kind !== 'set' || !editable() || refusal(draft,savedState())) { self.sync(); return; }
                    const list = event.target.checked ? draft.raw.filter(entry => entry !== id) : draft.raw.includes(id) ? draft.raw : [...draft.raw,id];
                    if (stable(list) === stable(draft.raw)) { self.sync(); return; }
                    commit(draft,list);
                }
                for (const input of radios.values()) { input.addEventListener('input',pickChoice); input.addEventListener('change',pickChoice); }
                metadataControl.addEventListener('input',() => self.sync());
                metadataControl.addEventListener('change',() => self.sync());
                new MutationObserver(() => self.sync()).observe(metadataControl,{attributes:true,attributeFilter:['disabled','readonly']});
                // The settings GET (setSettings): the offered sections, the saved value and its source. null: the read failed.
                self.take = response => {
                    if (!Array.isArray(response?.settings)) { self.settings = null; return; }
                    const entry = response.settings.find(setting => setting?.key === contextKey);
                    absent = !entry; self.reported = Boolean(entry);
                    if (!entry) { self.settings = null; return; }
                    const ids = offeredOf(entry);
                    if (ids.length) offered = ids;
                    const effective = entry.effective;
                    self.settings = ids.length && plain(effective) && typeof effective.source === 'string' && Object.hasOwn(effective,'value')
                        // override null: the server does not let an NPC set it; anything else unusable is not compared.
                        ? {effective,override:entry.override === null ? null : plain(entry.override) ? entry.override : undefined} : null;
                };
                // Placed now so General keeps its layout; the first refresh (after the mount) fills it in.
                place();
                settingToggles.push(self);
            }
            settingChange = () => {
                const draft = parseMetadata(metadataControl.value), base = parseMetadata(saved?.metadata);
                if (draft.error || base.error) return {names:[],others:false};
                const shown = settingToggles.filter(entry => entry.shown()), keys = shown.map(entry => entry.key);
                return {names:shown.filter(entry => entry.changed()).map(entry => entry.name),others:othersOf(draft.value,keys) !== othersOf(base.value,keys)};
            };
        }
        // Profile LLMs, the donor's one-line strip by the Profile row: the saved connector each chat mode resolves to for
        // this NPC, read-only. It comes from the same settings GET (setSettings): its connectors object as
        // EntityEditor::conversationConnectors reports every user-defined chat mode (keyed by mode key, with mode_name, in
        // list order) with ConnectorReadiness status; the NPC's profile may choose its own connector for a mode. Only
        // connector names, their source and readiness are shown; nothing is tested and no key is read or shown. The Diary
        // slot follows the chat modes when the read reports connectors.diary_connector_id: diaries use only the assigned
        // profile's Diary connector, with no dialogue, Global or NPC Defaults fallback. The donor's formatter slot has no
        // runtime reader here, so it is not shown.
        // [summary key, mode key, name, icon] per chat mode, from the latest read (setSettings); empty until then.
        let llmSlots = [];
        const diarySlot = ['diary_connector_id','diary','Diary','\u{1F4D3}'];
        // undefined: not read yet (or being read again); null: the read failed or had no usable slots; else {slot: summary}.
        let llmConnectors;
        // The Diary summary from the same read. undefined: loading, or an older read without it (Diary is not shown);
        // null: reported but unusable; else its summary.
        let llmDiary;
        let llmSync = () => {};
        if (saved && panels.get('general')) {
            const uid = 'npc-llms-'+Math.random().toString(36).slice(2,8);
            const cell = document.createElement('div'); cell.className = 'npc-field-cell npc-field-wide npc-llm-cell'; cell.dataset.npcProfileLlms = '';
            const row = document.createElement('div'); row.className = 'npc-llm-row'; row.setAttribute('role','group');
            const title = document.createElement('span'); title.className = 'npc-llm-title'; title.id = uid+'-title';
            const titleIcon = document.createElement('span'); titleIcon.className = 'npc-label-icon'; titleIcon.setAttribute('aria-hidden','true'); titleIcon.textContent = '\u{1F50C}';
            title.append(titleIcon,'Profile LLMs');
            const list = document.createElement('ul'); list.className = 'npc-llm-list'; list.dataset.npcLlmList = '';
            const items = new Map();
            // One list item per slot; chat mode items are made as reads report their modes.
            const makeItem = ([slot,mode,name,icon]) => {
                const entry = document.createElement('li'); entry.className = 'npc-llm-item'; entry.dataset.npcLlm = mode; entry.title = name;
                const glyph = document.createElement('span'); glyph.className = 'npc-label-icon'; glyph.setAttribute('aria-hidden','true'); glyph.textContent = icon;
                const spoken = document.createElement('span'); spoken.className = 'visually-hidden'; spoken.textContent = name+': ';
                const text = document.createElement('span'); text.className = 'npc-llm-name';
                const tag = document.createElement('span'); tag.className = 'npc-llm-tag'; tag.hidden = true;
                entry.append(glyph,spoken,text,tag);
                const item = {entry,spoken,text,tag,name,mode};
                items.set(slot,item);
                return item;
            };
            // Diary joins the list only once a read reports it.
            makeItem(diarySlot);
            // The chat mode items follow the latest read: one per mode, in its order, before Diary.
            const placeModes = () => {
                for (const [slot,item] of [...items]) {
                    if (slot !== diarySlot[0] && !llmSlots.some(([key]) => key === slot)) { item.entry.remove(); items.delete(slot); }
                }
                const diaryEntry = items.get(diarySlot[0]).entry;
                for (const spec of llmSlots) {
                    const item = items.get(spec[0]) || makeItem(spec);
                    item.name = spec[2]; item.spoken.textContent = spec[2]+': ';
                    list.insertBefore(item.entry,diaryEntry.isConnected ? diaryEntry : null);
                }
            };
            const status = document.createElement('p'); status.className = 'muted npc-field-note npc-llm-status'; status.id = uid+'-status';
            status.setAttribute('aria-live','polite'); status.dataset.npcLlmStatus = '';
            row.setAttribute('aria-labelledby',title.id); row.setAttribute('aria-describedby',status.id);
            row.append(title,list,status); cell.append(row);
            const generalPanel = panels.get('general');
            const profileRow = generalPanel.querySelector(':scope > [data-npc-field="profile_id"]');
            if (profileRow) profileRow.after(cell); else generalPanel.prepend(cell);
            const join = names => names.length < 2 ? names.join('') : names.slice(0,-1).join(', ')+' and '+names.at(-1);
            // Named as the Middle Term Memory status names a profile: the picker's label, else Profile #id.
            const sourceName = connector => {
                if (connector.source === 'npc_profile') {
                    const name = Number.isSafeInteger(connector.profile_id) ? profileName(connector.profile_id) : null;
                    return name ? 'profile '+name : Number.isSafeInteger(connector.profile_id) ? 'Profile #'+connector.profile_id : 'its profile';
                }
                if (connector.source === 'global') return 'Global';
                return String(connector.source);
            };
            // A read describes the profile this editor holds as saved: an assigned-profile route names that profile.
            const readMatches = () => llmSlots.every(([slot]) => {
                const connector = llmConnectors[slot];
                return connector.source !== 'npc_profile' || String(connector.profile_id) === String(saved.profile_id ?? '');
            }) && (!llmDiary || llmDiary.source !== 'npc_profile' || String(llmDiary.profile_id ?? '') === String(saved.profile_id ?? ''));
            const profileLabel = id => profileName(id) ? 'profile '+profileName(id) : 'Profile #'+id;
            const draftNote = () => {
                const profileControl = controls.get('profile_id')?.control;
                if (!profileControl || profileControl.value === String(saved.profile_id ?? '')) return '';
                if (profileControl.value === '') {
                    const fallback = 'the Global LLMs';
                    // Diary has no fallback: without an assigned profile there is no Diary connector.
                    return 'Saved profile shown. With no profile chosen, '+fallback+' apply after Save'+(llmDiary ? ', and Diary has no connector.' : '.');
                }
                return 'Saved profile shown. With '+profileLabel(profileControl.value)+' chosen, its LLMs apply after Save.';
            };
            // Where an all-empty read looked: the saved profile, then the fallback.
            const emptyNote = () => {
                const id = saved.profile_id ?? null, fallback = 'Global';
                if (!fallback) return 'No dialogue connector is chosen for this NPC.';
                const own = id === null || id === '' ? null : profileLabel(id);
                return 'No dialogue connector is chosen in '+(own ? own+' or ' : '')+fallback+'.';
            };
            llmSync = () => {
                if (!cell.isConnected) return;
                const loading = llmConnectors === undefined, failed = llmConnectors === null;
                const stale = !loading && !failed && !readMatches();
                cell.setAttribute('aria-busy',String(loading));
                list.hidden = loading || failed || stale;
                let text, kind = '';
                if (loading) text = 'Loading the saved profile LLMs…';
                else if (failed) { text = 'The saved profile LLMs could not be read.'; kind = 'problem'; }
                else if (stale) { text = 'The saved profile changed since these were read; reopen this NPC to see its LLMs.'; kind = 'problem'; }
                else {
                    const bySource = new Map(), fallbacks = [], unset = [], unready = [];
                    placeModes();
                    for (const [slot] of llmSlots) {
                        const connector = llmConnectors[slot], item = items.get(slot);
                        const chosen = connector.connector_id !== null && connector.connector_id !== undefined;
                        const borrowed = chosen && connector.requested_mode !== connector.effective_mode && connector.effective_mode === 'standard';
                        const ready = connector.readiness?.status === 'configured';
                        item.text.textContent = !chosen ? '—' : connector.missing ? 'Missing connector' : (connector.label || 'Unnamed connector');
                        item.tag.hidden = !borrowed && (ready || !chosen);
                        item.tag.textContent = [borrowed ? 'as Standard' : '',chosen && !ready ? 'not ready' : ''].filter(Boolean).join(' · ');
                        item.entry.dataset.state = !chosen ? 'unset' : !ready ? 'problem' : borrowed ? 'fallback' : 'set';
                        item.entry.title = item.name+': '+(!chosen ? 'no connector' : item.text.textContent+(connector.model ? ' · '+connector.model : ''));
                        if (!chosen) { unset.push(item.name); continue; }
                        if (borrowed) fallbacks.push(item.name);
                        if (!ready) unready.push(item.name+' ('+String(connector.readiness?.message || 'not ready').replace(/\.$/,'')+')');
                        const source = sourceName(connector);
                        if (!bySource.has(source)) bySource.set(source,[]);
                        bySource.get(source).push(item.name);
                    }
                    // Diary: shown only when this read reports it. Never borrowed; unset is explained from the assigned profile only.
                    const diaryItem = items.get(diarySlot[0]);
                    if (!llmDiary) diaryItem.entry.remove(); else if (!diaryItem.entry.isConnected) list.append(diaryItem.entry);
                    let diaryNote = llmDiary === null ? 'The Diary connector could not be read.' : '';
                    if (llmDiary) {
                        const connector = llmDiary, item = diaryItem;
                        const chosen = connector.connector_id !== null && connector.connector_id !== undefined;
                        const ready = connector.readiness?.status === 'configured';
                        item.text.textContent = !chosen ? '—' : connector.missing ? 'Missing connector' : (connector.label || 'Unnamed connector');
                        item.tag.hidden = ready || !chosen;
                        item.tag.textContent = chosen && !ready ? 'not ready' : '';
                        item.entry.dataset.state = !chosen ? 'unset' : !ready ? 'problem' : 'set';
                        item.entry.title = item.name+': '+(!chosen ? 'no connector' : item.text.textContent+(connector.model ? ' · '+connector.model : ''));
                        if (!chosen) {
                            const id = saved.profile_id ?? '';
                            diaryNote = id === '' ? 'Diary: no connector; it uses only an assigned profile\'s Diary connector, and this NPC has no profile.'
                                : 'Diary: no connector in '+profileLabel(id)+'; it uses only that profile\'s Diary connector.';
                        } else {
                            if (!ready) unready.push(item.name+' ('+String(connector.readiness?.message || 'not ready').replace(/\.$/,'')+')');
                            const source = sourceName(connector);
                            if (!bySource.has(source)) bySource.set(source,[]);
                            bySource.get(source).push(item.name);
                        }
                    }
                    const parts = [];
                    if (bySource.size === 1) parts.push('From '+[...bySource.keys()][0]+'.');
                    else if (bySource.size) parts.push([...bySource].map(([source,names]) => join(names)+' from '+source).join('; ')+'.');
                    if (fallbacks.length) parts.push(join(fallbacks)+(fallbacks.length > 1 ? ' have' : ' has')+' no connector of '+(fallbacks.length > 1 ? 'their' : 'its')+' own and '+(fallbacks.length > 1 ? 'use' : 'uses')+' Standard\'s.');
                    if (unset.length === llmSlots.length) { parts.push(emptyNote()); kind = 'problem'; }
                    else if (unset.length) parts.push(join(unset)+': no connector.');
                    if (diaryNote) parts.push(diaryNote);
                    if (llmDiary === null && !kind) kind = 'problem';
                    if (unready.length) { parts.push('Not ready: '+unready.join('; ')+'.'); kind = 'problem'; }
                    text = parts.join(' ');
                }
                const pending = draftNote();
                if (pending) { text = pending+' '+text; if (!kind) kind = 'draft'; }
                status.dataset.kind = kind;
                if (status.textContent !== text) status.textContent = text;
            };
        }
        // A name is one short line; the native textarea keeps its text semantics and can still be resized.
        const nameControl = controls.get('canonical_name')?.control;
        if (nameControl?.tagName === 'TEXTAREA') { nameControl.rows = 1; nameControl.classList.add('npc-name-input'); }
        // Donor General keeps these as single-line inputs; the native textareas start one line tall and grow with their text.
        // The Info portrait_image_id is one ID on one line too.
        for (const key of ['base','oghma_knowledge_tags','voiceid','voicefilter','portrait_image_id']) {
            const control = controls.get(key)?.control;
            if (control?.tagName === 'TEXTAREA') { control.rows = 1; control.classList.add('npc-name-input'); }
        }
        const promptHead = controls.get('prompt_head');
        if (promptHead) {
            const note = document.createElement('p'); note.className = 'muted'; note.setAttribute('data-npc-prompt-head-note','');
            note.textContent = 'This NPC\'s prompt text starts its character section. Blank does not inherit a profile/global prompt head. Use Shared roleplay guidance below to customize the inherited text.';
            const uiBase = page.closest('.shell')?.dataset.uiBase;
            if (typeof uiBase === 'string') {
                const link = document.createElement('a'); link.href = uiBase+'/configuration?tab=globals&settings_tab=context-knowledge#setting-global-dialogue-roleplay-guidance'; link.textContent = 'Open shared roleplay guidance settings'; note.append(' ',link);
            }
            promptHead.control.closest('label').after(note);
        }
        // The Oghma tag list: the catalog's automatic tags and the NPC's own, each removable, with a box to add more.
        // The stored text stays the submitted control: own tags as typed, and "!tag" for a catalog tag removed from this NPC.
        const knowledgeTags = controls.get('oghma_knowledge_tags');
        const shell = page.closest('.shell');
        if (knowledgeTags) {
            const control = knowledgeTags.control, label = control.closest('label');
            const normalTag = tag => tag.trim().toLowerCase().replace(/\s+/g,'_');
            const catalogSet = new Set(catalogTags.map(normalTag).filter(Boolean));
            const readStoredTags = () => {
                const own = [], removed = new Set();
                for (const raw of control.value.split(',')) {
                    const tag = normalTag(raw);
                    if (tag.startsWith('!')) { if (tag.length > 1) removed.add(tag.slice(1)); }
                    else if (tag && !own.includes(tag)) own.push(tag);
                }
                return {own,removed};
            };
            const box = document.createElement('div'); box.className = 'npc-oghma-tag-list'; box.dataset.npcOghmaTags = '';
            const chips = document.createElement('span'); chips.className = 'npc-oghma-tag-chips'; chips.setAttribute('role','list');
            const add = document.createElement('input'); add.type = 'text'; add.id = 'npc-oghma-tag-add'; add.placeholder = 'Add a tag and press Enter';
            add.autocomplete = 'off'; add.spellcheck = false; add.maxLength = 64;
            const hint = document.createElement('span'); hint.className = 'npc-oghma-tag-hint muted'; hint.setAttribute('role','status');
            box.append(chips,add,hint);
            const write = (own,removed) => {
                const value = [...own,...[...removed].map(tag => '!'+tag)].join(', ');
                if (control.value === value) return;
                control.value = value;
                control.dispatchEvent(new Event('input',{bubbles:true}));
            };
            const render = () => {
                const locked = control.disabled || control.readOnly;
                add.disabled = locked;
                chips.replaceChildren();
                const {own,removed} = readStoredTags();
                // Tags the NPC reads with, as Oghma combines them: catalog tags not removed, then its own.
                for (const tag of new Set([...[...catalogSet].filter(value => !removed.has(value)),...own.filter(value => !removed.has(value))])) {
                    const chip = document.createElement('span'); chip.setAttribute('role','listitem'); chip.textContent = tag;
                    chip.title = catalogSet.has(tag) ? 'From the Oghma catalog' : 'Added for this NPC';
                    if (!locked) {
                        const remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×';
                        remove.setAttribute('aria-label','Remove tag '+tag);
                        remove.addEventListener('click',event => {
                            event.preventDefault();
                            const current = readStoredTags();
                            if (catalogSet.has(tag)) current.removed.add(tag);
                            write(current.own.filter(value => value !== tag),current.removed); render(); add.focus();
                        });
                        chip.append(remove);
                    }
                    chips.append(chip);
                }
                if (!chips.childElementCount) chips.append('No tags');
            };
            const addTyped = () => {
                const typed = add.value.split(',').map(value => normalTag(value).replace(/^!+/,'')).filter(Boolean);
                if (typed.some(tag => !/^[a-z0-9][a-z0-9_]*$/.test(tag))) { hint.textContent = 'Tags use letters a-z, digits and _ only.'; return; }
                if (typed.some(tag => tag === 'common' || tag === 'esoteric')) { hint.textContent = 'Common and esoteric are reserved tags.'; return; }
                hint.textContent = ''; add.value = '';
                if (!typed.length) return;
                const {own,removed} = readStoredTags();
                for (const tag of typed) {
                    removed.delete(tag);
                    if (!catalogSet.has(tag) && !own.includes(tag)) own.push(tag);
                }
                write(own,removed); render();
            };
            // Enter or a comma adds the tag; Enter never submits the NPC form from this box.
            add.addEventListener('keydown',event => {
                if (event.key === 'Enter' || event.key === ',') { event.preventDefault(); addTyped(); }
                else if (event.key === 'Backspace' && add.value === '') {
                    const last = chips.querySelector('[role=listitem]:last-child button'); if (last) { event.preventDefault(); last.click(); }
                }
            });
            add.addEventListener('input',event => { event.stopPropagation(); hint.textContent = ''; });
            add.addEventListener('blur',() => { if (add.value.trim()) addTyped(); });
            control.hidden = true; control.tabIndex = -1; label.htmlFor = add.id;
            add.setAttribute('aria-describedby',control.getAttribute('aria-describedby') ?? '');
            control.after(box);
            render();
            // A restored draft, template or reload changes the stored text; the list follows it.
            let shown = control.value;
            proxySyncs.push(() => { if (control.value !== shown || add.disabled !== (control.disabled || control.readOnly)) { shown = control.value; render(); } });
        }
        // The record's Extended data as loaded; Recent Middle Term Memory (History) reads it below.
        const stored = typeof item?.extended_data === 'string' ? (() => { try { return JSON.parse(item.extended_data); } catch { return null; } })() : item?.extended_data;
        // Dynamic profile: what the dynamic-biography worker wrote for this NPC in the current playthrough, beside the
        // authored values it is shown instead of, with "Update profile now", "Force update" (the same update even
        // with few new events) and "Revert last update". Nothing typed in the
        // fields above is changed by it; the server decides whether each button applies and says why not.
        if (saved && shell?.dataset.apiBase) {
            const box = document.createElement('section'); box.className = 'npc-dynamic-profile'; box.setAttribute('data-npc-dynamic-profile','');
            const title = document.createElement('h3'); title.textContent = 'Dynamic profile (generated)';
            const summary = document.createElement('p'); summary.className = 'muted'; summary.setAttribute('role','status');
            const values = document.createElement('div');
            const actions = document.createElement('div'); actions.style.cssText = 'display:flex;flex-wrap:wrap;gap:.5rem;align-items:center';
            const refresh = document.createElement('button'); refresh.type = 'button'; refresh.textContent = 'Update profile now'; refresh.dataset.npcDynamicRefresh = '';
            const force = document.createElement('button'); force.type = 'button'; force.className = 'secondary'; force.textContent = 'Force update'; force.dataset.npcDynamicForce = '';
            const revert = document.createElement('button'); revert.type = 'button'; revert.textContent = 'Revert last update'; revert.dataset.npcDynamicRevert = '';
            const why = document.createElement('p'); why.className = 'muted npc-field-note'; why.id = 'npc-dynamic-why-'+Math.random().toString(36).slice(2,8);
            refresh.setAttribute('aria-describedby',why.id); force.setAttribute('aria-describedby',why.id);
            actions.append(refresh,force,revert); box.append(title,summary,values,actions,why); panels.get('roleplay').append(box);
            const fieldTitles = {personality:'Personality',occupation:'Occupation',speechstyle:'Speech Style',goals:'Goals',core:'Core',appearance:'Appearance'};
            const route = shell.dataset.apiBase+'/npc/'+encodeURIComponent(saved.character_id)+'/biography/dynamic';
            const goalsText = goals => Array.isArray(goals) ? goals.map(goal => '• '+(goal?.text ?? '')+(goal?.status && goal.status !== 'active' ? ' ('+goal.status+')' : '')).join('\n') : String(goals ?? '');
            let state = null, busy = false, promptsRead = null;
            const render = () => {
                // A new status may name other calls, so the prompts are read again when next opened.
                promptsRead = null;
                values.replaceChildren();
                if (!state) return;
                const parts = [];
                const sources = {profile:'its Profile',follower_profile:'the follower profile',npc_defaults:'NPC defaults',global:'Global',default:'the default'};
                const inherited = state.inherited ? (state.inherited.value ? 'on' : 'off')+' from '+(sources[state.inherited.source] || state.inherited.source) : 'unknown';
                parts.push('Dynamic profile is '+(state.dynamic_profile ? 'on' : 'off')+(state.dynamic_own === null ? '.' :' (this NPC\'s own choice; Inherit would be '+inherited+').'));
                parts.push(state.updated_game_time ? 'Last updated on '+state.updated_game_time+' (game time).' : 'Not updated yet in this save.');
                if (state.queued_at) {
                    const queued = new Date(state.queued_at);
                    parts.push((state.queued_forced ? 'Forced update queued since ' : 'Queued since ')+(Number.isNaN(queued.getTime()) ? state.queued_at : queued.toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit'}))+'.');
                }
                summary.textContent = parts.join(' ');
                for (const [key,value] of Object.entries(state.profile || {})) {
                    const block = document.createElement('div'); block.className = 'npc-dynamic-value'; block.dataset.npcDynamicField = key;
                    const head = document.createElement('strong'); head.textContent = (fieldTitles[key] || key)+' (evolved, used in the prompt while Dynamic Profile is on)';
                    const now = document.createElement('p'); now.style.whiteSpace = 'pre-wrap'; now.textContent = key === 'goals' ? goalsText(value) : String(value);
                    const authoredValue = saved[key];
                    const authored = document.createElement('p'); authored.className = 'muted'; authored.style.whiteSpace = 'pre-wrap';
                    const authoredText = key === 'goals' ? goalsText(typeof authoredValue === 'string' ? (() => { try { return JSON.parse(authoredValue); } catch { return authoredValue; } })() : authoredValue) : String(authoredValue ?? '');
                    authored.textContent = 'Authored: '+(authoredText.trim() || '(empty)');
                    block.append(head,now,authored); values.append(block);
                }
                if (state.text) {
                    const block = document.createElement('div'); block.className = 'npc-recent-developments'; block.setAttribute('data-npc-recent-developments','');
                    const head = document.createElement('strong'); head.textContent = 'Recent developments';
                    const text = document.createElement('p'); text.textContent = state.text;
                    block.append(head,text); values.append(block);
                }
                // "View prompt" for each call of the last update; the prompts are read once, when the first one is opened.
                const calls = Array.isArray(state.prompt_calls) ? state.prompt_calls : [];
                if (calls.length) {
                    const box = document.createElement('div'); box.className = 'npc-dynamic-prompts'; box.setAttribute('data-npc-dynamic-prompts','');
                    const head = document.createElement('strong'); head.textContent = 'Prompts of the last update';
                    box.append(head);
                    for (const call of calls) {
                        const details = document.createElement('details'); details.dataset.npcDynamicPrompt = call;
                        const label = document.createElement('summary'); label.textContent = 'View prompt: '+(call === 'recent_developments' ? 'Recent developments' : (fieldTitles[call] || call));
                        const body = document.createElement('div'); body.textContent = 'Opening shows the messages sent to the model and its answer.';
                        details.append(label,body); box.append(details);
                        details.addEventListener('toggle',async () => {
                            if (!details.open || details.dataset.loaded) return;
                            details.dataset.loaded = '1'; body.textContent = 'Reading the prompt…';
                            try {
                                promptsRead ??= fetch(route+'/prompts',{cache:'no-store',headers:{Accept:'application/json'}}).then(async response => {
                                    const result = await response.json();
                                    if (!response.ok || !Array.isArray(result?.item)) throw new Error(result?.error || 'The prompts could not be read.');
                                    return result.item;
                                });
                                const item = (await promptsRead).find(entry => entry?.call === call);
                                body.replaceChildren();
                                if (!item || !item.available) { body.textContent = item?.private ? 'This call was logged as private NPC context; its text is not kept.' : 'This prompt is no longer in the request log.'; return; }
                                const meta = document.createElement('p'); meta.className = 'muted'; meta.textContent = (item.model || '')+' · '+(item.status || '')+' · '+(item.created_at || '');
                                body.append(meta);
                                for (const message of item.messages || []) {
                                    const role = document.createElement('strong'); role.textContent = message.role;
                                    const text = document.createElement('pre'); text.style.whiteSpace = 'pre-wrap'; text.textContent = message.content;
                                    body.append(role,text);
                                }
                                const answerHead = document.createElement('strong'); answerHead.textContent = 'answer';
                                const answer = document.createElement('pre'); answer.style.whiteSpace = 'pre-wrap'; answer.textContent = item.response ?? '(no answer stored)';
                                body.append(answerHead,answer);
                            } catch (error) {
                                promptsRead = null; delete details.dataset.loaded;
                                body.textContent = error.message+' Close and open it again to retry.';
                            }
                        });
                    }
                    values.append(box);
                }
                refresh.disabled = busy || !state.can_refresh;
                force.disabled = busy || !state.can_force;
                revert.disabled = busy || !state.can_revert;
                const counted = Number.isInteger(state.pending_events) && Number.isInteger(state.min_update_events) && state.min_update_events > 0
                    ? ' New events since the last update: '+(state.pending_events >= state.min_update_events ? state.min_update_events+' or more' : state.pending_events)+' (an update needs '+state.min_update_events+').' : '';
                // With dynamic profiles off, the summary already says why the buttons are off, so no reason repeats it.
                let reason = '';
                if (state.can_refresh) reason = 'Updates the picked fields and recent developments at the next worker run, before any other NPC, ignoring the event thresholds and the hours between updates. One model call per field.';
                else if (state.dynamic_profile) reason = 'Update Profile Now is off: '+String(state.message || state.reason || 'unknown reason').replace(/\s*\([a-z_]+(?:\.[a-z_]+)+\)/g,'');
                why.textContent = (reason
                    + counted
                    + (state.can_force && !state.can_refresh ? ' Force update updates anyway, even with few new events.' : '')).trim();
            };
            const call = async (method,suffix,body) => {
                busy = true; render();
                let response = null, result = null;
                try {
                    response = await fetch(route+suffix,{method,cache:'no-store',headers:{Accept:'application/json',...(body === undefined ? {} : {'Content-Type':'application/json','X-Chim-Request':'biography-refresh'})},...(body === undefined ? {} : {body:JSON.stringify(body)})});
                    result = await response.json();
                } catch { result = null; }
                busy = false;
                if (!page.isConnected) return;
                if (response?.ok && result?.item && typeof result.item === 'object') { state = result.item; render(); return true; }
                render();
                why.textContent = (result?.error || 'The dynamic profile could not be read.')+(method === 'GET' ? '' : ' Nothing was changed.');
                return false;
            };
            refresh.addEventListener('click',() => { if (!busy) call('POST','/refresh',{}); });
            force.addEventListener('click',() => {
                if (busy || !state) return;
                if (!state.can_refresh && !window.confirm('Force a dynamic profile update of '+literal(saved.canonical_name)+'? Few new events were recorded, so little may change.')) return;
                call('POST','/refresh',{force:true});
            });
            revert.addEventListener('click',() => {
                if (busy || !state) return;
                if (!window.confirm('Revert the last dynamic profile update of '+literal(saved.canonical_name)+'? Its evolved fields and recent developments go back to the previous version.')) return;
                call('POST','/revert',{expected_revision:state.revision});
            });
            refresh.disabled = force.disabled = revert.disabled = true; summary.textContent = 'Reading the dynamic profile…';
            call('GET','',undefined);
        }
        // A biography is written only on request. It may replace the picked fields; Profile versions keeps the old ones.
        if (saved && mode === 'edit' && shell?.dataset.apiBase) {
            // Like the donor's AI Generate Profile, it sits in the header toolbar between Save and Cancel. Clicking it
            // always opens a dialog: the model (the large background model by default), the fields to rewrite, optional
            // instructions and how many recent events to read. Refusals, progress and the answer show in it. The
            // choices are kept for the next try; the model is also remembered in this browser.
            const generate = document.createElement('button'); generate.type = 'button'; generate.className = 'secondary'; generate.textContent = 'Generate biography';
            generate.setAttribute('data-npc-biography-generate','');
            const status = document.createElement('p'); status.className = 'npc-biography-status'; status.setAttribute('role','status');
            const cancelButton = pageHeading?.querySelector('.npc-editor-actions #cancel-form');
            if (cancelButton) {
                cancelButton.textContent = 'Close';
                cancelButton.before(generate);
            } else panels.get('roleplay').append(generate);
            summary.append(status);
            const INSTRUCTIONS_MAX = 1000, CONNECTOR_KEY = 'chim.npcBiographyConnector';
            const EVENTS_MIN = 10, EVENTS_MAX = 200, EVENTS_STEP = 10;
            let running = false, dialog = null, instructions = '', eventLimit = 100;
            // '' is the default model; otherwise a connector ID as text.
            let connectorChoice = (() => { try { return localStorage.getItem(CONNECTOR_KEY) || ''; } catch { return ''; } })();
            // The fields the author unticked; every offered field is rewritten unless unticked.
            const skipped = new Set();
            // The fields the last read offered ([] for an object, which only fills its missing fields).
            let offered = [];
            const api = shell.dataset.apiBase+'/npc/'+encodeURIComponent(saved.character_id)+'/biography/generate';
            // Why a biography may not be generated now, or '' when it may.
            const blocked = () => {
                if (versionsHeld()) return 'Check the profile restore or reload the NPC first.';
                // The memory draft would be lost when the NPC is read again after a biography.
                if (memoryDirty()) return memoryHeld() ? 'Finish or check the save for Recollections in History first.' : 'Save or discard your changes to Recollections in History first.';
                // A save still running or with an unknown outcome must be settled first, like unsaved changes.
                if (last.phase === 'saving' || last.phase === 'unknown' || last.changed.length) return 'Finish or check your save first.';
                return '';
            };
            // Progress and answers show in the open dialog and under the header, so they stay readable after it closes.
            const say = (text,failed = false) => {
                status.textContent = text;
                const line = dialog?.querySelector('[data-dialog-status]');
                if (line) { line.textContent = text; line.classList.toggle('error',failed); }
            };
            const block = text => { status.dataset.blocked = ''; say(text,true); };
            const picked = () => offered.filter(key => !skipped.has(key));
            const lockDialog = locked => {
                dialog?.querySelectorAll('textarea, select, input').forEach(control => { control.disabled = locked; });
                const submit = dialog?.querySelector('[data-generate]');
                if (submit) submit.disabled = locked || (offered.length > 0 && !picked().length);
            };
            const run = async () => {
                if (running || !page.isConnected) return;
                const reason = blocked();
                if (reason) { block(reason); return; }
                delete status.dataset.blocked;
                running = true; generate.disabled = true; lockDialog(true);
                say('Writing…');
                const body = {event_limit:eventLimit};
                if (offered.length) body.fields = picked();
                if (instructions.trim()) body.instructions = instructions.trim();
                if (connectorChoice) body.connector_id = Number(connectorChoice);
                let response = null, result = null;
                try {
                    response = await fetch(api,{method:'POST',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-Chim-Request':'biography-generate'},body:JSON.stringify(body)});
                    result = await response.json();
                } catch {
                    // A lost connection or an error page that is not JSON: the server may still have stored a biography.
                    result = null;
                }
                // In the dialog, a closed or redrawn editor (its form gone, though the host stays) ignores a late answer.
                if (!page.isConnected || (reload && !form.isConnected)) return;
                const item = result?.item;
                if (response?.ok && item && typeof item === 'object' && !Array.isArray(item)) {
                    // Edits made while waiting are kept: the page is reloaded only when nothing would be lost.
                    if (last.changed.length || last.phase === 'saving' || last.phase === 'unknown' || memoryDirty()) {
                        say('Done. Save or discard your edits, then reload to see it.');
                    } else {
                        say('Done. Reloading…');
                        if (reload) reload(); else window.location.reload();
                    }
                    return;
                }
                running = false; generate.disabled = false; lockDialog(false);
                if (response && !response.ok && typeof result?.error === 'string') say(result.error,true);
                else say('No clear answer from the server. Reload the NPC to check.',true);
            };
            generate.addEventListener('click',() => {
                if (dialog || !page.isConnected) return;
                const reason = running ? '' : blocked();
                if (!running && !reason) delete status.dataset.blocked;
                dialog = document.createElement('dialog'); dialog.className = 'npc-bio-generate-dialog'; dialog.dataset.npcBiographyGenerateDialog = '';
                dialog.setAttribute('aria-labelledby','npc-bio-generate-title'); dialog.setAttribute('aria-describedby','npc-bio-generate-intro');
                dialog.innerHTML = '<form method="dialog"><div class="chim-dialog-head"><h2 id="npc-bio-generate-title">Generate Biography</h2><button type="button" class="chim-dialog-close" aria-label="Close" data-dialog-close>&times;</button></div>'
                    +'<p class="muted" id="npc-bio-generate-intro">Rewrites the ticked fields using this NPC\'s memory and recent events. The old text is kept in Profile versions.</p>'
                    +'<label for="npc-bio-generate-connector">Model</label>'
                    +'<select id="npc-bio-generate-connector" data-connector disabled><option value="">Loading…</option></select>'
                    +'<fieldset class="npc-bio-generate-fields" data-fields hidden><legend>Fields</legend></fieldset>'
                    +'<label for="npc-bio-generate-instructions">Instructions</label>'
                    +'<textarea id="npc-bio-generate-instructions" rows="3" maxlength="'+INSTRUCTIONS_MAX+'" placeholder="Optional"></textarea>'
                    +'<label for="npc-bio-generate-limit">Events: <span data-limit-value></span></label>'
                    +'<input type="range" id="npc-bio-generate-limit" min="'+EVENTS_MIN+'" max="'+EVENTS_MAX+'" step="'+EVENTS_STEP+'" data-limit>'
                    +'<p class="npc-bio-generate-status" role="status" data-dialog-status></p>'
                    +'<div class="npc-bio-generate-actions chim-dialog-foot"><button type="button" class="secondary" data-cancel>Cancel</button><button type="submit" class="primary" data-generate disabled>Generate</button></div></form>';
                const text = dialog.querySelector('textarea'), picker = dialog.querySelector('[data-connector]');
                const submit = dialog.querySelector('[data-generate]'), fieldBox = dialog.querySelector('[data-fields]');
                const slider = dialog.querySelector('[data-limit]'), limitValue = dialog.querySelector('[data-limit-value]');
                text.value = instructions;
                slider.value = String(eventLimit); limitValue.textContent = String(eventLimit);
                text.addEventListener('input',() => { instructions = text.value; });
                slider.addEventListener('input',() => { eventLimit = Number(slider.value); limitValue.textContent = slider.value; });
                picker.addEventListener('change',() => {
                    connectorChoice = picker.value;
                    try { if (connectorChoice) localStorage.setItem(CONNECTOR_KEY,connectorChoice); else localStorage.removeItem(CONNECTOR_KEY); } catch { /* a per-browser convenience only */ }
                });
                const close = () => {
                    if (!dialog) return;
                    const closing = dialog; dialog = null; observer.disconnect(); window.removeEventListener('pagehide',close);
                    if (closing.open) closing.close();
                    closing.remove();
                    if (generate.isConnected) generate.focus();
                };
                const observer = new MutationObserver(() => { if (!page.isConnected || (dialog && !dialog.isConnected)) close(); });
                observer.observe(document.body,{childList:true,subtree:true});
                window.addEventListener('pagehide',close);
                dialog.querySelector('[data-cancel]').addEventListener('click',close);
                dialog.querySelector('[data-dialog-close]').addEventListener('click',close);
                dialog.addEventListener('cancel',event => { event.preventDefault(); close(); });
                // Escape closes only this dialog, never the editor around it.
                dialog.addEventListener('keydown',event => { if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); } });
                // The dialog stays open while the biography is written, so its answer shows where the author is looking.
                dialog.querySelector('form').addEventListener('submit',event => { event.preventDefault(); if (!submit.disabled) run(); });
                page.append(dialog); dialog.showModal(); picker.focus();
                // Reopened while a request is out: it shows that request's progress.
                if (running) {
                    picker.replaceChildren(new Option('Writing…',''));
                    lockDialog(true); say(status.textContent);
                    return;
                }
                if (reason) { block(reason); picker.replaceChildren(new Option('Default','')); return; }
                // The models, the fields and whether this NPC can get a biography now; no model call.
                const opened = dialog;
                fetch(api,{cache:'no-store',headers:{Accept:'application/json'}}).then(response => response.ok ? response.json() : null).catch(() => null).then(result => {
                    if (dialog !== opened || running) return;
                    const options = result?.item;
                    picker.replaceChildren();
                    if (!options || typeof options !== 'object') {
                        // Without the read only the default model and every field can be used; the server still checks everything.
                        picker.append(new Option('Default',''));
                        connectorChoice = ''; offered = [];
                        say('Could not read the models. The default model is used.',true);
                        submit.disabled = false;
                        return;
                    }
                    const connectors = Array.isArray(options.connectors) ? options.connectors.filter(entry => Number.isSafeInteger(entry?.id) && typeof entry.label === 'string') : [];
                    const defaultId = Number.isSafeInteger(options.default_connector_id) ? options.default_connector_id : null;
                    const named = connector => connector.label+(connector.model && connector.model !== connector.label ? ' ('+connector.model+')' : '');
                    if (defaultId !== null) {
                        const base = connectors.find(entry => entry.id === defaultId);
                        picker.append(new Option('Default: '+(base ? named(base) : 'connector '+defaultId),''));
                    }
                    for (const connector of connectors) picker.append(new Option(named(connector),String(connector.id)));
                    // A remembered model that is gone falls back to the default, or to the first model when no default is set.
                    if (![...picker.options].some(option => option.value === connectorChoice)) connectorChoice = picker.options[0]?.value ?? '';
                    picker.value = connectorChoice;
                    picker.disabled = picker.options.length < 2;
                    offered = Array.isArray(options.fields) ? options.fields.filter(key => typeof key === 'string') : [];
                    fieldBox.hidden = !offered.length;
                    for (const key of offered) {
                        const box = make('input',{type:'checkbox',value:key});
                        box.checked = !skipped.has(key);
                        box.addEventListener('change',() => {
                            if (box.checked) skipped.delete(key); else skipped.add(key);
                            submit.disabled = !picked().length;
                        });
                        fieldBox.append(make('label',{},box,' '+(labels[key] || key)));
                    }
                    if (options.refusal && typeof options.refusal.error === 'string') { say(options.refusal.error,true); return; }
                    say('');
                    submit.disabled = offered.length > 0 && !picked().length;
                });
            });
        }
        const extras = new Map();
        const sentimentsPanel = page.querySelector('#npc-sentiments-container');
        if (sentimentsPanel) {
            const group = document.createElement('div');
            group.id = 'npc-editor-sentiments-extra';
            group.setAttribute('data-npc-editor-extra','');
            group.append(sentimentsPanel);
            form.after(group);
            extras.set('sentiments',group);
            buttons.get('sentiments').setAttribute('aria-controls',panels.get('sentiments').id+' '+group.id);
        } else {
            const note = document.createElement('p');
            note.className = 'muted'; note.textContent = 'Save the NPC first.';
            panels.get('sentiments').append(note);
        }
        // History > Recollections has its own Save memory, so it sits in a group outside the record form, after Add Event
        // and Recent Events. An Item NPC has no Recollections.
        if (saved && !itemNpc) {
            const group = document.createElement('div'); group.id = 'npc-editor-history-extra';
            group.setAttribute('data-npc-editor-extra',''); group.setAttribute('role','group'); group.setAttribute('aria-label','Recollections');
            (extras.get('sentiments') || form).after(group); extras.set('history',group);
            buttons.get('history').setAttribute('aria-controls',panels.get('history').id+' '+group.id);
        }
        // The stored sentiment seeds, read only: each target's relation, three strongest feelings and evidence labels.
        const seeds = saved?.sentiments?.targets;
        if (seeds && typeof seeds === 'object' && !Array.isArray(seeds) && Object.keys(seeds).length) {
            const view = document.createElement('details'); view.className = 'npc-sentiment-seeds';
            const title = document.createElement('summary'); title.textContent = 'Sentiments ('+Object.keys(seeds).length+')';
            const hint = document.createElement('p'); hint.className = 'muted'; hint.textContent = 'Starting feelings from the biography. In each save they start the feelings of this NPC toward those NPCs (Feelings Toward Others); learning between NPCs comes later. Read only.';
            const list = document.createElement('ul');
            for (const [name,target] of Object.entries(seeds)) {
                const feelings = Object.entries(target?.vector ?? {}).filter(([,score]) => Number.isInteger(score) && score > 0)
                    .sort((left,right) => right[1]-left[1]).slice(0,3).map(([feeling,score]) => feeling+' '+score);
                const evidence = (Array.isArray(target?.evidence) ? target.evidence : []).map(record => record?.type).filter(type => typeof type === 'string');
                const item = document.createElement('li'), strong = document.createElement('strong');
                strong.textContent = name;
                item.append(strong,' · '+[target?.relation,feelings.join(', '),evidence.join(', ')].filter(Boolean).join(' · '));
                list.append(item);
            }
            view.append(title,hint,list); panels.get('sentiments').append(view);
        }
        // Schedules and tasks: their own scoped forms outside the record form, so Enter, Save and the draft check stay theirs.
        // Nothing is read until the tab is first shown.
        let plans = null;
        if (saved && mode !== 'create' && shell?.dataset.apiBase && window.ChimNpcPlans) {
            const group = document.createElement('div'); group.id = 'npc-editor-plans-extra';
            group.setAttribute('data-npc-editor-extra',''); group.setAttribute('role','group'); group.setAttribute('aria-label','Schedules and tasks');
            (extras.get('sentiments') || form).after(group); extras.set('plans',group);
            buttons.get('plans').setAttribute('aria-controls',panels.get('plans').id+' '+group.id);
            plans = window.ChimNpcPlans.mount(group,{characterId:saved.character_id,name:saved.canonical_name,apiBase:shell.dataset.apiBase,editable:mode === 'edit'});
        } else {
            const note = document.createElement('p'); note.className = 'muted';
            note.textContent = saved ? 'Not available in this editor.' : 'Create the NPC first.';
            panels.get('plans').append(note);
        }
        // The Oghma map: read-only, outside the record form like Schedules, and read only once the tab is first shown.
        let oghmaMap = null;
        if (saved && mode !== 'create' && shell?.dataset.apiBase && window.ChimNpcOghmaMap) {
            const group = document.createElement('div'); group.id = 'npc-editor-oghma-map-extra';
            group.setAttribute('data-npc-editor-extra',''); group.setAttribute('role','group'); group.setAttribute('aria-label','Oghma Map');
            (extras.get('plans') || extras.get('sentiments') || form).after(group); extras.set('oghma-map',group);
            buttons.get('oghma-map').setAttribute('aria-controls',panels.get('oghma-map').id+' '+group.id);
            oghmaMap = window.ChimNpcOghmaMap.mount(group,{characterId:saved.character_id,apiBase:shell.dataset.apiBase,portrait:soulgazePortrait});
        } else {
            const note = document.createElement('p'); note.className = 'muted';
            note.textContent = saved ? 'Not available in this editor.' : 'Create the NPC first.';
            panels.get('oghma-map').append(note);
        }
        const apiRoot = shell?.dataset.apiRoot, uiBase = shell?.dataset.uiBase;
        const characterId = saved && Number.isSafeInteger(saved.character_id) && saved.character_id > 0 ? saved.character_id : null;
        const make = (tag,attrs = {},...children) => {
            const node = document.createElement(tag);
            for (const [name,value] of Object.entries(attrs)) {
                if (value === null || value === undefined || value === false) continue;
                if (name === 'class') node.className = value;
                else if (name === 'text') node.textContent = value;
                else node.setAttribute(name,value === true ? '' : value);
            }
            node.append(...children.filter(child => child !== null && child !== undefined && child !== false));
            return node;
        };
        const sectionHead = (id,title,text,...side) => make('div',{class:'npc-tab-section-head'},make('div',{},make('h3',{id,text:title}),text ? make('p',{text}) : null),...side);
        // A donor control whose server action does not exist here: shown in its place, focusable, and saying so.
        const unavailableButton = (text,describedBy) => make('button',{type:'button',class:'secondary npc-unavailable','aria-disabled':'true','aria-describedby':describedBy,text});
        const uiLink = (query,text) => typeof uiBase === 'string' ? make('a',{href:uiBase+'/?'+new URLSearchParams(query),text}) : null;
        // Plugin tabs: the plugin's page for this NPC (?character_id=) in a same-origin frame that grows with its
        // content. The page saves through its own routes, never this form, so it adds nothing to Save or the draft
        // check. The frame is made only once the tab is first shown.
        const pluginFrames = new Map();
        for (const tab of PLUGIN_TABS) {
            const panel = panels.get('plugin-'+tab.id);
            if (!characterId || mode === 'create') { panel.append(make('p',{class:'muted npc-tab-note',text:'Create the NPC first.'})); continue; }
            pluginFrames.set('plugin-'+tab.id,() => {
                if (panel.querySelector('iframe')) return;
                const frame = make('iframe',{class:'npc-plugin-frame',title:tab.title+' ('+(tab.plugin || tab.id)+')',src:tab.url+'?'+new URLSearchParams({character_id:String(characterId),chim_embed:'1'})});
                // The shell scrolls inside its own box (.herika-embed), so the frame gets what lies around that box plus
                // the page's content (.plugin-web-page) and the box's padding. Any other page gives its document height.
                const fit = () => {
                    try {
                        const doc = frame.contentDocument, content = doc.querySelector('.plugin-web-page'), box = content?.closest('.herika-embed');
                        if (!box) { frame.style.height = doc.documentElement.scrollHeight+'px'; return; }
                        const style = doc.defaultView.getComputedStyle(box);
                        const needed = content.offsetHeight+(parseFloat(style.paddingTop) || 0)+(parseFloat(style.paddingBottom) || 0);
                        frame.style.height = Math.ceil(frame.offsetHeight-box.clientHeight+needed)+'px';
                    } catch { /* keeps the default height */ }
                };
                frame.addEventListener('load',() => {
                    fit();
                    try { new ResizeObserver(fit).observe(frame.contentDocument.querySelector('.plugin-web-page') || frame.contentDocument.body); } catch { /* see fit() */ }
                });
                panel.append(make('p',{class:'muted npc-tab-note',text:'From the '+(tab.plugin || tab.id)+' plugin. It saves its own changes.'}),frame);
            });
        }

        // Donor View Diary, for a saved NPC open for editing: CHIM Diaries in a new tab (noopener), prefilled with this
        // NPC's saved character ID, so the open draft here stays as it is. Only an ID the diaries page accepts is used.
        if (saved && mode === 'edit' && characterId !== null && characterId <= 2147483647 && typeof uiBase === 'string' && pageHeading) {
            const diaryUrl = uiBase+'/?'+new URLSearchParams({section:'roleplay',tab:'diaries',character:String(characterId)});
            const diaryButton = make('button',{type:'button',class:'secondary','data-npc-view-diary':'',title:'Open this NPC\'s diary in Diaries (new tab)',text:'View Diary'});
            diaryButton.addEventListener('click',() => { window.open(diaryUrl,'_blank','noopener'); });
            const diaryBefore = pageHeading.querySelector('[data-npc-biography-generate]') || pageHeading.querySelector('.npc-editor-actions #cancel-form');
            if (diaryBefore) diaryBefore.before(diaryButton);
        }

        // Donor Export Bio and Import Bio, for a saved NPC open for editing. The file is the donor's flat v1.0 export:
        // npc_name (provenance only) and the biography texts. Export writes the saved record only, never the draft, IDs,
        // settings, metadata, sentiments, plugin data or game state. Import fills the open draft from an allowlist
        // after a confirmation; the name, profile, voice, metadata and every other field stay as they are, and the
        // normal Save is the only write.
        if (saved && mode === 'edit') {
            const BIO_FIELDS = ['core','npc_static_bio','personality','occupation','appearance','speechstyle','public_summary','public_appearance'];
            // NpcProfileValues: goals rules, and the donor-catalog bullet line ("* text").
            const GOAL_MAX = 20, GOAL_TEXT_MAX = 500, GOAL_STATUSES = ['active','completed','abandoned'];
            const GOAL_LINE = /^\* (\S(?:.*\S)?)$/;
            const BIO_FILE_MAX = 262144;
            // Donor keys this editor knows and deliberately leaves alone, named in the confirmation.
            const BIO_KEPT = {npc_name:'NPC Name',voiceid:'Voice ID',gender:'Gender',race:'Race',base:'Base description',tags:'Tags',
                npc_favorite:'Favorite',lock_profile:'Lock This NPC',prompt_head:'Prompt Head',oghma_knowledge_tags:'Oghma Tags',
                emote_moods:'Emote Moods',dynamic_profile:'Dynamic Profile',metadata:'Metadata',extended_data:'Extended data',relationships:'Relationships'};
            const BIO_ENVELOPE = new Set(['export_version','export_date','skills','goals','chim_goals']);
            const exportButton = make('button',{type:'button',class:'secondary','data-npc-bio-export':'',title:'Export NPC biography to JSON file',text:'Export bio'});
            const importButton = make('button',{type:'button',class:'secondary','data-npc-bio-import':'',title:'Import biography from another NPC\'s export file',text:'Import bio'});
            const transferStatus = make('p',{class:'npc-biography-status npc-bio-transfer-status',role:'status','data-npc-bio-transfer-status':''});
            // Donor header order: Save, Export Bio, Import Bio, Reset NPC, View Diary, AI Generate Profile, Close. Each anchor
            // is used only when present, so a control left out of this editor is not brought back.
            const headerAnchor = pageHeading?.querySelector('[data-npc-view-diary]') || pageHeading?.querySelector('[data-npc-biography-generate]')
                || pageHeading?.querySelector('.npc-editor-actions #cancel-form');
            if (headerAnchor) headerAnchor.before(exportButton,importButton);
            else panels.get('roleplay').append(exportButton,importButton);
            summary.append(transferStatus);
            const say = text => { transferStatus.textContent = text; };
            const fieldsHere = () => BIO_FIELDS.filter(key => controls.has(key));
            const usable = key => { const control = controls.get(key)?.control; return Boolean(control) && !control.disabled && !control.readOnly; };
            const nameOf = key => labels[key] || key;
            // One line of a goal for donor text; the full goal keeps its own text in chim_goals.
            const oneLine = text => text.replace(/\s*[\r\n]+\s*/g,' ').trim();
            exportButton.addEventListener('click',() => {
                if (!page.isConnected) return;
                const record = saved;
                const data = {export_version:'1.0',export_date:new Date().toISOString(),npc_name:typeof record.canonical_name === 'string' ? record.canonical_name : ''};
                for (const key of BIO_FIELDS) {
                    if (!Object.prototype.hasOwnProperty.call(record,key)) continue;
                    data[key] = typeof record[key] === 'string' ? record[key] : '';
                }
                if (Object.prototype.hasOwnProperty.call(record,'goals')) {
                    const goals = record.goals;
                    if (typeof goals === 'string') data.goals = goals;
                    else if (Array.isArray(goals)) {
                        const valid = goals.filter(goal => goal && typeof goal.text === 'string' && GOAL_STATUSES.includes(goal.status));
                        // Donor readers get the active goals as bullet text; chim keeps text and status, without goal IDs.
                        data.goals = valid.filter(goal => goal.status === 'active').map(goal => oneLine(goal.text)).filter(Boolean).map(text => '* '+text).join('\n');
                        data.chim_goals = valid.map(goal => ({text:goal.text,status:goal.status}));
                    } else { data.goals = ''; data.chim_goals = []; }
                }
                const file = (data.npc_name.toLowerCase().replace(/[^a-z0-9_-]+/g,'_') || 'npc')+'_export.json';
                const url = URL.createObjectURL(new Blob([JSON.stringify(data,null,2)],{type:'application/json'}));
                const link = make('a',{href:url,download:file,hidden:true});
                page.append(link); link.click(); link.remove();
                setTimeout(() => URL.revokeObjectURL(url),0);
                say('Exported the saved biography as '+file+'.'+(last.changed.length ? ' Unsaved edits are not included.' : ''));
            });
            // Reads goals from an export: chim_goals (text and status), a goals list, donor bullet text or one plain line.
            // Several lines of free text cannot become structured goals, so they are reported and left out.
            const readGoals = data => {
                const list = Array.isArray(data.chim_goals) ? data.chim_goals : Array.isArray(data.goals) ? data.goals : null;
                if (list) {
                    if (list.length > GOAL_MAX) throw new Error('Goals hold at most '+GOAL_MAX+' entries.');
                    return {goals:list.map((goal,index) => {
                        if (!goal || typeof goal !== 'object' || Array.isArray(goal) || Object.keys(goal).some(key => !['id','text','status'].includes(key))) throw new Error('Goal '+(index+1)+' must have only text and status.');
                        if (typeof goal.text !== 'string' || goal.text.trim() === '' || goal.text.includes('\0') || Array.from(goal.text).length > GOAL_TEXT_MAX) throw new Error('Goal '+(index+1)+' needs a text that is not blank, at most '+GOAL_TEXT_MAX+' characters.');
                        if (!GOAL_STATUSES.includes(goal.status)) throw new Error('Goal '+(index+1)+' needs a status of '+GOAL_STATUSES.join(', ')+'.');
                        return {text:goal.text,status:goal.status};
                    })};
                }
                if (data.goals === null) return {goals:null};
                if (typeof data.goals !== 'string') throw new Error('Goals must be text or a list.');
                const text = data.goals.replace(/\r\n?/g,'\n').trim();
                if (text.includes('\0')) throw new Error('Goals must be text without NUL characters.');
                if (text === '') return {goals:null};
                const lines = text.split('\n');
                const bullets = lines.map(line => line.match(GOAL_LINE)?.[1]);
                let texts = null;
                if (bullets.every(Boolean)) texts = bullets;
                else if (lines.length === 1) texts = [text];
                if (!texts || texts.length > GOAL_MAX || texts.some(goal => Array.from(goal).length > GOAL_TEXT_MAX)) {
                    return {skipped:'Free-text goals could not be converted to structured goals. Add them under Goals by hand.'};
                }
                return {goals:texts.map(goal => ({text:goal,status:'active'}))};
            };
            // Draft goals with an ID each: a goal whose text is already in the draft keeps that goal's ID.
            const withIds = (goals,control) => {
                let current = null; try { current = control.value === '' ? null : JSON.parse(control.value); } catch {}
                const known = Array.isArray(current) ? current.filter(goal => goal && typeof goal.id === 'string' && typeof goal.text === 'string') : [];
                const used = new Set();
                const fresh = () => { let id; do { id = 'import-'+[...crypto.getRandomValues(new Uint8Array(8))].map(byte => byte.toString(16).padStart(2,'0')).join(''); } while (used.has(id) || known.some(goal => goal.id === id)); return id; };
                return goals.map(goal => {
                    const match = known.find(entry => entry.text === goal.text && !used.has(entry.id));
                    const id = match ? match.id : fresh(); used.add(id);
                    return {id,text:goal.text,status:goal.status};
                });
            };
            const textOf = value => value.replace(/\r\n?/g,'\n');
            // Checks the whole file before anything is offered; returns the draft changes and what is left out.
            const plan = data => {
                if (!data || typeof data !== 'object' || Array.isArray(data)) throw new Error('This file is not an NPC biography export.');
                if (Object.prototype.hasOwnProperty.call(data,'export_version') && data.export_version !== '1.0') throw new Error('Export version '+String(data.export_version).slice(0,20)+' is not supported; version 1.0 is.');
                const changes = [], left = [], notes = [];
                for (const key of BIO_FIELDS) {
                    if (!Object.prototype.hasOwnProperty.call(data,key) || data[key] === null) continue;
                    if (typeof data[key] !== 'string' || data[key].includes('\0')) throw new Error(nameOf(key)+' must be text without NUL characters.');
                    const control = controls.get(key)?.control;
                    if (!control) { left.push(nameOf(key)); continue; }
                    if (!usable(key)) { left.push(nameOf(key)+' (read-only here)'); continue; }
                    const value = textOf(data[key]);
                    if (control.maxLength > 0 && value.length > control.maxLength) throw new Error(nameOf(key)+' is longer than this field allows ('+control.maxLength+' characters).');
                    changes.push({key,value});
                }
                if (Object.prototype.hasOwnProperty.call(data,'goals') || Object.prototype.hasOwnProperty.call(data,'chim_goals')) {
                    const control = controls.get('goals')?.control;
                    if (!control) left.push('Goals');
                    else if (!usable('goals')) left.push('Goals (read-only here)');
                    else {
                        const goals = readGoals(data);
                        if (goals.skipped) notes.push(goals.skipped);
                        else changes.push({key:'goals',value:goals.goals === null ? '' : JSON.stringify(withIds(goals.goals,control),null,2),goals:goals.goals});
                    }
                }
                for (const key of Object.keys(data)) {
                    if (BIO_FIELDS.includes(key) || BIO_ENVELOPE.has(key)) continue;
                    if (key === 'npc_name') continue;
                    left.push(BIO_KEPT[key] || 'other data');
                }
                // Only real changes are offered; the same text again changes nothing.
                // Goals compare by meaning: the same goals in another key order or layout change nothing.
                const parsed = value => {
                    let goals; try { goals = value === '' ? null : JSON.parse(value); } catch { return undefined; }
                    if (Array.isArray(goals) && goals.length === 0) goals = null;
                    return JSON.stringify(Array.isArray(goals) ? goals.map(goal => goal && typeof goal === 'object' ? {id:goal.id,text:goal.text,status:goal.status} : goal) : goals);
                };
                const effective = changes.filter(change => {
                    const current = controls.get(change.key).control.value;
                    if (change.key === 'goals') return parsed(current) === undefined || parsed(current) !== parsed(change.value);
                    return current !== change.value;
                });
                return {changes:effective,same:changes.length-effective.length,left:[...new Set(left)],notes};
            };
            let chooser = null, importing = false, resetting = false, picking = false;
            const dropChooser = () => { chooser?.remove(); chooser = null; };
            const blocked = () => {
                if (!form.isConnected) return 'This editor is closed.';
                if (versionsHeld()) return 'Check the profile restore or reload the NPC first.';
                if (importing) return 'Import bio is still reading its file. Wait for it to finish.';
                if (resetting) return 'Reset NPC is still reading the bundled biography. Wait for it to finish.';
                if (picking) return 'The biography library is still reading an entry. Wait for it to finish.';
                if (last.phase === 'saving' || last.phase === 'unknown' || last.phase === 'reviewed') return 'Finish or check your save first.';
                const lock = controls.get('lock_profile')?.control;
                if (saved.lock_profile === 1 || saved.lock_profile === true || saved.lock_profile === '1' || lock?.value === '1') return 'This NPC is locked (Lock This NPC), so biography imports cannot change it. Unlock and save it first.';
                if (last.changed.length) return 'Save or discard your unsaved edits before importing a biography.';
                if (!fieldsHere().some(usable) && !usable('goals')) return 'No biography field can be edited here.';
                return '';
            };
            const apply = (text,fileName) => {
                const reason = blocked();
                if (reason) { say(reason); return; }
                let data, result;
                try { data = JSON.parse(text.replace(/^\uFEFF/,'')); }
                catch { say('Import bio: '+fileName+' is not valid JSON. Nothing was changed.'); return; }
                try { result = plan(data); }
                catch (error) { say('Import bio: '+error.message+' Nothing was changed.'); return; }
                if (!result.changes.length) {
                    say('Import bio: '+(result.same ? 'the file matches this NPC\'s biography' : 'the file has no biography text this editor can import')+'. Nothing was changed.'+(result.notes.length ? ' '+result.notes.join(' ') : ''));
                    return;
                }
                const source = typeof data.npc_name === 'string' && data.npc_name.trim() ? Array.from(data.npc_name.replace(/[\u0000-\u001f\u007f]+/g,' ').trim()).slice(0,80).join('') : 'Unknown';
                const names = result.changes.map(change => nameOf(change.key));
                const clears = change => change.value === '' || (change.key === 'goals' && change.goals?.length === 0);
                const replaced = result.changes.filter(change => !clears(change)).map(change => nameOf(change.key));
                const cleared = result.changes.filter(clears).map(change => nameOf(change.key));
                const message = ['Import biography from "'+source+'" into this NPC\'s draft?','']
                    .concat(replaced.length ? ['Replaces: '+replaced.join(', ')+'.'] : [])
                    .concat(cleared.length ? ['Clears: '+cleared.join(', ')+'.'] : [])
                    .concat(result.notes, result.left.length ? ['Not imported: '+result.left.join(', ')+'.'] : [])
                    .concat(['','The NPC name, profile, voice and other settings stay as they are. Nothing is stored until you press Save.']).join('\n');
                if (!window.confirm(message)) { say('Import bio cancelled. Nothing was changed.'); return; }
                // The editor may have changed while the confirmation was open.
                const late = blocked();
                if (late) { say(late); return; }
                for (const change of result.changes) {
                    const control = controls.get(change.key).control;
                    control.value = change.value;
                    control.dispatchEvent(new Event('input',{bubbles:true}));
                }
                activate('roleplay');
                say('Imported '+names.join(', ')+' from "'+source+'" into the draft. Review the Roleplay tab, then Save to store it or Close to discard it.'+(result.notes.length ? ' '+result.notes.join(' ') : ''));
            };
            importButton.addEventListener('click',() => {
                if (importing || !page.isConnected) return;
                const reason = blocked();
                if (reason) { say(reason); return; }
                dropChooser();
                const input = make('input',{type:'file',accept:'.json,application/json',hidden:true,'aria-hidden':'true',tabindex:'-1','data-npc-bio-file':''});
                chooser = input; page.append(input);
                input.addEventListener('cancel',() => { if (chooser === input) dropChooser(); });
                input.addEventListener('change',async () => {
                    const file = input.files?.[0];
                    if (chooser === input) dropChooser();
                    if (!file) return;
                    if (file.size > BIO_FILE_MAX) { say('Import bio: choose a file no larger than '+(BIO_FILE_MAX/1024)+' KiB. Nothing was changed.'); return; }
                    importing = true; importButton.disabled = true; say('Reading '+file.name+'…');
                    let text = null;
                    try { text = new TextDecoder('utf-8',{fatal:true}).decode(await file.arrayBuffer()); }
                    catch { text = null; }
                    finally { importing = false; importButton.disabled = false; }
                    if (!form.isConnected) return;
                    if (text === null) { say('Import bio: '+file.name+' is not UTF-8 text. Nothing was changed.'); return; }
                    apply(text,file.name);
                    if (importButton.isConnected) importButton.focus();
                });
                input.click();
            });

            // Reset NPC looks up the registered actor, even if the NPC was renamed.
            // GET /biography-catalog?character_id= resolves quest variants. The reviewed binding must
            // be this NPC's own registered actor (GET /npc-actor/{refid}/{plugin}), as the server's biography import
            // requires, or nothing is offered. On confirmation only the nonblank biography texts go into the draft through
            // the same field wiring as Import Bio; blank template fields leave the draft alone, and voice, gender, race,
            // refid, Oghma tags, sentiments, IDs, registrations, profile and lock are never touched. Save is the only write.
            const apiBase = shell?.dataset.apiBase;
            if (typeof apiBase === 'string' && characterId !== null) {
                const resetButton = make('button',{type:'button',class:'secondary','data-npc-bio-reset':'',title:'Reimport the biography fields',text:'Reset NPC'});
                importButton.after(resetButton);
                const RESET_TEXT = ['core','npc_static_bio','personality','occupation','appearance','speechstyle'];
                // Template values a reset must never apply here, named in the confirmation when the row has them.
                const RESET_KEPT = {voiceid:'Voice ID',gender:'Gender',race:'Race',refid:'Ref ID',oghma_knowledge_tags:'Oghma Tags',sentiments:'Sentiments',tts_filter_preset:'Voice Filter'};
                const filled = value => typeof value === 'string' && value.trim() !== '';
                const getJson = async path => {
                    let response = null, result = null;
                    try { response = await fetch(apiBase+path,{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(10000)}); result = await response.json(); }
                    catch { result = null; }
                    return {response,result};
                };
                const failure = (response,result,what) => typeof result?.error === 'string' && response && !response.ok
                    ? 'Reset NPC: '+result.error.slice(0,300)+' Nothing was changed.'
                    : 'Reset NPC: '+what+' could not be read'+(response ? ' (HTTP '+response.status+')' : '')+'. Nothing was changed.';
                // The binding is trusted only when it is this NPC's own actor with exactly the mapped base record.
                const verify = async (target,label) => {
                    const where = target.plugin+':'+target.formid;
                    const {response,result} = await getJson('/npc-actor/'+encodeURIComponent(target.formid)+'/'+encodeURIComponent(target.plugin));
                    if (response?.status === 404) return 'Reset NPC: the bundled biography "'+label+'" belongs to actor '+where+', which is not registered on this server, so it cannot be confirmed as this NPC. Nothing was changed.';
                    const actor = result?.item;
                    if (!response?.ok || !actor || typeof actor !== 'object') return failure(response,result,'the bound actor '+where);
                    if (actor.character_id !== characterId) return 'Reset NPC: the bundled biography "'+label+'" belongs to actor '+where+', which is registered to a different NPC. Nothing was changed.';
                    if (typeof actor.base_plugin !== 'string' || typeof actor.base_formid !== 'string') return 'Reset NPC: this NPC\'s actor '+where+' has no recorded base record, so the bundled biography "'+label+'" cannot be confirmed. Nothing was changed.';
                    if (actor.base_plugin !== target.base_plugin || actor.base_formid !== target.base_formid) return 'Reset NPC: this NPC\'s actor '+where+' has base '+actor.base_plugin+':'+actor.base_formid+', not the reviewed base '+target.base_plugin+':'+target.base_formid+' of "'+label+'". Nothing was changed.';
                    return '';
                };
                resetButton.addEventListener('click',async () => {
                    if (resetting || !page.isConnected) return;
                    const reason = blocked();
                    if (reason) { say(reason); return; }
                    const record = saved;
                    const name = typeof record.canonical_name === 'string' ? record.canonical_name.trim() : '';
                    let key = '';
                    const hadFocus = document.activeElement === resetButton;
                    resetting = true; resetButton.disabled = true; resetButton.setAttribute('aria-busy','true');
                    say('Reset NPC: checking the registered actor and base…');
                    let message = '', row = null;
                    try {
                        const {response,result} = await getJson('/biography-catalog?'+new URLSearchParams({character_id:String(characterId)}));
                        const item = result?.item;
                        key = typeof item?.npc_name === 'string' ? item.npc_name : '';
                        if (response?.status === 404) message = 'Reset NPC: no unique bundled biography matches this registered actor and base. Nothing was changed.';
                        else if (!response?.ok || result?.source !== 'bundled' || !key) message = failure(response,result,'the bundled biography');
                        else if (item.binding_status !== 'reviewed_actor_and_base' || !item.target || typeof item.target !== 'object'
                            || !['plugin','formid','base_plugin','base_formid'].every(part => filled(item.target[part]))) {
                            message = 'Reset NPC: the bundled biography "'+key+'" has no reviewed actor binding, so it cannot be confirmed as this NPC. Nothing was changed.';
                        } else {
                            message = await verify(item.target,key);
                            if (!message) row = item;
                        }
                    } finally {
                        resetting = false;
                        if (resetButton.isConnected) {
                            resetButton.disabled = false;
                            resetButton.removeAttribute('aria-busy');
                            if (hadFocus && document.activeElement === document.body) resetButton.focus();
                        }
                    }
                    // A closed or redrawn editor, or a record saved or replaced meanwhile, drops the answer.
                    if (!page.isConnected || !form.isConnected) return;
                    if (saved !== record) { say('Reset NPC: this NPC was saved or reloaded while the bundled biography was read. Nothing was changed; press Reset NPC again.'); return; }
                    if (message) { say(message); return; }
                    const late = blocked();
                    if (late) { say(late); return; }
                    // Only nonblank template text is offered; plan() applies the same checks and goal rules as Import Bio.
                    const data = {};
                    for (const field of RESET_TEXT) if (filled(row[field])) data[field] = row[field];
                    if (filled(row.goals)) data.goals = row.goals;
                    const kept = Object.keys(RESET_KEPT).filter(field => filled(row[field]) && !(field === 'sentiments' && row[field].includes('"targets":{}'))).map(field => RESET_KEPT[field]);
                    let result;
                    try { result = plan(data); }
                    catch (error) { say('Reset NPC: '+error.message+' Nothing was changed.'); return; }
                    const left = result.left.concat(kept);
                    if (!result.changes.length) {
                        say('Reset NPC: '+(result.same ? 'this NPC\'s biography already matches the bundled biography "'+key+'"' : 'the bundled biography "'+key+'" has no biography text this editor can apply')+'. Nothing was changed.'
                            +(result.notes.length ? ' '+result.notes.join(' ') : ''));
                        return;
                    }
                    const names = result.changes.map(change => nameOf(change.key));
                    const confirmText = ['Reset NPC "'+name+'" from the bundled biography "'+key+'"?','','Replaces in the draft: '+names.join(', ')+'.']
                        .concat(result.notes, left.length ? ['Not applied: '+left.join(', ')+'.'] : [])
                        .concat(['','Template fields that are blank leave this NPC\'s text as it is. The name, profile, voice, sentiments and other settings stay as they are. Nothing is stored until you press Save.']).join('\n');
                    if (!window.confirm(confirmText)) { say('Reset NPC cancelled. Nothing was changed.'); if (resetButton.isConnected) resetButton.focus(); return; }
                    // The editor may have changed while the confirmation was open.
                    if (!form.isConnected) return;
                    const after = saved !== record ? 'Reset NPC: this NPC was saved or reloaded meanwhile. Nothing was changed; press Reset NPC again.' : blocked();
                    if (after) { say(after); return; }
                    for (const change of result.changes) {
                        const control = controls.get(change.key).control;
                        control.value = change.value;
                        control.dispatchEvent(new Event('input',{bubbles:true}));
                    }
                    activate('roleplay');
                    say('Reset NPC: applied '+names.join(', ')+' from the bundled biography "'+key+'" to the draft. Review the Roleplay tab, then Save to store it or Close to discard it.'+(result.notes.length ? ' '+result.notes.join(' ') : ''));
                    if (resetButton.isConnected) resetButton.focus();
                });
            }

            // Biography library (the donor's in-editor "NPC Biographies" tab): at the top of Roleplay, a line saying whether a
            // custom or manual template was applied when this NPC registered (GET /npc/{id}/biography-application), and a
            // picker over every NPC Biographies entry (GET /biography-library). Choosing one fills the draft through plan(),
            // with Import Bio's checks and a confirmation; only nonblank template text is offered, as in Reset NPC. Oghma Tags
            // and Voice ID are applied only when their boxes are ticked. Unlike Reset NPC, the entry need not be bound to this
            // NPC: the user picked it. Save is the only write.
            if (typeof apiBase === 'string' && characterId !== null) {
                const LIBRARY_PAGE = 10;
                const SOURCE_NAMES = {stock:'Stock',custom:'Custom',manual:'Manual'};
                const LIBRARY_TEXT = ['core','npc_static_bio','personality','occupation','appearance','speechstyle'];
                const OUTCOMES = {
                    applied:'filled the fields that were empty',
                    no_fields_filled:'matched, but every field already had text, so nothing was filled',
                    profile_locked:'matched, but this NPC was locked, so nothing was filled',
                    base_mismatch:'matched the actor, but its base record differs, so nothing was filled',
                    base_unknown:'matched the actor, but its base record was unknown, so nothing was filled',
                };
                const filledText = value => typeof value === 'string' && value.trim() !== '' && value.trim().toLowerCase() !== 'none';
                const readJson = async path => {
                    let response = null, result = null;
                    try { response = await fetch(apiBase+path,{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(10000)}); result = await response.json(); }
                    catch { result = null; }
                    return {response,result};
                };
                const appliedLine = make('p',{class:'muted npc-field-note npc-bio-applied','data-npc-bio-applied':'',text:'Reading how this NPC got its biography…'});
                const openButton = make('button',{type:'button',class:'secondary','data-npc-bio-library-open':'','aria-expanded':'false','aria-controls':'npc-bio-library-picker',text:'Choose from library…'});
                const searchBox = make('input',{type:'search',maxlength:'128','aria-label':'Search NPC Biographies by name',placeholder:'Search biographies by name…'});
                const searchButton = make('button',{type:'button',class:'secondary',text:'Search'});
                const sourceButtons = ['','stock','custom','manual'].map(value => make('button',{type:'button',class:'npc-bio-source','data-source':value,'aria-pressed':String(value === ''),text:value ? SOURCE_NAMES[value] : 'All'}));
                const withTags = make('input',{type:'checkbox','data-npc-bio-library-tags':''});
                const withVoice = make('input',{type:'checkbox','data-npc-bio-library-voice':''});
                const listStatus = make('p',{class:'muted npc-bio-library-status',role:'status'});
                const list = make('ul',{class:'npc-bio-library-list','aria-label':'NPC Biographies entries'});
                const previous = make('button',{type:'button',class:'secondary',disabled:true,text:'Previous'});
                const next = make('button',{type:'button',class:'secondary',disabled:true,text:'Next'});
                const picker = make('div',{class:'npc-bio-library-picker',id:'npc-bio-library-picker',hidden:true},
                    make('div',{class:'npc-bio-library-search',role:'search'},searchBox,searchButton),
                    make('div',{class:'npc-bio-library-sources',role:'group','aria-label':'Source'},make('strong',{text:'Source:'}),...sourceButtons),
                    make('div',{class:'npc-bio-library-options'},
                        make('label',{},withTags,' Also apply Oghma Tags'),make('label',{},withVoice,' Also apply Voice ID')),
                    listStatus,list,make('div',{class:'pagination npc-bio-library-pages'},previous,next));
                const section = make('section',{class:'npc-tab-section npc-bio-library','aria-labelledby':'npc-bio-library-title','data-npc-bio-library':''},
                    sectionHead('npc-bio-library-title','Biography library','Fill this draft from any biography in NPC Biographies. Blank biography fields leave this NPC\'s text as it is, and nothing is stored until you press Save.',openButton),
                    appliedLine,picker);
                const roleplayPanel = panels.get('roleplay');
                const roleplayHeading = roleplayPanel.querySelector(':scope > h2');
                if (roleplayHeading) roleplayHeading.after(section); else roleplayPanel.prepend(section);

                // The registration report, read once when the editor opens.
                (async () => {
                    const record = saved;
                    const {response,result} = await readJson('/npc/'+characterId+'/biography-application');
                    if (!appliedLine.isConnected || saved?.character_id !== record?.character_id) return;
                    if (!response?.ok || !result || typeof result !== 'object' || !('item' in result)) { appliedLine.textContent = 'Could not read how this NPC got its biography.'; return; }
                    const item = result.item;
                    if (item === null) {
                        appliedLine.textContent = 'No biography applied. Choose one from the library, or use Reset NPC.';
                        return;
                    }
                    const report = item.report && typeof item.report === 'object' ? item.report : {};
                    const outcome = OUTCOMES[report.outcome] || 'reported "'+String(report.outcome ?? 'unknown').slice(0,40)+'"';
                    const filledFields = Object.entries(report.fields && typeof report.fields === 'object' ? report.fields : {})
                        .filter(([,state]) => state === 'filled').map(([field]) => nameOf(field));
                    let template = 'template #'+String(item.template_id).slice(0,12)+' (revision '+item.template_revision+')';
                    const named = await readJson('/biography-template/'+encodeURIComponent(String(item.template_id)));
                    if (named.response?.ok && typeof named.result?.item?.name === 'string') template = 'template "'+named.result.item.name.slice(0,80)+'" (revision '+item.template_revision+')';
                    if (!appliedLine.isConnected) return;
                    appliedLine.textContent = 'When this NPC registered, '+template+' '+outcome+(filledFields.length ? ': '+filledFields.join(', ') : '')+'.';
                })();

                // This NPC's registered actors, read when the picker first opens, so entries bound to this NPC are marked.
                let actors = null;
                const readActors = async () => {
                    const {response,result} = await readJson('/npc-actor?'+new URLSearchParams({'filter[character_id]':String(characterId),limit:'20'}));
                    const items = result?.items;
                    actors = response?.ok && Array.isArray(items) ? items.filter(actor => actor && actor.character_id === characterId) : [];
                };
                const same = (left,right) => typeof left === 'string' && typeof right === 'string' && left.toLowerCase() === right.toLowerCase();
                const matchesThisNpc = target => {
                    if (!target || typeof target !== 'object' || !Array.isArray(actors)) return false;
                    if (target.kind === 'actor') return actors.some(actor => same(actor.plugin,target.plugin) && same(actor.refid,target.formid));
                    if (target.kind === 'base') return actors.some(actor => same(actor.base_plugin,target.plugin) && same(actor.base_formid,target.formid));
                    return false;
                };

                let offset = 0, total = 0, source = '', query = '', reading = 0, inFlight = 0;
                // A stock entry is named by its catalog key ("chief_mauhulakh"); it is shown as words ("Chief Mauhulakh").
                const label = entry => {
                    if (entry.source !== 'stock') return String(entry.name ?? '');
                    return String(entry.npc_name ?? '').replace(/_/g,' ').replace(/(^|\s)(\p{Ll})/gu,(match,space,letter) => space+letter.toUpperCase());
                };
                const summaryOf = entry => entry.source === 'stock' ? entry.preview : entry.fields?.core;
                // inFlight counts reads not yet answered, so a picker reopened after a failed first read searches again.
                const load = async () => {
                    inFlight += 1;
                    try { await readPage(); } finally { inFlight -= 1; }
                };
                const readPage = async () => {
                    const mine = ++reading;
                    listStatus.textContent = 'Reading NPC Biographies…'; previous.disabled = next.disabled = true;
                    if (actors === null) await readActors();
                    const params = {limit:String(LIBRARY_PAGE),offset:String(offset),source};
                    if (query) params.q = query;
                    const {response,result} = await readJson('/biography-library?'+new URLSearchParams(params));
                    if (mine !== reading || !picker.isConnected) return;
                    const items = result?.items;
                    if (!response?.ok || !Array.isArray(items) || !Number.isSafeInteger(result.total)) {
                        list.replaceChildren(); listStatus.textContent = 'NPC Biographies could not be read'+(response ? ' (HTTP '+response.status+')' : '')+'. Try again.'; return;
                    }
                    total = result.total;
                    list.replaceChildren(...items.map(entry => {
                        const use = make('button',{type:'button',class:'secondary','data-npc-bio-library-use':'',text:'Use this'});
                        use.addEventListener('click',() => choose(entry,use));
                        const badges = make('span',{class:'npc-bio-library-badges'},
                            make('span',{class:'npc-bio-library-badge',text:SOURCE_NAMES[entry.source] || 'Entry'}),
                            matchesThisNpc(entry.target) ? make('span',{class:'npc-bio-library-badge is-match',text:'Matches this NPC'}) : null);
                        const text = typeof summaryOf(entry) === 'string' ? Array.from(summaryOf(entry)).slice(0,220).join('') : '';
                        return make('li',{},make('div',{class:'npc-bio-library-entry'},make('strong',{text:label(entry) || 'Unnamed'}),badges,
                            text ? make('p',{class:'muted',text}) : null),use);
                    }));
                    if (!items.length) listStatus.textContent = query ? 'No biographies match "'+query+'".' : 'No biographies to show.';
                    else listStatus.textContent = 'Showing '+(offset+1)+'–'+(offset+items.length)+' of '+total+'.';
                    previous.disabled = offset === 0; next.disabled = offset+items.length >= total;
                };
                const search = () => { query = searchBox.value.trim(); offset = 0; load(); };
                searchButton.addEventListener('click',search);
                searchBox.addEventListener('keydown',event => { if (event.key === 'Enter') { event.preventDefault(); search(); } });
                for (const button of sourceButtons) button.addEventListener('click',() => {
                    source = button.dataset.source; offset = 0;
                    for (const other of sourceButtons) other.setAttribute('aria-pressed',String(other === button));
                    load();
                });
                previous.addEventListener('click',() => { offset = Math.max(0,offset-LIBRARY_PAGE); load(); });
                next.addEventListener('click',() => { offset += LIBRARY_PAGE; load(); });
                openButton.addEventListener('click',() => {
                    const open = picker.hidden;
                    picker.hidden = !open; openButton.setAttribute('aria-expanded',String(open));
                    if (!open) return;
                    // First open: search for this NPC's own name, so its matching entries come first.
                    if (!list.childElementCount && !inFlight) {
                        searchBox.value = typeof saved?.canonical_name === 'string' ? saved.canonical_name.trim().slice(0,128) : '';
                        search();
                    }
                    searchBox.focus();
                });

                // Reads the chosen entry in full (a stock row by name; a template already carries its document) and offers it.
                const choose = async (entry,button) => {
                    if (picking || !page.isConnected) return;
                    const reason = blocked();
                    if (reason) { say(reason); return; }
                    const record = saved, name = label(entry) || 'Unnamed';
                    let fields = null;
                    if (entry.source === 'stock') {
                        picking = true; button.disabled = true; say('Biography library: reading "'+name+'"…');
                        try {
                            const {response,result} = await readJson('/biography-catalog?'+new URLSearchParams({name:String(entry.npc_name ?? '')}));
                            if (response?.ok && result?.item && typeof result.item === 'object' && result.item.npc_name === entry.npc_name) fields = result.item;
                        } finally { picking = false; if (button.isConnected) button.disabled = false; }
                        if (!fields) { say('Biography library: "'+name+'" could not be read. Nothing was changed.'); return; }
                    } else fields = entry.fields && typeof entry.fields === 'object' ? entry.fields : {};
                    if (!page.isConnected || !form.isConnected) return;
                    if (saved !== record) { say('Biography library: this NPC was saved or reloaded meanwhile. Nothing was changed; choose the entry again.'); return; }
                    const data = {};
                    for (const field of LIBRARY_TEXT) if (filledText(fields[field])) data[field] = fields[field];
                    if (Array.isArray(fields.goals) && fields.goals.length) data.chim_goals = fields.goals.map(goal => ({text:goal?.text,status:goal?.status}));
                    else if (filledText(fields.goals)) data.goals = fields.goals;
                    let result;
                    try { result = plan(data); }
                    catch (error) { say('Biography library: '+error.message+' Nothing was changed.'); return; }
                    // Oghma Tags and Voice ID only when their boxes are ticked, the template has a value and the field can be edited.
                    const extras = [];
                    const left = [];
                    for (const [key,box] of [['oghma_knowledge_tags',withTags],['voiceid',withVoice]]) {
                        if (!filledText(fields[key])) continue;
                        if (!box.checked) { left.push(nameOf(key)); continue; }
                        const control = controls.get(key)?.control;
                        if (!control || !usable(key)) { left.push(nameOf(key)+' (read-only here)'); continue; }
                        const value = fields[key].trim();
                        if (control.value !== value) extras.push({key,value});
                    }
                    const changes = result.changes.concat(extras);
                    if (!changes.length) {
                        say('Biography library: '+(result.same ? 'this NPC already has the text of "'+name+'"' : '"'+name+'" has no text this editor can apply')+'. Nothing was changed.'+(result.notes.length ? ' '+result.notes.join(' ') : ''));
                        return;
                    }
                    const names = changes.map(change => nameOf(change.key));
                    const message = ['Fill this NPC\'s draft from "'+name+'" ('+(SOURCE_NAMES[entry.source] || 'library')+')?','','Replaces in the draft: '+names.join(', ')+'.']
                        .concat(result.notes, result.left.concat(left).length ? ['Not applied: '+result.left.concat(left).join(', ')+'.'] : [])
                        .concat(['','Blank biography fields leave this NPC\'s text as it is. The name, profile, sentiments and other settings stay as they are. Nothing is stored until you press Save.']).join('\n');
                    if (!window.confirm(message)) { say('Biography library: cancelled. Nothing was changed.'); if (button.isConnected) button.focus(); return; }
                    // The editor may have changed while the confirmation was open.
                    if (!form.isConnected) return;
                    const after = saved !== record ? 'Biography library: this NPC was saved or reloaded meanwhile. Nothing was changed; choose the entry again.' : blocked();
                    if (after) { say(after); return; }
                    for (const change of changes) {
                        const control = controls.get(change.key).control;
                        control.value = change.value;
                        control.dispatchEvent(new Event('input',{bubbles:true}));
                    }
                    activate('roleplay');
                    say('Biography library: applied '+names.join(', ')+' from "'+name+'" to the draft. Review it, then Save to store it or Close to discard it.'+(result.notes.length ? ' '+result.notes.join(' ') : ''));
                };
            }

            // Donor Profile Versions: a list/detail window over GET /npc/{id}/profile-revisions, the bounded previous
            // profiles kept by ordinary edits (not core_npc_history). Each version is compared with the stored profile the
            // list sent (current_profile) or with the next older version. Restore is an immediate server write, never a
            // draft change: it needs an explicit "Restore this version" step, no unsaved edits, no pending or unknown save,
            // an unlocked NPC and the list's witnesses (revision, profile_hash and current_profile). POST sends exactly
            // {revision_id, expected_revision, expected_profile_hash} with X-Chim-Request npc-profile-restore.
            // Only the route's known refusals (403 invalid_origin, 404, 409 and its own exact 400 checks) wrote nothing.
            // Any other answer, every 5xx included, is an unknown outcome. The restore state lives as long as this editor
            // (closing the window keeps it) and holds the host Save until a reload or a same-state check settles it.
            if (typeof apiBase === 'string' && characterId !== null) {
                // The allowlisted fields of a version and of current_profile. The sentiment seeds are not one.
                const VERSION_FIELDS = ['prompt_head','core','base','npc_static_bio','personality','occupation','appearance','speechstyle',
                    'oghma_knowledge_tags','emote_moods','tags','public_summary','public_appearance','background_life_goals','goals'];
                // The list shown is bounded whatever the server sends; the server keeps at most its retention.
                const VERSIONS_SHOWN = 50, PROFILE_HASH = /^[0-9a-f]{64}$/;
                // The route's own request checks. A 400 with exactly one of these texts was refused before any write.
                const REFUSED_400 = new Set(['Profile versions do not accept query parameters.','Profile versions take a canonical NPC ID.',
                    'Profile restore takes exactly revision_id, expected_revision and expected_profile_hash.','revision_id must be an integer.',
                    'expected_revision must be an integer.','expected_profile_hash must be the profile_hash from the list.',
                    'revision_id and expected_revision must be revision numbers.','The request body must be a JSON object of at most 4 KiB.',
                    'The request body must be a JSON object.']);
                // Donor "Evolution report (AI request)" in the window's header: one explicit POST of {} to
                // /npc/{id}/profile-revisions/evolution-report with X-Chim-Request npc-profile-evolution, answered with
                // {character_id, version_count, report}. Nothing is requested on open. The report is plain text in this window;
                // it writes nothing and leaves the list, the selected version and the restore flow as they are. Only the newest
                // request counts: Cancel, Escape, closing the window or a new request makes an older answer be ignored.
                const REPORT_COST = 'Sends one AI request to the server\'s model, which may use paid tokens. Nothing is saved.';
                const REPORT_TIMEOUT = 120000, REPORT_SHOWN = 20000;
                const versionsButton = make('button',{type:'button',class:'secondary','data-npc-profile-versions':'','aria-haspopup':'dialog',
                    title:'Browse and restore previous versions of this NPC\'s profile',text:'Profile versions'});
                // Donor order: right after View Diary. Without it, after the last biography button, else before Generate or Close.
                const versionsAfter = pageHeading?.querySelector('[data-npc-view-diary]') || pageHeading?.querySelector('[data-npc-bio-reset]') || pageHeading?.querySelector('[data-npc-bio-import]');
                const versionsBefore = pageHeading?.querySelector('[data-npc-biography-generate]') || pageHeading?.querySelector('.npc-editor-actions #cancel-form');
                if (versionsAfter) versionsAfter.after(versionsButton);
                else if (versionsBefore) versionsBefore.before(versionsButton);
                else panels.get('history').append(versionsButton);
                // Under the header: what this editor knows about a restore, with the one next step it offers.
                const versionsStatus = make('p',{class:'npc-biography-status npc-versions-status',id:'npc-versions-notice-text',role:'status','data-npc-versions-status':''});
                const versionsActions = make('div',{class:'npc-versions-notice-actions','data-npc-versions-actions':'',hidden:true});
                summary.append(make('div',{class:'npc-versions-notice','data-npc-versions-notice':''},versionsStatus,versionsActions));
                const plain = value => value !== null && typeof value === 'object' && !Array.isArray(value);
                const isRevision = value => Number.isSafeInteger(value) && value >= 0 && value <= 2147483647;
                // current_profile is usable only as the plain object of exactly the allowlisted fields.
                const isProfile = value => plain(value) && Object.keys(value).length === VERSION_FIELDS.length
                    && VERSION_FIELDS.every(key => Object.prototype.hasOwnProperty.call(value,key));
                // Read logic, kept apart: the whole answer is checked before anything is shown.
                const parseVersions = result => {
                    if (!plain(result) || result.character_id !== characterId || !isRevision(result.revision) || !Array.isArray(result.versions)
                        || !Number.isSafeInteger(result.count) || result.count < result.versions.length) return null;
                    const versions = [];
                    for (const entry of result.versions) {
                        if (!plain(entry) || !isRevision(entry.revision_id) || entry.revision_id < 1 || typeof entry.created_at !== 'string' || !plain(entry.profile)) return null;
                        versions.push({id:entry.revision_id,createdAt:entry.created_at.slice(0,64),profile:entry.profile});
                    }
                    if (new Set(versions.map(version => version.id)).size !== versions.length) return null;
                    versions.sort((left,right) => right.id-left.id);
                    // Without a valid hash and current profile the list is still shown, but Restore is held.
                    const hash = typeof result.profile_hash === 'string' && PROFILE_HASH.test(result.profile_hash) ? result.profile_hash : null;
                    const current = isProfile(result.current_profile) ? result.current_profile : null;
                    return {revision:result.revision,hash,current,retention:Number.isSafeInteger(result.retention) && result.retention > 0 ? result.retention : null,
                        count:result.count,versions:versions.slice(0,VERSIONS_SHOWN)};
                };
                const readVersions = async () => {
                    let response = null, result = null;
                    try {
                        response = await fetch(apiBase+'/npc/'+characterId+'/profile-revisions',{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(15000)});
                        result = await response.json();
                    } catch { result = null; }
                    if (!response) return {error:'The versions could not be read: the server did not answer.'};
                    if (!response.ok) return {error:typeof result?.error === 'string' ? 'The versions could not be read: '+result.error.slice(0,300) : 'The versions could not be read (HTTP '+response.status+').'};
                    return parseVersions(result) || {error:'The server sent a versions list this editor cannot read.'};
                };
                const normalize = value => Array.isArray(value) ? value.map(normalize)
                    : plain(value) ? Object.fromEntries(Object.keys(value).sort().map(key => [key,normalize(value[key])])) : value === undefined ? null : value;
                const same = (left,right) => JSON.stringify(normalize(left)) === JSON.stringify(normalize(right));
                const when = shownDateTime;
                const versionName = version => 'the version from '+when(version.createdAt)+' (version #'+version.id+')';
                const GOAL_NAMES = {active:'Active',completed:'Completed',abandoned:'Abandoned'};
                // Every value is text in the page (textContent); goals read as a list of text and status.
                const showValue = (key,value) => {
                    if (value === undefined) return make('p',{class:'npc-version-empty',text:'Not in this record'});
                    if (value === null) return make('p',{class:'npc-version-empty',text:'Unset'});
                    if (value === '') return make('p',{class:'npc-version-empty',text:'Blank'});
                    if (key === 'goals' && Array.isArray(value) && value.every(goal => plain(goal) && typeof goal.text === 'string')) {
                        if (!value.length) return make('p',{class:'npc-version-empty',text:'No goals'});
                        return make('ol',{class:'npc-version-goals'},...value.map(goal => make('li',{},
                            make('span',{class:'npc-version-goal-status',text:GOAL_NAMES[goal.status] || 'Unknown status'}),' ',make('span',{class:'npc-version-goal-text',text:goal.text}))));
                    }
                    return make('pre',{class:'npc-version-text',text:typeof value === 'string' ? value : JSON.stringify(value,null,2)});
                };
                const lockedHere = () => {
                    const lock = controls.get('lock_profile')?.control;
                    return saved.lock_profile === 1 || saved.lock_profile === true || saved.lock_profile === '1' || lock?.value === '1';
                };
                const hostUnsettled = () => last.phase === 'saving' || last.phase === 'unknown' || last.phase === 'reviewed';
                // Why a restore cannot be sent now, or ''.
                const restoreBlocked = () => {
                    if (!form.isConnected) return 'This editor is closed.';
                    if (importing) return 'Import bio is still reading its file. Wait for it to finish, then restore.';
                    if (resetting) return 'Reset NPC is still reading the bundled biography. Wait for it to finish, then restore.';
                    if (hostUnsettled()) return 'Finish or check your save first. Restore is held until then.';
                    if (memoryHeld()) return 'Finish or check the save for Recollections in History first. Restore is held until then.';
                    if (lockedHere()) return 'This NPC is locked (Lock This NPC), so its profile cannot be restored. Unlock and save it first.';
                    if (last.changed.length) return 'Save or discard your unsaved edits first: a restore replaces the stored profile, and this editor would then be out of date.';
                    if (memoryDirty()) return 'Save or discard your changes to Recollections in History first: a restore reads this NPC again and would drop it.';
                    return '';
                };
                let open = null;
                // This editor's restore state, kept while the window is closed and reopened; a reload replaces the editor and so
                // clears it. sending: a POST is out. unknown: no clear answer; revision and hash are the witnesses it was sent
                // against, for a same-state check. changed: the stored profile is known to differ from this editor (a confirmed
                // restore or a check that saw it move); only a reload settles it. Save and submit are held in every state.
                let restoreState = null;
                versionsHeld = () => restoreState !== null;
                const saveControl = () => page.querySelector('.npc-editor-actions button[type="submit"]') || form.querySelector('.form-actions button[type="submit"]');
                const syncSaveHold = () => {
                    const button = saveControl();
                    if (!button) return;
                    // During a host save the host owns its controls; no restore can start or settle then.
                    if (last.phase !== 'saving') button.disabled = restoreState !== null || last.phase === 'unknown' || last.phase === 'reviewed' || memoryHeld();
                    const described = new Set((button.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean));
                    if (restoreState) described.add(versionsStatus.id); else described.delete(versionsStatus.id);
                    if (described.size) button.setAttribute('aria-describedby',[...described].join(' ')); else button.removeAttribute('aria-describedby');
                };
                const noticeButton = (text,attribute,action) => {
                    const button = make('button',{type:'button',class:attribute === 'data-npc-versions-reload' ? 'save-button' : 'secondary',[attribute]:'',text});
                    button.addEventListener('click',action);
                    return button;
                };
                // A memory save that starts or settles changes the hold too.
                form.addEventListener('chim-npc-memory-change',syncSaveHold);
                // reloadAfter is defined below; the notice's Reload NPC calls it.
                let reloadAfter = () => {};
                const setRestore = (state,focusNotice = false) => {
                    if (!form.isConnected) return;
                    restoreState = state;
                    if (state?.phase === 'changed' && !state.notice) state.notice = state.lead+' This editor still shows the profile from before, so Save is held until you reload the NPC.';
                    versionsStatus.textContent = state ? state.notice : '';
                    versionsActions.replaceChildren();
                    if (state?.phase === 'unknown') versionsActions.append(noticeButton('Check versions','data-npc-versions-check',() => openVersions({check:true})));
                    if (state?.phase === 'changed' && !state.reloading) versionsActions.append(noticeButton('Reload NPC','data-npc-versions-reload',() => reloadAfter()));
                    versionsActions.hidden = !versionsActions.children.length;
                    syncSaveHold();
                    open?.sync();
                    if (focusNotice && !open) (versionsActions.querySelector('button') || versionsButton).focus();
                };
                // Reads this NPC again in place (or reloads the page). A declined or failed reload keeps the hold.
                reloadAfter = async () => {
                    const state = restoreState;
                    if (!form.isConnected || state?.phase !== 'changed' || state.reloading) return;
                    if (last.changed.length || hostUnsettled() || memoryDirty()) {
                        setRestore({...state,notice:state.lead+' The NPC was not reloaded because this editor has unsaved edits or an unsettled save. Copy what you need, discard your edits, then choose Reload NPC. Save is held until then.'},true);
                        return;
                    }
                    setRestore({...state,reloading:true,notice:state.lead+' Reloading the NPC…'});
                    let done = false;
                    if (reload) {
                        try { done = await reload(state.reloadNotice); } catch { done = false; }
                    } else {
                        window.location.reload();
                        await new Promise(resolve => setTimeout(resolve,5000));
                    }
                    // A reloaded editor is a new editor; this one is gone and has nothing left to hold.
                    if (!form.isConnected || done === true) return;
                    setRestore({...state,reloading:false,notice:state.lead+' The NPC was not reloaded (it was kept open, for example for another unsaved change, or the read failed). Save is held until you reload the NPC.'},true);
                };
                // The host's own submit is held too, also for Enter and requestSubmit.
                form.addEventListener('submit',event => {
                    if (!restoreState) return;
                    event.preventDefault(); event.stopImmediatePropagation();
                    syncSaveHold();
                    (versionsActions.querySelector('button') || versionsButton).focus();
                },true);
                const openVersions = ({check = false} = {}) => {
                    if (open || !page.isConnected || !form.isConnected) return;
                    if (!restoreState) versionsStatus.textContent = '';
                    const title = make('h2',{id:'npc-versions-title',tabindex:'-1',text:'NPC Profile Versions'});
                    const subtitle = make('p',{class:'npc-versions-sub',text:typeof saved.canonical_name === 'string' ? saved.canonical_name : ''});
                    const closeButton = make('button',{type:'button',class:'chim-dialog-close','data-versions-close':'','aria-label':'Close',text:'×'});
                    // Read-only windows end with Close in the shared footer, as well as the × in the head.
                    const footClose = make('button',{type:'button',class:'secondary','data-versions-close':'',text:'Close'});
                    const reportButton = make('button',{type:'button',class:'secondary','data-versions-report':'','aria-describedby':'npc-versions-report-cost',
                        title:'Note: this sends one AI request.',text:'Evolution Report'});
                    const status = make('p',{class:'npc-versions-status-line',role:'status','aria-live':'polite','data-versions-status':''});
                    const outcomeBox = make('div',{class:'npc-versions-outcome','data-versions-outcome':'',hidden:true});
                    const reportBox = make('section',{class:'npc-versions-report','aria-labelledby':'npc-versions-report-title','data-versions-report-box':'',hidden:true});
                    const list = make('ul',{class:'npc-versions-items','aria-labelledby':'npc-versions-list-title'});
                    const listBox = make('section',{class:'npc-versions-list','aria-labelledby':'npc-versions-list-title','data-versions-list':''},
                        make('h3',{id:'npc-versions-list-title',text:'Previous versions'}),make('p',{class:'npc-versions-count','data-versions-count':''}),list);
                    const detail = make('section',{class:'npc-versions-detail','aria-labelledby':'npc-version-detail-title','data-versions-detail':''},
                        make('p',{class:'npc-version-empty',id:'npc-version-detail-title',text:'Select a version to view details.'}));
                    const dialog = make('dialog',{class:'npc-versions-dialog','aria-labelledby':'npc-versions-title','aria-describedby':'npc-versions-note','data-npc-versions-dialog':''},
                        make('div',{class:'npc-versions-head chim-dialog-head'},make('div',{class:'npc-versions-titles'},title,subtitle),
                            make('div',{class:'npc-versions-head-actions'},reportButton,make('span',{class:'visually-hidden',id:'npc-versions-report-cost',text:REPORT_COST})),closeButton),
                        make('p',{class:'npc-versions-note',id:'npc-versions-note',text:'Each change to this NPC\'s biography, profile text or goals keeps the previous values here. Restoring keeps the current profile as a new version first.'}),
                        status,outcomeBox,reportBox,make('div',{class:'npc-versions-body'},listBox,detail),
                        make('div',{class:'chim-dialog-foot npc-versions-foot'},footClose));
                    page.append(dialog);
                    // State of this window: the list as read, the selection, a pending write, a refusal to show and the
                    // evolution report (null, or {phase:'loading'|'done'|'error', ...} for the newest request).
                    const view = {data:null,selected:null,compare:'current',unchanged:false,busy:false,confirming:false,token:0,closed:false,note:null,report:null};
                    open = view;
                    const returnFocus = versionsButton;
                    const teardown = () => {
                        if (view.closed) return;
                        view.closed = true; if (open === view) open = null;
                        // A report still being written is dropped with the window; its answer is ignored.
                        if (view.report?.phase === 'loading') { view.report.cancelled = true; view.report.controller.abort(); }
                        view.report = null;
                        observer.disconnect(); window.removeEventListener('pagehide',teardown);
                        if (dialog.open) dialog.close();
                        dialog.remove();
                        if (returnFocus.isConnected) returnFocus.focus();
                    };
                    const observer = new MutationObserver(() => { if (!page.isConnected || !form.isConnected || !dialog.isConnected) teardown(); });
                    observer.observe(page,{childList:true,subtree:true});
                    window.addEventListener('pagehide',teardown);
                    const say = (text,kind = '') => { status.textContent = text; if (kind) status.dataset.kind = kind; else delete status.dataset.kind; };
                    // Restore is offered only with all three witnesses, a settled editor and no unsettled restore.
                    const holdReason = () => {
                        const phase = restoreState?.phase;
                        if (phase === 'sending') return 'A restore is being sent. Wait for the server\'s answer.';
                        if (phase === 'unknown') return 'The last restore has an unknown outcome. Check versions first instead of sending it again.';
                        if (phase === 'changed') return 'This editor is out of date: the stored profile changed. Reload the NPC first.';
                        if (view.data && view.data.hash === null) return 'This server did not send the profile witness (profile_hash) that a restore needs, so versions can be read but not restored here.';
                        if (view.data && view.data.current === null) return 'This server did not send the current profile (current_profile) that a restore is checked against, so versions can be read but not restored here.';
                        return restoreBlocked();
                    };
                    const setBusy = busy => {
                        view.busy = busy;
                        if (busy) dialog.setAttribute('aria-busy','true'); else dialog.removeAttribute('aria-busy');
                        for (const control of dialog.querySelectorAll('button, input')) {
                            if (busy) { control.dataset.versionsWasDisabled = control.disabled ? '1' : ''; control.disabled = true; }
                            else if ('versionsWasDisabled' in control.dataset) { control.disabled = control.dataset.versionsWasDisabled === '1'; delete control.dataset.versionsWasDisabled; }
                        }
                    };
                    // After a redraw removed the focused control: the outcome, else the selected version's Restore, else the title.
                    const settleFocus = (preferred = null) => {
                        if (view.closed) return;
                        const active = document.activeElement;
                        if (!preferred && active && active !== document.body && dialog.contains(active)) return;
                        const target = (preferred?.isConnected && preferred) || (!outcomeBox.hidden && outcomeBox.querySelector('h3')) || detail.querySelector('[data-version-restore]') || title;
                        target.focus();
                    };
                    const close = () => { if (!view.busy) teardown(); };
                    closeButton.addEventListener('click',close);
                    footClose.addEventListener('click',close);
                    // The evolution report box. A report never changes the list, the selection or the restore state.
                    const renderReport = () => {
                        const report = view.report;
                        reportButton.setAttribute('aria-disabled',report?.phase === 'loading' ? 'true' : 'false');
                        if (!report) { reportBox.hidden = true; reportBox.replaceChildren(); delete reportBox.dataset.phase; return; }
                        const heading = make('h3',{id:'npc-versions-report-title',tabindex:'-1',
                            text:report.phase === 'error' ? 'Evolution report not available' : 'Evolution report'});
                        const actions = make('div',{class:'npc-versions-report-actions'});
                        const parts = [];
                        if (report.phase === 'loading') {
                            parts.push(make('p',{class:'npc-versions-report-meta',text:'Writing the report… One AI request was sent; it may take a minute. Nothing is saved. You can keep browsing versions.'}));
                            const cancel = make('button',{type:'button',class:'secondary','data-versions-report-cancel':'',text:'Cancel request'});
                            cancel.addEventListener('click',() => cancelReport());
                            actions.append(cancel);
                        } else {
                            if (report.phase === 'done') {
                                parts.push(make('p',{class:'npc-versions-report-meta','data-versions-report-meta':'',
                                    text:'Written by AI from '+report.count+' profile version'+(report.count === 1 ? '' : 's')+'. Not saved. Requesting it again sends another AI request.'}));
                                parts.push(make('div',{class:'npc-versions-report-text','data-versions-report-text':'',tabindex:'0','aria-label':'Evolution report text',text:report.text}));
                                if (report.shortened) parts.push(make('p',{class:'npc-versions-report-meta',text:'Shortened to the first '+REPORT_SHOWN+' characters.'}));
                            } else {
                                parts.push(make('p',{class:'npc-versions-report-error','data-versions-report-error':'',text:report.text}));
                            }
                            const hide = make('button',{type:'button',class:'secondary','data-versions-report-hide':'',text:'Hide report'});
                            hide.addEventListener('click',() => { if (view.busy) return; view.report = null; renderReport(); reportButton.focus(); });
                            actions.append(hide);
                        }
                        reportBox.replaceChildren(make('div',{class:'npc-versions-report-head'},heading,actions),...parts);
                        reportBox.dataset.phase = report.phase;
                        if (report.phase === 'loading') reportBox.setAttribute('aria-busy','true'); else reportBox.removeAttribute('aria-busy');
                        reportBox.hidden = false;
                    };
                    // Drops the pending request: its answer is ignored even when the server still finishes the AI request.
                    const cancelReport = (quiet = false) => {
                        const report = view.report;
                        if (report?.phase !== 'loading') return false;
                        report.cancelled = true; report.controller.abort();
                        view.report = null; renderReport();
                        if (!quiet) {
                            say('Evolution report cancelled. The server may still finish the AI request, but its answer is ignored here. Nothing was saved.');
                            reportButton.focus();
                        }
                        return true;
                    };
                    const requestReport = async () => {
                        if (view.closed || view.busy) return;
                        if (view.report?.phase === 'loading') { say('An evolution report is already being written. Cancel it to stop waiting.'); return; }
                        if (view.data && view.data.count === 0) { say('No previous versions yet, so there is no evolution to report. Nothing was requested.','error'); return; }
                        const report = {phase:'loading',controller:new AbortController(),cancelled:false,timedOut:false};
                        view.report = report; renderReport();
                        say('Evolution report requested (one AI request).');
                        reportBox.querySelector('[data-versions-report-cancel]')?.focus();
                        const timer = setTimeout(() => { report.timedOut = true; report.controller.abort(); },REPORT_TIMEOUT);
                        let response = null, result = null;
                        try {
                            response = await fetch(apiBase+'/npc/'+characterId+'/profile-revisions/evolution-report',{method:'POST',cache:'no-store',
                                headers:{'Content-Type':'application/json',Accept:'application/json','X-Chim-Request':'npc-profile-evolution'},body:'{}',signal:report.controller.signal});
                            result = await response.json();
                        } catch { result = null; }
                        clearTimeout(timer);
                        // A late answer: cancelled, replaced, overtaken by a restore, or its window or editor is gone.
                        if (report.cancelled || view.closed || view.busy || view.report !== report || !form.isConnected) return;
                        const error = typeof result?.error === 'string' ? result.error.slice(0,300) : '';
                        const valid = response?.ok && plain(result) && result.character_id === characterId && Number.isSafeInteger(result.version_count)
                            && result.version_count >= 0 && typeof result.report === 'string' && result.report.trim() !== '';
                        if (valid) {
                            const text = result.report.trim();
                            view.report = {phase:'done',count:result.version_count,text:text.slice(0,REPORT_SHOWN),shortened:text.length > REPORT_SHOWN};
                            say('Evolution report ready.');
                        } else {
                            const text = report.timedOut ? 'No answer within '+(REPORT_TIMEOUT/1000)+' seconds. The server may still finish the AI request, but its answer is ignored here.'
                                : !response ? 'The server did not answer.'
                                : !response.ok ? (error || 'HTTP '+response.status+'.')
                                : 'The server sent a report this editor cannot read.';
                            view.report = {phase:'error',text:text+' Nothing was saved.'};
                            say('Evolution report not available.','error');
                        }
                        renderReport();
                        // Focus follows the answer only when it was still waiting on Cancel (or nothing in the window).
                        const active = document.activeElement;
                        if (!active || active === document.body || !dialog.contains(active) || reportBox.contains(active) || active === reportButton) reportBox.querySelector('h3').focus();
                    };
                    reportButton.addEventListener('click',() => requestReport());
                    // Escape: leaves the confirmation step first, then a pending report, then closes; ignored while a restore is being sent.
                    const escape = () => {
                        if (view.busy) { say('Restoring… The window stays open until the server answers.'); return; }
                        if (view.confirming) { cancelConfirm(); return; }
                        if (cancelReport()) return;
                        teardown();
                    };
                    dialog.addEventListener('keydown',event => { if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); escape(); } });
                    dialog.addEventListener('cancel',event => { event.preventDefault(); escape(); });
                    // A close the browser forced past cancel: reopened while a restore is out, otherwise cleaned up.
                    dialog.addEventListener('close',() => {
                        if (view.closed) return;
                        if (view.busy && page.isConnected && form.isConnected && dialog.isConnected) {
                            try { dialog.showModal(); say('Restoring… The window stays open until the server answers.'); return; } catch {}
                        }
                        teardown();
                    });
                    const fields = (version,other) => VERSION_FIELDS.map(key => {
                        const value = version.profile[key];
                        const known = plain(other) && Object.prototype.hasOwnProperty.call(other,key);
                        const base = known ? other[key] : undefined;
                        return {key,value,base,known,changed:known && !same(value,base)};
                    });
                    let cancelConfirm = () => {};
                    const renderDetail = () => {
                        const version = view.data?.versions.find(entry => entry.id === view.selected);
                        view.confirming = false;
                        if (!version) { detail.replaceChildren(make('p',{class:'npc-version-empty',id:'npc-version-detail-title',text:view.data?.versions.length ? 'Select a version to view details.' : ''})); return; }
                        const index = view.data.versions.indexOf(version), older = view.data.versions[index+1] || null;
                        const current = view.data.current;
                        // The oldest version has nothing older, so it is compared with the current profile.
                        const compareWith = view.compare === 'previous' && older ? 'previous' : 'current';
                        const against = compareWith === 'previous' ? older.profile : current;
                        const rows = fields(version,against);
                        const changed = rows.filter(row => row.changed);
                        const otherName = compareWith === 'previous' ? 'Older version' : 'Current profile';
                        const radio = (value,text,disabled = false) => make('label',{class:'npc-version-compare-choice'},
                            make('input',{type:'radio',name:'npc-version-compare',value,checked:compareWith === value,disabled,'data-versions-compare':value}),text);
                        const compare = make('fieldset',{class:'npc-version-compare'},make('legend',{text:'Compare with'}),
                            radio('current',current ? 'Current profile' : 'Current profile (not sent)',!current),radio('previous',older ? 'Previous (older) version' : 'Previous version (none older)',!older));
                        const unchangedBox = make('input',{type:'checkbox',checked:view.unchanged,'data-versions-unchanged':''});
                        const reason = holdReason();
                        const restore = make('button',{type:'button',class:'save-button npc-version-restore','data-version-restore':'','aria-disabled':reason ? 'true' : null,
                            'aria-describedby':reason ? 'npc-version-hold' : null,text:'Restore this version'});
                        const hold = reason ? make('p',{class:'npc-version-hold',id:'npc-version-hold','data-version-hold':'',text:reason}) : null;
                        const otherText = compareWith === 'previous' ? 'older version' : 'current profile';
                        const summaryText = !against ? 'The server did not send the current profile, so this version is shown without a comparison.'+(older ? ' Choose the previous version to compare with it.' : '')
                            : (changed.length ? changed.length+' of '+VERSION_FIELDS.length+' fields differ from the '+otherText+': '+changed.map(row => labels[row.key] || row.key).join(', ')+'.'
                                : 'No field differs from the '+otherText+'.')+(view.compare === 'previous' && !older ? ' This is the oldest version kept, so it is compared with the current profile.' : '');
                        const confirm = make('section',{class:'npc-version-confirm','aria-labelledby':'npc-version-confirm-title','data-version-confirm':'',hidden:true});
                        const list = make('dl',{class:'npc-version-fields'});
                        for (const row of rows) {
                            if (!view.unchanged && !row.changed && against) continue;
                            const name = labels[row.key] || row.key;
                            list.append(make('div',{class:'npc-version-field','data-version-field':row.key,'data-changed':row.changed ? 'true' : null},
                                make('dt',{},name,row.changed ? make('span',{class:'npc-version-badge',text:'Changed'}) : null),
                                make('dd',{},make('div',{class:'npc-version-value'},make('span',{class:'npc-version-caption',text:'This version'}),showValue(row.key,row.value)),
                                    row.changed ? make('div',{class:'npc-version-other'},make('span',{class:'npc-version-caption',text:otherName}),showValue(row.key,row.base)) : null)));
                        }
                        if (!list.children.length) list.append(make('p',{class:'npc-version-empty',text:'Every field matches. Show unchanged fields to read them.'}));
                        detail.replaceChildren(
                            make('div',{class:'npc-version-head'},
                                make('div',{},make('h3',{id:'npc-version-detail-title',text:'Version from '+when(version.createdAt)}),
                                    make('p',{class:'npc-version-meta'},make('time',{datetime:version.createdAt,text:version.createdAt}),' · version #'+version.id)),
                                make('div',{class:'npc-version-actions'},restore,hold)),
                            confirm,
                            make('div',{class:'npc-version-tools'},compare,make('label',{class:'npc-version-unchanged'},unchangedBox,'Show unchanged fields')),
                            make('p',{class:'npc-version-summary','data-version-summary':'',text:summaryText}),
                            list);
                        for (const input of compare.querySelectorAll('input')) input.addEventListener('change',() => { view.compare = input.value; renderDetail(); detail.querySelector('[data-versions-compare="'+input.value+'"]')?.focus(); });
                        unchangedBox.addEventListener('change',() => { view.unchanged = unchangedBox.checked; renderDetail(); detail.querySelector('[data-versions-unchanged]')?.focus(); });
                        cancelConfirm = (quiet = false) => {
                            if (!view.confirming) return;
                            view.confirming = false; confirm.hidden = true; confirm.replaceChildren();
                            if (!quiet) say('Restore cancelled. Nothing was changed.');
                            if (restore.isConnected) restore.focus();
                        };
                        restore.addEventListener('click',() => {
                            if (view.busy) return;
                            const why = holdReason();
                            if (why) { say(why,'error'); return; }
                            view.note = null; renderOutcome();
                            // The confirmation names what changes against the stored profile the list sent, whatever is being compared.
                            const data = view.data;
                            const replaced = fields(version,data.current).filter(row => row.changed).map(row => labels[row.key] || row.key);
                            const confirmButton = make('button',{type:'button',class:'save-button','data-version-confirm-restore':'',text:'Restore this version'});
                            const cancelButton = make('button',{type:'button',class:'secondary','data-version-confirm-cancel':'',text:'Cancel'});
                            confirm.replaceChildren(
                                make('h4',{id:'npc-version-confirm-title',tabindex:'-1',text:'Restore '+versionName(version)+'?'}),
                                make('p',{text:replaced.length ? 'Replaces in the stored profile: '+replaced.join(', ')+'.' : 'This version matches the stored profile as the list read it; the server decides whether anything changes.'}),
                                make('p',{text:'This writes to the server now; it is not a draft. The current profile is kept as a new version first, so you can restore it from this list. Name, voice, lock, profile assignment, settings and learned sentiments stay as they are.'}),
                                make('div',{class:'npc-version-confirm-actions'},confirmButton,cancelButton));
                            confirm.hidden = false; view.confirming = true;
                            say('');
                            confirm.querySelector('h4').focus();
                            cancelButton.addEventListener('click',() => cancelConfirm());
                            confirmButton.addEventListener('click',() => send(version,data));
                        });
                    };
                    const renderList = () => {
                        const data = view.data;
                        list.replaceChildren();
                        const count = listBox.querySelector('[data-versions-count]');
                        // With no versions there is nothing to select, so the empty detail pane is left out.
                        dialog.classList.toggle('is-empty',!data.versions.length);
                        if (!data.versions.length) {
                            count.textContent = 'No previous versions yet.';
                            return;
                        }
                        count.textContent = data.count+' kept'+(data.retention ? ', up to '+data.retention : '')+(data.count > data.versions.length ? '; showing the newest '+data.versions.length : '')+'. Newest first.';
                        data.versions.forEach((version,index) => {
                            const button = make('button',{type:'button',class:'npc-versions-item','data-version-id':String(version.id),'aria-current':version.id === view.selected ? 'true' : null},
                                make('span',{class:'npc-versions-item-when',text:when(version.createdAt)}),
                                make('span',{class:'npc-versions-item-meta',text:'Version #'+version.id+(index === 0 ? ' · newest' : '')}));
                            button.addEventListener('click',() => {
                                if (view.busy) return;
                                view.selected = version.id;
                                for (const item of list.querySelectorAll('[aria-current]')) item.removeAttribute('aria-current');
                                button.setAttribute('aria-current','true');
                                say('');
                                renderDetail();
                            });
                            list.append(make('li',{},button));
                        });
                    };
                    // The outcome box: this editor's restore state first, else the last refusal in this window.
                    const renderOutcome = () => {
                        const state = restoreState;
                        let heading = '', text = '', action = null;
                        if (state?.phase === 'unknown') {
                            heading = 'Restore outcome unknown';
                            text = 'No clear answer came back ('+state.reason+'). The profile may or may not have been restored, and a request that timed out could still reach the server. Restore and Save are held. Do not send the restore again: check the versions, which reads the stored profile.';
                            action = make('button',{type:'button',class:'secondary','data-versions-check':'',text:'Check versions'});
                            action.addEventListener('click',checkUnknown);
                        } else if (state?.phase === 'changed') {
                            heading = state.heading;
                            text = state.notice;
                            if (!state.reloading) {
                                action = make('button',{type:'button',class:'save-button','data-versions-reload':'',text:'Reload NPC'});
                                action.addEventListener('click',() => { teardown(); reloadAfter(); });
                            }
                        } else if (view.note) ({heading,text} = view.note);
                        if (!heading) { outcomeBox.hidden = true; outcomeBox.replaceChildren(); return; }
                        outcomeBox.replaceChildren(make('h3',{id:'npc-versions-outcome-title',tabindex:'-1',text:heading}),make('p',{text}),
                            action ? make('div',{class:'npc-versions-outcome-actions'},action) : null);
                        outcomeBox.hidden = false;
                    };
                    const focusOutcome = () => settleFocus(outcomeBox.hidden ? null : outcomeBox.querySelector('h3'));
                    // Called when this editor's restore state changes. A pending write keeps its controls as they are.
                    view.sync = () => { if (view.closed) return; renderOutcome(); if (!view.busy && view.data) renderDetail(); };
                    // Reads the list (again). notice replaces the loading text afterwards; the selection is kept when still listed.
                    const load = async (notice = '',after = null) => {
                        const token = ++view.token;
                        say('Loading versions…'); setBusy(false);
                        list.replaceChildren(make('li',{class:'npc-version-empty',text:'Loading…'}));
                        listBox.querySelector('[data-versions-count]').textContent = '';
                        detail.replaceChildren(make('p',{class:'npc-version-empty',id:'npc-version-detail-title',text:'Loading…'}));
                        const data = await readVersions();
                        if (view.closed || token !== view.token || !form.isConnected) return;
                        if (data.error) {
                            view.data = null;
                            const retry = make('button',{type:'button',class:'secondary','data-versions-retry':'',text:'Try again'});
                            retry.addEventListener('click',() => load());
                            list.replaceChildren(make('li',{class:'npc-versions-error'},make('p',{text:data.error}),retry));
                            detail.replaceChildren(make('p',{class:'npc-version-empty',id:'npc-version-detail-title',text:''}));
                            say(data.error+(notice ? ' '+notice : '')+(restoreState?.phase === 'unknown' ? ' The restore outcome is still unknown.' : ''),'error');
                            settleFocus(retry);
                            return;
                        }
                        view.data = data;
                        if (!data.versions.some(version => version.id === view.selected)) view.selected = data.versions[0]?.id ?? null;
                        renderList(); renderDetail();
                        say(notice || '');
                        if (after) after(data); else settleFocus();
                    };
                    // Unknown outcome: a new read settles it only when the stored profile is exactly the one the restore was sent against.
                    const checkUnknown = () => {
                        const held = restoreState;
                        if (held?.phase !== 'unknown' || view.busy) return;
                        load('',data => {
                            if (restoreState !== held) { settleFocus(); return; }
                            if (data.hash === null) {
                                say('The list came back without its profile witness (profile_hash), so this check cannot tell whether the restore was stored. Restore and Save stay held.','error');
                                focusOutcome();
                                return;
                            }
                            if (data.revision === held.revision && data.hash === held.hash) {
                                // The original request could still arrive after this read. A later Save compares this same profile.
                                profileSaveWitness = data.hash;
                                setRestore(null);
                                say('The stored profile still matches. A timed-out restore can still arrive. Save will check the profile again before applying your edits.');
                                settleFocus(title);
                                return;
                            }
                            setRestore({phase:'changed',heading:'The stored profile changed',
                                lead:'Profile versions: the stored profile changed after the restore was sent, so the restore was probably stored (or someone else edited this NPC).',
                                reloadNotice:'The NPC was read again after the profile versions check.'});
                            say('');
                            focusOutcome();
                        });
                    };
                    const send = async (version,data) => {
                        if (view.busy || restoreState) return;
                        const why = holdReason() || (data !== view.data ? 'The list was read again. Check the version, then restore again.' : '');
                        if (why) { cancelConfirm(true); say(why,'error'); return; }
                        const body = {revision_id:version.id,expected_revision:data.revision,expected_profile_hash:data.hash};
                        view.note = null;
                        // An explicit restore supersedes the evolution report: a pending request is cancelled (its answer is
                        // ignored) and a shown report or error is cleared, since it describes the profile before this restore.
                        // Nothing in the box can then redraw, take focus or offer a live control while the restore is out.
                        const dropped = view.report?.phase === 'loading' ? 'cancelled' : view.report ? 'cleared' : '';
                        if (!cancelReport(true) && view.report) { view.report = null; renderReport(); }
                        setBusy(true);
                        setRestore({phase:'sending',notice:'Profile versions: a restore is being sent. Save is held until the server answers.'});
                        say('Restoring '+versionName(version)+'… '+(dropped === 'cancelled' ? 'The pending evolution report was cancelled; its answer is ignored. '
                            : dropped ? 'The evolution report was cleared: it described the profile before this restore. ' : '')+'Wait for the server\'s answer; this window stays open until it comes.');
                        let response = null, result = null, failure = 'the connection failed';
                        try {
                            response = await fetch(apiBase+'/npc/'+characterId+'/profile-revisions',{method:'POST',cache:'no-store',
                                headers:{'Content-Type':'application/json',Accept:'application/json','X-Chim-Request':'npc-profile-restore'},body:JSON.stringify(body),signal:AbortSignal.timeout(30000)});
                            result = await response.json();
                        } catch (error) {
                            result = null;
                            if (!response && error?.name === 'TimeoutError') failure = 'no answer within 30 seconds';
                        }
                        if (!form.isConnected) return;
                        const live = !view.closed;
                        if (live) setBusy(false);
                        const code = response?.status ?? 0;
                        const error = typeof result?.error === 'string' ? result.error.slice(0,300) : '';
                        const item = result?.item;
                        const ok = response?.ok && plain(result) && typeof result.changed === 'boolean' && isRevision(result.revision) && plain(item) && item.character_id === characterId;
                        if (ok && result.changed) {
                            setRestore({phase:'changed',heading:'Profile restored',
                                lead:'Profile versions: restored '+versionName(version)+'. The profile from before was kept as a new version.',
                                reloadNotice:'Profile restored: '+versionName(version)+'. The NPC was read again.'});
                            if (live) teardown();
                            reloadAfter();
                            return;
                        }
                        // A known refusal wrote nothing. The window reads the list again or shows why; a closed one reports under the header.
                        const refused = (heading,text,reread = false) => {
                            setRestore(null);
                            if (!live) { versionsStatus.textContent = 'Profile versions: '+text; return; }
                            if (reread) { load(text); return; }
                            view.note = {heading,text};
                            say('Restore refused: '+(error || 'HTTP '+code)+'. Nothing was restored.','error');
                            view.sync(); focusOutcome();
                        };
                        if (ok) return refused('','Nothing was changed: this version already matches the stored profile.',true);
                        if (code === 409 && /lock/i.test(error)) return refused('NPC is locked','The server refused the restore because this NPC is locked (Lock This NPC). Nothing was restored. Unlock it and save, then restore.');
                        if (code === 409) return refused('','Nothing was restored: this NPC\'s profile changed since the list was read. The list was read again; check the version and restore again if you still want it.',true);
                        if (code === 404) return refused('','Nothing was restored: that version is no longer kept. The list was read again.',true);
                        if (code === 403 && result?.error === 'invalid_origin') return refused('Restore refused','The server did not accept the restore as coming from this page (invalid_origin). Nothing was restored. Reload the page, then try again.');
                        if (code === 400 && REFUSED_400.has(result?.error)) return refused('Restore refused','The server refused the request before writing: '+error+' Nothing was restored.');
                        // Any other answer, a 5xx with an error text included, may or may not have stored the restore.
                        const reason = !response ? failure : response.ok ? 'HTTP '+code+' with an answer this editor cannot read' : 'HTTP '+code+(error ? ': '+error : '');
                        setRestore({phase:'unknown',revision:data.revision,hash:data.hash,reason,
                            notice:'Profile versions: restore outcome unknown ('+reason+'). Save is held until you check the versions. Do not send the restore again.'},!live);
                        if (!live) return;
                        say('Restore outcome unknown.','error');
                        focusOutcome();
                    };
                    dialog.showModal();
                    title.focus();
                    renderOutcome();
                    if (check && restoreState?.phase === 'unknown') checkUnknown(); else load();
                };
                versionsButton.addEventListener('click',() => openVersions());
            }
        }

        // Actions: the donor's Visit and Teleport cards, plus Return, done by the game through POST /npc-travel
        // {playthrough_id, session_id, character_id, action} for the load this page was opened on. A move is never
        // retried: an unconfirmed one says so, because the game may have moved already.
        {
            const travelOk = characterId !== null && typeof apiRoot === 'string' && LOADED_GAME.state === 'local-active';
            const note = make('p',{class:'npc-action-note',id:'npc-actions-gap',role:'status','aria-live':'polite',
                text:characterId === null ? 'Save this NPC first. Visit, Teleport and Return need a saved NPC.'
                    : LOADED_GAME.state === 'inactive' ? 'No game is loaded. Load a save, then reload this page.'
                    : !travelOk ? 'This page did not receive the loaded game. Reload the page.'
                    : 'The NPC must be one CHIM manages in the loaded game.'});
            const TRAVEL_DONE = {
                visit:'Done: the player was moved to this NPC.',
                teleport:'Done: this NPC was moved to the player. Return sends them back.',
                return:'Done: this NPC was moved back to where they stood before the Teleport.',
            };
            const TRAVEL_BLOCKED = {
                visit:'The game could not move the player now. Close any game menu and check that the NPC is placed in the world.',
                teleport:'The game could not move this NPC now. They may be disabled or not placed in the world.',
                return:'The game could not move this NPC now. They may be disabled or not placed in the world.',
            };
            const travelButtons = [];
            const travel = async (action,button) => {
                if (travelButtons.some(item => item.disabled)) return;
                travelButtons.forEach(item => { item.disabled = true; });
                note.textContent = 'Asking the game…';
                let status = 0, data = null;
                try {
                    const response = await fetch(apiRoot+'/npc-travel',{method:'POST',cache:'no-store',credentials:'same-origin',
                        headers:{'Content-Type':'application/json',Accept:'application/json','X-Chim-Request':'npc-travel'},
                        body:JSON.stringify({playthrough_id:LOADED_GAME.playthroughId,session_id:LOADED_GAME.sessionId,character_id:characterId,action}),
                        signal:AbortSignal.timeout(15000)});
                    status = response.status;
                    data = await response.json().catch(() => null);
                } catch { status = 0; }
                travelButtons.forEach(item => { item.disabled = false; });
                const state = status === 200 ? data?.state : null;
                note.textContent = state === 'done' && data.action === action ? TRAVEL_DONE[action]
                    : state === 'blocked' ? TRAVEL_BLOCKED[action]
                    : state === 'no_return' ? 'No earlier place is saved for this NPC. Teleport them first.'
                    : state === 'full' ? 'Too many NPCs are waiting for a Return. Return some of them first.'
                    : state === 'inactive' ? 'The loaded game changed since this page opened. Reload the page.'
                    : status === 0 || state === 'unavailable' ? 'The game did not confirm the move. Check the game before you try again.'
                    : 'The server refused the request (HTTP '+status+').';
                button.focus();
            };
            const actionCard = (title,text,action) => {
                let button;
                if (travelOk) {
                    button = make('button',{type:'button',class:'secondary','aria-describedby':'npc-actions-gap',text:title});
                    button.addEventListener('click',() => travel(action,button));
                    travelButtons.push(button);
                } else {
                    button = unavailableButton(title,'npc-actions-gap');
                }
                return make('article',{class:'npc-action-card'},make('div',{},make('h3',{text:title}),make('p',{text})),button);
            };
            // Say a line: POST /npc-say {character_id, text}. The server voices it with this NPC's voice and the game speaks it
            // without the AI; it is not added to the dialogue history. Only "sent" means the game took the line.
            const sayText = make('input',{type:'text',class:'npc-say-text',maxlength:'500','aria-label':'Line to say',placeholder:'What should this NPC say?'});
            const sayStatus = make('p',{class:'npc-say-status',role:'status','aria-live':'polite'});
            let sayButton;
            if (characterId !== null && typeof apiRoot === 'string') {
                sayButton = make('button',{type:'button',class:'secondary',text:'Say'});
                const say = async () => {
                    const text = sayText.value.trim();
                    if (sayButton.disabled) return;
                    if (!text) { sayStatus.textContent = 'Type a line first.'; sayText.focus(); return; }
                    sayButton.disabled = true; sayStatus.textContent = 'Voicing the line…';
                    let status = 0, data = null;
                    try {
                        const response = await fetch(apiRoot+'/npc-say',{method:'POST',cache:'no-store',credentials:'same-origin',
                            headers:{'Content-Type':'application/json',Accept:'application/json','X-Chim-Request':'npc-say'},
                            body:JSON.stringify({character_id:characterId,text}),signal:AbortSignal.timeout(60000)});
                        status = response.status;
                        data = await response.json().catch(() => null);
                    } catch { status = 0; }
                    sayButton.disabled = false;
                    const state = status === 200 ? data?.state : null;
                    if (state === 'sent') sayText.value = '';
                    sayStatus.textContent = state === 'sent' ? 'Sent: the NPC will say it in game.'
                        : state === 'not_sent' ? 'The game did not take the line. Check that a save is loaded and this NPC is in the game, then try again in a moment.'
                        : status === 0 ? 'No answer from the server, so the line may or may not have been sent.'
                        : 'The server refused the line (HTTP '+status+'). A line is 1 to 500 characters.';
                };
                sayButton.addEventListener('click',say);
                sayText.addEventListener('keydown',event => { if (event.key === 'Enter') { event.preventDefault(); say(); } });
            } else {
                sayText.disabled = true;
                sayStatus.textContent = 'Save this NPC first.';
                sayButton = unavailableButton('Say','npc-actions-gap');
            }
            panels.get('actions').append(note,
                make('div',{class:'npc-action-list'},
                    actionCard('Visit','Move the player to this NPC\'s current position.','visit'),
                    actionCard('Teleport','Move this NPC to the player\'s current position and save their previous location.','teleport'),
                    actionCard('Return','Move this NPC back to where they stood before their last Teleport.','return'),
                    make('article',{class:'npc-action-card'},
                        make('div',{},make('h3',{text:'Say a line'}),make('p',{text:'Make this NPC speak your line in game, in their own voice. The line is added to the event log as something they said.'}),sayText,sayStatus),
                        sayButton)));
        }

        // Background Life: the donor dashboard over this server's Background Life routes, for this NPC's character ID in
        // the active playthrough. GET /bgl/journal?character_id= reads the roster and this NPC's newest entries;
        // POST /bgl/run (Run now) and POST /bgl/inception (Set Thought) are same-origin checked and name the NPC by ID.
        // Roster membership and modes are edited as individual bgl.* settings.
        // Send Letter: one POST /bgl/letter {playthrough_id, character_id} for the playthrough and roster row of the same
        // journal read that enabled it (eligible, consent not Off, and no letter pending). Only an exact 202 bgl.letter.queued
        // echo of that playthrough and NPC with a task_id counts, and it means queued only: completion is never inferred
        // (this NPC's scheduled runs write letters too). Stored letters show in Recent Activity on their own; none is
        // delivered in game.
        let backgroundLife = null, bglHostRead = null, bglHostStarted = null;
        if (characterId && typeof apiRoot === 'string' && typeof shell?.dataset.apiBase === 'string') {
            const panel = panels.get('background-life');
            const editable = mode === 'edit';
            const summaryItem = (key,title) => make('div',{class:'npc-bgl-item'},make('dt',{text:title}),make('dd',{'data-bgl':key,text:'Loading…'}));
            // On/Off (the donor's state button): a toggle in Edit NPC, a read-only chip in View NPC. Both show this NPC's
            // own bgl.enabled from the settings read; Status below is the active playthrough's roster.
            // In Edit NPC the toggle's pressed state carries On/Off, so the visible word is not read twice.
            const enrollState = make('span',{class:'npc-bgl-toggle-state','aria-hidden':editable ? 'true' : null,text:'…'});
            const state = editable
                ? make('button',{type:'button',class:'npc-bgl-state npc-bgl-toggle','data-bgl-state':'','data-bgl-enrollment':'','aria-pressed':'false','aria-disabled':'true',
                    'aria-describedby':'npc-bgl-enrollment-status npc-bgl-enrollment-note'},make('span',{text:'Background Life'}),' ',enrollState)
                : make('span',{class:'npc-bgl-state','data-bgl-state':''},'Background Life ',enrollState);
            const enrollStatus = make('p',{class:'npc-bgl-enrollment-status',id:'npc-bgl-enrollment-status','data-bgl-enrollment-status':'',role:'status','aria-live':'polite'});
            const runButton = make('button',{type:'button',class:'secondary npc-bgl-request','data-bgl-run':'',disabled:true,'aria-describedby':'npc-bgl-run-note',text:'Run Now'});
            const thought = make('textarea',{rows:'3',maxlength:String(BGL_INCEPTION_MAX),disabled:true,'aria-labelledby':'npc-bgl-thought-label','aria-describedby':'npc-bgl-thought-note','data-bgl-thought':'',
                placeholder:'Give this NPC a one-time thought for their next Background Life decision.'});
            const thoughtButton = make('button',{type:'button',class:'secondary npc-bgl-request','data-bgl-inception':'',disabled:true,text:'Set Thought'});
            const letterButton = make('button',{type:'button',class:'secondary npc-bgl-request','data-bgl-letter':'',disabled:true,'aria-describedby':'npc-bgl-letter-status npc-bgl-letter-note',text:'Send Letter'});
            const letterStatus = make('p',{class:'npc-bgl-letter-status',id:'npc-bgl-letter-status','data-bgl-letter-status':'',role:'status','aria-live':'polite'});
            // Write a Letter: the player's own letter to this NPC, carried by the courier (bgl-letters worker).
            const writeBody = make('textarea',{rows:'5',maxlength:String(BGL_WRITE_MAX),disabled:true,'aria-labelledby':'npc-bgl-write-label',
                'aria-describedby':'npc-bgl-write-note','data-bgl-write':'',placeholder:'Write a letter to this NPC as your character.'});
            const writeButton = make('button',{type:'button',class:'secondary npc-bgl-request','data-bgl-write-send':'',disabled:true,text:'Send by Courier'});
            const writeStatus = make('p',{class:'npc-bgl-letter-status','data-bgl-write-status':'',role:'status','aria-live':'polite'});
            const locationButton = make('button',{type:'button',class:'secondary npc-bgl-request','data-bgl-position-refresh':'',disabled:true,'aria-describedby':'npc-bgl-location-note',text:'Update Location'});
            const locationStatus = make('p',{class:'npc-bgl-location-status','data-bgl-location-status':'',role:'status','aria-live':'polite'});
            // Rules > Letters: the roster's read-only word until a settings read defines bgl.letters; then On/Off from
            // that read (a toggle in Edit NPC, added only then), with a reason when consent and daily-companion capability differ.
            const lettersText = make('span',{'data-bgl-letters-text':'',text:'Loading…'});
            const lettersItem = make('div',{class:'npc-bgl-item npc-bgl-letters-item'},make('dt',{text:'Send Letters'}),
                make('dd',{class:'npc-bgl-rule-sub',id:'npc-bgl-letters-sub',text:'Allow this NPC to write letters'}),make('dd',{'data-bgl':'letters'},lettersText));
            const lettersReason = make('p',{class:'npc-bgl-rule-reason',id:'npc-bgl-letters-reason','data-bgl-letters-reason':''});
            const lettersStatus = make('p',{class:'npc-bgl-rule-status',id:'npc-bgl-letters-status','data-bgl-letters-status':'',role:'status','aria-live':'polite'});
            // Rules > Hourly Tracking (after Send Letters, as in the donor): read-only until a settings read defines
            // bgl.track.hourly, then On/Off (a toggle in Edit NPC). The note says which age applies; it never claims a read.
            const hourlyText = make('span',{'data-bgl-hourly-text':'',text:'Loading…'});
            const hourlyItem = make('div',{class:'npc-bgl-item npc-bgl-hourly-item'},make('dt',{text:'Hourly Tracking'}),
                make('dd',{class:'npc-bgl-rule-sub',id:'npc-bgl-hourly-sub',text:'Make its position due every game hour'}),make('dd',{'data-bgl':'hourly'},hourlyText));
            const hourlyNote = make('p',{class:'npc-bgl-rule-note',id:'npc-bgl-hourly-note','data-bgl-hourly-note':''});
            const hourlyReason = make('p',{class:'npc-bgl-rule-reason',id:'npc-bgl-hourly-reason','data-bgl-hourly-reason':''});
            const hourlyStatus = make('p',{class:'npc-bgl-rule-status',id:'npc-bgl-hourly-status','data-bgl-hourly-status':'',role:'status','aria-live':'polite'});
            // Rules > Home Place: the effective bgl.home as text; in Edit NPC a search box over the location catalog
            // (location-picker.js) and its own Save button once a settings read defines the key.
            const homeText = make('span',{'data-bgl-home-text':'',text:'Loading…'});
            const homeInput = make('input',{type:'text',maxlength:String(BGL_HOME_MAX),'data-bgl-home-input':'',hidden:true,disabled:true,
                'aria-labelledby':'npc-bgl-home-label','aria-describedby':'npc-bgl-home-note npc-bgl-home-status',placeholder:'Search a location'});
            const homePicker = window.ChimLocationPicker.attach(homeInput,{apiBase:shell?.dataset.apiBase,label:'Locations for the Home Place'});
            const homeButton = make('button',{type:'button',class:'secondary npc-bgl-request','data-bgl-home-save':'',hidden:true,disabled:true,text:'Save Home'});
            const homeNote = make('p',{class:'npc-bgl-rule-note',id:'npc-bgl-home-note','data-bgl-home-note':''});
            const homeStatus = make('p',{class:'npc-bgl-rule-status',id:'npc-bgl-home-status','data-bgl-home-status':'',role:'status','aria-live':'polite'});
            const homeBlock = make('div',{class:'npc-bgl-home','data-bgl-home':''},
                make('p',{class:'npc-bgl-home-label',id:'npc-bgl-home-label'},make('strong',{text:'Home Place'}),' ',homeText),
                make('div',{class:'npc-bgl-inception npc-bgl-home-edit'},homePicker.element,homeButton),homeNote,homeStatus);
            // Rules > Job Item: the effective bgl.job_item as text; in Edit NPC a plain text field and its own Save button.
            const jobItemText = make('span',{'data-bgl-job-item-text':'',text:'Loading…'});
            const jobItemInput = make('input',{type:'text',maxlength:String(BGL_JOB_ITEM_MAX),'data-bgl-job-item-input':'',hidden:true,disabled:true,
                'aria-labelledby':'npc-bgl-job-item-label','aria-describedby':'npc-bgl-job-item-note npc-bgl-job-item-status',placeholder:'Item name, such as Iron Ore'});
            const jobItemButton = make('button',{type:'button',class:'secondary npc-bgl-request','data-bgl-job-item-save':'',hidden:true,disabled:true,text:'Save Job Item'});
            const jobItemNote = make('p',{class:'npc-bgl-rule-note',id:'npc-bgl-job-item-note','data-bgl-job-item-note':''});
            const jobItemStatus = make('p',{class:'npc-bgl-rule-status',id:'npc-bgl-job-item-status','data-bgl-job-item-status':'',role:'status','aria-live':'polite'});
            const jobItemBlock = make('div',{class:'npc-bgl-home','data-bgl-job-item':''},
                make('p',{class:'npc-bgl-home-label',id:'npc-bgl-job-item-label'},make('strong',{text:'Job Item'}),' ',jobItemText),
                make('div',{class:'npc-bgl-inception npc-bgl-home-edit'},jobItemInput,jobItemButton),jobItemNote,jobItemStatus);
            // Rules > Auto Actions (first, as in the donor; each of the three toggled rules has a subtitle): read-only until a settings read defines
            // bgl.auto_actions, then On/Off (a toggle in Edit NPC). The note gives the rule's scope; it never claims an action ran.
            const autoText = make('span',{'data-bgl-auto-text':'',text:'Loading…'});
            const autoItem = make('div',{class:'npc-bgl-item npc-bgl-auto-item'},make('dt',{text:'Auto Actions'}),
                make('dd',{class:'npc-bgl-rule-sub',id:'npc-bgl-auto-sub',text:'Allow scheduled autonomous actions'}),make('dd',{'data-bgl':'auto'},autoText));
            const autoNote = make('p',{class:'npc-bgl-rule-note',id:'npc-bgl-auto-note','data-bgl-auto-note':''});
            const autoReason = make('p',{class:'npc-bgl-rule-reason',id:'npc-bgl-auto-reason','data-bgl-auto-reason':''});
            const autoStatus = make('p',{class:'npc-bgl-rule-status',id:'npc-bgl-auto-status','data-bgl-auto-status':'',role:'status','aria-live':'polite'});
            // Rules > the four encounter consents (after Hourly Tracking, as in the donor): each read-only until a settings
            // read defines its key, then On/Off (a toggle in Edit NPC). read: undefined unread, null unusable, else
            // {override, effective}; supported once any read defined it; saving while its PATCH is out.
            const encounterRules = BGL_ENCOUNTER_RULES.map(def => {
                const id = 'npc-bgl-encounter-'+def.slug;
                const text = make('span',{'data-bgl-encounter-text':def.key,text:'Loading…'});
                return {...def,id,text,read:undefined,supported:false,saving:false,toggle:null,word:null,
                    item:make('div',{class:'npc-bgl-item npc-bgl-encounter-item','data-bgl-encounter':def.key},make('dt',{text:def.title}),
                        make('dd',{class:'npc-bgl-rule-sub',id:id+'-sub',text:def.sub}),make('dd',{'data-bgl':'encounter-'+def.slug},text)),
                    reason:make('p',{class:'npc-bgl-rule-reason',id:id+'-reason','data-bgl-encounter-reason':def.key}),
                    status:make('p',{class:'npc-bgl-rule-status',id:id+'-status','data-bgl-encounter-status':def.key,role:'status','aria-live':'polite'})};
            });
            const encounterNote = make('p',{class:'npc-bgl-rule-note',id:'npc-bgl-encounter-note','data-bgl-encounter-note':''});
            const modeRules = [
                {name:'schedule',title:'Schedule'},
                {name:'control',title:'Control'},
                {name:'economy',title:'Economy'},
                {name:'relation',title:'Relation'},
                {name:'job',title:'Job'},
            ].map(def => {
                const key = 'bgl.'+def.name, id = 'npc-bgl-mode-'+def.name;
                const text = make('span',{class:'npc-bgl-mode-value',text:'Loading…'});
                const description = make('p',{class:'npc-bgl-rule-note',id:id+'-description'});
                const select = make('select',{'data-bgl-mode':key,'aria-label':def.title,'aria-describedby':id+'-description '+id+'-status',hidden:true,disabled:true});
                const status = make('p',{class:'npc-bgl-rule-status',id:id+'-status',role:'status','aria-live':'polite'});
                return {...def,key,text,select,description,status,read:undefined,saving:false,
                    item:make('div',{class:'npc-bgl-item'},make('dt',{text:def.title}),make('dd',{'data-bgl':def.name},text,select,description,status))};
            });
            const pending = make('p',{class:'npc-bgl-pending',hidden:true});
            const events = make('ul',{class:'npc-bgl-events','aria-labelledby':'npc-bgl-activity-title'},make('li',{class:'npc-bgl-empty',text:'Loading activity…'}));
            const refresh = make('button',{type:'button',class:'secondary npc-bgl-refresh',text:'Refresh','aria-label':'Refresh Background Life'});
            const message = make('p',{class:'npc-bgl-message',role:'status','aria-live':'polite'});
            const historyLink = uiLink({section:'roleplay',tab:'backgroundlife',bgl_tab:'history',character:String(characterId)},'Background Life History');
            panel.append(make('div',{class:'npc-bgl','data-npc-bgl':''},
                make('section',{class:'npc-tab-section','aria-labelledby':'npc-bgl-current-title'},
                    sectionHead('npc-bgl-current-title','Current Background Life','Live status and most recently recorded activity for this NPC in the active save.',state),
                    make('dl',{class:'npc-bgl-summary'},summaryItem('status','Status'),summaryItem('location','Current Location'),summaryItem('activity','Latest Activity')),
                    enrollStatus,
                    make('p',{class:'npc-bgl-note',id:'npc-bgl-enrollment-note',text:editable
                        ? 'On/Off is this NPC\'s own bgl.enabled setting, for every save. It is saved at once, apart from Save. Status shows the roster of the active save only.'
                        : 'On/Off is this NPC\'s own bgl.enabled setting, for every save. Read-only here. Status shows the roster of the active save only.'})),
                make('section',{class:'npc-tab-section','aria-labelledby':'npc-bgl-rules-title'},
                    sectionHead('npc-bgl-rules-title','Rules','This NPC\'s effective Background Life settings.'),
                    make('dl',{class:'npc-bgl-summary npc-bgl-rules'},autoItem,lettersItem,hourlyItem,...encounterRules.map(rule => rule.item),
                        ...modeRules.map(rule => rule.item)),
                    homeBlock,jobItemBlock,
                    autoNote,autoReason,autoStatus,lettersReason,lettersStatus,hourlyNote,hourlyReason,hourlyStatus,
                    encounterNote,...encounterRules.flatMap(rule => [rule.reason,rule.status])),
                make('section',{class:'npc-tab-section','aria-labelledby':'npc-bgl-actions-title'},
                    sectionHead('npc-bgl-actions-title','Immediate Actions','Run Now, Send Letter and Set Thought are carried out by the next Background Life pass.'),
                    make('div',{class:'npc-bgl-request-grid'},runButton,letterButton,locationButton),
                    make('p',{class:'npc-bgl-note',id:'npc-bgl-run-note',text:'Run Now queues one run, even when the NPC is near the player.'}),
                    letterStatus,
                    make('p',{class:'npc-bgl-note',id:'npc-bgl-letter-note',text:'Send Letter queues one letter to the player. The next pass writes it and stores it in Background Life; it is not delivered in game.'}),
                    locationStatus,
                    make('p',{class:'npc-bgl-note',id:'npc-bgl-location-note',text:'Update Location asks the running game for this NPC\'s position once and shows the place it is stored as. The game must be running with this save loaded.'}),
                    make('span',{class:'visually-hidden',id:'npc-bgl-thought-label',text:'One-time thought'}),
                    make('div',{class:'npc-bgl-inception'},thought,thoughtButton),
                    make('p',{class:'npc-bgl-note',id:'npc-bgl-thought-note',text:'The NPC takes the thought as its own idea; it replaces a thought still waiting and queues a run. At most '+BGL_INCEPTION_MAX+' characters.'}),
                    pending),
                make('section',{class:'npc-tab-section','aria-labelledby':'npc-bgl-write-title'},
                    sectionHead('npc-bgl-write-title','Write a Letter','A letter from your character to this NPC, carried by a courier.'),
                    make('span',{class:'visually-hidden',id:'npc-bgl-write-label',text:'Letter to this NPC'}),
                    make('div',{class:'npc-bgl-inception'},writeBody,writeButton),
                    writeStatus,
                    make('p',{class:'npc-bgl-note',id:'npc-bgl-write-note',text:'A courier comes to your character in game to collect it and the fee (Settings: bgl.courier.*). '
                        +'The NPC receives it some game hours later and writes back on a later Background Life run. One letter per NPC may wait for the courier. At most '+BGL_WRITE_MAX+' characters.'})),
                make('section',{class:'npc-tab-section','aria-labelledby':'npc-bgl-activity-title'},
                    sectionHead('npc-bgl-activity-title','Recent Activity','The five most recent Background Life entries of this NPC.',refresh),
                    events,historyLink ? make('p',{class:'npc-bgl-note'},historyLink) : null),
                message));
            const value = key => panel.querySelector('[data-bgl="'+key+'"]');
            // activePlaythrough: the playthrough_id the last journal read was scoped to (its roster is that playthrough's), null when
            // that read found no active playthrough, undefined when unread, failed, malformed or not named (an older journal).
            let loaded = false, reading = false, busy = false, locating = false, lettering = false, roster = null, activePlaythrough, generation = 0;
            // enrollment: this NPC's bgl.enabled as the last settings read or write answer gave it: undefined unread, null
            // unusable, else {override:{present,value,valid,revision}, effective:{value,source}}. autoEnroll: the Global
            // bgl.auto_enroll.enabled from the same answer (true, false, or null when not reported).
            // enrollReads numbers settings reads (own and host); only the newest one is shown, and none taken while a write is out.
            const offRoster = 'This NPC is not on the Background Life roster of the active save, so Run Now, Send Letter, Set Thought and Update Location are off.';
            let enrollment, autoEnroll = null, enrolling = false, enrollReading = false, enrollReads = 0, enrollWrites = 0;
            const editBase = shell?.dataset.apiBase;
            // The Save base a write moved away from that could not be followed yet (Refresh tries again), with what to expect.
            let staleBase = null;
            const renderEnrollment = () => {
                const known = Boolean(enrollment), on = known && enrollment.effective.value === true;
                enrollState.textContent = enrolling ? 'Saving…' : enrollment === undefined || enrollReading ? '…' : known ? (on ? 'On' : 'Off') : 'Unknown';
                state.classList.toggle('is-on',on && !enrolling);
                state.dataset.enabled = known ? (on ? '1' : '0') : '';
                if (!editable) return;
                state.setAttribute('aria-pressed',on ? 'true' : 'false');
                state.setAttribute('aria-busy',enrolling || enrollReading ? 'true' : 'false');
                // Held (still focusable) while a write or read is out, before a usable read, or while another request runs.
                if (!known || enrolling || enrollReading || reading || busy) state.setAttribute('aria-disabled','true'); else state.removeAttribute('aria-disabled');
            };
            const sayEnroll = (text,kind = '') => { enrollStatus.textContent = text; enrollStatus.dataset.kind = kind; };
            // The Letters toggle (Edit NPC): built when a read first defines the setting; its pressed state carries On/Off.
            let lettersToggle = null, lettersWord = null;
            const rulesNote = panel.querySelector('#npc-bgl-rules-title + p');
            const sayRule = (text,kind = '') => { lettersStatus.textContent = text; lettersStatus.dataset.kind = kind; };
            // The Rules note names the rules this editor writes (each saves at once); read-only rules keep the default note.
            let hourlyToggle = null, hourlyWord = null, autoToggle = null, autoWord = null;
            const sayRulesNote = () => {
                const live = [autoToggle ? 'Auto Actions' : '',lettersToggle ? 'Send Letters' : '',hourlyToggle ? 'Hourly Tracking' : '',
                    ...encounterRules.map(rule => rule.toggle ? rule.title : ''),...modeRules.map(rule => editable && rule.read ? rule.title : ''),
                    homeSupported && editable ? 'Home Place (Save Home)' : '',jobItemSupported && editable ? 'Job Item (Save Job Item)' : ''].filter(Boolean);
                const names = live.length > 1 ? live.slice(0,-1).join(', ')+' and '+live[live.length - 1] : live.join('');
                if (rulesNote && live.length) rulesNote.textContent = names+(live.length > 1 ? ' save' : ' saves')+' immediately. Other rules show this NPC\'s current settings.';
            };
            const sayAuto = (text,kind = '') => { autoStatus.textContent = text; autoStatus.dataset.kind = kind; };
            // The rule's scope, said plainly: Off stops new scheduled proposals only; On changes no other rule and is no promise
            // that anything runs in game.
            const autoNoteText = () => {
                if (!autoSupported) return !enrollment ? '' : 'Auto Actions is not offered by this server. Autonomous actions follow this NPC\'s other rules as before.';
                if (!autoActs || autoSaving || enrollReading) return '';
                return autoActs.effective.value === true
                    ? 'Auto Actions On: Background Life may propose new autonomous actions for this NPC, such as travel or trade, only as its other rules already allow. This does not change Control, Economy or Schedule, and a proposal does not mean the action is carried out in game.'
                    : 'Auto Actions Off: Background Life proposes no new autonomous actions (travel or trade) for this NPC. Thoughts and letters are still possible, including on Run Now. Activity already under way can finish.';
            };
            const renderAuto = () => {
                autoNote.textContent = autoNoteText();
                if (!autoSupported) {
                    // Older servers: read-only, no button.
                    autoText.textContent = enrollment === undefined ? 'Loading…' : enrollment === null ? 'Unknown' : 'Not offered';
                    return;
                }
                const known = Boolean(autoActs), on = known && autoActs.effective.value === true;
                const word = autoSaving ? 'Saving…' : autoActs === undefined || enrollReading ? '…' : known ? (on ? 'On' : 'Off') : 'Unknown';
                autoItem.dataset.enabled = known ? (on ? '1' : '0') : '';
                autoItem.classList.toggle('is-on',on && !autoSaving);
                if (editable && !autoToggle) {
                    autoWord = make('span',{class:'npc-bgl-rule-word','aria-hidden':'true'});
                    autoToggle = make('button',{type:'button',class:'npc-bgl-rule-toggle','data-bgl-auto-rule':'','aria-pressed':'false','aria-disabled':'true',
                        'aria-describedby':'npc-bgl-auto-sub npc-bgl-auto-note npc-bgl-auto-reason npc-bgl-auto-status'},
                        make('span',{class:'npc-bgl-rule-dot','aria-hidden':'true'}),make('span',{class:'visually-hidden',text:'Auto Actions'}),autoWord);
                    autoToggle.addEventListener('click',toggleAuto);
                    autoText.hidden = true;
                    autoText.after(autoToggle);
                    sayRulesNote();
                }
                if (autoToggle) {
                    autoWord.textContent = word;
                    autoToggle.setAttribute('aria-pressed',on ? 'true' : 'false');
                    autoToggle.setAttribute('aria-busy',autoSaving || enrollReading ? 'true' : 'false');
                    if (!known || autoSaving || enrolling || enrollReading || reading || busy) autoToggle.setAttribute('aria-disabled','true'); else autoToggle.removeAttribute('aria-disabled');
                } else autoText.textContent = word;
                autoReason.textContent = known && !autoSaving && !enrollReading && autoActs.override.present && !autoActs.override.valid
                    ? 'The stored '+BGL_AUTO_ACTIONS_KEY+' value is not On or Off, so it is ignored.' : '';
            };
            const renderLetters = () => {
                if (!lettersSupported) return;
                const known = Boolean(letters), on = known && letters.effective.value === true;
                const word = ruling ? 'Saving…' : letters === undefined || enrollReading ? '…' : known ? (on ? 'On' : 'Off') : 'Unknown';
                lettersItem.dataset.enabled = known ? (on ? '1' : '0') : '';
                lettersItem.classList.toggle('is-on',on && !ruling);
                if (editable && !lettersToggle) {
                    lettersWord = make('span',{class:'npc-bgl-rule-word','aria-hidden':'true'});
                    lettersToggle = make('button',{type:'button',class:'npc-bgl-rule-toggle','data-bgl-letters-rule':'','aria-pressed':'false','aria-disabled':'true',
                        'aria-describedby':'npc-bgl-letters-sub npc-bgl-letters-reason npc-bgl-letters-status'},
                        make('span',{class:'npc-bgl-rule-dot','aria-hidden':'true'}),make('span',{class:'visually-hidden',text:'Send Letters'}),lettersWord);
                    lettersToggle.addEventListener('click',toggleLetters);
                    lettersText.hidden = true;
                    lettersText.after(lettersToggle);
                    sayRulesNote();
                }
                if (lettersToggle) {
                    lettersWord.textContent = word;
                    lettersToggle.setAttribute('aria-pressed',on ? 'true' : 'false');
                    lettersToggle.setAttribute('aria-busy',ruling || enrollReading ? 'true' : 'false');
                    if (!known || ruling || enrolling || enrollReading || reading || busy) lettersToggle.setAttribute('aria-disabled','true'); else lettersToggle.removeAttribute('aria-disabled');
                } else lettersText.textContent = word;
                // A reason only when consent and capability differ (or the stored value is ignored).
                let reason = '';
                if (known && !ruling && !enrollReading) {
                    if (letters.override.present && !letters.override.valid) reason = 'The stored bgl.letters value is not On or Off, so it is ignored.';
                    else if (!on && capable === true) reason = 'Letters Off: this NPC writes no letters.';
                }
                lettersReason.textContent = reason;
            };
            const sayHourly = (text,kind = '') => { hourlyStatus.textContent = text; hourlyStatus.dataset.kind = kind; };
            const hours = count => count+' game hour'+(count === 1 ? '' : 's');
            // The age that applies while Hourly Tracking is Off: this NPC's effective Control picks the Observe or Drive age
            // of the same settings read; null when either is not known.
            const offAge = () => !trackAges ? null : trackAges.control === 'drive' ? trackAges.drive : trackAges.control === 'observe' ? trackAges.observe : null;
            const offAgeText = () => {
                const age = offAge();
                if (age !== null) return 'its '+(trackAges.control === 'drive' ? 'Drive' : 'Observe')+' age ('+hours(age)+')';
                const both = trackAges && trackAges.observe !== null && trackAges.drive !== null ? ' (Observe '+hours(trackAges.observe)+', Drive '+hours(trackAges.drive)+')' : '';
                return 'the Observe or Drive age from Background Life settings'+both;
            };
            // The scheduler's effective age for this NPC in the named journal playthrough.
            const rosterAge = () => roster && uuid(activePlaythrough) && Number.isSafeInteger(roster.track_hours_effective) && roster.track_hours_effective > 0
                ? roster.track_hours_effective : null;
            // What the rule means for when this NPC's position is next due. It says what the worker will do, never that a
            // position was read: that only happens on the worker's own pass (or Update Location).
            const hourlyNoteText = () => {
                const age = rosterAge();
                const reported = age !== null ? ' The active save\'s roster gives a tracking age of '+hours(age)+'.' : '';
                if (!hourlySupported) return !enrollment ? '' : 'Hourly Tracking is not offered by this server. For roster NPCs with a linked actor, positions become due after '+offAgeText()+'.'+reported;
                if (!hourly || tracking || enrollReading) return '';
                const lead = hourly.effective.value === true
                    ? 'On: this NPC becomes due after one game hour while on the roster with a linked actor. Tracking also needs a game connection and an available worker pass.'
                    : 'Off: for roster NPCs with a linked actor, this NPC uses '+offAgeText()+'.'+(offAge() === 1 ? ' That is already one game hour.' : '');
                return lead+reported+(editable ? ' Changing this rule reads no position.' : '');
            };
            const renderHourly = () => {
                hourlyNote.textContent = hourlyNoteText();
                if (!hourlySupported) {
                    // Older servers: read-only, no button. The note above says which age applies instead.
                    hourlyText.textContent = enrollment === undefined ? 'Loading…' : enrollment === null ? 'Unknown' : 'Not offered';
                    return;
                }
                const known = Boolean(hourly), on = known && hourly.effective.value === true;
                const word = tracking ? 'Saving…' : hourly === undefined || enrollReading ? '…' : known ? (on ? 'On' : 'Off') : 'Unknown';
                hourlyItem.dataset.enabled = known ? (on ? '1' : '0') : '';
                hourlyItem.classList.toggle('is-on',on && !tracking);
                if (editable && !hourlyToggle) {
                    hourlyWord = make('span',{class:'npc-bgl-rule-word','aria-hidden':'true'});
                    hourlyToggle = make('button',{type:'button',class:'npc-bgl-rule-toggle','data-bgl-hourly-rule':'','aria-pressed':'false','aria-disabled':'true',
                        'aria-describedby':'npc-bgl-hourly-sub npc-bgl-hourly-note npc-bgl-hourly-reason npc-bgl-hourly-status'},
                        make('span',{class:'npc-bgl-rule-dot','aria-hidden':'true'}),make('span',{class:'visually-hidden',text:'Hourly Tracking'}),hourlyWord);
                    hourlyToggle.addEventListener('click',toggleHourly);
                    hourlyText.hidden = true;
                    hourlyText.after(hourlyToggle);
                    sayRulesNote();
                }
                if (hourlyToggle) {
                    hourlyWord.textContent = word;
                    hourlyToggle.setAttribute('aria-pressed',on ? 'true' : 'false');
                    hourlyToggle.setAttribute('aria-busy',tracking || enrollReading ? 'true' : 'false');
                    if (!known || tracking || enrolling || enrollReading || reading || busy) hourlyToggle.setAttribute('aria-disabled','true'); else hourlyToggle.removeAttribute('aria-disabled');
                } else hourlyText.textContent = word;
                hourlyReason.textContent = known && !tracking && !enrollReading && hourly.override.present && !hourly.override.valid
                    ? 'The stored '+BGL_HOURLY_KEY+' value is not On or Off, so it is ignored.' : '';
            };
            const sayHome = (text,kind = '') => { homeStatus.textContent = text; homeStatus.dataset.kind = kind; };
            // Where the scope came from, said plainly: this NPC, its profile, Global, or nothing (the trip's start).
            const homeSourceText = () => !home ? '' : home.override.present
                ? (home.override.valid ? ' · set for this NPC.' : ' · stored value ignored.')
                : home.effective.value.trim() !== '' ? ' · from '+(home.effective.source === 'global' ? 'Global' : 'its profile')+'.' : '';
            const homeWord = () => !home ? '' : (home.effective.value.trim() !== '' ? home.effective.value.trim() : 'Where the trip started')+homeSourceText();
            const renderHome = () => {
                if (!homeSupported) {
                    homeText.textContent = enrollment === undefined ? 'Loading…' : enrollment === null ? 'Unknown' : 'Not offered';
                    homeNote.textContent = '';
                    return;
                }
                homeText.textContent = homing ? 'Saving…' : home === undefined || enrollReading ? '…' : home ? homeWord() : 'Unknown';
                homeNote.textContent = 'Where return home takes this NPC when it is driven, and a place it may always travel to. Search the places of the Locations page and choose one. '
                    +(editable ? 'Save Home stores it for this NPC at once, apart from Save; an empty field removes this NPC\'s own value.' : 'Read-only here.');
                if (!editable) return;
                if (homeInput.hidden) {
                    homeInput.hidden = homeButton.hidden = false;
                    homeInput.value = home?.override.present && home.override.valid && typeof home.override.value === 'string' ? home.override.value : '';
                    sayRulesNote();
                }
                const held = !home || homing || enrolling || enrollReading || reading || busy;
                homeInput.disabled = held;
                homeButton.disabled = held;
                homeButton.textContent = homing ? 'Saving…' : 'Save Home';
                homeButton.setAttribute('aria-busy',homing ? 'true' : 'false');
            };
            const sayJobItem = (text,kind = '') => { jobItemStatus.textContent = text; jobItemStatus.dataset.kind = kind; };
            // The item and where it came from: this NPC, its profile or Global; an empty value earns gold.
            const jobItemWord = () => !jobItem ? '' : (jobItem.effective.value.trim() !== '' ? jobItem.effective.value.trim() : 'None, a shift earns gold')
                + (jobItem.override.present ? (jobItem.override.valid ? ' · set for this NPC.' : ' · stored value ignored.')
                    : jobItem.effective.value.trim() !== '' ? ' · from '+(jobItem.effective.source === 'global' ? 'Global' : 'its profile')+'.' : '');
            const renderJobItem = () => {
                if (!jobItemSupported) {
                    jobItemText.textContent = enrollment === undefined ? 'Loading…' : enrollment === null ? 'Unknown' : 'Not offered';
                    jobItemNote.textContent = '';
                    return;
                }
                jobItemText.textContent = jobItemSaving ? 'Saving…' : jobItem === undefined || enrollReading ? '…' : jobItem ? jobItemWord() : 'Unknown';
                jobItemNote.textContent = 'What a miner or farmer brings back from a shift, by its in-game name, such as Iron Ore or Wheat. Other jobs, '
                    +'and a name the game does not know, earn gold. '
                    +(editable ? 'Save Job Item stores it for this NPC at once, apart from Save; an empty field removes this NPC\'s own value.' : 'Read-only here.');
                if (!editable) return;
                if (jobItemInput.hidden) {
                    jobItemInput.hidden = jobItemButton.hidden = false;
                    jobItemInput.value = jobItem?.override.present && jobItem.override.valid && typeof jobItem.override.value === 'string' ? jobItem.override.value : '';
                    sayRulesNote();
                }
                const held = !jobItem || jobItemSaving || enrolling || enrollReading || reading || busy;
                jobItemInput.disabled = held;
                jobItemButton.disabled = held;
                jobItemButton.textContent = jobItemSaving ? 'Saving…' : 'Save Job Item';
                jobItemButton.setAttribute('aria-busy',jobItemSaving ? 'true' : 'false');
            };
            // The encounter consents: one shared note (what the rules are, or that this server offers none of them), then
            // each rule as Auto Actions is shown. A rule whose key no read defined stays "Not offered", with no toggle.
            const encounterSaving = () => encounterRules.find(rule => rule.saving) || null;
            const encounterNoteText = () => {
                if (!enrollment || enrollReading || encounterSaving()) return '';
                const offered = encounterRules.filter(rule => rule.supported);
                if (!offered.length) return 'Combat Participation, Initiate Combat, Lethal Outcomes and Loot Encounters are not offered by this server, so they cannot be changed here.';
                const missing = encounterRules.filter(rule => !rule.supported).map(rule => rule.title);
                return 'Both NPCs must allow combat. Starting a fight also requires Auto Actions. Death applies only to this NPC, and loot lets this NPC take items after winning. All four rules start off.'
                    +(missing.length ? ' Not offered by this server: '+missing.join(', ')+'.' : '');
            };
            const renderEncounter = rule => {
                if (!rule.supported) {
                    rule.text.textContent = enrollment === undefined ? 'Loading…' : enrollment === null ? 'Unknown' : 'Not offered';
                    rule.item.dataset.enabled = '';
                    rule.item.classList.remove('is-on');
                    return;
                }
                const known = Boolean(rule.read), on = known && rule.read.effective.value === true;
                const word = rule.saving ? 'Saving…' : rule.read === undefined || enrollReading ? '…' : known ? (on ? 'On' : 'Off') : 'Unknown';
                rule.item.dataset.enabled = known ? (on ? '1' : '0') : '';
                rule.item.classList.toggle('is-on',on && !rule.saving);
                if (editable && !rule.toggle) {
                    rule.word = make('span',{class:'npc-bgl-rule-word','aria-hidden':'true'});
                    rule.toggle = make('button',{type:'button',class:'npc-bgl-rule-toggle','data-bgl-encounter-rule':rule.key,'aria-pressed':'false','aria-disabled':'true',
                        'aria-describedby':rule.id+'-sub npc-bgl-encounter-note '+rule.id+'-reason '+rule.id+'-status'},
                        make('span',{class:'npc-bgl-rule-dot','aria-hidden':'true'}),make('span',{class:'visually-hidden',text:rule.title}),rule.word);
                    rule.toggle.addEventListener('click',() => toggleEncounter(rule));
                    rule.text.hidden = true;
                    rule.text.after(rule.toggle);
                    sayRulesNote();
                }
                if (rule.toggle) {
                    rule.word.textContent = word;
                    rule.toggle.setAttribute('aria-pressed',on ? 'true' : 'false');
                    rule.toggle.setAttribute('aria-busy',rule.saving || enrollReading ? 'true' : 'false');
                    if (!known || rule.saving || enrolling || enrollReading || reading || busy) rule.toggle.setAttribute('aria-disabled','true'); else rule.toggle.removeAttribute('aria-disabled');
                } else rule.text.textContent = word;
                rule.reason.textContent = known && !rule.saving && !enrollReading && rule.read.override.present && !rule.read.override.valid
                    ? 'The stored '+rule.key+' value is not On or Off, so it is ignored.' : '';
            };
            const renderEncounters = () => {
                encounterNote.textContent = encounterNoteText();
                for (const rule of encounterRules) renderEncounter(rule);
            };
            const sayEncounter = (rule,text,kind = '') => { rule.status.textContent = text; rule.status.dataset.kind = kind; };
            // The saved setting in words: its value and where it comes from, with what automatic enrollment does with it.
            const enrollmentText = () => {
                if (!enrollment) return '';
                const {override,effective} = enrollment;
                if (override.present && !override.valid) return 'The stored bgl.enabled value is not On or Off, so it is ignored and Background Life is Off for this NPC.'+(editable ? ' Turning it On or Off replaces it.' : '');
                if (override.present) return effective.value
                    ? 'On · set for this NPC, in every save where it is active.'
                    : 'Off · set for this NPC. Automatic enrollment never turns it back on.';
                return 'Off by default.'+(autoEnroll === true ? ' Background Life may add this NPC automatically.' : '');
            };
            // One NPC-scope boolean setting of a settings answer: {override, effective}, or null when missing or not usable.
            const settingOf = (response,key) => {
                const entry = Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === key) : null;
                const override = entry?.override, effective = entry?.effective;
                if (!override || typeof override !== 'object' || typeof override.present !== 'boolean' || typeof override.valid !== 'boolean'
                    || typeof override.revision !== 'string' || !override.revision) return null;
                if (!effective || typeof effective !== 'object' || typeof effective.value !== 'boolean' || typeof effective.source !== 'string') return null;
                return {override,effective};
            };
            const enrollmentOf = response => settingOf(response,BGL_ENROLL_KEY);
            const autoEnrollOf = response => {
                const value = Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === BGL_AUTO_KEY)?.effective?.value : undefined;
                return typeof value === 'boolean' ? value : null;
            };
            // Letters rule: letters is this NPC's bgl.letters as the last settings read or write gave it (undefined
            // unread, null unusable); lettersSupported once any read defined it (only then is the toggle offered). capable: a
            // any NPC once its schedule and relation are read (BglLifeWorker::mayWrite: every roster NPC may write), null unknown.
            let letters, lettersSupported = false, capable = null, ruling = false;
            const capableOf = response => {
                const of = key => Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === key)?.effective?.value : undefined;
                const schedule = of('bgl.schedule'), relation = of('bgl.relation');
                return typeof schedule === 'string' && typeof relation === 'string' ? true : null;
            };
            // Hourly Tracking rule: hourly is this NPC's bgl.track.hourly as the last settings read or write gave it (undefined
            // unread, null unusable); hourlySupported once any read defined it; tracking while its PATCH is out. trackAges: the
            // same read's effective Observe and Drive ages (Global) and this NPC's effective Control, each null when not usable.
            let hourly, hourlySupported = false, tracking = false, trackAges = null;
            // Home Place rule: home is this NPC's bgl.home as the last settings read or write gave it (undefined unread, null
            // unusable), as {override, effective} with a string effective value; homeSupported once any read defined it;
            // homing while its PATCH is out.
            let home, homeSupported = false, homing = false, homeChecking = false;
            // Job Item rule, the same way: jobItem as the last read or write gave it, jobItemSaving while its PATCH is out.
            let jobItem, jobItemSupported = false, jobItemSaving = false;
            // A text setting of this NPC as {override, effective} with a string effective value, or null when unusable.
            const textSettingOf = (response,key) => {
                const entry = Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === key) : null;
                const override = entry?.override, effective = entry?.effective;
                if (!override || typeof override !== 'object' || typeof override.present !== 'boolean' || typeof override.valid !== 'boolean'
                    || typeof override.revision !== 'string' || !override.revision) return null;
                if (!effective || typeof effective !== 'object' || typeof effective.value !== 'string' || typeof effective.source !== 'string') return null;
                return {override,effective};
            };
            const homeOf = response => textSettingOf(response,BGL_HOME_KEY);
            const jobItemOf = response => textSettingOf(response,BGL_JOB_ITEM_KEY);
            const modeOf = (response,rule) => {
                const entry = Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === rule.key) : null;
                const override = entry?.override, effective = entry?.effective, choices = entry?.json_schema?.enum;
                if (!override || typeof override.present !== 'boolean' || typeof override.valid !== 'boolean'
                    || typeof override.revision !== 'string' || !override.revision
                    || !effective || typeof effective.value !== 'string' || typeof effective.source !== 'string'
                    || !Array.isArray(choices) || !choices.length || choices.some(choice => typeof choice !== 'string' || !choice)
                    || !choices.includes(effective.value)
                    || (override.present && override.valid && !choices.includes(override.value))) return null;
                const names = entry?.json_schema?.enumNames;
                const labels = Array.isArray(names) && names.length === choices.length && names.every(name => typeof name === 'string' && name) ? names : null;
                return {override,effective,choices,labels,description:typeof entry.description === 'string' ? entry.description : ''};
            };
            const takeModes = response => {
                for (const rule of modeRules) rule.read = modeOf(response,rule);
            };
            const renderModes = () => {
                for (const rule of modeRules) {
                    const read = rule.read;
                    if (!read) {
                        rule.select.hidden = true;
                        rule.text.hidden = false;
                        const observed = roster?.[rule.name];
                        rule.text.textContent = enrollReading || read === undefined ? 'Loading…'
                            : typeof observed === 'string' && observed ? observed+' · roster (setting unavailable)' : 'Unavailable';
                        rule.description.textContent = '';
                        continue;
                    }
                    const source = read.override.present && !read.override.valid ? 'stored value ignored'
                        : read.effective.source === 'npc' ? 'set for this NPC' : 'from '+read.effective.source.replace(/_/g,' ');
                    const label = choice => read.labels?.[read.choices.indexOf(choice)] ?? choice.charAt(0).toUpperCase()+choice.slice(1);
                    const shownValue = label(String(read.effective.value));
                    rule.text.textContent = shownValue+' · '+source;
                    rule.text.hidden = false;
                    rule.description.textContent = read.description;
                    rule.select.hidden = !editable;
                    if (editable) {
                        rule.select.replaceChildren(
                            make('option',{value:'',text:'Inherit'+(!read.override.present || !read.override.valid ? ' ('+shownValue+')' : '')}),
                            ...read.choices.map(choice => make('option',{value:choice,text:label(choice)})));
                        rule.select.value = read.override.present && read.override.valid && read.choices.includes(read.override.value) ? read.override.value : '';
                        rule.select.disabled = rule.saving || enrolling || enrollReading || reading || busy;
                    }
                }
                sayRulesNote();
            };
            // A write answer refreshes the Home Place and the Job Item; an answer that does not define one keeps what it had.
            const takeHome = response => {
                const item = jobItemOf(response);
                if (item) { jobItem = item; jobItemSupported = true; }
                const read = homeOf(response);
                if (!read) return;
                home = read; homeSupported = true;
            };
            const trackAgesOf = response => {
                const of = key => Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === key)?.effective?.value : undefined;
                const age = value => Number.isSafeInteger(value) && value > 0 ? value : null, control = of('bgl.control');
                const ages = {observe:age(of('bgl.track.max_age_hours')),drive:age(of('bgl.track.drive_max_age_hours')),control:control === 'observe' || control === 'drive' ? control : null};
                return ages.observe === null && ages.drive === null && ages.control === null ? null : ages;
            };
            // A write answer (the same readSettings body) also refreshes the Letters rule, but never takes it away.
            const takeLetters = response => {
                takeModes(response);
                const read = settingOf(response,BGL_LETTERS_KEY);
                if (!read) return;
                letters = read; lettersSupported = true;
                const can = capableOf(response); if (can !== null) capable = can;
            };
            // ...and the Hourly Tracking rule, the same way.
            const takeHourly = response => {
                takeModes(response);
                const read = settingOf(response,BGL_HOURLY_KEY);
                if (!read) return;
                hourly = read; hourlySupported = true;
                const ages = trackAgesOf(response); if (ages) trackAges = ages;
            };
            // Auto Actions rule: autoActs is this NPC's bgl.auto_actions as the last settings read or write gave it (undefined
            // unread, null unusable); autoSupported once any read defined it; autoSaving while its PATCH is out.
            let autoActs, autoSupported = false, autoSaving = false;
            // ...and the Auto Actions rule, the same way.
            const takeAuto = response => {
                const read = settingOf(response,BGL_AUTO_ACTIONS_KEY);
                if (!read) return;
                autoActs = read; autoSupported = true;
            };
            // ...and the encounter rules, the same way: a rule the answer does not define keeps what it had.
            const takeEncounters = response => {
                for (const rule of encounterRules) {
                    const read = settingOf(response,rule.key);
                    if (read) { rule.read = read; rule.supported = true; }
                }
            };
            const takeSettings = response => {
                takeModes(response);
                for (const rule of encounterRules) {
                    rule.read = settingOf(response,rule.key);
                    if (rule.read) rule.supported = true;
                }
                autoActs = settingOf(response,BGL_AUTO_ACTIONS_KEY);
                if (autoActs) autoSupported = true;
                enrollment = enrollmentOf(response); autoEnroll = enrollment ? autoEnrollOf(response) : null;
                letters = settingOf(response,BGL_LETTERS_KEY); capable = letters ? capableOf(response) : null;
                if (letters) lettersSupported = true;
                hourly = settingOf(response,BGL_HOURLY_KEY); trackAges = trackAgesOf(response);
                if (hourly) hourlySupported = true;
                home = homeOf(response);
                if (home) homeSupported = true;
                jobItem = jobItemOf(response);
                if (jobItem) jobItemSupported = true;
            };
            // GET /npc/{id}/settings, the existing settings read. Answers true when a usable bgl.enabled came back.
            const readEnrollment = async () => {
                const mine = ++enrollReads; enrollReading = true; controlsFor();
                let data = null, ok = false;
                try {
                    const response = await fetch(editBase+'/npc/'+encodeURIComponent(characterId)+'/settings',{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(BGL_ENROLL_WAIT_MS)});
                    data = await response.json().catch(() => null); ok = response.ok;
                } catch { data = null; }
                if (!form.isConnected || mine !== enrollReads) return false;
                enrollReading = false;
                takeSettings(ok ? data : null);
                controlsFor();
                return Boolean(enrollment);
            };
            // The host's own settings reads (opening, after a save): taken only when no read or write of this panel came after
            // the host read started, so an older answer never replaces a newer one.
            bglHostRead = {
                start: () => ({reads:enrollReads,writes:enrollWrites}),
                done: (started,response) => {
                    if (!form.isConnected || !started || enrolling || enrollReading || started.reads !== enrollReads || started.writes !== enrollWrites || !enrollmentOf(response)) return;
                    ++enrollReads; takeSettings(response); controlsFor();
                    if (!['busy','error','warn','done'].includes(enrollStatus.dataset.kind)) sayEnroll(enrollmentText());
                },
            };
            const uuid = text => typeof text === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(text);
            const live = token => form.isConnected && token === generation;
            const controlsFor = () => {
                const onRoster = Boolean(roster);
                runButton.disabled = !editable || reading || busy || !onRoster || roster.run_pending === true;
                runButton.textContent = onRoster && roster.run_pending === true ? 'Run Queued' : 'Run Now';
                thought.disabled = thoughtButton.disabled = !editable || reading || busy || !onRoster;
                writeBody.disabled = writeButton.disabled = !editable || reading || busy || !onRoster || !uuid(activePlaythrough);
                // Off when this NPC cannot be located; only held (aria-disabled, still focusable) while a request or read is out,
                // so keyboard focus stays on the button through the wait.
                locationButton.disabled = !editable || !onRoster || !uuid(activePlaythrough);
                if (!locationButton.disabled && (reading || busy)) locationButton.setAttribute('aria-disabled','true'); else locationButton.removeAttribute('aria-disabled');
                locationButton.textContent = locating ? 'Updating…' : 'Update Location';
                locationButton.setAttribute('aria-busy',locating ? 'true' : 'false');
                value('location').setAttribute('aria-busy',locating ? 'true' : 'false');
                // Send Letter follows the same pattern: off unless this read's roster row says it may write and has none
                // queued, for a named playthrough; held (still focusable) while a request or read is out, and while its letter
                // is queued (so focus stays put when a send turns into Letter Queued).
                const letterQueued = onRoster && roster.letter_pending === true;
                letterButton.disabled = !lettering && (!editable || !onRoster || !uuid(activePlaythrough)
                    || roster.may_write !== true || roster.letter_consent === false);
                if (!letterButton.disabled && (reading || busy || letterQueued)) letterButton.setAttribute('aria-disabled','true'); else letterButton.removeAttribute('aria-disabled');
                letterButton.toggleAttribute('data-queued',letterQueued && !lettering);
                letterButton.textContent = lettering ? 'Queuing…' : letterQueued ? 'Letter Queued' : 'Send Letter';
                letterButton.setAttribute('aria-busy',lettering ? 'true' : 'false');
                refresh.disabled = reading || busy;
                renderEnrollment();
                renderAuto();
                renderLetters();
                renderHourly();
                renderEncounters();
                renderHome();
                renderJobItem();
                renderModes();
            };
            const sayLetter = (text,kind = '') => { letterStatus.textContent = text; letterStatus.dataset.kind = kind; };
            // Why Send Letter is off once Background Life is read (nothing while an outcome is shown).
            const letterHint = () => {
                if (!editable || ['error','warn','done','busy'].includes(letterStatus.dataset.kind)) return;
                let hint = '';
                // The roster row's letter_consent (this NPC's consent) tells an Off rule apart from a missing capability.
                if (roster && uuid(activePlaythrough) && roster.letter_pending === true && roster.letter_consent === false)
                    hint = 'A letter is still queued. It cannot be written while Send Letters is Off.';
                else if (roster && uuid(activePlaythrough) && roster.letter_pending !== true) {
                    if (roster.letter_consent === false) hint = 'Send Letters is Off for this NPC.';
                    else if (roster.may_write === false) hint = 'This NPC cannot write letters now, so Send Letter is off.';
                    else if (roster.may_write !== true) hint = 'This server does not say whether this NPC may write, so Send Letter is off.';
                } else if (roster && !uuid(activePlaythrough) && activePlaythrough !== null) hint = 'Background Life did not say which save it read, so Send Letter is off.';
                sayLetter(hint,hint ? 'hint' : '');
            };
            const say = (text,kind = '') => { message.textContent = text; message.dataset.kind = kind; };
            const sayLocation = (text,kind = '') => { locationStatus.textContent = text; locationStatus.dataset.kind = kind; };
            // Why Update Location is off once Background Life is read (nothing while an outcome is shown).
            const locationHint = () => {
                if (!editable || ['error','warn','done','busy'].includes(locationStatus.dataset.kind)) return;
                if (activePlaythrough === null) sayLocation('No save is active, so Update Location is off.','hint');
                else if (!roster) sayLocation('');
                else if (!uuid(activePlaythrough)) sayLocation('Background Life did not say which save it read, so Update Location is off. Use Refresh to try again.','hint');
                else sayLocation('');
            };
            const when = entry => [entry.date,entry.time].filter(part => typeof part === 'string' && part).join(', ');
            const render = (npc,entries,rosterKnown) => {
                roster = npc;
                value('status').textContent = npc ? 'Active' : rosterKnown ? 'Not active' : 'Not active (no save is loaded)';
                value('location').textContent = npc?.place || (npc?.seen ? 'Unknown place' : 'No tracked location');
                const latest = entries[0];
                value('activity').textContent = latest && typeof latest.text === 'string' && latest.text ? latest.text : 'No activity recorded';
                // Letters on an older server: its may_write (any NPC on this server, daily companions on older ones), derived from bgl.schedule and bgl.relation.
                // Shown only until a settings read defines the Letters rule (older servers keep this word).
                if (!lettersSupported) lettersText.textContent = !npc ? '—' : npc.may_write === true ? 'Allowed' : npc.may_write === false ? 'Not allowed' : 'Unknown';
                pending.hidden = !(npc && typeof npc.inception === 'string' && npc.inception);
                pending.textContent = pending.hidden ? '' : 'Thought waiting for the next run: “'+npc.inception+'”';
                events.replaceChildren(...entries.map(entry => {
                    const from = entry.character_id === null ? ' from the player'
                        : entry.character_id !== characterId ? ' from '+(entry.name || 'NPC #'+entry.character_id) : '';
                    // The letter's progress, as the journal names it; the courier label below covers queued and delivered.
                    const progress = entry.kind === 'letter' && typeof entry.letter_status === 'string' && Object.hasOwn(BGL_LETTER_STATUS_LABELS,entry.letter_status)
                        ? entry.letter_status : '';
                    // A letter's courier receipt only as observed (courier_state queued or delivered); none shows nothing.
                    const courier = entry.kind === 'letter' && typeof entry.courier_state === 'string' && Object.hasOwn(BGL_COURIER_LABELS,entry.courier_state)
                        ? entry.courier_state : '';
                    return make('li',{class:'npc-bgl-event'},
                        make('span',{class:'npc-bgl-kind',text:(BGL_KINDS[entry.kind] || String(entry.kind))+from}),
                        courier ? make('span',{class:'npc-bgl-courier','data-courier':courier,text:BGL_COURIER_LABELS[courier]}) : null,
                        progress ? make('span',{class:'npc-bgl-courier','data-letter-status':progress,text:BGL_LETTER_STATUS_LABELS[progress]}) : null,
                        entry.kind === 'letter' && typeof entry.title === 'string' && entry.title ? make('strong',{class:'npc-bgl-title',text:entry.title}) : null,
                        make('span',{class:'npc-bgl-text',text:typeof entry.text === 'string' ? entry.text : ''}),
                        when(entry) ? make('span',{class:'npc-bgl-time',text:when(entry)}) : null);
                }));
                if (!entries.length) events.append(make('li',{class:'npc-bgl-empty',text:'No Background Life activity recorded yet.'}));
            };
            const load = async (note = '') => {
                if (reading || !form.isConnected) return;
                const token = ++generation; reading = true; controlsFor();
                if (!note) say('Loading Background Life…');
                let data = null, ok = false;
                try {
                    const response = await fetch(apiRoot+'/bgl/journal?'+new URLSearchParams({character_id:String(characterId),limit:'5'}),{cache:'no-store',headers:{Accept:'application/json'}});
                    data = await response.json().catch(() => null); ok = response.ok;
                } catch { data = null; }
                if (!live(token)) return;
                reading = false;
                // Update Location names the playthrough this same read was scoped to: a UUID, or null for no active game.
                // Anything else (missing in an older journal, malformed) leaves it unavailable; the rest still displays.
                const scope = ok && data?.type === 'bgl.journal' ? data.playthrough_id : undefined;
                activePlaythrough = scope === null ? null : uuid(scope) ? scope : undefined;
                if (!ok || data?.type !== 'bgl.journal' || !Array.isArray(data.roster) || !Array.isArray(data.entries)) {
                    render(null,[],true); value('status').textContent = 'Unknown'; value('location').textContent = value('activity').textContent = 'Unknown';
                    controlsFor();
                    letterHint();
                    say((note ? note+' ' : '')+'Background Life could not be read. Use Refresh to try again.','error');
                    return false;
                }
                // Only this NPC's row and entries are used: its own entries, and letters it received.
                const npc = data.roster.find(row => row && row.character_id === characterId) || null;
                const entries = data.entries.filter(entry => entry && (entry.character_id === characterId || entry.recipient_character_id === characterId)).slice(0,5);
                render(npc,entries,uuid(activePlaythrough) || data.roster.length > 0 || data.entries.length > 0);
                controlsFor();
                locationHint();
                letterHint();
                say(note || (npc ? '' : offRoster));
                return true;
            };
            // One same-origin POST; answers {status, data} or {unknown: true} when no readable answer came back
            // ({unknown: true, timedOut: true} when waitMs passed first: the request may still be carried out).
            const post = async (path,marker,body,waitMs = 0,method = 'POST',root = apiRoot) => {
                const abort = waitMs > 0 ? new AbortController() : null;
                const timer = abort ? setTimeout(() => abort.abort(),waitMs) : null;
                try {
                    const response = await fetch(root+path,{method,cache:'no-store',headers:{'Content-Type':'application/json',Accept:'application/json',...(marker ? {'X-Chim-Request':marker} : {})},body:JSON.stringify(body),signal:abort?.signal});
                    const data = await response.json().catch(() => null);
                    return data && typeof data === 'object' ? {status:response.status,data} : {unknown:true};
                } catch { return abort?.signal.aborted ? {unknown:true,timedOut:true} : {unknown:true}; }
                finally { if (timer) clearTimeout(timer); }
            };
            const failure = answer => answer.unknown || answer.status >= 500
                ? 'No answer from the server, so the outcome is unknown. The status below was read again.'
                : BGL_ERRORS[answer.data?.error] || (typeof answer.data?.error === 'string' ? answer.data.error : 'The request was refused (HTTP '+answer.status+').');
            runButton.addEventListener('click',async () => {
                if (runButton.disabled || busy) return;
                busy = true; controlsFor(); say('Queuing a run…');
                const answer = await post('/bgl/run','bgl-run',{character_id:characterId});
                if (!form.isConnected) return;
                busy = false;
                if (answer.status === 202) await load((answer.data.created ? 'Queued.' : 'Already queued.')+' The next Background Life pass runs it.');
                else { const text = failure(answer); await load(text); say(text,'error'); }
            });
            thoughtButton.addEventListener('click',async () => {
                if (thoughtButton.disabled || busy) return;
                const text = thought.value.trim();
                if (!text || Array.from(text).length > BGL_INCEPTION_MAX) { say('Enter a thought of 1 to '+BGL_INCEPTION_MAX+' characters before setting it.','error'); thought.focus(); return; }
                busy = true; controlsFor(); say('Setting the thought…');
                const answer = await post('/bgl/inception','bgl-inception',{character_id:characterId,thought:text});
                if (!form.isConnected) return;
                busy = false;
                if (answer.status === 202) { thought.value = ''; await load('Thought set. The next Background Life pass runs the NPC with it.'); }
                else { const reason = failure(answer); await load(reason); say(reason+' Your thought is kept.','error'); }
            });
            // Update Location: one POST /bgl/position-refresh for the playthrough read with the roster and this NPC. It is
            // never repeated on its own; the location shown is only what the roster reads afterwards.
            // Only an exact echo of this request counts: 200, bgl.position.refreshed, same playthrough and NPC, integer gamets.
            const positionConfirmed = (answer,playthroughId) => {
                const data = answer.data;
                if (answer.status !== 200 || data?.type !== 'bgl.position.refreshed' || data.playthrough_id !== playthroughId
                    || data.character_id !== characterId || !Number.isSafeInteger(data.gamets)) return null;
                return data.stored === true ? 'stored' : data.stored === false ? 'current' : null;
            };
            const positionFailure = answer => {
                if (answer.timedOut) return 'No answer within '+Math.round(BGL_POSITION_WAIT_MS / 1000)+' seconds, so the outcome is unknown. The status below was read again.';
                if (answer.unknown) return 'No answer from the server, so the outcome is unknown. The status below was read again.';
                if (answer.status >= 200 && answer.status < 300) return 'The server did not confirm a position for this NPC, so none is claimed. The status below was read again.';
                const code = typeof answer.data?.error === 'string' && /^[a-z0-9_]{1,64}$/.test(answer.data.error) ? answer.data.error : '';
                if (BGL_POSITION_ERRORS[code]) return BGL_POSITION_ERRORS[code];
                if (answer.status === 409 && code) return 'The game\'s answer was not kept ('+code+'). Nothing was updated.';
                if (answer.status === 502 && code) return 'The game could not report a position ('+code+'). Nothing was updated.';
                return answer.status >= 500 ? 'The server could not update the location (HTTP '+answer.status+'). Nothing was confirmed.'
                    : 'The request was refused (HTTP '+answer.status+'). Nothing was updated.';
            };
            locationButton.addEventListener('click',async () => {
                if (locationButton.disabled || locationButton.hasAttribute('aria-disabled') || busy || reading || !roster || !uuid(activePlaythrough)) return;
                const playthroughId = activePlaythrough;
                busy = locating = true; controlsFor(); sayLocation('Asking the game for this NPC\'s position…','busy');
                const answer = await post('/bgl/position-refresh','npc-bgl-position-refresh',{playthrough_id:playthroughId,character_id:characterId},BGL_POSITION_WAIT_MS);
                if (!form.isConnected) return;
                busy = locating = false;
                // 'stored': a new sample was written; 'current': the same sample was already the newest one; null: not confirmed.
                const confirmed = positionConfirmed(answer,playthroughId);
                const failure = confirmed ? '' : positionFailure(answer);
                sayLocation(confirmed ? 'Position received. Reading the location again…' : failure,confirmed ? 'busy' : 'error');
                // A blank note keeps the shared status quiet: this outcome is told once, next to the button.
                const reread = await load(' ');
                if (!form.isConnected) return;
                if (confirmed) {
                    const place = roster && typeof roster.place === 'string' && roster.place ? roster.place : '';
                    // The reread's place counts only when that read was scoped to the playthrough this write named.
                    if (reread !== true) sayLocation('The game reported this NPC\'s position, but Background Life could not be read again. Use Refresh.','error');
                    else if (activePlaythrough === null) sayLocation('The game reported this NPC\'s position, but no save is active now, so no location is claimed.','error');
                    else if (!uuid(activePlaythrough)) sayLocation('The game reported this NPC\'s position, but Background Life did not say which save it read again, so no location is claimed. Use Refresh.','error');
                    else if (activePlaythrough !== playthroughId) sayLocation('The game reported this NPC\'s position for the save that was active, but another save is active now. The location shown is that save\'s, not this update\'s.','error');
                    else if (!roster) sayLocation('The game reported this NPC\'s position, but it is no longer on the roster.','error');
                    // ...and only when the reread's newest sample is the one this answer confirmed (same game time).
                    else if (!Number.isSafeInteger(roster.seen?.gamets) || roster.seen.gamets !== answer.data.gamets)
                        sayLocation('The game confirmed a position sample for this NPC, but the location shown comes from a different sample, so it cannot be named as this update\'s place. Use Refresh to read it again.','warn');
                    else if (confirmed === 'current') sayLocation(place ? 'Location unchanged: '+place+' is still current.' : 'Position unchanged; it does not match a known place.','done');
                    else sayLocation(place ? 'Location updated: '+place+'.' : 'Position stored, but it does not match a known place.','done');
                }
                if (reread === true) say('');
            });
            // Send Letter: never repeated on its own. The outcome stays at queued; whether a letter was written is not read
            // from the journal (Recent Activity lists stored letters, scheduled ones included, on its own).
            const letterQueuedEcho = (answer,playthroughId) => {
                const data = answer.data;
                return answer.status === 202 && data?.type === 'bgl.letter.queued' && data.playthrough_id === playthroughId && data.character_id === characterId
                    && Number.isSafeInteger(data.task_id) && data.task_id > 0 && typeof data.created === 'boolean';
            };
            const letterFailure = answer => {
                if (answer.timedOut) return 'No answer within '+Math.round(BGL_LETTER_WAIT_MS / 1000)+' seconds, so whether a letter was queued is unknown. It is not sent again.';
                if (answer.unknown) return 'No answer from the server, so whether a letter was queued is unknown. It is not sent again.';
                if (answer.status >= 200 && answer.status < 300) return 'The server did not confirm a letter for this NPC and save, so none is claimed as queued.';
                const code = typeof answer.data?.error === 'string' && /^[a-z0-9_]{1,64}$/.test(answer.data.error) ? answer.data.error : '';
                if (code === 'may_not_write' && (roster?.letter_consent === false || letters?.effective.value === false))
                    return 'Letters is Off for this NPC, so no letter was queued.';
                if (BGL_LETTER_ERRORS[code]) return BGL_LETTER_ERRORS[code];
                if (answer.status === 409 && code) return 'The letter was refused ('+code+'). No letter was queued.';
                return answer.status >= 500 ? 'The server could not queue the letter (HTTP '+answer.status+'). Nothing was confirmed.'
                    : 'The request was refused (HTTP '+answer.status+'). No letter was queued.';
            };
            // Write a Letter: one POST for the playthrough of the last journal read. Only a 201 bgl.letter.written echo of that
            // playthrough and NPC counts as sent; the text is kept on any other answer, so nothing is lost.
            const sayWrite = (text,kind = '') => { writeStatus.textContent = text; writeStatus.dataset.kind = kind; };
            writeButton.addEventListener('click',async () => {
                if (writeButton.disabled || busy || !uuid(activePlaythrough)) return;
                const text = writeBody.value.trim();
                if (!text || Array.from(text).length > BGL_WRITE_MAX) { sayWrite('Write 1 to '+BGL_WRITE_MAX+' characters before sending.','error'); writeBody.focus(); return; }
                const playthroughId = activePlaythrough;
                busy = true; controlsFor(); sayWrite('Sealing the letter…','busy');
                const answer = await post('/bgl/letter/write','bgl-letter-write',{playthrough_id:playthroughId,character_id:characterId,body:text},BGL_LETTER_WAIT_MS);
                if (!form.isConnected) return;
                busy = false;
                const data = answer.data;
                const sent = answer.status === 201 && data?.type === 'bgl.letter.written' && data.playthrough_id === playthroughId
                    && data.character_id === characterId && Number.isSafeInteger(data.letter_id);
                if (sent) {
                    writeBody.value = '';
                    sayWrite('Letter sealed. A courier is on the way'+(data.fee > 0 ? ' and takes '+data.fee+' gold' : '')
                        +'; the NPC receives it about '+data.delay_hours+' game hours after the courier collects it.','done');
                } else {
                    const code = typeof data?.error === 'string' && /^[a-z0-9_]{1,64}$/.test(data.error) ? data.error : '';
                    sayWrite(answer.unknown ? 'No answer from the server, so whether the letter was sent is unknown. Your text is kept.'
                        : BGL_WRITE_ERRORS[code] || (typeof data?.error === 'string' ? data.error : 'The letter was refused (HTTP '+answer.status+'). Your text is kept.'),'error');
                }
                await load(' ');
                if (form.isConnected) say('');
            });
            letterButton.addEventListener('click',async () => {
                if (letterButton.disabled || letterButton.hasAttribute('aria-disabled') || busy || reading || !roster || roster.may_write !== true
                    || roster.letter_pending === true || !uuid(activePlaythrough)) return;
                const playthroughId = activePlaythrough;
                busy = lettering = true; controlsFor(); sayLetter('Queuing a letter…','busy');
                const answer = await post('/bgl/letter','bgl-letter',{playthrough_id:playthroughId,character_id:characterId},BGL_LETTER_WAIT_MS);
                if (!form.isConnected) return;
                busy = lettering = false;
                const queued = letterQueuedEcho(answer,playthroughId);
                sayLetter(queued ? (answer.data.created ? 'Letter queued. Nothing is written yet.' : 'A letter was already queued. Nothing is written yet.') : letterFailure(answer),
                    queued ? 'done' : 'error');
                const reread = await load(' ');
                if (!form.isConnected) return;
                // The queued answer is about the playthrough it named; a reread scoped elsewhere does not carry it over.
                if (queued && reread === true && activePlaythrough !== playthroughId)
                    sayLetter('The letter was queued for the save that was active, but another save is active now.','warn');
                if (reread === true) say('');
            });
            // Background Life On/Off: one PATCH .../settings/bgl.enabled {present:true, value, expected: the override revision
            // last read}. Off is stored as false and never sent as present:false (inherit), so automatic enrollment leaves this
            // NPC alone. Never repeated on its own. Saved only when the answer's own bgl.enabled entry is this NPC's override of
            // exactly that value; the record is then read to move the Save base (reconcile) and the roster is read again.
            // While it is out, Save is held (settingHeld) and the other Background Life requests wait.
            const plainObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
            // ConfigManager::normalizeKey as PHP trims and lowers: ASCII whitespace and NUL only, A-Z only.
            const keyNormal = text => text.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g,'').replace(/[A-Z]/g,letter => letter.toLowerCase());
            // Stored metadata as an object: null, missing and the legacy empty list are {}; anything else but an object is null.
            const metadataObject = value => value === null || value === undefined || (Array.isArray(value) && !value.length) ? {} : plainObject(value) ? value : null;
            // The spellings of one setting key (bgl.enabled unless named) in a metadata object as [name, value] pairs in name
            // order; null when settings is unreadable.
            const enrollEntries = (metadata,key = BGL_ENROLL_KEY) => {
                const settings = metadata.settings;
                if (settings === undefined || (Array.isArray(settings) && !settings.length)) return [];
                if (!plainObject(settings)) return null;
                return Object.keys(settings).filter(name => keyNormal(name) === key).sort().map(name => [name,settings[name]]);
            };
            const stableText = value => JSON.stringify(value,(key,entry) => plainObject(entry) ? Object.fromEntries(Object.keys(entry).sort().map(name => [name,entry[name]])) : entry);
            // Everything but that one key, so a change of that key alone can be told from any other change.
            const othersText = (metadata,key = BGL_ENROLL_KEY) => {
                const copy = {...metadata};
                if (plainObject(copy.settings)) {
                    const settings = Object.fromEntries(Object.entries(copy.settings).filter(([name]) => keyNormal(name) !== key));
                    if (Object.keys(settings).length) copy.settings = settings; else delete copy.settings;
                } else if (Array.isArray(copy.settings) && !copy.settings.length) delete copy.settings;
                return stableText(copy);
            };
            const draftObject = base => { try { const parsed = JSON.parse(base.draft); return plainObject(parsed) ? parsed : null; } catch { return null; } };
            const keptNote = 'Your unsaved Metadata draft is kept and now holds this setting too.';
            const keepNote = ' A Metadata or Recollections change from this editor would be refused at Save; reopen this NPC before making one.';
            // Why On/Off cannot be written now ('' when it can): a Save or restore in progress, or a Metadata draft that could
            // not carry the new value (it is never rewritten or dropped).
            // what names the setting in these reasons (Background Life for bgl.enabled, the Letters rule for its key).
            const enrollBlocked = (base,key = BGL_ENROLL_KEY,what = 'Background Life') => {
                if (versionsHeld()) return 'A profile restore is out or not yet checked, so '+what+' is not changed now.';
                if (!base) return 'This editor is out of date. Reopen this NPC to change '+what+'.';
                if (base.busy) return 'Save is out or must be checked first, so '+what+' is not changed now.';
                if (!base.editable || base.draft === base.loaded) return '';
                const draft = draftObject(base), loaded = metadataObject(base.metadata);
                if (!draft) return 'The Metadata field (Info tab) holds an unsaved draft that is not a JSON object, so it could not keep this change. Fix or undo it first.';
                const typed = enrollEntries(draft,key), stored = loaded ? enrollEntries(loaded,key) : null;
                if (!typed || !stored) return 'In the Metadata draft (Info tab), "settings" is not a JSON object, so it could not keep this change. Fix or undo it first.';
                if (stableText(typed) !== stableText(stored)) return 'The Metadata draft (Info tab) changes '+key+' itself. Save or undo that change first.';
                return '';
            };
            // Moves the Save base to the record read just now, only when that read is this NPC, the base did not move
            // meanwhile, and its metadata differs from the base in bgl.enabled alone, which reads as expected (the setting
            // just read or written). A Metadata draft keeps every change it makes and takes that bgl.enabled. Anything else
            // leaves the base as it was: Save then refuses a metadata change (expected_metadata), so nothing is overwritten.
            // Answers a note for the status ('' when nothing needs saying), or null once this editor is gone.
            const reconcile = async (base,expected,key = BGL_ENROLL_KEY) => {
                if (!metadataHost || !base?.editable) return '';
                let record = null;
                try {
                    const response = await fetch(editBase+'/npc/'+encodeURIComponent(characterId),{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(BGL_ENROLL_WAIT_MS)});
                    const data = await response.json().catch(() => null);
                    record = response.ok ? data?.item : null;
                } catch { record = null; }
                if (!form.isConnected) return null;
                const now = metadataHost.base();
                if (!now?.editable) return '';
                if (now.busy || now.revision !== base.revision) { staleBase = null; return 'Save ran meanwhile.'+keepNote; }
                if (!plainObject(record) || record.character_id !== characterId || typeof record.metadata_revision !== 'string' || !record.metadata_revision) {
                    staleBase = {base:now,key}; return 'The saved record could not be read again.'+keepNote+' Refresh tries again.';
                }
                if (record.metadata_revision === now.revision) { staleBase = null; return ''; }
                const fresh = metadataObject(record.metadata), loaded = metadataObject(now.metadata);
                const freshEntries = fresh ? enrollEntries(fresh,key) : null;
                const wanted = expected?.present ? [[key,expected.value]] : [];
                if (!expected || !fresh || !loaded || !freshEntries || othersText(fresh,key) !== othersText(loaded,key) || stableText(freshEntries) !== stableText(wanted)) {
                    staleBase = null;
                    return 'Saved metadata also changed in another way (another edit, or automatic enrollment), so this editor keeps the metadata it opened with.'+keepNote;
                }
                let draft;
                if (now.draft !== now.loaded) {
                    const typed = draftObject(now), typedEntries = typed ? enrollEntries(typed,key) : null, loadedEntries = enrollEntries(loaded,key);
                    if (!typed || !typedEntries || !loadedEntries || stableText(typedEntries) !== stableText(loadedEntries)) {
                        staleBase = {base:now,key}; return 'Your Metadata draft (Info tab) could not take this change, so it is kept as typed.'+keepNote;
                    }
                    const next = {...typed}, settings = plainObject(typed.settings) ? {...typed.settings} : {};
                    for (const [name] of typedEntries) delete settings[name];
                    for (const [name,value] of freshEntries) settings[name] = value;
                    if (Object.keys(settings).length || Object.hasOwn(typed,'settings')) next.settings = settings; else delete next.settings;
                    draft = JSON.stringify(next,null,2);
                }
                if (!metadataHost.rebase({from:now.revision,metadata:fresh,revision:record.metadata_revision,draftFrom:now.draft,draft})) {
                    staleBase = {base:now,key}; return 'This editor could not take the saved metadata.'+keepNote+' Refresh tries again.';
                }
                staleBase = null;
                if (saved) { saved.metadata = fresh; saved.metadata_revision = record.metadata_revision; }
                return draft !== undefined ? keptNote : '';
            };
            const expectedOf = () => enrollment ? {present:enrollment.override.present,value:enrollment.override.valid ? enrollment.override.value : null} : null;
            const enrollConfirmed = (answer,value) => {
                if (answer.status !== 200) return null;
                const read = enrollmentOf(answer.data);
                return read && read.override.present === true && read.override.valid === true && read.override.value === value
                    && read.effective.value === value && read.effective.source === 'npc' ? read : null;
            };
            const enrollFailure = (answer,value) => {
                const now = enrollment ? ' It reads: '+enrollmentText() : ' It could not be read again; use Refresh.';
                if (answer.status === 409) return 'Background Life was changed elsewhere after it was read, so nothing was written.'+now+(enrollment ? ' Choose again to change it.' : '');
                if (answer.timedOut || answer.unknown || answer.status >= 500) {
                    const head = answer.timedOut ? 'No answer within '+Math.round(BGL_ENROLL_WAIT_MS / 1000)+' seconds' : 'No answer from the server';
                    const same = enrollment && enrollment.override.present && enrollment.effective.value === value ? ' This read cannot tell whether this request stored it.' : '';
                    return head+', so whether Background Life changed is unknown. It is not sent again.'+now+same;
                }
                if (answer.status >= 200 && answer.status < 300) return 'The server did not confirm bgl.enabled for this NPC, so no change is claimed.'+now;
                if (answer.status === 404) return 'This NPC was not found, so Background Life was not changed.';
                const error = typeof answer.data?.error === 'string' && answer.data.error ? answer.data.error.slice(0,200) : 'HTTP '+answer.status;
                return 'Background Life was not changed ('+error+').'+now;
            };
            // What the roster read just now shows for the value saved: the active playthrough only.
            const rosterNote = (value,reread) => {
                if (reread !== true) return {text:' The roster could not be read again; use Refresh.',kind:'warn'};
                if (activePlaythrough === null) return {text:' No save is active, so no roster '+(value ? 'lists it yet.' : 'lists it.'),kind:'done'};
                if (!uuid(activePlaythrough)) return {text:' Background Life did not say which save it read, so no roster is named.',kind:'warn'};
                if (value) return roster ? {text:' The active save\'s roster lists it.',kind:'done'}
                    : {text:' The active save\'s roster does not list it, for example because this NPC is not active in that save.',kind:'done'};
                return roster ? {text:' But the active save\'s roster still lists this NPC. Use Refresh to read it again.',kind:'warn'}
                    : {text:' The active save\'s roster no longer lists it.',kind:'done'};
            };
            const enrollChanged = () => form.dispatchEvent(new CustomEvent('chim-npc-setting-change',{bubbles:true}));
            const savedText = value => value ? 'Saved: Background Life is On for this NPC.' : 'Saved: Background Life is Off for this NPC. Automatic enrollment never turns it back on.';
            if (editable) state.addEventListener('click',async () => {
                if (state.hasAttribute('aria-disabled') || enrolling || enrollReading || reading || busy || !enrollment) return;
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base);
                if (blocked) { sayEnroll(blocked,'error'); return; }
                const value = enrollment.effective.value !== true;
                const body = {present:true,value,expected:enrollment.override.revision};
                enrolling = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                sayEnroll(value ? 'Turning Background Life On for this NPC…' : 'Turning Background Life Off for this NPC…','busy');
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+BGL_ENROLL_KEY,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const confirmed = enrollConfirmed(answer,value);
                if (confirmed) { ++enrollReads; enrollment = confirmed; autoEnroll = autoEnrollOf(answer.data); takeLetters(answer.data); takeHourly(answer.data); takeAuto(answer.data); takeEncounters(answer.data); takeHome(answer.data); }
                else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : enrollFailure(answer,value);
                const note = await reconcile(base,expectedOf());
                if (note === null || !form.isConnected) return;
                enrolling = busy = false; controlsFor(); enrollChanged();
                if (!confirmed) sayEnroll(failed+(note ? ' '+note : ''),answer.status === 409 ? 'warn' : 'error');
                else sayEnroll(savedText(value)+' Reading the roster again…','busy');
                const reread = await load(' ');
                if (!form.isConnected) return;
                if (reread === true) say(roster ? '' : offRoster);
                if (confirmed) {
                    const seen = rosterNote(value,reread);
                    sayEnroll(savedText(value)+seen.text+(note ? ' '+note : ''),note && note !== keptNote && seen.kind === 'done' ? 'warn' : seen.kind);
                }
            });
            // Rules > Letters: one PATCH .../settings/bgl.letters {present:true, value, expected: the override revision
            // last read}, by the same path as On/Off: Save held while it is out, never repeated on its own, saved only on this
            // NPC's own override of exactly that value, then the Save base is reconciled for that key and the roster read again.
            // Off is stored as false (never inherit), so it stays Off if the built-in default changes.
            const lettersExpected = () => letters ? {present:letters.override.present,value:letters.override.valid ? letters.override.value : null} : null;
            const lettersWords = () => !letters ? '' : (letters.effective.value ? 'On' : 'Off')+(letters.override.present ? (letters.override.valid ? ' · set for this NPC.' : ' · stored value ignored.') : ' · not set for this NPC (built-in default).');
            // One rule write (Letters or Hourly Tracking): saved only on this NPC's own override of exactly that value.
            const ruleConfirmed = (answer,key,value) => {
                if (answer.status !== 200) return null;
                const read = settingOf(answer.data,key);
                return read && read.override.present === true && read.override.valid === true && read.override.value === value
                    && read.effective.value === value && read.effective.source === 'npc' ? read : null;
            };
            // Why a rule write did not save; read and words are that rule's setting as read again, what names it in a sentence.
            const ruleFailure = (answer,value,key,read,words,what) => {
                const What = what.charAt(0).toUpperCase()+what.slice(1);
                const now = read ? ' It reads: '+words() : ' It could not be read again; use Refresh.';
                if (answer.status === 409) return What+' was changed elsewhere after it was read, so nothing was written.'+now+(read ? ' Choose again to change it.' : '');
                if (answer.timedOut || answer.unknown || answer.status >= 500) {
                    const head = answer.timedOut ? 'No answer within '+Math.round(BGL_ENROLL_WAIT_MS / 1000)+' seconds' : 'No answer from the server';
                    const same = read && read.override.present && read.effective.value === value ? ' This read cannot tell whether this request stored it.' : '';
                    return head+', so whether '+what+' changed is unknown. It is not sent again.'+now+same;
                }
                if (answer.status >= 200 && answer.status < 300) return 'The server did not confirm '+key+' for this NPC, so no change is claimed.'+now;
                if (answer.status === 404) return 'This NPC was not found, so '+what+' was not changed.';
                const error = typeof answer.data?.error === 'string' && answer.data.error ? answer.data.error.slice(0,200) : 'HTTP '+answer.status;
                return What+' was not changed ('+error+').'+now;
            };
            const lettersConfirmed = (answer,value) => ruleConfirmed(answer,BGL_LETTERS_KEY,value);
            const lettersFailure = (answer,value) => ruleFailure(answer,value,BGL_LETTERS_KEY,letters,lettersWords,'the Letters rule');
            // What the roster read just now shows for the rule saved: the active playthrough's row only.
            const rosterLettersNote = (value,reread) => {
                if (reread !== true) return {text:' The roster could not be read again; use Refresh.',kind:'warn'};
                if (!roster || !uuid(activePlaythrough)) return {text:'',kind:'done'};
                if (typeof roster.letter_consent !== 'boolean') return {text:' The roster does not report this rule, so Send Letter may not follow it yet.',kind:'warn'};
                if (roster.letter_consent !== value) return {text:' But the active save\'s roster still reads it '+(roster.letter_consent ? 'On' : 'Off')+'. Use Refresh to read it again.',kind:'warn'};
                if (!value && roster.letter_pending === true) return {text:' A letter is still queued. It cannot be written while Send Letters is Off.',kind:'warn'};
                if (value && roster.may_write === false) return {text:' Send Letter stays off: this NPC cannot write letters now.',kind:'done'};
                return {text:'',kind:'done'};
            };
            const savedLetters = value => value ? 'Saved: Letters is On for this NPC.' : 'Saved: Letters is Off for this NPC.';
            bglHeld = () => enrolling ? 'Background Life On/Off' : ruling ? 'the Background Life Letters rule' : tracking ? 'the Background Life Hourly Tracking rule'
                : homing ? 'the Background Life Home Place' : jobItemSaving ? 'the Background Life Job Item'
                : autoSaving ? 'the Background Life Auto Actions rule' : encounterSaving() ? 'the Background Life '+encounterSaving().title+' rule'
                : modeRules.find(rule => rule.saving) ? 'the Background Life mode' : '';
            const modeExpected = rule => rule.read ? {present:rule.read.override.present,value:rule.read.override.valid ? rule.read.override.value : null} : null;
            for (const rule of modeRules) rule.select.addEventListener('change',async () => {
                if (rule.select.disabled || busy || !rule.read) return;
                const selected = rule.select.value;
                if (selected !== '' && !rule.read.choices.includes(selected)) { renderModes(); return; }
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base,rule.key,rule.title);
                if (blocked) { rule.status.textContent = blocked; rule.status.dataset.kind = 'error'; renderModes(); return; }
                const body = selected === '' ? {present:false,expected:rule.read.override.revision}
                    : {present:true,value:selected,expected:rule.read.override.revision};
                rule.saving = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                rule.status.textContent = 'Saving '+rule.title+'…'; rule.status.dataset.kind = 'busy';
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+rule.key,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const read = answer.status === 200 ? modeOf(answer.data,rule) : null;
                const confirmed = read && (selected === '' ? !read.override.present
                    : read.override.present && read.override.valid && read.override.value === selected
                        && read.effective.value === selected && read.effective.source === 'npc');
                if (confirmed) { ++enrollReads; takeSettings(answer.data); }
                else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : ruleFailure(answer,selected,rule.key,rule.read,
                    () => rule.read ? rule.read.effective.value : '',rule.title);
                const note = await reconcile(base,modeExpected(rule),rule.key);
                if (note === null || !form.isConnected) return;
                rule.saving = busy = false; controlsFor(); enrollChanged();
                rule.status.textContent = (confirmed ? 'Saved: '+rule.title+' is '+rule.read.effective.value+(selected === '' ? ' (inherited).' : ' for this NPC.') : failed)+(note ? ' '+note : '');
                rule.status.dataset.kind = confirmed ? (note && note !== keptNote ? 'warn' : 'done') : answer.status === 409 ? 'warn' : 'error';
                const reread = await load(' ');
                if (form.isConnected && reread !== true && confirmed) {
                    rule.status.textContent += ' The roster could not be read again; use Refresh.';
                    rule.status.dataset.kind = 'warn';
                }
            });
            async function toggleLetters() {
                if (!lettersToggle || lettersToggle.hasAttribute('aria-disabled') || ruling || enrolling || enrollReading || reading || busy || !letters) return;
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base,BGL_LETTERS_KEY,'the Letters rule');
                if (blocked) { sayRule(blocked,'error'); return; }
                const value = letters.effective.value !== true;
                const body = {present:true,value,expected:letters.override.revision};
                ruling = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                sayRule(value ? 'Turning Letters On for this NPC…' : 'Turning Letters Off for this NPC…','busy');
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+BGL_LETTERS_KEY,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const confirmed = lettersConfirmed(answer,value);
                if (confirmed) {
                    ++enrollReads; letters = confirmed;
                    const can = capableOf(answer.data); if (can !== null) capable = can;
                    const read = enrollmentOf(answer.data); if (read) { enrollment = read; autoEnroll = autoEnrollOf(answer.data); }
                    takeHourly(answer.data); takeAuto(answer.data); takeEncounters(answer.data); takeHome(answer.data);
                } else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : lettersFailure(answer,value);
                const note = await reconcile(base,lettersExpected(),BGL_LETTERS_KEY);
                if (note === null || !form.isConnected) return;
                ruling = busy = false; controlsFor(); enrollChanged();
                if (!confirmed) sayRule(failed+(note ? ' '+note : ''),answer.status === 409 ? 'warn' : 'error');
                else sayRule(savedLetters(value)+' Reading the roster again…','busy');
                const reread = await load(' ');
                if (!form.isConnected) return;
                if (reread === true) say(roster ? '' : offRoster);
                if (confirmed) {
                    const seen = rosterLettersNote(value,reread);
                    sayRule(savedLetters(value)+seen.text+(note ? ' '+note : ''),note && note !== keptNote && seen.kind === 'done' ? 'warn' : seen.kind);
                }
            }
            // Rules > Hourly Tracking: one PATCH .../settings/bgl.track.hourly {present:true, value, expected: the override
            // revision last read}, by the same path as Letters (Save held, never repeated, Save base reconciled for that key,
            // roster read again). Off is stored as false. Saving the rule reads no position: the outcome says what is due when.
            const hourlyExpected = () => hourly ? {present:hourly.override.present,value:hourly.override.valid ? hourly.override.value : null} : null;
            const hourlyWords = () => !hourly ? '' : (hourly.effective.value ? 'On' : 'Off')+(hourly.override.present ? (hourly.override.valid ? ' · set for this NPC.' : ' · stored value ignored.') : ' · not set for this NPC (built-in default).');
            const savedHourly = value => value
                ? 'Saved: Hourly Tracking is On for this NPC. No position was read now. The one-game-hour age applies while this NPC is on the roster with a linked actor.'
                : 'Saved: Hourly Tracking is Off for this NPC. No position was read now. A rostered NPC with a linked actor uses '+offAgeText()+'.';
            // Compare the saved rule with the effective age read from the active playthrough's roster.
            const rosterHourlyNote = (value,reread) => {
                if (reread !== true) return {text:' The roster could not be read again; use Refresh.',kind:'warn'};
                const age = rosterAge(), expected = value ? 1 : offAge();
                if (age === null || expected === null || age === expected) return {text:'',kind:'done'};
                return {text:' But the active save\'s roster still gives a tracking age of '+hours(age)+'. Use Refresh to read it again.',kind:'warn'};
            };
            async function toggleHourly() {
                if (!hourlyToggle || hourlyToggle.hasAttribute('aria-disabled') || tracking || ruling || enrolling || enrollReading || reading || busy || !hourly) return;
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base,BGL_HOURLY_KEY,'Hourly Tracking');
                if (blocked) { sayHourly(blocked,'error'); return; }
                const value = hourly.effective.value !== true;
                const body = {present:true,value,expected:hourly.override.revision};
                tracking = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                sayHourly(value ? 'Turning Hourly Tracking On for this NPC…' : 'Turning Hourly Tracking Off for this NPC…','busy');
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+BGL_HOURLY_KEY,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const confirmed = ruleConfirmed(answer,BGL_HOURLY_KEY,value);
                if (confirmed) {
                    ++enrollReads; hourly = confirmed;
                    const ages = trackAgesOf(answer.data); if (ages) trackAges = ages;
                    const read = enrollmentOf(answer.data); if (read) { enrollment = read; autoEnroll = autoEnrollOf(answer.data); }
                    takeLetters(answer.data); takeAuto(answer.data); takeEncounters(answer.data); takeHome(answer.data);
                } else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : ruleFailure(answer,value,BGL_HOURLY_KEY,hourly,hourlyWords,'Hourly Tracking');
                const note = await reconcile(base,hourlyExpected(),BGL_HOURLY_KEY);
                if (note === null || !form.isConnected) return;
                tracking = busy = false; controlsFor(); enrollChanged();
                if (!confirmed) sayHourly(failed+(note ? ' '+note : ''),answer.status === 409 ? 'warn' : 'error');
                else sayHourly(savedHourly(value)+' Reading the roster again…','busy');
                const reread = await load(' ');
                if (!form.isConnected) return;
                if (reread === true) say(roster ? '' : offRoster);
                if (confirmed) {
                    const seen = rosterHourlyNote(value,reread);
                    sayHourly(savedHourly(value)+seen.text+(note ? ' '+note : ''),note && note !== keptNote && seen.kind === 'done' ? 'warn' : seen.kind);
                }
            }
            // Rules > Home Place: one PATCH .../settings/bgl.home {present, value, expected: the override revision last read},
            // by the same path as Hourly Tracking (Save held, never repeated, Save base reconciled for that key). A non-empty
            // name is stored for this NPC; an empty field removes its own value ({present:false}). The roster carries no home,
            // so it is not read again. A typed name must be one the location list has, since the server ignores any other; when
            // the list cannot be read, the name is stored as typed.
            const homeExpected = () => home ? {present:home.override.present,value:home.override.valid ? home.override.value : null} : null;
            const homeConfirmed = (answer,value) => {
                if (answer.status !== 200) return null;
                const read = homeOf(answer.data);
                if (!read) return null;
                if (value === '') return read.override.present === false ? read : null;
                return read.override.present === true && read.override.valid === true && read.override.value === value
                    && read.effective.value === value && read.effective.source === 'npc' ? read : null;
            };
            const savedHome = value => value === ''
                ? 'Saved: this NPC has no Home Place of its own now.'+(home && home.effective.value.trim() !== '' ? ' It uses '+home.effective.value.trim()+homeSourceText() : ' Return home goes back to where its trip started.')
                : 'Saved: '+value+' is this NPC\'s Home Place. It is offered as a destination, and return home goes there, from its next Background Life run.';
            async function saveHome() {
                const homeHeld = () => homeButton.disabled || homing || tracking || ruling || enrolling || enrollReading || reading || busy || !home;
                if (homeHeld() || homeChecking) return;
                homePicker.close();
                let value = homeInput.value.trim();
                if (/[\x00-\x1F\x7F]/.test(value)) { sayHome('The Home Place must be plain text on one line.','error'); return; }
                const stored = home.override.present && home.override.valid ? home.override.value : null;
                if ((value === '' && !home.override.present) || (value !== '' && stored === value)) { sayHome('Nothing to save: that is already this NPC\'s Home Place.',''); return; }
                if (value !== '') {
                    const typed = homeInput.value;
                    homeChecking = true; sayHome('Looking up '+value+'…','busy');
                    const match = await homePicker.resolve(value);
                    homeChecking = false;
                    if (!form.isConnected) return;
                    // Another write started or the field changed meanwhile: nothing is saved.
                    if (homeHeld() || homeInput.value !== typed) { sayHome('Not saved. Use Save Home again.','warn'); return; }
                    if (match.ok && match.name === '') { sayHome('No location NPCs can be sent to is named '+value+'. Choose one from the list.','error'); return; }
                    if (match.ok) homeInput.value = value = match.name;
                    if (value === stored) { sayHome('Nothing to save: that is already this NPC\'s Home Place.',''); return; }
                }
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base,BGL_HOME_KEY,'the Home Place');
                if (blocked) { sayHome(blocked,'error'); return; }
                const body = value === '' ? {present:false,expected:home.override.revision} : {present:true,value,expected:home.override.revision};
                homing = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                sayHome(value === '' ? 'Removing this NPC\'s Home Place…' : 'Saving '+value+' as this NPC\'s Home Place…','busy');
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+BGL_HOME_KEY,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const confirmed = homeConfirmed(answer,value);
                if (confirmed) {
                    ++enrollReads; home = confirmed;
                    const read = enrollmentOf(answer.data); if (read) { enrollment = read; autoEnroll = autoEnrollOf(answer.data); }
                    takeLetters(answer.data); takeHourly(answer.data); takeAuto(answer.data); takeEncounters(answer.data); takeHome(answer.data);
                } else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : ruleFailure(answer,value,BGL_HOME_KEY,home,homeWord,'the Home Place');
                const note = await reconcile(base,homeExpected(),BGL_HOME_KEY);
                if (note === null || !form.isConnected) return;
                homing = busy = false; controlsFor(); enrollChanged();
                if (confirmed) homeInput.value = value;
                if (!confirmed) sayHome(failed+(note ? ' '+note : ''),answer.status === 409 ? 'warn' : 'error');
                else sayHome(savedHome(value)+(note ? ' '+note : ''),note && note !== keptNote ? 'warn' : 'done');
            }
            homeButton.addEventListener('click',saveHome);
            homeInput.addEventListener('keydown',event => { if (event.key === 'Enter') { event.preventDefault(); saveHome(); } });
            // Rules > Job Item: one PATCH .../settings/bgl.job_item {present, value, expected: the override revision last read},
            // as the Home Place does, without a lookup: the server checks the name in the game when it pays a shift. An empty
            // field removes this NPC's own value ({present:false}).
            const jobItemExpected = () => jobItem ? {present:jobItem.override.present,value:jobItem.override.valid ? jobItem.override.value : null} : null;
            async function saveJobItem() {
                if (jobItemButton.disabled || jobItemSaving || homing || tracking || ruling || enrolling || enrollReading || reading || busy || !jobItem) return;
                const value = jobItemInput.value.trim();
                if (/[\x00-\x1F\x7F]/.test(value)) { sayJobItem('The Job Item must be plain text on one line.','error'); return; }
                const stored = jobItem.override.present && jobItem.override.valid ? jobItem.override.value : null;
                if ((value === '' && !jobItem.override.present) || (value !== '' && stored === value)) { sayJobItem('Nothing to save: that is already this NPC\'s Job Item.',''); return; }
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base,BGL_JOB_ITEM_KEY,'the Job Item');
                if (blocked) { sayJobItem(blocked,'error'); return; }
                const body = value === '' ? {present:false,expected:jobItem.override.revision} : {present:true,value,expected:jobItem.override.revision};
                jobItemSaving = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                sayJobItem(value === '' ? 'Removing this NPC\'s Job Item…' : 'Saving '+value+' as this NPC\'s Job Item…','busy');
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+BGL_JOB_ITEM_KEY,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const read = answer.status === 200 ? jobItemOf(answer.data) : null;
                const confirmed = read && (value === '' ? read.override.present === false
                    : read.override.present === true && read.override.valid === true && read.override.value === value
                        && read.effective.value === value && read.effective.source === 'npc') ? read : null;
                if (confirmed) {
                    ++enrollReads; jobItem = confirmed;
                    const enrolled = enrollmentOf(answer.data); if (enrolled) { enrollment = enrolled; autoEnroll = autoEnrollOf(answer.data); }
                    takeLetters(answer.data); takeHourly(answer.data); takeAuto(answer.data); takeEncounters(answer.data); takeHome(answer.data);
                } else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : ruleFailure(answer,value,BGL_JOB_ITEM_KEY,jobItem,jobItemWord,'the Job Item');
                const note = await reconcile(base,jobItemExpected(),BGL_JOB_ITEM_KEY);
                if (note === null || !form.isConnected) return;
                jobItemSaving = busy = false; controlsFor(); enrollChanged();
                if (confirmed) jobItemInput.value = value;
                if (!confirmed) sayJobItem(failed+(note ? ' '+note : ''),answer.status === 409 ? 'warn' : 'error');
                else sayJobItem((value === '' ? 'Saved: this NPC has no Job Item of its own now.' : 'Saved: '+value+' is this NPC\'s Job Item. A miner or farmer brings it back from its next paid shift.')
                    +(note ? ' '+note : ''),note && note !== keptNote ? 'warn' : 'done');
            }
            jobItemButton.addEventListener('click',saveJobItem);
            jobItemInput.addEventListener('keydown',event => { if (event.key === 'Enter') { event.preventDefault(); saveJobItem(); } });
            // Rules > Auto Actions: one PATCH .../settings/bgl.auto_actions {present:true, value, expected: the override
            // revision last read}, by the same path as Letters and Hourly Tracking (Save held, never repeated, Save base
            // reconciled for that key). Off is stored as false. The roster carries no Auto Actions field, so it is not read again.
            const autoExpected = () => autoActs ? {present:autoActs.override.present,value:autoActs.override.valid ? autoActs.override.value : null} : null;
            const autoWords = () => !autoActs ? '' : (autoActs.effective.value ? 'On' : 'Off')+(autoActs.override.present ? (autoActs.override.valid ? ' · set for this NPC.' : ' · stored value ignored.') : ' · not set for this NPC (built-in default).');
            const savedAuto = value => value
                ? 'Saved: Auto Actions is On for this NPC. Control, Economy and Schedule are unchanged.'
                : 'Saved: Auto Actions is Off for this NPC. No new autonomous actions will be proposed; nothing already under way was cancelled.';
            async function toggleAuto() {
                if (!autoToggle || autoToggle.hasAttribute('aria-disabled') || autoSaving || tracking || ruling || enrolling || enrollReading || reading || busy || !autoActs) return;
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base,BGL_AUTO_ACTIONS_KEY,'Auto Actions');
                if (blocked) { sayAuto(blocked,'error'); return; }
                const value = autoActs.effective.value !== true;
                const body = {present:true,value,expected:autoActs.override.revision};
                autoSaving = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                sayAuto(value ? 'Turning Auto Actions On for this NPC…' : 'Turning Auto Actions Off for this NPC…','busy');
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+BGL_AUTO_ACTIONS_KEY,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const confirmed = ruleConfirmed(answer,BGL_AUTO_ACTIONS_KEY,value);
                if (confirmed) {
                    ++enrollReads; autoActs = confirmed;
                    const read = enrollmentOf(answer.data); if (read) { enrollment = read; autoEnroll = autoEnrollOf(answer.data); }
                    takeLetters(answer.data); takeHourly(answer.data); takeEncounters(answer.data); takeHome(answer.data);
                } else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : ruleFailure(answer,value,BGL_AUTO_ACTIONS_KEY,autoActs,autoWords,'Auto Actions');
                const note = await reconcile(base,autoExpected(),BGL_AUTO_ACTIONS_KEY);
                if (note === null || !form.isConnected) return;
                autoSaving = busy = false; controlsFor(); enrollChanged();
                if (!confirmed) sayAuto(failed+(note ? ' '+note : ''),answer.status === 409 ? 'warn' : 'error');
                else sayAuto(savedAuto(value)+(note ? ' '+note : ''),note && note !== keptNote ? 'warn' : 'done');
            }
            // Rules > an encounter consent: one PATCH .../settings/{its key} {present:true, value, expected: the override
            // revision last read}, by the same path as Auto Actions (Save held, never repeated, Save base reconciled for that
            // key). Off is stored as false. The roster carries no encounter field, so it is not read again.
            const encounterExpected = rule => rule.read ? {present:rule.read.override.present,value:rule.read.override.valid ? rule.read.override.value : null} : null;
            const encounterWords = rule => !rule.read ? '' : (rule.read.effective.value ? 'On' : 'Off')+(rule.read.override.present ? (rule.read.override.valid ? ' · set for this NPC.' : ' · stored value ignored.') : ' · not set for this NPC (built-in default).');
            const savedEncounter = (rule,value) => 'Saved: '+rule.title+' is '+(value ? 'On' : 'Off')+' for this NPC.'+(value ? ' No encounter was started.' : '');
            async function toggleEncounter(rule) {
                if (!rule.toggle || rule.toggle.hasAttribute('aria-disabled') || encounterSaving() || autoSaving || tracking || ruling || enrolling || enrollReading || reading || busy || !rule.read) return;
                const base = metadataHost ? metadataHost.base() : {editable:false};
                const blocked = enrollBlocked(base,rule.key,rule.title);
                if (blocked) { sayEncounter(rule,blocked,'error'); return; }
                const value = rule.read.effective.value !== true;
                const body = {present:true,value,expected:rule.read.override.revision};
                rule.saving = busy = true; ++enrollWrites; controlsFor(); enrollChanged();
                sayEncounter(rule,'Turning '+rule.title+' '+(value ? 'On' : 'Off')+' for this NPC…','busy');
                const answer = await post('/npc/'+encodeURIComponent(characterId)+'/settings/'+rule.key,'',body,BGL_ENROLL_WAIT_MS,'PATCH',editBase);
                if (!form.isConnected) return;
                const confirmed = ruleConfirmed(answer,rule.key,value);
                if (confirmed) {
                    ++enrollReads;
                    const read = enrollmentOf(answer.data); if (read) { enrollment = read; autoEnroll = autoEnrollOf(answer.data); }
                    takeLetters(answer.data); takeHourly(answer.data); takeAuto(answer.data); takeEncounters(answer.data); takeHome(answer.data);
                    rule.read = confirmed;
                } else { await readEnrollment(); if (!form.isConnected) return; }
                const failed = confirmed ? '' : ruleFailure(answer,value,rule.key,rule.read,() => encounterWords(rule),rule.title);
                const note = await reconcile(base,encounterExpected(rule),rule.key);
                if (note === null || !form.isConnected) return;
                rule.saving = busy = false; controlsFor(); enrollChanged();
                if (!confirmed) sayEncounter(rule,failed+(note ? ' '+note : ''),answer.status === 409 ? 'warn' : 'error');
                else sayEncounter(rule,savedEncounter(rule,value)+(note ? ' '+note : ''),note && note !== keptNote ? 'warn' : 'done');
            }
            const readAndSay = async (retry = false) => {
                const ok = await readEnrollment();
                if (!form.isConnected) return;
                let note = '';
                const key = staleBase?.key || BGL_ENROLL_KEY;
                const encounter = encounterRules.find(rule => rule.key === key) || null;
                const modeRule = modeRules.find(rule => rule.key === key) || null;
                let expected;
                if (encounter) expected = encounterExpected(encounter);
                else if (modeRule) expected = modeExpected(modeRule);
                else expected = key === BGL_LETTERS_KEY ? lettersExpected() : key === BGL_HOURLY_KEY ? hourlyExpected() : key === BGL_AUTO_ACTIONS_KEY ? autoExpected() : expectedOf();
                if (ok && retry && staleBase) { note = await reconcile(staleBase.base,expected,key); if (note === null) return; }
                if (encounter) {
                    sayEnroll(ok ? enrollmentText() : 'This NPC\'s Background Life setting could not be read. Use Refresh to try again.',ok ? '' : 'error');
                    if (note) sayEncounter(encounter,encounterWords(encounter)+' '+note,note !== keptNote ? 'warn' : '');
                    return;
                }
                if (modeRule) {
                    sayEnroll(ok ? enrollmentText() : 'This NPC\'s Background Life setting could not be read. Use Refresh to try again.',ok ? '' : 'error');
                    if (note) { modeRule.status.textContent = note; modeRule.status.dataset.kind = note !== keptNote ? 'warn' : ''; }
                    return;
                }
                if (key === BGL_LETTERS_KEY || key === BGL_HOURLY_KEY || key === BGL_AUTO_ACTIONS_KEY) {
                    sayEnroll(ok ? enrollmentText() : 'This NPC\'s Background Life setting could not be read. Use Refresh to try again.',ok ? '' : 'error');
                    if (note && key === BGL_LETTERS_KEY) sayRule(lettersWords()+' '+note,note !== keptNote ? 'warn' : '');
                    else if (note && key === BGL_HOURLY_KEY) sayHourly(hourlyWords()+' '+note,note !== keptNote ? 'warn' : '');
                    else if (note) sayAuto(autoWords()+' '+note,note !== keptNote ? 'warn' : '');
                    return;
                }
                sayEnroll(ok ? enrollmentText()+(note ? ' '+note : '') : 'This NPC\'s Background Life setting could not be read. Use Refresh to try again.',ok ? (note && note !== keptNote ? 'warn' : '') : 'error');
            };
            refresh.addEventListener('click',() => {
                if (!reading && !busy) { sayLocation(''); sayLetter(''); sayRule(''); sayHourly(''); sayAuto(''); for (const rule of encounterRules) sayEncounter(rule,''); }
                const again = !enrolling && !enrollReading && !busy;
                load();
                if (again) readAndSay(true);
            });
            // The first showing reads the setting itself too, so a host read from when the editor opened is not the one acted on.
            backgroundLife = {show: () => { if (!loaded) { loaded = true; load(); if (!enrollReading) readAndSay(); } }};
        } else {
            panels.get('background-life').append(make('p',{class:'muted npc-tab-note',text:saved ? 'Background Life is unavailable for this record.' : 'Create the NPC first.'}));
        }

        // History: the donor's Inject Event and Recent Events. Recent Events reads GET /npc-history/{playthrough_id}/{character_id}
        // for the active playthrough or one chosen by its exact UUID, 25 at a time, only once the tab is first shown.
        // Inject Event appears when the history page advertises write support. Older servers keep the tab read-only.
        // Inject sends one POST .../events
        // {text, recipient_ids}: the other NPCs only, as the owner comes from the path, so at most 11 (12 in all).
        // Remove sends one DELETE .../events/{event_id}, offered only on editor.event rows (which carry recipient_count);
        // it takes this NPC off the note and the server deletes the row when nobody is left. Both carry X-Chim-Request
        // npc-history-event. A write is never repeated on its own: an unclear outcome is said, and the list is read again.
        let recentHistory = null;
        {
            const panel = panels.get('history');
            const apiBase = shell?.dataset.apiBase;
            const eventLog = uiLink({section:'roleplay',tab:'events'},'All Events In This Save');
            const bglHistory = characterId ? uiLink({section:'roleplay',tab:'backgroundlife',bgl_tab:'history',character:String(characterId)},'Background Life History') : null;
            const inject = make('section',{class:'npc-tab-section','aria-labelledby':'npc-history-inject-title','data-npc-history-inject':''},
                sectionHead('npc-history-inject-title','Add Event','Add roleplay context directly to this NPC, even while they are outside the current scene.'));
            const recent = make('section',{class:'npc-tab-section','aria-labelledby':'npc-history-recent-title'},
                sectionHead('npc-history-recent-title','Recent Events','The latest context events recorded for this NPC, newest first.'));
            panel.append(inject,recent);
            const links = eventLog || bglHistory ? make('ul',{class:'npc-tab-links'},eventLog ? make('li',{},eventLog) : null,bglHistory ? make('li',{},bglHistory) : null) : null;
            if (!characterId || typeof apiBase !== 'string') {
                inject.append(make('p',{class:'npc-unavailable-note',text:characterId ? 'Adding events is off in this editor.' : 'Create the NPC first.'}));
                recent.append(make('p',{class:'npc-unavailable-note',text:characterId ? 'Recent Events are unavailable in this editor.' : 'Create the NPC first.'}),links);
            } else {
                const PAGE = 25, TEXT_MAX = 2000, EVENT_MAX = 4000, RECIPIENTS_MAX = 12, FIND_PAGE = 10, EDITOR_EVENT = 'editor.event';
                const ownerName = typeof saved.canonical_name === 'string' && saved.canonical_name.trim() ? saved.canonical_name.trim() : 'NPC #'+characterId;
                const uuid = value => typeof value === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
                const scopeText = make('span',{class:'npc-history-scope',text:'Save: not chosen'});
                const idInput = make('input',{id:'npc-history-playthrough',autocomplete:'off',spellcheck:'false',placeholder:'Save ID','aria-describedby':'npc-history-playthrough-help'});
                const showButton = make('button',{type:'button',class:'secondary',text:'Show'});
                const activeButton = make('button',{type:'button',class:'secondary',text:'Use Active Save'});
                const refresh = make('button',{type:'button',class:'secondary',text:'Refresh'});
                const previous = make('button',{type:'button',class:'secondary',text:'Newer',disabled:true});
                const next = make('button',{type:'button',class:'secondary',text:'Older',disabled:true});
                const range = make('span',{class:'muted'});
                const status = make('p',{class:'npc-history-status',role:'status','aria-live':'polite','data-history-status':''});
                const list = make('ol',{class:'npc-history-list','aria-labelledby':'npc-history-recent-title',tabindex:'-1'});
                recent.append(
                    make('div',{class:'npc-history-scope-line'},scopeText,
                        make('details',{class:'npc-history-choose'},make('summary',{text:'Switch Save'}),
                            make('label',{for:'npc-history-playthrough',text:'Save ID'}),idInput,
                            make('p',{class:'muted',id:'npc-history-playthrough-help',text:'The exact ID of a save.'}),
                            make('div',{class:'npc-history-buttons'},showButton,activeButton))),
                    make('div',{class:'npc-history-pages'},refresh,previous,range,next),
                    status,list,links);

                // Inject Event: the donor's recipient chips (this NPC pinned), "Also include another NPC" over the NPC catalog
                // (GET /npc?q=, 10 a page), the event text and an explicit Inject Event. Shown only once writes are confirmed.
                const injectNote = make('p',{class:'npc-unavailable-note','data-history-inject-note':'',text:'Choose a save under Recent Events first.'});
                const chips = make('ul',{class:'npc-history-recipients','aria-label':'Recipients of the event','data-history-recipients':''});
                const findInput = make('input',{type:'search',id:'npc-history-recipient-search',autocomplete:'off',spellcheck:'false',placeholder:'Search NPCs by name',
                    'aria-describedby':'npc-history-recipient-help','aria-controls':'npc-history-recipient-results','data-history-recipient-search':''});
                const findHelp = make('p',{class:'muted npc-history-help',id:'npc-history-recipient-help'});
                const results = make('ul',{class:'npc-history-results',id:'npc-history-recipient-results','aria-label':'Matching NPCs',hidden:true,'data-history-search-results':''});
                const findPrevious = make('button',{type:'button',class:'secondary',text:'Previous','data-history-find-previous':''});
                const findNext = make('button',{type:'button',class:'secondary',text:'Next','data-history-find-next':''});
                const findRange = make('span',{class:'muted',role:'status','aria-live':'polite','data-history-find-range':''});
                const findPages = make('div',{class:'npc-history-find-pages',hidden:true},findPrevious,findRange,findNext);
                const eventText = make('textarea',{id:'npc-history-event-text',rows:'3',maxlength:String(EVENT_MAX),placeholder:'A gave B a sweetroll.',
                    'aria-describedby':'npc-history-event-help','data-history-event-text':''});
                const injectButton = make('button',{type:'button',class:'btn-save npc-history-inject-button',text:'Add Event','data-history-inject':''});
                const injectStatus = make('p',{class:'npc-history-status',role:'status','aria-live':'polite','data-history-inject-status':''});
                const injectScope = make('p',{class:'muted npc-history-help','data-history-inject-scope':''});
                const injectBox = make('div',{class:'npc-history-inject',hidden:true,'data-history-inject-form':''},
                    chips,
                    make('label',{class:'npc-history-label',for:'npc-history-recipient-search',text:'Also include another NPC'}),findInput,findHelp,results,findPages,
                    make('label',{class:'npc-history-label',for:'npc-history-event-text',text:'Event'}),eventText,
                    make('p',{class:'muted npc-history-help',id:'npc-history-event-help',text:'Up to '+EVENT_MAX.toLocaleString('en-US')+' characters. Every NPC listed above gets the same event.'}),
                    injectScope,
                    make('div',{class:'npc-history-inject-actions'},injectStatus,injectButton));
                inject.append(injectNote,injectBox);

                // scope: the verified playthrough shown; generation drops a late answer for another read.
                let scope = null, offset = 0, total = 0, reading = false, generation = 0, started = false;
                // writable: whether the server takes injected events (null until checked); from the current history page.
                let pageFailed = false, writable = mode === 'view' ? false : null, writing = false, unclearInject = null;
                const recipients = new Map([[characterId,ownerName]]);
                const live = token => form.isConnected && token === generation;
                const say = (text,kind = '') => { status.textContent = text; status.dataset.kind = kind; };
                const injectSay = (text,kind = '') => { injectStatus.textContent = text; injectStatus.dataset.kind = kind; };
                const shortScope = () => scope ? saveChip(scope) : '';
                const controls = () => {
                    for (const control of [showButton,activeButton]) control.disabled = reading;
                    refresh.disabled = reading || scope === null;
                    previous.disabled = reading || scope === null || offset === 0;
                    next.disabled = reading || scope === null || offset + PAGE >= total;
                    injectButton.setAttribute('aria-disabled',String(writing));
                    for (const button of list.querySelectorAll('[data-history-remove]')) button.setAttribute('aria-disabled',String(writing));
                };
                const injectView = () => {
                    const open = scope !== null && writable === true;
                    injectBox.hidden = !open; injectNote.hidden = open;
                    if (!open) injectNote.textContent = mode === 'view' ? 'View only: open Edit NPC to add an event.'
                        : scope === null ? 'Choose a save under Recent Events first.'
                        : writable === false ? 'Not available here: this server lists this NPC\'s events but has no request to add one.'
                        : pageFailed ? 'Recent Events could not be read. Use Refresh to check whether you can add events.' : 'Waiting for Recent Events to load.';
                    injectScope.textContent = scope ? 'Adds to: '+shortScope()+'.' : '';
                    injectScope.title = scope ? scope.playthrough_id : '';
                };
                const get = async path => {
                    const response = await fetch(apiBase+path,{cache:'no-store',headers:{Accept:'application/json'}});
                    const data = await response.json().catch(() => null);
                    if (!response.ok) throw new Error(data?.error === 'not_found' ? 'not found' : typeof data?.error === 'string' ? data.error : 'HTTP '+response.status);
                    if (!data || typeof data !== 'object') throw new Error('no readable answer');
                    return data;
                };
                // One write; answers {status, data} or {unclear: true} when no answer came back in time.
                const send = async (method,path,body) => {
                    const init = {method,cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-Chim-Request':'npc-history-event'},signal:AbortSignal.timeout(30000)};
                    if (body !== undefined) init.body = JSON.stringify(body);
                    try {
                        const response = await fetch(apiBase+path,init);
                        const data = await response.json().catch(() => null);
                        return {status:response.status,data:data && typeof data === 'object' ? data : null};
                    } catch { return {unclear:true}; }
                };
                const unclear = answer => answer.unclear === true || answer.status >= 500;
                const refusal = answer => {
                    const error = answer.data?.error;
                    if (error === 'invalid_origin') return 'This server takes this change only from its own pages.';
                    if (answer.status === 403) return 'This server refused the request.';
                    if (error === 'no_game_time') return 'This save has no game time yet, so the event has no moment to go at. Play a little and try again.';
                    if (error === 'referenced') return 'A diary, memory or other saved record still points at this event, so it cannot be deleted.';
                    if (answer.status === 404 || error === 'not_found') return 'The save or an NPC was not found.';
                    if (answer.status === 405) return 'This server does not take this request.';
                    return typeof error === 'string' && error ? error : 'The request was refused (HTTP '+answer.status+').';
                };
                // recipient_count: on editor.event rows only, the NPCs the note names (1 to 12).
                const isCount = value => Number.isSafeInteger(value) && value >= 1 && value <= RECIPIENTS_MAX;
                const isEvent = item => Boolean(item) && typeof item === 'object' && (Number.isSafeInteger(item.id) || typeof item.id === 'string')
                    && typeof item.event_type === 'string' && (item.text === null || typeof item.text === 'string')
                    && [item.gamets,item.gametm,item.recorded_at].every(part => part === null || typeof part === 'string' || Number.isFinite(part))
                    && (item.event_type === EDITOR_EVENT ? isCount(item.recipient_count) : item.recipient_count === undefined);
                const bounded = text => [...text].length > TEXT_MAX ? [...text].slice(0,TEXT_MAX).join('')+'…' : text;
                // Only a server with the events leaf lists editor.event rows, so the row itself offers Remove.
                const removable = item => writable === true && item.event_type === EDITOR_EVENT && isCount(item.recipient_count) && Number.isSafeInteger(item.id) && item.id > 0;
                // The event type reads as words ("ambient_dialogue" as "Ambient dialogue"); the raw type stays in the tooltip.
                const typeWords = type => { const words = String(type).replace(/[_.]+/g,' ').trim(); return words ? words.charAt(0).toUpperCase()+words.slice(1) : 'Event'; };
                // Recorded times show in the viewer's zone; the stored value stays in the tooltip.
                const localTime = shownDateTime;
                const render = items => {
                    list.replaceChildren(...items.map(item => {
                        // The raw game time is an internal counter, so the row shows the local time and keeps game time in the tooltip.
                        const when = item.recorded_at !== null ? localTime(item.recorded_at) : '';
                        const others = item.event_type === EDITOR_EVENT ? item.recipient_count-1 : 0;
                        const remove = removable(item) ? make('button',{type:'button',class:'secondary npc-history-remove','data-history-remove':String(item.id),
                            'aria-label':'Remove this event from '+ownerName+'\'s history',text:'Remove'}) : null;
                        remove?.addEventListener('click',() => removeEvent(item));
                        return make('li',{class:'npc-history-item','data-history-event':String(item.id)},
                            make('div',{class:'npc-history-meta'},make('span',{class:'npc-history-type',title:String(item.event_type ?? ''),text:item.event_type === EDITOR_EVENT ? 'Added event' : bounded(typeWords(item.event_type ?? ''))}),
                                when ? make('span',{text:when,title:[item.recorded_at,item.gamets !== null ? 'game time '+item.gamets : null,item.gametm !== null ? 'order '+item.gametm : null].filter(Boolean).join(' · ')}) : null,remove),
                            item.text === null ? make('p',{class:'muted npc-history-text',text:'(No presentation text for this event.)'}) : make('p',{class:'npc-history-text',text:bounded(item.text)}),
                            others > 0 ? make('p',{class:'muted npc-history-shared',text:'Also in the history of '+others+(others === 1 ? ' other NPC.' : ' other NPCs.')}) : null);
                    }));
                    controls();
                };
                // note: what a finished write said; it leads the status line after the read.
                const load = async (requested,note = '',noteKind = '') => {
                    if (!form.isConnected || scope === null) return;
                    const token = ++generation, playthroughId = scope.playthrough_id;
                    reading = true; controls(); list.setAttribute('aria-busy','true'); say(note ? note+' Reading the list again…' : 'Loading recent events…',noteKind);
                    try {
                        const answer = await get('/npc-history/'+encodeURIComponent(playthroughId)+'/'+characterId+'?'+new URLSearchParams({limit:String(PAGE),offset:String(requested)}));
                        if (!live(token)) return;
                        if (answer.playthrough_id !== playthroughId || answer.character_id !== characterId || !Array.isArray(answer.items)
                            || !Number.isSafeInteger(answer.total) || answer.total < 0 || answer.limit !== PAGE || answer.offset !== requested
                            || answer.items.length > PAGE || !answer.items.every(isEvent)) throw new Error('the answer was for another NPC or page, or incomplete');
                        pageFailed = false; writable = mode !== 'view' && answer.capabilities?.inject === true && answer.capabilities?.remove === true;
                        injectView();
                        if (answer.total > 0 && requested >= answer.total) { reading = false; load(Math.floor((answer.total-1)/PAGE)*PAGE,note,noteKind); return; }
                        offset = requested; total = answer.total;
                        render(answer.items);
                        range.textContent = total ? (offset+1)+'–'+(offset+answer.items.length)+' of '+total : '';
                        say([note,total ? '' : 'No recent events are recorded for this NPC in this save.'].filter(Boolean).join(' '),noteKind);
                    } catch (error) {
                        if (!live(token)) return;
                        pageFailed = true; injectView();
                        say([note,'Recent events could not be loaded ('+error.message+'). The list shown is kept; use Refresh to try again.'].filter(Boolean).join(' '),'error');
                    } finally { if (live(token)) { reading = false; list.removeAttribute('aria-busy'); controls(); } }
                };
                const show = (item,label) => {
                    pageFailed = false;
                    if (mode !== 'view') writable = null;
                    scope = item; offset = 0; total = 0; list.replaceChildren(); range.textContent = '';
                    scopeText.textContent = 'Save: '+saveChip(item); scopeText.title = label+' · Save ID '+item.playthrough_id;
                    idInput.value = item.playthrough_id;
                    injectView();
                    load(0);
                };
                const useActive = async () => {
                    const token = ++generation;
                    reading = true; controls(); say('Reading the active save…');
                    try {
                        const answer = await get('/playthrough?limit=1&filter[active]=true');
                        if (!live(token)) return;
                        const first = Array.isArray(answer.items) ? answer.items[0] : undefined;
                        reading = false;
                        if (first === undefined) { scope = null; injectView(); list.replaceChildren(); range.textContent = ''; scopeText.textContent = 'Save: not chosen'; say('No active save. Enter a save\'s ID under Switch Save.'); return; }
                        if (!uuid(first.playthrough_id) || first.active !== true) throw new Error('the active save could not be verified');
                        show(first,'Active save');
                    } catch (error) {
                        if (live(token)) say('The active save could not be read ('+error.message+'). Enter a save ID instead.','error');
                    } finally { if (live(token)) { reading = false; controls(); } }
                };
                const useChosen = async () => {
                    const chosen = idInput.value.trim().toLowerCase();
                    if (!uuid(chosen)) { say('Enter the exact ID of a save.','error'); idInput.focus(); return; }
                    const token = ++generation;
                    reading = true; controls(); say('Reading the chosen save…');
                    try {
                        const answer = await get('/playthrough/'+encodeURIComponent(chosen));
                        if (!live(token)) return;
                        if (answer.item?.playthrough_id !== chosen || typeof answer.item.active !== 'boolean') throw new Error('it could not be verified');
                        reading = false;
                        show(answer.item,answer.item.active ? 'Active save' : 'Save');
                    } catch (error) {
                        if (live(token)) { say('That save could not be opened ('+error.message+'). The list shown is kept.','error'); idInput.focus(); }
                    } finally { if (live(token)) { reading = false; controls(); } }
                };

                // Recipients: this NPC first and pinned; others are added from the catalog, up to 12 in all.
                const drawRecipients = () => {
                    chips.replaceChildren(...[...recipients].map(([id,name]) => {
                        const chip = make('li',{class:'npc-history-chip','data-recipient':String(id)},make('span',{class:'npc-history-chip-name',text:name}));
                        if (id === characterId) chip.append(make('span',{class:'visually-hidden',text:' (this NPC, always included)'}));
                        else {
                            const drop = make('button',{type:'button',class:'npc-history-chip-remove','aria-label':'Remove '+name,text:'×'});
                            drop.addEventListener('click',() => { recipients.delete(id); drawRecipients(); findInput.focus(); });
                            chip.append(drop);
                        }
                        return chip;
                    }));
                    const full = recipients.size >= RECIPIENTS_MAX;
                    findInput.disabled = full;
                    findHelp.textContent = full ? recipients.size+' NPCs chosen: the most one event can have. Remove one to add another.'
                        : recipients.size+' chosen (up to '+RECIPIENTS_MAX+'). Type at least 2 letters of a name.';
                    if (full) closeResults();
                    else for (const button of results.querySelectorAll('[data-history-pick]')) {
                        const added = recipients.has(Number(button.dataset.historyPick));
                        button.setAttribute('aria-disabled',String(added)); button.querySelector('.npc-history-added').hidden = !added;
                    }
                };
                let find = {query:'',offset:0,total:0}, findToken = 0, findTimer = null;
                const closeResults = () => { ++findToken; clearTimeout(findTimer); results.hidden = true; results.replaceChildren(); findPages.hidden = true; findRange.textContent = ''; };
                const search = async (query,start) => {
                    const token = ++findToken;
                    find = {query,offset:start,total:find.total};
                    findRange.textContent = 'Searching…'; findPages.hidden = false; findPrevious.disabled = true; findNext.disabled = true;
                    try {
                        const answer = await get('/npc?'+new URLSearchParams({q:query,limit:String(FIND_PAGE),offset:String(start)}));
                        if (!form.isConnected || token !== findToken) return;
                        const items = Array.isArray(answer.items) ? answer.items.filter(npc => Number.isSafeInteger(npc?.character_id) && npc.character_id > 0
                            && typeof npc.canonical_name === 'string').slice(0,FIND_PAGE) : [];
                        find.total = Number.isSafeInteger(answer.total) && answer.total >= 0 ? answer.total : items.length;
                        results.replaceChildren(...items.map(npc => {
                            const name = npc.canonical_name.trim() || 'NPC #'+npc.character_id, added = recipients.has(npc.character_id);
                            const button = make('button',{type:'button',class:'npc-history-result','data-history-pick':String(npc.character_id),'aria-disabled':String(added)},
                                make('span',{text:name}),make('span',{class:'muted',text:' #'+npc.character_id}),make('span',{class:'npc-history-added',hidden:!added,text:' · added'}));
                            button.addEventListener('click',() => {
                                if (button.getAttribute('aria-disabled') === 'true') return;
                                if (recipients.size >= RECIPIENTS_MAX) { drawRecipients(); return; }
                                recipients.set(npc.character_id,name);
                                findInput.value = ''; closeResults(); drawRecipients();
                                if (!findInput.disabled) findInput.focus(); else eventText.focus();
                            });
                            return make('li',{},button);
                        }));
                        results.hidden = items.length === 0;
                        findRange.textContent = items.length ? (start+1)+'–'+(start+items.length)+' of '+find.total : 'No NPCs match "'+query+'".';
                        findPrevious.disabled = start === 0;
                        findNext.disabled = start + items.length >= find.total;
                        findPrevious.hidden = findNext.hidden = start === 0 && find.total <= FIND_PAGE;
                    } catch (error) {
                        if (!form.isConnected || token !== findToken) return;
                        results.hidden = true; results.replaceChildren();
                        findRange.textContent = 'NPCs could not be listed ('+error.message+'). Search again to retry.';
                        findPrevious.disabled = true; findNext.disabled = true;
                    }
                };
                const searchNow = () => {
                    clearTimeout(findTimer);
                    const query = findInput.value.trim();
                    if (findInput.disabled || [...query].length < 2) { closeResults(); return; }
                    search(query,0);
                };
                findInput.addEventListener('input',() => { clearTimeout(findTimer); findTimer = setTimeout(searchNow,250); });
                findInput.addEventListener('keydown',event => {
                    if (event.key === 'Enter') { event.preventDefault(); searchNow(); }
                    else if (event.key === 'Escape' && !results.hidden) { event.preventDefault(); event.stopPropagation(); closeResults(); }
                    else if (event.key === 'ArrowDown' && !results.hidden) { event.preventDefault(); results.querySelector('button')?.focus(); }
                });
                results.addEventListener('keydown',event => {
                    const buttons = [...results.querySelectorAll('button')], at = buttons.indexOf(document.activeElement);
                    if (at < 0) return;
                    if (event.key === 'ArrowDown') { event.preventDefault(); buttons[Math.min(at+1,buttons.length-1)].focus(); }
                    else if (event.key === 'ArrowUp') { event.preventDefault(); (at === 0 ? findInput : buttons[at-1]).focus(); }
                    else if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeResults(); findInput.focus(); }
                });
                findPrevious.addEventListener('click',() => search(find.query,Math.max(0,find.offset-FIND_PAGE)));
                findNext.addEventListener('click',() => search(find.query,find.offset+FIND_PAGE));

                // Inject Event: one POST for the playthrough shown. An unclear outcome keeps the text and asks before the
                // same event is sent again, since it may already be in the history.
                const injectEvent = async () => {
                    if (writing) { injectSay('A history change is already being sent. Wait for its answer.'); return; }
                    if (scope === null || writable !== true) { injectView(); return; }
                    const text = eventText.value.trim(), ids = [...recipients.keys()];
                    if (!text) { injectSay('Enter an event before adding it.','error'); eventText.focus(); return; }
                    if ([...text].length > EVENT_MAX) { injectSay('An event can be up to '+EVENT_MAX+' characters.','error'); eventText.focus(); return; }
                    if (ids[0] !== characterId || ids.length > RECIPIENTS_MAX) { injectSay('Choose at most '+RECIPIENTS_MAX+' NPCs, this NPC included.','error'); return; }
                    const target = scope, playthroughId = target.playthrough_id, key = JSON.stringify([playthroughId,text,ids]);
                    if (unclearInject === key && !window.confirm('The last Add Event of this same event got no clear answer, so it may already be in this NPC\'s history. Inject it again?')) {
                        injectSay('Not sent again. Check Recent Events first.'); return;
                    }
                    writing = true; controls(); injectButton.setAttribute('aria-busy','true');
                    injectSay('Adding the event for '+ids.length+(ids.length === 1 ? ' NPC…' : ' NPCs…'));
                    const answer = await send('POST','/npc-history/'+encodeURIComponent(playthroughId)+'/'+characterId+'/events',{text,recipient_ids:ids.slice(1)});
                    if (!form.isConnected) return;
                    writing = false; injectButton.removeAttribute('aria-busy'); controls();
                    const here = scope?.playthrough_id === playthroughId;
                    const where = here ? '' : ' It went to '+saveChip(target)+', not the save shown now.';
                    if (answer.status >= 200 && answer.status < 300) {
                        unclearInject = null;
                        if (eventText.value.trim() === text) eventText.value = '';
                        const named = Array.isArray(answer.data?.recipients) && answer.data.recipients.length ? answer.data.recipients.length : ids.length;
                        injectSay('Event added for '+named+(named === 1 ? ' NPC.' : ' NPCs.')+where,'ok');
                        if (here) load(offset,offset > 0 ? 'Event added; it is the newest, so it is on the first page (Newer).' : 'Event added.','ok');
                    } else if (unclear(answer)) {
                        unclearInject = key;
                        injectSay('No clear answer from the server, so it is not known whether the event was added. Your text is kept; check Recent Events before adding it again.'+where,'error');
                        if (here) load(offset);
                    } else {
                        if (answer.status === 405) { writable = false; injectView(); }
                        injectSay(refusal(answer)+' Nothing was added. Your text is kept.'+where,'error');
                    }
                };
                injectButton.addEventListener('click',() => { if (injectButton.getAttribute('aria-disabled') === 'true') injectSay('A history change is already being sent. Wait for its answer.'); else injectEvent(); });

                // Remove: only an editor.event row, after a confirm that says who keeps it. One DELETE; the list is read again.
                const removeEvent = async item => {
                    if (writing) { say('A history change is already being sent. Wait for its answer.'); return; }
                    if (scope === null || !removable(item)) return;
                    const others = item.recipient_count-1;
                    const question = others > 0 ? 'Remove this event from '+ownerName+'\'s history? '+others+(others === 1 ? ' other NPC keeps it.' : ' other NPCs keep it.')
                        : 'Delete this event? Only '+ownerName+' has it, so it is deleted.';
                    if (!window.confirm(question)) return;
                    const playthroughId = scope.playthrough_id;
                    writing = true; controls(); say('Removing the event…');
                    const answer = await send('DELETE','/npc-history/'+encodeURIComponent(playthroughId)+'/'+characterId+'/events/'+item.id);
                    if (!form.isConnected) return;
                    writing = false; controls();
                    if (list.contains(document.activeElement) || document.activeElement === document.body) list.focus({preventScroll:true});
                    if (scope?.playthrough_id !== playthroughId) {
                        const prior = 'the previous save';
                        if (answer.status >= 200 && answer.status < 300) say('Event removed from '+prior+'.','ok');
                        else if (unclear(answer)) say('Could not confirm removal from '+prior+'.','error');
                        else say(refusal(answer)+' Nothing was removed from '+prior+'.','error');
                        return;
                    }
                    const left = answer.data?.remaining;
                    if (answer.status >= 200 && answer.status < 300) load(offset,answer.data?.removed === 'event' ? 'Event deleted: '+ownerName+' was the last NPC on it.'
                        : 'Event removed from '+ownerName+'\'s history.'+(Number.isSafeInteger(left) && left > 0 ? ' '+left+(left === 1 ? ' other NPC keeps it.' : ' other NPCs keep it.') : ''),'ok');
                    else if (answer.status === 404) load(offset,'That event is no longer an editor note in '+ownerName+'\'s history. Nothing was changed.');
                    else if (unclear(answer)) load(offset,'No clear answer from the server, so it is not known whether the event was removed.','error');
                    else say(refusal(answer)+' Nothing was removed.','error');
                };

                showButton.addEventListener('click',useChosen);
                idInput.addEventListener('keydown',event => { if (event.key === 'Enter') { event.preventDefault(); useChosen(); } });
                activeButton.addEventListener('click',useActive);
                refresh.addEventListener('click',() => load(offset));
                previous.addEventListener('click',() => load(Math.max(0,offset-PAGE)));
                next.addEventListener('click',() => load(offset+PAGE));
                drawRecipients();
                injectView();
                controls();
                recentHistory = {show: () => { if (!started) { started = true; useActive(); } }};
            }
        }

        // Donor General pairs Gender | Race and Base | Ref ID. Here gender, race and the reference come from the in-game
        // actor the server registered to this NPC (GET /npc-actor?filter[character_id]=), shown as stored. They are not form
        // controls: nothing here is submitted, drafted or written, and the editable Base description never picks an actor.
        // With several registered actors none is chosen; each is listed. Read when General is first shown.
        let actorRows = null;
        const baseCell = panels.get('general').querySelector(':scope > [data-npc-field="base"]');
        if (baseCell) {
            const ACTOR_LIMIT = 20;
            const apiBase = shell?.dataset.apiBase;
            const fact = (key,title) => {
                const value = make('dd',{class:'npc-actor-value','data-npc-actor-value':key});
                const cell = make('div',{class:'npc-field-cell npc-actor-cell','data-npc-actor-field':key},
                    make('dl',{class:'npc-actor-fact'},make('dt',{text:title}),value));
                return {cell,value};
            };
            const facts = {gender:fact('gender','Gender'),race:fact('race','Race'),refid:fact('refid','Ref ID')};
            const actorNote = make('div',{class:'npc-actor-note','data-npc-actor-note':''});
            const actorStatus = make('p',{class:'muted npc-field-note',role:'status',tabindex:'-1','data-npc-actor-status':''});
            actorNote.append(actorStatus);
            baseCell.before(facts.gender.cell,facts.race.cell);
            baseCell.after(facts.refid.cell,actorNote);
            // A value the actor row does not have, or a state rather than a value, is shown dimmed.
            const dim = text => ({text,dim:true});
            const stored = value => typeof value === 'string' && value.trim() !== '' ? {text:value,dim:false} : dim('Not recorded');
            const all = text => ({gender:dim(text),race:dim(text),refid:dim(text)});
            const where = actor => actor.plugin === '' ? actor.refid+' · runtime actor' : actor.refid+' · '+actor.plugin;
            const show = (values,kind,text,extra = null) => {
                for (const [key,{value}] of Object.entries(facts)) {
                    const shown = typeof values[key] === 'string' ? {text:values[key],dim:false} : values[key];
                    value.textContent = shown.text; value.classList.toggle('is-empty',shown.dim);
                }
                actorNote.dataset.kind = kind;
                actorStatus.textContent = text;
                // The status line stays in place, so focus on it survives a redraw.
                for (const child of [...actorNote.children]) if (child !== actorStatus) child.remove();
                if (extra) actorNote.append(extra);
            };
            const OWNER = 'Read from the game; Save does not change these.';
            let state = 'idle', controller = null, token = 0;
            const load = async () => {
                if (!page.isConnected || !form.isConnected) return;
                const mine = ++token, record = saved;
                controller?.abort(); controller = new AbortController();
                const timer = setTimeout(() => controller.abort(),10000), signal = controller.signal;
                state = 'loading';
                show(all('Loading…'),'loading','Reading this NPC\'s registered actor…');
                let response = null, result = null;
                try {
                    response = await fetch(apiBase+'/npc-actor?'+new URLSearchParams({'filter[character_id]':String(characterId),limit:String(ACTOR_LIMIT)}),{cache:'no-store',headers:{Accept:'application/json'},signal});
                    result = await response.json();
                } catch { result = null; }
                finally { clearTimeout(timer); }
                // A closed, redrawn or reloaded editor, a record replaced by another NPC, or a newer read drops the answer.
                if (mine !== token || !page.isConnected || !form.isConnected || saved?.character_id !== record?.character_id) return;
                const items = result?.items;
                // Only rows of this NPC are trusted; any other answer is an error, never a partial guess.
                const valid = Boolean(response?.ok) && Array.isArray(items) && Number.isSafeInteger(result.total) && result.total >= items.length
                    && items.length === Math.min(result.total,ACTOR_LIMIT)
                    && items.every(actor => actor && typeof actor === 'object' && actor.character_id === characterId
                        && typeof actor.refid === 'string' && actor.refid !== '' && typeof actor.plugin === 'string');
                if (!valid) {
                    state = 'error';
                    const retry = make('button',{type:'button',class:'secondary npc-actor-retry','data-npc-actor-retry':'',text:'Try again'});
                    // The button is replaced while reading, so focus waits on the announced status line.
                    retry.addEventListener('click',() => { if (state !== 'error') return; actorStatus.focus(); load(); });
                    const reason = response && !response.ok && typeof result?.error === 'string' ? ' '+result.error.slice(0,300) : '';
                    show(all('Unavailable'),'error','The registered actor could not be read'+(response ? ' (HTTP '+response.status+')' : '')+'.'+reason+' Nothing was changed.',retry);
                    return;
                }
                state = 'done';
                if (result.total === 0) {
                    show({gender:dim('Not recorded'),race:dim('Not recorded'),refid:dim('Not registered')},'none','Recorded when the game first meets this NPC.');
                } else if (result.total === 1) {
                    const [actor] = items;
                    show({gender:stored(actor.gender),race:stored(actor.race),refid:where(actor)},'one',OWNER);
                } else {
                    const list = make('ul',{class:'npc-actor-list','data-npc-actor-list':'','aria-label':'Registered actors'},
                        ...items.map(actor => make('li',{text:where(actor)+' — Gender: '+stored(actor.gender).text+' · Race: '+stored(actor.race).text})));
                    if (result.total > items.length) list.append(make('li',{text:'and '+(result.total-items.length)+' more'}));
                    show(all('Several ('+result.total+')'),'several',result.total+' in-game actors are registered to this NPC, so none is shown as its own. '+OWNER,list);
                }
            };
            if (mode === 'create' || !saved) {
                show({gender:dim('Not recorded'),race:dim('Not recorded'),refid:dim('Not registered')},'none','Recorded when the game first meets this NPC.');
            } else if (characterId === null || typeof apiBase !== 'string') {
                show(all('Unavailable'),'error','The registered actor cannot be read in this editor. '+OWNER);
            } else {
                show(all('Loading…'),'loading','');
                actorRows = {show: () => { if (state === 'idle') load(); }};
            }
        }

        // Info, after Emote Moods and before the raw stored data: the donor's folded Skills, Current Equipment, Character
        // Stats and Inventory (npc_master.php), read-only. Recent Middle Term Memory is drawn here too but sits in
        // History, after Recent Events: it reads GET /playthrough/{uuid}/memory-digests/{character_id} for
        // the verified active playthrough and this exact NPC, and shows only the latest digest (digestVersions order, even
        // when blank); the NPC record's own copy is never used.
        // The four folds show the saved record's extended_data.state (equipment, condition, activity) and
        // extended_data.inventory as stored, including skill readings from direct dialogue.
        let recollectionsMemory = null, renderInfoData = null;
        {
            const panel = panels.get('info');
            const emote = controls.get('emote_moods');
            const emoteAnchor = emote?.group === 'info' ? (panel.querySelector(':scope > #npc-field-note-emote_moods') || emote.control.closest('label')) : null;
            const rawAnchor = panel.querySelector(':scope > [data-npc-metadata-fold]')
                || ['metadata','extended_data','plugins_data'].map(key => controls.get(key)).find(found => found?.group === 'info')?.control.closest('label')
                || panel.querySelector(':scope > .npc-info-facts');
            const box = make('div',{class:'npc-info-stored','data-npc-info-stored':''});
            if (emoteAnchor?.parentElement === panel) emoteAnchor.after(box);
            else if (rawAnchor?.parentElement === panel) rawAnchor.before(box);
            else panel.append(box);
            const TEXT_MAX = 4000, ROWS_MAX = 200;
            const clip = text => [...text].length > TEXT_MAX ? [...text].slice(0,TEXT_MAX).join('')+'…' : text;
            const plainObject = value => Boolean(value) && typeof value === 'object' && !Array.isArray(value);
            const shownText = value => typeof value === 'string' && value.trim() !== '' ? clip(value.trim()) : Number.isFinite(value) ? String(value) : null;
            const titleCase = key => key.replace(/_/g,' ').replace(/^./,first => first.toUpperCase());

            // Recent Middle Term Memory sits in History, after Recent Events; the donor showed it as middle_term_latest
            // (npc_master.php fieldSections.relationships). In edit mode the latest digest gets the donor's textarea with
            // its own Save memory, apart from the NPC Save: one PATCH to the same URL with X-Chim-Request npc-middle-term-edit
            // and {expected_gamets, expected_text, text}, expected_* being that digest exactly as read. A 200 answers the scope
            // and digests like GET and confirms the edit only when the digest under the sent key holds exactly the sent text.
            // 409 is stale: the stored memory is read again and the draft kept until the user chooses. 404 means the playthrough
            // or NPC is gone: the draft stays read-only and copyable until the user discards it. Other 4xx refusals with a JSON
            // error wrote nothing. Any other answer (5xx, none, unreadable) is unknown: Save memory and the NPC Save are held,
            // nothing is resent, until Check memory reads the digests again. A draft or unsettled save also counts as unsaved
            // for the NPC Save, Close, Escape, leaving the page, Generate biography and Profile Versions.
            // The same textarea and Save memory also create and clear, like the donor's push into an empty list: with no
            // digest stored, Save memory sends POST {text} (stored under key 0); a stored latest emptied and saved asks first,
            // then sends DELETE {expected_gamets, expected_text}, which removes only that latest digest so the older one, if
            // any, becomes the latest. Both answer like GET and follow the same stale, gone and unknown rules.
            // A stored latest whose raw text is exactly empty has no edit to save, so its own Clear blank entry asks the same
            // question and sends the same DELETE with expected_text ''.
            const memoryEditable = mode === 'edit';
            const memoryRefresh = make('button',{type:'button',class:'secondary npc-mtm-refresh','data-npc-mtm-refresh':'',text:'Refresh',hidden:true});
            const memoryStatus = make('p',{class:'npc-mtm-status',role:'status','aria-live':'polite','data-npc-mtm-status':''});
            const memoryNotice = make('div',{class:'npc-mtm-notice',role:'group','aria-labelledby':'npc-mtm-notice-text','data-npc-mtm-notice':'',hidden:true});
            const memoryBody = make('div',{class:'npc-mtm-body','data-npc-mtm-body':''});
            const memorySection = make('section',{class:'npc-tab-section npc-mtm','aria-labelledby':'npc-mtm-title','data-npc-mtm':''},
                sectionHead('npc-mtm-title','Recollections',memoryEditable ? '' : 'Read-only here.',memoryRefresh),
                memoryStatus,memoryNotice,memoryBody);
            // A saved NPC keeps it in the History group outside the record form. A new NPC shows it in History; an Item NPC
            // keeps it in its hidden Sentiments tab, where it is never shown or read.
            const memoryHost = extras.get('history');
            if (memoryHost) memoryHost.append(memorySection); else panels.get(itemNpc ? 'sentiments' : 'history').append(memorySection);
            // The raw Extended data field (Info) also lists middle_term_memory, as read when this NPC was opened. That key is
            // managed here, apart from the NPC Save. The field itself is left exactly as read (nothing is merged into it on
            // the client): a note names the key as managed separately, and says the copy is out of date once a memory save
            // from this editor is known to be stored.
            const extendedField = controls.get('extended_data')?.control;
            let extendedNote = null;
            const noteExtended = (text,kind = '') => {
                if (!extendedField?.closest('label')) return;
                if (!extendedNote) {
                    extendedNote = make('p',{id:'npc-field-note-extended_data',class:'muted npc-field-note npc-extended-memory-note','data-npc-extended-memory-note':''});
                    extendedField.closest('label').after(extendedNote);
                    extendedField.setAttribute('aria-describedby',[extendedField.getAttribute('aria-describedby'),extendedNote.id].filter(Boolean).join(' '));
                }
                extendedNote.textContent = text;
                if (kind) { extendedNote.dataset.kind = kind; extendedNote.setAttribute('role','status'); }
            };
            if (plainObject(stored) && Object.hasOwn(stored,'middle_term_memory'))
                noteExtended('middle_term_memory is managed separately: edit the latest summary in History › Recollections. Here it shows as read when this NPC was opened. The other keys are edited here as usual.');
            const memoryStoredHere = () => noteExtended('Recollections changed in History after this NPC was opened, so middle_term_memory in this field is out of date. It is managed separately; reload the NPC to see it as stored. The other keys are edited here as usual.','stale');
            const apiBase = shell?.dataset.apiBase;
            const sayMemory = (text,kind = '') => { memoryStatus.textContent = text; memoryStatus.dataset.kind = kind; };
            if (!characterId || typeof apiBase !== 'string') {
                sayMemory(saved ? 'Recollections are unavailable in this editor.' : 'Create the NPC first.');
            } else {
                const uuid = value => typeof value === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
                // A stored key exactly as the server's digestVersions keeps it: 1 to 19 digits, leading zeros allowed, at most
                // 9223372036854775807. Keys are never parsed as numbers, so "05" and "5" stay two keys.
                const gamets = value => typeof value === 'string' && /^[0-9]{1,19}$/.test(value) && (value.length < 19 || value <= '9223372036854775807');
                // digestVersions order: shorter keys first, then equal-length keys as strings (for equal-length digit strings
                // that is numeric order). Array.prototype.sort is stable, so a tie keeps the server's delivered order.
                const byKey = (left,right) => left.gamets.length - right.gamets.length || (left.gamets < right.gamets ? -1 : left.gamets > right.gamets ? 1 : 0);
                // Textareas hold CR LF and lone CR as LF, so display and draft comparisons use LF; the raw stored text is kept
                // for expected_text, and a save is confirmed only by the exact text sent.
                const lines = text => text.replace(/\r\n?/g,'\n');
                // The active save read with the last digest, so the scope line can show its name.
                let memorySave = null;
                const digestPath = playthroughId => '/playthrough/'+encodeURIComponent(playthroughId)+'/memory-digests/'+encodeURIComponent(String(characterId));
                let reading = false, started = false, token = 0;
                // The editor of the digest shown: {playthroughId, base: {gamets, text}, draft, save, phase, op, sent}. base.gamets
                // is null when nothing is stored, so Save memory creates. phase ready; saving: a write is out; unknown: no clear
                // answer, sent is the witness; stale: the server holds another memory; gone: the playthrough or NPC is no longer
                // there. op is the write last sent: replace (PATCH), create (POST) or clear (DELETE). Null when nothing can be edited.
                let memo = null;
                const OPS = {
                    replace: {saving:'Saving memory…',unknown:'Save outcome unknown',word:'save',noun:'edit',failed:'Your edit was not saved'},
                    create: {saving:'Creating memory…',unknown:'Create outcome unknown',word:'create',noun:'new memory',failed:'Your new memory was not created'},
                    clear: {saving:'Clearing memory…',unknown:'Clear outcome unknown',word:'clear',noun:'clear',failed:'The latest memory was not cleared'},
                };
                const opOf = () => OPS[memo?.op] || OPS.replace;
                // What Save memory would send for the current draft: create with nothing stored, clear for an emptied stored
                // latest (blank after line ends are set aside), else replace.
                const intent = () => memo.base.gamets === null ? 'create' : memo.draft.value.trim() === '' ? 'clear' : 'replace';
                const live = (mine,record) => mine === token && page.isConnected && form.isConnected && saved?.character_id === record?.character_id;
                const get = async path => {
                    const response = await fetch(apiBase+path,{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout(10000)});
                    const data = await response.json().catch(() => null);
                    if (!response.ok) throw Object.assign(new Error(typeof data?.error === 'string' ? data.error : 'HTTP '+response.status),{status:response.status});
                    if (!plainObject(data)) throw new Error('no readable answer');
                    return data;
                };
                // An answer for exactly this playthrough and NPC: every digest with a valid key and string text in digestVersions
                // order, and the latest of them, or null. As in replaceLatestDigest the latest is the last key even when its
                // text is blank or only whitespace, so a blank latest is shown and can be edited. A key listed twice is not an
                // answer the server gives, so the whole answer is unreadable then.
                const scoped = (answer,playthroughId) => {
                    if (!plainObject(answer) || answer.playthrough_id !== playthroughId || answer.character_id !== String(characterId) || !Array.isArray(answer.digests)) return null;
                    const all = answer.digests.filter(item => plainObject(item) && gamets(item.gamets) && typeof item.text === 'string')
                        .map(item => ({gamets:item.gamets,text:item.text})).sort(byKey);
                    if (new Set(all.map(item => item.gamets)).size !== all.length) return null;
                    return {playthroughId,all,latest:all.length ? all[all.length-1] : null};
                };
                // The one digest stored under exactly this key, or null (none, or more than one).
                const atKey = (view,key) => { const found = view.all.filter(item => item.gamets === key); return found.length === 1 ? found[0] : null; };
                const reason = error => error?.name === 'TimeoutError' ? 'no answer in time' : error?.name === 'AbortError' || error instanceof TypeError ? 'the connection failed' : String(error?.message || 'no readable answer');
                const changedDraft = () => lines(memo.draft.value) !== lines(memo.base.text);
                const dirty = () => Boolean(memo) && (memo.phase !== 'ready' || changedDraft());
                // Editor-level predicates: unsaved (a draft, or a save not known to be stored) and held (a PATCH out or unknown).
                memoryDirty = () => form.isConnected && dirty();
                memoryHeld = () => form.isConnected && (memo?.phase === 'saving' || memo?.phase === 'unknown');
                memoryPhase = () => form.isConnected ? memo?.phase ?? null : null;
                const busy = (on,...buttons) => { for (const button of buttons) { if (on) button.setAttribute('aria-disabled','true'); else button.removeAttribute('aria-disabled'); } };
                const held = button => button.getAttribute('aria-disabled') === 'true';
                const noticeButton = (text,attr,run,primary = false) => {
                    const button = make('button',{type:'button',class:primary ? 'npc-mtm-primary' : 'secondary',[attr]:'',text});
                    button.addEventListener('click',() => { if (!held(button)) run(); });
                    return button;
                };
                const notice = (kind,text,quote,...buttons) => {
                    if (!kind) { memoryNotice.hidden = true; memoryNotice.replaceChildren(); delete memoryNotice.dataset.kind; return; }
                    memoryNotice.dataset.kind = kind;
                    memoryNotice.replaceChildren(...[make('p',{id:'npc-mtm-notice-text',text}),
                        quote,make('div',{class:'npc-mtm-actions'},...buttons)].filter(Boolean));
                    memoryNotice.hidden = false;
                };
                // Async answers move focus only while it is still with this memory, or was dropped on the page body when a focused
                // button was removed; focus the user moved elsewhere on purpose is left alone.
                const ownsFocus = () => { const active = document.activeElement; return !active || active === document.body || memorySection.contains(active); };
                // focus() does not scroll an element that is only partly hidden under the sticky editor heading (or the dialog bar),
                // which happens at narrow widths where the heading is tall and a removed question shifts the memory up. This scrolls
                // the nearest scroller just enough to bring the focused element's top clear of them.
                const clearOfHead = el => {
                    if (!el?.isConnected || document.activeElement !== el) return;
                    const top = el.getBoundingClientRect().top;
                    const cover = Math.max(0,...[...document.querySelectorAll('.npc-editor-dialog-bar, .page-heading.npc-editor-heading')]
                        .map(head => head.getBoundingClientRect()).filter(box => box.height > 0 && box.top <= top).map(box => box.bottom));
                    if (top >= cover + 4) return;
                    for (let box = el.parentElement; box; box = box.parentElement) {
                        if (/(auto|scroll)/.test(getComputedStyle(box).overflowY) && box.scrollHeight > box.clientHeight) { box.scrollTop -= cover + 8 - top; return; }
                    }
                    window.scrollBy(0,top - cover - 8);
                };
                const focusClear = el => { if (!el?.isConnected) return; el.focus(); clearOfHead(el); };
                const focusNotice = () => { if (ownsFocus()) focusClear(memoryNotice.querySelector('button')); };
                // Save memory, the draft lock and the dirty marker follow the phase; buttons stay focusable (aria-disabled).
                // Every change is announced on the form, so the NPC Save hold and the tab marker follow it.
                const syncMemo = () => {
                    if (memo) {
                        const {draft,save,discard,state} = memo, changed = changedDraft(), ready = memo.phase === 'ready';
                        draft.readOnly = !ready || reading;
                        // A blank draft creates nothing; an emptied stored latest can be saved, which asks to clear it.
                        const next = intent();
                        busy(!ready || reading || !changed || (next === 'create' && draft.value.trim() === ''),save);
                        busy(!ready || reading || !changed,discard);
                        if (memo.clearBlank) { memo.clearBlank.hidden = changed; busy(!ready || reading,memo.clearBlank); }
                        save.textContent = memo.phase === 'saving' ? 'Saving…' : 'Save Memory';
                        state.textContent = {saving:opOf().saving,unknown:opOf().unknown,stale:reading ? 'Reading the stored memory…' : 'Not saved: the memory changed',gone:'Not saved'}[memo.phase]
                            || (!changed ? '' : next === 'create' ? 'Unsaved new memory' : next === 'clear' ? 'Unsaved: Save Memory clears the latest memory' : 'Unsaved memory edit');
                        state.dataset.kind = memo.phase === 'ready' ? (changed ? 'dirty' : '') : memo.phase;
                    }
                    if (form.isConnected) form.dispatchEvent(new CustomEvent('chim-npc-memory-change'));
                };
                // Draws the latest digest; in edit mode it gets the editor, optionally keeping a draft.
                const render = (view,{draft:keep = null,focus = false} = {}) => {
                    memo = null;
                    const record = saved;
                    const scope = make('p',{class:'npc-mtm-scope',title:view.playthroughId,text:'Save: '+saveChip(memorySave?.playthrough_id === view.playthroughId ? memorySave : {playthrough_id:view.playthroughId,active:true})});
                    const digestsLink = uiLink({section:'roleplay',tab:'memory',playthrough:view.playthroughId,known_by:String(characterId),view:'digests',npc:typeof record?.canonical_name === 'string' ? record.canonical_name.slice(0,200) : ''},'Open every stored version in Memories');
                    const {latest,all} = view;
                    if (!latest && !memoryEditable) {
                        memoryBody.replaceChildren(scope,make('p',{class:'npc-mtm-empty','data-npc-mtm-empty':'',text:'No recollections yet.'}));
                        syncMemo();
                        return;
                    }
                    // With nothing stored, the same textarea writes the first memory; the empty line names it.
                    const meta = latest ? make('p',{id:'npc-mtm-meta',class:'npc-mtm-meta','data-npc-mtm-meta':'',text:'Covers to game time '+latest.gamets+(all.length > 1 ? ' · latest of '+all.length+' stored versions' : '')+(latest.text.trim() === '' ? ' · this version is blank' : '')})
                        : make('p',{id:'npc-mtm-meta',class:'npc-mtm-empty','data-npc-mtm-empty':'',text:'No recollections yet.'});
                    if (!memoryEditable) {
                        memoryBody.replaceChildren(scope,meta,
                            latest.text.trim() === '' ? make('p',{class:'npc-mtm-empty','data-npc-mtm-blank':'',text:'The latest stored version is blank.'})
                                : make('blockquote',{class:'npc-mtm-text','data-npc-mtm-text':'',text:clip(lines(latest.text))}),
                            make('p',{class:'npc-mtm-hint',text:'Written by the Recollections worker. That it is stored does not show a prompt used it.'}),
                            digestsLink ? make('p',{class:'npc-mtm-link'},digestsLink) : null);
                        syncMemo();
                        return;
                    }
                    const draft = make('textarea',{id:'npc-mtm-draft',class:'npc-mtm-draft','data-npc-mtm-draft':'',rows:'5',spellcheck:'true',
                        placeholder:latest ? 'The latest stored version is blank.' : 'Write the first summary of this NPC\'s recollections here.','aria-labelledby':'npc-mtm-title npc-mtm-meta','aria-describedby':'npc-mtm-hint'});
                    // The textarea shows LF line ends; base keeps the raw stored text for expected_text.
                    draft.value = keep ?? (latest ? lines(latest.text) : '');
                    const save = make('button',{type:'button',class:'npc-mtm-primary btn-save','data-npc-mtm-save':'',text:'Save Memory'});
                    const discard = make('button',{type:'button',class:'secondary','data-npc-mtm-discard':'',text:'Discard changes'});
                    const state = make('span',{class:'npc-mtm-state','data-npc-mtm-state':''});
                    // An exactly empty stored latest has no edit to save, so clearing it is its own explicit action (asks first).
                    const clearBlank = latest && latest.text === '' ? make('button',{type:'button',class:'secondary','data-npc-mtm-clear-blank':'',text:'Clear Blank Entry'}) : null;
                    memo = {playthroughId:view.playthroughId,base:latest ? {gamets:latest.gamets,text:latest.text} : {gamets:null,text:''},older:all.length > 1 ? all[all.length-2] : null,
                        draft,save,discard,clearBlank,state,phase:'ready',op:null,sent:null,lost:null};
                    // Typing answers an open Refresh or Clear question: the draft it asked about has changed.
                    draft.addEventListener('input',() => { if (memo?.draft === draft) { if (['refresh','clear'].includes(memoryNotice.dataset.kind)) notice(null); syncMemo(); } });
                    save.addEventListener('click',() => {
                        if (memo?.save !== save) return;
                        if (!held(save)) { if (intent() === 'clear') askClear(save); else saveMemory(); return; }
                        if (memo.phase !== 'ready' || reading) return;
                        sayMemory(!changedDraft() ? 'No changes to save.'+(clearBlank ? ' To remove this blank entry, choose Clear Blank Entry.' : '') : 'Write the memory first. There is nothing to create from a blank draft.',!changedDraft() ? '' : 'error');
                    });
                    discard.addEventListener('click',() => {
                        if (memo?.discard !== discard || held(discard)) return;
                        draft.value = lines(memo.base.text); notice(null); syncMemo(); sayMemory('Changes discarded.'); focusClear(draft);
                    });
                    clearBlank?.addEventListener('click',() => { if (memo?.clearBlank === clearBlank && !held(clearBlank)) askClear(clearBlank); });
                    // The donor's hint, then the one difference: this memory has its own Save.
                    memoryBody.replaceChildren(...[scope,meta,draft,
                        make('p',{id:'npc-mtm-hint',class:'npc-mtm-hint',text:latest
                            ? 'Manual edits save to the latest version of this NPC\'s recollections. Future auto-generated summaries continue appending after your edit. '
                        +(clearBlank ? 'This latest entry is blank: write to fill it, or choose Clear Blank Entry to remove only it.' : 'To clear only this latest entry, empty the text and choose Save Memory.')
                        +' The editor\'s Save does not include it.'
                            : 'Write a summary and choose Save Memory to create the first version of this NPC\'s recollections. Later summaries are added after it. The editor\'s Save does not include it.'}),
                        make('div',{class:'npc-mtm-actions'},...[save,discard,clearBlank,state].filter(Boolean)),
                        digestsLink && latest ? make('p',{class:'npc-mtm-link'},digestsLink) : null].filter(Boolean));
                    syncMemo();
                    if (focus) focusClear(draft);
                };
                const load = async () => {
                    if (reading || !page.isConnected || !form.isConnected) return;
                    const mine = ++token, record = saved;
                    // Refresh stays focusable while reading (aria-disabled), so keyboard focus is not dropped to the page.
                    reading = true; memoryRefresh.setAttribute('aria-disabled','true'); memoryBody.setAttribute('aria-busy','true');
                    notice(null); syncMemo();
                    sayMemory('Reading the active save…');
                    // No editing unless this read succeeds: the old editor goes before anything is read.
                    const clear = () => { memo = null; memoryBody.replaceChildren(); syncMemo(); };
                    try {
                        const active = await get('/playthrough?limit=1&filter[active]=true');
                        if (!live(mine,record)) return;
                        const first = Array.isArray(active.items) ? active.items[0] : undefined;
                        if (first === undefined) {
                            clear();
                            sayMemory('No active save. Recollections are stored on the loaded save\'s NPC record, so they are shown only while a save is active.');
                            return;
                        }
                        if (!plainObject(first) || first.active !== true || !uuid(first.playthrough_id)) throw new Error('the active save could not be verified');
                        const playthroughId = first.playthrough_id;
                        memorySave = first;
                        sayMemory('Reading the latest recollections…');
                        let answer;
                        try { answer = await get(digestPath(playthroughId)); }
                        catch (error) {
                            if (error.status !== 404) throw error;
                            if (!live(mine,record)) return;
                            clear();
                            sayMemory('The save changed or the NPC is no longer available. Refresh to check again.');
                            return;
                        }
                        if (!live(mine,record)) return;
                        const view = scoped(answer,playthroughId);
                        if (!view) throw new Error('the answer was for another save or NPC');
                        render(view);
                        sayMemory('');
                    } catch (error) {
                        if (!live(mine,record)) return;
                        clear();
                        sayMemory('Recollections could not be read ('+reason(error)+'). Nothing was changed; use Refresh to try again.','error');
                    } finally {
                        if (mine === token) { reading = false; memoryRefresh.removeAttribute('aria-disabled'); memoryRefresh.hidden = false; memoryBody.removeAttribute('aria-busy'); syncMemo(); }
                    }
                };

                // Discards a draft that can no longer be saved or checked, only on the user's explicit choice.
                const stop = () => {
                    if (!memo || reading || memo.phase === 'saving' || memo.phase === 'ready') return;
                    notice(null); memo = null; memoryBody.replaceChildren(); syncMemo();
                    sayMemory('Your draft was discarded. The save changed or this NPC is no longer available; use Refresh to check again.');
                    memoryRefresh.focus();
                };
                // 404 while saving, checking or reading a newer memory: the playthrough or NPC is gone. The phase is kept (an
                // unknown save stays held) and the draft stays read-only, so it can still be selected and copied.
                const unavailable = why => {
                    const phase = memo.phase, said = why ? ' ('+why+')' : '', op = opOf();
                    const lead = phase === 'unknown' ? 'The save changed or this NPC is no longer available'+said+', so the memory '+op.word+' cannot be checked: its outcome stays unknown and Save is held.'
                        : phase === 'stale' ? 'The save changed or this NPC is no longer available'+said+', so the stored memory cannot be read again. '+op.failed+'.'
                        : 'Nothing was saved: the save changed or this NPC is no longer available'+said+'.';
                    memo.lost = () => {
                        notice('gone',lead+' Your draft is kept below; copy it if you need it before you discard it.',null,
                            phase === 'unknown' ? noticeButton('Check again','data-npc-mtm-check',() => checkMemory(),true)
                                : phase === 'stale' ? noticeButton('Read again','data-npc-mtm-reread',() => readStale(memo.why),true) : null,
                            noticeButton(phase === 'unknown' ? 'Stop checking and discard my draft' : 'Discard my draft','data-npc-mtm-stop',() => stop()));
                        focusNotice();
                    };
                    syncMemo();
                    memo.lost();
                    sayMemory(phase === 'unknown' ? 'Memory '+op.word+' outcome unknown: the memory is no longer available.' : op.failed+': the memory is no longer available.','error');
                };
                // Unknown outcome: the write may or may not be stored. Save memory stays held; only Check memory settles it.
                const unknown = why => {
                    memo.phase = 'unknown'; memo.lost = null; syncMemo();
                    const word = opOf().word;
                    notice('unknown','Memory '+word+' outcome unknown ('+why+'). Save Memory and the NPC Save are held so the '+opOf().noun+' is not sent twice. Check Memory reads the stored memory again; your draft is kept.',null,
                        noticeButton('Check Memory','data-npc-mtm-check',() => checkMemory(),true));
                    sayMemory('Memory '+word+' outcome unknown.','error');
                    focusNotice();
                };
                // Stale: the stored memory is no longer the one edited. The draft stays until the user picks a side.
                const stale = (view,why) => {
                    memo.phase = 'stale'; memo.why = why; memo.lost = null; syncMemo();
                    const draftText = memo.draft.value, blank = draftText.trim() === '', failed = opOf().failed;
                    if (!view) {
                        notice('stale',why+' The stored memory could not be read again, so '+failed.charAt(0).toLowerCase()+failed.slice(1)+'. Your draft is kept.',null,
                            noticeButton('Read again','data-npc-mtm-reread',() => readStale(why),true));
                        sayMemory('The stored memory could not be read.','error');
                        focusNotice();
                        return;
                    }
                    // Nothing is stored now: an emptied draft has nothing left to clear; a written one can become the first memory.
                    if (!view.latest) {
                        notice('stale',why+' No recollections are stored now. '+failed+(blank ? '; there is nothing left to clear.' : '. Keep my draft to create it as a new memory, or show the empty memory.'),null,
                            blank ? null : noticeButton('Keep my draft','data-npc-mtm-keep-draft',() => {
                                notice(null); render(view,{draft:draftText,focus:true});
                                sayMemory('Your draft is kept as a new memory. Choose Save Memory to create it.');
                            }),
                            noticeButton('Show stored memory','data-npc-mtm-use-stored',() => { notice(null); render(view,{focus:true}); sayMemory(blank ? 'No recollections are stored.' : 'Your draft was discarded.'); }));
                        sayMemory(failed+'.','error');
                        focusNotice();
                        return;
                    }
                    // The same key with other text was changed elsewhere; a later key means a newer memory is now the latest. A
                    // create that met a stored memory names it as stored meanwhile.
                    const stored = view.latest, sameKey = memo.base.gamets !== null && stored.gamets === memo.base.gamets;
                    notice('stale',why+(sameKey ? ' The memory covering to game time '+stored.gamets+' was changed elsewhere; its stored text is below.'
                        : memo.base.gamets === null ? ' A memory covering to game time '+stored.gamets+' is now stored; its text is below. Only the latest memory can be edited.'
                        : ' A newer memory, covering to game time '+stored.gamets+', is now the latest; its text is below. Only the latest memory can be edited.')
                        +' '+failed+'; choose which text to keep.',
                        stored.text.trim() === '' ? make('p',{class:'npc-mtm-empty npc-mtm-newer','data-npc-mtm-newer':'',text:'The stored version is blank.'})
                            : make('blockquote',{class:'npc-mtm-text npc-mtm-newer','data-npc-mtm-newer':'',text:clip(lines(stored.text))}),
                        noticeButton('Use the stored memory','data-npc-mtm-use-stored',() => { notice(null); render(view,{focus:true}); sayMemory('Your draft was discarded; the stored memory is shown.'); }),
                        noticeButton('Keep my draft','data-npc-mtm-keep-draft',() => {
                            notice(null); render(view,{draft:draftText,focus:true});
                            sayMemory(lines(draftText) === lines(stored.text) ? 'The stored memory already matches your draft.'+(stored.text === '' ? ' To remove this blank entry, choose Clear Blank Entry.' : '')
                                : blank ? 'Your empty draft now targets the stored memory (game time '+stored.gamets+'). Choose Save Memory to clear it.'
                                : sameKey ? 'Your draft now edits the stored memory read just now. Choose Save Memory to store it.'
                                : 'Your draft now edits the newer memory (game time '+stored.gamets+'). Choose Save Memory to store it.');
                        }));
                    sayMemory(failed+': the memory changed.','error');
                    focusNotice();
                };
                const readStale = async why => {
                    if (!memo || memo.phase !== 'stale' || reading) return;
                    const record = saved, mine = token, current = memo;
                    reading = true; busy(true,memoryRefresh,...memoryNotice.querySelectorAll('button')); memoryBody.setAttribute('aria-busy','true'); syncMemo();
                    sayMemory('Reading the stored memory again…');
                    let view = null, failure = null;
                    try { view = scoped(await get(digestPath(current.playthroughId)),current.playthroughId); }
                    catch (error) { failure = error; view = null; }
                    finally { reading = false; busy(false,memoryRefresh,...memoryNotice.querySelectorAll('button')); memoryBody.removeAttribute('aria-busy'); }
                    if (!live(mine,record) || memo !== current) return;
                    if (failure?.status === 404) { current.why = why; unavailable(failure.message); return; }
                    stale(view,why);
                };
                // The older entry a clear would reveal, as last read, for the question and the answer.
                const olderLine = older => older ? 'The older memory covering to game time '+older.gamets+' becomes the latest.' : 'No older memory is stored, so the memory will be empty.';
                // An emptied stored latest is cleared only after an explicit choice; Cancel keeps the empty draft.
                // The question replaces the focused opener's neighbourhood, so Confirm returns focus to the opener (Save memory or
                // Clear blank entry, both kept and held while the clear is out) and Cancel to the textarea, or to Clear blank entry.
                const askClear = opener => {
                    if (!memo || memo.phase !== 'ready' || reading || intent() !== 'clear') return;
                    const current = memo;
                    // Emptied stored text, or the exactly empty stored entry itself (raw '' with an untouched draft).
                    const clearable = () => changedDraft() || (current.base.text === '' && current.draft.value === '');
                    if (!clearable()) return;
                    const still = () => memo === current && current.phase === 'ready' && !reading && intent() === 'clear' && clearable();
                    const back = () => (opener && opener === current.clearBlank && opener.isConnected ? opener : current.draft);
                    notice('clear','Clear the latest version of these recollections (game time '+current.base.gamets+')? Only this entry is removed. '+olderLine(current.older),
                        current.older ? (current.older.text.trim() === '' ? make('p',{class:'npc-mtm-empty npc-mtm-newer','data-npc-mtm-older':'',text:'The older version is blank.'})
                            : make('blockquote',{class:'npc-mtm-text npc-mtm-newer','data-npc-mtm-older':'',text:clip(lines(current.older.text))})) : null,
                        noticeButton('Clear latest memory','data-npc-mtm-confirm-clear',() => { if (still()) { const target = opener?.isConnected ? opener : current.draft; target.focus(); notice(null); clearOfHead(target); saveMemory(true); } },true),
                        noticeButton('Cancel','data-npc-mtm-cancel-clear',() => { const target = back(); target.focus(); notice(null); clearOfHead(target); sayMemory(changedDraft() ? 'Nothing was cleared. Your empty draft is kept.' : 'Nothing was cleared. The blank entry is kept.'); }));
                    sayMemory('');
                    focusClear(memoryNotice.querySelector('[data-npc-mtm-cancel-clear]'));
                };
                // The latest after a clear, named older only when its key sorts before the cleared key; a newer one written meanwhile
                // is named neutrally, never as the older entry.
                const clearedLine = (view,key) => !view.latest ? 'No recollections are stored now.'
                    : byKey(view.latest,{gamets:key}) < 0 ? 'The older memory covering to game time '+view.latest.gamets+' is now the latest.'
                    : 'The stored memory changed meanwhile: the memory covering to game time '+view.latest.gamets+' is now the latest.';
                const saveMemory = async (explicit = false) => {
                    if (!memo || memo.phase !== 'ready' || reading) return;
                    const current = memo, record = saved, mine = token, text = current.draft.value, op = intent();
                    // Unchanged once line ends are set aside, or a blank new memory: nothing is sent. expected_text is the raw
                    // stored text; the sent text is the textarea's, whose line ends are already LF.
                    if ((!changedDraft() && !(explicit && op === 'clear' && current.base.text === '' && text === '')) || (op === 'create' && text.trim() === '')) return;
                    const method = {replace:'PATCH',create:'POST',clear:'DELETE'}[op];
                    const body = op === 'create' ? {text} : op === 'clear' ? {expected_gamets:current.base.gamets,expected_text:current.base.text}
                        : {expected_gamets:current.base.gamets,expected_text:current.base.text,text};
                    current.phase = 'saving'; current.op = op; current.sent = body; notice(null); syncMemo();
                    busy(true,memoryRefresh); memoryBody.setAttribute('aria-busy','true');
                    sayMemory(OPS[op].saving);
                    let response = null, data = null, failure = null;
                    try {
                        response = await fetch(apiBase+digestPath(current.playthroughId),{method,cache:'no-store',
                            headers:{'Content-Type':'application/json',Accept:'application/json','X-Chim-Request':'npc-middle-term-edit'},
                            body:JSON.stringify(body),signal:AbortSignal.timeout(30000)});
                        data = await response.json().catch(() => null);
                    } catch (error) { failure = error; }
                    busy(false,memoryRefresh); memoryBody.removeAttribute('aria-busy');
                    if (!live(mine,record) || memo !== current) return;
                    if (failure) { unknown(reason(failure)); return; }
                    if (response.ok) {
                        const view = scoped(data,current.playthroughId);
                        if (!view) { unknown('the answer could not be read'); return; }
                        // Confirmed only by the exact stored result: a replace or create when its key (the edited one, or 0)
                        // is the latest and holds exactly the text sent; a clear when the edited key is no longer stored.
                        const focused = ownsFocus();
                        if (op === 'clear' ? !atKey(view,body.expected_gamets) : view.latest?.gamets === (op === 'create' ? '0' : body.expected_gamets) && view.latest.text === text) {
                            render(view,{focus:focused});
                            memoryStoredHere();
                            sayMemory(op === 'replace' ? 'Memory saved.' : op === 'create' ? 'Memory created.'
                                : 'Latest memory cleared. '+clearedLine(view,body.expected_gamets),'success');
                            return;
                        }
                        unknown('the server answered, but the stored memory does not show this '+OPS[op].noun);
                        return;
                    }
                    // Only a JSON refusal with its error text from a 4xx wrote nothing; any other answer may have stored the write.
                    const code = response.status, error = typeof data?.error === 'string' ? data.error.trim().slice(0,300) : '';
                    const said = ' ('+error+')';
                    if (code < 400 || code >= 500 || !plainObject(data) || error === '') { unknown('HTTP '+code+(error ? ': '+error : '')); return; }
                    if (code === 409) {
                        current.phase = 'stale'; syncMemo();
                        readStale(op === 'create' ? 'A memory was stored since this was read'+said+'.' : 'This memory changed since it was read'+said+'.');
                        return;
                    }
                    if (code === 404) { current.phase = 'gone'; unavailable(error); return; }
                    current.phase = 'ready'; syncMemo();
                    if (ownsFocus() && !memorySection.contains(document.activeElement)) focusClear(current.draft);
                    sayMemory('Nothing was '+{replace:'saved',create:'created',clear:'cleared'}[op]+': the server refused the '+OPS[op].noun+' (HTTP '+code+': '+error+'). Your draft is kept.','error');
                };
                // Reads the digests the unknown write targeted; the sent body is the witness of what was stored.
                const checkMemory = async () => {
                    if (!memo || memo.phase !== 'unknown' || reading) return;
                    const current = memo, record = saved, mine = token, sent = current.sent;
                    reading = true; busy(true,memoryRefresh,...memoryNotice.querySelectorAll('button')); memoryBody.setAttribute('aria-busy','true');
                    sayMemory('Checking the stored memory…');
                    let view = null, failure = null;
                    try {
                        view = scoped(await get(digestPath(current.playthroughId)),current.playthroughId);
                        if (!view) failure = new Error('the answer was for another save or NPC');
                    } catch (error) { failure = error; }
                    finally { reading = false; busy(false,memoryRefresh,...memoryNotice.querySelectorAll('button')); memoryBody.removeAttribute('aria-busy'); }
                    if (!live(mine,record) || memo !== current) return;
                    if (failure?.status === 404) { unavailable(failure.message); return; }
                    if (failure) {
                        syncMemo();
                        sayMemory('The check failed ('+reason(failure)+'). The outcome is still unknown; Save Memory stays held.','error');
                        return;
                    }
                    // A create is decided by key 0: exactly the sent text stored there is created; nothing stored at all was
                    // not created; anything else is another memory.
                    if (current.op === 'create') {
                        const made = atKey(view,'0');
                        if (made?.text === sent.text) {
                            notice(null); render(view,{focus:ownsFocus()}); memoryStoredHere();
                            sayMemory(view.latest?.gamets === '0' ? 'Checked: your new memory is stored.' : 'Checked: your new memory is stored. A newer memory (game time '+view.latest.gamets+') has been written since; it is shown.','success');
                            return;
                        }
                        if (!view.latest) {
                            notice(null); current.phase = 'ready'; current.lost = null; syncMemo(); if (ownsFocus()) focusClear(current.draft);
                            sayMemory('Checked: your new memory was not created. Your draft is kept; choose Save Memory to send it.');
                            return;
                        }
                        stale(view,'Checked: another memory is stored, not your new one.');
                        return;
                    }
                    // A clear is decided by the edited key: no longer stored is cleared; still the latest with exactly the raw
                    // text edited was not cleared; anything else changed elsewhere.
                    if (current.op === 'clear') {
                        const kept = atKey(view,sent.expected_gamets);
                        if (!kept) {
                            notice(null); render(view,{focus:ownsFocus()}); memoryStoredHere();
                            sayMemory('Checked: the latest memory is cleared. '+clearedLine(view,sent.expected_gamets),'success');
                            return;
                        }
                        if (kept.text === sent.expected_text && view.latest?.gamets === sent.expected_gamets) {
                            notice(null); current.phase = 'ready'; current.lost = null; syncMemo(); if (ownsFocus()) focusClear(current.draft);
                            sayMemory('Checked: the latest memory was not cleared. '+(changedDraft() ? 'Your empty draft is kept; choose Save Memory to clear it.' : 'Choose Clear Blank Entry to clear it.'));
                            return;
                        }
                        stale(view,'Checked: the stored memory is neither cleared nor the version you emptied.');
                        return;
                    }
                    // The digest under the edited key decides, compared raw: exactly the sent text is stored, exactly the raw
                    // text edited (and still the latest) was not stored; anything else changed elsewhere.
                    const stored = atKey(view,sent.expected_gamets);
                    if (stored?.text === sent.text) {
                        notice(null); render(view,{focus:ownsFocus()}); memoryStoredHere();
                        sayMemory(view.latest?.gamets === sent.expected_gamets ? 'Checked: your edit is stored.' : 'Checked: your edit is stored. A newer memory (game time '+view.latest.gamets+') has been written since; it is shown.','success');
                        return;
                    }
                    if (stored?.text === sent.expected_text && view.latest?.gamets === sent.expected_gamets) {
                        notice(null); current.phase = 'ready'; current.lost = null; syncMemo(); if (ownsFocus()) focusClear(current.draft);
                        sayMemory('Checked: your edit was not stored. Your draft is kept; choose Save Memory to send it.');
                        return;
                    }
                    stale(view,'Checked: the stored memory is neither your edit nor the version you edited.');
                };

                memoryRefresh.addEventListener('click',() => {
                    if (held(memoryRefresh) || reading || memo?.phase === 'saving') return;
                    if (memo?.phase === 'unknown') { checkMemory(); return; }
                    // Stale: read the stored memory again; the draft and the choice between them stay.
                    if (memo?.phase === 'stale') { readStale(memo.why || 'This memory changed since it was read.'); return; }
                    // Gone: nothing can be read for this draft; the discard choice is shown again.
                    if (memo?.phase === 'gone') { memo.lost?.(); return; }
                    if (!dirty()) { load(); return; }
                    // An unsaved draft is replaced only after an explicit choice.
                    notice('refresh','Refresh would replace your unsaved change to this memory with the stored one.',null,
                        noticeButton('Keep editing','data-npc-mtm-keep-editing',() => { notice(null); focusClear(memo?.draft); }),
                        noticeButton('Discard and refresh','data-npc-mtm-discard-refresh',() => { notice(null); memo = null; load(); }));
                    sayMemory('');
                    focusNotice();
                });
                sayMemory('Loading…');
                recollectionsMemory = {show: () => { if (!started) { started = true; load(); } }};
            }

            // Skills, Current Equipment, Character Stats and Inventory: donor folds over the saved record's stored data.
            const fold = (key,title,hint) => {
                const count = make('span',{class:'npc-info-count chim-keep-case','data-npc-info-count':key});
                const body = make('div',{class:'npc-info-body'});
                const details = make('details',{class:'npc-info-data','data-npc-info':key},
                    make('summary',{},make('span',{class:'npc-info-title',text:title}),count),
                    make('p',{class:'muted npc-info-hint',text:hint}),body);
                box.append(details);
                return {count,body,details};
            };
            const folds = {
                skills:fold('skills','Skills','In-game skill levels, saved when the player last spoke to this NPC.'),
                equipment:fold('equipment','Current Equipment','What this NPC wore and wielded when the player last spoke to it.'),
                stats:fold('stats','Character Stats','Level, condition and activity saved on this NPC, when present.'),
                inventory:fold('inventory','Inventory','Items this NPC carried when the player last spoke to it, as stored on this server.'),
                spells:fold('spells','Spells','Magic spells this NPC knew when the player last spoke to it.'),
            };
            const empty = text => make('p',{class:'npc-info-empty',text});
            const pairs = rows => make('dl',{class:'npc-info-pairs'},...rows.map(([name,value,meter]) => make('div',{},make('dt',{text:name,'data-npc-info-meter':meter}),make('dd',{text:value}))));
            const set = (key,count,...children) => { folds[key].count.textContent = count; folds[key].body.replaceChildren(...children.filter(Boolean)); };
            renderInfoData = () => {
                const raw = saved?.extended_data;
                let stored = null, broken = false;
                if (typeof raw === 'string' && raw.trim() !== '') { try { stored = JSON.parse(raw); } catch { broken = true; } }
                else if (raw !== null && raw !== undefined && typeof raw !== 'string') stored = raw;
                if (stored !== null && !plainObject(stored)) broken = true;
                const unreadable = broken ? 'The stored Extended data is not a JSON object, so this cannot be shown.' : null;
                const state = !broken && plainObject(stored?.state) ? stored.state : {};
                const none = !saved ? 'A new NPC has no stored data yet.' : null;

                // Skills: state.skills {skill: {base?, current?}}, kept from the last direct player line to this NPC.
                const reading = value => typeof value === 'number' && Number.isFinite(value) ? String(Math.round(value*100)/100) : null;
                const skillRows = (plainObject(state.skills) ? Object.entries(state.skills) : []).filter(([,pair]) => plainObject(pair))
                    .map(([name,pair]) => {
                        const base = reading(pair.base), current = reading(pair.current);
                        const value = current !== null && base !== null && current !== base ? current+' (base '+base+')' : (current ?? base);
                        return [titleCase(name),value];
                    }).filter(([,value]) => value !== null).sort(([left],[right]) => left.localeCompare(right));
                set('skills',skillRows.length ? skillRows.length+' stored' : 'None yet',
                    skillRows.length ? pairs(skillRows.slice(0,ROWS_MAX))
                        : empty(none || unreadable || 'No in-game skills are stored for this NPC yet. They are kept when the player speaks to it.'));

                // Current Equipment: state.equipment.slots {slot: item} and state.equipment.weapons [item].
                const equipment = plainObject(state.equipment) ? state.equipment : {};
                const slotRows = (plainObject(equipment.slots) ? Object.entries(equipment.slots) : []).map(([slot,item]) => [titleCase(slot),shownText(item)]).filter(([,item]) => item !== null);
                const weaponRows = (Array.isArray(equipment.weapons) ? equipment.weapons : []).map(shownText).filter(item => item !== null).map(item => ['Weapon',item]);
                const equipped = [...slotRows,...weaponRows];
                set('equipment',equipped.length ? equipped.length+' stored' : 'None yet',
                    equipped.length ? pairs(equipped.slice(0,ROWS_MAX)) : empty(none || unreadable || 'No equipment is stored for this NPC.'),
                    equipped.length > ROWS_MAX ? empty('and '+(equipped.length-ROWS_MAX)+' more') : null);

                // Character Stats: state.level, state.condition words by name, and state.activity. No scale or numbers are stored.
                const condition = plainObject(state.condition) ? state.condition : {};
                const order = ['health','magicka','stamina'];
                const stats = Object.entries(condition).sort(([left],[right]) => (order.indexOf(left)+1 || 99)-(order.indexOf(right)+1 || 99))
                    .map(([name,value]) => [titleCase(name),shownText(value)]).filter(([,value]) => value !== null).slice(0,ROWS_MAX);
                if (Number.isSafeInteger(state.level) && state.level > 0) stats.unshift(['Level',String(state.level)]);
                const activity = shownText(state.activity);
                if (activity !== null) stats.push(['Activity',activity]);
                set('stats',stats.length ? stats.length+' stored' : 'None yet',
                    stats.length ? pairs(stats) : empty(none || unreadable || 'No character stats are stored for this NPC.'));

                // Spells: state.known_spells {complete, names}, kept from the last direct player line to this NPC.
                const known = plainObject(state.known_spells) ? state.known_spells : {};
                const spellNames = [...new Set((Array.isArray(known.names) ? known.names : []).map(shownText).filter(name => name !== null))]
                    .sort((left,right) => left.localeCompare(right));
                set('spells',spellNames.length ? spellNames.length+' stored' : 'None yet',
                    spellNames.length ? make('ul',{class:'npc-info-list'},...spellNames.slice(0,ROWS_MAX).map(name => make('li',{text:name})))
                        : empty(none || unreadable || 'No spells are stored for this NPC yet. They are kept when the player speaks to it.'),
                    spellNames.length > ROWS_MAX ? empty('and '+(spellNames.length-ROWS_MAX)+' more') : null,
                    known.complete === false ? empty('The game sent only part of this spell list.') : null);

                // Inventory: extended_data.inventory in the actor.inventory.get shape {actor, items, gold, truncated}.
                const inventory = !broken && plainObject(stored?.inventory) ? stored.inventory : null;
                const items = (Array.isArray(inventory?.items) ? inventory.items : []).filter(item => plainObject(item) && shownText(item.name) !== null)
                    .map(item => ({name:shownText(item.name),count:Number.isSafeInteger(item.count) && item.count >= 0 ? item.count : null,equipped:item.equipped === true}))
                    .sort((left,right) => left.name.localeCompare(right.name));
                const gold = Number.isSafeInteger(inventory?.gold) && inventory.gold >= 0 ? inventory.gold : null;
                if (!items.length && gold === null) {
                    set('inventory','None yet',empty(none || unreadable || 'No inventory is stored for this NPC.'));
                    return;
                }
                const owner = shownText(inventory.actor?.name);
                const table = items.length ? make('div',{class:'npc-info-table-wrap'},make('table',{class:'npc-info-table'},
                    make('thead',{},make('tr',{},make('th',{scope:'col',text:'Item'}),make('th',{scope:'col',class:'npc-info-num',text:'Count'}))),
                    make('tbody',{},...items.slice(0,ROWS_MAX).map(item => make('tr',{},
                        make('td',{},item.name,item.equipped ? ' ' : null,item.equipped ? make('span',{class:'npc-info-tag',text:'equipped'}) : null),
                        make('td',{class:'npc-info-num',text:item.count === null ? '—' : '×'+item.count})))))) : null;
                set('inventory',items.length+' unique item'+(items.length === 1 ? '' : 's'),
                    owner ? make('p',{class:'npc-info-scope',text:'Stored for actor '+owner}) : null,
                    table,
                    items.length > ROWS_MAX ? empty('and '+(items.length-ROWS_MAX)+' more') : null,
                    pairs([['Total items',items.length+' unique'],...(gold !== null ? [['Gold',String(gold)]] : [])]),
                    inventory.truncated === true ? empty('The game sent only part of this inventory.') : null);
            };
            renderInfoData();

            // Skills, Character Stats and Spells also show one reading of this NPC from the running game, under what is stored.
            // Only for a saved NPC on a page given the local active load (the page-local playthrough and load session that
            // LOADED_GAME): opening any of the three folds asks once, POST /npc-info with
            // X-Chim-Request npc-info and exactly {playthrough_id, session_id, character_id}. All three share that one answer;
            // Only a 200 echoing the same playthrough, session and NPC with
            // stats {level?, scale?, health?, magicka?, stamina?} (conditions {current, maximum}) and skills [{name, base?,
            // current?}] counts. spells is optional: {complete, items [{name, plugin, base_id, casting, delivery}]}, and null
            // or absent means the game sent no spell list (an older game build), told apart from an empty or partial one.
            // A failed, mismatched or superseded answer shows no new reading (an earlier one stays, marked with its time).
            // Nothing is written, stored or polled, and the stored values and the form's unsaved edits are untouched.
            if (saved) {
                const GAME = LOADED_GAME;
                const liveOk = characterId !== null && typeof apiRoot === 'string' && GAME.state === 'local-active';
                const LIVE_WAIT_MS = 15000, LIVE_SKILLS_MAX = 32, LIVE_NAME_MAX = 64, LIVE_SPELLS_MAX = 128, LIVE_SPELL_NAME_MAX = 160;
                const live = {};
                for (const [key,label] of [['skills','Skills'],['stats','Character stats'],['spells','Spells']]) {
                    const status = make('p',{class:'npc-info-live-status',role:'status','aria-live':'polite','data-npc-info-live-status':key});
                    const content = make('div',{class:'npc-info-live-body','data-npc-info-live-body':key});
                    const section = make('section',{class:'npc-info-live','data-npc-info-live':key,'data-state':liveOk ? 'idle' : 'off','aria-label':label+' in the game now'},
                        make('div',{class:'npc-info-live-head'},make('span',{class:'npc-info-live-title',text:'In the game now'})),status,content);
                    folds[key].details.append(section);
                    live[key] = {section,status,content};
                }
                const each = action => { for (const part of Object.values(live)) action(part); };
                if (!liveOk) {
                    const why = characterId === null ? 'This NPC has no character ID, so nothing is read from the game.'
                        : GAME.state === 'remote' ? 'Readings from the game are not available.'
                        : GAME.state === 'inactive' ? 'No game is loaded, so nothing is read from the game. Load a save, then reload this page.'
                        : 'This page did not receive the loaded game, so nothing is read from the game. Reload the page.';
                    each(part => { part.status.textContent = why; });
                } else {
                    let generation = 0, loading = false, reading = null, readAt = '';
                    const num = value => typeof value === 'number' && Number.isFinite(value) ? value : null;
                    const shown = value => Number.isInteger(value) ? String(value) : String(Math.round(value*100)/100);
                    const parse = data => {
                        if (!plainObject(data) || data.playthrough_id !== GAME.playthroughId || data.session_id !== GAME.sessionId
                            || data.character_id !== characterId || !plainObject(data.stats) || !Array.isArray(data.skills)) return null;
                        const stats = data.stats, rows = [];
                        if (num(stats.level) !== null && stats.level > 0) rows.push(['Level',shown(stats.level)]);
                        if (num(stats.scale) !== null && stats.scale > 0) rows.push(['Scale',stats.scale.toFixed(2)]);
                        for (const name of ['health','magicka','stamina']) {
                            const pair = stats[name];
                            if (plainObject(pair) && num(pair.current) !== null && num(pair.maximum) !== null && pair.maximum > 0) {
                                const percent = Math.round(100*pair.current/pair.maximum);
                                const marker = {health:'❤️',magicka:'💧',stamina:'⚡'}[name];
                                rows.push([marker+' '+titleCase(name),shown(pair.current)+' / '+shown(pair.maximum)
                                    +(Number.isFinite(percent) ? ' ('+percent+'%)' : ''),name]);
                            }
                        }
                        const seen = new Set(), skills = [];
                        for (const row of data.skills) {
                            if (skills.length >= LIVE_SKILLS_MAX) break;
                            const name = plainObject(row) && typeof row.name === 'string' ? row.name.trim() : '';
                            if (name === '' || [...name].length > LIVE_NAME_MAX || seen.has(name.toLowerCase())) continue;
                            seen.add(name.toLowerCase());
                            skills.push({name,base:num(row.base),current:num(row.current)});
                        }
                        skills.sort((left,right) => left.name.localeCompare(right.name));
                        return {rows,skills,spells:spellbook(data.spells)};
                    };
                    // spells: null or absent is "not sent"; a malformed list is shown as not readable, never as no spells.
                    // A row is shown only with a name, a lowercase plugin and the plugin-local 8-digit Base ID; a known
                    // casting/delivery word or null. Unshown rows are counted, so a cut list never reads as complete.
                    const CASTING = {concentration:'Concentration',fire_and_forget:'Fire & Forget',constant:'Constant'};
                    const DELIVERY = {self:'Self',contact:'Contact',aimed:'Aimed',target_actor:'Target Actor',target_location:'Target Location'};
                    const SPELL_ID = /^00(?!000000)[0-9A-F]{6}$/, SPELL_PLUGIN = /^[a-z0-9][a-z0-9 _+.-]{0,254}$/;
                    const typeOf = (table,value) => value === null || value === undefined ? {ok:true,label:null}
                        : typeof value === 'string' && Object.hasOwn(table,value) ? {ok:true,label:table[value]} : {ok:false};
                    const spellbook = book => {
                        if (book === null || book === undefined) return {state:'unsent'};
                        if (!plainObject(book) || typeof book.complete !== 'boolean' || !Array.isArray(book.items)) return {state:'unreadable'};
                        const seen = new Set(), items = [];
                        let skipped = 0;
                        for (const row of book.items) {
                            const name = plainObject(row) && typeof row.name === 'string' ? row.name.trim() : '';
                            const casting = typeOf(CASTING,row?.casting), delivery = typeOf(DELIVERY,row?.delivery);
                            const key = plainObject(row) ? row.plugin+'\u0000'+row.base_id : '';
                            if (items.length >= LIVE_SPELLS_MAX || name === '' || [...name].length > LIVE_SPELL_NAME_MAX
                                || typeof row.plugin !== 'string' || !SPELL_PLUGIN.test(row.plugin)
                                || typeof row.base_id !== 'string' || !SPELL_ID.test(row.base_id)
                                || !casting.ok || !delivery.ok) { skipped++; continue; }
                            if (seen.has(key)) continue;
                            seen.add(key);
                            items.push({name,plugin:row.plugin,baseId:row.base_id,casting:casting.label,delivery:delivery.label});
                        }
                        items.sort((left,right) => left.name.localeCompare(right.name,undefined,{sensitivity:'base'})
                            || left.name.localeCompare(right.name) || left.baseId.localeCompare(right.baseId) || left.plugin.localeCompare(right.plugin));
                        // The plugin is shown only where a name or Base ID alone would not tell two rows apart.
                        const tally = key => { const counts = new Map(); for (const item of items) counts.set(key(item),(counts.get(key(item)) || 0)+1); return counts; };
                        const names = tally(item => item.name.toLowerCase()), ids = tally(item => item.baseId);
                        for (const item of items) item.showPlugin = names.get(item.name.toLowerCase()) > 1 || ids.get(item.baseId) > 1;
                        const complete = book.complete && skipped === 0;
                        return {state:items.length ? (complete ? 'listed' : 'incomplete') : (complete ? 'empty' : 'incomplete'),
                            items,skipped,partial:!book.complete};
                    };
                    const drawSpells = book => {
                        const section = live.spells.section;
                        section.dataset.spells = book.state;
                        if (book.state === 'unsent' || book.state === 'unreadable') {
                            live.spells.content.replaceChildren(empty(book.state === 'unsent'
                                ? 'The game did not send a spell list for this NPC, so spells are unavailable.'
                                : 'The spell list the game sent could not be read, so spells are unavailable.'));
                            return;
                        }
                        const notes = [];
                        if (book.partial) notes.push('The game listed only part of this NPC\'s spells.');
                        if (book.skipped) notes.push(book.skipped+' spell'+(book.skipped === 1 ? '' : 's')+' the game sent could not be shown.');
                        const table = book.items.length ? make('div',{class:'npc-info-table-wrap'},make('table',{class:'npc-info-table npc-info-spells'},
                            make('caption',{class:'npc-info-sr',text:'Spells this NPC knows in the game now'}),
                            make('thead',{},make('tr',{},make('th',{scope:'col',text:'Spell Name'}),make('th',{scope:'col',class:'npc-info-spell-type',text:'Casting'}),
                                make('th',{scope:'col',class:'npc-info-spell-type',text:'Delivery'}),make('th',{scope:'col',class:'npc-info-spell-id',text:'Base ID'}))),
                            make('tbody',{},...book.items.map(item => make('tr',{'data-npc-info-spell':item.baseId},
                                make('th',{scope:'row',class:'npc-info-spell-name',text:item.name}),
                                make('td',{class:'npc-info-spell-type','data-label':'Casting',text:item.casting ?? '—'}),
                                make('td',{class:'npc-info-spell-type','data-label':'Delivery',text:item.delivery ?? '—'}),
                                make('td',{class:'npc-info-spell-id',title:item.plugin+' · '+item.baseId},
                                    make('code',{text:item.baseId}),
                                    item.showPlugin ? make('span',{class:'npc-info-spell-plugin','data-npc-info-spell-plugin':'',text:item.plugin}) : null)))))) : null;
                        live.spells.content.replaceChildren(...[
                            table || empty(book.state === 'empty' ? 'The game reports that this NPC knows no spells.' : 'The game sent no spells it could list for this NPC.'),
                            // The donor's "Total Spells:" strip under the table; a cut list still says partial.
                            book.items.length ? make('p',{class:'npc-info-spell-total','data-npc-info-spell-total':''},make('strong',{text:'Total Spells:'}),' ',
                                make('span',{text:book.items.length+' spell'+(book.items.length === 1 ? '' : 's')+' known'+(book.state === 'incomplete' ? ' (partial)' : '')})) : null,
                            ...notes.map(note => make('p',{class:'npc-info-empty npc-info-spell-note',text:note}))].filter(Boolean));
                    };
                    const draw = () => {
                        if (!reading) { each(part => part.content.replaceChildren()); delete live.spells.section.dataset.spells; return; }
                        drawSpells(reading.spells);
                        live.stats.content.replaceChildren(reading.rows.length ? pairs(reading.rows) : empty('The game sent no readable stats for this NPC.'));
                        const cell = value => make('td',{class:'npc-info-num',text:value === null ? '—' : shown(value)});
                        live.skills.content.replaceChildren(reading.skills.length ? make('div',{class:'npc-info-table-wrap'},make('table',{class:'npc-info-table'},
                            make('thead',{},make('tr',{},make('th',{scope:'col',text:'Skill'}),make('th',{scope:'col',class:'npc-info-num',text:'Base'}),make('th',{scope:'col',class:'npc-info-num',text:'Current'}))),
                            make('tbody',{},...reading.skills.map(skill => make('tr',{},make('td',{text:titleCase(skill.name)}),cell(skill.base),cell(skill.current))))))
                            : empty('The game sent no skill readings for this NPC.'));
                    };
                    const paint = (state,text) => each(part => {
                        part.section.dataset.state = state;
                        part.status.textContent = text;
                    });
                    const refusal = status => status === 409 ? 'The loaded game changed since this page opened. Reload the page to read the new one.'
                        : status === 404 || status === 422 ? 'The game could not read this NPC now, for example because it is not loaded near the player.'
                        : status === 401 || status === 403 ? 'Reading from the game is not allowed for this page.'
                        : 'The game could not be read now.';
                    const load = async () => {
                        if (loading || !form.isConnected) return;
                        const mine = ++generation; loading = true;
                        paint('loading',reading ? 'Reading again…' : 'Reading from the game…');
                        let status = 0, data = null;
                        try {
                            const response = await fetch(apiRoot+'/npc-info',{method:'POST',cache:'no-store',credentials:'same-origin',
                                headers:{'Content-Type':'application/json',Accept:'application/json','X-Chim-Request':'npc-info'},
                                body:JSON.stringify({playthrough_id:GAME.playthroughId,session_id:GAME.sessionId,character_id:characterId}),
                                signal:AbortSignal.timeout(LIVE_WAIT_MS)});
                            status = response.status;
                            data = await response.json().catch(() => null);
                        } catch { status = 0; }
                        // A newer read, or a closed editor, owns the folds now.
                        if (mine !== generation || !form.isConnected) return;
                        loading = false;
                        const next = status === 200 ? parse(data) : null;
                        if (next) {
                            reading = next;
                            readAt = new Date().toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit'});
                            draw(); paint('ready','Read from the game at '+readAt+'. Not saved on this NPC.');
                            return;
                        }
                        const why = status === 0 ? 'The game did not answer.'
                            : status === 200 && data?.state === 'inactive' ? refusal(409)
                            : status === 200 && data?.state === 'unavailable' ? 'The game could not read this NPC now.'
                            : status === 200 ? 'The answer was not for this NPC and loaded game, so it is not shown.' : refusal(status);
                        draw(); paint('unavailable',reading ? why+' The reading shown is from '+readAt+'.' : why);
                    };
                    each(part => {
                        part.section.closest('details').addEventListener('toggle',event => {
                            if (event.currentTarget.open && generation === 0) load();
                        });
                    });
                }
            }
        }

        let selected = 'general';
        try { const saved = window.localStorage.getItem('chim-npc-editor-tab'); if (panels.has(saved) && !buttons.get(saved).hidden) selected = saved; } catch {}
        const activate = (key,focus = false) => {
            if (!form.isConnected || !panels.has(key)) return;
            selected = key;
            for (const [group,panel] of panels) {
                const button = buttons.get(group), current = group === key;
                panel.hidden = !current; button.tabIndex = current ? 0 : -1; button.setAttribute('aria-selected',String(current));
            }
            // Narrow screens show the tabs as one sideways row: the chosen tab is scrolled into that row, never the page.
            const chosenTab = buttons.get(key);
            if (chosenTab && tabs.scrollWidth > tabs.clientWidth) {
                const row = tabs.getBoundingClientRect(), box = chosenTab.getBoundingClientRect();
                if (box.left < row.left) tabs.scrollLeft -= row.left - box.left + 8;
                else if (box.right > row.right) tabs.scrollLeft += box.right - row.right + 8;
            }
            for (const [group,element] of extras) element.hidden = group !== key;
            // A tab drawn wholly or partly outside the record form (Sentiments, History, Schedules) hides the form's frame.
            form.classList.toggle('npc-table-only',extras.has(key));
            if (key === 'general') actorRows?.show();
            if (key === 'plans') plans?.show?.();
            if (key === 'background-life') backgroundLife?.show();
            if (key === 'history') { recentHistory?.show(); if (!itemNpc) recollectionsMemory?.show(); }
            if (key === 'oghma-map') oghmaMap?.show();
            pluginFrames.get(key)?.();
            try { window.localStorage.setItem('chim-npc-editor-tab',key); } catch {}
            if (focus) buttons.get(key).focus();
        };
        for (const [key,button] of buttons) button.addEventListener('click',() => activate(key));
        tabs.addEventListener('keydown',event => {
            const keys = tabList.map(([key]) => key).filter(key => !buttons.get(key).hidden), index = keys.indexOf(selected);
            let next;
            if (event.key === 'ArrowRight') next = (index+1)%keys.length;
            else if (event.key === 'ArrowLeft') next = (index+keys.length-1)%keys.length;
            else if (event.key === 'Home') next = 0;
            else if (event.key === 'End') next = keys.length-1;
            else return;
            event.preventDefault(); activate(keys[next],true);
        });
        // Unhide a required or unparsable field before native validation or error focus reaches it.
        const reveal = name => {
            const found = controls.get(name); if (!found || !form.isConnected) return;
            // A field shown through a proxy (header Tags and star, Voice Filter choice) is revealed at its proxy.
            const proxy = headerProxies.get(name);
            if (proxy?.isConnected && !proxy.hidden) {
                if (found.group !== 'header') activate(found.group);
                proxy.focus();
                return;
            }
            activate(found.group);
            for (let parent = found.control.parentElement; parent && parent !== form; parent = parent.parentElement) if (parent.tagName === 'DETAILS') parent.open = true;
            const flag = flagSwitches.get(name);
            (flag && !flag.box.hidden ? flag.box : found.control).focus();
        };
        form.addEventListener('invalid',event => reveal(event.target.name),true);
        // The saved profile, voice and connector are read on demand at the end of Info.
        if (saved) panels.get('info').append(savedBox);
        // Draft notes beside the fields whose saved value is shown in Info.
        const draftNotes = new Map();
        if (saved && mode !== 'view') {
            for (const key of ['profile_id','voiceid','voicefilter']) {
                const found = controls.get(key); if (!found) continue;
                const note = document.createElement('p'); note.className = 'npc-draft-note'; note.id = 'npc-draft-note-'+key; note.hidden = true;
                found.control.closest('label').after(note);
                found.control.setAttribute('aria-describedby',[found.control.getAttribute('aria-describedby'),note.id].filter(Boolean).join(' '));
                draftNotes.set(key,note);
            }
        }
        // Donor Profile row: the assigned-profile picker (added by the page after this editor mounts) reads as one
        // "Profile" select. It stays open inside the picker so names load as before; only its own summary is hidden.
        // Paging, the page status and the raw Profile ID box fold into "More profile options", which opens for a
        // failed read and when a Profile ID problem is revealed. The picker and ID box behave as before.
        const profileCell = panels.get('general').querySelector('[data-npc-field="profile_id"]');
        // Set by the card layout below: lays out the arranged picker (Profile row, its options in Advanced).
        let profileArranged = null;
        const arrangeProfile = details => {
            const choice = details.querySelector(':scope > label'), idLabel = controls.get('profile_id')?.control.closest('label');
            if (!choice || !idLabel || details.dataset.npcArranged) return;
            details.dataset.npcArranged = '1';
            details.classList.add('npc-profile-picker');
            if (choice.firstChild?.nodeType === 3) {
                choice.firstChild.textContent = 'Profile';
                const glyph = document.createElement('span'); glyph.className = 'npc-label-icon'; glyph.setAttribute('aria-hidden','true'); glyph.textContent = '\u{1F464}';
                choice.prepend(glyph);
            }
            choice.classList.add('npc-profile-choice');
            const more = document.createElement('details'); more.className = 'npc-more'; more.dataset.npcProfileMore = '';
            const moreSummary = document.createElement('summary'); moreSummary.textContent = 'More profile options';
            more.append(moreSummary);
            for (const element of [...details.children]) if (element !== choice && element.tagName !== 'SUMMARY' && !element.matches('p.muted')) more.append(element);
            details.querySelector(':scope > p.muted')?.remove();
            more.append(idLabel);
            const note = draftNotes.get('profile_id');
            // The donor's hint under the Profile select.
            const hint = document.createElement('p'); hint.className = 'muted npc-field-note'; hint.id = 'npc-field-note-profile';
            hint.textContent = 'Select which profile the NPC uses.';
            const select = choice.querySelector('select');
            if (select) select.setAttribute('aria-describedby',[select.getAttribute('aria-describedby'),hint.id].filter(Boolean).join(' '));
            choice.after(hint,...(note ? [note] : []),more);
            const status = more.querySelector('[role="status"]');
            // A failed read opens the fold and the Advanced block around it.
            if (status) new MutationObserver(() => {
                if (!/retry/i.test(status.textContent)) return;
                for (let fold = more; fold && fold !== form; fold = fold.parentElement) if (fold.tagName === 'DETAILS') fold.open = true;
            }).observe(status,{childList:true,characterData:true,subtree:true});
            profileArranged?.(details,more);
        };
        if (profileCell && mode !== 'view') {
            const pickerIn = () => profileCell.querySelector('details[data-npc-assigned-profiles]');
            if (pickerIn()) arrangeProfile(pickerIn());
            else {
                const watch = new MutationObserver(() => { if (pickerIn()) { watch.disconnect(); arrangeProfile(pickerIn()); } });
                watch.observe(profileCell,{childList:true});
            }
        }
        // Profile names come only from loaded picker pages; an ID off those pages is shown as unresolved, not missing.
        const pickerSelect = () => page.querySelector('[data-npc-assigned-profiles] select');
        const profileName = id => [...(pickerSelect()?.options || [])].find(option => option.value === String(id))?.textContent || null;
        const profileText = id => {
            // No assigned profile reads as Global, as on the NPC cards and the Profile picker.
            if (id === null || id === undefined || id === '') return 'Global';
            return profileName(id) || 'Profile #'+id;
        };
        const voiceText = () => {
            let text = saved.voiceid === null || saved.voiceid === undefined ? 'None stored' : saved.voiceid === '' ? 'Blank (none stored)' : saved.voiceid;
            if (voiceInfo && voiceInfo.stored_voice == null && typeof voiceInfo.fallback_voice === 'string') text += ' · falls back to race and gender voice '+voiceInfo.fallback_voice;
            if (typeof saved.voicefilter === 'string' && saved.voicefilter !== '') text += ' · filter '+saved.voicefilter;
            return text;
        };
        const connectorText = () => {
            if (voiceInfo === undefined) return 'Loading…';
            const connector = voiceInfo?.connector;
            if (!connector) return 'Unavailable';
            const source = connectorSource(connector);
            if (connector.id === null || connector.id === undefined) return 'None chosen · '+source;
            if (connector.status === 'connector_missing') return 'Missing connector · '+source;
            // The connector's own name only; its driver id (pockettts, openai…) is an internal value.
            const name = connector.label || 'Unnamed';
            return name+(connector.status === 'connector_unusable' ? ' · not usable' : '')+' · '+source;
        };
        let last = {changed:[],phase:'ready'};
        // Set by the card layout below: the header's save state.
        let paintSaveState = null;
        const refresh = (changed = last.changed,phase = last.phase) => {
            if (!form.isConnected) return;
            last = {changed:[...changed],phase};
            syncFlags();
            for (const entry of settingToggles) entry.sync();
            llmSync();
            const dirty = new Set(changed);
            // A Metadata change that is only General toggle choices (Middle Term Memory, Auto Greeting) marks General, where
            // they are chosen, not Info.
            const settingChoice = changed.includes('metadata') ? settingChange() : {names:[],others:false};
            if (settingChoice.names.length && !settingChoice.others) dirty.delete('metadata');
            // The memory draft marks History, where it is edited.
            const memoryUnsaved = memoryDirty();
            for (const [key,button] of buttons) button.querySelector('.npc-tab-dirty').hidden = ![...dirty].some(name => controls.get(name)?.group === key) && !(key === 'history' && memoryUnsaved) && !(key === 'general' && settingChoice.names.length);
            if (rawFoldMarker) rawFoldMarker.hidden = !rawKeys.some(name => dirty.has(name));
            if (saved) {
                savedText('profile').textContent = profileText(saved.profile_id);
                savedText('voice').textContent = voiceText();
                savedText('connector').textContent = connectorText();
                const picker = pickerSelect();
                if (picker && observed !== picker) { observed = picker; new MutationObserver(() => refresh()).observe(picker,{childList:true}); }
            }
            for (const [key,note] of draftNotes) {
                const value = controls.get(key).control.value;
                note.hidden = !dirty.has(key);
                if (key === 'profile_id') note.textContent = 'Unsaved: '+profileText(value)+' · saved: '+profileText(saved.profile_id);
                else {
                    // An emptied field is sent as a clear (null).
                    let shown = value === '' ? 'Empty (clears it)' : value;
                    const choice = key === 'voicefilter' ? headerProxies.get('voicefilter') : null;
                    if (choice && !choice.hidden) shown = choice.selectedOptions[0]?.textContent || shown;
                    note.textContent = 'Unsaved: '+shown;
                }
            }
            const names = changed.flatMap(name => name === 'metadata' && settingChoice.names.length
                ? (settingChoice.others ? [labels.metadata,...settingChoice.names] : settingChoice.names) : [labels[name] || name]);
            const blocked = summary.querySelector('.npc-biography-status[data-blocked]');
            if (blocked && !names.length && phase !== 'saving' && phase !== 'unknown' && !memoryUnsaved) {
                blocked.textContent = '';
                delete blocked.dataset.blocked;
            }
            const creating = !saved;
            draftStatus.textContent = {
                saving: creating ? 'Creating…' : 'Saving…',
                unknown: (creating ? 'Create' : 'Save')+' outcome unknown. Your draft is kept and '+(creating ? 'Create' : 'Save')+' is held until you check.',
                reviewed: creating ? 'Check done. Create again only if none of these NPCs is yours.' : 'Saved record checked. Continue editing or discard your draft.',
            }[phase] || [names.length ? 'Unsaved: '+names.join(', ')+'.' : '',
                // Only a held memory save is named here; a plain memory draft shows in History and on its tab.
                memoryHeld() ? 'Save is held until the save for Recollections '+(memoryPhase() === 'saving' ? 'is answered.' : 'is checked in History.') : '',
                bglHeld() ? 'Save is held until '+bglHeld()+' is answered.' : ''].filter(Boolean).join(' ');
            summary.dataset.phase = phase;
            summary.classList.toggle('has-draft',names.length > 0);
            paintSaveState?.(phase);
        };
        form.addEventListener('chim-npc-memory-change',() => refresh());
        form.addEventListener('chim-npc-setting-change',() => refresh());
        activate(selected);
        refresh();
        // The header keeps Close and Save; the rarer actions move into one More menu (Close, Save, More). The moved
        // buttons keep their listeners, form owner and disabled state. Reset NPC and Delete sit after a rule. A feature
        // that later focuses a moved button while the menu is shut (a closed dialog returning focus) focuses More instead.
        if (footer && pageHeading) {
            const moreItems = ['[data-npc-biography-generate]','[data-npc-view-diary]','[data-npc-profile-versions]','[data-npc-bio-export]',
                '[data-npc-bio-import]','[data-npc-bio-reset]','#delete-record'].map(selector => footer.querySelector(selector)).filter(Boolean);
            if (moreItems.length) {
                const more = make('details',{class:'chim-more npc-editor-more'});
                const moreSummary = make('summary',{text:'More'});
                const moreList = make('div',{class:'chim-more-list',role:'group','aria-label':'More NPC actions'});
                const risky = new Set([footer.querySelector('[data-npc-bio-reset]'),footer.querySelector('#delete-record')]);
                for (const item of moreItems) {
                    if (risky.has(item) && !moreList.querySelector('.chim-more-sep')) moreList.append(make('div',{class:'chim-more-sep','aria-hidden':'true'}));
                    moreList.append(item);
                    const focusItem = item.focus.bind(item);
                    item.focus = options => (more.open ? focusItem(options) : moreSummary.focus(options));
                    item.addEventListener('click',() => { more.open = false; });
                }
                more.append(moreSummary,moreList);
                const close = footer.querySelector('#cancel-form');
                const save = footer.querySelector('button[type="submit"]');
                if (close) footer.prepend(close);
                if (save && close) close.after(save);
                footer.append(more);
                more.addEventListener('toggle',() => { if (more.open) moreList.querySelector('button:not(:disabled)')?.focus(); });
                more.addEventListener('keydown',event => {
                    if (event.key !== 'Escape' || !more.open) return;
                    event.preventDefault(); event.stopPropagation(); more.open = false; moreSummary.focus();
                });
                const outside = event => {
                    if (!more.isConnected) { document.removeEventListener('pointerdown',outside); return; }
                    if (more.open && !more.contains(event.target)) more.open = false;
                };
                document.addEventListener('pointerdown',outside);
            }
        }
        // Card layout: each tab groups its existing controls into titled section cards in two columns (one below 760px;
        // Schedules full width). A pill beside each title says when its changes are stored, read-only facts read as chips,
        // explanations sit behind an ⓘ (same wording, on hover, focus or tap) and rarer rows wait in a closed Advanced
        // block at the bottom. Nodes are moved, never rebuilt, so every listener, form owner, write and dirty check stays
        // as it was; reveal() still opens any fold or Advanced block around a field. Rows a feature adds later (the
        // settings read places optional toggles at the panel root) are routed to their card the same way.
        {
            let uid = 0;
            const nextId = prefix => 'npc-sec-'+prefix+'-'+(++uid);
            // One floating box for every ⓘ and pill; it lives in the page so it shows inside the modal dialog too.
            const tipBox = make('div',{class:'npc-tip-box',role:'tooltip',id:nextId('tip'),hidden:true});
            page.append(tipBox);
            let tipOwner = null;
            const tipText = owner => owner.dataset.tip || (owner.dataset.tipFrom || '').split(' ').map(id => document.getElementById(id)?.textContent.trim()).filter(Boolean).join(' ');
            const hideTip = () => { tipOwner = null; tipBox.hidden = true; };
            const showTip = owner => {
                const text = tipText(owner);
                if (!text) { hideTip(); return; }
                tipOwner = owner; tipBox.textContent = text; tipBox.hidden = false;
                const box = owner.getBoundingClientRect(), width = tipBox.offsetWidth, height = tipBox.offsetHeight;
                tipBox.style.left = Math.max(8,Math.min(box.left+box.width/2-width/2,window.innerWidth-width-8))+'px';
                tipBox.style.top = (box.bottom+8+height > window.innerHeight ? Math.max(8,box.top-8-height) : box.bottom+8)+'px';
            };
            const tipAt = event => event.target.closest?.('.npc-tip');
            page.addEventListener('pointerover',event => {
                const owner = tipAt(event);
                if (owner) { if (owner !== tipOwner) showTip(owner); }
                else if (tipOwner && tipOwner !== document.activeElement) hideTip();
            });
            page.addEventListener('focusin',event => { const owner = tipAt(event); if (owner) showTip(owner); else if (tipOwner) hideTip(); });
            page.addEventListener('focusout',event => { if (event.target === tipOwner) hideTip(); });
            page.addEventListener('click',event => {
                const owner = event.target.closest?.('.npc-tip');
                if (!owner) return;
                event.preventDefault();
                if (owner === tipOwner) hideTip(); else showTip(owner);
            });
            page.addEventListener('keydown',event => { if (event.key === 'Escape' && tipOwner) { event.preventDefault(); event.stopPropagation(); hideTip(); } });
            const onScroll = () => {
                if (!page.isConnected) { page.ownerDocument.removeEventListener('scroll',onScroll,true); return; }
                if (tipOwner) hideTip();
            };
            page.ownerDocument.addEventListener('scroll',onScroll,true);
            // An ⓘ that shows the text of the given notes; the notes stay in place (visually hidden) as each control's description.
            const tipButton = (name,...notes) => {
                notes = notes.filter(Boolean);
                if (!notes.length) return null;
                for (const note of notes) { if (!note.id) note.id = nextId('note'); note.classList.add('npc-tip-text'); }
                const ids = notes.map(note => note.id).join(' ');
                return make('button',{type:'button',class:'npc-tip','aria-label':'About '+name,'aria-describedby':ids,'data-tip-from':ids},'i');
            };
            // A new titled card; its body takes the routed rows.
            const card = (title,kind,...notes) => {
                const id = nextId('title');
                const heading = make('h3',{id,text:title});
                const head = make('div',{class:'npc-tab-section-head npc-sec-head'},make('div',{class:'npc-sec-name'},heading,tipButton(title,...notes)));
                const body = make('div',{class:'npc-sec-body'});
                return {section:make('section',{class:'npc-tab-section npc-sec','aria-labelledby':id},head,body),body,head};
            };
            // An existing section becomes a card: its one-line description (with any further
            // notes) moves behind an ⓘ.
            const adopt = (section,kind,{head = '.npc-tab-section-head',notes = []} = {}) => {
                if (!section || section.classList.contains('npc-sec')) return section;
                section.classList.add('npc-tab-section','npc-sec');
                let top = section.querySelector(':scope > '+head);
                const heading = (top || section).querySelector('h3');
                if (!heading) return section;
                if (!top) { top = make('div',{class:'npc-tab-section-head'}); heading.before(top); top.append(make('div',{},heading)); }
                top.classList.add('npc-sec-head');
                const name = heading.parentElement === top ? (() => { const wrap = make('div'); heading.before(wrap); wrap.append(heading); return wrap; })() : heading.parentElement;
                name.classList.add('npc-sec-name');
                const about = heading.nextElementSibling?.tagName === 'P' ? heading.nextElementSibling : null;
                heading.after(...[tipButton(heading.textContent.trim(),about,...notes)].filter(Boolean));
                return section;
            };
            // A row's name as read aloud: its text without the decorative glyph.
            const nameOf = node => [...node.childNodes].filter(child => !child.classList?.contains('npc-label-icon')).map(child => child.textContent).join('').trim();
            // A field label as one row: its name (with an ⓘ for the note) beside the control. The ⓘ sits inside the label,
            // so the control is named by the label's text alone.
            const row = (label,note = null) => {
                if (!label || label.querySelector(':scope > .npc-row-name')) return;
                const nodes = [...label.childNodes];
                const first = nodes.findIndex(node => node.nodeType === 1 && (node.matches('input, select, textarea, button, details') || node.querySelector('input, select, textarea')));
                const lead = first < 0 ? nodes : nodes.slice(0,first);
                if (!lead.some(node => node.textContent.trim())) return;
                const text = make('span',{class:'npc-row-text',id:nextId('label')});
                const name = make('span',{class:'npc-row-name'},text);
                label.insertBefore(name,lead[0]); text.append(...lead);
                label.classList.add('npc-row');
                const control = label.control;
                if (note && control && !control.hasAttribute('aria-labelledby')) {
                    control.setAttribute('aria-labelledby',text.id);
                    name.append(tipButton(nameOf(text),note));
                }
            };
            // A titled row that is not a label (Inherit | On | Off choices, diary consents): an ⓘ after its title.
            const titled = (title,...notes) => {
                if (!title || title.parentElement?.classList.contains('npc-row-name')) return;
                const name = make('span',{class:'npc-row-name'});
                title.before(name); name.append(title,...[tipButton(nameOf(title),...notes)].filter(Boolean));
            };
            const fieldNote = key => document.getElementById('npc-field-note-'+key);
            // Two columns of cards, then (only when it holds something) the Advanced block.
            const columns = (...cols) => make('div',{class:'npc-sec-cols'},...cols.map(cards => make('div',{class:'npc-sec-col'},...cards.map(item => item.section || item))));
            const advanced = (list,...content) => {
                const fold = make('details',{class:'npc-advanced','data-npc-advanced':''},
                    make('summary',{},make('span',{class:'npc-advanced-title',text:'Advanced'}),make('span',{class:'npc-advanced-list',text:list})),
                    make('div',{class:'npc-advanced-body'},...content));
                return fold;
            };
            // Ordered placement: a routed node goes before the first node routed to the same box with a later rank.
            const ranks = new WeakMap();
            const put = (node,box,rank) => {
                ranks.set(node,rank);
                box.insertBefore(node,[...box.children].find(child => (ranks.get(child) ?? -1) > rank) ?? null);
            };
            // Routes a panel's direct children (now and later) to their boxes; unknown ones go to an Other card at the end.
            const route = (panel,routes,keep,other) => {
                const take = node => {
                    if (node.nodeType !== 1 || node.parentNode !== panel || keep.has(node) || node.tagName === 'H2') return;
                    const index = routes.findIndex(([selector]) => node.matches(selector));
                    if (index < 0) { other.section.hidden = false; other.body.append(node); return; }
                    routes[index][2]?.(node);
                    put(node,routes[index][1],index);
                };
                for (const node of [...panel.children]) take(node);
                new MutationObserver(records => { for (const record of records) for (const node of record.addedNodes) take(node); }).observe(panel,{childList:true});
            };
            const field = name => '[data-npc-field="'+name+'"], label:has(> [name="'+name+'"]), #npc-field-note-'+name+', #npc-draft-note-'+name;
            const fieldRow = name => node => row(node.matches('label') ? node : node.querySelector(':scope > label'),fieldNote(name));
            const otherCard = () => { const other = card('Other','save'); other.section.hidden = true; return other; };

            // General.
            {
                const panel = panels.get('general');
                const identity = card('Identity','save'), voice = card('Voice','save'), oghma = card('Oghma knowledge','save');
                const memory = card('Memory & behaviour','save'), diary = card('Auto diary','save');
                const prompt = card('Prompt','save'), bard = card('Bard & singing','save'), context = card('Context selections','save'), options = card('Profile options','save');
                const other = otherCard();
                // Gender, Race and Ref ID as chips in one row; the note says where they come from.
                const actorChips = make('div',{class:'npc-actor-chips'});
                const actorRow = make('div',{class:'npc-field-cell npc-actor-row'},make('div',{class:'npc-row npc-actor-line'},make('span',{class:'npc-row-name'},make('span',{class:'npc-row-text'},make('span',{class:'npc-label-icon','aria-hidden':'true',text:'\u{1F9CD}'}),'In-game actor')),actorChips));
                const actorStatus = panel.querySelector('[data-npc-actor-status]');
                if (actorStatus) actorRow.querySelector('.npc-row-name').append(tipButton('In-game actor',actorStatus));
                const layout = make('div',{class:'npc-sec-layout'},columns([identity,voice,oghma],[memory,diary]),other.section);
                const fold = advanced('Prompt head · Shared guidance · Context selections · Bard & singing · Profile options',columns([prompt,bard],[context,options]));
                panel.append(layout,fold);
                const routes = [
                    [field('canonical_name'),identity.body,fieldRow('canonical_name')],
                    ['[data-npc-heard-as]',identity.body],
                    [field('profile_id'),identity.body,fieldRow('profile_id')],
                    ['[data-npc-profile-llms]',identity.body,cell => titled(cell.querySelector('.npc-llm-title'))],
                    [field('base'),identity.body,fieldRow('base')],
                    [field('lock_profile'),identity.body,fieldRow('lock_profile')],
                    [field('npc_favorite'),identity.body],
                    ['.npc-actor-cell',actorChips],
                    ['[data-npc-actor-note]',actorRow],
                    [field('voiceid'),voice.body,fieldRow('voiceid')],
                    [field('voicefilter'),voice.body,fieldRow('voicefilter')],
                    ['[data-npc-voice-preview]',voice.body],
                    [field('oghma_knowledge_tags'),oghma.body,fieldRow('oghma_knowledge_tags')],
                    ['[data-npc-memory-toggle]',memory.body],
                    ['[data-npc-compact-history]',memory.body],
                    [field('individual_memory_enabled'),memory.body,fieldRow('individual_memory_enabled')],
                    ['[data-npc-auto-greeting]',memory.body],
                    ['[data-npc-private-thoughts]',memory.body],
                    ['[data-npc-sentiments]',memory.body],
                    [field('dynamic_profile'),memory.body,fieldRow('dynamic_profile')],
                    ['[data-npc-auto-diary-setting]',diary.body],
                    ['[data-npc-auto-diary-wait]',diary.body],
                    ['[data-npc-auto-diary-nearby]',diary.body],
                    [field('prompt_head'),prompt.body],
                    ['[data-npc-prompt-head-note]',prompt.body],
                    ['[data-npc-roleplay-guidance]',prompt.body],
                    ['[data-npc-context-selections]',context.body],
                    ['[data-npc-bard]',bard.body,cell => row(cell.querySelector(':scope > label'),cell.querySelector(':scope > p.npc-field-note'))],
                ];
                // Gender and Race chips, then the actor row, sit after Lock.
                put(actorRow,identity.body,routes.findIndex(([selector]) => selector === '[data-npc-actor-note]')-.5);
                route(panel,routes,new Set([layout,fold]),other);
                // Inherit | On | Off rows: an ⓘ after the title shows the row's hint.
                const titledRows = () => {
                    for (const cell of panel.querySelectorAll('.npc-memory-cell')) {
                        const title = cell.querySelector('.npc-memory-title');
                        const hint = cell.querySelector(':scope > .npc-memory-row > span.visually-hidden[id$="-hint"]');
                        if (!cell.matches('[data-npc-roleplay-guidance]')) titled(title,hint);
                    }
                };
                titledRows();
                for (const body of [memory.body,diary.body]) new MutationObserver(titledRows).observe(body,{childList:true});
                // Dynamic Profile: Inherit | Yes | No as one segmented choice over the select Save sends.
                const dynamic = controls.get('dynamic_profile')?.control;
                if (dynamic?.tagName === 'SELECT' && mode !== 'view') {
                    const group = make('div',{class:'npc-memory-choice npc-segmented',role:'group','aria-label':'Dynamic Profile'});
                    const choices = [...dynamic.options].map(option => {
                        const choice = make('button',{type:'button',class:'npc-segment','data-value':option.value,'aria-pressed':'false'},option.value === '' ? 'Inherit' : option.textContent);
                        choice.addEventListener('click',() => {
                            if (dynamic.disabled || dynamic.value === option.value) return;
                            dynamic.value = option.value;
                            dynamic.dispatchEvent(new Event('input',{bubbles:true}));
                            dynamic.dispatchEvent(new Event('change',{bubbles:true}));
                        });
                        return choice;
                    });
                    group.append(...choices);
                    dynamic.classList.add('npc-flag-raw'); dynamic.tabIndex = -1;
                    dynamic.after(group);
                    const sync = () => {
                        for (const choice of choices) { choice.setAttribute('aria-pressed',String(choice.dataset.value === dynamic.value)); choice.disabled = dynamic.disabled; }
                    };
                    dynamic.addEventListener('change',sync); dynamic.addEventListener('input',sync);
                    proxySyncs.push(sync); headerProxies.set('dynamic_profile',choices[0]);
                    sync();
                }
                // The assigned-profile picker arrives after this editor mounts: its select becomes the Profile row and its
                // paging and Profile ID box move to Advanced › Profile options.
                profileArranged = (picker,more) => {
                    const choice = picker.querySelector(':scope > label.npc-profile-choice');
                    row(choice,document.getElementById('npc-field-note-profile'));
                    more.open = true; more.classList.add('npc-profile-more');
                    options.body.append(more);
                };
                const pickerNow = panel.querySelector('[data-npc-assigned-profiles][data-npc-arranged]');
                if (pickerNow) profileArranged(pickerNow,pickerNow.querySelector('[data-npc-profile-more]') ?? panel.querySelector('[data-npc-profile-more]'));
            }

            // Roleplay.
            {
                const panel = panels.get('roleplay');
                const library = make('div',{class:'npc-sec-full'});
                const character = card('Character','save'), story = card('Story','save'), look = card('Appearance','save'), goals = card('Goals','save');
                const generated = make('div',{class:'npc-sec-slot'}), json = card('Goals JSON','save');
                const other = otherCard();
                const fold = advanced('Goals JSON · Original goals',json.section);
                const layout = make('div',{class:'npc-sec-layout'},library,columns([character,look,goals],[story,generated]),other.section);
                panel.append(layout,fold);
                const routes = [
                    ['[data-npc-bio-library]',library,section => adopt(section,'save')],
                    ...['core','personality','speechstyle'].map(name => [field(name),character.body,fieldRow(name)]),
                    ...['npc_static_bio','occupation','custom'].map(name => [field(name),story.body,fieldRow(name)]),
                    ...['appearance','public_summary','public_appearance'].map(name => [field(name),look.body,fieldRow(name)]),
                    [field('goals'),goals.body],
                    ['[data-npc-goals]',goals.body],
                    ['[data-npc-dynamic-profile]',generated,section => {
                        const title = section.querySelector(':scope > h3');
                        if (title) { const head = make('div',{class:'npc-tab-section-head'}); title.before(head); head.append(make('div',{},title)); }
                        adopt(section,'now');
                    }],
                ];
                route(panel,routes,new Set([layout,fold]),other);
                // The goals editor (npc-goals.js) wraps the Goals field after this editor mounts: its intro moves behind the
                // card's ⓘ and its two JSON folds move to Advanced, each still holding its own control.
                const arrangeGoals = () => {
                    const section = goals.body.querySelector('[data-npc-goals]');
                    if (!section || section.dataset.npcArranged) return;
                    section.dataset.npcArranged = '1';
                    section.querySelector(':scope > h3')?.classList.add('visually-hidden');
                    const intro = section.querySelector(':scope > h3 + p');
                    if (intro) goals.head.querySelector('h3').after(tipButton('Goals',intro));
                    const jsonFold = section.querySelector(':scope > [data-goals-json]');
                    const recovery = jsonFold?.nextElementSibling?.tagName === 'DETAILS' ? jsonFold.nextElementSibling : null;
                    json.body.append(...[jsonFold,recovery].filter(Boolean));
                };
                arrangeGoals();
                new MutationObserver(arrangeGoals).observe(goals.body,{childList:true});
            }

            // Actions: one card; the status line stays visible.
            {
                const panel = panels.get('actions');
                const actions = card('Game actions','game'), other = otherCard();
                const layout = make('div',{class:'npc-sec-layout'},columns([actions],[]),other.section);
                panel.append(layout);
                route(panel,[['#npc-actions-gap',actions.body],['.npc-action-list',actions.body]],new Set([layout]),other);
            }

            // Background Life: Status, Goals and Rules, then Actions, Write a letter and Recent activity; the encounter rules
            // (offered only when the server defines them) wait in Advanced.
            {
                const panel = panels.get('background-life');
                const goalsCard = card('Background Life goals','save'), other = otherCard();
                const encounters = card('Combat and loot rules','now');
                const left = make('div',{class:'npc-sec-col'}), right = make('div',{class:'npc-sec-col'});
                const layout = make('div',{class:'npc-sec-layout'},make('div',{class:'npc-sec-cols'},left,right),other.section);
                const fold = advanced('Combat participation · Initiate combat · Lethal outcomes · Loot encounters',encounters.section);
                panel.append(layout,fold);
                const root = panel.querySelector(':scope > [data-npc-bgl]');
                const sections = root ? [...root.querySelectorAll(':scope > section')] : [];
                const byTitle = id => sections.find(section => section.querySelector('#'+id));
                const note = id => document.getElementById(id);
                const status = adopt(byTitle('npc-bgl-current-title'),'now',{notes:[note('npc-bgl-enrollment-note')]});
                const rules = adopt(byTitle('npc-bgl-rules-title'),'now');
                const actions = adopt(byTitle('npc-bgl-actions-title'),'game',{notes:['npc-bgl-run-note','npc-bgl-letter-note','npc-bgl-location-note','npc-bgl-thought-note'].map(note)});
                const letter = adopt(byTitle('npc-bgl-write-title'),'game',{notes:[note('npc-bgl-write-note')]});
                const recent = adopt(byTitle('npc-bgl-activity-title'),'read');
                left.append(...[status,goalsCard.section,rules].filter(Boolean));
                right.append(...[actions,letter,recent].filter(Boolean));
                if (root) root.hidden = true;
                if (rules) {
                    // Each rule's description behind an ⓘ after its name; its state, reason and status lines stay visible.
                    for (const item of rules.querySelectorAll('.npc-bgl-item')) {
                        const title = item.querySelector(':scope > dt');
                        const sub = item.querySelector(':scope > dd.npc-bgl-rule-sub');
                        const describe = item.querySelector('p.npc-bgl-rule-note');
                        const key = sub?.id.replace(/^npc-bgl-|-sub$/g,'');
                        if (title) title.append(...[tipButton(title.textContent.trim(),sub,describe,note('npc-bgl-'+key+'-note'))].filter(Boolean));
                    }
                    const home = rules.querySelector('[data-bgl-home]');
                    home?.querySelector('#npc-bgl-home-label > strong')?.after(...[tipButton('Home Place',note('npc-bgl-home-note'))].filter(Boolean));
                    const jobItemRow = rules.querySelector('[data-bgl-job-item]');
                    jobItemRow?.querySelector('#npc-bgl-job-item-label > strong')?.after(...[tipButton('Job Item',note('npc-bgl-job-item-note'))].filter(Boolean));
                    const encounterList = make('dl',{class:'npc-bgl-summary npc-bgl-rules'},...rules.querySelectorAll('.npc-bgl-encounter-item'));
                    encounters.body.append(encounterList,...[note('npc-bgl-encounter-note'),...rules.querySelectorAll('[data-bgl-encounter-reason], [data-bgl-encounter-status]')].filter(Boolean));
                    if (!encounterList.children.length) fold.hidden = true;
                }
                route(panel,[[field('background_life_goals'),goalsCard.body,fieldRow('background_life_goals')],['.npc-tab-note',left]],new Set([layout,fold,root].filter(Boolean)),other);
            }

            // History: Inject event beside Recent events.
            {
                const panel = panels.get('history');
                const other = otherCard();
                const left = make('div',{class:'npc-sec-col'}), right = make('div',{class:'npc-sec-col'});
                const layout = make('div',{class:'npc-sec-layout'},make('div',{class:'npc-sec-cols'},left,right),other.section);
                panel.append(layout);
                route(panel,[
                    ['[data-npc-history-inject]',left,section => adopt(section,'now')],
                    ['.npc-tab-section',right,section => adopt(section,'read')],
                ],new Set([layout]),other);
                const choose = right.querySelector('.npc-history-choose');
                if (choose) choose.append(make('div',{class:'npc-drop-body'},...[...choose.children].filter(child => child.tagName !== 'SUMMARY')));
            }

            // Info: Saved values and Record, beside the character's stored state; the raw data and editable
            // record times in Advanced.
            {
                const panel = panels.get('info');
                const record = card('Record','read'), state = card('Character state','read');
                // Emote Moods is not shown (no prompt reads it); its field stays in the form, hidden, so Save keeps the stored value.
                const moods = make('div',{hidden:true});
                const savedSlot = make('div',{class:'npc-sec-slot'});
                const stored = card('Stored data','save'), times = card('Record times','save');
                const other = otherCard();
                const layout = make('div',{class:'npc-sec-layout'},columns([savedSlot,record],[state]),moods,other.section);
                const fold = advanced('Metadata · Extended data · Plugin-owned data · Record times',columns([stored],[times]));
                panel.append(layout,fold);
                // The raw data leave their own fold for Advanced; its unsaved marker moves to the Advanced title.
                const rawFold = panel.querySelector(':scope > [data-npc-metadata-fold]');
                if (rawFold) {
                    if (rawFoldMarker) fold.querySelector('.npc-advanced-title').append(rawFoldMarker);
                    stored.body.append(...rawFold.querySelector('.npc-metadata-collapse-body').children);
                    rawFold.remove();
                }
                const factsBox = panel.querySelector(':scope > .npc-info-facts');
                const chips = make('dl',{class:'npc-chips'});
                record.body.append(chips);
                // showChip false: an id that stays only under Advanced > Record times (its field), not on the Record card.
                const chipOf = (name,title,showChip = true) => {
                    const control = form.elements.namedItem(name);
                    if (!control || control instanceof RadioNodeList) return null;
                    if (!showChip) return control.closest('label');
                    const value = make('dd');
                    const show = () => { value.textContent = control.value === '' ? 'None yet' : control.value; };
                    show(); control.addEventListener('input',show);
                    chips.append(make('div',{class:'npc-chip'},make('dt',{text:title}),value));
                    return control.closest('label');
                };
                const recordLabels = [chipOf('character_id','Character ID',false),chipOf('created_gamets','Created game time'),chipOf('gamets_last_updated','Last updated game time'),chipOf('portrait_image_id','Portrait ID',false)];
                if (!chips.children.length) record.section.hidden = true;
                times.body.append(...recordLabels.filter(Boolean));
                factsBox?.remove();
                route(panel,[
                    ['.npc-saved-values',savedSlot,section => { section.classList.add('npc-saved-card'); adopt(section,'read'); }],
                    [field('emote_moods'),moods],
                    ['[data-npc-info-stored]',state.body],
                    [field('tags'),stored.body],
                ],new Set([layout,fold]),other);
                if (!state.body.children.length) state.section.hidden = true;
            }

            // History > Recollections: one card under Add Event and Recent Events, in its group outside the record form.
            {
                const memory = extras.get('history')?.querySelector(':scope > [data-npc-mtm]');
                if (memory) {
                    const layout = make('div',{class:'npc-sec-layout'});
                    memory.before(layout); layout.append(adopt(memory,mode === 'edit' ? 'now' : 'read'));
                }
            }

            // Sentiments: drawn into its container after this editor mounts. The Feelings Toward The Player card; the
            // playthrough picker opens as a small panel under its line.
            {
                const group = extras.get('sentiments');
                const arrange = () => {
                    const sent = group?.querySelector('.npc-sent-panel');
                    if (!sent || sent.dataset.npcArranged) return Boolean(sent);
                    sent.dataset.npcArranged = '1';
                    sent.querySelector(':scope > .npc-sent-title')?.classList.add('visually-hidden');
                    const choose = sent.querySelector('[data-playthrough-choices]');
                    if (choose) choose.append(make('div',{class:'npc-drop-body'},...[...choose.children].filter(child => child.tagName !== 'SUMMARY')));
                    adopt(sent.querySelector(':scope > [data-player-sentiments]'),'read',{head:'.npc-sent-player-head'});
                    return true;
                };
                if (group && !arrange()) {
                    const watch = new MutationObserver(() => { if (arrange()) watch.disconnect(); });
                    watch.observe(group,{childList:true,subtree:true});
                }
            }

            // Schedules: full width; each section drawn per save gets its pill and its hint behind an ⓘ.
            {
                const group = extras.get('plans');
                const arrange = () => {
                    const choices = group?.querySelector('.npc-plans-choices');
                    if (choices && !choices.querySelector(':scope > .npc-drop-body')) choices.append(make('div',{class:'npc-drop-body'},...[...choices.children].filter(child => child.tagName !== 'SUMMARY')));
                    for (const section of group?.querySelectorAll('.npc-plans-section:not(.npc-sec)') ?? []) {
                        section.classList.add('npc-tab-section','npc-sec');
                        const title = section.querySelector(':scope > .npc-plans-head > h3');
                        const hint = section.querySelector(':scope > .npc-plans-hint');
                        if (!title) continue;
                        const name = make('div',{class:'npc-sec-name'});
                        title.before(name); name.append(title,...[tipButton(title.textContent.trim(),hint)].filter(Boolean));
                    }
                };
                if (group) {
                    arrange();
                    new MutationObserver(arrange).observe(group,{childList:true,subtree:true});
                }
            }

            // Oghma map: one read-only card; its own title shows.
            {
                const group = extras.get('oghma-map');
                const arrange = () => {
                    const map = group?.querySelector('section.oghma-map:not(.npc-sec)');
                    if (!map) return;
                    map.classList.add('npc-tab-section','npc-sec');
                    const title = map.querySelector(':scope > h3');
                    if (title) {
                        title.classList.remove('visually-hidden');
                        const head = make('div',{class:'npc-tab-section-head npc-sec-head'},make('div',{class:'npc-sec-name'}));
                        title.before(head); head.firstChild.append(title);
                    }
                };
                if (group) {
                    arrange();
                    new MutationObserver(arrange).observe(group,{childList:true});
                }
            }

            // The header's save state: no unsaved changes, or how many tabs hold them.
            if (pageHeading && mode !== 'view') {
                const state = make('span',{class:'npc-save-state','data-npc-save-state':''});
                pageHeading.querySelector('.npc-editor-actions')?.before(state);
                paintSaveState = phase => {
                    const tabsDirty = [...buttons.values()].filter(button => !button.querySelector('.npc-tab-dirty').hidden).length;
                    state.textContent = phase === 'saving' ? 'Saving…' : phase === 'unknown' ? 'Save outcome unknown'
                        : tabsDirty ? 'Unsaved changes · '+tabsDirty+(tabsDirty === 1 ? ' tab' : ' tabs') : 'No unsaved changes';
                    state.classList.toggle('is-dirty',tabsDirty > 0 || phase === 'unknown');
                };
                paintSaveState(last.phase);
            }
        }
        return {
            // Recent Middle Term Memory: unsaved (a draft or a save not known to be stored) and held (its save is out or unknown).
            memoryDirty: () => memoryDirty(), memoryHeld: () => memoryHeld(),
            reveal, refresh, outcome,
            // True while a profile restore is being sent, has an unknown outcome or left this editor out of date: Save is held.
            restoreHeld: () => versionsHeld(),
            // True while Background Life On/Off or its Letters rule is being written (its own settings PATCH): Save is held until it is answered.
            settingHeld: () => Boolean(bglHeld()),
            profileSaveWitness: () => profileSaveWitness,
            setProfileSaveWitness: hash => { profileSaveWitness = hash; },
            // Saved provenance comes only from the existing voice preview GET (null when it failed).
            setVoiceInfo: info => { voiceInfo = info && typeof info === 'object' ? info : null; refresh(); },
            // The settings GET is being read (again): the saved Middle Term Memory and Auto Greeting status and Profile LLMs show Loading until it answers.
            setSettingsLoading: () => { for (const entry of settingToggles) entry.settings = undefined; llmConnectors = llmDiary = undefined; bglHostStarted = bglHostRead?.start() ?? null; refresh(); },
            // null: the read failed. Middle Term Memory, Auto Greeting and Profile LLMs take their saved values and sources from the same answer.
            setSettings: response => {
                for (const toggle of settingToggles) {
                    // Shared roleplay guidance and Context Selections read their own entries (Context Selections: a list, with the offered sections).
                    if (toggle.take) { toggle.take(response); continue; }
                    const entry = Array.isArray(response?.settings) ? response.settings.find(setting => setting?.key === toggle.key) : null;
                    const effective = entry?.effective;
                    toggle.settings = effective && typeof effective === 'object' && typeof effective.value === 'boolean' && typeof effective.source === 'string'
                        ? {effective,override:entry.override ?? null} : null;
                    // A read that lists the settings without this one means the server does not offer it here (an optional
                    // toggle hides); a failed read keeps what the last good read said.
                    if (entry) toggle.reported = true; else if (Array.isArray(response?.settings)) toggle.reported = false;
                }
                // Profile LLMs: every chat mode the read reports (an entry keyed by its own mode key, with a mode name), each
                // with the summary shape it is shown from; Standard must be among them.
                const connectors = response?.connectors;
                const summaryOk = connector => connector !== null && typeof connector === 'object' && typeof connector.source === 'string'
                    && (connector.connector_id === null || Number.isSafeInteger(connector.connector_id));
                const modeEntries = connectors && typeof connectors === 'object' ? Object.entries(connectors).filter(([key,connector]) => connector?.requested_mode === key
                    && typeof connector.mode_name === 'string' && connector.mode_name.trim() !== '') : [];
                const modesOk = modeEntries.some(([key]) => key === 'standard') && modeEntries.every(([,connector]) => summaryOk(connector));
                llmSlots = modesOk ? modeEntries.map(([key,connector]) => [key,key,connector.mode_name.trim(),key === 'standard' ? '\u{1F579}\u{FE0F}' : '\u{1F4AC}']) : [];
                llmConnectors = modesOk ? Object.fromEntries(modeEntries) : null;
                // Diary is optional: an older read without it shows no Diary.
                llmDiary = llmConnectors && Object.hasOwn(connectors,diarySlot[0]) ? (summaryOk(connectors[diarySlot[0]]) ? connectors[diarySlot[0]] : null) : undefined;
                // Background Life On/Off takes the same answer unless a newer read or write of its own came after it started.
                bglHostRead?.done(bglHostStarted,response); bglHostStarted = null;
                refresh();
            },
            // An acknowledged save that left the editor open shows the record as now stored; drafts are untouched.
            // voicePending: the voice preview is reading its settings again, so the connector shows Loading until it answers.
            setSaved: (record,voicePending = false) => {
                if (!saved || !form.isConnected) return;
                saved = record;
                if (voicePending) { voiceInfo = undefined; for (const entry of settingToggles) entry.settings = undefined; llmConnectors = llmDiary = undefined; }
                showTitle(); renderInfoData?.(); refresh();
            },
            // A plain-text note under the saved summary, such as a context read that failed; '' hides it.
            setSavedNote: text => { if (!savedNote) return; savedNote.textContent = text; savedNote.hidden = !text; },
        };
    };
    window.ChimNpcEditor = {mount};
})();
