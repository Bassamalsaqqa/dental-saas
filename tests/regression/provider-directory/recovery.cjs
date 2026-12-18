// node tests/regression/provider-directory/recovery.cjs
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const configs = JSON.parse(execFileSync('php',[__dirname+'/recovery.php']));
const scripts = ['studio-loading','studio-money'].map(name =>
    fs.readFileSync(__dirname+'/../../../public/assets/js/'+name+'.js','utf8'));
const flush = () => new Promise(resolve=>setImmediate(resolve));
const page = (name,count=5) => ({recordsFiltered:count,data:name?[{name,id:1,outstanding_label:0}]:[]});

function fixture(locale,mode='partners'){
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
            this.classList={toggle(){}};
        }
        set textContent(value){this.text=String(value);}
        get textContent(){return this.text??this.children.map(n=>n.textContent).join('');}
        setAttribute(k,v){this[k]=v;}
        removeAttribute(k){delete this[k];}
        append(...items){
            for(const n of items){
                if(n.tagName==='FRAGMENT')this.append(...n.children);
                else{n.parent=this;this.children.push(n);}
            }
        }
        replaceChildren(...items){this.children=[];this.append(...items);}
        remove(){if(this.parent)this.parent.children=this.parent.children.filter(n=>n!==this);}
        cloneNode(){return new Element(this.tagName);}
        querySelector(k){return get(k);}
        closest(k){return get(k);}
        addEventListener(k,fn){(this.events[k]??=[]).push(fn);}
        fire(k,event={}){for(const fn of this.events[k]||[])fn({currentTarget:this,preventDefault(){},...event});}
        focus(){document.activeElement=this;}
        click(){this.fire('click');}
        showModal(){this.open=true;}
        close(){this.open=false;}
        reset(){}
        reportValidity(){return true;}
    }
    function get(k){
        if(['#money-payout-form','#money-payment-method'].includes(k)||k==='[data-payout-reviews]'&&mode!=='payouts')return null;
        if(!nodes.has(k))nodes.set(k,new Element(k==='#money-rows'?'tbody':'div'));
        return nodes.get(k);
    }
    const stat=get('dd'),body=get('#money-rows'),table=get('table'),search=get('#money-search');
    const retry=get('.money-retry'),totals=get('.money-stats-retry'),next=get('[data-money-next]');
    const feedback=get('.money-ledger-panel>.money-feedback'),summary=get('.money-stats-feedback');
    const token=get('meta[name=csrf-token]');
    token.content='initial';
    stat.dataset.moneyStat='total_combined';
    table.tHead={rows:[{cells:Array(6)}]};
    body.append(new Element('tr'));
    get('#money-length').value='1';
    get('#money-order').value='0:desc';
    if(mode==='payables')config.localRows=[{id:1,total_formatted:0,balance_formatted:0}];
    get('#money-workspace-config').textContent=JSON.stringify(config);
    const document=Object.assign(new Element(),{
        getElementById:k=>get('#'+k),querySelector:get,
        querySelectorAll:k=>k==='[data-money-stat]'?[stat]:[],
        createElement:t=>new Element(t),createDocumentFragment:()=>new Element('fragment'),
    });
    const context=vm.createContext({
        document,window:new Element(),URLSearchParams,AbortController,AbortSignal,DOMException,Blob,
        URL:{createObjectURL:blob=>exports.push(blob)},FormData:class {set(){}},getSelection:()=>'',
        setTimeout(fn,ms){timers.set(++id,{fn,at:now+ms});return id;},clearTimeout:key=>timers.delete(key),
        // Deliberately ignore abort, including after the request deadline.
        fetch(url,options){return new Promise((resolve,reject)=>calls.push({url,...options,reject,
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
    for(const source of scripts)vm.runInContext(source,context);
    return {calls,tick,get,body,table,search,retry,totals,next,feedback,summary,token,stat,document,exports,L:config.labels};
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
    calls[3].send({total_combined:0,csrf_token:'new'});
    await flush();
    calls[2].send({...page('A'),csrf_token:'older'});
    await flush();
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
    for(const i of [4,5,6])assert.equal(calls[i].body.get('start'),'1');
    calls[6].send(page('B'));await flush();
    assert.match(get('[data-money-range]').textContent,/2–2/);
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
    calls[2].send({success:true,csrf_token:'saved'});await flush();
    assert.ok(calls[1].signal.aborted);
    assert.equal(calls[3].url,'/providers/stats');
    assert.equal(calls[4].url,'/providers/data');
    calls[3].send({total_combined:9});await flush();
    calls[1].send({total_combined:2,csrf_token:'old'});await flush();
    assert.equal(stat.textContent,'9');
    assert.equal(token.content,'saved');
    await tick(12000);
    assert.equal(feedback.textContent,L.recordsTimeout+' '+L.retainedResults);
    assert.equal(summary.textContent,'');
    retry.click();calls[5].send({},403);await flush();
    assert.equal(feedback.textContent,L.denied);
    assert.equal(body.children.length,0);
    get('#money-supplier-form').fire('submit');
    calls[6].send({success:true});await flush();
    calls[7].send({success:false,total_combined:0});calls[8].send({},500);await flush();
    assert.equal(summary.textContent,L.statsFailed);
    assert.equal(feedback.textContent,L.failed);
    totals.click();calls[9].send({},401);await flush();
    assert.equal(summary.textContent,L.denied);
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
async function collateral(){
    const ledger=fixture('en','ledger');
    ledger.calls[0].send({recordsFiltered:3,data:[{id:1,transaction_id:'saved',amount:0}]});
    ledger.calls[1].send({total_combined:0});await flush();
    assert.match(ledger.body.textContent,/saved.*0/);
    ledger.next.click();ledger.calls[2].send({error:true,data:[]});await flush();
    ledger.get('[data-money-export]').click();
    assert.match(await ledger.exports[0].text(),/saved/);
    const bills=fixture('ar','payables');
    assert.equal(bills.calls.length,0);
    assert.match(bills.body.textContent,/00/);
    const payouts=fixture('en','payouts');
    assert.equal(payouts.calls[0].body.get('scope'),'scope');
    payouts.calls[0].send({recordsFiltered:1,data:[{id:1,currency:'USD',provider_balance_due:0}]});
    await flush();
    assert.match(payouts.body.textContent,/0\.00 USD/);
    const workspace=payouts.get('.money-workspace');
    payouts.document.hidden=true;
    payouts.document.fire('visibilitychange');
    assert.equal(workspace.inert,true);
    payouts.document.hidden=false;
    payouts.document.fire('visibilitychange');
    assert.equal(payouts.calls[1].url,'/finance/payouts/review-scope');
    payouts.calls[1].send({success:true});await flush();
    assert.equal(workspace.inert,false);
    payouts.search.fire('input');await payouts.tick(300);
    payouts.get('#money-record-drawer').fire('finance:denied');
    payouts.calls[2].send({...page('stale'),csrf_token:'stale'});await flush();
    assert.match(payouts.get('.money-workspace').textContent,/Access is unavailable/);
    assert.equal(payouts.token.content,'initial');
}
(async()=>{
    for(const locale of ['en','ar'])await recovery(locale);
    await races();await changedQuery();await collateral();
    console.log('Provider recovery and money workspace checks passed');
})();
