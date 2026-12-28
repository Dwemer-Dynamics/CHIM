/** Presents CHIM profiles and global settings through the existing guarded edit API. */

// Shared dialog frame (page-shell.css): the title and a × in one head band, the action row as the footer.
// The × does what the dialog's Cancel button does, or what Escape does when it has none.
function chimFrameDialog(dialog, {foot = null, cancel = null} = {}) {
    const title = dialog.querySelector('h2, h3');
    if (title && !title.parentElement.classList.contains('chim-dialog-head')) {
        const head = document.createElement('div');
        head.className = 'chim-dialog-head';
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'chim-dialog-close';
        close.setAttribute('aria-label', 'Close');
        close.textContent = '×';
        close.addEventListener('click', () => {
            if (cancel) { cancel.click(); return; }
            if (dialog.dispatchEvent(new Event('cancel', {cancelable: true}))) dialog.close();
        });
        title.replaceWith(head);
        head.append(title, close);
    }
    if (foot) foot.classList.add('chim-dialog-foot');
}

/**
 * The original Profiles page's "Profile Preset" row over native presets of saved profile settings.
 *
 * Labels and actions follow the original: Apply, Save as new…, Overwrite…, Export and Import.
 * Presets hold native profile settings only, each as a value or as inheritance; they never
 * touch the profile's name, prompt or connectors. Every write sends the override
 * revisions this page read, so a profile or preset changed elsewhere is refused unchanged.
 */
window.ChimProfilePresets = (() => {
    'use strict';
    const NOTICE_KEY = 'chimProfilePresetNotice';
    const MAX_IMPORT_BYTES = 256 * 1024;
    const PATH = '/profile-settings-preset';

    // Mounts the row into its placeholder; the returned dispose closes any open dialog.
    function bind(root, {api, uiBase, profile, entries, isCurrent, blocked, unsavedSettings, unsavedEdits = () => null, writing = () => {}, onUnknownApply = () => {}, onApplied = () => {}, reload}) {
        if (!root || !profile) return () => {};
        const profileName = (typeof profile.label === 'string' && profile.label.trim()) || 'Unnamed profile';
        root.className = 'profile-preset-row';
        root.innerHTML = '<label class="profile-preset-label" for="profile_preset_select">Profile Preset</label>'
            + '<select id="profile_preset_select" class="profile-preset-select" aria-describedby="profile_preset_status"><option value="">Loading presets…</option></select>'
            + '<button type="button" class="btn-save profile-preset-apply" data-preset-apply disabled>Apply</button>'
            + '<div class="profile-preset-actions">'
            + '<button type="button" class="btn-secondary profile-preset-btn" data-preset-save-new>Save as new…</button>'
            + '<button type="button" class="btn-secondary profile-preset-btn" data-preset-overwrite disabled>Overwrite…</button>'
            + '<button type="button" class="btn-secondary profile-preset-btn" data-preset-export aria-label="Export preset" disabled>Export</button>'
            + '<button type="button" class="btn-secondary profile-preset-btn" data-preset-import aria-label="Import preset">Import</button></div>'
            + '<input type="file" class="profile-preset-file" accept="application/json,.json" tabindex="-1" aria-hidden="true" hidden>'
            + '<span id="profile_preset_status" class="profile-preset-status" role="status" aria-live="polite"></span>';
        const select = root.querySelector('select'), status = root.querySelector('[role=status]'), file = root.querySelector('input[type=file]');
        const applyButton = root.querySelector('[data-preset-apply]'), saveNewButton = root.querySelector('[data-preset-save-new]');
        const overwriteButton = root.querySelector('[data-preset-overwrite]'), exportButton = root.querySelector('[data-preset-export]');
        const importButton = root.querySelector('[data-preset-import]');
        let presets = [], loading = true, pending = false, unknown = false, applied = false, disposed = false, dialog = null;

        const setStatus = (message, tone) => {
            status.textContent = message || '';
            status.classList.toggle('is-error', tone === 'error');
            status.classList.toggle('is-success', tone === 'success');
        };
        const selected = () => presets.find((preset) => String(preset.id) === select.value) || null;
        const current = () => !disposed && isCurrent();
        // Native presets are all saved by users, so a selection may be overwritten and exported.
        const sync = () => {
            const chosen = selected(), locked = loading || pending || unknown || applied;
            select.disabled = locked;
            applyButton.disabled = locked || !chosen;
            saveNewButton.disabled = locked;
            overwriteButton.disabled = locked || !chosen;
            exportButton.disabled = locked || !chosen;
            // Import reloads the list, so it waits for the first list load to finish.
            importButton.disabled = locked;
            root.setAttribute('aria-busy', String(loading || pending));
        };
        const render = (selectId) => {
            select.replaceChildren(new Option('Choose preset…', ''));
            for (const preset of presets) {
                const option = new Option(preset.name, String(preset.id));
                option.dataset.presetDescription = preset.description || '';
                select.append(option);
            }
            select.value = selectId != null && presets.some((preset) => preset.id === selectId) ? String(selectId) : '';
            sync();
        };
        const validItem = (item) => item && Number.isSafeInteger(item.id) && item.id > 0 && typeof item.name === 'string'
            && item.name.trim() !== '' && Number.isSafeInteger(item.revision) && item.revision > 0;
        const load = async (selectId = null) => {
            const result = await api(PATH);
            if (!current()) return false;
            if (!Array.isArray(result?.items) || !result.items.every(validItem)) throw new Error('The server returned an invalid preset list.');
            presets = result.items;
            render(selectId);
            return true;
        };
        // The editor's current override revisions; the server refuses them if the saved profile moved on.
        // Presets never hold the named-profile diary opt-ins, so the server compares every other revision only.
        const expected = () => Object.fromEntries(entries.filter((entry) => entry.key !== 'diary.latest_context.enabled' && entry.key !== 'diary.physical.enabled')
            .map((entry) => [entry.key, entry.override.revision]));
        // An unknown answer may have written; block further preset writes until the page is reloaded.
        const failed = (error, prefix) => {
            const uncertain = !error.status || error.status >= 500;
            if (uncertain) unknown = true;
            const message = uncertain
                ? prefix + ': outcome unknown. Reload the profile to check before using presets again.'
                : prefix + ': ' + (error.message || 'Unknown error');
            setStatus(message, 'error');
            return message;
        };
        const refusedByEditor = () => {
            if (blocked()) return 'Wait for the current save to finish, or reload if a save outcome is unknown.';
            return '';
        };

        // One modal at a time; Escape and Cancel are refused while its request runs.
        const openDialog = (html, trigger) => {
            const element = document.createElement('dialog');
            element.className = 'chim-settings transfer-dialog profile-preset-dialog';
            element.innerHTML = html;
            let busy = false;
            const close = (restore = true) => {
                if (busy || !element.isConnected) return;
                element.close();
                element.remove();
                dialog = null;
                if (restore && current()) trigger.focus();
            };
            element.addEventListener('cancel', (event) => { event.preventDefault(); close(); });
            element.querySelector('[data-cancel]').addEventListener('click', () => close());
            chimFrameDialog(element, {foot: element.querySelector('.transfer-actions'), cancel: element.querySelector('[data-cancel]')});
            (root.closest('.chim-settings') || document.body).append(element);
            dialog = {element, close, setBusy: (state) => { busy = state; }};
            element.showModal();
            return dialog;
        };
        // Apply reloads the profile; describe every draft that reload would discard.
        const sameEdits = (a, b) => (a?.fingerprint ?? null) === (b?.fingerprint ?? null);
        const editsWarning = (edits) => edits
            ? ' This profile has ' + edits.count + ' unsaved ' + (edits.count === 1 ? 'edit' : 'edits') + ' (' + edits.areas.join(', ') + ') that will be discarded.'
            : ' This profile has no unsaved edits.';

        const confirmAction = ({title, description, confirmLabel, trigger, run}) => {
            if (dialog || pending || unknown || applied) return;
            const opened = openDialog('<h2 id="profile_preset_modal_title"></h2><p id="profile_preset_modal_desc"></p><p data-message role="alert"></p>'
                + '<div class="transfer-actions"><button type="button" data-cancel>Cancel</button><button type="button" class="btn-save" data-confirm></button></div>', trigger);
            const {element} = opened;
            element.setAttribute('aria-labelledby', 'profile_preset_modal_title');
            element.setAttribute('aria-describedby', 'profile_preset_modal_desc');
            element.querySelector('h2').textContent = title;
            // A question title stays sentence case.
            element.querySelector('h2').classList.toggle('chim-keep-case', title.endsWith('?'));
            element.querySelector('#profile_preset_modal_desc').textContent = description;
            const confirm = element.querySelector('[data-confirm]'), cancel = element.querySelector('[data-cancel]');
            confirm.textContent = confirmLabel;
            cancel.focus();
            confirm.addEventListener('click', async () => {
                const refusal = refusedByEditor();
                if (refusal) { element.querySelector('[data-message]').textContent = refusal; return; }
                opened.setBusy(true);
                confirm.disabled = cancel.disabled = true;
                const keepOpen = await run(element);
                opened.setBusy(false);
                if (keepOpen) { confirm.disabled = unknown || applied; cancel.disabled = false; cancel.focus(); }
                else opened.close();
            });
        };

        select.addEventListener('change', () => { sync(); setStatus(selected()?.description || ''); });

        applyButton.addEventListener('click', () => {
            const preset = selected();
            if (!preset) return;
            // The discard the user acknowledges; confirmation and dispatch both recheck it.
            let acknowledged = unsavedEdits();
            confirmAction({
                title: 'Apply "' + preset.name + '" to "' + profileName + '"?',
                description: 'This saves immediately and reloads "' + profileName + '".'
                    + ' Only the settings stored in the preset change; the saved name, prompt and connectors are kept.'
                    + editsWarning(acknowledged),
                confirmLabel: acknowledged ? 'Discard edits and apply' : 'Apply preset',
                trigger: applyButton,
                run: async (element) => {
                    const message = element.querySelector('[data-message]');
                    const edits = unsavedEdits();
                    if (!sameEdits(edits, acknowledged)) {
                        acknowledged = edits;
                        element.querySelector('#profile_preset_modal_desc').textContent = 'Your unsaved edits changed while this dialog was open.'
                            + editsWarning(edits) + ' Confirm again to apply, or Cancel to keep editing.';
                        element.querySelector('[data-confirm]').textContent = edits ? 'Discard edits and apply' : 'Apply preset';
                        message.textContent = 'Nothing was applied.';
                        return true;
                    }
                    pending = true; sync(); applyButton.textContent = 'Applying...';
                    setStatus('Applying "' + preset.name + '"...');
                    writing(true);
                    let wrote = false;
                    try {
                        let result;
                        try {
                            result = await api(PATH + '/' + preset.id + '/apply', {profile_id: profile.id, expected: expected(), expected_revision: preset.revision}, 'POST');
                        } finally { writing(false); }
                        if (!current()) return false;
                        if (result?.preset_id !== preset.id || result.profile_id !== profile.id || typeof result.changed !== 'boolean') {
                            throw new Error('The apply answer is incomplete.');
                        }
                        wrote = true;
                        if (result.changed) onApplied();
                        const kept = Array.isArray(result.kept) && result.kept.length ? ' ' + result.kept.length + ' newer settings not in the preset were kept.' : '';
                        const notice = (result.changed ? 'Applied preset "' : 'Preset already matched: "') + (result.preset_name || preset.name)
                            + '" to "' + (result.profile_name || profileName) + '".' + kept;
                        pending = false;
                        applyButton.textContent = 'Apply';
                        // The saved profile moved on, so this editor's revisions are stale either way.
                        applied = true;
                        if (!sameEdits(unsavedEdits(), acknowledged)) {
                            sync();
                            setStatus(notice + ' Unsaved edits made during the apply were kept and the page was not reloaded.'
                                + ' Copy them, then reload this profile to see the preset.', 'error');
                            return false;
                        }
                        try { window.sessionStorage.setItem(NOTICE_KEY, JSON.stringify({profile: profile.id, notice})); } catch { /* The page still reloads. */ }
                        sync();
                        setStatus(notice, 'success');
                        // Reload this profile with the editor's URL state: categories and list page.
                        const destination = new URL(window.location.href);
                        for (const [name, value] of Object.entries({tab: 'profiles', profile: String(profile.id)})) destination.searchParams.set(name, value);
                        destination.searchParams.delete('scope');
                        reload(destination.href);
                        return false;
                    } catch (error) {
                        if (!current() || wrote) return false;
                        pending = false; applyButton.textContent = 'Apply'; sync();
                        message.textContent = failed(error, 'Could not apply preset');
                        if (unknown) onUnknownApply();
                        return true;
                    }
                },
            });
        });

        overwriteButton.addEventListener('click', () => {
            const preset = selected();
            if (!preset) return;
            const unsaved = unsavedSettings();
            confirmAction({
                title: 'Overwrite "' + preset.name + '"?',
                description: 'The preset will be replaced with the current settings for "' + profileName + '".'
                    + ' Presets use saved settings' + (unsaved ? '; save or discard your unsaved setting edits first.' : '.'),
                confirmLabel: 'Overwrite Preset',
                trigger: overwriteButton,
                run: async (element) => {
                    if (unsavedSettings()) { element.querySelector('[data-message]').textContent = 'Save or discard unsaved setting edits first. Presets use saved settings.'; return true; }
                    pending = true; sync(); setStatus('Saving "' + preset.name + '"...');
                    try {
                        const result = await api(PATH + '/' + preset.id, {profile_id: profile.id, expected: expected(), expected_revision: preset.revision}, 'PUT');
                        if (!current()) return false;
                        if (!validItem(result?.preset) || result.preset.id !== preset.id) throw new Error('The overwrite answer is incomplete.');
                        Object.assign(preset, result.preset);
                        pending = false;
                        await load(preset.id).catch(() => render(preset.id));
                        setStatus('Updated preset "' + result.preset.name + '".', 'success');
                        return false;
                    } catch (error) {
                        if (!current()) return false;
                        pending = false; sync();
                        element.querySelector('[data-message]').textContent = failed(error, 'Could not overwrite preset');
                        return true;
                    }
                },
            });
        });

        saveNewButton.addEventListener('click', () => {
            if (dialog || pending || unknown || applied) return;
            const opened = openDialog('<h2 id="profile_preset_name_title">Save as new preset</h2><p id="profile_preset_name_desc"></p>'
                + '<label for="profile_preset_name_input">Preset name<input type="text" id="profile_preset_name_input" maxlength="60" autocomplete="off" spellcheck="false" aria-describedby="profile_preset_name_message"></label>'
                + '<p id="profile_preset_name_message" class="profile-preset-modal-message" role="status" aria-live="polite"></p>'
                + '<div class="transfer-actions"><button type="button" data-cancel>Cancel</button><button type="button" class="btn-save" data-save>Save preset</button></div>', saveNewButton);
            const {element} = opened;
            element.setAttribute('aria-labelledby', 'profile_preset_name_title');
            element.setAttribute('aria-describedby', 'profile_preset_name_desc');
            element.querySelector('#profile_preset_name_desc').textContent = 'Saves the current settings for "' + profileName + '" as a preset.'
                + ' Presets use saved settings; the name, prompt and connectors are not included.';
            const input = element.querySelector('input'), message = element.querySelector('[role=status]');
            const save = element.querySelector('[data-save]'), cancel = element.querySelector('[data-cancel]');
            const setMessage = (text, tone) => { message.textContent = text; message.classList.toggle('is-error', tone === 'error'); };
            input.value = profileName.slice(0, 60);
            input.focus();
            input.select();
            const submit = async () => {
                if (pending) return;
                const name = input.value.trim();
                if (name === '') { setMessage('Enter a preset name.', 'error'); input.focus(); return; }
                const refusal = refusedByEditor() || (unsavedSettings() ? 'Save or discard unsaved setting edits first. Presets use saved settings.' : '');
                if (refusal) { setMessage(refusal, 'error'); return; }
                opened.setBusy(true); pending = true; sync();
                input.disabled = save.disabled = cancel.disabled = true;
                save.textContent = 'Saving...';
                setMessage('Saving...');
                try {
                    const result = await api(PATH, {name, profile_id: profile.id, expected: expected()}, 'POST');
                    if (!current()) return;
                    if (!validItem(result?.preset)) throw new Error('The save answer is incomplete.');
                    pending = false;
                    // Re-enable the row first: focus cannot return to a disabled trigger.
                    sync();
                    opened.setBusy(false);
                    opened.close(false);
                    saveNewButton.focus();
                    await load(result.preset.id).catch(() => { presets.push(result.preset); render(result.preset.id); });
                    setStatus('Saved preset "' + result.preset.name + '".', 'success');
                } catch (error) {
                    if (!current()) return;
                    pending = false; sync();
                    opened.setBusy(false);
                    const uncertain = !error.status || error.status >= 500;
                    setMessage(uncertain ? failed(error, 'Could not save preset') : (error.message || 'Could not save preset.'), 'error');
                    input.disabled = cancel.disabled = false;
                    save.disabled = unknown;
                    save.textContent = 'Save preset';
                    input.focus();
                }
            };
            save.addEventListener('click', submit);
            input.addEventListener('keydown', (event) => { if (event.key === 'Enter') { event.preventDefault(); submit(); } });
        });

        exportButton.addEventListener('click', async () => {
            const preset = selected();
            if (!preset || pending || unknown || applied) return;
            pending = true; sync(); setStatus('Exporting "' + preset.name + '"...');
            try {
                const result = await api(PATH + '/' + preset.id + '/export');
                if (!current()) return;
                if (result?.document?.format !== 'chim-profile-settings-preset' || typeof result.filename !== 'string') throw new Error('Export was empty');
                const url = URL.createObjectURL(new Blob([JSON.stringify(result.document, null, 2)], {type: 'application/json'}));
                const link = document.createElement('a');
                link.href = url;
                link.download = result.filename.replace(/[^A-Za-z0-9_.-]+/g, '_') || 'profile_preset.json';
                document.body.append(link);
                link.click();
                link.remove();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
                setStatus('Exported "' + preset.name + '".', 'success');
            } catch (error) {
                // Export only reads, so a failure never blocks later writes.
                if (current()) setStatus('Could not export preset: ' + (error.message || 'Unknown error'), 'error');
            } finally {
                if (current()) { pending = false; sync(); exportButton.focus(); }
            }
        });

        importButton.addEventListener('click', () => {
            if (loading || pending || unknown || applied) return;
            file.value = '';
            file.click();
        });
        file.addEventListener('change', () => {
            const chosen = file.files?.[0];
            if (!chosen) return;
            if (chosen.size > MAX_IMPORT_BYTES) {
                file.value = '';
                setStatus('That file is too large. Preset files must be under 256 KB.', 'error');
                importButton.focus();
                return;
            }
            const reader = new FileReader();
            reader.onerror = () => { file.value = ''; setStatus('Could not read that file.', 'error'); importButton.focus(); };
            reader.onload = async () => {
                file.value = '';
                let document_ = null;
                try { document_ = JSON.parse(String(reader.result || '')); } catch { document_ = null; }
                if (!document_ || typeof document_ !== 'object' || Array.isArray(document_)) {
                    setStatus('That file is not a valid preset export.', 'error');
                    importButton.focus();
                    return;
                }
                if (loading || pending || unknown || applied || !current()) return;
                pending = true; sync(); setStatus('Importing preset...');
                try {
                    const result = await api(PATH + '/import', {document: document_}, 'POST');
                    if (!current()) return;
                    if (!validItem(result?.preset)) throw new Error('The import answer is incomplete.');
                    pending = false;
                    await load(result.preset.id).catch(() => { presets.push(result.preset); render(result.preset.id); });
                    setStatus('Imported preset "' + result.preset.name + '". Select it and choose Apply to use it.', 'success');
                } catch (error) {
                    if (current()) { pending = false; failed(error, 'Could not import preset'); }
                } finally {
                    if (current()) { pending = false; sync(); importButton.focus(); }
                }
            };
            reader.readAsText(chosen);
        });

        // A notice from an apply that reloaded this profile.
        try {
            const stored = JSON.parse(window.sessionStorage.getItem(NOTICE_KEY) || 'null');
            if (stored && stored.profile === profile.id && typeof stored.notice === 'string') {
                window.sessionStorage.removeItem(NOTICE_KEY);
                setStatus(stored.notice, 'success');
            }
        } catch { /* Session storage is optional. */ }

        sync();
        load().then(() => { loading = false; sync(); }).catch((error) => {
            if (!current()) return;
            loading = false;
            presets = [];
            render(null);
            select.disabled = applyButton.disabled = overwriteButton.disabled = exportButton.disabled = saveNewButton.disabled = true;
            setStatus('Presets could not be loaded: ' + (error.message || 'Unknown error') + ' Reload to try again.', 'error');
        });

        return () => { disposed = true; if (dialog) { dialog.setBusy(false); dialog.close(false); } };
    }
    return {bind};
})();

window.ChimSettings = (() => {
    'use strict';
    // Connector and profile record IDs stay in values, links and keys only: a record reads as its label, an unnamed
    // connector by its model or driver, an unnamed profile as such.
    const cleanText = (value) => typeof value === 'string' ? value.trim() : '';
    const connectorTitle = (item) => cleanText(item?.label) || (cleanText(item?.model) || cleanText(item?.driver)
        ? 'Unnamed · ' + (cleanText(item?.model) || cleanText(item?.driver)) : 'Unnamed connector');
    // An option names the record, then its model once (an unnamed record already reads as its model).
    const connectorOption = (item) => connectorTitle(item) + (cleanText(item?.label) && cleanText(item?.model) ? ' · ' + cleanText(item.model) : '');
    const profileTitle = (item) => cleanText(item?.label) || 'Unnamed profile';
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    // Verify the saved owner and submitted fields before adopting a write acknowledgment.
    const verifyProfile = (item, id, fields = {}) => {
        if (!Number.isSafeInteger(item?.id) || item.id <= 0 || item.id > 2147483647 || item.id !== id
            || Object.entries(fields).some(([key,value]) => !Object.hasOwn(item,key) || item[key] !== value)) {
            throw new Error('Invalid profile response. Reload Profiles to check the saved outcome.');
        }
    };
    // Tab keys stay as they were so saved links, bookmarks and other pages' links keep working; only the labels changed.
    // Voice, Memory and Lore were merged into Conversations, Context & Memory and World & Lore; ui/public/index.php
    // redirects their old links and `placement` below still names them, mapped by mergedCategories.
    const categories = {'global-connectors':'Models','prompt-rechat':'Conversations','context-knowledge':'Context & Memory','world':'World & Lore'};
    const mergedCategories = {'voice':'prompt-rechat','ai-memory':'context-knowledge','lore':'world'};
    // The Global page also has Common first: the starred settings, which profiles do not have.
    const globalCategories = {'common':'Common',...categories};
    // Where each setting is shown: [Settings tab, group card]. Which model does a job lives in Models; whether a feature runs,
    // and how often, lives with that feature. Player voice defaults belong to the Player page only. Keys added later and not
    // listed here still appear, in an "Other settings" card of the tab their first key segment suggests.
    const placement = {
        'player.auto_chat':['player','Global voice defaults'],
        'player.respeech':['player','Global voice defaults'],
        'player.respeech_stage_directions':['prompt-rechat','Your speech'],
        'player.input_asterisks':['prompt-rechat','Your speech'],
        'player.tts':['player','Global voice defaults'],
        'player.tts_connector_id':['player','Global voice defaults'],
        'player.voice_id':['player','Global voice defaults'],
        'player.tts_filter_preset':['player','Global voice defaults'],
        'player.menu_voice':['player','Global voice defaults'],
        'player.menu_voice_mode':['player','Global voice defaults'],
        'player.menu_voice_wait':['player','Global voice defaults'],
        'player.menu_voice_skip_goodbye':['player','Global voice defaults'],
        'player.menu_voice_cold_wait_ms':['player','Global voice defaults'],
        'dialogue.reply_language':['prompt-rechat','How NPCs reply'],
        'dialogue.reply_language_from_voice':['prompt-rechat','How NPCs reply'],
        'dialogue.roleplay_guidance':['context-knowledge','Reply instructions'],
        'dialogue.private_thoughts.enabled':['prompt-rechat','How NPCs reply'],
        'profiles.follower_profile_id':['prompt-rechat','How NPCs reply'],
        'dialogue.compact_prompt_info':['context-knowledge','Reply instructions'],
        'dialogue.emotions':['context-knowledge','Reply instructions'],
        'dialogue.inline_narration.mode':['prompt-rechat','Inline narration'],
        'dialogue.inline_narration.strip_npc_marks':['prompt-rechat','Inline narration'],
        'dialogue.inline_narration.preserve_in_context':['context-knowledge','Conversation history'],
        'conversations.enabled':['prompt-rechat','NPC conversations'],
        'conversations.max_turns':['prompt-rechat','NPC conversations'],
        'conversations.background':['prompt-rechat','NPC conversations'],
        'conversations.delay':['prompt-rechat','NPC conversations'],
        'conversations.volume':['prompt-rechat','NPC conversations'],
        'conversations.next_speaker':['prompt-rechat','NPC conversations'],
        'conversations.interrupt':['prompt-rechat','NPC conversations'],
        'conversations.overlap_enabled':['prompt-rechat','NPC conversations'],
        'conversations.group_size':['prompt-rechat','NPC conversations'],
        'conversations.members':['prompt-rechat','NPC conversations'],
        'conversations.orders':['prompt-rechat','NPC conversations'],
        'conversations.gap':['prompt-rechat','NPC conversations'],
        'conversations.variation':['prompt-rechat','NPC conversations'],
        'conversations.overlap':['prompt-rechat','NPC conversations'],
        'conversations.overlap_ms':['prompt-rechat','NPC conversations'],
        'conversations.voices':['prompt-rechat','NPC conversations'],
        'conversations.generations':['prompt-rechat','NPC conversations'],
        'conversations.sneaking':['prompt-rechat','NPC conversations'],
        'conversations.combat':['prompt-rechat','NPC conversations'],
        'dialogue.rechat.strict_reply':['prompt-rechat','NPC conversations'],
        'conversations.connector_id':['global-connectors','Decisions'],
        'dialogue.rechat.allow_actions':['prompt-rechat','NPC conversations'],
        'dialogue.companion_comments.chance':['prompt-rechat','Unprompted speech'],
        'dialogue.event_comments.types':['prompt-rechat','Unprompted speech'],
        'dialogue.event_comments.chance':['prompt-rechat','Unprompted speech'],
        'dialogue.event_comments.rules':['prompt-rechat','Unprompted speech'],
        'dialogue.event_comments.npc_cooldown_seconds':['prompt-rechat','Unprompted speech'],
        'dialogue.unprompted.min_gap_seconds':['prompt-rechat','Unprompted speech'],
        'dialogue.unprompted.max_per_10_minutes':['prompt-rechat','Unprompted speech'],
        'dialogue.interjections.chance':['prompt-rechat','Unprompted speech'],
        'dialogue.combat_barks.enabled':['prompt-rechat','Unprompted speech'],
        'dialogue.combat_barks.cooldown_seconds':['prompt-rechat','Unprompted speech'],
        'dialogue.bored_event.chance':['prompt-rechat','Unprompted speech'],
        'book.comments_enabled':['prompt-rechat','Books'],
        'book.passages_before_comment':['prompt-rechat','Books'],
        'diary.physical.enabled':['ai-memory','NPC diaries'],
        'diary.latest_context.enabled':['ai-memory','NPC diaries'],
        'quest.npc_comments.chance':['prompt-rechat','Unprompted speech'],
        'quest.npc_comments.cooldown_minutes':['prompt-rechat','Unprompted speech'],
        'actions.use_soulgaze.authorized':['world','Soulgaze gallery'],
        'llm.single_model_mode':['global-connectors','Chat models'],
        'llm.conversation_mode':['global-connectors','Chat models'],
        'dialogue.connector.rotate':['global-connectors','Chat models'],
        'llm.background.default_connector_id':['global-connectors','Task connectors'],
        'llm.background.small_connector_id':['global-connectors','Task connectors'],
        'llm.background.large_connector_id':['global-connectors','Task connectors'],
        'llm.decisions_connector_id':['global-connectors','Decisions'],
        'llm.dialogue_fallback_connector_id':['global-connectors','Chat models'],
        'llm.dialogue_first_text_seconds':['global-connectors','Chat models'],
        'llm.action_fallback_connector_id':['global-connectors','Decisions'],
        'llm.action_fallback_always':['global-connectors','Decisions'],
        'llm.action_option_pruning':['global-connectors','Decisions'],
        'speech.target_connector_id':['global-connectors','Decisions'],
        'decisions.enabled':['global-connectors','Decisions'],
        'decisions.confidence_floor':['global-connectors','Decisions'],
        'scene.classifier.enabled':['global-connectors','Decisions'],
        'scene.classifier.connector_id':['global-connectors','Decisions'],
        'scene.mood.expiry_minutes':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.horror':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.action':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.thriller':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.mystery':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.romance':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.comedy':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.chill':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.drama':['prompt-rechat','Scene mood'],
        'scene.mood.instructions.nsfw':['prompt-rechat','Scene mood'],
        'llm.director_connector_id':['global-connectors','Task connectors'],
        'llm.character_connector_id':['global-connectors','Task connectors'],
        'llm.player_respeech_connector_id':['global-connectors','Task connectors'],
        'llm.player_auto_chat_connector_id':['global-connectors','Task connectors'],
        'music.connector_id':['global-connectors','Other connectors'],
        'oghma.routing_connector_id':['global-connectors','Decisions'],
        'bgl.llm_connector_id':['global-connectors','Task connectors'],
        'quest.engine.connector_id':['global-connectors','Decisions'],
        'sentiments.connector_id':['global-connectors','Decisions'],
        'quest.dialogue_intent.enabled':['world','CHIM Quests'],
        'memory.middle_term.llm_connector_id':['global-connectors','Task connectors'],
        'biography.generation.connector_id':['global-connectors','Task connectors'],
        'quest.creation.connector_id':['global-connectors','Quest creation'],
        'stt.connector_id':['global-connectors','Other connectors'],
        'speech.open_mic.enabled':['voice','Open mic'],
        'speech.open_mic.end_delay_ms':['voice','Open mic'],
        'speech.open_mic.min_speech_ms':['voice','Open mic'],
        'speech.open_mic.margin_db':['voice','Open mic'],
        'speech.open_mic.npc_voice_policy':['voice','Open mic'],
        'speech.open_mic.pause_in_combat':['voice','Open mic'],
        'speech.open_mic.loudness_speech_mode':['voice','Open mic'],
        'speech.open_mic.device_id':['global-connectors','Speech input'],
        'speech.open_mic.noise_floor_dbfs':['global-connectors','Speech input'],
        'speech.open_mic.speech_level_dbfs':['global-connectors','Speech input'],
        'speech.open_mic.max_per_minute':['voice','Open mic'],
        'speech.echo_guard':['voice','Speech input'],
        'speech.filler_filter':['voice','Speech input'],
        'tts.filler_voices':['voice','NPC voice'],
        'tts.pronunciation.rules':['voice','Pronunciation'],
        'tts.pronunciation.defaults':['voice','Pronunciation'],
        'tts.npc_connector_id':['global-connectors','Other connectors'],
        'vision.connector_id':['global-connectors','Vision'],
        'npc.silent_voice':['voice','Silent NPC lines'],
        'npc.silent_voice_scope':['voice','Silent NPC lines'],
        'npc.silent_voice_cold_wait_ms':['voice','Silent NPC lines'],
        'npc.silent_voice_hold_next_choice':['voice','Silent NPC lines'],
        'sentiments.enabled':['ai-memory','Sentiments'],
        'sentiments.reaction_strength':['ai-memory','Sentiments'],
        'sentiments.min_reaction':['ai-memory','Sentiments'],
        'sentiments.fade_days':['ai-memory','Sentiments'],
        'sentiments.prompt_min_feeling':['ai-memory','Sentiments'],
        'sentiments.prompt_feelings':['ai-memory','Sentiments'],
        'sentiments.evaluations_per_pass':['ai-memory','Sentiments'],
        'sentiments.requests_per_hour':['ai-memory','Sentiments'],
        'sentiments.backfill':['ai-memory','Sentiments'],
        'sentiments.backfill_days':['ai-memory','Sentiments'],
        'timeline.rollback_prompt_days':['ai-memory','Save loading'],
        'timeline.kept_branches':['ai-memory','Save loading'],
        'memory.compact_scene_history':['context-knowledge','Memory in replies'],
        'memory.compact_scene_history.limit':['context-knowledge','Memory in replies'],
        'memory.gap_memories.limit':['context-knowledge','Memory in replies'],
        'memory.summary.enabled':['ai-memory','Memory'],
        'memory.middle_term.enabled':['ai-memory','Memory'],
        'memory.middle_term.min_memories':['ai-memory','Memory'],
        'memory.middle_term.keep':['ai-memory','Memory'],
        'memory.recall.enabled':['context-knowledge','Memory in replies'],
        'memory.recall.limit':['context-knowledge','Memory in replies'],
        'minime.enabled':['ai-memory','MiniMe'],
        'minime.url':['ai-memory','MiniMe'],
        'dialogue.actions.family_lines':['prompt-rechat','Actions'],
        'biography.dynamic.enabled':['ai-memory','Dynamic profiles'],
        'biography.dynamic.npc_default':['ai-memory','Dynamic profiles'],
        'biography.dynamic.min_events':['ai-memory','Dynamic profiles'],
        'biography.dynamic.min_update_events':['ai-memory','Dynamic profiles'],
        'biography.dynamic.max_events':['ai-memory','Dynamic profiles'],
        'biography.dynamic.max_event_tokens':['ai-memory','Dynamic profiles'],
        'biography.dynamic.min_interval_hours':['ai-memory','Dynamic profiles'],
        'biography.autofill.enabled':['ai-memory','First biographies'],
        'biography.autofill.min_lines':['ai-memory','First biographies'],
        // Auto Diary and the two kinds it allows: Global, each profile (Profiles) and each NPC (Edit NPC > Auto diary).
        'diary.auto.enabled':['ai-memory','NPC diaries'],
        'diary.auto.wait':['ai-memory','NPC diaries'],
        'diary.auto.nearby':['ai-memory','NPC diaries'],
        'diary.cooldown_seconds':['ai-memory','NPC diaries'],
        'diary.history_events':['ai-memory','NPC diaries'],
        'diary.prompt':['ai-memory','NPC diaries'],
        'quest.engine.enabled':['world','CHIM Quests'],
        'quest.ai_progression.enabled':['world','CHIM Quests'],
        'quest.player_only_advancement':['world','CHIM Quests'],
        'quest.creation.enabled':['world','CHIM Quests'],
        'quest.vanilla.enabled':['world','CHIM Quests'],
        'quest.vanilla.shadow':['world','CHIM Quests'],
        'quest.vanilla.scope':['world','CHIM Quests'],
        'quest.vanilla.confirm':['world','CHIM Quests'],
        'quest.vanilla.max_runs_per_hour':['world','CHIM Quests'],
        'vision.background.enabled':['world','Background vision'],
        'vision.background.interval_seconds':['world','Background vision'],
        'vision.background.calls_per_hour':['world','Background vision'],
        'vision.background.subjects_per_session':['world','Background vision'],
        'vision.background.npc_refresh_hours':['world','Background vision'],
        'vision.background.location_refresh_hours':['world','Background vision'],
        'vision.gallery.keep_images':['world','Soulgaze gallery'],
        'vision.gallery.max_megabytes':['world','Soulgaze gallery'],
        'vision.npc_portrait_style':['world','Portrait appearance'],
        'vision.portrait_appearance.mode':['world','Portrait appearance'],
        'vision.portrait_appearance.calls_per_hour':['world','Portrait appearance'],
        'vision.auto_portrait.mode':['world','Portrait appearance'],
        'vision.auto_portrait.tool':['world','Portrait appearance'],
        'vision.auto_portrait.style':['world','Portrait appearance'],
        'vision.auto_portrait.custom_prompt':['world','Portrait appearance'],
        'vision.auto_portrait.per_hour':['world','Portrait appearance'],
        'perception.enabled':['context-knowledge','NPC perception'],
        'perception.max_age_minutes':['context-knowledge','NPC perception'],
        'perception.image.mode':['context-knowledge','NPC perception'],
        'perception.image.cooldown_minutes':['context-knowledge','NPC perception'],
        'perception.image.calls_per_hour':['context-knowledge','NPC perception'],
        'perception.notice.enabled':['context-knowledge','NPC perception'],
        'interact.freetext':['world','Interact power'],
        'interact.max_range':['world','Interact power'],
        'interact.max_steps':['world','Interact power'],
        'interact.npc_reaction':['world','Interact power'],
        'interact.rate_per_minute':['world','Interact power'],
        'dialogue.auto_greeting.enabled':['prompt-rechat','Unprompted speech'],
        'bgl.enabled':['world','Background Life'],
        'bgl.auto_enroll.enabled':['world','Background Life'],
        'bgl.map_reveal_all':['world','Background Life'],
        'bgl.auto_enroll.min_events':['world','Background Life'],
        'bgl.auto_drive.enabled':['world','Background Life'],
        'bgl.auto_drive.min_events':['world','Background Life'],
        'bgl.schedule':['world','Background Life NPC defaults'],
        'bgl.control':['world','Background Life NPC defaults'],
        'bgl.relation':['world','Background Life NPC defaults'],
        'bgl.llm_enabled':['world','Background Life'],
        'bgl.track.max_age_hours':['world','Background Life'],
        'bgl.track.drive_max_age_hours':['world','Background Life'],
        'bgl.standard.period_hours':['world','Background Life'],
        'bgl.budget.calls_per_hour':['world','Background Life'],
        'bgl.courier.fee':['world','Letters'],
        'bgl.courier.delay_hours':['world','Letters'],
        'bgl.courier.timeout_seconds':['world','Letters'],
        'bgl.courier.daily_limit':['world','Letters'],
        'bgl.economy':['world','Background Life NPC defaults'],
        'bgl.job':['world','Background Life NPC defaults'],
        'bgl.job_item':['world','Background Life NPC defaults'],
        'schedules.dialogue':['world','NPC plans'],
        'schedules.background':['world','NPC plans'],
        'schedules.author':['world','NPC plans'],
        'schedules.notify':['world','NPC plans'],
        'bgl.home':['world','Background Life NPC defaults'],
        'bgl.needs.max_awake_hours':['world','Background Life NPC defaults'],
        'bgl.trade.sell_factor':['world','Background Life trade'],
        'bgl.trade.buy_factor':['world','Background Life trade'],
        'bgl.trade.max_value':['world','Background Life trade'],
        'bgl.trade.max_per_day':['world','Background Life trade'],
        'bgl.anomaly.gold_delta':['world','Background Life trade'],
        'diary.connector_id':['global-connectors','Task connectors'],
        'oghma.enabled':['lore','Oghma lore'],
        'oghma.max_articles':['context-knowledge','Lore in replies'],
        'oghma.force_location':['context-knowledge','Lore in replies'],
        'oghma.force_race':['context-knowledge','Lore in replies'],
        'oghma.updates.enabled':['lore','Oghma lore'],
        'oghma.updates.shadow':['context-knowledge','Oghma'],
        'context.max_events':['context-knowledge','Conversation history'],
        'context.max_tokens':['context-knowledge','Conversation history'],
        'context.history_mode':['context-knowledge','Conversation history'],
        'context.exact_timestamps':['context-knowledge','Conversation history'],
        'context.rough_timestamps':['context-knowledge','Conversation history'],
        'context.skyrim_start_date':['context-knowledge','Conversation history'],
        'context.history_excluded_event_types':['context-knowledge','Recorded events'],
        'context.hide_ambient_combat':['context-knowledge','Events NPCs learn about'],
        'context.prompt_excluded_sections':['context-knowledge','Prompt sections'],
        'context.prompt_excluded_items':['context-knowledge','Items'],
        'context.prompt_excluded_locations':['context-knowledge','Places'],
        'context.include.ambient_dialogue':['context-knowledge','Events NPCs learn about'],
        'context.include.book_read':['context-knowledge','Events NPCs learn about'],
        'context.include.npc_action':['context-knowledge','Events NPCs learn about'],
        'context.include.player_action':['context-knowledge','Events NPCs learn about'],
        'context.include.location':['context-knowledge','Events NPCs learn about'],
        'context.include.time_skip':['context-knowledge','Events NPCs learn about'],
        'context.include.bgl_thought':['context-knowledge','Events NPCs learn about'],
        'context.include.bgl_travel':['context-knowledge','Events NPCs learn about'],
        'context.include.bgl_diary':['context-knowledge','Events NPCs learn about'],
        'context.include.bgl_conversation':['context-knowledge','Events NPCs learn about'],
        'context.include.bgl_trade':['context-knowledge','Events NPCs learn about'],
        'context.include.quest_progress':['context-knowledge','Events NPCs learn about'],
        'context.include.editor_event':['context-knowledge','Events NPCs learn about'],
        'context.first_meeting.exchanges':['context-knowledge','Prompt sections'],
        'context.include.nearby_items_descriptions_only':['context-knowledge','Items'],
        'context.include.transformation_state':['context-knowledge','Prompt sections'],
        'npc.drunk.enabled':['world','Drunk NPCs'],
        'npc.drunk.drinks':['world','Drunk NPCs'],
        'npc.drunk.window_hours':['world','Drunk NPCs'],
        'npc.drunk.duration_hours':['world','Drunk NPCs'],
        'context.group_nearby_items':['context-knowledge','Prompt sections'],
        'context.include.inventory_items_descriptions_only':['context-knowledge','Items'],
        'context.include.speech_tags':['voice','NPC voice'],
        'context.pickup_min_value':['context-knowledge','Events NPCs learn about'],
        'vision.items.enabled':['world','Item pictures'],
        'vision.items.calls_per_hour':['world','Item pictures'],
        'context.record.npc_spell_casts':['context-knowledge','Events NPCs learn about'],
        'context.detail_events.enabled':['context-knowledge','Small gameplay events'],
        'context.detail_events.pull_lever':['context-knowledge','Small gameplay events'],
        'context.detail_events.rotate_pillar':['context-knowledge','Small gameplay events'],
        'context.detail_events.use_claw_door':['context-knowledge','Small gameplay events'],
        'context.detail_events.pray_shrine':['context-knowledge','Small gameplay events'],
        'context.detail_events.standing_stone':['context-knowledge','Small gameplay events'],
        'context.detail_events.press_button':['context-knowledge','Small gameplay events'],
        'context.detail_events.unlock_with_key':['context-knowledge','Small gameplay events'],
        'context.detail_events.location_discovered':['context-knowledge','Small gameplay events'],
        'context.detail_events.spell_learned':['context-knowledge','Small gameplay events'],
        'context.detail_events.disease_contracted':['context-knowledge','Small gameplay events'],
        'context.detail_events.soul_trapped':['context-knowledge','Small gameplay events'],
        'context.detail_events.craft_items':['context-knowledge','Small gameplay events'],
        'context.detail_events.skill_increase':['context-knowledge','Small gameplay events'],
        'context.detail_events.consume_item':['context-knowledge','Small gameplay events'],
        'context.detail_events.harvest':['context-knowledge','Small gameplay events'],
        'context.detail_events.speech':['context-knowledge','Small gameplay events'],
        'context.detail_events.jail':['context-knowledge','Small gameplay events'],
        'context.detail_events.furniture':['context-knowledge','Small gameplay events'],
        'context.detail_events.skill_step':['context-knowledge','Small gameplay events'],
        'context.detail_events.consume_repeat_seconds':['context-knowledge','Small gameplay events'],
        'context.detail_events.harvest_repeat_seconds':['context-knowledge','Small gameplay events'],
        'context.record.ignored_spells':['context-knowledge','Events NPCs learn about'],
        'location.vicinity':['context-knowledge','Places'],
        'location.near_radius':['context-knowledge','Places'],
        'location.around_radius':['context-knowledge','Places'],
        'oghma.gameplay.enabled':['lore','Learning sources'],
        'oghma.gameplay.shadow':['context-knowledge','Dynamic Oghma'],
        'oghma.gameplay.knows.enabled':['lore','Who knows whom'],
        'oghma.gameplay.knows.talk_days':['lore','Who knows whom'],
        'oghma.gameplay.knows.party_days':['lore','Who knows whom'],
        'oghma.gameplay.knows.bgl_counts':['lore','Learning from Background Life'],
        'oghma.gameplay.knows.max_names_per_level':['context-knowledge','Dynamic Oghma'],
        'oghma.gameplay.facts.deaths':['lore','Witnessed facts'],
        'oghma.gameplay.facts.crime_murder':['lore','Witnessed facts'],
        'oghma.gameplay.facts.crime_assault':['lore','Witnessed facts'],
        'oghma.gameplay.facts.crime_theft':['lore','Witnessed facts'],
        'oghma.gameplay.facts.crime_pickpocket':['lore','Witnessed facts'],
        'oghma.gameplay.facts.place_articles':['lore','Witnessed facts'],
        'oghma.gameplay.facts.max_per_article_day':['lore','Witnessed facts'],
        'oghma.gameplay.rumors.enabled':['lore','Rumors'],
        'oghma.gameplay.rumors.hold_days':['lore','Rumors'],
        'oghma.gameplay.rumors.faction_days':['lore','Rumors'],
        'oghma.gameplay.rumors.neighbour_days':['lore','Rumors'],
        'oghma.gameplay.rumors.common_days':['lore','Rumors'],
        'oghma.gameplay.rumors.in_prompt':['context-knowledge','Lore in replies'],
        'oghma.gameplay.rumors.max_age_days':['context-knowledge','Lore in replies'],
        'oghma.gameplay.rumors.judge':['lore','Rumors'],
        'oghma.gameplay.rumors.scanner.enabled':['lore','Rumors'],
        'oghma.gameplay.rumors.scanner.max_per_day':['lore','Rumors'],
        'oghma.gameplay.rumors.scanner.max_log_chars':['context-knowledge','Dynamic Oghma'],
        'oghma.gameplay.rumors.lifetime.minor':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.lifetime.notable':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.lifetime.major':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.lifetime.legendary':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.reach.minor':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.reach.notable':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.reach.major':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.reach.legendary':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.legendary_lore':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.retire_after_days':['lore','Rumor sizes'],
        'oghma.gameplay.rumors.threshold.notable':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.threshold.major':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.threshold.legendary':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.death':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.murder':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.crime':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.assault':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.fight':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.follower':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.famous':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.settlement':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.witnessed':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.crowd':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.bounty':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.big_bounty':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.extra_death':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.dragon_kill':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.stronger_kill':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.dragon_soul':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.shout':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.transform':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.reanimate':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.jarl_change':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.points.hold_side':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.crowd_size':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.bounty':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.big_bounty':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.group.window_hours':['lore','Rumor scoring'],
        'oghma.gameplay.rumors.group.min_deaths':['lore','Rumor scoring'],
        'oghma.gameplay.npc.learns':['lore','Learning sources'],
        'oghma.gameplay.npc.tracked':['lore','Learning sources'],
        'oghma.gameplay.bgl.enabled':['lore','Learning from Background Life'],
        'oghma.gameplay.bgl.facts':['lore','Learning from Background Life'],
        'oghma.gameplay.bgl.letters':['lore','Learning from Background Life'],
        'oghma.gameplay.lore.enabled':['lore','Learning sources'],
        'oghma.gameplay.lore.per_line':['lore','Learning sources'],
        'oghma.gameplay.places.discovered':['lore','Learning sources'],
        'oghma.gameplay.books.enabled':['lore','Learning sources'],
        'oghma.gameplay.books.topics_per_book':['lore','Learning sources'],
        'oghma.gameplay.followers.enabled':['lore','Learning sources'],
        'oghma.gameplay.worker.batch':['context-knowledge','Dynamic Oghma'],
        'biography.dynamic.fields':['ai-memory','Dynamic profiles'],
        'context.history_timestamps':['context-knowledge','Conversation history'],
        'quest.vanilla.mode':['world','CHIM Quests'],
        'bard.singing_voice':['voice','Bards'],
        'bard.performer':['voice','Bards'],
        'bard.restrict':['voice','Bards'],
        'bard.autonomous':['voice','Bards'],
        'bard.memories':['voice','Bards'],
        'bard.cache':['voice','Bards'],
        'bard.cooldown':['voice','Bards'],
        'bard.daily_limit':['voice','Bards'],
    };
    for (const spot of Object.values(placement)) spot[0] = mergedCategories[spot[0]] ?? spot[0];
    const placementOrder = Object.keys(placement);
    // The sections of a merged category, in order, each with the cards it shows. A section opens with its own heading and
    // its cards follow as subheadings; a card in no section follows them on its own. The Jump to bar lists the sections.
    const groupSections = {
        'prompt-rechat':[
            ['NPC conversations',['NPC conversations','Rechat']],
            ['How NPCs reply',['How NPCs reply','Scene mood','Inline narration','Actions','Dialogue']],
            ['Unprompted speech',['Unprompted speech','Books']],
            ['NPC voice',['NPC voice','Pronunciation','Silent NPC lines']],
            ['Player Voice',['Speech input','Open mic',"Your character's voice",'Your speech']],
            ['Music and bards',['Music','Bards']],
        ],
        'context-knowledge':[
            ['Prompt sections',['Prompt sections','Reply instructions']],
            ['History',['Conversation history','Events NPCs learn about','Small gameplay events','Recorded events','Save loading']],
            ['Scene',['Items','Places','NPC perception']],
            ['Memory',['Memory','Memory in replies','MiniMe']],
            ['Lore in replies',['Lore in replies']],
            ['Characters over time',['Sentiments','Dynamic profiles','First biographies','NPC diaries']],
        ],
        'world':[
            ['Background Life',['Background Life','Background Life NPC defaults','Background Life trade']],
            ['Letters and Plans',['Letters','NPC plans']],
            ['Quests',['CHIM Quests']],
            ['Interact',['Interact power']],
            ['Drunk NPCs',['Drunk NPCs']],
            ['Vision',['Background vision','Soulgaze gallery','Portrait appearance','Item pictures']],
            ['Oghma lore',['Oghma lore']],
            ['NPC Learning Rules',['Learning sources','Who knows whom','Witnessed facts','Learning from Background Life']],
            ['Rumors',['Rumors','Rumor sizes','Rumor scoring']],
        ],
    };
    // Card order inside each category; Chat models and Task connectors lead Connectors with their own layout.
    const groupOrder = {
        'global-connectors':['Chat models','Task connectors','Decisions','Quest creation','Vision'],
        ...Object.fromEntries(Object.entries(groupSections).map(([tab,sections]) => [tab,sections.flatMap(([,groups]) => groups)])),
    };
    // Visible card headings that differ from the group name; the name keeps data-group and the card's fragment.
    const groupTitles = {'Your speech':'Player speech','Inline narration':'Stage directions','Soulgaze gallery':'Soulgaze','Rechat':'Rechat follow-ups','Prompt sections':'Prompt sections','NPC diaries':'NPC diaries','CHIM Quests':'Quests','Chat models':'Chat models','Task connectors':'Task connectors','Decisions':'Decisions'};
    const groupNotes = {
        'Rumor scoring':'Advanced. A happening adds up these points; its score sets its size. The lowest scores must rise from notable to legendary, and Bounty must stay below Big bounty.',
        'Rumor sizes':'Days are game days. Reach is how far a rumor of that size travels.',
        'Events NPCs learn about':'Which game events NPCs see in their history.',
        'Small gameplay events':'Little things you do that NPCs nearby may notice. The game reads these when it loads a save.',
        'Dynamic Oghma scores':'Advanced. A happening adds up these points; its score sets its severity. The lowest scores must rise from notable to legendary, and Bounty must stay below Big bounty.',
        'Rechat':'Enable Rechat in chim.ini. MCM → Dialogue shows the game mode and lets you set the game’s maximum. These settings apply to NPC follow-ups after a reply to your line.',
        'Quest creation':'Allows draft generation in AI Quests when a connector is selected. Pausing keeps saved drafts and the connector selection.',
        'Prompt sections':'Choose what NPC dialogue prompts show, omit or group.',
        'Memory in replies':'Memories and scene summaries added to each reply.',
        'Scene mood':'Needs Decisions and scene classification on (Models → Decisions). Your instructions for the mood read from the conversation, added to every NPC reply while you stay in the same place.',
        'Lore in replies':'Lore articles and rumors added to each reply.',
        'Reply instructions':'Guidance and answer rules sent with every reply.',
        'Unprompted speech':'Lines NPCs say without being spoken to: after fights, while idle and about quests.',
        'Books':'What companions say while a book is read aloud, and the voice used for reading.',
        'Recorded events':'Which game events NPCs see in their history.',
        'Background Life':'Times on this card are game hours.',
        'Background Life NPC defaults':'Defaults for every Background Life NPC; an NPC can set its own.',
        'Background vision':'Refresh times on this card are real hours, not game hours.',
        'Drunk NPCs':'Alcohol comes from the drink list and the alcohol tag on the Items page. Hours on this card are game hours.',
        'Dynamic Oghma':'What play teaches NPCs: who knows whom, witnessed deaths and crimes, and rumors. Days on this card are game days. Oghma Infinium → Dynamic Oghma shows what this playthrough has learned.',
    };
    // Server descriptions that name the legacy fallback connectors, which have no row here; the rest of each text is kept.
    const descriptionText = {
        'player.respeech_stage_directions':'When CHIM rewrites your line in your character\'s voice, it may keep one short action, such as *sighs*. Your subtitle is unchanged.',
        'player.input_asterisks':'How your own voice handles text between asterisks. Subtitles and history keep what you typed.',
        'dialogue.reply_language':'The language NPCs speak. Automatic lets the model choose.',
        'dialogue.reply_language_from_voice':'When Reply language is Automatic, NPCs speak their voice\'s language if it has one.',
        'dialogue.roleplay_guidance':'Shared instructions on how NPCs should roleplay. A profile can replace it; blank turns it off.',
        'dialogue.private_thoughts.enabled':'NPCs keep a short unspoken thought that can shape what they say later.',
        'dialogue.emotions':'The emotion words NPCs can choose from. Empty lets them use any word.',
        'dialogue.inline_narration.mode':'Hide a short action before an NPC\'s words, show it in subtitles, or speak it.',
        'dialogue.inline_narration.strip_npc_marks':'Removes *actions* and (asides) from what NPCs say aloud. With stage directions on, it also tidies leftover marks in subtitles.',
        'dialogue.inline_narration.preserve_in_context':'Keeps stage directions in dialogue history so NPCs can recall them.',
        'dialogue.rechat.strict_reply':'Each follow-up answers the NPC who just spoke.',
        'dialogue.rechat.allow_actions':'NPCs may sleep, toast or play a song during a follow-up when the game allows it.',
        'dialogue.companion_comments.chance':'Chance a follower comments after a fight. 0 is off.',
        'dialogue.event_comments.types':'Game events NPCs may react to when near you. An empty list stops event comments, unless a profile or NPC has its own list.',
        'dialogue.event_comments.chance':'Scales the chance set for each event: 0 never, 50 as set, 100 twice as often.',
        'dialogue.event_comments.rules':'Chance and wait time for each kind of game event comment.',
        'dialogue.event_comments.npc_cooldown_seconds':'How long one NPC waits before commenting on another event, so others get a turn.',
        'dialogue.unprompted.min_gap_seconds':'Shortest time between NPC lines nobody asked for: after-fight, event, overheard and idle comments.',
        'dialogue.unprompted.max_per_10_minutes':'Most lines NPCs say on their own in any 10 minutes. 0 means no cap.',
        'dialogue.interjections.chance':'Chance a follower remarks when two nearby NPCs talk. 0 is off.',
        'dialogue.combat_barks.enabled':'NPCs shout short callouts during a fight. Off keeps them quiet.',
        'dialogue.combat_barks.cooldown_seconds':'Shortest time, in seconds, between two NPC combat callouts.',
        'dialogue.bored_event.chance':'Chance, each time the game checks on an idle NPC, that it says a bored line. 0 turns idle chatter off.',
        'book.comments_enabled':'A companion comments while reading a book to you.',
        'book.passages_before_comment':'Spoken passages between two reading comments. Takes effect the next time a reading starts.',
        'diary.physical.enabled':'Place a readable diary in the inventory of each NPC assigned this profile. Taking the book reveals the ten latest entries. Turning this off hides the text and leaves the book in place.',
        'diary.latest_context.enabled':'Adds the NPC\'s latest diary entry to its replies to you. Makes prompts longer.',
        'quest.npc_comments.chance':'Chance an NPC comments when your quests change. 0 is off.',
        'quest.npc_comments.cooldown_minutes':'Shortest real time between two NPC quest comments. The narrator can still comment.',
        'actions.use_soulgaze.authorized':'NPCs can look at your screen when you ask them to. Needs a vision model; each look is one vision call.',
        'llm.conversation_mode':'Chat mode NPCs use for replies. Rotate picks one In Rotation mode at random for each exchange; a profile or NPC can opt out with Include In Rotation (Random Model in game).',
        'dialogue.connector.rotate':'In Rotate mode, this NPC gets a random In Rotation mode. Off keeps it on Standard.',
        'llm.background.small_connector_id':'Fast model for small jobs such as rewording your lines and Auto Chat.',
        'llm.background.large_connector_id':'Stronger model for heavy jobs: memory summaries, biographies, Background Life, rumors and quest drafts.',
        'llm.decisions_connector_id':'A small, fast model for quick choices: NPC actions, who answers, scene mood, quest progress. Small background handles choices if this model is missing or fails.',
        'llm.dialogue_fallback_connector_id':'Tried once when an NPC\'s chat model fails or is too slow. An NPC\'s own backup comes first.',
        'llm.dialogue_first_text_seconds':'Seconds to wait for an NPC\'s first words before trying the backup chat model. Only used when a backup is set. 0 never switches early.',
        'llm.action_fallback_connector_id':'A normal chat model that picks NPC actions if the decision model is missing or fails. Leave empty to use Small background.',
        'llm.action_fallback_always':'Testing: always use the actions backup instead of the decision model.',
        'llm.action_option_pruning':'Offers the decision model only the people, items and places the line or reply names, plus the nearest few. Faster; off offers every option.',
        'speech.target_connector_id':'When you speak and several NPCs could be meant, this decides who you meant. Empty uses the decision model; off picks the nearest NPC you face.',
        'decisions.enabled':'Enables quick choices through the dedicated model or Small background. Turning this off also stops NPC action selection.',
        'decisions.confidence_floor':'How sure the decision model must be before its choice is used; below this the safe default is used.',
        'scene.classifier.enabled':'Ordinary replies use a mood hint only if it is ready in time. Group conversations can wait for a timing choice.',
        'scene.classifier.connector_id':'Decision model that reads the scene mood. Empty uses the decision model.',
        'scene.mood.expiry_minutes':'Game minutes a scene mood lasts while you stay in the same place, for any NPC. Each reply reads the mood again.',
        'scene.mood.instructions.horror':'Added to NPC replies while the scene mood is horror. Blank adds nothing.',
        'scene.mood.instructions.action':'Added to NPC replies while the scene mood is action. Blank adds nothing.',
        'scene.mood.instructions.thriller':'Added to NPC replies while the scene mood is thriller. Blank adds nothing.',
        'scene.mood.instructions.mystery':'Added to NPC replies while the scene mood is mystery. Blank adds nothing.',
        'scene.mood.instructions.romance':'Added to NPC replies while the scene mood is romance. Blank adds nothing.',
        'scene.mood.instructions.comedy':'Added to NPC replies while the scene mood is comedy. Blank adds nothing.',
        'scene.mood.instructions.chill':'Added to NPC replies while the scene mood is chill. Blank adds nothing.',
        'scene.mood.instructions.drama':'Added to NPC replies while the scene mood is drama. Blank adds nothing.',
        'scene.mood.instructions.nsfw':'Added to NPC replies while the scene mood is adult. Blank adds nothing.',
        'llm.director_connector_id':'Chat model that turns your Director instructions into NPC scenes. Must be chosen for Director to work.',
        'llm.player_respeech_connector_id':'Model that rewrites your typed or spoken lines in your character\'s voice. Empty uses the small tasks model.',
        'llm.player_auto_chat_connector_id':'Model that writes your lines in Auto Chat. Empty uses the small tasks model.',
        'music.connector_id':'Music service bards use to sing songs. Off disables songs.',
        'oghma.routing_connector_id':'Picks the right lore entry when a question matches several. Empty uses the decision model; Off uses built-in matching.',
        'bgl.llm_connector_id':'Model that writes Background Life events. Empty uses the large tasks model; Off stops it.',
        'quest.engine.connector_id':'Decision model that judges quest progress. Empty uses the decision model. Only used when Run CHIM quests is on.',
        'sentiments.connector_id':'Decision model that scores sentiments in the background. Empty uses the decision model. Off asks no model. Only used for NPCs with Sentiments on.',
        'quest.dialogue_intent.enabled':'Reads supported conversation for what you want to do in a quest. Needed to advance quests from dialogue.',
        'memory.middle_term.llm_connector_id':'Model that writes each NPC\'s recollections. Empty uses the large tasks model. Off stops updates.',
        'biography.generation.connector_id':'Model that writes NPC biographies. Empty uses the large tasks model.',
        'quest.creation.connector_id':'Model that writes quest drafts with Generate Draft. Empty uses the large tasks model.',
        'stt.connector_id':'Service that turns your voice into text for push-to-talk and open mic. Off disables voice input.',
        'speech.open_mic.enabled':'Listen for your voice without holding a key. The game\'s Open mic key mutes it; push-to-talk still works.',
        'speech.open_mic.end_delay_ms':'How long you must be quiet after speaking before your line is sent.',
        'speech.open_mic.min_speech_ms':'Sounds shorter than this, such as coughs, are ignored.',
        'speech.open_mic.margin_db':'How much louder than background noise counts as speech. Empty is automatic. Raise it if noise triggers it.',
        'speech.open_mic.npc_voice_policy':'Ignore your voice while an NPC talks, or let you interrupt them. Interrupting works best with a headset.',
        'speech.open_mic.pause_in_combat':'Stop listening during combat. Push-to-talk still works.',
        'speech.open_mic.loudness_speech_mode':'After calibrating your mic, quiet lines are sent as whispers and loud ones as shouts.',
        'speech.open_mic.max_per_minute':'Most open mic lines sent for recognition each minute, so a noisy room can\'t run up costs.',
        'speech.echo_guard':'Drops what the mic hears when it picks up an NPC\'s line from your speakers.',
        'speech.filler_filter':'Drops lines like "Thank you." that some speech services invent from silence.',
        'tts.filler_voices':'Short lines such as "Hmm..." spoken while a reply is pending. Edit them in TTS Studio under Filler Lines. Paid voice services charge per clip.',
        'tts.pronunciation.rules':'Words NPC voices say differently, such as Jarl as Yarl. Subtitles keep the written word.',
        'tts.pronunciation.defaults':'Also apply the built-in Skyrim name pronunciations after your own rules.',
        'tts.npc_connector_id':'Voice service for NPCs whose profile doesn\'t choose one. Empty leaves them silent.',
        'vision.connector_id':'Lets NPCs see what\'s on screen when their profile picks no model. Empty turns vision off.',
        'npc.silent_voice':'Gives game lines with no voice file, mostly from mods, the NPC\'s own CHIM voice.',
        'npc.silent_voice_scope':'Menu replies only, or menu replies and scenes. Scene lines play only if their voice is ready in time.',
        'npc.silent_voice_cold_wait_ms':'How long the game waits for a voice that is not ready before leaving the line silent.',
        'npc.silent_voice_hold_next_choice':'Holds your next dialogue choice until the NPC finishes its voiced reply, so lines do not overlap.',
        'sentiments.reaction_strength':'Sentiments: how strongly one line, diary entry or thought moves the feelings at first. Later interactions move them less (divided by the square root of the count). Higher makes NPCs warm up or turn cold faster. Applies to new evaluations; use Recalculate on the NPC to apply it to the past.',
        'sentiments.min_reaction':'Sentiments: the reaction never gets weaker than this, so long-held feelings still move. Applies to new evaluations; use Recalculate to apply it to the past.',
        'sentiments.fade_days':'Sentiments: in-game days for a feeling to fade to zero while the NPC and you have no contact. 0 never fades. Applies at once.',
        'sentiments.prompt_min_feeling':'Sentiments: feelings below this (0-100) are left out of the NPC\'s prompt. Applies at once.',
        'sentiments.prompt_feelings':'Sentiments: how many of the strongest feelings the prompt names. 0 names only the sentiment labels. Applies at once.',
        'sentiments.evaluations_per_pass':'Sentiments: model requests the worker makes for one NPC before it moves to the next. Cached answers do not count.',
        'sentiments.requests_per_hour':'Sentiments: most model requests the worker makes in any hour, recalculations included; it waits when they are used up. Cached answers do not count. 0 sets no limit.',
        'sentiments.backfill':'Sentiments: what an NPC learns from when the feature is first turned on for it in a save: its whole history, only the last days, or only what happens from now on. Recalculate starts from the same point.',
        'sentiments.backfill_days':'Sentiments: with Backfill on Last days, how many in-game days of history are read.',
        'sentiments.enabled':'The NPC learns 17 feelings toward you from its lines, diaries, thoughts, fights and trades, and its sentiment labels reach its replies. On by default; turn it off for a profile or one NPC. Feelings between NPCs are not learned yet.',
        'timeline.rollback_prompt_days':'Loading a save this many game days behind your latest events asks whether to keep the later events as a timeline. Shorter jumps delete them. 0 always deletes.',
        'timeline.kept_branches':'Unanswered timelines kept per playthrough, oldest deleted first. Timelines you chose to keep stay.',
        'memory.compact_scene_history':'Compact story style only: adds summaries of recent scenes before the conversation. Off makes prompts shorter.',
        'memory.compact_scene_history.limit':'Compact story style only: most recent scene summaries added. More makes prompts longer.',
        'memory.gap_memories.limit':'Line by line style only: adds up to this many memories from just before the history starts. 0 adds none.',
        'memory.summary.enabled':'Writes short memories of each conversation in the background with the large tasks model. Recollections, recall and scene summaries are built from them; off pauses all new ones.',
        'memory.middle_term.enabled':'Keeps a short running summary of what each NPC remembers lately, refreshed in the background from its memory summaries.',
        'memory.middle_term.min_memories':'How many new memories an NPC needs before its recollections are refreshed.',
        'memory.middle_term.keep':'Older versions kept for the history editor; does not change replies.',
        'memory.recall.enabled':'Brings older memories that fit the conversation into the NPC\'s reply.',
        'memory.recall.limit':'Most older memories added to one reply. More makes prompts longer.',
        'minime.enabled':'Uses the local MiniMe service to create memory embeddings and check whether to recall memories. Turn off if MiniMe is not running.',
        'minime.url':'Address of the MiniMe service. Change it only if MiniMe runs on another machine or port.',
        'dialogue.actions.family_lines':'Lists related actions as one line in the NPC prompt, such as one line for all companion orders. Off lists each action on its own line.',
        'biography.dynamic.enabled':'Lets NPC profiles change over time from what happens in game. Backstories and locked profiles never change.',
        'biography.dynamic.npc_default':'Gives dynamic profiles to NPCs set to Inherit. NPCs set to Yes or No keep their own choice.',
        'biography.dynamic.min_events':'New events an NPC needs before its profile updates on its own, when its recollections have not refreshed.',
        'biography.dynamic.min_update_events':'Any profile update with fewer new events is skipped, so nothing is invented. 0 turns the check off.',
        'biography.dynamic.max_events':'Most new events one profile update reads.',
        'biography.dynamic.max_event_tokens':'Rough size limit on the events one profile update reads.',
        'biography.dynamic.min_interval_hours':'Least time between two automatic updates of one NPC. Update profile now ignores it.',
        'biography.autofill.enabled':'Writes a biography for an NPC that has none once it has talked enough. Locked profiles are never filled.',
        'biography.autofill.min_lines':'How many lines an NPC must speak in this playthrough before its first biography is written.',
        'diary.cooldown_seconds':'Least time between two automatic diary entries by one NPC after you wait. Failed attempts count.',
        'diary.history_events':'How many of the latest events since the NPC\'s last diary page an automatic diary reads, including what other NPCs said.',
        'quest.engine.enabled':'Runs the CHIM quests you activated on the Quests page, using your decision model. Off pauses them.',
        'quest.ai_progression.enabled':'Conversation moves an active CHIM quest to its next step. Needs Run CHIM quests and Quests from conversation on.',
        'quest.player_only_advancement':'Only your lines can move a quest forward. Off lets an NPC deliver a quest step.',
        'quest.creation.enabled':'The AI drafts new CHIM quests for you to review. Uses your quest writing model.',
        'quest.vanilla.enabled':'CHIM picks which game quest line you meant when talking to an NPC. Off asks nothing.',
        'quest.vanilla.shadow':'Only logs which game line CHIM would pick and never runs it. Off lets the game run it.',
        'quest.vanilla.scope':'Only quests and plugins you allow, or every quest not blocked. Applies only in Live mode.',
        'quest.vanilla.confirm':'Shows the game line and lets you confirm or cancel before it runs.',
        'quest.vanilla.max_runs_per_hour':'Most game quest lines CHIM may run per real hour. 0 runs none.',
        'vision.background.enabled':'Describes NPCs and places from game pictures in the background. Each description is one paid vision call.',
        'vision.background.interval_seconds':'Least time between two background descriptions, in seconds.',
        'vision.background.calls_per_hour':'Most background descriptions per real hour.',
        'vision.background.subjects_per_session':'Most NPCs and places described in one game session.',
        'vision.background.npc_refresh_hours':'Real hours before an NPC\'s look is described again.',
        'vision.background.location_refresh_hours':'Real hours before a place\'s look is described again.',
        'vision.gallery.keep_images':'Saves each Soulgaze picture you take in the gallery. Pictures include the HUD and subtitles.',
        'vision.gallery.max_megabytes':'Disk space the gallery may use, in megabytes. New pictures are refused once it is full.',
        'vision.items.enabled':'Describes items with no description yet, once each: the one you look at, then slowly what you and nearby NPCs carry or wear. Needs Phantasm; each picture is one vision call.',
        'vision.items.calls_per_hour':'Most items described from pictures per real hour. Each picture is one vision call.',
        'vision.portrait_appearance.mode':'Writes an NPC\'s appearance from its game portrait when it has none. One vision call per NPC. Written appearances are never replaced.',
        'vision.npc_portrait_style':'Choose which saved picture CHIM shows for NPCs. Appearance descriptions always use the headshot.',
        'vision.portrait_appearance.calls_per_hour':'Most portrait appearances per real hour. NPCs over the limit wait for a new portrait.',
        'vision.auto_portrait.mode':'Draws a styled copy of each game NPC portrait with the Portrait Image Tool. One image call per NPC. Portraits you chose are never covered; delete a styled copy to keep the game portrait.',
        'vision.auto_portrait.tool':'Gallery tool that draws Auto NPC Portraits. Automatic uses your vision connector\'s provider: OpenRouter Gemini, GPT Image, or ComfyUI for a local connector. ComfyUI runs on this server; the others are paid.',
        'vision.auto_portrait.style':'Art style of new Auto NPC Portraits. Existing portraits keep their style.',
        'vision.auto_portrait.custom_prompt':'Your style instruction for the Custom art style. CHIM always asks for a tasteful head-and-shoulders portrait of the same character.',
        'vision.auto_portrait.per_hour':'Most Auto NPC Portraits per real hour. The rest wait.',
        'perception.enabled':'NPCs know the people and objects in their line of sight. Free, no AI call.',
        'perception.max_age_minutes':'How many game minutes what an NPC saw stays in its replies before a fresh look is needed.',
        'perception.image.mode':'Off, Shared view (only when your view matches the NPC\'s), or Blink (experimental camera jump). Each picture is a paid vision call.',
        'perception.image.cooldown_minutes':'Least time before the same NPC\'s view picture is taken again.',
        'perception.image.calls_per_hour':'Most NPC view pictures per real hour, across all NPCs.',
        'perception.notice.enabled':'NPCs privately remember notable things they see, such as a body or an enemy, once per game day.',
        'interact.freetext':'Type an action in your own words; the AI turns it into Interact steps.',
        'interact.max_range':'How far away Interact may target an object, in game units. 0 uses the normal activate reach.',
        'interact.max_steps':'Most effects one described action may apply.',
        'interact.npc_reaction':'After the Narrator describes what happened, the NPC you targeted says a short reaction.',
        'interact.rate_per_minute':'Most described actions the AI plans in one minute.',
        'dialogue.auto_greeting.enabled':'NPCs greet you when you meet again after two full game days apart.',
        'bgl.auto_enroll.enabled':'NPCs you talk to often are added automatically. Their routine is kept, but they get AI thoughts, diaries and letters on your Background Life model. Off stops new additions.',
        'bgl.map_reveal_all':'Shows every place on the Background Life map. Off shows only places you have been to.',
        'bgl.auto_enroll.min_events':'Lines and actions you and the NPC were both present for in this playthrough before it is added.',
        'bgl.auto_drive.enabled':'CHIM can send automatically added NPCs on trips. This can break quests and other mods that move NPCs. Each NPC\'s own setting wins.',
        'bgl.auto_drive.min_events':'Lines and actions you and the NPC were both present for before CHIM may move it. It must also be added first.',
        'bgl.schedule':'Standard runs several times a day with actions. Daily runs once a game day: thoughts, letters and, with Drive control, travel.',
        'bgl.control':'Observe keeps the NPC\'s normal routine. Drive lets Background Life move the NPC.',
        'bgl.relation':'Companion: remembers recent talks and carries out your orders. Detached: lives its own life. Any NPC with letters on may write to you.',
        'bgl.llm_enabled':'Background Life uses your Background Life model for thoughts, diaries, letters and Run now. Each request is a model call. Off pauses it.',
        'bgl.track.max_age_hours':'Game hours before a watched NPC\'s position is checked again.',
        'bgl.track.drive_max_age_hours':'Game hours before the position of an NPC that Background Life moves is checked again.',
        'bgl.standard.period_hours':'Game hours between two runs of a standard NPC. Daily NPCs run once a game day.',
        'bgl.budget.calls_per_hour':'Most Background Life model calls per real hour. 60 is about one a minute.',
        'bgl.courier.fee':'Gold the courier takes from you for each letter you send. 0 is free.',
        'bgl.courier.delay_hours':'Game hours your letter travels before the NPC receives it.',
        'bgl.courier.timeout_seconds':'Real seconds the courier may take to reach you; after that letters are sent anyway, free.',
        'bgl.courier.daily_limit':'Most letters you may send in one game day. 0 is no limit.',
        'bgl.economy':'Off: no trading. Simulate: trades are recorded only. Real: changes your save\'s gold and items and can clash with other economy mods.',
        'bgl.job':'The job an NPC works at. Miners and farmers bring back their job item; others earn gold.',
        'bgl.job_item':'What a miner or farmer brings back, by in-game name, such as Iron Ore. Empty earns gold instead.',
        'schedules.dialogue':'NPCs may agree to one-time or repeating plans when you talk to them.',
        'schedules.background':'NPCs that Background Life moves may review and adjust their plans while you are away.',
        'schedules.author':'NPCs may change routines you wrote yourself, in conversation or Background Life.',
        'schedules.notify':'Shows a notice in game when an NPC agrees to change a routine.',
        'bgl.home':'Where a moved NPC calls home, by place name. Empty uses where its trip started.',
        'bgl.needs.max_awake_hours':'Game hours a moved NPC may stay awake; after that it only sleeps, eats or goes home.',
        'bgl.trade.sell_factor':'Share of an item\'s base value an NPC gets when selling at the market.',
        'bgl.trade.buy_factor':'Times an item\'s base value an NPC pays when buying from a merchant.',
        'bgl.trade.max_value':'Most gold one sale may be worth; bigger sales are refused.',
        'bgl.trade.max_per_day':'Most gold of sales one NPC may make in a game day.',
        'bgl.anomaly.gold_delta':'If an NPC\'s gold changes more than this in a game day, its trading stops and is flagged.',
        'diary.connector_id':'Model that writes NPC diaries when their profile picks none. Empty uses the large tasks model.',
        'oghma.enabled':'NPCs use Skyrim lore articles they would know when they reply.',
        'oghma.max_articles':'Most lore articles added to one reply. More makes prompts longer.',
        'oghma.force_location':'Also adds the lore for your current location and hold, when the NPC knows it.',
        'oghma.force_race':'Also adds the lore for the NPC\'s own race, when the NPC knows it.',
        'oghma.updates.enabled':'Lore articles gain what this playthrough changed, such as finished quests and deaths.',
        'context.max_events':'Most past events an NPC sees in each reply. More makes prompts longer.',
        'context.max_tokens':'Rough size budget for past history in each reply (2000 is about 1,500 words). History length and this cap both apply; the smaller wins.',
        'context.history_mode':'Compact story (default) writes the history as one block and adds scene summaries. Line by line lists each line and adds bridging memories.',
        'context.exact_timestamps':'Adds in-game dates and times to the history. Makes prompts longer.',
        'context.rough_timestamps':'Adds rough \'how long ago\' labels to the history. Ignored while exact times are on.',
        'context.skyrim_start_date':'The in-game date your game began. Change it only for an alternate start on another date.',
        'context.hide_ambient_combat':'Leaves deaths from fights between other NPCs out of history. Kills involving you or companions stay.',
        'context.prompt_excluded_sections':'Untick a section to keep it out of NPC replies.',
        'context.prompt_excluded_items':'Item names NPCs never mention. Trades and actions still use the real items.',
        'context.prompt_excluded_locations':'Place names left out of the nearby doors and paths NPCs are told about.',
        'context.include.ambient_dialogue':'NPCs hear background lines spoken near them.',
        'context.include.book_read':'NPCs who saw you read a book know about it.',
        'context.include.npc_action':'NPCs involved and your party know what NPCs did.',
        'context.include.player_action':'NPCs involved and your party know what you did.',
        'context.include.location':'Your party knows where you have been.',
        'context.include.time_skip':'Every NPC knows when you skipped time.',
        'context.include.bgl_thought':'NPCs see thoughts they had while you were away in their history.',
        'context.include.bgl_travel':'NPCs see the trips they made while you were away in their history.',
        'context.include.bgl_diary':'NPCs see the diary entries they wrote while you were away in their history.',
        'context.include.bgl_conversation':'NPCs see talks they had with others while you were away in their history.',
        'context.include.bgl_trade':'An NPC and the merchant it traded with see that deal in their history.',
        'context.include.quest_progress':'Followers who were with you know your quest objectives and results.',
        'context.include.editor_event':'NPCs named in a history editor note know it.',
        'context.first_meeting.exchanges':'How many exchanges an NPC still treats you as someone new.',
        'context.include.nearby_items_descriptions_only':'Lists only nearby loose items that have a description.',
        'context.include.transformation_state':'Tells an NPC when it is in werewolf or vampire lord form.',
        'npc.drunk.enabled':'NPCs who drink too much alcohol talk and act drunk for a while, with a slower voice.',
        'npc.drunk.drinks':'Alcoholic drinks within the window that make an NPC drunk.',
        'npc.drunk.window_hours':'Game hours in which those drinks must be taken.',
        'npc.drunk.duration_hours':'Game hours an NPC stays drunk after its last drink.',
        'context.group_nearby_items':'Shows repeated nearby items once, with a count. Keeps prompts shorter.',
        'context.include.inventory_items_descriptions_only':'Lists only inventory items that have a description. Trades still use the full inventory.',
        'context.include.speech_tags':'Voices that support it can add a sound, such as a laugh or sigh, to replies.',
        'context.pickup_min_value':'Pickups worth less, in gold, are not recorded. 0 records all. Applies from the next load.',
        'context.record.npc_spell_casts':'Records the spells NPCs cast. Off, new NPC casts are not stored at all; your own casts still are.',
        'context.detail_events.enabled':'Master switch for the events below. Off, none of them is sent. Applies from the next load.',
        'context.detail_events.pull_lever':'You or a nearby NPC pulls a lever or a chain.',
        'context.detail_events.rotate_pillar':'You or a nearby NPC turns a puzzle pillar.',
        'context.detail_events.use_claw_door':'You try the dragon claw keyhole of a sealed Nordic door.',
        'context.detail_events.pray_shrine':'You pray at a shrine of the Divines.',
        'context.detail_events.standing_stone':'You take the blessing of a standing stone.',
        'context.detail_events.press_button':'You or a nearby NPC presses a Dwemer or Imperial button.',
        'context.detail_events.unlock_with_key':'You open a lock with a key. Picked locks are recorded either way.',
        'context.detail_events.location_discovered':'You discover a new place on the map.',
        'context.detail_events.spell_learned':'You learn a spell or gain a power.',
        'context.detail_events.disease_contracted':'You catch a disease.',
        'context.detail_events.soul_trapped':'You trap a soul in a soul gem.',
        'context.detail_events.craft_items':'What you make at a forge, workbench, alchemy lab, enchanter or cooking pot, told once you step away.',
        'context.detail_events.skill_increase':'A skill reaches a milestone level.',
        'context.detail_events.consume_item':'You eat food, drink a potion or coat a weapon with poison.',
        'context.detail_events.harvest':'You gather from plants, mushrooms and hives.',
        'context.detail_events.speech':'You talk someone round, scare them or pay them off.',
        'context.detail_events.jail':'You are jailed or escape from jail.',
        'context.detail_events.furniture':'You or a nearby NPC sit down on or get up from a chair, bench, bed or workstation.',
        'context.detail_events.skill_step':'Records a skill only at multiples of this level. 1 records every increase.',
        'context.detail_events.consume_repeat_seconds':'Eating or drinking the same item again this soon is not recorded again. 0 records every one.',
        'context.detail_events.harvest_repeat_seconds':'Gathering the same ingredient again this soon is not recorded again. 0 records every one.',
        'context.record.ignored_spells':'Spells whose casts are never recorded, such as Candlelight.',
        'location.vicinity':'Tells NPCs the place you are at, or the nearest named one.',
        'location.near_radius':'How close counts as near a place. 4096 is one outdoor cell.',
        'location.around_radius':'How far counts as around a place; beyond it only the hold is named.',
        'oghma.gameplay.enabled':'Master switch: NPCs pick up names, witnessed events and rumors as you play. Off turns off everything in this section.',
        'oghma.gameplay.knows.enabled':'NPCs who talk, travel together or bond learn each other\'s names.',
        'oghma.gameplay.knows.talk_days':'Game days two NPCs must talk before they know each other well.',
        'oghma.gameplay.knows.party_days':'Game days two NPCs must spend in your party before they know each other well.',
        'oghma.gameplay.knows.bgl_counts':'Background Life conversations between NPCs count as talking together.',
        'oghma.gameplay.facts.deaths':'A death becomes a fact known first to the killer and those who saw it.',
        'oghma.gameplay.facts.crime_murder':'Witnesses remember a murder by you and may spread it.',
        'oghma.gameplay.facts.crime_assault':'Witnesses remember an assault by you and may spread it.',
        'oghma.gameplay.facts.crime_theft':'Witnesses remember a theft by you and may spread it.',
        'oghma.gameplay.facts.crime_pickpocket':'Witnesses remember pickpocketing by you and may spread it.',
        'oghma.gameplay.facts.place_articles':'Deaths are also noted on the place where they happened, or its hold.',
        'oghma.gameplay.facts.max_per_article_day':'Most new facts recorded about one person or place in one game day.',
        'oghma.gameplay.rumors.enabled':'News spreads beyond the witnesses over game days. Off keeps it with those who saw it.',
        'oghma.gameplay.rumors.hold_days':'Game days before news reaches the hold where it happened.',
        'oghma.gameplay.rumors.faction_days':'Game days before news reaches the factions of the person it is about.',
        'oghma.gameplay.rumors.neighbour_days':'Game days before bigger news reaches the neighbouring holds.',
        'oghma.gameplay.rumors.common_days':'Game days before the biggest news reaches everyone. 0 means never.',
        'oghma.gameplay.rumors.in_prompt':'Recent rumors an NPC has heard added to its dialogue. 0 adds none; more makes prompts longer.',
        'oghma.gameplay.rumors.max_age_days':'How many game days an ordinary rumor can still be mentioned. Big rumors last as long as their size allows.',
        'oghma.gameplay.rumors.judge':'Each new rumor is checked by the decision model: would people spread it, and how big is it? Off: rumors spread by their score alone.',
        'oghma.gameplay.rumors.scanner.enabled':'At the end of each game day, your large tasks model reads the day once and suggests rumors. One call per game day.',
        'oghma.gameplay.rumors.scanner.max_per_day':'Most rumors the daily scan may suggest for one game day.',
        'oghma.gameplay.rumors.lifetime.minor':'Game days a minor rumor is told as news.',
        'oghma.gameplay.rumors.lifetime.notable':'Game days a notable rumor is told as news.',
        'oghma.gameplay.rumors.lifetime.major':'Game days a major rumor is told as news.',
        'oghma.gameplay.rumors.lifetime.legendary':'Game days a legendary rumor is told as news.',
        'oghma.gameplay.rumors.reach.minor':'How far a minor rumor travels: witnesses, hold, neighbouring holds or all of Skyrim.',
        'oghma.gameplay.rumors.reach.notable':'How far a notable rumor travels: witnesses, hold, neighbouring holds or all of Skyrim.',
        'oghma.gameplay.rumors.reach.major':'How far a major rumor travels: witnesses, hold, neighbouring holds or all of Skyrim.',
        'oghma.gameplay.rumors.reach.legendary':'How far a legendary rumor travels: witnesses, hold, neighbouring holds or all of Skyrim.',
        'oghma.gameplay.rumors.legendary_lore':'Legendary rumors stay in the lore for good after people stop telling them.',
        'oghma.gameplay.rumors.retire_after_days':'Game days after a rumor stops being told before it is deleted. 0 keeps them.',
        'oghma.gameplay.rumors.threshold.notable':'Lowest score that makes a rumor notable.',
        'oghma.gameplay.rumors.threshold.major':'Lowest score that makes a rumor major.',
        'oghma.gameplay.rumors.threshold.legendary':'Lowest score that makes a rumor legendary.',
        'oghma.gameplay.rumors.points.death':'Points when someone dies.',
        'oghma.gameplay.rumors.points.murder':'Points when you murder someone (replaces the death points).',
        'oghma.gameplay.rumors.points.crime':'Points for a witnessed theft or pickpocketing.',
        'oghma.gameplay.rumors.points.assault':'Points for a witnessed assault.',
        'oghma.gameplay.rumors.points.fight':'Points for a Background Life fight between NPCs.',
        'oghma.gameplay.rumors.points.follower':'Points when a follower joins, leaves or dies.',
        'oghma.gameplay.rumors.points.famous':'Points when a Jarl or a great faction\'s leader or officer is involved.',
        'oghma.gameplay.rumors.points.settlement':'Points when it happens in a city or town.',
        'oghma.gameplay.rumors.points.witnessed':'Points when someone saw it.',
        'oghma.gameplay.rumors.points.crowd':'Points when a crowd saw it.',
        'oghma.gameplay.rumors.points.bounty':'Points when the crime carries a bounty.',
        'oghma.gameplay.rumors.points.big_bounty':'Points when the crime carries a big bounty (replaces the bounty points).',
        'oghma.gameplay.rumors.points.extra_death':'Points for each extra death in a group of deaths.',
        'oghma.gameplay.rumors.points.dragon_kill':'Points when a dragon is slain.',
        'oghma.gameplay.rumors.points.stronger_kill':'Points when a far stronger foe is killed.',
        'oghma.gameplay.rumors.points.dragon_soul':'Points when you absorb a dragon soul.',
        'oghma.gameplay.rumors.points.shout':'Points when you shout in a city or town.',
        'oghma.gameplay.rumors.points.transform':'Points for a werewolf, werebear or vampire lord transformation.',
        'oghma.gameplay.rumors.points.reanimate':'Points when someone is raised from the dead.',
        'oghma.gameplay.rumors.points.jarl_change':'Points when a hold gets a new Jarl.',
        'oghma.gameplay.rumors.points.hold_side':'Points when a hold changes sides in the war.',
        'oghma.gameplay.rumors.crowd_size':'How many witnesses make a crowd.',
        'oghma.gameplay.rumors.bounty':'Bounty gold that makes a crime bigger news.',
        'oghma.gameplay.rumors.big_bounty':'Bounty gold that makes a crime much bigger news.',
        'oghma.gameplay.rumors.group.window_hours':'Deaths at one place within this many game hours count as one rumor.',
        'oghma.gameplay.rumors.group.min_deaths':'Deaths at one place needed to make one group rumor.',
        'oghma.gameplay.npc.learns':'Default for NPCs without their own setting: they learn from play.',
        'oghma.gameplay.npc.tracked':'Default for NPCs without their own setting: others can learn about them.',
        'oghma.gameplay.bgl.enabled':'Master switch: Background Life conversations, fights and letters teach NPCs. The switches below pick which.',
        'oghma.gameplay.bgl.facts':'A Background Life fight is recorded on each fighter: who won, who was hurt or killed.',
        'oghma.gameplay.bgl.letters':'A delivered Background Life letter is recorded on both writer and reader.',
        'oghma.gameplay.lore.enabled':'Listeners learn places and lore named in conversation.',
        'oghma.gameplay.lore.per_line':'Most places or lore listeners learn from one line. 0 turns it off.',
        'oghma.gameplay.places.discovered':'Your first visit to a place is recorded and spreads to your party and the hold.',
        'oghma.gameplay.books.enabled':'Followers learn places, people and lore from books you read.',
        'oghma.gameplay.books.topics_per_book':'Most places, people or lore followers learn from one book you read. 0 turns it off.',
        'oghma.gameplay.followers.enabled':'A follower joining or leaving your party is recorded and spreads to the party and hold.',
        'llm.background.default_connector_id':'Model for background jobs that have no model of their own. NPC chat uses the chat modes.',
        'llm.character_connector_id':'Default model for Characters & World jobs, such as biographies and NPC drafts.',
        'speech.open_mic.device_id':'Microphone the game records from, chosen in the game\'s Settings window. Empty uses the game\'s own setting, else the Windows default.',
        'speech.open_mic.noise_floor_dbfs':'Background noise level measured by the game\'s microphone calibration. Empty until calibrated.',
        'speech.open_mic.speech_level_dbfs':'Your normal speaking level measured by the game\'s microphone calibration. Empty until calibrated.',
        'conversations.enabled':'NPCs talk to one another and reply to each other in your conversations.',
        'conversations.max_turns':'How many replies NPCs add after the first line. Each costs a model call. 0 means no limit and can keep costing.',
        'conversations.background':'Nearby conversations allowed besides your own. Zero stops new ones starting.',
        'conversations.delay':'Seconds after a nearby conversation ends before another can start.',
        'conversations.volume':'Volume of other conversations, in percent, while you or your NPC are talking.',
        'conversations.next_speaker':'AI decides uses your decision model to pick who answers or to end the exchange. Fixed turn order is set once and uses no extra calls.',
        'conversations.interrupt':'Your decision model may let an NPC cut someone off mid-line, to object, correct, call out a lie or warn of danger.',
        'conversations.overlap_enabled':'Your decision model may let an NPC react over the last words of a line, such as a laugh, quick agreement or surprise.',
        'conversations.group_size':'Most NPCs in one conversation you are not part of.',
        'conversations.members':'Most NPCs who can join a conversation with you.',
        'conversations.orders':'Most companions one spoken order, such as "follow me", can reach.',
        'conversations.gap':'Seconds between spoken lines starting, across all conversations, before timing variation.',
        'conversations.variation':'Random change to line gaps and overlap length, in percent.',
        'conversations.overlap':'Percent of replies that may start before the last line ends, when allowed.',
        'conversations.overlap_ms':'Most milliseconds a reply can start before the previous line ends.',
        'conversations.voices':'Most voices playing at once, including short reactions.',
        'conversations.generations':'Replies generated at once. One gives your conversation priority.',
        'conversations.sneaking':'Stops NPC follow-ups and nearby talk while you sneak.',
        'conversations.combat':'When you enter combat, NPCs finish the current sentence and drop pending turns.',
        'conversations.connector_id':'Decision model that picks which NPC answers in group talk. Empty uses your decision model.',
        'bard.singing_voice':'Leave blank to keep the original singer. Enter an authorised ElevenLabs voice ID for conversion. Extra charges apply.',
        'bard.performer':'Overrides Only bards sing for this NPC or profile. Needs a bard music service.',
        'bard.restrict':'Only NPCs with the bard class or a bard faction sing, unless an NPC or profile overrides it.',
        'bard.autonomous':'Bards may sing during NPC conversations without being asked. May use paid credits.',
        'bard.memories':'Verses can use public details from the bard\'s introduction, including memories it chose to share.',
        'bard.cache':'Replays a saved song when the same bard and music service get the same request.',
        'bard.cooldown':'Shortest time, in seconds, before the same bard sings a new song.',
        'bard.daily_limit':'Most new songs made per day across all saves. 0 replays saved songs only. Failed attempts count.',
        'dialogue.compact_prompt_info':'Formats the information in NPC prompts with Markdown headings. Off uses tags instead.',
        'diary.auto.enabled':'Lets NPCs write automatic diary entries in every playthrough. On sends the name of the NPC and up to 30 of its lines to you to the Diary Connector of its profile (Settings > Profiles), or the global Diary model when the profile has none.',
        'diary.auto.wait':'While Auto Diary is On: a diary entry after a finished wait with the NPC in your party.',
        'diary.auto.nearby':'While Auto Diary is On: a diary entry after a finished wait or sleep with the NPC near you but not in your party.',
        'diary.prompt':'Instructions NPCs follow for an automatic diary entry. #HERIKA_NAME# is the NPC, #PLAYER_NAME# is you.',
        'oghma.updates.shadow':'Still records quest lore updates but keeps them out of NPC prompts.',
        'context.history_excluded_event_types':'Event types left out of NPC history; still recorded and remembered. Direct conversation can\'t be hidden.',
        'oghma.gameplay.shadow':'Still records gameplay knowledge on the Dynamic Oghma page but keeps it out of prompts.',
        'oghma.gameplay.knows.max_names_per_level':'Most names play adds to one level of an article; past it, only names moving up to advanced are added.',
        'oghma.gameplay.rumors.scanner.max_log_chars':'Most characters of the day\'s events the daily rumor scan reads; the most important lines are kept.',
        'oghma.gameplay.worker.batch':'Game events Dynamic Oghma reads in one batch.',
        'biography.dynamic.fields':'Profile fields dynamic profiles may update. The Backstory never changes.',
        'bgl.enabled':'Gives an NPC a background life while you are away.',
    };
    const descriptionOf = (entry) => descriptionText[entry.key] ?? entry.description;
    // What the runtime does with a setting, where its description alone is easy to misread (checked against the readers).
    const helpNotes = {
        'context.prompt_excluded_sections':'On narrator turns only Goals, Knowledge and Nearby actors apply.',
        'context.prompt_excluded_items':'Covers inventory, equipment, crosshair and nearby items.',
        'book.passages_before_comment':'A passage counts toward a comment once the game confirms it was spoken.',
        'biography.dynamic.fields':'An NPC\'s own choice comes first, then its Profile, then Global. Defaults: Personality, Occupation, Speech Style and Goals. None picked keeps only the recent-developments summary.',
        'biography.dynamic.npc_default':'An NPC follows its Profile, then NPC defaults, then Global.',
        'quest.npc_comments.chance':'NPC quest comments do not advance quests. Narrator quest comments follow their own settings.',
        'dialogue.private_thoughts.enabled':'You can also turn this on or off for one NPC or profile; that choice wins over this one.',
        'bard.singing_voice':'Conversion sends songs, including local ones, to ElevenLabs. Enable it on the music service. Extra charges apply.',
    };
    const helpNoteOf = (entry) => entry.key === 'diary.cooldown_seconds' ? diaryCooldownNote(entry) : helpNotes[entry.key];
    // Automatic NPC diary cooldown: what an attempt is, with the range the server declares for the row (its default is the row's Built-in default).
    const diaryCooldownNote = (entry) => {
        const {minimum,maximum} = entry.json_schema ?? {};
        const range = Number.isFinite(minimum) && Number.isFinite(maximum) ? ` Allowed: ${minimum} to ${maximum} seconds.` : '';
        return 'Diaries you request yourself are not affected.' + range;
    };
    // Fixed tag lists use catalog order for drafts, Save All and presets.
    const bioFieldChoices = [['personality','Personality'],['occupation','Occupation'],['speechstyle','Speech Style'],['goals','Goals'],['core','Core'],['appearance','Appearance']];
    // The tenth selectable event is followed by the overheard remark, whose chance is its own slider, in the rules table.
    const eventCommentChoices = [['mighty_kill','Dragon or far stronger foe felled'],['shout_learned','Shout learned'],['dragon_soul','Dragon soul'],
        ['level_up','Level up'],['bleedout','Bleedout'],['woke_up','Waking up'],['fast_travel_arrival','Fast travel or carriage arrival'],
        ['location_entered','Entering a named place'],['lockpick','Lockpicking'],
        ['grab_item','Grab an object']];
    // Per-event chance and cooldown: a compact table of number pairs, blank meaning the event's built-in value. The row's
    // hidden value control carries only the changed numbers as a JSON object in catalog order, as the server stores it.
    const isRuleTable = (entry) => entry.type === 'event_comment_rules';
    const ruleDefaults = (entry) => entry.json_schema?.['x-event-defaults'] ?? {};
    const ruleJson = (entry, rules) => {
        const kept = {};
        for (const event of Object.keys(ruleDefaults(entry))) {
            const rule = rules && typeof rules === 'object' ? rules[event] : null;
            if (!rule || typeof rule !== 'object') continue;
            const own = {};
            if (Number.isInteger(rule.chance) && Object.hasOwn(ruleDefaults(entry)[event],'chance')) own.chance = rule.chance;
            if (Number.isInteger(rule.cooldown_seconds)) own.cooldown_seconds = rule.cooldown_seconds;
            if (Object.keys(own).length) kept[event] = own;
        }
        return JSON.stringify(kept);
    };
    const rulesFromParts = (parts) => {
        const rules = {};
        for (const part of parts) {
            const text = part.value.trim();
            if (text === '') continue;
            const number = Number(text);
            (rules[part.dataset.ruleEvent] ??= {})[part.dataset.ruleField] = Number.isFinite(number) ? number : text;
        }
        return rules;
    };
    const fieldChoices = (entry) => entry.type === 'event_comment_type_list' ? eventCommentChoices : bioFieldChoices;
    // Prompt sections: the donor's grouped "Context Selections" cards (HerikaServer ui/global_settings.php). The options
    // are the server's own allowlist (json_schema.items.enum), so a section the registry adds later still gets a card,
    // under "Other sections". A ticked card is shown in the prompt, as in the donor; the saved value stays the list of
    // omitted sections, in allowlist order. [group title, [[key, label, what it holds]...]]; keys not offered are skipped.
    const isSectionList = (entry) => entry.type === 'prompt_section_list' && sectionKeys(entry).length > 0;
    const sectionKeys = (entry) => {
        const keys = entry.json_schema?.items?.enum;
        return Array.isArray(keys) ? [...new Set(keys.filter((key) => typeof key === 'string' && key !== ''))] : [];
    };
    const sectionCatalog = [
        ['Top-level sections',[
            ['roleplay_instructions','Roleplay instructions','The shared roleplay preamble.'],
            ['shared_roleplay_guidance','Roleplay guidance','The shared roleplay guidance from settings.'],
            ['world','World','Location, place, interior, hold, weather, date and time.'],
            ['knowledge','Knowledge','The lore selected for the prompt.'],
            ['first_meeting','First meeting','The note that the NPC and the player have only just met.'],
            ['nearby_actors','Nearby actors','The people near the NPC.'],
            ['nearby_creatures','Nearby creatures','Creatures, enemies and bodies near the player.'],
            ['nearby_items','Crosshair object','The object under the crosshair.'],
            ['adventuring_party','Adventuring party','The player\'s companions.'],
            ['points_of_interest','Points of interest','The doors and passages the game lists.'],
            ['scene_notes','Scene notes','The Director\'s scene notes for the current load.'],
            ['player_background','Player background','The background the player wrote for their own character.'],
            ['player_condition','Player condition','How the player looks, judged from the game when they spoke.'],
            ['player_identity','Player race and gear','The player\'s race, sex and visible gear, read from the game.'],
            ['player_identity.equipment','Player visible gear','What the player is visibly wearing and wielding.'],
        ]],
        ['World details',[
            ['world.location','Location','The named location.'],
            ['world.place','Place','Where the player stands relative to a place.'],
            ['world.location_look','Location look','The stored look of the place.'],
            ['world.location_about','Location description','The description written for the place on the Locations page.'],
            ['world.interior','Interior','Whether the scene is indoors.'],
            ['world.hold','Hold','The hold.'],
            ['world.weather','Weather','The weather.'],
            ['world.date','Date','The game date.'],
            ['world.time','Time of day','The game time of day.'],
        ]],
        ['Character subsections',[
            ['character.basic_summary','Basic summary','The NPC\'s short description and biography.'],
            ['character.group','Group','The group guidance of the NPC\'s profile.'],
            ['character.personality','Personality','The NPC\'s personality.'],
            ['attitude_to_player','Feelings Toward The Player','The feelings toward the player the NPC learned (Sentiments), when it weighs a group order.'],
            ['character.occupation','Occupation','The NPC\'s occupation.'],
            ['character.home','Home','The NPC\'s home, as set in Background Life.'],
            ['character.groups','Factions','The factions the game says the NPC belongs to.'],
            ['character.listener_skills','Level and skills reading','The game\'s private reading of the NPC\'s own level and skills.'],
            ['character.speech_style','Speech style','The NPC\'s speech style.'],
            ['character.goals','Goals','The NPC\'s goals.'],
            ['character.recent_developments','Recent developments','What has changed for the NPC lately, noted from its memories.'],
            ['character.middle_term_memory','Recollections','What this NPC remembers lately. Recalled memories stay.'],
            ['current_quest','Current quest','Title and briefing of an active quest the author cast the NPC in.'],
            ['quest_topics','Quest topics','Authored topics of an active quest that the NPC gives.'],
        ]],
        ['Appearance / state subsections',[
            ['character.appearance','Appearance','The NPC\'s written appearance.'],
            ['character.observed_appearance','Observed appearance','The stored look of the NPC, apart from its written appearance.'],
            ['character.in_sight','In sight','What the NPC can see from its own eyes, from the game scan of its line of sight.'],
            ['character.equipment','Stored equipment','The NPC\'s stored equipment. Already left out while a current inventory is known.'],
            ['dialogue_target.equipment','Target equipment','Equipped items the game read for the NPC the player addresses.'],
            ['inventory','Inventory','The current inventory, with its descriptions-only form.'],
            ['character.identity','Sex and race','The NPC\'s sex and race.'],
            ['character.activity','Activity','What the NPC is doing.'],
            ['character.condition','Condition','The NPC\'s health, stamina and magicka words.'],
            ['character.spells','Spells','The NPC\'s stored spells.'],
        ]],
        ['General instruction subsections',[
            ['standing_orders','Standing orders','Lasting orders the player gave the NPC that it is still carrying out.'],
            ['quest_journal','Quest journal','The player’s quest journal, tracked quests first, for a follower who was with the player.'],
            ['letter_correspondence','Letter correspondence','Letters the player and the NPC exchanged by courier and have not talked through yet.'],
            ['task_reminders','Task reminders','The author\'s open reminders for the NPC on a direct line.'],
            ['action_outcomes','Action outcomes','What the game did with the NPC\'s recent actions, and actions it named that were never carried out.'],
        ]],
        ['Nearby actor details',[
            ['nearby_actors.basic_summary','Actor summaries','The player\'s background when known to all, and nearby NPCs\' public summaries.'],
            ['nearby_actors.appearance','Actor appearance','The player\'s written description for the NPC spoken to, and nearby NPCs\' observable appearance.'],
            ['nearby_actors.equipment','Actor equipment','Nearby NPCs\' equipped items, with their descriptions.'],
            ['nearby_actors.equipment_descriptions','Actor equipment descriptions','Descriptions of nearby NPCs\' equipped items. The names stay.'],
            ['nearby_actors.identity','Actor sex and race','The sex and race of nearby actors.'],
            ['nearby_actors.current_activity','Actor states','Observed combat and other states of nearby actors.'],
            ['nearby_actors.power_awareness','Actor power awareness','How strong nearby actors look to the NPC.'],
            ['nearby_actors.factions','Actor factions','Public groups of the people near the NPC, as the Factions page shows them. Not the NPC\'s own groups.'],
            ['nearby_actors.faction_descriptions','Actor faction descriptions','Descriptions of nearby actors\' factions. Shown only with the names.'],
            ['nearby_actors.custom_state','Actor custom state','Observable details that plugins provide for nearby actors.'],
        ]],
        ['Nearby item details',[
            ['nearby_items.item_descriptions','Item descriptions','Descriptions of the crosshair object and nearby loose objects. The names stay.'],
            ['nearby_items.crosshair_description','Crosshair description','The description of the object under the crosshair. Its name stays.'],
            ['ground_items','Ground items','Loose objects lying near the NPC.'],
            ['ground_items.item_descriptions','Ground item descriptions','Descriptions of nearby loose objects. Their names stay.'],
        ]],
    ];
    const sectionInfo = new Map(sectionCatalog.flatMap(([,items]) => items.map(([key,label,text]) => [key,{label,text}])));
    // The cards of one row: catalog groups in order with the offered keys, then every other offered key.
    const sectionGroups = (entry) => {
        const offered = new Set(sectionKeys(entry));
        const groups = sectionCatalog.map(([title,items]) => [title,items.filter(([key]) => offered.has(key)).map(([key]) => key)]);
        const other = [...offered].filter((key) => !sectionInfo.has(key));
        return [...groups,['Other sections',other]].filter(([,keys]) => keys.length);
    };
    const sectionLabel = (key) => sectionInfo.get(key)?.label || key;
    // A parent can hide a fact while the child's checkbox keeps the preference for when the parent is shown.
    const sectionMask = (key, omitted) => {
        const parents = [];
        if (key.startsWith('world.')) parents.push('world');
        if (key.startsWith('nearby_actors.')) parents.push('nearby_actors');
        if (key === 'player_background') parents.push('nearby_actors', 'nearby_actors.basic_summary');
        if (key === 'nearby_actors.equipment_descriptions') parents.push('nearby_actors.equipment');
        if (key === 'nearby_actors.faction_descriptions') parents.push('nearby_actors.factions');
        if (key === 'nearby_items.crosshair_description') parents.push('nearby_items');
        if (key === 'ground_items.item_descriptions') parents.push('ground_items');
        if (key === 'nearby_items.crosshair_description' || key === 'ground_items.item_descriptions') {
            parents.push('nearby_items.item_descriptions');
        }
        return parents.find((parent) => omitted.includes(parent));
    };
    const maskText = (key, omitted) => {
        const parent = sectionMask(key, omitted);
        return parent ? `Hidden by ${sectionLabel(parent)}.` : '';
    };
    // The count above the cards; a saved key the server does not offer is named so dropping it on save is no surprise.
    const sectionSummary = (entry, omitted) => {
        const keys = sectionKeys(entry), list = Array.isArray(omitted) ? omitted : [];
        const shown = keys.filter((key) => !list.includes(key) && !sectionMask(key,list)).length;
        const unknown = list.filter((key) => !keys.includes(key));
        return `Includes ${shown} of ${keys.length} sections when available.` + (unknown.length
            ? ` Saved but not offered by this server: ${unknown.map(String).join(', ')}; removed on the next save of this row.` : '');
    };
    const isTagList = (entry) => ['name_list','spell_name_list','emotion_list','event_type_list','dynamic_biography_field_list','event_comment_type_list'].includes(entry.type);
    const isFieldList = (entry) => entry.type === 'dynamic_biography_field_list' || entry.type === 'event_comment_type_list' || isSectionList(entry);
    // A field-list box is ticked for a listed key, except a section box, which is ticked while the section is shown.
    const fieldListKeys = (entry) => isSectionList(entry) ? sectionKeys(entry) : fieldChoices(entry).map(([key]) => key);
    const fieldListTicked = (entry, value, key) => (Array.isArray(value) && value.includes(key)) !== isSectionList(entry);
    // Only offered keys are written; a saved key the server no longer offers is dropped on the row's next save.
    const fieldListJson = (entry, picked) => JSON.stringify(fieldListKeys(entry).filter((key) => Array.isArray(picked) && picked.includes(key)));
    // Prompt wording settings, edited for Global and named profiles in Prompts Manager: setting key → its prompt ID.
    // Neither Global nor profile settings list a row for them, not even a hidden one, so Prompts Manager is their only editor;
    // presets and transfers keep them server-side. A kept NPC exception still links to Prompts Manager.
    const promptWording = {'diary.prompt':'wait_npc_diary'};
    // Settings > Prompt & Rechat > Inline narration: one Global card for the NPC reply and Player speech rows, with the
    // page's own Save All, finder and guarded writes. Each list is [subheading, keys in order]. The card's section has
    // the stable id narration-inline, which old Narration, Player and Prompts Manager links open.
    const inlineNarrationGroups = [
        ['NPC replies',['dialogue.inline_narration.mode','dialogue.inline_narration.strip_npc_marks','dialogue.inline_narration.preserve_in_context']],
    ];
    const relocated = Object.fromEntries(Object.entries(promptWording).map(([key,prompt]) => [key,['Prompts Manager','tab=prompts&prompt=' + prompt]]));
    // Connector settings whose saved value 0 means "none" keep 0 as an explicit Off choice instead of an empty one.
    const zeroOff = new Set(['sentiments.connector_id','stt.connector_id','music.connector_id','memory.middle_term.llm_connector_id','bgl.llm_connector_id','quest.engine.connector_id','speech.target_connector_id','oghma.routing_connector_id']);
    // LLM connector settings drawn from the LLM connector list; the NPC voice uses the TTS list the server sends for the player voice.
    const llmChoiceKeys = new Set(['llm.background.default_connector_id','llm.background.small_connector_id','llm.background.large_connector_id','llm.decisions_connector_id','llm.character_connector_id','llm.player_respeech_connector_id','llm.player_auto_chat_connector_id','llm.director_connector_id',
        'memory.middle_term.llm_connector_id','bgl.llm_connector_id','speech.target_connector_id','oghma.routing_connector_id',
        'biography.generation.connector_id','quest.creation.connector_id','scene.classifier.connector_id','conversations.connector_id','quest.engine.connector_id','sentiments.connector_id']);
    // Decision pickers: one global decision connector (llm.decisions_connector_id) and the per-feature overrides under it.
    // They list only decision connectors: the server's list keyed by the setting, else the decision-only connectors of the
    // general LLM list (same model rule as LLMWrapper::isDecisionOnly()). A chat connector is never offered here.
    const DECISIONS_KEY = 'llm.decisions_connector_id';
    const decisionKeys = new Set([DECISIONS_KEY,'scene.classifier.connector_id','conversations.connector_id','quest.engine.connector_id','sentiments.connector_id','speech.target_connector_id','oghma.routing_connector_id']);
    const decisionOverrideKeys = ['scene.classifier.enabled','scene.classifier.connector_id','quest.engine.connector_id','speech.target_connector_id','oghma.routing_connector_id'];
    const isDecisionModel = (model) => ['typesafe/jev-router','typesafe/jev-1.13'].includes(String(model || '').trim().toLowerCase());
    const choicesFor = (entry, choices) => {
        if (decisionKeys.has(entry.key)) {
            if (!choices) return undefined;
            if (Array.isArray(choices[entry.key])) return choices[entry.key];
            return (Array.isArray(choices.llm) ? choices.llm : []).filter((item) => item?.decision_only === true || isDecisionModel(item?.model));
        }
        if (choices?.[entry.key]) return choices[entry.key];
        // The two-step chat fallback lists chat connectors only: a decision connector is never asked as chat.
        if (['llm.action_fallback_connector_id','llm.dialogue_fallback_connector_id','diary.connector_id'].includes(entry.key)) return (Array.isArray(choices?.llm) ? choices.llm : []).filter((item) => item?.decision_only !== true && !isDecisionModel(item?.model));
        if (llmChoiceKeys.has(entry.key)) return choices?.llm;
        if (entry.key === 'tts.npc_connector_id') return choices?.['player.tts_connector_id'];
        return undefined;
    };
    // The empty choice of a global connector route means "no global value": the route's own fallback applies.
    const emptyChoices = {
        'profiles.follower_profile_id':'None',
        'vision.connector_id':'Off',
        'diary.connector_id':'Use large tasks model',
        'bgl.llm_connector_id':'Use large tasks model',
        'memory.middle_term.llm_connector_id':'Use large tasks model',
        'llm.background.default_connector_id':'Not selected',
        'llm.background.small_connector_id':'Not selected',
        'llm.background.large_connector_id':'Not selected',
        'llm.decisions_connector_id':'Use Small background',
        'llm.character_connector_id':'Use default background model',
        'llm.director_connector_id':'Choose a model',
        'llm.player_respeech_connector_id':'Use small tasks model',
        'llm.player_auto_chat_connector_id':'Use small tasks model',
        'speech.target_connector_id':'Use decision model',
        'llm.action_fallback_connector_id':'Use Small background',
        'llm.dialogue_fallback_connector_id':'Not set: profiles use their own backup',
        'oghma.routing_connector_id':'Use decision model',
        'scene.classifier.connector_id':'Use decision model',
        'conversations.connector_id':'Use decision model',
        'quest.engine.connector_id':'Use decision model',
        'sentiments.connector_id':'Use decision model',
        'biography.generation.connector_id':'Use large tasks model',
        'quest.creation.connector_id':'Use large tasks model',
        'tts.npc_connector_id':'Not selected',
    };
    // Numbers whose unset value is meaningful, shown as a placeholder. A blank or invalid entry is refused; only Reset or Inherit clears one.
    const blankNumbers = {
        'speech.open_mic.margin_db':'Automatic',
        'speech.open_mic.noise_floor_dbfs':'Not calibrated',
        'speech.open_mic.speech_level_dbfs':'Not calibrated',
    };
    const providerTitle = (key, labelHtml) => `<div class="provider-head provider-title">${labelHtml}</div>`;
    const labels = {
        'scene.mood.expiry_minutes': 'Mood lasts (game minutes)',
        'scene.mood.instructions.horror': 'Horror instructions',
        'scene.mood.instructions.action': 'Action instructions',
        'scene.mood.instructions.thriller': 'Thriller instructions',
        'scene.mood.instructions.mystery': 'Mystery instructions',
        'scene.mood.instructions.romance': 'Romance instructions',
        'scene.mood.instructions.comedy': 'Comedy instructions',
        'scene.mood.instructions.chill': 'Chill (tavern, campfire) instructions',
        'scene.mood.instructions.drama': 'Drama instructions',
        'scene.mood.instructions.nsfw': 'Adult instructions',
        'llm.single_model_mode': 'Single Model Mode',
        'llm.conversation_mode': 'Chat mode',
        'speech.open_mic.enabled': 'Open mic',
        'speech.open_mic.npc_voice_policy': 'While NPCs speak',
        'speech.open_mic.end_delay_ms': 'Pause before sending',
        'speech.open_mic.min_speech_ms': 'Shortest speech',
        'speech.open_mic.margin_db': 'Voice sensitivity',
        'speech.open_mic.pause_in_combat': 'Pause in combat',
        'speech.open_mic.loudness_speech_mode': 'Whisper and shout',
        'speech.open_mic.max_per_minute': 'Lines per minute limit',
        'speech.open_mic.device_id': 'Microphone',
        'speech.open_mic.noise_floor_dbfs': 'Calibrated noise level (dBFS)',
        'speech.open_mic.speech_level_dbfs': 'Calibrated speaking level (dBFS)',
        'speech.echo_guard': 'Ignore NPC echo',
        'speech.filler_filter': 'Ignore phantom phrases',
        'llm.background.default_connector_id': 'Default background model',
        'llm.background.small_connector_id': 'Small tasks model',
        'llm.background.large_connector_id': 'Large tasks model',
        'llm.decisions_connector_id': 'Decision model',
        'llm.character_connector_id': 'Characters & World model',
        'llm.director_connector_id': 'Director model',
        'llm.player_respeech_connector_id': 'Reword my lines model',
        'llm.player_auto_chat_connector_id': 'Auto Chat model',
        'dialogue.reply_language': 'Reply language',
        'dialogue.reply_language_from_voice': 'Match voice language',
        'dialogue.roleplay_guidance': 'Roleplay guidance',
        'dialogue.emotions': 'Reply emotions',
        'diary.physical.enabled': 'Physical NPC diary',
        'diary.latest_context.enabled': 'Use latest diary entry',
        'dialogue.private_thoughts.enabled': 'Private NPC thoughts',
        'dialogue.compact_prompt_info': 'Markdown prompt headings',
        'dialogue.connector.rotate': 'Include in rotation',
        'conversations.enabled': 'NPC conversations',
        'conversations.max_turns': 'Follow-up replies',
        'conversations.background': 'Background conversations',
        'conversations.delay': 'Next conversation delay',
        'conversations.volume': 'Nearby talk volume',
        'conversations.next_speaker': 'Who speaks next',
        'conversations.interrupt': 'NPCs interrupt',
        'conversations.overlap_enabled': 'NPCs talk over',
        'conversations.group_size': 'Nearby conversation size',
        'conversations.members': 'Your conversation size',
        'conversations.orders': 'Companions per group order',
        'conversations.gap': 'Line start gap',
        'conversations.variation': 'Timing variation',
        'conversations.overlap': 'Overlap chance',
        'conversations.overlap_ms': 'Max overlap',
        'conversations.voices': 'Simultaneous voices',
        'conversations.generations': 'Concurrent AI requests',
        'conversations.sneaking': 'Quiet while sneaking',
        'conversations.combat': 'Cancel on player combat',
        'dialogue.rechat.strict_reply': 'Answer the last speaker',
        'conversations.connector_id': 'Who answers model',
        'dialogue.rechat.allow_actions': 'Actions in follow-ups',
        'sentiments.enabled': 'Sentiments',
        'sentiments.reaction_strength': 'Sentiment reaction strength',
        'sentiments.min_reaction': 'Sentiment minimum reaction',
        'sentiments.fade_days': 'Sentiment fade time',
        'sentiments.prompt_min_feeling': 'Minimum feeling shown',
        'sentiments.prompt_feelings': 'Feelings shown',
        'sentiments.evaluations_per_pass': 'Sentiment evaluations per pass',
        'sentiments.requests_per_hour': 'Sentiment requests per hour',
        'sentiments.backfill': 'Sentiment backfill',
        'sentiments.backfill_days': 'Sentiment backfill days',
        'timeline.rollback_prompt_days': 'Ask on loads older than (game days)',
        'timeline.kept_branches': 'Saved timelines per playthrough',
        'dialogue.companion_comments.chance': 'After-fight comments',
        'dialogue.event_comments.types': 'Game events to comment on',
        'dialogue.event_comments.chance': 'How often NPCs react to events',
        'dialogue.event_comments.rules': 'Per-event chance and wait',
        'dialogue.event_comments.npc_cooldown_seconds': 'Per-NPC event comment wait',
        'dialogue.interjections.chance': 'Overheard conversation remarks',
        'dialogue.unprompted.min_gap_seconds': 'Gap between unprompted lines',
        'dialogue.unprompted.max_per_10_minutes': 'Unprompted line limit',
        'dialogue.combat_barks.enabled': 'Combat callouts',
        'dialogue.combat_barks.cooldown_seconds': 'Combat callout wait',
        'dialogue.bored_event.chance': 'Idle chatter chance',
        'diary.auto.enabled': 'Auto Diary',
        'diary.auto.wait': 'Auto Diary Wait',
        'diary.auto.nearby': 'Nearby waits & sleeps',
        'diary.prompt': 'Diary prompt',
        'diary.cooldown_seconds': 'Time between diary entries',
        'dialogue.inline_narration.mode': 'NPC stage directions',
        'dialogue.inline_narration.strip_npc_marks': 'Clean up NPC emotes',
        'dialogue.inline_narration.preserve_in_context': 'Remember stage directions',
        'context.max_events': 'History length',
        'context.max_tokens': 'History size cap (tokens)',
        'context.history_mode': 'History style',
        'context.exact_timestamps': 'Exact times in history',
        'context.skyrim_start_date': 'Game start date',
        'context.rough_timestamps': 'Rough times in history',
        'context.history_excluded_event_types': 'Hidden event types',
        'context.hide_ambient_combat': 'Hide background fights',
        'context.prompt_excluded_sections': 'Prompt sections',
        'context.group_nearby_items': 'Group matching items',
        'context.include.transformation_state': 'Werewolf and vampire lord form',
        'npc.drunk.enabled': 'Drunk NPCs',
        'npc.drunk.drinks': 'Drinks to get drunk',
        'npc.drunk.window_hours': 'Drinking window (game hours)',
        'npc.drunk.duration_hours': 'Drunk for (game hours)',
        'context.include.speech_tags': 'Voice sounds',
        'context.prompt_excluded_items': 'Hidden items',
        'context.prompt_excluded_locations': 'Hidden places',
        'oghma.enabled': 'Oghma lore',
        'oghma.max_articles': 'Lore articles per reply',
        'oghma.force_location': 'Always add local lore',
        'oghma.force_race': 'Always add race lore',
        'oghma.updates.enabled': 'Lore follows your quests',
        'oghma.updates.shadow': 'World Oghma record only',
        'oghma.gameplay.enabled': 'NPCs learn from play',
        'oghma.gameplay.shadow': 'Dynamic Oghma record only',
        'oghma.gameplay.knows.enabled': 'Who knows whom',
        'oghma.gameplay.knows.talk_days': 'Days talking',
        'oghma.gameplay.knows.party_days': 'Days travelling together',
        'oghma.gameplay.knows.bgl_counts': 'Background Life conversations',
        'oghma.gameplay.knows.max_names_per_level': 'Names per article level',
        'oghma.gameplay.facts.deaths': 'Deaths',
        'oghma.gameplay.facts.crime_murder': 'Murder',
        'oghma.gameplay.facts.crime_assault': 'Assault',
        'oghma.gameplay.facts.crime_theft': 'Theft',
        'oghma.gameplay.facts.crime_pickpocket': 'Pickpocketing',
        'oghma.gameplay.facts.place_articles': 'Record on the place',
        'oghma.gameplay.facts.max_per_article_day': 'Facts per day',
        'oghma.gameplay.rumors.enabled': 'Rumors spread',
        'oghma.gameplay.rumors.hold_days': 'To the hold',
        'oghma.gameplay.rumors.faction_days': 'To their factions',
        'oghma.gameplay.rumors.neighbour_days': 'To neighbouring holds',
        'oghma.gameplay.rumors.common_days': 'To all of Skyrim',
        'oghma.gameplay.rumors.in_prompt': 'Rumors an NPC mentions',
        'oghma.gameplay.rumors.max_age_days': 'Rumor age limit (game days)',
        'oghma.gameplay.rumors.judge': 'Judge new rumors',
        'oghma.gameplay.rumors.lifetime.minor': 'Minor: days told',
        'oghma.gameplay.rumors.reach.minor': 'Minor: reach',
        'oghma.gameplay.rumors.lifetime.notable': 'Notable: days told',
        'oghma.gameplay.rumors.reach.notable': 'Notable: reach',
        'oghma.gameplay.rumors.lifetime.major': 'Major: days told',
        'oghma.gameplay.rumors.reach.major': 'Major: reach',
        'oghma.gameplay.rumors.lifetime.legendary': 'Legendary: days told',
        'oghma.gameplay.rumors.reach.legendary': 'Legendary: reach',
        'oghma.gameplay.rumors.legendary_lore': 'Legendary news becomes lore',
        'oghma.gameplay.rumors.retire_after_days': 'Delete old rumors after',
        'oghma.gameplay.rumors.threshold.notable': 'Notable from score',
        'oghma.gameplay.rumors.threshold.major': 'Major from score',
        'oghma.gameplay.rumors.threshold.legendary': 'Legendary from score',
        'oghma.gameplay.rumors.points.death': 'Death points',
        'oghma.gameplay.rumors.points.murder': 'Murder by you points',
        'oghma.gameplay.rumors.points.crime': 'Theft or pickpocketing points',
        'oghma.gameplay.rumors.points.assault': 'Assault points',
        'oghma.gameplay.rumors.points.fight': 'Background Life fight points',
        'oghma.gameplay.rumors.points.follower': 'Follower points',
        'oghma.gameplay.rumors.points.famous': 'Famous person points',
        'oghma.gameplay.rumors.points.settlement': 'Town or city points',
        'oghma.gameplay.rumors.points.witnessed': 'Witnessed points',
        'oghma.gameplay.rumors.points.crowd': 'Crowd points',
        'oghma.gameplay.rumors.crowd_size': 'Crowd size',
        'oghma.gameplay.rumors.points.bounty': 'Bounty points',
        'oghma.gameplay.rumors.points.big_bounty': 'Big bounty points',
        'oghma.gameplay.rumors.bounty': 'Bounty from',
        'oghma.gameplay.rumors.big_bounty': 'Big bounty from',
        'oghma.gameplay.rumors.group.window_hours': 'Group deaths window',
        'oghma.gameplay.rumors.group.min_deaths': 'Deaths for a group',
        'oghma.gameplay.rumors.scanner.enabled': 'Daily rumor scan',
        'oghma.gameplay.rumors.scanner.max_log_chars': 'Daily scan size',
        'oghma.gameplay.rumors.scanner.max_per_day': 'Scanned rumors per day',
        'oghma.gameplay.rumors.points.extra_death': 'Extra death points',
        'oghma.gameplay.rumors.points.dragon_kill': 'Dragon slain points',
        'oghma.gameplay.rumors.points.stronger_kill': 'Stronger foe kill points',
        'oghma.gameplay.rumors.points.dragon_soul': 'Dragon soul points',
        'oghma.gameplay.rumors.points.shout': 'Shout in town points',
        'oghma.gameplay.rumors.points.transform': 'Transformation points',
        'oghma.gameplay.rumors.points.reanimate': 'Raised dead points',
        'oghma.gameplay.rumors.points.jarl_change': 'New Jarl points',
        'oghma.gameplay.rumors.points.hold_side': 'Hold side change points',
        'oghma.gameplay.npc.learns': 'Default: NPCs learn',
        'oghma.gameplay.npc.tracked': 'Default: NPCs can be learned about',
        'oghma.gameplay.worker.batch': 'Events per batch',
        'oghma.gameplay.bgl.enabled': 'Background Life teaches NPCs',
        'oghma.gameplay.bgl.facts': 'Fight facts',
        'oghma.gameplay.bgl.letters': 'Letter facts',
        'oghma.gameplay.lore.enabled': 'Learn lore from talk',
        'oghma.gameplay.lore.per_line': 'Lore heard per line',
        'oghma.gameplay.places.discovered': 'Record places you find',
        'oghma.gameplay.books.enabled': 'Followers learn from books',
        'oghma.gameplay.books.topics_per_book': 'Topics per book',
        'oghma.gameplay.followers.enabled': 'Record party changes',
        'oghma.routing_connector_id': 'Lore lookup model',
        'memory.summary.enabled': 'Memory summaries',
        'memory.compact_scene_history': 'Short-Term Memory (Compact)',
        'memory.compact_scene_history.limit': 'Short-Term Memory scenes',
        'memory.gap_memories.limit': 'Bridging memories (line by line)',
        'memory.middle_term.enabled': 'Recollections',
        'memory.middle_term.llm_connector_id': 'Recollections model',
        'memory.middle_term.min_memories': 'Memories per refresh',
        'memory.middle_term.keep': 'Old recollections kept per NPC',
        'memory.recall.enabled': 'Recall old memories',
        'memory.recall.limit': 'Memories recalled per reply',
        'bgl.enabled': 'Background Life',
        'bgl.schedule': 'Schedule',
        'bgl.control': 'Control',
        'bgl.relation': 'Relation to you',
        'bgl.llm_connector_id': 'Background Life model',
        'bgl.llm_enabled': 'Background Life AI',
        'llm.action_fallback_connector_id': 'Actions backup (chat model)',
        'llm.dialogue_fallback_connector_id': 'Backup chat model',
        'llm.dialogue_first_text_seconds': 'Switch to backup after',
        'llm.action_fallback_always': 'Always use actions backup (testing)',
        'llm.action_option_pruning': 'Shorten action choices',
        'biography.generation.connector_id': 'Biography model',
        'quest.creation.enabled': 'AI writes new quests',
        'quest.creation.connector_id': 'Quest writing model',
        'bgl.track.max_age_hours': 'Position check, watched NPCs',
        'bgl.track.drive_max_age_hours': 'Position check, moved NPCs',
        'minime.enabled': 'Use MiniMe',
        'minime.url': 'MiniMe address',
        'dialogue.actions.family_lines': 'One prompt line per action group',
        'player.tts': 'Player TTS',
        'player.respeech': 'Player Respeech',
        'player.auto_chat': 'Auto Chat',
        'player.spectator': 'Spectator Mode',
        'player.tts_connector_id': 'Player TTS Connector',
        'player.voice_id': 'Player Voice',
        'player.tts_filter_preset': 'Player Voice Filter',
        'player.menu_voice': 'Player Dialogue-Menu Voice',
        'player.menu_voice_mode': 'Dialogue-Menu Choice Wording',
        'player.menu_voice_wait': 'Dialogue-Menu NPC Answer Timing',
        'player.menu_voice_skip_goodbye': 'Dialogue-Menu Skip Goodbye',
        'player.menu_voice_cold_wait_ms': 'Dialogue-Menu Unready Wait (ms)',
        'player.input_asterisks': 'Your *action* text',
        'player.respeech_stage_directions': 'Keep actions in your rewritten lines',
        'stt.connector_id': 'Speech recognition',
        'tts.pronunciation.rules': 'Pronunciation rules',
        'tts.filler_voices': 'Filler Lines',
        'tts.pronunciation.defaults': 'Skyrim pronunciations',
        'tts.npc_connector_id': 'NPC voice',
        'speech.target_connector_id': 'Voice targeting model',
        'decisions.enabled': 'Enable decisions',
        'decisions.confidence_floor': 'Decision confidence',
        'scene.classifier.enabled': 'Scene mood',
        'scene.classifier.connector_id': 'Scene mood model',
        'book.comments_enabled': 'Reading comments',
        'book.passages_before_comment': 'Passages between comments',
        'context.include.ambient_dialogue': 'Background speech',
        'context.include.book_read': 'Books you read',
        'context.include.npc_action': 'NPC actions',
        'context.include.player_action': 'Your actions',
        'context.include.location': 'Places you travel',
        'context.include.time_skip': 'Waiting and sleeping',
        'context.include.quest_progress': 'Quest progress',
        'context.include.bgl_thought': 'Background Life thoughts',
        'context.include.bgl_travel': 'Background Life trips',
        'context.include.bgl_diary': 'Background Life diaries',
        'context.include.bgl_conversation': 'Background Life talks',
        'context.include.bgl_trade': 'Background Life trades',
        'context.first_meeting.exchanges': 'First-meeting length',
        'context.include.nearby_items_descriptions_only': 'Only described ground items',
        'context.include.inventory_items_descriptions_only': 'Only described inventory items',
        'actions.use_soulgaze.authorized': 'Allow Soulgaze',
        'context.include.editor_event': 'Notes from the editor',
        'context.pickup_min_value': 'Record pickups worth at least (gold)',
        'context.record.npc_spell_casts': 'NPC spell casts',
        'context.detail_events.enabled': 'Record small gameplay events',
        'context.detail_events.pull_lever': 'Levers and pull chains',
        'context.detail_events.rotate_pillar': 'Puzzle pillars',
        'context.detail_events.use_claw_door': 'Dragon claw doors',
        'context.detail_events.pray_shrine': 'Praying at shrines',
        'context.detail_events.standing_stone': 'Standing stones',
        'context.detail_events.press_button': 'Buttons',
        'context.detail_events.unlock_with_key': 'Unlocking with a key',
        'context.detail_events.location_discovered': 'Discovered places',
        'context.detail_events.spell_learned': 'Learned spells and powers',
        'context.detail_events.disease_contracted': 'Diseases',
        'context.detail_events.soul_trapped': 'Trapped souls',
        'context.detail_events.craft_items': 'Crafting',
        'context.detail_events.skill_increase': 'Skill milestones',
        'context.detail_events.consume_item': 'Eating and drinking',
        'context.detail_events.harvest': 'Gathering ingredients',
        'context.detail_events.speech': 'Persuade, intimidate and bribe',
        'context.detail_events.jail': 'Jail',
        'context.detail_events.furniture': 'Furniture use',
        'context.detail_events.skill_step': 'Skill milestone every (levels)',
        'context.detail_events.consume_repeat_seconds': 'Same food or potion counts once within (seconds)',
        'context.detail_events.harvest_repeat_seconds': 'Same ingredient counts once within (seconds)',
        'context.record.ignored_spells': 'Ignored spells',
        'location.vicinity': 'Name the current place',
        'location.near_radius': 'Near distance (game units)',
        'location.around_radius': 'Surroundings distance (game units)',
        'vision.connector_id': 'Vision model',
        'vision.background.enabled': 'Background vision',
        'vision.background.interval_seconds': 'Time between descriptions',
        'vision.background.calls_per_hour': 'Descriptions per hour',
        'vision.background.subjects_per_session': 'Subjects per session',
        'vision.background.npc_refresh_hours': 'Redescribe NPCs after',
        'vision.background.location_refresh_hours': 'Redescribe places after',
        'vision.gallery.keep_images': 'Save Soulgaze pictures',
        'vision.gallery.max_megabytes': 'Gallery size limit',
        'vision.items.enabled': 'Item descriptions',
        'vision.items.calls_per_hour': 'Item pictures per hour',
        'vision.npc_portrait_style': 'NPC Portrait Style',
        'vision.portrait_appearance.mode': 'Describe NPC looks from portraits',
        'vision.portrait_appearance.calls_per_hour': 'Portrait appearances per hour',
        'vision.auto_portrait.mode': 'Auto NPC Portraits',
        'vision.auto_portrait.tool': 'Portrait Image Tool',
        'vision.auto_portrait.style': 'Portrait Art Style',
        'vision.auto_portrait.custom_prompt': 'Custom Style Prompt',
        'vision.auto_portrait.per_hour': 'Auto Portraits Per Hour',
        'perception.enabled': 'NPC sight',
        'perception.max_age_minutes': 'Sight stays current for (game minutes)',
        'perception.image.mode': 'NPC view picture',
        'perception.image.cooldown_minutes': 'View picture cooldown',
        'perception.image.calls_per_hour': 'View pictures per hour',
        'perception.notice.enabled': 'Remember notable sights',
        'biography.dynamic.enabled': 'Dynamic profiles',
        'biography.dynamic.npc_default': 'Default on for NPCs',
        'biography.dynamic.min_events': 'Events before a scheduled update',
        'biography.dynamic.min_update_events': 'Skip updates with fewer events than',
        'biography.dynamic.max_events': 'Events read per update',
        'biography.dynamic.max_event_tokens': 'Text read per update (tokens)',
        'biography.dynamic.min_interval_hours': 'Time between updates',
        'biography.dynamic.fields': 'Dynamic profile fields',
        'biography.autofill.enabled': 'Write first biographies',
        'biography.autofill.min_lines': 'Lines spoken before writing',
        'bgl.standard.period_hours': 'Time between runs',
        'bgl.auto_enroll.enabled': 'Add NPCs you know to Background Life',
        'bgl.map_reveal_all': 'Reveal all map locations',
        'bgl.auto_enroll.min_events': 'Lines before an NPC is added',
        'bgl.auto_drive.enabled': 'Let CHIM move added NPCs (experimental)',
        'bgl.auto_drive.min_events': 'Lines before CHIM may move an NPC',
        'bgl.budget.calls_per_hour': 'AI requests per hour',
        'bgl.courier.fee': 'Courier fee',
        'bgl.courier.delay_hours': 'Letter travel time',
        'bgl.courier.timeout_seconds': 'Courier wait',
        'bgl.courier.daily_limit': 'Letters per day',
        'bgl.economy': 'Economy',
        'bgl.job': 'Job',
        'bgl.job_item': 'Job item',
        'bgl.home': 'Home place',
        'bgl.needs.max_awake_hours': 'Longest time awake',
        'bgl.trade.sell_factor': 'Sale price',
        'bgl.trade.buy_factor': 'Purchase price',
        'bgl.trade.max_value': 'Largest single sale',
        'bgl.trade.max_per_day': 'Daily sales limit',
        'bgl.anomaly.gold_delta': 'Daily gold change limit',
        'quest.engine.enabled': 'Run CHIM quests',
        'quest.engine.connector_id': 'Quest progress model',
        'sentiments.connector_id': 'Sentiments Model',
        'quest.dialogue_intent.enabled': 'Quests from conversation',
        'quest.ai_progression.enabled': 'Advance quests from dialogue',
        'quest.player_only_advancement': 'Only you advance quests',
        'quest.vanilla.enabled': 'Game quest line help',
        'quest.vanilla.shadow': 'Quest lines: watch only',
        'quest.vanilla.scope': 'Quests it may run',
        'quest.vanilla.confirm': 'Ask before running a quest line',
        'quest.vanilla.max_runs_per_hour': 'Quest lines run per hour',
        'npc.silent_voice': 'Voice silent game lines',
        'bard.singing_voice': 'Singing voice (ElevenLabs)',
        'profiles.follower_profile_id': 'Follower profile',
        'bard.performer': 'Can sing',
        'bard.restrict': 'Only bards sing',
        'bard.autonomous': 'Autonomous bard songs',
        'bard.memories': 'Use memories in songs',
        'bard.cache': 'Reuse bard songs',
        'bard.cooldown': 'Wait between songs',
        'bard.daily_limit': 'New songs per day',
        'music.connector_id': 'Bard music service',
        'npc.silent_voice_scope': 'Lines to voice',
        'npc.silent_voice_cold_wait_ms': 'Unready line wait',
        'npc.silent_voice_hold_next_choice': 'Hold next choice',
        'quest.npc_comments.chance': 'Quest comments',
        'quest.npc_comments.cooldown_minutes': 'Quest comment wait',
        'interact.freetext': 'Describe your own actions',
        'interact.max_range': 'Interact reach',
        'interact.max_steps': 'Most effects per action',
        'interact.npc_reaction': 'NPC reactions',
        'interact.rate_per_minute': 'Described actions per minute',
        'dialogue.auto_greeting.enabled': 'Greet after time apart',
        'schedules.dialogue': 'Plans in conversation',
        'schedules.background': 'Plans in Background Life',
        'schedules.author': 'May change your routines',
        'schedules.notify': 'Show plan changes',
        'diary.connector_id': 'Diary model',
    };
    // Two stored switches shown as one choice. Each option is the explicit [first, second] pair it saves; the readers
    // let the first switch win. The effective choice is shown without changing a mixed or inherited stored pair.
    // The raw keys keep their own revisions, presets, import and export.
    const settingPairs = [
        {id:'context.history_timestamps',label:'History time labels',keys:['context.exact_timestamps','context.rough_timestamps'],
            description:'Off, Relative (\'About an hour ago\') or Exact in-game dates and times. Labels make prompts longer.',
            options:[['off','Off',[false,false]],['relative','Relative',[false,true]],['exact','Exact',[true,false]]]},
        // Off whenever the first switch is off; on, the second switch picks Watch only (the default) or Live.
        {id:'quest.vanilla.mode',label:'Game quest lines',keys:['quest.vanilla.enabled','quest.vanilla.shadow'],
            description:'CHIM picks lines in the game\'s own quests. Watch only logs its choice; Live runs it.',
            options:[['off','Off',[false,true]],['watch','Watch only',[true,true]],['live','Live',[true,false]]],
            choose:(first, second) => first !== true ? 0 : second === false ? 2 : 1},
    ];
    // What applies for two switch values: the pair's own chooser, else the first switch wins, then the second, else the first option.
    const pairChoice = (pair, first, second) => pair.options[pair.choose ? pair.choose(first,second) : first === true ? 2 : second === true ? 1 : 0];
    // Canonical pairs have both keys set to one option, or both unset.
    const pairCanonical = (pair, state) => {
        const [first, second] = pair.keys.map((key) => state[key]);
        if (first.present !== second.present) return false;
        return !first.present || pair.options.some(([,,values]) => first.value === values[0] && second.value === values[1]);
    };
    // Retired MiniMe settings: MiniMe is On/Off and an address. A catalog read from an older server may still
    // list these keys; they get no row anywhere, so no draft or Save All touches them. Presets and transfers keep the raw list.
    const retiredSettings = new Set(['minime.timeout_ms','minime.action_trigger']);
    // Kept in storage and read by the server, but never edited here: the legacy fallback connectors (Default background,
    // Characters & World). No row, draft, kept-exception card or Save All touches them.
    // Also the settings edited elsewhere or not by players (the reviewed hidden list): the assistant bubble, NPC-only
    // rules, the open mic microphone and calibration the game sets, test-only modes and storage caps.
    const unlistedSettings = new Set(['ui.favorite_settings','quickstart.prompt_size','dialogue.connector.rotate','llm.background.default_connector_id','llm.character_connector_id','dialogue.reply_word_target','dialogue.compact_prompt_info','speech.open_mic.device_id','speech.open_mic.noise_floor_dbfs','speech.open_mic.speech_level_dbfs','diary.prompt','dialogue.npc_roleplay_guidance','bgl.enabled','bgl.letters','bgl.auto_actions','bgl.track.hourly','bgl.dialogue_return_home','bgl.encounter.participate','bgl.encounter.initiate','bgl.encounter.lethal','bgl.encounter.loot','oghma.updates.shadow','context.history_excluded_event_types','oghma.gameplay.shadow','oghma.gameplay.knows.max_names_per_level','oghma.gameplay.rumors.scanner.max_log_chars','oghma.gameplay.worker.batch','bgl.track.max_age_hours','bgl.track.drive_max_age_hours','vision.background.interval_seconds']);
    const editable = (entry) => !retiredSettings.has(entry?.key) && !unlistedSettings.has(entry?.key);
    // Settings most players never change; Global shows them after the More settings button of their section.
    const advancedSettings = new Set(['player.respeech_stage_directions','dialogue.roleplay_guidance','dialogue.emotions','dialogue.inline_narration.strip_npc_marks','dialogue.inline_narration.preserve_in_context','dialogue.rechat.strict_reply','dialogue.rechat.allow_actions','dialogue.event_comments.rules','dialogue.event_comments.npc_cooldown_seconds','dialogue.combat_barks.cooldown_seconds','book.passages_before_comment','diary.latest_context.enabled','quest.npc_comments.cooldown_minutes','llm.dialogue_first_text_seconds','llm.action_fallback_connector_id','llm.action_fallback_always','speech.target_connector_id','decisions.confidence_floor','scene.classifier.enabled','scene.classifier.connector_id','llm.player_respeech_connector_id','llm.player_auto_chat_connector_id','oghma.routing_connector_id','bgl.llm_connector_id','quest.engine.connector_id','sentiments.connector_id','memory.middle_term.llm_connector_id','biography.generation.connector_id','quest.creation.connector_id','speech.open_mic.end_delay_ms','speech.open_mic.min_speech_ms','speech.open_mic.margin_db','speech.open_mic.max_per_minute','speech.echo_guard','speech.filler_filter','npc.silent_voice_cold_wait_ms','timeline.rollback_prompt_days','timeline.kept_branches','memory.compact_scene_history.limit','memory.gap_memories.limit','memory.middle_term.min_memories','memory.middle_term.keep','memory.recall.limit','minime.url','dialogue.actions.family_lines','biography.dynamic.min_events','biography.dynamic.min_update_events','biography.dynamic.max_events','biography.dynamic.max_event_tokens','biography.dynamic.min_interval_hours','biography.autofill.min_lines','diary.cooldown_seconds','quest.player_only_advancement','quest.vanilla.scope','quest.vanilla.max_runs_per_hour','vision.background.interval_seconds','vision.background.calls_per_hour','vision.background.subjects_per_session','vision.background.npc_refresh_hours','vision.background.location_refresh_hours','vision.gallery.max_megabytes','vision.portrait_appearance.calls_per_hour','vision.auto_portrait.custom_prompt','vision.auto_portrait.per_hour','perception.max_age_minutes','perception.image.mode','perception.image.cooldown_minutes','perception.image.calls_per_hour','interact.max_range','interact.max_steps','interact.rate_per_minute','bgl.auto_enroll.min_events','bgl.auto_drive.min_events','bgl.track.max_age_hours','bgl.track.drive_max_age_hours','bgl.standard.period_hours','bgl.budget.calls_per_hour','bgl.courier.timeout_seconds','schedules.background','bgl.needs.max_awake_hours','bgl.trade.sell_factor','bgl.trade.buy_factor','bgl.trade.max_value','bgl.trade.max_per_day','bgl.anomaly.gold_delta','oghma.max_articles','oghma.force_location','oghma.force_race','context.max_events','context.max_tokens','context.skyrim_start_date','context.prompt_excluded_items','context.prompt_excluded_locations','context.first_meeting.exchanges','context.include.nearby_items_descriptions_only','context.group_nearby_items','context.include.inventory_items_descriptions_only','context.pickup_min_value','context.record.ignored_spells','location.near_radius','location.around_radius','oghma.gameplay.knows.talk_days','oghma.gameplay.knows.party_days','oghma.gameplay.knows.bgl_counts','oghma.gameplay.facts.place_articles','oghma.gameplay.facts.max_per_article_day','oghma.gameplay.rumors.hold_days','oghma.gameplay.rumors.faction_days','oghma.gameplay.rumors.neighbour_days','oghma.gameplay.rumors.common_days','oghma.gameplay.rumors.max_age_days','oghma.gameplay.rumors.scanner.max_per_day','oghma.gameplay.rumors.lifetime.minor','oghma.gameplay.rumors.lifetime.notable','oghma.gameplay.rumors.lifetime.major','oghma.gameplay.rumors.lifetime.legendary','oghma.gameplay.rumors.reach.minor','oghma.gameplay.rumors.reach.notable','oghma.gameplay.rumors.reach.major','oghma.gameplay.rumors.reach.legendary','oghma.gameplay.rumors.retire_after_days','oghma.gameplay.rumors.threshold.notable','oghma.gameplay.rumors.threshold.major','oghma.gameplay.rumors.threshold.legendary','oghma.gameplay.rumors.points.death','oghma.gameplay.rumors.points.murder','oghma.gameplay.rumors.points.crime','oghma.gameplay.rumors.points.assault','oghma.gameplay.rumors.points.fight','oghma.gameplay.rumors.points.follower','oghma.gameplay.rumors.points.famous','oghma.gameplay.rumors.points.settlement','oghma.gameplay.rumors.points.witnessed','oghma.gameplay.rumors.points.crowd','oghma.gameplay.rumors.points.bounty','oghma.gameplay.rumors.points.big_bounty','oghma.gameplay.rumors.points.extra_death','oghma.gameplay.rumors.points.dragon_kill','oghma.gameplay.rumors.points.stronger_kill','oghma.gameplay.rumors.points.dragon_soul','oghma.gameplay.rumors.points.shout','oghma.gameplay.rumors.points.transform','oghma.gameplay.rumors.points.reanimate','oghma.gameplay.rumors.points.jarl_change','oghma.gameplay.rumors.points.hold_side','oghma.gameplay.rumors.crowd_size','oghma.gameplay.rumors.bounty','oghma.gameplay.rumors.big_bounty','oghma.gameplay.rumors.group.window_hours','oghma.gameplay.rumors.group.min_deaths','oghma.gameplay.npc.learns','oghma.gameplay.npc.tracked','oghma.gameplay.bgl.enabled','oghma.gameplay.bgl.facts','oghma.gameplay.bgl.letters','conversations.gap','conversations.variation','conversations.overlap','conversations.overlap_ms','conversations.voices','conversations.generations','conversations.orders','bard.singing_voice','vision.items.calls_per_hour','oghma.gameplay.lore.per_line','oghma.gameplay.books.topics_per_book','diary.connector_id','bgl.home','bgl.job','bgl.job_item','llm.action_option_pruning']);
    for (const key of [
        'conversations.group_size',
        'conversations.members',
        'conversations.orders',
        'conversations.gap',
        'conversations.variation',
        'conversations.overlap',
        'conversations.overlap_ms',
        'conversations.voices',
        'conversations.generations',
        'conversations.sneaking',
        'conversations.combat',
        'dialogue.rechat.strict_reply',
        'conversations.connector_id',
    ]) advancedSettings.add(key);
    // Cards of many short related rows, drawn as a compact grid (checklists and tables).
    const compactGroups = new Set(['Events NPCs learn about','Witnessed facts','Learning from Background Life','Rumor sizes','Rumor scoring']);
    // The reviewed section of a setting; an unlisted key falls back to the section of its first key segment.
    const settingTab = (entry) => {
        if (placement[entry.key]) return placement[entry.key][0];
        if (['llm','stt','music','tts','speech','decisions'].includes(entry.group)) return 'global-connectors';
        if (entry.group === 'player') return 'player';
        if (['bgl','quest'].includes(entry.group) || entry.key.startsWith('vision.background.')) return 'world';
        if (['memory','biography','minime'].includes(entry.group)) return 'context-knowledge';
        if (['context','oghma','location','vision'].includes(entry.group)) return 'context-knowledge';
        return 'prompt-rechat';
    };
    const settingGroup = (entry) => placement[entry.key]?.[1] ?? 'Other settings';
    // Capitalize display words without changing keys, acronyms or internal capitals.
    const settingLabel = (key) => {
        const label = labels[key] || key.replaceAll('_', ' ').replaceAll('.', ' · ');
        return label.replace(/(^|[\s(/-])[a-z]/g, word => word.toUpperCase());
    };
    // One element ID per setting row and scope; dotted keys become hyphens.
    const rowId = (global, key) => (global ? 'setting-global-' : 'setting-profile-') + key.replace(/[^a-z0-9]+/gi,'-');
    // Replaces both raw entries of a pair by one row entry at the place of the first one listed. The raw entry objects
    // are shared, so a saved pair updates what presets, import guards and later reads see. A lone raw key stays a row.
    const withPairs = (entries) => entries.flatMap((entry) => {
        const pair = settingPairs.find((item) => item.keys.includes(entry.key));
        const parts = pair ? pair.keys.map((key) => entries.find((item) => item.key === key)) : [];
        if (!pair || parts.some((part) => !part?.override)) return [entry];
        if (entries.find((item) => pair.keys.includes(item.key)) !== entry) return [];
        return [{key:pair.id,pair,parts,group:parts[0].group,description:pair.description,json_schema:{},
            override:{present:parts.some((part) => part.override.present)},effective:parts[0].effective}];
    });

    // Each mount owns its requests and drafts; leaving invalidates late responses.
    async function mount(container, {apiBase, apiRoot = '', uiBase, page = 'globals', toolbar: toolbarElement = null}) {
        // The page toolbar beside the title holds the save status and Save All (and global Import/Export).
        let toolbar = toolbarElement || (() => {
            const element = document.createElement('div');
            element.className = 'settings-toolbar-actions';
            container.before(element);
            return element;
        })();
        let disposed = false;
        let generation = 0;
        let drafts = [];
        let selected = null;
        let allowDeparture = false;
        let discarded = false;
        let disposeRules = null;
        let disposeStarters = null;
        let disposePresets = null;
        // Settings → Connectors (settings-connectors.js): releases its observers and picker.
        let disposeConnectors = null;
        let disposeHashLinks = null;
        let busy = false;
        let writes = 0;
        let summaryRead = 0;
        let summaryPath = null;
        let uncertainCreation = false;
        let uncertainDeletion = false;
        let uncertainCopy = false;
        let uncertainPreset = false;
        let copyDialog = null;
        let profilePageControls = () => {};
        let profileListFrozen = false;
        // A confirmed Apply stamps its profile for this tab, so an older cached copy of that profile's page can tell it is stale.
        const appliedKey = (id) => 'chimProfileSettingsApplied:' + id;
        let profileReadAt = Infinity;
        const dirty = () => busy || writes > 0 || uncertainCreation || uncertainDeletion || uncertainCopy || uncertainPreset || drafts.some((draft) => draft.changed());
        const mayLeave = () => {
            if (busy || writes || drafts.some((draft) => draft.saving())) {
                window.alert('Wait for the current save to finish.');
                return false;
            }
            if (uncertainCreation) return window.confirm('A profile creation may have completed. Check the profile list before creating another. Leave this page?');
            if (uncertainDeletion) return window.confirm('Profile deletion outcome unknown. Reload the profile list before editing or deleting again. Leave this page?');
            if (uncertainCopy) return window.confirm('Setting copy outcome unknown. Inspect destination profiles before copying again. Leave this page?');
            if (uncertainPreset) return window.confirm('Preset apply outcome unknown. Reload to check the saved settings before editing again. Leave this page?');
            return !dirty() || window.confirm('Discard unsaved settings?');
        };
        const beforeUnload = (event) => { if (!allowDeparture && dirty()) event.preventDefault(); };
        window.addEventListener('beforeunload', beforeUnload);
        const api = async (path, body, method = 'PATCH', signal) => {
            if (body) { writes++; profilePageControls(); }
            try {
                const result = await fetch(apiBase + path, {signal,cache:'no-store', headers:{Accept:'application/json',...(body ? {'Content-Type':'application/json'} : {})}, ...(body ? {method,body:JSON.stringify(body)} : {})});
                const data = await result.json();
                if (!result.ok) throw Object.assign(new Error(data.error || 'The edit could not be completed.'), {status:result.status});
                return data;
            } finally {
                if (body) { writes--; profilePageControls(); }
            }
        };
        // `off` adds an explicit Off (0) after the empty choice.
        const options = (choices, value, empty = 'Inherit', emptyValue = '', off = false) => {
            const isEmpty = value === null || value === undefined || String(value) === emptyValue;
            const isOff = off && !isEmpty && Number(value) === 0;
            const missing = !isEmpty && !isOff && !choices.some((item) => Number(item.id) === Number(value));
            return `<option value="${emptyValue}"${isEmpty ? ' selected' : ''}>${empty}</option>`
                + (off ? `<option value="0"${isOff ? ' selected' : ''}>Off</option>` : '')
                + `${missing ? `<option selected value="${escape(value)}">Missing connector</option>` : ''}` + choices.map((item) => `<option value="${Number(item.id)}"${Number(item.id) === Number(value) && !isEmpty ? ' selected' : ''}>${escape(connectorOption(item))}</option>`).join('');
        };
        const sourceLabel = source => ({
            profile:'Profile override',follower_profile:'Follower profile',npc_profile:'Assigned profile',npc_defaults:'Kept NPC exception',
            global:'Global setting',default:'Built-in default',fallback:'Built-in fallback connector',
            // The legacy fallback connectors are never named: a route the server resolves through one says so plainly.
            standard:'Standard',small_background:'Small background',large_background:'Large background',category:'Task category',llm_global:'Saved fallback',unset:'Not selected',disabled:'Disabled',
            characters:'Saved fallback',
        }[source] || source);
        const statusText = (item) => {
            if (!item) return 'Not selected';
            const source = sourceLabel(item.source);
            const origin = source;
            const name = item.connector_id === null && !cleanText(item.label) ? 'Not selected' : connectorTitle(item);
            return `${name} · ${origin} · ${item.readiness?.message || ''}`;
        };
        // Saved summaries refresh independently so a successful write never discards another draft.
        const refreshSummary = async () => {
            const sequence = ++summaryRead;
            const token = generation;
            try {
                const latest = await api(summaryPath);
                if (disposed || sequence !== summaryRead || token !== generation) return;
                for (const element of container.querySelectorAll('[data-summary]')) {
                    const key = element.dataset.summary;
                    const item = latest.connectors?.[key] ?? latest.llm_routing?.conversation?.[key]
                        ?? latest.llm_routing?.background?.[key] ?? latest.llm_routing?.memory?.[key];
                    element.textContent = statusText(item);
                }
            } catch {
                if (!disposed && token === generation) {
                    for (const element of container.querySelectorAll('[data-summary]')) {
                        element.textContent = 'Saved status could not be refreshed. Reload to check.';
                    }
                }
            }
        };
        // Global connector selects inherit through their empty choice, except those whose explicit 0 means Off (STT, music).
        // A route that also has no default (Recollections, Background Life, Quest Engine) offers both: empty inherits its fallback and 0 is Off.
        const offAndInherit = (entry) => zeroOff.has(entry.key) && (entry.default === null || entry.default === undefined);
        const inheritsByEmpty = (entry, choices, global) => Boolean(global && choices && (!zeroOff.has(entry.key) || offAndInherit(entry)));
        const choiceLabel = (choices, value) => {
            const item = choices?.find((choice) => Number(choice.id) === Number(value));
            return item ? connectorTitle(item) : 'Missing connector';
        };
        // A short, readable value: On/Off, enum names, connector labels, and explicit blank and zero values.
        const display = (entry, value, choices = null, full = false) => {
            const schema = entry.json_schema || {};
            if (value === null || value === undefined) return choices ? (emptyChoices[entry.key] || 'Not selected') : (blankNumbers[entry.key] || 'Not set');
            if (typeof value === 'boolean') return value ? 'On' : 'Off';
            if (entry.unit === 'percent' && typeof value === 'number') return value + '%';
            if (choices) return zeroOff.has(entry.key) && Number(value) === 0 ? 'Off' : choiceLabel(decisionKeys.has(entry.key) ? llmCatalog : choices,value);
            if (schema.enum) {
                const index = schema.enum.indexOf(value);
                if (index >= 0) return String(schema.enumNames?.[index] ?? value);
            }
            if (isSectionList(entry) && Array.isArray(value)) {
                const omitted = value.filter((key) => typeof key === 'string');
                if (!omitted.length) return 'All sections shown';
                const text = 'Omits ' + omitted.map(sectionLabel).join(', ');
                return !full && text.length > 80 ? text.slice(0,79) + '…' : text;
            }
            if (isRuleTable(entry)) {
                const changed = value && typeof value === 'object' ? Object.keys(value).length : 0;
                return changed ? `${changed} event${changed === 1 ? '' : 's'} changed` : 'Built-in values';
            }
            if (isFieldList(entry) && Array.isArray(value)) {
                if (value.length) return fieldChoices(entry).filter(([key]) => value.includes(key)).map(([,title]) => title).join(', ') || 'Unknown fields';
                return entry.type === 'event_comment_type_list' ? 'None' : 'None: recent developments only';
            }
            if (value === '') return 'Blank';
            const text = typeof value === 'string' ? value : JSON.stringify(value);
            return !full && text.length > 80 ? text.slice(0,79) + '…' : text;
        };
        const emptyLabel = (entry, choices) => emptyChoices[entry.key]
            || 'Built-in default' + (entry.default === null || entry.default === undefined ? '' : ' (' + display(entry,entry.default,choices) + ')');
        const input = (entry, value, choices, id, describedBy) => {
            const schema = entry.json_schema;
            const attributes = `name="value" id="${id}" aria-describedby="${describedBy}"`;
            if (choices && decisionKeys.has(entry.key)) return `<select ${attributes}>${decisionOptions(entry,choices,value)}</select>`;
            if (choices) return `<select ${attributes}>${zeroOff.has(entry.key) && !offAndInherit(entry)
                ? options(choices,value,'Off','0') : options(choices,value,escape(emptyLabel(entry,choices)),'',offAndInherit(entry))}</select>`;
            if (schema.enum) return `<select ${attributes}>${schema.enum.map((item,index) => `<option value="${escape(item)}"${item === value ? ' selected' : ''}>${escape(schema.enumNames?.[index] || item)}</option>`).join('')}</select>`;
            if (schema.type === 'boolean') return `<input type="checkbox" ${attributes} value="true"${value === true ? ' checked' : ''}>`;
            if (['integer','number'].includes(schema.type)) return `<input ${attributes} type="number"${blankNumbers[entry.key] ? ` placeholder="${escape(blankNumbers[entry.key])}"` : ''} step="${schema.type === 'integer' ? '1' : 'any'}"${schema.minimum !== undefined && schema.minimum !== null ? ` min="${schema.minimum}"` : ''}${schema.maximum !== undefined && schema.maximum !== null ? ` max="${schema.maximum}"` : ''} value="${escape(value)}">`;
            if (isSectionList(entry)) {
                const omitted = Array.isArray(value) ? value : [];
                const card = (key) => {
                    const info = sectionInfo.get(key), boxId = `${id}-part-${key.replace(/[^a-z0-9_-]+/gi,'-')}`;
                    const mask = maskText(key,omitted);
                    return `<label class="prompt-context-card" for="${boxId}"><input type="checkbox" id="${boxId}" data-value-part value="${escape(key)}" aria-describedby="${boxId}-desc ${boxId}-mask"${fieldListTicked(entry,omitted,key) ? ' checked' : ''}>`
                        + `<span><span class="prompt-context-label">${escape(info?.label || key)}</span>`
                        + `<span class="prompt-context-desc" id="${boxId}-desc">${escape(info?.text || 'A prompt section this server offers.')}</span>`
                        + `<span class="prompt-context-desc" id="${boxId}-mask" data-section-mask${mask ? '' : ' hidden'}>${escape(mask)}</span></span></label>`;
                };
                return `<input type="hidden" ${attributes} value="${escape(fieldListJson(entry,omitted))}">`
                    + `<div class="prompt-context-wrap" role="group" aria-label="${escape(settingLabel(entry.key))}: ticked sections are shown" aria-describedby="${describedBy}" data-field-list data-section-list>`
                    + `<span class="prompt-context-summary" data-section-summary>${escape(sectionSummary(entry,omitted))}</span>`
                    + sectionGroups(entry).map(([title,keys]) => `<fieldset class="prompt-context-group"><legend class="prompt-context-title">${escape(title)}</legend>`
                        + `<span class="prompt-context-grid">${keys.map(card).join('')}</span></fieldset>`).join('')
                    + '</div>';
            }
            if (isRuleTable(entry)) {
                const rules = value && typeof value === 'object' ? value : {};
                const cell = (event, field, own, fallback, label, max) => `<input type="number" min="0" max="${max}" step="1" data-value-part`
                    + ` data-rule-event="${escape(event)}" data-rule-field="${field}" placeholder="${escape(String(fallback))}"`
                    + ` aria-label="${escape(label)}" value="${Number.isInteger(own) ? own : ''}">`;
                return `<input type="hidden" ${attributes} value="${escape(ruleJson(entry,rules))}">`
                    + `<table class="setting-rule-table" aria-describedby="${describedBy}" data-rule-table><thead><tr><th scope="col">Event</th>`
                    + '<th scope="col">How often</th><th scope="col">Wait after</th></tr></thead><tbody>'
                    + Object.entries(ruleDefaults(entry)).map(([event,row]) => `<tr><th scope="row" data-event-title>${escape(row.label)}</th>`
                        + (row.chance === undefined ? '<td>Own slider</td>'
                            : `<td>${cell(event,'chance',rules[event]?.chance,row.chance,row.label + ' chance, blank for ' + row.chance,100)}</td>`)
                        + `<td>${cell(event,'cooldown_seconds',rules[event]?.cooldown_seconds,row.cooldown_seconds,row.label + ' cooldown in seconds, blank for ' + row.cooldown_seconds,86400)}</td></tr>`).join('')
                    + '</tbody></table>';
            }
            if (isTagList(entry)) {
                const items = isFieldList(entry) ? fieldListJson(entry,value) : JSON.stringify(value ?? []);
                return `<input type="hidden" ${attributes} value="${escape(items)}">`;
            }
            if (schema.type === 'array' || entry.type === 'multiline_text') return `<textarea ${attributes} rows="4">${escape(schema.type === 'array' ? JSON.stringify(value,null,2) : value)}</textarea>`;
            return `<input ${attributes} value="${escape(value)}">`;
        };
        // A parent changes the rendered state without rewriting any of its children's saved preferences.
        const refreshSectionCards = (form, entry, value) => {
            const summary = form.querySelector('[data-section-summary]');
            if (!summary) return;
            const omitted = Array.isArray(value) ? value : [];
            summary.textContent = sectionSummary(entry,omitted);
            for (const box of form.querySelectorAll('[data-value-part]')) {
                const note = box.closest('label').querySelector('[data-section-mask]');
                note.textContent = maskText(box.value,omitted);
                note.hidden = !note.textContent;
            }
        };
        // Places a value in a row's control without making it a draft by itself.
        const setControl = (form, entry, value) => {
            const control = form.elements.value;
            control.dispatchEvent(new Event('settings-reset'));
            if (isRuleTable(entry)) {
                const rules = value && typeof value === 'object' ? value : {};
                for (const part of form.querySelectorAll('[data-value-part]')) {
                    part.dispatchEvent(new Event('settings-reset'));
                    const own = rules[part.dataset.ruleEvent]?.[part.dataset.ruleField];
                    part.value = Number.isInteger(own) ? String(own) : '';
                }
                control.value = ruleJson(entry,rules);
                return;
            }
            if (isTagList(entry)) {
                control.value = isFieldList(entry) ? fieldListJson(entry,value) : JSON.stringify(value ?? []);
                return;
            }
            if (isSectionList(entry)) {
                for (const box of form.querySelectorAll('[data-value-part]')) box.checked = fieldListTicked(entry,value,box.value);
                control.value = fieldListJson(entry,value);
                refreshSectionCards(form,entry,value);
                return;
            }
            if (control.type === 'checkbox') { control.checked = value === true; return; }
            const text = value === null || value === undefined ? '' : entry.json_schema.type === 'array' ? JSON.stringify(value,null,2) : String(value);
            if (control.tagName === 'SELECT' && text !== '' && ![...control.options].some((option) => option.value === text)) {
                control.add(new Option(decisionKeys.has(entry.key) ? strayLabel(text) : 'Missing connector', text));
            }
            control.value = text;
            if (decisionKeys.has(entry.key)) decisionState(form);
        };
        // Save All shows how many rows hold unsaved drafts.
        const syncSaveAll = () => {
            const button = toolbar.querySelector('[data-save-all]');
            if (!button) return;
            const count = drafts.filter((draft) => draft.changed()).length;
            button.textContent = count ? `Save All (${count})` : 'Save All';
            // An unsaved change in a closed More settings stays in view: its section opens.
            for (const row of container.querySelectorAll('[data-more-unit]:not(.is-more-open) .setting-row.is-advanced.is-dirty')) openMore(row.closest('[data-more-unit]'),true);
            // Tells the Context tab's prompt preview that a draft changed or was saved.
            container.dispatchEvent(new CustomEvent('chim-settings-drafts'));
            for (const box of container.querySelectorAll('[data-decision-overrides]')) {
                const set = [...box.querySelectorAll('form[data-key] input[name="mode"]')].filter((mode) => mode.value === 'override').length;
                box.querySelector('[data-overrides-count]').textContent = set ? ` (${set} set)` : '';
            }
        };
        // Register one guarded write without making unrelated controls part of its payload.
        // Writes run only from Save All; `view` repaints the row's own state after every change.
        const bind = (form, save, initiallyDirty = false, view = () => {}) => {
            const controls = [...form.querySelectorAll('input,select,textarea')];
            const valueOf = (control) => control.type === 'checkbox' ? String(control.checked) : control.value;
            // A field-list row's checkboxes are parts of its value control and follow it.
            const isValue = (control) => control.name === 'value' || control.hasAttribute('data-value-part');
            const snapshot = () => {
                const inheriting = form.elements.namedItem('mode')?.value === 'inherit';
                return JSON.stringify(controls.map((control) => inheriting && isValue(control) ? null : valueOf(control)));
            };
            let saved = initiallyDirty ? null : snapshot();
            let pending = false;
            let uncertain = false;
            // A custom wait can be invalid while its sparse stored field is still blank.
            const hasRuleTable = form.hasAttribute('data-key') && form.querySelector('[data-rule-table]') !== null;
            const invalidNumber = () => hasRuleTable && form.elements.mode?.value !== 'inherit'
                && form.querySelector('.sc-amount[aria-invalid=true], [data-rule-field]:invalid');
            const changed = () => pending || uncertain || snapshot() !== saved || Boolean(invalidNumber());
            const status = form.querySelector('[data-status]');
            const refresh = () => {
                // Global rows edit directly; a profile row's value is only editable while it overrides.
                const inherit = form.elements.namedItem('mode')?.value === 'inherit' && form.dataset.scope !== 'global';
                for (const control of controls) control.disabled = pending || (inherit && isValue(control));
                form.classList.toggle('is-dirty', changed());
                view(pending);
                form.refreshControls?.();
                syncSaveAll();
            };
            const write = async () => {
                if (pending || uncertain) return false;
                if (!changed()) return true;
                const invalid = invalidNumber() || form.querySelector('.sc-amount:invalid');
                if (invalid && form.elements.mode?.value !== 'inherit') {
                    status.textContent = invalid.validationMessage || 'Correct the custom wait or reset the event before saving.';
                    return false;
                }
                pending = true;
                refresh();
                status.textContent = 'Saving…';
                try {
                    await save();
                    if (disposed) return false;
                    saved = snapshot();
                    status.textContent = 'Saved.';
                    await refreshSummary();
                    return true;
                } catch (error) {
                    uncertain = !error.status || error.status >= 500;
                    status.textContent = uncertain ? `${error.settingsPartial ? 'One imported value was saved. ' : ''}Save outcome unknown. Copy your draft, then reload to check saved values. No automatic retry.`
                        // A revision conflict: someone saved this value after the page read it, so nothing was written.
                        : error.status === 409 ? error.settingsPartial
                            ? 'One imported value was saved. Another changed elsewhere after the page was read. Copy the remaining draft, then reload.'
                            : 'Not saved: this value changed elsewhere after the page was read. Your draft is kept; copy it, then reload to see the saved value.'
                        : `${error.settingsPartial ? 'One imported value was saved. ' : ''}${error.message} Your draft is kept.`;
                    return false;
                } finally {
                    pending = false;
                    if (!disposed) refresh();
                    profilePageControls();
                }
            };
            const draft = {changed,write,saving:() => pending,uncertain:() => uncertain,snapshot,form,refresh};
            drafts.push(draft);
            // A display unit or an unfinished tag is not a separate saved preference.
            const onEdit = event => { if (controls.includes(event.target)) refresh(); };
            form.addEventListener('input',onEdit);
            form.addEventListener('change',onEdit);
            // Enter never writes one row on its own; Save All is the only write path.
            form.addEventListener('submit', (event) => event.preventDefault());
            refresh();
            return draft;
        };
        // Words of a named profile's row: a profile stores only its differences from Global.
        const rowWords = {tag:'Override',tagTitle:'Saved or staged override on this profile',clear:'Use Global',set:'Add override',
            clearLabel:(label) => `Remove this profile's override of ${label} and use Global`,setLabel:(label) => `Add an override of ${label} for this profile`,
            listed:'Override',empty:'No differences from Global in this category. Choose Add override to set one.'};
        // One compact row: label | control with scope tag and actions | description and status.
        const renderSetting = (entry, choices, tab, global = false) => {
            const id = rowId(global,entry.key), label = escape(settingLabel(entry.key));
            const present = entry.override.present;
            const value = present && entry.override.valid !== false ? entry.override.value
                : inheritsByEmpty(entry,choices,global) ? null : entry.effective.value;
            const wide = entry.json_schema.type === 'array' || isRuleTable(entry) || entry.type === 'multiline_text';
            const sections = isSectionList(entry);
            // Raw keys and card labels let the finder reach the cards row by any section it lists.
            const findKeys = sections ? [entry.key,...sectionKeys(entry),...sectionKeys(entry).map(sectionLabel)].join(' ') : '';
            const check = entry.json_schema.type === 'boolean' && !choices && !entry.json_schema.enum;
            const decisionPicker = Boolean(choices) && decisionKeys.has(entry.key);
            const actions = global
                ? `<button type="button" class="setting-action" data-reset aria-label="Reset ${label} to its built-in default">Reset to default</button>`
                : `<button type="button" class="setting-action" data-inherit aria-label="${rowWords.clearLabel(label)}">${rowWords.clear}</button>`
                    + `<button type="button" class="setting-action" data-override aria-label="${rowWords.setLabel(label)}">${rowWords.set}</button>`;
            // Donor shapes: a Global row is a ui/global_settings.php .provider-card (title | control | help); a profile row is
            // an override_editor.php .prof-ovr-inline-item (name, description and inherited value | override controls).
            return `
            <form class="setting-row ${global ? 'provider-card' : 'prof-ovr-inline-item'}${wide ? ' is-wide' : ''}${sections ? ' is-section-list' : ''}${advancedSettings.has(entry.key) ? ' is-advanced' : ''}" data-key="${escape(entry.key)}"${sections ? ` data-find-keys="${escape(findKeys)}"` : ''} data-category="${tab}" data-scope="${global ? 'global' : 'profile'}">
                <input type="hidden" name="mode" value="${present ? 'override' : 'inherit'}">
                ${providerTitle(entry.key,`<label class="setting-label" for="${id}">${label}</label>`)}
                <div class="setting-control${global ? ' provider-body' : ''}">
                    ${global ? '' : '<span class="setting-inherited" data-inherited></span>'}
                    <span class="setting-value${check ? ' is-check' : ''}" data-value>${input(entry,value,choices,id,`${decisionPicker ? id + '-decision ' : ''}${id}-desc ${id}-status`)}</span>
                    <span class="setting-tag" data-tag title="${global ? 'Saved Global value' : rowWords.tagTitle}">${global ? 'Global' : rowWords.tag}</span>
                    <span class="setting-actions" data-actions>${actions}</span>
                </div>
                <div class="setting-help provider-help">
                    ${decisionPicker ? `<p class="setting-summary setting-decision-status" id="${id}-decision" data-decision-status hidden></p>` : ''}
                    <p class="setting-desc" id="${id}-desc">${escape(descriptionOf(entry))}${helpNoteOf(entry) ? ` <span class="setting-note" data-help-note>${escape(helpNoteOf(entry))}</span>` : ''}</p>
                    ${global ? `<p class="setting-default" data-default-note>Built-in default: ${escape(display(entry,entry.default,choices))}</p>`
                        : '<p class="setting-next" data-next-inherited></p>'}
                    <p class="setting-status" id="${id}-status" role="status" data-status>${entry.override.valid === false ? 'Stored override is invalid. Choose a valid value or inherit.' : ''}</p>
                </div>
            </form>`;
        };
        // One paired row: the choice select, the scope tag and actions of an ordinary row, a Mixed note, and one hidden
        // [data-key] target per raw key so Import Settings still finds and stages each key on its own.
        const renderPair = (entry, tab, global) => {
            const {pair, parts} = entry;
            const id = rowId(global,entry.key), label = escape(pair.label);
            const present = parts.some((part) => part.override.present);
            const invalid = parts.some((part) => part.override.present && part.override.valid === false);
            const actions = global
                ? `<button type="button" class="setting-action" data-reset aria-label="Reset ${label} to its built-in default">Reset to default</button>`
                : `<button type="button" class="setting-action" data-inherit aria-label="${rowWords.clearLabel(label)}">${rowWords.clear}</button>`
                    + `<button type="button" class="setting-action" data-override aria-label="${rowWords.setLabel(label)}">${rowWords.set}</button>`;
            const findKeys = [entry.key,...pair.keys,...pair.keys.map(settingLabel)].join(' ');
            return `
            <form class="setting-row setting-pair ${global ? 'provider-card' : 'prof-ovr-inline-item'}${pair.keys.every((key) => advancedSettings.has(key)) ? ' is-advanced' : ''}" data-key="${escape(entry.key)}" data-pair="${escape(entry.key)}" data-find-keys="${escape(findKeys)}" data-category="${tab}" data-scope="${global ? 'global' : 'profile'}">
                <input type="hidden" name="mode" value="${present ? 'override' : 'inherit'}">
                <input type="hidden" name="pair_state" value="">
                ${providerTitle(entry.key,`<label class="setting-label" for="${id}">${label}</label>`)}
                <div class="setting-control${global ? ' provider-body' : ''}">
                    ${global ? '' : '<span class="setting-inherited" data-inherited></span>'}
                    <span class="setting-value" data-value><select name="value" id="${id}" aria-describedby="${id}-desc ${id}-mixed ${id}-status"></select></span>
                    <span class="setting-tag" data-tag title="${global ? 'Saved Global value' : rowWords.tagTitle}">${global ? 'Global' : rowWords.tag}</span>
                    <span class="setting-actions" data-actions>${actions}</span>
                </div>
                <div class="setting-help provider-help">
                    <p class="setting-desc" id="${id}-desc">${escape(pair.description)}</p>
                    ${global ? `<p class="setting-default" data-default-note>Built-in default: ${escape(pairChoice(pair,parts[0].default,parts[1].default)[1])}</p>`
                        : '<p class="setting-next" data-next-inherited></p>'}
                    <p class="setting-next setting-pair-note" id="${id}-mixed" data-pair-note hidden></p>
                    <p class="setting-status" id="${id}-status" role="status" data-status>${invalid ? 'A stored value is invalid. Choose an option or ' + (global ? 'Reset' : 'inherit') + '.' : ''}</p>
                </div>
                ${parts.map((part) => `<span hidden data-key="${escape(part.key)}" data-pair-part="${escape(part.key)}"></span>`).join('')}
            </form>`;
        };
        // Choices each rendered global row was drawn with, so wiring can reuse them.
        const rowChoices = new Map();
        // The general LLM list, only to name a stored connector a decision picker does not offer.
        let llmCatalog = [];
        const strayLabel = (text) => {
            const item = llmCatalog.find((choice) => String(Number(choice?.id)) === text);
            return item ? `${connectorTitle(item)} · not a decision model` : 'Missing connector';
        };
        // A decision picker: the empty choice (Off, or the route it inherits), Quest Engine's explicit Off, and the decision model
        // connectors only. A stored ID the list lacks stays selected as it is, so nothing is replaced or saved.
        const decisionOptions = (entry, choices, value) => {
            const oldOff = zeroOff.has(entry.key) && !offAndInherit(entry);
            const text = value === null || value === undefined ? (oldOff ? '0' : '') : String(value);
            const first = oldOff ? `<option value="0"${text === '0' ? ' selected' : ''}>Off</option>`
                : `<option value=""${text === '' ? ' selected' : ''}>${escape(emptyLabel(entry,choices))}</option>`
                    + (offAndInherit(entry) ? `<option value="0"${text === '0' ? ' selected' : ''}>Off</option>` : '');
            const known = (id) => choices.some((item) => String(Number(item.id)) === id);
            const stray = text !== '' && text !== '0' && !known(text) ? `<option selected value="${escape(text)}">${escape(strayLabel(text))}</option>` : '';
            return first + stray + choices.map((item) => `<option value="${Number(item.id)}"${String(Number(item.id)) === text ? ' selected' : ''}>${escape(connectorOption(item))}</option>`).join('');
        };
        // A stored or staged ID that is not a listed decision connector asks for one; the value itself is left as it is.
        const decisionState = (form) => {
            const note = form.querySelector('[data-decision-status]'), control = form.elements.value;
            if (!note || !control) return;
            const choices = rowChoices.get(control.id) || [];
            const text = control.value;
            const stray = text !== '' && text !== '0' && !choices.some((item) => String(Number(item.id)) === text);
            note.textContent = stray ? 'Choose a decision connector or clear this selection.' : '';
            note.hidden = !note.textContent;
            if (stray) control.setAttribute('aria-invalid','true'); else control.removeAttribute('aria-invalid');
        };
        const renderRow = (entry, choices, tab, global = false) => {
            rowChoices.set(rowId(global,entry.key),choices || null);
            return entry.pair ? renderPair(entry,tab,global) : renderSetting(entry,choices,tab,global);
        };
        // Global NPC diaries card: what the Global cooldown row drives, and where the wording (Global and named-profile),
        // per-NPC and named-profile diary controls are owned. Links only: nothing here edits or moves them.
        const diaryGroupNote = () => {
            const link = (query, text) => `<a data-settings-destination href="${escape(uiBase)}/configuration?${escape(query)}">${escape(text)}</a>`;
            return `<div class="settings-note settings-diary-help" data-diary-help>
                <p>With Auto Diary On, an NPC may write one diary entry after an uninterrupted wait in your party (Auto Diary Wait) or a wait or sleep it is near (Nearby waits & sleeps), with its profile's diary model. Each profile and NPC can set its own. Time between diary entries sets how often. Elsewhere:</p>
                <ul>
                    <li>Automatic NPC diary prompt, the Global wording and each named profile’s own, with a preview: ${link('tab=prompts&prompt=wait_npc_diary','Prompts Manager')}.</li>
                    <li>Auto Diary for one NPC: ${link('tab=npc','NPCs')} → Edit NPC → General → Auto diary.</li>
                    <li>Auto Diary for all NPCs of one profile: ${link('tab=profiles','Profiles')}.</li>
                    <li>Diary Connector, and Include Latest Diary Entry (named profiles only): ${link('tab=profiles','Profiles')}.</li>
                    <li>Player diary: ${link('tab=player','Player')}.</li>
                </ul></div>`;
        };
        // Global Drunk NPCs card: the card's own note, then where the drunk prompt is edited (the npc_drunk wording).
        const drunkGroupNote = () => `<p class="settings-note">${escape(groupNotes['Drunk NPCs'])} What a drunk NPC is told about itself: <a data-settings-destination href="${escape(uiBase)}/configuration?tab=prompts&amp;prompt=npc_drunk">Prompts Manager</a>.</p>`;
        // Restrained cards in the reviewed group order of one section; rows keep the reviewed key order.
        // `custom` supplies the whole body of a card with its own layout (the Connectors chat and task cards).
        const groupCards = (entries, render, prefix, tab, custom = {}) => {
            const rank = (key) => { const index = placementOrder.indexOf(key); return index < 0 ? Infinity : index; };
            const order = groupOrder[tab] || [];
            const groups = [...new Set([...order.filter((group) => custom[group]), ...entries.map(settingGroup)])]
                .sort((a,b) => (order.includes(a) ? order.indexOf(a) : order.length) - (order.includes(b) ? order.indexOf(b) : order.length));
            // Global cards are donor .content-section boxes (ui/global_settings.php), two-column .connector-section ones under
            // Global Connectors; profile cards are override_editor.php .prof-ovr-category boxes.
            const profile = prefix.startsWith('profile-');
            const cardClass = profile ? 'settings-group prof-ovr-category' : 'settings-group content-section' + (tab === 'global-connectors' ? ' connector-section' : '');
            const sections = profile ? [] : groupSections[tab] ?? [];
            const sectionOf = (group) => sections.find(([,members]) => members.includes(group))?.[0];
            const cards = groups.map((group) => {
                // Preserve the original Quests fragment when the group is renamed.
                const anchor = group === 'CHIM Quests' ? 'Quests' : group;
                const id = 'group-' + prefix + '-' + String(anchor).replace(/[^a-z0-9]+/gi,'-');
                const heading = escape(groupTitles[group] ?? group);
                // Inside a section the card's name is a subheading, hidden when it only repeats the section's name.
                const section = sectionOf(group);
                const title = profile ? `<h3 class="settings-group-title prof-ovr-category-title" id="${id}">${heading}</h3>`
                    : section ? `<h3 class="settings-group-title${section === (groupTitles[group] ?? group) ? ' is-repeat' : ''}" id="${id}">${heading}</h3>`
                    : `<h2 class="settings-group-title" id="${id}">${heading}</h2>`;
                const note = !profile && group === 'NPC diaries' ? diaryGroupNote()
                    : !profile && group === 'Drunk NPCs' ? drunkGroupNote()
                    : groupNotes[group] ? `<p class="settings-note">${escape(groupNotes[group])}</p>` : '';
                // Allow actions during Rechat is profile-only, so the Global Rechat card points to where it is set.
                const profileHint = !profile && group === 'NPC conversations'
                    ? `<p class="settings-note" data-rechat-actions-hint>Actions in follow-ups are set per profile on the <a data-settings-destination href="${escape(uiBase)}/configuration?tab=profiles">Profiles</a> page.</p>` : '';
                const groupEntries = custom[group] ? [] : entries.filter((entry) => settingGroup(entry) === group).sort((a,b) => rank(a.key) - rank(b.key));
                // Global Context Selections: a link before the long checkbox grid jumps to the card's other rows under
                // a Context options heading. Profile cards hide unlisted rows one by one, so they keep the plain list.
                const grid = !profile && group === 'Prompt sections' ? groupEntries.filter(isSectionList) : [];
                const others = groupEntries.filter((entry) => !grid.includes(entry));
                const rows = custom[group] ?? (grid.length && others.length
                    ? `<a class="settings-skip-link" href="#${id}-options">Skip to Context options</a>${grid.map(render).join('')}`
                        + `<${section ? 'h4' : 'h3'} class="settings-subgroup-title" id="${id}-options" tabindex="-1">Context options</${section ? 'h4' : 'h3'}>${others.map(render).join('')}`
                    : groupEntries.map(render).join(''));
                const body = `<div class="${profile ? 'prof-ovr-category-settings' : 'provider-grid'}">${note}${profileHint}${rows}</div>`;
                return `<section class="${cardClass}${compactGroups.has(group) ? ' is-compact' : ''}${section ? ' in-section' : ''}" data-group="${escape(group)}" aria-labelledby="${id}">${title}${body}</section>`;
            });
            if (!sections.length) return cards.join('');
            const html = new Map(groups.map((group,index) => [group,cards[index]]));
            const wrapped = sections.map(([name,members]) => {
                const inner = members.filter((group) => html.has(group)).map((group) => html.get(group)).join('');
                const id = 'section-' + prefix + '-' + name.replace(/[^a-z0-9]+/gi,'-');
                return inner ? `<div class="settings-section" data-section="${escape(name)}" role="group" aria-labelledby="${id}"><h2 class="settings-section-title" id="${id}" tabindex="-1">${escape(name)}</h2>${inner}</div>` : '';
            }).join('');
            return wrapped + groups.filter((group) => !sectionOf(group)).map((group) => html.get(group)).join('');
        };
        // Find a setting by name, key or description across every category of this page. Choosing a result only
        // navigates: `go` opens its category in place and moves focus there. Nothing is edited or saved from here.
        // Each item is {label, key, description, section, note(), go}; note() reads the row's current source.
        const mountFinder = (host, items, before = null) => {
            if (!host || !items.length) return null;
            const box = document.createElement('div');
            box.className = 'settings-find';
            box.setAttribute('role','search');
            box.innerHTML = '<label class="settings-find-label" for="settings-find-input">Find a setting</label>'
                + '<div class="settings-find-field"><input type="search" id="settings-find-input" role="combobox" autocomplete="off" spellcheck="false" placeholder="Name or description"'
                + ' aria-autocomplete="list" aria-expanded="false" aria-describedby="settings-find-status" aria-controls="settings-find-results">'
                + '<ul class="settings-find-results" id="settings-find-results" role="listbox" aria-label="Matching settings" hidden></ul></div>'
                + '<p class="settings-find-status" id="settings-find-status" role="status"></p>';
            if (before && before.parentNode === host) host.insertBefore(box,before); else host.prepend(box);
            const field = box.querySelector('input'), status = box.querySelector('[role=status]'), list = box.querySelector('ul');
            const haystacks = items.map((item) => [item,[item.label,item.key,item.description,item.section].join(' ').toLowerCase()]);
            let shown = [];
            // Escape keeps the list closed until the user types again or presses Arrow Down.
            let dismissed = false;
            const setOpen = (open) => {
                list.hidden = !open;
                field.setAttribute('aria-expanded',String(open));
            };
            const countText = (terms, total) => {
                if (!terms.length) return '';
                if (!total) return 'No setting matches. Try another word.';
                if (total > shown.length) return `${total} matches; the first ${shown.length} are listed.`;
                return total === 1 ? '1 match.' : `${total} matches.`;
            };
            const search = () => {
                list.replaceChildren();
                const terms = field.value.toLowerCase().split(/\s+/).filter(Boolean);
                const matches = terms.length ? haystacks.filter(([,text]) => terms.every((term) => text.includes(term))).map(([item]) => item) : [];
                // Name matches come first; the rest keep the page order.
                const named = matches.filter((item) => terms.every((term) => item.label.toLowerCase().includes(term)));
                shown = [...named,...matches.filter((item) => !named.includes(item))].slice(0,12);
                status.textContent = countText(terms,matches.length);
                shown.forEach((item, index) => {
                    const row = document.createElement('li'), button = document.createElement('button');
                    const name = document.createElement('span'), where = document.createElement('span');
                    row.setAttribute('role','none');
                    button.type = 'button'; button.className = 'settings-find-result'; button.tabIndex = -1; button.dataset.index = String(index);
                    button.setAttribute('role','option'); button.setAttribute('aria-selected','false');
                    name.className = 'settings-find-name'; name.textContent = item.label;
                    where.className = 'settings-find-where'; where.textContent = [item.section,item.note?.()].filter(Boolean).join(' · ');
                    button.append(name,where);
                    row.append(button); list.append(row);
                });
                setOpen(shown.length > 0 && !dismissed);
            };
            const choose = (item) => {
                field.value = ''; shown = []; list.replaceChildren(); setOpen(false);
                status.textContent = 'Showing ' + item.label + '.';
                item.go();
            };
            const close = () => { dismissed = true; setOpen(false); };
            // One set of listeners per finder; result buttons are rebuilt on each search and handled here.
            list.addEventListener('click', (event) => {
                const button = event.target.closest('button[data-index]');
                if (button) choose(shown[Number(button.dataset.index)]);
            });
            list.addEventListener('focusin', (event) => {
                for (const button of list.querySelectorAll('button')) button.setAttribute('aria-selected',String(button === event.target));
            });
            field.addEventListener('input', () => { dismissed = false; search(); });
            field.addEventListener('keydown', (event) => {
                if (event.key === 'Enter') {
                    event.preventDefault();
                    if (shown.length) choose(shown[0]);
                } else if (event.key === 'ArrowDown' && shown.length) {
                    event.preventDefault();
                    dismissed = false; setOpen(true);
                    list.querySelector('button').focus();
                } else if (event.key === 'Escape' && !list.hidden) {
                    event.preventDefault(); close();
                } else if (event.key === 'Escape' && field.value) {
                    event.preventDefault(); field.value = ''; search();
                }
            });
            list.addEventListener('keydown', (event) => {
                const buttons = [...list.querySelectorAll('button')], index = buttons.indexOf(document.activeElement);
                if (['ArrowDown','ArrowUp'].includes(event.key)) {
                    event.preventDefault();
                    const next = index + (event.key === 'ArrowDown' ? 1 : -1);
                    if (next < 0) field.focus(); else buttons[Math.min(next,buttons.length - 1)].focus();
                } else if (event.key === 'Escape') {
                    event.preventDefault(); close(); field.focus();
                }
            });
            // The result list closes when focus leaves the finder and returns with it unless Escape dismissed it.
            box.addEventListener('focusout', (event) => { if (!box.contains(event.relatedTarget)) setOpen(false); });
            box.addEventListener('focusin', () => { if (shown.length && !dismissed) setOpen(true); });
            return box;
        };
        // Search and reset must land on the visible editor, even for a hidden JSON value or segmented choice.
        const focusControl = (row, target) => {
            if (!target?.getClientRects().length || target.disabled) {
                target = [...row.querySelectorAll('input,select,textarea,button')].find(field =>
                    !field.disabled && field.tabIndex >= 0 && field.getClientRects().length);
            }
            target?.focus({preventScroll:true});
        };
        // Brings a found row into view, opens a closed card around it, marks it briefly and focuses its control.
        // The mark is removed after a short time, also when reduced motion shows it without animation.
        let foundRow = null, foundTimer = 0;
        // Advanced rows wait behind a More settings button at the end of their section (or card, where a category has no
        // sections), so each part of a Global category opens on its own. Common lists starred rows and has no button.
        const openMore = (unit, open) => {
            unit.classList.toggle('is-more-open',open);
            const button = unit.querySelector(':scope > [data-more-toggle]');
            if (button) {
                button.setAttribute('aria-expanded',String(open));
                button.textContent = open ? 'Fewer settings' : `More settings (${button.dataset.count})`;
            }
            paintJump();
        };
        const paintMore = () => {
            const stops = '.settings-section, section.settings-group, section.cx-list:not(.cx-guide)';
            for (const panel of container.querySelectorAll('.settings-panel[data-category]')) {
                if (panel.dataset.category === 'common') continue;
                for (const unit of panel.querySelectorAll(stops)) {
                    const count = unit.querySelectorAll('.setting-row.is-advanced').length;
                    if (unit.parentElement.closest(stops) || !count) continue;
                    unit.dataset.moreUnit = '';
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'settings-more';
                    button.dataset.moreToggle = '';
                    button.dataset.count = String(count);
                    button.addEventListener('click',() => openMore(unit,!unit.classList.contains('is-more-open')));
                    unit.append(button);
                    openMore(unit,false);
                }
            }
        };
        const revealRow = (row, target) => {
            // A found or linked advanced row opens the More settings of its section.
            const moreUnit = row.classList.contains('is-advanced') ? row.closest('[data-more-unit]') : null;
            if (moreUnit && !moreUnit.classList.contains('is-more-open')) openMore(moreUnit,true);
            const card = row.closest('details');
            if (card && !card.open) card.open = true;
            row.scrollIntoView({block:'center'});
            clearTimeout(foundTimer);
            foundRow?.classList.remove('is-found');
            void row.offsetWidth;
            row.classList.add('is-found');
            foundRow = row;
            foundTimer = setTimeout(() => { row.classList.remove('is-found'); }, 2400);
            focusControl(row,target);
        };
        // Finder items for the editable rows of this page: a row with a labelled control, in page order.
        const findableRows = (sectionOf, noteOf) => [...container.querySelectorAll('.setting-row:not(.is-readonly)')].flatMap((row) => {
            const label = row.querySelector('label.setting-label[for]');
            const target = label && document.getElementById(label.htmlFor);
            const control = target?.type === 'hidden' ? row.querySelector('[data-value-part],.sc-add') : target;
            if (!control) return [];
            // A paired row is also found by both raw keys and their former labels.
            return [{label:label.textContent.trim(),key:row.dataset.findKeys || row.dataset.key || row.dataset.slot || row.dataset.connector || '',
                description:row.querySelector('.setting-desc')?.textContent || '',section:sectionOf(row),note:() => noteOf(row),row,control}];
        });
        // A read-only row aligned with the editable ones; label and value are already escaped.
        const readonlyRow = (label, value, attributes = '') => `<div class="setting-row provider-card is-readonly"${attributes}><div class="provider-head provider-title"><span class="setting-label">${label}</span></div><span class="setting-control">${value}</span><span class="setting-help"></span></div>`;
        // Copy uses saved values and never applies the source form's unsaved draft to other profiles.
        const bindSettingCopy = (form, entry, profileId, pairActions = null) => {
            const button = document.createElement('button'); button.type = 'button'; button.className = 'setting-action is-secondary'; button.dataset.copySetting = entry.key;
            button.textContent = pairActions ? 'Copy ' + settingLabel(entry.key) : 'Copy to all profiles';
            button.setAttribute('aria-label','Copy ' + settingLabel(entry.key) + ' to all other profiles');
            button.disabled = uncertainCopy;
            const notice = document.createElement('p'); notice.className = 'setting-status'; notice.setAttribute('role','status'); notice.hidden = true;
            (pairActions || form.querySelector('[data-actions]') || form).append(button);
            (form.querySelector('.setting-help') || form).append(notice);
            button.addEventListener('click',async()=>{
                if (disposed || copyDialog || busy || writes || uncertainCopy || uncertainCreation || uncertainDeletion || drafts.some(draft=>draft.saving())) return;
                notice.hidden = true; notice.textContent = '';
                const dialog = document.createElement('dialog'); dialog.className = 'chim-settings transfer-dialog profile-copy-dialog'; dialog.setAttribute('aria-labelledby','chim-copy-setting-title');
                dialog.innerHTML = '<h2 id="chim-copy-setting-title">Copy setting to all other profiles</h2><p data-key></p><p>Copies the saved value of this profile. Unsaved edits are not copied.</p><p data-source></p><pre data-value></pre><p data-count></p><nav class="transfer-actions" aria-label="Copy destination pages"><button type="button" data-previous>Previous</button><span data-page></span><button type="button" data-next>Next</button></nav><ol data-items></ol><label class="chim-keep-case"><input type="checkbox" data-confirm> I checked every profile above. Replace this setting in all of them.</label><p role="status" data-status></p><div class="transfer-actions"><button type="button" data-close>Cancel</button><button type="button" data-refresh>Refresh</button><button type="button" class="btn-save" data-apply>Copy Setting</button></div>';
                dialog.querySelector('[data-key]').textContent = settingLabel(entry.key);
                chimFrameDialog(dialog, {foot: dialog.querySelector('div.transfer-actions'), cancel: dialog.querySelector('[data-close]')});
                let preview = null, page = 0, pending = false, reading = false, applied = false, unknown = false, closed = false, sequence = 0, controller = null;
                const status = dialog.querySelector('[data-status]'), confirm = dialog.querySelector('[data-confirm]');
                const retire = () => { closed = true; sequence++; controller?.abort(); dialog.remove(); copyDialog = null; };
                const close = () => { if (pending) return; dialog.close(); retire(); button.focus(); };
                copyDialog = {retire};
                dialog.querySelector('[data-close]').addEventListener('click',close);
                dialog.addEventListener('cancel',event=>{ event.preventDefault(); close(); });
                const controls = () => {
                    dialog.querySelector('[data-close]').disabled = pending;
                    dialog.querySelector('[data-refresh]').disabled = pending || reading || applied || unknown;
                    dialog.querySelector('[data-apply]').disabled = pending || reading || applied || unknown || !preview?.items.length || !confirm.checked;
                    confirm.disabled = pending || reading || applied || unknown || !preview?.items.length;
                    dialog.querySelector('[data-previous]').disabled = pending || reading || !preview || page === 0;
                    dialog.querySelector('[data-next]').disabled = pending || reading || !preview || (page+1)*50 >= preview.items.length;
                };
                // Plain values read as themselves; only a list or object keeps its JSON form.
                const shownValue = (value) => value !== null && typeof value === 'object' ? JSON.stringify(value,null,2) : String(value);
                const render = () => {
                    const rows = dialog.querySelector('[data-items]'); rows.replaceChildren();
                    const items = preview?.items ?? [];
                    dialog.querySelector('[data-count]').textContent = items.length === 1 ? '1 other profile.' : items.length + ' other profiles.';
                    dialog.querySelector('[data-page]').textContent = 'Page ' + (page+1) + ' / ' + Math.max(1,Math.ceil(items.length/50));
                    // Paging only matters past one page of destinations.
                    dialog.querySelector('nav.transfer-actions').hidden = items.length <= 50;
                    rows.start = page*50+1;
                    for (const item of items.slice(page*50,(page+1)*50)) {
                        const row = document.createElement('li'), link = document.createElement('a'), value = document.createElement('pre');
                        link.href = uiBase + '/configuration?' + new URLSearchParams({tab:'profiles',profile:String(item.id)}); link.target = '_blank'; link.rel = 'noopener'; link.className = 'chim-keep-case'; link.title = 'Opens in a new tab'; link.textContent = profileTitle(item) + ' ↗';
                        value.textContent = !item.override.valid ? 'Invalid saved override (will be replaced)' : item.override.present ? shownValue(item.override.value) : 'Global'; row.append(link,value); rows.append(row);
                    }
                    controls();
                };
                const path = `/profile/${profileId}/settings/${encodeURIComponent(entry.key)}/copy`;
                const review = async () => {
                    if (pending || reading || applied || unknown) return;
                    preview = null; page = 0; confirm.checked = false; reading = true; const token = ++sequence; controller?.abort(); controller = new AbortController(); render(); status.textContent = 'Reading saved source and all destinations…';
                    dialog.querySelector('[data-source]').textContent = ''; dialog.querySelector('[data-value]').textContent = '';
                    try {
                        const result = await api(path + '/preview',{},'POST',controller.signal);
                        if (disposed || closed || token !== sequence) return;
                        if (result.setting !== entry.key || result.source?.id !== profileId || !result.source.override?.valid || typeof result.copy?.present !== 'boolean' || !Object.hasOwn(result.copy,'value') || !Array.isArray(result.items) || result.items.length > 1999 || !/^[0-9a-f]{64}$/.test(result.preview_digest)) throw new Error('The server returned an invalid copy review.');
                        const ids = new Set();
                        for (const item of result.items) {
                            if (!Number.isSafeInteger(item.id) || item.id < 1 || item.id === profileId || ids.has(item.id) || !item.override || typeof item.override.present !== 'boolean' || typeof item.override.valid !== 'boolean') throw new Error('The server returned invalid destination profiles.');
                            ids.add(item.id);
                        }
                        preview = result;
                        dialog.querySelector('[data-source]').textContent = 'From: ' + profileTitle(result.source);
                        dialog.querySelector('[data-value]').textContent = result.copy.present ? 'Value: ' + shownValue(result.copy.value) : 'Value: Global (each profile goes back to Global).';
                        status.textContent = result.items.length ? '' : 'There are no other profiles to copy to.';
                    } catch (error) { if (!disposed && !closed && token === sequence) status.textContent = error.message + ' No copy was attempted.'; }
                    finally { if (!disposed && !closed && token === sequence) { reading = false; render(); } }
                };
                confirm.addEventListener('change',controls);
                dialog.querySelector('[data-previous]').addEventListener('click',()=>{ if (!pending && !reading && page) { page--; render(); } });
                dialog.querySelector('[data-next]').addEventListener('click',()=>{ if (!pending && !reading && preview && (page+1)*50 < preview.items.length) { page++; render(); } });
                dialog.querySelector('[data-refresh]').addEventListener('click',review);
                dialog.querySelector('[data-apply]').addEventListener('click',async()=>{
                    if (pending || reading || applied || unknown || !preview?.items.length || !confirm.checked) return;
                    pending = busy = true; controls(); status.textContent = 'Copying the reviewed setting…';
                    try {
                        const result = await api(path,{preview_digest:preview.preview_digest},'POST');
                        if (disposed || closed) return;
                        if (result.setting !== entry.key || result.source_id !== profileId || result.destinations !== preview.items.length || !Number.isSafeInteger(result.changed) || result.changed < 0 || result.changed > result.destinations) throw new Error('The copy answer is incomplete.');
                        applied = true; status.textContent = 'Reviewed ' + result.destinations + ' destinations; ' + result.changed + ' changed. The source profile and your draft are kept.'; notice.textContent = status.textContent; notice.hidden = false;
                        dialog.querySelector('[data-close]').textContent = 'Close';
                    } catch (error) {
                        if (disposed || closed) return;
                        if (!error.status || error.status >= 500) {
                            unknown = uncertainCopy = true; status.textContent = 'Copy outcome unknown. Inspect destination profiles before copying again. Retries are blocked until reload.'; notice.textContent = status.textContent; notice.hidden = false;
                            for (const copy of container.querySelectorAll('[data-copy-setting]')) copy.disabled = true;
                        } else { preview = null; confirm.checked = false; status.textContent = error.message + ' No profiles were changed. Refresh the review before retrying.'; }
                    } finally { pending = busy = false; if (!disposed && !closed) controls(); }
                });
                container.append(dialog); dialog.showModal(); await review();
            });
        };
        // inheritedOf(key) is the next level a profile override hides ({value, source}: a kept NPC exception, Global or built-in), or null if unread.
        // ownSources are the effective sources that mean "this record's own value"; nextLevel names what a cleared row falls back to.
        // Adopts one raw key's saved state from a write answer, checked as wireSettings checks a single-key answer.
        const adoptPart = (part, result, state, global, profileId, ownSources, single) => {
            const updated = global
                ? (() => { const item = single ? result?.item : result?.items?.find?.((candidate) => candidate?.key === part.key);
                    return item ? {effective:item,override:{present:item.source === 'global',value:item.value,valid:true}} : null; })()
                : (() => { const matches = result?.settings?.filter?.((item) => item?.key === part.key); return matches?.length === 1 ? matches[0] : null; })();
            const effective = updated?.effective, override = updated?.override;
            const own = !global && ownSources.includes(effective?.source)
                && (effective.profile_id === profileId || (effective.source === 'npc_defaults' && (effective.profile_id ?? null) === null));
            if (!effective || effective.key !== part.key || !Object.hasOwn(effective,'value')
                || !['default','global',...(!global ? ['profile','npc_defaults'] : [])].includes(effective.source)
                || !override || override.present !== state.present || !Object.hasOwn(override,'value')
                || (state.present && (override.value !== state.value || effective.value !== state.value))
                || (!global && (override.valid !== true || !/^[a-f0-9]{64}$/.test(override.revision)
                    || (state.present && !own) || (!state.present && ownSources.includes(effective.source))))) {
                throw new Error('Invalid setting response. Reload to check the saved outcome.');
            }
            Object.assign(part,updated);
        };
        // Raw key → the state its paired row shows, so a Settings Preset reads the pair's draft per key.
        const pairDrafts = new Map();
        // The Context tab's prompt preview (context-preview.js) reads the changed Global drafts, as they would be saved.
        container.chimPreviewDrafts = () => {
            const values = {};
            for (const draft of drafts) {
                const entry = draft.preview && draft.changed() ? draft.preview() : null;
                if (entry) values[entry.key] = entry.present ? {present:true,value:entry.value} : {present:false};
            }
            for (const [key,state] of pairDrafts) {
                const own = state();
                if (own) values[key] = own.present ? {present:true,value:own.value} : {present:false};
            }
            return values;
        };
        // Save All keeps each key's guard. Imported raw values use the individual setting routes.
        const wirePair = (entry, global, profileId, inheritedOf, {ownSources = ['profile'], nextLevel = 'Global or the built-in default', copy = true} = {}) => {
            const {pair, parts} = entry;
            const form = container.querySelector('#' + rowId(global,entry.key)).closest('form');
            const mode = form.elements.mode, control = form.elements.value, stateField = form.elements.pair_state;
            const find = (selector) => form.querySelector(selector);
            const tag = find('[data-tag]'), valueWrap = find('[data-value]'), inherited = find('[data-inherited]');
            const reset = find('[data-reset]'), inheritButton = find('[data-inherit]'), overrideButton = find('[data-override]');
            const note = find('[data-default-note]'), nextNote = find('[data-next-inherited]'), pairNote = find('[data-pair-note]');
            if (!global && copy) {
                const copyActions = document.createElement('details');
                const summary = document.createElement('summary');
                summary.textContent = 'Copy saved settings to all profiles';
                copyActions.append(summary);
                find('.setting-help').append(copyActions);
                for (const part of parts) bindSettingCopy(form,part,profileId,copyActions);
            }
            const unset = () => Object.fromEntries(parts.map((part) => [part.key,{present:false}]));
            const fromOption = (option) => Object.fromEntries(parts.map((part, index) => [part.key,{present:true,value:option[2][index]}]));
            const savedState = () => Object.fromEntries(parts.map((part) => [part.key,!part.override.present ? {present:false}
                : {present:true,value:part.override.valid === false ? part.effective?.value === true : part.override.value}]));
            const sameState = (a, b) => a.present === b.present && (!a.present || a.value === b.value);
            const savedPart = (part) => part.override.present && part.override.valid !== false ? {present:true,value:part.override.value} : part.override.present ? null : {present:false};
            // What an unset key falls back to: a Global row's built-in default, a profile row's next level (null when unread).
            const nextOf = (part) => global ? {value:part.default,source:'default'} : part.override.present ? inheritedOf(part.key) : part.effective;
            const valueIn = (state, part) => state[part.key].present ? state[part.key].value : nextOf(part)?.value;
            const choiceIn = (state) => pairChoice(pair,valueIn(state,parts[0]),valueIn(state,parts[1]));
            const describe = (state) => parts.map((part) => {
                const own = state[part.key];
                const value = own.present ? own.value : nextOf(part)?.value;
                const where = own.present ? (global ? 'saved' : 'set here') : global ? 'built-in default' : nextOf(part) ? 'inherited from ' + sourceLabel(nextOf(part).source) : 'inherited, not read';
                return settingLabel(part.key) + ' ' + (value === true ? 'On' : value === false ? 'Off' : display(part,value)) + ' (' + where + ')';
            }).join(', ');
            let state = savedState(), via = 'raw', retained = null, draft = null;
            const importedKeys = new Set();
            let reference = {state,via};
            control.replaceChildren(...pair.options.map(([value,text]) => new Option(text,value)));
            const paint = () => {
                control.value = choiceIn(state)[0];
                stateField.value = JSON.stringify(parts.map((part) => state[part.key]));
                mode.value = parts.some((part) => state[part.key].present) ? 'override' : 'inherit';
                paintNote();
            };
            // The Mixed note only; repainting the options on every input would undo a choice before it is staged.
            const paintNote = () => {
                const canonical = pairCanonical(pair,state);
                pairNote.hidden = canonical;
                pairNote.textContent = canonical ? '' : 'Mixed: ' + describe(state) + '. ' + choiceIn(state)[1] + ' applies. '
                    + (via === 'raw' && draft?.changed() ? 'Save All saves each setting on its own, as staged. ' : '')
                    + 'Choose an option to update both settings.';
            };
            const stage = (next, how, remember = true) => {
                state = next;
                via = how;
                if (remember) reference = {state,via};
                paint();
                draft?.refresh();
            };
            control.addEventListener('change', () => {
                const choice = pair.options.find(([value]) => value === control.value);
                // Returning to the displayed loaded or imported choice restores its exact raw state.
                if (choice[0] === choiceIn(reference.state)[0]) stage(reference.state,reference.via,false);
                else stage(fromOption(choice),'pair',false);
            });
            const view = (pending) => {
                const override = mode.value === 'override';
                form.classList.toggle('is-override',override);
                tag.hidden = !override;
                for (const button of [reset,inheritButton,overrideButton]) if (button) button.disabled = pending;
                paintNote();
                if (global) { reset.disabled = pending || !override; note.hidden = !override; return; }
                valueWrap.hidden = !override;
                inheritButton.hidden = !override;
                overrideButton.hidden = override;
                inherited.hidden = override;
                const next = parts.map(nextOf);
                const sources = [...new Set(next.map((item) => item && sourceLabel(item.source)))];
                const nextText = next.every(Boolean) ? pairChoice(pair,next[0].value,next[1].value)[1] + ' · ' + sources.join(' and ') : null;
                const savedSome = parts.some((part) => part.override.present);
                if (nextText && savedSome) inherited.textContent = 'After Save All: inherits ' + nextText;
                else if (nextText) inherited.textContent = 'Inherits ' + nextText;
                else inherited.textContent = `Will inherit from ${nextLevel} after Save All`;
                nextNote.hidden = !override;
                nextNote.textContent = nextText ? 'Inherited value: ' + nextText : `Inherited value: ${nextLevel} (not read).`;
                if (override || form.classList.contains('is-dirty')) form.dataset.listed = 'true';
            };
            if (global) {
                reset.addEventListener('click', () => { stage(unset(),'pair'); focusControl(form,control); });
            } else {
                // Override starts from what this record saves, else from the choice it inherits now; Inherit clears both keys.
                overrideButton.addEventListener('click', () => {
                    if (retained) stage(retained.state,retained.via);
                    else if (parts.some((part) => part.override.present)) stage(savedState(),'raw');
                    else stage(fromOption(choiceIn(unset())),'pair');
                    retained = null;
                    focusControl(form,control);
                });
                inheritButton.addEventListener('click', () => {
                    retained = {state,via};
                    stage(unset(),'pair');
                    overrideButton.focus();
                });
            }
            // Import stages one raw key at a time, as on its own row; the other key keeps its draft.
            for (const part of parts) {
                find(`[data-pair-part="${part.key}"]`).chimSetDraft = (present, value) => {
                    retained = null;
                    importedKeys.add(part.key);
                    stage({...state,[part.key]:present ? {present:true,value} : {present:false}},'raw');
                };
                pairDrafts.set(part.key,() => state[part.key]);
            }
            const guard = (part) => global ? (part.override.present ? {present:true,value:part.override.value} : {present:false}) : part.override.revision;
            const path = global ? '/config' : `/profile/${profileId}/settings`;
            paint();
            draft = bind(form, async () => {
                const target = state;
                const changed = parts.filter((part) => {
                    const saved = savedPart(part);
                    return saved ? !sameState(saved,target[part.key]) : via === 'pair' || importedKeys.has(part.key);
                });
                if (!changed.length) return;
                if (via === 'pair' && pairCanonical(pair,target)) {
                    const changes = Object.fromEntries(parts.map((part) => [part.key,{...target[part.key],expected:guard(part)}]));
                    const result = await api(path,{changes});
                    if (disposed) return;
                    for (const part of parts) adoptPart(part,result,target[part.key],global,profileId,ownSources,false);
                } else {
                    let savedCount = 0;
                    try {
                        for (const part of changed) {
                            const own = target[part.key];
                            const result = await api(global ? '/config/' + encodeURIComponent(part.key) : `${path}/${encodeURIComponent(part.key)}`,
                                {present:own.present,value:own.present ? own.value : part.override.value,expected:global ? {present:part.override.present,value:part.override.value} : part.override.revision});
                            if (disposed) return;
                            adoptPart(part,result,own,global,profileId,ownSources,true);
                            savedCount++;
                        }
                    } catch (error) {
                        if (savedCount) error.settingsPartial = true;
                        throw error;
                    }
                }
                importedKeys.clear();
                retained = null;
                stage(savedState(),'raw');
            },false,view);
        };
        // Ten event switches edit the selectable list. Overheard dialogue has its own chance slider, so its row has
        // only a wait and follows that slider. Neither operation rewrites sparse chance or wait overrides.
        const wireEvents = form => {
            const types = container.querySelector('[data-key="dialogue.event_comments.types"]');
            const remarks = container.querySelector('[data-key="dialogue.interjections.chance"]');
            const rows = [...form.querySelectorAll('tbody tr')].map(row => {
                const chance = row.querySelector('[data-rule-field="chance"]');
                const wait = row.querySelector('[data-rule-field="cooldown_seconds"]');
                const event = wait.dataset.ruleEvent;
                const title = row.querySelector('[data-event-title]');
                const owner = event === 'overheard_conversation' ? remarks : types;
                const fields = chance ? [chance,wait] : [wait];
                // A blank chance field inherits the default, which is above 0.
                const on = () => owner === remarks ? owner.elements.value.value === '' || Number(owner.elements.value.value) > 0
                    : JSON.parse(owner.elements.value.value).includes(event);
                const toggle = document.createElement('input');
                toggle.type = 'checkbox';
                toggle.setAttribute('aria-label', title.textContent);
                toggle.setAttribute('role', 'switch');
                if (owner === types) title.prepend(toggle);
                toggle.addEventListener('change', () => {
                    const field = owner.elements.value;
                    const items = new Set(JSON.parse(field.value));
                    if (toggle.checked) items.add(event);
                    else items.delete(event);
                    ChimSettingControls.edit(field,JSON.stringify(eventCommentChoices.map(([key]) => key).filter(key => items.has(key))));
                });
                const paint = fields.map(input => ChimSettingControls.enhance(input, {
                    key:input.dataset.ruleField, label:input.getAttribute('aria-label'),
                    unit:input === chance ? 'percent' : 'seconds', fallback:Number(input.placeholder),
                }));
                const reset = document.createElement('button');
                reset.type = 'button';
                reset.className = 'btn-linklike sc-reset';
                reset.textContent = 'Reset to default';
                reset.setAttribute('aria-label',(chance ? 'Reset chance and wait for ' : 'Reset wait for ') + title.textContent);
                reset.addEventListener('click', () => {
                    wait.dispatchEvent(new Event('settings-reset'));
                    if (chance) chance.value = '';
                    wait.disabled = false;
                    ChimSettingControls.edit(wait,'');
                    (owner === types ? toggle : wait).focus();
                });
                title.append(reset);
                return () => {
                    toggle.checked = on();
                    toggle.disabled = owner.elements.value.disabled || form.elements.value.disabled;
                    row.classList.toggle('sc-off', !toggle.checked);
                    for (const input of fields) input.disabled = !toggle.checked || form.elements.value.disabled;
                    for (const refresh of paint) refresh();
                    const invalid = row.querySelector('.sc-amount[aria-invalid=true]');
                    reset.disabled = form.elements.value.disabled
                        || (!chance?.value && !wait.value && !invalid && !chance?.validity.badInput);
                };
            });
            form.refreshControls = () => rows.forEach(refresh => refresh());
            for (const owner of [types,remarks]) {
                const refresh = owner.refreshControls;
                owner.refreshControls = () => { refresh?.(); form.refreshControls(); };
            }
            form.refreshControls();
        };
        const wireSettings = (entries, global, profileId, inheritedOf = () => null, {ownSources = ['profile'], nextLevel = 'Global or the built-in default', copy = true, onSaved} = {}) => {
            for (const entry of entries) {
                if (entry.pair) {
                    wirePair(entry,global,profileId,inheritedOf,{ownSources,nextLevel,copy});
                    const select = container.querySelector('#' + rowId(global,entry.key));
                    select.form.refreshControls = ChimSettingControls.enhance(select, {choice:true, label:entry.pair.label});
                    continue;
                }
                const form = container.querySelector('#' + rowId(global,entry.key)).closest('form');
                const choices = rowChoices.get(rowId(global,entry.key)) ?? null;
                const byEmpty = inheritsByEmpty(entry,choices,global);
                const mode = form.elements.mode, control = form.elements.value;
                // A field-list row is focused at its first checkbox; ticking one rewrites the hidden value before the draft reads it.
                const fieldList = isSectionList(entry), ruleTable = isRuleTable(entry);
                const focusTarget = fieldList || ruleTable ? form.querySelector('[data-value-part]') : control;
                if (ruleTable) {
                    // Typed numbers go into the hidden value as they are; the server refuses one out of range on save.
                    const parts = [...form.querySelectorAll('[data-value-part]')];
                    const write = () => { control.value = JSON.stringify(rulesFromParts(parts)); };
                    for (const part of parts) { part.addEventListener('input',write); part.addEventListener('change',write); }
                }
                if (fieldList) {
                    const parts = [...form.querySelectorAll('[data-value-part]')];
                    const pick = () => {
                        const listed = parts.filter((part) => part.checked !== isSectionList(entry)).map((part) => part.value);
                        control.value = fieldListJson(entry,listed);
                        refreshSectionCards(form,entry,listed);
                    };
                    for (const part of parts) { part.addEventListener('input',pick); part.addEventListener('change',pick); }
                }
                const find = (selector) => form.querySelector(selector);
                const tag = find('[data-tag]'), valueWrap = find('[data-value]'), inherited = find('[data-inherited]');
                const reset = find('[data-reset]'), inheritButton = find('[data-inherit]'), overrideButton = find('[data-override]');
                const note = find('[data-default-note]'), nextNote = find('[data-next-inherited]');
                // What the control shows while the row inherits: a global row's built-in default (or its empty route choice).
                const inheritedDisplay = () => byEmpty ? null : global ? entry.default : entry.effective.value;
                // Override starts from the saved override, else from the value the profile inherits now.
                const restoreValue = () => entry.override.present && entry.override.valid !== false ? entry.override.value
                    : byEmpty ? null : entry.effective.value;
                const view = (pending) => {
                    const override = mode.value === 'override';
                    form.classList.toggle('is-override',override);
                    tag.hidden = !override;
                    for (const button of [reset,inheritButton,overrideButton]) if (button) button.disabled = pending;
                    if (global) { reset.disabled = pending || !override; note.hidden = !override; return; }
                    valueWrap.hidden = !override;
                    inheritButton.hidden = !override;
                    overrideButton.hidden = override;
                    inherited.hidden = override;
                    // The next level is read from Global, so explicit false, 0 and blank show as saved there.
                    const next = entry.override.present ? inheritedOf(entry.key) : entry.effective;
                    const nextText = next ? display(entry,next.value,choices) + ' · ' + sourceLabel(next.source) : null;
                    // A saved override equal to what it hides stays stored (a later Global edit would not move it), so it says so.
                    const same = override && entry.override.present && entry.override.valid !== false && next
                        && !form.classList.contains('is-dirty') && JSON.stringify(entry.override.value) === JSON.stringify(next.value);
                    const sameWord = next?.source === 'global' ? 'Same as Global' : next?.source === 'default' ? 'Same as built-in' : 'Same as inherited';
                    tag.textContent = same ? sameWord : rowWords.tag;
                    tag.title = same ? `Saved on this profile with the value it would inherit. It stays pinned if ${next.source === 'global' ? 'Global' : 'that value'} changes; Use Global removes it.` : rowWords.tagTitle;
                    tag.classList.toggle('is-same',Boolean(same));
                    // A saved override the user chose to clear stays saved until Save All, so the row says so.
                    if (nextText && entry.override.present) inherited.textContent = 'After Save All: inherits ' + nextText;
                    else if (nextText) inherited.textContent = 'Inherits ' + nextText;
                    else inherited.textContent = ownSources.includes(entry.effective.source)
                        ? `Will inherit from ${nextLevel} after Save All`
                        : `Inherits ${display(entry,entry.effective.value)} · ${sourceLabel(entry.effective.source)}`;
                    nextNote.hidden = !override;
                    nextNote.textContent = nextText ? 'Inherited value: ' + nextText : `Inherited value: ${nextLevel} (not read).`;
                    // A row the user overrides or changes stays listed in the Overrides view until the page is left.
                    if (override || form.classList.contains('is-dirty')) form.dataset.listed = 'true';
                };
                let draft = null;
                // After Inherit the disabled control keeps the profile's unsaved value for the next Override.
                let retained = false;
                // The value a Global row shows while it inherits, so editing back to it is no change at all.
                const shown = () => control.type === 'checkbox' ? control.checked : control.value;
                let inheritedValue = global && mode.value === 'inherit' ? shown() : undefined;
                if (global) {
                    // Editing a global value sets it; a connector route's empty choice is the same as Reset.
                    const follow = (event) => {
                        if (event.target !== control && !((fieldList || ruleTable) && event.target.hasAttribute?.('data-value-part'))) return;
                        const backToInherited = inheritedValue !== undefined && shown() === inheritedValue;
                        mode.value = (byEmpty && control.value === '') || backToInherited ? 'inherit' : 'override';
                    };
                    form.addEventListener('input',follow);
                    form.addEventListener('change',follow);
                    reset.addEventListener('click', () => {
                        mode.value = 'inherit';
                        setControl(form,entry,inheritedDisplay());
                        inheritedValue = shown();
                        draft.refresh();
                        focusControl(form,focusTarget);
                    });
                    // Import fills the draft through the row, so checkboxes and empty routes keep their meaning.
                    form.chimSetDraft = (present, value) => {
                        mode.value = present ? 'override' : 'inherit';
                        setControl(form,entry,present ? value : inheritedDisplay());
                        draft.refresh();
                    };
                } else {
                    overrideButton.addEventListener('click', () => {
                        mode.value = 'override';
                        if (!retained) setControl(form,entry,restoreValue());
                        draft.refresh();
                        focusControl(form,focusTarget);
                    });
                    // Inherit clears only this profile's key; Global and other profiles are untouched.
                    inheritButton.addEventListener('click', () => {
                        mode.value = 'inherit';
                        retained = true;
                        draft.refresh();
                        overrideButton.focus();
                    });
                }
                draft = bind(form, async () => {
                    const present = mode.value === 'override';
                    let value = control.type === 'checkbox' ? control.checked : control.value;
                    // Confirm at save so an imported draft cannot bypass the warning.
                    if (global && entry.key === 'bgl.auto_drive.enabled' && present && value === true &&
                        !window.confirm('Enable Auto Drive?\n\nCHIM can move NPCs and interrupt AI packages, quests and other mods. NPCs may leave expected locations. Make a separate save before enabling this experimental feature.')) {
                        throw Object.assign(new Error('Auto Drive was not enabled.'), {status:400});
                    }
                    // Every NPC with a game portrait is one image call, so say how many before All NPCs starts them.
                    if (global && entry.key === 'vision.auto_portrait.mode' && present && value === 'all' && entry.override.value !== 'all') {
                        const status = await api('/gallery/auto-portraits');
                        const hours = Math.ceil(status.waiting_all / Math.max(1, status.per_hour));
                        const paid = status.tool === 'reimagine_comfy' ? 'ComfyUI runs on this server.' : 'Each portrait is a paid image call to the Portrait Image Tool.';
                        if (!window.confirm(`Draw portraits for all NPCs?

${status.waiting_all} NPCs are waiting. At ${status.per_hour} per hour this takes about ${hours} hours. ${paid}`)) {
                            throw Object.assign(new Error('Auto NPC Portraits was not changed.'), {status:400});
                        }
                    }
                    if (present && control.type !== 'checkbox' && ['boolean','integer','number','array','object'].includes(entry.json_schema.type)) {
                        try { value = JSON.parse(value); }
                        catch { throw Object.assign(new Error(blankNumbers[entry.key] && value === '' ? `Enter a number, or choose ${global ? 'Reset' : 'Inherit'}.` : 'Enter a valid value.'), {status:400}); }
                    }
                    // Language codes are stored trimmed and in ASCII upper case (ConfigManager), so they are sent that way.
                    const languageCode = present && entry.type === 'language_code' && typeof value === 'string';
                    if (languageCode) value = value.trim().replace(/[a-z]+/g, (letters) => letters.toUpperCase());
                    const result = await api(global ? '/config/' + encodeURIComponent(entry.key) : `/profile/${profileId}/settings/${encodeURIComponent(entry.key)}`, {present,value,expected:global ? {present:entry.override.present,value:entry.override.value} : entry.override.revision});
                    if (disposed) return;
                    // Match PHP trim() for the two name list types. All other values must come back as sent.
                    let expected = present && ['name_list','spell_name_list'].includes(entry.type) && Array.isArray(value)
                        ? value.map((item) => typeof item === 'string'
                            ? item.replace(/^[\x00\x09\x0a\x0b\x0d\x20]+|[\x00\x09\x0a\x0b\x0d\x20]+$/g,'')
                            : item)
                        // PHP stores an empty rule object as an empty list.
                        : present && isRuleTable(entry) && value && typeof value === 'object' && !Object.keys(value).length ? [] : value;
                    // The pronunciation editor also accepts rules with implicit enabled flags and comma-separated scopes.
                    if (present && entry.type === 'pronunciation' && Array.isArray(value)) {
                        expected = value.map(rule => {
                            const stored = {source:rule.source.trim().replace(/\s+/gu,' '), spoken:rule.spoken.trim(), enabled:rule.enabled ?? true};
                            for (const scope of ['npc_names','races','oghma_tags']) {
                                const items = Array.isArray(rule[scope]) ? rule[scope] : (rule[scope] || '').split(',');
                                const unique = new Map();
                                for (const text of items.map(item => item.trim()).filter(Boolean)) {
                                    unique.set(text.toLowerCase(),scope === 'oghma_tags' ? text.replace(/[A-Z]/g,c => c.toLowerCase()) : text);
                                }
                                if (unique.size) stored[scope] = [...unique.values()];
                            }
                            return stored;
                        });
                    }
                    const matches = global ? [] : result?.settings?.filter?.((item) => item?.key === entry.key);
                    const updated = global
                        ? {effective:result?.item,override:{present:result?.item?.source === 'global',value:result?.item?.value}}
                        : matches?.length === 1 ? matches[0] : null;
                    const effective = updated?.effective, override = updated?.override;
                    // Adopt only the requested setting's complete saved state and guard.
                    // A profile row may inherit a kept NPC exception; its own saved value is one of ownSources for this record.
                    const own = !global && ownSources.includes(effective?.source)
                        && (effective.profile_id === profileId || (effective.source === 'npc_defaults' && (effective.profile_id ?? null) === null));
                    if (!effective || effective.key !== entry.key || !Object.hasOwn(effective,'value')
                        || !['default','global',...(!global ? ['profile','npc_defaults'] : [])].includes(effective.source)
                        || !override || override.present !== present || !Object.hasOwn(override,'value')
                        || (present && JSON.stringify(override.value) !== JSON.stringify(expected))
                        || (present && JSON.stringify(effective.value) !== JSON.stringify(expected))
                        || (!global && (override.valid !== true || !/^[a-f0-9]{64}$/.test(override.revision)
                            || (present && !own)
                            || (!present && ownSources.includes(effective.source))))) {
                        throw new Error('Invalid setting response. Reload to check the saved outcome.');
                    }
                    Object.assign(entry,updated);
                    // The row then shows the code as saved, so the normalized value is not left as a draft.
                    if (languageCode) setControl(form,entry,override.value);
                    // A saved Inherit starts the next Override from the now-inherited value.
                    if (!present) { retained = false; setControl(form,entry,byEmpty ? null : entry.effective.value); if (global) inheritedValue = shown(); }
                    // A trimmed name list shows what was saved, so the row is clean again.
                    else if (expected !== value) setControl(form,entry,entry.override.value);
                    onSaved?.(entry);
                },entry.override.valid === false,view);
                // The Context tab's prompt preview reads a changed Global row as it would be saved (context-preview.js).
                if (global) draft.preview = () => {
                    const present = mode.value === 'override';
                    let value = control.type === 'checkbox' ? control.checked : control.value;
                    if (present && control.type !== 'checkbox' && ['boolean','integer','number','array','object'].includes(entry.json_schema.type)) {
                        try { value = JSON.parse(value); } catch { return null; }
                    }
                    return {key:entry.key,present,value};
                };
                // Bind the extra controls after the draft snapshot. Only the original fields take part in it.
                if (!ruleTable && !fieldList && !choices) {
                    const sharedRange = ['biography.dynamic.min_events','biography.dynamic.max_events'].includes(entry.key);
                    form.refreshControls = ChimSettingControls.enhance(control, {
                        key:entry.key, label:settingLabel(entry.key), unit:entry.unit, control:sharedRange ? 'number' : entry.control,
                        schema:entry.json_schema, choice:Boolean(entry.json_schema.enum),
                        tags:isTagList(entry), choices:isFieldList(entry) ? fieldChoices(entry) : [],
                    });
                }
                if (!global && copy) bindSettingCopy(form,entry,profileId);
            }
        };
        // A collapsed card opens around a remaining draft or save error so it is not hidden; open cards stay as they are.
        const revealCards = (forms) => {
            for (const form of forms) {
                const card = form.closest('details.is-collapsible');
                if (card && !card.open) card.open = true;
            }
        };
        const saveAll = async () => {
            const summary = toolbar.querySelector('[data-save-status]') || {};
            if (busy || writes || drafts.some(draft => draft.saving())) {
                summary.textContent = 'Wait for the current save to finish.';
                return false;
            }
            if (uncertainDeletion) {
                summary.textContent = 'Deletion outcome unknown. Reload the profile list to check. Editing and deletion are paused; do not retry.';
                return false;
            }
            if (uncertainPreset) {
                summary.textContent = 'Preset apply outcome unknown. Reload Settings to check what was saved.';
                return false;
            }
            if (drafts.some(draft => draft.uncertain())) {
                summary.textContent = 'A save may have completed. Copy any unsaved values and reload to check what was saved.';
                return false;
            }
            busy = true;
            const pending = drafts.filter((draft) => draft.changed());
            let succeeded = 0;
            for (const draft of pending) {
                if (disposed || draft.uncertain()) break;
                if (await draft.write()) succeeded++;
                if (draft.uncertain()) break;
            }
            busy = false;
            profilePageControls();
            syncSaveAll();
            const firstUnsaved = pending.find(draft => draft.changed());
            if (!disposed) {
                revealCards(pending.filter(draft => draft.changed()).map(draft => draft.form));
                const movedCard = container.querySelector('[data-relocated]');
                if (movedCard && !movedCard.querySelector('.is-dirty')) movedCard.hidden = true;
            }
            if (!disposed && firstUnsaved) activate(firstUnsaved.form.closest('[data-category]')?.dataset.category
                || activeTab);
            if (!disposed) summary.textContent = succeeded === pending.length ? `${succeeded} changes saved.` : `${succeeded} of ${pending.length} changes saved. Unsaved drafts are still in the editor.`;
            return !dirty();
        };

        // Use real page navigation so history and legacy links resolve through the same routes.
        const navigate = (destination, trigger) => {
            if (!dirty()) {
                window.location.assign(destination);
                return;
            }
            const dialog = document.createElement('dialog');
            dialog.className = 'chim-settings transfer-dialog';
            dialog.setAttribute('aria-labelledby','settings-leave-title');
            dialog.innerHTML = '<h2 id="settings-leave-title" class="chim-keep-case">Leave these settings?</h2><p data-notice role="status"></p><div class="transfer-actions"><button type="button" data-cancel>Cancel</button><button type="button" data-discard>Discard</button><button type="button" class="btn-save" data-save>Save All</button></div>';
            const notice = dialog.querySelector('[data-notice]');
            const cancel = dialog.querySelector('[data-cancel]');
            const discard = dialog.querySelector('[data-discard]');
            const save = dialog.querySelector('[data-save]');
            const blocked = () => busy || writes || drafts.some(draft => draft.saving());
            const unknown = () => uncertainCreation || uncertainDeletion || uncertainCopy || uncertainPreset || drafts.some(draft => draft.uncertain());
            const update = () => {
                save.disabled = discard.disabled = Boolean(blocked() || unknown());
                notice.textContent = blocked() ? 'Wait for the current save to finish, then try again.'
                    : unknown() ? 'A write may have completed. Copy any unsaved values and reload this scope to inspect saved settings.'
                    : 'Save or discard your changes before switching.';
            };
            const leave = () => {
                allowDeparture = true;
                window.location.assign(destination);
            };
            cancel.addEventListener('click', () => dialog.close());
            chimFrameDialog(dialog, {foot: dialog.querySelector('.transfer-actions'), cancel});
            discard.addEventListener('click', () => {
                discarded = true;
                leave();
            });
            save.addEventListener('click', async () => {
                save.disabled = discard.disabled = cancel.disabled = true;
                notice.textContent = 'Saving…';
                if (await saveAll()) {
                    // A restored copy of this page would hold stale revisions, so Back reloads it as after Discard.
                    discarded = true;
                    leave();
                    return;
                }
                cancel.disabled = false;
                update();
                if (!unknown()) notice.textContent = 'Some changes could not be saved. Cancel to review the remaining drafts.';
                cancel.focus();
            });
            dialog.addEventListener('cancel', (event) => { if (cancel.disabled) event.preventDefault(); });
            dialog.addEventListener('close', () => { dialog.remove(); trigger.focus(); }, {once:true});
            container.append(dialog);
            update();
            dialog.showModal();
            cancel.focus();
        };
        // Global categories are links of the shell's Settings menu and Settings bar (components/top-nav.twig, settings-nav.twig); a
        // profile's categories are a smaller tab row inside its editor.
        const sectionLinks = [...document.querySelectorAll('.chim-top-nav [data-settings-section], .chim-navigation [data-settings-section], .chim-settings-nav [data-settings-section]')]
            .filter((link) => Object.hasOwn(globalCategories,link.dataset.settingsSection));
        let activeTab = null;
        // The Global page's Jump to bar: one chip per section of the shown category (per card where it has no sections).
        // It sticks to the top while the page scrolls, marks the section on screen and keeps Top in reach.
        let jumpSpy = null, panelWatch = null;
        const smooth = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
        // Global headings in Title Case (keys and fragments keep their own spelling). Each section's emoji shows only
        // on its Jump To chip (navigation), never on the heading.
        const titleCase = (words) => words.replace(/\S+/g,(word) => word.charAt(0).toUpperCase() + word.slice(1));
        const titleIcons = {'NPC Conversations':'💬','How NPCs Reply':'🗨️','Unprompted Speech':'📢','NPC Voice':'🔊','Player Voice':'🎙️',
            'Music And Bards':'🎵','Prompt Sections':'🧩','History':'📜','Scene':'🏞️','Memory':'🧠','Lore In Replies':'📚',
            'Characters Over Time':'⏳','Prompt Preview':'🔍','Background Life':'🏘️','Letters And Plans':'✉️','Quests':'🗺️','Interact':'✋',
            'Vision':'👁️','Oghma Lore':'📖','NPC Learning Rules':'🎓','Rumors':'🗣️','What Each Model Does':'❓','Chat':'💬',
            'Background':'⚙️','Voice, Vision And Music':'🎧','Model Scheduling':'🗓️','Drunk NPCs':'🍺','Voice':'🔊','Common Settings':'⭐','Settings Edited On Other Pages':'↪️'};
        const tidyHeadings = (panel) => {
            for (const heading of panel.querySelectorAll('.settings-section-title, .settings-group-title, .settings-subgroup-title, .provider-subsection-title')) {
                if (heading.dataset.tidy !== undefined) continue;
                heading.dataset.tidy = '';
                for (const node of heading.childNodes) if (node.nodeType === Node.TEXT_NODE) node.textContent = titleCase(node.textContent);
            }
        };
        const paintJump = () => {
            const bar = container.querySelector('[data-settings-jump]');
            const panel = bar && [...container.querySelectorAll('.settings-panel[data-category]')].find((item) => item.dataset.category === activeTab);
            if (!bar || !panel) return;
            tidyHeadings(panel);
            // Outermost sections only: a card inside a section, or a Models (settings-connectors.js) list, is not its own stop.
            const stops = '.settings-section, section.settings-group, section.cx-list:not(.cx-guide)';
            const targets = [...panel.querySelectorAll(stops)].filter((item) => !item.parentElement.closest(stops) && item.getClientRects().length);
            jumpSpy?.disconnect();
            bar.hidden = targets.length < 2;
            bar.innerHTML = '<span class="settings-jump-label">Jump To</span>' + targets.map((target, index) => {
                // The heading's own words, without a token note or other badge inside it.
                const heading = target.querySelector('.settings-section-title, .settings-group-title');
                const name = heading ? [...heading.childNodes].filter((node) => node.nodeType === Node.TEXT_NODE).map((node) => node.textContent).join('').trim() : '';
                const icon = titleIcons[name] ?? '';
                return `<button type="button" class="settings-jump-chip" data-jump="${index}"${index ? '' : ' aria-current="true"'}>${icon ? `<span aria-hidden="true">${icon}</span> ` : ''}${escape(name)}</button>`;
            }).join('') + '<button type="button" class="settings-jump-top" data-jump-top>↑ Top</button>';
            const chips = [...bar.querySelectorAll('[data-jump]')];
            for (const chip of chips) chip.addEventListener('click', () => {
                const target = targets[Number(chip.dataset.jump)];
                target.scrollIntoView({behavior:smooth(),block:'start'});
                target.querySelector(':scope > .settings-section-title')?.focus({preventScroll:true});
            });
            bar.querySelector('[data-jump-top]').addEventListener('click', () => (container.closest('.chim-settings') ?? container).scrollIntoView({behavior:smooth(),block:'start'}));
            jumpSpy = new IntersectionObserver((seen) => {
                const shown = seen.find((item) => item.isIntersecting);
                if (!shown) return;
                const index = targets.indexOf(shown.target);
                chips.forEach((chip, position) => { if (position === index) chip.setAttribute('aria-current','true'); else chip.removeAttribute('aria-current'); });
            }, {rootMargin:'-90px 0px -65% 0px'});
            targets.forEach((target) => jumpSpy.observe(target));
        };
        const categoryTabs = (available, label = 'Profile setting categories') => `
            <div class="pf-tabs" role="tablist" aria-label="${escape(label)}">
                ${available.map(([key,label]) => `<button type="button" class="pf-tab" role="tab" id="tab-${key}" aria-controls="panel-${key}" data-tab="${key}">${label}</button>`).join('')}
            </div>`;
        const activate = (tab) => {
            if (!tab) return;
            activeTab = tab;
            for (const button of container.querySelectorAll('[data-tab]')) {
                const active = button.dataset.tab === tab;
                button.classList.toggle('is-active',active);
                button.setAttribute('aria-selected',String(active));
                button.tabIndex = active ? 0 : -1;
            }
            if (page === 'globals') for (const link of sectionLinks) {
                const active = link.dataset.settingsSection === tab;
                link.classList.toggle('active',active);
                if (active) link.setAttribute('aria-current','page');
                else link.removeAttribute('aria-current');
            }
            // A profile category has its own parameter, so settings_tab keeps the last global category.
            const url = new URL(window.location.href);
            url.searchParams.set(page === 'globals' ? 'settings_tab' : 'profile_tab',tab);
            window.history.replaceState(null,'',url);
            const categorySelector = page === 'globals' ? '[data-category]' : '[role="tabpanel"][data-category]';
            for (const row of container.querySelectorAll(categorySelector)) row.hidden = row.dataset.category !== tab;
            if (page === 'globals') paintJump();
        };
        // Kept NPC exceptions on the Global page. Each applicable value the protected record still stores
        // is shown under the Global row it overrides for NPCs whose own
        // settings and profile leave it unset, or in a Kept NPC exceptions card when this page has no row for it.
        // Use Global stages removing it; Copy to Global stages the Global row to the kept value and removes the
        // exception only after that Global value is saved, so those NPCs keep their value. Each removal is guarded by
        // the revision read here; nothing is written before Save All.
        const KEPT_UNREAD = new Set(['diary.latest_context.enabled','diary.physical.enabled','dialogue.private_thoughts.enabled']);
        const mountKept = (items, recordId, entries) => {
            if (recordId === null) return;
            const entryOf = new Map(entries.map((entry) => [entry.key,entry]));
            const orphanCards = new Map();
            for (const item of items) {
                if (!item?.override?.present || KEPT_UNREAD.has(item.key) || !editable(item) || !Object.hasOwn(item.override,'value')) continue;
                const entry = entryOf.get(item.key) ?? item;
                const invalid = item.override.valid === false;
                const globalRow = [...container.querySelectorAll('form[data-scope="global"]')].find((form) => !form.closest('[data-relocated]')
                    && (form.dataset.key === item.key || [...form.querySelectorAll('[data-pair-part]')].some((part) => part.dataset.pairPart === item.key)));
                const target = globalRow && (globalRow.dataset.key === item.key ? globalRow
                    : [...globalRow.querySelectorAll('[data-pair-part]')].find((part) => part.dataset.pairPart === item.key));
                const choices = rowChoices.get(rowId(true,item.key)) ?? null;
                // Text is quoted (and shortened) so it reads as the stored wording, not as part of the sentence.
                const quoted = (value) => '“' + (value.length > 80 ? value.slice(0,77) + '…' : value) + '”';
                const shown = invalid ? 'an invalid value' : typeof item.override.value === 'string' && item.override.value !== ''
                    ? quoted(item.override.value) : display(entry,item.override.value,choices,true);
                const id = 'kept-' + item.key.replace(/[^a-z0-9]+/gi,'-');
                const form = document.createElement('form');
                form.className = 'setting-kept';
                form.dataset.kept = item.key;
                form.setAttribute('aria-labelledby',id + '-text');
                const home = relocated[item.key];
                form.innerHTML = `<input type="hidden" name="mode" value="keep">`
                    + (globalRow ? '' : `<p class="setting-kept-label"><strong>${escape(settingLabel(item.key))}</strong>${home ? ` · edited on <a data-settings-destination href="${escape(uiBase)}/configuration?${escape(home[1].split('&prompt=')[0])}">${escape(home[0])}</a>` : ''}</p>`)
                    + `<p class="setting-kept-text" id="${id}-text" data-kept-text></p>`
                    + `<span class="setting-actions"><button type="button" class="setting-action" data-kept-clear>${invalid ? 'Remove invalid value' : 'Use Global'}</button>`
                    + (globalRow && !invalid ? `<button type="button" class="setting-action" data-kept-copy>Copy to Global</button>` : '')
                    + `<button type="button" class="setting-action" data-kept-keep hidden>Keep exception</button></span>`
                    + `<p class="setting-status" data-status role="status"></p>`;
                form.addEventListener('submit', (event) => event.preventDefault());
                if (globalRow) globalRow.after(form);
                else {
                    const tab = settingTab(entry);
                    let card = orphanCards.get(tab);
                    if (!card) {
                        card = document.createElement('section');
                        card.className = 'settings-group content-section kept-exceptions';
                        card.dataset.group = 'Kept NPC exceptions';
                        card.setAttribute('aria-labelledby','group-kept-' + tab);
                        card.innerHTML = `<h2 class="settings-group-title" id="group-kept-${tab}">Kept NPC exceptions</h2><div class="provider-grid"><p class="settings-note">Saved by an earlier version for NPCs without a profile value. They apply before Global until you choose Use Global and Save All.</p></div>`;
                        (container.querySelector(`.settings-panel[data-category="${tab}"]`) || container.querySelector('.settings-panel')).prepend(card);
                        orphanCards.set(tab,card);
                    }
                    card.querySelector('.provider-grid').append(form);
                }
                const mode = form.elements.mode, text = form.querySelector('[data-kept-text]');
                const clear = form.querySelector('[data-kept-clear]'), copy = form.querySelector('[data-kept-copy]'), keep = form.querySelector('[data-kept-keep]');
                const globalDraft = () => drafts.find((draft) => draft.form === globalRow);
                const savedGlobal = () => entryOf.get(item.key)?.override;
                let removed = false, draft = null;
                const stage = (next) => { mode.value = next; draft.refresh(); };
                clear.addEventListener('click', () => { stage('clear'); keep.focus(); });
                copy?.addEventListener('click', () => {
                    target.chimSetDraft?.(true,item.override.value);
                    stage('copy');
                    keep.focus();
                });
                keep.addEventListener('click', () => {
                    if (mode.value === 'copy' && globalDraft()?.changed()) {
                        // Undo the staged Global copy too, back to the row's saved state.
                        const saved = savedGlobal();
                        target.chimSetDraft?.(Boolean(saved?.present),saved?.value);
                    }
                    stage('keep');
                    clear.focus();
                });
                draft = bind(form,async () => {
                    if (mode.value === 'keep') return;
                    if (mode.value === 'copy') {
                        const saved = savedGlobal();
                        if (globalDraft()?.changed() || !saved?.present || JSON.stringify(saved.value) !== JSON.stringify(item.override.value)) {
                            throw Object.assign(new Error('Not removed: Global does not hold the kept value yet, so the exception is kept.'),{status:400});
                        }
                    }
                    const result = await api(`/profile/${recordId}/settings/${encodeURIComponent(item.key)}`,{present:false,value:item.override.value,expected:item.override.revision});
                    const matches = result?.settings?.filter?.((candidate) => candidate?.key === item.key);
                    if (matches?.length !== 1 || matches[0].override?.present !== false || typeof matches[0].override.revision !== 'string') {
                        throw new Error('Invalid setting response. Reload to check the saved outcome.');
                    }
                    item.override = matches[0].override;
                    removed = true;
                },false,(pending) => {
                    const staged = mode.value;
                    for (const button of [clear,copy,keep]) if (button) button.disabled = pending || removed;
                    clear.hidden = removed || staged !== 'keep';
                    if (copy) copy.hidden = removed || staged !== 'keep';
                    keep.hidden = removed || staged === 'keep';
                    form.classList.toggle('is-removed',removed);
                    form.classList.toggle('is-staged',!removed && staged !== 'keep');
                    if (removed) text.textContent = staged === 'copy' ? 'Kept exception removed. Global holds its value, so these NPCs keep it.'
                        : 'Kept exception removed. These NPCs now use Global.';
                    else if (staged === 'clear') text.textContent = invalid ? 'After Save All the invalid kept value is removed. Global already applies.'
                        : `After Save All the kept value (${shown}) is removed and NPCs without a profile value use Global.`;
                    else if (staged === 'copy') text.textContent = `After Save All Global becomes ${shown} for everyone, then the kept exception is removed, so these NPCs keep ${shown}.`;
                    else text.textContent = invalid ? 'Kept NPC exception: the stored value is invalid, so it is skipped and Global applies.'
                        : `Kept NPC exception: NPCs whose own settings and profile leave this unset use ${shown}, not Global.`;
                });
            }
        };
        async function showGlobal() {
            const token = ++generation;
            const connectorView = window.ChimSettingsConnectors;
            // Chat modes are records (chat-mode), edited in Models › Chat; a failed read shows a note there instead.
            const [catalog,data,chatModes] = await Promise.all([api(''),api('/config'),
                connectorView ? api('/chat-mode?' + new URLSearchParams({limit:'50'})).catch(() => null) : null]);
            if (disposed || token !== generation) return;
            // Connectors names ITT records from the server's vision choices when it sends them, else from the ITT
            // connector list, keeping only ID, label, model and driver; a failed read leaves saved values unnamed.
            const ittChoices = data.choices?.['vision.connector_id'];
            const ittList = connectorView && !Array.isArray(ittChoices) ? await api('/itt-connector?' + new URLSearchParams({limit:'500'})).catch(() => null) : null;
            if (disposed || token !== generation) return;
            const ittRows = Array.isArray(ittChoices) ? ittChoices : ittList?.items;
            const itt = Array.isArray(ittRows) ? {
                items:ittRows.filter((item) => Number.isSafeInteger(Number(item?.id)) && Number(item.id) > 0)
                    .map((item) => ({id:Number(item.id),label:typeof item.label === 'string' ? item.label : '',
                        // Keep only the vision editor's service identifier for the picker.
                        icon:item.driver === 'local' ? (/\/\/(127\.0\.0\.1|localhost):1234\//i.test(item.url) ? 'dwemerdistro' : 'custom')
                            : item.driver === 'openai' && /^https?:\/\/api\.nano-gpt\.com(?:[/:]|$)/i.test(item.url) ? 'nanogpt' : item.driver,
                        ...(typeof item.model === 'string' ? {model:item.model} : {}),...(typeof item.driver === 'string' ? {driver:item.driver} : {})}))
                    .sort((a,b) => a.label.localeCompare(b.label) || a.id - b.id),
                total:Array.isArray(ittChoices) ? ittChoices.length : Number.isSafeInteger(ittList?.total) ? ittList.total : ittRows.length,
            } : null;
            if (itt) data.choices = {...data.choices, 'vision.connector_id':itt.items};
            // The protected record that held NPC Defaults: the values it still keeps. A kept value applies to NPCs whose
            // own settings and profile leave a setting unset, before Global, so each is shown on the Global row it
            // overrides. Nothing is copied or removed unless the user stages it and saves. The record's historical
            // prompt column is neither shown nor written here.
            const defaults = npcDefaultsId(data);
            let keptRead = null;
            let keptProblem = defaults.reported && defaults.id === null ? 'invalid' : null;
            if (defaults.id !== null) {
                try {
                    keptRead = await api(`/profile/${defaults.id}/settings`);
                    if (!Array.isArray(keptRead?.settings) || (Object.hasOwn(keptRead,'npc_defaults_profile_id') && keptRead.npc_defaults_profile_id !== defaults.id)
                        || keptRead.settings.some((item) => item?.override?.present && typeof item.override.revision !== 'string')) {
                        throw new Error('incomplete');
                    }
                } catch { keptRead = null; keptProblem = 'unread'; }
                if (disposed || token !== generation) return;
            }
            drafts = [];
            // Profile-only settings (the two named-profile consents) have no Global row; they are edited on profiles.
            const entries = catalog.entities.find((item) => item.name === 'config').settings.filter((entry) => entry.scopes?.includes('global')).map((entry) => {
                const effective = data.items.find((item) => item.key === entry.key);
                return {...entry,effective,override:{present:effective.source === 'global',value:effective.value,valid:true}};
            });
            const routing = data.llm_routing;
            summaryPath = '/config';
            // Player voice defaults are edited on the Player page only; every other setting has one row here.
            const visible = entries.filter((entry) => settingTab(entry) !== 'player' && editable(entry));
            const byKey = new Map(visible.map((entry) => [entry.key,entry]));
            // The legacy fallback keys stay listed so they never become ordinary rows; they have no row (unlistedSettings).
            const taskRoutes = [
                ['Default',['llm.background.default_connector_id']],
                // Size models: each is its own choice. Nothing is chosen for them automatically; Large stays empty until picked.
                ['Size',['llm.background.small_connector_id','llm.background.large_connector_id']],
                ['Characters & World',['llm.character_connector_id','llm.player_respeech_connector_id','llm.player_auto_chat_connector_id']],
                ['Director Mode',['llm.director_connector_id']],
            ];
            const taskKeys = taskRoutes.flatMap(([,keys]) => keys);
            const mode = byKey.get('llm.conversation_mode');
            const special = new Set(['llm.conversation_mode',...taskKeys]);
            const ordinary = withPairs(visible.filter((entry) => !special.has(entry.key) && !Object.hasOwn(relocated,entry.key)));
            // Inline narration: the NPC reply rows, then the Player speech rows, each under its own subheading, then the
            // links to the stage-direction prompts (mountInlinePrompts). A row the server adds to the group later follows.
            const inlineRows = ordinary.filter((entry) => settingGroup(entry) === 'Inline narration');
            const inlineListed = new Set(inlineNarrationGroups.flatMap(([,keys]) => keys));
            const inlineParts = [...inlineNarrationGroups.map(([title,keys]) => [title,keys.map((key) => inlineRows.find((entry) => entry.key === key)).filter(Boolean)]),
                ['Other',inlineRows.filter((entry) => !inlineListed.has(entry.key))]].filter(([,rows]) => rows.length);
            const inlineCard = inlineParts.length ? '<p class="settings-note narration-inline-note">Stage directions in NPC replies. Your own speech is under Player Voice.</p>'
                + inlineParts.map(([title,rows]) => {
                    const id = 'narration-inline-' + title.toLowerCase().replace(/[^a-z0-9]+/g,'-');
                    return `<div class="narration-inline-group" role="group" data-inline-part="${escape(title)}" aria-labelledby="${id}">
                        <h3 class="provider-subsection-title narration-inline-subtitle" id="${id}">${escape(title)}</h3>
                        ${rows.map((entry) => renderRow(entry,choicesFor(entry,data.choices),'prompt-rechat',true)).join('')}</div>`;
                }).join('')
                + (inlineRows.some((entry) => entry.key === 'dialogue.inline_narration.mode') ? `<div class="narration-inline-prompts" data-inline-prompts>
                    <p class="settings-note narration-inline-prompt">The wording that asks NPCs for a stage direction is the
                    <a data-settings-destination data-inline-prompt="shared" href="${escape(uiBase)}/configuration?tab=prompts&amp;prompt=general_instructions_inline_narration">Inline narration instructions</a> prompt in Prompts Manager.</p>
                    <p class="settings-note narration-inline-prompt" data-inline-prompt-current hidden></p></div>` : '') : '';
            // Prompt wording keys get no Global row, hidden or not: Prompts Manager is their only editor.
            const moved = visible.filter((entry) => Object.hasOwn(relocated,entry.key) && !Object.hasOwn(promptWording,entry.key));
            // The pages the hidden rows belong to, each linked once, in the order first listed.
            const movedHomes = [...new Map(moved.map((entry) => [relocated[entry.key][0],relocated[entry.key]])).values()];
            const movedLinks = movedHomes.map(([name,link]) => `<a data-settings-destination href="${escape(uiBase)}/configuration?${escape(link.split('&prompt=')[0])}">${escape(name)}</a>`);
            const movedPages = movedLinks.length < 2 ? movedLinks.join('') : movedLinks.slice(0,-1).join(', ') + ' and ' + movedLinks[movedLinks.length - 1];
            const taskEntries = taskKeys.map((key) => byKey.get(key)).filter(Boolean);
            llmCatalog = Array.isArray(data.choices?.llm) ? data.choices.llm : [];
            const row = (entry, tab) => renderRow(entry,choicesFor(entry,data.choices),tab,true);
            // Without the Connectors view only the active chat mode is shown; chat modes are edited in that view.
            const chatCard = mode ? row(mode,'global-connectors') : '';
            // Background tasks use their category model; memory routes are read here only.
            const taskCard = '<p class="settings-note">Director Mode requires its own model.</p>'
                + taskRoutes.map(([heading,keys]) => !keys.some((key) => byKey.get(key)) ? '' : `<h3 class="provider-subsection-title">${escape(heading)}</h3>`
                    + keys.map((key) => byKey.get(key) ? row(byKey.get(key),'global-connectors') : '').join('')).join('')
                + `<h3 class="provider-subsection-title">Memory</h3><p class="settings-note">Read only here. Memory connectors are set in their Overrides.</p>`
                + Object.entries(routing?.memory || {}).map(([label,item]) => readonlyRow(escape(label === 'Middle-term consolidation' ? 'Recollections' : label),`<span data-summary="${escape(label)}">${escape(statusText(item))}</span>`)).join('');
            // Decisions: the one global decision selector and its switches, then the per-feature decision overrides, collapsed.
            const decisionEntries = ordinary.filter((entry) => settingGroup(entry) === 'Decisions');
            const decisionMain = [DECISIONS_KEY,'decisions.enabled','decisions.confidence_floor','quest.dialogue_intent.enabled'];
            const decisionRank = (entry) => { const index = decisionMain.indexOf(entry.key); return index < 0 ? decisionMain.length : index; };
            const decisionOverrides = decisionOverrideKeys.map((key) => decisionEntries.find((entry) => entry.key === key)).filter(Boolean);
            const decisionCard = decisionEntries.filter((entry) => !decisionOverrides.includes(entry)).sort((a,b) => decisionRank(a) - decisionRank(b))
                .map((entry) => row(entry,'global-connectors')).join('')
                + (decisionOverrides.length ? `<details class="is-collapsible settings-overrides" data-decision-overrides>
                    <summary class="provider-subsection-title">Overrides<span data-overrides-count></span></summary>
                    <div class="provider-grid">${decisionOverrides.map((entry) => row(entry,'global-connectors')).join('')}</div></details>` : '');
            // Connectors by type and workload (settings-connectors.js). Every row it places is a Global row rendered here
            // exactly once; Connectors rows it does not place follow in ordinary cards, so nothing is lost when the
            // server adds keys. Without that view the cards above are used unchanged.
            let connectorsHtml = null;
            if (connectorView) {
                const pool = new Map([mode,...taskEntries,...ordinary.filter((entry) => settingTab(entry) === 'global-connectors')]
                    .filter(Boolean).map((entry) => [entry.key,entry]));
                const used = new Set();
                const take = (key) => {
                    const entry = pool.get(key);
                    if (!entry || used.has(key)) return '';
                    used.add(key);
                    return row(entry,'global-connectors');
                };
                const eventSummaries = routing?.memory?.['Event summaries'];
                connectorsHtml = connectorView.layout({take,has:(key) => pool.has(key) || byKey.has(key),connectors:data.connectors,uiBase,ittRead:Boolean(itt),statusText,
                    memoryRows:eventSummaries ? readonlyRow('Event summaries',`<span data-summary="Event summaries">${escape(statusText(eventSummaries))}</span>`) : ''});
                const rest = [...pool.values()].filter((entry) => !used.has(entry.key));
                if (rest.length) connectorsHtml += groupCards(withPairs(rest),(entry) => row(entry,'global-connectors'),'global-global-connectors','global-connectors');
            }
            toolbar.innerHTML = '<span class="settings-status" data-save-status role="status"></span>'
                + '<button type="button" class="btn-save-green" data-save-all>Save All</button>';
            const keptNote = keptProblem === 'unread'
                ? '<p role="alert" class="settings-compat-note" data-kept-unread>Kept NPC exceptions could not be read, so they are not shown. Reload Settings to check.</p>'
                : keptProblem === 'invalid' ? '<p role="alert" class="settings-compat-note" data-kept-unread>The server reported an invalid protected settings record, so kept NPC exceptions are not shown.</p>' : '';
            container.innerHTML = `
                <nav class="settings-jump" data-settings-jump aria-label="Sections of this category" hidden></nav>
                <div class="settings-panels">
                    ${Object.entries(globalCategories).map(([key,label]) => `
                        <div class="settings-panel" id="panel-${key}" data-category="${key}" role="region" aria-label="${escape(label)}">
                            ${key === 'global-connectors' && connectorsHtml !== null ? connectorsHtml
                                : groupCards(ordinary.filter((entry) => settingTab(entry) === key),(entry) => row(entry,key),'global-' + key,key,
                                key === 'global-connectors' ? {'Chat models':chatCard,'Task connectors':taskCard,...(decisionEntries.length ? {'Decisions':decisionCard} : {})}
                                : key === 'prompt-rechat' && inlineCard ? {'Inline narration':inlineCard} : {})}
                            ${key === 'prompt-rechat' ? keptNote : ''}
                            ${key === 'prompt-rechat' && moved.length ? `<section class="settings-group content-section" data-relocated hidden aria-labelledby="group-global-relocated">
                                <h2 class="settings-group-title" id="group-global-relocated">Settings edited on other pages</h2>
                                <div class="provider-grid"><p class="settings-note">Imported values for settings edited on the
                                ${movedPages} pages. Review them, then Save All.</p>
                                ${moved.map((entry) => row(entry,key)).join('')}</div></section>` : ''}
                        </div>`).join('')}
                </div>`;
            wireSettings(ordinary,true);
            const events = container.querySelector('form[data-key="dialogue.event_comments.rules"]');
            if (events) wireEvents(events);
            // The update threshold and read cap can cross. Each still has its own exact field and save guard.
            const threshold = container.querySelector('[data-key="biography.dynamic.min_events"] [name=value]');
            const cap = container.querySelector('[data-key="biography.dynamic.max_events"] [name=value]');
            if (threshold && cap) ChimSettingControls.range(threshold,cap);
            wireSettings(moved,true);
            const movedCard = container.querySelector('[data-relocated]');
            for (const form of movedCard?.querySelectorAll('form[data-key]') ?? []) form.dataset.settingsHome = relocated[form.dataset.key][1];
            if (mode) wireSettings([mode],true);
            // The saved route's readiness sits with the row's description.
            for (const entry of taskEntries) {
                container.querySelector(`[data-key="${entry.key}"] .setting-help`).insertAdjacentHTML('afterbegin',
                    `<p class="setting-summary" data-summary="${entry.key}">${escape(statusText(routing?.background?.[entry.key]))}</p>`);
            }
            wireSettings(taskEntries,true);
            // Decision pickers show whether their value is a listed decision connector.
            for (const form of container.querySelectorAll('form[data-key]')) {
                if (!form.querySelector('[data-decision-status]')) continue;
                decisionState(form);
                form.addEventListener('change',() => decisionState(form));
            }
            // Task connectors outside the Task connectors card show the route an empty choice falls back to.
            for (const key of [DECISIONS_KEY,'biography.generation.connector_id']) {
                if (key === DECISIONS_KEY && !routing?.background?.[key]) continue;
                container.querySelector(`[data-key="${key}"] .setting-help`)?.insertAdjacentHTML('afterbegin',
                    `<p class="setting-summary" data-summary="${key}">${escape(statusText(routing?.background?.[key]))}</p>`);
            }
            mountKept(keptRead?.settings ?? [],defaults.id,entries);
            // The Inline narration card keeps the fragment of the retired Narration card, so its old links land here.
            const inlineSection = container.querySelector('#panel-prompt-rechat > [data-group="Inline narration"]');
            if (inlineSection) {
                inlineSection.id = 'narration-inline';
                inlineSection.classList.add('narration-inline');
                inlineSection.querySelector('.settings-group-title')?.setAttribute('tabindex','-1');
            }
            mountInlinePrompts(token);
            mountCommon(entries);
            // Export and Import carry the values of the rows shown here. Connector choices (and the chat mode built
            // on them), service addresses and audio devices belong to this server and never travel; the Player voice
            // rows travel with the Player page.
            const rowFor = (key) => container.querySelector(`form[data-scope="global"][data-key="${CSS.escape(key)}"]`)
                || container.querySelector(`[data-pair-part="${CSS.escape(key)}"]`);
            const transferable = visible.filter((entry) => choicesFor(entry,data.choices) === undefined && !entry.key.endsWith('connector_id')
                && entry.key !== 'llm.conversation_mode' && !['url','audio_device'].includes(entry.type) && rowFor(entry.key));
            window.ChimSettingsTransfer.bindValues({
                scope:'globals',toolbar,before:toolbar.querySelector('[data-save-all]'),status:toolbar.querySelector('[data-save-status]'),
                definitions:transferable,keys:new Set(transferable.map((entry) => entry.key)),
                read:() => {
                    const settings = {}, defaults = [];
                    for (const entry of transferable) {
                        if (entry.override.present) settings[entry.key] = entry.override.value;
                        else defaults.push(entry.key);
                    }
                    return {settings,defaults};
                },
                mayImport:() => {
                    if (!dirty()) return true;
                    toolbar.querySelector('[data-save-status]').textContent = 'Save All or reload to drop unsaved edits before importing.';
                    return false;
                },
                stage:({values}) => {
                    for (const [key,{present,value}] of values) rowFor(key)?.chimSetDraft?.(present,value);
                    const changed = drafts.filter((draft) => draft.changed());
                    revealCards(changed.map((draft) => draft.form));
                    syncSaveAll();
                    if (changed.length) activate(changed[0].form.closest('[data-category]')?.dataset.category || activeTab);
                    return changed.length;
                },
            });
            bindCategoryTabs(Object.entries(globalCategories));
            // Connectors: current values, mirrors and the typed picker over the rows wired above.
            disposeConnectors?.();
            disposeConnectors = null;
            if (connectorsHtml !== null) {
                const globalEntries = new Map(entries.map((entry) => [entry.key,entry]));
                // Chat modes list chat connectors only, as the chat fallback does.
                const chatChoices = choicesFor({key:'llm.dialogue_fallback_connector_id'},data.choices);
                const wired = connectorView.wire({container,uiBase,entryOf:(key) => globalEntries.get(key),choices:data.choices,itt,zeroOff,settingLabel,settingTab,categories:globalCategories,activate,
                    decisionChoices:(key) => rowChoices.get(rowId(true,key)) ?? null,chatModes:Array.isArray(chatModes?.items) ? chatModes.items : null,chatChoices,
                    api:(path, body, method) => api(path,body,method)});
                disposeConnectors = wired.dispose;
            }
            // Global rows hold their own value; a row shows "Global" once it is saved, otherwise the built-in default applies.
            const globalNote = (row) => row.elements?.namedItem('mode')?.value === 'override' ? 'Global value' : 'Built-in default';
            // A moved row is found under its own page and opens it there.
            mountFinder(container,findableRows((row) => relocated[row.dataset.key]?.[0] || globalCategories[row.closest('[data-category]')?.dataset.category] || '',
                (row) => relocated[row.dataset.key] && movedCard?.hidden ? 'On the ' + relocated[row.dataset.key][0] + ' page' : globalNote(row))
                .map((item) => ({...item,go:() => {
                    const home = relocated[item.row.dataset.key];
                    if (home && movedCard?.hidden) { navigate(`${uiBase}/configuration?${home[1]}#${rowId(true,item.row.dataset.key)}`,document.getElementById('settings-find-input') || item.row); return; }
                    activate(item.row.closest('[data-category]').dataset.category); revealRow(item.row,item.control);
                }})));
        }
        // Common: the starred settings (ui.favorite_settings, shared with the in-game Settings window). A starred row is
        // moved into the Common panel and put back where it was when unstarred; a star saves at once, apart from Save All.
        const FAVORITES_KEY = 'ui.favorite_settings';
        const mountCommon = (entries) => {
            const panel = container.querySelector('#panel-common');
            const stored = entries.find((entry) => entry.key === FAVORITES_KEY);
            if (!panel || !stored) return;
            let saved = {present:stored.override.present,value:String(stored.effective?.value ?? '')};
            const listed = () => saved.value.split(',').filter(Boolean);
            const labelOf = new Map(entries.map((entry) => [entry.key,settingLabel(entry.key)]));
            panel.innerHTML = `<section class="settings-group content-section" data-group="Common" aria-labelledby="group-global-common">
                <h2 class="settings-group-title" id="group-global-common">Common settings</h2>
                <div class="provider-grid" data-common-rows><p class="settings-note">The settings you star, here and in the game's Settings window. Star a setting on any tab to add it; unstar it to put it back.</p>
                <p class="settings-note" data-common-elsewhere hidden></p><p class="settings-note" data-common-empty hidden>No starred settings yet.</p></div></section>`;
            const rows = panel.querySelector('[data-common-rows]');
            const homes = new Map();
            const forms = new Map([...container.querySelectorAll('form[data-scope="global"][data-key]')]
                .filter((form) => !form.closest('[data-relocated]')).map((form) => [form.dataset.key,form]));
            const place = () => {
                const keys = listed();
                for (const [key,home] of homes) {
                    if (keys.includes(key)) continue;
                    const form = forms.get(key);
                    home.marker.replaceWith(form);
                    form.dataset.category = home.category;
                    form.classList.toggle('is-advanced',home.advanced);
                    form.hidden = activeTab !== home.category;
                    homes.delete(key);
                }
                for (const key of keys) {
                    const form = forms.get(key);
                    if (!form) continue;
                    if (!homes.has(key)) {
                        const marker = document.createComment('common:' + key);
                        form.before(marker);
                        homes.set(key,{marker,category:form.dataset.category,advanced:form.classList.contains('is-advanced')});
                    }
                    form.dataset.category = 'common';
                    form.classList.remove('is-advanced');
                    form.hidden = activeTab !== 'common';
                    rows.append(form);
                }
                // Starred settings edited on another page (Player) are linked, not moved.
                const elsewhere = keys.filter((key) => !forms.has(key) && labelOf.has(key));
                const note = rows.querySelector('[data-common-elsewhere]');
                note.hidden = !elsewhere.length;
                note.innerHTML = elsewhere.length ? 'Also starred, on the <a data-settings-destination href="' + escape(uiBase)
                    + '/configuration?tab=player">Player</a> page: ' + elsewhere.map((key) => escape(labelOf.get(key))).join(', ') + '.' : '';
                rows.querySelector('[data-common-empty]').hidden = keys.length > 0;
                for (const [key,form] of forms) {
                    const star = form.querySelector('[data-favorite]');
                    const on = keys.includes(key);
                    // The icon alone toggles; its name and pressed state carry the meaning for assistive technology.
                    star.textContent = on ? '★' : '☆';
                    star.title = on ? 'Remove from Common' : 'Add to Common';
                    star.setAttribute('aria-pressed',String(on));
                }
            };
            for (const [key,form] of forms) {
                const star = document.createElement('button');
                star.type = 'button';
                star.className = 'setting-action';
                star.dataset.favorite = '';
                star.setAttribute('aria-label','Show ' + (labelOf.get(key) || key) + ' on the Common tab');
                // The star leads the title row, left of the setting's icon; rows without a title keep it with their actions.
                (form.querySelector('.provider-title') || form.querySelector('[data-actions]') || form.querySelector('.setting-control') || form).prepend(star);
                star.addEventListener('click', async () => {
                    const keys = listed();
                    const value = (keys.includes(key) ? keys.filter((item) => item !== key) : [...keys,key]).join(',');
                    const status = form.querySelector('[data-status]');
                    for (const other of container.querySelectorAll('[data-favorite]')) other.disabled = true;
                    try {
                        const result = await api('/config/' + encodeURIComponent(FAVORITES_KEY),{present:true,value,expected:saved});
                        saved = {present:true,value:String(result?.item?.value ?? value)};
                        if (status) status.textContent = '';
                        place();
                    } catch (error) {
                        if (status) status.textContent = error.status === 409 ? 'Starred settings changed elsewhere. Reload Settings and try again.' : error.message;
                    } finally {
                        for (const other of container.querySelectorAll('[data-favorite]')) other.disabled = false;
                    }
                });
            }
            place();
        };
        // Global Inline narration card: the optional Narrator voice and NPC voice prompts, when the prompt catalog lists
        // them, beside the shared one, and which one the mode now chosen in the card uses (staged or saved). A failed or slow read leaves the
        // shared link alone; nothing here changes a setting.
        async function mountInlinePrompts(token) {
            const box = container.querySelector('[data-inline-prompts]');
            if (!box) return;
            const promptHref = (id) => `${uiBase}/configuration?tab=prompts&prompt=${encodeURIComponent(id)}`;
            const shared = 'general_instructions_inline_narration';
            const variants = [['narrator','general_instructions_inline_narration_narrator','Narrator voice'],
                ['npc','general_instructions_inline_narration_npc','NPC voice and Subtitles only']];
            let listed = null;
            if (apiRoot) {
                const controller = new AbortController();
                const timer = window.setTimeout(() => controller.abort(),8000);
                try {
                    const response = await fetch(`${apiRoot}/prompt-templates`,{cache:'no-store',credentials:'same-origin',headers:{Accept:'application/json'},signal:controller.signal});
                    const read = response.ok ? await response.json() : null;
                    if (Array.isArray(read?.templates)) listed = new Map(read.templates.filter((item) => typeof item?.id === 'string').map((item) => [item.id,item]));
                } catch { listed = null; } finally { window.clearTimeout(timer); }
            }
            if (disposed || token !== generation || !box.isConnected) return;
            // Without the mode prompts (an older server, or a failed read) the shared sentence stays as it is.
            const present = variants.filter(([,id]) => listed?.get(id)?.editable === true);
            if (!present.length) return;
            const link = (key,id,text) => `<a data-settings-destination${key ? ` data-inline-prompt="${key}"` : ''} href="${escape(promptHref(id))}">${escape(text)}</a>`;
            box.querySelector('p').innerHTML = `Stage-direction wording in Prompts Manager: the shared ${link('shared',shared,'Inline narration instructions')}, `
                + 'and optional wording for one mode: ' + present.map(([mode,id,label]) => link(mode,id,label)).join(' · ') + '.';
            const current = box.querySelector('[data-inline-prompt-current]');
            // An active Custom Prompt is known only to a request allowed to edit wording; otherwise this is null.
            const saved = (id) => {
                const override = listed.get(id)?.override;
                if (!override || override.writable !== true) return null;
                return override.state === 'active';
            };
            const modeForm = container.querySelector('form[data-key="dialogue.inline_narration.mode"]');
            const sync = () => {
                const control = modeForm?.elements?.namedItem('value');
                const value = control ? String(control.value) : '';
                const option = control?.selectedOptions?.[0]?.textContent?.trim() || '';
                for (const item of box.querySelectorAll('[data-applies]')) item.removeAttribute('data-applies');
                const variant = value === 'narrator' ? present.find(([mode]) => mode === 'narrator')
                    : ['npc','text_only'].includes(value) ? present.find(([mode]) => mode === 'npc') : null;
                if (!variant) {
                    current.textContent = value === 'disabled' ? 'With NPC stage directions off, none of these prompts is used.' : '';
                    current.hidden = value !== 'disabled';
                    return;
                }
                const [mode,id,label] = variant;
                const named = escape(option ? `${option} mode` : 'This mode');
                const own = saved(id);
                const sharedSaved = saved(shared);
                const active = own === true || (own === false && sharedSaved === false) ? mode
                    : own === false && sharedSaved === true ? 'shared' : null;
                if (active) box.querySelector(`[data-inline-prompt="${active}"]`)?.setAttribute('data-applies','');
                const modeLink = link('',id,label + ' prompt');
                current.innerHTML = own === true ? `${named} uses the Custom Prompt of the ${modeLink}.`
                    : active === 'shared' ? `${named} uses the shared Custom Prompt.`
                        : active === mode ? `${named} uses the default wording of the ${modeLink}.`
                            : `${named} uses its saved wording first, then saved shared wording, then the default wording of the ${modeLink}.`;
                current.hidden = false;
            };
            // Choosing, Reset and Save all pass through these events; read the control once they settle.
            for (const type of ['change','input','click']) modeForm?.addEventListener(type,() => window.setTimeout(sync,0));
            sync();
        }
        // Keep category keyboard navigation identical in both scopes.
        const bindCategoryTabs = (available) => {
            toolbar.querySelector('[data-save-all]')?.addEventListener('click',saveAll);
            // Plain clicks switch global categories in place, keeping drafts in every category; modifier clicks stay native.
            if (page === 'globals') for (const link of sectionLinks) link.addEventListener('click', (event) => {
                if (disposed || event.defaultPrevented || event.button !== 0 || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
                event.preventDefault();
                activate(link.dataset.settingsSection);
            });
            for (const button of container.querySelectorAll('[data-tab]')) button.addEventListener('click',() => activate(button.dataset.tab));
            container.querySelector('[role=tablist]')?.addEventListener('keydown', (event) => {
                const buttons = [...container.querySelectorAll('[data-tab]')];
                const current = buttons.indexOf(event.target);
                if (current < 0 || !['ArrowLeft','ArrowRight','Home','End'].includes(event.key)) return;
                event.preventDefault();
                const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1
                    : (current + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length;
                activate(buttons[next].dataset.tab);
                buttons[next].focus();
            });
            const query = new URLSearchParams(window.location.search);
            // Old row links may still point to Connectors for either of these switches.
            const questLink = page === 'globals' && ['quest.engine.enabled','quest.creation.enabled']
                .some((key) => window.location.hash === '#' + rowId(true,key));
            // A row link opens the category that holds the row.
            const linked = page === 'globals' && window.location.hash.length > 1 ? (() => {
                try { return document.getElementById(decodeURIComponent(window.location.hash.slice(1))); } catch { return null; }
            })() : null;
            const linkedTab = container.contains(linked) && !linked.closest('[data-relocated]') ? linked.closest('.settings-panel[data-category]')?.dataset.category : null;
            const requestedTabs = page === 'globals' ? [questLink ? 'world' : null,linkedTab] : [query.get('profile_tab')];
            const initialTab = [...requestedTabs,query.get('settings_tab')].find((tab) => available.some(([key]) => key === tab));
            if (page === 'globals') paintMore();
            activate(initialTab ?? available[0][0]);
            if (page !== 'globals') return;
            panelWatch?.disconnect();
            panelWatch = new MutationObserver(paintJump);
            container.querySelectorAll('.settings-panel[data-category]').forEach((panel) => panelWatch.observe(panel,{childList:true}));
            // A row link also shows its row: on load, and when the shell's search links to another row of this page.
            const revealLinked = () => {
                let control = null;
                try { control = document.getElementById(decodeURIComponent(window.location.hash.slice(1))); } catch { return; }
                const row = control?.closest('.setting-row');
                if (!row || !container.contains(row) || row.closest('[data-relocated]')) return;
                activate(row.closest('.settings-panel[data-category]')?.dataset.category);
                revealRow(row,control);
            };
            if (linkedTab) revealLinked();
            window.addEventListener('hashchange',revealLinked);
            disposeHashLinks = () => window.removeEventListener('hashchange',revealLinked);
        };
        // A named profile's categorised settings editor: category tabs, the saved differences, Add override (which lists
        // the settings that follow Global), the rows (renderRow and wireSettings) and Find a setting. `title` and `hint` are trusted HTML.
        const overridesSection = (title, hint) => `<section class="provider-card profile-global-overrides" aria-labelledby="profile-overrides-title"><div class="provider-head"><div class="provider-title"><div class="provider-icon" aria-hidden="true">🌐</div><h2 id="profile-overrides-title">${title}</h2></div></div>
            <small class="profile-overrides-hint">${hint}</small>
            ${categoryTabs(Object.entries(categories))}
            <div class="profile-override-filter"><button type="button" class="btn-secondary" data-show-inherited aria-pressed="false">+ Add override</button>
                <small class="hint" data-show-inherited-hint>Lists the settings that follow Global, so you can add an override.</small></div>
            ${Object.keys(categories).map((key) => `<div role="tabpanel" id="panel-${key}" aria-labelledby="tab-${key}" data-category="${key}"><div class="prof-ovr-list" data-overrides="${key}"></div><p class="prof-ovr-empty" data-overrides-empty hidden></p></div>`).join('')}
            </section>`;
        // Fills and wires the overridesSection on this page. sectionOf and noteOf describe the page's other findable rows.
        const mountOverrides = (rawEntries, profileId, inheritedOf, options, sectionOf = () => '', noteOf = () => '') => {
            const section = container.querySelector('.profile-global-overrides');
            // Paired switches share one row; the raw entries stay with presets and the profile's other readers.
            const entries = withPairs(rawEntries.filter(editable));
            for (const key of Object.keys(categories)) {
                const rows = entries.filter((entry) => settingTab(entry) === key);
                if (!rows.length) continue;
                // Each row inherits the next level until it sets its own value; NPC overrides stay in the NPC editor.
                section.querySelector('[data-overrides="' + key + '"]').innerHTML =
                    groupCards(rows,(entry) => renderRow(entry,null,key,false),'profile-' + key,key);
            }
            wireSettings(entries,false,profileId,inheritedOf,options);
            const inheritedToggle = section.querySelector('[data-show-inherited]');
            const inheritedHint = section.querySelector('[data-show-inherited-hint]');
            let showInherited = false;
            const syncInherited = () => {
                inheritedToggle.setAttribute('aria-pressed',String(showInherited));
                inheritedToggle.textContent = showInherited ? 'Show differences only' : '+ Add override';
                inheritedHint.textContent = showInherited ? 'Settings that follow Global are listed; choose Add override on one, then Save All.'
                    : 'Lists the settings that follow Global, so you can add an override.';
                for (const group of section.querySelectorAll('[data-overrides] .settings-group')) {
                    const forms = [...group.querySelectorAll('form[data-key]')];
                    for (const form of forms) form.hidden = !showInherited && form.dataset.listed !== 'true';
                    group.hidden = forms.every(form => form.hidden);
                }
                // A category whose rows are all hidden (or that has none) says so instead of showing an empty box.
                for (const panel of section.querySelectorAll('[role=tabpanel]')) {
                    const empty = panel.querySelector('[data-overrides-empty]');
                    const shown = [...panel.querySelectorAll('form[data-key]')].some(form => !form.hidden);
                    empty.hidden = shown;
                    if (panel.querySelector('form[data-key]')) empty.textContent = rowWords.empty;
                    // Models are Global only, so a profile's Models category explains where they are set.
                    else if (panel.dataset.category === 'global-connectors') empty.innerHTML = `Models are not set per profile. They are set in <a data-settings-destination href="${escape(uiBase)}/configuration?tab=settings&amp;settings_tab=global-connectors">Global settings</a>.`;
                    else empty.textContent = 'No profile settings in this category.';
                }
            };
            inheritedToggle.addEventListener('click',() => { showInherited = !showInherited; syncInherited(); });
            syncInherited();
            // Finding a setting opens its category; an inherited row is listed and its set button focused.
            const listedRow = (row) => Boolean(row.dataset.key) && section.contains(row);
            mountFinder(section,findableRows(
                (row) => categories[row.closest('[role=tabpanel]')?.dataset.category] || sectionOf(row),
                (row) => listedRow(row) ? (row.elements.mode.value === 'override' ? rowWords.listed : 'Follows Global') : noteOf(row))
                .map((item) => ({...item,go:() => {
                    const panel = item.row.closest('[role=tabpanel]');
                    if (panel) activate(panel.dataset.category);
                    if (listedRow(item.row)) { item.row.dataset.listed = 'true'; syncInherited(); }
                    revealRow(item.row,item.control.disabled ? item.row.querySelector('[data-override]') : item.control);
                }})),section.querySelector('[role=tablist]'));
            bindCategoryTabs(Object.entries(categories));
        };
        // The protected record that held NPC Defaults: it keeps any kept NPC exceptions (and a historical prompt, left untouched).
        // GET /config reports its ID at the top level; llm_routing is accepted as a fallback. `id` is a positive ID or null; `reported` says whether the server named one at all.
        const npcDefaultsId = (config) => {
            const routing = config?.llm_routing;
            const top = Boolean(config) && Object.hasOwn(config,'npc_defaults_profile_id');
            const reported = top || Boolean(routing && typeof routing === 'object' && Object.hasOwn(routing,'npc_defaults_profile_id'));
            const value = top ? config.npc_defaults_profile_id : routing?.npc_defaults_profile_id;
            return {id:Number.isSafeInteger(value) && value > 0 && value <= 2147483647 ? value : null,reported,value};
        };
        async function showProfiles(id = null) {
            const token = ++generation;
            const pageQuery = new URLSearchParams(window.location.search);
            let search = pageQuery.get('profile_q') ?? '';
            const profileQuery = (offset, term) => new URLSearchParams({limit:'50',offset:String(offset),order:'id',q:term});
            const requestedOffset = pageQuery.get('profile_offset');
            let profileOffset = pageQuery.getAll('profile_offset').length === 1 && /^\d+$/.test(requestedOffset ?? '') && Number.isSafeInteger(Number(requestedOffset)) ? Math.floor(Number(requestedOffset) / 50) * 50 : 0;
            // Global values and the protected record's ID; a failed read leaves the inherited values unread.
            const configRead = api('/config').catch(() => null);
            let profiles = await api('/profile?' + profileQuery(profileOffset,search));
            if (profiles?.total > 0 && profileOffset >= profiles.total) {
                profileOffset = Math.floor((profiles.total - 1) / 50) * 50;
                if (disposed || token !== generation) return;
                profiles = await api('/profile?' + profileQuery(profileOffset,search));
            }
            const validPage = (value, offset) => value && Number.isSafeInteger(value.total) && value.total >= 0 && value.offset === offset && value.limit === 50 && Array.isArray(value.items)
                && value.items.length === Math.min(50,Math.max(0,value.total - offset)) && new Set(value.items.map(item=>item?.id)).size === value.items.length
                && value.items.every(item=>item && Number.isSafeInteger(item.id) && item.id > 0 && (item.label===null || typeof item.label==='string'));
            if (!validPage(profiles,profileOffset) || (profiles.total > 0 && profileOffset >= profiles.total)) throw new Error('The profile page changed or is incomplete. Reload Profiles to check.');
            if (profiles.total === 0) profileOffset = 0;
            const config = await configRead;
            if (disposed || token !== generation) return;
            // The protected record is not a named profile: its kept NPC exceptions are shown on Global Settings.
            const defaultsId = npcDefaultsId(config).id;
            const globalSettingsUrl = escape(uiBase) + '/configuration?tab=settings';
            const protectedPlaceholder = id !== null && id === defaultsId
                ? `<div class="connector-placeholder" role="note"><div class="connector-placeholder-title">Not a named profile</div><div>This record keeps any kept NPC exceptions. Review them in <a data-settings-destination href="${globalSettingsUrl}">Global Settings</a>.</div></div>` : '';
            selected = protectedPlaceholder ? null : id ?? profiles.items.find(item => item.id !== defaultsId)?.id ?? null;
            profileReadAt = Date.now();
            const [data, record, defaultsRead] = selected ? await Promise.all([
                api(`/profile/${selected}/settings`),
                api(`/profile/${selected}`).then(response => response.item),
                defaultsId ? api(`/profile/${defaultsId}/settings`).catch(() => null) : null,
            ]) : [null, null, null];
            if (selected) verifyProfile(record, selected);
            if (disposed || token !== generation) return;
            drafts = [];
            summaryPath = selected ? `/profile/${selected}/settings` : null;
            // The order an NPC assigned to this profile resolves a setting in.
            const overridesHint = 'Only the settings this profile changes are saved here; everything else follows <a data-settings-destination href="'
                + escape(uiBase) + '/configuration?tab=settings">Global Settings</a>. An NPC’s own override on its NPC page still wins. Off, 0 and blank are saved differences too.';
            // Donor connector rows (core_profiles.php $connectorGroups): icon, title, description, select. Empty means inherit here.
            // Chat: one row per chat mode (Settings → Models); empty uses that mode's own connector. Each saves through
            // /profile/{id}/chat-mode/{key}. The Dialogue Fallback is not edited here and its saved value is left untouched.
            const llmChoices = data?.choices?.diary_connector_id || [];
            const chatModeRows = (data?.chat_modes || []).map((mode) => {
                const modeConnector = llmChoices.find((choice) => Number(choice.id) === Number(mode.mode_connector_id));
                return ['chat_mode_' + mode.mode_key,mode.name,'Chat connector NPCs on this profile use in the ' + escape(mode.name) + ' chat mode.',
                    {choices:'diary_connector_id',value:mode.connector_id,chatMode:mode.mode_key,
                        empty:modeConnector ? 'Chat mode default (' + connectorTitle(modeConnector) + ')' : 'Chat mode default'}];
            });
            const connectorGroups = [
                ...(chatModeRows.length ? [['Chat','The language model NPCs on this profile reply with, per chat mode.',chatModeRows]] : []),
                ['Other Connectors','Voice and image services used by this profile.',[
                    ['tts_connector_id','TTS Connector','Voice synthesis connector used for spoken output.'],
                    ['itt_connector_id','ITT Connector','Image-to-text connector used for vision.']]],
                // Diaries use only this profile's own choice: empty is None (no diary connector), never Global or a fallback.
                // The choices are the LLM connectors the profile read lists for the Diary connector.
                ['Diary','Diaries written through this profile.',[
                    ['diary_connector_id','Diary Connector','Used for diaries of NPCs assigned this profile.'
                        + ' None inherits the global diary model.',
                        {choices:'diary_connector_id',empty:'None'}]]],
            ];
            const connectorCard = ([field,title,description,{choices = field,empty = 'Global',warning = '',value = record[field],chatMode = ''} = {}]) => {
                const id = 'profile-connector-' + field.replaceAll('_','-');
                const describedBy = (warning ? id + '-warning ' : '') + id + '-status';
                return `<form class="setting-row connector-option-card" data-connector="${escape(field)}"${chatMode ? ` data-chat-mode="${escape(chatMode)}"` : ''}><div class="setting-key"><label class="setting-label" for="${escape(id)}">${escape(title)}</label></div>`
                    + `<div class="setting-desc">${description}</div><div class="setting-control"><select id="${escape(id)}" name="value" aria-describedby="${escape(describedBy)}">${options(data.choices[choices] || [],value,escape(empty))}</select></div>`
                    + (warning ? `<small class="hint" id="${id}-warning">${warning}</small>` : '')
                    + `<p class="setting-status" id="${id}-status" data-status role="status"></p></form>`;
            };
            container.innerHTML = `
                <div class="llm-layout">
                    <details class="llm-left profile-picker" open>
                        <summary>Switch Profile</summary>
                        <div class="profile-picker-content">
                        <div class="sidebar-action-grid profile-tools" role="group" aria-label="Profile actions"><button type="button" class="btn-save" data-new-profile>New</button><button type="button" class="btn-secondary" data-profile-rules>Assignment rules</button><button type="button" class="btn-secondary" data-profile-starters>Starter profiles</button></div>
                        <form data-profile-search class="profile-search list-filters"><label for="profile-search-input">Find a profile</label><div class="profile-search-row"><input type="search" id="profile-search-input" name="q" value="${escape(search)}" placeholder="Name"><button type="submit" class="btn-secondary">Search</button></div></form>
                        <p data-profile-page role="status"></p><div class="conn-list" data-profile-list></div>
                        <nav class="profile-page-actions" aria-label="Profile pages"><button type="button" class="btn-secondary" data-profile-prev>Previous</button><button type="button" class="btn-secondary" data-profile-next>Next</button><button type="button" class="btn-secondary" data-profile-refresh>Refresh list</button></nav>
                        </div>
                    </details>
                    <div class="llm-right">
                        ${record ? `<div class="profile-editor-toolbar"><div><div class="profile-editor-toolbar-label">Editing Profile</div><div class="profile-editor-toolbar-name">${escape(profileTitle(record))}</div></div><div class="settings-toolbar-actions" data-profile-toolbar></div></div><div data-profile-presets></div>
                        <section class="connector-card profile-core-card" aria-labelledby="group-profile-core"><h2 class="connector-title" id="group-profile-core">Profile Core</h2>
                            <form data-core>
                                <div class="profile-core-grid">
                                <div class="setting-row profile-core-compact-field"><label class="setting-label" for="profile-core-label">Name</label><input type="text" id="profile-core-label" name="label" value="${escape(record.label)}"><small class="hint">Name shown when assigning this profile.</small></div>
                                </div>
                                <div class="setting-row profile-prompt-field"><label class="setting-label" for="profile-core-prompt">Profile Prompt</label>
                                    <label class="profile-prompt-unset chim-keep-case"><input type="checkbox" name="prompt_unset" aria-describedby="profile-core-prompt-source"${record.prompt === null ? ' checked' : ''}> No Profile Prompt</label>
                                    <textarea id="profile-core-prompt" name="prompt" rows="4" aria-describedby="profile-core-prompt-source profile-core-status"${record.prompt === null ? ' disabled' : ''}>${escape(record.prompt)}</textarea>
                                    <small class="hint" id="profile-core-prompt-source" data-prompt-source></small><p class="setting-status" id="profile-core-status" data-status role="status"></p></div>
                            </form></section>
                        <section class="connector-card profile-connectors-card" aria-labelledby="group-profile-connectors"><h2 class="connector-title" id="group-profile-connectors">Connector Selection</h2>
                            <div class="connector-selection-grid">${connectorGroups.map(([title,description,fields]) => `<section class="connector-group-card"><h3 class="connector-group-title">${title}</h3><div class="connector-group-subtitle">${description}</div><div class="connector-group-fields">${fields.map(connectorCard).join('')}</div></section>`).join('')}</div>
                            <h3 class="provider-subsection-title">Effective Connectors</h3>${Object.entries(data.connectors).map(([label,item]) => readonlyRow(escape(label),`<span data-summary="${escape(label)}">${escape(statusText(item))}</span>`)).join('')}</section>
                        ${overridesSection('Differences from Global',overridesHint)}` : protectedPlaceholder || '<div class="connector-placeholder"><div class="connector-placeholder-title">No profile selected</div><div>Create a profile to add overrides.</div></div>'}
                    </div>
                </div>`;
            const picker = container.querySelector('.profile-picker');
            picker.open = !record || !window.matchMedia('(max-width: 760px)').matches;
            // The page toolbar saves this profile's drafts.
            toolbar.innerHTML = '';
            if (record) {
                toolbar = container.querySelector('[data-profile-toolbar]');
                toolbar.innerHTML = '<span class="settings-status" data-save-status role="status"></span>'
                    + '<button type="button" class="btn-save" data-save-all>Save All</button>';
            }
            syncSaveAll();
            const list = container.querySelector('[data-profile-list]'), pageStatus = container.querySelector('[data-profile-page]');
            const previous = container.querySelector('[data-profile-prev]'), next = container.querySelector('[data-profile-next]'), reload = container.querySelector('[data-profile-refresh]');
            let listReading = false, listSequence = 0;
            const current = () => !disposed && token === generation;
            const renderProfilePage = () => {
                list.innerHTML = profiles.items.map(item => {
                    const saved = item.id === selected && record ? {...item,...record} : item;
                    // The donor's connector lines in its order (TTS, then ITT); an unset one inherits.
                    const lines = Object.entries({tts_connector_id:'TTS Connector',itt_connector_id:'ITT Connector'}).map(([field,label]) => {
                        const set = saved[field] !== null && saved[field] !== undefined;
                        const value = set ? escape((data?.choices[field] || []).find(choice => Number(choice.id) === Number(saved[field])) ? connectorTitle((data?.choices[field] || []).find(choice => Number(choice.id) === Number(saved[field]))) : 'Missing connector') : 'Global';
                        return `<div class="pf-line${set ? '' : ' is-inherit'}"><span class="pf-key">${label}</span><span class="pf-val">${value}</span></div>`;
                    }).join('');
                    // The protected record is not a named profile, so it is not listed; its prompt and exceptions are in Settings.
                    if (saved.id === defaultsId) return '';
                    return `<a class="conn-li${saved.id === selected ? ' active' : ''}"${saved.id === selected ? ' aria-current="page"' : ''} data-settings-destination href="${escape(uiBase)}/configuration?${escape(new URLSearchParams({tab:'profiles',profile:String(saved.id),profile_offset:String(profileOffset),profile_q:search}))}"><div class="head"><div class="title chim-keep-case">${escape(profileTitle(saved))}</div></div>${lines ? `<div class="pf-lines">${lines}</div>` : ''}</a>`;
                }).join('') || '<p>No profiles.</p>';
                pageStatus.textContent = (profiles.total ? (profileOffset + 1) + '–' + (profileOffset + profiles.items.length) + ' of ' + profiles.total + ' profiles.' : (search ? 'No matching profiles.' : ''))
                    + (selected && !profiles.items.some(item=>item.id===selected) ? ' Editing ' + (record ? '“' + profileTitle(record) + '”' : 'a profile') + ' from another list page.' : '');
                try {
                    const destination = new URL(window.location.href);
                    destination.searchParams.set('profile_offset',String(profileOffset));
                    if (search) destination.searchParams.set('profile_q',search);
                    else destination.searchParams.delete('profile_q');
                    if (selected) destination.searchParams.set('profile',String(selected));
                    window.history.replaceState(window.history.state,'',destination);
                } catch { /* Record links still retain the page when history access is unavailable. */ }
            };
            profilePageControls = () => {
                const locked = listReading || busy || writes > 0 || uncertainDeletion || profileListFrozen || drafts.some(draft=>draft.saving());
                previous.disabled = locked || profileOffset === 0;
                next.disabled = locked || profileOffset + 50 >= profiles.total;
                reload.disabled = locked;
            };
            // Update only sidebar records, keeping every existing editor and draft binding intact.
            const readProfilePage = async (requested, term = search) => {
                if (!current() || listReading || uncertainDeletion || profileListFrozen) return;
                if (busy || writes || drafts.some(draft=>draft.saving())) { pageStatus.textContent = 'Wait for the current save before refreshing profiles.'; return; }
                const sequence = ++listSequence;
                listReading = true; profilePageControls(); pageStatus.textContent = 'Loading profiles…';
                try {
                    for (let attempt=0;attempt<2;attempt++) {
                        const result = await api('/profile?' + profileQuery(requested,term));
                        if (!current() || sequence !== listSequence || uncertainDeletion || profileListFrozen) return;
                        if (!validPage(result,requested)) throw new Error('The profile page changed or is incomplete. Refresh list to check.');
                        if (result.total > 0 && requested >= result.total) {
                            if (attempt) throw new Error('The profile list changed again. Refresh list to check.');
                            requested = Math.floor((result.total - 1) / 50) * 50;
                            continue;
                        }
                        profiles = result;
                        search = term;
                        profileOffset = result.total ? requested : 0;
                        renderProfilePage();
                        return;
                    }
                } catch (error) { if (current() && sequence === listSequence) pageStatus.textContent = 'Profile page not refreshed. ' + error.message + ' Your editor is kept.'; }
                finally { if (current() && sequence === listSequence) { listReading = false; profilePageControls(); } }
            };
            const searchForm = container.querySelector('[data-profile-search]');
            searchForm.addEventListener('submit', event => {
                event.preventDefault();
                readProfilePage(0,searchForm.elements.q.value.trim());
            });
            previous.addEventListener('click',()=>{if(profileOffset>0)readProfilePage(Math.max(0,profileOffset-50));});
            next.addEventListener('click',()=>{if(profileOffset+50<profiles.total)readProfilePage(profileOffset+50);});
            reload.addEventListener('click',()=>readProfilePage(profileOffset));
            renderProfilePage(); profilePageControls();
            let definitions = data?.settings ?? null;
            // Import needs the catalog; if it cannot be read, Import refuses files while New and Assignment Rules still work.
            if (!definitions) { try { definitions = (await api('')).entities.find((entry) => entry.name === 'config').settings; } catch { definitions = null; } }
            window.ChimSettingsTransfer.bind(container, {
                api,uiBase,page,record,definitions,isCurrent:current,
                mayCreate:() => {
                    if (!uncertainCreation && !uncertainDeletion && !busy && !writes) return true;
                    const status = container.querySelector('[data-transfer-status]');
                    status.textContent = uncertainCreation || uncertainDeletion
                        ? 'Reload to inspect the saved profile list before creating a profile.'
                        : 'Wait for the current write to finish.';
                    return false;
                },
                onUnknownCreation:() => { uncertainCreation = true; },
            });
            disposeRules?.();
            disposeRules = window.ChimProfileRules.bind(container.querySelector('[data-profile-rules]'),{apiBase,uiBase});
            disposeStarters?.();
            disposeStarters = window.ChimProfileStarters.bind(container.querySelector('[data-profile-starters]'),{apiBase,rulesButton:container.querySelector('[data-profile-rules]'),onChange:() => container.querySelector('[data-profile-refresh]')?.click()});
            const newButton = container.querySelector('[data-new-profile]');
            newButton.addEventListener('click',async () => {
                if (uncertainCreation || newButton.dataset.created || !mayLeave()) return;
                busy = true;
                newButton.disabled = true;
                const controls = [...container.querySelectorAll('input,select,textarea,button')].map((control) => [control,control.disabled]);
                for (const [control] of controls) control.disabled = true;
                const notice = container.querySelector('[data-transfer-status]');
                notice.textContent = 'Creating profile…';
                try {
                    const result = await api('/profile',{label:'New Profile'},'POST');
                    if (!Number.isSafeInteger(result.item?.id) || result.item.id < 1) throw new Error('Invalid creation response.');
                    if (disposed) return;
                    newButton.dataset.created = String(result.item.id);
                    profileListFrozen = true;
                    drafts = [];
                    busy = false;
                    const destination = uiBase + '/configuration?tab=profiles&profile=' + result.item.id;
                    notice.innerHTML = 'Profile created. <a href="' + escape(destination) + '">Open profile</a>';
                    try { window.location.assign(destination); } catch { /* The saved-profile link remains usable. */ }
                } catch (error) {
                    if (disposed) return;
                    uncertainCreation = !error.status || error.status >= 500;
                    notice.textContent = uncertainCreation
                        ? 'Creation outcome unknown. Check the profile list before creating another. This button will not retry.' : error.message;
                } finally {
                    busy = false;
                    if (!newButton.dataset.created) for (const [control,disabled] of controls) control.disabled = disabled;
                    if (!disposed) newButton.disabled = uncertainCreation || Boolean(newButton.dataset.created);
                    profilePageControls();
                }
            });
            if (!record) return;
            const deleteButton = document.createElement('button');
            deleteButton.type = 'button';
            deleteButton.textContent = 'Delete';
            deleteButton.className = 'btn-danger';
            container.querySelector('.sidebar-action-grid').append(deleteButton);
            deleteButton.addEventListener('click', () => {
                if (busy || writes || uncertainCreation || uncertainDeletion) return;
                const dialog = document.createElement('dialog');
                dialog.className = 'chim-settings transfer-dialog';
                dialog.setAttribute('aria-labelledby', 'chim-delete-title');
                dialog.innerHTML = '<form><h2 id="chim-delete-title">Delete profile</h2><p data-question></p><p>Deletion cannot be undone. A profile assigned to NPCs or rules cannot be deleted.</p><p data-error role="alert"></p><div class="transfer-actions"><button type="button" data-cancel>Cancel</button><button type="submit" class="btn-danger">Delete profile</button></div></form>';
                const savedName = container.querySelector('.profile-editor-toolbar-name').textContent;
                dialog.querySelector('[data-question]').textContent = `Permanently delete “${savedName}”?${drafts.some((draft) => draft.changed()) ? ' Unsaved edits to this profile will be discarded only if deletion succeeds.' : ''}`;
                const controls = [...container.querySelectorAll('input,select,textarea,button')].map((control) => [control,control.disabled]);
                const cancel = dialog.querySelector('[data-cancel]');
                const submit = dialog.querySelector('[type=submit]');
                let pending = false;
                let deleted = false;
                const close = () => { if (!pending) dialog.close(); };
                cancel.addEventListener('click', close);
                chimFrameDialog(dialog, {foot: dialog.querySelector('.transfer-actions'), cancel});
                dialog.addEventListener('cancel', (event) => { event.preventDefault(); close(); });
                dialog.addEventListener('close', () => dialog.remove(), {once:true});
                dialog.querySelector('form').addEventListener('submit', async (event) => {
                    event.preventDefault();
                    if (pending || deleted || uncertainDeletion) return;
                    pending = busy = true;
                    cancel.disabled = submit.disabled = true;
                    for (const [control] of controls) control.disabled = true;
                    const notice = dialog.querySelector('[data-error]');
                    notice.textContent = 'Deleting…';
                    try {
                        const result = await api(`/profile/${selected}`,{},'DELETE');
                        if (result.deleted !== true) throw new Error('Invalid deletion response.');
                        if (disposed) return;
                        deleted = true;
                        profileListFrozen = true;
                        drafts = [];
                        busy = false;
                        const destination = uiBase + '/configuration?tab=profiles';
                        const status = container.querySelector('[data-transfer-status]');
                        status.innerHTML = 'Profile deleted. <a href="' + escape(destination) + '">Open Profiles</a>';
                        dialog.close();
                        try { window.location.assign(destination); } catch { /* The list link remains usable. */ }
                    } catch (error) {
                        if (disposed) return;
                        uncertainDeletion = !error.status || error.status >= 500;
                        notice.textContent = uncertainDeletion
                            ? 'Deletion outcome unknown. Reload the profile list to check. Editing and deletion are paused; do not retry.'
                            : error.message + ' Your draft is kept.';
                    } finally {
                        pending = busy = false;
                        if (!deleted && !uncertainDeletion) for (const [control,disabled] of controls) control.disabled = disabled;
                        cancel.disabled = false;
                        submit.disabled = deleted || uncertainDeletion;
                        profilePageControls();
                    }
                });
                container.append(dialog);
                dialog.showModal();
                cancel.focus();
            });
            const coreForm = container.querySelector('[data-core]');
            // The Profile Prompt keeps both stored forms: null (no prompt saved) and a string, even an empty one, which is
            // this profile's own saved prompt. Neither form is described as taking a prompt from anywhere else.
            const promptUnset = coreForm.elements.prompt_unset, promptText = coreForm.elements.prompt;
            const promptSource = coreForm.querySelector('[data-prompt-source]');
            const original = {label:record.label ?? '',prompt:record.prompt === null ? null : record.prompt ?? ''};
            // The text set aside while no prompt is staged; unticking restores it, or an explicit empty prompt.
            let promptAside = original.prompt ?? '';
            const stagedPrompt = () => promptUnset.checked ? null : promptText.value;
            const promptMeaning = (value) => value === null ? 'no prompt'
                : value === '' ? 'an empty prompt'
                : 'this profile\'s own prompt';
            promptUnset.addEventListener('change',() => {
                if (promptUnset.checked) { promptAside = promptText.value; promptText.value = ''; }
                else promptText.value = promptAside;
            });
            bind(coreForm,async () => {
                const body = {};
                if (coreForm.elements.label.value !== original.label) body.label = coreForm.elements.label.value;
                const prompt = stagedPrompt();
                if (prompt !== original.prompt) body.prompt = prompt;
                // These fields have no conditional-write API; untouched fields are omitted.
                const result = await api(`/profile/${selected}`,body);
                verifyProfile(result?.item,selected,body);
                for (const field of Object.keys(body)) original[field] = field === 'prompt' ? result.item.prompt : String(result.item[field] ?? '');
                const label = profileTitle(result.item);
                container.querySelector('.profile-editor-toolbar-name').textContent = label;
                const sidebarTitle = container.querySelector('.conn-li.active .title');
                if (sidebarTitle) sidebarTitle.textContent = profileTitle(result.item);
                Object.assign(record,result.item);
            },false,(pending) => {
                // With no prompt saved there is no text to edit; the state line shows the saved and staged meaning.
                promptText.disabled = pending || promptUnset.checked;
                const staged = stagedPrompt();
                // Only a staged change needs the saved and staged meanings spelled out.
                promptSource.textContent = staged === original.prompt ? ''
                    : `Saved: ${promptMeaning(original.prompt)}. Unsaved: ${promptMeaning(staged)} after Save All.`;
            });
            for (const form of container.querySelectorAll('[data-connector]')) {
                const field = form.dataset.connector;
                const input = form.elements.value;
                const label = form.querySelector('.setting-label').textContent;
                input.after(ChimSettingControls.reset(input,label,'',() => input.value !== ''));
                form.refreshControls = () => input.dispatchEvent(new Event('settings-refresh'));
                bind(form,async () => {
                    const chosen = form.elements.value.value === '' ? null : Number(form.elements.value.value);
                    const chatMode = form.dataset.chatMode;
                    if (chatMode) {
                        const result = await api(`/profile/${selected}/chat-mode/${encodeURIComponent(chatMode)}`,{connector_id:chosen},'PATCH');
                        if (result?.mode_key !== chatMode || result.connector_id !== chosen) throw new Error('Invalid save response.');
                        return;
                    }
                    const body = {[field]:chosen};
                    const result = await api(`/profile/${selected}`,body);
                    verifyProfile(result?.item,selected,{[field]:chosen});
                    Object.assign(record,result.item);
                });
            }
            // Presets guard every profile revision. Only the visible editor filters out hidden settings.
            const overrides = data.settings.filter(entry => entry.override);
            // The level a cleared override falls back to: a kept NPC exception when the protected record still stores one,
            // else Global or the built-in default. While that record exists but could not be read, the row says the value was not read.
            const globalByKey = new Map((Array.isArray(config?.items) ? config.items : []).map(entry => [entry.key, entry]));
            const defaultsByKey = new Map((Array.isArray(defaultsRead?.settings) ? defaultsRead.settings : []).map(entry => [entry?.key, entry]));
            const inheritedOf = (key) => {
                // A named profile never inherits the Latest Diary opt-in: cleared, it is off (the built-in default).
                // Private NPC Thoughts skips the kept NPC Defaults record too: cleared, the profile follows Global.
                if (key === 'diary.latest_context.enabled' || key === 'diary.physical.enabled' || key === 'dialogue.private_thoughts.enabled') return globalByKey.get(key) ?? null;
                if (defaultsId && !Array.isArray(defaultsRead?.settings)) return null;
                const own = defaultsByKey.get(key)?.override;
                if (own?.present && own.valid !== false && Object.hasOwn(own,'value')) return {value:own.value,source:'npc_defaults'};
                return globalByKey.get(key) ?? null;
            };
            // Prompt wording settings are edited in the Prompts Manager; presets below still receive every override.
            mountOverrides(overrides.filter((entry) => !Object.hasOwn(promptWording,entry.key)),selected,inheritedOf,{nextLevel:'Global or the built-in default'},
                (row) => row.closest('.profile-core-card') ? 'Profile Core' : row.closest('.profile-connectors-card') ? 'Connector Selection' : '',
                (row) => row.dataset.connector ? 'Connector selection' : 'Profile core');
            // Named presets of the saved profile settings, below the editor toolbar as on the original page.
            disposePresets?.();
            disposePresets = window.ChimProfilePresets?.bind(container.querySelector('[data-profile-presets]'), {
                api,uiBase,profile:record,entries:overrides,isCurrent:current,
                blocked:() => busy || writes > 0 || uncertainCreation || uncertainDeletion || uncertainCopy || uncertainPreset || drafts.some(draft => draft.saving() || draft.uncertain()),
                // Save as new and Overwrite read saved settings, so only setting drafts matter to them.
                unsavedSettings:() => drafts.some(draft => draft.form.matches('[data-key]') && draft.changed()),
                // Apply reloads the profile, so every draft it would discard is described and fingerprinted.
                unsavedEdits:() => {
                    const changed = drafts.filter(draft => draft.changed());
                    if (!changed.length) return null;
                    const area = draft => draft.form.matches('[data-core]') ? 'name or prompt'
                        : draft.form.matches('[data-connector]') ? 'connector selections' : 'profile settings';
                    return {count:changed.length,areas:[...new Set(changed.map(area))],
                        fingerprint:JSON.stringify(changed.map(draft => [drafts.indexOf(draft),draft.snapshot()]))};
                },
                // An apply in flight is a guarded editor write: saves, switches and departures wait for it.
                writing:(state) => { busy = state; profilePageControls(); },
                onUnknownApply:() => { uncertainPreset = true; },
                onApplied:() => { try { window.sessionStorage.setItem(appliedKey(record.id),String(Date.now())); } catch { /* Back may then show a cached copy. */ } },
                // An applied preset is saved; reloading shows it. Apply rechecked drafts before calling this.
                reload:(destination) => { allowDeparture = true; discarded = true; window.location.assign(destination); },
            }) ?? null;
        }
        const showError = (error) => {if (!disposed) {const notice = document.createElement('p');notice.setAttribute('role','alert');notice.textContent = error.message;container.prepend(notice);}};
        container.innerHTML = '<p role="status">Loading settings…</p>';
        const initialQuery = new URLSearchParams(window.location.search);
        const requestedProfile = Number(initialQuery.get('profile'));
        const profileId = /^[1-9][0-9]{0,9}$/.test(initialQuery.get('profile') ?? '') && requestedProfile <= 2147483647 ? requestedProfile : null;
        try {
            if (page === 'profiles') await showProfiles(profileId);
            else await showGlobal();
        } catch (error) {
            showError(error);
        }
        // A clean page of a profile changed by a later Apply in this tab; pages with drafts keep them.
        const stale = () => {
            if (dirty() || page !== 'profiles' || !selected) return false;
            try { return Number(window.sessionStorage.getItem(appliedKey(selected)) || 0) > profileReadAt; } catch { return false; }
        };
        return {navigate,discarded:() => discarded,stale,dispose:() => {jumpSpy?.disconnect();panelWatch?.disconnect();disposeRules?.();disposeStarters?.();disposePresets?.();disposeConnectors?.();disposeHashLinks?.();disposed = true;generation++;copyDialog?.retire();window.removeEventListener('beforeunload',beforeUnload);}};
    }
    // The shell's search (settings-search.js) names each setting as this page does and links to its row.
    const catalog = {categories,groupTitles,relocated,editable,settingPairs,settingTab,settingGroup,settingLabel,descriptionOf,rowId};
    return {mount,catalog};
})();
