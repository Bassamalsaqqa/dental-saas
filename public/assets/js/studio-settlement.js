/* Server-issued financial preconditions. No local money calculation or automatic mutation retry. */
(()=>{'use strict';const node=document.getElementById('studio-settlement-config');if(!node)return;const config=JSON.parse(node.textContent);
async function issue(operation, targets, documentTask = false, review = '', targetReceiptId = '') {
    const url = new URL(config.url, location.origin);
    url.searchParams.set('operation', operation);
    url.searchParams.set('targets', targets.join(','));
    const headers = {...window.StudioHeaders, 'X-Requested-With':'XMLHttpRequest'};
    if (documentTask) {
        headers['X-Studio-Settlement'] = 'document';
        if (review) headers['X-Studio-Review'] = review;
        if (operation === 'refund' && /^[1-9][0-9]*$/.test(targetReceiptId)) {
            headers['X-Studio-Target-Receipt'] = targetReceiptId;
        }
    }
    const response = await fetch(url, {
        credentials: 'same-origin', cache: 'no-store', headers, signal: AbortSignal.timeout(15000)
    });
    if (response.redirected || !response.ok) throw Error(config.labels.settlementConflictHelp);
    const body = await response.json();
    if (!body.success || !body.context?.request_key || !body.context?.settlement_revision) {
        throw Error(config.labels.settlementConflictHelp);
    }
    return body.context;
}
function fields(data,context){if(data instanceof FormData||data instanceof URLSearchParams){data.set('request_key',context.request_key);data.set('settlement_revision',context.settlement_revision);}else{data.request_key=context.request_key;data.settlement_revision=context.settlement_revision;}return data;}
function bind(form,context){for(const key of ['request_key','settlement_revision']){let input=form.elements.namedItem(key);if(!input){input=document.createElement('input');input.type='hidden';input.name=key;form.append(input);}input.value=context[key];}}
function unitLabel(currency){
    return currency === 'UNKNOWN' ? config.labels.unknownUnit : currency;
}
// Group only the whole units of the supplied decimal. Keep all digits and form values intact.
function displayAmount(value) {
    const text = String(value);
    if (!/^-?\d+(?:\.\d+)?$/.test(text)) return text;
    return text.replace(/^-?\d+/, whole => whole.replace(/\B(?=(\d{3})+(?!\d))/g, ','));
}
function present(form,context){
 const modal=form.closest('dialog')||form,facts=context.facts||{},unit=context.currency?' '+unitLabel(context.currency):'';
 let card=modal.querySelector('.finance-task-context');
 if(!card&&modal.tagName==='DIALOG'&&!context.allocation_reference){
  card=document.createElement('section');card.className='finance-task-context';
  const identity=document.createElement('div');identity.className='finance-task-identity';const name=document.createElement('strong');name.textContent=context.transaction_id;identity.append(name);card.append(identity);
  const list=document.createElement('dl');
  for(const [key,label]of [['total',config.labels.total],['paid',config.labels.paid],[facts.refundable!==undefined?'refundable':'due',facts.refundable!==undefined?config.labels.refundable:config.labels.due]]){const row=document.createElement('div'),term=document.createElement('dt'),definition=document.createElement('dd'),value=document.createElement('bdi');term.textContent=label;value.dataset.settlementFact=key;definition.append(value);row.append(term,definition);list.append(row);}
  card.append(list);form.prepend(card);
 }
 if(card){card.dataset.currentSettlementFacts='';card.setAttribute('aria-live','polite');const help=card.querySelector('p');if(help)help.textContent=config.labels.settlementReady;}

 for(const [key,value]of Object.entries(facts)){
  for(const node of modal.querySelectorAll('[data-settlement-fact="'+key+'"],[data-supplier-fact="'+key+'"],[data-staff-fact="'+key+'"]'))node.textContent=displayAmount(value)+unit;
 }
 for(const node of modal.querySelectorAll('[data-supplier-fact=amount],[data-staff-fact=share]'))node.textContent=displayAmount(facts.total)+unit;
 for(const node of modal.querySelectorAll('[data-money-outstanding]'))node.textContent=displayAmount(facts.due)+unit;
 const amount=form.elements.namedItem('amount');
 if(amount&&facts.due!==undefined){
    const previousLimit=amount.max;
    amount.max=facts.refundable??facts.due;
    if(context.allocation_reference && previousLimit && Number(amount.value)===Number(previousLimit)){
        amount.value=facts.due;
    }
 }
 for(const node of modal.querySelectorAll('[data-payout-maximum],#supplierPaymentHelp,#payoutAmountHelp'))node.textContent=config.labels.due+': '+displayAmount(facts.due)+unit;
}
function scope(url){const destination=new URL(url,location.href);if(destination.origin!==location.origin||destination.username||destination.password)return null;const path=destination.pathname,base=new URL(config.base,location.href).pathname.replace(/\/$/,'');if(!path.startsWith(base+'/'))return null;const rest=path.slice(base.length+1);let match;if((match=rest.match(/^payouts\/(\d+)\/(payments|mark-paid)$/)))return{operation:match[2]==='payments'?'provider_payment':'provider_mark_paid',targets:[match[1]]};if((match=rest.match(/^(\d+)\/(payments(?:\/refund|\/\d+\/void)?|mark-paid|close-balance|update)$/))){const suffix=match[2],operation=suffix==='payments'?'payment':suffix==='payments/refund'?'refund':suffix.endsWith('/void')?'void':suffix==='mark-paid'?'mark_paid':suffix==='close-balance'?'close_balance':'update';return{operation,targets:[match[1]]};}return null;}
async function forUrl(url, documentTask = false, review = '', allocation = '', targetReceiptId = '') {
    const target = scope(url);
    if (!target) throw Error(config.labels.settlementConflictHelp);
    const context = await issue(target.operation, target.targets, documentTask, review, targetReceiptId);
    if (target.operation.startsWith('provider_') &&
        (!/^[a-f0-9]{64}$/.test(allocation) || allocation !== context.allocation_reference ||
            !/^\d+\.\d{2}$/.test(context.facts?.due) || Number(context.facts.due)<=0)) {
        throw Error(config.labels.settlementConflictHelp);
    }
    return context;
}
// Expense edits render their original settlement identity with the form. Never refresh it here.
function describe(context) {
    const facts = context.facts || {}, labels = config.labels;
    const amount = value => '\u2066' + displayAmount(value ?? '—') + ' ' + unitLabel(context.currency) + '\u2069';
    return [
        labels.current + ' \u2068' + context.transaction_id + '\u2069',
        labels.total + ' ' + amount(facts.total),
        labels.paid + ' ' + amount(facts.paid),
        labels.due + ' ' + amount(facts.due),
    ].join(' · ');
}
window.StudioSettlement={issue,fields,bind,scope,forUrl,describe,present,displayAmount,labels:config.labels};})();
