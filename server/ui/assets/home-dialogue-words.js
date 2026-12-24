/** Packs recorded word frequencies locally; resizing never rereads dialogue. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const page = document.querySelector('.home-page'), root = document.querySelector('[data-home-words]');
    if (!root) return;
    const svg = root.querySelector('svg'), status = root.querySelector('[data-status]'), count = root.querySelector('[data-word-count]'), refresh = root.querySelector('button');
    const ns = 'http://www.w3.org/2000/svg', colors = ['#f27c11','#f2902f','#f2a44d','#f2b86b','#f2cc89'];
    let disposed = false, scope = null, epoch = 0, reading = false, controller = null, snapshot = null, frame = null, lastWidth = 0, current = null;
    // One tab stop for the whole cloud (roving tabindex): the current word is focusable, the rest are reached with keys.
    const words = () => [...svg.querySelectorAll('text')];
    const choose = (target, focus) => {
        for (const word of words()) { const chosen = word === target; word.setAttribute('tabindex',chosen ? '0' : '-1'); word.setAttribute('aria-selected',String(chosen)); }
        current = target?.textContent ?? null;
        if (focus) target?.focus();
    };
    svg.addEventListener('keydown',event => {
        const list = words(), index = list.indexOf(event.target);
        if (index < 0 || event.altKey || event.ctrlKey || event.metaKey) return;
        const target = {ArrowRight:list[index+1],ArrowDown:list[index+1],ArrowLeft:list[index-1],ArrowUp:list[index-1],Home:list[0],End:list[list.length-1]}[event.key];
        if (event.key in {ArrowRight:1,ArrowDown:1,ArrowLeft:1,ArrowUp:1,Home:1,End:1}) { event.preventDefault(); if (target) choose(target,true); }
    });
    // Rectangles use actual SVG glyph bounds; every word remains present even when the spiral is full.
    const draw = () => {
        frame = null;
        if (disposed || !snapshot) return;
        const focused = svg.contains(document.activeElement) ? document.activeElement?.textContent : null, remembered = current;
        svg.replaceChildren(); svg.removeAttribute('hidden'); count.textContent = '';
        const boxes = [], aspect = Math.max(320,svg.clientWidth || 640)/Math.max(160,svg.clientHeight || 260);
        try {
            for (const [index,item] of snapshot.items.entries()) {
                const text = document.createElementNS(ns,'text');
                text.textContent = item.text;
                text.setAttribute('font-size',String(Math.log(item.count*5)*8+20));
                text.setAttribute('fill',colors[index%colors.length]);
                text.setAttribute('text-anchor','middle'); text.setAttribute('tabindex','-1'); text.setAttribute('role','option');
                text.setAttribute('aria-label',item.text + ': ' + item.count + ' occurrences');
                svg.append(text);
                const bounds = text.getBBox();
                if (![bounds.x,bounds.y,bounds.width,bounds.height].every(Number.isFinite) || bounds.width <= 0 || bounds.height <= 0) throw new Error('Word measurements unavailable.');
                let box, x = 0, y = 0, placed = false;
                for (let step = 0; step < 3000; step++) {
                    const angle = step*.35, radius = 12*Math.sqrt(step);
                    x = Math.cos(angle)*radius*aspect; y = Math.sin(angle)*radius;
                    box = {left:x+bounds.x-5,top:y+bounds.y-5,right:x+bounds.x+bounds.width+5,bottom:y+bounds.y+bounds.height+5};
                    if (!boxes.some(other => box.left < other.right && box.right > other.left && box.top < other.bottom && box.bottom > other.top)) { placed = true; break; }
                }
                if (!placed) {
                    x = 0; y = Math.max(0,...boxes.map(other => other.bottom))-bounds.y+6;
                    box = {left:x+bounds.x-5,top:y+bounds.y-5,right:x+bounds.x+bounds.width+5,bottom:y+bounds.y+bounds.height+5};
                }
                boxes.push(box); text.setAttribute('transform','translate('+x+','+y+')');
                const show = () => { count.textContent = item.text + ' [' + item.count + ']'; };
                text.addEventListener('mouseenter',show); text.addEventListener('focus',() => { if (current !== item.text) choose(text,false); show(); }); text.addEventListener('click',show);
                text.addEventListener('keydown',event => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); show(); } });
                text.addEventListener('mouseleave',() => { if (document.activeElement !== text) count.textContent = ''; });
                text.addEventListener('blur',() => { count.textContent = ''; });
            }
            if (boxes.length) {
                const left = Math.min(...boxes.map(box => box.left))-10, top = Math.min(...boxes.map(box => box.top))-10;
                svg.setAttribute('viewBox',[left,top,Math.max(...boxes.map(box => box.right))-left+10,Math.max(...boxes.map(box => box.bottom))-top+10].join(' '));
            }
            svg.toggleAttribute('hidden',boxes.length === 0);
            // Keep the chosen word across a resize redraw; otherwise the most used word is the tab stop.
            const list = words();
            choose(list.find(text => text.textContent === remembered) ?? list[0] ?? null,false);
            if (focused) list.find(text => text.textContent === focused)?.focus();
            root.querySelector('[data-layout-status]').textContent = '';
        } catch (_) {
            svg.replaceChildren(); svg.setAttribute('hidden','');
            root.querySelector('[data-layout-status]').textContent = 'Cloud layout unavailable. All word counts are listed below.';
        }
    };
    const load = async () => {
        if (disposed || scope === null || reading) return;
        const selected = scope, token = epoch;
        reading = true; refresh.disabled = true; controller = new AbortController(); status.textContent = 'Counting recorded dialogue words…';
        try {
            const response = await fetch(page.dataset.apiBase+'/dialogue-words?'+new URLSearchParams({playthrough:selected}),{signal:controller.signal,cache:'no-store',headers:{Accept:'application/json'}});
            const value = await response.json();
            if (disposed || token !== epoch) return;
            if (!response.ok) throw new Error(value.error || 'Word counts could not be loaded.');
            if (value.scope !== 'playthrough_recorded_dialogue' || value.playthrough_id !== selected || value.sample_limit !== 10000
                || !['sampled_lines','sample_bytes','counted_words','distinct_words'].every(key => Number.isSafeInteger(value[key]) && value[key] >= 0)
                || value.sampled_lines > 10000 || value.sample_bytes > 8388608 || value.distinct_words > 100000 || value.distinct_words > value.counted_words
                || (value.sampled_lines === 0 && (value.sample_bytes !== 0 || value.counted_words !== 0)) || !Array.isArray(value.items) || value.items.length !== Math.min(100,value.distinct_words)) throw new Error('The complete word sample could not be verified.');
            const keys = new Set(); let sum = 0, previous = null;
            for (const item of value.items) {
                if (!item || typeof item.text !== 'string' || !/^[a-z0-9_]{3,256}$/.test(item.text) || keys.has(item.text) || !Number.isSafeInteger(item.count) || item.count < 1
                    || (previous && (item.count > previous.count || (item.count === previous.count && item.text <= previous.text)))) throw new Error('Word frequencies are inconsistent.');
                keys.add(item.text); sum += item.count; previous = item;
            }
            if (!Number.isSafeInteger(sum) || sum > value.counted_words || (value.distinct_words <= 100 && sum !== value.counted_words)) throw new Error('Word totals are inconsistent.');
            snapshot = value;
            root.querySelector('[data-sample]').textContent = '';
            const body = root.querySelector('tbody'); body.replaceChildren();
            for (const item of value.items) {
                const row = document.createElement('tr'), word = document.createElement('td'), frequency = document.createElement('td');
                word.textContent = item.text; frequency.textContent = String(item.count); row.append(word,frequency); body.append(row);
            }
            count.textContent = ''; draw(); status.textContent = value.sampled_lines === 0 ? 'No recorded dialogue in this playthrough.' : value.items.length === 0 ? 'No words remain after the English word filters.' : '';
        } catch (error) { if (!disposed && token === epoch && error.name !== 'AbortError') status.textContent = error.message + (snapshot ? ' Previous counts are kept. Refresh to retry.' : ' Refresh to retry.'); }
        finally { if (!disposed && token === epoch) { reading = false; refresh.disabled = false; } }
    };
    const select = value => {
        if (disposed) return;
        epoch++; controller?.abort(); scope = typeof value === 'string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value) ? value : null;
        snapshot = null; reading = false; current = null; svg.replaceChildren(); svg.setAttribute('hidden',''); root.querySelector('tbody').replaceChildren(); count.textContent = '';
        root.querySelector('[data-sample]').textContent = ''; root.querySelector('[data-layout-status]').textContent = '';
        refresh.disabled = scope === null; status.textContent = scope === null ? 'No valid active playthrough. Word counts are not read.' : '';
        if (scope !== null) load();
    };
    window.ChimHomeWords = {select}; refresh.addEventListener('click',load);
    const resize = () => {
        if (disposed || !snapshot || svg.clientWidth === lastWidth) return;
        lastWidth = svg.clientWidth; if (frame === null) frame = requestAnimationFrame(draw);
    };
    const observer = typeof ResizeObserver === 'function' ? new ResizeObserver(resize) : null;
    observer?.observe(root); window.addEventListener('resize',resize);
    window.addEventListener('pagehide',event => { if (!event.persisted) { disposed = true; epoch++; controller?.abort(); observer?.disconnect(); if (frame !== null) cancelAnimationFrame(frame); } });
})();
