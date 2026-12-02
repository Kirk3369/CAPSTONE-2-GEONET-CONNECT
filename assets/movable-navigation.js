/* Per-account menu ordering, shared by all portals. */
(() => {
 const account=document.currentScript?.dataset.account;
 const nav=document.querySelector('.app .sidebar .nav');
 if(!account||!nav)return;
 const items=[...nav.querySelectorAll(':scope > .nav-item')], defaults=[...items];
 const key='geonet.navigation-order.'+account;
 const id=item=>{const url=new URL(item.getAttribute('href'),location.href);return url.hash||url.pathname.split('/').pop();};
 let saved=[],drag=null;
 try {const value=JSON.parse(localStorage.getItem(key));if(Array.isArray(value))saved=value.filter(v=>typeof v==='string');localStorage.removeItem('geonet.navigation-position.'+account);}catch(_){}
 const rank=item=>saved.includes(id(item))?saved.indexOf(id(item)):saved.length+items.indexOf(item);
 [...items].sort((a,b)=>rank(a)-rank(b)).forEach(item=>nav.append(item));
 const status=document.createElement('span');status.className='sr-only';status.setAttribute('role','status');nav.after(status);
 function save(item){const current=[...nav.children].map(id);saved=[...current,...saved.filter(v=>!current.includes(v))];try{localStorage.setItem(key,JSON.stringify(saved));}catch(_){} status.textContent=item.dataset.menuLabel+' moved to position '+([...nav.children].indexOf(item)+1);}
 items.forEach(item=>{
  item.dataset.menuLabel=item.textContent.trim();
  const handle=document.createElement('span');handle.className='navigation-item-handle';handle.textContent='';item.setAttribute('aria-label',item.dataset.menuLabel);handle.tabIndex=0;handle.setAttribute('role','button');handle.setAttribute('aria-label','Move '+item.dataset.menuLabel+'. Drag or use arrow keys.');handle.title='Drag to reorder, or use arrow keys';item.append(handle);
  handle.addEventListener('keydown',event=>{
   if(['Enter',' '].includes(event.key)){event.preventDefault();event.stopPropagation();return;}
   if(!['ArrowUp','ArrowDown','ArrowLeft','ArrowRight'].includes(event.key))return;
   event.preventDefault();event.stopPropagation();
   const previous=['ArrowUp','ArrowLeft'].includes(event.key),neighbor=previous?item.previousElementSibling:item.nextElementSibling;
   if(!neighbor)return;
   if(previous)nav.insertBefore(item,neighbor);else nav.insertBefore(neighbor,item);
   handle.focus();save(item);
  });
  handle.addEventListener('pointerdown',event=>{
   if(!event.isPrimary||event.button!==0)return;
   event.preventDefault();event.stopPropagation();drag={item,handle,pointer:event.pointerId,x:event.clientX,y:event.clientY,moved:false};handle.setPointerCapture(event.pointerId);
  });
 });
 // Document listeners continue tracking even when DOM reordering releases capture.
 document.addEventListener('pointermove',event=>{
  if(!drag||drag.pointer!==event.pointerId)return;
  if(!drag.moved&&Math.hypot(event.clientX-drag.x,event.clientY-drag.y)<5)return;
  drag.moved=true;drag.item.classList.add('navigation-item-dragging');
  const horizontal=getComputedStyle(nav).flexDirection==='row',box=nav.getBoundingClientRect();
  if(horizontal){if(event.clientX<box.left+40)nav.scrollLeft-=24;if(event.clientX>box.right-40)nav.scrollLeft+=24;}
  else{const sidebar=nav.closest('.sidebar'),bounds=sidebar.getBoundingClientRect();if(event.clientY<bounds.top+50)sidebar.scrollTop-=24;if(event.clientY>bounds.bottom-50)sidebar.scrollTop+=24;}
  const target=[...nav.children].find(item=>{if(item===drag.item)return false;const r=item.getBoundingClientRect();return event.clientX>=r.left&&event.clientX<=r.right&&event.clientY>=r.top&&event.clientY<=r.bottom;});
  if(!target)return;
  const r=target.getBoundingClientRect(),after=horizontal?event.clientX>r.left+r.width/2:event.clientY>r.top+r.height/2;
  nav.insertBefore(drag.item,after?target.nextSibling:target);
  drag.handle.setPointerCapture(event.pointerId);
 });
 function finish(event){if(!drag||event.pointerId!==drag.pointer)return;const item=drag.item,moved=drag.moved;drag=null;item.classList.remove('navigation-item-dragging');if(moved)save(item);}
 document.addEventListener('pointerup',finish);document.addEventListener('pointercancel',finish);
 nav.addEventListener('click',event=>{if(event.target.closest('.navigation-item-handle')){event.preventDefault();event.stopImmediatePropagation();}},true);
 const reset=document.createElement('button');reset.type='button';reset.className='navigation-order-reset';reset.textContent='Reset menu order';reset.addEventListener('click',()=>{defaults.forEach(item=>nav.append(item));saved=[];try{localStorage.removeItem(key);}catch(_){}status.textContent='Default menu order restored.';});nav.after(reset);
})();
