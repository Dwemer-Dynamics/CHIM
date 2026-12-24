// Browse saved performances without invoking either music generation or speech synthesis.
(() => {
    'use strict';
    const root = document.querySelector('[data-library]');
    if (!root) return;
    const endpoint = root.closest('[data-api-root]').dataset.apiRoot + '/music/songs';
    const get = selector => root.querySelector(selector);
    const list = get('[data-list]'), player = get('.bard-player'), audio = get('audio');
    const search = get('[data-search]'), bard = get('[data-bard]'), run = get('[data-run]');
    const stars = get('[data-stars]'), star = get('[data-star]'), remove = get('[data-delete]');
    const notice = get('[data-notice]');
    let offset = 0, current = null, selection = root.dataset.scope, version = 0, timer;
    let recording = null, audioUrl = '', pending = false;
    const runName = item => (item.character_name || 'Playthrough') + ' · ' + item.playthrough_id.slice(0,8);
    const span = text => {
        const node = document.createElement('span');
        node.textContent = text;
        return node;
    };
    // Cancel an earlier audio read when changing tracks. A blob allows local seeking and repeat listening.
    const stop = () => {
        recording?.abort();
        recording = null;
        audio.pause();
        audio.removeAttribute('src');
        audio.load();
        if (audioUrl) URL.revokeObjectURL(audioUrl);
        audioUrl = '';
    };
    const select = async (song, autoplay = false) => {
        const changed = current?.id !== song?.id;
        current = song;
        if (changed) stop();
        player.hidden = !song;
        if (!song) return;
        for (const button of list.children) button.setAttribute('aria-current',String(Number(button.dataset.id) === song.id));
        get('[data-title]').textContent = song.title;
        get('[data-place]').textContent = [song.performer,song.location].filter(Boolean).join(' · ');
        get('[data-lyrics]').textContent = song.lyrics;
        get('[data-provider]').dataset.musicIcon = song.driver;
        get('[data-provider]').textContent = song.provider + ' · ' + song.model;
        get('[data-voice]').textContent = song.voice ? 'ElevenLabs · ' + song.voice : 'Original singer';
        get('[data-date]').textContent = song.game_date || 'Unknown';
        get('[data-playthrough]').textContent = [...run.options].find(o => o.value === song.playthrough_id)?.text || song.playthrough_id;
        star.textContent = song.favourite ? '★ Favourite' : '☆ Favourite';
        star.setAttribute('aria-pressed', String(song.favourite));
        const url = endpoint + '?audio=' + song.id;
        const download = get('[data-download]');
        download.href = url;
        download.download = song.title.replace(/[\\/:*?"<>|]/g,'-') + '.wav';
        if (audioUrl && !changed) {
            if (autoplay) audio.paused ? audio.play().catch(() => {}) : audio.pause();
            return;
        }
        recording?.abort();
        const controller = new AbortController();
        recording = controller;
        try {
            const response = await fetch(url,{signal:controller.signal,cache:'no-store'});
            if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/wav')) throw new Error();
            const wav = await response.blob();
            if (controller.signal.aborted) return;
            audioUrl = URL.createObjectURL(wav);
            audio.src = audioUrl;
            if (autoplay) audio.play().catch(() => {});
        } catch {
            if (!controller.signal.aborted) notice.textContent = 'Recording unavailable. Select the song to retry.';
        }
    };
    // Keep an explicit scope even when that playthrough no longer has any recordings.
    const load = async () => {
        const request = ++version;
        const who = bard.value;
        const query = new URLSearchParams({offset,q:search.value.trim(),performer:who,playthrough_id:selection,
            favourites:stars.getAttribute('aria-pressed') === 'true' ? '1' : '0'});
        notice.textContent = 'Loading songs…';
        try {
            const response = await fetch(endpoint + '?' + query,{cache:'no-store'});
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (request !== version) return;
            if (offset && !data.items.length) { offset = 0; return load(); }
            bard.replaceChildren(new Option('All bards',''),...data.performers.map(name => new Option(name,name)));
            if (who && !data.performers.includes(who)) bard.add(new Option(who,who));
            bard.value = who;
            run.replaceChildren(new Option('All saves',''),...data.playthroughs.map(row => new Option(runName(row),row.playthrough_id)));
            if (selection && !data.playthroughs.some(row => row.playthrough_id === selection)) run.add(new Option('Selected Save',selection));
            run.value = selection;
            get('[data-count]').textContent = data.total + (data.total === 1 ? ' song' : ' songs');
            get('.bard-pages').hidden = data.total <= 50;
            get('[data-page]').textContent = (offset+1) + '–' + (offset+data.items.length) + ' of ' + data.total;
            get('[data-back]').disabled = !offset;
            get('[data-next]').disabled = offset + data.items.length >= data.total;
            list.replaceChildren();
            for (const song of data.items) {
                const button = document.createElement('button');
                button.className = 'bard-row';
                button.dataset.id = song.id;
                const name = document.createElement('strong');
                name.textContent = song.title;
                if (song.favourite) {
                    const mark = document.createElement('b');
                    mark.textContent = '★ ';
                    name.prepend(mark);
                }
                const details = span([song.performer,song.location].filter(Boolean).join(' · '));
                details.prepend(name);
                const seconds = Math.round(song.duration_ms / 1000);
                const service = span(song.provider);
                service.dataset.musicIcon = song.driver;
                button.append(details,service,span(Math.floor(seconds/60) + ':' + String(seconds%60).padStart(2,'0')));
                button.addEventListener('click',() => select(song,true));
                list.append(button);
            }
            notice.textContent = data.total ? '' : data.playthroughs.length ? 'No songs match these filters.' : 'New bard performances will appear here. Ask a bard to sing in game.';
            select(data.items.find(item => item.id === current?.id) || data.items[0] || null);
        } catch {
            if (request === version) notice.textContent = 'Could not read the song library. Check local access and the database migration.';
        }
    };
    const filter = () => { offset = 0; load(); };
    search.addEventListener('input',() => { clearTimeout(timer); timer = setTimeout(filter,200); });
    bard.addEventListener('change',filter);
    run.addEventListener('change',() => {
        selection = run.value;
        const url = new URL(location.href);
        if (selection) url.searchParams.set('playthrough',selection);
        else url.searchParams.delete('playthrough');
        history.replaceState(null,'',url);
        filter();
    });
    stars.addEventListener('click',() => {
        stars.setAttribute('aria-pressed',String(stars.getAttribute('aria-pressed') !== 'true'));
        filter();
    });
    get('[data-back]').addEventListener('click',() => { offset = Math.max(0,offset-50); load(); });
    get('[data-next]').addEventListener('click',() => { offset += 50; load(); });
    const change = async action => {
        const song = current;
        if (!song || pending || (action === 'delete' && !confirm('Permanently delete “' + song.title + '” by ' + song.performer + '?'))) return;
        pending = star.disabled = remove.disabled = true;
        try {
            const response = await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json','X-Chim-Request':'bard-songs'},
                body:JSON.stringify({action,id:song.id,playthrough_id:song.playthrough_id})});
            if (!response.ok || !(await response.json()).changed) throw new Error();
            if (action === 'delete' && current?.id === song.id) select(null);
            await load();
        } catch {
            notice.textContent = 'The change could not be confirmed. Reload before retrying.';
        } finally {
            pending = star.disabled = remove.disabled = false;
        }
    };
    star.addEventListener('click',() => change(current?.favourite ? 'unfavourite' : 'favourite'));
    remove.addEventListener('click',() => change('delete'));
    load();
})();
