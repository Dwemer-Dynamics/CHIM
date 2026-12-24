// One fixed preset per music service, listed like the STT services. Testing a preset never changes the music in use.
(async () => {
    'use strict';
    const root = document.querySelector('.connectors-musiccfg');
    if (!root) return;
    const find = selector => root.querySelector(selector);
    const form = find('[data-music-editor]');
    const fields = form.elements;
    const models = JSON.parse(form.dataset.models);
    const list = find('#connector-list');
    const status = find('[data-music-status]');
    const draft = find('.cw-draft');
    const submit = form.querySelector('[type=submit]');
    const test = find('[data-test]');
    const params = new URLSearchParams(location.search);
    const uiBase = root.dataset.uiBase;
    const page = values => uiBase + '/configuration?' + new URLSearchParams({tab:'musiccfg', ...values});
    const api = root.dataset.apiBase;
    const path = '/music-connector';
    const ORDER = ['eleven','suno','minimax','ace'];
    const NAMES = {eleven:'ElevenLabs Music', suno:'Suno', minimax:'MiniMax Music', ace:'ACE-Step'};
    let pending = false;
    let dirty = false;
    let audioUrl = '';
    const request = async (route, method = 'GET', values) => {
        const response = await fetch(api + route, {
            method, cache:'no-store', headers:{Accept:'application/json','Content-Type':'application/json'},
            body:values ? JSON.stringify(values) : undefined,
        });
        if (response.status === 204) return {};
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'Could not complete the music connector request.');
        return data;
    };
    const serviceFields = model => {
        const driver = fields.driver.value;
        const local = driver === 'ace';
        fields.model.replaceChildren(...models[driver].map(id => new Option(id === 'server-default' ? 'Server default' : id,id)));
        if (models[driver].includes(model)) fields.model.value = model;
        fields.model.disabled = models[driver].length === 1;
        fields.url.disabled = !local;
        find('[data-origin]').hidden = !local;
        fields.duration.disabled = driver === 'minimax';
        fields.duration.closest('.field-block').hidden = fields.duration.disabled;
        fields.duration.max = driver === 'eleven' ? '120' : '180';
        find('[data-duration]').textContent = '10–' + fields.duration.max + ' seconds';
        find('[data-key]').textContent = 'Global default · ' + {eleven:'ElevenLabs',suno:'SunoAPI.org',minimax:'fal.ai',ace:'ACE-Step'}[driver];
    };
    const refresh = () => {
        find('[data-conversion]').hidden = fields.conversion.value !== 'eleven';
        draft.dataset.state = dirty ? 'dirty' : 'clean';
        draft.textContent = dirty ? 'Unsaved changes.' : 'No unsaved changes.';
        test.disabled = pending || dirty;
        submit.disabled = pending || !dirty;
    };
    // Setup / Test tabs, as on the STT page.
    const tabs = [...form.querySelectorAll('[role=tab]')];
    const showTab = tab => {
        for (const other of tabs) {
            const selected = other === tab;
            other.setAttribute('aria-selected', String(selected));
            other.tabIndex = selected ? 0 : -1;
            find('#' + other.getAttribute('aria-controls')).hidden = !selected;
        }
    };
    tabs.forEach(tab => tab.addEventListener('click', () => showTab(tab)));
    window.addEventListener('beforeunload', event => {
        if (dirty || pending) { event.preventDefault(); event.returnValue = ''; }
    });
    try {
        const [rows, selection] = await Promise.all([
            request(path + '?' + new URLSearchParams({limit:50,offset:0})),
            request('/config/music.connector_id'),
        ]);
        const active = selection.item.value;
        // A service's preset: the one in use first, then the lowest ID.
        const presets = new Map();
        for (const row of [...rows.items].sort((a,b) => (b.id === active) - (a.id === active) || a.id - b.id)) {
            if (!presets.has(row.driver)) presets.set(row.driver,row);
        }
        const services = ORDER.filter(driver => presets.has(driver));
        const requested = Number(params.get('record'));
        const id = rows.items.some(row => row.id === requested) ? requested : (presets.get(services[0]) || {}).id || 0;

        const box = document.createElement('div');
        box.className = 'cp-presets';
        box.setAttribute('role','region');
        box.setAttribute('aria-labelledby','cp-title');
        const title = document.createElement('h2');
        title.className = 'group-title cp-title';
        title.id = 'cp-title';
        title.textContent = 'Services';
        const ul = document.createElement('ul');
        ul.className = 'list-wrap cp-list';
        ul.setAttribute('aria-label','Music services');
        for (const driver of services) {
            const row = presets.get(driver);
            const li = document.createElement('li');
            const card = document.createElement('div');
            card.className = 'conn-card cp-card' + (row.id === id ? ' active' : '');
            const head = document.createElement('div');
            head.className = 'conn-head';
            const name = document.createElement('a');
            name.className = 'conn-link conn-name';
            name.href = page({record:row.id});
            name.textContent = NAMES[driver] || row.service;
            if (row.id === id) name.setAttribute('aria-current','page');
            head.append(name);
            if (row.key_status === 'Global key linked') {
                const key = document.createElement('span');
                key.className = 'cp-status';
                key.dataset.status = 'key';
                key.title = 'The server reports a usable global API key for this service.';
                key.textContent = 'API key';
                head.append(key);
            }
            const icon = document.createElement('span');
            icon.className = 'conn-badge cw-list-icon';
            icon.setAttribute('role','img');
            icon.setAttribute('aria-label','Service: ' + name.textContent);
            const art = new Image(56,56);
            art.alt = '';
            art.src = uiBase + '/assets/connector-icon-' + ({eleven:'elevenlabs'}[driver] || driver) + '.png';
            icon.append(art);
            head.append(icon);
            card.append(head);
            // The whole card opens the preset, as on the STT page.
            card.addEventListener('click', event => { if (event.target !== name) name.click(); });
            li.append(card);
            ul.append(li);
        }
        box.append(title);
        if (services.length) box.append(ul);
        else {
            const none = document.createElement('p');
            none.className = 'cp-note';
            none.setAttribute('role','alert');
            none.textContent = 'No music presets found. Run the server database migrations to add them.';
            box.append(none);
        }
        list.replaceWith(box);

        const current = id ? (await request(path + '/' + id)).item : null;
        if (!current) return;
        for (const key of ['label','driver','url','style','conversion','duration']) {
            if (current[key] !== null) fields[key].value = current[key];
        }
        serviceFields(current.model);
        find('[data-key]').textContent += ' · ' + current.key_status;
        find('[data-music-title]').textContent = NAMES[current.driver] || current.service;
        find('[data-preview-voice]').hidden = current.conversion !== 'eleven';
        form.hidden = false;
        form.addEventListener('input', event => {
            if (event.target.matches('[data-no-dirty]')) return;
            dirty = true;
            status.textContent = '';
            refresh();
        });
        refresh();
        // Keep the draft after a failed write.
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (pending || !dirty) return;
            pending = true;
            refresh();
            const values = {
                model:fields.model.value, style:fields.style.value.trim(), conversion:fields.conversion.value,
                url:fields.url.disabled ? null : fields.url.value.trim().replace(/\/+$/, ''),
                duration:fields.duration.disabled ? null : fields.duration.valueAsNumber,
            };
            try {
                await request(path + '/' + id,'PATCH',values);
                dirty = false;
                pending = false;
                location.assign(page({record:id}));
            } catch (error) {
                pending = false;
                status.textContent = error.message;
                refresh();
            }
        });
        test.addEventListener('click', async () => {
            if (pending || dirty) return;
            const voice = current.conversion === 'eleven' ? find('#music-voice').value.trim() : '';
            if (current.conversion === 'eleven' && !/^[A-Za-z0-9_-]{1,128}$/.test(voice)) {
                status.textContent = 'Enter an authorised ElevenLabs voice ID to test conversion.';
                return;
            }
            pending = true;
            refresh();
            const audio = find('audio');
            audio.pause();
            audio.hidden = true;
            if (audioUrl) URL.revokeObjectURL(audioUrl);
            status.textContent = 'Generating a sample with the saved preset…';
            try {
                const response = await fetch(api.replace(/\/edit$/, '') + '/music/connector-test', {
                    method:'POST', headers:{'Content-Type':'application/json','X-Chim-Request':'music-test'},
                    body:JSON.stringify({connector_id:id,voice_id:voice}),
                });
                if (!response.ok || !response.headers.get('Content-Type')?.startsWith('audio/wav')) {
                    throw new Error('Sample unavailable. Check global keys, the saved options, voice ID, cooldown and daily limit.');
                }
                audioUrl = URL.createObjectURL(await response.blob());
                audio.src = audioUrl;
                audio.hidden = false;
                status.textContent = 'Sample ready. Press play to listen.';
            } catch (error) {
                status.textContent = error.message;
            } finally {
                pending = false;
                refresh();
            }
        });
    } catch (error) {
        status.textContent = error.message;
        form.hidden = false;
    } finally {
        list.setAttribute('aria-busy','false');
    }
})();
