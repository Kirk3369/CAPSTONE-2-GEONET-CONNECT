(() => {
 const bar=document.getElementById('systemMockBar');document.body.prepend(bar);
 const account=document.getElementById('systemMockAccount'),feedback=document.getElementById('systemMockFeedback');let busy=false;
 async function action(value){if(busy)return;busy=true;bar.querySelectorAll('button,select').forEach(e=>e.disabled=true);feedback.textContent=value==='stop'?'Discarding mock changes...':'Opening test account...';
  try{
   if(value==='switch'){const pending=[];window.dispatchEvent(new CustomEvent('geonet:mock-leaving',{detail:{waitUntil:promise=>pending.push(promise)}}));await Promise.all(pending);}
   const response=await fetch('api/system-mock.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({action:value,userId:account.value,csrfToken:bar.dataset.csrf})});const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Could not change mock view.');const target=new URL(data.redirect,location.href);
   if(value==='stop'&&target.origin===location.origin&&target.pathname===location.pathname&&target.search===location.search){
    history.replaceState(null,'',target.href);location.reload();
   }else location.assign(target.href);
  }
  catch(error){feedback.textContent=error.message;busy=false;bar.querySelectorAll('button,select').forEach(e=>e.disabled=false);}
 }
 document.getElementById('systemMockSwitch').addEventListener('click',()=>action('switch'));document.getElementById('systemMockExit').addEventListener('click',()=>action('stop'));
})();
