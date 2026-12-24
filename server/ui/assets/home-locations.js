/** Reads only shared locations and player locations in Home's selected playthrough. */
(() => {
    'use strict';
    if (window.ChimEditorRedirecting) return;
    const root=document.querySelector('.home-page');if(!root)return;
    const button=root.querySelector('[data-home-locations]'), notice=root.querySelector('[data-home-location-status]'), count=root.querySelector('[data-location-count]');
    const escape=value=>String(value ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const uuid=value=>typeof value==='string' && /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/.test(value);
    const id=value=>typeof value==='string' && /^[1-9][0-9]{0,18}$/.test(value) && BigInt(value)<=9223372036854775807n;
    let disposed=false, selected=undefined, epoch=0, controller=null, retire=null, countKnown=false;
    const validCounts=(value,scope)=>value && value.scope===(scope===null?'shared':'playthrough_visible') && value.playthrough_id===scope && Number.isSafeInteger(value.total) && value.total>=0;
    const api=async(scope,path='',page=null,signal)=>{
        const query=new URLSearchParams(scope===null?{}:{playthrough:scope});
        if(page){query.set('limit','50');query.set('offset',String(page.offset));}
        const response=await fetch(root.dataset.apiBase+'/location-catalog'+path+(query.size?'?'+query:''),{signal,cache:'no-store',headers:{Accept:'application/json'}});
        const value=await response.json();
        if(!response.ok)throw new Error(value.error || 'Locations could not be loaded.');return value;
    };
    const countText=value=>value.total+' recorded locations';
    // The donor card shows the count with its scope beneath; a problem keeps the card usable as the retry path.
    const showCount=(value,scope)=>{button.removeAttribute('data-state');count.textContent=String(value.total);notice.textContent=scope===null?'Shared catalog only':'Shared catalog and this playthrough’s player locations';};
    const showProblem=text=>{button.dataset.state='error';count.textContent='–';notice.textContent=text;};
    const unavailable=()=>{
        epoch++;controller?.abort();retire?.();selected=undefined;button.disabled=true;showProblem('Location scope unavailable. Refresh Home to retry.');
    };
    // Home resolves its timeline once; changing that scope retires every old count and dialog read.
    const select=scope=>{
        if(disposed)return;if(scope!==null && !uuid(scope)){unavailable();return;}
        const token=++epoch;controller?.abort();retire?.();selected=scope;countKnown=false;controller=new AbortController();button.disabled=false;button.removeAttribute('data-state');count.textContent='–';notice.textContent='Loading location count…';
        api(scope,'/status',null,controller.signal).then(value=>{
            if(disposed || token!==epoch)return;
            if(!validCounts(value,scope))throw new Error('Location counts could not be verified.');countKnown=true;showCount(value,scope);
        }).catch(error=>{if(!disposed && token===epoch && error.name!=='AbortError')showProblem('Location count unavailable. Open to retry.');});
    };
    window.ChimHomeLocations={select,unavailable};
    window.addEventListener('pagehide',event=>{if(!event.persisted){disposed=true;epoch++;controller?.abort();retire?.();}});
    button.addEventListener('click',()=>{
        if(disposed || selected===undefined || retire)return;
        const scope=selected, token=++epoch;controller?.abort();
        const dialog=document.createElement('dialog');dialog.className='home-locations-dialog home-catalog-dialog';dialog.setAttribute('aria-labelledby','home-locations-heading');
        dialog.innerHTML='<header class="chim-dialog-head"><h2 id="home-locations-heading">Recorded Locations</h2><button type="button" class="home-close chim-dialog-close" data-close aria-label="Close">&times;</button></header><p data-scope></p><p data-counts></p><nav class="home-pager" aria-label="Location pages"><p data-status role="status">Loading…</p><button type="button" data-prev disabled>Previous</button><button type="button" data-next disabled>Next</button></nav><div class="home-mods-table" tabindex="0" role="region" aria-label="Recorded locations"><table><thead><tr><th scope="col">Name</th><th scope="col">Kind</th><th scope="col">Form ID or catalog ID</th></tr></thead><tbody></tbody></table></div><footer class="chim-dialog-foot"><button type="button" data-refresh disabled>Refresh</button><button type="button" class="btn-cancel" data-close>Close</button></footer>';
        dialog.querySelector('[data-scope]').textContent=scope===null?'Game locations. No save is playing, so locations you made are not listed.':'Game locations and the locations you made in this playthrough.';
        document.body.append(dialog);
        let closed=false, reading=false, offset=0, total=0, sequence=0, readController=null;
        const previous=dialog.querySelector('[data-prev]'),next=dialog.querySelector('[data-next]'),refresh=dialog.querySelector('[data-refresh]'),status=dialog.querySelector('[data-status]');
        const current=()=>!disposed && !closed && token===epoch;
        const controls=()=>{previous.disabled=reading || offset===0;next.disabled=reading || offset+50>=total;refresh.disabled=reading;previous.hidden=next.hidden=total<=50;};
        const close=()=>{
            if(closed)return;closed=true;sequence++;readController?.abort();dialog.close();dialog.remove();retire=null;
            if(!disposed && token===epoch){if(!countKnown)showProblem('Location count not loaded. Open to retry.');button.focus();}
        };
        retire=close;dialog.querySelectorAll('[data-close]').forEach(button=>button.addEventListener('click',close));dialog.addEventListener('cancel',event=>{event.preventDefault();close();});
        // Donor modals close on an outside click; a click inside the panel never does.
        dialog.addEventListener('click',event=>{
            const box=dialog.getBoundingClientRect();
            if(event.target===dialog && (event.clientX<box.left || event.clientX>box.right || event.clientY<box.top || event.clientY>box.bottom))close();
        });
        const load=async requested=>{
            if(!current() || reading)return;
            const generation=++sequence;reading=true;readController?.abort();readController=new AbortController();controls();status.textContent='Loading recorded locations…';
            try{
                for(let attempt=0;attempt<2;attempt++){
                    const value=await api(scope,'',{offset:requested},readController.signal);if(!current() || generation!==sequence)return;
                    if(!validCounts(value,scope) || value.limit!==50 || value.offset!==requested || !Array.isArray(value.items) || value.items.length!==Math.min(50,Math.max(0,value.total-requested)))throw new Error('The complete location page could not be verified.');
                    if(value.total>0 && requested>=value.total){if(attempt)throw new Error('The location catalog changed. Refresh to restart.');requested=Math.floor((value.total-1)/50)*50;continue;}
                    const keys=new Set();
                    for(const item of value.items){
                        if(!item || !id(item.location_id) || keys.has(item.location_id) || typeof item.name!=='string' || !['game','curated','player'].includes(item.kind)
                            || (item.kind==='player'?(scope===null || item.playthrough_id!==scope):item.playthrough_id!==null)
                            || (item.kind==='game'?(typeof item.plugin!=='string' || !item.plugin || typeof item.baseid!=='string' || !/^[0-9A-F]{8}$/.test(item.baseid)):(item.plugin!==null || item.baseid!==null)))throw new Error('Location identity or ownership metadata is inconsistent. No partial page is shown.');
                        keys.add(item.location_id);
                    }
                    dialog.querySelector('tbody').innerHTML=value.items.map(item=>'<tr><td>'+escape(item.name)+'</td><td>'+escape({game:'Game',curated:'Curated',player:'Player'}[item.kind])+'</td><td>'+escape(item.kind==='game'?item.plugin+' / '+item.baseid:'Catalog #'+item.location_id)+'</td></tr>').join('');
                    offset=value.total?requested:0;total=value.total;countKnown=true;dialog.querySelector('[data-counts]').textContent=countText(value,scope);showCount(value,scope);
                    status.textContent=total>50?(offset+1)+'–'+(offset+value.items.length)+' of '+total:'';
                    // An empty catalog shows one line instead of a count, an empty table and a status.
                    dialog.querySelector('.home-mods-table').hidden=total===0;if(!total)dialog.querySelector('[data-counts]').textContent='No recorded locations yet.';return;
                }
            }catch(error){if(current() && generation===sequence && error.name!=='AbortError')status.textContent=error.message+' Previous results are kept. Refresh to retry.';}
            finally{if(current() && generation===sequence){reading=false;controls();}}
        };
        previous.addEventListener('click',()=>{if(offset>0)load(Math.max(0,offset-50));});next.addEventListener('click',()=>{if(offset+50<total)load(offset+50);});refresh.addEventListener('click',()=>load(0));
        dialog.showModal();dialog.querySelector('[data-close]').focus();load(0);
    });
})();
