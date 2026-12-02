<?php if(geonet_system_mock_enabled()): ?>
<script>
(() => {
 const token=<?php echo json_encode($_SESSION['system_mock']['nonce']); ?>;
 const original=window.fetch.bind(window);
 window.fetch=(input,options={})=>{
  const url=new URL(input instanceof Request?input.url:input,location.href);
  if(url.origin===location.origin&&url.pathname.includes('/api/')){
   const headers=new Headers(options.headers||(input instanceof Request?input.headers:{}));headers.set('X-Geonet-Mock',token);
   return original(input,{...options,headers});
  }
  return original(input,options);
 };
 document.addEventListener('submit',event=>{
  const form=event.target;if(!(form instanceof HTMLFormElement))return;
  if(new URL(form.action||location.href,location.href).origin!==location.origin)return;
  let input=form.querySelector('[name="_geonet_mock_context"]');if(!input){input=document.createElement('input');input.type='hidden';input.name='_geonet_mock_context';form.appendChild(input);}input.value=token;
 },true);
})();
</script>
<?php endif; ?>
