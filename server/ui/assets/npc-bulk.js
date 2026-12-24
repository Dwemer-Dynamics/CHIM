/**
 * CHIM NPCs bulk tools: the donor's Bulk switch profile, Bulk unlock and Bulk delete unlocked, in one dialog.
 *
 * Every operation is previewed first (POST /npc/bulk/preview), which lists exactly the NPCs it would change. Apply
 * (POST /npc/bulk) sends that preview's digest; the server refuses it if the set changed since, so only the reviewed
 * NPCs are ever changed, all of them or none. Apply also needs the operation's word typed, as on the donor. An answer
 * whose outcome is unknown is never retried: the list is reloaded so the user can see what happened.
 *
 * Use window.ChimNpcBulk.bind(root, { apiBase, current, done }): root holds the [data-npc-bulk-open] button,
 * current() says the list is still the one shown, done() redraws it after a change.
 */
(() => {
    'use strict';
    const MARKER = 'npc-bulk';
    const SHOWN = 100;
    const OPERATIONS = {
        switch_profile: {word: 'Switch', title: 'Switch profile', verb: 'move to the target profile'},
        unlock: {word: 'Unlock', title: 'Unlock all locked NPCs', verb: 'be unlocked'},
        delete_unlocked: {word: 'Delete', title: 'Delete all unlocked NPCs', verb: 'be deleted'},
    };
    let box = null, view = null;

    const el = (tag, attrs = {}, ...children) => {
        const node = document.createElement(tag);
        for (const [name, value] of Object.entries(attrs)) {
            if (value === null || value === undefined || value === false) continue;
            if (name === 'class') node.className = value;
            else if (name === 'text') node.textContent = value;
            else node.setAttribute(name, value === true ? '' : value);
        }
        node.append(...children.filter((child) => child !== null && child !== undefined));
        return node;
    };

    const send = async (path, body) => {
        let response = null, result = null;
        try {
            response = await fetch(view.apiBase + path, {
                method: 'POST', cache: 'no-store',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': MARKER},
                body: JSON.stringify(body),
            });
            result = await response.json().catch(() => null);
        } catch {
            response = null;
        }
        return {response, result};
    };

    // Ordinary profiles by ID, read the first time the dialog opens (the list never includes the NPC defaults profile).
    const loadProfiles = async () => {
        const profiles = [];
        for (let offset = 0; offset < 5000;) {
            let result = null;
            try {
                const response = await fetch(view.apiBase + '/profile?' + new URLSearchParams({limit: '200', offset: String(offset), order: 'id'}),
                    {cache: 'no-store', headers: {Accept: 'application/json'}});
                result = response.ok ? await response.json() : null;
            } catch {
                result = null;
            }
            if (!result || !Array.isArray(result.items) || !Number.isSafeInteger(result.total)) return null;
            profiles.push(...result.items.filter((profile) => profile && Number.isSafeInteger(profile.id)));
            offset += result.items.length;
            if (!result.items.length || offset >= result.total) break;
        }
        return profiles;
    };

    const profileName = (profile) => (typeof profile.label === 'string' && profile.label.trim() ? profile.label.trim() : 'Profile #' + profile.id);

    const build = () => {
        const dialog = el('dialog', {class: 'npc-edit-dialog npc-bulk-dialog', 'aria-labelledby': 'npc-bulk-title', 'data-npc-bulk-dialog': ''});
        dialog.innerHTML = `
            <div class="chim-dialog-head"><h3 id="npc-bulk-title" tabindex="-1">Bulk Tools</h3><button type="button" class="chim-dialog-close" aria-label="Close" data-npc-bulk-x>&times;</button></div>
            <p class="npc-edit-dialog-note">Change many NPCs at once. Each change is previewed first and applies only to the NPCs listed there.</p>
            <fieldset class="npc-bulk-operations">
                <legend>Operation</legend>
                <label class="npc-bulk-option"><input type="radio" name="npc-bulk-operation" value="switch_profile" checked><span>Switch profile</span></label>
                <label class="npc-bulk-option"><input type="radio" name="npc-bulk-operation" value="unlock"><span>Unlock all locked NPCs</span></label>
                <label class="npc-bulk-option npc-bulk-option-danger"><input type="radio" name="npc-bulk-operation" value="delete_unlocked"><span>Delete all unlocked NPCs</span></label>
            </fieldset>
            <div class="npc-bulk-switch" data-npc-bulk-switch>
                <label>From profile<select id="npc-bulk-from" data-npc-bulk-from disabled><option>Loading profiles…</option></select></label>
                <span class="npc-bulk-arrow" aria-hidden="true">→</span>
                <label>To profile<select id="npc-bulk-to" data-npc-bulk-to disabled><option>Loading profiles…</option></select></label>
                <label class="npc-edit-dialog-check"><input type="checkbox" data-npc-bulk-locked> <span>Also move locked NPCs</span></label>
            </div>
            <p class="npc-bulk-help" data-npc-bulk-help></p>
            <section class="npc-bulk-review" data-npc-bulk-review aria-labelledby="npc-bulk-review-title" hidden>
                <h4 id="npc-bulk-review-title" tabindex="-1" data-npc-bulk-review-title></h4>
                <ul class="npc-bulk-names" data-npc-bulk-names></ul>
                <div class="npc-bulk-confirm">
                    <label for="npc-bulk-word" data-npc-bulk-word-label></label>
                    <input id="npc-bulk-word" type="text" autocomplete="off" spellcheck="false" data-npc-bulk-word>
                </div>
            </section>
            <p class="npc-edit-build-status" data-npc-bulk-status role="status" aria-live="polite"></p>
            <p class="npc-edit-dialog-error" data-npc-bulk-error role="alert" tabindex="-1" hidden></p>
            <div class="npc-edit-dialog-actions">
                <button type="button" class="npc-edit-cancel" data-npc-bulk-close>Cancel</button>
                <button type="button" class="npc-edit-secondary" data-npc-bulk-preview>Preview</button>
                <button type="button" class="npc-edit-save" data-npc-bulk-apply hidden disabled>Apply</button>
            </div>`;
        document.body.append(dialog);
        const find = (selector) => dialog.querySelector(selector);
        box = {
            dialog, preview: null, busy: false, profiles: null,
            operations: [...dialog.querySelectorAll('[name="npc-bulk-operation"]')],
            switchBox: find('[data-npc-bulk-switch]'), from: find('[data-npc-bulk-from]'), to: find('[data-npc-bulk-to]'), locked: find('[data-npc-bulk-locked]'),
            help: find('[data-npc-bulk-help]'), review: find('[data-npc-bulk-review]'), reviewTitle: find('[data-npc-bulk-review-title]'),
            names: find('[data-npc-bulk-names]'), wordLabel: find('[data-npc-bulk-word-label]'), word: find('[data-npc-bulk-word]'),
            status: find('[data-npc-bulk-status]'), error: find('[data-npc-bulk-error]'),
            close: find('[data-npc-bulk-close]'), previewButton: find('[data-npc-bulk-preview]'), apply: find('[data-npc-bulk-apply]'),
        };
        for (const input of [...box.operations, box.from, box.to, box.locked]) input.addEventListener('change', () => { forget(); show(); });
        box.word.addEventListener('input', show);
        box.close.addEventListener('click', () => { if (!box.busy) dialog.close(); });
        find('[data-npc-bulk-x]').addEventListener('click', () => { if (!box.busy) dialog.close(); });
        dialog.addEventListener('cancel', (event) => { if (box.busy) event.preventDefault(); });
        // After a change the list was redrawn, so the button that opened the dialog is gone: focus its new copy.
        dialog.addEventListener('close', () => {
            const active = document.activeElement;
            if (!active || active === document.body || !active.isConnected) document.querySelector('[data-npc-bulk-open]')?.focus();
        });
        box.previewButton.addEventListener('click', preview);
        box.apply.addEventListener('click', apply);
        return box;
    };

    const operation = () => box.operations.find((input) => input.checked)?.value || 'switch_profile';
    const profileValue = (select) => (select.value === '' ? null : Number(select.value));
    const body = () => {
        const name = operation();
        if (name !== 'switch_profile') return {operation: name};
        return {operation: name, from_profile_id: profileValue(box.from), to_profile_id: profileValue(box.to), include_locked: box.locked.checked};
    };
    const forget = () => { box.preview = null; box.word.value = ''; };
    const fail = (text) => { box.error.textContent = text; box.error.hidden = !text; if (text) box.error.focus(); };

    // Draws the dialog from its state: the options of the chosen operation, the reviewed set, and Apply's word gate.
    const show = () => {
        const name = operation(), spec = OPERATIONS[name];
        box.switchBox.hidden = name !== 'switch_profile';
        const profilesReady = Array.isArray(box.profiles);
        box.from.disabled = box.to.disabled = box.locked.disabled = box.busy || !profilesReady;
        if (name === 'switch_profile') box.help.textContent = 'NPCs on the "From" profile move to the "To" profile. Locked NPCs stay unless you tick the box.';
        else if (name === 'unlock') box.help.textContent = 'Every locked NPC is unlocked, so biography imports can change it again.';
        else box.help.textContent = 'Every unlocked NPC is deleted, with its biography and settings. Locked NPCs and "The Narrator" are kept. This cannot be undone.';
        const reviewed = box.preview;
        box.review.hidden = !reviewed;
        box.previewButton.disabled = box.busy || (name === 'switch_profile' && (!profilesReady || box.from.value === box.to.value));
        box.apply.hidden = !reviewed || reviewed.count === 0;
        box.apply.textContent = spec.word;
        box.apply.classList.toggle('npc-bulk-danger', name === 'delete_unlocked');
        box.help.classList.toggle('is-danger', name === 'delete_unlocked');
        box.apply.disabled = box.busy || !reviewed || reviewed.count === 0 || box.word.value.trim() !== spec.word;
        box.word.disabled = box.busy;
        box.operations.forEach((input) => { input.disabled = box.busy; });
    };

    const fillProfiles = () => {
        const options = [el('option', {value: '', text: 'Global'}),
            ...box.profiles.map((profile) => el('option', {value: String(profile.id), text: profileName(profile), title: 'Profile #' + profile.id}))];
        box.from.replaceChildren(...options.map((option) => option.cloneNode(true)));
        box.to.replaceChildren(...options);
        if (box.profiles.length) box.to.value = String(box.profiles[0].id);
    };

    const preview = async () => {
        if (box.busy) return;
        fail(''); forget();
        box.busy = true; box.status.textContent = 'Reading the NPCs this would change…'; show();
        const sent = body();
        const {response, result} = await send('/npc/bulk/preview', sent);
        box.busy = false;
        if (!response?.ok || !result || !Array.isArray(result.items) || typeof result.preview_digest !== 'string' || result.operation !== sent.operation) {
            box.status.textContent = '';
            fail(response?.status === 403 ? 'This page did not come from this server. Reload it and try again.'
                : (typeof result?.error === 'string' ? result.error : 'The preview could not be read. Nothing was changed.'));
            show();
            return;
        }
        box.preview = {body: sent, digest: result.preview_digest, count: result.items.length};
        const spec = OPERATIONS[sent.operation];
        box.status.textContent = '';
        box.reviewTitle.textContent = result.items.length
            ? result.items.length + (result.items.length === 1 ? ' NPC would ' : ' NPCs would ') + spec.verb + ':'
            : 'No NPC would change. Nothing to apply.';
        const shown = result.items.slice(0, SHOWN).map((item) => el('li', {text: String(item.canonical_name), title: 'NPC #' + item.character_id}));
        if (result.items.length > SHOWN) shown.push(el('li', {class: 'npc-bulk-more', text: 'and ' + (result.items.length - SHOWN) + ' more'}));
        box.names.replaceChildren(...shown);
        box.wordLabel.textContent = 'Type ' + spec.word + ' to confirm';
        show();
        box.reviewTitle.focus();
    };

    const apply = async () => {
        const reviewed = box.preview, spec = OPERATIONS[reviewed?.body.operation];
        if (box.busy || !reviewed || box.word.value.trim() !== spec.word) return;
        fail('');
        box.busy = true; box.status.textContent = 'Applying…'; show();
        const {response, result} = await send('/npc/bulk', {...reviewed.body, preview_digest: reviewed.digest});
        box.busy = false;
        forget();
        if (response?.ok && Number.isSafeInteger(result?.changed)) {
            box.status.textContent = spec.title + ': changed ' + result.changed + (result.changed === 1 ? ' NPC.' : ' NPCs.');
            show();
            if (view.current()) view.done();
            return;
        }
        box.status.textContent = '';
        // The server says why: a set that changed since the preview, or other NPC changes in progress.
        if (response?.status === 409) fail(typeof result?.error === 'string' ? result.error : 'The NPCs changed since the preview, so nothing was changed. Preview again.');
        else if (response && response.status >= 400 && response.status < 500) fail(typeof result?.error === 'string' ? result.error : 'The change was refused. Nothing was changed.');
        else {
            // No answer, or a server failure: it may or may not have been applied. Show the list as it is now.
            fail('The outcome is unknown. The list was reloaded: check it before trying again.');
            if (view.current()) view.done();
        }
        show();
    };

    const open = async () => {
        if (!view) return;
        if (!box) build();
        fail(''); forget(); box.status.textContent = '';
        show();
        box.dialog.showModal();
        box.dialog.querySelector('#npc-bulk-title').focus();
        if (!Array.isArray(box.profiles)) {
            const profiles = await loadProfiles();
            if (!profiles) { fail('Profiles could not be read, so Switch profile is unavailable. Unlock and Delete still work.'); return; }
            box.profiles = profiles;
            fillProfiles();
            show();
        }
    };

    const bind = (root, {apiBase, current, done}) => {
        if (typeof apiBase !== 'string') return;
        view = {apiBase, current, done};
        root.querySelector('[data-npc-bulk-open]')?.addEventListener('click', open);
    };

    window.ChimNpcBulk = {bind};
})();
