'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const read = file => fs.readFileSync(require('node:path').join(__dirname,'../..',file),'utf8');
const view = require('node:child_process').execFileSync('php', [
    require('node:path').join(__dirname, '../_support/fixtures/FinanceReceiptPresenter.php'), 'en', 'converted',
], {encoding:'utf8'});
const runtime = view.match(/<script>(\s*const financeBaseCurrency[^]*?)<\/script>/)[1];
const tick = () => new Promise(resolve=>setImmediate(resolve));
const noop = () => {};

async function exercise(outcome, waiver = false) {
    const requests = [], notices = [];
    let reloads=0, timer, waive, activate, release, focused=false, destination, confirmed;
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
        document:{body,activeElement:controls[0],addEventListener:noop,querySelector:key=>key==='#void-task a'?link:
                key==='[data-finance-close-balance]'?{addEventListener:(_, cb)=>waive=cb}:null,querySelectorAll:key=>key.includes('void-payment')?controls:[],
            getElementById:id=>id==='void-task'?{dataset:{},querySelector:()=>box}:config[id]?{textContent:JSON.stringify(config[id])}:null},
        StudioDialogs:{notice:value=>notices.push(value),reason:async (message,__,options)=>{
            assert(options.requiredMessage);
            assert.equal(options.reasonChoices.length, 2);
            assert.match(message, waiver ? /debt relief/ : /No money will be returned/);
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
                    currency:'ILS',finance_id:17,facts:{due:'0.80',patient_credit:'0.00'},transaction_id:'INV17',reversible:{9:{amount:'0.20',method:'Card',date:'2026-11-03'}}}})};
            }
            if (outcome==='lost') throw Error();
            if (outcome==='denied') return {status:403};
            return {ok:true,status:200,json:()=>new Promise(resolve=>release=resolve)};
        }
    });
    ctx.window=ctx;
    for (const file of ['studio-settlement','studio-finance-task']) vm.runInContext(read('public/assets/js/'+file+'.js'),ctx);
    if (outcome === 'cancel') {
        const {displayAmount} = ctx.StudioSettlement;
        assert.equal(displayAmount('8600.00'), '8,600.00');
        assert.equal(displayAmount('8525.00'), '8,525.00');
        assert.equal(displayAmount('75.00'), '75.00');
        assert.equal(displayAmount('999999999999999.99'), '999,999,999,999,999.99');
        assert.equal(displayAmount('-1234.5678'), '-1,234.5678');
        assert.equal(displayAmount('—'), '—');
    }
    vm.runInContext(runtime,ctx);
    const first=waiver ? waive() : ctx.voidPayment(9);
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
    assert(confirmed.includes('F-42') && confirmed.includes('0.80 ILS'));
    if (waiver) assert(confirmed.includes('0.00 ILS') && !confirmed.includes('#9'));
    else assert(confirmed.includes('1.00 ILS') && confirmed.includes('Card') && confirmed.includes('#9') && confirmed.includes('INV17') && confirmed.includes('0.20 ILS') && confirmed.includes('2026-11-03'));
    await ctx.voidPayment(9);
    assert.equal(requests.length,2);
    assert.equal(requests[1][0],waiver ? '/finance/17/close-balance' : '/finance/17/payments/9/void');
    assert.equal(requests[1][1].method,'POST');
    assert.deepEqual(Object.fromEntries(requests[1][1].body),{[waiver ? 'reason' : 'notes']:'Correction',request_key:'key1',settlement_revision:'revision1'});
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
    await exercise('success', true);
    await exercise('lost', true);
    console.log('FinanceVoidTest passed 9 scenarios');
})().catch(error=>{console.error(error);process.exitCode=1;});
