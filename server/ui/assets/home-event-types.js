/** Opens complete recorded event-type counts for Home's selected timeline. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.home-page');
    if (!root) return;
    const button = root.querySelector('[data-home-event-types]');
    const escape = value => String(value).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    let disposed = false, scope = null, epoch = 0, retire = null;
    // A scope change retires the open view before any old response can show another timeline.
    const select = value => {
        if (disposed) return;
        epoch++; retire?.();
        scope = typeof value === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value) ? value : null;
        button.disabled = scope === null;
    };
    window.ChimHomeEventTypes = {select};
    window.addEventListener('pagehide', event => { if (!event.persisted) { disposed = true; epoch++; retire?.(); } });
    button.addEventListener('click', () => {
        if (disposed || scope === null || retire) return;
        const selected = scope, token = epoch;
        const dialog = document.createElement('dialog');
        dialog.className = 'home-event-types-dialog home-catalog-dialog';
        dialog.setAttribute('aria-labelledby', 'home-event-types-heading');
        dialog.innerHTML = '<header class="chim-dialog-head"><h2 id="home-event-types-heading">Event Types</h2><button type="button" class="home-close chim-dialog-close" data-close aria-label="Close">&times;</button></header><p data-scope></p><p>Recorded events in this playthrough. Select a type to open it in Events.</p><p data-counts></p><nav class="home-pager" aria-label="Event type pages"><p data-status role="status">Loading…</p><button type="button" data-prev disabled>Previous</button><button type="button" data-next disabled>Next</button></nav><div class="home-mods-table" tabindex="0" role="region" aria-label="Recorded event types"><table><thead><tr><th scope="col">Event type</th><th scope="col">Count</th></tr></thead><tbody></tbody></table></div><footer class="chim-dialog-foot"><button type="button" data-refresh disabled>Refresh</button><button type="button" class="btn-cancel" data-close>Close</button></footer>';
        // The save ID stays in the page for modders but is not shown; the save is the one Home shows.
        dialog.querySelector('[data-scope]').hidden = true;
        dialog.querySelector('[data-scope]').textContent = 'Playthrough: ' + selected;
        document.body.append(dialog);
        let closed = false, reading = false, offset = 0, total = 0, sequence = 0, controller = null;
        const previous = dialog.querySelector('[data-prev]'), next = dialog.querySelector('[data-next]'), refresh = dialog.querySelector('[data-refresh]'), status = dialog.querySelector('[data-status]');
        const current = () => !disposed && !closed && token === epoch;
        const controls = () => { previous.disabled = reading || offset === 0; next.disabled = reading || offset + 50 >= total; refresh.disabled = reading; previous.hidden = next.hidden = total <= 50; };
        const close = () => {
            if (closed) return;
            closed = true; sequence++; controller?.abort(); dialog.close(); dialog.remove(); retire = null;
            if (!disposed && token === epoch) button.focus();
        };
        retire = close;
        dialog.querySelectorAll('[data-close]').forEach(button => button.addEventListener('click', close));
        dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
        // Donor modals close on an outside click; a click inside the panel never does.
        dialog.addEventListener('click', event => {
            const box = dialog.getBoundingClientRect();
            if (event.target === dialog && (event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom)) close();
        });
        const load = async requested => {
            if (!current() || reading) return;
            const generation = ++sequence;
            reading = true; controller?.abort(); controller = new AbortController(); controls(); status.textContent = 'Loading recorded event types…';
            try {
                for (let attempt = 0; attempt < 2; attempt++) {
                    const response = await fetch(root.dataset.apiBase + '/event-types?' + new URLSearchParams({playthrough:selected,limit:'50',offset:String(requested)}), {signal:controller.signal,cache:'no-store',headers:{Accept:'application/json'}});
                    const value = await response.json();
                    if (!current() || generation !== sequence) return;
                    if (!response.ok) throw new Error(value.error || 'Event types could not be loaded.');
                    if (value.scope !== 'playthrough' || value.playthrough_id !== selected || !Number.isSafeInteger(value.total) || value.total < 0 || !Number.isSafeInteger(value.total_events) || value.total_events < value.total
                        || (value.total === 0 && value.total_events !== 0) || value.limit !== 50 || value.offset !== requested || !Array.isArray(value.items) || value.items.length !== Math.min(50,Math.max(0,value.total-requested))) throw new Error('The complete event type page could not be verified.');
                    if (value.total > 0 && requested >= value.total) { if (attempt) throw new Error('Recorded types changed. Refresh to restart.'); requested = Math.floor((value.total-1)/50)*50; continue; }
                    const keys = new Set();
                    let sum = 0;
                    for (const item of value.items) {
                        if (!item || typeof item.event_type !== 'string' || keys.has(item.event_type) || !Number.isSafeInteger(item.event_count) || item.event_count < 1 || item.event_count > value.total_events) throw new Error('Event type counts are inconsistent. No partial page is shown.');
                        keys.add(item.event_type); sum += item.event_count;
                    }
                    if (!Number.isSafeInteger(sum) || sum > value.total_events || (requested === 0 && value.total <= 50 && sum !== value.total_events)) throw new Error('Event type totals are inconsistent. No partial page is shown.');
                    dialog.querySelector('tbody').innerHTML = value.items.map(item => '<tr><td>' + (item.event_type === '' ? '(empty recorded type)' : '<a href="' + escape(root.dataset.uiBase + '/?' + new URLSearchParams({section:'roleplay',tab:'events',playthrough:selected,event_type:item.event_type})) + '">' + escape(item.event_type) + '</a>') + '</td><td>' + item.event_count + '</td></tr>').join('');
                    offset = value.total ? requested : 0; total = value.total;
                    dialog.querySelector('[data-counts]').textContent = value.total_events + ' recorded events across ' + total + ' types.';
                    // The count line already names the totals; the range only matters when there is more than one page.
                    status.textContent = total > 50 ? (offset+1) + '–' + (offset+value.items.length) + ' of ' + total + ' types' : (total ? '' : 'No recorded events in this playthrough.');
                    return;
                }
            } catch (error) { if (current() && generation === sequence && error.name !== 'AbortError') status.textContent = error.message + ' Previous results are kept. Refresh to retry.'; }
            finally { if (current() && generation === sequence) { reading = false; controls(); } }
        };
        previous.addEventListener('click', () => { if (offset > 0) load(Math.max(0,offset-50)); });
        next.addEventListener('click', () => { if (offset+50 < total) load(offset+50); });
        refresh.addEventListener('click', () => load(0));
        dialog.showModal(); dialog.querySelector('[data-close]').focus(); load(0);
    });
})();
