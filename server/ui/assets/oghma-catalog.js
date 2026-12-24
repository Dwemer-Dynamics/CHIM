/** Reviews the fixed bundled catalog without exposing factory replacement or authored metadata writes. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root = document.querySelector('.oghma-catalog-page');
    if (!root) return;
    const statusBox = root.querySelector('[data-catalog-status]'), previewBox = root.querySelector('[data-catalog-preview]');
    const notice = root.querySelector('[data-catalog-notice]'), warning = root.querySelector('[data-catalog-uncertain]');
    const refresh = root.querySelector('[data-catalog-refresh]'), reviewButton = root.querySelector('[data-catalog-review]');
    const escape = value => String(value ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const count = value => Number.isSafeInteger(value) && value >= 0;
    const hash = value => typeof value === 'string' && /^[0-9a-f]{64}$/.test(value);
    // Counts read as on the article list (2,673).
    const shownCount = value => Number.isFinite(Number(value ?? 0)) ? Number(value ?? 0).toLocaleString('en-US') : String(value);
    const pairs = values => '<dl>'+values.map(([label,value])=>'<dt>'+escape(label)+'</dt><dd>'+escape(value)+'</dd>').join('')+'</dl>';
    let disposed = false, writing = false, uncertain = false, reading = false, controller = null, sequence = 0, status = null, review = null;
    const selected = document.querySelector('.config-navigation [data-entity="oghma-custom"]');
    selected?.classList.add('active'); selected?.closest('.tab-group')?.classList.add('active'); selected?.setAttribute('aria-current','page');
    window.addEventListener('beforeunload',event=>{if(writing || uncertain)event.preventDefault();});
    window.addEventListener('pagehide',event=>{if(!event.persisted){disposed=true;controller?.abort();}});

    // Status includes a legitimate empty PHP array when no authored kinds have rows.
    function validStatus(value) {
        return value && typeof value === 'object' && count(value.stored_articles)
            && value.custom_rows && typeof value.custom_rows === 'object' && (!Array.isArray(value.custom_rows) || !value.custom_rows.length)
            && Object.entries(value.custom_rows).every(([kind,n])=>['addition','custom_only'].includes(kind) && count(n))
            && (value.catalog_version === null
                ? value.status === 'oghma_catalog_not_imported' && value.articles_sha256 === null && value.manifest_sha256 === null && value.package_row_count === null && value.imported_at === null
                : typeof value.catalog_version === 'string' && /^[a-z0-9][a-z0-9._-]{0,63}$/.test(value.catalog_version)
                    && value.status === 'imported' && hash(value.articles_sha256) && hash(value.manifest_sha256)
                    && count(value.package_row_count) && typeof value.imported_at === 'string'
                    && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/.test(value.imported_at));
    }
    function validReview(value) {
        const p = value?.package, plan = value?.plan;
        return value?.applied === false && value.validation === 'passed' && hash(value.preview_digest) && validStatus(value.status)
            && p && typeof p.catalog_version === 'string' && /^[a-z0-9][a-z0-9._-]{0,63}$/.test(p.catalog_version)
            && hash(p.articles_sha256) && hash(p.manifest_sha256) && count(p.row_count)
            && plan && ['inserted','updated','unchanged','kept_absent'].every(field=>count(plan[field]))
            && plan.inserted+plan.updated+plan.unchanged === p.row_count && plan.catalog_version === p.catalog_version
            && Array.isArray(plan.collisions) && plan.collisions.length <= 5000
            && plan.collisions.every(topic=>typeof topic === 'string' && [...topic].length <= 128 && /^[\p{Ll}\p{Lo}\p{N}][\p{Ll}\p{Lo}\p{N}_'\-]*$/u.test(topic))
            && plan.would_import === (plan.collisions.length === 0) && typeof value.in_sync === 'boolean'
            && (!value.in_sync || (plan.would_import && plan.inserted === 0 && plan.updated === 0
                && value.status.catalog_version === p.catalog_version && value.status.articles_sha256 === p.articles_sha256 && value.status.manifest_sha256 === p.manifest_sha256
                && value.status.package_row_count === p.row_count));
    }
    function controls() {
        refresh.disabled=disposed || writing;
        reviewButton.disabled=disposed || writing || reading || uncertain || !status;
    }
    async function api(path,body = null,signal = null) {
        const response=await fetch(root.dataset.apiBase+'/oghma-catalog/'+path,{cache:'no-store',headers:{Accept:'application/json',...(body === null ? {} : {'Content-Type':'application/json'})},...(body === null ? {} : {method:'POST',body:JSON.stringify(body)}),...(signal ? {signal} : {})});
        let value;try{value=await response.json();}catch{throw Object.assign(new Error('The catalog response could not be read.'),{status:response.status});}
        if(!response.ok)throw Object.assign(new Error(value.error || 'Catalog request failed.'),{status:response.status});
        return value;
    }
    function renderStatus(value) {
        statusBox.innerHTML='<h2>Installed Catalog</h2>'+pairs([
            ['Version',value.catalog_version ?? 'Not imported'],['Stored Stock Topics',shownCount(value.stored_articles)],
            ['Topics With Additions',shownCount(value.custom_rows.addition)],['Custom-Only Topics',shownCount(value.custom_rows.custom_only)],
            ['Last Imported',value.imported_at ? localTime(value.imported_at) : 'Never']
        ]);
    }
    // Import times show in the viewer's zone; an unreadable value is shown as stored.
    function localTime(value) {
        const date=new Date(value);
        if (Number.isNaN(date.getTime())) return String(value);
        return date.toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric'})+' '+date.toLocaleTimeString('en-US',{hour:'numeric',minute:'2-digit'});
    }
    // Controls disabled during a request drop keyboard focus; return it to the opener or the page.
    function refocus(target = null) {
        const current=document.activeElement;
        if(current && current !== document.body && current.isConnected && !current.disabled)return;
        (target?.isConnected && !target.disabled ? target : root).focus();
    }
    // Refresh retires any earlier review; a response from an aborted read cannot enable sync.
    async function read(kind) {
        if(disposed || writing || (kind === 'preview' && uncertain))return;
        const generation=++sequence;controller?.abort();controller=new AbortController();const signal=controller.signal;
        const opener=document.activeElement;
        reading=true;review=null;previewBox.innerHTML='';notice.setAttribute('role','status');
        notice.textContent=kind === 'status' ? 'Loading catalog status…' : 'Validating the complete bundled catalog…';
        if(kind === 'status'){status=null;statusBox.innerHTML='';}controls();
        try{
            const value=await api(kind === 'status' ? 'status' : 'bundled/preview',kind === 'status' ? null : {},signal);
            if(disposed || generation !== sequence)return;
            if(kind === 'status'){
                if(!validStatus(value))throw new Error('Catalog status is incomplete. Refresh before reviewing a sync.');
                status=value;renderStatus(status);notice.textContent='';
            }else{
                if(!validReview(value))throw new Error('The complete catalog review could not be verified. No sync is available.');
                status=value.status;review=value;renderStatus(status);renderReview(value);notice.textContent='The catalog checked out. Nothing has changed yet.';
            }
        }catch(error){if(!disposed && generation === sequence && error.name !== 'AbortError'){notice.setAttribute('role','alert');notice.textContent=error.message;}}
        finally{if(!disposed && generation === sequence){reading=false;controls();refocus(opener);}}
    }
    // Bundled supplement packages (the NPC articles) are reviewed and applied with the primary catalog.
    function supplementPlans(value) {
        return Object.entries(value?.supplement_plans && typeof value.supplement_plans === 'object' ? value.supplement_plans : {})
            .filter(([,s])=>s && ['inserted','updated','unchanged'].every(field=>count(s[field])));
    }
    function supplementBlocked(value) {
        return supplementPlans(value).some(([,s])=>(s.collisions?.length ?? 0) + (s.owned_elsewhere?.length ?? 0) + (s.subject_unknown_topics?.length ?? 0) > 0);
    }
    function renderReview(value) {
        const p=value.package, plan=value.plan, supplements=supplementPlans(value), blocked=supplementBlocked(value);
        previewBox.innerHTML='<section class="panel"><h2>Validated bundled package</h2>'+pairs([
            ['Version',p.catalog_version],['Articles',p.row_count],['Articles checksum',p.articles_sha256],['Manifest checksum',p.manifest_sha256],
            ['New stock topics',plan.inserted],['Updated stock topics',plan.updated],['Unchanged stock topics',plan.unchanged],['Older topics retained',plan.kept_absent]
        ])+supplements.map(([name,s])=>'<h3>Supplement: '+escape(name)+'</h3>'+pairs([
            ['New topics',s.inserted],['Updated topics',s.updated],['Unchanged topics',s.unchanged],
            ['NPC bindings added or changed',(s.subjects?.inserted ?? 0)+(s.subjects?.updated ?? 0)],
            ['Reader tags added or changed',(s.reader_tags?.inserted ?? 0)+(s.reader_tags?.updated ?? 0)],
        ])).join('')
            +(blocked ? '<p>A supplement collides with your custom-only topics or another package, so the sync is blocked. Resolve it from the command line (php bin/oghma-catalog.php import --bundled --dry-run lists the topics).</p>' : '')
            +'<p>Your Custom and Manual entries remain unchanged. Collisions with your own topics block the whole sync.</p>'
            +(plan.collisions.length ? '<h3>'+plan.collisions.length+' custom-only collision(s)</h3><ol data-collisions></ol><div class="knowledge-toolbar"><button type="button" data-prev>Previous</button><span data-page></span><button type="button" data-next>Next</button></div>' : '')
            +(value.in_sync ? '<p>Package marker and stored checksums already match. No changes are needed.</p>' : '')
            +'<form data-sync><label><input type="checkbox" data-confirm>I reviewed this package and want to sync it while preserving my Custom and Manual entries.</label><button type="submit" class="btn-save" disabled>'+ (value.in_sync ? 'Already in Sync' : 'Sync Factory Catalog')+'</button></form></section>';
        let offset=0;
        if(plan.collisions.length){
            const page=()=>{
                previewBox.querySelector('[data-collisions]').innerHTML=plan.collisions.slice(offset,offset+50).map(topic=>'<li>'+escape(topic)+' · <a href="'+escape(root.dataset.uiBase+'/configuration?'+new URLSearchParams({tab:'oghma',view:'custom',topic}))+'">Open authored entry</a></li>').join('');
                previewBox.querySelector('[data-collisions]').start=offset+1;
                previewBox.querySelector('[data-page]').textContent=(offset+1)+'–'+Math.min(offset+50,plan.collisions.length)+' of '+plan.collisions.length;
                previewBox.querySelector('[data-prev]').disabled=offset===0;previewBox.querySelector('[data-next]').disabled=offset+50>=plan.collisions.length;
            };
            previewBox.querySelector('[data-prev]').addEventListener('click',()=>{offset=Math.max(0,offset-50);page();});
            previewBox.querySelector('[data-next]').addEventListener('click',()=>{offset+=50;page();});page();
        }
        const form=previewBox.querySelector('form'), confirm=form.querySelector('[data-confirm]'), apply=form.querySelector('button');
        const eligible=()=>!disposed && !writing && !reading && !uncertain && review === value && confirm.checked && plan.would_import && !blocked && !value.in_sync;
        confirm.disabled=!plan.would_import || blocked || value.in_sync;confirm.addEventListener('change',()=>{apply.disabled=!eligible();});
        form.addEventListener('submit',async event=>{
            event.preventDefault();if(!eligible())return;
            writing=true;confirm.disabled=true;apply.disabled=true;controls();notice.setAttribute('role','status');notice.textContent='Syncing the reviewed catalog…';
            try{
                const result=await api('bundled',{preview_digest:value.preview_digest});
                if(disposed)return;
                if(result.applied !== true || result.validation !== 'passed' || result.preview_digest !== value.preview_digest
                    || result.in_sync !== true || result.was_in_sync !== value.in_sync || !validStatus(result.status)
                    || ['catalog_version','articles_sha256','manifest_sha256','row_count'].some(field=>result.package?.[field] !== p[field])
                    || ['inserted','updated','unchanged','kept_absent'].some(field=>result.result?.[field] !== plan[field])
                    || result.result?.catalog_version !== p.catalog_version
                    || result.result?.custom_rows !== Object.values(value.status.custom_rows).reduce((sum,n)=>sum+n,0)
                    || ['addition','custom_only'].some(kind=>(result.status.custom_rows[kind] ?? 0) !== (value.status.custom_rows[kind] ?? 0))
                    || result.status.catalog_version !== p.catalog_version || result.status.articles_sha256 !== p.articles_sha256 || result.status.manifest_sha256 !== p.manifest_sha256
                    || result.status.package_row_count !== p.row_count
                    || result.status.stored_articles !== value.status.stored_articles+plan.inserted+supplements.reduce((sum,[,s])=>sum+s.inserted,0))throw new Error('The sync result could not be verified.');
                review=null;status=result.status;renderStatus(status);previewBox.innerHTML='<p>Catalog sync complete. Your Custom and Manual entries were preserved.</p>';notice.textContent='Synced '+p.catalog_version+'.';root.focus();
            }catch(error){
                if(disposed)return;
                review=null;
                if(!(error.status >= 400 && error.status < 500)){
                    uncertain=true;warning.hidden=false;warning.textContent='Sync outcome unknown. Refresh status and check the saved catalog; reload this page before another sync.';
                }
                notice.setAttribute('role','alert');notice.textContent=uncertain ? 'No automatic retry was attempted.' : error.message+' Review the bundle again before syncing.';
            }finally{writing=false;if(!disposed){controls();refocus();}}
        });
    }
    refresh.addEventListener('click',()=>read('status'));reviewButton.addEventListener('click',()=>read('preview'));
    read('status');
})();
