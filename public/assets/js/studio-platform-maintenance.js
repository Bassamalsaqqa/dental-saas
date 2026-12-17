/* Existing administrative routes remain server-authorized. Never run a mutation on page load. */
(()=>{'use strict';const c=JSON.parse(document.getElementById('maintenance-config').textContent),feedback=document.getElementById('maintenance-feedback'),refresh=document.getElementById('maintenance-status-refresh'),table=document.querySelector('.maintenance-table'),body=document.getElementById('maintenance-status-rows'),dialog=document.getElementById('maintenance-confirm'),ack=document.getElementById('maintenance-acknowledgment');const form=dialog.querySelector('form');async function load(){refresh.disabled=true;feedback.textContent=c.labels.loading;try{const response=await fetch(c.statusUrl,{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest','Accept':'application/json'}}),data=await response.json();if(!response.ok||!data.success||!data.status)throw Error();const rows=[];for(const type of ['permissions','roles']){const expected=data.status['config_'+type],stored=data.status['db_'+type];if(!Number.isInteger(expected)||!Number.isInteger(stored))throw Error();const tr=document.createElement('tr');for(const v of [c.labels[type],String(expected),String(stored),expected===stored?c.labels.match:c.labels.different]){const td=document.createElement('td');td.textContent=v;tr.append(td);}rows.push(tr);}body.replaceChildren(...rows);table.hidden=false;feedback.textContent=c.labels.loaded;window.dispatchEvent(new Event('resize'));}catch(e){table.hidden=true;feedback.textContent=c.labels.failed;}finally{refresh.disabled=false;}}refresh.addEventListener('click',load);
for (const trigger of document.querySelectorAll('[data-maintenance-action]')) {
    trigger.addEventListener('click', () => {
        const action = trigger.dataset.maintenanceAction;
        form.action = c.actions[action];
        ack.value = '';
        document.getElementById('maintenance-action-detail').textContent = c.labels[action];
        dialog.showModal();
        ack.focus();
    });
}
for (const button of dialog.querySelectorAll('[data-maintenance-close]')) {
    button.addEventListener('click', () => dialog.close());
}
dialog.addEventListener('close', () => form.reset());
load();
})();
