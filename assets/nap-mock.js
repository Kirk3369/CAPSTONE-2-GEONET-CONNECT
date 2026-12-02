(() => {
 const toggle=document.getElementById('napMockToggle'),controls=document.getElementById('napMockControls'),select=document.getElementById('napMockNap'),status=document.getElementById('napMockStatus');
 const down=document.getElementById('napMockDown'),restore=document.getElementById('napMockRestore'),reset=document.getElementById('napMockReset');let current=null,busy=false;
 const settingsStatus=document.getElementById('napMockSettingsStatus');
 function setStatus(text){status.textContent=text;settingsStatus.textContent=text;}
 const escape=v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
 function render(data){
  current=data;const mock=data.napMock||{enabled:false};toggle.checked=mock.enabled;controls.hidden=!mock.enabled;
  document.getElementById('toggleMapEditor').disabled=mock.enabled&&!mock.fullSystem;
  const selected=select.value;select.innerHTML=(data.napTopology||[]).map(n=>`<option value="${Number(n.id)}">${escape(n.name)}</option>`).join('');if([...select.options].some(o=>o.value===selected))select.value=selected;
  down.disabled=busy||!select.value;restore.disabled=busy||!select.value;reset.disabled=busy;
  if(!busy)setStatus(mock.enabled?`${mock.fullSystem?'SYSTEM MOCK MODE':'MOCK MODE'}: ${Number(mock.subscribersAdded)} temporary test subscribers. ${Number(mock.downNapIds.length)} NAP(s) have a simulated outage. Live records are unchanged.`:'Mock mode is off. Live data is displayed.');
 }
 async function update(action){
  if(busy)return;busy=true;toggle.disabled=true;down.disabled=true;restore.disabled=true;reset.disabled=true;setStatus('Updating mock network...');
  try{
   const response=await fetch('api/nap-mock.php',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},body:JSON.stringify({action,enabled:toggle.checked,napId:select.value,csrfToken:document.getElementById('profileCsrfToken').value})});
   const data=await response.json();if(!response.ok||!data.ok)throw new Error(data.error||'Could not update mock mode.');
   if(data.reload){location.reload();return;}
   busy=false;window.dispatchEvent(new CustomEvent('geonet:mock-network',{detail:{data,action}}));
  }catch(error){busy=false;if(current)render(current);setStatus(error.message);}
  finally{busy=false;toggle.disabled=false;down.disabled=!select.value;restore.disabled=!select.value;reset.disabled=false;}
 }
 toggle.addEventListener('change',()=>update('toggle'));down.addEventListener('click',()=>update('down'));restore.addEventListener('click',()=>update('restore'));reset.addEventListener('click',()=>update('reset'));
 window.GeoNetNapMock={render,popup(s){return `<div class="request-map-popup"><strong>${escape(s.name)}</strong><span>${escape(s.id)} — ${escape(s.status)}</span><span>${escape(s.napBox||'No NAP assigned')}${s.mock?' / test slot '+Number(s.mockSlot):''}</span><span>Mock map preview. No live connection status or SMS report is changed.</span></div>`;}};
})();
