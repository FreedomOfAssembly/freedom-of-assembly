// Isolated regression test of the actual dashboard initializer against the
// server-rendered markup contract; no WordPress or browser dependencies.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync(__dirname+'/../main/freedomofassembly/assets/js/workspace.js','utf8');
const start=source.indexOf('function initDashboard(){'),end=source.indexOf('function initEventEditor(){',start);
assert(start>=0&&end>start);
function fixture({empty=false,unknown=false,stored='cards'}={}){
 const el=(props={})=>Object.assign({
  dataset:{},childNodes:[],attrs:{},handlers:{},hidden:false,
  setAttribute(k,v){this.attrs[k]=v;},
  addEventListener(k,v){this.handlers[k]=v;},
  append(...children){this.childNodes.push(...children);},
  click(){this.handlers.click();},
 },props);
 const makeCard=(title,category,full=false)=>el({
   dataset:{title,category,search:title,date:'2030-01-01',status:category},
   querySelector(s){return s==='.foa-status-full'&&full?{}:null;}
 });
 const cards=empty?[]:[makeCard('Full upcoming','upcoming',true),makeCard('Open upcoming','upcoming'),makeCard('Draft','draft'),makeCard('Past full','past',true),makeCard('Archived','archived')];
 const tabs=['all','upcoming','draft','past','archived'].map(k=>el({dataset:{foaFilter:k}}));
 const tabGroup=el({querySelector(){return tabs[2];},querySelectorAll(){return tabs;},append(b){tabs.push(b);}});
 tabs[2].after=b=>tabs.splice(3,0,b);
 const statButtons=[];
 const stats=['Upcoming published events','Draft events','Upcoming events at capacity'].map((label,i)=>{
  const title=el({textContent:label}),count=el({textContent:String(empty?0:i===2&&unknown?'Unavailable':i===0?2:1)});
  return el({className:'foa-dashboard-stat',childNodes:[title,count],querySelector(s){return s==='span'?title:count;},replaceWith(b){statButtons.push(b);}});
 });
 const search=el({value:''}),sort=el({value:'date-asc'}),tools=el({hidden:true}),result=el(),emptyState=el();
 const heading=el({focus(){this.focused=true;},scrollIntoView(){this.scrolled=true;}});
 const views=['cards','list'].map(k=>el({dataset:{foaView:k}}));
 const grid=el({id:'foa-event-grid',querySelectorAll(){return cards;},append(){},classList:{toggle(k,v){this.list=v;}}});
 const lookup={'#foa-event-grid':grid,'.foa-dashboard-filters':tools,'#foa-event-search':search,'#foa-event-sort':sort,'.foa-event-filter-tabs':tabGroup,'#foa-event-result':result,'#foa-empty-events':emptyState,'#foa-your-events':heading};
 const root=el({dataset:{user:'1'},querySelector(s){return lookup[s];},querySelectorAll(s){return s==='[data-foa-view]'?views:stats;}});
 const document={getElementById(id){return id==='foa-dashboard'?root:null;},createElement(){return el();},addEventListener(){}};
 const localStorage={getItem(){return stored;},setItem(k,v){stored=v;}};
 vm.runInNewContext(source.slice(start,end)+'\ninitDashboard();',{document,window:{addEventListener(){}},location:{pathname:'/admin.php',hash:''},localStorage});
 return {cards,tabs,statButtons,search,sort,grid,heading,views,tools,result,emptyState,stored:()=>stored,
  visible:()=>cards.filter(c=>!c.hidden).map(c=>c.dataset.title),
  shortcut:k=>statButtons.find(b=>b.dataset.foaShortcut===k),
  tab:k=>tabs.find(b=>b.dataset.foaFilter===k)};
}
const f=fixture({stored:'list'});
assert.equal(f.statButtons.length,3);assert.equal(f.tools.hidden,false);assert.equal(f.grid.classList.list,true);
assert.equal(f.result.textContent,'5 of 5 events');
f.shortcut('upcoming').click();assert.deepEqual(f.visible(),['Full upcoming','Open upcoming']);assert.equal(f.tab('upcoming').attrs['aria-pressed'],'true');assert(f.heading.focused&&f.heading.scrolled);
f.search.value='missing';f.search.handlers.input();assert.deepEqual(f.visible(),[]);assert.equal(f.emptyState.hidden,false);
f.shortcut('draft').click();assert.equal(f.search.value,'');assert.deepEqual(f.visible(),['Draft']);assert.equal(f.shortcut('upcoming').attrs['aria-pressed'],'false');
f.shortcut('full').click();assert.deepEqual(f.visible(),['Full upcoming']);assert.equal(f.tab('full').attrs['aria-pressed'],'true');assert.equal(f.grid.classList.list,true);
f.tab('all').click();assert.equal(f.visible().length,5);assert.equal(f.shortcut('full').attrs['aria-pressed'],'false');
f.tab('full').click();assert.deepEqual(f.visible(),['Full upcoming']);assert.equal(f.shortcut('full').attrs['aria-pressed'],'true');
f.views[0].click();assert.equal(f.stored(),'cards');assert.equal(f.grid.classList.list,false);
const zero=fixture({empty:true});zero.shortcut('full').click();assert.equal(zero.result.textContent,'0 of 0 events');assert.equal(zero.emptyState.hidden,false);
const unknown=fixture({unknown:true});assert.match(unknown.shortcut('full').childNodes[2].textContent,/View known full events/);unknown.shortcut('full').click();assert.deepEqual(unknown.visible(),['Full upcoming']);
console.log('PASS dashboard shortcuts, counts, active filters, search reset, focus/scroll, saved list view, empty state and unknown capacity; past full events excluded');
