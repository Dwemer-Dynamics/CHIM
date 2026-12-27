/**
 * Provides the metadata-driven browser client for the editing API.
 */
(() => {
    'use strict';

    const shell = document.querySelector('.shell');
    // Marked *text* and generated stage directions are edited in Global Settings > Prompt & Rechat > Inline narration
    // now; an old Player row link opens that row there (Global Settings never sends a link back, so this cannot loop).
    const movedPlayerRows = ['player.input_asterisks', 'player.respeech_stage_directions'];
    const movedPlayerLink = movedPlayerRows.find((key) => window.location.hash === '#player-voice-' + key.replace(/[^a-z0-9]+/gi, '-'));
    if (shell && movedPlayerLink && window.location.pathname === shell.dataset.uiBase + '/configuration'
        && new URLSearchParams(window.location.search).get('tab') === 'player') {
        window.location.replace(`${shell.dataset.uiBase}/configuration?tab=settings&settings_tab=prompt-rechat#setting-global-${movedPlayerLink.replace(/[^a-z0-9]+/gi, '-')}`);
        return;
    }
    // On desktop, an NPC opened from its card edits in a dialog over the same list; page and notifications then
    // point into the dialog. Direct links, reloads, Create and narrow screens keep the full-page editor.
    const listPage = document.querySelector('#page-content');
    let page = listPage;
    const activePage = () => page;
    // The HerikaServer shell's skip link (Player only) would set #main-content as the hash and re-route, losing a
    // draft or a playthrough page; like chim-shell.js, it moves focus to the content without changing the URL.
    if (shell && document.body.classList.contains('herika-pilot')) {
        document.querySelector('.herika-skip-link[href="#main-content"]')?.addEventListener('click', (event) => {
            event.preventDefault();
            const content = document.querySelector('#main-content');
            content?.focus();
            content?.scrollIntoView({ block: 'start' });
        });
    }
    const listNotifications = document.querySelector('#notifications');
    let notifications = listNotifications;
    const npcDialog = document.querySelector('#npc-editor-dialog');
    const npcDialogHost = npcDialog?.querySelector('[data-npc-dialog-host]');
    const npcDialogNotices = npcDialog?.querySelector('[data-npc-dialog-notifications]');
    const npcDialogWidth = window.matchMedia('(min-width: 1024px)');
    // npcListShown: the query of the NPC list painted in listPage, or null. npcCardOpened: the href of a card just activated.
    let npcListShown = null, npcCardOpened = null, npcDialogRecord = null;
    // The control a filter pill or the profile choice asks the redrawn NPC list to focus after it submits the search form.
    let npcFocusAfterSubmit = null;
    const apiBase = shell.dataset.apiBase;
    // The /api/v1 root of other APIs than the editing one, below the same folder as the UI.
    const apiRoot = shell.dataset.apiRoot;
    const uiBase = shell.dataset.uiBase;
    // npcSearchAll: the NPC search looks in every text column (link search=all) instead of the name alone.
    const state = { entities: [], entity: null, offset: 0, limit: 50, query: '', npcFilters: {}, npcProfile: '', npcLetter: '', npcSearchAll: false };
    // Each NPC list flag: its link name, how the list request asks for it, its pill label and the pill's hint. The first
    // three are stored columns. Middle-term memory and Auto Greeting keep NPCs whose own setting turns them on (inherited
    // values do not count), as on the donor; Created here keeps NPCs with no registered game actor.
    const npcFilters = [
        // The fifth entry is old CHIM's glyph for the pill; it is not drawn, as emoji stay in navigation only.
        ['favorite',params => params.set('filter[npc_favorite]','1'),'Favorites','','⭐'],
        ['dynamic',params => params.set('filter[dynamic_profile]','1'),'Dynamic Profile','','♻️'],
        ['locked',params => params.set('filter[lock_profile]','1'),'Locked','','🔒'],
        ['middle_term',params => params.append('npc_own[]','middle_term'),'Recollections','NPCs whose own setting turns Recollections on (inherited values do not count)','📃'],
        ['auto_greeting',params => params.append('npc_own[]','auto_greeting'),'Auto Greeting','NPCs whose own setting turns Auto Greeting on (inherited values do not count)','👋'],
        ['created',params => params.set('npc_unbound','1'),'Created Here','NPCs with no game actor: created or imported in this editor','🧬'],
    ];
    let playerChoices = [];
    let playerChoicesCapped = false;
    // The playthrough whose View button regains focus when the generic browser is reopened from Settings > Player.
    let playthroughOpener = '';
    const isPlayerView = () => window.location.pathname === uiBase + '/configuration'
        && new URLSearchParams(window.location.search).get('tab') === 'player'
        && !window.location.hash.startsWith('#entity/');
    // A response may paint the page only if no newer navigation has started.
    let pageToken = 0;

    // Connector and profile record IDs stay in values, keys and links only. A connector reads as its label, an unnamed
    // one by its model or driver; an unnamed profile reads as such. NPC, event and other record numbers are unchanged.
    const cleanLabel = (value) => typeof value === 'string' ? value.trim() : '';
    const connectorTitle = (item) => cleanLabel(item?.label) || (cleanLabel(item?.model) || cleanLabel(item?.driver)
        ? 'Unnamed · ' + (cleanLabel(item?.model) || cleanLabel(item?.driver)) : 'Unnamed connector');
    const connectorOption = (item) => connectorTitle(item) + (cleanLabel(item?.label) && cleanLabel(item?.model) ? ' · ' + cleanLabel(item.model) : '');
    const profileTitle = (item) => cleanLabel(item?.label) || 'Unnamed profile';
    const keyTitle = (item) => cleanLabel(item?.label) || 'Unnamed shared key';
    // Edit-API entities whose generic list and form hide the record ID and raw connector or key references.
    const namedRecordEntities = ['llm-connector', 'tts-connector', 'stt-connector', 'itt-connector', 'music-connector', 'profile'];
    const hiddenReferenceField = (entity, field) => namedRecordEntities.includes(entity?.name)
        && (field.name === 'id' || field.name === 'api_badge_id' || (entity.name === 'profile' && /_connector_id$|^llm_[a-z]+_id$|^llm_fallback_id$/.test(field.name)));
    const escapeHtml = (value) => String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');

    const notify = (message, kind = 'error') => {
        notifications.innerHTML = `<div class="${kind}">${escapeHtml(message)}</div>`;
    };

    const clearNotification = () => { notifications.innerHTML = ''; };
    // A stored time as every page shows it: "Dec 21, 2026 5:58 PM", in the viewer's zone.
    const shownDateTime = (value) => {
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return String(value);
        return date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'});
    };

    const request = async (path = '', options = {}) => {
        const response = await fetch(`${apiBase}${path}`, {
            headers: { 'Accept': 'application/json', ...(options.body ? { 'Content-Type': 'application/json' } : {}) },
            ...options,
        });
        const body = await response.json().catch(() => ({}));
        if (!response.ok) {
            // The status tells a refusal (4xx) from a failure whose outcome is unknown (5xx).
            throw Object.assign(new Error(body.error || `The API returned HTTP ${response.status}.`), { status: response.status });
        }
        return body;
    };

    const operationAllowed = (entity, operation) => !(entity.name === 'npc' && operation === 'create') && (entity.operations || []).includes(operation);

    const keyPath = (entity, item) => entity.key
        .map((key) => encodeURIComponent(String(item[key])))
        .join('/');

    const renderNavigation = () => {
        // Player (playthroughs) has its own tab in the CHIM row (entity playthrough), in both shells.
        // In the HerikaServer shell (Player page only) another editor opened there marks its own tab when it has one,
        // else Player stays marked.
        const herikaTabs = [...document.querySelectorAll('body.herika-pilot .config-navigation [data-entity]')];
        const playthroughPage = isPlayerView() || state.entity?.name === 'playthrough';
        let current = playthroughPage ? 'playthrough' : state.entity?.name;
        if (herikaTabs.length && !herikaTabs.some((link) => link.dataset.entity === current)) current = 'playthrough';
        document.querySelectorAll('.config-navigation [data-entity]').forEach((link) => {
            const active = link.dataset.entity === current;
            link.classList.toggle('active', active);
            if (active) link.setAttribute('aria-current', 'page');
            else link.removeAttribute('aria-current');
        });
        document.querySelectorAll('.config-navigation .tab-group').forEach((group) => {
            group.classList.toggle('active', !!group.querySelector('.active'));
        });
    };

    // Keep the paged NPC list in its record URL so Back, Cancel and reload retain the same search.
    const npcListParams = () => new URLSearchParams({ offset: String(state.offset), q: state.query, ...state.npcFilters, ...(state.npcProfile ? {profile:state.npcProfile} : {}), ...(state.npcLetter ? {letter:state.npcLetter} : {}), ...(state.npcSearchAll ? {search:'all'} : {}) }).toString();
    const validNpcProfileFilter = value => value === '' || (/^[1-9][0-9]{0,9}$/.test(value) && Number(value) <= 2147483647);
    // Profile names seen on profile choice pages already read this session; cards never fetch names of their own.
    const npcProfileNames = new Map();
    const npcProfileText = id => {
        if (id === null || id === undefined || id === '') return 'Global';
        const name = npcProfileNames.get(String(id));
        return name || 'Profile #'+id;
    };
    // Stored card flags as labelled chips, so each state reads as text and not only as a glyph or colour.
    const npcCardFlags = (item, showFavorite) => {
        const flags = [];
        if (showFavorite && Number(item.npc_favorite) === 1) flags.push(['favorite','★','Favorite']);
        if (Number(item.lock_profile) === 1) flags.push(['locked','🔒','Locked']);
        if (Number(item.dynamic_profile) === 1) flags.push(['dynamic','♻️','Dynamic profile']);
        return flags.length ? `<p class="npc-flags">${flags.map(([key,glyph,text]) => `<span class="npc-flag npc-flag-${key}"><span aria-hidden="true">${glyph}</span> ${text}</span>`).join('')}</p>` : '';
    };
    // Race art from HerikaServer ui/images/races. The donor notice is in assets/npc-races/LICENSE-HerikaServer. Aliases follow its
    // chimNpcManagerPortraitUrl and npc_master race resolver, keyed to the bundled file names. Game race
    // editor IDs such as "OrcRace" or "KhajiitRaceVampire" reduce to the same key. Anything else keeps the default art,
    // including Dark Elf, Imperial, Nord, Redguard and Wood Elf NPCs, which have no bundled race art.
    const npcRaceArtFiles = new Map(Object.entries({
        argonian:'argonian', breton:'breton',
        orc:'orc', orsimer:'orc', khajiit:'khajit', khajit:'khajit',
        highelf:'highelf', altmer:'highelf',
    }));
    // Reserve a square for lazy loading. The card link already names the NPC.
    const npcRaceArt = race => {
        const label = typeof race === 'string' ? race.trim() : '';
        const key = /^[a-z0-9][a-z0-9 _-]*$/i.test(label)
            ? label.toLowerCase().replace(/[^a-z0-9]+/g, '').replace(/(?:race(?:child|vampire)*|vampire)$/, '')
            : '';
        const file = npcRaceArtFiles.get(key);
        const source = file ? `src="${uiBase}/assets/npc-races/${file}.png" data-npc-race-art="${file}"` : `src="${uiBase}/assets/npc-default.png"`;
        return `<img class="npc-race-art" ${source} width="140" height="140" alt="" loading="lazy" decoding="async">`;
    };
    // The portrait picked in the Soulgaze gallery (portrait_image_id), else the race art. Gallery files are served to
    // the server, and a browser falls back to the race art when the picture does not load.
    const npcPortrait = item => {
        const id = typeof item.portrait_image_id === 'string' && /^[0-9a-f-]{36}$/.test(item.portrait_image_id) ? item.portrait_image_id : '';
        if (!id) return npcRaceArt(item.portrait_race);
        const fallback = npcRaceArt(item.portrait_race).match(/src="([^"]+)"/)?.[1] || `${uiBase}/assets/npc-default.png`;
        return `<img class="npc-race-art npc-portrait" onload="this.classList.toggle('saved-headshot',(this.naturalWidth===768 || this.naturalWidth===576) &amp;&amp; this.naturalHeight===768)" src="${apiRoot}/gallery/file/${id}?npc_portrait=1" data-fallback="${escapeHtml(fallback)}" onerror="this.onerror=null;this.src=this.dataset.fallback" width="140" height="140" alt="" loading="lazy" decoding="async">`;
    };
    // The card's Race line, read from the same stored actor race: an editor ID such as "DarkElfRaceVampire" reads as
    // "Dark Elf (vampire)". Anything that is not a plain race ID, or no agreed race, shows no line.
    const npcRaceLabel = race => {
        const label = typeof race === 'string' ? race.trim() : '';
        if (!/^[a-z][a-z0-9 _-]*$/i.test(label)) return '';
        const vampire = /vampire$/i.test(label);
        const base = label.replace(/(?:race(?:child|vampire)*|vampire)$/i, '').replace(/[_-]+/g, ' ')
            .replace(/([a-z])([A-Z])/g, '$1 $2').replace(/\s+/g, ' ').trim();
        if (!base) return '';
        return vampire ? `${base} (vampire)` : base;
    };
    // The NPC list's Profile choice opens as a panel; Escape or a click outside closes it, as on the other library pages.
    document.addEventListener('click', (event) => {
        for (const open of document.querySelectorAll('.npc-toolbar details[open]')) if (!open.contains(event.target)) open.open = false;
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        const open = event.target instanceof Element ? event.target.closest('.npc-toolbar details[open]') : null;
        if (!open) return;
        event.preventDefault();
        open.open = false;
        open.querySelector(':scope > summary')?.focus();
    });
    // A race image that fails to load falls back once to the default art.
    document.addEventListener('error', (event) => {
        const image = event.target;
        if (!(image instanceof HTMLImageElement) || !image.matches('img.npc-race-art[data-npc-race-art]')) return;
        image.removeAttribute('data-npc-race-art');
        image.src = `${uiBase}/assets/npc-default.png`;
    }, true);
    const showNpcProfileNames = () => {
        for (const label of document.querySelectorAll('.npc-card [data-npc-profile-label]')) label.textContent = npcProfileText(label.dataset.npcProfileLabel);
    };

    // Reads the names of the profiles the shown NPC cards use, so a card never shows a placeholder for its profile.
    const loadNpcProfileNames = async (items, current) => {
        const ids = [...new Set(items.map(item => item.profile_id).filter(id => Number.isSafeInteger(Number(id)) && Number(id) > 0).map(String))]
            .filter(id => !npcProfileNames.has(id));
        await Promise.all(ids.map(async id => {
            try {
                const answer = await request('/profile/'+encodeURIComponent(id));
                if (answer?.item && String(answer.item.id) === id) npcProfileNames.set(id,profileTitle(answer.item));
            } catch { /* The card keeps "Profile #id". */ }
        }));
        if (current()) showNpcProfileNames();
    };
    // Profile pages are read only when opened, and never replace the current draft selection.
    const bindNpcProfileChoices = (token, suppliedDetails = null, recordControl = null) => {
        const details = suppliedDetails || page.querySelector('[data-npc-profiles]'), select = details.querySelector('select'), status = details.querySelector('[role="status"]');
        const previous = details.querySelector('[data-prev]'), next = details.querySelector('[data-next]'), refresh = details.querySelector('[data-refresh]');
        let offset = 0, total = 0, reading = false, loaded = false;
        const current = () => token === pageToken && details.isConnected;
        const editable = () => !recordControl || !recordControl.disabled;
        const controls = () => { previous.disabled = reading || !editable() || offset === 0; next.disabled = reading || !editable() || offset+50 >= total; refresh.disabled = reading || !editable(); if (recordControl) select.disabled = !editable(); };
        const emptyLabel = recordControl ? 'Global' : 'Any profile';
        const syncSelection = () => {
            if (!recordControl || !current()) return;
            const value = recordControl.value;
            for (const option of select.querySelectorAll('[data-current-pinned]')) {
                if (option.value !== value) option.remove();
                else option.textContent = npcProfileText(value);
            }
            if (value && ![...select.options].some(option => option.value === value)) {
                const option = document.createElement('option'); option.value = value;
                option.setAttribute('data-current-pinned','');
                option.textContent = npcProfileText(value); select.append(option);
            }
            select.value = value;
        };
        const load = async (requested = 0, repositioned = false) => {
            if (!current() || reading || !editable()) return;
            reading = true; controls(); status.textContent = 'Loading profile choices…';
            try {
                const result = await request('/profile?'+new URLSearchParams({limit:'50',offset:String(requested),order:'id'}));
                if (!current()) return;
                if (!Number.isSafeInteger(result.total) || result.total < 0 || result.limit !== 50 || result.offset !== requested || !Array.isArray(result.items) || result.items.length !== Math.min(50,Math.max(0,result.total-requested))) throw new Error('The complete profile choice page could not be verified.');
                if (result.total > 0 && requested >= result.total) {
                    if (repositioned) throw new Error('Profile choices changed. Refresh Profiles to restart.');
                    reading = false; return await load(Math.floor((result.total-1)/50)*50,true);
                }
                let prior = 0;
                for (const profile of result.items) {
                    if (!profile || !Number.isSafeInteger(profile.id) || profile.id > 2147483647 || profile.id <= prior || (profile.label !== null && typeof profile.label !== 'string')) throw new Error('Profile choice identities could not be verified.');
                    prior = profile.id;
                }
                const selected = recordControl ? recordControl.value : select.value, label = [...select.options].find(option => option.value === selected)?.textContent || npcProfileText(selected);
                const pinned = selected !== '' && !result.items.some(profile => String(profile.id) === selected);
                select.innerHTML = '<option value="">'+emptyLabel+'</option>' + (pinned ? `<option data-current-pinned value="${escapeHtml(selected)}">${escapeHtml(label)}</option>` : '')
                    + result.items.map(profile => `<option value="${profile.id}">${escapeHtml(profileTitle(profile))}</option>`).join('');
                select.value = selected; offset = result.total ? requested : 0; total = result.total; loaded = true;
                for (const profile of result.items) npcProfileNames.set(String(profile.id),profileTitle(profile));
                showNpcProfileNames();
                status.textContent = (total ? (offset+1)+'–'+(offset+result.items.length)+' of '+total+' profiles · ID ascending' : 'No profiles in the catalog.')
                    + (pinned ? ' Selected ID retained outside this page; its current existence is not verified by this page.' : '');
            } catch (error) { if (current()) status.textContent = error.message+' Previous choices and selection are kept. Refresh Profiles to retry.'; }
            finally { if (current()) { reading = false; controls(); } }
        };
        details.addEventListener('toggle',() => { if (details.open && !loaded) load(); });
        previous.addEventListener('click',() => { if (offset > 0) load(Math.max(0,offset-50)); });
        next.addEventListener('click',() => { if (offset+50 < total) load(offset+50); });
        refresh.addEventListener('click',() => load(0));
        if (recordControl) {
            syncSelection();
            // A profile off the loaded choice pages is named by its own read, so the picker never shows a placeholder.
            loadNpcProfileNames([{profile_id: recordControl.value}], current).then(syncSelection);
            recordControl.addEventListener('input',syncSelection);
            select.addEventListener('change',() => {
                if (!current() || !editable() || !validNpcProfileFilter(select.value)) return;
                recordControl.value = select.value;
                recordControl.dispatchEvent(new Event('input',{bubbles:true}));
            });
        }
        controls();
        return {refresh:controls};
    };

    const displayValue = (value) => {
        if (value === null || value === undefined) return '';
        if (typeof value === 'object') return JSON.stringify(value);
        return String(value);
    };

    // Longest text a list cell shows; the full value is in View or Edit.
    const PREVIEW_LENGTH = 100;

    const previewValue = (value) => {
        const characters = Array.from(displayValue(value).replace(/\s+/g, ' ').trim());
        return characters.length > PREVIEW_LENGTH ? `${characters.slice(0, PREVIEW_LENGTH - 1).join('')}…` : characters.join('');
    };

    // Long text columns and JSON are edited in a multiline box sized to the text.
    const isMultiline = (field) => field.type === 'json' || field.db_type === 'text';

    const textRows = (text, minimum = 4) => Math.min(20, Math.max(minimum, text.split('\n').length + Math.ceil(text.length / 90)));

    // Deleting an Oghma addition removes only the author's text, unless the topic is the author's own.
    const deleteWording = (entity, item) => {
        if (entity.name === 'npc') {
            return {
                label: 'Delete NPC',
                question: `Delete ${item.canonical_name || 'this NPC'}? This deletes the NPC record and associated data, including actor links and saved history. The assigned shared profile is not deleted. Lock This NPC does not prevent deletion. This cannot be undone.`
            };
        }
        if (entity.name !== 'oghma-custom') {
            return { label: 'Delete', question: 'Delete this record? This cannot be undone.' };
        }
        if (item.kind === 'custom_only') {
            return { label: 'Delete topic', question: 'Delete this topic of your own? NPCs will not draw on it in future replies. Past dialogue and logged prompts are not changed. This cannot be undone.' };
        }
        return { label: 'Delete all additions', question: 'Delete all your additions to this topic? The original article stays as it is.' };
    };

    const visibleFields = (entity) => (entity.fields || []).filter((field) => !field.write_only);

    // The Player page shows three short cards: Character (this playthrough), Diary (the loaded playthrough) and Voice
    // (every playthrough). Only this page edits the player.* voice settings; Settings > Connectors no longer shows them.
    const playerVoiceSection = '<section class="panel player-voice-defaults" aria-labelledby="player-voice-title">'
        + '<h2 id="player-voice-title">Voice</h2>'
        + '<p class="muted player-card-note">Used in every save. Each setting saves on its own.</p>'
        + `<p class="muted player-card-note" data-player-inline-link>Marked *text* and stage directions in your own speech are set in <a href="${escapeHtml(uiBase)}/configuration?tab=settings&amp;settings_tab=prompt-rechat#group-global-prompt-rechat-Your-speech">Conversations › Player Voice</a>.</p>`
        + '<div id="player-voice"><p class="muted" role="status">Loading voice settings…</p></div></section>';
    // Every Player page state opens with the same short title. The character name under it is read-only game data.
    // Its actions box gets Export and Import once the Voice card has read its settings (renderPlayerVoice).
    const playerHeading = (name = '') => '<div class="page-header chim-page-head player-page-head"><h1 class="chim-page-head-title" tabindex="-1">Player</h1>'
        + '<p class="chim-page-head-note">Your character in each save: stats, diary and voice</p>'
        + `<p class="player-name" id="player-name"${name ? '' : ' hidden'}>${escapeHtml(name)}</p>`
        + '<div class="chim-page-head-actions" data-player-transfer></div></div>'
        + '<p class="muted player-transfer-status" role="status" data-player-transfer-status></p>';
    // The installation's player name (shell data-player-name) stands in only for an active or unknown playthrough.
    const shellPlayerName = () => String(shell.dataset.playerName || '').trim();

    // In game: read-only stats, equipment, inventory and skills of the current loaded session (GET {apiRoot}/player-summary).
    const playerGameSection = '<section class="panel player-game" aria-labelledby="player-game-title">'
        + '<div class="background-heading"><h2 id="player-game-title">Stats and Inventory</h2><span class="player-card-meta">'
        + '<span class="muted" id="player-game-status" role="status">Loading…</span>'
        + '<button type="button" class="player-link-button" id="player-game-refresh" disabled>Refresh</button></span></div>'
        + '<div class="player-game-grid" id="player-game-body" hidden></div>'
        + '<details class="player-journal-stats" hidden><summary>Skyrim statistics</summary>'
        + '<ul class="player-game-list player-game-scroll"></ul></details></section>';
    const gameNumber = (value) => typeof value === 'number' && Number.isFinite(value);
    const gameCount = (value) => (Number.isSafeInteger(value) && value >= 0 ? value : null);
    const gameShow = (value) => Math.round(value).toLocaleString();
    const gameMissing = (text = 'Not reported') => `<p class="muted player-game-missing">${escapeHtml(text)}</p>`;
    const gameBlock = (title, inner) => `<div class="player-game-block"><h3>${escapeHtml(title)}</h3>${inner}</div>`;
    const gameStats = (stats) => {
        if (!stats || typeof stats !== 'object' || Array.isArray(stats)) return gameMissing();
        const level = gameNumber(stats.level)
            ? `<li><span>Level</span><strong>${gameShow(stats.level)}</strong></li>`
            : '<li><span>Level</span><span class="muted">Not reported</span></li>';
        const meters = [['health', 'Health'], ['magicka', 'Magicka'], ['stamina', 'Stamina']].map(([key, label]) => {
            const value = stats[key];
            if (!value || typeof value !== 'object' || !gameNumber(value.current) || !gameNumber(value.maximum) || value.maximum <= 0) {
                return `<li><span>${label}</span><span class="muted">Not reported</span></li>`;
            }
            const share = Math.max(0, Math.min(100, (value.current / value.maximum) * 100));
            return `<li class="player-game-meter is-${key}"><span>${label}</span><strong>${gameShow(value.current)} / ${gameShow(value.maximum)}</strong>`
                + `<span class="player-game-bar" aria-hidden="true"><span style="width:${share.toFixed(1)}%"></span></span></li>`;
        }).join('');
        return `<ul class="player-game-list player-game-stats">${level}${meters}</ul>`;
    };
    const gameItems = (inventory) => (inventory && typeof inventory === 'object' && Array.isArray(inventory.items)
        ? inventory.items.filter((entry) => entry && typeof entry === 'object' && typeof entry.name === 'string' && entry.name.trim() !== '')
        : null);
    const gameItemRows = (entries) => entries.map((entry) => {
        const count = gameCount(entry.count);
        return `<li><span>${escapeHtml(entry.name)}</span>${count !== null && count !== 1 ? `<span class="muted">×${count.toLocaleString()}</span>` : ''}</li>`;
    }).join('');
    const gameEquipped = (items, truncated) => {
        if (!items) return gameMissing();
        const worn = items.filter((entry) => entry.equipped === true);
        return worn.length ? `<ul class="player-game-list">${gameItemRows(worn)}</ul>` : gameMissing(truncated ? 'No equipment in the partial list' : 'Nothing equipped');
    };
    const gameInventory = (inventory, items) => {
        if (!items) return gameMissing();
        const gold = gameNumber(inventory.gold) ? `<p class="player-game-gold"><span>Gold</span><strong>${gameShow(inventory.gold)}</strong></p>` : '';
        return gold + (items.length ? `<ul class="player-game-list player-game-scroll">${gameItemRows(items)}</ul>` : gameMissing('Empty'))
            + (inventory.truncated === true ? '<p class="muted player-game-missing">Partial list</p>' : '');
    };
    const gameSkills = (skills) => {
        if (!Array.isArray(skills)) return gameMissing();
        const rows = skills.filter((entry) => entry && typeof entry === 'object' && typeof entry.name === 'string' && entry.name.trim() !== '')
            .map((entry) => {
                const current = gameNumber(entry.current) ? entry.current : null;
                const base = gameNumber(entry.base) ? entry.base : null;
                const shown = current ?? base;
                const note = current !== null && base !== null && Math.round(base) !== Math.round(current) ? `<span class="muted">base ${gameShow(base)}</span>` : '';
                return `<li><span>${escapeHtml(entry.name)}</span>${note}<strong>${shown === null ? '–' : gameShow(shown)}</strong></li>`;
            });
        return rows.length ? `<ul class="player-game-list player-game-scroll player-game-skills">${rows.join('')}</ul>` : gameMissing('None reported');
    };
    // Reads the summary of the chosen playthrough; a late answer for a page or read left since is ignored.
    const renderPlayerGame = (root, item, token) => {
        const section = root.querySelector('.player-game');
        const nameView = root.querySelector('#player-name');
        if (!section) return;
        const status = section.querySelector('#player-game-status');
        const refresh = section.querySelector('#player-game-refresh');
        const body = section.querySelector('#player-game-body');
        const playthroughId = String(item.playthrough_id);
        const fallbackName = item.active === false ? '' : shellPlayerName();
        const showName = (name) => {
            if (!nameView) return;
            nameView.textContent = name;
            nameView.hidden = name === '';
        };
        const journal = section.querySelector('.player-journal-stats');
        // The existing Skyrim stats endpoint reads saved journal counters for this load even without a game socket.
        const readJournal = async (mine) => {
            try {
                const response = await fetch(apiRoot + '/skyrim/stats?' + new URLSearchParams({ playthrough_id: playthroughId }), {
                    headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store',
                });
                if (!response.ok) return;
                const snapshot = await response.json();
                if (token !== pageToken || mine !== reading || !section.isConnected
                    || snapshot?.playthrough_id !== playthroughId || !snapshot.captured_at
                    || !snapshot.counters || Array.isArray(snapshot.counters) || typeof snapshot.counters !== 'object') return;
                const rows = Object.entries(snapshot.counters).filter(([, value]) =>
                    gameCount(value) !== null || (typeof value === 'string' && value.trim()));
                journal.querySelector('ul').innerHTML = rows.map(([label, value]) =>
                    '<li><span>' + escapeHtml(label) + '</span><strong>'
                    + escapeHtml(typeof value === 'number' ? gameShow(value) : value) + '</strong></li>').join('');
                journal.hidden = rows.length === 0;
            } catch {
                // Journal counters are optional. A server without the endpoint can still show live stats.
            }
        };
        let reading = 0;
        const load = async () => {
            const mine = ++reading;
            journal.hidden = true;
            void readJournal(mine);
            refresh.disabled = true;
            section.setAttribute('aria-busy', 'true');
            status.className = 'muted';
            status.textContent = 'Loading…';
            let reply = null, failure = '';
            try {
                const response = await fetch(`${apiRoot}/player-summary?${new URLSearchParams({ playthrough_id: playthroughId })}`, {
                    headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store',
                });
                reply = await response.json().catch(() => null);
                if (response.status === 403) failure = 'Refused by the server.';
                else if (!response.ok) failure = (reply && typeof reply.error === 'string' && reply.error) || `HTTP ${response.status}`;
            } catch {
                failure = 'The server could not be reached.';
            }
            if (token !== pageToken || mine !== reading || !section.isConnected) return;
            refresh.disabled = false;
            section.removeAttribute('aria-busy');
            const summary = !failure && reply && typeof reply === 'object' && !Array.isArray(reply) ? reply : null;
            const summaryState = summary?.state;
            if (!failure && !['available', 'inactive', 'unavailable'].includes(summaryState)) failure = 'Unexpected reply.';
            const reportedName = summary && typeof summary.name === 'string' ? summary.name.trim() : '';
            showName(reportedName || (summaryState === 'inactive' ? '' : fallbackName));
            body.hidden = summaryState !== 'available' || Boolean(failure);
            if (failure) {
                status.className = 'error-text';
                status.textContent = `Game data could not be read. ${failure}`;
                return;
            }
            if (summaryState !== 'available') {
                status.textContent = summaryState === 'inactive' ? 'Not loaded in the game' : 'Game data unavailable';
                body.innerHTML = '';
                return;
            }
            status.textContent = 'Current session';
            const items = gameItems(summary.inventory);
            body.innerHTML = gameBlock('Stats', gameStats(summary.stats))
                + gameBlock('Equipped', gameEquipped(items, summary.inventory?.truncated === true))
                + gameBlock('Inventory', gameInventory(summary.inventory, items))
                + gameBlock('Skills', gameSkills(summary.skills));
        };
        refresh.addEventListener('click', load);
        showName(fallbackName);
        load();
    };

    // The generic playthrough browser and Settings > Player link to each other only through these same-app routes.
    // The browser page, search and opened record travel as validated values, never as a caller-supplied URL.
    const validPlaythroughId = value => typeof value === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
    const readPlaythroughBrowse = (params, prefix = '') => {
        const offset = params.get(prefix + 'offset') || '0', query = (params.get(prefix + 'q') || '').trim();
        return {
            offset: /^(?:0|[1-9][0-9]{0,8})$/.test(offset) && Number(offset) % state.limit === 0 ? Number(offset) : 0,
            query,
        };
    };
    // Ordinary generic lists keep their page and search in the hash (#entity/{name}?offset=&q=), as donor pages keep
    // theirs in the URL. NPC, playthrough (Player browse) and Global settings keep their own state and are left out.
    const genericBrowsable = (entity) => Boolean(entity) && !['npc', 'playthrough', 'config'].includes(entity.name);
    const readGenericBrowse = (params) => {
        const offset = params.get('offset') || '0';
        const number = /^(?:0|[1-9][0-9]{0,15})$/.test(offset) ? Number(offset) : 0;
        return { offset: Number.isSafeInteger(number) ? Math.floor(number / state.limit) * state.limit : 0, query: (params.get('q') || '').trim() };
    };
    const genericBrowseQuery = () => {
        const params = new URLSearchParams();
        if (state.offset) params.set('offset', String(state.offset));
        if (state.query) params.set('q', state.query);
        const text = params.toString();
        return text ? `?${text}` : '';
    };
    // Hash path segments as route() reads them. A runtime (FF) actor has no plugin: its key is the refid and an empty
    // plugin, so the trailing empty segment is kept for exactly that shape. A missing plugin still opens the list.
    const hashRouteParts = (hashPath) => {
        const parts = hashPath.split('/').filter(Boolean);
        if (/^entity\/npc-actor\/FF[0-9A-F]{6}\/$/.test(hashPath)) parts.push('');
        return parts;
    };
    const genericListHash = (entity) => `#entity/${encodeURIComponent(entity.name)}${genericBrowseQuery()}`;
    // The browse state the Player page was opened with, kept so Browse all playthroughs returns to the same page.
    const playerBrowse = () => readPlaythroughBrowse(new URLSearchParams(window.location.search), 'browse_');
    const playthroughBrowserHref = (browse = playerBrowse(), opener = '') => {
        const params = new URLSearchParams({ offset: String(browse.offset), q: browse.query });
        if (validPlaythroughId(opener)) params.set('opener', opener);
        return `${uiBase}/configuration?tab=player#entity/playthrough?${params}`;
    };
    let playerPanelScrolled = false;
    const playerPlaythroughHref = (playthroughId, browse) => `${uiBase}/configuration?${new URLSearchParams({
        tab: 'player', playthrough: playthroughId, browse_offset: String(browse.offset), browse_q: browse.query,
    })}`;
    const browsePlaythroughsLink = () => `<a href="${escapeHtml(playthroughBrowserHref())}">Saves</a>`;

    // Every save is named by the shared save label (save-label.js): the save name, else the character name, else
    // "New game", with race, level, day and last played as detail.
    const playthroughLabels = (choices) => choices.map((entry) => window.SaveLabel.full(entry));

    // The character facts the game reported, read-only. The player's name cannot be changed here. The save ID sits under Details.
    const playerSaveDetails = (save) => {
        const facts = [['Character', save.character_name], ['Race', save.character_race],
            ['Level', Number.isInteger(save.character_level) && save.character_level > 0 ? String(save.character_level) : ''],
            ['Voice', save.character_voice_type]];
        return `<div class="player-save-details">
            <dl class="player-save-facts" aria-label="From the game (read-only)">
                ${facts.map(([term, value]) => `<div><dt>${term}</dt><dd>${escapeHtml(value || 'Not reported yet')}</dd></div>`).join('')}
            </dl>
            <p class="muted player-save-source">From the game.</p>
            <details class="save-scope-details"><summary>Details</summary><span class="mono">Save ID: ${escapeHtml(save.playthrough_id)}</span></details>
        </div>`;
    };

    // All saves (Player > All saves): one card per save with what the game reported, and Open to see it on the Player page.
    // Times are shown in the viewer's own zone; raw IDs and internal columns stay out of the list.
    const savesListHtml = (items, total) => {
        const browse = { offset: state.offset, query: state.query };
        // The save you are playing now leads the page; the rest keep the server's newest-first order.
        const ordered = [...items.filter((item) => item.active === true), ...items.filter((item) => item.active !== true)];
        const cards = ordered.map((item) => {
            const id = String(item.playthrough_id);
            const played = item.last_played_at ? new Date(item.last_played_at) : null;
            const place = typeof item.last_location === 'string' && item.last_location.trim()
                ? `<span>${escapeHtml(item.last_location.trim())}</span>` : '';
            // Same wording as the shared save label ("last played 4 minutes ago"); capitalised only when it starts the line.
            const playedLead = place ? 'last played' : 'Last played';
            const playedText = played && !Number.isNaN(played.getTime())
                ? `<span title="${escapeHtml(shownDateTime(played))}">${playedLead} ${escapeHtml(window.SaveLabel.relative(item.last_played_at))}</span>` : '';
            const facts = [place, playedText].filter(Boolean).join('<span aria-hidden="true"> · </span>');
            return `<li class="saves-card${item.active === true ? ' is-active' : ''}" data-save-row="${escapeHtml(id)}">
                <div class="saves-card-main">
                    <p class="saves-card-title"><img class="player-thumbnail" alt="" loading="lazy" data-fallback="${escapeHtml(uiBase)}/assets/npc-default.png" onerror="this.onerror=null;this.src=this.dataset.fallback" src="${escapeHtml(apiBase)}/gallery/player/${escapeHtml(item.playthrough_id)}?thumbnail=1"><strong>${escapeHtml(window.SaveLabel.name(item))}</strong>${item.active === true ? ' <span class="player-tag is-active">Playing now</span>' : ''}</p>
                    ${item.label_detail ? `<p class="saves-card-detail">${escapeHtml(item.label_detail)}</p>` : ''}
                    ${facts ? `<p class="muted saves-card-facts">${facts}</p>` : ''}
                </div>
                <a class="button btn-secondary saves-open" data-save-open="${escapeHtml(id)}" href="${escapeHtml(playerPlaythroughHref(id, browse))}"
                    aria-label="Open ${escapeHtml(window.SaveLabel.name(item))} in Player">Open In Player</a>
            </li>`;
        }).join('');
        return `<div class="page-header chim-page-head player-page-head"><h1 class="chim-page-head-title" tabindex="-1">Saves</h1>
                <p class="chim-page-head-note">Every save CHIM knows. Open one to see its character, diary and books.</p>
                <div class="chim-page-head-actions"><a class="button btn-secondary" href="${escapeHtml(uiBase)}/configuration?tab=player">Back To Player</a></div></div>
            <section class="panel saves-panel" aria-label="Saves">
                <div class="saves-toolbar">
                    <form id="search-form" class="saves-search" role="search">
                        <label><span class="visually-hidden">Search saves</span><input name="q" value="${escapeHtml(state.query)}" placeholder="Search by name or place" aria-label="Search saves"></label>
                        <button type="submit" class="secondary">Search</button>
                        ${state.query ? '<button class="secondary" type="button" id="clear-search">Clear</button>' : ''}
                    </form>
                    <label class="save-scope-empty" data-empty-toggle hidden><input type="checkbox"> Show empty saves</label>
                </div>
                ${items.length ? `<ul class="saves-list">${cards}</ul>`
                    : `<p class="muted">${state.query ? 'No save matches that search.' : 'No saves yet. Load a game in Skyrim to start one.'}</p>`}
                <div class="pagination">
                    <button class="secondary" id="previous-page" ${state.offset === 0 ? 'disabled' : ''}>Previous</button>
                    <span data-saves-range>${items.length ? `${state.offset + 1}–${state.offset + items.length} of ${total}` : `0 of ${total || 0}`}</span>
                    <button class="secondary" id="next-page" ${(state.offset + items.length >= (total || 0)) ? 'disabled' : ''}>Next</button>
                </div>
            </section>`;
    };

    // As on Home, inactive saves with no save point and fewer than 5 events stay hidden behind Show Empty Saves
    // (save-label.js); a single page then names the saves shown, a paged list keeps its range.
    const hideEmptySaveCards = (items, total, token) => {
        const toggle = page.querySelector('[data-empty-toggle]'), range = page.querySelector('[data-saves-range]');
        if (!toggle || !range || !window.SaveLabel?.emptySaves) return;
        const showEmpty = toggle.querySelector('input'), base = range.textContent;
        window.SaveLabel.emptySaves(apiBase).then((empty) => {
            if (token !== pageToken) return;
            const cards = items.filter((item) => item.active !== true && empty.has(item.playthrough_id))
                .map((item) => page.querySelector(`li[data-save-row="${CSS.escape(String(item.playthrough_id))}"]`)).filter(Boolean);
            toggle.hidden = cards.length === 0;
            const paint = () => {
                cards.forEach((card) => { card.hidden = !showEmpty.checked; });
                range.textContent = base;
                if (!cards.length || showEmpty.checked) return;
                const shown = items.length - cards.length;
                const lead = total > items.length ? base : `${shown} ${shown === 1 ? 'save' : 'saves'} shown`;
                range.textContent = `${lead} · ${cards.length} empty hidden`;
            };
            showEmpty.addEventListener('change', paint);
            paint();
        });
    };

    // The playthrough bar: one select that opens the chosen playthrough, its state, and the link to every playthrough.
    // Saved playthroughs stay selectable even when the game has no active playthrough.
    const playerScopeBar = (selected = null, { message = '', alert = false, link = browsePlaythroughsLink() } = {}) => {
        const choices = selected
            ? [selected, ...playerChoices.filter(entry => entry.playthrough_id !== selected.playthrough_id)]
            : playerChoices;
        const labels = playthroughLabels(choices);
        const browse = playerBrowse();
        // The single read has no label; the listed row of the same save does.
        const shown = selected ? { ...selected, ...(playerChoices.find(entry => entry.playthrough_id === selected.playthrough_id) ?? {}) } : null;
        const picker = choices.length ? `<form class="player-playthrough-picker" method="get" action="${uiBase}/configuration">
            <input type="hidden" name="tab" value="player">
            ${browse.offset || browse.query ? `<input type="hidden" name="browse_offset" value="${browse.offset}"><input type="hidden" name="browse_q" value="${escapeHtml(browse.query)}">` : ''}
            ${shown ? `<span class="save-scope-chip">${escapeHtml(window.SaveLabel.chip(shown))}</span>
                ${choices.length > 1 ? '<button type="button" class="save-scope-switch btn-base" data-switch-save aria-expanded="false">Switch Save</button>' : ''}` : ''}
            <label for="player-playthrough"${shown ? ' hidden' : ''}>Save</label>
            <select id="player-playthrough" name="playthrough" required${shown ? ' hidden' : ''}>
                ${selected ? '' : '<option value="">Choose a save</option>'}
                ${choices.map((entry, index) => `<option value="${escapeHtml(entry.playthrough_id)}"
                    ${entry.playthrough_id === selected?.playthrough_id ? ' selected' : ''}>${escapeHtml(labels[index])}</option>`).join('')}
            </select>
            <button type="submit" class="save-button" data-open hidden>Open</button>
        </form>`: '<p class="player-scope-label">Save</p>';
        const note = message || (selected && !selected.active ? 'Not the save you are playing now. The character can still be edited.' : '');
        return `<section class="panel player-scope" aria-label="Save">
            <div class="player-scope-row">${picker}<div class="player-scope-links">${link}</div></div>
            ${shown ? playerSaveDetails(shown) : ''}
            ${note ? `<p class="${alert ? 'error' : 'muted player-scope-note'}"${alert ? ' role="alert"' : ''}>${escapeHtml(note)}</p>` : ''}
            ${playerChoicesCapped ? '<p class="muted player-picker-note">Showing the 50 most recently updated saves.</p>' : ''}
        </section>`;
    };

    // Choosing a playthrough with the pointer opens it at once. Arrow keys change a closed select step by step, so a
    // keyboard choice waits for its Open button. Unsaved edits are guarded first; staying puts the old choice back.
    const bindPlayerPicker = (root) => {
        const form = root.querySelector('.player-playthrough-picker');
        const select = form?.querySelector('select');
        const button = form?.querySelector('[data-open]');
        if (!select || !button) return;
        const initial = select.value;
        let keyed = false;
        const open = () => {
            if (select.value === initial || !validPlaythroughId(select.value)) return;
            if (!leaveBackground()) { select.value = initial; button.hidden = true; return; }
            window.location.assign(playerPlaythroughHref(select.value, playerBrowse()));
        };
        select.addEventListener('keydown', (event) => { if (event.key !== 'Tab') keyed = true; });
        select.addEventListener('pointerdown', () => { keyed = false; });
        select.addEventListener('change', () => {
            if (!keyed) { open(); return; }
            button.hidden = select.value === initial || !validPlaythroughId(select.value);
        });
        form.addEventListener('submit', (event) => { event.preventDefault(); open(); });
        const switchSave = form.querySelector('[data-switch-save]');
        switchSave?.addEventListener('click', () => {
            const reveal = select.hidden;
            select.hidden = !reveal;
            form.querySelector('label[for="player-playthrough"]').hidden = !reveal;
            switchSave.setAttribute('aria-expanded', String(reveal));
            if (reveal) select.focus();
        });
    };

    // keep: refresh the NPC list in place (no loading placeholder), so its scroll position and layout stay.
    const renderList = async (reposition = true, keep = false) => {
        const token = ++pageToken;
        if (!keep) npcListShown = null;
        const entity = state.entity;
        // The Player page and its All saves list share the Player styles.
        page.classList.toggle('player-page',entity.name === 'playthrough');
        if (entity.name === 'playthrough' && isPlayerView()) {
            page.innerHTML = playerHeading() + '<p>Loading save…</p>';
            try {
                const [choices,active] = await Promise.all([
                    request('/playthrough?limit=50&order=-updated_at'),request('/playthrough?limit=1&filter[active]=true'),
                ]);
                if (token !== pageToken) return;
                playerChoices = choices.items;
                playerChoicesCapped = Number(choices.total) > choices.items.length;
                const chosen = new URLSearchParams(window.location.search).get('playthrough') || active.items[0]?.playthrough_id;
                if (chosen) {
                    await renderForm(entity,encodeURIComponent(chosen));
                } else {
                    page.innerHTML = `${playerHeading()}
                        ${playerScopeBar(null, { message: playerChoices.length
                            ? 'No save is playing now. Choose a save to edit its character.'
                            : 'No save yet. Load a game to start one.' })}
                        ${playerVoiceSection}`;
                    bindPlayerPicker(page);
                    page.querySelector('h1').focus();
                    renderPlayerVoice(page.querySelector('#player-voice'),token);
                }
            } catch (error) {
                if (token !== pageToken) return;
                // The global voice defaults do not depend on the playthrough list, so they stay reachable.
                playerChoices = [];
                playerChoicesCapped = false;
                page.innerHTML = `${playerHeading()}
                    ${playerScopeBar(null, { message: `Saves could not be read. ${error.message}`, alert: true })}
                    ${playerVoiceSection}`;
                page.querySelector('h1').focus();
                renderPlayerVoice(page.querySelector('#player-voice'),token);
            }
            return;
        }
        if (entity.name === 'playthrough') {
            // The browser keeps its page and search in its own link, so Player > Browse all playthroughs returns here.
            const browse = new URLSearchParams({ offset: String(state.offset), q: state.query }).toString();
            if (window.location.hash.startsWith('#entity/playthrough') || state.offset || state.query) {
                shownHash = `#entity/playthrough?${browse}`;
                window.history.replaceState(null, '', shownHash);
            }
        }
        if (entity.name === 'npc') {
            state.offset = Math.floor(state.offset / state.limit) * state.limit;
            shownHash = `#entity/npc?${npcListParams()}`;
            window.history.replaceState(null, '', shownHash);
        }
        if (genericBrowsable(entity)) {
            // Only the hash is replaced, so the path, its search and any return state stay. A hashless default list is left as it is.
            const listHash = genericListHash(entity);
            if (window.location.hash !== listHash && (window.location.hash.startsWith('#entity/') || listHash.includes('?'))) {
                shownHash = listHash;
                window.history.replaceState(null, '', shownHash);
            }
        }
        if (entity.name === 'config') {
            clearNotification();
            page.innerHTML = '<h1 tabindex="-1">Global settings</h1><section id="settings-container" class="panel"></section>';
            page.querySelector('h1').focus();
            renderSettings('/config', page.querySelector('#settings-container'), token, entity.settings);
            return;
        }
        const params = new URLSearchParams({ limit: String(state.limit), offset: String(state.offset) });
        if (state.query) params.set('q', state.query);
        if (entity.name === 'npc') {
            params.set('npc_order','cards');
            for (const [name,ask] of npcFilters) if (state.npcFilters[name] === '1') ask(params);
            // The NPC search looks in the name alone unless "Search all text" is ticked.
            if (state.query && !state.npcSearchAll) params.set('search','name');
            if (state.npcProfile) params.set('filter[profile_id]',state.npcProfile);
            if (state.npcLetter) params.set('letter',state.npcLetter);
        }
        clearNotification();
        if (keep) page.setAttribute('aria-busy', 'true');
        else page.innerHTML = '<p class="muted">Loading records…</p>';
        try {
            const result = await request(`/${encodeURIComponent(entity.name)}?${params}`);
            if (token !== pageToken) return;
            const fields = visibleFields(entity).filter((field) => !hiddenReferenceField(entity, field));
            const items = result.items || [];
            let npcPages = '', npcPage = 1, npcTotalPages = 1;
            if (entity.name === 'playthrough') {
                // A stale or past-end browser link moves once to the last available page (page 1 when none remain).
                if (!Number.isSafeInteger(result.total) || result.total < 0) throw new Error('Save page total could not be verified.');
                if (state.offset > 0 && state.offset >= result.total) {
                    if (!reposition) throw new Error('Save pages changed again. Reload saves to review the list.');
                    state.offset = Math.max(0, Math.ceil(result.total / state.limit) - 1) * state.limit;
                    return renderList(false, keep);
                }
            }
            if (genericBrowsable(entity) && reposition && Number.isSafeInteger(result.total) && result.total >= 0
                && state.offset > 0 && state.offset >= result.total) {
                // A stale or past-end link moves once to the last available page.
                state.offset = Math.max(0, Math.ceil(result.total / state.limit) - 1) * state.limit;
                return renderList(false, keep);
            }
            if (entity.name === 'npc') {
                if (!Number.isSafeInteger(result.total) || result.total < 0) throw new Error('NPC page total could not be verified.');
                npcTotalPages = Math.max(1,Math.ceil(result.total / state.limit));
                if (state.offset > 0 && state.offset >= result.total) {
                    if (!reposition) throw new Error('NPC pages changed again. Reload NPCs to review the list.');
                    state.offset = (npcTotalPages - 1) * state.limit;
                    return renderList(false, keep);
                }
                npcPage = Math.floor(state.offset / state.limit) + 1;
                const pageWindow = Math.min(10,npcTotalPages);
                const pageStart = Math.max(1,Math.min(npcPage - 4,npcTotalPages - pageWindow + 1));
                npcPages = Array.from({length:pageWindow},(_,index) => {
                    const number = pageStart + index;
                    return `<button type="button" class="secondary" data-npc-page="${number}" aria-label="NPC page ${number}"${number === npcPage ? ' disabled aria-current="page"' : ''}>${number}</button>`;
                }).join('');
            }
            // Records of a read-only entity open in View mode, without Save.
            const openLabel = operationAllowed(entity, 'update') ? 'Edit' : 'View';
            // As on the original Playthrough Saves list, the live playthrough is marked Active in the browser.
            const activePlaythrough = (item) => entity.name === 'playthrough' && item.active === true;
            if (entity.name === 'playthrough') {
                page.innerHTML = savesListHtml(items, result.total);
                hideEmptySaveCards(items, result.total, token);
            }
            else page.innerHTML = entity.name === 'npc' ? `
                <div class="page-header chim-page-head npc-page-head"><h1 class="chim-page-head-title" tabindex="-1">CHIM NPCs</h1><p class="chim-page-head-note">Every NPC CHIM knows: biography, profile, voice and memory settings</p></div>
                <div class="npc-toolbar">
                    <div class="npc-library-filters">
                        <div class="npc-library-filter">
                            <strong class="npc-library-label" id="npc-letter-label">Filter by name:</strong>
                            <nav class="npc-alphabet" aria-labelledby="npc-letter-label">${['',...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'].map(letter => `<button type="button" data-npc-letter="${letter}" aria-pressed="${letter === state.npcLetter}">${letter || 'All'}</button>`).join('')}</nav>
                        </div>
                        <div class="npc-library-filter">
                            <strong class="npc-library-label" id="npc-show-label">Show:</strong>
                            <div class="npc-library-pills" role="group" aria-labelledby="npc-show-label">
                                <details data-npc-profiles><summary>${state.npcProfile ? escapeHtml(npcProfileText(state.npcProfile)) : 'All Profiles'}</summary><div class="npc-drop-panel"><label>Profile<select name="profile" form="search-form"><option value="">Any profile</option>${state.npcProfile ? `<option selected value="${state.npcProfile}">Selected profile (not on this page)</option>` : ''}</select></label><div class="pagination" aria-label="Profile choice pages"><button type="button" data-prev disabled>Previous Profiles</button><button type="button" data-next disabled>Next Profiles</button><button type="button" data-refresh>Refresh Profiles</button></div><p role="status">Open to load 50 profile choices. Choosing a profile applies it. Any profile includes unassigned NPCs.</p></div></details>
                                ${npcFilters.map(([name,,label,hint]) => `<label class="npc-pill"${hint ? ` title="${escapeHtml(hint)}"` : ''}><input type="checkbox" form="search-form" name="${name}" value="1"${state.npcFilters[name] === '1' ? ' checked' : ''}> ${label}</label>`).join('')}
                                ${Object.keys(state.npcFilters).length || state.npcProfile || state.npcLetter ? '<button type="button" class="secondary" id="clear-npc-filters">Clear Filters</button>' : ''}
                            </div>
                        </div>
                    </div>
                    <form id="search-form" class="npc-library-actions">
                        ${operationAllowed(entity, 'update') && operationAllowed(entity, 'delete') ? '<button type="button" class="button" data-npc-bulk-open aria-haspopup="dialog">Bulk tools…</button>' : ''}
                        <div class="npc-search" role="search">
                            <label><span class="visually-hidden">Search NPCs</span><input name="q" value="${escapeHtml(state.query)}" placeholder="Search NPCs…" aria-label="Search NPCs"></label>
                            <button type="submit" class="secondary">Search</button>
                            ${state.query ? '<button class="secondary" type="button" id="clear-search">Clear</button>' : ''}
                            <label class="npc-search-scope" title="Unticked, the search looks in NPC names only"><input type="checkbox" name="search_all" value="1"${state.npcSearchAll ? ' checked' : ''}> Search all text</label>
                        </div>
                    </form>
                </div>
                <div class="npc-list-status">
                    <p class="npc-list-summary"><span class="npc-glyph" aria-hidden="true">👥</span> Showing <strong>${items.length ? `${state.offset + 1}–${state.offset + items.length}` : '0'}</strong> of <strong>${escapeHtml(result.total || 0)}</strong> NPCs · Page ${npcPage} of ${npcTotalPages}</p>
                    <div class="pagination" aria-label="NPC pages">
                        <button type="button" class="secondary" data-npc-page="1" data-npc-page-edge="first" ${state.offset === 0 ? 'disabled' : ''}>First</button>
                        <button class="secondary" id="previous-page" ${state.offset === 0 ? 'disabled' : ''}>Prev</button>
                        ${npcPages}
                        <button class="secondary" id="next-page" ${state.offset + items.length >= (result.total || 0) ? 'disabled' : ''}>Next</button>
                        <button type="button" class="secondary" data-npc-page="${npcTotalPages}" data-npc-page-edge="last" ${npcPage >= npcTotalPages ? 'disabled' : ''}>Last</button>
                    </div>
                    <button type="button" class="secondary" data-npc-favorite-reload>Reload NPCs</button>
                </div>
                ${items.length ? `<div class="npc-grid">${items.map((item) => `
                    <div class="npc-card-wrap${operationAllowed(entity,'update') ? ' has-favorite-action' : ''}"><a class="npc-card" data-character-id="${escapeHtml(item.character_id)}" href="#entity/npc/${keyPath(entity, item)}?${escapeHtml(npcListParams())}" aria-label="${openLabel} ${escapeHtml(item.canonical_name)} (#${escapeHtml(item.character_id)})" title="NPC #${escapeHtml(item.character_id)}">
                        <div class="npc-title"><span class="npc-title-left"><span class="npc-name">${escapeHtml(item.canonical_name || 'Unnamed NPC')}</span></span>
                            <span class="npc-title-actions"></span>
                        </div>
                        ${npcCardFlags(item, !operationAllowed(entity,'update'))}
                        <div class="npc-divider"></div>
                        <div class="npc-row"><div class="npc-fields">
                            ${npcRaceLabel(item.portrait_race) ? `<p class="npc-line"><span class="npc-muted">Race:</span> ${escapeHtml(npcRaceLabel(item.portrait_race))}</p>` : ''}
                            ${typeof item.actor_gender === 'string' && item.actor_gender ? `<p class="npc-line"><span class="npc-muted">Gender:</span> ${escapeHtml(item.actor_gender.charAt(0).toUpperCase() + item.actor_gender.slice(1))}</p>` : ''}
                            <p class="npc-line"><span class="npc-muted">Profile:</span> <span data-npc-profile-label="${escapeHtml(item.profile_id ?? '')}">${escapeHtml(npcProfileText(item.profile_id))}</span></p>
                            <p class="npc-line"><span class="npc-muted">Voice:</span> ${escapeHtml(item.voiceid || 'Not set')}</p>
                            ${previewValue(item.oghma_knowledge_tags) ? `<p class="npc-line"><span class="npc-muted">Oghma:</span> ${escapeHtml(previewValue(item.oghma_knowledge_tags))}</p>` : ''}
                        </div><div class="npc-right">${npcPortrait(item)}</div></div>
                    </a>${operationAllowed(entity,'update') ? `<button type="button" class="npc-favorite-action" data-npc-favorite-id="${escapeHtml(item.character_id)}" aria-label="Favorite NPC #${escapeHtml(item.character_id)}" aria-describedby="npc-favorite-status-${escapeHtml(item.character_id)}" disabled>${Number(item.npc_favorite) === 1 ? '★' : '☆'}</button><p id="npc-favorite-status-${escapeHtml(item.character_id)}" class="npc-favorite-status" data-npc-favorite-status="${escapeHtml(item.character_id)}" role="status" hidden></p>` : ''}</div>`).join('')}</div>` : '<p class="panel">No NPCs found. Clear search or filters, or create an NPC to begin.</p>'}` : `
                <div class="page-heading generic-page-head">
                    <h1 tabindex="-1">${escapeHtml(entity.label || entity.name)}</h1>
                    ${entity.description ? `<p class="muted generic-page-head-note">${escapeHtml(entity.description)}</p>` : ''}
                    ${operationAllowed(entity, 'create') ? `<div class="generic-page-head-actions"><a class="button" href="#entity/${encodeURIComponent(entity.name)}/new${genericBrowsable(entity) ? escapeHtml(genericBrowseQuery()) : ''}">New record</a></div>` : ''}
                </div>
                <form id="search-form" class="toolbar">
                    <label>Search <input name="q" value="${escapeHtml(state.query)}" placeholder="Search text fields"></label>
                    <button type="submit">Search</button>
                    ${state.query ? '<button class="secondary" type="button" id="clear-search">Clear</button>' : ''}
                </form>
                <div class="panel">
                    ${items.length ? `<div class="entity-table-scroll" role="region" aria-label="Records table" tabindex="0"><table><thead><tr><th scope="col">Actions</th>${fields.map((field) => `<th scope="col">${escapeHtml(field.name)}</th>`).join('')}</tr></thead>
                    <tbody>${items.map((item) => `<tr${activePlaythrough(item) ? ' class="playthrough-active-row"' : ''}><td><button class="secondary edit-record" data-key="${escapeHtml(JSON.stringify(keyPath(entity, item)))}" aria-label="${openLabel} ${escapeHtml(namedRecordEntities.includes(entity.name) ? (entity.name === 'profile' ? profileTitle(item) : connectorTitle(item)) : entity.key.map((key) => displayValue(item[key])).join(' / '))}">${openLabel}</button>${activePlaythrough(item) ? ' <span class="playthrough-active-badge">✓ Active</span>' : ''}</td>
                        ${fields.map((field) => `<td>${escapeHtml(previewValue(item[field.name]))}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : '<p class="muted">No records found.</p>'}
                    <div class="pagination">
                        <button class="secondary" id="previous-page" ${state.offset === 0 ? 'disabled' : ''}>Previous</button>
                        <span>${items.length ? `${state.offset + 1}–${state.offset + items.length} of ${result.total}` : `0 of ${result.total || 0}`}</span>
                        <button class="secondary" id="next-page" ${(state.offset + items.length >= (result.total || 0)) ? 'disabled' : ''}>Next</button>
                    </div>
                </div>`;
            if (entity.name === 'npc') {
                npcListShown = npcListParams();
                bindNpcProfileChoices(token);
                loadNpcProfileNames(items,() => token === pageToken);
                window.ChimNpcFavorites?.bind(page,{items,api:request,current:() => token === pageToken,editable:operationAllowed(entity,'update')});
                // Bulk switch profile, unlock and delete unlocked (npc-bulk.js): a change redraws this list.
                window.ChimNpcBulk?.bind(page,{apiBase,current:() => token === pageToken,done:() => renderList()});
                // Like the library pages, a filter applies as soon as it is picked: each flag pill and the profile choice
                // submit the one search form, and focus comes back to the control that was used.
                const searchForm = page.querySelector('#search-form');
                const applyNpcFilters = (selector) => { npcFocusAfterSubmit = selector; searchForm.requestSubmit(); };
                page.querySelectorAll('.npc-pill input').forEach(input => input.addEventListener('change',() => applyNpcFilters(`.npc-pill input[name="${input.name}"]`)));
                page.querySelector('[data-npc-profiles] select')?.addEventListener('change',() => applyNpcFilters('[data-npc-profiles] > summary'));
                // With a search in place, switching between name only and all text runs it again at once.
                page.querySelector('#search-form [name="search_all"]')?.addEventListener('change',() => {
                    if (searchForm.elements.namedItem('q')?.value.trim()) applyNpcFilters('#search-form [name="search_all"]');
                });
            }
            page.querySelectorAll('[data-npc-letter]').forEach(button => button.addEventListener('click',async () => {
                const letter = button.dataset.npcLetter;
                state.npcLetter = letter; state.offset = 0;
                const reading = renderList(), expected = pageToken;
                await reading;
                if (expected === pageToken) [...page.querySelectorAll('[data-npc-letter]')].find(choice => choice.dataset.npcLetter === letter)?.focus();
            }));
            page.querySelectorAll('[data-npc-page]').forEach(button => button.addEventListener('click',async () => {
                const number = Number(button.dataset.npcPage);
                if (token !== pageToken || button.disabled || !Number.isSafeInteger(number) || number < 1 || number > npcTotalPages) return;
                const offset = (number - 1) * state.limit;
                if (!Number.isSafeInteger(offset)) return;
                const edge = button.dataset.npcPageEdge;
                state.offset = offset;
                const reading = renderList(), expected = pageToken;
                await reading;
                if (expected !== pageToken) return;
                const target = [...page.querySelectorAll('[data-npc-page]')].find(choice => edge ? choice.dataset.npcPageEdge === edge : choice.dataset.npcPage === String(number) && !choice.dataset.npcPageEdge);
                if (target && !target.disabled) target.focus();
                else page.querySelector('h1')?.focus();
            }));
            // The NPC list is redrawn on each change; focus returns to the control used, or else to the search box.
            const redrawNpcList = (selector = '#search-form [name="q"]') => {
                const reading = renderList(), expected = pageToken;
                reading.then(() => {
                    if (expected !== pageToken) return;
                    const target = page.querySelector(selector);
                    (target && !target.disabled ? target : page.querySelector('#search-form [name="q"]'))?.focus();
                });
            };
            document.querySelector('#search-form').addEventListener('submit', (event) => {
                event.preventDefault();
                const focus = npcFocusAfterSubmit;
                npcFocusAfterSubmit = null;
                const data = new FormData(event.currentTarget);
                if (entity.name === 'npc') {
                    const selected = data.get('profile')?.toString() || '';
                    if (!validNpcProfileFilter(selected)) { notify('Select a valid profile filter.'); return; }
                    state.npcProfile = selected;
                }
                state.query = data.get('q')?.toString().trim() || '';
                if (entity.name === 'npc') state.npcFilters = Object.fromEntries(npcFilters.filter(([name]) => data.get(name) === '1').map(([name]) => [name,'1']));
                if (entity.name === 'npc') state.npcSearchAll = data.get('search_all') === '1';
                state.offset = 0;
                if (entity.name === 'npc') redrawNpcList(focus || undefined);
                else renderList();
            });
            document.querySelector('#clear-search')?.addEventListener('click', () => {
                state.query = '';
                state.offset = 0;
                if (entity.name === 'npc') redrawNpcList();
                else renderList();
            });
            document.querySelector('#clear-npc-filters')?.addEventListener('click', () => {
                state.npcFilters = {};
                state.npcProfile = '';
                state.npcLetter = '';
                state.offset = 0;
                redrawNpcList();
            });
            document.querySelector('#previous-page')?.addEventListener('click', () => {
                state.offset = Math.max(0, state.offset - state.limit);
                if (entity.name === 'npc') redrawNpcList('#previous-page');
                else renderList();
            });
            document.querySelector('#next-page')?.addEventListener('click', () => {
                state.offset += state.limit;
                if (entity.name === 'npc') redrawNpcList('#next-page');
                else renderList();
            });
            document.querySelectorAll('.edit-record').forEach((button) => {
                button.addEventListener('click', () => {
                    const key = JSON.parse(button.dataset.key);
                    // An ordinary generic row opens at its own hash (with the list page and search), so reload and Back
                    // keep the record and list. Only a hash the router resolves to this exact key is used; any other
                    // key shape (such as an empty segment) still opens directly, as before.
                    if (genericBrowsable(entity)) {
                        const path = `entity/${encodeURIComponent(entity.name)}/${key}`;
                        const routed = hashRouteParts(path);
                        // A key whose first component is "new" would route to the create form, so it opens directly.
                        if (routed[2] !== 'new' && routed.length === 2 + entity.key.length && routed.slice(2).join('/') === key) {
                            window.location.hash = `#${path}${genericBrowseQuery()}`;
                            return;
                        }
                    }
                    renderForm(entity, key);
                });
            });
            if (entity.name === 'playthrough' && playthroughOpener) {
                const opener = [...page.querySelectorAll('[data-save-open]')].find((link) => link.dataset.saveOpen === playthroughOpener);
                playthroughOpener = '';
                (opener || page.querySelector('h1'))?.focus();
            }
        } catch (error) {
            if (token !== pageToken) return;
            playthroughOpener = '';
            npcListShown = null;
            page.innerHTML = `<div class="error">${escapeHtml(error.message)}</div>`;
        } finally {
            if (token === pageToken) page.removeAttribute('aria-busy');
        }
    };

    // A field the user cannot change is shown read-only, so its full value can still be read, selected and scrolled.
    const profileConnectorLabels = {
        tts_connector_id: 'NPC voice connector',
        itt_connector_id: 'Vision connector',
    };
    const profileRuleLabels = {
        id: 'Rule ID', label: 'Rule name', enabled: 'Enabled', priority: 'Priority',
        profile_id: 'Target profile', race: 'Race', gender: 'Gender', actor_class: 'Class',
        plugin: 'Base or template plugin', local_formid: 'Local FormID', faction: 'Faction',
    };

    // Only the rule form needs to load existing profiles for its target picker.
    const loadRuleProfiles = async (token) => {
        const profiles = [];
        const limit = 100;
        let offset = 0;
        while (token === pageToken) {
            const { items, total } = await request(`/profile?limit=${limit}&offset=${offset}`);
            profiles.push(...items);
            offset += items.length;
            if (!items.length || offset >= total) break;
        }
        return profiles;
    };

    const fieldInput = (field, value, editable, choices = null) => {
        const name = escapeHtml(field.name);
        const required = field.required_on_create && editable ? ' required' : '';
        const maxLength = field.max_length && editable ? ` maxlength="${field.max_length}"` : '';
        const current = value === undefined || value === null ? '' : value;
        if (editable && choices) {
            const missing = current !== '' && !choices.some((option) => option.id === current);
            const badge = field.name === 'api_badge_id';
            return `<select name="${name}"><option value="">${badge ? 'No shared key (only if the provider allows it)' : 'Inherit'}</option>
                ${missing ? `<option value="${escapeHtml(current)}" selected>Missing ${badge ? 'shared key' : 'connector'}</option>` : ''}
                ${choices.map((option) => `<option value="${option.id}"${option.id === current ? ' selected' : ''}>${escapeHtml(badge ? keyTitle(option) : connectorOption(option))}${badge ? (option.configured ? ' · Key stored' : ' · Empty key') : ''}</option>`).join('')}</select>`;
        }
        if (field.type === 'boolean') {
            return `<input name="${name}" type="checkbox" ${current ? 'checked' : ''}${editable ? '' : ' disabled'}>`;
        }
        if (Array.isArray(field.enum) && editable) {
            return `<select name="${name}"${required}><option value="">Select…</option>${field.enum.map((option) => (
                `<option value="${escapeHtml(option)}" ${String(option) === String(current) ? 'selected' : ''}>${escapeHtml(option)}</option>`
            )).join('')}</select>`;
        }
        if (isMultiline(field)) {
            const text = field.type === 'json' && current !== '' ? JSON.stringify(current, null, 2) : String(current);
            return `<textarea name="${name}" rows="${textRows(text)}"${editable ? '' : ' readonly'}${required}${maxLength}>${escapeHtml(text)}</textarea>`;
        }
        if (!editable) {
            // A wrapping box, so long values such as source hashes stay readable on narrow screens.
            const text = displayValue(current);
            return `<textarea class="readonly-value" name="${name}" rows="${textRows(text, 1)}" readonly>${escapeHtml(text)}</textarea>`;
        }
        const type = field.type === 'integer' || field.type === 'number' || field.type === 'decimal' ? 'number'
            : field.type === 'date' ? 'date' : field.type === 'date-time' ? 'datetime-local' : 'text';
        return `<input name="${name}" type="${type}" value="${escapeHtml(current)}"${required}${maxLength}>`;
    };

    // Short help after a field name while editing: why it cannot be changed, or how to clear it.
    const fieldHint = (field, editable, mode) => {
        if (mode === 'view') return '';
        if (field.name === 'llm_formatter_id') {
            return ' <span class="muted">(stored, inactive in dialogue)</span>';
        }
        // Used in dialogue only while the profile's metadata switch (Dialogue Fallback in Settings) is on.
        if (field.name === 'llm_fallback_id') {
            return ' <span class="muted">(backup dialogue connector, used only while Dialogue Fallback is turned on for this profile in Settings)</span>';
        }
        if (!editable) return field.generated ? ' <span class="muted">(set by the server)</span>' : ' <span class="muted">(cannot be changed)</span>';
        if (mode === 'edit' && field.nullable && field.type !== 'boolean') return ' <span class="muted">(leave empty to clear)</span>';
        return '';
    };

    const parseFieldValue = (field, formData) => {
        if (field.type === 'boolean') return formData.get(field.name) === 'on';
        const raw = formData.get(field.name);
        if (raw === null || raw === '') return field.nullable ? null : '';
        if (field.type === 'integer') return Number.parseInt(raw, 10);
        if (field.type === 'number' || field.type === 'decimal') return field.type === 'decimal' ? raw : Number(raw);
        if (field.type === 'json') return JSON.parse(raw);
        return raw;
    };

    // The player background of one playthrough, edited on its own with a revision check (see api/v1/editing/README.md).
    // Only one panel exists at a time; answers that arrive after it was left or replaced are ignored.
    let background = null;
    let backgroundToken = 0;

    // A textarea holds line breaks as LF, so text is compared and counted as the user sees it.
    // Stored CRLF stays as it is unless the user edits the text and saves it.
    const asTyped = (text) => text.replace(/\r\n?/g, '\n');
    const characterCount = (text) => Array.from(text).length;

    // Unsaved means edits that differ from the saved text, a save in progress, or a save whose outcome is unknown.
    let settingsDirty = () => false;
    let profileRecordDirty = () => false;
    let npcRecordDirty = () => false;
    // Edit NPC > History > Recent Middle Term Memory: an unsaved memory draft, or a memory save sent or of unknown outcome.
    let npcMemoryDirty = () => false;
    let npcMemoryHeld = () => false;

    const backgroundDirty = () => Boolean(background && background.view.text.isConnected && (
        background.phase === 'saving' || background.phase === 'unknown'
        || (background.saved !== null && background.differs())));

    // Guard unsaved drafts before replacing the current editor.
    const leaveBackground = () => {
        const unsaved = [backgroundDirty() && 'the player background', (settingsDirty() || profileRecordDirty()) && 'settings', npcRecordDirty() && 'the NPC editor',
            npcMemoryDirty() && (npcMemoryHeld() ? 'a pending save for Recollections' : 'the edit to Recollections'),
            window.ChimPlayerDiary?.dirty() && 'the Player diary switches', window.ChimNpcPlans?.dirty() && 'the NPC schedule or task draft'].filter(Boolean);
        if (unsaved.length && !window.confirm(`Leave ${unsaved.join(' and ')}? Your unsaved changes will be lost.`)) return false;
        background = null;
        backgroundToken += 1;
        settingsDirty = () => false;
        profileRecordDirty = () => false;
        npcRecordDirty = () => false;
        npcMemoryDirty = () => false;
        npcMemoryHeld = () => false;
        // A voice preview of the record left stops, and its late answer is ignored.
        window.ChimVoicePreview?.unmount();
        // The Player diary panel of the playthrough left stops reading, and its late answers are ignored.
        window.ChimPlayerDiary?.unmount();
        // So do the Active quests and Books read panels of the Player page.
        window.ChimActiveQuests?.unmount();
        window.ChimPlayerBooks?.unmount();
        // The NPC schedules and tasks of the editor left stop too; a late answer changes nothing on screen.
        window.ChimNpcPlans?.unmount();
        return true;
    };

    window.addEventListener('beforeunload', (event) => {
        if (backgroundDirty() || settingsDirty() || profileRecordDirty() || npcRecordDirty() || npcMemoryDirty()
            || window.ChimPlayerDiary?.dirty() || window.ChimNpcPlans?.dirty()) event.preventDefault();
    });

    const backgroundPath = (entity, playthroughId) => `/${encodeURIComponent(entity.name)}/${encodeURIComponent(playthroughId)}/${encodeURIComponent(entity.background.path)}`;

    // A server that announces the speech style limit must also send the speech style with the background,
    // and one that announces the audience field must send it as a real boolean (never a string or number).
    // Likewise, one that announces the appearance limit must send the appearance as text.
    const isBackgroundItem = (item, playthroughId, withStyle = false, withAudience = false, withAppearance = false) => Boolean(item)
        && item.playthrough_id === playthroughId
        && typeof item.background === 'string' && (!withStyle || typeof item.speech_style === 'string')
        && (!withAudience || typeof item.bio_known_by_all === 'boolean')
        && (!withAppearance || typeof item.appearance === 'string')
        && Number.isSafeInteger(item.revision) && item.revision >= 0;

    // Share the same picture and editor in the web page and the in-game Player window.
    const mountPlayerPortrait = (item) => {
        const host = page.querySelector('#background-container');
        if (!host?.querySelector('.player-character') || !validPlaythroughId(item.playthrough_id)) return;
        const id = item.playthrough_id;
        const endpoint = apiBase + '/gallery/player/' + id;
        const card = document.createElement('aside');
        card.className = 'player-picture panel';
        const name = item.character_name || 'Player';
        const facts = [item.character_race, item.character_level ? 'Level ' + item.character_level : ''].filter(Boolean).join(' · ');
        card.innerHTML = `
            <div class="player-photo">
                <img alt="" hidden>
                <div><strong>${escapeHtml(name)}</strong><span>${escapeHtml(facts)}</span></div>
            </div>
            <p role="status"></p>
            <div class="player-photo-actions">
                <button type="button" data-photo="refresh" disabled>Refresh portrait</button>
                <button type="button" data-photo="pick">Gallery</button>
                <button type="button" data-photo="copy" disabled>Save a copy</button>
                <button type="button" data-photo="automatic" hidden>Restore automatic</button>
                <button type="button" data-photo="describe" disabled>Describe appearance</button>
            </div>
            <p class="muted player-photo-hint" hidden>Save A Copy and Describe Appearance need a portrait first.</p>
            <div class="player-photo-picker" hidden></div>
            <div class="player-photo-preview" hidden><p></p><button type="button" data-photo="apply">Use in draft</button>
                <button type="button" data-photo="cancel">Cancel</button></div>`;
        const layout = document.createElement('div');
        layout.className = 'player-profile-layout';
        host.before(layout);
        const content = document.createElement('div');
        content.className = 'player-profile-content';
        layout.append(card, content);
        const nav = document.createElement('nav');
        nav.className = 'player-profile-tabs';
        nav.setAttribute('aria-label', 'Player sections');
        const sections = [host, page.querySelector('.player-voice-defaults'), page.querySelector('#player-diary-container')];
        const game = new URLSearchParams(location.search).has('ingame');
        if (game) {
            page.classList.add('in-game-player');
            document.body.classList.add('player-embedded');
            content.append(nav);
            const select = index => {
                sections.forEach((section, i) => { section.hidden = i !== index; });
                Array.from(nav.children).forEach((button, i) => button.setAttribute('aria-pressed', String(i === index)));
            };
            ['Character', 'Voice & dialogue', 'Diary'].forEach((label, i) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = label;
                button.onclick = () => select(i);
                nav.append(button);
                content.append(sections[i]);
            });
            select(new URLSearchParams(location.search).has('diary') ? 2 : 0);
        } else {
            content.append(host);
        }
        const art = npcRaceArt(item.character_race).match(/src="([^"]+)"/)?.[1] || uiBase + '/assets/npc-default.png';
        card.querySelector('.player-photo').style.backgroundImage = 'url("' + art + '")';
        const image = card.querySelector('img');
        const status = card.querySelector('[role=status]');
        const picker = card.querySelector('.player-photo-picker');
        const preview = card.querySelector('.player-photo-preview');
        const control = action => card.querySelector('[data-photo="' + action + '"]');
        const appearance = host.querySelector('#background-appearance');
        let profile, busy = false, timer;
        const draw = data => {
            const next = data.image_id;
            if (!profile || next !== profile.image_id) {
                image.hidden = true;
                image.onload = () => { image.hidden = false; };
                image.onerror = () => { image.hidden = true; };
                if (next) image.src = apiRoot + '/gallery/file/' + next;
                else image.removeAttribute('src');
                preview.hidden = true;
            }
            profile = data;
            status.textContent = data.refresh ? 'Refresh queued. A new portrait is taken in game when you resume play.' :
                data.pinned ? 'Gallery selection' : next ? 'Automatic portrait' :
                    data.active ? 'Resume the game to take a portrait in game, or choose a picture.' : 'Choose a picture or load this character in Skyrim.';
            if (data.pinned && data.refresh) status.textContent += ' Your gallery selection stays pinned.';
            control('refresh').disabled = !data.active || data.refresh;
            control('automatic').hidden = !data.pinned;
            control('copy').disabled = !next;
            control('describe').disabled = !next || !appearance;
            // Say why the portrait actions are off instead of leaving two silent greyed buttons.
            card.querySelector('.player-photo-hint').hidden = Boolean(next);
            const diary = page.querySelector('#player-diary-container .player-thumbnail');
            if (diary && next && diary.dataset.portrait !== next) {
                diary.dataset.portrait = next;
                diary.src = apiRoot + '/gallery/file/' + next;
            } else if (diary && !next) {
                diary.hidden = true;
                delete diary.dataset.portrait;
            }
        };
        const run = async (action, chosen) => {
            if (busy || !card.isConnected) return;
            busy = true;
            clearTimeout(timer);
            card.setAttribute('aria-busy', 'true');
            try {
                if (action === 'pick') {
                    picker.hidden = !picker.hidden;
                    if (picker.hidden) return;
                    picker.innerHTML = '<p>Loading pictures…</p>';
                    let offset = 0;
                    const more = document.createElement('button');
                    more.type = 'button';
                    more.textContent = 'More pictures';
                    const load = async () => {
                        more.disabled = true;
                        const result = await request('/gallery?media=image&limit=24&offset=' + offset);
                        if (!offset) picker.replaceChildren();
                        for (const entry of result.items) {
                            const button = document.createElement('button');
                            button.type = 'button';
                            button.dataset.photo = 'choose';
                            button.dataset.id = entry.image_id;
                            const thumb = document.createElement('img');
                            thumb.alt = entry.subject_name || entry.description || 'Select picture';
                            thumb.loading = 'lazy';
                            thumb.src = apiRoot + '/gallery/file/' + entry.image_id;
                            button.append(thumb);
                            picker.append(button);
                        }
                        offset += result.items.length;
                        if (!offset) picker.textContent = 'No pictures yet.';
                        if (offset < result.total) picker.append(more);
                        else more.remove();
                        more.disabled = false;
                    };
                    more.onclick = () => load().catch(error => { status.textContent = error.message; more.disabled = false; });
                    await load();
                    return;
                }
                if (action === 'describe' && !confirm('Send this portrait to your configured vision provider? Charges may apply.')) return;
                const response = await fetch(endpoint, action ? {
                    method: 'POST', headers: {'Content-Type': 'application/json', 'X-Chim-Request': 'soulgaze-gallery'},
                    body: JSON.stringify({action, image_id: chosen || profile?.image_id})
                } : {cache: 'no-store'});
                const result = await response.json();
                if (!response.ok) throw new Error(result.error || 'Portrait unavailable.');
                if (action === 'describe') {
                    preview.querySelector('p').textContent = result.appearance;
                    preview.hidden = false;
                } else {
                    draw(result);
                    if (action === 'choose') picker.hidden = true;
                    if (action === 'copy') status.textContent = 'Copy saved to Soulgaze uploads.';
                }
            } catch (error) {
                status.textContent = error.message;
            } finally {
                busy = false;
                card.removeAttribute('aria-busy');
                if (card.isConnected && profile?.active) timer = setTimeout(() => run(), 15000);
            }
        };
        card.onclick = event => {
            const button = event.target.closest('[data-photo]');
            if (!button || busy) return;
            const action = button.dataset.photo;
            if (action === 'cancel') preview.hidden = true;
            else if (action === 'apply') {
                if (appearance.readOnly || appearance.disabled) return;
                if (appearance.value && !confirm('Replace the appearance in this draft? You still need to save it.')) return;
                appearance.value = preview.querySelector('p').textContent;
                appearance.dispatchEvent(new Event('input', {bubbles:true}));
                preview.hidden = true;
            } else run(action, button.dataset.id);
        };
        run();
    };

    // compact: the Player page's Character card. It edits the same record with the same single revision-checked save,
    // under shorter labels, with the biography beside appearance and speech style.
    const renderBackgroundPanel = (entity, item, container, title = 'Player background', compact = false) => {
        const playthroughId = String(item.playthrough_id);
        const maxLength = entity.background.max_length;
        // Older servers do not announce a speech style limit; the panel then edits and sends the background alone.
        const styleMaxLength = entity.background.speech_style_max_length;
        const withStyle = Number.isSafeInteger(styleMaxLength) && styleMaxLength > 0;
        // Older servers do not announce the audience field; the panel then neither shows nor sends it, so the stored one is kept.
        const withAudience = entity.background.audience_field === 'bio_known_by_all';
        // Older servers do not announce an appearance limit; the panel then neither shows nor sends it, so the stored one is kept.
        const appearanceMaxLength = entity.background.appearance_max_length;
        const withAppearance = Number.isSafeInteger(appearanceMaxLength) && appearanceMaxLength > 0;
        const savedParts = ['background', ...(withStyle ? ['style'] : []), ...(withAppearance ? ['appearance'] : [])];
        const saveLabel = compact ? 'Save character'
            : `Save ${savedParts.slice(0, -1).join(', ')}${savedParts.length > 1 ? ' and ' : ''}${savedParts[savedParts.length - 1]}`;
        const audienceName = (knownByAll) => (compact ? (knownByAll ? 'Shared with the NPC you talk to' : 'Private') : (knownByAll ? 'Known by all' : 'Private'));
        // The words messages use for the text and the description.
        const textName = compact ? 'biography' : 'background';
        const audienceLabel = compact ? 'Share biography with the NPC you talk to' : 'Known by all';
        const appearanceName = compact ? 'appearance' : 'physical description';
        const token = ++backgroundToken;
        const counter = (id) => `<p id="${id}" class="muted player-count"></p>`;
        container.innerHTML = compact ? `
            <section class="panel background-panel player-character" aria-labelledby="background-heading">
                <div class="background-heading"><h2 id="background-heading">Character</h2>
                    <span class="muted player-card-meta" id="background-meta">Loading…</span></div>
                <p class="muted player-card-note" id="background-help">Kept for this save only.</p>
                <div class="player-character-grid">
                    <div class="player-character-field">
                        <label for="background-text">Biography</label>
                        <textarea id="background-text" class="prose" rows="9" readonly aria-describedby="background-count background-help"></textarea>
                        ${counter('background-count')}
                        ${withAudience ? `<label class="checkbox player-audience chim-keep-case" for="background-audience"><input id="background-audience" type="checkbox" disabled> Share biography with the NPC you talk to</label>` : ''}
                    </div>
                    ${withAppearance || withStyle ? `<div class="player-character-field">
                        ${withAppearance ? `<label for="background-appearance">Appearance</label>
                        <p class="muted player-help" id="background-appearance-help">Shown to the NPC you talk to.</p>
                        <textarea id="background-appearance" class="prose" rows="4" readonly aria-describedby="background-appearance-count background-appearance-help"></textarea>
                        ${counter('background-appearance-count')}` : ''}
                        ${withStyle ? `<label for="background-style">Speech style</label>
                        <p class="muted player-help" id="background-style-help">How you talk. Used by Respeech, Auto Chat, in-character dialogue choices and your diary. Blank uses the biography alone.</p>
                        <textarea id="background-style" class="prose" rows="4" readonly aria-describedby="background-style-count background-style-help"></textarea>
                        ${counter('background-style-count')}` : ''}
                    </div>` : ''}
                </div>
                <p id="background-error" class="error" role="alert" tabindex="-1" hidden></p>
                <div id="background-current" class="player-current" hidden>
                    <label for="background-current-text">Saved ${withStyle ? 'biography' : 'text'} now <span class="muted" id="background-current-meta"></span></label>
                    <textarea id="background-current-text" class="prose" rows="5" readonly></textarea>
                    ${withStyle ? `<label for="background-current-style">Saved speech style now</label>
                    <textarea id="background-current-style" class="prose" rows="3" readonly></textarea>` : ''}
                    ${withAppearance ? `<label for="background-current-appearance">Saved appearance now</label>
                    <textarea id="background-current-appearance" class="prose" rows="3" readonly></textarea>` : ''}
                    ${withAudience ? '<p>Saved audience now: <strong id="background-current-audience"></strong></p>' : ''}
                </div>
                <div class="player-card-footer">
                    <button type="button" class="danger delete-button" id="background-clear" disabled>Clear Biography…</button>
                    <p class="muted player-card-state" id="background-state"></p>
                    <div class="form-actions">
                        <button type="button" class="secondary" id="background-check" hidden>Check Saved Text</button>
                        <button type="button" class="secondary" id="background-load" hidden>Discard Mine And Load Saved</button>
                        <button type="button" class="danger delete-button" id="background-overwrite" hidden>Save Mine Over It</button>
                        <button type="button" class="secondary" id="background-revert" disabled>Cancel</button>
                        <button type="button" class="save-button" id="background-save" disabled>${escapeHtml(saveLabel)}</button>
                    </div>
                </div>
            </section>` : `
            <section class="panel background-panel" aria-labelledby="background-heading">
                <div class="background-heading"><h2 id="background-heading">${escapeHtml(title)}</h2>
                    <span class="badge">${item.active ? 'Active' : 'Not active'}</span></div>
                <p>Playthrough <code>${escapeHtml(playthroughId)}</code></p>
                <p class="muted" id="background-help">Saved for this playthrough.
                    Spaces and empty lines are kept as typed; line breaks of text you edit are saved as LF.</p>
                <p class="muted" id="background-meta">Loading…</p>
                <label for="background-text">Background text</label>
                <textarea id="background-text" class="prose" rows="10" readonly aria-describedby="background-count background-help"></textarea>
                <p id="background-count" class="muted"></p>
                ${withAudience ? `<label class="checkbox" for="background-audience"><input id="background-audience" type="checkbox" disabled
                    aria-describedby="background-audience-help"> Known by all</label>
                <p id="background-audience-help">On: eligible NPCs near you may know this background. Off: it stays private;
                    no NPC is given it and only the private narrator may use it. Either way, Player Respeech can still use it to rewrite your own lines.</p>` : ''}
                ${withStyle ? `<label for="background-style">Speech style</label>
                <p id="background-style-help">How your character talks. Used by Player Respeech, Auto Chat, in-character dialogue choices and the player diary. Leave it blank to use the background alone.</p>
                <textarea id="background-style" class="prose" rows="4" readonly aria-describedby="background-style-count background-style-help"></textarea>
                <div id="background-style-count" class="muted"></div>` : ''}
                ${withAppearance ? `<label for="background-appearance">Physical description</label>
                <p id="background-appearance-help">How your character looks, as you write it. Only the NPC you speak to directly is given it,
                    and only while its prompt keeps Nearby actors and their appearance. Leave it blank to describe nothing.</p>
                <textarea id="background-appearance" class="prose" rows="4" readonly aria-describedby="background-appearance-count background-appearance-help"></textarea>
                <div id="background-appearance-count" class="muted"></div>` : ''}
                <p id="background-error" class="error" role="alert" tabindex="-1" hidden></p>
                <div id="background-current" hidden>
                    <label for="background-current-text">Saved ${withStyle ? 'background' : 'text'} now <span class="muted" id="background-current-meta"></span></label>
                    <textarea id="background-current-text" class="prose" rows="6" readonly></textarea>
                    ${withStyle ? `<label for="background-current-style">Saved speech style now</label>
                    <textarea id="background-current-style" class="prose" rows="3" readonly></textarea>` : ''}
                    ${withAppearance ? `<label for="background-current-appearance">Saved physical description now</label>
                    <textarea id="background-current-appearance" class="prose" rows="3" readonly></textarea>` : ''}
                    ${withAudience ? '<p>Saved audience now: <strong id="background-current-audience"></strong></p>' : ''}
                </div>
                <div class="form-actions">
                    <button type="button" id="background-save" disabled>${escapeHtml(saveLabel)}</button>
                    <button type="button" class="secondary" id="background-revert" disabled>Revert</button>
                    <button type="button" class="danger" id="background-clear" disabled>Clear background</button>
                    <button type="button" class="secondary" id="background-check" hidden>Check saved text</button>
                    <button type="button" class="secondary" id="background-load" hidden>Discard mine and load saved text</button>
                    <button type="button" class="danger" id="background-overwrite" hidden>Save my text over it</button>
                </div>
            </section>`;
        const find = (id) => container.querySelector(`#${id}`);
        const view = {
            text: find('background-text'), meta: find('background-meta'), count: find('background-count'), error: find('background-error'),
            current: find('background-current'), currentText: find('background-current-text'), currentMeta: find('background-current-meta'),
            save: find('background-save'), revert: find('background-revert'), clear: find('background-clear'),
            check: find('background-check'), load: find('background-load'), overwrite: find('background-overwrite'),
            style: withStyle ? find('background-style') : null, styleCount: withStyle ? find('background-style-count') : null,
            currentStyle: withStyle ? find('background-current-style') : null,
            audience: withAudience ? find('background-audience') : null,
            currentAudience: withAudience ? find('background-current-audience') : null,
            appearance: withAppearance ? find('background-appearance') : null,
            appearanceCount: withAppearance ? find('background-appearance-count') : null,
            currentAppearance: withAppearance ? find('background-current-appearance') : null,
            state: compact ? find('background-state') : null,
        };
        // A field the user did not edit is sent with its stored bytes; an edited one as typed (LF line breaks).
        const fieldDraft = (typed, stored) => (typed === asTyped(stored) ? stored : typed);
        const styleEdited = (base) => withStyle && view.style.value !== asTyped(base.speech_style);
        const audienceEdited = (base) => withAudience && view.audience.checked !== base.bio_known_by_all;
        const appearanceEdited = (base) => withAppearance && view.appearance.value !== asTyped(base.appearance);
        const draftFor = (base) => ({
            background: fieldDraft(view.text.value, base.background),
            ...(withStyle ? { speech_style: fieldDraft(view.style.value, base.speech_style) } : {}),
            ...(withAudience ? { bio_known_by_all: view.audience.checked } : {}),
            ...(withAppearance ? { appearance: fieldDraft(view.appearance.value, base.appearance) } : {}),
        });
        const sameDraft = (item, draft) => item.background === draft.background && (!withStyle || item.speech_style === draft.speech_style)
            && (!withAudience || item.bio_known_by_all === draft.bio_known_by_all)
            && (!withAppearance || item.appearance === draft.appearance);
        // phase: loading, ready, saving, conflict (another text is saved), unknown (a save may or may not be stored), missing, failed.
        // saved: the background the next save is checked against; latest: the saved one read after a conflict or an unknown outcome;
        // sent: the draft (background and, when supported, speech style, audience and appearance) of a save whose outcome is unknown.
        background = {
            view, phase: 'loading', saved: null, latest: null, sent: null, checking: false,
            differs: () => view.text.value !== asTyped(background.saved.background) || styleEdited(background.saved)
                || audienceEdited(background.saved) || appearanceEdited(background.saved),
        };
        // Reads and writes cannot overlap; the sequence also rejects any superseded answer.
        let operation = 0;
        const current = (sequence = operation) => token === backgroundToken && view.text.isConnected && sequence === operation;
        const describe = (saved) => `Revision ${saved.revision}, last changed ${saved.updated_at ? shownDateTime(saved.updated_at) : 'never'}.`;
        // The compact card's footer status when nothing is unsaved: when the saved text last changed.
        const describeShort = (saved) => {
            return saved.updated_at ? `Last saved ${shownDateTime(saved.updated_at)}` : '';
        };
        // A counter appears from 80% of its limit, so the card stays quiet while there is room.
        const paintCount = (node, length, limit) => {
            const over = length > limit;
            node.textContent = `${length} / ${limit} characters${over ? ` (${length - limit} too many)` : ''}`;
            node.className = over ? 'error-text player-count' : 'muted player-count';
            if (compact) node.hidden = !over && length < limit * 0.8;
        };
        // The footer line: what is unsaved, or what the card is doing.
        const paintState = (changed) => {
            if (!view.state) return;
            const { phase, saved, checking } = background;
            let text = '';
            if (checking) text = 'Checking the saved text…';
            else if (phase === 'loading') text = 'Loading…';
            else if (phase === 'saving') text = 'Saving…';
            else if (phase === 'unknown') text = 'Save not confirmed';
            else if (phase === 'conflict') text = 'Changed elsewhere';
            else if (phase === 'ready' && saved !== null) {
                const parts = [view.text.value !== asTyped(saved.background) && 'biography', audienceEdited(saved) && 'who knows it',
                    appearanceEdited(saved) && 'appearance', styleEdited(saved) && 'speech style'].filter(Boolean);
                if (changed && parts.length) text = `Unsaved: ${parts.join(', ')}`;
                else if (compact) text = describeShort(saved);
                else text = 'All saved';
            }
            if (view.state.textContent !== text) view.state.textContent = text;
        };

        const showError = (message) => {
            view.error.textContent = message;
            view.error.hidden = message === '';
            view.text.setAttribute('aria-invalid', message === '' ? 'false' : 'true');
            if (message !== '') view.error.focus();
        };

        const refresh = () => {
            const { phase, saved, latest, checking } = background;
            const typed = view.text.value;
            const length = characterCount(typed);
            const changed = saved !== null && background.differs();
            const textTooLong = length > maxLength;
            paintCount(view.count, length, maxLength);
            const editable = !checking && (phase === 'ready' || phase === 'conflict');
            const busy = checking || phase === 'saving' || phase === 'loading' ? 'true' : 'false';
            view.text.readOnly = !editable;
            view.text.setAttribute('aria-busy', busy);
            let styleTooLong = false;
            if (withStyle) {
                const styleLength = characterCount(view.style.value);
                styleTooLong = styleLength > styleMaxLength;
                paintCount(view.styleCount, styleLength, styleMaxLength);
                view.style.readOnly = !editable;
                view.style.setAttribute('aria-busy', busy);
                view.style.setAttribute('aria-invalid', styleTooLong ? 'true' : 'false');
            }
            if (withAudience) {
                // Disabled (not merely read-only) while loading or saving: a checkbox ignores readonly.
                view.audience.disabled = !editable;
                view.audience.setAttribute('aria-busy', busy);
            }
            let appearanceTooLong = false;
            if (withAppearance) {
                const appearanceLength = characterCount(view.appearance.value);
                appearanceTooLong = appearanceLength > appearanceMaxLength;
                paintCount(view.appearanceCount, appearanceLength, appearanceMaxLength);
                view.appearance.readOnly = !editable;
                view.appearance.setAttribute('aria-busy', busy);
                view.appearance.setAttribute('aria-invalid', appearanceTooLong ? 'true' : 'false');
            }
            const tooLong = textTooLong || styleTooLong || appearanceTooLong;
            view.save.disabled = phase !== 'ready' || !changed || tooLong;
            view.revert.disabled = phase !== 'ready' || !changed;
            view.clear.disabled = phase !== 'ready' || saved === null || saved.background === '';
            view.check.hidden = phase !== 'unknown' && phase !== 'conflict';
            view.check.disabled = checking;
            view.load.hidden = latest === null || (phase !== 'conflict' && phase !== 'unknown');
            view.load.disabled = checking;
            view.overwrite.hidden = view.load.hidden;
            view.overwrite.disabled = checking || tooLong;
            view.current.hidden = view.load.hidden;
            if (latest !== null) {
                view.overwrite.textContent = compact ? `Save mine over revision ${latest.revision}` : `Save my text over revision ${latest.revision}`;
                view.currentText.value = latest.background;
                if (withStyle) view.currentStyle.value = latest.speech_style;
                if (withAudience) view.currentAudience.textContent = audienceName(latest.bio_known_by_all);
                if (withAppearance) view.currentAppearance.value = latest.appearance;
                view.currentMeta.textContent = `(${describe(latest)})`;
            }
            if (saved !== null) {
                // The compact card keeps one status, in its footer; the header meta stays empty.
                view.meta.textContent = compact ? '' : describe(saved);
            }
            paintState(changed);
        };

        // Takes a background just saved or loaded as the one the next save is checked against.
        // keptStyle / keptAudience / keptAppearance: a draft that stays unsaved in its control (after clearing the background).
        const adopt = (saved, keptStyle = null, keptAudience = null, keptAppearance = null) => {
            operation += 1;
            Object.assign(background, { saved, latest: null, sent: null, phase: 'ready', checking: false });
            view.text.value = saved.background;
            if (withStyle) view.style.value = keptStyle ?? saved.speech_style;
            if (withAudience) view.audience.checked = keptAudience ?? saved.bio_known_by_all;
            if (withAppearance) view.appearance.value = keptAppearance ?? saved.appearance;
            showError('');
            refresh();
        };

        const fetchSaved = async () => {
            const item = (await request(backgroundPath(entity, playthroughId), { cache: 'no-store' })).item;
            if (!isBackgroundItem(item, playthroughId, withStyle, withAudience, withAppearance)) throw new Error('The API returned an invalid background or a revision this browser cannot safely edit.');
            return item;
        };

        const markMissing = () => {
            Object.assign(background, { phase: 'missing', latest: null, sent: null });
            refresh();
            view.clear.disabled = true;
            showError('This save no longer exists, so nothing can be saved. Your text stays in the box so you can copy it.');
        };

        // Reads what is saved now, without changing the user's text. It shows the current text and revision;
        // it cannot tell which request stored them, so a save of unknown outcome is never called failed or retried.
        const checkSaved = async () => {
            if (!current() || background.checking || !['unknown', 'conflict'].includes(background.phase)) return;
            const sequence = ++operation;
            background.checking = true;
            refresh();
            try {
                const latest = await fetchSaved();
                if (!current(sequence)) return;
                const message = background.sent !== null
                    ? `The saved text is revision ${latest.revision} and ${sameDraft(latest, background.sent) ? 'matches' : 'differs from'} the text you sent. The original save outcome is still unknown; it may still finish later. Nothing is retried. Choose whether to load the saved text or replace it with your draft.`
                    : `Another change was saved first (revision ${latest.revision}). Your text is kept. Load the saved text, or save your text over it.`;
                Object.assign(background, { latest, checking: false });
                refresh();
                showError(message);
            } catch (error) {
                if (!current(sequence)) return;
                Object.assign(background, { checking: false, latest: null });
                if (error.status === 404) {
                    markMissing();
                    return;
                }
                refresh();
                showError(`The saved text could not be read (${error.message}). Your text is kept; check again later.`);
            }
        };

        // draft: { background, speech_style?, bio_known_by_all?, appearance? }. keepDrafts leaves unsaved speech style, audience
        // and appearance drafts in their controls afterwards (clearing the background saves none of them).
        const save = async (draft, expectedRevision, keepDrafts = false) => {
            if (!current() || background.checking || !['ready', 'conflict', 'unknown'].includes(background.phase)
                || !Number.isSafeInteger(expectedRevision) || expectedRevision < 0) return;
            const sequence = ++operation;
            const styleDraft = withStyle && keepDrafts ? view.style.value : null;
            const audienceDraft = withAudience && keepDrafts ? view.audience.checked : null;
            const appearanceDraft = withAppearance && keepDrafts ? view.appearance.value : null;
            Object.assign(background, { phase: 'saving', latest: null, sent: draft });
            refresh();
            clearNotification();
            try {
                const body = { background: draft.background, expected_revision: expectedRevision };
                if (withStyle) body.speech_style = draft.speech_style;
                if (withAudience) body.bio_known_by_all = draft.bio_known_by_all;
                if (withAppearance) body.appearance = draft.appearance;
                const result = await request(backgroundPath(entity, playthroughId), { method: 'PUT', body: JSON.stringify(body) });
                if (!current(sequence)) return;
                if (!isBackgroundItem(result.item, playthroughId, withStyle, withAudience, withAppearance) || typeof result.changed !== 'boolean') {
                    throw new Error('The API answered without the saved background.');
                }
                const keptStyle = styleDraft !== null && styleDraft !== asTyped(result.item.speech_style) ? styleDraft : null;
                const keptAudience = audienceDraft !== null && audienceDraft !== result.item.bio_known_by_all ? audienceDraft : null;
                const keptAppearance = appearanceDraft !== null && appearanceDraft !== asTyped(result.item.appearance) ? appearanceDraft : null;
                adopt(result.item, keptStyle, keptAudience, keptAppearance);
                const keptNotes = [
                    ...(keptStyle !== null ? [' Your speech style edits are kept in the box and are not saved yet.'] : []),
                    ...(keptAppearance !== null ? [` Your ${appearanceName} edits are kept in the box and are not saved yet.`] : []),
                    ...(keptAudience !== null ? [` Your "${audienceLabel}" change is kept and not saved yet; the saved audience is ${audienceName(result.item.bio_known_by_all)}.`] : []),
                ].join('');
                notify((result.changed ? (compact ? 'Character saved.' : `Player background saved (revision ${result.item.revision}).`) : 'No change: this text was already saved.') + keptNotes, 'success');
            } catch (error) {
                if (!current(sequence)) return;
                if (error.status === 404) {
                    markMissing();
                } else if (error.status === 409 && error.message.startsWith('stale_revision')) {
                    Object.assign(background, { phase: 'conflict', sent: null });
                    await checkSaved();
                } else if (error.status >= 400 && error.status < 500) {
                    // Refused before anything was stored: the text stays for the user to correct.
                    Object.assign(background, { phase: 'ready', sent: null });
                    refresh();
                    showError(error.message);
                } else {
                    // No answer, a server failure or an unreadable answer: the save may or may not be stored, now or later.
                    background.phase = 'unknown';
                    refresh();
                    showError(`It is not known whether the ${compact ? 'character' : 'background'} was saved (${error.message}). Your text is kept and nothing is retried. Check the saved text before saving again.`);
                }
            }
        };

        view.text.addEventListener('input', refresh);
        if (withStyle) view.style.addEventListener('input', refresh);
        if (withAudience) view.audience.addEventListener('change', refresh);
        if (withAppearance) view.appearance.addEventListener('input', refresh);
        view.save.addEventListener('click', () => {
            if (current() && !view.save.disabled) save(draftFor(background.saved), background.saved.revision);
        });
        view.revert.addEventListener('click', () => {
            if (!current() || view.revert.disabled) return;
            const focused = [view.style, view.audience, view.appearance].find((control) => control !== null && document.activeElement === control);
            view.text.value = background.saved.background;
            if (withStyle) view.style.value = background.saved.speech_style;
            if (withAudience) view.audience.checked = background.saved.bio_known_by_all;
            if (withAppearance) view.appearance.value = background.saved.appearance;
            refresh();
            (focused ?? view.text).focus();
        });
        view.clear.addEventListener('click', () => {
            if (!current() || view.clear.disabled) return;
            const { saved } = background;
            const styleWarning = !withStyle ? ''
                : styleEdited(saved) ? ' The saved speech style is kept; your unsaved speech style edits stay in the box and are not saved.'
                    : ' The saved speech style is kept.';
            const audienceWarning = !withAudience ? ''
                : audienceEdited(saved) ? ` The saved audience (${audienceName(saved.bio_known_by_all)}) is kept; your unsaved "${audienceLabel}" change stays and is not saved.`
                    : ` The saved audience (${audienceName(saved.bio_known_by_all)}) is kept.`;
            const appearanceWarning = !withAppearance ? ''
                : appearanceEdited(saved) ? ` The saved ${appearanceName} is kept; your unsaved ${appearanceName} edits stay in the box and are not saved.`
                    : ` The saved ${appearanceName} is kept.`;
            if (!window.confirm(`Clear the saved ${textName} of this save? Any unsaved ${textName} text will also be lost.${styleWarning}${audienceWarning}${appearanceWarning}`)) return;
            // The visible draft must remain the clear request, including after a conflict or a lost answer.
            // Clearing never changes the saved speech style, audience or appearance: each is sent back as stored.
            view.text.value = '';
            save({
                background: '',
                ...(withStyle ? { speech_style: saved.speech_style } : {}),
                ...(withAudience ? { bio_known_by_all: saved.bio_known_by_all } : {}),
                ...(withAppearance ? { appearance: saved.appearance } : {}),
            }, saved.revision, true);
        });
        view.check.addEventListener('click', checkSaved);
        view.load.addEventListener('click', () => {
            if (!current() || view.load.hidden || view.load.disabled) return;
            const uncertain = background.phase === 'unknown';
            if (!window.confirm(`Discard your text and load the saved text?${uncertain ? ' The original save outcome remains unknown and it may still finish later.' : ''}`)) return;
            adopt(background.latest);
            notify(uncertain ? 'Loaded the observed saved text by your choice. The original save outcome remains unknown.' : 'Loaded the saved text.', 'success');
            view.text.focus();
        });
        view.overwrite.addEventListener('click', () => {
            if (!current() || view.overwrite.hidden || view.overwrite.disabled) return;
            const { latest } = background;
            const parts = [...(withStyle ? [textName, 'speech style'] : ['text']), ...(withAppearance ? [appearanceName] : []),
                ...(withAudience ? [`audience (${audienceName(view.audience.checked)})`] : [])];
            const what = parts.length > 1 ? `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}` : parts[0];
            if (!window.confirm(`Replace the saved ${what} (revision ${latest.revision}) with your version shown here?${background.phase === 'unknown' ? ' The original save outcome is still unknown; this makes a new revision-checked save.' : ''}`)) return;
            background.saved = latest;
            save(draftFor(latest), latest.revision);
        });

        refresh();
        const initialSequence = operation;
        fetchSaved().then((saved) => {
            if (current(initialSequence)) adopt(saved);
        }).catch((error) => {
            if (!current(initialSequence)) return;
            if (error.status === 404) {
                markMissing();
                return;
            }
            background.phase = 'failed';
            view.meta.textContent = 'Not loaded.';
            refresh();
            showError(`The player background could not be read (${error.message}). Go back and open it again.`);
        });
    };

    // A character ID as the API takes it: digits without sign or leading zero, at most the largest ID.
    const parseCharacterId = (text, max) => {
        const value = text.trim();
        return /^[1-9][0-9]{0,9}$/.test(value) && Number(value) <= max ? Number(value) : null;
    };

    // Edit NPC > Sentiments: the Feelings Toward The Player of this NPC in one playthrough (the active one
    // when there is one). Read-only, apart from Recalculate and Detailed Report. Nothing is read until the tab is shown.
    const renderNpcSentiments = (npc, container, token) => {
        const entity = state.entities.find(entry => entry.name === 'playthrough' && entry.sentiments);
        const limits = entity?.sentiments;
        // Feelings Toward The Player (sentiments): only when the schema announces the read-only
        // GET .../sentiments/{source}/player.
        const sentimentCap = limits?.path === 'sentiments' && limits.player_sentiments?.method === 'GET' && limits.player_sentiments.writes === false
            && limits.player_sentiments.path === 'player';
        const sourceId = sentimentCap ? parseCharacterId(String(npc.character_id), 2147483647) : null;
        if (sourceId === null) {
            container.innerHTML = '<p role="status">Feelings toward the player are unavailable for this record.</p>';
            return;
        }
        // Recalculate: only when the schema announces .../player-recalculation (GET estimate, POST queue, DELETE cancel) and its marker.
        const recalcCap = sentimentCap && limits.sentiments_recalculation?.path === 'player-recalculation'
            && typeof limits.sentiments_recalculation.marker === 'string' && limits.sentiments_recalculation.marker !== '' ? limits.sentiments_recalculation : null;
        // Detailed Report: only when the schema announces .../player-report (GET from the cache, POST also asks the model) and its marker.
        const reportCap = sentimentCap && limits.sentiments_report?.path === 'player-report'
            && typeof limits.sentiments_report.marker === 'string' && limits.sentiments_report.marker !== '' ? limits.sentiments_report : null;
        const sourceName = typeof npc.canonical_name === 'string' && npc.canonical_name !== '' ? npc.canonical_name : `NPC #${sourceId}`;
        const uid = `npc-sent-${sourceId}`;
        container.innerHTML = `<section class="npc-sent-panel" aria-labelledby="${uid}-heading">
            <h2 id="${uid}-heading" class="npc-sent-title">Sentiments</h2>
            <div class="npc-sent-scope"><span data-scope>Save: not chosen</span><span data-playthrough-status role="status"></span>
                <details data-playthrough-choices><summary>Switch Save</summary>
                    <label>Saves<select data-playthrough-list><option value="">Choose a save</option></select></label>
                    <div class="pagination"><button type="button" class="secondary" data-previous disabled>Previous</button><span data-range role="status">Open to load 50 saves.</span><button type="button" class="secondary" data-next disabled>Next</button><button type="button" class="secondary" data-refresh>Refresh choices</button></div>
                    <label>Save ID<input data-playthrough-id autocomplete="off" spellcheck="false"></label>
                    <button type="button" data-open-playthrough>Show Feelings</button>
                </details></div>
            <section class="npc-sent-player npc-sent-feelings" data-player-sentiments aria-labelledby="${uid}-sent-title" aria-describedby="${uid}-sent-note">
                <div class="npc-sent-player-head"><div>
                    <h3 id="${uid}-sent-title">Feelings Toward The Player</h3>
                    <p class="npc-sent-player-note" id="${uid}-sent-note">The 17 feelings ${escapeHtml(sourceName)} learned toward the player in this save, and the sentiment labels they give. Learned in the background while Sentiments is on for this NPC or its profile. Read-only.</p></div>
                    <button type="button" class="npc-sent-player-refresh" data-sent-refresh hidden>Refresh</button></div>
                <ul class="npc-sent-labels" data-sent-labels hidden></ul>
                <div class="npc-sent-bars" data-sent-bars hidden></div>
                <details class="npc-sent-zero" data-sent-zero hidden><summary data-sent-zero-summary>Zero Feelings</summary>
                    <div class="npc-sent-bars" data-sent-zero-bars></div></details>
                <p class="npc-sent-fade" data-sent-fade hidden></p>
                <p class="npc-sent-player-status" data-sent-status role="status" aria-live="polite">Choose a save to see the feelings of ${escapeHtml(sourceName)} toward the player.</p>
                <p class="npc-sent-settings" data-sent-settings hidden></p>
                ${reportCap ? `<div class="npc-sent-recalc" data-sent-report-row hidden>
                    <button type="button" class="secondary" data-sent-report>Detailed Report</button>
                    <span data-sent-report-status role="status" aria-live="polite"></span></div>` : ''}
                ${recalcCap ? `<div class="npc-sent-recalc" data-sent-recalc-row hidden>
                    <button type="button" class="secondary" data-sent-recalc>Recalculate</button>
                    <button type="button" class="secondary" data-sent-recalc-cancel hidden>Cancel Recalculation</button>
                    <span data-sent-recalc-status role="status" aria-live="polite"></span></div>` : ''}
            </section>
            <section class="npc-sent-player npc-sent-others" data-sent-others aria-labelledby="${uid}-others-title" hidden>
                <h3 id="${uid}-others-title">Feelings Toward Others (Seeded)</h3>
                <p class="npc-sent-player-note">The feelings ${escapeHtml(sourceName)} starts with toward other NPCs in this save, from its biography's sentiments. Learning between NPCs comes later, so they do not change or fade yet. Read-only.</p>
                <ul class="npc-sent-others-list" data-sent-others-list></ul>
            </section></section>`;
        const find = selector => container.querySelector(selector);
        const details = find('[data-playthrough-choices]'), list = find('[data-playthrough-list]');
        const id = find('[data-playthrough-id]'), open = find('[data-open-playthrough]');
        const previous = find('[data-previous]'), next = find('[data-next]'), refresh = find('[data-refresh]');
        const range = find('[data-range]'), status = find('[data-playthrough-status]'), scope = find('[data-scope]');
        const validId = value => typeof value === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
        const current = () => token === pageToken && container.isConnected;
        let offset = 0, total = 0, listed = false, reading = false, opening = false;
        // The playthrough shown.
        let shown = null;
        const markedHeaders = { 'Accept': 'application/json', 'Content-Type': 'application/json' };
        // Plain text of at most max characters. Control and bidirectional-override characters are dropped, and line
        // breaks become spaces. A blank text counts as none.
        const historyText = (value, max) => {
            if (typeof value !== 'string') return null;
            const text = value.replace(/[\t\n\r\u2028\u2029]+/g, ' ').replace(/[\u0000-\u001f\u007f-\u009f\u200b\u200e\u200f\u202a-\u202e\u2066-\u2069]/g, '')
                .replace(/ {2,}/g, ' ').trim();
            if (text === '') return null;
            const chars = [...text];
            return chars.length > max ? `${chars.slice(0, max).join('')}…` : text;
        };
        // Feelings Toward The Player. GET (no-store) .../sentiments/{source}/player answers {playthrough_id,
        // source_character_id, enabled, status (learned or none), vector (17 feelings 0-100), labels (type, category,
        // strength, displayName), evaluations, updated_gamets, history, fade (last interaction and now)}, trusted only for the playthrough shown and this NPC.
        // Read with the other panels when the playthrough shown changes and on Refresh. It never writes.
        const sentimentBox = sentimentCap ? find('[data-player-sentiments]') : null;
        const SENTIMENT_DIMENSIONS = ['Love','Affection','Desire','Trust','Respect','Gratitude','Loyalty','Protectiveness','Admiration','Submission','Rivalry','Fear','Distrust','Resentment','Hate','Contempt','Jealousy'];
        const HOSTILE_SENTIMENTS = new Set(['Fear','Distrust','Resentment','Hate','Contempt','Jealousy']);
        let sentimentSequence = 0, sentimentReading = false;
        const loadSentiments = async () => {
            if (!sentimentBox || !current()) return;
            const labelList = sentimentBox.querySelector('[data-sent-labels]'), bars = sentimentBox.querySelector('[data-sent-bars]');
            const zeroBox = sentimentBox.querySelector('[data-sent-zero]'), fadeLine = sentimentBox.querySelector('[data-sent-fade]');
            const statusLine = sentimentBox.querySelector('[data-sent-status]'), refreshButton = sentimentBox.querySelector('[data-sent-refresh]');
            const sequence = ++sentimentSequence;
            if (shown === null) {
                drawSeededOthers(null);
                labelList.hidden = true; bars.hidden = true; zeroBox.hidden = true; fadeLine.hidden = true; refreshButton.hidden = true;
                statusLine.textContent = `Choose a save to see the feelings of ${sourceName} toward the player.`;
                return;
            }
            const playthroughId = shown.playthrough_id;
            if (sentimentBox.dataset.for !== playthroughId) { labelList.hidden = true; bars.hidden = true; zeroBox.hidden = true; fadeLine.hidden = true; drawSeededOthers(null); }
            sentimentBox.dataset.for = playthroughId;
            sentimentReading = true; refreshButton.hidden = false; refreshButton.setAttribute('aria-disabled', 'true');
            sentimentBox.setAttribute('aria-busy', 'true');
            statusLine.textContent = 'Reading the feelings…';
            const still = () => current() && sequence === sentimentSequence && shown?.playthrough_id === playthroughId;
            try {
                const answer = await request(`/${encodeURIComponent(entity.name)}/${encodeURIComponent(playthroughId)}/${encodeURIComponent(limits.path)}/${sourceId}/player`,
                    { cache: 'no-store', signal: AbortSignal.timeout(15000) });
                if (!still()) return;
                const vector = answer?.vector;
                const valid = answer && answer.playthrough_id === playthroughId && answer.source_character_id === sourceId && typeof answer.enabled === 'boolean'
                    && ((answer.status === 'none' && vector === null)
                        || (answer.status === 'learned' && vector && SENTIMENT_DIMENSIONS.every(name => Number.isSafeInteger(vector[name]) && vector[name] >= 0 && vector[name] <= 100)
                            && Array.isArray(answer.labels)));
                if (!valid) throw new Error('the answer was for another save or NPC, or could not be read');
                drawSentimentSettings(answer);
                drawSeededOthers(answer.toward_npcs);
                const off = answer.enabled ? '' : ' Sentiments is off for this NPC, so nothing new is learned and its replies do not use them.';
                if (answer.status === 'none') {
                    labelList.hidden = true; bars.hidden = true; zeroBox.hidden = true; fadeLine.hidden = true;
                    statusLine.textContent = `${sourceName} has no learned feelings toward the player in this save yet.${off}`;
                    return;
                }
                labelList.replaceChildren(...(answer.labels.length ? answer.labels : [null]).map(label => {
                    const item = document.createElement('li');
                    if (label === null) { item.textContent = 'No sentiment label yet'; item.dataset.empty = '1'; return item; }
                    const name = typeof label.displayName === 'string' ? label.displayName : String(label.type ?? '');
                    item.textContent = name === label.type || typeof label.type !== 'string' ? name : `${name} (${label.type})`;
                    if (Number.isSafeInteger(label.strength)) item.title = `${label.category ?? ''} · strength ${label.strength}`.trim();
                    return item;
                }));
                // fade: the feelings at the last interaction (the player was present) and how much of Fade Time has passed
                // since. A feeling that faded shows its old value as a pale bar behind the current one, and "old→now".
                const fade = answer.fade, last = fade?.last?.vector;
                const faded = fade && last && SENTIMENT_DIMENSIONS.every(name => Number.isSafeInteger(last[name]) && last[name] >= 0 && last[name] <= 100)
                    && Number.isSafeInteger(fade.faded_percent) && Number.isSafeInteger(fade.elapsed_gamets) && typeof fade.elapsed === 'string'
                    && Number.isFinite(fade.fade_days) && Array.isArray(fade.last.labels) ? fade : null;
                const was = name => faded && last[name] > vector[name] ? last[name] : null;
                // Feelings at 0 now and at the last interaction sit in a closed Zero Feelings dropdown, so the bars show only what this NPC feels or felt.
                const drawRow = name => {
                    const row = document.createElement('div'), title = document.createElement('span'), track = document.createElement('span'), fill = document.createElement('span'), value = document.createElement('span');
                    row.className = 'npc-sent-row'; title.textContent = name; track.className = 'npc-sent-track';
                    fill.className = 'npc-sent-fill'; fill.style.width = `${vector[name]}%`; if (HOSTILE_SENTIMENTS.has(name)) fill.dataset.hostile = '1';
                    value.className = 'npc-sent-value'; value.textContent = String(vector[name]);
                    const before = was(name);
                    if (before !== null) {
                        const ghost = document.createElement('span');
                        ghost.className = 'npc-sent-was'; ghost.style.width = `${before}%`; if (HOSTILE_SENTIMENTS.has(name)) ghost.dataset.hostile = '1';
                        track.append(ghost); row.dataset.faded = '1'; value.textContent = `${before}→${vector[name]}`;
                    }
                    track.append(fill); row.append(title, track, value);
                    row.setAttribute('role', 'img');
                    row.setAttribute('aria-label', before === null ? `${name} ${vector[name]} of 100` : `${name} ${vector[name]} of 100, ${before} at the last interaction`);
                    return row;
                };
                const zero = SENTIMENT_DIMENSIONS.filter(name => vector[name] === 0 && was(name) === null);
                bars.replaceChildren(...SENTIMENT_DIMENSIONS.filter(name => !zero.includes(name)).map(drawRow));
                zeroBox.querySelector('[data-sent-zero-bars]').replaceChildren(...zero.map(drawRow));
                zeroBox.querySelector('[data-sent-zero-summary]').textContent = `Zero Feelings (${zero.length})`;
                labelList.hidden = false; bars.hidden = zero.length === SENTIMENT_DIMENSIONS.length; zeroBox.hidden = zero.length === 0;
                if (faded) {
                    const labelNames = labels => labels.map(label => typeof label?.displayName === 'string' ? label.displayName : String(label?.type ?? ''));
                    const then = labelNames(faded.last.labels), now = labelNames(answer.labels);
                    const changed = then.join('|') !== now.join('|') ? ` Labels at the last interaction: ${then.length ? then.join(', ') : 'none'}.` : '';
                    const days = `${faded.fade_days} game ${faded.fade_days === 1 ? 'day' : 'days'}`;
                    fadeLine.textContent = faded.elapsed_gamets === 0
                        ? 'Last interaction with the player: just now; nothing has faded yet.'
                        : `Last interaction with the player: ${faded.elapsed} of game time ago. `
                            + (faded.fade_days === 0 ? 'Fade Time is off, so nothing fades.'
                                : `Since then the feelings have faded ${faded.faded_percent}% of the way to zero (Fade Time ${days}); pale bars show the values at that interaction.`)
                            + changed;
                    fadeLine.hidden = false;
                } else {
                    fadeLine.hidden = true;
                }
                const count = Number.isSafeInteger(answer.evaluations) ? answer.evaluations : 0;
                statusLine.textContent = `Learned from ${count} ${count === 1 ? 'evaluation' : 'evaluations'}; feelings fade when they do not meet.${off}`;
            } catch (error) {
                if (!still()) return;
                labelList.hidden = true; bars.hidden = true; zeroBox.hidden = true; fadeLine.hidden = true; drawSeededOthers(null);
                const why = error?.name === 'TimeoutError' ? 'no answer in time' : error?.name === 'AbortError' || error instanceof TypeError ? 'the connection failed'
                    : historyText(String(error?.message ?? ''), 200) ?? 'no readable answer';
                statusLine.textContent = `The feelings toward the player could not be read (${why}). Nothing was changed.`;
            } finally {
                if (sequence === sentimentSequence) { sentimentReading = false; refreshButton.removeAttribute('aria-disabled'); sentimentBox.removeAttribute('aria-busy'); }
            }
        };
        // Feelings Toward Others (Seeded): toward_npcs of the same answer, one line per other NPC with its relation, its
        // strongest feelings and its labels. Hidden when there is none.
        function drawSeededOthers(others) {
            const box = find('[data-sent-others]');
            const rows = Array.isArray(others) ? others.filter(row => Number.isSafeInteger(row?.target_character_id) && row.vector && typeof row.vector === 'object'
                && SENTIMENT_DIMENSIONS.every(name => Number.isSafeInteger(row.vector[name]) && row.vector[name] >= 0 && row.vector[name] <= 100)) : [];
            box.querySelector('[data-sent-others-list]').replaceChildren(...rows.map(row => {
                const item = document.createElement('li'), name = document.createElement('strong');
                name.textContent = historyText(row.target_name, 128) ?? `NPC #${row.target_character_id}`;
                const feelings = SENTIMENT_DIMENSIONS.filter(feeling => row.vector[feeling] > 0).sort((left, right) => row.vector[right] - row.vector[left])
                    .slice(0, 3).map(feeling => `${feeling} ${row.vector[feeling]}`);
                const labels = (Array.isArray(row.labels) ? row.labels : []).map(label => typeof label?.displayName === 'string' ? label.displayName : null).filter(Boolean);
                const parts = [historyText(row.relation, 200), feelings.length ? feelings.join(', ') : 'no feelings above 0', labels.join(', ')].filter(Boolean);
                item.append(name, ` · ${parts.join(' · ')}`);
                return item;
            }));
            box.hidden = rows.length === 0;
        }
        sentimentBox?.querySelector('[data-sent-refresh]').addEventListener('click', () => { if (!sentimentReading) loadSentiments(); });
        // Effective settings: the numbers this NPC uses now (its own, else its profile's, else Global), from the read above.
        // A pending recalculation shows its progress; Recalculate asks for the estimate first and queues only after a confirmation.
        function drawSentimentSettings(answer) {
            const line = sentimentBox.querySelector('[data-sent-settings]'), settings = answer?.settings;
            const number = value => typeof value === 'number' && Number.isFinite(value);
            if (settings && ['reaction_strength', 'min_reaction', 'fade_days', 'prompt_min_feeling', 'prompt_feelings'].every(key => number(settings[key]))) {
                const fade = settings.fade_days === 0 ? 'never fade' : `fade over ${settings.fade_days} game ${settings.fade_days === 1 ? 'day' : 'days'}`;
                line.textContent = `Effective settings: reaction strength ${settings.reaction_strength}, minimum reaction ${settings.min_reaction}, feelings ${fade}; the prompt names up to ${settings.prompt_feelings} feelings of at least ${settings.prompt_min_feeling}. Change them in Settings, the profile or this NPC.`;
                line.hidden = false;
            } else {
                line.hidden = true;
            }
            const reportRow = reportCap ? sentimentBox.querySelector('[data-sent-report-row]') : null;
            if (reportRow) reportRow.hidden = answer?.status !== 'learned';
            if (!recalcCap) return;
            const row = sentimentBox.querySelector('[data-sent-recalc-row]'), status = sentimentBox.querySelector('[data-sent-recalc-status]');
            const cancel = sentimentBox.querySelector('[data-sent-recalc-cancel]'), job = answer?.recalculation;
            row.hidden = !answer?.enabled && !job;
            cancel.hidden = !job;
            if (job && Number.isSafeInteger(job.evaluations)) {
                const total = Number.isSafeInteger(job.estimated_evaluations) ? ` of about ${job.estimated_evaluations}` : '';
                status.textContent = `Recalculating in the background: ${job.evaluations}${total} evaluations done, ${job.requests ?? 0} model requests. The current feelings stay until it finishes.`;
            } else if (!sentimentRecalcBusy) {
                status.textContent = '';
            }
        }
        let sentimentRecalcBusy = false;
        const recalcPath = () => `/${encodeURIComponent(entity.name)}/${encodeURIComponent(shown.playthrough_id)}/${encodeURIComponent(limits.path)}/${sourceId}/player-recalculation`;
        const recalcHeaders = recalcCap ? { ...markedHeaders, 'X-Chim-Request': recalcCap.marker } : null;
        const recalcAct = async (work) => {
            if (sentimentRecalcBusy || !shown) return;
            const status = sentimentBox.querySelector('[data-sent-recalc-status]');
            sentimentRecalcBusy = true;
            try {
                await work(status);
            } catch (error) {
                const why = error?.name === 'TimeoutError' ? 'no answer in time' : error?.name === 'AbortError' || error instanceof TypeError ? 'the connection failed'
                    : historyText(String(error?.message ?? ''), 200) ?? 'no readable answer';
                status.textContent = `The recalculation could not be handled (${why}). Refresh to see whether it was queued.`;
            }
            // Re-read while still busy, so the message of this action stays next to the new state.
            try { await loadSentiments(); } finally { sentimentRecalcBusy = false; }
        };
        sentimentBox?.querySelector('[data-sent-recalc]')?.addEventListener('click', () => recalcAct(async (status) => {
            status.textContent = 'Counting what a recalculation would evaluate…';
            const estimate = await request(recalcPath(), { cache: 'no-store', signal: AbortSignal.timeout(60000) });
            const count = Number.isSafeInteger(estimate?.estimated_evaluations) ? estimate.estimated_evaluations : null;
            if (count === null) throw new Error('the estimate could not be read');
            const budget = Number.isSafeInteger(estimate.hourly_budget_left) && estimate.hourly_budget_left < count
                ? ` The worker may make only ${estimate.hourly_budget_left} more requests this hour, so if many answers are new the replay spreads over several hours.` : '';
            const amount = `${estimate.complete ? '' : 'at least '}${count} ${count === 1 ? 'evaluation' : 'evaluations'}`;
            if (!window.confirm(`Recalculate the feelings of ${sourceName} toward the player from the start of their history with the current settings?\n\nIt replays ${amount}: at most that many model requests. Answers already in the cache are free, and settings do not change the questions, so a replay after a settings change costs almost nothing.${budget}\n\nIt runs in the background; the current feelings stay until it finishes.`)) {
                status.textContent = 'Nothing was queued.';
                return;
            }
            await request(recalcPath(), { method: 'POST', headers: recalcHeaders, body: JSON.stringify({ confirm: true }), signal: AbortSignal.timeout(60000) });
            status.textContent = 'Recalculation queued.';
        }));
        // Detailed Report: the step-by-step replay as an HTML page in a new tab. The tab opens on the click (so no popup
        // blocker stops it) and shows the page once it is built. The first build reads the reply cache only and costs
        // nothing; when answers are missing it asks whether to ask the model for them (at most max_requests), and
        // otherwise shows the free report, which stops where the cache ends.
        let sentimentReportBusy = false;
        sentimentBox?.querySelector('[data-sent-report]')?.addEventListener('click', async () => {
            if (sentimentReportBusy || !shown) return;
            const status = sentimentBox.querySelector('[data-sent-report-status]');
            const path = `${apiBase}/${encodeURIComponent(entity.name)}/${encodeURIComponent(shown.playthrough_id)}/${encodeURIComponent(limits.path)}/${sourceId}/player-report`;
            const tab = window.open('', '_blank');
            if (tab) tab.document.title = 'Sentiment Report';
            const fetchReport = async (options) => {
                const response = await fetch(path, { cache: 'no-store', ...options });
                if (!response.ok) {
                    const body = await response.json().catch(() => ({}));
                    throw new Error(body.error || `The API returned HTTP ${response.status}.`);
                }
                return { html: await response.text(), uncached: response.headers.get('X-Chim-Sentiment-Uncached') ?? '0' };
            };
            sentimentReportBusy = true;
            status.textContent = 'Building the report from the cache…';
            try {
                let report = await fetchReport({ signal: AbortSignal.timeout(120000) });
                const missing = Number.parseInt(report.uncached, 10) || 0;
                if (missing > 0) {
                    const most = Math.min(missing, Number.isSafeInteger(reportCap.max_requests) ? reportCap.max_requests : missing);
                    if (window.confirm(`The cache does not hold every answer: ${report.uncached} ${missing === 1 ? 'evaluation is' : 'evaluations are'} not cached yet, so the free report stops there.\n\nAsk the model for them now? That makes up to ${most} model ${most === 1 ? 'request' : 'requests'} (within the hourly budget) and can take a few minutes. Cancel shows the free report.`)) {
                        status.textContent = 'Asking the model for the missing answers… this can take a few minutes.';
                        report = await fetchReport({ method: 'POST', headers: { 'Accept': 'text/html', 'Content-Type': 'application/json', 'X-Chim-Request': reportCap.marker },
                            body: JSON.stringify({ confirm: true }), signal: AbortSignal.timeout(660000) });
                    }
                }
                const url = URL.createObjectURL(new Blob([report.html], { type: 'text/html' }));
                setTimeout(() => URL.revokeObjectURL(url), 600000);
                if (tab && !tab.closed) {
                    tab.location.href = url;
                    status.textContent = 'Report opened in a new tab.';
                } else {
                    // The browser blocked the new tab: offer a link the user can open with a click of their own.
                    const link = document.createElement('a');
                    link.href = url; link.target = '_blank'; link.rel = 'noopener'; link.textContent = 'Open the Report';
                    status.replaceChildren('The browser blocked the new tab. ', link);
                }
            } catch (error) {
                if (tab && !tab.closed) tab.close();
                const why = error?.name === 'TimeoutError' ? 'no answer in time' : error?.name === 'AbortError' || error instanceof TypeError ? 'the connection failed'
                    : historyText(String(error?.message ?? ''), 200) ?? 'no readable answer';
                status.textContent = `The report could not be built (${why}).`;
            } finally {
                sentimentReportBusy = false;
            }
        });
        sentimentBox?.querySelector('[data-sent-recalc-cancel]')?.addEventListener('click', () => recalcAct(async (status) => {
            if (!window.confirm(`Cancel the recalculation of ${sourceName}? The current feelings stay as they are.`)) return;
            await request(recalcPath(), { method: 'DELETE', headers: recalcHeaders, signal: AbortSignal.timeout(15000) });
            status.textContent = 'Recalculation cancelled.';
        }));
        const controls = () => {
            list.disabled = reading || opening; id.disabled = opening; open.disabled = opening;
            previous.disabled = reading || opening || offset === 0;
            next.disabled = reading || opening || offset + 50 >= total;
            refresh.disabled = reading || opening;
        };
        // Shows the feelings of a verified playthrough.
        const show = (item, scopeLabel) => {
            shown = item;
            scope.textContent = `Save: ${window.SaveLabel ? window.SaveLabel.chip(item) : `${scopeLabel} · ${item.playthrough_id.slice(0, 8)}`}`;
            scope.title = `${scopeLabel} · Save ID ${item.playthrough_id}`;
            id.value = item.playthrough_id;
            status.textContent = '';
            loadSentiments();
        };
        const load = async requested => {
            if (!current() || reading || opening) return;
            reading = true; controls(); range.textContent = 'Loading saves…';
            try {
                for (let attempt = 0; attempt < 2; attempt++) {
                    const result = await request('/playthrough?' + new URLSearchParams({limit:'50',offset:String(requested),order:'playthrough_id'}), {cache:'no-store'});
                    if (!current()) return;
                    if (!Array.isArray(result.items) || !Number.isSafeInteger(result.total) || result.total < 0
                        || result.offset !== requested || result.limit !== 50
                        || result.items.length !== Math.min(50,Math.max(0,result.total-requested))) throw new Error('Incomplete save page.');
                    let last = '';
                    for (const item of result.items) {
                        if (!validId(item.playthrough_id) || item.playthrough_id <= last || typeof item.active !== 'boolean') throw new Error('Invalid save page.');
                        last = item.playthrough_id;
                    }
                    if (result.total > 0 && requested >= result.total) {
                        if (attempt) throw new Error('Save choices changed. Refresh to restart.');
                        requested = Math.floor((result.total-1)/50)*50; continue;
                    }
                    list.innerHTML = '<option value="">Choose a save</option>' + result.items.map(item => `<option value="${escapeHtml(item.playthrough_id)}">${escapeHtml(item.playthrough_id)}${item.active ? ' · Active' : ''}</option>`).join('');
                    offset = result.total ? requested : 0; total = result.total; listed = true;
                    range.textContent = total ? `${Math.min(offset+1,total)}–${Math.min(offset+50,total)} of ${total}` : 'No saves.';
                    break;
                }
            } catch (error) { if (current()) range.textContent = `Save choices could not be loaded (${error.message}). Your typed ID is kept.`; }
            finally { reading = false; if (current()) controls(); }
        };
        details.addEventListener('toggle', () => { if (details.open && !listed) load(offset); });
        previous.addEventListener('click', () => load(Math.max(0,offset-50)));
        next.addEventListener('click', () => load(offset+50));
        refresh.addEventListener('click', () => load(offset));
        list.addEventListener('change', () => { if (list.value) id.value = list.value; });
        open.addEventListener('click', async () => {
            if (!current() || opening) return;
            const selected = id.value.trim().toLowerCase();
            if (!validId(selected)) { status.textContent = 'Choose a save or enter its ID.'; id.focus(); return; }
            opening = true; controls(); status.textContent = 'Reading selected save…';
            let verified = null;
            try {
                const result = await request('/playthrough/' + encodeURIComponent(selected), {cache:'no-store'});
                if (!current()) return;
                if (result.item?.playthrough_id !== selected || typeof result.item.active !== 'boolean') throw new Error('The selected save could not be verified.');
                verified = result.item;
            } catch (error) { if (current()) status.textContent = `The save could not be opened (${error.message}). The feelings shown are kept.`; }
            finally { opening = false; if (current()) controls(); }
            if (verified !== null && current()) {
                details.open = false;
                show(verified, verified.active ? 'Active save' : 'Save');
            }
        });
        controls();
        // The first time the tab is shown, the active playthrough is read; without one, saved playthroughs are offered.
        const start = async () => {
            opening = true; controls(); status.textContent = 'Reading the active save…';
            let active = null;
            try {
                const result = await request('/playthrough?limit=1&filter[active]=true', { cache: 'no-store' });
                if (!current()) return;
                const first = Array.isArray(result.items) ? result.items[0] : undefined;
                if (first === undefined) status.textContent = 'No active save. Choose a save to show its feelings.';
                else if (!validId(first?.playthrough_id) || first.active !== true) throw new Error('The active save could not be verified.');
                else active = first;
            } catch (error) {
                if (current()) status.textContent = `The active save could not be read (${error.message}). Choose a save instead.`;
            } finally { opening = false; if (current()) controls(); }
            if (!current()) return;
            if (active !== null) show(active, 'Active save');
            else details.open = true;
        };
        const extra = container.closest('[data-npc-editor-extra]');
        if (!extra || !extra.hidden) { start(); return; }
        const watch = new MutationObserver(() => {
            if (!current()) { watch.disconnect(); return; }
            if (extra.hidden) return;
            watch.disconnect();
            start();
        });
        watch.observe(extra, { attributes: true, attributeFilter: ['hidden'] });
    };


    // Shared configuration summaries contain labels and presence flags, never API key material.
    const connectorSummaryHtml = (connectors) => Object.entries(connectors || {}).map(([name, item]) => {
        if (name === 'Middle-term consolidation') name = 'Recollections';
        const sources = { profile: 'This profile', npc_profile: 'NPC profile',
            global: 'Global setting', default: 'Built-in default', fallback: 'Built-in fallback connector', disabled: 'Disabled', selected: 'Saved selection', unset: 'No connector selected',
            standard: 'Standard', small_background: 'Small background', large_background: 'Large background', llm_global: 'Default background model', category: 'Category override', invalid_mode: 'Invalid conversation mode' };
        // Rotate is not a fallback: outside rotating exchanges it uses Standard by design.
        const fallback = item.requested_mode === 'rotate' ? 'Rotate mode, Standard outside rotating exchanges · '
            : item.requested_mode && item.effective_mode === 'standard' && item.requested_mode !== 'standard'
            ? 'Standard fallback · ' : '';
        const source = fallback + (sources[item.source] || item.source);
        const connector = item.connector_id === null ? '' : ` · ${cleanLabel(item.label) || (item.missing ? 'Missing connector' : 'Unnamed connector')}`;
        const badge = item.badge ? ` · Shared key: ${cleanLabel(item.badge.label) || 'Missing record'} (${item.badge.configured ? 'key stored' : 'empty or missing'})` : ' · No shared key selected';
        const text = source + connector + (item.model ? ' · ' + item.model : '') + (item.connector_id === null ? '' : badge);
        const link = item.connector_id !== null && !item.missing
            ? ` <a href="#entity/${encodeURIComponent(item.type)}-connector/${item.connector_id}">Edit connector</a>` : '';
        return `<li><strong>${escapeHtml(cleanLabel(item.mode_name) ? 'Chat mode: ' + cleanLabel(item.mode_name) : name)}</strong> ${escapeHtml(text)}${link}<div class="${item.readiness?.status === 'incomplete' ? 'error' : 'muted'}">${item.enabled === false ? 'Disabled by global setting. Saved selection: ' : ''}${escapeHtml(item.readiness?.message || '')}</div></li>`;
    }).join('');

    // Two stored switches edited as one choice in the generic editors, as on the Settings pages (settings.js keeps the same
    // table). Each option is the explicit [first, second] pair it saves; the readers let the first switch win.
    const settingPairs = [
        { id: 'context.history_timestamps', label: 'History timestamps', keys: ['context.exact_timestamps', 'context.rough_timestamps'],
            description: 'Time labels in conversation history. Relative adds rough labels such as “About an hour ago”; Exact adds in-game dates and times.',
            options: [['off', 'Off', [false, false]], ['relative', 'Relative', [false, true]], ['exact', 'Exact', [true, false]]] },
    ];
    const pairChoice = (pair, first, second) => pair.options[first === true ? 2 : second === true ? 1 : 0];

    // Read and save each setting separately so an unrelated draft survives a save or conflict.
    const renderSettings = async (path, container, token, definitions = null, preloaded = null, presentation = {}) => {
        container.innerHTML = '<p role="status">Loading settings…</p>';
        let response;
        try {
            response = preloaded ?? await request(path);
        } catch (error) {
            if (token === pageToken) container.textContent = error.message;
            return;
        }
        if (token !== pageToken) return;
        presentation.onLoad?.(response);

        const global = definitions !== null;
        const globalEntry = (item) => ({
            effective: item,
            override: { present: item.source === 'global', value: item.value, valid: true },
        });
        const routing = response.llm_routing;
        const backgroundDefault = 'llm.background.default_connector_id';
        const modeKey = 'llm.conversation_mode';
        const backgroundKeys = [backgroundDefault, 'llm.decisions_connector_id', 'llm.character_connector_id', 'llm.player_respeech_connector_id', 'llm.player_auto_chat_connector_id'];
        const isRoute = (key) => key === modeKey || backgroundKeys.includes(key);
        const settings = global ? definitions.map((entry) => ({
            ...entry, ...globalEntry(response.items.find((item) => item.key === entry.key)),
        })) : response.settings;
        const sources = {
            npc: 'NPC override', profile: 'Profile override', follower_profile: 'Follower profile', npc_defaults: 'Kept NPC exception', global: 'Global setting', default: 'Built-in default',
            npc_profile: 'Assigned profile', fallback: 'Built-in fallback connector', disabled: 'Disabled',
        };
        const sourceName = (item) => sources[item.source];
        const effectiveText = (entry) => {
            const ignored = (entry.effective.ignored || []).map((scope) => sources[scope].toLowerCase()).join(', ');
            const value = entry.type === 'multiline_text'
                ? (entry.effective.value !== '' ? `${Array.from(entry.effective.value).length} characters` : 'Blank')
                : JSON.stringify(entry.effective.value);
            return `${value} · ${sourceName(entry.effective)}${ignored ? ' · Invalid ' + ignored + ' skipped' : ''}`;
        };
        const control = (entry) => {
            const value = entry.override?.valid && entry.override.present ? entry.override.value : entry.effective?.value;
            const schema = entry.json_schema;
            // The Decisions route lists only decision connectors: the server's keyed list, else the decision models of the LLM list.
            const decisionRoute = entry.key === 'llm.decisions_connector_id';
            const choices = decisionRoute ? (Array.isArray(response.choices?.[entry.key]) ? response.choices[entry.key]
                : (response.choices?.llm || []).filter((option) => option?.decision_only === true
                    || ['typesafe/jev-router', 'typesafe/jev-1.13'].includes(String(option?.model || '').trim().toLowerCase())))
                : response.choices?.[isRoute(entry.key) ? 'llm' : entry.key];
            if (entry.key === modeKey) {
                const modes = entry.json_schema.enum;
                const saved = entry.effective.value;
                return '<select name="value">'
                    + (!modes.includes(saved) ? '<option value="" selected disabled>Invalid saved mode</option>' : '')
                    + modes.map((mode) => '<option value="' + mode + '"' + (mode === saved ? ' selected' : '') + '>'
                        + mode[0].toUpperCase() + mode.slice(1) + '</option>').join('')
                    + '</select>';
            }
            if (isRoute(entry.key)) {
                const saved = entry.override.value;
                const missing = entry.override.present && !choices.some((option) => Number(option.id) === saved);
                return '<select name="value">'
                    + (missing ? '<option value="invalid" selected disabled>' + (decisionRoute ? 'Choose a decision connector' : 'Saved selection is invalid or missing') + '</option>' : '')
                    + '<option value="">' + (entry.key === backgroundDefault ? 'Unset' : decisionRoute ? 'Use Small background' : 'Inherit') + '</option>'
                    + choices.map((option) => '<option value="' + Number(option.id) + '"' + (Number(option.id) === saved ? ' selected' : '') + '>'
                        + escapeHtml(connectorOption(option)) + '</option>').join('')
                    + '</select>';
            }
            if (choices) {
                const known = choices.some((option) => option.id === value);
                return `<select name="value">${['stt.connector_id','music.connector_id'].includes(entry.key) ? `<option value="0"${value === 0 ? ' selected' : ''}>Off</option>` : ''}
                    ${!known && value !== 0 ? `<option value="${escapeHtml(value)}" selected>Missing connector</option>` : ''}
                    ${choices.map((option) => `<option value="${option.id}"${option.id === value ? ' selected' : ''}>${escapeHtml(connectorTitle(option))}</option>`).join('')}</select>`;
            }
            if (entry.type === 'bool') {
                return `<select name="value"><option value="true"${value === true ? ' selected' : ''}>On</option><option value="false"${value === false ? ' selected' : ''}>Off</option></select>`;
            }
            if (schema.enum) {
                const options = schema.enum.map((item, index) =>
                    `<option value="${escapeHtml(item)}"${item === value ? ' selected' : ''}>${escapeHtml(schema.enumNames?.[index] ?? item)}</option>`);
                return `<select name="value">${options.join('')}</select>`;
            }
            if (entry.type === 'multiline_text') {
                return `<textarea name="value" rows="4">
${escapeHtml(value)}</textarea>`;
            }
            if (schema.type === 'array' || entry.type === 'pronunciation') {
                return `<textarea name="value" rows="3">${escapeHtml(JSON.stringify(value, null, 2))}</textarea>`;
            }
            if (schema.type === 'number' || schema.type === 'integer') {
                return `<input name="value" type="number" min="${schema.minimum}" max="${schema.maximum}" step="${schema.type === 'integer' ? 1 : 'any'}" value="${escapeHtml(value)}">`;
            }
            return `<input name="value" maxlength="${schema.maxLength}" value="${escapeHtml(value)}">`;
        };
        const summary = connectorSummaryHtml(response.connectors);
        const settingLabels = {
            'player.tts': 'Player TTS',
            'player.input_asterisks': 'Read or skip marked player input',
            'player.respeech_stage_directions': 'Allow stage directions in generated speech',
            'player.tts_connector_id': 'TTS Connector',
            'player.voice_id': 'VoiceID',
            'player.tts_filter_preset': 'Voice Filter',
            'player.menu_voice': 'Voice dialogue-menu choices',
            'player.menu_voice_mode': 'Dialogue choice wording',
            'player.menu_voice_wait': 'NPC answer timing',
            'player.menu_voice_skip_goodbye': 'Skip goodbye choices',
            'player.menu_voice_cold_wait_ms': 'Wait for an unready choice (ms)',
            'player.respeech': 'Player respeech',
            'player.auto_chat': 'Auto Chat',
            'book.comments_enabled': 'Companion reading comments',
            'oghma.enabled': 'Oghma knowledge',
            'oghma.max_articles': 'Maximum Oghma articles',
            'oghma.force_location': 'Prioritize location and hold',
            'oghma.force_race': 'Prioritize the NPC\'s race',
            'book.passages_before_comment': 'Passages before a comment',
            'dialogue.roleplay_guidance': 'Shared roleplay guidance',
            'dialogue.reply_language': 'Reply language',
            'dialogue.reply_language_from_voice': 'Use voice connector language when Automatic',
            'dialogue.connector.rotate': 'Rotate chat models',
            'dialogue.inline_narration.mode': 'NPC stage directions',
            'dialogue.inline_narration.strip_npc_marks': 'Clean up NPC emotes',
            'dialogue.inline_narration.preserve_in_context': 'Include stage directions in dialogue history',
            'context.include.ambient_dialogue': 'Include ambient dialogue',
            'context.max_events': 'History event limit',
            'context.max_tokens': 'Approximate history token budget',
        };
        // Reply word target keeps its stored value but is not edited in any UI.
        const ordinarySettings = settings.filter((entry) => !isRoute(entry.key));
        const groups = [...new Set(ordinarySettings.map((entry) => entry.group))];
        // Paired switches present here with their override state are edited as one choice row at the first key's place.
        const pairs = settingPairs.map((pair) => ({ ...pair, parts: pair.keys.map((key) => ordinarySettings.find((entry) => entry.key === key)) }))
            .filter((pair) => pair.parts.every((part) => part?.effective))
            .map((pair) => ({ ...pair, editable: pair.parts.every((part) => part.override) }));
        const pairOf = (entry) => pairs.find((pair) => pair.keys.includes(entry.key));
        const pairText = (pair) => {
            const [first, second] = pair.parts;
            const sourcesShown = [...new Set(pair.parts.map((part) => sourceName(part.effective)))].join(' and ');
            return `${pairChoice(pair, first.effective.value, second.effective.value)[1]} · ${sourcesShown}`;
        };
        const pairRow = (pair) => `
                    <form class="settings-row settings-pair" data-setting-pair="${escapeHtml(pair.id)}"><fieldset>
                        <legend>${escapeHtml(pair.label)}</legend>
                        <p class="muted">${escapeHtml(pair.description)}</p>
                        <p>Effective value <span data-effective>${escapeHtml(pairText(pair))}</span></p>
                        ${pair.editable ? `
                        <p class="muted" data-pair-note hidden></p>
                        <label>Setting <select name="mode"><option value="inherit">Inherit</option><option value="override">Override</option></select></label>
                        <label>${escapeHtml(pair.label)} <select name="value"></select></label><button type="submit" class="btn-save">Save setting</button>` : ''}
                        <p role="status" data-status></p>
                    </fieldset></form>`;
        // The paired row stands where the first of its keys is listed; the other key has no row of its own.
        const pairedRow = (entry) => {
            const pair = pairOf(entry);
            if (!pair) return null;
            return ordinarySettings.find((item) => pair.keys.includes(item.key)) === entry ? pairRow(pair) : '';
        };
        const routeSummary = (key, data) => {
            if (key === modeKey) {
                const active = data.connectors['Default dialogue model'];
                const mode = active.requested_mode;
                // Chat modes are user-defined: the mode's name comes from the server's per-mode routes.
                let name = mode;
                if (mode === 'rotate') name = 'Rotate';
                else if (cleanLabel(data.llm_routing?.conversation?.[mode]?.mode_name)) name = cleanLabel(data.llm_routing.conversation[mode].mode_name);
                const label = name ? 'Active route (' + name + ')' : 'Active route';
                return connectorSummaryHtml({ [label]: active });
            }
            return connectorSummaryHtml({ Effective: data.llm_routing.background[key] });
        };
        const routeRow = (key, label) => {
            const entry = settings.find((item) => item.key === key);
            return '<form class="settings-row route-row" data-setting="' + key + '"><div class="route-controls">'
                + '<label>' + escapeHtml(label) + control(entry) + '</label><button type="submit" class="btn-save">Save</button></div>'
                + '<ul data-route="' + key + '">' + routeSummary(key, response) + '</ul>'
                + '<p role="status" data-status></p></form>';
        };
        const unavailable = (tasks) => '<p class="route-tasks">' + escapeHtml(tasks.join(', ')) + ' · Not implemented</p>';
        // Chat modes (edited in Settings) and the legacy fallback connectors (default background, Characters & World)
        // are not edited here; their stored values are left alone.
        const routingHtml = routing ? '<section class="routing-section"><h2>Chat models</h2>'
            + '<p>New dialogue uses the active mode.</p>'
            + routeRow(modeKey, 'Active chat mode')
            + unavailable(['Narrator dialogue'])
            + '</section><section class="routing-section"><h2>Background models</h2>'
            + '<h3>Decisions</h3>' + routeRow('llm.decisions_connector_id', 'Decision connector')
            + unavailable(['Speech targeting', 'Scene classification', 'Quest-intent classification'])
            + '<h3>Player respeech</h3>' + routeRow('llm.player_respeech_connector_id', 'Player respeech model')
            + '<h3>Auto Chat</h3>' + routeRow('llm.player_auto_chat_connector_id', 'Auto Chat model')
            + unavailable(['Quest creation', 'Quest authoring', 'Profile updates', 'Director', 'Background Life'])
            + '<h3>Memory</h3><p>Read only here. Managed by existing memory settings.</p><ul>'
            + connectorSummaryHtml(routing.memory) + '</ul></section>' : '';
        const warnings = (response.warnings || []).map((message) => `<p class="error">${escapeHtml(message)}</p>`).join('');
        container.innerHTML = `${routingHtml}
            ${summary ? `<h2>Effective Connectors</h2><ul data-connectors>${summary}</ul><p class="muted">${presentation.player ? 'Player TTS uses the saved global connector and voice. NPC voice selection stays independent. Providers have not been tested.' : 'Saved configuration only. Connectivity, credits, model availability and voices have not been tested. NPC profiles can override the application defaults. Chat uses the connector of the active chat mode.'}</p>` : ''}
            ${global ? '' : '<h2>Behavior settings</h2>'}${warnings}
            ${groups.map((group) => `<details><summary>${escapeHtml(presentation.player && group === 'player' ? 'Voice defaults' : group)}</summary>
                ${ordinarySettings.filter((entry) => entry.group === group).map((entry) => pairedRow(entry) ?? `
                    <form class="settings-row" data-setting="${escapeHtml(entry.key)}"><fieldset>
                        <legend>${escapeHtml(settingLabels[entry.key] ?? entry.key)}</legend>
                        <p class="muted">${escapeHtml(entry.description)}</p>
                        <p>Effective value <span data-effective>${escapeHtml(effectiveText(entry))}</span></p>
                        ${entry.override ? `<label>Setting <select name="mode"><option value="inherit">${presentation.player ? 'Built-in default' : 'Inherit'}</option><option value="override"${entry.override.present ? ' selected' : ''}>${presentation.player ? 'Set globally' : 'Override'}</option></select></label>
                        <label>Value ${control(entry)}</label><button type="submit" class="btn-save">Save setting</button>` : ''}
                        <p role="status" data-status>${entry.override?.valid === false ? 'The stored override is invalid and is skipped. Choose a new value or inherit.' : ''}</p>
                    </fieldset></form>`).join('')}
            </details>`).join('')}`;

        const drafts = [];
        let summaryRead = 0;
        // Refresh only the saved summary after writes; leave every unsaved setting control alone.
        // With onLoad (the NPC editor), the shown effective values are refreshed too; drafts and their revisions are not.
        // Answers false only when this read failed.
        const refreshConnectors = async () => {
            const read = ++summaryRead;
            const summaryElement = container.querySelector('[data-connectors]');
            if (!summaryElement && !presentation.onLoad) return true;
            if (summaryElement) summaryElement.textContent = 'Refreshing saved connector selection…';
            try {
                const latest = await request(path, { cache: 'no-store' });
                // A newer read replaces this one and shows its own outcome.
                if (token !== pageToken || read !== summaryRead) return true;
                if (summaryElement) summaryElement.innerHTML = connectorSummaryHtml(presentation.player
                    ? {'Player voice':latest.connectors['Player voice']} : latest.connectors);
                for (const list of container.querySelectorAll('[data-route]')) {
                    list.innerHTML = routeSummary(list.dataset.route, latest);
                }
                if (presentation.onLoad && !global) {
                    for (const entry of ordinarySettings) {
                        const updated = latest.settings?.find((item) => item.key === entry.key);
                        const effective = container.querySelector(`[data-setting="${entry.key}"] [data-effective]`);
                        if (updated?.effective && effective) effective.textContent = effectiveText({ ...entry, effective: updated.effective });
                    }
                    for (const pair of pairs) {
                        const fresh = pair.parts.map((part) => latest.settings?.find((item) => item.key === part.key)?.effective);
                        if (fresh.every(Boolean)) paintPairEffective(pair, fresh);
                    }
                    presentation.onLoad(latest);
                }
                return true;
            } catch {
                if (token === pageToken && read === summaryRead && summaryElement) summaryElement.textContent = 'Could not refresh connector status. Reload to check the saved selection.';
                return false;
            }
        };
        presentation.expose?.({ refresh: refreshConnectors });
        settingsDirty = () => container.isConnected && drafts.some((draft) => draft());
        const updateEffective = (entry) => {
            const row = container.querySelector(`[data-setting="${entry.key}"]`);
            const effective = row?.querySelector('[data-effective]');
            if (effective) effective.textContent = effectiveText(entry);
        };
        // The shown effective choice and each raw switch, from the given effective reads (the entries' own by default).
        function paintPairEffective(pair, effectives = pair.parts.map((part) => part.effective)) {
            const row = container.querySelector(`[data-setting-pair="${pair.id}"]`);
            if (!row) return;
            const shown = pair.parts.map((part, index) => ({ ...part, effective: effectives[index] }));
            row.querySelector('[data-effective]').textContent = pairText({ ...pair, parts: shown });
        }
        // A choice or Inherit changes both keys in one request, each guarded by the state or revision this page read.
        // Show the effective choice for a mixed pair without replacing either stored value until the choice changes.
        for (const pair of pairs.filter((item) => item.editable)) {
            const form = container.querySelector(`[data-setting-pair="${pair.id}"]`);
            const mode = form.elements.namedItem('mode');
            const value = form.elements.namedItem('value');
            const button = form.querySelector('button');
            const status = form.querySelector('[data-status]');
            const note = form.querySelector('[data-pair-note]');
            value.replaceChildren(...pair.options.map(([id, text]) => new Option(text, id)));
            let savedMode = 'inherit', savedValue = '';
            let busy = false;
            const read = () => {
                const [first, second] = pair.parts;
                const states = pair.parts.map((part) => part.override);
                const invalid = states.some((state) => state.present && state.valid === false);
                const present = states.map((state) => state.present);
                const option = pair.options.find(([, , values]) => values[0] === first.override.value && values[1] === second.override.value);
                const canonical = !invalid && present[0] === present[1] && (!present[0] || Boolean(option));
                savedMode = present.some(Boolean) ? 'override' : 'inherit';
                const applies = pairChoice(pair, first.effective.value, second.effective.value);
                savedValue = applies[0];
                note.hidden = canonical;
                note.textContent = invalid ? 'A stored override is invalid and is skipped. Choose a different value or inherit to replace it.'
                    : 'The two settings have mixed values or sources. Selecting a different option saves both together.';
                mode.value = savedMode;
                value.value = savedValue;
                paintPairEffective(pair);
            };
            read();
            const changed = () => mode.value !== savedMode || (mode.value === 'override' && value.value !== savedValue);
            drafts.push(() => busy || changed());
            const refresh = () => {
                mode.disabled = busy;
                value.disabled = busy || mode.value === 'inherit';
                button.disabled = busy || !changed();
            };
            refresh();
            form.addEventListener('input', refresh);
            form.addEventListener('change', refresh);
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (busy || !changed()) return;
                const present = mode.value === 'override';
                const chosen = pair.options.find(([id]) => id === value.value);
                if (present && !chosen) return;
                const changes = Object.fromEntries(pair.parts.map((part, index) => {
                    const expected = global
                        ? (part.override.present ? { present: true, value: part.override.value } : { present: false })
                        : part.override.revision;
                    return [part.key, present ? { present: true, value: chosen[2][index], expected } : { present: false, expected }];
                }));
                busy = true;
                refresh();
                status.textContent = 'Saving…';
                try {
                    const result = await request(path, { method: 'PATCH', body: JSON.stringify({ changes }) });
                    if (token !== pageToken) return;
                    const updated = pair.parts.map((part) => global
                        ? result.items?.find((item) => item.key === part.key)
                        : result.settings?.find((item) => item.key === part.key));
                    if (updated.some((item, index) => !item || (global ? (item.source === 'global') !== present
                        : item.override?.present !== present || typeof item.override.revision !== 'string')
                        || (present && (global ? item.value : item.override.value) !== chosen[2][index]))) {
                        throw new Error('Invalid setting response. Reload to check the saved outcome.');
                    }
                    pair.parts.forEach((part, index) => {
                        if (global) Object.assign(part, globalEntry(updated[index]));
                        else { part.override = updated[index].override; part.effective = updated[index].effective; }
                    });
                    read();
                    status.textContent = 'Saved.';
                    for (const part of pair.parts) presentation.onSaved?.(part);
                    await refreshConnectors();
                } catch (error) {
                    if (token === pageToken) status.textContent = error.status === 409
                        ? `${error.message} Nothing was saved; copy your choice before reloading.` : error.message;
                } finally {
                    busy = false;
                    if (token === pageToken) refresh();
                }
            });
        }
        for (const entry of settings) {
            if (!entry.override || pairOf(entry)) continue;
            const form = container.querySelector(`[data-setting="${entry.key}"]`);
            const mode = form.elements.namedItem('mode');
            const value = form.elements.namedItem('value');
            const button = form.querySelector('button');
            const status = form.querySelector('[data-status]');
            let saved = value.value;
            let busy = false;
            const changed = () => mode
                ? (mode.value === 'override') !== entry.override.present || (mode.value === 'override' && value.value !== saved)
                : value.value !== saved;
            drafts.push(() => busy || changed());
            const refresh = () => {
                if (mode) mode.disabled = busy;
                value.disabled = busy || mode?.value === 'inherit';
                button.disabled = busy || (!changed() && entry.override.valid);
            };
            refresh();
            form.addEventListener('input', refresh);
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (busy) return;
                try {
                    const present = mode ? mode.value === 'override' : value.value !== '';
                    let proposed = value.value;
                    if (present && ['boolean', 'integer', 'number', 'array'].includes(entry.json_schema.type)) {
                        proposed = JSON.parse(proposed);
                    }
                    if (present && entry.type === 'multiline_text' && Array.from(proposed).length > entry.json_schema.maxLength) {
                        status.textContent = `Use ${entry.json_schema.maxLength.toLocaleString()} characters or fewer.`;
                        return;
                    }
                    const expected = global
                        ? { present: entry.override.present, value: entry.override.value }
                        : entry.override.revision;
                    busy = true;
                    refresh();
                    status.textContent = 'Saving…';
                    const destination = path + '/' + encodeURIComponent(entry.key);
                    const body = { present, value: proposed, expected };
                    const result = await request(destination, { method: 'PATCH', body: JSON.stringify(body) });
                    if (token !== pageToken) return;
                    if (global) {
                        Object.assign(entry, globalEntry(result.item));
                        updateEffective(entry);
                    } else {
                        const updated = result.settings.find((item) => item.key === entry.key);
                        entry.override = updated.override;
                        entry.effective = updated.effective;
                        updateEffective(entry);
                    }
                    if (entry.type === 'multiline_text' && !entry.override.present) {
                        value.value = entry.effective.value;
                    }
                    saved = value.value;
                    status.textContent = 'Saved.';
                    presentation.onSaved?.(entry);
                    await refreshConnectors();
                } catch (error) {
                    if (token === pageToken) status.textContent = error.status === 409
                        ? `${error.message} Copy your draft before reloading.` : error.message;
                } finally {
                    busy = false;
                    if (token === pageToken) refresh();
                }
            });
        }
    };

    // Short labels and help for the Player voice rows. Another player.* setting keeps its key and description.
    const playerVoiceText = {
        'player.tts': ['Speak my lines', 'Reads your own lines aloud.'],
        'player.tts_connector_id': ['Voice service', 'The TTS connector for your lines.'],
        'player.respeech': ['Respeech', 'Rewords your voiced lines in your character’s speech style before they are spoken. Needs Speak my lines.'],
        'player.voice_id': ['Voice ID', 'Blank uses your character’s own game voice, from race and sex, as NPCs do.'],
        'player.tts_filter_preset': ['Voice filter', 'Applied after synthesis. If it fails, the plain line plays.'],
        'player.menu_voice': ['Voice my dialogue choices', 'Speaks the choice you pick in the vanilla dialogue menu before the NPC answers. Needs Speak my lines.'],
        'player.menu_voice_mode': ['Dialogue choice wording', 'In character rewords the choice with the respeech model; the menu text is unchanged.'],
        'player.menu_voice_wait': ['NPC answer timing', 'When the NPC starts answering a voiced choice.'],
        'player.menu_voice_skip_goodbye': ['Skip goodbye choices', 'Back and other navigation is never voiced.'],
        'player.menu_voice_cold_wait_ms': ['Wait for an unready choice (ms)', '0 to 5000. After this the NPC answers without your voice.'],
        'player.spectator': ['Spectator mode', 'NPCs act as if you are not there.'],
        'player.auto_chat': ['Auto Chat', 'The chat’s Auto Chat mode (or a ** line) writes your spoken line from a short instruction. Off refuses those lines; nothing is said.'],
    };
    // The rows shown at once; every other voice setting sits under More voice options.
    const playerMainVoiceKeys = ['player.tts', 'player.tts_connector_id', 'player.voice_id', 'player.respeech', 'player.menu_voice'];

    // Save each voice setting against its last known value so concurrent edits return 409.
    // Reset clears the saved override and restores the built-in default.
    const renderPlayerVoice = async (container, token) => {
        let config;
        try {
            config = await request('/config');
        } catch (error) {
            if (token === pageToken) container.innerHTML = `<p class="error" role="alert">Voice settings could not be read. ${escapeHtml(error.message)}</p>`;
            return;
        }
        if (token !== pageToken || !container.isConnected) return;
        const definitions = state.entities.find((entry) => entry.name === 'config')?.settings.filter((entry) => entry.group === 'player' && !movedPlayerRows.includes(entry.key)) || [];
        const connectorKey = 'player.tts_connector_id';
        const connectorChoices = config.choices?.[connectorKey] || [];
        const asText = (value) => (value === null || value === undefined ? '' : String(value));

        // A row: its definition, saved state and how its control reads, shows and checks a value.
        const rows = [];
        for (const definition of definitions) {
            const item = config.items.find((candidate) => candidate.key === definition.key);
            if (!item) continue;
            const schema = definition.json_schema || {};
            const [label, help] = playerVoiceText[definition.key] ?? [definition.key, definition.description || ''];
            const row = {
                key: definition.key, unit: definition.unit, label, help, schema, item, declaredDefault: definition.default ?? null, busy: false,
                saved: { present: item.source === 'global', value: item.value ?? null },
                group: playerMainVoiceKeys.includes(definition.key) ? 'main' : 'more',
                id: `player-voice-${definition.key.replace(/[^a-z0-9]+/gi, '-')}`,
                options: null, kind: 'text',
            };
            if (schema.type === 'boolean') row.kind = 'bool';
            else if (definition.key === connectorKey) {
                row.kind = 'select';
                row.options = connectorChoices.map((option) => [String(option.id), connectorTitle(option)]);
            } else if (Array.isArray(schema.enum)) {
                row.kind = 'select';
                row.options = schema.enum.map((value, index) => [String(value), String(schema.enumNames?.[index] ?? value)]);
            } else if (schema.type === 'number' || schema.type === 'integer') row.kind = 'number';
            else if (schema.type !== 'string') continue;
            rows.push(row);
        }
        const rowOf = (key) => rows.find((row) => row.key === key);
        // The control's text when the built-in default applies: the effective value read, else the declared default.
        const inheritedText = (row) => (row.saved.present ? asText(row.declaredDefault) : asText(row.item.value));
        const savedText = (row) => (row.saved.present ? asText(row.saved.value) : inheritedText(row));

        const controlHtml = (row) => {
            const described = `${row.id}-help`;
            const attributes = `id="${row.id}" name="value" aria-describedby="${described}"`;
            const current = savedText(row);
            if (row.kind === 'bool') {
                return `<input ${attributes} type="checkbox"${current === 'true' ? ' checked' : ''}>`;
            }
            if (row.kind === 'select') {
                // A saved value missing from the choices stays shown, so it is never replaced silently.
                const missing = current !== '' && !row.options.some(([value]) => value === current)
                    ? `<option value="${escapeHtml(current)}" selected>${escapeHtml(row.key === connectorKey ? 'Missing connector' : `${current} (not available)`)}</option>` : '';
                return `<select ${attributes}>${missing}${row.options.map(([value, text]) =>
                    `<option value="${escapeHtml(value)}"${value === current ? ' selected' : ''}>${escapeHtml(text)}</option>`).join('')}</select>`;
            }
            if (row.kind === 'number') {
                const { minimum, maximum } = row.schema;
                return `<input ${attributes} type="number" inputmode="decimal"${minimum !== undefined && minimum !== null ? ` min="${minimum}"` : ''}`
                    + `${maximum !== undefined && maximum !== null ? ` max="${maximum}"` : ''} step="${row.schema.type === 'integer' ? 1 : 0.01}"`
                    + ` value="${escapeHtml(current)}">`;
            }
            const limit = row.schema.maxLength;
            return `<input ${attributes} type="text"${limit ? ` maxlength="${limit}"` : ''} autocomplete="off" spellcheck="false"`
                + ` value="${escapeHtml(current)}">`;
        };
        // Show validation errors beside the setting.
        const rowHtml = (row) => `<form class="player-voice-row" data-setting="${escapeHtml(row.key)}" novalidate>
                <label class="player-voice-label" for="${row.id}">${escapeHtml(row.label)}</label>
                <div class="player-voice-control">${controlHtml(row)}</div>
                <p class="muted player-voice-help" id="${row.id}-help">${escapeHtml(row.help)}</p>
                <div class="player-voice-actions">
                    <button type="submit" class="save-button" hidden>Save</button>
                    <button type="button" class="secondary" data-undo hidden>Undo</button>
                    <button type="button" class="player-link-button" data-reset hidden aria-label="Reset ${escapeHtml(row.label)} to the default">Reset to default</button>
                </div>
                <p class="player-voice-status" role="status" data-status></p>
            </form>`;
        // Rows keep the order of the short list above; a setting it does not name follows in definition order.
        const placed = (row) => { const index = Object.keys(playerVoiceText).indexOf(row.key); return index < 0 ? 1e9 : index; };
        const main = rows.filter((row) => row.group === 'main').sort((left, right) => placed(left) - placed(right));
        const more = rows.filter((row) => row.group === 'more').sort((left, right) => placed(left) - placed(right));
        const summary = config.connectors?.['Player voice'] ? connectorSummaryHtml({ 'Player voice': config.connectors['Player voice'] }) : '';
        container.innerHTML = `<div class="player-voice-rows">${main.map(rowHtml).join('')}</div>
            <details class="player-voice-more">
                <summary>More voice options<span class="player-more-count" data-more-count></span></summary>
                ${more.length ? `<div class="player-voice-rows">${more.map(rowHtml).join('')}</div>` : ''}
                ${summary ? `<div class="player-voice-service"><h3>Voice service status</h3><ul data-connectors>${summary}</ul></div>` : ''}
            </details>`;
        const moreDetails = container.querySelector('.player-voice-more');
        const moreCount = container.querySelector('[data-more-count]');

        const textOf = (row) => (row.kind === 'bool' ? String(row.control.checked) : row.control.value);
        const show = (row, text) => {
            if (row.kind === 'bool') row.control.checked = text === 'true';
            else row.control.value = text;
        };
        const wanted = (row) => row.mode === 'override';
        const changed = (row) => wanted(row) !== row.saved.present || (wanted(row) && textOf(row) !== asText(row.saved.value));
        // Checks and converts the value a row would save; null with the row's message when it cannot be sent.
        const parse = (row, text) => {
            if (row.kind === 'bool') return { value: text === 'true' };
            if (row.key === connectorKey || row.schema.type === 'integer' || row.schema.type === 'number') {
                const value = text.trim() === '' ? NaN : Number(text);
                const { minimum, maximum } = row.schema;
                if (!Number.isFinite(value) || (row.schema.type === 'integer' && !Number.isInteger(value))
                    || (typeof minimum === 'number' && value < minimum) || (typeof maximum === 'number' && value > maximum)) {
                    return { error: typeof minimum === 'number' && typeof maximum === 'number'
                        ? `Use a number from ${minimum} to ${maximum}.` : 'Use a number.' };
                }
                return { value };
            }
            return { value: text };
        };

        const paint = (row) => {
            const dirty = changed(row);
            row.control.disabled = row.busy;
            row.save.hidden = !dirty && !row.busy;
            row.save.disabled = row.busy || !dirty;
            row.undo.hidden = !dirty || row.busy;
            row.reset.hidden = false;
            row.reset.disabled = row.busy || !wanted(row);
            row.reset.classList.toggle('sc-changed', wanted(row));
            row.refresh();
            row.form.classList.toggle('is-changed', dirty);
            const unsaved = rows.filter((candidate) => candidate.control && candidate.group !== 'main' && changed(candidate)).length;
            if (moreCount) moreCount.textContent = unsaved ? ` · ${unsaved} unsaved` : '';
        };
        const setStatus = (row, text, problem = false) => {
            row.status.textContent = text;
            row.status.classList.toggle('error-text', problem);
            // A problem inside More voice options opens it, so the message is seen.
            if (problem && row.group !== 'main' && moreDetails) moreDetails.open = true;
        };

        const refreshSummary = (connectors) => {
            const list = container.querySelector('[data-connectors]');
            if (list && connectors?.['Player voice']) list.innerHTML = connectorSummaryHtml({ 'Player voice': connectors['Player voice'] });
        };

        for (const row of rows) {
            const form = container.querySelector(`[data-setting="${row.key}"]`);
            Object.assign(row, {
                form, control: form.elements.namedItem('value'), save: form.querySelector('button[type="submit"]'),
                undo: form.querySelector('[data-undo]'), reset: form.querySelector('[data-reset]'), status: form.querySelector('[data-status]'),
                mode: row.saved.present ? 'override' : 'inherit',
            });
            const edited = () => {
                row.control.removeAttribute('aria-invalid');
                row.mode = !row.saved.present && textOf(row) === inheritedText(row) ? 'inherit' : 'override';
                if (!row.busy) setStatus(row, '');
                paint(row);
            };
            row.refresh = ChimSettingControls.enhance(row.control, {
                key:row.key, label:row.label, unit:row.unit, choice:row.kind === 'select' && row.key !== connectorKey,
            });
            row.control.addEventListener('input', edited);
            row.control.addEventListener('change', edited);
            row.undo.addEventListener('click', () => {
                row.mode = row.saved.present ? 'override' : 'inherit';
                show(row, savedText(row));
                row.control.removeAttribute('aria-invalid');
                setStatus(row, '');
                paint(row);
                row.control.focus();
            });
            row.reset?.addEventListener('click', () => {
                row.mode = 'inherit';
                show(row, inheritedText(row));
                setStatus(row, 'Default staged. Save to apply.');
                paint(row);
                (row.save.hidden ? row.control : row.save).focus();
            });
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (row.busy || !changed(row)) return;
                const present = wanted(row);
                let value;
                if (present) {
                    const parsed = parse(row, textOf(row));
                    if (parsed.error) {
                        row.control.setAttribute('aria-invalid', 'true');
                        setStatus(row, `${parsed.error} Nothing was sent.`, true);
                        row.control.focus();
                        return;
                    }
                    value = parsed.value;
                }
                row.busy = true;
                paint(row);
                setStatus(row, 'Saving…');
                try {
                    const body = { present, ...(present ? { value } : {}), expected: { present: row.saved.present, value: row.saved.value } };
                    const result = await request(`/config/${encodeURIComponent(row.key)}`, { method: 'PATCH', body: JSON.stringify(body) });
                    if (token !== pageToken || !container.isConnected) return;
                    if (!result?.item || result.item.key !== row.key) throw new Error('The answer did not name this setting. Reload to check what was saved.');
                    row.item = result.item;
                    row.saved = { present: result.item.source === 'global', value: result.item.value ?? null };
                    row.mode = row.saved.present ? 'override' : 'inherit';
                    show(row, savedText(row));
                    setStatus(row, row.saved.present ? 'Saved.' : 'Saved. The default applies.');
                    refreshSummary(result.connectors);
                } catch (error) {
                    if (token !== pageToken || !container.isConnected) return;
                    const unknown = !error.status || error.status >= 500;
                    setStatus(row, error.status === 409 ? `${error.message} Copy your change before reloading.`
                        : unknown ? `${error.message} It is not known whether this was saved. Reload to check before saving again.` : error.message, true);
                } finally {
                    if (token === pageToken && container.isConnected) {
                        row.busy = false;
                        paint(row);
                        // The Save button hides once saved, so focus goes back to the control.
                        if (row.save.hidden && [document.body, row.save].includes(document.activeElement)) row.control.focus();
                    }
                }
            });
            paint(row);
        }
        settingsDirty = () => container.isConnected && rows.some((row) => row.busy || changed(row));

        // Export and Import: the character of the open save (when one is open) and these voice settings, without the
        // voice service connector, which belongs to this server. Imported values stay unsaved edits until saved.
        const actions = page.querySelector('[data-player-transfer]');
        const transferStatus = page.querySelector('[data-player-transfer-status]');
        if (!actions || !transferStatus || !window.ChimSettingsTransfer?.bindValues) return;
        const transferRows = rows.filter((row) => row.key !== connectorKey);
        const limits = state.entities.find((entry) => entry.name === 'playthrough')?.background;
        const characterCard = () => (background?.view.text.isConnected && page.contains(background.view.text) && background.saved ? background : null);
        window.ChimSettingsTransfer.bindValues({
            scope: 'player', toolbar: actions, status: transferStatus, definitions, keys: new Set(transferRows.map((row) => row.key)),
            characterLimits: { background: limits?.max_length, speech_style: limits?.speech_style_max_length, appearance: limits?.appearance_max_length },
            read: () => {
                const settings = {}, defaults = [];
                for (const row of transferRows) {
                    if (row.saved.present) settings[row.key] = row.saved.value;
                    else defaults.push(row.key);
                }
                const saved = characterCard()?.saved;
                const character = saved ? Object.fromEntries(['background', 'speech_style', 'appearance', 'bio_known_by_all']
                    .filter((field) => saved[field] !== undefined).map((field) => [field, saved[field]])) : null;
                return { settings, defaults, ...(character ? { character } : {}) };
            },
            mayImport: () => {
                if (!backgroundDirty() && !settingsDirty()) return true;
                transferStatus.textContent = 'Save or undo your unsaved changes before importing.';
                return false;
            },
            stage: ({ values, character, skipped }) => {
                let staged = 0;
                for (const [key, { present, value }] of values) {
                    const row = rowOf(key);
                    if (!row || row.busy) continue;
                    row.mode = present ? 'override' : 'inherit';
                    show(row, present ? asText(value) : inheritedText(row));
                    paint(row);
                    if (!changed(row)) continue;
                    staged += 1;
                    setStatus(row, 'Imported. Save to apply.');
                    if (row.group !== 'main' && moreDetails) moreDetails.open = true;
                }
                if (!character) return staged;
                const card = characterCard();
                if (!card || card.phase !== 'ready') {
                    skipped.push('character (open a save to import it)');
                    return staged;
                }
                const { view } = card;
                if (character.background !== undefined) view.text.value = character.background;
                if (view.style && character.speech_style !== undefined) view.style.value = character.speech_style;
                if (view.appearance && character.appearance !== undefined) view.appearance.value = character.appearance;
                if (view.audience && character.bio_known_by_all !== undefined) view.audience.checked = character.bio_known_by_all;
                view.text.dispatchEvent(new Event('input'));
                if (card.differs()) staged += 1;
                return staged;
            },
        });
    };

    // npcResume reopens an NPC from a record just read, carrying the user's reviewed draft: { item, drafts, notice }.
    const renderForm = async (entity, recordKey = null, npcResume = null) => {
        if (!leaveBackground()) return;
        const token = ++pageToken;
        // The editor stays bound to the host it started in (the page or the NPC dialog), even for late answers.
        const page = activePage();
        const inNpcDialog = page === npcDialogHost;
        page.innerHTML = '<p class="muted">Loading record…</p>';
        const editing = recordKey !== null;
        // No create form, and so no POST, for an entity whose schema does not allow creating.
        if (!editing && !operationAllowed(entity, 'create')) {
            page.innerHTML = `<p class="error" role="alert">${entity.name === 'npc' ? 'Use Create Character in the in-game CHIM menu.' : escapeHtml(entity.label || entity.name)+' records cannot be created here.'}</p>
                <a href="#entity/${encodeURIComponent(entity.name)}">Back to list</a>`;
            return;
        }
        let item = {};
        let catalogTags = npcResume?.catalogTags ?? [];
        let profileSettings = null;
        let connectorSetup = null;
        const isProfileRule = entity.name === 'npc-profile-rule';
        let ruleProfiles = [];
        const isConnector = ['llm-connector', 'tts-connector', 'stt-connector', 'itt-connector'].includes(entity.name);
        if (isConnector) {
            try {
                connectorSetup = await request(`/${entity.name}/${editing ? `${recordKey}/readiness` : '_setup'}`);
            } catch (error) {
                if (token === pageToken) {
                    page.innerHTML = `<a href="#entity/${encodeURIComponent(entity.name)}">Back to list</a>`;
                    notify(error.message);
                }
                return;
            }
            if (token !== pageToken) return;
        }
        if (editing) {
            try {
                const path = `/${encodeURIComponent(entity.name)}/${recordKey}`;
                const [record, settings] = npcResume ? [{ item: npcResume.item }, null] : await Promise.all([
                    request(path), entity.name === 'profile' ? request(`${path}/settings`) : null,
                ]);
                item = record.item;
                catalogTags = record.catalog_tags ?? catalogTags;
                profileSettings = settings;
            } catch (error) {
                if (token !== pageToken) return;
                if (entity.name === 'playthrough' && isPlayerView()) {
                    // The Player page stays, so another saved playthrough can be opened from the same place.
                    page.innerHTML = `${playerHeading()}
                        ${playerScopeBar(null, { message: `This save could not be opened. ${error.message}`, alert: true,
                            link: `<a href="${uiBase}/configuration?tab=player">Active save</a> · ${browsePlaythroughsLink()}` })}
                        ${playerVoiceSection}`;
                    bindPlayerPicker(page);
                    page.querySelector('h1').focus();
                    renderPlayerVoice(page.querySelector('#player-voice'),token);
                    return;
                }
                if (entity.name === 'playthrough') {
                    // Back to list reopens the browser on the page and search this detail was opened from.
                    const back = `#entity/playthrough?${new URLSearchParams({ offset: String(state.offset), q: state.query })}`;
                    page.innerHTML = `<a href="${escapeHtml(back)}">Back to list</a>`;
                    // Opened from the list, the hash already names that page, so following the link reroutes in place.
                    page.querySelector('a').addEventListener('click', (event) => {
                        if (window.location.hash !== back) return;
                        event.preventDefault();
                        route();
                    });
                    notify(error.message);
                    return;
                }
                page.innerHTML = `<a href="#entity/${encodeURIComponent(entity.name)}${entity.name === 'npc' ? `?${escapeHtml(npcListParams())}` : ''}">Back to list</a>`;
                notify(error.message);
                return;
            }
        }
        if (token !== pageToken) return;
        if (isProfileRule) {
            page.innerHTML = '<p class="muted">Loading profile rule…</p>';
            if (!editing) item = { enabled: true, priority: 0 };
            try {
                ruleProfiles = await loadRuleProfiles(token);
            } catch (error) {
                if (token === pageToken) {
                    page.innerHTML = `<p class="error" role="alert">${escapeHtml(error.message)}</p>
                        <a href="#entity/npc-profile-rule">Back to rules</a>`;
                }
                return;
            }
        }
        if (token !== pageToken) return;
        // A new NPC starts with its integer flags off, as the server requires them.
        if (!editing && entity.name === 'npc') item = { npc_favorite: 0, lock_profile: 0, dynamic_profile: null };
        // A record of a read-only entity is only viewed; an existing record shows every field, a new one only what can be given.
        let mode = 'create';
        if (editing) mode = operationAllowed(entity, 'update') ? 'edit' : 'view';
        const writableKey = mode === 'create' ? 'writable_on_create' : 'writable_on_update';
        const isEditable = (field) => mode !== 'view' && Boolean(field[writableKey]);
        // The player background is shown in its own panel, read and saved apart from the record.
        const withBackground = mode === 'view' && Boolean(entity.background);
        const playerView = entity.name === 'playthrough' && isPlayerView();
        // The Player page shows no read-only record; its All playthroughs link takes the record's return button.
        const hideRecord = playerView && mode === 'view';
        page.classList.toggle('player-page',playerView);
        // Edit NPC shows no NPC settings panel; its Info details read their existing GETs directly. Its voice preview is a
        // collapsed row in General (below), not a panel under the record.
        const withSettings = editing && ['profile', 'npc'].includes(entity.name);
        const withSettingsPanel = withSettings && entity.name !== 'npc';
        const npcInfoReads = editing && entity.name === 'npc';
        // The NPC's sentiment seeds are not a form field: npc-editor.js shows them read only on the Sentiments tab.
        const fields = visibleFields(entity).filter((field) => (mode !== 'create' || field.writable_on_create)
            && !(withBackground && entity.background.columns.includes(field.name))
            && !(field.name === 'id' && namedRecordEntities.includes(entity.name) && !isEditable(field))
            && !(entity.name === 'npc' && field.name === 'sentiments'));
        if (entity.name === 'profile') {
            fields.sort((left, right) => Number(Boolean(profileConnectorLabels[right.name]))
                - Number(Boolean(profileConnectorLabels[left.name])));
        }
        const writableFields = fields.filter(isEditable);
        // Show names in the existing form, keeping the profile ID as the submitted value.
        const renderField = (field) => {
            const editable = isEditable(field);
            let label = field.name;
            if (isProfileRule) label = profileRuleLabels[field.name] || label;
            if (entity.name === 'profile') label = profileConnectorLabels[field.name] || label;
            if (field.name === 'api_badge_id' && isConnector) label = 'Shared API key';
            const required = field.required_on_create && mode === 'create';
            if (isProfileRule && field.name === 'profile_id') {
                const selected = item.profile_id;
                const hasTarget = ruleProfiles.some((profile) => profile.id === selected);
                let emptyLabel = ruleProfiles.length ? 'Select a profile' : 'No profiles available';
                if (editing && !hasTarget) emptyLabel = 'Target profile is unavailable';
                const options = ruleProfiles.map((profile) =>
                    `<option value="${profile.id}"${profile.id === selected ? ' selected' : ''}>${escapeHtml(profileTitle(profile))}</option>`
                ).join('');
                return `<label>${label}${required ? ' *' : ''}<select name="profile_id"${required || hasTarget ? ' required' : ''}>
                    <option value="">${emptyLabel}</option>${options}</select></label>`;
            }
            const choices = field.name === 'api_badge_id' && isConnector ? connectorSetup.badges : profileSettings?.choices[field.name];
            return `<label>${escapeHtml(label)}${required ? ' *' : ''}${fieldHint(field, editable, mode)}${fieldInput(field, item[field.name], editable, choices)}</label>`;
        };
        const titles = { create: 'Create', edit: 'Edit', view: 'View' };
        const deletion = deleteWording(entity, item);
        // A playthrough returns to the paged playthrough browser; the generic detail also opens it in Settings > Player.
        const browseLabel = entity.name === 'playthrough' ? 'Saves' : 'Back to list';
        const openPlayer = entity.name === 'playthrough' && !playerView && validPlaythroughId(item.playthrough_id)
            ? `<a class="button secondary" href="${escapeHtml(playerPlaythroughHref(item.playthrough_id, { offset: state.offset, query: state.query }))}">Open In Player</a>` : '';
        const actions = mode === 'view'
            ? `<button type="button" class="secondary" id="cancel-form">${browseLabel}</button>${openPlayer}`
            : `<button type="submit" class="btn-save">Save</button><button type="button" class="secondary" id="cancel-form">Cancel</button>${mode === 'edit' && operationAllowed(entity, 'delete') ? `<button type="button" class="danger" id="delete-record">${deletion.label}</button>` : ''}`;
        // The Player page order: playthrough bar, Character, Active quests, Diary, Books read, Voice, then the read-only record itself.
        const heading = playerView
            ? playerHeading(item.active === false ? '' : shellPlayerName())
            : entity.name === 'npc'
                ? `<div class="page-heading"><div><h1 tabindex="-1">${titles[mode] + ' ' + escapeHtml(entity.label || entity.name)}</h1>${withBackground ? '' : `<p class="muted">${escapeHtml(entity.description || '')}</p>`}</div>${withBackground ? actions : ''}</div>`
                // Other entities use the compact inline head: title, note and, for a background record, its actions.
                : `<div class="page-heading generic-page-head"><h1 tabindex="-1">${titles[mode] + ' ' + escapeHtml(entity.label || entity.name)}</h1>${!withBackground && entity.description ? `<p class="muted generic-page-head-note">${escapeHtml(entity.description)}</p>` : ''}${withBackground ? `<div class="generic-page-head-actions">${actions}</div>` : ''}</div>`;
        page.innerHTML = `
            ${heading}
            ${playerView ? playerScopeBar(item, hideRecord ? { link: '<button type="button" class="player-link-button" id="cancel-form">Saves</button>' } : {}) : ''}
            ${withBackground ? `<div id="background-container"></div>${playerView ? '<div id="player-quests-container"></div><div id="player-diary-container"></div><div id="player-books-container"></div>' + playerVoiceSection + playerGameSection : '<details><summary>Save details (read-only)</summary>'}` : ''}
            ${withSettingsPanel ? '<section class="panel" id="settings-container"></section>' : ''}
            ${isConnector ? `<section class="panel"><h2>Shared API key and readiness</h2><p>Select an existing key record below. Keys are stored once in <a href="#entity/api-badge">API badges</a> and reused by connectors. No key is copied or selected automatically.</p>${connectorSetup.connector ? `<ul>${connectorSummaryHtml({ 'Saved connector': connectorSetup.connector })}</ul>` : ''}<p class="muted">Status applies to saved values. Save and reopen to check changes. This check makes no provider calls.</p></section>` : ''}
            ${hideRecord ? '<form id="record-form" hidden></form>' : `<form id="record-form" class="panel">
                ${fields.map(renderField).join('')}
                ${withBackground ? '' : `<div class="form-actions">${actions}</div>`}
            </form>`}
            ${withBackground && !playerView ? '</details>' : ''}
            ${playerView && !withBackground ? '<div id="player-quests-container"></div><div id="player-books-container"></div>' + playerVoiceSection + playerGameSection : ''}
            ${editing && entity.name === 'npc' ? '<div id="npc-sentiments-container"></div>' : ''}`;
        // The NPC's saved summary reads its provenance from the existing settings and voice preview GETs.
        let npcSummary = null;
        if (withSettingsPanel) renderSettings(`/${entity.name}/${recordKey}/settings`, page.querySelector('#settings-container'), token, null, profileSettings, {});
        // Info details: Global settings and voice connector (voice preview GET), with no panels.
        // Each answers true when its read succeeded; a failed voice read shows the connector as unavailable.
        // Reads may overlap (the opening read and one after a save): each shows Loading, and only the latest answer applies.
        let npcSettingsRead = 0;
        const readNpcSettingsInfo = () => {
            const mine = ++npcSettingsRead;
            npcSummary?.setSettingsLoading?.();
            const latest = () => token === pageToken && mine === npcSettingsRead;
            return request(`/${entity.name}/${recordKey}/settings`, { cache: 'no-store' })
                .then((response) => { if (latest()) npcSummary?.setSettings(response); return true; },
                    () => { if (latest()) npcSummary?.setSettings(null); return false; });
        };
        const readNpcVoiceInfo = () => fetch(`${apiRoot}/tts/voice-preview?character_id=${encodeURIComponent(item.character_id)}`,
            { headers: { Accept: 'application/json' }, cache: 'no-store' })
            .then(async (response) => {
                const info = await response.json().catch(() => ({}));
                if (!response.ok || info.type !== 'tts.voice_preview.info' || info.connector === null || typeof info.connector !== 'object') throw new Error('invalid');
                return info;
            })
            .then((info) => { if (token === pageToken) npcSummary?.setVoiceInfo(info); return true; },
                () => { if (token === pageToken) npcSummary?.setVoiceInfo(null); return false; });
        if (withBackground) renderBackgroundPanel(entity, item, page.querySelector('#background-container'), 'Player background', playerView);
        if (playerView && withBackground) mountPlayerPortrait(item);
        if (playerView) bindPlayerPicker(page);
        if (playerView) renderPlayerVoice(page.querySelector('#player-voice'),token);
        const embeddedPlayer = playerView && new URLSearchParams(location.search).has('ingame');
        if (playerView && !embeddedPlayer) renderPlayerGame(page, item, token);
        // active-quests.js reads the loaded save's journal; another playthrough gets a note instead (the old Active Quests page).
        if (playerView && !embeddedPlayer) window.ChimActiveQuests?.mount(page.querySelector('#player-quests-container'), { apiRoot, uiBase, historical: item.active === false });
        // player-books.js lists this playthrough's book reads (the old Roleplay > Books tab).
        if (playerView && !embeddedPlayer) window.ChimPlayerBooks?.mount(page.querySelector('#player-books-container'), { playthroughId: String(item.playthrough_id), apiBase });
        // player-diary.js shows the full panel only for the active playthrough's current load.
        if (playerView && withBackground) window.ChimPlayerDiary?.mount(page.querySelector('#player-diary-container'), { playthroughId: String(item.playthrough_id), apiRoot, uiBase });
        // In the dialog, a successful Generate biography or profile restore reads this NPC again in place instead of reloading the page.
        // The schema's voice filter catalogue gives Voice Filter the donor's preset select.
        const npcEditor = entity.name === 'npc' ? window.ChimNpcEditor?.mount(page, { item, mode, catalogTags, reload: inNpcDialog ? (notice) => reloadNpc(notice) : null, voiceFilters: entity.voice_filter?.options ?? null,
            // Read and moved only after this render finished (from a click), so the declarations below exist by then.
            metadataHost: { base: () => npcMetadataBase(), rebase: (next) => npcMetadataRebase(next) } }) : null;
        // The dialog is named by this editor's heading, also when the editor redraws itself (resumeNpc, reloadNpc).
        const dialogHeading = inNpcDialog && npcDialog.open && page.querySelector('h1');
        if (dialogHeading) {
            dialogHeading.id = 'npc-dialog-title';
            npcDialog.setAttribute('aria-labelledby', dialogHeading.id);
        }
        npcSummary = npcEditor;
        // The memory editor's own predicates join the central leave guard; its held save also holds Save below.
        if (npcEditor?.memoryDirty) { npcMemoryDirty = npcEditor.memoryDirty; npcMemoryHeld = npcEditor.memoryHeld; }
        if (npcInfoReads && npcEditor) { readNpcSettingsInfo(); readNpcVoiceInfo(); }
        else npcSummary?.setVoiceInfo(null);
        // Preview voice: a collapsed row under Voice ID and Voice Filter in General. The voice preview panel
        // (voice-preview.js) mounts on first open, so nothing is read or sent to the TTS provider until it is used.
        // Its Apply writes an auditioned filter into the form's voicefilter field; only Save stores it.
        let npcVoicePreviewMounted = false;
        const npcVoiceCell = npcInfoReads && npcEditor && window.ChimVoicePreview
            ? page.querySelector('[data-npc-field="voicefilter"]') || page.querySelector('[data-npc-field="voiceid"]') : null;
        if (npcVoiceCell) {
            const details = document.createElement('details');
            details.className = 'npc-field-cell npc-field-wide npc-voice-preview';
            details.dataset.npcVoicePreview = '';
            details.innerHTML = '<summary>Preview voice</summary><div data-npc-voice-preview-host></div>';
            npcVoiceCell.after(details);
            details.addEventListener('toggle', () => {
                if (!details.open || npcVoicePreviewMounted || token !== pageToken) return;
                npcVoicePreviewMounted = true;
                const voiceFilterControl = writableFields.some((field) => field.name === 'voicefilter')
                    ? page.querySelector('#record-form')?.elements.namedItem('voicefilter') ?? null : null;
                window.ChimVoicePreview.mount(details.querySelector('[data-npc-voice-preview-host]'), {
                    apiRoot, characterId: item.character_id, voiceFilterControl,
                    onInfo: (info) => { if (token === pageToken) npcSummary?.setVoiceInfo(info); },
                });
            });
        }
        if (editing && entity.name === 'npc' && npcEditor) renderNpcSentiments(item,page.querySelector('#npc-sentiments-container'),token);
        let npcProfilePicker = null;
        const assignedProfile = mode !== 'view' && entity.name === 'npc' && writableFields.some(field => field.name === 'profile_id')
            ? page.querySelector('#record-form [name="profile_id"]') : null;
        if (assignedProfile) {
            const details = document.createElement('details'); details.setAttribute('data-npc-assigned-profiles','');
            details.innerHTML = '<summary>Assigned profile</summary><label>Choose by name<select><option value="">Global</option></select></label><div class="pagination" aria-label="Assigned profile choice pages"><button type="button" data-prev disabled>Previous Profiles</button><button type="button" data-next disabled>Next Profiles</button><button type="button" data-refresh>Refresh Profiles</button></div><p class="muted">Choosing a name changes only this draft. Saved settings and connectors update after Save. No profile clears the assignment.</p><p role="status">Loading 50 profiles by ID…</p>';
            assignedProfile.closest('label').before(details);
            npcProfilePicker = bindNpcProfileChoices(token,details,assignedProfile);
            // Open by default so names load once; an ID outside the loaded pages stays selected as unresolved.
            details.open = true;
        }
        const goalsField = entity.name === 'npc' ? writableFields.find(field => field.name === 'goals') || fields.find(field => field.name === 'goals') : null;
        const npcGoals = goalsField ? window.ChimNpcGoals?.mount(page.querySelector('#record-form [name="goals"]'),{
            value:item.goals ?? null,schema:entity.json_schema?.properties?.goals,editable:isEditable(goalsField),reveal:() => npcEditor?.reveal('goals'),
        }) : null;
        page.querySelector('h1').focus();
        // A #active-quests or #player-books link (Home, the retired Roleplay > Active Quests and Books tabs) scrolls to
        // that panel once per page load, after the heading took focus.
        if (playerView && !playerPanelScrolled && ['#active-quests', '#player-books'].includes(window.location.hash)) {
            playerPanelScrolled = true;
            page.querySelector(window.location.hash)?.scrollIntoView({ block: 'start' });
        }
        // An NPC's Custom text is kept apart from the record, so a change sends it only when the user changed it:
        // a form opened earlier would otherwise put back the text it showed. Empty clears it (null).
        const customControl = mode === 'edit' && entity.name === 'npc' && writableFields.some((field) => field.name === 'custom')
            ? page.querySelector('#record-form').elements.namedItem('custom') : null;
        let initialCustom = customControl ? customControl.value : null;
        const recordForm = page.querySelector('#record-form');
        let originalControls = new FormData(recordForm);
        let recordSaving = false;
        const isNpc = entity.name === 'npc';
        // NPC write outcome. ready; unknown: a sent write may or may not be stored; reviewed: the saved record or
        // same-name candidates were read. Save stays held in unknown and reviewed until the user chooses what follows.
        let npcPhase = 'ready';
        let npcSent = null;
        let npcRead = 0;
        const npcHeld = () => isNpc && (npcPhase === 'unknown' || npcPhase === 'reviewed');
        // Background Life On/Off writes one settings key at once (PATCH .../settings/bgl.enabled), outside Save. The NPC
        // editor reads the base Save would send expected_metadata from, and may move that base to a newer record read only
        // when it differs from it in that one key. Nothing else here changes: the draft text is the editor's own rebase of
        // the exact text it read (draftFrom), and the loaded text becomes the read's metadata, so a separate Metadata draft
        // (Middle Term Memory, Dynamic Profile fields, typed JSON) still saves its own change on top of the stored value.
        // Refused (false) while a Save is out or held, after a redraw, or when the base or the draft moved meanwhile.
        const npcMetadataControl = () => {
            const control = isNpc && editing && mode === 'edit' && writableFields.some((field) => field.name === 'metadata')
                ? recordForm?.elements.namedItem('metadata') : null;
            return control?.tagName === 'TEXTAREA' ? control : null;
        };
        const npcMetadataBase = () => {
            if (token !== pageToken || !recordForm?.isConnected) return null;
            const control = npcMetadataControl();
            if (!control) return { editable: false };
            return { editable: true, busy: recordSaving || npcHeld(), metadata: item.metadata ?? null, revision: item.metadata_revision,
                loaded: originalControls.get('metadata') ?? '', draft: control.value };
        };
        const npcMetadataRebase = ({ from, metadata, revision, draftFrom, draft } = {}) => {
            const control = npcMetadataControl();
            if (token !== pageToken || !recordForm?.isConnected || !control || control.disabled || recordSaving || npcHeld()) return false;
            if (typeof from !== 'string' || from === '' || item.metadata_revision !== from || typeof revision !== 'string' || revision === '') return false;
            if (metadata === null || typeof metadata !== 'object' || Array.isArray(metadata)) return false;
            const loaded = originalControls.get('metadata') ?? '', text = JSON.stringify(metadata, null, 2);
            if (control.value !== draftFrom) return false;
            const drafted = control.value !== loaded;
            if (drafted && typeof draft !== 'string') return false;
            item.metadata = metadata;
            item.metadata_revision = revision;
            control.defaultValue = text;
            control.value = drafted ? draft : text;
            originalControls.set('metadata', text);
            control.dispatchEvent(new Event('input', { bubbles: true }));
            return true;
        };
        if (mode !== 'view' && (withSettings || entity.name === 'npc')) {
            const recordDirty = () => {
                if (!recordForm.isConnected) return false;
                if (recordSaving || npcHeld()) return true;
                const current = new FormData(recordForm);
                return writableFields.some((field) => originalControls.get(field.name) !== current.get(field.name));
            };
            if (entity.name === 'npc') npcRecordDirty = recordDirty;
            else profileRecordDirty = recordDirty;
        }
        // The same holds for an NPC's voicefilter: unchanged, it is not sent, so a filter saved meanwhile elsewhere
        // (or a stored value that is not a catalogue ID) is kept. A changed one, or one set by the panel's Apply, is sent;
        // empty clears it (null).
        const voiceFilterControl = mode === 'edit' && entity.name === 'npc' && writableFields.some((field) => field.name === 'voicefilter')
            ? page.querySelector('#record-form').elements.namedItem('voicefilter') : null;
        let initialVoiceFilter = voiceFilterControl ? voiceFilterControl.value : null;
        // The NPC editor moves Save/Cancel into its heading; they stay owned by the record form.
        const npcSubmit = page.querySelector('.npc-editor-actions button[type="submit"]') || recordForm.querySelector('.form-actions button[type="submit"]');
        const npcChanged = () => {
            if (!isNpc || mode === 'view' || !recordForm.isConnected) return [];
            // Controls are disabled while a write is pending and FormData skips them, so the sent fields are what is pending.
            if (recordSaving && npcSent) return Object.keys(npcSent).filter((name) => !name.startsWith('expected_'));
            const current = new FormData(recordForm);
            return writableFields.filter((field) => originalControls.get(field.name) !== current.get(field.name)
                || (field.name === 'voicefilter' && voiceFilterControl?.dataset.voiceFilterApplied === 'true')).map((field) => field.name);
        };
        const syncNpc = () => {
            if (!isNpc || token !== pageToken || !recordForm.isConnected) return;
            // A profile restore that is pending, of unknown outcome or not yet reloaded also holds Save, as does a
            // middle-term memory save that is out or of unknown outcome.
            if (npcSubmit && !recordSaving) npcSubmit.disabled = npcHeld() || Boolean(npcEditor?.restoreHeld?.()) || Boolean(npcEditor?.memoryHeld?.()) || Boolean(npcEditor?.settingHeld?.());
            npcSummary?.refresh(npcChanged(), recordSaving ? 'saving' : npcPhase);
        };
        // A reply or a read is this NPC's stored record only with its key, a string name and each field that was sent:
        // the contract returns the record as stored, and the form sends no write-only field. Matching values prove nothing more.
        const npcRecordValid = (record, sent) => Boolean(record) && typeof record === 'object' && !Array.isArray(record)
            && Number.isSafeInteger(record.character_id) && record.character_id > 0
            && (!editing || String(record.character_id) === decodeURIComponent(recordKey))
            && typeof record.canonical_name === 'string'
            && Object.keys(sent || {}).every((name) => name.startsWith('expected_') || Object.hasOwn(record, name));
        if (isNpc && mode !== 'view') {
            recordForm.addEventListener('input', syncNpc);
            recordForm.addEventListener('change', syncNpc);
        }
        // Outcome panels sit with the saved summary, outside the form, so form saves never disable them.
        const npcOutcome = () => {
            if (npcSummary?.outcome) return npcSummary.outcome;
            let slot = page.querySelector('[data-npc-outcome-fallback]');
            if (!slot) { slot = document.createElement('div'); slot.setAttribute('data-npc-outcome-fallback', ''); recordForm.before(slot); }
            return slot;
        };
        // Stored values compared as typed: null, '', false and 0 stay distinct; object key order is ignored.
        const stable = (value) => JSON.stringify(value, (key, entry) => (entry && typeof entry === 'object' && !Array.isArray(entry)
            ? Object.fromEntries(Object.keys(entry).sort().map((name) => [name, entry[name]])) : entry));
        const sameStored = (name, stored, sent) => stable(stored) === stable(name === 'voicefilter' && sent === null ? 'none' : sent);
        const storedLiteral = (value) => {
            if (value === undefined) return 'Not returned';
            if (value === null) return 'Unset';
            if (value === '') return 'Blank';
            return typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value);
        };
        const npcFieldLabel = (name) => page.querySelector(`#record-form [name="${CSS.escape(name)}"]`)?.closest('label')?.firstChild?.textContent?.replace('*', '').trim() || name;
        // Reopens this NPC from the record just read. Only the NPC draft guard is lifted; other drafts still ask first.
        const resumeNpc = (fresh, drafts, notice) => {
            const keep = npcRecordDirty;
            npcRecordDirty = () => false;
            renderForm(entity, recordKey, { item: fresh, drafts, notice, catalogTags });
            if (token === pageToken) npcRecordDirty = keep;
        };
        // Reads this NPC again into the same host; only offered while nothing is unsaved. A closed or replaced editor ignores it.
        // notice is the caller's success message. Answers true only when a new editor was drawn.
        const reloadNpc = async (notice = 'Biography written. The NPC was read again.') => {
            if (token !== pageToken || !recordForm.isConnected || (inNpcDialog && !npcDialog.open)) return false;
            const keep = npcRecordDirty;
            npcRecordDirty = () => false;
            const reading = renderForm(entity, recordKey), expected = pageToken;
            // Another unsaved draft kept this editor: nothing was redrawn.
            if (expected === token) { npcRecordDirty = keep; return false; }
            await reading;
            if (expected !== pageToken || !page.querySelector('#record-form')) return false;
            notify(notice, 'success');
            return true;
        };
        const showNpcEditUnknown = (reason) => {
            const slot = npcOutcome();
            slot.innerHTML = `<section class="npc-outcome" aria-labelledby="npc-outcome-title">
                <h3 id="npc-outcome-title" tabindex="-1">Save outcome unknown</h3>
                <p>No valid reply came back (<span data-reason></span>). The change may or may not be stored, and may still arrive. Your draft is kept. Save is held until you check the saved record.</p>
                <div class="form-actions"><button type="button" data-npc-check>Check saved record</button></div>
                <p role="status" data-npc-check-status></p><div data-npc-check-result></div></section>`;
            slot.querySelector('[data-reason]').textContent = reason;
            const button = slot.querySelector('[data-npc-check]'), status = slot.querySelector('[data-npc-check-status]'), result = slot.querySelector('[data-npc-check-result]');
            button.addEventListener('click', async () => {
                if (token !== pageToken || button.disabled || !npcHeld()) return;
                const read = ++npcRead;
                button.disabled = true;
                status.textContent = 'Reading the saved record…';
                try {
                    const fresh = (await request(`/${encodeURIComponent(entity.name)}/${recordKey}`, { cache: 'no-store' })).item;
                    if (token !== pageToken || read !== npcRead || !recordForm.isConnected) return;
                    if (!npcRecordValid(fresh, npcSent)) throw new Error('the server returned a different or incomplete record');
                    npcPhase = 'reviewed';
                    const names = Object.keys(npcSent).filter((name) => !name.startsWith('expected_'));
                    const rows = names.map((name) => {
                        const now = fresh[name], sent = npcSent[name];
                        // Compares values only; it cannot tell which request wrote them.
                        const same = sameStored(name, now, sent), opened = sameStored(name, now, item[name]);
                        const observation = same ? 'Same as you sent' : opened ? 'Does not match; same as when you opened it' : 'Does not match; changed since you opened it';
                        return { name, now, sent, same, changed: !same && !opened, observation };
                    });
                    const matched = rows.every((row) => row.same);
                    const other = rows.some((row) => row.changed);
                    // The lock flag can change without being sent (automatic lock), so it is shown apart and never matched.
                    const lockNote = !Object.hasOwn(npcSent, 'lock_profile') && Object.hasOwn(fresh, 'lock_profile')
                        ? `<p data-npc-lock-observed>${escapeHtml(npcFieldLabel('lock_profile'))} reads ${escapeHtml(storedLiteral(fresh.lock_profile))} now${({ 1: ' (locked)', 0: ' (unlocked)' })[Number(fresh.lock_profile)] ?? ''}. Not sent, so not compared; this read cannot tell what set it.</p>` : '';
                    status.textContent = '';
                    result.innerHTML = `<h4 tabindex="-1">Saved record, read just now</h4>
                        <div class="npc-outcome-table"><table><thead><tr><th scope="col">Field</th><th scope="col">You sent</th><th scope="col">Saved now</th><th scope="col">Observation</th></tr></thead><tbody>${rows.map((row) => `<tr><th scope="row" data-label="Field">${escapeHtml(npcFieldLabel(row.name))}</th><td data-label="You sent"><pre tabindex="0">${escapeHtml(storedLiteral(row.sent))}</pre></td><td data-label="Saved now"><pre tabindex="0">${escapeHtml(storedLiteral(row.now))}</pre></td><td data-label="Observation">${escapeHtml(row.observation)}</td></tr>`).join('')}</tbody></table></div>
                        <p>${matched ? 'Every sent field reads the same as you sent. That does not show whether this save stored them.' : 'Some sent fields do not match what you sent. The save may not have been stored, or may still arrive.'}${other ? ' Continuing keeps your draft for fields that changed since you opened them; a later Save would replace those values.' : ''}</p>${lockNote}
                        <div class="form-actions"><button type="button" data-npc-continue>Continue editing from saved record</button><button type="button" class="secondary" data-npc-discard>Discard draft and load saved record</button></div>
                        <p class="muted">Continue keeps your draft on top of the record read just now. Save then sends only what still differs, as a new request.</p>`;
                    syncNpc();
                    result.querySelector('h4').focus();
                    result.querySelector('[data-npc-continue]').addEventListener('click', () => {
                        if (token !== pageToken || npcPhase !== 'reviewed') return;
                        const current = new FormData(recordForm), drafts = new Map();
                        for (const field of writableFields) {
                            const applied = field.name === 'voicefilter' && voiceFilterControl?.dataset.voiceFilterApplied === 'true';
                            if (applied || originalControls.get(field.name) !== current.get(field.name)) drafts.set(field.name, { value: current.get(field.name), applied });
                        }
                        // A metadata draft is rebased onto the revision read just now, so that revision must be present.
                        const metadataDraft = withSettings && drafts.has('metadata');
                        if (metadataDraft && (typeof fresh.metadata_revision !== 'string' || fresh.metadata_revision === '')) {
                            status.textContent = 'The saved record read just now has no metadata revision, so your metadata draft cannot be carried onto it. Your draft is kept. Check again.';
                            return;
                        }
                        const metadataChanged = metadataDraft && fresh.metadata_revision !== item.metadata_revision;
                        const warnings = [];
                        if (other) warnings.push('Some fields you changed have also changed since you opened this NPC.');
                        if (metadataChanged) warnings.push('Saved metadata has changed since you opened this NPC, by this save or another edit. Your metadata draft would be carried onto the metadata read just now.');
                        if (warnings.length && !window.confirm(`${warnings.join(' ')} Keep your draft for them? A later Save would replace the values read just now.`)) return;
                        resumeNpc(fresh, drafts, 'continue');
                    });
                    result.querySelector('[data-npc-discard]').addEventListener('click', () => {
                        if (token !== pageToken || npcPhase !== 'reviewed') return;
                        if (!window.confirm('Discard your draft and load the saved record? The earlier save may still arrive.')) return;
                        resumeNpc(fresh, new Map(), 'discard');
                    });
                } catch (error) {
                    if (token !== pageToken || read !== npcRead || !recordForm.isConnected) return;
                    status.textContent = error.status === 404
                        ? 'This NPC no longer exists. Your draft is kept so you can copy it.'
                        : `The saved record could not be read (${error.message}). Your draft is kept. Check again.`;
                } finally {
                    if (token === pageToken && read === npcRead) button.disabled = false;
                }
            });
            slot.querySelector('h3').focus();
        };
        const showNpcCreateUnknown = (reason) => {
            const name = typeof npcSent?.canonical_name === 'string' ? npcSent.canonical_name : '';
            const slot = npcOutcome();
            slot.innerHTML = `<section class="npc-outcome" aria-labelledby="npc-outcome-title">
                <h3 id="npc-outcome-title" tabindex="-1">Create outcome unknown</h3>
                <p>No valid reply came back (<span data-reason></span>). The NPC may or may not have been created, and may still be. Your draft is kept. Create is held: another request could add a duplicate.</p>
                <div class="form-actions"><button type="button" data-npc-candidates></button><button type="button" class="secondary" data-npc-leave>Discard draft</button></div>
                <p role="status" data-npc-check-status></p><div data-npc-check-result></div></section>`;
            slot.querySelector('[data-reason]').textContent = reason;
            const button = slot.querySelector('[data-npc-candidates]'), status = slot.querySelector('[data-npc-check-status]'), result = slot.querySelector('[data-npc-check-result]');
            button.textContent = `Check NPCs named “${name}”`;
            slot.querySelector('[data-npc-leave]').addEventListener('click', () => returnToList());
            button.addEventListener('click', async () => {
                if (token !== pageToken || button.disabled || !npcHeld()) return;
                const read = ++npcRead;
                button.disabled = true;
                status.textContent = 'Searching saved NPCs…';
                try {
                    const found = await request(`/npc?${new URLSearchParams({ limit: '50', offset: '0', q: name })}`, { cache: 'no-store' });
                    if (token !== pageToken || read !== npcRead || !recordForm.isConnected) return;
                    if (!Array.isArray(found.items) || !Number.isSafeInteger(found.total) || found.total < 0
                        || found.items.some((candidate) => !candidate || !Number.isSafeInteger(candidate.character_id) || typeof candidate.canonical_name !== 'string')) {
                        throw new Error('The server returned an invalid NPC list.');
                    }
                    npcPhase = 'reviewed';
                    const exact = found.items.filter((candidate) => candidate.canonical_name === name).sort((left, right) => left.character_id - right.character_id);
                    const truncated = found.total > found.items.length;
                    status.textContent = '';
                    result.innerHTML = `<h4 tabindex="-1">Saved NPCs with this exact name${truncated ? ' in the checked results' : ''}, read just now</h4>
                        ${exact.length ? `<ul>${exact.map((candidate) => `<li><a href="${uiBase}/configuration?tab=npc#entity/npc/${candidate.character_id}" target="_blank" rel="noopener">${escapeHtml(candidate.canonical_name)} (#${candidate.character_id})</a></li>`).join('')}</ul>
                            <p>Any of these could be from this attempt or from another create. This check cannot tell which. Open one in a new tab to compare it with your draft.</p>`
                            : `<p>${truncated ? `None of the ${found.items.length} checked results has this exact name. The other ${found.total - found.items.length} were not checked.` : 'No saved NPC has this exact name.'} That does not show the create failed; it may still complete.</p>`}
                        ${truncated ? `<p class="muted">Only the first ${found.items.length} of ${found.total} search results were checked.</p>` : ''}
                        <div class="form-actions"><button type="button" class="danger" data-npc-attempt>Create as a new attempt</button></div>`;
                    syncNpc();
                    result.querySelector('h4').focus();
                    result.querySelector('[data-npc-attempt]').addEventListener('click', () => {
                        if (token !== pageToken || npcPhase !== 'reviewed' || recordSaving) return;
                        const warning = exact.length ? `${exact.length} saved NPC${exact.length === 1 ? '' : 's'} named “${name}” already exist. ` : '';
                        if (!window.confirm(`${warning}Send a new create request with your current draft? It may add a duplicate NPC.`)) return;
                        npcPhase = 'ready';
                        npcSent = null;
                        slot.replaceChildren();
                        syncNpc();
                        recordForm.requestSubmit();
                    });
                } catch (error) {
                    if (token !== pageToken || read !== npcRead || !recordForm.isConnected) return;
                    status.textContent = `Saved NPCs could not be searched (${error.message}). Your draft is kept. Check again.`;
                } finally {
                    if (token === pageToken && read === npcRead) button.disabled = false;
                }
            });
            slot.querySelector('h3').focus();
        };
        // A reviewed draft carried over from the previous form is put back on top of the record just read.
        if (isNpc && npcResume) {
            for (const [name, draft] of npcResume.drafts) {
                const control = recordForm.elements.namedItem(name);
                if (!control || control.disabled) continue;
                if (control.type === 'checkbox') control.checked = draft.value === 'on';
                else control.value = draft.value ?? '';
                control.dispatchEvent(new Event('input', { bubbles: true }));
                if (draft.applied) control.dataset.voiceFilterApplied = 'true';
            }
            const left = npcChanged().length;
            notify(npcResume.notice === 'discard' ? 'Draft discarded. The form shows the saved record.'
                : (left ? `Continuing from the saved record. ${left} ${left === 1 ? 'field still differs' : 'fields still differ'}.` : 'Your draft matches the saved record. Nothing is left to save.'), 'success');
        }
        syncNpc();
        // A memory save that starts or settles changes whether Save is held.
        if (isNpc) recordForm.addEventListener('chim-npc-memory-change', syncNpc);
        // So does a Background Life On/Off write (its own settings PATCH) that starts or settles.
        if (isNpc) recordForm.addEventListener('chim-npc-setting-change', syncNpc);
        // Back in the list, keyboard focus returns to the record's View/Edit button, or else to the heading.
        // Answers false when another unsaved draft kept this editor open.
        const returnToList = async (notice = '') => {
            if (!leaveBackground()) return false;
            // The browser reopens on the page and search it was left from, with this playthrough's View button focused.
            if (playerView) { window.location.assign(playthroughBrowserHref(playerBrowse(), String(item.playthrough_id))); return true; }
            if (inNpcDialog) {
                if (token === pageToken && npcDialog.open && !npcDialogLeaving) leaveNpcDialog(typeof notice === 'string' ? notice : '');
                return true;
            }
            if (window.location.hash.split('/').length > 2) {
                shownHash = entity.name === 'npc' ? `#entity/npc?${npcListParams()}`
                    : genericBrowsable(entity) ? genericListHash(entity) : `#entity/${encodeURIComponent(entity.name)}`;
                window.history.replaceState(null, '', shownHash);
            } else {
                // A form opened from the server URL /entity/{entity}/new returns to that entity's list URL,
                // so reloading shows the list rather than a new blank form. The hash, if any, is kept.
                const [returnPath] = window.location.hash.replace(/^#/, '').split('?');
                const [hashRoot, hashEntity] = returnPath.split('/').filter(Boolean);
                const directNew = window.location.pathname.slice(uiBase.length).match(/^\/entity\/([^/]+)\/new$/);
                if (directNew && window.location.pathname.startsWith(uiBase) && !(hashRoot === 'entity' && hashEntity)) {
                    window.history.replaceState(null, '', `${uiBase}/entity/${directNew[1]}${window.location.search}${window.location.hash}`);
                }
            }
            await renderList();
            const opener = entity.name === 'npc'
                ? [...page.querySelectorAll('.npc-card')].find((card) => card.dataset.characterId === String(item.character_id))
                : [...page.querySelectorAll('.edit-record')].find((button) => JSON.parse(button.dataset.key) === recordKey);
            (opener || page.querySelector('h1'))?.focus();
            return true;
        };
        // After an acknowledged NPC save that another draft kept open, the saved summary, effective settings, connectors
        // and voice are read again by their existing GETs. Drafts, item and every revision guard stay as they are.
        const refreshNpcSaved = async (sent) => {
            const read = ++npcRead;
            npcSummary?.setSaved(item, npcInfoReads);
            npcSummary?.setSavedNote('Reading the saved record, settings and connectors again…');
            const [fresh, settingsRead] = await Promise.all([
                request(`/${encodeURIComponent(entity.name)}/${recordKey}`, { cache: 'no-store' }).then((answer) => answer.item, (error) => error),
                npcInfoReads ? Promise.all([readNpcSettingsInfo(), readNpcVoiceInfo()]).then((reads) => reads.every(Boolean)) : true,
            ]);
            if (token !== pageToken || read !== npcRead || !recordForm.isConnected) return;
            const problems = [];
            if (fresh instanceof Error || !npcRecordValid(fresh, sent)) {
                problems.push(`The saved record could not be read again (${fresh instanceof Error ? fresh.message : 'the server returned a different or incomplete record'}); the summary shows the save reply.`);
            } else npcSummary?.setSaved(fresh);
            if (!settingsRead) problems.push('Effective settings and connectors could not be read again; they may show values from before this save.');
            // An open voice preview reads the saved voice again; one still generating a line is left to finish.
            if (npcVoicePreviewMounted && window.ChimVoicePreview.reload?.() !== true) {
                problems.push('Voice preview details were not read again while a line was being generated; reopen the editor to refresh them.');
            }
            npcSummary?.setSavedNote(problems.join(' '));
        };
        page.querySelector('#cancel-form').addEventListener('click', () => returnToList());
        page.querySelector('#record-form').addEventListener('submit', async (event) => {
            event.preventDefault();
            // One write at a time; an NPC write of unknown outcome is never sent again from this form by Save.
            if (mode === 'view' || recordSaving || npcHeld() || npcEditor?.restoreHeld?.() || npcEditor?.memoryHeld?.() || npcEditor?.settingHeld?.()) return;
            const controls = Array.from(recordForm.elements).filter((control) => !control.disabled);
            try {
                npcGoals?.validate();
                const values = {};
                const data = new FormData(event.currentTarget);
                writableFields.forEach((field) => {
                    if (customControl && field.name === 'custom' && customControl.value === initialCustom) return;
                    if (voiceFilterControl && field.name === 'voicefilter' && voiceFilterControl.value === initialVoiceFilter
                        && voiceFilterControl.dataset.voiceFilterApplied !== 'true') return;
                    if (withSettings && data.get(field.name) === originalControls.get(field.name)
                        && !(field.name === 'voicefilter' && voiceFilterControl?.dataset.voiceFilterApplied === 'true')) return;
                    if (isProfileRule && editing && data.get(field.name) === originalControls.get(field.name)) return;
                    if (entity.name === 'npc' && field.name === 'profile_id' && !validNpcProfileFilter(data.get(field.name) || '')) {
                        npcEditor?.reveal(field.name);
                        throw new Error('Choose a canonical positive profile ID or clear the assignment to use no profile.');
                    }
                    // A blank number that cannot be null is never sent as "": a new record leaves an optional one out,
                    // so the server keeps its default; a saved value is not cleared, so the field must be filled in.
                    if (['integer', 'number', 'decimal'].includes(field.type) && !field.nullable && (data.get(field.name) ?? '') === '') {
                        if (!editing && !field.required_on_create) return;
                        npcEditor?.reveal(field.name);
                        throw new Error(`${field.name} cannot be empty. Enter a number${editing ? ', or reload to keep the saved value' : ''}.`);
                    }
                    try { values[field.name] = parseFieldValue(field, data); }
                    catch (error) { npcEditor?.reveal(field.name); throw error; }
                });
                if (withSettings && Object.hasOwn(values, 'metadata')) values.expected_metadata = item.metadata_revision;
                if (editing && entity.name === 'profile') {
                    // The backup connector as loaded, null included; the server refuses a change sent without it.
                    if (Object.hasOwn(values, 'llm_fallback_id')) values.expected_llm_fallback_id = item.llm_fallback_id ?? null;
                }
                const path = editing ? `/${encodeURIComponent(entity.name)}/${recordKey}` : `/${encodeURIComponent(entity.name)}`;
                const sending = !withSettings || Object.keys(values).length > 0;
                if (sending) {
                    const profileSaveWitness = isNpc && editing ? npcEditor?.profileSaveWitness?.() : null;
                    if (profileSaveWitness) values.expected_profile_hash = profileSaveWitness;
                    if (withSettings || isProfileRule || entity.name === 'npc') {
                        recordSaving = true;
                        controls.forEach((control) => { control.disabled = true; });
                    }
                    if (isNpc) {
                        // A read started before this write is no longer current.
                        npcRead += 1;
                        npcSent = values;
                        npcOutcome().replaceChildren();
                        syncNpc();
                    }
                    // Only this existing-NPC Save is marked; the server decides whether it may lock the profile.
                    const manualNpcSave = isNpc && editing ? { headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': 'npc-manual-save' } } : {};
                    const saved = await request(path, { method: editing ? 'PATCH' : 'POST', body: JSON.stringify(values), ...manualNpcSave });
                    if (token !== pageToken) return;
                    // A success must be this NPC's (or, for a create, a new NPC's) full stored record; anything else is of unknown outcome.
                    if (isNpc && !npcRecordValid(saved?.item, values)) {
                        throw Object.assign(new Error('the reply was not a complete saved NPC record'), { malformed: true });
                    }
                    if (profileSaveWitness) {
                        if (typeof saved.profile_hash !== 'string' || !/^[0-9a-f]{64}$/.test(saved.profile_hash)) {
                            throw Object.assign(new Error('the reply did not verify the saved profile'), { malformed: true });
                        }
                        npcEditor?.setProfileSaveWitness?.(saved.profile_hash);
                    }
                    item = saved.item;
                }
                controls.forEach((control) => { control.disabled = false; });
                recordSaving = false;
                const sent = npcSent;
                npcSent = null;
                // An unsent lock flag can still come back changed (automatic lock); show it as saved, other drafts untouched.
                const lockControl = isNpc && editing && sending && !Object.hasOwn(values, 'lock_profile') && Object.hasOwn(item, 'lock_profile')
                    ? recordForm.elements.namedItem('lock_profile') : null;
                if (lockControl?.type === 'checkbox') lockControl.checked = Boolean(Number(item.lock_profile));
                else if (lockControl) lockControl.value = String(item.lock_profile ?? '');
                originalControls = new FormData(recordForm);
                // The form now holds the saved text, so a later change is judged against it.
                if (customControl) initialCustom = customControl.value;
                if (voiceFilterControl) { initialVoiceFilter = voiceFilterControl.value; delete voiceFilterControl.dataset.voiceFilterApplied; }
                const savedNotice = isNpc ? (!sending ? 'No changes to save.' : `${editing ? 'Saved' : 'Created'} ${item.canonical_name}.`) : 'Record saved.';
                // The list keeps its page and filters; the card of the saved NPC takes focus there.
                notify(savedNotice, 'success');
                if (!isNpc && !genericBrowsable(entity)) state.offset = 0;
                if (!(await returnToList(savedNotice)) && isNpc && editing && sending && token === pageToken) {
                    notify(`Saved ${item.canonical_name}. The editor stays open for your other unsaved changes.`, 'success');
                    refreshNpcSaved(sent);
                }
            } catch (error) {
                if (token !== pageToken) return;
                // recordSaving is set only once the request was sent, so draft validation errors stay ordinary.
                if (isNpc && recordSaving && (error.malformed || !error.status || error.status >= 500)) {
                    npcPhase = 'unknown';
                    recordSaving = false;
                    clearNotification();
                    const reason = error.malformed ? error.message : (error.status ? `HTTP ${error.status}` : 'no response from the server');
                    if (editing) showNpcEditUnknown(reason);
                    else showNpcCreateUnknown(reason);
                } else {
                    if (isNpc) npcSent = null;
                    notify(isNpc && error.status === 403 && error.message === 'invalid_origin'
                        ? 'Save refused: this page did not come from this server. Reload the editor and save again.' : error.message);
                }
            } finally {
                recordSaving = false;
                if (token === pageToken) controls.forEach((control) => { control.disabled = false; });
                if (token === pageToken) npcProfilePicker?.refresh();
                syncNpc();
            }
        });
        const deleteButton = page.querySelector('#delete-record');
        deleteButton?.addEventListener('click', async () => {
            if (isNpc && (recordSaving || npcHeld() || npcRecordDirty() || npcMemoryDirty()
                || npcEditor?.restoreHeld?.() || npcEditor?.memoryHeld?.() || npcEditor?.settingHeld?.()
                || window.ChimNpcPlans?.dirty())) {
                notify('Save or discard unsaved changes and resolve pending saves before deleting this NPC.');
                return;
            }
            if (!window.confirm(deletion.question)) return;
            const controls = isNpc ? Array.from(recordForm.elements).filter((control) => !control.disabled) : [];
            if (isNpc) {
                recordSaving = true;
                controls.forEach((control) => { control.disabled = true; });
            }
            deleteButton.disabled = true;
            try {
                const result = await request(`/${encodeURIComponent(entity.name)}/${recordKey}`, { method: 'DELETE' });
                if (isNpc && result.deleted !== true) throw new Error('Deletion was not confirmed.');
                if (isNpc) {
                    recordSaving = false;
                    controls.forEach((control) => { control.disabled = false; });
                    deleteButton.disabled = true;
                }
                notify('Record deleted.', 'success');
                await returnToList('Record deleted.');
            } catch (error) {
                if (isNpc) {
                    recordSaving = false;
                    controls.forEach((control) => { control.disabled = false; });
                }
                if (isNpc && (!error.status || error.status >= 500)) {
                    deleteButton.disabled = true;
                    notify('Deletion outcome is unknown. Reopen or refresh the NPC list to check before trying again.');
                } else {
                    deleteButton.disabled = false;
                    notify(error.message);
                }
            }
        });
    };

    // The hash the page shows, put back when the user stays on a player background with unsaved text.
    let shownHash = window.location.hash;

    // An NPC hash: record is the encoded key, 'new', or null for the list; query is its normalized list query.
    const npcHash = (hash) => {
        const [path, query = ''] = hash.replace(/^#/, '').split('?');
        const match = path.match(/^entity\/npc(?:\/([^/]+))?$/);
        return match ? { record: match[1] ?? null, query: new URLSearchParams(query).toString() } : null;
    };

    const openNpcDialog = (record) => {
        // This entry was entered from the list entry before it; leaving pops back to it so Back and Forward stay paired.
        window.history.replaceState({ npcDialog: true }, '', window.location.hash);
        npcDialogRecord = decodeURIComponent(record);
        page = npcDialogHost;
        notifications = npcDialogNotices;
        npcDialogHost.replaceChildren();
        npcDialogNotices.replaceChildren();
        npcDialog.removeAttribute('aria-labelledby');
        npcDialog.showModal();
        npcDialog.scrollTop = 0;
    };

    // Closes the dialog and drops its editor; the list under it is untouched.
    const closeNpcDialog = () => {
        npcDialog.close();
        npcDialogHost.replaceChildren();
        npcDialogNotices.replaceChildren();
        page = listPage;
        notifications = listNotifications;
    };

    // Back to the same list: it is read again in place, the card opened stays where it was on screen and regains focus.
    let npcDialogNotice = '';
    // Set while history.back() is pending for the dialog, so a repeated Close or Escape does not go back twice.
    let npcDialogLeaving = false;
    const finishNpcDialog = async () => {
        const record = npcDialogRecord, notice = npcDialogNotice, main = listPage.closest('main');
        const findCard = () => [...listPage.querySelectorAll('.npc-card')].find((candidate) => candidate.dataset.characterId === record);
        const top = main?.scrollTop ?? 0, was = findCard()?.getBoundingClientRect().top;
        npcDialogNotice = '';
        closeNpcDialog();
        const expected = pageToken + 1;
        await renderList(true, true);
        if (expected !== pageToken) return;
        if (notice) notify(notice, 'success');
        const card = findCard();
        if (main && card && was !== undefined) main.scrollTop += card.getBoundingClientRect().top - was;
        else if (main) main.scrollTop = top;
        (card || listPage.querySelector('h1'))?.focus();
    };

    // Called after the editor's own leave guard passed.
    const leaveNpcDialog = (notice = '') => {
        if (npcDialogLeaving) return;
        npcDialogNotice = notice;
        if (window.history.state?.npcDialog) { npcDialogLeaving = true; window.history.back(); return; }
        shownHash = `#entity/npc?${npcListShown}`;
        window.history.replaceState(null, '', shownHash);
        finishNpcDialog();
    };

    // Escape and Close use the editor's own Cancel, with its unsaved-draft guard; a pending save keeps it disabled.
    const requestNpcDialogClose = () => {
        if (npcDialogLeaving) return;
        const cancel = npcDialogHost.querySelector('#cancel-form');
        if (cancel) { if (!cancel.disabled) cancel.click(); }
        else if (leaveBackground()) leaveNpcDialog();
    };

    if (npcDialog) {
        listPage.addEventListener('click', (event) => {
            const card = event.target.closest('a.npc-card');
            npcCardOpened = card && event.button === 0 && !(event.metaKey || event.ctrlKey || event.shiftKey || event.altKey)
                ? new URL(card.getAttribute('href'), window.location.href).hash : null;
        });
        npcDialog.querySelector('[data-npc-dialog-close]').addEventListener('click', requestNpcDialogClose);
        npcDialog.addEventListener('keydown', (event) => {
            // A nested dialog (such as the Oghma preview) handles its own Escape.
            if (event.key !== 'Escape' || event.defaultPrevented || event.target.closest('dialog') !== npcDialog) return;
            event.preventDefault();
            requestNpcDialogClose();
        });
        npcDialog.addEventListener('cancel', (event) => {
            if (event.target !== npcDialog) return;
            event.preventDefault();
            requestNpcDialogClose();
        });
        // A close the browser forces past cancel reopens the dialog with the draft, then asks as Cancel does.
        npcDialog.addEventListener('close', () => {
            if (page !== npcDialogHost) return;
            npcDialog.showModal();
            requestNpcDialogClose();
        });
    }

    const route = () => {
        const opened = npcCardOpened;
        npcCardOpened = null;
        npcDialogLeaving = false;
        if (!leaveBackground()) {
            // Staying in the dialog after Back re-adds its entry, so the list entry stays behind it.
            const target = npcDialog?.open ? npcHash(window.location.hash) : null;
            if (target && target.record === null && target.query === npcListShown) window.history.pushState({ npcDialog: true }, '', shownHash);
            else window.history.replaceState(null, '', shownHash || window.location.pathname);
            return;
        }
        shownHash = window.location.hash;
        pageToken += 1;
        // An in-place list refresh superseded here never clears its own busy state.
        listPage.removeAttribute('aria-busy');
        const target = npcDialog ? npcHash(window.location.hash) : null;
        const overList = Boolean(target) && npcListShown !== null && target.query === npcListShown;
        if (npcDialog?.open) {
            if (overList && target.record === null) { finishNpcDialog(); return; }
            // Any other destination, such as a connector or profile link, opens as a full page.
            closeNpcDialog();
        } else if (overList && target.record && target.record !== 'new' && npcDialogWidth.matches
            && (opened === window.location.hash || window.history.state?.npcDialog)) {
            openNpcDialog(target.record);
        }
        if (page === listPage) npcListShown = null;
        const [hashPath, hashQuery = ''] = window.location.hash.replace(/^#/, '').split('?');
        const parts = hashRouteParts(hashPath);
        const params = new URLSearchParams(hashQuery);
        if (parts[0] !== 'entity' || !parts[1]) {
            const section = new URLSearchParams(window.location.search).get('section');
            if (section) {
                const titles = { home: 'Home', roleplay: 'Roleplay', control: 'Control Panel' };
                page.innerHTML = `<h1>${escapeHtml(titles[section] || 'CHIM')}</h1><p>This page is not available yet.</p><a class="button" href="${uiBase}/configuration?tab=npc">CHIM NPCs</a>`;
                state.entity = null;
                renderNavigation();
                return;
            }
            const tab = new URLSearchParams(window.location.search).get('tab');
            const destination = { globals: 'config', profiles: 'profile', player: 'playthrough', llm: 'llm-connector', ttscfg: 'tts-connector', sttcfg: 'stt-connector', ittcfg: 'itt-connector', musiccfg: 'music-connector', keys: 'api-badge', oghma: 'oghma-custom', serverplugins: 'game-file' }[tab] || 'npc';
            // A server-side entity URL is also a supported entry into the existing editor.
            const directEntity = window.location.pathname.slice(uiBase.length).match(/^\/entity\/([^/]+)(\/new)?$/);
            parts.splice(0, parts.length, 'entity', directEntity ? decodeURIComponent(directEntity[1]) : destination);
            if (directEntity?.[2]) parts.push('new');
        }
        const entity = state.entities.find((candidate) => candidate.name === decodeURIComponent(parts[1]));
        if (!entity) {
            page.innerHTML = '<div class="error">Unknown entity.</div>';
            return;
        }
        state.entity = entity;
        const offset = Number(params.get('offset') || 0);
        state.offset = entity.name === 'npc' && Number.isSafeInteger(offset) && offset >= 0 ? offset : 0;
        state.query = entity.name === 'npc' ? (params.get('q') || '') : '';
        if (genericBrowsable(entity)) {
            // A generic list or editor link may carry its list page and search; invalid values start at page 1.
            const browse = readGenericBrowse(params);
            state.offset = browse.offset;
            state.query = browse.query;
        }
        state.npcFilters = {};
        state.npcProfile = '';
        state.npcLetter = '';
        state.npcSearchAll = false;
        playthroughOpener = '';
        if (entity.name === 'playthrough' && parts.length === 2) {
            // Only a validated page, search and playthrough ID are taken from the link; anything else starts at page 1.
            const browse = readPlaythroughBrowse(params);
            state.offset = browse.offset;
            state.query = browse.query;
            if (validPlaythroughId(params.get('opener'))) playthroughOpener = params.get('opener');
        }
        if (entity.name === 'npc') {
            const letter = params.get('letter') || '';
            if (!/^[A-Z]?$/.test(letter)) {
                page.innerHTML = '<p class="error" role="alert">Invalid NPC initial filter link. Use All or one uppercase A–Z initial.</p>';
                return;
            }
            state.npcLetter = letter;
            const scope = params.get('search') || '';
            if (scope !== '' && scope !== 'all') {
                page.innerHTML = '<p class="error" role="alert">Invalid NPC search link. Open CHIM NPCs to start a new list.</p>';
                return;
            }
            state.npcSearchAll = scope === 'all';
            const profile = params.get('profile') || '';
            if (!validNpcProfileFilter(profile)) {
                page.innerHTML = '<p class="error" role="alert">Invalid NPC profile filter link. Open CHIM NPCs to start a new list.</p>';
                return;
            }
            state.npcProfile = profile;
            for (const [name] of npcFilters) {
                if (params.has(name) && params.get(name) !== '1') {
                    page.innerHTML = '<p class="error" role="alert">Invalid NPC filter link. Open CHIM NPCs to start a new list.</p>';
                    return;
                }
                if (params.get(name) === '1') state.npcFilters[name] = '1';
            }
        }
        renderNavigation();
        // A create link (hash or server path) opens the form only when the schema allows creating; otherwise the list is shown.
        if (parts[2] === 'new' && !operationAllowed(entity, 'create')) {
            renderList();
            notify(`${entity.label || entity.name} records cannot be created here. Showing the list instead.`);
        } else if (parts[2] === 'new') renderForm(entity);
        else if (parts.length === 2 + entity.key.length) renderForm(entity, parts.slice(2).join('/'));
        else renderList();
    };

    window.addEventListener('hashchange', route);
    request().then((result) => {
        state.entities = result.entities || [];
        route();
    }).catch((error) => {
        page.innerHTML = `<div class="error">${escapeHtml(error.message)}</div>`;
    });
})();
