(()=>{
 const search=document.querySelector('#foa-find-place');
 if(search)search.oninput=()=>document.querySelectorAll('.foa-places>div').forEach(row=>row.hidden=!row.textContent.toLowerCase().includes(search.value.toLowerCase()));
 const remove=document.querySelector('#foa-place-fields button[value="remove"]');
 if(remove)remove.onclick=()=>confirm('Remove this venue from the library? Existing events keep their location.');
 document.querySelectorAll('.foa-policy').forEach(panel=>{
  const mode=panel.querySelector('select'),options=panel.querySelector('.foa-ticket-options');
  if(options){const show=()=>options.hidden=mode.value!=='ticket';mode.addEventListener('change',show);show()}
 });
 const apply=document.querySelector('#foa-use-place');
 if(apply)apply.onclick=()=>{
  const f=apply.form,option=f.elements.pick_place.selectedOptions[0],status=document.querySelector('#foa-place-result');
  if(!option.dataset.place){status.textContent='Choose a venue first.';return}
  const v=JSON.parse(option.dataset.place);
  if(!v.maps_url)v.maps_url='https://www.google.com/maps/search/?api=1&query='+encodeURIComponent([v.venue,v.address].filter(Boolean).join(', '));
  for(const key of ['venue','address','maps_url','maps_embed_url']){
   const el=f.elements.namedItem(key);el.value=v[key];el.dispatchEvent(new Event('input',{bubbles:true}))
  }
  status.textContent='Location copied. Save event settings to keep it.';
 };
 const active=document.querySelector('.foa-onboarding .foa-workflow-steps .button-primary');
 if(active)active.parentElement.scrollLeft=Math.max(0,active.offsetLeft-active.parentElement.offsetLeft-16);
})();
