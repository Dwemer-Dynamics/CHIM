/**
 * The shell's search dialog (components/settings-search.twig). Ctrl K (Cmd K) on any page of the HerikaServer shell,
 * or the Settings bar's Search button, opens it. It finds settings, pages, connectors, prompts, plugins, profiles
 * and NPCs, and opens the one chosen. Nothing is changed from here.
 *
 * Pages are written into the dialog by the server. Everything else is read the first time the dialog opens: the
 * settings with their labels and places from settings.js (loaded then on pages that do not already have it), the
 * connector lists, the prompt catalog and the installed plugins. Profiles and NPCs can be many, so they are asked
 * of the server while typing. A source that cannot be read leaves the others working and is named in the status line.
 * A setting found on the Settings page itself opens in place through its row link, so unsaved drafts stay.
 */
(() => {
    'use strict';
    const dialog = document.querySelector('[data-chim-search]');
    if (!dialog) return;
    const field = dialog.querySelector('.chim-search-input');
    const list = dialog.querySelector('[role=listbox]');
    const status = dialog.querySelector('[role=status]');
    const {uiBase, apiBase, apiRoot} = dialog.dataset;
    const KINDS = ['Settings','Pages','Connectors','Prompts','Plugins','Profiles','NPCs'];
    const SHOWN_PER_KIND = {Settings: 12, Pages: 8};
    // Connector lists: [entity, Configuration tab, name].
    const CONNECTORS = [['llm-connector','llm','LLM'],['tts-connector','ttscfg','TTS'],['stt-connector','sttcfg','STT'],
        ['itt-connector','ittcfg','ITT'],['music-connector','musiccfg','Music']];
    let pages = [];
    try { pages = JSON.parse(dialog.dataset.pages || '[]'); } catch { pages = []; }
    let found = pages.map((page) => ({kind:'Pages',label:page.label,icon:page.icon,where:page.where,href:page.href}));
    let remote = [];
    let loading = null;
    let failed = [];
    let shown = [];
    let active = 0;
    let typingTimer = 0;
    let remoteRead = null;

    const json = (url, options) => window.ChimUi.api.json(url, options);
    const configUrl = (params) => uiBase + '/configuration?' + new URLSearchParams(params);

    // settings.js names every setting and knows where its row is; the Settings pages already load it.
    const settingsCatalog = () => {
        if (window.ChimSettings?.catalog) return Promise.resolve(window.ChimSettings.catalog);
        return new Promise((resolve, reject) => {
            const script = document.createElement('script');
            script.src = uiBase + '/assets/settings.js';
            script.onload = () => window.ChimSettings?.catalog ? resolve(window.ChimSettings.catalog) : reject(new Error('No settings catalog.'));
            script.onerror = () => reject(new Error('settings.js could not be loaded.'));
            document.head.append(script);
        });
    };

    // A saved value short enough to show beside its setting; connector IDs show the connector's name when listed.
    // A stored choice shows its schema label; a bare lowercase id ("none", "menu") shows capitalised.
    const valueText = (item, choices, schema = null) => {
        const value = item.value;
        if (typeof value === 'boolean') return value ? 'On' : 'Off';
        const index = Array.isArray(schema?.enum) ? schema.enum.indexOf(value) : -1;
        if (index >= 0 && schema.enumNames?.[index]) return String(schema.enumNames[index]);
        if (typeof value === 'string' && /^[a-z][a-z_]*$/.test(value)) return value.charAt(0).toUpperCase() + value.slice(1).replace(/_/g, ' ');
        if (item.key.endsWith('connector_id')) {
            const choice = Array.isArray(choices?.[item.key]) ? choices[item.key].find((entry) => Number(entry.id) === Number(value)) : null;
            return choice ? String(choice.label) : '';
        }
        if (typeof value === 'number') return String(value);
        if (typeof value === 'string' && value !== '' && value.length <= 40 && !value.includes('\n')) return value;
        return '';
    };

    // Path segments read in Title Case like the pages they name ("Silent NPC lines" -> "Silent NPC Lines").
    const titleCase = text => String(text ?? '').replace(/(^|\s)([a-z])/g, (match, space, letter) => space + letter.toUpperCase());

    // Every Global setting, with the Settings tab and card that show it, or the page it moved to. Two switches that
    // Settings shows as one row (settingPairs) are found as that row, under its name.
    const readSettings = async () => {
        const [catalog,described,saved] = await Promise.all([settingsCatalog(),json(apiBase),json(apiBase + '/config')]);
        const definitions = described.entities?.find((entity) => entity.name === 'config')?.settings ?? [];
        const savedByKey = new Map((saved.items ?? []).map((item) => [item.key,item]));
        const pairOf = (key) => catalog.settingPairs.find((pair) => pair.keys.includes(key));
        return definitions.filter((entry) => entry.scopes?.includes('global') && catalog.editable(entry) && pairOf(entry.key)?.keys[1] !== entry.key).map((entry) => {
            const pair = pairOf(entry.key);
            if (pair) {
                return {kind:'Settings',label:pair.label,where:'Settings › ' + (catalog.categories[catalog.settingTab(entry)] ?? ''),key:pair.keys.join(' '),text:pair.description,
                    href:configUrl({tab:'settings',settings_tab:catalog.settingTab(entry)}) + '#' + catalog.rowId(true,pair.id),value:'',changed:false};
            }
            const tab = catalog.settingTab(entry);
            const group = catalog.settingGroup(entry);
            const moved = catalog.relocated[entry.key];
            const value = savedByKey.get(entry.key);
            let where = 'Settings › ' + titleCase(catalog.categories[tab] ?? tab) + ' › ' + titleCase(catalog.groupTitles[group] ?? group);
            let href = configUrl({tab:'settings',settings_tab:tab}) + '#' + catalog.rowId(true,entry.key);
            if (moved) {
                where = moved[0];
                href = uiBase + '/configuration?' + moved[1];
            } else if (tab === 'player') {
                where = 'Player › Global Voice Defaults';
                href = configUrl({tab:'player'}) + '#player-voice-' + entry.key.replace(/[^a-z0-9]+/gi,'-');
            }
            return {kind:'Settings',label:catalog.settingLabel(entry.key),where,href,key:entry.key,text:catalog.descriptionOf(entry) ?? '',
                value:value ? valueText(value,saved.choices,entry.json_schema) : '',changed:Boolean(value) && value.source !== 'default'};
        });
    };

    const readConnectors = () => Promise.all(CONNECTORS.map(async ([entity,tab,name]) => {
        const reply = await json(apiBase + '/' + entity + '?limit=200');
        return (reply.items ?? []).map((item) => ({kind:'Connectors',label:String(item.label || item.model || name + ' connector ' + item.id),
            where:name + ' connector' + (item.model ? ' · ' + item.model : ''),href:configUrl({tab,record:String(item.id)}),text:String(item.driver ?? '')}));
    })).then((lists) => lists.flat());

    const readPrompts = async () => {
        const reply = await json(apiRoot + '/prompt-templates');
        return (reply.templates ?? []).map((template) => ({kind:'Prompts',label:String(template.label),
            where:'Prompts Manager › ' + (reply.features?.[template.feature] ?? template.feature ?? ''),href:configUrl({tab:'prompts',prompt:template.id}),
            key:template.id,text:String(template.use ?? '')}));
    };

    const readPlugins = async () => {
        const reply = await json(apiRoot + '/plugins');
        return (reply.plugins ?? []).map((plugin) => ({kind:'Plugins',label:String(plugin.name || plugin.id),where:'Server Plugins · ' + plugin.state,
            href:configUrl({tab:'serverplugins'}),key:plugin.id,text:String(plugin.description ?? '')}));
    };

    // Reads every source once; each that fails is named, and the rest are still searched.
    const load = () => {
        loading ??= (async () => {
            const sources = [['settings',readSettings],['connectors',readConnectors],['prompts',readPrompts],['plugins',readPlugins]];
            status.textContent = 'Loading…';
            const results = await Promise.allSettled(sources.map(([,read]) => read()));
            results.forEach((result, index) => {
                if (result.status === 'fulfilled') found = found.concat(result.value);
                else failed.push(sources[index][0]);
            });
            render();
        })();
        return loading;
    };

    // Profiles and NPCs matching the typed text, asked of the server after a short pause in typing.
    const readRemote = (text) => {
        remoteRead?.abort();
        remote = [];
        if (text.length < 2) return;
        const controller = remoteRead = new AbortController();
        const options = {signal:controller.signal};
        Promise.allSettled([
            json(apiBase + '/profile?' + new URLSearchParams({limit:'6',q:text}),options).then((reply) => (reply.items ?? []).map((profile) => ({
                kind:'Profiles',label:String(profile.label || 'Unnamed profile'),where:'Profile',
                href:configUrl({tab:'profiles',profile:String(profile.id)})}))),
            json(apiBase + '/npc?' + new URLSearchParams({limit:'6',q:text,search:'name'}),options).then((reply) => (reply.items ?? []).map((npc) => ({
                kind:'NPCs',label:String(npc.canonical_name || npc.character_id),where:'CHIM NPC',
                href:configUrl({tab:'npc'}) + '#entity/npc/' + encodeURIComponent(npc.character_id)}))),
        ]).then((results) => {
            if (controller.signal.aborted) return;
            remote = results.flatMap((result) => result.status === 'fulfilled' ? result.value : []);
            render();
        });
    };

    // Every word must appear in the name, place, key or description; name matches come first within each kind.
    const matches = (terms) => {
        const rank = (item) => {
            const label = item.label.toLowerCase();
            return (terms.every((term) => label.includes(term)) ? 2 : 0) + (label.startsWith(terms[0]) ? 1 : 0);
        };
        const hits = found.concat(remote).filter((item) => {
            const text = (item.label + ' ' + item.where + ' ' + (item.key ?? '') + ' ' + (item.text ?? '')).toLowerCase();
            return terms.every((term) => text.includes(term));
        });
        return KINDS.flatMap((kind) => hits.filter((item) => item.kind === kind)
            .map((item, order) => ({item,order,rank:rank(item)}))
            .sort((a, b) => b.rank - a.rank || a.order - b.order)
            .slice(0,SHOWN_PER_KIND[kind] ?? 6)
            .map(({item}) => item));
    };

    const setActive = (index) => {
        const options = list.querySelectorAll('[role=option]');
        if (!options.length) { field.removeAttribute('aria-activedescendant'); return; }
        active = Math.max(0,Math.min(options.length - 1,index));
        options.forEach((option, position) => option.setAttribute('aria-selected',String(position === active)));
        field.setAttribute('aria-activedescendant',options[active].id);
        options[active].scrollIntoView({block:'nearest'});
    };

    // Draws the results grouped by kind, with a status line that says how many and what could not be read.
    function render() {
        const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
        shown = terms.length ? matches(terms) : [];
        list.replaceChildren();
        let group = null;
        shown.forEach((item, index) => {
            if (group?.dataset.kind !== item.kind) {
                group = document.createElement('div');
                group.setAttribute('role','group');
                group.dataset.kind = item.kind;
                group.setAttribute('aria-label',item.kind);
                const head = document.createElement('div');
                head.className = 'chim-search-group';
                head.setAttribute('aria-hidden','true');
                head.textContent = item.kind;
                group.append(head);
                list.append(group);
            }
            const option = document.createElement('a');
            option.className = 'chim-search-result';
            option.id = 'chim-search-option-' + index;
            option.href = item.href;
            option.tabIndex = -1;
            option.dataset.index = String(index);
            option.dataset.settingsDestination = '';
            option.setAttribute('role','option');
            const name = document.createElement('span');
            name.className = 'chim-search-name';
            name.textContent = (item.icon ? item.icon + ' ' : '') + item.label;
            if (item.changed) {
                const mark = document.createElement('span');
                mark.className = 'chim-search-changed';
                mark.textContent = 'changed';
                name.append(' ',mark);
            }
            const value = document.createElement('span');
            value.className = 'chim-search-value';
            value.textContent = item.value ?? '';
            const where = document.createElement('span');
            where.className = 'chim-search-where';
            where.textContent = item.where;
            // The setting key stays searchable and shows on hover, not in the visible path.
            if (item.key && item.kind === 'Settings') option.title = item.key;
            option.append(name,value,where);
            group.append(option);
        });
        setActive(0);
        const missing = failed.length ? ' Could not read: ' + failed.join(', ') + '.' : '';
        if (!terms.length) status.textContent = (loading ? 'Type to search ' + found.length + ' items.' : '') + missing;
        else status.textContent = (shown.length ? shown.length + ' shown.' : 'Nothing matches. Try another word.') + missing;
    }

    // On the Settings page a setting opens in place through its row link (settings.js), keeping unsaved drafts;
    // every other result is a normal link, which the Settings page guards while it holds drafts.
    const open = (option, event) => {
        const target = new URL(option.href,window.location.href);
        const settingsPage = document.querySelector('[data-settings-page="globals"]');
        dialog.close();
        if (settingsPage && target.pathname === window.location.pathname && target.searchParams.get('tab') === 'settings' && target.hash) {
            event?.preventDefault();
            if (window.location.hash === target.hash) window.history.replaceState(null,'',window.location.pathname + window.location.search);
            window.location.hash = target.hash;
            return;
        }
        if (!event) option.click();
    };

    const show = () => {
        if (dialog.open) return;
        dialog.showModal();
        field.select();
        render();
        load();
    };

    document.addEventListener('keydown', (event) => {
        if (event.key.toLowerCase() !== 'k' || !(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey) return;
        event.preventDefault();
        show();
    });
    for (const button of document.querySelectorAll('[data-chim-search-open]')) button.addEventListener('click',show);
    field.addEventListener('input', () => {
        render();
        clearTimeout(typingTimer);
        typingTimer = setTimeout(() => readRemote(field.value.trim()),250);
    });
    field.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setActive(active + (event.key === 'ArrowDown' ? 1 : -1));
        } else if (event.key === 'Enter') {
            const option = list.querySelectorAll('[role=option]')[active];
            if (!option) return;
            event.preventDefault();
            open(option,null);
        }
    });
    // Plain clicks open the result here; modifier and middle clicks keep their usual new-tab behaviour.
    list.addEventListener('click', (event) => {
        const option = event.target.closest('[role=option]');
        if (!option || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
        open(option,event);
    });
    list.addEventListener('mousemove', (event) => {
        const option = event.target.closest('[role=option]');
        if (option && Number(option.dataset.index) !== active) setActive(Number(option.dataset.index));
    });
    // A click on the backdrop (the dialog element itself, outside its box) closes it.
    dialog.addEventListener('click', (event) => { if (event.target === dialog) dialog.close(); });
    dialog.addEventListener('close', () => { remoteRead?.abort(); });
})();
