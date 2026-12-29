/* Canonical finance/provider transports; source records, permissions and accounting remain server-owned. */
(()=>{'use strict';const config=document.getElementById('money-workspace-config');if(!config)return;const c=JSON.parse(config.textContent),L=c.labels,body=document.getElementById('money-rows'),drawer=document.getElementById('money-record-drawer'),confirm=document.getElementById('money-confirm'),search=document.getElementById('money-search'),length=document.getElementById('money-length');let rows=[],page=0,total=0,filter='',version=0,opener=null,current=null,confirmAction=null,confirmOpener=null,readAbort=null,stopLoading=()=>{},hasLoaded=false;const feedback=document.querySelector('.money-ledger-panel>.money-feedback'),retry=document.querySelector('.money-retry');
const security=()=>({name:document.querySelector('meta[name=csrf-name]').content,header:document.querySelector('meta[name=csrf-header]').content,token:document.querySelector('meta[name=csrf-token]').content});function refresh(data){if(typeof data.csrf_token!=='string')return;const s=security();document.querySelector('meta[name=csrf-token]').content=data.csrf_token;document.querySelectorAll('input[type=hidden]').forEach(e=>{if(e.name===s.name)e.value=data.csrf_token;});}
Object.assign(feedback.dataset,c.access);
let sequence=0,lastRefresh=0,lastToken=null;
async function request(url,values,method='POST',signal){
    if(retired)throw Error(L.denied);
    const id=++sequence,s=security();
    if(values)values.set(s.name,s.token);
    const response=await fetch(url,{
        method,signal,credentials:'same-origin',cache:'no-store',
        // A redirected write has no reliable acknowledgement. Never replay it.
        redirect:method==='DELETE'||url===c.supplierUrl||url.endsWith('/mark-paid')?'error':'follow',
        headers:{...window.StudioHeaders,'X-Requested-With':'XMLHttpRequest',[s.header]:s.token},
        body:method==='GET'?undefined:values
    });
    const data=await response.json().catch(()=>null);
    if(signal?.aborted || retired)throw Error(L.failed);
    const reason=window.StudioAccessMessage?.(feedback,response.status,data);
    if(reason||[401,403].includes(response.status)||response.redirected){
        const denied=Error(reason||L.denied);
        // Only this optional overview can fail without invalidating the ledger.
        denied.denied=!(c.mode==='ledger' && url===c.statsUrl && response.status===403
            && !response.redirected && data?.error==='TEAM_SUMMARY_FORBIDDEN');
        throw denied;
    }
    if(!data)throw Error(L.failed);
    // A later response or another form may already have rotated the token.
    if(!signal?.aborted&&id>lastRefresh&&typeof data?.csrf_token==='string'){
        const live=security().token;
        if(live===s.token||live===lastToken){
            lastRefresh=id;
            lastToken=data.csrf_token;
            refresh(data);
        }
    }
    if(!response.ok){
        const error=Error(data?.message||L.failed);
        error.status=response.status;
        error.rejected=response.status<500&&data.success===false;
        throw error;
    }
    return data;
}
const element=(tag,text,cls)=>{const node=document.createElement(tag);if(text!==undefined&&text!==null)node.textContent=String(text);if(cls)node.className=cls;return node;},native=(v,currency)=>Number(v??0).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2})+' '+(/^[A-Z]{3}$/.test(String(currency))&&currency!=='UNKNOWN'?currency:c.currencyUnknown),status=(value,label)=>{const span=element('span',label||c.statuses[value]||value||'—','money-status');span.dataset.state=value||'';return span;},cell=(...nodes)=>{const td=element('td');td.append(...nodes);return td;};
function detailLink(row){
    if(c.mode==='partners')return row.show_link?row.link:null;
    if(c.mode==='ledger')return c.base+'/'+row.id;
    const target=c.base+'/'+(c.mode==='payables'?row.id:row.finance_id)+'?return_to='+encodeURIComponent('finance/'+c.mode);
    return c.mode==='payouts'?target+'#provider-allocation-'+row.id:target;
}
const allocationLabel=row=>L.reviewAllocation+' '+row.id;
// Payables lead with the obligation and payment task; supporting facts remain reachable.
if(['payables','payouts'].includes(c.mode)){
 drawer.dataset.moneyMode=c.mode;
 const container=drawer.querySelector('.money-record-body'),form=drawer.querySelector('#money-payout-form'),actions=drawer.querySelector('.money-record-actions');
 const balance=element('dl',null,'money-record-balance'),term=element('dt',L.due),value=element('dd');value.dataset.moneyOutstanding='';value.dir='ltr';balance.append(term,value);
 const details=element('section',null,'money-record-secondary'),summary=element('h3',c.detailsLabel,'section-heading');details.append(summary,drawer.querySelector('.money-record-facts'),drawer.querySelector('[data-money-record-description]'));if(form){const help=element('div',null,'money-record-task-help');for(const node of Array.from(form.children).filter(e=>e.matches('h3,p:not([data-money-mutation-error])')))help.append(node);details.append(help);}
 container.append(balance,drawer.querySelector('[data-money-record-warning]'));if(form)container.append(form);container.append(actions,details);
}
function reviewLink(row,text){const href=detailLink(row),node=element(href?'a':'button',text||'—','money-review');if(href)node.href=href;else node.type='button';node.dataset.moneyReview=String(row.id);return node;}
const originalAmount=row=>row.amount_original_formatted+' @ '+row.rate_display;
const moneyText=(tag,value)=>{const node=element(tag,value);node.dir='ltr';return node;};
const labeledMoney=(label,value,numeric=true)=>{const wrap=element('small'),bdi=element('bdi',value);if(numeric){bdi.dir='ltr';bdi.className='money-native-amount';}wrap.append(label+': ',bdi);return wrap;};
const positiveId=value=>Number.isSafeInteger(value)&&value>0||
    typeof value==='string'&&/^[1-9]\d*$/.test(value)&&Number.isSafeInteger(Number(value));
const nonblank=value=>typeof value==='string'&&value.trim()!=='';
const displayValue=value=>nonblank(value)||Number.isFinite(value);
function validRow(row){
    if(!row||typeof row!=='object'||Array.isArray(row))return false;
    if(c.mode==='partners'){
        const clinical=row.type==='clinical_provider';
        return (clinical||row.type==='supplier')&&(positiveId(row.id)||(clinical&&row.id===0))&&
            nonblank(row.name)&&displayValue(row.outstanding_label);
    }
    if(!positiveId(row.id)||!nonblank(row.transaction_id))return false;
    if(c.mode==='ledger')return nonblank(row.transaction_type)&&displayValue(row.amount_formatted??row.amount);
    if(c.mode==='payables')return displayValue(row.total_formatted)&&displayValue(row.balance_formatted);
    return c.mode==='payouts'&&positiveId(row.finance_id)&&nonblank(row.provider_name)&&
        nonblank(row.currency)&&nonblank(row.status)&&
        [row.gross_amount,row.provider_share_amount,row.clinic_share_amount,
            row.provider_paid_amount,row.provider_balance_due].every(Number.isFinite);
}
function prepareRows(rows){
    const fragment=document.createDocumentFragment();
    for(const [rowIndex,row] of rows.entries()){
        if(!validRow(row))throw Error();
        const tr=element('tr');
        tr.dataset.reviewKey=String(rowIndex);
        if(c.mode==='ledger'){
            const kind=recordKind(row);
            const label=workspace.dataset.moneyView && Object.hasOwn(c.types,row.transaction_type)
                ? workspace.dataset.moneyView+' '+kind : L.review;
            const button=element('button',null,'button secondary studio-icon-action money-row-review');
            button.type='button';
            button.dataset.studioIcon='eye';
            button.dataset.studioLabel='';
            button.dataset.moneyReview=row.id;
            button.append(element('span',label));
            button.title=label+' · '+row.transaction_id;
            button.setAttribute('aria-label',button.title);
            tr.append(
                cell(reviewLink(row,row.transaction_id),element('small','#'+row.id)),
                cell(element('strong',row.patient_name||row.counterparty_name||'—'),element('small',row.patient_number||row.expense_category||'')),
                cell(element('span',kind,'money-type')),
                cell(moneyText('strong',row.amount_formatted??row.amount),...(row.receipt_refunded_formatted?[labeledMoney(L.linkedRefund||'Refunded',row.receipt_refunded_formatted,true)]:[]),...(row.receipt_net_formatted?[labeledMoney(L.netReceived||'Net',row.receipt_net_formatted,row.payment_status!=='unknown')]:[]),...(row.has_original_currency_delta?[moneyText('small',originalAmount(row))]:[])),
                cell(status(row.payment_status,row.payment_status_label)),
                cell(element('span',row.created_at_formatted||row.created_at||'—')),
                cell(button)
            );
        }
        else if(c.mode==='payables'){const vendor=row.supplier_name||row.counterparty_name||'—';tr.append(cell(reviewLink(row,vendor)),cell(element('strong',row.transaction_id||'#'+row.id)),cell(element('span',c.expenseCategories?.[row.expense_category]||row.expense_category||'—')),cell(element('strong',row.total_formatted)),cell(element('strong',row.balance_formatted)),cell(element('span',row.due_date||row.transaction_date||'—'),element('small',(Number(row.days_past_due)||0)+' '+L.age)),cell(status(row.payment_status)));}
        else if(c.mode==='partners'){tr.append(cell(reviewLink(row,row.name)),cell(element('span',row.type_label||row.type,'money-type')),cell(element('span',row.contact||L.noContact)),cell(element('span',row.activity_label||'')),cell(element('strong',row.outstanding_label??'—'),element('small',row.status_label||'')),cell(element('span',row.last_activity||'—')));}
        else{
            tr.append(
                cell(reviewLink(row,row.provider_name),moneyText('small',row.transaction_id),element('small',allocationLabel(row))),
                cell(element('bdi',row.patient_name||'—')),
                cell(moneyText('strong',native(row.provider_share_amount,row.currency)),
                    element('small',(L.transactionBasis||L.gross)+': '+native(row.gross_amount,row.currency))),
                cell(moneyText('strong',native(row.provider_paid_amount,row.currency))),
                cell(moneyText('strong',native(row.provider_balance_due,row.currency))),
                cell(status(row.status)),cell(element('span',row.created_at_formatted||'—'))
            );
        }
        fragment.append(tr);
    }
    if(!rows.length){
        const row=element('tr'),td=element('td',L.empty);
        td.colSpan=c.mode==='partners'?6:7;
        row.append(td);
        fragment.append(row);
    }
    return fragment;
}
function display(fragment,index,query){
    const results=document.querySelector('.money-results');
    const top=results && page===index && displayedQuery===query ? results.scrollTop : 0;
    page=requested=index;
    displayedQuery=query;
    hasLoaded=true;
    body.replaceChildren(fragment);
    const saved=restoreRow;
    restoreRow=null;
    if(saved || top){
        // Stack labels first. Before that layout, the browser can clamp a deep offset.
        const rendered=version;
        window.StudioGrid?.refresh(table);
        window.requestAnimationFrame(()=>{
            if(rendered!==version || retired || query!==queryKey())return;
            if(!saved){
                results.scrollTop=top;
                return;
            }
            const button=body.querySelector((saved.action?'.money-row-review':'')+'[data-money-review="'+Number(saved.id)+'"]');
            (button||search).focus({preventScroll:true});
            if(button){
                window.scrollTo(0,saved.top);
                button.scrollIntoView({block:'nearest'});
            }else search.scrollIntoView({block:'nearest'});
        });
    }else if(results)results.scrollTop=0;
    document.querySelector('[data-money-range]').textContent=`${L.showing} ${total? page*Number(length.value)+1:0}–${Math.min((page+1)*Number(length.value),total)} ${L.of} ${total}`;
    document.querySelector('[data-money-page]').textContent=String(page+1);
    navigation();
}
// Settle the UI deadline even when fetch or body parsing ignores cancellation.
async function read(controller, url, params, method) {
    const {signal}=controller;
    const cancelled=new Promise((_,reject)=>{
        signal.addEventListener('abort',()=>reject(signal.reason),{once:true});
    });
    const expiry=setTimeout(()=>controller.abort(new DOMException('','TimeoutError')),12000);
    try {
        const data=await Promise.race([request(url,params,method,signal),cancelled]);
        if(!data||data.error||data.success===false)throw Error();
        return data;
    } finally {
        clearTimeout(expiry);
    }
}
const prev=document.querySelector('[data-money-prev]'),next=document.querySelector('[data-money-next]');
const table=body.closest('table');
let timer,requested=0,displayedQuery=null,statsAbort=null;
// Filters remain in the scoped session. Only a short-lived reference travels with a document.
let ledgerRef='',restoreRow=null;
const returnKey='finance-return:'+document.querySelector('meta[name="studio-context"]')?.content;
if(c.mode==='ledger' && c.ledgerReturn){
    const saved=c.ledgerReturn,order=document.getElementById('money-order');
    search.value=saved.search;
    if(Array.from(length.options).some(o=>Number(o.value)===saved.length))length.value=String(saved.length);
    if(Array.from(order.options).some(o=>o.value===saved.sort))order.value=saved.sort;
    requested=Math.floor(saved.start/Number(length.value));
    try{
        const savedRow=JSON.parse(sessionStorage.getItem(returnKey));
        if(savedRow?.ref===new URL(location.href).searchParams.get('ledger_ref')){
            restoreRow=savedRow;
            sessionStorage.removeItem(returnKey);
        }
    }catch{}
}
function queryKey(){
    return JSON.stringify([search.value,length.value,filter,document.getElementById('money-order')?.value,
        document.getElementById('money-status')?.value]);
}
function navigation(){
    const locked=readAbort!==null||displayedQuery!==queryKey();
    const first=page===0,last=(page+1)*Number(length.value)>=total;
    // Native disabling blurs the focused button. Guard its clicks until the read settles.
    prev.setAttribute('aria-disabled',String(locked||first));
    next.setAttribute('aria-disabled',String(locked||last));
    const focused=document.activeElement;
    if(!locked&&((focused===prev&&first)||(focused===next&&last))){
        if(first&&last)search.focus();
        else{
            const other=focused===prev?next:prev;
            other.disabled=false;
            other.focus();
        }
    }
    prev.disabled=locked?focused!==prev:first;
    next.disabled=locked?focused!==next:last;
}
function hideRetry(button,destination){
    if(document.activeElement===button)destination.focus();
    button.hidden=true;
}
function cancelList(){
    clearTimeout(overviewDelay);
    clearTimeout(timer);
    timer=undefined;
    version++;
    readAbort?.abort();
    readAbort=null;
    stopLoading();
    table.removeAttribute('aria-busy');
}
function updating(){
    feedback.textContent=L.loading+(hasLoaded?' '+L.previousResults:'');
    feedback.dataset.error='false';
    feedback.hidden=false;
    hideRetry(retry,search);
    navigation();
}
function clearUnloadedPage(){
    if(hasLoaded)return;
    body.replaceChildren();
    document.querySelector('[data-money-range]').textContent='';
    document.querySelector('[data-money-page]').textContent='';
}
async function load(target=requested){
    if(retired)return;
    cancelList();
    requested=target;
    const size=Number(length.value),query=queryKey();
    if(c.mode==='payables'){
        const q=search.value.trim().toLocaleLowerCase();
        const filtered=(c.localRows||[]).filter(row=>!q||[row?.supplier_name,row?.counterparty_name,row?.transaction_id,
            row?.expense_category,c.expenseCategories?.[row?.expense_category]].some(v=>String(v??'').toLocaleLowerCase().includes(q)));
        const index=Math.min(target,Math.max(0,Math.ceil(filtered.length/size)-1));
        const batch=filtered.slice(index*size,(index+1)*size);
        let fragment;
        try{
            fragment=prepareRows(batch);
        }catch{
            clearUnloadedPage();
            feedback.textContent=L.failed+(hasLoaded?' '+L.retainedResults:'');
            feedback.dataset.error='true';
            feedback.hidden=false;
            navigation();
            return;
        }
        total=filtered.length;
        rows=batch;
        display(fragment,index,query);
        feedback.hidden=true;
        return;
    }
    const controller=readAbort=new AbortController(),requestVersion=version;
    const params=new URLSearchParams({draw:String(version),start:String(target*size),length:length.value,'search[value]':search.value});
    if(c.reviewScope)params.set('scope',c.reviewScope);
    if(c.mode==='partners')params.set('type',filter);
    if(c.mode==='payouts')params.set('status',document.getElementById('money-status').value);
    if(c.mode==='ledger'){
        const [col,dir]=document.getElementById('money-order').value.split(':');
        params.set('order[0][column]',col);
        params.set('order[0][dir]',dir);
    }
    stopLoading=window.StudioLoading.begin(body,{initial:!hasLoaded,columns:table.tHead.rows[0].cells.length});
    updating();
    table.setAttribute('aria-busy','true');
    try{
        const data=await read(controller,c.dataUrl,params,'POST');
        if(requestVersion!==version)return;
        const count=Number(data.recordsFiltered);
        if(!Array.isArray(data.data)||data.recordsFiltered==null||!Number.isSafeInteger(count)||count<0)throw Error();
        // Keep the previous snapshot intact while recovering a vanished last page.
        if(target>0&&target*size>=count)return load(Math.max(0,Math.ceil(count/size)-1));
        const fragment=prepareRows(data.data);
        rows=data.data;
        total=count;
        ledgerRef=data.ledger_ref||'';
        display(fragment,target,query);
        feedback.hidden=true;
    }catch(error){
        if(requestVersion!==version)return;
        if(error.denied)return retire(true,error.message);
        clearUnloadedPage();
        const message=error.name==='TimeoutError'?L.recordsTimeout:L.failed;
        feedback.textContent=message+(hasLoaded?' '+L.retainedResults:'');
        feedback.dataset.error='true';
        retry.hidden=false;
    }finally{
        if(requestVersion===version){
            stopLoading();
            table.removeAttribute('aria-busy');
            readAbort=null;
            navigation();
            maybeLoadOverview();
        }
    }
}
let overviewDelay,overviewObserver,overviewVisible=false,overviewFocusRequested=false,statsRequest;
const overview=c.mode==='ledger' && c.statsUrl ? document.querySelector('.money-summary-panel') : null;
function maybeLoadOverview(){
    clearTimeout(overviewDelay);
    if(!overviewObserver || timer!==undefined || readAbort)return;
    if(overviewFocusRequested)return refreshStats();
    // A short search result can expose the panel just before the user navigates away.
    if(overviewVisible)overviewDelay=setTimeout(refreshStats,250);
}
function stats(){
    if(!overview)return fetchStats();
    preparePrint=async ()=>{
        const request=overviewObserver ? refreshStats() : statsRequest;
        await request;
        if(retired || request!==statsRequest)return false;
        if(overview.getAttribute('data-stats-ready')==='true')return true;
        document.querySelector('.money-stats-retry').focus();
        return false;
    };
    window.navigation?.addEventListener('navigate',event=>{
        if(!event.hashChange && !event.downloadRequest){
            clearTimeout(overviewDelay);
            event.signal.addEventListener('abort',maybeLoadOverview,{once:true});
        }
    });
    window.addEventListener('pagehide',()=>clearTimeout(overviewDelay));
    window.addEventListener('pageshow',event=>{if(event.persisted)maybeLoadOverview();});
    if(!window.IntersectionObserver)return refreshStats();
    // Search focus can bring the overview into view while a filter is still debouncing.
    overviewObserver=new window.IntersectionObserver(entries=>{
        overviewVisible=entries[entries.length-1].isIntersecting;
        maybeLoadOverview();
    });
    overviewObserver.observe(overview);
    overview.addEventListener('focusin',()=>{
        overviewFocusRequested=true;
        maybeLoadOverview();
    },{once:true});
}
function refreshStats(){
    clearTimeout(overviewDelay);
    overviewObserver?.disconnect();
    overviewObserver=null;
    return statsRequest=fetchStats();
}
async function fetchStats(){
    if(!c.statsUrl||retired)return;
    overview?.removeAttribute('data-stats-ready');
    statsAbort?.abort();
    const controller=statsAbort=new AbortController();
    const error=document.querySelector('.money-stats-feedback'),button=document.querySelector('.money-stats-retry');
    const nodes=document.querySelectorAll('[data-money-stat]');
    hideRetry(button,document.querySelector('.money-partner-summary dl')||overview?.querySelector('input')||search);
    error.textContent=L.loading;
    nodes.forEach(node=>node.textContent='—');
    try{
        const data=await read(controller,c.statsUrl,null,'GET');
        if(controller!==statsAbort)return;
        if(overview){
            const period=new URL(c.statsUrl,location.href).searchParams;
            if(['start_date','end_date'].some(key=>data[key]!==period.get(key))
                || Array.from(nodes).some(node=>typeof data[node.dataset.moneyStat]!=='string' || !data[node.dataset.moneyStat].trim()))throw Error();
        }else if(c.mode==='partners'&&Array.from(nodes).some(node=>data[node.dataset.moneyStat]==null))throw Error();
        nodes.forEach(node=>node.textContent=data[node.dataset.moneyStat]??'—');
        error.textContent='';
        overview?.setAttribute('data-stats-ready','true');
    }catch(reason){
        if(controller!==statsAbort)return;
        if(reason.denied)return retire(true,reason.message);
        error.textContent=reason.name==='TimeoutError'?L.totalsTimeout:L.statsFailed;
        button.hidden=false;
    }finally{
        if(controller===statsAbort)statsAbort=null;
    }
}
function facts(label,value,money=false){
    const div=element('div'),definition=(money?moneyText:element)('dd',value??'—');
    div.append(element('dt',label),definition);
    drawer.querySelector('.money-record-facts').append(div);
    return definition;
}
function action(label,url,kind='secondary'){
    const a=element('a',label,'button '+kind);
    a.href=url;
    drawer.querySelector('.money-record-actions').append(a);
}
function actionButton(label,fn,kind='secondary'){
    const button=element('button',label,'button '+kind);
    button.type='button';
    button.addEventListener('click',fn);
    drawer.querySelector('.money-record-actions').append(button);
    return button;
}
async function ask(button,message,fn,valid=()=>!retired){if(drawer.matches('[data-finance-modal-root]')&&drawer.open){await window.StudioFinanceTask?.requestClose(drawer.id);if(drawer.open)return;}if(!valid())return;confirmOpener=button.getClientRects().length?button:opener;confirmAction={fn,valid};confirm.querySelector('[data-money-confirm-message]').textContent=message;confirm.querySelector('[data-money-confirm-error]').hidden=true;confirm.querySelector('[data-money-confirm-go]').disabled=false;confirm.showModal();}confirm.addEventListener('close',()=>{if(!retired&&!confirm.open&&document.activeElement===document.body)confirmOpener?.focus();});confirm.querySelector('[data-money-confirm-go]').addEventListener('click',async event=>{
    const operation=confirmAction,button=event.currentTarget,error=confirm.querySelector('[data-money-confirm-error]');
    const active=()=>confirm.open&&confirmAction===operation&&operation.valid();
    if(!operation||button.disabled||!active())return;
    button.disabled=true;
    error.hidden=true;
    try{
        if(await operation.fn()===false)return;
    }catch(e){
        if(e.denied)return retire(true,e.message);
        if(!active())return;
        error.textContent=e.uncertain?L.financeUnconfirmed:e.message||L.failed;
        error.hidden=false;
        button.disabled=!!e.uncertain;
        if(e.uncertain){
            error.tabIndex=-1;
            error.focus();
        }
        return;
    }
    if(!active())return;
    confirm.close();
    drawer.close();
    if(['payouts','payables'].includes(c.mode)){location.reload();return;}
    await Promise.all([load(),refreshStats()]);
});
function printInvoice(id){
    const form=document.getElementById('money-invoice-print').content.firstElementChild.cloneNode(true);
    form.action=c.base+'/'+id+'/invoice/print';
    const csrf=security();
    form.elements.namedItem(csrf.name).value=csrf.token;
    drawer.querySelector('.money-record-actions').append(form);
}
// A drawer may close while Mark Paid is fetching its own settlement context.
// Only an intentional handoff to the confirmation may survive that close.
let payoutGeneration=0;
drawer.addEventListener('close',()=>{
    if(!drawer.open&&!confirm.open)payoutGeneration++;
});
confirm.addEventListener('close',()=>{
    if(!confirm.open&&!drawer.open)payoutGeneration++;
});
const reviews=document.querySelector('[data-payout-reviews]');
const workspace=document.querySelector('.money-workspace');
let scopeVersion=0,blocked=false,retired=false;
let pendingRefresh=null;
function refreshConfirmedPage(ownsConfirmation){
    if(!ownsConfirmation()||retired)return;
    if(blocked)pendingRefresh=ownsConfirmation;
    else location.reload();
}
function conceal(){
    blocked=true;
    workspace.style.visibility='hidden';
    workspace.inert=true;
    for(const dialog of [drawer,confirm]){
        dialog.style.visibility='hidden';
        dialog.inert=true;
    }
}
function retire(denied, reason) {
    if (retired) return;
    retired = blocked = true;
    scopeVersion++;
    payoutGeneration++;
    cancelList();
    overviewObserver?.disconnect();
    overviewObserver=null;
    overview?.removeAttribute('data-stats-ready');
    statsAbort?.abort();
    statsAbort = null;
    // The provider presentation script runs after this file and needs an intact table.
    if (c.mode === 'partners') workspace.classList.remove('provider-directory');
    const reader = document.querySelector('.grid-reader[open]');
    const restore = workspace.contains(document.activeElement) || reader || document.activeElement === document.body;
    current = opener = confirmOpener = confirmAction = null;
    // An empty authorised page may still print its summary. A retired page cannot.
    rows = null;
    total = 0;
    hasLoaded = false;
    displayedQuery = null;
    clearUnloadedPage();
    document.querySelectorAll('[data-money-stat]').forEach(node => node.textContent = '—');
    document.querySelectorAll('[data-money-export],[data-money-print]').forEach(button => button.disabled = true);
    for (const dialog of [confirm, drawer, reader, document.getElementById('money-supplier-dialog')]) {
        if (dialog?.open) dialog.close();
    }
    reviews?.replaceChildren();
    const recovery = retry.cloneNode(true);
    recovery.hidden = false;
    recovery.textContent = L.reload;
    recovery.addEventListener('click', () => window.StudioCommand.review());
    const notice = element('p', reason || (denied ? L.denied : L.reviewFailed), 'money-feedback');
    notice.dataset.error = 'true';
    notice.setAttribute('role','alert');
    workspace.replaceChildren(notice, recovery);
    workspace.inert = false;
    workspace.style.visibility = '';
    const draft = document.getElementById('finance-create-dialog');
    // Native create clears its draft on close. Keep the original nodes and its
    // unsaved-change guard until the operator explicitly leaves this page.
    if (draft?.open) {
        for (const child of draft.children) {
            child.inert = true;
            child.hidden = true;
        }
        for (const type of ['submit','cancel','studio:request-close']) {
            draft.addEventListener(type, event => {
                event.preventDefault();
                event.stopImmediatePropagation();
            }, true);
        }
        draft.append(notice, recovery);
        recovery.focus();
    } else if (restore) recovery.focus();
}
async function validateScope(){
    if(!c.reviewScope||retired||document.hidden)return;
    const check=++scopeVersion,focus=document.activeElement;
    conceal();
    try{
        const result=await request(c.base+'/payouts/review-scope',new URLSearchParams({scope:c.reviewScope}),'POST',AbortSignal.timeout(12000));
        if(check!==scopeVersion)return;
        if(result.success!==true)return retire(true);
        const refresh=pendingRefresh;
        pendingRefresh=null;
        if(refresh?.())return location.reload();
        blocked=false;
        for(const node of [workspace,drawer,confirm]){
            node.style.visibility='';
            node.inert=false;
        }
        if(document.activeElement===document.body&&focus?.isConnected)focus.focus({preventScroll:true});
    }catch(error){
        if(check===scopeVersion)retire(error.denied||error.status===404,error.denied ? error.message : null);
    }
}
async function reviewRequest(action,record){
    const params=new URLSearchParams({scope:c.reviewScope,attempt:record.attempt||''});
    try{
        const result=await request(c.base+'/payouts/'+record.payout+'/'+action,params,'POST',AbortSignal.timeout(12000));
        if(result.success!==true||!(/^[a-f0-9]{32}$/).test(result.attempt)||result.payout!==Number(record.payout)
            ||result.finance!==Number(record.finance)||(record.attempt&&record.attempt!==result.attempt))throw Error(L.reviewFailed);
        return result;
    }catch(error){
        if(error.denied)retire(true,error.message);
        else await validateScope();
        throw error;
    }
}
function showReview(record){
    const item=element('div',null,'money-accounting-note');
    const message=element('p',L.previousUnconfirmed);
    const link=element('a','#'+record.finance+' · '+L.reviewAllocation+' '+record.payout,'button secondary');
    link.href=c.base+'/'+record.finance+'?return_to=finance%2Fpayouts#provider-allocation-'+record.payout;
    const button=element('button',L.reviewed,'button secondary');
    button.type='button';
    const remove=()=>{
        item.remove();
        reviews.hidden=!reviews.childElementCount;
    };
    button.addEventListener('click',async()=>{
        if(blocked)return;
        button.disabled=true;
        try{
            await reviewRequest('reviewed',record);
            const restore=!blocked&&!drawer.open&&!confirm.open&&[button,document.body].includes(document.activeElement);
            remove();
            if(restore)(reviews.querySelector('a')||search).focus();
        }catch{
            message.textContent=L.reviewFailed;
            button.disabled=false;
        }
    });
    item.append(message,link,' ',button);
    reviews.append(item);
    reviews.hidden=false;
    return {message,remove};
}
drawer.addEventListener('finance:denied',()=>retire(true));
if(reviews){
    if(c.permissions.edit)c.reviews.forEach(showReview);
    drawer.addEventListener('finance:context-error',validateScope);
    if(c.reviewScope){
        window.addEventListener('focus',validateScope);
        document.addEventListener('visibilitychange',()=>{
            if(retired)return;
            if(document.hidden){scopeVersion++;conceal();}
            else validateScope();
        });
    }
    window.addEventListener('pagehide',()=>{
        payoutGeneration++;
        scopeVersion++;
        document.documentElement.hidden=true;
    });
    window.addEventListener('pageshow',event=>{if(event.persisted)location.reload();});
}
async function markPaid(row,button){
    if(!c.permissions.edit||!drawer.open||current!==row||!button.isConnected)return;
    const generation=++payoutGeneration;
    const owns=()=>!retired&&generation===payoutGeneration&&current===row;
    const valid=()=>!blocked&&owns();
    const url=c.base+'/payouts/'+row.id+'/mark-paid';
    try{
        const context=await window.StudioSettlement.forUrl(url,false,'',row.allocation_reference);
        if(!valid()||!drawer.open||!button.isConnected)return;
        const message=[
            '\u2068'+row.provider_name+'\u2069 · '+allocationLabel(row),
            window.StudioSettlement.describe(context),
            L.cashConfirm.replace('{amount}','\u2066'+native(context.facts.due,row.currency)+'\u2069'),
        ].join('\n');
        await ask(button,message,async()=>{
            const active=()=>owns()&&!drawer.open&&confirm.open;
            // A scope interruption before dispatch requires a fresh confirmation.
            const confirmedAt=scopeVersion;
            const interrupted=()=>{
                if(!active())return true;
                if(!blocked&&confirmedAt===scopeVersion)return false;
                refreshConfirmedPage(active);
                return true;
            };
            if(!active())return false;
            let record;
            try{
                record=await reviewRequest('prepare',{payout:row.id,finance:row.finance_id});
                if(interrupted())return false;
                await reviewRequest('verify',record);
            }catch{
                if(blocked){refreshConfirmedPage(active);return false;}
                throw Error(L.prepareFailed);
            }
            if(interrupted())return false;
            const notice=showReview(record);
            const fields=window.StudioSettlement.fields(new URLSearchParams({payment_method:'cash',attempt:record.attempt}),context);
            let data;
            try{data=await request(url,fields);}
            catch(error){
                if(error.denied)retire(true,error.message);
                else await validateScope();
                if(active())confirm.close();
                return false;
            }
            if(data.success!==true){
                await validateScope();
                if(active())confirm.close();
                return false;
            }
            if(!active()){notice.message.textContent=L.previousPaid;return false;}
            // A failed acknowledgement leaves the review available on reload.
            try{await reviewRequest('reviewed',record);notice.remove();}catch{}
            refreshConfirmedPage(active);
            return false;
        },valid);
    }catch{
        await validateScope();
        if(valid()&&drawer.open)window.StudioDialogs?.notice(window.StudioSettlement?.labels.settlementConflictHelp);
    }
}
function showTransaction(row,identity){
    identity.append(element('span',row.patient_name||row.counterparty_name||'—'),status(row.payment_status,row.payment_status_label));
    facts(row.receipt_net_formatted?(L.originalAmount||L.amount):L.amount,row.amount_formatted??row.amount,true);
    if(row.receipt_voided_formatted)facts(L.linkedVoid||'Amount voided',row.receipt_voided_formatted,true);
    if(row.receipt_refunded_formatted)facts(L.linkedRefund||'Amount refunded',row.receipt_refunded_formatted,true);
    if(row.receipt_net_formatted)facts(L.netReceived||'Net received',row.receipt_net_formatted,row.payment_status!=='unknown');
    if(row.has_original_currency_delta)facts(row.amount_original_currency,originalAmount(row),true);
    facts(L.reference,row.transaction_id);
    facts(L.date,row.created_at_formatted||row.created_at);
    if(row.patient_number)facts(L.patient,row.patient_number);
    const url=c.base+'/'+row.id;
    const withReturn=target=>{
        const link=new URL(target,location.href),source=new URL(location.href);
        const params=new URLSearchParams();
        for(const key of ['start_date','end_date','day_page']){
            const value=source.searchParams.get(key);
            if(value && /^[0-9-]+$/.test(value))params.set(key,value);
        }
        if(ledgerRef)params.set('ledger_ref',ledgerRef);
        link.searchParams.set('return_to','finance'+(params.size?'?'+params:''));
        return link.href;
    };
    const collect=c.permissions.edit&&row.can_record_payment===true;
    if(collect)action(L.payment,withReturn(url)+'#record-payment','primary');
    if(c.permissions.edit&&row.can_correct_receipt===true&&row.correct_url){
        action(L.correctPayment||'Correct payment',withReturn(row.correct_url),collect?'secondary':'primary');
    }
    if(c.permissions.view)action(L.open,withReturn(url),collect||(c.permissions.edit&&row.can_correct_receipt===true)?'secondary':'primary');
    if(c.permissions.view&&row.transaction_type==='invoice')printInvoice(row.id);
    if(c.permissions.edit&&row.edit_mode!=='locked'){
        const label = row.transaction_type === 'invoice' ? L.internalNote
            : row.edit_mode === 'details' ? L.editDetailsOnly : L.edit;
        action(label,withReturn(url+'/edit'));
    }
    if(c.permissions.delete&&row.transaction_type==='expense'&&row.payment_status==='pending')actionButton(L.delete,event=>ask(event.currentTarget,L.confirmDelete,async()=>{
        let data;
        try {
            data=await request(url,new URLSearchParams(),'DELETE',AbortSignal.timeout(30000));
            if(typeof data.success!=='boolean')throw Error();
        } catch(error) {
            if(!error.denied&&!error.rejected)throw Object.assign(Error(L.financeUnconfirmed),{uncertain:true});
            throw error;
        }
        if(!data.success)throw Error(data.message||L.failed);
    }), 'destructive');
}
function showPartner(row,identity,warning){
    if(row.status_label)identity.append(element('span',row.status_label));
    const clinical=row.type==='clinical_provider';
    if(clinical&&row.id===0){
        warning.textContent=L.guestGroupHelp;
        warning.hidden=false;
    }
    facts(L.contact,row.contact||L.noContact);
    facts(L.activity,row.activity_label);
    facts(L.due,row.outstanding_label);
    facts(L.date,row.last_activity);
    const hasLink=row.show_link&&row.link;
    if(hasLink)action(row.link_label||L.open,row.link,'primary');
    if(clinical&&c.permissions.view&&(!hasLink||row.link!==c.base+'/payouts')){
        action(L.payouts,c.base+'/payouts',hasLink?'secondary':'primary');
    }
}
function preparePayment(row,payable,due,display,record){
    drawer.querySelector('[data-money-outstanding]').textContent=display;
    const form=document.getElementById('money-payout-form');
    if(!form)return;
    form.hidden=!payable;
    drawer.querySelector('[data-money-task-footer]').hidden=!payable;
    form.reset();
    form.querySelector('[data-money-mutation-error]').hidden=true;
    document.querySelector('[form=money-payout-form][type=submit]').disabled=false;
    form.elements.amount.max=String(due);
    form.elements.amount.value=Number(due).toFixed(2);
    form.querySelector('[data-payout-maximum]').textContent=L.maximum+': '+display;
    syncLiquidity();
    form.dataset.settlementUrl=c.base+(c.mode==='payouts'?'/payouts/':'/')+row.id+'/payments';
    form.dataset.allocationReference=row.allocation_reference||'';
    form.querySelector('.finance-task-context[data-current-settlement-facts]')?.remove();
    for(const key of ['request_key','settlement_revision'])form.elements.namedItem(key)?.remove();
    form.querySelector('[data-finance-reconcile]').href=record;
    form.dataset.financeSuccess=record;
    form.querySelector('.finance-task-feedback').hidden=true;
}
function showBill(row,identity){
    identity.append(element('span',row.supplier_name||row.counterparty_name||'—'),status(row.payment_status));
    facts(L.reference,row.transaction_id);
    facts(L.category,c.expenseCategories?.[row.expense_category]||row.expense_category);
    facts(L.amount,row.total_formatted,true);
    if(row.paid_formatted!==undefined)facts(L.paid,row.paid_formatted,true);
    facts(L.dueDate,row.due_date||row.transaction_date);
    facts(L.age,row.days_past_due||0);
    const record=detailLink(row),payable=c.permissions.edit&&row.can_record_payment===true;
    action(L.open,record,payable?'secondary':'primary');
    if(row.supplier_id&&c.permissions.supplier)action(L.supplier,new URL('inventory/suppliers/'+row.supplier_id,c.base+'/../').href);
    preparePayment(row,payable,row.balance_due,row.balance_formatted,record);
}
function showPayout(row,identity,warning){
    const due=native(row.provider_balance_due,row.currency);
    identity.append(element('bdi',row.transaction_id),element('span',allocationLabel(row)),status(row.status));
    if(row.patient_name)identity.append(element('bdi',row.patient_name));
    facts(L.reference,row.transaction_id);
    if(row.patient_name)facts(L.patient,row.patient_name);
    facts(L.transactionBasis||L.gross,native(row.gross_amount,row.currency),true);
    facts(L.share,native(row.provider_share_amount,row.currency),true);
    facts(L.clinicShare,native(row.clinic_share_amount,row.currency),true);
    facts(L.paid,native(row.provider_paid_amount,row.currency),true).dataset.settlementFact='paid';
    facts(L.date,row.created_at_formatted);
    warning.textContent=row.status==='void'?L.voidTitle+' · '+L.voidHelp:L.currencyHelp;
    warning.hidden=row.status!=='void'&&/^[A-Z]{3}$/.test(row.currency);
    const record=detailLink(row);
    const payable=c.permissions.edit&&!['void','paid'].includes(row.status)&&row.provider_balance_due>0;
    action(L.paymentHistory||L.paid,record,payable?'secondary':'primary');
    action(L.open,record.split('#')[0]);
    preparePayment(row,payable,row.provider_balance_due,due,record);
    if(payable)actionButton(L.markPaid,event=>markPaid(row,event.currentTarget));
}
function recordKind(row){
    if(c.mode==='ledger')return c.types[row.transaction_type]||row.transaction_type;
    if(c.mode==='partners')return row.type_label;
    if(c.mode==='payouts')return row.provider_type==='user'?L.clinicUser:L.guestProvider;
    if(row.expense_category==='salaries')return L.salary;
    return row.supplier_id?L.supplier:(c.expenseCategories?.[row.expense_category]||L.payee);
}
function open(row,trigger){
    payoutGeneration++;
    current=row;
    opener=trigger;
    drawer.querySelector('#money-record-title').textContent=c.mode==='partners'?row.name:
        c.mode==='payouts'?row.provider_name:row.transaction_id;
    drawer.querySelector('[data-money-record-kind]').textContent=recordKind(row);
    drawer.querySelector('.money-record-facts').replaceChildren();
    drawer.querySelector('.money-record-actions').replaceChildren();
    const identity=drawer.querySelector('[data-money-record-identity]');
    identity.replaceChildren();
    const warning=drawer.querySelector('[data-money-record-warning]');
    warning.hidden=true;
    drawer.querySelector('[data-money-record-description]').textContent=row.description||'';
    if(c.mode==='ledger')showTransaction(row,identity);
    else if(c.mode==='partners')showPartner(row,identity,warning);
    else if(c.mode==='payables')showBill(row,identity);
    else showPayout(row,identity,warning);
    if(document.getElementById('money-payout-form'))window.StudioFinanceTask?.open(drawer.id,trigger,true);
    else drawer.showModal();
}
drawer.addEventListener('click',event=>{
    if(c.mode!=='ledger'||!ledgerRef||!current||!event.target.closest('a[href]'))return;
    try{sessionStorage.setItem(returnKey,JSON.stringify({ref:ledgerRef,id:current.id,action:opener?.matches('.money-row-review'),top:window.scrollY}));}catch{}
});
drawer.addEventListener('close',()=>{
    if(retired||drawer.open||document.activeElement!==document.body)return;
    const target=opener?.isConnected&&!opener.disabled?opener:search;
    if(target?.isConnected)target.focus();
});
body.addEventListener('click',event=>{if(retired)return;const rowNode=event.target.closest('tr[data-review-key]');if(!rowNode||event.defaultPrevented||event.button!==0||String(getSelection()).trim()||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;const row=rows[Number(rowNode.dataset.reviewKey)];if(!row)return;event.preventDefault();open(row,event.target.closest('a,button')||rowNode.querySelector('a,button'));});
function syncLiquidity(){const form=document.getElementById('money-payout-form');if(!form)return;const check=form.elements.payment_method.value==='check';form.querySelector('[data-money-liquidity]').hidden=!check;form.elements.liquidity_account.disabled=!check;}document.getElementById('money-payment-method')?.addEventListener('change',syncLiquidity);document.getElementById('money-payout-form')?.addEventListener('submit',event=>{event.preventDefault();const form=event.currentTarget;if(!c.permissions.edit||!form.reportValidity()||!current||['void','paid','cancelled'].includes(current.status||current.payment_status))return;const endpoint=c.mode==='payables'?c.base+'/'+current.id+'/payments':c.base+'/payouts/'+current.id+'/payments';window.StudioFinanceTask?.submit(form,endpoint,data=>data.set('amount',Number(form.elements.amount.value).toFixed(2)));});
search.addEventListener('input',()=>{
    if(retired)return;
    cancelList();
    requested=0;
    updating();
    timer=setTimeout(()=>load(0),300);
});
for(const control of [length,document.getElementById('money-order'),document.getElementById('money-status')]){
    control?.addEventListener('change',()=>load(0));
}
const filters=document.querySelectorAll('[data-money-type]');
filters.forEach(button=>button.addEventListener('click',()=>{
    filter=button.dataset.moneyType;
    filters.forEach(b=>{
        const active=b===button;
        b.setAttribute('aria-pressed',String(active));
        b.classList.toggle('primary',active);
        b.classList.toggle('secondary',!active);
    });
    load(0);
}));
prev.addEventListener('click',()=>{if(prev.getAttribute('aria-disabled')==='false')load(page-1);});
next.addEventListener('click',()=>{if(next.getAttribute('aria-disabled')==='false')load(page+1);});
retry.addEventListener('click',()=>load());
document.querySelector('.money-stats-retry')?.addEventListener('click',refreshStats);
const supplier=document.getElementById('money-supplier-form');
supplier?.addEventListener('submit',async event=>{
    event.preventDefault();
    const button=supplier.querySelector('[type=submit]'),error=supplier.querySelector('[data-supplier-error]');
    if(retired||button.disabled||!supplier.reportValidity())return;
    button.disabled=true;
    error.hidden=true;
    try{
        const data=await request(c.supplierUrl,new FormData(supplier),'POST',AbortSignal.timeout(30000));
        if(retired)return;
        if(data.success!==true){
            throw Object.assign(Error(data.message||L.supplierFail),{rejected:data.success===false});
        }
        document.getElementById('money-supplier-dialog').close();
        supplier.reset();
        button.disabled=false;
        await Promise.all([refreshStats(),load()]);
    }catch(e){
        if(retired)return;
        if(e.denied)return retire(true,e.message);
        error.textContent=e.rejected?e.message:L.supplierUnconfirmed;
        error.hidden=false;
        button.disabled=!e.rejected;
    }
});
if (!window.StudioHeaders?.['X-Studio-Context']) return retire(true);
document.querySelector('[data-money-print]')?.addEventListener('click',async event=>{
    const button=event.currentTarget;
    if(button.disabled || !rows || c.permissions?.export !== true)return;
    const focused=document.activeElement===button;
    button.disabled=true;
    try{
        if(preparePrint && !await preparePrint())return;
        if(rows && c.permissions?.export === true)print();
    }finally{
        if(rows && c.permissions?.export === true){
            button.disabled=false;
            if(focused && document.activeElement===document.body)button.focus();
        }
    }
});
document.querySelector('[data-money-export]')?.addEventListener('click',()=>{
    if(!rows || c.permissions?.export !== true)return;
    const fields=c.mode==='payables'?['supplier_name','counterparty_name','transaction_id','expense_category','total_formatted','balance_formatted','due_date','payment_status']:['transaction_id','patient_name','transaction_type','amount_formatted','payment_status','created_at_formatted'];
    const csv=([fields,...rows.map(r=>fields.map(k=>{
        if(k==='amount_formatted')return r.amount_formatted??r.amount;
        if(k==='counterparty_name' && r.supplier_name)return '';
        return r[k]??'';
    }))])
        .map(line=>line.map(value=>{let s=String(value);if(/^[=+@\-\t\r]/.test(s))s="'"+s;return'"'+s.replaceAll('"','""')+'"';}).join(',')).join('\r\n');
    const url=URL.createObjectURL(new Blob(['\ufeff'+csv],{type:'text/csv;charset=utf-8'})),link=document.createElement('a');
    link.href=url;
    link.download='finance-current-page.csv';
    link.click();
    setTimeout(()=>URL.revokeObjectURL(url),1000);
});
let preparePrint;
load();stats();})();
