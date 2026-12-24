/**
 * Shows an NPC's saved voice settings and plays a short preview line, in a panel the editor mounts on an NPC record.
 *
 * Use window.ChimVoicePreview.mount(container, { apiRoot, characterId, voiceFilterControl, onInfo })
 * and unmount() when the record is left; reload() reads the saved settings again after a save. Nothing is sent to the TTS provider
 * until Preview is pressed. Only one panel is mounted at a time; a late answer
 * for an earlier line, NPC or panel is ignored, and its audio is never played.
 *
 * The voice filter chosen here is only auditioned: it never changes the form
 * by itself. Apply writes it into voiceFilterControl (the form's voicefilter
 * field), and only the record's own Save stores that field, in the NPC's
 * voicefilter column. A catalogue ID typed in the field is chosen here too.
 * Without that control there is no Apply.
 */
(() => {
    'use strict';

    const MAX_CHARACTERS = 300;
    const MARKER = 'voice-preview';
    const SAMPLE_LINE = 'Well met, traveler. This is how I sound.';
    // The panel that is mounted now; answers belonging to any other are dropped.
    let current = null;

    const characterCount = (text) => Array.from(text).length;

    // Whether focus is still where a pending step left it: on one of its controls, or dropped to the page when
    // that control was disabled or hidden. Only then may a late answer move focus; a user who went on is left there.
    const focusRests = (...controls) => {
        const focused = document.activeElement;
        return !focused || focused === document.body || controls.includes(focused);
    };

    const panelHtml = `
        <section class="panel voice-preview" aria-labelledby="voice-preview-heading">
            <h2 id="voice-preview-heading">Voice preview</h2>
            <p class="muted" id="voice-preview-help">Uses this NPC's saved settings; unsaved changes in the form are not previewed, except the voice filter chosen here.</p>
            <details class="voice-preview-help">
                <summary>How preview chooses a voice</summary>
                <p class="muted">In game, a voice sent by the game is used only when none is saved. Preview sends none, and applies no mood, emotion or reply language.
                    Without a saved voice it uses the race and gender voice only when all of the NPC's linked actors agree on one and the connector speaks it.</p>
            </details>
            <dl data-role="info" aria-busy="true">
                <dt>Connector</dt><dd data-role="connector">Loading…</dd>
                <dt>Saved voice</dt><dd data-role="stored-voice">…</dd>
                <dt>Provider voice</dt><dd data-role="provider-voice">…</dd>
                <dt>Game voice sample</dt><dd data-role="sample">…</dd>
            </dl>
            <div data-role="filter-row" hidden>
                <label for="voice-preview-filter">Voice filter</label>
                <select id="voice-preview-filter" data-role="filter" aria-describedby="voice-preview-filter-description voice-preview-filter-unsaved" disabled></select>
                <p class="muted" id="voice-preview-filter-description"></p>
                <p class="voice-preview-unsaved" id="voice-preview-filter-unsaved" hidden></p>
                <div class="form-actions" data-role="apply-row" hidden>
                    <button type="button" class="secondary" data-role="apply" aria-describedby="voice-preview-filter-unsaved" disabled>Apply to form</button>
                </div>
            </div>
            <label for="voice-preview-text">Line to speak</label>
            <textarea id="voice-preview-text" rows="3" aria-describedby="voice-preview-count voice-preview-cost"></textarea>
            <p class="muted" id="voice-preview-count"></p>
            <p class="muted" id="voice-preview-cost">Each Preview sends the line to the TTS provider, which may charge for it. Replaying the audio below does not.</p>
            <div class="form-actions">
                <button type="button" data-role="preview" disabled>Preview</button>
                <button type="button" class="secondary" data-role="stop" disabled>Stop</button>
                <button type="button" class="secondary" data-role="retry" hidden>Load voice settings again</button>
            </div>
            <p class="muted" role="status" tabindex="-1" data-role="status"></p>
            <p class="error" role="alert" tabindex="-1" data-role="error" hidden></p>
            <audio controls preload="none" data-role="audio" aria-label="Preview audio" hidden></audio>
        </section>`;

    // Describes how the connector was chosen, in the words of the profile rules.
    const sourceText = (connector) => {
        if (connector.source === 'npc_profile') return "chosen by the NPC's profile";
        if (connector.source === 'global') return 'chosen by the Global NPC voice connector';
        if (connector.source === 'fallback') return 'no profile chooses one, so the built-in fallback connector is used';
        return 'no profile or Global NPC voice connector chooses one';
    };

    const connectorText = (connector) => {
        if (connector.id === null || connector.id === undefined) return 'No voice connector selected.';
        if (connector.status === 'connector_missing') return `The connector does not exist (${sourceText(connector)}).`;
        const name = `${connector.label || 'Unnamed'}${connector.driver ? ` (${connector.driver})` : ''}`;
        if (connector.status === 'connector_unusable') return `${name} is not usable: check its driver, URL and API key (${sourceText(connector)}).`;
        return `${name}, ${sourceText(connector)}`;
    };

    const sampleText = (info) => {
        if (info.exported_sample === null) return 'Unknown';
        const found = info.exported_sample ? 'Exported from the game' : 'None (this is not an error)';
        if (info.speaks_from_samples === false) return `${found}; not used by this provider`;
        return `${found}; a voice file set on the connector is used first`;
    };

    // Stops playback and forgets the audio, so its memory is released.
    const dropAudio = (state) => {
        state.view.audio.pause();
        state.view.audio.removeAttribute('src');
        state.view.audio.load();
        state.view.audio.hidden = true;
        if (state.audioUrl) URL.revokeObjectURL(state.audioUrl);
        state.audioUrl = null;
    };

    const showStatus = (state, message) => {
        state.view.status.textContent = message;
    };

    // Shows an error, which is announced as an alert. It takes focus only when asked: when the failure disabled or
    // hid the control focus rested on. An error nobody is waiting on (opening a record) leaves focus alone.
    const showError = (state, message, focus = false) => {
        state.view.error.textContent = message;
        state.view.error.hidden = false;
        if (focus) state.view.error.focus();
    };

    const clearError = (state) => {
        state.view.error.hidden = true;
        state.view.error.textContent = '';
    };

    // Enables the controls that fit the current step; while generating, the line cannot change.
    const refresh = (state) => {
        const generating = state.phase === 'generating';
        const length = characterCount(state.view.text.value.trim());
        state.view.text.readOnly = generating;
        state.view.count.textContent = `${length} / ${MAX_CHARACTERS} characters`;
        state.view.preview.disabled = generating || !state.previewable || length < 1 || length > MAX_CHARACTERS;
        state.view.stop.disabled = !generating && state.view.audio.hidden;
        state.view.filter.disabled = state.presets === null || state.phase === 'loading';
        state.view.apply.disabled = state.phase === 'loading' || !applicable(state);
    };

    // The chosen preset, or null when the server offers no voice filters (an older preview API).
    const selectedPreset = (state) => (state.presets === null ? null : state.view.filter.value);

    // Whether the form's field is as the record was opened and was not set by Apply; the record's Save then leaves it out.
    const untouched = (state) => state.filterControl.value === state.initialFormFilter && state.filterControl.dataset.voiceFilterApplied !== 'true';

    // The filter the form's field stands for: the saved one while the field is untouched, else its text.
    const formFilter = (state) => (untouched(state) ? state.savedPreset : state.filterControl.value);

    // Whether Apply would change the form: a filter is chosen that the form's field does not already hold.
    const applicable = (state) => Boolean(state.filterControl) && selectedPreset(state) !== null && selectedPreset(state) !== formFilter(state);

    // Shows the chosen preset's description, and whether the choice is only auditioned or the form's field is unsaved.
    const describeFilter = (state) => {
        const chosen = selectedPreset(state);
        const preset = state.presets?.find((candidate) => candidate.id === chosen);
        state.view.filterDescription.textContent = preset?.description || '';
        const notes = [];
        if (applicable(state)) notes.push('Only auditioned: Preview uses it, but the form is unchanged. Apply puts it in the form\'s voicefilter field.');
        else if (!state.filterControl && chosen !== null && chosen !== state.savedPreset) notes.push('Only auditioned: Preview uses it, and nothing is saved.');
        if (state.filterControl && !untouched(state)) {
            notes.push('The form\'s voicefilter field is changed and not saved yet: the record\'s Save keeps it.');
        }
        state.view.filterUnsaved.textContent = notes.join(' ');
        state.view.filterUnsaved.hidden = notes.length === 0;
    };

    // Writes the chosen preset into the form's voicefilter field, the only value Save sends for it.
    const applyFilter = (state) => {
        const chosen = selectedPreset(state);
        if (state.phase === 'loading' || !applicable(state)) return;
        state.filterControl.value = chosen;
        // Marks the value as chosen, so Save sends it even when it is the text the record was opened with.
        state.filterControl.dataset.voiceFilterApplied = 'true';
        // Lets the record editor see the applied draft; the panel's own listener handles only typed input.
        state.filterControl.dispatchEvent(new Event('change', { bubbles: true }));
        // Focus moves back to the list before Apply is disabled, so keyboard focus is never lost.
        state.view.filter.focus();
        describeFilter(state);
        refresh(state);
        showStatus(state, `Applied: the form's voicefilter field is now ${chosen === '' ? 'empty' : chosen}. Save the record to keep it.`);
    };

    // Fills the filter list from the server's catalogue; a saved preset it does not list stays selectable.
    // Without a catalogue the row is hidden and no preset is sent.
    const showFilters = (state, info) => {
        const valid = Array.isArray(info.voice_filter_presets)
            && info.voice_filter_presets.every((preset) => preset && typeof preset.id === 'string');
        const previous = selectedPreset(state);
        state.savedPreset = typeof info.voice_filter_preset === 'string' ? info.voice_filter_preset : '';
        state.presets = valid ? info.voice_filter_presets.map((preset) => ({
            id: preset.id, label: String(preset.label ?? preset.id), description: String(preset.description ?? ''),
        })) : null;
        const select = state.view.filter;
        select.replaceChildren();
        if (state.presets && !state.presets.some((preset) => preset.id === state.savedPreset)) {
            const label = state.savedPreset === '' ? 'No filter' : `${state.savedPreset} (no longer offered)`;
            state.presets.unshift({ id: state.savedPreset, label, description: '' });
        }
        (state.presets || []).forEach((preset) => {
            const option = document.createElement('option');
            option.value = preset.id;
            option.textContent = preset.id === state.savedPreset ? `${preset.label} (saved)` : preset.label;
            select.append(option);
        });
        // An ID already in the form's voicefilter field, or a choice made before the settings were loaded again,
        // is kept while it is still offered.
        if (state.presets) {
            const offered = (id) => typeof id === 'string' && state.presets.some((preset) => preset.id === id);
            const typed = state.filterControl?.value;
            select.value = offered(typed) ? typed : (offered(previous) ? previous : state.savedPreset);
        }
        state.view.filterRow.hidden = state.presets === null;
        state.view.applyRow.hidden = state.presets === null || !state.filterControl;
        describeFilter(state);
    };

    // A new filter makes a pending or played preview stale: it is stopped and its audio removed.
    const changeFilter = (state) => {
        const wasGenerating = state.phase === 'generating';
        const hadAudio = !state.view.audio.hidden;
        state.token += 1;
        state.controller?.abort();
        state.controller = null;
        dropAudio(state);
        clearError(state);
        state.phase = 'idle';
        describeFilter(state);
        refresh(state);
        if (wasGenerating) showStatus(state, 'Filter changed, so the earlier preview was stopped. The provider may still finish that line and charge for it.');
        else if (hadAudio) showStatus(state, 'Filter changed. Press Preview to hear it.');
    };

    const isCurrent = (state, token) => current === state && state.token === token && state.container.isConnected;

    // retried: asked for with the retry button, which is hidden while loading, so focus follows the progress line.
    const loadInfo = async (state, retried = false) => {
        const token = ++state.token;
        state.phase = 'loading';
        state.view.retry.hidden = true;
        if (retried) {
            showStatus(state, 'Loading the voice settings…');
            state.view.status.focus();
        }
        state.view.info.setAttribute('aria-busy', 'true');
        refresh(state);
        // Only a failed fetch means the server was not reached; a reply that cannot be used is reported as invalid.
        let reached = false;
        try {
            const response = await fetch(`${state.apiRoot}/tts/voice-preview?character_id=${encodeURIComponent(state.characterId)}`, {
                headers: { Accept: 'application/json' }, cache: 'no-store', signal: state.infoController.signal,
            });
            reached = true;
            const info = await response.json().catch(() => ({}));
            if (!isCurrent(state, token)) return;
            if (!response.ok || info.type !== 'tts.voice_preview.info') {
                throw new Error(info.error || `The server answered HTTP ${response.status}.`);
            }
            if (info.connector === null || typeof info.connector !== 'object') throw new TypeError('The voice settings have no connector.');
            state.view.connector.textContent = connectorText(info.connector);
            state.view.storedVoice.textContent = info.stored_voice
                ?? (typeof info.fallback_voice === 'string' ? `None saved; race and gender voice ${info.fallback_voice}` : 'None saved');
            state.view.providerVoice.textContent = info.connector.status === 'ok' ? (info.provider_voice ?? 'Provider default') : 'Unknown';
            state.view.sample.textContent = sampleText(info);
            showFilters(state, info);
            state.previewable = info.previewable === true;
            state.phase = 'idle';
            state.onInfo?.(info);
            showStatus(state, state.previewable ? '' : 'Preview is unavailable until the connector is fixed.');
        } catch (error) {
            if (!isCurrent(state, token) || error.name === 'AbortError') return;
            state.phase = 'idle';
            state.previewable = false;
            state.view.connector.textContent = 'Not loaded';
            state.onInfo?.(null);
            state.view.retry.hidden = false;
            if (retried) showStatus(state, '');
            showError(state, `The voice settings could not be loaded. ${!reached ? 'The server could not be reached.' : (error instanceof TypeError ? 'The server sent an invalid response.' : error.message)}`,
                retried && focusRests(state.view.status));
        } finally {
            if (isCurrent(state, token)) {
                state.view.info.setAttribute('aria-busy', 'false');
                refresh(state);
                // After a retry that worked, focus moves on from the emptied progress line.
                if (retried && state.previewable && focusRests(state.view.status)) {
                    if (state.view.preview.disabled) state.view.text.focus();
                    else state.view.preview.focus();
                }
            }
        }
    };

    // Sends one line to the provider; a late or stopped answer is dropped.
    const preview = async (state) => {
        const text = state.view.text.value.trim();
        if (state.phase === 'generating' || !state.previewable || characterCount(text) < 1 || characterCount(text) > MAX_CHARACTERS) return;
        const token = ++state.token;
        const preset = selectedPreset(state);
        const controller = new AbortController();
        state.controller = controller;
        dropAudio(state);
        clearError(state);
        state.phase = 'generating';
        // Focus moves to Stop before Preview is disabled, so keyboard focus is never lost.
        state.view.stop.disabled = false;
        state.view.stop.focus();
        refresh(state);
        showStatus(state, 'Generating… this can take up to 45 seconds.');
        try {
            const response = await fetch(`${state.apiRoot}/tts/voice-preview`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'audio/wav, application/json', 'X-Chim-Request': MARKER },
                body: JSON.stringify({ character_id: state.characterId, text, ...(preset === null ? {} : { voice_filter_preset: preset }) }),
                cache: 'no-store',
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (!response.ok) {
                const body = await response.json().catch(() => ({}));
                throw new Error(body.error || `The server answered HTTP ${response.status}.`);
            }
            if (!(response.headers.get('Content-Type') || '').startsWith('audio/wav')) {
                throw new Error('The server did not answer with audio.');
            }
            const blob = await response.blob();
            if (!isCurrent(state, token)) return;
            state.audioUrl = URL.createObjectURL(blob);
            state.view.audio.src = state.audioUrl;
            state.view.audio.hidden = false;
            state.phase = 'ready';
            refresh(state);
            if (document.activeElement === state.view.stop) state.view.audio.focus();
            showStatus(state, 'Ready. Replaying it sends nothing to the provider.');
            state.view.audio.play().catch(() => {
                if (isCurrent(state, token) && state.audioUrl) showStatus(state, 'Ready. Press play to listen.');
            });
        } catch (error) {
            if (!isCurrent(state, token)) return;
            // Stop is disabled once nothing is pending; focus that rested on it goes to the error.
            const focus = focusRests(state.view.stop);
            state.phase = 'idle';
            refresh(state);
            showStatus(state, '');
            // A lost connection says nothing about the provider: it may still have been called.
            showError(state, error instanceof TypeError ? 'The server could not be reached.' : error.message, focus);
        } finally {
            if (state.controller === controller) state.controller = null;
        }
    };

    // Stops waiting for the provider and stops playback; the provider cannot be told to stop.
    const stop = (state) => {
        const wasGenerating = state.phase === 'generating';
        state.token += 1;
        state.controller?.abort();
        state.controller = null;
        state.view.audio.pause();
        state.phase = 'idle';
        state.view.preview.disabled = false;
        state.view.preview.focus();
        refresh(state);
        showStatus(state, wasGenerating
            ? 'Stopped waiting. The provider may still finish this line and charge for it.'
            : 'Playback stopped.');
    };

    const unmount = () => {
        const state = current;
        if (!state) return;
        current = null;
        state.token += 1;
        state.controller?.abort();
        state.infoController.abort();
        state.listeners.abort();
        dropAudio(state);
        state.container.replaceChildren();
    };

    const mount = (container, { apiRoot, characterId, voiceFilterControl = null, onInfo = null }) => {
        unmount();
        container.innerHTML = panelHtml;
        const find = (role) => container.querySelector(`[data-role="${role}"]`);
        const state = {
            container,
            apiRoot: String(apiRoot).replace(/\/+$/, ''),
            characterId: Number(characterId),
            token: 0,
            phase: 'loading',
            previewable: false,
            controller: null,
            infoController: new AbortController(),
            // Removes the listener on the form's field when the panel is left.
            listeners: new AbortController(),
            // The form's voicefilter field Apply writes the choice into, or null when the record cannot change it.
            filterControl: voiceFilterControl,
            // The field's text when the record was opened; the record's Save sends the field only once it differs.
            initialFormFilter: voiceFilterControl ? voiceFilterControl.value : null,
            // Receives each current saved-settings read (null when it failed), for the editor's saved summary.
            onInfo: typeof onInfo === 'function' ? onInfo : null,
            audioUrl: null,
            // The offered presets ({ id, label, description }) once loaded, or null without a catalogue.
            presets: null,
            savedPreset: '',
            view: {
                filterRow: find('filter-row'), filter: find('filter'), applyRow: find('apply-row'), apply: find('apply'),
                filterDescription: container.querySelector('#voice-preview-filter-description'),
                filterUnsaved: container.querySelector('#voice-preview-filter-unsaved'),
                info: find('info'), connector: find('connector'), storedVoice: find('stored-voice'), providerVoice: find('provider-voice'),
                sample: find('sample'), text: container.querySelector('#voice-preview-text'), count: container.querySelector('#voice-preview-count'),
                preview: find('preview'), stop: find('stop'), retry: find('retry'), status: find('status'), error: find('error'), audio: find('audio'),
            },
        };
        current = state;
        state.view.text.value = SAMPLE_LINE;
        state.view.text.addEventListener('input', () => {
            // Audio of the earlier line no longer matches the text, so it is removed.
            if (!state.view.audio.hidden) {
                dropAudio(state);
                showStatus(state, 'Text changed. Press Preview to hear it.');
            }
            clearError(state);
            refresh(state);
        });
        state.view.filter.addEventListener('change', () => changeFilter(state));
        state.view.apply.addEventListener('click', () => applyFilter(state));
        // An exact catalogue ID typed in the form is chosen here too; anything else is left to the server's checks.
        state.filterControl?.addEventListener('input', () => {
            // Typing replaces an applied choice: the field is then judged by its text alone.
            delete state.filterControl.dataset.voiceFilterApplied;
            const typed = state.filterControl.value;
            if (state.presets?.some((preset) => preset.id === typed) && state.view.filter.value !== typed) {
                state.view.filter.value = typed;
                changeFilter(state);
                return;
            }
            describeFilter(state);
            refresh(state);
        }, { signal: state.listeners.signal });
        state.view.preview.addEventListener('click', () => preview(state));
        state.view.stop.addEventListener('click', () => stop(state));
        state.view.retry.addEventListener('click', () => {
            clearError(state);
            loadInfo(state, true);
        });
        state.view.audio.addEventListener('ended', () => refresh(state));
        // Audio the browser cannot decode is removed and reported; only the current preview's audio counts.
        state.view.audio.addEventListener('error', () => {
            if (current !== state || !state.audioUrl || state.view.audio.src !== state.audioUrl) return;
            // The player is hidden and Stop disabled; focus that rested on either goes to the error.
            const focus = focusRests(state.view.stop, state.view.audio);
            dropAudio(state);
            state.phase = 'idle';
            refresh(state);
            showStatus(state, '');
            showError(state, 'The browser could not play the audio the provider returned. Try again or check the connector.', focus);
        });
        if (!Number.isSafeInteger(state.characterId) || state.characterId < 1) {
            state.phase = 'idle';
            refresh(state);
            showError(state, 'This record has no valid NPC ID.');
            return;
        }
        loadInfo(state);
    };

    // Reads the saved voice settings again after the record was saved while it stays open. The form's field now
    // holds the saved text. A preview being generated is left alone (false), so its answer is not dropped.
    const reload = () => {
        const state = current;
        if (!state || !state.container.isConnected || state.phase === 'generating'
            || !Number.isSafeInteger(state.characterId) || state.characterId < 1) return false;
        if (state.filterControl) state.initialFormFilter = state.filterControl.value;
        clearError(state);
        loadInfo(state);
        return true;
    };

    window.addEventListener('pagehide', unmount);
    window.ChimVoicePreview = { mount, unmount, reload };
})();
