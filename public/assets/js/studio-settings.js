/* Settings presentation: native navigation/forms, no automatic channel tests or configuration writes. */
(()=>{'use strict';const node=document.getElementById('settings-ui-config');if(!node)return;const c=JSON.parse(node.textContent),L=c.labels,dialog=document.getElementById('settings-confirm'),proceed=document.getElementById('settings-confirm-proceed');let trigger=null,confirmed=null;
const current = document.querySelector('.settings-navigation [aria-current="page"]');
current?.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
    event.preventDefault();
    const content = document.querySelector('.settings-content');
    content.tabIndex = -1;
    content.focus({preventScroll: true});
    content.scrollIntoView({block: 'nearest'});
});
function feedback(node,text,error=false){if(!node)return;node.textContent=text;node.classList.toggle('settings-danger',error);}
function csrf(){return{header:document.querySelector('meta[name=csrf-header]').content,token:document.querySelector('meta[name=csrf-token]').content,name:document.querySelector('meta[name=csrf-name]').content};}
function refresh(data){if(typeof data.csrf_token!=='string')return;const security=csrf();document.querySelector('meta[name=csrf-token]').content=data.csrf_token;document.querySelectorAll('input[type=hidden]').forEach(input=>{if(input.name===security.name)input.value=data.csrf_token;});}
async function post(url,body){const security=csrf();body.set(security.name,security.token);const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest',[security.header]:security.token},body});let data;try{data=await response.json();}catch{throw Error(L.failed);}refresh(data);if(!response.ok||!data.success)throw Error(data.message||L.failed);return data;}
function ask(button,text,action){trigger=button;confirmed=action;document.getElementById('settings-confirm-message').textContent=text;document.getElementById('settings-confirm-error').hidden=true;proceed.disabled=false;dialog.showModal();}dialog.addEventListener('close',()=>trigger?.focus());proceed.addEventListener('click',async()=>{if(!confirmed)return;proceed.disabled=true;const error=document.getElementById('settings-confirm-error');error.hidden=true;try{await confirmed();dialog.close();}catch(e){error.textContent=e.message||L.failed;error.hidden=false;proceed.disabled=false;}});
// Unsaved changes remain in memory only, never persisted to local/session storage.
const forms=[...document.querySelectorAll('[data-settings-form]')],snapshot=form=>JSON.stringify([...form.elements].filter(e=>e.name&&!['hidden','submit','button'].includes(e.type)).map(e=>[e.name,e.type==='checkbox'||e.type==='radio'?e.checked:e.value]));const initial=new Map(forms.map(form=>[form,snapshot(form)]));let leaving=false,target=null,opener=null;const dirty=()=>forms.some(form=>snapshot(form)!==initial.get(form));const discard=document.getElementById('settings-discard');document.querySelectorAll('.settings-navigation a').forEach(link=>link.addEventListener('click',e=>{if(e.defaultPrevented||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||!dirty())return;e.preventDefault();target=link.href;opener=link;discard.showModal();}));discard.addEventListener('close',()=>opener?.focus());document.getElementById('settings-discard-go').addEventListener('click',()=>{leaving=true;location.assign(target);});window.addEventListener('beforeunload',e=>{if(dirty()&&!leaving){e.preventDefault();e.returnValue='';}});forms.forEach(form=>form.addEventListener('submit',event=>{if(form.hasAttribute('data-settings-config'))return;queueMicrotask(()=>{if(!event.defaultPrevented)leaving=true;});}));
forms.filter(form=>form.hasAttribute('data-settings-config')).forEach(form=>form.addEventListener('submit',async event=>{event.preventDefault();const channel=form.dataset.settingsConfig,button=form.querySelector('[type=submit]'),message=form.querySelector('[data-settings-feedback]'),config={};for(const input of form.querySelectorAll('[name]')){if(input.type==='password'&&!input.value)continue;config[input.name]=input.value;}button.disabled=true;feedback(message,L.loading);try{const body=new URLSearchParams({channel_type:channel,config_json:JSON.stringify(config),action:'save_config'});const result=await post(c.configUrl,body);feedback(message,result.message||L.saved);form.querySelectorAll('[type=password]').forEach(e=>e.value='');initial.set(form,snapshot(form));}catch(e){feedback(message,e.message||L.failed,true);}finally{button.disabled=false;}}));
document.querySelectorAll('[data-channel-toggle]').forEach(button=>button.addEventListener('click',()=>ask(button,button.textContent.trim(),async()=>{await post(c.toggleUrl,new URLSearchParams({clinic_id:button.dataset.clinicId,channel_type:button.dataset.channelType,enabled:button.dataset.enabled}));leaving=true;location.reload();})));
document.querySelector('[data-settings-test]')?.addEventListener('click',event=>ask(event.currentTarget,L.sendingConfirm,async()=>{const result=await post(c.testUrl,new URLSearchParams());feedback(document.querySelector('[data-test-feedback]'),result.message||L.saved);}));
const dynamic=document.getElementById('dynamicDoctorScheduling'),modeSelect=document.getElementById('schedulingMode'),count=document.getElementById('bookingChairCount');function mode(){document.querySelectorAll('[data-legacy-scheduling]').forEach(field=>{const enabled=modeSelect?modeSelect.value!=='legacy':!!dynamic?.checked;field.disabled=enabled;field.hidden=enabled;});}dynamic?.addEventListener('change',mode);modeSelect?.addEventListener('change',mode);if(dynamic||modeSelect)mode();function chairs(){const value=Math.max(1,parseInt(count?.value||'1',10)||1);document.querySelectorAll('[data-chair-name-row]').forEach(row=>row.hidden=Number(row.dataset.chairNameRow)>value);}count?.addEventListener('input',chairs);if(count)chairs();
const copy=document.querySelector('[data-copy-kiosk]');copy?.addEventListener('click',async()=>{const input=document.getElementById('kioskLinkInput'),message=document.querySelector('[data-kiosk-feedback]');try{if(navigator.clipboard?.writeText)await navigator.clipboard.writeText(input.value);else{input.select();if(!document.execCommand('copy'))throw Error();}feedback(message,L.copy);}catch{feedback(message,L.copyFailed,true);}});
const qr=document.getElementById('kioskQrCode'),download=document.querySelector('[data-download-kiosk]'),status=document.getElementById('kioskQrStatus');if(qr?.dataset.ready==='1'){try{if(typeof QRCode!=='function')throw Error();const styles=getComputedStyle(document.documentElement);new QRCode(qr,{text:document.getElementById('kioskLinkInput').value,width:220,height:220,colorDark:styles.getPropertyValue('--color-ink').trim(),colorLight:styles.getPropertyValue('--color-surface').trim(),correctLevel:QRCode.CorrectLevel.H});download.disabled=false;status.textContent=status.dataset.ready;}catch{status.textContent=status.dataset.failed;download.disabled=true;}}download?.addEventListener('click',()=>{const canvas=qr.querySelector('canvas'),image=qr.querySelector('img'),url=canvas?.toDataURL('image/png')||image?.src;if(!url)return;const link=document.createElement('a');link.href=url;link.download='kiosk-qr.png';link.click();});
})();

// Keep stored personal hours intact while the clinic schedule is selected.
for (const form of document.querySelectorAll('.settings-provider-form')) {
    const personal = form.elements.weekly_override;
    const windows = form.querySelector('[data-weekly-windows]');
    if (!personal || !windows) continue;
    const sync = () => { windows.hidden = !personal.checked; };
    personal.addEventListener('change', sync);
    sync();
}
const doctorFilter = document.querySelector('[data-provider-filter]');
doctorFilter?.addEventListener('input', () => {
    const normalize = value => value.toLowerCase().replace(/[\u064b-\u065f\u0640]/g, '').replace(/[إأآ]/g, 'ا');
    const words = normalize(doctorFilter.value).trim().split(/\s+/);
    let matches = 0;
    for (const doctor of document.querySelectorAll('[data-provider-settings-id]')) {
        const name = normalize(doctor.querySelector('summary').textContent);
        doctor.hidden = !words.every(word => name.includes(word));
        if (!doctor.hidden) matches++;
    }
    document.querySelector('[data-provider-empty]').hidden = matches > 0;
});
