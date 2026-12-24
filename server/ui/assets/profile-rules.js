// Shared dialog frame (page-shell.css): the title and a × in one head band, the action row as the footer.
// The × does what the dialog's Cancel button does, or what Escape does when it has none.
function chimFrameDialog(dialog, {foot = null, cancel = null} = {}) {
    const title = dialog.querySelector('h2, h3');
    if (title && !title.parentElement.classList.contains('chim-dialog-head')) {
        const head = document.createElement('div');
        head.className = 'chim-dialog-head';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'chim-dialog-close';
        close.setAttribute('aria-label', 'Close');
        close.textContent = '×';
        close.addEventListener('click', () => {
            if (cancel) { cancel.click(); return; }
            if (dialog.dispatchEvent(new Event('cancel', {cancelable: true}))) dialog.close();
        });
        title.replaceWith(head);
        head.append(title, close);
    }
    if (foot) foot.classList.add('chim-dialog-foot');
}

/**
 * The Assignment rules dialog of the Profiles page. Left, the order a new NPC is checked in: "A new NPC appears",
 * each rule as a sentence with what it catches, then "Otherwise Global"; the follower profile sits above. Right,
 * the selected rule as one sentence with big pickers (Basic) or its exact fields (Advanced), with a live preview of
 * the NPCs it catches. "Apply to existing NPCs" lists exactly what would change and can be undone. Rules themselves
 * only ever apply when an NPC is first met.
 */
window.ChimProfileRules = (() => {
    'use strict';
    const FIELDS = ['label', 'enabled', 'priority', 'profile_id', 'race', 'gender', 'actor_class', 'plugin', 'local_formid', 'faction'];
    const MARKER = 'npc-profile-rules';
    const FOLLOWER_KEY = 'profiles.follower_profile_id';
    const MODE_KEY = 'chim.assignmentRules.mode';
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const same = (a, b) => String(a ?? '').toLowerCase() === String(b ?? '').toLowerCase();
    const blank = () => ({id: null, label: '', enabled: true, priority: 0, profile_id: null, race: null, gender: null, actor_class: null, plugin: null, local_formid: null, faction: null});
    // Readable names for the races the game sends as IDs; any other ID loses its "Race" ending and is split into words.
    const RACES = {
        nordrace: 'Nord', imperialrace: 'Imperial', bretonrace: 'Breton', redguardrace: 'Redguard', highelfrace: 'High Elf',
        woodelfrace: 'Wood Elf', darkelfrace: 'Dark Elf', orcrace: 'Orc', khajiitrace: 'Khajiit', argonianrace: 'Argonian',
        elderrace: 'Elder',
    };
    const raceName = id => {
        const key = String(id ?? '').toLowerCase();
        if (RACES[key]) return RACES[key];
        if (key.endsWith('racevampire') && RACES[key.slice(0, -7)]) return RACES[key.slice(0, -7)] + ' vampire';
        return String(id ?? '').replace(/Race$/i, '').replace(/([a-z])([A-Z])/g, '$1 $2');
    };
    // The Basic "who" choices. A shortcut is offered only when the server found its faction on this install.
    const SHORTCUTS = {followers: ['Possible followers', 'possible follower'], guards: ['Guards', 'guard'], shopkeepers: ['Shopkeepers', 'shopkeeper']};
    const EXAMPLES = [
        {key: 'followers', title: 'Companions', hint: 'NPCs the game lists as possible followers. A mod follower counts only if its mod adds it to that list', profile: /compan|follow/i},
        {key: 'guards', title: 'Guards', hint: 'Hold guards and the city watch', profile: /guard/i},
        {key: 'shopkeepers', title: 'Shopkeepers', hint: 'Merchants, smiths and alchemists', profile: /shop|merchant|trade/i},
    ];

    function bind(button, {apiBase}) {
        let dialog = null;
        let disposed = false;
        let leaveCheck = () => true;
        const beforeUnload = event => { if (dialog && !leaveCheck(true)) event.preventDefault(); };
        window.addEventListener('beforeunload', beforeUnload);

        const api = async (path, body = null, method = body ? 'POST' : 'GET', marked = false) => {
            const headers = {Accept: 'application/json'};
            if (body) headers['Content-Type'] = 'application/json';
            if (marked) headers['X-Chim-Request'] = MARKER;
            const response = await fetch(apiBase + path, {cache: 'no-store', method, headers, ...(body ? {body: JSON.stringify(body)} : {})});
            const data = response.status === 204 ? {} : await response.json().catch(() => ({}));
            if (!response.ok) throw Object.assign(new Error(data.error || 'That did not work. Try again.'), {status: response.status});
            return data;
        };

        button.addEventListener('click', async () => {
            if (disposed) return;
            if (dialog) { dialog.focus(); return; }
            dialog = document.createElement('dialog');
            dialog.className = 'chim-settings profile-rules-dialog';
            dialog.setAttribute('aria-labelledby', 'profile-rules-heading');
            const instance = dialog;
            const live = () => !disposed && dialog === instance;
            let mode = 'basic';
            try { if (localStorage.getItem(MODE_KEY) === 'advanced') mode = 'advanced'; } catch { /* the choice is only remembered when storage works */ }
            dialog.innerHTML = `<header class="pr-head chim-dialog-head"><div class="pr-head-text"><h2 id="profile-rules-heading">Assignment rules</h2><p>Which profile a new NPC gets the first time you meet them</p></div>
                <span class="pr-mode" role="group" aria-label="Detail"><button type="button" data-mode="basic">Basic</button><button type="button" data-mode="advanced">Advanced</button></span>
                <button type="button" class="chim-dialog-close" aria-label="Close" data-close>×</button></header><div class="pr-body" data-root><p role="status">Loading rules…</p></div>`;
            document.body.append(dialog);
            dialog.showModal();
            const root = dialog.querySelector('[data-root]');

            let rules = [], profiles = [], choices = {races: [], classes: [], plugins: [], factions: [], shortcuts: {}};
            let follower = {value: null, present: false};
            let decides = {}, known = 0, examples = {};
            let view = 'rule', selected = null, phoneDetail = false, busy = false;
            let ed = null; // the open editor: {base, draft, kind, labelAuto, errors, preview}
            let apply = null; // the open "Apply to existing NPCs" list and its last result
            let toastTimer = 0, previewTimer = 0, previewSequence = 0;

            const ordered = () => [...rules].sort((a, b) => b.priority - a.priority || a.id - b.id);
            const profileName = id => id === null ? 'Global' : (profiles.find(p => p.id === id)?.label || 'Profile #' + id);
            const factionOf = text => text ? choices.factions.find(f => same(f.key, text) || same(f.name, text)) : null;
            const shortcutOf = text => {
                if (!text) return null;
                const key = factionOf(text)?.key ?? text;
                return Object.keys(SHORTCUTS).find(name => choices.shortcuts[name] && same(choices.shortcuts[name], key)) ?? null;
            };
            const factionName = text => factionOf(text)?.name ?? text;
            const hasCondition = r => ['race', 'gender', 'actor_class', 'plugin', 'faction'].some(k => r[k] !== null && r[k] !== '');
            // Basic can show one "who" (a faction, a race or a mod) and a gender; class and record ID need Advanced.
            const basicFits = r => !r.actor_class && !r.local_formid && [r.race, r.faction, r.plugin].filter(Boolean).length <= 1;

            // The rule as words: "possible follower", "Nord woman", "NPC in Thieves Guild from the mod X".
            const who = r => {
                const noun = r.gender === 'female' ? 'woman' : r.gender === 'male' ? 'man' : 'NPC';
                const shortcut = shortcutOf(r.faction);
                const race = r.race ? `<b>${escape(raceName(r.race))}</b> ` : '';
                let lead = shortcut ? `${race}<b>${SHORTCUTS[shortcut][1]}</b>${r.gender ? ` (${noun})` : ''}` : r.race ? `${race}${noun}` : r.gender ? `<b>${noun}</b>` : noun;
                const parts = [];
                if (r.faction && !shortcut) parts.push(`in <b>${escape(factionName(r.faction))}</b>`);
                if (r.actor_class) parts.push(`with the class <b>${escape(r.actor_class)}</b>`);
                if (r.plugin) parts.push(r.local_formid ? `made by record <b>${escape(r.local_formid)}</b> of <b>${escape(r.plugin)}</b>` : `from the mod <b>${escape(r.plugin)}</b>`);
                return lead + (parts.length ? ' ' + parts.join(' ') : '');
            };
            const plain = html => html.replace(/<[^>]*>/g, '').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'");
            const capital = text => text.charAt(0).toUpperCase() + text.slice(1);
            const autoLabel = r => capital(plain(who(r))).replace(/^NPC from the mod /, 'Mod: ').slice(0, 100);
            const sentence = r => `When a new ${who(r)} appears <span class="pr-arrow" aria-hidden="true">→</span> give them <b class="pr-target">${escape(r.profile_id ? profileName(r.profile_id) : '…')}</b>`;

            const toast = (text, undo = null) => {
                dialog.querySelector('.pr-toast')?.remove();
                clearTimeout(toastTimer);
                const box = document.createElement('div');
                box.className = 'pr-toast';
                box.setAttribute('role', 'status');
                box.innerHTML = `<span>${escape(text)}</span>${undo ? '<button type="button" class="btn-base btn-secondary">Undo</button>' : ''}`;
                if (undo) box.querySelector('button').addEventListener('click', () => { box.remove(); undo(); });
                dialog.append(box);
                toastTimer = setTimeout(() => box.remove(), 8000);
            };
            // A small confirmation inside the dialog; resolves true when the person confirms.
            const confirmBox = (html, yes, danger = false) => new Promise(resolve => {
                const box = document.createElement('dialog');
                box.className = 'pr-confirm';
                box.innerHTML = `${html}<div class="pr-confirm-actions"><button type="button" class="btn-base btn-secondary" data-no>Cancel</button><button type="button" class="btn-base ${danger ? 'btn-danger' : 'btn-primary'}" data-yes>${escape(yes)}</button></div>`;
                chimFrameDialog(box, {foot: box.querySelector('.pr-confirm-actions'), cancel: box.querySelector('[data-no]')});
                dialog.append(box);
                box.addEventListener('close', () => { box.remove(); resolve(box.returnValue === 'yes'); });
                box.querySelector('[data-no]').addEventListener('click', () => box.close('no'));
                box.querySelector('[data-yes]').addEventListener('click', () => box.close('yes'));
                box.showModal();
            });

            const dirty = () => {
                if (!ed) return false;
                if (!ed.base) return hasCondition(ed.draft) || ed.draft.profile_id !== null;
                const now = resolved();
                return FIELDS.some(k => now[k] !== ed.base[k]);
            };
            leaveCheck = (quiet = false) => !dirty() || (!quiet && window.confirm('Discard your changes to this rule?'));
            const resolved = () => ({...ed.draft, label: ed.labelAuto || !ed.draft.label.trim() ? autoLabel(ed.draft) : ed.draft.label.trim()});

            // Reads everything the dialog shows. Profile and follower reads failing leave their parts plain.
            const load = async () => {
                const [ruleList, profileList, choiceList, followerItem] = await Promise.all([
                    api('/npc-profile-rule?' + new URLSearchParams({limit: '128', order: '-priority'})),
                    api('/profile?' + new URLSearchParams({limit: '500', order: 'label'})).catch(() => ({items: []})),
                    api('/npc-profile-rule/choices').catch(() => null),
                    api('/config/' + FOLLOWER_KEY).catch(() => null),
                ]);
                rules = ruleList.items;
                profiles = profileList.items.map(p => ({id: p.id, label: p.label || 'Profile #' + p.id}));
                if (choiceList) choices = choiceList;
                if (followerItem) follower = {value: followerItem.item.value ?? null, present: followerItem.item.source === 'global'};
                await counts();
            };
            const counts = async () => {
                try {
                    const result = await api('/npc-profile-rule/preview', {}, 'POST', true);
                    decides = result.decides; known = result.known;
                } catch { decides = {}; known = 0; }
            };

            const openRule = rule => {
                const base = rule ? Object.fromEntries(FIELDS.map(k => [k, rule[k]])) : null;
                // A new rule, in either mode, starts above every existing rule, so a rule the user adds wins over older ones
                // (including the Followers starter rule) until they move it.
                const draft = {...blank(), ...(rule ? {} : {priority: Math.max(0, ...rules.map(r => r.priority)) + 10}), ...(rule ?? {})};
                ed = {base, draft, labelAuto: !rule || rule.label === autoLabel(draft), errors: {}, preview: null};
                ed.kind = kindOf(draft);
                schedulePreview();
            };
            const kindOf = r => {
                if (r.faction) return shortcutOf(r.faction) ?? 'faction';
                if (r.race) return 'race';
                if (r.plugin) return 'mod';
                return r.gender ? 'everyone' : '';
            };
            const startNew = (example = null) => {
                view = 'new'; selected = null; phoneDetail = true;
                openRule(null);
                if (example) {
                    ed.draft.faction = choices.shortcuts[example.key];
                    ed.draft.profile_id = profiles.find(p => example.profile.test(p.label))?.id ?? null;
                    ed.kind = example.key;
                    schedulePreview();
                }
                render();
            };
            const select = id => {
                const rule = rules.find(r => r.id === id);
                if (!rule) return;
                view = 'rule'; selected = id; phoneDetail = true;
                openRule(rule);
                render();
            };

            const ladderHtml = () => {
                const list = ordered();
                const ties = id => mode === 'advanced' && list.some(o => o.id !== id && o.enabled && o.priority === list.find(r => r.id === id).priority);
                return `<aside class="pb-ladder" aria-label="The order new NPCs are checked in">
                    <div class="pr-fixed"><div class="pr-fixed-main"><p>While Following You</p><p class="pr-dim">They use this profile until they leave your party. Works for any follower the game counts as your teammate, mod followers included</p></div>
                        <select data-follower aria-label="Follower profile"${busy ? ' disabled' : ''}><option value="">Their own profile</option>${profiles.map(p => `<option value="${p.id}"${p.id === follower.value ? ' selected' : ''}>${escape(p.label)}</option>`).join('')}</select></div>
                    <p class="pr-once">Rules run once, when you first meet an NPC.</p>
                    <p class="pb-node pb-start">A new NPC appears</p>
                    ${list.length ? `<ol class="pb-steps">${list.map((r, i) => {
                        const custom = r.label !== autoLabel(r);
                        const count = r.enabled ? decides[r.id] : null;
                        return `<li class="pb-step${r.id === selected && view === 'rule' ? ' is-current' : ''}${r.enabled ? '' : ' is-off'}" data-id="${r.id}" draggable="${busy ? 'false' : 'true'}">
                            <button type="button" class="pb-step-main" data-pick aria-current="${r.id === selected && view === 'rule'}">
                                <span class="pb-num" title="${mode === 'advanced' ? 'Priority' : 'Step'}">${mode === 'advanced' ? r.priority : i + 1}</span>
                                <span class="pb-step-text"><span>${escape(capital(plain(who(r))))}?</span> <span class="pr-arrow" aria-hidden="true">→</span> <b class="pr-target">${escape(profileName(r.profile_id))}</b>
                                ${basicFits(r) ? '' : ' <span class="pr-pill">Exact conditions</span>'}${ties(r.id) ? ` <span class="pr-pill" data-tone="warn" title="Another rule has the same priority; the older rule is checked first">Tie · #${r.id}</span>` : ''}
                                <span class="pb-facts">${custom ? escape(r.label) + ' · ' : ''}${!r.enabled ? 'Off' : count === undefined || count === null ? 'catches new NPCs' : `catches ${count} NPC${count === 1 ? '' : 's'} now`}</span></span>
                            </button>
                            <label class="chim-switch pr-switch" title="${r.enabled ? 'On' : 'Off'}"><input type="checkbox" role="switch" data-toggle${r.enabled ? ' checked' : ''}${busy ? ' disabled' : ''} aria-label="${escape(r.label)} is on"><span aria-hidden="true"></span></label>
                            <details class="pr-more"><summary aria-label="More for ${escape(r.label)}">⋯</summary><div class="pr-menu">
                                <button type="button" data-dup>Duplicate</button><button type="button" data-up${i === 0 ? ' disabled' : ''}>Move up</button><button type="button" data-down${i === list.length - 1 ? ' disabled' : ''}>Move down</button>
                                <button type="button" data-toggle-menu>${r.enabled ? 'Turn off' : 'Turn on'}</button><button type="button" class="pr-danger" data-del>Delete…</button></div></details>
                        </li>`;
                    }).join('')}</ol>` : '<p class="pb-none">No rules yet</p>'}
                    <button type="button" class="btn-base btn-secondary pb-add" data-new${busy || rules.length >= 128 ? ' disabled' : ''}>+ Add a rule</button>
                    <p class="pb-node pb-end">Otherwise <span class="pr-arrow" aria-hidden="true">→</span> <b>Global</b> <span class="pr-dim">(your defaults)</span></p>
                    ${rules.length ? `<button type="button" class="btn-base btn-secondary pb-apply" data-apply${busy ? ' disabled' : ''}>Apply to existing NPCs…</button>` : ''}
                </aside>`;
            };

            const profileOptions = selectedId => `<option value="">Choose a profile…</option>${profiles.map(p => `<option value="${p.id}"${p.id === selectedId ? ' selected' : ''}>${escape(p.label)}</option>`).join('')}`;
            const errorClass = key => ed.errors[key] ? ' class="pr-field-error" aria-invalid="true"' : '';
            const basicHtml = () => {
                const d = ed.draft;
                if (!basicFits(d)) {
                    return `<p class="pr-note"><span class="pr-pill">Exact conditions</span> This rule uses conditions Basic cannot show, such as a class or a record ID. <button type="button" class="btn-linklike" data-go-advanced>Switch to Advanced</button> to change them. You can still change the profile here.</p>
                        <p class="pr-sentence" data-sentence>${sentence(d)}</p>
                        <div class="pr-madlib"><span>Give them</span><select data-profile aria-label="Profile"${errorClass('profile')}>${profileOptions(d.profile_id)}</select></div>`;
                }
                const kinds = [...Object.entries(SHORTCUTS).filter(([k]) => choices.shortcuts[k]).map(([k, [label]]) => [k, label]),
                    ['race', 'People of a race…'], ['faction', 'Members of a faction…'], ['mod', 'NPCs from a mod…'], ['everyone', 'Anyone (choose women or men)']];
                const races = [...choices.races];
                if (d.race && !races.some(r => same(r.value, d.race))) races.unshift({value: d.race, count: 0});
                const plugins = [...choices.plugins];
                if (d.plugin && !plugins.some(p => same(p.value, d.plugin))) plugins.unshift({value: d.plugin, count: 0});
                return `<div class="pr-madlib">
                        <span>When a new</span>
                        <select data-kind aria-label="Who"${ed.errors.who && !ed.kind ? ' class="pr-field-error" aria-invalid="true"' : ''}><option value="">choose who…</option>${kinds.map(([k, label]) => `<option value="${k}"${k === ed.kind ? ' selected' : ''}>${escape(label)}</option>`).join('')}</select>
                        ${ed.kind === 'race' ? `<select data-race aria-label="Race"${errorClass('who')}><option value="">choose a race…</option>${races.map(r => `<option value="${escape(r.value)}"${same(r.value, d.race) ? ' selected' : ''}>${escape(raceName(r.value))}${r.count ? ` (${r.count})` : ''}</option>`).join('')}</select>` : ''}
                        ${ed.kind === 'faction' ? `<input data-faction aria-label="Faction" list="pr-factions" autocomplete="off" maxlength="255" value="${escape(d.faction ? factionName(d.faction) : '')}" placeholder="type a faction name"${errorClass('who')}>` : ''}
                        ${ed.kind === 'mod' ? `<select data-plugin aria-label="Mod"${errorClass('who')}><option value="">choose a mod…</option>${plugins.map(p => `<option value="${escape(p.value)}"${same(p.value, d.plugin) ? ' selected' : ''}>${escape(p.value)}${p.count ? ` (${p.count})` : ''}</option>`).join('')}</select>` : ''}
                        <span>appears, give them</span>
                        <select data-profile aria-label="Profile"${errorClass('profile')}>${profileOptions(d.profile_id)}</select>
                    </div>
                    ${ed.kind === 'followers' ? '<p class="pr-dim pr-small">Possible followers are the NPCs in the game\'s potential follower faction. A mod follower is caught only if its mod adds it to that faction. For anyone following you now, use <i>While Following You</i> at the top.</p>' : ''}
                    <div class="pr-only"><span class="pr-dim">Only</span><span class="pr-seg" role="group" aria-label="Only">${[['', 'Anyone'], ['female', 'Women'], ['male', 'Men']].map(([v, l]) => `<button type="button" class="btn-base btn-secondary" data-gender="${v}" aria-pressed="${(d.gender ?? '') === v}">${l}</button>`).join('')}</span></div>`;
            };
            const advancedHtml = () => {
                const d = ed.draft;
                const v = k => escape(d[k] ?? '');
                return `<fieldset class="pr-exact"><legend>Exact conditions: every filled field must match</legend>
                    <label class="pr-field"><span>Name <small>made from the rule unless you type one</small></span><input data-f="label" maxlength="100" value="${ed.labelAuto ? '' : v('label')}" placeholder="${escape(autoLabel(d))}"></label>
                    <label class="pr-field"><span>Give them</span><select data-profile${errorClass('profile')}>${profileOptions(d.profile_id)}</select></label>
                    <label class="pr-field"><span>Race ID <small>as the game sends it, like NordRace</small></span><input data-f="race" list="pr-races" maxlength="128" value="${v('race')}"></label>
                    <label class="pr-field"><span>Gender</span><select data-f="gender"><option value="">Any</option><option value="female"${d.gender === 'female' ? ' selected' : ''}>Female</option><option value="male"${d.gender === 'male' ? ' selected' : ''}>Male</option></select></label>
                    <label class="pr-field"><span>Class <small>the name the game shows, in your game's language</small></span><input data-f="actor_class" list="pr-classes" maxlength="128" value="${v('actor_class')}"></label>
                    <label class="pr-field"><span>Faction <small>a name, or Plugin.esm|LocalID</small></span><input data-f="faction" list="pr-factions" maxlength="255" value="${v('faction')}"></label>
                    <label class="pr-field"><span>Mod plugin file <small>the plugin that owns the NPC's base record</small></span><input data-f="plugin" list="pr-plugins" maxlength="255" value="${v('plugin')}" placeholder="Skyrim.esm"${errorClass('plugin')}></label>
                    <label class="pr-field"><span>Record ID <small>hex within that plugin, no load-order prefix</small></span><input data-f="local_formid" maxlength="8" value="${v('local_formid')}" placeholder="0001A696"${errorClass('formid')}></label>
                    <label class="pr-field"><span>Priority <small>higher is checked first</small></span><input data-f="priority" type="number" step="1" min="-2147483648" max="2147483647" value="${v('priority')}"></label>
                    <label class="pr-check"><input type="checkbox" data-f="enabled"${d.enabled ? ' checked' : ''}> Rule is on</label>
                    <p class="pr-dim pr-tie">When two rules have the same priority, the older rule (lower ID) is checked first.</p>
                </fieldset>
                <datalist id="pr-races">${choices.races.map(r => `<option value="${escape(r.value)}">${escape(raceName(r.value))}</option>`).join('')}</datalist>
                <datalist id="pr-classes">${choices.classes.map(c => `<option value="${escape(c.value)}">`).join('')}</datalist>
                <datalist id="pr-plugins">${choices.plugins.map(p => `<option value="${escape(p.value)}">`).join('')}</datalist>`;
            };
            const previewHtml = () => {
                if (!hasCondition(ed.draft)) return '<p class="pr-who">Choose who this rule is for to see who it catches.</p>';
                const p = ed.preview;
                if (!p) return '<p class="pr-who">Checking the NPCs you have met…</p>';
                if (p.error) return `<p class="pr-who">${escape(p.error)}</p>`;
                const names = p.sample.map(escape).join(', ') + (p.matches > p.sample.length ? ` and ${p.matches - p.sample.length} more` : '');
                return `<p class="pr-count"${p.matches ? '' : ' data-zero'}>This catches <b>${p.matches}</b> of the ${known} NPCs you have met${p.matches ? '' : '. New NPCs can still match'}</p>
                    ${p.matches ? `<p class="pr-who">${names}</p>` : ''}
                    ${p.taken_by.length ? `<p class="pr-lost">A rule above takes ${p.matches - p.decides} of them: ${p.taken_by.map(t => `${escape(t.label)} (${t.count})`).join(', ')}. ${mode === 'basic' ? 'Move this rule up to give them this profile.' : 'Raise the priority to give them this profile.'}</p>` : p.matches ? '<p class="pr-who">No rule above takes any of them.</p>' : ''}
                    <p class="pr-dim pr-small">Only NPCs you meet from now on get it. NPCs you already met keep their profile unless you use <i>Apply to existing NPCs</i>.</p>`;
            };

            const detailHtml = () => {
                const back = '<button type="button" class="btn-linklike pb-back" data-back>← All rules</button>';
                if (view === 'start') {
                    const cards = EXAMPLES.filter(x => choices.shortcuts[x.key]);
                    return `<section class="pb-detail" aria-label="Get started">${back}<h3>Give kinds of NPCs their own profile</h3>
                        <p class="pr-lead">Right now every new NPC gets your Global settings. Add a rule and the next matching NPC you meet starts with that profile instead.</p>
                        <ul class="pr-tiles">${cards.map(x => `<li class="pr-tile"><h4>${escape(x.title)}</h4><p>${escape(x.hint)}</p><p class="pr-dim">${examples[x.key] === undefined ? 'Counting…' : `Would catch ${examples[x.key]} of the NPCs you have met`}</p><button type="button" class="btn-base btn-primary" data-example="${x.key}"${busy ? ' disabled' : ''}>Use this</button></li>`).join('')}
                        <li class="pr-tile"><h4>Something else</h4><p>A race, a faction or the NPCs of one mod.</p><button type="button" class="btn-base btn-secondary" data-new${busy ? ' disabled' : ''}>Blank rule</button></li></ul>
                        <p class="pr-dim">An NPC no rule matches gets your Global settings.</p></section>`;
                }
                if (view === 'apply') return applyHtml(back);
                const list = ordered();
                const index = list.findIndex(r => r.id === selected);
                return `<section class="pb-detail" aria-label="Rule">${back}
                    <div class="pb-detail-head"><h3>${view === 'new' ? 'New rule' : `Step ${index + 1} <span class="pr-dim">of ${list.length}</span>`}</h3><span class="pr-dirty" data-dirty>${dirty() && view === 'rule' ? 'Unsaved changes' : ''}</span></div>
                    <div class="pb-form" data-form>${mode === 'basic' ? basicHtml() : advancedHtml()}
                        <p class="pr-error" role="alert" data-errors>${Object.values(ed.errors).filter(Boolean).map(escape).join(' ')}</p>
                        ${mode === 'advanced' ? `<p class="pr-sentence" data-sentence>${hasCondition(ed.draft) ? sentence(ed.draft) : 'When a new … appears → give them …'}</p>` : ''}
                        <h4 class="pr-sub">Who it catches now</h4><div class="pr-preview" data-preview aria-live="polite">${previewHtml()}</div>
                        <datalist id="pr-factions">${choices.factions.map(f => `<option value="${escape(f.name)}">${escape(f.key)} · ${f.members}</option>`).join('')}</datalist>
                    </div>
                    <div class="pb-bar"><span class="pr-dim">${view === 'new' ? (mode === 'basic' ? 'It goes to the top of the list.' : '') : ''}</span>
                        <button type="button" class="btn-base btn-secondary" data-revert${busy ? ' disabled' : ''}>${view === 'new' ? 'Cancel' : 'Undo changes'}</button>
                        <button type="button" class="btn-base btn-primary" data-save${busy ? ' disabled' : ''}>${view === 'new' ? 'Add rule' : 'Save'}</button></div>
                </section>`;
            };

            const applyHtml = back => {
                const a = apply;
                const head = `<section class="pb-detail" aria-label="Apply to existing NPCs">${back}<h3>Apply to NPCs you already met</h3>
                    <p class="pr-lead">Rules never change these by themselves. This is exactly what would change if you run your rules once now.</p>`;
                if (a.result) {
                    const reasons = {changed: 'changed since the list', locked: 'locked', rules_changed: 'the rules now choose something else', missing: 'no longer exists'};
                    const skipped = a.result.skipped;
                    return `${head}<p class="pr-count">${a.result.undo ? 'Put back' : 'Changed'} <b>${a.result.changed.length}</b> NPC${a.result.changed.length === 1 ? '' : 's'}.</p>
                        ${skipped.length ? `<p class="pr-lost">${skipped.length} left alone: ${skipped.map(s => `${escape(s.name ?? '#' + s.character_id)} (${reasons[s.reason] ?? s.reason})`).join(', ')}.</p>` : ''}
                        <div class="pb-bar">${!a.result.undo && a.result.changed.length ? `<button type="button" class="btn-base btn-secondary" data-undo-apply${busy ? ' disabled' : ''}>Undo</button>` : ''}<button type="button" class="btn-base btn-primary" data-back>Done</button></div></section>`;
                }
                if (!a.list) return `${head}<p role="status">${a.error ? escape(a.error) : 'Checking the NPCs you have met…'}</p></section>`;
                const l = a.list;
                return `${head}<label class="pr-check"><input type="checkbox" data-include${l.include_assigned ? ' checked' : ''}${busy ? ' disabled' : ''}> Also change NPCs that already have a profile (${l.assigned})</label>
                    <p class="pr-dim pr-small">CHIM cannot tell a profile a rule gave from one you picked by hand, so check the list before you include them.</p>
                    ${l.items.length ? `<div class="pr-plan-wrap"><table class="pr-plan"><thead><tr><th>NPC</th><th>Now</th><th>Gets</th><th>Rule</th></tr></thead><tbody>${l.items.map(x => `<tr><td>${escape(x.name)}</td><td class="pr-from">${escape(profileName(x.profile_id))}</td><td class="pr-to">${escape(profileName(x.new_profile_id))}</td><td>${escape(x.rule_label)}</td></tr>`).join('')}</tbody></table></div>` : '<p>Nothing would change.</p>'}
                    ${l.total > l.items.length ? `<p class="pr-note">Showing the first ${l.items.length} of ${l.total}. Run this again afterwards for the rest.</p>` : ''}
                    ${l.locked_total ? `<p class="pr-dim pr-small">Skipped, because their profile is locked: ${l.locked.slice(0, 20).map(x => escape(x.name)).join(', ')}${l.locked_total > 20 ? ` and ${l.locked_total - 20} more` : ''}.</p>` : ''}
                    <p class="pr-dim pr-small">The follower profile and each NPC's own settings stay as they are.</p>
                    <div class="pb-bar"><button type="button" class="btn-base btn-secondary" data-back>Cancel</button><button type="button" class="btn-base btn-primary" data-go${l.items.length && !busy ? '' : ' disabled'}>Change ${l.items.length} NPC${l.items.length === 1 ? '' : 's'}</button></div></section>`;
            };

            const render = () => {
                if (!live()) return;
                dialog.querySelectorAll('[data-mode]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.mode === mode)));
                const focused = document.activeElement && root.contains(document.activeElement) ? focusKey(document.activeElement) : null;
                root.innerHTML = `<div class="pb-split${phoneDetail ? ' is-detail' : ''}">${ladderHtml()}${detailHtml()}</div>`;
                if (focused) root.querySelector(focused)?.focus();
            };
            const focusKey = el => {
                const id = el.closest('[data-id]')?.dataset.id;
                const attr = [...el.attributes].find(a => a.name.startsWith('data-') && a.name !== 'data-id');
                if (!attr) return null;
                const own = attr.value ? `[${attr.name}="${CSS.escape(attr.value)}"]` : `[${attr.name}]`;
                return id ? `[data-id="${id}"] ${own}` : own;
            };
            // Refreshes the parts of the editor that follow the draft, without redrawing the field being typed in.
            const refresh = () => {
                const marker = root.querySelector('[data-dirty]');
                if (marker) marker.textContent = dirty() && view === 'rule' ? 'Unsaved changes' : '';
                const words = root.querySelector('[data-sentence]');
                if (words) words.innerHTML = hasCondition(ed.draft) ? sentence(ed.draft) : 'When a new … appears → give them …';
                const preview = root.querySelector('[data-preview]');
                if (preview) preview.innerHTML = previewHtml();
                const label = root.querySelector('[data-f="label"]');
                if (label) label.placeholder = autoLabel(ed.draft);
            };
            const schedulePreview = () => {
                clearTimeout(previewTimer);
                if (!ed || !hasCondition(ed.draft)) { if (ed) ed.preview = null; return; }
                const sequence = ++previewSequence;
                const draft = Object.fromEntries(['id', ...FIELDS].map(k => [k, k === 'id' ? (view === 'new' ? null : ed.draft.id) : ed.draft[k]]));
                draft.label = resolved().label;
                // A new rule in Basic goes to the top, so its preview checks it first too.
                if (view === 'new' && mode === 'basic') draft.priority = Math.max(0, ...rules.map(r => r.priority)) + 10;
                previewTimer = setTimeout(async () => {
                    let preview;
                    try { preview = (await api('/npc-profile-rule/preview', {draft}, 'POST', true)).draft; } catch (error) { preview = {error: error.status === 400 ? error.message : 'The preview is not available right now.'}; }
                    if (!live() || sequence !== previewSequence || !ed) return;
                    ed.preview = preview;
                    refresh();
                }, 250);
            };
            const changed = (redraw = false) => {
                if (ed.errors.who || ed.errors.profile || ed.errors.plugin || ed.errors.formid) { ed.errors = {}; redraw = true; }
                schedulePreview();
                if (redraw) render(); else refresh();
            };

            // Plain-language checks, the same rules the server enforces, said before saving.
            const validate = () => {
                const d = ed.draft;
                ed.errors = {};
                if (!hasCondition(d)) ed.errors.who = mode === 'basic' ? 'Choose who this rule is for.' : 'Fill at least one of race, gender, class, faction or mod.';
                else if (mode === 'basic' && ed.kind === 'everyone' && !d.gender) ed.errors.who = 'Choose women or men, or a narrower "who".';
                if (!d.profile_id) ed.errors.profile = 'Choose the profile they should get.';
                if (d.local_formid && !/^[0-9a-f]{1,8}$/i.test(d.local_formid)) ed.errors.formid = 'The record ID is hexadecimal, like 0001A696.';
                if (d.local_formid && !d.plugin) ed.errors.plugin = 'A record ID needs its mod plugin file.';
                if (!Number.isInteger(d.priority)) ed.errors.priority = 'Priority must be a whole number.';
                return !Object.values(ed.errors).some(Boolean);
            };

            // Runs one write, keeping the dialog unusable for others meanwhile, then reads the list again.
            const write = async (work, done = null) => {
                if (busy) return;
                busy = true; render();
                try {
                    const message = await work();
                    if (!live()) return;
                    busy = false;
                    if (done) done();
                    render();
                    if (message) toast(...[].concat(message));
                } catch (error) {
                    if (!live()) return;
                    busy = false;
                    await load().catch(() => {});
                    if (ed && view === 'rule' && !rules.some(r => r.id === selected)) { view = rules.length ? 'rule' : 'start'; selected = ordered()[0]?.id ?? null; if (selected) openRule(rules.find(r => r.id === selected)); }
                    render();
                    toast(error.status && error.status < 500 ? error.message : 'Could not confirm that change. The list was read again; check it before trying again.');
                }
            };
            const reorder = async ids => {
                const byId = Object.fromEntries(rules.map(r => [r.id, r]));
                const result = await api('/npc-profile-rule/order', {rules: ids.map(id => ({id, priority: byId[id].priority}))}, 'POST', true);
                for (const {id, priority} of result.rules) byId[id].priority = priority;
            };
            const move = (id, to) => {
                const ids = ordered().map(r => r.id);
                const from = ids.indexOf(id);
                if (from < 0 || to < 0 || to >= ids.length || from === to) return;
                if (view === 'rule' && dirty() && !leaveCheck()) return;
                ids.splice(to, 0, ids.splice(from, 1)[0]);
                write(async () => { await reorder(ids); await counts(); return `Moved to step ${to + 1}.`; }, () => { if (ed && view === 'rule') openRule(rules.find(r => r.id === selected)); });
            };
            const reload = async keep => {
                await load();
                if (keep && rules.some(r => r.id === keep)) { view = 'rule'; selected = keep; openRule(rules.find(r => r.id === keep)); }
                else if (rules.length) { view = 'rule'; selected = ordered()[0].id; openRule(rules.find(r => r.id === selected)); }
                else { view = 'start'; selected = null; ed = null; loadExamples(); }
            };
            const loadExamples = () => {
                examples = {};
                for (const x of EXAMPLES.filter(e => choices.shortcuts[e.key])) {
                    api('/npc-profile-rule/preview', {draft: {faction: choices.shortcuts[x.key]}}, 'POST', true)
                        .then(result => { examples[x.key] = result.draft.matches; })
                        .catch(() => { examples[x.key] = 0; })
                        .finally(() => { if (live() && view === 'start') render(); });
                }
            };
            const values = rule => Object.fromEntries(FIELDS.map(k => [k, rule[k]]));

            const save = () => {
                if (!validate()) { render(); return; }
                const rule = resolved();
                if (view === 'new') {
                    if (mode === 'basic') rule.priority = Math.max(0, ...rules.map(r => r.priority)) + 10;
                    write(async () => {
                        const {item} = await api('/npc-profile-rule', values(rule), 'POST');
                        rules.push(item);
                        if (mode === 'basic') await reorder([item.id, ...ordered().filter(r => r.id !== item.id).map(r => r.id)]);
                        await reload(item.id);
                        return `Added "${item.label}". It applies to NPCs you meet from now on.`;
                    });
                    return;
                }
                const changes = Object.fromEntries(FIELDS.filter(k => rule[k] !== ed.base[k]).map(k => [k, rule[k]]));
                if (!Object.keys(changes).length) { toast('No changes to save.'); return; }
                write(async () => {
                    const {item} = await api('/npc-profile-rule/' + selected, changes, 'PATCH');
                    await reload(item.id);
                    return `Saved "${item.label}". It applies to NPCs you meet from now on.`;
                });
            };
            const remove = async rule => {
                if (!await confirmBox(`<h3 class="chim-keep-case">Delete "${escape(rule.label)}"?</h3><p>New NPCs it would catch go to the next rule that fits, or Global. NPCs who already got <b>${escape(profileName(rule.profile_id))}</b> keep it.</p>`, 'Delete', true)) return;
                const saved = values(rule);
                write(async () => {
                    await api('/npc-profile-rule/' + rule.id + '/reviewed', {expected: saved}, 'DELETE');
                    ed = null;
                    await reload(null);
                    return [`Deleted "${rule.label}".`, () => write(async () => {
                        const {item} = await api('/npc-profile-rule', saved, 'POST');
                        await reload(item.id);
                        return `Put "${item.label}" back.`;
                    })];
                });
            };
            const openApply = includeAssigned => {
                view = 'apply'; phoneDetail = true; selected = null; ed = null;
                apply = {list: null, result: null, error: null, include: includeAssigned};
                render();
                api('/npc-profile-rule/apply-preview', {include_assigned: includeAssigned}, 'POST', true)
                    .then(list => { if (live() && apply && view === 'apply') { apply.list = list; render(); } })
                    .catch(error => { if (live() && apply) { apply.error = error.message; render(); } });
            };
            const runApply = async () => {
                const list = apply.list;
                const n = list.items.length;
                const rows = list.items.map(x => `<li>${escape(x.name)}: ${escape(profileName(x.profile_id))} → <b>${escape(profileName(x.new_profile_id))}</b></li>`).join('');
                if (!await confirmBox(`<h3 class="chim-keep-case">Change ${n} NPC${n === 1 ? '' : 's'}?</h3><p>They get the profile the rules choose. Locked NPCs, the follower profile and each NPC's own settings are not touched. You can undo this right after.</p><ul class="pr-confirm-list">${rows}</ul>`, `Change ${n} NPC${n === 1 ? '' : 's'}`)) return;
                write(async () => {
                    const result = await api('/npc-profile-rule/apply', {rows: list.items.map(x => ({character_id: x.character_id, expected_profile_id: x.profile_id, profile_id: x.new_profile_id}))}, 'POST', true);
                    apply.result = {...result, undo: false};
                    await counts();
                    return [`Changed ${result.changed.length} NPC${result.changed.length === 1 ? '' : 's'}.`, result.changed.length ? () => undoApply(result.changed) : null];
                });
            };
            const undoApply = (done = apply?.result?.changed ?? []) => {
                if (!done.length || !leaveCheck()) return;
                write(async () => {
                    const result = await api('/npc-profile-rule/apply', {undo: true, rows: done.map(x => ({character_id: x.character_id, expected_profile_id: x.profile_id, profile_id: x.old_profile_id}))}, 'POST', true);
                    apply = {list: null, error: null, include: apply?.include ?? false, result: {...result, undo: true}};
                    view = 'apply'; phoneDetail = true; selected = null; ed = null;
                    await counts();
                    return `Put back ${result.changed.length} NPC${result.changed.length === 1 ? '' : 's'}.${result.skipped.length ? ` ${result.skipped.length} had changed since, so they were left alone.` : ''}`;
                });
            };
            const setFollower = value => {
                const next = value ? Number(value) : null;
                write(async () => {
                    const body = next === null ? {present: false, expected: {present: follower.present, value: follower.value}} : {present: true, value: next, expected: {present: follower.present, value: follower.value}};
                    const {item} = await api('/config/' + FOLLOWER_KEY, body, 'PATCH');
                    follower = {value: item.value ?? null, present: item.source === 'global'};
                    return next === null ? 'Followers keep their own profile.' : `Followers use ${profileName(next)} while they follow you.`;
                });
            };
            const close = () => {
                if (busy) return;
                if (!leaveCheck()) return;
                dialog.close();
                dialog.remove();
                dialog = null;
                leaveCheck = () => true;
                button.focus();
            };

            dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
            dialog.addEventListener('click', event => {
                const t = event.target.closest('button, [data-pick]');
                dialog.querySelectorAll('details.pr-more[open]').forEach(d => { if (!d.contains(event.target)) d.open = false; });
                if (!t || t.closest('dialog') !== dialog) return;
                const id = Number(t.closest('[data-id]')?.dataset.id);
                const rule = rules.find(r => r.id === id);
                if (t.matches('[data-close]')) close();
                else if (t.matches('[data-mode]')) {
                    if (t.dataset.mode === mode) return;
                    mode = t.dataset.mode;
                    try { localStorage.setItem(MODE_KEY, mode); } catch { /* not remembered */ }
                    if (ed) ed.errors = {};
                    render();
                } else if (busy) return;
                else if (t.matches('[data-pick]')) { if (id !== selected || view !== 'rule') { if (leaveCheck()) select(id); } else { phoneDetail = true; render(); } }
                else if (t.matches('[data-new]')) { if (leaveCheck()) startNew(); }
                else if (t.matches('[data-example]')) startNew(EXAMPLES.find(x => x.key === t.dataset.example));
                else if (t.matches('[data-apply]')) { if (leaveCheck()) openApply(false); }
                else if (t.matches('[data-back]')) {
                    if (view === 'new' && !leaveCheck()) return;
                    phoneDetail = false;
                    if (view === 'apply' || view === 'new') { if (rules.length) select(selected ?? ordered()[0].id); else { view = 'start'; ed = null; loadExamples(); } phoneDetail = false; }
                    render();
                } else if (t.matches('[data-revert]')) {
                    if (view === 'new') { if (rules.length) select(ordered()[0].id); else { view = 'start'; ed = null; } phoneDetail = false; render(); }
                    else { openRule(rules.find(r => r.id === selected)); render(); }
                } else if (t.matches('[data-save]')) save();
                else if (t.matches('[data-go-advanced]')) { mode = 'advanced'; try { localStorage.setItem(MODE_KEY, mode); } catch { /* not remembered */ } render(); }
                else if (t.matches('[data-gender]') && ed) { ed.draft.gender = t.dataset.gender || null; if (!ed.kind && ed.draft.gender) ed.kind = 'everyone'; changed(true); }
                else if (t.matches('[data-go]')) runApply();
                else if (t.matches('[data-undo-apply]')) undoApply();
                else if (rule && t.matches('[data-toggle-menu], [data-dup]') && !leaveCheck()) return;
                else if (rule && t.matches('[data-up], [data-down]')) move(id, ordered().findIndex(r => r.id === id) + (t.matches('[data-up]') ? -1 : 1));
                else if (rule && t.matches('[data-toggle-menu]')) write(async () => { await api('/npc-profile-rule/' + id, {enabled: !rule.enabled}, 'PATCH'); await reload(selected ?? id); return `"${rule.label}" is ${rule.enabled ? 'off' : 'on'}.`; });
                else if (rule && t.matches('[data-dup]')) write(async () => {
                    const copy = {...values(rule), label: (rule.label + ' (copy)').slice(0, 100)};
                    const {item} = await api('/npc-profile-rule', copy, 'POST');
                    rules.push(item);
                    if (mode === 'basic') {
                        const ids = ordered().map(r => r.id).filter(x => x !== item.id);
                        ids.splice(ids.indexOf(id) + 1, 0, item.id);
                        await reorder(ids);
                    }
                    await reload(item.id);
                    return `Duplicated "${rule.label}".`;
                });
                else if (rule && t.matches('[data-del]')) remove(rule);
            });
            dialog.addEventListener('change', event => {
                const t = event.target;
                if (t.closest('dialog') !== dialog || busy) return;
                const id = Number(t.closest('[data-id]')?.dataset.id);
                const rule = rules.find(r => r.id === id);
                if (t.matches('[data-toggle]') && rule) {
                    if (!leaveCheck()) { t.checked = !t.checked; return; }
                    write(async () => { await api('/npc-profile-rule/' + id, {enabled: t.checked}, 'PATCH'); await reload(view === 'rule' ? selected : null); return `"${rule.label}" is ${t.checked ? 'on' : 'off'}.`; });
                    return;
                }
                if (t.matches('[data-follower]')) { setFollower(t.value); return; }
                if (t.matches('[data-include]')) { openApply(t.checked); return; }
                if (!ed) return;
                const d = ed.draft;
                if (t.matches('[data-kind]')) {
                    ed.kind = t.value;
                    d.race = d.faction = d.plugin = null;
                    if (SHORTCUTS[t.value]) d.faction = choices.shortcuts[t.value];
                    changed(true);
                } else if (t.matches('[data-race]')) { d.race = t.value || null; changed(true); }
                else if (t.matches('[data-plugin]')) { d.plugin = t.value || null; changed(true); }
                else if (t.matches('[data-profile]')) { d.profile_id = t.value ? Number(t.value) : null; changed(); }
                else if (t.matches('[data-f="enabled"]')) { d.enabled = t.checked; changed(); }
                else if (t.matches('select[data-f]')) { d[t.dataset.f] = t.value || null; changed(); }
            });
            dialog.addEventListener('input', event => {
                const t = event.target;
                if (!ed || busy || t.closest('dialog') !== dialog) return;
                const d = ed.draft;
                if (t.matches('[data-faction]')) { d.faction = factionOf(t.value)?.key ?? (t.value.trim() || null); changed(); }
                else if (t.matches('input[data-f]')) {
                    const k = t.dataset.f;
                    if (k === 'label') { d.label = t.value; ed.labelAuto = !t.value.trim(); }
                    else if (k === 'priority') d.priority = t.value === '' ? NaN : Number(t.value);
                    else if (k === 'local_formid') d.local_formid = t.value.trim() ? t.value.trim().toUpperCase().padStart(8, '0') : null;
                    else if (k !== 'enabled') d[k] = t.value.trim() || null;
                    if (k !== 'label') ed.kind = kindOf(d);
                    changed();
                }
            });
            let dragged = null;
            dialog.addEventListener('dragstart', event => { const li = event.target.closest?.('.pb-step'); if (li && !busy) { dragged = Number(li.dataset.id); li.classList.add('is-dragging'); } });
            dialog.addEventListener('dragover', event => {
                const li = event.target.closest?.('.pb-step');
                if (!li || dragged === null) return;
                event.preventDefault();
                dialog.querySelectorAll('.is-over').forEach(x => x.classList.remove('is-over'));
                li.classList.add('is-over');
            });
            dialog.addEventListener('dragend', () => { dragged = null; dialog.querySelectorAll('.is-over, .is-dragging').forEach(x => x.classList.remove('is-over', 'is-dragging')); });
            dialog.addEventListener('drop', event => {
                const li = event.target.closest?.('.pb-step');
                if (!li || dragged === null) return;
                event.preventDefault();
                const from = dragged;
                dragged = null;
                move(from, ordered().findIndex(r => r.id === Number(li.dataset.id)));
            });

            try {
                await load();
                if (!live()) return;
                await reload(null);
                // On a phone an empty list opens on the examples, which sit in the detail pane.
                phoneDetail = view === 'start';
                render();
                // Starter profiles' "Apply to existing NPCs" opens the dialog on that list.
                if (button.dataset.openView === 'apply') { delete button.dataset.openView; openApply(false); }
            } catch (error) {
                if (live()) root.innerHTML = `<p class="pr-error" role="alert">${escape(error.message)} Close and open the rules again to retry.</p>`;
            }
        });
        return () => { disposed = true; dialog?.remove(); dialog = null; window.removeEventListener('beforeunload', beforeUnload); };
    }
    return {bind};
})();
