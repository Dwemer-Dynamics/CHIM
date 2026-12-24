/**
 * Player Diary panel on the Player page (Settings › Player), wired to the chim Player diary API
 * (api/v1/diary/player.php, managers/Diary/PlayerDiaries.php).
 *
 * app.twig loads this script on the Player page only. The script tag carries what the front controller decided
 * (ui/public/index.php), the same way as the Roleplay Diaries page:
 *   data-state           local-active | remote | unavailable | inactive
 *   data-playthrough-id  the active playthrough (local-active only)
 *   data-session-id      its current load session (local-active only)
 * Any browser that reaches the server gets the playthrough and session (multi-machine setups are supported).
 *
 * app.js calls window.ChimPlayerDiary.mount(container, { playthroughId, apiRoot, uiBase }) for the playthrough it
 * shows, and unmount() when it leaves the record. The full panel appears only when that playthrough is the active one
 * with a known load session; any other playthrough gets a short note with a link to the active one.
 *
 * Every call is POST `${apiRoot}/player-diary/<route>` with X-Chim-Request: player-diary and same-origin
 * credentials. Settings and settings/save carry playthrough_id and session_id (per-playthrough settings). A switch
 * save never touches standing consent: with no consent it sends standing_consent false (no change), with a consent
 * (current or stale) it sends standing_consent "keep", so a stale grant is never silently granted again. Server
 * messages are never shown; each failure code has fixed text here.
 *
 * The switches nest as the server applies them: enabled is the master, after_sleep is the automatic switch (entries
 * after sleeping) and after_wait only adds waiting when both are on. A child under an off parent is greyed out but its
 * stored value is kept and sent back unchanged. A Diary Connector without a usable host (host null) still allows
 * saving the switches and withdrawing consent, but never granting consent or sending a manual entry.
 */
(() => {
    'use strict';

    const script = document.currentScript;
    const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;
    const MARKER = 'player-diary';
    const ENTRY_LIMIT = 10;
    // The value settings/save takes to leave the stored standing consent exactly as it is.
    const KEEP_CONSENT = 'keep';

    // Fixed wording for every code the API answers, plus the page's own (network, invalid).
    const ERROR_TEXT = {
        network: 'The CHIM server could not be reached.',
        invalid: 'The server sent an answer this page cannot read.',
        forbidden: 'The server refused the Player diary request.',
        invalid_origin: 'The Player diary only accepts requests from this server\'s own pages. Reload the page.',
        invalid_input: 'The server did not accept this request. Reload the page and try again.',
        length_required: 'The server did not accept this request. Reload the page and try again.',
        too_large: 'The server did not accept this request. Reload the page and try again.',
        unknown_route: 'This CHIM server has no Player diary. Update CHIM, then reload the page.',
        method_not_allowed: 'This CHIM server has no Player diary. Update CHIM, then reload the page.',
        consent_required: 'Tick the box to allow sending these sources first.',
        disabled: 'The Player diary is switched off. Turn it on and save first.',
        no_loaded_game: 'This game is no longer the one loaded. Reload the page.',
        no_diary_connector: 'Choose a Diary Connector in Settings first.',
        no_destination: 'The Diary Connector has no usable address, so nothing can be sent to it. Fix its URL or choose another one.',
        connector_unusable: 'The Diary Connector cannot write text. Choose another one.',
        no_sources: 'Your character has no conversation a diary may use yet.',
        stale_source: 'The sources, the Diary Connector or the settings changed after the preview. Preview again before sending.',
        stale_consent: 'The Diary Connector or what automatic entries send changed. Check what is shown now, then allow again.',
        stale_revision: 'The Player diary settings were changed elsewhere. They were read again; check them and save once more.',
        busy: 'Another Player diary request of this game is running. Wait for it to finish, then try again.',
        operation_reused: 'The earlier attempt did not write an entry. Send again to try once more.',
        revoked: 'The settings or the Diary Connector changed while the entry was written. Nothing was kept.',
        stale_load: 'The game was saved or loaded while the entry was written. Nothing was kept. Preview again.',
        provider_failed: 'The Diary Connector did not write a usable entry. Nothing was kept; you may send again.',
        unavailable: 'The Player diary is unavailable on the server right now.',
    };
    const TRIGGER_TEXT = { manual: 'Written on request', sleep: 'After sleeping', wait: 'After waiting' };
    const HOST_UNAVAILABLE = 'Unavailable: no usable address';
    const CATEGORY_TITLE = {
        player_name: 'Player name', player_background: 'Player background and speech style',
        player_dialogue: 'Player dialogue', time_skip: 'Time skip',
    };

    // What the front controller told this page; nothing here is trusted beyond its shape.
    const context = (() => {
        const data = script?.dataset ?? {};
        const state = ['local-active', 'remote', 'unavailable', 'inactive'].includes(data.state) ? data.state : 'remote';
        if (state !== 'local-active') return { state };
        return UUID.test(data.playthroughId || '') && UUID.test(data.sessionId || '')
            ? { state, playthroughId: data.playthroughId, sessionId: data.sessionId } : { state: 'inactive' };
    })();

    let current = null;
    let mounts = 0;

    const escapeHtml = (value) => String(value).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const isText = (value) => typeof value === 'string';
    const isBool = (value) => typeof value === 'boolean';
    const isTextOrNull = (value) => value === null || value === undefined || isText(value);
    const isCount = (value) => Number.isSafeInteger(value) && value >= 0;
    const isFingerprint = (value) => isText(value) && /^[0-9a-f]{64}$/.test(value);

    // A random version 4 UUID. randomUUID needs a secure page, which a LAN address over plain HTTP is not.
    const newOperationId = () => {
        if (typeof crypto.randomUUID === 'function') return crypto.randomUUID();
        const bytes = crypto.getRandomValues(new Uint8Array(16));
        bytes[6] = (bytes[6] & 0x0f) | 0x40;
        bytes[8] = (bytes[8] & 0x3f) | 0x80;
        const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
    };

    const failure = (code) => Object.assign(new Error(code), { code });
    const errorText = (code) => ERROR_TEXT[code] || 'Something went wrong. Nothing was changed.';

    const when = (value) => {
        if (!isText(value) || value === '') return '';
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) + ' ' + date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'});
    };

    // ---- API adapter: one same-origin POST per route; answers are checked here and reduced to what the panel uses ----

    const post = async (state, route, body) => {
        let response;
        try {
            response = await fetch(`${state.apiRoot}/player-diary/${route}`, {
                method: 'POST', cache: 'no-store', credentials: 'same-origin', signal: state.controller.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Chim-Request': MARKER },
                body: JSON.stringify(body),
            });
        } catch (error) {
            if (error?.name === 'AbortError') throw error;
            throw failure('network');
        }
        const data = await response.json().catch(() => null);
        if (response.ok && data && typeof data === 'object' && !Array.isArray(data)) return data;
        throw failure(data && isText(data.code) && Object.hasOwn(ERROR_TEXT, data.code) ? data.code : (response.ok ? 'invalid' : 'unavailable'));
    };

    const scope = (state) => ({ playthrough_id: state.playthroughId, session_id: state.sessionId });

    const readSettingsAnswer = (state, answer) => {
        const consent = answer.standing_consent;
        const connector = answer.connector;
        const policy = answer.source_policy;
        if (!['enabled', 'after_sleep', 'after_wait'].every((key) => isBool(answer[key])) || !isCount(answer.revision)
            || !consent || !isBool(consent.granted) || !isBool(consent.current)
            || (answer.consent_fingerprint !== null && !isFingerprint(answer.consent_fingerprint))
            || (connector !== null && !(connector && typeof connector === 'object' && isTextOrNull(connector.label) && isTextOrNull(connector.host)))
            || !policy || !policy.categories || typeof policy.categories !== 'object' || !Array.isArray(policy.not_sent)
            || (answer.playthrough_id !== undefined && answer.playthrough_id !== state.playthroughId)) throw failure('invalid');
        return {
            switches: { enabled: answer.enabled, after_sleep: answer.after_sleep, after_wait: answer.after_wait },
            revision: answer.revision,
            consent: { granted: consent.granted, current: consent.granted && consent.current, grantedAt: when(consent.granted_at) },
            fingerprint: answer.consent_fingerprint,
            connector: connector === null ? null : { label: connector.label ?? '', host: connector.host || null },
            categories: Object.entries(policy.categories).filter(([, value]) => isText(value)),
            notSent: policy.not_sent.filter(isText),
            cooldown: isCount(answer.automatic_cooldown_seconds) ? answer.automatic_cooldown_seconds : null,
        };
    };

    const readEntry = (entry) => (entry && isCount(entry.id) && isText(entry.text)
        ? { id: entry.id, text: entry.text, trigger: entry.trigger, writtenAt: when(entry.written_at), sourceCount: entry.source_count }
        : null);

    const api = {
        settings: async (state) => readSettingsAnswer(state, await post(state, 'settings', scope(state))),
        // standing: true (grant with the fingerprint shown), false (revoke) or KEEP_CONSENT.
        save: async (state, switches, revision, standing, fingerprint) => {
            const body = { ...scope(state), revision, ...switches, standing_consent: standing };
            if (standing === true) body.consent_fingerprint = fingerprint;
            const answer = await post(state, 'settings/save', body);
            if (!isBool(answer.changed)) throw failure('invalid');
            return { changed: answer.changed, settings: readSettingsAnswer(state, answer) };
        },
        preview: async (state) => {
            const answer = await post(state, 'preview', scope(state));
            const sources = answer.sources;
            if (!isFingerprint(answer.source_fingerprint) || !isTextOrNull(answer.connector_label) || !isTextOrNull(answer.connector_host)
                || !isText(answer.player_name) || !isText(answer.background) || !isText(answer.speech_style) || !Array.isArray(sources)
                || !sources.every((source) => source && ['said', 'heard'].includes(source.kind) && isText(source.npc) && isText(source.text))
                || (answer.playthrough_id !== undefined && answer.playthrough_id !== state.playthroughId)) throw failure('invalid');
            return {
                fingerprint: answer.source_fingerprint,
                connector: { label: answer.connector_label ?? '', host: answer.connector_host || null },
                playerName: answer.player_name, background: answer.background, speechStyle: answer.speech_style,
                sources: sources.map((source) => ({ kind: source.kind, npc: source.npc, text: source.text })),
                existing: readEntry(answer.entry),
            };
        },
        request: async (state, fingerprint, operationId) => {
            const answer = await post(state, 'request', { ...scope(state), source_fingerprint: fingerprint, operation_id: operationId, consent: true });
            const entry = readEntry(answer.entry);
            if (!entry || !isBool(answer.created)) throw failure('invalid');
            return { created: answer.created, entry };
        },
        entries: async (state) => {
            const answer = await post(state, 'entries', { ...scope(state), limit: ENTRY_LIMIT });
            if (!Array.isArray(answer.entries)) throw failure('invalid');
            return answer.entries.map(readEntry).filter(Boolean);
        },
    };

    // ---- Markup ----

    const noteHtml = (id, title, body) => `
        <section class="panel player-diary" aria-labelledby="${id}-title">
            <h2 id="${id}-title">Diary</h2>
            <p class="player-diary-state"><strong>${escapeHtml(title)}</strong> <span class="muted">${body}</span></p>
        </section>`;

    const panelHtml = (id) => `
        <section class="panel player-diary" aria-labelledby="${id}-title">
            <h2 id="${id}-title">Diary</h2>
            <p class="muted player-card-note">Private entries written as your character. Nothing is sent without your OK.</p>
            <p class="muted" role="status" data-role="load-status">Loading the diary…</p>
            <p class="error" role="alert" tabindex="-1" data-role="load-error" hidden></p>
            <div class="form-actions" data-role="reload-row" hidden>
                <button type="button" class="secondary" data-role="reload">Load the diary again</button>
            </div>
            <div class="player-diary-body" data-role="body" hidden>
                <div class="player-diary-column">
                    <fieldset class="player-diary-switches">
                        <legend class="player-diary-sr">Diary switches</legend>
                        <div class="player-diary-checks">
                            <label class="checkbox"><input type="checkbox" data-setting="enabled" aria-describedby="${id}-auto-note"> Diary on</label>
                            <label class="checkbox"><input type="checkbox" data-setting="after_sleep" aria-describedby="${id}-auto-note"> Write after sleeping</label>
                            <label class="checkbox"><input type="checkbox" data-setting="after_wait" aria-describedby="${id}-wait-note ${id}-auto-note"> Also after waiting</label>
                        </div>
                        <p class="muted player-diary-note" id="${id}-wait-note" data-role="wait-note"></p>
                        <p class="muted player-diary-note" role="status" id="${id}-auto-note" data-role="auto-note"></p>
                        <div class="form-actions">
                            <button type="button" class="secondary" data-role="revert" disabled>Cancel</button>
                            <button type="button" class="save-button" data-role="save" disabled>Save diary</button>
                            <span class="muted player-diary-inline-status" role="status" data-role="save-status"></span>
                        </div>
                        <p class="error" role="alert" tabindex="-1" data-role="save-error" hidden></p>
                    </fieldset>

                    <section class="player-diary-part" aria-labelledby="${id}-consent-title" data-role="consent-part" hidden>
                        <h3 id="${id}-consent-title">Automatic entries</h3>
                        <p data-role="consent-state"></p>
                        <details class="player-diary-more" data-role="consent-details">
                            <summary>What is sent</summary>
                            <dl class="player-diary-facts">
                                <dt>Diary connector</dt><dd data-role="connector"></dd>
                                <dt>Host</dt><dd data-role="host"></dd>
                                <dt>Sent</dt><dd><ul data-role="categories"></ul></dd>
                                <dt>Never sent</dt><dd><ul data-role="not-sent"></ul></dd>
                            </dl>
                        </details>
                        <p class="error" data-role="destination-note" hidden></p>
                        <div class="form-actions">
                            <button type="button" class="save-button" data-role="grant">Allow automatic entries</button>
                            <button type="button" class="secondary" data-role="revoke">Stop allowing</button>
                            <span class="muted player-diary-inline-status" role="status" data-role="consent-status"></span>
                        </div>
                        <p class="error" role="alert" tabindex="-1" data-role="consent-error" hidden></p>
                    </section>
                </div>

                <div class="player-diary-column">
                    <section class="player-diary-part" aria-labelledby="${id}-manual-title">
                        <h3 id="${id}-manual-title">Write an entry now</h3>
                        <div class="form-actions">
                            <button type="button" class="secondary" data-role="preview" aria-describedby="${id}-preview-help">Preview</button>
                            <span class="muted" id="${id}-preview-help">See exactly what is sent before writing.</span>
                        </div>
                        <div class="player-diary-preview" data-role="preview-box" hidden>
                            <dl class="player-diary-facts">
                                <dt>Diary connector</dt><dd data-role="preview-connector"></dd>
                                <dt>Host</dt><dd data-role="preview-host"></dd>
                                <dt>Player name</dt><dd data-role="preview-name"></dd>
                                <dt>Background</dt><dd><p class="player-diary-text" data-role="preview-background"></p></dd>
                                <dt>Speech style</dt><dd><p class="player-diary-text" data-role="preview-style"></p></dd>
                                <dt>Conversations</dt><dd><p class="muted" data-role="preview-count"></p><ol class="player-diary-lines" data-role="preview-lines" tabindex="0" aria-label="Conversation lines that would be sent"></ol></dd>
                            </dl>
                            <p class="muted" data-role="preview-existing" hidden></p>
                            <p class="error" tabindex="-1" data-role="preview-destination-note" hidden></p>
                            <label class="checkbox"><input type="checkbox" data-role="confirm"> Send exactly this once to the Diary Connector above</label>
                            <div class="form-actions">
                                <button type="button" class="save-button" data-role="request" disabled>Write entry</button>
                            </div>
                        </div>
                        <p class="muted" role="status" tabindex="-1" data-role="manual-status"></p>
                        <p class="error" role="alert" tabindex="-1" data-role="manual-error" hidden></p>
                    </section>

                    <section class="player-diary-part" aria-labelledby="${id}-entries-title" data-role="entries-part">
                        <div class="player-diary-part-head">
                            <h3 id="${id}-entries-title">Recent entries</h3>
                            <button type="button" class="player-link-button" data-role="entries-reload">Reload</button>
                        </div>
                        <p class="muted" role="status" data-role="receipt"></p>
                        <p class="muted" role="status" data-role="entries-status"></p>
                        <p class="error" role="alert" tabindex="-1" data-role="entries-error" hidden></p>
                        <ol class="player-diary-entries" data-role="entries"></ol>
                    </section>
                </div>
            </div>
        </section>`;

    // ---- Panel ----

    const show = (node, message) => {
        node.textContent = message;
        node.hidden = message === '';
    };

    // Whether focus is still on one of these controls or dropped to the page; only then may a late answer move it.
    const focusRests = (...controls) => {
        const focused = document.activeElement;
        return !focused || focused === document.body || controls.includes(focused);
    };

    const isCurrent = (state, step, token) => current === state && state.tokens[step] === token && state.container.isConnected;

    // Runs one API call for a step. A newer call of the same step, or leaving the panel, drops the answer.
    const call = async (state, step, run) => {
        const token = (state.tokens[step] || 0) + 1;
        state.tokens[step] = token;
        try {
            const answer = await run();
            return isCurrent(state, step, token) ? { answer } : null;
        } catch (error) {
            if (!isCurrent(state, step, token) || error?.name === 'AbortError') return null;
            return { code: typeof error?.code === 'string' ? error.code : 'invalid' };
        }
    };

    const fillList = (list, items, empty) => {
        list.replaceChildren(...items.map((value) => {
            const item = document.createElement('li');
            item.textContent = value;
            return item;
        }));
        if (items.length === 0) {
            const item = document.createElement('li');
            item.textContent = empty;
            list.append(item);
        }
    };

    const switchesChanged = (state) => state.saved !== null
        && Object.keys(state.draft).some((key) => state.draft[key] !== state.saved.switches[key]);

    // Draws switches, connector and consent from the saved settings, leaving unsaved switch edits alone when asked.
    const paintSettings = (state, keepDraft = false) => {
        const { saved, view } = state;
        if (!keepDraft) state.draft = { ...saved.switches };
        view.connector.textContent = !saved.connector ? 'None. Choose a Diary Connector in Settings.'
            : saved.connector.label || 'Unnamed connector';
        view.host.textContent = !saved.connector ? '—' : saved.connector.host || HOST_UNAVAILABLE;
        show(view.destinationNote, saved.connector && !saved.connector.host ? errorText('no_destination') : '');
        fillList(view.categories, saved.categories.map(([key, value]) => `${CATEGORY_TITLE[key] || key}: ${value}`), 'Nothing');
        fillList(view.notSent, saved.notSent, 'Not stated');
        const consent = saved.consent;
        const where = saved.connector ? `${saved.connector.label || 'Unnamed connector'}${saved.connector.host ? ` (${saved.connector.host})` : ''}` : '';
        if (consent.current) view.consentState.textContent = `Allowed${consent.grantedAt ? ` ${consent.grantedAt}` : ''}.${where ? ` Entries go to ${where}.` : ''}`;
        else if (consent.granted) view.consentState.textContent = 'Your earlier OK was for another connector or other sources, so it no longer applies. Allow again to resume.';
        else view.consentState.textContent = 'Not allowed yet. No automatic entry is written.';
        view.grant.textContent = consent.granted && !consent.current ? 'Allow again' : 'Allow automatic entries';
        // The part shows once automatic entries are saved on, or while an earlier OK can still be withdrawn.
        view.consentPart.hidden = !saved.switches.after_sleep && !consent.granted;
        // What is sent stays open until it is allowed for exactly this connector and these sources.
        view.consentDetails.open = !consent.current;
        paintControls(state);
    };

    // What the saved switches do, in the order the server checks them: master, then after sleeping, then after waiting.
    const automaticSummary = (saved) => {
        const { enabled, after_sleep: sleep, after_wait: wait } = saved.switches;
        if (!enabled) return 'Off. No entry is written.';
        if (!sleep) return 'Entries only when you ask.';
        const which = wait ? 'after sleeping or waiting' : 'after sleeping';
        if (!saved.consent.current) return `Writes ${which} once you allow it below.`;
        return `Writes ${which}.${saved.cooldown ? ` At most one every ${saved.cooldown} seconds.` : ''}`;
    };

    const paintControls = (state) => {
        const { view, busy, draft, saved } = state;
        if (!saved) return;
        // Saving or changing consent while an entry is being written would stop it, so both wait for it.
        const locked = busy.save || busy.consent || busy.manual;
        for (const key of ['enabled', 'after_sleep', 'after_wait']) view.checks[key].checked = draft[key];
        view.checks.enabled.disabled = locked;
        // A child under an off parent is greyed out, never cleared: its stored value is kept and saved back as it is.
        view.checks.after_sleep.disabled = locked || !draft.enabled;
        view.checks.after_wait.disabled = locked || !draft.enabled || !draft.after_sleep;
        for (const box of Object.values(view.checks)) box.dispatchEvent(new Event('settings-refresh'));
        show(view.waitNote, draft.after_wait && (!draft.enabled || !draft.after_sleep)
            ? 'Also after waiting is kept on and applies once Diary on and Write after sleeping are on.' : '');
        const changed = switchesChanged(state);
        view.save.disabled = locked || !changed;
        view.revert.disabled = locked || !changed;
        view.autoNote.textContent = changed ? '' : automaticSummary(saved);
        view.grant.hidden = saved.consent.current;
        view.revoke.hidden = !saved.consent.granted;

        const sendable = Boolean(saved.connector && saved.connector.host);
        view.grant.disabled = locked || !saved.fingerprint || !sendable || saved.consent.current || changed;
        view.revoke.disabled = locked || !saved.consent.granted || changed;
        view.grant.title = changed ? 'Save or revert the switches first.' : '';
        view.revoke.title = view.grant.title;

        const enabled = saved.switches.enabled;
        view.preview.disabled = busy.manual || !enabled || !saved.connector;
        view.confirm.disabled = busy.manual || !state.previewed || !state.previewed.host;
        view.request.disabled = busy.manual || !state.previewed || !state.previewed.host || !view.confirm.checked || !enabled;
        view.entriesReload.disabled = busy.entries;
    };

    // Reads the settings (then the entries). Failure shows a fixed message and a reload button.
    const load = async (state, retried = false) => {
        const { view } = state;
        view.reloadRow.hidden = true;
        show(view.loadError, '');
        view.loadStatus.hidden = false;
        view.loadStatus.textContent = 'Loading the diary settings…';
        state.root.setAttribute('aria-busy', 'true');
        const result = await call(state, 'load', () => api.settings(state));
        if (!result) return;
        state.root.setAttribute('aria-busy', 'false');
        if (result.code) {
            view.loadStatus.hidden = true;
            show(view.loadError, `The diary settings could not be loaded. ${errorText(result.code)}`);
            view.reloadRow.hidden = false;
            if (retried) view.reload.focus();
            return;
        }
        state.saved = result.answer;
        view.loadStatus.hidden = true;
        view.body.hidden = false;
        paintSettings(state);
        if (retried && focusRests(view.reload)) view.checks.enabled.focus();
        loadEntries(state);
    };

    // Reads the saved settings again after another change, keeping switch edits not yet saved.
    const reloadSettings = async (state) => {
        const result = await call(state, 'load', () => api.settings(state));
        if (!result || result.code) return;
        state.saved = result.answer;
        paintSettings(state, true);
    };

    // A saved change moves the settings revision on, so a preview shown before it can no longer be sent.
    const afterSave = (state, outcome) => {
        state.saved = outcome.settings;
        if (outcome.changed && state.previewed) {
            clearPreview(state);
            state.view.manualStatus.textContent = 'The settings changed, so the preview was cleared. Preview again to write an entry.';
        }
    };

    // Saves the three switches with the revision last read, leaving the standing consent as it is.
    const saveSwitches = async (state) => {
        const { view } = state;
        if (!switchesChanged(state)) return;
        state.busy.save = true;
        show(view.saveError, '');
        view.saveStatus.textContent = 'Saving…';
        paintControls(state);
        const standing = state.saved.consent.granted ? KEEP_CONSENT : false;
        const result = await call(state, 'save', () => api.save(state, { ...state.draft }, state.saved.revision, standing));
        if (!result) return;
        state.busy.save = false;
        if (!result.code) {
            afterSave(state, result.answer);
            view.saveStatus.textContent = result.answer.changed ? 'Saved.' : 'No change.';
            view.consentStatus.textContent = '';
            paintSettings(state);
            if (focusRests(view.save)) view.checks.enabled.focus();
            return;
        }
        view.saveStatus.textContent = '';
        show(view.saveError, `Not saved. ${errorText(result.code)}`);
        paintControls(state);
        if (focusRests(view.save)) view.saveError.focus();
        if (result.code === 'stale_revision') reloadSettings(state);
    };

    // Grants standing consent for the connector and policy shown, or withdraws it. The switches are sent as saved.
    const changeConsent = async (state, grant) => {
        const { view, saved } = state;
        if (switchesChanged(state) || (grant && (!saved.fingerprint || !saved.connector?.host))) return;
        const button = grant ? view.grant : view.revoke;
        state.busy.consent = true;
        show(view.consentError, '');
        view.consentStatus.textContent = grant ? 'Saving consent…' : 'Withdrawing consent…';
        paintControls(state);
        const result = await call(state, 'consent',
            () => api.save(state, { ...saved.switches }, saved.revision, grant, grant ? saved.fingerprint : null));
        if (!result) return;
        state.busy.consent = false;
        if (!result.code) {
            afterSave(state, result.answer);
            paintSettings(state);
            view.consentStatus.textContent = grant ? 'Saved.' : 'Stopped.';
            const next = grant ? view.revoke : view.grant;
            if (focusRests(button)) (next.hidden || view.consentPart.hidden ? view.checks.enabled : next).focus();
            return;
        }
        view.consentStatus.textContent = '';
        show(view.consentError, `${grant ? 'Consent was not saved.' : 'Consent was not withdrawn.'} ${errorText(result.code)}`);
        paintControls(state);
        if (focusRests(button)) view.consentError.focus();
        // The connector, policy or revision changed: read again so the player sees what a new grant would cover.
        if (['stale_consent', 'stale_revision', 'no_diary_connector'].includes(result.code)) reloadSettings(state);
    };

    // Forgets the preview and the request ID, so the next send needs a new preview and a new tick.
    const clearPreview = (state) => {
        state.previewed = null;
        state.operationId = null;
        state.view.previewBox.hidden = true;
        state.view.confirm.checked = false;
        paintControls(state);
    };

    // Shows exactly what a manual entry would send. The server calls no connector for this.
    const preview = async (state) => {
        const { view } = state;
        clearPreview(state);
        state.busy.manual = true;
        show(view.manualError, '');
        view.manualStatus.textContent = 'Preparing the preview…';
        paintControls(state);
        const result = await call(state, 'manual', () => api.preview(state));
        if (!result) return;
        state.busy.manual = false;
        if (result.code) {
            view.manualStatus.textContent = '';
            show(view.manualError, `No preview. ${errorText(result.code)}`);
            paintControls(state);
            if (focusRests(view.preview)) view.manualError.focus();
            return;
        }
        const shown = result.answer;
        state.previewed = { fingerprint: shown.fingerprint, host: shown.connector.host };
        view.previewConnector.textContent = shown.connector.label || 'Unnamed connector';
        view.previewHost.textContent = shown.connector.host || HOST_UNAVAILABLE;
        show(view.previewDestinationNote, shown.connector.host ? '' : errorText('no_destination'));
        view.previewName.textContent = shown.playerName;
        view.previewBackground.textContent = shown.background || 'Empty: not sent.';
        view.previewStyle.textContent = shown.speechStyle || 'Empty: not sent.';
        view.previewCount.textContent = shown.sources.length === 0 ? 'None.'
            : `${shown.sources.length} ${shown.sources.length === 1 ? 'line' : 'lines'}, oldest first:`;
        view.previewLines.replaceChildren(...shown.sources.map((source) => {
            const item = document.createElement('li');
            item.textContent = `${source.kind === 'said' ? `I said to ${source.npc}` : `${source.npc} said to me`}: ${source.text}`;
            return item;
        }));
        show(view.previewExisting, shown.existing
            ? 'An entry was already written from exactly these sources. Sending again returns that entry without contacting the connector.' : '');
        view.previewBox.hidden = false;
        view.manualStatus.textContent = shown.connector.host ? 'Check what would be sent, then tick the box to write one entry.'
            : 'Nothing can be sent until the Diary Connector has a usable address.';
        paintControls(state);
        if (focusRests(view.preview)) (shown.connector.host ? view.confirm : view.previewDestinationNote).focus();
    };

    // Sends one request for the previewed sources. The same request ID is reused until it is known to have failed.
    const request = async (state) => {
        const { view } = state;
        if (!state.previewed || !state.previewed.host || state.busy.manual || !view.confirm.checked) return;
        state.operationId ??= newOperationId();
        const operationId = state.operationId;
        state.busy.manual = true;
        show(view.manualError, '');
        view.manualStatus.textContent = 'Writing the entry… this can take a minute. Leaving the page does not stop it.';
        paintControls(state);
        if (focusRests(view.request)) view.manualStatus.focus();
        const result = await call(state, 'manual', () => api.request(state, state.previewed.fingerprint, operationId));
        if (!result) return;
        state.busy.manual = false;
        if (!result.code) {
            const { created, entry } = result.answer;
            clearPreview(state);
            view.manualStatus.textContent = '';
            view.receipt.textContent = created
                ? `Last request: a new entry was written${entry.writtenAt ? ` ${entry.writtenAt}` : ''}.`
                : 'Last request: no new call. The entry already written for these sources (or this request) is shown below.';
            loadEntries(state);
            if (focusRests(view.manualStatus, view.request)) view.preview.focus();
            return;
        }
        const code = result.code;
        view.manualStatus.textContent = '';
        view.receipt.textContent = 'Last request: no entry was kept.';
        if (code === 'network' || code === 'busy' || code === 'unavailable') {
            // The outcome may be unknown: the same request ID returns the entry if one was written meanwhile.
            show(view.manualError, `${errorText(code)} Write entry sends the same request again and will not write a second entry.`);
        } else if (code === 'provider_failed' || code === 'operation_reused') {
            // That request ID is used up; the preview and the tick still hold, so the next send gets a new one.
            state.operationId = null;
            show(view.manualError, errorText(code));
        } else {
            clearPreview(state);
            show(view.manualError, `Not written. ${errorText(code)}`);
            if (code === 'disabled' || code === 'revoked') reloadSettings(state);
        }
        paintControls(state);
        if (focusRests(view.manualStatus, view.request)) view.manualError.focus();
    };

    // Lists the most recent written entries of the loaded game, newest first, as plain text.
    const loadEntries = async (state) => {
        const { view } = state;
        state.busy.entries = true;
        show(view.entriesError, '');
        view.entriesStatus.textContent = 'Loading entries…';
        view.entriesPart.setAttribute('aria-busy', 'true');
        paintControls(state);
        const result = await call(state, 'entries', () => api.entries(state));
        if (!result) return;
        state.busy.entries = false;
        view.entriesPart.setAttribute('aria-busy', 'false');
        if (result.code) {
            view.entriesStatus.textContent = '';
            show(view.entriesError, `Entries could not be loaded. ${errorText(result.code)}`);
            paintControls(state);
            return;
        }
        const entries = result.answer;
        view.entries.replaceChildren(...entries.map((entry) => {
            const item = document.createElement('li');
            const meta = document.createElement('p');
            meta.className = 'muted player-diary-entry-meta';
            meta.textContent = [TRIGGER_TEXT[entry.trigger] || '', entry.writtenAt,
                isCount(entry.sourceCount) ? `${entry.sourceCount} ${entry.sourceCount === 1 ? 'line' : 'lines'} used` : ''].filter(Boolean).join(' · ');
            const body = document.createElement('p');
            body.className = 'player-diary-entry-text';
            body.textContent = entry.text;
            if (meta.textContent) item.append(meta);
            item.append(body);
            return item;
        }));
        view.entriesStatus.textContent = entries.length === 0 ? 'No entries yet.' : '';
        paintControls(state);
    };

    // Leaves the panel: calls in flight are aborted on the page and any late answer is dropped.
    const unmount = () => {
        const state = current;
        if (!state) return;
        current = null;
        state.controller.abort();
        if (state.container.isConnected) state.container.replaceChildren();
    };

    // Whether the panel holds switch edits not yet saved, so the page can ask before leaving.
    const dirty = () => Boolean(current && switchesChanged(current));

    // Draws the panel for the playthrough app.js shows; only the active playthrough with a known load gets the full panel.
    const mount = (container, { playthroughId, apiRoot, uiBase = '' } = {}) => {
        unmount();
        if (!container) return;
        const id = `player-diary-${++mounts}`;
        if (context.state === 'remote') {
            container.innerHTML = noteHtml(id, 'Diary unavailable.',
                'Reload this page. If it persists, check the CHIM server.');
            return;
        }
        if (context.state === 'unavailable') {
            container.innerHTML = noteHtml(id, 'Cannot be read now.',
                'CHIM could not open its database. Check that the server is running, then reload.');
            return;
        }
        if (context.state === 'inactive') {
            container.innerHTML = noteHtml(id, 'No game loaded.',
                'The diary works for the playthrough loaded in Skyrim. Load a save, then reload this page.');
            return;
        }
        if (playthroughId !== context.playthroughId) {
            const href = `${uiBase}/configuration?${new URLSearchParams({ tab: 'player', playthrough: context.playthroughId })}`;
            container.innerHTML = noteHtml(id, 'Not the loaded playthrough.',
                `The diary works only for the playthrough loaded in the game. <a href="${escapeHtml(href)}">Open the loaded playthrough</a>`);
            return;
        }
        if (!isText(apiRoot)) {
            container.innerHTML = noteHtml(id, 'Cannot be shown.', 'This page did not receive its API address. Reload the page.');
            return;
        }
        container.innerHTML = panelHtml(id);
        const photo = document.createElement('img');
        photo.className = 'player-thumbnail';
        photo.alt = '';
        photo.hidden = true;
        photo.onload = () => { photo.hidden = false; };
        photo.src = apiRoot + '/edit/gallery/player/' + encodeURIComponent(playthroughId) + '?thumbnail=1';
        container.querySelector('h2').prepend(photo);
        const find = (role) => container.querySelector(`[data-role="${role}"]`);
        const check = (name) => container.querySelector(`[data-setting="${name}"]`);
        const state = {
            container, root: container.querySelector('section'), apiRoot,
            playthroughId: context.playthroughId, sessionId: context.sessionId,
            controller: new AbortController(), tokens: {},
            busy: { save: false, consent: false, manual: false, entries: false },
            saved: null, draft: null,
            previewed: null, // { fingerprint } of the preview shown
            operationId: null, // the request ID of the entry being asked for; kept until it is known to be used up
            view: {
                loadStatus: find('load-status'), loadError: find('load-error'), reloadRow: find('reload-row'), reload: find('reload'),
                body: find('body'), save: find('save'), revert: find('revert'), saveStatus: find('save-status'), saveError: find('save-error'),
                checks: { enabled: check('enabled'), after_sleep: check('after_sleep'), after_wait: check('after_wait') },
                autoNote: find('auto-note'), waitNote: find('wait-note'), destinationNote: find('destination-note'),
                connector: find('connector'), host: find('host'), categories: find('categories'), notSent: find('not-sent'),
                consentState: find('consent-state'), grant: find('grant'), revoke: find('revoke'),
                consentPart: find('consent-part'), consentDetails: find('consent-details'),
                consentStatus: find('consent-status'), consentError: find('consent-error'),
                preview: find('preview'), previewBox: find('preview-box'), previewConnector: find('preview-connector'),
                previewHost: find('preview-host'), previewName: find('preview-name'), previewBackground: find('preview-background'),
                previewStyle: find('preview-style'), previewCount: find('preview-count'), previewLines: find('preview-lines'),
                previewExisting: find('preview-existing'), previewDestinationNote: find('preview-destination-note'),
                confirm: find('confirm'), request: find('request'),
                manualStatus: find('manual-status'), manualError: find('manual-error'), receipt: find('receipt'),
                entriesPart: find('entries-part'), entries: find('entries'), entriesStatus: find('entries-status'),
                entriesError: find('entries-error'), entriesReload: find('entries-reload'),
            },
        };
        current = state;
        // Reset a diary preference like an ordinary edit. Consent still has its own explicit actions.
        for (const box of Object.values(state.view.checks)) {
            box.setAttribute('role','switch');
            const label = box.closest('label');
            label.after(ChimSettingControls.reset(box,label.textContent.trim(),false,() => box.checked));
        }
        Object.entries(state.view.checks).forEach(([key, box]) => box.addEventListener('change', () => {
            state.draft[key] = box.checked;
            paintControls(state);
            state.view.saveStatus.textContent = switchesChanged(state) ? 'Unsaved' : '';
        }));
        state.view.save.addEventListener('click', () => saveSwitches(state));
        state.view.revert.addEventListener('click', () => {
            state.draft = { ...state.saved.switches };
            state.view.saveStatus.textContent = '';
            show(state.view.saveError, '');
            paintControls(state);
            state.view.checks.enabled.focus();
        });
        state.view.reload.addEventListener('click', () => load(state, true));
        state.view.grant.addEventListener('click', () => changeConsent(state, true));
        state.view.revoke.addEventListener('click', () => changeConsent(state, false));
        state.view.preview.addEventListener('click', () => preview(state));
        state.view.confirm.addEventListener('change', () => paintControls(state));
        state.view.request.addEventListener('click', () => request(state));
        state.view.entriesReload.addEventListener('click', () => loadEntries(state));
        load(state);
    };

    window.addEventListener('pagehide', unmount);
    window.ChimPlayerDiary = { mount, unmount, dirty };
})();
