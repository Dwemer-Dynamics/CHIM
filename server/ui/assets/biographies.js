/**
 * NPC Biographies after HerikaServer 47eaae92 ui/npc_upload.php: the donor table (Name, Summary Bio, Extended Profiles,
 * Voice Overrides, Oghma Tags, Actions) and its Edit, Add New Entry, Extended Profiles and Oghma Knowledge dialogs,
 * bound to the biography domain API. Bundled rows are read-only and Edit copies them; authored templates keep their
 * revision checks, binding-gated enable and recoverable delete; uncertain writes block every further write.
 */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.biographies-page');
    // The pilot shell has no legacy #entity redirect, so keep the old hash links reaching the generic editor.
    const legacyEntity = location.hash.match(/^#entity\/([^/?#]+)/);
    if (legacyEntity) {
        try { location.replace(root.dataset.uiBase + '/entity/' + encodeURIComponent(decodeURIComponent(legacyEntity[1])) + location.hash); return; }
        catch { /* An invalid link falls through to the page. */ }
    }
    const transfer = window.ChimBiographyTransfer;
    const {modal,refocus} = transfer;
    const content = root.querySelector('#biography-content');
    const tableTitle = root.querySelector('#bio-table-title');
    const params = new URLSearchParams(location.search);
    // One library list (stock biographies and saved templates together, filtered by Source) and the Recently deleted store.
    // Older links named the stores: view=bundled is the Stock source, view=custom every source.
    const view = params.get('view') === 'deleted' ? 'deleted' : 'library';
    const sources = window.ChimLibrarySource;
    const source = sources.read(params.get('source')) || (params.get('view') === 'bundled' ? 'stock' : '');
    // Oghma's Sort Order: name ascending unless the address asks for descending.
    const order = params.get('order') === 'desc' ? 'desc' : 'asc';
    const PAGE = 50;
    const fields = ['core','npc_static_bio','appearance','personality','sentiments','occupation','skills','speechstyle','voiceid','oghma_knowledge_tags','gender','race','refid'];
    // Editor labels and help text, in plain words. Only the summary is required; everything else is optional.
    const formFields = {
        oghma_knowledge_tags:['Oghma Tags','What this NPC knows from the Oghma, as knowledge classes separated by commas, for example <code>nord, whiterun, scholar</code>.','input'],
        core:['Summary','One or two sentences: who they are and what they do. Required.','textarea',3],
        npc_static_bio:['Background','Where they come from and what shaped them.','textarea',4],
        appearance:['Appearance','How they look: build, face, clothing, anything distinctive.','textarea',3],
        personality:['Personality','Their traits, habits and temper.','textarea',3],
        sentiments:['Sentiments','Starting feelings toward other NPCs, as <code>chim-sentiment-seed-1</code> JSON. Stored with the NPC; in each save they start its feelings toward those NPCs. Learning between NPCs comes later.','textarea',3],
        occupation:['Occupation','Their job or role.','textarea',2],
        skills:['Skills','What they are good at. Added to their background as expertise.','textarea',2],
        speechstyle:['Speech style','How they talk: vocabulary, accent, mannerisms.','textarea',2],
        voiceid:['Voice','The voice to use, for example <code>femalenord</code>. Leave blank for the default.','input'],
        gender:['Gender','For your reference only.','input'],
        race:['Race','For your reference only.','input'],
        refid:['RefID','For your reference only.','input'],
    };
    // Donor Extended Profiles dialog order and headings.
    const profileFields = [['npc_static_bio','Static'],['personality','Personality'],['appearance','Appearance'],['sentiments','Sentiments'],['occupation','Occupation & Role'],['skills','Skills & Abilities'],['speechstyle','Speech Style'],['goals','Goals & Aspirations']];
    const voiceFields = [['voiceid','VoiceID'],['gender','Gender'],['race','Race'],['refid','RefID'],['tts_filter_preset','Voice Filter']];
    const escape = value => String(value ?? '').replace(/[&<>"']/g,c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    // Values left undefined or empty are dropped, so a link only names the filters in use.
    const url = values => root.dataset.uiBase + '/configuration?' + new URLSearchParams(Object.entries({tab:'npcbio',...values}).filter(([,value]) => value !== undefined && value !== ''));
    const listState = store => {
        const state = store === 'deleted' ? {view:store,order} : {order,...(source ? {source} : {})};
        for (const key of ['q','prefix','offset']) if (params.get(key)) state[key] = params.get(key);
        return state;
    };
    // The address names the open record, so a dialog can be linked to and reopened after reload.
    const locate = detail => { try { history.replaceState(history.state,'',url({...listState(view),...detail})); } catch { /* Address only. */ } };
    let dirty = false, pending = false, uncertain = false, disposed = false, stale = false, open = 0, schema = null, transferControls = null;
    const rows = new Map(), bundledDetails = new Map();
    const api = async (path,method='GET',body,signal) => {
        const response = await fetch(root.dataset.apiBase + path,{method,signal,cache:'no-store',headers:{Accept:'application/json',...(body === undefined ? {} : {'Content-Type':'application/json'})},...(body === undefined ? {} : {body:JSON.stringify(body)})});
        let data;
        try { data = await response.json(); } catch { throw Object.assign(new Error('The server returned an unreadable answer.'),{status:response.ok ? 0 : response.status}); }
        if (!response.ok) throw Object.assign(new Error(data.error || 'Biography request failed.'),{status:response.status});
        return data;
    };
    window.addEventListener('beforeunload',event => { if (dirty || pending || uncertain) event.preventDefault(); });
    window.addEventListener('pagehide',event => { if (!event.persisted) { disposed = true; root.querySelectorAll('dialog.bio-modal').forEach(dialog=>dialog.remove()); } });
    const toastBox = root.querySelector('#toast');
    let toastTimer = 0;
    const toast = message => {
        toastBox.querySelector('.message').textContent = message; toastBox.classList.add('show');
        clearTimeout(toastTimer); toastTimer = setTimeout(()=>toastBox.classList.remove('show'),5000);
    };
    const locked = () => dirty || pending || uncertain || open > 0;
    const syncControls = () => {
        root.querySelector('[data-bio-add]').disabled = disposed || uncertain;
        transferControls?.refresh();
    };
    const targetText = target => {
        if (!target) return 'Unbound';
        let text = `${target.kind}: ${target.plugin} / ${target.formid}`;
        if (target.kind === 'actor') text += ' · base ' + target.base_plugin + ' / ' + target.base_formid;
        return text;
    };
    const goalsText = goals => Array.isArray(goals) ? goals.map(goal=>goal.text + (goal.status && goal.status !== 'active' ? ' (' + goal.status + ')' : '')).join('\n') : (goals ?? '');
    const hasText = value => (Array.isArray(value) ? value.length > 0 : String(value ?? '').trim() !== '');
    const tagList = value => String(value ?? '').split(',').map(tag=>tag.trim()).filter(Boolean);
    // Track open dialogs so the page's own controls and transfers stay idle beneath them.
    const opened = options => {
        open++; syncControls();
        const dialog = modal({mount:root,fallback:()=>tableTitle,...options,onClose:()=>{ open--; options.onClose?.(); if (!disposed) { syncControls(); afterDialogs(); } }});
        return dialog;
    };
    // Reload the table once the last dialog closes after a write, then return focus to the same row action.
    const afterDialogs = () => {
        if (open || !stale || disposed) return;
        stale = false;
        // Read the focus after the closing dialog has returned it to its opener.
        Promise.resolve().then(()=>{
            const focused = document.activeElement?.dataset?.focus;
            return renderList().then(()=>{ if (focused) (content.querySelector(`[data-focus="${CSS.escape(focused)}"]`) ?? tableTitle).focus(); });
        }).catch(showLoadError);
    };
    const changed = message => { stale = true; if (message) toast(message); };

    // Present stored biography values as literal text in bundled, recovery and import review views.
    const appendReadOnly = (parent,values) => {
        const labels = {core:'Core',...Object.fromEntries(profileFields),voiceid:'Voice ID',oghma_knowledge_tags:'Oghma Tags',gender:'Gender',race:'Race',refid:'RefID',tts_filter_preset:'Voice Filter'};
        for (const field of ['core',...profileFields.map(([key])=>key),'oghma_knowledge_tags','voiceid','tts_filter_preset','gender','race','refid']) {
            const section = document.createElement('div'); section.className = 'profile-field';
            const title = document.createElement('h4'); title.textContent = labels[field];
            const text = document.createElement('div'); text.className = 'bio-profile-text';
            if (hasText(values[field])) text.textContent = field === 'goals' ? goalsText(values[field]) : values[field];
            else { text.textContent = 'Not specified'; text.classList.add('bio-empty'); }
            section.append(title,text); parent.append(section);
        }
    };

    // Formatted read-only Extended Profile for bundled, authored and deleted records: Summary Bio and tags first, then
    // grouped character fields, goals, sentiment seeds, non-empty voice metadata and a folded matching note.
    // Every stored value reaches the page as text nodes only.
    const element = (tag,className,text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const profileLabels = {...Object.fromEntries(profileFields),npc_static_bio:'Background'};
    const profileGroups = [['Character',['npc_static_bio','personality','appearance','speechstyle']],['Role',['occupation','skills']],['Goals & Aspirations',['goals']],['Sentiments',['sentiments']]];
    const goalStatus = {active:'Active',completed:'Completed',abandoned:'Abandoned'};
    // Lines that all start with a bullet read as a list; anything else stays the stored text.
    const bulletLines = value => {
        const lines = String(value).split(/\r?\n/).filter(line=>line.trim());
        return lines.length && lines.every(line=>/^\s*[*•-]\s+/.test(line)) ? lines.map(line=>line.replace(/^\s*[*•-]\s+/,'')) : null;
    };
    const textBlock = value => {
        const items = bulletLines(value);
        if (!items) return element('div','bio-profile-text',String(value));
        const list = element('ul','bio-profile-list');
        for (const item of items) list.append(element('li','',item));
        return list;
    };
    const goalsBlock = value => {
        if (!Array.isArray(value)) return textBlock(value);
        const list = element('ul','bio-profile-list bio-goal-list');
        for (const goal of value) {
            const status = String(goal?.status || 'active');
            const item = element('li','bio-goal-' + status.replace(/[^a-z]/gi,'').toLowerCase());
            item.append(element('span','',String(goal?.text ?? '')),' ',element('span','bio-chip bio-chip-' + status.replace(/[^a-z]/gi,'').toLowerCase(),goalStatus[status] ?? status));
            list.append(item);
        }
        return list;
    };
    // A chim-sentiment-seed-1 document (NpcProfileValues::validateSentimentSeed()): its targets, or null for other text.
    const seedTargets = value => {
        let data = value;
        if (typeof data === 'string') { try { data = JSON.parse(data); } catch { return null; } }
        if (!data || data.format !== 'chim-sentiment-seed-1' || !data.targets || typeof data.targets !== 'object' || Array.isArray(data.targets)) return null;
        return Object.entries(data.targets).filter(([,target])=>target && typeof target === 'object' && !Array.isArray(target));
    };
    // One row per target: name, relation, its three strongest feelings and evidence labels, then the note.
    const sentimentsBlock = targets => {
        const list = element('ul','bio-relations');
        const text = value => typeof value === 'string' ? value.trim() : '';
        for (const [name,target] of targets) {
            const item = element('li','bio-relation');
            const head = element('div','bio-relation-head');
            head.append(element('strong','bio-relation-name',name));
            if (text(target.relation)) head.append(element('span','bio-chip',text(target.relation)));
            for (const record of Array.isArray(target.evidence) ? target.evidence : []) if (text(record?.type)) head.append(element('span','bio-chip bio-chip-muted',text(record.type)));
            const feelings = Object.entries(target.vector ?? {}).filter(([,score])=>Number.isInteger(score) && score > 0).sort((a,b)=>b[1]-a[1]).slice(0,3);
            if (feelings.length) head.append(element('span','bio-aff',feelings.map(([feeling,score])=>feeling + ' ' + score).join(' · ')));
            item.append(head);
            if (text(target.note)) item.append(element('p','bio-relation-note',text(target.note)));
            const extra = [['best','Best'],['worst','Worst']].filter(([key])=>text(target[key]));
            if (extra.length) {
                const details = element('dl','bio-relation-extra');
                for (const [key,label] of extra) details.append(element('dt','',label),element('dd','',text(target[key])));
                item.append(details);
            }
            list.append(item);
        }
        return list;
    };
    const fieldBlock = (field,value) => {
        if (field === 'goals') return goalsBlock(value);
        if (field === 'sentiments') { const targets = seedTargets(value); if (targets) return sentimentsBlock(targets); }
        return textBlock(value);
    };
    // A field is genuinely empty when it has no text, no goals or a seed without targets.
    const filled = (field,value) => hasText(value) && !(field === 'sentiments' && seedTargets(value)?.length === 0);
    const renderProfile = (values,{matching=null}={}) => {
        const profile = element('div','bio-profile');
        const lead = element('section','bio-profile-group bio-profile-lead');
        lead.append(element('h3','','Summary'));
        lead.append(hasText(values.core) ? element('div','bio-profile-text',String(values.core)) : element('div','bio-profile-text bio-empty','No summary.'));
        const tags = element('section','bio-profile-group');
        tags.append(element('h3','','Oghma tags'));
        const tagBox = element('div','bio-profile-tags'); tagBox.append(tagsCell(values.oghma_knowledge_tags ?? null)); tags.append(tagBox);
        profile.append(lead,tags);
        const missing = [];
        for (const [group,keys] of profileGroups) {
            const present = keys.filter(key=>filled(key,values[key]));
            missing.push(...keys.filter(key=>!present.includes(key)).map(key=>profileLabels[key]));
            if (!present.length) continue;
            const section = element('section','bio-profile-group');
            section.append(element('h3','',group));
            if (group === 'Sentiments') section.append(element('small','bio-profile-hint','Starting feelings toward other NPCs, with each target\'s strongest feelings. Stored with the NPC; in each save they start its feelings toward those NPCs. Learning between NPCs comes later.'));
            for (const key of present) {
                const field = element('div','profile-field');
                if (keys.length > 1) field.append(element('h4','',profileLabels[key]));
                field.append(fieldBlock(key,values[key]));
                section.append(field);
            }
            profile.append(section);
        }
        if (missing.length) profile.append(element('p','bio-profile-missing','Not specified: ' + missing.join(', ') + '.'));
        const voice = voiceFields.filter(([field])=>hasText(values[field]));
        if (voice.length) {
            const section = element('section','bio-profile-group');
            section.append(element('h3','','Voice & Identity'));
            const list = element('dl','bio-meta-list');
            for (const [field,label] of voice) list.append(element('dt','',label),element('dd','',String(values[field])));
            section.append(list); profile.append(section);
        }
        if (matching) {
            const fold = element('details','bio-matching');
            fold.append(element('summary','','Automatic matching'));
            for (const line of matching) fold.append(element('p','bio-callout',line));
            profile.append(fold);
        }
        return profile;
    };

    // Donor Oghma Knowledge dialog over the native tag-access preview; it never changes the biography or its draft.
    const openOghma = (name,getTags,opener) => {
        let closed = false, loading = false, sequence = 0, controller = null, tags = null, offset = 0, total = 0, filters = {q:'',category:''};
        const dialog = opened({title:'Oghma knowledge: ' + name,opener,wide:true,onClose:()=>{ closed = true; sequence++; controller?.abort(); }});
        dialog.content.innerHTML = '<p role="status" class="bio-status" data-loading>Loading Oghma knowledge...</p><div class="oghma-filters"><form class="bio-oghma-form" data-filters><div class="bio-oghma-search"><label for="oghma-search-' + dialog.dialog.getAttribute('aria-labelledby') + '">Search Topics &amp; Descriptions:</label><input type="text" id="oghma-search-' + dialog.dialog.getAttribute('aria-labelledby') + '" name="q" maxlength="128" placeholder="Search knowledge articles..."></div><div class="bio-oghma-category"><label for="oghma-category-' + dialog.dialog.getAttribute('aria-labelledby') + '">Category:</label><select id="oghma-category-' + dialog.dialog.getAttribute('aria-labelledby') + '" name="category"><option value="">All Categories</option></select></div><div class="bio-oghma-buttons"><button type="submit" class="action-button bio-oghma-apply">Apply Filters</button><button type="button" class="btn-base" data-clear>Clear</button></div></form><p class="bio-oghma-tags" data-effective></p><details><summary>Tags used for this preview</summary><pre data-tags></pre></details></div><div class="oghma-table-container"><table><caption class="visually-hidden">Accessible Oghma knowledge</caption><thead><tr><th scope="col">Topic</th><th scope="col">Knowledge Level</th><th scope="col">Description</th></tr></thead><tbody data-rows></tbody></table></div><div class="bio-oghma-empty" data-empty hidden></div><div class="button-group bio-pager"><button type="button" class="action-button" data-previous>Previous</button><span data-page></span><button type="button" class="action-button" data-next>Next</button></div><p class="bio-note">Preview of what the tags allow. Actual dialogue also depends on Oghma settings, the conversation and prompt limits.</p>';
        const close = document.createElement('button'); close.type = 'button'; close.className = 'btn-cancel'; close.textContent = 'Close';
        close.addEventListener('click',()=>dialog.close()); dialog.footer.append(close);
        const form = dialog.content.querySelector('form'), status = dialog.content.querySelector('[data-loading]');
        const [previous,next,clear] = ['previous','next','clear'].map(key=>dialog.content.querySelector('[data-' + key + ']'));
        const empty = dialog.content.querySelector('[data-empty]'), body = dialog.content.querySelector('[data-rows]');
        const controls = () => {
            for (const control of form.elements) control.disabled = loading;
            previous.disabled = loading || offset === 0;
            next.disabled = loading || offset+25 >= total;
        };
        const load = async (start,focusAfter) => {
            const token = ++sequence; controller?.abort(); controller = new AbortController(); loading = true; controls();
            status.textContent = 'Loading Oghma knowledge...';
            try {
                const result = await api('/oghma-access-preview','POST',{knowledge_tags:tags,...filters,limit:25,offset:start},controller.signal);
                if (closed || disposed || token !== sequence) return;
                if (result.mode !== 'tag_access_preview' || result.retrieval_applied !== false || !Array.isArray(result.items) || !Array.isArray(result.effective_tags) || !Array.isArray(result.categories) || !Number.isSafeInteger(result.total) || result.total < 0) throw new Error('The server returned an invalid knowledge preview.');
                offset = start; total = result.total;
                const category = form.elements.namedItem('category'); category.replaceChildren(new Option('All categories',''));
                for (const value of result.categories) category.add(new Option(value,value));
                if (filters.category && !result.categories.includes(filters.category)) category.add(new Option(filters.category + ' (no longer in catalog)',filters.category));
                category.value = filters.category;
                dialog.content.querySelector('[data-effective]').textContent = 'Effective knowledge tags: ' + (result.effective_tags.join(', ') || 'None; public levels only');
                status.textContent = total + ' accessible topics.';
                dialog.content.querySelector('[data-page]').textContent = 'Page ' + (Math.floor(offset/25)+1) + ' / ' + Math.max(1,Math.ceil(total/25));
                body.replaceChildren();
                for (const item of result.items) {
                    const row = body.insertRow();
                    const topic = row.insertCell(), level = row.insertCell(), description = row.insertCell();
                    const strong = document.createElement('strong'); strong.textContent = item.topic; topic.append(strong);
                    const extra = document.createElement('div'); extra.className = 'bio-oghma-extra';
                    if (item.category) { const badge = document.createElement('span'); badge.className = 'bio-badge'; badge.textContent = item.category; extra.append(badge); }
                    const source = document.createElement('span'); source.className = 'bio-badge bio-badge-blue'; source.textContent = item.source === 'custom' ? 'Authored topic' : (item.catalog_version ?? item.source); extra.append(source);
                    const link = document.createElement('a'); link.textContent = 'Open in Oghma Infinium'; link.target = '_blank'; link.rel = 'noopener';
                    link.href = root.dataset.uiBase + '/configuration?' + new URLSearchParams({tab:'oghma',view:item.source === 'custom' ? 'custom' : 'catalog',topic:item.topic});
                    link.setAttribute('aria-label','Open ' + item.topic + ' in Oghma Infinium (new tab)');
                    topic.append(extra,link);
                    const badge = document.createElement('span'); badge.className = 'bio-level bio-level-' + String(item.access).replace(/[^a-z]/gi,'').toLowerCase();
                    badge.textContent = String(item.access).charAt(0).toUpperCase() + String(item.access).slice(1); level.append(badge);
                    description.className = 'bio-oghma-description'; description.textContent = item.content;
                }
                empty.hidden = result.items.length > 0;
                empty.innerHTML = tags || filters.q || filters.category
                    ? '<p>No knowledge articles found matching the current filters.</p><p><small>Try adjusting your search terms or category filter, and check that the Oghma catalog has been imported.</small></p>'
                    : '<p>This NPC has no Oghma knowledge tags or no access to any knowledge articles.</p><p><small>Knowledge access is determined by the tags in the "Oghma Tags" field.</small></p>';
            } catch (error) {
                if (!closed && !disposed && token === sequence) { total = 0; body.replaceChildren(); empty.hidden = false; empty.textContent = 'Error loading Oghma knowledge. ' + error.message; status.textContent = 'Error loading Oghma knowledge.'; }
            } finally { if (!closed && !disposed && token === sequence) { loading = false; controls(); refocus(focusAfter,previous,next,form.elements.namedItem('q'),close); } }
        };
        form.addEventListener('submit',event=>{ event.preventDefault(); if (loading) return; filters = {q:form.elements.namedItem('q').value.trim(),category:form.elements.namedItem('category').value}; load(0,event.submitter); });
        clear.addEventListener('click',()=>{ if (loading) return; form.reset(); filters = {q:'',category:''}; load(0,clear); });
        previous.addEventListener('click',()=>{ if (!loading && offset) load(Math.max(0,offset-25),previous); });
        next.addEventListener('click',()=>{ if (!loading && offset+25 < total) load(offset+25,next); });
        loading = true; controls(); controller = new AbortController();
        form.elements.namedItem('q').focus();
        (async () => {
            try {
                tags = await getTags(controller.signal);
                if (closed || disposed) return;
                dialog.content.querySelector('[data-tags]').textContent = tags || 'No explicit tags';
                await load(0,form.elements.namedItem('q'));
            } catch (error) { if (!closed && !disposed) { loading = false; controls(); status.textContent = error.message + ' Close and reopen to retry.'; refocus(close); } }
        })();
    };

    const fetchBundled = async (name,signal) => {
        if (!bundledDetails.has(name)) bundledDetails.set(name,(await api('/biography-catalog?' + new URLSearchParams({name}),'GET',undefined,signal)).item);
        return bundledDetails.get(name);
    };
    // Donor Extended Profiles dialog, formatted read-only. It also carries the voice values and the Oghma tag-access
    // preview that the donor table showed as columns and row buttons; matching details stay folded.
    const openProfile = (source,opener) => {
        const name = source.name ?? source.npc_name;
        const bundled = source.source === 'stock' || (view !== 'deleted' && source.id === undefined);
        const dialog = opened({title:'Biography: ' + name,opener,onClose:()=>{ if (bundled) locate({}); }});
        const close = document.createElement('button'); close.type = 'button'; close.className = 'btn-cancel'; close.textContent = 'Close';
        const oghma = document.createElement('button'); oghma.type = 'button'; oghma.className = 'action-button bio-oghma-button'; oghma.textContent = 'Preview Knowledge';
        oghma.setAttribute('aria-label','Oghma knowledge of ' + name);
        oghma.addEventListener('click',()=>openOghma(name,async signal=>bundled ? (await fetchBundled(source.npc_name,signal)).oghma_knowledge_tags ?? null : source.fields?.oghma_knowledge_tags ?? null,oghma));
        close.addEventListener('click',()=>dialog.close()); dialog.footer.append(close,oghma);
        if (bundled) locate({name});
        if (!bundled) {
            const deletedView = view === 'deleted';
            const intro = element('p','bio-callout',(deletedView ? 'Deleted biography' : (source.source === 'custom' ? 'Custom biography (uploaded)' : 'Manual biography')) + (Number.isSafeInteger(source.revision) ? ' · revision ' + source.revision : '') + ' · read-only view. ' + (deletedView ? 'Restore it to edit.' : 'Use Edit to change it.'));
            const matching = [targetText(source.target),deletedView ? (source.enabled ? 'Enabled on restore.' : 'Disabled on restore.') : (source.enabled ? 'Applies automatically to newly registered NPCs.' : 'Not applied automatically.')];
            dialog.content.replaceChildren(intro,renderProfile(source.fields ?? {},{matching}));
            close.focus(); return;
        }
        dialog.content.innerHTML = '<p role="status" class="bio-status">Loading stock biography…</p>';
        close.focus();
        const controller = new AbortController();
        dialog.dialog.addEventListener('close',()=>controller.abort());
        fetchBundled(source.npc_name,controller.signal).then(item=>{
            if (disposed || dialog.isFinished()) return;
            const intro = element('p','bio-callout','Stock biography · read-only. Edit Copy creates your own Manual biography; the stock one stays unchanged.');
            const matching = [targetText(item.target) + '.',item.target ? 'Binding comes from the reviewed identity map.' : 'No reviewed actor binding; your copy must be bound explicitly.'];
            dialog.content.replaceChildren(intro,renderProfile(item,{matching}));
            const copy = document.createElement('button'); copy.type = 'button'; copy.className = 'action-button edit'; copy.textContent = 'Edit Copy';
            copy.setAttribute('aria-label','Edit a copy of ' + item.npc_name);
            copy.addEventListener('click',()=>openEditor({source:item.npc_name},copy));
            dialog.footer.append(copy);
        }).catch(error=>{
            if (disposed || dialog.isFinished()) return;
            dialog.content.innerHTML = '<p role="alert" class="bio-error"></p>'; dialog.content.firstChild.textContent = error.message;
        });
    };

    // Keep mutation outcomes explicit; unknown saves cannot be submitted a second time.
    const mutate = async (path,method,body,notice,onSaved) => {
        if (pending || uncertain) return false;
        pending = true; syncControls();
        notice.textContent = 'Saving…';
        try {
            const result = await api(path,method,body);
            if (disposed) return false;
            dirty = false;
            await onSaved(result.item);
            return true;
        } catch (error) {
            if (disposed) return false;
            if (!error.status || error.status >= 500) {
                uncertain = true;
                notice.textContent = 'Outcome unknown. Keep this draft and reload the saved biography list before retrying.';
                const alert = document.createElement('p'); alert.setAttribute('role','alert'); alert.className = 'bio-error'; alert.textContent = notice.textContent;
                content.prepend(alert);
            } else notice.textContent = error.message + ' Your draft is kept.';
            return false;
        } finally { pending = false; if (!disposed) syncControls(); }
    };

    // Nested confirmation inside the editor: soft delete by ID with the editor's revision.
    const confirmDelete = (item,opener,fallback,onDeleted) => {
        let done = false;
        const dialog = opened({title:'Delete Biography',opener,fallback:()=>fallback,canClose:()=>!pending});
        dialog.content.innerHTML = '<p><strong data-name></strong></p><p>This moves the biography to Deleted biographies. It can be restored under the same ID. Existing NPCs are kept; future registrations stop using this biography.</p><p role="status" class="bio-status"></p>';
        dialog.content.querySelector('[data-name]').textContent = item.name;
        const status = dialog.content.querySelector('[role=status]');
        const apply = document.createElement('button'); apply.type = 'button'; apply.className = 'btn-danger'; apply.textContent = 'Move To Deleted';
        const cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'btn-cancel'; cancel.textContent = 'Cancel';
        cancel.addEventListener('click',()=>dialog.close()); dialog.footer.append(cancel,apply); cancel.focus();
        apply.addEventListener('click',async()=>{
            if (done) return;
            apply.disabled = true; cancel.disabled = true;
            const ok = await mutate('/biography-template/' + item.id,'DELETE',{expected_revision:item.revision},status,saved=>{
                done = true; changed('Moved ' + saved.name + ' to Deleted biographies.');
                status.innerHTML = 'Moved to Deleted biographies. <a href="' + escape(url({view:'deleted',id:saved.id})) + '">Open recovery</a>';
                cancel.textContent = 'Close'; onDeleted(saved);
            });
            if (disposed || dialog.isFinished()) return;
            cancel.disabled = false; apply.disabled = done || uncertain;
            if (!ok && !uncertain) apply.disabled = false;
            refocus(status.querySelector('a'),apply,cancel);
        });
    };

    const fieldMarkup = (prefix,field) => {
        const [label,hint,kind,rows] = formFields[field];
        const id = prefix + '_' + field;
        const control = kind === 'input' ? `<input type="text" name="${field}" id="${id}" maxlength="20000" aria-describedby="${id}_hint">` : `<textarea name="${field}" id="${id}" rows="${rows}" maxlength="20000" aria-describedby="${id}_hint"${field === 'core' ? ' required' : ''}></textarea>`;
        // Hints are fixed text from formFields (they may hold <code>), so they are not escaped.
        return `<label for="${id}">${escape(label)}</label><small id="${id}_hint">${hint}</small>${control}`;
    };

    // Donor Edit / Add New NPC Entry dialog. Existing templates PUT with their revision; new ones and bundled copies POST.
    const openEditor = (request,opener) => {
        let item = null, isNew = !request.id, rawGoals = null, form = null, deleted = false;
        let title = 'Edit Biography';
        if (isNew) title = request.source ? 'Copy Stock Biography' : 'Add Biography';
        const dialog = opened({title,opener,
            canClose:()=>{
                if (pending) return false;
                if (dirty && !uncertain && !window.confirm('Discard unsaved changes to this biography?')) return false;
                return true;
            },
            onClose:()=>{ dirty = false; locate({}); }});
        locate(request.id ? {id:request.id} : {new:'1',...(request.source ? {source:request.source} : {})});
        dialog.content.innerHTML = '<p role="status" class="bio-status">Loading biography…</p>';
        const save = document.createElement('button'); save.type = 'submit'; save.className = 'btn-save'; save.textContent = isNew ? 'Save' : 'Save changes'; save.disabled = true;
        const cancel = document.createElement('button'); cancel.type = 'button'; cancel.className = 'btn-cancel'; cancel.textContent = 'Cancel';
        const oghma = document.createElement('button'); oghma.type = 'button'; oghma.className = 'action-button bio-oghma-button'; oghma.textContent = 'Preview Knowledge'; oghma.title = 'Show which Oghma articles these knowledge tags give the NPC'; oghma.disabled = true;
        const remove = document.createElement('button'); remove.type = 'button'; remove.className = 'btn-danger bio-delete'; remove.textContent = 'Delete'; remove.hidden = true;
        cancel.addEventListener('click',()=>dialog.close());
        dialog.footer.append(cancel,oghma,remove,save);
        cancel.focus();
        const formId = dialog.dialog.getAttribute('aria-labelledby') + '-form';
        save.setAttribute('form',formId);
        const load = async () => {
            schema ??= await api('/npc/_schema');
            if (request.id) {
                item = (await api('/biography-template/' + encodeURIComponent(request.id))).item;
                if (item.deleted) throw new Error('This biography is deleted. Open it from Deleted biographies to restore it.');
            } else {
                item = {name:'',target:null,fields:{},enabled:false};
                if (request.source) {
                    const source = await fetchBundled(request.source);
                    Object.assign(item,{name:source.npc_name,target:source.target});
                    for (const field of [...fields,'tts_filter_preset']) item.fields[field] = source[field];
                    rawGoals = source.goals ?? '';
                    const lines = rawGoals.split(/\r?\n/).filter(line=>line.trim());
                    let texts = [];
                    if (lines.length && lines.every(line=>line.startsWith('* '))) texts = lines.map(line=>line.slice(2));
                    else if (rawGoals.trim()) texts = [rawGoals];
                    item.fields.goals = texts.map(text=>({id:transfer.goalId(),text,status:'active'}));
                }
            }
        };
        const render = () => {
            const prefix = formId;
            const options = schema.voice_filter?.options ?? [];
            const intro = isNew
                ? (request.source ? '<p class="bio-callout">Copied from the stock biography <strong data-source></strong>. Saving creates a new Manual biography; the stock one stays unchanged.</p>' : '')
                : '<p class="bio-callout" data-revision></p>';
            dialog.content.innerHTML = `${intro}<form id="${formId}" novalidate><fieldset class="chim-edit-section"><legend>Who they are</legend><label for="${prefix}_name">NPC name</label><small id="${prefix}_name_hint">${isNew ? 'Their name exactly as it appears in game. It cannot be changed after saving.' : 'Names cannot be changed. To rename, add a new entry.'}</small><input type="text" name="template_name" id="${prefix}_name" maxlength="128" required aria-describedby="${prefix}_name_hint"${isNew ? '' : ' readonly'}>${fieldMarkup(prefix,'core')}${fieldMarkup(prefix,'oghma_knowledge_tags')}</fieldset><fieldset class="chim-edit-section"><legend>Details <span class="chim-edit-optional">optional</span></legend><small>More detail makes the NPC more consistent. Fill in what you know.</small>${['npc_static_bio','personality','appearance','occupation','skills','speechstyle','sentiments'].map(field=>fieldMarkup(prefix,field)).join('')}</fieldset><fieldset class="bio-goals chim-edit-section"><legend>Goals <span class="chim-edit-optional">optional</span></legend><small>What they want in the long run. Only active goals are used in dialogue.</small><div data-goals></div><button type="button" class="action-button" data-add-goal>Add goal</button>${rawGoals === null ? '' : '<small>Copied goals are drafts. Review their text and status before saving.</small><details><summary>Original stock goals</summary><pre data-raw-goals></pre></details>'}</fieldset><fieldset class="chim-edit-section"><legend>Voice and notes <span class="chim-edit-optional">optional</span></legend>${fieldMarkup(prefix,'voiceid')}<label for="${prefix}_filter">Voice filter</label><small id="${prefix}_filter_hint">An effect on the voice. Applies to NPCs registered from now on.</small><select name="tts_filter_preset" id="${prefix}_filter" aria-describedby="${prefix}_filter_hint"><option value="">Not set</option>${options.map(option=>`<option value="${escape(option.id)}">${escape(option.label)}</option>`).join('')}</select><div class="chim-edit-row chim-edit-row--3">${['gender','race','refid'].map(field=>`<div>${fieldMarkup(prefix,field)}</div>`).join('')}</div></fieldset><details class="bio-matching chim-edit-details" data-matching><summary>Automatic matching <span class="chim-edit-optional">advanced</span></summary><small>Give this biography to a specific NPC automatically the first time they register. It never changes NPCs that already exist.</small><small>Use the plugin file and Form ID from xEdit without the load-order number in front (for example <code>Skyrim.esm</code>, <code>00013BBF</code>). IDs starting with <code>FF</code> are made at runtime and will not work.</small><label for="${prefix}_match">Match</label><select name="match_kind" id="${prefix}_match"><option value="">Off</option><option value="actor">This exact NPC (actor and base record)</option><option value="base">Any new NPC using this base record</option></select><div class="bio-binding" data-target><div><label for="${prefix}_plugin" data-plugin-label>Plugin:</label><input type="text" name="identity_plugin" id="${prefix}_plugin" maxlength="255"></div><div><label for="${prefix}_formid" data-form-label>Local FormID:</label><input type="text" name="identity_formid" id="${prefix}_formid" pattern="00[0-9A-Fa-f]{6}" maxlength="8" placeholder="00000800"></div><div data-base><label for="${prefix}_base_plugin">Expected base plugin:</label><input type="text" name="identity_base_plugin" id="${prefix}_base_plugin" maxlength="255"></div><div data-base><label for="${prefix}_base_formid">Expected base local FormID:</label><input type="text" name="identity_base_formid" id="${prefix}_base_formid" pattern="00[0-9A-Fa-f]{6}" maxlength="8" placeholder="00000801"></div></div><label class="bio-check"><input type="checkbox" name="enabled"> Apply automatically to newly registered NPCs</label></details><p role="status" class="bio-status" data-save-status></p></form>`;
            if (request.source && isNew) dialog.content.querySelector('[data-source]').textContent = request.source;
            form = dialog.content.querySelector('form');
            const control = name => form.elements.namedItem(name);
            control('template_name').value = item.name;
            // Compare against displayed values so an untouched textarea keeps its original stored line endings.
            for (const field of fields) control(field).value = item.fields?.[field] ?? '';
            control('match_kind').value = item.target?.kind ?? '';
            for (const key of ['plugin','formid','base_plugin','base_formid']) control('identity_' + key).value = item.target?.[key] ?? '';
            control('enabled').checked = item.enabled;
            const filter = item.fields?.tts_filter_preset ?? '';
            if (filter && !options.some(option=>option.id === filter)) control('tts_filter_preset').add(new Option('Unsupported saved filter: ' + filter,filter));
            control('tts_filter_preset').value = filter;
            const originalValues = new Map([...fields,'tts_filter_preset'].map(field=>[field,control(field).value]));
            const goalOriginals = new Map();
            if (rawGoals !== null) form.querySelector('[data-raw-goals]').textContent = rawGoals;
            const setRevision = () => { const line = dialog.content.querySelector('[data-revision]'); if (line) line.textContent = (item.source === 'custom' ? 'Custom biography' : 'Manual biography') + ' · revision ' + item.revision + ' · ' + (item.enabled ? 'Enabled for new registrations' : 'Disabled') + ' · ' + targetText(item.target); };
            setRevision();
            const busy = () => pending || uncertain || deleted;
            const syncIdentity = () => {
                const kind = control('match_kind').value;
                form.querySelector('[data-target]').hidden = !kind;
                form.querySelector('[data-plugin-label]').textContent = kind === 'base' ? 'Base plugin:' : 'Actor plugin:';
                form.querySelector('[data-form-label]').textContent = kind === 'base' ? 'Base local FormID:' : 'Actor local FormID:';
                for (const element of form.querySelectorAll('[data-base]')) element.hidden = kind !== 'actor';
                for (const key of ['plugin','formid','base_plugin','base_formid']) {
                    const enabled = !!kind && (!key.startsWith('base_') || kind === 'actor');
                    control('identity_' + key).required = enabled; control('identity_' + key).disabled = busy() || !enabled;
                }
                control('enabled').disabled = busy() || !kind;
            };
            const readDocument = () => {
                const values = structuredClone({...item.fields});
                for (const field of [...fields,'tts_filter_preset']) if (control(field).value !== originalValues.get(field)) values[field] = control(field).value || null;
                const goals = [...form.querySelectorAll('[data-goal]')].map(row=>{
                    const text = row.querySelector('textarea').value; const original = goalOriginals.get(row.dataset.goal);
                    return {id:row.dataset.goal,text:original && text === original.display ? original.text : text,status:row.querySelector('select').value};
                });
                if (JSON.stringify(goals) !== JSON.stringify(item.fields?.goals ?? [])) values.goals = goals;
                const kind = control('match_kind').value;
                let target = null;
                if (kind) {
                    target = {kind,plugin:control('identity_plugin').value,formid:control('identity_formid').value};
                    if (kind === 'actor') Object.assign(target,{base_plugin:control('identity_base_plugin').value,base_formid:control('identity_base_formid').value});
                }
                return {name:control('template_name').value,target,fields:values,enabled:!!kind && control('enabled').checked};
            };
            let baseline;
            const checkDirty = () => {
                dirty = JSON.stringify(readDocument()) !== baseline;
                remove.disabled = (dirty && !isNew) || busy();
                remove.title = dirty && !isNew ? 'Save or discard edits before deleting' : '';
            };
            const addGoal = goal => {
                const row = document.createElement('div'); row.className = 'bio-goal'; row.dataset.goal = goal.id;
                const number = form.querySelectorAll('[data-goal]').length + 1;
                row.setAttribute('role','group'); row.setAttribute('aria-label','Goal ' + number);
                row.innerHTML = '<label>Goal text<textarea rows="2" maxlength="500" required></textarea></label><label>Goal status<select><option value="active">Active</option><option value="completed">Completed</option><option value="abandoned">Abandoned</option></select></label><button type="button" class="btn-base">Remove goal</button>';
                row.querySelector('textarea').value = goal.text; row.querySelector('select').value = goal.status;
                goalOriginals.set(goal.id,{display:row.querySelector('textarea').value,text:goal.text});
                row.querySelector('button').addEventListener('click',() => {
                    if (busy()) return;
                    const sibling = row.nextElementSibling ?? row.previousElementSibling;
                    goalOriginals.delete(goal.id); row.remove(); checkDirty();
                    refocus(sibling?.querySelector('button'),form.querySelector('[data-add-goal]'));
                });
                form.querySelector('[data-goals]').append(row);
            };
            for (const goal of structuredClone(item.fields?.goals ?? [])) addGoal(goal);
            form.querySelector('[data-add-goal]').addEventListener('click',() => {
                if (busy()) return;
                if (form.querySelectorAll('[data-goal]').length >= 20) { form.querySelector('[data-save-status]').textContent = 'At most 20 goals. Remove a goal to add another.'; return; }
                addGoal({id:transfer.goalId(),text:'',status:'active'}); checkDirty();
                form.querySelector('[data-goal]:last-child textarea').focus();
            });
            form.addEventListener('input',checkDirty); form.addEventListener('change',checkDirty);
            control('match_kind').addEventListener('change',() => { if (!control('match_kind').value) control('enabled').checked = false; syncIdentity(); checkDirty(); });
            const setDisabled = () => {
                const off = busy();
                for (const element of form.querySelectorAll('input,textarea,select,button')) element.disabled = off;
                save.disabled = off; oghma.disabled = pending;
                if (!off) { control('template_name').readOnly = !isNew; syncIdentity(); }
                remove.hidden = isNew; checkDirty();
                if (deleted || uncertain) remove.disabled = true;
            };
            remove.onclick = () => {
                if (dirty || busy()) return;
                confirmDelete(item,remove,cancel,()=>{ deleted = true; dirty = false; setDisabled(); save.disabled = true; cancel.textContent = 'Close'; });
            };
            oghma.onclick = () => openOghma(control('template_name').value || 'New biography',()=>control('oghma_knowledge_tags').value,oghma);
            form.addEventListener('submit',async event => {
                event.preventDefault(); if (busy()) return;
                const notice = form.querySelector('[data-save-status]');
                // Report the first missing or malformed field in the dialog instead of a hidden native bubble.
                const invalid = [...form.elements].find(element=>element.willValidate && !element.checkValidity());
                if (invalid) { const fold = invalid.closest('details'); if (fold) fold.open = true; notice.textContent = (invalid.labels?.[0]?.textContent || invalid.closest('[aria-label]')?.getAttribute('aria-label') || 'A field').replace(/:$/,'') + ': ' + invalid.validationMessage; invalid.focus(); return; }
                const draft = readDocument();
                if (!isNew && !dirty) { notice.textContent = 'No changes to save.'; return; }
                const creating = isNew;
                for (const element of form.querySelectorAll('input,textarea,select,button')) element.disabled = true;
                save.disabled = true; cancel.disabled = true; remove.disabled = true;
                const ok = await mutate('/biography-template' + (creating ? '' : '/' + item.id),creating ? 'POST' : 'PUT',creating ? draft : {expected_revision:item.revision,document:draft},notice,saved => {
                    item = saved; changed((creating ? 'Created ' : 'Saved ') + saved.name + ', revision ' + saved.revision + '.');
                    if (creating) return;
                    for (const key of ['plugin','formid','base_plugin','base_formid']) control('identity_' + key).value = saved.target?.[key] ?? '';
                    for (const field of [...fields,'tts_filter_preset']) originalValues.set(field,control(field).value);
                    for (const row of form.querySelectorAll('[data-goal]')) {
                        const goal = saved.fields.goals?.find(entry=>entry.id === row.dataset.goal);
                        if (goal) goalOriginals.set(goal.id,{display:row.querySelector('textarea').value,text:goal.text});
                    }
                    baseline = JSON.stringify(readDocument()); setRevision();
                    notice.textContent = 'Saved revision ' + saved.revision + '.';
                });
                if (disposed || dialog.isFinished()) return;
                cancel.disabled = false;
                if (uncertain) cancel.textContent = 'Close';
                if (ok && creating) {
                    // A created template continues as an ordinary revision-checked edit of the saved record.
                    isNew = false; rawGoals = null; request.id = item.id; delete request.source;
                    dialog.heading.textContent = 'Edit Biography'; save.textContent = 'Save Changes'; locate({id:item.id});
                    render(); form.querySelector('[data-save-status]').textContent = 'Created revision ' + item.revision + '.';
                    return;
                }
                setDisabled();
                refocus(event.submitter ?? save,cancel);
            });
            syncIdentity();
            baseline = JSON.stringify(readDocument());
            setDisabled();
            if (isNew) control('template_name').focus(); else control('oghma_knowledge_tags').focus();
        };
        load().then(()=>{
            if (disposed || dialog.isFinished()) return;
            render();
        }).catch(error=>{
            if (disposed || dialog.isFinished()) return;
            dialog.content.innerHTML = '<p role="alert" class="bio-error"></p>'; dialog.content.firstChild.textContent = error.message;
            if (request.id && /deleted/.test(error.message)) {
                const link = document.createElement('a'); link.href = url({view:'deleted',id:request.id}); link.textContent = 'Open recovery'; dialog.content.append(link);
            }
            cancel.textContent = 'Close'; cancel.focus();
        });
    };

    // Recovery for a deleted authored template: read-only values and a revision-checked restore.
    const openRecovery = (id,opener) => {
        const dialog = opened({title:'Deleted Biography',opener,canClose:()=>!pending,onClose:()=>locate({})});
        locate({id});
        dialog.content.innerHTML = '<p role="status" class="bio-status">Loading deleted biography…</p>';
        const restore = document.createElement('button'); restore.type = 'button'; restore.className = 'btn-save'; restore.textContent = 'Restore'; restore.disabled = true;
        const close = document.createElement('button'); close.type = 'button'; close.className = 'btn-cancel'; close.textContent = 'Close';
        const oghma = document.createElement('button'); oghma.type = 'button'; oghma.className = 'action-button bio-oghma-button'; oghma.textContent = 'Preview Knowledge'; oghma.title = 'Show which Oghma articles these knowledge tags give the NPC'; oghma.disabled = true;
        close.addEventListener('click',()=>dialog.close()); dialog.footer.append(close,oghma,restore); close.focus();
        api('/biography-template/' + encodeURIComponent(id)).then(({item})=>{
            if (disposed || dialog.isFinished()) return;
            dialog.heading.textContent = 'Deleted Biography: ' + item.name;
            if (!item.deleted) {
                dialog.content.innerHTML = '<p class="bio-callout">This biography is not deleted. <a data-open>Open it</a></p>';
                dialog.content.querySelector('a').href = url({id:item.id});
                return;
            }
            dialog.content.innerHTML = '<p class="bio-callout">This biography is recoverable under the same ID and saved enabled state. Restore can conflict if another enabled biography now uses its target.</p><p class="bio-callout" data-binding></p><div data-values></div><p role="status" class="bio-status"></p>';
            dialog.content.querySelector('[data-binding]').textContent = 'Revision ' + item.revision + ' · ' + targetText(item.target) + ' · ' + (item.enabled ? 'Enabled on restore' : 'Disabled on restore');
            dialog.content.querySelector('[data-values]').append(renderProfile(item.fields ?? {}));
            const status = dialog.content.querySelector('[role=status]');
            restore.disabled = uncertain; oghma.disabled = false;
            oghma.addEventListener('click',()=>openOghma(item.name,()=>item.fields.oghma_knowledge_tags ?? null,oghma));
            restore.addEventListener('click',async()=>{
                restore.disabled = true; close.disabled = true;
                let restored = false;
                await mutate('/biography-template/' + item.id + '/restore','POST',{expected_revision:item.revision},status,saved=>{
                    restored = true; changed('Restored ' + saved.name + '.');
                    status.innerHTML = 'Restored. <a href="' + escape(url({id:saved.id})) + '">Open saved biography</a>';
                });
                if (disposed || dialog.isFinished()) return;
                close.disabled = false; restore.disabled = restored || uncertain;
                refocus(status.querySelector('a'),restore,close);
            });
            restore.focus();
        }).catch(error=>{
            if (disposed || dialog.isFinished()) return;
            dialog.content.innerHTML = '<p role="alert" class="bio-error"></p>'; dialog.content.firstChild.textContent = error.message;
        });
    };

    // Row badges stay bounded; the profile lists every tag. Null or blank tags are a genuine "No tags"; a list row
    // without the field (an older server) says where to find them instead.
    const ROW_TAGS = 5;
    const tagsCell = (value,limit=Infinity) => {
        const fragment = document.createDocumentFragment();
        if (value === undefined) { fragment.append(element('span','bio-auto','Shown in the biography')); return fragment; }
        const tags = tagList(value);
        if (!tags.length) { fragment.append(element('span','bio-auto','No tags')); return fragment; }
        for (const tag of tags.slice(0,limit)) { const badge = element('span','bio-tag',tag); badge.title = tag; fragment.append(badge); }
        if (tags.length > limit) fragment.append(element('span','bio-tag-more','+' + (tags.length-limit) + ' more'));
        return fragment;
    };

    // The ordinary browse page is the bundled list; the other stores stay one disclosure away, open while in use.
    root.querySelector('[data-bio-stores]').innerHTML = [['library','Browse Biographies'],['deleted','Recently Deleted']].map(([key,label]) =>
        '<a href="' + escape(url(key === 'deleted' ? {view:key,order} : {order})) + '"' + (key === view ? ' aria-current="page"' : '') + '>' + label + '</a>'
    ).join('');
    root.querySelector('[data-bio-manage]').open = view === 'deleted';
    // Source, as on every library page: Stock (bundled), Custom (from an upload) or Manual (typed or copied here).
    const sourceFilter = root.querySelector('[data-library-source]');
    sourceFilter.innerHTML = sources.filterHtml(view === 'deleted' ? null : source, value => url({order,...(value ? {source:value} : {})}) + '#table');
    // Recently Deleted lists every deleted biography whatever its source, so the Source filter is hidden there.
    sourceFilter.closest('.chim-library-filter').hidden = view === 'deleted';
    const renderList = async () => {
        const value = Number(params.get('offset')); const offset = Number.isSafeInteger(value) && value >= 0 ? value : 0;
        const q = params.get('q') ?? ''; const prefix = params.get('prefix') ?? '';
        // Letter links live in the shared toolbar above the list; they show while the list loads and after a failed read.
        root.querySelector('[data-bio-letters]').innerHTML = ['',...'ABCDEFGHIJKLMNOPQRSTUVWXYZ'].map(letter=>`<a class="alphabet-button" href="${escape(url({...listState(view),offset:undefined,...(q ? {q} : {q:undefined}),prefix:letter || undefined}))}"${letter.toLowerCase() === prefix.toLowerCase() ? ' aria-current="page"' : ''}${letter ? '' : ' aria-label="All names"'}>${letter || 'All'}</a>`).join('');
        // Changing the order keeps search and letter and starts at the first page.
        root.querySelector('[data-bio-sort]').innerHTML = [['asc','Ascending'],['desc','Descending']].map(([value,label])=>`<a class="alphabet-button" href="${escape(url({...listState(view),offset:undefined,order:value}))}"${value === order ? ' aria-current="page"' : ''}>${label}</a>`).join('');
        const query = {limit:String(PAGE),offset:String(offset),q,prefix,order,...(view === 'deleted' ? {deleted:'true'} : {source})};
        const list = await api('/' + (view === 'deleted' ? 'biography-template' : 'biography-library') + '?' + new URLSearchParams(query));
        if (disposed) return;
        rows.clear();
        const page = start => url({...listState(view),offset:String(start)});
        const nouns = {library:'biographies',deleted:'deleted biographies'};
        const first = list.items.length ? offset+1 : 0;
        // Shared count line and numbered pager (library-list.js), as on every paged library page; Refresh sits by the page number.
        const pager = window.ChimLibraryList.pagerHtml({offset, size: PAGE, total: list.total, label: 'Biography pages', hrefFor: page});
        const refresh = `<a class="bio-refresh" href="${escape(page(offset))}">Refresh</a>`;
        const count = window.ChimLibraryList.countHtml({first, last: offset+list.items.length, total: list.total, noun: nouns[view], size: PAGE, offset,
            extra: ` &middot; ${refresh}`});
        const body = list.items.map((item,index)=>{
            // A stock row is a bundled biography (read-only: Edit copy); every other row is a saved template.
            const stock = view !== 'deleted' && item.source === 'stock';
            let actionLabel = 'Edit';
            if (view === 'deleted') actionLabel = 'Restore';
            else if (stock) actionLabel = 'Edit copy';
            const name = item.name ?? item.npc_name; const key = stock ? item.npc_name : item.id;
            rows.set(String(index),item);
            const summary = stock ? item.preview : (item.fields?.core ?? '');
            const count = stock ? item.profile_field_count : profileFields.filter(([field])=>filled(field,item.fields?.[field])).length;
            const counted = Number.isSafeInteger(count) && count >= 0;
            return `<tr><td><span class="bio-name">${escape(name)}</span></td>`
                + `<td class="bio-summary">${escape(summary.slice(0,200))}${summary.length > 200 ? '...' : ''}</td>`
                + `<td><button type="button" class="bio-profile-link" data-action="profile" data-index="${index}" data-focus="profile:${escape(key)}" aria-label="View biography of ${escape(name)}"><span class="bio-count">${counted ? `${Math.min(count,profileFields.length)} of ${profileFields.length} fields completed` : 'Stock profile'}</span><small>View</small></button></td>`
                + `<td class="bio-tags" data-tags></td>`
                + `<td>${sources.badgeHtml(stock ? 'stock' : item.source)}</td>`
                + `<td><div class="button-group bio-row-actions"><button type="button" class="action-button edit" data-action="edit" data-index="${index}" data-focus="edit:${escape(key)}" aria-label="${escape(actionLabel + ' ' + name)}">${actionLabel}</button></div></td></tr>`;
        }).join('');
        content.innerHTML = (list.items.length ? count : `<p class="bio-refresh-line">No ${escape(nouns[view])} found. ${refresh}</p>`)
            + (list.items.length ? `<div id="npc-table-container" class="table-container" role="region" aria-label="NPC biographies" tabindex="0"><table><caption class="visually-hidden">${escape(list.total + ' ' + nouns[view])}</caption><thead><tr><th scope="col">Name</th><th scope="col">Summary</th><th scope="col">Details</th><th scope="col">Oghma Tags</th><th scope="col">Source</th><th scope="col">Actions</th></tr></thead><tbody>${body}</tbody></table></div>` : `${q || prefix || source ? `<p><a href="${escape(url(view === 'deleted' ? {view,order} : {order}))}">Clear search and show all</a></p>` : ''}`)
            + pager;
        for (const [index,item] of rows) {
            const row = content.querySelector(`[data-index="${index}"]`).closest('tr');
            const stock = view !== 'deleted' && item.source === 'stock';
            row.querySelector('[data-tags]').append(tagsCell(stock ? item.oghma_knowledge_tags : (item.fields?.oghma_knowledge_tags ?? null),ROW_TAGS));
        }
        if (uncertain) {
            const alert = document.createElement('p'); alert.setAttribute('role','alert'); alert.className = 'bio-error';
            alert.textContent = 'An earlier write has an unknown outcome. Reload the page and inspect saved biographies before retrying.'; content.prepend(alert);
        }
    };
    content.addEventListener('click',event=>{
        const trigger = event.target.closest('[data-action]');
        if (!trigger || locked()) return;
        const item = rows.get(trigger.dataset.index); if (!item) return;
        if (trigger.dataset.action === 'profile') openProfile(item,trigger);
        else if (view !== 'deleted' && item.source === 'stock') openEditor({source:item.npc_name},trigger);
        else if (view === 'deleted') openRecovery(item.id,trigger);
        else openEditor({id:item.id},trigger);
    });

    // Donor search box: searching keeps the letter filter and starts at the first page.
    const search = root.querySelector('[data-bio-search]');
    search.elements.namedItem('q').value = params.get('q') ?? '';
    search.addEventListener('submit',event=>{
        event.preventDefault();
        const q = search.elements.namedItem('q').value.trim();
        location.assign(url({...listState(view),offset:undefined,q:q || undefined}) + '#table');
    });
    root.querySelector('[data-bio-add]').addEventListener('click',event=>{ if (!locked()) openEditor({},event.currentTarget); });

    const showLoadError = error => {
        if (disposed) return;
        const notice = document.createElement('p'); notice.setAttribute('role','alert'); notice.className = 'bio-error'; notice.textContent = error.message;
        const loading = content.querySelector('[role=status]');
        if (loading?.isConnected) loading.replaceWith(notice); else content.prepend(notice);
        const back = document.createElement('a'); back.href = url({view}); back.textContent = 'Back to biographies'; notice.after(back);
    };
    transferControls = transfer.bind(root,{api,locked,
        setDirty:value=>{ dirty = value; },setPending:value=>{ pending = value; },setUncertain:value=>{ uncertain = value; syncControls(); },
        appendReadOnly:(parent,values)=>{ parent.classList.add('extended-profile-grid'); appendReadOnly(parent,values); },targetText,
        onChanged:message=>changed(message),onClosed:()=>afterDialogs()});
    syncControls();
    renderList().then(()=>{
        if (disposed) return;
        // Direct links open their record over the list, as a row action would.
        if (params.get('new') === '1') openEditor(params.has('source') ? {source:params.get('source')} : {},null);
        else if (params.has('id') && view === 'deleted') openRecovery(params.get('id'),null);
        else if (params.has('id')) openEditor({id:params.get('id')},null);
        else if (params.has('name') && view !== 'deleted') openProfile({npc_name:params.get('name'),source:'stock'},null);
        else if (location.hash === '#table') tableTitle.focus({preventScroll:false});
    }).catch(showLoadError);
})();
