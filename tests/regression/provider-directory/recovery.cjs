// node tests/regression/provider-directory/recovery.cjs
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const configs = JSON.parse(execFileSync('php',[__dirname+'/recovery.php']));
const shared=fs.readFileSync(__dirname+'/../../../public/assets/js/studio.js','utf8');
const access=shared.slice(shared.indexOf('window.StudioAccessMessage ='),shared.indexOf('window.StudioCommand ='));
const scripts = ['studio-loading','studio-money'].map(name =>
    fs.readFileSync(__dirname+'/../../../public/assets/js/'+name+'.js','utf8'));
const flush = () => new Promise(resolve=>setImmediate(resolve));
const page = (name,count=50) => ({recordsFiltered:count,data:name?[{name,id:1,type:'supplier',outstanding_label:'0.00'}]:[]});

const totalsData=total_combined=>({total_combined,active_suppliers:0,total_providers:0,outstanding_label:'0.00'});
function fixture(locale,mode='partners',role='both',invalidFirst=false){
    const config=structuredClone(configs[locale][mode]);
    const nodes=new Map(),calls=[],timers=new Map(),exports=[];
    let now=0,id=0;
    class Element {
        constructor(tag='div'){
            this.tagName=tag.toUpperCase();
            this.dataset={};
            this.children=[];
            this.events={};
            this.style={};
            this.value='';
            this.classList={toggle(){},remove(){}};
        }
        set textContent(value){this.text=String(value);}
        get textContent(){return this.text??this.children.map(n=>n.textContent).join('');}
        set disabled(value){
            this.inactive=value;
            if(value&&document.activeElement===this)document.activeElement=document.body;
        }
        get disabled(){return !!this.inactive;}
        getAttribute(k){return this[k]??null;}
        setAttribute(k,v){this[k]=v;}
        removeAttribute(k){delete this[k];}
        append(...items){
            for(const n of items){
                if(n.tagName==='FRAGMENT')this.append(...n.children);
                else{n.parent=this;this.children.push(n);}
            }
        }
        contains(node){return node===this||this.children.some(child=>child.contains(node));}
        get isConnected(){return this.parent?this.parent.isConnected:!!this.root;}
        replaceChildren(...items){for(const child of this.children)child.parent=null;this.children=[];this.append(...items);}
        remove(){if(this.parent)this.parent.children=this.parent.children.filter(n=>n!==this);this.parent=null;this.root=false;}
        cloneNode(){return new Element(this.tagName);}
        querySelector(k){return get(k);}
        closest(k){return get(k);}
        addEventListener(k,fn){(this.events[k]??=[]).push(fn);}
        fire(k,event={}){for(const fn of this.events[k]||[])fn({currentTarget:this,preventDefault(){},...event});}
        focus(){if(!this.disabled&&!this.hidden)document.activeElement=this;}
        click(){if(!this.disabled)this.fire('click');}
        matches(){return false;}
        getClientRects(){return [1];}
        showModal(){this.open=true;document.activeElement=this;}
        close(){
            if(!this.open)return;
            this.open=false;
            if(document.activeElement===this)document.activeElement=document.body;
            setImmediate(()=>this.fire('close'));
        }
        reset(){}
        reportValidity(){return true;}
    }
    const partners=mode==='partners',ledger=mode==='ledger',inventory=role!=='finance',finance=role!=='inventory';
    const allowed=new Set([
        '#money-workspace-config','#money-rows','#money-record-drawer','#money-confirm','#money-search','#money-length',
        'table','.money-ledger-panel>.money-feedback','.money-retry','[data-money-next]','[data-money-prev]',
        '[data-money-range]','[data-money-page]','meta[name=csrf-name]','meta[name=csrf-header]','meta[name=csrf-token]',
        '[data-money-confirm-go]','[data-money-confirm-message]','[data-money-confirm-error]','.money-record-facts','.money-record-actions','.money-record-body',
        '#money-record-title','[data-money-record-kind]','[data-money-record-identity]','[data-money-record-description]',
        '[data-money-record-warning]','.money-workspace',
        ...(partners||ledger?['.money-stats-feedback','.money-stats-retry']:[]),
        ...(partners?['.money-partner-summary dl']:[]),
        ...(partners&&role==='both'?['#money-supplier-form','#money-supplier-dialog','[type=submit]','[data-supplier-error]']:[]),
        ...(ledger?['#money-order']:[]),
        ...(ledger||mode==='payables'?['[data-money-export]','[data-money-print]']:[]),
        ...(mode==='payouts'?['#money-status','[data-payout-reviews]']:[])
    ]);
    function get(k){
        if(!allowed.has(k))return null;
        if(!nodes.has(k))nodes.set(k,new Element(k==='#money-rows'?'tbody':k.includes('retry')||k.includes('money-next')||k.includes('money-prev')?'button':'div'));
        nodes.get(k).root=true;
        return nodes.get(k);
    }
    const stats=(ledger?['money_received_formatted','money_paid_formatted','recorded_funds_formatted',
        'patients_owe_formatted','clinic_owes_formatted']:partners?[...(inventory?['total_combined','active_suppliers']:[]),
        ...(finance?['total_providers','outstanding_label']:[])]:[]).map(moneyStat=>{
        const node=new Element('dd');node.dataset.moneyStat=moneyStat;return node;
    });
    const filters=(partners&&inventory&&finance?['','supplier','clinical_provider']:[]).map(moneyType=>{
        const node=new Element('button');node.dataset.moneyType=moneyType;return node;
    });
    const stat=stats[0],body=get('#money-rows'),table=get('table'),search=get('#money-search');
    const retry=get('.money-retry'),totals=get('.money-stats-retry'),next=get('[data-money-next]');
    const feedback=get('.money-ledger-panel>.money-feedback'),summary=get('.money-stats-feedback');
    const token=get('meta[name=csrf-token]');
    token.content='initial';
    get('meta[name=csrf-name]').content='csrf_test_name';
    get('meta[name=csrf-header]').content='X-CSRF-TOKEN';
    const hidden=Object.assign(new Element('input'),{name:'csrf_test_name',value:token.content});
    config.permissions.view=finance;
    config.permissions.delete=ledger;
    config.permissions.export=ledger||mode==='payables';
    table.tHead={rows:[{cells:Array(partners?6:7)}]};
    body.append(new Element('tr'));
    get('#money-length').value='10';
    if(ledger)get('#money-order').value='0:desc';
    if(mode==='payables'){
        config.localRows=Array.from({length:10},(_,i)=>({id:String(i+1),transaction_id:'Bill'+i,
            total_formatted:0,balance_formatted:0}));
        config.localRows.push({});
        get('[data-money-page]').textContent='1';
        if(invalidFirst)config.localRows.reverse();
    }
    get('#money-workspace-config').textContent=JSON.stringify(config);
    const document=Object.assign(new Element(),{
        getElementById:k=>get('#'+k),querySelector:get,
        body:new Element('body'),
        querySelectorAll:k=>({'[data-money-stat]':stats,'[data-money-type]':filters,'input[type=hidden]':[hidden]})[k]??[],
        createElement:t=>new Element(t),createDocumentFragment:()=>new Element('fragment'),
    });
    next.disabled=get('[data-money-prev]').disabled=true;
    const context=vm.createContext({
        document,window:new Element(),URLSearchParams,AbortController,AbortSignal,DOMException,Blob,
        location:{href:'https://clinic.test/finance'},
        URL:class extends URL {static createObjectURL(blob){return exports.push(blob);}},
        FormData:class extends FormData {
            constructor(form){
                super();
                assert.equal(form,get('#money-supplier-form'));
                this.append(hidden.name,hidden.value);
                this.append('name','Synthetic');
            }
        },getSelection:()=>'',
        setTimeout(fn,ms){timers.set(++id,{fn,at:now+ms});return id;},clearTimeout:key=>timers.delete(key),
        // Deliberately ignore abort, including after the request deadline.
        fetch(url,options){
            assert.equal(options.headers['X-Studio-Context'],'clinic-a');
            return new Promise((resolve,reject)=>calls.push({url,...options,reject,
            send:(data,status=200)=>resolve({status,ok:status<400,json:async()=>data})}));},
    });
    async function tick(ms){
        const end=now+ms;
        while(true){
            const first=[...timers].sort((a,b)=>a[1].at-b[1].at)[0];
            if(!first||first[1].at>end)break;
            now=first[1].at;timers.delete(first[0]);first[1].fn();await flush();
        }
        now=end;
    }
    context.window.StudioHeaders={'X-Studio-Context':'clinic-a'};
    context.window.StudioCommand={review(){context.reloaded=true;}};
    vm.runInContext(access,context);
    for(const source of scripts)vm.runInContext(source,context);
    return {context,Element,stats,filters,hidden,calls,tick,get,body,table,search,retry,totals,next,feedback,summary,token,stat,document,exports,L:config.labels};
}

async function recovery(locale){
    const {calls,tick,get,body,table,search,retry,totals,next,feedback,summary,token,stat,document,L}=fixture(locale);
    for(const key of ['recordsTimeout','totalsTimeout','statsFailed','denied','retainedResults']){
        assert.ok(L[key]&&!L[key].includes('Studio.'));
        assert.equal(/[ء-ي]/.test(L[key]),locale==='ar');
    }
    await tick(11999);
    assert.equal(body.children.length,5);
    assert.equal(table['aria-busy'],'true');
    await tick(1);
    assert.equal(body.children.length,0);
    assert.equal(body['aria-busy'],'false');
    assert.equal(table['aria-busy'],undefined);
    assert.equal(feedback.textContent,L.recordsTimeout);
    assert.equal(summary.textContent,L.totalsTimeout);
    assert.equal(stat.textContent,'—');
    assert.equal(retry.hidden||totals.hidden,false);
    retry.focus();retry.click();
    assert.equal(document.activeElement,search);
    totals.focus();totals.click();
    assert.equal(document.activeElement,get('.money-partner-summary dl'));
    next.focus();
    assert.notEqual(document.activeElement,next);
    calls[3].send({...totalsData(0),csrf_token:'new'});
    await flush();
    calls[2].send({...page('A'),csrf_token:'older'});
    await flush();
    assert.equal(document.activeElement,get('.money-partner-summary dl'));
    next.focus();
    assert.equal(document.activeElement,next);
    assert.equal(stat.textContent,'0');
    assert.equal(token.content,'new');
    const range=get('[data-money-range]').textContent;
    next.click();next.click();
    assert.equal(calls.length,5);
    calls[0].send({...page('late'),csrf_token:'late'});
    calls[1].reject(Error());
    await flush();
    assert.equal(table['aria-busy'],'true');
    assert.equal(token.content,'new');
    calls[4].send({...page('',0),error:'failed'});
    await flush();
    assert.equal(feedback.textContent,L.failed+' '+L.retainedResults);
    assert.equal(get('[data-money-range]').textContent,range);
    assert.match(body.textContent,/^A.*0/);
    body.fire('click',{button:0,target:{closest:()=>body.children[0]}});
    assert.equal(get('#money-record-title').textContent,'A');
    next.click();
    calls[5].reject(Error());
    await flush();retry.click();
    for(const i of [4,5,6])assert.equal(calls[i].body.get('start'),'10');
    calls[6].send(page('B'));await flush();
    assert.match(get('[data-money-range]').textContent,/11–20/);
    next.click();calls[7].send(page('',1));await flush();
    assert.equal(calls[8].body.get('start'),'0');
    assert.match(body.textContent,/B/);
    calls[8].send(page('C',1));await flush();
    assert.equal(next.disabled,true);
    search.value='س';search.fire('input');await tick(300);
    search.value='سالم';search.fire('input');await tick(300);
    calls[10].send(page('',0));await flush();
    calls[9].send({},403);await flush();
    assert.equal(body.textContent,L.empty);
    assert.equal(retry.hidden,true);
    assert.equal(calls[10].body.get('search[value]'),'سالم');
}
async function races(){
    const {calls,get,tick,body,summary,feedback,stat,token,totals,retry,L}=fixture('en');
    calls[0].send(page('A'));await flush();
    await tick(500);
    get('#money-supplier-form').fire('submit');
    assert.ok(calls[2].body instanceof FormData);
    assert.equal(calls[2].body.get('name'),'Synthetic');
    assert.equal(calls[2].body.get('csrf_test_name'),'initial');
    assert.equal(calls[2].headers['X-CSRF-TOKEN'],'initial');
    calls[2].send({success:true,csrf_token:'saved'});await flush();
    assert.ok(calls[1].signal.aborted);
    assert.equal(calls[3].headers['X-CSRF-TOKEN'],'saved');
    assert.equal(calls[4].headers['X-CSRF-TOKEN'],'saved');
    assert.equal(calls[4].body.get('csrf_test_name'),'saved');
    assert.equal(calls[3].url,'/providers/stats');
    assert.equal(calls[4].url,'/providers/data');
    calls[3].send(totalsData(9));await flush();
    calls[1].send({total_combined:2,csrf_token:'old'});await flush();
    assert.equal(stat.textContent,'9');
    assert.equal(token.content,'saved');
    await tick(12000);
    assert.equal(feedback.textContent,L.recordsTimeout+' '+L.retainedResults);
    assert.equal(summary.textContent,'');
    retry.click();calls[5].send({},403);await flush();
    assert.equal(get('.money-workspace').children[0].textContent,L.denied);
    assert.equal(body.children.length,0);
    assert.equal(stat.textContent,'—');
    get('#money-supplier-form').fire('submit');
    assert.equal(calls.length,6);
    const fresh=fixture('en');
    fresh.calls[1].send({success:false,total_combined:0});fresh.calls[0].send({},500);await flush();
    assert.equal(fresh.summary.textContent,L.statsFailed);
    assert.equal(fresh.feedback.textContent,L.failed);
    fresh.totals.click();fresh.calls[2].send({},401);await flush();
    assert.equal(fresh.get('.money-workspace').children[0].textContent,L.denied);
}
async function changedContext(locale){
    const saved={id:1,transaction_id:'A',transaction_type:'expense',amount:1};
    for(const [index,status,code] of [[0,403,'tenant_context_changed'],[1,422,'tenant_context_missing']]){
        const {calls,get,search,body,context,token,stats,exports,document,tick}=fixture(locale,'ledger');
        const access=configs[locale].ledger.access;
        get('.money-workspace').append(get('#money-record-drawer'));
        assert.equal(/[ء-ي]/.test(access.context),locale==='ar');
        calls[0].send({recordsFiltered:1,data:[saved]});await flush();
        search.value='filter';search.fire('input');await tick(300);
        body.fire('click',{button:0,target:{closest:()=>body.children[0]}});
        assert.ok(get('#money-record-drawer').open);
        calls[index===0?2:1].send({error:{code}},status);await flush();
        const [notice,reload]=get('.money-workspace').children;
        assert.equal(notice.textContent,access.context);
        assert.equal(document.activeElement,reload);
        assert.equal(get('#money-record-drawer').open,false);
        assert.equal(search.value,'filter');
        calls[index===0?1:2].send({recordsFiltered:1,data:[saved],money_received_formatted:99,csrf_token:'late'});
        await flush();
        assert.ok(stats.every(node=>node.textContent==='—'));
        assert.equal(token.content,'initial');
        assert.equal(body.children.length,0);
        get('[data-money-export]').click();
        assert.equal(exports.length,0);
        reload.click();
        assert.ok(context.reloaded);
    }
    const {calls,get,L}=fixture(locale);
    const supplier=get('#money-supplier-form');
    supplier.fire('submit');
    calls[2].send({success:false,message:'Required'},400);await flush();
    assert.equal(get('[type=submit]').disabled,false);
    supplier.fire('submit');
    calls[3].reject(Error());await flush();
    assert.equal(get('[data-supplier-error]').textContent,L.supplierUnconfirmed);
    assert.ok(get('[type=submit]').disabled);
    supplier.fire('submit');
    assert.equal(calls.length,4);
}
async function deletion(locale){
    for(const status of [403,503]){
        const {calls,get,body,L}=fixture(locale,'ledger');
        calls[0].send({recordsFiltered:1,data:[{id:1,transaction_id:'A',transaction_type:'expense',payment_status:'pending',amount:1}]});
        await flush();
        body.fire('click',{button:0,target:{closest:()=>body.children[0]}});
        get('.money-record-actions').children.at(-1).click();
        const go=get('[data-money-confirm-go]');
        go.click();
        assert.equal(calls[2].method,'DELETE');
        assert.equal(calls[2].redirect,'error');
        calls[2].send({error:{code:'tenant_context_changed'}},status);
        await flush();
        if(status===403){
            assert.equal(get('.money-workspace').children[0].textContent,configs[locale].ledger.access.context);
            assert.equal(get('#money-confirm').open,false);
        }else{
            assert.ok(get('#money-confirm').open);
            assert.equal(get('[data-money-confirm-error]').textContent,L.financeUnconfirmed);
        }
        assert.ok(go.disabled);
        go.click();
        assert.equal(calls.length,3);
    }
}
async function changedQuery(){
    const {calls,get,tick,search,next,retry,body,stat,summary,token,L}=fixture('ar');
    calls[0].send(page('Old'));await flush();
    next.click();calls[2].send(page('Second'));await flush();
    const range=get('[data-money-range]').textContent;
    search.value='جديد';search.fire('input');
    get('#money-length').value='100';get('#money-length').fire('change');
    await tick(300);
    assert.equal(calls.length,4);
    calls[3].send({success:false,...page('',0)});await flush();
    assert.equal(get('[data-money-range]').textContent,range);
    assert.match(body.textContent,/Second/);
    assert.ok(next.disabled&&get('[data-money-prev]').disabled);
    retry.click();
    assert.equal(calls[4].body.get('start'),'0');
    assert.equal(calls[4].body.get('length'),'100');
    assert.equal(calls[4].body.get('search[value]'),'جديد');
    get('#money-supplier-form').fire('submit');
    calls[5].send({success:true});await flush();
    calls[1].reject(Error());calls[4].reject(Error());await flush();
    assert.equal(summary.textContent,L.loading);
    assert.equal(body['aria-busy'],'true');
    token.content='another-form';
    calls[7].send({...page('Fresh',1),csrf_token:'obsolete'});await flush();
    assert.equal(token.content,'another-form');
    await tick(12000);
    assert.equal(summary.textContent,L.totalsTimeout);
    assert.equal(stat.textContent,'—');
    assert.match(body.textContent,/Fresh/);
}
async function pagination(locale){
    const {calls,get,next,search,document,body,feedback,L}=fixture(locale);
    const prev=get('[data-money-prev]');
    calls[0].send(page('First',21));await flush();
    next.focus();next.click();next.click();
    assert.equal(calls.length,3);
    assert.equal(next.getAttribute('aria-disabled'),'true');
    assert.equal(document.activeElement,next);
    calls[2].send(page('Middle',21));await flush();
    assert.equal(document.activeElement,next);
    next.click();calls[3].send(page('End',21));await flush();
    assert.ok(next.disabled);
    assert.equal(document.activeElement,prev);
    prev.click();search.focus();calls[4].send(page('Middle',21));await flush();
    assert.equal(document.activeElement,search);
    prev.focus();prev.click();calls[5].send(page('First',21));await flush();
    assert.equal(document.activeElement,next);
    next.click();calls[6].send({recordsFiltered:21,data:[null]});await flush();
    assert.equal(feedback.textContent,L.failed+' '+L.retainedResults);
    assert.equal(document.activeElement,next);
    assert.match(body.textContent,/First/);
    next.click();calls[7].send(page('',0));await flush();
    calls[8].send(page('',0));await flush();
    assert.equal(document.activeElement,search);
    assert.ok(next.disabled&&prev.disabled);
}
async function scopes(locale){
    for(const role of ['inventory','finance','both']){
        const {calls,filters,stats,hidden,token,summary,L,totals}=fixture(locale,'partners',role);
        const values={total_combined:7,active_suppliers:4,total_providers:3,outstanding_label:'20.00 ILS'};
        const visible=Object.fromEntries(stats.map(node=>[node.dataset.moneyStat,values[node.dataset.moneyStat]]));
        calls[1].send({total_combined:7});await flush();
        assert.equal(summary.textContent,L.statsFailed);
        totals.click();calls[2].send({...visible,csrf_token:'rotated'});await flush();
        assert.equal(summary.textContent,'');
        assert.deepEqual(stats.map(node=>node.textContent),Object.values(visible).map(String));
        calls[0].send({...page('A'),csrf_token:'old'});await flush();
        assert.equal(hidden.value,'rotated');
        assert.equal(token.content,'rotated');
        for(const button of (filters.length?[...filters.slice(1),filters[0]]:[])){
            button.click();
            const request=calls.at(-1);
            assert.equal(request.body.get('type'),button.dataset.moneyType);
            assert.equal(request.body.get('start'),'0');
            assert.equal(request.headers['X-CSRF-TOKEN'],'rotated');
            assert.equal(request.body.get('csrf_test_name'),'rotated');
            assert.deepEqual(filters.filter(b=>b['aria-pressed']==='true'),[button]);
            request.send(page('Filtered'));await flush();
        }
    }
}
// The shared transport owns responses. Flush the directory's presentation observers after each change.
async function directoryPresentation(locale) {
    const source=fs.readFileSync(__dirname+'/../../../public/assets/js/studio-providers.js','utf8');
    for (const scope of ['supplier','clinical_provider','both']) {
        const role={supplier:'inventory',clinical_provider:'finance',both:'both'}[scope];
        const {context,Element,body,get,document,table,feedback,calls,search,tick,filters}=fixture(locale,'partners',role);
        const root=new Element(),empty=new Element(),message=new Element(),clear=new Element('button');
        const drawer=get('#money-record-drawer'),close=new Element('button'),heading=new Element('th');
        root.dataset={directoryScope:scope,statusLabel:'status',backLabel:'back',activityLabel:'last'};
        empty.dataset={all:'both',supplier:'supplier',shares:'clinical_provider',noMatch:'no match'};
        empty.querySelector=key=>key==='button'?clear:message;
        table.tHead.rows[0].cells[4]=heading;
        const observers=new Map();
        context.MutationObserver=class {
            constructor(callback){this.callback=callback;}
            observe(node){observers.set(node,this.callback);}
        };
        context.Event=class { constructor(type){this.type=type;} };
        search.dispatchEvent=event=>search.fire(event.type);
        document.querySelector=key=>key==='.provider-directory'?root:get(key);
        root.querySelector=key=>({
            '.provider-empty':empty,'.money-pagination':{before:node=>assert.equal(node,empty)},
            '.money-ledger-panel > .money-feedback':feedback,
            '[data-money-type][aria-pressed="true"]':filters.find(node=>node['aria-pressed']==='true')
        })[key]||get(key);
        drawer.querySelector=key=>key==='[data-close]'?close:get(key);
        close.addEventListener('click',()=>drawer.close());
        body.querySelector=()=>body.children.length===1&&body.children[0].children[0]?.colSpan===6;
        vm.runInContext(source,context);
        assert.ok(empty.hidden);
        calls[0].send(page('',0));await flush();observers.get(body)();
        assert.equal(message.textContent,scope);
        assert.ok(!empty.hidden&&clear.hidden&&table.hidden);
        if (filters.length) {
            filters[1].click();calls.at(-1).send(page('',0));await flush();observers.get(body)();
            assert.equal(message.textContent,'supplier');
        }
        search.value='م';search.fire('input');await tick(300);
        calls.at(-1).send(page('',0));await flush();observers.get(body)();
        assert.equal(message.textContent,'no match');
        assert.equal(clear.hidden,false);
        clear.focus();clear.click();observers.get(feedback)();
        assert.equal(document.activeElement,search);
        assert.ok(empty.hidden&&table.hidden);
        await tick(300);
        assert.equal(calls.at(-1).body.get('search[value]'),'');
        calls.at(-1).send({},503);await flush();observers.get(body)();
        assert.ok(empty.hidden&&!feedback.hidden);
        if(scope==='supplier')assert.equal(heading.textContent,'status');
        const back=get('.money-record-body').children.at(-1);
        assert.equal(back.textContent,'back');
        get('.money-retry').click();
        const row=scope==='clinical_provider'
            ? {type:scope,id:1,name:'Staff',outstanding_label:'12.00 ILS / 4.00 USD'}
            : page('Supplier').data[0];
        calls.at(-1).send({recordsFiltered:1,data:[row]});await flush();observers.get(body)();
        assert.ok(!table.hidden&&empty.hidden);
        const tr=body.children[0],trigger=tr.children[0].children[0];
        tr.querySelector=()=>trigger;
        body.fire('click',{button:0,target:{closest:key=>key.startsWith('tr')?tr:null}});
        const facts=get('.money-record-facts').children;
        for(const fact of facts)fact.querySelector=key=>fact.children[key==='dt'?0:1];
        observers.get(drawer)();
        assert.equal(facts[2].hidden,scope==='supplier');
        assert.equal(facts[3].children[0].textContent,'last');
        back.click();await flush();
        assert.ok(!drawer.open);
        assert.equal(document.activeElement,trigger);
    }
}

async function staffLinks(locale){
    for(const allowed of [false,true]){
        const {calls,body,get}=fixture(locale,'partners','finance');
        const link=allowed?'/users/7':null;
        calls[0].send({recordsFiltered:1,data:[{id:7,name:'Staff',type:'clinical_provider',
            outstanding_label:'—',show_link:allowed,link}]});
        await flush();
        const row=body.children[0],trigger=row.children[0].children[0];
        assert.equal(trigger.tagName,allowed?'A':'BUTTON');
        assert.equal(trigger.href,link??undefined);
        body.fire('click',{button:0,target:{closest:key=>key.startsWith('tr')?row:trigger}});
        assert.equal(get('#money-record-title').textContent,'Staff');
        assert.deepEqual(get('.money-record-actions').children.map(node=>node.href),
            allowed?[link,'/finance/payouts']:['/finance/payouts']);
    }
}

async function malformedLedger(locale){
    const {calls,get,next,body,stats,exports,feedback,L}=fixture(locale,'ledger');
    const saved={id:1,transaction_id:'saved',transaction_type:'expense',amount:0};
    calls[0].send({recordsFiltered:30,data:[saved]});
    calls[1].send(Object.fromEntries(stats.map((node,i)=>[node.dataset.moneyStat,String(i)])));await flush();
    assert.deepEqual(stats.map(node=>node.textContent),['0','1','2','3','4']);
    const range=get('[data-money-range]').textContent;
    for(const data of [[{...saved,transaction_id:'discard'},null],[{}],[{...saved,id:undefined}],
        [{...saved,transaction_id:''}],[{...saved,amount:null}]]){
        next.click();calls.at(-1).send({recordsFiltered:11,data});await flush();
        assert.equal(feedback.textContent,L.failed+' '+L.retainedResults);
        assert.equal(get('[data-money-range]').textContent,range);
        assert.match(body.textContent,/saved/);
    }
    assert.equal(feedback.textContent,L.failed+' '+L.retainedResults);
    assert.equal(get('[data-money-range]').textContent,range);
    assert.equal(get('[data-money-page]').textContent,'1');
    assert.ok(!next.disabled&&get('[data-money-prev]').disabled);
    assert.match(body.textContent,/saved/);
    body.fire('click',{button:0,target:{closest:()=>body.children[0]}});
    assert.equal(get('#money-record-title').textContent,'saved');
    get('#money-record-drawer').close();
    get('[data-money-export]').click();
    const csv=await exports[0].text();
    assert.match(csv,/"saved","","expense","0"/);assert.doesNotMatch(csv,/discard/);
    const order=get('#money-order');
    for(const value of ['0:asc','1:asc','3:desc','0:desc']){
        order.value=value;order.fire('change');
        const request=calls.at(-1),[column,direction]=value.split(':');
        assert.equal(request.body.get('start'),'0');
        assert.equal(request.body.get('order[0][column]'),column);
        assert.equal(request.body.get('order[0][dir]'),direction);
        request.send({recordsFiltered:1,data:[saved]});await flush();
    }
}
async function retainedDrawer(locale){
    for(const moved of [false,true]){
        const {calls,get,body,next,search,document,feedback,L}=fixture(locale);
        const guest={id:0,type:'clinical_provider',name:'Guest',outstanding:null,outstanding_label:'—',
            show_link:true,link:'/finance/payouts'};
        calls[0].send({recordsFiltered:21,data:[guest]});await flush();
        const drawer=get('#money-record-drawer'),row=body.children[0],trigger=row.children[0].children[0];
        const open=()=>body.fire('click',{button:0,target:{closest:key=>key.startsWith('tr')?row:trigger}});
        open();
        assert.equal(get('[data-money-record-warning]').hidden,false);
        assert.equal(get('[data-money-record-warning]').textContent,L.guestGroupHelp);
        assert.deepEqual(get('.money-record-actions').children.map(node=>node.href),['/finance/payouts']);
        drawer.close();await flush();
        assert.equal(document.activeElement,trigger);
        next.click();open();
        calls.at(-1).send({recordsFiltered:21,data:[moved?{...guest,id:undefined}:{}]});await flush();
        assert.equal(feedback.textContent,L.failed+' '+L.retainedResults);
        assert.ok(drawer.open&&trigger.isConnected);
        assert.equal(get('#money-record-title').textContent,'Guest');
        get('.money-retry').click();
        calls.at(-1).send(page('Fresh',21));await flush();
        assert.match(body.textContent,/Fresh/);
        assert.ok(drawer.open&&!trigger.isConnected);
        drawer.close();
        if(moved)next.focus();
        await flush();
        assert.equal(document.activeElement,moved?next:search);
    }
}
async function collateral(locale){
    const ledger=fixture(locale,'ledger');
    ledger.calls[0].send({recordsFiltered:30,data:[
        {id:1,transaction_id:'saved',transaction_type:'expense',amount:0},
        {id:2,transaction_id:'raw',transaction_type:'expense',amount:12.5},
        {id:3,transaction_id:'formatted',transaction_type:'expense',amount:25,amount_formatted:'25.00 ILS'}
    ]});
    ledger.calls[1].send({total_combined:0});await flush();
    assert.match(ledger.body.textContent,/saved.*0/);
    ledger.next.click();ledger.calls[2].send({error:true,data:[]});await flush();
    ledger.get('[data-money-export]').click();
    const exported=await ledger.exports[0].text();
    assert.match(exported,/"saved","","expense","0"/);
    assert.match(exported,/"raw","","expense","12\.5"/);
    assert.match(exported,/"formatted","","expense","25\.00 ILS"/);
    const broken=fixture(locale,'payables','both',true);
    assert.equal(broken.feedback.textContent,broken.L.failed);
    assert.equal(broken.body.children.length,0);
    assert.equal(broken.get('[data-money-page]').textContent,'');
    assert.equal(broken.get('[data-money-range]').textContent,'');
    assert.ok(broken.next.disabled&&broken.get('[data-money-prev]').disabled);
    broken.search.value='Bill9';
    broken.search.fire('input');await broken.tick(300);
    assert.match(broken.body.textContent,/Bill9/);
    assert.equal(broken.get('[data-money-page]').textContent,'1');
    assert.ok(broken.feedback.hidden);
    const bills=fixture(locale,'payables');
    assert.equal(bills.calls.length,0);
    assert.match(bills.body.textContent,/00/);
    const range=bills.get('[data-money-range]').textContent;
    bills.next.click();await flush();
    assert.equal(bills.feedback.textContent,bills.L.failed+' '+bills.L.retainedResults);
    assert.equal(bills.get('[data-money-range]').textContent,range);
    bills.get('[data-money-export]').click();
    assert.match(await bills.exports[0].text(),/Bill9/);
    const payouts=fixture(locale,'payouts');
    assert.equal(payouts.calls[0].body.get('scope'),'scope');
    const payout={id:1,finance_id:2,transaction_id:'TX',provider_name:'Doctor',currency:'USD',status:'paid',
        gross_amount:10,provider_share_amount:5,clinic_share_amount:5,provider_paid_amount:5,provider_balance_due:0};
    payouts.calls[0].send({recordsFiltered:21,data:[payout]});
    await flush();
    assert.match(payouts.body.textContent,/0\.00 USD/);
    assert.equal(payouts.body.children[0].children[0].children[0].href,'/finance/2?return_to=finance%2Fpayouts#provider-allocation-1');
    assert(payouts.body.textContent.includes(payouts.L.reviewAllocation+' 1'));
    for(const bad of [{},{...payout,finance_id:undefined},{...payout,id:0},{...payout,provider_name:''}]){
        payouts.next.click();payouts.calls.at(-1).send({recordsFiltered:21,data:[bad]});await flush();
        assert.match(payouts.body.textContent,/Doctor/);
        assert.equal(payouts.feedback.textContent,payouts.L.failed+' '+payouts.L.retainedResults);
    }
    const workspace=payouts.get('.money-workspace');
    payouts.document.hidden=true;
    payouts.document.fire('visibilitychange');
    assert.equal(workspace.inert,true);
    payouts.document.hidden=false;
    payouts.document.fire('visibilitychange');
    assert.equal(payouts.calls.at(-1).url,'/finance/payouts/review-scope');
    payouts.calls.at(-1).send({success:true});await flush();
    assert.equal(workspace.inert,false);
    payouts.search.fire('input');await payouts.tick(300);
    payouts.get('#money-record-drawer').fire('finance:denied');
    payouts.calls.at(-1).send({...page('stale'),csrf_token:'stale'});await flush();
    assert.equal(payouts.get('.money-workspace').children[0].textContent,payouts.L.denied);
    assert.equal(payouts.token.content,'initial');
}
(async()=>{
    for(const locale of ['en','ar']){
        await recovery(locale);await changedContext(locale);await deletion(locale);await directoryPresentation(locale);await pagination(locale);await scopes(locale);await staffLinks(locale);await malformedLedger(locale);await retainedDrawer(locale);await collateral(locale);
    }
    await races();await changedQuery();
    console.log('Provider recovery and money workspace checks passed');
})();
