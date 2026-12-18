(()=>{'use strict';const form=document.getElementById('schedule-impact-apply');form?.addEventListener('submit',function(){const dispositions={};this.querySelectorAll('textarea[name^="dispositions["]').forEach(input=>{const match=/^dispositions\[([0-9]+)\]/.exec(input.name);if(match)dispositions[match[1]]={action:'retain',reason:input.value};});let field=this.querySelector('[name=dispositions_json]');if(!field){field=document.createElement('input');field.type='hidden';field.name='dispositions_json';this.append(field);}field.value=JSON.stringify(dispositions);this.querySelectorAll('[name^="dispositions["]').forEach(input=>input.removeAttribute('name'));});document.querySelectorAll('.impact-table tbody tr').forEach(row=>row.addEventListener('click',event=>{if(event.defaultPrevented||event.button!==0||event.target.closest('a,button,input,select,textarea')||String(getSelection()).trim())return;const link=row.querySelector('.impact-visit-link');if(!link)return;if(event.ctrlKey||event.metaKey||event.shiftKey)window.open(link.href,'_blank','noopener');else link.click();}));})();

// A reason is always written by the operator. Never replace a visit-specific reason.
document.querySelector('[data-copy-reason]')?.addEventListener('click', () => {
    const fields = document.querySelectorAll('.impact-resolution textarea');
    const first = fields[0];
    if (!first || first.value.trim().length < 3) {
        first?.focus();
        first?.reportValidity();
        return;
    }
    for (const field of fields) if (!field.value.trim()) field.value = first.value;
    const status = document.querySelector('[data-reason-status]');
    status.textContent = status.dataset.copied;
});
