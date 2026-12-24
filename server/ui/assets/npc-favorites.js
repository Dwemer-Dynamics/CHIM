/** Keeps favorite writes separate from card links and never retries an uncertain result. */
(() => {
    'use strict';
    const actions = new Map();
    let view = null, disposed = false;
    window.addEventListener('pagehide',event => { if (!event.persisted) { disposed = true; view = null; } });
    const valid = item => item && Number.isInteger(item.character_id) && item.character_id > 0 && item.character_id <= 2147483647 && [0,1].includes(item.npc_favorite);
    const paint = id => {
        if (disposed || !view?.current()) return;
        const item = view.items.get(id), action = actions.get(id);
        const button = view.buttons.get(id), status = view.statuses.get(id);
        if (!button || !status) return;
        const flag = item?.npc_favorite === 1;
        button.textContent = flag ? '★' : '☆';
        button.setAttribute('aria-pressed',String(flag));
        button.setAttribute('aria-label',(flag ? 'Remove ' : 'Mark ')+(item?.canonical_name || 'NPC #'+id)+(flag ? ' from favorites' : ' as favorite'));
        button.disabled = !view.editable || !valid(item);
        button.setAttribute('aria-disabled',String(button.disabled || !!action));
        const message = !valid(item) ? 'Favorite flag unavailable or unsupported. Open the editor to review it.' : action?.message || view.messages.get(id) || '';
        status.textContent = message; status.hidden = message === '';
    };
    // A new list may have loaded before an old write finished; never paint that old result into it.
    const bind = (root,{items,api,current,editable}) => {
        if (disposed) return;
        const records = new Map();
        for (const item of items) {
            const id = String(item.character_id);
            records.set(id,records.has(id) ? null : item);
        }
        const buttons = new Map([...root.querySelectorAll('[data-npc-favorite-id]')].map(button => [button.dataset.npcFavoriteId,button]));
        const statuses = new Map([...root.querySelectorAll('[data-npc-favorite-status]')].map(status => [status.dataset.npcFavoriteStatus,status]));
        const selected = {root,items:records,buttons,statuses,api,current,editable,messages:new Map()};
        view = selected;
        root.querySelector('[data-npc-favorite-reload]')?.addEventListener('click',() => { if (!disposed && current()) window.location.reload(); });
        root.querySelectorAll('[data-npc-favorite-id]').forEach(button => {
            const id = button.dataset.npcFavoriteId;
            paint(id);
            button.addEventListener('click',async event => {
                event.preventDefault(); event.stopPropagation();
                const item = records.get(id);
                if (disposed || !current() || !editable || !valid(item) || actions.has(id)) return;
                const expected = item.npc_favorite === 1, favorite = !expected;
                actions.set(id,{message:'Saving favorite…'}); paint(id);
                try {
                    const result = await api('/npc/'+id+'/favorite',{method:'PATCH',cache:'no-store',body:JSON.stringify({favorite,expected})});
                    if (!result || result.changed !== true || result.item?.character_id !== item.character_id || result.item.npc_favorite !== Number(favorite)) throw new Error('Favorite response could not be verified.');
                    if (disposed) return;
                    if (view === selected && current()) {
                        item.npc_favorite = Number(favorite); actions.delete(id);
                        selected.messages.set(id,'Favorite saved. Reload NPCs to update ordering and filters.');
                    } else actions.set(id,{message:'Favorite saved after this list loaded. Reload NPCs to review it before another change.'});
                } catch (error) {
                    if (disposed) return;
                    const message = !error.status || error.status >= 500
                        ? 'Favorite outcome unknown. Reload NPCs and review its saved flag before another change.'
                        : (error.status === 404 ? 'This NPC no longer exists. Reload NPCs.' : error.message+' Reload NPCs before another favorite change.');
                    actions.set(id,{message});
                }
                paint(id);
            });
        });
    };
    window.ChimNpcFavorites = {bind};
})();
