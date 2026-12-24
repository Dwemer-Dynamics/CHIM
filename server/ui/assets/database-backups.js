/**
 * Control Panel › Database: the database backups kept on this server.
 * GET /edit/database-backups answers {ready, reason, directory, schema_version, list_limit, backups:[{id, readable,
 * kind, created_at, label, schema_version, migration_count, chim_build, bytes, sha256, request_logs_included,
 * playthroughs, row_counts}]}. The read lists manifests only; opening the page never starts a backup.
 * POST the same path with {label, include_request_logs} makes one verified backup: 201 {backup}, 409 busy while another
 * runs, 503 not_ready when the backup folder is missing or not writable.
 * Each row can be downloaded (POST .../{id}/download-token, then a navigation to GET .../download/{token}), protected
 * or unprotected (POST .../{id}/protect {protected}) and deleted after a confirmation (POST .../{id}/delete {confirm: id};
 * 409 protected). A .chim-backup file is uploaded in chunks: POST .../uploads {bytes} → {upload_id, chunk_bytes},
 * POST .../uploads/{upload_id} {offset, data: base64} per chunk, then POST .../uploads/{upload_id}/finish {}, which
 * answers 201 {backup} or 422 {reason}. A failed upload is cancelled (POST .../uploads/{upload_id}/cancel {}).
 * Restore: POST .../{id}/restore-preview {} answers what restoring would do and a single-use token; the dialog asks for
 * the word RESTORE and POST .../restore {preview_token, confirm} queues the job for the root helper (202 {job}). The page
 * follows it with GET .../jobs/{job_id} every few seconds until it succeeds or fails; a job the helper never starts can
 * be withdrawn (POST .../jobs/{job_id}/cancel). Previous databases kept after a restore are listed and deleted through
 * POST .../kept/{database}/discard {confirm: database}, also a helper job.
 * Maintenance runs only on a click: POST .../maintenance/check {} answers sizes, the tables with most dead rows and
 * leftover schemas; POST .../maintenance/vacuum_analyze {}, .../compact_catalog {} and .../drop_test_schemas
 * {schemas, confirm: 'DROP'} answer {result: {message, database_bytes_before, database_bytes_after}}; 409 while another
 * maintenance action runs.
 * Factory reset: POST .../reset/preview {include_logs} answers the rows per table it would delete, what stays and a
 * single-use token; the dialog asks for RESET and POST .../reset {preview_token, confirm} makes a verified safety
 * backup and then clears the game data, answering {total, safety_backup_id, message}.
 * Every JSON request sends X-Chim-Request: database-backups with a JSON Content-Type, as the route's same-origin
 * check requires. One action runs at a time; each is followed by a fresh read so the list shows the server's state.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.control-page[data-control-tab="database"]');
    const content = root?.querySelector('#control-content');
    const form = root?.querySelector('[data-db-form]');
    const createButton = root?.querySelector('[data-db-create]');
    const refreshButton = root?.querySelector('[data-db-refresh]');
    const statusLine = root?.querySelector('[data-db-status]');
    const errorLine = root?.querySelector('[data-db-error]');
    const uploadForm = root?.querySelector('[data-db-upload]');
    const uploadButton = root?.querySelector('[data-db-upload-button]');
    const restoreDialog = root?.querySelector('[data-db-restore-dialog]');
    const checkButton = root?.querySelector('[data-db-check]');
    const reportBox = root?.querySelector('[data-db-maintenance-report]');
    const resetButton = root?.querySelector('[data-db-reset]');
    const resetLogs = root?.querySelector('[data-db-reset-logs]');
    if (!root || !content || !form || !createButton || !refreshButton || !statusLine || !errorLine || !uploadForm || !uploadButton || !restoreDialog || !checkButton || !reportBox || !resetButton || !resetLogs) return;
    const PATH = root.dataset.apiBase + '/database-backups';
    const MARKER = 'database-backups';
    const FORBIDDEN = 'The server refused this request. Reload the page and try again.';
    const READ_FAILED = 'The backup list could not be loaded.';
    const NOT_READY = {
        missing: 'The backup folder does not exist yet.',
        not_writable: 'The web server cannot write to the backup folder.',
        not_absolute: 'The backup folder setting must be an absolute path.',
    };
    const COUNT_LABELS = {
        core_playthrough: 'saves', core_npc: 'NPCs', core_memory: 'memories', core_context_event: 'events',
        core_npc_diary: 'diary entries', core_llm_request_log: 'request log entries',
    };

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
    const validBackup = item => isObject(item) && typeof item.id === 'string' && typeof item.readable === 'boolean'
        && typeof item.kind === 'string'
        && (!item.readable || (typeof item.created_at === 'string' && typeof item.label === 'string'
            && typeof item.schema_version === 'string' && Number.isSafeInteger(item.bytes)
            && Array.isArray(item.playthroughs) && isObject(item.row_counts)));
    const validList = value => isObject(value) && typeof value.ready === 'boolean' && typeof value.directory === 'string'
        && typeof value.schema_version === 'string' && Array.isArray(value.backups) && value.backups.every(validBackup);

    let data = null;
    let busy = false;
    let readSequence = 0;

    const announce = message => { errorLine.textContent = ''; statusLine.textContent = message; };
    const alarm = message => { statusLine.textContent = ''; errorLine.textContent = message; };

    async function request(body, suffix = '') {
        const write = body !== undefined;
        let reply;
        try {
            reply = await fetch(PATH + suffix, {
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
            const reason = isObject(value) && typeof value.reason === 'string' ? value.reason : '';
            throw Object.assign(new Error('The server answered HTTP ' + reply.status + '.'), {status: reply.status, code, reason, value});
        }
        if (!isObject(value)) throw Object.assign(new Error('The server sent an answer this page cannot read.'), {unknown: true});
        return value;
    }

    async function refresh() {
        const sequence = ++readSequence;
        content.setAttribute('aria-busy', 'true');
        let failure = null;
        try {
            const value = await request();
            if (sequence !== readSequence) return;
            if (!validList(value)) throw new Error(READ_FAILED);
            data = value;
        } catch (error) {
            if (sequence !== readSequence) return;
            data = null;
            failure = error?.code === 'forbidden' ? FORBIDDEN : READ_FAILED + ' ' + (error?.message ?? '');
        }
        content.setAttribute('aria-busy', 'false');
        render(failure);
    }

    // Shown in the viewer's local time as "Dec 21, 2026 5:58 PM"; anything unparseable is shown as recorded.
    const timeText = value => {
        const date = new Date(value ?? '');
        if (!value || Number.isNaN(date.getTime())) return value || 'Unknown';
        return `${date.toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}).replace(/\s/g, '\u00a0')} ${date.toLocaleTimeString('en-US', {hour: 'numeric', minute: '2-digit'}).replace(/\s/g, '\u00a0')}`;
    };
    const timeCell = value => el('time', {datetime: value ?? '', text: timeText(value)});
    const sizeText = bytes => {
        if (bytes < 1024) return `${bytes} B`;
        const units = ['KB', 'MB', 'GB', 'TB'];
        let size = bytes / 1024;
        let unit = 0;
        while (size >= 1024 && unit < units.length - 1) { size /= 1024; unit++; }
        return `${size.toFixed(size < 10 ? 1 : 0)} ${units[unit]}`;
    };
    // Internals (ids, schema numbers, table names, helper paths) stay reachable under a collapsed Advanced toggle.
    const advanced = (label, ...children) => el('details', {className: 'db-backup-advanced'}, el('summary', {text: label}), ...children);
    const shortVersion = version => String(version).replace(/^.*\\Version/, '');
    // Migration versions are timestamps, so they compare as text.
    function schemaPill(version) {
        const current = data.schema_version;
        if (!version || !current) return el('span', {className: 'status-pill status-unknown', text: 'Unknown'});
        if (version === current) return el('span', {className: 'status-pill db-schema-current', text: 'Current', title: shortVersion(version)});
        if (shortVersion(version) < shortVersion(current)) {
            return el('span', {className: 'status-pill db-schema-older', text: 'Older', title: `${shortVersion(version)}; this server is at ${shortVersion(current)}`});
        }
        return el('span', {className: 'status-pill db-schema-newer', text: 'Newer CHIM', title: `Made by a newer CHIM, so this server cannot restore it (${shortVersion(version)}; this server is at ${shortVersion(current)})`});
    }
    const contents = backup => {
        const parts = Object.entries(backup.row_counts)
            .filter(([table]) => COUNT_LABELS[table] && (table !== 'core_llm_request_log' || backup.request_logs_included))
            .map(([table, count]) => `${count.toLocaleString('en-US')} ${COUNT_LABELS[table]}`);
        if (!backup.request_logs_included) parts.push('no request logs');
        return parts.join(', ');
    };

    const KIND_TEXT = {manual: 'Manual', scheduled: 'Scheduled', uploaded: 'Uploaded', 'pre-restore': 'Safety', 'pre-reset': 'Safety', 'pre-update': 'Pre-update'};
    const activeJob = () => (data?.jobs ?? []).find(job => job.state === 'pending' || job.state === 'running') ?? null;
    const isNewer = backup => data.schema_version && shortVersion(backup.schema_version) > shortVersion(data.schema_version);
    const kindPill = kind => el('span', {className: 'status-pill db-kind-' + (KIND_TEXT[kind] ? kind : 'manual'), text: KIND_TEXT[kind] ?? kind});

    function actions(backup) {
        const cell = el('td', {className: 'db-backup-actions'});
        const button = (text, handler, extra = {}) => {
            const node = el('button', {type: 'button', className: 'btn-base', disabled: busy, ...extra, text});
            node.addEventListener('click', () => handler(backup));
            return node;
        };
        if (backup.readable) {
            let blocked = null;
            if (!data.restore_ready) blocked = 'Restoring needs the database helper installed on this server.';
            else if (isNewer(backup)) blocked = 'This backup is from a newer CHIM than this server.';
            else if (activeJob()) blocked = 'Wait for the running job to finish.';
            cell.append(button('Restore…', previewRestore, {className: 'btn-base btn-secondary', disabled: busy || Boolean(blocked), title: blocked}));
            cell.append(button('Download', download));
            cell.append(button(backup.protected ? 'Unprotect' : 'Protect', protect, {'aria-pressed': backup.protected ? 'true' : 'false'}));
        }
        cell.append(button('Delete', remove, {className: 'btn-base btn-danger', disabled: busy || backup.protected,
            title: backup.protected ? 'Unprotect this backup before deleting it.' : null}));
        return cell;
    }

    function render(failure) {
        createButton.disabled = busy || !data?.ready;
        refreshButton.disabled = busy;
        form.querySelectorAll('input').forEach(input => { input.disabled = busy || !data?.ready; });
        uploadForm.elements.file.disabled = busy || !data?.ready;
        uploadButton.disabled = busy || !data?.ready || !uploadForm.elements.file.files?.length;
        renderReport();
        resetButton.disabled = busy || !data?.ready || Boolean(activeJob());
        resetButton.title = data && !data.ready ? 'Reset Game Data needs the backup folder for its safety backup.' : '';
        resetLogs.disabled = busy;
        content.replaceChildren();
        if (failure) {
            content.append(el('p', {className: 'empty-state', text: failure}));
            return;
        }
        if (!data.ready) {
            content.append(el('div', {className: 'db-backup-setup'},
                el('p', {text: (NOT_READY[data.reason] ?? 'The backup folder is not ready.') + ' Folder: '}, el('code', {text: data.directory})),
                el('p', {text: 'Create it on the server, owned by the account that runs the web server, then refresh this page. For example:'}),
                el('pre', {text: `sudo install -d -m 750 -o www-data -g www-data ${data.directory}`}),
                el('p', {className: 'db-backup-muted', text: 'The folder is the "database_backup_directory" setting in config/config.inc.php.'})));
        }
        const section = el('section', {className: 'db-backup-section', 'aria-labelledby': 'db-backup-list-title'},
            el('h2', {id: 'db-backup-list-title', className: 'db-backup-heading', text: 'Backups On This Server'}));
        if (data.ready) {
            section.append(el('p', {className: 'control-meta', text: 'Folder: '}, el('code', {text: data.directory}),
                ` · Scheduled backups keep the newest ${data.keep_scheduled ?? 7}; manual, uploaded and protected backups are never pruned.`),
                advanced('Schema Version', el('p', {className: 'control-meta', text: `This server's schema: ${data.schema_version ? shortVersion(data.schema_version) : 'unknown'}`})));
        }
        content.append(...renderJobs());
        schedulePoll();
        if (data.backups.length === 0) {
            section.append(el('p', {className: 'empty-state', text: data.ready ? 'No backups yet.' : 'No backups can be listed until the folder exists.'}));
            content.append(section, ...renderKept());
            return;
        }
        const rows = data.backups.map(backup => {
            if (!backup.readable) {
                return el('tr', {},
                    el('th', {scope: 'row', className: 'chim-keep-case'}, el('span', {className: 'mono', text: backup.id})),
                    el('td', {}, kindPill(backup.kind)),
                    el('td', {colspan: '2', className: 'db-backup-muted', text: 'Unreadable: the manifest is missing or damaged. This backup cannot be trusted.'}),
                    actions(backup));
            }
            return el('tr', {},
                el('th', {scope: 'row', className: 'chim-keep-case'}, timeCell(backup.created_at),
                    backup.label ? el('div', {className: 'db-backup-label chim-keep-case', text: backup.label}) : null),
                el('td', {}, kindPill(backup.kind), backup.protected ? el('span', {className: 'status-pill db-protected', text: 'Protected'}) : null,
                    schemaPill(backup.schema_version)),
                el('td', {className: 'db-backup-size', text: sizeText(backup.bytes)}),
                el('td', {className: 'db-backup-contents'}, el('div', {text: contents(backup)}),
                    backup.uploaded_at ? el('div', {className: 'db-backup-muted', text: 'Uploaded ' + timeText(backup.uploaded_at)}) : null,
                    advanced('Backup ID', el('span', {className: 'mono db-backup-id', title: 'SHA-256 ' + (backup.sha256 ?? ''), text: backup.id}))),
                actions(backup));
        });
        section.append(el('div', {className: 'table-container db-backup-table-container', tabindex: '0', role: 'region', 'aria-labelledby': 'db-backup-list-title'},
            el('table', {className: 'db-backup-table'},
                el('thead', {}, el('tr', {}, ['Made', 'Kind', 'Size', 'Contents', 'Actions'].map(text => el('th', {scope: 'col', text})))),
                el('tbody', {}, rows))));
        if (data.backups.length >= (data.list_limit ?? Infinity)) {
            section.append(el('p', {className: 'control-meta', text: `Showing the newest ${data.list_limit} backups.`}));
        }
        content.append(section, ...renderKept());
    }

    const PHASES = {checking: 'Checking', safety_backup: 'Safety backup', loading: 'Loading', swapping: 'Switching',
        migrating: 'Migrating', verifying: 'Verifying', rolling_back: 'Undoing', deleting: 'Deleting', done: 'Done'};
    function renderJobs() {
        const job = activeJob() ?? (data.jobs ?? [])[0];
        if (!job) return [];
        const stateText = {pending: 'Waiting for the helper', running: 'Running', succeeded: 'Finished', failed: 'Failed'}[job.state] ?? job.state;
        const what = job.action === 'restore' ? `Restore of ${job.target}` : `Delete of ${job.target}`;
        const box = el('div', {className: 'db-job db-job-' + job.state, role: 'status'},
            el('strong', {text: `${what}: ${stateText}`}),
            job.phase && job.state === 'running' ? el('span', {className: 'db-backup-muted', text: ` · ${PHASES[job.phase] ?? job.phase}`}) : null,
            job.message ? el('div', {text: job.message}) : null,
            job.safety_backup_id ? el('div', {className: 'db-backup-muted', text: `Safety backup: ${job.safety_backup_id}`}) : null);
        const age = Date.now() - Date.parse(job.requested_at);
        if (job.state === 'pending' && age > 20000) {
            box.append(el('div', {text: 'The database helper has not picked this job up. Check that it is installed on the server.'}),
                advanced('Helper Setup', el('p', {className: 'control-meta', text: 'The helper is bin/chim-dbadmin with its sudoers rule (see examples/services/chim-dbadmin.sudoers).'})));
            const cancel = el('button', {type: 'button', className: 'btn-base', disabled: busy, text: 'Withdraw Job'});
            cancel.addEventListener('click', () => act(async () => {
                await request({}, '/jobs/' + job.job_id + '/cancel');
                announce('The job was withdrawn. Nothing was changed.');
            }));
            box.append(cancel);
        }
        return [box];
    }

    function renderKept() {
        const kept = data.kept_databases ?? [];
        const section = el('section', {className: 'db-backup-section', 'aria-labelledby': 'db-kept-title'},
            el('h2', {id: 'db-kept-title', className: 'db-backup-heading', text: 'Previous Databases Kept After A Restore'}));
        if (!data.restore_ready) {
            section.append(el('p', {className: 'control-meta', text: 'Restoring needs the database helper installed on the server.'}),
                advanced('Helper Setup', el('p', {className: 'control-meta', text: 'The helper is bin/chim-dbadmin, installed as root with its sudoers rule and /etc/chim/dbadmin.json. See examples/services/chim-dbadmin.json and chim-dbadmin.sudoers.'})));
        }
        if (kept.length === 0) {
            section.append(el('p', {className: 'empty-state', text: 'None.'}));
            return [section];
        }
        section.append(el('p', {className: 'control-meta', text: 'Each is the whole database as it was just before a restore. It takes disk space until you delete it.'}));
        const list = el('ul', {className: 'db-kept-list'});
        kept.forEach(name => {
            const remove = el('button', {type: 'button', className: 'btn-base btn-danger', disabled: busy || !data.restore_ready || Boolean(activeJob()), text: 'Delete'});
            remove.addEventListener('click', () => act(async () => {
                if (!window.confirm(`Delete the kept database ${name}? It cannot be recovered afterwards.`)) {
                    announce('Nothing was deleted.');
                    return;
                }
                await request({confirm: name}, '/kept/' + encodeURIComponent(name) + '/discard');
                announce(`Deleting ${name}…`);
            }));
            list.append(el('li', {}, el('code', {text: name}), ' ', remove));
        });
        section.append(list);
        return [section];
    }

    // While a job is unfinished the page re-reads it every three seconds; the API may be briefly unavailable while
    // the database is switched, so failed reads are retried rather than reported.
    let pollTimer = null;
    function schedulePoll() {
        clearTimeout(pollTimer);
        const job = activeJob();
        if (!job) return;
        pollTimer = setTimeout(async () => {
            try {
                const value = await request(undefined, '/jobs/' + job.job_id);
                if (value.job && value.job.state !== job.state && (value.job.state === 'succeeded' || value.job.state === 'failed')) {
                    (value.job.state === 'succeeded' ? announce : alarm)(value.job.message ?? 'The job finished.');
                }
            } catch {
                // Retried on the next tick.
            }
            if (!busy) await refresh();
        }, 3000);
    }

    // The typed-confirm pattern shared with Manage Saves: "Type <word> to confirm" above its own input line.
    const typedConfirm = (word, input) => [
        el('p', {}, el('label', {for: input.id, className: 'db-confirm-label chim-keep-case'}, 'Type ', el('strong', {text: word}), ' to confirm')),
        input];

    const RELATION = {
        same: 'Its schema matches this server.',
        older: count => `It is from an older CHIM; ${count} migration${count === 1 ? '' : 's'} will bring it up to date after the restore.`,
        unsupported: 'This backup does not match a supported CHIM release. Check the server version.',
    };
    const previewRestore = backup => act(async () => {
        const value = await request({}, '/' + encodeURIComponent(backup.id) + '/restore-preview');
        const relation = value.schema === 'older' ? RELATION.older(value.migrations_to_apply ?? 0) : RELATION[value.schema] ?? '';
        const canRestore = typeof value.preview_token === 'string';
        const input = el('input', {type: 'text', id: 'db-confirm-input', name: 'confirm', autocomplete: 'off', spellcheck: 'false', 'aria-describedby': 'db-restore-help'});
        const confirmButton = el('button', {type: 'submit', className: 'btn-base btn-danger', disabled: true, text: 'Restore'});
        const cancelButton = el('button', {type: 'button', className: 'btn-base', text: 'Cancel'});
        input.addEventListener('input', () => { confirmButton.disabled = input.value !== 'RESTORE'; });
        const closeButton = el('button', {type: 'button', className: 'chim-dialog-close', 'aria-label': 'Close', text: '×'});
        const dialogForm = el('form', {method: 'dialog'},
            el('div', {className: 'chim-dialog-head'}, el('h2', {id: 'db-restore-title', className: 'chim-keep-case', text: 'Restore this backup?'}), closeButton),
            el('p', {className: 'chim-keep-case'}, el('strong', {text: timeText(backup.created_at)}), backup.label ? ` · ${backup.label}` : '', ` · ${sizeText(backup.bytes)}`),
            el('p', {text: contents(backup)}),
            el('p', {text: relation}),
            el('ul', {},
                el('li', {text: 'Everything in the current CHIM database is replaced: saves, NPCs, memories, events, profiles and settings.'}),
                el('li', {text: 'A safety backup of the current database is made first, and the current database is kept until you delete it.'}),
                el('li', {text: 'API keys, voice samples, the audio cache and the configuration file are not touched.'}),
                el('li', {text: 'Stop playing first. Requests from the game fail for a few seconds while the database is switched.'})),
            canRestore ? typedConfirm('RESTORE', input) : el('p', {className: 'db-backup-muted', text: value.restore_ready ? '' : 'The database helper is not installed on this server.'}),
            el('p', {id: 'db-restore-help', className: 'db-backup-muted', text: ''}),
            el('div', {className: 'btn-row db-dialog-footer chim-dialog-foot'}, cancelButton, canRestore ? confirmButton : null));
        cancelButton.addEventListener('click', () => restoreDialog.close());
        closeButton.addEventListener('click', () => restoreDialog.close());
        dialogForm.addEventListener('submit', event => {
            event.preventDefault();
            if (input.value !== 'RESTORE') return;
            restoreDialog.close();
            act(async () => {
                const queued = await request({preview_token: value.preview_token, confirm: 'RESTORE'}, '/restore');
                announce(`Restore started (job ${queued.job?.job_id ?? ''}). This page follows its progress.`);
            });
        });
        restoreDialog.replaceChildren(dialogForm);
        announce('');
        restoreDialog.showModal();
        (canRestore ? input : cancelButton).focus();
    });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || !data?.ready) return;
        const label = form.elements.label.value.trim();
        busy = true;
        render(null);
        announce('Making a backup. This can take a minute on a large database…');
        try {
            const value = await request({label, include_request_logs: form.elements.include_request_logs.checked});
            const backup = value.backup;
            form.elements.label.value = '';
            announce(`Backup made and verified: ${backup?.id ?? 'new backup'} (${sizeText(backup?.bytes ?? 0)}).`);
        } catch (error) {
            if (error.code === 'forbidden') alarm(FORBIDDEN);
            else if (error.code === 'busy') alarm('Another backup is running. Wait for it to finish, then refresh.');
            else if (error.code === 'not_ready') alarm('The backup folder is not ready. Refresh to see what is missing.');
            else if (error.status === 400 || error.status === 413) alarm('The backup was refused: ' + (error.code || error.message));
            else if (error.unknown) alarm('The backup may or may not have been made. ' + error.message + ' Check the refreshed list.');
            else alarm('The backup failed. ' + (error.code || error.message));
        } finally {
            busy = false;
            await refresh();
        }
    });
    // Runs one action at a time, reports its outcome and always re-reads the list.
    async function act(work) {
        if (busy) return;
        busy = true;
        render(null);
        try {
            await work();
        } catch (error) {
            if (error.code === 'forbidden') alarm(FORBIDDEN);
            else if (error.code === 'invalid_origin') alarm('The server refused a change it could not confirm came from this page. Reload the page and try again.');
            else if (error.code === 'busy') alarm('A backup is being made. Wait for it to finish, then try again.');
            else if (error.code === 'not_ready') alarm('The backup folder is not ready. Refresh to see what is missing.');
            else if (error.code === 'protected') alarm('That backup is protected. Unprotect it before deleting it.');
            else if (error.code === 'rejected') alarm('The file was not accepted: ' + error.reason);
            else if (error.code === 'helper_missing') alarm('The database helper is not installed on this server, so nothing was restored or deleted.');
            else if (error.code === 'job_running') alarm('Another database job is still running. Wait for it to finish.');
            else if (error.code === 'preview_expired') alarm('The restore confirmation expired or was already used. Open Restore again.');
            else if (error.code === 'maintenance_running') alarm('Another maintenance action is running. Wait for it to finish.');
            else if (error.code === 'job_started') alarm('The helper already started that job, so it cannot be withdrawn.');
            else if (error.status === 404) alarm('That backup or upload no longer exists. Check the refreshed list.');
            else if (error.status === 400 || error.status === 413) alarm('The request was refused: ' + (error.code || error.message));
            else if (error.unknown) alarm('The action may or may not have run. ' + error.message + ' Check the refreshed list.');
            else alarm('The action failed. ' + (error.code || error.message));
        } finally {
            busy = false;
            await refresh();
        }
    }

    const download = backup => act(async () => {
        const value = await request({}, '/' + encodeURIComponent(backup.id) + '/download-token');
        if (typeof value.token !== 'string' || !/^[0-9a-f]{64}$/.test(value.token)) throw new Error('The server sent an answer this page cannot read.');
        const link = el('a', {href: PATH + '/download/' + value.token, download: value.filename ?? ''});
        document.body.append(link);
        link.click();
        link.remove();
        announce(`Downloading ${value.filename ?? backup.id}. Keep the file somewhere safe; it holds the whole database.`);
    });
    const protect = backup => act(async () => {
        await request({protected: !backup.protected}, '/' + encodeURIComponent(backup.id) + '/protect');
        announce(backup.protected ? `Backup ${backup.id} is no longer protected.` : `Backup ${backup.id} is protected: retention keeps it and it cannot be deleted until unprotected.`);
    });
    const remove = backup => act(async () => {
        const what = backup.readable ? `the backup made ${timeText(backup.created_at)}${backup.label ? ` (${backup.label})` : ''}` : `the unreadable backup ${backup.id}`;
        if (!window.confirm(`Delete ${what}? This removes its files from the server and cannot be undone.`)) {
            announce('Nothing was deleted.');
            return;
        }
        await request({confirm: backup.id}, '/' + encodeURIComponent(backup.id) + '/delete');
        announce(`Backup ${backup.id} was deleted.`);
    });

    const toBase64 = buffer => {
        const bytes = new Uint8Array(buffer);
        let text = '';
        for (let index = 0; index < bytes.length; index += 0x8000) text += String.fromCharCode(...bytes.subarray(index, index + 0x8000));
        return btoa(text);
    };
    uploadForm.elements.file.addEventListener('change', () => render(null));
    uploadForm.addEventListener('submit', event => {
        event.preventDefault();
        const file = uploadForm.elements.file.files?.[0];
        if (!file || !data?.ready) return;
        if (data.upload_max_bytes && file.size > data.upload_max_bytes) {
            alarm(`That file is larger than this server accepts (${sizeText(data.upload_max_bytes)}).`);
            return;
        }
        act(async () => {
            const start = await request({bytes: file.size}, '/uploads');
            const uploadId = start.upload_id;
            const chunk = Number.isSafeInteger(start.chunk_bytes) && start.chunk_bytes > 0 ? start.chunk_bytes : 3 * 1024 * 1024;
            if (typeof uploadId !== 'string' || !/^[0-9a-f]{32}$/.test(uploadId)) throw new Error('The server sent an answer this page cannot read.');
            try {
                for (let offset = 0; offset < file.size; offset += chunk) {
                    announce(`Uploading ${file.name}: ${Math.floor(offset * 100 / file.size)}%…`);
                    const data64 = toBase64(await file.slice(offset, offset + chunk).arrayBuffer());
                    await request({offset, data: data64}, '/uploads/' + uploadId);
                }
                announce(`Checking ${file.name}…`);
                const value = await request({}, '/uploads/' + uploadId + '/finish');
                uploadForm.reset();
                announce(`Backup uploaded and checked: ${value.backup?.id ?? 'new backup'}. It has not been restored.`);
            } catch (error) {
                if (error.code !== 'rejected' && error.status !== 404) {
                    await request({}, '/uploads/' + uploadId + '/cancel').catch(() => {});
                }
                throw error;
            }
        });
    });
    // Maintenance: the report is drawn only after an explicit check, and re-read after each action.
    let report = null;
    async function check() {
        const value = await request({}, '/maintenance/check');
        report = value.report;
        renderReport();
    }
    function renderReport() {
        checkButton.disabled = busy;
        reportBox.replaceChildren();
        if (!report) return;
        const catalogHeavy = report.catalog_bytes > Math.max(report.public_bytes * 2, 50 * 1024 * 1024);
        reportBox.append(el('p', {className: 'control-meta', text:
            `Database ${sizeText(report.database_bytes)} · your data ${sizeText(report.public_bytes)} · system catalogs ${sizeText(report.catalog_bytes)} · checked ${timeText(report.checked_at)}`}));
        if (catalogHeavy) {
            reportBox.append(el('p', {className: 'db-backup-warning', text: 'The system catalogs are much larger than your data. This usually comes from test runs that create and drop schemas in this database. Compacting the system catalogs gives that space back.'}));
        }
        if (report.tables.length === 0) reportBox.append(el('p', {className: 'empty-state', text: 'No table has dead rows waiting for a vacuum.'}));
        else reportBox.append(el('div', {className: 'table-container db-maintenance-table', tabindex: '0', role: 'region', 'aria-label': 'Tables with the most dead rows'},
            el('table', {},
                el('thead', {}, el('tr', {}, ['Table', 'Live rows', 'Dead rows', 'Size', 'Last vacuum'].map(text => el('th', {scope: 'col', text})))),
                el('tbody', {}, report.tables.map(row => el('tr', {},
                    el('th', {scope: 'row', className: 'mono', text: `${row.schema}.${row.table}`}),
                    el('td', {text: row.live_rows.toLocaleString('en-US')}),
                    el('td', {text: row.dead_rows.toLocaleString('en-US')}),
                    el('td', {text: sizeText(row.bytes)}),
                    el('td', {text: row.last_vacuum ? timeText(row.last_vacuum) : 'Never'})))))));
        const droppable = report.schemas.filter(schema => schema.droppable);
        if (droppable.length > 0) {
            const total = droppable.reduce((sum, schema) => sum + schema.bytes, 0);
            reportBox.append(el('p', {className: 'control-meta', text: `${droppable.length} leftover test schema${droppable.length === 1 ? '' : 's'} (${sizeText(total)}) from interrupted test runs: ${droppable.map(schema => schema.name).join(', ')}. They are not chim data and are never in a backup.`}));
        }
        const buttons = el('div', {className: 'btn-row'});
        const button = (text, handler, extra = {}) => {
            const node = el('button', {type: 'button', className: 'btn-base', disabled: busy, ...extra, text});
            node.addEventListener('click', handler);
            buttons.append(node);
        };
        button('Vacuum And Analyze', () => maintain('vacuum_analyze', {}, null));
        button('Compact System Catalogs', () => maintain('compact_catalog', {},
            'Compact the system catalogs? Each catalog table is locked for a moment, so requests from the game may pause briefly. No data is removed.'));
        if (droppable.length > 0) {
            button(`Drop ${droppable.length} Test Schema${droppable.length === 1 ? '' : 's'}`, () => maintain('drop_test_schemas',
                {schemas: droppable.map(schema => schema.name), confirm: 'DROP'},
                `Drop ${droppable.length} leftover test schema${droppable.length === 1 ? '' : 's'}? A test run that is still going would fail. This cannot be undone.`),
            {className: 'btn-base btn-danger'});
        }
        reportBox.append(buttons);
    }
    const maintain = (action, body, question) => act(async () => {
        if (question && !window.confirm(question)) {
            announce('Nothing was changed.');
            return;
        }
        announce('Working… this can take a while on a large database.');
        try {
            const value = await request(body, '/maintenance/' + action);
            const result = value.result ?? {};
            const freed = (result.database_bytes_before ?? 0) - (result.database_bytes_after ?? 0);
            announce(`${result.message ?? 'Done.'} Database ${sizeText(result.database_bytes_before ?? 0)} → ${sizeText(result.database_bytes_after ?? 0)}${freed > 0 ? ` (${sizeText(freed)} freed)` : ''}.`);
        } finally {
            await check().catch(() => {});
        }
    });
    const resetPreview = () => act(async () => {
        const value = await request({include_logs: resetLogs.checked}, '/reset/preview');
        const input = el('input', {type: 'text', id: 'db-confirm-input', name: 'confirm', autocomplete: 'off', spellcheck: 'false'});
        const confirmButton = el('button', {type: 'submit', className: 'btn-base btn-danger', disabled: true, text: 'Reset Game Data'});
        const cancelButton = el('button', {type: 'button', className: 'btn-base', text: 'Cancel'});
        input.addEventListener('input', () => { confirmButton.disabled = input.value !== 'RESET'; });
        const rows = Object.entries(value.tables ?? {});
        const closeButton = el('button', {type: 'button', className: 'chim-dialog-close', 'aria-label': 'Close', text: '×'});
        const dialogForm = el('form', {method: 'dialog'},
            el('div', {className: 'chim-dialog-head'}, el('h2', {id: 'db-restore-title', className: 'chim-keep-case', text: 'Reset game data?'}), closeButton),
            el('p', {text: `This deletes ${Number(value.total ?? 0).toLocaleString('en-US')} rows from ${rows.length} table${rows.length === 1 ? '' : 's'}${value.include_logs ? ', including the request log and queues' : ''}. A verified safety backup is made first and can restore everything.`}),
            rows.length > 0 ? advanced('Rows By Table', el('div', {className: 'table-container db-maintenance-table db-reset-rows', tabindex: '0', role: 'region', 'aria-label': 'Rows to delete'},
                el('table', {}, el('tbody', {}, rows.slice(0, 40).map(([table, count]) => el('tr', {},
                    el('th', {scope: 'row', className: 'mono', text: table}), el('td', {text: count.toLocaleString('en-US')}))))))) : el('p', {className: 'empty-state', text: 'There is no game data to delete.'}),
            el('p', {text: 'Kept:'}),
            el('ul', {}, (value.kept ?? []).map(item => el('li', {text: item}))),
            el('p', {text: 'Stop playing first. CHIM starts fresh the next time a save is loaded.'}),
            typedConfirm('RESET', input),
            el('div', {className: 'btn-row db-dialog-footer chim-dialog-foot'}, cancelButton, confirmButton));
        cancelButton.addEventListener('click', () => restoreDialog.close());
        closeButton.addEventListener('click', () => restoreDialog.close());
        dialogForm.addEventListener('submit', event => {
            event.preventDefault();
            if (input.value !== 'RESET') return;
            restoreDialog.close();
            act(async () => {
                announce('Making the safety backup, then clearing the game data…');
                const result = await request({preview_token: value.preview_token, confirm: 'RESET'}, '/reset');
                announce(result.message ?? 'The game data was cleared.');
                report = null;
            });
        });
        restoreDialog.replaceChildren(dialogForm);
        announce('');
        restoreDialog.showModal();
        input.focus();
    });
    resetButton.addEventListener('click', resetPreview);
    checkButton.addEventListener('click', () => act(async () => {
        announce('Checking the database…');
        await check();
        announce('Database checked.');
    }));
    refreshButton.addEventListener('click', () => { announce(''); refresh(); });
    refresh();
})();
