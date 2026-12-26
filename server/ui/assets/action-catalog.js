/**
 * Action Catalog: groups the server-rendered rows by category, filters them, and edits one action at a time.
 *
 * Each row has an inline on/off switch where its metadata projection (data-ac-meta, from ActionCatalog::read)
 * declares enabled. The switch writes PUT /edit/action-metadata/{owner}/{id} with the row's expected_revision and
 * X-Chim-Request: action-metadata, and shows only what the server answers. A group header's switch turns every shown
 * action of that category on or off through POST /edit/action-metadata/batch, with revisions read fresh first.
 *
 * The editor dialog has three tabs: Text (label, summary, description, return message), Behaviour (enabled, Ask
 * before doing this, category, the action's typed values such as max_price, and its cooldown) and When offered (the
 * offer rules). Text and Behaviour edit the metadata projection; the cooldown and rules edit the offer policy
 * (data-ac-policy, from ActionEligibility::project) through PUT /edit/action-policy/{owner}/{id} with
 * X-Chim-Request: action-policy. Both share one row revision, so one Save sends the metadata first and then the
 * policy at the revision the first write returned. Reset to default resets the metadata and clears the policy.
 * A stale revision, a refusal and an unknown outcome keep the draft and are shown in the editor.
 *
 * A plugin declaration carries no projection: the page never starts the plugin host. Opening one reads
 * GET /edit/action-metadata once per page (a failed read is not cached) and matches that exact owner and
 * case-sensitive action ID: an accepted provider's projection gets the same editor; a saved row reported under
 * `unowned` and a missing provider get a read-only notice.
 *
 * A plugin content action (content.actions) carries a projection like a built-in, with the plugin's own settings
 * on Behaviour. Test an NPC opens the offer preview (GET /edit/npc and /edit/action-offer-preview/...). Interact
 * recipes edit the stock recipes through /edit/interact-compositions. Nothing is read until the user asks.
 * Every server or user value is placed with textContent or a form value, never as markup.
 */
(() => {
    'use strict';
    const root = document.querySelector('.action-catalog-page');
    if (!root) return;
    const search = root.querySelector('#ac-search-input');
    const summary = root.querySelector('#ac-summary');
    const listStatus = root.querySelector('[data-ac-list-status]');
    const list = root.querySelector('[data-ac-list]');
    const empty = root.querySelector('[data-ac-empty]');
    const emptyText = root.querySelector('[data-ac-empty-text]');
    const rows = Array.from(root.querySelectorAll('[data-ac-row]'));
    const dialog = root.querySelector('#ac-detail-dialog');
    const dialogTitle = root.querySelector('#ac-detail-title');
    const dialogSubtitle = root.querySelector('#ac-detail-subtitle');
    const dialogBody = root.querySelector('#ac-detail-body');
    const editorForm = root.querySelector('[data-ac-editor]');
    const guard = root.querySelector('[data-ac-guard]');
    const topHost = root.querySelector('[data-ac-top]');
    const panels = { text: root.querySelector('[data-ac-panel="text"]'), behaviour: root.querySelector('[data-ac-panel="behaviour"]'), offered: root.querySelector('[data-ac-panel="offered"]') };
    const tabs = Array.from(root.querySelectorAll('[data-ac-tab]'));
    const advancedHost = root.querySelector('[data-ac-advanced]');
    const statusLine = root.querySelector('[data-ac-status]');
    const saveButton = root.querySelector('[data-ac-save]');
    const resetButton = root.querySelector('[data-ac-reset-all]');
    const pluginsReadable = root.dataset.pluginStatus === 'ok';
    const state = { query: '', status: 'all', category: 'all' };
    let opener = null;

    // Mark the shell's Action Catalog tab when the shell offers one.
    const tab = document.querySelector('.config-navigation [data-entity="actions"]');
    tab?.classList.add('active'); tab?.closest('.tab-group')?.classList.add('active'); tab?.setAttribute('aria-current', 'page');

    const plural = (count, one, many) => count + ' ' + (count === 1 ? one : many);
    const rowByKey = (key) => rows.find((row) => row.dataset.key === key);
    const templateOf = (key) => Array.from(root.querySelectorAll('template[data-ac-detail]')).find((candidate) => candidate.dataset.acDetail === key);
    rows.forEach((row, index) => { row.dataset.order = String(index); });

    // ---- Shared helpers ---------------------------------------------------------------------------------

    const MARKER = 'action-metadata';
    // The fields this page edits, in the server's order. Anything else in a projection is not shown.
    const FIELDS = [
        { name: 'enabled', label: 'Offer this action', type: 'boolean' },
        // DialogueActions::askFirst sends the label as the Allow or Cancel prompt; NpcActionOutcomes names a plugin result by it.
        { name: 'label', label: 'Label', type: 'string', note: 'The name on this page, and on the in-game Allow or Cancel prompt when Ask Before Doing This is on.' },
        { name: 'description', label: 'Description', type: 'string', rows: 3, note: 'What the model is told this action does and when to use it.' },
        // ActionMetadata::applyToRows puts the summary in the prompt row the model reads.
        { name: 'summary', label: 'Summary', type: 'string', rows: 1, note: 'The one line the model sees in its list of actions. This page shows it too.' },
        { name: 'max_price', label: 'Price cap', type: 'integer', unit: 'gold', note: 'The highest price a sale may ask. 0 turns sales off.' },
        // take_gold_from_player's bound; its limits and default come from the projection.
        { name: 'max_amount', label: 'Maximum gold', type: 'integer', unit: 'gold' },
        // rent_room's fee; its limits and default come from the projection. It is neither a cap nor a sale price.
        { name: 'cost_gold', label: 'Room fee', type: 'integer', unit: 'gold' },
        // hire_carriage's and hire_ferry's driver roster: one exact name per line. The only field whose text keeps line breaks.
        { name: 'allowed_npc_names', label: 'Allowed drivers', type: 'string', rows: 6, multiline: true, note: 'One exact driver name per line.' },
        { name: 'return_message', label: 'Result message', type: 'string', rows: 1, optional: true, note: 'Told to the NPC on its next turn, once the game reports the action happened. Tokens: {{npc}} {{player}} {{target}} {{item}} {{amount}} {{result}}. Empty uses the standard wording.' },
        { name: 'confirmation', label: 'Ask before doing this', type: 'string', note: 'Ask shows Allow and Cancel in game first. Cancel stops it, and the NPC is told it did not happen.' },
        { name: 'category', label: 'Category', type: 'string' },
        // ActionFollowUp: one more turn for the NPC after the game reports the action done.
        { name: 'follow_up', label: 'Follow-Up Turn', type: 'boolean', note: 'After the game reports this action done, the NPC speaks again on its own, with its actions offered, so it can go on from the result (for example eat or equip an item it was just given). Never more than one follow-up per player line.' },
        { name: 'follow_up_instruction', label: 'Follow-Up Direction', type: 'string', rows: 2, optional: true, note: 'What the NPC is told on that turn. Tokens: {{npc}} {{player}} {{action}} {{item}} {{result}}. Empty uses the standard wording.' },
    ];
    // The Text tab's fields, in the order they are shown; every other field is on Behaviour.
    const TEXT_ORDER = ['label', 'summary', 'description', 'return_message'];
    // Labels of the option values the server sends for confirmation and category.
    const OPTION_LABELS = {
        none: 'Do it without asking', ask: 'Ask Allow or Cancel first',
        movement: 'Movement', companion: 'Companion', combat: 'Combat', magic: 'Magic', trade: 'Trade', items: 'Items', social: 'Social',
        services: 'Services', crime: 'Crime', plans: 'Plans & tasks', books_music: 'Books & Music', narrator: 'Narrator', other: 'Other', custom: 'Custom',
    };
    // ActionMetadata::CATEGORIES, then the plugin declarations' own group.
    const CATEGORY_ORDER = ['movement', 'companion', 'combat', 'magic', 'trade', 'items', 'social', 'services', 'crime', 'plans', 'books_music', 'narrator', 'other', 'custom', 'plugin'];
    const groupLabel = (category) => (category === 'plugin' ? 'Plugin actions' : OPTION_LABELS[category] || category);
    // A line under a group's header. Per-narrator on/off is kept on the Narrators page, not here.
    const GROUP_NOTES = {
        narrator: { text: 'Per-narrator on/off lives on the Narrators page.', link: 'Narrators', href: '/configuration?tab=narration' },
    };
    const CORE = 'core';
    const ID_PATTERN = /^[a-z][a-z0-9_]{0,63}$/;
    // A plugin owner is its manifest id and its action ID is the wire name, kept case-sensitive
    // (ActionMetadata::acceptsOwner / acceptsActionId).
    const PLUGIN_OWNER_PATTERN = /^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/;
    const PLUGIN_OWNER_MAX = 64;
    const PLUGIN_ID_PATTERN = /^[A-Za-z][A-Za-z0-9_]{0,63}$/;
    // A typed value a plugin declares; its name is never one of the text fields above.
    const VALUE_NAME_PATTERN = /^[a-z][a-z0-9_]{0,63}$/;
    const TEXT_FIELDS = FIELDS.slice(0, 4);
    const isCore = (saved) => saved.owner === CORE;
    // A plugin content action is edited with the same fields as a built-in; its projection says so.
    const isContent = (saved) => saved.content === true;
    const pluginKeyOk = (owner, id) => typeof owner === 'string' && owner.length <= PLUGIN_OWNER_MAX && PLUGIN_OWNER_PATTERN.test(owner)
        && typeof id === 'string' && PLUGIN_ID_PATTERN.test(id);
    const CONTROL = /\p{C}/u;
    // A multiline field keeps its line breaks as LF, whether they arrive as CRLF, CR or LF; other text is left as is.
    const normalized = (spec, value) => (spec.multiline && typeof value === 'string' ? value.replace(/\r\n?/g, '\n') : value);
    // One editor per action key, kept while the page is open so closing the dialog never loses a draft.
    const editors = new Map();
    // Saved policy projections and drafts by action key, kept for the same reason.
    const policies = new Map();
    // The editor and policy of the open action, and the key of that action, set before its editor exists.
    let current = null;
    let currentPolicy = null;
    let openKey = null;
    let confirmReset = false;
    let resetting = false;

    const isObject = (value) => value !== null && typeof value === 'object' && !Array.isArray(value);
    const isInt = (value) => Number.isInteger(value) && value >= 0;
    const typed = (type, value) => (type === 'boolean' ? typeof value === 'boolean'
        : type === 'integer' ? Number.isInteger(value) : type === 'number' ? Number.isFinite(value) : typeof value === 'string');
    // Integer and number fields are edited as text in a number input and sent as numbers.
    const numeric = (spec) => spec.type === 'integer' || spec.type === 'number';

    /** Whether one field of a projection has every value this page needs; a missing or odd field stays read-only. */
    function usableField(spec, field) {
        if (!isObject(field) || field.type !== spec.type || !typed(spec.type, field.default) || !typed(spec.type, field.effective)
            || (field.supplied !== null && !typed(spec.type, field.supplied))) return false;
        if (spec.type === 'string' && Array.isArray(field.options)) return field.options.every((option) => typeof option === 'string');
        if (spec.type === 'string') return isInt(field.min_length) && isInt(field.max_length) && field.min_length <= field.max_length;
        if (spec.type === 'integer') return Number.isInteger(field.minimum) && Number.isInteger(field.maximum) && field.minimum <= field.maximum;
        if (spec.type === 'number') return Number.isFinite(field.minimum) && Number.isFinite(field.maximum) && field.minimum <= field.maximum;
        return true;
    }

    /** Whether a projection names a declared action this page may address. */
    function validProjection(action) {
        if (!isObject(action) || !isInt(action.revision) || !isObject(action.fields) || !Array.isArray(action.problems)) return false;
        return action.owner === CORE ? typeof action.id === 'string' && ID_PATTERN.test(action.id) : pluginKeyOk(action.owner, action.id);
    }

    const humanize = (name) => name.charAt(0).toUpperCase() + name.slice(1).replace(/_/g, ' ');
    const TYPE_WORDS = { boolean: 'on or off', integer: 'whole number', number: 'number', string: 'text' };
    /**
     * The specs of a plugin projection: the four text fields, then each typed value it declares, in the
     * server's order and with the server's type. No core unit, cap or relabel applies to these.
     */
    function pluginSpecs(saved) {
        const specs = TEXT_FIELDS.filter((spec) => Object.hasOwn(saved.fields, spec.name));
        Object.keys(saved.fields).forEach((name) => {
            if (TEXT_FIELDS.some((spec) => spec.name === name) || !VALUE_NAME_PATTERN.test(name)) return;
            const field = saved.fields[name];
            const type = isObject(field) && Object.hasOwn(TYPE_WORDS, field.type) ? field.type : null;
            if (!type) return;
            const long = type === 'string' && isInt(field.max_length) && field.max_length > 120;
            specs.push({
                name, label: humanize(name), type, value: true, rows: long ? 3 : undefined,
                note: 'Declared by the plugin as ' + name + ' (' + TYPE_WORDS[type] + ') and passed to the action when it runs.',
            });
        });
        return specs;
    }

    /** The settings a plugin content action declares, after its standard fields, with the plugin's label and note. */
    function settingSpecs(saved) {
        return Object.entries(saved.fields).filter(([name, field]) => VALUE_NAME_PATTERN.test(name) && isObject(field) && field.setting === true
            && Object.hasOwn(TYPE_WORDS, field.type)).map(([name, field]) => ({
            name, type: field.type, setting: true, optional: field.optional === true,
            label: typeof field.label === 'string' && field.label !== '' ? field.label : humanize(name),
            note: typeof field.note === 'string' && field.note !== '' ? field.note : undefined,
        }));
    }

    // A sale projection carries sale_blocked_by_invalid_override; only a core sale declares the price cap.
    const isSale = (saved) => isCore(saved) && (typeof saved.sale_blocked_by_invalid_override === 'boolean' || Object.hasOwn(saved.fields, 'max_price'));
    // The fields this action declares. A sale always declares its price cap, so a sale without one shows it read-only;
    // any other field the projection does not name is not shown at all.
    const specsOf = (saved) => (isContent(saved) ? [...FIELDS.filter((spec) => Object.hasOwn(saved.fields, spec.name)), ...settingSpecs(saved)]
        : !isCore(saved) ? pluginSpecs(saved) : FIELDS.filter((spec) => Object.hasOwn(saved.fields, spec.name) || (spec.name === 'max_price' && isSale(saved))))
        .map((spec) => saved.owner === 'core' && saved.id === 'hire_carriage' && spec.name === 'cost_gold'
            ? { ...spec, label: 'Carriage fare' }
            : saved.owner === 'core' && saved.id === 'hire_ferry' && spec.name === 'cost_gold'
                ? { ...spec, label: 'Ferry fare' }
                : spec);
    const fieldOf = (saved, spec) => (Object.hasOwn(saved.fields, spec.name) && usableField(spec, saved.fields[spec.name]) ? saved.fields[spec.name] : null);
    const fieldNamed = (saved, name) => fieldOf(saved, FIELDS.find((candidate) => candidate.name === name));
    const problemsFor = (saved, name) => saved.problems.filter((problem) => isObject(problem) && problem.field === name && typeof problem.reason === 'string');
    const actionProblems = (saved) => saved.problems.filter((problem) => isObject(problem) && typeof problem.reason === 'string'
        && (typeof problem.field !== 'string' || !specsOf(saved).some((spec) => spec.name === problem.field)));
    // Whether anything is stored: a valid override or a value the server skips. A revision above 0 alone is not.
    const hasOverrides = (saved) => (typeof saved.has_overrides === 'boolean' ? saved.has_overrides
        : saved.problems.length > 0 || specsOf(saved).some((spec) => (fieldOf(saved, spec)?.supplied ?? null) !== null));
    // The saved fields that decide whether the action is offered at all. A sale also stops on its price cap,
    // take_gold_from_player on its maximum, rent_room on its fee and hire_carriage and hire_ferry on their fee and driver roster,
    // when the projection declares them.
    // A plugin action stops on enabled and on each typed value it declares, as its server guards do.
    const gateFields = (saved) => (isContent(saved) ? ['enabled'] : !isCore(saved) ? ['enabled', ...pluginSpecs(saved).filter((spec) => spec.value).map((spec) => spec.name)]
        : isSale(saved) ? ['enabled', 'max_price']
            : ['enabled', ...['max_amount', 'cost_gold', 'allowed_npc_names'].filter((name) => Object.hasOwn(saved.fields, name))]);
    const gateProblem = (saved, problem) => isObject(problem) && typeof problem.reason === 'string'
        && (typeof problem.field !== 'string' || problem.field === '' || gateFields(saved).includes(problem.field));
    // A sale says so itself: a stored enabled or price cap the server cannot apply, or an unreadable override, stops
    // every sale. Another action has no flag; the server leaves it unoffered on an unreadable override or a stored
    // enabled it rejects (CompanionOrders::policyFor), so the same problems mark it here.
    const saleBlocked = (saved) => (isSale(saved) ? saved.sale_blocked_by_invalid_override === true
        : typeof saved.blocked_by_invalid_override === 'boolean' ? saved.blocked_by_invalid_override
            : saved.problems.some((problem) => gateProblem(saved, problem)));
    const blockReasons = (saved) => saved.problems.filter((problem) => gateProblem(saved, problem)).map((problem) => problem.reason);
    // The fixed scopes an action is offered in, when the projection names them. They are never written.
    const SCOPE_LABELS = { npc: 'NPC dialogue', director: 'Director' };
    const scopesOf = (saved) => (Array.isArray(saved.scopes) && saved.scopes.every((scope) => typeof scope === 'string' && /^[a-z][a-z0-9_]{0,31}$/.test(scope))
        ? saved.scopes : null);

    const display = (spec, value) => (spec.type === 'boolean' ? (value ? 'On' : 'Off')
        : typeof value === 'string' && Object.hasOwn(OPTION_LABELS, value) && (spec.name === 'confirmation' || spec.name === 'category') ? OPTION_LABELS[value]
            : value === '' ? '(empty)' : String(value));

    const make = (tag, attributes = {}, text) => {
        const node = document.createElement(tag);
        Object.entries(attributes).forEach(([name, value]) => {
            if (value === false || value === null || value === undefined) return;
            node.setAttribute(name, value === true ? '' : String(value));
        });
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const button = (text, attributes, extra = '') => make('button', { type: 'button', class: ('action-button secondary ' + extra).trim(), ...attributes }, text);

    const actionPath = (ed, suffix = '') => root.dataset.apiBase + '/' + encodeURIComponent(ed.owner) + '/' + encodeURIComponent(ed.id) + suffix;

    // Only a refusal stated in readable JSON has a known outcome; a lost connection, a server failure or an
    // unreadable answer leaves a write's outcome unknown.
    async function api(url, method = 'GET', body, marker = MARKER) {
        const write = body !== undefined;
        let reply;
        try {
            reply = await fetch(url, {
                method, cache: 'no-store', credentials: 'same-origin',
                headers: { Accept: 'application/json', ...(write ? { 'Content-Type': 'application/json', 'X-Chim-Request': marker } : {}) },
                ...(write ? { body: JSON.stringify(body) } : {}),
            });
        } catch {
            throw Object.assign(new Error('The server could not be reached.'), { unknown: true });
        }
        const value = await reply.json().catch(() => null);
        if (!reply.ok) {
            const message = isObject(value) && typeof value.error === 'string' ? value.error : '';
            throw Object.assign(new Error(message || 'The server answered HTTP ' + reply.status + '.'), {
                status: reply.status, code: message, body: isObject(value) ? value : null, unknown: message === '' || reply.status >= 500,
            });
        }
        if (!isObject(value)) throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
        return value;
    }

    function describe(error) {
        if (error.code === 'invalid_origin') return 'The server refused a change it could not confirm came from this page. Reload the page and try again.';
        if (error.code === 'forbidden') return 'This server accepts changes only from a browser on its own machine.';
        if (error.code === 'revision_exhausted') return 'This action has used every revision number, so this server cannot store another change to it.';
        if (error.status === 404) return 'This action is no longer editable on this server. Reload the page.';
        return error.message;
    }

    // ---- Rows: switch, badges, grouping and filters ------------------------------------------------------

    /** The projection a row shows: its editor's saved state, else the one rendered with the page. */
    function metaOf(key) {
        const ed = editors.get(key);
        if (ed) return ed.saved;
        let saved = null;
        try { saved = JSON.parse(templateOf(key)?.dataset.acMeta || 'null'); } catch { saved = null; }
        return validProjection(saved) ? saved : null;
    }

    /** The editor of one action, created from its rendered projection when it has none yet; null without one. */
    function editorOf(key) {
        if (editors.has(key)) return editors.get(key);
        const saved = metaOf(key);
        return saved ? newEditor(key, saved) : null;
    }

    /**
     * Shows the effective instruction in one copy of an action's Advanced details, and says whether it is the supplied
     * text or a saved override. A field the projection did not send is left as rendered.
     */
    function paintEffectiveText(scope, description, plugin = false) {
        if (!description) return;
        const instruction = scope.querySelector('[data-ac-effective-instruction]');
        const note = scope.querySelector('[data-ac-instruction-note]');
        if (instruction && instruction.textContent !== description.effective) instruction.textContent = description.effective;
        if (note) {
            note.textContent = description.supplied === null
                ? (plugin ? 'The text the plugin declares. Edit Description to change it.' : 'The supplied text. Edit Description to change it.')
                : 'Your saved Description. The supplied text is its default.';
        }
        // A plugin's details start with the provider-written note; a projection replaces it with the text.
        if (plugin) {
            scope.querySelector('[data-ac-instruction-default]')?.setAttribute('hidden', '');
            instruction?.removeAttribute('hidden');
            note?.removeAttribute('hidden');
        }
    }

    /** Shows a saved projection on its row (switch, label, summary, badges and group) and in an open editor's title. */
    function syncRow(key, saved) {
        const row = rowByKey(key);
        if (!row) return;
        const enabled = fieldNamed(saved, 'enabled');
        const slot = row.querySelector('[data-ac-switch-slot]');
        let toggle = slot.querySelector('[data-ac-toggle]');
        if (enabled && !toggle) {
            const wrap = make('label', { class: 'chim-switch ac-switch' });
            toggle = make('input', { type: 'checkbox', role: 'switch', 'data-ac-toggle': key });
            wrap.append(toggle, make('span', { 'aria-hidden': 'true' }));
            slot.append(wrap);
        }
        if (toggle) {
            toggle.checked = enabled ? enabled.effective === true && !saleBlocked(saved) : false;
            toggle.disabled = !enabled;
        }
        row.dataset.enabled = enabled ? (enabled.effective === true && !saleBlocked(saved) ? '1' : '0') : '';
        row.dataset.metaChanged = hasOverrides(saved) ? '1' : '0';
        const confirmation = fieldNamed(saved, 'confirmation');
        const badge = (name) => row.querySelector('[data-ac-badge="' + name + '"]');
        if (badge('ask')) badge('ask').hidden = !(confirmation && confirmation.effective === 'ask');
        badge('changed').hidden = !hasOverrides(saved);
        const blocked = badge('blocked');
        blocked.hidden = !saleBlocked(saved);
        blocked.textContent = isSale(saved) ? 'Sale unavailable' : 'Not offered';
        // A switched-on action that another setting still holds back (ActionCatalog::needs) says so; off says nothing more.
        if (badge('needs')) badge('needs').hidden = row.dataset.enabled !== '1';

        const description = fieldNamed(saved, 'description');
        const summaryField = fieldNamed(saved, 'summary');
        const rowText = row.querySelector('[data-ac-row-text]');
        if (rowText && description && summaryField) {
            const text = summaryField.effective.trim() !== '' ? summaryField.effective : description.effective;
            if (rowText.textContent !== text) rowText.textContent = text;
        }
        if (dialog.open && openKey === key) paintEffectiveText(advancedHost, description, !isCore(saved) && !isContent(saved));
        const label = fieldNamed(saved, 'label');
        const name = row.querySelector('.action-name-text');
        if (label && label.effective.trim() !== '') {
            if (name.textContent !== label.effective) name.textContent = label.effective;
            if (dialog.open && openKey === key && dialogTitle.textContent !== label.effective) dialogTitle.textContent = label.effective;
            // Search keeps the ID, family and owner, and matches both the shown label and the default one.
            if (row.dataset.searchFixed !== undefined) row.dataset.search = [row.dataset.searchFixed, label.effective, label.default].join(' ').toLowerCase();
        }
        toggle?.setAttribute('aria-label', 'Offer ' + name.textContent);
        const category = fieldNamed(saved, 'category');
        if (category && category.effective !== row.dataset.category) {
            row.dataset.category = category.effective;
            if (groupsBuilt) placeRow(row);
        }
        if (groupsBuilt) applyFilters();
    }

    /** Shows the Rules and Cooldown badges of a saved policy on its row. */
    function syncPolicyRow(key, saved) {
        const row = rowByKey(key);
        if (!row) return;
        const rules = row.querySelector('[data-ac-badge="rules"]');
        const cooldown = row.querySelector('[data-ac-badge="cooldown"]');
        if (rules) rules.hidden = saved.restricted !== true;
        if (cooldown) cooldown.hidden = saved.custom_cooldown !== true;
        row.dataset.policyChanged = isObject(saved.policy) && Object.keys(saved.policy).length > 0 ? '1' : '0';
        if (groupsBuilt) applyFilters();
    }

    // Groups, one per category, in the catalog's order; a category saved later gets its group when a row needs it.
    const groups = new Map();
    let groupsBuilt = false;
    function groupFor(category) {
        if (groups.has(category)) return groups.get(category);
        const id = 'ac-group-' + category.replace(/[^a-z0-9_-]/g, '');
        const section = make('section', { class: 'ac-group', 'data-ac-group': category, 'aria-labelledby': id });
        const head = make('div', { class: 'ac-group-head' });
        const title = make('h2', { id }, groupLabel(category));
        const count = make('span', { class: 'ac-group-count' });
        head.append(title, count);
        let toggle = null;
        if (category !== 'plugin') {
            const wrap = make('label', { class: 'chim-switch ac-switch ac-group-switch', title: 'Turn every shown ' + groupLabel(category) + ' action on or off' });
            toggle = make('input', { type: 'checkbox', role: 'switch', 'data-ac-group-toggle': category, 'aria-label': 'All shown ' + groupLabel(category) + ' actions on' });
            wrap.append(make('b', { 'aria-hidden': 'true' }, 'All'), toggle, make('span', { 'aria-hidden': 'true' }));
            head.append(wrap);
        }
        const body = make('div', { class: 'ac-group-rows' });
        section.append(head);
        const groupNote = GROUP_NOTES[category];
        if (groupNote) {
            const line = make('p', { class: 'ac-group-note' }, groupNote.text + ' ');
            line.append(make('a', { href: (root.dataset.uiBase || '') + groupNote.href }, groupNote.link));
            section.append(line);
        }
        section.append(body);
        const group = { category, section, body, count, toggle };
        groups.set(category, group);
        const known = (name) => (CATEGORY_ORDER.includes(name) ? CATEGORY_ORDER.indexOf(name) : CATEGORY_ORDER.length);
        const after = Array.from(groups.values()).filter((other) => other !== group && known(other.category) > known(category))
            .sort((left, right) => known(left.category) - known(right.category))[0];
        list.insertBefore(section, after ? after.section : null);
        return group;
    }

    /** Puts a row in its category's group, keeping the page's order within it. */
    function placeRow(row) {
        const group = groupFor(row.dataset.category || 'custom');
        const order = Number(row.dataset.order);
        const next = Array.from(group.body.children).find((other) => other !== row && Number(other.dataset.order) > order);
        group.body.insertBefore(row, next || null);
    }

    const statusMatch = (row) => {
        switch (state.status) {
            case 'on': return row.dataset.enabled !== '0';
            case 'off': return row.dataset.enabled === '0';
            case 'changed': return row.dataset.metaChanged === '1' || row.dataset.policyChanged === '1';
            case 'builtin': return row.dataset.source === 'builtin';
            // Plugin covers both a plugin's PHP declarations and its content.actions.
            case 'plugin': return row.dataset.source === 'plugin' || row.dataset.source === 'content';
            default: return true;
        }
    };
    const queryMatch = (row, query) => query === '' || row.dataset.search.includes(query);
    const visibleRows = () => rows.filter((row) => !row.hidden);
    const switchable = (row) => row.dataset.owner && row.dataset.id && row.querySelector('[data-ac-toggle]:not(:disabled)') !== null;

    /** Applies the search, status and category filters, counts each category chip, and paints the group switches. */
    function applyFilters() {
        const query = state.query.trim().toLowerCase();
        const counts = { all: 0 };
        let shown = 0;
        rows.forEach((row) => {
            const base = statusMatch(row) && queryMatch(row, query);
            if (base) {
                counts.all += 1;
                counts[row.dataset.category] = (counts[row.dataset.category] || 0) + 1;
            }
            const match = base && (state.category === 'all' || state.category === row.dataset.category);
            row.hidden = !match;
            if (match) shown += 1;
        });
        root.querySelectorAll('[data-ac-count]').forEach((node) => { node.textContent = String(counts[node.dataset.acCount] || 0); });
        // A category with no action at all has no chip; the chosen one stays so it can be left.
        root.querySelectorAll('[data-ac-chip]').forEach((chip) => {
            const category = chip.dataset.acChip;
            chip.hidden = state.category !== category && !rows.some((row) => row.dataset.category === category);
            root.querySelector('#ac-category-' + category).disabled = chip.hidden;
        });
        groups.forEach((group) => {
            const members = Array.from(group.body.children).filter((row) => !row.hidden);
            group.section.hidden = members.length === 0;
            group.count.textContent = String(members.length);
            if (!group.toggle) return;
            const targets = members.filter(switchable);
            const on = targets.filter((row) => row.dataset.enabled === '1').length;
            group.toggle.disabled = targets.length === 0 || bulkBusy;
            group.toggle.checked = targets.length > 0 && on === targets.length;
            group.toggle.indeterminate = on > 0 && on < targets.length;
        });
        summary.textContent = shown === rows.length ? plural(rows.length, 'action', 'actions') : shown + ' of ' + plural(rows.length, 'action', 'actions');
        const filtered = query !== '' || state.status !== 'all' || state.category !== 'all';
        empty.hidden = shown > 0;
        if (shown === 0) {
            emptyText.textContent = state.status === 'plugin' && query === ''
                ? root.dataset.pluginEmpty || 'No plugin actions are listed.'
                : filtered ? (query === '' ? 'No actions match these filters.' : 'No actions match "' + state.query.trim() + '". Search looks at the label, ID and owner.')
                    + (!pluginsReadable ? ' Plugin actions could not be read, so they were not searched.' : '')
                    : 'No actions found.';
        }
    }

    function resetFilters() {
        state.query = '';
        state.status = 'all';
        state.category = 'all';
        search.value = '';
        root.querySelector('#ac-status-all').checked = true;
        root.querySelector('#ac-category-all').checked = true;
        applyFilters();
        search.focus();
    }

    search.addEventListener('input', () => { state.query = search.value; applyFilters(); });
    search.addEventListener('keydown', (event) => {
        // Escape clears a non-empty search instead of leaving it applied out of sight.
        if (event.key === 'Escape' && search.value !== '') {
            event.preventDefault();
            state.query = '';
            search.value = '';
            applyFilters();
        }
    });
    root.querySelectorAll('input[name="ac-status"]').forEach((radio) => radio.addEventListener('change', () => { state.status = radio.value; applyFilters(); }));
    root.querySelectorAll('input[name="ac-category"]').forEach((radio) => radio.addEventListener('change', () => { state.category = radio.value; applyFilters(); }));

    // ---- Inline switch and category switch ----------------------------------------------------------------

    const say = (text) => { listStatus.textContent = text; };

    /** Moves a policy's revision along after a metadata write on the same row, when both had read the same revision. */
    function followRevision(key, before, after) {
        if (before === after) return;
        const entry = policyOf(key);
        if (entry && entry.saved.revision === before) entry.saved = { ...entry.saved, revision: after };
    }

    /** Saves one row's switch at once with its revision; the row shows only what the server answers. */
    async function toggleRow(key, input) {
        const ed = editorOf(key);
        const name = rowByKey(key)?.querySelector('.action-name-text')?.textContent || key;
        if (!ed || ed.saved === null || ed.busy || ed.unknown || !fieldNamed(ed.saved, 'enabled')) {
            const meta = metaOf(key);
            if (meta) syncRow(key, meta); else input.checked = !input.checked;
            return;
        }
        const enabled = input.checked;
        const before = ed.saved.revision;
        input.disabled = true;
        ed.busy = true;
        say('Saving ' + name + '…');
        try {
            const value = await api(actionPath(ed), 'PUT', { expected_revision: before, set: { enabled }, reset: [] });
            if (!validProjection(value.action) || value.action.owner !== ed.owner || value.action.id !== ed.id) throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
            ed.busy = false;
            adopt(ed, value.action, true);
            followRevision(key, before, ed.saved.revision);
            say(name + ' is ' + (enabled ? 'on' : 'off') + '.');
        } catch (error) {
            ed.busy = false;
            const returned = error.body && validProjection(error.body.action) && error.body.action.owner === ed.owner && error.body.action.id === ed.id ? error.body.action : null;
            if (error.status === 409 && error.code === 'stale_revision' && returned) {
                adopt(ed, returned, true);
                say(name + ' was not changed: it was saved elsewhere first. The switch shows the saved state; try again.');
            } else {
                say(name + ' was not changed: ' + (error.unknown ? 'the outcome is unknown. Reload the page. ' : '') + describe(error));
            }
            syncRow(key, ed.saved);
        } finally {
            input.disabled = false;
        }
    }

    let bulkBusy = false;
    /** Turns every shown, switchable action of one category on or off in one batch, with revisions read fresh. */
    async function toggleGroup(category, input) {
        const enabled = input.checked;
        const group = groups.get(category);
        const targets = Array.from(group.body.children).filter((row) => !row.hidden && switchable(row));
        if (targets.length === 0) { applyFilters(); return; }
        if (!window.confirm('Turn ' + (enabled ? 'on ' : 'off ') + plural(targets.length, 'shown action', 'shown actions') + ' in ' + groupLabel(category) + '?')) { applyFilters(); return; }
        bulkBusy = true;
        applyFilters();
        say('Saving…');
        try {
            // Fresh revisions, so the batch never overwrites a newer save; one stale row writes nothing.
            const fresh = await api(root.dataset.apiBase);
            const byKey = new Map((Array.isArray(fresh.actions) ? fresh.actions : []).filter(validProjection).map((action) => [action.owner + '\n' + action.id, action]));
            const changes = targets.map((row) => byKey.get(row.dataset.owner + '\n' + row.dataset.id)).filter((action) => action && Object.hasOwn(action.fields, 'enabled'))
                .map((action) => ({ owner: action.owner, id: action.id, expected_revision: action.revision, set: { enabled }, reset: [] }));
            if (changes.length === 0) { say('Nothing to change: none of the shown actions has a switch.'); return; }
            const answer = await api(root.dataset.apiBase + '/batch', 'POST', { changes });
            (Array.isArray(answer.actions) ? answer.actions : []).filter(validProjection).forEach((action) => {
                const row = rows.find((candidate) => candidate.dataset.owner === action.owner && candidate.dataset.id === action.id);
                if (!row) return;
                const ed = editorOf(row.dataset.key);
                if (!ed) return;
                const before = ed.saved.revision;
                adopt(ed, action, true);
                const read = byKey.get(action.owner + '\n' + action.id);
                followRevision(row.dataset.key, read ? read.revision : before, action.revision);
            });
            say('Turned ' + (enabled ? 'on ' : 'off ') + plural(changes.length, 'action', 'actions') + ' in ' + groupLabel(category) + '.');
        } catch (error) {
            say('Not saved: ' + describe(error) + (error.status === 409 ? ' Another change was saved first. Reload the page and try again.' : ''));
        } finally {
            bulkBusy = false;
            applyFilters();
        }
    }

    list.addEventListener('change', (event) => {
        const toggle = event.target.closest('[data-ac-toggle]');
        if (toggle) { toggleRow(toggle.dataset.acToggle, toggle); return; }
        const groupToggle = event.target.closest('[data-ac-group-toggle]');
        if (groupToggle) toggleGroup(groupToggle.dataset.acGroupToggle, groupToggle);
    });

    // Up and Down move between the rows that are shown.
    list.addEventListener('keydown', (event) => {
        const control = event.target.closest('[data-ac-open]');
        if (!control || (event.key !== 'ArrowDown' && event.key !== 'ArrowUp')) return;
        const visible = Array.from(list.querySelectorAll('[data-ac-row]')).filter((row) => !row.hidden && !row.closest('.ac-group')?.hidden);
        const next = visible[visible.indexOf(control.closest('[data-ac-row]')) + (event.key === 'ArrowDown' ? 1 : -1)];
        if (next) {
            event.preventDefault();
            next.querySelector('[data-ac-open]').focus();
        }
    });

    // ---- Action metadata editor -------------------------------------------------------------------------

    /** The draft of a saved projection: Override where an override is saved, otherwise Default. */
    function freshDraft(saved) {
        const draft = {};
        specsOf(saved).forEach((spec) => {
            const field = fieldOf(saved, spec);
            if (!field) return;
            const value = field.supplied !== null ? field.supplied : field.default;
            draft[spec.name] = { mode: field.supplied !== null ? 'override' : 'default', value: numeric(spec) ? String(value) : normalized(spec, value), clear: false };
        });
        return draft;
    }

    // Whether a draft value is the default; an override equal to the default stores nothing new.
    const sameAsDefault = (spec, field, entry) => (numeric(spec) ? entry.value.trim() === String(field.default)
        : spec.type === 'boolean' ? entry.value === field.default : normalized(spec, entry.value) === normalized(spec, field.default));

    function fieldDirty(saved, spec, entry) {
        const field = fieldOf(saved, spec);
        if (!field || !entry) return false;
        if (entry.mode === 'default') return field.supplied !== null || entry.clear;
        if (field.supplied === null) return !sameAsDefault(spec, field, entry);
        return numeric(spec) ? entry.value.trim() !== String(field.supplied) : entry.value !== normalized(spec, field.supplied);
    }
    const dirtyFields = (ed) => specsOf(ed.saved).filter((spec) => fieldDirty(ed.saved, spec, ed.draft[spec.name]));
    const isDirty = (ed) => ed.saved !== null && dirtyFields(ed).length > 0;

    /** Mirrors the server's bounds so a bad value is marked before any request; the server still decides. */
    function fieldError(spec, field, entry) {
        if (entry.mode !== 'override') return '';
        if (spec.type === 'integer') {
            const text = entry.value.trim();
            // A plugin may declare a negative minimum; core bounds start at 0, so they still refuse a sign.
            const number = /^-?\d+$/.test(text) ? Number(text) : NaN;
            return Number.isSafeInteger(number) && number >= field.minimum && number <= field.maximum
                ? '' : 'Enter a whole number from ' + field.minimum + ' to ' + field.maximum + '.';
        }
        if (spec.type === 'number') {
            const text = entry.value.trim();
            const number = /^-?\d+(\.\d+)?$/.test(text) ? Number(text) : NaN;
            return Number.isFinite(number) && number >= field.minimum && number <= field.maximum
                ? '' : 'Enter a number from ' + field.minimum + ' to ' + field.maximum + '.';
        }
        if (spec.type === 'string' && Array.isArray(field.options)) {
            return field.options.includes(entry.value) ? '' : 'Choose one of the listed values.';
        }
        if (spec.type === 'string') {
            if (spec.optional && entry.value === '') return '';
            if (entry.value.trim() === '') return 'Enter text, or press Use default.';
            const value = normalized(spec, entry.value);
            if (spec.multiline) {
                if (CONTROL.test(value.replace(/\n/g, ''))) return 'Control characters other than line breaks are not allowed.';
            } else if (CONTROL.test(value)) {
                return 'Line breaks and control characters are not allowed.';
            }
            const length = Array.from(value).length;
            if (length < field.min_length || length > field.max_length) {
                return 'Use ' + field.min_length + ' to ' + field.max_length + ' characters; this has ' + length + '.';
            }
        }
        return '';
    }

    /** Takes a server projection as the saved state; with keepDraft, fields the user had changed keep their draft. */
    function adopt(ed, action, keepDraft) {
        const before = ed.saved;
        const draft = freshDraft(action);
        if (keepDraft && before) {
            specsOf(action).forEach((spec) => {
                const entry = ed.draft[spec.name];
                if (draft[spec.name] && fieldDirty(before, spec, entry)) {
                    draft[spec.name] = { ...entry, clear: entry.clear && problemsFor(action, spec.name).length > 0 };
                }
            });
        }
        ed.saved = action;
        ed.draft = draft;
        ed.errors = {};
        // A projection read from the server settles any earlier conflict or unknown outcome.
        ed.conflict = null;
        ed.conflictKnown = false;
        ed.unknown = false;
        syncRow(ed.key, action);
        if (mounted(ed)) render(ed);
    }

    /** Keeps one editor per action key; saved is a valid projection, or null for a read-only notice. */
    function newEditor(key, saved) {
        const ed = {
            key, saved, owner: saved?.owner, id: saved?.id, draft: saved ? freshDraft(saved) : {},
            errors: {}, message: null, busy: false, unknown: false, conflict: null, conflictKnown: false, ui: null,
        };
        editors.set(key, ed);
        return ed;
    }

    const mounted = (ed) => ed !== null && ed.ui !== null && current === ed && dialog.open;

    /**
     * Builds the metadata parts of the open editor: notices above the tabs, the Text and Behaviour fields and the
     * read-only scopes in Advanced. It is rebuilt after each server answer; typing only repaints it.
     */
    function render(ed) {
        const ui = ed.ui;
        ui.top.replaceChildren();
        ui.text.replaceChildren();
        ui.behaviour.replaceChildren();
        ui.advanced.replaceChildren();
        ui.fields = {};
        if (ed.saved === null) {
            ui.text.append(make('p', { class: 'ac-section-text' }, 'The saved metadata could not be read, so this action stays read-only here. Reload the page to try again.'));
            paint();
            return;
        }
        if (saleBlocked(ed.saved)) {
            // The action fails closed here, so the defaults shown below are not what dialogue would use.
            const note = make('div', { class: 'ac-notice ac-notice-error ac-meta-blocked', 'data-ac-meta-blocked': true });
            const lead = make('p');
            lead.append(make('strong', {}, isSale(ed.saved) ? 'Sale unavailable.' : 'Action not offered.'),
                ' A saved value cannot be applied, so NPCs ' + (isSale(ed.saved) ? 'cannot offer or complete a sale' : 'are not offered this action') + ' until it is repaired.');
            note.append(lead);
            const reasons = blockReasons(ed.saved);
            if (reasons.length) {
                const items = make('ul');
                reasons.forEach((reason) => items.append(make('li', {}, reason)));
                note.append(items);
            }
            note.append(make('p', {}, 'Remove the invalid saved value and save, or reset to default.'));
            ui.top.append(note);
        }
        const general = actionProblems(ed.saved);
        if (general.length) {
            const note = make('div', { class: 'ac-notice ac-notice-error' });
            note.append(make('p', {}, 'Some saved values are not valid for this action and are skipped. Reset to default removes them.'));
            const items = make('ul');
            general.forEach((problem) => items.append(make('li', {}, problem.reason)));
            note.append(items);
            ui.top.append(note);
        }
        ui.review = make('div', { class: 'ac-notice ac-notice-error ac-meta-review', 'data-ac-meta-review': true, tabindex: '-1', hidden: true });
        ui.top.append(ui.review);

        const specs = specsOf(ed.saved);
        TEXT_ORDER.forEach((name) => { const spec = specs.find((candidate) => candidate.name === name); if (spec) ui.text.append(renderField(ed, spec)); });
        specs.filter((spec) => !TEXT_ORDER.includes(spec.name)).forEach((spec) => ui.behaviour.append(renderField(ed, spec)));
        if (!ui.text.childElementCount) ui.text.append(make('p', { class: 'ac-section-text' }, 'This action has no text to edit.'));

        if (isCore(ed.saved) || isContent(ed.saved)) {
            const scopes = scopesOf(ed.saved);
            if (scopes) {
                const facts = make('dl', { class: 'ac-facts' });
                const value = make('dd', {}, scopes.length ? scopes.map((scope) => SCOPE_LABELS[scope] || scope).join(', ') : 'None');
                facts.append(make('dt', {}, 'Offered in'), value);
                ui.advanced.append(facts);
            }
        } else {
            const facts = make('dl', { class: 'ac-facts', 'data-ac-meta-provenance': true });
            const owner = make('dd');
            owner.append(make('code', {}, ed.saved.owner));
            facts.append(make('dt', {}, 'Accepted owner'), owner, make('dt', {}, 'Offered in'), make('dd', {}, 'Wherever its provider offers it on a turn'));
            ui.advanced.append(facts, make('p', { class: 'helper-text' }, 'Saved values apply only while this provider is registered and offers the action.'));
        }
        paint();
    }

    /** One compact field: its label, its control, Use default, its hint and any saved problem. */
    function renderField(ed, spec) {
        const field = fieldOf(ed.saved, spec);
        const base = 'ac-meta-' + spec.name;
        const box = make('div', { class: 'ac-field', 'data-field': spec.name });
        if (!field) {
            box.append(make('p', { class: 'helper-text' }, spec.label + ': the server did not send this value, so it cannot be edited here.'));
            return box;
        }
        const head = make('div', { class: 'ac-field-head' });
        const pill = make('span', { class: 'ac-badge ac-badge-changed', hidden: true }, 'Changed');
        const dirtyMark = make('span', { class: 'ac-badge', hidden: true }, 'Unsaved');
        const useDefault = button('Use default', { 'data-ac-use-default': spec.name }, 'ac-small-button');
        const hintId = base + '-hint';
        const errorId = base + '-error';
        const noteId = base + '-note';
        let input;
        if (spec.type === 'boolean') {
            input = make('input', { type: 'checkbox', role: 'switch', id: base + '-value', 'data-ac-value': spec.name, 'aria-describedby': errorId + (spec.note ? ' ' + noteId : '') });
            const check = make('label', { class: 'chim-switch ac-field-switch', for: base + '-value' });
            check.append(input, make('span', { 'aria-hidden': 'true' }), make('strong', {}, spec.label));
            head.append(check);
        } else {
            head.append(make('label', { for: base + '-value' }, spec.label));
            input = Array.isArray(field.options)
                ? make('select', { id: base + '-value', 'data-ac-value': spec.name })
                : spec.rows
                    ? make('textarea', { id: base + '-value', rows: spec.rows, 'data-ac-value': spec.name, spellcheck: spec.multiline ? 'false' : 'true', 'data-ac-multiline': spec.multiline || null })
                    : make('input', numeric(spec)
                        ? { type: 'number', inputmode: spec.type === 'integer' ? 'numeric' : 'decimal', min: field.minimum, max: field.maximum, step: spec.type === 'integer' ? 1 : 'any', id: base + '-value', 'data-ac-value': spec.name }
                        : { type: 'text', id: base + '-value', autocomplete: 'off', 'data-ac-value': spec.name });
            if (Array.isArray(field.options)) {
                field.options.forEach((option) => input.append(make('option', { value: option }, OPTION_LABELS[option] || humanize(option))));
            }
            input.setAttribute('aria-describedby', [spec.note ? noteId : '', hintId, errorId].filter(Boolean).join(' '));
        }
        head.append(pill, dirtyMark, useDefault);
        box.append(head);
        if (spec.type !== 'boolean') box.append(input);
        const hint = make('p', { class: 'helper-text ac-meta-hint', id: hintId });
        const error = make('p', { class: 'ac-meta-error', id: errorId, hidden: true });
        if (spec.note) box.append(make('p', { class: 'helper-text ac-meta-note', id: noteId }, spec.note));
        box.append(hint, error);
        let clear = null;
        const problems = problemsFor(ed.saved, spec.name);
        if (problems.length) {
            const note = make('div', { class: 'ac-meta-problem' });
            problems.forEach((problem) => note.append(make('p', {}, problem.reason)));
            clear = button('Remove the invalid saved value', { 'data-ac-clear': spec.name });
            note.append(clear);
            box.append(note);
        }
        ed.ui.fields[spec.name] = { box, pill, dirtyMark, input, hint, error, clear, useDefault };
        return box;
    }

    /** Shows the draft in one field: the default until the user types, then their value. */
    function paintField(ed, spec) {
        const parts = ed.ui.fields[spec.name];
        const field = fieldOf(ed.saved, spec);
        const entry = ed.draft[spec.name];
        if (!parts || !field || !entry) return;
        const locked = ed.busy || ed.unknown || resetting;
        const overriding = entry.mode === 'override';
        parts.input.disabled = locked;
        const shown = overriding ? entry.value : (numeric(spec) ? String(field.default) : normalized(spec, field.default));
        if (spec.type === 'boolean') parts.input.checked = shown;
        else if (parts.input.value !== shown) parts.input.value = shown;
        parts.pill.hidden = field.supplied === null;
        parts.dirtyMark.hidden = !fieldDirty(ed.saved, spec, entry);
        parts.useDefault.hidden = !overriding || (field.supplied === null && sameAsDefault(spec, field, entry));
        parts.useDefault.disabled = locked;
        const defaultWords = 'Default: ' + display(spec, normalized(spec, field.default)) + (spec.unit ? ' ' + spec.unit : '');
        if (spec.type === 'string' && !Array.isArray(field.options)) {
            parts.hint.textContent = Array.from(shown).length + ' / ' + field.max_length;
        } else if (numeric(spec)) {
            parts.hint.textContent = field.minimum + ' to ' + field.maximum + (spec.unit ? ' ' + spec.unit : '') + ' · ' + defaultWords;
        } else {
            parts.hint.textContent = defaultWords;
        }
        const message = ed.errors[spec.name] || '';
        parts.error.textContent = message;
        parts.error.hidden = message === '';
        if (message) parts.input.setAttribute('aria-invalid', 'true'); else parts.input.removeAttribute('aria-invalid');
        if (parts.clear) {
            parts.clear.disabled = locked || overriding;
            parts.clear.textContent = entry.clear ? 'Keep the invalid saved value' : 'Remove the invalid saved value';
            parts.clear.setAttribute('aria-pressed', entry.clear ? 'true' : 'false');
        }
    }

    /** The panel for a stale revision or an unknown outcome. The draft is never touched until the user chooses. */
    function paintReview(ed) {
        const panel = ed.ui.review;
        if (!panel) return;
        if (!ed.unknown && !ed.conflictKnown) { panel.hidden = true; panel.replaceChildren(); return; }
        panel.replaceChildren();
        const actions = make('div', { class: 'ac-meta-buttons' });
        if (ed.conflict) {
            const changed = specsOf(ed.saved).filter((spec) => {
                const before = fieldOf(ed.saved, spec);
                const after = fieldOf(ed.conflict, spec);
                return !before || !after || before.supplied !== after.supplied;
            }).map((spec) => spec.label);
            panel.append(make('p', {}, 'Not saved. This action was changed elsewhere (now revision ' + ed.conflict.revision + '). Your changes are kept.'));
            panel.append(make('p', {}, changed.length ? 'Changed elsewhere: ' + changed.join(', ') + '.' : 'Only the revision moved.'));
            actions.append(
                button('Keep my changes', { 'data-ac-review-keep': true }),
                button('Use the saved values', { 'data-ac-review-discard': true }),
            );
        } else {
            panel.append(make('p', {}, ed.unknown
                ? 'The server did not confirm whether this was saved. Your changes are kept. Read the saved values before saving again.'
                : 'Not saved. This action was changed elsewhere. Your changes are kept. Read the saved values to review them.'));
            actions.append(button(ed.busy ? 'Reading…' : 'Read saved values', { 'data-ac-review-read': true, disabled: ed.busy }));
        }
        panel.append(actions);
        panel.hidden = false;
    }

    /** Reads the saved values after a conflict without a body or an unknown outcome. */
    async function reread(ed) {
        ed.busy = true;
        paint();
        try {
            const value = await api(actionPath(ed));
            if (!validProjection(value.action) || value.action.owner !== ed.owner || value.action.id !== ed.id) throw new Error('The server sent an answer this page cannot read.');
            ed.busy = false;
            if (ed.unknown) {
                // Fields the lost write did save now match the draft, so they are no longer marked unsaved.
                adopt(ed, value.action, true);
                ed.message = { text: 'Read revision ' + ed.saved.revision + '. Changes still marked Unsaved were not stored.' };
            } else {
                ed.conflict = value.action;
            }
        } catch (error) {
            ed.message = { text: 'The saved values could not be read: ' + describe(error) + ' Your changes are kept.', error: true, keep: true };
        } finally {
            ed.busy = false;
        }
        if (!mounted(ed)) return;
        render(ed);
        (ed.conflictKnown ? ed.ui.review : statusLine).focus();
    }

    /** The metadata write a draft asks for, null when nothing changed, or false after marking the bad fields. */
    function metadataChange(ed) {
        const errors = {};
        const set = {};
        const reset = [];
        dirtyFields(ed).forEach((spec) => {
            const field = fieldOf(ed.saved, spec);
            const entry = ed.draft[spec.name];
            if (entry.mode === 'default') { reset.push(spec.name); return; }
            const problem = fieldError(spec, field, entry);
            if (problem) { errors[spec.name] = problem; return; }
            set[spec.name] = numeric(spec) ? Number(entry.value.trim()) : normalized(spec, entry.value);
        });
        ed.errors = errors;
        const invalid = specsOf(ed.saved).find((spec) => errors[spec.name]);
        if (invalid) {
            ed.message = { text: 'Nothing was saved. Fix the marked ' + (Object.keys(errors).length === 1 ? 'field' : 'fields') + ' first.', error: true, keep: true };
            paint();
            showTabOf(ed.ui.fields[invalid.name].box);
            ed.ui.fields[invalid.name].input.focus();
            return false;
        }
        if (Object.keys(set).length === 0 && reset.length === 0) return null;
        return { expected_revision: ed.saved.revision, set, reset };
    }

    /** Sends one revision-checked metadata write and says whether it was saved; the editor shows only what the server answers. */
    async function write(ed, method, url, body, sentSet) {
        ed.busy = true;
        ed.message = { text: method === 'PUT' ? 'Saving…' : 'Resetting…', keep: true };
        paint();
        let focus = 'status';
        let saved = false;
        try {
            const value = await api(url, method, body);
            if (!validProjection(value.action) || value.action.owner !== ed.owner || value.action.id !== ed.id) {
                throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
            }
            ed.busy = false;
            adopt(ed, value.action, false);
            const folded = sentSet.filter((name) => ed.saved.fields[name]?.supplied === null);
            ed.message = {
                text: (method === 'PUT' ? (value.changed === false ? 'Nothing changed.' : 'Saved.') : 'Back to default.')
                    + (folded.length ? ' A value equal to the default is kept as the default.' : ''),
            };
            saved = true;
        } catch (error) {
            if (error.status === 409 && error.code === 'stale_revision') {
                ed.conflictKnown = true;
                ed.conflict = error.body && validProjection(error.body.action) && error.body.action.owner === ed.owner && error.body.action.id === ed.id ? error.body.action : null;
                ed.message = { text: 'Not saved: this action changed elsewhere.', error: true, keep: true };
                focus = 'review';
            } else if (error.unknown) {
                ed.unknown = true;
                ed.message = { text: 'Outcome unknown: ' + describe(error), error: true, keep: true };
                focus = 'review';
            } else {
                const name = specsOf(ed.saved).find((spec) => error.status === 400 && error.code.startsWith(spec.name + ' '))?.name;
                if (name) ed.errors[name] = error.code;
                ed.message = { text: 'Not saved: ' + describe(error) + ' Your changes are kept.', error: true, keep: true };
                focus = name || 'status';
            }
        } finally {
            ed.busy = false;
        }
        if (mounted(ed)) {
            render(ed);
            if (focus === 'review') ed.ui.review.focus();
            else if (ed.ui.fields[focus]) { showTabOf(ed.ui.fields[focus].box); ed.ui.fields[focus].input.focus(); }
        }
        return saved;
    }

    // ---- Plugin metadata, read on demand -------------------------------------------------------------

    // One list read per page. A failed read is forgotten so Try again reads again.
    let listRead = null;
    function readList() {
        if (!listRead) {
            listRead = api(root.dataset.apiBase).then((value) => {
                if (!Array.isArray(value.actions) || !Array.isArray(value.unowned)) {
                    throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
                }
                syncPluginRows(value.actions);
                return value;
            });
            listRead.catch(() => { listRead = null; });
        }
        return listRead;
    }

    /** The plugin declarations on this page, by exact owner and action ID. */
    const remoteKeys = () => Array.from(root.querySelectorAll('template[data-ac-remote-owner]'))
        .map((source) => ({ key: source.dataset.acDetail, owner: source.dataset.acRemoteOwner, id: source.dataset.acRemoteId }));

    /** Gives each accepted projection an editor and shows it on its row; an editor already open keeps its own state. */
    function syncPluginRows(actions) {
        remoteKeys().forEach(({ key, owner, id }) => {
            if (editors.has(key)) return;
            const action = actions.find((candidate) => validProjection(candidate) && candidate.owner === owner && candidate.id === id);
            if (action) syncRow(key, newEditor(key, action).saved);
        });
    }

    /** One read-only state in the Text tab: loading, a stored row with no owner, no provider, or a failed read. */
    function remoteNotice(kind, lead, text, retry) {
        const box = make('div', { class: 'ac-notice' + (kind === 'error' || kind === 'unowned' ? ' ac-notice-error' : ''), role: 'status', tabindex: '-1', 'data-ac-meta-state': kind });
        const line = make('p');
        if (lead) line.append(make('strong', {}, lead), ' ');
        line.append(text);
        box.append(line);
        if (retry) {
            const again = button('Try again', { 'data-ac-meta-retry': true });
            again.addEventListener('click', retry);
            const actions = make('div', { class: 'ac-meta-buttons' });
            actions.append(again);
            box.append(actions);
        }
        panels.text.replaceChildren(box);
        panels.behaviour.replaceChildren(make('p', { class: 'ac-section-text' }, 'Nothing to edit until the plugin publishes metadata for this action.'));
        return box;
    }

    /** Reads the accepted provider's projection for this declaration and shows the editor or a read-only state. */
    function mountRemote(key, owner, id) {
        if (!pluginKeyOk(owner, id)) {
            remoteNotice('error', 'Not editable.', 'This declaration\'s owner or action ID cannot hold saved metadata.');
            return;
        }
        remoteNotice('loading', '', 'Reading saved metadata…');
        readList().then((value) => {
            // Closed, or reopened since: that opening shows its own result.
            if (!dialog.open || openKey !== key) return;
            const action = value.actions.find((candidate) => validProjection(candidate) && candidate.owner === owner && candidate.id === id);
            if (action) {
                attachEditor(editors.get(key) || newEditor(key, action));
                return;
            }
            const stored = value.unowned.find((row) => isObject(row) && row.owner === owner && row.id === id);
            if (stored) {
                const revision = isInt(stored.revision) ? ' (revision ' + stored.revision + ')' : '';
                remoteNotice('unowned', 'Saved metadata not applied.',
                    'Saved metadata exists for this action' + revision + ', but no accepted provider owns it now. It cannot be edited or reset here. Enable the plugin or fix its registration, then reload.');
            } else {
                remoteNotice('absent', 'No editable metadata.',
                    'The plugin declares this action but publishes no editable metadata for it. It may not opt in, or it may be disabled, refused for a shared ID, or not registered.');
            }
        }, (error) => {
            if (!dialog.open || openKey !== key) return;
            const text = error.code === 'forbidden' ? 'This server shows action metadata only to a browser on its own machine.' : describe(error);
            remoteNotice('error', 'Saved metadata could not be read.', text, () => mountRemote(key, owner, id));
        });
    }

    /** Shows one metadata editor in the open dialog, keeping its draft from any earlier opening. */
    function attachEditor(ed) {
        ed.ui = { top: topHost.querySelector('[data-ac-top-meta]'), text: panels.text, behaviour: behaviourMetaHost, advanced: advancedHost.querySelector('[data-ac-advanced-meta]') || make('div'), fields: {} };
        current = ed;
        if (isDirty(ed) && !ed.busy) ed.message = { text: 'Your unsaved changes from earlier are still here.', keep: true };
        render(ed);
    }

    // ---- Offer policy: cooldown (Behaviour) and rules (When offered) -------------------------------------

    const POLICY_MARKER = 'action-policy';
    const POLICY_LISTS = [
        { name: 'allow_npcs', label: 'Only these NPCs', note: 'One name per line. Every other NPC loses this action.' },
        { name: 'deny_npcs', label: 'Never these NPCs', note: 'One name per line. Always wins.' },
        { name: 'allow_knowledge_tags', label: 'Only NPCs with these knowledge tags', note: 'One tag per line, matched against the NPC\'s Oghma knowledge tags.' },
        { name: 'deny_knowledge_tags', label: 'Never NPCs with these knowledge tags', note: 'One tag per line. Always wins.' },
    ];
    const POLICY_NAME_MAX = 64;
    const POLICY_NAMES_MAX = 32;
    // The NPC states a context rule may require or forbid (ActionEligibility::STATES), with their words.
    const RULE_STATES = { in_combat: 'In combat', weapon_drawn: 'Weapon drawn', sitting: 'Sitting', sleeping: 'Sleeping', sneaking: 'Sneaking' };
    const RULE_LOCATIONS = [{ name: 'allow_locations', label: 'Only in places named' }, { name: 'deny_locations', label: 'Never in places named' }];
    // Plugin state keys a plugin sets on the NPC with CHIM_API.SetActorState (ActorStates::KEY_PATTERN, ActionEligibility::MAX_STATE_KEYS).
    const RULE_ACTOR_STATES = [{ name: 'require_actor_state', label: 'Only when the NPC has' }, { name: 'forbid_actor_state', label: 'Hide when the NPC has' }];
    const STATE_KEY_PATTERN = /^[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.[a-z][a-z0-9_]{0,31}$/;
    const STATE_KEYS_MAX = 8;
    // Factions the answering NPC is in (ActionEligibility::FACTION_PATTERN, MAX_FACTIONS) and the player's state
    // (ActionEligibility::PLAYER_FLAGS or a plugin key set on the player).
    const RULE_FACTIONS = [{ name: 'require_game_faction', label: 'Only when the NPC is in' }, { name: 'forbid_game_faction', label: 'Hide when the NPC is in' }];
    const FACTION_PATTERN = /^[^\/:*?"<>|\u0000-\u001f]{1,250}\.es[mpl]:[0-9A-Fa-f]{1,8}$/;
    const FACTIONS_MAX = 16;
    const RULE_PLAYER_STATES = [{ name: 'require_player_state', label: 'Only when the player has' }, { name: 'forbid_player_state', label: 'Hide when the player has' }];
    const PLAYER_FLAGS = ['in_combat', 'weapon_drawn', 'sneaking'];

    const policyLines = (text) => text.split(/\r\n?|\n/).map((line) => line.trim()).filter((line) => line !== '');
    const sameList = (left, right) => left.length === right.length && left.every((value, index) => value === right[index]);
    const badNames = (names) => names.length > POLICY_NAMES_MAX || names.some((name) => name.length > POLICY_NAME_MAX || CONTROL.test(name));

    /** The policy a draft asks for, in the server's stored form, or an error naming the first bad field. */
    function policyFromDraft(entry) {
        const out = {};
        for (const spec of POLICY_LISTS) {
            if (!entry.saved.fields.includes(spec.name)) continue;
            const names = policyLines(entry.draft[spec.name]);
            if (badNames(names)) return { error: spec.label + ': up to ' + POLICY_NAMES_MAX + ' names of at most ' + POLICY_NAME_MAX + ' characters.', tab: 'offered' };
            if (names.length) out[spec.name] = names;
        }
        if (entry.saved.fields.includes('role_check') && entry.draft.role_check) out.role_check = true;
        if (entry.saved.fields.includes('role_names')) {
            const names = policyLines(entry.draft.role_names);
            if (badNames(names)) return { error: 'Extra role names: up to ' + POLICY_NAMES_MAX + ' names of at most ' + POLICY_NAME_MAX + ' characters.', tab: 'offered' };
            if (names.length) out.role_names = names;
        }
        if (entry.saved.fields.includes('available_to')) {
            const who = ['npc', 'follower'].filter((name) => entry.draft['who_' + name]);
            if (who.length === 0) return { error: 'Offered to: choose NPCs, followers or both.', tab: 'offered' };
            if (who.length === 1) out.available_to = who;
            const required = Object.keys(RULE_STATES).filter((name) => entry.draft['state_' + name] === 'require');
            const forbidden = Object.keys(RULE_STATES).filter((name) => entry.draft['state_' + name] === 'forbid');
            if (required.length) out.require_state = required;
            if (forbidden.length) out.forbid_state = forbidden;
            if (entry.draft.location_type !== 'any') out.location_type = entry.draft.location_type;
            for (const spec of RULE_LOCATIONS) {
                const names = policyLines(entry.draft[spec.name]);
                if (badNames(names)) return { error: spec.label + ': up to ' + POLICY_NAMES_MAX + ' names of at most ' + POLICY_NAME_MAX + ' characters.', tab: 'offered' };
                if (names.length) out[spec.name] = names;
            }
            const from = entry.draft.hours_from.trim();
            const to = entry.draft.hours_to.trim();
            if ((from === '') !== (to === '')) return { error: 'Game hours: give both hours, or neither.', tab: 'offered' };
            if (from !== '') {
                if (!/^([0-9]|1[0-9]|2[0-3])$/.test(from) || !/^([0-9]|1[0-9]|2[0-3])$/.test(to)) return { error: 'Game hours: whole hours from 0 to 23.', tab: 'offered' };
                out.hours_from = Number(from);
                out.hours_to = Number(to);
            }
            if (entry.draft.rechat !== 'allow') out.rechat = entry.draft.rechat;
        }
        for (const spec of RULE_ACTOR_STATES) {
            if (!entry.saved.fields.includes(spec.name)) continue;
            const keys = [...new Set(policyLines(entry.draft[spec.name]))].sort();
            if (keys.length > STATE_KEYS_MAX || keys.some((key) => !STATE_KEY_PATTERN.test(key))) {
                return { error: 'Plugin state: up to ' + STATE_KEYS_MAX + ' keys such as my-mod.follower, one per line.', tab: 'offered' };
            }
            if (keys.length) out[spec.name] = keys;
        }
        if ((out.require_actor_state || []).some((key) => (out.forbid_actor_state || []).includes(key))) {
            return { error: 'Plugin state: a key cannot be both required and hidden.', tab: 'offered' };
        }
        for (const spec of RULE_FACTIONS) {
            if (!entry.saved.fields.includes(spec.name)) continue;
            const factions = [...new Set(policyLines(entry.draft[spec.name]))];
            if (factions.length > FACTIONS_MAX || factions.some((faction) => !FACTION_PATTERN.test(faction))) {
                return { error: 'Factions: up to ' + FACTIONS_MAX + ' factions such as Skyrim.esm:0005C84E, one per line.', tab: 'offered' };
            }
            if (factions.length) out[spec.name] = factions;
        }
        for (const spec of RULE_PLAYER_STATES) {
            if (!entry.saved.fields.includes(spec.name)) continue;
            const facts = [...new Set(policyLines(entry.draft[spec.name]))].sort();
            if (facts.length > STATE_KEYS_MAX || facts.some((fact) => !PLAYER_FLAGS.includes(fact) && !STATE_KEY_PATTERN.test(fact))) {
                return { error: 'Player state: up to ' + STATE_KEYS_MAX + ' of ' + PLAYER_FLAGS.join(', ') + ' or plugin keys such as my-mod.hungry.', tab: 'offered' };
            }
            if (facts.length) out[spec.name] = facts;
        }
        if (entry.saved.fields.includes('scene_moods')) {
            const moods = moodChoices(entry.saved).filter((mood) => entry.draft['mood_' + mood]);
            if (moods.length) out.scene_moods = moods;
        }
        if (entry.saved.cooldown && entry.saved.fields.includes('cooldown_seconds')) {
            const text = entry.draft.cooldown_seconds.trim();
            if (text !== '') {
                if (!/^(0|[1-9][0-9]{0,5})$/.test(text) || Number(text) > entry.saved.cooldown.maximum) {
                    return { error: 'Cooldown: a whole number of seconds from 0 to ' + entry.saved.cooldown.maximum + ', or empty for the default.', tab: 'behaviour' };
                }
                if (Number(text) !== entry.saved.cooldown.default) out.cooldown_seconds = Number(text);
            }
        }
        return { policy: out };
    }

    /** The scene moods this action can be pinned to, as the server lists them; empty when it has no scene_moods field. */
    const moodChoices = (saved) => (Array.isArray(saved.scene_mood_choices) ? saved.scene_mood_choices.filter((mood) => typeof mood === 'string' && /^[a-z]+$/.test(mood)) : []);

    function policyDraftOf(saved) {
        const stored = isObject(saved.policy) ? saved.policy : {};
        const draft = { role_check: stored.role_check === true, cooldown_seconds: Number.isInteger(stored.cooldown_seconds) ? String(stored.cooldown_seconds) : '' };
        [...POLICY_LISTS.map((spec) => spec.name), 'role_names', ...RULE_LOCATIONS.map((spec) => spec.name), ...RULE_ACTOR_STATES.map((spec) => spec.name),
            ...RULE_FACTIONS.map((spec) => spec.name), ...RULE_PLAYER_STATES.map((spec) => spec.name)].forEach((name) => {
            draft[name] = Array.isArray(stored[name]) ? stored[name].join('\n') : '';
        });
        const who = Array.isArray(stored.available_to) ? stored.available_to : ['npc', 'follower'];
        draft.who_npc = who.includes('npc');
        draft.who_follower = who.includes('follower');
        Object.keys(RULE_STATES).forEach((name) => {
            draft['state_' + name] = (stored.require_state || []).includes(name) ? 'require' : (stored.forbid_state || []).includes(name) ? 'forbid' : 'any';
        });
        draft.location_type = stored.location_type === 'interior' || stored.location_type === 'exterior' ? stored.location_type : 'any';
        draft.hours_from = Number.isInteger(stored.hours_from) ? String(stored.hours_from) : '';
        draft.hours_to = Number.isInteger(stored.hours_to) ? String(stored.hours_to) : '';
        draft.rechat = stored.rechat === 'hide' || stored.rechat === 'only' ? stored.rechat : 'allow';
        moodChoices(saved).forEach((mood) => { draft['mood_' + mood] = Array.isArray(stored.scene_moods) && stored.scene_moods.includes(mood); });
        return draft;
    }

    function policyDirty(entry) {
        if (entry.unreadable) return false;
        const wanted = policyFromDraft(entry);
        if (wanted.error) return true;
        const stored = isObject(entry.saved.policy) ? entry.saved.policy : {};
        const keys = new Set([...Object.keys(stored), ...Object.keys(wanted.policy)]);
        for (const key of keys) {
            const a = stored[key];
            const b = wanted.policy[key];
            if (Array.isArray(a) || Array.isArray(b)) {
                if (!Array.isArray(a) || !Array.isArray(b) || !sameList(a, b)) return true;
            } else if (a !== b) return true;
        }
        return false;
    }
    const policyStored = (entry) => isObject(entry.saved.policy) && Object.keys(entry.saved.policy).length > 0;

    const validPolicy = (value) => isObject(value) && (value.owner === CORE || PLUGIN_OWNER_PATTERN.test(value.owner))
        && typeof value.id === 'string' && ID_PATTERN.test(value.id)
        && isInt(value.revision) && Array.isArray(value.fields) && Array.isArray(value.problems);

    /** The policy entry of one action, created from its rendered projection when needed; null without one. */
    function policyOf(key) {
        if (policies.has(key)) return policies.get(key);
        const source = templateOf(key);
        if (!source || source.dataset.acPolicy === undefined) return null;
        let saved = null;
        try { saved = JSON.parse(source.dataset.acPolicy); } catch { saved = null; }
        if (!validPolicy(saved)) return null;
        const entry = { key, saved, draft: policyDraftOf(saved), busy: false, message: null, unreadable: source.hasAttribute('data-ac-policy-unreadable') };
        policies.set(key, entry);
        return entry;
    }

    /** Builds the cooldown (Behaviour tab) and the rules (When offered tab) of the open action's policy. */
    function renderPolicy(entry) {
        policyCooldownHost.replaceChildren();
        panels.offered.replaceChildren();
        if (!entry) {
            panels.offered.append(make('p', { class: 'ac-section-text' }, templateOf(openKey)?.dataset.acPolicy !== undefined
                ? 'The saved rules could not be read, so they stay read-only here.'
                : 'This action has no offer rules here. The game decides when it is offered.'));
            return;
        }
        if (entry.unreadable) {
            panels.offered.append(make('div', { class: 'ac-notice ac-notice-error' }, 'Saved rules could not be read from the database. Reload the page to edit them.'));
            return;
        }
        const saved = entry.saved;
        const inputs = {};
        const onChange = () => { if (entry.message && !entry.message.error) entry.message = null; paint(); };
        const group = (legendText, body, note) => {
            const box = make('fieldset', { class: 'ac-rule-set' });
            box.append(make('legend', {}, legendText), ...body);
            if (note) box.append(make('p', { class: 'helper-text ac-meta-note' }, note));
            return box;
        };
        const textArea = (name, labelText, rowsCount) => {
            const id = 'ac-policy-' + name;
            const wrap = make('div', { class: 'ac-meta-value' });
            const area = make('textarea', { id, rows: rowsCount, spellcheck: 'false' });
            area.value = entry.draft[name];
            area.addEventListener('input', () => { entry.draft[name] = area.value; onChange(); });
            wrap.append(make('label', { for: id }, labelText), area);
            inputs[name] = area;
            return wrap;
        };

        if (saved.cooldown && saved.fields.includes('cooldown_seconds')) {
            const id = 'ac-policy-cooldown';
            const box = make('div', { class: 'ac-field', 'data-field': 'cooldown_seconds' });
            const head = make('div', { class: 'ac-field-head' });
            const unit = saved.cooldown.unit === 'real' ? 'real' : 'in-game';
            head.append(make('label', { for: id }, 'Cooldown (' + unit + ' seconds)'));
            if (saved.custom_cooldown === true) head.append(make('span', { class: 'ac-badge ac-badge-changed' }, 'Changed'));
            const input = make('input', { type: 'number', id, min: 0, max: saved.cooldown.maximum, step: 1, inputmode: 'numeric', placeholder: String(saved.cooldown.default), 'aria-describedby': id + '-note' });
            input.value = entry.draft.cooldown_seconds;
            input.addEventListener('input', () => { entry.draft.cooldown_seconds = input.value; onChange(); });
            inputs.cooldown_seconds = input;
            box.append(head, input, make('p', { class: 'helper-text ac-meta-note', id: id + '-note' },
                'How long one NPC waits before this action is offered again. Default ' + saved.cooldown.default + '. 0 removes the wait. Empty uses the default.'));
            policyCooldownHost.append(box);
        } else if (saved.cooldown && typeof saved.cooldown.shared_with === 'string') {
            policyCooldownHost.append(make('p', { class: 'helper-text' }, 'Cooldown: shares ' + saved.cooldown.shared_with + '\'s wait (' + saved.cooldown.effective + ' in-game seconds). Edit it there.'));
        }

        if (saved.problems.length) {
            const problem = make('div', { class: 'ac-meta-problem' });
            problem.append(make('p', {}, 'Some saved rules are not valid and are ignored:'));
            const items = make('ul', { class: 'ac-points' });
            saved.problems.filter((text) => typeof text === 'string').forEach((text) => items.append(make('li', {}, text)));
            problem.append(items);
            panels.offered.append(problem);
        }
        panels.offered.append(make('p', { class: 'helper-text' }, 'Rules only remove this action from a line. The game must still offer it.'));
        if (saved.fields.includes('available_to')) {
            const rules = make('div', { class: 'ac-rule-grid' });
            const check = (name, text) => {
                const box = make('input', { type: 'checkbox', id: 'ac-rule-' + name });
                box.checked = entry.draft[name];
                box.addEventListener('change', () => { entry.draft[name] = box.checked; onChange(); });
                inputs[name] = box;
                const label = make('label', { class: 'ac-meta-check', for: 'ac-rule-' + name });
                label.append(box, ' ' + text);
                return label;
            };
            const choose = (name, text, options) => {
                const wrap = make('div', { class: 'ac-meta-value' });
                const select = make('select', { id: 'ac-rule-' + name });
                Object.entries(options).forEach(([value, words]) => select.append(make('option', { value }, words)));
                select.value = entry.draft[name];
                select.addEventListener('change', () => { entry.draft[name] = select.value; onChange(); });
                inputs[name] = select;
                wrap.append(make('label', { for: 'ac-rule-' + name }, text), select);
                return wrap;
            };
            const whoBox = make('div', { class: 'ac-meta-value' });
            whoBox.append(make('span', { class: 'ac-rule-label' }, 'Offered To'), check('who_npc', 'NPCs outside the party'), check('who_follower', 'Followers'));
            rules.append(whoBox);
            Object.entries(RULE_STATES).forEach(([name, words]) => rules.append(choose('state_' + name, words,
                { any: 'Any', require: 'Only when ' + words.toLowerCase(), forbid: 'Hide when ' + words.toLowerCase() })));
            rules.append(choose('location_type', 'Indoors or outdoors', { any: 'Anywhere', interior: 'Only indoors', exterior: 'Only outdoors' }));
            // Plugin content actions are never offered on Rechat turns, so they have no Rechat rule.
            if (saved.fields.includes('rechat')) rules.append(choose('rechat', 'Rechat turns', { allow: 'Normal And Rechat', hide: 'Hide In Rechat', only: 'Only In Rechat' }));
            const hours = make('div', { class: 'ac-meta-value' });
            const hour = (name, text) => {
                const input = make('input', { type: 'number', id: 'ac-rule-' + name, min: 0, max: 23, step: 1, inputmode: 'numeric', class: 'ac-rule-hour' });
                input.value = entry.draft[name];
                input.addEventListener('input', () => { entry.draft[name] = input.value; onChange(); });
                inputs[name] = input;
                return [make('label', { for: 'ac-rule-' + name }, text), input];
            };
            const hourRow = make('div', { class: 'ac-hour-row' });
            hourRow.append(...hour('hours_from', 'From'), ...hour('hours_to', 'to'));
            hours.append(make('span', { class: 'ac-rule-label' }, 'Game Hours'), hourRow);
            rules.append(hours);
            panels.offered.append(group('Who and when', [rules], 'Hours may wrap past midnight, such as 20 to 5. When the game does not report a state, an "Only when" rule hides the action and a "Hide when" rule is skipped.'));
            const places = make('div', { class: 'ac-rule-pair' });
            RULE_LOCATIONS.forEach((spec) => places.append(textArea(spec.name, spec.label, 2)));
            panels.offered.append(group('Places', [places], 'One per line. Part of the location name is enough.'));
        }
        if (RULE_ACTOR_STATES.every((spec) => saved.fields.includes(spec.name))) {
            const states = make('div', { class: 'ac-rule-pair' });
            RULE_ACTOR_STATES.forEach((spec) => states.append(textArea(spec.name, spec.label, 2)));
            panels.offered.append(group('Plugin state', [states],
                'One key per line: a short fact a plugin set on this NPC, such as my-mod.follower. A key that is not set fails "Only when" and is ignored for "Hide when".'));
        }
        if (RULE_FACTIONS.every((spec) => saved.fields.includes(spec.name))) {
            const factions = make('div', { class: 'ac-rule-pair' });
            RULE_FACTIONS.forEach((spec) => factions.append(textArea(spec.name, spec.label, 2)));
            panels.offered.append(group('Factions', [factions],
                'One faction per line as <game file>:<form id>, such as Skyrim.esm:0005C84E (the current follower faction). Read from the game on each line.'));
        }
        if (RULE_PLAYER_STATES.every((spec) => saved.fields.includes(spec.name))) {
            const player = make('div', { class: 'ac-rule-pair' });
            RULE_PLAYER_STATES.forEach((spec) => player.append(textArea(spec.name, spec.label, 2)));
            panels.offered.append(group('Player state', [player],
                'One per line: in_combat, weapon_drawn, sneaking, or a plugin key set on the player, such as my-mod.hungry.'));
        }
        if (saved.fields.includes('scene_moods') && moodChoices(saved).length) {
            const moods = make('div', { class: 'ac-rule-grid' });
            moodChoices(saved).forEach((mood) => {
                const name = 'mood_' + mood;
                const box = make('input', { type: 'checkbox', id: 'ac-rule-' + name });
                box.checked = entry.draft[name] === true;
                box.addEventListener('change', () => { entry.draft[name] = box.checked; onChange(); });
                inputs[name] = box;
                const label = make('label', { class: 'ac-meta-check', for: 'ac-rule-' + name });
                label.append(box, ' ' + mood.charAt(0).toUpperCase() + mood.slice(1));
                moods.append(label);
            });
            panels.offered.append(group('Always Offer When The Scene Mood Is', [moods],
                'This action will always be offered when the scene mood is one of these, Rechat turns included, even when the NPC\'s profile keeps Rechat speech-only or the Rechat rule hides it. '
                + 'The mood is the one the scene classifier last read where the player is now, until it expires; with no mood, none of this applies. '
                + 'The game must still be able to carry the action out, and the other rules and cooldowns still apply. Nothing is chosen by default.'));
        }
        const lists = POLICY_LISTS.filter((spec) => saved.fields.includes(spec.name));
        if (lists.length) {
            const pair = make('div', { class: 'ac-rule-pair' });
            lists.forEach((spec) => {
                const wrap = textArea(spec.name, spec.label, 3);
                wrap.append(make('p', { class: 'helper-text ac-meta-note' }, spec.note));
                pair.append(wrap);
            });
            panels.offered.append(group('NPCs and factions', [pair]));
        }
        if (saved.role && saved.fields.includes('role_check')) {
            const check = make('input', { type: 'checkbox', id: 'ac-policy-role-check' });
            check.checked = entry.draft.role_check;
            check.addEventListener('change', () => { entry.draft.role_check = check.checked; onChange(); });
            const label = make('label', { class: 'ac-meta-check', for: 'ac-policy-role-check' });
            const roleWords = (/^[aeiou]/.test(saved.role) ? 'an ' : 'a ') + saved.role.replace(/_/g, ' ');
            label.append(check, ' Also require the server to recognise ' + roleWords);
            inputs.role_check = check;
            panels.offered.append(group('Role check', [label, textArea('role_names', 'Extra names that count as ' + roleWords + ', one per line', 2)],
                (saved.role_source || '') + ' The game\'s own check still applies first.'));
        } else if (saved.role && saved.role_source) {
            panels.offered.append(group('Role check', [make('p', { class: 'ac-section-text' }, saved.role_source)]));
        }
        entry.inputs = inputs;
    }

    /** Sends the whole policy with its revision and says whether it was saved. */
    async function sendPolicy(entry, policy) {
        entry.busy = true;
        entry.message = { text: 'Saving…', keep: true };
        paint();
        let saved = false;
        try {
            const answer = await api(root.dataset.editBase + '/action-policy/' + encodeURIComponent(entry.saved.owner) + '/' + encodeURIComponent(entry.saved.id), 'PUT',
                { expected_revision: entry.saved.revision, policy }, POLICY_MARKER);
            if (!validPolicy(answer.action)) throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
            entry.saved = answer.action;
            entry.draft = policyDraftOf(answer.action);
            entry.message = { text: answer.changed ? 'Saved.' : 'Nothing changed.' };
            syncPolicyRow(entry.key, entry.saved);
            saved = true;
        } catch (error) {
            if (error.status === 409 && error.body && validPolicy(error.body.action)) {
                entry.saved = error.body.action;
                entry.message = { text: 'Rules not saved: this action was changed elsewhere. Your rules are kept; check them and save again.', error: true, keep: true };
                syncPolicyRow(entry.key, entry.saved);
            } else {
                entry.message = { text: 'Rules not saved: ' + (error.unknown ? 'the outcome is unknown. ' : '') + describe(error) + ' Your changes are kept.', error: true, keep: true };
            }
        } finally {
            entry.busy = false;
        }
        if (currentPolicy === entry && dialog.open) renderPolicy(entry);
        return saved;
    }

    // ---- The editor dialog -------------------------------------------------------------------------------

    // Hosts inside the panels that the metadata and policy parts fill separately.
    const behaviourMetaHost = make('div', { class: 'ac-panel-part' });
    const policyCooldownHost = make('div', { class: 'ac-panel-part' });
    const topMeta = make('div', { 'data-ac-top-meta': true });
    const confirmBox = make('div', { class: 'ac-notice ac-notice-error ac-meta-confirm', role: 'group', 'aria-labelledby': 'ac-meta-confirm-text', hidden: true });
    confirmBox.append(make('p', { id: 'ac-meta-confirm-text' }, 'Reset this action to default? Its text, switch, behaviour, cooldown and rules go back to their defaults, and unsaved changes are discarded.'));
    const confirmButtons = make('div', { class: 'ac-meta-buttons' });
    confirmButtons.append(button('Cancel', { 'data-ac-cancel-reset': true }), button('Reset To Default', { 'data-ac-do-reset': true }, 'ac-danger-button'));
    confirmBox.append(confirmButtons);

    function showTab(name, focus = false) {
        tabs.forEach((control) => {
            const on = control.dataset.acTab === name;
            control.setAttribute('aria-selected', on ? 'true' : 'false');
            control.tabIndex = on ? 0 : -1;
            panels[control.dataset.acTab].hidden = !on;
            if (on && focus) control.focus();
        });
    }
    const showTabOf = (node) => { const panel = node?.closest('[data-ac-panel]'); if (panel) showTab(panel.dataset.acPanel); };
    tabs.forEach((control) => control.addEventListener('click', () => showTab(control.dataset.acTab)));
    editorForm.querySelector('[role="tablist"]').addEventListener('keydown', (event) => {
        const index = tabs.indexOf(event.target);
        if (index < 0) return;
        const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
        const target = event.key === 'Home' ? tabs[0] : event.key === 'End' ? tabs[tabs.length - 1] : step ? tabs[(index + step + tabs.length) % tabs.length] : null;
        if (!target) return;
        event.preventDefault();
        showTab(target.dataset.acTab, true);
    });

    const editorBusy = () => resetting || (current !== null && current.busy) || (currentPolicy !== null && currentPolicy.busy);
    const changeCount = () => (current && current.saved ? dirtyFields(current).length : 0) + (currentPolicy && policyDirty(currentPolicy) ? 1 : 0);
    const anythingStored = () => (current && current.saved && hasOverrides(current.saved)) || (currentPolicy && !currentPolicy.unreadable && policyStored(currentPolicy));

    /** Paints every field, the review panel, the reset confirmation, the status line and the buttons. */
    function paint() {
        if (!dialog.open) return;
        const ed = current && current.saved && current.ui ? current : null;
        if (ed) {
            specsOf(ed.saved).forEach((spec) => paintField(ed, spec));
            paintReview(ed);
        }
        if (currentPolicy && currentPolicy.inputs) Object.values(currentPolicy.inputs).forEach((input) => { input.disabled = currentPolicy.busy || resetting; });
        const busy = editorBusy();
        const changed = changeCount();
        const writeLocked = busy || (current !== null && (current.unknown || current.conflictKnown));
        const wanted = currentPolicy && !currentPolicy.unreadable ? policyFromDraft(currentPolicy) : null;
        saveButton.disabled = writeLocked || changed === 0;
        saveButton.textContent = busy ? 'Saving…' : 'Save';
        resetButton.hidden = !anythingStored() && changed === 0;
        resetButton.disabled = writeLocked;
        confirmBox.hidden = !confirmReset;
        confirmBox.querySelectorAll('button').forEach((control) => { control.disabled = busy; });
        const message = [current?.message, currentPolicy?.message].find((candidate) => candidate && (candidate.error || candidate.keep)) || current?.message || currentPolicy?.message;
        let text;
        let isError = false;
        if (message && (message.keep || changed === 0)) { text = message.text; isError = message.error === true; }
        else if (wanted && wanted.error && changed > 0) { text = wanted.error; isError = true; }
        else if (changed) text = plural(changed, 'unsaved change', 'unsaved changes');
        else text = anythingStored() ? 'Saved changes apply.' : 'Using the defaults.';
        if (statusLine.textContent !== text) statusLine.textContent = text;
        statusLine.classList.toggle('is-error', isError);
    }

    /** Saves the metadata and then the policy, each only when changed, at one revision chain. */
    async function saveAll() {
        if (editorBusy() || changeCount() === 0) return;
        const ed = current && current.saved ? current : null;
        const entry = currentPolicy && !currentPolicy.unreadable ? currentPolicy : null;
        if (ed && (ed.unknown || ed.conflictKnown)) return;
        confirmReset = false;
        if (ed) ed.message = null;
        if (entry) entry.message = null;
        const change = ed && isDirty(ed) ? metadataChange(ed) : null;
        if (change === false) return;
        const wanted = entry && policyDirty(entry) ? policyFromDraft(entry) : null;
        if (wanted && wanted.error) {
            entry.message = { text: wanted.error, error: true, keep: true };
            paint();
            showTab(wanted.tab);
            statusLine.focus();
            return;
        }
        if (change) {
            const before = ed.saved.revision;
            if (!(await write(ed, 'PUT', actionPath(ed), change, Object.keys(change.set)))) { statusLine.focus(); return; }
            followRevision(ed.key, before, ed.saved.revision);
        }
        if (wanted) {
            const before = entry.saved.revision;
            if (await sendPolicy(entry, wanted.policy) && ed && ed.saved.revision === before) ed.saved = { ...ed.saved, revision: entry.saved.revision };
        }
        paint();
        statusLine.focus();
    }

    /** Resets the metadata and clears the policy, each only when something is stored. */
    async function resetAll() {
        const ed = current && current.saved ? current : null;
        const entry = currentPolicy && !currentPolicy.unreadable ? currentPolicy : null;
        confirmReset = false;
        resetting = true;
        paint();
        try {
            if (ed && hasOverrides(ed.saved)) {
                const before = ed.saved.revision;
                resetting = false;
                const ok = await write(ed, 'POST', actionPath(ed, '/reset'), { expected_revision: before }, []);
                resetting = true;
                if (!ok) return;
                followRevision(ed.key, before, ed.saved.revision);
            } else if (ed) {
                ed.draft = freshDraft(ed.saved);
                ed.errors = {};
            }
            if (entry) {
                entry.draft = policyDraftOf(entry.saved);
                if (policyStored(entry)) {
                    const before = entry.saved.revision;
                    resetting = false;
                    if (await sendPolicy(entry, {}) && ed && ed.saved.revision === before) ed.saved = { ...ed.saved, revision: entry.saved.revision };
                } else {
                    renderPolicy(entry);
                }
            }
            if (ed && !ed.message?.error) ed.message = { text: 'Back to default.' };
        } finally {
            resetting = false;
            if (current === ed && ed) render(ed);
            paint();
            statusLine.focus();
        }
    }

    editorForm.addEventListener('submit', (event) => { event.preventDefault(); saveAll(); });
    editorForm.addEventListener('keydown', (event) => {
        // These fields cannot hold line breaks, so Enter in a text box neither adds one nor saves.
        // The driver roster and the rule lists are the exceptions: Enter starts their next line.
        if (event.key === 'Enter' && event.target.matches('textarea[data-ac-value]:not([data-ac-multiline])')) event.preventDefault();
    });
    editorForm.addEventListener('input', (event) => onFieldInput(event));
    editorForm.addEventListener('change', (event) => onFieldInput(event));

    /** Takes a typed metadata value as the draft; the first change to a default field makes it an override. */
    function onFieldInput(event) {
        const ed = current;
        const target = event.target;
        const name = target.dataset?.acValue;
        if (!name || !ed || ed.busy || ed.unknown || ed.saved === null) return;
        const entry = ed.draft[name];
        const spec = specsOf(ed.saved).find((candidate) => candidate.name === name);
        if (!entry || !spec) return;
        entry.mode = 'override';
        entry.clear = false;
        entry.value = target.type === 'checkbox' ? target.checked : normalized(spec, target.value);
        if (ed.errors[name]) {
            ed.errors[name] = fieldError(spec, fieldOf(ed.saved, spec), entry);
            if (!ed.errors[name]) delete ed.errors[name];
        }
        if (ed.message && !ed.message.keep) ed.message = null;
        paint();
    }

    editorForm.addEventListener('click', (event) => {
        const target = event.target.closest('button');
        if (!target || target.disabled) return;
        const ed = current;
        if (target.dataset.acUseDefault && ed) {
            const entry = ed.draft[target.dataset.acUseDefault];
            entry.mode = 'default';
            delete ed.errors[target.dataset.acUseDefault];
            paint();
            ed.ui.fields[target.dataset.acUseDefault]?.input.focus();
        } else if (target.dataset.acClear && ed) {
            const entry = ed.draft[target.dataset.acClear];
            entry.clear = !entry.clear;
            paint();
        } else if (target.hasAttribute('data-ac-reset-all')) {
            confirmReset = true;
            paint();
            confirmBox.querySelector('[data-ac-cancel-reset]').focus();
        } else if (target.hasAttribute('data-ac-cancel-reset')) {
            cancelResetConfirm();
        } else if (target.hasAttribute('data-ac-do-reset')) {
            resetAll();
        } else if ((target.hasAttribute('data-ac-review-keep') || target.hasAttribute('data-ac-review-discard')) && ed) {
            const keep = target.hasAttribute('data-ac-review-keep');
            const before = ed.saved.revision;
            adopt(ed, ed.conflict, keep);
            followRevision(ed.key, before, ed.saved.revision);
            ed.message = { text: keep ? 'Now at revision ' + ed.saved.revision + '. Your changes are kept; check them and save again.' : 'Showing the saved values. Your changes were discarded.' };
            paint();
            statusLine.focus();
        } else if (target.hasAttribute('data-ac-review-read') && ed) {
            reread(ed);
        }
    });

    function cancelResetConfirm() {
        confirmReset = false;
        paint();
        resetButton.focus();
    }

    /** Opens one action in the editor; focus starts on its title and returns to the opener. */
    function openDetails(key, opening) {
        const source = templateOf(key);
        if (!source) return;
        opener = opening;
        openKey = key;
        confirmReset = false;
        dialogTitle.textContent = rowByKey(key)?.querySelector('.action-name-text')?.textContent || source.dataset.title || 'Action';
        const sourceId = rowByKey(key)?.dataset.id || source.dataset.acRemoteId || '';
        // The action's ID stays in the subtitle's tooltip; the subtitle itself reads as words.
        dialogSubtitle.textContent = source.dataset.subtitle || '';
        dialogSubtitle.title = sourceId ? 'ID: ' + sourceId : '';
        topHost.replaceChildren(topMeta, confirmBox);
        topMeta.replaceChildren();
        panels.text.replaceChildren();
        panels.behaviour.replaceChildren(behaviourMetaHost, policyCooldownHost);
        behaviourMetaHost.replaceChildren();
        advancedHost.replaceChildren(source.content.cloneNode(true));
        advancedHost.closest('details').open = false;
        guard.hidden = true;
        showTab('text');
        dialog.showModal();
        current = null;
        currentPolicy = policyOf(key);
        renderPolicy(currentPolicy);
        if (currentPolicy && currentPolicy.message && !currentPolicy.message.error) currentPolicy.message = null;
        const ed = editorOf(key);
        if (ed) attachEditor(ed);
        else if (source.dataset.acRemoteOwner !== undefined) mountRemote(key, source.dataset.acRemoteOwner, source.dataset.acRemoteId);
        else panels.text.append(make('p', { class: 'ac-section-text' }, 'This action\'s text is fixed. Its full text is under Advanced.'));
        if (!behaviourMetaHost.childElementCount && !policyCooldownHost.childElementCount) behaviourMetaHost.append(make('p', { class: 'ac-section-text' }, 'Nothing to change here for this action.'));
        if (current && current.saved) paintEffectiveText(advancedHost, fieldNamed(current.saved, 'description'), !isCore(current.saved) && !isContent(current.saved));
        dialogBody.scrollTop = 0;
        paint();
        dialogTitle.focus();
    }

    /** Closes the editor, first asking when the open action has unsaved changes. */
    const guarded = () => !editorBusy() && changeCount() > 0;
    let guardReturn = null;
    function hideGuard() {
        guard.hidden = true;
        const back = guardReturn;
        guardReturn = null;
        (back && back.isConnected && !back.disabled ? back : dialogTitle).focus();
    }
    function requestClose() {
        if (!guarded()) { dialog.close(); return; }
        if (guard.hidden) guardReturn = dialog.contains(document.activeElement) && !guard.contains(document.activeElement) ? document.activeElement : null;
        guard.hidden = false;
        guard.querySelector('[data-ac-guard-stay]').focus();
    }

    // Escape is handled on keydown: a browser may skip the cancel event for a repeated Escape and close at once.
    // It first closes the guard or the reset confirmation, as their Cancel buttons do.
    const onEscape = (event) => {
        if (!guard.hidden) { event.preventDefault(); hideGuard(); } else if (confirmReset && !editorBusy()) { event.preventDefault(); cancelResetConfirm(); } else if (guarded()) { event.preventDefault(); requestClose(); }
    };
    dialog.addEventListener('keydown', (event) => { if (event.key === 'Escape' && !event.defaultPrevented) onEscape(event); });
    dialog.addEventListener('cancel', onEscape);
    dialog.addEventListener('close', () => {
        // A draft that was not discarded stays in memory for this action, even when the browser closed the dialog itself.
        if (current) current.ui = null;
        if (currentPolicy) currentPolicy.inputs = null;
        current = null;
        currentPolicy = null;
        openKey = null;
        confirmReset = false;
        guard.hidden = true;
        guardReturn = null;
        topMeta.replaceChildren();
        Object.values(panels).forEach((panel) => panel.replaceChildren());
        advancedHost.replaceChildren();
        const target = opener;
        opener = null;
        // The row may be filtered away while the dialog is open only by script; fall back to search.
        (target && target.isConnected && !target.closest('[data-ac-row]')?.hidden ? target : search).focus();
    });
    // A click on the backdrop lands on the dialog element itself.
    dialog.addEventListener('click', (event) => { if (event.target === dialog) requestClose(); });
    guard.addEventListener('click', (event) => {
        if (event.target.closest('[data-ac-guard-stay]')) {
            hideGuard();
        } else if (event.target.closest('[data-ac-guard-discard]')) {
            if (current && current.saved) { current.draft = freshDraft(current.saved); current.errors = {}; current.message = null; }
            if (currentPolicy) { currentPolicy.draft = policyDraftOf(currentPolicy.saved); currentPolicy.message = null; }
            dialog.close();
        }
    });
    window.addEventListener('beforeunload', (event) => {
        if (Array.from(editors.values()).some((ed) => isDirty(ed) || ed.busy)
            || Array.from(policies.values()).some((entry) => entry.busy || policyDirty(entry))) { event.preventDefault(); event.returnValue = ''; }
    });

    // ---- Other dialogs: Test an NPC --------------------------------------------------

    const dialogOpeners = new Map();
    root.addEventListener('click', (event) => {
        const open = event.target.closest('[data-ac-open]');
        if (open) { openDetails(open.dataset.acOpen, open); return; }
        if (event.target.closest('[data-ac-close]')) { requestClose(); return; }
        if (event.target.closest('[data-ac-reset]')) { resetFilters(); return; }
        const opening = event.target.closest('[data-ac-dialog-open]');
        if (opening) {
            const target = root.querySelector('#' + opening.dataset.acDialogOpen);
            dialogOpeners.set(target, opening);
            target.showModal();
            return;
        }
        if (event.target.closest('[data-ac-dialog-close]')) { event.target.closest('dialog').close(); return; }
        // A click anywhere on a row, apart from its switch and its settings links, opens it.
        const row = event.target.closest('[data-ac-row]');
        if (row && !event.target.closest('.ac-switch, a[href]')) openDetails(row.dataset.key, row.querySelector('[data-ac-open]'));
    });
    root.querySelectorAll('dialog[id="ac-test-dialog"]').forEach((other) => {
        other.addEventListener('click', (event) => { if (event.target === other) other.close(); });
        other.addEventListener('close', () => {
            const back = dialogOpeners.get(other);
            dialogOpeners.delete(other);
            if (back && back.isConnected) back.focus();
        });
    });

    // ---- Offer Preview ----------------------------------------------------------------------------------

    /**
     * One NPC's current metadata gates and, with a request ID, the offer that turn recorded for it, from
     * GET /edit/action-offer-preview/{character_id}[/{request_id}]. NPCs are listed from GET /edit/npc only
     * when Find is pressed and the preview is read only when Show preview is pressed. Any change to the chosen
     * NPC or request ID hides the answer shown and drops any answer still on its way, so a result never
     * describes a selection other than the one in the form.
     */
    (() => {
        const section = root.querySelector('[data-ac-preview]');
        const editBase = root.dataset.editBase;
        if (!section || typeof editBase !== 'string') return;
        const form = section.querySelector('[data-ac-preview-form]');
        const query = section.querySelector('#ac-preview-q');
        const findButton = section.querySelector('[data-ac-preview-find]');
        const results = section.querySelector('[data-ac-preview-results]');
        const list = section.querySelector('#ac-preview-list');
        const range = section.querySelector('#ac-preview-range');
        const previous = section.querySelector('[data-ac-preview-previous]');
        const next = section.querySelector('[data-ac-preview-next]');
        const idInput = section.querySelector('#ac-preview-id');
        const requestInput = section.querySelector('#ac-preview-request');
        const error = section.querySelector('#ac-preview-error');
        const showButton = section.querySelector('[data-ac-preview-show]');
        const result = section.querySelector('[data-ac-preview-result]');
        const resultTitle = section.querySelector('#ac-preview-result-title');
        const status = section.querySelector('[data-ac-preview-status]');
        const body = section.querySelector('[data-ac-preview-body]');

        const CHARACTER_MAX = 2147483647;
        // MessageRequest::REQUEST_ID_PATTERN; the route lower-cases the ID before it checks it.
        const REQUEST_PATTERN = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;
        const PAGE = 20;
        const GATES = {
            open: { text: 'Allowed', pill: 'custom', note: 'Saved metadata lets this action be offered. Each turn still decides.' },
            closed: { text: 'Stopped', pill: 'disabled', note: 'Saved metadata stops this action for every NPC until it is changed.' },
            none: { text: 'No metadata gate', pill: 'base', note: 'This action declares no metadata, so nothing saved here can stop it.' },
            unknown: { text: 'Unknown', pill: 'scope', note: 'Saved metadata could not be read, so its gate is not known.' },
        };
        const SURFACES = {
            dialogue_single: 'NPC dialogue', dialogue_two_step: 'NPC dialogue, two-step',
            director_single: 'Director, one NPC', director_multi: 'Director scene', rechat: 'Rechat',
        };
        const TURN_STATES = ['captured', 'uncaptured', 'mismatch', 'unknown_request', 'none_captured'];
        // ActionEligibility and ActionOfferPreview reason codes. Each is placed as text.
        const POLICY_GATES = {
            open: { text: 'Allowed', pill: 'custom' },
            closed: { text: 'Restricted', pill: 'disabled' },
            none: { text: 'No restriction', pill: 'base' },
            unknown: { text: 'Unknown', pill: 'scope' },
        };
        const OFFER_REASONS = {
            offered: { text: 'Offered', pill: 'custom', note: 'The game offered it on that line and nothing on the server removed it.' },
            denied_npc: { text: 'Restricted', pill: 'disabled', note: 'Removed by the saved deny list of NPCs.' },
            not_allowed_npc: { text: 'Restricted', pill: 'disabled', note: 'Removed: the NPC is not on the saved allow list.' },
            denied_faction: { text: 'Restricted', pill: 'disabled', note: 'Removed by a saved denied faction tag.' },
            not_allowed_faction: { text: 'Restricted', pill: 'disabled', note: 'Removed: the NPC has none of the saved allowed faction tags.' },
            role_missing: { text: 'Restricted', pill: 'disabled', note: 'Removed: the server role check did not recognise this NPC.' },
            npc_unknown: { text: 'Restricted', pill: 'disabled', note: 'Removed: the NPC was not stored, so saved restrictions could not pass.' },
            metadata_closed: { text: 'Stopped', pill: 'disabled', note: 'Saved metadata stops this action now. It may have been changed since that turn.' },
            cooldown: { text: 'Cooldown', pill: 'scope', note: 'Inside its hold at that line\'s time, with the cooldown saved now.' },
            rule_audience: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by the saved "Offered to" rule.' },
            rule_state: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by a saved NPC state rule.' },
            rule_location: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by a saved place rule.' },
            rule_hours: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by the saved game hours.' },
            rule_rechat: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by the saved Rechat rule.' },
            rule_actor_state: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by a saved plugin state rule.' },
            rule_faction: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by a saved faction rule.' },
            rule_player_state: { text: 'Hidden by a rule', pill: 'disabled', note: 'Removed by a saved player state rule.' },
            replaced: { text: 'Replaced', pill: 'disabled', note: 'A plugin action that replaces this one was offered on that line.' },
            not_flagged: { text: 'Not flagged', pill: 'base', note: 'The game did not offer it on that line: its flag, targets or state were absent.' },
        };
        const names = new Map();
        const picker = { offset: 0, total: 0, sequence: 0 };
        // shown: the selection the visible answer (or the one being read) belongs to.
        const preview = { sequence: 0, shown: null };

        const parseCharacter = (text) => {
            const value = text.trim();
            return /^[1-9][0-9]{0,9}$/.test(value) && Number(value) <= CHARACTER_MAX ? Number(value) : null;
        };
        const npcLabel = (id) => (names.get(id) ? names.get(id) + ' (#' + id + ')' : 'Character #' + id);
        const isText = (value) => typeof value === 'string' && value !== '';

        // ---- NPC list -------------------------------------------------------------------------------

        async function loadNpcs() {
            const sequence = ++picker.sequence;
            const params = new URLSearchParams({ limit: String(PAGE), offset: String(picker.offset) });
            const text = query.value.trim();
            if (text) params.set('q', text);
            results.hidden = false;
            list.setAttribute('aria-busy', 'true');
            range.textContent = 'Loading NPCs…';
            previous.disabled = true;
            next.disabled = true;
            try {
                const answer = await api(editBase + '/npc?' + params);
                if (sequence !== picker.sequence) return;
                const npcs = (Array.isArray(answer.items) ? answer.items : [])
                    .filter((npc) => isObject(npc) && Number.isSafeInteger(npc.character_id) && npc.character_id > 0 && npc.character_id <= CHARACTER_MAX);
                const chosen = parseCharacter(idInput.value);
                list.replaceChildren(...npcs.map((npc) => {
                    const name = typeof npc.canonical_name === 'string' ? npc.canonical_name : '';
                    if (name) names.set(npc.character_id, name);
                    const option = make('option', { value: npc.character_id },
                        (name || 'Unnamed') + ' (#' + npc.character_id + ')' + (isObject(npc.metadata) && npc.metadata.active === false ? ' – not active' : ''));
                    option.selected = npc.character_id === chosen;
                    return option;
                }));
                picker.total = Number.isSafeInteger(answer.total) ? answer.total : npcs.length;
                range.textContent = npcs.length
                    ? (picker.offset + 1) + '–' + (picker.offset + npcs.length) + ' of ' + picker.total
                    : (text ? 'No NPCs match "' + text + '".' : 'No NPCs are stored.');
                previous.disabled = picker.offset === 0;
                next.disabled = picker.offset + npcs.length >= picker.total;
            } catch (failure) {
                if (sequence !== picker.sequence) return;
                list.replaceChildren();
                range.textContent = failure.code === 'forbidden'
                    ? 'NPCs are listed only for a browser on this server\'s machine. Type a character ID instead.'
                    : 'NPCs could not be listed (' + failure.message + '). Press Find to try again, or type a character ID.';
                previous.disabled = picker.offset === 0;
            } finally {
                if (sequence === picker.sequence) list.removeAttribute('aria-busy');
            }
        }

        const find = () => { picker.offset = 0; loadNpcs(); };
        findButton.addEventListener('click', find);
        query.addEventListener('keydown', (event) => {
            if (event.key === 'Enter') { event.preventDefault(); find(); }
        });
        previous.addEventListener('click', () => { picker.offset = Math.max(0, picker.offset - PAGE); loadNpcs(); });
        next.addEventListener('click', () => { picker.offset += PAGE; loadNpcs(); });
        list.addEventListener('change', () => {
            idInput.value = list.value;
            selectionChanged();
        });
        // Enter on a listed NPC shows its preview, as the list is the usual way to choose one.
        list.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && list.value) { event.preventDefault(); form.requestSubmit(showButton); }
        });

        // ---- Selection and staleness ------------------------------------------------------------------

        const currentSelection = () => ({
            characterText: idInput.value.trim(),
            requestText: requestInput.value.trim().toLowerCase(),
        });

        /** Hides an answer, or drops a read in flight, that no longer belongs to the NPC and request ID in the form. */
        function selectionChanged() {
            showError('');
            [idInput, requestInput].forEach((input) => invalid(input, false));
            if (preview.shown === null) return;
            const now = currentSelection();
            if (now.characterText === String(preview.shown.characterId) && now.requestText === (preview.shown.requestId ?? '')) return;
            preview.sequence += 1;
            preview.shown = null;
            result.hidden = true;
            result.removeAttribute('aria-busy');
            body.replaceChildren();
        }
        idInput.addEventListener('input', selectionChanged);
        requestInput.addEventListener('input', selectionChanged);

        const invalid = (input, bad) => (bad ? input.setAttribute('aria-invalid', 'true') : input.removeAttribute('aria-invalid'));

        function showError(text) {
            error.textContent = text;
            error.hidden = text === '';
        }

        section.querySelector('[data-ac-preview-clear]').addEventListener('click', () => {
            picker.sequence += 1;
            preview.sequence += 1;
            preview.shown = null;
            query.value = '';
            idInput.value = '';
            requestInput.value = '';
            list.replaceChildren();
            range.textContent = '';
            results.hidden = true;
            result.hidden = true;
            result.removeAttribute('aria-busy');
            body.replaceChildren();
            [idInput, requestInput].forEach((input) => invalid(input, false));
            showError('');
            query.focus();
        });

        // ---- Reading the preview ----------------------------------------------------------------------

        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const { characterText, requestText } = currentSelection();
            const characterId = parseCharacter(characterText);
            const requestOk = requestText === '' || REQUEST_PATTERN.test(requestText);
            invalid(idInput, characterId === null);
            invalid(requestInput, characterId !== null && !requestOk);
            if (characterId === null) {
                showError(characterText === ''
                    ? 'Choose an NPC in the list or type its character ID.'
                    : 'A character ID is a whole number from 1 to ' + CHARACTER_MAX + ', without a sign or leading zero.');
                error.focus();
                return;
            }
            if (!requestOk) {
                showError('A request ID looks like 0f8e5c2a-1b3d-4e6f-9a7b-2c4d6e8f0a1b. Leave it empty to use the NPC\'s latest recorded turn.');
                error.focus();
                return;
            }
            showError('');
            readPreview(characterId, requestText === '' ? null : requestText);
        });

        async function readPreview(characterId, requestId) {
            const sequence = ++preview.sequence;
            preview.shown = { characterId, requestId };
            const focusResult = section.contains(document.activeElement) || document.activeElement === document.body;
            resultTitle.textContent = npcLabel(characterId);
            setStatus(requestId ? 'Reading recorded turn ' + requestId + '…' : 'Reading the latest recorded turn…', false);
            body.replaceChildren();
            result.hidden = false;
            result.setAttribute('aria-busy', 'true');
            const url = editBase + '/action-offer-preview/' + encodeURIComponent(String(characterId))
                + (requestId ? '/' + encodeURIComponent(requestId) : '');
            let answer = null;
            let failure = null;
            try {
                answer = readable(await api(url), characterId, requestId);
                if (answer === null) failure = Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
            } catch (caught) {
                failure = caught;
            }
            if (sequence !== preview.sequence) return;
            result.removeAttribute('aria-busy');
            if (failure) renderFailure(failure, characterId, requestId); else renderAnswer(answer, requestId);
            if (focusResult) resultTitle.focus();
        }

        function setStatus(text, isError) {
            status.textContent = text;
            status.classList.toggle('is-error', isError);
        }

        /** The answer as this page shows it, or null when it is not the one asked for or is not in the documented shape. */
        function readable(value, characterId, requestId) {
            if (value.character_id !== characterId || !Array.isArray(value.actions)) return null;
            const actions = value.actions.filter((action) => isObject(action) && isText(action.id) && isText(action.owner)).map((action) => ({
                id: action.id, owner: action.owner,
                gate: Object.hasOwn(GATES, action.metadata_gate) ? action.metadata_gate : 'unknown',
                turn: typeof action.turn_conditions === 'string' ? action.turn_conditions : 'unknown',
                policy: Object.hasOwn(POLICY_GATES, action.policy_gate) ? action.policy_gate : 'unknown',
                policyDetail: isText(action.policy_detail) ? action.policy_detail : '',
                cooldown: isObject(action.cooldown) && Number.isInteger(action.cooldown.effective) && Number.isInteger(action.cooldown.default)
                    ? { effective: action.cooldown.effective, default: action.cooldown.default, holding: action.cooldown.holding === true,
                        shared: isText(action.cooldown.shared_with) ? action.cooldown.shared_with : null } : null,
                offer: Object.hasOwn(OFFER_REASONS, action.offer) ? action.offer : null,
                offerDetail: isText(action.offer_detail) ? action.offer_detail : '',
            }));
            const turn = value.turn;
            if (requestId === null && (turn === null || turn === undefined)) return { actions, turn: null };
            if (!isObject(turn) || !TURN_STATES.includes(turn.status)) return null;
            if (turn.status !== 'captured') return { actions, turn: { status: turn.status } };
            const latest = requestId === null;
            if ((latest ? (turn.latest !== true || !isText(turn.request_id)) : turn.request_id !== requestId) || turn.character_id !== characterId
                || !Array.isArray(turn.actions) || !Array.isArray(turn.modes)) return null;
            return {
                actions,
                turn: {
                    status: 'captured', requestId: latest ? turn.request_id : requestId, latest,
                    playthrough: isText(turn.playthrough_id) ? turn.playthrough_id : null,
                    session: isText(turn.session_id) ? turn.session_id : null,
                    rid: isText(turn.owner_rid) ? turn.owner_rid : null,
                    surface: isText(turn.surface) ? turn.surface : null,
                    actions: turn.actions.filter((action) => isObject(action) && isText(action.id)).map((action) => ({ id: action.id, owner: isText(action.owner) ? action.owner : '' })),
                    modes: turn.modes.filter((mode) => isObject(mode) && isText(mode.code) && isText(mode.selector) && isText(mode.mode)),
                },
            };
        }

        function renderFailure(failure, characterId, requestId) {
            let text;
            let retry = true;
            if (failure.status === 404 && failure.code === 'Unknown NPC.') {
                text = 'No NPC is stored with character ID ' + characterId + '. Choose another NPC.';
                retry = false;
            } else if (failure.status === 404) {
                text = 'This server has no offer preview for that character ID' + (requestId ? ' and request ID' : '') + '. It may be older than this page; reload it.';
                retry = false;
            } else if (failure.code === 'forbidden') {
                text = 'This server shows the offer preview only to a browser on its own machine.';
                retry = false;
            } else if (failure.status === 400) {
                text = 'The server refused the preview request: ' + failure.message;
                retry = false;
            } else {
                text = 'The offer preview could not be read. ' + failure.message + ' Nothing is shown in its place.';
            }
            setStatus(text, true);
            body.replaceChildren();
            if (retry) {
                const again = button('Try again', { 'data-ac-preview-retry': true });
                again.addEventListener('click', () => { if (preview.shown) readPreview(preview.shown.characterId, preview.shown.requestId); });
                const row = make('div', { class: 'ac-meta-buttons' });
                row.append(again);
                body.append(row);
            }
        }

        /**
         * The catalog row of an action, for its label and its Details. A built-in is keyed by its ID. A captured
         * plugin offer names its provider, not always its manifest, so it is matched by its exact manifest key or
         * else only when exactly one plugin declaration has that ID.
         */
        function catalogEntry(id, owner, builtin) {
            let row;
            if (builtin) {
                row = rows.find((candidate) => candidate.dataset.key === 'b-' + id);
            } else {
                row = rows.find((candidate) => candidate.dataset.key === 'e-' + owner + '--' + id);
                if (!row) {
                    const same = rows.filter((candidate) => candidate.dataset.source === 'plugin' && candidate.dataset.key.endsWith('--' + id));
                    row = same.length === 1 ? same[0] : null;
                }
            }
            if (!row) return null;
            return { key: row.dataset.key, label: row.querySelector('.action-name-text')?.textContent || id };
        }

        function actionCell(id, owner, builtin) {
            const cell = make('div', { class: 'ac-preview-action' });
            const entry = catalogEntry(id, owner, builtin);
            cell.append(make('span', { class: 'action-name-text' }, entry ? entry.label : id), make('code', { class: 'action-code-hint' }, id));
            if (owner) cell.append(make('code', { class: 'action-owner-hint' }, owner));
            return { cell, entry };
        }

        const offerKey = (action) => JSON.stringify([action.owner, action.id]);

        function renderAnswer(answer, requestId) {
            const { actions, turn } = answer;
            const captured = turn !== null && turn.status === 'captured';
            const offered = new Set(captured ? turn.actions.map(offerKey) : []);
            const counts = { open: 0, closed: 0, none: 0, unknown: 0 };
            actions.forEach((action) => { counts[action.gate] += 1; });
            const parts = [counts.open + ' allowed', counts.closed + ' stopped', counts.none + ' with no metadata gate'];
            if (counts.unknown) parts.push(counts.unknown + ' unknown');
            const turnWords = turn === null ? 'No recorded turn asked for.'
                : captured ? (turn.latest ? 'Its latest recorded turn offered ' : 'The recorded turn offered ') + plural(turn.actions.length, 'action', 'actions') + '.'
                    : turn.status === 'none_captured' ? 'No recorded turn has an offer captured for this NPC yet.'
                        : turn.status === 'uncaptured' ? 'The recorded turn has no captured offer for this NPC.'
                            : turn.status === 'mismatch' ? 'The recorded turn does not match this NPC.'
                                : 'No recorded turn has that request ID.';
            const restricted = actions.filter((action) => action.policy === 'closed').length;
            setStatus(turnWords + ' Metadata gates: ' + parts.join(', ') + '. ' + plural(restricted, 'action is', 'actions are') + ' restricted for this NPC now.', false);

            const nodes = [renderTurn(turn, requestId)];
            if (captured) {
                const known = new Set(actions.map(offerKey));
                const extra = turn.actions.filter((action) => !known.has(offerKey(action)));
                if (extra.length) nodes.push(renderExtra(extra));
            }
            nodes.push(renderGates(actions, captured, offered, counts));
            body.replaceChildren(...nodes);
        }

        /** The recorded turn: what it offered, or why no offer list is shown. */
        function renderTurn(turn, requestId) {
            const box = make('section', { class: 'advanced-section ac-preview-turn', 'aria-labelledby': 'ac-preview-turn-title' });
            box.append(make('h4', { id: 'ac-preview-turn-title' }, turn !== null && turn.latest ? 'Latest recorded turn' : 'Recorded turn'));
            const notice = (kind, lead, text) => {
                const note = make('div', { class: 'ac-notice' + (kind === 'error' ? ' ac-notice-error' : ''), 'data-ac-preview-turn': kind });
                const line = make('p');
                line.append(make('strong', {}, lead), ' ', text);
                note.append(line);
                return note;
            };
            if (turn === null) {
                box.append(notice('none', 'Not asked.', 'Add a request ID above to compare these gates with what one recorded turn offered this NPC.'));
                return box;
            }
            if (turn.status === 'none_captured') {
                box.append(notice('uncaptured', 'No recorded turn yet.',
                    'No offer has been captured for this NPC. Talk to it in game, then show the preview again. The gates below are the ones saved now.'));
                return box;
            }
            if (turn.status === 'unknown_request') {
                box.append(notice('error', 'Unknown request.', 'No recorded turn has request ID ' + requestId + '. It may be mistyped, or the request may have been removed.'));
                return box;
            }
            if (turn.status === 'mismatch') {
                box.append(notice('error', 'Does not match this NPC.',
                    'Turn ' + requestId + ' was recorded, but not for this NPC in this save, session and runtime ID, or its capture is ambiguous. '
                    + 'Its offer list is not shown, so it cannot be mistaken for this NPC\'s.'));
                return box;
            }
            if (turn.status === 'uncaptured') {
                box.append(notice('uncaptured', 'No offer captured.',
                    'Turn ' + requestId + ' includes this NPC, but no offer list was stored for it. Turns from before offer capture, and turns '
                    + 'whose capture could not be written, have none. This does not mean nothing was offered.'));
                return box;
            }
            const facts = make('dl', { class: 'ac-facts' });
            const fact = (term, value, code = true) => {
                if (value === null) return;
                const dd = make('dd');
                dd.append(code ? make('code', {}, value) : value);
                facts.append(make('dt', {}, term), dd);
            };
            fact('Request ID', turn.requestId);
            fact('Surface', turn.surface === null ? null : (SURFACES[turn.surface] || turn.surface), false);
            fact('Runtime ID', turn.rid);
            fact('Playthrough', turn.playthrough);
            fact('Session', turn.session);
            const lead = make('p', { class: 'ac-section-text' });
            lead.append(make('span', { class: 'status-pill custom' }, 'Captured'), ' ',
                turn.actions.length ? 'The final offer this NPC was given on that turn. Names, prompts and targets are not stored.'
                    : 'That turn offered this NPC no actions.');
            box.append(lead, facts);
            if (turn.modes.length) {
                box.append(make('h5', {}, 'Selector modes offered'));
                const modes = make('ul', { class: 'ac-points' });
                turn.modes.forEach((mode) => {
                    const item = make('li');
                    item.append(make('code', {}, mode.selector), ' ' + mode.mode + ' ', make('span', { class: 'helper-text' }, '(' + mode.code + ')'));
                    modes.append(item);
                });
                box.append(modes);
            }
            return box;
        }

        /** Captured offers that are not built-in, such as plugin actions: the turn shows them, current gates do not. */
        function renderExtra(extra) {
            const box = make('section', { class: 'advanced-section', 'aria-labelledby': 'ac-preview-extra-title' });
            box.append(make('h4', { id: 'ac-preview-extra-title' }, 'Also offered on that turn'),
                make('p', { class: 'helper-text' }, 'These are not built-in actions, so no current metadata gate is listed for them.'));
            const items = make('ul', { class: 'ac-preview-extra' });
            extra.forEach((action) => {
                const item = make('li');
                const { cell, entry } = actionCell(action.id, action.owner, false);
                item.append(cell);
                if (entry) item.append(button('Edit', { 'data-ac-open': entry.key, 'aria-haspopup': 'dialog', 'aria-label': 'Edit ' + entry.label }));
                items.append(item);
            });
            box.append(items);
            return box;
        }

        /** Every built-in action with its current metadata gate and, for a captured turn, whether that turn offered it. */
        function renderGates(actions, captured, offered, counts) {
            const box = make('section', { class: 'advanced-section', 'aria-labelledby': 'ac-preview-gates-title' });
            box.append(make('h4', { id: 'ac-preview-gates-title' }, captured ? 'Why each action was or was not offered' : 'Current gates'));
            const turnKnown = actions.some((action) => action.turn !== 'unknown');
            box.append(make('p', { class: 'helper-text' },
                'From the metadata saved now, for built-in actions. '
                + (turnKnown ? '' : 'Turn conditions, such as the line, game flags and targets, are not known here for any action. ')
                + (captured ? 'On that turn shows the recorded offer and the reason for each other action. Saved restrictions are recorded with the turn; metadata and cooldowns are read as saved now.' : 'Allowed does not mean a turn will offer it.')));
            if (counts.unknown && counts.unknown === actions.length - counts.none) {
                const warn = make('div', { class: 'ac-notice ac-notice-error' });
                warn.append(make('p', {}, 'Saved metadata could not be read, so no metadata gate is known.'));
                box.append(warn);
            }
            if (!actions.length) {
                box.append(make('p', { class: 'ac-section-text' }, 'The server listed no built-in actions.'));
                return box;
            }
            const wrap = make('div', { class: 'ac-preview-table-wrap' });
            const table = make('table', { class: 'ac-preview-table' });
            table.append(make('caption', { class: 'sr-only' }, 'Current metadata gates' + (captured ? ' and the recorded turn\'s offer' : '')));
            const head = make('tr');
            ['Action', ...(captured ? ['On that turn'] : []), 'Metadata gate', 'Saved restriction', 'Cooldown', ...(turnKnown ? ['Turn conditions'] : []), 'Details']
                .forEach((text) => head.append(make('th', { scope: 'col' }, text)));
            const thead = make('thead');
            thead.append(head);
            const tbody = make('tbody');
            actions.forEach((action) => {
                const tr = make('tr', { 'data-gate': action.gate === 'closed' || action.policy === 'closed' ? 'closed' : action.gate });
                const { cell, entry } = actionCell(action.id, action.owner, true);
                const name = make('td', { 'data-label': 'Action' });
                name.append(cell);
                const gate = GATES[action.gate];
                const gateCell = make('td', { 'data-label': 'Metadata gate' });
                gateCell.append(make('span', { class: 'status-pill ' + gate.pill }, gate.text), make('p', { class: 'ac-meta-note helper-text' }, gate.note));
                tr.append(name);
                if (captured) {
                    const was = offered.has(offerKey(action));
                    const reason = OFFER_REASONS[action.offer ?? (was ? 'offered' : 'not_flagged')];
                    const turnCell = make('td', { 'data-label': 'On that turn' });
                    turnCell.append(make('span', { class: 'status-pill ' + reason.pill }, reason.text), make('p', { class: 'ac-meta-note helper-text' }, reason.note));
                    if (action.offerDetail) turnCell.append(make('p', { class: 'ac-meta-note helper-text' }, 'Rule: ' + action.offerDetail));
                    if (was && action.gate === 'closed') turnCell.append(make('p', { class: 'ac-meta-note helper-text' }, 'Saved metadata stops it now.'));
                    tr.append(turnCell);
                }
                tr.append(gateCell);
                const policy = POLICY_GATES[action.policy];
                const policyCell = make('td', { 'data-label': 'Saved restriction' });
                policyCell.append(make('span', { class: 'status-pill ' + policy.pill }, policy.text));
                if (action.policyDetail) policyCell.append(make('p', { class: 'ac-meta-note helper-text' }, action.policyDetail));
                tr.append(policyCell);
                const coolCell = make('td', { 'data-label': 'Cooldown' });
                if (action.cooldown) {
                    coolCell.append(make('span', {}, action.cooldown.effective === 0 ? 'None' : action.cooldown.effective + ' s'));
                    if (action.cooldown.effective !== action.cooldown.default) coolCell.append(make('p', { class: 'ac-meta-note helper-text' }, 'Default ' + action.cooldown.default + ' s'));
                    if (action.cooldown.shared) coolCell.append(make('p', { class: 'ac-meta-note helper-text' }, 'Shared with ' + action.cooldown.shared));
                    if (action.cooldown.holding) coolCell.append(make('p', { class: 'ac-meta-note helper-text' }, 'Holding at that line'));
                } else {
                    coolCell.append(make('span', { class: 'helper-text' }, '—'));
                }
                tr.append(coolCell);
                if (turnKnown) tr.append(make('td', { 'data-label': 'Turn conditions' }, action.turn === 'unknown' ? 'Not known here' : action.turn));
                const open = make('td', { 'data-label': 'Details', class: 'ac-preview-open' });
                if (entry) open.append(button('Edit', { 'data-ac-open': entry.key, 'aria-haspopup': 'dialog', 'aria-label': 'Edit ' + entry.label }));
                tr.append(open);
                tbody.append(tr);
            });
            table.append(thead, tbody);
            wrap.append(table);
            box.append(wrap);
            return box;
        }
    })();

    // ---- Interact recipes -----------------------------------------------------------------------------------

    /**
     * The stock Interact recipes, from GET /edit/interact-compositions, read only when Load recipes is pressed.
     * Each projection carries default (the code recipe), supplied (the stored sparse override, or null) and
     * effective (what the game list publishes, or null when the recipe is left out), with its row revision,
     * code revision, published revision and problems. One recipe is edited at a time below the list; every
     * draft is kept while the page is open. A field edit is PUT /{id} with {expected_revision, set, clear}; Reset
     * to stock is POST /{id}/reset with {expected_revision}; both send X-Chim-Request: interact-compositions.
     * Steps are typed: a registered effect, a number in its range, earlier steps it requires and two narration
     * lines. A recipe ID, target and owner are never written, and no custom recipe or free-text plan is offered.
     */
    (() => {
        const section = root.querySelector('[data-ac-recipes]');
        const editBase = root.dataset.editBase;
        if (!section || typeof editBase !== 'string') return;
        const base = editBase + '/interact-compositions';
        const RECIPE_MARKER = 'interact-compositions';
        const loadButton = section.querySelector('[data-ac-recipes-load]');
        const listStatus = section.querySelector('[data-ac-recipes-status]');
        const listHost = section.querySelector('[data-ac-recipes-list]');
        const editorHost = section.querySelector('[data-ac-recipes-editor]');

        // InteractCompositions::ID_PATTERN, MAX_STEPS and the narration and label limits.
        const RECIPE_ID = /^[a-z][a-z0-9_]{0,16}:[a-z][a-z0-9_]{0,32}$/;
        const MAX_STEPS = 5;
        const LABEL_MAX = 80;
        const STEP_TEXT_MAX = 160;
        const FAILURE_MAX = 500;
        // A copy of InteractEffects::REGISTERED for labels and early checks. The server's validator still decides.
        const EFFECTS = {
            heal: { label: 'Heal', unit: 'health', min: 1, max: 100, whole: false, target: 'living' },
            restore_stamina: { label: 'Restore stamina', unit: 'stamina', min: 1, max: 100, whole: false, target: 'living' },
            restore_magicka: { label: 'Restore magicka', unit: 'magicka', min: 1, max: 100, whole: false, target: 'living' },
        };
        const TARGETS = { living: 'A living actor', dead: 'A dead actor', object: 'An object', any: 'Any target' };
        // Stable problem and refusal codes, as the projection and a 409 detail name them.
        const PROBLEMS = {
            disabled: 'Switched off by a saved override.',
            stale_base: 'The saved override was made for an older stock recipe, so it is not applied. Save the recipe again, or reset it to stock.',
            invalid_rev: 'The saved revision cannot be read, so the recipe is not offered.',
            invalid_override: 'The saved override cannot be read, so the recipe is not offered.',
            invalid_label: 'The label must be 1 to 80 characters with no space at either end.',
            narration_length: 'Each narration line must have text and fit its length limit.',
            step_count: 'A recipe needs 1 to 5 steps.',
            effect_unregistered: 'A step names an effect this server knows but cannot run yet.',
            unknown_effect: 'A step names an effect this server does not know.',
            target_mismatch: 'A step\'s effect does not work on this recipe\'s target.',
            value_range: 'A step\'s amount is outside its effect\'s range.',
            whole_required: 'A step\'s effect needs a whole number.',
            invalid_dependency: 'A step can only require steps that come before it.',
            alive_mismatch: 'A step does not match its effect\'s registry entry.',
            invalid_duration: 'A step does not match its effect\'s registry entry.',
            invalid_type: 'A saved value has the wrong type.',
            missing_field: 'A saved step is missing a field.',
            unknown_key: 'A saved step has a field this server does not use.',
        };
        const STEP_DETAILS = ['step_count', 'effect_unregistered', 'unknown_effect', 'target_mismatch', 'value_range', 'whole_required',
            'invalid_dependency', 'alive_mismatch', 'invalid_duration', 'invalid_type', 'missing_field', 'unknown_key'];
        // Problems an edit can repair. Any other stored problem makes the server refuse every edit until a reset.
        const EDITABLE_PROBLEMS = ['disabled', 'stale_base'];
        const FIELD_SPECS = [
            { name: 'enabled', label: 'Enabled' },
            { name: 'label', label: 'Label', max: LABEL_MAX, note: 'The name the game shows for this recipe.' },
            { name: 'failure_narration', label: 'Failure narration', max: FAILURE_MAX, rows: 2, note: 'Narrated when the recipe fails.' },
            { name: 'steps', label: 'Steps' },
        ];

        const recipes = new Map();
        let order = [];
        let openId = null;
        let loading = false;

        const problemText = (code) => PROBLEMS[code] || code;
        // The shared describe() speaks of action metadata; these answers are about a recipe.
        const describeRecipe = (error) => (error.code === 'forbidden' ? 'This server accepts recipe changes only from a browser on its own machine.'
            : error.status === 404 ? 'This recipe is not editable on this server. Reload the recipes.' : describe(error));
        const effectName = (effect) => (EFFECTS[effect] ? EFFECTS[effect].label : effect);
        const recipeUrl = (id, suffix = '') => base + '/' + encodeURIComponent(id) + suffix;
        const cleanList = (values) => [...new Set(values)].sort((left, right) => left - right);

        /** Whether a projection has every value this page needs. revision may be null; such a recipe is read-only. */
        function validRecipe(recipe) {
            return isObject(recipe) && typeof recipe.id === 'string' && RECIPE_ID.test(recipe.id)
                && (recipe.revision === null || isInt(recipe.revision)) && Array.isArray(recipe.problems)
                && typeof recipe.included === 'boolean' && isObject(recipe.default)
                && typeof recipe.default.label === 'string' && typeof recipe.default.failure_narration === 'string'
                && stepsOf(recipe.default.steps) !== null
                && (recipe.supplied === null || isObject(recipe.supplied)) && (recipe.effective === null || isObject(recipe.effective));
        }

        /** Server steps as draft steps, or null when one is not in the typed shape. Amounts are kept as typed text. */
        function stepsOf(steps) {
            if (!Array.isArray(steps)) return null;
            const out = [];
            for (const step of steps) {
                if (!isObject(step) || typeof step.effect !== 'string' || typeof step.value !== 'number' || !Number.isFinite(step.value)
                    || !Array.isArray(step.requires) || !step.requires.every((index) => Number.isInteger(index) && index >= 0)
                    || typeof step.narration !== 'string' || typeof step.failure_narration !== 'string') return null;
                out.push({ effect: step.effect, value: String(step.value), requires: cleanList(step.requires), narration: step.narration, failure_narration: step.failure_narration });
            }
            return out;
        }

        const copySteps = (steps) => steps.map((step) => ({ ...step, requires: [...step.requires] }));
        const defaultOf = (recipe, name) => (name === 'steps' ? stepsOf(recipe.default.steps)
            : name === 'enabled' ? recipe.default.enabled !== false : recipe.default[name]);

        /** The stored override of one field: absent, readable with its value, or stored but not readable. */
        function storedOf(recipe, name) {
            if (!recipe.supplied || !Object.hasOwn(recipe.supplied, name)) return { has: false, ok: false, value: null };
            const value = recipe.supplied[name];
            if (name === 'steps') { const steps = stepsOf(value); return { has: true, ok: steps !== null, value: steps }; }
            if (name === 'enabled') return { has: true, ok: typeof value === 'boolean', value };
            return { has: true, ok: typeof value === 'string', value };
        }

        // The wire value of a draft. Text is trimmed as the server stores it; an amount is a JSON number.
        const wireSteps = (steps) => steps.map((step) => ({
            effect: step.effect, value: Number(step.value.trim()), requires: cleanList(step.requires),
            narration: step.narration.trim(), failure_narration: step.failure_narration.trim(),
        }));
        const sameValue = (name, left, right) => (name === 'steps'
            ? JSON.stringify(wireSteps(left)) === JSON.stringify(wireSteps(right))
            : name === 'enabled' ? left === right : left.trim() === right.trim());

        // Only stale_base and disabled leave a saved override editable; any other problem needs Reset to stock.
        const repairOnly = (recipe) => recipe.problems.some((code) => typeof code !== 'string' || !EDITABLE_PROBLEMS.includes(code))
            || FIELD_SPECS.some((spec) => { const stored = storedOf(recipe, spec.name); return stored.has && !stored.ok; });
        const readOnly = (recipe) => recipe.revision === null;
        const editable = (recipe) => !readOnly(recipe) && !repairOnly(recipe);
        const hasOverride = (recipe) => recipe.supplied !== null || recipe.problems.length > 0;
        // A stale_base override can be saved again unchanged; the server then stores it on the current stock recipe.
        const restampable = (recipe) => editable(recipe) && recipe.supplied !== null && recipe.problems.includes('stale_base');

        function freshDraft(recipe) {
            const draft = {};
            FIELD_SPECS.forEach(({ name }) => {
                const stored = storedOf(recipe, name);
                const value = stored.has && stored.ok ? stored.value : defaultOf(recipe, name);
                draft[name] = { mode: stored.has && stored.ok ? 'override' : 'default', value: name === 'steps' ? copySteps(value) : value };
            });
            return draft;
        }

        function fieldDirty(recipe, name, entry) {
            const stored = storedOf(recipe, name);
            if (entry.mode === 'default') return stored.has;
            return !stored.has || !stored.ok || !sameValue(name, entry.value, stored.value);
        }
        const dirtyNames = (ed) => (ed.saved && editable(ed.saved) ? FIELD_SPECS.map((spec) => spec.name).filter((name) => fieldDirty(ed.saved, name, ed.draft[name])) : []);
        const isDirty = (ed) => dirtyNames(ed).length > 0;

        // ---- Client checks, mirroring the validator ----------------------------------------------------

        const textError = (value, max) => {
            const text = value.trim();
            if (text === '') return 'Enter text, or choose Stock.';
            if (CONTROL.test(text)) return 'Line breaks and control characters are not allowed.';
            const length = Array.from(text).length;
            return length > max ? 'Use at most ' + max + ' characters; this has ' + length + '.' : '';
        };

        /** The effects one step may name: the registered ones for this target, and any the stock recipe already uses. */
        function effectChoices(recipe) {
            const names = Object.keys(EFFECTS).filter((name) => EFFECTS[name].target === recipe.target);
            (stepsOf(recipe.default.steps) || []).forEach((step) => { if (!names.includes(step.effect)) names.push(step.effect); });
            return names;
        }

        /** Errors keyed by control: label, failure_narration, steps, and steps.{index}.{part}. */
        function draftErrors(ed) {
            const errors = {};
            const recipe = ed.saved;
            dirtyNames(ed).forEach((name) => {
                const entry = ed.draft[name];
                if (entry.mode !== 'override') return;
                if (name === 'label' || name === 'failure_narration') {
                    const problem = textError(entry.value, name === 'label' ? LABEL_MAX : FAILURE_MAX);
                    if (problem) errors[name] = problem;
                } else if (name === 'steps') {
                    const steps = entry.value;
                    if (steps.length < 1 || steps.length > MAX_STEPS) errors.steps = 'A recipe needs 1 to ' + MAX_STEPS + ' steps.';
                    const choices = effectChoices(recipe);
                    steps.forEach((step, index) => {
                        const key = 'steps.' + index + '.';
                        const effect = EFFECTS[step.effect];
                        if (!choices.includes(step.effect)) errors[key + 'effect'] = 'Choose a registered effect for this target.';
                        const text = step.value.trim();
                        const number = /^\d+(?:\.\d+)?$/.test(text) ? Number(text) : NaN;
                        if (!Number.isFinite(number)) errors[key + 'value'] = 'Enter an amount' + (effect ? ' from ' + effect.min + ' to ' + effect.max : '') + '.';
                        else if (effect && (number < effect.min || number > effect.max)) errors[key + 'value'] = 'Enter an amount from ' + effect.min + ' to ' + effect.max + '.';
                        else if (effect && effect.whole && !Number.isInteger(number)) errors[key + 'value'] = 'Enter a whole number.';
                        if (step.requires.some((required) => required >= index)) errors[key + 'requires'] = 'A step can only require steps before it.';
                        ['narration', 'failure_narration'].forEach((part) => {
                            const problem = textError(step[part], STEP_TEXT_MAX);
                            if (problem) errors[key + part] = problem;
                        });
                    });
                }
            });
            return errors;
        }

        // ---- The list -----------------------------------------------------------------------------------

        const statusPills = (recipe, ed) => {
            const pills = [];
            if (recipe.included) pills.push(['custom', 'Offered']);
            else if (recipe.problems.length === 1 && recipe.problems[0] === 'disabled') pills.push(['disabled', 'Switched off']);
            else pills.push(['disabled', 'Not offered']);
            pills.push(recipe.supplied !== null ? ['custom', 'Overridden'] : ['base', 'Stock']);
            if (ed && isDirty(ed)) pills.push(['scope', 'Unsaved']);
            return pills;
        };
        const revisionText = (recipe) => (recipe.revision === null ? 'Unreadable' : recipe.revision === 0 ? 'None saved' : 'Saved revision ' + recipe.revision);
        const shownLabel = (recipe) => (isObject(recipe.effective) && typeof recipe.effective.label === 'string' ? recipe.effective.label : recipe.default.label);

        function renderList() {
            if (!order.length) {
                listHost.replaceChildren(make('p', { class: 'ac-section-text' }, 'This server declares no stock Interact recipes.'));
                return;
            }
            const wrap = make('div', { class: 'ac-preview-table-wrap ac-rc-list' });
            const table = make('table', { class: 'ac-preview-table' });
            table.append(make('caption', { class: 'sr-only' }, 'Stock Interact recipes'));
            const head = make('tr');
            ['Recipe', 'Status', 'Revision', 'Edit'].forEach((text) => head.append(make('th', { scope: 'col' }, text)));
            const thead = make('thead');
            thead.append(head);
            const tbody = make('tbody');
            order.forEach((id) => {
                const ed = recipes.get(id);
                const recipe = ed.saved;
                const tr = make('tr', { 'data-recipe': id, 'data-gate': recipe.included ? 'open' : 'closed' });
                const name = make('td', { 'data-label': 'Recipe' });
                const cell = make('div', { class: 'ac-preview-action' });
                cell.append(make('span', { class: 'action-name-text' }, shownLabel(recipe)), make('code', { class: 'action-code-hint' }, recipe.id));
                name.append(cell);
                const state = make('td', { 'data-label': 'Status' });
                const pills = make('div', { class: 'advanced-status-list' });
                statusPills(recipe, ed).forEach(([kind, text]) => pills.append(make('span', { class: 'status-pill ' + kind }, text)));
                state.append(pills);
                const revision = make('td', { 'data-label': 'Revision' }, revisionText(recipe));
                const open = make('td', { 'data-label': 'Edit', class: 'ac-preview-open' });
                const expanded = openId === id;
                open.append(button(expanded ? 'Close' : 'Edit', {
                    'data-ac-recipe-open': id, 'aria-expanded': expanded ? 'true' : 'false', 'aria-controls': 'ac-rc-editor',
                    'aria-label': (expanded ? 'Close recipe ' : 'Edit recipe ') + shownLabel(recipe),
                }, 'advanced-options-button'));
                tr.append(name, state, revision, open);
                tbody.append(tr);
            });
            table.append(thead, tbody);
            wrap.append(table);
            listHost.replaceChildren(wrap);
        }

        /** Repaints one recipe's list row without rebuilding the list, so focus in the list is kept. */
        function paintRow(id) {
            const ed = recipes.get(id);
            const row = listHost.querySelector('tr[data-recipe="' + CSS.escape(id) + '"]');
            if (!ed || !row) { renderList(); return; }
            const recipe = ed.saved;
            row.dataset.gate = recipe.included ? 'open' : 'closed';
            row.querySelector('.action-name-text').textContent = shownLabel(recipe);
            const pills = row.querySelector('.advanced-status-list');
            pills.replaceChildren(...statusPills(recipe, ed).map(([kind, text]) => make('span', { class: 'status-pill ' + kind }, text)));
            row.querySelector('td[data-label="Revision"]').textContent = revisionText(recipe);
            const toggle = row.querySelector('[data-ac-recipe-open]');
            const expanded = openId === id;
            toggle.textContent = expanded ? 'Close' : 'Edit';
            toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            toggle.setAttribute('aria-label', (expanded ? 'Close recipe ' : 'Edit recipe ') + shownLabel(recipe));
        }

        const anyBusy = () => Array.from(recipes.values()).some((ed) => ed.busy);
        const setListStatus = (text, isError) => {
            listStatus.textContent = text;
            listStatus.classList.toggle('is-error', Boolean(isError));
        };

        async function loadRecipes() {
            if (loading || anyBusy()) return;
            loading = true;
            loadButton.disabled = true;
            section.setAttribute('aria-busy', 'true');
            setListStatus('Reading recipes…', false);
            let failure = null;
            let list = null;
            try {
                const value = await api(base);
                if (!Array.isArray(value.compositions) || !value.compositions.every(validRecipe)) {
                    throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
                }
                list = value.compositions;
            } catch (error) {
                failure = error;
            }
            loading = false;
            loadButton.disabled = false;
            section.removeAttribute('aria-busy');
            if (failure) {
                const text = failure.code === 'forbidden'
                    ? 'This server shows and edits Interact recipes only for a browser on its own machine.'
                    : failure.status === 404 || failure.status === 405
                        ? 'This server does not offer the Interact recipe editor. It may be older than this page.'
                        : 'The recipes could not be read. ' + describeRecipe(failure) + ' Press ' + loadButton.textContent + ' to try again.';
                setListStatus(text + (order.length ? ' The list below is from the last read.' : ''), true);
                listStatus.focus();
                return;
            }
            const kept = [];
            const review = [];
            list.forEach((recipe) => {
                const ed = recipes.get(recipe.id);
                if (!ed) { recipes.set(recipe.id, newRecipeEditor(recipe)); return; }
                if (ed.conflictKnown) {
                    // A pending review stays; a newer read replaces the revision it compares against.
                    if (!ed.conflict || (isInt(recipe.revision) && (!isInt(ed.conflict.revision) || recipe.revision > ed.conflict.revision))) ed.conflict = recipe;
                    review.push(shownLabel(recipe));
                    return;
                }
                if (!ed.unknown && isDirty(ed) && recipe.revision !== ed.saved.revision) {
                    // A draft is never moved onto a revision saved elsewhere without the user choosing to.
                    ed.conflictKnown = true;
                    ed.conflict = recipe;
                    ed.message = { text: 'Not saved yet: this recipe changed elsewhere while you were editing it.', error: true, keep: true };
                    review.push(shownLabel(recipe));
                    return;
                }
                // A clean editor, or a draft on the same revision, takes the read as it is.
                const moved = recipe.revision !== ed.saved.revision;
                adoptRecipe(ed, recipe, true);
                if (isDirty(ed)) kept.push(shownLabel(recipe));
                else if (moved) ed.message = null;
            });
            order = list.map((recipe) => recipe.id);
            Array.from(recipes.keys()).forEach((id) => { if (!order.includes(id)) recipes.delete(id); });
            if (openId !== null && !recipes.has(openId)) closeEditor(false);
            loadButton.textContent = 'Reload recipes';
            setListStatus(plural(order.length, 'stock recipe', 'stock recipes') + ' read.'
                + (kept.length ? ' Unsaved changes are kept for: ' + kept.join(', ') + '.' : '')
                + (review.length ? ' Changed elsewhere; review your unsaved changes for: ' + review.join(', ') + '.' : ''), false);
            renderList();
            if (openId !== null) renderEditor(recipes.get(openId));
        }

        // ---- One recipe's editor ------------------------------------------------------------------------

        function newRecipeEditor(recipe) {
            return { id: recipe.id, saved: recipe, draft: freshDraft(recipe), errors: {}, message: null, busy: false, unknown: false, conflict: null, conflictKnown: false, confirmReset: false, ui: null };
        }

        /** Takes a server projection as the saved state; with keepDraft, fields the user had changed keep their draft. */
        function adoptRecipe(ed, recipe, keepDraft) {
            const before = ed.saved;
            const draft = freshDraft(recipe);
            if (keepDraft && before && editable(before) && editable(recipe)) {
                FIELD_SPECS.forEach(({ name }) => {
                    const entry = ed.draft[name];
                    if (entry && fieldDirty(before, name, entry)) draft[name] = { mode: entry.mode, value: name === 'steps' ? copySteps(entry.value) : entry.value };
                });
            }
            ed.saved = recipe;
            ed.draft = draft;
            ed.errors = {};
            ed.conflict = null;
            ed.conflictKnown = false;
            ed.unknown = false;
        }

        const recipeMounted = (ed) => ed.ui !== null && openId === ed.id && ed.ui.form.isConnected;

        function openEditor(id) {
            const ed = recipes.get(id);
            if (!ed) return;
            const previous = openId;
            if (previous !== null && previous !== id) { const old = recipes.get(previous); if (old) { if (!old.busy) old.confirmReset = false; old.ui = null; } }
            openId = id;
            if (!ed.busy) ed.confirmReset = false;
            if (isDirty(ed) && !ed.busy) ed.message = { text: 'Your unsaved changes from earlier are still here.', keep: true };
            editorHost.hidden = false;
            renderEditor(ed);
            if (previous !== null && previous !== id) paintRow(previous);
            paintRow(id);
            ed.ui.title.focus();
        }

        function closeEditor(focusRow = true) {
            const id = openId;
            const ed = id === null ? null : recipes.get(id);
            if (ed) { if (!ed.busy) ed.confirmReset = false; ed.ui = null; }
            openId = null;
            editorHost.hidden = true;
            editorHost.replaceChildren();
            if (id !== null && recipes.has(id)) paintRow(id);
            if (focusRow && id !== null) listHost.querySelector('[data-ac-recipe-open="' + CSS.escape(id) + '"]')?.focus();
        }

        /** Builds the whole editor; structural edits and server answers rebuild it, typing only refreshes it. */
        function renderEditor(ed, focusKey) {
            const recipe = ed.saved;
            editorHost.replaceChildren();
            const form = make('form', { class: 'ac-meta-form', novalidate: true, 'aria-labelledby': 'ac-rc-title' });
            const header = make('div', { class: 'ac-rc-head' });
            const title = make('h3', { class: 'ac-preview-result-title', id: 'ac-rc-title', tabindex: '-1' }, shownLabel(recipe));
            const close = button('Close editor', { 'data-ac-rc-close': true });
            header.append(title, close);
            const status = make('p', { class: 'ac-meta-status', id: 'ac-rc-status', role: 'status', tabindex: '-1' });
            ed.ui = { form, title, status, fields: {} };
            form.append(header, renderProvenance(recipe), status);

            const problems = recipe.problems.filter((code) => code !== 'disabled');
            if (problems.length || readOnly(recipe)) {
                const note = make('div', { class: 'ac-notice ac-notice-error ac-meta-blocked', 'data-ac-rc-problems': true });
                const lead = make('p');
                lead.append(make('strong', {}, recipe.included ? 'Saved override not fully applied.' : 'Recipe not offered.'), ' ',
                    readOnly(recipe) ? 'Its saved revision cannot be read, so it cannot be changed here. Reload the recipes to try again.'
                        : repairOnly(recipe) ? 'The game does not get this recipe until it is repaired. The saved override cannot be edited; Reset to stock removes it.'
                            : 'The game does not get this recipe until it is saved again or reset to stock.');
                note.append(lead);
                const list = make('ul');
                problems.forEach((code) => list.append(make('li', {}, problemText(code))));
                if (problems.length) note.append(list);
                form.append(note);
            }

            if (editable(recipe)) {
                FIELD_SPECS.forEach((spec) => form.append(spec.name === 'steps' ? renderSteps(ed) : renderField(ed, spec)));
            } else {
                form.append(renderReadOnly(recipe));
            }

            const review = make('div', { class: 'ac-notice ac-notice-error ac-meta-review', tabindex: '-1', hidden: true });
            ed.ui.review = review;
            form.append(review);
            const confirm = make('div', { class: 'ac-notice ac-notice-error ac-meta-confirm', role: 'group', 'aria-labelledby': 'ac-rc-confirm-text', hidden: true });
            confirm.append(make('p', { id: 'ac-rc-confirm-text' }));
            const confirmButtons = make('div', { class: 'ac-meta-buttons' });
            confirmButtons.append(button('Cancel', { 'data-ac-rc-cancel-reset': true }), button('Reset To Stock', { 'data-ac-rc-do-reset': true }, 'delete-button'));
            confirm.append(confirmButtons);
            ed.ui.confirm = confirm;
            form.append(confirm);

            const bar = make('div', { class: 'ac-meta-bar' });
            const count = make('span', { class: 'ac-meta-count', 'aria-live': 'polite' });
            const buttons = make('div', { class: 'ac-meta-buttons' });
            const saveButton = make('button', { type: 'submit', class: 'action-button save-button' }, 'Save recipe');
            const discard = button('Discard changes', { 'data-ac-rc-discard': true });
            const resetAll = button('Reset to stock', { 'data-ac-rc-reset': true }, 'ac-danger-button');
            buttons.append(saveButton, discard, resetAll);
            bar.append(count, buttons);
            Object.assign(ed.ui, { count, saveButton, discard, resetAll });
            form.append(bar);

            form.addEventListener('submit', (event) => { event.preventDefault(); saveRecipe(ed); });
            form.addEventListener('input', (event) => onRecipeInput(ed, event));
            form.addEventListener('change', (event) => onRecipeInput(ed, event));
            form.addEventListener('keydown', (event) => {
                // Narration holds no line breaks, so Enter in its box neither adds one nor saves.
                if (event.key === 'Enter' && event.target.matches('textarea')) event.preventDefault();
                if (event.key === 'Escape' && ed.confirmReset && !ed.busy) { event.preventDefault(); cancelRecipeReset(ed); }
            });
            form.addEventListener('click', (event) => onRecipeClick(ed, event));
            editorHost.append(form);
            refreshEditor(ed);
            if (focusKey) form.querySelector('[data-focus-key="' + CSS.escape(focusKey) + '"]')?.focus();
        }

        /** The fixed identity and the revisions: code, saved row, the row's base and the one the game matches. */
        function renderProvenance(recipe) {
            const box = make('div', { class: 'ac-meta-scopes', 'data-ac-rc-provenance': true });
            const facts = make('dl', { class: 'ac-facts' });
            const code = (text) => { const dd = make('dd'); dd.append(make('code', {}, text)); return dd; };
            const target = make('dd');
            target.append(TARGETS[recipe.target] || String(recipe.target), ' ', make('code', {}, String(recipe.target)));
            facts.append(make('dt', {}, 'Recipe ID'), code(recipe.id),
                make('dt', {}, 'Owner'), code(typeof recipe.owner === 'string' && recipe.owner ? recipe.owner : recipe.id.split(':')[0]),
                make('dt', {}, 'Target'), target,
                make('dt', {}, 'Stock revision'), make('dd', {}, Number.isInteger(recipe.code_rev) ? String(recipe.code_rev) : 'Unknown'),
                make('dt', {}, 'Saved revision'), make('dd', {}, recipe.revision === null ? 'Unreadable'
                    : recipe.revision === 0 ? '0 (nothing saved)' : String(recipe.revision)
                        + (Number.isInteger(recipe.based_on_code_rev) ? ', made for stock revision ' + recipe.based_on_code_rev : '')),
                make('dt', {}, 'Published revision'), make('dd', {}, Number.isInteger(recipe.effective_rev)
                    ? recipe.effective_rev + (recipe.included ? ' (the revision the game matches)' : ' (not published: the recipe is not offered)') : 'None'));
            box.append(facts, make('p', { class: 'helper-text' }, 'Shipped with CHIM. The recipe ID, owner and target are fixed and cannot be edited here.'));
            return box;
        }

        /** A recipe this page cannot edit: its stock values and, when stored, the saved override as the server sent it. */
        function renderReadOnly(recipe) {
            const box = make('div', { class: 'ac-meta-field', 'data-ac-rc-readonly': true });
            const facts = make('dl', { class: 'ac-facts ac-meta-values' });
            facts.append(make('dt', {}, 'Stock label'), make('dd', { class: 'ac-meta-text' }, recipe.default.label),
                make('dt', {}, 'Stock failure narration'), make('dd', { class: 'ac-meta-text' }, recipe.default.failure_narration));
            box.append(facts, make('h5', {}, 'Stock steps'), stepSummary(stepsOf(recipe.default.steps)));
            if (recipe.supplied !== null) {
                box.append(make('h5', {}, 'Saved override (not applied)'), make('pre', { class: 'json-preview' }, JSON.stringify(recipe.supplied, null, 2)));
            }
            return box;
        }

        /** A read-only list of steps, as the game would run them. */
        function stepSummary(steps) {
            const list = make('ol', { class: 'ac-rc-stock' });
            steps.forEach((step) => {
                const item = make('li');
                const effect = EFFECTS[step.effect];
                const line = make('p', { class: 'ac-rc-stock-line' });
                line.append(make('strong', {}, effectName(step.effect)), ' ' + step.value + (effect ? ' ' + effect.unit : ''), ' ', make('code', {}, step.effect));
                if (step.requires.length) line.append(make('span', { class: 'helper-text' }, ' · only after step ' + step.requires.map((index) => index + 1).join(' and ') + ' succeeds'));
                item.append(line, make('p', { class: 'helper-text ac-meta-text' }, 'Success: ' + step.narration), make('p', { class: 'helper-text ac-meta-text' }, 'Failure: ' + step.failure_narration));
                list.append(item);
            });
            return list;
        }

        /** The mode select shared by every field: Stock uses the code value, Override saves the value shown. */
        function modeControl(spec) {
            const wrap = make('div', { class: 'ac-meta-mode' });
            const id = 'ac-rc-' + spec.name + '-mode';
            wrap.append(make('label', { for: id }, 'Value'));
            const select = make('select', { id, 'data-ac-rc-mode': spec.name, 'data-focus-key': spec.name + '.mode' });
            select.append(make('option', { value: 'default' }, 'Stock'), make('option', { value: 'override' }, 'Override'));
            wrap.append(select);
            return { wrap, select };
        }

        function legendFor(spec) {
            const legend = make('legend', {}, spec.label + ' ');
            const pill = make('span', { class: 'status-pill' });
            const dirtyMark = make('span', { class: 'status-pill scope', hidden: true }, 'Unsaved');
            legend.append(pill, ' ', dirtyMark);
            return { legend, pill, dirtyMark };
        }

        function renderField(ed, spec) {
            const recipe = ed.saved;
            const box = make('fieldset', { class: 'ac-meta-field', 'data-field': spec.name });
            const { legend, pill, dirtyMark } = legendFor(spec);
            box.append(legend);
            const controls = make('div', { class: 'ac-meta-controls' });
            const { wrap, select } = modeControl(spec);
            const valueWrap = make('div', { class: 'ac-meta-value' });
            const baseId = 'ac-rc-' + spec.name;
            const hint = make('p', { class: 'helper-text ac-meta-hint', id: baseId + '-hint' });
            const error = make('p', { class: 'ac-meta-error', id: baseId + '-error', hidden: true });
            let input;
            if (spec.name === 'enabled') {
                input = make('input', { type: 'checkbox', id: baseId + '-value', 'data-ac-rc-value': spec.name, 'data-focus-key': spec.name, 'aria-describedby': baseId + '-error' });
                const check = make('label', { class: 'ac-meta-check', for: baseId + '-value' });
                check.append(input, ' Offer this recipe to the game');
                valueWrap.append(check);
                hint.hidden = true;
            } else {
                valueWrap.append(make('label', { for: baseId + '-value' }, 'Text'));
                input = spec.rows
                    ? make('textarea', { id: baseId + '-value', rows: spec.rows, 'data-ac-rc-value': spec.name, 'data-focus-key': spec.name })
                    : make('input', { type: 'text', id: baseId + '-value', autocomplete: 'off', 'data-ac-rc-value': spec.name, 'data-focus-key': spec.name });
                input.setAttribute('aria-describedby', baseId + '-note ' + baseId + '-hint ' + baseId + '-error');
                valueWrap.append(input);
            }
            controls.append(wrap, valueWrap);
            box.append(controls, hint, error);
            if (spec.note) box.append(make('p', { class: 'helper-text ac-meta-note', id: baseId + '-note' }, spec.note));
            const stored = storedOf(recipe, spec.name);
            const shown = (value) => (spec.name === 'enabled' ? (value ? 'On' : 'Off (not offered)') : value);
            const facts = make('dl', { class: 'ac-facts ac-meta-values' });
            facts.append(make('dt', {}, 'Stock'), make('dd', { class: 'ac-meta-text' }, shown(defaultOf(recipe, spec.name))),
                make('dt', {}, 'Saved override'), make('dd', { class: 'ac-meta-text' }, stored.has ? shown(stored.value) : 'None'));
            box.append(facts);
            ed.ui.fields[spec.name] = { box, pill, dirtyMark, mode: select, input, hint, error };
            return box;
        }

        /** The steps field: Stock shows the code steps; Override edits a typed list of one to five registered steps. */
        function renderSteps(ed) {
            const recipe = ed.saved;
            const spec = FIELD_SPECS.find((candidate) => candidate.name === 'steps');
            const entry = ed.draft.steps;
            const box = make('fieldset', { class: 'ac-meta-field ac-rc-steps', 'data-field': 'steps' });
            const { legend, pill, dirtyMark } = legendFor(spec);
            box.append(legend);
            const controls = make('div', { class: 'ac-meta-controls' });
            const { wrap, select } = modeControl(spec);
            const about = make('p', { class: 'helper-text ac-rc-steps-note', id: 'ac-rc-steps-note' },
                'The game runs the steps in order. Each step applies one registered effect to the target, and can wait for earlier steps to succeed.');
            controls.append(wrap, about);
            box.append(controls);
            const error = make('p', { class: 'ac-meta-error', id: 'ac-rc-steps-error', tabindex: '-1', hidden: true });
            box.append(error);
            const parts = { box, pill, dirtyMark, mode: select, input: null, error, steps: [] };
            ed.ui.fields.steps = parts;
            if (entry.mode === 'default') {
                box.append(stepSummary(stepsOf(recipe.default.steps)));
                return box;
            }
            const list = make('ol', { class: 'ac-rc-step-list' });
            const choices = effectChoices(recipe);
            entry.value.forEach((step, index) => list.append(renderStep(ed, step, index, entry.value.length, choices, parts)));
            box.append(list);
            const add = button('Add step', { 'data-ac-rc-add': true, 'data-focus-key': 'steps.add', 'aria-describedby': 'ac-rc-steps-limit' });
            const addRow = make('div', { class: 'ac-meta-buttons ac-rc-add' });
            addRow.append(add, make('span', { class: 'helper-text', id: 'ac-rc-steps-limit' }, 'Up to ' + MAX_STEPS + ' steps.'));
            parts.add = add;
            box.append(addRow);
            const stock = make('details', { class: 'advanced-details ac-rc-stock-details' });
            stock.append(make('summary', {}, 'Stock steps'), stepSummary(stepsOf(recipe.default.steps)));
            if (storedOf(recipe, 'steps').has) {
                stock.append(make('p', { class: 'helper-text' }, 'A saved step list replaces these. Choose Stock above to return to them.'));
            }
            box.append(stock);
            return box;
        }

        function renderStep(ed, step, index, total, choices, parts) {
            const item = make('li', { class: 'ac-rc-step', 'data-step': index });
            const group = make('fieldset', { class: 'ac-rc-step-box' });
            group.append(make('legend', {}, 'Step ' + (index + 1)));
            const key = 'steps.' + index + '.';
            const baseId = 'ac-rc-step-' + index;
            const controls = {};
            const errorOf = (part) => make('p', { class: 'ac-meta-error', id: baseId + '-' + part + '-error', hidden: true });

            const grid = make('div', { class: 'ac-rc-step-grid' });
            const effectWrap = make('div', { class: 'ac-meta-value' });
            effectWrap.append(make('label', { for: baseId + '-effect' }, 'Effect'));
            const effect = make('select', { id: baseId + '-effect', 'data-ac-rc-step': index, 'data-part': 'effect', 'data-focus-key': key + 'effect', 'aria-describedby': baseId + '-effect-error' });
            const names = choices.includes(step.effect) ? choices : [...choices, step.effect];
            names.forEach((name) => effect.append(make('option', { value: name }, effectName(name) + (choices.includes(name) ? '' : ' (not registered)'))));
            effect.value = step.effect;
            const effectError = errorOf('effect');
            effectWrap.append(effect, effectError);
            controls.effect = { input: effect, error: effectError };

            const valueWrap = make('div', { class: 'ac-meta-value' });
            const info = EFFECTS[step.effect];
            valueWrap.append(make('label', { for: baseId + '-value' }, 'Amount' + (info ? ' (' + info.unit + ')' : '')));
            const value = make('input', {
                type: 'number', id: baseId + '-value', inputmode: 'decimal', step: info && info.whole ? 1 : 'any',
                min: info ? info.min : null, max: info ? info.max : null, 'data-ac-rc-step': index, 'data-part': 'value', 'data-focus-key': key + 'value',
                'aria-describedby': baseId + '-value-hint ' + baseId + '-value-error',
            });
            value.value = step.value;
            const valueError = errorOf('value');
            valueWrap.append(value, make('p', { class: 'helper-text ac-meta-hint', id: baseId + '-value-hint' },
                info ? 'From ' + info.min + ' to ' + info.max + (info.whole ? ', whole numbers' : '') + '.' : 'Checked by the server.'), valueError);
            controls.value = { input: value, error: valueError };
            grid.append(effectWrap, valueWrap);
            group.append(grid);

            if (index > 0) {
                const requires = make('fieldset', { class: 'ac-rc-requires', 'aria-describedby': baseId + '-requires-error' });
                requires.append(make('legend', {}, 'Runs only after these steps succeed'));
                const row = make('div', { class: 'ac-rc-require-row' });
                for (let earlier = 0; earlier < index; earlier += 1) {
                    const id = baseId + '-requires-' + earlier;
                    const check = make('input', { type: 'checkbox', id, 'data-ac-rc-step': index, 'data-part': 'requires', 'data-required': earlier, 'data-focus-key': key + 'requires.' + earlier });
                    check.checked = step.requires.includes(earlier);
                    const label = make('label', { class: 'ac-meta-check', for: id });
                    label.append(check, ' Step ' + (earlier + 1));
                    row.append(label);
                }
                const requiresError = errorOf('requires');
                requires.append(row, requiresError);
                controls.requires = { input: requires.querySelector('input'), error: requiresError };
                group.append(requires);
            }

            ['narration', 'failure_narration'].forEach((part) => {
                const wrap = make('div', { class: 'ac-meta-value ac-rc-step-text' });
                const id = baseId + '-' + part;
                wrap.append(make('label', { for: id }, part === 'narration' ? 'Success narration' : 'Failure narration'));
                const input = make('input', {
                    type: 'text', id, autocomplete: 'off', 'data-ac-rc-step': index, 'data-part': part, 'data-focus-key': key + part,
                    'aria-describedby': id + '-hint ' + id + '-error',
                });
                input.value = step[part];
                const hint = make('p', { class: 'helper-text ac-meta-hint', id: id + '-hint' });
                const error = errorOf(part);
                wrap.append(input, hint, error);
                controls[part] = { input, error, hint };
                group.append(wrap);
            });

            const label = 'step ' + (index + 1);
            const moves = make('div', { class: 'ac-meta-buttons ac-rc-step-buttons' });
            moves.append(
                button('Move up', { 'data-ac-rc-move': index, 'data-dir': -1, 'data-focus-key': key + 'up', disabled: index === 0, 'aria-label': 'Move ' + label + ' up' }),
                button('Move down', { 'data-ac-rc-move': index, 'data-dir': 1, 'data-focus-key': key + 'down', disabled: index === total - 1, 'aria-label': 'Move ' + label + ' down' }),
                button('Remove', { 'data-ac-rc-remove': index, 'data-focus-key': key + 'remove', disabled: total <= 1, 'aria-label': 'Remove ' + label }, 'ac-danger-button'),
            );
            group.append(moves);
            item.append(group);
            parts.steps[index] = controls;
            return item;
        }

        function paintEditorField(ed, spec) {
            const parts = ed.ui.fields[spec.name];
            const entry = ed.draft[spec.name];
            if (!parts || !entry) return;
            const locked = ed.busy || ed.unknown;
            const overriding = entry.mode === 'override';
            const stored = storedOf(ed.saved, spec.name);
            parts.mode.value = entry.mode;
            parts.mode.disabled = locked;
            parts.pill.className = 'status-pill ' + (stored.has ? 'custom' : 'base');
            parts.pill.textContent = stored.has ? 'Overridden' : 'Stock';
            parts.dirtyMark.hidden = !fieldDirty(ed.saved, spec.name, entry);
            const paintError = (control, message) => {
                control.error.textContent = message || '';
                control.error.hidden = !message;
                if (control.input) { if (message) control.input.setAttribute('aria-invalid', 'true'); else control.input.removeAttribute('aria-invalid'); }
            };
            if (spec.name === 'steps') {
                parts.error.textContent = ed.errors.steps || '';
                parts.error.hidden = !ed.errors.steps;
                parts.steps.forEach((controls, index) => {
                    Object.entries(controls).forEach(([part, control]) => {
                        paintError(control, ed.errors['steps.' + index + '.' + part]);
                        if (control.hint) control.hint.textContent = Array.from(control.input.value.trim()).length + ' of ' + STEP_TEXT_MAX + ' characters';
                    });
                });
                parts.box.querySelectorAll('.ac-rc-step-list :is(input, select, button)').forEach((control) => {
                    if (control.matches('[data-ac-rc-move], [data-ac-rc-remove]')) {
                        const index = Number(control.dataset.acRcMove ?? control.dataset.acRcRemove);
                        const total = entry.value.length;
                        control.disabled = locked || (control.dataset.acRcRemove !== undefined ? total <= 1
                            : Number(control.dataset.dir) < 0 ? index === 0 : index === total - 1);
                    } else {
                        control.disabled = locked;
                    }
                });
                if (parts.add) parts.add.disabled = locked || entry.value.length >= MAX_STEPS;
                return;
            }
            parts.input.disabled = locked || !overriding;
            const shown = overriding ? entry.value : defaultOf(ed.saved, spec.name);
            if (spec.name === 'enabled') parts.input.checked = shown;
            else {
                if (parts.input.value !== shown) parts.input.value = shown;
                parts.hint.textContent = Array.from(shown.trim()).length + ' of ' + spec.max + ' characters' + (overriding ? '' : ' (stock)');
            }
            paintError(parts, ed.errors[spec.name]);
        }

        /** Paints the draft, counts, buttons and status without rebuilding; writes stay locked while busy, unknown or stale. */
        function refreshEditor(ed) {
            if (!recipeMounted(ed)) return;
            const recipe = ed.saved;
            const canEdit = editable(recipe);
            const writeLocked = ed.busy || ed.unknown || ed.conflictKnown;
            if (canEdit) FIELD_SPECS.forEach((spec) => paintEditorField(ed, spec));
            const changed = dirtyNames(ed).length;
            const restamp = changed === 0 && restampable(recipe);
            ed.ui.count.textContent = !canEdit ? 'Read-only here' : restamp ? 'No unsaved changes; Save applies the saved override to the current stock recipe'
                : changed === 0 ? 'No unsaved changes' : plural(changed, 'unsaved change', 'unsaved changes');
            ed.ui.form.setAttribute('aria-busy', ed.busy ? 'true' : 'false');
            ed.ui.saveButton.hidden = !canEdit;
            ed.ui.discard.hidden = !canEdit;
            ed.ui.saveButton.disabled = writeLocked || (changed === 0 && !restamp);
            ed.ui.saveButton.textContent = ed.busy ? 'Saving…' : 'Save recipe';
            ed.ui.discard.disabled = ed.busy || changed === 0;
            ed.ui.resetAll.hidden = readOnly(recipe) || !hasOverride(recipe);
            ed.ui.resetAll.disabled = writeLocked;
            const text = ed.message ? ed.message.text : 'Saved revision ' + (recipe.revision ?? 'unreadable')
                + (recipe.supplied === null ? ': nothing saved, every field uses the stock recipe.' : '.');
            if (ed.ui.status.textContent !== text) ed.ui.status.textContent = text;
            ed.ui.status.classList.toggle('is-error', Boolean(ed.message && ed.message.error));
            paintRecipeReview(ed);
            const confirm = ed.ui.confirm;
            confirm.hidden = !ed.confirmReset;
            if (ed.confirmReset) {
                confirm.querySelector('#ac-rc-confirm-text').textContent = 'Remove every saved override for this recipe? It goes back to the stock recipe and gets a new revision.'
                    + (isDirty(ed) ? ' Your unsaved changes are discarded too.' : '');
                confirm.querySelectorAll('button').forEach((control) => { control.disabled = ed.busy; });
            }
            paintRow(ed.id);
        }

        function paintRecipeReview(ed) {
            const panel = ed.ui.review;
            panel.replaceChildren();
            if (!ed.unknown && !ed.conflictKnown) { panel.hidden = true; return; }
            const actions = make('div', { class: 'ac-meta-buttons' });
            if (ed.conflict) {
                const moved = FIELD_SPECS.filter(({ name }) => JSON.stringify(storedOf(ed.saved, name)) !== JSON.stringify(storedOf(ed.conflict, name))).map((spec) => spec.label);
                panel.append(make('p', {}, 'Not saved. This recipe was changed elsewhere and is now at revision ' + ed.conflict.revision + '. Your changes are kept below.'),
                    make('p', {}, moved.length ? 'Saved elsewhere: ' + moved.join(', ') + '.' : 'No field changed; only the revision moved.'));
                actions.append(button('Keep my changes on the new revision', { 'data-ac-rc-keep': true }),
                    button('Discard my changes and use the saved recipe', { 'data-ac-rc-take': true }));
            } else {
                panel.append(make('p', {}, ed.unknown
                    ? 'The server did not confirm whether this was saved. Your changes are kept. Read the saved recipe before saving again.'
                    : 'Not saved. This recipe was changed elsewhere. Your changes are kept. Read the saved recipe to review them.'));
                actions.append(button(ed.busy ? 'Reading…' : 'Read saved recipe', { 'data-ac-rc-reread': true, disabled: ed.busy }));
            }
            panel.append(actions);
            panel.hidden = false;
        }

        function onRecipeInput(ed, event) {
            const target = event.target;
            if (ed.busy || ed.unknown || !editable(ed.saved)) return;
            let rebuild = null;
            if (target.dataset.acRcMode) {
                const name = target.dataset.acRcMode;
                const entry = ed.draft[name];
                const next = target.value === 'override' ? 'override' : 'default';
                if (entry.mode === next) return;
                // Stock shows the stock value without forgetting the draft, so Override brings it back.
                entry.mode = next;
                Object.keys(ed.errors).forEach((key) => { if (key === name || key.startsWith(name + '.')) delete ed.errors[key]; });
                if (name === 'steps') rebuild = 'steps.mode';
            } else if (target.dataset.acRcValue) {
                const entry = ed.draft[target.dataset.acRcValue];
                if (!entry || entry.mode !== 'override') return;
                entry.value = target.type === 'checkbox' ? target.checked : target.value;
                if (ed.errors[target.dataset.acRcValue]) recheck(ed);
            } else if (target.dataset.acRcStep !== undefined) {
                const steps = ed.draft.steps.value;
                const step = steps[Number(target.dataset.acRcStep)];
                if (!step || ed.draft.steps.mode !== 'override') return;
                const part = target.dataset.part;
                if (part === 'requires') {
                    const required = Number(target.dataset.required);
                    step.requires = cleanList(target.checked ? [...step.requires, required] : step.requires.filter((index) => index !== required));
                } else if (part === 'effect') {
                    if (event.type !== 'change' || step.effect === target.value) return;
                    step.effect = target.value;
                    // Units and bounds belong to the effect, so its amount controls are rebuilt.
                    rebuild = target.dataset.focusKey;
                } else if (part === 'value' || part === 'narration' || part === 'failure_narration') {
                    step[part] = target.value;
                } else {
                    return;
                }
                if (Object.keys(ed.errors).length) recheck(ed);
            } else {
                return;
            }
            if (ed.message && !ed.message.keep) ed.message = null;
            if (rebuild) renderEditor(ed, rebuild); else refreshEditor(ed);
        }

        /** Rechecks a draft that already shows errors, so a fixed value stops being marked. */
        function recheck(ed) {
            const errors = draftErrors(ed);
            ed.errors = Object.fromEntries(Object.keys(ed.errors).filter((key) => errors[key]).map((key) => [key, errors[key]]));
        }

        /** Moves or removes a step and renumbers every requires list; a requirement that would point forward is dropped. */
        function restructure(ed, mapping, focusKey, note) {
            const steps = ed.draft.steps.value;
            const next = [];
            const dropped = [];
            mapping.forEach((from, to) => {
                const step = { ...steps[from], requires: [] };
                steps[from].requires.forEach((required) => {
                    const moved = mapping.indexOf(required);
                    if (moved >= 0 && moved < to) step.requires.push(moved); else dropped.push(to + 1);
                });
                step.requires = cleanList(step.requires);
                next.push(step);
            });
            ed.draft.steps.value = next;
            Object.keys(ed.errors).forEach((key) => { if (key.startsWith('steps')) delete ed.errors[key]; });
            const lost = [...new Set(dropped)];
            ed.message = { text: note + (lost.length ? ' Step ' + lost.join(' and ') + ' no longer waits for a step that is now after it or removed.' : '') };
            renderEditor(ed, focusKey);
        }

        function onRecipeClick(ed, event) {
            const target = event.target.closest('button');
            if (!target || target.disabled) return;
            const steps = ed.draft.steps ? ed.draft.steps.value : [];
            if (target.hasAttribute('data-ac-rc-close')) {
                closeEditor();
            } else if (target.hasAttribute('data-ac-rc-add')) {
                if (ed.busy || steps.length >= MAX_STEPS) return;
                const first = effectChoices(ed.saved)[0] || '';
                steps.push({ effect: first, value: '', requires: [], narration: '', failure_narration: '' });
                ed.message = { text: 'Step ' + steps.length + ' added. Choose its amount and narration.' };
                renderEditor(ed, 'steps.' + (steps.length - 1) + '.effect');
            } else if (target.dataset.acRcMove !== undefined) {
                const index = Number(target.dataset.acRcMove);
                const other = index + Number(target.dataset.dir);
                if (other < 0 || other >= steps.length) return;
                const mapping = steps.map((_, position) => position);
                mapping[index] = other;
                mapping[other] = index;
                const focus = 'steps.' + other + '.' + (other === 0 ? 'down' : other === steps.length - 1 ? 'up' : Number(target.dataset.dir) < 0 ? 'up' : 'down');
                restructure(ed, mapping, focus, 'Step ' + (index + 1) + ' is now step ' + (other + 1) + '.');
            } else if (target.dataset.acRcRemove !== undefined) {
                const index = Number(target.dataset.acRcRemove);
                if (steps.length <= 1) return;
                const mapping = steps.map((_, position) => position).filter((position) => position !== index);
                const focus = mapping.length > index ? 'steps.' + index + '.effect' : 'steps.add';
                restructure(ed, mapping, focus, 'Step ' + (index + 1) + ' removed.');
            } else if (target.hasAttribute('data-ac-rc-discard')) {
                ed.draft = freshDraft(ed.saved);
                ed.errors = {};
                ed.message = { text: 'Changes discarded. Nothing was sent.' };
                renderEditor(ed);
                ed.ui.status.focus();
            } else if (target.hasAttribute('data-ac-rc-reset')) {
                ed.confirmReset = true;
                refreshEditor(ed);
                ed.ui.confirm.querySelector('[data-ac-rc-cancel-reset]').focus();
            } else if (target.hasAttribute('data-ac-rc-cancel-reset')) {
                cancelRecipeReset(ed);
            } else if (target.hasAttribute('data-ac-rc-do-reset')) {
                writeRecipe(ed, 'POST', recipeUrl(ed.id, '/reset'), { expected_revision: ed.saved.revision }, []);
            } else if (target.hasAttribute('data-ac-rc-keep') || target.hasAttribute('data-ac-rc-take')) {
                const keep = target.hasAttribute('data-ac-rc-keep');
                adoptRecipe(ed, ed.conflict, keep);
                ed.message = { text: keep ? 'Now at revision ' + ed.saved.revision + '. Your changes are kept; review them and save again.' : 'Showing the saved recipe. Your changes were discarded.' };
                renderEditor(ed);
                ed.ui.status.focus();
            } else if (target.hasAttribute('data-ac-rc-reread')) {
                rereadRecipe(ed);
            }
        }

        function cancelRecipeReset(ed) {
            ed.confirmReset = false;
            refreshEditor(ed);
            ed.ui.resetAll.focus();
        }

        async function rereadRecipe(ed) {
            ed.busy = true;
            refreshEditor(ed);
            try {
                const value = await api(recipeUrl(ed.id));
                if (!validRecipe(value.composition) || value.composition.id !== ed.id) throw new Error('The server sent an answer this page cannot read.');
                if (ed.unknown) {
                    adoptRecipe(ed, value.composition, true);
                    ed.message = { text: 'Read revision ' + ed.saved.revision + '. Changes still marked Unsaved were not stored.' };
                } else {
                    ed.conflict = value.composition;
                }
            } catch (error) {
                ed.message = { text: 'The saved recipe could not be read: ' + describeRecipe(error) + ' Your changes are kept.', error: true, keep: true };
            } finally {
                ed.busy = false;
            }
            if (!recipeMounted(ed)) { paintRow(ed.id); return; }
            renderEditor(ed);
            (ed.conflictKnown ? ed.ui.review : ed.ui.status).focus();
        }

        function saveRecipe(ed) {
            if (ed.busy || ed.unknown || ed.conflictKnown || !editable(ed.saved)) return;
            ed.confirmReset = false;
            const errors = draftErrors(ed);
            ed.errors = errors;
            const keys = Object.keys(errors);
            if (keys.length) {
                ed.message = { text: 'Nothing was saved. Fix the marked ' + (keys.length === 1 ? 'value' : 'values') + ' first.', error: true, keep: true };
                refreshEditor(ed);
                const first = ed.ui.form.querySelector('[aria-invalid="true"]') || ed.ui.fields.steps?.error;
                (first || ed.ui.status).focus();
                return;
            }
            const set = {};
            const clear = [];
            dirtyNames(ed).forEach((name) => {
                const entry = ed.draft[name];
                if (entry.mode === 'default') { clear.push(name); return; }
                set[name] = name === 'steps' ? wireSteps(entry.value) : name === 'enabled' ? entry.value : entry.value.trim();
            });
            // Nothing changed is sent only to store a stale_base override again on the current stock recipe.
            if (!Object.keys(set).length && !clear.length && !restampable(ed.saved)) return;
            writeRecipe(ed, 'PUT', recipeUrl(ed.id), { expected_revision: ed.saved.revision, set, clear }, Object.keys(set));
        }

        /** Sends one revision-checked write; the editor shows only what the server answers. */
        async function writeRecipe(ed, method, url, body, sentSet) {
            ed.busy = true;
            ed.message = { text: method === 'PUT' ? 'Saving…' : 'Resetting…', keep: true };
            refreshEditor(ed);
            let focus = 'status';
            try {
                const value = await api(url, method, body, RECIPE_MARKER);
                if (!validRecipe(value.composition) || value.composition.id !== ed.id) {
                    throw Object.assign(new Error('The server sent an answer this page cannot read.'), { unknown: true });
                }
                adoptRecipe(ed, value.composition, false);
                ed.confirmReset = false;
                const folded = sentSet.filter((name) => !storedOf(ed.saved, name).has);
                ed.message = {
                    text: (method === 'PUT' ? (value.changed === false ? 'Nothing changed; the saved recipe already matched.' : 'Saved.') : 'Back to the stock recipe.')
                        + ' Revision ' + ed.saved.revision + '.'
                        + (folded.length ? ' A value equal to the stock recipe is kept as Stock, not as an override.' : '')
                        + (ed.saved.included ? '' : ' The recipe is not offered to the game.'),
                };
            } catch (error) {
                ed.confirmReset = false;
                const returned = error.body && validRecipe(error.body.composition) && error.body.composition.id === ed.id ? error.body.composition : null;
                if (error.status === 409 && error.code === 'stale_revision') {
                    ed.conflictKnown = true;
                    ed.conflict = returned;
                    ed.message = { text: 'Not saved: this recipe changed elsewhere.', error: true, keep: true };
                    focus = 'review';
                } else if (error.status === 409 && error.code === 'invalid_override' && returned && returned.revision !== ed.saved.revision) {
                    // Refused on a newer row than this page read: review that first, as for a stale revision.
                    ed.conflictKnown = true;
                    ed.conflict = returned;
                    ed.message = { text: 'Not saved: this recipe changed elsewhere, and the server refused the merged recipe.', error: true, keep: true };
                    focus = 'review';
                } else if (error.status === 409 && error.code === 'invalid_override') {
                    const detail = typeof error.body?.detail === 'string' ? error.body.detail : '';
                    const field = detail === 'invalid_label' ? 'label' : STEP_DETAILS.includes(detail) ? 'steps' : null;
                    const text = detail ? problemText(detail) : 'The server refused the merged recipe.';
                    if (field && ed.draft[field]?.mode === 'override') { ed.errors[field] = text; focus = field; }
                    ed.message = { text: 'Not saved: ' + text + ' Your changes are kept.', error: true, keep: true };
                } else if (error.status === 409 && error.code === 'revision_exhausted') {
                    ed.message = { text: 'Not saved: this recipe has used every revision number, so this server cannot store another change to it.', error: true, keep: true };
                } else if (error.unknown) {
                    ed.unknown = true;
                    ed.message = { text: 'Outcome unknown: ' + describeRecipe(error), error: true, keep: true };
                    focus = 'review';
                } else {
                    const text = error.status === 404 ? 'This recipe is no longer editable on this server. Reload the recipes.' : describeRecipe(error);
                    ed.message = { text: 'Not saved: ' + text + ' Your changes are kept.', error: true, keep: true };
                }
            } finally {
                ed.busy = false;
            }
            if (!recipeMounted(ed)) { paintRow(ed.id); return; }
            renderEditor(ed);
            if (focus === 'review') ed.ui.review.focus();
            else if (focus === 'label') ed.ui.fields.label.input.focus();
            else if (focus === 'steps') ed.ui.fields.steps.error.focus();
            else ed.ui.status.focus();
        }

        loadButton.addEventListener('click', loadRecipes);
        listHost.addEventListener('click', (event) => {
            const toggle = event.target.closest('[data-ac-recipe-open]');
            if (!toggle) return;
            const id = toggle.dataset.acRecipeOpen;
            if (openId === id) closeEditor(); else openEditor(id);
        });
        window.addEventListener('beforeunload', (event) => {
            if (Array.from(recipes.values()).some((ed) => isDirty(ed) || ed.busy)) { event.preventDefault(); event.returnValue = ''; }
        });
    })();

    // Rows show each projection's saved state, then go into their category groups.
    root.querySelectorAll('template[data-ac-detail]').forEach((source) => {
        const key = source.dataset.acDetail;
        const saved = metaOf(key);
        if (saved) syncRow(key, saved);
        const entry = policyOf(key);
        if (entry) syncPolicyRow(key, entry.saved);
    });
    rows.forEach(placeRow);
    groupsBuilt = true;
    applyFilters();
})();
