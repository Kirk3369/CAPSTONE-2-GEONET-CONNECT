(() => {
    const form=document.getElementById('restorationSettingsForm');
    const status=document.getElementById('restorationSettingsStatus');
    form.addEventListener('submit',async event=>{
        event.preventDefault();const button=form.querySelector('[type=submit]');button.disabled=true;status.textContent='Saving...';
        try {
            const response=await fetch('api/settings.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
                body:JSON.stringify({action:'save_restoration',minutes:form.elements.minutes.value,csrfToken:document.getElementById('profileCsrfToken').value})});
            const data=await response.json();
            if(!response.ok||!data.ok)throw new Error(data.error||'Could not save the confirmation window.');
            form.elements.minutes.value=data.settings.minutes;status.textContent=data.message;
        }catch(error){status.textContent=error.message;}
        finally{button.disabled=false;}
    });
})();
