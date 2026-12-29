/* Studio combobox for authorized record searches and local options. */
(()=>{'use strict';let activePicker=null;
// A background tab may have lost its membership or patient access.
// Loading immediately clears the old results, including keyboard choices.
window.addEventListener('focus', () => activePicker?.refreshPatient?.());
document.addEventListener('pointerdown',event=>{if(activePicker&&!activePicker.wrapper.contains(event.target)&&!activePicker.panel.contains(event.target))activePicker.close();});window.addEventListener('resize',()=>activePicker?.position());window.visualViewport?.addEventListener('resize',()=>activePicker?.position());window.visualViewport?.addEventListener('scroll',()=>activePicker?.position());window.addEventListener('scroll',event=>{if(activePicker&&!activePicker.panel.contains(event.target))activePicker.position();},true);window.initStudioPatientPickers=(root=document)=>{root.querySelectorAll('[data-studio-patient-picker],[data-studio-local-picker],[data-studio-remote-picker]').forEach(select=>{if(select.dataset.pickerBound)return;select.dataset.pickerBound='true';
const local = select.hasAttribute('data-studio-local-picker');
const patient = select.hasAttribute('data-studio-patient-picker');
const treatmentStock = select.hasAttribute('data-treatment-stock');
const showCode = patient && select.hasAttribute('data-show-patient-code');
function pickerResult(row) {
    if (!showCode) return row;
    const label = String(row.text || '').replace(/ \((?:No Phone)?\)$/, () => ' (' + select.dataset.noPhone + ')');
    return {...row, text: row.patient_code ? label + ' · \u2066' + row.patient_code + '\u2069' : label};
}
let previousPatient = null;
let clearing = false;
const preserveSelection = patient || local || (select.hasAttribute('data-studio-remote-picker') && !select.hasAttribute('data-clear-on-search'));
function readOptions() {
    return Array.from(select.options)
        .filter(option => option.value && !option.disabled && !option.hasAttribute('data-picker-retired'))
        .map(option => ({id: option.value, text: option.textContent.trim(), alias: option.dataset?.alias || ''}));
}
let localOptions = local ? readOptions() : [];
const normalizeName = value => value.normalize('NFKD').replace(/[\p{M}\u0640]/gu, '').toLocaleLowerCase();

const selected=document.createElement('div'),selectedText=document.createElement('span'),clear=document.createElement('button');selected.className='patient-picker-selected';selectedText.dir='auto';selected.hidden=true;clear.type='button';clear.className='patient-picker-clear';clear.setAttribute('aria-label',select.dataset.clearLabel||document.getElementById('studio-control-labels')?.dataset.clearPatient||'Clear selected patient');clear.title=clear.getAttribute('aria-label');const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg'),path=document.createElementNS(ns,'path');for(const[k,v]of Object.entries({viewBox:'0 0 24 24',fill:'none',stroke:'currentColor','stroke-width':'1.7','aria-hidden':'true'}))svg.setAttribute(k,v);path.setAttribute('d','m6 6 12 12M18 6 6 18');svg.append(path);clear.append(svg);selected.append(selectedText,clear);select.after(selected);
const syncSelection=()=>{clear.hidden=!select.value;selected.hidden=!select.value;selectedText.textContent=select.value?(select.selectedOptions[0]?.textContent?.trim()||'')+' \u00b7 #'+select.value:'';};select.addEventListener('change',syncSelection);syncSelection();
// A native dialog restores focus before its close handler. A new search on focus
// must not invalidate the decision, but a reset or new selection must.
let selectionRevision = 0;
// Ask before committing a different identity. Typing, paging and Escape are never a change.
function reviewPatient(record, commit) {
    const oldId = previousPatient ?? select.value;
    if (!patient || !select.dataset.reviewPatient || !oldId || oldId === String(record?.id ?? '')) {
        commit();
        return;
    }
    restorePatient();
    close();
    const revision = ++selectionRevision;
    const decision = select.studioReviewPatient?.(select.selectedOptions[0]?.textContent, record?.text);
    if (decision === true) return commit();
    if (!decision) return;
    decision.then(allowed => {
        if (!select.isConnected || select.disabled || select.value !== oldId || selectionRevision !== revision) return;
        if (allowed) commit();
        else sync();
    });
}
function clearSelection() {
    const changed = select.value !== '' || previousPatient !== null;
    previousPatient = null;
    close();
    searchTerm = '';
    choices = [];
    list.replaceChildren();
    status.textContent = '';
    prev.hidden = next.hidden = retry.hidden = true;
    select.value = '';
    if (changed) select.dispatchEvent(new Event('change',{bubbles:true}));
    clearing = patient;
    search.value = '';
    search.focus();
    clearing = false;
}
clear.addEventListener('click', () => reviewPatient(null, clearSelection));
const wrapper=document.createElement('div'),search=document.createElement('input'),panel=document.createElement('div'),list=document.createElement('div'),status=document.createElement('p'),retry=document.createElement('button'),paging=document.createElement('div'),prev=document.createElement('button'),next=document.createElement('button');
selected.remove();wrapper.className='patient-picker-native studio-combobox';search.type='text';search.dir='auto';search.autocomplete='off';search.spellcheck=false;search.id=select.id+'-search';search.placeholder=select.dataset.placeholder||'';search.setAttribute('role','combobox');search.setAttribute('aria-autocomplete','list');search.setAttribute('aria-haspopup','listbox');search.setAttribute('aria-expanded','false');search.required=select.required;for(const attribute of ['aria-invalid','aria-describedby','aria-errormessage'])if(select.hasAttribute(attribute))search.setAttribute(attribute,select.getAttribute(attribute));
const labels = Array.from(select.labels || []);
const label = labels.map(element => element.textContent.trim()).join(' ');
labels.forEach(element => { element.htmlFor = search.id; });
search.setAttribute('aria-label',label||search.placeholder);panel.className='studio-combobox-panel';list.id=select.id+'-options';list.setAttribute('role','listbox');list.setAttribute('aria-label',label||search.placeholder);search.setAttribute('aria-controls',list.id);status.setAttribute('role','status');status.setAttribute('aria-live','polite');status.className='studio-combobox-status';retry.type='button';retry.className='button secondary';retry.textContent=document.getElementById('studio-control-labels')?.dataset.retry||'Retry';retry.hidden=true;
paging.className='patient-picker-pages';for(const button of[prev,next]){button.type='button';button.className='button secondary';button.hidden=true;}prev.textContent=document.getElementById('studio-control-labels')?.dataset.previous||'Previous';next.textContent=document.getElementById('studio-control-labels')?.dataset.next||'Next';paging.append(prev,next);panel.append(list,status,retry,paging);select.before(wrapper);wrapper.append(search,clear,select,panel);panel.dir=document.documentElement.dir;select.classList.add('studio-combobox-value');select.tabIndex=-1;select.setAttribute('aria-hidden','true');
const nativePopover=typeof panel.showPopover==='function';if(nativePopover)panel.setAttribute('popover','manual');else panel.hidden=true;
let denied=false,timer,pending=null,version=0,page=1,expanded=false,activeIndex=-1,choices=[],searchTerm='';
if (patient && select.form?.querySelector?.('[data-booking-patient]')) {
    // An empty previous ID means this is a fresh search. A replacement also
    // clears the submitted ID temporarily, but Escape still restores a patient.
    select.studioBookingQuery = () => previousPatient === '' && !select.value ? search.value.trim() : '';
    select.studioNextBookingField = () => select.form.querySelector('[required]:enabled:invalid') ||
        select.form.querySelector('#booking-slot-retry:not([hidden]), [data-booking-review]:not([hidden])');
}
function position(){if(!expanded)return;const r=wrapper.getBoundingClientRect(),view=window.visualViewport,left=view?.offsetLeft||0,top=view?.offsetTop||0,width=view?.width||innerWidth,height=view?.height||innerHeight,padding=12;const panelWidth=Math.min(Math.max(r.width,280),width-padding*2),below=Math.max(0,top+height-r.bottom-6-padding),above=Math.max(0,r.top-top-6-padding),useBelow=below>=Math.min(panel.scrollHeight,240)||below>=above,available=useBelow?below:above;panel.style.width=panelWidth+'px';panel.style.maxHeight=Math.max(0,Math.min(320,available))+'px';const actualHeight=Math.min(panel.scrollHeight,available,320),rtl=document.documentElement.dir==='rtl',idealLeft=rtl?r.right-panelWidth:r.left;panel.style.left=Math.max(left+padding,Math.min(idealLeft,left+width-panelWidth-padding))+'px';panel.style.top=(useBelow?r.bottom+6:Math.max(top+padding,r.top-actualHeight-6))+'px';}
// Keep an uncommitted replacement out of FormData without firing a clinical change.
function restorePatient() {
    if (previousPatient === null) return;
    select.value = previousPatient;
    previousPatient = null;
    sync();
    select.dispatchEvent(new Event('patientselection'));
}
function close(){clearTimeout(timer);pending?.abort();version++;expanded=false;search.setAttribute('aria-expanded','false');search.removeAttribute('aria-activedescendant');if(nativePopover&&panel.matches(':popover-open'))panel.hidePopover();else if(!nativePopover)panel.hidden=true;if(activePicker?.select===select)activePicker=null;if(preserveSelection && previousPatient === null){searchTerm='';sync();}}
function show(){if(select.disabled||!select.isConnected)return;if(activePicker?.select!==select)activePicker?.close();expanded=true;activePicker={select,wrapper,panel,close,position,refreshPatient:patient ? load : null};search.setAttribute('aria-expanded','true');if(nativePopover&&!panel.matches(':popover-open'))panel.showPopover();else if(!nativePopover)panel.hidden=false;if(!local)position();}
function validate(){search.setCustomValidity((select.required || previousPatient !== null)&&!select.value?(select.options[0]?.textContent||search.placeholder||search.getAttribute('aria-label')):'');}
function sync(){syncSelection();clear.disabled=select.disabled;search.required=select.required;search.value=select.value?select.selectedOptions[0]?.textContent?.trim()||'':'';search.title=search.value;wrapper.classList.toggle('has-selection',!!select.value);search.disabled=select.disabled;validate();}
function choose(record) {
    if (local && !localOptions.includes(record)) return;
    reviewPatient(record, () => commitChoice(record));
}
function commitChoice(record){const id=String(record.id);let option=Array.from(select.options).find(e=>e.value===id);if(!option){option=new Option(String(record.text||''),id);select.append(option);}if (treatmentStock) {
    option.textContent = record.text;
    option.dataset.warning = record.warning || '';
    for (const key of ['price', 'quantity']) {
        if (record[key] === undefined) delete option.dataset[key];
        else option.dataset[key] = record[key];
    }
}
if(showCode && record.patient_code)option.textContent=record.text;if(record.gender)option.dataset.gender=record.gender;const changed=!local||select.value!==id;select.value=id;if(changed)select.dispatchEvent(new Event('change',{bubbles:true}));sync();close();
const nextField = select.studioNextBookingField?.();
if (nextField) nextField.focus();
else search.focus({preventScroll:true});
}
function highlight(index) {
    const options = list.children;
    if (!options.length) return;
    const nextIndex = (index + options.length) % options.length;
    const item = options[nextIndex];
    if (nextIndex !== activeIndex) {
        options[activeIndex]?.classList.toggle('is-active', false);
        activeIndex = nextIndex;
        item.classList.toggle('is-active', true);
        search.setAttribute('aria-activedescendant', item.id);
    }
    item.scrollIntoView({block: 'nearest'});
}
function renderChoices(records, openingKey) {
    choices = records;
    const selectedId = select.value;
    choices.forEach((record, index) => {
        const option = document.createElement('button');
        option.type = 'button';
        option.id = list.id + '-' + index;
        option.setAttribute('role', 'option');
        option.setAttribute('aria-selected', String(String(record.id) === selectedId));
        option.dir = 'auto';
        option.tabIndex = -1;
        option.textContent = String(record.text || '');
        option.addEventListener('pointerdown', event => event.preventDefault());
        option.addEventListener('click', () => choose(record));
        list.append(option);
    });
    status.textContent = choices.length ? '' : select.dataset.searchEmpty || '';
    position();
    if (openingKey) highlight(openingKey === 'ArrowUp' ? -1 : 0);
}
async function load(openingKey){if(denied){show();return;}pending?.abort();pending=new AbortController();const request=++version;activeIndex=-1;choices=[];prev.hidden=next.hidden=retry.hidden=true;list.replaceChildren();search.removeAttribute('aria-activedescendant');status.textContent=select.dataset.searchLoading||'';show();
if (local) {
    const terms = normalizeName(window.StudioDigits?.(searchTerm) ?? searchTerm).split(/\s+/).filter(Boolean);
    // Local choices are a snapshot. Normalize each name only when first searched.
    const matches = terms.length ? localOptions.filter(record => {
        record.searchName ??= normalizeName(record.text + ' ' + record.alias);
        return terms.every(term => record.searchName.includes(term));
    }) : localOptions;
    const pageSize = Number(select.dataset.pageSize);
    if (pageSize > 0) {
        page = Math.max(1, Math.min(page, Math.ceil(matches.length / pageSize)));
        prev.hidden = page === 1;
        next.hidden = page * pageSize >= matches.length;
        renderChoices(matches.slice((page - 1) * pageSize, page * pageSize), openingKey);
        panel.scrollTop = list.scrollTop = 0;
    } else {
        renderChoices(matches, openingKey);
    }
    return;
}
let failureStatus;
try {
    const url = new URL(select.dataset.url, location.origin);
    for (const name of select.dataset.pickerFields?.split(' ') || []) {
        url.searchParams.set(name, select.form.elements.namedItem(name).value);
    }
    let data;
    if (patient && window.StudioPatients?.find) {
        const result = await window.StudioPatients.find(url.href, searchTerm, pending.signal, page);
        data = {results:result.rows, pagination:{more:result.more}};
    } else {
        url.searchParams.set('q',window.StudioDigits?.(searchTerm) ?? searchTerm);
        url.searchParams.set('limit','5');
        url.searchParams.set('page',String(page));
        const response = await fetch(url,{credentials:'same-origin',headers:{...window.StudioHeaders,
            'X-Requested-With':'XMLHttpRequest'},signal:pending.signal});
        failureStatus = response.redirected && new URL(response.url).pathname.includes('/auth/') ? 401 : response.status;
        if (failureStatus === 401 || failureStatus === 403) throw Error('Search denied');
        data = await response.json();
        if (!response.ok || !Array.isArray(data.results)) throw Error('Lookup unavailable');
    }
    if (request !== version || !select.isConnected) return;
choices=data.results.filter(r=>(Number.isSafeInteger(Number(r.id))&&Number(r.id)>0) ||
    (select.hasAttribute('data-picker-salary-keys') && /^salary-\d{4}-\d{2}-\d{2}-[1-9]\d*(?:-[a-f0-9]{64})?$/.test(r.id)));
if(!treatmentStock&&select.value&&!searchTerm&&!choices.some(r=>String(r.id)===select.value)){const current=select.selectedOptions[0];if(current)choices.unshift({id:select.value,text:current.textContent});}prev.hidden=page===1;next.hidden=!data.pagination?.more;renderChoices(choices.map(pickerResult), openingKey);
} catch (error) {
    if (error.name === 'AbortError' || request !== version) return;
    if (error.message === 'denied') failureStatus = 403;
    denied = failureStatus === 403;
    status.textContent = window.searchRecovery(failureStatus);
    retry.hidden = denied;
    position();
}}
if (patient) document.addEventListener('studio:retire-patient-choices', () => {
    close();
    choices = [];
    activeIndex = -1;
    list.replaceChildren();
    prev.hidden = next.hidden = retry.hidden = true;
    searchTerm = '';
    status.textContent = '';
    // Retire any pending choice without discarding the committed form value.
    selectionRevision++;
    previousPatient = null;
    sync();
});
if (local) select.addEventListener('studio:choices', () => {
    localOptions = readOptions();
    if (expanded) load();
    else sync();
});
if (local && typeof MutationObserver !== 'undefined') {
    new MutationObserver(changes => {
        // Item entry can append a newly created supplier. Ordinary searches reuse the same snapshot.
        if (changes.some(change => change.type === 'childList')) localOptions = readOptions();
        sync();
    }).observe(select, {childList:true, attributes:true, attributeFilter:['disabled', 'required']});
}
select.addEventListener('change',()=>{selectionRevision++;previousPatient=null;sync();});select.addEventListener('invalid',event=>{event.preventDefault();validate();search.focus();search.reportValidity();});select.addEventListener('focus',()=>search.focus());
search.addEventListener('focus',()=>{if(clearing||expanded||select.form?.dataset?.studioAutofocus==='1')return;if(select.value)search.select();if(previousPatient===null)searchTerm='';page=1;load();});search.addEventListener('click',()=>{if(!expanded){if(previousPatient===null)searchTerm='';page=1;load();}});
search.addEventListener('input',()=>{const typed=search.value;
if (patient) {
    if (previousPatient === null && (select.value || typed)) {
        previousPatient = select.value;
        select.value = '';
        select.dispatchEvent(new Event('patientselection'));
        clear.hidden = false;
    }
    if (!expanded) show();
} else if(!preserveSelection){select.value='';select.dispatchEvent(new Event('change',{bubbles:true}));search.value=typed;}searchTerm=typed.trim();denied=false;validate();if(local){page=1;load();return;}pending?.abort();version++;choices=[];prev.hidden=next.hidden=retry.hidden=true;list.replaceChildren();search.removeAttribute('aria-activedescendant');status.textContent=select.dataset.searchLoading||'';clearTimeout(timer);
    // Broad patient prefixes can match many rows. Keep their longer pause between keystrokes.
    const delay = patient && searchTerm.length >= 3 ? 160 : 250;
    timer = setTimeout(() => { page = 1; load(); }, delay);
});
search.addEventListener('keydown',event=>{if(event.isComposing)return;if(['ArrowDown','ArrowUp'].includes(event.key)&&!expanded){event.preventDefault();searchTerm=select.value?'':search.value.trim();page=1;load(event.key);return;}if(['ArrowDown','ArrowUp','Home','End'].includes(event.key)&&expanded&&choices.length){event.preventDefault();highlight(event.key==='Home'?0:event.key==='End'?choices.length-1:(event.key==='ArrowUp'&&activeIndex<0?choices.length-1:activeIndex+(event.key==='ArrowDown'?1:-1)));}else if(event.key==='Enter'&&expanded){event.preventDefault();if(denied)return;if(!retry.hidden)load();else if(activeIndex>=0&&choices[activeIndex])choose(choices[activeIndex]);else{clearTimeout(timer);page=1;load();}}else if(event.key==='Escape'&&(expanded||previousPatient!==null)){event.preventDefault();event.stopPropagation();restorePatient();close();}else if(event.key==='Tab'&&prev.hidden&&next.hidden&&retry.hidden)close();else if(expanded && (event.key==='PageDown' || event.key==='PageUp')){
    event.preventDefault();
    const button = event.key==='PageDown' ? next : prev;
    if(!button.hidden) button.click();
}},true);
wrapper.addEventListener('focusout',event=>{if(expanded&&event.relatedTarget&&!wrapper.contains(event.relatedTarget)&&!panel.contains(event.relatedTarget))close();});
panel.addEventListener('pointerdown', event => { if (event.target.closest('.button')) event.preventDefault(); });
prev.addEventListener('click',()=>{search.focus({preventScroll:true});page=Math.max(1,page-1);load();});next.addEventListener('click',()=>{search.focus({preventScroll:true});page++;load();});retry.addEventListener('click',()=>{search.focus({preventScroll:true});load();});select.form?.addEventListener('reset',()=>{selectionRevision++;previousPatient=null;pending?.abort();version++;close();setTimeout(sync,0);});select.closest('dialog')?.addEventListener('close',()=>{selectionRevision++;pending?.abort();version++;close();});sync();
});};if (!document.currentScript?.hasAttribute('data-manual-init')) window.initStudioPatientPickers();})();
