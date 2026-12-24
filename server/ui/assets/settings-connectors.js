/**
 * Settings → Models (Global page; tab key global-connectors), laid out like API Keys: Chat, Background and Other connectors sections with one
 * compact row per route (icon · label · current connector · Choose…). Every editable route is one of the shared Global
 * setting rows that settings.js renders and wires, so drafts, the saved-value guards, Reset, the finder and Save All
 * behave as on every other row; only their help text is folded away here. This view has no presets, import or export.
 *
 * Chat shows the active chat mode, then the Chat modes editor (each mode ticked In rotation or not), then Director Mode and its own
 * connector. Chat modes are user-defined records (the chat-mode edit entity, at most 8, Global only): each names its
 * LLM connector (empty uses Standard's), icon, colour and whether Rotate may pick it. Unlike the setting rows, they save
 * as they change and are not part of Save All; the Active chat mode choices follow them in place.
 *
 * Background shows the Small, Large and Decisions defaults, each followed by its own collapsed Overrides (Small: player
 * respeech; Large: middle-term memory, biography, dynamic biography, Background Life, quest creation,
 * event summaries; Decisions: its switches and the decision subroutes). The legacy fallback connectors (Default
 * background, Characters & World) have no row anywhere; their stored values are left alone. Nothing is a shared catch-all.
 * Every model route is placed here. A route a server places in another category keeps its row there, and this view
 * shows a mirror whose Choose button stages a draft in the owner's row. The Player voice is only summarised here.
 *
 * Voice, vision and music is one section: speech input, NPC voice (with the Player voice summary), NPC vision and bard music. The
 * pronunciation rows follow under their own Voice heading.
 *
 * The typed picker writes the chosen connector ID into the row's own control and fires its input and change events;
 * "Not set" presses the row's Reset, and "Off" chooses the row's explicit 0. Nothing is written until Save All.
 * Connector lists carry only ID, label, model, driver or artwork key; record IDs are never shown, and no endpoint, key reference or
 * credential is read or shown.
 *
 * The current value is worked out from the values on the page, drafts included: an explicit choice or a saved Off wins,
 * then the workload group default (when this server offers it and it is set), then the existing fallback.
 */
window.ChimSettingsConnectors = (() => {
    'use strict';
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    // Record IDs are never shown: a connector reads as its label, an unnamed one by its model, driver or type.
    const clean = (value) => typeof value === 'string' ? value.trim() : '';
    const connectorName = (item, type = '') => clean(item?.label) || (clean(item?.model) || clean(item?.driver)
        ? `Unnamed · ${clean(item?.model) || clean(item?.driver)}` : `Unnamed ${TYPES[type] ? TYPES[type].name + ' ' : ''}connector`);
    const TYPES = {
        llm:{name:'LLM',page:'llm'},
        stt:{name:'STT',page:'sttcfg'},
        itt:{name:'ITT',page:'ittcfg'},
        music:{name:'Music',page:'musiccfg'},
        tts:{name:'TTS',page:'ttscfg'},
    };
    const SMALL = 'llm.background.small_connector_id', LARGE = 'llm.background.large_connector_id';
    const DIRECTOR = 'llm.director_connector_id', DECISIONS = 'llm.decisions_connector_id';
    const RESPEECH = 'llm.player_respeech_connector_id', AUTO_CHAT = 'llm.player_auto_chat_connector_id';
    const MIDDLE = 'memory.middle_term.llm_connector_id', BIO = 'biography.generation.connector_id', BGL = 'bgl.llm_connector_id';
    const QUEST_CREATION = 'quest.creation.connector_id', QUEST_ENGINE = 'quest.engine.connector_id';
    const SCENE = 'scene.classifier.connector_id', TARGET = 'speech.target_connector_id', LORE = 'oghma.routing_connector_id';
    const STT = 'stt.connector_id', NPC_TTS = 'tts.npc_connector_id';
    const VISION = 'vision.connector_id', MUSIC = 'music.connector_id', DYNAMIC = 'dynamic-biography', ACTION_FALLBACK = 'llm.action_fallback_connector_id';
    const CHAT_FALLBACK = 'llm.dialogue_fallback_connector_id', FIRST_TEXT = 'llm.dialogue_first_text_seconds';
    const TURN = 'conversations.connector_id', DIARY = 'diary.connector_id';
    // [type, short name, fallback steps (each read for its own value only, in order), what applies when none is set].
    // The steps follow the runtime readers (ConfigManager::resolveTaskConnector, EntityEditor's task summaries), minus the
    // legacy fallback connectors, which this view never names.
    const route = (type, short, steps, end, extra = {}) => ({type,short,steps,end,...extra});
    const ROUTES = {
        [CHAT_FALLBACK]:route('llm','Chat fallback',[],'Not set: profiles use their own backup'),
        [DIRECTOR]:route('llm','Director',[],'Not selected: Director Mode needs its own model'),
        [SMALL]:route('llm','Small tasks model',[],'Not selected'),
        [LARGE]:route('llm','Large tasks model',[],'Not selected'),
        [RESPEECH]:route('llm','Player respeech',[SMALL],'Not selected'),
        [AUTO_CHAT]:route('llm','Auto Chat',[SMALL],'Not selected'),
        [MIDDLE]:route('llm','Recollections',[LARGE],'Not selected: no recollections are written'),
        [BIO]:route('llm','Biography generation',[LARGE],'Not selected'),
        [DYNAMIC]:route('llm','Dynamic biography',[LARGE],'Not selected: no dynamic biography updates',{virtual:true}),
        [BGL]:route('llm','Background Life',[LARGE],'Not selected: Background Life writes nothing'),
        [QUEST_CREATION]:route('llm','Quest creation',[LARGE],'Not selected: Generate Draft is unavailable'),
        // `decision`: only decision connectors are listed (settings.js supplies them per route).
        [DECISIONS]:route('llm','Decision model',[SMALL],'Choose a decision model or Small background',{decision:true}),
        [ACTION_FALLBACK]:route('llm','Actions backup',[SMALL],'No action backup'),
        [SCENE]:route('llm','Scene classification',[DECISIONS,SMALL],'Not selected: no scene cue',{decision:true}),
        [TARGET]:route('llm','Voice targeting',[DECISIONS,SMALL],'Not selected: the nearest NPC you face',{decision:true}),
        [LORE]:route('llm','Lore topic routing',[DECISIONS,SMALL],'Not selected: built-in matching only',{decision:true}),
        [QUEST_ENGINE]:route('llm','Quest Engine',[DECISIONS,SMALL],'Off',{decision:true}),
        [TURN]:route('llm','Who answers',[DECISIONS,SMALL],'Not selected',{decision:true}),
        [DIARY]:route('llm','Diaries',[LARGE],'Not selected'),
        [MUSIC]:route('music','Bard music service',[],'Off: no songs'),
        [STT]:route('stt','Speech input',[],'Off (built-in default)'),
        [NPC_TTS]:route('tts','NPC voice',[],'Not selected: NPCs without a profile voice are silent',{profile:true}),
        [VISION]:route('itt','NPC vision',[],'Not selected: vision disabled',{profile:true}),
    };
    const domId = (key) => String(key).replace(/[^a-z0-9]+/gi,'-');
    // Picker: the modality beside the type badge; local artwork for known services, initials for unknown drivers.
    const TYPE_ICONS = {llm:'💭',stt:'🎙️',tts:'🔊',itt:'👁️',music:'🎵'};
    const SPECIAL_ICONS = {
        off:'M5 5l14 14M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0',
        unset:'M3 4v6h6M3 10a9 9 0 1 1 2 8',
        missing:'M12 4v10m0 5v1',
    };
    const ARTWORK = {
        openai:'llm-icon-openai.jpg', openrouter:'llm-icon-openrouter.jpg', groq:'llm-icon-groq.jpg',
        google:'llm-icon-google.jpg', nanogpt:'llm-icon-nanogpt.jpg', ploofy:'llm-icon-ploofy.png',
        dwemerdistro:'llm-icon-dwemerdistro.webp', koboldcpp:'llm-icon-koboldcpp.jpg', custom:'llm-icon-custom.jpg',
        deepgram:'connector-icon-deepgram.png', parakeet:'connector-icon-nvidia.png', localwhisper:'llm-icon-openai.jpg',
        pockettts:'connector-icon-pockettts.png', chatterbox:'connector-icon-chatterbox.png', 'xtts-fastapi':'connector-icon-xtts.png',
        omnivoice:'connector-icon-omnivoice.png', cartesia:'connector-icon-cartesia.png', inworld:'connector-icon-inworld.png',
        elevenlabs:'connector-icon-elevenlabs.png',
    };
    // Chat mode icon names (core_chat_mode.icon) offered in the editor, with the emoji shown for each here.
    const MODE_ICONS = {chat:'💬',shield:'🛡️',bolt:'⚡',star:'⭐',flask:'🧪',feather:'🪶',crown:'👑',scroll:'📜'};
    const MODE_LIMIT = 8;
    // Never turn an arbitrary driver name into an asset request.
    const optionIcon = (item, type, uiBase) => {
        if (item.kind !== 'record') {
            return `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="${SPECIAL_ICONS[item.kind]}"/></svg>`;
        }
        const key = clean(item.icon || item.driver).toLowerCase();
        if (type === 'music' && ['ace','eleven','minimax','suno'].includes(key)) return `<span data-music-icon="${key}"></span>`;
        if (Object.hasOwn(ARTWORK,key)) return `<img alt="" src="${escape(uiBase)}/assets/${ARTWORK[key]}">`;
        const initial = [...key].find((c) => /[\p{L}\p{N}]/u.test(c));
        return initial && key !== 'higgs' ? `<span class="is-mono">${escape(initial.toUpperCase())}</span>` : TYPE_ICONS[type];
    };

    /**
     * The Connectors category body. `ctx.take(key)` renders a Global row once and returns '' for a key this server
     * does not offer (or one already placed); settings.js renders any remaining Connectors rows in ordinary cards after it.
     */
    function layout(ctx) {
        const {has, connectors, memoryRows, uiBase, ittRead} = ctx;
        // Route rows carry the route's icon; other rows (thresholds) keep theirs hidden.
        const take = (key) => ctx.take(key);
        // Old bookmark targets (#group-global-global-connectors-…, #cx-h-…) stay on the page.
        const anchor = (id) => `<span id="${escape(id)}" class="cx-anchor"></span>`;
        const legacyAnchor = (name) => anchor('group-global-global-connectors-' + name);
        // A compact row that is not a setting form: label · value · optional control.
        const line = (icon, label, value, control = '', extra = '', kind = '') => `<div class="cx-row${kind}"${extra}><span class="provider-title cx-title"><span class="setting-label">${escape(label)}</span></span>`
            + `<div class="setting-control">${value}${control ? `<span class="setting-actions">${control}</span>` : ''}</div></div>`;
        // A mirror of a row edited in another category; its Choose button stages a draft in that row.
        const mirror = (key) => has(key) ? line(key,ROUTES[key].short,`<span class="cx-current" data-cx-value id="cx-mirror-value-${domId(key)}"></span>`,
            `<button type="button" class="setting-action cx-choose" data-cx-choose="${escape(key)}" aria-haspopup="dialog" aria-describedby="cx-mirror-value-${domId(key)}">Choose…</button>`,
            ` data-cx-mirror="${escape(key)}"`,' cx-mirror') : '';
        // A route's own row when Connectors holds it, else a mirror of its owner row.
        const placed = (key) => take(key) || mirror(key);
        const dynamicRow = line(DYNAMIC,'Dynamic biography','<span class="cx-current" data-cx-value title="No connector of its own: uses Large default"></span>','',` data-cx-info="${DYNAMIC}"`);
        const notOffered = (key, label) => line(key,label,'<span class="cx-current is-muted">Not offered</span>');
        const rowsIn = (body) => body.replace(/<span id="[^"]*" class="cx-anchor"><\/span>/g,'').trim() !== '';
        // `context` is read before the title by screen readers only, so the "Overrides" summaries stay distinct.
        // `is-collapsible` lets settings.js open the disclosure around a draft left by a failed Save All.
        const more = (section, title, body, context = '', note = '') => rowsIn(body)
            ? `<details class="cx-more is-collapsible" data-cx-section="${section}"><summary><span class="cx-more-title">${context ? `<span class="visually-hidden">${escape(context)} </span>` : ''}${escape(title)}</span><span class="cx-state" data-cx-state></span></summary>`
                + `<div class="cx-rows">${note ? `<p class="cx-note cx-more-note">${escape(note)}</p>` : ''}${body}</div></details>`
            : body;
        const section = (id, title, body, extra = '') => `<section class="content-section cx-list" aria-labelledby="${id}">`
            + `<h2 class="settings-group-title" id="${id}">${escape(title)}</h2>${extra}<div class="cx-rows">${body}</div></section>`;
        const manageLink = (type) => `<a data-settings-destination href="${escape(uiBase)}/configuration?tab=${TYPES[type].page}">${escape(TYPES[type].name)} connectors</a>`;
        const manage = (...types) => `<p class="cx-foot">${types.map(manageLink).join(' · ')}</p>`;
        // One wrapper per modality: old #cx-panel-… links and ?connector_type=… bookmarks still find a route's group.
        const group = (type, body, kind = 'cx-group') => `<div class="${kind}" id="cx-panel-${type}" data-connector-type="${type}">${body}</div>`;

        // LLM › Chat: the active chat mode, the Chat modes editor (filled by wire), then Director Mode with its own connector.
        // Rotate picks among the chat modes ticked In rotation; there is no separate Global switch.
        // A reply whose chat model fails, or is silent past the deadline, tries the profile's fallback, else this one.
        const chat = take('llm.conversation_mode') + '<div class="cx-modes" data-cx-modes></div>' + take(CHAT_FALLBACK) + take(FIRST_TEXT)
            + legacyAnchor('Director-Mode') + take(DIRECTOR);

        // LLM › Background: each workload default is followed by its own Overrides. Nothing here is a shared catch-all.
        // Each default model is followed by the jobs that may use a different one, collapsed.
        const overrides = (sectionId, context, body, note = '') => more(sectionId,'Use a different model for…',body,context,note);
        const small = anchor('cx-h-small') + (has(SMALL) ? take(SMALL) : notOffered(SMALL,'Small tasks model'))
            + overrides('small-overrides','Small tasks model',take(RESPEECH) + take(AUTO_CHAT));
        const large = anchor('cx-h-large') + (has(LARGE) ? take(LARGE) : notOffered(LARGE,'Large tasks model'))
            + overrides('large-overrides','Large tasks model',placed(MIDDLE) + placed(BIO) + dynamicRow + placed(BGL) + placed(DIARY)
                + legacyAnchor('Quest-creation') + take(QUEST_CREATION)
                + (memoryRows || ''));
        // The dedicated model is optional. Role overrides inherit Decisions, then Small.
        // The decision model's on/off switch stays in view; the actions backup, testing switch and per-job models are advanced.
        const decisions = anchor('cx-h-decisions') + legacyAnchor('Decisions') + take(DECISIONS) + take('decisions.enabled') + take(ACTION_FALLBACK)
            + overrides('decision-overrides','Decision model',take('llm.action_fallback_always') + take('llm.action_option_pruning') + take('decisions.confidence_floor') + take('quest.dialogue_intent.enabled')
                + legacyAnchor('Scene-classification') + take('scene.classifier.enabled') + take(SCENE)
                + legacyAnchor('Voice-targeting') + take(TARGET) + placed(TURN) + placed(LORE)
                + legacyAnchor('Quest-Engine') + take(QUEST_ENGINE));
        // Old #cx-h-fallback links land at the end of Background; the legacy fallback rows are gone.
        const fallbacks = anchor('cx-h-fallback');
        const guide = '<section class="content-section cx-list cx-guide" aria-labelledby="cx-h-guide"><h2 class="settings-group-title" id="cx-h-guide">What Each Model Does</h2><ul class="cx-guide-list">'
            + '<li><b>Chat model</b> handles NPC dialogue.</li>'
            + '<li><b>Small tasks model</b> handles rewrites and Auto Chat.</li>'
            + '<li><b>Large tasks model</b> writes memories, biographies, diaries, Background Life and quests.</li>'
            + '<li><b>Decision model</b> picks actions, speakers and moods. The small model can fill in.</li>'
            + '<li><b>Backups</b> take over if the main model is unavailable.</li></ul></section>';
        const single = take('llm.single_model_mode');
        const scheduling = single ? section('cx-h-scheduling', 'Model scheduling', single
            + '<p class="cx-note">Runs every task on one model. Combat and dialogue go first.</p>') : '';
        const llm = scheduling + guide + section('cx-h-dialogue','Chat',chat,legacyAnchor('Chat-models'))
            + section('cx-h-background','Background',small + large + decisions + fallbacks,legacyAnchor('Task-connectors'));

        // Other connectors: speech input, NPC voice and NPC vision in one section; the old section anchors stay.
        const stt = anchor('cx-h-stt') + legacyAnchor('Speech-input') + take(STT);
        const itt = anchor('cx-h-itt') + placed(VISION)
            + (ittRead ? '' : `<p class="cx-note" role="note">Vision connector names are unavailable.</p>`);
        const player = connectors?.['Player voice'] ? line('player-voice','Player voice',`<span class="cx-current is-muted" data-summary="Player voice">${escape(ctx.statusText(connectors['Player voice']))}</span>`,
            `<a class="cx-link" data-settings-destination href="${escape(uiBase)}/configuration?tab=player" aria-label="Open the Player page">Player</a>`,' data-cx-readonly') : '';
        const tts = anchor('cx-h-tts') + legacyAnchor('NPC-voice-pronunciation') + take(NPC_TTS) + player;
        // Keep playback preferences with the existing voice controls.
        const voiceRows = take('tts.filler_voices') + take('tts.pronunciation.rules') + take('tts.pronunciation.defaults');
        const voice = rowsIn(voiceRows) ? section('cx-h-voice','Voice',voiceRows) : '';
        const other = section('cx-h-other','Voice, Vision and Music',group('stt',stt) + group('tts',tts) + group('itt',itt) + group('music',take(MUSIC))) + manage('stt','tts','itt','music') + voice;

        return `<div class="cx-root" data-cx-root>${group('llm',llm + manage('llm'),'cx-panel')}${other}
            <p class="cx-live" data-cx-live role="status" aria-live="polite"></p></div>`;
    }

    /** Binds mirrors, current values and the typed picker after settings.js has wired every row. */
    function wire(ctx) {
        const {container, entryOf, choices, itt, zeroOff, settingLabel, settingTab, categories, activate, api} = ctx;
        const root = container.querySelector('[data-cx-root]');
        if (!root) return {sync:() => {}, dispose:() => {}};
        const live = root.querySelector('[data-cx-live]');
        let sayTimer = 0;
        const say = (text) => { live.textContent = ''; clearTimeout(sayTimer); sayTimer = setTimeout(() => { live.textContent = text; }, 30); };
        const lists = {llm:choices?.llm || [], stt:choices?.['stt.connector_id'] || [], tts:choices?.['player.tts_connector_id'] || [], music:choices?.[MUSIC] || [], itt:itt?.items || []};
        // The ITT list comes from its own read; when that failed, saved values are never called missing.
        const known = {llm:Array.isArray(choices?.llm),stt:Array.isArray(choices?.['stt.connector_id']),tts:Array.isArray(choices?.['player.tts_connector_id']),music:Array.isArray(choices?.[MUSIC]),itt:Boolean(itt)};
        // A decision route lists only decision connectors; its saved non-decision ID reads "Choose a decision connector" and is kept as is.
        const decisionList = (key) => { const list = ROUTES[key]?.decision ? ctx.decisionChoices?.(key) : null; return Array.isArray(list) ? list : null; };
        const listOf = (key) => decisionList(key) || lists[ROUTES[key].type];
        const isDecisionRoute = (key) => Boolean(decisionList(key));
        const record = (key, id) => listOf(key).find((item) => Number(item.id) === Number(id)) || null;
        const missing = (key, id) => known[ROUTES[key].type] && !record(key,id);
        const nameOf = (key, id) => { const item = record(key,id); return item ? connectorName(item,ROUTES[key].type)
            : missing(key,id) ? (isDecisionRoute(key) ? 'Choose a decision connector' : 'Missing connector') : 'Saved connector (list unavailable)'; };
        // A route's one Global row (rendered once by settings.js, in Connectors or in its owner category).
        const formOf = (key) => [...container.querySelectorAll('form[data-scope="global"][data-key]')].find((form) => form.dataset.key === key && !form.closest('[data-relocated]')) || null;
        const labelOf = (key) => ROUTES[key]?.short || settingLabel(key);
        const dirty = (key) => Boolean(formOf(key)?.classList.contains('is-dirty'));

        // One route's own state, as its row shows it now (drafts included).
        const own = (key) => {
            const form = formOf(key);
            if (!form) return {state:'absent'};
            if (form.elements.mode.value !== 'override') {
                const fallback = entryOf(key)?.default;
                return Number.isSafeInteger(fallback) && fallback > 0 ? {state:'default',id:fallback,form} : {state:'unset',form};
            }
            const text = String(form.elements.value.value).trim();
            if (!/^[0-9]+$/.test(text)) return {state:'invalid',form};
            const id = Number(text);
            if (id === 0) return zeroOff.has(key) ? {state:'off',form} : {state:'invalid',form};
            return {state:'set',id,form};
        };
        const resolve = (key) => {
            const spec = ROUTES[key];
            const first = spec.virtual ? {state:'unset'} : own(key);
            if (['set','default'].includes(first.state)) return {state:first.state,id:first.id,supplier:key};
            if (['off','invalid','absent'].includes(first.state)) return {state:first.state,supplier:key};
            for (const step of spec.steps) {
                const next = own(step);
                // A group default this server does not offer is skipped: the existing fallback decides.
                if (next.state === 'absent') continue;
                if (['set','default'].includes(next.state)) return {state:'inherited',id:next.id,supplier:step};
                if (next.state === 'invalid' && step !== SMALL && step !== LARGE) return {state:'invalid',supplier:step};
            }
            return {state:'end',text:spec.end};
        };
        // The current value in a few words: {text, note, tone}. `note` says where an inherited value comes from.
        const brief = (key) => {
            const res = resolve(key);
            const bad = res.id !== undefined && missing(res.supplier,res.id);
            if (res.state === 'set') return {text:nameOf(key,res.id),tone:bad ? 'bad' : ''};
            if (res.state === 'default') return {text:nameOf(key,res.id),note:'default',tone:bad ? 'bad' : 'muted'};
            if (res.state === 'inherited') return {text:nameOf(res.supplier,res.id),note:'via ' + labelOf(res.supplier),tone:bad ? 'bad' : 'muted'};
            if (res.state === 'off') return {text:'Off',tone:'muted'};
            if (res.state === 'invalid') return {text:'Invalid',note:res.supplier !== key ? 'in ' + labelOf(res.supplier) : 'choose again',tone:'bad'};
            if (res.state === 'absent') return {text:'Not offered',tone:'muted'};
            return {text:/^Off/.test(res.text) ? 'Off' : 'Not set',tone:'muted'};
        };
        const words = (key) => { const {text, note} = brief(key); return note ? `${text} (${note})` : text; };
        const paint = (box, key, isDirty) => {
            const {text, note = '', tone = ''} = brief(key);
            box.replaceChildren(text);
            if (key === MUSIC) {
                const driver = record(key,own(key).id)?.driver;
                if (driver) box.dataset.musicIcon = driver;
                else delete box.dataset.musicIcon;
            }
            if (note) box.append(Object.assign(document.createElement('span'),{className:'cx-via',textContent:' · ' + note}));
            if (isDirty) box.append(Object.assign(document.createElement('span'),{className:'cx-dot',title:'Unsaved'}),
                Object.assign(document.createElement('span'),{className:'visually-hidden',textContent:' (unsaved)'}));
            box.classList.toggle('is-bad',tone === 'bad');
            box.classList.toggle('is-muted',tone === 'muted');
            box.title = (unsetText(key) || words(key)) + (isDirty ? ' · unsaved, Save All to keep it' : '');
        };

        // One Choose button on every connector row of this page, including owner rows in other categories.
        for (const key of Object.keys(ROUTES)) {
            const form = formOf(key);
            if (!form || ROUTES[key].virtual) continue;
            const actions = form.querySelector('[data-actions]');
            if (actions && !actions.querySelector('[data-cx-choose]')) {
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'setting-action cx-choose'; button.dataset.cxChoose = key; button.textContent = 'Choose…';
                button.setAttribute('aria-haspopup','dialog');
                button.setAttribute('aria-label',`Choose ${TYPES[ROUTES[key].type].name} connector for ${settingLabel(key)}`);
                actions.prepend(button);
            }
            // In Connectors the picker's "Not set" stands in for Reset, which stays in the row for drafts.
            if (form.closest('[data-cx-root]')) form.classList.add('cx-picked');
        }
        // Where the type's list is known, the native select stays as the row's value holder (drafts, Reset and
        // Save All read it) but is visually replaced by the current value and Choose…. Focus sent to it
        // (label click, finder, deep link, failed save) moves to Choose.
        for (const key of Object.keys(ROUTES)) {
            const form = formOf(key), chooseButton = form?.querySelector(`[data-cx-choose="${CSS.escape(key)}"]`);
            const control = form?.elements.value, wrap = control?.closest('.setting-value');
            if (!chooseButton || !wrap || control.tagName !== 'SELECT' || !known[ROUTES[key].type] || form.querySelector('[data-cx-current]')) continue;
            wrap.classList.add('cx-native');
            control.tabIndex = -1;
            control.setAttribute('aria-hidden','true');
            const current = document.createElement('span');
            current.className = 'cx-current'; current.dataset.cxCurrent = key; current.id = 'cx-current-' + domId(key);
            wrap.after(current);
            chooseButton.setAttribute('aria-describedby',[current.id,control.getAttribute('aria-describedby')].filter(Boolean).join(' '));
            control.addEventListener('focus',() => { if (!chooseButton.disabled) chooseButton.focus(); });
        }
        for (const button of root.querySelectorAll('.cx-mirror [data-cx-choose]')) {
            button.setAttribute('aria-label',`Choose ${TYPES[ROUTES[button.dataset.cxChoose].type].name} connector for ${settingLabel(button.dataset.cxChoose)}`);
        }

        const sync = () => {
            for (const box of container.querySelectorAll('[data-cx-current]')) paint(box,box.dataset.cxCurrent,dirty(box.dataset.cxCurrent));
            for (const box of root.querySelectorAll('[data-cx-mirror],[data-cx-info]')) {
                const key = box.dataset.cxMirror || box.dataset.cxInfo, isDirty = dirty(key);
                paint(box.querySelector('[data-cx-value]'),key,isDirty);
                box.classList.toggle('is-dirty',isDirty);
            }
            // A closed disclosure still says when it holds an unsaved draft or a problem.
            for (const details of root.querySelectorAll('details[data-cx-section]')) {
                const state = details.querySelector(':scope > summary [data-cx-state]');
                if (!state) continue;
                const changed = Boolean(details.querySelector('form.is-dirty, .cx-mirror.is-dirty'));
                // A save error or a stored invalid value is a problem; "Saving…" and "Saved." are not.
                const problem = Boolean(details.querySelector('.cx-current.is-bad, .setting-decision-status:not([hidden])'))
                    || [...details.querySelectorAll('.setting-status')].some((status) => !['','Saving…','Saved.'].includes(status.textContent.trim()));
                state.replaceChildren(...[changed && Object.assign(document.createElement('span'),{className:'cx-state-dirty',textContent:'unsaved'}),
                    problem && Object.assign(document.createElement('span'),{className:'cx-state-bad',textContent:'check'})].filter(Boolean));
            }
        };
        let scheduled = 0;
        const schedule = () => { if (!scheduled) scheduled = setTimeout(() => { scheduled = 0; sync(); }, 0); };
        for (const type of ['input','change','click']) container.addEventListener(type,schedule);
        // Save and Reset change a row's state without an input event; its dirty mark and status tell the values.
        const watched = (item) => {
            const node = item.target.nodeType === Node.TEXT_NODE ? item.target.parentElement : item.target;
            return node?.tagName === 'FORM' || Boolean(node?.closest?.('[data-status],[data-summary],[data-decision-status]'));
        };
        const observer = new MutationObserver((records) => { if (records.some(watched)) schedule(); });
        observer.observe(container,{subtree:true,attributes:true,attributeFilter:['class','hidden'],childList:true,characterData:true});

        const openAround = (element) => { for (let card = element.closest('details'); card; card = card.parentElement?.closest('details')) card.open = true; };
        const query = new URLSearchParams(window.location.search).get('connector_type');
        let hashTarget = null;
        try { hashTarget = window.location.hash.length > 1 ? document.getElementById(decodeURIComponent(window.location.hash.slice(1))) : null; } catch { hashTarget = null; }
        // Old ?connector_type=… bookmarks (from the former type tabs) scroll to that modality's group.
        const queryGroup = !hashTarget && TYPES[query] && query !== 'llm' ? root.querySelector(`[data-connector-type="${query}"]`) : null;
        if (hashTarget && root.contains(hashTarget)) {
            openAround(hashTarget);
            const form = hashTarget.closest('form');
            requestAnimationFrame(() => {
                hashTarget.scrollIntoView({block:form ? 'center' : 'start'});
                form?.querySelector('[data-cx-choose]')?.focus({preventScroll:true});
            });
        } else if (queryGroup) {
            if (categories['global-connectors']) activate('global-connectors');
            requestAnimationFrame(() => queryGroup.scrollIntoView({block:'start'}));
        }

        // The typed picker: a modal combobox over a listbox of one connector type.
        const dialog = document.createElement('dialog');
        dialog.className = 'chim-settings cx-picker';
        dialog.setAttribute('aria-labelledby','cx-picker-title');
        dialog.setAttribute('aria-describedby','cx-picker-scope');
        dialog.innerHTML = '<div class="cx-picker-head chim-dialog-head"><span class="cx-type-badge"><span data-cx-badge></span></span><h2 id="cx-picker-title"></h2>'
            + '<button type="button" class="chim-dialog-close" aria-label="Close" data-cx-x>×</button></div>'
            + '<p class="cx-picker-scope" id="cx-picker-scope"></p>'
            + '<label class="visually-hidden" for="cx-picker-search">Search by name, model or driver</label>'
            + '<input type="search" id="cx-picker-search" class="cx-picker-search" role="combobox" aria-expanded="true" aria-controls="cx-picker-list" aria-autocomplete="list" aria-describedby="cx-picker-count" autocomplete="off" spellcheck="false" placeholder="Search connectors">'
            + '<p class="cx-picker-count" id="cx-picker-count" role="status"></p>'
            + '<ul class="cx-picker-list" id="cx-picker-list" role="listbox" aria-label="Connectors"></ul>'
            + '<div class="cx-picker-foot chim-dialog-foot"><span aria-hidden="true">↑ ↓ · Enter · Esc</span><button type="button" data-cx-close>Cancel</button></div>';
        container.append(dialog);
        const search = dialog.querySelector('input'), list = dialog.querySelector('ul'), count = dialog.querySelector('#cx-picker-count');
        let key = null, opener = null, options = [], activeIndex = -1;
        const savedOf = (target) => {
            const entry = entryOf(target);
            return entry?.override?.present ? Number(entry.override.value) : null;
        };
        // What an empty choice means for a route now.
        const unsetMeaning = (target) => {
            const spec = ROUTES[target];
            for (const step of spec.steps) {
                const next = own(step);
                if (next.state === 'absent') continue;
                if (['set','default'].includes(next.state)) return `Uses ${labelOf(step)}: ${nameOf(step,next.id)}`;
                if (next.state === 'invalid') return `${labelOf(step)} holds an invalid value`;
            }
            const fallback = entryOf(target)?.default;
            if (Number.isSafeInteger(fallback) && fallback > 0) return 'Built-in default: ' + nameOf(target,fallback);
            return spec.end;
        };
        const unsetText = (target) => ROUTES[target].virtual || ['unset','default'].includes(own(target).state) ? unsetMeaning(target) : '';
        const setActive = (index) => {
            activeIndex = index;
            for (const item of list.querySelectorAll('.is-active')) item.classList.remove('is-active');
            const chosen = options[index];
            if (!chosen) { search.removeAttribute('aria-activedescendant'); return; }
            const element = document.getElementById(chosen.id);
            element.classList.add('is-active');
            search.setAttribute('aria-activedescendant',chosen.id);
            element.scrollIntoView({block:'nearest'});
        };
        const render = (keepActive) => {
            const spec = ROUTES[key], mine = own(key), saved = savedOf(key);
            const terms = search.value.trim().toLowerCase().split(/\s+/).filter(Boolean);
            const matches = (text) => terms.every((term) => text.toLowerCase().includes(term));
            options = [];
            let html = '';
            const option = (item, heading) => {
                const id = 'cx-opt-' + options.length;
                options.push({...item,id});
                const tags = [item.current ? '<span class="cx-tag is-current">Current</span>' : '', item.saved ? '<span class="cx-tag">Saved</span>' : ''].join('');
                return (heading ? `<li class="cx-picker-group" role="presentation" aria-hidden="true">${escape(heading)}</li>` : '')
                    + `<li role="option" id="${id}" class="cx-opt${item.kind !== 'record' ? ' is-special' : ''}" aria-selected="${item.current}"${item.disabled ? ' aria-disabled="true"' : ''}>`
                    + `<span class="cx-opt-icon" aria-hidden="true">${optionIcon(item,spec.type,ctx.uiBase)}</span>`
                    + `<span class="cx-opt-name">${escape(item.name)}${tags}</span>`
                    + (item.sub ? `<span class="cx-opt-sub">${escape(item.sub)}</span>` : '') + '</li>';
            };
            const specials = [];
            // Off is offered only where the row itself can store 0 (its select lists Off).
            const control = formOf(key)?.elements.value;
            const offerOff = zeroOff.has(key) && (control?.tagName !== 'SELECT' || [...control.options].some((item) => item.value === '0'));
            if (offerOff) specials.push({kind:'off',name:'Off',sub:'Saved as 0: no requests, no group default.',current:mine.state === 'off',saved:saved === 0});
            // The option is already named Not set, so its line drops that prefix.
            const unsetSub = unsetMeaning(key).replace(/^Not set: (.)/,(match, first) => first.toUpperCase());
            specials.push({kind:'unset',name:'Not set',sub:unsetSub,current:['unset','default'].includes(mine.state),saved:false});
            specials.filter((item) => !terms.length || matches(item.name + ' ' + item.sub + ' none off inherit empty reset')).forEach((item) => { html += option(item,''); });
            // A value with no record stays visible so it is never silently replaced.
            if (mine.state === 'set' && !record(key,mine.id)) html += option({kind:'missing',name:!missing(key,mine.id) ? 'Saved connector' : isDecisionRoute(key) ? 'Choose a decision connector' : 'Missing connector',cid:mine.id,
                sub:!missing(key,mine.id) ? 'List unavailable; this saved connector is not checked.' : isDecisionRoute(key) ? 'Not a decision connector. Kept until you change it.' : 'Record not found. Choose another or leave empty.',
                current:true,disabled:true,saved:saved === mine.id},'Current value');
            const records = listOf(key).filter((item) => matches([connectorName(item,spec.type),item.label,item.model,item.driver].filter(Boolean).join(' ')));
            // Connectors that share a name get "Same name, 1 of 2" so identical rows can be told apart.
            const nameCounts = new Map();
            for (const item of records) { const name = connectorName(item,spec.type); nameCounts.set(name,(nameCounts.get(name) || 0) + 1); }
            const nameSeen = new Map();
            records.forEach((item, index) => {
                const name = connectorName(item,spec.type);
                const twins = nameCounts.get(name);
                nameSeen.set(name,(nameSeen.get(name) || 0) + 1);
                const twinNote = twins > 1 ? `Same name, ${nameSeen.get(name)} of ${twins}` : '';
                // The model is left out of the second line when the name already is the model.
                html += option({kind:'record',name,cid:Number(item.id),driver:item.driver,icon:item.icon,sub:[item.model,twinNote].filter((part) => part && part !== name).join(' · '),
                    current:mine.state === 'set' && mine.id === Number(item.id),saved:saved === Number(item.id)},index === 0 ? (isDecisionRoute(key) ? 'Decision connectors' : `${TYPES[spec.type].name} connectors`) : '');
            });
            list.innerHTML = html || '<li class="cx-picker-empty" role="presentation">No match. Clear the search.</li>';
            const usable = options.filter((item) => !item.disabled);
            const extra = spec.type === 'itt' && itt && itt.total > lists.itt.length ? ` First ${lists.itt.length} of ${itt.total} listed.` : '';
            let noun = records.length === 1 ? 'connector' : 'connectors';
            if (terms.length) noun = records.length === 1 ? 'match' : 'matches';
            count.textContent = `${records.length} ${noun}.${extra}`;
            const start = keepActive ? options.findIndex((item) => item.current && !item.disabled) : -1;
            setActive(start >= 0 ? start : options.indexOf(usable[0]));
        };
        const move = (step, from = activeIndex) => {
            if (!options.length) return;
            let index = from;
            for (let tries = 0; tries < options.length; tries++) {
                index = (index + step + options.length) % options.length;
                if (!options[index].disabled) break;
            }
            setActive(index);
        };
        const stage = (form, value) => {
            const control = form.elements.value;
            if (control.tagName === 'SELECT' && ![...control.options].some((item) => item.value === value)) control.add(new Option('Saved connector',value));
            control.value = value;
            control.dispatchEvent(new Event('input',{bubbles:true}));
            control.dispatchEvent(new Event('change',{bubbles:true}));
        };
        const choose = (item) => {
            if (!item || item.disabled) return;
            const form = formOf(key), target = key;
            if (!form) return;
            const before = words(target);
            if (item.kind === 'record') stage(form,String(item.cid));
            else if (item.kind === 'off') stage(form,'0');
            // "Not set" returns a Global row to its built-in default (or its empty route choice), as Reset does.
            else form.querySelector('[data-reset]')?.click();
            dialog.close();
            sync();
            const after = words(target);
            say(`${settingLabel(target)}: ${after}.${before === after && !form.classList.contains('is-dirty') ? ' No change.' : ' Save All to keep it.'}`);
        };
        search.addEventListener('input',() => render(false));
        search.addEventListener('keydown',(event) => {
            if (event.key === 'ArrowDown') { event.preventDefault(); move(1); }
            else if (event.key === 'ArrowUp') { event.preventDefault(); move(-1); }
            else if (event.key === 'PageDown' || (event.key === 'End' && event.ctrlKey)) { event.preventDefault(); move(-1,0); }
            else if (event.key === 'PageUp' || (event.key === 'Home' && event.ctrlKey)) { event.preventDefault(); move(1,options.length - 1); }
            else if (event.key === 'Enter') { event.preventDefault(); choose(options[activeIndex]); }
            // One Escape closes, also while the search box holds text.
            else if (event.key === 'Escape') { event.preventDefault(); dialog.close(); }
        });
        list.addEventListener('mousemove',(event) => {
            const item = event.target.closest('[role=option]');
            const index = item ? options.findIndex((entry) => entry.id === item.id) : -1;
            if (index >= 0 && index !== activeIndex && !options[index].disabled) setActive(index);
        });
        list.addEventListener('click',(event) => {
            const item = event.target.closest('[role=option]');
            if (item) choose(options.find((entry) => entry.id === item.id));
        });
        dialog.querySelector('[data-cx-close]').addEventListener('click',() => dialog.close());
        dialog.querySelector('[data-cx-x]').addEventListener('click',() => dialog.close());
        dialog.addEventListener('close',() => {
            const back = opener; opener = null;
            if (back?.isConnected && !back.closest('[hidden]')) back.focus();
        });
        container.addEventListener('click',(event) => {
            const button = event.target.closest('[data-cx-choose]');
            if (!button || dialog.open) return;
            const target = button.dataset.cxChoose, form = formOf(target);
            if (!form || !ROUTES[target]) return;
            if (form.elements.value.disabled) { say('Wait for the current save to finish.'); return; }
            key = target; opener = button;
            const spec = ROUTES[target], type = TYPES[spec.type];
            dialog.querySelector('[data-cx-badge]').textContent = type.name;
            dialog.querySelector('#cx-picker-title').textContent = settingLabel(target);
            dialog.querySelector('#cx-picker-scope').textContent = (spec.profile ? 'Applies to every NPC; named profiles keep their own.' : 'Applies to every NPC.')
                + (button.closest('.cx-mirror') ? ` Staged in ${categories[settingTab(entryOf(target))] || 'its own category'}.` : '')
                + ' Press Save All to keep it.';
            search.value = '';
            render(true);
            dialog.showModal();
            search.focus();
        });

        // Chat modes editor: one compact row per chat-mode record, in position order. Each change is written at once through
        // the edit API (records, not settings: no draft and no Save All); a failed write shows the server's error and
        // reads the list again. The Active chat mode select follows every add, rename, move and delete in place.
        const modesBox = root.querySelector('[data-cx-modes]');
        const chatList = Array.isArray(ctx.chatChoices) ? ctx.chatChoices : null;
        const byOrder = (items) => [...items].sort((a,b) => (Number(a.position) - Number(b.position)) || (Number(a.id) - Number(b.id)));
        let modes = Array.isArray(ctx.chatModes) ? byOrder(ctx.chatModes) : null;
        let modeWrites = 0, modeMessage = '', modeProblem = false, adding = false;
        const modeColor = (value) => typeof value === 'string' && /^#[0-9a-fA-F]{6}$/.test(value) ? value : '';
        // The connector a mode names, as an option label; a chosen ID the chat list lacks stays visible and selected.
        const modeConnectorOptions = (mode) => {
            const id = Number.isSafeInteger(Number(mode.connector_id)) && mode.connector_id !== null ? Number(mode.connector_id) : null;
            const empty = mode.is_standard ? 'Not selected' : 'Use Standard';
            let html = `<option value=""${id === null ? ' selected' : ''}>${escape(empty)}</option>`;
            if (id !== null && !(chatList || []).some((item) => Number(item.id) === id)) {
                const other = lists.llm.find((item) => Number(item.id) === id);
                let text = 'Missing connector';
                if (other) text = connectorName(other,'llm') + ' (not a chat connector)';
                else if (!chatList) text = 'Saved connector';
                html += `<option value="${id}" selected>${escape(text)}</option>`;
            }
            return html + (chatList || []).map((item) => `<option value="${Number(item.id)}"${Number(item.id) === id ? ' selected' : ''}>${escape(connectorName(item,'llm'))}</option>`).join('');
        };
        const modeRow = (mode, index) => {
            const id = Number(mode.id), name = String(mode.name ?? ''), color = modeColor(mode.color);
            const icon = Object.hasOwn(MODE_ICONS,mode.icon) ? mode.icon : '';
            const iconOptions = (icon ? '' : `<option value="${escape(mode.icon)}" selected>${escape(mode.icon)}</option>`)
                + Object.entries(MODE_ICONS).map(([key,glyph]) => `<option value="${key}"${key === mode.icon ? ' selected' : ''}>${glyph} ${key.charAt(0).toUpperCase() + key.slice(1)}</option>`).join('');
            const label = escape(name || 'chat mode');
            return `<li class="cx-row cx-mode" data-mode-id="${id}"><span class="provider-title cx-title">`
                + `<span class="provider-icon cx-icon"${color ? ` data-mode-color style="--mode-color:${color}"` : ''} aria-hidden="true">${MODE_ICONS[icon] || MODE_ICONS.chat}</span>`
                + `<input type="text" class="cx-mode-name" data-mode-field="name" maxlength="40" required value="${escape(name)}" aria-label="Name of ${label}"></span>`
                + `<div class="setting-control"><select class="cx-mode-connector" data-mode-field="connector_id" aria-label="LLM connector for ${label}">${modeConnectorOptions(mode)}</select>`
                + `<select data-mode-field="icon" aria-label="Icon for ${label}">${iconOptions}</select>`
                + `<input type="color" class="cx-mode-color" data-mode-field="color" value="${color || '#808080'}" aria-label="Colour for ${label}"${color ? '' : ' data-mode-unset'}>`
                + (color ? `<button type="button" class="setting-action" data-mode-clear-color aria-label="Clear the colour of ${label}">No colour</button>` : '')
                + `<label class="cx-mode-rotate"><input type="checkbox" data-mode-field="in_rotation"${mode.in_rotation ? ' checked' : ''}> In Rotation</label>`
                + `<span class="setting-actions"><button type="button" class="setting-action" data-mode-move="-1" aria-label="Move ${label} up"${index === 0 ? ' disabled' : ''}>↑</button>`
                + `<button type="button" class="setting-action" data-mode-move="1" aria-label="Move ${label} down"${index === modes.length - 1 ? ' disabled' : ''}>↓</button>`
                + (mode.is_standard ? '' : `<button type="button" class="setting-action" data-mode-delete aria-label="Delete ${label}">Delete</button>`)
                + '</span></div></li>';
        };
        // Rebuilds the editor from `modes`, keeping focus on the same control of the same mode.
        const renderModes = () => {
            if (!modesBox) return;
            const focused = document.activeElement && modesBox.contains(document.activeElement) ? document.activeElement : null;
            const focusId = focused?.closest('[data-mode-id]')?.dataset.modeId;
            const focusField = focused?.dataset.modeField || (focused?.dataset.modeMove ? 'move' + focused.dataset.modeMove : '') || (focused?.hasAttribute('data-mode-add') ? 'add' : '');
            const full = modes !== null && modes.length >= MODE_LIMIT;
            let body;
            if (modes === null) body = '<p class="cx-note cx-mode-error" role="alert">Chat modes could not be read. Reload Settings to edit them.</p>';
            else {
                body = `<ul class="cx-mode-list" aria-labelledby="cx-modes-title">${modes.map(modeRow).join('')}</ul>`
                    + `<div class="cx-mode-add">${adding ? `<input type="text" class="cx-mode-name" data-mode-new maxlength="40" placeholder="Mode name" aria-label="New chat mode name">`
                        + '<button type="button" class="setting-action" data-mode-create>Add</button><button type="button" class="setting-action" data-mode-cancel>Cancel</button>'
                        : `<button type="button" class="setting-action" data-mode-add${full ? ' disabled' : ''}>Add mode</button>`}<span class="cx-note">Up to ${MODE_LIMIT} chat modes.</span></div>`;
            }
            modesBox.innerHTML = '<div class="cx-modes-head"><h3 class="provider-subsection-title" id="cx-modes-title">Chat Modes</h3>'
                + '<span class="cx-note">Chat modes save as you change them. With Chat Mode on Rotate, each exchange picks one In Rotation mode at random.</span></div>' + body
                + `<p class="cx-note${modeProblem ? ' cx-mode-error' : ''}" data-mode-status role="status">${escape(modeMessage)}</p>`;
            for (const control of modesBox.querySelectorAll('input, select, button')) control.disabled ||= modeWrites > 0;
            if (adding && modeWrites === 0) modesBox.querySelector('[data-mode-new]')?.focus();
            else if (focusId || focusField === 'add') {
                const scope = focusId ? modesBox.querySelector(`[data-mode-id="${CSS.escape(focusId)}"]`) : modesBox;
                const selector = {add:'[data-mode-add]','move-1':'[data-mode-move="-1"]',move1:'[data-mode-move="1"]'}[focusField] || `[data-mode-field="${CSS.escape(focusField)}"]`;
                scope?.querySelector(selector)?.focus();
            }
        };
        // The Active chat mode choices follow the modes, Rotate last; drafts and the saved value are kept.
        const syncModeChoices = () => {
            if (!modes) return;
            const entry = entryOf('llm.conversation_mode');
            const keys = [...modes.map((mode) => String(mode.mode_key)),'rotate'], names = [...modes.map((mode) => String(mode.name)),'Rotate'];
            if (entry?.json_schema) { entry.json_schema.enum = keys; entry.json_schema.enumNames = names; }
            const control = formOf('llm.conversation_mode')?.elements.value;
            if (control?.tagName !== 'SELECT') return;
            const current = control.value;
            control.replaceChildren(...keys.map((key, index) => new Option(names[index],key)));
            // A drafted mode that was just deleted stays chosen until changed; the server reads a missing mode as Standard.
            if (current && !keys.includes(current)) control.add(new Option('Deleted mode (uses Standard)',current));
            control.value = current;
            control.dispatchEvent(new Event('settings-options'));
        };
        const setModeStatus = (text, problem = false) => { modeMessage = text; modeProblem = problem; };
        // Reads the list again after a failed write, so the rows show what is stored.
        const reloadModes = async () => {
            try {
                const list = await api('/chat-mode?' + new URLSearchParams({limit:'50'}));
                if (Array.isArray(list?.items)) modes = byOrder(list.items);
            } catch { /* keep the last list; the error is already shown */ }
        };
        // Runs one or more writes with the editor locked, then repaints it and the Active chat mode choices.
        const write = async (work, done) => {
            if (modeWrites || !modesBox?.isConnected) return;
            modeWrites++;
            setModeStatus('Saving…');
            renderModes();
            try {
                await work();
                setModeStatus(done);
            } catch (error) {
                setModeStatus(error?.message || 'The chat mode could not be saved.',true);
                await reloadModes();
            } finally {
                modeWrites--;
                if (modesBox.isConnected) { renderModes(); syncModeChoices(); }
            }
        };
        const modeOf = (element) => modes?.find((mode) => String(mode.id) === element.closest('[data-mode-id]')?.dataset.modeId) || null;
        const replaceMode = (item) => { if (item && typeof item === 'object') modes = byOrder(modes.map((mode) => (Number(mode.id) === Number(item.id) ? item : mode))); };
        const patchMode = (mode, values, done) => write(async () => {
            const result = await api('/chat-mode/' + encodeURIComponent(mode.id),values,'PATCH');
            replaceMode(result?.item);
        },done);
        // A new mode's key: its name in lower case, other characters as underscores, starting with a letter, unique, never rotate.
        const modeKeyFor = (name) => {
            let base = name.toLowerCase().replace(/[^a-z0-9]+/g,'_').replace(/^_+|_+$/g,'');
            if (!/^[a-z]/.test(base)) base = base ? 'm_' + base : 'mode';
            base = base.slice(0,32).replace(/_+$/,'');
            const taken = new Set([...modes.map((mode) => String(mode.mode_key)),'rotate']);
            let key = base;
            for (let n = 2; taken.has(key); n++) key = base.slice(0,32 - String(n).length - 1).replace(/_+$/,'') + '_' + n;
            return key;
        };
        const createMode = () => {
            const input = modesBox.querySelector('[data-mode-new]');
            const name = String(input?.value ?? '').trim();
            if (!name) { setModeStatus('Enter a name for the new chat mode.',true); renderModes(); return; }
            const position = Math.max(-1,...modes.map((mode) => Number(mode.position) || 0)) + 1;
            adding = false;
            write(async () => {
                const result = await api('/chat-mode',{mode_key:modeKeyFor(name),name,position,icon:'chat'},'POST');
                if (result?.item) modes = byOrder([...modes,result.item]);
            },`Added ${name}.`);
        };
        if (modesBox) {
            modesBox.addEventListener('change',(event) => {
                const field = event.target.dataset?.modeField, mode = field ? modeOf(event.target) : null;
                if (!mode) return;
                let value;
                if (field === 'name') {
                    value = event.target.value.trim();
                    if (!value || value.length > 40) { setModeStatus('A chat mode name is 1 to 40 characters.',true); renderModes(); return; }
                    if (value === mode.name) return;
                } else if (field === 'connector_id') value = event.target.value === '' ? null : Number(event.target.value);
                else if (field === 'in_rotation') value = event.target.checked;
                else value = event.target.value;
                patchMode(mode,{[field]:value},`Saved ${field === 'name' ? value : mode.name}.`);
            });
            modesBox.addEventListener('keydown',(event) => {
                if (event.key === 'Enter' && event.target.matches('[data-mode-new]')) { event.preventDefault(); createMode(); }
                else if (event.key === 'Escape' && event.target.matches('[data-mode-new]')) { event.preventDefault(); adding = false; renderModes(); modesBox.querySelector('[data-mode-add]')?.focus(); }
                else if (event.key === 'Enter' && event.target.matches('[data-mode-field="name"]')) { event.preventDefault(); event.target.blur(); }
            });
            modesBox.addEventListener('click',(event) => {
                const button = event.target.closest('button');
                if (!button || button.disabled) return;
                const mode = modeOf(button);
                if (button.hasAttribute('data-mode-add')) { adding = true; setModeStatus(''); renderModes(); return; }
                if (button.hasAttribute('data-mode-cancel')) { adding = false; renderModes(); modesBox.querySelector('[data-mode-add]')?.focus(); return; }
                if (button.hasAttribute('data-mode-create')) { createMode(); return; }
                if (!mode) return;
                if (button.hasAttribute('data-mode-clear-color')) { patchMode(mode,{color:''},`Cleared the colour of ${mode.name}.`); return; }
                if (button.hasAttribute('data-mode-delete')) {
                    if (!window.confirm(`Delete the chat mode “${mode.name}”? If it is the active chat mode, Standard is used.`)) return;
                    write(async () => {
                        await api('/chat-mode/' + encodeURIComponent(mode.id),{},'DELETE');
                        modes = modes.filter((item) => Number(item.id) !== Number(mode.id));
                    },`Deleted ${mode.name}.`);
                    return;
                }
                if (button.dataset.modeMove) {
                    // Moves the mode one place, then writes position = list index for every mode whose position differs.
                    const order = [...modes], from = order.indexOf(mode), to = from + Number(button.dataset.modeMove);
                    if (to < 0 || to >= order.length) return;
                    order.splice(to,0,order.splice(from,1)[0]);
                    write(async () => {
                        for (const [index, item] of order.entries()) {
                            if (Number(item.position) === index) continue;
                            const result = await api('/chat-mode/' + encodeURIComponent(item.id),{position:index},'PATCH');
                            replaceMode(result?.item);
                        }
                    },`Moved ${mode.name}.`);
                }
            });
            renderModes();
            syncModeChoices();
        }

        sync();
        return {sync,dispose:() => { observer.disconnect(); clearTimeout(scheduled); clearTimeout(sayTimer); dialog.remove(); }};
    }

    return {layout,wire,keys:{small:SMALL,large:LARGE}};
})();
