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
 * Automations (Configuration → Settings): what runs by itself in the active playthrough, through /api/v1/automations.
 * Triggers read as sentences, saved scripts as cards with their steps in words, and a live "Running now" strip that
 * refreshes only while the page is visible. Owner rules stay the server's: a plugin's trigger switches off but is not
 * removed, and only the assistant's own scripts can be deleted. "New automation" starts from a template or a blank
 * form: a template as filled in is added without the assistant, anything else is written into the assistant's chat, as
 * "Change with assistant" is.
 */
ChimUi.page('automations', ctx => {
    'use strict';
    const root = ctx.root;
    const box = root.querySelector('[data-auto-root]');
    const escape = ctx.escape;
    const api = path => ctx.url.root('/automations' + path);
    const POLL_MS = 4000;
    const FILTERS = {all: 'All', on: 'On', off: 'Off', plugins: 'From plugins', mine: 'Yours'};
    const EXAMPLES = ['greet me when I walk into an inn', 'check on me after a fight', 'call out wares every morning at 8'];
    let data = null, filter = 'all', query = '', busy = false, disposed = false, timer = 0, loading = false;
    // The JSON each section was last drawn from, so a poll redraws only what changed and focus stays put.
    const drawn = {running: '', triggers: '', scripts: ''};

    // ---- words ----------------------------------------------------------------------------------------------------

    const b = text => `<b>${escape(text)}</b>`;
    const words = text => String(text ?? '').replace(/^plugin\./, '').replace(/[._]+/g, ' ').trim();
    const clip = (text, max = 60) => { const value = String(text ?? ''); return value.length > max ? value.slice(0, max - 1) + '…' : value; };
    const isPlayer = value => typeof value === 'string' && value.trim().toLowerCase() === 'player';
    // Any value a filter, argument or node holds, as short text: names for actors and places, "the <name>" for a
    // parameter or a whole {{field}}, ‹name› for a variable or a {{field}} inside text, "you" for the player; never JSON.
    const val = value => {
        if (value === null || value === undefined) return 'nothing';
        if (typeof value === 'boolean') return value ? 'yes' : 'no';
        if (typeof value !== 'object') {
            const text = String(value);
            const token = text.match(/^\{\{\s*([A-Za-z_][\w.]*)\s*\}\}$/);
            return token ? `the ${words(token[1].replace(/^actor\./, ''))}` : isPlayer(text) ? 'you' : text.replace(/\{\{\s*([A-Za-z_][\w.]*)\s*\}\}/g, '‹$1›');
        }
        if (Array.isArray(value)) return value.map(val).join(', ');
        if (value.ref === 'player' || isPlayer(value.actor) || isPlayer(value.label) || isPlayer(value.name)) return 'you';
        for (const key of ['actor', 'label', 'name', 'actor_name', 'npc', 'place']) if (typeof value[key] === 'string') return value[key];
        if (typeof value.var === 'string') return `‹${value.var}›`;
        if (typeof value.role === 'string') return `the ${words(value.role)} near you`;
        if (typeof value.param === 'string') return `the ${words(value.param)}`;
        if (typeof value.form === 'string') return value.form;
        if (value.none) return 'nothing';
        if (value.call && typeof value.call === 'object') return `${value.call.function ?? 'a game check'}${value.call.self ? ` of ${val(value.call.self)}` : ''}`;
        if (value.actor && typeof value.actor === 'object') return val(value.actor);
        return Object.entries(value).slice(0, 3).map(([key, item]) => `${words(key)} ${typeof item === 'object' ? '…' : item}`).join(', ');
    };
    const bv = value => b(clip(val(value)));
    // A text value in quotes, with {{name}} placeholders shown as ‹name›.
    const quote = text => `“${escape(clip(String(text ?? '').replace(/\{\{\s*([A-Za-z_][\w.]*)\s*\}\}/g, '‹$1›'), 140))}”`;

    const OPS = {'==': 'is', '!=': 'is not', '<': 'is below', '<=': 'is at most', '>': 'is above', '>=': 'is at least'};
    const cond = (c, depth = 0) => {
        if (!c || typeof c !== 'object' || depth > 4) return 'a condition';
        if (Array.isArray(c.all)) return c.all.map(item => cond(item, depth + 1)).join(' and ');
        if (Array.isArray(c.any)) return c.any.map(item => cond(item, depth + 1)).join(' or ');
        if (c.not) return `not (${cond(c.not, depth + 1)})`;
        const left = bv(c.left);
        return c.op ? `${left} ${OPS[c.op] ?? escape(c.op)} ${bv(c.right)}` : `${left} holds`;
    };
    const until = minutes => minutes ? ` (up to ${minutes} game minutes)` : '';
    const duration = node => node.seconds !== undefined ? `${node.seconds} second${node.seconds === 1 ? '' : 's'}` : `${node.minutes} game minute${node.minutes === 1 ? '' : 's'}`;

    // One script node as a sentence (HTML). Blocks return their nested lists through step().
    const sentence = node => {
        const who = bv(node.actor);
        switch (node.type) {
            case 'travel': return `${who} walks to ${bv(node.place)}`;
            case 'stay': return `${who} stays at ${bv(node.place)} for ${escape(node.minutes)} game minutes`;
            case 'say': return node.mode === 'improvise' ? `${who} says something in their own words about ${quote(val(node.text))}` : `${who} says ${quote(val(node.text))}`;
            case 'approach': return `${who} walks up to ${bv(node.actor_name ?? node.target)}`;
            case 'give': return `${who} gives ${node.note ? `a note ${quote(node.note.title)}` : `${escape(node.count ?? 1)} × ${bv(node.item)}`} to ${bv(node.actor_name ?? node.target)}`;
            case 'follow_player': return `${who} follows you`;
            case 'sit': return `${who} sits on ${bv(node.furniture)}`;
            case 'stand': return `${who} gets up`;
            case 'wait': return `Wait ${escape(duration(node))}`;
            case 'wait_until': return `Wait until ${cond(node.cond)} (gives up after ${escape(node.timeout_s ?? 60)} seconds)`;
            case 'if': return `If ${cond(node.cond)}`;
            case 'repeat': return node.until ? `Repeat until ${cond(node.until)}` : `Repeat ${escape(node.times)} times`;
            case 'parallel': return `Do ${escape((node.branches ?? []).length)} things at the same time${node.join === 'any' ? ', until the first one finishes' : ''}`;
            case 'decide': return `Decide: ${quote(node.question)} (${(node.options ?? []).map(option => escape(clip(option, 30))).join(' / ')})${node.into ? ` → remember as ‹${escape(node.into)}›` : ''}`;
            case 'ask': return `Ask the dialogue model ${quote(node.prompt)}${node.into ? ` → remember as ‹${escape(node.into)}›` : ''}`;
            case 'remember': return `${bv(node.npc)} remembers ${quote(node.text)}`;
            case 'event': return `Let nearby NPCs know: ${node.text ? quote(node.text) : `a ${b(words(node.event_type))} happened`}`;
            case 'narrate': return node.mode === 'improvise' ? `The narrator comments on ${quote(node.text)}` : `The narrator says ${quote(node.text)}`;
            case 'state': return node.value === undefined || node.value === null ? `Clear ${bv(node.npc)}'s ${b(words(node.key))}` : `Note that ${bv(node.npc)}'s ${b(words(node.key))} is ${quote(node.value)}${node.minutes ? ` for ${escape(node.minutes)} minutes` : ''}`;
            case 'set': return node.add !== undefined ? `Add ${bv(node.add)} to ‹${escape(node.var)}›` : `Set ‹${escape(node.var)}› to ${bv(node.value)}`;
            case 'log': return `Write in the script's log: ${quote(node.text)}`;
            case 'papyrus': return `<span title="A Papyrus game function: ${escape(node.script)}.${escape(node.function)}">Game action ${b(words(node.function))}</span>${node.self ? ` on ${bv(node.self)}` : ''}${node.into ? ` → remember as ‹${escape(node.into)}›` : ''}`;
            case 'console': return `<span title="A console command, as typed in the game">Console command</span> <code>${escape(clip(node.command, 80))}</code>`;
            default: return `${b(words(node.type ?? 'step'))} ${escape(Object.entries(node).filter(([key]) => !['type', 'on_fail'].includes(key)).slice(0, 3).map(([key, item]) => `${words(key)} ${clip(val(item), 30)}`).join(', '))}`;
        }
    };
    // A node and the lists it holds, as list items.
    const step = (node, depth = 0) => {
        if (!node || typeof node !== 'object') return '';
        const nested = (label, list) => Array.isArray(list) && list.length && depth < 6 ? `<div class="auto-branch">${label ? `<span class="auto-branch-label">${label}</span>` : ''}<ol class="auto-steps">${list.map(item => step(item, depth + 1)).join('')}</ol></div>` : '';
        let inner = '';
        if (node.type === 'if') inner = nested('Then', node.then) + nested('Otherwise', node.else);
        else if (node.type === 'repeat') inner = nested('', node.body);
        else if (node.type === 'parallel') inner = (node.branches ?? []).map((branch, index) => nested(`Track ${index + 1}`, branch)).join('');
        const skip = node.on_fail === 'skip' ? ' <span class="auto-dim" title="If this step fails, the script goes on">(may be skipped)</span>' : '';
        return `<li><span class="auto-step-text">${sentence(node)}${skip}</span>${inner}</li>`;
    };

    const DIARY = {player: 'by you', requested: 'on request', wait: 'after waiting or sleeping'};
    const ENDS = {completed: 'finishes', failed: 'fails', cancelled: 'is stopped', rewound: 'is undone by a load'};
    // What starts a trigger, as the first half of its sentence. Unknown events name the event and their filter values.
    const when = (event, f) => {
        f = f && typeof f === 'object' ? f : {};
        switch (event) {
            case 'enter': return f.place_type ? `When you enter any ${b(String(f.place_type).toLowerCase())}` : `When you enter ${bv(f.place ?? 'a place')}`;
            case 'time': return `Every day at ${b(new Date(2000, 0, 1, f.hour ?? 0, f.minute ?? 0).toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'}))}`;
            case 'combat_start': return 'When you get into a fight';
            case 'combat_end': return 'When your fight ends';
            case 'sees': return `When ${bv(f.npc ?? 'an NPC')} sees you`;
            case 'dialogue': return `When you say something with ${b(`“${f.text ?? ''}”`)} in it`;
            case 'memory': return `When ${f.npc ? bv(f.npc) : 'any NPC'} makes a new memory`;
            case 'diary': return `When ${isPlayer(f.npc) ? 'your diary gets an entry' : `${f.npc ? bv(f.npc) : 'anyone'} writes in a diary`}${f.source ? ` (${escape(DIARY[f.source] ?? f.source)})` : ''}`;
            case 'script_finished': return `When ${f.script ? `the script ${bv(f.script)}` : 'another script'} ${ENDS[f.status] ?? 'ends'}`;
            case 'event': {
                const type = String(f.type ?? '');
                const plugin = type.match(/^plugin\.([^.]+)\.(.+)$/);
                const where = Object.entries(f.where && typeof f.where === 'object' ? f.where : {}).map(([key, item]) => `${escape(words(key))} is ${bv(item)}`);
                return `${plugin ? `When plugin ${b(plugin[1])} reports ${b(words(plugin[2]))}` : `When a ${b(words(type) || 'game')} event happens`}${where.length ? ` where ${where.join(' and ')}` : ''}${f.actor ? ` involving ${bv(f.actor)}` : ''}`;
            }
            default: {
                const values = Object.entries(f).filter(([key]) => !['location_id', 'character_id'].includes(key)).map(([key, item]) => `${escape(words(key))}: ${bv(item)}`);
                return `When ${b(words(event) || 'something')} happens${values.length ? ` (${values.join(', ')})` : ''}`;
            }
        }
    };
    // A plugin's script is saved as "<plugin id>.<name>"; its card already says which plugin, so show the name only.
    const scriptLabel = (name, plugin) => plugin && String(name).toLowerCase().startsWith(`${String(plugin).toLowerCase()}.`) ? String(name).slice(String(plugin).length + 1) : String(name ?? '');
    // A form field's label for a script parameter: its description, else its name in words.
    const paramLabel = param => { const text = String(param.description ?? '').trim() || words(param.name); return text.charAt(0).toUpperCase() + text.slice(1); };
    // A saved script's parameter types by name, from the list route's "who (actor), line (string)".
    const paramTypes = name => {
        const script = (data?.scripts ?? []).find(item => item.name.toLowerCase() === String(name ?? '').toLowerCase());
        return Object.fromEntries(String(script?.params ?? '').split(/,\s*/).map(part => part.match(/^(\S+)\s+\((\w+)\)$/)).filter(Boolean).map(([, key, type]) => [key, type]));
    };
    // The whole trigger sentence: what starts it, then the script it runs with the NPCs it hands over. Text and other
    // values stay in the tooltip, so a sentence never carries a whole line of dialogue.
    const triggerSentence = item => {
        const args = Object.entries(item.args && typeof item.args === 'object' ? item.args : {});
        const types = paramTypes(item.script);
        const npcs = args.filter(([key]) => types[key] === 'actor').map(([, value]) => escape(clip(val(value), 30)));
        const tip = escape(args.map(([key, value]) => `${key}: ${val(value)}`).join('\n') + (JSON.stringify(item.args ?? '').includes('{{') ? '\n(‹name› and "the name" are filled in from what happened)' : ''));
        const shown = npcs.length ? ` <span class="auto-args" title="${tip}">with ${npcs.join(', ')}</span>` : '';
        const name = scriptLabel(item.script, item.plugin);
        const script = name === item.script ? b(name) : `<b title="${escape(item.script)}">${escape(name)}</b>`;
        return `${when(item.event, item.filter)} <span class="auto-arrow" aria-hidden="true">→</span><span class="visually-hidden">, then</span> ${script} runs${shown}`;
    };
    // A sentence's text without its markup: the arrow drops out, so "… Mare, then Tavern toast runs" reads as words.
    const plain = html => html.replace(/\s*<span class="auto-arrow"[^>]*>→<\/span>/g, '').replace(/<[^>]*>/g, '').replace(/\s+/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'");

    // ---- small pieces ---------------------------------------------------------------------------------------------

    // Only a plugin's own items get an owner chip; the player's and the assistant's are the normal case.
    const ownerPill = owner => owner === 'assistant' || owner === 'player' || owner === null || owner === undefined
        ? ''
        : `<span class="auto-pill" data-tone="plugin" title="Shipped by the server plugin ${escape(owner)}">From plugin ${escape(owner)}</span>`;
    // The switch already says On or Off; a chip only marks a run-once trigger that has had its run.
    const statusPill = status => status === 'spent' ? '<span class="auto-pill" data-tone="done" title="Set to run once and it has run. Switch it on to arm it again.">Done</span>' : '';
    const gameSpan = minutes => minutes % 60 ? `${minutes} game min` : `${minutes / 60} game hour${minutes === 60 ? '' : 's'}`;
    // A last result that means the trigger did not start its script, shown as a warning.
    const isProblem = text => /^(skipped|refused|failed|error|could not)/i.test(String(text ?? ''));
    // That warning as a sentence: "skipped (entered The Bannered Mare): cooldown" reads "Skipped: still resting from its last run".
    const problemText = text => {
        const skip = String(text ?? '').match(/^skipped \((.*)\): ([\s\S]*)$/);
        if (!skip) return String(text ?? '');
        const reason = SKIP_WORDS[skip[2]] ?? skip[2].replace(/^[a-z_]+(?:\[\d+\])*(?:\.[a-z_]+(?:\[\d+\])*)*: /, '');
        return `Skipped: ${reason}`;
    };
    // Postgres timestamps ("2026-12-16 10:00:00.12+00") in the browser's time zone, as "8:14 PM" today or a short date.
    const time = value => {
        const date = new Date(String(value ?? '').replace(' ', 'T').replace(/([+-]\d{2})$/, '$1:00'));
        if (Number.isNaN(date.getTime())) return String(value ?? '');
        return date.toDateString() === new Date().toDateString() ? date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}) : date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'});
    };
    const PARAM_TYPES = {string: 'text', int: 'whole number', float: 'number', bool: 'yes or no', actor: 'NPC', form: 'game item', place: 'place'};

    // ---- server -------------------------------------------------------------------------------------------------

    const read = async (path = '') => {
        const reply = await ctx.api.send(api(path), {signal: ctx.signal});
        if (!reply.ok || !reply.readable || !reply.data || typeof reply.data !== 'object') throw new Error(reply.data?.error || 'Automations could not be loaded.');
        return reply.data;
    };
    const post = async (path, body) => {
        const reply = await ctx.api.send(api(path), {method: 'POST', body, purpose: 'automations'});
        if (!reply.ok) throw new Error(reply.data?.error === 'invalid_origin' ? 'Open this page at the server\'s own address and try again.' : reply.data?.error || 'The change failed.');
        return reply.data;
    };

    // ---- layout -------------------------------------------------------------------------------------------------

    box.innerHTML = `<p role="status" data-loading>Loading automations…</p>
        <section class="auto-running" data-running hidden aria-labelledby="auto-running-title">
            <h2 id="auto-running-title"><span class="auto-live" aria-hidden="true"></span>Running now <span class="auto-dim auto-live-note">updates by itself</span></h2>
            <ul class="auto-running-list" data-running-list></ul></section>
        <p class="auto-note" data-note hidden></p>
        <div class="auto-toolbar" data-toolbar hidden>
            <label class="auto-search"><span class="visually-hidden">Search automations</span><input type="search" data-search placeholder="Search places, NPCs, scripts…" autocomplete="off"></label>
            <div class="auto-filters" role="group" aria-label="Show">${Object.entries(FILTERS).map(([key, label]) => `<button type="button" class="btn-base btn-secondary" data-filter="${key}" aria-pressed="${key === filter}">${label} <span class="auto-count" data-count="${key}"></span></button>`).join('')}</div>
        </div>
        <section class="auto-section" data-triggers hidden aria-labelledby="auto-triggers-title">
            <div class="auto-section-head"><h2 id="auto-triggers-title">Triggers</h2><p class="auto-lead">Each trigger waits for something to happen in your game, then runs a saved script.</p></div>
            <ul class="auto-grid" data-trigger-list></ul></section>
        <section class="auto-section" data-scripts hidden aria-labelledby="auto-scripts-title">
            <div class="auto-section-head"><h2 id="auto-scripts-title">Saved scripts</h2><p class="auto-lead">Step-by-step routines for NPCs. A trigger or the assistant runs them, in any save.</p></div>
            <ul class="auto-grid" data-script-list></ul></section>
        <p class="auto-nomatch" data-nomatch hidden>Nothing matches. <button type="button" class="btn-linklike" data-clear>Show everything</button></p>
        <section class="auto-empty" data-empty hidden aria-labelledby="auto-empty-title">
            <h2 id="auto-empty-title" class="chim-keep-case">No automations yet</h2>
            <p>Choose New Automation to add one. For example: ${EXAMPLES.map(text => `“${escape(text)}”`).join(', ')}.</p>
        </section>
        <p class="error" data-error role="alert" hidden></p>`;
    const $ = selector => box.querySelector(selector);
    const searchInput = $('[data-search]');

    // Remembers which control had focus, so a redraw can give it back.
    const focusKey = () => {
        const active = document.activeElement;
        if (!active || !box.contains(active)) return null;
        for (const attr of ['data-toggle', 'data-remove', 'data-steps', 'data-delete', 'data-stop', 'data-run']) if (active.hasAttribute(attr)) return `[${attr}="${CSS.escape(active.getAttribute(attr))}"]`;
        return null;
    };
    const restoreFocus = key => { if (key) box.querySelector(key)?.focus(); };

    const triggerOwner = item => item.owner ?? 'assistant';
    // Mine: the player's own and the assistant's (set up on the player's request); From plugins: everything a plugin shipped.
    const isMine = item => item.plugin === null || item.plugin === undefined;
    const ownerPasses = mine => filter === 'mine' ? mine : filter === 'plugins' ? !mine : true;
    const matchesQuery = text => !query || text.toLowerCase().includes(query);
    const visibleTriggers = () => (data?.triggers ?? []).filter(item => {
        const mine = isMine(item);
        if (filter === 'on' && item.status !== 'active') return false;
        if (filter === 'off' && item.status === 'active') return false;
        return ownerPasses(mine) && matchesQuery(`${plain(triggerSentence(item))} ${triggerOwner(item)} ${item.last_result ?? ''}`);
    });
    const visibleScripts = () => filter === 'on' || filter === 'off' ? [] : (data?.scripts ?? []).filter(item =>
        ownerPasses(item.plugin === null) && matchesQuery(`${item.name} ${item.description ?? ''} ${item.params ?? ''} ${item.plugin ?? 'assistant'}`));

    // What a running thread's operation is doing, by its kind (the first word of waiting_on).
    const WAITING = {leaf: 'in progress', sleep: 'waiting', call: 'waiting for the game', console: 'waiting for the game', watch: 'checking',
        decide: 'waiting for the model', ask: 'waiting for the model', talk: 'waiting for the model', narrate: 'the narrator is speaking', script_end: 'finishing'};
    const runningItem = item => {
        const npcs = (item.npcs ?? []).filter(Boolean);
        const now = Array.isArray(item.now) && item.now.length
            ? item.now.map(entry => `${sentence(entry.node)}${entry.waiting_on ? ` <span class="auto-dim" title="${escape(entry.waiting_on)}">(${escape(WAITING[String(entry.waiting_on).split(' ')[0]] ?? 'waiting')})</span>` : ''}`).join('<br>')
            : escape(item.current || 'Getting ready');
        const by = item.owner === 'assistant' ? 'the assistant' : item.owner === 'player' ? 'you' : `plugin ${escape(item.owner)}`;
        return `<li class="auto-run">
            <div class="auto-run-main">
                <p class="auto-run-title">${b(item.name ?? (item.kind === 'plan' ? `NPC plan${item.steps ? ` (${item.steps} steps)` : ''}` : 'Script'))}${npcs.length ? ` <span class="auto-run-who">with ${escape(npcs.join(', '))}</span>` : ''}</p>
                <p class="auto-run-step"><span class="auto-dim">Now:</span> ${now}</p>
                <p class="auto-run-meta">Started ${escape(time(item.started_at))} by ${by}${item.trigger ? ' <span title="A trigger started it">(trigger)</span>' : ''}</p>
            </div>
            <button type="button" class="btn-base btn-secondary auto-stop" data-stop="${escape(item.id)}" data-kind="${escape(item.kind)}" title="Stop it now and let its NPCs go back to what they were doing">Stop</button></li>`;
    };

    // A ⋯ button holding a card's rarer actions (change, remove), so they never sit on the card as stray words.
    const moreMenu = (label, button) => `<details class="auto-more"><summary title="More" aria-label="More for ${escape(label)}">⋯</summary><div class="auto-menu">${button}</div></details>`;
    // The ⋯ menu item that asks the assistant to change a trigger or script; for a plugin's, the player's own copy.
    const changeButton = (kind, key, mine) => `<button type="button" class="btn-linklike auto-menu-item" data-change="${kind}" data-key="${escape(key)}"`
        + ` title="${mine ? 'Write a change request into the assistant chat' : 'The plugin keeps its own; the assistant makes you a copy to change'}">${mine ? 'Change with assistant' : 'Change a copy with assistant'}</button>`;

    // ---- run now, quick edits, recent runs (no assistant needed) --------------------------------------------------

    // Trigger ids whose Recent runs list is open, so a redraw keeps it open.
    const openHistories = new Set();
    const SKIP_WORDS = {cooldown: 'still resting from its last run'};
    const OUTCOME_WORDS = {completed: 'finished', failed: 'failed', cancelled: 'was stopped', rewound: 'was undone by a load'};
    const REASON_WORDS = {game_closed: 'the game closed while it ran'};
    // The last firings of a trigger, newest first: game time, started or skipped and why, and how the script ended.
    const historyBlock = item => {
        const history = Array.isArray(item.history) ? item.history : [];
        if (!history.length) return '';
        const rows = history.map(entry => {
            const at = `${escape(entry.time ?? '')} ${escape(String(entry.date ?? '').replace(/,\s*\d+E\s*\d+$/, ''))}`.trim();
            const outcome = entry.outcome ? ` · ${escape(OUTCOME_WORDS[entry.outcome.status] ?? entry.outcome.status)}${entry.outcome.reason && (entry.outcome.status === 'failed' || REASON_WORDS[entry.outcome.reason]) ? `: ${escape(REASON_WORDS[entry.outcome.reason] ?? clip(entry.outcome.reason, 80))}` : ''}` : '';
            const detail = entry.started ? `Started${outcome}` : `Skipped: ${escape(SKIP_WORDS[entry.reason] ?? clip(entry.reason, 120))}`;
            return `<li data-started="${entry.started ? 'yes' : 'no'}"><span class="auto-history-when" title="${escape(entry.at ? `Real time ${time(entry.at)}` : '')}">${at || 'Earlier'}</span><span class="auto-history-what" title="${escape(entry.what ?? '')}">${detail}</span></li>`;
        }).join('');
        return `<details class="auto-history" data-history="${escape(item.trigger_id)}"${openHistories.has(item.trigger_id) ? ' open' : ''}><summary>Recent runs (${history.length})</summary><ul>${rows}</ul></details>`;
    };

    // A script card's Run now button; it needs a loaded game.
    const runButton = item => data?.playthrough_id
        ? `<button type="button" class="btn-base btn-secondary" data-run="${escape(item.name)}" title="Run it once now, in your game">Run now</button>`
        : '<button type="button" class="btn-base btn-secondary" disabled title="Load a save in Skyrim first">Run now</button>';

    // One text input for an NPC, place or text value a form asks for.
    const field = (name, label, value, hint = '') => `<label class="auto-field"><span>${escape(label)}${hint ? ` <span class="auto-dim">${escape(hint)}</span>` : ''}</span><input type="text" name="${escape(name)}" value="${escape(value ?? '')}" maxlength="120" autocomplete="off"></label>`;
    const ASKED = ['actor', 'place', 'string'];

    // Sends a dialog's form; a refusal shows inside the dialog, so the player can fix a value and send again.
    const sendForm = async (form, path, body, done, close) => {
        if (busy) return;
        busy = true;
        const submit = form.querySelector('[type=submit]');
        const error = form.querySelector('[data-form-error]');
        submit.disabled = true;
        error.hidden = true;
        try {
            await post(path, body);
            close();
            ctx.toast(done, {duration: 3500});
            await load(true);
        } catch (failure) {
            error.textContent = failure.message;
            error.hidden = false;
        } finally {
            submit.disabled = false;
            busy = false;
        }
    };

    // Run now: a script with NPC or place values asks for them first, with its defaults filled in.
    const runScript = async (name, opener) => {
        let params;
        try { params = (await read('/script?' + new URLSearchParams({name}))).script.params ?? []; } catch (error) { ctx.toast(error.message, {duration: 6000}); return; }
        const asked = params.filter(param => param.type === 'actor' || param.type === 'place');
        const {dialog, close} = openDialog(`<form class="auto-form"><h2 id="auto-run-title">Run ${escape(name)}</h2>
            ${asked.length ? `<p class="auto-dim">Who and where, for this run only. The saved script does not change.</p>${asked.map(param => typeof param.default === 'string'
                ? field(param.name, paramLabel(param), param.default, PARAM_TYPES[param.type])
                : field(param.name, paramLabel(param), '', `${PARAM_TYPES[param.type]}; empty: ${clip(val(param.default), 30)}`)).join('')}` : '<p>It starts now in your game and shows under Running now.</p>'}
            <p class="error" data-form-error role="alert" hidden></p>
            <div class="auto-dialog-actions"><button type="button" class="btn-base btn-secondary" data-close>Cancel</button><button type="submit" class="btn-base btn-primary">Run now</button></div></form>`, 'auto-run-title', opener);
        const form = dialog.querySelector('form');
        (form.querySelector('input') ?? form.querySelector('[type=submit]')).focus();
        form.addEventListener('submit', event => {
            event.preventDefault();
            const args = {};
            for (const param of asked) { const value = form.elements[param.name].value.trim(); if (value) args[param.name] = value; }
            sendForm(form, '/script/run', {name, args}, 'Started. It shows under Running now.', close);
        });
    };

    // Edit: the values handed to the script, run once, and the rest time between runs.
    const editTrigger = async (id, opener) => {
        const item = (data?.triggers ?? []).find(trigger => trigger.trigger_id === id);
        if (!item) return;
        let params;
        try { params = (await read('/script?' + new URLSearchParams({name: item.script}))).script.params ?? []; } catch (error) { ctx.toast(error.message, {duration: 6000}); return; }
        const args = item.args && typeof item.args === 'object' && !Array.isArray(item.args) ? item.args : {};
        const asked = params.filter(param => ASKED.includes(param.type));
        const {dialog, close} = openDialog(`<form class="auto-form"><h2 id="auto-edit-title">Edit trigger</h2>
            <p class="auto-sentence">${triggerSentence(item)}</p>
            ${asked.map(param => field(param.name, paramLabel(param), typeof args[param.name] === 'string' ? args[param.name] : '',
                `${PARAM_TYPES[param.type]}; empty: ${clip(val(args[param.name] && typeof args[param.name] === 'object' ? args[param.name] : param.default), 30)}`)).join('')}
            <label class="auto-check"><input type="checkbox" name="once"${item.once ? ' checked' : ''}> Run Only Once</label>
            <label class="auto-field"><span>Rest time <span class="auto-dim">game minutes between runs; 0 for none</span></span><input type="number" name="cooldown" min="0" max="10080" step="1" value="${escape(item.cooldown_minutes ?? 0)}"></label>
            <p class="error" data-form-error role="alert" hidden></p>
            <div class="auto-dialog-actions"><button type="button" class="btn-base btn-secondary" data-close>Cancel</button><button type="submit" class="btn-base btn-primary">Save</button></div></form>`, 'auto-edit-title', opener);
        const form = dialog.querySelector('form');
        (form.querySelector('input') ?? form.querySelector('[type=submit]')).focus();
        form.addEventListener('submit', event => {
            event.preventDefault();
            // Values the form does not show (numbers, yes or no) stay as they were.
            const next = Object.fromEntries(Object.entries(args).filter(([key]) => !asked.some(param => param.name === key)));
            for (const param of asked) {
                const value = form.elements[param.name].value.trim();
                // A role ("the innkeeper near you") is not text; an empty box keeps it.
                if (value) next[param.name] = value; else if (args[param.name] && typeof args[param.name] === 'object') next[param.name] = args[param.name];
            }
            const cooldown = Number(form.elements.cooldown.value);
            sendForm(form, '/trigger/edit', {trigger_id: id, args: next, once: form.elements.once.checked, cooldown_minutes: Number.isInteger(cooldown) ? cooldown : -1}, 'Trigger saved.', close);
        });
    };

    box.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        if (button.dataset.run) {
            runScript(button.dataset.run, button);
        } else if (button.dataset.edit) {
            const menu = button.closest('details');
            if (menu) menu.open = false;
            editTrigger(button.dataset.edit, menu?.querySelector('summary'));
        }
    });
    box.addEventListener('toggle', event => {
        const history = event.target.matches?.('[data-history]') ? event.target : null;
        if (history) history.open ? openHistories.add(history.dataset.history) : openHistories.delete(history.dataset.history);
    }, true);

    const triggerCard = item => {
        const mine = isMine(item);
        const text = triggerSentence(item);
        const on = item.status === 'active';
        const rules = [item.once ? ['Runs once', 'It switches itself off after its first run'] : null,
            item.cooldown_minutes ? [`Rests ${gameSpan(item.cooldown_minutes)}`, `Waits at least ${item.cooldown_minutes} game minutes between runs`] : null].filter(Boolean);
        const last = item.last_fired ? ` · last ${escape(String(item.last_fired.date).replace(/,\s*\d+E\s*\d+$/, ''))}` : '';
        const fired = item.fired ? `Ran ${item.fired === 1 ? 'once' : `${item.fired}×`}${last}` : 'Not run yet';
        const firedTip = item.last_fired ? ` title="Last ran at ${escape(item.last_fired.time)} on ${escape(item.last_fired.date)}"` : '';
        const pills = statusPill(item.status) + ownerPill(item.owner) + rules.map(([label, hint]) => `<span class="auto-pill" data-tone="rule" title="${escape(hint)}">${escape(label)}</span>`).join('');
        return `<li class="auto-card auto-trigger" data-status="${escape(item.status)}">
            <div class="auto-card-main">
                <p class="auto-sentence">${text}</p>
                ${pills ? `<div class="auto-pills">${pills}</div>` : ''}
                <p class="auto-facts"${firedTip}>${fired}</p>
                ${isProblem(item.last_result) ? `<p class="auto-result" data-tone="warn" title="${escape(item.last_result)}">⚠ ${escape(problemText(item.last_result))}</p>` : ''}
                ${historyBlock(item)}
            </div>
            <div class="auto-card-side">
                <label class="chim-switch auto-switch" title="${on ? 'Switch off: it stops waiting, and you can switch it on again later' : 'Switch on: it starts waiting from now'}"><input type="checkbox" role="switch" data-toggle="${escape(item.trigger_id)}"${on ? ' checked' : ''} aria-label="${escape(plain(text))}"><span aria-hidden="true"></span><b>${on ? 'On' : 'Off'}</b></label>
                ${moreMenu(plain(text), changeButton('trigger', item.trigger_id, mine) + (mine ? `<button type="button" class="btn-linklike auto-menu-item" data-edit="${escape(item.trigger_id)}">Edit</button><button type="button" class="btn-linklike auto-remove" data-remove="${escape(item.trigger_id)}" data-label="${escape(plain(text))}">Remove trigger</button>` : ''))}
            </div></li>`;
    };

    const scriptCard = item => {
        const users = (data?.triggers ?? []).filter(trigger => String(trigger.script).toLowerCase() === item.name.toLowerCase()).length;
        const owner = ownerPill(item.plugin);
        return `<li class="auto-card auto-script">
            <div class="auto-card-main">
                <h3 class="auto-script-name"${item.plugin ? ` title="${escape(item.name)}"` : ''}>${escape(scriptLabel(item.name, item.plugin))}</h3>
                ${item.description ? `<p class="auto-desc">${escape(item.description)}</p>` : ''}
                ${owner ? `<div class="auto-pills">${owner}</div>` : ''}
                <p class="auto-facts">${users ? `Used by ${users} trigger${users === 1 ? '' : 's'}` : 'No trigger runs it yet'}</p>
            </div>
            <div class="auto-card-side">
                <div class="auto-script-buttons">${runButton(item)}<button type="button" class="btn-base btn-secondary" data-steps="${escape(item.name)}">View steps</button></div>
                ${moreMenu(scriptLabel(item.name, item.plugin), changeButton('script', item.name, item.plugin === null) + (item.plugin === null ? `<button type="button" class="btn-linklike auto-remove" data-delete="${escape(item.name)}">Delete script</button>` : ''))}
            </div></li>`;
    };

    // Draws every section from data; a section whose data did not change since the last draw is left alone.
    const render = () => {
        if (!data) return;
        const key = focusKey();
        const hasPlaythrough = data.playthrough_id !== null;
        const nothing = !data.triggers.length && !data.scripts.length && !data.running.length;
        const note = $('[data-note]');
        note.hidden = hasPlaythrough;
        note.innerHTML = hasPlaythrough ? '' : '<b>No game is loaded.</b> Load a save in Skyrim to see its triggers and what is running. Saved scripts below work in every save.';

        const running = $('[data-running]');
        running.hidden = !hasPlaythrough || nothing;
        const runningJson = JSON.stringify(data.running);
        if (runningJson !== drawn.running) {
            drawn.running = runningJson;
            $('[data-running-list]').innerHTML = data.running.length ? data.running.map(runningItem).join('') : '<li class="auto-run-none">Nothing is running right now.</li>';
        }
        running.classList.toggle('is-idle', !data.running.length);

        $('[data-toolbar]').hidden = nothing;
        $('[data-empty]').hidden = !nothing;
        const triggers = visibleTriggers(), scripts = visibleScripts();
        const triggerJson = JSON.stringify([filter, query, triggers]);
        if (triggerJson !== drawn.triggers) {
            drawn.triggers = triggerJson;
            $('[data-trigger-list]').innerHTML = triggers.map(triggerCard).join('');
        }
        const scriptJson = JSON.stringify([filter, query, scripts, data.triggers.map(item => item.script)]);
        if (scriptJson !== drawn.scripts) {
            drawn.scripts = scriptJson;
            $('[data-script-list]').innerHTML = scripts.map(scriptCard).join('');
        }
        $('[data-triggers]').hidden = !triggers.length;
        $('[data-scripts]').hidden = !scripts.length;
        $('[data-nomatch]').hidden = nothing || triggers.length > 0 || scripts.length > 0;

        const counts = {all: 0, on: 0, off: 0, plugins: 0, mine: 0};
        for (const item of data.triggers) {
            counts.all++;
            counts[item.status === 'active' ? 'on' : 'off']++;
            counts[isMine(item) ? 'mine' : 'plugins']++;
        }
        for (const item of data.scripts) {
            counts.all++;
            counts[item.plugin === null ? 'mine' : 'plugins']++;
        }
        for (const [name, count] of Object.entries(counts)) $(`[data-count="${name}"]`).textContent = String(count);
        box.querySelectorAll('[data-filter]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.filter === filter)));
        restoreFocus(key);
    };

    // A load asked for while one runs (after a change) runs again once it ends, so the change always shows.
    let again = false;
    const load = async (quiet = false) => {
        if (disposed) return;
        if (loading) { again = true; return; }
        loading = true;
        try {
            data = await read();
            $('[data-error]').hidden = true;
            $('[data-loading]')?.remove();
            render();
        } catch (error) {
            if (error?.name === 'AbortError') return;
            // A failed background poll keeps the last good lists on screen.
            if (!quiet || !data) {
                const alert = $('[data-error]');
                alert.textContent = error.message;
                alert.hidden = false;
                $('[data-loading]')?.remove();
            }
        } finally {
            loading = false;
            if (again) { again = false; load(true); }
        }
    };

    // Polls only while the page is visible; a hidden tab makes no requests.
    const startPolling = () => { clearInterval(timer); timer = document.visibilityState === 'visible' ? setInterval(() => { if (!busy) load(true); }, POLL_MS) : 0; };
    const onVisibility = () => { if (document.visibilityState === 'visible') load(true); startPolling(); };
    document.addEventListener('visibilitychange', onVisibility);

    // One change at a time, then the lists are read again so the page shows what the server now holds.
    const act = async (control, path, body, done) => {
        if (busy) return false;
        busy = true;
        // Read before disabling: a disabled control drops focus, and the redraw gives it back (or to the page).
        const refocus = document.activeElement === control ? focusKey() : null;
        control.disabled = true;
        try {
            await post(path, body);
            ctx.toast(done, {duration: 2500});
            await load(true);
            if (refocus) (box.querySelector(refocus) ?? root).focus();
            return true;
        } catch (error) {
            ctx.toast(error.message, {duration: 6000});
            return false;
        } finally {
            control.disabled = false;
            busy = false;
        }
    };

    // ---- dialogs ------------------------------------------------------------------------------------------------

    const openDialog = (html, label, opener) => {
        const dialog = document.createElement('dialog');
        dialog.className = 'auto-dialog';
        dialog.setAttribute('aria-labelledby', label);
        dialog.innerHTML = html;
        chimFrameDialog(dialog, {foot: [...dialog.querySelectorAll('.auto-dialog-actions')].pop() || null});
        root.append(dialog);
        const close = () => { if (!dialog.isConnected) return; dialog.close(); dialog.remove(); (opener?.isConnected ? opener : root).focus(); };
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        dialog.addEventListener('click', event => { if (event.target === dialog || event.target.closest('[data-close]')) close(); });
        dialog.showModal();
        return {dialog, close};
    };

    // A small confirm: resolves true only when the named red button is pressed.
    const confirmAction = ({title, text, confirm}, opener) => new Promise(resolve => {
        const {dialog, close} = openDialog(`<div class="auto-confirm"><h2 id="auto-confirm-title"${title.endsWith('?') ? ' class="chim-keep-case"' : ''}>${escape(title)}</h2><p>${text}</p>
            <div class="auto-dialog-actions"><button type="button" class="btn-base btn-secondary" data-close>Cancel</button><button type="button" class="btn-base btn-danger" data-yes>${escape(confirm)}</button></div></div>`, 'auto-confirm-title', opener);
        dialog.addEventListener('close', () => resolve(false));
        dialog.querySelector('[data-yes]').addEventListener('click', () => { resolve(true); close(); });
        dialog.querySelector('[data-close]').focus();
    });

    const showSteps = async (name, opener) => {
        const {dialog} = openDialog(`<div class="auto-steps-view"><div class="auto-dialog-head chim-dialog-head"><h2 id="auto-steps-title">${escape(name)}</h2><button type="button" class="chim-dialog-close" aria-label="Close" data-close>×</button></div>
            <div class="auto-dialog-body"><p role="status">Loading steps…</p></div></div>`, 'auto-steps-title', opener);
        const body = dialog.querySelector('.auto-dialog-body');
        dialog.querySelector('[data-close]').focus();
        try {
            const script = (await read('/script?' + new URLSearchParams({name}))).script;
            const params = Array.isArray(script.params) ? script.params : [];
            body.innerHTML = `${script.description ? `<p class="auto-desc">${escape(script.description)}</p>` : ''}
                <div class="auto-pills">${ownerPill(script.plugin)}</div>
                ${params.length ? `<h3>What it can be given</h3><ul class="auto-chips-list">${params.map(param => `<li class="auto-chip" title="${escape(param.description || PARAM_TYPES[param.type] || param.type)}">${escape(words(param.name))} <span>${escape(PARAM_TYPES[param.type] ?? param.type)}, normally ${escape(clip(val(param.default), 30))}</span></li>`).join('')}</ul>` : ''}
                <h3>Steps</h3>
                <ol class="auto-steps auto-steps-top">${(Array.isArray(script.program) ? script.program : []).map(node => step(node)).join('') || '<li>No steps.</li>'}</ol>
                <button type="button" class="btn-linklike auto-raw-toggle" data-raw aria-expanded="false" aria-controls="auto-raw">Show raw</button>
                <pre class="modal-pre auto-raw" id="auto-raw" hidden></pre>`;
            const raw = body.querySelector('[data-raw]');
            raw.addEventListener('click', () => {
                const pre = body.querySelector('pre');
                if (!pre.textContent) pre.textContent = JSON.stringify(script.program, null, 2);
                pre.hidden = !pre.hidden;
                raw.setAttribute('aria-expanded', String(!pre.hidden));
                raw.textContent = pre.hidden ? 'Show raw' : 'Hide raw';
            });
        } catch (error) {
            body.innerHTML = `<p class="error" role="alert">${escape(error.message)}</p>`;
        }
    };

    // Copies an example and opens the assistant chat with it, when the chat is on this page.
    const askAssistant = async text => {
        let copied = false;
        try { await navigator.clipboard.writeText(text); copied = true; } catch { /* clipboard blocked: the chat box still gets the text */ }
        const widget = document.getElementById('chim-assistant');
        // The chat button sits in the top bar's slot on most pages, outside the widget.
        const bubble = widget && !widget.hidden ? document.querySelector('.da-bubble[aria-controls="chim-assistant-panel"]') : null;
        if (!bubble) {
            ctx.toast(copied ? 'Copied. Paste it into the assistant chat.' : `Ask the assistant: ${text}`, {duration: 6000});
            return;
        }
        if (bubble.getAttribute('aria-expanded') !== 'true') bubble.click();
        const input = widget.querySelector('textarea');
        if (input && !input.value.trim()) {
            input.value = text;
            input.dispatchEvent(new Event('input', {bubbles: true}));
            input.focus();
            ctx.toast('Added to the assistant chat. Press Send when it reads right.', {duration: 4000});
        } else {
            ctx.toast(copied ? 'Copied. Paste it into the assistant chat.' : 'The assistant chat is open.', {duration: 4000});
        }
    };

    // ---- making and changing with the assistant -------------------------------------------------------------------

    const clock = value => { const [hour, minute] = String(value || '0:0').split(':').map(Number); return new Date(2000, 0, 1, hour || 0, minute || 0).toLocaleTimeString([], {hour: 'numeric', minute: '2-digit'}); };
    const isMe = value => /^(me|my|mine|myself|you|player)$/i.test(String(value ?? '').trim());
    // The trigger events of npc_trigger add (script-help.md, topic triggers) in plain words, each with its event name (a
    // template's event picks it), the fields each asks for (key, label, hint, required, choices, a list of saved scripts
    // or a pick list of NPCs, places or plugin events) and the "when" part of the request sentence.
    const KINDS = [
        {event: 'enter', key: 'place', label: 'I arrive at a place', fields: [{key: 'place', label: 'Place', hint: 'Type to pick a known place', required: true, pick: 'place'}],
            when: f => `when I arrive at ${f.place}`},
        {event: 'enter', key: 'place_type', label: 'I arrive at a type of place', fields: [{key: 'place_type', label: 'Type of place', hint: 'Such as Inn, Farm or City', required: true, pick: 'types'}],
            when: f => `when I arrive at any place of type ${f.place_type}`},
        {event: 'time', label: 'It is a time of day', fields: [{key: 'time', label: 'Game time', type: 'time', value: '08:00', required: true}],
            when: f => `every day at ${clock(f.time)} game time`},
        {event: 'combat_start', label: 'A fight starts', fields: [], when: () => 'when I get into a fight'},
        {event: 'combat_end', label: 'A fight ends', fields: [], when: () => 'when my fight ends'},
        {event: 'sees', label: 'An NPC sees me', fields: [{key: 'npc', label: 'NPC', hint: 'Type to pick an NPC CHIM knows', required: true, pick: 'npc'}], when: f => `when ${f.npc} sees me`},
        {event: 'dialogue', label: 'I say certain words', fields: [{key: 'text', label: 'Words', hint: 'Such as good morning', required: true}],
            when: f => `when I say something with "${f.text}" in it`},
        {event: 'memory', label: 'An NPC makes a new memory', fields: [{key: 'npc', label: 'NPC', hint: 'Empty for any NPC', pick: 'npc'}], when: f => `when ${f.npc || 'any NPC'} makes a new memory`},
        {event: 'diary', label: 'Someone writes in a diary', fields: [{key: 'npc', label: 'Whose diary', hint: 'An NPC, "me", or empty for anyone', pick: 'npc'}],
            when: f => isMe(f.npc) ? 'when my diary gets an entry' : `when ${f.npc || 'anyone'} writes in a diary`},
        {event: 'script_finished', label: 'Another script ends', fields: [{key: 'script', label: 'Script', hint: 'Empty for any script', scripts: true},
            {key: 'status', label: 'How it ends', choices: {'': 'Any way', completed: 'It finishes', failed: 'It fails', cancelled: 'It is stopped'}}],
            when: f => `when ${f.script ? `the script "${f.script}"` : 'another script'} ${ENDS[f.status] ?? 'ends'}`},
        {event: 'event', label: 'A plugin reports an event', fields: [{key: 'type', label: 'Event', hint: 'Pick one, or type its name', required: true, pick: 'events'}],
            when: f => `when the plugin event ${f.type} happens`},
    ];

    // The request the form sends: one plain paragraph the assistant turns into a saved script and a trigger. extras
    // are a template's own fields, as [label, value].
    const requestText = (kind, f, who, what, once, rest, extras = []) => [
        `Make an automation that runs ${kind.when(f)}.`,
        who ? `The NPC is ${who}.` : '',
        ...extras.map(([label, value]) => `${label}: ${value}.`),
        `What should happen: ${what.replace(/[\s.]+$/, '')}.`,
        once ? 'Run it only once.' : '',
        rest > 0 ? `Rest at least ${rest} game minutes between runs.` : '',
    ].filter(Boolean).join(' ');

    // Templates and plugin event types, read once per page when New automation first opens; a failed read gives none.
    const cached = {};
    const loadOnce = async (path, key) => {
        try { cached[path] ??= (await read(path))[key] ?? []; } catch { return []; }
        return cached[path];
    };
    // A text box's pick list: NPCs and places come from the edit API's own searches as the player types, plugin events
    // from the list read when the form opened. Free text always stays allowed; the server checks the name.
    const pickAttrs = pick => pick ? `${pick === 'events' || pick === 'types' ? '' : ` data-pick="${pick}"`} list="auto-pick-${pick}"` : '';
    // The type tags places carry (the Locations page's types), for "I arrive at a type of place"; read once, none on failure.
    const loadPlaceTypes = async () => {
        if (!cached.types) {
            try {
                const reply = await ctx.api.send(ctx.url.edit('/locations?' + new URLSearchParams({limit: '1', offset: '0'})), {signal: ctx.signal});
                cached.types = reply.ok ? [...new Set([...(reply.data?.tags ?? []), ...(reply.data?.custom_tags ?? [])])].filter(tag => typeof tag === 'string').sort() : [];
            } catch { return []; }
        }
        return cached.types;
    };
    const PICK_TYPES = {actor: 'npc', place: 'place'};
    const PICK_HINTS = {npc: 'Type to pick an NPC CHIM knows', place: 'Type to pick a known place'};
    let pickTimer = 0, pickSearch = 0;
    const suggest = (input, list) => {
        clearTimeout(pickTimer);
        const text = input.value.trim();
        if (text.length < 2 || !list) return;
        pickTimer = setTimeout(async () => {
            const search = ++pickSearch;
            const npc = input.dataset.pick === 'npc';
            try {
                const reply = await ctx.api.send(ctx.url.edit((npc ? '/npc?' : '/locations?') + new URLSearchParams({q: text, limit: '20', offset: '0'})), {signal: ctx.signal});
                if (search !== pickSearch || !reply.ok || !Array.isArray(reply.data?.items)) return;
                const names = [...new Set(reply.data.items.map(item => npc ? item.canonical_name : item.name).filter(name => typeof name === 'string' && name !== ''))];
                list.innerHTML = names.map(name => `<option value="${escape(name)}"></option>`).join('');
            } catch { /* Suggestions are optional. */ }
        }, 250);
    };

    // "New automation": a template or a blank When / Who / What form with a live preview of the request. A template
    // names no NPC or place; once they are filled in and nothing else changed, Add sets it up through POST /starter
    // without the assistant. Send to assistant writes the request into its chat, to change a template or start fresh.
    const newAutomation = async opener => {
        const [templates, events, types] = await Promise.all([loadOnce('/starters', 'starters'), loadOnce('/plugin-events', 'events'), loadPlaceTypes()]);
        if (disposed) return;
        const scripts = (data?.scripts ?? []).map(item => `<option value="${escape(item.name)}">`).join('');
        const {dialog, close} = openDialog(`<form class="auto-new">
            <div class="auto-dialog-head chim-dialog-head"><h2 id="auto-new-title">New Automation</h2><button type="button" class="chim-dialog-close" aria-label="Close" data-close>×</button></div>
            <div class="auto-dialog-body">
                <fieldset class="auto-templates"><legend>Start From</legend>
                    <div class="auto-filters" role="group" aria-label="Templates"><button type="button" class="btn-base btn-secondary" data-template="" aria-pressed="true">Describe your own</button>${templates.map(item =>
                        `<button type="button" class="btn-base btn-secondary" data-template="${escape(item.id)}" aria-pressed="false" title="${escape(item.description)}">${escape(item.title)}</button>`).join('')}</div>
                </fieldset>
                <fieldset class="auto-new-when"><legend>When…</legend>
                    <label class="auto-field"><span>What Starts It</span><select data-new-kind>${KINDS.map((kind, index) => `<option value="${index}">${escape(kind.label)}</option>`).join('')}</select></label>
                    <div class="auto-new-fields" data-new-fields></div>
                </fieldset>
                <div class="auto-new-fields" data-template-fields hidden></div>
                <label class="auto-field" data-who-box><span>Who <span class="auto-dim chim-keep-case">(optional)</span></span><input type="text" data-new-who autocomplete="off" maxlength="80" placeholder="${PICK_HINTS.npc}"${pickAttrs('npc')}></label>
                <label class="auto-field"><span>What Should Happen</span><textarea data-new-what rows="3" required maxlength="600" placeholder="Hulda raises a toast to me and tells the room about my last adventure."></textarea></label>
                <div class="auto-new-options">
                    <label class="auto-check"><input type="checkbox" data-new-once> Run Only Once</label>
                    <label class="auto-field auto-rest"><span>Rest Between Runs (Game Minutes)</span><span class="auto-rest-input"><input type="number" data-new-rest min="0" max="10080" step="1" inputmode="numeric" placeholder="0"></span></label>
                </div>
                <h3>The Assistant Will Get</h3>
                <p class="auto-new-preview" data-new-preview></p>
                <p class="auto-dim auto-template-note" data-template-note></p>
                <p class="error" data-form-error role="alert" hidden></p>
            </div>
            <div class="auto-dialog-actions"><button type="button" class="btn-base btn-secondary" data-close>Cancel</button><button type="button" class="btn-base btn-primary" data-template-add hidden>Add</button><button type="submit" class="btn-base btn-primary">Send to assistant</button></div><datalist id="auto-new-scripts">${scripts}</datalist><datalist id="auto-pick-npc"></datalist><datalist id="auto-pick-place"></datalist>
            <datalist id="auto-pick-types">${types.map(tag => `<option value="${escape(tag)}">`).join('')}</datalist>
            <datalist id="auto-pick-events">${events.map(item => `<option value="${escape(item.name)}">${escape(clip(item.description, 80))}</option>`).join('')}</datalist></form>`, 'auto-new-title', opener);
        const form = dialog.querySelector('form');
        const pick = selector => form.querySelector(selector);
        const kind = () => KINDS[Number(pick('[data-new-kind]').value)] ?? KINDS[0];
        let template = null, shown = '';
        // bound: kind field key => the template field whose value it takes (a {field: name} in the template's filter).
        const drawFields = (bound = {}) => {
            pick('[data-new-fields]').innerHTML = kind().fields.map(field => {
                const source = bound[field.key] ? template?.fields.find(item => item.name === bound[field.key]) : null;
                const picked = source ? PICK_TYPES[source.type] : field.pick;
                const hint = PICK_HINTS[picked] ?? field.hint;
                const value = source ? source.default : field.value;
                const required = field.required || Boolean(source);
                return `<label class="auto-field"><span>${escape(source?.label ?? field.label)}${required ? '' : ' <span class="auto-dim chim-keep-case">(optional)</span>'}</span>${field.choices
                    ? `<select data-new-field="${field.key}">${Object.entries(field.choices).map(([key, label]) => `<option value="${key}">${escape(label)}</option>`).join('')}</select>`
                    : `<input type="${field.type ?? 'text'}" data-new-field="${field.key}"${source ? ` data-template-field="${escape(source.name)}"` : ''} autocomplete="off" maxlength="120"`
                        + `${value ? ` value="${escape(value)}"` : ''}${hint ? ` placeholder="${escape(hint)}"` : ''}${field.scripts ? ' list="auto-new-scripts"' : pickAttrs(picked)}${required ? ' required' : ''}>`}</label>`;
            }).join('');
        };
        // What a template set that Add cannot carry: the kind, its other values, what happens, once and rest.
        const snapshot = () => JSON.stringify([pick('[data-new-kind]').value, [...form.querySelectorAll('[data-new-fields] [data-new-field]:not([data-template-field])')].map(input => input.value),
            pick('[data-new-what]').value.trim(), pick('[data-new-once]').checked, pick('[data-new-rest]').value]);
        // Missing required values show as "…" in the preview until filled in.
        const values = () => Object.fromEntries(kind().fields.map(field => {
            const input = pick(`[data-new-field="${field.key}"]`);
            return [field.key, input?.value.trim() || (field.required || input?.required ? '…' : '')];
        }));
        const extras = () => [...pick('[data-template-fields]').querySelectorAll('[data-template-field]')].map(input => [input.dataset.label, input.value.trim() || '…']);
        const text = () => requestText(kind(), values(), template ? '' : pick('[data-new-who]').value.trim(), pick('[data-new-what]').value.trim() || '…',
            pick('[data-new-once]').checked, Math.trunc(Number(pick('[data-new-rest]').value) || 0), extras());
        const update = () => {
            pick('[data-new-preview]').textContent = text();
            const add = pick('[data-template-add]'), send = pick('[type=submit]');
            const changed = template !== null && snapshot() !== shown;
            add.hidden = template === null;
            add.disabled = template === null || changed || !data?.playthrough_id;
            send.classList.toggle('btn-primary', add.disabled);
            send.classList.toggle('btn-secondary', !add.disabled);
            pick('[data-template-note]').textContent = template === null ? 'Say what should happen and when. The assistant writes the steps and sets it up; check its reply in the chat.'
                : !data?.playthrough_id ? 'Load a save in Skyrim to add it here. You can still send it to the assistant.'
                : changed ? 'You changed the template, so Add is off: send it to the assistant to set it up your way.'
                : 'Fill in the names, then Add sets it up as shown, without the assistant. To change it, send it to the assistant.';
        };
        const useTemplate = id => {
            template = templates.find(item => item.id === id) ?? null;
            form.querySelectorAll('[data-template]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.template === (template?.id ?? ''))));
            const box = pick('[data-template-fields]');
            pick('[data-who-box]').hidden = template !== null;
            if (template === null) {
                box.innerHTML = '';
                box.hidden = true;
                drawFields();
                update();
                return;
            }
            const filter = template.filter ?? {};
            // "enter" has two kinds: a place, or a type of place; the template's filter key picks one.
            pick('[data-new-kind]').value = String(Math.max(0, KINDS.findIndex(item => item.event === template.event && (!item.key || item.key in filter))));
            const bound = Object.fromEntries(Object.entries(filter).filter(([, value]) => typeof value?.field === 'string').map(([key, value]) => [key, value.field]));
            drawFields(bound);
            form.querySelectorAll('[data-new-fields] [data-new-field]:not([data-template-field])').forEach(input => {
                const key = input.dataset.newField;
                input.value = key === 'time' ? `${String(filter.hour ?? 0).padStart(2, '0')}:${String(filter.minute ?? 0).padStart(2, '0')}` : String(filter[key] ?? '');
            });
            const rest = template.fields.filter(field => !Object.values(bound).includes(field.name));
            box.innerHTML = rest.map(field => {
                const picked = PICK_TYPES[field.type];
                return `<label class="auto-field"><span>${escape(field.label)}</span><input type="text" data-template-field="${escape(field.name)}" data-label="${escape(field.label)}"`
                    + ` autocomplete="off" maxlength="120" required value="${escape(field.default ?? '')}"${PICK_HINTS[picked] ? ` placeholder="${PICK_HINTS[picked]}"` : ''}${pickAttrs(picked)}></label>`;
            }).join('');
            box.hidden = rest.length === 0;
            pick('[data-new-what]').value = template.description;
            pick('[data-new-once]').checked = template.once === true;
            pick('[data-new-rest]').value = template.cooldown_minutes > 0 ? String(template.cooldown_minutes) : '';
            shown = snapshot();
            update();
            (form.querySelector('[data-template-field]') ?? pick('[data-template-add]')).focus();
        };
        drawFields();
        update();
        form.addEventListener('click', event => {
            const button = event.target.closest('[data-template]');
            if (button) useTemplate(button.dataset.template);
        });
        pick('[data-new-kind]').addEventListener('change', () => drawFields());
        form.addEventListener('input', event => {
            const input = event.target.closest('[data-pick]');
            if (input) suggest(input, form.querySelector(`#auto-pick-${input.dataset.pick}`));
            update();
        });
        form.addEventListener('change', update);
        pick('[data-template-add]').addEventListener('click', () => {
            if (template === null || !form.reportValidity()) return;
            const args = Object.fromEntries([...form.querySelectorAll('[data-template-field]')].map(input => [input.dataset.templateField, input.value.trim()]));
            sendForm(form, '/starter', {id: template.id, args}, `Added “${template.title}”. It is under Triggers, switched on.`, close);
        });
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (!form.reportValidity()) return;
            const request = text();
            close();
            askAssistant(request);
        });
        pick('[data-template]').focus();
    };

    // The chat line that asks the assistant to change one trigger or script in place. A plugin's items cannot be
    // changed, so for those it asks for the player's own copy and the plugin's trigger switched off.
    const changeRequest = (kind, key) => {
        if (kind === 'trigger') {
            const item = (data?.triggers ?? []).find(trigger => trigger.trigger_id === key);
            if (!item) return '';
            const sentence = plain(triggerSentence(item).replace('<span class="visually-hidden">, then</span>', ' →'));
            return isMine(item)
                ? `Change my trigger "${sentence}" (trigger id ${item.trigger_id}): `
                : `Make my own copy of the ${item.owner} plugin's trigger "${sentence}" (trigger id ${item.trigger_id}, script "${item.script}"), switch the plugin's one off, and change the copy like this: `;
        }
        const item = (data?.scripts ?? []).find(script => script.name === key);
        if (!item) return '';
        return item.plugin === null
            ? `Change my saved script "${item.name}": `
            : `Make my own copy of the ${item.plugin} plugin's saved script "${item.name}" and change the copy like this: `;
    };

    box.addEventListener('click', event => {
        const button = event.target.closest('[data-change]');
        if (!button) return;
        const menu = button.closest('details');
        if (menu) menu.open = false;
        const text = changeRequest(button.dataset.change, button.dataset.key);
        if (text) askAssistant(text);
    });
    root.addEventListener('click', event => { const button = event.target.closest('[data-auto-new]'); if (button) newAutomation(button); });

    // ---- events -------------------------------------------------------------------------------------------------

    searchInput.addEventListener('input', () => { query = searchInput.value.trim().toLowerCase(); render(); });
    box.addEventListener('change', async event => {
        const input = event.target.closest('[data-toggle]');
        if (!input) return;
        const on = input.checked;
        if (!await act(input, '/trigger', {trigger_id: input.dataset.toggle, action: on ? 'on' : 'off'}, on ? 'Switched on.' : 'Switched off.')) input.checked = !on;
    });
    box.addEventListener('click', async event => {
        const button = event.target.closest('button');
        if (!button || button.disabled) return;
        if (button.dataset.filter) {
            filter = button.dataset.filter;
            render();
        } else if (button.hasAttribute('data-clear')) {
            filter = 'all';
            query = searchInput.value = '';
            render();
            searchInput.focus();
        } else if (button.dataset.stop) {
            act(button, '/stop', {kind: button.dataset.kind, id: button.dataset.stop}, 'Stopped. Its NPCs are free again.');
        } else if (button.dataset.remove) {
            if (await confirmAction({title: 'Remove this trigger?', text: `<q>${escape(button.dataset.label)}</q> will be gone for good. To keep it for later, switch it off instead.`, confirm: 'Remove trigger'}, button)) {
                act(button, '/trigger', {trigger_id: button.dataset.remove, action: 'remove'}, 'Trigger removed.');
            }
        } else if (button.dataset.steps) {
            showSteps(button.dataset.steps, button);
        } else if (button.dataset.delete) {
            const name = button.dataset.delete;
            const users = (data?.triggers ?? []).filter(trigger => String(trigger.script).toLowerCase() === name.toLowerCase()).length;
            if (await confirmAction({title: 'Delete this script?', text: `<b>${escape(name)}</b> will be deleted${users ? `, with the ${users} trigger${users === 1 ? '' : 's'} here that run${users === 1 ? 's' : ''} it` : ''}. Its triggers in your other saves go too.`, confirm: 'Delete script'}, button)) {
                act(button, '/script/delete', {name}, 'Script deleted.');
            }
        }
    });
    const closeMenus = except => box.querySelectorAll('details.auto-more[open]').forEach(menu => { if (menu !== except) menu.open = false; });
    box.addEventListener('toggle', event => { if (event.target.matches?.('details.auto-more') && event.target.open) closeMenus(event.target); }, true);
    const onOutside = event => { if (!event.target.closest?.('details.auto-more')) closeMenus(null); };
    const onEscape = event => {
        const open = event.key === 'Escape' ? box.querySelector('details.auto-more[open]') : null;
        if (open) { open.open = false; open.querySelector('summary').focus(); }
    };
    document.addEventListener('click', onOutside);
    document.addEventListener('keydown', onEscape);
    root.querySelector('[data-auto-refresh]')?.addEventListener('click', () => load());

    load();
    startPolling();
    return () => { disposed = true; clearInterval(timer); document.removeEventListener('visibilitychange', onVisibility); document.removeEventListener('click', onOutside); document.removeEventListener('keydown', onEscape); };
}, {root: '.automations-page'});
