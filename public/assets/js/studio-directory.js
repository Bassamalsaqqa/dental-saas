/* Bounded server-side lists. Existing routes retain authorization and business authority. */
(() => {
'use strict';
const configNode=document.getElementById('directory-config');if(!configNode)return;
const c=JSON.parse(configNode.textContent),L=c.labels,inventory=c.type==='inventory';
const $=s=>document.querySelector(s),escape=v=>String(v??'').replace(/[&<>"']/g,ch=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[ch]));
const plain=v=>String(v??'').replace(/<[^>]*>/g,'').replace(/&amp;/g,'&').replace(/&lt;/g,'<').replace(/&gt;/g,'>').replace(/&quot;/g,'"').replace(/&#0?39;/g,"'");
const idOf=row=>Number(inventory?row[0]:row.id),nameOf=row=>String(inventory?row[1]:row.name||row.patient_id||'');
const safeId=row=>Number.isSafeInteger(idOf(row))&&idOf(row)>0;
const recordUrl=row=>c.recordBase.replace(/\/$/,'')+'/'+idOf(row),context=url=>{const u=new URL(url,location.origin);u.searchParams.set('return_to',inventory?'inventory':'patients');return u.href;};
const csrf=()=>({name:$('meta[name=csrf-name]')?.content,header:$('meta[name=csrf-header]')?.content,token:$('meta[name=csrf-token]')?.content});
function updateToken(data){if(typeof data?.csrf_token!=='string')return;const m=$('meta[name=csrf-token]');if(m)m.content=data.csrf_token;const name=csrf().name;if(name)document.querySelectorAll('input').forEach(e=>{if(e.name===name)e.value=data.csrf_token;});}
function error(message){$('#directory-error').textContent=message;$('#directory-error').hidden=false;$('#directory-retry').hidden=false;}
let rows=[],selected=null,opener=null,requestVersion=0,abort=null,page=0,lastPage=null,stopLoading=()=>{};
const actions=$('#directory-actions'),remove=$('#directory-delete');
function link(label,url){const a=document.createElement('a');a.className='button secondary';a.textContent=label;a.href=context(url);return a;}
function addFact(label,value){const pair=document.createElement('div'),dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=label;dd.textContent=String(value??'')||'—';pair.append(dt,dd);$('#directory-record-facts').append(pair);}
function openActions(row,trigger){if(!safeId(row))return;selected=row;opener=trigger;$('#directory-record-title').textContent=nameOf(row);const facts=$('#directory-record-facts');facts.replaceChildren();
 if(inventory){[[L.recordId,row[0]],[L.category,c.categories[row[2]]||row[2]],[L.quantity,quantityLabel(row[3])],[L.unitPrice,baseMoney(row[4])],[L.supplier,row[5]],[L.expiry,row[6]],[L.status,plain(row[7])]].forEach(x=>addFact(...x));}
 else{[[L.recordId,row.patient_id],[L.phone,row.phone],[L.email,row.email],[L.birth,row.date_of_birth],[L.gender,c.genders[row.gender]||row.gender],[L.exams,row.examinations]].forEach(x=>addFact(...x));}
 const nav=$('#directory-record-actions');nav.replaceChildren();if(c.can.view)nav.append(link(L.openRecord,recordUrl(row)));if(c.can.edit)nav.append(link(L.editRecord,recordUrl(row)+'/edit'));
 if(!inventory){if(c.can.book)nav.append(link(L.book,c.appBase+'appointment/create?patient_id='+idOf(row)));if(c.can.exam)nav.append(link(L.examination,c.appBase+'examination/create?patient_id='+idOf(row)));if(c.can.treatment)nav.append(link(L.treatment,c.appBase+'treatment/create?patient_id='+idOf(row)));if(c.can.view)nav.append(link(L.chart,c.appBase+'odontogram/'+idOf(row)));}
 if(c.can.delete){const b=document.createElement('button');b.className='button destructive';b.type='button';b.textContent=L.delete;b.addEventListener('click',()=>{$('#directory-delete-name').textContent=nameOf(row);$('#directory-delete-error').hidden=true;actions.close();remove.showModal();});nav.append(b);}actions.showModal();}
actions.addEventListener('close',()=>!remove.open&&opener?.isConnected&&opener.focus());remove.addEventListener('close',()=>opener?.isConnected&&opener.focus());
$('[data-delete-cancel]').addEventListener('click',()=>remove.close());
$('[data-delete-confirm]').addEventListener('click',async e=>{if(!selected||!safeId(selected))return;const b=e.currentTarget;b.disabled=true;const token=csrf();try{const response=await fetch(recordUrl(selected),{method:'DELETE',credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',[token.header]:token.token}});const data=await response.json();updateToken(data);if(!response.ok||data.success!==true)throw Error(typeof data.error==='string'?data.error:typeof data.message==='string'?data.message:L.deleteFailed);remove.close();actions.close();load();loadStats();}catch(err){$('#directory-delete-error').textContent=err.message||L.deleteFailed;$('#directory-delete-error').hidden=false;}finally{b.disabled=false;}});
function quickActions(row) {
 const links=[];
 if(c.can.edit) links.push(link(L.editRecord,recordUrl(row)+'/edit'));
 if(!inventory && c.can.book) links.push(link(L.book,c.appBase+'appointment/create?patient_id='+idOf(row)));
 for(const a of links) a.dataset.studioIcon=a.textContent===L.book?'calendar':'edit';
 return links;
}
function baseMoney(value){const match=/^\$(-?[\d,]+\.\d{2})$/.exec(String(value??''));return match&&c.money?(c.money.position==='after'?match[1]+' '+c.money.symbol:c.money.symbol+match[1]):value;}
function quantityLabel(value){return String(value??'').replace(/^(\d+)\s+(\w+)$/,(_,number,unit)=>number+' '+(c.units[unit]||unit));}
function renderMobile(){const region=$('#directory-mobile-records');if(!region||inventory)return;const fragment=document.createDocumentFragment();for(const row of rows){const card=document.createElement('article'),title=document.createElement('h2'),code=document.createElement('p'),contact=document.createElement('div'),status=document.createElement('p'),nav=document.createElement('nav');card.className='directory-mobile-record';title.textContent=nameOf(row);code.textContent=String(row.patient_id||'');contact.className='directory-mobile-contact';for(const value of [row.phone,row.email]){const p=document.createElement('p');p.dir='auto';p.textContent=value||'\u2014';contact.append(p);}status.textContent=(c.statuses[row.status]||row.status||'')+' · '+L.exams+': '+String(row.examinations??0);if(c.can.view&&safeId(row))nav.append(link(L.openRecord,recordUrl(row)),...quickActions(row));const button=document.createElement('button');button.type='button';button.className='button secondary';button.textContent=L.actions;button.addEventListener('click',()=>openActions(row,button));nav.append(button);card.append(title,code,contact,status,nav);fragment.append(card);}region.replaceChildren(fragment);}
async function loadStats(){const summary=$('.directory-summary');summary.setAttribute('aria-busy','true');try{const r=await fetch(c.statsUrl,{signal:AbortSignal.timeout(12000),credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'}});if(!r.ok)throw Error();const d=await r.json();if(d.error)throw Error();document.querySelectorAll('[data-stat]').forEach(e=>{const value=Number(d[e.dataset.stat]);e.textContent=Number.isFinite(value)?String(value):'—';});}catch{document.querySelectorAll('[data-stat]').forEach(e=>{e.textContent='—';e.title=L.listFailed;});}finally{summary.setAttribute('aria-busy','false');}}
const size=$('#directory-size'), search=$('#directory-search');
const prev=$('#directory-prev'), next=$('#directory-next');
function render(data) {
 const total=Number(data.recordsFiltered??data.recordsTotal), length=Number(size.value);
 const start=page*length;
 const fragment=document.createDocumentFragment();
 function part(tag,value,cls='') {
  const node=document.createElement(tag);
  node.textContent=value==null||value===''?'—':String(value);
  node.className=cls;
  return node;
 }
 rows=data.data;
 if (!rows.length) {
  const tr=document.createElement('tr');
  const td=part('td',L.emptyList);td.colSpan=c.headings.length;tr.append(td);fragment.append(tr);
 }
 for(const row of rows) {
  const tr=document.createElement('tr');
  function cell(...children){
   const td=document.createElement('td');td.dataset.label=c.headings[tr.cells.length]||'';
   td.append(...children);tr.append(td);return td;
  }
  const name=part('strong',row.name), code=part('small',row.patient_id);
  if(safeId(row)&&c.can.view) {
   const a=document.createElement('a');a.href=context(recordUrl(row));a.className='directory-record-link';
   a.append(name,code);cell(a);
  } else cell(name,code);
  const phone=part('span',row.phone,'directory-phone');phone.dir='ltr';
  cell(phone,part('small',row.email));
  const state=part('span',c.statuses[row.status]||row.status,'directory-status');
  if(['active','inactive','archived','pending'].includes(row.status))state.classList.add('is-'+row.status);
  cell(state);
  cell(part('span',row.created_at),part('small',L.exams+': '+(row.examinations??0)));
  if(safeId(row)) {
   const more=part('button',L.actions,'button secondary directory-action');more.type='button';
   more.dataset.studioIcon='more';more.dataset.record=idOf(row);
   cell(...quickActions(row),more).className='row-actions';
  } else cell();
  fragment.append(tr);
 }
 $('#directory-table tbody').replaceChildren(fragment);
 renderMobile();
 $('#directory-count').textContent=(total?start+1:0)+'–'+Math.min(start+length,total)+' / '+total;
 prev.disabled=page===0;next.disabled=start+length>=total;
}
async function load(){
 const length=Number(size.value);
 const request={start:page*length,length,draw:requestVersion+1,search:{value:search.value}};
 const version=++requestVersion;abort?.abort();stopLoading();abort=new AbortController();const controller=abort,expiry=setTimeout(()=>controller.abort(),12000);const stopTable=window.StudioLoading.begin(document.querySelector('#directory-table tbody'),{initial:!lastPage,columns:c.headings.length}),stopMobile=window.StudioLoading.begin($('#directory-mobile-records'),{initial:!lastPage,columns:2,rows:3});stopLoading=()=>{stopTable();stopMobile();};$('#directory-loading').textContent=L.loadingList+(lastPage?' '+c.previousResults:'');$('#directory-loading').hidden=false;$('#directory-loading').classList.remove('is-idle');$('#directory-panel')?.setAttribute('aria-busy','true');$('#directory-error').hidden=true;$('#directory-retry').hidden=true;const token=csrf(),body=new URLSearchParams();body.set('draw',request.draw);body.set('start',request.start);body.set('length',request.length);body.set('search[value]',request.search.value);body.set('order[0][column]',inventory?'1':'0');body.set('order[0][dir]',$('#directory-sort').value);if(token.name)body.set(token.name,token.token);
  try{const r=await fetch(c.url,{method:'POST',credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',[token.header]:token.token},body,signal:abort.signal});if([401,403].includes(r.status)||r.redirected){lastPage=null;rows=[];throw Error('access');}if(!r.ok)throw Error();const d=await r.json();if(d.error||!Array.isArray(d.data))throw Error();if(version!==requestVersion)return;updateToken(d);rows=d.data;lastPage=d;stopLoading();if(page>0 && !rows.length){page=Math.max(0,Math.ceil(d.recordsFiltered/length)-1);return load();}
  render(d);}
  catch(err){if(version!==requestVersion)return;error(err.message==='access'?c.requestDenied:L.listFailed+(lastPage?' '+c.previousResults:''));stopLoading();if(!lastPage) render({data:[],recordsFiltered:0});}
  finally{clearTimeout(expiry);if(version===requestVersion){stopLoading();$('#directory-panel')?.removeAttribute('data-initial-loading');$('#directory-loading').classList.add('is-idle');$('#directory-panel')?.setAttribute('aria-busy','false');}}}
$('#directory-table').addEventListener('click',e=>{const b=e.target.closest('[data-record]');if(!b)return;const row=rows.find(r=>idOf(r)===Number(b.dataset.record));if(row)openActions(row,b);});
// Keep text selectable; row navigation must not intercept inline controls or a drag selection.
function navigateRow(event){
 if(event.defaultPrevented||event.target.closest('a,button,input,select,textarea,summary')||String(window.getSelection()||'').trim())return;
 if(event.type==='click'&&event.button!==0||event.type==='auxclick'&&event.button!==1)return;
 const anchor=event.target.closest('tbody tr')?.querySelector('.directory-record-link');if(!anchor)return;
 if(event.type==='auxclick'||event.ctrlKey||event.metaKey||event.shiftKey){event.preventDefault();window.open(anchor.href,'_blank','noopener');}else location.assign(anchor.href);
}
$('#directory-table').addEventListener('click',navigateRow);
$('#directory-table').addEventListener('auxclick',navigateRow);
let timer;
function reset(){clearTimeout(timer);page=0;load();}
search.addEventListener('input',()=>{
 clearTimeout(timer);abort?.abort();requestVersion++;stopLoading();
 timer=setTimeout(reset,250);
});
prev.addEventListener('click',()=>{if(page>0){page--;load();}});
next.addEventListener('click',()=>{page++;load();});
size.addEventListener('change',reset);
$('#directory-sort').addEventListener('change',reset);
$('#directory-retry').addEventListener('click',()=>{load();loadStats();});
load();loadStats();
function exportRows(){return rows.map(r=>inventory?[r[0],r[1],r[2],r[3],baseMoney(r[4]),r[5],r[6],plain(r[7])]:[r.patient_id,r.name,r.phone,r.email,c.statuses[r.status]||r.status,r.created_at]);}
function exportHeaders(){return inventory?[L.recordId,...c.headings.slice(0,-1)]:[L.recordId,L.openRecord,L.phone,L.email,L.status,L.registered];}
document.querySelectorAll('[data-export]').forEach(button=>button.addEventListener('click',()=>{
 if(button.dataset.export==='print'){window.print();return;}
 const data=exportRows();if(!data.length)return;
 try{const csv=v=>{let value=String(v??'');if(/^[=+@\-\t\r]/.test(value))value="'"+value;return '"'+value.replace(/"/g,'""')+'"';};
 const content='\uFEFF'+[exportHeaders(),...data].map(row=>row.map(csv).join(',')).join('\r\n');
 const url=URL.createObjectURL(new Blob([content],{type:'text/csv;charset=utf-8'})),a=document.createElement('a');a.href=url;a.download=c.type+'-current-page.csv';a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
 }catch{error(L.exportFailed);}
}));
document.querySelectorAll('.directory-tools').forEach(d=>d.addEventListener('keydown',e=>{if(d.tagName==='DETAILS'&&e.key==='Escape'){d.open=false;d.querySelector('summary').focus();}}));
document.addEventListener('studio:patient-created',()=>{if(!inventory){load();loadStats();}});
})();