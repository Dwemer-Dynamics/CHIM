/**
 * OpenRouter model and provider lists for the LLM connector editor: the HerikaServer 47eaae92 llm_connectors.php
 * "OpenRouter model dropdown", its model info box and the "Providers dropdown", with the arrow-key, Enter and Escape
 * handling of ui/js/ploofy_connector.js. Lists open only when the user focuses or clicks Model or Provider while the
 * OpenRouter service is selected. They read OpenRouter's public catalog from the browser, as the original page did:
 * no API key, cookie or referrer is sent, nothing is saved, and a choice only fills the field (Save still decides).
 * The donor's Groq, Ploofy and LLM Studio lists need server endpoints this server does not have, so they are not here.
 */
(() => {
    'use strict';
    const root = document.querySelector('.connectors-page[data-entity="llm-connector"]');
    if (!root) return;
    const MARGIN = 8, PREFERRED_WIDTH = 420, TIMEOUT_MS = 15000;
    const sources = {
        model: {url:'https://openrouter.ai/api/v1/models',title:'OpenRouter Models',note:'Click or use the arrow keys and Enter to select. Pricing shown per 1M tokens.',
            failed:'Failed to load models. Check network/CORS.'},
        provider: {url:'https://openrouter.ai/api/v1/providers',title:'OpenRouter Providers',note:'Click or use the arrow keys and Enter to select. Value set to provider slug.',
            failed:'Failed to load providers. Check network/CORS.'},
    };
    const loaded = {model:null,provider:null};
    const loading = {model:null,provider:null};

    // The editor form is rendered later by connectors.js and replaced on each visit, so it is looked up each time.
    const formOf = () => root.querySelector('#connector-form');
    const valueOf = (name) => String(formOf()?.elements.namedItem(name)?.value || '');
    // Donor isOpenRouter(): the OpenRouter service with its endpoint or driver.
    const openRouter = () => valueOf('service').toLowerCase() === 'openrouter'
        && (valueOf('url').includes('openrouter.ai') || /openrouter/.test(valueOf('driver')));
    // Donor formatPrice(): OpenRouter lists a price per token; the list shows it per million tokens.
    const price = (value) => {
        const amount = Number.parseFloat(value);
        if (!Number.isFinite(amount) || amount < 0) return 'N/A';
        return '$' + (amount * 1000000).toFixed(4) + ' / 1M tokens';
    };
    // Donor formatContext(): the context window of the top provider, else the model's own.
    const context = (model) => {
        const raw = model.top_provider?.context_length || model.context_length || '';
        const number = Number(raw);
        return raw !== '' && Number.isFinite(number) ? number.toLocaleString('en-US') : String(raw || '');
    };
    // The pricing line shared by a list row and the info box.
    const pricing = (model) => `Pricing (per 1M tokens): input ${price(model.pricing?.prompt)} • output ${price(model.pricing?.completion)}`
        + (context(model) ? ` • context ${context(model)}` : '');

    // One shared request per list; a failure is not cached, so the next open tries again.
    const load = (kind) => {
        if (loaded[kind]) return Promise.resolve(loaded[kind]);
        if (loading[kind]) return loading[kind];
        loading[kind] = (async () => {
            try {
                const response = await fetch(sources[kind].url,{credentials:'omit',referrerPolicy:'no-referrer',cache:'no-store',
                    headers:{Accept:'application/json'},signal:AbortSignal.timeout?.(TIMEOUT_MS)});
                if (!response.ok) throw new Error('HTTP ' + response.status);
                const json = await response.json();
                const data = Array.isArray(json?.data) ? json.data : [];
                const text = (value) => typeof value === 'string' ? value : '';
                if (kind === 'model') {
                    loaded.model = data.map((m) => ({id:text(m?.id) || text(m?.canonical_slug),name:text(m?.name),description:text(m?.description),
                        pricing:m?.pricing && typeof m.pricing === 'object' ? m.pricing : {},top_provider:m?.top_provider && typeof m.top_provider === 'object' ? m.top_provider : {},
                        context_length:m?.context_length})).filter((m) => m.id !== '')
                        .sort((a,b) => a.name.localeCompare(b.name) || a.id.localeCompare(b.id));
                } else {
                    loaded.provider = data.map((p) => ({slug:text(p?.slug),name:text(p?.name),privacy:text(p?.privacy_policy_url),terms:text(p?.terms_of_service_url)}))
                        .filter((p) => p.slug !== '').sort((a,b) => a.slug.localeCompare(b.slug));
                }
                return loaded[kind];
            } finally { loading[kind] = null; }
        })();
        return loading[kind];
    };

    // A single listbox below whichever field owns it.
    const dropdown = document.createElement('div');
    dropdown.className = 'orm-dropdown';
    dropdown.hidden = true;
    const list = document.createElement('div');
    list.id = 'orm-catalog-list';
    list.setAttribute('role','listbox');
    // Keeps focus in the field so a row click selects instead of blurring.
    dropdown.addEventListener('mousedown',(event) => event.preventDefault());
    root.append(dropdown);
    let owner = null, kindOpen = null, items = [], highlighted = -1, session = 0;

    // Places the list under (or over) its field, clamped to the viewport like ploofy_connector.js.
    const position = () => {
        if (!owner?.isConnected) { close(); return; }
        const rect = owner.getBoundingClientRect();
        const viewport = document.documentElement.clientWidth || window.innerWidth;
        const width = Math.max(0,Math.min(Math.max(rect.width,PREFERRED_WIDTH),viewport - MARGIN * 2));
        const left = Math.min(Math.max(rect.left,MARGIN),Math.max(MARGIN,viewport - MARGIN - width));
        // Below the field, or above it when a short screen leaves more room there.
        const below = window.innerHeight - rect.bottom - MARGIN - 4;
        const above = rect.top - MARGIN - 4;
        const up = below < 200 && above > below;
        Object.assign(dropdown.style,{left:left + 'px',top:(rect.bottom + 4) + 'px',width:width + 'px',maxHeight:Math.max(120,Math.min(360,up ? above : below)) + 'px'});
        if (up) dropdown.style.top = Math.max(MARGIN,rect.top - 4 - dropdown.offsetHeight) + 'px';
    };
    // Hides the list; the new session makes any answer still on its way ignore this list.
    const close = () => {
        session++;
        dropdown.hidden = true;
        items = []; highlighted = -1;
        if (owner) { owner.setAttribute('aria-expanded','false'); owner.removeAttribute('aria-activedescendant'); }
        owner = null; kindOpen = null;
    };
    // The list title row.
    const head = (kind) => {
        const element = document.createElement('div');
        element.className = 'orm-head';
        element.textContent = sources[kind].title;
        // The model list also links to OpenRouter's own model page, which has filters this list does not.
        if (kind === 'model') {
            const link = document.createElement('a');
            link.href = 'https://openrouter.ai/models';
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.className = 'orm-head-link';
            link.textContent = 'Open on OpenRouter ↗';
            element.append(' ',link);
        }
        return element;
    };
    // Shows the title, the given notice rows and the option list under the owning field.
    const show = (kind,rows) => {
        list.setAttribute('aria-label',sources[kind].title);
        dropdown.replaceChildren(head(kind),...rows,list);
        dropdown.hidden = false;
        owner.setAttribute('aria-expanded','true');
        position();
    };
    // Shows a loading or error line instead of options.
    const message = (kind,className,text) => {
        const body = document.createElement('div');
        body.className = className;
        body.setAttribute('role','status');
        body.textContent = text;
        list.replaceChildren();
        items = []; highlighted = -1;
        owner.removeAttribute('aria-activedescendant');
        show(kind,[body]);
    };
    // Moves the keyboard highlight and tells assistive technology which option it is on.
    const highlight = (index) => {
        items.forEach((item,i) => item.setAttribute('aria-selected',String(i === index)));
        highlighted = index;
        if (items[index]) { owner.setAttribute('aria-activedescendant',items[index].id); items[index].scrollIntoView({block:'nearest'}); }
        else owner.removeAttribute('aria-activedescendant');
    };
    // Fills the field and fires the events connectors.js listens to, so the draft is marked unsaved.
    const choose = (value) => {
        const field = owner;
        close();
        field.value = value;
        field.dispatchEvent(new Event('input',{bubbles:true}));
        field.dispatchEvent(new Event('change',{bubbles:true}));
    };
    // A grey "no matches" line.
    const muted = (text) => { const element = document.createElement('div'); element.className = 'orm-muted orm-empty'; element.textContent = text; return element; };
    // One option: its main line and a grey detail line; all text is set as text, never as markup.
    const row = (id,main,sub,value,title) => {
        const element = document.createElement('div');
        element.className = 'orm-item';
        element.id = id;
        element.title = title;
        element.setAttribute('role','option');
        element.setAttribute('aria-selected','false');
        const first = document.createElement('div');
        first.textContent = main;
        element.append(first);
        if (sub) { const second = document.createElement('div'); second.className = 'orm-muted orm-sub'; second.textContent = sub; element.append(second); }
        element.addEventListener('click',() => choose(value));
        return element;
    };
    // Donor renderList(): filter by the typed text; providers are first narrowed to the model's own slug (vendor/model).
    const render = (kind) => {
        const query = owner.value.trim().toLowerCase();
        const note = document.createElement('div');
        note.className = 'orm-note';
        note.textContent = sources[kind].note;
        let matches;
        let empty = 'No matches';
        if (kind === 'model') {
            matches = loaded.model.filter((m) => !query || m.id.toLowerCase().includes(query) || m.name.toLowerCase().includes(query));
            items = matches.map((m,i) => row('orm-model-' + i,m.id + (m.name ? ' — ' + m.name : ''),pricing(m),m.id,m.description || m.name || m.id));
        } else {
            const model = valueOf('model').trim();
            const slug = model.indexOf('/') > 0 ? model.slice(0,model.indexOf('/')).trim() : '';
            const relevant = slug ? loaded.provider.filter((p) => p.slug === slug) : loaded.provider;
            if (slug) empty = 'No relevant providers for the selected model.';
            matches = relevant.filter((p) => !query || p.slug.toLowerCase().includes(query) || p.name.toLowerCase().includes(query));
            items = matches.map((p,i) => row('orm-provider-' + i,p.slug + (p.name ? ' — ' + p.name : ''),
                [p.privacy ? 'Privacy: ' + p.privacy : '',p.terms ? 'TOS: ' + p.terms : ''].filter(Boolean).join(' • '),p.slug,p.name || p.slug));
        }
        list.replaceChildren(...items);
        highlighted = -1;
        owner.removeAttribute('aria-activedescendant');
        show(kind,matches.length ? [note] : [note,muted(empty)]);
    };
    // Opens the list for a field: shows Loading until the catalog arrives, then the filtered options.
    const open = async (field,kind) => {
        if (field.disabled || field.readOnly || !openRouter()) return;
        if (owner !== field) close();
        owner = field; kindOpen = kind;
        field.setAttribute('aria-controls',list.id);
        const mine = session;
        if (!loaded[kind]) message(kind,'orm-note','Loading…');
        try { await load(kind); }
        catch { if (mine === session && owner === field) message(kind,'orm-err',sources[kind].failed); return; }
        // A late answer never reopens a list that was closed, moved to another field or left OpenRouter.
        if (mine !== session || owner !== field || document.activeElement !== field || !openRouter()) return;
        render(kind);
        updateInfo();
    };

    // Donor model info box: pricing of the exact model ID once the list has been read.
    const updateInfo = () => {
        const info = root.querySelector('#orm_model_info');
        if (!info) return;
        const model = valueOf('model').trim();
        if (!model || !openRouter() || !loaded.model) { info.hidden = true; info.replaceChildren(); return; }
        const found = loaded.model.find((m) => m.id === model);
        const title = document.createElement('div');
        title.className = 'orm-info-title';
        title.textContent = 'OpenRouter model info';
        const line = document.createElement('div');
        line.className = 'orm-muted orm-sub';
        line.textContent = found ? pricing(found) : 'No model info available';
        info.replaceChildren(...(found ? [title,line] : [line]));
        info.hidden = false;
    };

    // Which list a field opens: Model, Provider or none.
    const kindOf = (target) => {
        if (!(target instanceof HTMLInputElement) || !target.closest('#connector-form')) return null;
        return target.name === 'model' ? 'model' : target.name === 'provider' ? 'provider' : null;
    };
    // Combobox semantics only while OpenRouter owns the field (donor and ploofy_connector.js syncAria()).
    const syncAria = () => {
        for (const name of ['model','provider']) {
            const field = formOf()?.elements.namedItem(name);
            if (!(field instanceof HTMLInputElement)) continue;
            if (openRouter()) {
                field.setAttribute('role','combobox');
                field.setAttribute('aria-autocomplete','list');
                field.setAttribute('aria-controls',list.id);
                if (field !== owner) field.setAttribute('aria-expanded','false');
            } else for (const attribute of ['role','aria-autocomplete','aria-controls','aria-expanded','aria-activedescendant']) field.removeAttribute(attribute);
        }
    };
    root.addEventListener('focusin',(event) => { syncAria(); const kind = kindOf(event.target); if (kind) open(event.target,kind); });
    root.addEventListener('focusout',(event) => { if (event.target === owner) close(); });
    root.addEventListener('click',(event) => { const kind = kindOf(event.target); if (kind && event.target !== owner) open(event.target,kind); });
    root.addEventListener('input',(event) => {
        const name = event.target?.name;
        if (['service','url','driver'].includes(name)) { close(); syncAria(); updateInfo(); return; }
        if (name === 'model') updateInfo();
        if (event.target === owner && loaded[kindOpen]) render(kindOpen);
    });
    root.addEventListener('change',(event) => { if (event.target?.name === 'model') updateInfo(); });
    root.addEventListener('keydown',(event) => {
        const kind = kindOf(event.target);
        if (!kind || !openRouter()) return;
        if (event.key === 'Escape') { if (owner === event.target && !dropdown.hidden) { event.preventDefault(); event.stopPropagation(); close(); } return; }
        if (event.key === 'ArrowDown' && (owner !== event.target || dropdown.hidden)) { event.preventDefault(); open(event.target,kind); return; }
        if (owner !== event.target || dropdown.hidden) return;
        if (event.key === 'Enter') {
            event.preventDefault();
            if (highlighted >= 0) items[highlighted].click();
            return;
        }
        if (!items.length) return;
        if (event.key === 'ArrowDown') { event.preventDefault(); highlight((highlighted + 1) % items.length); }
        else if (event.key === 'ArrowUp') { event.preventDefault(); highlight(highlighted <= 0 ? items.length - 1 : highlighted - 1); }
    });
    // The editor scrolls inside the page frame; keep the list under its field.
    window.addEventListener('resize',() => { if (!dropdown.hidden) position(); });
    document.addEventListener('scroll',() => { if (!dropdown.hidden) position(); },true);
})();
