/** AI Quest Manager: write, generate, save and explicitly activate dialogue-intent quests for the current playthrough. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const section = document.querySelector('[data-quest-authoring]');
    const body = section?.querySelector('[data-quest-authoring-body]');
    const aside = section?.querySelector('[data-quest-aside]');
    const apiBase = section?.closest('[data-api-base]')?.dataset.apiBase;
    if (!section || !body || apiBase === undefined) return;

    /* Version 1 authoring routes and field limits. Progress is a read: it asks the game, and changes nothing. */
    const PATHS = {load: '/quest-authoring', progress: '/quest-authoring/progress', generate: '/quest-authoring/generate', draft: '/quest-authoring/draft', activate: '/quest-authoring/activate'};
    const PROGRESS_ERRORS = {
        stale_load: 'The game saved or loaded during the read. Check again.',
        active_limit_exceeded: 'More quests are active than this read allows, so none is shown.',
        forbidden: 'This browser is not allowed to read quest progress.',
    };
    const REQUEST_HEADER = 'quest-authoring';
    const LIMITS = {steps: 8, npcs: 8, cast: 8, topics: 8, topicName: 80, topicInfo: 500, title: 120, briefing: 2000, objective: 300, intent: 300, prompt: 2000, stepId: 40, bytes: 32768};
    const STEP_ID = /^[a-z0-9]+(?:[-_][a-z0-9]+)*$/;
    const ERRORS = {
        no_playthrough: 'There is no active playthrough. Load a save in the game first.',
        creation_disabled: 'AI drafting is off in Global Connectors.',
        no_connector: 'Choose a Quest Creation connector in Global Connectors.',
        inactive_playthrough: 'The active playthrough changed. Reload before saving or activating a quest.',
        stale_load: 'The game saved or loaded during generation. Try again.',
        generation_settings_changed: 'The generation settings changed. Reload and try again.',
        generation_in_progress: 'A quest draft is already being generated.',
        invalid_prompt: 'Enter a quest idea of at most 2,000 characters.',
        unknown_character: 'One or more selected NPCs are no longer available.',
        active_revision_locked: 'The active revision is read-only.',
        not_latest_revision: 'A newer revision exists. Reload before activating.',
        draft_limit: 'This playthrough has reached its saved quest limit.',
        revision_limit: 'This quest has reached its saved revision limit.',
        active_limit: 'This playthrough has reached its active quest limit.',
        unknown_quest: 'This quest is unavailable in the current playthrough.',
        generation_unavailable: 'Draft generation is not available right now.',
        invalid_origin: 'This request must be sent from this page.',
        draft_request_conflict: 'This draft request was already used with different fields. Reload to see the saved quest.',
        invalid_generated_definition: 'The model returned an invalid quest. Try again or write the draft by hand.',
        invalid_definition: 'The server rejected the quest. Check the fields and try again.',
        stale_revision: 'This quest changed since you opened it. Your edits are kept here; reload to see the newer revision before saving again.',
        not_found: 'That quest or revision no longer exists. Your edits are kept here.',
        unsaved: 'Save the draft before activating it.',
    };
    const emptyStep = id => ({id, objective: '', character_id: '', intent: '', assets: []});
    /* One line per step asset (an NPC, item or letter the game places when the step begins); the editor keeps assets as they came and can only remove them. */
    const assetText = asset => {
        const where = asset?.delivery === 'place' ? 'placed nearby' : 'given to the player';
        if (asset?.kind === 'npc') return `NPC “${asset.name}” (${asset.template}) appears near the player`;
        if (asset?.kind === 'letter') return `Letter “${asset.title}”, ${where}`;
        return `${asset?.count ?? 1} × ${asset?.name ? `“${asset.name}” (${asset.item})` : asset?.item}, ${where}`;
    };
    const fromDefinition = definition => {
        const source = definition && typeof definition === 'object' ? definition : {};
        const steps = Array.isArray(source.steps) ? source.steps.slice(0, LIMITS.steps) : [];
        return {
            title: String(source.title ?? ''), briefing: String(source.briefing ?? ''),
            cast: Array.isArray(source.cast) ? source.cast.slice(0, LIMITS.cast).map(String) : [],
            topics: Array.isArray(source.topics) ? source.topics.slice(0, LIMITS.topics).map(topic => ({
                name: String(topic?.name ?? ''), character_id: topic?.character_id == null ? '' : String(topic.character_id), info: String(topic?.info ?? ''),
            })) : [],
            steps: steps.map((step, index) => ({
                id: String(step?.id ?? `step-${index + 1}`), objective: String(step?.objective ?? ''),
                character_id: step?.trigger?.character_id == null ? '' : String(step.trigger.character_id),
                intent: String(step?.trigger?.intent ?? ''),
                assets: Array.isArray(step?.assets) ? step.assets : [],
            })),
        };
    };
    /* An empty cast or topic list is left out, so a quest saved without one keeps its earlier shape; the server stores the cast sorted and topics in order. */
    const toDefinition = model => ({
        version: 1, title: model.title.trim(), briefing: model.briefing.trim(),
        steps: model.steps.map(step => ({
            id: step.id.trim(), objective: step.objective.trim(),
            trigger: {type: 'dialogue_intent', character_id: Number(step.character_id), intent: step.intent.trim()},
            ...(step.assets.length ? {assets: step.assets} : {}),
        })),
        ...(model.cast.length ? {cast: model.cast.map(Number).sort((a, b) => a - b)} : {}),
        ...(model.topics.length ? {topics: model.topics.map(topic => ({name: topic.name.trim(), character_id: Number(topic.character_id), info: topic.info.trim()}))} : {}),
    });
    const emptyModel = () => ({title: '', briefing: '', cast: [], topics: [], steps: [emptyStep('step-1')]});
    const draftFromItem = item => item && typeof item === 'object' && item.quest_id != null ? {
        quest_id: item.quest_id, revision: item.revision ?? null, active: item.active === true, definition: item.definition,
    } : null;

    /* State. `saved` is the serialized definition last confirmed by the server for the open quest; edits never overwrite it. */
    const state = {
        loaded: null, characters: [], drafts: [], model: emptyModel(),
        current: {quest_id: null, revision: null, active: false}, saved: null, busy: false, generateIds: new Set(),
    };
    state.saved = JSON.stringify(toDefinition(state.model));
    const controller = new AbortController();
    window.addEventListener('pagehide', event => { if (!event.persisted) controller.abort(); });
    window.addEventListener('beforeunload', event => { if (isDirty()) { event.preventDefault(); event.returnValue = ''; } });

    const el = (tag, attributes = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attributes)) {
            if (value === false || value == null) continue;
            if (key === 'text') node.textContent = value;
            else if (key.startsWith('on')) node.addEventListener(key.slice(2), value);
            else if (key in node && typeof value !== 'string') node[key] = value;
            else node.setAttribute(key, value === true ? '' : value);
        }
        node.append(...children.flat().filter(child => child != null && child !== false));
        return node;
    };
    let uid = 0;
    const nextId = prefix => `qa-${prefix}-${++uid}`;
    const isDirty = () => JSON.stringify(toDefinition(state.model)) !== state.saved;
    const characterName = id => state.characters.find(character => String(character.character_id) === String(id))?.name;

    const request = async (path, payload) => {
        const options = {signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}};
        if (payload !== undefined) {
            options.method = 'POST';
            options.headers['Content-Type'] = 'application/json';
            options.headers['X-Chim-Request'] = REQUEST_HEADER;
            options.body = JSON.stringify(payload);
        }
        let response;
        try { response = await fetch(apiBase + path, options); }
        catch (error) {
            if (controller.signal.aborted) throw error;
            throw new Error('The server could not be reached. Your edits are kept here; try again.');
        }
        const data = await response.json().catch(() => null);
        if (response.ok && data === null) throw new Error('The server sent an unreadable answer. Your edits are kept here; try again.');
        if (!response.ok) {
            const code = data && typeof data.error === 'string' ? data.error : '';
            const message = ERRORS[code] || (code && !/^[a-z_]+$/.test(code) ? code : '') || `Request failed (HTTP ${response.status}).`;
            const failure = new Error(message);
            failure.code = code;
            failure.details = Array.isArray(data?.errors) ? data.errors.map(String) : [];
            throw failure;
        }
        return data;
    };

    /* Feedback regions persist across re-renders so screen readers keep announcing them. */
    const statusLine = el('p', {role: 'status', 'aria-live': 'polite', class: 'muted'});
    const alertBox = el('div', {role: 'alert', tabindex: '-1'});
    const say = (message, kind = 'status', details = []) => {
        alertBox.replaceChildren();
        alertBox.className = '';
        statusLine.textContent = '';
        if (kind === 'status') { statusLine.textContent = message; return; }
        alertBox.className = kind === 'success' ? 'success' : 'error';
        alertBox.append(el('p', {text: message}));
        if (details.length) alertBox.append(el('ul', {}, details.map(detail => el('li', {text: detail}))));
    };

    /* Validation returns field-keyed messages; the summary links focus the offending control. */
    const validate = () => {
        const errors = [];
        const model = state.model;
        if (!model.title.trim()) errors.push({field: 'title', message: 'Enter a quest title.'});
        else if (model.title.trim().length > LIMITS.title) errors.push({field: 'title', message: `Keep the title under ${LIMITS.title} characters.`});
        if (!model.briefing.trim()) errors.push({field: 'briefing', message: 'Enter a briefing.'});
        else if (model.briefing.trim().length > LIMITS.briefing) errors.push({field: 'briefing', message: `Keep the briefing under ${LIMITS.briefing} characters.`});
        if (model.steps.length < 1) errors.push({field: 'add-step', message: 'Add at least one step.'});
        const seen = new Set();
        if (model.cast.length > LIMITS.cast || model.cast.some(id => !/^[1-9][0-9]*$/.test(id))) errors.push({field: 'cast-add', message: `Cast at most ${LIMITS.cast} registered NPCs.`});
        if (model.topics.length > LIMITS.topics) errors.push({field: 'topic-add', message: `Keep at most ${LIMITS.topics} topics.`});
        model.topics.forEach((topic, index) => {
            const n = index + 1, name = topic.name.trim();
            if (!name) errors.push({field: `topic-${index}-name`, message: `Topic ${n}: enter the topic name.`});
            else if (name.length > LIMITS.topicName) errors.push({field: `topic-${index}-name`, message: `Topic ${n}: keep the name under ${LIMITS.topicName} characters.`});
            if (!model.cast.includes(topic.character_id)) errors.push({field: `topic-${index}-npc`, message: `Topic ${n}: choose the cast NPC who gives it.`});
            if (!topic.info.trim()) errors.push({field: `topic-${index}-info`, message: `Topic ${n}: enter what the NPC knows.`});
            else if (topic.info.trim().length > LIMITS.topicInfo) errors.push({field: `topic-${index}-info`, message: `Topic ${n}: keep the info under ${LIMITS.topicInfo} characters.`});
        });
        model.steps.forEach((step, index) => {
            const n = index + 1, id = step.id.trim();
            if (!STEP_ID.test(id) || id.length > LIMITS.stepId) errors.push({field: `step-${index}-id`, message: `Step ${n}: use a short ID of lowercase letters, numbers, - or _ (for example find-the-ring).`});
            else if (seen.has(id)) errors.push({field: `step-${index}-id`, message: `Step ${n}: the ID "${id}" is already used by an earlier step.`});
            seen.add(id);
            if (!step.objective.trim()) errors.push({field: `step-${index}-objective`, message: `Step ${n}: enter the objective.`});
            if (!/^[1-9][0-9]*$/.test(step.character_id)) errors.push({field: `step-${index}-npc`, message: `Step ${n}: choose the NPC.`});
            if (!step.intent.trim()) errors.push({field: `step-${index}-intent`, message: `Step ${n}: describe what the player must say or ask.`});
        });
        /* The server stores at most 32 KiB of the definition as JSON (toDefinition's shape, so an older draft keeps its size); long non-English text reaches it sooner. */
        if (!errors.length && new TextEncoder().encode(JSON.stringify(toDefinition(model))).length > LIMITS.bytes) {
            errors.push({field: model.topics.length ? 'topic-add' : 'briefing', message: 'This quest is too long to save. Shorten the briefing, steps or topic info.'});
        }
        return errors;
    };
    let fieldErrors = new Map();
    const showValidation = errors => {
        fieldErrors = new Map(errors.map(error => [error.field, error.message]));
        renderEditor();
        alertBox.replaceChildren();
        alertBox.className = 'error';
        alertBox.append(el('p', {text: errors.length === 1 ? 'Fix 1 problem before continuing:' : `Fix ${errors.length} problems before continuing:`}),
            el('ul', {}, errors.map(error => el('li', {}, el('a', {href: `#${fieldIds[error.field] || ''}`, text: error.message, onclick: event => {
                event.preventDefault();
                document.getElementById(fieldIds[error.field])?.focus();
            }})))));
        alertBox.focus();
    };
    let fieldIds = {};

    /* Field builder: label, control, hint and inline error wired with aria-describedby. */
    const field = (key, label, control, hint) => {
        const id = nextId(key), hintId = hint ? `${id}-hint` : null, errorText = fieldErrors.get(key), errorId = errorText ? `${id}-error` : null;
        fieldIds[key] = id;
        control.id = id;
        const describedBy = [hintId, errorId].filter(Boolean).join(' ');
        if (describedBy) control.setAttribute('aria-describedby', describedBy);
        if (errorText) control.setAttribute('aria-invalid', 'true');
        return el('label', {for: id}, label,
            hint ? el('small', {id: hintId, class: 'muted', text: ` ${hint}`}) : null,
            control,
            errorText ? el('span', {id: errorId, class: 'error-text', text: errorText}) : null);
    };
    const bindText = (control, apply) => {
        control.addEventListener('input', () => { apply(control.value); updateStatus(); });
        return control;
    };

    /* Rendering. Static chrome renders once; the editor re-renders on structural changes (add/remove/move/load). */
    const statusBadge = el('span', {class: 'badge'});
    const statusDetail = el('span');
    const editorMount = el('div');
    const saveButton = el('button', {type: 'submit', class: 'btn-save', text: 'Save Draft'});
    const activateButton = el('button', {type: 'button', class: 'secondary', text: 'Activate', 'aria-describedby': 'qa-activate-help'});
    const activateHelp = el('p', {id: 'qa-activate-help', class: 'muted'});
    const discardButton = el('button', {type: 'button', class: 'secondary', text: 'Discard changes'});
    const savedList = el('ul', {class: 'quest-saved', 'aria-label': 'Saved quests'});
    const newButton = el('button', {type: 'button', class: 'secondary', text: 'New quest'});
    const progressButton = el('button', {type: 'button', class: 'secondary', text: 'Check progress'});
    const progressStatus = el('p', {role: 'status', class: 'muted', text: 'Not checked yet.'});
    const progressList = el('ul', {class: 'quest-progress-list', 'aria-label': 'Active quest progress'});

    const updateStatus = () => {
        const dirty = isDirty(), {quest_id, revision, active} = state.current;
        let badge, detail;
        if (quest_id == null) { badge = 'New quest'; detail = dirty ? 'Not saved yet.' : 'Nothing written yet.'; }
        else if (dirty) { badge = `Revision ${revision ?? '?'} · unsaved changes`; detail = 'Save draft to keep these edits. Activation uses the last saved revision only.'; }
        else if (active) { badge = `Active · revision ${revision ?? '?'}`; detail = 'This revision is available to CHIM in the current playthrough.'; }
        else { badge = `Saved draft · revision ${revision ?? '?'}`; detail = 'Saved, not active. CHIM does not use it until you activate it.'; }
        statusBadge.textContent = badge;
        statusDetail.textContent = ` ${detail}`;
        const blocked = state.busy || !state.loaded?.playthrough_id;
        saveButton.disabled = blocked || active || (!dirty && quest_id != null);
        discardButton.disabled = state.busy || !dirty;
        activateButton.disabled = blocked || dirty || quest_id == null || revision == null || active;
        activateHelp.textContent = quest_id == null || revision == null ? ''
            : dirty ? 'You have unsaved edits. Save draft first so the activated revision matches what you see.'
            : active ? 'This revision is already active in the current playthrough.'
            : `Activate makes revision ${revision} available to CHIM in the current playthrough. The active revision is read-only.`;
        for (const control of [newButton, ...savedList.querySelectorAll('button')]) control.disabled = state.busy;
    };

    const draftKey = draft => `${draft.quest_id}:${draft.revision ?? ''}`;
    /* The donor's Saved Quests column: one card per quest, the open one marked current. Opening asks before discarding edits. */
    const renderDraftOptions = () => {
        const items = state.drafts.map(draft => {
            const title = fromDefinition(draft.definition).title || `Quest ${draft.quest_id}`;
            const current = state.current.quest_id != null && draftKey(draft) === draftKey(state.current);
            return el('li', {}, el('button', {
                type: 'button', class: 'quest-card', 'aria-current': current ? 'true' : null, disabled: state.busy,
                'aria-label': `${title}, revision ${draft.revision ?? '?'}, ${draft.active ? 'active' : 'saved draft'}${current ? ', open' : ''}`,
                onclick: () => openSaved(draft),
            }, el('strong', {text: title}), el('small', {text: `ID ${String(draft.quest_id).slice(0, 8)}… · revision ${draft.revision ?? '?'}`}),
            el('span', {class: draft.active ? 'badge quest-badge-active' : 'badge', text: draft.active ? 'Active' : 'Saved draft'})));
        });
        savedList.replaceChildren(...(items.length ? items : [el('li', {class: 'muted', text: 'No saved quests yet.'})]));
    };
    const openSaved = draft => {
        if (state.busy || !confirmDiscard()) return;
        openQuest(draft, `Opened revision ${draft.revision ?? '?'}.`);
        /* An active revision renders read-only, so its disabled title cannot take focus: keep it on the rebuilt current card instead. */
        const title = document.getElementById(fieldIds.title);
        (title && !title.disabled ? title : savedList.querySelector('.quest-card[aria-current]'))?.focus();
    };

    /* Quest progress: one game read for every activated quest of the current load. A quest the game could not answer for is unavailable, not complete. */
    const progressRow = quest => {
        const title = typeof quest.title === 'string' && quest.title.trim() ? quest.title.trim() : `Quest ${String(quest.quest_id).slice(0, 8)}…`;
        let detail;
        if (quest.status === 'current' && typeof quest.current_objective === 'string') detail = `Current objective: ${quest.current_objective}`;
        else if (quest.status === 'complete') detail = 'Complete: every step is done.';
        else detail = 'Progress unavailable. The game did not report this quest; it may not be running in the loaded save.';
        return el('li', {class: `quest-progress-${quest.status === 'current' || quest.status === 'complete' ? quest.status : 'unavailable'}`},
            el('strong', {text: title}), el('small', {text: ` · revision ${Number.isInteger(quest.revision) ? quest.revision : '?'}`}), el('br'), el('span', {text: detail}));
    };
    const checkProgress = async () => {
        if (progressButton.getAttribute('aria-busy') === 'true') return;
        progressButton.setAttribute('aria-busy', 'true');
        progressButton.disabled = true;
        progressList.replaceChildren();
        progressStatus.className = 'muted';
        progressStatus.textContent = 'Asking the game…';
        try {
            const data = await request(PATHS.progress);
            if (!data || !Array.isArray(data.quests)) throw new Error('The server sent an unreadable answer.');
            if (data.playthrough_id !== state.loaded?.playthrough_id) {
                throw new Error(data.playthrough_id == null ? 'No playthrough is active now. Reload this page.' : 'The active playthrough changed. Reload this page.');
            }
            progressList.replaceChildren(...data.quests.filter(quest => quest && typeof quest === 'object').map(progressRow));
            const checked = new Date().toLocaleTimeString();
            progressStatus.textContent = data.quests.length ? `Checked at ${checked}.` : `No quest is active in this playthrough (checked at ${checked}).`;
        } catch (error) {
            if (controller.signal.aborted) return;
            progressStatus.className = 'error';
            progressStatus.textContent = PROGRESS_ERRORS[error.code] || error.message;
        } finally {
            progressButton.removeAttribute('aria-busy');
            progressButton.disabled = false;
        }
    };
    progressButton.addEventListener('click', checkProgress);
    const renderAside = loaded => {
        if (!aside) return;
        if (!loaded) { aside.replaceChildren(); return; }
        aside.replaceChildren(
            el('section', {class: 'quest-aside-panel', 'aria-labelledby': 'qa-saved-title'},
                el('header', {}, el('h2', {id: 'qa-saved-title', text: 'Saved quests'}), newButton), savedList),
            el('section', {class: 'quest-aside-panel', 'aria-labelledby': 'qa-progress-title'},
                el('header', {}, el('h2', {id: 'qa-progress-title', text: 'Quest progress'}), progressButton), progressStatus, progressList));
    };

    const npcSelect = value => {
        const select = el('select', {required: true});
        select.append(el('option', {value: '', text: 'Choose an NPC…'}));
        for (const character of state.characters) select.append(el('option', {value: String(character.character_id), text: character.name || `NPC #${character.character_id}`}));
        if (value && !characterName(value)) select.append(el('option', {value, text: `Unknown NPC #${value}`}));
        select.value = value;
        return select;
    };

    const renderEditor = (focusKey = null) => {
        fieldIds = {};
        const model = state.model;
        const title = bindText(el('input', {type: 'text', required: true, maxlength: String(LIMITS.title), autocomplete: 'off', value: model.title}), value => { model.title = value; });
        const briefing = bindText(el('textarea', {required: true, maxlength: String(LIMITS.briefing), rows: '3', class: 'prose'}), value => { model.briefing = value; });
        briefing.value = model.briefing;
        const stepsList = el('ol', {'aria-label': 'Quest steps'});
        model.steps.forEach((step, index) => {
            const n = index + 1;
            const id = bindText(el('input', {type: 'text', required: true, maxlength: String(LIMITS.stepId), autocomplete: 'off', spellcheck: 'false', value: step.id}), value => { step.id = value; });
            const objective = bindText(el('input', {type: 'text', required: true, maxlength: String(LIMITS.objective), autocomplete: 'off', value: step.objective}), value => { step.objective = value; });
            const npc = npcSelect(step.character_id);
            npc.addEventListener('change', () => { step.character_id = npc.value; updateStatus(); });
            const intent = bindText(el('input', {type: 'text', required: true, maxlength: String(LIMITS.intent), autocomplete: 'off', value: step.intent}), value => { step.intent = value; });
            const legendId = nextId('legend');
            stepsList.append(el('li', {}, el('fieldset', {'aria-labelledby': legendId},
                el('legend', {id: legendId, text: `Step ${n} of ${model.steps.length}`}),
                field(`step-${index}-id`, 'Step ID', id, 'Lowercase letters, numbers, - or _.'),
                field(`step-${index}-objective`, 'Objective', objective, 'Shown to the player, e.g. “Ask Lydia about the barrow”.'),
                field(`step-${index}-npc`, 'NPC', npc, state.characters.length ? null : 'No NPCs are known in this playthrough yet.'),
                field(`step-${index}-intent`, 'Dialogue intent', intent, 'What the player must say to or ask this NPC to complete the step.'),
                step.assets.length ? el('div', {class: 'quest-assets'},
                    el('p', {class: 'muted', text: 'When this step begins:'}),
                    el('ul', {'aria-label': `Step ${n} assets`}, step.assets.map(asset => el('li', {text: assetText(asset)}))),
                    el('button', {type: 'button', class: 'secondary', text: 'Remove these', 'aria-label': `Remove the assets of step ${n}`, onclick: () => {
                        step.assets = [];
                        renderEditor(`step-${index}-intent`);
                        statusLine.textContent = `Step ${n} no longer places anything.`;
                    }})) : null,
                el('div', {class: 'toolbar', role: 'group', 'aria-label': `Step ${n} actions`},
                    el('button', {type: 'button', class: 'secondary', text: 'Move up', disabled: index === 0, 'aria-label': `Move step ${n} up`, onclick: () => moveStep(index, -1)}),
                    el('button', {type: 'button', class: 'secondary', text: 'Move down', disabled: index === model.steps.length - 1, 'aria-label': `Move step ${n} down`, onclick: () => moveStep(index, 1)}),
                    el('button', {type: 'button', class: 'danger', text: 'Remove', disabled: model.steps.length <= 1, 'aria-label': `Remove step ${n}`, onclick: () => removeStep(index)})))));
        });
        const addStep = el('button', {type: 'button', class: 'secondary', text: `Add step (${model.steps.length} of ${LIMITS.steps})`, disabled: model.steps.length >= LIMITS.steps, onclick: () => {
            const used = new Set(model.steps.map(step => step.id.trim()));
            let n = model.steps.length + 1;
            while (used.has(`step-${n}`)) n++;
            model.steps.push(emptyStep(`step-${n}`));
            renderEditor(`step-${model.steps.length - 1}-objective`);
            statusLine.textContent = `Step ${model.steps.length} added.`;
        }});
        fieldIds['add-step'] = addStep.id = nextId('add-step');
        editorMount.replaceChildren(
            field('title', 'Title', title),
            field('briefing', 'Briefing', briefing, 'A short summary of the quest for the player and for CHIM.'),
            renderCast(),
            renderTopics(),
            el('h3', {text: 'Steps'}),
            el('p', {class: 'muted', text: `Steps run in order. A quest has 1 to ${LIMITS.steps} steps.`}),
            stepsList,
            el('div', {class: 'toolbar'}, addStep));
        if (state.current.active) {
            for (const control of editorMount.querySelectorAll('input, textarea, select, button')) control.disabled = true;
        }
        updateStatus();
        if (focusKey) document.getElementById(fieldIds[focusKey])?.focus();
    };

    /* Current Quest cast: only NPCs added here, by registered ID, get the title and briefing. A step's NPC or a generator choice is never added. */
    const renderCast = () => {
        const cast = state.model.cast;
        const label = id => characterName(id) || `Unknown NPC #${id}`;
        const legendId = nextId('cast-legend');
        const list = el('ul', {class: 'quest-saved', 'aria-label': 'Cast NPCs'}, cast.length
            ? cast.map((id, index) => el('li', {}, el('div', {class: 'toolbar'}, el('span', {text: label(id)}), givesText(id),
                el('button', {type: 'button', class: 'danger', text: 'Remove', 'aria-label': `Remove ${label(id)} from the cast`, onclick: () => removeCast(index)}))))
            : [el('li', {class: 'muted', text: 'No NPCs cast yet.'})]);
        const select = el('select', {});
        select.append(el('option', {value: '', text: 'Choose an NPC…'}));
        for (const character of state.characters) {
            if (!cast.includes(character.character_id)) select.append(el('option', {value: character.character_id, text: character.name || `NPC #${character.character_id}`}));
        }
        const full = cast.length >= LIMITS.cast;
        const add = el('button', {type: 'button', class: 'secondary', text: `Add To Cast (${cast.length}/${LIMITS.cast})`, disabled: full, onclick: () => {
            if (!select.value) { statusLine.textContent = 'Choose an NPC to add to the cast.'; select.focus(); return; }
            const name = label(select.value);
            cast.push(select.value);
            fieldErrors.delete('cast-add');
            renderEditor(cast.length >= LIMITS.cast ? null : 'cast-add');
            if (cast.length >= LIMITS.cast) editorMount.querySelector('.quest-cast li:last-child button')?.focus();
            statusLine.textContent = `${name} added to the cast.`;
        }});
        select.disabled = full || !state.characters.length;
        return el('fieldset', {class: 'quest-cast', 'aria-labelledby': legendId},
            el('legend', {id: legendId, text: 'Current Quest Cast'}),
            el('p', {class: 'muted', text: `While this quest is active and not complete, each NPC listed here gets the quest's title and briefing when the player talks to them directly. Steps do not add their NPC here. At most ${LIMITS.cast}.`}),
            list,
            el('div', {class: 'toolbar'}, field('cast-add', 'NPC to cast', select, state.characters.length ? null : 'No NPCs are known in this playthrough yet.'), add));
    };
    const topicsGivenBy = id => state.model.topics.map((topic, index) => ({topic, index})).filter(({topic}) => topic.character_id === id);
    const givesText = id => {
        const count = topicsGivenBy(id).length;
        return count ? el('small', {class: 'muted', text: count === 1 ? 'gives 1 topic' : `gives ${count} topics`}) : null;
    };
    const removeCast = index => {
        const cast = state.model.cast;
        const removed = characterName(cast[index]) || `Unknown NPC #${cast[index]}`;
        /* A topic's giver must stay in the cast: say which topics use this NPC and move focus to the first one's giver. */
        const used = topicsGivenBy(cast[index]);
        if (used.length) {
            const names = used.map(({topic, index: at}) => topic.name.trim() ? `“${topic.name.trim()}”` : `topic ${at + 1}`).join(', ');
            say(`${removed} stays in the cast because ${used.length === 1 ? 'a topic names them' : `${used.length} topics name them`} as giver (${names}). Choose another giver or remove ${used.length === 1 ? 'that topic' : 'those topics'} first.`, 'error');
            document.getElementById(fieldIds[`topic-${used[0].index}-npc`])?.focus();
            return;
        }
        cast.splice(index, 1);
        renderEditor();
        const buttons = editorMount.querySelectorAll('.quest-cast li button');
        (buttons[Math.min(index, buttons.length - 1)] || document.getElementById(fieldIds['cast-add']))?.focus();
        statusLine.textContent = `${removed} removed from the cast.`;
    };

    /* Quest Topics: what one cast NPC knows, as the donor's topics with one giver and info. Only the giver gets it, apart from the briefing. */
    const renderTopics = () => {
        const {cast, topics} = state.model;
        const legendId = nextId('topics-legend');
        const giverSelect = value => {
            const select = el('select', {required: true});
            select.append(el('option', {value: '', text: cast.length ? 'Choose a cast NPC…' : 'Add an NPC to the cast first'}));
            for (const id of cast) select.append(el('option', {value: id, text: characterName(id) || `Unknown NPC #${id}`}));
            if (value && !cast.includes(value)) select.append(el('option', {value, text: `Not in the cast: ${characterName(value) || `NPC #${value}`}`}));
            select.value = value;
            return select;
        };
        const list = el('ul', {class: 'quest-saved', 'aria-label': 'Quest topics'}, topics.map((topic, index) => {
            const n = index + 1;
            const name = bindText(el('input', {type: 'text', required: true, maxlength: String(LIMITS.topicName), autocomplete: 'off', value: topic.name}), value => { topic.name = value; });
            const giver = giverSelect(topic.character_id);
            giver.addEventListener('change', () => { topic.character_id = giver.value; renderEditor(`topic-${index}-npc`); });
            const info = bindText(el('textarea', {required: true, maxlength: String(LIMITS.topicInfo), rows: '2', class: 'prose'}), value => { topic.info = value; });
            info.value = topic.info;
            const topicLegend = nextId('topic-legend');
            return el('li', {}, el('fieldset', {'aria-labelledby': topicLegend},
                el('legend', {id: topicLegend, text: `Topic ${n} of ${topics.length}`}),
                field(`topic-${index}-name`, 'Topic name', name, 'For example “The stolen ring”.'),
                field(`topic-${index}-npc`, 'Given by', giver),
                field(`topic-${index}-info`, 'What they know', info, `At most ${LIMITS.topicInfo} characters.`),
                el('div', {class: 'toolbar'}, el('button', {type: 'button', class: 'danger', text: 'Remove', 'aria-label': `Remove topic ${n}`, onclick: () => removeTopic(index)}))));
        }));
        const add = el('button', {type: 'button', class: 'secondary', text: `Add topic (${topics.length} of ${LIMITS.topics})`,
            disabled: topics.length >= LIMITS.topics || !cast.length, onclick: () => {
                topics.push({name: '', character_id: '', info: ''});
                fieldErrors.delete('topic-add');
                renderEditor(`topic-${topics.length - 1}-name`);
                statusLine.textContent = `Topic ${topics.length} added.`;
            }});
        fieldIds['topic-add'] = add.id = nextId('topic-add');
        const hintId = `${add.id}-hint`, errorText = fieldErrors.get('topic-add');
        add.setAttribute('aria-describedby', errorText ? `${hintId} ${add.id}-error` : hintId);
        return el('fieldset', {class: 'quest-topics', 'aria-labelledby': legendId},
            el('legend', {id: legendId, text: 'Quest topics'}),
            el('p', {class: 'muted', id: hintId, text: cast.length
                ? `Optional. While this quest is active and not complete, only the cast NPC who gives a topic knows it, when the player talks to them directly. At most ${LIMITS.topics}.`
                : 'Optional. Each topic is given by one NPC of the Current Quest cast; add an NPC to the cast first.'}),
            topics.length ? list : null,
            el('div', {class: 'toolbar'}, add),
            errorText ? el('span', {id: `${add.id}-error`, class: 'error-text', text: errorText}) : null);
    };
    const removeTopic = index => {
        state.model.topics.splice(index, 1);
        fieldErrors = new Map();
        const left = state.model.topics.length;
        renderEditor(left ? `topic-${Math.min(index, left - 1)}-name` : 'topic-add');
        statusLine.textContent = `Topic ${index + 1} removed.`;
    };

    const moveStep = (index, delta) => {
        const steps = state.model.steps, target = index + delta;
        if (target < 0 || target >= steps.length) return;
        [steps[index], steps[target]] = [steps[target], steps[index]];
        fieldErrors = new Map();
        renderEditor();
        const buttons = editorMount.querySelectorAll('ol > li')[target]?.querySelectorAll('.toolbar button');
        const keep = buttons?.[delta < 0 ? 0 : 1];
        (keep && !keep.disabled ? keep : buttons?.[delta < 0 ? 1 : 0])?.focus();
        statusLine.textContent = `Step moved to position ${target + 1}.`;
    };
    const removeStep = index => {
        if (state.model.steps.length <= 1) return;
        state.model.steps.splice(index, 1);
        fieldErrors = new Map();
        const focusIndex = Math.min(index, state.model.steps.length - 1);
        renderEditor(`step-${focusIndex}-id`);
        statusLine.textContent = `Step ${index + 1} removed.`;
    };

    const openQuest = (draft, message) => {
        state.createRequestId = null;
        state.model = draft ? fromDefinition(draft.definition) : emptyModel();
        if (!state.model.steps.length) state.model.steps.push(emptyStep('step-1'));
        state.current = draft ? {quest_id: draft.quest_id, revision: draft.revision, active: draft.active} : {quest_id: null, revision: null, active: false};
        state.saved = draft ? JSON.stringify(toDefinition(fromDefinition(draft.definition))) : JSON.stringify(toDefinition(state.model));
        fieldErrors = new Map();
        renderDraftOptions();
        renderEditor();
        if (message) say(message);
    };
    const confirmDiscard = () => !isDirty() || window.confirm('Discard your unsaved edits to this quest?');

    const upsertDraft = draft => {
        const index = state.drafts.findIndex(other => other.quest_id === draft.quest_id);
        if (index >= 0) state.drafts[index] = draft; else state.drafts.unshift(draft);
    };

    const withBusy = async (button, busyText, work) => {
        const label = button.textContent;
        state.busy = true;
        button.textContent = busyText;
        button.disabled = true;
        button.setAttribute('aria-busy', 'true');
        updateStatus();
        try { await work(); }
        catch (error) {
            if (controller.signal.aborted) return;
            say(error.message, 'error', error.details || []);
            alertBox.focus();
        } finally {
            state.busy = false;
            button.textContent = label;
            button.disabled = false;
            button.removeAttribute('aria-busy');
            updateStatus();
        }
    };

    const save = () => {
        const errors = validate();
        if (errors.length) { showValidation(errors); return; }
        if (fieldErrors.size) { fieldErrors = new Map(); renderEditor(); }
        const definition = toDefinition(state.model);
        const payload = {playthrough_id: state.loaded.playthrough_id, definition};
        if (state.current.quest_id == null) {
            state.createRequestId ??= crypto.randomUUID();
            payload.request_id = state.createRequestId;
        } else {
            payload.quest_id = state.current.quest_id;
            payload.revision = state.current.revision;
        }
        return withBusy(saveButton, 'Saving…', async () => {
            const draft = draftFromItem((await request(PATHS.draft, payload)).item);
            if (!draft) throw new Error('The server did not return the saved draft. Your edits are kept here; try again.');
            upsertDraft(draft);
            state.current = {quest_id: draft.quest_id, revision: draft.revision, active: draft.active};
            /* Track what was sent: unchanged edits stay "saved" even if the server normalizes the stored copy. */
            state.saved = JSON.stringify(definition);
            renderDraftOptions();
            say(`Draft saved as revision ${draft.revision ?? '?'}. It is not active until you choose Activate.`, 'success');
        });
    };

    const activate = () => {
        if (isDirty() || state.current.quest_id == null || state.current.revision == null) { say(ERRORS.unsaved, 'error'); alertBox.focus(); return; }
        const {quest_id, revision} = state.current;
        return withBusy(activateButton, 'Activating…', async () => {
            const draft = draftFromItem((await request(PATHS.activate, {playthrough_id: state.loaded.playthrough_id, quest_id, revision})).item);
            const result = draft || {...state.current, definition: JSON.parse(state.saved), active: true};
            result.active = draft ? draft.active : true;
            upsertDraft(result);
            state.current.active = result.active;
            renderDraftOptions();
            renderEditor();
            say(result.active ? `Revision ${result.revision ?? '?'} is active. CHIM can now use this quest in the current playthrough.` : 'The server did not mark this revision active.', result.active ? 'success' : 'error');
        });
    };

    const renderGenerator = () => {
        const prompt = el('textarea', {rows: '3', maxlength: String(LIMITS.prompt), class: 'prose'});
        const promptField = field('generate-prompt', 'Quest idea', prompt, 'Plain words, e.g. “A missing heirloom that leads to a rival’s house.”');
        const countId = nextId('npc-count');
        const count = el('p', {id: countId, class: 'muted', 'aria-live': 'polite'});
        const boxes = state.characters.map(character => {
            const box = el('input', {type: 'checkbox', value: String(character.character_id), 'aria-describedby': countId});
            box.addEventListener('change', () => {
                if (box.checked) state.generateIds.add(box.value); else state.generateIds.delete(box.value);
                syncBoxes();
            });
            return {box, label: el('label', {class: 'checkbox'}, box, character.name || `NPC #${character.character_id}`)};
        });
        const syncBoxes = () => {
            const full = state.generateIds.size >= LIMITS.npcs;
            for (const {box} of boxes) { box.checked = state.generateIds.has(box.value); box.disabled = state.busy || (full && !box.checked); }
            count.textContent = `${state.generateIds.size} of ${LIMITS.npcs} NPCs selected.${full ? ' Clear one to choose another.' : ''}`;
        };
        const generate = el('button', {type: 'button', class: 'primary', text: 'Generate draft'});
        generate.addEventListener('click', () => {
            if (!prompt.value.trim() || state.generateIds.size === 0) {
                say('Enter a quest idea and choose at least one NPC.', 'error');
                alertBox.focus();
                return;
            }
            if (!confirmDiscard()) return;
            const payload = {playthrough_id: state.loaded.playthrough_id, prompt: prompt.value.trim(), character_ids: [...state.generateIds].map(Number)};
            withBusy(generate, 'Generating…', async () => {
                const data = await request(PATHS.generate, payload);
                if (!data.definition || typeof data.definition !== 'object') throw new Error('The server did not return a draft.');
                state.model = fromDefinition(data.definition);
                if (!state.model.steps.length) state.model.steps.push(emptyStep('step-1'));
                state.createRequestId = null;
                state.current = {quest_id: null, revision: null, active: false};
                state.saved = null;
                fieldErrors = new Map();
                renderDraftOptions();
                renderEditor('title');
                say('Draft generated. Review and edit it below, then Save draft. Nothing is saved or active yet.', 'success');
            }).then(syncBoxes);
            syncBoxes();
        });
        syncBoxes();
        return el('details', {class: 'panel'},
            el('summary', {text: 'Generate a draft from an idea'}),
            el('p', {class: 'muted', text: `Describe the quest and choose one to ${LIMITS.npcs} NPCs. The generated draft replaces the editor contents and is not saved until you choose Save draft. NPCs chosen here are not added to the Current Quest cast.`}),
            promptField,
            state.characters.length ? el('fieldset', {}, el('legend', {text: 'NPCs to involve'}), count, boxes.map(item => item.label))
                : el('p', {class: 'muted', text: 'No NPCs are known in this playthrough yet.'}),
            el('div', {class: 'form-actions'}, generate));
    };

    const renderLoaded = data => {
        state.loaded = data;
        state.characters = (Array.isArray(data.characters) ? data.characters : [])
            .filter(character => character && /^[1-9][0-9]*$/.test(String(character.character_id)))
            .map(character => ({character_id: String(character.character_id), name: String(character.name ?? '')}));
        state.drafts = (Array.isArray(data.drafts) ? data.drafts : []).map(draftFromItem).filter(Boolean);
        if (data.playthrough_id == null || data.playthrough_id === '') {
            renderAside(false);
            // No save loaded yet is a normal waiting state, so it is a quiet status, not an error alert.
            body.replaceChildren(el('div', {class: 'muted', role: 'status'},
                el('p', {}, el('strong', {text: 'No active playthrough. '}), 'Quests belong to a playthrough, so nothing can be written, saved or activated yet.'),
                el('p', {text: 'Load a save in the game, then reload this page.'})),
                el('div', {class: 'toolbar'}, el('button', {type: 'button', class: 'secondary', text: 'Reload', onclick: load})));
            return;
        }
        const form = el('form', {novalidate: true, 'aria-labelledby': 'qa-editor-title'});
        form.addEventListener('submit', event => { event.preventDefault(); if (!state.busy) save(); });
        activateButton.onclick = () => { if (!state.busy) activate(); };
        discardButton.onclick = () => {
            if (!confirmDiscard()) return;
            const draft = state.drafts.find(other => state.current.quest_id != null && draftKey(other) === draftKey(state.current));
            openQuest(draft || null, 'Unsaved edits discarded.');
        };
        newButton.onclick = () => {
            if (state.busy || !confirmDiscard()) return;
            openQuest(null, 'Started a new quest.');
            document.getElementById(fieldIds.title)?.focus();
        };
        progressList.replaceChildren();
        progressStatus.className = 'muted';
        progressStatus.textContent = 'Not checked yet.';
        renderAside(true);
        // How quests work, and why there is no generator, sit under the editor title rather than above it.
        const notes = [el('p', {class: 'muted', text: 'Save a draft, then Activate it. Each step completes when its NPC hears the matching line; these are not Skyrim journal quests.'})];
        if (data.can_generate !== true) {
            const drafting = data.enabled ? 'Choose a Quest Creation connector in Global Connectors to generate drafts.' : 'AI drafting is off. You can still write quests.';
            notes.push(el('p', {class: 'muted', text: drafting}));
        }
        form.append(
            el('h2', {id: 'qa-editor-title', text: 'Quest Editor'}),
            ...notes,
            el('p', {}, statusBadge, statusDetail),
            el('div', {class: 'form-actions'}, saveButton, activateButton, discardButton),
            activateHelp,
            editorMount);
        if (data.can_generate === true) body.replaceChildren(renderGenerator(), alertBox, statusLine, form);
        else body.replaceChildren(alertBox, statusLine, form);
        const active = state.drafts.find(draft => draft.active);
        openQuest(active || null);
    };

    async function load() {
        if (!confirmDiscard()) return;
        renderAside(false);
        body.replaceChildren(el('p', {role: 'status', text: 'Loading quest authoring…'}));
        try { renderLoaded(await request(PATHS.load)); }
        catch (error) {
            if (controller.signal.aborted) return;
            body.replaceChildren(el('div', {class: 'error', role: 'alert'}, el('p', {text: `Quest authoring could not be loaded. ${error.message}`})),
                el('div', {class: 'toolbar'}, el('button', {type: 'button', class: 'secondary', text: 'Try again', onclick: load})));
        }
    }
    load();
})();
