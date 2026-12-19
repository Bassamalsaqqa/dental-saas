/* Inventory-only pilot: local rendering, existing server-side queries and authority. */
(()=>{'use strict';
const config=document.getElementById('stock-config');if(!config)return;
const c=JSON.parse(config.textContent),L=c.labels,$=id=>document.getElementById(id),table=$('stock-table'),tbody=$('stock-rows'),search=$('stock-search'),sort=$('stock-sort'),size=$('stock-size'),loading=$('stock-loading'),empty=$('stock-empty'),error=$('stock-error'),drawer=$('stock-item-dialog'),remove=$('stock-delete-dialog');
let page=0,total=0,filtered=0,rows=[],batchDates={},expiryAlerts={},pending=null,version=0,timer,selected=null,opener=null,statsPending=false,statsAgain=false,loaded=false,stop=()=>{};
const params=new URLSearchParams(location.search);
search.value=params.get('search')||'';
if(/^[1-9]\d{0,5}$/.test(params.get('page')))page=Number(params.get('page'))-1;
if([...size.options].some(option=>option.value===params.get('size')))size.value=params.get('size');
const initialSort=(params.get('sort')||'').replace('_',':');
if([...sort.options].some(option=>option.value===initialSort))sort.value=initialSort;
let returnTarget='inventory';
const plain=value=>String(value??'').replace(/<[^>]*>/g,'').replace(/&amp;/g,'&').replace(/&lt;/g,'<').replace(/&gt;/g,'>').replace(/&quot;/g,'"').replace(/&#0?39;/g,"'");
const id=row=>Number(row[0]),safe=row=>Number.isSafeInteger(id(row))&&id(row)>0;
const path=(row,suffix='')=>{const url=new URL(c.recordBase.replace(/\/$/,'')+'/'+id(row)+suffix,location.origin);url.searchParams.set('return_to',returnTarget);return url.href;};
const security=()=>({name:document.querySelector('meta[name="csrf-name"]').content,header:document.querySelector('meta[name="csrf-header"]').content,token:document.querySelector('meta[name="csrf-token"]').content});
function updateToken(data){if(typeof data?.csrf_token!=='string')return;document.querySelector('meta[name="csrf-token"]').content=data.csrf_token;const name=security().name;document.querySelectorAll('input[type=hidden]').forEach(input=>{if(input.name===name)input.value=data.csrf_token;});}
function quantity(row){const raw=String(row[3]??''),match=/^(-?\d+(?:\.\d+)?)\s+(.*)$/.exec(raw);return match?{number:match[1],unit:c.units[match[2]]||match[2],zero:Number(match[1])===0}:{number:raw,unit:'',zero:false};}
function money(raw){const match=/^\$(-?[\d,]+\.\d{2})$/.exec(String(raw??''));return match?(c.currency.position==='after'?match[1]+' '+c.currency.symbol:c.currency.symbol+match[1]):String(raw??'—');}
function date(raw){if(!/^\d{4}-\d{2}-\d{2}$/.test(String(raw)))return L.stockNoExpiry;try{return new Intl.DateTimeFormat(c.locale,{day:'numeric',month:'short',year:'numeric',numberingSystem:'latn',timeZone:'UTC',calendar:'gregory'}).format(new Date(raw+'T12:00:00Z'));}catch{return raw;}}
function element(tag,className,text){const el=document.createElement(tag);if(className)el.className=className;if(text!==undefined)el.textContent=String(text);return el;}
function tag(text,tone='rust'){return element('span','stock-tag stock-tag--'+tone,text);}
const headers=Array.from(table.querySelectorAll('th')).map(th=>th.textContent);
function cell(tr,index){const td=element('td');td.dataset.label=headers[index];tr.append(td);return td;}
function expiryFacts(row) {
    const dates = batchDates[id(row)];
    const alerts = expiryAlerts[id(row)] || {};
    return [
        [L.itemExpiry, row[6], alerts.expiry_date],
        [L.batchExpiry, dates?.batch_expiry, alerts.batch_expiry],
        [L.batchReviewDate, dates?.review_expiry, alerts.review_expiry]
    ].filter(([, value]) => /^\d{4}-\d{2}-\d{2}$/.test(String(value)));
}
function expiryTag(key) {
    return tag(L[key], ['expiredLabel', 'batchExpired'].includes(key) ? 'rust' : 'amber');
}
function showExpiry(cell, row) {
    const facts = expiryFacts(row);
    cell.classList.add('stock-expiry');
    if (batchDates[id(row)]?.stock_changed) cell.append(expiryTag('batchStockChanged'));
    else if (!facts.length) cell.append(element('span', 'stock-date', L.stockNoExpiry));
    // Keep every warning ahead of the dates in the fixed-height Studio grid.
    for (const [, , alert] of facts) {
        if (alert) cell.append(expiryTag(alert));
    }
    for (const [label, value] of facts) {
        const time = element('time', 'stock-date', date(value));
        time.dateTime = value;
        cell.append(element('small', 'stock-date', label), time);
    }
}
function render(){tbody.replaceChildren();rows.forEach(row=>{const tr=element('tr');tr.dataset.stockId=String(id(row));const first=cell(tr,0);if(c.can.view&&safe(row)){const anchor=element('a','stock-item-link',row[1]);anchor.href=path(row);first.append(anchor);}else first.append(element('strong','',row[1]));const meta=element('div','stock-item-meta');meta.append(element('span','',c.categories[row[2]]||row[2]),element('span','','#'+id(row)));first.append(meta);
const q=quantity(row),amount=cell(tr,1);const measure=element('div','stock-measure');measure.append(element('strong','stock-quantity'+(q.zero?' is-zero':''),q.number),element('span','stock-unit',q.unit));amount.append(measure);if(q.zero)amount.append(tag(L.stockZero));
cell(tr,2).append(element('span','stock-price',money(row[4])));cell(tr,3).append(element('span','stock-supplier',row[5]||L.stockNoSupplier));showExpiry(cell(tr,4),row);
cell(tr,5).append(element('span','stock-state',plain(row[7])));const actionCell=cell(tr,6);
if(safe(row)&&c.can.edit)actionCell.append(action(L.edit,path(row,'/edit')));
if(safe(row)&&(c.can.view||c.can.edit||c.can.delete)){const button=element('button','stock-manage',L.stockManage);button.type='button';button.dataset.studioIcon='more';button.setAttribute('aria-label',L.stockRowActions+': '+row[1]);button.addEventListener('click',()=>openItem(row,button));actionCell.append(button);}tbody.append(tr);
tr.addEventListener('click',event=>navigate(event,row));tr.addEventListener('auxclick',event=>navigate(event,row));});}
function navigate(event,row){if(!c.can.view||!safe(row)||event.defaultPrevented||event.target.closest('a,button,input,select,textarea,label,summary,[popover]')||String(getSelection()).trim())return;if(event.type==='click'&&event.button!==0||event.type==='auxclick'&&event.button!==1)return;if(event.type==='auxclick'||event.ctrlKey||event.metaKey||event.shiftKey){event.preventDefault();window.open(path(row),'_blank','noopener');}else location.assign(path(row));}
function countText(){const count=filtered?{from:page*Number(size.value)+1,to:Math.min((page+1)*Number(size.value),filtered),total:filtered}:{from:0,to:0,total:0};let text=search.value.trim()?L.stockFilteredCount:L.stockListCount;Object.entries(count).forEach(([key,value])=>{text=text.replace('{'+key+'}',String(value));});$('stock-result-count').textContent=text;$('stock-page-number').textContent=(page+1)+' / '+Math.max(1,Math.ceil(filtered/Number(size.value)));$('stock-prev').disabled=page===0;$('stock-next').disabled=(page+1)*Number(size.value)>=filtered;}
function setExport(enabled){document.querySelectorAll('[data-stock-export]').forEach(button=>button.disabled=!enabled);}
async function load(){pending?.abort();stop();pending=new AbortController();const controller=pending,expiry=setTimeout(()=>controller.abort(),12000),current=++version;stop=window.StudioLoading.begin($('stock-loading'),{initial:!loaded,columns:3,rows:4});loading.textContent=loaded?L.refreshingList+' '+L.previousResults:L.loadingList;loading.hidden=false;empty.hidden=true;error.hidden=true;table.hidden=!loaded||!rows.length;$('stock-catalogue').setAttribute('aria-busy','true');$('stock-prev').disabled=true;$('stock-next').disabled=true;setExport(false);const token=security(),order=sort.value.split(':'),body=new URLSearchParams({presentation:'studio',draw:String(current),start:String(page*Number(size.value)),length:size.value,'search[value]':search.value.trim(),'order[0][column]':order[0],'order[0][dir]':order[1],[token.name]:token.token});
try{const response=await fetch(c.url,{method:'POST',credentials:'same-origin',signal:pending.signal,headers:{'X-Requested-With':'XMLHttpRequest',[token.header]:token.token},body});if(([401,403].includes(response.status)||response.redirected)){loaded=false;rows=[];tbody.replaceChildren();table.hidden=true;throw Error('access');}if(!response.ok)throw Error();const data=JSON.parse((await response.text()).replace(/^\uFEFF/,''));if(current!==version)return;if(data.error||!Array.isArray(data.data))throw Error();updateToken(data);total=Number(data.recordsTotal)||0;filtered=Number(data.recordsFiltered)||0;const last=Math.max(0,Math.ceil(filtered/Number(size.value))-1);if(page>last){page=last;load();return;}returnTarget='inventory?'+new URLSearchParams({page:String(page+1),size:size.value,sort:sort.value.replace(':','_'),search:body.get('search[value]')});
const nextRows = data.data.filter(row => Array.isArray(row) && safe(row));
const nextAlerts = data.expiry_alerts || {};
const dayChanged = /^\d{4}-\d{2}-\d{2}$/.test(data.clinic_today) && c.today !== data.clinic_today;
// A changed row or a page with more warnings than the clinic count invalidates it.
const previous = new Set(rows.map(id));
const alertsChanged = nextRows.some(row => data.batch_dates?.[id(row)]?.stock_changed
    || (previous.has(id(row)) && JSON.stringify(expiryAlerts[id(row)]) !== JSON.stringify(nextAlerts[id(row)])));
const visible = Object.values(nextAlerts).map(alerts => Object.values(alerts));
const exceeds = (stat, a, b) => visible.filter(tags => tags.includes(a) || tags.includes(b)).length
    > Number(document.querySelector('[data-stock-stat=' + stat + ']').textContent);
if (dayChanged || alertsChanged || exceeds('expired_items', 'expiredLabel', 'batchExpired')
    || exceeds('batch_review_items', 'itemExpiryReview', 'batchReview')) {
    if (dayChanged) c.today = data.clinic_today;
    document.querySelectorAll('.stock-alert--rust [data-stock-stat]').forEach(el => el.textContent = '—');
    document.querySelector('.stock-alert--rust').classList.remove('is-clear');
    stats();
} else if (!$('stock-stats-error').hidden) {
    stats();
}
batchDates=data.batch_dates||{};expiryAlerts=nextAlerts;rows=nextRows;stop();loaded=true;render();table.hidden=rows.length===0;empty.hidden=rows.length!==0;countText();setExport(rows.length>0);
}catch(e){if(current===version){error.querySelector('p').textContent=e.message==='access'?L.requestDenied:L.stockLoadFailed+(loaded?' '+L.previousResults:'');error.hidden=false;$('stock-result-count').textContent='';$('stock-page-number').textContent='—';}}
finally{clearTimeout(expiry);if(current===version){stop();loading.hidden=true;$('stock-catalogue').removeAttribute('aria-busy');}}}
async function stats() {
    if (statsPending) {
        statsAgain = true;
        return;
    }
    statsPending = true;
    $('stock-stats-error').hidden = true;
    try {
        const response = await fetch(c.statsUrl, {
            signal: AbortSignal.timeout(12000),
            credentials: 'same-origin',
            headers: {'X-Requested-With':'XMLHttpRequest'}
        });
        if ([401,403].includes(response.status) || response.redirected) {
            statsAgain = false;
            loaded = false;
            rows = [];
            tbody.replaceChildren();
            table.hidden = true;
            throw Error('access');
        }
        if (!response.ok) throw Error();
        const data = JSON.parse((await response.text()).replace(/^\uFEFF/,''));
        if (data.error) throw Error();
        updateToken(data);
        if (statsAgain) return;
        document.querySelectorAll('[data-stock-stat]').forEach(el => {
            const value = Number(data[el.dataset.stockStat]);
            el.textContent = Number.isFinite(value) ? String(value) : '—';
        });
        const shortages = Number(data.low_stock_items) + Number(data.out_of_stock_items);
        document.querySelector('.stock-alert--amber').classList.toggle('is-clear', Number.isFinite(shortages) && shortages === 0);
        document.querySelector('.stock-alert--rust').classList.toggle('is-clear', Number(data.expired_items) === 0 && Number(data.batch_review_items) === 0);
    } catch {
        $('stock-stats-error').textContent = L.stockStatsFailed;
        $('stock-stats-error').hidden = false;
    } finally {
        statsPending = false;
        if (statsAgain) {
            statsAgain = false;
            stats();
        }
    }
}
function fact(label,value){const group=element('div');group.append(element('dt','',label),element('dd','',value||'—'));$('stock-item-facts').append(group);}
function action(label,url,primary=false){const a=element('a','button '+(primary?'primary':'secondary'),label);a.href=url;return a;}
function openItem(row,button){selected=row;opener=button;$('stock-item-title').textContent=row[1];$('stock-item-facts').replaceChildren();const q=quantity(row);[[L.recordId,'#'+id(row)],[L.category,c.categories[row[2]]||row[2]],[L.recordedStock,q.number+' '+q.unit],[L.unitPrice,money(row[4])],[L.supplier,row[5]||L.stockNoSupplier],[L.status,plain(row[7])]].forEach(([label,value])=>fact(label,value));const flags=$('stock-item-flags');flags.replaceChildren();if(q.zero)flags.append(tag(L.stockZero));
if (batchDates[id(row)]?.stock_changed) flags.append(expiryTag('batchStockChanged'));
if (!/^\d{4}-\d{2}-\d{2}$/.test(String(row[6]))) fact(L.itemExpiry, L.stockNoExpiry);
for (const [label, value, alert] of expiryFacts(row)) {
    fact(label, date(value));
    if (alert) flags.append(expiryTag(alert));
}
const nav=$('stock-item-actions');nav.replaceChildren();if(c.can.view)nav.append(action(L.stockShowRecord,path(row),true));if(c.can.edit)nav.append(action(L.editRecord,path(row,'/edit')));if(c.can.delete){const button=element('button','button stock-destructive',L.delete);button.type='button';button.addEventListener('click',()=>{$('stock-delete-name').textContent=row[1];$('stock-delete-error').hidden=true;drawer.close();remove.showModal();});nav.append(button);}drawer.showModal();}
drawer.addEventListener('close',()=>{if(!remove.open)opener?.focus();});remove.addEventListener('close',()=>opener?.focus());$('stock-delete-cancel').addEventListener('click',()=>remove.close());$('stock-delete-confirm').addEventListener('click',async event=>{if(!selected||!safe(selected))return;const button=event.currentTarget;button.disabled=true;const token=security();try{const response=await fetch(path(selected),{method:'DELETE',credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',[token.header]:token.token}});const data=await response.json();updateToken(data);if(!response.ok||data.success!==true)throw Error();remove.close();load();stats();search.focus();}catch{$('stock-delete-error').textContent=L.deleteFailed;$('stock-delete-error').hidden=false;}finally{button.disabled=false;}});
search.addEventListener('input',()=>{clearTimeout(timer);pending?.abort();version++;stop();timer=setTimeout(()=>{page=0;load();},300);});$('stock-search-form').addEventListener('submit',event=>{event.preventDefault();clearTimeout(timer);page=0;load();});sort.addEventListener('change',()=>{page=0;load();});size.addEventListener('change',()=>{page=0;load();});$('stock-prev').addEventListener('click',()=>{if(page>0){page--;load();}});$('stock-next').addEventListener('click',()=>{if((page+1)*Number(size.value)<filtered){page++;load();}});$('stock-retry').addEventListener('click',()=>{load();stats();});$('stock-clear').addEventListener('click',()=>{search.value='';page=0;load();search.focus();});
document.querySelectorAll('[data-stock-export]').forEach(button=>button.addEventListener('click',()=>{if(!rows.length)return;if(button.dataset.stockExport==='print'){window.print();return;}try{const quote=value=>{let text=String(value??'');if(/^[=+@\-\t\r]/.test(text))text="'"+text;return '"'+text.replace(/"/g,'""')+'"';};
const data = [[L.recordId, headers[0], L.category, ...headers.slice(1,4), L.itemExpiry, L.batchExpiry, L.batchReviewDate, headers[5], L.expiryAlerts],
    ...rows.map(row => {
        const dates = batchDates[id(row)];
        const alerts = dates?.stock_changed ? L.batchStockChanged
            : expiryFacts(row).filter(([, , key]) => key).map(([, , key]) => L[key]).join(' · ');
        return [row[0], row[1], c.categories[row[2]] || row[2], row[3], money(row[4]), row[5],
            row[6], dates?.batch_expiry, dates?.review_expiry, plain(row[7]), alerts];
    })];
const csv='\uFEFF'+data.map(row=>row.map(quote).join(',')).join('\r\n'),url=URL.createObjectURL(new Blob([csv],{type:'text/csv;charset=utf-8'})),link=document.createElement('a');link.href=url;link.download='inventory-current-page.csv';link.click();setTimeout(()=>URL.revokeObjectURL(url),1000);}catch{error.querySelector('p').textContent=L.exportFailed;error.hidden=false;}}));
document.querySelectorAll('.stock-menu').forEach(menu=>{menu.addEventListener('keydown',event=>{if(menu.tagName==='DETAILS'&&event.key==='Escape'){menu.open=false;menu.querySelector('summary').focus();}});document.addEventListener('click',event=>{if(menu.tagName==='DETAILS'&&!menu.contains(event.target))menu.open=false;});});load();stats();
})();
