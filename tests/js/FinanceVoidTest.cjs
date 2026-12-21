'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const read = file => fs.readFileSync(require('node:path').join(__dirname,'../..',file),'utf8');
const view = read('app/Views/finance/partials/record_runtime.php');
const runtime = view.slice(view.indexOf('let voidLocked'),view.indexOf('function syncExpenseSettlementLiquidityField'))
    .replace("<?= base_url('finance') ?>",'/finance')
    .replace("<?= (int)$finance['id'] ?>",'17')
    .replace(/<\?= json_encode\(lang\('([^']+)'\)\) \?>/g, '"$1"');
const tick = () => new Promise(resolve=>setImmediate(resolve));
const noop = () => {};

async function exercise(outcome) {
    const requests = [], notices = [];
    let reloads=0, timer, activate, release, focused=false, destination, confirmed;
    const link = {href:'https://fixture.invalid/finance/17?review=payments#payment-history',
        addEventListener:(_,cb)=>activate=cb, focus:()=>focused=true};
    const message = {};
    const box = {setAttribute:noop,scrollIntoView:noop,querySelector:key=>key==='a'?link:message};
    const controls = [{disabled:false},{disabled:false},{disabled:true}];
    const body = {};
    Object.assign(controls[0], {isConnected:true, dataset:{financeVoidPayment:'9'}, focus:()=>focused=true});
    const config = {
        'finance-task-config':{financePending:'pending',financeUnconfirmed:'uncertain',financeDenied:'denied'},
        'studio-settlement-config':{url:'/finance/settlement-context',base:'/finance',labels:{settlementConflictHelp:'refresh'}}
    };
    const ctx = vm.createContext({
        requestAnimationFrame:cb=>cb(),URL,FormData,URLSearchParams,AbortController,AbortSignal,addEventListener:noop,
        history:{replaceState:(_,__,url)=>destination=url},
        location:{origin:'https://fixture.invalid',href:'https://fixture.invalid/finance/17',reload:()=>reloads++},
        setTimeout:(cb,ms)=>{assert.equal(ms,20000);timer=cb;return 1;},clearTimeout:noop,
        document:{body,activeElement:controls[0],addEventListener:noop,querySelector:()=>link,querySelectorAll:key=>key.includes('void-payment')?controls:[],
            getElementById:id=>id==='void-task'?{dataset:{},querySelector:()=>box}:{textContent:JSON.stringify(config[id])}},
        StudioDialogs:{notice:value=>notices.push(value),reason:async (_,__,options)=>{
            confirmed=options.subject;
            ctx.document.activeElement=outcome==='moved'?{closest:()=>null}:body;
            return ['cancel','moved'].includes(outcome)?null:'Correction';
        }},
        fetch:async (url,options)=>{
            requests.push([String(url),options]);
            if (requests.length===1) {
                await tick();
                if (outcome==='failed') throw Error();
                return {ok:true,json:async()=>({success:true,context:{request_key:'key1',settlement_revision:'revision1',
                    currency:'ILS',transaction_id:'INV17',reversible:{9:{amount:'0.20',date:'2026-11-03'}}}})};
            }
            if (outcome==='lost') throw Error();
            if (outcome==='denied') return {status:403};
            return {ok:true,status:200,json:()=>new Promise(resolve=>release=resolve)};
        }
    });
    ctx.window=ctx;
    for (const file of ['studio-settlement','studio-finance-task']) vm.runInContext(read('public/assets/js/'+file+'.js'),ctx);
    vm.runInContext(runtime,ctx);
    const first=ctx.voidPayment(9);
    await ctx.voidPayment(9);
    assert.equal(requests.length,1);
    assert(controls.every(button=>button.disabled));
    await tick();
    if (['cancel','moved','failed'].includes(outcome)) {
        await first;
        assert.equal(requests.length,1);
        assert.deepEqual(controls.map(button=>button.disabled),[false,false,true]);
        assert.equal(focused,outcome==='cancel');
        assert.equal(notices.length,outcome==='failed'?1:0);
        return;
    }
    assert(confirmed.includes('#9') && confirmed.includes('INV17') && confirmed.includes('0.20 ILS') && confirmed.includes('2026-11-03'));
    await ctx.voidPayment(9);
    assert.equal(requests.length,2);
    assert.equal(requests[1][0],'/finance/17/payments/9/void');
    assert.equal(requests[1][1].method,'POST');
    assert.deepEqual(Object.fromEntries(requests[1][1].body),{notes:'Correction',request_key:'key1',settlement_revision:'revision1'});
    if (outcome==='late' || outcome==='success') {
        assert.equal(message.textContent,'pending');
        if (outcome==='late') timer();
        else release({success:true});
    }
    await first;
    if (outcome==='success') return assert.equal(reloads,1);
    if (outcome==='late') {release({success:true});await tick();}
    assert.equal(reloads,0);
    assert.equal(message.textContent,outcome==='denied'?'denied':'uncertain');
    assert(focused && !link.hidden);
    await ctx.voidPayment(9);
    assert.equal(requests.length,2);
    assert(controls.every(button=>button.disabled));
    activate({preventDefault:noop,currentTarget:link});
    assert.equal(destination,link.href);
    assert.equal(reloads,1);
}

(async()=>{
    for (const outcome of ['cancel','moved','failed','success','lost','late','denied']) await exercise(outcome);
    console.log('FinanceVoidTest passed 7 scenarios');
})().catch(error=>{console.error(error);process.exitCode=1;});
