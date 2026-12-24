/** Reads the saved Skyrim misc-stat counters of Home's active playthrough; never asks the game or a provider. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const page = document.querySelector('.home-page'), root = page?.querySelector('[data-home-skyrim]');
    if (!root) return;
    const refresh = root.querySelector('[data-skyrim-refresh]'), status = root.querySelector('[data-skyrim-status]'), captured = root.querySelector('[data-skyrim-captured]');
    const grid = root.querySelector('[data-skyrim-grid]'), note = root.querySelector('[data-skyrim-note]');
    const showAll = root.querySelector('[data-skyrim-all]');
    showAll.addEventListener('click', () => {
        grid.classList.toggle('is-all');
        const quiet = grid.querySelectorAll('.home-skyrim-item[data-quiet]').length;
        showAll.textContent = grid.classList.contains('is-all') ? 'Show fewer' : `Show all (${quiet} more)`;
    });
    const UUID = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;
    // Donor home.php Skyrim Stats groups and order, all 90 donor keys. A row is [counter key] or [counter key, donor
    // display label]: the donor's quest rows show shortened labels (and its Main Questline label has a stray space)
    // but are keyed by the full stat id. Food Eaten is in the donor query but no donor group; it sits in Time & Activities.
    const CATEGORIES = [
        ['Combat & Transformations', [[null, [['Mauls'],['Werewolf Transformations'],['Days As Werewolf'],['Necks Bitten'],['Days As Vampire']]]]],
        ['Exploration', [[null, [['Locations Discovered'],['Dungeons Cleared'],['Standing Stones Found'],['Diseases Contracted']]]]],
        ['Time & Activities', [[null, [['Days Passed'],['Hours Slept'],['Hours Waited'],['Food Eaten']]]]],
        ['Wealth & Items', [[null, [['Gold Found'],['Most Gold Carried'],['Chests Looted']]]]],
        ['Skills & Knowledge', [[null, [['Skill Increases'],['Skill Books Read'],['Training Sessions'],['Books Read']]]]],
        ['Property & Social', [
            ['Assets', [['Horses Owned'],['Houses Owned'],['Stores Invested In']]],
            ['Interactions', [['Barters'],['Persuasions'],['Bribes'],['Intimidations']]],
        ]],
        ['Magic & Shouts', [
            ['Spells', [['Spells Learned'],['Favorite Spell'],['Favorite School']]],
            ['Dragon Shouts', [['Dragon Souls Collected'],['Words of Power Learned'],['Words of Power Unlocked'],['Shouts Learned'],['Shouts Mastered'],['Times Shouted'],['Favorite Shout']]],
        ]],
        ['Crafting', [
            ['Enchanting', [['Soul Gems Used'],['Souls Trapped'],['Magic Items Made']]],
            ['Smithing', [['Weapons Improved'],['Weapons Made'],['Armor Improved'],['Armor Made']]],
            ['Alchemy', [['Potions Mixed'],['Potions Used'],['Poisons Mixed'],['Poisons Used'],['Ingredients Harvested'],['Ingredients Eaten'],['Nirnroots Found'],['Wings Plucked']]],
        ]],
        ['Crime', [
            ['Bounties', [['Total Lifetime Bounty'],['Largest Bounty']]],
            ['Theft', [['Locks Picked'],['Pockets Picked'],['Items Pickpocketed'],['Items Stolen'],['Horses Stolen'],['Trespasses']]],
            ['Violence', [['Assaults'],['Murders']]],
            ['Punishment', [['Times Jailed'],['Days Jailed'],['Fines Paid'],['Jail Escapes']]],
        ]],
        ['Quests Completed', [
            ['Base Game Quests', [['Main Questline Quests Completed','Main Questline'],['Main Quests Completed','Main Quests'],['Side Quests Completed','Side Quests'],['Side Questlines Completed','Side Questlines'],['Misc Objectives Completed','Misc Objectives'],['Quests Completed','Quests'],['Questlines Completed','Questlines'],['Daedric Quests Completed','Daedric Quests']]],
            ['Civil War', [['Civil War Quests Completed','Civil War Quests'],['Imperial Legion Quests Completed','Imperial Legion Quests'],['Stormcloaks Quests Completed','Stormcloaks Quests']]],
            ['Faction Quests', [['The Companions Quests Completed','The Companions Quests'],['College of Winterhold Quests Completed','College of Winterhold Quests'],["Thieves' Guild Quests Completed","Thieves' Guild Quests"],["Thieves' Guild Special Jobs Completed","Thieves' Guild Special Jobs"],['The Dark Brotherhood Quests Completed','The Dark Brotherhood Quests'],['Dark Brotherhood Contracts Completed','Dark Brotherhood Contracts'],["Bard's College Quests Completed","Bard's College Quests"],['Blades Quests Completed','Blades Quests'],['Forsworn Quests Completed','Forsworn Quests']]],
            ['DLC Quests', [['Dragonborn Quests Completed DB','Dragonborn Quests'],['Dragonborn Side Quests Completed','Dragonborn Side Quests'],['Dawnguard Quests Completed DG','Dawnguard Quests'],['Dawnguard Side Quests Completed','Dawnguard Side Quests']]],
        ]],
    ];
    // Favorite Spell/School/Shout are resolved names (text); every other counter is a number. Either may be null.
    const TEXT = new Set(['Favorite Spell','Favorite School','Favorite Shout']);
    const KEYS = CATEGORIES.flatMap(([,groups]) => groups.flatMap(([,rows]) => rows.map(([key]) => key)));
    const KNOWN = new Set(KEYS);
    const slug = text => text.toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'');
    // Home dates in the viewer's local time, in the UI's one format: "Dec 21, 2026 1:58 AM".
    const localTime = date => date.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'});
    const sentence = text => { const value = String(text ?? '').trim(); return /[.!?…]$/.test(value) ? value : value + '.'; };
    // The stats route answers fixed error tokens; any other text is shown as sent.
    const PROBLEMS = {
        unavailable: 'Saved Skyrim stats are unavailable right now.',
        forbidden: 'The server refused the Skyrim stats request.',
        bad_request: 'The Skyrim stats request was refused.',
        method_not_allowed: 'The Skyrim stats request was refused.',
    };
    let disposed = false, scope = null, epoch = 0, reading = false, controller = null, shown = false;
    const say = (text, error = false) => { status.textContent = text; if (error) status.dataset.state = 'error'; else status.removeAttribute('data-state'); };
    const clear = () => {
        shown = false; grid.replaceChildren(); grid.hidden = true; note.textContent = ''; note.hidden = true;
        captured.replaceChildren(document.createTextNode('Captured: not recorded'));
    };
    // The whole answer is verified before anything is shown; a partial or foreign record is refused.
    const verify = (value, selected) => {
        if (!value || typeof value !== 'object' || typeof value.playthrough_id !== 'string' || value.playthrough_id.toLowerCase() !== selected) throw new Error('Skyrim stats outside the active playthrough were refused.');
        const counters = value.counters;
        if (!counters || typeof counters !== 'object' || Array.isArray(counters)) throw new Error('The saved Skyrim stats could not be verified.');
        const keys = Object.keys(counters);
        let date = null;
        if (value.captured_at === null) {
            if (keys.length) throw new Error('Skyrim stats without a capture time were refused.');
        } else {
            date = typeof value.captured_at === 'string' ? new Date(value.captured_at) : null;
            if (!date || !Number.isFinite(date.getTime())) throw new Error('The Skyrim stats capture time could not be verified.');
        }
        // Each listed key must be a non-negative number (a resolved name for the favorites) or null; anything else
        // means the record cannot be trusted and none of it is shown.
        for (const key of keys) {
            if (!KNOWN.has(key) || counters[key] === null) continue;
            const ok = TEXT.has(key) ? typeof counters[key] === 'string' : typeof counters[key] === 'number' && Number.isFinite(counters[key]) && counters[key] >= 0;
            if (!ok) throw new Error('The saved value of ' + key + (TEXT.has(key) ? ' is not a name.' : ' is not a count.'));
        }
        // Null, blank and absent all mean the game did not record the value; only a real 0 is shown as 0.
        const values = new Map();
        for (const key of KEYS) {
            const saved = Object.hasOwn(counters,key) ? counters[key] : null;
            if (typeof saved === 'number') values.set(key,saved + 0);
            else if (typeof saved === 'string' && saved.trim()) values.set(key,saved.trim());
        }
        return {date, raw: value.captured_at, values, other: keys.filter(key => !KNOWN.has(key)).length};
    };
    const row = (key, label, record) => {
        const item = document.createElement('div'), term = document.createElement('dt'), detail = document.createElement('dd');
        item.className = 'home-skyrim-item'; term.textContent = label ?? key;
        if (label && label !== key) term.title = key;
        if (record.values.has(key)) {
            const saved = record.values.get(key);
            detail.textContent = typeof saved === 'number' ? saved.toLocaleString('en-US',{maximumFractionDigits:2}) : saved;
            if (typeof saved === 'string') detail.dataset.kind = 'text';
            if (saved === 0) item.dataset.quiet = '';
        } else { detail.textContent = 'Not recorded'; detail.dataset.state = 'missing'; item.dataset.quiet = ''; }
        item.append(term,detail);
        return item;
    };
    const paint = record => {
        captured.replaceChildren(document.createTextNode('Captured: '));
        if (record.date) { const time = document.createElement('time'); time.dateTime = record.raw; time.textContent = localTime(record.date); captured.append(time); }
        else captured.append(document.createTextNode('not recorded'));
        grid.replaceChildren();
        // Without a snapshot there is nothing to list; with one, every donor row is shown, recorded or not.
        if (record.date) for (const [name,groups] of CATEGORIES) {
            const section = document.createElement('section'), heading = document.createElement('h3'), id = 'home-skyrim-' + slug(name);
            section.className = 'home-skyrim-category'; section.setAttribute('aria-labelledby',id);
            heading.id = id; heading.textContent = name; section.append(heading);
            for (const [group,rows] of groups) {
                const list = document.createElement('dl');
                for (const [key,label] of rows) list.append(row(key,label,record));
                if (group === null) { section.append(list); continue; }
                const box = document.createElement('section'), title = document.createElement('h4'), groupId = id + '-' + slug(group);
                box.className = 'home-skyrim-group'; box.setAttribute('aria-labelledby',groupId);
                title.id = groupId; title.textContent = group; box.append(title,list); section.append(box);
            }
            grid.append(section);
        }
        // Zeros and unrecorded counters wait behind "Show all"; a group or category with nothing else waits with them.
        for (const box of grid.querySelectorAll('.home-skyrim-group, .home-skyrim-category')) {
            if (!box.querySelector('.home-skyrim-item:not([data-quiet])')) box.dataset.empty = '';
        }
        const quiet = grid.querySelectorAll('.home-skyrim-item[data-quiet]').length;
        showAll.hidden = quiet === 0;
        showAll.textContent = grid.classList.contains('is-all') ? 'Show fewer' : `Show all (${quiet} more)`;
        grid.hidden = grid.children.length === 0;
        const parts = [];
        if (record.other) parts.push(record.other + (record.other === 1 ? ' other reported counter is' : ' other reported counters are') + ' not listed here.');
        note.textContent = parts.join(' '); note.hidden = parts.length === 0;
        shown = true;
        say(!record.date ? 'No Skyrim stats saved for this playthrough’s current load yet. They appear after the game reports them; Refresh rereads the server.'
            : record.values.size ? '' : 'Stats were captured, but none of them were recorded.');
    };
    const load = async () => {
        if (disposed || scope === null || reading) return;
        const selected = scope, token = epoch, pressed = document.activeElement === refresh;
        reading = true; refresh.disabled = true; grid.setAttribute('aria-busy','true'); controller = new AbortController();
        say('Reading saved Skyrim stats…');
        try {
            const response = await fetch(page.dataset.apiBase.replace(/\/edit$/,'') + '/skyrim/stats?' + new URLSearchParams({playthrough_id:selected}),{signal:controller.signal,cache:'no-store',headers:{Accept:'application/json'}});
            let value = null;
            try { value = await response.json(); } catch { if (response.ok) throw new Error('The saved Skyrim stats could not be read.'); }
            if (disposed || token !== epoch) return;
            if (!response.ok) throw new Error((typeof value?.error === 'string' && value.error ? (Object.hasOwn(PROBLEMS,value.error) ? PROBLEMS[value.error] : value.error) : '') || 'Saved Skyrim stats could not be loaded (HTTP ' + response.status + ').');
            paint(verify(value,selected));
        } catch (error) {
            if (!disposed && token === epoch && error.name !== 'AbortError') say(sentence(error.message) + (shown ? ' Previous stats are kept.' : '') + ' Refresh to retry.', true);
        } finally {
            if (!disposed && token === epoch) {
                reading = false; refresh.disabled = false; grid.removeAttribute('aria-busy');
                if (pressed && (document.activeElement === document.body || !document.activeElement)) refresh.focus();
            }
        }
    };
    // Home resolves its timeline once; a new scope retires every older read before it can paint.
    const reset = (message, error = false) => {
        epoch++; controller?.abort(); reading = false; grid.removeAttribute('aria-busy'); clear();
        refresh.disabled = scope === null; say(message, error);
    };
    const select = value => {
        if (disposed) return;
        scope = typeof value === 'string' && UUID.test(value) ? value : null;
        reset(scope === null ? 'No valid active playthrough. Skyrim stats are not read.' : '');
        if (scope !== null) load();
    };
    const unavailable = () => { if (disposed) return; scope = null; reset('Playthrough scope unavailable. Skyrim stats are not read. Refresh Home to retry.', true); };
    window.ChimHomeSkyrimStats = {select, unavailable};
    refresh.addEventListener('click',load);
    window.addEventListener('pagehide',event => { if (!event.persisted) { disposed = true; epoch++; controller?.abort(); } });
})();
