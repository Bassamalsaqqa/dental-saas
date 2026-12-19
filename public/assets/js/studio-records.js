/* Presentation helpers for existing server-rendered operational lists. */
(() => {
const node=document.getElementById('records-config');if(!node)return;const labels=JSON.parse(node.textContent),tables=[];
function baseMoney(value){const match=/^\$(-?[\d,]+\.\d{2})$/.exec(String(value??''));return match&&labels.money?(labels.money.position==='after'?match[1]+' '+labels.money.symbol:labels.money.symbol+match[1]):value;}
/* Framework-free bounded tables for the existing inventory/prescription endpoints. */
function usagePrint(id){
    const form=document.getElementById('usage-print').content.querySelector('form').cloneNode(true);
    form.action=JSON.parse(document.getElementById('usage-config').textContent).print+id;
    const name=document.querySelector('meta[name=csrf-name]')?.content;
    const token=document.querySelector('meta[name=csrf-token]')?.content;
    if(name&&token&&form.elements.namedItem(name))form.elements.namedItem(name).value=token;
    const button=form.querySelector('button');
    button.setAttribute('aria-label',button.textContent+' · '+id);
    return form;
}
const nativeTable=element=>{
let page=0,length=Number(document.getElementById('records-size')?.value || 100),query='',version=0,pending=null;const body=element.tBodies[0],staticRows=[...body.rows],remote=element.dataset.lowStockSource||element.dataset.rxSource||element.dataset.usageHistorySource;let all=staticRows,filtered=staticRows,total=staticRows.length;
if(element.dataset.rxSource||element.dataset.lowStockSource){
    const params=new URLSearchParams(location.search);
    const size=document.getElementById('records-size');
    if([...size.options].some(option=>option.value===params.get('size'))){
        size.value=params.get('size');
        length=Number(size.value);
    }
    query=params.get('search')||'';
    document.getElementById('records-search').value=query;
    if(/^[1-9]\d{0,5}$/.test(params.get('page')))page=Number(params.get('page'))-1;
}
function prescriptionUrl(id,suffix=''){
    const target=new URL(url(id)+suffix,location.origin);
    const state=new URLSearchParams({page:String(page+1),size:String(length),search:query});
    target.searchParams.set('return_to','prescriptions?'+state);
    return target.href;
}
const source=document.createElement('footer');source.className='directory-table-footer';const count=document.createElement('p'),buttons=document.createElement('div'),previous=document.createElement('button'),next=document.createElement('button');for(const button of[previous,next]){button.type='button';button.className='button secondary';}previous.textContent=labels.previous;next.textContent=labels.next;buttons.append(previous,next);source.append(count,buttons);element.after(source);
function elementNode(tag,value,cls){const e=document.createElement(tag);if(value!==undefined)e.textContent=String(value??'');if(cls)e.className=cls;return e;}const parser=value=>new DOMParser().parseFromString(String(value??''),'text/html').body,plain=value=>parser(value).textContent||'',url=id=>element.dataset.recordBase.replace(/\/$/,'')+'/'+Number(id);
function cell(row,value){const td=elementNode('td',value);row.append(td);return td;}function anchor(td,value,href){const a=elementNode('a',value);a.href=href;a.dataset.recordLink='';td.append(a);return a;}
function render(data){body.replaceChildren();data.forEach(item=>{const row=elementNode('tr');if(element.dataset.lowStockSource){
    if(!Number.isSafeInteger(Number(item[0]))||Number(item[0])<=0)return;
    const detail = new URL(url(item[0]), location.origin);
    const state = new URLSearchParams({page:String(page+1),size:String(length),search:query});
    detail.searchParams.set('return_to','inventory/low-stock?'+state);
    anchor(cell(row),item[1],detail.href);
    cell(row,labels.categories?.[item[2]]||item[2]);cell(row,plain(item[3]));cell(row,item[4]);cell(row,baseMoney(item[5]));
    const supplier=cell(row),parsed=parser(item[6]);
    supplier.append(elementNode('span',parsed.textContent));
    parsed.querySelectorAll('a[href]').forEach(a=>{try{const u=new URL(a.getAttribute('href'));if(!['tel:','mailto:'].includes(u.protocol)&&!(u.protocol==='https:'&&u.hostname==='wa.me'))return;const link=elementNode('a',a.textContent,'button secondary');link.href=u.href;link.target='_blank';link.rel='noopener noreferrer';supplier.append(link);}catch{}});
    cell(row,item[7]);
    if(labels.reorder)detail.hash='reorder';
    const action=anchor(cell(row),labels.reorder||labels.actions,detail.href);
    action.className='button secondary';
    action.setAttribute('aria-label',action.textContent+' · '+item[1]);
}
else if(element.dataset.rxSource){if(!Number.isSafeInteger(Number(item.id))||Number(item.id)<=0)return;if(item.has_patient===true)anchor(cell(row),item.prescription_id,prescriptionUrl(item.id));
else cell(row,item.prescription_id);
const patient=cell(row);patient.append(elementNode('strong',item.patient_name),elementNode('small',item.patient_number));let meds=item.medication_name;try{const decoded=JSON.parse(meds);meds=Array.isArray(decoded)?decoded.map(m=>m.name).join(', '):decoded.name||meds;}catch{}cell(row,meds);cell(row,item.phone);cell(row,item.prescribed_date_formatted);cell(row,labels.statuses?.[item.status]||item.status);const actions=elementNode('div',undefined,'care-actions');
cell(row).append(actions);
const {view,edit}=element.dataset;
if(item.has_patient===true)anchor(actions,view,prescriptionUrl(item.id)).className='button secondary';
if(edit&&(item.has_patient===true||item.can_correct_patient===true)){
    const link=elementNode('a',edit,'button secondary');
    link.href=prescriptionUrl(item.id,'/edit');
    actions.append(link);
}
const template=document.getElementById('rx-print');
if(template&&item.has_patient===true){
    const form=template.content.querySelector('form').cloneNode(true);
    form.action=url(item.id)+'/print';
    actions.append(form);
}
}
else{cell(row,item[0]);cell(row,item[1]);cell(row,item[2]);cell(row,item[3]);cell(row,item[4]);cell(row,item[5]);const match=/\bviewUsageDetails\((\d+)\)/.exec(String(item[6]||'')),id=Number(match?.[1]),td=cell(row);if(Number.isSafeInteger(id)&&id>0){const b=elementNode('button',labels.actions,'button secondary');b.type='button';b.dataset.usageId=id;const actions=elementNode('div',undefined,'records-actions');actions.append(b,usagePrint(id));td.append(actions);}}body.append(row);});all=[...body.rows];filtered=all;}
function annotate(){element.querySelectorAll('tbody tr').forEach(row=>[...row.cells].forEach((td,i)=>{const th=element.tHead.rows[0]?.cells[i];td.dataset.label=th?.textContent||'';if(th?.hasAttribute('data-no-export'))td.dataset.noExport='';}));}
function pagination(){const begin=total?page*length+1:0,end=Math.min((page+1)*length,total);count.textContent=total?begin+'–'+end+' / '+total:labels.empty;element.hidden=total===0;previous.disabled=page===0;next.disabled=end>=total;annotate();}
async function draw(){if(!remote){filtered=all.filter(row=>row.textContent.toLocaleLowerCase().includes(query.toLocaleLowerCase()));total=filtered.length;page=Math.max(0,Math.min(page,Math.ceil(total/length)-1));all.forEach(row=>row.hidden=true);filtered.slice(page*length,page*length+length).forEach(row=>row.hidden=false);pagination();return;}
pending?.abort();pending=new AbortController();const current=++version,token=document.querySelector('meta[name=csrf-token]')?.content,name=document.querySelector('meta[name=csrf-name]')?.content,header=document.querySelector('meta[name=csrf-header]')?.content,params=new URLSearchParams({draw:String(current),start:String(page*length),length:String(length),'search[value]':query,'order[0][column]':element.dataset.rxSource?'0':'1','order[0][dir]':element.dataset.lowStockSource?'asc':'desc'});if(name&&token)params.set(name,token);const error=document.querySelector('[data-records-error]'),retry=document.querySelector('[data-records-retry]');if(error)error.hidden=true;if(retry)retry.hidden=true;count.textContent=labels.loading||'…';element.setAttribute('aria-busy','true');document.querySelectorAll('[data-records-csv],[data-records-print]').forEach(b=>b.disabled=true);try{const response=await fetch(remote,{method:'POST',credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',...(header?{[header]:token}:{})},body:params,signal:pending.signal}),data=await response.json();if(!response.ok||data.error||!Array.isArray(data.data))throw Error(labels.failed);if(current!==version)return;if(data.csrf_token){document.querySelector('meta[name=csrf-token]').content=data.csrf_token;document.querySelectorAll('input[type=hidden]').forEach(e=>{if(e.name===name)e.value=data.csrf_token;});}total=Number(data.recordsFiltered)||0;if(page>0&&page*length>=total){page=Math.max(0,Math.ceil(total/length)-1);return draw();}render(data.data);pagination();document.querySelectorAll('[data-records-csv],[data-records-print]').forEach(b=>b.disabled=all.length===0);if(!all.length)count.textContent=labels.empty;}catch(e){if(e.name==='AbortError'||current!==version)return;body.replaceChildren();element.hidden=true;all=[];if(error){error.textContent=labels.failed;error.hidden=false;}if(retry)retry.hidden=false;count.textContent='';}finally{if(current===version)element.removeAttribute('aria-busy');}}
previous.addEventListener('click',()=>{page=Math.max(0,page-1);draw();});next.addEventListener('click',()=>{page++;draw();});const api={rows:options=>({nodes:()=>({toArray:()=>options?.search==='applied'?filtered:all})}),search:value=>{query=value;page=0;return{draw};},page:{len:value=>{length=value;page=0;return{draw};}},ajax:{reload:draw}};draw();return api;};
document.querySelectorAll('.records-table').forEach(element=>tables.push(nativeTable(element)));
document.querySelector('[data-records-retry]')?.addEventListener('click',()=>tables.forEach(table=>table.ajax.reload()));
let timer;document.getElementById('records-search')?.addEventListener('input',e=>{clearTimeout(timer);timer=setTimeout(()=>tables.forEach(table=>table.search(e.target.value).draw()),200)});document.getElementById('records-size')?.addEventListener('change',e=>tables.forEach(table=>table.page.len(Number(e.target.value)).draw()));

document.querySelectorAll('[data-records-csv]').forEach(button=>button.addEventListener('click',()=>{
 const table=document.querySelector('.records-table');if(!table)return;
 const headers=Array.from(table.tHead.rows[0].cells),indexes=headers.map((th,i)=>th.hasAttribute('data-no-export')?-1:i).filter(i=>i>=0),rows=[indexes.map(i=>headers[i].textContent.trim())];
 table.querySelectorAll('tbody tr').forEach(row=>{if(row.hidden||row.querySelector('.dataTables_empty'))return;rows.push(indexes.map(i=>row.cells[i]?.textContent.trim()||''));});
 if(rows.length<=1)return;const csv=value=>{let text=String(value);if(/^[=+@\-\t\r]/.test(text))text="'"+text;return '"'+text.replace(/"/g,'""')+'"';};
 const url=URL.createObjectURL(new Blob(['\uFEFF'+rows.map(row=>row.map(csv).join(',')).join('\r\n')],{type:'text/csv;charset=utf-8'})),anchor=document.createElement('a');anchor.href=url;anchor.download='records-current-page.csv';anchor.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
}));
document.querySelectorAll('[data-records-print]').forEach(b=>b.addEventListener('click',()=>window.print()));
document.querySelectorAll('.records-table,.records-nav-table').forEach(table=>{function activate(event){if(event.defaultPrevented||event.target.closest('a,button,input,select,textarea,summary')||String(getSelection()||'').trim())return;const row=event.target.closest('tbody tr');if(!row)return;const checkbox=row.querySelector('input[type=checkbox]');if(checkbox&&table.hasAttribute('data-selectable')){checkbox.checked=!checkbox.checked;checkbox.dispatchEvent(new Event('change',{bubbles:true}));return;}const anchor=row.querySelector('[data-record-link]');if(!anchor){const details=row.querySelector('[data-usage-id]');if(details){details.focus();details.click();}return;}if(event.ctrlKey||event.metaKey||event.shiftKey||event.button===1){event.preventDefault();window.open(anchor.href,'_blank','noopener');}else if(event.button===0)location.assign(anchor.href);}table.addEventListener('click',activate);table.addEventListener('auxclick',activate);});
document.querySelectorAll('.records-nav-table tbody tr').forEach(row=>Array.from(row.cells).forEach((cell,i)=>cell.dataset.label=row.closest('table').tHead.rows[0].cells[i]?.textContent||''));
const catalogue=document.getElementById('catalogue-import');if(catalogue){let selected=new Map();function synchronize(){(tables[0]?tables[0].rows().nodes().toArray().flatMap(row=>Array.from(row.querySelectorAll('input[name="template_ids[]"]'))):Array.from(catalogue.querySelectorAll('input[name="template_ids[]"]'))).forEach(e=>{if(e.checked)selected.set(e.value,true);else selected.delete(e.value);});const label=catalogue.querySelector('[data-selection-count]');if(label)label.textContent=labels.selected.replace('{count}',String(selected.size));}
document.querySelectorAll('[data-records-select]').forEach(b=>b.addEventListener('click',()=>{const rows=tables[0]?tables[0].rows({search:'applied'}).nodes().toArray():[catalogue];rows.forEach(row=>row.querySelectorAll('input[type=checkbox]').forEach(e=>e.checked=b.dataset.recordsSelect==='all'));synchronize();}));catalogue.addEventListener('change',synchronize);catalogue.addEventListener('submit',()=>{if(!tables[0])return;tables[0].rows().nodes().toArray().forEach(row=>row.querySelectorAll('input[name="template_ids[]"]:checked').forEach(e=>{if(catalogue.contains(e))return;const copy=document.createElement('input');copy.type='hidden';copy.name=e.name;copy.value=e.value;catalogue.append(copy);}));});}
const usage=document.getElementById('usage-config');if(usage){const config=JSON.parse(usage.textContent),dialog=document.getElementById('usage-details');let generation=0;document.addEventListener('click',async e=>{const button=e.target.closest('[data-usage-id]');if(!button)return;const id=Number(button.dataset.usageId);if(!Number.isSafeInteger(id)||id<=0)return;const version=++generation,message=dialog.querySelector('[data-usage-message]'),facts=dialog.querySelector('[data-usage-facts]'),links=dialog.querySelector('[data-usage-links]');facts.replaceChildren();links.replaceChildren();message.textContent=config.loading;dialog.showModal();try{const response=await fetch(config.url+id,{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}}),data=await response.json();if(!response.ok||!data.success||!data.usage)throw Error(config.failed);if(version!==generation||!dialog.open)return;message.textContent='';
const unit=data.usage.cost_currency||config.unknownUnit;
function numeric(value){
    if(value==null)return null;
    if((typeof value==='number'||(typeof value==='string'&&/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?$/i.test(value.trim())))&&Number.isFinite(Number(value)))return value;
    message.textContent=config.warning;
    return null;
}
const cost=value=>numeric(value)===null?'—':Number(value).toFixed(2)+' '+unit;
function fact(label,value){
    const pair=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');
    dt.textContent=label;dd.textContent=value;pair.append(dt,dd);facts.append(pair);
}
Object.entries(config.fields).forEach(([key,label])=>fact(label,key==='total_cost'?cost(data.usage[key]):String(data.usage[key]??'')));
let items;
try{items=JSON.parse(data.usage.items_used);}catch{items=null;}
if(!Array.isArray(items)||!items.length)message.textContent=config.warning;
else items.forEach(item=>{
    if(!item||typeof item!=='object'||Array.isArray(item)){message.textContent=config.warning;return;}
    const name=typeof item.item_name==='string'&&item.item_name.trim();
    if(!name)message.textContent=config.warning;
    fact(name||config.itemsLabel,config.quantityLabel+': '+String(numeric(item.quantity_used??item.quantity)??'—')+' · '+config.unitCostLabel+': '+cost(item.unit_cost)+' · '+config.totalLabel+': '+cost(item.total_cost));
});
links.append(usagePrint(id));
if(config.canFinance&&Number(data.usage.finance_entry_id)>0){const finance=document.createElement('a');finance.className='button secondary';finance.href=config.finance+Number(data.usage.finance_entry_id);finance.textContent=config.financeLabel;links.append(finance);}}catch(error){message.textContent=error.message||config.failed;}});dialog.addEventListener('close',()=>generation++);}
})();
