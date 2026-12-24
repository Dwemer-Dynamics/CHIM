/**
 * Settings > Narrators (narration.twig): a directory of narrator cards with filters, selection, bulk
 * actions, import and export, and an editor window over it for each one.
 *
 * Routes come only from the query string, so every page has a link that survives reload and a new tab:
 *   ?tab=narration[&playthrough=<uuid>]   directory (without playthrough: the first listed one, added by replaceState)
 *   ...&entity=<uuid>                      a narrator's editor
 *   ...&entity=new                         a new narrator; nothing exists until Save succeeds
 *   ?tab=narration&entity=default          the shipped The Narrator: a read-only preview while no playthrough exists,
 *                                          otherwise the first playthrough's built-in record (added by replaceState)
 * A malformed or unknown playthrough or entity shows "not found" and never falls back to another record.
 *
 * Reads GET {api}/narrators[?playthrough_id] => {playthroughs: [{id, name}], items: [{id, revision, settings, origin?,
 * observed_revision?, built_in?}], observed?,
 * default_narrator?: {id, revision, settings, built_in: true}}. The unscoped answer's default_narrator is only previewed;
 * in a playthrough the built-in narrator is an ordinary item (built_in: true) edited and saved like any other, and the
 * page never makes one up: a list without it, from an older server, simply has none.
 * Saves with POST {api}/narrators {playthrough_id, narrator_id, expected_revision, settings[, request_id]}; a create
 * sends null id and revision plus a request_id UUID that an exact retry repeats. A 409 keeps the draft; an unknown
 * outcome locks Save until the user checks again. A saved edit is "Saved in chim": only a narrator the game reported
 * (observed: true) at exactly its current revision, or one whose row mirrors the last reported checkpoint (branch_synced),
 * is shown as "Confirmed by Skyrim". No transcript and
 * no game record IDs are read or shown. selected_id (optional) names the narrator the last reported checkpoint had
 * selected. The conversation action queues a switch and updates optional participants.
 *
 * Every ordinary setting is edited here: the base fields and read_all_history, plus the optional welcome, random, bored,
 * quest, book, books-only and narrator actions settings and the seven prompt texts. The Behaviour tab also reads
 * GET {api}/action-metadata once, only to say when every narrator-scoped action is off on the Actions page. An optional setting the narrator does not store yet is
 * sent only once it differs from its default, so an untouched one stays as Skyrim has it. Retire posts
 * {playthrough_id, narrator_id, expected_revision, action: 'retire'} after a confirm; a retired narrator (retired: true) is
 * hidden unless "Show retired" is on, and is read-only. The built-in narrator cannot be retired.
 *
 * Branch targets (only when the scoped list carries a target_id key; older servers omit it and nothing here changes):
 * target_id is an opaque id for the last checkpoint Skyrim reported for the playthrough, or null when none was
 * reported. It is never shown. "Send to the last checkpoint Skyrim reported" is ticked when the editor opens, so a save
 * reaches Skyrim by default; unticking it keeps the save a chim draft. With no checkpoint reported yet, a save applies the
 * next time this save loads (draft_status next_load). items[].draft_status (untargeted, next_load,
 * pending, awaiting_ack, applied, other_branch) is shown as a chip and one sentence. other_branch offers Reapply, which re-sends the current settings
 * with target_id and reapply: true after a confirm. 409 stale_target, different_target, awaiting_ack and no_draft keep
 * the edits, re-read the target, and never tick the box on the user's behalf.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.getElementById('narrators-app');
    if (!root) return;
    // Inline narration moved to Global Settings (Prompt & Rechat > Inline narration). A link to the card that used to
    // follow this directory (#narration-inline) or to one of its rows (#setting-global-...) opens it there instead.
    // Global Settings never links back here, so this cannot loop.
    if (location.hash === '#narration-inline' || /^#setting-global-[A-Za-z0-9-]{1,96}$/.test(location.hash)) {
        window.ChimEditorRedirecting = true;
        location.replace(root.dataset.uiBase + '/configuration?tab=settings&settings_tab=prompt-rechat' + location.hash);
        return;
    }
    const live = document.getElementById('narrators-live');
    const API = root.dataset.apiBase;
    // The v1 root, for the voice preview route outside edit/ (older templates only carry the edit base).
    const API_ROOT = root.dataset.apiRoot || API.replace(/\/edit\/?$/, '');
    const UI = root.dataset.uiBase;
    const MARKER = 'narrators';
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
    const PROFILE_MAX = 2147483647;
    // The server's UTF-8 byte limits.
    const LIMITS = {name: 120, voice: 256, background: 8000, personality: 4000, style: 4000,
        prompt_head: 2000, goals: 1000, oghma_knowledge_tags: 500, welcome_prompt: 600, random_prompt: 600, bored_prompt: 600, quest_comment_prompt: 600};
    const TEXTS = {
        name: {label: 'Name', tab: 'general'},
        voice: {label: 'Voice ID', tab: 'general', hint: 'This narrator’s own TTS voice, for example malecommoner. Blank uses the voice connector’s default voice.'},
        personality: {label: 'Personality', tab: 'roleplay', rows: 5, hint: 'Who the narrator is and how it reacts.'},
        background: {label: 'Background', tab: 'roleplay', rows: 9, hint: 'What the narrator knows and where it comes from.'},
        style: {label: 'Speech style', tab: 'roleplay', rows: 4, hint: 'How it talks: length, tone, wording.'},
        prompt_head: {label: 'Author direction', tab: 'prompts', rows: 4, optional: true, hint: 'Added to this narrator’s own turns. Blank adds nothing.'},
        goals: {label: 'Goals', tab: 'prompts', rows: 3, optional: true, hint: 'What this narrator wants. Left out when its profile leaves out character goals.'},
        oghma_knowledge_tags: {label: 'Skyrim knowledge tags', tab: 'prompts', rows: 2, optional: true, hint: 'Leave empty and this narrator knows all Oghma lore. Add tags, for example scholar, court, to limit it to what an NPC with those tags knows.'},
        welcome_prompt: {label: 'Welcome prompt', tab: 'prompts', rows: 2, optional: true, hint: 'Leads the welcome request; its own rules still follow.'},
        random_prompt: {label: 'Random line prompt', tab: 'prompts', rows: 2, optional: true, hint: 'Leads the random scene request; its own rules still follow.'},
        bored_prompt: {label: 'Bored line prompt', tab: 'prompts', rows: 2, optional: true, hint: 'Leads the bored remark request; its own rules still follow.'},
        quest_comment_prompt: {label: 'Quest comment prompt', tab: 'prompts', rows: 2, optional: true, hint: 'Replaces the middle of the quest comment request; the quest facts rules stay.'},
    };
    // The optional switches and whole numbers, with the server's ranges and the defaults Skyrim uses when one is not stored.
    const SWITCHES = {
        welcome_enabled: {label: 'Welcome back on load', tab: 'behaviour', hint: 'A short greeting when you load a save.'},
        random_enabled: {label: 'Random scene lines', tab: 'behaviour', hint: 'A chance to comment on the scene after a conversation turn.'},
        bored_enabled: {label: 'Bored remarks when idle', tab: 'behaviour', hint: 'A chance to speak once the game has been quiet for a while.'},
        quest_comment_enabled: {label: 'Quest comments', tab: 'behaviour', hint: 'Comments on a quest update when no nearby NPC does.'},
        books_only_narrator: {label: 'Summarize open books', tab: 'behaviour', hint: 'Pressing the Chat key on its own while a book is open asks this narrator for a short summary of it.'},
        narrator_actions_enabled: {label: 'Narrator actions', tab: 'behaviour', hint: 'Off stops this narrator from granting items, gold or travel, even when the Actions page turns them on.'},
    };
    const NUMBERS = {
        welcome_cooldown: {label: 'Welcome cooldown (minutes)', tab: 'behaviour', min: 1, max: 1440, hint: 'At most one welcome per load, and none within this many minutes of the last.'},
        random_chance: {label: 'Random chance (%)', tab: 'behaviour', min: 1, max: 100, hint: 'Rolled by the game after a conversation turn.'},
        random_cooldown: {label: 'Random cooldown (turns)', tab: 'behaviour', min: 0, max: 10, hint: 'Conversation turns between random lines.'},
        bored_chance: {label: 'Bored chance (%)', tab: 'behaviour', min: 1, max: 100, hint: 'Rolled by the game once it has been quiet; the NPC idle speech chance does not apply.'},
        quest_comment_chance: {label: 'Quest fallback chance (%)', tab: 'behaviour', min: 0, max: 100, hint: 'Chance this narrator comments when no NPC does. 0 never comments.'},
        quest_comment_cooldown: {label: 'Shared quest comment cooldown (minutes)', tab: 'behaviour', min: 1, max: 60, hint: 'One cooldown for NPC and narrator quest comments. The lead voice’s value is the one used.'},
        book_lines_per_batch: {label: 'Book lines per comment', tab: 'behaviour', min: 1, max: Number.MAX_SAFE_INTEGER, hint: 'Lines read aloud before each short comment.'},
    };
    const BOOK_MODES = [['auto', 'Keep reading'], ['stop', 'Stop after each batch']];
    const DEFAULTS = {welcome_enabled: false, welcome_cooldown: 10, random_enabled: false, random_chance: 15, random_cooldown: 2, bored_enabled: false,
        bored_chance: 25, quest_comment_enabled: false, quest_comment_chance: 10, quest_comment_cooldown: 3, book_mode: 'auto', book_lines_per_batch: 8,
        books_only_narrator: false, narrator_actions_enabled: true, prompt_head: '', goals: '', oghma_knowledge_tags: '', welcome_prompt: '', random_prompt: '', bored_prompt: '', quest_comment_prompt: ''};
    const OPTIONAL = Object.keys(DEFAULTS);
    const DRAFT_STATES = ['untargeted', 'next_load', 'pending', 'awaiting_ack', 'applied', 'other_branch'];
    // applied has no chip of its own: "Confirmed by Skyrim" already says it.
    const DRAFT_CHIPS = {
        untargeted: ['is-draft', 'Draft, not sent', 'Saved in chim only. Skyrim gets it after you send it to a checkpoint.'],
        next_load: ['is-pending', 'Next load', 'Skyrim gets it the next time this save loads.'],
        pending: ['is-pending', 'Waiting for checkpoint', 'Skyrim gets it when it continues from the checkpoint it was sent to.'],
        awaiting_ack: ['is-pending', 'Awaiting Skyrim', 'Sent to Skyrim, which has not confirmed it yet.'],
        other_branch: ['is-warn', 'Other branch', 'Applied on another branch of this save, not the one Skyrim last reported.'],
    };
    const DRAFT_TEXT = {
        untargeted: 'Draft in chim. Skyrim does not get it until you send it to a checkpoint.',
        next_load: 'Saved. Skyrim applies it the next time this save loads.',
        pending: 'Sent to a checkpoint. Skyrim gets it when it continues from there.',
        awaiting_ack: 'Skyrim was sent this change and has not confirmed it yet. New edits can be saved after it confirms.',
        applied: 'Skyrim confirmed this change at the checkpoint it was sent to.',
        other_branch: 'Applied on another branch of this save. The checkpoint Skyrim last reported does not have it.',
    };
    const BRANCH_CODES = ['stale_target', 'different_target', 'awaiting_ack', 'no_draft'];
    const encoder = new TextEncoder();
    const bytes = (text) => encoder.encode(text).length;

    const state = {gen: 0, controller: null, data: null, profiles: null, profileError: '', saving: false, flash: null, editorTab: 'general',
        filters: {letter: '', profile: '', query: '', everything: false, show: new Set()}, selected: new Set()};
    let page = null; // {kind, url, dirty(), title}

    // ---- DOM helpers
    const el = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attrs)) {
            if (value === null || value === undefined || value === false) continue;
            if (key === 'text') node.textContent = value;
            else if (key.startsWith('on')) node.addEventListener(key.slice(2).toLowerCase(), value);
            else node.setAttribute(key, value === true ? '' : value);
        }
        for (const child of children.flat()) if (child !== null && child !== undefined && child !== false) node.append(child);
        return node;
    };
    const chip = (kind, text, title) => el('span', {class: 'narration-tag ' + kind, title}, el('span', {class: 'narration-dot', 'aria-hidden': 'true'}), text);
    const announce = (message) => { live.textContent = ''; window.setTimeout(() => { live.textContent = message; }, 30); };
    const href = ({playthrough = null, entity = null} = {}) => {
        const query = new URLSearchParams({tab: 'narration'});
        if (playthrough) query.set('playthrough', playthrough);
        if (entity) query.set('entity', entity);
        return UI + '/configuration?' + query;
    };
    const navLink = (url, text, attrs = {}) => el('a', {href: url, 'data-nav': '', ...attrs}, text);
    const uuid = () => {
        if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
        const b = crypto.getRandomValues(new Uint8Array(16));
        b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
        const h = [...b].map((x) => x.toString(16).padStart(2, '0')).join('');
        return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
    };

    // ---- API
    const api = async (path, options = {}) => {
        const write = options.body !== undefined;
        let reply;
        try {
            reply = await fetch(API + path, {
                cache: 'no-store', signal: options.signal, method: write ? 'POST' : 'GET', credentials: 'same-origin',
                headers: {Accept: 'application/json', ...(write ? {'Content-Type': 'application/json', 'X-Chim-Request': MARKER} : {})},
                ...(write ? {body: JSON.stringify(options.body)} : {}),
            });
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw Object.assign(new Error('The server could not be reached.'), {unknown: true});
        }
        const value = await reply.json().catch(() => null);
        if (!reply.ok) {
            const code = value && typeof value === 'object' && typeof value.error === 'string' ? value.error : '';
            throw Object.assign(new Error(code), {status: reply.status, code, unknown: reply.status >= 500 || value === null});
        }
        if (!value || typeof value !== 'object' || Array.isArray(value)) throw Object.assign(new Error('The server sent an answer this page cannot read.'), {unknown: true});
        return value;
    };
    // Server codes are never shown raw; a 400 carries a readable sentence of its own.
    const explain = (error) => {
        if (error.status === 409 && error.code === 'narrator_limit') return 'This save already has 32 narrators, the most it can hold.';
        if (error.status === 409 && error.code === 'request_conflict') return 'This create request was already used. Try again to start a new request.';
        if (error.status === 409 && error.code === 'stale_target') return 'The checkpoint Skyrim reported changed while this page was open.';
        if (error.status === 409 && error.code === 'different_target') return 'This narrator already has a change waiting for a different checkpoint.';
        if (error.status === 409 && error.code === 'awaiting_ack') return 'Skyrim has not confirmed the last change to this narrator yet.';
        if (error.status === 409 && error.code === 'no_draft') return 'This narrator has no change to reapply.';
        if (error.status === 409 && error.code === 'retired') return 'This narrator is retired, so it cannot be edited.';
        if (error.status === 409 && error.code === 'built_in') return 'The built-in narrator cannot be retired.';
        if (error.status === 409) return 'This narrator changed somewhere else after you opened it.';
        if (error.status === 404) return 'This narrator or save no longer exists.';
        // forbidden: the server refused the request. invalid_origin: the request did not come from this page's address.
        if (error.status === 403 && error.code === 'invalid_origin') return 'The server refused this request because it did not come from this page’s own address. Reload the page from the address bar, then try again.';
        if (error.status === 403) return 'This browser is not signed in. Sign in through the web server, or open Chim at localhost on the computer that runs the server.';
        if (error.status === 400 && error.code && !/^[a-z_]+$/.test(error.code)) return error.code;
        if (error.status) return 'The server refused the request (HTTP ' + error.status + ').';
        return error.message || 'Something went wrong.';
    };

    // Whether every narrator-scoped action is off on the Actions page: true or false, or null when it cannot be read.
    // Read once per page; a failed read is not kept.
    let narratorActionsOffGlobally = null;
    const readNarratorActionsOffGlobally = () => narratorActionsOffGlobally ??= api('/action-metadata').then((value) => {
        const narrated = Array.isArray(value.actions) ? value.actions.filter((action) => Array.isArray(action?.scopes) && action.scopes.includes('narrator')) : [];
        return narrated.length === 0 ? null
            : narrated.every((action) => action.fields?.enabled?.effective !== true || action.blocked_by_invalid_override === true);
    }).catch(() => { narratorActionsOffGlobally = null; return null; });

    // ---- Reading answers
    const isId = (value) => typeof value === 'string' && value !== '';
    const isProfileId = (value) => value === null || (Number.isSafeInteger(value) && value >= 1 && value <= PROFILE_MAX);
    const isText = (value) => value === undefined || typeof value === 'string';
    const readItem = (item) => {
        if (!item || typeof item !== 'object' || !isId(item.id) || !Number.isSafeInteger(item.revision)
            || !item.settings || typeof item.settings !== 'object' || Array.isArray(item.settings)) return null;
        const s = item.settings;
        if (!Object.keys(TEXTS).every((key) => isText(s[key])) || (s.profile_id !== undefined && !isProfileId(s.profile_id))) return null;
        const observed = Number.isSafeInteger(item.observed_revision) ? item.observed_revision : null;
        return {id: item.id, revision: item.revision, settings: s, origin: ['created', 'discovered'].includes(item.origin) ? item.origin : null, observedRevision: observed, builtIn: item.built_in === true, pendingSeed: item.pending_seed === true,
            draftStatus: DRAFT_STATES.includes(item.draft_status) ? item.draft_status : null, branchSynced: item.branch_synced === true, retired: item.retired === true};
    };
    const readList = (data, playthrough) => {
        if (!Array.isArray(data.playthroughs) || !Array.isArray(data.items)
            || !data.playthroughs.every((p) => p && isId(p.id) && (p.name === undefined || p.name === null || typeof p.name === 'string'))) {
            throw new Error('The server sent a narrator list this page cannot read.');
        }
        const items = data.items.map(readItem);
        if (items.includes(null)) throw new Error('The server sent a narrator this page cannot read.');
        // The shipped narrator's preview: optional, and an unreadable one is left out rather than failing the page.
        const shipped = data.default_narrator == null ? null : readItem(data.default_narrator);
        // The built-in narrator leads the list; everything else keeps the server's order.
        items.sort((a, b) => Number(b.builtIn) - Number(a.builtIn));
        // Branch targets exist only when a scoped list carries the key. The id is opaque: sent back, never shown.
        const targetSupported = playthrough !== null && Object.prototype.hasOwnProperty.call(data, 'target_id');
        const targetId = targetSupported && typeof data.target_id === 'string' && data.target_id !== '' && data.target_id.length <= 128 ? data.target_id : null;
        return {
            playthroughId: playthrough, observed: data.observed === true, items, shipped: shipped ? {...shipped, builtIn: true} : null, targetSupported, targetId,
            prefs: data.preferences,
            selectedId: typeof data.selected_id === 'string' && UUID.test(data.selected_id) ? data.selected_id : null,
            // The server's fallback names ("Current playthrough 1a2b3c4d") read as saves here.
            playthroughs: data.playthroughs.map((p) => ({id: p.id, name: (p.name || 'Save').replace(/^Current playthrough /, 'Current save ').replace(/^Playthrough /, 'Save ')})),
        };
    };
    const values = (settings = {}) => {
        const out = {
            name: settings.name ?? '', voice: settings.voice ?? '', background: settings.background ?? '',
            personality: settings.personality ?? '', style: settings.style ?? '',
            profile_id: settings.profile_id ?? null, read_all_history: settings.read_all_history === true,
        };
        // An optional setting shows what is stored, else the default Skyrim uses without it.
        for (const key of OPTIONAL) out[key] = typeof settings[key] === typeof DEFAULTS[key] ? settings[key] : DEFAULTS[key];
        return out;
    };
    const playthroughName = (data = state.data) => data?.playthroughs.find((p) => p.id === data.playthroughId)?.name || 'this save';
    const builtInChip = (item) => item.builtIn ? chip('is-builtin', 'Built-In', 'Ships with CHIM.') : null;
    const profileLabel = (id) => {
        if (id === null) return 'Global';
        if (state.profiles === null) return state.profileError ? 'Profile ' + id : 'Loading…';
        return state.profiles.find((p) => p.id === id)?.label ?? 'Missing profile';
    };

    // ---- Profiles: the existing catalog, page by page; a stored profile outside it stays selectable.
    const loadProfiles = async () => {
        const found = [];
        try {
            for (let offset = 0, guard = 0; guard < 40; guard++) {
                const pageData = await api('/profile?' + new URLSearchParams({limit: '50', offset: String(offset), order: 'id'}));
                if (!Array.isArray(pageData.items) || !Number.isSafeInteger(pageData.total)) throw new Error('The profile list could not be read.');
                for (const profile of pageData.items) {
                    if (!profile || !Number.isSafeInteger(profile.id)) continue;
                    const label = typeof profile.label === 'string' && profile.label !== '' ? profile.label : typeof profile.name === 'string' && profile.name !== '' ? profile.name : 'Profile ' + profile.id;
                    found.push({id: profile.id, label});
                }
                offset += pageData.items.length;
                if (pageData.items.length === 0 || offset >= pageData.total) break;
            }
            state.profiles = found;
            state.profileError = '';
        } catch (error) {
            state.profiles = null;
            state.profileError = error.message || 'unavailable';
        }
        page?.profilesChanged?.();
    };

    // ---- Navigation: every in-page link is guarded, then routed without reloading.
    const leaveOk = () => {
        if (state.saving && !window.confirm('A save is still running. Leave this page anyway? Its result will not be shown here.')) return false;
        if (page?.dirty?.() && !window.confirm('Discard your unsaved changes to ' + page.title + '?')) return false;
        return true;
    };
    const navigate = (url) => {
        if (url === location.href) return;
        if (!leaveOk()) return;
        page?.release?.();
        page?.cleanup?.();
        history.pushState(null, '', url);
        route({focus: true});
    };
    // The editor window sits beside the directory, inside the page, so the page's styles and link routing reach it.
    const pageRoot = root.closest('.narrators-page') ?? root;
    const dialog = el('dialog', {class: 'npc-editor-dialog narrators-dialog', 'aria-labelledby': 'narrators-editor-h1'});
    pageRoot.append(dialog);
    pageRoot.addEventListener('click', (event) => {
        const link = event.target.closest('a[data-nav]');
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        navigate(link.href);
    });
    window.addEventListener('popstate', () => {
        if (!leaveOk()) { history.pushState(null, '', page.url); return; }
        page?.release?.();
        page?.cleanup?.();
        route({focus: true});
    });
    window.addEventListener('beforeunload', (event) => {
        if (!state.saving && !page?.dirty?.()) return;
        event.preventDefault();
        event.returnValue = '';
    });

    const show = (kind, title, nodes, {focus = false, dirty, profilesChanged, release, cleanup} = {}) => {
        // The page being replaced stops anything it still runs (a voice preview's request, audio and blob URL).
        page?.cleanup?.();
        if (dialog.open) dialog.close();
        dialog.replaceChildren();
        page = {kind, title, url: location.href, dirty, profilesChanged, release, cleanup};
        root.replaceChildren(...nodes);
        root.removeAttribute('aria-busy');
        document.title = (kind === 'directory' || kind === 'first-use' ? 'Narrators' : title + ' · Narrators') + ' · CHIM';
        if (focus) root.querySelector('h1')?.focus();
    };
    // An editor opens in the window over the directory, which the caller has already drawn.
    const showModal = (kind, title, nodes, {focus = false, dirty, profilesChanged, release, cleanup} = {}) => {
        if (page?.kind !== 'directory') page?.cleanup?.();
        page = {kind, title, url: location.href, dirty, profilesChanged, release, cleanup};
        dialog.replaceChildren(el('div', {class: 'narrators-dialog-body'}, ...nodes));
        if (!dialog.open) dialog.showModal();
        document.title = title + ' · Narrators · CHIM';
        if (focus) dialog.querySelector('h1')?.focus();
    };
    // Close and Escape go back to the directory; unsaved changes are asked about first.
    const closeModal = () => navigate(new URL(href({playthrough: state.data?.playthroughId}), location.href).href);
    dialog.addEventListener('cancel', (event) => { event.preventDefault(); closeModal(); });
    // An ⓘ that shows its explanation on hover and keeps it as the control's description for screen readers.
    const tip = (label, hint, id) => [
        el('button', {type: 'button', class: 'npc-tip', title: hint, 'aria-label': 'About ' + label, text: 'i', onClick: (event) => event.preventDefault()}),
        el('span', {class: 'npc-tip-text', id, text: hint})];
    // One titled card, as in the NPC editor.
    const section = (title, ...body) => el('section', {class: 'npc-tab-section npc-sec'},
        el('div', {class: 'npc-tab-section-head npc-sec-head'}, el('div', {class: 'npc-sec-name'}, el('h3', {text: title}))),
        el('div', {class: 'npc-sec-body'}, ...body));
    // The editor window's header: the portrait, name and status line on the left, the actions on the right.
    const editorHead = ({name, eyebrow, meta}, ...actions) => el('header', {class: 'page-heading npc-editor-heading narrators-editor-head'},
        el('div', {class: 'npc-editor-title'},
            el('span', {class: 'narrators-portrait is-small', 'aria-hidden': 'true', text: initialOf(name)}),
            el('div', {},
                el('h1', {id: 'narrators-editor-h1', tabindex: '-1'}, el('span', {class: 'npc-editor-eyebrow', text: eyebrow}), el('span', {class: 'npc-editor-name', text: name})),
                el('p', {class: 'narrators-editor-meta'}, meta))),
        el('div', {class: 'npc-editor-actions narrators-editor-actions'}, ...actions));
    const crumbs = (current) => el('nav', {class: 'narrators-crumbs', 'aria-label': 'Breadcrumb'},
        el('ol', {}, el('li', {}, navLink(href({playthrough: state.data?.playthroughId}), 'Narrators')),
            state.data ? el('li', {class: 'narrators-crumb-playthrough'}, navLink(href({playthrough: state.data.playthroughId}), playthroughName())) : null,
            el('li', {'aria-current': 'page', text: current})));

    // ---- Route
    const route = async ({focus = false} = {}) => {
        const gen = ++state.gen;
        state.controller?.abort();
        const controller = state.controller = new AbortController();
        const query = new URLSearchParams(location.search);
        const playthrough = query.has('playthrough') ? query.get('playthrough') : null;
        const entity = query.has('entity') ? query.get('entity') : null;
        root.setAttribute('aria-busy', 'true');
        if ((playthrough !== null && !UUID.test(playthrough)) || (playthrough === null && entity !== null && entity !== 'default')) {
            state.data = null;
            return notFound('playthrough', focus);
        }
        try {
            let id = playthrough;
            if (id === null) {
                const all = readList(await api('/narrators', {signal: controller.signal}), null);
                if (gen !== state.gen) return;
                if (all.playthroughs.length === 0) {
                    state.data = null;
                    if (entity === 'default') return all.shipped ? preview(all.shipped, focus) : notFound('default', focus);
                    return firstUse(all.shipped, focus);
                }
                id = all.playthroughs[0].id;
                // The address keeps its #fragment.
                if (entity !== 'default') history.replaceState(null, '', href({playthrough: id}) + location.hash);
            }
            let data;
            try {
                data = readList(await api('/narrators?' + new URLSearchParams({playthrough_id: id}), {signal: controller.signal}), id);
            } catch (error) {
                if (error.status === 404) { if (gen === state.gen) { state.data = null; notFound('playthrough', focus); } return; }
                throw error;
            }
            // Saves are named as on every other page (save name, else character name); the server's list names them by ID.
            if (window.SaveLabel) {
                const saves = await window.SaveLabel.load(API);
                if (gen !== state.gen) return;
                for (const p of data.playthroughs) if (saves.has(p.id)) p.name = window.SaveLabel.chip(saves.get(p.id));
            }
            if (gen !== state.gen) return;
            state.data = data;
            if (entity === null) return directory(focus);
            const builtIn = entity === 'default' ? data.items.find((n) => n.builtIn) : null;
            const item = entity !== 'new' && UUID.test(entity) ? data.items.find((n) => n.id === entity) : null;
            if (entity !== 'new' && !builtIn && !item) return notFound(entity === 'default' ? 'default' : 'entity', focus);
            // The editor window opens over the directory.
            directory(false);
            if (entity === 'new') return editor(null, focus);
            if (builtIn) {
                // The preview link, once a playthrough exists, opens that playthrough's own built-in record.
                history.replaceState(null, '', href({playthrough: id, entity: builtIn.id}) + location.hash);
                return editor(builtIn, focus);
            }
            return editor(item, focus);
        } catch (error) {
            if (error.name === 'AbortError' || gen !== state.gen) return;
            show('error', 'Narrators', [
                el('header', {class: 'page-header chim-page-head narration-head narrators-head'}, el('h1', {class: 'chim-page-head-title narration-head-title', tabindex: '-1', text: 'Narrators'})),
                el('section', {class: 'connector-card narrators-empty is-error', role: 'alert'},
                    el('h2', {class: 'connector-title', text: 'Narrators could not be loaded'}),
                    el('p', {text: explain(error)}),
                    el('button', {type: 'button', onClick: () => route({focus: true}), text: 'Try again'})),
            ], {focus});
        }
    };

    const refreshProfileLabels = () => {
        for (const node of root.querySelectorAll('[data-profile-id]')) node.textContent = profileLabel(node.dataset.profileId === '' ? null : Number(node.dataset.profileId));
    };
    // One narrator card: the directory's, and the shipped preview's on a fresh install.
    const narratorCard = (item, url, chips) => {
        const s = values(item.settings);
        const excerpt = s.personality.trim() || s.style.trim();
        return el('div', {class: 'npc-card-wrap'}, el('a', {class: 'npc-card narrators-card', href: url, 'data-nav': '', 'data-entity-id': item.id},
            el('div', {class: 'npc-title'}, el('span', {class: 'npc-title-left'}, el('span', {class: 'npc-name', text: s.name || 'Unnamed narrator'}))),
            el('div', {class: 'npc-divider'}),
            el('div', {class: 'npc-fields'},
                el('p', {class: 'npc-line'}, el('span', {class: 'npc-muted', text: 'Profile: '}), el('span', {'data-profile-id': s.profile_id ?? '', text: profileLabel(s.profile_id)})),
                el('p', {class: 'npc-line'}, el('span', {class: 'npc-muted', text: 'Voice: '}), s.voice || 'Not set'),
                excerpt ? el('p', {class: 'npc-line narrators-excerpt', text: excerpt}) : null),
            el('div', {class: 'narrators-chips'}, chips)));
    };

    const firstUse = (shipped, focus) => {
        const head = el('header', {class: 'page-header chim-page-head narration-head narrators-head'}, el('h1', {class: 'chim-page-head-title narration-head-title', tabindex: '-1', text: 'Narrators'}),
            shipped ? el('p', {class: 'chim-page-head-note narration-head-note', text: 'Load a Skyrim save with CHIM running to edit your lead voice and invite others into the chorus'}) : null);
        if (!shipped) {
            return show('first-use', 'Narrators', [head,
                el('section', {class: 'connector-card narrators-empty', 'aria-labelledby': 'narrators-empty-title'},
                    el('span', {class: 'narrators-empty-icon', 'aria-hidden': 'true', text: '🗣️'}),
                    el('h2', {class: 'connector-title', id: 'narrators-empty-title', text: 'No Saves Yet'}),
                    el('p', {text: 'Load a save in Skyrim with CHIM running once. It then appears here, and you can create narrators for it.'}))], {focus});
        }
        show('first-use', 'Narrators', [head,
            el('section', {class: 'narrators-section', 'aria-labelledby': 'narrators-list-title'},
                el('h2', {class: 'narrators-section-title visually-hidden', id: 'narrators-list-title', text: 'Shipped narrator'}),
                el('div', {class: 'npc-grid narrators-grid'}, narratorCard(shipped, href({entity: 'default'}), [builtInChip(shipped), chip('is-muted', 'Preview')]))),
        ], {focus, profilesChanged: refreshProfileLabels});
    };

    // ---- Shipped narrator preview (no playthrough yet): read-only, with nothing to save.
    const preview = (item, focus) => {
        const s = values(item.settings);
        const name = s.name || 'The Narrator';
        const row = (label, value) => [el('dt', {text: label}), el('dd', {}, value.trim() ? value : el('span', {class: 'narrators-unset', text: 'Not set'}))];
        show('preview', name, [
            crumbs(name),
            el('header', {class: 'page-heading narrators-editor-head'},
                el('div', {class: 'narrators-editor-title'},
                    el('h1', {tabindex: '-1', text: name}),
                    el('div', {class: 'narrators-chips'}, builtInChip(item), chip('is-muted', 'Preview')))),
            el('section', {class: 'connector-card narrators-guide', 'aria-labelledby': 'narrators-guide-title'},
                el('h2', {class: 'connector-title', id: 'narrators-guide-title', text: 'Ships with CHIM'}),
                el('p', {text: 'Every new save starts with this narrator. Nothing can be changed here yet: once Skyrim loads a save with CHIM running, that save gets its own copy, which you edit and save like any other narrator.'})),
            el('section', {class: 'connector-card narrators-readonly', 'aria-labelledby': 'narrators-ro-title'},
                el('h2', {class: 'connector-title', id: 'narrators-ro-title', text: 'Character'}),
                el('dl', {class: 'narration-dl'},
                    el('dt', {text: 'Profile'}), el('dd', {'data-profile-id': s.profile_id ?? ''}, profileLabel(s.profile_id)),
                    row('Voice ID', s.voice),
                    el('dt', {text: 'Shared history'}), el('dd', {text: s.read_all_history ? 'Reads other narrators’ conversations' : 'Off'}),
                    row('Personality', s.personality), row('Background', s.background), row('Speech style', s.style))),
        ], {focus, profilesChanged: refreshProfileLabels});
    };

    const notFound = (what, focus) => {
        const back = state.data && what !== 'playthrough' ? href({playthrough: state.data.playthroughId}) : href();
        const title = what === 'playthrough' ? 'Save Not Found' : 'Narrator not found';
        show('not-found', title, [
            what !== 'playthrough' ? crumbs('Not found') : null,
            el('section', {class: 'connector-card narrators-empty is-error', 'aria-labelledby': 'narrators-nf-title'},
                el('h1', {class: 'connector-title', id: 'narrators-nf-title', tabindex: '-1', text: title}),
                el('p', {text: what === 'default'
                    ? (state.data ? playthroughName() + ' has no built-in narrator.' : 'This server did not send a built-in narrator.')
                    : what === 'entity'
                    ? 'This link names no narrator in ' + playthroughName() + '. It may belong to another save.'
                    : 'This link names no save on this server.'}),
                navLink(back, 'Back to Narrators', {class: 'button'})),
        ].filter(Boolean), {focus});
    };

    // ---- Directory
    // The letter, Show filters, search and selection live in state, so a redraw after a save keeps them.
    const SHOW_FILTERS = [['active', '★', 'Lead Voice'], ['conversation', '💬', 'In The Chorus'], ['builtIn', '🏛', 'Built-In'],
        ['created', '✍', 'Created Here'], ['voice', '🔊', 'Own Voice'], ['retired', '🗄', 'Retired']];
    const EXPORT_FORMAT = 'chim-narrators';
    const IMPORT_BYTES_MAX = 1024 * 1024;
    // The letter a card's portrait shows: the name's first letter, after a leading "The".
    const initialOf = (name) => (name.trim().replace(/^the\s+/i, '').charAt(0) || '?').toUpperCase();
    const syncText = (item) => {
        if (DRAFT_CHIPS[item.draftStatus]) return DRAFT_CHIPS[item.draftStatus][1];
        if (state.data?.observed && (item.observedRevision === item.revision || item.branchSynced)) return 'Confirmed by Skyrim';
        return '';
    };

    // Export: the chosen narrators' settings as one JSON file. Profiles go by name, since their numbers differ per server.
    const exportNarrators = (items) => {
        const narrators = items.map((item) => {
            const {profile_id: profileId, ...settings} = values(item.settings);
            return {...settings, profile: profileId === null ? null : state.profiles?.find((p) => p.id === profileId)?.label ?? null};
        });
        const blob = new Blob([JSON.stringify({format: EXPORT_FORMAT, version: 1, narrators}, null, 2)], {type: 'application/json'});
        const url = URL.createObjectURL(blob);
        const single = narrators.length === 1 ? narrators[0].name.trim().replace(/[^\p{L}\p{N}]+/gu, '-').replace(/^-|-$/g, '') : '';
        const link = el('a', {href: url, download: (single || 'narrators') + '.json', hidden: true});
        document.body.append(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 0);
        announce('Exported ' + narrators.length + (narrators.length === 1 ? ' narrator.' : ' narrators.'));
    };
    // Import: reads an exported file back into narrator settings. Only known settings are kept; a value of the wrong
    // type falls back to its default, and a profile name this server does not have becomes the server default.
    const readImport = (text) => {
        let file;
        try { file = JSON.parse(text); } catch { throw new Error('This file is not a narrator export.'); }
        const list = file && typeof file === 'object' && file.format === EXPORT_FORMAT && Array.isArray(file.narrators) ? file.narrators : null;
        if (!list || list.length === 0) throw new Error('This file is not a narrator export.');
        if (list.length > 32) throw new Error('This file holds more than 32 narrators, more than a save can hold.');
        return list.map((entry) => {
            if (!entry || typeof entry !== 'object' || typeof entry.name !== 'string' || entry.name.trim() === '') throw new Error('A narrator in this file has no name.');
            const out = {};
            for (const key of Object.keys(TEXTS)) out[key] = typeof entry[key] === 'string' ? entry[key] : '';
            out.read_all_history = entry.read_all_history === true;
            for (const key of OPTIONAL) out[key] = typeof entry[key] === typeof DEFAULTS[key] ? entry[key] : DEFAULTS[key];
            for (const [key, spec] of Object.entries(NUMBERS)) if (!Number.isSafeInteger(out[key]) || out[key] < spec.min || out[key] > spec.max) out[key] = DEFAULTS[key];
            if (!BOOK_MODES.some(([mode]) => mode === out.book_mode)) out.book_mode = DEFAULTS.book_mode;
            out.profile_id = typeof entry.profile === 'string' ? state.profiles?.find((p) => p.label === entry.profile)?.id ?? null : null;
            return out;
        });
    };
    // One narrator opens in the New narrator editor to check before saving; several are created straight away, after a confirm.
    const importFile = async (file) => {
        const data = state.data;
        if (!file || !data) return;
        let narrators;
        try {
            if (file.size > IMPORT_BYTES_MAX) throw new Error('This file is too large to be a narrator export.');
            narrators = readImport(await file.text());
        } catch (error) {
            state.flash = ['error', 'Not imported: ' + error.message];
            return directory(false);
        }
        if (narrators.length === 1) {
            state.copy = narrators[0];
            return navigate(new URL(href({playthrough: data.playthroughId, entity: 'new'}), location.href).href);
        }
        if (!window.confirm('Create ' + narrators.length + ' narrators in ' + playthroughName(data) + ' from this file?')) return;
        state.saving = true;
        const failed = [];
        for (const settings of narrators) {
            const sent = {...settings};
            for (const key of OPTIONAL) if (Object.is(sent[key], DEFAULTS[key])) delete sent[key];
            try {
                await api('/narrators', {body: {playthrough_id: data.playthroughId, narrator_id: null, expected_revision: null, settings: sent, request_id: uuid()}});
            } catch (error) {
                failed.push(settings.name + ': ' + explain(error));
            }
        }
        state.saving = false;
        const made = narrators.length - failed.length;
        state.flash = failed.length
            ? ['error', 'Created ' + made + ' of ' + narrators.length + ' narrators. Not created: ' + failed.join(' ')]
            : ['ok', 'Created ' + made + ' narrators. Load your save to sync them.'];
        route({focus: false});
    };

    const directory = (focus) => {
        const data = state.data;
        const filters = state.filters;
        const importInput = el('input', {type: 'file', accept: '.json,application/json', hidden: true, onChange: (event) => importFile(event.target.files[0])});
        const tools = el('div', {class: 'chim-page-head-actions narrators-head-tools'});
        if (data.playthroughs.length > 1) {
            const select = el('select', {id: 'narrators-playthrough', 'aria-label': 'Save'},
                data.playthroughs.map((p) => el('option', {value: p.id, text: p.name})));
            select.value = data.playthroughId;
            select.addEventListener('change', () => { state.selected.clear(); navigate(new URL(href({playthrough: select.value}), location.href).href); });
            tools.append(el('label', {for: 'narrators-playthrough', text: 'Save'}), select);
        } else {
            tools.append(el('span', {class: 'narrators-playthrough-name'}, el('span', {class: 'narrators-label', text: 'Save'}), ' ', playthroughName()));
        }
        const newLink = () => navLink(href({playthrough: data.playthroughId, entity: 'new'}), '+ New Narrator', {class: 'button btn-primary narrators-new'});
        tools.append(importInput, el('button', {type: 'button', text: 'Import', title: 'Add narrators from a file exported on this or another server', onClick: () => importInput.click()}), newLink());
        const head = el('header', {class: 'page-header chim-page-head narration-head narrators-head'},
            el('h1', {class: 'chim-page-head-title narration-head-title', tabindex: '-1', text: 'Narrators'}),
            el('p', {class: 'chim-page-head-note narration-head-note', text: 'Your lead voice answers you, reads books and comments on events. Others in the chorus can join in after a reply'}),
            tools);
        const active = data.items.filter((n) => !n.retired);
        const prefs = data.prefs;
        const queued = active.find((n) => n.id === prefs.pending);
        const primary = (prefs.pending_elsewhere ? null : queued) ?? active.find((n) => n.id === data.selectedId) ?? (!data.observed ? active.find((n) => n.builtIn) : null);
        const included = active.filter((n) => n !== primary && prefs.included.includes(n.id)).map((n) => n.id);
        const notice = el('p', {role: 'status', class: 'hint narrators-directory-notice', hidden: true});
        if (state.flash) {
            notice.textContent = state.flash[1];
            notice.classList.toggle('is-error', state.flash[0] === 'error');
            notice.hidden = false;
            state.flash = null;
        }
        // The page redraws with its filters and selection kept, then puts focus back on the control that was used.
        const redraw = (selector) => {
            directory(false);
            if (selector) root.querySelector(selector)?.focus({preventScroll: true});
        };
        // Participation is saved immediately.
        const saveGroup = async (patch) => {
            if (state.saving) return;
            state.saving = true;
            const controls = root.querySelectorAll('.narrators-card-foot button, .narrators-card-foot input, .narrators-bulk button');
            const disabled = new Set([...controls].filter(control => control.disabled));
            controls.forEach((control) => { control.disabled = true; });
            try {
                const body = {action: 'conversation', playthrough_id: data.playthroughId, target_id: data.targetId,
                    revision: prefs.revision, included, chance: prefs.chance, limit: prefs.limit, automatic: prefs.automatic ?? 'lead', ...patch};
                const result = await api('/narrators', {body});
                data.prefs = result.preferences;
                if (state.data === data && root.contains(notice)) {
                    directory(false);
                    announce('Narrator settings saved.');
                    if (patch.active) root.querySelector('.narrators-card.is-active .narrators-name')?.focus({preventScroll: true});
                }
            } catch (error) {
                notice.textContent = explain(error);
                notice.classList.add('is-error');
                notice.hidden = false;
                controls.forEach((control) => { control.disabled = disabled.has(control); });
                root.querySelectorAll('[data-included]').forEach((input) => { input.checked = included.includes(input.dataset.included); });
            } finally {
                state.saving = false;
            }
        };

        // Filtering: the letter, profile and Show filters narrow the narrators.
        const narrowing = SHOW_FILTERS.map(([key]) => key).filter((key) => filters.show.has(key) && key !== 'retired');
        const query = filters.query.trim().toLowerCase();
        const matches = (name, profileId, fullText) => {
            if (filters.letter && !name.trim().toUpperCase().startsWith(filters.letter)) return false;
            if (filters.profile !== '' && filters.profile !== String(profileId ?? 'default')) return false;
            return query === '' || (filters.everything ? fullText : name).toLowerCase().includes(query);
        };
        const narratorShown = (item) => {
            const s = values(item.settings);
            if (item.retired && !filters.show.has('retired')) return false;
            if (!matches(s.name, s.profile_id, [s.name, s.voice, s.personality, s.background, s.style, s.prompt_head, s.goals].join('\n'))) return false;
            const checks = {active: item === primary, conversation: item === primary || included.includes(item.id), builtIn: item.builtIn,
                created: item.origin === 'created', voice: s.voice.trim() !== ''};
            return narrowing.every((key) => checks[key]);
        };
        const listed = [...data.items.filter(narratorShown)].sort((a, b) => Number(b === primary) - Number(a === primary));
        // A click anywhere on a card opens its editor, except on the card's own controls.
        const openOnClick = (cardNode, url) => {
            cardNode.addEventListener('click', (event) => {
                if (event.defaultPrevented || event.button !== 0 || event.target.closest('a, button, input, label, select, textarea, summary')) return;
                if (window.getSelection()?.toString()) return;
                navigate(new URL(url, location.href).href);
            });
            return cardNode;
        };
        // A selection only ever holds narrators that are still listed.
        for (const id of state.selected) if (!listed.some((n) => n.id === id && !n.retired)) state.selected.delete(id);
        const picked = listed.filter((n) => state.selected.has(n.id));

        const card = (item) => {
            const s = values(item.settings);
            const name = s.name || 'Unnamed narrator';
            const url = href({playthrough: data.playthroughId, entity: item.id});
            const selected = item === primary;
            const sync = syncText(item);
            const excerpt = s.personality.trim() || s.style.trim();
            const foot = el('div', {class: 'narrators-card-foot'});
            if (item.retired) {
                foot.append(el('span', {class: 'narrators-card-state is-muted', text: 'Retired'}), navLink(url, 'View', {class: 'button'}));
            } else if (selected) {
                foot.append(el('span', {class: 'narrators-card-state', text: 'Lead Voice'}), navLink(url, 'Edit', {class: 'button'}));
            } else {
                foot.append(
                    el('label', {class: 'narrators-include'},
                        el('input', {type: 'checkbox', 'data-included': item.id, checked: included.includes(item.id),
                            onChange: (e) => saveGroup({included: e.target.checked ? [...included, item.id] : included.filter((id) => id !== item.id)})}),
                        'In the chorus'),
                    el('button', {type: 'button', text: 'Make active', onClick: () => saveGroup({active: item.id})}),
                    navLink(url, 'Edit', {class: 'button'}));
            }
            const pick = item.retired ? null : el('label', {class: 'narrators-pick', title: 'Select ' + name},
                el('input', {type: 'checkbox', 'data-pick': item.id, 'aria-label': 'Select ' + name, checked: state.selected.has(item.id), onChange: (e) => {
                    if (e.target.checked) state.selected.add(item.id); else state.selected.delete(item.id);
                    redraw('[data-pick="' + item.id + '"]');
                }}));
            return el('div', {class: 'npc-card-wrap'},
                openOnClick(el('article', {class: 'npc-card narrators-card is-openable' + (selected ? ' is-active' : '') + (state.selected.has(item.id) ? ' is-picked' : '') + (item.retired ? ' is-retired' : ''), 'data-entity-id': item.id},
                    pick,
                    el('div', {class: 'npc-title'}, el('span', {class: 'npc-title-left'}, navLink(url, name, {class: 'npc-name narrators-name'}))),
                    el('div', {class: 'npc-divider'}),
                    el('div', {class: 'narrators-card-body'},
                        el('div', {class: 'npc-fields'},
                            el('p', {class: 'npc-line'}, el('span', {class: 'npc-muted', text: 'Profile: '}), el('span', {'data-profile-id': s.profile_id ?? '', text: profileLabel(s.profile_id)})),
                            el('p', {class: 'npc-line'}, el('span', {class: 'npc-muted', text: 'Voice: '}), s.voice || 'Connector default'),
                            item.builtIn || sync || item === queued ? el('p', {class: 'npc-line'}, el('span', {class: 'npc-muted', text: 'Status: '}),
                                [item.builtIn ? 'Built-In' : '', item === queued ? (prefs.pending_elsewhere ? 'Pending on another save' : 'Switching at next load') : '', sync].filter(Boolean).join(' · ')) : null,
                            excerpt ? el('p', {class: 'npc-line narrators-excerpt', text: excerpt}) : null),
                        el('span', {class: 'narrators-portrait', 'aria-hidden': 'true', text: initialOf(name)})),
                    foot), url));
        };
        // Toolbar: Filter by name, Show filters and profile, then bulk selection and search, like CHIM NPCs.
        const letters = el('div', {class: 'npc-alphabet', role: 'group', 'aria-label': 'Filter by first letter'},
            ['', ...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'].map((letter) => el('button', {type: 'button', 'data-letter': letter, 'aria-pressed': String(filters.letter === letter), text: letter || 'All',
                onClick: () => { filters.letter = letter; redraw('[data-letter="' + letter + '"]'); }})));
        const profileIds = [...new Set([...data.items.map((n) => values(n.settings).profile_id)].map((id) => String(id ?? 'default')))];
        const profileSelect = el('select', {id: 'narrators-profile-filter', 'aria-label': 'Profile'},
            el('option', {value: '', text: 'All Profiles'}),
            profileIds.map((id) => el('option', {value: id, 'data-profile-id': id === 'default' ? '' : id, text: profileLabel(id === 'default' ? null : Number(id))})));
        profileSelect.value = profileIds.includes(filters.profile) ? filters.profile : '';
        profileSelect.addEventListener('change', () => { filters.profile = profileSelect.value; redraw('#narrators-profile-filter'); });
        const retiredCount = data.items.length - active.length;
        const showPills = SHOW_FILTERS.filter(([key]) => key !== 'retired' || retiredCount).map(([key, , label]) =>
            el('label', {class: 'npc-pill'},
                el('input', {type: 'checkbox', 'data-show': key, checked: filters.show.has(key), onChange: (e) => {
                    if (e.target.checked) filters.show.add(key); else filters.show.delete(key);
                    redraw('[data-show="' + key + '"]');
                }}),
                key === 'retired' ? label + ' (' + retiredCount + ')' : label));
        const search = el('input', {type: 'search', id: 'narrators-search', placeholder: 'Search narrators…', 'aria-label': 'Search narrators', value: filters.query});
        const everything = el('input', {type: 'checkbox', checked: filters.everything});
        const selectable = listed.filter((n) => !n.retired);
        const toolbar = el('div', {class: 'panel npc-toolbar narrators-toolbar'},
            el('div', {class: 'npc-library-filters'},
                el('div', {class: 'npc-library-filter'}, el('span', {class: 'npc-library-label', text: 'Filter by name:'}), el('div', {class: 'npc-library-pills'}, letters)),
                el('div', {class: 'npc-library-filter'}, el('span', {class: 'npc-library-label', text: 'Show:'}),
                    el('div', {class: 'npc-library-pills'}, el('label', {class: 'npc-pill narrators-profile-pill'}, profileSelect), showPills))),
            el('form', {class: 'npc-library-actions', role: 'search', onSubmit: (event) => {
                event.preventDefault();
                filters.query = search.value;
                filters.everything = everything.checked;
                redraw('#narrators-search');
            }},
                el('button', {type: 'button', text: picked.length === selectable.length && selectable.length ? 'Clear selection' : 'Select all shown', disabled: selectable.length === 0, onClick: () => {
                    if (picked.length === selectable.length) state.selected.clear(); else for (const n of selectable) state.selected.add(n.id);
                    redraw('.narrators-toolbar .npc-library-actions > button');
                }}),
                el('div', {class: 'npc-search'}, el('label', {}, search), el('button', {type: 'submit', text: 'Search'}),
                    el('label', {class: 'npc-search-scope'}, everything, 'Search all text'))));

        // Bulk actions on the selected narrators. Retire skips the built-in narrator, which cannot be retired.
        const retireMany = async () => {
            const targets = picked.filter((n) => !n.builtIn);
            if (state.saving || targets.length === 0) return;
            if (!window.confirm('Retire ' + targets.length + (targets.length === 1 ? ' narrator' : ' narrators') + '? They are hidden here, and the next load of this save leaves them out. Older saves keep them.')) return;
            state.saving = true;
            const failed = [];
            for (const item of targets) {
                try {
                    await api('/narrators', {body: {playthrough_id: data.playthroughId, narrator_id: item.id, expected_revision: item.revision, action: 'retire'}});
                } catch (error) {
                    failed.push((values(item.settings).name || 'Unnamed narrator') + ': ' + explain(error));
                }
            }
            state.saving = false;
            state.selected.clear();
            state.flash = failed.length ? ['error', 'Not retired: ' + failed.join(' ')] : ['ok', 'Retired ' + targets.length + (targets.length === 1 ? ' narrator.' : ' narrators.')];
            route({focus: false});
        };
        const joinable = picked.filter((n) => n !== primary).map((n) => n.id);
        const bulk = picked.length ? el('div', {class: 'narrators-bulk', role: 'group', 'aria-label': 'Selected narrators'},
            el('strong', {text: picked.length + ' selected'}),
            el('button', {type: 'button', text: 'Add to the chorus', disabled: joinable.every((id) => included.includes(id)),
                onClick: () => saveGroup({included: [...new Set([...included, ...joinable])]})}),
            el('button', {type: 'button', text: 'Leave the chorus', disabled: !joinable.some((id) => included.includes(id)),
                onClick: () => saveGroup({included: included.filter((id) => !joinable.includes(id))})}),
            el('button', {type: 'button', text: 'Export', onClick: () => exportNarrators(picked)}),
            el('button', {type: 'button', class: 'btn-danger', text: 'Retire…', disabled: picked.every((n) => n.builtIn), onClick: retireMany}),
            el('button', {type: 'button', class: 'narrators-bulk-clear', text: 'Clear selection', onClick: () => { state.selected.clear(); redraw('#narrators-search'); }})) : null;
        const total = data.items.filter((n) => !n.retired || filters.show.has('retired')).length;
        const status = el('div', {class: 'npc-list-status'},
            el('p', {class: 'npc-list-summary'}, el('span', {class: 'npc-glyph', 'aria-hidden': 'true', text: '🗣️ '}), 'Showing ',
                el('strong', {text: String(listed.length)}), ' of ', el('strong', {text: String(total)}), ' narrators'));

        const sections = [head, notice];
        if (data.items.length === 0) {
            sections.push(el('section', {class: 'connector-card narrators-empty', 'aria-labelledby': 'narrators-empty-title'},
                el('span', {class: 'narrators-empty-icon', 'aria-hidden': 'true', text: '🗣️'}),
                el('h2', {class: 'connector-title', id: 'narrators-empty-title', text: 'No narrators yet'}),
                el('p', {text: data.observed ? 'Create the first narrator for ' + playthroughName() + ', or import one.'
                    : 'Create one now. Narrators already in your saves appear after the next load.'}),
                newLink()));
        } else {
            sections.push(toolbar, bulk ?? status);
            sections.push(el('section', {class: 'narrators-section', 'aria-labelledby': 'narrators-list-title'},
                el('h2', {class: 'visually-hidden', id: 'narrators-list-title', text: 'Narrators'}),
                listed.length ? el('div', {class: 'npc-grid narrators-grid'}, listed.map(card))
                    : el('p', {class: 'hint narrators-none', text: 'No narrators match these filters.'})));
        }
        sections.push(el('p', {class: 'hint', text: 'The lead voice and the narrators in the chorus share recent dialogue with their AI providers. Changes reach Skyrim when your save loads.'}));
        show('directory', 'Narrators', sections, {
            focus,
            profilesChanged: refreshProfileLabels,
        });
    };

    // ---- Voice preview (Saved narrator; never part of the narrator form or its save)
    //
    // Contract (voice-contract.md; only readReadiness, VOICE_CODES and voiceError read the answers):
    //   GET  {root}/tts/narrator-preview?playthrough_id&narrator_id => {previewable, code?, connector: {label, status} | null,
    //        voice: {id, source: 'saved' | 'provider_default', mapped: bool | null}, voice_filter_presets?: [{id, label, description}]}.
    //        Reads saved settings only; no provider call.
    //   POST {root}/tts/narrator-preview {playthrough_id, narrator_id, text[, voice_filter_preset]} with the same-origin
    //        header => audio/wav. The filter is only auditioned: it is sent only when one other than "none" is chosen.
    // Voice and profile always come from the saved narrator on the server: the body never names a voice, connector,
    // character, checkpoint or branch. The GET runs once per opened narrator, when General is shown; the POST only on Preview.
    const VOICE_MAX = 300;
    const VOICE_MARKER = 'voice-preview';
    const VOICE_BYTES_MAX = 8 * 1024 * 1024;
    const VOICE_TIMEOUT_MS = 45000;
    const VOICE_SAMPLE = 'This is the narrator’s voice. Only you can hear me.';
    const VOICE_CODES = {
        no_connector: 'This narrator’s profile has no voice connector. Choose a profile with one, or set a default NPC voice connector.',
        connector_unusable: 'The voice connector of this narrator’s profile is not ready, for example its API key is missing. Fix it in Connectors.',
        connector_missing: 'This narrator’s voice connector could not be found. Check its profile in Connectors.',
        provider_failed: 'The voice service could not make this preview.',
        filter_failed: 'The server could not apply the preview filter.',
        unknown_voice_filter: 'This preview filter is no longer available.',
        length_required: 'The sample could not be read. Try again.',
        unknown_narrator: 'This narrator is not saved on the server, so it has no voice to preview yet.',
        unknown_playthrough: 'This save is no longer on the server.',
        busy: 'Another voice preview is running. Try again in a moment.',
        invalid_input: 'The sample line could not be used. Use 1 to 300 characters on one line.',
        too_large: 'The sample line is too long.',
        invalid_origin: 'The server refused this preview because it did not come from this page’s own address. Reload the page from the address bar, then try again.',
        forbidden: 'This browser is not signed in. Sign in through the web server, or open Chim at localhost on the computer that runs the server, to preview this voice.',
    };
    const VOICE_STATUS = {
        400: VOICE_CODES.invalid_input, 403: VOICE_CODES.forbidden, 404: 'This narrator or save is no longer on the server.',
        409: VOICE_CODES.busy, 413: VOICE_CODES.too_large, 429: 'Voice previews are busy or rate limited. Try again in a moment.',
        502: 'The voice service could not make this preview.', 503: 'Voice preview is not available right now. Check this narrator’s voice connector.',
        504: 'The voice service took too long to answer.',
    };
    const voiceError = (status, code) => VOICE_CODES[code] ?? VOICE_STATUS[status] ?? 'Voice preview failed (HTTP ' + status + ').';
    const readReadiness = (value) => {
        if (!value || typeof value !== 'object' || typeof value.previewable !== 'boolean') return null;
        const connector = value.connector && typeof value.connector === 'object' ? value.connector : null;
        const voice = value.voice && typeof value.voice === 'object' ? value.voice : {};
        const voiceId = typeof voice.id === 'string' ? voice.id.trim() : '';
        // The filter catalogue is optional; one that cannot be read is left out, and then no filter is offered or sent.
        const list = value.voice_filter_presets;
        const presets = Array.isArray(list) && list.length <= 64 && list.every((f) => f && typeof f === 'object' && typeof f.id === 'string' && /^[a-z0-9_]{1,64}$/.test(f.id))
            ? list.map((f) => ({id: f.id, label: typeof f.label === 'string' && f.label.trim() !== '' ? f.label.trim() : f.id, description: typeof f.description === 'string' ? f.description : ''}))
            : null;
        return {presets,
            previewable: value.previewable, code: typeof value.code === 'string' ? value.code : '',
            // A label only: connector record IDs are never shown.
            connectorLabel: connector && typeof connector.label === 'string' && connector.label.trim() !== '' ? connector.label.trim() : null,
            connectorStatus: connector ? (typeof connector.status === 'string' ? connector.status : 'ready') : 'missing',
            voiceId, providerDefault: voice.source === 'provider_default' || voiceId === '', mapped: typeof voice.mapped === 'boolean' ? voice.mapped : null,
        };
    };
    const trimLine = (text) => text.replace(/^[\s\p{Z}]+|[\s\p{Z}]+$/gu, '');
    const isWav = (buffer) => {
        if (buffer.byteLength < 12) return false;
        const b = new Uint8Array(buffer, 0, 12);
        const tag = (at) => String.fromCharCode(b[at], b[at + 1], b[at + 2], b[at + 3]);
        return tag(0) === 'RIFF' && tag(8) === 'WAVE';
    };

    const voicePanel = (playthroughId, narratorId) => {
        const v = {gen: 0, loaded: false, ready: null, readyState: 'idle', readyError: '', readyController: null, controller: null, timer: 0,
            busy: false, url: null, clipText: null, block: '', gone: false};
        const preview = el('button', {type: 'button', id: 'narrators-voice-play', class: 'save-button', 'aria-describedby': 'narrators-voice-block', text: 'Preview voice'});
        const stop = el('button', {type: 'button', id: 'narrators-voice-stop', text: 'Stop', disabled: true});
        const sample = el('textarea', {id: 'narrators-voice-sample', rows: '2', spellcheck: 'true', autocomplete: 'off', 'aria-describedby': 'narrators-voice-count narrators-voice-cost'});
        sample.value = VOICE_SAMPLE;
        const count = el('span', {class: 'narration-count', id: 'narrators-voice-count'});
        const connectorDd = el('dd', {id: 'narrators-voice-connector'});
        const voiceDd = el('dd', {id: 'narrators-voice-voice'});
        const info = el('dl', {class: 'narration-dl narrators-voice-info', id: 'narrators-voice-info', 'aria-busy': 'false'},
            el('dt', {text: 'Voice Connector'}), connectorDd, el('dt', {text: 'Voice'}), voiceDd);
        const readyNote = el('p', {class: 'hint narrators-voice-ready', id: 'narrators-voice-ready', hidden: true});
        const retry = el('button', {type: 'button', id: 'narrators-voice-retry', text: 'Check again', hidden: true, onClick: () => loadReady()});
        const block = el('p', {class: 'hint narrators-voice-block', id: 'narrators-voice-block'});
        const status = el('p', {class: 'narrators-voice-status', id: 'narrators-voice-status', role: 'status', 'aria-live': 'polite'});
        const alert = el('p', {class: 'narrators-voice-alert', id: 'narrators-voice-alert', role: 'alert', tabindex: '-1', hidden: true});
        const filter = el('select', {id: 'narrators-voice-filter', 'aria-describedby': 'narrators-voice-filter-hint'});
        const filterHint = el('p', {class: 'hint', id: 'narrators-voice-filter-hint'});
        const filterRow = el('div', {class: 'narrators-field narrators-voice-filter', hidden: true},
            el('label', {for: 'narrators-voice-filter', text: 'Preview Filter'}), filter, filterHint);
        const audio = el('audio', {id: 'narrators-voice-audio', controls: true, preload: 'none', hidden: true, 'aria-label': 'Voice preview audio'});
        const section = el('section', {class: 'npc-tab-section npc-sec narrators-voice', id: 'narrators-voice', 'aria-labelledby': 'narrators-voice-title'},
            el('div', {class: 'npc-tab-section-head npc-sec-head'}, el('div', {class: 'npc-sec-name'}, el('h3', {id: 'narrators-voice-title', text: 'Voice Preview'}))),
            el('div', {class: 'npc-sec-body'},
                el('p', {class: 'hint', id: 'narrators-voice-cost', text: 'Plays the sample line. Paid voice services may charge for it, even if you press Stop.'}),
                info, readyNote, retry,
                el('div', {class: 'narrators-field'}, el('label', {for: 'narrators-voice-sample', text: 'Sample Line'}), sample,
                    el('div', {class: 'narrators-field-foot'}, count)),
                filterRow,
                el('div', {class: 'narrators-voice-actions'}, preview, stop),
                block, status, alert, audio));

        const sampleText = () => trimLine(sample.value);
        const chosenFilter = () => (filterRow.hidden || filter.value === 'none' || filter.value === '' ? null : filter.value);
        const takeAsked = () => JSON.stringify([sampleText(), chosenFilter()]);
        const describeFilter = () => {
            const f = (v.ready?.presets ?? []).find((p) => p.id === filter.value);
            // The "none" preset's own description repeats the line above, so it is shown only for a real filter.
            if (filter.value === 'none') filterHint.textContent = 'In game this narrator speaks without a filter.';
            else filterHint.textContent = 'Only for this preview: in game this narrator speaks without a filter.' + (f?.description ? ' ' + f.description : '');
        };
        const fillFilters = (presets) => {
            filterRow.hidden = presets === null;
            if (presets === null) { filter.replaceChildren(); return; }
            const options = presets.some((f) => f.id === 'none') ? presets : [{id: 'none', label: 'None', description: ''}, ...presets];
            filter.replaceChildren(...options.map((f) => el('option', {value: f.id, text: f.label})));
            filter.value = 'none';
            describeFilter();
        };
        const sampleProblem = () => {
            const length = [...sampleText()].length;
            if (length === 0) return 'Type a sample line to preview.';
            if (length > VOICE_MAX) return 'Shorten the sample line to ' + VOICE_MAX + ' characters.';
            if (/[^\P{Cc}\t\n]/u.test(sampleText())) return 'The sample line contains a character that cannot be spoken.';
            return '';
        };
        // Stop is the only control that disables itself under the user: focus then moves to Preview, or the sample line.
        const keepFocus = (wasOnStop) => {
            if (!wasOnStop || !stop.disabled || v.gone) return;
            (preview.disabled ? sample : preview).focus();
        };
        const render = () => {
            const length = [...sampleText()].length;
            count.textContent = length + ' / ' + VOICE_MAX;
            count.classList.toggle('is-over', length > VOICE_MAX);
            sample.setAttribute('aria-invalid', length > VOICE_MAX ? 'true' : 'false');
            info.setAttribute('aria-busy', v.readyState === 'loading' ? 'true' : 'false');
            const r = v.ready;
            if (v.readyState === 'loading') { connectorDd.textContent = 'Checking…'; voiceDd.textContent = 'Checking…'; }
            else if (r && r.connectorStatus === 'unknown') { connectorDd.textContent = '—'; voiceDd.textContent = '—'; }
            else if (r) {
                // replaceChildren would print a null child as text, so the optional chips are filtered out.
                connectorDd.replaceChildren(...[r.connectorLabel ?? el('span', {class: 'narrators-unset', text: r.connectorStatus === 'missing' ? 'None' : 'Unnamed connector'}),
                    r.connectorStatus === 'ready' ? null : el('span', {class: 'narration-tag is-warn narrators-voice-chip'}, el('span', {class: 'narration-dot', 'aria-hidden': 'true'}), r.connectorStatus === 'missing' ? 'Missing' : 'Not ready')].filter(Boolean));
                voiceDd.replaceChildren(...[r.providerDefault ? el('span', {class: 'narrators-unset', text: 'Provider default'}) : r.voiceId,
                    r.mapped === false && !r.providerDefault ? el('span', {class: 'narration-tag is-warn narrators-voice-chip'}, el('span', {class: 'narration-dot', 'aria-hidden': 'true'}), 'Not in voice list') : null].filter(Boolean));
            } else { connectorDd.textContent = '—'; voiceDd.textContent = '—'; }
            let note = '';
            if (v.readyState === 'error') note = v.readyError;
            else if (r && !r.previewable) note = VOICE_CODES[r.code] ?? (r.connectorStatus === 'missing' ? VOICE_CODES.no_connector : r.connectorStatus !== 'ready' ? VOICE_CODES.connector_unusable : 'Voice preview is not available for this narrator.');
            else if (r && r.providerDefault) note = 'No voice ID is saved, so the connector’s default voice is used.';
            else if (r && r.mapped === false) note = 'This voice ID is not in the connector’s voice list. The provider may refuse it or use another voice.';
            readyNote.textContent = note;
            readyNote.hidden = note === '';
            readyNote.classList.toggle('is-error', v.readyState === 'error' || (r !== null && !r.previewable));
            retry.hidden = v.readyState !== 'error';
            const why = v.block || (v.readyState === 'loading' || v.readyState === 'idle' ? 'Checking the voice connector…' : '')
                || (v.readyState === 'error' || (r && !r.previewable) ? 'Preview is not available for this narrator now.' : '') || sampleProblem();
            block.textContent = why;
            block.hidden = why === '';
            preview.disabled = v.busy || why !== '';
            preview.textContent = v.busy ? 'Generating…' : 'Preview voice';
            stop.disabled = !v.busy && v.url === null;
            section.setAttribute('aria-busy', v.busy ? 'true' : 'false');
        };
        const say = (text) => { status.textContent = text; };
        const warn = (text) => { alert.textContent = text; alert.hidden = text === ''; };
        const clearClip = () => {
            audio.pause();
            audio.removeAttribute('src');
            audio.load();
            audio.hidden = true;
            if (v.url) URL.revokeObjectURL(v.url);
            v.url = null;
            v.clipText = null;
        };
        // Ends whatever runs: the request is aborted and any answer still on its way is ignored.
        const halt = () => {
            v.gen++;
            v.controller?.abort();
            v.controller = null;
            window.clearTimeout(v.timer);
            v.busy = false;
            clearClip();
        };

        const loadReady = async () => {
            v.readyController?.abort();
            const controller = v.readyController = new AbortController();
            v.readyState = 'loading';
            v.ready = null;
            render();
            try {
                const reply = await fetch(API_ROOT + '/tts/narrator-preview?' + new URLSearchParams({playthrough_id: playthroughId, narrator_id: narratorId}),
                    {cache: 'no-store', credentials: 'same-origin', signal: controller.signal, headers: {Accept: 'application/json'}});
                const value = await reply.json().catch(() => null);
                if (controller.signal.aborted || v.gone) return;
                if (!reply.ok) {
                    const code = value && typeof value === 'object' && typeof value.code === 'string' ? value.code : '';
                    // An unknown narrator is an answer, not a failure: there is nothing saved to preview.
                    if (reply.status === 404) { v.ready = {previewable: false, code: code || 'unknown_narrator', connectorLabel: null, connectorStatus: 'unknown', voiceId: '', providerDefault: false, mapped: null}; v.readyState = 'ok'; }
                    else { v.readyState = 'error'; v.readyError = 'Voice details could not be loaded: ' + voiceError(reply.status, code); }
                } else {
                    const ready = readReadiness(value);
                    if (ready) { v.ready = ready; v.readyState = 'ok'; fillFilters(ready.presets); }
                    else { v.readyState = 'error'; v.readyError = 'The server sent voice details this page cannot read.'; }
                }
            } catch (error) {
                if (error.name === 'AbortError' || v.gone) return;
                v.readyState = 'error';
                v.readyError = 'Voice details could not be loaded: the server could not be reached.';
            }
            if (v.readyController === controller) v.readyController = null;
            render();
        };

        const play = async () => {
            if (preview.disabled || v.busy) return;
            const text = sampleText();
            const preset = chosenFilter();
            const asked = takeAsked();
            halt();
            const gen = v.gen;
            const controller = v.controller = new AbortController();
            const wasOnPreview = document.activeElement === preview;
            v.busy = true;
            warn('');
            // Stop is enabled and focused before Preview is disabled, so keyboard focus is never dropped.
            stop.disabled = false;
            if (wasOnPreview) stop.focus();
            render();
            say('Generating… this can take up to 30 seconds.');
            let timedOut = false;
            v.timer = window.setTimeout(() => { timedOut = true; controller.abort(); }, VOICE_TIMEOUT_MS);
            const fail = (message) => {
                if (gen !== v.gen || v.gone) return;
                const wasOnStop = document.activeElement === stop;
                halt();
                say('');
                warn(message);
                render();
                keepFocus(wasOnStop);
            };
            try {
                const reply = await fetch(API_ROOT + '/tts/narrator-preview', {
                    method: 'POST', cache: 'no-store', credentials: 'same-origin', signal: controller.signal,
                    headers: {'Content-Type': 'application/json', Accept: 'audio/wav, application/json', 'X-Chim-Request': VOICE_MARKER},
                    body: JSON.stringify({playthrough_id: playthroughId, narrator_id: narratorId, text, ...(preset === null ? {} : {voice_filter_preset: preset})}),
                });
                if (gen !== v.gen) return;
                if (!reply.ok) {
                    const value = await reply.json().catch(() => null);
                    return fail(voiceError(reply.status, value && typeof value === 'object' && typeof value.code === 'string' ? value.code : ''));
                }
                const type = (reply.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
                if (!['audio/wav', 'audio/x-wav', 'audio/wave'].includes(type)) return fail('The server did not answer with audio this page can play.');
                const buffer = await reply.arrayBuffer();
                if (gen !== v.gen || v.gone) return;
                if (buffer.byteLength > VOICE_BYTES_MAX || !isWav(buffer)) return fail('The server did not answer with audio this page can play.');
                // A line or filter changed while it was being made is not the one that would play.
                if (takeAsked() !== asked) return fail('The sample line or filter changed while it was being made. Press Preview to hear it.');
                window.clearTimeout(v.timer);
                v.controller = null;
                v.busy = false;
                v.url = URL.createObjectURL(new Blob([buffer], {type: 'audio/wav'}));
                v.clipText = asked;
                audio.src = v.url;
                audio.hidden = false;
                render();
                say('Playing the preview. Replaying it sends nothing to the provider.');
                audio.play().catch(() => { if (gen === v.gen && v.url) say('Ready. Press play to listen.'); });
            } catch (error) {
                if (gen !== v.gen) return;
                fail(timedOut ? VOICE_STATUS[504] : error.name === 'AbortError' ? 'Stopped.' : 'The server could not be reached.');
            }
        };
        preview.addEventListener('click', () => play());
        stop.addEventListener('click', () => {
            if (stop.disabled) return;
            const wasOnStop = document.activeElement === stop;
            halt();
            warn('');
            render();
            say('Stopped.');
            keepFocus(wasOnStop);
        });
        audio.addEventListener('ended', () => { if (v.url) say('Finished. Replaying it sends nothing to the provider.'); });
        // Audio that will not decode is removed with its URL, and said so.
        audio.addEventListener('error', () => {
            if (!v.url) return;
            const wasOnStop = document.activeElement === stop;
            clearClip();
            say('');
            warn('This audio could not be played.');
            render();
            keepFocus(wasOnStop);
        });
        // The sample is not a narrator setting: its events never reach the narrator form, and Enter adds no line break.
        sample.addEventListener('keydown', (event) => { if (event.key === 'Enter' && !event.isComposing) event.preventDefault(); });
        // A different line or filter makes the clip (or the answer on its way) stale: it is removed, never played.
        const changed = (what) => {
            if (v.busy) { halt(); say('The ' + what + ' changed. Press Preview to hear it.'); }
            else if (v.url !== null && takeAsked() !== v.clipText) { clearClip(); say('The ' + what + ' changed. Press Preview to hear it.'); }
            render();
        };
        sample.addEventListener('input', () => changed('sample line'));
        filter.addEventListener('change', () => { describeFilter(); changed('voice filter'); });
        render();
        return {
            section,
            // Readiness is read once, the first time General is shown; it never calls the voice provider.
            activate: () => { if (v.loaded || v.gone) return; v.loaded = true; loadReady(); },
            sync: (reason) => {
                if (reason === v.block) return;
                v.block = reason;
                const wasOnStop = document.activeElement === stop;
                if (reason && (v.busy || v.url !== null)) { halt(); say(''); }
                render();
                keepFocus(wasOnStop);
            },
            cleanup: () => {
                if (v.gone) return;
                halt();
                v.gone = true;
                v.readyController?.abort();
            },
        };
    };

    // ---- Narrator editor (in the editor window over the directory)
    const EDITOR_TABS = [['general', 'General'], ['roleplay', 'Roleplay'], ['behaviour', 'Behaviour'], ['prompts', 'Prompts']];
    const editor = (item, focus) => {
        const data = state.data;
        const playthroughId = data.playthroughId;
        const base0 = values(item?.settings ?? state.copy);
        state.copy = undefined;
        const ed = {item, conflict: false, uncertain: false, exact: null, requestId: null, requestKey: null, gen: state.gen,
            status: item?.draftStatus ?? null, targetSupported: data.targetSupported, targetId: data.targetId, checking: false};
        const fields = {}, counts = {};
        const formId = 'narrators-form';
        // Only a saved, ordinary narrator has a voice to preview; a new one gets the panel after it is created.
        const voice = item ? voicePanel(playthroughId, item.id) : null;

        // A label-left row; long texts stack under their name. The hint sits behind the ⓘ and describes the control.
        const text = (key) => {
            const spec = TEXTS[key];
            const id = 'narrators-f-' + key;
            counts[key] = el('span', {class: 'narration-count', id: id + '-count'});
            fields[key] = spec.rows
                ? el('textarea', {id, name: key, rows: spec.rows, 'aria-describedby': (spec.hint ? id + '-hint ' : '') + id + '-count'})
                : el('input', {id, name: key, type: 'text', autocomplete: 'off', spellcheck: key === 'voice' ? 'false' : null, required: key === 'name', 'aria-describedby': (spec.hint ? id + '-hint ' : '') + id + '-count'});
            fields[key].value = base0[key];
            return el('div', {class: 'npc-field-cell', 'data-field': key},
                el('label', {class: 'npc-row', for: id}, el('span', {class: 'npc-row-name'}, spec.label, spec.hint ? tip(spec.label, spec.hint, id + '-hint') : null), fields[key]),
                el('div', {class: 'narrators-field-foot'}, counts[key]));
        };
        const profile = {
            select: el('select', {id: 'narrators-f-profile', name: 'profile_id', 'aria-describedby': 'narrators-f-profile-hint'}),
            number: el('input', {id: 'narrators-f-profile-number', type: 'text', inputmode: 'numeric', autocomplete: 'off', spellcheck: 'false', maxlength: '10', 'aria-label': 'Profile number', 'aria-describedby': 'narrators-f-profile-hint', hidden: true}),
            hint: el('p', {class: 'hint', id: 'narrators-f-profile-hint'}),
        };
        const fillProfiles = (selected) => {
            if (state.profiles === null) {
                profile.select.hidden = true;
                profile.number.hidden = false;
                profile.number.value = selected === null ? '' : String(selected);
                profile.hint.textContent = state.profileError ? 'Profile names could not be loaded. Enter a profile number, or leave blank for Global.' : 'Loading profiles…';
                return;
            }
            profile.select.hidden = false;
            profile.number.hidden = true;
            const options = [el('option', {value: '', text: 'Global'})];
            if (selected !== null && !state.profiles.some((p) => p.id === selected)) options.push(el('option', {value: String(selected), text: 'Missing profile (' + selected + ')'}));
            for (const p of state.profiles) options.push(el('option', {value: String(p.id), text: p.label}));
            profile.select.replaceChildren(...options);
            profile.select.value = selected === null ? '' : String(selected);
            profile.hint.textContent = 'The AI and voice connectors this narrator uses, and its other settings.';
        };
        fields.history = el('input', {id: 'narrators-f-history', name: 'read_all_history', type: 'checkbox', role: 'switch', class: 'npc-flag-switch', 'aria-describedby': 'narrators-f-history-hint'});
        fields.history.checked = base0.read_all_history;
        // Behaviour: this narrator's own switches, numbers and book mode, saved with the rest of its settings.
        const behaviour = (key) => {
            const id = 'narrators-f-' + key;
            const spec = SWITCHES[key] ?? NUMBERS[key] ?? {label: 'After each comment', hint: 'Keep reading, or stop until you resume the reading.'};
            if (key in SWITCHES) {
                fields[key] = el('input', {id, name: key, type: 'checkbox', role: 'switch', class: 'npc-flag-switch', 'aria-describedby': id + '-hint'});
                fields[key].checked = base0[key];
            } else if (key in NUMBERS) {
                fields[key] = el('input', {id, name: key, type: 'number', inputmode: 'numeric', min: spec.min, max: spec.max === Number.MAX_SAFE_INTEGER ? null : spec.max, step: 1, class: 'narrators-number', 'aria-describedby': id + '-hint'});
                fields[key].value = String(base0[key]);
            } else {
                fields[key] = el('select', {id, name: key, 'aria-describedby': id + '-hint'}, BOOK_MODES.map(([value, label]) => el('option', {value, text: label})));
                fields[key].value = base0[key];
            }
            const sub = ['welcome_cooldown', 'random_chance', 'random_cooldown', 'bored_chance', 'quest_comment_chance', 'quest_comment_cooldown'].includes(key);
            return el('div', {class: 'npc-field-cell narrators-behaviour-row' + (key in SWITCHES ? ' is-switch' : '') + (sub ? ' is-sub' : ''), 'data-field': key},
                el('label', {class: 'npc-row', for: id}, el('span', {class: 'npc-row-name'}, spec.label, tip(spec.label, spec.hint, id + '-hint')), fields[key]));
        };
        const BEHAVIOUR = [...Object.keys(SWITCHES), ...Object.keys(NUMBERS), 'book_mode'];

        const readForm = () => {
            const out = {};
            for (const key of Object.keys(TEXTS)) out[key] = fields[key].value;
            if (!profile.number.hidden) {
                const raw = profile.number.value.trim();
                out.profile_id = raw === '' ? null : (/^[1-9][0-9]{0,9}$/.test(raw) && Number(raw) <= PROFILE_MAX ? Number(raw) : NaN);
            } else out.profile_id = profile.select.value === '' ? null : Number(profile.select.value);
            out.read_all_history = fields.history.checked;
            for (const key of Object.keys(SWITCHES)) out[key] = fields[key].checked;
            // An empty or partly typed number reads as NaN, which the checks below refuse.
            for (const key of Object.keys(NUMBERS)) out[key] = fields[key].value.trim() === '' ? NaN : Number(fields[key].value);
            out.book_mode = fields.book_mode.value;
            return out;
        };
        // What a save sends: every base field, and an optional setting only when the narrator stores it, the user
        // touched it (even back to its default, which may differ from what Skyrim has), or it differs from its default,
        // so one never touched stays exactly as Skyrim has it.
        const touched = new Set();
        const payload = (v) => {
            const stored = item?.settings ?? {};
            const out = {...v};
            for (const key of OPTIONAL) {
                if (!Object.prototype.hasOwnProperty.call(stored, key) && !touched.has(key) && Object.is(out[key], DEFAULTS[key])) delete out[key];
            }
            return out;
        };
        const changedKeys = () => {
            const now = readForm();
            return Object.keys(ed.base).filter((k) => !Object.is(now[k], ed.base[k]));
        };
        const dirty = () => changedKeys().length > 0 || (item === null && ed.exact !== null);
        const errorsOf = (v) => {
            const list = [];
            if (v.name.trim() === '') list.push(['name', 'Name is required.']);
            for (const [key, spec] of Object.entries(TEXTS)) {
                if (bytes(v[key]) > LIMITS[key]) list.push([key, spec.label + ' is longer than ' + LIMITS[key] + ' bytes.']);
                if (v[key].includes('\0')) list.push([key, spec.label + ' contains a character that cannot be saved.']);
            }
            if (Number.isNaN(v.profile_id)) list.push(['profile', 'Profile must be a whole number from 1 to ' + PROFILE_MAX + ', or blank.']);
            for (const [key, spec] of Object.entries(NUMBERS)) {
                if (!Number.isSafeInteger(v[key]) || v[key] < spec.min || v[key] > spec.max) list.push([key, spec.label + ' must be a whole number from ' + spec.min + ' to ' + spec.max + '.']);
            }
            return list;
        };

        // Header: name, a one-line status, the unsaved state, Close, Save and More.
        const save = el('button', {type: 'submit', form: formId, class: 'save-button', text: item ? 'Save' : 'Create narrator'});
        const saveState = el('span', {class: 'npc-save-state', role: 'status'});
        const discard = el('button', {type: 'button', text: 'Discard changes', onClick: () => discardDraft()});
        // Retire: a saved ordinary narrator only, never the built-in one; asked first, and never with unsaved edits.
        const retire = item && !item.builtIn && !item.retired
            ? el('button', {type: 'button', class: 'btn-danger narrators-retire', text: 'Retire…', onClick: () => retireNarrator()}) : null;
        const more = item ? el('details', {class: 'chim-more narrators-editor-more'}, el('summary', {text: 'More'}),
            el('div', {class: 'chim-more-list', role: 'group', 'aria-label': 'More narrator actions'},
                discard,
                item.retired ? null : el('button', {type: 'button', text: 'Duplicate', onClick: () => {
                    state.copy = {...item.settings, name: values(item.settings).name + ' copy', read_all_history: false};
                    navigate(new URL(href({playthrough: playthroughId, entity: 'new'}), location.href).href);
                }}),
                el('button', {type: 'button', text: 'Export', onClick: () => exportNarrators([item])}),
                el('button', {type: 'button', text: 'Copy link', onClick: () => {
                    navigator.clipboard?.writeText(location.href).then(() => announce('Link copied.'), () => announce('The link could not be copied.'));
                }}),
                retire ? el('div', {class: 'chim-more-sep', 'aria-hidden': 'true'}) : null,
                retire)) : null;
        const meta = el('span');
        const head = editorHead({name: item ? (base0.name || 'Unnamed narrator') : 'New Narrator', eyebrow: item ? 'Edit narrator' : 'New narrator', meta},
            saveState, el('button', {type: 'button', text: 'Close', onClick: () => closeModal()}), save, more);
        const notice = el('div', {class: 'narrators-notice', role: 'status', 'aria-live': 'polite', hidden: true});
        const errors = el('div', {class: 'narrators-errors', role: 'alert', tabindex: '-1', hidden: true});
        const setNotice = (kind, message, ...extra) => {
            notice.className = 'narrators-notice is-' + kind;
            notice.replaceChildren(el('span', {text: message}), ...extra.filter(Boolean));
            notice.hidden = false;
        };

        // Skyrim checkpoint: ticked when the editor opens, so a save reaches the last checkpoint Skyrim reported by default.
        // Unticking keeps the save a draft. A checkpoint that changes while the page is open unticks it, so nothing is sent
        // to a checkpoint the user did not see.
        const target = {
            box: el('input', {id: 'narrators-target-use', type: 'checkbox', class: 'npc-flag-switch', 'aria-describedby': 'narrators-target-hint'}),
            status: el('p', {class: 'narrators-target-status', id: 'narrators-target-status'}),
            hint: el('p', {class: 'hint', id: 'narrators-target-hint'}),
            reapply: el('button', {type: 'button', id: 'narrators-target-reapply', 'aria-describedby': 'narrators-target-status', text: 'Reapply To Last Checkpoint…', onClick: () => reapplyHere()}),
            reapplyNote: el('span', {class: 'hint narrators-target-note', text: 'Save or discard your edits first.'}),
        };
        target.choice = el('label', {class: 'npc-row narrators-target-choice', for: 'narrators-target-use'},
            el('span', {class: 'npc-row-name', text: 'Send To Last Checkpoint'}), target.box);
        target.card = section('Skyrim sync', target.status, target.choice, target.hint,
            el('div', {class: 'narrators-target-actions'}, target.reapply, target.reapplyNote));
        target.card.hidden = true;
        target.box.checked = ed.targetSupported && ed.targetId !== null && !(item?.retired);
        target.box.addEventListener('change', () => update());
        const sendsTarget = () => ed.targetSupported && ed.targetId !== null && target.box.checked;
        const renderTarget = (isDirty) => {
            target.card.hidden = !ed.targetSupported;
            if (!ed.targetSupported) return;
            target.status.textContent = DRAFT_TEXT[ed.status] ?? (item ? 'No change is waiting for Skyrim.' : '');
            const none = ed.targetId === null;
            if (none) target.box.checked = false;
            target.choice.hidden = none;
            target.hint.textContent = none
                ? 'Skyrim has not reported a checkpoint for this save yet. Saving applies the change the next time this save loads.'
                : 'On: the edit applies when Skyrim resumes from the last checkpoint it reported. Off keeps it as a draft in chim.';
            target.box.disabled = state.saving || ed.checking || ed.uncertain || ed.conflict || ed.exact !== null;
            const canReapply = item !== null && ['untargeted', 'other_branch'].includes(ed.status) && !none;
            target.reapply.textContent = ed.status === 'untargeted' ? 'Send Draft To Last Checkpoint…' : 'Reapply To Last Checkpoint…';
            target.reapply.hidden = !canReapply;
            target.reapply.disabled = !canReapply || isDirty || state.saving || ed.checking || ed.uncertain || ed.conflict;
            target.reapplyNote.hidden = !canReapply || !isDirty;
        };
        const reapplyHere = () => {
            if (target.reapply.disabled) return;
            if (!window.confirm('Reapply ' + (ed.base.name || 'this narrator') + ' to the last checkpoint Skyrim reported? The saved changes apply only when Skyrim resumes from that checkpoint.')) return;
            submit({reapply: true});
        };

        // Tabs: General, Roleplay and Prompts, each a set of titled cards; a dot marks a tab with unsaved changes.
        const tabs = {}, panels = {}, dots = {};
        const selectTab = (id, focusTab = false) => {
            state.editorTab = id;
            for (const [key] of EDITOR_TABS) {
                tabs[key].setAttribute('aria-selected', String(key === id));
                tabs[key].tabIndex = key === id ? 0 : -1;
                panels[key].hidden = key !== id;
            }
            if (focusTab) tabs[id].focus();
        };
        const tabList = el('div', {class: 'npc-editor-tabs', role: 'tablist', 'aria-label': 'Narrator settings', onKeydown: (event) => {
            const at = EDITOR_TABS.findIndex(([key]) => key === state.editorTab);
            const step = {ArrowRight: 1, ArrowLeft: -1}[event.key];
            if (!step) return;
            event.preventDefault();
            selectTab(EDITOR_TABS[(at + step + EDITOR_TABS.length) % EDITOR_TABS.length][0], true);
        }});
        for (const [key, label] of EDITOR_TABS) {
            dots[key] = el('span', {class: 'npc-tab-dirty', hidden: true, text: ' •', title: 'Unsaved changes'});
            tabs[key] = el('button', {type: 'button', role: 'tab', class: 'npc-editor-tab chim-btn-ghost chim-btn-sm', id: 'narrators-tab-' + key, 'aria-controls': 'narrators-panel-' + key, onClick: () => selectTab(key)}, label, dots[key]);
            tabList.append(tabs[key]);
        }
        const panel = (key, ...nodes) => panels[key] = el('div', {role: 'tabpanel', id: 'narrators-panel-' + key, 'aria-labelledby': 'narrators-tab-' + key, class: 'npc-sec-layout'}, ...nodes);
        // The chorus: one chance, reply limit and automatic comment speaker for every narrator in this playthrough. It saves on change,
        // apart from this narrator's Save, like the In the chorus switch on the cards.
        const group = {
            chance: el('input', {id: 'narrators-g-chance', type: 'number', inputmode: 'numeric', min: 0, max: 100, step: 1, class: 'narrators-number', 'aria-describedby': 'narrators-g-chance-hint'}),
            limit: el('select', {id: 'narrators-g-limit', 'aria-describedby': 'narrators-g-limit-hint'}, el('option', {value: '1', text: '1'}), el('option', {value: '2', text: '2'}), el('option', {value: '3', text: '3'})),
            automatic: el('select', {id: 'narrators-g-automatic', 'aria-describedby': 'narrators-g-automatic-hint'},
                el('option', {value: 'lead', text: 'Lead voice only'}), el('option', {value: 'decide', text: 'Decision model picks'})),
            status: el('p', {class: 'hint narrators-group-status', role: 'status'}),
            busy: false,
        };
        group.chance.value = String(data.prefs.chance);
        group.limit.value = String(data.prefs.limit);
        group.automatic.value = data.prefs.automatic === 'decide' ? 'decide' : 'lead';
        // Save consent separately, like the chorus settings. A copy or new narrator always starts off.
        const dynamic = {};
        const dynamicStatus = el('p', {class: 'hint', role: 'status'});
        const dynamicRows = [];
        const restoreChoices = () => {
            const saved = state.data.prefs.dynamic_profiles?.[item.id];
            for (const [key, input] of Object.entries(dynamic)) {
                input.checked = key === 'enabled' ? saved?.enabled === true : saved?.fields.includes(key) === true;
            }
        };
        if (item && !item.retired) {
            for (const [key, label] of Object.entries({enabled: 'Enable updates', personality: 'Personality', style: 'Speech style', goals: 'Goals'})) {
                const id = 'narrators-dynamic-' + key;
                const input = dynamic[key] = el('input', {id, type: 'checkbox', role: 'switch', class: 'npc-flag-switch'});
                input.addEventListener('input', (event) => event.stopPropagation());
                input.addEventListener('change', (event) => {
                    event.stopPropagation();
                    const fields = Object.keys(dynamic).filter((field) => field !== 'enabled' && dynamic[field].checked);
                    group.save({id: item.id, enabled: dynamic.enabled.checked, fields});
                });
                dynamicRows.push(el('div', {class: 'npc-field-cell narrators-behaviour-row is-switch'},
                    el('label', {class: 'npc-row', for: id}, el('span', {class: 'npc-row-name', text: label}), input)));
            }
            restoreChoices();
        }
        group.render = () => {
            group.chance.disabled = group.limit.disabled = group.automatic.disabled = group.busy || state.saving;
            for (const input of Object.values(dynamic)) input.disabled = group.busy || state.saving;
        };
        group.save = async (choice) => {
            const chance = group.chance.value.trim() === '' ? NaN : Number(group.chance.value);
            if (!choice && (!Number.isSafeInteger(chance) || chance < 0 || chance > 100)) { group.status.textContent = 'Chance to join must be a whole number from 0 to 100.'; return; }
            const prefs = state.data.prefs;
            const available = state.data.items.filter((n) => !n.retired).map((n) => n.id);
            group.busy = true;
            group.render();
            const status = choice ? dynamicStatus : group.status;
            status.textContent = 'Saving…';
            try {
                const result = await api('/narrators', {body: {action: 'conversation', playthrough_id: playthroughId, target_id: state.data.targetId,
                    revision: prefs.revision, included: prefs.included.filter((id) => available.includes(id)),
                    ...(choice ? {chance: prefs.chance, limit: prefs.limit, dynamic_profile: choice}
                        : {chance, limit: Number(group.limit.value), automatic: group.automatic.value})}});
                if (state.data !== data) return;
                state.data.prefs = result.preferences;
                if (choice) {
                    restoreChoices();
                    status.textContent = choice.enabled && !choice.fields.length ? 'Choose at least one field to allow updates.' : 'Saved for this narrator.';
                } else {
                    status.textContent = 'Saved for every narrator in this save.';
                }
            } catch (error) {
                if (choice && state.data === data) restoreChoices();
                status.textContent = 'Not saved: ' + explain(error);
            } finally {
                group.busy = false;
                group.render();
            }
        };
        // These controls are not narrator settings: their events never reach the narrator form.
        for (const control of [group.chance, group.limit, group.automatic]) {
            control.addEventListener('change', (event) => { event.stopPropagation(); group.save(); });
            control.addEventListener('input', (event) => event.stopPropagation());
        }
        // Enter in the chance saves it, never the narrator.
        group.chance.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); group.chance.blur(); } });
        group.card = section('Chorus',
            el('p', {class: 'hint', text: 'Applies to every narrator in this save. After a narrator replies, another narrator in the chorus may add a line.'}),
            el('div', {class: 'npc-field-cell narrators-behaviour-row'},
                el('label', {class: 'npc-row', for: 'narrators-g-chance'}, el('span', {class: 'npc-row-name'}, 'Chance to join (%)',
                    tip('Chance to join', 'The chance that another narrator in the chorus may add a line after a reply. 0 never.', 'narrators-g-chance-hint')), group.chance)),
            el('div', {class: 'npc-field-cell narrators-behaviour-row'},
                el('label', {class: 'npc-row', for: 'narrators-g-limit'}, el('span', {class: 'npc-row-name'}, 'Extra replies',
                    tip('Extra replies', 'The most extra narrator lines after one reply.', 'narrators-g-limit-hint')), group.limit)),
            el('div', {class: 'npc-field-cell narrators-behaviour-row'},
                el('label', {class: 'npc-row', for: 'narrators-g-automatic'}, el('span', {class: 'npc-row-name'}, 'Automatic comments',
                    tip('Automatic comments', 'Who makes welcome, random, bored and quest comments and reads books aloud. The lead voice’s switches, chances and cooldowns still decide whether a comment happens.', 'narrators-g-automatic-hint')), group.automatic)),
            group.status);
        // The per-narrator switch; the actions themselves, their caps and the global switch stay on the Actions page.
        const globalOff = el('p', {class: 'hint narrators-actions-global', role: 'status', hidden: true, text: 'Narrator actions are off globally on the Actions page.'});
        readNarratorActionsOffGlobally().then((off) => { globalOff.hidden = off !== true; });
        const actionsCard = section('Narrator actions',
            el('p', {class: 'hint', text: 'Lets this narrator grant you items, gold or travel when its reply offers them.'}),
            behaviour('narrator_actions_enabled'), globalOff,
            el('p', {class: 'hint'}, 'Which actions exist, their caps and the global on/off are on the ',
                el('a', {href: UI + '/configuration?tab=actions'}, 'Actions page'), '.'));
        const voiceLater = voice ? null : el('p', {class: 'hint narrators-voice-later', text: 'Voice preview appears here once this narrator is created: it plays the saved voice through its profile.'});
        panel('general', el('div', {class: 'npc-sec-cols'},
            el('div', {class: 'npc-sec-col'},
                section('Identity', text('name'),
                    el('div', {class: 'npc-field-cell', 'data-field': 'profile'},
                        el('label', {class: 'npc-row', for: 'narrators-f-profile'}, el('span', {class: 'npc-row-name', text: 'Profile'}), profile.select, profile.number), profile.hint),
                    text('voice')),
                voice?.section ?? section('Voice preview', voiceLater)),
            el('div', {class: 'npc-sec-col'},
                section('In This Save',
                    el('div', {class: 'npc-field-cell', 'data-field': 'read_all_history'},
                        el('label', {class: 'npc-row', for: 'narrators-f-history'},
                            el('span', {class: 'npc-row-name'}, 'Reads all narrators', tip('Reads all narrators', 'Sends recent dialogue from all ordinary narrators in this save to this profile’s AI provider, including those outside the chorus. Context History limits apply.', 'narrators-f-history-hint')),
                            fields.history))),
                target.card)));
        panel('roleplay', section('Character', text('personality'), text('background'), text('style')),
            dynamicRows.length ? section('Dynamic profile',
                el('p', {class: 'hint', text: 'Choices save immediately for this narrator in this playthrough. In game, open the active narrator and press Update Dynamic Profile to send recent events to the background or character model. Only selected fields affect narration. Your original text stays here.'}),
                ...dynamicRows, dynamicStatus) : null);
        panel('behaviour', el('div', {class: 'npc-sec-cols'},
            el('div', {class: 'npc-sec-col'},
                section('Automatic comments',
                    el('p', {class: 'hint', text: 'These switches, chances and cooldowns apply while this narrator is the lead voice. If the Chorus card lets the decision model pick, another narrator in the chorus may make the comment with its own prompts.'}),
                    behaviour('welcome_enabled'), behaviour('welcome_cooldown'),
                    behaviour('random_enabled'), behaviour('random_chance'), behaviour('random_cooldown'),
                    behaviour('bored_enabled'), behaviour('bored_chance'),
                    behaviour('quest_comment_enabled'), behaviour('quest_comment_chance'), behaviour('quest_comment_cooldown'))),
            el('div', {class: 'npc-sec-col'},
                section('Books', behaviour('books_only_narrator'), behaviour('book_lines_per_batch'), behaviour('book_mode')),
                actionsCard,
                group.card)));
        panel('prompts', el('div', {class: 'npc-sec-cols'},
            section('Direction', text('prompt_head'), text('goals'), text('oghma_knowledge_tags')),
            section('Automatic comment prompts', text('welcome_prompt'), text('random_prompt'), text('bored_prompt'), text('quest_comment_prompt'))));
        const tabOf = (key) => {
            if (BEHAVIOUR.includes(key)) return 'behaviour';
            return TEXTS[key]?.tab === 'prompts' || TEXTS[key]?.tab === 'roleplay' ? TEXTS[key].tab : 'general';
        };
        const form = el('form', {id: formId, class: 'narrators-editor', novalidate: true, 'aria-labelledby': 'narrators-editor-h1'},
            tabList, ...EDITOR_TABS.map(([key]) => panels[key]));
        const controls = () => [...Object.values(fields), profile.select, profile.number];
        // Show only the numbers of a switch that is on.
        const NUMBERS_OF = {welcome_enabled: ['welcome_cooldown'], random_enabled: ['random_chance', 'random_cooldown'],
            bored_enabled: ['bored_chance'], quest_comment_enabled: ['quest_comment_chance', 'quest_comment_cooldown']};
        const showNumbers = () => {
            for (const [key, numbers] of Object.entries(NUMBERS_OF)) {
                for (const number of numbers) form.querySelector('[data-field="' + number + '"]').hidden = !fields[key].checked;
            }
        };
        fillProfiles(base0.profile_id);
        ed.base = readForm(); // as the controls read, so an untouched page is not dirty

        const update = () => {
            const changed = changedKeys();
            const isDirty = dirty();
            for (const key of Object.keys(TEXTS)) {
                const used = bytes(fields[key].value);
                counts[key].textContent = used + ' / ' + LIMITS[key];
                counts[key].classList.toggle('is-over', used > LIMITS[key]);
            }
            const dirtyTabs = new Set(changed.map(tabOf));
            for (const [key] of EDITOR_TABS) dots[key].hidden = !dirtyTabs.has(key);
            saveState.textContent = isDirty ? 'Unsaved changes' + (dirtyTabs.size ? ' · ' + dirtyTabs.size + (dirtyTabs.size === 1 ? ' tab' : ' tabs') : '') : item ? 'No unsaved changes' : 'Not created yet';
            saveState.classList.toggle('is-dirty', isDirty);
            const status = item ? [
                item.builtIn ? 'Built-In' : item.origin === 'created' ? 'Created here' : item.origin === 'discovered' ? 'Found in save' : '',
                item.retired ? 'Retired' : '',
                state.data?.selectedId === item.id ? 'Selected in last load' : item.builtIn && !state.data?.observed ? 'Lead Voice' : '',
                item.retired ? '' : syncText({...item, draftStatus: ed.status}),
            ] : [];
            meta.textContent = status.filter(Boolean).join(' · ');
            const locked = ed.uncertain || ed.conflict || ed.checking;
            const readOnly = state.saving || ed.uncertain || ed.exact !== null || item?.retired === true;
            for (const control of controls()) control.disabled = readOnly;
            if (retire) retire.disabled = state.saving || isDirty || ed.checking || ed.uncertain || ed.conflict;
            renderTarget(isDirty);
            // An untouched draft can still be sent: ticking the box and saving targets it without other changes.
            const sendable = isDirty || (item !== null && ed.status === 'untargeted' && sendsTarget());
            save.disabled = state.saving || locked || (item !== null && !sendable) || item?.retired === true;
            save.textContent = ed.exact !== null ? 'Try again' : item ? 'Save' : 'Create narrator';
            discard.hidden = item !== null && !isDirty && !ed.conflict;
            discard.disabled = state.saving;
            form.setAttribute('aria-busy', state.saving ? 'true' : 'false');
            showNumbers();
            group.render();
            // The preview speaks the saved narrator, so it waits while the form says something else about its voice.
            voice?.sync(state.saving ? 'Wait for the save to finish.'
                : ed.uncertain || ed.exact !== null ? 'Check whether your last save went through first.'
                : ed.conflict ? 'This narrator changed somewhere else. Load the saved version to preview it.'
                : changed.includes('voice') || changed.includes('profile_id') ? 'Save to preview voice or profile changes.' : '');
        };
        const touch = (event) => { if (OPTIONAL.includes(event.target?.name)) touched.add(event.target.name); };
        form.addEventListener('input', (event) => { touch(event); update(); });
        form.addEventListener('change', (event) => { touch(event); update(); });
        form.addEventListener('submit', (event) => { event.preventDefault(); submit(); });

        const showErrors = (list) => {
            for (const control of form.querySelectorAll('[aria-invalid]')) control.removeAttribute('aria-invalid');
            if (list.length === 0) { errors.hidden = true; errors.replaceChildren(); return; }
            errors.replaceChildren(el('strong', {text: 'Not saved. Fix the following:'}), el('ul', {}, list.map(([, message]) => el('li', {text: message}))));
            errors.hidden = false;
            for (const [key] of list) (key === 'profile' ? (profile.number.hidden ? profile.select : profile.number) : fields[key])?.setAttribute('aria-invalid', 'true');
            selectTab(tabOf(list[0][0]));
            errors.focus();
        };
        const discardDraft = () => {
            if (item === null) { closeModal(); return; }
            if (dirty() && !window.confirm('Discard your unsaved changes to ' + (ed.base.name || 'this narrator') + '?')) return;
            page.release?.();
            route({focus: true});
        };
        // Checks what the server holds after an unknown outcome, without losing the draft.
        const checkAgain = async () => {
            const gen = state.gen;
            setNotice('info', 'Checking what was saved…');
            try {
                const fresh = readList(await api('/narrators?' + new URLSearchParams({playthrough_id: playthroughId})), playthroughId);
                if (gen !== state.gen || page?.kind !== 'editor') return;
                state.data = fresh;
                ed.uncertain = false;
                takeTarget(fresh);
                if (item === null) {
                    // A create is retried exactly, with the same request ID, so the server makes at most one narrator.
                    setNotice('info', 'Choose Try again to finish creating this narrator. It is sent exactly as before, so it cannot be created twice.');
                } else {
                    const now = fresh.items.find((n) => n.id === item.id);
                    const sent = ed.lastSent;
                    if (!now) { ed.conflict = true; setNotice('error', 'This narrator no longer exists. Your edits are still shown, but cannot be saved.'); }
                    else if (now.revision === item.revision) { ed.status = now.draftStatus; setNotice('info', 'Not saved. Your edits are still here; choose Save again.'); }
                    else if (sent && Object.keys(sent).every((k) => Object.is(values(now.settings)[k], typeof sent[k] === 'string' ? sent[k].replace(/^[ \x09-\x0B\x0D]+|[ \x09-\x0B\x0D]+$/g, '') : sent[k]))) {
                        // The save went through: show the stored narrator at its new revision.
                        editor(now, false);
                        page.flash('ok', 'Saved in chim.');
                        return;
                    } else {
                        ed.conflict = true;
                        setNotice('error', 'This narrator changed somewhere else. Your edits are still here. ', reloadButton());
                    }
                }
            } catch (error) {
                if (gen !== state.gen) return;
                setNotice('error', 'Still could not check: ' + explain(error) + ' ', el('button', {type: 'button', text: 'Check again', onClick: checkAgain}));
            }
            update();
        };
        // A different reported checkpoint is never inherited by a ticked box: the user chooses again.
        const takeTarget = (fresh) => {
            if (fresh.targetId !== ed.targetId || !fresh.targetSupported) target.box.checked = false;
            ed.targetSupported = fresh.targetSupported;
            ed.targetId = fresh.targetId;
        };
        // Re-reads the target and this narrator's draft status after a branch refusal, keeping the edits.
        const refreshTarget = async (kind, message, ...extra) => {
            const gen = state.gen;
            ed.checking = true;
            setNotice(kind, message);
            update();
            try {
                const fresh = readList(await api('/narrators?' + new URLSearchParams({playthrough_id: playthroughId})), playthroughId);
                if (gen !== state.gen || page?.kind !== 'editor') return;
                state.data = fresh;
                takeTarget(fresh);
                const now = item ? fresh.items.find((n) => n.id === item.id) : null;
                if (item && !now) { ed.conflict = true; setNotice('error', 'This narrator no longer exists. Your edits are still shown, but cannot be saved.'); }
                else if (item && now.revision !== item.revision) { ed.conflict = true; setNotice('error', 'This narrator changed somewhere else. Your edits are still here. ', reloadButton()); }
                else {
                    if (now) ed.status = now.draftStatus;
                    setNotice(kind, message, ...extra.map((make) => make()));
                }
            } catch (error) {
                if (gen !== state.gen) return;
                setNotice('error', message + ' The checkpoint could not be checked: ' + explain(error) + ' ',
                    el('button', {type: 'button', text: 'Check again', onClick: () => refreshTarget(kind, message, ...extra)}));
            } finally {
                ed.checking = false;
                if (gen === state.gen && page?.kind === 'editor') update();
            }
        };
        const checkStatusButton = () => el('button', {type: 'button', text: 'Check status', onClick: () => refreshTarget('info', 'Status checked. Your edits are still here.', checkStatusButton)});
        const moveButton = () => (item !== null && ed.targetId !== null && ed.status !== 'awaiting_ack')
            ? el('button', {type: 'button', text: 'Send To Last Checkpoint Instead…', onClick: () => {
                if (ed.conflict || ed.checking || state.saving) return;
                if (!window.confirm('Send ' + (readForm().name.trim() || 'this narrator') + ', with your edits, to the last checkpoint Skyrim reported instead? The other checkpoint no longer gets this change.')) return;
                submit({reapply: true});
            }})
            : null;
        const reloadButton = () => el('button', {type: 'button', text: 'Load saved version', onClick: () => {
            if (!window.confirm('Load the saved version and discard your edits?')) return;
            page.release?.();
            ed.base = readForm();
            route({focus: true});
        }});
        // reapply: only for an existing narrator and an observed target, always after a confirm in the caller.
        const submit = async ({reapply = false} = {}) => {
            if (state.saving || ed.uncertain || ed.conflict || ed.checking) return;
            if (reapply && (item === null || ed.targetId === null || !ed.targetSupported)) return;
            let body;
            if (ed.exact !== null) body = ed.exact;
            else {
                const v = readForm();
                const problems = errorsOf(v);
                showErrors(problems);
                if (problems.length) return;
                if (item === null) {
                    // One request ID per exact draft: an identical retry repeats it, any change makes a new one.
                    const key = JSON.stringify(payload(v));
                    if (ed.requestKey !== key) { ed.requestId = uuid(); ed.requestKey = key; }
                    body = {playthrough_id: playthroughId, narrator_id: null, expected_revision: null, settings: payload(v), request_id: ed.requestId};
                } else body = {playthrough_id: playthroughId, narrator_id: item.id, expected_revision: item.revision, settings: payload(v)};
                if (reapply) { body.target_id = ed.targetId; body.reapply = true; }
                else if (sendsTarget()) body.target_id = ed.targetId;
            }
            const targeted = typeof body.target_id === 'string';
            ed.lastSent = body.settings;
            const gen = state.gen;
            state.saving = true;
            update();
            setNotice('info', reapply ? 'Reapplying…' : item ? 'Saving…' : 'Creating…');
            try {
                const answer = await api('/narrators', {body});
                const saved = readItem(answer.item);
                if (!saved) throw Object.assign(new Error('The server sent an answer this page cannot read.'), {unknown: true});
                saved.origin ??= item?.origin ?? (item === null ? 'created' : null);
                saved.builtIn ||= item?.builtIn === true;
                // The POST answer has no draft status; a branch-aware server just staged this one.
                if (ed.targetSupported && targeted) saved.draftStatus = 'pending';
                else if (ed.targetSupported) saved.draftStatus = ed.targetId === null ? 'next_load' : 'untargeted';
                state.saving = false;
                if (state.data?.playthroughId === playthroughId) {
                    const at = state.data.items.findIndex((n) => n.id === saved.id);
                    if (at >= 0) state.data.items[at] = saved; else state.data.items.push(saved);
                }
                // The page was left while saving: the result is kept for the list but not shown on another page.
                if (gen !== state.gen) { announce('Saved ' + (values(saved.settings).name || 'narrator') + ' in chim.'); return; }
                const url = href({playthrough: playthroughId, entity: saved.id});
                if (item === null) history.replaceState(null, '', url);
                editor(saved, false);
                const verb = reapply ? 'Reapplied' : item ? 'Saved' : 'Created';
                let message = verb + ' in chim as a draft. Skyrim does not get it until you send it to a checkpoint.';
                if (!ed.targetSupported || saved.draftStatus === 'next_load') message = verb + '. Skyrim applies it the next time this save loads.';
                else if (targeted) message = verb + ' in chim and sent to the last checkpoint Skyrim reported. Skyrim gets it when it continues from there.';
                page.flash?.('ok', message);
            } catch (error) {
                state.saving = false;
                if (gen !== state.gen) return;
                if (error.unknown) {
                    ed.uncertain = true;
                    if (item === null) ed.exact = body;
                    setNotice('error', 'Not sure whether this was saved: ' + explain(error) + ' Check before saving again. ', el('button', {type: 'button', text: 'Check again', onClick: checkAgain}));
                } else if (error.status === 409 && BRANCH_CODES.includes(error.code)) {
                    // A branch refusal is not a stale edit: the draft stays editable, and the target is re-read.
                    ed.exact = null;
                    const sentence = 'Not saved: ' + explain(error) + ' Your edits are still here.';
                    if (error.code === 'stale_target') refreshTarget('error', sentence + ' Check the checkpoint, then save again.');
                    else if (error.code === 'different_target') refreshTarget('error', sentence + ' ', moveButton);
                    else if (error.code === 'awaiting_ack') refreshTarget('error', sentence + ' Save again after Skyrim confirms it. ', checkStatusButton);
                    else refreshTarget('error', sentence);
                } else if (error.status === 409 && error.code !== 'narrator_limit' && item) {
                    ed.conflict = true;
                    setNotice('error', 'Not saved: ' + explain(error) + ' Your edits are still here. ', reloadButton());
                } else if (error.status === 404) {
                    ed.conflict = true;
                    setNotice('error', 'Not saved: ' + explain(error));
                } else {
                    ed.exact = null;
                    if (error.code === 'request_conflict') ed.requestKey = null;
                    setNotice('error', 'Not saved: ' + explain(error) + ' Your edits are still here.');
                }
                notice.setAttribute('tabindex', '-1');
                notice.focus();
            } finally {
                if (gen === state.gen && page?.kind === 'editor') update();
            }
        };

        const retireNarrator = async () => {
            if (!retire || retire.disabled || state.saving) return;
            if (!window.confirm('Retire ' + (ed.base.name || 'this narrator') + '? It is hidden here, and the next load of this save leaves it out. Older saves keep it, and its conversation stays stored.')) return;
            const gen = state.gen;
            state.saving = true;
            update();
            setNotice('info', 'Retiring…');
            try {
                await api('/narrators', {body: {playthrough_id: playthroughId, narrator_id: item.id, expected_revision: item.revision, action: 'retire'}});
                state.saving = false;
                if (gen !== state.gen) return;
                announce('Retired ' + (ed.base.name || 'the narrator') + '.');
                page.release?.();
                navigate(href({playthrough: playthroughId}));
            } catch (error) {
                state.saving = false;
                if (gen !== state.gen) return;
                setNotice('error', 'Not retired: ' + explain(error));
                update();
            }
        };
        showModal('editor', item ? (base0.name || 'Unnamed narrator') : 'New Narrator', [head, notice, errors, form], {
            focus,
            dirty,
            profilesChanged: () => {
                const chosen = readForm().profile_id;
                fillProfiles(Number.isNaN(chosen) ? ed.base.profile_id : chosen);
                if (!dirty()) ed.base = readForm();
                update();
            },
            release: () => { ed.base = readForm(); ed.exact = null; },
            cleanup: () => voice?.cleanup(),
        });
        page.flash = (kind, message) => { setNotice(kind, message); notice.setAttribute('tabindex', '-1'); notice.focus(); };
        selectTab(state.editorTab);
        if (item?.retired) setNotice('info', 'This narrator is retired: Skyrim leaves it out from the next load on, and it is shown here read-only. Loading an older save that still has it shows it again.');
        if (voice) voice.activate();
        update();
        if (focus && item === null) fields.name.focus();
    };

    route();
    loadProfiles();
})();
