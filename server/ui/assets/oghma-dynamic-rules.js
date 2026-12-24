/** World Oghma rules (Oghma Infinium → World Oghma tab), laid out like the article library: the shared page head,
    Batch Upload (upload, review, export) and Database Management (rule set status, add a fact) cards, then the rules
    with the library toolbar (source and state filters, Add New Rule, search), pagination and the Edit / Add modals.
    The stock (bundled) package never changes. Every value enters the page as a text node or an attribute value, never as markup. */
ChimUi.page('oghma-dynamic-rules', ctx => {
    'use strict';
    const root = ctx.root;
    const h = ctx.h;
    const BASE = '/oghma-updates';
    const MARK = 'oghma-updates';
    const PAGE = 50;
    const $ = selector => root.querySelector(selector);
    const content = $('.chim-library-database');
    const alertBox = $('[data-dyn-alert]');
    const fileInput = $('[data-dyn-file]');
    const previewButton = $('[data-dyn-preview]');
    const importButton = $('[data-dyn-import]');
    const importReport = $('[data-dyn-import-report]');
    // Where a rule comes from, the same words on every library page: shipped with the install, uploaded in a file, typed in the form.
    const SOURCES = {stock: 'Stock', plugin: 'Plugin', custom: 'Custom', manual: 'Manual'};
    const SOURCE_HINTS = {stock: 'Shipped with this install', plugin: 'Shipped by an enabled CHIM plugin', custom: 'Added by uploading a file', manual: 'Written in the rule form'};
    // What a custom or manual rule replaces, if anything: the stock rule or the plugin rule of its ID.
    const replaced = item => (item.overrides_stock ? 'stock' : (item.overrides_plugin ? 'plugin' : null));
    const STATES = {applies: 'Applies', off: 'Off', reached: 'Reached', waiting: 'Not Reached'};
    const STATUS_TEXT = {active: 'Applies', disabled: 'Off', invalid: 'Invalid', conflict: 'Trigger in use'};
    const params = new URLSearchParams(window.location.search);
    const filters = {
        q: (params.get('q') ?? '').slice(0, 200),
        source: Object.hasOwn(SOURCES, params.get('source') ?? '') ? params.get('source') : '',
        state: Object.hasOwn(STATES, params.get('state') ?? '') ? params.get('state') : '',
    };
    const number = Number(params.get('offset'));
    const offset = Number.isSafeInteger(number) && number >= 0 ? number : 0;
    let uploaded = null;
    // Rules you typed (Manual) are kept on upload unless you tick the box the review shows for them.
    let replaceManual = false;
    let controller = null;
    let dialogOpen = null;
    let toastTimer = 0;

    const selected = document.querySelector('.config-navigation [data-entity="oghma-custom"]');
    selected?.classList.add('active'); selected?.closest('.tab-group')?.classList.add('active'); selected?.setAttribute('aria-current', 'page');

    const url = (values = {}) => ctx.url.ui('/configuration', {tab: 'oghma', view: 'dynamic', ...filters, ...values});
    const write = (path, method, body) => ctx.api.json(ctx.url.edit(BASE + path), {method, body: body ?? {}, purpose: MARK});
    const showError = message => { alertBox.textContent = message; alertBox.hidden = !message; };
    const showToast = (message, duration = 5000) => {
        const toast = root.querySelector('#toast');
        if (!toast) return;
        toast.querySelector('.message').textContent = message;
        toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => toast.classList.remove('show'), duration);
    };
    const button = (text, cls, handler, label) => {
        const node = h('button', {type: 'button', class: cls, text, 'aria-label': label || null});
        node.addEventListener('click', handler);
        return node;
    };
    const chips = (value, basic) => String(value ?? '').split(',').map(item => item.trim()).filter(Boolean)
        .map(item => h('span', {class: `oghma-class${basic ? ' oghma-class-basic' : ''}`, text: item}));
    const triggerText = trigger => {
        if (!trigger || typeof trigger !== 'object') return '—';
        const subject = trigger.editor_id || `${trigger.plugin}:${trigger.form_id}`;
        const sides = {imperial: 'Imperial Legion', sons: 'Stormcloaks'};
        let text = `${subject} · stage ${trigger.stage}`;
        if (trigger.kind === 'actor_death') text = `${subject} dies`;
        if (trigger.kind === 'hold_owner') text = `${subject} taken by the ${sides[trigger.owner] || trigger.owner}`;
        if (Number.isInteger(trigger.log_entry)) text += ` · journal entry ${trigger.log_entry}`;
        return text;
    };
    const requiresText = trigger => Array.isArray(trigger?.requires) && trigger.requires.length
        ? 'Also needs ' + trigger.requires.map(r => `${r.editor_id || r.form_id} stage ${r.stage}`).join(', ') : '';

    // The donor modal covered only its frame; the native dialog is placed over the same content frame, as on the article list.
    const frame = () => root.closest('#main-content') || document.documentElement;
    const fitFrame = dialog => {
        const box = frame().getBoundingClientRect();
        let top = Math.max(0, box.top), height = Math.min(window.innerHeight, box.bottom) - top;
        if (height < 320) { top = 0; height = window.innerHeight; }
        Object.assign(dialog.style, {top: top + 'px', left: box.left + 'px', width: box.width + 'px', height: height + 'px'});
        dialog.style.setProperty('--frame-height', height + 'px');
    };
    window.addEventListener('resize', () => { if (dialogOpen) fitFrame(dialogOpen); });
    const openDialog = (title, subtitle, body, footer, opener) => {
        if (dialogOpen) return null;
        const dialog = h('dialog', {class: 'oghma-modal', 'aria-labelledby': 'oghma-dyn-modal-title'},
            h('div', {class: 'modal-container'},
                h('div', {class: 'modal-header'},
                    h('div', {class: 'chim-dialog-head'}, h('h2', {class: 'modal-title', id: 'oghma-dyn-modal-title', tabindex: '-1', text: title}),
                        button('×', 'chim-dialog-close', () => dialog.close(), 'Close')),
                    subtitle ? h('p', {class: 'modal-subtitle', text: subtitle}) : null),
                h('div', {class: 'modal-body'}, body, h('div', {class: 'modal-footer chim-dialog-foot'}, footer))));
        dialog.addEventListener('cancel', event => { event.preventDefault(); dialog.close(); });
        dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
        dialog.addEventListener('close', () => { dialog.remove(); dialogOpen = null; opener?.focus(); }, {once: true});
        root.append(dialog);
        fitFrame(dialog);
        dialog.showModal();
        dialog.querySelector('.modal-title').focus();
        dialogOpen = dialog;
        return dialog;
    };

    // What the form offers to pick from (article topics, and the quests, characters and holds the rules name), read once.
    let choicesPromise = null;
    const loadChoices = () => {
        choicesPromise ??= ctx.api.json(ctx.url.edit(`${BASE}/rules/choices`)).catch(() => ({topics: [], quests: [], actors: [], holds: []}));
        return choicesPromise;
    };
    const SIDES = {imperial: 'Imperial Legion', sons: 'Stormcloaks'};
    const KINDS = {quest_stage: 'A quest reaches a stage', actor_death: 'A character dies', hold_owner: 'A Civil War hold is captured'};
    const HOLD_NAMES = {EastmarchHoldLocation: 'Eastmarch', FalkreathHoldLocation: 'Falkreath', HaafingarHoldLocation: 'Haafingar',
        HjaalmarchHoldLocation: 'Hjaalmarch', PaleHoldLocation: 'The Pale', ReachHoldLocation: 'The Reach', RiftHoldLocation: 'The Rift',
        WhiterunHoldLocation: 'Whiterun Hold', WinterholdHoldLocation: 'Winterhold'};
    const holdName = editorId => HOLD_NAMES[editorId] || String(editorId || '').replace(/HoldLocation$/, '').replace(/([a-z])([A-Z])/g, '$1 $2');
    const FORM_ID = /^[0-9A-F]{6}$/;
    const EDITOR_ID = /^[A-Za-z0-9_]{1,128}$/;
    const PLUGIN = /^[^\\/:*?"<>|\x00-\x1F]{1,255}\.(esm|esp|esl)$/i;
    const RULE_ID = /^[a-z0-9][a-z0-9_.-]{0,95}$/;
    const MAX_TEXT = 400, MAX_APPENDS = 6, MAX_REQUIRES = 4;

    // Builds the guided rule form; returns its node, a reader that turns it into a rule plus the problems found, and a filler.
    const ruleForm = (choices, creating, uid, selfId) => {
        const topics = new Set(choices.topics || []);
        const quests = new Map((choices.quests || []).map(q => [q.editor_id.toLowerCase(), q]));
        const actors = new Map((choices.actors || []).map(a => [a.editor_id.toLowerCase(), a]));
        const holds = choices.holds || [];
        const listId = name => `oghma-dyn-${uid}-${name}`;
        const datalist = (name, values) => h('datalist', {id: listId(name)}, values.map(value => h('option', {value})));
        const field = (label, input, hint) => h('div', {class: 'dyn-field'}, h('label', {for: input.id, text: label}), hint ? h('small', {text: hint}) : null, input);
        const text = (id, attrs = {}) => h('input', {type: 'text', id: listId(id), autocomplete: 'off', spellcheck: 'false', ...attrs});
        const extra = {log_entry: null, alias_match: null};

        // 1. When: a kind and the subject of that kind.
        const kindName = listId('kind');
        const kindInputs = Object.entries(KINDS).map(([value, label]) => {
            const input = h('input', {type: 'radio', name: kindName, value, id: listId(`kind-${value}`)});
            return {value, input, node: h('label', {class: 'dyn-kind-option', for: input.id}, input, h('span', {text: label}))};
        });
        const kind = () => kindInputs.find(k => k.input.checked)?.value || 'quest_stage';

        const formFields = prefix => {
            const plugin = text(`${prefix}-plugin`, {value: 'Skyrim.esm', placeholder: 'Skyrim.esm'});
            const formId = text(`${prefix}-form`, {placeholder: 'e.g. 02610C', maxlength: '8'});
            formId.addEventListener('blur', () => { formId.value = formId.value.trim().toUpperCase().replace(/^0X/, '').replace(/^[0-9A-F]{2}(?=[0-9A-F]{6}$)/, ''); });
            const box = h('details', {class: 'dyn-form-ids'}, h('summary', {class: 'chim-keep-case', text: 'Not in the list? Enter its plugin and Form ID'}),
                h('div', {class: 'dyn-row'}, field('Plugin File', plugin), field('Form ID (6 hex digits, no load order)', formId)));
            return {plugin, formId, box};
        };

        const questInput = text('quest', {list: listId('quests'), placeholder: 'Start typing, e.g. MQ104'});
        const stageInput = h('input', {type: 'number', id: listId('stage'), min: '0', max: '65535', step: '1', placeholder: 'e.g. 160'});
        const stageHint = h('small', {class: 'dyn-hint'});
        const questIds = formFields('quest');
        const questPanel = h('div', {class: 'dyn-panel'},
            h('div', {class: 'dyn-row'}, field('Quest (Editor ID)', questInput), field('Stage', stageInput)), stageHint, questIds.box);
        const knownQuest = () => quests.get(questInput.value.trim().toLowerCase());
        const syncQuest = () => {
            const quest = knownQuest();
            if (quest) {
                questIds.plugin.value = quest.plugin; questIds.formId.value = quest.form_id; questIds.box.open = false;
                stageHint.textContent = quest.stages.length ? `Stages other rules already use for ${quest.editor_id}: ${quest.stages.join(', ')}.` : '';
            } else {
                stageHint.textContent = questInput.value.trim() ? 'Not a quest the rules know yet: enter its plugin and form ID below.' : '';
                if (questInput.value.trim()) questIds.box.open = true;
            }
        };
        questInput.addEventListener('input', syncQuest);

        const actorInput = text('actor', {list: listId('actors'), placeholder: 'NPC Editor ID, e.g. Erandur'});
        const actorIds = formFields('actor');
        const actorPanel = h('div', {class: 'dyn-panel'}, field('Character (NPC Editor ID)', actorInput, 'Fires once this character is dead, however it happened.'), actorIds.box);
        actorInput.addEventListener('input', () => {
            const actor = actors.get(actorInput.value.trim().toLowerCase());
            if (actor) { actorIds.plugin.value = actor.plugin; actorIds.formId.value = actor.form_id; actorIds.box.open = false; }
            else if (actorInput.value.trim()) actorIds.box.open = true;
        });

        const holdSelect = h('select', {id: listId('hold')}, h('option', {value: '', text: 'Choose a hold…'}),
            holds.map((hold, index) => h('option', {value: String(index), text: holdName(hold.editor_id)})));
        const sideSelect = h('select', {id: listId('side')}, Object.entries(SIDES).map(([value, label]) => h('option', {value, text: label})));
        const holdPanel = h('div', {class: 'dyn-panel'}, h('div', {class: 'dyn-row'}, field('Hold', holdSelect), field('Captured By', sideSelect)),
            h('small', {text: 'Fires each time the hold passes to that side. The side that held it when the war began counts only when it takes the hold back.'}));

        // Only if these stages were also reached (quest triggers only).
        const requiresList = h('div', {class: 'dyn-list'});
        const addRequire = (value = {}) => {
            if (requiresList.children.length >= MAX_REQUIRES) return;
            const quest = text(`req-${uid}-${requiresList.children.length}-${Date.now()}`, {list: listId('quests'), placeholder: 'Quest Editor ID', value: value.editor_id || ''});
            const stage = h('input', {type: 'number', min: '0', max: '65535', step: '1', placeholder: 'Stage', value: value.stage ?? '', 'aria-label': 'Stage'});
            quest.setAttribute('aria-label', 'Quest Editor ID');
            const rowNode = h('div', {class: 'dyn-require'}, quest, stage, button('Remove', 'btn-base dyn-small', () => { rowNode.remove(); refresh(); }));
            rowNode.dynValue = () => {
                const known = quests.get(quest.value.trim().toLowerCase());
                return {editor_id: quest.value.trim(), stage: stage.value === '' ? null : Number(stage.value), plugin: known?.plugin || value.plugin || '', form_id: known?.form_id || value.form_id || ''};
            };
            requiresList.append(rowNode);
            refresh();
        };
        const addRequireButton = button('+ Also Require a Quest Stage', 'btn-base dyn-small', () => addRequire());
        const requiresBox = h('details', {class: 'dyn-requires'}, h('summary', {class: 'chim-keep-case', text: 'Only if other quest stages were also reached (optional)'}),
            h('small', {text: 'For example a side-specific ending: the rule waits until every stage listed here is done too. Up to 4.'}), requiresList, addRequireButton);

        // 2. What: one card per article, with text for everyone and text for experts.
        const appendsList = h('div', {class: 'dyn-list'});
        const counter = area => {
            const note = h('span', {class: 'dyn-counter'});
            const update = () => { const n = area.value.length; note.textContent = `${n} / ${MAX_TEXT}`; note.classList.toggle('is-over', n > MAX_TEXT); };
            area.addEventListener('input', () => { update(); refresh(); });
            update();
            return note;
        };
        const addAppend = (value = {}) => {
            if (appendsList.children.length >= MAX_APPENDS) return;
            const n = `${appendsList.children.length}-${Date.now()}`;
            const topic = text(`topic-${n}`, {list: listId('topics'), placeholder: 'e.g. whiterun', value: value.topic || ''});
            const topicNote = h('small', {class: 'dyn-hint'});
            const basic = h('textarea', {id: listId(`basic-${n}`), rows: '3', placeholder: 'Written as something that has happened, e.g. “Dragons attacked Whiterun.”'});
            const advanced = h('textarea', {id: listId(`advanced-${n}`), rows: '2', placeholder: 'Optional: what only well-informed people know.'});
            basic.value = value.basic_text || ''; advanced.value = value.advanced_text || '';
            const basicTags = text(`btags-${n}`, {placeholder: 'e.g. common', value: value.basic_tags_add || ''});
            const advancedTags = text(`atags-${n}`, {placeholder: 'e.g. nord, scholar', value: value.advanced_tags_add || ''});
            const tags = h('details', {class: 'dyn-tags', open: value.basic_tags_add || value.advanced_tags_add ? true : null},
                h('summary', {text: 'Change who may read this article (optional)'}),
                h('small', {text: 'Tags added here widen who can read the whole article, not just this fact. No ! tags; common only on the basic level.'}),
                h('div', {class: 'dyn-row'}, field('Add Basic Tags', basicTags), field('Add Advanced Tags', advancedTags)));
            const card = h('fieldset', {class: 'dyn-append-card'},
                h('legend', {}, h('span', {class: 'dyn-append-number'}), button('Remove', 'btn-base dyn-small', () => { card.remove(); refresh(); })),
                field('Article', topic), topicNote,
                field('Everyone Learns', basic), counter(basic),
                field('Experts Also Learn', advanced), counter(advanced), tags);
            topic.addEventListener('input', () => {
                const value = topic.value.trim().toLowerCase();
                topicNote.textContent = value && topics.size && !topics.has(value) ? 'No article has this topic. Pick one from the list.' : '';
                refresh();
            });
            topic.addEventListener('blur', () => { topic.value = topic.value.trim().toLowerCase(); });
            card.dynValue = () => {
                const out = {topic: topic.value.trim().toLowerCase()};
                if (basic.value.trim()) out.basic_text = basic.value.trim();
                if (basicTags.value.trim()) out.basic_tags_add = basicTags.value.trim();
                if (advanced.value.trim()) out.advanced_text = advanced.value.trim();
                if (advancedTags.value.trim()) out.advanced_tags_add = advancedTags.value.trim();
                return out;
            };
            appendsList.append(card);
            refresh();
            return topic;
        };
        const addAppendButton = button('+ Add Another Article', 'btn-base dyn-small', () => addAppend()?.focus());

        // 3. Name.
        const idInput = text('id', {placeholder: 'e.g. my.mq104-160', maxlength: '96', readonly: creating ? null : true, class: creating ? null : 'is-readonly'});
        let idTouched = !creating;
        idInput.addEventListener('input', () => { idTouched = true; refresh(); });
        const summary = h('p', {class: 'dyn-summary', 'aria-live': 'polite'});
        // Another applying rule already fires on this exact trigger: the server would refuse the save, so say so now.
        const conflictNote = h('p', {class: 'dyn-conflict', role: 'note', hidden: true});
        const existingRule = trigger => {
            if (trigger.kind === 'quest_stage') {
                if (trigger.requires?.length || Number.isInteger(trigger.log_entry) || trigger.alias_match) return null;
                return knownQuest()?.rules?.[String(trigger.stage)] ?? null;
            }
            if (trigger.kind === 'actor_death') return actors.get(String(trigger.editor_id).toLowerCase())?.rule ?? null;
            return holds[Number(holdSelect.value)]?.rules?.[trigger.owner] ?? null;
        };
        const extraNote = h('small', {class: 'dyn-hint'});

        const read = () => {
            const problems = [];
            const k = kind();
            let trigger;
            if (k === 'quest_stage') {
                const stage = stageInput.value === '' ? NaN : Number(stageInput.value);
                trigger = {kind: k, plugin: questIds.plugin.value.trim(), form_id: questIds.formId.value.trim().toUpperCase(), editor_id: questInput.value.trim(), stage};
                if (!EDITOR_ID.test(trigger.editor_id)) problems.push('Enter the quest’s editor ID (letters, digits and _ only).');
                if (!Number.isInteger(stage) || stage < 0 || stage > 65535) problems.push('Enter a stage number from 0 to 65535.');
                if (extra.log_entry !== null) trigger.log_entry = extra.log_entry;
                if (extra.alias_match) trigger.alias_match = extra.alias_match;
                const requires = [...requiresList.children].map(node => node.dynValue()).filter(r => r.editor_id || r.stage !== null);
                requires.forEach((r, i) => {
                    if (!EDITOR_ID.test(r.editor_id) || !Number.isInteger(r.stage) || r.stage < 0 || r.stage > 65535) problems.push(`Required stage ${i + 1}: enter a quest editor ID and a stage number.`);
                    else if (!r.plugin || !r.form_id) problems.push(`Required stage ${i + 1}: ${r.editor_id} is not a quest the rules know; edit as JSON to give its plugin and form ID.`);
                });
                if (requires.length) trigger.requires = requires.map(r => ({plugin: r.plugin, form_id: r.form_id, editor_id: r.editor_id, stage: r.stage}));
            } else if (k === 'actor_death') {
                trigger = {kind: k, plugin: actorIds.plugin.value.trim(), form_id: actorIds.formId.value.trim().toUpperCase(), editor_id: actorInput.value.trim()};
                if (!EDITOR_ID.test(trigger.editor_id)) problems.push('Enter the character’s editor ID (letters, digits and _ only).');
            } else {
                const hold = holds[Number(holdSelect.value)];
                if (!hold) problems.push('Choose a hold.');
                trigger = {kind: k, plugin: hold?.plugin || '', form_id: hold?.form_id || '', editor_id: hold?.editor_id || '', owner: sideSelect.value, initial: hold?.initial || ''};
            }
            if (k !== 'hold_owner') {
                if (!PLUGIN.test(trigger.plugin)) problems.push('Enter the plugin file, e.g. Skyrim.esm.');
                if (!FORM_ID.test(trigger.form_id) || trigger.form_id === '000000') problems.push('Enter the form ID as 6 hex digits without the load order, e.g. 02610C.');
            }
            const appends = [...appendsList.children].map(node => node.dynValue());
            if (!appends.length) problems.push('Add at least one article to update.');
            const seen = new Set();
            appends.forEach((a, i) => {
                const label = `Article ${i + 1}`;
                if (!a.topic) problems.push(`${label}: choose the article to update.`);
                else if (topics.size && !topics.has(a.topic)) problems.push(`${label}: “${a.topic}” is not an article.`);
                if (a.topic && seen.has(a.topic)) problems.push(`${label}: “${a.topic}” is listed twice; put both texts in one card.`);
                seen.add(a.topic);
                if (!a.basic_text && !a.advanced_text && !a.basic_tags_add && !a.advanced_tags_add) problems.push(`${label}: write what the world learns.`);
                for (const level of ['basic', 'advanced']) {
                    if ((a[`${level}_text`] || '').length > MAX_TEXT) problems.push(`${label}: the ${level === 'basic' ? 'everyone' : 'experts'} text is over ${MAX_TEXT} characters.`);
                    const tagList = String(a[`${level}_tags_add`] || '').split(',').map(t => t.trim().toLowerCase()).filter(Boolean);
                    if (tagList.some(t => t.startsWith('!'))) problems.push(`${label}: tags may not start with !.`);
                    if (level === 'advanced' && tagList.includes('common')) problems.push(`${label}: common is only allowed on the basic level.`);
                }
            });
            if (creating && !idTouched) idInput.value = suggestId(trigger);
            const id = idInput.value.trim();
            if (!RULE_ID.test(id)) problems.push('Give the rule a name: lower-case letters, digits, . _ and -, starting with a letter or digit.');
            return {rule: {id, trigger, appends}, problems};
        };
        const suggestId = trigger => {
            const name = trigger.kind === 'hold_owner' ? holdName(trigger.editor_id).replace(/^The |\s+Hold$/g, '') : trigger.editor_id;
            const subject = String(name || 'rule').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'rule';
            const tail = trigger.kind === 'quest_stage' ? (Number.isInteger(trigger.stage) ? `-${trigger.stage}` : '') : trigger.kind === 'hold_owner' ? `-${trigger.owner}` : '-dies';
            return `my.${subject}${tail}`.slice(0, 96);
        };
        const describe = ({rule}) => {
            const t = rule.trigger;
            let when = 'When the trigger happens';
            if (t.kind === 'quest_stage' && t.editor_id && Number.isInteger(t.stage)) when = `When ${t.editor_id} reaches stage ${t.stage}`;
            if (t.kind === 'actor_death' && t.editor_id) when = `When ${t.editor_id} dies`;
            if (t.kind === 'hold_owner' && t.editor_id) when = `When ${holdName(t.editor_id)} is captured by the ${SIDES[t.owner]}`;
            if (t.requires?.length) when += ` (after ${t.requires.map(r => `${r.editor_id} ${r.stage}`).join(', ')})`;
            const targets = rule.appends.map(a => a.topic).filter(Boolean);
            return `${when}, ${targets.length ? targets.join(', ') + (targets.length > 1 ? ' learn' : ' learns') : 'no article learns'} something new.`;
        };
        let refreshing = false;
        const refresh = () => {
            if (refreshing) return;
            refreshing = true;
            const k = kind();
            questPanel.hidden = k !== 'quest_stage'; requiresBox.hidden = k !== 'quest_stage';
            actorPanel.hidden = k !== 'actor_death'; holdPanel.hidden = k !== 'hold_owner';
            [...appendsList.children].forEach((card, i) => { card.querySelector('.dyn-append-number').textContent = `Article ${i + 1}`; });
            addAppendButton.hidden = appendsList.children.length >= MAX_APPENDS;
            addRequireButton.hidden = requiresList.children.length >= MAX_REQUIRES;
            const result = read();
            summary.textContent = describe(result);
            const other = existingRule(result.rule.trigger);
            conflictNote.hidden = !other || other === selfId;
            if (!conflictNote.hidden) {
                conflictNote.replaceChildren(`The rule ${other} already fires on this. Change that rule instead, or add a required stage so this one fires only in some games. `,
                    h('a', {href: url({q: other, source: '', state: '', offset: ''}) + '#entries', text: `Show ${other}`}));
            }
            refreshing = false;
        };
        kindInputs.forEach(k => k.input.addEventListener('change', refresh));
        [stageInput, holdSelect, sideSelect, questIds.plugin, questIds.formId, actorIds.plugin, actorIds.formId].forEach(node => node.addEventListener('input', refresh));
        questInput.addEventListener('input', refresh); actorInput.addEventListener('input', refresh);

        const fill = rule => {
            const t = rule?.trigger && typeof rule.trigger === 'object' ? rule.trigger : {};
            const k = Object.hasOwn(KINDS, t.kind) ? t.kind : 'quest_stage';
            kindInputs.forEach(item => { item.input.checked = item.value === k; });
            extra.log_entry = Number.isInteger(t.log_entry) ? t.log_entry : null;
            extra.alias_match = t.alias_match && Object.keys(t.alias_match).length ? t.alias_match : null;
            extraNote.textContent = [extra.log_entry !== null ? `journal entry ${extra.log_entry}` : '', extra.alias_match ? 'alias matching' : '']
                .filter(Boolean).join(' and ').replace(/^(.+)$/, 'This rule also uses $1, kept as it is. Use Advanced › Edit As JSON to change it.');
            if (k === 'quest_stage') {
                questInput.value = t.editor_id || ''; stageInput.value = Number.isInteger(t.stage) ? String(t.stage) : '';
                questIds.plugin.value = t.plugin || 'Skyrim.esm'; questIds.formId.value = t.form_id || '';
                syncQuest();
                if (!knownQuest() && t.form_id) { questIds.plugin.value = t.plugin; questIds.formId.value = t.form_id; }
            } else if (k === 'actor_death') {
                actorInput.value = t.editor_id || ''; actorIds.plugin.value = t.plugin || 'Skyrim.esm'; actorIds.formId.value = t.form_id || '';
                actorIds.box.open = !actors.has(String(t.editor_id || '').toLowerCase());
            } else {
                const index = holds.findIndex(hold => hold.form_id === t.form_id && hold.plugin.toLowerCase() === String(t.plugin || '').toLowerCase());
                holdSelect.value = index >= 0 ? String(index) : ''; sideSelect.value = Object.hasOwn(SIDES, t.owner) ? t.owner : 'imperial';
            }
            requiresList.replaceChildren();
            (Array.isArray(t.requires) ? t.requires : []).forEach(r => addRequire(r));
            requiresBox.open = requiresList.children.length > 0;
            appendsList.replaceChildren();
            (Array.isArray(rule?.appends) && rule.appends.length ? rule.appends : [{}]).forEach(a => addAppend(a));
            if (typeof rule?.id === 'string') idInput.value = rule.id;
            idTouched = !creating || (typeof rule?.id === 'string' && rule.id !== '');
            refresh();
        };

        const node = h('div', {class: 'dyn-form'},
            datalist('topics', [...topics]), datalist('quests', [...quests.values()].map(q => q.editor_id)), datalist('actors', [...actors.values()].map(a => a.editor_id)),
            h('section', {class: 'dyn-section'}, h('h3', {class: 'chim-keep-case', text: '1. When should this happen?'}),
                h('div', {class: 'dyn-kinds', role: 'radiogroup', 'aria-label': 'Trigger'}, kindInputs.map(k => k.node)),
                questPanel, actorPanel, holdPanel, requiresBox, extraNote, conflictNote),
            h('section', {class: 'dyn-section'}, h('h3', {class: 'chim-keep-case', text: '2. What does the world learn?'}),
                h('small', {text: 'Each card adds to one existing article; nothing is ever replaced or removed. Write it as a past event, since it stays true later. Write {{player}} where the player name belongs.'}),
                appendsList, addAppendButton),
            h('section', {class: 'dyn-section'}, h('h3', {text: '3. Rule Name'}),
                field('Rule ID', idInput, creating ? 'Filled in for you; change it if you like. Using a stock rule’s ID replaces that rule with yours.' : 'A rule keeps its ID. To make a separate rule, use Add New Rule.')),
            summary);
        return {node, read, fill};
    };

    // Edit / Add New Rule: the guided form (or the rule as JSON), with Save, the rule's own off/on/revert actions and Cancel.
    let formSerial = 0;
    const openRule = async (item, opener) => {
        if (dialogOpen) return;
        const creating = item === null;
        const choices = await loadChoices();
        const form = ruleForm(choices, creating, ++formSerial, creating ? null : item.id);
        const status = h('div', {class: 'oghma-status', role: 'status', 'aria-live': 'polite'});
        const editor = h('textarea', {id: 'oghma-dyn-rule', rows: '18', spellcheck: 'false', class: 'oghma-dynamic-json', 'aria-label': 'Rule JSON', hidden: true});
        let jsonMode = false;
        const showProblems = problems => {
            status.setAttribute('role', 'alert');
            status.replaceChildren(h('strong', {text: 'Fix these first:'}), h('ul', {}, problems.map(p => h('li', {text: p}))));
        };
        const toggle = button('Edit As JSON', 'btn-secondary', () => {
            status.replaceChildren();
            if (!jsonMode) {
                editor.value = JSON.stringify(form.read().rule, null, 2);
            } else {
                let parsed;
                try { parsed = JSON.parse(editor.value); } catch { showProblems(['The JSON is not valid; fix it or cancel.']); return; }
                form.fill(parsed);
            }
            jsonMode = !jsonMode;
            form.node.hidden = jsonMode; editor.hidden = !jsonMode;
            toggle.textContent = jsonMode ? 'Back To The Form' : 'Edit As JSON';
        });
        form.fill(creating ? {appends: [{}]} : item.rule);
        const save = button('Save Rule', 'btn-save', async () => {
            let rule;
            if (jsonMode) {
                try { rule = JSON.parse(editor.value); } catch { showProblems(['The rule is not valid JSON.']); return; }
            } else {
                const result = form.read();
                if (result.problems.length) { showProblems(result.problems); return; }
                rule = result.rule;
            }
            save.disabled = true;
            try {
                const reply = await write('/rules', 'POST', {rule});
                dialog.close();
                showToast(`Saved ${reply?.rule?.id} (${SOURCES[reply?.source] || reply?.source}${replaced(reply ?? {}) ? `, replacing the ${replaced(reply)} rule` : ''}).` + (reply?.reapplied ? ` ${reply.reapplied} new appends applied to stages already reached.` : ''));
                load();
            } catch (error) {
                status.setAttribute('role', 'alert'); status.textContent = error?.message || 'The rule was not saved.'; save.disabled = false;
            }
        });
        const act = (text, cls, path, method, done) => button(text, cls, async event => {
            event.currentTarget.disabled = true;
            try { await write(path, method); dialog.close(); showToast(done); load(); }
            catch (error) { status.setAttribute('role', 'alert'); status.textContent = error?.message || 'The change was not saved.'; event.currentTarget.disabled = false; }
        });
        const id = creating ? '' : encodeURIComponent(item.id);
        const shipped = !creating && (item.source === 'stock' || item.source === 'plugin');
        // The save note sits above the footer, so the footer keeps one row of buttons: Cancel first, Save last.
        const saveNote = creating ? null : h('p', {class: 'modal-footer-note', text: shipped
            ? `Saving keeps your version as a Manual rule in place of the ${item.source} one; the ${item.source === 'stock' ? 'stock package' : 'plugin’s file'} never changes.`
            : 'Appends already made keep their text; saving changes what this rule appends from now on.'});
        const footer = [
            button('Cancel', 'btn-cancel', () => dialog.close()),
            !creating && item.status === 'active' ? act('Turn Off', 'btn-secondary', `/rules/${id}/disable`, 'POST', 'Rule turned off.') : null,
            !creating && item.status === 'disabled' ? act('Turn On', 'btn-secondary', `/rules/${id}/enable`, 'POST', 'Rule turned on.') : null,
            !creating && !shipped ? act(replaced(item) ? `Revert to ${SOURCES[replaced(item)]}` : 'Delete Rule', 'btn-danger', `/rules/${id}`, 'DELETE', replaced(item) ? `Rule reverted to the ${replaced(item)} rule.` : 'Rule deleted.') : null,
            save,
        ];
        const dialog = openDialog(creating ? 'Add Rule' : 'Edit Rule',
            creating ? 'Choose what happens in the game, then what the world learns. Your rule is kept as Manual; stock rules never change.'
                : `${SOURCES[item.source] || item.source}${item.plugin ? ` (${item.plugin})` : ''}${replaced(item) ? ` (replaces the ${replaced(item)} rule)` : ''} · ${STATUS_TEXT[item.status] || item.status}`,
            // Raw JSON editing stays available, under Advanced instead of in the footer.
            [form.node, editor, h('details', {class: 'dyn-json-advanced'}, h('summary', {text: 'Advanced'}), toggle), saveNote, status], footer, opener);
        dialog?.querySelector('.dyn-kind-option input:checked')?.focus();
    };

    // Add a Fact: one append by hand to an existing article, for the active playthrough only.
    const openFact = async opener => {
        if (dialogOpen) return;
        const topics = new Set((await loadChoices()).topics || []);
        const status = h('p', {class: 'oghma-status', role: 'status', 'aria-live': 'polite'});
        const field = (label, name, tag, hint) => [h('label', {for: `oghma-dyn-${name}`, text: label}), hint ? h('small', {text: hint}) : null,
            h(tag, {id: `oghma-dyn-${name}`, name, ...(tag === 'textarea' ? {rows: '3'} : {type: 'text'}), maxlength: '400', autocomplete: 'off',
                list: name === 'topic' ? 'oghma-dyn-fact-topics' : null})];
        const form = h('form', {}, h('datalist', {id: 'oghma-dyn-fact-topics'}, [...topics].map(value => h('option', {value}))),
            field('Article Topic', 'topic', 'input', 'An existing article; start typing to pick one, e.g. whiterun.'),
            field('Basic Text', 'basic_text', 'textarea', 'What everyone who knows the basic article now knows. Write {{player}} for the player name.'),
            field('Add Basic Tags', 'basic_tags', 'input', 'Comma separated, e.g. common.'),
            field('Advanced Text', 'advanced_text', 'textarea', 'Known only at the advanced level.'),
            field('Add Advanced Tags', 'advanced_tags', 'input', 'Comma separated; common is not allowed here.'), status);
        const add = button('Add Fact', 'btn-save', async () => {
            const data = new FormData(form);
            const body = {topic: String(data.get('topic') ?? '').trim()};
            for (const key of ['basic_text', 'basic_tags', 'advanced_text', 'advanced_tags']) {
                const value = String(data.get(key) ?? '').trim();
                if (value) body[key] = value;
            }
            body.topic = body.topic.toLowerCase();
            if (!body.topic) { status.setAttribute('role', 'alert'); status.textContent = 'Enter an article topic first.'; return; }
            if (topics.size && !topics.has(body.topic)) { status.setAttribute('role', 'alert'); status.textContent = `“${body.topic}” is not an article. Pick one from the list.`; return; }
            if (Object.keys(body).length === 1) { status.setAttribute('role', 'alert'); status.textContent = 'Enter some text or tags to add.'; return; }
            add.disabled = true;
            try { const reply = await write('/manual', 'POST', body); dialog.close(); showToast(`Added fact ${reply?.update_id} to ${body.topic}.`); }
            catch (error) { status.setAttribute('role', 'alert'); status.textContent = error?.message || 'The fact was not added.'; add.disabled = false; }
        });
        const dialog = openDialog('Add A Fact To This Save', 'Appended to one existing article for the active save only. Loading an earlier save keeps it, as it was added by hand. Hide it on Playthrough Oghma if you no longer want it.',
            form, [button('Cancel', 'btn-cancel', () => dialog.close()), add], opener);
        dialog?.querySelector('input')?.focus();
    };
    $('[data-dyn-fact]')?.addEventListener('click', event => openFact(event.currentTarget));

    const filterLinks = (key, options, labelId) => h('div', {class: 'filter-buttons', role: 'group', 'aria-labelledby': labelId},
        h('a', {class: 'alphabet-button', href: url({[key]: '', offset: ''}) + '#entries', 'aria-current': filters[key] ? null : 'page', text: 'All'}),
        Object.entries(options).map(([value, text]) => h('a', {class: 'alphabet-button', href: url({[key]: value, offset: ''}) + '#entries', 'aria-current': filters[key] === value ? 'page' : null, text})));

    const pageLinks = total => {
        const pages = Math.max(1, Math.ceil(total / PAGE)), page = Math.floor(offset / PAGE) + 1;
        if (pages <= 1) return null;
        const link = (n, text) => h('a', {href: url({offset: n > 1 ? String((n - 1) * PAGE) : ''}) + '#entries', text});
        const nav = h('nav', {class: 'catalog-pagination', 'aria-label': 'World Oghma rules pagination'});
        nav.append(page > 1 ? link(page - 1, 'Previous') : h('span', {'aria-disabled': 'true', text: 'Previous'}));
        for (let n = 1; n <= pages; n++) nav.append(n === page ? h('span', {'aria-current': 'page', text: String(n)}) : link(n, String(n)));
        nav.append(page < pages ? link(page + 1, 'Next') : h('span', {'aria-disabled': 'true', text: 'Next'}));
        return nav;
    };

    const textCell = (appends, level) => h('td', {}, appends.filter(a => a?.[`${level}_text`] || a?.[`${level}_tags_add`]).map(a => h('div', {class: 'oghma-dynamic-append'},
        h('strong', {text: `${a.topic}: `}), String(a[`${level}_text`] ?? ''), chips(a[`${level}_tags_add`], level === 'basic'))));

    const row = item => {
        const rule = item.rule && typeof item.rule === 'object' ? item.rule : {};
        const appends = Array.isArray(rule.appends) ? rule.appends : [];
        const needs = requiresText(rule.trigger);
        const edit = button('Edit', 'action-button edit', event => openRule(item, event.currentTarget), `Edit rule ${item.id}`);
        edit.dataset.ruleId = item.id;
        return h('tr', {class: item.status === 'active' ? null : 'is-off'},
            // The rule's stored ID stays out of view: it is the trigger cell's tooltip and in the editor's Advanced JSON.
            h('td', {title: `Rule ID: ${item.id}`}, triggerText(rule.trigger), needs ? h('small', {class: 'oghma-muted', text: needs}) : null),
            h('td', {}, appends.map(a => h('span', {class: 'oghma-class', text: String(a?.topic ?? '')}))),
            textCell(appends, 'basic'),
            textCell(appends, 'advanced'),
            h('td', {}, h('span', {class: `library-source library-source--${item.source}`, title: item.plugin ? `${SOURCE_HINTS.plugin}: ${item.plugin}` : (SOURCE_HINTS[item.source] || null), text: SOURCES[item.source] || item.source}),
                replaced(item) ? h('small', {class: 'oghma-muted', text: `replaces ${replaced(item)}`}) : null),
            h('td', {}, h('span', {class: `oghma-dynamic-state ${item.status === 'active' ? 'is-on' : 'is-off'}`, text: STATUS_TEXT[item.status] || item.status})),
            h('td', {text: item.reached ? `Reached${item.appended ? ` · ${item.appended} appended` : ''}` : 'Not reached'}),
            h('td', {}, edit));
    };

    const load = async () => {
        controller?.abort();
        controller = new AbortController();
        const query = new URLSearchParams({limit: String(PAGE), offset: String(offset)});
        if (filters.q) query.set('q', filters.q);
        if (filters.source) query.set('filter[source]', filters.source);
        if (filters.state) query.set('filter[state]', filters.state);
        try {
            const reply = await ctx.api.json(ctx.url.edit(`${BASE}/rules?${query}`), {signal: controller.signal});
            render(reply);
            showError('');
        } catch (error) {
            if (error?.name === 'AbortError') return;
            content.replaceChildren(h('p', {role: 'alert', text: error?.status === 403 ? 'Open this page from this server or sign in to manage dynamic Oghma.' : (error?.message || 'The rules could not be loaded.')}));
        }
    };

    const render = reply => {
        const items = Array.isArray(reply.items) ? reply.items : [];
        const counts = reply.counts || {};
        const version = $('[data-dyn-version]');
        if (version) version.textContent = String(reply.version ?? 'unknown');
        const countLine = $('[data-dyn-counts]');
        if (countLine) countLine.textContent = `${counts.stock ?? 0} stock · ${counts.plugin ?? 0} plugin · ${counts.custom ?? 0} custom · ${counts.manual ?? 0} manual (${counts.overrides ?? 0} replacing stock or plugin rules) · ${counts.off ?? 0} off · ${counts.reached ?? 0} reached in this save`;
        const search = h('form', {class: 'search-container', role: 'search'},
            h('input', {type: 'text', name: 'q', value: filters.q, placeholder: 'Search quests, articles or text...', 'aria-label': 'Search rules', maxlength: '200'}),
            h('button', {type: 'submit', class: 'action-button edit', text: 'Search'}));
        search.addEventListener('submit', event => { event.preventDefault(); window.location.assign(url({q: event.currentTarget.elements.namedItem('q').value.trim(), offset: ''}) + '#entries'); });
        const first = items.length ? offset + 1 : 0, last = offset + items.length;
        const pages = Math.max(1, Math.ceil((reply.total ?? 0) / PAGE));
        const filtered = Boolean(filters.q || filters.source || filters.state);
        // Optional parts are null when absent; replaceChildren would print them as text.
        content.replaceChildren(...[
            h('h2', {id: 'entries', class: 'chim-library-database-title visually-hidden', tabindex: '-1', text: 'World Oghma Rules'}),
            h('div', {class: 'chim-library-toolbar'},
                h('div', {class: 'chim-library-filters'},
                    h('div', {class: 'chim-library-filter'}, h('strong', {class: 'chim-library-filter-label', id: 'oghma-dyn-source-label', text: 'Source:'}), filterLinks('source', SOURCES, 'oghma-dyn-source-label')),
                    h('div', {class: 'chim-library-filter'}, h('strong', {class: 'chim-library-filter-label', id: 'oghma-dyn-state-label', text: 'State:'}), filterLinks('state', STATES, 'oghma-dyn-state-label'))),
                h('div', {class: 'action-container'}, button('Add Rule', 'action-button add-new', event => openRule(null, event.currentTarget)), search)),
            reply.total > 0 ? h('div', {class: 'catalog-pagination-bar'},
                h('span', {}, 'Showing ', h('strong', {text: `${first}–${last}`}), ' of ', h('strong', {text: String(reply.total)}), ' rules'),
                h('span', {}, 'Page ', h('strong', {text: String(Math.floor(offset / PAGE) + 1)}), ' of ', h('strong', {text: String(pages)}))) : null,
            h('div', {class: 'table-container', tabindex: '0', role: 'region', 'aria-label': 'World Oghma rules'},
                h('table', {class: 'oghma-entries oghma-entries--dynamic'},
                    h('thead', {}, h('tr', {}, ['Trigger', 'Appends To', 'Basic Text', 'Advanced Text', 'Source', 'State', 'This Save', 'Actions'].map(text => h('th', {scope: 'col', text})))),
                    h('tbody', {}, items.map(row)))),
            items.length ? null : h('p', {text: filtered ? 'No rules match.' : 'No rules are loaded.'}),
            items.length || !filtered ? null : h('p', {}, h('a', {href: ctx.url.ui('/configuration', {tab: 'oghma', view: 'dynamic'}) + '#entries', text: 'Clear search and filters'})),
            pageLinks(reply.total ?? 0)].filter(Boolean));
    };

    // Batch Upload: review first, then store all or none (stored rules show as Custom); export saves every custom, manual and turned-off rule.
    fileInput.addEventListener('change', async () => {
        uploaded = null; replaceManual = false; importButton.disabled = true; importReport.replaceChildren();
        const file = fileInput.files?.[0];
        previewButton.disabled = !file;
        if (!file) return;
        if (file.size > 1048576) { importReport.replaceChildren(h('p', {class: 'oghma-alert', role: 'alert', text: 'The file is larger than 1 MiB.'})); previewButton.disabled = true; return; }
        try { uploaded = JSON.parse(await file.text()); } catch { importReport.replaceChildren(h('p', {class: 'oghma-alert', role: 'alert', text: 'The file is not valid JSON.'})); previewButton.disabled = true; }
    });
    const report = (reply, stored) => {
        const line = (label, ids) => ids?.length ? h('p', {}, h('strong', {text: `${label} (${ids.length}): `}), ids.join(', ')) : null;
        // Empty lists give no line (null), which replaceChildren would print as the text "null".
        importReport.replaceChildren(...[
            h('p', {class: 'oghma-notice', text: stored ? `Stored. ${reply.reapplied ?? 0} new appends applied to stages already reached.` : 'Review only: nothing is stored yet. Use Store Upload to keep it.'}),
            line('New', reply.added), line(replaceManual ? 'Replacing your Custom and Manual rules' : 'Replacing your Custom rules', reply.replaced),
            line('Replacing stock rules', reply.overrides), line('Turned off', reply.disabled),
            line('Kept as you typed them (Manual, not replaced)', reply.kept)].filter(Boolean));
        if (!stored && (reply.kept?.length || replaceManual)) {
            const box = h('input', {type: 'checkbox'});
            box.checked = replaceManual;
            // Replacing Manual rules is opt-in and changes what is stored, so the choice reviews the file again.
            box.addEventListener('change', () => { replaceManual = box.checked; preview(); });
            importReport.append(h('label', {class: 'dyn-check'}, box, ' Also replace my Manual rules with the file\'s version'));
        }
    };
    const preview = async () => {
        try { report(await write('/rules/import', 'POST', {document: uploaded, preview: true, replace_manual: replaceManual}), false); importButton.disabled = false; }
        catch (error) { importReport.replaceChildren(h('p', {class: 'oghma-alert', role: 'alert', text: error?.message || 'The file was refused.'})); importButton.disabled = true; }
    };
    previewButton.addEventListener('click', preview);
    importButton.addEventListener('click', async () => {
        importButton.disabled = true;
        try { report(await write('/rules/import', 'POST', {document: uploaded, preview: false, replace_manual: replaceManual}), true); load(); }
        catch (error) { importReport.replaceChildren(h('p', {class: 'oghma-alert', role: 'alert', text: error?.message || 'The file was not stored.'})); }
    });
    $('[data-dyn-export]').addEventListener('click', async () => {
        try {
            const reply = await ctx.api.json(ctx.url.edit(`${BASE}/rules/export`));
            const blob = URL.createObjectURL(new Blob([JSON.stringify(reply, null, 1)], {type: 'application/json;charset=utf-8'}));
            const link = h('a', {href: blob, download: 'dynamic-oghma-rules.json', hidden: true});
            document.body.append(link); link.click(); link.remove(); setTimeout(() => URL.revokeObjectURL(blob), 1000);
        } catch (error) { showError(error?.message || 'The export failed.'); }
    });

    load();
    return () => controller?.abort();
}, {root: '.oghma-dynamic-rules-page'});
