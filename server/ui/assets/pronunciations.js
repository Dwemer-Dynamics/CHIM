/**
 * Runs the Pronunciations tab of Voice Management (pronunciations.twig), in the original page's order: the
 * introduction with the text preview strip, Add Custom Pronunciation, Custom Pronunciations, then Built-in
 * Pronunciations. The template draws the sections; this script fills the rows of the two grids.
 *
 * The two settings, tts.pronunciation.rules (custom entries) and tts.pronunciation.defaults (whether built-ins
 * apply), are drafts saved independently, each with its expected value; a refused or unknown write keeps the
 * draft and asks for a review of the saved value, with no automatic retry. Built-ins are edited, disabled and
 * restored through custom entries, as the dictionary applies them: a custom entry for a built-in term replaces
 * it, a disabled one keeps the term as written, and removing it restores the built-in (while built-ins apply).
 * A built-in row works as the original's: Edit opens its spoken version inline (Edit becomes Cancel, Apply
 * becomes Save; Escape cancels and returns to Edit), and Apply takes its Enabled box. Both change the same term
 * in the custom draft, starting a global override that keeps the other draft entries; nothing is saved until
 * Save Custom Pronunciations. The preview rewrites draft text only; audio with saved rules is heard through the
 * Preview voice strip (block at the end of this file) or the Voice Samples tab's Audition.
 *
 * Speaker scope (when the catalog reports "scoping"): a custom entry may carry npc_names, races and oghma_tags lists,
 * typed as comma-separated alternatives behind a Speakers disclosure. Blank lists add no restriction (all blank is
 * global), every filled list must match, and the same term may appear again for other speakers. Built-in rows pair only
 * with global entries; scoped ones are counted on the row. The Oghma tag filter shows only entries carrying that tag,
 * and the text preview can take an optional speaker. A blank list is omitted, as the server stores it; drafts are compared
 * with blank and omitted lists alike. A disabled scoped entry is inert (only a disabled global one suppresses a term).
 */
(() => {
    'use strict';
    const root = document.querySelector('#pronunciations');
    if (!root) return;
    const body = root.querySelector('[data-pron-body]');
    const escape = value => String(value ?? '').replace(/[&<>"']/g,c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const clone = value => JSON.parse(JSON.stringify(value));
    const keys = {rules:'tts.pronunciation.rules',defaults:'tts.pronunciation.defaults'};
    const saveLabels = {rules:'Save Custom Pronunciations',defaults:'Save Built-in Setting'};
    // Longest source and spoken texts, in characters (PronunciationDictionary::MAX_SOURCE_CHARACTERS and MAX_SPOKEN_CHARACTERS).
    const MAX_SOURCE = 120, MAX_SPOKEN = 240;
    const models = new Map();
    let catalog, disposed = false, loading = false, bound = false, previewSequence = 0, previewController;
    const $ = selector => root.querySelector(selector);
    const section = kind => root.querySelector('[data-setting="'+kind+'"]');
    // Open built-in editors (row index → the spoken text typed) and Enabled boxes changed but not yet applied (row index → checked).
    const editing = new Map(), checks = new Map();
    // Only a refusal the API states in readable JSON keeps its HTTP status; a lost connection or an unreadable answer, whatever its HTTP code, has none, so its outcome counts as unknown.
    const api = async (path,payload,method = 'POST',signal) => {
        let reply;
        try {
            reply = await fetch(root.dataset.apiBase+path,{cache:'no-store',signal,headers:{Accept:'application/json',...(payload ? {'Content-Type':'application/json'} : {})},...(payload ? {method,body:JSON.stringify(payload)} : {})});
        } catch (error) {
            if (error.name === 'AbortError') throw error;
            throw new Error('The server could not be reached.');
        }
        const value = await reply.json().catch(() => null);
        if (!reply.ok) {
            if (value && typeof value === 'object' && !Array.isArray(value) && typeof value.error === 'string' && value.error !== '') throw Object.assign(new Error(value.error),{status:reply.status});
            throw new Error('The server answered HTTP '+reply.status+'.');
        }
        if (!value || typeof value !== 'object') throw new Error('The server sent an answer this page cannot read.');
        return value;
    };
    // Speaker scope, as the donor's access columns: each field lists alternatives (commas in the input), a blank field adds no
    // restriction, every filled field must match, and an entry with all three blank is global. Labels, then the hints.
    const SCOPES = [
        {field:'npc_names',label:'NPC names',group:'NPC names',any:'Blank = any name',example:'Lydia, Aela the Huntress'},
        {field:'races',label:'Races',group:'Races',any:'Blank = any race, e.g. NordRace',example:'NordRace, DarkElfRace'},
        {field:'oghma_tags',label:'Oghma tags',group:'Oghma tags',any:'Blank = any tag',example:'companions, whiterun'},
    ];
    const SCOPE_FIELDS = SCOPES.map(scope => scope.field);
    const isStringList = value => Array.isArray(value) && value.every(item => typeof item === 'string');
    const validRules = value => Array.isArray(value) && value.length <= 256 && value.every(rule => rule && typeof rule === 'object' && !Array.isArray(rule) && Object.keys(rule).every(key => ['source','spoken','enabled',...SCOPE_FIELDS].includes(key)) && typeof rule.source === 'string' && typeof rule.spoken === 'string' && (!Object.hasOwn(rule,'enabled') || typeof rule.enabled === 'boolean') && SCOPE_FIELDS.every(field => !Object.hasOwn(rule,field) || isStringList(rule[field])));
    // A rule's scope lists, empty where the field is blank or absent.
    const scopeOf = rule => Object.fromEntries(SCOPE_FIELDS.map(field => [field,Array.isArray(rule?.[field]) ? rule[field] : []]));
    const isGlobal = rule => SCOPE_FIELDS.every(field => !Array.isArray(rule?.[field]) || rule[field].length === 0);
    // Comma input as the donor normalizes it: trimmed, blanks dropped, duplicates (case-insensitive) kept once; tags lowercase.
    const parseScope = (field,text) => {
        const seen = new Set(), list = [];
        for (const part of String(text).split(',')) {
            let value = part.trim();
            // Tags are folded as the server's strtolower folds them: ASCII letters only.
            if (field === 'oghma_tags') value = value.replace(/[A-Z]+/g,letters => letters.toLowerCase());
            const key = value.toLocaleLowerCase();
            if (value === '' || seen.has(key)) continue;
            seen.add(key); list.push(value);
        }
        return list;
    };
    const scopeText = list => list.join(', ');
    // The scope's identity: which speakers an entry is for, regardless of case or order.
    const scopeKey = rule => { const scope = scopeOf(rule); return SCOPE_FIELDS.map(field => scope[field].map(value => value.toLocaleLowerCase()).sort().join('\u0001')).join('\u0002'); };
    // Sets one scope field from its input in the stored shape: a field left blank is omitted, so the rule is global on it.
    const setScope = (rule,field,text) => { const list = parseScope(field,text); if (list.length) rule[field] = list; else delete rule[field]; };
    // The server refuses (never trims) scope beyond its limits: 32 values per field, 120 bytes per name or race, 64 per tag,
    // 512 bytes joined with ", ", and control characters. Returns what is wrong, or ''.
    const bytes = value => new TextEncoder().encode(value).length;
    const scopeProblem = rule => {
        for (const item of SCOPES) {
            const list = scopeOf(rule)[item.field], most = item.field === 'oghma_tags' ? 64 : 120, kind = item.field === 'oghma_tags' ? 'tag' : item.field === 'races' ? 'race' : 'name';
            if (list.length > 32) return item.label+': at most 32 values.';
            if (list.some(value => bytes(value) > most)) return item.label+': each '+kind+' is at most '+most+' bytes.';
            if (bytes(list.join(', ')) > 512) return item.label+': at most 512 bytes in all.';
            if (list.some(value => /[\u0000-\u001f\u007f]/.test(value))) return item.label+': control characters are not allowed.';
        }
        return '';
    };
    const validate = (kind,item) => {
        if (!item || item.key !== keys[kind] || !['global','default'].includes(item.source) || !(kind === 'rules' ? validRules(item.value) && validRules(item.default) : typeof item.value === 'boolean' && typeof item.default === 'boolean')) throw new Error('Saved pronunciation setting could not be verified.');
        return item;
    };
    const choice = item => ({present:item.source === 'global',value:clone(item.value)});
    const desired = model => ({present:model.present,value:clone(model.value)});
    // Drafts are compared in one form, so a blank scope field left out and one stored as [] count as the same rule;
    // what is sent and expected stays exactly as drafted and as the server answered.
    const canonical = value => Array.isArray(value) ? JSON.stringify(value.map(rule => [rule.source,rule.spoken,rule.enabled !== false,...SCOPE_FIELDS.map(field => scopeOf(rule)[field])])) : JSON.stringify(value);
    const changed = model => model.present !== model.expected.present || (model.present && canonical(model.value) !== canonical(model.expected.value));
    // Text typed in Add Custom Pronunciation but not yet added, and a built-in edit or Enabled box not yet applied, are unsaved work too.
    const addStaged = () => { const form = $('[data-add-form]'); return Boolean(form) && [form.elements.source,form.elements.spoken,...SCOPE_FIELDS.map(field => form.elements[field])].some(field => field && field.value.trim() !== ''); };
    const builtinStaged = () => checks.size > 0 || [...editing].some(([index,value]) => value !== shownSpoken(index));
    const dirty = () => models.size > 0 && (addStaged() || builtinStaged() || [...models.values()].some(model => model.pending || model.blocked || changed(model)));
    // A source's match key as PronunciationDictionary::keyParts() builds it: trimmed, words simply case-folded, and in the
    // separators runs of spaces as one and ’ as '. The built-ins are ASCII, so pairing a custom entry with one is exact
    // (toLowerCase() differs from simple case folding only for a few non-ASCII letters, such as ſ, folded here too).
    // Keys are memoized: the same few hundred sources are asked for on every edit.
    const termKeys = new Map();
    const termKey = value => {
        const text = String(value);
        let key = termKeys.get(text);
        if (key === undefined) {
            key = text.trim().replace(/\s+/g,' ').replace(/’/g,"'").toLowerCase().replace(/ſ/g,'s');
            if (termKeys.size > 4096) termKeys.clear();
            termKeys.set(text,key);
        }
        return key;
    };
    // Index of each term's first global entry in a rule list, built once per render instead of searched for each row.
    // Built-in rows pair only with global entries: a scoped entry for the same term is for some speakers, not a replacement.
    const indexRules = list => { const index = new Map(); list.forEach((rule,position) => { const key = termKey(rule.source); if (isGlobal(rule) && !index.has(key)) index.set(key,position); }); return index; };
    const enabledOf = rule => rule.enabled !== false;
    const builtinsApply = () => { const model = models.get('defaults'); return model.present ? model.value : model.item.default; };
    const customFor = (source,list = models.get('rules').value) => { const key = termKey(source); return list.findIndex(rule => isGlobal(rule) && termKey(rule.source) === key); };
    // A rule's identity in a list: its term and the speakers it is for. Two entries may share a term with different scopes.
    const ruleKey = rule => termKey(rule.source)+'\u0000'+scopeKey(rule);
    // Pairs draft entries with saved ones: same term and scope first, then a leftover of the same term (its scope was edited).
    const pairSaved = (draft,saved) => {
        const pairs = new Map(), free = new Map();
        saved.forEach(rule => { const key = ruleKey(rule); if (!free.has(key)) free.set(key,rule); });
        const unmatched = [];
        draft.forEach((rule,index) => { const key = ruleKey(rule); if (free.has(key)) { pairs.set(index,free.get(key)); free.delete(key); } else unmatched.push(index); });
        const byTerm = new Map();
        for (const rule of free.values()) { const term = termKey(rule.source); if (!byTerm.has(term)) byTerm.set(term,[]); byTerm.get(term).push(rule); }
        for (const index of unmatched) { const left = byTerm.get(termKey(draft[index].source)); if (left?.length) pairs.set(index,left.shift()); }
        return {pairs,removed:saved.length - pairs.size};
    };
    const sameRule = (a,b) => a.spoken === b.spoken && enabledOf(a) === enabledOf(b) && scopeKey(a) === scopeKey(b);
    // The donor's "Applies To" line: Global, or each filled field's alternatives, all of which must match.
    const scopeSummary = rule => {
        const scope = scopeOf(rule), groups = SCOPES.filter(item => scope[item.field].length);
        if (!groups.length) return '<span class="pron-badge">Global</span> <span class="pron-scope-text">Every NPC uses this entry.</span>';
        return '<span class="pron-scope-text">Speaker must match '+groups.map((item,position) => (position ? ' <strong>and</strong> ' : '')+`<span class="pron-scope-label">${item.group}:</span> `+scope[item.field].map(escape).join(' or ')).join('')+'.</span>';
    };
    // Whether the server stores speaker scope (the catalog says so); without it the page keeps every entry global.
    const scopingOn = () => Boolean(catalog?.scoping);
    // The custom entries that would apply with the drafts: the draft list, or the inherited default while inheriting.
    const effectiveRules = () => { const model = models.get('rules'); return model.present ? model.value : model.item.default; };
    // The custom entry that applies to a built-in row under the drafts, or null.
    const appliedEntry = index => { const applied = effectiveRules(), position = customFor(catalog.defaults[index].source,applied); return position < 0 ? null : applied[position]; };
    // A built-in row shows the spoken version that applies: its custom replacement, or the built-in's own.
    const shownSpoken = index => { const entry = appliedEntry(index); return entry && enabledOf(entry) ? entry.spoken : catalog.defaults[index].spoken; };
    // Whether a built-in term is left enabled (not disabled by a custom entry), the state its Enabled box shows.
    const termEnabled = index => { const entry = appliedEntry(index); return !entry || enabledOf(entry); };
    // Whether focus is still where a pending request left it: on its control, or dropped to the page when that control was disabled or removed.
    // Only then may the answer move focus; a user who went on to something else is left there.
    const focusRests = control => [control,document.body,null,document.querySelector('#main-content')].includes(document.activeElement);
    // Focuses a text field with the caret after its text, ready to edit.
    const focusEnd = input => { if (!input) return; input.focus(); input.setSelectionRange?.(input.value.length,input.value.length); };
    window.addEventListener('beforeunload',event => { if (dirty()) event.preventDefault(); });
    window.addEventListener('pagehide',event => { if (!event.persisted) { disposed = true; previewSequence++; previewController?.abort(); } });
    const invalidatePreview = () => {
        previewSequence++; previewController?.abort();
        const output = $('[data-preview-output]');
        $('[data-preview-status]').textContent = output.textContent === '' ? '' : 'Draft changed. Preview again to update the text.';
        output.textContent = '';
        $('[data-preview]').disabled = false;
    };
    // What the custom draft changes against the saved value: entries added, edited and removed.
    const draftSummary = () => {
        const model = models.get('rules'), {pairs,removed} = pairSaved(model.value,model.item.value);
        let added = 0, edited = 0;
        model.value.forEach((rule,index) => { const base = pairs.get(index); if (!base) added++; else if (!sameRule(base,rule)) edited++; });
        return {added,edited,removed};
    };
    // Marks each custom row: new or edited since the save, and whether it replaces or disables a built-in; redraws its scope line.
    const paintRowStates = () => {
        const model = models.get('rules'), {pairs} = pairSaved(model.value,model.item.value);
        const builtins = catalog.keySet;
        for (const row of root.querySelectorAll('[data-rule]')) {
            const index = Number(row.dataset.rule), rule = model.value[index], key = termKey(rule.source), base = pairs.get(index), notes = [];
            if (rule.source.trim() !== '' && !base) notes.push('New');
            else if (base && !sameRule(base,rule)) notes.push('Edited');
            if (builtins.has(key)) {
                if (isGlobal(rule)) notes.push(enabledOf(rule) ? 'Replaces built-in' : 'Disables built-in');
                else if (enabledOf(rule)) notes.push('Replaces built-in for these speakers');
            }
            const problem = scopeProblem(rule);
            if (problem) notes.unshift(problem);
            else if (!isGlobal(rule) && !enabledOf(rule)) notes.push('Off: a disabled scoped entry has no effect');
            const state = row.querySelector('[data-row-state]');
            state.textContent = notes.join(' · '); state.hidden = notes.length === 0;
            state.classList.toggle('is-problem',problem !== '');
            const summary = row.querySelector('[data-scope-summary]'), markup = scopeSummary(rule);
            if (summary && summary.dataset.markup !== markup) { summary.dataset.markup = markup; summary.innerHTML = markup; }
            row.classList.toggle('is-disabled',!enabledOf(rule));
            row.classList.toggle('is-scoped',!isGlobal(rule));
        }
    };
    // Hides the rules the filter does not match; the row being edited stays, so typing never removes the field in use.
    const filterRules = (focused = document.activeElement) => {
        const model = models.get('rules'), filter = $('[data-rule-filter]'), term = filter.value.toLocaleLowerCase();
        const tag = scopingOn() ? $('[data-tag-filter]').value : '';
        let visible = 0;
        for (const row of root.querySelectorAll('[data-rule]')) {
            const rule = model.value[Number(row.dataset.rule)], scope = scopeOf(rule);
            // The tag filter, as the donor's, shows only entries carrying that tag; the text filter also reads the scope fields.
            const tagged = tag === '' || scope.oghma_tags.includes(tag);
            const texts = [rule.source,rule.spoken,...SCOPE_FIELDS.flatMap(field => scope[field])];
            row.hidden = !row.contains(focused) && !(tagged && texts.some(value => value.toLocaleLowerCase().includes(term)));
            if (!row.hidden) visible++;
        }
        $('[data-clear-rules]').hidden = filter.value === '' && tag === '';
        // An unchanged count is left alone, so the live region is not announced again on every keystroke.
        const total = model.value.length, count = $('[data-rule-count]'), tagNote = tag === '' ? '' : ' tagged “'+tag+'”';
        const counted = term === '' && tag === '' ? total+' custom '+(total === 1 ? 'entry' : 'entries')+' in the draft.' : visible+' of '+total+' custom entries in the draft'+tagNote+(term === '' ? '.' : ' match.');
        if (count.textContent !== counted) count.textContent = counted;
        const empty = $('[data-rules-empty]');
        empty.hidden = visible > 0;
        if (total > 0 && tag !== '' && term === '') empty.textContent = 'No custom entry in the draft uses the tag “'+tag+'”. Choose All tags to see every entry.';
        else if (total > 0) empty.textContent = 'No custom entry in the draft matches the filter.';
        else if (model.present) empty.textContent = 'No custom pronunciations yet. Add one above to override how a word is spoken.';
        else empty.textContent = 'No custom pronunciations: the server default is inherited. Adding an entry, or editing or disabling a built-in, starts a global override.';
    };
    // The tag choices: the server's known Oghma tags and every tag in the draft, sorted. The select and the scope inputs'
    // suggestions are rebuilt only when that set changes; a chosen tag no longer in use stays listed until changed.
    let tagOptions = '';
    const paintTags = () => {
        if (!scopingOn()) return;
        const select = $('[data-tag-filter]'), chosen = select.value, tags = new Set((Array.isArray(catalog.oghma_tags) ? catalog.oghma_tags : []).filter(tag => typeof tag === 'string' && tag !== '').map(tag => tag.toLowerCase()));
        for (const rule of models.get('rules').value) for (const tag of scopeOf(rule).oghma_tags) tags.add(tag);
        if (chosen) tags.add(chosen);
        const list = [...tags].sort((a,b) => a.localeCompare(b)), key = list.join('\u0000');
        if (key === tagOptions) return;
        tagOptions = key;
        select.replaceChildren(new Option('All tags',''),...list.map(tag => new Option(tag,tag)));
        select.value = chosen;
        $('#pron-tag-options').replaceChildren(...list.map(tag => Object.assign(document.createElement('option'),{value:tag})));
    };
    // The scope inputs of one entry (custom row or Add row), in the donor's order, under a disclosure so the grid stays compact.
    const scopeFields = (prefix,rule,describedBy) => SCOPES.map(item => `<div class="pron-access-field"><label class="pron-label" for="${prefix}-${item.field}">${item.label}</label>`
        +`<input class="pron-field" type="text" id="${prefix}-${item.field}" data-scope="${item.field}" value="${escape(scopeText(scopeOf(rule)[item.field]))}" maxlength="512" autocomplete="off" spellcheck="false"${item.field === 'oghma_tags' ? ' list="pron-tag-options"' : ''} placeholder="${item.any}" aria-describedby="${describedBy}"></div>`).join('');
    // Custom rows whose scope disclosure is open (row index), kept across redraws.
    const scopeOpen = new Set();
    // The Add row's Applies To line follows its scope fields as they are typed.
    const paintAddScope = () => {
        const form = $('[data-add-form]'), rule = {};
        if (scopingOn()) for (const field of SCOPE_FIELDS) setScope(rule,field,form.elements[field]?.value ?? '');
        $('[data-add-scope]').innerHTML = scopeSummary(rule);
    };
    // The preview's speaker, as the server matches scoped entries: an NPC name, a race and the NPC's Oghma knowledge tags.
    // Blank fields are left out, and with all three blank there is no speaker (the request is the unscoped one).
    const previewSpeaker = () => {
        const value = name => String(root.querySelector('[data-preview-context="'+name+'"]')?.value ?? '').trim().replace(/\s+/g,' ');
        const speaker = {}, tags = parseScope('oghma_tags',value('oghma_tags'));
        if (value('npc_name')) speaker.npc_name = value('npc_name');
        if (value('race')) speaker.race = value('race');
        if (tags.length) speaker.knowledge_tags = tags;
        return Object.keys(speaker).length ? speaker : null;
    };
    // Row action labels carry the term for assistive technology, as the original's per-row checkbox names did.
    const labelled = (text,name) => text+'<span class="visually-hidden"> '+name+'</span>';
    // Draws one built-in row in the original's grid: Original, Spoken version (or its inline editor), Applies To,
    // Enabled and Apply/Edit (and Restore once a custom entry changes the term).
    const builtinMarkup = (index,blocked,on) => {
        const rule = catalog.defaults[index], name = escape(rule.source), entry = appliedEntry(index), open = editing.has(index), rules = models.get('rules');
        const checked = checks.has(index) ? checks.get(index) : termEnabled(index);
        let state = '';
        if (entry) {
            if (enabledOf(entry)) state = 'Replaced by a custom entry.';
            else state = on ? 'Disabled by a custom entry.' : 'Built-ins are off; a custom entry also disables it.';
        } else if (!on) state = 'Not applied: built-ins are off.';
        if (checks.has(index)) state = (state ? state+' ' : '')+'Press Apply to '+(checked ? 'enable' : 'disable')+' it.';
        // Scoped custom entries for this term take over for their speakers only; the row still edits the global term.
        const scoped = scopedCounts.get(catalog.keys[index]) ?? 0;
        if (scoped) state = (state ? state+' ' : '')+scoped+' scoped custom '+(scoped === 1 ? 'entry replaces' : 'entries replace')+' it for some speakers.';
        const lock = blocked ? ' disabled' : '';
        const restore = entry ? `<button type="button" class="action-button pron-btn" data-builtin-restore${rules.pending ? ' disabled' : ''}>${labelled(on ? 'Restore' : 'Remove custom',name)}</button>` : '';
        return `<div><span class="pron-label">Original</span><div class="pron-static-row"><div class="pron-static">${name}</div></div></div>`
            +`<div>${open ? `<label class="pron-label" for="pron-b-spoken-${index}">Spoken version</label>` : '<span class="pron-label">Spoken version</span>'}`
            +`<div class="pron-static-row pron-built-in-display" data-pron-display${open ? ' hidden' : ''}><div class="pron-static">${escape(shownSpoken(index))}</div></div>`
            +`<div class="pron-input-row pron-built-in-editor" id="pron-b-editor-${index}" data-pron-editor${open ? '' : ' hidden'}><input class="pron-field" type="text" id="pron-b-spoken-${index}" value="${escape(open ? editing.get(index) : shownSpoken(index))}" maxlength="${MAX_SPOKEN}" autocomplete="off" spellcheck="false" data-pron-input></div></div>`
            +`<div><span class="pron-badge">Global</span>${state ? `<p class="pron-scope pron-scope-hint">${state}</p>` : ''}</div>`
            +`<div class="pron-toggle"><input type="checkbox" id="pron-b-enabled-${index}" aria-label="Enable ${name}" data-pron-check${checked ? ' checked' : ''}${lock}><label class="pron-label pron-toggle-label" for="pron-b-enabled-${index}">Enabled</label></div>`
            +`<div class="pron-actions"><button type="submit" class="action-button upload-csv pron-btn" data-pron-apply${lock}>${labelled(open ? 'Save' : 'Apply',name)}</button>`
            +`<button type="button" class="action-button pron-btn" data-pron-edit aria-expanded="${open}" aria-controls="pron-b-editor-${index}"${lock}>${labelled(open ? 'Cancel' : 'Edit',name)}</button>${restore}<button type="button" class="action-button pron-btn" data-pron-listen>${labelled('Play',name)}</button></div>`;
    };
    // Draws the built-ins with their state under the drafts. Only rows whose markup changed are replaced, so a keystroke
    // in a custom entry redraws at most the row it pairs with. Focus in a replaced row returns to the same control there.
    const builtinRows = [];
    const FOCUS_ROLES = ['[data-pron-input]','[data-pron-apply]','[data-pron-edit]','[data-builtin-restore]','[data-pron-check]'];
    // Enabled scoped entries in the applied list, by term, counted once per render.
    let scopedCounts = new Map();
    const renderBuiltins = () => {
        const list = $('[data-builtins]'), rules = models.get('rules'), on = builtinsApply();
        scopedCounts = new Map();
        for (const item of effectiveRules()) if (!isGlobal(item) && enabledOf(item)) { const key = termKey(item.source); scopedCounts.set(key,(scopedCounts.get(key) ?? 0)+1); }
        const draftIndex = indexRules(rules.value), full = rules.value.length >= catalog.limits.rules;
        if (list.children.length !== catalog.defaults.length) {
            list.innerHTML = catalog.defaults.map((rule,index) => `<form class="pron-cols pron-row" data-builtin="${index}" aria-label="Built-in ${escape(rule.source)}" novalidate></form>`).join('');
            builtinRows.length = 0;
        }
        catalog.defaults.forEach((rule,index) => {
            // Adding a custom entry needs room in the draft unless the draft already holds this term.
            const blocked = rules.pending || (full && !draftIndex.has(catalog.keys[index]));
            const markup = builtinMarkup(index,blocked,on), row = list.children[index], entry = appliedEntry(index);
            row.classList.toggle('is-disabled',entry ? !enabledOf(entry) : !on);
            if (builtinRows[index] === markup) return;
            const focused = row.contains(document.activeElement) ? FOCUS_ROLES.find(role => document.activeElement.matches(role)) : null;
            builtinRows[index] = markup; row.innerHTML = markup;
            if (focused) {
                const target = row.querySelector(focused+':not(:disabled)') ?? row.querySelector('button:not(:disabled)') ?? $('[data-builtin-filter]');
                if (target.matches('[data-pron-input]')) focusEnd(target); else target.focus();
            }
        });
        filterBuiltins();
    };
    const filterBuiltins = () => {
        const filter = $('[data-builtin-filter]'), term = filter.value.toLocaleLowerCase(); let count = 0;
        for (const row of root.querySelectorAll('[data-builtin]')) {
            const index = Number(row.dataset.builtin), rule = catalog.defaults[index];
            // An open editor or an Enabled box not yet applied stays shown, so the filter never hides unapplied work.
            row.hidden = !editing.has(index) && !checks.has(index) && ![rule.source,rule.spoken].some(value => value.toLocaleLowerCase().includes(term));
            if (!row.hidden) count++;
        }
        $('[data-clear-builtins]').hidden = filter.value === '';
        const total = catalog.defaults.length, counted = term === '' ? total+' built-in '+(total === 1 ? 'entry' : 'entries')+'.' : count+' of '+total+' built-in entries match.', counter = $('[data-builtin-count]');
        if (counter.textContent !== counted) counter.textContent = counted;
        $('[data-builtins-empty]').hidden = count > 0;
    };
    const refresh = kind => {
        const model = models.get(kind), area = section(kind);
        area.querySelector('[data-mode]').disabled = model.pending;
        area.querySelector('[data-save]').disabled = model.pending || model.reading || model.blocked || !changed(model);
        // Discarding returns to the last saved value; after an unknown outcome that value must be reviewed first.
        area.querySelector('[data-discard]').disabled = model.pending || model.reading || model.blocked || !changed(model);
        for (const control of area.querySelectorAll('[data-value], [data-remove], [data-scope]')) control.disabled = model.pending || !model.present;
        area.querySelector('[data-recovery]').value = JSON.stringify(desired(model),null,2);
        area.querySelector('[data-review]').disabled = model.pending || model.reading;
        // The reviewed value is shown only while it can still be chosen.
        area.querySelector('[data-review-panel]').hidden = !model.reviewed;
        for (const button of area.querySelectorAll('[data-adopt], [data-reset]')) button.disabled = model.pending || model.reading || !model.reviewed;
        const chip = area.querySelector('[data-unsaved]');
        if (model.blocked) chip.textContent = 'Save not verified';
        else if (!changed(model)) chip.textContent = '';
        else if (kind === 'rules' && model.present && model.expected.present) {
            const {added,edited,removed} = draftSummary(), parts = [];
            if (added) parts.push(added+' new'); if (edited) parts.push(edited+' edited'); if (removed) parts.push(removed+' removed');
            chip.textContent = 'Unsaved'+(parts.length ? ': '+parts.join(', ') : ' changes');
        } else chip.textContent = 'Unsaved changes';
        chip.hidden = chip.textContent === '';
        if (kind === 'rules') {
            $('[data-add-entry]').disabled = model.pending || model.value.length >= catalog.limits.rules;
            paintRowStates(); paintTags();
        }
    };
    const renderRules = () => {
        const model = models.get('rules');
        $('[data-rules]').innerHTML = model.value.map((rule,index) => {
            const n = index+1, name = escape(rule.source);
            return `<div class="pron-cols pron-row" role="group" aria-label="Custom entry ${n}" data-rule="${index}">`
                +`<div><label class="pron-label" for="pron-c-source-${index}">Original<span class="visually-hidden">, entry ${n}</span></label><div class="pron-input-row"><input class="pron-field" type="text" id="pron-c-source-${index}" data-value="source" value="${name}" maxlength="${MAX_SOURCE}" autocomplete="off" spellcheck="false"></div></div>`
                +`<div><label class="pron-label" for="pron-c-spoken-${index}">Spoken version<span class="visually-hidden">, entry ${n}</span></label><div class="pron-input-row"><input class="pron-field" type="text" id="pron-c-spoken-${index}" data-value="spoken" value="${escape(rule.spoken)}" maxlength="${MAX_SPOKEN}" autocomplete="off" spellcheck="false"></div></div>`
                +`<div class="pron-access"><p class="pron-scope" id="pron-c-scope-${index}" data-scope-summary></p>`
                +(scopingOn() ? `<details class="pron-scope-edit" data-scope-edit${scopeOpen.has(index) ? ' open' : ''}><summary>Speakers<span class="visually-hidden">, entry ${n}</span></summary><div class="pron-scope-fields">${scopeFields('pron-c-'+index,rule,'pron-c-scope-'+index)}</div></details>` : '')
                +`<p class="pron-scope pron-scope-hint" data-row-state hidden></p></div>`
                +`<div class="pron-toggle"><input type="checkbox" id="pron-c-enabled-${index}" data-value="enabled"${enabledOf(rule) ? ' checked' : ''}><label class="pron-label pron-toggle-label" for="pron-c-enabled-${index}">Enabled<span class="visually-hidden">, entry ${n}</span></label></div>`
                +`<div class="pron-actions"><button type="button" class="action-button delete pron-btn" data-remove="${index}">Delete<span class="visually-hidden"> entry ${n}</span></button><button type="button" class="action-button pron-btn" data-pron-listen>Play<span class="visually-hidden"> entry ${n}</span></button></div></div>`;
        }).join('');
        refresh('rules'); filterRules(); renderBuiltins();
    };
    const paintSaved = kind => {
        const model = models.get(kind), area = section(kind);
        area.querySelector('[data-current]').textContent = 'Saved: '+(model.item.source === 'global' ? 'global override' : 'server default');
        area.querySelector('[data-mode]').value = model.present ? 'override' : 'inherit';
        if (kind === 'rules') renderRules();
        else { area.querySelector('[data-value]').checked = model.value; refresh(kind); renderBuiltins(); }
    };
    const save = async kind => {
        const model = models.get(kind), area = section(kind), status = area.querySelector('[data-status]');
        if (disposed || model.pending || model.reading || model.blocked || !changed(model)) return;
        const submitted = desired(model);
        // Save is disabled while it runs and once nothing is left to save; focus that rested on it is given back below.
        const button = area.querySelector('[data-save]'), held = document.activeElement === button;
        model.pending = true; model.reviewed = null; refresh(kind); if (kind === 'rules') renderBuiltins(); status.textContent = 'Saving…';
        try {
            const result = await api('/config/'+keys[kind],{...submitted,expected:clone(model.expected)},'PATCH');
            const item = validate(kind,result.item);
            if ((item.source === 'global') !== submitted.present || (kind === 'defaults' && submitted.present && item.value !== submitted.value)) throw new Error('Save reply did not match this choice.');
            if (disposed) return;
            model.item = item; model.expected = choice(item); model.present = model.expected.present; model.value = clone(item.value); model.blocked = false;
            model.pending = false;
            paintSaved(kind); invalidatePreview(); status.textContent = 'Saved. Other pronunciation drafts are unchanged.';
        } catch (error) {
            if (disposed) return;
            model.blocked = !error.status || error.status >= 500 || error.status === 409;
            status.textContent = model.blocked ? 'Save not verified. Your draft is kept. Read Saved for Review before another save; no automatic retry.' : error.message+' Your draft is kept.';
        } finally {
            model.pending = false;
            if (!disposed) {
                refresh(kind); if (kind === 'rules') renderBuiltins();
                if (held && focusRests(button)) (button.disabled ? status : button).focus();
            }
        }
    };
    // Adds an entry to the custom draft, which starts a global override as the original's Add Entry did; nothing is saved.
    const addRule = (rule,focusField) => {
        const model = models.get('rules');
        if (model.pending || model.value.length >= catalog.limits.rules) return false;
        model.present = true; model.value.push(clone(rule));
        $('[data-rule-filter]').value = ''; paintSaved('rules'); invalidatePreview();
        if (focusField) focusEnd(root.querySelector('[data-rule="'+(model.value.length-1)+'"] [data-value="'+focusField+'"]'));
        return true;
    };
    const focusRule = (index,field) => {
        $('[data-rule-filter]').value = ''; filterRules();
        focusEnd(root.querySelector('[data-rule="'+index+'"] [data-value="'+field+'"]'));
    };
    // The note a built-in change adds when it turns an inherited list into a global override.
    const overrideNote = (started,existing) => {
        const others = models.get('rules').value.length - (existing >= 0 ? 1 : 0);
        if (!started) return '';
        return others > 0 ? ' This starts a global override with your '+others+' other custom draft '+(others === 1 ? 'entry' : 'entries')+'.' : ' This starts a global override.';
    };
    const fullMessage = () => 'The custom list is full ('+catalog.limits.rules+' entries).';
    // Closes a built-in row's editor and gives focus back to its Edit button, as Cancel and Escape do in the original.
    const closeEditor = (index,focus = true) => {
        editing.delete(index); renderBuiltins();
        if (focus) root.querySelector('[data-builtin="'+index+'"] [data-pron-edit]')?.focus();
    };
    // Apply (or Save while the editor is open) on a built-in row: the change goes to the same term in the custom draft.
    const applyBuiltin = row => {
        const model = models.get('rules'), index = Number(row.dataset.builtin), rule = catalog.defaults[index];
        if (disposed || model.pending) return;
        const status = section('rules').querySelector('[data-status]'), name = '“'+rule.source+'”', on = builtinsApply();
        const existing = customFor(rule.source), started = !model.present, checked = row.querySelector('[data-pron-check]').checked;
        const focusApply = () => root.querySelector('[data-builtin="'+index+'"] [data-pron-apply]:not(:disabled)')?.focus();
        if (editing.has(index)) {
            const input = row.querySelector('[data-pron-input]'), spoken = input.value.trim();
            if (spoken === '') { status.textContent = 'Enter the spoken version of '+name+', or press Cancel.'; input.focus(); return; }
            if (existing < 0 && spoken === rule.spoken && checked) { checks.delete(index); closeEditor(index); status.textContent = 'No change to '+name+'.'; return; }
            const note = overrideNote(started,existing);
            if (existing >= 0) { model.present = true; Object.assign(model.value[existing],{spoken,enabled:checked}); editing.delete(index); checks.delete(index); paintSaved('rules'); invalidatePreview(); }
            else {
                editing.delete(index); checks.delete(index);
                if (!addRule({source:rule.source,spoken,enabled:checked},null)) { editing.set(index,input.value); status.textContent = fullMessage(); return; }
            }
            status.textContent = 'Changed '+name+' in the custom draft.'+note+' Save Custom Pronunciations to apply it.';
            root.querySelector('[data-builtin="'+index+'"] [data-pron-edit]')?.focus();
            return;
        }
        if (checked === termEnabled(index)) { checks.delete(index); renderBuiltins(); status.textContent = 'Nothing to apply for '+name+'.'; focusApply(); return; }
        const note = overrideNote(started,existing);
        checks.delete(index);
        if (!checked) {
            if (existing >= 0) { model.present = true; model.value[existing].enabled = false; paintSaved('rules'); invalidatePreview(); }
            else if (!addRule({source:rule.source,spoken:rule.spoken,enabled:false},null)) { checks.set(index,checked); status.textContent = fullMessage(); return; }
            status.textContent = 'Disabled '+name+' in the custom draft'+(on ? '' : '; it stays off when built-ins are applied again')+'.'+note+' Save Custom Pronunciations to apply it.';
        } else {
            model.present = true;
            // An entry that only disabled the term is removed; one that also changed the spoken version is enabled.
            if (existing >= 0 && model.value[existing].spoken === rule.spoken) model.value.splice(existing,1);
            else if (existing >= 0) model.value[existing].enabled = true;
            paintSaved('rules'); invalidatePreview();
            status.textContent = 'Enabled '+name+' in the custom draft.'+note+' Save Custom Pronunciations to apply it.';
        }
        focusApply();
    };
    // Binds the page's controls once; a retried load only fills the rows again.
    const bind = () => {
        bound = true;
        for (const kind of ['rules','defaults']) {
            const area = section(kind), model = () => models.get(kind);
            const select = area.querySelector('[data-mode]'), label = area.querySelector('[data-mode-label]');
            select.id = 'pron-'+kind+'-mode'; label.htmlFor = select.id;
            area.querySelector('[data-save]').textContent = saveLabels[kind];
            area.querySelector('[data-save]').addEventListener('click',() => save(kind));
            select.addEventListener('change',event => {
                if (disposed || model().pending) return;
                model().present = event.target.value === 'override'; model().reviewed = null; refresh(kind); invalidatePreview(); renderBuiltins();
                if (kind === 'rules') filterRules();
            });
            area.querySelector('[data-discard]').addEventListener('click',() => {
                const current = model();
                if (disposed || current.pending || current.reading || current.blocked || !changed(current)) return;
                if (!window.confirm('Discard the unsaved changes and return to the last saved value?')) return;
                current.present = current.expected.present; current.value = clone(current.item.value); current.reviewed = null;
                paintSaved(kind); invalidatePreview();
                const status = area.querySelector('[data-status]');
                status.textContent = 'Changes discarded. Nothing was saved.';
                // Discard is disabled now; focus goes to the outcome.
                status.focus();
            });
            area.querySelector('[data-review]').addEventListener('click',async event => {
                const current = model();
                if (disposed || current.pending || current.reading) return;
                // The button is disabled while reading; focus that rested on it goes to the value read, or back to the button.
                const button = event.currentTarget, held = document.activeElement === button, status = area.querySelector('[data-status]');
                let outcome = button;
                current.reading = true; current.reviewed = null; refresh(kind); status.textContent = 'Reading the saved value…';
                try {
                    const result = await api('/config/'+keys[kind]);
                    const item = validate(kind,result.item);
                    if (disposed) return;
                    current.reviewed = item; outcome = area.querySelector('[data-reviewed]');
                    outcome.textContent = JSON.stringify({source:item.source,...choice(item)},null,2);
                    status.textContent = 'Saved value read. Compare it with your draft, then choose how to continue.';
                } catch (error) { if (!disposed) status.textContent = error.message+' Your draft is kept.'; }
                finally {
                    current.reading = false;
                    if (!disposed) {
                        refresh(kind);
                        if (held && focusRests(button)) outcome.focus();
                    }
                }
            });
            for (const action of ['adopt','reset']) area.querySelector('[data-'+action+']').addEventListener('click',() => {
                const current = model();
                if (disposed || current.pending || current.reading || !current.reviewed) return;
                if (action === 'reset' && !window.confirm('Discard this pronunciation draft and use the reviewed saved value?')) return;
                current.item = current.reviewed; current.expected = choice(current.reviewed); current.blocked = false; current.reviewed = null;
                if (action === 'reset') { current.present = current.expected.present; current.value = clone(current.item.value); }
                paintSaved(kind); invalidatePreview(); area.querySelector('[data-status]').textContent = 'Reviewed expectation selected. Nothing was saved.';
                // The review panel is hidden now; focus returns to the button that opened it.
                area.querySelector('[data-review]').focus();
            });
        }
        // A row kept only because it was being edited is filtered once focus leaves it; while another window has focus, it waits.
        // Remembers which rows' Speakers disclosure is open, so a redraw (another row added or deleted) keeps it.
        $('[data-rules]').addEventListener('toggle',event => {
            const row = event.target.closest?.('[data-rule]');
            if (!row || !event.target.matches('[data-scope-edit]')) return;
            if (event.target.open) scopeOpen.add(Number(row.dataset.rule)); else scopeOpen.delete(Number(row.dataset.rule));
        },true);
        $('[data-rules]').addEventListener('focusout',event => { if (!disposed && document.hasFocus()) filterRules(event.relatedTarget); });
        root.addEventListener('input',event => {
            if (disposed || !models.size) return;
            const control = event.target, row = control.closest('[data-rule]');
            if (row && control.dataset.scope) {
                // A scope field is parsed as typed; the input keeps the text, the draft keeps the list.
                const model = models.get('rules'); if (model.pending || !model.present) return;
                setScope(model.value[Number(row.dataset.rule)],control.dataset.scope,control.value);
                refresh('rules'); invalidatePreview(); filterRules(); renderBuiltins();
            } else if (control.dataset.scope && control.closest('[data-add-form]')) paintAddScope();
            else if (row && control.dataset.value) {
                const model = models.get('rules'); if (model.pending || !model.present) return;
                model.value[Number(row.dataset.rule)][control.dataset.value] = control.dataset.value === 'enabled' ? control.checked : control.value;
                refresh('rules'); invalidatePreview(); filterRules(); renderBuiltins();
            } else if (control.matches('[data-pron-input]')) {
                // The typed text is kept with the open editor; it reaches the draft only on Save.
                editing.set(Number(control.closest('[data-builtin]').dataset.builtin),control.value);
            } else if (control.matches('[data-pron-check]')) {
                const index = Number(control.closest('[data-builtin]').dataset.builtin);
                if (control.checked === termEnabled(index)) checks.delete(index); else checks.set(index,control.checked);
                // The row's hint names what Apply will do; focus stays on this box when the row is redrawn.
                renderBuiltins();
            } else if (control.matches('[data-setting="defaults"] [data-value]')) {
                const model = models.get('defaults'); if (model.pending || !model.present) return;
                model.value = control.checked; refresh('defaults'); invalidatePreview(); renderBuiltins();
            } else if (control.matches('[data-rule-filter]')) filterRules();
            else if (control.matches('[data-builtin-filter]')) filterBuiltins();
            else if (control.matches('[data-tag-filter]')) filterRules();
            else if (control.matches('[data-preview-text], [data-preview-context]')) invalidatePreview();
        });
        $('[data-add-form]').addEventListener('submit',event => {
            event.preventDefault();
            const form = event.currentTarget, status = $('[data-add-status]'), model = models.get('rules');
            if (disposed || !model || model.pending) return;
            const source = form.elements.source.value.trim(), spoken = form.elements.spoken.value.trim();
            if (source === '' || spoken === '') {
                status.textContent = 'Enter both the original term and its spoken version.';
                (source === '' ? form.elements.source : form.elements.spoken).focus();
                return;
            }
            const rule = {source,spoken,enabled:form.elements.enabled.checked};
            if (scopingOn()) for (const field of SCOPE_FIELDS) setScope(rule,field,form.elements[field]?.value ?? '');
            const problem = scopingOn() ? scopeProblem(rule) : '';
            if (problem) { status.textContent = problem+' Shorten it before adding.'; form.querySelector('.pron-scope-edit').open = true; return; }
            // The same term may be added again for other speakers; the same term for the same speakers is edited in place.
            const key = ruleKey(rule), existing = model.value.findIndex(item => ruleKey(item) === key);
            if (existing >= 0) {
                status.textContent = '“'+source+'” is already in the custom draft'+(isGlobal(rule) ? '' : ' for these speakers')+'. Edit it there.';
                focusRule(existing,'spoken');
                return;
            }
            if (!addRule(rule,null)) { status.textContent = fullMessage(); return; }
            form.reset(); paintAddScope();
            status.textContent = 'Added “'+source+'”'+(isGlobal(rule) ? '' : ' for the chosen speakers')+' to the custom draft. Save Custom Pronunciations to apply it.';
            form.elements.source.focus();
        });
        // A built-in row is a form, as in the original: Apply (Save while editing) and Enter in its editor submit it.
        $('[data-builtins]').addEventListener('submit',event => {
            event.preventDefault();
            const row = event.target.closest('[data-builtin]');
            if (row && models.size) applyBuiltin(row);
        });
        root.addEventListener('keydown',event => {
            if (event.key !== 'Escape' || !event.target.matches?.('[data-pron-input]')) return;
            event.preventDefault();
            closeEditor(Number(event.target.closest('[data-builtin]').dataset.builtin));
        });
        root.addEventListener('click',event => {
            const button = event.target.closest('button'); if (!button || disposed || button.disabled || !models.size) return;
            if (button.hasAttribute('data-remove')) {
                const model = models.get('rules'); if (model.pending || !model.present) return;
                const index = Number(button.dataset.remove), open = [...scopeOpen];
                scopeOpen.clear(); for (const position of open) if (position !== index) scopeOpen.add(position > index ? position-1 : position);
                model.value.splice(index,1); renderRules(); invalidatePreview();
                // Focus moves to the entry now in that place, or to the filter when none is left.
                (root.querySelector('[data-rule="'+Math.min(index,model.value.length-1)+'"] [data-remove]') ?? $('[data-rule-filter]')).focus();
            }
            const builtinRow = button.closest('[data-builtin]');
            if (builtinRow && button.hasAttribute('data-pron-edit')) {
                const index = Number(builtinRow.dataset.builtin);
                if (editing.has(index)) { closeEditor(index); return; }
                editing.set(index,shownSpoken(index)); renderBuiltins();
                const input = root.querySelector('[data-builtin="'+index+'"] [data-pron-input]');
                input?.focus(); input?.select();
            }
            if (builtinRow && button.hasAttribute('data-builtin-restore')) {
                const model = models.get('rules'), index = Number(builtinRow.dataset.builtin), rule = catalog.defaults[index];
                if (model.pending) return;
                const existing = customFor(rule.source), started = !model.present, on = builtinsApply(), name = '“'+rule.source+'”';
                const status = section('rules').querySelector('[data-status]'), note = overrideNote(started,existing);
                editing.delete(index); checks.delete(index);
                model.present = true; if (existing >= 0) model.value.splice(existing,1); paintSaved('rules'); invalidatePreview();
                status.textContent = (on ? 'Restored built-in '+name+' in the custom draft.' : 'Removed the custom entry for '+name+'. Built-ins are off, so it is spoken as written until they are applied.')+note+' Save Custom Pronunciations to apply it.';
                // Restore is gone from the redrawn row; focus stays on that row.
                if (!button.isConnected) (root.querySelector('[data-builtin="'+index+'"] [data-pron-edit]:not(:disabled)') ?? status).focus();
            }
            if (button.hasAttribute('data-clear-rules')) { $('[data-rule-filter]').value = ''; $('[data-tag-filter]').value = ''; filterRules(); $('[data-rule-filter]').focus(); }
            if (button.hasAttribute('data-clear-builtins')) { $('[data-builtin-filter]').value = ''; filterBuiltins(); $('[data-builtin-filter]').focus(); }
        });
        const runPreview = async () => {
            const button = $('[data-preview]');
            if (disposed || button.disabled || !models.size) return;
            const token = ++previewSequence; previewController?.abort(); previewController = new AbortController();
            const rules = models.get('rules'), defaults = models.get('defaults'), status = $('[data-preview-status]');
            // Preview is disabled while it runs; focus that rested on it is given back when it can be pressed again.
            const held = document.activeElement === button;
            button.disabled = true; status.textContent = 'Previewing…'; $('[data-preview-output]').textContent = '';
            try {
                const payload = {rules:rules.present ? clone(rules.value) : clone(rules.item.default),defaults:defaults.present ? defaults.value : defaults.item.default,text:$('[data-preview-text]').value};
                // With scoping, the preview can speak as a given NPC; without one, scoped entries do not match.
                const speaker = scopingOn() ? previewSpeaker() : null;
                if (speaker) payload.speaker = speaker;
                const value = await api('/pronunciations/preview',payload,'POST',previewController.signal);
                if (disposed || token !== previewSequence) return;
                if (typeof value.text !== 'string' || typeof value.changed !== 'boolean') throw new Error('Preview response could not be verified.');
                $('[data-preview-output]').textContent = value.text;
                status.textContent = value.changed ? 'Draft text rewritten. Nothing saved or spoken.' : 'Text unchanged. No match or rewritten text exceeded the length limit; nothing saved or spoken.';
            } catch (error) { if (!disposed && token === previewSequence) status.textContent = error.message; }
            finally {
                if (!disposed) {
                    if (token === previewSequence) button.disabled = false;
                    if (held && !button.disabled && focusRests(button)) button.focus();
                }
            }
        };
        $('[data-preview]').addEventListener('click',runPreview);
        $('[data-preview-text]').addEventListener('keydown',event => { if (event.key === 'Enter') { event.preventDefault(); runPreview(); } });
        $('[data-retry]').addEventListener('click',() => load(true));
    };
    // retried: the load was asked for with Retry, whose box is hidden while it runs, so focus is placed on the outcome.
    const load = async (retried = false) => {
        if (disposed || loading) return;
        loading = true;
        const loadStatus = $('[data-load-status]'), loadError = $('[data-load-error]');
        loadStatus.hidden = false; loadStatus.textContent = 'Loading pronunciations…'; loadError.hidden = true; body.hidden = true;
        try {
            const [builtins,rules,defaults] = await Promise.all([api('/pronunciations'),api('/config/'+keys.rules),api('/config/'+keys.defaults)]);
            if (disposed) return;
            if (!Array.isArray(builtins.defaults) || !validRules(builtins.defaults) || builtins.limits?.rules !== 256 || builtins.limits?.text_bytes !== 65536) throw new Error('Pronunciation catalog could not be verified.');
            catalog = builtins;
            // The built-ins are fixed for this load; their match keys are computed once.
            catalog.keys = catalog.defaults.map(rule => termKey(rule.source)); catalog.keySet = new Set(catalog.keys);
            // Scope controls and their wording appear only when the server stores speaker scope.
            for (const node of root.querySelectorAll('[data-scope-only]')) node.hidden = !scopingOn();
            for (const node of root.querySelectorAll('[data-scope-absent]')) node.hidden = scopingOn();
            tagOptions = ''; scopeOpen.clear();
            for (const [kind,result] of [['rules',rules],['defaults',defaults]]) {
                const item = validate(kind,result.item), expected = choice(item);
                models.set(kind,{item,expected,present:expected.present,value:clone(item.value),pending:false,blocked:false,reading:false,reviewed:null});
            }
            editing.clear(); checks.clear(); builtinRows.length = 0; $('[data-builtins]').replaceChildren();
            if (!bound) bind();
            paintSaved('rules'); paintSaved('defaults'); paintAddScope();
            loadStatus.hidden = true; loadStatus.textContent = ''; body.hidden = false;
            if (retried && focusRests(null)) document.querySelector('.voice-management .page-header h1')?.focus();
        } catch (error) {
            if (disposed) return;
            models.clear();
            loadStatus.hidden = true;
            $('[data-load-error-text]').textContent = error.message;
            loadError.hidden = false;
            if (retried && focusRests(null)) $('[data-retry]').focus();
        } finally { loading = false; }
    };
    load();
})();

// Preview voice (the donor's connector and voice pickers with its audio player): speaks the preview Text once per
// press through TTS Studio's audition (/tts/studio/audition, marker "tts-studio"). The server applies the saved
// pronunciations, not drafts, and only speaks a voice the connector really has (a stored sample or an explicit voice
// map entry; 422 otherwise). Connectors and voices come from GET /tts/studio, which contacts no provider. One request
// at a time; a newer press or leaving the page drops the earlier answer, and its audio memory is freed.
(() => {
    'use strict';
    const root = document.querySelector('#pronunciations');
    const box = root?.querySelector('[data-voice-preview]');
    const apiRoot = String(root?.dataset.ttsApi || '').replace(/\/+$/, '');
    if (!box || !apiRoot) { box?.remove(); return; }
    const MAX = 300;
    const connectorSelect = box.querySelector('[data-voice-connector]');
    const voiceSelect = box.querySelector('[data-voice-id]');
    const speak = box.querySelector('[data-speak]');
    const audio = box.querySelector('[data-speak-audio]');
    const status = box.querySelector('[data-speak-status]');
    const textInput = root.querySelector('[data-preview-text]');
    let connectors = [], ready = false, busy = false, sequence = 0, controller = null, url = null;
    const fail = async (response) => {
        const body = await response.json().catch(() => null);
        return new Error(body && typeof body.error === 'string' && body.error.trim() ? body.error.trim() : 'The server answered HTTP ' + response.status + '.');
    };
    const text = () => String(textInput?.value || '').trim() || String(textInput?.placeholder || '').trim();
    const paint = () => {
        const length = Array.from(text()).length;
        connectorSelect.disabled = !ready || busy || connectors.length === 0;
        voiceSelect.disabled = !ready || busy || voiceSelect.options.length === 0 || voiceSelect.options[0].value === '';
        speak.disabled = connectorSelect.disabled || voiceSelect.disabled || length < 1 || length > MAX;
    };
    const option = (value, label) => Object.assign(document.createElement('option'), {value, textContent: label});
    const load = async () => {
        try {
            const response = await fetch(apiRoot + '/studio', {cache: 'no-store', credentials: 'same-origin', headers: {Accept: 'application/json'}});
            if (!response.ok) throw await fail(response);
            const body = await response.json();
            connectors = (Array.isArray(body?.connectors) ? body.connectors : []).filter((entry) => entry && (typeof entry.id === 'number' || typeof entry.id === 'string'));
            const voices = (Array.isArray(body?.samples) ? body.samples : []).map((entry) => entry?.voice_id).filter((id) => typeof id === 'string' && id !== '')
                .sort((a, b) => a.localeCompare(b, undefined, {sensitivity: 'base', numeric: true}));
            connectorSelect.replaceChildren(...(connectors.length ? connectors.map((entry) => option(String(entry.id),
                String(entry.label ?? '').trim() || String(entry.driver ?? '').trim() || 'Unnamed')) : [option('', 'No TTS connector')]));
            voiceSelect.replaceChildren(...(voices.length ? voices.map((id) => option(id, id)) : [option('', 'No voice sample')]));
            ready = true;
            status.textContent = connectors.length && voices.length ? 'Pick a connector and voice, then press Speak.'
                : connectors.length ? 'No voice sample is stored yet; add one in Voice Samples.' : 'No TTS connector is set up.';
        } catch (error) {
            connectorSelect.replaceChildren(option('', 'Unavailable'));
            voiceSelect.replaceChildren(option('', 'Unavailable'));
            status.textContent = 'Voices could not be loaded (' + (error instanceof TypeError ? 'the server could not be reached' : error.message) + '). Text preview still works.';
        }
        paint();
    };
    const release = () => { if (url) { URL.revokeObjectURL(url); url = null; } };
    const playLine = async (line, trigger, useRules) => {
        if (busy || !ready || connectorSelect.disabled || voiceSelect.disabled || !line || Array.from(line).length > MAX) {
            if (!busy && trigger !== speak) {
                status.textContent = 'Choose a connector and voice and enter a spoken version.';
                status.setAttribute('tabindex','-1');
                status.focus();
            }
            return;
        }
        const connector = connectors.find((entry) => String(entry.id) === connectorSelect.value);
        const voice = voiceSelect.value;
        if (!connector || !voice) return;
        const token = ++sequence;
        controller?.abort();
        controller = new AbortController();
        // Speak is disabled while it runs; focus that rested on it is given back afterwards.
        const held = document.activeElement === trigger;
        trigger.disabled = true;
        busy = true; paint();
        audio.pause(); audio.removeAttribute('src'); release();
        status.textContent = `Generating “${line}”…`;
        try {
            const response = await fetch(apiRoot + (useRules ? '/studio/audition' : '/studio/pronunciation-test'), {method: 'POST', cache: 'no-store', credentials: 'same-origin', signal: controller.signal,
                headers: {Accept: 'audio/wav, application/json', 'Content-Type': 'application/json', 'X-Chim-Request': 'tts-studio'},
                body: JSON.stringify({connector_id: connector.id, voice_id: voice, text: line})});
            if (!response.ok) throw await fail(response);
            const type = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
            if (!['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'].includes(type)) throw new Error('The server did not send WAV audio.');
            const blob = await response.blob();
            if (token !== sequence) return;
            if (blob.size === 0) throw new Error('The server sent empty audio.');
            url = URL.createObjectURL(blob);
            audio.src = url;
            status.textContent = `Playing “${line}” as ${voice}.`;
            audio.play().catch(() => { if (token === sequence) status.textContent = 'Ready. Press play to listen.'; });
        } catch (error) {
            if (token !== sequence || error.name === 'AbortError') return;
            status.textContent = error instanceof TypeError ? 'The server could not be reached; the line may or may not have reached the provider.' : 'Not spoken. ' + error.message;
        } finally {
            if (token === sequence) {
                busy = false; controller = null; paint();
                const focused = document.activeElement;
                if (trigger !== speak) trigger.disabled = false;
                if (held && !trigger.disabled && (!focused || focused === document.body)) trigger.focus();
            }
        }
    };
    speak.addEventListener('click', () => { if (!speak.disabled) void playLine(text(),speak,true); });
    root.addEventListener('click', (event) => {
        const button = event.target.closest('[data-pron-listen]');
        const row = button?.closest('[data-rule], [data-builtin], [data-add-form]');
        const input = row?.querySelector('[name=spoken], [data-value=spoken], [data-pron-input]');
        if (input) void playLine(input.value.trim(),button,false);
    });
    textInput?.addEventListener('input', paint);
    window.addEventListener('pagehide', () => { controller?.abort(); audio.pause(); release(); });
    paint();
    load();
})();
