/** Encodes portable authored biographies, previews donor CSV without guessing actor identity, and binds the donor Batch Upload controls. */
window.ChimBiographyTransfer = (() => {
    'use strict';
    const FORMAT = 'chim-npc-biography-templates-1', MAX_BYTES = 4194304, MAX_ROWS = 2000;
    const COLUMNS = ['npc_name','core','oghma_knowledge_tags','npc_static_bio','personality','appearance','sentiments','occupation','speechstyle','goals','voiceid','gender','race','refid'];
    // Headerless files use the legacy layout. Keep the old slot so later fields stay aligned.
    const LEGACY_COLUMNS = [...COLUMNS.slice(0,8),'skills',...COLUMNS.slice(8),'tts_filter_preset'];
    const CSV_WARNING = 'CSV leaves out some fields, such as which NPC a biography is set for, whether it is enabled, voice filters and goal status. Use JSON for a full backup.';
    const goalId = () => 'goal-' + [...crypto.getRandomValues(new Uint8Array(16))].map(byte=>byte.toString(16).padStart(2,'0')).join('');
    const size = text => new TextEncoder().encode(text).length;
    const bound = text => { if (size(text) > MAX_BYTES) throw new Error('Transfer exceeds 4 MiB.'); return text; };
    const checkRows = items => { if (!Array.isArray(items) || items.length > MAX_ROWS) throw new Error('Transfer supports at most 2000 biographies.'); };

    // Match the donor's encodings, but expose the detected choice in the preview.
    function decodeBytes(buffer) {
        const bytes = new Uint8Array(buffer);
        if (bytes.length > MAX_BYTES) throw new Error('Choose a file no larger than 4 MiB.');
        let encoding = 'utf-8';
        if (bytes[0] === 255 && bytes[1] === 254) encoding = 'utf-16le';
        else if (bytes[0] === 254 && bytes[1] === 255) encoding = 'utf-16be';
        else {
            let even = 0, odd = 0;
            for (let i=0;i<Math.min(bytes.length,128);i++) if (bytes[i] === 0) { if (i%2) odd++; else even++; }
            if (odd > 8 && even === 0) encoding = 'utf-16le';
            else if (even > 8 && odd === 0) encoding = 'utf-16be';
        }
        let text;
        try { text = new TextDecoder(encoding,{fatal:true}).decode(bytes); }
        catch {
            if (encoding !== 'utf-8') throw new Error('The UTF-16 file is invalid.');
            encoding = 'windows-1252'; text = new TextDecoder(encoding).decode(bytes);
        }
        if (text.includes('\0')) throw new Error('Transfer text contains NUL characters.');
        return {text:bound(text.replace(/^\uFEFF/,'')),encoding};
    }
    function decodeNative(text) {
        const value = JSON.parse(bound(text));
        if (!value || value.format !== FORMAT || Object.keys(value).some(key=>!['format','items'].includes(key))) throw new Error('Not a native CHIM biography transfer.');
        checkRows(value.items);
        if (!value.items.length) throw new Error('This transfer has no biographies.');
        for (const item of value.items) {
            if (!item || Array.isArray(item) || typeof item !== 'object' || Object.keys(item).some(key=>!['name','target','fields','enabled'].includes(key))) throw new Error('Native biographies must contain documents, without local IDs or revisions.');
            if (typeof item.name !== 'string' || typeof item.enabled !== 'boolean' || !item.fields || typeof item.fields !== 'object'
                || (Array.isArray(item.fields) && item.fields.length) || (item.target !== null && (!item.target || typeof item.target !== 'object' || Array.isArray(item.target)))) throw new Error('Native biographies need name, target, fields and boolean enabled state.');
            delete item.fields.skills;
        }
        return {kind:'native',items:structuredClone(value.items),warnings:[]};
    }
    function decodeCsv(text) {
        bound(text);
        const candidates = [];
        for (const delimiter of [',',';','\t']) {
            for (const legacy of [false,true]) {
                try {
                    const rows = window.ChimConnectorCSV.parse(text,legacy,delimiter);
                    if (rows.length && rows[0].length >= 2 && rows[0].length <= 16) { candidates.push({rows,delimiter,legacy}); break; }
                } catch { /* Another delimiter or the donor's legacy quote convention may fit. */ }
            }
        }
        candidates.sort((a,b)=>b.rows[0].length-a.rows[0].length);
        if (!candidates.length) throw new Error('CSV needs at least a name and core description, with valid quoting.');
        const {rows,delimiter,legacy} = candidates[0];
        const header = rows[0].some(value=>value.trim().toLowerCase() === 'npc_name');
        let names;
        if (header) {
            names = rows.shift().map(name=>name.trim().toLowerCase());
            if (new Set(names).size !== names.length || names.some(name=>![...LEGACY_COLUMNS,'relationships'].includes(name))) throw new Error('CSV has an unknown or repeated column.');
        }
        rows.forEach((row,index)=>{ rows[index] = row.map(window.ChimConnectorCSV.unprefix); });
        // Without a header, column 7 is CHIM sentiment seed JSON when any row starts it with '{', else donor relationships text.
        if (!header) names = rows.some(row=>(row[6] ?? '').trim().startsWith('{')) ? LEGACY_COLUMNS
            : LEGACY_COLUMNS.map(column=>column === 'sentiments' ? 'relationships' : column);
        checkRows(rows);
        if (!rows.length) throw new Error('CSV has no biography rows.');
        const seen = new Set();
        const items = rows.map((row,index)=>{
            if ((header && row.length !== names.length) || row.length < 2 || row.length > names.length) throw new Error('CSV row ' + (index+1) + ' has an invalid column count.');
            const source = Object.fromEntries(row.map((value,i)=>[names[i],value]));
            const name = source.npc_name;
            if (!name || name !== name.trim() || seen.has(name.toLowerCase())) throw new Error('CSV needs distinct nonblank names without surrounding whitespace.');
            seen.add(name.toLowerCase());
            const fields = {};
            for (const [key,value] of Object.entries(source)) if (key !== 'npc_name' && key !== 'relationships' && key !== 'skills') fields[key] = value === '' ? null : value;
            if (fields.goals !== null && fields.goals !== undefined) {
                // A line that does not start a new '* ' bullet continues the goal before it, so goal line breaks survive.
                let texts;
                if (fields.goals.startsWith('* ')) texts = fields.goals.split(/\r?\n(?=\* )/).map(line=>line.slice(2));
                else if (!/[\r\n]/.test(fields.goals)) texts = [fields.goals];
                else throw new Error('Goals in CSV row ' + (index+1) + ' need one plain goal or explicit * bullets. Use native JSON to preserve structured goals.');
                fields.goals = texts.map(text=>({id:goalId(),text,status:'active'}));
            }
            return {name,target:null,fields,enabled:false};
        });
        return {kind:'csv',items,warnings:[CSV_WARNING,'CSV imports are unbound and disabled. Reference metadata never substitutes for a reviewed identity.'],delimiter,legacy};
    }
    function encodeNative(items) {
        checkRows(items);
        return bound(JSON.stringify({format:FORMAT,items}));
    }
    function encodeCsv(items) {
        checkRows(items);
        const cell = window.ChimConnectorCSV.cell;
        const rows = items.map(item=>COLUMNS.map(column=>{
            if (column === 'npc_name') return item.name;
            const value = item.fields?.[column];
            if (column === 'goals' && Array.isArray(value)) return value.map(goal=>'* ' + goal.text).join('\n');
            return value;
        }).map(cell).join(','));
        return {text:bound(COLUMNS.map(cell).join(',') + '\r\n' + rows.join('\r\n') + '\r\n'),warning:CSV_WARNING};
    }
    // Restore keyboard focus only when the finished step disabled or removed the focused control.
    const refocus = (...targets) => {
        const current = document.activeElement;
        // A just-opened dialog holds focus itself; that is not a control the user chose, so it can be moved.
        if (current && current !== document.body && current.tagName !== 'DIALOG' && current.isConnected && !current.disabled && !current.closest('[hidden]')) return;
        targets.find(target=>target?.isConnected && !target.disabled && !target.closest('[hidden]'))?.focus();
    };
    // The donor's modal-backdrop/modal-container markup, opened as a native modal dialog so Escape, the backdrop and
    // nested dialogs keep keyboard focus inside the topmost one and return it to the control that opened it.
    let modalSequence = 0;
    function modal({title,mount,opener,fallback=()=>null,canClose=()=>true,onClose=()=>{},wide=false}) {
        const id = 'bio-modal-' + (++modalSequence);
        const dialog = document.createElement('dialog');
        dialog.className = 'modal-backdrop bio-modal' + (wide ? ' bio-modal-wide' : '');
        dialog.setAttribute('aria-labelledby',id + '-title');
        dialog.innerHTML = '<div class="modal-container"><div class="modal-header chim-dialog-head"><h2 class="modal-title" id="' + id + '-title"></h2><button type="button" class="chim-dialog-close" aria-label="Close" data-dialog-close>&times;</button></div><div class="modal-body"><div data-modal-content></div><div class="modal-footer chim-dialog-foot"></div></div></div>';
        const heading = dialog.querySelector('.modal-title'); heading.textContent = title;
        let finished = false;
        const finish = () => {
            if (finished) return; finished = true;
            onClose(); dialog.remove();
            refocus(opener,fallback());
        };
        const close = (force=false) => {
            if (finished) return true;
            if (!force && !canClose()) return false;
            if (dialog.open) dialog.close();
            finish(); return true;
        };
        dialog.addEventListener('cancel',event=>{ event.preventDefault(); close(); });
        dialog.querySelector('[data-dialog-close]').addEventListener('click',()=>close());
        // The donor closed a modal on a click outside its container.
        dialog.addEventListener('click',event=>{ if (event.target === dialog) close(); });
        // A browser-forced close must still detach the dialog, or reopen it while its work cannot be left.
        dialog.addEventListener('close',()=>{ if (finished) return; if (canClose()) finish(); else dialog.showModal(); });
        mount.append(dialog); dialog.showModal();
        return {dialog,heading,content:dialog.querySelector('[data-modal-content]'),footer:dialog.querySelector('.modal-footer'),close,isFinished:()=>finished};
    }
    const button = (label,className,attributes={}) => {
        const element = document.createElement('button'); element.type = 'button'; element.className = className; element.textContent = label;
        for (const [key,value] of Object.entries(attributes)) element.setAttribute(key,value);
        return element;
    };

    // Keep preview state separate from write state; only one reviewed batch can be committed.
    function bind(root,{api,locked,setDirty,setPending,setUncertain,appendReadOnly,targetText,onChanged=()=>{},onClosed=()=>{}}) {
        const notice = root.querySelector('[data-bio-transfer-status]');
        const file = root.querySelector('[data-bio-file]');
        const controls = new Map([...root.querySelectorAll('[data-bio-transfer]')].map(element=>[element.dataset.bioTransfer,element]));
        let active = null, left = false;
        window.addEventListener('pagehide',event=>{ if (!event.persisted) { left = true; active?.dialog.remove(); } });
        const refresh = () => { for (const control of controls.values()) control.disabled = left || !!active || locked(); };
        const download = (text,name,type) => {
            const href = URL.createObjectURL(new Blob([text],{type})); const link = document.createElement('a');
            link.href = href; link.download = name; link.click(); setTimeout(()=>URL.revokeObjectURL(href),1000);
        };
        const makeDialog = (title,opener,canClose=()=>true,onClose=()=>{}) => {
            const opened = modal({title,mount:root,opener,canClose,wide:true,onClose:()=>{ onClose(); if (active === opened) active = null; if (!left) { refresh(); onClosed(); } }});
            active = opened; refresh();
            const cancel = button('Cancel','btn-cancel',{'data-close':''}); cancel.addEventListener('click',()=>opened.close());
            opened.footer.prepend(cancel);
            return {dialog:opened.dialog,body:opened.content,footer:opened.footer,cancel,close:()=>opened.close()};
        };
        const add = (name,action) => {
            const control = controls.get(name); if (!control) return;
            control.addEventListener('click',async()=>{
                if (locked() || active) return; control.disabled = true;
                try { notice.textContent = ''; await action(control); } catch (error) { notice.textContent = error.message; }
                finally { if (!left) { refresh(); if (!active) refocus(control); } }
            });
        };
        const openExport = async (opener,csv) => {
            setPending(true);
            let saved;
            try { saved = await api('/biography-template/export'); } finally { setPending(false); }
            if (left) return;
            if (saved.format !== FORMAT) throw new Error('Unknown native export format.');
            const transfer = csv ? encodeCsv(saved.items) : {text:encodeNative(saved.items)};
            const {body,footer,cancel} = makeDialog(csv ? 'Export Biographies (CSV)' : 'Export Biographies (JSON)',opener);
            const description = document.createElement('p'); description.textContent = saved.items.length ? saved.items.length + ' Custom and Manual biographies. Search and filters do not limit this export.' : 'There are no Custom or Manual biographies to export.'; body.append(description);
            const info = document.createElement('p');
            info.textContent = csv ? transfer.warning : 'JSON keeps everything: which NPC each biography is set for, whether it is enabled, the exact text and goals. Importing it creates new biographies.';
            body.append(info);
            const save = button(csv ? 'Download CSV' : 'Download JSON','btn-secondary');
            save.addEventListener('click',()=>{ download(transfer.text,csv ? 'CHIM-biographies.csv' : 'CHIM-biographies.json',csv ? 'text/csv;charset=utf-8' : 'application/json'); save.disabled = true; cancel.textContent = 'Close'; refocus(cancel); });
            save.disabled = !saved.items.length;
            footer.append(save); refocus(save,cancel);
        };
        const openImport = (decoded,encoding,opener) => {
            let inFlight = false, unknown = false, applied = false, preview = null, page = 0;
            const drafts = structuredClone(decoded.items);
            setDirty(true);
            const {body,footer,cancel,close} = makeDialog('Review Biography Upload',opener,()=>!inFlight,()=>setDirty(false));
            body.innerHTML = '<p data-summary></p><div data-warnings></div><label class="bio-check chim-keep-case" data-enabled><input type="checkbox"> Keep enabled registration rules from the native file</label><p>Review every name and binding. This creates new biographies only; existing names or enabled target conflicts refuse the whole batch. No existing NPC is edited.</p><div class="button-group bio-pager"><button type="button" class="action-button" data-previous>Previous preview page</button><button type="button" class="action-button" data-next>Next preview page</button><span data-page></span></div><div data-rows class="bio-review-rows"></div><p role="status" class="bio-status"></p>';
            footer.insertAdjacentHTML('beforeend','<button type="button" class="action-button" data-preview>Validate preview</button><button type="button" class="action-button" data-edit>Edit preview</button><button type="button" class="btn-save" data-apply>Import reviewed biographies</button>');
            body.querySelector('[data-summary]').textContent = drafts.length + ' biographies · ' + decoded.kind + ' · decoded as ' + encoding;
            for (const warning of decoded.warnings) { const p = document.createElement('p'); p.textContent = warning; body.querySelector('[data-warnings]').append(p); }
            const keep = body.querySelector('[data-enabled] input'); body.querySelector('[data-enabled]').hidden = decoded.kind !== 'native';
            const status = body.querySelector('[role=status]');
            const [previous,next] = ['previous','next'].map(name=>body.querySelector('[data-' + name + ']'));
            const [validate,edit,apply] = ['preview','edit','apply'].map(name=>footer.querySelector('[data-' + name + ']'));
            const controlState = () => {
                cancel.disabled = inFlight;
                validate.disabled = inFlight || unknown || applied || !!preview;
                edit.disabled = inFlight || unknown || applied || !preview;
                apply.disabled = inFlight || unknown || applied || !preview;
                keep.disabled = inFlight || unknown || applied || !!preview;
                previous.disabled = inFlight || page === 0;
                next.disabled = inFlight || (page+1)*50 >= drafts.length;
                for (const input of body.querySelectorAll('[data-name]')) input.disabled = inFlight || unknown || applied || !!preview;
            };
            const documents = () => drafts.map(item=>({...structuredClone(item),enabled:decoded.kind === 'native' && keep.checked && item.enabled}));
            const renderRows = () => {
                const rows = body.querySelector('[data-rows]'); rows.replaceChildren();
                const items = preview?.items ?? drafts;
                body.querySelector('[data-page]').textContent = 'Page ' + (page+1) + ' / ' + Math.ceil(items.length/50);
                for (let index=page*50;index<Math.min(items.length,(page+1)*50);index++) {
                    const item = items[index]; const section = document.createElement('section'); section.className = 'bio-review-row';
                    const label = document.createElement('label'); label.append(document.createTextNode('Biography name'));
                    const input = document.createElement('input'); input.type = 'text'; input.dataset.name = String(index); input.value = item.name; input.maxLength = 128; label.append(input);
                    input.addEventListener('input',()=>{ drafts[index].name = input.value; });
                    const enabled = preview ? item.enabled : decoded.kind === 'native' && keep.checked && item.enabled;
                    const identity = document.createElement('p'); identity.textContent = targetText(item.target) + ' · ' + (enabled ? 'Enabled on import' : 'Disabled on import');
                    const details = document.createElement('details'); const summary = document.createElement('summary'); summary.textContent = 'Review biography text and goals'; details.append(summary);
                    details.addEventListener('toggle',()=>{ if (details.open && details.children.length === 1) { const values = document.createElement('div'); appendReadOnly(values,item.fields); details.append(values); } });
                    section.append(label,identity,details); rows.append(section);
                }
                controlState();
            };
            keep.addEventListener('change',renderRows);
            previous.addEventListener('click',()=>{ if (!inFlight && page) { page--; renderRows(); refocus(next); } });
            next.addEventListener('click',()=>{ if (!inFlight && (page+1)*50<drafts.length) { page++; renderRows(); refocus(previous); } });
            edit.addEventListener('click',()=>{ preview = null; status.textContent = 'Review edits and validate again.'; renderRows(); refocus(validate); });
            validate.addEventListener('click',async()=>{
                if (inFlight || unknown || applied) return;
                inFlight = true; setPending(true); controlState(); status.textContent = 'Validating the complete batch…';
                try {
                    const items = documents(); bound(JSON.stringify({items}));
                    const result = await api('/biography-template/import/preview','POST',{items});
                    if (left) return;
                    if (!Array.isArray(result.items) || result.items.length !== drafts.length || !/^[0-9a-f]{64}$/.test(result.preview_digest)) throw new Error('The server returned an incomplete preview.');
                    preview = result; status.textContent = 'Validated ' + result.items.length + ' biographies. Review the normalized values, then import. This preview reserves no names or targets.';
                } catch (error) { status.textContent = error.message; }
                finally { inFlight = false; setPending(false); if (!left) { renderRows(); refocus(apply,validate,cancel); } }
            });
            apply.addEventListener('click',async()=>{
                if (inFlight || unknown || applied || !preview) return;
                const payload = {items:preview.items,preview_digest:preview.preview_digest};
                try { bound(JSON.stringify(payload)); } catch (error) { status.textContent = error.message; return; }
                inFlight = true; setPending(true); controlState(); status.textContent = 'Importing the reviewed batch…';
                try {
                    const result = await api('/biography-template/import','POST',payload);
                    if (left) return;
                    if (!Array.isArray(result.items) || result.items.length !== preview.items.length) throw new Error('The import answer is incomplete.');
                    applied = true; setDirty(false); onChanged('Imported ' + result.items.length + ' biographies (listed as Custom).'); status.textContent = 'Imported ' + result.items.length + ' biographies. ';
                    const link = document.createElement('a'); link.textContent = 'Show Custom biographies'; link.href = root.dataset.uiBase + '/configuration?tab=npcbio&source=custom'; link.addEventListener('click',()=>close()); status.append(link);
                    cancel.textContent = 'Close';
                } catch (error) {
                    if (!error.status || error.status >= 500) {
                        unknown = true; setUncertain(true); status.textContent = 'Import outcome unknown. Inspect saved biographies before retrying. Automatic retries are blocked.'; notice.textContent = status.textContent;
                    } else status.textContent = error.message + ' No batch rows were created. Edit and validate again.';
                } finally { inFlight = false; setPending(false); if (!left) { controlState(); refocus(status.querySelector('a'),edit,cancel); } }
            });
            renderRows(); refocus(validate);
        };
        // Bulk actions review the entire saved store, independent of the list's filters or page.
        const openBulk = async (opener,operation) => {
            let inFlight = false, unknown = false, applied = false, preview = null, page = 0;
            const restore = operation === 'restore';
            setDirty(true);
            const {body,footer,cancel,close} = makeDialog(restore ? 'Restore All Deleted Biographies' : 'Delete All Custom & Manual Biographies',opener,()=>!inFlight,()=>setDirty(false));
            body.innerHTML = '<p data-scope></p><p data-summary></p><div class="button-group bio-pager"><button type="button" class="action-button" data-previous>Previous</button><button type="button" class="action-button" data-next>Next</button><span data-page></span></div><ul data-rows class="bio-review-list"></ul><label class="bio-check chim-keep-case"><input type="checkbox" data-confirm> I reviewed this complete set and its saved enabled states.</label><p role="status" class="bio-status"></p>';
            footer.insertAdjacentHTML('beforeend','<button type="button" class="action-button" data-refresh>Check Again</button><button type="button" class="' + (restore ? 'action-button' : 'btn-danger') + '" data-apply></button>');
            body.querySelector('[data-scope]').textContent = restore
                ? 'Restores every deleted Custom and Manual biography. If one clashes with a current biography, nothing is restored.'
                : 'Moves every Custom and Manual biography to Recently Deleted, where Restore can bring them back. New NPCs stop using them.';
            const status = body.querySelector('[role=status]'), confirm = body.querySelector('[data-confirm]'), apply = footer.querySelector('[data-apply]');
            const [previous,next] = ['previous','next'].map(name=>body.querySelector('[data-' + name + ']'));
            const refreshReview = footer.querySelector('[data-refresh]');
            apply.textContent = restore ? 'Restore Biographies' : 'Move To Deleted';
            const controlState = () => {
                cancel.disabled = inFlight;
                apply.disabled = inFlight || unknown || applied || !preview?.items.length || !confirm.checked;
                confirm.disabled = inFlight || unknown || applied || !preview?.items.length;
                refreshReview.disabled = inFlight || unknown || applied;
                previous.disabled = inFlight || !preview || page === 0;
                next.disabled = inFlight || !preview || (page+1)*50 >= preview.items.length;
            };
            const render = () => {
                const rows = body.querySelector('[data-rows]'); rows.replaceChildren();
                const items = preview?.items ?? [];
                // An empty set says so once, in the status line, so the count line stays blank.
                body.querySelector('[data-summary]').textContent = items.length ? items.length + ' biographies · ' + items.filter(item=>item.enabled).length + ' saved as enabled. Current search and page filters do not limit this action.' : '';
                body.querySelector('[data-page]').textContent = 'Page ' + (page+1) + ' / ' + Math.max(1,Math.ceil(items.length/50));
                // Paging shows only past one page, and the review tick only once there is something to review.
                body.querySelector('.bio-pager').hidden = items.length <= 50;
                confirm.closest('label').hidden = !items.length;
                for (const item of items.slice(page*50,(page+1)*50)) {
                    const row = document.createElement('li'), link = document.createElement('a');
                    link.href = root.dataset.uiBase + '/configuration?' + new URLSearchParams({tab:'npcbio',view:restore ? 'deleted' : 'custom',id:item.id});
                    link.target = '_blank'; link.rel = 'noopener'; link.textContent = item.name + ' (opens in a new tab)';
                    row.append(link,document.createTextNode(' · revision ' + item.revision + ' · ' + (item.enabled ? 'Saved enabled' : 'Saved disabled'))); rows.append(row);
                }
                controlState();
            };
            const review = async () => {
                if (inFlight || unknown || applied) return;
                preview = null; page = 0; confirm.checked = false; inFlight = true; setPending(true); render(); status.textContent = 'Reading the complete review set…';
                try {
                    const result = await api('/biography-template/bulk/preview','POST',{operation});
                    if (left) return;
                    if (result.operation !== operation || !Array.isArray(result.items) || !/^[0-9a-f]{64}$/.test(result.preview_digest)) throw new Error('The server returned an invalid bulk review.');
                    preview = result; status.textContent = result.items.length ? 'Review the complete set before applying. Any change to this set requires a new preview.' : (restore ? 'There are no deleted biographies to restore.' : 'There are no Custom or Manual biographies to delete.');
                } catch (error) { status.textContent = error.message; }
                finally { inFlight = false; setPending(false); if (!left) { render(); refocus(confirm,refreshReview,cancel); } }
            };
            confirm.addEventListener('change',controlState);
            previous.addEventListener('click',()=>{ if (!inFlight && page) { page--; render(); refocus(next); } });
            next.addEventListener('click',()=>{ if (!inFlight && preview && (page+1)*50 < preview.items.length) { page++; render(); refocus(previous); } });
            refreshReview.addEventListener('click',review);
            apply.addEventListener('click',async()=>{
                if (inFlight || unknown || applied || !preview?.items.length || !confirm.checked) return;
                inFlight = true; setPending(true); controlState(); status.textContent = 'Applying the reviewed batch…';
                try {
                    const result = await api('/biography-template/bulk','POST',{operation,preview_digest:preview.preview_digest});
                    if (left) return;
                    if (result.operation !== operation || result.changed !== preview.items.length) throw new Error('The bulk answer is incomplete.');
                    applied = true; setDirty(false); status.textContent = result.changed + (restore ? ' biographies restored. ' : ' biographies moved to Deleted. ');
                    onChanged(status.textContent.trim());
                    const link = document.createElement('a'); link.textContent = 'Open updated list'; link.href = root.dataset.uiBase + '/configuration?tab=npcbio&view=' + (restore ? 'custom' : 'deleted'); link.addEventListener('click',()=>close()); status.append(link);
                    cancel.textContent = 'Close';
                } catch (error) {
                    if (!error.status || error.status >= 500) {
                        unknown = true; setUncertain(true); status.textContent = 'Bulk outcome unknown. Inspect saved biographies before retrying. Automatic retries are blocked.'; notice.textContent = status.textContent;
                    } else { preview = null; confirm.checked = false; status.textContent = error.message + ' Refresh the review before retrying.'; }
                } finally { inFlight = false; setPending(false); if (!left) { controlState(); refocus(status.querySelector('a'),refreshReview,cancel); } }
            });
            await review();
        };
        // Upload reads the file chosen in the donor's file field, then opens the review; nothing is written before Import.
        add('import',async()=>{
            if (!file.files?.length) { notice.textContent = 'Choose a .csv or .json file to upload first.'; file.focus(); return; }
            const chosen = file.files[0]; if (chosen.size > MAX_BYTES) throw new Error('Choose a file no larger than 4 MiB.');
            const read = decodeBytes(await chosen.arrayBuffer());
            const native = /\.json$/i.test(chosen.name) || (!/\.(csv|tsv)$/i.test(chosen.name) && read.text.trimStart().startsWith('{'));
            const decoded = native ? decodeNative(read.text) : decodeCsv(read.text);
            if (!left && !locked() && !active) openImport(decoded,read.encoding,controls.get('import'));
        });
        add('example',()=>download(example(),'CHIM-biography-example.csv','text/csv;charset=utf-8'));
        add('export-csv',opener=>openExport(opener,true));
        add('export-json',opener=>openExport(opener,false));
        add('delete',opener=>openBulk(opener,'delete'));
        add('restore',opener=>openBulk(opener,'restore'));
        refresh();
        return {refresh};
    }
    const example = () => encodeCsv([{name:'Example NPC',fields:{core:'A traveler.',goals:[{text:'Find a safe inn'}]}}]).text;
    return {FORMAT,MAX_BYTES,MAX_ROWS,goalId,decodeBytes,decodeNative,decodeCsv,encodeNative,encodeCsv,example,modal,refocus,bind};
})();
