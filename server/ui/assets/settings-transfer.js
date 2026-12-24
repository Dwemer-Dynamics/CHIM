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
 * Transfers CHIM settings as files, never with credentials or connector IDs. Profiles: Export, Import, Clone (bind).
 * Global Settings and the Player page: Export and Import of saved values, staged as unsaved edits (bindValues).
 */
window.ChimSettingsTransfer = (() => {
    'use strict';
    // Chat models are Global now: the four chat slots are neither mapped nor written. Older files may still carry them;
    // they are accepted and ignored, and an existing profile's stored slots are never touched.
    const retiredConnectors = new Set(['llm_primary_id','llm_secondary_id','llm_tertiary_id','llm_quaternary_id']);
    const connectors = {
        tts_connector_id: ['TTS Connector', 'tts-connector'],
        itt_connector_id: ['ITT Connector', 'itt-connector'],
    };
    // Compare transferred JSON values without depending on database object-key order.
    const sameValue = (left, right) => {
        if (left === right) return true;
        if (!left || !right || typeof left !== 'object' || typeof right !== 'object' || Array.isArray(left) !== Array.isArray(right)) return false;
        const keys = Object.keys(left);
        return keys.length === Object.keys(right).length && keys.every(key => Object.hasOwn(right,key) && sameValue(left[key],right[key]));
    };

    // Retired settings that older exports may still carry: dropped on import, whatever their value, and listed as skipped.
    const retiredKeys = new Set(['tts.npc_compatibility','dialogue.connector.compatibility','scene.classifier.legacy_enabled','scene.classifier.legacy_connector_id',
        'dialogue.lines.first_min_characters','dialogue.lines.later_min_characters','dialogue.lines.max_characters','dialogue.lines.min_cut_characters',
        'npc.voice.automatic_actor_effects','dialogue.rechat.jev_decision','dialogue.rechat.jev_connector_id',
        'dialogue.rechat.end_conversation_cooldown', 'minime.timeout_ms',
        'biography.generation.enabled','biography.auto_lock.enabled','memory.middle_term.llm_enabled',
        // Fixed memory windows replaced these summary tuning settings.
        'memory.summary.llm_connector_id','memory.window.gamets','memory.window.min_events','memory.window.settle_gamets',
        'decisions.timeout_ms',
        // Ignore saved dialogue translation settings from older exports.
        'translation.provider','translation.endpoint','translation.npc_source_language','translation.npc_target_language',
        'translation.npc_subtitles','translation.npc_audio','translation.npc_save','translation.player_source_language',
        'translation.player_target_language','translation.player_audio','translation.player_save',
        // Skip the retired Oghma controls while keeping the topic routing connector transferable.
        'oghma.implicit_location','oghma.topic_count','oghma.multilingual_routing','oghma.extractor_fallback','oghma.extractor_timeout_ms','oghma.lore_matching',
        'memory.embedding.dimensions','memory.embedding.enabled','MEMORY_EMBEDDING_DIMENSIONS',
        // Recall tuning is fixed now; memory.recall.limit and memory.recall.enabled stay importable.
        'memory.recall.threshold','memory.recall.post_threshold','memory.recall.trigger_floor','memory.fts.threshold',
        'memory.recall.weight.recency','memory.recall.weight.people','memory.recall.weight.place','memory.recall.weight.emotion',
        'memory.recall.weight.importance','memory.recall.recency_half_life_days','memory.recall.time_labels',
        'MEMORY_RECALL_THRESHOLD','MEMORY_POST_RECALL_THRESHOLD','MEMORY_FTS_THRESHOLD',
        // The Prompt sections list replaced these switches; withRetiredPromptParts() keeps an off value.
        'context.include.first_meeting','context.include.nearby_items','context.include.power_awareness',
        'context.include.player_identity','context.include.listener_factions','context.include.nearby_actor_factions']);
    // Each retired prompt-part switch, the Prompt sections part it became, and whether a profile could set it
    // (ConfigManager::RETIRED_PROMPT_PART_SWITCHES).
    const retiredPromptParts = {
        'context.include.first_meeting':['first_meeting',true],
        'context.include.nearby_items':['ground_items',true],
        'context.include.power_awareness':['nearby_actors.power_awareness',false],
        'context.include.player_identity':['player_identity',true],
        'context.include.listener_factions':['character.groups',true],
        'context.include.nearby_actor_factions':['nearby_actors.factions',true],
    };
    // An older file's retired switch saved as off adds its part to the file's Prompt sections list (or a copy of the
    // default), so the part stays out after import. Returns whether it set the list.
    const withRetiredPromptParts = (settings, global, known) => {
        const key = 'context.prompt_excluded_sections';
        let changed = false;
        for (const [name, [section, scoped]] of Object.entries(retiredPromptParts)) {
            const value = settings[name];
            const off = value === false || ((typeof value === 'string' || typeof value === 'number')
                && ['0','false','no','off'].includes(String(value).trim().toLowerCase()));
            if (!off || (!global && !scoped)) continue;
            const base = Array.isArray(settings[key]) ? settings[key] : (Array.isArray(known.get(key)?.default) ? known.get(key).default : []);
            settings[key] = base.includes(section) ? base : [...base, section];
            changed = true;
        }
        return changed;
    };
    // Each retired comment switch and the chance slider it became (ConfigManager::RETIRED_COMMENT_SWITCHES).
    const retiredCommentSwitches = {
        'dialogue.companion_comments.enabled':'dialogue.companion_comments.chance',
        'dialogue.interjections.enabled':'dialogue.interjections.chance',
        'quest.npc_comments.enabled':'quest.npc_comments.chance',
    };
    // An older file's comment switch saved as off sets its chance to 0. Every switch is then removed without a
    // warning, also from the file's list of reset keys. An overheard chance in the event rules moves to its own
    // slider. Returns the chance keys it set.
    const withRetiredCommentSwitches = (settings, defaults = []) => {
        const set = [];
        const overheard = settings['dialogue.event_comments.rules']?.overheard_conversation;
        if (overheard && typeof overheard === 'object' && Object.hasOwn(overheard, 'chance')) {
            if (Number.isSafeInteger(overheard.chance) && !Object.hasOwn(settings, 'dialogue.interjections.chance')) {
                settings['dialogue.interjections.chance'] = overheard.chance;
                set.push('dialogue.interjections.chance');
            }
            delete overheard.chance;
        }
        for (const [name, chance] of Object.entries(retiredCommentSwitches)) {
            if (defaults.includes(name)) defaults.splice(defaults.indexOf(name), 1);
            if (!Object.hasOwn(settings, name)) continue;
            const value = settings[name];
            if (value === false || ((typeof value === 'string' || typeof value === 'number')
                && ['0','false','no','off'].includes(String(value).trim().toLowerCase()))) {
                settings[chance] = 0;
                set.push(chance);
            }
            delete settings[name];
        }
        return set;
    };
    const retiredDropped = new WeakMap();

    // Checks one setting value against its catalog schema. The server checks it again when it is saved.
    const validValue = (schema, value) => {
        const validType = schema.type === 'array' ? Array.isArray(value)
            : schema.type === 'object' ? Boolean(value) && typeof value === 'object' && !Array.isArray(value)
            : schema.type === 'integer' ? Number.isSafeInteger(value)
            : schema.type === 'number' ? typeof value === 'number' && Number.isFinite(value)
            : schema.type === 'boolean' ? typeof value === 'boolean' : typeof value === 'string';
        return validType && !(schema.enum && !schema.enum.includes(value))
            && !(schema.minimum !== undefined && value < schema.minimum)
            && !(schema.maximum !== undefined && value > schema.maximum)
            && !(schema.maxLength !== undefined && Array.from(value).length > schema.maxLength)
            && !(schema.maxItems !== undefined && value.length > schema.maxItems);
    };

    const saveFile = (fileName, payload) => {
        const blob = new Blob([JSON.stringify(payload, null, 2) + '\n'], {type: 'application/json'});
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = fileName;
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    };

    // Opens the file picker and hands the chosen file's text to read; size and read errors go to status.
    const pickFile = (status, read) => {
        const file = document.createElement('input');
        file.type = 'file';
        file.accept = '.json,application/json';
        file.addEventListener('change', async () => {
            try {
                if (!file.files[0]) return;
                if (file.files[0].size > 262144) throw new Error('Use a settings file of 256 KiB or less.');
                await read(await file.files[0].text());
            } catch (error) { status.textContent = error.message || 'The file could not be imported.'; }
        }, {once: true});
        file.click();
    };

    // Refuse incompatible files before touching any draft or sending a create request.
    function decode(text, page, definitions) {
        let parsed;
        try { parsed = JSON.parse(text); }
        catch { throw new Error('Choose a valid JSON settings file.'); }
        if (page !== 'profiles' || !parsed || parsed.format !== 'CHIM-settings' || parsed.version !== 1 || parsed.scope !== page
            || !parsed.data || typeof parsed.data !== 'object' || Array.isArray(parsed.data)) {
            throw new Error('Choose an export for this CHIM settings page.');
        }
        const data = parsed.data;
        // The dropped Default NPC / Narrator profile flags may sit in older files; they are ignored without a warning.
        delete data.default_npc;
        delete data.default_narrator;
        if (data.connectors && typeof data.connectors === 'object' && !Array.isArray(data.connectors)) {
            for (const key of retiredConnectors) delete data.connectors[key];
        }
        if (!Array.isArray(definitions)) throw new Error('The settings list could not be read. Reload to import.');
        const known = new Map(definitions.map((entry) => [entry.key, entry]));
        const settings = data.settings;
        if (!settings || typeof settings !== 'object' || Array.isArray(settings)) throw new Error('Invalid settings object.');
        withRetiredPromptParts(settings, false, known);
        withRetiredCommentSwitches(settings);
        const dropped = Object.keys(settings).filter((key) => retiredKeys.has(key));
        for (const key of dropped) delete settings[key];
        retiredDropped.set(data, dropped);
        for (const [key, entry] of Object.entries(settings)) {
            const definition = known.get(key);
            if (!definition || !definition.scopes.includes('profile')) throw new Error('Unsupported setting: ' + key);
            if (!validValue(definition.json_schema, entry)) throw new Error('Invalid value for ' + key);
        }
        if (typeof data.label !== 'string' || data.label.length > 200 || typeof data.prompt !== 'string'
            || !data.connectors || typeof data.connectors !== 'object' || Array.isArray(data.connectors)
            || Object.keys(data).some((key) => !['label','prompt','connectors','settings'].includes(key))
            || Object.keys(data.connectors).some((key) => !Object.hasOwn(connectors, key))
            || Object.keys(connectors).some((key) => data.connectors[key] !== null
                && (!Number.isSafeInteger(data.connectors[key]) || data.connectors[key] <= 0 || data.connectors[key] > 2147483647))) {
            throw new Error('Invalid profile data.');
        }
        return data;
    }

    // Opening a transfer reads saved values. A page may supply its own toolbar, the button to insert before, and the status element.
    function bind(root, {api, uiBase, page, record = null, definitions, isCurrent = () => root.isConnected, mayCreate, onUnknownCreation,
        toolbar: toolbarElement = null, before = null, status: statusElement = null}) {
        if (page !== 'profiles') return;
        const toolbar = toolbarElement || root.querySelector('.sidebar-action-grid');
        if (!toolbar) return;
        let status = statusElement;
        if (!status) {
            status = document.createElement('p');
            status.setAttribute('role', 'status');
            status.setAttribute('data-transfer-status', '');
            toolbar.after(status);
        }
        const download = (data) => {
            if (isCurrent()) saveFile('CHIM_Profile.json', data);
        };
        // Profile transfer buttons are neutral; New (green) and Delete (red) keep their colours.
        const addButton = (label, action) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn-secondary';
            button.textContent = label;
            button.addEventListener('click', async () => {
                button.disabled = true;
                status.textContent = '';
                try { await action(); }
                catch (error) { status.textContent = error.message || 'The transfer could not be completed.'; }
                finally { if (button.isConnected) button.disabled = false; }
            });
            if (before && before.parentNode === toolbar) toolbar.insertBefore(button, before);
            else toolbar.append(button);
            return button;
        };
        // A clone keeps the stored prompt (null stays null) and the Diary Connector; an export file holds neither.
        const savedProfile = async (cloning = false) => {
            const id = record.id;
            if (!Number.isSafeInteger(id) || id <= 0 || id > 2147483647) throw new Error('Invalid selected profile. Reload Profiles before transferring.');
            const fresh = (await api('/profile/' + id)).item;
            if (!Number.isSafeInteger(fresh?.id) || fresh.id !== id) throw new Error('Invalid profile response. Reload Profiles before transferring.');
            const settings = (await api('/profile/' + id + '/settings')).settings;
            return {
                label: fresh.label || '', prompt: cloning ? fresh.prompt ?? null : fresh.prompt || '',
                ...(cloning ? {diary_connector_id: fresh.diary_connector_id ?? null} : {}),
                connectors: Object.fromEntries(Object.keys(connectors).map((key) => [key, fresh[key]])),
                settings: Object.fromEntries(settings.filter((entry) => entry.override?.present && entry.override.valid && !retiredKeys.has(entry.key))
                    .map((entry) => [entry.key, entry.override.value])),
            };
        };
        if (record) addButton('Export', async () => {
            download({format: 'CHIM-settings', version: 1, scope: page, data: await savedProfile()});
            status.textContent = 'Saved values exported. Unsaved edits were not included.';
        });

        // Files never choose a connector by ID; the user maps each reference to this server.
        const open = async (source, cloning = false, opener = null) => {
            if (!isCurrent() || !mayCreate()) return;
            let submitting = false;
            let uncertain = false;
            const dialog = document.createElement('dialog');
            dialog.className = 'chim-settings transfer-dialog';
            dialog.setAttribute('aria-labelledby', 'chim-transfer-title');
            dialog.innerHTML = '<form><h2 id="chim-transfer-title"></h2><p data-description></p><div data-preview></div><p data-error role="alert"></p><div class="transfer-actions"><button type="button" data-cancel>Cancel</button><button type="submit" class="btn-save" data-apply></button></div></form>';
            const form = dialog.querySelector('form');
            dialog.querySelector('h2').textContent = cloning ? 'Clone Profile' : 'Import Profile';
            dialog.querySelector('[data-description]').textContent = cloning ? 'Copies the name, prompt, connectors and behaviour settings.'
                : 'Creates a new profile from the name, prompt, connectors and behaviour settings. Local details are not imported.';
            const preview = dialog.querySelector('[data-preview]');
            const error = dialog.querySelector('[data-error]');
            const apply = dialog.querySelector('[data-apply]');
            apply.textContent = 'Create Profile';
            const fields = [];
            const label = (title, control) => {
                const element = document.createElement('label');
                element.append(document.createTextNode(title), control);
                preview.append(element);
            };
            const choices = new Map();
            const pickerButtons = [];
            const mapConnector = async (key, title, entity, value) => {
                const select = document.createElement('select');
                select.required = true;
                label(title + ' (the file chose a connector)', select);
                const controls = document.createElement('div');
                controls.className = 'transfer-actions';
                controls.setAttribute('role','group');
                controls.setAttribute('aria-label',title + ' connector pages');
                controls.innerHTML = '<button type="button" data-prev>Previous</button><button type="button" data-next>Next</button><button type="button" data-refresh>Refresh choices</button><span role="status"></span>';
                preview.append(controls);
                const previous = controls.querySelector('[data-prev]');
                const next = controls.querySelector('[data-next]');
                const refresh = controls.querySelector('[data-refresh]');
                const notice = controls.querySelector('[role="status"]');
                let offset = 0, total = 0, pending = false;
                const labels = new Map();
                // Check complete bounded pages before replacing a user's mapping choices.
                const read = async (requested) => {
                    const result = await api('/' + entity + '?' + new URLSearchParams({limit:'50',offset:String(requested),order:'id'}));
                    if (!Array.isArray(result.items) || !Number.isSafeInteger(result.total) || result.total < 0
                        || result.offset !== requested || result.limit !== 50
                        || result.items.length !== Math.min(50,Math.max(0,result.total - requested))) throw new Error('Incomplete connector page.');
                    let last = 0;
                    for (const item of result.items) {
                        if (!Number.isSafeInteger(item.id) || item.id <= last || item.id > 2147483647
                            || (item.label !== null && typeof item.label !== 'string')) throw new Error('Invalid connector page.');
                        last = item.id;
                    }
                    return result;
                };
                const updateButtons = () => {
                    previous.disabled = pending || submitting || uncertain || offset === 0;
                    next.disabled = pending || submitting || uncertain || offset + 50 >= total;
                    refresh.disabled = pending || submitting || uncertain;
                };
                pickerButtons.push(updateButtons);
                const render = (result, chosen) => {
                    offset = result.offset;
                    total = result.total;
                    select.replaceChildren();
                    select.add(new Option('Choose a connector or Global', '', false, chosen === ''));
                    select.options[0].disabled = true;
                    select.add(new Option('Global', 'inherit', false, chosen === 'inherit'));
                    if (chosen && chosen !== 'inherit' && !result.items.some(item => String(item.id) === chosen)) {
                        select.add(new Option(labels.get(chosen) || 'Selected connector', chosen, false, true));
                    }
                    for (const item of result.items) {
                        const text = (item.label || (item.model || item.driver ? 'Unnamed · ' + (item.model || item.driver) : 'Unnamed connector'));
                        if (String(item.id) === chosen) labels.set(chosen,text);
                        select.add(new Option(text,String(item.id),false,String(item.id) === chosen));
                    }
                    select.value = chosen;
                    notice.textContent = total ? `${offset + 1}–${offset + result.items.length} of ${total} connectors` : 'No connectors. Choose Global.';
                };
                // Only the shared initial page is cached; later pages load on explicit navigation.
                if (!choices.has(entity)) choices.set(entity,read(0));
                render(await choices.get(entity),cloning ? String(value) : '');
                updateButtons();
                select.addEventListener('change', () => {
                    labels.clear();
                    if (select.value && select.value !== 'inherit') labels.set(select.value,select.selectedOptions?.[0]?.textContent || 'Selected connector');
                });
                const load = async (requested) => {
                    if (pending || submitting || uncertain || !dialog.isConnected) return;
                    pending = true;
                    updateButtons();
                    notice.textContent = 'Loading connector choices…';
                    try {
                        let result = await read(requested);
                        if (requested > 0 && requested >= result.total) result = await read(Math.max(0,Math.floor((result.total - 1) / 50) * 50));
                        if (!dialog.isConnected || submitting || uncertain) return;
                        render(result,select.value);
                    } catch {
                        if (dialog.isConnected && !submitting && !uncertain) notice.textContent = 'Choices not refreshed. Your selection is retained. Try again.';
                    } finally {
                        pending = false;
                        if (dialog.isConnected && !submitting && !uncertain) updateButtons();
                    }
                };
                previous.addEventListener('click', () => { if (!previous.disabled) load(Math.max(0,offset - 50)); });
                next.addEventListener('click', () => { if (!next.disabled) load(offset + 50); });
                refresh.addEventListener('click', () => { if (!refresh.disabled) load(0); });
                fields.push({key, select});
            };
            for (const key of retiredDropped.get(source) || []) {
                const skipped = document.createElement('p');
                skipped.textContent = key + ' (retired setting skipped)';
                preview.append(skipped);
            }
            const name = document.createElement('input');
            name.required = true;
            name.maxLength = 200;
            name.value = cloning && !source.label.endsWith(' (copy)') ? source.label + ' (copy)' : source.label;
            label('Name', name);
            for (const [key, [title, entity]] of Object.entries(connectors)) {
                const value = source.connectors[key];
                if (value !== null) await mapConnector(key, title, entity, value);
            }
            // An empty or unset prompt would show as an empty box, so only a real prompt is previewed.
            if (source.prompt) {
                const prompt = document.createElement('pre');
                prompt.textContent = source.prompt;
                prompt.className = 'chim-keep-case';
                preview.append(prompt);
            }
            if (!isCurrent()) return;
            root.append(dialog);
            let retired = false;
            const beforeUnload = (event) => { if (submitting || uncertain) event.preventDefault(); };
            window.addEventListener('beforeunload', beforeUnload);
            const retire = () => {
                if (retired) return;
                retired = true;
                window.removeEventListener('beforeunload', beforeUnload);
                observer.disconnect();
                dialog.remove();
                // The opener is disabled while the dialog loads, so the dialog cannot restore focus itself.
                if (opener?.isConnected && isCurrent()) opener.focus();
            };
            const observer = new root.ownerDocument.defaultView.MutationObserver(() => {
                if (!isCurrent() || !dialog.isConnected) retire();
            });
            observer.observe(root.ownerDocument.body,{childList:true,subtree:true});
            dialog.addEventListener('close', retire, {once: true});
            const requestClose = () => {
                if (submitting) { window.alert('Wait for the profile operation to finish.'); return; }
                if (uncertain && !window.confirm('Creation outcome unknown. Check the profile list before creating another. Close this dialog?')) return;
                dialog.close();
            };
            dialog.querySelector('[data-cancel]').addEventListener('click', requestClose);
            chimFrameDialog(dialog, {foot: form.querySelector(':scope > .transfer-actions'), cancel: dialog.querySelector('[data-cancel]')});
            dialog.addEventListener('cancel', (event) => { event.preventDefault(); requestClose(); });
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                if (retired || !isCurrent()) return;
                if (apply.disabled) return;
                if (!form.reportValidity() || !mayCreate()) return;
                submitting = true;
                apply.disabled = true;
                form.querySelectorAll('input,select,textarea,button').forEach((control) => { control.disabled = true; });
                error.textContent = '';
                try {
                    const values = Object.fromEntries(Object.keys(connectors).map((key) => [key, null]));
                    for (const {key, select} of fields) values[key] = select.value === 'inherit' ? null : Number(select.value);
                    const submitted = {label: name.value, prompt: source.prompt, ...values,
                        ...(Object.hasOwn(source, 'diary_connector_id') ? {diary_connector_id: source.diary_connector_id} : {})};
                    const created = await api('/profile', {...submitted, metadata: {settings: source.settings}}, 'POST');
                    if (retired || !isCurrent()) return;
                    // Native PHP serializes an empty settings map as an empty JSON array.
                    const savedSettings = created?.item?.metadata?.settings;
                    const normalizedSettings = Array.isArray(savedSettings) && savedSettings.length === 0 ? {} : savedSettings;
                    if (!Number.isSafeInteger(created?.item?.id) || created.item.id < 1 || created.item.id > 2147483647
                        || Object.entries(submitted).some(([key,value]) => !Object.hasOwn(created.item,key) || created.item[key] !== value)
                        || !sameValue(source.settings,normalizedSettings)) {
                        throw new Error('Invalid creation response.');
                    }
                    status.textContent = 'Profile created. ';
                    const link = document.createElement('a');
                    link.textContent = 'Open profile';
                    link.setAttribute('data-settings-destination', '');
                    link.href = uiBase + '/configuration?tab=profiles&profile=' + created.item.id;
                    status.append(link);
                    dialog.close();
                } catch (failure) {
                    if (retired || !isCurrent()) return;
                    const unknown = !failure.status || failure.status >= 500;
                    uncertain = unknown;
                    if (uncertain) onUnknownCreation();
                    error.textContent = unknown ? 'Creation outcome unknown. Check the profile list before trying again.' : failure.message;
                    if (unknown) status.textContent = error.textContent;
                    form.querySelectorAll('input,select,textarea,button').forEach((control) => { control.disabled = false; });
                    apply.disabled = unknown;
                } finally {
                    submitting = false;
                    if (dialog.isConnected) pickerButtons.forEach(update => update());
                }
            });
            dialog.showModal();
        };
        addButton('Import', async () => {
            pickFile(status, async (text) => { await open(decode(text,page,definitions)); });
        });
        // Profile actions keep Export, Import, Clone.
        if (record) { const cloneButton = addButton('Clone', async () => { await open(await savedProfile(true), true, cloneButton); }); }
    }

    // The Player file's character text, as the Player page's Character card saves it for one playthrough.
    const characterFields = ['background','speech_style','appearance'];

    // Reads a Global Settings or Player file: the values to stage, the character (Player only) and what was skipped.
    // keys holds the settings this page transfers; a connector choice, a retired key or a setting not on this page is skipped.
    function decodeValues(text, scope, definitions, keys, characterLimits) {
        let parsed;
        try { parsed = JSON.parse(text); }
        catch { throw new Error('Choose a valid JSON settings file.'); }
        const data = parsed?.data;
        if (!parsed || parsed.format !== 'CHIM-settings' || parsed.version !== 1 || parsed.scope !== scope
            || !data || typeof data !== 'object' || Array.isArray(data)) {
            throw new Error(scope === 'player' ? 'Choose a Player export from CHIM.' : 'Choose a Global Settings export from CHIM.');
        }
        const settings = data.settings ?? {};
        const defaults = data.defaults ?? [];
        if (!settings || typeof settings !== 'object' || Array.isArray(settings)
            || !Array.isArray(defaults) || defaults.some((key) => typeof key !== 'string')) throw new Error('Invalid settings in this file.');
        const known = new Map(definitions.map((entry) => [entry.key, entry]));
        // A list the file only reset to its default takes the converted value instead.
        if (withRetiredPromptParts(settings, scope === 'globals', known) && defaults.includes('context.prompt_excluded_sections')) {
            defaults.splice(defaults.indexOf('context.prompt_excluded_sections'), 1);
        }
        for (const key of withRetiredCommentSwitches(settings, defaults)) {
            if (defaults.includes(key)) defaults.splice(defaults.indexOf(key), 1);
        }
        const values = new Map();
        const skipped = [];
        for (const [key, value] of [...Object.entries(settings), ...defaults.map((key) => [key, undefined])]) {
            if (retiredKeys.has(key)) skipped.push(key + ' (retired)');
            else if (!keys.has(key) || !known.has(key)) skipped.push(key + ' (not transferred here)');
            else if (value !== undefined && !validValue(known.get(key).json_schema, value)) skipped.push(key + ' (invalid value)');
            else values.set(key, value === undefined ? {present:false} : {present:true, value});
        }
        let character = null;
        if (scope === 'player' && data.character !== undefined && data.character !== null) {
            character = data.character;
            if (typeof character !== 'object' || Array.isArray(character)
                || characterFields.some((field) => character[field] !== undefined && (typeof character[field] !== 'string'
                    || Array.from(character[field]).length > (characterLimits?.[field] ?? 0)))
                || (character.bio_known_by_all !== undefined && typeof character.bio_known_by_all !== 'boolean')) {
                throw new Error('Invalid character in this file.');
            }
        }
        return {values, character, skipped};
    }

    // Export and Import for Global Settings (scope globals) or the Player page (scope player). The page supplies its
    // transferable keys, read() for its saved values and stage() to fill its own unsaved edits. Nothing is written here:
    // the page's own Save stays the only write path. mayImport() refuses while the page holds unsaved edits.
    function bindValues({scope, toolbar, before = null, status, definitions, keys, read, stage, mayImport, characterLimits = null}) {
        const addButton = (label, action) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn-secondary';
            button.textContent = label;
            button.addEventListener('click', async () => {
                button.disabled = true;
                status.textContent = '';
                try { await action(); }
                catch (error) { status.textContent = error.message || 'The transfer could not be completed.'; }
                finally { if (button.isConnected) button.disabled = false; }
            });
            if (before && before.parentNode === toolbar) toolbar.insertBefore(button, before);
            else toolbar.append(button);
        };
        addButton('Export', async () => {
            saveFile(scope === 'player' ? 'CHIM_Player.json' : 'CHIM_Global_Settings.json',
                {format: 'CHIM-settings', version: 1, scope, data: await read()});
            status.textContent = 'Saved values exported. Unsaved edits, connectors and API keys were not included.';
        });
        addButton('Import', async () => {
            if (!mayImport()) return;
            pickFile(status, async (text) => {
                if (!mayImport()) return;
                const file = decodeValues(text, scope, definitions, keys, characterLimits);
                const staged = stage(file);
                const shown = file.skipped.slice(0, 3).join(', ') + (file.skipped.length > 3 ? `, and ${file.skipped.length - 3} more` : '');
                status.textContent = (staged ? `${staged} imported ${staged === 1 ? 'change is' : 'changes are'} staged as unsaved edits. Review, then save.`
                    : 'Nothing to change: this file matches the saved values.') + (file.skipped.length ? ` Skipped: ${shown}.` : '');
            });
        });
    }
    return {bind,decode,bindValues};
})();
