/**
 * Control Panel › Playthrough Management › Other timelines: rollbacks kept as timeline branches.
 * GET /edit/timelines lists {threshold_days, branches:[{branch_id, playthrough_id, active, cause, status, from_gamets,
 * to_gamets, days, events, memories, rows, created_at, decided_at}]}. POST /edit/timelines/{branch_id}/keep or /delete
 * with {} answers one; delete purges the archived rows and asks for confirmation first. Only the archive changes:
 * the live timeline is always the loaded save's. Every request sends X-Chim-Request: timelines with a JSON
 * Content-Type, as the route's same-origin check requires. Every write is followed by a fresh read.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.control-page[data-control-tab="storage"]');
    const section = root?.querySelector('[data-timelines]');
    const content = section?.querySelector('[data-tl-content]');
    const statusLine = section?.querySelector('[data-tl-status]');
    const errorLine = section?.querySelector('[data-tl-error]');
    if (!root || !section || !content || !statusLine || !errorLine) return;
    const PATH = root.dataset.apiBase + '/timelines';
    const MARKER = 'timelines';

    const el = (tag, props = {}, ...children) => {
        const node = document.createElement(tag);
        Object.entries(props).forEach(([key, value]) => {
            if (value === null || value === undefined || value === false) return;
            if (key === 'text') node.textContent = String(value);
            else if (key === 'className') node.className = value;
            else node.setAttribute(key, value === true ? '' : String(value));
        });
        children.flat().forEach(child => { if (child !== null && child !== undefined && child !== false) node.append(child); });
        return node;
    };
    const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
    const validBranch = item => isObject(item) && typeof item.branch_id === 'string' && typeof item.playthrough_id === 'string'
        && ['pending', 'kept', 'discarded', 'restored'].includes(item.status) && Number.isFinite(item.days)
        && Number.isInteger(item.events) && Number.isInteger(item.memories) && Number.isInteger(item.rows);
    const plural = (count, one, many) => `${count} ${count === 1 ? one : many}`;
    const STATUS = {pending: 'Not answered', kept: 'Kept', discarded: 'Deleted', restored: 'Back in play'};

    let busy = false;

    const say = message => { errorLine.textContent = ''; statusLine.textContent = message; };
    const alarm = message => { statusLine.textContent = ''; errorLine.textContent = message; };

    async function request(url, body) {
        const write = body !== undefined;
        let reply;
        try {
            reply = await fetch(url, {
                method: write ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': MARKER},
                ...(write ? {body: JSON.stringify(body)} : {}),
            });
        } catch {
            throw new Error('The server could not be reached.');
        }
        const value = await reply.json().catch(() => null);
        if (!reply.ok) {
            const code = isObject(value) && typeof value.error === 'string' ? value.error : '';
            if (reply.status === 403) throw new Error('The server refused this request. Reload the page and try again.');
            if (code === 'discarded') throw new Error('That timeline was already deleted, so it cannot be kept.');
            if (code === 'restored') throw new Error('You loaded a save from that timeline, so it is in play again.');
            if (code === 'not_found') throw new Error('That timeline no longer exists.');
            throw new Error('The server answered HTTP ' + reply.status + '.');
        }
        if (!isObject(value)) throw new Error('The server sent an answer this page cannot read.');
        return value;
    }

    const when = value => {
        const date = new Date(value);
        if (Number.isNaN(date.getTime())) return String(value);
        return `${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0')} ${date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0')}`;
    };

    function render(data) {
        content.replaceChildren();
        content.setAttribute('aria-busy', 'false');
        const branches = data.branches;
        const threshold = data.threshold_days > 0
            ? `Rollbacks of ${data.threshold_days} in-game day${data.threshold_days === 1 ? '' : 's'} or more are kept here until you answer them (Memory setting “Keep Rollbacks Of At Least”).`
            : 'Rollbacks are deleted without asking (threshold 0).';
        content.append(el('p', {className: 'pt-copy-help', text: threshold}));
        if (branches.length === 0) {
            content.append(el('p', {className: 'empty-state', text: 'No other timelines.'}));
            return;
        }
        const rows = branches.map(branch => {
            const actions = el('div', {className: 'pt-copy-restore'});
            if (branch.status === 'pending') {
                const keep = el('button', {type: 'button', className: 'btn-base btn-secondary', text: 'Keep'});
                keep.addEventListener('click', () => decide(branch, 'keep'));
                actions.append(keep);
            }
            if (branch.status === 'pending' || branch.status === 'kept') {
                const remove = el('button', {type: 'button', className: 'btn-base pt-copy-danger-quiet', text: 'Delete…'});
                remove.addEventListener('click', () => decide(branch, 'delete'));
                actions.append(remove);
            }
            const went = `${branch.days} in-game day${branch.days === 1 ? '' : 's'}`
                + (branch.cause === 'save' ? ' (found at a save)' : '');
            return el('tr', {},
                el('th', {scope: 'row', text: when(branch.created_at)}),
                el('td', {title: 'Save ID ' + branch.playthrough_id}, window.SaveLabel.nameOf(saves, branch.playthrough_id),
                    branch.active ? ' (playing now)' : ''),
                el('td', {text: went}),
                el('td', {text: `${plural(branch.events, 'event', 'events')}, ${plural(branch.memories, 'memory', 'memories')}`}),
                el('td', {}, el('span', {className: 'status-pill pt-copy-inactive', text: STATUS[branch.status]})),
                el('td', {}, actions));
        });
        content.append(el('div', {className: 'table-container pt-copy-table-container', tabindex: '0', role: 'region', 'aria-labelledby': 'tl-title'},
            el('table', {className: 'pt-copy-table'},
                el('caption', {className: 'visually-hidden', text: 'Other timelines'}),
                el('thead', {}, el('tr', {},
                    el('th', {scope: 'col', text: 'Made'}),
                    el('th', {scope: 'col', text: 'Save'}),
                    el('th', {scope: 'col', text: 'Went Back'}),
                    el('th', {scope: 'col', text: 'Holds'}),
                    el('th', {scope: 'col', text: 'Status'}),
                    el('th', {scope: 'col', text: 'Answer'}))),
                el('tbody', {}, rows))));
    }

    // Save labels by playthrough_id (save-label.js), read with the list.
    let saves = new Map();

    async function load() {
        content.setAttribute('aria-busy', 'true');
        try {
            const data = await request(PATH);
            saves = await window.SaveLabel.load(root.dataset.apiBase);
            if (!Array.isArray(data.branches) || !data.branches.every(validBranch) || !Number.isFinite(data.threshold_days)) {
                throw new Error('The server sent an answer this page cannot read.');
            }
            render(data);
        } catch (error) {
            content.replaceChildren(el('p', {className: 'empty-state', text: 'Timelines could not be loaded.'}));
            content.setAttribute('aria-busy', 'false');
            alarm(error.message);
        }
    }

    async function decide(branch, decision) {
        if (busy) return;
        if (decision === 'delete' && !window.confirm(
            `Delete this timeline for good? ${plural(branch.events, 'event', 'events')} and ${plural(branch.memories, 'memory', 'memories')} from it cannot be brought back. Your current game is not changed.`)) {
            return;
        }
        busy = true;
        try {
            await request(`${PATH}/${encodeURIComponent(branch.branch_id)}/${decision}`, {});
            say(decision === 'keep' ? 'The timeline is kept.' : 'The timeline was deleted.');
        } catch (error) {
            alarm(error.message);
        } finally {
            busy = false;
            await load();
        }
    }

    load();
})();
