/** Displays server-wide recorded completion outcomes in the donor's cycling LLM card; period switching uses one verified snapshot. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const page = document.querySelector('.home-page');
    const card = page?.querySelector('[data-home-llm]');
    if (!card) return;
    const refresh = page.querySelector('[data-llm-refresh]'), live = page.querySelector('[data-llm-live]');
    const value = card.querySelector('[data-llm-value]'), label = card.querySelector('[data-llm-label]'), note = card.querySelector('[data-llm-note]'), next = card.querySelector('[data-llm-next]');
    const periods = ['24h','72h','1w','lifetime'], labels = ['24h','72h','1w','lifetime'], spoken = ['last 24 hours','last 72 hours','last 7 days','lifetime'];
    const buckets = ['completed','failed','cancelled','running','unknown'];
    // problem keeps a failed refresh visible beside the kept snapshot until a later read succeeds.
    let disposed = false, reading = false, snapshot = null, selected = 0, controller = null, problem = '';
    const timestamp = text => typeof text === 'string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/.test(text) && Number.isFinite(Date.parse(text));
    // A recorded moment in the viewer's local time, in the UI's one format: "Dec 21, 2026 1:58 AM".
    const minute = text => { const date = new Date(text); return date.toLocaleDateString('en-US', {month:'short', day:'numeric', year:'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour:'numeric', minute:'2-digit'}); };
    const paint = announce => {
        if (!snapshot || disposed) return;
        const period = snapshot.periods[periods[selected]];
        card.removeAttribute('data-state');
        // The share completed is the headline; the raw counts lead the note so the tile stays one line wide on phones.
        value.textContent = period.total === 0 ? 'No requests' : Math.round(period.completed/period.total*100) + '%';
        label.textContent = 'Requests Completed (' + labels[selected] + ')';
        note.textContent = (period.total === 0 ? '' : period.completed + ' of ' + period.total + ' completed · ') + 'Server-wide · ' + period.failed + ' failed · ' + period.cancelled + ' cancelled · ' + period.running + ' recorded running · ' + period.unknown + ' unknown · '
            + (period.from === null ? 'all records' : 'from ' + minute(period.from)) + ' to ' + minute(snapshot.as_of)
            + (problem ? ' · ' + problem : '');
        // Visible cycling cue: names the period the next press shows; the selected period stays in the label.
        if (next) { next.textContent = 'Show ' + spoken[(selected+1)%periods.length]; next.hidden = false; }
        if (announce) live.textContent = 'LLM requests completed, ' + spoken[selected] + ': ' + value.textContent + '.';
    };
    const load = async (manual = false) => {
        if (disposed || reading) return;
        reading = true; refresh.disabled = true; controller = new AbortController();
        if (!snapshot) note.textContent = 'Loading server-wide request counts…';
        try {
            const response = await fetch(page.dataset.apiBase + '/request-outcomes', {signal:controller.signal,cache:'no-store',headers:{Accept:'application/json'}});
            const result = await response.json();
            if (disposed) return;
            if (!response.ok) throw new Error(result.error || 'Request outcomes could not be loaded.');
            if (result.scope !== 'server_recorded_requests' || !timestamp(result.as_of) || !result.periods) throw new Error('Request outcome scope could not be verified.');
            let previous = null;
            for (const [index,key] of periods.entries()) {
                const period = result.periods[key];
                if (!period || !Number.isSafeInteger(period.total) || period.total < 0 || buckets.some(bucket => !Number.isSafeInteger(period[bucket]) || period[bucket] < 0)
                    || buckets.reduce((sum,bucket) => sum + period[bucket],0) !== period.total) throw new Error('Request outcome totals are inconsistent.');
                if (index === 3 ? period.from !== null : !timestamp(period.from) || Date.parse(result.as_of)-Date.parse(period.from) !== [24,72,168][index]*3600000 || period.from.slice(20) !== result.as_of.slice(20)) throw new Error('Request outcome periods could not be verified.');
                if (previous && (period.total < previous.total || buckets.some(bucket => period[bucket] < previous[bucket]))) throw new Error('Request outcome periods are inconsistent.');
                previous = period;
            }
            // A refresh keeps the selected period.
            snapshot = result; problem = ''; card.disabled = false; paint(manual);
            // System Status reads the same verified snapshot for the LLM tile instead of asking again.
            page.dispatchEvent(new CustomEvent('chimhome:outcomes', {detail: result}));
        } catch (error) {
            if (disposed || error.name === 'AbortError') return;
            if (snapshot) {
                problem = error.message + ' Previous counts are kept. Refresh request counts to retry.'; paint(false);
            } else {
                card.dataset.state = 'error'; value.textContent = 'Unavailable'; note.textContent = error.message + ' Refresh request counts to retry.';
            }
            // A manual failure is announced as not refreshed; a failed first load as unavailable.
            if (manual || !snapshot) live.textContent = (manual ? 'Request counts not refreshed. ' : 'Request counts unavailable. ') + error.message;
        } finally { if (!disposed) { reading = false; refresh.disabled = false; } }
    };
    card.addEventListener('click', () => { if (!disposed && snapshot) { selected = (selected+1)%periods.length; paint(true); } });
    refresh.addEventListener('click', () => load(true));
    window.addEventListener('pagehide', event => { if (!event.persisted) { disposed = true; controller?.abort(); } });
    load();
})();
