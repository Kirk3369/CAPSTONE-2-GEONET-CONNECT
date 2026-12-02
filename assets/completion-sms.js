(() => {
    const app=document.getElementById('completionSmsApp'), list=document.getElementById('completionList');
    const feedback=document.getElementById('completionFeedback');
    let data=null, busy=false;
    const escape=value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const statuses={ready:'Ready',invalid:'Invalid mobile number',logged:'Logged in mock mode',queued:'Queued with SMSGate',failed:'Failed — eligible to retry',unknown:'Unknown — ask admin to check SMSGate',processing:'Processing — ask admin to check SMSGate'};
    async function load(body) {
        const response=await fetch('api/completion-sms.php',body?{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({...body,csrfToken:app.dataset.csrf})}:{credentials:'same-origin'});
        const result=await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error||'Could not load completion SMS.');
        data=result;
        document.getElementById('completionMode').textContent=!data.enabled?'SMS is disabled. Ask the administrator to enable it.':data.mock?'Mock mode: messages are recorded without sending SMS.':'Live mode: sending uses the gateway SIM and its SMS allowance. Queued does not mean delivered.';
        list.innerHTML=data.assignments.map(item=>`<article class="card panel announcement-card"><h3>${escape(item.reference)} · ${escape(item.kind)}</h3><p class="announcement-body">${escape(item.message)}</p><ul>${item.recipients.map(recipient=>`<li>${escape(recipient.name)} (${escape(recipient.phone)}) — ${escape(statuses[recipient.status]||recipient.status)}${recipient.note?'<p class="side-meta">'+escape(recipient.note)+'</p>':''}</li>`).join('')}</ul><button type="button" class="btn btn-primary" data-send="${escape(item.key)}" ${!data.enabled||!item.canSend?'disabled':''}>${data.mock?'Log completion SMS (mock)':'Send completion SMS'}</button></article>`).join('')||'<p class="side-meta">No completed assignments with subscriber recipients are available. Repair notices are available while awaiting subscriber confirmation.</p>';
    }
    async function refresh() {
        if(busy)return;busy=true;feedback.textContent='';
        try { await load(); } catch(error) {feedback.textContent=error.message;}
        finally {busy=false;list.setAttribute('aria-busy','false');}
    }
    document.getElementById('refreshCompletion').addEventListener('click',refresh);
    list.addEventListener('click',async event=>{
        const button=event.target.closest('[data-send]');if(!button||busy||!data)return;
        const item=data.assignments.find(row=>row.key===button.dataset.send);if(!item)return;
        if(!data.mock&&!window.confirm('Send this completion SMS to the listed recipients using the gateway SIM?'))return;
        busy=true;button.disabled=true;feedback.textContent='Submitting completion SMS…';
        try {
            await load({key:item.key,revision:item.revision,expectedMock:data.mock});
            feedback.textContent=data.results.length?'Request processed. Review the recipient statuses below.':'No new messages were submitted. Review the current recipient statuses.';
        } catch(error) { feedback.textContent=error.message; }
        finally {busy=false;}
    });
    refresh();
})();
