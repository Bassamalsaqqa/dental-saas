/* Settings presentation: native navigation/forms, no automatic channel tests or configuration writes. */
(()=>{'use strict';const node=document.getElementById('settings-ui-config');if(!node)return;const c=JSON.parse(node.textContent),L=c.labels,dialog=document.getElementById('settings-confirm'),proceed=document.getElementById('settings-confirm-proceed');let trigger=null,confirmed=null;
const logo = document.querySelector('[data-current-logo]');
if (logo) {
    const showLogo = () => {
        if (!logo.naturalWidth) return;
        logo.hidden = false;
        document.querySelector('[data-logo-state]').textContent = logo.alt;
    };
    logo.addEventListener('load', showLogo);
    if (logo.complete) showLogo();
}
const current = document.querySelector('.settings-navigation [aria-current="page"]');
const menu = document.getElementById('settings-menu');
const sections = document.getElementById('settings-sections');
if (menu && sections) {
    const mobile = window.matchMedia('(max-width: 850px)');
    const toggle = open => {
        sections.hidden = !open;
        menu.setAttribute('aria-expanded', String(open));
    };
    const arrange = () => {
        const focused = menu === document.activeElement;
        menu.hidden = !mobile.matches;
        toggle(!mobile.matches || sections.contains(document.activeElement));
        if (focused && menu.hidden) current?.focus();
    };
    menu.addEventListener('click', () => toggle(sections.hidden));
    sections.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || menu.hidden) return;
        event.preventDefault();
        toggle(false);
        menu.focus();
    });
    mobile.addEventListener('change', arrange);
    arrange();
}
current?.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
    event.preventDefault();
    if (menu && !menu.hidden) {
        menu.click();
        menu.focus();
    }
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
document.querySelector('[data-settings-test]')?.addEventListener('click', event => {
    const button = event.currentTarget;
    ask(button, L.sendingConfirm, async () => {
        const result = await post(c.testUrl, new URLSearchParams({rendered_clinic_id: button.dataset.clinicId}));
        feedback(document.querySelector('[data-test-feedback]'), result.message || L.saved);
    });
});
const requestCopy = document.querySelector('[data-wa-copy]');
if (requestCopy) {
    requestCopy.hidden = false;
    requestCopy.addEventListener('click', async () => {
        const request = document.getElementById('wa-request');
        const message = document.querySelector('[data-wa-copy-feedback]');
        try {
            await navigator.clipboard.writeText(request.value);
            feedback(message, requestCopy.dataset.copied);
        } catch {
            request.focus();
            request.select();
            feedback(message, requestCopy.dataset.failed, true);
        }
    });
}
const disableSave = document.querySelector('[data-wa-disable-save]');
if (disableSave) {
    const sync = () => { disableSave.disabled = !disableSave.form.querySelector('input[type=checkbox]:checked'); };
    disableSave.form.addEventListener('change', sync);
    window.addEventListener('pageshow', sync);
    sync();
}
const pause = document.querySelector('[data-wa-pause]');
if (pause) {
    // This only stages edits to available preferences. The normal save checks still apply.
    const switches = pause.form.querySelectorAll('input[role=switch]:enabled');
    const message = pause.form.querySelector('[data-wa-pause-feedback]');
    pause.hidden = false;
    pause.addEventListener('click', () => {
        switches.forEach(input => { input.checked = false; });
        feedback(message, message.dataset.message);
    });
    pause.form.addEventListener('change', () => feedback(message, ''));
}
const copy=document.querySelector('[data-copy-kiosk]');copy?.addEventListener('click',async()=>{const input=document.getElementById('kioskLinkInput'),message=document.querySelector('[data-kiosk-feedback]');try{if(navigator.clipboard?.writeText)await navigator.clipboard.writeText(input.value);else{input.select();if(!document.execCommand('copy'))throw Error();}feedback(message,L.copy);}catch{feedback(message,L.copyFailed,true);}});
const qr=document.getElementById('kioskQrCode'),download=document.querySelector('[data-download-kiosk]'),status=document.getElementById('kioskQrStatus');if(qr?.dataset.ready==='1'){try{if(typeof QRCode!=='function')throw Error();const styles=getComputedStyle(document.documentElement);new QRCode(qr,{text:document.getElementById('kioskLinkInput').value,width:220,height:220,colorDark:styles.getPropertyValue('--color-ink').trim(),colorLight:styles.getPropertyValue('--color-surface').trim(),correctLevel:QRCode.CorrectLevel.H});download.disabled=false;status.textContent=status.dataset.ready;}catch{status.textContent=status.dataset.failed;download.disabled=true;}}download?.addEventListener('click',()=>{const canvas=qr.querySelector('canvas'),image=qr.querySelector('img'),url=canvas?.toDataURL('image/png')||image?.src;if(!url)return;const link=document.createElement('a');link.href=url;link.download='kiosk-qr.png';link.click();});
})();
