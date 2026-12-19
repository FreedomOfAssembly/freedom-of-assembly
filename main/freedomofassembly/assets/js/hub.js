(()=>{
const node=(tag,label,cls)=>{const n=document.createElement(tag);if(label)n.textContent=label;if(cls)n.className=cls;return n};
const button=(label,fn)=>{const b=node('button',label);b.type='button';b.onclick=fn;return b};
document.querySelectorAll('[data-foa-display]').forEach(h=>{
 const p=JSON.parse(h.dataset.foaDisplay),items=[...h.children];
 if(!h.classList.contains('foa-hub-calendar')){
  let batches=1;
  const more=button('Load more events',()=>{batches++;render()});more.className='foa-more';h.append(more);
  function render(){const count=innerWidth<640?p.mobile:innerWidth<1024?p.tablet:p.desktop;
   items.forEach((x,i)=>x.hidden=!!count&&i>=count*batches);more.hidden=!count||items.length<=count*batches}
  render();window.addEventListener('resize',render);return
 }
 if(!items.length)return;
 const key=d=>d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0');
 const dates=items.map(a=>a.dataset.day.slice(0,7)).sort(),today=p.today.slice(0,7);
 const date=s=>new Date(s+'-01T12:00:00');
 let month=date(dates.includes(today)?today:dates.find(x=>x>today)||dates.at(-1));
 const nav=node('div',null,'foa-month-nav'),select=node('select'),grid=node('div',null,'foa-month-grid'),agenda=node('div',null,'foa-agenda');
 select.setAttribute('aria-label','Month and year');agenda.setAttribute('aria-live','polite');
 const move=i=>{month.setMonth(month.getMonth()+i);draw()};
 nav.append(button('‹ Previous',()=>move(-1)),select,button('Next ›',()=>move(1)),button('Today',()=>{month=date(today);draw()}));
 select.onchange=()=>{month=date(select.value);draw()};
 h.replaceChildren(nav,grid,agenda);if(p.agenda)h.classList.add('foa-phone-agenda');
 const fmt=(d,opts)=>d.toLocaleDateString(undefined,opts);
 function draw(){
  const m=key(month);select.replaceChildren();
  for(const k of [...new Set([...dates,today,m])].sort())select.add(new Option(fmt(date(k),{month:'long',year:'numeric'}),k,false,k===m));
  grid.replaceChildren();agenda.replaceChildren();
  const first=p.monday?1:0;
  for(let i=0;i<7;i++)grid.append(node('strong',fmt(new Date(2023,0,1+i+first),{weekday:'short'})));
  for(let i=0;i<(month.getDay()+7-first)%7;i++)grid.append(node('div'));
  for(let n=1;n<=new Date(month.getFullYear(),month.getMonth()+1,0).getDate();n++){
   const day=m+'-'+String(n).padStart(2,'0'),links=items.filter(a=>a.dataset.day===day),cell=node('div');
   if(day===p.today)cell.className='foa-today';cell.append(node('b',String(n)));
   for(const a of links)agenda.append(a);
   links.slice(0,2).forEach(a=>{const clone=a.cloneNode(true);clone.title=a.querySelector('span').textContent;cell.append(clone)});
   const jump=()=>{links[0].focus();links[0].scrollIntoView({block:'nearest'})};
   if(links.length>2)cell.append(button('+'+(links.length-2)+' more',jump));
   if(links.length){const dot=button(String(links.length),jump);dot.className='foa-day-count';dot.setAttribute('aria-label',day+' · '+links.length+' events');cell.append(dot)}
   grid.append(cell)
  }
  if(!agenda.children.length)agenda.append(node('p','No events listed for this month.'));
 }
 draw()
})
})();
