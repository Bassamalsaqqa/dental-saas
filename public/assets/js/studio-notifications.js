/* Review and retry only through the existing tenant-governed notification endpoint. */
(()=>{'use strict';const node=document.getElementById('delivery-config');if(!node)return;const config=JSON.parse(node.textContent),confirm=document.getElementById('delivery-confirm');let trigger=null,pending=null;
function open(id,source){const dialog=document.getElementById(id);if(!dialog)return;trigger=source;dialog.showModal();}
for(const button of document.querySelectorAll('[data-delivery-open]'))button.addEventListener('click',()=>open(button.dataset.deliveryOpen,button));
for(const row of document.querySelectorAll('[data-delivery-record]')){row.addEventListener('click',event=>{if(event.target.closest('button,a,input,select,textarea')||getSelection()?.toString())return;open(row.dataset.deliveryRecord,row);});row.addEventListener('keydown',event=>{if(event.target!==row||!['Enter',' '].includes(event.key))return;event.preventDefault();open(row.dataset.deliveryRecord,row);});}
for(const dialog of document.querySelectorAll('.delivery-dialog')){dialog.querySelector('[data-delivery-close]')?.addEventListener('click',()=>dialog.close());dialog.addEventListener('click',event=>{if(event.target===dialog){const box=dialog.getBoundingClientRect();if(event.clientX<box.left||event.clientX>box.right||event.clientY<box.top||event.clientY>box.bottom)dialog.close();}});dialog.addEventListener('close',()=>{if(dialog!==confirm)trigger?.focus();});}
const retries = document.querySelectorAll('[data-delivery-retry]');
function retire(message) {
    for (const button of retries) {
        button.disabled = true;
        const feedback = button.closest('dialog').querySelector('.delivery-feedback');
        if (!feedback.hidden && feedback.textContent !== config.working) continue;
        feedback.hidden = false;
        feedback.textContent = message || config.context || document.querySelector('[data-search-status]')?.dataset.denied || config.failed;
    }
}
for (const button of retries) button.addEventListener('click', () => {
    if (button.disabled || pending) return;
    pending = {button, dialog:button.closest('dialog'), id:button.dataset.deliveryRetry};
    confirm.returnValue = '';
    confirm.showModal();
});
confirm.addEventListener('close', async () => {
    const choice = pending;
    pending = null;
    if (confirm.returnValue !== 'retry' || !choice || choice.button.disabled) return;
    if (!window.StudioHeaders?.['X-Studio-Context']) return retire();
    const {button, dialog, id} = choice;
    const available = Array.from(retries).filter(control => !control.disabled);
    for (const control of available) control.disabled = true;
    const feedback = dialog.querySelector('.delivery-feedback');
    feedback.hidden = false;
    feedback.textContent = config.working;
    feedback.removeAttribute('data-success');
    try {
        // studio.js owns the current CSRF header, context, timeout and token rotation.
        const {response, result} = await window.StudioCommand.send(config.retryUrl + encodeURIComponent(id), 'POST');
        if (result?.error?.code === 'tenant_context_changed') return retire(result.error.message);
        if (result?.error?.code === 'tenant_context_missing') return retire();
        if (!response.ok || result?.success !== true) throw Error();
        feedback.textContent = result.message;
        feedback.dataset.success = '';
        window.location.reload();
    } catch {
        // The retry may already be queued. Keep it locked until a fresh read.
        feedback.textContent = config.unconfirmed;
        for (const control of available) if (control !== button) control.disabled = false;
    }
});
})();
