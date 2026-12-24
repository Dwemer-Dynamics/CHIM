/**
 * TTS connectors page: HerikaServer ui/core/tts_connectors.php (list cards with assignment counts, New/Import,
 * Save/Test/Export/Clone/Delete row, grouped Service select, URL and API Badge blocks that follow the service,
 * NPC Fallbacks and "<PROVIDER> Settings" groups) bound to chim's /api/v1/edit/tts-connector records.
 *
 * Provider fields are the metadata keys chim's own TTS drivers read (drivers/tts/PLAN.md); stored keys a driver
 * does not read stay visible under "Other stored values" and are never dropped silently (voice_directories,
 * cache_revision and default_voice are kept but shown only in Advanced > Metadata JSON). Only changed columns are
 * PATCHed, record IDs never change, and API key values never reach the page. Test checks the saved configuration
 * first (no provider request); Speak sends one typed line only when the user presses it.
 */
(() => {
    'use strict';
    const root = document.querySelector('.tts-connectors-page');
    if (!root) return;
    const content = root.querySelector('#connector-content');
    const listBox = root.querySelector('#connector-list');
    const listFoot = root.querySelector('[data-list-foot]');
    const transferStatus = root.querySelector('[data-transfer-status]');
    const entity = root.dataset.entity;
    const tab = root.dataset.tab;
    const uiBase = root.dataset.uiBase;
    const params = new URLSearchParams(window.location.search);
    const creating = params.get('new') === '1';
    const requested = Number(params.get('record'));
    const requestedOffset = Number(params.get('offset'));
    const offset = Number.isSafeInteger(requestedOffset) && requestedOffset >= 0 ? requestedOffset : 0;
    const query = params.get('q') || '';
    const PAGE = 50;
    let dirty = false;
    let pending = false;
    let uncertain = false;
    let disposed = false;
    const validId = (value) => Number.isSafeInteger(value) && value > 0 && value <= 2147483647;
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const url = (values) => uiBase + '/configuration?' + new URLSearchParams({tab,...values});
    const listUrl = (values = {}) => url({...(query ? {q:query} : {}),...(offset ? {offset:String(offset)} : {}),...values});
    const settingsUrl = url({tab:'settings',settings_tab:'global-connectors'});
    // /api/v1, for the connector test route (falls back to the edit API base without its last segment).
    const apiRoot = root.dataset.apiRoot || root.dataset.apiBase.replace(/\/edit\/?$/,'');

    // The donor page was an iframe: its 100vh rules (sticky list height) measure the pilot frame.
    const frame = document.querySelector('.herika-embed');
    const sizeFrame = () => { if (frame?.clientHeight) root.style.setProperty('--connector-vh',(frame.clientHeight / 100) + 'px'); };
    sizeFrame();
    window.addEventListener('resize',sizeFrame);
    window.addEventListener('beforeunload',(event) => { if (dirty || pending || uncertain) event.preventDefault(); });
    window.addEventListener('pagehide',(event) => { if (!event.persisted) disposed = true; });

    // Donor display names, provider titles and the Recommended/Others grouping, limited to chim's drivers.
    const names = {pockettts:'PocketTTS',chatterbox:'Chatterbox','xtts-fastapi':'XTTS',higgs:'Higgs TTS 3',omnivoice:'OmniVoice',cartesia:'Cartesia',inworld:'Inworld'};
    const titles = {pockettts:'POCKETTTS',chatterbox:'CHATTERBOX','xtts-fastapi':'XTTSFASTAPI',higgs:'HIGGS',omnivoice:'OMNIVOICE',cartesia:'CARTESIA',inworld:'INWORLD'};
    const recommended = Object.keys(names);
    const displayName = (driver) => names[driver] || driver;
    const providerTitle = (driver) => titles[driver] || displayName(driver).toUpperCase();
    // Local services take the DwemerDistro port as a starting URL (donor getDefaultUrlForDriver); cloud services
    // leave the URL empty and the server uses its own default (TTSWrapper default_url), shown as the placeholder.
    const localUrls = {pockettts:'http://127.0.0.1:8086',chatterbox:'http://127.0.0.1:8020','xtts-fastapi':'http://127.0.0.1:8020',omnivoice:'http://127.0.0.1:8021',higgs:'http://127.0.0.1:8025'};
    const cloudUrls = {inworld:'https://api.inworld.ai',cartesia:'https://api.cartesia.ai'};
    const keyDrivers = Object.keys(cloudUrls);
    const voiceHelp = {pockettts:'The NPC voice names a voice sample; without one the service default voice is used.',
        chatterbox:'The NPC voice names a voice already uploaded to the Chatterbox server.','xtts-fastapi':'The NPC voice names a speaker prepared on the XTTS host.',
        omnivoice:'The NPC voice names a folder in the active OmniVoice language library, case included.',
        higgs:'Use a sample from Studio or a voice available on the Higgs host.',
        inworld:'The NPC voice is an Inworld voice ID.',cartesia:'The NPC voice is a Cartesia voice ID.'};

    // Metadata keys each chim driver reads. blank = the driver default, shown as the placeholder.
    // Kept out of the form (not shown as fields or under Other stored values): voice sample folders, the audio cache
    // revision and the generic default voice. Existing values stay in metadata through form saves.
    const hiddenKeys = new Set(['voice_directories','cache_revision','default_voice']);
    const voiceMap = {name:'imported_chim_voice_compat',type:'json',label:'Imported Voice Map',
        help:'Game voice names mapped to provider voices, as {"voice_map": {"femalenord": "…"}}. Only connectors imported from CHIM need it.'};
    const xttsLanguages = ['ar','pt','zh-cn','cs','nl','en','fr','de','it','pl','ru','es','tr','ja','ko','hu','hi'];
    const cartesiaLanguages = ['en','de','es','fr','ja','pt','zh','hi','ko','it','nl','pl','ru','sv','tr','tl','bg','ro','ar','cs','el','fi','hr','ms','sk','da','ta','uk','hu','no','vi','bn','th','he','ka','id','te','gu','kn','ml','mr','pa','or','ur'];
    const providerFields = {
        pockettts:[
            {name:'api_format',type:'select',values:['audio_cpp','legacy'],placeholder:'detect from URL',help:'audio_cpp for the DwemerDistro C++ runtime, legacy for the older Python bridge. Blank detects it from the URL (port 8086 is audio.cpp).'},
            {name:'model',type:'string',placeholder:'pocket-tts',help:'audio.cpp model ID.'},
            {name:'language',type:'string',placeholder:'en'}],
        higgs:[{name:'model',type:'string',placeholder:'higgs-v3',help:'Model ID on the Higgs service.'}],
        chatterbox:[{name:'language',type:'string',placeholder:'en',help:'Chatterbox Turbo speaks English only; another language refuses lines.'},voiceMap],
        'xtts-fastapi':[{name:'language',type:'select',values:xttsLanguages,placeholder:'en'},voiceMap],
        omnivoice:[
            {name:'service_language',type:'string',required:true,help:'Required. The active language library of the OmniVoice service, such as sk. Switch the library on the service and change this with it.'},
            {name:'speed',type:'number',min:0.5,max:1.5,step:0.05,help:'Sent only when set. 0.5 to 1.5.'},
            voiceMap],
        inworld:[
            {name:'model_id',type:'string',placeholder:'inworld-tts-2'},
            {name:'language',type:'string',placeholder:'en-US'},
            {name:'workspace',type:'string',help:'Needed only for voice cloning.'},
            {name:'speed',type:'number',min:0.5,max:1.5,step:0.05,placeholder:'1.0'},
            {name:'temperature',type:'number',min:0,max:2,step:0.05,placeholder:'1.0'},
            {name:'PARALINGUISTIC_TAGS_DICTIONARY',type:'json',label:'Sound Tags Dictionary',help:'Optional {"tags": [{"tag": "[laugh]", "type": "sound", "on": true}]}; otherwise the documented Inworld sounds.'},
            voiceMap],
        cartesia:[
            {name:'language',type:'select',values:cartesiaLanguages,placeholder:'en',help:'Base codes only; regional codes such as en-US are refused.'},
            {name:'speed',type:'number',min:0.6,max:1.5,step:0.05,help:'Sent only when set. 0.6 to 1.5.'},
            voiceMap],
    };
    // Donor "NPC Fallbacks" (shared connector metadata keys), shown as the connector's default voices. The section help
    // explains both; the keys, their metadata storage and the provider checks are unchanged.
    const fallbackFields = [
        {name:'default_male_voice_id',type:'string',label:'Default male voice',describedBy:'tts-default-voices-help'},
        {name:'default_female_voice_id',type:'string',label:'Default female voice',describedBy:'tts-default-voices-help'},
    ];
    const fieldLabel = (field) => field.label || field.name.replace(/[_-]+/g,' ').trim().toLowerCase().replace(/\b\w/g,(c) => c.toUpperCase());
    const isDescriptor = (value) => Boolean(value && typeof value === 'object' && !Array.isArray(value) && Object.hasOwn(value,'type') && Object.hasOwn(value,'description'));

    const api = async (path, body, method = 'PATCH', target = entity) => {
        const response = await fetch(root.dataset.apiBase + '/' + target + path, {cache:'no-store',headers:{Accept:'application/json',...(body ? {'Content-Type':'application/json'} : {})},...(body ? {method,body:JSON.stringify(body)} : {})});
        let data = null;
        try { data = await response.json(); } catch { /* handled below */ }
        if (!response.ok || !data) throw Object.assign(new Error(data?.error || 'The connector could not be loaded or saved.'),{status:response.ok ? 0 : response.status});
        return data;
    };
    // Optional reads for the card usage lines; the page never waits on them.
    const optional = async (path) => {
        try {
            const response = await fetch(root.dataset.apiBase + path,{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(4000)});
            return response.ok ? await response.json() : null;
        } catch { return null; }
    };
    // Settings assignments (NPC voice, Player voice) and profile references, by connector ID (donor "N assignments").
    const readUsage = async () => {
        const [assigned,profiles] = await Promise.all([optional('/config/tts.npc_connector_id'),optional('/profile?limit=500')]);
        const settings = new Map();
        for (const [name,entry] of Object.entries(assigned?.connectors || {})) {
            if (entry?.type !== 'tts' || !validId(entry.connector_id) || entry.missing) continue;
            settings.set(entry.connector_id,[...(settings.get(entry.connector_id) || []),name + (entry.enabled === false ? ' (Off)' : '')]);
        }
        const profileCounts = new Map();
        const complete = Array.isArray(profiles?.items) && Number(profiles.total) <= profiles.items.length;
        for (const profile of Array.isArray(profiles?.items) ? profiles.items : []) {
            if (validId(profile?.tts_connector_id)) profileCounts.set(profile.tts_connector_id,(profileCounts.get(profile.tts_connector_id) || 0) + 1);
        }
        return {settings,profileCounts,profilesKnown:Array.isArray(profiles?.items),complete,settingsKnown:Boolean(assigned)};
    };
    const usageText = (usage,id) => {
        if (!usage) return null;
        const used = usage.settings.get(id) || [];
        const profileCount = usage.profileCounts.get(id) || 0;
        const total = used.length + profileCount;
        const known = usage.profilesKnown && usage.settingsKnown;
        const count = known ? `${total}${usage.complete ? '' : '+'} assignment${total === 1 ? '' : 's'}` : 'Assignments could not be read';
        const detail = [used.length ? 'Settings: ' + used.join(' · ') : '',profileCount ? `${profileCount} profile${profileCount === 1 ? '' : 's'}` : ''].filter(Boolean).join(' · ');
        return {count,detail,inUse:total > 0};
    };

    let schemaCache = null;
    let setupCache = {drivers:[],badges:[]};
    const groupedDrivers = (drivers) => {
        const rest = drivers.filter((driver) => !recommended.includes(driver));
        return [['Recommended',recommended.filter((driver) => drivers.includes(driver))],['Others',rest]].filter(([,list]) => list.length);
    };

    const cardHtml = (record,currentId,usage) => {
        const active = record.id === currentId;
        const known = !record.driver || setupCache.drivers.includes(record.driver);
        const badge = displayName(record.driver || '') + (known ? '' : ' (unavailable)');
        const used = usageText(usage,record.id);
        return `<div class="conn-card${active ? ' active' : ''}" data-id="${record.id}">
            <div class="conn-head"><a class="conn-link conn-name" href="${escape(listUrl({record:String(record.id)}))}"${active ? ' aria-current="page"' : ''}>${escape((record.label || (record.model || record.driver ? 'Unnamed · ' + (record.model || record.driver) : 'Unnamed connector')))}</a>${record.driver ? `<div class="conn-badge" data-cw-service data-driver="${escape(record.driver)}" data-url="${escape(record.url || '')}" data-known="${known ? 1 : 0}" data-name="${escape(displayName(record.driver))}">${escape(badge)}</div>` : ''}</div>
            <div class="conn-sub">${escape(record.url || (cloudUrls[record.driver] ? 'Default: ' + cloudUrls[record.driver] : ''))}</div>
            <div class="conn-usage${used?.inUse ? ' in-use' : ''}" data-usage>${used ? escape(used.count) + (used.detail ? `<span class="tts-usage-detail">${escape(used.detail)}</span>` : '') : 'Checking assignments…'}</div>
        </div>`;
    };
    const revealActive = () => {
        const activeCard = listBox.querySelector('.active');
        if (!activeCard) return;
        const top = activeCard.getBoundingClientRect().top - listBox.getBoundingClientRect().top + listBox.scrollTop;
        if (top < listBox.scrollTop || top + activeCard.offsetHeight > listBox.scrollTop + listBox.clientHeight) listBox.scrollTop = top - 8;
    };
    const renderList = (list,currentId) => {
        const total = Number(list.total) || 0;
        const empty = list.items.length ? ''
            : offset > 0 ? `<p class="connector-list-status">No connectors on this page. <a href="${escape(url({...(query ? {q:query} : {})}))}">First page</a></p>`
            : query ? `<p class="connector-list-status">No connectors match “${escape(query)}”. <a href="${escape(url({}))}">Clear search</a></p>`
            : '<p class="connector-list-status">No TTS connectors yet. Choose New to add one.</p>';
        listBox.innerHTML = list.items.map((record) => cardHtml(record,currentId,null)).join('') + empty;
        listBox.removeAttribute('aria-busy');
        listFoot.innerHTML = `<p>${total} ${total === 1 ? 'connector' : 'connectors'}${query ? ' found' : ''}</p>`
            + `<div class="pages">${offset > 0 ? `<a href="${escape(url({...(query ? {q:query} : {}),offset:String(Math.max(0,offset - PAGE))}))}">Previous</a>` : '<span></span>'}${offset + list.items.length < total ? `<a href="${escape(url({...(query ? {q:query} : {}),offset:String(offset + PAGE)}))}">Next</a>` : ''}</div>`
            + `<p><a href="${escape(settingsUrl)}">Assign in Settings</a> · <a href="${escape(url({tab:'profiles'}))}">Profiles</a> · <a href="${escape(uiBase)}/entity/${escape(entity)}">Open existing editor</a></p>`;
        revealActive();
        document.fonts?.ready.then(revealActive);
    };
    const decorateUsage = (usage) => {
        for (const card of listBox.querySelectorAll('.conn-card[data-id]')) {
            const line = card.querySelector('[data-usage]');
            const used = usageText(usage,Number(card.dataset.id));
            if (!line || !used) continue;
            line.classList.toggle('in-use',used.inUse);
            line.textContent = used.count;
            if (used.detail) { const detail = document.createElement('span'); detail.className = 'tts-usage-detail'; detail.textContent = used.detail; line.append(detail); }
        }
        revealActive();
    };

    // Shared locks: while a write is in flight or its outcome is unknown, no other write may start.
    const lockable = () => root.querySelectorAll('#connector-form :is(input,select,textarea,button), [data-import]');
    const runLocked = async (work) => {
        const locks = [...lockable()].map((control) => [control,control.disabled]);
        pending = true;
        for (const [control] of locks) control.disabled = true;
        try { return await work(); }
        finally {
            pending = false;
            if (!disposed) for (const [control,disabled] of locks) if (control.isConnected) control.disabled = disabled || (uncertain && !control.matches('#connector-form :is(input,select,textarea)'));
            root.dispatchEvent(new Event('connector-unlocked'));
        }
    };
    // A modal dialog that closes on Escape/Cancel (unless busy) and returns focus to the button that opened it.
    const openDialog = (className,title,opener) => {
        const dialog = document.createElement('dialog');
        const titleId = className + '-title';
        dialog.className = 'connector-action-dialog ' + className;
        dialog.setAttribute('aria-labelledby',titleId);
        dialog.innerHTML = `<form method="dialog"><div class="chim-dialog-head"><h2 id="${titleId}">${escape(title)}</h2><button type="button" class="chim-dialog-close" aria-label="Close" data-dismiss>×</button></div><div data-body></div><p role="status" data-status></p><div class="btn-row chim-dialog-foot" data-buttons></div></form>`;
        // Close/Cancel are plain buttons (the shared theme paints submit buttons as Save).
        dialog.addEventListener('click',(event) => { if (event.target.closest?.('[data-dismiss]') && !dialog.dataset.busy) dialog.close(); });
        dialog.addEventListener('cancel',(event) => { event.preventDefault(); if (!dialog.dataset.busy) dialog.close(); });
        dialog.addEventListener('close',() => { dialog.remove(); if (opener?.isConnected && !dialog.dataset.leaving) opener.focus(); },{once:true});
        root.append(dialog);
        return dialog;
    };

    const render = async () => {
        const usagePromise = readUsage();
        const [schema,setup,list] = await Promise.all([api('/_schema'),api('/_setup'),api('?' + new URLSearchParams({limit:String(PAGE),offset:String(offset),q:query}))]);
        schemaCache = schema;
        setupCache = {drivers:Array.isArray(setup.drivers) ? setup.drivers : [],badges:Array.isArray(setup.badges) ? setup.badges : []};
        const search = root.querySelector('.list-filters input[name=q]');
        if (search) search.value = query;
        let id = creating ? null : params.has('record') ? requested : null;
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
        renderList(list,id);
        usagePromise.then((usage) => { if (!disposed) decorateUsage(usage); });
        window.ChimConnectorCSV?.bind(root,{api,schema,setup:setupCache,url:listUrl,locked:() => pending || uncertain,importButton:root.querySelector('[data-import]'),status:transferStatus});
        const placeholder = (title,body,alert = false) => {
            content.innerHTML = `<div class="placeholder"${alert ? ' role="alert"' : ''}><strong>${escape(title)}</strong><p>${body}</p></div>`;
        };
        if (openError) {
            const notFound = openError.status === 404;
            placeholder(notFound ? 'This connector could not be found.' : 'Could not open the connector editor.',
                (notFound ? 'It may have been deleted. Select another connector from the list.' : 'Select it again from the list or reload the page.')
                + ` <a href="${escape(listUrl())}">Open connector list</a>`,true);
            return;
        }
        if (!creating && !id) {
            placeholder('No connector selected','Choose a connector on the left, or New to add one.');
            return;
        }
        bindEditor({schema,item,id});
    };

    const bindEditor = ({schema,item,id}) => {
        const currentId = id;
        const setup = setupCache;
        const fields = schema.fields.filter((field) => !field.generated && !field.write_only && (id ? field.writable_on_update : field.writable_on_create));
        const has = (name) => fields.some((field) => field.name === name);
        const fieldOf = (name) => fields.find((field) => field.name === name);
        const preferred = setup.drivers.includes('pockettts') ? 'pockettts' : setup.drivers[0] || '';
        // A new connector starts as the donor's create_blank: "New TTS Connector" on the preferred local service.
        const start = id ? item : {label:'New TTS Connector',driver:preferred,url:localUrls[preferred] || '',metadata:{}};
        const savedMeta = item.metadata && typeof item.metadata === 'object' && !Array.isArray(item.metadata) ? item.metadata : {};
        const metadataReadable = !id || item.metadata == null || (typeof item.metadata === 'object' && (!Array.isArray(item.metadata) || item.metadata.length === 0));
        let meta = structuredClone(id ? savedMeta : start.metadata);
        const editableMetadata = () => Object.fromEntries(Object.entries(meta).filter(([name]) => !hiddenKeys.has(name)));
        let originalMeta = JSON.stringify(id ? savedMeta : {});
        const originalMetaValue = id ? item.metadata ?? null : null;
        const badges = [...setup.badges].sort((a,b) => String(a.label).toLowerCase().localeCompare(String(b.label).toLowerCase()));
        const value = (name) => start[name] ?? '';
        const storedDriver = String(value('driver'));

        const driverOptions = () => {
            const option = (driver) => `<option value="${escape(driver)}"${driver === storedDriver ? ' selected' : ''}>${escape(displayName(driver))}</option>`;
            return `<select id="c-driver" name="driver" aria-describedby="help-driver">${storedDriver === '' ? '<option value="" selected>Select service</option>' : ''}`
                + (storedDriver !== '' && !setup.drivers.includes(storedDriver) ? `<option value="${escape(storedDriver)}" selected>Unavailable: ${escape(displayName(storedDriver))}</option>` : '')
                + groupedDrivers(setup.drivers).map(([label,list]) => `<optgroup label="${escape(label)}">${list.map(option).join('')}</optgroup>`).join('') + '</select>';
        };
        // Donor API Badge select: keys with a stored value first (🟢), then "— Missing Key —" and the empty records (🔴).
        const keyOptions = () => {
            const stored = String(value('api_badge_id'));
            const option = (badge) => `<option value="${badge.id}" data-empty="${badge.configured ? 0 : 1}"${String(badge.id) === stored ? ' selected' : ''}>${badge.configured ? '🟢 ' + escape(badge.label) : '🔴 ' + escape(badge.label) + ' — No key'}</option>`;
            const empty = badges.filter((badge) => !badge.configured);
            return `<select id="api_badge_id" name="api_badge_id" aria-describedby="api_key_notice help-api_badge_id"><option value="">Global default</option>`
                + (stored !== '' && !badges.some((badge) => String(badge.id) === stored) ? `<option value="${escape(stored)}" selected>Missing shared key</option>` : '')
                + badges.filter((badge) => badge.configured).map(option).join('')
                + (empty.length ? '<option value="" disabled>— Missing Key —</option>' + empty.map(option).join('') : '') + '</select>';
        };
        const unknownDriver = id && item.driver && !setup.drivers.includes(item.driver)
            ? `<div class="notice" role="note">${escape(displayName(item.driver))} is not available as a TTS service on this server. Its saved settings and assignments are kept; choose a supported service to replace it.</div>` : '';
        const badMetadata = metadataReadable ? '' : '<div class="notice" role="alert">The saved metadata is not a JSON object, so provider settings cannot be edited here. Use the existing editor to inspect it.</div>';

        content.innerHTML = `<form id="connector-form" novalidate>${unknownDriver}${badMetadata}
            <div class="btn-row tts-action-row">
                <button type="submit" class="btn-save">${id ? 'Save' : 'Create'}</button>
                ${id ? `<button type="button" class="btn-secondary" data-export>Export CSV</button>
                <button type="button" class="btn-secondary" data-clone>Clone</button>
                <button type="button" class="btn-danger" data-delete aria-haspopup="dialog">Delete</button>` : `<a class="btn-cancel" data-cancel href="${escape(listUrl())}">Cancel</a>`}
            </div>
            <div class="orm-note connector-readiness">${id ? 'Please save any changes before testing to ensure the latest settings are used.' : 'Nothing is saved until you choose Create. The connector then opens at its new ID.'}
            </div>
            <p class="connector-save-status" data-save-status role="status"></p>
            <div class="editor-grid">
                ${has('label') ? `<div class="field-block"><label for="c-label">Name</label><input type="text" id="c-label" name="label" value="${escape(value('label'))}" ${fieldOf('label').max_length ? ` maxlength="${fieldOf('label').max_length}"` : ''} aria-describedby="help-label"><div class="field-help" id="help-label">This label appears in profile and player connector pickers.</div></div>` : ''}
                ${has('driver') ? `<div class="field-block"><label for="c-driver">Service</label>${driverOptions()}<div class="field-help" id="help-driver">The provider driver this connector loads at runtime.</div></div>` : ''}
                ${has('url') ? `<div class="field-block" id="url_block"><label for="c-url">URL</label><input type="url" id="c-url" name="url" value="${escape(value('url'))}" aria-describedby="help-url url_error" inputmode="url"><div class="field-help" id="help-url">Used for providers that expose a local or remote HTTP endpoint.</div><div class="field-error" id="url_error" aria-live="polite"></div></div>` : ''}
                ${has('api_badge_id') ? `<div class="field-block" id="api_badge_block"><label for="api_badge_id">API Badge</label>${keyOptions()}<div id="api_key_notice" class="api-key-notice" aria-live="polite"></div><div class="field-help" id="help-api_badge_id">Cloud TTS providers require an API key. <a data-keys-link href="#">Manage API Keys</a></div></div>` : ''}
            </div>
            ${has('metadata') && metadataReadable ? `<section class="meta-group active" data-fallback-group aria-labelledby="tts-default-voices-title" aria-describedby="tts-default-voices-help"><h3 id="tts-default-voices-title">NPC fallback voices</h3><p class="field-help" id="tts-default-voices-help">Used when there is no assigned or compatible race voice. Male is the default when gender is unknown.</p><div class="inline-two" data-fallback-fields></div></section>
            <div class="meta-group active" data-provider-group><h3 data-provider-title></h3><p class="field-help tts-voice-help" data-voice-help></p><div class="inline-two" data-provider-fields></div></div>
            <div class="meta-group active" data-other-group hidden><h3>Other stored values</h3><p class="field-help">Saved on this connector but not read by the selected service. They are kept unless you clear them.</p><div class="inline-two" data-other-fields></div></div>` : ''}
            ${id ? '<p class="orm-note connector-readiness" data-readiness role="status">Checking saved configuration…</p>' : ''}
            <details class="collapsible tts-advanced"><summary class="collapsible-header">Advanced</summary><div class="collapsible-content">
                ${has('voice_field') ? `<div class="field-block"><label for="c-voice_field">Voice Field</label><input type="text" id="c-voice_field" name="voice_field" value="${escape(value('voice_field'))}" placeholder="voiceid" aria-describedby="help-voice_field"><div class="field-help" id="help-voice_field">The NPC voice value this connector sends. Blank uses voiceid.</div></div>` : ''}
                ${has('metadata') && metadataReadable ? `<div class="field-block"><label for="c-metadata">Metadata JSON</label><textarea id="c-metadata" rows="10" spellcheck="false" aria-describedby="help-metadata"></textarea><div class="field-help" id="help-metadata">The whole metadata object. Edits here apply when the box loses focus and replace the fields above.</div></div>` : ''}
            </div></details>
            ${id ? '<section data-tts-test data-cw-test-host aria-label="Test the saved connector"></section>' : ''}
        </form>`;

        const form = content.querySelector('#connector-form');
        const feedback = form.querySelector('[data-save-status]');
        const submit = form.querySelector('button[type=submit]');
        const driver = form.elements.namedItem('driver');
        const urlInput = form.elements.namedItem('url');
        const key = form.elements.namedItem('api_badge_id');
        const rawMeta = form.querySelector('#c-metadata');
        const columnControls = ['label','driver','url','api_badge_id','voice_field'].map((name) => form.elements.namedItem(name)).filter(Boolean);
        // A new draft starts clean too: its prefilled values are still sent on Create.
        let original = new Map(columnControls.map((control) => [control.name,control.value]));
        const invalid = new Map();
        let syncTest = () => {};
        const metaChanged = () => metadataReadable && has('metadata') && JSON.stringify(meta) !== originalMeta;
        const refresh = () => {
            dirty = columnControls.some((control) => control.value !== original.get(control.name)) || metaChanged();
            root.dataset.connectorDirty = dirty ? '1' : '';
            submit.disabled = pending || uncertain || invalid.size > 0 || (Boolean(id) && !dirty);
            for (const action of form.querySelectorAll('[data-clone],[data-delete],[data-export]')) action.disabled = pending || uncertain;
            syncTest();
        };
        root.addEventListener('connector-unlocked',refresh);
        const setInvalid = (control,message,errorBox) => {
            if (message) invalid.set(control,message); else invalid.delete(control);
            control.setAttribute('aria-invalid',message ? 'true' : 'false');
            if (errorBox) errorBox.textContent = message || '';
        };

        // API Badge notice and the exact key record link (API Keys returns to this connector).
        const updateKeyState = () => {
            if (!key) return;
            const notice = form.querySelector('#api_key_notice');
            const badge = setup.badges.find((entry) => String(entry.id) === key.value);
            const needs = keyDrivers.includes(driver?.value);
            if (key.value === '') { notice.className = 'api-key-notice'; notice.textContent = 'Uses the matching Global key when available.' + (needs ? ` ${displayName(driver.value)} requires a key.` : ''); }
            else if (!badge) { notice.className = 'api-key-notice warn'; notice.textContent = 'This key record is missing. Choose another key to replace it.'; }
            else if (!badge.configured) { notice.className = 'api-key-notice warn'; notice.textContent = 'Selected API badge does not have a configured key yet.'; }
            else { notice.className = 'api-key-notice ok'; notice.textContent = 'Selected API badge is configured.'; }
            const keysLink = form.querySelector('[data-keys-link]');
            keysLink.href = url({tab:'keys',from:tab,...(currentId ? {from_record:String(currentId)} : {})}) + (badge ? '#key-record-' + badge.id : '');
            keysLink.textContent = badge ? `Open “${badge.label}” in API Keys` : 'Manage API Keys';
        };
        key?.addEventListener('change',updateKeyState);

        // URL: a full http(s) address; cloud services need https. Blank on a cloud service uses the server default.
        const checkUrl = () => {
            if (!urlInput) return;
            const text = urlInput.value.trim();
            let message = '';
            if (text !== '') {
                try {
                    const parsed = new URL(text);
                    if (!['http:','https:'].includes(parsed.protocol)) message = 'Use an http:// or https:// address.';
                    else if (keyDrivers.includes(driver?.value) && parsed.protocol !== 'https:') message = `${displayName(driver.value)} needs an https:// address.`;
                    else if (parsed.search || parsed.hash) message = 'Remove the query or fragment from the address.';
                } catch { message = 'Enter a full address, such as http://127.0.0.1:8020.'; }
            }
            setInvalid(urlInput,message,form.querySelector('#url_error'));
        };
        urlInput?.addEventListener('input',checkUrl);

        // Metadata controls: each changes only its own key; blank restores a seeded form description or removes the key.
        const writeMeta = (name,next) => {
            if (next === undefined) {
                if (isDescriptor(savedMeta[name])) meta[name] = structuredClone(savedMeta[name]);
                else delete meta[name];
            } else meta[name] = next;
            if (rawMeta && document.activeElement !== rawMeta) rawMeta.value = JSON.stringify(editableMetadata(),null,2);
            refresh();
        };
        const fieldBlock = (field,group) => {
            const stored = meta[field.name];
            const descriptor = isDescriptor(stored) ? stored : null;
            const current = descriptor ? undefined : stored;
            const controlId = 'meta-' + group + '-' + field.name.replace(/[^A-Za-z0-9_-]/g,'_');
            const block = document.createElement('div');
            block.className = 'field-block' + (field.type === 'json' ? ' wide' : '');
            const label = document.createElement('label');
            label.htmlFor = controlId;
            label.textContent = fieldLabel(field);
            if (field.required) { const tag = document.createElement('span'); tag.className = 'value-tag warn'; tag.textContent = 'Required'; label.append(tag); }
            const type = field.type || (Array.isArray(current) || (current && typeof current === 'object') ? 'json' : typeof current === 'number' ? 'number' : typeof current === 'boolean' ? 'bool' : 'string');
            let control;
            const choices = field.values || descriptor?.values;
            if (type === 'bool' || (type !== 'json' && choices)) {
                control = document.createElement('select');
                const fallback = field.placeholder || (type === 'bool' ? 'service default' : 'driver default');
                control.add(new Option(`Default (${fallback})`,''));
                const list = type === 'bool' ? [['true','Enabled'],['false','Disabled']] : choices.map((choice) => [String(choice),String(choice)]);
                for (const [optionValue,optionLabel] of list) control.add(new Option(optionLabel,optionValue));
                const text = current === undefined || current === null ? '' : String(current);
                if (text !== '' && !list.some(([optionValue]) => optionValue === text)) control.add(new Option('Stored value: ' + text,text));
                control.value = text;
            } else if (type === 'json' || type === 'longstring') {
                control = document.createElement('textarea');
                control.rows = 4;
                control.spellcheck = false;
                control.value = current === undefined ? '' : typeof current === 'string' && type === 'longstring' ? current : JSON.stringify(current,null,2);
            } else {
                control = document.createElement('input');
                control.type = type === 'number' ? 'number' : 'text';
                if (type === 'number') { control.step = String(field.step ?? 'any'); if (field.min !== undefined) control.min = String(field.min); if (field.max !== undefined) control.max = String(field.max); }
                control.value = current === undefined || current === null ? '' : typeof current === 'object' ? JSON.stringify(current) : String(current);
                if (field.placeholder) control.placeholder = field.placeholder;
            }
            control.id = controlId;
            control.dataset.metaKey = field.name;
            block.append(label,control);
            const error = document.createElement('div');
            error.className = 'field-error';
            error.id = controlId + '-error';
            error.setAttribute('aria-live','polite');
            const helpText = [field.help,descriptor?.description && descriptor.description !== field.help ? descriptor.description : ''].filter(Boolean).join(' ');
            const describedBy = [error.id];
            if (helpText) {
                const note = document.createElement('div');
                note.className = 'field-help';
                note.id = controlId + '-help';
                note.textContent = helpText;
                block.append(note);
                describedBy.unshift(note.id);
            }
            block.append(error);
            if (field.describedBy) describedBy.unshift(field.describedBy);
            control.setAttribute('aria-describedby',describedBy.join(' '));
            const apply = () => {
                const text = control.value;
                if (text.trim() === '') {
                    // A missing required value is reported (readiness also refuses it) but does not block saving other edits.
                    setInvalid(control,'',error);
                    if (field.required) error.textContent = 'This service needs a value before it can speak.';
                    writeMeta(field.name,undefined);
                    return;
                }
                let next;
                if (type === 'bool') next = text === 'true';
                else if (type === 'number') {
                    next = Number(text);
                    if (!Number.isFinite(next)) { setInvalid(control,'Enter a number.',error); refresh(); return; }
                    if ((field.min !== undefined && next < field.min) || (field.max !== undefined && next > field.max)) { setInvalid(control,`Use a value from ${field.min} to ${field.max}; the service refuses others.`,error); refresh(); return; }
                } else if (type === 'json') {
                    try { next = JSON.parse(text); } catch { setInvalid(control,'Enter valid JSON. The previous value is kept.',error); refresh(); return; }
                } else {
                    next = text;
                    if (field.pattern && !field.pattern.test(text.trim())) { setInvalid(control,'This value has an unexpected form; check it before saving.',error); refresh(); return; }
                }
                setInvalid(control,'',error);
                writeMeta(field.name,next);
            };
            control.addEventListener(control.tagName === 'SELECT' ? 'change' : 'input',apply);
            if (field.required && (current === undefined || current === '')) error.textContent = 'This service needs a value before it can speak.';
            return block;
        };
        const renderMeta = () => {
            if (!has('metadata') || !metadataReadable) return;
            for (const control of form.querySelectorAll('[data-meta-key]')) invalid.delete(control);
            const current = driver?.value || '';
            const schemaFields = providerFields[current] || [];
            const claimed = new Set([...schemaFields,...fallbackFields].map((field) => field.name).concat([...hiddenKeys]));
            const fallbackBox = form.querySelector('[data-fallback-fields]');
            fallbackBox.replaceChildren(...fallbackFields.map((field) => fieldBlock(field,'shared')));
            form.querySelector('[data-provider-title]').textContent = (current ? providerTitle(current) : 'TTS') + ' Settings';
            form.querySelector('[data-voice-help]').textContent = voiceHelp[current] || '';
            const providerBox = form.querySelector('[data-provider-fields]');
            if (schemaFields.length) {
                providerBox.className = 'inline-two';
                providerBox.replaceChildren(...schemaFields.map((field) => fieldBlock(field,current)));
            } else {
                providerBox.className = 'settings-empty-note';
                providerBox.textContent = current && !setup.drivers.includes(current) ? 'This service is not available on this server, so its settings are listed under Other stored values.'
                    : 'This TTS provider does not have any connector-level settings to configure here.';
            }
            const others = Object.keys(meta).filter((name) => !claimed.has(name));
            const otherGroup = form.querySelector('[data-other-group]');
            otherGroup.hidden = others.length === 0;
            form.querySelector('[data-other-fields]').replaceChildren(...others.map((name) => fieldBlock({name,label:name},'other')));
            if (rawMeta && document.activeElement !== rawMeta) rawMeta.value = JSON.stringify(editableMetadata(),null,2);
        };
        rawMeta?.addEventListener('input',() => {
            try {
                const parsed = rawMeta.value.trim() === '' ? {} : JSON.parse(rawMeta.value);
                if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) throw new Error();
                setInvalid(rawMeta,'');
            } catch { setInvalid(rawMeta,'Metadata must be a JSON object.'); feedback.textContent = 'Metadata JSON must be one object before it can be saved.'; }
            refresh();
        });
        rawMeta?.addEventListener('change',() => {
            if (invalid.has(rawMeta)) return;
            const parsed = rawMeta.value.trim() === '' ? {} : JSON.parse(rawMeta.value);
            for (const name of Object.keys(meta)) {
                if (!hiddenKeys.has(name) && !Object.hasOwn(parsed,name)) delete meta[name];
            }
            for (const [name,value] of Object.entries(parsed)) {
                if (!hiddenKeys.has(name)) Object.defineProperty(meta,name,{value,writable:true,enumerable:true,configurable:true});
            }
            feedback.textContent = '';
            renderMeta();
            refresh();
        });

        // Service change (donor syncDriverFields): URL and API Badge follow the service unless they hold the user's value.
        let previousDriver = driver?.value || '';
        const sync = (changed) => {
            const current = driver?.value || '';
            const known = setup.drivers.includes(current);
            if (changed && urlInput) {
                const text = urlInput.value.trim();
                const previousDefault = localUrls[previousDriver] || '';
                if (text === '' || text === previousDefault) urlInput.value = localUrls[current] || '';
            }
            const urlBlock = form.querySelector('#url_block');
            if (urlBlock && urlInput) {
                urlBlock.hidden = known && !localUrls[current] && !cloudUrls[current] && urlInput.value === '';
                urlInput.placeholder = cloudUrls[current] ? 'Default: ' + cloudUrls[current] : localUrls[current] || '';
            }
            const keyBlock = form.querySelector('#api_badge_block');
            if (keyBlock && key) keyBlock.hidden = known && !keyDrivers.includes(current) && key.value === '';
            previousDriver = current;
            checkUrl();
            updateKeyState();
        };
        driver?.addEventListener('change',() => {
            sync(true);
            renderMeta();
            const moved = Object.keys(meta).filter((name) => !(providerFields[driver.value] || []).some((field) => field.name === name) && !fallbackFields.some((field) => field.name === name) && !hiddenKeys.has(name));
            feedback.textContent = `Service changed to ${displayName(driver.value)}.` + (moved.length ? ' Values it does not read are listed under Other stored values.' : '');
            refresh();
        });
        key?.addEventListener('change',() => { sync(false); refresh(); });

        // Saved configuration check (not a provider test).
        const readinessStatus = form.querySelector('[data-readiness]');
        let readinessCheck = 0;
        const readReadiness = async () => {
            const {connector} = await api('/' + currentId + '/readiness');
            const message = connector?.readiness?.message;
            if (typeof message !== 'string' || message === '') throw new Error('Invalid readiness response.');
            return {status:connector.readiness.status,message};
        };
        const checkReadiness = async () => {
            if (!readinessStatus) return;
            const check = ++readinessCheck;
            readinessStatus.textContent = 'Checking saved configuration…';
            try {
                const {status,message} = await readReadiness();
                if (disposed || check !== readinessCheck) return;
                readinessStatus.textContent = 'Saved configuration: ' + (status === 'configured' ? message : message + ' Provider not tested.');
                readinessStatus.dataset.state = status;
            } catch {
                if (disposed || check !== readinessCheck) return;
                readinessStatus.textContent = 'Could not check saved configuration. Provider not tested.';
                readinessStatus.dataset.state = 'error';
            }
        };
        if (currentId) void checkReadiness();

        // Inline test (workbench Test tab): speaks the typed line through the saved connector only after an explicit
        // Run test, with the same Request / Result layout and status words as the LLM, STT and ITT tests. Nothing is
        // retried automatically. A save clears the audio, since it came from the settings saved before; leaving the
        // page aborts the request and frees the audio. API details (connector-workbench.js) show the JSON sent to
        // chim and its answer: a JSON failure as parsed, WAV audio only as its status, type and size.
        const testHost = form.querySelector('[data-tts-test]');
        if (testHost) {
            testHost.classList.add('cw-inline-test');
            testHost.innerHTML = `<div class="cw-run">
                <section class="cw-run-card" aria-labelledby="tts-run-title"><h3 class="cw-run-title" id="tts-run-title">Request</h3>
                    <dl class="cw-run-facts" data-test-summary></dl>
                    <div class="tts-test-fields">
                        <label for="tts-test-text">Text To Synthesize</label>
                        <textarea id="tts-test-text" rows="4" maxlength="300">In Skyrim's land of snow and ice, where dragons soar and snowstorms bind the roads, a steady voice can still cut through the cold.</textarea>
                        <label for="tts-test-voice">Voice ID</label>
                        <input type="text" id="tts-test-voice" maxlength="128" autocomplete="off" spellcheck="false" value="TheNarrator" aria-describedby="tts-test-voice-help">
                        <div class="field-help" id="tts-test-voice-help">Blank uses the provider default.</div>
                    </div>
                    <div class="btn-row cw-run-actions"><button type="button" class="btn-secondary" data-cw-run>Run test</button></div>
                </section>
                <section class="cw-run-card cw-run-result" aria-labelledby="tts-result-title"><h3 class="cw-run-title" id="tts-result-title">Result</h3>
                    <div data-test-result aria-live="polite"></div>
                    <audio class="tts-test-audio" controls hidden aria-label="TTS test audio"></audio>
                </section></div>`;
            const summary = testHost.querySelector('[data-test-summary]');
            const speak = testHost.querySelector('[data-cw-run]');
            const result = testHost.querySelector('[data-test-result]');
            const voiceInput = testHost.querySelector('#tts-test-voice');
            const lineInput = testHost.querySelector('#tts-test-text');
            const audio = testHost.querySelector('audio');
            let details = null;
            const apiDetails = () => (details ||= window.ChimApiDetails?.mount(testHost.querySelector('.cw-run-result')) || null);
            const mimeOf = (response) => (response.headers.get('Content-Type') || '').split(';')[0].trim().slice(0,100);
            let audioUrl;
            let request;
            const describe = () => {
                let endpoint = '';
                try {
                    const url = new URL(item.url);
                    endpoint = ['http:','https:'].includes(url.protocol) ? url.origin + (url.pathname === '/' ? '' : url.pathname) : '';
                } catch { /* No endpoint to display. The saved driver still chooses the endpoint. */ }
                summary.innerHTML = `<dt>Connector</dt><dd>${escape((item.label || (item.model || item.driver ? 'Unnamed · ' + (item.model || item.driver) : 'Unnamed connector')))}</dd>
                    <dt>Service</dt><dd>${escape(displayName(item.driver || '') || 'Not set')}</dd>${endpoint ? `<dt>Endpoint</dt><dd>${escape(endpoint)}</dd>` : ''}`;
            };
            const p = (className,text) => Object.assign(document.createElement('p'),{className,textContent:text});
            // One status chip and one message (plain text), or the empty line when there is no heading.
            const report = (state,heading,text) => {
                if (!heading) { result.replaceChildren(p('cw-run-empty',text)); return; }
                const chip = p('cw-run-outcome',heading);
                chip.dataset.outcome = state;
                result.replaceChildren(chip,p('cw-run-message',text));
            };
            const clearAudio = () => {
                if (!audioUrl) return;
                audio.pause();
                audio.removeAttribute('src');
                audio.load();
                audio.hidden = true;
                URL.revokeObjectURL(audioUrl);
                audioUrl = null;
            };
            // POST /api/v1/tts/connector-test failure codes (VoicePreview::CONNECTOR_TEST_ERRORS); the server's fixed text is shown.
            const failure = (status,body) => {
                const said = typeof body?.error === 'string' && body.error ? body.error.slice(0,300) : '';
                if (status === 429) return ['warn','Busy',(said || 'Another preview is being generated.') + ' Nothing was sent to the provider; run the test again when it finishes.'];
                if (status === 422) return ['warn','Not ready',said || 'This TTS connector is not usable.'];
                if (status === 502) return ['fail','Failed',said || 'The TTS provider did not return usable audio.'];
                if (status === 504) return ['fail','Timed out',said || 'The TTS provider took too long to answer.'];
                if (status >= 400 && status < 500) return ['fail','Refused',(said || (status === 401 ? 'Sign in to the web server, then reload this page.' : `The server refused the test (HTTP ${status}).`)) + ' Nothing was sent to the provider.'];
                return ['fail','Failed',said || `The server could not run the test (HTTP ${status}).`];
            };
            syncTest = () => { speak.disabled = Boolean(request) || pending || uncertain; };
            window.addEventListener('pagehide',(event) => { if (!event.persisted) { request?.abort(); clearAudio(); } });
            root.addEventListener('connector-saved',() => {
                request?.abort();
                request = null;
                clearAudio();
                details?.clear();
                describe();
                report('','','Saved. Earlier audio was cleared.');
                syncTest();
            });
            speak.addEventListener('click',async () => {
                if (request || pending || uncertain) return;
                clearAudio();
                details?.clear();
                const text = lineInput.value.trim();
                const voice = voiceInput.value.trim();
                if (text === '') {
                    report('fail','Not tested','Enter text to synthesize.');
                    lineInput.focus();
                    return;
                }
                if (new TextEncoder().encode(voice).length > 128) {
                    report('fail','Not tested','The voice ID must fit within 128 bytes.');
                    voiceInput.focus();
                    return;
                }
                const mine = new AbortController();
                request = mine;
                syncTest();
                report('busy','Testing…','Generating audio…');
                const endpoint = apiRoot + '/tts/connector-test';
                const sent = {connector_id:currentId,voice_id:voice,text};
                const exchange = (answer) => { if (request === mine) apiDetails()?.show({method:'POST',url:endpoint,body:sent,response:answer}); };
                let response;
                try {
                    try {
                        response = await fetch(endpoint,{
                            method:'POST', cache:'no-store', signal:mine.signal,
                            headers:{Accept:'audio/wav, application/json','Content-Type':'application/json','X-Chim-Request':'voice-preview'},
                            body:JSON.stringify(sent),
                        });
                    } catch (error) {
                        if (request === mine && error.name !== 'AbortError') {
                            exchange(null);
                            report('fail','No result','No answer came back from the server. The provider may still have been called; nothing was retried.');
                        }
                        return;
                    }
                    if (!response.ok || response.headers.get('Content-Type') !== 'audio/wav') {
                        const answer = window.ChimApiDetails
                            ? await window.ChimApiDetails.readJson(response)
                            : {status:response.status,body:await response.json().catch(() => undefined)};
                        exchange(answer);
                        if (request !== mine) return;
                        if (!response.ok) report(...failure(response.status,answer.body ?? null));
                        else report('fail','No result','The server did not answer with WAV audio.');
                        return;
                    }
                    const blob = await response.blob();
                    if (request !== mine || disposed) return;
                    exchange({status:response.status,mime:mimeOf(response),bytes:blob.size,
                        binary:`WAV audio (${blob.size} bytes). The audio is not shown as text; play it above.`});
                    audioUrl = URL.createObjectURL(blob);
                    audio.src = audioUrl;
                    audio.hidden = false;
                    report('pass','Passed','The provider returned audio. Play it below.');
                    // An explicit test that returned audio; the service list may show it for this page session.
                    root.dispatchEvent(new CustomEvent('connector-tested',{detail:{id:currentId}}));
                } catch (error) {
                    if (request === mine && error.name !== 'AbortError') {
                        exchange({status:response.status,mime:mimeOf(response),binary:'The answer could not be read, so its content is not shown.'});
                        report('fail','No result','The audio could not be read. Nothing was retried.');
                    }
                } finally {
                    if (request === mine) request = null;
                    syncTest();
                }
            });
            describe();
            report('','','No test has run yet.');
            syncTest();
        }

        // Clone: copy the saved writable columns; credentials stay shared and the open draft is untouched.
        const cloneButton = form.querySelector('[data-clone]');
        cloneButton?.addEventListener('click',async () => {
            if (pending || uncertain) return;
            feedback.textContent = 'Cloning saved connector…';
            await runLocked(async () => {
                try {
                    const fresh = (await api('/' + currentId)).item;
                    const values = Object.fromEntries(schemaCache.fields.filter((field) => field.writable_on_create && !field.generated && !field.write_only && Object.hasOwn(fresh,field.name)).map((field) => [field.name,fresh[field.name]]));
                    values.label = (fresh.label || 'Connector') + ' Copy';
                    const result = await api('',values,'POST');
                    if (!validId(result.item?.id)) throw new Error('Invalid clone response.');
                    if (disposed) return;
                    feedback.textContent = `Saved “${fresh.label || 'Unnamed connector'}” cloned as “${result.item.label || 'Unnamed connector'}”. Unsaved edits were not copied. `;
                    feedback.append(Object.assign(document.createElement('a'),{href:listUrl({record:String(result.item.id)}),textContent:'Open cloned connector'}));
                } catch (error) {
                    uncertain = !error.status || error.status >= 500;
                    feedback.textContent = uncertain ? 'Clone outcome unknown. Reload the connector list before trying again. No automatic retry.' : error.message;
                }
            });
        });

        // Delete (donor confirm()): a dialog; the server refuses a connector still referenced and names the references.
        const deleteButton = form.querySelector('[data-delete]');
        deleteButton?.addEventListener('click',() => {
            if (pending || uncertain) return;
            const dialog = openDialog('connector-delete-dialog','Delete TTS connector',deleteButton);
            const body = dialog.querySelector('[data-body]');
            const status = dialog.querySelector('[data-status]');
            body.innerHTML = '<p data-question></p><p>Deletion cannot be undone. A connector still assigned to a profile or setting cannot be deleted.</p>';
            body.querySelector('[data-question]').textContent = `Delete “${item.label || 'Connector #' + currentId}”?${dirty ? ' Unsaved edits are discarded only if deletion succeeds.' : ''}`;
            dialog.querySelector('[data-buttons]').innerHTML = '<button type="button" class="btn-cancel" data-dismiss>Cancel</button><button type="button" class="btn-danger" data-confirm>Delete connector</button>';
            const cancel = dialog.querySelector('[data-buttons] [data-dismiss]');
            const confirm = dialog.querySelector('[data-confirm]');
            confirm.addEventListener('click',async () => {
                if (pending || uncertain) return;
                cancel.disabled = confirm.disabled = true;
                dialog.dataset.busy = '1';
                status.textContent = 'Deleting…';
                let deleted = false;
                await runLocked(async () => {
                    try {
                        const result = await api('/' + currentId,{},'DELETE');
                        if (result.deleted !== true) throw new Error('Invalid deletion response.');
                        if (disposed) return;
                        deleted = true;
                        dirty = false;
                        dialog.dataset.leaving = '1';
                        window.location.assign(listUrl());
                    } catch (error) {
                        uncertain = !error.status || error.status >= 500;
                        status.textContent = uncertain ? 'Deletion outcome unknown. Close and reload the connector list to check. Do not retry.' : error.message;
                    }
                });
                delete dialog.dataset.busy;
                if (!deleted) { cancel.disabled = false; confirm.disabled = uncertain; if (!uncertain) confirm.focus(); else cancel.focus(); }
            });
            dialog.showModal();
            cancel.focus();
        });

        window.ChimConnectorCSV?.bindExport({api,schema,id:currentId,button:form.querySelector('[data-export]'),status:feedback,locked:() => pending || uncertain});

        // Save/Create: only changed columns; metadata goes as one object when any of its keys changed.
        form.addEventListener('input',refresh);
        form.addEventListener('change',refresh);
        form.addEventListener('submit',async (event) => {
            event.preventDefault();
            if (pending || uncertain || (currentId && !dirty)) return;
            if (invalid.size) {
                const [control,message] = invalid.entries().next().value;
                feedback.textContent = 'Correct the highlighted value before saving: ' + message;
                control.closest('details')?.setAttribute('open','');
                control.focus();
                return;
            }
            const values = {};
            for (const control of columnControls) {
                const field = fieldOf(control.name);
                if (!field) continue;
                if (currentId && control.value === original.get(control.name)) continue;
                const text = control.name === 'label' || control.name === 'url' || control.name === 'voice_field' ? control.value.trim() : control.value;
                if (!currentId && text === '' && !field.required_on_create) continue;
                if (text === '' && field.nullable) values[control.name] = null;
                else if (field.type === 'integer') values[control.name] = Number(text);
                else values[control.name] = text;
            }
            if (metaChanged() || (!currentId && Object.keys(meta).length)) values.metadata = Object.keys(meta).length || originalMetaValue !== null ? meta : null;
            feedback.textContent = currentId ? 'Saving…' : 'Creating…';
            await runLocked(async () => {
                try {
                    const result = await api(currentId ? '/' + currentId : '',values,currentId ? 'PATCH' : 'POST');
                    if (disposed) return;
                    if (!validId(result?.item?.id) || (currentId !== null && result.item.id !== currentId)) throw new Error('Invalid connector response. Reload to check saved values.');
                    if (!currentId) {
                        dirty = false;
                        feedback.textContent = 'Created. Opening the new connector…';
                        window.location.assign(listUrl({record:String(result.item.id)}));
                        return;
                    }
                    item = result.item;
                    original = new Map(columnControls.map((control) => [control.name,control.value]));
                    originalMeta = JSON.stringify(item.metadata && typeof item.metadata === 'object' && !Array.isArray(item.metadata) ? item.metadata : {});
                    dirty = false;
                    const card = listBox.querySelector(`[data-id="${currentId}"]`);
                    if (card) {
                        card.querySelector('.conn-link').textContent = (item.label || (item.model || item.driver ? 'Unnamed · ' + (item.model || item.driver) : 'Unnamed connector'));
                        // The workbench draws the service icon from these; without it the badge keeps its text.
                        const badge = card.querySelector('.conn-badge');
                        if (badge && badge.hasAttribute('data-cw-icon')) Object.assign(badge.dataset,{driver:String(item.driver || ''),url:String(item.url || ''),known:!item.driver || setupCache.drivers.includes(item.driver) ? '1' : '0',name:displayName(item.driver || '')});
                        else if (badge) badge.textContent = displayName(item.driver || '');
                        card.querySelector('.conn-sub').textContent = item.url || (cloudUrls[item.driver] ? 'Default: ' + cloudUrls[item.driver] : '');
                    }
                    feedback.textContent = 'Connector saved.';
                    root.dispatchEvent(new Event('connector-saved'));
                    void checkReadiness();
                } catch (error) {
                    uncertain = !error.status || error.status >= 500;
                    feedback.textContent = uncertain ? 'Save outcome unknown. Copy your draft, then reload to inspect saved values before retrying.' : error.message;
                }
            });
            refresh();
        });

        sync(false);
        renderMeta();
        refresh();
        // Returning from API Keys lands on the key choice, whose list was just reloaded.
        if (key) {
            try {
                const back = new URL(document.referrer);
                if (back.origin === window.location.origin && back.pathname === uiBase + '/configuration' && new URLSearchParams(back.search).get('tab') === 'keys') key.focus();
            } catch { /* no usable referrer */ }
        }
    };

    render().catch((error) => {
        console.error(error);
        if (disposed) return;
        listBox.removeAttribute('aria-busy');
        listBox.innerHTML = '<p class="connector-list-status" role="alert">Could not load the connectors.</p>';
        content.innerHTML = `<div class="placeholder" role="alert"><strong>Could not open the connector editor.</strong><p><a href="${escape(listUrl())}">Reload the connector list</a></p></div>`;
    });
})();
