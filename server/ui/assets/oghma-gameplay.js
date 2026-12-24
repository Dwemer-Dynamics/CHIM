/** Dynamic Oghma (Oghma Infinium → Dynamic Oghma tab), laid out like its sibling tabs:
    - a summary strip: whether it runs and reaches prompts, the entry counts and the worker's last pass;
    - the Settings card: every oghma.gameplay.* value, grouped, each linked to its row in Settings;
    - the entries table with the library toolbar (kind and status filters, search), count line and pager. Each entry
      shows its article, what was learned, who knows it, why it was written, a rumor's severity and the judge's verdict,
      when it happened and when it stops being told, with Suppress / Restore and, for a live rumor, Extend;
    - the Add Rumor form: a rumor by hand for one hold or everywhere (POST /oghma-updates/rumor);
    - with list=rumors, the Rumors list instead of the entries: one line per happening (GET /oghma-updates/rumors) with its
      source, severity, verdict, state, how far it has travelled and who knows it, a summary bar, and Suppress / Restore
      and Extend applied to every article the happening was written on.
    Entries are never edited here. Every value enters the page as a text node or an attribute value, never as markup. */
ChimUi.page('oghma-gameplay', ctx => {
    'use strict';
    const root = ctx.root;
    const h = ctx.h;
    const BASE = '/oghma-updates';
    const MARK = 'oghma-updates';
    const PAGE = 50;
    const GAME_DAY = 10000000;
    const $ = selector => root.querySelector(selector);
    const alertBox = $('[data-gp-alert]');
    const summaryBox = $('[data-gp-summary]');
    const settingsBox = $('[data-gp-settings]');
    const rowsBox = $('[data-gp-rows]');
    const rumorBox = $('[data-gp-rumor]');
    const rumorList = rowsBox?.dataset.gpList === 'rumors';
    // "All" lists who knows whom and facts; each fact shows its rumor steps, which Rumor Steps lists one by one.
    const KINDS = {knows: 'Who Knows Whom', fact: 'Facts', spread: 'Rumors Spread'};
    const KIND_BADGE = {knows: 'Knows', fact: 'Fact', spread: 'Rumor', renew: 'Renewed'};
    // Pending: nobody has heard it yet and it waits for the judge; an active rumor waiting for its verdict shows "Waiting" under Judge.
    const STATUSES = {active: 'Active', pending: 'Pending', suppressed: 'Suppressed'};
    const RULES = {talk: 'Talked together', party: 'Travelled together', heard_of: 'Heard of in a line',
        death: 'Death', crime: 'Witnessed crime', spread: 'Rumor spread', lore_heard: 'Heard about in a line', book: 'Heard a book read',
        follower: 'Party change', found: 'Place found', fight: 'Background Life fight', letter: 'Background Life letter',
        manual_rumor: 'Written by hand', renew: 'Repeated', group_deaths: 'Deaths at one place', dragon_kill: 'Dragon slain',
        stronger_kill: 'Far stronger foe killed', dragon_soul: 'Dragon soul absorbed', shout: 'Shout in town', transform: 'Transformation',
        reanimate: 'Raised the dead', jarl_change: 'New Jarl', hold_side: 'Hold changed sides', daily_scan: 'Daily scan'};
    const SEVERITIES = {minor: 'Minor', notable: 'Notable', major: 'Major', legendary: 'Legendary'};
    // Where a verdict by score came from: the judge or Decisions are off, or the model kept failing.
    const SCORE_REASONS = {off: 'judge off or no Decisions model', retry_window: 'the Decisions model did not answer in time'};
    const EXTEND_DAYS = 7;
    // The Rumors list's states; its default shows live and pending rumors, "all" every state.
    const RUMOR_STATES = {live: 'Live', pending: 'Pending', lore: 'Lore', suppressed: 'Suppressed', expired: 'Expired'};
    // A rumor's source: the trigger that wrote it, the daily scanner or the author; names differing from RULES.
    const SOURCE_NAMES = {group_deaths: 'Grouped deaths', jarl_change: 'Jarl change', daily_scan: 'Daily scanner', manual_rumor: 'Written by hand'};
    const REACH_STEPS = {witness: 'Witnesses', hold: 'Hold', faction: 'Factions', neighbour: 'Neighbours', common: 'All of Skyrim'};
    // How a basic knows edge reads for each reason; meeting is the default.
    const KNOWS_VERBS = {heard_of: 'has heard of', lore_heard: 'has heard about', book: 'has read about', letter: 'has exchanged letters with',
        fight: 'has fought'};
    const DEATHS = {killed: 'killed', died: 'died', murder: 'murdered by you', plain: 'reported by the game'};
    const CRIMES = {murder: 'murder', assault: 'assault', theft: 'theft', pickpocket: 'pickpocketing'};
    // How far a rumor of a severity travels (oghma.gameplay.rumors.reach.*).
    const REACHES = {witnesses: 'Witnesses', hold: 'Hold', neighbours: 'Neighbouring holds', skyrim: 'All of Skyrim'};
    const STEPS = {witness: 'the witnesses', hold: 'the hold', faction: 'their factions', neighbour: 'the neighbouring holds', common: 'all of Skyrim'};
    const HOLDS = {haafingar: 'Haafingar', hjaalmarch: 'Hjaalmarch', pale: 'The Pale', winterhold: 'Winterhold', eastmarch: 'Eastmarch',
        rift: 'The Rift', falkreath: 'Falkreath', reach: 'The Reach', whiterun: 'Whiterun', solstheim: 'Solstheim', common: 'All of Skyrim'};
    // Settings, grouped and named as in Settings → Context → Dynamic Oghma; a key not listed still shows under Other.
    const SETTING_GROUPS = [
        ['Switches', {'oghma.gameplay.enabled': 'Dynamic Oghma', 'oghma.gameplay.shadow': 'Shadow mode (record only)'}],
        ['Who Knows Whom', {'oghma.gameplay.knows.enabled': 'Who knows whom', 'oghma.gameplay.knows.talk_days': 'Talk days to know well',
            'oghma.gameplay.knows.party_days': 'Party days to know well',
            'oghma.gameplay.knows.bgl_counts': 'Background Life talks count', 'oghma.gameplay.knows.max_names_per_level': 'Names per article level'}],
        ['Facts', {'oghma.gameplay.facts.deaths': 'Deaths', 'oghma.gameplay.facts.crime_murder': 'Murder', 'oghma.gameplay.facts.crime_assault': 'Assault',
            'oghma.gameplay.facts.crime_theft': 'Theft', 'oghma.gameplay.facts.crime_pickpocket': 'Pickpocketing',
            'oghma.gameplay.facts.place_articles': 'Also on the place article', 'oghma.gameplay.facts.max_per_article_day': 'Facts per article per day'}],
        ['Rumors', {'oghma.gameplay.rumors.enabled': 'Rumors spread', 'oghma.gameplay.rumors.hold_days': 'Days to the hold',
            'oghma.gameplay.rumors.faction_days': 'Days to the factions', 'oghma.gameplay.rumors.neighbour_days': 'Big news: days to neighbours',
            'oghma.gameplay.rumors.common_days': 'Big news: days to all of Skyrim', 'oghma.gameplay.rumors.in_prompt': 'Rumors in dialogue',
            'oghma.gameplay.rumors.max_age_days': 'Oldest rumor told (days)', 'oghma.gameplay.rumors.judge': 'Decisions model judges rumors'}],
        ['Rumor Severity', {'oghma.gameplay.rumors.lifetime.minor': 'Minor: days told', 'oghma.gameplay.rumors.reach.minor': 'Minor: reach',
            'oghma.gameplay.rumors.lifetime.notable': 'Notable: days told', 'oghma.gameplay.rumors.reach.notable': 'Notable: reach',
            'oghma.gameplay.rumors.lifetime.major': 'Major: days told', 'oghma.gameplay.rumors.reach.major': 'Major: reach',
            'oghma.gameplay.rumors.lifetime.legendary': 'Legendary: days told', 'oghma.gameplay.rumors.reach.legendary': 'Legendary: reach',
            'oghma.gameplay.rumors.legendary_lore': 'Legendary becomes lore',
            'oghma.gameplay.rumors.retire_after_days': 'Delete ended rumors after (days)'}],
        ['Group Deaths & Daily Scanner', {'oghma.gameplay.rumors.group.window_hours': 'Group window (hours)',
            'oghma.gameplay.rumors.group.min_deaths': 'Deaths in a group', 'oghma.gameplay.rumors.scanner.enabled': 'Daily scanner',
            'oghma.gameplay.rumors.scanner.max_log_chars': 'Scanner log (characters)', 'oghma.gameplay.rumors.scanner.max_per_day': 'Scanner rumors per day'}],
        ['Advanced: Rumor Scores', {'oghma.gameplay.rumors.threshold.notable': 'Lowest notable score', 'oghma.gameplay.rumors.threshold.major': 'Lowest major score',
            'oghma.gameplay.rumors.threshold.legendary': 'Lowest legendary score', 'oghma.gameplay.rumors.points.death': 'Death',
            'oghma.gameplay.rumors.points.murder': 'Murder by you', 'oghma.gameplay.rumors.points.crime': 'Theft or pickpocketing',
            'oghma.gameplay.rumors.points.assault': 'Assault', 'oghma.gameplay.rumors.points.fight': 'Background Life fight',
            'oghma.gameplay.rumors.points.follower': 'Follower', 'oghma.gameplay.rumors.points.famous': 'Famous person',
            'oghma.gameplay.rumors.points.settlement': 'In a city or town', 'oghma.gameplay.rumors.points.witnessed': 'Witnessed',
            'oghma.gameplay.rumors.points.crowd': 'Seen by a crowd', 'oghma.gameplay.rumors.crowd_size': 'Crowd (witnesses)',
            'oghma.gameplay.rumors.points.bounty': 'Bounty', 'oghma.gameplay.rumors.points.big_bounty': 'Big bounty',
            'oghma.gameplay.rumors.bounty': 'Bounty (gold)', 'oghma.gameplay.rumors.big_bounty': 'Big bounty (gold)',
            'oghma.gameplay.rumors.points.extra_death': 'Extra death in a group', 'oghma.gameplay.rumors.points.dragon_kill': 'Dragon slain',
            'oghma.gameplay.rumors.points.stronger_kill': 'Stronger foe killed', 'oghma.gameplay.rumors.points.dragon_soul': 'Dragon soul',
            'oghma.gameplay.rumors.points.shout': 'Shout in town', 'oghma.gameplay.rumors.points.transform': 'Transformation',
            'oghma.gameplay.rumors.points.reanimate': 'Raised from the dead', 'oghma.gameplay.rumors.points.jarl_change': 'New Jarl',
            'oghma.gameplay.rumors.points.hold_side': 'Hold changes sides'}],
        ['Lore, Books & Places', {'oghma.gameplay.lore.enabled': 'Learn places and lore from lines', 'oghma.gameplay.lore.per_line': 'Topics learned per line',
            'oghma.gameplay.books.enabled': 'Followers learn from books', 'oghma.gameplay.books.topics_per_book': 'Topics per book',
            'oghma.gameplay.places.discovered': 'Places you find', 'oghma.gameplay.followers.enabled': 'Followers joining or leaving'}],
        ['Background Life', {'oghma.gameplay.bgl.enabled': 'Fights and letters count as meeting', 'oghma.gameplay.bgl.facts': 'Fight facts',
            'oghma.gameplay.bgl.letters': 'Letter facts'}],
        ['Per NPC & Worker', {'oghma.gameplay.npc.learns': 'NPCs learn from play', 'oghma.gameplay.npc.tracked': 'Others learn about NPCs',
            'oghma.gameplay.worker.batch': 'Events per worker batch'}],
    ];
    const params = new URLSearchParams(window.location.search);
    const param = (name, valid) => (valid(params.get(name) ?? '') ? params.get(name) : '');
    const filters = rumorList ? {
        list: 'rumors',
        status: param('status', value => value === 'all' || Object.hasOwn(RUMOR_STATES, value)),
        source: param('source', value => /^[a-z][a-z_]{0,31}$/.test(value)),
        severity: param('severity', value => Object.hasOwn(SEVERITIES, value)),
        hold: param('hold', value => value !== 'common' && Object.hasOwn(HOLDS, value)),
        q: (params.get('q') ?? '').slice(0, 200),
    } : {
        kind: param('kind', value => Object.hasOwn(KINDS, value)),
        status: param('status', value => Object.hasOwn(STATUSES, value)),
        q: (params.get('q') ?? '').slice(0, 200),
    };
    const number = Number(params.get('offset'));
    const offset = Number.isSafeInteger(number) && number >= 0 && number <= 100000 ? number : 0;
    const str = value => typeof value === 'string' || typeof value === 'number' ? String(value) : '';
    const url = (values = {}) => ctx.url.ui('/configuration', {tab: 'oghma', view: 'gameplay', ...filters, ...values}) + '#entries';
    // The summary strip's tiles open the Learned list with only their own filter.
    const learnedUrl = values => ctx.url.ui('/configuration', {tab: 'oghma', view: 'gameplay', ...values}) + '#entries';
    const settingUrl = key => ctx.url.ui('/configuration', {tab: 'settings', settings_tab: 'context-knowledge'}) + '#setting-global-' + key.replace(/[^a-z0-9]+/gi, '-');
    const showError = message => { alertBox.textContent = message; alertBox.hidden = !message; };
    const nodes = list => list.filter(node => node !== null && node !== undefined && node !== false);
    let controller = null;

    const selected = document.querySelector('.config-navigation [data-entity="oghma-custom"]');
    selected?.classList.add('active'); selected?.closest('.tab-group')?.classList.add('active'); selected?.setAttribute('aria-current', 'page');

    const get = async path => {
        const response = await ctx.api.send(ctx.url.edit(BASE + path), {signal: controller.signal}).catch(error => { throw error.cause || error; });
        if (response.status === 403) throw new Error('Open this page from this server or sign in to view it.');
        if (!response.ok || response.data === null || typeof response.data !== 'object') {
            throw new Error(typeof response.data?.error === 'string' && response.data.error ? response.data.error : 'Dynamic Oghma could not be loaded.');
        }
        return response.data;
    };

    // A knowledge tag as people read it: a hold by its name, an NPC name tag ("brand_shei") as "Brand Shei".
    const tagName = tag => HOLDS[tag] || tag.split('_').filter(Boolean).map(word => word[0].toUpperCase() + word.slice(1)).join(' ');
    const tagChips = (value, cls = 'oghma-class') => String(value ?? '').split(',').map(tag => tag.trim()).filter(Boolean)
        .map(tag => h('span', {class: cls, title: tag, text: tagName(tag)}));
    const playerText = text => {
        const parts = String(text ?? '').split('{{player}}');
        // "the player", capitalised at the start of a sentence, so third-person facts read correctly.
        const label = before => /(^|[.!?])\s*$/.test(before) ? 'The player' : 'the player';
        return parts.flatMap((part, index) => index === 0 ? [part]
            : [h('em', {class: 'oghma-gp-player', text: label(parts[index - 1])}), part]);
    };
    const dayOf = gamets => Math.floor(Number(gamets) / GAME_DAY);
    let nowGamets = null;
    // How long before the playthrough's newest event something happened, in game days.
    const ago = gamets => {
        if (nowGamets === null) return `Day ${dayOf(gamets).toLocaleString()}`;
        const days = dayOf(nowGamets) - dayOf(gamets);
        if (days <= 0) return 'Today';
        return days === 1 ? 'Yesterday' : `${days.toLocaleString()} days ago`;
    };
    const clock = value => {
        const date = typeof value === 'string' ? new Date(value) : null;
        return date && !Number.isNaN(date.getTime()) ? date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}) : null;
    };

    // Summary strip: state badges, four counts and the worker's last pass.
    const renderSummary = data => {
        const p = data.playthrough && typeof data.playthrough === 'object' ? data.playthrough : null;
        const rows = p?.rows ?? {};
        const total = name => Object.values(rows[name] ?? {}).reduce((sum, n) => sum + (Number(n) || 0), 0);
        const suppressed = Object.values(rows).reduce((sum, byStatus) => sum + (Number(byStatus?.suppressed) || 0), 0);
        let state = ['is-off', 'Off'];
        if (data.enabled === true) state = data.reaches_prompts === true ? ['is-on', 'Running'] : ['is-shadow', 'Shadow mode'];
        const w = data.worker && typeof data.worker === 'object' ? data.worker : null;
        const last = clock(w?.finished_at);
        const next = clock(w?.next_run_at);
        const workerText = w ? `Last checked ${last ?? '—'}${next ? ` · next ${next}` : ''}${w.failed ? ` · ${w.failed} failed` : ''}` : 'Waiting for the first check';
        // The playthrough reports event row ids, not counts, so the line only says whether game events are still waiting.
        const eventsText = save => (Number(save.latest_event_id) > Number(save.last_event_id) ? 'New game events waiting' : 'All game events read');
        const tile = (value, label, kind) => h('a', {class: 'oghma-gp-tile', href: learnedUrl({kind})},
            h('span', {class: 'oghma-gp-tile-value', text: Number(value).toLocaleString()}), h('span', {class: 'oghma-gp-tile-label', text: label}));
        summaryBox.replaceChildren(
            h('div', {class: 'oghma-gp-state'},
                h('span', {class: `oghma-gp-badge ${state[0]}`, text: state[1]}),
                h('span', {class: `oghma-gp-badge ${data.reaches_prompts === true ? 'is-on' : 'is-off'}`, text: data.reaches_prompts === true ? 'Used in NPC prompts' : 'Not used in prompts'}),
                h('span', {class: 'oghma-muted oghma-gp-worker', text: p ? `${workerText} · ${eventsText(p)}` : 'No save is active. Load a save in the game first.'})),
            h('div', {class: 'oghma-gp-tiles'},
                tile(total('knows'), 'Names Known', 'knows'),
                tile(total('fact'), 'Facts', 'fact'),
                tile(total('spread'), 'Rumors Spread', 'spread'),
                h('a', {class: 'oghma-gp-tile', href: learnedUrl({status: 'suppressed'})},
                    h('span', {class: 'oghma-gp-tile-value', text: suppressed.toLocaleString()}), h('span', {class: 'oghma-gp-tile-label', text: 'Suppressed'}))));
    };

    const settingValue = (item, value) => {
        if (item.type === 'bool') return value === true ? 'On' : 'Off';
        return (item.type === 'choice' && REACHES[value]) || str(value) || '—';
    };
    const renderSettings = settings => {
        const byKey = new Map(settings.map(item => [item.key, item]));
        const listed = new Set();
        const groups = SETTING_GROUPS.map(([title, labels]) => [title, Object.entries(labels).filter(([key]) => byKey.has(key))
            .map(([key, label]) => { listed.add(key); return [byKey.get(key), label]; })]);
        const rest = settings.filter(item => !listed.has(item.key)).map(item => [item, item.key]);
        if (rest.length) groups.push(['Other', rest]);
        settingsBox.replaceChildren(
            h('div', {class: 'oghma-gp-settings'}, groups.filter(([, rows]) => rows.length).map(([title, rows]) => h('div', {class: 'oghma-gp-settings-group'},
                h('h3', {text: title}),
                h('dl', {}, rows.flatMap(([item, label]) => {
                    const changed = JSON.stringify(item.value) !== JSON.stringify(item.default);
                    return [
                        h('dt', {}, h('a', {href: settingUrl(item.key), title: str(item.description), text: label})),
                        h('dd', {class: changed ? 'is-changed' : null, title: changed ? `Default: ${settingValue(item, item.default)}` : null, text: settingValue(item, item.value)}),
                    ];
                }))))),
            h('p', {class: 'oghma-muted', text: 'Values that differ from the default are highlighted. Talk, party and rumor numbers count game days.'}),
            h('div', {class: 'button-group'}, h('a', {class: 'action-button', href: settingUrl('oghma.gameplay.enabled'), text: 'Edit in Settings'})));
    };

    // What was learned, as a sentence: "Saadia knows Hulda well", the fact itself, or where a rumor reached.
    const readerTag = item => str(item.advanced_tags) || str(item.basic_tags);
    const entryCell = item => {
        const g = item.gameplay ?? {};
        const subject = tagName(str(item.topic));
        if (g.kind === 'knows') {
            const reader = h('strong', {text: tagName(readerTag(item))});
            if (str(item.advanced_tags)) return h('td', {}, reader, ` knows ${subject} well`);
            return h('td', {}, reader, ` ${KNOWS_VERBS[g.reason?.rule] || 'has met'} ${subject}`);
        }
        if (g.kind === 'spread') {
            return h('td', {}, `The rumor about ${subject} reached `, h('strong', {text: str(g.audience).split(',').filter(Boolean).map(tag => tagName(tag.trim())).join(', ')}));
        }
        return h('td', {class: 'oghma-gp-fact'}, playerText(item.basic_text));
    };
    // Who knows it: the reader of a knows edge; a fact's first audience, then each rumor step and when it arrived.
    const knownCell = item => {
        const g = item.gameplay ?? {};
        if (g.kind === 'knows') return h('td', {}, tagChips(readerTag(item), 'oghma-class oghma-class-basic'));
        if (g.kind === 'spread') return h('td', {}, tagChips(g.audience, 'oghma-class oghma-class-basic'));
        const first = tagChips(g.audience, 'oghma-class oghma-class-basic');
        const steps = (Array.isArray(g.spread) ? g.spread : []).filter(step => step && step.status === 'active').map(step => {
            const later = dayOf(step.gamets) - dayOf(item.gamets);
            return h('div', {class: 'oghma-gp-step', title: `Rumor step: ${STEPS[step.step] || str(step.step)}`},
                h('span', {class: 'oghma-gp-step-when', text: later <= 0 ? 'then' : `+${later}d`}), tagChips(step.tags, 'oghma-class oghma-gp-rumor'));
        });
        return h('td', {}, first.length ? h('div', {}, first) : h('div', {class: 'oghma-muted', text: 'no named witnesses'}), steps);
    };
    const whyCell = item => {
        const r = item.gameplay?.reason && typeof item.gameplay.reason === 'object' ? item.gameplay.reason : {};
        const detail = [];
        if (r.days !== undefined) detail.push(`${str(r.days)} game ${Number(r.days) === 1 ? 'day' : 'days'}`);
        if (r.death) detail.push(DEATHS[r.death] || str(r.death));
        if (r.crime) detail.push(CRIMES[r.crime] || str(r.crime));
        if (r.step) detail.push(`to ${STEPS[r.step] || str(r.step)}`);
        if (r.rumor_type) detail.push(str(r.rumor_type));
        return h('td', {}, h('div', {text: RULES[r.rule] || str(r.rule) || '—'}), detail.length ? h('div', {class: 'oghma-gp-sub', text: detail.join(' · ')}) : null);
    };
    // A rumor's severity (judged, or its score's until then) and its score.
    const severityCell = item => {
        const r = item.gameplay?.reason ?? {};
        if (!SEVERITIES[r.severity]) return h('td', {class: 'oghma-muted', text: '—'});
        return h('td', {}, h('span', {class: `oghma-gp-kind is-sev-${r.severity}`, text: SEVERITIES[r.severity]}),
            r.score !== undefined ? h('div', {class: 'oghma-gp-sub', text: `score ${str(r.score)}`}) : null);
    };
    // The rumor judge's verdict: the model's (with its confidence), by score, or still waiting.
    const judgeCell = item => {
        const g = item.gameplay ?? {};
        const j = g.judge;
        if (!j) {
            return SEVERITIES[g.reason?.severity] && item.status !== 'suppressed'
                ? h('td', {}, h('span', {class: 'oghma-gp-kind is-pending', text: 'Waiting'})) : h('td', {class: 'oghma-muted', text: '—'});
        }
        if (j.source === 'score') return h('td', {title: SCORE_REASONS[j.reason] || ''}, h('span', {class: 'oghma-gp-kind is-off', text: 'By score'}));
        const verdict = {spread: 'Spread', none: 'Not news', unsure: 'Unsure'}[j.verdict] || str(j.verdict);
        return h('td', {}, h('span', {class: `oghma-gp-kind is-judge-${str(j.verdict)}`, text: verdict}),
            typeof j.confidence === 'number' ? h('div', {class: 'oghma-gp-sub', text: `${Math.round(j.confidence * 100)}% sure`}) : null);
    };
    // When a rumor stops being told; a fact without a lifetime follows "Oldest rumor told".
    const expiresCell = (until, severity) => {
        if (!Number.isSafeInteger(until)) return h('td', {class: 'oghma-muted', text: '—'});
        const days = nowGamets === null ? null : Math.ceil((until - nowGamets) / GAME_DAY);
        let text = days === null ? `Day ${dayOf(until).toLocaleString()}` : (days <= 0 ? 'Expired' : (days === 1 ? 'in 1 day' : `in ${days.toLocaleString()} days`));
        // A legendary rumor stops being news but stays in its articles for good.
        if (severity === 'legendary') text = days !== null && days <= 0 ? 'Lore (for good)' : `News ${text}, then lore`;
        return h('td', {class: 'oghma-gp-when', title: `Told as news until game day ${dayOf(until).toLocaleString()}`, text});
    };
    // Extend: the rumor is told EXTEND_DAYS more game days (a renewal); the list reloads to show the new expiry.
    const extend = async (item, button) => {
        button.disabled = true;
        try {
            const result = await ctx.api.json(ctx.url.edit(`${BASE}/${encodeURIComponent(str(item.update_id))}/extend`), {method: 'POST', body: {days: EXTEND_DAYS}, purpose: MARK});
            showError(result.extended === true ? '' : 'This rumor already lives longer, or was extended today.');
            if (result.extended === true) window.location.assign(url({}));
            else button.disabled = false;
        } catch (error) {
            button.disabled = false;
            showError(error?.message || 'The rumor was not extended.');
        }
    };
    const setStatus = async (item, button) => {
        const next = item.status === 'suppressed' ? 'restore' : 'suppress';
        button.disabled = true;
        try {
            const result = await ctx.api.json(ctx.url.edit(`${BASE}/${encodeURIComponent(str(item.update_id))}/${next}`), {method: 'POST', body: {}, purpose: MARK});
            item.status = str(result.status) || (next === 'suppress' ? 'suppressed' : 'active');
            button.closest('tr').replaceWith(row(item));
            showError('');
        } catch (error) {
            button.disabled = false;
            showError(error?.message || 'The change was not saved.');
        }
    };
    const row = item => {
        const kind = str(item.gameplay?.kind);
        const off = item.status === 'suppressed';
        const button = h('button', {type: 'button', class: off ? 'action-button edit' : 'action-button', text: off ? 'Restore' : 'Suppress',
            'aria-label': `${off ? 'Restore' : 'Suppress'} the ${KIND_BADGE[kind] || 'entry'} on ${str(item.topic)}`});
        button.addEventListener('click', () => setStatus(item, button));
        const until = item.gameplay?.expires_gamets;
        const live = kind === 'fact' && item.status === 'active' && Number.isSafeInteger(until) && (nowGamets === null || until > nowGamets);
        const more = live ? h('button', {type: 'button', class: 'action-button edit', text: `+${EXTEND_DAYS} days`,
            'aria-label': `Tell the rumor on ${str(item.topic)} ${EXTEND_DAYS} more game days`}) : null;
        more?.addEventListener('click', () => extend(item, more));
        return h('tr', {class: off ? 'is-off' : null},
            h('td', {}, h('div', {class: 'oghma-gp-article', text: tagName(str(item.topic))}), h('div', {class: 'oghma-gp-topic', text: str(item.topic)}),
                h('div', {class: 'oghma-gp-badges'}, h('span', {class: `oghma-gp-kind is-${kind}`, text: KIND_BADGE[kind] || kind}),
                    item.source === 'manual' ? h('span', {class: 'oghma-gp-kind is-spread', text: 'By hand'}) : null,
                    item.status === 'pending' ? h('span', {class: 'oghma-gp-kind is-pending', text: 'Pending', title: 'Nobody has heard it yet; it waits for the rumor judge'}) : null,
                    off ? h('span', {class: 'oghma-gp-kind is-off', text: 'Suppressed'}) : null)),
            entryCell(item),
            knownCell(item),
            whyCell(item),
            severityCell(item),
            judgeCell(item),
            h('td', {class: 'oghma-gp-when', title: `Game day ${dayOf(item.gamets).toLocaleString()}`, text: ago(item.gamets)}),
            expiresCell(item.gameplay?.expires_gamets, item.gameplay?.reason?.severity),
            h('td', {}, h('div', {class: 'oghma-gp-actions'}, button, more)));
    };

    const filterLinks = (key, options, labelId) => h('div', {class: 'filter-buttons', role: 'group', 'aria-labelledby': labelId},
        h('a', {class: 'alphabet-button', href: url({[key]: '', offset: ''}), 'aria-current': filters[key] ? null : 'page', text: 'All'}),
        Object.entries(options).map(([value, text]) => h('a', {class: 'alphabet-button', href: url({[key]: value, offset: ''}), 'aria-current': filters[key] === value ? 'page' : null, text})));
    const emptyState = (filtered, playthrough) => {
        if (!playthrough) return h('div', {class: 'oghma-gp-empty'}, h('strong', {text: 'No save is active.'}), h('p', {text: 'Load a save in the game and this list fills in as you play.'}));
        if (filtered) {
            return h('div', {class: 'oghma-gp-empty'}, h('strong', {text: 'No entries match.'}),
                h('p', {}, h('a', {href: ctx.url.ui('/configuration', {tab: 'oghma', view: 'gameplay'}) + '#entries', text: 'Clear search and filters'})));
        }
        return h('div', {class: 'oghma-gp-empty'},
            h('strong', {text: 'Nothing learned from play yet.'}),
            h('p', {text: 'Entries appear here within a minute of these happening in game:'}),
            h('ul', {},
                h('li', {text: 'Two named NPCs talk to each other, or travel together in your party.'}),
                h('li', {text: 'Someone names an NPC in a line, such as "Have you seen Balgruuf?"'}),
                h('li', {text: 'A named NPC dies, or someone sees you steal, pickpocket or attack.'}),
                h('li', {text: 'A game day passes after a fact: the rumor spreads.'})));
    };
    const renderRows = reply => {
        const items = Array.isArray(reply.items) ? reply.items : [];
        const total = Number.isSafeInteger(reply.total) ? reply.total : items.length;
        const filtered = Boolean(filters.kind || filters.status || filters.q);
        const search = h('form', {class: 'search-container', role: 'search'},
            h('input', {type: 'text', name: 'q', value: filters.q, placeholder: 'Search articles, names or text...', 'aria-label': 'Search entries', maxlength: '200'}),
            h('button', {type: 'submit', class: 'action-button edit', text: 'Search'}));
        search.addEventListener('submit', event => { event.preventDefault(); window.location.assign(url({q: event.currentTarget.elements.namedItem('q').value.trim(), offset: ''})); });
        const toolbar = h('div', {class: 'chim-library-toolbar'},
            h('div', {class: 'chim-library-filters'},
                h('div', {class: 'chim-library-filter'}, h('strong', {class: 'chim-library-filter-label', id: 'oghma-gp-kind-label', text: 'Kind:'}), filterLinks('kind', KINDS, 'oghma-gp-kind-label')),
                h('div', {class: 'chim-library-filter'}, h('strong', {class: 'chim-library-filter-label', id: 'oghma-gp-status-label', text: 'Status:'}), filterLinks('status', STATUSES, 'oghma-gp-status-label'))),
            h('div', {class: 'action-container'}, search));
        const holder = h('div');
        const pager = ChimLibraryList.pagerHtml({offset, size: PAGE, total, hrefFor: value => url({offset: value ? String(value) : ''}), label: 'Dynamic Oghma pagination'});
        if (items.length) {
            holder.innerHTML = ChimLibraryList.countHtml({first: offset + 1, last: offset + items.length, total, noun: total === 1 ? 'entry' : 'entries', size: PAGE, offset});
        }
        const pagerHolder = h('div');
        pagerHolder.innerHTML = pager;
        rowsBox.replaceChildren(...nodes([
            toolbar,
            items.length ? holder.firstElementChild : null,
            items.length ? h('div', {class: 'table-container', tabindex: '0', role: 'region', 'aria-label': 'Dynamic Oghma entries'},
                h('table', {class: 'oghma-entries oghma-entries--gameplay'},
                    h('thead', {}, h('tr', {}, ['Article', 'Learned', 'Known To', 'Why', 'Severity', 'Judge', 'When', 'Expires', 'Actions']
                        .map(text => h('th', {scope: 'col', text})))),
                    h('tbody', {}, items.map(row)))) : emptyState(filtered, str(reply.playthrough_id) !== ''),
            pagerHolder.firstElementChild,
        ]));
    };

    // The Rumors list: one line per happening, its articles listed under its text.
    const dayText = gamets => `day ${dayOf(gamets).toLocaleString()}`;
    const sourceName = source => SOURCE_NAMES[source] || RULES[source] || source || '—';
    // The Rumors list's API path from the URL filters; no status means live and pending, "all" every state.
    const rumorPath = () => {
        const query = new URLSearchParams({limit: String(PAGE), offset: String(offset)});
        if (filters.status !== 'all') query.set('filter[status]', filters.status || 'live,pending');
        ['source', 'severity', 'hold'].forEach(key => { if (filters[key]) query.set(`filter[${key}]`, filters[key]); });
        if (filters.q) query.set('q', filters.q);
        return '/rumors?' + query;
    };
    // Reach so far: each step reached with its game day, then the next step due (its day, or after the verdict).
    const reachCell = item => {
        const steps = (Array.isArray(item.reach) ? item.reach : []).filter(step => Number.isSafeInteger(step.gamets))
            .map(step => h('div', {class: 'oghma-gp-reach'}, h('span', {text: REACH_STEPS[step.step] || str(step.step)}),
                h('span', {class: 'oghma-gp-step-when', text: dayText(step.gamets)})));
        const next = item.next && typeof item.next === 'object' ? item.next : null;
        return h('td', {}, steps.length ? steps : h('div', {class: 'oghma-muted', text: 'nobody yet'}),
            next ? h('div', {class: 'oghma-gp-reach is-due'}, h('span', {text: `Next: ${(REACH_STEPS[next.step] || str(next.step)).toLowerCase()}`}),
                h('span', {class: 'oghma-gp-step-when', text: Number.isSafeInteger(next.due_gamets) ? dayText(next.due_gamets) : 'after the verdict'})) : null);
    };
    // Who knows: the named witnesses (four, then a count) and the holds and factions the rumor reached.
    const whoCell = item => {
        const names = (Array.isArray(item.witnesses) ? item.witnesses : []).filter(tag => !Object.hasOwn(HOLDS, tag));
        const places = (Array.isArray(item.reach) ? item.reach : []).filter(step => step.step !== 'witness' && Number.isSafeInteger(step.gamets))
            .flatMap(step => (Array.isArray(step.tags) ? step.tags : []));
        const shown = names.slice(0, 4).map(tagName).join(', ');
        return h('td', {},
            names.length ? h('div', {title: names.map(tagName).join(', '), text: names.length > 4 ? `${shown} +${names.length - 4} more` : shown}) : null,
            places.length ? h('div', {class: 'oghma-gp-step'}, tagChips(places.join(','), 'oghma-class oghma-gp-rumor')) : null,
            !names.length && !places.length ? h('div', {class: 'oghma-muted', text: 'nobody yet'}) : null);
    };
    // Suppress, Restore or Extend every article of one happening with the existing per-row routes, then reload the list.
    // A row the route refuses (such as one already ended) does not stop the others; the first refusal is shown.
    const rumorAction = async (item, action, button) => {
        const rows = (Array.isArray(item.articles) ? item.articles : []).filter(row => (action === 'restore' ? row.status === 'suppressed' : row.status !== 'suppressed'));
        button.disabled = true;
        let extended = false;
        let failure = '';
        for (const row of rows) {
            try {
                const result = await ctx.api.json(ctx.url.edit(`${BASE}/${encodeURIComponent(str(row.update_id))}/${action}`),
                    {method: 'POST', body: action === 'extend' ? {days: EXTEND_DAYS} : {}, purpose: MARK});
                extended = extended || result.extended === true;
            } catch (error) {
                failure = failure || error?.message || 'The change was not saved.';
            }
        }
        showError(failure || (action === 'extend' && !extended ? 'This rumor already lives longer, or was extended today.' : ''));
        await loadRumors();
    };
    // One rumor line; legendaryLore says whether a legendary rumor stays as lore after it ends.
    const rumorRow = (item, legendaryLore) => {
        const off = item.state === 'suppressed';
        const reason = item.reason && typeof item.reason === 'object' ? item.reason : {};
        const label = str(item.text).replaceAll('{{player}}', 'the player').slice(0, 60);
        const toggle = h('button', {type: 'button', class: off ? 'action-button edit' : 'action-button', text: off ? 'Restore' : 'Suppress',
            'aria-label': `${off ? 'Restore' : 'Suppress'} the rumor "${label}"`});
        toggle.addEventListener('click', () => rumorAction(item, off ? 'restore' : 'suppress', toggle));
        const more = item.state === 'live' ? h('button', {type: 'button', class: 'action-button edit', text: `+${EXTEND_DAYS} days`,
            'aria-label': `Tell the rumor "${label}" ${EXTEND_DAYS} more game days`}) : null;
        more?.addEventListener('click', () => rumorAction(item, 'extend', more));
        const detail = (item.by_hand ? [str(reason.rumor_type), reason.where === 'everywhere' ? 'everywhere' : HOLDS[reason.where]] : [str(reason.place)]).filter(Boolean);
        if (item.renewals > 0) detail.push(`renewed ${item.renewals}×`);
        const articles = (Array.isArray(item.articles) ? item.articles : []).map(row => h('span', {class: `oghma-class${row.status === 'suppressed' ? ' is-off' : ''}`,
            title: `${str(row.topic)} (${STATUSES[row.status] || str(row.status)})`, text: tagName(str(row.topic))}));
        // severityCell and judgeCell read a Learned entry's shape.
        const view = {gameplay: {judge: item.judge, reason}, status: item.state};
        return h('tr', {class: off || item.state === 'expired' ? 'is-off' : null},
            h('td', {}, h('div', {class: 'oghma-gp-fact'}, playerText(item.text)), h('div', {class: 'oghma-gp-articles', title: 'Filed under'}, articles)),
            h('td', {}, h('div', {text: sourceName(str(item.source))}), detail.length ? h('div', {class: 'oghma-gp-sub', text: detail.join(' · ')}) : null),
            severityCell(view),
            judgeCell(view),
            h('td', {}, h('span', {class: `oghma-gp-kind is-state-${str(item.state)}`, text: RUMOR_STATES[item.state] || str(item.state)})),
            reachCell(item),
            whoCell(item),
            h('td', {class: 'oghma-gp-when', title: `Game day ${dayOf(item.gamets).toLocaleString()}`, text: ago(item.gamets)}),
            expiresCell(item.expires_gamets, legendaryLore ? reason.severity : null),
            h('td', {}, h('div', {class: 'oghma-gp-actions'}, toggle, more)));
    };
    // The summary bar: every rumor by state (each a filter link) and the rumors made today by source.
    const rumorSummary = summary => {
        const states = summary?.states && typeof summary.states === 'object' ? summary.states : {};
        const today = Object.entries(summary?.today && typeof summary.today === 'object' ? summary.today : {}).sort((a, b) => b[1] - a[1]);
        return h('div', {class: 'oghma-gp-rsummary'},
            h('div', {class: 'oghma-gp-tiles oghma-gp-tiles--rumors'}, Object.entries(RUMOR_STATES).map(([state, text]) => h('a', {class: 'oghma-gp-tile',
                href: url({status: state, offset: ''}), 'aria-current': filters.status === state ? 'page' : null},
                h('span', {class: 'oghma-gp-tile-value', text: (Number(states[state]) || 0).toLocaleString()}), h('span', {class: 'oghma-gp-tile-label', text})))),
            h('p', {class: 'oghma-muted oghma-gp-today', text: today.length
                ? `Made today: ${today.map(([source, count]) => `${sourceName(source)} ${Number(count).toLocaleString()}`).join(' · ')}` : 'No rumors made today.'}));
    };
    // The Rumors list: summary bar, toolbar, count, table (or why it is empty) and pager.
    const renderRumors = reply => {
        const items = Array.isArray(reply.items) ? reply.items : [];
        // A page emptied by an action (or an old link) steps back to the previous page.
        if (!items.length && offset > 0) {
            window.location.assign(url({offset: offset > PAGE ? String(offset - PAGE) : ''}));
            return;
        }
        const total = Number.isSafeInteger(reply.total) ? reply.total : items.length;
        if (nowGamets === null && Number.isSafeInteger(reply.now_gamets) && reply.now_gamets > 0) nowGamets = reply.now_gamets;
        // Some rumor exists in another state or outside the filters: say none match rather than none yet.
        const filtered = Object.values(reply.summary?.states ?? {}).some(count => Number(count) > 0);
        const select = (name, label, options) => h('select', {name, 'aria-label': label},
            h('option', {value: '', text: `Any ${label.toLowerCase()}`}),
            options.map(([value, text]) => h('option', {value, text, selected: filters[name] === value ? '' : null})));
        const sources = [...new Set([...(Array.isArray(reply.summary?.sources) ? reply.summary.sources : []), filters.source].filter(Boolean))];
        const search = h('form', {class: 'search-container oghma-gp-rsearch', role: 'search'},
            select('source', 'Source', sources.map(source => [source, sourceName(source)])),
            select('hold', 'Hold', Object.entries(HOLDS).filter(([tag]) => tag !== 'common')),
            h('input', {type: 'text', name: 'q', value: filters.q, placeholder: 'Search rumors, articles or names...', 'aria-label': 'Search rumors', maxlength: '200'}),
            h('button', {type: 'submit', class: 'action-button edit', text: 'Search'}));
        const apply = () => window.location.assign(url({source: search.elements.namedItem('source').value, hold: search.elements.namedItem('hold').value,
            q: search.elements.namedItem('q').value.trim(), offset: ''}));
        search.addEventListener('submit', event => { event.preventDefault(); apply(); });
        search.querySelectorAll('select').forEach(control => control.addEventListener('change', apply));
        const stateLinks = [['', 'Live & Pending'], ...Object.entries(RUMOR_STATES), ['all', 'All']].map(([value, text]) => h('a', {class: 'alphabet-button',
            href: url({status: value, offset: ''}), 'aria-current': filters.status === value ? 'page' : null, text}));
        const toolbar = h('div', {class: 'chim-library-toolbar'},
            h('div', {class: 'chim-library-filters'},
                h('div', {class: 'chim-library-filter'}, h('strong', {class: 'chim-library-filter-label', id: 'oghma-gp-rstate-label', text: 'Status:'}),
                    h('div', {class: 'filter-buttons', role: 'group', 'aria-labelledby': 'oghma-gp-rstate-label'}, stateLinks)),
                h('div', {class: 'chim-library-filter'}, h('strong', {class: 'chim-library-filter-label', id: 'oghma-gp-rsev-label', text: 'Severity:'}),
                    filterLinks('severity', SEVERITIES, 'oghma-gp-rsev-label'))),
            h('div', {class: 'action-container'}, search));
        const count = h('div');
        if (items.length) count.innerHTML = ChimLibraryList.countHtml({first: offset + 1, last: offset + items.length, total, noun: total === 1 ? 'rumor' : 'rumors', size: PAGE, offset});
        const pager = h('div');
        pager.innerHTML = ChimLibraryList.pagerHtml({offset, size: PAGE, total, hrefFor: value => url({offset: value ? String(value) : ''}), label: 'Rumors pagination'});
        let empty = h('div', {class: 'oghma-gp-empty'}, h('strong', {text: str(reply.playthrough_id) ? 'No rumors yet.' : 'No save is active.'}),
            h('p', {text: 'Deaths, witnessed crimes, fights and other news become rumors here within a minute; the daily scanner adds more.'}));
        if (filtered) {
            empty = h('div', {class: 'oghma-gp-empty'}, h('strong', {text: 'No rumors match.'}),
                h('p', {}, h('a', {href: ctx.url.ui('/configuration', {tab: 'oghma', view: 'gameplay', list: 'rumors', status: 'all'}) + '#entries', text: 'Show every rumor'})));
        }
        rowsBox.replaceChildren(...nodes([
            rumorSummary(reply.summary),
            toolbar,
            items.length ? count.firstElementChild : null,
            items.length ? h('div', {class: 'table-container', tabindex: '0', role: 'region', 'aria-label': 'Rumors'},
                h('table', {class: 'oghma-entries oghma-entries--rumors'},
                    h('thead', {}, h('tr', {}, ['Rumor', 'Source', 'Severity', 'Judge', 'Status', 'Reach so far', 'Who knows', 'When', 'Expires', 'Actions']
                        .map(text => h('th', {scope: 'col', text})))),
                    h('tbody', {}, items.map(item => rumorRow(item, reply.legendary_lore !== false))))) : empty,
            pager.firstElementChild,
        ]));
    };
    // Reloads the Rumors list after an action, keeping the filters and page.
    const loadRumors = async () => {
        try {
            renderRumors(await get(rumorPath()));
        } catch (error) {
            if (error?.name !== 'AbortError') showError(error?.message || 'The rumors could not be loaded.');
        }
    };

    // Add Rumor: the original CHIM's hand-written rumor, heard at once in one hold or everywhere.
    const renderRumorForm = () => {
        if (!rumorBox) return;
        const field = (label, control, hint) => h('label', {class: 'oghma-gp-field'}, h('span', {text: label}), control, hint ? h('small', {class: 'oghma-muted', text: hint}) : null);
        const where = h('select', {name: 'where', required: ''},
            h('option', {value: 'everywhere', text: 'Everywhere'}),
            Object.entries(HOLDS).filter(([tag]) => tag !== 'common').map(([tag, name]) => h('option', {value: tag, text: name})));
        const text = h('textarea', {name: 'text', rows: '2', maxlength: '400', required: '', placeholder: 'They say the Jarl has not slept since the dragon came...'});
        const type = h('input', {type: 'text', name: 'type', value: 'general', maxlength: '32', pattern: '[a-z][a-z0-9_]*'});
        const days = h('input', {type: 'number', name: 'lifetime_days', value: '7', min: '1', max: '365', required: ''});
        const status = h('p', {class: 'oghma-muted', role: 'status'});
        const submit = h('button', {type: 'submit', class: 'action-button', text: 'Add Rumor'});
        const form = h('form', {class: 'oghma-gp-rumor-form'},
            field('Where', where), field('Type', type, 'one word'), field('Game days', days),
            h('div', {class: 'oghma-gp-field oghma-gp-field--wide'}, field('Rumor', text)),
            h('div', {class: 'button-group'}, submit), status);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            submit.disabled = true;
            status.textContent = '';
            try {
                await ctx.api.json(ctx.url.edit(`${BASE}/rumor`), {method: 'POST', purpose: MARK,
                    body: {where: where.value, type: type.value.trim() || 'general', text: text.value.trim(), lifetime_days: Number(days.value)}});
                window.location.assign(url({kind: '', status: '', source: '', severity: '', hold: '', q: '', offset: ''}));
            } catch (error) {
                submit.disabled = false;
                status.textContent = error?.message || 'The rumor was not added.';
            }
        });
        rumorBox.replaceChildren(form);
    };

    const start = async () => {
        controller = new AbortController();
        renderRumorForm();
        const query = new URLSearchParams({limit: String(PAGE), offset: String(offset), 'filter[source]': 'gameplay', 'filter[kind]': filters.kind || 'learned'});
        if (filters.status) query.set('filter[status]', filters.status);
        if (filters.q) query.set('q', filters.q);
        const [statusResult, rowsResult] = await Promise.allSettled([get('/gameplay'), get(rumorList ? rumorPath() : '?' + query)]);
        if (statusResult.status === 'fulfilled') {
            const latest = statusResult.value.playthrough?.latest_gamets;
            nowGamets = Number.isSafeInteger(latest) ? latest : null;
            renderSummary(statusResult.value);
            renderSettings(Array.isArray(statusResult.value.settings) ? statusResult.value.settings : []);
        } else if (statusResult.reason?.name !== 'AbortError') {
            summaryBox.replaceChildren(h('p', {class: 'oghma-alert', role: 'alert', text: statusResult.reason?.message || 'The summary could not be loaded.'}));
            settingsBox.replaceChildren();
        }
        if (rowsResult.status === 'fulfilled' && Array.isArray(rowsResult.value.items)) {
            (rumorList ? renderRumors : renderRows)(rowsResult.value);
        } else if (rowsResult.reason?.name !== 'AbortError') {
            rowsBox.replaceChildren(h('p', {class: 'oghma-alert', role: 'alert', text: rowsResult.reason?.message || (rumorList ? 'The rumors could not be loaded.' : 'The entries could not be loaded.')}),
                h('div', {class: 'button-group'}, h('a', {class: 'action-button', href: url({}), text: 'Retry'})));
        }
    };
    start();
    return () => controller?.abort();
}, {root: '.oghma-gameplay-page'});
