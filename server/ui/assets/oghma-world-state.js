/** World State panel at the top of World Oghma (Oghma Infinium → World Oghma tab): where the active playthrough
    stands, read from the milestones World Oghma's rules match.
    - one header line: how the Civil War stands, the furthest main quest step and holds per side;
    - a strip of the nine Civil War holds, coloured by the side that holds them, each with its sitting Jarl once the
      game has reported one;
    - a collapsed World Events list of every tracked event, one card per story. A happened event shows its day and the
      text NPCs learn from it; one that has not happened yet is greyed out, with that text in its tooltip.
    Read only. Every value enters the page as a text node or an attribute value, never as markup. */
ChimUi.page('oghma-world-state', ctx => {
    'use strict';
    const root = ctx.root;
    const h = ctx.h;
    const GAME_DAY = 10000000;
    const $ = selector => root.querySelector(selector);
    const statusBox = $('[data-ws-status]');
    const holdsBox = $('[data-ws-holds]');
    const eventsBox = $('[data-ws-events]');
    const eventsSummary = $('[data-ws-events-summary]');
    const sectionsBox = $('[data-ws-sections]');
    const SIDES = {imperial: 'Imperial', sons: 'Stormcloak'};
    const WAR = {imperial: ['is-imperial', 'Imperial victory'], sons: ['is-sons', 'Stormcloak victory'], truce: ['is-truce', 'Truce'],
        war: ['is-war', 'Civil War ongoing']};
    let controller = null;
    let data = null;
    const str = value => typeof value === 'string' || typeof value === 'number' ? String(value) : '';
    const day = gamets => Number.isSafeInteger(gamets) ? `Day ${Math.floor(gamets / GAME_DAY).toLocaleString()}` : '';
    // "the player", capitalised at the start of a sentence, so third-person facts read correctly.
    const playerLabel = before => /(^|[.!?])\s*$/.test(before) ? 'The player' : 'the player';
    const plain = text => str(text).split('{{player}}').reduce((out, part) => out + playerLabel(out) + part);
    const playerText = text => {
        const parts = str(text).split('{{player}}');
        return parts.flatMap((part, index) => index === 0 ? [part]
            : [h('em', {class: 'oghma-ws-player', text: playerLabel(parts[index - 1])}), part]);
    };

    // Header line: the war's state badge, the furthest main quest step and holds per side.
    const renderStatus = () => {
        const s = data.summary ?? {};
        const war = WAR[s.civil_war] ?? WAR.war;
        statusBox.replaceChildren(...[
            h('span', {class: `oghma-ws-badge ${war[0]}`, text: war[1]}),
            h('span', {class: 'oghma-ws-fact'}, h('span', {class: 'oghma-ws-fact-label', text: 'Main Quest'}),
                str(s.main_quest) || 'Not started'),
            h('span', {class: 'oghma-ws-fact'}, h('span', {class: 'oghma-ws-fact-label', text: 'Holds'}),
                h('span', {class: 'oghma-ws-side is-imperial', text: `${Number(s.holds?.imperial) || 0} Imperial`}), ' · ',
                h('span', {class: 'oghma-ws-side is-sons', text: `${Number(s.holds?.sons) || 0} Stormcloak`})),
            data.playthrough_active ? null : h('span', {class: 'oghma-muted', text: 'No active save. Load a save in the game first.'}),
        ].filter(Boolean));
    };

    // Hold strip: one chip per Civil War hold; a hold that changed hands is tinted and shows the day; the tooltip is what NPCs learned.
    // The Jarl line appears once the game has reported the hold's Jarl, the Wanted line while the player has a bounty there.
    const renderHolds = () => {
        const holds = Array.isArray(data.holds) ? data.holds : [];
        holdsBox.replaceChildren(...holds.map(hold => {
            const side = SIDES[hold.side] ? hold.side : '';
            let when = '';
            if (Number.isSafeInteger(hold.gamets)) when = `${hold.changed ? 'Taken' : 'Retaken'} ${day(hold.gamets)}`;
            return h('li', {class: `oghma-ws-hold ${side ? 'is-' + side : ''}${hold.changed ? ' is-changed' : ''}`,
                title: plain(hold.text) || `${str(hold.name)}: ${SIDES[side] || 'unknown'} since the war began`},
            h('span', {class: 'oghma-ws-hold-name', text: str(hold.name)}),
            h('span', {class: 'oghma-ws-hold-side', text: when || SIDES[side] || 'Unknown'}),
            hold.jarl ? h('span', {class: 'oghma-ws-hold-jarl', text: hold.jarl.name ? `Jarl ${str(hold.jarl.name)}` : 'No Jarl'}) : null,
            Number(hold.bounty) > 0 ? h('span', {class: 'oghma-ws-hold-bounty', text: `Wanted · ${Number(hold.bounty).toLocaleString()} gold`, title: `Bounty in this hold: ${Number(hold.bounty).toLocaleString()} gold`}) : null);
        }));
    };

    // A thin bar filled to argDone of argTotal, for the events summary and each card.
    const progress = (argDone, argTotal) => {
        const bar = h('span', {class: 'oghma-ws-progress', 'aria-hidden': 'true'}, h('span', {}));
        bar.firstChild.style.width = `${argTotal > 0 ? Math.round((argDone / argTotal) * 100) : 0}%`;
        return bar;
    };

    // Events: one card per story, one line per event. A happened event shows its day and the text NPCs learn from it;
    // the others are greyed out and keep the text in their tooltip.
    const renderSections = () => {
        const sections = Array.isArray(data.sections) ? data.sections : [];
        const cards = sections.map(section => {
            const states = Array.isArray(section.states) ? section.states : [];
            const happened = states.filter(state => state.reached === true).length;
            return h('section', {class: `oghma-ws-card${happened ? ' has-reached' : ''}`, 'aria-label': str(section.title)},
                h('h3', {}, h('span', {text: str(section.title)}), h('span', {class: 'oghma-ws-count', text: `${happened}/${states.length}`})),
                progress(happened, states.length),
                h('ul', {}, states.map(state => h('li', {class: `oghma-ws-event${state.reached ? ' is-reached' : ''}`, title: state.reached ? null : plain(state.text)},
                    h('span', {class: 'oghma-ws-dot', role: 'img', 'aria-label': state.reached ? 'Happened' : 'Not yet'}),
                    h('span', {class: 'oghma-ws-label', text: str(state.label)}),
                    state.reached ? h('span', {class: 'oghma-ws-when', text: day(state.gamets)}) : null,
                    state.reached && state.text ? h('p', {class: 'oghma-ws-text'}, playerText(state.text)) : null))));
        });
        sectionsBox.replaceChildren(h('div', {class: 'oghma-ws-cards'}, cards));
    };

    // Loads the world state once and renders the panel, or shows the error in the header line.
    const start = async () => {
        controller = new AbortController();
        try {
            const response = await ctx.api.send(ctx.url.edit('/oghma-updates/world-state'), {signal: controller.signal}).catch(error => { throw error.cause || error; });
            if (response.status === 403) throw new Error('Open this page from this server or sign in to view it.');
            if (!response.ok || response.data === null || typeof response.data !== 'object') {
                throw new Error(typeof response.data?.error === 'string' && response.data.error ? response.data.error : 'The world state could not be loaded.');
            }
            data = response.data;
            renderStatus();
            renderHolds();
            const reached = Number(data.summary?.reached) || 0;
            const total = Number(data.summary?.total) || 0;
            eventsSummary.replaceChildren(
                h('span', {class: 'oghma-ws-events-title', text: 'World events'}),
                progress(reached, total),
                h('span', {class: 'oghma-ws-events-count', text: `${reached.toLocaleString()} of ${total.toLocaleString()} happened`}));
            eventsBox.hidden = false;
            renderSections();
        } catch (error) {
            if (error?.name === 'AbortError') return;
            statusBox.replaceChildren(h('span', {class: 'oghma-ws-error', role: 'alert', text: error?.message || 'The world state could not be loaded.'}));
        }
    };
    start();
    return () => controller?.abort();
}, {root: '.oghma-dynamic-rules-page'});
