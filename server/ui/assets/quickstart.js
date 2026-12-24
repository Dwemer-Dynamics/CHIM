/** Quickstart keeps drafts on this page and writes only on Save or an explicit first-run dismissal. */
(() => {
    'use strict';
    const root = document.querySelector('.qs');
    const find = selector => root.querySelector(selector);
    const scheduling = find('[data-scheduling]');
    const key = find('#qs-key'), model = find('#qs-model'), speech = find('[data-speech]');
    const routerKey = find('#qs-router'), routerUse = find('[data-router-use]');
    const buttons = [...root.querySelectorAll('[data-provider]')];
    const context = find('#qs-context'), turbo = find('[data-turbo]'), sizes = [...root.querySelectorAll('[name=qs-size]')];
    let selected = buttons[0], source = null, routerSource = null, busy = false, selection = 0, microphone, stopTimer;
    // plan is the server's read of the managed settings; strictJson holds only for the model last tested.
    let plan = null, planned = 0, loaded = {}, strictJson = null, sizeTouched = false;
    const provider = () => selected.dataset.provider;
    const name = () => selected.querySelector('strong').textContent;
    const size = () => sizes.find(input => input.checked).value;
    const sizeNames = {recommended:'Recommended', reduced:'Reduced', simple:'Simple', custom:'Custom'};
    const stopMic = () => {
        if (microphone) {
            find('[data-mic-result]').textContent = '';
        }
        clearTimeout(stopTimer);
        microphone?.getTracks().forEach(track => track.stop());
        microphone = null;
    };
    window.addEventListener('pagehide', () => {
        stopMic();
        key.value = routerKey.value = '';
    });

    // Only explicit model requests and the final save receive a key.
    async function send(action) {
        const body = {action, provider:provider()};
        if (['models','test','apply'].includes(action)) {
            Object.assign(body, {model:find('[data-custom]').hidden ? '' : model.value.trim(), source, speech:speech.checked,
                turbo:!scheduling.checked && !find('[data-turbo-box]').hidden && turbo.checked});
        }
        if (['plan','apply'].includes(action)) Object.assign(body, {size:size(), single_model:scheduling.checked});
        if (action === 'apply') {
            Object.assign(body, {revision:plan?.revision, strict_json:strictJson === model.value.trim(),
                keep:[...root.querySelectorAll('[data-keep-group]:checked')].map(input => input.dataset.keepGroup)});
            if (provider() === 'local') body.context = context.value;
            // The OpenRouter key only fills slots the chosen provider leaves empty, so only the save sends it.
            body.routerSource = routerSource;
            body.routerUse = !find('[data-router]').hidden && routerUse.checked;
            if (body.routerUse && routerSource === 'missing' && routerKey.value.trim()) body.routerSecret = routerKey.value.trim();
        }
        if (source === 'missing' && key.value.trim() && ['test','models','apply'].includes(action)) body.secret = key.value.trim();
        const response = await fetch(root.dataset.apiBase + '/quickstart', {
            method:'POST', headers:{'Content-Type':'application/json','X-Chim-Request':'quickstart'},
            body:JSON.stringify(body)
        });
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'Check your settings and try again.');
        return data;
    }

    // A saved key does not prove the selected model can answer. Only a dialogue test can do that.
    let dialogueStatus = '';
    function updateChecks(test = dialogueStatus) {
        dialogueStatus = test;
        const ai = find('[data-ai]');
        const needsKey = source === 'missing' && !key.value.trim();
        const needsModel = !find('[data-custom]').hidden && !model.value.trim();
        ai.textContent = test || (!source ? 'Checking AI…' : needsKey ? 'AI key needed' : needsModel ? 'Choose a model'
            : source === 'local' ? 'Local model selected' : source === 'missing' ? 'AI key entered' : 'AI key found');
        ai.classList.toggle('qs-online', test ? test === 'Dialogue tested' : !!source && !needsKey && !needsModel);
        for (const [selector, service, label] of [['[data-voice]', 'tts', 'Voices'], ['[data-listen]', 'stt', 'Speech recognition']]) {
            const check = find(selector);
            const state = find('[data-' + service + ']').textContent;
            check.hidden = !speech.checked;
            check.textContent = label + ' ' + state.toLowerCase();
            check.classList.toggle('qs-online', state === 'Online');
        }
    }

    // Manual choices bypass the provider preset and keep the local single-model flow.
    function showModels() {
        const custom = provider() === 'local' || find('[data-single]').checked;
        scheduling.checked = custom;
        showScheduling();
        find('[data-custom]').hidden = !custom;
        find('[data-details]').hidden = custom;
        updateChecks('');
        root.querySelectorAll('[data-defaults]').forEach(list => {
            list.hidden = custom || list.dataset.defaults !== provider();
        });
        find('[data-test-result]').textContent = '';
        showRouter();
    }
    function showScheduling() {
        find('[data-local-idle]').hidden = !scheduling.checked;
        find('[data-local-pause]').hidden = scheduling.checked;
    }
    scheduling.onchange = () => { showScheduling(); refreshPlan(); };
    find('[data-single]').onchange = () => { showModels(); refreshPlan(); };

    // Presets without a dedicated decision model use Small by default.
    function showRouter() {
        const note = find('[data-router-note]');
        find('[data-router]').hidden = !routerSource || provider() === 'nanogpt' && !find('[data-single]').checked;
        find('[data-router-entry]').hidden = !routerUse.checked || routerSource !== 'missing';
        note.classList.toggle('qs-connected', routerUse.checked && routerSource !== 'missing');
        note.textContent = !routerUse.checked ? 'Small background handles decisions. Vision and the reply backup stay off.'
            : routerSource === 'distro' ? 'Uses your DwemerDistro OpenRouter key for decisions, vision and the reply backup only.'
            : routerSource === 'saved' ? 'Uses your saved OpenRouter key for decisions, vision and the reply backup only.'
            : 'Saved for CHIM and used for decisions, vision and the reply backup only.';
    }

    // The context window caps the prompt size on a local model. Under 8K nothing fits.
    const allowedSizes = {under8k:[], '8k':['simple'], '16k':['simple','reduced'], '32k':sizes.map(input => input.value), '64k':sizes.map(input => input.value)};
    function showSizes() {
        const local = provider() === 'local';
        const allowed = local ? allowedSizes[context.value] || sizes.map(input => input.value) : null;
        for (const input of sizes) input.disabled = busy || (allowed !== null && !allowed.includes(input.value));
        if (sizes.find(input => input.checked).disabled) sizes.find(input => input.value === 'simple').checked = true;
        // The local hint rides on the token line, so the option name stays a plain title.
        const simpleNote = find('[data-size-name=simple]').nextElementSibling;
        simpleNote.dataset.tokens ??= simpleNote.textContent;
        simpleNote.textContent = local ? simpleNote.dataset.tokens + ' · best for local models' : simpleNote.dataset.tokens;
        find('[data-size-warn]').hidden = !local || size() === 'simple';
        find('[data-simple-list]').hidden = size() !== 'simple';
        const note = find('[data-context-note]');
        note.classList.toggle('qs-warn', context.value === 'under8k');
        if (context.value === 'under8k') note.textContent = 'Reload the model with at least 8K context in LM Studio.';
        else if (context.value === '8k') note.textContent = 'At 8K only Simple fits.';
    }
    sizes.forEach(input => input.onchange = () => { sizeTouched = true; showSizes(); refreshPlan(); });
    context.onchange = showSizes;

    // Prefill the context window from LM Studio's loaded copy of the chosen model.
    function detectContext() {
        const info = loaded[model.value.trim()];
        find('[data-thinking]').hidden = !info?.reasoning;
        if (!info) return;
        const k = info.context / 1024;
        context.value = k < 8 ? 'under8k' : k < 16 ? '8k' : k < 32 ? '16k' : k < 64 ? '32k' : '64k';
        find('[data-context-note]').textContent = 'Detected ' + Math.round(k) + 'K from LM Studio.';
        showSizes();
    }

    // Values shown in plain words: on or off, a count of hidden scene parts, or the number itself.
    const shown = value => value === true ? 'On' : value === false ? 'Off' : Array.isArray(value) ? value.length + ' parts hidden' : String(value);
    const keyNames = {
        'oghma.enabled':'Lore', 'oghma.max_articles':'Lore articles', 'context.max_events':'Recent events', 'context.max_tokens':'History tokens',
        'memory.compact_scene_history':'Short-Term Memory (Compact)', 'memory.compact_scene_history.limit':'Compact summaries',
        'memory.gap_memories.limit':'Gap memories', 'memory.recall.limit':'Recalled memories', 'context.prompt_excluded_sections':'Scene details',
        'bgl.llm_enabled':'Background Life AI', 'bgl.auto_enroll.enabled':'Background Life enrolment', 'sentiments.enabled':'Sentiments',
        'oghma.gameplay.rumors.scanner.enabled':'Rumor scanner', 'memory.middle_term.min_memories':'Memories before a Recollection',
        'dialogue.event_comments.chance':'Event comments', 'dialogue.unprompted.max_per_10_minutes':'Unprompted lines per 10 minutes',
        'dialogue.interjections.chance':'Overheard remarks %', 'conversations.generations':'Replies at once', 'llm.dialogue_first_text_seconds':'Seconds to first words'
    };

    // Shows the active preset, any Global values the user set themselves, and overrides Quickstart leaves alone.
    async function refreshPlan() {
        const id = ++planned;
        plan = null;
        try {
            const data = await send('plan');
            if (id !== planned) return;
            plan = data;
        } catch (error) {
            if (id !== planned) return;
            plan = null;
            find('[data-error]').textContent = error.message;
            return;
        }
        // The saved size is only worth naming when it differs from the selected option (for example a custom size).
        find('[data-size-current]').textContent = plan.current !== size() ? '· Currently saved: ' + (sizeNames[plan.current] ?? plan.current) : '';
        if (!sizeTouched && provider() !== 'local' && sizeNames[plan.current] && plan.current !== 'custom' && plan.current !== size()) {
            sizes.find(input => input.value === plan.current).checked = true;
            showSizes();
            return refreshPlan();
        }
        const conflicts = find('[data-conflicts]');
        conflicts.replaceChildren(...plan.conflicts.map(group => {
            const box = document.createElement('fieldset');
            box.className = 'qs-choice';
            const legend = document.createElement('legend');
            legend.textContent = group.label;
            const detail = document.createElement('p');
            detail.textContent = group.changes.map(change => (keyNames[change.key] || change.key) + ': yours ' + shown(change.yours) + ', preset ' + shown(change.preset)).join(' · ');
            const options = ['Keep my value', 'Use preset'].map((text, index) => {
                const label = document.createElement('label'), input = document.createElement('input');
                Object.assign(input, {type:'radio', name:'qs-keep-' + group.group, checked:index === 0});
                if (index === 0) input.dataset.keepGroup = group.group;
                label.append(input, ' ' + text);
                return label;
            });
            box.append(legend, detail, ...options);
            return box;
        }));
        if (plan.conflicts.length) {
            const intro = document.createElement('p');
            intro.textContent = 'You changed these settings yourself. Choose what Save does with each.';
            conflicts.prepend(intro);
        }
        find('[data-pins]').replaceChildren(...plan.pins.map(pin => {
            const item = document.createElement('li'), button = document.createElement('button');
            item.textContent = 'A kept NPC exception sets ' + (keyNames[pin.key] || pin.key) + ' to ' + shown(pin.value) + ' for NPCs without their own value, so they will not see the preset. ';
            Object.assign(button, {type:'button', textContent:'Use Global'});
            button.onclick = () => useGlobal(pin, button);
            item.append(button);
            return item;
        }));
        const {profiles, npcs} = plan.overrides;
        find('[data-overrides]').textContent = profiles || npcs
            ? [profiles && profiles + (profiles === 1 ? ' profile' : ' profiles'), npcs && npcs + (npcs === 1 ? ' NPC' : ' NPCs')].filter(Boolean).join(' and ')
                + ' set their own value for some of these settings. Quickstart leaves them unchanged.'
            : '';
        find('[data-review]').hidden = !plan.conflicts.length && !plan.pins.length && !profiles && !npcs;
    }

    // Removes one kept NPC exception through the profile settings route, then reads the plan again.
    async function useGlobal(pin, button) {
        button.disabled = true;
        try {
            const response = await fetch(root.dataset.apiBase + '/profile/' + plan.profile_id + '/settings/' + encodeURIComponent(pin.key), {
                method:'PATCH', headers:{'Content-Type':'application/json','X-Chim-Request':'quickstart'},
                body:JSON.stringify({present:false, expected:pin.revision})
            });
            if (!response.ok) throw new Error((await response.json()).error);
            await refreshPlan();
        } catch (error) {
            button.disabled = false;
            find('[data-error]').textContent = error.message || 'Could not remove the exception. Reload Quickstart.';
        }
    }

    // Switching providers clears private input and invalidates any earlier key lookup.
    function choose(button) {
        const id = ++selection;
        selected = button;
        buttons.forEach(item => item.setAttribute('aria-pressed', String(item === button)));
        key.value = routerKey.value = model.value = '';
        turbo.checked = routerUse.checked = false;
        loaded = {};
        strictJson = null;
        context.value = '';
        find('#qs-models').replaceChildren();
        find('[data-error]').textContent = find('[data-test-result]').textContent = '';
        source = routerSource = null;
        const router = provider() === 'openrouter', local = provider() === 'local';
        find('[data-heading]').textContent = 'Connect ' + name();
        find('[data-cloud]').hidden = local;
        find('[data-local]').hidden = !local;
        find('[data-override]').hidden = router || local;
        find('[data-single]').checked = false;
        find('[data-details]').open = false;
        showModels();
        // Turbo pins providers, which only OpenRouter and NanoGPT can do.
        find('[data-turbo-box]').hidden = !router && provider() !== 'nanogpt';
        find('[data-turbo-warn]').hidden = true;
        find('[data-turbo-nano]').hidden = provider() !== 'nanogpt';
        find('[data-context]').hidden = find('[data-bundle]').hidden = !local;
        find('[data-thinking]').hidden = true;
        find('[data-context-note]').textContent = 'Load models to detect it, or choose the context length your model is loaded with in LM Studio.';
        find('[data-context-note]').classList.remove('qs-warn');
        if (local) {
            sizes.find(input => input.value === 'simple').checked = true;
            sizeTouched = false;
        }
        showSizes();
        refreshPlan();
        find('[data-entry]').hidden = true;
        showRouter();
        const note = find('[data-key-note]');
        if (local) {
            source = 'local';
            updateChecks();
        } else {
            key.placeholder = 'Paste your ' + name() + ' key';
            note.textContent = 'Checking DwemerDistro…';
            note.classList.remove('qs-connected');
        }
        send('status').then(data => {
            if (selection !== id) return;
            // A found OpenRouter key fills the empty slots by default. A local model uses it only when the user ticks the box.
            routerSource = data.router;
            routerUse.checked = !local && !!routerSource && routerSource !== 'missing';
            showRouter();
            if (local) return;
            source = data.source;
            updateChecks();
            find('[data-entry]').hidden = source !== 'missing';
            note.classList.toggle('qs-connected', source !== 'missing');
            note.textContent = source === 'distro' ? 'Using your DwemerDistro API key'
                : source === 'saved' ? 'Using your saved CHIM key'
                : 'No matching key in DwemerDistro. Add one there and reload, or save a key here for CHIM only.';
        }).catch(error => {
            // A local model needs no key, so a failed OpenRouter check only leaves its slots off.
            if (selection !== id || local) return;
            updateChecks('AI check failed');
            note.textContent = error.message || 'Could not check DwemerDistro. Reload to retry.';
        });
    }
    buttons.forEach(button => button.onclick = () => { if (selected !== button) choose(button); });
    turbo.onchange = () => find('[data-turbo-warn]').hidden = !turbo.checked;
    routerUse.onchange = () => {
        find('[data-error]').textContent = '';
        showRouter();
        if (routerUse.checked && routerSource === 'missing') routerKey.focus();
    };
    routerKey.oninput = () => find('[data-error]').textContent = '';
    for (const input of [key, model]) input.oninput = () => {
        find('[data-test-result]').textContent = find('[data-error]').textContent = '';
        updateChecks('');
        if (input === key) find('#qs-models').replaceChildren();
        else detectContext();
    };

    // Keep a test or save bound to the provider shown when it began.
    async function run(action) {
        if (busy) return;
        const status = find(action === 'skip' || action === 'apply' ? '[data-error]' : '[data-test-result]');
        if (action !== 'skip') {
            if (!source) { find('[data-test-result]').textContent = 'Wait for the key check or reload Quickstart.'; return; }
            if (source === 'missing' && !key.value.trim()) {
                key.focus(); find('[data-test-result]').textContent = 'Enter an API key.'; return;
            }
            if (action !== 'models' && !find('[data-custom]').hidden && !model.value.trim()) {
                model.focus(); find('[data-test-result]').textContent = 'Enter a model.'; return;
            }
            if (action === 'apply' && provider() === 'local' && ['', 'under8k'].includes(context.value)) {
                context.focus();
                status.textContent = context.value ? 'Reload the model with at least 8K context in LM Studio.' : 'Choose the context window your model is loaded with.';
                return;
            }
            if (action === 'apply' && !find('[data-router]').hidden && routerUse.checked && routerSource === 'missing' && !routerKey.value.trim()) {
                routerKey.focus(); status.textContent = 'Enter an OpenRouter key or clear "Use OpenRouter".'; return;
            }
            if (action === 'apply' && !plan) { status.textContent = 'Wait for the settings check or reload Quickstart.'; return; }
        }
        stopMic();
        busy = true;
        const controls = root.querySelectorAll('button, input, select');
        controls.forEach(control => control.disabled = true);
        status.textContent = {test:'Waiting for a reply…', models:'Loading models…', apply:'Saving settings…', skip:'Opening Home…'}[action];
        try {
            const data = await send(action);
            status.textContent = '';
            if (action === 'skip') {
                location.assign(root.dataset.home);
            } else if (action === 'models') {
                find('#qs-models').replaceChildren(...data.models.map(id => new Option(id,id)));
                if (data.models.length === 1) model.value = data.models[0];
                loaded = data.loaded || {};
                if (provider() === 'local' && !loaded[model.value.trim()] && !context.value) {
                    find('[data-context-note]').textContent = 'Could not detect the context window. Choose the one your model is loaded with in LM Studio.';
                }
                detectContext();
                updateChecks('');
                status.textContent = data.models.length ? 'Models loaded. Choose one in the field above.' : 'No models listed. Enter an ID manually.';
            } else if (action === 'test') {
                updateChecks('Dialogue tested');
                status.textContent = 'The model returned a valid dialogue sample.';
                if ('strict_json' in data) {
                    strictJson = data.strict_json ? model.value.trim() : null;
                    status.textContent += data.strict_json ? ' Strict JSON: supported.' : ' Strict JSON: not supported.';
                }
            } else {
                key.value = routerKey.value = '';
                const slots = list => list.map(slot => ({decisions:'decisions', vision:'vision', backup:'the reply backup'})[slot])
                    .join(', ').replace(/, (?=[^,]*$)/, ' and ');
                const models = data.models, lines = [
                    'Provider: ' + name(),
                    'Models: Standard ' + models.standard + (models.powerful !== models.standard ? ', Powerful ' + models.powerful : '')
                        + ', small background ' + models.small + ', large background ' + models.large,
                    'Prompt size: ' + sizeNames[data.size] + (data.prompt_size === 'custom' ? ' (your kept values make it Custom)' : ''),
                    'Single Model Mode ' + (data.single_model ? 'on' : 'off'),
                    'Turbo: ' + (data.turbo ? 'on for Standard and Powerful' : 'off'),
                    data.openrouter.length ? 'OpenRouter handles ' + slots(data.openrouter)
                        : data.dedicated_decisions ? 'Decisions use the dedicated model' : 'Decisions use Small background',
                    data.off.length ? 'Off: ' + slots(data.off) + (provider() === 'openrouter' ? ''
                        : '. Tick "Use OpenRouter" and save Quickstart again to turn ' + (data.off.length > 1 ? 'them' : 'it') + ' on') : null,
                ].filter(Boolean);
                if (data.paused.length) lines.push('Local performance settings: ' + data.paused.join(', '));
                if (data.kept.length) lines.push('Kept your values: ' + data.kept.join(', '));
                find('[data-summary]').replaceChildren(...lines.map(line => Object.assign(document.createElement('li'), {textContent:line})));
                find('[data-setup]').hidden = find('[data-skip]').hidden = true;
                find('[data-done]').hidden = false;
                find('[data-done] h2').focus();
            }
        } catch (error) {
            if (action === 'test') updateChecks('Dialogue test failed');
            status.textContent = error.message || 'Check your connection and saved settings.';
            // A refused save may mean settings changed elsewhere; show the current choices again.
            if (action === 'apply') refreshPlan();
        } finally {
            busy = false;
            controls.forEach(control => control.disabled = false);
            showSizes();
        }
    }
    find('[data-models]').onclick = () => run('models');
    find('[data-test]').onclick = () => run('test');
    find('[data-save]').onclick = () => run('apply');
    find('[data-skip]').onclick = () => run('skip');
    speech.onchange = () => {
        updateChecks();
        find('[data-audio]').hidden = !speech.checked;
        find('[data-keep]').hidden = speech.checked;
    };

    // Check the browser's input level locally. No recording leaves the device.
    find('[data-mic]').onclick = async () => {
        const result = find('[data-mic-result]');
        stopMic();
        try {
            const stream = await navigator.mediaDevices.getUserMedia({audio:true});
            if (document.hidden || busy || find('[data-setup]').hidden) {
                stream.getTracks().forEach(track => track.stop());
                return;
            }
            stopMic();
            microphone = stream;
            result.textContent = 'Speak now. Checking input for 3 seconds…';
            const context = new AudioContext(), analyser = context.createAnalyser();
            context.createMediaStreamSource(stream).connect(analyser);
            const samples = new Uint8Array(analyser.fftSize);
            let heard = false;
            const check = setInterval(() => {
                if (microphone !== stream || !stream.active) { clearInterval(check); context.close(); return; }
                analyser.getByteTimeDomainData(samples);
                heard ||= samples.some(value => Math.abs(value - 128) > 5);
            }, 60);
            stopTimer = setTimeout(() => {
                stopMic();
                result.textContent = heard ? 'Microphone signal detected. No audio was sent.' : 'No microphone signal detected.';
            }, 3000);
        } catch {
            stopMic();
            result.textContent = 'Check microphone permission and your input device.';
        }
    };
    choose(selected);
    send('speech').then(data => {
        for (const service of ['tts','stt']) {
            const badge = find('[data-' + service + ']');
            badge.textContent = data[service] ? 'Online' : 'Unavailable';
            badge.classList.toggle('qs-online', data[service]);
        }
        // Both services are up, so the "start both services" hint has nothing left to say.
        if (data.tts && data.stt) find('[data-service-note]').hidden = true;
    }).catch(() => {
        find('[data-tts]').textContent = find('[data-stt]').textContent = 'Unknown';
        find('[data-service-note]').textContent = 'Could not check speech services. Check DwemerDistro.';
    }).finally(() => updateChecks());
})();
