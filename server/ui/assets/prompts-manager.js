'use strict';

/* Prompts Manager: a persistent list/detail page. The list searches the catalog the server put in the page by
   metadata only, groups it by feature (catalog order within a feature) and keeps one prompt selected. The detail
   pane follows the original HerikaServer editor: the read-only Default Prompt, then the Custom Prompt (empty means
   the default is used) with Save and Clear. It asks /api/v1/prompt-templates whether this request may change the
   wording and offers the editor only when the server says so. A local preview with synthetic sample values and the
   previous wording are optional disclosures. template.wording_mode "replace" (the norm) uses the saved wording
   instead of the default; "append" (older additive entries kept for compatibility) writes it after the default.
   A record whose wording lives in existing settings (owner_edit=true) offers an explicit link there; a record of
   live inputs only says so on purpose. Fixed instructions (fixed_text) are read-only unless the server lets this
   request write them; then they have their own editor, saved through /fixed apart from the wording. A record with a known setting_key is that existing setting, edited here for Global or one named profile
   (Applies to) through the settings edit API (api_base_path) with its compare-and-set writes: Global sends the
   presence and value it read, a profile the revision it read. Inherit removes that level's value, as in Settings. At narrow widths the page is one pane with Back to prompts. All text is set with textContent, so
   placeholders and markup stay literal. */

(() => {
    const root = document.querySelector('[data-pm-root]');
    if (!root) return;

    const $ = (id) => document.getElementById(id);
    const el = {
        search: $('pm-search'), searchClear: $('pm-search-clear'), count: $('pm-count'),
        access: $('pm-access'), accessText: $('pm-access-text'), accessRetry: $('pm-access-retry'),
        unavailable: $('pm-unavailable'), reloadPage: $('pm-reload-page'),
        layout: $('pm-layout'), list: $('pm-list'), empty: $('pm-empty'), emptyText: $('pm-empty-text'), clearSearch: $('pm-clear-search'),
        detail: $('pm-detail'), back: $('pm-back'), placeholder: $('pm-placeholder'), body: $('pm-detail-body'),
        title: $('pm-title'), state: $('pm-state'), context: $('pm-context'), use: $('pm-use'), owner: $('pm-owner'), inlineRelations: $('pm-inline-relations'),
        ownerAction: $('pm-owner-action'), ownerActionText: $('pm-owner-action-text'), ownerLink: $('pm-owner-link'),
        live: $('pm-live'), liveText: $('pm-live-text'),
        tokens: $('pm-tokens'), tokenStatus: $('pm-token-status'), tokenValue: $('pm-token-value'),
        tokenSave: $('pm-token-save'), tokenDiscard: $('pm-token-discard'), tokenReset: $('pm-token-reset'),
        tokenRefresh: $('pm-token-refresh'), tokenMessage: $('pm-token-message'),
        wording: $('pm-wording'), source: $('pm-source'), sourceMissing: $('pm-source-missing'), sourceChanged: $('pm-source-changed'),
        protectedNote: $('pm-protected'), protectedText: $('pm-protected-text'),
        fixedEditor: $('pm-fixed-editor'), fixedStatus: $('pm-fixed-status'), fixedDraft: $('pm-fixed-draft'), fixedError: $('pm-fixed-error'),
        fixedHelp: $('pm-fixed-help'), fixedSave: $('pm-fixed-save'), fixedDiscard: $('pm-fixed-discard'), fixedReset: $('pm-fixed-reset'),
        fixedConfirm: $('pm-fixed-confirm'), fixedConfirmYes: $('pm-fixed-confirm-yes'), fixedConfirmNo: $('pm-fixed-confirm-no'),
        additionStatus: $('pm-addition-status'), note: $('pm-addition-note'), noteText: $('pm-addition-note-text'), retry: $('pm-addition-retry'),
        editor: $('pm-editor'), editorActions: $('pm-editor-actions'),
        conflict: $('pm-conflict'), conflictTitle: $('pm-conflict-title'), conflictText: $('pm-conflict-text'), conflictSaved: $('pm-conflict-saved'),
        conflictKeep: $('pm-conflict-keep'), conflictTake: $('pm-conflict-take'), uncertain: $('pm-uncertain'), uncertainReload: $('pm-uncertain-reload'),
        legacy: $('pm-legacy'), draftLabel: $('pm-draft-label'), draftHelp: $('pm-draft-help'), useDefault: $('pm-use-default'),
        draft: $('pm-draft'), draftCount: $('pm-draft-count'), draftError: $('pm-draft-error'),
        preview: $('pm-preview'), effective: $('pm-effective'), effectiveTag: $('pm-effective-tag'), previewHelp: $('pm-preview-help'),
        previous: $('pm-previous'), previousSummary: $('pm-previous-summary'), previousText: $('pm-previous-text'), previousUse: $('pm-previous-use'),
        save: $('pm-save'), discard: $('pm-discard'), reset: $('pm-reset'),
        confirm: $('pm-confirm'), confirmQuestion: $('pm-confirm-question'), confirmYes: $('pm-confirm-yes'), confirmNo: $('pm-confirm-no'),
        announce: $('pm-announce'),
        scopeRow: $('pm-scope-row'), scope: $('pm-scope'), scopeRetry: $('pm-scope-retry'), scopeHelp: $('pm-scope-help'),
        sourceLabel: $('pm-source-label'), sourceNote: $('pm-source-note'),
        inheritRow: $('pm-inherit-row'), inherit: $('pm-inherit'), inheritLabel: $('pm-inherit-label'),
    };

    const TOKEN = /\{\{([a-z_]+)\}\}/g;
    const placeholder = (name) => `{{${name}}}`;
    const api = root.dataset.apiRoot ? `${root.dataset.apiRoot}/prompt-templates` : '';
    const uiBase = (root.dataset.uiBase || '').replace(/\/+$/, '');
    // The settings edit API (GET /config, GET /profile/{id}/settings and their one-key PATCH routes).
    const editApi = (root.dataset.apiBase || '').replace(/\/+$/, '');
    // Existing settings whose wording this page edits; their definitions, presets, import and export stay in Settings.
    const SETTING_KEYS = new Set(['diary.prompt']);
    // ConfigManager's limit for multiline_text settings; the server checks it again.
    const SETTING_CHARACTERS = 4000;
    const WRITE_TIMEOUT_MS = 15000;
    const CONFLICT_TITLE = el.conflictTitle.textContent;
    // Synthetic values for the preview; never game data. Other variables get a bracketed sample label.
    const SAMPLE = {
        npc: 'Mara Vale', player: 'Rowan Reed', language: 'English', word_target: '40', emotions: 'calm, curious, wary',
        location: 'Whiterun market', time: 'early evening', weather: 'light rain', topic: 'the road north',
    };
    const sampleValue = (name) => SAMPLE[name] ?? `[sample ${name.replace(/_/g, ' ')}]`;
    // The #NAME# variables a setting-owned prompt may use, with the same synthetic samples.
    const SETTING_TOKEN = /#(?:HERIKA_NAME|PLAYER_NAME)#/g;
    const SETTING_SAMPLE = { '#HERIKA_NAME#': SAMPLE.npc, '#PLAYER_NAME#': SAMPLE.player };
    // The additive (append) templates are written into this section of the system message (PromptManager::firstMeeting()).
    const ADDITION_SECTION = 'first_meeting';
    // Matches the one-pane breakpoint in prompts-manager.css.
    const narrow = window.matchMedia('(max-width: 900px)');

    // Saved state per template ID from the list, and unsaved drafts kept across switching prompts
    // as {text, etag, revision}: the server state the draft was written against.
    const states = new Map();
    // The list read's access answer; null until it arrives. listCheck is 'checking', 'done', 'failed' or 'off'.
    let listAccess = null;
    let listCheck = api ? 'checking' : 'off';
    const drafts = new Map();
    // Saved fixed instructions per template ID, and unsaved fixed drafts as {text, etag}.
    const fixedStates = new Map();
    const fixedDrafts = new Map();
    const tokenDrafts = new Map();
    // Setting-owned prompts: the Global saved state per key for the list, the scopes this page can write, the chosen
    // scope, and unsaved drafts per `${id}@${scope}` as {inherit, text, basis}: the saved state they were written on.
    const settingStates = new Map();
    // defaultsKeys: setting keys the protected record (the former NPC Defaults) still keeps a value for, or null if unread.
    const scopes = { status: 'idle', profiles: [], defaultsId: null, defaultsKeys: null };
    const settingDrafts = new Map();
    const SCOPE_PATTERN = /^(global|profile-[1-9][0-9]{0,9})$/;
    let scopeId = (() => {
        const value = new URLSearchParams(window.location.search).get('prompt_scope') ?? '';
        return SCOPE_PATTERN.test(value) ? value : 'global';
    })();
    // Writes whose outcome the page never learned, by template ID: the revision before and the intended wording.
    const unconfirmed = new Map();
    // The selected template: its catalog entry, the server snapshot and what the editor is waiting for.
    let view = null;
    let selectedId = null;
    let loadToken = 0;
    let errorTimer = 0;

    /* Reads the catalog the server rendered into the page; anything malformed counts as unavailable. */
    function readCatalog() {
        try {
            const data = JSON.parse(root.dataset.catalog || 'null');
            if (data && Array.isArray(data.templates)) {
                const templates = data.templates.filter((entry) => entry && typeof entry.id === 'string' && entry.id !== '');
                return { ...data, templates, parts: data.parts && typeof data.parts === 'object' ? data.parts : {} };
            }
        } catch (error) {
            // Fall through to the unavailable state below.
        }
        return null;
    }

    const catalog = readCatalog();
    const str = (value) => (typeof value === 'string' ? value : '');

    /* ---- Catalog metadata ---- */

    // Feature labels and order, when the catalog supplies them as {id: label} or [{id, label}].
    const featureLabels = new Map();
    if (catalog) {
        const features = catalog.features;
        if (Array.isArray(features)) {
            features.forEach((item) => { if (item && typeof item.id === 'string') featureLabels.set(item.id, str(item.label) || item.id); });
        } else if (features && typeof features === 'object') {
            Object.entries(features).forEach(([key, value]) => featureLabels.set(key, typeof value === 'string' ? value : (str(value?.label) || key)));
        }
    }

    const featureKey = (entry) => (typeof entry.feature === 'string' ? entry.feature : str(entry.feature?.id));

    function featureLabel(entry) {
        const key = featureKey(entry);
        if (!key) return 'Other prompts';
        const label = str(entry.feature_label) || str(entry.feature?.label) || featureLabels.get(key);
        if (label) return label;
        const words = key.replace(/[_-]+/g, ' ').trim();
        return words.charAt(0).toUpperCase() + words.slice(1);
    }

    const partLabel = (entry) => str(entry.part_label) || str(catalog.parts[entry.part]) || str(entry.part);

    /* Where a record's wording is changed: 'editor' on this page, 'owner' in existing settings, or 'live' when the
       record is made of live inputs only and has no fixed wording. */
    function role(entry) {
        if (entry.editable === true) return 'editor';
        if (SETTING_KEYS.has(entry.setting_key)) return 'setting';
        if (entry.owner_edit === true) return 'owner';
        return 'live';
    }

    /* For an editable record: 'static' with its default wording, 'missing' when the default cannot be read. */
    function kind(entry) {
        return entry.available !== false && typeof entry.source === 'string' ? 'static' : 'missing';
    }

    /* 'replace' uses the saved wording instead of the default; 'append' (older additive entries) writes it after. */
    const modeOf = (entry) => ((str(entry?.wording_mode) || str(entry?.template?.wording_mode)) === 'append' ? 'append' : 'replace');
    const defaultText = (entry) => (kind(entry) === 'static' ? normalize(entry.source) : '');

    // Configuration tabs the UI routes serve (ui/public/index.php); an owner link must open one of these or an entity editor.
    const OWNER_TABS = new Set(['npc', 'profiles', 'settings', 'globals', 'narration', 'player', 'oghma', 'npcbio', 'items',
        'actions', 'locations', 'prompts', 'llm', 'ttscfg', 'sttcfg', 'ittcfg', 'keys', 'serverplugins']);

    // Prompts whose settings live on a page the catalog does not name: prompt ID -> [link, label]. The Inline narration
    // instructions apply only with the NPC stage-direction mode and emote cleanup in Global Settings > Prompt & Rechat.
    const RELATED_SETTINGS = {
        general_instructions_inline_narration: ['configuration?tab=settings&settings_tab=prompt-rechat#narration-inline', 'Open Inline narration settings'],
        general_instructions_inline_narration_narrator: ['configuration?tab=settings&settings_tab=prompt-rechat#narration-inline', 'Open Inline narration settings'],
        general_instructions_inline_narration_npc: ['configuration?tab=settings&settings_tab=prompt-rechat#narration-inline', 'Open Inline narration settings'],
    };

    // Optional Inline narration wording for one stage-direction mode: prompt ID -> the modes it is for. Until it has a
    // Custom Prompt of its own the mode inherits the shared prompt (the catalog's description says so); these notes only
    // link the related prompts, and each is shown only when the catalog lists the prompts it names.
    const INLINE_SHARED = 'general_instructions_inline_narration';
    const INLINE_MODES = {
        general_instructions_inline_narration_narrator: 'Narrator voice',
        general_instructions_inline_narration_npc: 'NPC voice and Subtitles only',
    };

    /* Returns a same-origin path for a known local page, or null; nothing else is ever made a link. */
    function ownerHref(raw) {
        if (typeof raw !== 'string' || raw === '' || raw.length > 300 || /[\u0000-\u001f\u007f\\]/.test(raw)) return null;
        let url;
        try {
            url = new URL(raw, new URL(`${uiBase}/`, window.location.origin));
        } catch (error) {
            return null;
        }
        if (url.origin !== window.location.origin || url.username || url.password) return null;
        const path = url.pathname;
        const tab = url.searchParams.get('tab');
        const known = (path === `${uiBase}/configuration` && OWNER_TABS.has(tab))
            || (path === `${uiBase}/` && url.searchParams.get('section') === 'roleplay' && ['diaries', 'questgen'].includes(tab));
        if (!known) return null;
        for (const [key, value] of url.searchParams) {
            if (!/^[a-z_]{1,32}$/.test(key) || !/^[A-Za-z0-9_.-]{0,64}$/.test(value)) return null;
        }
        if (url.hash && !/^#[A-Za-z0-9_-]{1,64}$/.test(url.hash)) return null;
        return path + url.search + url.hash;
    }

    /* Builds the lowercase text one entry is searched by: metadata and its saved status, never the template text. */
    function searchText(entry) {
        const state = states.get(entry.id)?.state;
        return [entry.label, entry.id, String(entry.id).replace(/_/g, ' '), entry.use, INLINE_MODES[entry.id], partLabel(entry), featureLabel(entry),
            featureKey(entry), entry.owner_label,
            { editor: 'editable wording', setting: 'editable wording global profile', owner: 'settings wording owner', live: 'live inputs' }[role(entry)],
            role(entry) === 'editor' && kind(entry) === 'missing' ? 'unavailable missing' : '',
            role(entry) === 'editor' && modeOf(entry) === 'append' ? 'addition' : '',
            { shipped: 'default', active: 'custom', stale: 'custom inactive', invalid: 'custom inactive' }[state] ?? '']
            .map(str).join(' ').toLowerCase();
    }

    function badge(text, kindName) {
        const span = document.createElement('span');
        span.className = 'status-badge';
        if (kindName) span.dataset.kind = kindName;
        span.textContent = text;
        return span;
    }

    /* The one status a prompt shows, in the list and beside its title; null when the page could not check it. */
    function statusBadge(entry) {
        const r = role(entry);
        if (r === 'owner') return badge('↗ In settings', 'link');
        if (r === 'live') return badge('Live inputs', 'muted');
        if (r === 'setting') {
            // The Global level as last read; a profile's own value is shown in the editor for that profile.
            const global = settingStates.get(entry.setting_key);
            return global ? badge(global === 'active' ? 'Custom' : 'Default', global === 'active' ? 'active' : 'default') : null;
        }
        if (kind(entry) === 'missing') return badge('Unavailable', 'danger');
        const state = states.get(entry.id)?.state;
        const fixedState = fixedStates.get(entry.id)?.state;
        const append = modeOf(entry) === 'append';
        if (state === 'active' || fixedState === 'active') return badge(append ? 'Addition' : 'Custom', 'active');
        if (['stale', 'invalid'].includes(state) || ['stale', 'invalid'].includes(fixedState)) return badge(append ? 'Addition inactive' : 'Custom inactive', 'warn');
        if (state === 'shipped') return badge('Default', 'default');
        return null;
    }

    function announce(message) {
        // Clearing first makes a repeated message be read again.
        el.announce.textContent = '';
        window.setTimeout(() => { el.announce.textContent = message; }, 30);
    }

    /* ---- List ---- */

    const items = () => [...el.list.querySelectorAll('button.pm-item')];

    /* Redraws the grouped list for the current search and the title's status, independently of drafts. */
    function render() {
        const query = el.search.value.trim();
        const words = query.toLowerCase().split(/\s+/).filter(Boolean);
        const visible = catalog.templates.filter((entry) => {
            const haystack = searchText(entry);
            return words.every((word) => haystack.includes(word));
        });
        const focusedItem = document.activeElement?.closest?.('button.pm-item')?.dataset.id ?? null;

        // Feature groups in the catalog's feature order, then in order of first appearance.
        const groups = new Map();
        [...featureLabels.keys()].forEach((key) => groups.set(key, []));
        visible.forEach((entry) => {
            const key = featureKey(entry) || '\u0000other';
            if (!groups.has(key)) groups.set(key, []);
            groups.get(key).push(entry);
        });

        el.list.replaceChildren();
        for (const [key, entries] of groups) {
            if (entries.length === 0) continue;
            const group = document.createElement('section');
            group.className = 'pm-group';
            const headingId = `pm-group-${key.replace(/[^a-z0-9_-]/gi, '') || 'other'}`;
            group.setAttribute('aria-labelledby', headingId);
            const heading = document.createElement('h3');
            heading.className = 'pm-group-head';
            heading.id = headingId;
            heading.textContent = featureLabel(entries[0]);
            const list = document.createElement('ul');
            list.className = 'pm-items';
            entries.forEach((entry) => list.append(item(entry)));
            group.append(heading, list);
            el.list.append(group);
        }

        // One tab stop for the list: the selected prompt when it is shown, else the first one.
        const buttons = items();
        const stop = buttons.find((button) => button.dataset.id === selectedId) ?? buttons[0];
        if (stop) stop.tabIndex = 0;
        if (focusedItem) {
            const again = buttons.find((button) => button.dataset.id === focusedItem);
            (again ?? stop ?? el.search).focus();
        }

        const total = catalog.templates.length;
        const noun = (n) => (n === 1 ? 'prompt' : 'prompts');
        el.count.textContent = query ? `${visible.length} of ${total} ${noun(total)} match` : `${total} ${noun(total)}`;
        el.searchClear.hidden = el.search.value === '';
        el.empty.hidden = visible.length !== 0;
        if (visible.length === 0) el.emptyText.textContent = `No prompts match “${query}”.`;

        if (view) {
            const status = statusBadge(view.entry);
            el.state.replaceChildren(...(status ? [status] : []));
        }
    }

    /* One list row: name, part and status as a button that selects the prompt. */
    function item(entry) {
        const li = document.createElement('li');
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'pm-item';
        button.id = `pm-item-${entry.id}`;
        button.dataset.id = entry.id;
        button.tabIndex = -1;
        if (entry.id === selectedId) button.setAttribute('aria-current', 'true');
        const name = document.createElement('span');
        name.className = 'pm-item-label';
        name.textContent = str(entry.label) || entry.id;
        const meta = document.createElement('span');
        meta.className = 'pm-item-meta';
        meta.textContent = partLabel(entry);
        const status = document.createElement('span');
        status.className = 'pm-item-status';
        const main = statusBadge(entry);
        // Default is the normal state, so the list badges only prompts that differ from it.
        if (main && main.dataset.kind !== 'default') status.append(main);
        if (drafts.has(entry.id) || fixedDrafts.has(entry.id) || tokenDrafts.has(entry.id) || hasSettingDraft(entry.id)) status.append(badge('Unsaved', 'draft'));
        button.append(name, meta, status);
        li.append(button);
        return li;
    }

    /* ---- Text helpers ---- */

    /* Writes text into a <pre> with each {{placeholder}} marked, as text nodes only. */
    function writeText(target, text, pattern = TOKEN) {
        target.replaceChildren();
        target.classList.remove('pm-empty-text');
        const value = String(text);
        let last = 0;
        for (const match of value.matchAll(pattern)) {
            if (match.index > last) target.append(document.createTextNode(value.slice(last, match.index)));
            const mark = document.createElement('span');
            mark.className = 'pm-token';
            mark.textContent = match[0];
            target.append(mark);
            last = match.index + match[0].length;
        }
        if (last < value.length) target.append(document.createTextNode(value.slice(last)));
    }

    /* ---- Wording rules, as the server checks them; the server stays the authority. ---- */

    function normalize(text) {
        return text.replace(/\r\n?/g, '\n');
    }

    function xmlEscape(text) {
        return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&apos;');
    }

    /* Lists variables for a message: "{{npc}}", "{{npc}} or {{player}}", "{{a}}, {{b}} or {{c}}". */
    function orList(names) {
        const tokens = names.map(placeholder);
        return tokens.length < 2 ? (tokens[0] ?? '') : `${tokens.slice(0, -1).join(', ')} or ${tokens[tokens.length - 1]}`;
    }

    /* Returns an error message for a draft, or '' when the server should accept it. Wording is never saved empty. */
    function draftError(text, limits, noun = modeOf(view?.entry) === 'append' ? 'addition' : 'custom prompt') {
        const normalized = normalize(text);
        if (/[^\P{Cc}\t\n]/u.test(normalized)) return 'Remove the control character; only tabs and line breaks are allowed.';
        const trimmed = normalized.trim();
        if (trimmed === '') return `An empty ${noun} can’t be saved. Use Clear to go back to the default.`;
        if ([...trimmed].length > limits.characters) return `Shorten the ${noun} to ${limits.characters.toLocaleString()} characters.`;
        const allowed = limits.placeholders;
        const names = [...trimmed.matchAll(/\{\{([^{}]*)\}\}/g)].map((match) => match[1]);
        if (names.some((name) => !allowed.includes(name))) {
            return allowed.length ? `Only ${orList(allowed)} may be used as variables here.` : 'This wording takes no variables; remove the double braces.';
        }
        const rest = allowed.reduce((value, name) => value.split(placeholder(name)).join('\u0000'), trimmed);
        if (rest.includes('{{') || rest.includes('}}') || /\{{3}|\}{3}/.test(trimmed)) {
            return allowed.length ? `Double braces must form ${orList(allowed)}.` : 'This wording takes no variables; remove the double braces.';
        }
        if (requestBytes(trimmed) > limits.bytes) return `The ${noun} is too large to send; shorten it.`;
        return '';
    }

    /* The server's limits with safe fallbacks, so a missing field never breaks the editor. */
    function limitsOf(raw) {
        const limits = raw && typeof raw === 'object' ? raw : {};
        return {
            characters: Number.isFinite(limits.characters) && limits.characters > 0 ? limits.characters : 1000,
            bytes: Number.isFinite(limits.bytes) && limits.bytes > 0 ? limits.bytes : 4096,
            placeholders: Array.isArray(limits.placeholders) ? limits.placeholders.filter((name) => typeof name === 'string' && /^[a-z_]{1,32}$/.test(name)) : [],
        };
    }

    function requestBytes(text) {
        return new TextEncoder().encode(JSON.stringify({ addition: text })).length;
    }

    /* ---- Server calls ---- */

    /* Sends one request; a write that cannot be confirmed (network, timeout, 5xx, bad JSON) reports uncertain. */
    async function call(path, { method = 'GET', etag = null, body } = {}) {
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), WRITE_TIMEOUT_MS);
        const headers = { Accept: 'application/json' };
        if (method !== 'GET') {
            Object.assign(headers, { 'Content-Type': 'application/json', 'X-Chim-Request': 'prompt-templates', ...(etag ? { 'If-Match': etag } : {}) });
        }
        try {
            const response = await fetch(api + path, {
                method, headers, cache: 'no-store', credentials: 'same-origin', signal: controller.signal,
                ...(body === undefined ? {} : { body: JSON.stringify(body) }),
            });
            const data = await response.json().catch(() => null);
            const uncertain = response.status >= 500 || (response.ok && !data);
            return { status: response.status, ok: response.ok && !uncertain, uncertain, data, etag: response.headers.get('ETag') };
        } catch (error) {
            return { status: 0, ok: false, uncertain: true, data: null, etag: null };
        } finally {
            window.clearTimeout(timer);
        }
    }

    /* Says once, under search, what this request may do with wording. */
    function renderAccess() {
        const hasEditable = catalog.templates.some((entry) => role(entry) === 'editor');
        el.access.hidden = !hasEditable;
        el.accessRetry.hidden = listCheck !== 'failed';
        let text = '';
        let tone = 'muted';
        if (listCheck === 'off') {
            text = 'Prompt wording cannot be changed from this page.';
        } else if (listCheck === 'checking') {
            text = 'Checking whether prompt wording can be changed…';
        } else if (listCheck === 'failed') {
            text = 'Could not check whether prompt wording can be changed.';
            tone = 'warn';
        } else if (!listAccess?.protected) {
            text = '🔒 The server refused prompt editing.';
        } else if (listAccess.store === 'missing') {
            text = 'Saving wording is off: this server’s database has no place for it yet. Run the database migrations.';
            tone = 'warn';
        } else if (listAccess.store !== 'ready') {
            text = 'Saved wording is unavailable with this server’s database. The default wording is used.';
            tone = 'warn';
        } else {
            el.access.hidden = true;
        }
        el.accessText.textContent = text;
        el.access.dataset.kind = tone;
    }

    /* Loads every template's saved state for the list status; failure leaves the list as it is. */
    async function loadStates() {
        if (!api) { renderAccess(); return; }
        listCheck = 'checking';
        renderAccess();
        const result = await call('');
        if (!result.ok || !Array.isArray(result.data?.templates) || !result.data.access || typeof result.data.access !== 'object') {
            listCheck = 'failed';
            renderAccess();
            return;
        }
        result.data.templates.forEach((entry) => {
            if (entry?.override) states.set(entry.id, entry.override);
            if (entry?.fixed) fixedStates.set(entry.id, entry.fixed);
        });
        listAccess = result.data.access;
        listCheck = 'done';
        renderAccess();
        render();
    }

    /* ---- Editor ---- */

    /* The text the Custom Prompt starts from for a server state. Append mode edits the addition alone. Replace mode
       edits the saved wording, and is empty when none is saved (the default is used); an older additive value is
       shown after the default, as the prompt used it. */
    function baseline(override, entry) {
        if (!override) return '';
        const addition = typeof override.addition === 'string' ? normalize(override.addition) : null;
        if (addition === null) return '';
        if (modeOf(entry) === 'append') return addition;
        return override.wording_mode === 'append' ? `${defaultText(entry)}\n\n${addition}` : addition;
    }
    const saved = () => baseline(view?.override, view?.entry);
    const isDirty = () => Boolean(view?.override) && el.draft.value !== saved();
    const locked = () => !view || view.busy || view.uncertain;
    // Saved wording kept in the older additive form; saving it converts it to replacement wording.
    const legacy = () => modeOf(view?.entry) === 'replace' && view?.override?.wording_mode === 'append' && typeof view.override.addition === 'string';
    // Inactive wording can be saved unchanged, which checks it again against the current default.
    const canSave = () => isDirty() || ['stale', 'invalid'].includes(view.override.state) || legacy();
    const draftBlank = () => normalize(el.draft.value).trim() === '';

    function rememberDraft() {
        if (!view?.override?.writable) return;
        // Until a conflict is reviewed the draft stays based on the state it was written against.
        const base = view.conflict && !view.reviewed ? view.base : view.override;
        const had = drafts.has(view.id);
        if (isDirty()) drafts.set(view.id, { text: el.draft.value, etag: base.etag, revision: base.revision });
        else drafts.delete(view.id);
        // The list's Unsaved badge follows; search, selection and count do not depend on it.
        if (had !== drafts.has(view.id)) render();
    }

    /* Redraws the buttons, counter, error and preview for the current draft. */
    function refreshEditor() {
        if (view?.setting) { refreshSetting(); return; }
        const override = view.override;
        const text = el.draft.value;
        // Unchanged text is not judged until it would be saved; a blank edit says how to go back to the default instead.
        const error = !isDirty() && !canSave() ? '' : draftError(text, override.limits);
        const characters = [...normalize(text).trim()].length;
        el.draftCount.textContent = `${characters.toLocaleString()} / ${override.limits.characters.toLocaleString()} characters`;
        if (el.draftError.textContent !== error) {
            // Shown by the field at once; announced when the writer pauses, so typing is not interrupted.
            window.clearTimeout(errorTimer);
            if (error) errorTimer = window.setTimeout(() => { if (el.draftError.textContent === error) announce(error); }, 900);
        }
        el.draftError.textContent = error;
        el.draftError.hidden = error === '';
        el.draft.setAttribute('aria-invalid', String(error !== ''));
        const reviewPending = view.conflict && !view.reviewed;
        el.save.disabled = locked() || reviewPending || !canSave() || error !== '';
        // Discard appears only when there is something to discard.
        const dirty = isDirty();
        if (!dirty && document.activeElement === el.discard) el.draft.focus();
        el.discard.hidden = !dirty || Boolean(view.confirming);
        el.discard.disabled = locked();
        // A blank draft is how saved wording is cleared: Clear stays offered for it instead of Save.
        el.reset.disabled = locked() || reviewPending || (dirty && !draftBlank()) || override.addition == null;
        syncReset();
        el.draft.readOnly = Boolean(view.busy || view.uncertain);
        el.previousUse.disabled = locked() || reviewPending || dirty;
        const replace = modeOf(view.entry) === 'replace';
        el.useDefault.hidden = !replace || defaultText(view.entry) === '';
        el.useDefault.disabled = el.draft.readOnly || el.draft.value === defaultText(view.entry);
        el.legacy.hidden = !legacy();
        rememberDraft();
        renderPreview();
    }

    /* Shows or hides the Custom Prompt and its action bar together. */
    function showEditor(visible) {
        el.editor.hidden = !visible;
        el.editorActions.hidden = !visible;
    }

    function showNote(message, retry) {
        el.note.hidden = false;
        el.noteText.textContent = message;
        el.retry.hidden = !retry;
    }

    /* Explains why editable wording cannot be changed from this request. */
    function lockedReason(access, override) {
        if (!access.protected) return '🔒 The server refused access to custom prompts. The prompt uses its default wording unless other wording is saved.';
        if (access.store === 'missing') return 'This server’s database has no place for custom prompts yet; run the database migrations. The default wording is used.';
        if (access.store !== 'ready') return 'Custom prompts cannot be used with this server’s database right now. The default wording is used.';
        if (!override.etag) return 'The default wording cannot be read on this server, so no custom prompt can be saved.';
        return 'Editing is not available right now.';
    }

    const STATE_TEXT = {
        append: {
            shipped: () => 'Not set: the default wording is used alone. Text here is written after it in ordinary dialogue.',
            active: (o) => `In use (revision ${o.revision}): written after the default wording in every eligible conversation.`,
            stale: () => 'Inactive: saved for an earlier default or contract. Review it and save again to use it.',
            invalid: () => 'Inactive: the stored text no longer passes the checks. Edit it and save again to use it.',
        },
        replace: {
            shipped: () => 'Empty: the default prompt is used. Write your own wording here to use it instead.',
            active: (o) => `In use (revision ${o.revision}) instead of the default, for every NPC on this server.`,
            stale: () => 'Inactive: saved for an earlier default or contract, so the default is used. Review it and save again to use it.',
            invalid: () => 'Inactive: the stored wording no longer passes the checks, so the default is used. Edit it and save again to use it.',
        },
    };

    /* Sets the editor's names and help for the template's wording mode and allowed variables. */
    function renderEditorCopy(override) {
        const append = modeOf(view.entry) === 'append';
        const allowed = override.limits.placeholders;
        el.draftLabel.textContent = append ? 'Addition' : 'Custom prompt';
        el.draftHelp.textContent = allowed.length ? `Variables: ${allowed.map(placeholder).join(', ')}` : 'This wording takes no variables.';
        el.save.textContent = append ? 'Save addition' : 'Save custom prompt';
        el.reset.textContent = 'Clear…';
        el.reset.setAttribute('aria-label', append ? 'Clear addition…' : 'Clear custom prompt…');
        const previousAppend = view.override?.previous_wording_mode === 'append';
        el.previousSummary.textContent = append || previousAppend ? 'Previous addition' : 'Previous wording';
        el.previousUse.textContent = previousAppend && !append ? 'Copy as replacement wording' : 'Copy into the custom prompt';
        $('pm-previous-append-help').hidden = !previousAppend || append;
    }

    /* Shows the fixed instructions CHIM adds (such as a reply schema): read-only, or in their own editor when writable. */
    function renderProtected(entry) {
        const format = str(entry.protected_format);
        el.protectedNote.hidden = format === '';
        writeText(el.protectedText, format);
        renderFixed();
    }

    // The fixed text the editor starts from: the saved replacement, else what the server ships.
    const fixedSaved = () => (typeof view?.fixed?.addition === 'string' ? normalize(view.fixed.addition) : str(view?.entry?.fixed_text));
    const fixedWritable = () => Boolean(view?.fixed?.writable) && str(view.entry.fixed_text) !== '';

    const FIXED_STATE = {
        shipped: () => 'Default: the fixed instructions CHIM ships are used.',
        active: (o) => `Edited (revision ${o.revision}): used instead of the default for every NPC on this server.`,
        stale: () => 'Inactive: saved for an earlier default, so the default is used. Review it and save again to use it.',
        invalid: () => 'Inactive: the stored text no longer passes the checks, so the default is used. Edit it and save again to use it.',
    };

    /* Keeps the fixed-instructions editor in step with the snapshot; a kept draft returns, with a note if the server moved on. */
    function renderFixed() {
        const writable = fixedWritable();
        el.fixedEditor.hidden = !writable;
        el.protectedText.hidden = writable;
        el.fixedConfirm.hidden = true;
        if (!writable) return;
        el.protectedNote.hidden = false;
        const fixed = view.fixed;
        const kept = fixedDrafts.get(view.id);
        el.fixedDraft.value = kept ? kept.text : fixedSaved();
        el.fixedStatus.textContent = kept && kept.etag !== fixed.etag
            ? 'The fixed instructions changed on the server since this draft. Your draft is kept; discard it to see the saved text, or save it to replace that.'
            : FIXED_STATE[fixed.state]?.(fixed) ?? '';
        const names = fixed.limits.placeholders.filter((name) => name !== 'wording');
        el.fixedHelp.textContent = (fixed.limits.placeholders.includes('wording') ? `${placeholder('wording')} marks where the prompt wording goes; keep it once. ` : '')
            + (names.length ? `Variables: ${names.map(placeholder).join(', ')}` : 'No variables.');
        refreshFixed();
    }

    /* Returns an error message for a fixed-instructions draft, or '' when the server should accept it. */
    function fixedError(text, limits) {
        const trimmed = normalize(text).trim();
        if (trimmed === '') return 'Fixed instructions can’t be empty. Use Clear to go back to the default.';
        if (limits.placeholders.includes('wording') && trimmed.split(placeholder('wording')).length !== 2) {
            return `Keep ${placeholder('wording')} exactly once, where the prompt wording goes.`;
        }
        return draftError(text, limits, 'fixed instructions');
    }

    /* Redraws the fixed editor's buttons and error, and keeps its draft across switching prompts. */
    function refreshFixed() {
        if (!fixedWritable()) return;
        const fixed = view.fixed;
        const dirty = el.fixedDraft.value !== fixedSaved();
        const error = dirty || ['stale', 'invalid'].includes(fixed.state) ? fixedError(el.fixedDraft.value, fixed.limits) : '';
        el.fixedError.textContent = error;
        el.fixedError.hidden = error === '';
        el.fixedDraft.setAttribute('aria-invalid', String(error !== ''));
        el.fixedDraft.readOnly = Boolean(view.fixedBusy);
        el.fixedSave.disabled = Boolean(view.fixedBusy) || error !== '' || (!dirty && !['stale', 'invalid'].includes(fixed.state));
        el.fixedDiscard.hidden = !dirty;
        el.fixedDiscard.disabled = Boolean(view.fixedBusy);
        el.fixedReset.hidden = fixed.addition == null || !el.fixedConfirm.hidden;
        el.fixedReset.disabled = Boolean(view.fixedBusy);
        const had = fixedDrafts.has(view.id);
        // A draft keeps the server state it was written against, so a later snapshot can say it moved on.
        if (dirty) fixedDrafts.set(view.id, { text: el.fixedDraft.value, etag: fixedDrafts.get(view.id)?.etag ?? fixed.etag });
        else fixedDrafts.delete(view.id);
        if (had !== fixedDrafts.has(view.id)) render();
    }

    /* Takes the fixed-instructions state from a snapshot or write answer. */
    function setFixed(fixed) {
        view.fixed = fixed && typeof fixed === 'object' ? { ...fixed, limits: limitsOf(fixed.limits) } : null;
        if (view.fixed) fixedStates.set(view.id, view.fixed);
        renderFixed();
        render();
    }

    /* Saves the fixed-instructions draft or clears back to the default, never retrying by itself. */
    async function writeFixed(kindName) {
        const current = view;
        const id = view.id;
        const fixed = view.fixed;
        const text = normalize(el.fixedDraft.value).trim();
        if (kindName === 'save') {
            const error = fixedError(el.fixedDraft.value, fixed.limits);
            if (error) { refreshFixed(); el.fixedDraft.focus(); announce(error); return; }
        }
        view.fixedBusy = true;
        refreshFixed();
        el.fixedStatus.textContent = kindName === 'save' ? 'Saving…' : 'Clearing…';
        const result = await call(`/${encodeURIComponent(id)}/fixed`, kindName === 'save'
            ? { method: 'PUT', etag: fixed.etag, body: { addition: text } }
            : { method: 'DELETE', etag: fixed.etag });
        if (view !== current) {
            if (result.ok && result.data?.fixed) {
                fixedDrafts.delete(id);
                fixedStates.set(id, result.data.fixed);
            }
            render();
            return;
        }
        view.fixedBusy = false;
        if (result.ok && result.data?.fixed) {
            fixedDrafts.delete(id);
            setFixed(result.data.fixed);
            announce(kindName === 'save'
                ? `Fixed instructions saved as revision ${view.fixed.revision}.`
                : 'Cleared; the default fixed instructions are used. The edit is kept as the previous value.');
            el.fixedDraft.focus();
            return;
        }
        if (result.status === 412) {
            // Someone else changed it: take the server state and keep the draft for comparison.
            const fresh = await call(`/${encodeURIComponent(id)}`);
            if (view !== current) return;
            if (fresh.ok && fresh.data?.fixed) setFixed(fresh.data.fixed);
            else renderFixed();
            announce('The fixed instructions changed on the server. Your draft is kept. Review it, then save again.');
            return;
        }
        const message = result.uncertain
            ? 'The server did not confirm the change. Reload the page to see the saved state before trying again.'
            : `${str(result.data?.error) || `The server refused the change (HTTP ${result.status}).`} Nothing was changed.`;
        renderFixed();
        el.fixedError.textContent = message;
        el.fixedError.hidden = false;
        el.fixedDraft.focus();
        announce(message);
    }

    /* Shows a snapshot from the server; mode says why it was loaded (open, conflict, uncertain, saved or superseded). */
    function applySnapshot(data, mode) {
        const override = { ...data.override, limits: limitsOf(data.override.limits) };
        const before = view.override;
        view.override = override;
        view.access = data.access;
        view.fixed = data.fixed && typeof data.fixed === 'object' ? { ...data.fixed, limits: limitsOf(data.fixed.limits) } : null;
        if (view.fixed) fixedStates.set(view.id, view.fixed);
        el.note.hidden = true;
        el.additionStatus.textContent = '';
        states.set(view.id, override);
        const template = data.template && typeof data.template === 'object' ? data.template : null;
        const index = catalog.templates.findIndex((entry) => entry.id === view.id);
        if (template && template.digest !== view.entry.digest) {
            // The server now ships other text: show and preview that, never the copy in the page.
            view.entry = { ...view.entry, ...template };
            catalog.templates[index] = view.entry;
            showEntry(view.entry);
            el.sourceChanged.hidden = false;
        } else if (template) {
            // The snapshot is the authority on how the wording is used and what CHIM protects.
            const fields = Object.fromEntries(['wording_mode', 'protected_format', 'fixed_text'].filter((key) => key in template).map((key) => [key, template[key]]));
            if (Object.keys(fields).length) {
                view.entry = { ...view.entry, ...fields };
                catalog.templates[index] = view.entry;
            }
        }
        renderProtected(view.entry);
        render();

        if (!override.writable) {
            showEditor(false);
            showNote(lockedReason(data.access, override), false);
            renderPreview();
            return;
        }
        const append = modeOf(view.entry) === 'append';
        renderEditorCopy(override);
        showEditor(true);
        el.additionStatus.textContent = STATE_TEXT[append ? 'append' : 'replace'][override.state]?.(override) ?? '';

        const kept = drafts.get(view.id);
        const intended = view.intended;
        const revisionBefore = view.revisionBefore ?? before?.revision;
        view.intended = undefined;
        view.revisionBefore = undefined;
        if (mode === 'uncertain') unconfirmed.delete(view.id);
        if (mode === 'uncertain' && override.revision === revisionBefore) {
            // The server is where it was: nothing was written, so the draft simply stays.
            view.uncertain = false;
            announce('The change was not saved. Your draft is kept; save again when ready.');
        } else if (mode === 'uncertain' && intended !== undefined && (override.addition ?? null) === intended) {
            view.uncertain = false;
            drafts.delete(view.id);
            el.draft.value = saved();
            announce('The change was saved after all.');
        } else if (mode !== 'saved' && (mode !== 'open' || (kept && kept.etag !== override.etag))) {
            // A 412, a superseded write, an unconfirmed one, or a kept draft written against another state.
            view.uncertain = false;
            view.conflict = true;
            view.reviewed = false;
            view.base = kept ?? before ?? {};
        }
        el.uncertain.hidden = !view.uncertain;

        if (view.conflict && !view.reviewed) {
            el.conflict.hidden = false;
            el.conflictTitle.textContent = mode === 'superseded'
                ? 'Your change was saved, then replaced by a later change on the server.' : CONFLICT_TITLE;
            el.conflictText.textContent = view.base.revision === override.revision
                ? 'The default wording changed since your draft was written. Compare it with your draft below, then choose.'
                : override.addition == null
                ? `The server now holds revision ${override.revision} with ${append ? 'no addition' : 'no custom prompt (the default is used)'}. Compare, then choose.`
                : `The server now holds revision ${override.revision}, shown here. Compare it with your draft below, then choose.`;
            el.conflictSaved.textContent = override.addition == null
                ? (append ? '(no addition: default wording only)' : '(no custom prompt: the default is used)') : saved();
            el.draft.value = kept?.text ?? el.draft.value;
            el.conflict.focus();
            announce(mode === 'superseded'
                ? `Your change was saved as revision ${data.written}, then replaced by revision ${override.revision}. Your draft is kept. Compare both, then choose.`
                : `This ${append ? 'addition' : 'custom prompt'} changed on the server. Your draft is kept. Compare both, then choose.`);
        } else {
            el.conflict.hidden = true;
            // Reopening keeps a draft from earlier; otherwise the saved wording (or nothing) is offered.
            if (mode === 'open' || mode === 'uncertain' || mode === 'saved') el.draft.value = kept?.text ?? saved();
        }

        el.previous.hidden = override.previous === null || override.previous === undefined;
        el.previousText.textContent = override.previous ?? '';
        refreshEditor();
    }

    const savedTokenValue = (limit) => limit.addition ?? (limit.llama_default ? '' : String(limit.default));
    const validTokenValue = (value) => /^[1-9][0-9]{0,4}$/.test(value) && Number(value) <= 32000;

    /* Render the token control independently of the wording and fixed-instructions editors. */
    function renderTokens({ restore = false } = {}) {
        const limit = view?.tokenLimit;
        el.tokens.hidden = !limit;
        if (!limit) return;
        const saved = savedTokenValue(limit);
        const draft = tokenDrafts.get(view.id);
        if (restore) el.tokenValue.value = draft?.text ?? saved;
        const dirty = el.tokenValue.value !== saved;
        const inactive = ['stale', 'invalid'].includes(limit.state);
        const invalid = (dirty || inactive) && !validTokenValue(el.tokenValue.value);
        const locked = !limit.writable || !limit.etag || view.tokenBusy || view.tokenNeedsRefresh;
        const defaults = limit.llama_default
            ? `Defaults are ${limit.default} for chat completions and ${limit.llama_default} for llama.cpp.`
            : `Default is ${limit.default}.`;
        el.tokenStatus.textContent = `${limit.group}. ${defaults}`
            + (limit.state === 'active' ? ` Using ${saved}.` : inactive ? ' Saved limit inactive. Using defaults.' : '');
        el.tokenValue.placeholder = limit.llama_default ? 'Driver default' : '';
        el.tokenValue.readOnly = Boolean(locked);
        el.tokenValue.setAttribute('aria-invalid', String(invalid));
        el.tokenSave.hidden = !limit.writable;
        el.tokenSave.disabled = Boolean(locked || invalid || (!dirty && !inactive));
        el.tokenDiscard.hidden = !dirty;
        el.tokenDiscard.disabled = Boolean(view.tokenBusy);
        el.tokenReset.hidden = !limit.writable || limit.addition == null;
        el.tokenReset.disabled = Boolean(locked || dirty);
        el.tokenRefresh.hidden = !view.tokenNeedsRefresh;
        el.tokenRefresh.disabled = Boolean(view.tokenBusy);
        el.tokenMessage.textContent = invalid ? 'Enter a whole number from 1 to 32000.'
            : view.tokenMessage || (draft && draft.etag !== limit.etag
                ? 'The saved limit changed. Review the current limit before saving your draft.' : '');
    }

    /* Re-read the saved limit after a conflict or a write without a confirmed response. */
    async function refreshTokens(current, message) {
        const result = await call(`/${encodeURIComponent(current.id)}`);
        if (view !== current) return;
        current.tokenBusy = false;
        current.tokenNeedsRefresh = !result.ok || !result.data?.template;
        current.tokenMessage = current.tokenNeedsRefresh ? 'The saved limit could not be checked. Try again.' : message;
        if (!current.tokenNeedsRefresh) current.tokenLimit = result.data.token_limit;
        const draft = tokenDrafts.get(current.id);
        if (draft && current.tokenLimit && draft.text === savedTokenValue(current.tokenLimit) && !current.tokenNeedsRefresh) {
            tokenDrafts.delete(current.id);
        }
        renderTokens({ restore: true });
        render();
    }

    /* Save or reset with the revision shown to the user. A conflict never repeats the write. */
    async function writeTokens(reset = false) {
        if (!view?.tokenLimit || (reset ? el.tokenReset.disabled : el.tokenSave.disabled)) return;
        const current = view;
        const limit = current.tokenLimit;
        current.tokenBusy = true;
        current.tokenMessage = reset ? 'Resetting…' : 'Saving…';
        renderTokens();
        const result = await call(`/${encodeURIComponent(current.id)}/tokens`, reset
            ? { method: 'DELETE', etag: limit.etag }
            : { method: 'PUT', etag: limit.etag, body: { addition: el.tokenValue.value } });
        if (view !== current) return;
        if (result.ok && result.data?.token_limit) {
            tokenDrafts.delete(current.id);
            current.tokenLimit = result.data.token_limit;
            current.tokenMessage = reset ? 'Default output token limit restored.' : 'Output token limit saved.';
        } else if (result.status === 412 || result.uncertain || result.ok) {
            await refreshTokens(current, result.status === 412
                ? 'The saved limit changed. Review the current limit before trying again.'
                : 'The saved limit was checked again. Review the current limit before trying again.');
            if (view === current && !el.tokens.hidden) {
                (current.tokenNeedsRefresh ? el.tokenRefresh : el.tokenValue).focus();
            }
            return;
        } else {
            current.tokenMessage = str(result.data?.error) || `Could not change the output token limit (HTTP ${result.status}).`;
        }
        current.tokenBusy = false;
        renderTokens({ restore: true });
        render();
        el.tokenValue.focus();
    }

    /* Fetches one template's snapshot; failure keeps inspection and offers a retry. */
    async function loadDetail(mode) {
        const token = ++loadToken;
        const id = view.id;
        if (mode === 'open') {
            showEditor(false);
            showNote('Checking whether this prompt can be changed from here…', false);
        }
        const result = await call(`/${encodeURIComponent(id)}`);
        if (token !== loadToken || view?.id !== id) return;
        if (!result.ok || !result.data?.template || !result.data.access) {
            el.additionStatus.textContent = '';
            showNote(view.uncertain && !view.override
                ? 'The last change was not confirmed, and the saved state could not be checked. Check again before editing.'
                : 'The saved wording could not be checked. The default wording is still shown.', true);
            if (mode === 'uncertain') el.uncertain.hidden = false;
            if (view.override) refreshEditor();
            return;
        }
        if (view.tokenLimit === undefined) {
            view.tokenLimit = result.data.token_limit;
            renderTokens({ restore: true });
        }
        applySnapshot(result.data, mode);
    }

    /* Saves the draft or clears back to the default, never retrying by itself. */
    async function write(kindName) {
        if (view?.setting) { if (kindName === 'save') await writeSetting(); return; }
        const current = view;
        const id = view.id;
        const override = view.override;
        const text = normalize(el.draft.value).trim();
        const intended = kindName === 'save' ? text : null;
        if (kindName === 'save') {
            const error = draftError(el.draft.value, override.limits);
            if (error) { refreshEditor(); el.draft.focus(); announce(error); return; }
        }
        view.busy = true;
        view.intended = intended;
        refreshEditor();
        // The pressed button is now disabled; keep focus in the detail pane on the read-only draft.
        if (document.activeElement?.disabled || !el.detail.contains(document.activeElement)) el.draft.focus();
        el.additionStatus.textContent = kindName === 'save' ? 'Saving…' : 'Clearing…';
        const result = await call(`/${encodeURIComponent(id)}/override`, kindName === 'save'
            ? { method: 'PUT', etag: override.etag, body: { addition: text } }
            : { method: 'DELETE', etag: override.etag });
        // A later write may already have replaced this one; the answer then shows that write.
        const superseded = result.ok && result.data?.override && result.data.written !== undefined
            && result.data.written !== result.data.override.revision;
        if (view !== current) {
            // The selection moved on. A confirmed write updates the list; an unconfirmed one is checked on the next open.
            if (result.uncertain) unconfirmed.set(id, { revision: override.revision, intended });
            if (result.ok && result.data?.override) {
                if (!superseded) drafts.delete(id);
                states.set(id, result.data.override);
            }
            render();
            return;
        }
        view.busy = false;

        if (superseded) {
            applySnapshot(result.data, 'superseded');
            return;
        }
        if (result.ok && result.data?.override) {
            view.conflict = false;
            view.reviewed = false;
            drafts.delete(id);
            el.draft.value = baseline(result.data.override, view.entry);
            applySnapshot(result.data, 'saved');
            const append = modeOf(view.entry) === 'append';
            announce(kindName === 'save'
                ? `${append ? 'Addition' : 'Custom prompt'} saved as revision ${result.data.override.revision}.`
                : `Cleared; the default wording is used. The old ${append ? 'addition' : 'custom prompt'} is kept as the previous wording.`);
            el.draft.focus();
            return;
        }
        if (result.status === 412) {
            el.additionStatus.textContent = '';
            await loadDetail('conflict');
            return;
        }
        if (result.uncertain) {
            view.uncertain = true;
            el.uncertain.hidden = false;
            el.additionStatus.textContent = '';
            refreshEditor();
            el.uncertain.focus();
            announce('The server did not confirm the change. Reload the saved state before trying again.');
            return;
        }
        // A definite refusal: nothing changed on the server.
        view.intended = undefined;
        el.additionStatus.textContent = '';
        const message = str(result.data?.error) || `The server refused the change (HTTP ${result.status}).`;
        if (result.status === 422) {
            refreshEditor();
            el.draftError.textContent = message;
            el.draftError.hidden = false;
            el.draft.setAttribute('aria-invalid', 'true');
            el.draft.focus();
        } else {
            showNote(`${message} Nothing was changed.`, false);
            refreshEditor();
            el.draft.focus();
        }
        announce(`${message} Nothing was changed.`);
    }

    /* Clear is hidden while its question is open, and when nothing is saved to clear. */
    function syncReset() {
        const hide = Boolean(view?.confirming) || view?.override?.addition == null;
        if (hide && document.activeElement === el.reset) el.draft.focus();
        el.reset.hidden = hide;
    }

    /* Asks in the action bar before clearing the saved wording. */
    function askReset() {
        view.confirming = 'reset';
        el.confirm.hidden = false;
        const append = modeOf(view.entry) === 'append';
        const blankEdit = isDirty() && draftBlank();
        el.confirmQuestion.textContent = `Clear the ${append ? 'addition' : 'custom prompt'} for ${view.entry.label} and use the default? It is kept as the previous wording.${blankEdit ? ' The empty draft is not saved.' : ''}`;
        el.confirmYes.textContent = 'Clear and use default';
        el.discard.hidden = true;
        el.confirmNo.focus();
        syncReset();
    }

    function closeAsk(target = el.reset) {
        if (view) view.confirming = null;
        el.confirm.hidden = true;
        if (view?.override) refreshEditor();
        (target.hidden || target.disabled ? el.draft : target).focus();
    }

    /* ---- Preview ---- */

    /* Replaces every {{variable}} with a synthetic sample value; escape is applied to each value when given. */
    const fillSamples = (text, escape = (value) => value) => text.replace(TOKEN, (match, name) => escape(sampleValue(name)));

    /* A local preview with sample values of what the prompt receives: in replace mode the wording itself, in append
       mode the first_meeting section of an ordinary turn with the default text and the addition. No game data. */
    function renderPreview() {
        if (!view || role(view.entry) !== 'editor') return;
        const entry = view.entry;
        const o = view.override;
        const append = modeOf(entry) === 'append';
        const draftOk = o?.writable && isDirty() && draftError(el.draft.value, o.limits) === '';
        const showAddition = append || (legacy() && !draftOk);
        const draftNote = isDirty() ? (draftBlank() ? '; the empty draft is not shown' : '; the draft has an error, so it is not shown') : '';
        el.previewHelp.textContent = showAddition
            ? 'An ordinary conversation turn, written as the XML section of the system message with the addition escaped as the server escapes it. Rechat and observation turns use the default alone. Sample names are synthetic; no game data is read.'
            : 'Before CHIM adds any protected format or live game data. Sample names are synthetic; no game data is read.';
        let content;
        let tag;
        if (showAddition) {
            const fill = (text) => fillSamples(text, xmlEscape);
            const shipped = fill(defaultText(entry));
            let block = '';
            if (draftOk) {
                block = fill(`${o.label}\n${xmlEscape(normalize(el.draft.value).trim())}`);
                tag = 'Showing your unsaved draft (approximate until saved).';
            } else if (o?.effective_block && typeof o.addition === 'string') {
                block = fill(o.effective_block);
                tag = `Showing the saved addition, revision ${o.revision}${draftNote}.`;
            } else {
                tag = `Showing the default wording alone${draftNote}.`;
            }
            const section = block ? `${shipped}\n\n${block}` : shipped;
            content = section.trim() === '' ? '' : `<${ADDITION_SECTION}>\n${section}\n</${ADDITION_SECTION}>`;
        } else {
            let text;
            if (draftOk) {
                text = normalize(el.draft.value).trim();
                tag = 'Showing your unsaved draft.';
            } else if (o?.writable && o.state === 'active' && typeof o.addition === 'string') {
                text = saved();
                tag = `Showing the saved custom prompt, revision ${o.revision}${draftNote}.`;
            } else {
                text = defaultText(entry);
                tag = `Showing the default prompt${draftNote}.`;
            }
            content = fillSamples(text);
        }
        if (content.trim() === '') {
            el.effective.textContent = kind(entry) === 'static'
                ? 'Nothing to preview: the default wording is empty.' : 'Nothing to preview: the default wording cannot be read.';
            el.effective.classList.add('pm-empty-text');
        } else {
            writeText(el.effective, content);
        }
        el.effectiveTag.textContent = tag;
    }

    /* ---- Setting-owned prompts ---- */

    function hasSettingDraft(id) { return [...settingDrafts.keys()].some((key) => key.startsWith(`${id}@`)); }
    const validId = (value) => (Number.isSafeInteger(value) && value > 0 && value <= 2147483647 ? value : null);
    const profileIdOf = (id) => (id === 'global' ? null : Number(id.slice('profile-'.length)));
    const sameSaved = (a, b) => Boolean(a && b) && a.present === b.present && (!a.present || a.value === b.value)
        && (a.revision ?? null) === (b.revision ?? null);

    /* The scope as {id, profileId, label, name}; a profile not (yet) listed is named by its number. */
    function scopeOf(id) {
        const profileId = profileIdOf(id);
        if (profileId === null) return { id, profileId, label: 'Global', name: 'Global' };
        if (profileId === scopes.defaultsId) return { id, profileId, label: 'Kept NPC exception', name: 'the kept NPC exception' };
        const listed = scopes.profiles.find((item) => item.id === profileId);
        const name = listed?.label ? listed.label : listed ? 'Unnamed profile' : 'The selected profile';
        return { id, profileId, label: `Profile: ${name}`, name };
    }

    /* One edit API request with the settings page's headers; a write that cannot be confirmed reports uncertain. */
    async function editCall(path, { method = 'GET', body } = {}) {
        const controller = new AbortController();
        const timer = window.setTimeout(() => controller.abort(), WRITE_TIMEOUT_MS);
        try {
            const response = await fetch(editApi + path, {
                method, cache: 'no-store', credentials: 'same-origin', signal: controller.signal,
                headers: { Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': 'application/json' }) },
                ...(body === undefined ? {} : { body: JSON.stringify(body) }),
            });
            const data = await response.json().catch(() => null);
            const uncertain = response.status >= 500 || (response.ok && !data);
            return { status: response.status, ok: response.ok && !uncertain, uncertain, data };
        } catch (error) {
            return { status: 0, ok: false, uncertain: true, data: null };
        } finally {
            window.clearTimeout(timer);
        }
    }

    /* Reads the Global state of the settings for the list, and every named profile (NPC Defaults excepted). */
    async function loadScopes() {
        if (!editApi || scopes.status === 'loading') return;
        if (!catalog.templates.some((entry) => role(entry) === 'setting')) return;
        scopes.status = 'loading';
        renderScopes();
        const config = await editCall('/config');
        let ok = config.ok && Array.isArray(config.data?.items);
        const profiles = [];
        if (ok) {
            scopes.defaultsId = validId(config.data.npc_defaults_profile_id);
            // A kept wording is offered as its own scope so it can be reviewed or cleared; nothing else lists the record.
            scopes.defaultsKeys = null;
            if (scopes.defaultsId !== null) {
                const kept = await editCall(`/profile/${scopes.defaultsId}/settings`);
                if (kept.ok && Array.isArray(kept.data?.settings)) {
                    scopes.defaultsKeys = new Set(kept.data.settings.filter((entry) => entry?.override?.present).map((entry) => entry.key));
                }
            }
            config.data.items.forEach((item) => {
                if (SETTING_KEYS.has(item?.key)) settingStates.set(item.key, item.source === 'global' ? 'active' : 'shipped');
            });
            // Pages of 50, as on the Profiles page; a page that fails or changes shape makes the list a failed read.
            for (let offset = 0; offset < 5000; offset += 50) {
                const page = await editCall(`/profile?${new URLSearchParams({ limit: '50', offset: String(offset), order: 'id', q: '' })}`);
                if (!page.ok || !Array.isArray(page.data?.items) || !Number.isSafeInteger(page.data.total)) { ok = false; break; }
                page.data.items.forEach((item) => {
                    const id = validId(item?.id);
                    if (id !== null && id !== scopes.defaultsId && !profiles.some((known) => known.id === id)) {
                        profiles.push({ id, label: typeof item.label === 'string' ? item.label.trim() : '' });
                    }
                });
                if (page.data.items.length === 0 || offset + 50 >= page.data.total) break;
            }
        }
        scopes.status = ok ? 'ready' : 'failed';
        if (ok) scopes.profiles = profiles;
        if (view?.setting) view.setting.scope = scopeOf(view.setting.scope.id);
        render();
        renderScopes();
    }

    /* Fills Applies to: Global, then each named profile; another scope with an unsaved draft says so. */
    function renderScopes() {
        const s = view?.setting;
        el.scopeRow.hidden = !s;
        if (!s) return;
        const kept = scopes.defaultsId !== null && (scopes.defaultsKeys === null || scopes.defaultsKeys.has(view.entry.setting_key));
        const ids = ['global', ...(kept ? [`profile-${scopes.defaultsId}`] : []),
            ...scopes.profiles.map((item) => `profile-${item.id}`)];
        if (!ids.includes(s.scope.id)) ids.push(s.scope.id);
        el.scope.replaceChildren(...ids.map((id) => {
            const option = document.createElement('option');
            option.value = id;
            option.textContent = scopeOf(id).label + (id !== s.scope.id && settingDrafts.has(`${view.id}@${id}`) ? ' · unsaved' : '');
            option.selected = id === s.scope.id;
            return option;
        }));
        el.scope.disabled = Boolean(s.busy || s.uncertain);
        el.scopeRetry.hidden = scopes.status !== 'failed';
        const blank = view.entry.setting_blank === 'omit' ? 'leaves the guidance out' : 'uses the default prompt';
        let help = s.scope.profileId === null
            ? 'Used for NPCs whose assigned profile sets no wording of its own.'
                + (kept ? ' A kept NPC exception is still saved and applies first; choose it in Applies to to review or clear it.' : '')
            : s.scope.profileId === scopes.defaultsId
                ? `Kept from an earlier version: used instead of Global when the assigned profile sets no wording. Inherit, then Save, to use Global. Blank ${blank}.`
                : `Used for NPCs assigned to ${s.scope.name}, instead of the wording they would inherit. Blank ${blank}.`;
        if (scopes.status === 'loading') help += ' Listing profiles…';
        else if (scopes.status === 'failed') help += ' Named profiles could not be listed.';
        else if (scopes.status === 'ready' && scopes.profiles.length === 0) help += ' There are no named profiles yet.';
        el.scopeHelp.textContent = help;
    }

    /* Reads one setting at one scope: {saved, inherited, def}, or {error, status, message}. */
    async function readSetting(key, scope) {
        const configItem = (result) => {
            const items = result.ok && Array.isArray(result.data?.items) ? result.data.items.filter((candidate) => candidate?.key === key) : [];
            return items.length === 1 && Object.hasOwn(items[0], 'value') && ['global', 'default'].includes(items[0].source) ? items[0] : null;
        };
        const failed = (result) => ({ error: true, status: result?.status ?? 0, message: typeof result?.data?.error === 'string' ? result.data.error : '' });
        if (scope.profileId === null) {
            const config = await editCall('/config');
            const item = configItem(config);
            if (!item) return failed(config);
            return { saved: { present: item.source === 'global', value: item.value, valid: typeof item.value === 'string' },
                inherited: { value: item.default, source: 'default' }, def: item.default };
        }
        const [config, read] = await Promise.all([editCall('/config'), editCall(`/profile/${scope.profileId}/settings`)]);
        const item = configItem(config);
        if (!item) return failed(config);
        const defaultsId = validId(config.data.npc_defaults_profile_id);
        const matches = read.ok && Array.isArray(read.data?.settings) ? read.data.settings.filter((entry) => entry?.key === key) : [];
        const own = matches.length === 1 ? matches[0].override : null;
        if (!own || typeof own.present !== 'boolean' || typeof own.revision !== 'string' || !Object.hasOwn(own, 'value')) return failed(read.ok ? null : read);
        // What a profile without its own value inherits: NPC Defaults when it sets one, else Global or the default.
        let inherited = { value: item.value, source: item.source };
        if (defaultsId !== null && defaultsId !== scope.profileId) {
            const defaults = await editCall(`/profile/${defaultsId}/settings`);
            const set = defaults.ok && Array.isArray(defaults.data?.settings) ? defaults.data.settings.find((entry) => entry?.key === key)?.override : null;
            if (!defaults.ok) inherited = null;
            else if (set?.present && set.valid !== false && typeof set.value === 'string') inherited = { value: set.value, source: 'npc_defaults' };
        }
        return { saved: { present: own.present, value: own.value, revision: own.revision, valid: own.valid !== false && (!own.present || typeof own.value === 'string') },
            inherited, def: item.default };
    }

    const sourceName = (inherited) => (inherited === null ? 'the next level (it could not be read)'
        : { npc_defaults: 'the kept NPC exception', global: 'Global', default: 'the default prompt' }[inherited.source] ?? 'the next level');

    /* The draft in the editor: inherit (no value at this level) or this level's own text. */
    const stagedSetting = () => (el.inherit.checked ? { present: false } : { present: true, value: normalize(el.draft.value) });
    function settingDirty() {
        const s = view?.setting;
        if (!s?.saved) return false;
        const staged = stagedSetting();
        return staged.present !== s.saved.present || (staged.present && staged.value !== s.saved.value);
    }

    /* What a saved or staged state means for this scope, in a few words. */
    function settingMeaning(state) {
        const s = view.setting;
        if (!state.present) return s.scope.profileId === null ? 'the default prompt is used' : `inherits ${sourceName(s.inherited)}`;
        if (normalize(String(state.value ?? '')).trim() === '') {
            return view.entry.setting_blank === 'omit' ? 'blank, so the guidance is left out' : 'blank, so the default prompt is used';
        }
        return s.scope.profileId === null ? 'this wording is used' : 'this profile’s own wording is used';
    }

    function settingError(state) {
        if (!state.present) return '';
        if (/[\u0000-\u0008\u000B-\u001F\u007F-\u009F]/.test(state.value)) return 'Remove the control character; only tabs and line breaks are allowed.';
        if ([...state.value].length > SETTING_CHARACTERS) return `Shorten the wording to ${SETTING_CHARACTERS.toLocaleString()} characters.`;
        return '';
    }

    /* Keeps the draft for this prompt and scope in memory, with the saved state it was written on. */
    function rememberSettingDraft() {
        const s = view?.setting;
        if (!s?.saved) return;
        const key = `${view.id}@${s.scope.id}`;
        const had = settingDrafts.has(key);
        if (settingDirty()) {
            settingDrafts.set(key, { inherit: el.inherit.checked, text: el.draft.value, aside: s.aside, basis: s.conflict && !s.reviewed ? s.basis : s.saved });
        } else {
            settingDrafts.delete(key);
        }
        if (had !== settingDrafts.has(key)) { render(); renderScopes(); }
    }

    /* The wording this scope would use without its own value, or null when it could not be read. */
    function settingInheritedText() {
        const s = view.setting;
        const inherited = s.scope.profileId === null ? { value: s.def } : s.inherited;
        return inherited && typeof inherited.value === 'string' ? normalize(inherited.value) : null;
    }

    const focusSettingField = () => (el.draft.disabled ? el.inherit : el.draft).focus();

    /* Redraws status, inheritance, buttons, counter, error and preview for the staged setting. */
    function refreshSetting() {
        const s = view.setting;
        const ready = Boolean(s.saved);
        const staged = stagedSetting();
        const dirty = settingDirty();
        const error = dirty ? settingError(staged) : '';
        const reviewPending = s.conflict && !s.reviewed;
        const lockedNow = !ready || s.busy || s.uncertain;
        el.inheritLabel.textContent = s.scope.profileId === null ? 'Use the default prompt' : `Use the inherited prompt (${sourceName(s.inherited)})`;
        el.inherit.disabled = lockedNow;
        el.draft.disabled = el.inherit.checked;
        el.draft.readOnly = lockedNow;
        if (ready && !s.busy) {
            el.additionStatus.textContent = `Saved for ${s.scope.name}: ${settingMeaning(s.saved)}.`
                + (s.saved.valid ? '' : ' The saved value is not valid text; saving replaces it.')
                + (dirty ? ` Unsaved: ${settingMeaning(staged)} after Save.` : '');
        }
        const characters = [...normalize(el.draft.value)].length;
        el.draftCount.textContent = el.inherit.checked ? '' : `${characters.toLocaleString()} / ${SETTING_CHARACTERS.toLocaleString()} characters`;
        el.draftError.textContent = error;
        el.draftError.hidden = error === '';
        el.draft.setAttribute('aria-invalid', String(error !== ''));
        el.save.textContent = staged.present ? 'Save custom prompt' : (s.scope.profileId === null ? 'Save: use default' : 'Save: inherit');
        el.save.disabled = lockedNow || reviewPending || (!dirty && s.saved.valid) || error !== '';
        if (!dirty && document.activeElement === el.discard) focusSettingField();
        el.discard.hidden = !dirty;
        el.discard.disabled = lockedNow;
        const inheritedText = ready ? settingInheritedText() : null;
        el.useDefault.textContent = s.scope.profileId === null ? 'Copy Default Prompt' : 'Copy Inherited Prompt';
        el.useDefault.hidden = el.inherit.checked || inheritedText === null || inheritedText.trim() === '';
        el.useDefault.disabled = el.draft.readOnly || el.draft.value === inheritedText;
        rememberSettingDraft();
        renderSettingPreview();
    }

    /* The read-only pane: the default prompt for Global, the inherited prompt (and where it comes from) for a profile. */
    function renderSettingSource() {
        const s = view.setting;
        const global = s.scope.profileId === null;
        el.sourceLabel.textContent = global ? 'Default prompt' : 'Inherited prompt';
        el.sourceNote.hidden = global || !s.saved;
        el.sourceNote.textContent = global ? '' : `From ${sourceName(s.inherited)}. Used while this profile has no wording of its own.`;
        const text = s.saved ? settingInheritedText() : null;
        el.sourceMissing.hidden = true;
        el.source.hidden = false;
        if (text === null) {
            el.source.textContent = s.saved ? 'The inherited wording could not be read.' : 'Reading…';
            el.source.classList.add('pm-empty-text');
        } else if (text.trim() === '') {
            el.source.textContent = view.entry.setting_blank === 'omit' ? 'Empty: no guidance is added.' : 'Empty: the default prompt is used.';
            el.source.classList.add('pm-empty-text');
        } else {
            writeText(el.source, text, SETTING_TOKEN);
        }
    }

    /* A local preview with sample names of the wording this scope uses: the valid draft, or what is saved. */
    function renderSettingPreview() {
        const s = view.setting;
        if (!s.saved) return;
        const staged = stagedSetting();
        const useDraft = settingDirty() && settingError(staged) === '';
        const state = useDraft ? staged : s.saved;
        let text = state.present ? normalize(String(state.value ?? '')) : settingInheritedText();
        if (text !== null && text.trim() === '' && view.entry.setting_blank !== 'omit') text = normalize(String(s.def ?? ''));
        el.effectiveTag.textContent = useDraft ? 'Showing your unsaved draft.' : `Showing what ${s.scope.name} uses now.`;
        el.previewHelp.textContent = 'Sample names are synthetic; no game data is read. CHIM adds its own fixed instructions and live context around this wording.';
        if (text === null || text.trim() === '') {
            el.effective.textContent = text === null ? 'Nothing to preview: the inherited wording could not be read.'
                : 'Nothing to preview: blank guidance leaves this section out.';
            el.effective.classList.add('pm-empty-text');
            return;
        }
        writeText(el.effective, text.trim().replace(SETTING_TOKEN, (token) => SETTING_SAMPLE[token]));
    }

    /* Puts a state into the editor controls; aside is the text set aside while inheriting. */
    function setSettingControls(state, aside = '') {
        const text = state.present ? normalize(String(state.value ?? '')) : '';
        el.inherit.checked = !state.present;
        view.setting.aside = state.present ? text : aside;
        el.draft.value = text;
    }

    function restoreSettingDraft(kept) {
        el.inherit.checked = kept.inherit;
        el.draft.value = kept.text;
        view.setting.aside = kept.aside ?? '';
    }

    /* Shows the variables and copy of a setting-owned prompt's editor. */
    function renderSettingCopy() {
        const vars = Array.isArray(view.entry.setting_variables) ? view.entry.setting_variables.filter((name) => typeof name === 'string') : [];
        el.draftLabel.textContent = 'Custom prompt';
        el.draftHelp.textContent = vars.length ? `Variables: ${vars.join(', ')}` : 'This wording takes no variables.';
    }

    /* Reads the chosen scope; mode is open, conflict or uncertain (after a write the page could not confirm). */
    async function loadSetting(mode) {
        const token = ++loadToken;
        const s = view.setting;
        const id = view.id;
        const scope = s.scope;
        if (mode === 'open') {
            showEditor(false);
            showNote(editApi ? `Reading the saved wording for ${scope.name}…` : 'This wording cannot be changed from this page.', false);
            if (!editApi) return;
        }
        const result = await readSetting(view.entry.setting_key, scope);
        if (token !== loadToken || view?.id !== id || view.setting !== s) return;
        if (result.error) {
            el.additionStatus.textContent = '';
            showEditor(Boolean(s.saved));
            const message = result.status === 404 ? `${scope.name} was not found. It may have been deleted; choose another scope.`
                : result.status === 401 || result.status === 403 ? `${result.message || 'This request may not read settings.'} Nothing was changed.`
                : `The saved wording for ${scope.name} could not be read${result.message ? `: ${result.message}` : ''}.`;
            showNote(s.uncertain ? `The last change was not confirmed. ${message}` : message, result.status !== 404);
            if (mode === 'uncertain') el.uncertain.hidden = false;
            if (s.saved) refreshSetting();
            return;
        }
        applySetting(result, mode);
    }

    /* Shows a read: the draft stays when it was written on this state; otherwise the conflict box compares both. */
    function applySetting(read, mode) {
        const s = view.setting;
        const before = s.saved;
        const key = `${view.id}@${s.scope.id}`;
        const kept = settingDrafts.get(key);
        Object.assign(s, { saved: read.saved, inherited: read.inherited, def: read.def });
        if (s.scope.profileId === null) settingStates.set(view.entry.setting_key, read.saved.present ? 'active' : 'shipped');
        el.note.hidden = true;
        showEditor(true);
        renderSettingCopy();
        renderSettingSource();
        const intended = s.intended;
        s.intended = undefined;
        if (mode === 'uncertain') {
            s.uncertain = false;
            const basis = s.basis ?? before;
            if (intended && read.saved.present === intended.present && (!intended.present || read.saved.value === intended.value)) {
                settingDrafts.delete(key);
                s.conflict = false;
                setSettingControls(read.saved, s.aside);
                announce('The change was saved after all.');
            } else if (basis && sameSaved(basis, read.saved)) {
                announce('The change was not saved. Your draft is kept; save again when ready.');
            } else {
                Object.assign(s, { conflict: true, reviewed: false, basis: basis ?? {} });
            }
        } else if (mode === 'conflict' || (mode === 'open' && kept && !sameSaved(kept.basis, read.saved))) {
            Object.assign(s, { conflict: true, reviewed: false, basis: kept?.basis ?? before ?? {} });
            if (kept) restoreSettingDraft(kept);
        } else if (kept) {
            restoreSettingDraft(kept);
        } else {
            setSettingControls(read.saved);
        }
        el.uncertain.hidden = !s.uncertain;
        if (s.conflict && !s.reviewed) {
            el.conflict.hidden = false;
            el.conflictTitle.textContent = CONFLICT_TITLE;
            el.conflictText.textContent = `${s.scope.name} now holds other wording (${settingMeaning(read.saved)}). Compare it with your draft below, then choose.`;
            el.conflictSaved.textContent = read.saved.present
                ? (normalize(String(read.saved.value ?? '')) || '(blank)') : `(no wording of its own: ${settingMeaning(read.saved)})`;
            el.conflict.focus();
            announce(`The wording for ${s.scope.name} changed on the server. Your draft is kept. Compare both, then choose.`);
        } else {
            el.conflict.hidden = true;
        }
        renderScopes();
        render();
        refreshSetting();
    }

    /* Saves the staged state at this scope, guarded by the saved state it was read with; never retries by itself. */
    async function writeSetting() {
        const current = view;
        const s = view.setting;
        if (!s.saved || s.busy || s.uncertain || (s.conflict && !s.reviewed)) return;
        const staged = stagedSetting();
        const error = settingError(staged);
        if (error) { refreshSetting(); el.draft.focus(); announce(error); return; }
        const key = view.entry.setting_key;
        const scope = s.scope;
        const global = scope.profileId === null;
        const path = global ? `/config/${encodeURIComponent(key)}` : `/profile/${scope.profileId}/settings/${encodeURIComponent(key)}`;
        // The same one-key writes as the Settings rows: Global checks presence and value, a profile its revision.
        const body = { present: staged.present, ...(staged.present ? { value: staged.value } : {}),
            expected: global ? { present: s.saved.present, value: s.saved.value } : s.saved.revision };
        s.busy = true;
        s.intended = staged;
        s.basis = s.saved;
        el.additionStatus.textContent = 'Saving…';
        refreshSetting();
        renderScopes();
        if (document.activeElement?.disabled || !el.detail.contains(document.activeElement)) focusSettingField();
        const result = await editCall(path, { method: 'PATCH', body });
        s.busy = false;
        // Adopt only a complete answer for exactly this setting that matches what was sent.
        let saved = null;
        if (result.ok && global) {
            const item = result.data?.item;
            if (item?.key === key && Object.hasOwn(item, 'value')
                && (staged.present ? item.source === 'global' && item.value === staged.value : item.source === 'default')) {
                saved = { present: staged.present, value: item.value, valid: typeof item.value === 'string' };
            }
        } else if (result.ok) {
            const matches = Array.isArray(result.data?.settings) ? result.data.settings.filter((entry) => entry?.key === key) : [];
            const own = matches.length === 1 ? matches[0].override : null;
            const effective = matches.length === 1 ? matches[0].effective : null;
            const source = scope.profileId === scopes.defaultsId ? 'npc_defaults' : 'profile';
            if (own && own.present === staged.present && own.valid === true && /^[a-f0-9]{64}$/.test(own.revision ?? '')
                && (!staged.present || (own.value === staged.value && effective?.source === source && effective.profile_id === scope.profileId))
                // Cleared, the value comes from a lower level; a named profile's NPC Defaults fallback still carries its own profile_id.
                && (staged.present || (effective && effective.source !== source))) {
                saved = { present: own.present, value: own.value, revision: own.revision, valid: true };
            }
        }
        if (view !== current || view.setting !== s) {
            // The view moved on: a confirmed write drops that draft; an unconfirmed one is checked when it is read again.
            if (saved) settingDrafts.delete(`${current.id}@${scope.id}`);
            if (saved && global) settingStates.set(key, saved.present ? 'active' : 'shipped');
            render();
            return;
        }
        if (saved) {
            Object.assign(s, { saved, conflict: false, reviewed: false, intended: undefined });
            if (global) settingStates.set(key, saved.present ? 'active' : 'shipped');
            settingDrafts.delete(`${view.id}@${scope.id}`);
            el.conflict.hidden = true;
            setSettingControls(saved, s.aside);
            renderSettingSource();
            refreshSetting();
            render();
            renderScopes();
            announce(`Saved for ${scope.name}: ${settingMeaning(saved)}.`);
            focusSettingField();
            return;
        }
        if (result.status === 409) {
            el.additionStatus.textContent = '';
            await loadSetting('conflict');
            return;
        }
        if (result.uncertain || result.ok) {
            // No answer, a server failure, or an answer that does not show this write: it may or may not be saved.
            s.uncertain = true;
            el.uncertain.hidden = false;
            el.additionStatus.textContent = '';
            refreshSetting();
            renderScopes();
            el.uncertain.focus();
            announce('The server did not confirm the change. Reload the saved state before trying again.');
            return;
        }
        // A definite refusal: nothing changed on the server.
        s.intended = undefined;
        const message = (typeof result.data?.error === 'string' && result.data.error) || `The server refused the change (HTTP ${result.status}).`;
        refreshSetting();
        renderScopes();
        if (result.status === 400 || result.status === 422) {
            el.draftError.textContent = message;
            el.draftError.hidden = false;
            el.draft.setAttribute('aria-invalid', 'true');
        } else {
            showNote(`${message} Nothing was changed.`, false);
        }
        focusSettingField();
        announce(`${message} Nothing was changed.`);
    }

    /* Opens the setting editor of the prompt in view at the chosen scope. */
    function openSetting(mode = 'open') {
        view.setting = { scope: scopeOf(scopeId), saved: null, inherited: null, def: '', aside: '', basis: null,
            busy: false, uncertain: false, conflict: false, reviewed: false, intended: undefined };
        el.wording.hidden = false;
        el.inheritRow.hidden = false;
        el.reset.hidden = true;
        el.conflict.hidden = true;
        el.uncertain.hidden = true;
        el.inherit.checked = false;
        el.draft.value = '';
        el.draftError.hidden = true;
        renderScopes();
        renderSettingSource();
        loadSetting(mode);
    }

    /* Remembers the chosen scope in the address, so Back and reload return to it. */
    function rememberScope(id) {
        try {
            const url = new URL(window.location.href);
            if (id === 'global') url.searchParams.delete('prompt_scope'); else url.searchParams.set('prompt_scope', id);
            window.history.replaceState(window.history.state, '', url);
        } catch (error) {
            // The scope simply is not remembered.
        }
    }

    /* ---- Detail ---- */

    /* A link that opens another listed prompt on this page; modifier clicks stay native. */
    function promptLink(id, text) {
        const link = document.createElement('a');
        link.href = `${uiBase}/configuration?tab=prompts&prompt=${encodeURIComponent(id)}`;
        link.textContent = text;
        link.addEventListener('click', (event) => {
            if (event.defaultPrevented || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
            event.preventDefault();
            select(id);
        });
        return link;
    }

    /* Inline narration: an optional mode prompt says it falls back to the shared one; the shared one names them. */
    function showInlineRelations(entry) {
        if (!el.inlineRelations) return;
        el.inlineRelations.replaceChildren();
        const listed = (id) => catalog.templates.some((candidate) => candidate.id === id);
        const labelOf = (id) => str(catalog.templates.find((candidate) => candidate.id === id)?.label) || id;
        if (INLINE_MODES[entry.id] && listed(INLINE_SHARED)) {
            el.inlineRelations.append(document.createTextNode(`For ${INLINE_MODES[entry.id]}. Fallback when saved: `),
                promptLink(INLINE_SHARED, labelOf(INLINE_SHARED)));
        } else if (entry.id === INLINE_SHARED) {
            const modes = Object.keys(INLINE_MODES).filter(listed);
            if (modes.length) {
                el.inlineRelations.append(document.createTextNode('Optional wording for one mode: '));
                modes.forEach((id, index) => {
                    if (index) el.inlineRelations.append(document.createTextNode(' · '));
                    el.inlineRelations.append(promptLink(id, INLINE_MODES[id]));
                });
                el.inlineRelations.append(document.createTextNode('.'));
            }
        }
        el.inlineRelations.hidden = el.inlineRelations.childNodes.length === 0;
    }

    /* Writes one prompt's description into the detail pane, and its default wording when it has an editor here. */
    function showEntry(entry) {
        const r = role(entry);
        const k = kind(entry);
        el.title.textContent = str(entry.label) || entry.id;
        el.context.replaceChildren(document.createTextNode([featureLabel(entry), partLabel(entry)].filter(Boolean).join(' · ')));
        // The prompt ID is for modders: one hover away, not in the normal reading line.
        el.context.title = 'Prompt ID: ' + entry.id;
        el.use.textContent = str(entry.use);

        // A server owner link wins; otherwise a prompt with known settings in this UI links to them.
        const related = typeof entry.owner_url === 'string' && entry.owner_url !== '' ? null : RELATED_SETTINGS[entry.id];
        const ownerLabel = related ? related[1] : str(entry.owner_label);
        const ownerName = ownerLabel.replace(/^open\s+/i, '') || 'its settings';
        const href = ownerHref(related ? related[0] : entry.owner_url);

        // Wording owned by existing settings: one explicit action that names where it goes.
        el.ownerAction.hidden = r !== 'owner';
        if (r === 'owner') {
            el.ownerActionText.textContent = href
                ? `The wording of this prompt is written in ${ownerName}. Change it there; this page does not keep a second copy.`
                : `The wording of this prompt is written in ${ownerName}, which cannot be opened from this page.`;
            el.ownerLink.hidden = !href;
            el.ownerLink.textContent = `${ownerLabel || 'Open settings'} →`;
            if (href) el.ownerLink.href = href; else el.ownerLink.removeAttribute('href');
        }

        // Other rows may still name related settings: a link only for a known local destination, else the name.
        el.owner.replaceChildren();
        if (r !== 'owner') {
            if (href) {
                const link = document.createElement('a');
                link.href = href;
                link.textContent = `${ownerLabel || 'Open related settings'} →`;
                el.owner.append(document.createTextNode('Related: '), link);
            } else if (ownerLabel) {
                const name = document.createElement('strong');
                name.textContent = ownerName;
                el.owner.append(document.createTextNode('Related settings: '), name);
            }
        }
        el.owner.hidden = el.owner.childNodes.length === 0;
        showInlineRelations(entry);

        // A row of live inputs only: said on purpose, never as editable text.
        el.live.hidden = r !== 'live';
        if (r === 'live') {
            const format = str(entry.protected_format);
            el.liveText.textContent = 'This prompt has no wording to edit. It is assembled for each request from live inputs such as game state, history and settings, and is listed so you can see where it fits.'
                + (format ? ` ${format}` : '');
        }

        const editor = r === 'editor';
        el.wording.hidden = !editor && r !== 'setting';
        el.sourceMissing.hidden = !editor || k !== 'missing';
        el.source.hidden = !editor || k !== 'static';
        writeText(el.source, editor && k === 'static' ? entry.source : '');
        if (editor && k === 'static' && entry.source.trim() === '') {
            // Some prompts ship no wording of their own; only what CHIM adds (below) is sent unless a custom prompt is set.
            el.source.textContent = 'Empty: this prompt has no default wording of its own.';
            el.source.classList.add('pm-empty-text');
        }
    }

    /* Ends work on the shown prompt: its draft stays in memory, and an unconfirmed write is checked on the next open. */
    function leaveView() {
        if (!view) return;
        if (view.uncertain) unconfirmed.set(view.id, { revision: view.revisionBefore ?? view.override?.revision, intended: view.intended });
        loadToken++;
        window.clearTimeout(errorTimer);
        const kept = drafts.has(view.id) || fixedDrafts.has(view.id) || tokenDrafts.has(view.id) || hasSettingDraft(view.id) ? view.entry.label : null;
        view = null;
        if (kept) announce(`Unsaved draft for ${kept} kept. Select it again to continue.`);
    }

    function setPane(pane) {
        el.layout.dataset.pane = pane;
    }

    /* Remembers the selection in the address, so Back and reload return to it. */
    function rememberSelection(id) {
        try {
            const url = new URL(window.location.href);
            url.searchParams.set('prompt', id);
            window.history.replaceState(window.history.state, '', url);
        } catch (error) {
            // The selection simply is not remembered.
        }
    }

    /* Shows one template in the detail pane; focus says whether its title takes focus. */
    function select(id, { focus = true } = {}) {
        const entry = catalog.templates.find((candidate) => candidate.id === id);
        if (!entry) return;
        if (view?.id === id) {
            setPane('detail');
            if (focus) el.title.focus();
            return;
        }
        if (view?.busy || view?.fixedBusy || view?.tokenBusy || view?.setting?.busy) {
            announce('Wait until the change is saved or refused before opening another prompt.');
            return;
        }
        leaveView();
        selectedId = id;
        rememberSelection(id);
        view = { id, entry, override: null, fixed: null, fixedBusy: false, access: null, base: null, busy: false, uncertain: false, conflict: false, reviewed: false, confirming: null };
        const pending = unconfirmed.get(id);
        if (pending) Object.assign(view, { uncertain: true, revisionBefore: pending.revision, intended: pending.intended });

        el.placeholder.hidden = true;
        el.body.hidden = false;
        showEntry(entry);
        renderTokens();
        el.sourceChanged.hidden = true;

        const editor = role(entry) === 'editor';
        el.draft.value = drafts.get(id)?.text ?? '';
        el.legacy.hidden = true;
        el.protectedNote.hidden = true;
        el.useDefault.hidden = true;
        el.previous.hidden = true;
        el.previous.open = false;
        showEditor(false);
        el.conflict.hidden = true;
        el.uncertain.hidden = true;
        el.confirm.hidden = true;
        el.note.hidden = true;
        el.additionStatus.textContent = '';
        // Controls only a setting-owned prompt uses go back to the template editor's state.
        el.scopeRow.hidden = true;
        el.inheritRow.hidden = true;
        el.inherit.checked = false;
        el.draft.disabled = false;
        el.sourceLabel.textContent = 'Default prompt';
        el.sourceNote.hidden = true;
        el.useDefault.textContent = 'Copy Default Prompt';
        el.draftError.hidden = true;
        if (role(entry) === 'setting') {
            openSetting();
        } else if (editor) {
            renderProtected(entry);
            renderPreview();
            if (api) {
                loadDetail(pending ? 'uncertain' : 'open');
            } else {
                showNote('Custom prompts cannot be changed on this page. The default wording is used.', false);
            }
        }
        if (!editor && api) refreshTokens(view, '');

        render();
        setPane('detail');
        if (focus) el.title.focus();
    }

    if (!catalog) {
        // Nothing usable was supplied with the page: say so and keep search off.
        el.list.replaceChildren();
        el.layout.hidden = true;
        el.unavailable.hidden = false;
        el.reloadPage.addEventListener('click', () => window.location.reload());
        return;
    }

    /* CSV uses saved wording only. Keep the editor inert while the user reviews a file. */
    const csvDialog = $('pm-csv-dialog');
    const csvFile = $('pm-csv-file');
    const csvRows = $('pm-csv-rows');
    const csvStatus = $('pm-csv-status');
    const csvApply = $('pm-csv-apply');
    const csvCancel = $('pm-csv-cancel');
    let csvText = '';
    let applying = false;

    const pendingEdits = () => drafts.size || fixedDrafts.size || tokenDrafts.size || settingDrafts.size
        || view?.busy || view?.fixedBusy || view?.tokenBusy || view?.setting?.busy;

    $('pm-csv-export').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        const result = await call('/csv/export');
        button.disabled = false;
        if (!result.ok || typeof result.data?.csv !== 'string') {
            $('pm-csv-note').textContent = result.data?.error || 'Could not export prompts. Try again.';
            return;
        }
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([result.data.csv], { type: 'text/csv;charset=utf-8' }));
        link.download = 'CHIM_prompts.csv';
        link.click();
        window.setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        $('pm-csv-note').textContent = 'Exported saved wording. Edit custom_prompt to change a prompt.';
    });

    $('pm-csv-import').addEventListener('click', () => {
        if (pendingEdits() || unconfirmed.size) {
            $('pm-csv-note').textContent = 'Finish saving or discard your prompt edits before importing.';
            return;
        }
        csvFile.value = '';
        csvFile.click();
    });
    csvCancel.addEventListener('click', () => csvDialog.close());
    csvDialog.addEventListener('cancel', (event) => {
        if (applying) event.preventDefault();
    });
    csvRows.addEventListener('change', () => {
        csvApply.disabled = !csvRows.querySelector('input:checked');
    });

    csvFile.addEventListener('change', async () => {
        const file = csvFile.files[0];
        if (!file) return;
        csvRows.inert = false;
        csvRows.replaceChildren();
        csvApply.disabled = true;
        csvStatus.textContent = 'Checking prompts…';
        csvDialog.showModal();
        if (file.size > 4194304) {
            csvStatus.textContent = 'Choose a CSV up to 4 MiB.';
            return;
        }
        try {
            const decoded = new TextDecoder('utf-8', { fatal: true }).decode(await file.arrayBuffer());
            if (!csvDialog.open || csvFile.files[0] !== file) return;
            csvText = decoded;
        } catch {
            csvStatus.textContent = 'Could not read this file. Save it as a UTF-8 CSV.';
            return;
        }
        const result = await call('/csv/preview', { method: 'POST', body: { csv: csvText } });
        if (!csvDialog.open || csvFile.files[0] !== file) return;
        if (!result.ok || !result.data?.changes) {
            csvStatus.textContent = result.data?.error || 'Could not check this CSV. Try again.';
            return;
        }
        const changes = Object.entries(result.data.changes);
        csvStatus.textContent = changes.length
            ? 'Choose which custom prompts to replace. Blank and unchanged rows are skipped.'
            : 'No changes. Blank rows leave saved prompts alone.';
        for (const [id, row] of changes) {
            const item = document.createElement('section');
            const label = document.createElement('label');
            const checkbox = document.createElement('input');
            checkbox.type = 'checkbox';
            checkbox.value = id;
            checkbox.dataset.etag = row.etag;
            checkbox.checked = true;
            label.append(checkbox, ' ' + row.name);
            const current = document.createElement('p');
            current.textContent = 'Current: ' + (row.current ?? 'Default prompt');
            const incoming = document.createElement('p');
            incoming.textContent = 'New: ' + row.text;
            item.append(label, current, incoming);
            csvRows.append(item);
        }
        csvApply.disabled = changes.length === 0;
    });

    csvApply.addEventListener('click', async () => {
        const selected = Object.fromEntries([...csvRows.querySelectorAll('input:checked')]
            .map((box) => [box.value, box.dataset.etag]));
        applying = true;
        csvRows.inert = true;
        csvApply.disabled = true;
        csvCancel.disabled = true;
        csvStatus.textContent = 'Importing prompts…';
        const result = await call('/csv/apply', { method: 'POST', body: { csv: csvText, selected } });
        applying = false;
        csvCancel.disabled = false;
        if (!result.ok) {
            csvStatus.textContent = result.data?.error || 'Could not confirm the import. Check the saved prompts before retrying.';
            return;
        }
        csvRows.inert = false;
        csvDialog.close();
        $('pm-csv-note').textContent = `Imported ${result.data.imported} ${result.data.imported === 1 ? 'prompt' : 'prompts'}.`;
        loadStates();
        if (view && Object.hasOwn(selected, view.id)) loadDetail('open');
    });

    /* ---- Events ---- */

    el.search.disabled = false;
    el.search.addEventListener('input', render);
    el.search.addEventListener('keydown', (event) => {
        // Escape clears a non-empty filter instead of leaving it applied out of sight.
        if (event.key === 'Escape' && el.search.value !== '') {
            event.preventDefault();
            el.search.value = '';
            render();
        } else if (event.key === 'ArrowDown') {
            const first = items()[0];
            if (first) { event.preventDefault(); first.focus(); }
        }
    });
    const clearSearch = () => {
        el.search.value = '';
        render();
        el.search.focus();
    };
    el.searchClear.addEventListener('click', clearSearch);
    el.clearSearch.addEventListener('click', clearSearch);
    el.accessRetry.addEventListener('click', loadStates);

    el.list.addEventListener('click', (event) => {
        const button = event.target.closest('button.pm-item');
        if (button) select(button.dataset.id);
    });
    el.list.addEventListener('keydown', (event) => {
        // Arrow keys move between prompts without opening them; Enter or Space opens one.
        const buttons = items();
        const index = buttons.indexOf(document.activeElement);
        if (index < 0) return;
        let next = null;
        if (event.key === 'ArrowDown') next = buttons[index + 1];
        else if (event.key === 'ArrowUp') next = index === 0 ? el.search : buttons[index - 1];
        else if (event.key === 'Home') next = buttons[0];
        else if (event.key === 'End') next = buttons[buttons.length - 1];
        if (!next) return;
        event.preventDefault();
        if (next !== el.search) {
            buttons.forEach((button) => { button.tabIndex = button === next ? 0 : -1; });
        }
        next.focus();
    });

    el.back.addEventListener('click', () => {
        setPane('list');
        // Focus returns to the prompt that was open, or to search when the filter hides it.
        ($(`pm-item-${selectedId}`) || el.search).focus();
    });

    el.draft.addEventListener('input', refreshEditor);
    el.draft.addEventListener('keydown', (event) => {
        // Ctrl+S (Cmd+S) in the editor saves, exactly as the Save button would; it never opens the browser's save.
        if ((event.ctrlKey || event.metaKey) && !event.altKey && !event.shiftKey && event.key.toLowerCase() === 's') {
            event.preventDefault();
            if (!el.save.disabled && !el.editorActions.hidden) write('save');
            else if (el.draftError.textContent) announce(el.draftError.textContent);
        }
    });
    el.useDefault.addEventListener('click', () => {
        if (view?.setting) {
            const text = view.setting.saved ? settingInheritedText() : null;
            if (el.draft.readOnly || el.draft.disabled || text === null) return;
            el.draft.value = text;
            refreshSetting();
            el.draft.focus();
            announce(`The ${view.setting.scope.profileId === null ? 'default' : 'inherited'} wording is in the custom prompt. Edit it, then save to use it.`);
            return;
        }
        if (el.draft.readOnly || !view?.override?.writable) return;
        el.draft.value = defaultText(view.entry);
        refreshEditor();
        el.draft.focus();
        announce('The default wording is in the custom prompt. Edit it, then save to use it.');
    });
    el.save.addEventListener('click', () => write('save'));
    // Discard needs no question: it only drops the local draft and restores the saved text.
    el.discard.addEventListener('click', () => {
        const s = view?.setting;
        if (s) {
            if (!s.saved || s.busy || s.uncertain) return;
            setSettingControls(s.saved, s.aside);
            s.conflict = false;
            el.conflict.hidden = true;
            refreshSetting();
            focusSettingField();
            announce('Changes discarded.');
            return;
        }
        if (locked()) return;
        el.draft.value = saved();
        view.conflict = false;
        el.conflict.hidden = true;
        refreshEditor();
        el.draft.focus();
        announce('Changes discarded.');
    });
    el.reset.addEventListener('click', () => askReset());
    el.confirmNo.addEventListener('click', () => closeAsk());
    el.confirmYes.addEventListener('click', () => {
        // The question may have been asked before the draft changed, a conflict arrived or a write began.
        if (locked()) { closeAsk(el.draft); return; }
        // A blank draft is the one unsaved change a clear may replace: blank wording is never saved.
        if (((isDirty() && !draftBlank()) || (view.conflict && !view.reviewed) || view.override.addition == null)) {
            closeAsk(el.draft);
            announce('Clear cancelled: the draft has unsaved changes or a conflict to review. Nothing was changed.');
            return;
        }
        closeAsk();
        write('reset');
    });
    el.confirm.addEventListener('keydown', (event) => {
        // Escape inside the question cancels the question.
        if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); closeAsk(); }
    });
    el.conflictKeep.addEventListener('click', () => {
        if (view?.setting) {
            view.setting.reviewed = true;
            el.conflict.hidden = true;
            refreshSetting();
            focusSettingField();
            announce(`Draft kept. Save now replaces the wording for ${view.setting.scope.name}.`);
            return;
        }
        view.reviewed = true;
        el.conflict.hidden = true;
        refreshEditor();
        el.draft.focus();
        announce(`Draft kept. ${el.save.textContent.replace(/^\W+/, '')} now replaces revision ${view.override.revision}.`);
    });
    el.conflictTake.addEventListener('click', () => {
        if (view?.setting) {
            view.setting.conflict = false;
            el.conflict.hidden = true;
            setSettingControls(view.setting.saved, view.setting.aside);
            refreshSetting();
            focusSettingField();
            announce('The server version is now in the editor. Your draft was discarded.');
            return;
        }
        view.conflict = false;
        el.conflict.hidden = true;
        el.draft.value = saved();
        refreshEditor();
        el.draft.focus();
        announce('The server version is now in the editor. Your draft was discarded.');
    });
    el.uncertainReload.addEventListener('click', () => (view?.setting ? loadSetting('uncertain') : loadDetail('uncertain')));
    el.retry.addEventListener('click', () => {
        if (view?.setting) loadSetting(view.setting.uncertain ? 'uncertain' : 'open');
        else loadDetail(view.uncertain ? 'uncertain' : 'open');
    });
    // Inherit sets the text aside; unticking restores it, so a choice made by mistake loses nothing.
    el.inherit.addEventListener('change', () => {
        const s = view?.setting;
        if (!s) return;
        if (el.inherit.checked) { s.aside = el.draft.value; el.draft.value = ''; } else { el.draft.value = s.aside; }
        refreshSetting();
        if (!el.inherit.checked) el.draft.focus();
    });
    el.scope.addEventListener('change', () => {
        const s = view?.setting;
        if (!s) return;
        if (s.busy || s.uncertain) { el.scope.value = s.scope.id; return; }
        if (!SCOPE_PATTERN.test(el.scope.value)) { el.scope.value = s.scope.id; return; }
        const left = s.scope;
        const kept = settingDrafts.has(`${view.id}@${left.id}`);
        scopeId = el.scope.value;
        rememberScope(scopeId);
        openSetting();
        announce(`${kept ? `Unsaved draft for ${left.name} kept. ` : ''}Showing the wording for ${view.setting.scope.name}.`);
    });
    el.scopeRetry.addEventListener('click', loadScopes);
    el.previousUse.addEventListener('click', () => {
        el.draft.value = baseline({
            addition: view.override.previous,
            wording_mode: view.override.previous_wording_mode,
        }, view.entry);
        refreshEditor();
        el.draft.focus();
        announce(`The previous wording is in the draft. Save to use it again.`);
    });

    el.fixedDraft.addEventListener('input', refreshFixed);
    el.fixedDraft.addEventListener('keydown', (event) => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
            event.preventDefault();
            if (!el.fixedSave.disabled) writeFixed('save');
        }
    });
    el.fixedSave.addEventListener('click', () => writeFixed('save'));
    el.fixedDiscard.addEventListener('click', () => {
        fixedDrafts.delete(view.id);
        renderFixed();
        render();
        el.fixedDraft.focus();
        announce('Fixed-instructions changes discarded.');
    });
    el.fixedReset.addEventListener('click', () => {
        el.fixedConfirm.hidden = false;
        el.fixedReset.hidden = true;
        el.fixedConfirmNo.focus();
    });
    el.fixedConfirmNo.addEventListener('click', () => {
        el.fixedConfirm.hidden = true;
        refreshFixed();
        el.fixedReset.focus();
    });
    el.fixedConfirmYes.addEventListener('click', () => {
        el.fixedConfirm.hidden = true;
        writeFixed('reset');
    });

    el.tokenValue.addEventListener('input', () => {
        const limit = view.tokenLimit;
        const text = el.tokenValue.value;
        if (text === savedTokenValue(limit)) tokenDrafts.delete(view.id);
        else tokenDrafts.set(view.id, { text, etag: tokenDrafts.get(view.id)?.etag ?? limit.etag });
        view.tokenMessage = '';
        renderTokens();
        render();
    });
    el.tokenValue.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();
        writeTokens();
    });
    el.tokenSave.addEventListener('click', () => writeTokens());
    el.tokenReset.addEventListener('click', () => writeTokens(true));
    el.tokenDiscard.addEventListener('click', () => {
        tokenDrafts.delete(view.id);
        view.tokenMessage = '';
        renderTokens({ restore: true });
        render();
        el.tokenValue.focus();
    });
    el.tokenRefresh.addEventListener('click', () => {
        view.tokenBusy = true;
        renderTokens();
        refreshTokens(view, '');
    });

    window.addEventListener('beforeunload', (event) => {
        if (applying || pendingEdits()) { event.preventDefault(); event.returnValue = ''; }
    });

    /* ---- Start ---- */

    render();
    renderAccess();
    const remembered = new URLSearchParams(window.location.search).get('prompt');
    const start = catalog.templates.find((entry) => entry.id === remembered)
        ?? (narrow.matches ? null : items().map((button) => catalog.templates.find((entry) => entry.id === button.dataset.id))[0]);
    if (start) {
        select(start.id, { focus: false });
        // A remembered selection on a narrow screen opens its detail; otherwise the list comes first.
        if (narrow.matches && start.id !== remembered) setPane('list');
    }
    loadStates();
    loadScopes();
})();
