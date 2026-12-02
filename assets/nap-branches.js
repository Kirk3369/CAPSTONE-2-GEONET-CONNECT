(() => {
    const script=document.currentScript;
    const csrf=script.dataset.csrf;
    const escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    let jobs=[],clusters=[],technicians=[],busy=false;
    const choices=new Map();
    function update(data,techs){jobs=data.napBranchJobs||[];clusters=data.reportClusters||[];technicians=techs||[];}
    function form(cluster){
        if(!cluster.topologyBased)return '';
        const nap=cluster.naps[0];return forNap(nap.id,nap);
    }
    function forNap(id,nap){
        const cluster=clusters.find(c=>c.topologyBased&&Number(c.naps[0].id)===Number(id));
        const job=jobs.find(j=>Number(j.nap_id)===Number(id));
        if(!cluster&&!job)return '';
        const assigned=job&&job.status!=='returned';
        const selected=choices.get(String(id))??(assigned?String(job.technician_id):'');
        if(job?.status==='completed')return `<p>Centralized branch repair completed by ${escape(job.technician_name)}. Waiting for subscriber confirmations.</p>${restoration(job)}`;
        return `<form data-nap-branch="${Number(id)}"><p><strong>Centralized NAP repair</strong><br>${escape(nap?.name||job?.nap_name||cluster?.naps[0].name)} · ${Number(cluster?.reports||job?.open_count)} affected connections${assigned?`<br>Assigned: ${escape(job.technician_name)} · ${escape(job.status.replaceAll('_',' '))}`:''}</p><label>Branch technician <select name="technician" aria-label="Technician for NAP ${Number(id)}" required><option value="">Choose a technician</option>${technicians.map(t=>`<option value="${Number(t.id)}" ${String(t.id)===selected?'selected':''}>${escape(t.full_name)}</option>`).join('')}</select></label> <button type="submit" class="btn btn-primary" ${technicians.length?'':'disabled'}>${assigned?'Reassign NAP branch':'Assign NAP branch'}</button><p data-branch-message role="status"></p></form>`;
    }
    const restoration=job=>job.restoration?`<p>Cluster restoration confirmations: <strong>${Number(job.restoration.confirmed)} / ${Number(job.restoration.required)}</strong>${job.restoration.restored?' ? Cluster restored; remaining connections confirm individually.':' ? The cluster stays down until this threshold is reached.'}</p>`:'';
    function cards(items){return items.filter(j=>j.status!=='returned').map(job=>{
        const button=(action,text)=>`<button type="button" class="btn btn-outline" data-branch-action="${action}" data-branch-job="${job.id}">${text}</button>`;
        return `<section class="event card panel" data-branch-card="${job.id}"><strong>NAP branch: ${escape(job.nap_name)} · ${escape(job.status.replaceAll('_',' '))}</strong><p>${Number(job.open_count)} open subscriber reports, managed as one repair.</p>${restoration(job)}<details><summary>Affected connections</summary><ul>${job.reports.map(r=>`<li>${escape(r.connection_id)} · ${escape(r.full_name)} · ${escape(r.status.replaceAll('_',' '))}</li>`).join('')}</ul></details><div class="subscription-request-actions">${job.status==='assigned'?button('accept','Accept branch repair')+button('decline','Decline branch'):''}${job.status==='accepted'?button('en_route','Mark branch on route'):''}${job.status==='en_route'?button('complete','Mark branch repair complete'):''}${['accepted','en_route'].includes(job.status)?button('not_completed','Cannot complete branch'):''}${job.status==='completed'?`<p>Subscribers confirm restoration individually.</p><button class="btn btn-primary" type="button" data-ticket-completion-sms="nap_branch:${job.id}">Send SMS completion</button>`:''}</div><p data-branch-message role="status"></p></section>`;
    }).join('');}
    async function send(body){
        const response=await fetch('api/nap-branches.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({...body,csrfToken:csrf})});
        const result=await response.json();if(!response.ok||!result.ok)throw new Error(result.error||'Could not update branch repair.');
        window.dispatchEvent(new Event('geonet:branch-assigned'));window.dispatchEvent(new Event('geonet:refresh-notifications'));
    }
    document.addEventListener('change',event=>{const form=event.target.closest('form[data-nap-branch]');if(form&&event.target.name==='technician')choices.set(form.dataset.napBranch,event.target.value);});
    document.addEventListener('submit',async event=>{
        const form=event.target.closest('form[data-nap-branch]');if(!form)return;event.preventDefault();if(busy)return;
        const technicianId=form.elements.technician.value;if(!technicianId)return;busy=true;
        const button=form.querySelector('button');button.disabled=true;
        try{await send({action:'assign',napId:form.dataset.napBranch,technicianId});choices.delete(form.dataset.napBranch);form.querySelector('[data-branch-message]').textContent='NAP branch assigned.';}
        catch(error){form.querySelector('[data-branch-message]').textContent=error.message;}
        finally{busy=false;button.disabled=false;}
    });
    document.addEventListener('click',async event=>{
        const button=event.target.closest('[data-branch-action]');if(!button||busy)return;
        const action=button.dataset.branchAction;let note='';
        if(['decline','not_completed'].includes(action)){note=prompt('Explain why this branch repair is being returned.');if(!note?.trim())return;}
        if(action==='complete'&&!confirm('Complete the centralized branch repair and start each subscriber’s restoration confirmation window?'))return;
        busy=true;button.disabled=true;
        try{await send({action,id:button.dataset.branchJob,note});}
        catch(error){button.closest('[data-branch-card]').querySelector('[data-branch-message]').textContent=error.message;}
        finally{busy=false;button.disabled=false;}
    });
    window.GeoNetNapBranches={update,form,forNap,cards,isBusy:()=>busy};
})();
