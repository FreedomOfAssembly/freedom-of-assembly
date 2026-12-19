jQuery(function($){
 const rows=$('#foa-sponsor-rows'), tiers=$('#foa-tier-order');
 let count=0;
 const form=$('#foa-sponsor-save');
 function sync(b){b.find('.foa-tier').each(function(){const p=$(this).find('.foa-pick'),n=p.filter(':checked').length;$(this).find('.foa-tier-toggle').prop('checked',p.length>0&&n===p.length).prop('indeterminate',n>0&&n<p.length);});}
 function refresh(){
  if(!rows.length)return;
  const groups=new Map();
  rows.children('.foa-sponsor-row').each(function(){
   const row=$(this),name=row.find('[name$="[name]"]').val().trim(),tier=row.find('[name$="[tier]"]').val().trim(),id=row.attr('data-sponsor-id');
   row.find('.foa-summary-name').text(name||'New sponsor');row.find('.foa-summary-tier').text(tier||'General');
   const img=row.find('.foa-sponsor-images .foa-media-preview img').first();
   row.find('.foa-sponsor-thumb').empty().append(img.length?img.clone():$('<span>',{class:'foa-no-image',text:'No logo'}));
   const removed=row.find('[name$="[remove]"]').prop('checked');row.toggleClass('foa-marked-remove',removed);
   if(!name||removed)return;
   if(!groups.has(tier))groups.set(tier,[]);
   groups.get(tier).push({id,name});
  });
  const order=tiers.find('input').map((_,el)=>el.value).get().filter(t=>groups.has(t));
  for(const key of groups.keys())if(!order.includes(key))order.push(key);
  tiers.empty();
  for(const tier of order){
   const div=$('<div>',{class:'foa-tier-order-row'}).append($('<input>',{type:'hidden',name:'tier_order[]',value:tier}),$('<strong>').text(tier||'General'));
   for(const [cls,label,txt] of [['foa-tier-up','Move tier up','↑'],['foa-tier-down','Move tier down','↓']])div.append($('<button>',{type:'button',class:'button '+cls,'aria-label':label,text:txt}));
   tiers.append(div);
  }
  $('.foa-mail-picks').each(function(){
   const field=$(this), type=field.attr('data-mail-type'), picks=field.find('.foa-tier-picks'), selected=new Map();
   field.find('.foa-pick').each(function(){selected.set(this.value,this.checked);});
   // Remember selections across a temporary name edit or remove/undo action.
   const remembered=field.data('foa-pick-memory')||new Map();for(const [id,checked] of selected) remembered.set(id,checked);field.data('foa-pick-memory',remembered);
   picks.empty();
   for(const tier of order){
    const div=$('<div>',{class:'foa-tier','data-tier':tier});
    div.append($('<label>').append($('<input>',{type:'checkbox',class:'foa-tier-toggle'}),' ',$('<strong>').text(tier||'General')));
    for(const sponsor of groups.get(tier)){
     const input=$('<input>',{class:'foa-pick',type:'checkbox',name:'pick['+type+'][]',value:sponsor.id}).prop('checked',remembered.get(sponsor.id)??false);
     div.append($('<div>',{class:'foa-pick-row'}).append($('<label>').append(input,' ',$('<span>').text(sponsor.name))));
    }
    picks.append(div);
   }
   sync(field);
  });
 }
 if ($.fn.sortable && rows.length) rows.sortable({handle:'.foa-drag',update:refresh});
 $(document).on('click','.foa-media-pick',function(e){e.preventDefault();if (!window.wp || typeof wp.media !== 'function') { window.alert('The WordPress Media Library could not load. Refresh this page and try again.'); return; } const b=$(this).closest('.foa-media'), f=wp.media({title:'Select image',library:{type:'image'},multiple:false});f.on('select',function(){const a=f.state().get('selection').first().toJSON();b.find('input').val(a.id).trigger('change');b.find('.foa-media-preview').empty().append($('<img>',{src:a.url,alt:a.alt||''}));refresh();});f.open();});
 $(document).on('click','.foa-media-clear',function(){const b=$(this).closest('.foa-media');b.find('input').val(0).trigger('change');b.find('.foa-media-preview').empty().append($('<span>',{class:'foa-no-image',text:'No image selected'}));refresh();});
 $(document).on('click','.foa-sponsor-edit',function(){const b=$(this),p=b.closest('.foa-sponsor-row').find('.foa-sponsor-detail'),show=p.prop('hidden');p.prop('hidden',!show);b.attr('aria-expanded',String(show)).text(show?'Close':'Edit');});
 $(document).on('click','.foa-row-up,.foa-row-down',function(){const r=$(this).closest('.foa-sponsor-row');if($(this).hasClass('foa-row-up')){if(r.prev().length)r.insertBefore(r.prev());}else if(r.next().length)r.insertAfter(r.next());refresh();this.focus();});
 $(document).on('click','.foa-tier-up,.foa-tier-down',function(){const r=$(this).closest('.foa-tier-order-row'),tier=r.find('input').val(),up=$(this).hasClass('foa-tier-up');if(up){if(r.prev().length)r.insertBefore(r.prev());}else if(r.next().length)r.insertAfter(r.next());refresh();tiers.children().filter((_,el)=>$(el).find('input').val()===tier).find(up?'.foa-tier-up':'.foa-tier-down').trigger('focus');});
 $('#foa-add-sponsor').on('click',function(){const template=document.querySelector('#foa-new-sponsor-template');const id='new_'+Date.now().toString(36)+'_'+(++count);const row=$(template.innerHTML.replaceAll('__ID__',id)).appendTo(rows);row.find('[name$="[name]"]').trigger('focus');refresh();});
 rows.on('input change','input',refresh);
 $(document).on('click','.foa-all,.foa-none',function(){const b=$(this).closest('fieldset');b.find('.foa-pick').prop('checked',$(this).hasClass('foa-all'));sync(b);});
 $(document).on('change','.foa-tier-toggle',function(){$(this).closest('.foa-tier').find('.foa-pick').prop('checked',this.checked);sync($(this).closest('fieldset'));});
 $(document).on('change','.foa-pick',function(){sync($(this).closest('fieldset'));});
 function display(){ $('#foa-carousel-controls').prop('hidden',form.find('[name="layout"]').val()!=='carousel');}
 form.on('change','[name="layout"]',display);display();refresh();
});
