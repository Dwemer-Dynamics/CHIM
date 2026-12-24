/**
 * ITT Connector page (configuration?tab=ittcfg): the HerikaServer ui/itt_connectors.php layout, wording and edit flow
 * bound to chim's ITT connector records through /api/v1/edit/itt-connector.
 *
 * The donor edited one global connector and saved it as the active one. Here every record keeps its ID, Save never
 * changes which connector Settings or a profile uses, and keys are referenced by API badge ID only (never guessed
 * from a label). Test uses the same selected default vision connector as the game.
 */
(() => {
    'use strict';
    const root = document.querySelector('.connectors-page');
    if (!root || root.dataset.entity !== 'itt-connector' || window.ChimEditorRedirecting) return;
    const content = root.querySelector('#connector-content');
    // Legacy entity hashes still address the generic editor, as on every connector page.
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

    const entity = 'itt-connector';
    const tab = root.dataset.tab;
    const leftCol = root.querySelector('.connector-list-panel');
    const listBox = root.querySelector('#connector-list');
    const listFoot = root.querySelector('[data-list-foot]');
    const summaryBox = root.querySelector('[data-active-summary]');
    const params = new URLSearchParams(window.location.search);
    const creating = params.get('new') === '1';
    const requested = Number(params.get('record'));
    const requestedOffset = Number(params.get('offset'));
    const offset = Number.isSafeInteger(requestedOffset) && requestedOffset >= 0 ? requestedOffset : 0;
    const query = params.get('q') || '';
    const justSaved = params.get('saved') === '1';
    let dirty = false;
    let pending = false;
    let uncertain = false;
    let disposed = false;
    const validId = (value) => Number.isSafeInteger(value) && value > 0 && value <= 2147483647;
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[character]));
    const url = (values) => root.dataset.uiBase + '/configuration?' + new URLSearchParams({tab,...values});
    // Catalog links keep the current search and page.
    const listUrl = (values = {}) => url({...(query ? {q:query} : {}),...(offset ? {offset:String(offset)} : {}),...values});
    const settingsUrl = url({tab:'settings',settings_tab:'global-connectors'});

    // The donor page was an iframe: its 100vh rules (sticky column height) now measure the pilot frame.
    const frame = document.querySelector('.herika-embed');
    const sizeFrame = () => { if (frame?.clientHeight) root.style.setProperty('--connector-vh',(frame.clientHeight / 100) + 'px'); };
    sizeFrame();
    window.addEventListener('resize',sizeFrame);

    // Donor ITTConnector maps and conf_schema.json ITT titles, limited to the drivers chim runs.
    // Chim's "local" driver is the donor's "custom" (any OpenAI-compatible vision endpoint).
    const services = {
        openrouter:{name:'OpenRouter',title:'OpenRouter API',model:''},
        local:{name:'Custom',title:'Custom OpenAI-Compatible Service',model:'Model to use for image analysis.'},
        openai:{name:'OpenAI',title:'OpenAI/OpenRouter',model:''},
        llamacpp:{name:'llama.cpp',title:'llama.cpp server (multimodal /completion)',model:'Not used by llama.cpp; leave empty.'},
    };
    const groups = [['Recommended',['openrouter']],['Local / Self-Hosted',['local','llamacpp']],['Other Services',null]];
    const displayName = (driver) => services[driver]?.name || driver || 'Connector';
    const providerTitle = (driver) => services[driver]?.title || displayName(driver);
    const groupDrivers = (drivers) => {
        const rest = new Set(drivers);
        const grouped = groups.map(([label,order]) => [label,order ? order.filter((driver) => rest.has(driver)) : null]);
        for (const [,order] of grouped) for (const driver of order || []) rest.delete(driver);
        return grouped.map(([label,order]) => [label,order || [...rest]]).filter(([,order]) => order.length);
    };
    // Donor ittFieldLabel() and the descriptions of its provider fields; only "model" is read by chim's vision driver.
    const fieldLabel = (name) => ({API_KEY:'API Key',URL:'URL',url:'URL',AI_PROMPT:'Prompt',AI_VISION_PROMPT:'Vision Prompt'})[name]
        || name.replace(/[_-]+/g,' ').trim().toLowerCase().replace(/\b\w/g,(c) => c.toUpperCase());
    const donorOnly = {max_tokens:'Maximum tokens to generate',detail:'Low or high fidelity image understanding',
        AI_VISION_PROMPT:'Prompt to send to the vision model.',AI_PROMPT:'Prompt for the AI NPC to follow when describing the scene.'};
    const longText = new Set(['AI_PROMPT','AI_VISION_PROMPT']);
    const presets = root.ittPresets || [];

    const api = async (path, body, method = 'PATCH') => {
        const response = await fetch(root.dataset.apiBase + '/' + entity + path, {cache:'no-store',headers:{Accept:'application/json',...(body ? {'Content-Type':'application/json'} : {})},...(body ? {method,body:JSON.stringify(body)} : {})});
        const data = await response.json();
        if (!response.ok) throw Object.assign(new Error(data.error || 'The connector could not be loaded or saved.'),{status:response.status});
        return data;
    };
    // The vision setting's read also carries the resolved default vision route (Settings owns the choice).
    const readAssignments = async () => {
        try {
            const response = await fetch(root.dataset.apiBase + '/config/vision.connector_id',{cache:'no-store',headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(4000)});
            const data = response.ok ? await response.json() : null;
            return data && typeof data.item === 'object' && data.connectors && typeof data.connectors === 'object' ? data : null;
        } catch { return null; }
    };
    // Saved configuration check of one record (not a provider test).
    // JSON answer for API details (connector-workbench.js): {status, mime?, bytes?, body}; body is undefined when not JSON.
    const readAnswer = (response) => (window.ChimApiDetails ? window.ChimApiDetails.readJson(response)
        : response.json().then((body) => ({status:response.status,body}),() => ({status:response.status})));
    // report, when given, receives the request and its answer for API details (the Test tab's explicit check).
    const readReadiness = async (id,report) => {
        const url = root.dataset.apiBase + '/' + entity + '/' + id + '/readiness';
        let response;
        try {
            response = await fetch(url,{cache:'no-store',headers:{Accept:'application/json'}});
        } catch (error) {
            report?.({method:'GET',url,response:null});
            throw error;
        }
        const answer = await readAnswer(response);
        report?.({method:'GET',url,response:answer,notes:['A saved configuration check: the provider is not contacted.']});
        if (!response.ok) throw Object.assign(new Error(answer.body?.error || 'The connector could not be loaded or saved.'),{status:response.status});
        const {status, message} = answer.body?.connector?.readiness || {};
        if (typeof message !== 'string' || message === '') throw new Error('Invalid readiness response.');
        return {status,message};
    };
    window.addEventListener('beforeunload',(event) => { if (dirty || pending || uncertain) event.preventDefault(); });
    window.addEventListener('pagehide',(event) => { if (!event.persisted) disposed = true; });

    const activeState = (assigned) => {
        const entry = assigned?.connectors?.['Default vision'];
        if (!entry) return null;
        const saved = assigned.item?.source !== 'default';
        if (entry.source === 'disabled' || !validId(entry.connector_id)) return {off:true,saved};
        return {id:entry.connector_id,missing:entry.missing === true,saved};
    };
    const renderSummary = (active,activeLabel,failed) => {
        const lead = 'This page edits ITT connectors: the vision-capable backends CHIM uses for screenshots and image analysis. '
            + 'Settings chooses the one default vision uses; Save never changes that choice.';
        let state;
        if (!active) state = 'The connector in use could not be read.';
        else if (active.off) state = active.saved ? '<strong>Default vision: Off</strong> (saved in Settings). These connectors stay configured.'
            : '<strong>Default vision: Off</strong> (default). Nothing has been chosen in Settings yet.';
        else if (active.missing) state = `<strong>Default vision: missing connector</strong>. That record no longer exists; choose another in Settings.`;
        else state = `<strong>Default vision: ${escape(activeLabel || 'Unnamed connector')}</strong>, chosen in Settings.`
            + (failed ? ' It could not be opened; select it below or reload.' : '');
        summaryBox.innerHTML = `${escape(lead)}<br>${state} <a href="${escape(settingsUrl)}">Choose in Settings</a> · <a href="${escape(url({tab:'profiles'}))}">Profiles</a>`;
    };

    // Donor #itt_driver_list: one service card per driver under the donor group titles. A card picks the Service of the
    // open form; with no form open it starts a new connector for that service.
    const serviceList = document.createElement('div');
    serviceList.className = 'list-wrap itt-service-list';
    serviceList.id = 'itt_driver_list';
    serviceList.setAttribute('role','group');
    serviceList.setAttribute('aria-label','ITT services');
    summaryBox.after(serviceList);
    const recordsTitle = document.createElement('div');
    recordsTitle.className = 'group-title itt-records-title';
    recordsTitle.id = 'itt-records-title';
    recordsTitle.textContent = 'Saved Connectors';
    serviceList.after(recordsTitle);
    listBox.setAttribute('aria-labelledby','itt-records-title');
    let pickService = null;
    const renderServices = (drivers) => {
        serviceList.innerHTML = groupDrivers(drivers).map(([label,order]) => `<div class="group-title">${escape(label)}</div>`
            + order.map((driver) => `<button type="button" class="conn-card itt-service-card" data-driver-card="${escape(driver)}" aria-pressed="false">
                <span class="conn-head"><span class="conn-name">${escape(displayName(driver))}</span><span class="conn-badge" data-cw-service data-driver="${escape(driver)}" data-url="" data-known="1" data-name="${escape(displayName(driver))}">${escape(driver)}</span></span>
                <span class="conn-sub">${escape(providerTitle(driver))}</span></button>`).join('')).join('');
        for (const card of serviceList.querySelectorAll('[data-driver-card]')) {
            card.addEventListener('click',() => {
                if (pickService) pickService(card.dataset.driverCard);
                else window.location.assign(url({new:'1',driver:card.dataset.driverCard}));
            });
        }
    };
    const markService = (driver) => {
        for (const card of serviceList.querySelectorAll('[data-driver-card]')) {
            const on = card.dataset.driverCard === driver;
            card.classList.toggle('active',on);
            card.setAttribute('aria-pressed',String(on));
        }
    };

    // Saved records: the whole card opens its connector (a real link), with the default vision use marked.
    const renderList = (list,currentId,activeId,revealOpen) => {
        const cards = list.items.map((record) => {
            const active = record.id === currentId;
            const model = typeof record.metadata?.model === 'string' ? record.metadata.model : '';
            const known = !record.driver || serverDrivers.includes(record.driver);
            const sub = [model, record.url || ''].filter(Boolean).join(' · ') || providerTitle(record.driver);
            return `<div class="conn-card${active ? ' active' : ''}" data-id="${record.id}">
                <div class="conn-head"><a class="conn-link conn-name" href="${escape(listUrl({record:String(record.id)}))}"${active ? ' aria-current="page"' : ''}>${escape((record.label || (record.model || record.driver ? 'Unnamed · ' + (record.model || record.driver) : 'Unnamed connector')))}</a>${record.driver ? `<div class="conn-badge" data-cw-service data-driver="${escape(record.driver)}" data-url="${escape(record.url || '')}" data-known="${known ? 1 : 0}" data-name="${escape(displayName(record.driver))}">${escape(record.driver + (known ? '' : ' (unavailable)'))}</div>` : ''}</div>
                <div class="conn-sub">${escape(sub)}</div>
                ${record.id === activeId ? '<div class="conn-usage in-use">In use: Default vision</div>' : ''}
            </div>`;
        }).join('');
        const total = Number(list.total) || 0;
        // Say why the list is empty; a search or a stale page offset each has its own way back.
        const empty = list.items.length ? ''
            : offset > 0 ? `<p class="connector-list-status">No connectors on this page. <a href="${escape(url(query ? {q:query} : {}))}">First page</a></p>`
            : query ? `<p class="connector-list-status">No connectors match “${escape(query)}”. <a href="${escape(url({}))}">Clear search</a></p>`
            : '<p class="connector-list-status">No ITT connector is configured yet. Choose New to add one.</p>';
        listBox.innerHTML = cards + empty;
        listBox.removeAttribute('aria-busy');
        listFoot.innerHTML = `<p>${total} ${total === 1 ? 'connector' : 'connectors'}${query ? ' found' : ''}</p>`
            + `<div class="pages">${offset > 0 ? `<a href="${escape(url({...(query ? {q:query} : {}),offset:String(Math.max(0,offset - 50))}))}">Previous</a>` : '<span></span>'}${offset + list.items.length < total ? `<a href="${escape(url({...(query ? {q:query} : {}),offset:String(offset + 50)}))}">Next</a>` : ''}</div>`
            ;
        // The open connector stays visible in the scrolling column (the page itself does not move); card heights
        // change once the MagicCards font loads, so check again then.
        const reveal = () => {
            const activeCard = listBox.querySelector('.active');
            if (!activeCard || leftCol.scrollHeight <= leftCol.clientHeight) return;
            const top = activeCard.getBoundingClientRect().top - leftCol.getBoundingClientRect().top + leftCol.scrollTop;
            if (top < leftCol.scrollTop || top + activeCard.offsetHeight > leftCol.scrollTop + leftCol.clientHeight) leftCol.scrollTop = top + activeCard.offsetHeight - leftCol.clientHeight + 8;
        };
        if (!revealOpen) return;
        reveal();
        document.fonts?.ready.then(reveal);
    };

    // Donor top-of-page .notice ("ITT connector saved."), also used after a create opens its new record.
    const showNotice = (text) => {
        let notice = root.querySelector('.itt-page-notice');
        if (!notice) {
            notice = document.createElement('div');
            notice.className = 'notice itt-page-notice';
            notice.setAttribute('role','status');
            root.querySelector('.connector-layout').before(notice);
        }
        notice.textContent = text;
    };

    let serverDrivers = [];
    const render = async () => {
        const assignedPromise = readAssignments();
        const [schema,setup,list] = await Promise.all([
            api('/_schema'),api('/_setup'),api('?' + new URLSearchParams({limit:'50',offset:String(offset),q:query})),
        ]);
        serverDrivers = Array.isArray(setup.drivers) ? setup.drivers : [];
        root.connectorDrivers = serverDrivers;
        renderServices(serverDrivers);
        const search = root.querySelector('.list-filters input[name=q]');
        if (search) search.value = query;
        // A plain visit opens the assigned connector.
        const plain = !creating && !params.has('record') && !params.has('q') && !params.has('offset');
        const active = activeState(await assignedPromise);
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
        // The saved flag is shown once; reloading the page must not repeat it.
        if ((autoOpen && id) || justSaved) {
            const clean = new URLSearchParams(window.location.search);
            clean.delete('saved');
            if (autoOpen && id) clean.set('record',String(id));
            window.history.replaceState(window.history.state,'',root.dataset.uiBase + '/configuration?' + clean);
        }
        if (justSaved && id) showNotice('ITT connector saved.');
        // A plain visit keeps the donor summary in view; a record picked from the list is scrolled into view.
        renderList(list,id,active?.id && !active.missing ? active.id : null,params.has('record'));
        const activeLabel = active?.id ? list.items.find((record) => record.id === active.id)?.label || (active.id === item.id ? item.label : '') : '';
        renderSummary(active,activeLabel,autoOpen && Boolean(openError));
        const placeholder = (title,body,links = '') => {
            content.innerHTML = `<div class="placeholder"><strong>${title}</strong><p>${body}</p>${links}</div>`;
        };
        if (openError) {
            const notFound = openError.status === 404;
            const retry = autoOpen ? `<p><a href="${escape(url({record:String(active.id)}))}">Try opening it again</a></p>` : `<p><a href="${escape(listUrl())}">Open connector list</a></p>`;
            placeholder(autoOpen ? 'Could not open the connector in use' : notFound ? 'This connector could not be found.' : 'Could not open the connector editor.',
                autoOpen ? `The active connector could not be loaded. The list on the left still works.` : notFound ? 'It may have been deleted. Select another connector from the list.' : 'Select it again from the list or reload the page.',retry);
            content.querySelector('.placeholder').setAttribute('role','alert');
            return;
        }
        if (!creating && !id) {
            // Donor .settings-empty-note when nothing is configured; otherwise the chim catalog prompt.
            if (!list.items.length && !query && !offset) {
                content.innerHTML = `<div class="settings-empty-note">No ITT connector is configured yet. Choose <a href="${escape(url({new:'1'}))}">New</a> or a service on the left.</div>`;
            } else placeholder('No connector selected','Choose a connector on the left, or New to add one.');
            return;
        }
        // A save before Test keeps the editor open, so refresh the catalog from the returned record.
        const updateActiveRecord = (record) => {
            const listed = list.items.find((entry) => entry.id === record.id);
            if (listed) Object.assign(listed,record);
            renderList(list,id,active.id,false);
            renderSummary(active,record.label,false);
        };
        bindEditor({schema,setup,item,id,isDefault:id !== null && id === active?.id,updateActiveRecord});
    };

    const bindEditor = ({schema,setup,item,id,isDefault,updateActiveRecord}) => {
        const currentId = id;
        const fields = schema.fields.filter((field) => !field.generated && !field.write_only && (id ? field.writable_on_update : field.writable_on_create));
        const has = (name) => fields.some((field) => field.name === name);
        const value = (name) => item[name] ?? '';
        const badges = [...setup.badges].sort((a,b) => String(a.label).toLowerCase().localeCompare(String(b.label).toLowerCase()));
        const storedDriver = String(value('driver'));
        // A new connector may arrive from a service card; only a driver this server runs is accepted.
        const startDriver = !id && serverDrivers.includes(params.get('driver')) ? params.get('driver') : storedDriver;

        // Donor API Badge select: badges with a stored key first (🟢), then "— Missing Key —" and the empty ones (🔴).
        const keySelect = () => {
            const stored = String(value('api_badge_id'));
            const known = badges.some((badge) => String(badge.id) === stored);
            const option = (badge) => `<option value="${badge.id}" data-empty="${badge.configured ? 0 : 1}"${String(badge.id) === stored ? ' selected' : ''}>${badge.configured ? '🟢 ' + escape(badge.label) : '🔴 ' + escape(badge.label) + ' — No key'}</option>`;
            const empty = badges.filter((badge) => !badge.configured);
            return `<select id="api_badge_id" name="api_badge_id" aria-describedby="api_key_notice help-api_badge_id"><option value="">Global default</option>`
                + (!known && stored !== '' ? `<option value="${escape(stored)}" selected>Missing shared key</option>` : '')
                + badges.filter((badge) => badge.configured).map(option).join('')
                + (empty.length ? '<option value="" disabled>— Missing Key —</option>' + empty.map(option).join('') : '') + '</select>';
        };
        // Donor Service select with optgroups; a stored driver this server does not run stays selected and is named.
        const driverSelect = () => {
            const options = (drivers) => drivers.map((driver) => `<option value="${escape(driver)}"${driver === startDriver ? ' selected' : ''}>${escape(displayName(driver))}</option>`).join('');
            return `<select id="driver" name="driver" aria-describedby="help-driver">`
                + (startDriver === '' ? '<option value="" selected>Select service</option>' : '')
                + (!serverDrivers.includes(startDriver) && startDriver !== '' ? `<option value="${escape(startDriver)}" selected>Unavailable: ${escape(displayName(startDriver))}</option>` : '')
                + groupDrivers(serverDrivers).map(([label,drivers]) => `<optgroup label="${escape(label)}">${options(drivers)}</optgroup>`).join('') + '</select>';
        };
        const setups = id ? [] : presets.filter((preset) => serverDrivers.includes(preset.values.driver));
        const unknownDriver = id && storedDriver && !serverDrivers.includes(storedDriver)
            ? `<div class="notice" role="note">${escape(displayName(storedDriver))} is not available as an ITT service on this server. Its saved settings and assignments are kept; choose a supported service to replace it.</div>` : '';
        const metaText = value('metadata') === '' ? '' : JSON.stringify(value('metadata'),null,2);
        content.innerHTML = `<form id="itt_connector_form" novalidate>${unknownDriver}
            <div class="btn-row"><button type="submit" class="btn-save">${id ? 'Save' : 'Create'}</button>${id ? '' : `<a class="btn-cancel" data-cancel href="${escape(listUrl())}">Cancel</a>`}</div>
            <div class="orm-note">${isDefault ? 'Testing saves the current connector first so the test uses the latest settings.' : 'Test checks the saved configuration here. Choose this connector for default vision to send the sample image.'}</div>
            <div class="orm-note connector-readiness"><span data-readiness role="status" tabindex="-1">${id ? 'Checking saved configuration…' : 'Save the connector to check its stored configuration.'}</span><button type="button" class="btn-cancel" data-readiness-retry hidden>Retry</button></div>
            <p class="connector-save-status" data-save-status role="status"></p>
            <div id="custom_note" class="orm-note" hidden>Custom is for local or unsupported OpenAI-compatible vision services. Set the service URL directly and only choose an API badge if that backend requires authentication.</div>
            <div class="editor-grid">
                ${setups.length ? `<div class="field-block wide"><label for="c-preset">Named setup</label><select id="c-preset" data-preset aria-describedby="connector-preset-note"><option value="">Custom (fill the fields yourself)</option>${setups.map((preset) => `<option value="${escape(preset.id)}">${escape(preset.name)}</option>`).join('')}</select><div class="field-help" id="connector-preset-note" data-preset-note aria-live="polite"></div></div>` : ''}
                ${has('label') ? `<div class="field-block"><label for="label">Name</label><input type="text" id="label" name="label" value="${escape(value('label'))}" aria-describedby="help-label"><div class="field-help" id="help-label">This label appears in Settings and profile vision pickers.</div></div>` : ''}
                ${has('driver') ? `<div class="field-block"><label for="driver">Service</label>${driverSelect()}<div class="field-help" id="help-driver">Choose the image-to-text backend this connector loads.</div></div>` : ''}
                ${has('url') ? `<div class="field-block" id="url_block"><label for="url">URL</label><input type="url" id="url" name="url" value="${escape(value('url'))}" aria-describedby="help-url url-check"><div class="field-help" id="help-url">Chat-completions URL of the service.</div><div class="field-help itt-check" id="url-check" aria-live="polite"></div></div>` : ''}
                ${has('api_badge_id') ? `<div class="field-block" id="api_badge_block"><label for="api_badge_id">API Badge</label>${keySelect()}<div id="api_key_notice" class="api-key-notice" aria-live="polite"></div><div class="key-return"><a data-keys-link href="#">Manage API Keys</a></div></div>` : ''}
            </div>
            ${has('metadata') ? `<div class="meta-group active" data-driver-fields><h3 data-provider-title></h3><div class="inline-two" data-provider-options></div><div class="field-help itt-unused-note">Max Tokens, Detail, Vision Prompt and Prompt from the original page are not offered here: this server's vision driver does not use them.</div></div>
            <details class="collapsible connector-metadata"><summary class="collapsible-header">Metadata (JSON)</summary><div class="collapsible-content"><div class="field-block"><label for="c-metadata">Metadata JSON</label><textarea id="c-metadata" name="metadata" rows="10" aria-describedby="help-metadata">${escape(metaText)}</textarea><div class="field-help" id="help-metadata">Editing this object replaces the saved metadata. Other fields are saved only when changed.</div></div></div></details>` : ''}
            ${id ? `<section class="cw-inline-test" data-itt-test data-cw-test-host aria-label="Test the saved connector"><div class="cw-run">
                <section class="cw-run-card" aria-labelledby="itt-run-title"><h3 class="cw-run-title" id="itt-run-title">Request</h3>
                    <dl class="cw-run-facts"><dt>Connector</dt><dd data-test-connector></dd><dt>Service</dt><dd data-test-service></dd><dt>Sends</dt><dd>${isDefault ? 'The sample image, as default vision' : 'Nothing: a saved configuration check'}</dd></dl>
                    ${isDefault ? `<figure class="cw-run-figure"><figcaption>Sample image</figcaption><img src="${escape(root.dataset.uiBase)}/assets/itt-test-sample.jpg" alt="Sample image the test sends to the vision provider"></figure>` : ''}
                    <div class="btn-row cw-run-actions"><button type="button" class="btn-save save-button" data-itt-test-run data-cw-run${isDefault ? ' data-save-first' : ''}>Test</button></div>
                </section>
                <section class="cw-run-card cw-run-result" aria-labelledby="itt-result-title"><h3 class="cw-run-title" id="itt-result-title">Result</h3>
                    <div data-test-result aria-live="polite"><p class="cw-run-empty">No test has run yet.</p></div>
                </section></div></section>` : ''}
        </form>`;
        const form = content.querySelector('#itt_connector_form');
        const control = (name) => form.elements.namedItem(name);
        const driver = control('driver');
        const urlInput = control('url');
        const key = control('api_badge_id');
        const metadata = control('metadata');
        const feedback = form.querySelector('[data-save-status]');
        const button = form.querySelector('button[type=submit]');
        const names = fields.map((field) => field.name).filter((name) => control(name));
        // Metadata is compared by content, so reordering its keys while editing is not an unsaved change.
        const stable = (raw) => {
            try {
                const sortKeys = (entry) => Array.isArray(entry) ? entry.map(sortKeys)
                    : entry && typeof entry === 'object' ? Object.fromEntries(Object.keys(entry).sort().map((name) => [name,sortKeys(entry[name])])) : entry;
                return raw.trim() === '' ? '' : JSON.stringify(sortKeys(JSON.parse(raw)));
            } catch { return raw; }
        };
        const snapshot = () => new Map(names.map((name) => [name,name === 'metadata' ? stable(control(name).value) : control(name).value]));
        // The original is the saved record; a driver taken from a service card or a named setup is a change to save.
        const original = new Map(names.map((name) => [name,name === 'metadata' ? stable(metaText) : name === 'driver' ? storedDriver : String(value(name))]));
        const invalidProviderValues = new Set();
        const refresh = () => {
            const current = snapshot();
            dirty = names.some((name) => current.get(name) !== original.get(name));
            root.dataset.connectorDirty = dirty ? '1' : '';
            button.disabled = pending || uncertain || invalidProviderValues.size > 0 || (Boolean(currentId) && !dirty);
        };
        const setControl = (name,next) => {
            const target = control(name);
            if (!target || target.value === next) return false;
            target.value = next;
            target.dispatchEvent(new Event('input',{bubbles:true}));
            target.dispatchEvent(new Event('change',{bubbles:true}));
            return true;
        };

        // Donor updateApiBadgeNotice(), plus the exact key record link (API Keys returns to this connector).
        const updateKeyState = () => {
            if (!key) return;
            const notice = form.querySelector('#api_key_notice');
            const badge = setup.badges.find((entry) => String(entry.id) === key.value);
            if (key.value === '') { notice.className = 'api-key-notice'; notice.textContent = 'Uses the matching Global key when available.'; }
            else if (!badge) { notice.className = 'api-key-notice warn'; notice.textContent = 'This key record is missing. Choose another key to replace it.'; }
            else if (!badge.configured) { notice.className = 'api-key-notice warn'; notice.textContent = 'Selected API badge does not have a configured key yet.'; }
            else { notice.className = 'api-key-notice ok'; notice.textContent = 'Selected API badge is configured.'; }
            const keysLink = form.querySelector('[data-keys-link]');
            keysLink.href = url({tab:'keys',from:tab,...(currentId ? {from_record:String(currentId)} : {})}) + (badge ? '#key-record-' + badge.id : '');
            keysLink.textContent = badge ? `Open “${badge.label}” in API Keys` : 'Manage API Keys';
        };

        // The same draft checks the vision driver applies when it runs (SceneDescription::configuration); they never block Save.
        const checkDraft = () => {
            const box = form.querySelector('#url-check');
            if (!box || !urlInput) return;
            const endpoint = urlInput.value.trim();
            let problem = '';
            const kind = driver?.value;
            if (kind === 'llamacpp') {
                // llama.cpp: the server address (/completion is added).
                try {
                    const parsed = new URL(endpoint);
                    const bare = parsed.pathname === '/' || parsed.pathname === '';
                    if (!['http:','https:'].includes(parsed.protocol) || parsed.username || parsed.password || parsed.hash || parsed.search) problem = 'Use a plain http(s) address without a user name, query or #fragment.';
                    else if (!bare && !parsed.pathname.endsWith('/completion')) problem = 'Use the llama.cpp server address, for example http://127.0.0.1:8007.';
                } catch { problem = 'Use the llama.cpp server address, for example http://127.0.0.1:8007.'; }
                box.textContent = problem;
                box.classList.toggle('warn',problem !== '');
                return;
            }
            // An untouched empty field is not an error yet; it is flagged once edited or on a saved connector.
            if (endpoint === '') problem = urlInput.dataset.touched || currentId ? 'A full chat-completions URL is required before this connector can describe images.' : '';
            else {
                try {
                    const parsed = new URL(endpoint);
                    if (!['http:','https:'].includes(parsed.protocol) || parsed.username || parsed.password || parsed.hash || !parsed.pathname.endsWith('/chat/completions')) problem = 'Use a full http(s) URL ending in /chat/completions, without a user name or #fragment.';
                    else if (driver?.value !== 'local' && parsed.protocol !== 'https:') problem = 'Only the Custom service may use plain http; cloud services need https.';
                } catch { problem = 'Use a full http(s) URL ending in /chat/completions, without a user name or #fragment.'; }
            }
            box.textContent = problem;
            box.classList.toggle('warn',problem !== '');
        };

        // Donor syncDriverFields(): the active service card, the provider title and the Custom note follow the Service.
        // URL and API Badge stay visible for every chim service (the donor hid them only for llama.cpp, which chim lacks).
        const syncDriver = () => {
            const current = driver?.value || '';
            markService(current);
            const title = form.querySelector('[data-provider-title]');
            if (title) title.textContent = (current ? providerTitle(current) : 'ITT') + ' Settings';
            form.querySelector('#custom_note').hidden = current !== 'local';
            const modelHelp = form.querySelector('#meta-model-help');
            if (modelHelp) modelHelp.textContent = services[current]?.model || '';
            checkDraft();
        };
        pickService = (next) => {
            if (!driver || ![...driver.options].some((option) => option.value === next)) return;
            setControl('driver',next);
            (form.querySelector('.cw-stack .service-icon[aria-pressed="true"]') || driver).focus();
        };

        // Provider settings (donor meta-group): Model, then every other stored metadata key; a field changes only its own key.
        const renderProviderOptions = () => {
            const box = form.querySelector('[data-provider-options]');
            if (!metadata || !box) return;
            let values;
            try { values = metadata.value.trim() === '' ? {} : JSON.parse(metadata.value); }
            catch { feedback.textContent = 'Metadata JSON is invalid. Correct it before editing provider settings.'; return; }
            if (values === null) values = {};
            if (typeof values !== 'object' || Array.isArray(values)) { feedback.textContent = 'Metadata JSON must be an object.'; return; }
            invalidProviderValues.clear();
            const grid = document.createElement('div');
            grid.className = 'inline-two';
            grid.setAttribute('data-provider-options','');
            for (const name of new Set(['model',...Object.keys(values)])) {
                const current = values[name];
                // A stored form description ({type, description}) shows its description and an empty value.
                const descriptor = current && typeof current === 'object' && Object.hasOwn(current,'type') && Object.hasOwn(current,'description') ? current : null;
                const stored = descriptor ? undefined : current;
                const type = descriptor?.type || (stored !== null && typeof stored === 'object' ? 'json' : typeof stored);
                const controlId = name === 'model' ? 'meta-model' : 'meta-' + name.replace(/[^A-Za-z0-9_-]/g,'_');
                const block = document.createElement('div');
                block.className = 'field-block';
                const label = document.createElement('label');
                label.htmlFor = controlId;
                label.textContent = fieldLabel(name);
                if (name !== 'model' && Object.hasOwn(donorOnly,name)) {
                    const tag = document.createElement('span');
                    tag.className = 'value-tag warn';
                    tag.textContent = 'Not used here';
                    label.append(tag);
                }
                let input;
                if (type === 'boolean' || type === 'bool' || descriptor?.values) {
                    input = document.createElement('select');
                    input.add(new Option('Default',''));
                    for (const choice of descriptor?.values || [true,false]) input.add(new Option(type === 'boolean' || type === 'bool' ? (choice ? 'Enabled' : 'Disabled') : String(choice),String(choice)));
                } else {
                    input = document.createElement(type === 'json' || type === 'longstring' || longText.has(name) ? 'textarea' : 'input');
                    if (input.tagName === 'INPUT') {
                        input.type = ['number','integer','int','float','double'].includes(type) ? 'number' : 'text';
                        if (input.type === 'number') input.step = 'any';
                    }
                }
                input.id = controlId;
                input.value = stored === undefined || stored === null ? '' : typeof stored === 'object' ? JSON.stringify(stored,null,2) : String(stored);
                block.append(label,input);
                const helpText = descriptor?.description || (name === 'model' ? services[driver?.value]?.model || '' : donorOnly[name] || '');
                if (helpText) {
                    const note = document.createElement('div');
                    note.className = 'field-help';
                    note.id = controlId + '-help';
                    note.textContent = helpText;
                    input.setAttribute('aria-describedby',note.id);
                    block.append(note);
                }
                if (name === 'model') {
                    const check = document.createElement('div');
                    check.className = 'field-help itt-check';
                    check.id = 'meta-model-check';
                    check.setAttribute('aria-live','polite');
                    input.setAttribute('aria-describedby',[input.getAttribute('aria-describedby'),check.id].filter(Boolean).join(' '));
                    input.maxLength = 256;
                    block.append(check);
                    const checkModel = () => {
                        // Like the URL, an untouched empty model on a new connector is not flagged yet.
                        const empty = input.value.trim() === '' && (input.dataset.touched || currentId);
                        check.textContent = empty ? 'A model ID is required before this connector can describe images.' : '';
                        check.classList.toggle('warn',Boolean(empty));
                    };
                    input.addEventListener('input',() => { input.dataset.touched = '1'; checkModel(); });
                    checkModel();
                }
                input.addEventListener('input',() => {
                    try {
                        const next = metadata.value.trim() === '' ? {} : JSON.parse(metadata.value) ?? {};
                        if (typeof next !== 'object' || Array.isArray(next)) throw new Error();
                        if (input.value === '') delete next[name];
                        else next[name] = ['boolean','bool','json','number','integer','int','float','double'].includes(type) ? JSON.parse(input.value) : input.value;
                        metadata.value = JSON.stringify(next,null,2);
                        invalidProviderValues.delete(input);
                        if (feedback.textContent.startsWith('Enter a valid provider value')) feedback.textContent = '';
                    } catch {
                        invalidProviderValues.add(input);
                        feedback.textContent = 'Enter a valid provider value. The previous metadata is kept.';
                    }
                    refresh();
                });
                grid.append(block);
            }
            box.replaceWith(grid);
        };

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
                const {status,message} = await readReadiness(currentId);
                if (disposed || check !== readinessCheck) return;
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

        // Donor test (#itt_test_modal with the itt-test.php report), inline on the workbench Test tab.
        const testButton = form.querySelector('[data-itt-test-run]');
        const testReport = testButton ? showTest(form.querySelector('[data-itt-test]'),{id:currentId,live:isDefault}) : null;
        testReport?.describe(item.driver,item.label);
        testButton?.addEventListener('click',async () => {
            if (pending || uncertain || testReport.running()) return;
            if (!isDefault || !dirty) {
                testReport.run({record:item,unsaved:dirty});
                return;
            }
            await save(true);
        });

        // Named setups (new connector): fill only empty or earlier-filled fields; a key never follows a changed endpoint.
        const presetSelect = form.querySelector('[data-preset]');
        const presetNote = form.querySelector('[data-preset-note]');
        let presetLabel = null;
        presetSelect?.addEventListener('change',() => {
            const preset = presets.find((entry) => entry.id === presetSelect.value);
            if (!preset) { presetNote.textContent = 'Custom setup: the fields are kept as they are.'; return; }
            let keyCleared = false;
            if (urlInput && urlInput.value !== preset.values.url && key && key.value !== '') keyCleared = setControl('api_badge_id','');
            for (const [name,next] of Object.entries(preset.values)) {
                const target = control(name);
                if (!target) continue;
                if (name === 'label' && target.value !== '' && target.value !== presetLabel) continue;
                setControl(name,next);
            }
            presetLabel = preset.values.label;
            presetNote.textContent = preset.note + (keyCleared ? ' The API badge was cleared because the endpoint changed.' : '');
        });

        key?.addEventListener('change',updateKeyState);
        driver?.addEventListener('change',syncDriver);
        urlInput?.addEventListener('input',() => { urlInput.dataset.touched = '1'; checkDraft(); });
        // Editing the raw JSON rebuilds the fields when the textarea loses focus (change), not on every keystroke.
        metadata?.addEventListener('change',renderProviderOptions);
        form.addEventListener('input',refresh);
        form.addEventListener('change',refresh);
        // Test saves the active draft through the same validation and PATCH as Save.
        const save = async (testing = false) => {
            if (pending || uncertain || (currentId && !dirty)) return;
            if (invalidProviderValues.size) { feedback.textContent = 'Correct the provider value before saving.'; return; }
            const values = {};
            const current = snapshot();
            try {
                for (const field of fields) {
                    const target = control(field.name);
                    if (!target) continue;
                    if (currentId && current.get(field.name) === original.get(field.name)) continue;
                    if (!currentId && target.value === '' && !field.required_on_create) continue;
                    let next = target.value;
                    if (next.trim() === '' && field.nullable) next = null;
                    else if (['integer','number','boolean','json'].includes(field.type)) next = JSON.parse(next);
                    values[field.name] = next;
                }
            } catch { feedback.textContent = 'Enter valid numbers and JSON before saving.'; return; }
            feedback.textContent = 'Saving…';
            const locks = [...form.querySelectorAll('input,select,textarea,button')].map((entry) => [entry,entry.disabled]);
            pending = true;
            root.dataset.connectorBusy = '1';
            for (const [entry] of locks) entry.disabled = true;
            try {
                const result = await api(currentId ? '/' + currentId : '',values,currentId ? 'PATCH' : 'POST');
                if (disposed) return;
                if (!validId(result?.item?.id) || (currentId !== null && result.item.id !== currentId)) throw new Error('Invalid connector response. Reload to check saved values.');
                // Like the donor's redirect to ?saved=1, the saved record reopens from the server with the notice.
                dirty = false;
                if (testing) {
                    Object.assign(item,result.item);
                    updateActiveRecord(item);
                    for (const [name,value] of current) original.set(name,value);
                    feedback.textContent = 'ITT connector saved.';
                    refresh();
                    root.dispatchEvent(new Event('connector-saved'));
                    void checkReadiness();
                    // After this save's locks are released, so the test keeps its button disabled while it runs.
                    queueMicrotask(() => { if (!disposed) testReport?.run({record:item}); });
                    return;
                }
                feedback.textContent = currentId ? 'Saved. Reloading the connector…' : 'Saved. Opening the new connector…';
                window.location.assign(listUrl({record:String(result.item.id),saved:'1'}));
                return;
            } catch (error) {
                uncertain = !error.status || error.status >= 500;
                feedback.textContent = uncertain ? 'Save outcome unknown. Copy your draft, then reload to inspect saved values before retrying.' : error.message;
            } finally {
                pending = false;
                root.dataset.connectorBusy = uncertain ? '1' : '';
                // After an unknown outcome the fields stay editable for copying, but no button may write again.
                if (!disposed) {
                    for (const [entry,disabled] of locks) {
                        if (entry.isConnected) entry.disabled = disabled || (uncertain && entry.tagName === 'BUTTON');
                    }
                    refresh();
                }
            }
        };
        form.addEventListener('submit',(event) => {
            event.preventDefault();
            void save();
        });

        renderProviderOptions();
        updateKeyState();
        syncDriver();
        refresh();
        if (currentId) void checkReadiness();
        // Returning from API Keys lands on the key choice, whose list was just reloaded.
        if (key) {
            try {
                const back = new URL(document.referrer);
                if (back.origin === window.location.origin && back.pathname === root.dataset.uiBase + '/configuration'
                    && new URLSearchParams(back.search).get('tab') === 'keys') key.focus();
            } catch { /* no usable referrer */ }
        }
    };

    // Status chip of a 200 answer from /connectors/test, by its fixed outcome (same words as the LLM test).
    const TEST_OUTCOMES = {
        success:['pass','Passed'], rejected:['fail','Rejected'], timeout:['fail','Timed out'], failure:['fail','Failed'],
        not_ready:['warn','Not ready'], unsupported:['warn','Not supported'],
    };
    // Reads the current route revision, then sends the server's fixed sample to the saved default connector. Answers
    // {state, heading, message, text?, elapsedMs?, exchange?}; nothing is retried automatically. A 429 means another
    // connector test holds the shared test lock, so the sample was not sent and Run test may simply be chosen again.
    // exchange is the last request made, for API details: the test POST, or the route check when no test was sent.
    const testDefaultVision = async (id,showConnector,signal) => {
        const endpoint = root.dataset.apiBase.replace(/\/edit$/, '') + '/connectors/test';
        const headers = {Accept:'application/json'};
        let exchange = null;
        const done = (outcome) => ({...outcome,exchange});
        const notSent = (state,heading,message) => done({state,heading,message:message + ' The sample was not sent.'});
        let routes;
        let checkStatus = 0;
        let checkBody = null;
        try {
            const response = await fetch(endpoint,{cache:'no-store',headers,signal});
            const answer = await readAnswer(response);
            exchange = {method:'GET',url:endpoint,response:answer,notes:['This is the route check before the test. The test request was not sent.']};
            checkStatus = response.status;
            checkBody = answer.body ?? null;
            if (response.ok) ({routes} = checkBody ?? {});
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            exchange = {method:'GET',url:endpoint,response:null,notes:['This is the route check before the test. The test request was not sent.']};
        }
        // Access refusals show the server's own message; a 401 without one comes from the web server's login.
        if (checkStatus === 401 || checkStatus === 403) {
            const refused = typeof checkBody?.error === 'string' && checkBody.error ? checkBody.error.slice(0,300) : '';
            return notSent('fail','Refused',refused || (checkStatus === 401 ? 'Sign in to the web server, then reload this page.' : 'The server refused the route check (HTTP 403).'));
        }
        const route = Array.isArray(routes) && routes.find((entry) => entry?.id === 'vision.default');
        if (!route?.live || typeof route.live.message !== 'string') {
            return notSent('fail','No result','Could not check which connector default vision uses.');
        }
        if (route.connector_id !== id) return notSent('warn','Changed','Default vision now uses another connector. Reload the editor to test it.');
        showConnector(route.connector_driver,route.connector_label);
        if (!route.live.available) return notSent('warn','Not ready',String(route.live.message).slice(0,300));
        const sent = {route:route.id,revision:route.revision};
        let status;
        let body = null;
        try {
            const tested = await fetch(endpoint,{
                method:'POST',
                signal,
                headers:{...headers,'Content-Type':'application/json','X-Chim-Request':'connector-test'},
                body:JSON.stringify(sent),
            });
            const answer = await readAnswer(tested);
            exchange = {method:'POST',url:endpoint,body:sent,response:answer};
            status = tested.status;
            body = answer.body ?? null;
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            exchange = {method:'POST',url:endpoint,body:sent,response:null};
            return done({state:'fail',heading:'No result',message:'No answer came back from the server. The provider may have received the sample; nothing was retried.'});
        }
        const said = typeof body?.error === 'string' && body.error ? body.error.slice(0,300) : '';
        if (status === 429) return notSent('warn','Busy','Another connector test is running. Run test again when it finishes.');
        if (status === 409) return notSent('warn','Changed','The saved connector changed after it was checked. Reload the editor and try again.');
        if (status >= 400 && status < 500) return notSent('fail','Refused',said || (status === 401 ? 'Sign in to the web server, then reload this page.' : `The server refused the test (HTTP ${status}).`));
        if (status !== 200) return done({state:'fail',heading:'Failed',message:said || `The server could not run the test (HTTP ${status}).`});
        const [state,heading] = TEST_OUTCOMES[body?.outcome] || [];
        if (!state || typeof body.message !== 'string' || body.route !== route.id || body.connector_id !== id) {
            return done({state:'fail',heading:'No result',message:'The server answered, but not with a test result. The provider may have received the sample; nothing was retried.'});
        }
        return done({state,heading,message:body.message.slice(0,300) + (body.provider_tested === false ? ' The sample was not sent.' : ''),
            text:body.outcome === 'success' && typeof body.text === 'string' ? body.text : '',
            elapsedMs:body.provider_tested === true && Number.isFinite(body.elapsed_ms) ? body.elapsed_ms : null});
    };

    // The saved connector and its test result, inline on the Test tab, with the same Request / Result layout and status
    // words as the LLM, TTS and STT tests. A new run replaces the last result and its request; leaving the page abandons
    // a request still waiting. Provider text is only set as plain text. API details (connector-workbench.js) show the
    // last request of the run and its parsed JSON answer.
    const showTest = (host,{id,live}) => {
        const q = (selector) => host.querySelector(selector);
        const button = q('[data-itt-test-run]');
        const result = q('[data-test-result]');
        let details = null;
        const apiDetails = () => (details ||= window.ChimApiDetails?.mount(q('.cw-run-result')) || null);
        let request = null;
        window.addEventListener('pagehide',(event) => { if (!event.persisted) request?.abort(); });
        const describe = (driver,label) => {
            q('[data-test-connector]').textContent = label || 'Unnamed connector';
            q('[data-test-service]').textContent = driver ? `${displayName(driver)} (${providerTitle(driver)})` : 'Not set';
        };
        const node = (tag,className,text) => Object.assign(document.createElement(tag),{className,textContent:text});
        const show = (state,heading,message,...details) => {
            const chip = node('p','cw-run-outcome',heading);
            chip.dataset.outcome = state;
            result.replaceChildren(chip,node('p','cw-run-message',message),...details.filter(Boolean));
        };
        const run = ({record,unsaved = false}) => {
            request?.abort();
            const mine = new AbortController();
            request = mine;
            button.disabled = true;
            host.setAttribute('aria-busy','true');
            describe(record.driver,record.label);
            details?.clear();
            show('busy',live ? 'Testing…' : 'Checking…',live ? 'Waiting for the vision provider…' : 'Checking the saved configuration…');
            const done = () => {
                if (request !== mine) return;
                request = null;
                button.disabled = false;
                host.removeAttribute('aria-busy');
            };
            if (live) {
                testDefaultVision(id,describe,mine.signal).then((outcome) => {
                    if (request !== mine) return;
                    if (outcome.exchange) apiDetails()?.show(outcome.exchange);
                    show(outcome.state,outcome.heading,outcome.message,
                        ...(outcome.text ? [node('p','cw-run-label','ITT Output'),node('div','cw-run-response',outcome.text)] : []),
                        outcome.elapsedMs === null || outcome.elapsedMs === undefined ? null
                            : node('p','cw-run-timing',`Time: ${(outcome.elapsedMs / 1000).toFixed(2)} s`));
                }).catch(() => {
                    if (request !== mine) return;
                    show('fail','No result','The test was stopped before an answer came back. Nothing was retried.');
                }).finally(done);
                return;
            }
            readReadiness(id,(exchange) => { if (request === mine) apiDetails()?.show(exchange); }).then(({status,message}) => {
                if (request !== mine) return;
                const configured = status === 'configured';
                // A configured record's message already says the provider was not tested.
                show(configured ? 'pass' : 'warn',configured ? 'Checked' : 'Incomplete','Saved configuration: ' + message,
                    unsaved ? node('p','cw-run-note','Unsaved changes are not included. Save first to check them.') : null,
                    configured ? null : node('p','cw-run-note','Provider not tested.'));
            }).catch(() => {
                if (request !== mine) return;
                show('fail','No result','Could not check the saved configuration. Provider not tested.');
            }).finally(done);
        };
        return {describe,run,running:() => Boolean(request)};
    };

    render().catch((error) => {
        console.error(error);
        if (disposed) return;
        listBox.removeAttribute('aria-busy');
        listBox.innerHTML = '<p class="connector-list-status" role="alert">Could not load the connectors.</p>';
        content.innerHTML = `<div class="placeholder" role="alert"><strong>Could not open the connector editor.</strong><p><a href="${escape(listUrl())}">Reload the connector list</a></p></div>`;
        summaryBox.textContent = 'Could not load the connectors.';
    });
})();
