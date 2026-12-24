/** Reviews native authored transfers as opaque JSON text, with explicit backup and write confirmation. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root=document.querySelector('.oghma-authored-page');if(!root)return;
    const MAX_BYTES=16777216, MAX_ROWS=5000, fields=['basic_text','basic_tags','advanced_text','advanced_tags'];
    const labels={basic_text:'Basic description',basic_tags:'Basic knowledge tags',advanced_text:'Advanced description',advanced_tags:'Advanced knowledge tags'};
    const input=root.querySelector('[data-authored-file]'), one=root.querySelector('[data-authored-one]');
    const area=root.querySelector('[data-authored-review]'), notice=root.querySelector('[data-authored-notice]'), warning=root.querySelector('[data-authored-warning]');
    const exportButton=root.querySelector('[data-authored-export]'), importButton=root.querySelector('[data-authored-import]'), allButton=root.querySelector('[data-authored-all]'), cancel=root.querySelector('[data-authored-cancel]');
    const legacyInput=root.querySelector('[data-legacy-file]'), legacyFormat=root.querySelector('[data-legacy-format]'), legacyButton=root.querySelector('[data-legacy-convert]');
    const escape=value=>String(value ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const topicValid=value=>typeof value==='string' && [...value].length<=128 && /^[\p{Ll}\p{Lo}\p{N}][\p{Ll}\p{Lo}\p{N}_'\-]*$/u.test(value);
    const count=value=>Number.isSafeInteger(value) && value>=0, digest=value=>typeof value==='string' && /^[a-f0-9]{64}$/.test(value);
    const preciseTime=value=>typeof value==='string' && /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}$/.test(value);
    const sameTopics=(a,b)=>Array.isArray(a) && a.length===b.length && a.every((topic,index)=>topic===b[index]);
    let file=null, legacyFile=null, reading=false, writing=false, uncertain=false, disposed=false, controller=null, sequence=0, review=null;
    const selected=document.querySelector('.config-navigation [data-entity="oghma-custom"]');
    selected?.classList.add('active');selected?.closest('.tab-group')?.classList.add('active');selected?.setAttribute('aria-current','page');
    window.addEventListener('beforeunload',event=>{if(writing || uncertain)event.preventDefault();});
    window.addEventListener('pagehide',event=>{if(!event.persisted){disposed=true;controller?.abort();}});

    // Inspect identities and text fields; never apply or download reserialized JSON.
    function nativeInfo(raw,canonical=true) {
        if(typeof raw!=='string' || new TextEncoder().encode(raw).length>MAX_BYTES)throw new Error('Native documents must be UTF-8 JSON text up to 16 MiB.');
        let doc;try{doc=JSON.parse(raw);}catch{throw new Error('The native JSON document is invalid.');}
        if(!doc || doc.format!=='chim-oghma-custom' || doc.format_version!==1 || !Array.isArray(doc.rows) || doc.rows.length>MAX_ROWS)throw new Error('Choose chim-oghma-custom version 1 JSON with at most 5000 rows.');
        if(doc.catalog_version!==undefined && doc.catalog_version!==null && (typeof doc.catalog_version!=='string' || doc.catalog_version.length>64))throw new Error('Native catalog version metadata is invalid.');
        const topics=doc.rows.map(row=>{
            if(!row || (canonical?!topicValid(row.topic):typeof row.topic!=='string') || !['addition','custom_only'].includes(row.kind) || !['manual','legacy'].includes(row.source))throw new Error('Native rows need supported topics, kinds and sources.');
            return row.topic;
        });
        if(new Set(topics).size!==topics.length)throw new Error('The native document repeats a topic.');
        return {topics,catalog:doc.catalog_version ?? 'Not supplied',records:doc.rows.map(row=>Object.fromEntries(['topic','kind','source','created_at','updated_at','factory_row_sha256',...fields].map(field=>[field,row[field]])))};
    }
    function validItems(items,info) {
        if(!Array.isArray(items) || !sameTopics(items.map(item=>item?.topic),info.topics))return false;
        return items.every((item,index)=>{
            if(!['addition','custom_only'].includes(item.kind) || !['manual','legacy'].includes(item.source)
                || !fields.every(field=>item[field]===null || typeof item[field]==='string')
                || !preciseTime(item.created_at) || !preciseTime(item.updated_at) || typeof item.provenance_json!=='string'
                || Object.entries(info.records[index]).some(([field,value])=>item[field]!==value))return false;
            try{const value=JSON.parse(item.provenance_json);return value && typeof value==='object' && !Array.isArray(value);}catch{return false;}
        });
    }
    // Download only original document strings already validated by the corresponding review.
    function download(raw,name) {
        if(typeof raw!=='string')throw new Error('The complete download document is unavailable.');
        const url=URL.createObjectURL(new Blob([raw],{type:'application/json;charset=utf-8'})), link=document.createElement('a');
        link.href=url;link.download=name+'.json';link.hidden=true;document.body.append(link);link.click();link.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);
    }
    function controls() {
        const busy=disposed || reading || writing;
        exportButton.disabled=busy;input.disabled=busy || uncertain;importButton.disabled=busy || uncertain || !file;
        allButton.disabled=busy || uncertain;one.querySelectorAll('input,button').forEach(control=>{control.disabled=busy || uncertain;});cancel.disabled=disposed || writing;
        legacyInput.disabled=busy || uncertain;legacyFormat.disabled=busy || uncertain;legacyButton.disabled=busy || uncertain || !legacyFile;
    }
    async function api(path,body=null,signal=null,entity='oghma-custom-transfer') {
        const response=await fetch(root.dataset.apiBase+'/'+entity+(path?'/'+path:''),{cache:'no-store',headers:{Accept:'application/json',...(body===null?{}:{'Content-Type':'application/json'})},...(body===null?{}:{method:'POST',body:JSON.stringify(body)}),...(signal?{signal}:{})});
        let value;try{value=await response.json();}catch{throw Object.assign(new Error('The transfer response could not be read.'),{status:response.status});}
        if(!response.ok)throw Object.assign(new Error(value.error || 'The transfer failed.'),{status:response.status});return value;
    }
    // Controls disabled during a request drop keyboard focus; return it to the opener or the page.
    function refocus(target=null) {
        const current=document.activeElement;
        if(current && current!==document.body && current.isConnected && !current.disabled)return;
        (target?.isConnected && !target.disabled?target:root).focus();
    }
    // Cancelling reads cannot cancel a write; generation checks retire file reads and late responses together.
    function clear() {
        if(disposed || writing)return;
        sequence++;controller?.abort();reading=false;review=null;area.innerHTML='';notice.setAttribute('role','status');notice.textContent=uncertain?'Review cleared. Previous write outcome is still unknown.':'Review cleared. No new write was requested.';controls();
    }
    async function read(kind,task,selection=null) {
        if(disposed || writing || reading || (uncertain && kind!=='export'))return;
        const generation=++sequence;controller?.abort();controller=new AbortController();const signal=controller.signal;
        const live=()=>!disposed && generation===sequence;
        const opener=document.activeElement;
        reading=true;review=null;area.innerHTML='';notice.setAttribute('role','status');notice.textContent={export:'Exporting complete native JSON…',import:'Reading and validating the native import…',remove:'Loading complete removal review…',legacy:'Converting the complete file for review…'}[kind];controls();
        try{const result=await task(signal,live);if(!live())return;
            if(kind==='export'){
                const info=nativeInfo(result.document);if(!count(result.rows) || result.rows!==info.topics.length)throw new Error('The complete export could not be verified.');
                download(result.document,'oghma-authored');notice.textContent='Complete native export download requested: '+result.rows+' rows.';
            }else if(kind==='legacy')renderConversion(result);
            else renderReview(kind,result,selection);
        }catch(error){if(live() && error.name!=='AbortError'){review=null;area.innerHTML='';notice.setAttribute('role','alert');notice.textContent=error.message;}}
        finally{if(live()){reading=false;controls();refocus(opener);}}
    }
    // Locate raw row spans after JSON validation so full-row display retains exact numeric tokens.
    function rowSpans(raw) {
        const match=/"rows"\s*:\s*\[/.exec(raw);
        if(!match)throw new Error('The complete conversion rows are unavailable.');
        const spans=[];let start=match.index+match[0].length, depth=0, quoted=false, escaped=false;
        for(let index=start;index<raw.length;index++){
            const char=raw[index];
            if(quoted){if(escaped)escaped=false;else if(char==='\\')escaped=true;else if(char==='"')quoted=false;continue;}
            if(char==='"')quoted=true;
            else if(char===']' && depth===0){if(raw.slice(start,index).trim())spans.push([start,index]);return spans;}
            else if(char==='[' || char==='{')depth++;
            else if(char===']' || char==='}')depth--;
            else if(char===',' && depth===0){spans.push([start,index]);start=index+1;}
        }
        throw new Error('The complete conversion rows are unavailable.');
    }
    function renderConversion(result) {
        const summary=result?.summary;
        if(result?.converted!==true || !summary || !['legacy_rows','unchanged','additions','review','duplicate_topics'].every(key=>count(summary[key]))
            || summary.legacy_rows>20000 || summary.legacy_rows!==summary.unchanged+summary.additions+summary.review || summary.duplicate_topics*2>summary.review
            || typeof result.document!=='string' || typeof result.review_document!=='string' || typeof result.catalog_version!=='string'
            || !/^[a-z0-9][a-z0-9._-]{0,63}$/.test(result.catalog_version))throw new Error('The complete conversion could not be verified.');
        const additions=JSON.parse(result.document), blocked=JSON.parse(result.review_document);
        const validDoc=(doc,format)=>doc && doc.format===format && doc.format_version===1 && doc.catalog_version===result.catalog_version && Array.isArray(doc.rows) && doc.rows.length<=20000
            && Object.keys(doc).every(key=>['format','format_version','catalog_version','exported_at','created_at','rows'].includes(key));
        if(!validDoc(additions,'chim-oghma-custom') || !validDoc(blocked,'chim-oghma-legacy-review') || additions.rows.length!==summary.additions || blocked.rows.length!==summary.review
            || !additions.rows.every(row=>row && topicValid(row.topic) && row.kind==='addition' && row.source==='legacy' && fields.every(field=>row[field]===null || typeof row[field]==='string'))
            || new Set(additions.rows.map(row=>row.topic)).size!==additions.rows.length
            || !blocked.rows.every(row=>row && (row.topic===null || topicValid(row.topic)) && Object.hasOwn(row,'legacy') && Array.isArray(row.reasons) && row.reasons.length && row.reasons.every(reason=>typeof reason==='string' && reason.length)))throw new Error('Conversion counts, identities or review fields are incomplete.');
        const fits=summary.additions<=MAX_ROWS && new TextEncoder().encode(result.document).length<=MAX_BYTES;
        if(result.native_import_within_limits!==fits)throw new Error('The native import limit result could not be verified.');
        const additionSpans=rowSpans(result.document), blockedSpans=rowSpans(result.review_document);
        if(additionSpans.length!==summary.additions || blockedSpans.length!==summary.review)throw new Error('The full conversion rows could not be verified.');
        const entries=[...additions.rows.map((row,index)=>({topic:row.topic,kind:'Compatible addition',raw:result.document,span:additionSpans[index]})),...blocked.rows.map((row,index)=>({topic:row.topic ?? 'Invalid or missing topic',kind:'Needs human review',reasons:row.reasons,raw:result.review_document,span:blockedSpans[index]}))];
        review={kind:'legacy',result};const current=review;let offset=0, reviewDownloaded=false;
        area.innerHTML='<section class="panel"><h2>Review Conversion</h2><p>'+summary.legacy_rows+' input rows · '+summary.unchanged+' unchanged · '+summary.additions+' compatible additions · '+summary.review+' needing human review · '+summary.duplicate_topics+' duplicate topics.</p><p>Compared with bundled catalog '+escape(result.catalog_version)+'. Conversion does not check saved conflicts or import data. Each full JSON row below preserves numeric digits.</p><ol data-legacy-rows></ol><div class="knowledge-toolbar"><button type="button" data-legacy-prev>Previous</button><span data-legacy-page></span><button type="button" data-legacy-next>Next</button></div><div class="knowledge-toolbar"><button type="button" data-legacy-additions>Download Complete Additions JSON</button><button type="button" data-legacy-review-download>Download Complete Human Review JSON</button></div><p data-legacy-download-status role="status"></p>'+(fits?'':'<p role="alert">The complete additions document exceeds native import limits. It is available for download, but cannot be imported here. No rows were omitted or applied.</p>')+'<form data-legacy-native-form><label><input type="checkbox" data-legacy-confirm>'+escape('Review only the '+summary.additions+' compatible additions for import. The '+summary.review+' human-review rows will stay excluded.')+'</label><button type="submit" class="btn-save" disabled>'+(!summary.additions?'No Compatible Additions':fits?'Review Compatible Native Import':'Native Import Limit Exceeded')+'</button></form></section>';
        const form=area.querySelector('[data-legacy-native-form]'), confirm=form.querySelector('input'), next=form.querySelector('button');
        const eligible=()=>!disposed && !reading && !writing && !uncertain && review===current && fits && summary.additions>0 && confirm.checked && (!summary.review || reviewDownloaded);
        const page=()=>{
            area.querySelector('[data-legacy-rows]').innerHTML=entries.slice(offset,offset+50).map(entry=>'<li><details><summary>'+escape(entry.topic)+' · '+entry.kind+'</summary>'+(entry.reasons?'<p>'+escape(entry.reasons.join(' · '))+'</p>':'')+'<pre>'+escape(entry.raw.slice(...entry.span).trim())+'</pre></details></li>').join('');
            area.querySelector('[data-legacy-rows]').start=offset+1;area.querySelector('[data-legacy-page]').textContent=entries.length?(offset+1)+'–'+Math.min(offset+50,entries.length)+' of '+entries.length:'No changed rows';
            area.querySelector('[data-legacy-prev]').disabled=offset===0;area.querySelector('[data-legacy-next]').disabled=offset+50>=entries.length;
        };
        area.querySelector('[data-legacy-prev]').addEventListener('click',()=>{offset=Math.max(0,offset-50);page();});area.querySelector('[data-legacy-next]').addEventListener('click',()=>{offset+=50;page();});
        area.querySelector('[data-legacy-additions]').addEventListener('click',()=>{if(disposed || review!==current)return;try{download(result.document,'oghma-converted-additions');area.querySelector('[data-legacy-download-status]').textContent='Complete additions download requested. No import was requested.';}catch(error){notice.setAttribute('role','alert');notice.textContent=error.message;}});
        area.querySelector('[data-legacy-review-download]').addEventListener('click',()=>{if(disposed || review!==current)return;try{download(result.review_document,'oghma-conversion-human-review');reviewDownloaded=true;area.querySelector('[data-legacy-download-status]').textContent='Complete human-review download requested. Keep it and your original file.';next.disabled=!eligible();}catch(error){notice.setAttribute('role','alert');notice.textContent=error.message;}});
        confirm.disabled=!fits || !summary.additions;confirm.addEventListener('change',()=>{next.disabled=!eligible();});
        form.addEventListener('submit',event=>{event.preventDefault();if(eligible())read('import',signal=>api('import/preview',{document:result.document},signal));});
        page();notice.textContent=summary.review?'Conversion complete. Download and inspect the human-review file before choosing to review compatible additions. Nothing was imported.':'Conversion complete. Nothing was imported. Review compatible additions through native validation before applying.';
    }
    function renderReview(kind,result,selection) {
        if(result?.applied!==false || !digest(result.preview_digest))throw new Error('The complete review could not be verified.');
        const removal=kind==='remove', backup=nativeInfo(result.backup);
        const info=removal?backup:nativeInfo(result.document), topics=info.topics;
        if(removal && (!selection || (selection.operation==='one' && !sameTopics(topics,[selection.topic]))))throw new Error('The removal review does not match the requested topic.');
        if(!validItems(result.items,info) || (removal?(!count(result.removed) || !result.removed || result.removed!==topics.length || !sameTopics(result.topics,topics))
            :(!count(result.inserted) || !count(result.unchanged) || result.inserted+result.unchanged!==topics.length
                || result.items.filter(item=>item.action==='insert').length!==result.inserted || result.items.filter(item=>item.action==='unchanged').length!==result.unchanged
                || !result.items.every(item=>item.action==='insert' || (item.current_timestamps && preciseTime(item.current_timestamps.created_at) && preciseTime(item.current_timestamps.updated_at))))))throw new Error('Review counts, identities or fields are incomplete. No write is available.');
        review={kind,result,topics,selection};const current=review;let offset=0, backupRequested=false;
        area.innerHTML='<section class="panel"><h2>'+ (removal?'Review Removal of Your Entries':'Review Native Import / Recovery')+'</h2><p>'+ (removal?result.removed+' of your entries will be permanently removed. Stock articles stay unchanged.':result.inserted+' new · '+result.unchanged+' unchanged. Native normalized values are shown; unchanged rows keep saved timestamps.')+'</p><p>'+escape(removal?'Backup catalog: '+backup.catalog:'File catalog: '+info.catalog+' · Current catalog: '+(result.catalog_version ?? 'Not imported'))+'</p><ol data-authored-rows></ol><div class="knowledge-toolbar"><button type="button" data-prev>Previous</button><span data-page></span><button type="button" data-next>Next</button></div><button type="button" data-backup>'+ (removal?'Download Backup (optional)':'Download Current Authored Backup')+'</button><p data-backup-status role="status"></p><form data-apply-form><label><input type="checkbox" data-confirm>'+ (removal?'I want to permanently remove these entries.':'I reviewed these normalized native entries and want to import them without replacing conflicting saved data.')+'</label><button type="submit" class="'+(removal?'btn-danger':'btn-save')+'" disabled>'+ (removal?'Remove Reviewed Authored Rows':result.inserted?'Apply Native Import':'No New Rows to Import')+'</button></form></section>';
        const form=area.querySelector('form'), confirm=form.querySelector('[data-confirm]'), apply=form.querySelector('button');
        const eligible=()=>!disposed && !reading && !writing && !uncertain && review===current && confirm.checked && (removal || result.inserted>0);
        const page=()=>{
            area.querySelector('[data-authored-rows]').innerHTML=result.items.slice(offset,offset+50).map(item=>'<li><details><summary>'+escape(item.topic)+' · '+escape(removal?'remove':item.action)+'</summary><p>'+escape(item.kind==='addition'?'Addition to supplied topic':'Custom-only topic')+' · Source: '+escape(item.source)+'</p>'+fields.map(field=>'<strong>'+escape(labels[field])+'</strong><pre>'+escape(JSON.stringify(item[field]))+'</pre>').join('')+'<strong>Provenance JSON</strong><pre>'+escape(item.provenance_json)+'</pre><p>File timestamps: '+escape(item.created_at)+' · '+escape(item.updated_at)+'</p><p>Factory checksum metadata: '+escape(item.factory_row_sha256 ?? 'Not supplied')+'</p>'+(item.current_timestamps?'<p>Saved timestamps retained: '+escape(item.current_timestamps.created_at)+' · '+escape(item.current_timestamps.updated_at)+'</p>':'')+'</details></li>').join('');
            area.querySelector('[data-authored-rows]').start=offset+1;area.querySelector('[data-page]').textContent=topics.length?(offset+1)+'–'+Math.min(offset+50,topics.length)+' of '+topics.length:'No rows';
            area.querySelector('[data-prev]').disabled=writing || offset===0;area.querySelector('[data-next]').disabled=writing || offset+50>=topics.length;
        };
        const ready=()=>{apply.disabled=!eligible();};
        area.querySelector('[data-prev]').addEventListener('click',()=>{offset=Math.max(0,offset-50);page();});area.querySelector('[data-next]').addEventListener('click',()=>{offset+=50;page();});
        area.querySelector('[data-backup]').addEventListener('click',()=>{
            if(writing || disposed)return;try{download(result.backup,removal?'oghma-authored-removal-backup':'oghma-authored-backup');backupRequested=true;area.querySelector('[data-backup-status]').textContent=removal?'Backup download requested.':'Current authored backup download requested.';ready();}catch(error){notice.setAttribute('role','alert');notice.textContent=error.message;}
        });
        confirm.disabled=!removal && !result.inserted;confirm.addEventListener('change',ready);
        form.addEventListener('submit',async event=>{
            event.preventDefault();if(!eligible())return;
            writing=true;area.querySelectorAll('button,input').forEach(control=>{control.disabled=true;});controls();notice.setAttribute('role','status');notice.textContent=removal?'Removing your reviewed entries…':'Applying reviewed native import…';
            try{
                const body=removal?{...current.selection,preview_digest:result.preview_digest}:{document:result.document,preview_digest:result.preview_digest};
                const answer=await api(removal?'remove':'import',body);if(disposed)return;
                if(answer.applied!==true || answer.preview_digest!==result.preview_digest || (removal?(answer.removed!==result.removed || !sameTopics(answer.topics,topics)):(answer.inserted!==result.inserted || answer.unchanged!==result.unchanged)))throw new Error('The write result could not be verified.');
                review=null;area.innerHTML='<p>'+escape(removal?'Removed '+answer.removed+' of your entries. If you downloaded a backup, import it here to restore them.':'Imported '+answer.inserted+' new rows; '+answer.unchanged+' saved rows stayed unchanged.')+'</p>';notice.textContent='Completed. Supplied catalog articles are unchanged.';root.focus();
            }catch(error){
                if(disposed)return;review=null;
                if(!(error.status>=400 && error.status<500)){uncertain=true;warning.hidden=false;warning.textContent='Write outcome unknown. Export or inspect your saved entries, then reload before another write.';}
                notice.setAttribute('role','alert');notice.textContent=uncertain?'No automatic retry was attempted.':error.message+' Start a fresh review before applying again.';
            }finally{writing=false;if(!disposed){controls();refocus();}}
        });
        page();notice.textContent=removal?'Check the selected rows, then confirm. Nothing has been removed yet.':'Review all normalized fields and provenance. No rows have been imported.';
        return current;
    }
    function removal(selection) {
        return read('remove',signal=>api('remove/preview',selection,signal),selection);
    }
    input.addEventListener('change',()=>{
        if(disposed || writing || uncertain)return;clear();file=input.files?.[0] ?? null;
        if(file && file.size>MAX_BYTES){file=null;notice.setAttribute('role','alert');notice.textContent='Choose a native JSON file no larger than 16 MiB.';}
        else if(file)notice.textContent='Selected '+file.name+'. Choose Review Import / Recovery to validate it.';controls();
    });
    importButton.addEventListener('click',()=>{
        if(!file)return;const selectedFile=file;
        read('import',async(signal,live)=>{
            const bytes=await selectedFile.arrayBuffer();if(!live())return;
            let raw;try{raw=new TextDecoder('utf-8',{fatal:true}).decode(bytes).replace(/^\uFEFF/,'');}catch{throw new Error('Choose UTF-8 native JSON; other encodings are not converted.');}
            // The server owns topic normalization; the original file is never rewritten here.
            nativeInfo(raw,false);return api('import/preview',{document:raw},signal);
        });
    });
    legacyInput.addEventListener('change',()=>{
        if(disposed || writing || uncertain)return;clear();legacyFile=legacyInput.files?.[0] ?? null;
        if(legacyFile && legacyFile.size>67108864){legacyFile=null;notice.setAttribute('role','alert');notice.textContent='Choose a file no larger than 64 MiB.';}
        else if(legacyFile)notice.textContent='Selected '+legacyFile.name+'. Choose the file format, then Review Conversion. No import is automatic.';controls();
    });
    legacyFormat.addEventListener('change',()=>{if(!disposed && !writing && !uncertain)clear();});
    legacyButton.addEventListener('click',()=>{
        if(!legacyFile)return;const selectedFile=legacyFile, format=legacyFormat.value;
        read('legacy',async(signal,live)=>{
            const bytes=await selectedFile.arrayBuffer();if(!live())return;
            let raw;try{raw=new TextDecoder('utf-8',{fatal:true}).decode(bytes).replace(/^\uFEFF/,'');}catch{throw new Error('Choose UTF-8 JSON or CSV; other encodings are not converted.');}
            return api('',{format,document:raw},signal,'oghma-legacy-review');
        });
    });
    one.addEventListener('submit',event=>{event.preventDefault();const topic=one.elements.namedItem('topic').value;if(!topicValid(topic)){notice.setAttribute('role','alert');notice.textContent='Use the exact canonical topic, not an alias or display name.';return;}removal({operation:'one',topic});});
    one.elements.namedItem('topic').addEventListener('input',()=>{if(!writing && !uncertain && !disposed)clear();});
    allButton.addEventListener('click',()=>removal({operation:'all'}));exportButton.addEventListener('click',()=>read('export',signal=>api('export',null,signal)));cancel.addEventListener('click',clear);
    const params=new URLSearchParams(location.search), topic=params.get('topic');
    if(params.getAll('topic').length>1 || (topic!==null && !topicValid(topic))){notice.setAttribute('role','alert');notice.textContent='Invalid topic link. Enter the exact topic of your entry before reviewing removal.';}
    else if(topic!==null)one.elements.namedItem('topic').value=topic;
    controls();
    // Links from the Oghma page: Delete (review=one&topic), Delete All Custom Entries (review=all) and Convert Older CSV
    // (legacy=1) start the same reviewed step the buttons here start; nothing is written until the review is confirmed.
    // Batch Upload is closed on ordinary navigation; Upload JSON (#import) and Convert Older CSV (#legacy) open it.
    const batch=root.querySelector('#import > .batch-upload');
    const reveal=(legacy=false)=>{const hash=location.hash;if(hash==='#import' || hash==='#legacy' || legacy)batch?.setAttribute('open','');if(hash==='#legacy' || legacy)root.querySelector('#legacy')?.setAttribute('open','');};
    reveal(params.get('legacy')==='1');
    const requested=params.getAll('review').length===1?params.get('review'):null;
    const management=root.querySelector('#remove > details');
    if(location.hash==='#remove' || requested==='all' || requested==='one')management?.setAttribute('open','');
    window.addEventListener('hashchange',()=>{
        reveal();
        if(location.hash==='#remove')management?.setAttribute('open','');
        if(['#import','#legacy','#remove'].includes(location.hash))root.querySelector(location.hash)?.scrollIntoView({block:'start'});
    });
    const reviewing=requested==='all'?removal({operation:'all'})
        :requested==='one' && topic!==null && params.getAll('topic').length===1 && topicValid(topic)?removal({operation:'one',topic}):null;
    reviewing?.then(()=>{if(!disposed && area.firstElementChild)area.scrollIntoView({block:'start'});});
})();
