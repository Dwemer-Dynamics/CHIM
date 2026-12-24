/**
 * Runs the Voice Samples tab of Voice Management (tts-studio.twig): upload a sample for a new voice ID, browse
 * the server's voice samples as the original page's voice tiles, play one, replace it with a file of your own,
 * and audition a short line on a TTS connector (which speaks with its own voice mapping for the voice ID, or
 * with the sample when it uses one; the sample is not guaranteed to be cloned).
 *
 * The markup is drawn by the template; this script binds to its data-role elements. Everything goes through
 * /api/v1/tts/studio*. Nothing is sent to a TTS provider until Audition or a tile's Test voice is pressed (both speak
 * the line with the chosen connector, the one NPCs speak with by default unless another was chosen), and a sample is only
 * overwritten after a confirmation that shows the SHA-256 being replaced; the server refuses the write (409)
 * when the stored sample no longer has that SHA-256. A new voice is sent with no expected SHA-256, so an
 * existing sample is never overwritten from the upload section. A late answer for a voice, file or line that
 * is no longer shown is ignored, and its audio is never played.
 *
 * The chosen voice is kept in the address (#voice=…) and, with the chosen connector, in this tab's
 * sessionStorage (keyed by this installation's API path, so installations at the root and under a sub-path
 * of one origin keep their own), so a reload, a direct link or a return from Pronunciations reopens it.
 * Nothing else is stored. Leaving the page with a chosen file that is not uploaded, or choosing another voice
 * while a replacement file is chosen, asks first; leaving while an upload runs asks too.
 *
 * Several New Voices (the donor's multi-file upload, without ZIP): each chosen file becomes the voice named by
 * its file name, sent one at a time with no expected SHA-256, so an existing sample is never overwritten (IDs
 * already in the library are skipped before sending, and the server refuses any it holds meanwhile with 409).
 * A refused file is reported and the next one goes on; an unknown outcome stops the run. Nothing is retried.
 */
(() => {
    'use strict';

    const root = document.querySelector('#tts-studio');
    if (!root) return;

    const apiRoot = String(root.dataset.apiRoot || '').replace(/\/+$/, '');
    // Sent on every write, so the server can tell a studio request from a stray form post.
    const MARKER = 'tts-studio';
    const MAX_AUDITION_CHARACTERS = 300;
    // The server's sample converter takes at most 4 MiB of WAV (VoiceSampleConverter::MAX_INPUT_BYTES).
    const MAX_UPLOAD_BYTES = 4 * 1024 * 1024;
    const MAX_UPLOAD_TEXT = '4 MiB';
    // Longest list drawn at once; the filter narrows a larger library.
    const LIST_LIMIT = 500;
    const SAMPLE_LINE = 'Well met, traveler. This is how I sound.';
    const DEFERRED_RELOAD_TEXT = 'The library is loaded again when the upload finishes.';
    const AUDIO_TYPES = ['audio/wav', 'audio/x-wav', 'audio/wave', 'audio/vnd.wave'];
    // The server stores a voice under VoiceSampleCache::normalizeVoiceId(); a new voice is sent in that form.
    const MAX_VOICE_ID_LENGTH = 128;
    // Per-tab memory of the chosen voice and connector; never a sample, a line or a secret. The key carries the
    // installation's API path, so a chim at the origin's root and one mounted under a sub-path never share it.
    const STORAGE_KEY = (() => {
        let path = apiRoot;
        try {
            path = new URL(apiRoot || '.', window.location.href).pathname;
        } catch {
            // A path the URL parser refuses is used as written.
        }
        return `chim.tts-studio.selection:${path}`;
    })();
    const HASH_PREFIX = '#voice=';
    const remembered = (() => {
        try {
            const value = JSON.parse(window.sessionStorage.getItem(STORAGE_KEY) || 'null');
            return value && typeof value === 'object' ? value : {};
        } catch {
            return {};
        }
    })();
    const remember = (changes) => {
        Object.assign(remembered, changes);
        try {
            window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify({
                voice: typeof remembered.voice === 'string' ? remembered.voice : null,
                connector: typeof remembered.connector === 'string' ? remembered.connector : null,
            }));
        } catch {
            // Storage may be off; the page works without it.
        }
    };
    const linkedVoice = () => {
        if (!window.location.hash.startsWith(HASH_PREFIX)) return null;
        try {
            return decodeURIComponent(window.location.hash.slice(HASH_PREFIX.length)) || null;
        } catch {
            return null;
        }
    };
    // Shows the chosen voice in the address without adding a history entry.
    const showInAddress = (voiceId) => {
        const hash = voiceId ? `${HASH_PREFIX}${encodeURIComponent(voiceId)}` : '';
        if (window.location.hash === hash) return;
        try {
            window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}${hash}`);
        } catch {
            // An address that cannot be changed only loses the reopen link.
        }
    };
    // How each driver speaks a game voice in an audition (TTSWrapper::speaksGameVoice(), PocketTtsDriver::speaksGameVoice()).
    const DRIVER_HELP = {
        pockettts: 'PocketTTS auditions this stored sample only when the connector uses the audio.cpp API on this machine (localhost) and the sample is a 16-bit PCM WAV. A remote audio.cpp service or the legacy PocketTTS API never qualifies, whatever the driver supports.',
        inworld: 'Inworld speaks the voice with its account copy. The first audition of a voice without one links an account voice of the same name or clones one from this sample (a billed request); the game then uses that voice too.',
        cartesia: 'Cartesia speaks the voice with its account copy. The first audition of a voice without one links an account voice of the same name or clones one from this sample (a billed request); the game then uses that voice too.',
    };
    const MAPPED_HELP = 'This connector speaks a game voice only through its provider-specific voice mapping, where its driver supports one, with the provider\'s own voice; it does not use or upload this sample.';
    const REFUSED_HELP = 'When the connector would not speak this voice, the server refuses the audition instead of using a default voice.';

    const view = {};
    root.querySelectorAll('[data-role]').forEach((element) => {
        const name = element.dataset.role.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
        view[name] = element;
    });
    // The main scroller of the page (the shell's embed frame); the document body itself never scrolls.
    const main = root.closest('#main-content');

    const emptyFile = (token) => ({ token, name: '', bytes: 0, buffer: null, sha: null, kind: null, reading: false, problem: '' });
    // The two places a file can be chosen: a new voice in Voice Sample Upload, a replacement for the selected voice.
    const uploads = {
        new: { key: 'new', file: emptyFile(0), input: view.newFile, info: view.newFileInfo, button: view.newUpload, status: view.newStatus, error: view.newError },
        replace: { key: 'replace', file: emptyFile(0), input: view.replaceFile, info: view.replaceFileInfo, button: view.replaceUpload, status: view.replaceStatus, error: view.replaceError },
    };

    const state = {
        loaded: false,
        samples: [],
        connectors: [],
        // The connector NPCs speak with by default (the server's answer); chosen first when no other was picked.
        activeConnectorId: '',
        connectorId: typeof remembered.connector === 'string' ? remembered.connector : '',
        // The voice a link or an earlier visit asks to reopen once the library is first loaded.
        reopen: linkedVoice() ?? (typeof remembered.voice === 'string' ? remembered.voice : null),
        reopenLinked: linkedVoice() !== null,
        // 'none' or 'voice' (a sample of the library is open below the grid).
        mode: 'none',
        selectedId: null,
        // deferred: load the library again once the upload settles (a read was dropped, asked for or a 409 came).
        library: { token: 0, controller: null, deferred: false },
        // Source playback or audition; one at a time.
        // busy: the request in flight ('source' or 'audition'); kind: what started the audio shown or awaited.
        play: { token: 0, controller: null, url: null, busy: null, kind: null },
        // The upload in flight: null, 'new' or 'replace'; only one at a time.
        uploading: null,
        confirming: false,
        // Several New Voices: the chosen files, and whether the run should stop after the file being sent.
        batch: { files: [], stop: false },
    };

    const characterCount = (text) => Array.from(text).length;
    const numberFormat = new Intl.NumberFormat();
    const formatBytes = (bytes) => {
        if (!Number.isFinite(bytes)) return 'Unknown';
        if (bytes < 1024) return `${numberFormat.format(bytes)} bytes`;
        if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
        return `${(bytes / 1024 / 1024).toFixed(2)} MB`;
    };
    const shortSha = (sha) => (sha ? sha.slice(0, 12) : '');
    const byVoiceId = (left, right) => left.voice_id.localeCompare(right.voice_id, undefined, { sensitivity: 'base', numeric: true });
    const selectedSample = () => (state.mode === 'voice' ? state.samples.find((sample) => sample.voice_id === state.selectedId) || null : null);

    // Mirrors VoiceSampleCache::normalizeVoiceId() (PHP trim, ASCII strtolower): { id } when the server
    // would accept the name, else { problem }.
    const normalizeVoiceId = (raw) => {
        const id = String(raw).replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '')
            .replace(/[A-Z]/g, (letter) => letter.toLowerCase())
            .replaceAll(' ', '_')
            .replace(/\.wav$/, '');
        if (id === '' || new TextEncoder().encode(id).length > MAX_VOICE_ID_LENGTH) return { problem: `A voice ID needs 1 to ${MAX_VOICE_ID_LENGTH} characters.` };
        if (!/^[a-z0-9_-][a-z0-9_.-]*$/.test(id) || id.includes('..')) return { problem: 'Use letters, digits, "_", "-" and "." only (spaces become "_").' };
        return { id };
    };
    const newVoiceId = () => normalizeVoiceId(view.newId.value);

    // Keeps only well-formed samples, so a bad entry cannot break the page.
    const normalizeSample = (sample) => {
        if (!sample || typeof sample.voice_id !== 'string' || sample.voice_id === '') return null;
        return {
            voice_id: sample.voice_id,
            sha256: typeof sample.sha256 === 'string' ? sample.sha256 : '',
            bytes: Number.isFinite(sample.bytes) ? sample.bytes : NaN,
            source_path: typeof sample.source_path === 'string' && sample.source_path !== '' ? sample.source_path : null,
        };
    };

    const normalizeConnector = (connector) => {
        if (!connector || (typeof connector.id !== 'number' && typeof connector.id !== 'string')) return null;
        return { id: String(connector.id), raw: connector.id, label: String(connector.label ?? '').trim(), driver: String(connector.driver ?? '').trim() };
    };

    const connectorText = (connector) => connector.label || connector.driver || 'Unnamed';

    // ----- Requests -------------------------------------------------------------------------------

    const send = (path, { body, signal, accept = 'application/json' } = {}) => fetch(`${apiRoot}/${path}`, {
        method: body === undefined ? 'GET' : 'POST',
        headers: {
            Accept: accept,
            ...(body === undefined ? {} : { 'Content-Type': 'application/json', 'X-Chim-Request': MARKER }),
        },
        body: body === undefined ? undefined : JSON.stringify(body),
        cache: 'no-store',
        credentials: 'same-origin',
        signal,
    });

    // Turns a refused or failed answer into an Error that keeps the HTTP status.
    const failure = async (response) => {
        const body = await response.json().catch(() => null);
        const message = body && typeof body.error === 'string' && body.error.trim() !== ''
            ? body.error.trim()
            : `The server answered HTTP ${response.status}.`;
        return Object.assign(new Error(message), { status: response.status });
    };

    const readJson = async (response) => {
        if (!response.ok) throw await failure(response);
        const body = await response.json().catch(() => null);
        if (!body || typeof body !== 'object') throw new Error('The server sent an answer the studio cannot read.');
        return body;
    };

    const readWav = async (response) => {
        if (!response.ok) throw await failure(response);
        const type = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
        if (!AUDIO_TYPES.includes(type)) throw new Error('The server did not send WAV audio.');
        const blob = await response.blob();
        if (blob.size === 0) throw new Error('The server sent empty audio.');
        return blob;
    };

    const networkMessage = (error, fallback) => (error instanceof TypeError ? fallback : error.message);

    // Whether focus is still where a pending step left it: on one of its controls, or dropped to the page when
    // that control was disabled or hidden. Only then may a late answer move focus; a user who went on is left there.
    const focusRests = (...controls) => {
        const focused = document.activeElement;
        return !focused || focused === document.body || focused === main || controls.includes(focused);
    };

    // ----- Library --------------------------------------------------------------------------------

    const visibleSamples = () => {
        const needle = view.filter.value.trim().toLocaleLowerCase();
        return needle === '' ? state.samples : state.samples.filter((sample) => sample.voice_id.toLocaleLowerCase().includes(needle));
    };

    // The tile buttons that open a voice; the arrow keys move between them.
    const voiceButtons = () => Array.from(view.voices.querySelectorAll('button.voice-name'));

    // Draws the tiles; the voice that had focus keeps it (when it is gone, focus stays in the grid or goes to
    // the filter), and only one tile is in the tab order.
    const renderLibrary = () => {
        const focusedId = document.activeElement?.closest?.('#tts-studio-voices') ? document.activeElement.dataset.voiceId : null;
        const matches = visibleSamples();
        const shown = matches.slice(0, LIST_LIMIT);
        view.voices.replaceChildren(...shown.map((sample) => {
            const item = document.createElement('li');
            item.className = 'voice-status-item';
            item.dataset.voiceId = sample.voice_id;
            if (state.mode === 'voice' && sample.voice_id === state.selectedId) item.setAttribute('aria-current', 'true');
            const name = document.createElement('button');
            name.type = 'button';
            name.className = 'voice-name';
            name.dataset.voiceId = sample.voice_id;
            name.tabIndex = -1;
            name.textContent = sample.voice_id;
            if (item.hasAttribute('aria-current')) name.setAttribute('aria-current', 'true');
            const meta = document.createElement('span');
            meta.className = 'voice-id';
            meta.textContent = `${formatBytes(sample.bytes)} · ${shortSha(sample.sha256)}`;
            meta.title = `${formatBytes(sample.bytes)} · SHA-256 ${sample.sha256}`;
            // The original tile's test button: speaks the line with the chosen TTS connector, as Audition does.
            const buttons = document.createElement('div');
            buttons.className = 'button-container';
            const play = document.createElement('button');
            play.type = 'button';
            play.className = 'play-btn';
            play.dataset.playVoice = sample.voice_id;
            play.tabIndex = -1;
            play.setAttribute('aria-hidden', 'true');
            play.title = 'Test voice';
            play.textContent = '▶';
            buttons.append(play);
            item.append(name, meta, buttons);
            return item;
        }));
        const buttons = voiceButtons();
        const tabStop = buttons.find((button) => button.dataset.voiceId === focusedId)
            || buttons.find((button) => button.hasAttribute('aria-current'))
            || buttons[0];
        if (tabStop) tabStop.tabIndex = 0;
        if (focusedId !== null) (tabStop || view.filter).focus();

        if (!state.loaded) return;
        const total = state.samples.length;
        if (total === 0) view.count.textContent = 'No voice samples yet. Export voices from the game, or upload one above.';
        else if (matches.length === 0) view.count.textContent = `No voice matches the filter (${numberFormat.format(total)} in all).`;
        else if (matches.length > shown.length) view.count.textContent = `Showing the first ${numberFormat.format(shown.length)} of ${numberFormat.format(matches.length)} matching voices; filter to narrow.`;
        else view.count.textContent = `${numberFormat.format(matches.length)} of ${numberFormat.format(total)} voices.`;
    };

    const fillConnectors = () => {
        const select = view.connector;
        select.replaceChildren(...state.connectors.map((connector) => {
            const option = document.createElement('option');
            option.value = connector.id;
            option.textContent = connectorText(connector);
            return option;
        }));
        if (!state.connectors.some((connector) => connector.id === state.connectorId)) {
            const active = state.connectors.find((connector) => connector.id === state.activeConnectorId);
            state.connectorId = active?.id ?? state.connectors[0]?.id ?? '';
        }
        select.value = state.connectorId;
        describeConnector();
    };

    // Says how the chosen connector's driver speaks a game voice, as the server decides it.
    const describeConnector = () => {
        const connector = state.connectors.find((candidate) => candidate.id === view.connector.value);
        if (!connector) {
            view.connectorHelp.textContent = 'No TTS connector is set up, so nothing can be auditioned. Add one under TTS in Configuration.';
            return;
        }
        view.connectorHelp.textContent = `${DRIVER_HELP[connector.driver.toLowerCase()] ?? MAPPED_HELP} ${REFUSED_HELP}`;
    };

    // Scrolls only the given container so the element shows.
    const revealIn = (container, element) => {
        if (!container || !element) return;
        const outer = container.getBoundingClientRect();
        const inner = element.getBoundingClientRect();
        if (inner.top >= outer.top && inner.bottom <= outer.bottom) return;
        const offset = inner.top < outer.top || inner.height > outer.height ? inner.top - outer.top - 8 : inner.bottom - outer.bottom + 8;
        container.scrollBy({ top: offset });
    };

    // Reopens, once, the voice a link (#voice=…) or this tab's last visit chose, unless another was chosen since.
    const reopenVoice = () => {
        const voiceId = state.reopen;
        const linked = state.reopenLinked;
        state.reopen = null;
        state.reopenLinked = false;
        if (voiceId === null || state.mode !== 'none') return;
        if (!state.samples.some((sample) => sample.voice_id === voiceId)) {
            if (linked) view.libraryStatus.textContent = `Voice ${voiceId} from the link is not in the library.`;
            showInAddress(null);
            return;
        }
        choose(voiceId);
        const tile = view.voices.querySelector('[aria-current="true"]');
        if (tile) revealIn(view.voices, tile);
        // A link or a return opens on the voice it names, as the original page reopened its tab.
        revealIn(main, view.detail);
    };

    // Loads the library and connectors; a choice that is still listed stays selected. While an upload runs, the
    // list could show the sample from before or after the write, so it is loaded once the upload settles instead.
    const loadLibrary = async () => {
        if (state.uploading) {
            state.library.deferred = true;
            view.libraryStatus.textContent = DEFERRED_RELOAD_TEXT;
            return;
        }
        state.library.controller?.abort();
        const controller = new AbortController();
        const token = ++state.library.token;
        state.library.controller = controller;
        view.voices.setAttribute('aria-busy', 'true');
        // Reload is disabled while it runs; focus that rested on it is given back when the load ends.
        const fromReload = document.activeElement === view.reload;
        view.reload.disabled = true;
        view.count.textContent = 'Loading voices…';
        view.loadError.hidden = true;
        try {
            const body = await readJson(await send('studio', { signal: controller.signal }));
            if (token !== state.library.token) return;
            state.samples = (Array.isArray(body.samples) ? body.samples : []).map(normalizeSample).filter(Boolean).sort(byVoiceId);
            state.connectors = (Array.isArray(body.connectors) ? body.connectors : []).map(normalizeConnector).filter(Boolean);
            state.activeConnectorId = body.active_connector_id == null ? '' : String(body.active_connector_id);
            state.loaded = true;
            fillConnectors();
            if (state.mode === 'voice' && !selectedSample()) {
                view.libraryStatus.textContent = `Voice ${state.selectedId} is no longer in the library.`;
                // Its controls are hidden; focus that was among them goes to the panel's heading.
                const inDetail = [view.detailGrid, view.playerBlock].some((block) => block.contains(document.activeElement));
                choose(null);
                if (inDetail) view.detailHeading.focus();
            } else {
                renderDetail();
            }
            renderLibrary();
            reopenVoice();
        } catch (error) {
            if (token !== state.library.token || error.name === 'AbortError') return;
            view.count.textContent = state.loaded ? 'The library could not be loaded again; the voices below may be out of date.' : 'The library could not be loaded.';
            view.loadError.textContent = networkMessage(error, 'The server could not be reached. Check that it is running, then press Refresh Voice Library.');
            view.loadError.hidden = false;
            if (focusRests(view.reload)) view.loadError.focus();
        } finally {
            if (token === state.library.token) {
                state.library.controller = null;
                view.voices.setAttribute('aria-busy', 'false');
                view.reload.disabled = false;
                if (fromReload && focusRests(view.reload)) view.reload.focus();
            }
        }
    };

    // Drops a library read in flight, whose answer may predate an upload, and tells whether there was one.
    const dropLibraryRead = () => {
        if (!state.library.controller) return false;
        state.library.controller.abort();
        state.library.controller = null;
        state.library.token += 1;
        view.voices.setAttribute('aria-busy', 'false');
        view.reload.disabled = false;
        renderLibrary();
        return true;
    };

    // ----- Playback (source sample and audition) --------------------------------------------------

    // Stops playback and any pending audio request, and frees the audio's memory.
    const stopPlayback = () => {
        state.play.token += 1;
        state.play.controller?.abort();
        state.play.controller = null;
        state.play.busy = null;
        view.audio.pause();
        view.audio.removeAttribute('src');
        view.audio.load();
        view.audio.hidden = true;
        if (state.play.url) URL.revokeObjectURL(state.play.url);
        state.play.url = null;
        view.nowPlaying.textContent = '';
    };

    const clearPlayMessages = () => {
        view.playStatus.textContent = '';
        view.playError.hidden = true;
        view.playError.textContent = '';
    };

    // Shows a playback error; it takes focus only from Stop or the player, which the failure disables or hides.
    const playError = (message, focus = focusRests(view.stop, view.audio)) => {
        view.playStatus.textContent = '';
        view.playError.textContent = message;
        view.playError.hidden = false;
        if (focus) view.playError.focus();
    };

    // Runs one audio request; its answer plays only if nothing newer started and the voice is unchanged.
    const playFrom = async (kind, voiceId, path, body, caption) => {
        stopPlayback();
        clearPlayMessages();
        const controller = new AbortController();
        const token = state.play.token;
        state.play.controller = controller;
        state.play.busy = kind;
        state.play.kind = kind;
        view.playStatus.textContent = kind === 'audition' ? 'Generating the audition…' : 'Loading the sample…';
        // Focus moves to Stop before the pressed button is disabled, so keyboard focus is never lost.
        const pressed = kind === 'audition' ? view.audition : view.playSource;
        if (document.activeElement === pressed) {
            view.stop.disabled = false;
            view.stop.focus();
        }
        refresh();
        const current = () => token === state.play.token && state.mode === 'voice' && state.selectedId === voiceId;
        try {
            const blob = await readWav(await send(path, { body, signal: controller.signal, accept: 'audio/wav, application/json' }));
            if (!current()) return;
            state.play.url = URL.createObjectURL(blob);
            view.audio.src = state.play.url;
            view.audio.hidden = false;
            view.nowPlaying.textContent = caption;
            view.playStatus.textContent = kind === 'audition' ? 'Audition ready.' : 'Sample loaded.';
            view.audio.play().catch(() => {
                if (current()) view.playStatus.textContent = 'Press play to listen.';
            });
        } catch (error) {
            if (!current() || error.name === 'AbortError') return;
            const fallback = kind === 'audition'
                ? 'The server could not be reached; the audition may or may not have been sent to the provider.'
                : 'The server could not be reached.';
            playError(networkMessage(error, fallback));
        } finally {
            if (token === state.play.token) {
                state.play.controller = null;
                state.play.busy = null;
                refresh();
            }
        }
    };

    const playSource = () => {
        const sample = selectedSample();
        if (!sample) return;
        playFrom('source', sample.voice_id, `studio/sample?voice_id=${encodeURIComponent(sample.voice_id)}`, undefined,
            `Sample of ${sample.voice_id} (SHA-256 ${shortSha(sample.sha256)}…)`);
    };

    const audition = () => {
        const sample = selectedSample();
        const text = view.text.value.trim();
        const connector = state.connectors.find((candidate) => candidate.id === view.connector.value);
        if (!sample || !connector || characterCount(text) < 1 || characterCount(text) > MAX_AUDITION_CHARACTERS) return;
        playFrom('audition', sample.voice_id, 'studio/audition', { connector_id: connector.raw, voice_id: sample.voice_id, text },
            `Audition of ${sample.voice_id} on ${connectorText(connector)}`);
    };

    // ----- Upload ---------------------------------------------------------------------------------

    const clearUploadMessages = (context) => {
        context.status.textContent = '';
        context.error.hidden = true;
        context.error.textContent = '';
    };

    // Shows an upload error; it takes focus only where the upload left it (on the progress line).
    const uploadError = (context, message) => {
        context.status.textContent = '';
        context.error.textContent = message;
        context.error.hidden = false;
        if (focusRests(context.status)) context.error.focus();
    };

    const closeConfirm = () => {
        state.confirming = false;
        view.confirm.hidden = true;
        view.confirmText.replaceChildren();
    };

    const resetFile = (context) => {
        context.file = emptyFile(context.file.token + 1);
        context.input.value = '';
        if (context.key === 'replace') closeConfirm();
    };

    // Tells the audio kind by its first bytes, as VoiceSampleConverter does: RIFF WAVE, RIFF XWMA or FUZE; null otherwise.
    const audioKind = (buffer) => {
        if (buffer.byteLength < 12) return null;
        const text = String.fromCharCode(...new Uint8Array(buffer, 0, 12));
        if (text.startsWith('FUZE')) return 'fuz';
        if (!text.startsWith('RIFF')) return null;
        if (text.slice(8, 12) === 'WAVE') return 'wav';
        return text.slice(8, 12) === 'XWMA' ? 'xwm' : null;
    };

    const toBase64 = (buffer) => {
        const bytes = new Uint8Array(buffer);
        let binary = '';
        for (let offset = 0; offset < bytes.length; offset += 0x8000) {
            binary += String.fromCharCode.apply(null, bytes.subarray(offset, offset + 0x8000));
        }
        return btoa(binary);
    };

    const hexDigest = async (buffer) => {
        if (!window.isSecureContext || !window.crypto?.subtle) return null;
        const digest = await window.crypto.subtle.digest('SHA-256', buffer);
        return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
    };

    // Reads the chosen file once: checks it is a WAV, .xwm or .fuz file of a sensible size and, where the browser can, hashes it.
    const chooseFile = async (context) => {
        const file = context.input.files?.[0] || null;
        const token = context.file.token + 1;
        context.file = { ...emptyFile(token), name: file?.name || '', bytes: file?.size || 0, reading: Boolean(file) };
        if (context.key === 'replace') closeConfirm();
        clearUploadMessages(context);
        refresh();
        if (!file) return;
        if (file.size > MAX_UPLOAD_BYTES) {
            context.file.reading = false;
            context.file.problem = `This file is ${formatBytes(file.size)}; the limit is ${MAX_UPLOAD_TEXT}.`;
            refresh();
            return;
        }
        try {
            const buffer = await file.arrayBuffer();
            if (token !== context.file.token) return;
            const kind = audioKind(buffer);
            if (kind === null) {
                context.file.problem = 'This is not a WAV, .xwm or .fuz file.';
            } else {
                context.file.kind = kind;
                context.file.buffer = buffer;
                context.file.sha = await hexDigest(buffer).catch(() => null);
            }
        } catch {
            if (token !== context.file.token) return;
            context.file.problem = 'The file could not be read.';
        }
        if (token !== context.file.token) return;
        context.file.reading = false;
        refresh();
    };

    const fileInfoText = (context) => {
        const { file } = context;
        const limit = `One .wav, .xwm or .fuz file, up to ${MAX_UPLOAD_TEXT}.`;
        if (!file.name) return limit;
        if (file.reading) return `Reading ${file.name}…`;
        if (file.problem) return `${file.name}: ${file.problem}`;
        const sha = file.sha ? `file SHA-256 ${file.sha}` : 'the server computes the stored SHA-256';
        return `${file.name}, ${formatBytes(file.bytes)}; ${sha}.`;
    };

    const fileReady = (context) => Boolean(context.file.buffer) && !context.file.reading && !context.file.problem;

    const sameAsStored = () => {
        const sample = selectedSample();
        const { file } = uploads.replace;
        return Boolean(sample && file.kind === 'wav' && file.sha && sample.sha256.toLowerCase() === file.sha);
    };

    const appendCode = (parent, text) => {
        const code = document.createElement('code');
        code.textContent = text;
        parent.append(code);
    };

    // Replacing asks first and names the SHA-256 that will be overwritten.
    const startReplace = () => {
        const sample = selectedSample();
        const { file } = uploads.replace;
        if (!sample || view.replaceUpload.disabled) return;
        const text = view.confirmText;
        text.replaceChildren('Replace the sample of ');
        appendCode(text, sample.voice_id);
        text.append(' (SHA-256 ');
        appendCode(text, sample.sha256 || 'unknown');
        text.append(`) with ${file.name}${file.sha ? ' (SHA-256 ' : ''}`);
        if (file.sha) {
            appendCode(text, file.sha);
            text.append(')');
        }
        text.append('? The current sample is overwritten, and in game this voice speaks from the new one.');
        state.confirming = true;
        view.confirm.hidden = false;
        refresh();
        text.focus();
    };

    const cancelConfirm = () => {
        closeConfirm();
        refresh();
        view.replaceUpload.focus();
    };

    const upload = async (context) => {
        const isNew = context.key === 'new';
        const sample = selectedSample();
        const voiceId = isNew ? newVoiceId().id : sample?.voice_id;
        const buffer = context.file.buffer;
        if (!voiceId || !buffer || state.uploading) return;
        const expected = isNew ? null : (sample.sha256 || null);
        const fileName = context.file.name;
        // The pressed button is hidden or disabled while uploading; focus that rested on it follows the progress line.
        const pressed = [context.button, view.confirmYes].includes(document.activeElement);
        if (!isNew) closeConfirm();
        clearUploadMessages(context);
        // A read begun before the write is never shown; the library is loaded again once the upload settles.
        if (dropLibraryRead()) state.library.deferred = true;
        state.uploading = context.key;
        context.status.textContent = `Uploading ${fileName}…`;
        if (pressed) context.status.focus();
        refresh();
        // A replacement's outcome belongs to the voice it was sent for; the selection cannot change while it runs.
        const stillShown = () => isNew || (state.mode === 'voice' && state.selectedId === voiceId);
        try {
            const body = await readJson(await send('studio/sample', {
                body: { voice_id: voiceId, audio: toBase64(buffer), expected_sha256: expected },
            }));
            const saved = normalizeSample(body.sample ?? body);
            if (!saved || saved.voice_id !== voiceId) throw Object.assign(new Error('The server accepted the file but sent an answer the studio cannot read. Press Refresh Voice Library and check the SHA-256.'), { unreadable: true });
            state.samples = state.samples.filter((candidate) => candidate.voice_id !== saved.voice_id).concat(saved).sort(byVoiceId);
            const message = `Saved ${fileName} as the sample of ${saved.voice_id}. New SHA-256 ${saved.sha256}.`;
            resetFile(context);
            if (isNew) {
                view.newId.value = '';
                // The new voice opens below the grid unless another voice is already open there.
                if (state.mode === 'none') {
                    choose(saved.voice_id);
                } else {
                    renderLibrary();
                }
                context.status.textContent = state.selectedId === saved.voice_id ? message : `${message} Choose it in the Voice Library to play or audition it.`;
                if (focusRests(context.status)) context.status.focus();
            } else if (stillShown()) {
                // A sample playing for this voice is the old one; stop it.
                if (state.play.busy === 'source' || !view.audio.hidden) {
                    stopPlayback();
                    clearPlayMessages();
                }
                renderDetail();
                renderLibrary();
                context.status.textContent = message;
                if (focusRests(context.status)) context.status.focus();
            } else {
                renderLibrary();
                view.libraryStatus.textContent = message;
            }
        } catch (error) {
            let message;
            if (error.unreadable) {
                message = error.message;
            } else if (error.status === 409) {
                message = isNew
                    ? `Voice ${voiceId} already has a sample, so nothing was written. Choose it in the Voice Library to replace it.`
                    : 'The stored sample changed since it was shown, so nothing was written. The library was loaded again: check the SHA-256 and confirm again.';
            } else if (error.status >= 500 || error instanceof TypeError) {
                message = 'The outcome is unknown: the sample may or may not have been written. Press Refresh Voice Library and check the SHA-256 before trying again.';
            } else {
                message = `Nothing was written. ${error.message}`;
            }
            if (stillShown()) uploadError(context, message);
            else view.libraryStatus.textContent = message;
            if (error.status === 409) state.library.deferred = true;
        } finally {
            state.uploading = null;
            refresh();
            if (state.library.deferred) {
                state.library.deferred = false;
                if (view.libraryStatus.textContent === DEFERRED_RELOAD_TEXT) view.libraryStatus.textContent = '';
                loadLibrary();
            }
        }
    };

    // ----- Several New Voices ---------------------------------------------------------------------

    // Each chosen file with the voice ID its name gives, or the reason it is not sent.
    const batchPlan = () => {
        const seen = new Set();
        return state.batch.files.map((file) => {
            const named = normalizeVoiceId(file.name.replace(/\.(wav|fuz|xwm)$/i, ''));
            let problem = named.problem ? 'file name is not a voice ID' : '';
            if (!problem && file.size > MAX_UPLOAD_BYTES) problem = `over ${MAX_UPLOAD_TEXT}`;
            if (!problem && state.samples.some((sample) => sample.voice_id === named.id)) problem = `${named.id} already has a sample`;
            if (!problem && seen.has(named.id)) problem = 'same voice ID as another file';
            if (!problem) seen.add(named.id);
            return { file, id: named.id || '', problem };
        });
    };

    const batchLine = (text, kind) => {
        const item = document.createElement('li');
        item.dataset.result = kind;
        item.textContent = text;
        view.batchResults.append(item);
    };

    const uploadBatch = async () => {
        const plan = batchPlan().filter((entry) => !entry.problem);
        if (!plan.length || state.uploading) return;
        const pressed = document.activeElement === view.batchUpload;
        if (dropLibraryRead()) state.library.deferred = true;
        state.uploading = 'batch';
        state.batch.stop = false;
        view.batchResults.replaceChildren();
        view.batchResults.hidden = false;
        refresh();
        if (pressed) view.batchStatus.focus();
        let saved = 0;
        let refused = 0;
        let unknown = false;
        let index = 0;
        for (const entry of plan) {
            if (state.batch.stop) break;
            index += 1;
            view.batchStatus.textContent = `Uploading ${index} of ${plan.length}: ${entry.file.name}…`;
            try {
                const buffer = await entry.file.arrayBuffer();
                if (audioKind(buffer) === null) {
                    refused += 1;
                    batchLine(`${entry.file.name}: not a WAV, .xwm or .fuz file. Nothing was written.`, 'refused');
                    continue;
                }
                const body = await readJson(await send('studio/sample', {
                    body: { voice_id: entry.id, audio: toBase64(buffer), expected_sha256: null },
                }));
                const stored = normalizeSample(body.sample ?? body);
                if (!stored || stored.voice_id !== entry.id) {
                    unknown = true;
                    batchLine(`${entry.file.name}: the server sent an answer the studio cannot read. Check ${entry.id} in the library.`, 'unknown');
                    break;
                }
                state.samples = state.samples.filter((sample) => sample.voice_id !== stored.voice_id).concat(stored).sort(byVoiceId);
                saved += 1;
                batchLine(`${entry.file.name}: saved as ${stored.voice_id} (SHA-256 ${shortSha(stored.sha256)}…).`, 'saved');
            } catch (error) {
                if (error.status === 409) {
                    refused += 1;
                    batchLine(`${entry.file.name}: ${entry.id} already has a sample. Nothing was written.`, 'refused');
                } else if (!error.status || error.status >= 500) {
                    unknown = true;
                    batchLine(`${entry.file.name}: the outcome is unknown; ${entry.id} may or may not have been written. The remaining files were not sent.`, 'unknown');
                    break;
                } else {
                    refused += 1;
                    batchLine(`${entry.file.name}: nothing was written. ${error.message}`, 'refused');
                }
            }
        }
        const left = plan.length - saved - refused - (unknown ? 1 : 0);
        view.batchStatus.textContent = `Saved ${saved} of ${plan.length}.`
            + (refused ? ` ${refused} refused.` : '')
            + (left > 0 ? ` ${left} not sent.` : '')
            + (unknown ? ' Press Refresh Voice Library before trying again.' : '');
        state.uploading = null;
        state.batch = { files: [], stop: false };
        view.batchFiles.value = '';
        state.library.deferred = false;
        renderLibrary();
        refresh();
        if (focusRests(view.batchStatus, view.batchCancel, view.batchUpload)) view.batchStatus.focus();
        loadLibrary();
    };

    // ----- Detail and controls --------------------------------------------------------------------

    // Enables the controls that fit the current step.
    const refresh = () => {
        const sample = selectedSample();
        const playing = state.play.busy !== null;
        const length = characterCount(view.text.value.trim());
        view.text.readOnly = state.play.busy === 'audition';
        view.textCount.textContent = `${length} / ${MAX_AUDITION_CHARACTERS} characters`;
        view.textCount.classList.toggle('tts-over', length > MAX_AUDITION_CHARACTERS);
        view.playSource.disabled = !sample || playing;
        view.connector.disabled = state.connectors.length === 0 || state.play.busy === 'audition';
        view.audition.disabled = !sample || playing || state.connectors.length === 0 || length < 1 || length > MAX_AUDITION_CHARACTERS;
        view.stop.disabled = !playing && view.audio.hidden;
        view.playerBlock.hidden = state.mode !== 'voice';

        // A new voice ID is shown in the form the server stores it, or with the reason it is refused.
        const typedId = view.newId.value.trim() !== '';
        const newId = newVoiceId();
        const taken = Boolean(newId.id) && state.samples.some((candidate) => candidate.voice_id === newId.id);
        let idHelp = '';
        if (typedId) {
            if (newId.problem) idHelp = newId.problem;
            else if (taken) idHelp = `Voice ${newId.id} already has a sample. Choose it in the Voice Library to replace it.`;
            else idHelp = `Will be saved as ${newId.id}.`;
        }
        view.newIdHelp.textContent = idHelp;
        view.newIdHelp.classList.toggle('tts-over', typedId && (Boolean(newId.problem) || taken));
        view.newId.readOnly = state.uploading === 'new';
        view.newUpload.disabled = Boolean(state.uploading) || !fileReady(uploads.new) || !newId.id || taken;

        for (const context of Object.values(uploads)) {
            context.input.disabled = Boolean(state.uploading);
            context.info.textContent = fileInfoText(context);
        }
        view.replaceUpload.disabled = Boolean(state.uploading) || state.confirming || !fileReady(uploads.replace) || sameAsStored();
        view.confirmYes.disabled = Boolean(state.uploading);
        view.confirmNo.disabled = Boolean(state.uploading);
        if (sameAsStored()) view.replaceFileInfo.textContent += ' It is the same as the stored sample, so there is nothing to replace.';

        const running = state.uploading === 'batch';
        view.batchFiles.disabled = Boolean(state.uploading);
        view.batchCancel.hidden = !running;
        view.batchCancel.disabled = state.batch.stop;
        if (!running) {
            const plan = batchPlan();
            const ready = plan.filter((entry) => !entry.problem).length;
            view.batchUpload.disabled = Boolean(state.uploading) || !state.loaded || ready === 0;
            view.batchUpload.textContent = ready ? `Upload ${ready} New Voice${ready === 1 ? '' : 's'}` : 'Upload New Voices';
            const skipped = plan.filter((entry) => entry.problem);
            view.batchInfo.textContent = plan.length === 0 ? `One file per new voice, each up to ${MAX_UPLOAD_TEXT}.`
                : `${plan.length} file${plan.length === 1 ? '' : 's'}: ${ready} new voice${ready === 1 ? '' : 's'}`
                    + (skipped.length ? `; skipped ${skipped.map((entry) => `${entry.file.name} (${entry.problem})`).join(', ')}.` : '.');
        } else {
            view.batchUpload.disabled = true;
        }
    };

    const renderDetail = () => {
        const sample = selectedSample();
        view.empty.hidden = Boolean(sample);
        view.detailGrid.hidden = !sample;
        view.detailHeading.textContent = sample ? sample.voice_id : 'No voice chosen';
        if (view.voiceId.textContent !== (sample?.voice_id ?? '')) view.copyStatus.textContent = '';
        if (sample) {
            view.voiceId.textContent = sample.voice_id;
            view.sha.textContent = sample.sha256 || 'Unknown';
            view.bytes.textContent = formatBytes(sample.bytes);
            view.source.textContent = sample.source_path || '';
            view.source.hidden = !sample.source_path;
            view.sourceTerm.hidden = !sample.source_path;
        }
        // The shown voice is what a reload or a return reopens; nothing is cleared while a reopen still waits.
        if (state.reopen === null) {
            showInAddress(sample ? sample.voice_id : null);
            remember({ voice: sample ? sample.voice_id : null });
        }
        refresh();
    };

    // Whether a chosen file may be dropped: true when none is chosen, or when the user agrees to discard it.
    const fileChosen = (context) => context.file.name !== '' && !context.file.problem;
    const mayDropReplacement = () => !fileChosen(uploads.replace) || window.confirm(`Discard ${uploads.replace.file.name}? It has not been uploaded.`);

    // Switches to another voice (or none); its audio, pending audition and chosen replacement file are dropped.
    const choose = (voiceId) => {
        const mode = voiceId === null ? 'none' : 'voice';
        if (state.mode === mode && state.selectedId === voiceId) return;
        const droppedAudition = state.play.busy === 'audition';
        stopPlayback();
        clearPlayMessages();
        if (!state.uploading) {
            resetFile(uploads.replace);
            clearUploadMessages(uploads.replace);
        }
        state.mode = mode;
        state.selectedId = voiceId;
        // The dropped audition's answer is never played, but its line may already have reached the provider.
        if (droppedAudition) {
            const note = 'The audition of the earlier voice was stopped. The provider may still have received the line.';
            if (mode === 'voice') view.playStatus.textContent = note;
            else view.libraryStatus.textContent = `${view.libraryStatus.textContent} ${note}`.trim();
        }
        renderDetail();
        renderLibrary();
    };

    // Opens a voice from the grid, unless an upload runs or the user keeps a chosen replacement file.
    const openVoice = (voiceId) => {
        if (state.uploading) {
            view.libraryStatus.textContent = 'Wait for the upload to finish before choosing another voice.';
            return false;
        }
        if (state.mode === 'voice' && state.selectedId === voiceId) return true;
        if (!mayDropReplacement()) return false;
        view.libraryStatus.textContent = '';
        choose(voiceId);
        return true;
    };

    // ----- Events ---------------------------------------------------------------------------------

    view.voices.addEventListener('click', (event) => {
        const play = event.target.closest('button[data-play-voice]');
        const tile = event.target.closest('.voice-status-item');
        if (!tile) return;
        const voiceId = tile.dataset.voiceId;
        // The tile's test button opens its voice and auditions it with the chosen connector, like the original
        // page's Test voice; Play sample in the voice's panel still plays the stored game recording.
        if (play) {
            if (!openVoice(voiceId)) return;
            revealIn(main, view.detail);
            if (!view.audition.disabled) audition();
            return;
        }
        // The tile keeps focus when the user keeps the chosen file.
        if (!openVoice(voiceId)) return;
        // A pointer choice brings the voice's controls into view; keyboard focus stays on the tile.
        if (event.detail > 0) revealIn(main, view.detail);
    });

    // Tiles in the grid's first row; the arrow keys move by one tile left and right and by a row up and down.
    const columnCount = (buttons) => {
        const top = buttons[0]?.getBoundingClientRect().top;
        const count = buttons.findIndex((button) => button.getBoundingClientRect().top > top + 1);
        return count > 0 ? count : Math.max(1, buttons.length);
    };

    // Arrow keys, Home and End move through the grid; Enter or Space opens the voice.
    view.voices.addEventListener('keydown', (event) => {
        const buttons = voiceButtons();
        const index = buttons.indexOf(document.activeElement);
        if (index < 0) return;
        const columns = event.key === 'ArrowDown' || event.key === 'ArrowUp' ? columnCount(buttons) : 1;
        const targets = { ArrowRight: index + 1, ArrowLeft: index - 1, ArrowDown: index + columns, ArrowUp: index - columns, Home: 0, End: buttons.length - 1 };
        if (!(event.key in targets)) return;
        event.preventDefault();
        const next = buttons[Math.max(0, Math.min(buttons.length - 1, targets[event.key]))];
        buttons.forEach((button) => { button.tabIndex = button === next ? 0 : -1; });
        next.focus();
        revealIn(view.voices, next.closest('li'));
    });

    view.filter.addEventListener('input', renderLibrary);
    view.filter.addEventListener('keydown', (event) => {
        if (event.key !== 'ArrowDown') return;
        const first = voiceButtons()[0];
        if (!first) return;
        event.preventDefault();
        voiceButtons().forEach((button) => { button.tabIndex = button === first ? 0 : -1; });
        first.focus();
    });

    view.reload.addEventListener('click', () => {
        view.libraryStatus.textContent = '';
        closeConfirm();
        refresh();
        loadLibrary();
    });
    view.newId.addEventListener('input', refresh);
    view.newForm.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!view.newUpload.disabled) upload(uploads.new);
    });
    view.replaceForm.addEventListener('submit', (event) => {
        event.preventDefault();
        startReplace();
    });
    view.playSource.addEventListener('click', playSource);
    view.audition.addEventListener('click', audition);
    view.text.addEventListener('input', refresh);
    view.text.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !view.audition.disabled) {
            event.preventDefault();
            audition();
        }
    });
    view.connector.addEventListener('change', () => {
        state.connectorId = view.connector.value;
        remember({ connector: state.connectorId });
        describeConnector();
    });
    view.stop.addEventListener('click', () => {
        const wasAudition = state.play.busy === 'audition';
        const origin = state.play.kind === 'audition' ? view.audition : view.playSource;
        stopPlayback();
        clearPlayMessages();
        view.playStatus.textContent = wasAudition ? 'Stopped. The provider may still have received the line.' : 'Stopped.';
        refresh();
        // Stop is disabled now; focus returns to the button that started the audio, or to the voice's heading.
        if (origin.disabled) view.detailHeading.focus();
        else origin.focus();
    });
    view.audio.addEventListener('ended', () => refresh());
    // Audio the browser cannot decode is removed and reported; only the audio shown now counts.
    view.audio.addEventListener('error', () => {
        if (!state.play.url) return;
        const focus = focusRests(view.stop, view.audio);
        stopPlayback();
        refresh();
        playError('The browser could not play this audio. Try again, or check the sample or the connector.', focus);
    });
    for (const context of Object.values(uploads)) context.input.addEventListener('change', () => chooseFile(context));
    let batchSelection = 0;
    view.batchFiles.addEventListener('change', async () => {
        const token = ++batchSelection;
        const chosen = Array.from(view.batchFiles.files || []);
        if (!chosen.some(file => /\.zip$/i.test(file.name))) {
            state.batch.files = chosen;
            view.batchStatus.textContent = '';
            view.batchResults.replaceChildren();
            view.batchResults.hidden = true;
            refresh();
            return;
        }
        state.batch.files = [];
        view.batchStatus.textContent = 'Reading ZIP…';
        view.batchResults.replaceChildren();
        view.batchResults.hidden = true;
        refresh();
        try {
            const files = [];
            let total = 0;
            for (const file of chosen) {
                const decoded = /\.zip$/i.test(file.name) ? await window.ChimStudioArchive(file) : [file];
                if (token !== batchSelection) return;
                total += decoded.reduce((size,sample) => size + sample.size,0);
                if (total > 32 * 1024 * 1024 || files.length + decoded.length > 100) {
                    throw new Error('Choose at most 100 voices and 32 MiB of audio per batch.');
                }
                files.push(...decoded);
            }
            state.batch.files = files;
            view.batchStatus.textContent = '';
        } catch (error) {
            if (token !== batchSelection) return;
            view.batchFiles.value = '';
            view.batchStatus.textContent = error.message || 'This ZIP could not be read.';
        }
        refresh();
    });
    view.batchForm.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!view.batchUpload.disabled) uploadBatch();
    });
    view.batchCancel.addEventListener('click', () => {
        state.batch.stop = true;
        view.batchStatus.textContent = `${view.batchStatus.textContent} Stopping after this file.`;
        refresh();
    });
    // The donor copies a voice name from its tile; here the open voice's ID is copied from its panel.
    view.copyId.addEventListener('click', async () => {
        const sample = selectedSample();
        if (!sample) return;
        try {
            await navigator.clipboard.writeText(sample.voice_id);
            view.copyStatus.textContent = `Copied ${sample.voice_id}.`;
        } catch {
            const range = document.createRange();
            range.selectNodeContents(view.voiceId);
            window.getSelection()?.removeAllRanges();
            window.getSelection()?.addRange(range);
            view.copyStatus.textContent = 'The browser did not allow copying. The voice ID is selected; press Ctrl+C.';
        }
    });
    view.confirmYes.addEventListener('click', () => upload(uploads.replace));
    view.confirmNo.addEventListener('click', cancelConfirm);
    view.confirm.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !state.uploading) {
            event.preventDefault();
            cancelConfirm();
        }
    });

    // A chosen file not yet uploaded, or an upload whose outcome is not known yet, is not left without asking.
    window.addEventListener('beforeunload', (event) => {
        if (state.uploading || Object.values(uploads).some(fileChosen) || state.batch.files.length) event.preventDefault();
    });

    // Leaving the page stops audio and requests, and frees the audio's memory.
    window.addEventListener('pagehide', () => {
        state.library.controller?.abort();
        stopPlayback();
    });

    view.text.value = SAMPLE_LINE;
    renderDetail();
    loadLibrary();
})();
