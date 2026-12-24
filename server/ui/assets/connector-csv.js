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

/** Transfers donor-format connector CSV without reusing foreign key IDs automatically. */
window.ChimConnectorCSV = (() => {
    'use strict';
    // Preserve quoted commas, doubled quotes and embedded newlines from the donor CSV writer.
    function parse(text,legacyEscapes = false,delimiter = ',') {
        const rows = []; let row = [], value = '', quoted = false, closed = false;
        text = text.replace(/^\uFEFF/,'');
        for (let i = 0; i <= text.length; i++) {
            const c = i === text.length ? '\n' : text[i];
            if (quoted) {
                if (i === text.length) throw new Error('CSV has an unclosed quoted value.');
                if (legacyEscapes && c === '\\' && text[i+1] === '"') { value += c + text[++i]; }
                else if (c === '"' && text[i+1] === '"') { value += '"'; i++; }
                else if (c === '"') { quoted = false; closed = true; }
                else value += c;
            } else if (c === delimiter || c === '\n' || c === '\r') {
                row.push(value); value = ''; closed = false;
                if (c !== delimiter) { if (row.some(cell => cell.trim() !== '')) rows.push(row); row = []; if (c === '\r' && text[i+1] === '\n') i++; }
            } else if (closed) { if (!/\s/.test(c)) throw new Error('Unexpected text after a quoted CSV value.'); }
            else if (c === '"') { if (value !== '') throw new Error('Unexpected quote in CSV.'); quoted = true; }
            else value += c;
        }
        return rows;
    }
    // Spreadsheets run a cell that starts like a formula, so exports prefix one apostrophe (also before an
    // existing one, but not before a plain number) and imports remove exactly one from each data cell.
    const formula = /^(?:'|[\t\r\n]|[\s\uFEFF]*[=+@-])/, number = /^-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?$/;
    function cell(value) {
        value = String(value ?? '');
        if (formula.test(value) && !number.test(value)) value = "'" + value;
        return '"' + value.replaceAll('"','""') + '"';
    }
    const unprefix = value => value.startsWith("'") ? value.slice(1) : value;
    function decode(text,schema,legacyEscapes = false) {
        let parsed = false;
        try {
            const rows = parse(text,legacyEscapes); parsed = true;
            if (rows.length !== 2) throw new Error('Each CSV file must contain a header and one connector row.');
            const names = rows[0].map(name => name.trim().toLowerCase());
            if (new Set(names).size !== names.length || names.some(name => !name) || rows[1].length !== names.length) throw new Error('CSV headers or column counts are invalid.');
            const fields = new Map(schema.fields.filter(field => field.writable_on_create && !field.generated && !field.write_only).map(field => [field.name,field]));
            const values = [];
            for (const [index,name] of names.entries()) {
                if (name === 'id') continue;
                const field = fields.get(name);
                if (!field) throw new Error('Unsupported CSV column: ' + name);
                let value = unprefix(rows[1][index]);
                const empty = field.type === 'string' ? value === '' : value.trim() === '';
                if (empty && field.nullable) value = null;
                else if (empty && !field.required_on_create) continue;
                else if (empty) throw new Error('Missing value for ' + name);
                else if (field.type === 'json') { try { value = JSON.parse(value); } catch { throw new Error('Invalid JSON in ' + name); } }
                else if (field.type === 'integer') {
                    const boolean = {true:1,false:0,yes:1,no:0,on:1,off:0,y:1,n:0}[value.trim().toLowerCase()];
                    value = ['enforce_json','json_schema','prefill_json','reasoning_model','turbo'].includes(name) && boolean !== undefined ? boolean : Number(value);
                    if (!Number.isSafeInteger(value)) throw new Error('Invalid integer in ' + name);
                } else if (['decimal','number'].includes(field.type)) {
                    if (!value.trim() || !Number.isFinite(Number(value))) throw new Error('Invalid number in ' + name);
                    if (field.type === 'number') value = Number(value);
                } else if (field.type === 'boolean') {
                    if (!['true','false','1','0'].includes(value.toLowerCase())) throw new Error('Invalid boolean in ' + name);
                    value = ['true','1'].includes(value.toLowerCase());
                }
                values.push([name,value]);
            }
            return Object.fromEntries(values);
        } catch (error) {
            // The donor's default CSV writer also leaves backslash-escaped quotes inside JSON.
            if (legacyEscapes) throw error;
            // When both readings fail, report the standard one's error unless that reading could not parse the file.
            try { return decode(text,schema,true); } catch (legacyError) { throw parsed ? error : legacyError; }
        }
    }
    function encode(item,schema) {
        const fields = ['id',...schema.fields.filter(field => field.writable_on_create && !field.generated && !field.write_only).map(field => field.name)];
        return fields.map(cell).join(',') + '\r\n' + fields.map(name => cell(typeof item[name] === 'object' && item[name] !== null ? JSON.stringify(item[name]) : item[name])).join(',') + '\r\n';
    }
    // Donor editor-row Export: downloads the saved connector (not the draft) as a donor-format CSV.
    function bindExport({api,schema,id,button,status,locked}) {
        if (!button) return;
        button.addEventListener('click',async () => {
            if (locked()) return;
            button.disabled = true;
            try {
                const item = (await api('/' + id)).item;
                const blob = new Blob([encode(item,schema)],{type:'text/csv;charset=utf-8'});
                const href = URL.createObjectURL(blob); const link = document.createElement('a');
                link.href = href; link.download = (item.label || 'Connector') + '.csv'; link.click();
                setTimeout(() => URL.revokeObjectURL(href),1000);
                status.textContent = 'Saved connector exported. Unsaved edits were not included.';
            } catch (error) { status.textContent = error.message; }
            finally { button.disabled = locked(); }
        });
    }
    // Donor sidebar Import: opens the file picker, then a review dialog before any connector is created.
    function bind(root,{api,schema,setup,url,locked,importButton,status}) {
        if (!importButton) return;
        let left = false;
        window.addEventListener('pagehide',() => { left = true; });
        const add = (button,action) => {
            button.addEventListener('click',async () => { if (left || locked()) return; button.disabled = true; try { await action(); } catch (error) { status.textContent = error.message; } finally { button.disabled = false; } });
        };
        add(importButton,() => {
            const input = document.createElement('input'); input.type = 'file'; input.accept = '.csv,text/csv'; input.multiple = true;
            input.addEventListener('change',async () => {
                try {
                    const files = [...input.files]; if (!files.length) return;
                    if (files.length > 20 || files.some(file => file.size > 1048576)) throw new Error('Choose up to 20 files, each no larger than 1 MiB.');
                    const rows = await Promise.all(files.map(async file => {
                        try {
                            let text;
                            try { text = new TextDecoder('utf-8',{fatal:true}).decode(await file.arrayBuffer()); }
                            catch { throw new Error('Use a UTF-8 CSV file.'); }
                            return {file:file.name,data:decode(text,schema),created:null};
                        }
                        catch (error) { throw new Error(file.name + ': ' + error.message); }
                    }));
                    if (left || locked() || !root.isConnected) return;
                    const dialog = document.createElement('dialog'); dialog.className = 'connector-action-dialog connector-import-dialog'; dialog.setAttribute('aria-labelledby','connector-import-title');
                    dialog.innerHTML = '<form><h2 id="connector-import-title">Import connectors</h2><p>Each file creates a new connector. Review its name, driver and local shared key. Saved IDs are not reused. No provider is called.</p><div data-rows></div><p role="status"></p><div class="btn-row"><button type="button" class="btn-cancel">Cancel</button><button type="submit" class="btn-save">Import connectors</button></div></form>';
                    const form = dialog.querySelector('form'); const cancel = form.querySelector('[type=button]'); const apply = form.querySelector('[type=submit]'); const notice = form.querySelector('[role=status]');
                    const field = (parent,title,control) => { const label = document.createElement('label'); label.append(document.createTextNode(title),control); parent.append(label); return control; };
                    for (const row of rows) {
                        const section = document.createElement('section'); const heading = document.createElement('h3'); heading.textContent = row.file; section.append(heading);
                        row.name = field(section,'Name',document.createElement('input')); row.name.value = row.data.label || 'Imported Connector'; row.name.required = true;
                        row.driver = field(section,'Driver',document.createElement('select')); row.driver.required = true; row.driver.add(new Option('Choose supported driver',''));
                        for (const driver of setup.drivers) row.driver.add(new Option(driver,driver)); row.driver.value = setup.drivers.includes(row.data.driver) ? row.data.driver : '';
                        row.key = field(section,'Local shared API key' + (row.data.api_badge_id ? ' (the file names a shared key)' : ''),document.createElement('select')); row.key.required = true;
                        row.key.add(new Option('Choose a local key or no key','')); row.key.add(new Option('No shared key','none'));
                        for (const badge of setup.badges) row.key.add(new Option((badge.label || 'Unnamed shared key') + (badge.configured ? ' · Key stored' : ' · Empty key'),String(badge.id)));
                        row.key.value = row.data.api_badge_id ? '' : 'none';
                        row.status = document.createElement('p'); row.status.setAttribute('role','status'); section.append(row.status); form.querySelector('[data-rows]').append(section);
                    }
                    let pending = false, unknown = false;
                    const beforeUnload = event => { if (pending || unknown) event.preventDefault(); };
                    window.addEventListener('beforeunload',beforeUnload); dialog.addEventListener('close',() => { window.removeEventListener('beforeunload',beforeUnload); dialog.remove(); if (importButton.isConnected) importButton.focus(); },{once:true});
                    const close = () => { if (!pending && (!unknown || window.confirm('Import outcome unknown. Check the connector list before another import. Close?'))) dialog.close(); };
                    cancel.addEventListener('click',close); dialog.addEventListener('cancel',event => { event.preventDefault(); close(); });
                    chimFrameDialog(dialog,{foot:form.querySelector('.btn-row'),cancel});
                    form.addEventListener('submit',async event => {
                        event.preventDefault(); if (pending || unknown || !form.reportValidity()) return;
                        pending = true; form.querySelectorAll('input,select,button').forEach(control => { control.disabled = true; });
                        for (const row of rows) {
                            if (left) { unknown = true; break; }
                            if (row.created) continue;
                            try {
                                const data = {...row.data,label:row.name.value,driver:row.driver.value,api_badge_id:row.key.value === 'none' ? null : Number(row.key.value)};
                                const result = await api('',data,'POST');
                                if (!Number.isSafeInteger(result.item?.id) || result.item.id < 1) throw new Error('Invalid creation response.');
                                row.created = result.item.id; row.status.textContent = 'Imported. ';
                                const link = document.createElement('a'); link.href = url({record:String(row.created)}); link.textContent = 'Open connector'; row.status.append(link);
                            } catch (error) { unknown = !error.status || error.status >= 500; row.status.textContent = unknown ? 'Outcome unknown. Do not retry this import.' : error.message; if (unknown) break; }
                        }
                        pending = false;
                        const count = rows.filter(row => row.created).length;
                        notice.textContent = count + ' of ' + rows.length + ' imported.' + (unknown ? ' Check the saved list before importing again.' : count < rows.length ? ' Failed rows may be corrected and retried.' : '');
                        for (const row of rows) for (const control of [row.name,row.driver,row.key]) control.disabled = Boolean(row.created) || unknown;
                        cancel.disabled = false; form.querySelector('.chim-dialog-close').disabled = false; cancel.textContent = 'Close'; apply.disabled = unknown || count === rows.length; apply.textContent = 'Import Remaining';
                        status.textContent = count + ' of ' + rows.length + ' connectors imported.';
                    });
                    root.append(dialog); dialog.showModal(); cancel.focus();
                } catch (error) { status.textContent = error.message; }
            },{once:true}); input.click();
        });
    }
    return {bind,bindExport,parse,decode,encode,cell,unprefix};
})();
