/* Shared unsaved-form behavior; canonical form submission remains server-owned. */
(() => {
const form=document.querySelector('[data-unsaved-form]');if(!form)return;
const snapshot=()=>JSON.stringify(Array.from(form.elements).filter(e=>e.name&&(e.type!=='hidden'||e.hasAttribute('data-track-edits'))&&e.type!=='submit'&&e.type!=='button').map(e=>[e.name,e.type==='checkbox'||e.type==='radio'?e.checked:e.value]));
let original=snapshot(),leaving=false,interacted=false;const dialog=document.getElementById('form-discard-dialog');let cancelTarget=null,cancelTrigger=null;
// Widget initialization may refresh the baseline, but only a confirmed save clears a returned draft.
const edited = () => snapshot() !== original;
const dirty = () => form.hasAttribute('data-recovered') || edited();
form.addEventListener('input',()=>{interacted=true;});
form.addEventListener('change',()=>{interacted=true;});
const acceptInitialValues=()=>{if(!interacted&&!leaving)original=snapshot();};
document.addEventListener('DOMContentLoaded',acceptInitialValues,{once:true});
form.addEventListener('studio:initial-values-ready',acceptInitialValues);
form.addEventListener('studio:form-saved', () => {
    form.removeAttribute('data-recovered');
    original = snapshot();
});
window.addEventListener('beforeunload',e=>{if(dirty()&&!leaving&&!submitting()){e.preventDefault();e.returnValue='';}});
const pendingText=form.dataset.pendingText;
const nativePending=form.matches('[data-patient-create-form],[data-prevent-repeat]')&&(form.getAttribute('method') || 'get').toLowerCase()==='post'&&Boolean(pendingText);
let activeSubmission=null,submissionEvent=null;
const submitting=()=>activeSubmission || (submissionEvent && !submissionEvent.defaultPrevented);
const restoreAttribute=(element,name,value)=>{if(value===null)element.removeAttribute(name);else element.setAttribute(name,value);};
const restorePendingState=()=>{
    if(!activeSubmission)return;
    const {buttons,busy}=activeSubmission;
    if(Array.isArray(buttons)){
        buttons.forEach(({button,nodes,disabled})=>{
            button.replaceChildren(...nodes);
            restoreAttribute(button,'aria-disabled',disabled);
        });
    }
    restoreAttribute(form,'aria-busy',busy);
    activeSubmission=null;
};
form.addEventListener('submit',e=>{
    if(nativePending&&submitting()){
        e.preventDefault();
        e.stopImmediatePropagation();
        return;
    }
    submissionEvent=e;
    // Native clicks can flush microtasks between submit listeners. Wait for
    // the whole dispatch, and ignore callbacks superseded by retry or Back.
    setTimeout(()=>{
        if(submissionEvent!==e)return;
        submissionEvent=null;
        if(e.defaultPrevented)return;
        leaving=true;
        if(!nativePending)return;
        const buttons=Array.from(form.querySelectorAll('button[type="submit"]'));
        const submitter=e.submitter||buttons[0]||null;
        activeSubmission={
            buttons:buttons.map(btn=>({
                button:btn,
                nodes:[...btn.childNodes],
                disabled:btn.getAttribute('aria-disabled')
            })),
            busy:form.getAttribute('aria-busy')
        };
        form.setAttribute('aria-busy','true');
        buttons.forEach(btn=>{
            btn.setAttribute('aria-disabled','true');
            // Keep name/value enabled so the clicked action remains a successful control.
            if(btn===submitter&&!btn.querySelector('input,select,textarea')){
                btn.replaceChildren(document.createTextNode(pendingText));
            }
        });
    });
});
form.addEventListener('click',e=>{
    const btn=e.target.closest('button[type="submit"]');
    if(nativePending&&btn&&submitting()){
        e.preventDefault();
        e.stopImmediatePropagation();
    }
},true);
form.addEventListener('keydown',e=>{
    if((e.key==='Enter'||e.key===' ')&&nativePending&&submitting()){
        const btn=e.target.closest('button[type="submit"]');
        if(btn){
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }
},true);
document.addEventListener('click', event => {
    const link = event.target.closest('[data-form-cancel], [data-phone-search] a, [data-retry-language]');
    if (!link || event.defaultPrevented || !dirty() || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    if (link.closest('[data-retry-language]') && !edited()) {
        // The server issued a one-use language link containing exactly the restored fields.
        queueMicrotask(() => { if (!event.defaultPrevented) leaving = true; });
        return;
    }
    if (link.closest('[data-phone-search]') && form.contains(link)) {
        if (submitting()) { event.preventDefault(); return; }
        const answered = JSON.parse(snapshot()).some(([name,value]) => name !== 'phone' && value);
        if (!answered) { leaving = true; return; }
    }
    event.preventDefault();
    cancelTarget = link.href;
    cancelTrigger = link;
    dialog.showModal();
});
dialog.querySelector('[data-discard-stay]')?.addEventListener('click',()=>dialog.close());
dialog.querySelector('[data-discard-confirm]')?.addEventListener('click',()=>{leaving=true;window.location.assign(cancelTarget);});
dialog.addEventListener('close', () => {
    if (dialog.open || !cancelTrigger?.isConnected) return;
    cancelTrigger.focus({preventScroll:true});
    // Native dialog close can restore focus without undoing the document scroll.
    cancelTrigger.scrollIntoView({block:'nearest', inline:'nearest', behavior:'instant'});
});
window.addEventListener('pageshow',()=>{
    leaving=false;
    submissionEvent=null;
    restorePendingState();
});
})();
