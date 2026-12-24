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
 * The Starter profiles dialog of the Profiles page. It previews the shipped starter profiles (what each changes, in
 * plain words), the rules that give them to new NPCs with how many NPCs already met each rule catches, and the
 * follower profile, then creates only what is missing. Remove deletes the starter rules and the starter profiles no
 * NPC uses. Every write sends the revision of the preview it showed, so nothing changes behind the person's back.
 * NPCs already met keep their profile; the result links to Apply to existing NPCs in the Assignment rules dialog.
 */
window.ChimProfileStarters = (() => {
    'use strict';
    const MARKER = 'profile-starters';
    const escape = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));
    const plural = (n, word) => `${n} ${word}${n === 1 ? '' : 's'}`;
    const STATUS = {
        missing: ['Will be created', ''],
        ready: ['Added', 'ok'],
        update: ['Update available', 'warn'],
        edited: ['Edited by you, not updated', ''],
    };
    const KEPT = {npcs: 'NPCs still use it', rules: 'one of your rules gives it', narrator: 'a narrator uses it'};
    // The Quickstart link opens the dialog once per page load.
    let autoOpened = false;

    function bind(button, {apiBase, rulesButton = null, onChange = () => {}}) {
        let dialog = null;
        let disposed = false;

        const api = async (path, body) => {
            const response = await fetch(apiBase + '/profile-starters/' + path, {
                cache: 'no-store', method: 'POST',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': MARKER},
                body: JSON.stringify(body),
            });
            const data = await response.json().catch(() => ({}));
            if (!response.ok) throw Object.assign(new Error(data.error || 'That did not work. Try again.'), {status: response.status});
            return data;
        };

        const open = async () => {
            if (disposed) return;
            if (dialog) { dialog.focus(); return; }
            dialog = document.createElement('dialog');
            dialog.className = 'chim-settings profile-rules-dialog profile-starters-dialog';
            dialog.setAttribute('aria-labelledby', 'profile-starters-heading');
            const instance = dialog;
            const live = () => !disposed && dialog === instance;
            dialog.innerHTML = `<header class="pr-head chim-dialog-head"><div class="pr-head-text"><h2 id="profile-starters-heading">Starter Profiles</h2><p>Ready-made profiles you can edit or remove later</p></div>
                <button type="button" class="chim-dialog-close" aria-label="Close" data-close>×</button></header><div class="pr-body" data-root><p role="status">Checking your profiles and rules…</p></div>`;
            document.body.append(dialog);
            dialog.showModal();
            const root = dialog.querySelector('[data-root]');
            let preview = null, result = null, error = '', busy = false, changed = false;

            const ruleWords = rule => `When a new <b>${escape(rule.who)}</b> appears <span class="pr-arrow" aria-hidden="true">→</span> give them <b class="pr-target">${escape(profileLabel(rule.profile))}</b>`;
            const profileLabel = key => preview.profiles.find(p => p.key === key)?.label ?? key;
            const toCreate = () => preview.profiles.filter(p => p.status === 'missing').length;
            const toUpdate = () => preview.profiles.filter(p => p.status === 'update').length;
            const rulesToAdd = () => preview.rules.filter(r => r.status === 'missing').length;
            const followerChange = () => preview.follower.status === 'empty';
            const work = () => toCreate() + toUpdate() + rulesToAdd() + (followerChange() ? 1 : 0);
            const present = () => preview.profiles.some(p => p.id !== null) || preview.rules.some(r => r.status === 'present');

            const profileHtml = p => {
                const [text, tone] = STATUS[p.status] ?? [p.status, ''];
                const renamed = p.status === 'missing' && p.label !== p.name ? `<p class="pr-note">You already have a profile with this name, so the starter is named <b>${escape(p.label)}</b>. Yours is not changed.</p>` : '';
                return `<li class="pr-tile ps-profile"><h4>${escape(p.label)} <span class="pr-pill chim-keep-case"${tone ? ` data-tone="${tone}"` : ''}>${escape(text)}</span></h4>
                    <p>${escape(p.summary)}</p>${renamed}
                    <ul class="ps-changes">${p.changes.map(c => `<li>${escape(c)}</li>`).join('')}</ul>
                    ${p.status === 'update' ? '<p class="pr-dim pr-small">You have not edited it, so Create moves it to the new shipped settings.</p>' : ''}
                    ${p.status === 'edited' ? '<p class="pr-dim pr-small">Your changes are kept. Starter updates never overwrite an edited profile.</p>' : ''}</li>`;
            };
            const rulesHtml = () => `<div class="pr-plan-wrap"><table class="pr-plan"><thead><tr><th>Rule</th><th>Caught now</th><th>Status</th></tr></thead><tbody>${preview.rules.map(r => `<tr>
                    <td><b>${escape(r.label)}</b><br>${ruleWords(r)}<details class="pr-small"><summary>Advanced</summary><span class="pr-dim">Faction ${escape(r.faction)} · priority ${r.priority}</span></details></td>
                    <td>${r.matches === null ? '<span class="pr-dim">not counted</span>' : `${r.matches} of ${preview.known ?? 0} NPCs met`}</td>
                    <td>${r.status === 'present' ? 'Added' : 'Will be added'}</td></tr>`).join('')}</tbody></table></div>
                ${preview.counts_note ? `<p class="pr-dim pr-small">${escape(preview.counts_note)}</p>` : ''}`;
            const followerHtml = () => {
                const f = preview.follower;
                const companion = escape(profileLabel(f.starter));
                if (f.status === 'empty') return `<p>While an NPC follows you it will use <b>${companion}</b>. The follower profile is empty now, so Create sets it.</p>`;
                if (f.status === 'starter') return `<p>Followers already use <b>${companion}</b> while they follow you.</p>`;
                return `<p>Followers keep using <b>${escape(f.label ?? 'Profile #' + f.profile_id)}</b> while they follow you. Your choice is not changed.</p>`;
            };
            const resultHtml = () => {
                const r = result;
                const lines = [];
                if (r.kind === 'create') {
                    if (r.created.length) lines.push(`Created ${r.created.map(p => `<b>${escape(p.label)}</b>`).join(', ')}.`);
                    if (r.updated.length) lines.push(`Updated ${r.updated.map(p => `<b>${escape(p.label)}</b>`).join(', ')} to the new shipped settings.`);
                    if (r.rules_created.length) lines.push(`Added ${plural(r.rules_created.length, 'rule')}: ${r.rules_created.map(x => escape(x.label)).join(', ')}.`);
                    if (r.follower_profile_id !== null) lines.push(`Followers now use <b>${escape(profileLabel(preview.follower.starter))}</b> while they follow you.`);
                    if (!lines.length) lines.push('Everything was already added. Nothing changed.');
                    return `<section class="ps-result" aria-live="polite"><h3>Done</h3>${lines.map(l => `<p>${l}</p>`).join('')}
                        <p class="pr-lead">New NPCs get these profiles the first time you meet them. NPCs you already met keep theirs until you apply the rules to them.</p>
                        <div class="pb-bar">${rulesButton ? '<button type="button" class="btn-base btn-secondary" data-apply>Apply to existing NPCs…</button>' : ''}<button type="button" class="btn-base btn-primary" data-close>Done</button></div></section>`;
                }
                lines.push(r.removed.length ? `Deleted ${r.removed.map(p => `<b>${escape(p.label)}</b>`).join(', ')}.` : 'No starter profile was deleted.');
                lines.push(`Removed ${plural(r.rules_removed, 'starter rule')}.`);
                if (r.follower_cleared) lines.push('The follower profile pointed at a deleted starter, so it is empty again.');
                const kept = r.kept.length ? `<p class="pr-lost">Kept, because ${r.kept.map(p => `<b>${escape(p.label)}</b> (${escape(p.reason === 'npcs' ? plural(p.npcs, 'NPC') + ' still use it' : KEPT[p.reason] ?? p.reason)})`).join(', ')}. Give those NPCs another profile in the NPC list or with Assignment rules, then remove again.</p>` : '';
                return `<section class="ps-result" aria-live="polite"><h3>Removed</h3>${lines.map(l => `<p>${l}</p>`).join('')}${kept}
                    <div class="pb-bar"><button type="button" class="btn-base btn-primary" data-close>Done</button></div></section>`;
            };

            const render = () => {
                if (!live()) return;
                if (result) { root.innerHTML = resultHtml(); return; }
                if (!preview) { root.innerHTML = `<p class="pr-error" role="alert">${escape(error)} Close and open Starter Profiles again to retry.</p>`; return; }
                const n = work();
                root.innerHTML = `<p class="pr-lead">Starters change behaviour settings only: no prompt, models or voices. Every setting they leave alone still follows Global, and you can edit them like any profile.</p>
                    <h3 class="pr-sub">Profiles</h3><ul class="pr-tiles ps-profiles">${preview.profiles.map(profileHtml).join('')}</ul>
                    <h3 class="pr-sub">Rules For New NPCs</h3>${rulesHtml()}
                    <h3 class="pr-sub">While Following You</h3>${followerHtml()}
                    <p class="pr-dim pr-small">Nothing changes for NPCs you already met. NPCs no rule matches keep using Global.</p>
                    ${error ? `<p class="pr-error" role="alert">${escape(error)}</p>` : ''}
                    <div class="pb-bar chim-dialog-foot">${present() ? `<button type="button" class="btn-base btn-danger ps-remove" data-remove${busy ? ' disabled' : ''}>Remove starter profiles…</button>` : ''}
                        <span class="pr-dim">${n ? '' : 'Everything is already added.'}</span>
                        <button type="button" class="btn-base btn-secondary" data-close${busy ? ' disabled' : ''}>Cancel</button>
                        <button type="button" class="btn-base btn-primary" data-create${n && !busy ? '' : ' disabled'}>${busy ? 'Working…' : 'Create'}</button></div>`;
            };
            const load = async () => {
                try { preview = await api('preview', {}); error = ''; } catch (e) { preview = null; error = e.message; }
                render();
            };
            // Runs one write at the previewed revision; a refusal reads the preview again so the person sees what changed.
            const write = async (path, kind) => {
                if (busy || !preview) return;
                busy = true; error = ''; render();
                try {
                    const done = await api(path, {expected_revision: preview.revision});
                    if (!live()) return;
                    changed = true;
                    preview = done.preview;
                    result = {...done, kind};
                } catch (e) {
                    if (!live()) return;
                    const message = e.status && e.status < 500 ? e.message : 'Could not confirm that change. The preview was read again; check it before trying again.';
                    await load();
                    error = message;
                } finally {
                    busy = false;
                    render();
                }
            };
            const confirmRemove = () => new Promise(resolve => {
                const starters = preview.profiles.filter(p => p.id !== null);
                const box = document.createElement('dialog');
                box.className = 'pr-confirm';
                box.innerHTML = `<h3 class="chim-keep-case">Remove starter profiles?</h3><p>This deletes the starter rules and each starter profile no NPC, rule or narrator uses${starters.some(p => p.status === 'edited') ? ', including your edits to it' : ''}. A starter profile NPCs still use is kept and listed. If followers use a deleted starter, the follower profile becomes empty.</p>
                    ${starters.length ? `<ul class="pr-confirm-list">${starters.map(p => `<li>${escape(p.label)}${p.status === 'edited' ? ' (edited)' : ''}</li>`).join('')}</ul>` : ''}
                    <div class="pr-confirm-actions"><button type="button" class="btn-base btn-secondary" data-no>Cancel</button><button type="button" class="btn-base btn-danger" data-yes>Remove</button></div>`;
                chimFrameDialog(box, {foot: box.querySelector('.pr-confirm-actions'), cancel: box.querySelector('[data-no]')});
                dialog.append(box);
                box.addEventListener('close', () => { box.remove(); resolve(box.returnValue === 'yes'); });
                box.querySelector('[data-no]').addEventListener('click', () => box.close('no'));
                box.querySelector('[data-yes]').addEventListener('click', () => box.close('yes'));
                box.showModal();
            });
            const close = () => {
                if (busy || !live()) return;
                dialog.close();
                dialog.remove();
                dialog = null;
                if (changed) onChange();
                button.focus();
            };

            dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
            dialog.addEventListener('click', async event => {
                const t = event.target.closest('button');
                if (!t || t.closest('dialog') !== dialog) return;
                if (t.matches('[data-close]')) close();
                else if (t.matches('[data-create]')) write('create', 'create');
                else if (t.matches('[data-remove]')) { if (await confirmRemove()) write('remove', 'remove'); }
                else if (t.matches('[data-apply]')) {
                    close();
                    if (rulesButton) { rulesButton.dataset.openView = 'apply'; rulesButton.click(); }
                }
            });
            await load();
        };

        button.addEventListener('click', open);
        if (!autoOpened && new URLSearchParams(window.location.search).get('starters') === '1') {
            autoOpened = true;
            try {
                const url = new URL(window.location.href);
                url.searchParams.delete('starters');
                window.history.replaceState(window.history.state, '', url);
            } catch { /* the dialog still opens */ }
            open();
        }
        return () => { disposed = true; dialog?.remove(); dialog = null; button.removeEventListener('click', open); };
    }
    return {bind};
})();
