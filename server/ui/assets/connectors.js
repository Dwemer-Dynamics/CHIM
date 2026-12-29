// Shared dialog frame (page-shell.css): the title and a × in one head band, the action row as the footer.
// The × does what the dialog's Cancel button does, or what Escape does when it has none.
function chimFrameDialog(dialog, {foot = null, cancel = null} = {}) {
    const title = dialog.querySelector('h2, h3');
    if (title && !title.parentElement.classList.contains('chim-dialog-head')) {
        const head = document.createElement('div');
        head.className = 'chim-dialog-head';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'chim-dialog-close';
        close.setAttribute('aria-label', 'Close');
        close.textContent = '×';
        close.addEventListener('click', () => {
            if (cancel) { cancel.click(); return; }
            if (dialog.dispatchEvent(new Event('cancel', {cancelable: true}))) dialog.close();
        });
        title.replaceWith(head);
        head.append(title, close);
    }
    if (foot) foot.classList.add('chim-dialog-foot');
}

/**
 * LLM, TTS, STT and ITT connector pages: the HerikaServer 47eaae92 list cards, service tiles, On/Off toggles,
 * sliders, provider groups and API badge notices (llm_connectors.php, tts_connectors.php, stt_connectors.php,
 * itt_connectors.php) bound to chim's saved fields through /api/v1/edit/<entity>.
 * Only fields the user changes are PATCHed; blank stays null, 0 stays 0, and record IDs never change.
 */
(() => {
    'use strict';
    const root = document.querySelector('.connectors-page');
    if (!root || window.ChimEditorRedirecting) return;
    const content = root.querySelector('#connector-content');
    // Legacy entity hashes still address the generic editor (chim-shell.js did this on the previous shell).
    const legacyEntity = window.location.hash.match(/^#entity\/([^/?#]+)/);
    if (legacyEntity) {
        window.ChimEditorRedirecting = true;
        try {
            window.location.replace(root.dataset.uiBase + '/entity/' + encodeURIComponent(decodeURIComponent(legacyEntity[1])) + window.location.hash);
        } catch {
            content.textContent = 'Invalid editor link. Choose a destination from the navigation above.';
        }
        return;
    }
    const listBox = root.querySelector('#connector-list');
    const listFoot = root.querySelector('[data-list-foot]');
    const summaryBox = root.querySelector('[data-active-summary]');
    const transferStatus = root.querySelector('[data-transfer-status]');
    const entity = root.dataset.entity;
    const tab = root.dataset.tab;
    const isLlm = entity === 'llm-connector';
    const isTts = entity === 'tts-connector';
    const isStt = entity === 'stt-connector';
    const isItt = entity === 'itt-connector';
    const single = isStt || isItt;
    // Provider metadata keys the server now fixes: hidden from the form and dropped when metadata is saved.
    const retiredMetadata = isStt ? ['timeout_seconds'] : [];
    const params = new URLSearchParams(window.location.search);
    const creating = params.get('new') === '1';
    const requested = Number(params.get('record'));
    const requestedOffset = Number(params.get('offset'));
    const offset = !isLlm && Number.isSafeInteger(requestedOffset) && requestedOffset >= 0 ? requestedOffset : 0;
    const query = params.get('q') || '';
    let dirty = false;
    let pending = false;
    let uncertain = false;
    let disposed = false;
    const validId = (value) => Number.isSafeInteger(value) && value > 0 && value <= 2147483647;
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[character]));
    const url = (values) => root.dataset.uiBase + '/configuration?' + new URLSearchParams({tab,...values});
    // Catalog links keep the current search and page.
    const filters = new URLSearchParams(query ? {q:query} : {});
    const listUrl = (values = {}) => url({...Object.fromEntries(filters),...(offset ? {offset:String(offset)} : {}),...values});
    const settingsUrl = url({tab:'settings',settings_tab:'global-connectors'});

    // The donor page was an iframe: its 100vh rules (sticky list height) now measure the pilot frame.
    const frame = document.querySelector('.herika-embed');
    const sizeFrame = () => { if (frame?.clientHeight) root.style.setProperty('--connector-vh',(frame.clientHeight / 100) + 'px'); };
    sizeFrame();
    window.addEventListener('resize',sizeFrame);

    // Donor display names, provider titles ("<TITLE> Settings") and service groups, limited to chim's drivers.
    const families = {
        'llm-connector': {noun:'LLM',names:{openaijson:'OpenAI JSON',openrouterjson:'OpenRouter JSON'},groups:[['',null]]},
        'tts-connector': {noun:'TTS',
            names:{pockettts:'PocketTTS',chatterbox:'Chatterbox','xtts-fastapi':'XTTS',higgs:'Higgs TTS 3',omnivoice:'OmniVoice',cartesia:'Cartesia',inworld:'Inworld'},
            titles:{pockettts:'POCKETTTS',chatterbox:'CHATTERBOX','xtts-fastapi':'XTTSFASTAPI',higgs:'HIGGS',omnivoice:'OMNIVOICE',cartesia:'CARTESIA',inworld:'INWORLD'},
            groups:[['Recommended',['pockettts','chatterbox','xtts-fastapi','higgs','omnivoice','cartesia','inworld']],['Others',null]],
            urlDrivers:['pockettts','chatterbox','xtts-fastapi','higgs','omnivoice'],keyDrivers:['cartesia','inworld'],
            help:{label:'This label appears in profile and player connector pickers.',driver:'The provider driver this connector loads at runtime.',
                url:'Used for providers that expose a local or remote HTTP endpoint.',api_badge_id:'Cloud TTS providers require an API key.',
                voice_field:'The NPC voice value this connector sends to the provider.'},
            noKey:'No API key selected. Some services require a key.',empty:'This TTS provider does not have any connector-level settings to configure here.'},
        'stt-connector': {noun:'STT',
            names:{openai:'Whisper',localwhisper:'Local Whisper',inworld:'Inworld',deepgram:'Deepgram'},
            titles:{openai:'WHISPER',localwhisper:'LOCALWHISPER',inworld:'INWORLD',deepgram:'DEEPGRAM'},
            groups:[['Recommended',['deepgram']],['Other Services',null]],
            keyDrivers:['openai','deepgram','inworld'],
            help:{label:'This label appears in Settings when you choose the connector speech input uses.',driver:'Choose the speech-to-text backend this connector loads.',
                url:'Address of your STT server.',api_badge_id:'Cloud STT services require an API key from the API Keys page.'},
            noKey:'No API key selected. Some STT services require one.',empty:'This STT provider does not have connector-level settings to configure here.'},
        'itt-connector': {noun:'ITT',
            names:{openrouter:'OpenRouter',openai:'OpenAI',local:'Custom'},
            groups:[['Recommended',['openrouter']],['Local / Self-Hosted',['local']],['Other Services',null]],
            keyDrivers:['openrouter','openai'],
            help:{label:'This label appears in Settings and profile vision pickers.',driver:'Choose the image-to-text backend this connector loads.',
                url:'Chat-completions URL of the service.'},
            noKey:'No API key selected. Some ITT services require one.',empty:'This ITT provider does not have connector-level settings to configure here.'},
    };
    const fam = families[entity];
    const displayName = (driver) => fam.names?.[driver] || driver;
    const providerTitle = (driver) => fam.titles?.[driver] || displayName(driver);
    const groupDrivers = (drivers) => {
        const rest = new Set(drivers);
        const groups = fam.groups.map(([label,order]) => [label,order ? order.filter((driver) => rest.has(driver)) : null]);
        for (const [,order] of groups) for (const driver of order || []) rest.delete(driver);
        return groups.map(([label,order]) => [label,order || [...rest]]).filter(([,order]) => order.length);
    };
    const fieldLabel = (name) => ({API_KEY:'API Key',URL:'URL',url:'URL',MODEL_ID:'Model ID'})[name]
        || name.replace(/[_-]+/g,' ').trim().toLowerCase().replace(/\b\w/g,(c) => c.toUpperCase());

    // LLM service tiles in donor order. A tile is offered only when its driver runs here.
    const llmServices = [
        {id:'dwemerdistro',icon:'llm-icon-dwemerdistro.webp',name:'DwemerDistro LLM Studio',local:true,driver:'openaijson',url:'http://127.0.0.1:1234/v1/chat/completions',jsonOff:true,
            note:'Type the ID of a model loaded in LLM Studio; no API key is needed.',manager:true},
        // tos: show the donor's terms-of-service warning (updateSignupLink showTosWarning; Google has no driver here).
        {id:'openrouter',icon:'llm-icon-openrouter.jpg',name:'OpenRouter',driver:'openrouterjson',url:'https://openrouter.ai/api/v1/chat/completions',signup:'https://openrouter.ai/keys',tos:true},
        {id:'openai',icon:'llm-icon-openai.jpg',name:'OpenAI',driver:'openaijson',url:'https://api.openai.com/v1/chat/completions',signup:'https://platform.openai.com/signup',tos:true},
        {id:'groq',icon:'llm-icon-groq.jpg',name:'Groq',driver:'openaijson',url:'https://api.groq.com/openai/v1/chat/completions',signup:'https://console.groq.com/keys',
            note:'Groq runs through the OpenAI-compatible driver.'},
        {id:'google',icon:'llm-icon-google.jpg',name:'Google Gemini',driver:'openaijson',url:'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions',signup:'https://aistudio.google.com/apikey',tos:true,
            note:'Gemini runs through its OpenAI-compatible endpoint. Type a Gemini model ID and choose the badge that holds your Google AI Studio key.'},
        {id:'koboldcpp',icon:'llm-icon-koboldcpp.jpg',name:'KoboldCpp',local:true,driver:'openaijson',url:'http://127.0.0.1:5001/v1/chat/completions',jsonOff:true,
            note:'KoboldCpp runs through its OpenAI-compatible endpoint; no API key is needed. Type the loaded model name.'},
        {id:'llamacpp',mono:'Ll',hue:220,sat:12,localMark:true,name:'llama.cpp',local:true,driver:'openaijson',url:'http://127.0.0.1:8080/v1/chat/completions',jsonOff:true,
            note:'llama-server runs through its OpenAI-compatible endpoint; no API key is needed. Type the loaded model name.'},
        {id:'nanogpt',icon:'llm-icon-nanogpt.jpg',name:'Nano-GPT',driver:'openaijson',url:'https://api.nano-gpt.com/api/v1/chat/completions',signup:'https://nano-gpt.com/',jsonOff:true},
        {id:'ploofy',icon:'llm-icon-ploofy.png',name:'Ploofy',driver:'openaijson',url:'https://ploofy.ai/llm/v1/chat/completions',signup:'https://ploofy.ai/portal#api-key-card',jsonOff:true},
        {id:'custom',icon:'llm-icon-custom.jpg',name:'Custom'},
    ];
    // Which tile an endpoint stands for (driver only decides when no endpoint is saved). Shared with the workbench list icons.
    const llmServiceFor = (endpoint,driverName) => {
        const lower = String(endpoint || '').trim().toLowerCase();
        if (!lower) return driverName === 'openrouterjson' ? 'openrouter' : 'custom';
        for (const [needle,found] of [['openai.com','openai'],['openrouter.ai','openrouter'],['groq.com','groq'],['generativelanguage.googleapis.com','google'],['127.0.0.1:5001','koboldcpp'],['localhost:5001','koboldcpp'],['127.0.0.1:8080','llamacpp'],['localhost:8080','llamacpp'],['nano-gpt.com','nanogpt'],['ploofy.ai','ploofy'],['127.0.0.1:1234','dwemerdistro'],['localhost:1234','dwemerdistro']]) if (lower.includes(needle)) return found;
        return 'custom';
    };
    if (isLlm) { root.llmServices = llmServices; root.llmServiceFor = llmServiceFor; }
    // Named setups for new STT/ITT connectors: they fill only the endpoint, driver and metadata defaults.
    const localChat = 'http://127.0.0.1:1234/v1/chat/completions';
    const presets = {
        'itt-connector': [
            {id:'local',name:'LLM Studio (local vision)',values:{label:'Local vision',driver:'local',url:localChat},
                note:'Filled the local LLM Studio endpoint. Type the ID of a loaded vision model under Model; no API key is needed.'},
            {id:'nanogpt',name:'Nano-GPT vision',values:{label:'Nano-GPT vision',driver:'openai',url:'https://api.nano-gpt.com/api/v1/chat/completions'},
                note:'Filled the Nano-GPT endpoint. Type a vision-capable model ID under Model and choose the badge that holds your Nano-GPT key.'},
            {id:'llamacpp',name:'llama.cpp (local)',values:{label:'llama.cpp vision',driver:'llamacpp',url:'http://127.0.0.1:8007'},
                note:'Filled the original CHIM llama.cpp address. Start llama-server with a multimodal model; no model name or key is needed.'},
        ],
        'stt-connector': [
            {id:'deepgram',name:'Deepgram',values:{label:'Deepgram',driver:'deepgram',url:'https://api.deepgram.com/v1/listen'},metadata:{model:'nova-3'},
                note:'Filled the Deepgram endpoint with the nova-3 model. Choose the badge that holds your Deepgram key; a language is optional.'},
        ],
    }[entity] || [];
    // The dedicated ITT editor shares the existing named setups without starting the generic editor.
    if (isItt && document.currentScript?.hasAttribute('data-itt-presets')) {
        root.ittPresets = presets;
        return;
    }

    // Donor slider ranges, display defaults and tips (llm_connectors.php $ranges, $displayDefaults, $tips).
    const ranges = {temperature:[0,2,0.01,1],presence_penalty:[-2,2,0.01,0],frequency_penalty:[-2,2,0.01,0],repetition_penalty:[0,2,0.01,1],
        top_p:[0,1,0.01,0],top_k:[0,100,1,0],min_p:[0,1,0.01,0],top_a:[0,1,0.01,0]};
    const tips = {max_tokens:'Maximum tokens the model can generate for a response. Higher = longer answers; may increase cost/latency. [>= 0]',
        temperature:'Controls randomness; higher = more creative, lower = more focused. [0-2]',presence_penalty:'Reduces repetition by discouraging repeated topics. [(-2)-2]',
        frequency_penalty:'Reduces repeated words or phrases. [0-2]',repetition_penalty:'Stops the model from repeating itself. [0-2]',
        top_p:'Chooses tokens with a combined probability up to p. [0-1]',top_k:'Picks from the top k most likely words. [0-100]',
        min_p:'Ignore words with very low probability. [0-1]',top_a:'Adjusts word probabilities for better balance. [0-1]',
        reasoning_model:'Fixes reasoning only models so they do not output <think> and <answer> tags. May be slower then regular models.',
        enforce_json:'Force responses to be strict JSON. Non‑JSON output may be rejected or auto‑retried.',
        json_schema:'Guide/validate the JSON structure with a schema. Best used with Enforce JSON.',
        prefill_json:'Send a starter JSON object to steer field names/shape in the response.',
        turbo:'Sends each streamed reply to the three fastest providers of this model at once and keeps the first that answers. Cuts long waits; a provider that loses the race may still bill the prompt. On Nano-GPT, choosing providers bills pay-as-you-go, outside a subscription.'};
    // Same lists as OpenRouterJsonDriver::REASONING_EFFORTS and REASONING_MODES.
    const reasoningEfforts = ['none','minimal','low','medium','high','xhigh'];
    const reasoningTips = {enabled:'On turns reasoning on with the model defaults (medium effort). Off turns it off.',
        effort:'How hard the model thinks. Not every model offers every level. Ignored when Reasoning Max Tokens is set.',
        max_tokens:'Caps the reasoning tokens directly. Best on Anthropic, Gemini and Qwen thinking models; on effort-only models OpenRouter turns it into an effort level. Wins over Effort.',
        exclude:'Hide runs and bills the reasoning but leaves its text out of the reply. CHIM never uses that text, so hiding only saves traffic. Default follows Reasoning Model Fix.',
        off_up_to_max_tokens:'Turns reasoning off for requests whose Max Tokens is this number or lower. Hidden reasoning counts toward Max Tokens and can leave short replies empty. Blank keeps reasoning on every request.',
        mode:'pro sends supported models to their deeper multi-pass -pro variant. Slower and dearer.'};
    const flagLabels = {reasoning_model:'Reasoning Model Fix',enforce_json:'Enforce JSON',json_schema:'JSON Schema',prefill_json:'Prefill JSON',turbo:'Turbo'};
    const advancedNames = ['presence_penalty','frequency_penalty','repetition_penalty','top_p','top_k','min_p','top_a'];
    // Known decision models from the server (DecisionModelCatalog) and the legacy alias, filled by render() from /_setup.
    let decisionModels = [];
    let decisionAlias = '';
    // Same rule as LLMWrapper::isDecisionOnly(): a known decision model or the legacy alias, any HTTPS URL ending in
    // /decisions, or the legacy OpenRouter decisions endpoint.
    const decisionOnly = (model,endpoint) => {
        const id = String(model || '').trim().toLowerCase();
        if ((decisionAlias !== '' && id === decisionAlias) || decisionModels.some((entry) => entry.id === id)) return true;
        try {
            const parts = new URL(String(endpoint || '').trim());
            return (parts.protocol === 'https:' && /\/decisions\/?$/i.test(parts.pathname))
                || (parts.hostname.toLowerCase() === 'openrouter.ai' && parts.pathname === '/api/alpha/decisions');
        } catch { return false; }
    };
    // Plain-English problem with a decision connector's URL or model, or '' (same rules as DecisionModelDriver).
    const decisionProblem = (model,endpoint) => {
        let parts;
        try { parts = new URL(String(endpoint || '').trim()); } catch { return 'Enter the service’s decisions URL. It must start with https:// and end in /decisions.'; }
        const loopback = parts.protocol === 'http:' && ['127.0.0.1','localhost','[::1]'].includes(parts.hostname);
        const https = parts.protocol === 'https:';
        if ((!https && !loopback) || parts.username || parts.password || parts.hash) return 'The decisions URL must start with https:// and end in /decisions, without a password or #part.';
        if (!/\/decisions\/?$/i.test(parts.pathname) && !(https && parts.hostname.toLowerCase() === 'openrouter.ai')) return 'The decisions URL must end in /decisions.';
        const id = String(model || '').trim();
        if (id !== '' && !/^[^\x00-\x20\x7f]{1,200}$/.test(id)) return 'Model IDs have no spaces and are at most 200 characters.';
        return '';
    };
    // The editor's note on a decision model: its context size, or that an unlisted model is sent as typed.
    const decisionModelNote = (model) => {
        const id = String(model || '').trim().toLowerCase();
        if (id === '' || (decisionAlias !== '' && id === decisionAlias)) return 'No model chosen: the default decision model is used.';
        const known = decisionModels.find((entry) => entry.id === id);
        if (!known) return 'Not a model CHIM knows: it is sent exactly as typed. Requests over 16 KB are refused.';
        return known.small_context ? `${known.label} reads only about 1,800 tokens. A larger game state is refused and the usual fallback is used.` : known.label + '.';
    };
    // Decision services with a known decisions URL; the key is the badge chosen on the connector.
    const decisionPresets = [
        {id:'openrouter',name:'OpenRouter',values:{label:'OpenRouter decisions',url:'https://openrouter.ai/api/alpha/decisions',driver:'openrouterjson',service:'openrouter'}},
        {id:'nanogpt',name:'Nano-GPT',values:{label:'Nano-GPT decisions',url:'https://api.nano-gpt.com/api/v1/decisions',driver:'openaijson',service:'nanogpt'}},
        {id:'other',name:'Other service',values:{label:'Decisions',url:'https://',driver:'openaijson',service:'custom'}},
    ];
    // The donor dwemerdistro_connector.js "Open LLM Studio" link: the DwemerDistro dashboard on port 8081 of this host.
    const studioUrl = () => { const link = new URL(window.location.href); link.port = '8081'; link.pathname = '/Dwemer-Dashboard/lmstudio.php'; link.search = ''; link.hash = ''; return link.href; };

    const api = async (path, body, method = 'PATCH') => {
        const response = await fetch(root.dataset.apiBase + '/' + entity + path, {cache:'no-store',headers:{Accept:'application/json',...(body ? {'Content-Type':'application/json'} : {})},...(body ? {method,body:JSON.stringify(body)} : {})});
        const data = await response.json();
        if (!response.ok) throw Object.assign(new Error(data.error || 'The connector could not be loaded or saved.'),{status:response.status});
        return data;
    };
    // One read-only setting per family; its response also carries the global connector assignments (Settings owns them).
    // LLM reads the active chat mode, whose response names the active dialogue model ("Default dialogue model").
    const assignmentKey = {'llm-connector':'llm.conversation_mode','tts-connector':'tts.npc_connector_id',
        'stt-connector':'stt.connector_id','itt-connector':'vision.connector_id'}[entity];
    const family = entity.replace('-connector','');
    const readAssignments = async () => {
        try {
            // Optional: give up after a few seconds so the page never waits on it.
            const response = await fetch(root.dataset.apiBase + '/config/' + encodeURIComponent(assignmentKey),{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(4000)});
            const data = response.ok ? await response.json() : null;
            return data && typeof data.item === 'object' && data.connectors && typeof data.connectors === 'object' ? data : null;
        } catch { return null; }
    };
    window.addEventListener('beforeunload',(event) => { if (dirty || pending || uncertain) event.preventDefault(); });
    window.addEventListener('pagehide',(event) => { if (!event.persisted) disposed = true; });

    // Missing (a saved ID that no longer exists), Off and an untouched default are told apart.
    const activeState = (assigned) => {
        if (!assigned) return null;
        const entry = assigned.connectors?.[isStt ? 'Speech input' : 'Default vision'];
        const saved = assigned.item?.source !== 'default';
        const value = assigned.item?.value;
        if (isStt) {
            if (validId(value)) return {id:value,missing:entry?.missing === true,saved};
            return {off:true,saved};
        }
        if (!entry) return null;
        if (entry.source === 'disabled' || !validId(entry.connector_id)) return {off:true,saved};
        return {id:entry.connector_id,missing:entry.missing === true,saved};
    };
    const renderSummary = (active,activeLabel,failed) => {
        if (!summaryBox) return;
        const lead = isStt ? 'This page edits STT connector records. Settings chooses the one speech input uses.'
            : 'This page edits ITT connector records. Settings chooses the one default vision uses.';
        const what = isStt ? 'Speech input' : 'Default vision';
        let state;
        if (!active) state = 'The connector in use could not be read.';
        else if (active.off) state = active.saved ? `<strong>${what}: Off</strong> (saved in Settings). These connectors stay configured.`
            : `<strong>${what}: Off</strong> (default). Nothing has been chosen in Settings yet.`;
        else if (active.missing) state = `<strong>${what}: missing connector</strong>. That record no longer exists; choose another${isStt ? ' or Off' : ''} in Settings.`;
        else state = `<strong>${what}: ${escape(activeLabel || 'Unnamed connector')}</strong>, chosen in Settings.`
            + (failed ? ' It could not be opened; select it below or reload.' : '');
        const profiles = isItt ? ` · <a href="${escape(url({tab:'profiles'}))}">Profiles</a>` : '';
        summaryBox.innerHTML = `${escape(lead)}<br>${state} <a href="${escape(settingsUrl)}">Choose in Settings</a>${profiles}`;
    };

    // Global assignments of this family, by connector ID.
    const usesFrom = (assigned) => {
        const uses = new Map();
        for (const [name,entry] of Object.entries(assigned?.connectors || {})) {
            if (entry?.type !== family || !validId(entry.connector_id) || entry.missing) continue;
            uses.set(entry.connector_id,[...(uses.get(entry.connector_id) || []),name + (entry.enabled === false ? ' (Off)' : '')]);
        }
        return uses;
    };
    // Keep personal stars separate from the shared connector settings. Store only saved record IDs.
    const favoriteKey = 'chim.llm.favorites:' + root.dataset.apiBase;
    const favorites = new Set();
    if (isLlm) {
        try {
            const ids = JSON.parse(localStorage.getItem(favoriteKey) || '[]');
            if (Array.isArray(ids)) ids.filter(validId).forEach((id) => favorites.add(id));
        } catch { /* Storage may be disabled. Stars still work until navigation. */ }
    }
    const cardHtml = (record,currentId,uses) => {
        const active = record.id === currentId;
        const link = `href="${escape(listUrl({record:String(record.id)}))}"${active ? ' aria-current="page"' : ''}`;
        const used = uses.get(record.id);
        const known = !record.driver || serverDrivers.includes(record.driver);
        if (isLlm) {
            return `<div class="conn-li${active ? ' active' : ''}" data-id="${record.id}" data-label="${escape(record.label || '')}">
                <div class="head">
                    <button type="button" class="llm-star" aria-pressed="${favorites.has(record.id)}" aria-label="Favorite ${escape(record.label || record.model || record.id)}" title="Favorite In This Browser"></button>
                    <a class="conn-link title" ${link}>${escape((record.label || (record.model || record.driver ? 'Unnamed · ' + (record.model || record.driver) : 'Unnamed connector')))}</a><div class="badge" data-cw-service data-driver="${escape(record.driver || '')}" data-url="${escape(record.url || '')}" data-known="${known ? 1 : 0}">${escape(record.driver || '')}</div></div>
                ${record.model && record.model !== record.label ? `<div class="sub">${escape(record.model)}</div>` : ''}
                ${used ? `<div class="sub conn-usage in-use">Settings: ${escape(used.join(' · '))}</div>` : ''}
            </div>`;
        }
        const model = typeof record.metadata?.model === 'string' ? record.metadata.model : '';
        const badge = (isTts ? displayName(record.driver || '') : providerTitle(record.driver || '')) + (known ? '' : ' (unavailable)');
        const sub = isTts ? record.url || '' : model || record.url || displayName(record.driver || '');
        return `<div class="conn-card${active ? ' active' : ''}" data-id="${record.id}">
            <div class="conn-head"><a class="conn-link conn-name" ${link}>${escape((record.label || (record.model || record.driver ? 'Unnamed · ' + (record.model || record.driver) : 'Unnamed connector')))}</a>${record.driver ? `<div class="conn-badge" data-cw-service data-driver="${escape(record.driver)}" data-url="${escape(record.url || '')}" data-known="${known ? 1 : 0}" data-name="${escape(displayName(record.driver))}">${escape(badge)}</div>` : ''}</div>
            ${sub ? `<div class="conn-sub">${escape(sub)}</div>` : ''}
            ${used ? `<div class="conn-usage in-use">${single ? 'In use: ' : 'Settings: '}${escape(used.join(' · '))}</div>` : ''}
        </div>`;
    };
    // Filter the whole LLM catalog in place so typing or starring never reloads an unsaved editor.
    const bindLlmFilters = (items,search) => {
        const form = search.form;
        const clear = form.querySelector('button');
        clear.type = 'button';
        clear.textContent = 'Clear';
        clear.setAttribute('aria-label','Clear Filters');
        search.placeholder = 'Search Name Or Model';
        form.insertAdjacentHTML('afterend',`<div class="list-filters llm-filters">
            <select aria-label="Filter By Model Maker Or Service"><option value="">All Models</option></select>
            <button type="button" class="btn-secondary" aria-pressed="false">★ Favorites</button>
        </div>`);
        const service = form.nextElementSibling.querySelector('select');
        const starred = form.nextElementSibling.querySelector('button');
        const records = new Map();
        const cards = [...listBox.querySelectorAll('.conn-li')];
        const empty = document.createElement('p');
        empty.className = 'connector-list-status';
        empty.setAttribute('role','status');
        listBox.append(empty);
        // Routed model IDs include the maker (e.g. google/gemma) even when every connector uses one service.
        const index = (item) => {
            const source = llmServiceFor(item.url,item.driver);
            const maker = item.model?.match(/^([^/]+)\//)?.[1].toLowerCase();
            const name = llmServices.find((entry) => entry.id === source)?.name;
            const text = [item.label,item.model,item.provider,item.driver,name].join(' ').toLowerCase();
            records.set(item.id,{source,maker,text});
        };
        items.forEach(index);
        const updateOptions = (selected) => {
            const rows = [...records.values()];
            const makers = [...new Set(rows.map((row) => row.maker).filter(Boolean))].sort();
            const sources = new Set(rows.map((row) => row.source));
            service.replaceChildren(service.options[0]);
            if (makers.length) {
                const group = document.createElement('optgroup');
                group.label = 'Model Makers';
                for (const maker of makers) group.append(new Option(maker,'maker:' + maker));
                service.append(group);
            }
            if (sources.size > 1) {
                const group = document.createElement('optgroup');
                group.label = 'Services';
                for (const entry of llmServices) {
                    if (sources.has(entry.id)) group.append(new Option(entry.name,entry.id));
                }
                service.append(group);
            }
            service.disabled = service.length === 1;
            service.value = selected || '';
            if (service.selectedIndex < 0) service.selectedIndex = 0;
        };
        updateOptions(params.get('filter'));
        starred.setAttribute('aria-pressed',String(params.get('favorites') === '1'));
        const apply = () => {
            const onlyFavorites = starred.getAttribute('aria-pressed') === 'true';
            const words = search.value.trim().toLowerCase().split(/\s+/);
            const current = new URL(window.location.href);
            for (const [key,value] of Object.entries({q:search.value.trim(),filter:service.value,favorites:onlyFavorites ? '1' : ''})) {
                if (value) {
                    filters.set(key,value);
                    current.searchParams.set(key,value);
                } else {
                    filters.delete(key);
                    current.searchParams.delete(key);
                }
            }
            if (current.href !== window.location.href) window.history.replaceState(window.history.state,'',current);
            clear.disabled = !filters.size;
            let count = 0;
            for (const card of cards) {
                const id = Number(card.dataset.id);
                const {source,maker,text} = records.get(id);
                const matches = !service.value || service.value === source || service.value === 'maker:' + maker;
                card.hidden = (onlyFavorites && !favorites.has(id)) || !matches || !words.every((word) => text.includes(word));
                if (!card.hidden) {
                    count++;
                    card.querySelector('.conn-link').href = listUrl({record:id});
                }
            }
            empty.hidden = count > 0;
            empty.textContent = onlyFavorites && filters.size === 1 ? 'No favorites yet. Select a star to add one.' : 'No connectors match these filters.';
        };
        form.addEventListener('submit',(event) => event.preventDefault());
        search.addEventListener('input',apply);
        service.addEventListener('change',apply);
        starred.addEventListener('click',() => {
            starred.setAttribute('aria-pressed',String(!filters.has('favorites')));
            apply();
        });
        clear.addEventListener('click',() => {
            search.value = service.value = '';
            starred.setAttribute('aria-pressed','false');
            apply();
            search.focus();
        });
        listBox.addEventListener('click',(event) => {
            const star = event.target.closest('.llm-star');
            if (!star) return;
            const card = star.closest('.conn-li');
            const id = Number(card.dataset.id);
            if (favorites.has(id)) favorites.delete(id); else favorites.add(id);
            star.setAttribute('aria-pressed',String(favorites.has(id)));
            try { localStorage.setItem(favoriteKey,JSON.stringify([...favorites])); }
            catch { transferStatus.textContent = 'This browser could not save favorites. Changes last until you leave this page.'; }
            if (filters.has('favorites')) {
                apply();
                if (card.hidden) starred.focus();
            }
        });
        apply();
        return (saved) => {
            index(saved);
            updateOptions(service.value);
            apply();
        };
    };
    let updateLlmFilters;
    const renderList = (list,currentId,uses) => {
        const items = isLlm ? [...list.items].sort((a,b) => (a.label || '').toLowerCase().localeCompare((b.label || '').toLowerCase())) : list.items;
        let html = '';
        if (single) {
            // Donor STT/ITT group service cards under group titles; chim lists its records under the same groups.
            const byDriver = new Map();
            for (const record of items) byDriver.set(record.driver || '',[...(byDriver.get(record.driver || '') || []),record]);
            for (const [label,drivers] of groupDrivers([...byDriver.keys()])) {
                html += `<div class="group-title">${escape(label)}</div>` + drivers.flatMap((driver) => byDriver.get(driver)).map((record) => cardHtml(record,currentId,uses)).join('');
            }
        } else html = items.map((record) => cardHtml(record,currentId,uses)).join('');
        const total = Number(list.total) || 0;
        // Say why the list is empty; a search or a stale page offset each has its own way back.
        const empty = list.items.length ? ''
            : offset > 0 ? `<p class="connector-list-status">No connectors on this page. <a href="${escape(url({...(query ? {q:query} : {}),...(validId(currentId) ? {record:String(currentId)} : {})}))}">First page</a></p>`
            : query ? `<p class="connector-list-status">No connectors match “${escape(query)}”. <a href="${escape(url(validId(currentId) ? {record:String(currentId)} : {}))}">Clear search</a></p>`
            : '<p class="connector-list-status">No connectors yet. Choose New to add one.</p>';
        listBox.innerHTML = html + empty;
        listBox.removeAttribute('aria-busy');
        const hasPrev = offset > 0, hasNext = offset + list.items.length < total;
        const pages = `<div class="pages">${hasPrev ? `<a href="${escape(url({...(query ? {q:query} : {}),offset:String(Math.max(0,offset - 50))}))}">Previous</a>` : '<span></span>'}${hasNext ? `<a href="${escape(url({...(query ? {q:query} : {}),offset:String(offset + 50)}))}">Next</a>` : ''}</div>`;
        // The LLM sidebar footer carries only Previous/Next, and only when there is another page.
        listFoot.hidden = isLlm && !hasPrev && !hasNext;
        listFoot.innerHTML = isLlm ? (listFoot.hidden ? '' : pages)
            : `<p>${total} ${total === 1 ? 'connector' : 'connectors'}${query ? ' found' : ''}</p>`
            + pages
            + `<p>${single ? '' : `<a href="${escape(settingsUrl)}">Assign in Settings</a> · `}<a href="${escape(root.dataset.uiBase)}/entity/${escape(entity)}">Open existing editor</a></p>`;
        // The open connector stays visible in the scrolling list (the page itself does not move); card heights
        // change once the MagicCards font loads, so check again then.
        revealActive();
        document.fonts?.ready.then(revealActive);
    };
    const revealActive = () => {
        const activeCard = listBox.querySelector('.active');
        if (!activeCard) return;
        const top = activeCard.getBoundingClientRect().top - listBox.getBoundingClientRect().top + listBox.scrollTop;
        if (top < listBox.scrollTop || top + activeCard.offsetHeight > listBox.scrollTop + listBox.clientHeight) listBox.scrollTop = top - 8;
    };
    const decorateUses = (uses) => {
        for (const card of listBox.querySelectorAll('[data-id]')) {
            const used = uses.get(Number(card.dataset.id));
            if (!used || card.querySelector('.conn-usage')) continue;
            const line = document.createElement('div');
            line.className = isLlm ? 'sub conn-usage in-use' : 'conn-usage in-use';
            line.textContent = (single ? 'In use: ' : 'Settings: ') + used.join(' · ');
            if (isLlm) card.append(line);
            else (card.querySelector('.conn-sub') || card.querySelector('.conn-head'))?.after(line);
        }
        revealActive();
    };

    // Shared locks: while a write is in flight or its outcome is unknown, no other write may start.
    const lockable = () => root.querySelectorAll('#connector-form :is(input,select,textarea,button), [data-card-delete], [data-card-clone], [data-import], [data-export]');
    const runLocked = async (work) => {
        const locks = [...lockable()].map((control) => [control,control.disabled]);
        pending = true;
        root.dataset.connectorBusy = '1';
        for (const [control] of locks) control.disabled = true;
        try { return await work(); }
        finally {
            pending = false;
            root.dataset.connectorBusy = uncertain ? '1' : '';
            if (!disposed) for (const [control,disabled] of locks) if (control.isConnected) control.disabled = disabled || (uncertain && !control.matches('#connector-form :is(input,select,textarea)'));
            root.dispatchEvent(new Event('connector-unlocked'));
        }
    };
    // Clone the saved writable columns; credentials stay shared and the open draft is untouched.
    const cloneRecord = async (sourceId,status) => {
        if (pending || uncertain) return;
        status.textContent = 'Cloning saved connector…';
        await runLocked(async () => {
            try {
                const fresh = (await api('/' + sourceId)).item;
                const values = Object.fromEntries(schemaCache.fields.filter((field) => field.writable_on_create && !field.generated && !field.write_only && Object.hasOwn(fresh,field.name)).map((field) => [field.name,fresh[field.name]]));
                values.label = (fresh.label || 'Connector') + ' Copy';
                const result = await api('',values,'POST');
                if (!validId(result.item?.id)) throw new Error('Invalid clone response.');
                if (disposed) return;
                status.textContent = `Saved “${fresh.label || 'Connector'}” cloned. Unsaved edits were not copied. `;
                const link = document.createElement('a');
                link.href = isLlm ? url({record:result.item.id}) : listUrl({record:String(result.item.id)});
                link.textContent = 'Open cloned connector';
                status.append(link);
                // A copy has no star and may be hidden by the source filters. Keep unsaved drafts open.
                if (isLlm && !dirty) window.location.assign(link.href);
            } catch (error) {
                uncertain = !error.status || error.status >= 500;
                status.textContent = uncertain ? 'Clone outcome unknown. Reload the connector list before trying again. No automatic retry.' : error.message;
            }
        });
    };
    // Donor confirm() for Delete, as a dialog: Escape and Cancel close it and focus returns to the button that opened it.
    const openDelete = ({targetId,label,opener,draftNote,onDeleted}) => {
        if (pending || uncertain) return;
        const dialog = document.createElement('dialog');
        dialog.className = 'connector-action-dialog connector-delete-dialog';
        dialog.setAttribute('aria-labelledby','connector-delete-title');
        dialog.innerHTML = '<form><h2 id="connector-delete-title">Delete connector</h2><p data-question></p><p>Deletion cannot be undone. A connector still referenced by a profile or setting cannot be deleted.</p><p role="status"></p><div class="btn-row"><button type="button" class="btn-cancel">Cancel</button><button type="submit" class="btn-danger">Delete connector</button></div></form>';
        dialog.querySelector('[data-question]').textContent = `Are you sure you want to delete “${label || 'Connector #' + targetId}”?${draftNote ? ' Unsaved edits will be discarded only if deletion succeeds.' : ''}`;
        const cancel = dialog.querySelector('.btn-cancel');
        const submit = dialog.querySelector('[type=submit]');
        const status = dialog.querySelector('[role=status]');
        let deleted = false;
        const dismiss = () => { if (!pending) dialog.close(); };
        cancel.addEventListener('click',dismiss);
        chimFrameDialog(dialog,{foot:dialog.querySelector('.btn-row'),cancel});
        dialog.addEventListener('cancel',(event) => { event.preventDefault(); dismiss(); });
        dialog.addEventListener('close',() => { dialog.remove(); if (!deleted && opener?.isConnected) opener.focus(); },{once:true});
        dialog.querySelector('form').addEventListener('submit',async (event) => {
            event.preventDefault();
            if (pending || uncertain) return;
            cancel.disabled = submit.disabled = true;
            status.textContent = 'Deleting…';
            await runLocked(async () => {
                try {
                    const result = await api('/' + targetId,{},'DELETE');
                    if (result.deleted !== true) throw new Error('Invalid deletion response.');
                    if (disposed) return;
                    deleted = true;
                    dialog.close();
                    onDeleted();
                } catch (error) {
                    uncertain = !error.status || error.status >= 500;
                    status.textContent = uncertain ? 'Deletion outcome unknown. Close and reload the connector list to check. Do not retry.' : error.message;
                } finally {
                    if (!deleted) { submit.disabled = uncertain; cancel.disabled = false; }
                }
            });
        });
        root.append(dialog);
        dialog.showModal();
        cancel.focus();
    };
    let schemaCache = null;
    let serverDrivers = [];

    const render = async () => {
        const assignedPromise = readAssignments();
        const [schema,setup,list] = await Promise.all([
            api('/_schema'),api('/_setup'),api(isLlm ? '?limit=500' : '?' + new URLSearchParams({limit:'50',offset:String(offset),q:query})),
        ]);
        while (isLlm && list.items.length < list.total && !disposed) {
            const page = await api('?limit=500&offset=' + list.items.length);
            if (!page.items.length) break;
            list.items.push(...page.items);
            list.total = page.total;
        }
        schemaCache = schema;
        serverDrivers = Array.isArray(setup.drivers) ? setup.drivers : [];
        decisionModels = Array.isArray(setup.decision_models) ? setup.decision_models.filter((entry) => typeof entry?.id === 'string') : [];
        decisionAlias = typeof setup.decision_alias === 'string' ? setup.decision_alias : '';
        root.connectorDrivers = serverDrivers;
        const search = root.querySelector('.list-filters input[name=q]');
        if (search) search.value = query;
        // Like the original single STT/ITT page, a plain visit opens the connector in use; the catalog stays beside it.
        const plain = !creating && !params.has('record') && !params.has('q') && !params.has('offset');
        let assigned = null;
        let active = null;
        if (isStt || isItt) {
            assigned = await assignedPromise;
            active = activeState(assigned);
        }
        const autoOpen = plain && Boolean(active?.id) && !active.missing;
        let id = creating ? null : autoOpen ? active.id : params.has('record') ? requested : null;
        let item = {};
        let openError = null;
        if (params.has('record') && !creating && !validId(requested)) openError = {status:404};
        else if (id) {
            try {
                item = (await api('/' + id)).item;
                if (!validId(item?.id) || item.id !== id) throw new Error('Invalid connector response. Reload to check the requested record.');
            } catch (error) { openError = error; item = {}; }
        }
        if (disposed) return;
        if (openError) id = null;
        if (autoOpen && id) window.history.replaceState(window.history.state,'',url({record:String(id)}));
        const uses = usesFrom(assigned);
        renderList(list,id,uses);
        if (isLlm && list.items.length) updateLlmFilters = bindLlmFilters(list.items,search);
        if (!(isStt || isItt)) assignedPromise.then((late) => { if (!disposed && late) decorateUses(usesFrom(late)); });
        if (isStt || isItt) {
            const activeLabel = active?.id ? list.items.find((record) => record.id === active.id)?.label || (active.id === item.id ? item.label : '') : '';
            renderSummary(active,activeLabel,autoOpen && Boolean(openError));
        }
        bindCards(id);
        if (window.ChimConnectorCSV && (isLlm || isTts)) {
            window.ChimConnectorCSV.bind(root,{api,schema,setup,url:listUrl,locked:() => pending || uncertain,
                importButton:root.querySelector('[data-import]'),status:transferStatus});
        }
        const placeholder = (title,body,links = '') => {
            content.innerHTML = isLlm ? `<div class="form-container wide-centered"><div class="connector-placeholder"><strong>${title}</strong><div>${body}</div>${links}</div></div>`
                : `<div class="placeholder"><strong>${title}</strong><p>${body}</p>${links}</div>`;
        };
        if (openError) {
            const notFound = openError.status === 404;
            const retry = autoOpen ? `<p><a href="${escape(url({record:String(active.id)}))}">Try opening it again</a></p>` : `<p><a href="${escape(listUrl())}">Open connector list</a></p>`;
            placeholder(autoOpen ? 'Could not open the connector in use' : notFound ? 'This connector could not be found.' : 'Could not open the connector editor.',
                autoOpen ? `The active connector could not be loaded. The list on the left still works.` : notFound ? 'It may have been deleted. Select another connector from the list.' : 'Select it again from the list or reload the page.',retry);
            content.querySelector('.placeholder, .connector-placeholder').setAttribute('role','alert');
            return;
        }
        if (!creating && !id) {
            placeholder('No connector selected','Choose a connector on the left, or New to add one.');
            return;
        }
        bindEditor({schema,setup,item,id});
    };

    // List cards: the whole card opens its connector (a real link); LLM cards also carry the donor Delete and Clone.
    const bindCards = (currentId) => {
        for (const card of listBox.querySelectorAll('.conn-li[data-id]')) {
            const cardId = Number(card.dataset.id);
            card.querySelector('[data-card-clone]')?.addEventListener('click',() => cloneRecord(cardId,transferStatus));
            card.querySelector('[data-card-delete]')?.addEventListener('click',(event) => openDelete({targetId:cardId,label:card.dataset.label,opener:event.currentTarget,
                draftNote:cardId === currentId && dirty,onDeleted:() => {
                    if (cardId === currentId) { dirty = false; window.location.assign(listUrl()); return; }
                    card.remove();
                    transferStatus.textContent = `“${card.dataset.label || 'Connector'}” deleted.`;
                }}));
        }
    };

    const bindEditor = ({schema,setup,item,id}) => {
        let currentId = id;
        const fields = schema.fields.filter((field) => !field.generated && !field.write_only && (id ? field.writable_on_update : field.writable_on_create));
        const has = (name) => fields.some((field) => field.name === name);
        const fieldOf = (name) => fields.find((field) => field.name === name);
        const placed = new Set();
        const value = (name) => item[name] ?? '';
        const help = (name) => fam.help?.[name] ? `<div class="field-help" id="help-${name}">${escape(fam.help[name])}</div>` : '';
        const described = (name) => fam.help?.[name] ? ` aria-describedby="help-${name}"` : '';
        const text = (name,type = 'text',extra = '') => { placed.add(name); return `<input type="${type}" id="c-${name}" name="${name}" value="${escape(value(name))}"${type === 'number' ? ' step="any"' : ''}${described(name)}${extra}>`; };
        const badges = [...setup.badges].sort((a,b) => String(a.label).toLowerCase().localeCompare(String(b.label).toLowerCase()));
        // Donor API key select: keys with a stored value first (🟢), then "— Missing Key —" and the empty records (🔴).
        const keySelect = () => {
            placed.add('api_badge_id');
            const stored = String(value('api_badge_id'));
            const known = badges.some((badge) => String(badge.id) === stored);
            const option = (badge) => `<option value="${badge.id}" data-empty="${badge.configured ? 0 : 1}"${String(badge.id) === stored ? ' selected' : ''}>${badge.configured ? '🟢 ' + escape(badge.label) : '🔴 ' + escape(badge.label) + ' — No key'}</option>`;
            const empty = badges.filter((badge) => !badge.configured);
            return `<select id="api_badge_id" name="api_badge_id" aria-describedby="api_key_notice${fam.help?.api_badge_id ? ' help-api_badge_id' : ''}"><option value="">Global default</option>`
                + (!known && stored !== '' ? `<option value="${escape(stored)}" selected>Missing shared key</option>` : '')
                + badges.filter((badge) => badge.configured).map(option).join('')
                + (empty.length ? '<option value="" disabled>— Missing Key —</option>' + empty.map(option).join('') : '') + '</select>'
                + '<div id="api_key_notice" class="api-key-notice" aria-live="polite"></div><div class="key-return"><a data-keys-link href="#">Manage API Keys</a></div>';
        };
        // Driver/service select; a stored driver this server does not run stays selected and is named as unavailable.
        const driverSelect = (grouped) => {
            placed.add('driver');
            const stored = String(value('driver'));
            const known = setup.drivers.includes(stored);
            const options = (drivers) => drivers.map((driver) => `<option value="${escape(driver)}"${driver === stored ? ' selected' : ''}>${escape(displayName(driver))}</option>`).join('');
            return `<select id="c-driver" name="driver"${described('driver')}><option value=""${stored === '' ? ' selected' : ''}>${isLlm ? 'Select driver' : 'Select service'}</option>`
                + (!known && stored !== '' ? `<option value="${escape(stored)}" selected>Unavailable: ${escape(displayName(stored))}</option>` : '')
                + (grouped ? groupDrivers(setup.drivers).map(([label,drivers]) => `<optgroup label="${escape(label)}">${options(drivers)}</optgroup>`).join('') : options(setup.drivers)) + '</select>';
        };
        // Fields this page has no dedicated control for still get one, inside the collapsible block.
        const genericInput = (field) => {
            placed.add(field.name);
            const stored = value(field.name);
            if (field.type === 'boolean') return `<select id="c-${field.name}" name="${field.name}">${field.nullable ? '<option value="">Default</option>' : ''}<option value="true"${stored === true ? ' selected' : ''}>On</option><option value="false"${stored === false ? ' selected' : ''}>Off</option></select>`;
            if (field.type === 'json') return `<textarea id="c-${field.name}" name="${field.name}" rows="8">${escape(stored === '' ? '' : JSON.stringify(stored,null,2))}</textarea>`;
            return text(field.name,['integer','number','decimal'].includes(field.type) ? 'number' : 'text');
        };
        const metadataBlock = () => {
            const meta = fieldOf('metadata');
            const rest = fields.filter((field) => !placed.has(field.name) && field.name !== 'metadata');
            if (!meta && !rest.length) return '';
            placed.add('metadata');
            return `<details class="collapsible connector-metadata"><summary class="collapsible-header">Metadata (JSON)</summary><div class="collapsible-content">
                ${meta ? `<div class="field-block"><label for="c-metadata">Metadata JSON</label><textarea id="c-metadata" name="metadata" rows="10" aria-describedby="help-metadata">${escape(value('metadata') === '' ? '' : JSON.stringify(value('metadata'),null,2))}</textarea><div class="field-help" id="help-metadata">Editing this object replaces the saved metadata. Other fields are saved only when changed.${isLlm ? ' The original server’s disable_streaming, remove_action_prompt, extra_parameters and extra_parameters_enabled options are kept here but this server does not apply them. reasoning holds the OpenRouter reasoning settings from the Reasoning box.' : ''}</div></div>` : ''}
                ${rest.map((field) => `<div class="field-block"><label for="c-${field.name}">${escape(fieldLabel(field.name))}</label>${genericInput(field)}</div>`).join('')}
            </div></details>`;
        };
        const testNote = isLlm ? `To test the connectors Settings assigns, use Test Global Connectors in <a href="${escape(url({tab:'settings',settings_tab:'global-connectors'}))}">Settings</a>.`
            : isTts ? `To hear this connector, audition a voice sample in <a href="${escape(root.dataset.uiBase)}/tts-studio">TTS Studio</a>.` : '';
        const readinessNote = `<div class="orm-note connector-readiness"><span data-readiness role="status" tabindex="-1">${id ? 'Checking saved configuration…' : 'Save the connector to check its stored configuration.'}</span><button type="button" class="btn-cancel" data-readiness-retry hidden>Retry</button>${testNote ? ' ' + testNote : ''}</div>`;
        const unknownDriver = id && item.driver && !setup.drivers.includes(item.driver)
            ? `<div class="notice" role="note">${escape(displayName(item.driver))} is not available as ${isTts ? 'a' : 'an'} ${fam.noun} service on this server. Its saved settings and assignments are kept; choose a supported service to replace it.</div>` : '';
        const saveLabel = id ? 'Save' : 'Create';
        let html;
        if (isLlm) {
            const flag = (name) => {
                if (!has(name)) return '';
                placed.add(name);
                const field = fieldOf(name);
                const stored = String(value(name));
                const effective = stored === '' ? field.default === 1 : stored === '1';
                const tag = stored === '' ? `<span class="value-tag" data-flag-tag>Default</span>` : !['0','1'].includes(stored) ? `<span class="value-tag warn" data-flag-tag>Stored value: ${escape(stored)}</span>` : '';
                return `<label class="label-with-toggle" data-flag-row="${name}"><span class="tip-label" data-tip="${escape(tips[name])}">${escape(flagLabels[name])}${tag}</span>
                    <input type="hidden" name="${name}" value="${escape(stored)}"><input type="checkbox" data-flag="${name}"${effective ? ' checked' : ''} aria-label="${escape(flagLabels[name])}"></label>`;
            };
            const slider = (name) => {
                if (!has(name)) return '';
                placed.add(name);
                const [min,max,step,fallback] = ranges[name];
                const stored = value(name);
                return `<div><label for="rng_${name}"><span class="tip-label" data-tip="${escape(tips[name])}">${escape(fieldLabel(name))}</span></label></div>
                    <div><input type="range" id="rng_${name}" min="${min}" max="${max}" step="${step}" value="${escape(stored === '' ? (name === 'temperature' ? fallback : '') : stored)}" data-range-for="${name}" aria-label="${escape(fieldLabel(name))} slider">
                    <div style="margin-top:6px;"><input type="number" class="inline-num" id="num_${name}" name="${name}" min="${min}" max="${max}" step="${fieldOf(name).type === 'integer' ? '1' : 'any'}" value="${escape(stored)}" placeholder="${name === 'temperature' ? escape(String(fallback)) : ''}" aria-label="${escape(fieldLabel(name))}"></div></div>`;
            };
            // Donor max_tokens box: a whole number of at least 0.
            const maxTokensInput = () => { placed.add('max_tokens'); return `<input type="number" id="c-max_tokens" name="max_tokens" min="0" step="1" value="${escape(value('max_tokens'))}">`; };
            // OpenRouter reasoning settings: unnamed controls that write metadata.reasoning (see bindReasoning below).
            const reasoningBox = () => {
                const choice = (key,label,options) => `<div><label for="reasoning-${key}"><span class="tip-label" data-tip="${escape(reasoningTips[key])}">${label}</span></label></div>
                    <div><select id="reasoning-${key}" data-reasoning="${key}"><option value="">Default</option>${options.map(([optionValue,optionLabel]) => `<option value="${optionValue}">${optionLabel}</option>`).join('')}</select></div>`;
                return `<details class="collapsible" id="reasoning_box"><summary class="collapsible-header">Reasoning (OpenRouter)</summary><div class="collapsible-content">
                    <small class="hint" style="display:block;margin-bottom:8px;color:#9fb1c9;">Saved in metadata.reasoning. Default leaves the setting out, so the model uses its own. Reasoning tokens count toward Max Tokens on most models.</small>
                    <div class="kv-grid">
                        ${choice('enabled','Reasoning',[['true','On'],['false','Off']])}
                        ${choice('effort','Effort',reasoningEfforts.map((effort) => [effort,effort]))}
                        <div><label for="reasoning-max_tokens"><span class="tip-label" data-tip="${escape(reasoningTips.max_tokens)}">Reasoning Max Tokens</span></label></div>
                        <div><input type="number" class="inline-num" id="reasoning-max_tokens" data-reasoning="max_tokens" min="1" step="1" placeholder="Default"></div>
                        ${choice('exclude','Reasoning Text',[['true','Hide from the Reply'],['false','Keep in the Reply']])}
                        <div><label for="reasoning-off_up_to_max_tokens"><span class="tip-label" data-tip="${escape(reasoningTips.off_up_to_max_tokens)}">Off for Short Replies</span></label></div>
                        <div><input type="number" class="inline-num" id="reasoning-off_up_to_max_tokens" data-reasoning="off_up_to_max_tokens" min="1" step="1" placeholder="Never"></div>
                        ${choice('mode','Mode',[['standard','standard'],['pro','pro']])}
                    </div></div></details>`;
            };
            const tiles = llmServices.filter((service) => service.id === 'custom' || setup.drivers.includes(service.driver));
            placed.add('service');
            html = `<div class="form-container wide-centered"><form id="connector-form" novalidate>${unknownDriver}
                <div class="two-col-llm"><div>
                    <div class="top-actions btn-row"><button type="submit" class="btn-save">${saveLabel}</button>${id ? '<button type="button" class="btn-secondary" data-export>Export CSV</button><button type="button" class="btn-secondary" data-clone>Clone</button><button type="button" class="btn-danger" data-delete aria-haspopup="dialog">Delete</button>' : `<a class="btn-cancel" data-cancel href="${escape(listUrl())}">Cancel</a>`}</div>
                    ${readinessNote}<p class="connector-save-status" data-save-status role="status"></p>${id ? '<section data-llm-test data-cw-test-host aria-label="Test the saved connector"></section>' : ''}
                    ${has('label') ? `<label for="c-label">Name</label>${text('label')}` : ''}
                    ${has('service') ? `<label id="service_label" class="chim-keep-case">Service</label>
                    <div class="service-picker"><div class="service-icons" role="group" aria-labelledby="service_label">${tiles.map((service) => `<button type="button" class="service-icon" data-service="${service.id}" aria-pressed="false" aria-label="${escape(service.name)}" title="${escape(service.name)}">${service.icon ? `<img src="${escape(root.dataset.uiBase)}/assets/${service.icon}" alt="" width="56" height="56">` : `<span class="service-mono" aria-hidden="true">${escape(service.mono)}</span>`}</button>`).join('')}</div></div>
                    <input type="hidden" id="service_input" name="service" value="${escape(value('service'))}">` : ''}
                    <div id="service_signup_link" class="orm-note" hidden><a data-signup href="#" target="_blank" rel="noopener noreferrer">Sign up here</a> to get your API key for this service.</div>
                    <div id="service_tos_warning" class="orm-note" hidden>Please be warned that OpenAI, Anthropic and Google have started to enforce stricter terms of service regarding NSFW activities. <a href="https://openrouter.ai/terms#_6_-prohibited-conduct_" target="_blank" rel="noopener noreferrer">More info here</a>.</div>
                    <div class="orm-note" data-service-note hidden><span data-service-note-text></span><a data-studio-link href="${escape(studioUrl())}" target="_blank" rel="noopener noreferrer" hidden> Open LLM Studio</a></div>
                    <div id="custom_note" class="orm-muted" style="font-size:12px;margin:-6px 0 8px 0;" hidden>Custom allows you to build your own connector setting using one of our API drivers to use non-supported services with CHIM. Depending on the service you may not need to fill out all fields. For advanced users only</div>
                    ${!id && has('url') && has('model') ? `<div class="decision-presets btn-row" role="group" aria-labelledby="decision-presets-label"><span id="decision-presets-label">Decision Presets</span>${decisionPresets.map((preset) => `<button type="button" class="btn-secondary" data-decision-preset="${preset.id}">${escape(preset.name)}</button>`).join('')}</div>` : ''}
                    ${has('url') ? `<div id="url_row"><label for="c-url">URL</label>${text('url')}</div>` : ''}
                    ${has('model') ? `<div id="model_row"><label for="c-model">Model</label>${text('model','text',' autocomplete="off"')}
                        <datalist id="decision-models">${decisionModels.map((entry) => `<option value="${escape(entry.id)}">${escape(entry.label)}</option>`).join('')}</datalist>
                        <div id="orm_model_info" class="orm-info-box" hidden></div>
                        <div class="orm-muted decision-note" data-decision-note hidden>Decision model: used only by the Decision Connector setting. It answers fixed choices and cannot generate dialogue, so do not assign it to profiles. Max tokens, temperature and JSON options are ignored.
                            <span data-decision-model-note></span> The key is the API badge chosen below; a global key is used only on OpenRouter’s and Nano-GPT’s own decisions URLs.</div>
                        <div class="api-key-notice warn" data-decision-problem role="alert" hidden></div></div>` : ''}
                    ${has('provider') ? `<div id="provider_row"><label for="c-provider">Provider</label>${text('provider','text',' placeholder="Optional" autocomplete="off"')}</div>` : ''}
                    ${has('driver') ? `<div id="driver_row"><label for="c-driver">Driver</label>${driverSelect(false)}</div>` : ''}
                    ${has('api_badge_id') ? `<div id="api_key_row"><label for="api_badge_id">API Key</label>${keySelect()}</div>` : ''}
                    <div id="turbo_row" style="margin-top:12px;">${flag('turbo')}</div>
                    <div id="reasoning_row" style="margin-top:12px;">${flag('reasoning_model')}</div>
                    <div id="json_toggles" style="margin-top:8px;">${flag('enforce_json')}${flag('json_schema')}${flag('prefill_json')}</div>
                </div><div>
                    ${has('max_tokens') ? `<label for="c-max_tokens" style="margin-top:10px;display:block;"><span class="tip-label" data-tip="${escape(tips.max_tokens)}">Max Tokens</span></label>${maxTokensInput()}` : ''}
                    <div class="kv-grid">${slider('temperature')}</div>
                    ${advancedNames.some(has) ? `<div class="advanced-box" role="group" aria-labelledby="advanced-title"><div class="advanced-box-title" id="advanced-title">Advanced LLM Settings Override</div>
                        <small class="hint">If a value is left empty, the API provider's recommended default will be used. 0 is saved as 0.</small>
                        <div class="kv-grid">${advancedNames.map(slider).join('')}</div></div>
                    <div style="margin-top:10px;display:flex;gap:8px;align-items:center;"><button type="button" class="btn-danger" data-clear-advanced>Clear advanced settings</button></div>` : ''}
                    ${has('metadata') ? reasoningBox() : ''}
                    ${metadataBlock()}
                </div></div></form></div>`;
        } else {
            const urlBlock = has('url') ? `<div class="field-block" id="url_block"><label for="c-url">URL</label>${text('url','url')}${help('url')}</div>` : '';
            const keyBlock = has('api_badge_id') ? `<div class="field-block" id="api_badge_block"><label for="api_badge_id">API Badge</label>${keySelect()}${help('api_badge_id')}</div>` : '';
            const setups = id ? [] : presets.filter((preset) => setup.drivers.includes(preset.values.driver));
            html = `<form id="connector-form" novalidate>${unknownDriver}
                <div class="btn-row"><button type="submit" class="btn-save">${saveLabel}</button>${id ? `${isTts ? '<button type="button" class="btn-secondary" data-export>Export CSV</button>' : ''}<button type="button" class="btn-secondary" data-clone>Clone</button><button type="button" class="btn-danger" data-delete aria-haspopup="dialog">Delete</button>` : `<a class="btn-cancel" data-cancel href="${escape(listUrl())}">Cancel</a>`}</div>
                ${readinessNote}<p class="connector-save-status" data-save-status role="status"></p>
                ${isItt ? '<div id="custom_note" class="orm-note" hidden>Custom is for local or unsupported OpenAI-compatible vision services. Set the service URL directly and only choose an API badge if that backend requires authentication.</div>' : ''}
                <div class="editor-grid">
                    ${setups.length ? `<div class="field-block wide"><label for="c-preset">Named setup</label><select id="c-preset" data-preset aria-describedby="connector-preset-note"><option value="">Custom (fill the fields yourself)</option>${setups.map((preset) => `<option value="${escape(preset.id)}">${escape(preset.name)}</option>`).join('')}</select><div class="field-help" id="connector-preset-note" data-preset-note aria-live="polite"></div></div>` : ''}
                    ${has('label') ? `<div class="field-block"><label for="c-label">Name</label>${text('label')}${help('label')}</div>` : ''}
                    ${has('driver') ? `<div class="field-block"><label for="c-driver">Service</label>${driverSelect(true)}${help('driver')}</div>` : ''}
                    ${urlBlock}${keyBlock}
                    ${has('voice_field') ? `<div class="field-block"><label for="c-voice_field">Voice Field</label>${text('voice_field')}${help('voice_field')}</div>` : ''}
                </div>
                ${has('metadata') ? `<div class="meta-group active" data-provider-group><h3 data-provider-title></h3><div class="inline-two" data-provider-options></div></div>` : ''}
                ${metadataBlock()}
            </form>`;
        }
        content.innerHTML = html;
        const form = content.querySelector('#connector-form');
        const controls = fields.map((field) => form.elements.namedItem(field.name)).filter(Boolean);
        let original = new Map(controls.map((control) => [control.name,control.value]));
        const invalidProviderValues = new Set();
        // Set by a decision preset: the draft is checked as a decision connector even before its URL qualifies.
        let decisionIntent = false;
        const feedback = form.querySelector('[data-save-status]');
        const button = form.querySelector('button[type=submit]');
        const refresh = () => {
            dirty = controls.some((control) => control.value !== original.get(control.name));
            root.dataset.connectorDirty = dirty ? '1' : '';
            button.disabled = pending || uncertain || invalidProviderValues.size > 0 || (Boolean(currentId) && !dirty);
            for (const action of form.querySelectorAll('[data-clone],[data-delete],[data-export]')) action.disabled = pending || uncertain;
        };
        root.addEventListener('connector-unlocked',refresh);
        const setControl = (name,next) => {
            const control = form.elements.namedItem(name);
            if (!control || control.value === next) return false;
            control.value = next;
            control.dispatchEvent(new Event('input',{bubbles:true}));
            control.dispatchEvent(new Event('change',{bubbles:true}));
            return true;
        };

        // API key notice and the exact key record link (API Keys returns to this connector).
        const key = form.elements.namedItem('api_badge_id');
        const updateKeyState = () => {
            if (!key) return;
            const notice = form.querySelector('#api_key_notice');
            const badge = setup.badges.find((entry) => String(entry.id) === key.value);
            // A decision connector takes a global key only on OpenRouter's and NanoGPT's decisions URLs (ApiKeyPolicy).
            const decision = isLlm && (decisionIntent || decisionOnly(form.elements.namedItem('model')?.value,form.elements.namedItem('url')?.value));
            if (key.value === '') { notice.className = 'api-key-notice'; notice.textContent = decision
                ? 'Global keys reach only OpenRouter’s and Nano-GPT’s decisions URLs. Any other service needs a badge with its own key.'
                : 'Uses the matching Global key when available.'; }
            else if (!badge) { notice.className = 'api-key-notice warn'; notice.textContent = 'This key record is missing. Choose another key to replace it.'; }
            else if (!badge.configured) { notice.className = 'api-key-notice warn'; notice.textContent = 'Selected API badge does not have a configured key yet.'; }
            else { notice.className = 'api-key-notice ok'; notice.textContent = 'Selected API badge is configured.'; }
            const keysLink = form.querySelector('[data-keys-link]');
            keysLink.href = url({tab:'keys',from:tab,...(currentId ? {from_record:String(currentId)} : {})}) + (badge ? '#key-record-' + badge.id : '');
            keysLink.textContent = badge ? `Open “${badge.label}” in API Keys` : 'Manage API Keys';
        };
        key?.addEventListener('change',updateKeyState);
        updateKeyState();

        // Saved configuration check (not a provider test); the editor stays usable when it fails.
        const readinessStatus = form.querySelector('[data-readiness]');
        const readinessRetry = form.querySelector('[data-readiness-retry]');
        let readinessCheck = 0;
        const checkReadiness = async () => {
            const check = ++readinessCheck;
            readinessStatus.textContent = 'Checking saved configuration…';
            if (document.activeElement === readinessRetry) readinessStatus.focus();
            readinessRetry.disabled = true;
            try {
                const {connector} = await api('/' + currentId + '/readiness');
                if (disposed || check !== readinessCheck) return;
                const {status, message} = connector.readiness;
                if (typeof message !== 'string' || message === '') throw new Error('Invalid readiness response.');
                readinessStatus.textContent = 'Saved configuration: ' + (status === 'configured' ? message : message + ' Provider not tested.');
                readinessRetry.hidden = true;
            } catch {
                if (disposed || check !== readinessCheck) return;
                readinessStatus.textContent = 'Could not check saved configuration. Provider not tested.';
                readinessRetry.hidden = false;
                readinessRetry.disabled = false;
            }
        };
        readinessRetry.addEventListener('click',checkReadiness);
        if (currentId) void checkReadiness();

        if (isLlm) {
            // On/Off toggles over the integer columns: blank stays "Default" until the user changes it, and returning to the
            // original position restores the stored value instead of saving an explicit 0 or 1.
            for (const box of form.querySelectorAll('[data-flag]')) {
                const name = box.dataset.flag;
                const hidden = form.elements.namedItem(name);
                const tag = box.closest('label').querySelector('[data-flag-tag]');
                if (tag && !['','0','1'].includes(hidden.value)) box.indeterminate = true;
                box.addEventListener('change',() => {
                    const saved = original.get(name);
                    const savedChecked = saved === '' ? fieldOf(name).default === 1 : saved === '1';
                    hidden.value = box.checked === savedChecked && ['','0','1'].includes(saved) ? saved : String(Number(box.checked));
                    if (tag) tag.hidden = hidden.value !== saved || saved === '0' || saved === '1';
                    hidden.dispatchEvent(new Event('input',{bubbles:true}));
                });
            }
            // Sliders write their number box; an empty box is a null override (the slider then only shows a position).
            for (const range of form.querySelectorAll('[data-range-for]')) {
                const number = form.elements.namedItem(range.dataset.rangeFor);
                range.addEventListener('input',() => { number.value = range.value; number.dispatchEvent(new Event('input',{bubbles:true})); });
                number.addEventListener('input',() => { if (number.value !== '') range.value = number.value; });
            }
            form.querySelector('[data-clear-advanced]')?.addEventListener('click',() => {
                for (const name of advancedNames) {
                    const number = form.elements.namedItem(name);
                    if (!number || number.value === '') continue;
                    number.value = '';
                    number.dispatchEvent(new Event('input',{bubbles:true}));
                }
                feedback.textContent = 'Advanced overrides cleared. Save to keep the provider defaults.';
            });
            // Donor service tiles set the endpoint and driver. On endpoint changes the user must choose the key by ID.
            const service = form.elements.namedItem('service');
            const urlInput = form.elements.namedItem('url');
            const driver = form.elements.namedItem('driver');
            const tiles = [...form.querySelectorAll('[data-service]')];
            const detect = () => {
                const stored = String(service?.value || '').toLowerCase();
                if (stored) return stored;
                const endpoint = String(urlInput?.value || '').trim();
                if (!endpoint && !currentId) return '';
                return llmServiceFor(endpoint,driver?.value);
            };
            const show = (selector,visible) => { const element = form.querySelector(selector); if (element) element.hidden = !visible; };
            const sync = () => {
                const current = detect();
                const definition = llmServices.find((entry) => entry.id === current);
                const offered = tiles.some((tile) => tile.dataset.service === current);
                const custom = current === 'custom' || !definition || !offered;
                for (const tile of tiles) { const on = tile.dataset.service === current; tile.classList.toggle('active',on); tile.setAttribute('aria-pressed',String(on)); }
                const label = form.querySelector('#service_label');
                if (label) {
                    let serviceName = 'none selected';
                    if (definition) serviceName = definition.name;
                    else if (current) serviceName = current + ' (not available on this server)';
                    label.textContent = 'Service: ' + serviceName;
                }
                // Donor rows hide for fixed services; a stored value that differs from the service default keeps its row visible.
                show('#url_row',custom || (urlInput && urlInput.value !== definition.url));
                show('#provider_row',custom || current === 'openrouter' || Boolean(form.elements.namedItem('provider')?.value));
                show('#driver_row',custom || (driver && (driver.value !== definition.driver || !setup.drivers.includes(driver.value))));
                show('#custom_note',current === 'custom');
                const signup = form.querySelector('#service_signup_link');
                if (signup) { signup.hidden = !definition?.signup; if (definition?.signup) signup.querySelector('a').href = definition.signup; }
                const note = form.querySelector('[data-service-note]');
                if (note) {
                    note.hidden = !definition?.note;
                    note.querySelector('[data-service-note-text]').textContent = definition?.note || '';
                    note.querySelector('[data-studio-link]').hidden = !definition?.manager;
                }
                show('#service_tos_warning',Boolean(definition?.tos));
                const modelInput = form.elements.namedItem('model');
                const decision = decisionIntent || decisionOnly(modelInput?.value,urlInput?.value);
                show('[data-decision-note]',decision);
                // Suggest decision models only on a decision connector, so chat connectors never get them offered.
                if (decision) modelInput?.setAttribute('list','decision-models'); else modelInput?.removeAttribute('list');
                const modelNote = form.querySelector('[data-decision-model-note]');
                if (modelNote) modelNote.textContent = decision ? decisionModelNote(modelInput?.value) : '';
                const problemBox = form.querySelector('[data-decision-problem]');
                if (problemBox) { problemBox.textContent = decision ? decisionProblem(modelInput?.value,urlInput?.value) : ''; problemBox.hidden = !problemBox.textContent; }
                updateKeyState();
                // Turbo needs a service that can pin providers; a stored On stays visible so it can be turned off.
                show('#turbo_row',(['openrouter','nanogpt'].includes(current) && !decisionOnly(form.elements.namedItem('model')?.value,urlInput?.value))
                    || form.elements.namedItem('turbo')?.value === '1');
                // Reasoning settings are OpenRouter's: shown only for that service (collapsed until opened).
                show('#reasoning_box',current === 'openrouter');
                // Donor hides JSON Schema for Groq; a stored On stays visible so it can be turned off.
                show('[data-flag-row="json_schema"]',current !== 'groq' || form.elements.namedItem('json_schema')?.value === '1');
            };
            let autoLabel = null;
            for (const tile of tiles) tile.addEventListener('click',() => {
                const definition = llmServices.find((entry) => entry.id === tile.dataset.service);
                setControl('service',definition.id);
                if (definition.id !== 'custom') {
                    const endpointChanged = setControl('url',definition.url);
                    if (driver && [...driver.options].some((option) => option.value === definition.driver)) setControl('driver',definition.driver);
                    if (endpointChanged && key) setControl('api_badge_id','');
                    // Named local and gateway services send plain JSON: a new draft saves both switches as an explicit Off.
                    if (!currentId && definition.jsonOff) for (const name of ['enforce_json','json_schema']) {
                        const box = form.querySelector(`[data-flag="${name}"]`);
                        if (!box) continue;
                        box.checked = false;
                        box.indeterminate = false;
                        const tag = box.closest('label').querySelector('[data-flag-tag]');
                        if (tag) tag.hidden = true;
                        setControl(name,'0');
                    }
                    // A new connector starts with Turbo off, like the connectors the server installs.
                    const turboBox = form.querySelector('[data-flag="turbo"]');
                    if (!currentId && turboBox) {
                        turboBox.checked = false;
                        const tag = turboBox.closest('label').querySelector('[data-flag-tag]');
                        if (tag) tag.hidden = true;
                        setControl('turbo','0');
                    }
                    const label = form.elements.namedItem('label');
                    if (!currentId && label && (label.value === '' || label.value === autoLabel)) { autoLabel = definition.name; setControl('label',definition.name); }
                }
                sync();
            });
            // Decision presets fill the decisions URL, driver and name; the model and key stay the user's choice.
            for (const button of form.querySelectorAll('[data-decision-preset]')) button.addEventListener('click',() => {
                const preset = decisionPresets.find((entry) => entry.id === button.dataset.decisionPreset);
                decisionIntent = true;
                const label = form.elements.namedItem('label');
                if (label && (label.value === '' || label.value === autoLabel)) { autoLabel = preset.values.label; setControl('label',preset.values.label); }
                setControl('service',preset.values.service);
                if (setControl('url',preset.values.url) && key) setControl('api_badge_id','');
                if (driver && [...driver.options].some((option) => option.value === preset.values.driver)) setControl('driver',preset.values.driver);
                sync();
                // The URL row stays visible: it is what makes this a decision connector.
                form.querySelector('#url_row').hidden = false;
                (preset.id === 'other' ? urlInput : form.elements.namedItem('model'))?.focus();
                feedback.textContent = preset.id === 'other'
                    ? 'Enter the service’s HTTPS URL ending in /decisions, a model ID and the badge with that service’s key.'
                    : 'Filled the ' + preset.name + ' decisions URL. Choose a model and the badge with your ' + preset.name + ' key.';
            });
            form.addEventListener('input',sync);
            sync();
        } else {
            // Service select (donor syncDriverFields): the URL and API Badge blocks follow the service unless they hold a value.
            const driver = form.elements.namedItem('driver');
            const sync = () => {
                const current = driver?.value || '';
                const known = setup.drivers.includes(current);
                const urlInput = form.elements.namedItem('url');
                const urlBlock = form.querySelector('#url_block');
                if (urlBlock) urlBlock.hidden = isTts && known && !fam.urlDrivers.includes(current) && urlInput.value === '';
                const keyBlock = form.querySelector('#api_badge_block');
                if (keyBlock) keyBlock.hidden = known && !fam.keyDrivers.includes(current) && key.value === '';
                const title = form.querySelector('[data-provider-title]');
                if (title) title.textContent = (current ? providerTitle(current) : fam.noun) + ' Settings';
                const custom = form.querySelector('#custom_note');
                if (custom) custom.hidden = current !== 'local';
            };
            driver?.addEventListener('change',sync);
            form.addEventListener('input',sync);
            sync();
        }

        // Provider settings: each stored metadata key gets a donor field-block; a field changes only its own JSON key.
        const metadata = form.elements.namedItem('metadata');
        const renderProviderOptions = () => {
            let box = form.querySelector('[data-provider-options]');
            if (!metadata || !box) return;
            let values;
            try { values = metadata.value === '' ? {} : JSON.parse(metadata.value); }
            catch { feedback.textContent = 'Metadata JSON is invalid. Correct it before editing provider settings.'; return; }
            if (values === null) values = {};
            if (typeof values !== 'object' || Array.isArray(values)) return;
            invalidProviderValues.clear();
            const grid = document.createElement('div');
            grid.className = 'inline-two';
            grid.setAttribute('data-provider-options','');
            const known = isItt ? ['model'] : isStt ? ['model','language','vocabulary'] : [];
            for (const name of new Set([...known,...Object.keys(values)])) {
                if (retiredMetadata.includes(name)) continue;
                const current = values[name];
                const descriptor = current && typeof current === 'object' && Object.hasOwn(current,'type') && Object.hasOwn(current,'description') ? current : null;
                const stored = descriptor ? '' : current;
                const type = descriptor?.type || (Array.isArray(stored) || (stored && typeof stored === 'object') || name === 'vocabulary' ? 'json' : typeof stored);
                const block = document.createElement('div');
                block.className = 'field-block';
                const label = document.createElement('label');
                const controlId = 'meta-' + name.replace(/[^A-Za-z0-9_-]/g,'_');
                label.htmlFor = controlId;
                label.textContent = fieldLabel(name);
                let control;
                if (type === 'boolean' || type === 'bool' || descriptor?.values) {
                    control = document.createElement('select');
                    control.add(new Option('Default',''));
                    for (const choice of descriptor?.values || [true,false]) control.add(new Option(String(choice),String(choice)));
                } else {
                    control = document.createElement(type === 'json' || type === 'longstring' ? 'textarea' : 'input');
                    if (control.tagName === 'INPUT') control.type = ['number','integer','float','double'].includes(type) ? 'number' : 'text';
                    if (control.type === 'number') control.step = 'any';
                }
                control.id = controlId;
                control.value = stored === undefined ? '' : typeof stored === 'object' ? JSON.stringify(stored,null,2) : String(stored);
                block.append(label,control);
                if (descriptor?.description) {
                    const note = document.createElement('div');
                    note.className = 'field-help';
                    note.id = controlId + '-help';
                    note.textContent = descriptor.description;
                    control.setAttribute('aria-describedby',note.id);
                    block.append(note);
                }
                control.addEventListener('input',() => {
                    try {
                        const next = metadata.value === '' ? {} : JSON.parse(metadata.value);
                        if (!next || typeof next !== 'object' || Array.isArray(next)) throw new Error();
                        if (control.value === '') delete next[name];
                        else next[name] = ['boolean','bool','json','number','integer','float','double'].includes(type) ? JSON.parse(control.value) : control.value;
                        metadata.value = JSON.stringify(next,null,2);
                        invalidProviderValues.delete(control);
                        metadata.dispatchEvent(new Event('input',{bubbles:true}));
                    } catch {
                        invalidProviderValues.add(control);
                        feedback.textContent = 'Enter a valid provider value. The previous metadata is kept.';
                        refresh();
                    }
                });
                grid.append(block);
            }
            if (!grid.childElementCount) {
                // Donor .settings-empty-note when the provider has no connector-level settings.
                grid.className = 'settings-empty-note';
                grid.textContent = fam.empty;
            }
            box.replaceWith(grid);
        };
        renderProviderOptions();
        // Editing the raw JSON rebuilds the fields when the textarea loses focus (change), not on every keystroke.
        metadata?.addEventListener('change',renderProviderOptions);

        // Reasoning box (LLM): each control writes one key of metadata.reasoning; editing the raw JSON refills the controls.
        const reasoningControls = [...form.querySelectorAll('[data-reasoning]')];
        const readMetadata = () => {
            const parsed = metadata.value === '' ? {} : JSON.parse(metadata.value);
            if (parsed === null) return {};
            if (typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error('Metadata is not an object.');
            return parsed;
        };
        const storedReasoning = (values) => values.reasoning && typeof values.reasoning === 'object' && !Array.isArray(values.reasoning) ? values.reasoning : {};
        const fillReasoning = () => {
            let stored;
            try { stored = storedReasoning(readMetadata()); } catch { return; }
            for (const control of reasoningControls) {
                const current = stored[control.dataset.reasoning];
                control.value = current === undefined || current === null ? '' : String(current);
                invalidProviderValues.delete(control);
            }
            refresh();
        };
        for (const control of reasoningControls) control.addEventListener('input',() => {
            try {
                const next = readMetadata();
                const reasoning = {...storedReasoning(next)};
                const name = control.dataset.reasoning;
                if (control.value === '') delete reasoning[name];
                else if (name === 'max_tokens' || name === 'off_up_to_max_tokens') {
                    const tokens = Number(control.value);
                    if (!Number.isInteger(tokens) || tokens < 1) throw new Error('Token counts must be whole numbers of at least 1.');
                    reasoning[name] = tokens;
                } else if (name === 'enabled' || name === 'exclude') reasoning[name] = control.value === 'true';
                else reasoning[name] = control.value;
                if (Object.keys(reasoning).length) next.reasoning = reasoning; else delete next.reasoning;
                // Clearing every setting of a connector saved without metadata leaves the field empty, not {}.
                metadata.value = Object.keys(next).length || original.get('metadata') !== '' ? JSON.stringify(next,null,2) : '';
                invalidProviderValues.delete(control);
                metadata.dispatchEvent(new Event('input',{bubbles:true}));
            } catch {
                invalidProviderValues.add(control);
                feedback.textContent = 'Enter a valid reasoning value (token counts: whole numbers of at least 1), or correct the Metadata JSON. The previous metadata is kept.';
                refresh();
            }
        });
        if (reasoningControls.length) {
            fillReasoning();
            metadata?.addEventListener('change',fillReasoning);
        }

        // Named setups (new STT/ITT): fill only empty or earlier-filled fields; a key never follows a changed endpoint.
        const presetSelect = form.querySelector('[data-preset]');
        const presetNote = form.querySelector('[data-preset-note]');
        let presetLabel = null;
        presetSelect?.addEventListener('change',() => {
            const preset = presets.find((entry) => entry.id === presetSelect.value);
            if (!preset) { presetNote.textContent = 'Custom setup: the fields are kept as they are.'; return; }
            const endpoint = form.elements.namedItem('url');
            let keyCleared = false;
            if (endpoint && endpoint.value !== preset.values.url && key && key.value !== '') keyCleared = setControl('api_badge_id','');
            for (const [name,next] of Object.entries(preset.values)) {
                const control = form.elements.namedItem(name);
                if (!control) continue;
                if (name === 'label' && control.value !== '' && control.value !== presetLabel) continue;
                setControl(name,next);
            }
            presetLabel = preset.values.label;
            let note = preset.note;
            if (keyCleared) note += ' The API badge was cleared because the endpoint changed.';
            if (preset.metadata && metadata) {
                try {
                    const current = metadata.value === '' ? {} : JSON.parse(metadata.value) ?? {};
                    if (typeof current !== 'object' || Array.isArray(current)) throw new Error();
                    for (const [name,next] of Object.entries(preset.metadata)) if (!Object.hasOwn(current,name)) current[name] = next;
                    metadata.value = JSON.stringify(current,null,2);
                    metadata.dispatchEvent(new Event('input',{bubbles:true}));
                    metadata.dispatchEvent(new Event('change',{bubbles:true}));
                } catch { note += ' Metadata JSON is invalid, so its provider values were not filled.'; }
            }
            presetNote.textContent = note;
        });

        // Clone and Delete act on the open saved connector (the workbench header shows them).
        // The saved-connector test, shown inline on the workbench Test tab.
        const llmTest = form.querySelector('[data-llm-test]');
        if (llmTest) {
            if (window.ChimLlmConnectorTest) window.ChimLlmConnectorTest.mount(llmTest,root,currentId,() => ({label:item.label || '',service:item.driver ? providerTitle(item.driver) + (item.model ? ' · ' + item.model : '') : ''}));
            else llmTest.remove();
        }

        const cloneButton = form.querySelector('[data-clone]');
        cloneButton?.addEventListener('click',() => cloneRecord(currentId,feedback));
        const deleteButton = form.querySelector('[data-delete]');
        deleteButton?.addEventListener('click',() => openDelete({targetId:currentId,label:item.label,opener:deleteButton,draftNote:dirty,
            onDeleted:() => { dirty = false; window.location.assign(listUrl()); }}));
        if (window.ChimConnectorCSV && (isLlm || isTts) && currentId) {
            window.ChimConnectorCSV.bindExport({api,schema,id:currentId,button:form.querySelector('[data-export]'),status:feedback,locked:() => pending || uncertain});
        }

        // Donor slider bounds (and Max Tokens >= 0) for the values this save would send; a stored value left unchanged is not
        // re-checked. The donor clamped Temperature as it was typed; here the save is refused and the field named instead.
        const llmRangeProblem = () => {
            const bounds = {...ranges,max_tokens:[0,Infinity]};
            for (const [name,[min,max]] of Object.entries(bounds)) {
                const control = form.elements.namedItem(name);
                const field = fieldOf(name);
                const label = name === 'max_tokens' ? 'Max Tokens' : fieldLabel(name);
                // A number box holding text that is not a number reports an empty value; it would otherwise save as blank.
                if (control?.validity?.badInput) return {control,message:`${label} must be a number.`};
                if (!control || !field || control.value === '' || (currentId && control.value === original.get(name))) continue;
                const number = Number(control.value);
                if (!Number.isFinite(number)) return {control,message:`${label} must be a number.`};
                if (field.type === 'integer' && !Number.isInteger(number)) return {control,message:`${label} must be a whole number.`};
                if (number < min || number > max) return {control,message:max === Infinity ? `${label} must be ${min} or more.` : `${label} must be between ${min} and ${max}.`};
            }
            return null;
        };
        form.addEventListener('input',refresh);
        form.addEventListener('change',refresh);
        form.addEventListener('submit',async (event) => {
            event.preventDefault();
            if (pending || uncertain || (currentId && !dirty)) return;
            if (invalidProviderValues.size) { feedback.textContent = 'Correct the provider value before saving.'; return; }
            const decisionModel = form.elements.namedItem('model')?.value;
            const decisionUrl = form.elements.namedItem('url')?.value;
            const decisionIssue = isLlm && (decisionIntent || decisionOnly(decisionModel,decisionUrl)) ? decisionProblem(decisionModel,decisionUrl) : '';
            if (decisionIssue) { feedback.textContent = decisionIssue; form.elements.namedItem('url')?.focus(); return; }
            const outOfRange = isLlm ? llmRangeProblem() : null;
            if (outOfRange) { feedback.textContent = outOfRange.message; outOfRange.control.closest('details')?.setAttribute('open',''); outOfRange.control.focus(); return; }
            const values = {};
            try {
                for (const field of fields) {
                    const control = form.elements.namedItem(field.name);
                    if (!control) continue;
                    if (currentId && control.value === original.get(field.name)) continue;
                    if (!currentId && control.value === '' && !field.required_on_create) continue;
                    let next = control.value;
                    if (next === '' && field.nullable) next = null;
                    else if (['integer','number','boolean','json'].includes(field.type)) next = JSON.parse(next);
                    // Retired provider keys (STT timeout_seconds) are never sent back; other metadata keys are kept as entered.
                    if (field.name === 'metadata' && next && typeof next === 'object' && !Array.isArray(next)) {
                        for (const name of retiredMetadata) delete next[name];
                    }
                    values[field.name] = next;
                }
            } catch { feedback.textContent = 'Enter valid numbers and JSON before saving.'; return; }
            feedback.textContent = 'Saving…';
            await runLocked(async () => {
                try {
                    const result = await api(currentId ? '/' + currentId : '',values,currentId ? 'PATCH' : 'POST');
                    if (disposed) return;
                    if (!validId(result?.item?.id) || (currentId !== null && result.item.id !== currentId)) throw new Error('Invalid connector response. Reload to check saved values.');
                    if (!currentId) {
                        // A created connector opens at its own stable ID, the way the donor's Create opened ?edit=<id>.
                        dirty = false;
                        feedback.textContent = 'Saved. Opening the new connector…';
                        window.location.assign(listUrl({record:String(result.item.id)}));
                        return;
                    }
                    item = result.item;
                    original = new Map(controls.map((control) => [control.name,control.value]));
                    dirty = false;
                    const card = listBox.querySelector(`[data-id="${currentId}"] .conn-link`);
                    if (card) card.textContent = (item.label || (item.model || item.driver ? 'Unnamed · ' + (item.model || item.driver) : 'Unnamed connector'));
                    const serviceBadge = listBox.querySelector(`[data-id="${currentId}"] [data-cw-service]`);
                    if (serviceBadge) Object.assign(serviceBadge.dataset,{driver:String(item.driver || ''),url:String(item.url || ''),known:!item.driver || serverDrivers.includes(item.driver) ? '1' : '0'});
                    updateLlmFilters?.(item);
                    updateKeyState();
                    feedback.textContent = 'Saved.';
                    root.dispatchEvent(new Event('connector-saved'));
                    void checkReadiness();
                } catch (error) {
                    uncertain = !error.status || error.status >= 500;
                    feedback.textContent = uncertain ? 'Save outcome unknown. Copy your draft, then reload to inspect saved values before retrying.' : error.message;
                }
            });
            refresh();
        });
        refresh();

        // Returning from API Keys lands on the key choice, whose list was just reloaded.
        if (key) {
            try {
                const back = new URL(document.referrer);
                if (back.origin === window.location.origin && back.pathname === root.dataset.uiBase + '/configuration'
                    && new URLSearchParams(back.search).get('tab') === 'keys') key.focus();
            } catch { /* no usable referrer */ }
        }
    };

    render().catch((error) => {
        console.error(error);
        if (disposed) return;
        listBox.removeAttribute('aria-busy');
        listBox.innerHTML = '<p class="connector-list-status" role="alert">Could not load the connectors.</p>';
        content.innerHTML = `<div class="placeholder" role="alert"><strong>Could not open the connector editor.</strong><p><a href="${escape(listUrl())}">Reload the connector list</a></p></div>`;
        if (summaryBox) summaryBox.textContent = 'Could not load the connectors.';
    });
})();
