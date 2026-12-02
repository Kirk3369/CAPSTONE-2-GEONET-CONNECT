(() => {
    const csrfToken=document.currentScript.dataset.ticketSmsCsrf;
    const dialog=document.createElement('dialog');
    dialog.className='ticket-sms-dialog';
    dialog.setAttribute('aria-labelledby','ticketSmsTitle');
    dialog.innerHTML='<h3 id="ticketSmsTitle">Send completion SMS</h3><p data-ticket-sms-mode></p><div data-ticket-sms-preview></div><p data-ticket-sms-feedback role="status" aria-live="polite"></p><div class="ticket-sms-actions"><button class="btn btn-primary" type="button" data-ticket-sms-send disabled>Send SMS</button><button class="btn btn-outline" type="button" data-ticket-sms-close>Close</button></div>';
    document.body.appendChild(dialog);
    const preview=dialog.querySelector('[data-ticket-sms-preview]');
    const feedback=dialog.querySelector('[data-ticket-sms-feedback]');
    const send=dialog.querySelector('[data-ticket-sms-send]');
    const close=dialog.querySelector('[data-ticket-sms-close]');
    let data=null,item=null,key=null,busy=false,trigger=null;
    const labels={ready:'Ready',logged:'Logged in mock mode',queued:'Queued with SMSGate',failed:'Failed; you can retry',unknown:'Unknown; ask the administrator to check SMSGate',processing:'Processing; ask the administrator to check SMSGate',invalid:'No valid registered mobile number'};
    async function request(body) {
        const response=await fetch('api/completion-sms.php',body?{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({...body,csrfToken})}:{credentials:'same-origin'});
        const result=await response.json();
        if(!response.ok||!result.ok)throw new Error(result.error||'Could not load completion SMS.');
        return result;
    }
    function render() {
        item=data.assignments.find(row=>row.key===key);
        preview.replaceChildren();
        dialog.querySelector('[data-ticket-sms-mode]').textContent=!data.enabled?'SMS is disabled in administrator Settings.':data.mock?'Mock mode: this records the message without sending carrier SMS.':'Live mode: this sends SMS using the gateway SIM. Queued does not mean delivered.';
        send.textContent=data.mock?'Log SMS (mock)':'Send SMS';
        send.disabled=!data.enabled||!item?.canSend;
        if(!item){feedback.textContent='This assignment is no longer eligible for a completion SMS. Refresh the assigned tickets.';return;}
        const message=document.createElement('p');message.className='ticket-sms-message';message.textContent=item.message;
        const recipients=document.createElement('ul');
        for(const recipient of item.recipients){
            const row=document.createElement('li');row.textContent=recipient.name+' ('+recipient.phone+') — '+(labels[recipient.status]||recipient.status)+(recipient.note?' / '+recipient.note:'');recipients.appendChild(row);
        }
        preview.append(message,recipients);
    }
    document.addEventListener('click',async event=>{
        const button=event.target.closest('[data-ticket-completion-sms]');
        if(!button||busy||dialog.open)return;
        trigger=button;key=button.dataset.ticketCompletionSms;data=null;item=null;send.disabled=true;
        send.textContent='Send SMS';dialog.querySelector('[data-ticket-sms-mode]').textContent='';
        preview.replaceChildren();feedback.textContent='Loading completion message…';dialog.showModal();busy=true;
        try{data=await request();feedback.textContent='';render();}
        catch(error){feedback.textContent=error.message;}
        finally{busy=false;}
    });
    send.addEventListener('click',async()=>{
        if(busy||!data?.enabled||!item?.canSend)return;
        busy=true;send.disabled=true;close.disabled=true;feedback.textContent='Submitting completion SMS…';
        try {
            data=await request({key:item.key,revision:item.revision,expectedMock:data.mock});
            render();
            feedback.textContent=data.results.length?'Request processed. Review the recipient status above.':'No new SMS was submitted. Review the current recipient status.';
        }catch(error){feedback.textContent=error.message+' Close and reopen the preview to check its current status.';}
        finally{busy=false;close.disabled=false;}
    });
    close.addEventListener('click',()=>{if(!busy)dialog.close();});
    dialog.addEventListener('cancel',event=>{if(busy)event.preventDefault();});
    dialog.addEventListener('close',()=>{if(trigger?.isConnected)trigger.focus();});
})();
