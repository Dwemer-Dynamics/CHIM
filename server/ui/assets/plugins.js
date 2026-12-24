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

/** Manages installed server plugins through their existing lifecycle owner. */
ChimUi.page('plugins', ctx => {
    'use strict';
    const root = ctx.root;
    const list = document.querySelector('#plugin-list');
    const catalogList = document.querySelector('#plugin-catalog');
    const notice = root.querySelector('[data-plugins-notice]');
    const guard = root.querySelector('[data-plugins-guard]');
    const gameNote = root.querySelector('[data-plugins-game]');
    const refreshButton = root.querySelector('[data-plugins-refresh]');
    const scanButton = root.querySelector('[data-plugins-scan]');
    const selected = document.querySelector('.config-navigation [data-entity="plugin"]');
    selected?.classList.add('active');
    selected?.closest('.tab-group')?.classList.add('active');
    selected?.setAttribute('aria-current','page');
    const escape = ctx.escape;
    const STATES = {enabled:'Enabled',disabled:'Disabled',auto_disabled:'Disabled after errors',needs_upgrade:'Stopped: folder changed',invalid:'Invalid',incompatible:'Incompatible',missing:'Folder missing'};
    // busy: a write or a list read is running. unknown: a write may have completed; only a successful Refresh clears it.
    // listOk: the latest list read succeeded, so rows describe the saved state.
    let disposed = false, listSequence = 0, busy = false, unknown = false, listOk = false;
    // Plugins by ID from the last list read, so a re-rendered row still finds its record.
    let plugins = new Map();
    // Problems the game reported about plugin mod folders, by ID, from the same read.
    let problems = new Map();
    // The plugin browser answers from /plugins/catalog by topic (chim or legacy); a topic is missing until it arrives.
    const catalogs = {};
    // Newest GitHub release tag of each installed plugin by lowercase "owner/repo" (/plugins/releases), read once.
    let releases = {};
    const TOPICS = new Set(['chim', 'legacy']);
    // The list this viewer picked last, remembered in this browser only; CHIM by default.
    const TOPIC_KEY = 'chim.serverPlugins.topic';
    let topic = 'chim';
    try { if (TOPICS.has(localStorage.getItem(TOPIC_KEY))) topic = localStorage.getItem(TOPIC_KEY); } catch { /* storage unavailable */ }
    ctx.guard(() => busy);
    // A connection failure arrives from ChimUi.api.send as 'The server could not be reached.' with status 0.
    // Writes send the server's same-page marker (X-Chim-Request: plugins) with a JSON body, as the plugins routes need.
    const api = async (path,method = 'GET',body) => {
        const write = method !== 'GET';
        const reply = await ctx.api.send(ctx.url.root('/plugins' + path),write ? {method,body:body ?? {},purpose:'plugins'} : {method,body});
        if (!reply.readable) throw Object.assign(new Error('The server returned an unreadable response.'),{status:reply.status >= 400 && reply.status < 500 ? reply.status : 0});
        if (!reply.ok) throw Object.assign(new Error(reply.data?.error || 'The plugin operation failed.'),{status:reply.status});
        return reply.data;
    };
    // A readable 4xx is the server's own answer; anything else may have completed on the server.
    const outcomeUnknown = error => !(error.status >= 400 && error.status < 500);
    const buttonFor = (id,kind) => [...list.querySelectorAll('[data-plugin-id]')].find(button => button.dataset.pluginId === id && button.dataset.kind === kind);
    const say = (text,alert = false) => { ctx.status(notice,text,alert ? 'error' : 'status'); };
    const syncControls = () => {
        const locked = busy || unknown || !listOk;
        scanButton.disabled = locked;
        // Refresh stays focusable while it works; clicks are ignored until the read ends.
        refreshButton.setAttribute('aria-disabled',String(busy));
        list.setAttribute('aria-busy',String(busy));
        for (const button of list.querySelectorAll('[data-plugin-id]')) {
            const item = plugins.get(button.dataset.pluginId);
            button.disabled = locked || !item || (button.dataset.kind === 'uninstall' && item.state === 'enabled');
        }
    };

    // A native modal confirmation; Cancel has focus, Escape cancels, and focus returns to the opener.
    const confirmAction = ({title,body,confirm,danger = false,option = null,option2 = null},opener) => new Promise(resolve => {
        const box = document.createElement('dialog');
        box.className = 'plugins-confirm';
        box.setAttribute('aria-labelledby','plugins-confirm-title');
        box.setAttribute('aria-describedby','plugins-confirm-body');
        box.innerHTML = '<h2 id="plugins-confirm-title"></h2><div id="plugins-confirm-body"></div>'
            + (option ? '<label class="plugins-option"><input type="checkbox" data-option> <span></span></label>' : '')
            + (option2 ? '<label class="plugins-option"><input type="checkbox" data-option2 disabled> <span></span></label>' : '')
            + '<div class="plugins-dialog-actions"><button type="button" class="btn-base btn-secondary" data-cancel>Cancel</button><button type="button" class="btn-base" data-confirm></button></div>';
        box.querySelector('h2').textContent = title;
        box.querySelector('h2').classList.toggle('chim-keep-case',title.endsWith('?'));
        box.querySelector('#plugins-confirm-body').innerHTML = body;
        if (option) box.querySelector('.plugins-option span').textContent = option;
        if (option2) {
            // The second option needs the first: it is cleared and disabled while the first is not checked.
            const first = box.querySelector('[data-option]'), second = box.querySelector('[data-option2]');
            second.nextElementSibling.textContent = option2;
            first.addEventListener('change',() => { second.disabled = !first.checked; if (!first.checked) second.checked = false; });
        }
        const yes = box.querySelector('[data-confirm]');
        yes.textContent = confirm;
        yes.classList.add(danger ? 'btn-danger' : 'btn-primary');
        let answer = null;
        box.querySelector('[data-cancel]').addEventListener('click',() => box.close());
        chimFrameDialog(box,{foot:box.querySelector('.plugins-dialog-actions'),cancel:box.querySelector('[data-cancel]')});
        yes.addEventListener('click',() => { answer = {deleteData: Boolean(box.querySelector('[data-option]')?.checked),deleteBackups: Boolean(box.querySelector('[data-option2]')?.checked)}; box.close(); });
        box.addEventListener('close',() => {
            box.remove();
            if (!disposed && opener?.isConnected && !answer) opener.focus();
            resolve(answer);
        },{once:true});
        root.append(box);
        box.showModal();
        box.querySelector('[data-cancel]').focus();
    });

    // Runs one lifecycle write, then re-reads the list before anything else may change; focus returns to the row (or the page notice when the row is gone).
    const lifecycle = async (opener,path,body,success,focusKind) => {
        if (busy || unknown || !listOk) return;
        busy = true; syncControls();
        say('Working…');
        let message, alert = false;
        try {
            message = success(await api(path,'POST',body));
        } catch (error) {
            alert = true;
            if (outcomeUnknown(error)) {
                unknown = true;
                message = 'Outcome unknown: ' + error.message + ' Refresh Plugins to check the saved state. Scan and Uninstall are paused until then.';
            } else message = error.message;
        }
        if (disposed) return;
        const read = await load();
        if (disposed) return;
        busy = false; syncControls();
        if (!read.ok) { alert = true; message += ' The installed list could not be read again: ' + read.error + ' Refresh Plugins before another change.'; }
        else if (alert && !unknown) message += ' The list below shows the saved state.';
        say(message,alert);
        const id = opener.dataset.pluginId;
        const target = (id && (buttonFor(id,focusKind) || buttonFor(id,'toggle'))) || null;
        (target && !target.disabled ? target : notice).focus();
    };

    // Labels of the wire sources (core_plugins.source) and of every state reason the server or the game can give
    // (client/docs/plugins/sync.md, "States and reasons"), as the list shows them.
    const SOURCES = {mod:'Game mod',bundled:'Bundled',manual:'Manual',linked:'Linked',dev:'Dev (linked folder)',studio:'Assistant draft'};
    const REASONS = {user:'Switched off by you',auto_disabled:'Switched off after errors',absent:'Mod not installed',bad_manifest:'Bad manifest',
        migration_failed:'Migration failed',install_failed:'Install failed',needs_newer_server_api:'Needs a newer server',built_for_older_plugin_api:'Built for an older plugin API: update the plugin',
        missing_plugin:'Needs another plugin',conflict:'Conflicts with another plugin',cannot_downgrade:'Cannot go back to an older version',
        unlinked:'Unlinked; waiting for the game mod',bad_layout:'Bad folder layout',too_large:'Too large',missing_game_file:'Needs a game file',
        upload_failed:'Upload failed',wrong_game:'Made for another game',needs_newer_game_api:'Needs a newer CHIM game mod',
        server_too_old:'This server is too old for plugins: update DwemerDistro',upload_needed:'Waiting for Skyrim to send its files'};
    // What a problem the game found means and what to do, in plain words; its own message follows.
    const PROBLEMS = {bad_manifest:'Skyrim could not read this plugin\'s plugin.json. Tell the plugin author.',
        bad_layout:'This plugin\'s mod folder has files Skyrim cannot send to the server. Tell the plugin author.',
        too_large:'This plugin\'s folder is over the size limit (64 MiB, 5,000 files, 16 MiB per file). Tell the plugin author.',
        missing_game_file:'A game file (ESP) it needs is not enabled in your mod manager.',
        upload_failed:'Skyrim could not send this plugin to the server. Restart Skyrim to try again.',
        needs_newer_game_api:'This plugin needs a newer CHIM game mod than the one installed. Update CHIM in your mod manager.'};
    const problemNote = problem => '<small class="plugin-error">' + escape(PROBLEMS[problem.reason] || ('Skyrim reported: ' + (problem.reason || 'a problem') + '.'))
        + (problem.message ? ' ' + escape(problem.message) : '') + '</small>';
    const reasonText = item => item.state_reason ? (REASONS[item.state_reason] || item.state_reason) : '';

    // "owner/repo" in lowercase when a link points at a GitHub repository; the plugin browser and Download links use it.
    const githubRepo = url => {
        const match = /^https:\/\/github\.com\/([A-Za-z0-9_.-]+)\/([A-Za-z0-9_.-]+?)(?:\.git)?\/?(?:[?#].*)?$/i.exec(String(url || '').trim());
        return match ? (match[1] + '/' + match[2]).toLowerCase() : '';
    };
    const downloadLink = (repo,label) => '<a class="btn-base btn-secondary plugin-download" href="https://github.com/' + escape(repo) + '/releases" target="_blank" rel="noopener" aria-label="Download ' + escape(label) + ' from its GitHub releases page (opens a new tab)">Download ↗</a>';
    // Numeric parts of a version or release tag ("v3.1.6" -> [3, 1, 6]); null when it is not plain numbers.
    const versionParts = value => {
        const match = /^[vV]?(\d+(?:\.\d+)*)(?:\+[0-9A-Za-z.-]+)?$/.exec(String(value ?? '').trim());
        return match ? match[1].split('.').map(Number) : null;
    };
    // True only when both are plain numeric versions and latest is higher; a missing part counts as 0.
    const isNewer = (latest,installed) => {
        const a = versionParts(latest), b = versionParts(installed);
        if (!a || !b) return false;
        for (let i = 0; i < Math.max(a.length,b.length); i++) {
            if ((a[i] || 0) !== (b[i] || 0)) return (a[i] || 0) > (b[i] || 0);
        }
        return false;
    };
    // "Latest 3.1.6" (a leading v dropped from a numeric tag; any other tag shown as it is), or '' when unknown.
    const latestText = tag => tag ? 'Latest ' + escape(versionParts(tag) ? String(tag).trim().replace(/^[vV]/,'') : tag) : '';
    const updateBadge = (latest,installed) => isNewer(latest,installed) ? ' <span class="plugin-update">Update available</span>' : '';
    // An installed card's version line: Installed and Latest versions, any non-mod source, and the update badge.
    const installedMeta = item => {
        const latest = releases[githubRepo(item.homepage)] || '';
        return 'Installed ' + escape(item.version || '—') + (latest ? ' · ' + latestText(latest) : '')
            + (item.source && item.source !== 'mod' ? ' · ' + escape(SOURCES[item.source] || item.source) : '') + updateBadge(latest,item.version);
    };
    // The card's picture area: the whole picture, or the plugin's initial when it has none. A picture that fails to
    // load is removed (see the error listener below), which uncovers the initial underneath.
    const picture = (src,name) => '<div class="plugin-picture" aria-hidden="true"><span class="plugin-initial">' + escape(([...String(name || '').trim()][0] || '?').toUpperCase()) + '</span>'
        + (src ? '<img class="plugin-thumb" src="' + escape(src) + '" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">' : '') + '</div>';
    // Status only when the plugin is not simply enabled, plus anything that needs attention.
    const notes = item => {
        let html = '';
        if (item.state !== 'enabled') html += '<span class="plugin-state-label" data-state="' + escape(item.state) + '" data-state-cell>' + escape(STATES[item.state] || item.state) + '</span>';
        if (reasonText(item) && item.state_reason !== 'user') html += '<small>' + escape(reasonText(item)) + '</small>';
        if (item.last_error) html += '<small class="plugin-error">' + escape(item.last_error) + '</small>';
        if (item.backup_failed) html += '<small class="plugin-error">The backup of its tables before its ' + escape(item.backup_failed.version === 'kept' ? 'install' : 'update from ' + item.backup_failed.version) + ' failed; the update went on. ' + escape(item.backup_failed.message || '') + '</small>';
        if (problems.has(item.id)) html += problemNote(problems.get(item.id));
        const failed = Number(item.events?.failed || 0), waiting = Number(item.events?.waiting || 0);
        if (failed || waiting) html += '<small>' + (failed ? escape(failed) + ' failed event' + (failed === 1 ? '' : 's') : '') + (failed && waiting ? ' · ' : '') + (waiting ? escape(waiting) + ' waiting' : '') + '</small>';
        return html ? '<div class="plugin-notes">' + html + '</div>' : '';
    };
    // Opens the plugin's Logs window; it is not a lifecycle write, so syncControls leaves it alone.
    const logsButton = item => '<button type="button" class="plugin-logs-open" data-logs-for="' + escape(item.id) + '" aria-haspopup="dialog">Logs</button>';
    // "What it can do": plain labels built from the manifest lists the API returns. Informational only.
    const abilities = item => {
        const hooks = new Set(Array.isArray(item.hooks) ? item.hooks : []);
        const content = new Set(Array.isArray(item.content) ? item.content : []);
        const has = (...names) => names.some(name => hooks.has(name));
        const shipped = [['lore','lore'],['bios','bios'],['world_rules','world rules']].filter(([kind]) => content.has(kind)).map(([,label]) => label);
        return [
            has('dialogue.request.received','dialogue.context.sections','dialogue.prompt.messages') && 'Changes prompts',
            has('dialogue.response.schema') && 'Adds answer fields',
            has('plugin.turn.requested','dialogue.unprompted.decide') && 'Makes NPCs speak',
            has('tts.text') && 'Changes spoken text',
            (item.provides?.actions?.length || content.has('actions')) && 'Adds actions',
            (item.event_types?.length || item.provides?.context_event_types?.length) && 'Adds game events',
            item.page && 'Adds a page',
            item.provides?.workers?.length && 'Runs background workers',
            item.tables?.length && 'Keeps its own tables',
            shipped.length && 'Ships ' + shipped.join(', ')
        ].filter(Boolean);
    };
    const abilitiesLine = item => {
        const labels = abilities(item);
        return labels.length ? '<div class="plugin-abilities"><span>What it can do:</span> ' + escape(labels.join(' · ')) + '</div>' : '';
    };
    // Plugins whose Settings section is open, so a re-read of the list opens them again.
    const openSettings = new Set();
    // A collapsed Settings section; plugin-settings.js fills it the first time it opens.
    const settingsSection = item => item.settings && Object.keys(item.settings).length
        ? '<details class="plugin-settings" data-settings-for="' + escape(item.id) + '"' + (openSettings.has(item.id) ? ' open' : '') + '><summary>Settings</summary>'
            + '<div data-chim-settings-inline data-api-base="' + escape(ctx.url.root('/plugin/' + encodeURIComponent(item.id) + '/')) + '" aria-label="' + escape(item.name || item.id) + ' settings"></div></details>'
        : '';
    // Mounts the shared settings form once per render of a section, when it is open.
    const mountSettings = section => {
        const form = section.querySelector('[data-chim-settings-inline]');
        if (!section.open || !form || form.dataset.mounted || !window.ChimPluginSettings) return;
        form.dataset.mounted = '1';
        window.ChimPluginSettings.mount(form);
    };
    list.addEventListener('toggle',event => {
        const section = event.target;
        if (!section.matches?.('details[data-settings-for]')) return;
        if (section.open) openSettings.add(section.dataset.settingsFor);
        else openSettings.delete(section.dataset.settingsFor);
        mountSettings(section);
    },true);
    // Donor Plugin Menu and Delete Plugin: Open (the plugin's own page), Download, Enable/Disable and Uninstall, so
    // Disable sits next to Uninstall. Updates come from the game mod sync, so none are offered here.
    const actions = item => {
        const label = escape(item.name || item.id);
        const repo = githubRepo(item.homepage);
        return (item.state === 'enabled' && item.page ? '<a class="btn-base btn-primary" href="' + escape(ctx.url.ui('/configuration',{tab:'serverplugins',plugin:item.id})) + '" aria-label="Open ' + label + '">Open</a>' : '')
            + (repo ? downloadLink(repo,item.name || item.id) : '')
            + (['enabled','disabled','auto_disabled'].includes(item.state) ? '<button type="button" class="btn-base btn-secondary" data-kind="toggle" data-plugin-id="' + escape(item.id) + '" aria-label="' + (item.state === 'enabled' ? 'Disable ' : 'Enable ') + label + '">' + (item.state === 'enabled' ? 'Disable' : 'Enable') + '</button>' : '')
            + '<button type="button" class="btn-base btn-danger" data-kind="uninstall" data-plugin-id="' + escape(item.id) + '" aria-label="Uninstall ' + label + '"' + (item.state === 'enabled' ? ' title="Disable it first"' : '') + '>Uninstall…</button>';
    };
    // One plugin card: its picture area, name, a muted version or repository line, the whole description and
    // notes, then the buttons at the bottom.
    const card = (image,name,meta,description,extra,buttons,metaFor = '') => '<li class="plugin-card">' + picture(image,name) + '<div class="plugin-text"><div class="plugin-name">' + escape(name) + '</div>'
        + (meta ? '<div class="plugin-meta"' + (metaFor ? ' data-meta-for="' + escape(metaFor) + '"' : '') + '>' + meta + '</div>' : '')
        + (description ? '<div class="plugin-description">' + escape(description) + '</div>' : '') + extra + '</div>'
        + '<div class="plugin-actions">' + buttons + '</div></li>';
    const grid = (label,cards) => '<ul class="plugins-grid" aria-label="' + label + '">' + cards + '</ul>';

    // The selected plugin browser list; entries already installed (matched by their manifest homepage) show the
    // installed version. GitHub pictures are only the repository's own social preview (null otherwise).
    const renderCatalog = () => {
        if (!catalogList) return;
        // The selected list's button uses the primary look.
        for (const button of root.querySelectorAll('[data-topic]')) {
            button.setAttribute('aria-pressed',String(button.dataset.topic === topic));
            button.classList.toggle('btn-primary',button.dataset.topic === topic);
            button.classList.toggle('btn-secondary',button.dataset.topic !== topic);
        }
        const catalog = catalogs[topic];
        if (!catalog) {
            catalogList.innerHTML = '<p class="plugin-discovery-status" role="status">Loading the plugin list…</p>';
            return;
        }
        const installed = new Map([...plugins.values()].filter(item => githubRepo(item.homepage)).map(item => [githubRepo(item.homepage),item]));
        const listed = Array.isArray(catalog.plugins) ? catalog.plugins : [];
        if (!listed.length) {
            let empty = 'No plugins are listed on GitHub yet.';
            if (catalog.error) empty = 'The plugin list could not be loaded from GitHub. Try again later.';
            else if (topic === 'chim') empty = 'No CHIM plugins published yet.';
            catalogList.innerHTML = '<p class="plugin-discovery-status">' + empty + '</p>';
            return;
        }
        catalogList.innerHTML = (catalog.error ? '<p class="plugins-lead">GitHub could not be reached; showing the last saved list.</p>' : '')
            + (topic === 'legacy' ? '<p class="plugins-lead">These are plugins for CHIM (Legacy). They do not work with this CHIM.</p>' : '')
            + grid('Plugins on GitHub',listed.map(plugin => {
                const mine = installed.get(String(plugin.repo).toLowerCase());
                const meta = escape(plugin.repo) + (plugin.latest ? ' · ' + latestText(plugin.latest) : '')
                    + (mine ? ' · <span class="plugin-installed">Installed ' + escape(mine.version || '') + '</span>' + updateBadge(plugin.latest,mine.version) : '');
                return card(plugin.image,plugin.name || plugin.repo,meta,plugin.description || '','',downloadLink(plugin.repo,plugin.name || plugin.repo));
            }).join(''));
    };
    // Reads one list once per page view; the server caches each for six hours.
    const loadCatalog = wanted => {
        if (catalogs[wanted]) return;
        ctx.api.send(ctx.url.root('/plugins/catalog?topic=' + wanted)).then(reply => {
            catalogs[wanted] = reply.ok && reply.readable && Array.isArray(reply.data?.plugins) ? reply.data : {plugins:[],error:'unavailable'};
        }).catch(() => {
            catalogs[wanted] = {plugins:[],error:'unavailable'};
        }).finally(() => {
            if (!disposed && wanted === topic) renderCatalog();
        });
    };
    // Reads the installed plugins' newest releases once per page view (the server caches them for six hours), then
    // fills in their version lines without redrawing the cards.
    const loadReleases = () => {
        ctx.api.send(ctx.url.root('/plugins/releases')).then(reply => {
            if (disposed || !reply.ok || !reply.readable || !reply.data?.releases || typeof reply.data.releases !== 'object') return;
            releases = reply.data.releases;
            for (const meta of list.querySelectorAll('[data-meta-for]')) {
                const item = plugins.get(meta.dataset.metaFor);
                if (item) meta.innerHTML = installedMeta(item);
            }
        }).catch(() => { /* versions stay without Latest */ });
    };
    for (const button of root.querySelectorAll('[data-topic]')) button.addEventListener('click',() => {
        if (!TOPICS.has(button.dataset.topic) || button.dataset.topic === topic) return;
        topic = button.dataset.topic;
        try { localStorage.setItem(TOPIC_KEY,topic); } catch { /* storage unavailable */ }
        renderCatalog();
        loadCatalog(topic);
    });
    // A picture that cannot be loaded leaves the plugin's initial in its place.
    for (const container of [list,catalogList]) container?.addEventListener('error',event => { if (event.target.matches?.('img.plugin-thumb')) event.target.remove(); },true);

    // Reads the installed list and says whether it succeeded; earlier reads that answer late are ignored.
    // A failed read clears the rows, so nothing is offered from a stale list.
    async function load() {
        const read = ++listSequence;
        try {
            const data = await api('');
            if (disposed || read !== listSequence) return {ok:false,error:'A newer read replaced this one.'};
            if (!Array.isArray(data?.plugins)) throw new Error('The server returned an unreadable list.');
            listOk = true;
            plugins = new Map(data.plugins.map(item => [item.id,item]));
            problems = new Map((Array.isArray(data.problems) ? data.problems : []).map(problem => [problem.id,problem]));
            // Shown when plugin SQL runs with CHIM's full database rights instead of the limited chim_plugins role.
            guard.hidden = data.database_guard?.guarded !== false;
            guard.querySelector('[data-plugins-guard-text]').textContent = data.database_guard?.message || '';
            guard.querySelector('[data-plugins-guard-sql]').textContent = data.database_guard?.sql || '';
            // The reason and the SQL both sit behind Show Fix; the bar itself keeps one plain sentence.
            guard.querySelector('[data-plugins-guard-fix]').hidden = !data.database_guard?.sql && !data.database_guard?.message;
            // Shown when config/config.inc.php names a game chim cannot serve, so it runs as Skyrim.
            gameNote.hidden = !data.game_problem;
            gameNote.querySelector('[data-plugins-game-text]').textContent = data.game_problem || '';
            // A plugin the game found but could not install gets a card of its own, so its problem is visible.
            const notInstalled = [...problems.values()].filter(problem => !plugins.has(problem.id));
            const cards = data.plugins.map(item => card(item.image ? ctx.url.root('/plugins/' + encodeURIComponent(item.id) + '/image') : '',item.name || item.id,
                    installedMeta(item),item.description || '',abilitiesLine(item) + notes(item) + settingsSection(item) + logsButton(item),actions(item),item.id))
                .concat(notInstalled.map(problem => card('',problem.id,'Not installed' + (problem.version ? ' · ' + escape(problem.version) : ''),'',
                    '<div class="plugin-notes">' + problemNote(problem) + '</div>','')));
            list.innerHTML = cards.length ? grid('Installed server plugins',cards.join(''))
                :'<p class="plugin-discovery-status">No plugins are installed yet. Launch Skyrim with a plugin\'s mod enabled and it installs automatically.</p>';
            for (const section of list.querySelectorAll('details[data-settings-for][open]')) mountSettings(section);
            renderCatalog();
            syncControls();
            return {ok:true};
        } catch (error) {
            if (disposed || read !== listSequence) return {ok:false,error:error.message};
            listOk = false;
            plugins = new Map();
            problems = new Map();
            // The list container is already a polite live region; an alert role here would announce twice.
            const message = document.createElement('p');
            message.className = 'plugin-discovery-status';
            message.textContent = error.message + ' Use Refresh Plugins to retry.';
            list.replaceChildren(message);
            renderCatalog();
            syncControls();
            return {ok:false,error:error.message};
        }
    }

    // A plugin's recent server log lines (GET /plugins/{id}/logs) in a modal: its failure record, a level filter,
    // Refresh and Copy. Times show in this browser's time zone.
    const LOG_LEVELS = {'':'All levels','error':'Errors','error,warn':'Errors and warnings','error,warn,info':'Hide debug'};
    const when = value => {
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? String(value || '') : date.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'}) + ' ' + date.toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit',second:'2-digit'});
    };
    const showLogs = (item,opener) => {
        const box = document.createElement('dialog');
        box.className = 'plugins-logs';
        box.setAttribute('aria-labelledby','plugins-logs-title');
        box.innerHTML = '<div class="plugin-logs-head chim-dialog-head"><h2 id="plugins-logs-title"></h2><button type="button" class="chim-dialog-close" aria-label="Close" data-close>×</button></div>'
            + '<div class="plugin-logs-record" data-record></div>'
            + '<div class="plugin-logs-bar"><label>Level <select data-level>' + Object.entries(LOG_LEVELS).map(([value,label]) => '<option value="' + value + '">' + label + '</option>').join('') + '</select></label>'
            + '<button type="button" class="btn-base btn-secondary" data-reload>Refresh</button><button type="button" class="btn-base btn-secondary" data-copy disabled>Copy</button>'
            + '<span class="plugin-logs-status" role="status" data-status></span></div>'
            + '<ol class="plugin-logs-list" data-lines aria-label="Log lines, newest first"></ol>'
            + '<p class="plugin-logs-foot">Lines about this plugin in the newest part of the server logs (up to 512 KiB of each), with secrets removed. '
            + '<a href="' + escape(ctx.url.ui('/',{section:'control',tab:'srvlogs'})) + '">Server Logs</a> has the full history.</p>';
        box.querySelector('h2').textContent = (item.name || item.id) + ' logs';
        const level = box.querySelector('[data-level]'), lines = box.querySelector('[data-lines]'), status = box.querySelector('[data-status]');
        const copy = box.querySelector('[data-copy]'), reload = box.querySelector('[data-reload]'), record = box.querySelector('[data-record]');
        let rows = [], sequence = 0;
        // Reads the lines again; an older read that answers late is ignored.
        const read = async () => {
            const mine = ++sequence;
            reload.setAttribute('aria-disabled','true');
            status.textContent = 'Reading the logs…';
            try {
                const data = await api('/' + encodeURIComponent(item.id) + '/logs' + (level.value ? '?severity=' + level.value : ''));
                if (mine !== sequence || !box.isConnected) return;
                const plugin = data.plugin || {}, failures = Number(plugin.failure_count || 0);
                record.innerHTML = '<span>' + (failures ? escape(failures) + ' failure' + (failures === 1 ? '' : 's') + ' counted since ' + escape(when(plugin.failures_since)) + '.' : 'No failures counted.') + '</span>'
                    + (plugin.switched_off_at ? '<span class="plugin-error">Switched off after errors at ' + escape(when(plugin.switched_off_at)) + '.</span>' : '')
                    + (plugin.last_error ? '<span class="plugin-error">Last error' + (plugin.last_error_at ? ' (' + escape(when(plugin.last_error_at)) + ')' : '') + ': ' + escape(plugin.last_error) + '</span>' : '');
                rows = Array.isArray(data.items) ? data.items : [];
                lines.innerHTML = rows.length ? rows.map(row => '<li class="plugin-log-row" data-level="' + escape(row.severity) + '"><span class="plugin-log-time">' + escape(when(row.timestamp)) + '</span>'
                    + '<span class="plugin-log-level">' + escape(String(row.severity || '').charAt(0).toUpperCase() + String(row.severity || '').slice(1)) + '</span><span class="plugin-log-text">'
                    + (row.log === 'worker-supervisor' ? '<span class="plugin-log-tag">worker</span> ' : '') + escape(row.message) + '</span></li>').join('')
                    : '<li class="plugin-logs-empty">No lines about this plugin' + (level.value ? ' at this level' : '') + ' in the newest part of the logs.</li>';
                const missing = Array.isArray(data.unreadable) && data.unreadable.length
                    ? ' Not readable: ' + data.unreadable.map(id => id === 'application' ? 'application log' : 'worker log').join(', ') + '.' : '';
                status.textContent = rows.length + ' line' + (rows.length === 1 ? '' : 's') + '.' + missing;
                copy.disabled = !rows.length;
            } catch (error) {
                if (mine !== sequence || !box.isConnected) return;
                status.textContent = 'The logs could not be read: ' + error.message;
            } finally {
                if (mine === sequence) reload.removeAttribute('aria-disabled');
            }
        };
        level.addEventListener('change',read);
        reload.addEventListener('click',() => { if (!reload.hasAttribute('aria-disabled')) read(); });
        copy.addEventListener('click',async () => {
            const text = rows.map(row => row.timestamp + ' ' + row.severity.toUpperCase() + ' [' + row.component + '] ' + row.message).join('\n');
            try { await navigator.clipboard.writeText(text); status.textContent = rows.length + ' line' + (rows.length === 1 ? '' : 's') + ' copied.'; }
            catch { status.textContent = 'The browser blocked copying. Select the lines and copy them by hand.'; }
        });
        box.querySelector('[data-close]').addEventListener('click',() => box.close());
        box.addEventListener('close',() => { box.remove(); if (!disposed && opener?.isConnected) opener.focus(); },{once:true});
        root.append(box);
        box.showModal();
        level.focus();
        read();
    };
    list.addEventListener('click',event => {
        const button = event.target.closest('button[data-logs-for]');
        const item = button && plugins.get(button.dataset.logsFor);
        if (item) showLogs(item,button);
    });

    list.addEventListener('click',async event => {
        const button = event.target.closest('button[data-plugin-id]');
        if (!button || button.disabled) return;
        const item = plugins.get(button.dataset.pluginId);
        if (!item) return;
        const name = '<strong>' + escape(item.name || item.id) + '</strong>';
        if (button.dataset.kind === 'toggle') {
            const enabling = item.state !== 'enabled';
            lifecycle(button,'/' + encodeURIComponent(item.id) + (enabling ? '/enable' : '/disable'),undefined,() => (item.name || item.id) + (enabling ? ' enabled.' : ' disabled.'),'toggle');
            return;
        }
        if (button.dataset.kind === 'uninstall') {
            // A game mod plugin (or a dev link of one) installs again from its mod on the next launch, switched on.
            const fromMod = item.source === 'mod' || item.source === 'dev';
            const comesBack = fromMod
                ? '<p>Uninstall ' + name + ' (' + escape(item.id) + '). While its mod is installed, it comes back on the next Skyrim launch, switched on. To keep it off, leave it disabled instead, or remove its mod in your mod manager first.</p>'
                : '<p>Uninstall ' + name + ' (' + escape(item.id) + '). It is removed from the installed list. Its folder stays on the server, so a later scan installs it again, disabled and with default settings.</p>';
            const answer = await confirmAction({title:'Uninstall ' + (item.name || item.id),
                body:comesBack + '<p>Its saved settings are removed with it. Its stored data, tables, queued events and NPC data, including the copies in save points, are kept unless you choose to delete them below. Deleted data cannot be recovered from this page. The backups of its tables made before its updates stay in the backup folder unless you delete them too.</p>',
                confirm:'Uninstall Plugin',danger:true,option:'Also delete its stored data, tables, queued events and NPC data, including save points',
                option2:'Also delete the backups of its tables'},button);
            if (answer) lifecycle(button,'/' + encodeURIComponent(item.id) + '/uninstall',{delete_data:answer.deleteData,delete_backups:answer.deleteBackups},result => (item.name || result.uninstalled) + ' uninstalled. ' + 'Its settings were removed; ' + (result.data_deleted ? 'its stored data was deleted' : 'its stored data was kept') + (result.backups_deleted ? ' with its backups.' : '.'),'toggle');
        }
    });

    // Only a successful read clears an unknown write outcome; a failed one keeps writes paused and says why.
    const refresh = async (initial = false) => {
        busy = true; syncControls();
        if (!initial) say('Reading the installed list…');
        const read = await load();
        if (disposed) return;
        busy = false;
        if (read.ok) { unknown = false; if (!initial) say('Installed list refreshed.'); }
        else say('Refresh failed: ' + read.error + (unknown ? ' The last change still has an unknown outcome.' : '') + ' Scan and Uninstall stay paused until the list is read.',true);
        syncControls();
    };
    refreshButton.addEventListener('click',() => { if (!busy) refresh(); });

    scanButton.addEventListener('click',async () => {
        if (busy || unknown || !listOk) return;
        const answer = await confirmAction({title:'Scan Server Folder',
            body:'<p>Read the plugins folder on this server and update the installed list. Nothing is downloaded. Plugins from Skyrim mods do not need this: they install when you launch Skyrim.</p><ul>'
                + '<li>A new folder is installed disabled; its install steps and database migrations run now.</li>'
                + '<li>A changed folder version, a removed folder, or an invalid or incompatible folder stops an enabled plugin and is shown in its Status.</li>'
                + '<li>A plugin whose folder problem is gone returns disabled. Others keep their state.</li></ul>',
            confirm:'Scan folder'},scanButton);
        if (!answer || busy || unknown || !listOk) return;
        busy = true; syncControls(); say('Scanning the plugins folder…');
        let message, alert = false;
        try {
            const outcomes = Object.entries((await api('/scan','POST')).scanned || {});
            message = outcomes.length ? 'Scan finished. ' + outcomes.map(([id,outcome]) => id + ': ' + outcome).join('; ') + '.' : 'Scan finished. The plugins folder is empty.';
        } catch (error) {
            // A scan writes folder by folder, so any failure may follow some completed changes.
            alert = true; unknown = true;
            message = 'Scan outcome unknown: ' + error.message + ' Some folders may already be processed. Refresh Plugins to check the installed list.';
        }
        if (disposed) return;
        const read = await load();
        if (disposed) return;
        busy = false; syncControls();
        if (!read.ok) { alert = true; message += ' The installed list could not be read again: ' + read.error + ' Refresh Plugins before another change.'; }
        say(message,alert);
        (scanButton.disabled ? refreshButton : scanButton).focus();
    });

    // Open: ?plugin=<id> shows that plugin's own page inside this page, under the CHIM menu. The page keeps its own
    // look in a same-origin frame that grows with its content; All Plugins returns to the list. chim_embed=1 tells the
    // "shell" frame not to draw chim's menus a second time inside the frame.
    const embedded = new URLSearchParams(location.search).get('plugin');
    const showPlugin = item => {
        const view = document.createElement('section');
        view.className = 'plugin-embed';
        view.innerHTML = '<div class="plugins-toolbar"><a class="btn-base btn-secondary" href="' + escape(ctx.url.ui('/configuration',{tab:'serverplugins'})) + '">← All Plugins</a>'
            + '<span class="plugins-toolbar-note"><strong>' + escape(item.name || item.id) + '</strong> ' + escape(item.version || '') + '</span></div>'
            + '<iframe class="plugin-embed-frame" title="' + escape(item.name || item.id) + '" src="' + escape(ctx.url.ui('/' + item.page.path,{chim_embed:'1'})) + '"></iframe>';
        const frame = view.querySelector('iframe');
        // Shrinks the frame first, so a page sized in vh units measures its content instead of the frame it already got.
        const fit = () => { try { frame.style.height = '0'; frame.style.height = frame.contentDocument.documentElement.scrollHeight + 'px'; } catch { /* a page on another origin keeps the default height */ } };
        frame.addEventListener('load',() => {
            fit();
            try { new ResizeObserver(fit).observe(frame.contentDocument.body); } catch { /* see fit() */ }
        });
        for (const part of root.querySelectorAll('[data-plugins-actions], [data-plugins-installed], [data-plugins-browser]')) part.hidden = true;
        root.append(view);
    };
    if (embedded) {
        refresh(true).then(() => {
            const item = plugins.get(embedded);
            if (item?.state === 'enabled' && item?.page) showPlugin(item);
            else say((item?.name || embedded) + ' has no page to open while it is ' + (item ? (STATES[item.state] || item.state).toLowerCase() : 'not installed') + '.',true);
        });
    } else {
        refresh(true).then(loadReleases);
        // The browser is read-only and independent of the installed list; a failure is one short line.
        renderCatalog();
        loadCatalog(topic);
    }
    return () => { disposed = true; };
}, {root: '.plugins-page'});