/* Presentation-only grid contract. No fetches, state mutation endpoints or hidden source facts. */
(()=>{'use strict';if(window.StudioGrid?.active)return;
const themeMeta=document.querySelector('meta[name=theme-color]');if(themeMeta)themeMeta.content=getComputedStyle(document.documentElement).getPropertyValue('--color-frame').trim();
const lang=document.documentElement.lang==='ar',words=lang?{full:'قراءة القيمة كاملة',close:'إغلاق',table:'جدول البيانات'}:{full:'Read full value',close:'Close',table:'Data table'};
let reader=null,readerTrigger=null;
function readCell(cell,label,button){if(!reader){reader=document.createElement('dialog');reader.className='grid-reader';reader.setAttribute('aria-labelledby','grid-reader-title');const header=document.createElement('header'),title=document.createElement('h2'),close=document.createElement('button'),p=document.createElement('p');title.id='grid-reader-title';close.type='button';close.className='button secondary';close.textContent=words.close;close.addEventListener('click',()=>reader.close());header.append(title,close);reader.append(header,p);document.body.append(reader);reader.addEventListener('close',()=>window.StudioReturnFocus(reader,readerTrigger));}readerTrigger=button;reader.querySelector('h2').textContent=label;reader.querySelector('p').textContent=[...cell.childNodes].filter(n=>n!==button).map(n=>n.textContent.trim()).filter(Boolean).join('\n');reader.showModal();}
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
const headings = [...(table.tHead?.rows[0]?.cells || [])].map(th => th.textContent.trim());
const stack = table.matches('.patient-record-table,[data-stack-records]') && headings.length === count;
if (stack) {
    // Keep native table navigation when a narrow screen changes the display roles.
    table.parentElement.classList.add('record-scroll');
    table.setAttribute('role', 'table');
    for (const group of [table.tHead, ...table.tBodies]) group.setAttribute('role', 'rowgroup');
    for (const row of table.tHead.rows) {
        row.setAttribute('role', 'row');
        for (const th of row.cells) th.setAttribute('role', 'columnheader');
    }
}
const cells=[];
for(const body of table.tBodies) for(const row of body.rows) {
    if(row.hidden) continue;
    if (stack) row.setAttribute('role', 'row');
    for(const td of row.cells) {
        if (stack) {
            td.setAttribute('role', td.tagName === 'TH' ? 'rowheader' : 'cell');
            if (td.colSpan === 1) td.dataset.fieldLabel = headings[td.cellIndex] || '';
        }
        if(td.colSpan>1) continue;
        let cell=td.querySelector(':scope>.grid-cell');
        if(!cell) {
            cell=document.createElement('div');
            cell.className='grid-cell';
            while(td.firstChild) cell.append(td.firstChild);
            td.append(cell);
        }
        if(!cell.querySelector('button:not(.grid-cell-reader),input,select,textarea,details')) cells.push(cell);
    }
}
if (table.getBoundingClientRect().width < 2) return;
// Measure the completed table together. Each intervening DOM write can force another layout.
const measured=cells.map(cell=>{
    const style=getComputedStyle(cell);
    const clipsX=style.overflowX!=='visible';
    const clipsY=style.overflowY!=='visible';
    const clipped=[...cell.children].some(e=>
        !e.classList.contains('grid-cell-reader')
        && e.scrollWidth>e.clientWidth+2
        && (clipsX||getComputedStyle(e).overflowX!=='visible'))
        ||(clipsY&&cell.scrollHeight>cell.clientHeight+2);
    return [cell,clipped,cell.querySelector(':scope>.grid-cell-reader')];
});
for(const [cell,clipped,existing] of measured) {
    if(!clipped){
        if(existing&&existing!==document.activeElement&&!(reader?.open&&readerTrigger===existing))existing.remove();
        continue;
    }
    if(existing) continue;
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
function flush() {
    scheduled = false;
    if (disposed) { pendingTables.clear(); return; }
    const start = performance.now();
    for (const table of pendingTables) {
        if (!table.isConnected || !table.getClientRects().length) continue;
        // Wrapping cells reparents the focused node. Keep keyboard and directory return focus.
        const focused = document.activeElement;
        const inside = table.contains(focused);
        prepare(table);
        if (inside && focused.isConnected && document.activeElement === document.body) {
            focused.focus({preventScroll: !focused.hasAttribute('autofocus')});
        }
        metrics.tables++;
    }
    pendingTables.clear();
    metrics.passes++;
    metrics.totalMs += performance.now() - start;
}
function refresh(root=document){if(root.matches?.(selector))queue(root);root.querySelectorAll?.(selector).forEach(queue);}
const observer=new MutationObserver(mutations=>{for(const mutation of mutations){if(mutation.type==='attributes'){const table=mutation.target.closest?.(selector);if(table)queue(table);else refresh(mutation.target);continue;}for(const node of mutation.addedNodes){if(node.nodeType!==1)continue;if(node.matches('tr,td,th,tbody,thead'))queue(node.closest(selector));else if(node.matches(selector)||node.querySelector(selector))refresh(node);}}});
observer.observe(document.querySelector('#main')||document.body,{childList:true,subtree:true,attributes:true,attributeFilter:['hidden']});
const refreshVisible=()=>refresh();window.addEventListener('resize',refreshVisible);document.fonts?.ready.then(()=>refresh());refresh();
window.StudioGrid={active:true,refresh,metrics,dispose:()=>{disposed=true;window.StudioGrid.active=false;observer.disconnect();pendingTables.clear();window.removeEventListener('resize',refreshVisible);}};
// Row-action positioning/keyboard behavior is owned by studio-controls.js.
})();
