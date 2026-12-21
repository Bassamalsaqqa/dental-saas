(() => {
'use strict';

const roleForm = document.querySelector('[data-staff-role]');
if (roleForm) {
    const review = roleForm.querySelector('[data-staff-review]');
    const message = roleForm.querySelector('[data-staff-error]');
    const save = roleForm.querySelector('[type=submit]');
    const prompts = document.getElementById('management-confirm').dataset;
    function showFailure(text, needsReview) {
        message.textContent = text;
        message.hidden = false;
        save.hidden = save.disabled = needsReview;
        review.hidden = !needsReview;
        message.focus();
    }
    review.addEventListener('click', () => window.StudioCommand.review());
    roleForm.addEventListener('submit', async event => {
        event.preventDefault();
        if (save.disabled) return;
        save.disabled = true;
        roleForm.setAttribute('aria-busy', 'true');
        message.hidden = true;
        try {
            const header = document.querySelector('meta[name="csrf-header"]').content;
            const token = document.querySelector('meta[name="csrf-token"]').content;
            const response = await fetch(roleForm.action, {
                method: 'POST',
                headers: {...window.StudioHeaders, 'X-Requested-With': 'XMLHttpRequest', [header]: token},
                body: new FormData(roleForm),
                credentials: 'same-origin',
                redirect: 'error',
                signal: AbortSignal.timeout(20000),
            });
            const data = await response.json();
            if (data.csrf_token) window.refreshCsrfToken?.(data.csrf_token);
            const denied = window.StudioAccessMessage(document.getElementById('management-confirm'), response.status, data);
            if (denied) return showFailure(denied, true);
            if (typeof data?.success !== 'boolean') throw Error();
            if (response.ok && data.success) window.StudioCommand.review();
            else showFailure(data.message || prompts.error, !!data.requires_review);
        } catch {
            showFailure(prompts.unknown, true);
        } finally {
            roleForm.removeAttribute('aria-busy');
        }
    });
}

const boundPayouts = new WeakSet();
function bindPayout(root) {
const dialog=document.getElementById('staff-payout-dialog');if(!dialog || boundPayouts.has(dialog))return;
boundPayouts.add(dialog);
const form=dialog.querySelector('form'),amount=form.elements.amount,method=form.elements.payment_method,liquidity=form.elements.liquidity_account;let payoutId='';
const sync=()=>{const check=method.value==='check';document.getElementById('payoutLiquidityAccountField').hidden=!check;liquidity.disabled=!check;};
{
const bindDoctorControls = root => root.querySelectorAll('[data-staff-payout]').forEach(button=>button.addEventListener('click',()=>{
 form.dataset.allocationReference = button.dataset.allocationReference;
 payoutId=button.dataset.id;form.dataset.settlementUrl=dialog.dataset.base.replace(/\/$/,'')+'/'+payoutId+'/payments';form.reset();amount.max=button.dataset.max;amount.value=button.dataset.max;
 document.getElementById('payoutAmountHelp').textContent=dialog.dataset.maxLabel+': '+button.dataset.max+' '+button.dataset.currency;
 form.elements.paid_date.value=dialog.dataset.today;
 const facts=JSON.parse(button.dataset.payoutContext);dialog.querySelector('[data-staff-transaction]').textContent=facts.transaction;dialog.querySelector('[data-staff-patient]').textContent=facts.patient;
 for(const key of ['share','paid','due'])dialog.querySelector('[data-staff-fact='+key+']').textContent=facts[key];
 form.querySelector('[data-finance-reconcile]').href=button.dataset.financeUrl;form.querySelector('.finance-task-feedback').hidden=true;
 form.querySelector('[type=submit]').disabled=false;sync();window.StudioFinanceTask?.open(dialog.id,button,true);
}));
bindDoctorControls(root);
}

method.addEventListener('change',sync);form.addEventListener('submit',event=>{
 event.preventDefault();if(!form.reportValidity())return;
 window.StudioFinanceTask?.submit(form,dialog.dataset.base.replace(/\/$/,'')+'/'+payoutId+'/payments',data=>data.set('amount',Number(amount.value).toFixed(2)));
});
}
bindPayout(document);
document.addEventListener('studio:doctor-panel', event => {
    if (event.target.dataset.doctorPanel === 'finance') bindPayout(event.target);
});
})();
