/**
 * A plugin's settings form, drawn from the server's settings form: the same one the in-game Plugins window draws.
 *
 * Any element with data-chim-settings and data-api-base (the page's api_base, ".../api/v1/plugin/<id>/") becomes the
 * form. It reads GET /api/v1/plugins/<id>/settings?for=web ({plugin, sections, connectors}) and draws its sections,
 * labels, help, ranges, option labels and visible_if rules as the server lays them out. Save sends only the changed
 * settings with PATCH /api/v1/plugins/<id>/settings; a value set back to its default is sent as null, which resets it
 * (and clears a secret). A 400 answer's "fields" are shown under their settings; a 200 answer is the new form.
 * Secrets are write-only: the form shows only Set or Not Set, never the value.
 * Plain script with no chim page code, so Twig pages and a web folder's own pages can both load it.
 * The Server Plugins page mounts the same form in each card with window.ChimPluginSettings.mount(element) when its
 * Settings section first opens; data-chim-settings-inline leaves out the form's own Settings heading there.
 */
(() => {
    'use strict';
    // Standalone plugin pages load only this script. Resolve the shared kit beside it, including on subpath installs.
    const source = document.currentScript.src;
    const styleLink = document.createElement('link');
    styleLink.rel = 'stylesheet';
    styleLink.href = new URL('settings-controls.css', source);
    document.head.append(styleLink);

    const STYLE = '.chim-settings{margin:16px 0;padding:12px;border:1px solid rgba(128,128,128,.4);border-radius:6px}'
        + '.chim-settings h2{margin:0 0 8px;font-size:1.05em}.chim-settings h3{margin:12px 0 6px;font-size:.95em;font-weight:600;color:var(--chim-gold,#ddb574)}'
        + '.chim-settings-section{min-width:0}.chim-settings-row{display:grid;gap:2px;margin:0 0 10px;min-width:0}'
        + '.chim-settings-row label{font-weight:600}.chim-settings-row input[type=checkbox]{justify-self:start;width:auto;flex:none}.chim-settings-row small{opacity:.75}'
        + '.chim-settings input:not([type=checkbox]):not([type=range]),.chim-settings select,.chim-settings textarea{box-sizing:border-box;width:100%;max-width:480px;padding:5px 7px;font:inherit}'
        + '.chim-settings-secret{display:flex;flex-wrap:wrap;align-items:center;gap:8px}.chim-settings-secret input{flex:1 1 12rem}'
        + '.chim-settings-tools{display:flex;flex-wrap:wrap;align-items:center;gap:8px}'
        + '.chim-settings-error{color:#e86a5a}.chim-settings [aria-invalid=true]{outline:1px solid #e86a5a}'
        + '.chim-settings-actions{display:flex;flex-wrap:wrap;align-items:center;gap:10px}.chim-settings-status[data-error]{color:#e86a5a}';

    // A connector setting picks 0 (the Global default) or one of the connectors the answer lists for its kind.
    const choicesOf = (setting, connectors) => {
        if (setting.type === 'enum') return setting.options || [];
        if (!setting.connector_kind) return null;
        const rows = connectors[setting.connector_kind] || [];
        return [{value: 0, label: 'Global Default'}].concat(rows.map(row => ({value: row.id, label: row.label || ('#' + row.id)})));
    };

    // Builds the input of one setting from the form's field: its type, rules and current value.
    const inputFor = (setting, connectors) => {
        let input;
        const choices = choicesOf(setting, connectors);
        if (choices) {
            input = document.createElement('select');
            for (const choice of choices) input.append(new Option(choice.label, String(choice.value), false, String(choice.value) === String(setting.value)));
        } else if (setting.type === 'boolean') {
            input = document.createElement('input');
            input.type = 'checkbox';
            input.checked = setting.value === true;
        } else if (setting.type === 'secret') {
            // A secret is write-only. The server only says whether one is saved, never its value.
            input = document.createElement('input');
            input.type = 'password';
            input.autocomplete = 'new-password';
        } else if (setting.type === 'text') {
            input = document.createElement('textarea');
            input.rows = 3;
            input.value = setting.value ?? '';
        } else {
            input = document.createElement('input');
            const numeric = setting.type === 'integer' || setting.type === 'number';
            input.type = numeric ? 'number' : 'text';
            if (numeric) input.step = setting.step != null ? String(setting.step) : (setting.type === 'number' ? 'any' : '1');
            if (typeof setting.min === 'number') input.min = String(setting.min);
            if (typeof setting.max === 'number') input.max = String(setting.max);
            input.value = setting.value ?? '';
        }
        if (typeof setting.max_length === 'number') input.maxLength = setting.max_length;
        input.name = setting.key;
        return input;
    };

    // Reads an input back as the declared type; undefined when a number field does not hold a number.
    const valueOf = (input, setting) => {
        if (setting.type === 'boolean') return input.checked;
        if (setting.type === 'enum') return (setting.options || []).find(option => String(option.value) === input.value)?.value;
        if (setting.type === 'integer' || setting.type === 'number' || setting.connector_kind) {
            const number = Number(input.value);
            return input.value.trim() === '' || !Number.isFinite(number) ? undefined : number;
        }
        return input.value;
    };

    // "From 1 to 720", "At least 1", "At most 720" or "" for a number setting, with its step when it has one.
    const rangeOf = setting => {
        const {min, max, step} = setting;
        const range = typeof min === 'number' && typeof max === 'number' ? 'From ' + min + ' to ' + max
            : typeof min === 'number' ? 'At least ' + min : typeof max === 'number' ? 'At most ' + max : '';
        const steps = typeof step === 'number' ? 'in steps of ' + step : '';
        return [range, steps].filter(Boolean).join(', ').replace(/^in/, 'In') + (range || steps ? '.' : '');
    };

    // Fills one container with the form, then a Save button that sends only the changed settings.
    const mount = async root => {
        const match = /^(.*)\/plugin\/([^/]+)\/?$/.exec(root.dataset.apiBase || '');
        if (!match) return;
        const pluginId = decodeURIComponent(match[2]);
        const url = match[1] + '/plugins/' + encodeURIComponent(pluginId) + '/settings?for=web';
        const status = document.createElement('span');
        status.className = 'chim-settings-status';
        status.setAttribute('role', 'status');
        root.classList.add('chim-settings');
        root.replaceChildren(status);
        status.textContent = 'Loading settings…';
        const fail = message => {
            status.dataset.error = '';
            status.textContent = message;
        };
        let data;
        try {
            if (!window.ChimSettingControls) await import(new URL('settings-controls.js', source));
            const response = await fetch(url, {headers: {Accept: 'application/json'}});
            data = await response.json();
            if (!response.ok) throw new Error(data?.error || 'The settings could not be read.');
        } catch (error) {
            fail(error.message);
            return;
        }
        const heading = document.createElement('h2');
        heading.textContent = 'Settings';
        const inline = root.hasAttribute('data-chim-settings-inline');
        const form = document.createElement('form');
        form.noValidate = true;
        const save = document.createElement('button');
        save.type = 'submit';
        save.className = 'btn-save';
        save.textContent = 'Save Settings';
        const actions = document.createElement('div');
        actions.className = 'chim-settings-actions';
        actions.append(save, status);
        let fields = {};

        // Shows each row whose visible_if rule holds for the value its controlling setting has in the form now.
        const applyRules = () => {
            for (const field of Object.values(fields)) {
                const rule = field.setting.visible_if;
                const owner = rule && fields[rule.setting];
                if (!owner) continue;
                const value = valueOf(owner.input, owner.setting);
                field.row.hidden = !('in' in rule ? rule.in : [rule.equals]).some(item => item === value);
            }
        };

        // Removes the per-setting error lines, or shows the server's message under each named setting.
        const showErrors = (errors = {}) => {
            let first = null;
            for (const [key, field] of Object.entries(fields)) {
                const message = errors[key];
                field.error.hidden = !message;
                field.error.textContent = message || '';
                if (message) field.input.setAttribute('aria-invalid', 'true');
                else field.input.removeAttribute('aria-invalid');
                if (message && !first) first = field;
            }
            if (first) {
                first.row.hidden = false;
                first.input.focus();
            }
        };

        // Draws the form the server answered: one fieldset per section, one row per setting.
        const render = answer => {
            fields = {};
            const sections = (answer.sections || []).filter(section => section.settings?.length);
            const connectors = answer.connectors || {};
            form.replaceChildren();
            if (!sections.length) {
                status.textContent = 'This plugin has no settings.';
                root.replaceChildren(...(inline ? [] : [heading]), status);
                return;
            }
            for (const section of sections) {
                const group = document.createElement('div');
                group.className = 'chim-settings-section';
                group.setAttribute('role', 'group');
                // A lone section needs no title; with several, each is titled as the in-game window titles it.
                if (sections.length > 1) {
                    const title = document.createElement('h3');
                    title.id = 'chim-settings-' + match[2] + '-section-' + form.childElementCount;
                    title.textContent = section.title;
                    group.setAttribute('aria-labelledby', title.id);
                    group.append(title);
                }
                for (const setting of section.settings) {
                    const row = document.createElement('div');
                    row.className = 'chim-settings-row';
                    const input = inputFor(setting, connectors);
                    // The plugin id keeps ids unique when several plugins' forms share one page.
                    input.id = 'chim-setting-' + match[2] + '-' + setting.key;
                    const label = document.createElement('label');
                    label.htmlFor = input.id;
                    label.textContent = setting.label || setting.key;
                    row.append(label, input);
                    const notes = [setting.description, rangeOf(setting)].filter(Boolean);
                    const help = document.createElement('small');
                    help.id = input.id + '-help';
                    help.textContent = notes.join(' ');
                    help.hidden = !notes.length;
                    const error = document.createElement('small');
                    error.className = 'chim-settings-error';
                    error.id = input.id + '-error';
                    error.hidden = true;
                    input.setAttribute('aria-describedby', help.id + ' ' + error.id);
                    const field = {input, setting, row, error, saved: valueOf(input, setting)};
                    fields[setting.key] = field;
                    if (setting.type === 'secret') {
                        // Typing replaces the saved secret; Clear resets it on Save. Neither ever shows the value.
                        const line = document.createElement('span');
                        line.className = 'chim-settings-secret';
                        input.before(line);
                        const state = document.createElement('span');
                        const clear = document.createElement('button');
                        clear.type = 'button';
                        clear.className = 'btn-linklike';
                        field.clearing = false;
                        const paint = () => {
                            input.placeholder = setting.is_set ? 'Type a new value to replace it' : '';
                            state.textContent = field.clearing ? 'Clears On Save' : setting.is_set ? 'Set' : 'Not Set';
                            clear.textContent = field.clearing ? 'Keep' : 'Clear';
                            clear.hidden = !setting.is_set;
                            clear.setAttribute('aria-label', (field.clearing ? 'Keep ' : 'Clear ') + label.textContent);
                        };
                        clear.addEventListener('click', () => {
                            field.clearing = !field.clearing;
                            if (field.clearing) input.value = '';
                            paint();
                        });
                        input.addEventListener('input', () => {
                            if (input.value !== '' && field.clearing) {
                                field.clearing = false;
                                paint();
                            }
                        });
                        line.append(input, state, clear);
                        paint();
                    } else {
                        ChimSettingControls.enhance(input, {key: setting.key, label: label.textContent, choice: setting.type === 'enum'});
                        // Reset stages the default; Save then sends null, so the default applies again.
                        const reset = ChimSettingControls.reset(input, label.textContent, setting.type === 'boolean' ? setting.default : String(setting.default ?? ''),
                            () => valueOf(input, setting) !== setting.default);
                        reset.textContent = 'Reset To Default';
                        const tools = document.createElement('span');
                        tools.className = 'chim-settings-tools';
                        tools.append(reset);
                        row.append(tools);
                    }
                    row.append(help, error);
                    // Clears a setting's error line once it is edited.
                    input.addEventListener('input', () => {
                        error.hidden = true;
                        input.removeAttribute('aria-invalid');
                    });
                    group.append(row);
                }
                form.append(group);
            }
            applyRules();
            form.append(actions);
            root.replaceChildren(...(inline ? [] : [heading]), form);
        };

        form.addEventListener('change', applyRules);
        form.addEventListener('input', applyRules);
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const changed = {};
            const local = {};
            for (const [key, field] of Object.entries(fields)) {
                const value = valueOf(field.input, field.setting);
                if (field.setting.type === 'secret') {
                    if (value !== '') changed[key] = value;
                    else if (field.clearing) changed[key] = null;
                    continue;
                }
                if (value === undefined) {
                    local[key] = field.setting.connector_kind ? 'Choose a connector.' : 'Must be a number.';
                    continue;
                }
                if (value !== field.saved) changed[key] = value === field.setting.default ? null : value;
            }
            delete status.dataset.error;
            if (Object.keys(local).length) {
                showErrors(local);
                fail('Nothing was saved: check the marked settings.');
                return;
            }
            showErrors();
            if (!Object.keys(changed).length) { status.textContent = 'Nothing changed.'; return; }
            save.disabled = true;
            status.textContent = 'Saving…';
            try {
                const response = await fetch(url, {method: 'PATCH', headers: {'Content-Type': 'application/json', Accept: 'application/json', 'X-Chim-Request': 'plugins'}, body: JSON.stringify(changed)});
                const answer = await response.json().catch(() => null);
                if (!response.ok) {
                    const errors = answer?.fields || {};
                    showErrors(errors);
                    // A refused key the form does not show (such as a setting left out of it) is named in the status line.
                    const unshown = Object.entries(errors).filter(([key]) => !fields[key]).map(([key, message]) => key + ': ' + message);
                    const message = answer?.error === 'invalid_origin' ? 'The server refused the save from this page. Reload the page and try again.'
                        : answer?.error || 'The settings were not saved.';
                    fail([message, ...unshown].join(' '));
                    return;
                }
                // The answer is the form as saved; drawing it again empties typed secrets and shows Set or Not Set.
                render(answer);
                status.textContent = answer.changed?.length ? 'Saved.' : 'Saved. No value changed.';
            } catch (error) {
                fail(error.message);
            } finally {
                save.disabled = false;
            }
        });
        status.textContent = '';
        render(data);
    };

    if (!document.getElementById('chim-settings-style')) {
        const style = document.createElement('style');
        style.id = 'chim-settings-style';
        style.textContent = STYLE;
        document.head.append(style);
    }
    window.ChimPluginSettings = {mount};
    for (const root of document.querySelectorAll('[data-chim-settings]')) mount(root);
})();
