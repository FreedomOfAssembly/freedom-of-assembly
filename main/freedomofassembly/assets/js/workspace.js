(function(){'use strict';
function init(){
 const initialize=(fn)=>{try{fn();}catch(error){console.error('Freedom of Assembly: '+fn.name,error);}};
 [initDashboard,initEventEditor,initSettingsTabs,initEmailEditor,initHubBuilder,initCatalogFilters,initGuideSearch].forEach(initialize);
 if(window.FOAStarter){initialize(initStarter);new MutationObserver(records=>{if(records.some(r=>[...r.addedNodes].some(n=>n.nodeType===1&&(n.matches('.foa-media-pick,.foa-choose-logo,.freedomofassembly-select-logo')||n.querySelector('.foa-media-pick,.foa-choose-logo,.freedomofassembly-select-logo')))))initialize(initStarter);}).observe(document.getElementById('wpbody-content')||document.body,{childList:true,subtree:true});}
 const nav=document.querySelector('.foa-workspace'); if(!nav)return;
 const forms=[...document.querySelectorAll('#wpbody-content form')].filter(f=>f.method.toLowerCase()==='post');
 const ignore=new Set(['foa_settings_tab','foa_continue_page','foa_continue_event','foa_continue_step','foa_guide_step','foa_guide_next','_wpnonce','_wp_http_referer','freedomofassembly_field_compliance_confirmed','action','event_id']);
 // Compare persistent values, not click events or transient controls. Editor values
 // are read directly without writing to the textarea during background polling.
 const fields=f=>f.elements.namedItem('action')?.value==='freedomofassembly_send_test_email'?[]:[...f.elements].filter(e=>e.name&&!ignore.has(e.name)&&!e.readOnly&&!['submit','button','reset','image'].includes(e.type));
 const value=e=>{
  if(e.type==='checkbox'||e.type==='radio')return e.checked;
  if(e.type==='file')return [...e.files].map(x=>[x.name,x.size,x.lastModified]);
  if(e.multiple&&e.options)return [...e.selectedOptions].map(x=>x.value);
  const ed=e.tagName==='TEXTAREA'&&e.id&&window.tinymce?.get(e.id);
  return ed&&ed.initialized&&!ed.isHidden()?ed.getContent():e.value;
 };
 const snap=f=>fields(f).map(e=>[e.name,value(e),e.disabled]);
 const baseline=new Map(forms.map(f=>[f,snap(f)]));let leaving=false;
 // TinyMCE can normalize initial HTML after window.load. Update only the
 // baseline for that specific editor; never discard edits in other fields.
 if(window.jQuery)jQuery(document).on('tinymce-editor-init',(_,ed)=>{
  const el=document.getElementById(ed.id),f=el?.form,base=baseline.get(f);if(!base)return;
  const field=base.find(row=>row[0]===el.name);
  if(field&&!ed.isDirty())field[1]=value(el);
 });
 const dirty=()=>forms.filter(f=>JSON.stringify(snap(f))!==JSON.stringify(baseline.get(f)));
 const indicator=document.createElement('span');indicator.className='foa-dirty-indicator';indicator.setAttribute('aria-live','polite');indicator.hidden=true;nav.append(indicator);
 const update=()=>{const changed=dirty();indicator.hidden=!changed.length;indicator.textContent=changed.length?'Unsaved changes':'';document.querySelectorAll('.foa-save-state').forEach(el=>{const pending=changed.includes(el.closest('form'));const message=pending?'Unsaved changes':'Saved settings';if(el.textContent!==message)el.textContent=message;el.classList.toggle('is-dirty',pending);});};
 document.addEventListener('input',update);document.addEventListener('change',update);setInterval(update,500);
 window.addEventListener('beforeunload',e=>{if(!leaving&&dirty().length){e.preventDefault();e.returnValue='';}});
 window.addEventListener('pageshow',e=>{if(e.persisted)leaving=false;});
 document.addEventListener('submit',e=>{
  if(!forms.includes(e.target)||e.defaultPrevented)return;
  const others=dirty().filter(f=>f!==e.target);
  if(others.length){
   e.preventDefault(); if(document.querySelector('#foa-unsaved-dialog'))return;
   const form=e.target, submitter=e.submitter, d=document.createElement('dialog');d.id='foa-unsaved-dialog';d.innerHTML='<h2>Unsaved changes</h2><p>Other forms contain unsaved settings. Continue without saving them?</p><p><button type="button" class="button button-primary" data-discard>Continue without saving</button> <button type="button" class="button" data-cancel>Cancel</button></p>';document.body.append(d);
   d.addEventListener('close',()=>d.remove());d.querySelector('[data-cancel]').onclick=()=>d.close();d.querySelector('[data-discard]').onclick=()=>{others.forEach(f=>baseline.set(f,snap(f)));d.close();form.requestSubmit(submitter||undefined);};d.showModal();return;
  }
  if(window.tinymce)window.tinymce.triggerSave();
  leaving=true;
  setTimeout(()=>{if(e.defaultPrevented)leaving=false;},0);
 });
 function navigate(url){
  const anchor=document.createElement('a');anchor.href=url.href;anchor.hidden=true;document.body.append(anchor);anchor.click();anchor.remove();
 }
 document.querySelectorAll('form.freedomofassembly-event-selector select[name=event_id],form.foa-event-selector select[name=event_id]').forEach(select=>{
  const original=select.value;select.dataset.original=original;select.removeAttribute('onchange');
  select.addEventListener('change',()=>{const form=select.form;const url=new URL(form.action||location.href,location.href);url.search='';new FormData(form).forEach((v,k)=>url.searchParams.append(k,v));navigate(url);});
 });
 const safe=new Set(['freedomofassembly_save_event','freedomofassembly_save_email_settings','foa_sponsors','foa_event_media','foa_hub']);
 const continuable=new Set(['freedomofassembly_save_event','freedomofassembly_save_email_settings','foa_sponsors']);
 const destinations=new Set(['freedomofassembly','freedomofassembly-event','freedomofassembly-invitees','foa-sponsors','foa-hub','freedomofassembly-foundation','freedomofassembly-presets','foa-starter','freedomofassembly-emails','freedomofassembly-reminders','freedomofassembly-suppressions','freedomofassembly-reports','freedomofassembly-help','freedomofassembly-mail-safety','freedomofassembly-legal','freedomofassembly-diagnostics','freedomofassembly-users','foa-onboarding','foa-review','foa-recurring']);
 function restoreSelector(){document.querySelectorAll('.freedomofassembly-event-selector select,.foa-event-selector select').forEach(el=>{if(el.dataset.original!==undefined)el.value=el.dataset.original;});}
 document.addEventListener('click',e=>{
  const manual=e.target.closest('button[type=submit],input[type=submit],button:not([type])');
  if(manual&&manual.form&&forms.includes(manual.form))['foa_continue_page','foa_continue_event','foa_continue_step'].forEach(name=>manual.form.querySelector('[name="'+name+'"]')?.remove());
  const a=e.target.closest('a[href]');if(!a||e.defaultPrevented||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||a.target==='_blank'||a.hasAttribute('download'))return;
  const href=a.getAttribute('href');if(!href||href.startsWith('#')||href.startsWith('javascript:'))return;
  const url=new URL(a.href,location.href);if(!['http:','https:'].includes(url.protocol))return;
  const current=new URL(location.href),step=current.searchParams.get('foa_step');
  if(a.hasAttribute('data-foa-context-tab')&&!step&&current.searchParams.get('page')==='freedomofassembly-event'&&document.getElementById('foa-event-save'))return;
  if(step && (!url.searchParams.get('foa_step') || url.searchParams.get('event_id')!==current.searchParams.get('event_id')) && !window.confirm('Leave guided event setup? You can resume from this step later.')){e.preventDefault();e.stopImmediatePropagation();restoreSelector();return;}
  const changed=dirty();if(!changed.length)return;
  e.preventDefault();e.stopImmediatePropagation();if(document.querySelector('#foa-unsaved-dialog'))return;
  const d=document.createElement('dialog');d.id='foa-unsaved-dialog';d.innerHTML='<h2>Unsaved changes</h2><p>Save your changes before continuing, or continue without saving.</p><p><button type="button" class="button button-primary" data-choice="save">Save changes &amp; continue</button> <button type="button" class="button" data-choice="discard">Continue without saving</button> <button type="button" class="button" data-choice="cancel">Cancel</button></p><p class="foa-dialog-note"></p>';document.body.append(d);
  const f=changed[0],action=f?.elements.namedItem('action')?.value,save=d.querySelector('[data-choice=save]');
  const canContinue=changed.length===1&&safe.has(action)&&continuable.has(action)&&url.origin===location.origin&&destinations.has(url.searchParams.get('page'))&&[...url.searchParams.keys()].every(k=>['page','event_id','foa_tab','foa_step'].includes(k));
  if(!canContinue){save.disabled=true;d.querySelector('.foa-dialog-note').textContent=changed.length!==1?'Multiple forms changed. Save each separately before continuing.':'Use the Save button on the edited form before continuing.';}
  d.addEventListener('cancel',restoreSelector);
  d.addEventListener('close',()=>d.remove());
  d.addEventListener('click',ev=>{
   const choice=ev.target.dataset.choice;
   if(choice==='cancel'){restoreSelector();d.close();}
   if(choice==='discard'){leaving=true;d.close();location.assign(url.href);}
   if(choice==='save'&&canContinue){
    d.close();
    const set=(name,val)=>{let input=f.querySelector('[name="'+name+'"]');if(!input){input=document.createElement('input');input.type='hidden';input.name=name;f.append(input);}input.value=val;};
    set('foa_continue_page',url.searchParams.get('page'));set('foa_continue_event',url.searchParams.get('event_id')||f.elements.namedItem('event_id')?.value||'');
    set('foa_continue_step',url.searchParams.get('foa_step')||'');
    if(url.searchParams.has('foa_tab')&&f.elements.namedItem('foa_settings_tab'))set('foa_settings_tab',url.searchParams.get('foa_tab'));
    const submit=[...f.querySelectorAll('button,input[type=submit]')].find(b=>b.type==='submit'&&!b.disabled);
    if(f.requestSubmit)f.requestSubmit(submit||undefined);else if(submit)submit.click();
   }
  });d.showModal();
 },true);
}
function initDashboard(){
 const root=document.getElementById('foa-dashboard');if(!root)return;
 const grid=root.querySelector('#foa-event-grid'),cards=[...grid.querySelectorAll('.foa-event-tile')],tools=root.querySelector('.foa-dashboard-filters'),search=root.querySelector('#foa-event-search'),sort=root.querySelector('#foa-event-sort');
 const filterTabs=root.querySelector('.foa-event-filter-tabs'),viewButtons=[...root.querySelectorAll('[data-foa-view]')],result=root.querySelector('#foa-event-result'),empty=root.querySelector('#foa-empty-events');
 const key='foa-dashboard-view:'+location.pathname+':'+root.dataset.user;
 // The PHP dashboard already renders the authoritative counts and registration
 // badges. Enhance those existing summaries without changing server-side queries.
 const fullTab=document.createElement('button');fullTab.type='button';fullTab.dataset.foaFilter='full';fullTab.textContent='At capacity';fullTab.setAttribute('aria-pressed','false');
 const draftTab=filterTabs.querySelector('[data-foa-filter="draft"]');if(draftTab)draftTab.after(fullTab);else filterTabs.append(fullTab);
 const filterButtons=[...filterTabs.querySelectorAll('[data-foa-filter]')],shortcuts=[];
 const definitions={
   'Upcoming published events':['upcoming','View upcoming events'],
   'Draft events':['draft','View draft events'],
   'Upcoming events at capacity':['full','View full events']
 };
 const heading=root.querySelector('#foa-your-events');
 root.querySelectorAll('.foa-dashboard-stats .foa-dashboard-stat').forEach(stat=>{
   const title=stat.querySelector('span'),count=stat.querySelector('strong');
   const definition=title&&Object.prototype.hasOwnProperty.call(definitions,title.textContent.trim())?definitions[title.textContent.trim()]:null;
   if(!definition||!count)return;
   const [filter,label]=definition,button=document.createElement('button');
   button.type='button';button.className=stat.className+' foa-dashboard-shortcut';button.dataset.foaShortcut=filter;
   button.setAttribute('aria-controls',grid.id);button.setAttribute('aria-pressed','false');
   const action=document.createElement('span');action.className='foa-shortcut-action';
   action.textContent=filter==='full'&&count.textContent.trim()==='Unavailable'?'View known full events →':label+' →';
   button.append(...stat.childNodes,action);stat.replaceWith(button);shortcuts.push(button);
 });
 let view='cards',category='all';
 try{if(localStorage.getItem(key)==='list')view='list';}catch(e){}
 function applyView(value){view=value;grid.classList.toggle('is-list',view==='list');viewButtons.forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.foaView===view)));try{localStorage.setItem(key,view);}catch(e){}}
 function refresh(){
   const term=search.value.trim().toLocaleLowerCase();let count=0;
   const sorted=cards.slice().sort((a,b)=>{
      const date=a.dataset.date.localeCompare(b.dataset.date),name=a.dataset.title.localeCompare(b.dataset.title);
      if(sort.value==='title')return name||date;
      if(sort.value==='status')return a.dataset.status.localeCompare(b.dataset.status)||date||name;
      return (sort.value==='date-desc'?-date:date)||name;
   });
   sorted.forEach(card=>{const matches=category==='all'||(category==='full'?card.dataset.category==='upcoming'&&!!card.querySelector('.foa-status-full'):card.dataset.category===category);const show=matches&&card.dataset.search.toLocaleLowerCase().includes(term);card.hidden=!show;if(show)count++;grid.append(card);});
   filterButtons.forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.foaFilter===category)));
   shortcuts.forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.foaShortcut===category)));
   empty.hidden=count!==0;result.textContent=count+' of '+cards.length+' events';
 }
 tools.hidden=false;applyView(view);
 search.addEventListener('input',refresh);sort.addEventListener('change',refresh);
 filterButtons.forEach(b=>b.addEventListener('click',()=>{category=b.dataset.foaFilter;refresh();}));
 shortcuts.forEach(b=>b.addEventListener('click',()=>{
   category=b.dataset.foaShortcut;search.value='';refresh();
   if(heading){heading.tabIndex=-1;heading.focus({preventScroll:true});heading.scrollIntoView({block:'start'});}
 }));
 viewButtons.forEach(b=>b.addEventListener('click',()=>applyView(b.dataset.foaView)));
 refresh();
 function revealAnchor(){const id=location.hash.slice(1);if(!['freedomofassembly-add-event','freedomofassembly-duplicate-event'].includes(id))return;const target=document.getElementById(id);if(target){target.open=true;requestAnimationFrame(()=>target.scrollIntoView({block:'start'}));}}
 document.addEventListener('click',e=>{const a=e.target.closest('a[href^="#"]');if(!a)return;const id=a.getAttribute('href').slice(1);if(!['freedomofassembly-add-event','freedomofassembly-duplicate-event'].includes(id))return;const target=document.getElementById(id);if(target)target.open=true;});
 window.addEventListener('hashchange',revealAnchor);revealAnchor();
}
function initEventEditor(){
 const f=document.getElementById('foa-event-save');if(!f)return;
 const control=f.querySelector('.foa-hero-heading-control'),title=f.elements.namedItem('title'),heading=f.elements.namedItem('hero_heading');
 if(control&&title&&heading){
   const modes=control.querySelector('.foa-heading-mode'),input=control.querySelector('.foa-hero-heading-input'),example=control.querySelector('.foa-heading-example');
   const options=[...modes.querySelectorAll('input[type=radio]')];let custom=heading.value&&heading.value!=='{event_name}'?heading.value:'';
   function apply(mode){if(mode==='dynamic'){if(heading.value&&heading.value!=='{event_name}')custom=heading.value;heading.value='{event_name}';input.hidden=true;example.hidden=false;example.textContent='Displayed heading: '+title.value;}else{if(heading.value==='{event_name}'||!heading.value)heading.value=custom||title.value;input.hidden=false;example.hidden=true;}heading.dispatchEvent(new Event('change',{bubbles:true}));}
   modes.hidden=false;modes.disabled=false;const checked=options.find(x=>x.checked);apply(checked?.value||'dynamic');
   options.forEach(x=>x.addEventListener('change',()=>{if(x.checked)apply(x.value);}));
   title.addEventListener('input',()=>{if(!example.hidden)example.textContent='Displayed heading: '+title.value;});
 }
 const slug=f.elements.namedItem('slug'),preview=f.querySelector('.foa-slug-preview');
 if(slug&&preview){const update=()=>{const normalized=slug.value.trim().toLowerCase().replace(/[^a-z0-9_-]+/g,'-').replace(/^-+|-+$/g,'');preview.querySelector('code').textContent=preview.dataset.base+normalized+'/';};slug.addEventListener('input',update);}
 const toggle=document.getElementById('foa-preview-toggle'),panel=document.getElementById('foa-live-preview'),designer=document.getElementById('freedomofassembly-event-settings-designer');
 if(toggle&&panel&&designer){
   const tools=toggle.closest('.foa-editor-tools'),secondary=[...document.querySelectorAll('[data-foa-event-preview-toggle]')];tools.hidden=false;secondary.forEach(b=>b.hidden=false);
   const show=(state)=>{panel.hidden=!state;designer.classList.toggle('foa-preview-hidden',!state);[toggle,...secondary].forEach(b=>{b.setAttribute('aria-expanded',String(state));b.textContent=state?'Hide live preview':'Show live preview';});};
   show(!matchMedia('(max-width: 1100px)').matches);
   [toggle,...secondary].forEach(b=>b.addEventListener('click',()=>show(panel.hidden)));
 }
}
function initSettingsTabs(){
 const nav=document.querySelector('.foa-settings-tabs'); if(!nav)return;
 const form=document.querySelector('.freedomofassembly-event-settings-form'); if(!form)return;
 const tabs=[...nav.querySelectorAll('[data-foa-tab]')];
 const panels=[...document.querySelectorAll('[data-foa-panel]')];
 const allowed=['details','design','registration'];
 const activate=(tab,updateUrl=true)=>{
  if(!allowed.includes(tab))tab='details';
  panels.forEach(p=>{p.hidden=p.dataset.foaPanel!=='shared'&&p.dataset.foaPanel!==tab;});
  tabs.forEach(b=>{const active=b.dataset.foaTab===tab;b.classList.toggle('button-primary',active);b.setAttribute('aria-pressed',String(active));});
  document.querySelectorAll('[data-foa-context-tab]').forEach(a=>{if(a.dataset.foaContextTab===tab)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');});
  const design=document.getElementById('freedomofassembly-event-settings-designer');if(design)design.dataset.activeTab=tab;
  form.elements.namedItem('foa_settings_tab').value=tab;
  const first=panels.find(p=>p.dataset.foaPanel===tab&&p.classList.contains('freedomofassembly-admin-card'));if(first?.classList.contains('is-collapsed'))first.querySelector('.freedomofassembly-card-toggle')?.click();
  if(updateUrl){const u=new URL(location.href);u.searchParams.set('foa_tab',tab);history.replaceState(null,'',u.href);}
 };
 const contextLinks=[...document.querySelectorAll('[data-foa-context-tab]')];
 nav.hidden=contextLinks.length>0;
 contextLinks.forEach(a=>a.addEventListener('click',e=>{const current=new URL(location.href);if(!current.searchParams.get('foa_step')&&current.searchParams.get('page')==='freedomofassembly-event'&&!e.ctrlKey&&!e.metaKey&&!e.shiftKey&&!e.altKey){e.preventDefault();activate(a.dataset.foaContextTab);}}));
 tabs.forEach(b=>b.addEventListener('click',()=>{const url=new URL(location.href);if(url.searchParams.has('foa_step')){url.searchParams.set('foa_step',b.dataset.foaTab);url.searchParams.set('foa_tab',b.dataset.foaTab);const a=document.createElement('a');a.href=url.href;document.body.append(a);a.click();a.remove();}else activate(b.dataset.foaTab);}));
 const url=new URL(location.href); const guided=url.searchParams.get('foa_step'); const anchor=document.getElementById(url.hash.slice(1));
 activate(anchor?.closest('[data-foa-panel]')?.dataset.foaPanel||url.searchParams.get('foa_tab')||'details',false);
 if(guided==='template'){const designer=document.getElementById('freedomofassembly-event-settings-designer');if(designer)designer.hidden=true;const tools=document.querySelector('.foa-event-toolbar');if(tools)tools.hidden=true;}
 // Reveal invalid controls in another tab before the browser focuses them.
 let invalidPending=false;form.addEventListener('invalid',e=>{if(invalidPending)return;invalidPending=true;const panel=e.target.closest('[data-foa-panel]');if(panel&&allowed.includes(panel.dataset.foaPanel)){activate(panel.dataset.foaPanel);if(panel.classList.contains('is-collapsed'))panel.querySelector('.freedomofassembly-card-toggle')?.click();}setTimeout(()=>invalidPending=false,0);},true);
 const compliance=document.getElementById('freedomofassembly-compliance-modal');
 if(compliance)new MutationObserver(()=>{if(!compliance.hidden)activate('registration');}).observe(compliance,{attributes:true,attributeFilter:['hidden']});
 // Retain the current tab when changing events.
 const selector=document.querySelector('form.freedomofassembly-event-selector');if(selector){const field=document.createElement('input');field.type='hidden';field.name='foa_tab';selector.append(field);selector.addEventListener('change',()=>{field.value=form.elements.namedItem('foa_settings_tab').value;},true);}
}
function initEmailEditor(){
 const form=document.getElementById('foa-email-save'),tabs=document.getElementById('foa-email-tabs'),designer=document.getElementById('freedomofassembly-email-designer');
 if(!form||!tabs||!designer)return;
 const buttons=[...tabs.querySelectorAll('[data-foa-email-tab]')],panels=[...form.querySelectorAll('[data-foa-email-panel]')],types=['invitation','confirmation','reminder'];
 const selector=document.getElementById('freedomofassembly-email-preview-type'),preview=document.getElementById('foa-email-live-preview'),toggle=document.getElementById('foa-email-preview-toggle');
 const token=form.querySelector('.freedomofassembly-token-card');let showPreview=!matchMedia('(max-width: 1100px)').matches,active='invitation';
 function previewState(){
   if(!preview||!toggle)return;
   preview.hidden=!showPreview;designer.classList.toggle('foa-preview-hidden',!showPreview);toggle.setAttribute('aria-expanded',String(showPreview));toggle.textContent=showPreview?'Hide live preview':'Show live preview';toggle.hidden=active==='delivery';
 }
 function activate(key,syncPreview=true){
   if(!buttons.some(b=>b.dataset.foaEmailTab===key))key='invitation';
   active=key;
   panels.forEach(p=>p.hidden=p.dataset.foaEmailPanel!==key);
   buttons.forEach(b=>{const on=b.dataset.foaEmailTab===key;b.classList.toggle('button-primary',on);b.setAttribute('aria-pressed',String(on));});
   designer.hidden=key==='delivery';
   if(token)token.hidden=!types.includes(key)&&key!=='shared';
   if(syncPreview&&selector&&types.includes(key)){selector.value=key;selector.dispatchEvent(new Event('change',{bubbles:true}));}
   previewState();
 }
 tabs.hidden=false;buttons.forEach(b=>b.addEventListener('click',()=>activate(b.dataset.foaEmailTab)));toggle?.addEventListener('click',()=>{showPreview=!showPreview;previewState();});
 selector?.addEventListener('change',()=>{if(types.includes(active)&&types.includes(selector.value))activate(selector.value,false);});
 let invalidPending=false;form.addEventListener('invalid',e=>{if(invalidPending)return;const panel=e.target.closest('[data-foa-email-panel]');if(panel){invalidPending=true;activate(panel.dataset.foaEmailPanel);if(panel.classList.contains('is-collapsed'))panel.querySelector('.freedomofassembly-card-toggle')?.click();setTimeout(()=>invalidPending=false,0);}},true);
 activate('invitation');
}
function initCatalogFilters(){
 const media=document.getElementById('foa-starter-library'),mediaSearch=document.getElementById('foa-library-search');
 if(media&&mediaSearch){
   document.getElementById('foa-library-tools').hidden=false;const groups=[...media.querySelectorAll('.foa-media-group')],initial=new Map(groups.map(g=>[g,g.open]));
   const refresh=()=>{const q=mediaSearch.value.trim().toLowerCase();let visible=0;groups.forEach(g=>{let matches=0;g.querySelectorAll('.foa-library-tile').forEach(t=>{const ok=!q||(t.dataset.search||t.textContent).toLowerCase().includes(q);t.hidden=!ok;if(ok)matches++;});g.hidden=!matches;g.open=q?matches>0:initial.get(g);visible+=matches;});document.getElementById('foa-library-result').textContent=visible+' matching images';};
   mediaSearch.addEventListener('input',refresh);refresh();
 }
 const table=document.getElementById('foa-preset-table'),ps=document.getElementById('foa-preset-search'),pf=document.getElementById('foa-preset-filter');
 if(table&&ps&&pf){document.getElementById('foa-preset-tools').hidden=false;const rows=[...table.querySelectorAll('tbody tr[data-preset-type]')];const refresh=()=>{let n=0;rows.forEach(row=>{const show=(pf.value==='all'||row.dataset.presetType===pf.value)&&row.textContent.toLowerCase().includes(ps.value.trim().toLowerCase());row.hidden=!show;if(show)n++;});document.getElementById('foa-preset-count').textContent=n+' matching templates';};ps.addEventListener('input',refresh);pf.addEventListener('change',refresh);refresh();}
 const hs=document.getElementById('foa-hub-listing-search'),grid=document.getElementById('foa-hub-listing-grid');
 if(hs&&grid){document.getElementById('foa-hub-listing-tools').hidden=false;const rows=[...grid.querySelectorAll('.foa-hub-listing-row')];const refresh=()=>{let n=0;rows.forEach(row=>{const show=row.dataset.search.toLowerCase().includes(hs.value.trim().toLowerCase());row.hidden=!show;if(show)n++;});document.getElementById('foa-hub-listing-count').textContent=n+' matching events';};hs.addEventListener('input',refresh);refresh();}
}
function initStarter(){
 const cfg=window.FOAStarter;
 const groups={corporate:'Corporate',reception:'Cocktail reception',celebration:'Holiday & celebration',social:'Casual & social',minimal:'Abstract, modern & retro',gala:'Gala & formal dining',logos:'Placeholder logos'};
 document.querySelectorAll('.freedomofassembly-select-logo,#freedomofassembly-select-hero-images,.foa-media-pick,.foa-choose-logo').forEach(original=>{
  const multi=original.id==='freedomofassembly-select-hero-images';
  const container=original.closest('.foa-media,.foa-logo');
  const target=container?container.querySelector('input[type=hidden]'):document.querySelector(multi?'#freedomofassembly_hero_image_ids':original.dataset.target||'#foa-missing');
  const preview=container?container.querySelector('.foa-media-preview,.foa-logo-preview'):document.querySelector(multi?'#freedomofassembly-hero-preview':original.dataset.preview||'#foa-missing');
  if(!target||original.dataset.foaStarterReady)return;original.dataset.foaStarterReady='1';
  const logos=original.classList.contains('foa-choose-logo')||/logo|sponsor\[.*\]\[(image|reverse)\]/i.test(target.name||target.id);
  const button=document.createElement('button');button.type='button';button.className='button foa-pick-starter';button.textContent='Choose starter image';original.after(button);
  button.onclick=()=>{
   const d=document.createElement('dialog');d.className='foa-starter-dialog';d.setAttribute('aria-label','Starter Media Library');
   const h=document.createElement('h2');h.textContent='Starter Media Library';d.append(h);
   const tools=document.createElement('div');tools.className='foa-picker-tools';d.append(tools);
   const filter=document.createElement('select');filter.setAttribute('aria-label','Image collection');
   for(const [key,title] of Object.entries({all:'All collections',...groups})){const option=document.createElement('option');option.value=key;option.textContent=title;filter.append(option);}
   filter.value=logos?'logos':'all';tools.append(filter);
   const search=document.createElement('input');search.type='search';search.placeholder='Search images';search.setAttribute('aria-label','Search images');tools.append(search);
   const close=document.createElement('button');close.type='button';close.textContent=multi?'Done':'Close';close.className='button';close.onclick=()=>d.close();tools.append(close);
   const status=document.createElement('p');status.setAttribute('aria-live','polite');status.textContent=multi?'Select up to 12 images.':'Choose an image to import and select.';d.append(status);
   const grid=document.createElement('div');grid.className='foa-starter-grid';d.append(grid);
   let busy=false;
   const render=()=>{
    grid.replaceChildren();const term=search.value.trim().toLowerCase();
    const items=cfg.assets.filter(asset=>(filter.value==='all'||asset.category===filter.value)&&(!term||((asset.title||'')+' '+asset.name+' '+(groups[asset.category]||'')).toLowerCase().includes(term)));
    for(const asset of items){
     const b=document.createElement('button');b.type='button';b.className='button';const img=document.createElement('img');img.src=asset.url;img.alt='';img.loading='lazy';if(asset.name.includes('reverse'))img.style.background='#193b60';b.append(img,asset.title||asset.name);grid.append(b);
     b.onclick=async()=>{
      if(busy)return;
      if(multi&&target.value.split(',').filter(Boolean).length>=12){status.textContent='Maximum 12 images.';return;}
      busy=true;grid.inert=true;filter.disabled=search.disabled=true;status.textContent='Importing image…';
      try{
       const body=new URLSearchParams({action:'foa_pick_starter',nonce:cfg.nonce,asset:asset.name});
       const res=await fetch(cfg.url,{method:'POST',body,credentials:'same-origin'});const data=await res.json();if(!res.ok||!data.success)throw Error('Import failed');
       const id=String(data.data.id);
       if(multi){const ids=target.value.split(',').filter(Boolean);if(!ids.includes(id)){ids.push(id);target.value=ids.join(',');if(preview){const im=document.createElement('img');im.src=data.data.url;im.dataset.id=id;im.alt='';preview.append(im);}}}
       else{target.value=id;target.dataset.url=data.data.url;if(preview){const im=document.createElement('img');im.src=data.data.url;im.alt=asset.title||'';preview.replaceChildren(im);}}
       target.dispatchEvent(new Event('change',{bubbles:true}));status.textContent='Image selected.';if(!multi)d.close();
      }catch(e){status.textContent='Could not import image. Try again.';}
      finally{busy=false;grid.inert=false;filter.disabled=search.disabled=false;}
     };
    }
    if(!items.length){const msg=document.createElement('p');msg.textContent='No images match your search.';grid.append(msg);}
   };
   filter.addEventListener('change',render);search.addEventListener('input',render);render();d.addEventListener('close',()=>d.remove());document.body.append(d);d.showModal();
  };
 });
}
function initHubBuilder(){
 const layout=document.getElementById('foa-hub-build-layout'),period=document.getElementById('foa-hub-build-period'),code=document.getElementById('foa-hub-code');if(!layout||!period||!code)return;
 const style=document.getElementById('foa-hub-build-style');const update=()=>{if(style)style.disabled=!['events','cards'].includes(layout.value);code.value='[foa_'+layout.value+(period.value?' period="'+period.value+'"':'')+(style&&!style.disabled&&style.value?' style="'+style.value+'"':'')+']';};
 layout.addEventListener('change',update);period.addEventListener('change',update);style?.addEventListener('change',update);update();
 document.getElementById('foa-hub-copy').addEventListener('click',async()=>{const status=document.getElementById('foa-hub-copy-status');try{await navigator.clipboard.writeText(code.value);status.textContent='Copied';}catch(e){code.focus();code.select();status.textContent='Select and copy the highlighted shortcode.';}});
}
function initGuideSearch(){
 const input=document.getElementById('foa-guide-search'),result=document.getElementById('foa-guide-results');if(!input||!result)return;
 const sections=[...document.querySelectorAll('.freedomofassembly-guide-content section[id]')];
 const update=()=>{const query=input.value.trim().toLowerCase();result.replaceChildren();if(!query)return;
 const terms=query.split(/\s+/),matches=sections.filter(section=>terms.every(term=>section.textContent.toLowerCase().includes(term)));
 const summary=document.createElement('p');summary.textContent=matches.length+' matching sections';result.append(summary);
 for(const section of matches){const p=document.createElement('p'),a=document.createElement('a');a.href='#'+section.id;a.textContent=section.querySelector('h2')?.textContent||section.id;p.append(a);result.append(p);}
 };input.addEventListener('input',update);
}
if(document.readyState==='complete')init();else window.addEventListener('load',init);
})();
