/**
 * Control Panel › Playthrough Management: named copies of a playthrough (NPC runtime, save points and story rows).
 * GET /edit/playthrough-copies lists {playthroughs:[{playthrough_id, active, last_saved_gamets}],
 * copies:[{copy_id, playthrough_id, label, created_at}], deleted_copies:[{...same header, deleted_at}]}. POST the same
 * path with {playthrough_id, label} makes a copy; POST /edit/playthrough-copies/{copy_id}/restore with {} restores one.
 * Deleting goes through one reviewed flow for a single copy and for a checkbox selection (at most 50):
 * POST .../cleanup-preview {copy_ids} answers {preview_token, expires_at, copies:[header]}, the dialog shows exactly
 * those copies, and POST .../cleanup {preview_token} moves them into the server's recovery store. Nothing is purged:
 * POST .../{copy_id}/recover with {} puts the exact deleted copy back. Only copy rows move, so copies of the active
 * playthrough can be deleted too. A 409 means an expired or stale review, or a refusal.
 * Every request, the read included, sends X-Chim-Request: playthrough-copies with a JSON Content-Type, as the
 * route's same-origin check requires. One write runs at a time; every write, answered or not, is followed by a fresh
 * read so the lists show the server's state. A restore asks for confirmation first and is offered only while the
 * copy's original playthrough is listed and inactive; whether it can be restored is the server's call.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.control-page[data-control-tab="storage"]');
    const content = root?.querySelector('#control-content');
    const statusLine = root?.querySelector('[data-pt-status]');
    const errorLine = root?.querySelector('[data-pt-error]');
    const refreshButton = root?.querySelector('[data-pt-refresh]');
    if (!root || !content || !statusLine || !errorLine || !refreshButton) return;
    const PATH = root.dataset.apiBase + '/playthrough-copies';
    const MARKER = 'playthrough-copies';
    const LABEL_MAX = 128;
    const CLEANUP_MAX = 50;
    const READ_FAILED = 'Playthroughs and copies could not be loaded.';

    const el = (tag, props = {}, ...children) => {
        const node = document.createElement(tag);
        Object.entries(props).forEach(([key, value]) => {
            if (value === null || value === undefined || value === false) return;
            if (key === 'text') node.textContent = String(value);
            else if (key === 'className') node.className = value;
            else node.setAttribute(key, value === true ? '' : String(value));
        });
        children.flat().forEach(child => { if (child !== null && child !== undefined && child !== false) node.append(child); });
        return node;
    };
    const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
    const isId = value => (typeof value === 'string' && value.trim() !== '') || (Number.isSafeInteger(value) && value > 0);
    const optionalText = value => value === null || value === undefined || typeof value === 'string';
    const validPlaythrough = item => isObject(item) && isId(item.playthrough_id) && typeof item.active === 'boolean'
        && (item.last_saved_gamets === null || item.last_saved_gamets === undefined
            || Number.isFinite(item.last_saved_gamets) || typeof item.last_saved_gamets === 'string');
    const validCopy = item => isObject(item) && isId(item.copy_id) && isId(item.playthrough_id)
        && typeof item.label === 'string' && optionalText(item.created_at);
    const validDeleted = item => validCopy(item) && optionalText(item.deleted_at);
    const validList = data => isObject(data) && Array.isArray(data.playthroughs) && Array.isArray(data.copies)
        && data.playthroughs.every(validPlaythrough) && data.copies.every(validCopy)
        && (data.deleted_copies === undefined || (Array.isArray(data.deleted_copies) && data.deleted_copies.every(validDeleted)));
    const validPreview = value => isObject(value) && typeof value.preview_token === 'string' && value.preview_token !== ''
        && typeof value.expires_at === 'string' && value.expires_at !== '' && Array.isArray(value.copies)
        && value.copies.length > 0 && value.copies.length <= CLEANUP_MAX && value.copies.every(validCopy)
        && new Set(value.copies.map(copy => String(copy.copy_id))).size === value.copies.length;

    let data = null;
    let loadFailed = false;
    let recoveryReported = true;
    let busy = false;
    let readSequence = 0;
    let dialog = null;
    // Form draft and copy selection kept across re-renders, so a refusal or a refresh never loses them.
    const draft = {playthrough: null, label: ''};
    const selected = new Set();

    const announce = (message) => { errorLine.textContent = ''; statusLine.textContent = message; };
    const alarm = (message) => { statusLine.textContent = ''; errorLine.textContent = message; };
    const plural = (count, one, many) => count === 1 ? one : `${count} ${many}`;
    const copyLabel = copy => copy.label.trim() !== '' ? copy.label : 'Unnamed copy';
    const idSafe = value => String(value).replace(/[^A-Za-z0-9_-]/g, '_');

    // Only a refusal stated in readable JSON has a known outcome; a lost connection or an unreadable answer leaves it unknown.
    async function request(url, body) {
        const write = body !== undefined;
        let reply;
        try {
            reply = await fetch(url, {
                method: write ? 'POST' : 'GET', cache: 'no-store', credentials: 'same-origin',
                headers: {Accept: 'application/json', 'Content-Type': 'application/json', 'X-Chim-Request': MARKER},
                ...(write ? {body: JSON.stringify(body)} : {}),
            });
        } catch {
            throw Object.assign(new Error('The server could not be reached.'), {unknown: true});
        }
        const value = await reply.json().catch(() => null);
        if (!reply.ok) {
            const code = isObject(value) && typeof value.error === 'string' ? value.error : '';
            throw Object.assign(new Error('The server answered HTTP ' + reply.status + '.'), {status: reply.status, code, unknown: reply.status >= 500 || !isObject(value)});
        }
        if (!isObject(value)) throw Object.assign(new Error('The server sent an answer this page cannot read.'), {unknown: true});
        return value;
    }

    const FORBIDDEN = 'The server refused this request. Reload the page and try again.';
    // A review only reads, so its failures never leave a deletion half-done; every other write may have run when unanswered.
    const WORDS = {
        copy: {unknown: 'The copy may or may not have been made. ', missing: 'That save no longer exists.',
            refused: 'The copy was refused.', said: 'The copy was refused. ', failed: 'The copy failed. '},
        restore: {unknown: 'The restore may or may not have run. ', missing: 'That copy no longer exists.',
            refused: 'The original save must not be the one you are playing, an older copy’s save points must still match, and every NPC the copy names must still exist.',
            said: 'The restore was refused. ', failed: 'The restore failed. '},
        preview: {unknown: 'The deletion could not be reviewed, so nothing was deleted. ',
            missing: 'The deletion could not be reviewed, so nothing was deleted. One or more of those copies may no longer exist.',
            refused: 'The server refused to review that deletion, so nothing was deleted. One or more of those copies may have changed.',
            said: 'The deletion review was refused, so nothing was deleted. ', failed: 'The deletion review failed, so nothing was deleted. '},
        cleanup: {unknown: 'The deletion may or may not have run. ',
            missing: 'The server no longer recognises this review. Review the deletion again.',
            refused: 'The server refused the deletion: the review expired, was already used, or the copies changed. Review the deletion again.',
            said: 'The deletion was refused. ', failed: 'The deletion failed. '},
        recover: {unknown: 'The recovery may or may not have run. ', missing: 'That deleted copy is no longer in the recovery list.',
            refused: 'The server refused to recover that copy.', said: 'The recovery was refused. ', failed: 'The recovery failed. '},
    };
    function describe(error, kind) {
        const words = WORDS[kind];
        const code = error.code || '';
        const list = loadFailed ? ' Refresh the list before trying again.' : ' Check the refreshed list before trying again.';
        if (error.unknown) return words.unknown + error.message + list;
        if (code === 'forbidden') return FORBIDDEN;
        if (code === 'invalid_origin' || error.status === 403) return 'The server refused a change it could not confirm came from this page. Reload the page and try again.';
        if (error.status === 404) return words.missing + list;
        if (error.status === 409) return words.refused + list;
        // 400 and 413 answers carry a readable sentence; it is shown as text.
        if (error.status === 400 || error.status === 413) return words.said + (code || error.message);
        return words.failed + error.message;
    }

    // Reads the lists; a later read or a page exit makes an earlier answer stale.
    async function refresh() {
        const sequence = ++readSequence;
        content.setAttribute('aria-busy', 'true');
        try {
            const value = await request(PATH);
            saves = await window.SaveLabel.load(root.dataset.apiBase);
            if (sequence !== readSequence) return false;
            if (!validList(value)) throw new Error(READ_FAILED);
            recoveryReported = Array.isArray(value.deleted_copies);
            if (!recoveryReported) value.deleted_copies = [];
            data = value;
            loadFailed = false;
            const listed = new Set(data.copies.map(copy => String(copy.copy_id)));
            [...selected].forEach(id => { if (!listed.has(id)) selected.delete(id); });
        } catch (error) {
            if (sequence !== readSequence) return false;
            loadFailed = error?.code === 'forbidden' ? FORBIDDEN : true;
        }
        content.setAttribute('aria-busy', 'false');
        render();
        return true;
    }

    // Game time is stored in game-timestamp units; one in-game day is 10,000,000 (as in save-delete.js).
    const formatGameTime = value => {
        if (value === null || value === undefined || value === '') return null;
        return typeof value === 'number' && value >= 0 ? `Day ${Math.floor(value / 10000000) + 1}` : String(value);
    };
    const UTC_TIME = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::\d{2}(?:\.\d+)?)?(Z|[+-]00:?00)?$/;
    const timeText = value => {
        const match = UTC_TIME.exec(value);
        if (!match) return value;
        // A value with a zone is shown in the viewer's local time; one without is shown as the wall-clock time it records.
        const date = new Date(`${match[1]}T${match[2]}Z`);
        const zone = match[3] ? {} : {timeZone: 'UTC'};
        return `${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric', ...zone}).replace(/\s/g, '\u00a0')} ${date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit', ...zone}).replace(/\s/g, '\u00a0')}`;
    };
    const timeCell = value => {
        if (!value) return el('span', {className: 'pt-copy-muted', text: 'Unknown'});
        return UTC_TIME.test(value) ? el('time', {datetime: value, text: timeText(value)}) : el('span', {text: value});
    };
    const pill = active => el('span', {className: 'status-pill ' + (active ? 'pt-copy-active' : 'pt-copy-inactive'), text: active ? 'Playing now' : 'Not playing'});
    // Save labels by playthrough_id (save-label.js), read with the lists.
    let saves = new Map();
    const saveName = id => window.SaveLabel.nameOf(saves, id);
    const actionButton = (text, props = {}) => el('button', {type: 'button', className: 'btn-base', ...props, text});
    const originalOf = copy => data.playthroughs.find(item => String(item.playthrough_id) === String(copy.playthrough_id));
    const originalCell = copy => {
        const original = originalOf(copy);
        return [el('span', {title: 'Save ID ' + copy.playthrough_id, text: saveName(copy.playthrough_id)}), ' ',
            original ? pill(original.active) : el('span', {className: 'status-pill status-unknown', text: 'Missing'})];
    };
    // Newest first; ISO UTC times sort as text.
    const newestFirst = (list, key) => [...list].sort((a, b) => String(b[key] ?? '').localeCompare(String(a[key] ?? '')));

    // Restore is offered only while its original is listed and inactive; the reason sits beside the held button.
    function restoreBlocker(copy) {
        const original = originalOf(copy);
        if (!original) return 'Original save not found.';
        if (original.active) return 'You are playing the original save now. Load another save first.';
        return null;
    }

    function renderCopyForm() {
        const section = el('section', {className: 'pt-copy-section', 'aria-labelledby': 'pt-copy-make-title'},
            el('h2', {id: 'pt-copy-make-title', className: 'pt-copy-heading', text: 'Make A Copy'}));
        if (data.playthroughs.length === 0) {
            section.append(el('p', {className: 'empty-state', text: 'No saves are recorded yet. Load a save in the game to start one.'}));
            return section;
        }
        const ids = data.playthroughs.map(item => String(item.playthrough_id));
        if (draft.playthrough === null || !ids.includes(draft.playthrough)) {
            const active = data.playthroughs.find(item => item.active);
            draft.playthrough = String((active ?? data.playthroughs[0]).playthrough_id);
        }
        const select = el('select', {name: 'playthrough_id', required: true},
            data.playthroughs.map(item => {
                const listed = saves.get(String(item.playthrough_id));
                const option = el('option', {value: String(item.playthrough_id), text: listed ? window.SaveLabel.full(listed) : saveName(item.playthrough_id) + (item.active ? ' (playing now)' : '')});
                option.selected = String(item.playthrough_id) === draft.playthrough;
                return option;
            }));
        const input = el('input', {type: 'text', name: 'label', required: true, maxlength: LABEL_MAX, autocomplete: 'off', spellcheck: 'false', 'aria-describedby': 'pt-copy-label-help'});
        input.value = draft.label;
        const submit = el('button', {type: 'submit', className: 'btn-base btn-save', 'data-pt-submit': true, text: 'Make Copy'});
        const help = el('p', {id: 'pt-copy-label-help', className: 'pt-copy-help', text: `A name to recognise the copy by, up to ${LABEL_MAX} characters on one line.`});
        const form = el('form', {className: 'control-filters pt-copy-form', novalidate: true},
            el('label', {}, 'Save', select),
            el('label', {}, 'Copy name', input),
            submit, help);
        select.addEventListener('change', () => { draft.playthrough = select.value; });
        input.addEventListener('input', () => { draft.label = input.value; input.removeAttribute('aria-invalid'); });
        form.addEventListener('submit', event => {
            event.preventDefault();
            if (busy) return;
            const label = input.value.trim();
            const problem = label === '' ? 'Enter a name for the copy.'
                : [...label].length > LABEL_MAX ? `Use at most ${LABEL_MAX} characters for the name.`
                : /\p{Cc}/u.test(label) ? 'Remove control characters, such as tabs, from the name.' : null;
            if (problem) {
                input.setAttribute('aria-invalid', 'true');
                alarm(problem);
                input.focus();
                return;
            }
            makeCopy(select.value, label);
        });
        section.append(form);
        return section;
    }

    function renderPlaythroughs() {
        const section = el('section', {className: 'pt-copy-section', 'aria-labelledby': 'pt-copy-list-title'},
            el('h2', {id: 'pt-copy-list-title', className: 'pt-copy-heading', text: 'Saves'}));
        if (data.playthroughs.length === 0) {
            section.append(el('p', {className: 'empty-state', text: 'No saves.'}));
            return section;
        }
        const counts = new Map();
        data.copies.forEach(copy => counts.set(String(copy.playthrough_id), (counts.get(String(copy.playthrough_id)) ?? 0) + 1));
        section.append(el('div', {className: 'table-container pt-copy-table-container', tabindex: '0', role: 'region', 'aria-labelledby': 'pt-copy-list-title'},
            el('table', {className: 'pt-copy-table pt-playthrough-table'},
                el('caption', {className: 'visually-hidden', text: 'Saves'}),
                el('thead', {}, el('tr', {},
                    el('th', {scope: 'col', text: 'Save'}), el('th', {scope: 'col', text: 'Status'}),
                    el('th', {scope: 'col', text: 'Reached'}), el('th', {scope: 'col', text: 'Copies'}))),
                el('tbody', {}, data.playthroughs.map(item => {
                    const saved = formatGameTime(item.last_saved_gamets);
                    return el('tr', {},
                        el('th', {scope: 'row', className: 'chim-keep-case', title: 'Save ID ' + item.playthrough_id, text: saveName(item.playthrough_id)}),
                        el('td', {}, pill(item.active)),
                        el('td', {className: saved === null ? 'pt-copy-muted' : null, title: saved === null ? null : String(item.last_saved_gamets), text: saved ?? 'Not saved yet'}),
                        el('td', {text: String(counts.get(String(item.playthrough_id)) ?? 0)}));
                })))));
        return section;
    }

    function renderCopies() {
        const section = el('section', {className: 'pt-copy-section', 'aria-labelledby': 'pt-copy-copies-title'},
            el('h2', {id: 'pt-copy-copies-title', className: 'pt-copy-heading', text: 'Copies'}));
        if (data.copies.length === 0) {
            section.append(el('p', {className: 'empty-state', text: 'No copies yet.'}));
            return section;
        }
        const ordered = newestFirst(data.copies, 'created_at');
        const review = actionButton('Delete Selected…', {className: 'btn-base pt-copy-danger', 'data-pt-review': true, 'aria-describedby': 'pt-copy-selected-count'});
        const clear = actionButton('Clear Selection', {'data-pt-clear': true});
        review.addEventListener('click', () => {
            if (busy || selected.size === 0) return;
            const ids = ordered.map(copy => String(copy.copy_id)).filter(id => selected.has(id));
            reviewDeletion(ids, review);
        });
        clear.addEventListener('click', () => {
            if (busy || selected.size === 0) return;
            selected.clear();
            syncSelection();
            announce('Selection cleared.');
        });
        const all = el('input', {type: 'checkbox', 'data-pt-select-all': true});
        all.addEventListener('click', event => {
            if (busy) { event.preventDefault(); return; }
            if (selected.size > 0) selected.clear();
            else ordered.slice(0, CLEANUP_MAX).forEach(copy => selected.add(String(copy.copy_id)));
            syncSelection();
            if (selected.size > 0 && ordered.length > CLEANUP_MAX) announce(`Selected the newest ${CLEANUP_MAX} copies. Up to ${CLEANUP_MAX} can be deleted at once.`);
        });
        section.append(
            el('p', {className: 'pt-copy-help pt-copy-bulk-help', text: `Delete one copy from its row, or tick up to ${CLEANUP_MAX} and use Delete Selected. You review the exact copies before anything moves, and deleted copies can be recovered below.`}),
            el('div', {className: 'pt-copy-bulk', role: 'group', 'aria-label': 'Selected copies'},
                el('span', {id: 'pt-copy-selected-count', className: 'pt-copy-bulk-count', 'aria-live': 'polite', 'data-pt-count': true}),
                review, clear),
            el('div', {className: 'table-container pt-copy-table-container', tabindex: '0', role: 'region', 'aria-labelledby': 'pt-copy-copies-title'},
                el('table', {className: 'pt-copy-table pt-copies-table'},
                    el('caption', {className: 'visually-hidden', text: 'Copies'}),
                    el('thead', {}, el('tr', {},
                        el('th', {scope: 'col', className: 'pt-copy-select-col'}, all),
                        el('th', {scope: 'col', text: 'Name'}), el('th', {scope: 'col', text: 'Original Save'}),
                        el('th', {scope: 'col', text: 'Created'}), el('th', {scope: 'col', text: 'Actions'}))),
                    el('tbody', {}, ordered.map(copy => {
                        const id = String(copy.copy_id);
                        const blocker = restoreBlocker(copy);
                        const reasonId = 'pt-copy-reason-' + idSafe(id);
                        const label = copyLabel(copy);
                        const box = el('input', {type: 'checkbox', 'data-pt-select': id, 'aria-label': `Select ${label}`});
                        box.checked = selected.has(id);
                        box.addEventListener('click', event => {
                            if (busy) { event.preventDefault(); return; }
                            if (box.checked && selected.size >= CLEANUP_MAX) {
                                event.preventDefault();
                                alarm(`Up to ${CLEANUP_MAX} copies can be deleted at once. Delete or clear some of the selection first.`);
                                return;
                            }
                            if (box.checked) selected.add(id); else selected.delete(id);
                            if (errorLine.textContent.startsWith('Up to ')) errorLine.textContent = '';
                            syncSelection();
                        });
                        const restore = actionButton('Restore', {
                            'data-pt-restore': id,
                            'aria-label': `Restore ${label}`,
                            'data-pt-blocked': blocker ? '1' : null,
                            'aria-describedby': blocker ? reasonId : null,
                        });
                        restore.addEventListener('click', () => { if (!busy && !blocker) confirmRestore(copy, label, restore); });
                        const remove = actionButton('Delete', {className: 'btn-base pt-copy-danger-quiet', 'data-pt-delete': id, 'aria-label': `Delete ${label}`});
                        remove.addEventListener('click', () => { if (!busy) reviewDeletion([id], remove); });
                        return el('tr', {'data-pt-row': id},
                            el('td', {className: 'pt-copy-select-col'}, box),
                            el('th', {scope: 'row', className: 'pt-copy-label chim-keep-case', text: label}),
                            el('td', {}, originalCell(copy)),
                            el('td', {}, timeCell(copy.created_at)),
                            el('td', {}, el('div', {className: 'pt-copy-restore'}, restore, remove,
                                blocker ? el('span', {id: reasonId, className: 'pt-copy-reason', text: blocker}) : null)));
                    })))));
        return section;
    }

    function renderRecovery() {
        const section = el('section', {className: 'pt-copy-section', 'aria-labelledby': 'pt-copy-recovery-title'},
            el('h2', {id: 'pt-copy-recovery-title', className: 'pt-copy-heading', text: 'Recovery'}));
        if (!recoveryReported) {
            section.append(el('p', {className: 'empty-state', text: 'This server did not report deleted copies, so none can be recovered from here.'}));
            return section;
        }
        section.append(el('p', {className: 'pt-copy-help', text: 'Deleted copies stay here on the server. Recover puts the exact copy back in the Copies list.'}));
        if (data.deleted_copies.length === 0) {
            section.append(el('p', {className: 'empty-state', text: 'No deleted copies.'}));
            return section;
        }
        section.append(el('div', {className: 'table-container pt-copy-table-container', tabindex: '0', role: 'region', 'aria-labelledby': 'pt-copy-recovery-title'},
            el('table', {className: 'pt-copy-table pt-recovery-table'},
                el('caption', {className: 'visually-hidden', text: 'Deleted copies'}),
                el('thead', {}, el('tr', {},
                    el('th', {scope: 'col', text: 'Name'}), el('th', {scope: 'col', text: 'Original Save'}),
                    el('th', {scope: 'col', text: 'Created'}), el('th', {scope: 'col', text: 'Deleted'}), el('th', {scope: 'col', text: 'Recover'}))),
                el('tbody', {}, newestFirst(data.deleted_copies, 'deleted_at').map(copy => {
                    const label = copyLabel(copy);
                    // An orphan has no original to return to, so Recover is held with its reason beside it.
                    const blocker = originalOf(copy) ? null : 'Original save not found.';
                    const reasonId = 'pt-recover-reason-' + idSafe(String(copy.copy_id));
                    const recover = actionButton('Recover', {
                        'data-pt-recover': String(copy.copy_id),
                        'aria-label': `Recover ${label}`,
                        'data-pt-blocked': blocker ? '1' : null,
                        'aria-describedby': blocker ? reasonId : null,
                    });
                    recover.addEventListener('click', () => {
                        if (busy || blocker) return;
                        write('recover', PATH + '/' + encodeURIComponent(String(copy.copy_id)) + '/recover', {}, `Copy “${label}” was recovered to the Copies list.`);
                    });
                    return el('tr', {},
                        el('th', {scope: 'row', className: 'pt-copy-label chim-keep-case', text: label}),
                        el('td', {}, originalCell(copy)),
                        el('td', {}, timeCell(copy.created_at)),
                        el('td', {}, timeCell(copy.deleted_at)),
                        el('td', {}, el('div', {className: 'pt-copy-restore'}, recover,
                            blocker ? el('span', {id: reasonId, className: 'pt-copy-reason', text: blocker}) : null)));
                })))));
        return section;
    }

    // Controls that carry a copy id are found again by that id; the rest by their marker or form name.
    const KEYED = ['ptRestore', 'ptDelete', 'ptRecover', 'ptSelect'];
    const FLAGS = ['ptSubmit', 'ptReview', 'ptClear', 'ptSelectAll'];
    const attr = key => 'data-' + key.replace(/[A-Z]/g, letter => '-' + letter.toLowerCase());
    function focusSelector(node) {
        if (!node || !content.contains(node)) return null;
        const keyed = KEYED.find(key => node.dataset[key] !== undefined);
        if (keyed) return `[${attr(keyed)}="${CSS.escape(node.dataset[keyed])}"]`;
        const flag = FLAGS.find(key => node.dataset[key] !== undefined);
        if (flag) return `[${attr(flag)}]`;
        return node.name ? '[name="' + CSS.escape(node.name) + '"]' : null;
    }

    function render() {
        if (loadFailed && !data) {
            const retry = actionButton('Try Again', {className: 'btn-base btn-secondary'});
            retry.addEventListener('click', () => { content.replaceChildren(el('p', {role: 'status', text: 'Loading saves…'})); refresh(); });
            content.replaceChildren(el('p', {className: 'error', role: 'alert', text: loadFailed === FORBIDDEN ? READ_FAILED + ' ' + FORBIDDEN : READ_FAILED}), el('div', {className: 'btn-row'}, retry));
            return;
        }
        if (!data) return;
        // Keep keyboard focus on the same control when the lists are rebuilt.
        const focusKey = focusSelector(document.activeElement);
        const nodes = [renderCopyForm(), renderPlaythroughs(), renderCopies(), renderRecovery()];
        if (loadFailed) nodes.unshift(el('p', {className: 'error pt-copy-stale', role: 'alert', text: READ_FAILED + ' The lists below may be out of date.'}));
        content.replaceChildren(...nodes);
        syncSelection();
        if (focusKey) content.querySelector(focusKey)?.focus();
    }

    // Updates the selection count, the bulk buttons, the header box and row highlights without rebuilding the table.
    function syncSelection() {
        const total = data ? data.copies.length : 0;
        const count = content.querySelector('[data-pt-count]');
        if (count) {
            count.textContent = selected.size === 0
                ? `No copies selected (up to ${CLEANUP_MAX}).`
                : `${selected.size} of up to ${CLEANUP_MAX} selected.`;
        }
        const review = content.querySelector('[data-pt-review]');
        if (review) {
            review.textContent = selected.size === 0 ? 'Delete selected…' : `Delete ${plural(selected.size, 'selected copy', 'selected copies')}…`;
            review.dataset.ptBlocked = selected.size === 0 ? '1' : '';
        }
        const clear = content.querySelector('[data-pt-clear]');
        if (clear) clear.dataset.ptBlocked = selected.size === 0 ? '1' : '';
        const all = content.querySelector('[data-pt-select-all]');
        if (all) {
            const full = selected.size > 0 && (selected.size === total || selected.size === CLEANUP_MAX);
            all.checked = full;
            all.indeterminate = selected.size > 0 && !full;
            all.setAttribute('aria-label', selected.size > 0 ? 'Clear selection'
                : total > CLEANUP_MAX ? `Select the newest ${CLEANUP_MAX} copies` : 'Select all copies');
        }
        content.querySelectorAll('[data-pt-select]').forEach(box => {
            box.checked = selected.has(box.dataset.ptSelect);
            box.closest('tr')?.classList.toggle('pt-copy-row-selected', box.checked);
        });
        syncBusy();
    }

    // While a write runs, every write control is held (aria-disabled keeps focus where it is) and Refresh waits.
    const HELD = '[data-pt-submit], [data-pt-restore], [data-pt-delete], [data-pt-recover], [data-pt-review], [data-pt-clear], [data-pt-select], [data-pt-select-all]';
    function syncBusy() {
        root.toggleAttribute('data-pt-busy', Boolean(busy));
        content.querySelectorAll(HELD).forEach(node => {
            if (busy || node.dataset.ptBlocked === '1') node.setAttribute('aria-disabled', 'true');
            else node.removeAttribute('aria-disabled');
        });
        content.querySelectorAll('.pt-copy-form input').forEach(node => { node.readOnly = Boolean(busy); });
        const submit = content.querySelector('[data-pt-submit]');
        if (submit) submit.textContent = busy === 'copy' ? 'Making Copy…' : 'Make Copy';
        if (busy) refreshButton.setAttribute('aria-disabled', 'true'); else refreshButton.removeAttribute('aria-disabled');
    }

    const BUSY_TEXT = {copy: 'Making copy…', restore: 'Restoring copy…', cleanup: 'Moving copies to Recovery…', recover: 'Recovering copy…'};
    // explain(), when given, adds what the fresh read shows about a failed write's outcome.
    async function write(kind, url, body, success, onSuccess, explain) {
        busy = kind;
        syncBusy();
        announce(BUSY_TEXT[kind]);
        let failure = null;
        try { await request(url, body); } catch (error) { failure = error; }
        if (!failure && kind === 'copy') draft.label = '';
        if (!failure && onSuccess) onSuccess();
        await refresh();
        busy = false;
        syncBusy();
        if (failure) { alarm(describe(failure, kind) + (explain ? explain() : '')); errorLine.focus(); }
        else { announce(success + (loadFailed ? ' Refresh to update the list.' : '')); if (kind !== 'copy') statusLine.focus(); }
    }

    const makeCopy = (playthroughId, label) => {
        const original = data.playthroughs.find(item => String(item.playthrough_id) === playthroughId);
        write('copy', PATH, {playthrough_id: original ? original.playthrough_id : playthroughId, label},
            `Copy “${label}” of playthrough ${playthroughId} was made.`);
    };

    // Single and selected deletions share one review: the server names the exact copies and how long the review holds.
    async function reviewDeletion(ids, opener) {
        if (busy || ids.length === 0) return;
        if (ids.length > CLEANUP_MAX) { alarm(`Up to ${CLEANUP_MAX} copies can be deleted at once.`); return; }
        const byId = new Map(data.copies.map(copy => [String(copy.copy_id), copy]));
        busy = 'preview';
        syncBusy();
        announce(`Reviewing ${plural(ids.length, 'the copy', 'copies')} to delete…`);
        let preview = null;
        let failure = null;
        try {
            const value = await request(PATH + '/cleanup-preview', {copy_ids: ids.map(id => byId.get(id)?.copy_id ?? id)});
            if (!validPreview(value)) throw Object.assign(new Error('The server sent a review this page cannot read.'), {unknown: true});
            const reviewed = new Set(value.copies.map(copy => String(copy.copy_id)));
            if (value.copies.length !== ids.length || reviewed.size !== ids.length || ids.some(id => !reviewed.has(id))) {
                throw Object.assign(new Error('The selected copies changed. Refresh and review them again.'), {status: 409, code: 'selection_changed'});
            }
            preview = value;
        } catch (error) { failure = error; }
        if (failure) await refresh();
        busy = false;
        syncBusy();
        if (failure) { alarm(describe(failure, 'preview')); errorLine.focus(); return; }
        announce('');
        confirmCleanup(preview, opener);
    }

    function closeDialog(returnTo) {
        dialog?.close();
        dialog?.remove();
        dialog = null;
        if (returnTo) (returnTo.isConnected ? returnTo : root).focus();
    }

    // Builds a confirmation dialog with Cancel focused; the confirm button only acts while no write runs.
    function openDialog(title, body, confirmText, confirmClass, opener, onConfirm) {
        closeDialog();
        const current = el('dialog', {className: 'control-payload-dialog pt-copy-dialog', 'aria-labelledby': 'pt-copy-dialog-title', 'aria-describedby': 'pt-copy-dialog-body'});
        dialog = current;
        const cancel = actionButton('Cancel', {'data-pt-cancel': true});
        const confirm = actionButton(confirmText, {className: 'btn-base ' + confirmClass + ' pt-copy-confirm', 'data-pt-confirm': true});
        const close = el('button', {type: 'button', className: 'chim-dialog-close', 'aria-label': 'Close', text: '×'});
        // Every title here is a question, so it keeps sentence case.
        current.append(
            el('div', {className: 'modal-head chim-dialog-head'}, el('h2', {id: 'pt-copy-dialog-title', className: 'modal-title chim-keep-case', text: title}), close),
            el('div', {className: 'modal-body'},
                el('div', {id: 'pt-copy-dialog-body'}, body),
                el('div', {className: 'log-actions pt-copy-dialog-actions chim-dialog-foot'}, cancel, confirm)));
        const dismiss = () => closeDialog(opener);
        cancel.addEventListener('click', dismiss);
        close.addEventListener('click', dismiss);
        current.addEventListener('cancel', event => { event.preventDefault(); dismiss(); });
        current.addEventListener('click', event => { if (event.target === current) dismiss(); });
        confirm.addEventListener('click', () => {
            if (busy) return;
            closeDialog();
            statusLine.focus();
            onConfirm();
        });
        root.append(current);
        current.showModal();
        cancel.focus();
    }

    function confirmRestore(copy, label, opener) {
        openDialog('Restore this copy?', [
            el('p', {}, 'Save ', el('strong', {text: saveName(copy.playthrough_id)}), ' will go back to everything saved in copy ',
                el('strong', {text: `“${label}”`}), copy.created_at ? ` (made ${timeText(copy.created_at)})` : '', '.'),
            el('p', {text: 'Restoring replaces that save’s NPC states, save points, events, memories, diaries, quests and the rest of the copy with the copied versions. What happened after the copy is lost. Do not play that save while you restore.'}),
        ], 'Restore Copy', 'btn-primary', opener, () => {
            write('restore', PATH + '/' + encodeURIComponent(String(copy.copy_id)) + '/restore', {}, `Copy “${label}” was restored to save ${saveName(copy.playthrough_id)}.`);
        });
    }

    function confirmCleanup(preview, opener) {
        const copies = preview.copies;
        const count = copies.length;
        const ofActive = copies.some(copy => originalOf(copy)?.active);
        const expires = UTC_TIME.test(preview.expires_at)
            ? el('time', {datetime: preview.expires_at, text: timeText(preview.expires_at)})
            : el('span', {text: preview.expires_at});
        const body = [
            el('p', {text: `${count === 1 ? 'This copy moves' : `These ${count} copies move`} to Recovery on the server. Nothing is permanently removed, and you can recover ${count === 1 ? 'it' : 'them'} from the Recovery list.`}),
            el('ul', {className: 'pt-copy-preview-list', tabindex: '0', 'aria-label': count === 1 ? 'Copy to delete' : 'Copies to delete'}, copies.map(copy => {
                const original = originalOf(copy);
                return el('li', {'data-pt-preview': String(copy.copy_id)},
                    el('strong', {className: 'pt-copy-label', text: copyLabel(copy)}),
                    el('span', {className: 'pt-copy-preview-meta'}, ' · save ', el('span', {text: saveName(copy.playthrough_id)}),
                        original?.active ? ' (active)' : original ? '' : ' (missing)',
                        ' · made ', copy.created_at ? timeText(copy.created_at) : 'at an unknown time'));
            })),
            ofActive ? el('p', {text: 'Deleting a copy of the save you are playing moves only the stored copy. The save itself is not changed.'}) : null,
            el('p', {className: 'pt-copy-preview-meta', 'data-pt-expiry': true}, 'This review expires at ', expires, '. After that nothing is deleted, and you can review again.'),
        ];
        const ids = copies.map(copy => String(copy.copy_id));
        openDialog(count === 1 ? 'Delete this copy?' : `Delete ${count} copies?`, body,
            count === 1 ? 'Delete Copy' : `Delete ${count} Copies`, 'pt-copy-danger', opener, () => {
                write('cleanup', PATH + '/cleanup', {preview_token: preview.preview_token},
                    `${count === 1 ? `Copy “${copyLabel(copies[0])}” was` : `${count} copies were`} moved to Recovery.`,
                    () => ids.forEach(id => selected.delete(id)),
                    // A refusal can follow a deletion that ran (a retried request finds its review used), so the
                    // fresh lists decide what is reported; nothing is claimed when they could not be read.
                    () => {
                        if (loadFailed) return '';
                        const recovered = new Set(data.deleted_copies.map(copy => String(copy.copy_id)));
                        const moved = ids.filter(id => recovered.has(id)).length;
                        return moved === 0 ? ' The refreshed lists show none of the reviewed copies in Recovery.'
                            : moved === count ? ` The refreshed lists show ${count === 1 ? 'the copy' : 'all reviewed copies'} in Recovery.`
                            : ` The refreshed lists show ${moved} of the ${count} reviewed copies in Recovery.`;
                    });
            });
    }

    refreshButton.addEventListener('click', () => {
        if (busy) return;
        announce('Refreshing…');
        refresh().then(applied => { if (applied && !busy) announce(loadFailed ? '' : 'Lists refreshed.'); });
    });
    window.addEventListener('pagehide', event => { if (!event.persisted) { readSequence++; closeDialog(); } });
    refresh();
})();
