/* Presentation-only grid contract. No fetches, state mutation endpoints or hidden source facts. */
(()=>{'use strict';if(window.StudioGrid?.active)return;
const themeMeta=document.querySelector('meta[name=theme-color]');if(themeMeta)themeMeta.content=getComputedStyle(document.documentElement).getPropertyValue('--color-frame').trim();
const lang=document.documentElement.lang==='ar',words=lang?{full:'قراءة القيمة كاملة',close:'إغلاق',table:'جدول البيانات'}:{full:'Read full value',close:'Close',table:'Data table'};
let reader=null,readerTrigger=null;
function readCell(cell,label,button){if(!reader){reader=document.createElement('dialog');reader.className='grid-reader';reader.setAttribute('aria-labelledby','grid-reader-title');const header=document.createElement('header'),title=document.createElement('h2'),close=document.createElement('button'),p=document.createElement('p');title.id='grid-reader-title';close.type='button';close.className='button secondary';close.textContent=words.close;close.addEventListener('click',()=>reader.close());header.append(title,close);reader.append(header,p);document.body.append(reader);reader.addEventListener('close',()=>readerTrigger?.focus());}readerTrigger=button;reader.querySelector('h2').textContent=label;reader.querySelector('p').textContent=[...cell.childNodes].filter(n=>n!==button).map(n=>n.textContent.trim()).filter(Boolean).join('\n');reader.showModal();}
const selector='table.studio-grid,table.appointment-table';
function prepare(table){table.classList.add('studio-grid');if(!table.parentElement.classList.contains('grid-scroll')){const wrap=document.createElement('div');wrap.className='grid-scroll';wrap.tabIndex=0;wrap.setAttribute('role','region');wrap.setAttribute('aria-label',table.getAttribute('aria-label')||table.closest('section')?.querySelector('h2')?.textContent||words.table);table.before(wrap);wrap.append(table);}const count=table.tHead?.rows[0]?.cells.length||table.rows[0]?.cells.length||0;const widths=(table.dataset.gridWidths||'').split(',').map(Number);
if(count && widths.length===count && widths.every(n=>n>0)){
 let cols=table.querySelector('colgroup');
 if(!cols){cols=document.createElement('colgroup');table.prepend(cols);}
 widths.forEach((width,i)=>{
  const col=cols.children[i]||cols.appendChild(document.createElement('col'));
  if(col.style.width!==width+'%')col.style.width=width+'%';
 });
}else if(!table.querySelector('colgroup'))table.classList.add('grid-content-widths');
table.style.setProperty('--grid-min-width',Math.max(550,count*138)+'px');
for(const row of table.tHead?.rows || []) for(const th of row.cells) {
    if(th.querySelector(':scope>.grid-heading')) continue;
    const box=document.createElement('div'),text=document.createElement('span');
    box.className='grid-heading';
    while(th.firstChild) text.append(th.firstChild);
    box.append(text);
    th.append(box);
}
const headings=[...(table.tHead?.rows[0]?.cells||[])].map(e=>e.textContent.trim());
const cells=[];
for(const body of table.tBodies) for(const row of body.rows) {
    if(row.hidden) continue;
    for(const td of row.cells) {
        if(td.colSpan>1) continue;
        let cell=td.querySelector(':scope>.grid-cell');
        if(!cell) {
            cell=document.createElement('div');
            cell.className='grid-cell';
            while(td.firstChild) cell.append(td.firstChild);
            td.append(cell);
        }
        if(!cell.querySelector('button,input,select,textarea,details')) cells.push(cell);
    }
}
// Measure the completed table together. Each intervening DOM write can force another layout.
const clipped=cells.filter(cell=>[...cell.children].some(e=>e.scrollWidth>e.clientWidth+2)
    || cell.scrollHeight>cell.clientHeight+2);
for(const cell of clipped) {
    const button=document.createElement('button'),label=headings[cell.parentElement.cellIndex];
    button.type='button';
    button.className='grid-cell-reader';
    button.dataset.noExport='';
    button.setAttribute('aria-label',words.full+': '+(label||''));
    button.addEventListener('click',event=>{event.stopPropagation();readCell(cell,label||words.full,button);});
    cell.append(button);
}
}
const pendingTables=new Set();let scheduled=false,disposed=false;const metrics={passes:0,tables:0,totalMs:0};
function queue(table){if(disposed)return;if(table?.matches?.(selector))pendingTables.add(table);if(!scheduled&&pendingTables.size){scheduled=true;requestAnimationFrame(flush);}}
function flush(){scheduled=false;if(disposed){pendingTables.clear();return;}const start=performance.now();for(const table of pendingTables){if(table.isConnected&&table.getClientRects().length){prepare(table);metrics.tables++;}}pendingTables.clear();metrics.passes++;metrics.totalMs+=performance.now()-start;}
function refresh(root=document){if(root.matches?.(selector))queue(root);root.querySelectorAll?.(selector).forEach(queue);}
const observer=new MutationObserver(mutations=>{for(const mutation of mutations){if(mutation.type==='attributes'){const table=mutation.target.closest?.(selector);if(table)queue(table);else refresh(mutation.target);continue;}for(const node of mutation.addedNodes){if(node.nodeType!==1)continue;if(node.matches('tr,td,th,tbody,thead'))queue(node.closest(selector));else if(node.matches(selector)||node.querySelector(selector))refresh(node);}}});
observer.observe(document.querySelector('#main')||document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['hidden']});
const refreshVisible=()=>refresh();window.addEventListener('resize',refreshVisible);document.fonts?.ready.then(()=>refresh());refresh();
window.StudioGrid={active:true,refresh,metrics,dispose:()=>{disposed=true;window.StudioGrid.active=false;observer.disconnect();pendingTables.clear();window.removeEventListener('resize',refreshVisible);}};
// Row-action positioning/keyboard behavior is owned by studio-controls.js.
})();
