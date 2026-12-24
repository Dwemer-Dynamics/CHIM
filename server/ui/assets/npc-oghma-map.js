/**
 * The Oghma map tab of the NPC editor: a spider web of every Oghma article one NPC can read in the active
 * playthrough, read from GET /edit/npc/{character_id}/oghma-map (managers/OghmaManager/NpcOghmaMap.php).
 * The NPC sits in the middle. The groups of what opened each article sit on the first ring, each named along its
 * spoke, and each group's most telling articles hang on the outer ring in a fan of silk, named along their own spokes.
 * Opening a group widens its strand while the others shrink but stay named; category arcs narrow a strand and a
 * "+N more" bead pages through the rest. Everything is drawn flat: each group kind has its own colour, and orange is
 * kept for what the NPC learned in play. Read-only: nothing here writes, and nothing is read until the tab is first shown.
 */
(() => {
    'use strict';
    const TAU = Math.PI * 2;
    // Beads a closed strand shows while no strand is open, and beside an open one.
    const CLOSED_FAN = 12, SQUEEZED_FAN = 3, SEARCH_DELAY_MS = 120, MOTION_MS = 280;
    // Every bead and orb has a hit circle at least this radius: 28 px across.
    const HIT_R = 14;
    const HOLDS = new Set(['haafingar', 'hjaalmarch', 'pale', 'winterhold', 'eastmarch', 'rift', 'falkreath', 'reach', 'whiterun', 'solstheim']);
    const CATEGORY_NAMES = {npcs: 'People', locationother: 'Other Places', '': 'Uncategorised'};
    const KIND_NAMES = {play: 'Learned In Play', name: 'Knows Personally', hold: 'Hold', faction: 'Faction', tag: 'Race Or Class', knowall: 'Knows All', common: 'Common Knowledge'};
    const SVG = 'http://www.w3.org/2000/svg';

    // Makes an HTML element with its attributes and children; text is set as text, never as markup.
    const el = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [key, value] of Object.entries(attrs)) {
            if (value === null || value === undefined || value === false) continue;
            if (key === 'class') node.className = value;
            else if (key === 'text') node.textContent = value;
            else node.setAttribute(key, value === true ? '' : value);
        }
        node.append(...children.filter(child => child !== null && child !== undefined && child !== false));
        return node;
    };
    // Makes an SVG element with its attributes and children; "text" is set as text and numbers keep one decimal.
    const svg = (tag, attrs = {}, ...children) => {
        const node = document.createElementNS(SVG, tag);
        for (const [key, value] of Object.entries(attrs)) {
            if (value === null || value === undefined) continue;
            if (key === 'text') node.textContent = value;
            else node.setAttribute(key, typeof value === 'number' ? String(Math.round(value * 10) / 10) : String(value));
        }
        node.append(...children);
        return node;
    };
    // A topic as a reader sees it: "maven_black-briar" is "Maven Black-briar".
    const title = topic => topic.split('_').filter(Boolean).map(word => word.charAt(0).toUpperCase() + word.slice(1)).join(' ');
    // A category as a reader sees it; a hold's category holds its places.
    const categoryName = category => {
        if (category in CATEGORY_NAMES) return CATEGORY_NAMES[category];
        return HOLDS.has(category) ? title(category) + ' Places' : title(category);
    };
    // A count with the reader's thousands separator.
    const number = value => value.toLocaleString();

    // Label widths in px, measured once per text, size, weight and font on an off-screen canvas.
    const pen = document.createElement('canvas').getContext('2d');
    const widths = new Map();
    let fontFamily = 'sans-serif';
    const textWidth = (text, size, weight = 400) => {
        const key = `${fontFamily}|${weight}|${size}|${text}`;
        let width = widths.get(key);
        if (width === undefined) {
            pen.font = `${weight} ${size}px ${fontFamily}`;
            width = pen.measureText(text).width;
            widths.set(key, width);
        }
        return width;
    };
    // The text cut to fit a width, ending in "…" when cut.
    const fit = (text, max, size, weight = 400) => {
        if (textWidth(text, size, weight) <= max) return text;
        let low = 0, high = text.length;
        while (low < high) {
            const mid = (low + high + 1) >> 1;
            if (textWidth(text.slice(0, mid) + '…', size, weight) <= max) low = mid;
            else high = mid - 1;
        }
        return text.slice(0, Math.max(1, low)).trimEnd() + '…';
    };

    /**
     * Draws the map's controls into the host and returns {show}; the map is read the first time show() is called.
     * Later redraws use the data already read, until Refresh or opening common knowledge reads it again.
     */
    function mount(host, {characterId, apiBase, portrait = ''}) {
        const base = apiBase + '/npc/' + characterId + '/oghma-map';
        const status = el('p', {class: 'oghma-map-status', role: 'status', 'aria-live': 'polite'});
        const summary = el('p', {class: 'oghma-map-summary'});
        const notices = el('ul', {class: 'oghma-map-notices', hidden: true});
        const search = el('input', {type: 'search', class: 'oghma-map-search', placeholder: 'Search articles', 'aria-label': 'Search the articles this NPC knows', autocomplete: 'off', spellcheck: 'false'});
        const onlyPlay = el('input', {type: 'checkbox'});
        const onlyAdvanced = el('input', {type: 'checkbox'});
        const refresh = el('button', {type: 'button', class: 'secondary chim-btn-sm', text: 'Refresh'});
        const trail = el('nav', {class: 'oghma-map-trail', 'aria-label': 'Oghma Map Level'});
        // The web is one tab stop (its focused node, not the drawing itself); arrow keys move between its nodes. It is
        // drawn in its own pixels, so labels keep their size at any width.
        const web = svg('svg', {class: 'oghma-map-web', tabindex: -1, role: 'application', 'aria-roledescription': 'knowledge web',
            'aria-label': 'Oghma Map. Arrow keys move between nodes, Enter opens, Escape goes back.'});
        const layer = svg('g');
        web.append(layer);
        const backdrop = el('div', {class: 'oghma-map-backdrop', 'aria-hidden': 'true'});
        const empty = el('p', {class: 'oghma-map-void', hidden: true});
        const more = el('p', {class: 'oghma-map-more', hidden: true});
        const details = el('section', {class: 'oghma-map-details', 'aria-live': 'polite', 'aria-label': 'Article Details'});
        const listTitle = el('h4', {class: 'oghma-map-list-title chim-keep-case'});
        const list = el('ul', {class: 'oghma-map-list'});
        const legend = el('span', {class: 'oghma-map-legend'});
        // One toolbar above the web; the level trail and the legend sit on the web itself. The tab names the map, so
        // its heading is for assistive technology only.
        host.append(
            el('section', {class: 'npc-tab-section oghma-map', 'aria-labelledby': 'npc-oghma-map-title'},
                el('h3', {id: 'npc-oghma-map-title', class: 'visually-hidden', text: 'Oghma Map'}),
                notices,
                el('div', {class: 'oghma-map-tools', title: 'Every Oghma article this NPC can read in the active save, grouped by why.'},
                    search,
                    el('span', {class: 'oghma-map-filters'},
                        el('label', {class: 'oghma-map-toggle'}, onlyPlay, ' Learned In Play Only'),
                        el('label', {class: 'oghma-map-toggle'}, onlyAdvanced, ' Advanced Only')),
                    el('span', {class: 'oghma-map-meta'}, summary, refresh)),
                status,
                el('div', {class: 'oghma-map-body'},
                    el('div', {class: 'oghma-map-stage'}, backdrop, web, trail, empty, legend, more),
                    el('aside', {class: 'oghma-map-side'}, details, listTitle, list))));

        let data = null, commonLoaded = false, generation = 0, articleGeneration = 0;
        // Where the web is: [] every strand closed, [group] that group's strand open, [group, category] only that
        // category on it. page counts "+N more" clicks on the open strand.
        let path = [], page = 0;
        let selected = null, strands = [];

        // Whether an article passes the Learned in play only and Advanced only filters.
        const visible = item => (!onlyPlay.checked || item.gain) && (!onlyAdvanced.checked || item.access === 'advanced');
        // Whether an article's name holds the search.
        const matches = (item, query) => title(item.topic).toLowerCase().includes(query) || item.topic.includes(query);
        // The number of articles, and how many of them were learned in play and recently.
        const tally = items => ({count: items.length, gain: items.filter(item => item.gain).length, recent: items.filter(item => item.gain?.recent).length});
        // Most telling first: recent, learned in play, advanced, then by name.
        const telling = (left, right) => (!!right.gain?.recent - !!left.gain?.recent) || (!!right.gain - !!left.gain)
            || ((right.access === 'advanced') - (left.access === 'advanced')) || left.topic.localeCompare(right.topic);
        // The group with this key, from the map last read.
        const groupOf = key => data.groups.find(group => group.key === key);
        // The colour kind of a group: hold, faction, name, tag, knowall, common or play.
        const kindOf = groupKey => groupOf(groupKey)?.kind ?? 'tag';
        // The id a node has in the web and its row in the list.
        const articleId = item => 'a:' + item.group + ':' + item.topic;

        // Reads the map, with common knowledge listed when asked, and redraws it. A slower earlier read that
        // answers after a newer one is ignored.
        const load = async withCommon => {
            const mine = ++generation;
            status.textContent = withCommon ? 'Loading common knowledge…' : 'Reading what this NPC knows…';
            refresh.disabled = true;
            let response, body;
            try {
                response = await fetch(base + (withCommon ? '?common=1' : ''), {cache: 'no-store', headers: {Accept: 'application/json'}, signal: AbortSignal.timeout(20000)});
                body = await response.json();
            } catch {
                if (mine !== generation) return false;
                status.textContent = 'The Oghma Map could not be read. Try Refresh.';
                refresh.disabled = false;
                return false;
            }
            if (mine !== generation) return false;
            refresh.disabled = false;
            if (!response.ok || !body || !Array.isArray(body.items) || !Array.isArray(body.groups)) {
                status.textContent = typeof body?.error === 'string' ? body.error : 'The Oghma Map could not be read. Try Refresh.';
                return false;
            }
            data = body;
            commonLoaded = withCommon;
            status.textContent = '';
            showNotices();
            drawLegend();
            draw();
            return true;
        };

        // Says why parts of the map may be missing: Oghma off, no own article, or no learning from play.
        const showNotices = () => {
            const lines = [];
            if (!data.oghma_enabled) lines.push('Oghma is off for this NPC, so none of this reaches its prompts.');
            if (!data.own_topics.length) lines.push('This NPC has no Oghma article, so others cannot learn their name.');
            if (!data.gameplay) lines.push('Dynamic Oghma is off or not used in NPC prompts, so nothing learned in play is shown.');
            else if (!data.learns) lines.push('This NPC does not learn from play, so gameplay facts are left out.');
            notices.replaceChildren(...lines.map(text => el('li', {text})));
            notices.hidden = lines.length === 0;
        };

        // The legend: one flat dot per group kind on this map, then the article marks as the web draws them.
        const drawLegend = () => {
            const key = (label, ...marks) => el('span', {class: 'oghma-map-key'}, svg('svg', {viewBox: '0 0 20 20', width: 16, height: 16, 'aria-hidden': 'true'}, ...marks), label);
            const kinds = [...new Set(data.groups.map(group => group.kind))];
            legend.replaceChildren(...kinds.map(kind => key(KIND_NAMES[kind] ?? kind, svg('circle', {cx: 10, cy: 10, r: 6, class: 'oghma-map-key-kind kind-' + kind}))),
                key('Learned', svg('circle', {cx: 10, cy: 10, r: 5.5, class: 'oghma-map-key-gain'})),
                key('Recent', svg('circle', {cx: 10, cy: 10, r: 5, class: 'oghma-map-key-gain'}), svg('circle', {cx: 10, cy: 10, r: 8, class: 'oghma-map-key-ring'})),
                key('Advanced', svg('circle', {cx: 10, cy: 10, r: 5.5, class: 'oghma-map-key-advanced'})));
        };

        // Every group as the web shows it: its articles past the filters and the search, most telling first. Common
        // knowledge stays one closed orb until it is read.
        const readStrands = query => {
            const byGroup = new Map();
            for (const item of data.items) {
                if (!visible(item) || (query && !matches(item, query))) continue;
                if (!byGroup.has(item.group)) byGroup.set(item.group, []);
                byGroup.get(item.group).push(item);
            }
            const out = [];
            for (const group of data.groups) {
                const collapsed = group.kind === 'common' && !commonLoaded;
                const items = collapsed ? [] : (byGroup.get(group.key) ?? []).sort(telling);
                if (collapsed ? onlyPlay.checked || onlyAdvanced.checked || query : !items.length) continue;
                out.push({key: group.key, kind: group.kind, label: group.label, collapsed, items,
                    ...(collapsed ? {count: group.count, gain: 0, recent: 0} : tally(items))});
            }
            return out;
        };

        // Moves the web to another strand or category.
        const go = next => { path = next; page = 0; draw(); };

        // Redraws the summary, the level trail, the web and the list for the current strand, filters and search.
        const draw = () => {
            const query = search.value.trim().toLowerCase();
            strands = readStrands(query);
            const open = strands.find(group => group.key === path[0] && !group.collapsed);
            if (!open) path = [];
            else if (path.length > 1 && !open.items.some(item => item.category === path[1])) path = [path[0]];
            const all = tally(data.items.filter(visible));
            const common = groupOf('common');
            summary.textContent = `${number(data.total)} articles · ${number(all.gain)} learned in play`;
            summary.title = `${number(all.recent)} learned in the last ${data.recent_days} game days`
                + (common && !commonLoaded ? `; ${number(common.count)} are common knowledge` : '');
            drawTrail(query);
            drawWeb();
            drawList(query);
        };

        // The path from the NPC to the open strand; every earlier step goes back to it.
        const drawTrail = query => {
            const steps = [[data.name, path.length || query ? () => { search.value = ''; go([]); } : null]];
            if (query) steps.push([`Search “${search.value.trim()}”`, path.length ? () => go([]) : null]);
            if (path[0]) steps.push([groupOf(path[0])?.label ?? path[0], path.length > 1 ? () => go([path[0]]) : null]);
            if (path.length > 1) steps.push([categoryName(path[1]), null]);
            trail.replaceChildren(...steps.flatMap(([label, action], index) => {
                const last = index === steps.length - 1;
                let step;
                if (last || !action) step = el('span', {class: 'oghma-map-step', 'aria-current': last ? 'location' : null, text: label});
                else {
                    step = el('button', {type: 'button', class: 'oghma-map-step chim-btn-ghost chim-btn-sm', text: label});
                    step.addEventListener('click', action);
                }
                return index ? [el('span', {class: 'oghma-map-sep', 'aria-hidden': 'true', text: '›'}), step] : [step];
            }));
        };

        // What each drawn node is (by id), where each was last drawn, and the size the web was last drawn at.
        let lookup = new Map(), previous = new Map(), drawnSize = '';

        /**
         * Draws the web at its current size. Rings are ellipses stretched to the stage. Each group gets a sector of
         * the ring: equal while every strand is closed; when one is open the others take only what their small orbs
         * need and the open strand takes the rest. Each sector fans its beads on the outer ring, an open strand split
         * into category arcs when it holds several categories.
         */
        const drawWeb = () => {
            const {width: w, height: h} = web.getBoundingClientRect();
            if (!data || w < 40 || h < 40) return;
            drawnSize = `${Math.round(w)}x${Math.round(h)}`;
            const hadFocus = web.contains(document.activeElement);
            web.setAttribute('viewBox', `0 0 ${w} ${h}`);
            fontFamily = getComputedStyle(web).fontFamily || 'sans-serif';
            const groups = strands;
            const narrow = w < 700, tiny = w < 460;
            // The trail above and the legend below the web keep their own room where they lie over it.
            const top = narrow ? trail.offsetHeight + 6 : 0, bottom = getComputedStyle(legend).position === 'absolute' ? legend.offsetHeight + 8 : 0;
            const cx = w / 2, cy = top + (h - top - bottom) / 2 + (narrow ? 0 : 6);
            // Room beyond the outer ring for bead labels, then the rings: the outer one for beads, the inner for groups.
            const labelRoom = tiny ? 74 : narrow ? 86 : 122;
            const outer = Math.max(110, (h - top - bottom) / 2 - labelRoom - 16);
            const stretch = Math.min(1.65, Math.max(.3, (w / 2 - labelRoom - 12) / outer));
            const inner = outer * (narrow ? .47 : .37);
            const centreR = tiny ? 24 : narrow ? 28 : Math.max(30, Math.min(44, outer * .17));
            // On a tall narrow web the group ring is widened so its orbs clear the centre; rings between blend the two.
            const innerStretch = Math.max(stretch, Math.min(1.2, (centreR + (narrow ? 17 : 22) + 10) / inner));
            const stretchAt = r => r <= inner ? innerStretch : r >= outer ? stretch : innerStretch + (stretch - innerStretch) * (r - inner) / (outer - inner);
            const at = (r, a) => { const s = stretchAt(r); return [cx + r * s * Math.cos(a), cy + r * Math.sin(a)]; };
            const dirOf = (x, y) => { const d = Math.hypot(x - cx, y - cy) || 1; return [(x - cx) / d, (y - cy) / d]; };
            // The length of the stretched ring between two angles, and n angles spaced evenly along it.
            const arcLen = (r, a0, a1) => {
                let len = 0, [px, py] = at(r, a0);
                for (let i = 1; i <= 48; i++) { const [x, y] = at(r, a0 + (a1 - a0) * i / 48); len += Math.hypot(x - px, y - py); px = x; py = y; }
                return len;
            };
            const spaced = (r, a0, a1, n) => {
                const steps = 96, cum = [0];
                let [px, py] = at(r, a0);
                for (let i = 1; i <= steps; i++) { const [x, y] = at(r, a0 + (a1 - a0) * i / steps); cum.push(cum[i - 1] + Math.hypot(x - px, y - py)); px = x; py = y; }
                const out = [];
                for (let k = 0; k < n; k++) {
                    const want = cum[steps] * (k + .5) / n;
                    let i = 1;
                    while (i < steps && cum[i] < want) i++;
                    out.push(a0 + (a1 - a0) * (i - 1 + (want - cum[i - 1]) / Math.max(1e-6, cum[i] - cum[i - 1])) / steps);
                }
                return out;
            };

            const n = groups.length, openKey = path[0] ?? null, focusCat = path.length > 1 ? path[1] : null;
            const maxCount = Math.max(1, ...groups.map(group => group.count));
            // A group orb's radius follows its size; squeezed beside an open strand, it shrinks.
            const orbR = group => openKey && group.key !== openKey ? (narrow ? 10 : 12) : Math.round((narrow ? 13 : 15) + (narrow ? 4 : 7) * Math.sqrt(group.count / maxCount));
            const first = -Math.PI / 2 + Math.PI / Math.max(1, n);
            let sectors = groups.map((group, index) => ({a: first + TAU * index / n, span: TAU / n}));
            const openIndex = groups.findIndex(group => group.key === openKey);
            if (openIndex >= 0 && n > 1) {
                // Each squeezed group gets the arc its orb needs where it lands (the ring is stretched, so this is
                // measured), and the open strand fills the gap they leave. Two passes settle where each one lands.
                const need = index => 2 * orbR(groups[index]) + (narrow ? 6 : 8);
                let openSpan = TAU / 2, spans = [];
                for (let pass = 0; pass < 2; pass++) {
                    spans = [];
                    let start = sectors[openIndex].a + openSpan / 2, used = 0;
                    for (let k = 1; k < n; k++) {
                        const index = (openIndex + k) % n;
                        let span = .02;
                        while (span < TAU / n && arcLen(inner, start, start + span) < need(index)) span += .01;
                        spans.push([index, start, span]);
                        start += span;
                        used += span;
                    }
                    openSpan = Math.max(TAU * .3, TAU - used);
                }
                const squeezed = sectors.slice();
                for (const [index, start, span] of spans) squeezed[index] = {a: start + span / 2, span};
                const [, firstStart] = spans[0], [, lastStart, lastSpan] = spans[spans.length - 1];
                const o0 = lastStart + lastSpan - TAU, o1 = firstStart;
                squeezed[openIndex] = {a: (o0 + o1) / 2, span: o1 - o0};
                sectors = squeezed;
            }

            lookup = new Map();
            const drawn = [], navList = [{id: 'centre', el: null}];
            const threads = svg('g', {class: 'oghma-map-dim'}), silks = svg('g'), beads = svg('g'), orbs = svg('g'), bands = svg('g');

            // The web's frame: radial threads at and between the groups, and sagging rings across them.
            const anchors = [];
            for (const sector of sectors) {
                const count = Math.max(1, Math.round(sector.span / (TAU / 28)));
                for (let k = 0; k < count; k++) anchors.push(sector.a - sector.span / 2 + sector.span * (k + .5) / count);
            }
            anchors.sort((left, right) => left - right);
            for (const a of anchors) {
                const [x0, y0] = at(centreR + 10, a), [x1, y1] = at(outer + 6, a);
                threads.append(svg('line', {x1: x0, y1: y0, x2: x1, y2: y1, class: 'oghma-map-thread'}));
            }
            if (anchors.length > 1) {
                for (const r of [centreR + 26, inner, (inner + outer) / 2, outer - 16]) {
                    let d = '';
                    anchors.forEach((a, index) => {
                        const next = anchors[(index + 1) % anchors.length] + (index === anchors.length - 1 ? TAU : 0);
                        const [x0, y0] = at(r, a), [x1, y1] = at(r, next), [qx, qy] = at(r * .93, (a + next) / 2);
                        d += (index ? '' : `M${x0.toFixed(1)} ${y0.toFixed(1)}`) + `Q${qx.toFixed(1)} ${qy.toFixed(1)} ${x1.toFixed(1)} ${y1.toFixed(1)}`;
                    });
                    threads.append(svg('path', {d, class: 'oghma-map-thread'}));
                }
            }

            const beadFont = tiny ? 10.5 : narrow ? 11.5 : 12, slotPx = tiny ? 14 : narrow ? 15 : 16;
            let shownInOpen = 0, totalInOpen = 0;
            groups.forEach((group, index) => {
                const {a, span} = sectors[index];
                const isOpen = openKey === group.key;
                const [gx, gy] = at(inner, a), rg = orbR(group);
                const gid = 'g:' + group.key;
                lookup.set(gid, {type: 'group', group});
                const [sx0, sy0] = at(centreR + 9, a);
                silks.append(svg('line', {x1: sx0, y1: sy0, x2: gx, y2: gy, class: 'oghma-map-spoke kind-' + group.kind, 'data-edge': gid}));

                // The group's name runs along its spoke from the orb. When it does not fit before the bead ring, the fan
                // leaves a gap where the spoke meets the ring and the name runs out through it.
                const [dx, dy] = dirOf(gx, gy), left = dx < 0;
                const spokeA = a + ((Math.atan2(stretch * dy, dx) - a) % TAU + TAU + Math.PI) % TAU - Math.PI;
                const startX = gx + dx * (rg + 7), startY = gy + dy * (rg + 7);
                const reach = r => { const [x, y] = at(r, spokeA); return Math.hypot(x - startX, y - startY); };
                const groupFont = narrow ? 11.5 : 12.5;
                const gapSlots = textWidth(group.label, groupFont, 700) + 24 > reach(outer - 12) ? Math.ceil(30 / slotPx) : 0;

                // Which beads hang on this strand: {kind: 'article', item} or {kind: 'more', count, cat, paging, text}.
                const pad = Math.min(.04, span * .06);
                const a0 = a - span / 2 + pad, a1 = a + span / 2 - pad;
                const capacity = Math.max(1, Math.floor(arcLen(outer, a0, a1) / slotPx) - gapSlots);
                let slots = [];
                const cats = [];
                if (!group.collapsed && !isOpen) {
                    const limit = Math.min(capacity, openKey ? SQUEEZED_FAN : CLOSED_FAN);
                    const take = group.items.length <= limit ? group.items.length : limit - 1;
                    slots = group.items.slice(0, take).map(item => ({kind: 'article', item}));
                    if (group.items.length > take) slots.push({kind: 'more', count: group.items.length - take});
                } else if (isOpen) {
                    const byCat = new Map();
                    for (const item of group.items) {
                        if (!byCat.has(item.category)) byCat.set(item.category, []);
                        byCat.get(item.category).push(item);
                    }
                    const entries = [...byCat].sort((left, right) => right[1].length - left[1].length);
                    totalInOpen = group.items.length;
                    const single = focusCat !== null ? byCat.get(focusCat) : entries.length === 1 ? entries[0][1] : null;
                    if (single) {
                        // One category: a page of it, and "+N more" turns the page.
                        const per = single.length <= capacity ? single.length : Math.max(1, capacity - 1);
                        const pages = Math.ceil(single.length / per), at0 = (page % pages) * per;
                        slots = single.slice(at0, at0 + per).map(item => ({kind: 'article', item}));
                        if (single.length > per) slots.push({kind: 'more', count: single.length - slots.length, cat: focusCat ?? undefined, paging: true});
                        if (focusCat !== null) cats.push({cat: focusCat, from: 0, to: slots.length, total: single.length});
                        shownInOpen = slots.filter(slot => slot.kind === 'article').length;
                        totalInOpen = single.length;
                    } else if (group.items.length <= capacity) {
                        for (const [cat, items] of entries) {
                            cats.push({cat, from: slots.length, to: slots.length + items.length, total: items.length});
                            slots.push(...items.map(item => ({kind: 'article', item})));
                        }
                        shownInOpen = group.items.length;
                    } else {
                        // Several categories: each gets beads by its size and closes with "+N more", which narrows the
                        // strand to it. When there are more categories than fit, a last bead pages through them.
                        const perPage = entries.length * 2 > capacity ? Math.max(1, Math.floor((capacity - 1) / 2)) : entries.length;
                        const pages = Math.ceil(entries.length / perPage), at0 = (page % pages) * perPage;
                        const shown = entries.slice(at0, at0 + perPage);
                        const room = capacity - shown.length - (pages > 1 ? 1 : 0);
                        const shownTotal = shown.reduce((sum, [, items]) => sum + items.length, 0);
                        for (const [cat, items] of shown) {
                            const share = Math.max(1, Math.floor(room * items.length / shownTotal));
                            const take = items.length <= share + 1 ? items.length : share;
                            const from = slots.length;
                            slots.push(...items.slice(0, take).map(item => ({kind: 'article', item})));
                            if (items.length > take) slots.push({kind: 'more', count: items.length - take, cat});
                            cats.push({cat, from, to: slots.length, total: items.length});
                            shownInOpen += take;
                        }
                        if (pages > 1) slots.push({kind: 'more', paging: true, text: `+${number(entries.length - shown.length)} more categories ›`,
                            describe: `${number(entries.length - shown.length)} more categories in ${group.label}`});
                    }
                }
                let angles = spaced(outer, a0, a1, slots.length + gapSlots);
                if (gapSlots) {
                    const nearest = angles.map((angle, k) => [Math.abs(angle - spokeA), k]).sort((x, y) => x[0] - y[0]).slice(0, gapSlots).map(([, k]) => k);
                    angles = angles.filter((angle, k) => !nearest.includes(k));
                }

                // The group orb, flat in its colour with its count, a badge for what it learned in play, and its name
                // along its spoke on a flat dark plate.
                const g = svg('g', {class: `oghma-map-node oghma-map-group kind-${group.kind}${group.gain ? ' is-gain' : ''}${isOpen ? ' is-open' : ''}`,
                    'data-id': gid, role: 'button', 'aria-expanded': String(isOpen),
                    'aria-label': `${group.label}: ${number(group.count)} articles${group.gain ? `, ${number(group.gain)} learned in play` : ''}. `
                        + (isOpen ? 'Strand open.' : group.collapsed ? 'Reads common knowledge and opens it.' : 'Opens its strand.')});
                g.append(svg('circle', {cx: gx, cy: gy, r: Math.max(rg + 4, HIT_R + 2), class: 'oghma-map-hit'}),
                    svg('circle', {cx: gx, cy: gy, r: rg, class: 'oghma-map-dot'}),
                    svg('circle', {cx: gx, cy: gy, r: rg + 4, class: 'oghma-map-mark'}),
                    svg('text', {x: gx, y: gy, dy: '.35em', 'text-anchor': 'middle', 'font-size': rg < 13 ? 8.5 : rg < 18 ? 10 : 11.5, class: 'oghma-map-count', text: number(group.count)}));
                if (group.gain) {
                    const bx = gx + rg * .72, by = gy - rg * .72, br = group.gain > 99 ? 10 : 8;
                    const badge = svg('g', {class: 'oghma-map-badge'});
                    if (group.recent) badge.append(svg('circle', {cx: bx, cy: by, r: br + 2.5, class: 'oghma-map-recent'}));
                    badge.append(svg('circle', {cx: bx, cy: by, r: br}), svg('text', {x: bx, y: by, dy: '.35em', 'text-anchor': 'middle', 'font-size': 9.5, text: number(group.gain)}));
                    g.append(badge);
                }
                const deg = Math.atan2(dy, dx) * 180 / Math.PI + (left ? 180 : 0);
                const room = Math.max(40, reach(gapSlots ? outer + labelRoom - 8 : outer - 12));
                const name = fit(group.label, room - 12, groupFont, 700), nameWidth = textWidth(name, groupFont, 700) + 12;
                const tag = svg('g', {transform: `translate(${startX.toFixed(1)} ${startY.toFixed(1)}) rotate(${deg.toFixed(1)})`});
                tag.append(svg('rect', {x: left ? -nameWidth : 0, y: -10.5, width: nameWidth, height: 21, rx: 10.5, class: 'oghma-map-plate'}),
                    svg('text', {x: left ? -6 : 6, y: 0, dy: '.35em', 'text-anchor': left ? 'end' : 'start', 'font-size': groupFont, class: 'oghma-map-group-label', text: name}));
                if (name !== group.label) g.append(svg('title', {text: group.label}));
                g.append(tag);
                orbs.append(g);
                drawn.push({id: gid, x: gx, y: gy, el: g});
                navList.push({id: gid, parent: 'centre', el: g});

                // Category arcs just inside the bead ring of an open strand; each names its category along the arc.
                const catOf = [];
                if (isOpen && (cats.length > 1 || focusCat !== null)) {
                    const half = (angles.length > 1 ? angles[1] - angles[0] : .05) / 2;
                    const rb = outer - 14;
                    for (const c of cats) {
                        if (c.to <= c.from) continue;
                        const ca0 = angles[c.from] - half * .8, ca1 = angles[c.to - 1] + half * .8;
                        const [bx0, by0] = at(rb, ca0);
                        let d = `M${bx0.toFixed(1)} ${by0.toFixed(1)}`;
                        for (let i = 1; i <= 24; i++) { const [x, y] = at(rb, ca0 + (ca1 - ca0) * i / 24); d += `L${x.toFixed(1)} ${y.toFixed(1)}`; }
                        const cid = `c:${group.key}:${c.cat}`;
                        const label = categoryName(c.cat), focused = focusCat === c.cat;
                        const band = svg('g', {class: `oghma-map-node oghma-map-cat kind-${group.kind}${focused ? ' is-focus-cat' : ''}`, 'data-id': cid, role: 'button',
                            'aria-label': `${label}: ${number(c.total)} articles. ${focused ? 'Shows all categories.' : 'Shows only this category.'}`});
                        band.append(svg('path', {d, class: 'oghma-map-hit', fill: 'none', stroke: 'transparent', 'stroke-width': HIT_R * 2, 'pointer-events': 'stroke'}),
                            svg('path', {d, class: 'oghma-map-cat-band'}));
                        // The name reads along the arc when it fits, kept upright on the lower half.
                        const length = arcLen(rb, ca0, ca1);
                        if (length > 34) {
                            const lower = Math.sin((ca0 + ca1) / 2) > .05, rr = rb - (lower ? 6 : 9);
                            const from = lower ? ca1 : ca0, to = lower ? ca0 : ca1;
                            let rd = '';
                            for (let i = 0; i <= 24; i++) { const [x, y] = at(rr, from + (to - from) * i / 24); rd += (i ? 'L' : 'M') + x.toFixed(1) + ' ' + y.toFixed(1); }
                            const pathId = `oghma-map-arc-${index}-${c.from}`;
                            band.append(svg('path', {d: rd, id: pathId, fill: 'none', stroke: 'none'}),
                                svg('text', {class: 'oghma-map-cat-label', 'font-size': 10.5, dy: lower ? '.75em' : '0'},
                                    svg('textPath', {href: '#' + pathId, startOffset: '50%', 'text-anchor': 'middle', text: fit(`${label} · ${number(c.total)}`, length - 6, 10.5, 600)})));
                        }
                        band.append(svg('title', {text: `${label}: ${number(c.total)}`}));
                        bands.append(band);
                        lookup.set(cid, {type: 'cat', cat: c.cat});
                        navList.push({id: cid, parent: gid, el: band});
                        for (let k = c.from; k < c.to; k++) catOf[k] = cid;
                    }
                }

                // The beads: silk from the group orb, the bead, and its name along its own spoke outside the ring.
                slots.forEach((slot, k) => {
                    const [bx, by] = at(outer, angles[k]);
                    const article = slot.kind === 'article', item = slot.item;
                    const id = article ? articleId(item) : `m:${group.key}:${slot.cat ?? ''}:${k}`;
                    const [qx, qy] = at(inner + (outer - inner) * .62, a + (angles[k] - a) * .9);
                    silks.append(svg('path', {d: `M${gx.toFixed(1)} ${gy.toFixed(1)}Q${qx.toFixed(1)} ${qy.toFixed(1)} ${bx.toFixed(1)} ${by.toFixed(1)}`, class: 'oghma-map-silk kind-' + group.kind, 'data-edge': id}));
                    const classes = ['oghma-map-node', article ? 'oghma-map-article' : 'oghma-map-more-bead', 'kind-' + group.kind];
                    if (article && item.gain) classes.push('is-gain');
                    if (article && item.gain?.recent) classes.push('is-recent');
                    if (article && item.access === 'advanced') classes.push('is-advanced');
                    if (article && selected === item.topic) classes.push('is-selected');
                    const label = article ? (item.gain ? '✦ ' : '') + title(item.topic) : slot.text ?? `+${number(slot.count)} more${slot.paging ? ' ›' : ''}`;
                    let describe = slot.describe ?? `${number(slot.count ?? 0)} more in ${group.label}${slot.cat !== undefined ? ', ' + categoryName(slot.cat) : ''}`;
                    if (article) describe = `${title(item.topic)}: ${item.access}${item.gain ? ', learned in play' : ''}${item.gain?.recent ? ', recent' : ''}, ${categoryName(item.category)}`;
                    const bead = svg('g', {class: classes.join(' '), 'data-id': id, 'data-topic': article ? item.topic : null, role: 'button', 'aria-label': describe});
                    const rb = article ? (item.gain ? 5.5 : 4.5) : 5;
                    bead.append(svg('circle', {cx: bx, cy: by, r: HIT_R, class: 'oghma-map-hit'}));
                    if (article && item.gain?.recent) bead.append(svg('circle', {cx: bx, cy: by, r: rb + 2.5, class: 'oghma-map-recent'}));
                    bead.append(svg('circle', {cx: bx, cy: by, r: rb, class: 'oghma-map-dot'}), svg('circle', {cx: bx, cy: by, r: rb + (article && item.gain?.recent ? 5 : 3.5), class: 'oghma-map-mark'}));
                    const [ux, uy] = dirOf(bx, by), lft = ux < 0;
                    const weight = article && item.gain ? 700 : 400;
                    const shown = fit(label, labelRoom - 8, beadFont, weight), shownWidth = textWidth(shown, beadFont, weight);
                    const offset = rb + (article && item.gain?.recent ? 7 : 5);
                    const tag = svg('g', {transform: `translate(${(bx + ux * offset).toFixed(1)} ${(by + uy * offset).toFixed(1)}) rotate(${(Math.atan2(uy, ux) * 180 / Math.PI + (lft ? 180 : 0)).toFixed(1)})`});
                    tag.append(svg('rect', {x: lft ? -shownWidth - 2 : -2, y: -8, width: shownWidth + 4, height: 16, class: 'oghma-map-hit'}),
                        svg('text', {x: 0, y: 0, dy: '.35em', 'text-anchor': lft ? 'end' : 'start', 'font-size': beadFont, class: 'oghma-map-label', text: shown}));
                    bead.append(tag);
                    if (shown !== label) bead.append(svg('title', {text: label}));
                    beads.append(bead);
                    lookup.set(id, article ? {type: 'article', item} : {type: 'more', groupKey: group.key, cat: slot.cat, paging: !!slot.paging});
                    drawn.push({id, x: bx, y: by, el: bead, from: [gx, gy]});
                    navList.push({id, parent: catOf[k] ?? gid, el: bead});
                });
            });

            // The centre: the NPC's portrait in a flat gold ring, or its initials, with its name curved under the ring.
            // While a strand is open or a search is on it names that level instead and goes back.
            const query = search.value.trim();
            const backLabel = focusCat !== null ? categoryName(focusCat) : openKey ? groupOf(openKey)?.label ?? '' : query ? 'Search' : '';
            const frame = {x: cx - centreR, y: cy - centreR, width: 2 * centreR, height: 2 * centreR, rx: centreR * 2 / 7};
            const centre = svg('g', {class: 'oghma-map-centre', 'data-id': 'centre', role: backLabel ? 'button' : 'img', 'aria-label': backLabel ? `${backLabel}: back` : data.name},
                svg('circle', {cx, cy, r: centreR + 6, class: 'oghma-map-mark'}),
                svg(backLabel ? 'circle' : 'rect', {...(backLabel ? {cx, cy, r: centreR} : frame), class: 'oghma-map-centre-dot'}));
            if (backLabel) {
                const size = narrow ? 11 : 12.5;
                centre.append(svg('circle', {cx, cy, r: centreR, class: 'oghma-map-centre-rim'}),
                    svg('text', {x: cx, y: cy - 3, 'text-anchor': 'middle', 'font-size': size, class: 'oghma-map-centre-name', text: fit(backLabel, centreR * 1.75, size, 700)}),
                    svg('text', {x: cx, y: cy + 12, 'text-anchor': 'middle', 'font-size': narrow ? 10 : 11, class: 'oghma-map-back', text: '‹ back'}));
            } else {
                centre.append(portrait && !faceFailed ? face(cx, cy, centreR) : monogram(cx, cy, centreR),
                    svg('rect', {...frame, class: 'oghma-map-centre-rim'}));
                // The name curves under the portrait, or over it when a group orb sits below (an odd number of groups).
                const below = sector => Math.abs(Math.atan2(Math.sin(sector.a - Math.PI / 2), Math.cos(sector.a - Math.PI / 2))) < .6;
                const over = sectors.some(below);
                const rr = centreR + (over ? 12 : 20);
                const s0 = over ? Math.PI * 1.03 : Math.PI * .97;
                const s1 = over ? Math.PI * 1.97 : Math.PI * .03;
                centre.append(svg('path', {id: 'oghma-map-name', d: `M${cx + rr * Math.cos(s0)} ${cy + rr * Math.sin(s0)}A${rr} ${rr} 0 0 ${over ? 1 : 0} ${cx + rr * Math.cos(s1)} ${cy + rr * Math.sin(s1)}`, fill: 'none', stroke: 'none'}),
                    svg('text', {class: 'oghma-map-centre-curve', 'font-size': Math.min(13.5, Math.max(11, centreR * .3))},
                        svg('textPath', {href: '#oghma-map-name', startOffset: '50%', 'text-anchor': 'middle', text: data.name})));
            }
            navList[0].el = centre;
            layer.replaceChildren(threads, silks, bands, beads, orbs, centre);
            setNav(navList, hadFocus);

            // Each node moves from where it was drawn last, or out from its group orb when new. Only transform and
            // opacity change, and nothing moves for reduced motion.
            if (!matchMedia('(prefers-reduced-motion: reduce)').matches) {
                for (const node of drawn) {
                    const old = previous.get(node.id), from = old ?? node.from;
                    if (!from) continue;
                    const mx = from[0] - node.x, my = from[1] - node.y;
                    if (Math.abs(mx) + Math.abs(my) < 1) continue;
                    node.el.animate([{transform: `translate(${mx}px, ${my}px)`, opacity: old ? 1 : 0}, {transform: 'none', opacity: 1}], {duration: MOTION_MS, easing: 'cubic-bezier(.2, .8, .2, 1)'});
                }
                silks.animate([{opacity: 0}, {opacity: 1}], {duration: MOTION_MS});
            }
            previous = new Map(drawn.map(node => [node.id, [node.x, node.y]]));

            empty.hidden = n > 0;
            empty.textContent = nothingShown();
            more.hidden = n === 0;
            if (openIndex >= 0) more.textContent = `${number(shownInOpen)} of ${number(totalInOpen)} on the web · all in the list`;
            else if (query) more.textContent = 'Each strand shows its best matches · all in the list';
            else more.textContent = narrow ? 'Tap a group to open its strand' : 'Click a group to open its strand · arrow keys move, Enter opens';
        };

        // The NPC's portrait with rounded corners for the centre. If it does not load, the initials take its place from then on.
        let faceFailed = false;
        const face = (cx, cy, r) => {
            // The picture is drawn three orbs wide from its top, so a head and shoulders portrait shows the face.
            const image = svg('image', {href: portrait, x: cx - r * 1.5, y: cy - r * 1.02, width: r * 3, height: r * 3,
                preserveAspectRatio: 'xMidYMin slice', 'clip-path': 'url(#oghma-map-face)', class: 'oghma-map-face'});
            image.addEventListener('error', () => { faceFailed = true; image.replaceWith(monogram(cx, cy, r)); }, {once: true});
            const cut = svg('clipPath', {id: 'oghma-map-face'}, svg('rect', {x: cx - r, y: cy - r, width: 2 * r, height: 2 * r, rx: r * 2 / 7}));
            const group = svg('g', {}, cut, image);
            return group;
        };

        // The NPC's initials for the centre when it has no portrait: the first and last words, past "the" and "of".
        const monogram = (cx, cy, r) => {
            const words = (data?.name ?? '').split(/\s+/).filter(word => word && !/^(the|of)$/i.test(word));
            const letters = words.length > 1 ? words[0][0] + words[words.length - 1][0] : (words[0] ?? '?').slice(0, 2);
            return svg('text', {x: cx, y: cy, dy: '.35em', 'text-anchor': 'middle', 'font-size': Math.round(r * .68), class: 'oghma-map-monogram', text: letters.toUpperCase()});
        };

        // What the web and the list say when nothing is shown.
        const nothingShown = () => search.value.trim() ? 'No article matches.' : 'Nothing to show with these filters.';

        /**
         * Keyboard: the web is one tab stop (a roving tabindex). Left and Right go round a node's siblings, Down goes
         * out to its first child (opening a group first), Up goes in, Enter or Space opens, Escape goes back and Home
         * goes to the centre. Each node knows its parent: centre, group, category arc, bead.
         */
        let navNodes = new Map(), navKids = new Map(), current = null;
        const setNav = (nodes, hadFocus) => {
            navNodes = new Map(nodes.map(node => [node.id, node]));
            navKids = new Map();
            for (const node of nodes) {
                if (!node.parent) continue;
                if (!navKids.has(node.parent)) navKids.set(node.parent, []);
                navKids.get(node.parent).push(node.id);
            }
            if (!navNodes.has(current)) current = navKids.get('centre')?.[0] ?? 'centre';
            roving();
            if (hadFocus) navNodes.get(current)?.el.focus({preventScroll: true});
        };
        const roving = () => { for (const node of navNodes.values()) node.el.setAttribute('tabindex', node.id === current ? '0' : '-1'); };
        const move = id => {
            if (!id || !navNodes.has(id)) return;
            current = id;
            roving();
            navNodes.get(id).el.focus({preventScroll: true});
        };
        web.addEventListener('keydown', event => {
            const node = navNodes.get(current);
            if (!node || event.altKey || event.ctrlKey || event.metaKey) return;
            const siblings = navKids.get(node.parent) ?? [current], at = siblings.indexOf(current);
            const step = delta => siblings[(at + delta + siblings.length) % siblings.length];
            const actions = {
                ArrowRight: () => move(step(1)), ArrowLeft: () => move(step(-1)),
                ArrowDown: () => { const kids = navKids.get(current); if (kids?.length) move(kids[0]); else activate(current, true); },
                ArrowUp: () => move(node.parent),
                Enter: () => activate(current), ' ': () => activate(current),
                Escape: () => back(), Home: () => move('centre'),
            };
            if (!actions[event.key] || (event.key === 'Escape' && !path.length && !search.value.trim())) return;
            event.preventDefault();
            actions[event.key]();
        });
        web.addEventListener('focusin', event => {
            const id = event.target.closest?.('[data-id]')?.dataset.id;
            if (id && navNodes.has(id)) { current = id; roving(); trace(id); }
        });
        web.addEventListener('focusout', event => { if (!web.contains(event.relatedTarget)) untrace(); });
        // Pointing at a node lights its path; clicking opens it.
        web.addEventListener('pointerover', event => {
            const id = event.target.closest?.('[data-id]')?.dataset.id;
            if (id && id !== 'centre') trace(id);
        });
        web.addEventListener('pointerout', event => { if (!event.relatedTarget?.closest?.('[data-id]')) untrace(); });
        web.addEventListener('click', event => {
            const id = event.target.closest?.('[data-id]')?.dataset.id;
            if (id) activate(id);
        });

        // What choosing a node does: a group opens or closes its strand (reading common knowledge first), a category
        // arc narrows the strand to it or widens it back, "+N more" opens, narrows or pages the strand, an article
        // opens in the reader. From the keyboard (descend) a group stays open and focus moves to its first child.
        const activate = async (id, descend = false) => {
            if (id === 'centre') { back(); return; }
            const node = lookup.get(id);
            if (!node) return;
            if (node.type === 'article') { showArticle(node.item); return; }
            if (node.type === 'group') {
                if (node.group.collapsed) {
                    if (!(await load(true))) return;
                    go([node.group.key]);
                } else go(path[0] === node.group.key && !descend ? [] : [node.group.key]);
            } else if (node.type === 'cat') go(path[1] === node.cat ? [path[0]] : [path[0], node.cat]);
            else if (path[0] !== node.groupKey) go([node.groupKey]);
            else if (!node.paging && node.cat !== undefined && path.length === 1) go([node.groupKey, node.cat]);
            else { page++; drawWeb(); }
            if (descend) move(navKids.get(id)?.[0]);
        };
        // Goes back one level: from a category to its strand, from a strand to the whole web, then clears the search.
        // Focus stays on the node that was open.
        const back = () => {
            if (path.length > 1) current = `c:${path[0]}:${path[1]}`;
            else if (path.length) current = 'g:' + path[0];
            if (path.length) go(path.slice(0, -1));
            else if (search.value.trim()) { search.value = ''; draw(); }
        };

        // Lights a node's path back to the centre (the nodes and the threads into them), dims the rest of the web and
        // lights the node's row in the list.
        const trace = (id, scroll = true) => {
            untrace();
            if (!navNodes.has(id)) return;
            web.classList.add('is-tracing');
            for (let at = id; at; at = navNodes.get(at)?.parent) {
                for (const part of web.querySelectorAll(`[data-id="${CSS.escape(at)}"], [data-edge="${CSS.escape(at)}"]`)) part.classList.add('is-lit');
            }
            hotRow(id, scroll);
        };
        const untrace = () => {
            web.classList.remove('is-tracing');
            for (const part of web.querySelectorAll('.is-lit')) part.classList.remove('is-lit');
            hotRow(null);
        };
        // Lights one row of the list; from the web, the row is scrolled into the list's view.
        const hotRow = (id, scroll = false) => {
            for (const row of list.querySelectorAll('.is-hot')) row.classList.remove('is-hot');
            const row = id ? list.querySelector(`[data-id="${CSS.escape(id)}"]`) : null;
            if (!row) return;
            row.classList.add('is-hot');
            if (!scroll) return;
            if (row.offsetTop < list.scrollTop) list.scrollTop = row.offsetTop;
            else if (row.offsetTop + row.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = row.offsetTop + row.offsetHeight - list.clientHeight;
        };

        // The list beside the web, for reading and for keyboard and screen reader use: every article of the open
        // strand (or category), every match of a search, or else the groups.
        const drawList = query => {
            const open = strands.find(group => group.key === path[0]);
            let heading, rows;
            if (open) {
                const items = path.length > 1 ? open.items.filter(item => item.category === path[1]) : open.items;
                heading = `${open.label}${path.length > 1 ? ' · ' + categoryName(path[1]) : ''} · ${number(items.length)}`;
                rows = items.map(articleRow);
            } else if (query) {
                const items = strands.flatMap(group => group.items);
                heading = `Search · ${number(items.length)}`;
                rows = items.map(articleRow);
            } else {
                heading = strands.length ? `${data.name} · ${number(strands.length)} ${strands.length === 1 ? 'group' : 'groups'}` : '';
                rows = strands.map(group => row({id: 'g:' + group.key, kind: group.kind, hub: true, gain: group.gain, recent: group.recent,
                    name: group.label, meta: number(group.count), open: () => activate('g:' + group.key)}));
            }
            listTitle.textContent = rows.length ? heading : '';
            list.replaceChildren(...rows);
            if (!rows.length) list.append(el('li', {class: 'oghma-map-empty', text: nothingShown()}));
        };
        // One list row: a button that does what its node does, lighting its node in the web while pointed at.
        const row = ({id, kind, hub = false, gain, recent, topic = null, name, meta, open}) => {
            const classes = ['oghma-map-row', 'kind-' + kind, hub ? 'is-hub' : 'is-article'];
            if (gain) classes.push('is-gain');
            if (recent) classes.push('is-recent');
            if (topic && selected === topic) classes.push('is-selected');
            const button = el('button', {type: 'button', class: 'oghma-map-row-button chim-btn-ghost chim-btn-sm'},
                el('span', {class: 'oghma-map-row-name', text: name}),
                el('span', {class: 'oghma-map-row-meta', text: meta}));
            button.addEventListener('click', open);
            const item = el('li', {class: classes.join(' '), 'data-id': id, 'data-topic': topic}, button);
            item.addEventListener('mouseenter', () => { if (navNodes.has(id)) trace(id, false); else hotRow(id); });
            item.addEventListener('mouseleave', untrace);
            return item;
        };
        const articleRow = item => row({id: articleId(item), kind: kindOf(item.group), gain: !!item.gain, recent: !!item.gain?.recent, topic: item.topic,
            name: (item.gain ? '✦ ' : '') + title(item.topic), meta: item.access, open: () => showArticle(item)});

        // Marks the chosen article in the web and the list without redrawing, so focus stays where it was.
        const select = topic => {
            selected = topic;
            for (const node of host.querySelectorAll('.is-selected')) node.classList.remove('is-selected');
            for (const node of host.querySelectorAll(`[data-topic="${CSS.escape(topic)}"]`)) node.classList.add('is-selected');
        };

        // Shows one article as the NPC reads it, read from the server; a slower earlier answer is ignored.
        const showArticle = async item => {
            select(item.topic);
            const mine = ++articleGeneration;
            const heading = el('h4', {class: 'kind-' + kindOf(item.group), text: title(item.topic)});
            const facts = [categoryName(item.category), item.access === 'advanced' ? 'Advanced level' : 'Basic level'];
            if (item.gain) facts.push(item.gain.kind === 'knows' ? '✦ Learned in play: knows them' : '✦ Learned in play: heard a fact');
            const factLine = el('p', {class: 'oghma-map-facts' + (item.gain ? ' is-gain' : ''), text: facts.join(' · ')});
            details.replaceChildren(heading, factLine, el('p', {class: 'oghma-map-loading', text: 'Loading…'}));
            let response, body;
            try {
                response = await fetch(base + '?topic=' + encodeURIComponent(item.topic), {cache: 'no-store', headers: {Accept: 'application/json'}, signal: AbortSignal.timeout(10000)});
                body = await response.json();
            } catch {
                body = null;
            }
            if (mine !== articleGeneration) return;
            let content = el('p', {class: 'oghma-map-loading', text: typeof body?.error === 'string' ? body.error : 'This article could not be read.'});
            if (response?.ok && typeof body?.item?.content === 'string') content = el('p', {class: 'oghma-map-content', text: body.item.content});
            details.replaceChildren(heading, factLine, content);
        };

        let searchTimer = 0;
        refresh.addEventListener('click', () => load(commonLoaded));
        search.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => { if (data) draw(); }, SEARCH_DELAY_MS);
        });
        for (const box of [onlyPlay, onlyAdvanced]) box.addEventListener('change', () => { if (data) draw(); });
        details.append(el('p', {class: 'oghma-map-loading', text: 'Choose an article to read it as this NPC does.'}));
        // The web is drawn in its own pixels, so it is drawn again when its size changes, and first when a hidden tab shows.
        new ResizeObserver(() => {
            const {width, height} = web.getBoundingClientRect();
            if (data && `${Math.round(width)}x${Math.round(height)}` !== drawnSize) drawWeb();
        }).observe(web);

        let started = false;
        return {show: () => { if (!started) { started = true; load(false); } }};
    }

    window.ChimNpcOghmaMap = {mount};
})();
