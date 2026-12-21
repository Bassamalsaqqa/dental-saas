// Offline DOM and deferred fetches. Abort is deliberately ignored by the transport.
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {test} = require('node:test');
const {runInNewContext} = require('node:vm');
const source = name => readFileSync(__dirname+'/../../public/assets/js/'+name+'.js','utf8');
const shared = source('studio');
const access = shared.slice(shared.indexOf('window.StudioAccessMessage ='),shared.indexOf('window.StudioCommand ='));
const flush = () => new Promise(resolve=>setImmediate(resolve));

function fixture(kind, marker=true) {
    const stock = kind==='stock', prefix = stock?'stock':'clinical';
    const calls=[], nodes=new Map();
    let reloaded=false;
    function get(key) {
        if(!nodes.has(key))nodes.set(key,new Element(key));
        return nodes.get(key);
    }
    class Element {
        constructor(tag) {
            Object.assign(this,{tag,dataset:{},children:[],events:{},options:[],value:'',textContent:'',
                classList:{add(){},toggle(){},remove(){}}});
        }
        focus(){document.activeElement=this;}
        contains(node){return this===node||this.children.some(child=>child.contains(node));}
        setAttribute(k,v){this[k]=v;}
        getAttribute(k){return this[k];}
        removeAttribute(k){delete this[k];}
        showModal(){this.open=true;this.focus();}
        close(){this.open=false;this.fire('close');}
        append(...children){this.children.push(...children);}
        replaceChildren(...children){this.children=children;}
        querySelector(k){return get(this.tag+' '+k);}
        querySelectorAll(){return [];}
        addEventListener(k,fn){(this.events[k]??=[]).push(fn);}
        fire(k){for(const fn of this.events[k]??[])fn({preventDefault(){},currentTarget:this});}
    }
    const csv=get('[data-registry-csv]'),print=get('[data-registry-print]'),stat=get('total');
    print.dataset.stockExport='print';
    stat.dataset[stock?'stockStat':'clinicalStat']='total';
    const document={
        body:get('body'),querySelector:k=>k==='.grid-reader[open]'?null:get(k),
        createElement:t=>new Element(t),getElementById:get,
        querySelectorAll:k=>({
            '[data-registry-csv],[data-registry-print]':[csv,print], '[data-stock-export]':[csv,print],
            '[data-stock-stat]':[stat],'[data-clinical-stat]':[stat]
        })[k]||[]
    };
    const root=get(stock?'.stock-page':'clinical-registry'),body=get('stock-rows'),table=get(prefix+'-table');
    const search=get(prefix+'-search'),drawer=get(stock?'stock-item-dialog':'clinical-context');
    const retry=get(prefix+'-retry'),form=get(stock?'stock-search-form':'.registry-controls');
    const draft=get((stock?'inventory':kind)+'-create-dialog');
    root.append(drawer,search,body,get('stock-delete-dialog'),stat,csv,print);
    document.activeElement=document.body;
    get(prefix+'-config').textContent=JSON.stringify({
        kind,url:'/rows',statsUrl:kind==='treatment'?null:'/stats',base:'https://clinic.invalid/'+kind,
        recordBase:'/inventory',can:{view:true,delete:true},statuses:{},types:{},documentation:{},units:{},categories:{},
        labels:{requestDenied:'Denied',reload:'Refresh',previousResults:'Previous',stockListCount:'Count',
            stockFilteredCount:'Matches',deleteUnconfirmed:'Check before retrying',listFailed:'Failed',stockLoadFailed:'Failed'},
        access:{context:'Changed',session:'Sign in',forbidden:'Forbidden',disabled:'Disabled'}
    });
    table.tBodies=[body];table.tHead={rows:[{cells:[]}]};
    get(prefix+'-size').value='100';get(prefix+'-sort').value='0:desc';
    get('meta[name="csrf-name"]').content='token';get('meta[name="csrf-header"]').content='X-CSRF';
    get('meta[name="csrf-token"]').content='A';
    const context={
        window:{StudioLoading:{begin:()=>()=>{}},StudioHeaders:marker?{'X-Studio-Context':'clinic-a'}:{},
            StudioReturnFocus(){},StudioCommand:{review(){reloaded=true;}}},
        document,location:{origin:'https://clinic.invalid'},AbortController,URL,URLSearchParams,
        setTimeout,clearTimeout,
        fetch:(url,options)=>new Promise((resolve,reject)=>{
            calls.push({url,...options,reject,send:(data,status=200,redirected=false)=>
                resolve({status,ok:status===200,redirected,json:async()=>data})});
        })
    };
    runInNewContext(access+'\n'+source(stock?'studio-stock-pilot':'studio-clinical-registry'),context);
    const list=()=>calls.filter(c=>c.url==='/rows').at(-1);
    const stats=calls.find(c=>c.url==='/stats');
    const row=stock?[7,'Test','','0','','','','active']:{id:7,patient_name:'Test'};
    const page={data:[row],recordsFiltered:120,delete_revisions:{7:'revision'}};
    const open=()=>body.children[0].children.at(-1).children.at(-1).fire('click');
    function checkDenied(message) {
        assert.equal(root.children[0].textContent,message);
        assert.equal(body.children.length,0);
        assert.ok(!drawer.open && csv.disabled && print.disabled);
        assert.equal(document.activeElement,retry);
        const count=calls.length;
        form.fire('submit');
        assert.equal(calls.length,count);
        retry.fire('click');
        assert.ok(reloaded);
    }
    return {calls,get,body,search,form,drawer,root,stat,draft,list,stats,page,open,retry,document,checkDenied};
}

for(const kind of ['examination','treatment','stock']){
    test(kind+' refuses a missing page marker',()=>{
        const f=fixture(kind,false);
        assert.equal(f.calls.length,0);
        f.checkDenied('Denied');
    });
    test(kind+' preserves filters and ignores a superseded denial, then clears an open record on context loss',async()=>{
        const f=fixture(kind);
        const old=f.list();
        f.search.value='موعد';f.form.fire('submit');
        const latest=f.list();
        assert.equal(latest.body.get('search[value]'),'موعد');
        for(const request of f.calls)assert.equal(request.headers['X-Studio-Context'],'clinic-a');
        latest.send(f.page);await flush();
        old.send({error:{code:'forbidden'}},403);await flush();
        assert.equal(f.body.children.length,1);
        f.form.fire('submit');f.list().send({},503);await flush();
        assert.equal(f.search.value,'موعد');
        assert.equal(f.body.children.length,1);
        f.retry.fire('click');f.open();
        assert.ok(f.drawer.open);
        f.list().send({error:{code:'tenant_context_changed'}},403);await flush();
        f.stats?.send({total:99});await flush();
        assert.notEqual(f.stat.textContent,'99');
        f.checkDenied('Changed');
    });
    test(kind+' paging keeps keyboard focus and ignores extra clicks',async()=>{
        const f=fixture(kind);
        f.stats?.send({total:120});f.list().send(f.page);await flush();
        const prefix=kind==='stock'?'stock':'clinical';
        const next=f.get(prefix+'-next');
        next.focus();next.fire('click');
        const request=f.list();
        assert.equal(request.body.get('start'),'100');
        next.fire('click');
        assert.equal(f.list(),request);
        assert.equal(f.document.activeElement,next);
        request.send(f.page);await flush();
        assert.equal(f.document.activeElement,f.get(prefix+'-prev'));
    });
    if(kind!=='treatment')test(kind+' stats denial wins over a late list result',async()=>{
        const f=fixture(kind);
        f.stats.send({error:{code:'tenant_context_missing'}},422);await flush();
        f.list().send(f.page);await flush();
        f.checkDenied('Changed');
    });
}

test('native draft stays mounted and inert until explicit recovery',async()=>{
    const f=fixture('treatment');
    const input=f.get('input');input.value='draft';
    f.draft.append(input);f.draft.showModal();
    f.list().send({},200,true);await flush();
    assert.ok(input.inert && input.hidden && f.draft.open);
    assert.equal(input.value,'draft');
    assert.equal(f.document.activeElement,f.retry);
});

test('stock deletion keeps its revision and distinguishes denial from an unknown outcome',async()=>{
    for(const denied of [false,true]){
        const f=fixture('stock');
        f.stats.send({total:1});f.list().send(f.page);await flush();
        f.open();
        f.get('stock-item-actions').children.at(-1).fire('click');
        const confirm=f.get('stock-delete-confirm');
        confirm.fire('click');
        const request=f.calls.at(-1);
        assert.equal(request.method,'DELETE');
        assert.equal(request.headers['X-Record-Revision'],'revision');
        assert.equal(request.headers['X-Studio-Context'],'clinic-a');
        if(denied)request.send({error:{code:'tenant_context_changed'}},403);
        else request.reject(Error());
        await flush();
        assert.equal(confirm.disabled,true);
        if(denied)f.checkDenied('Changed');
        else {
            assert.equal(f.get('stock-delete-error').textContent,'Check before retrying');
            f.list().send(f.page);await flush();
        }
    }
});
