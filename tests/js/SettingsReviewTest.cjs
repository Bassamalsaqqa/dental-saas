'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const {readFileSync} = require('node:fs');

function node(extra = {}) {
    const events = {};
    return {
        dataset:{}, children:[], append(...items) { this.children.push(...items); },
        replaceChildren(){ this.children = []; },
        addEventListener(type, fn){ events[type] = fn; },
        emit(type) {
            const event = {defaultPrevented:false, preventDefault(){ this.defaultPrevented = true; }};
            events[type]?.(event);
            return event.defaultPrevented;
        },
        querySelectorAll:()=>[], querySelector:()=>null, ...extra,
    };
}

function fixture(plan = false, recovered = false) {
    const list = node(), accept = node(), cancel = node(), message = node();
    const dialog = node({
        dataset:{current:'Current', proposed:'Proposed', empty:'Empty'},
        showModal(){ this.open = true; }, close(){ this.open = false; this.emit('close'); },
        querySelector:key=>({dl:list, '[data-accept]':accept, '[data-settings-proceed]':accept,
            '[data-settings-cancel]':cancel, '[data-settings-message]':message}[key] || node()),
    });
    const field = (title, value, saved) => node({labels:[{textContent:title}], value, dataset:{saved}});
    const name = field('Clinic','<نص>', 'Old');
    const file = Object.assign(field('Logo','','Existing'),{type:'file', files:[]});
    file.dataset.removed = 'Removed';
    const elements = {clinic_logo_remove:{checked:false}, plan_id:field('Plan','Plus #3','Base #1'),
        duration:field('Term','Year'), reason:field('Reason','')};
    const form = node({
        elements, hasAttribute:key=>key === 'data-plan-request' ? plan : key === 'data-recovered' && recovered,
        querySelectorAll:key=>key === '[data-saved]' ? [name,file] : [],
        posts:0, requestSubmit(){ if (!this.emit('submit')) this.posts++; },
    });
    const document = node({
        createElement:()=>node(), querySelector:key=>key.startsWith('form') ? form : null,
        querySelectorAll:key=>key === 'form[data-settings-form]' ? [form] : [],
        getElementById:id=>id === 'settings-ui' ? {textContent:'{}'} : dialog,
    });
    const run = script=>vm.runInNewContext(readFileSync(__dirname+'/../../public/assets/js/'+script+'.js','utf8'),
        {document, window:node(), queueMicrotask});
    const values = ()=>list.children.map(group=>group.children[1].children[0].textContent);
    return {form, name, file, dialog, accept, cancel, message, list, run, values};
}

test('profile compares saved values, preserves the draft on cancel and rechecks before posting', () => {
    const {form,name,dialog,accept,run,values} = fixture(false,true);
    run('studio-settings-review');
    form.requestSubmit();
    assert.deepEqual(values(), ['Old','<نص>']);
    dialog.close();
    accept.emit('click');
    assert.equal(form.posts,0);
    assert.equal(name.value,'<نص>');
    form.requestSubmit();
    name.value = 'Changed';
    accept.emit('click');
    assert.deepEqual(values(), ['Old','Changed']);
    assert.equal(form.posts,0);
    accept.emit('click');
    accept.emit('click');
    assert.equal(form.posts,1);
});

test('unchanged profile skips review and logo replacement wins over removal', () => {
    const {form,name,file,run,values} = fixture();
    run('studio-settings-review');
    name.value = 'Old';
    form.requestSubmit();
    assert.equal(form.posts,1);
    form.elements.clinic_logo_remove.checked = true;
    form.requestSubmit();
    assert.deepEqual(values(), ['Existing','Removed']);
    file.files = [{name:'clinic.png'}];
    form.requestSubmit();
    assert.deepEqual(values(), ['Existing','clinic.png']);
});

test('plan preview lists the request and excludes unrelated fields', () => {
    const {form,run,values,accept} = fixture(true);
    form.elements.token = {value:'unrelated'};
    run('studio-settings-review');
    form.requestSubmit();
    assert.deepEqual(values(), ['Base #1','Plus #3','Year']);
    assert.equal(form.posts,0);
    accept.emit('click');
    assert.equal(form.posts,1);
});

for (const recovered of [false,true]) test('currency defaults review, recovered='+recovered, () => {
    const {form,run,list,message,cancel,accept} = fixture(false,recovered);
    form.dataset = {defaults:'New clinics',current:'Current',proposed:'Proposed',draftNote:'Draft'};
    const options = [{textContent:'ILS',defaultSelected:true},{textContent:'USD'}];
    const currency = {name:'default_currency',labels:[{textContent:'Currency'}],options,selectedOptions:[options[1]],selectedIndex:1};
    form.elements = [currency];
    form.querySelectorAll = key=>key === 'select' ? [currency] : [];
    run('studio-platform-settings');
    form.requestSubmit();
    assert.deepEqual(list.children.map(n=>n.textContent),recovered
        ? ['Currency · Proposed','USD'] : ['Currency · Current','ILS','Currency · Proposed','USD']);
    assert.equal(message.textContent,recovered ? 'New clinics Draft' : 'New clinics');
    cancel.emit('click');
    assert.equal(form.posts,0);
    form.requestSubmit();
    options.push({textContent:'EUR'});
    currency.selectedIndex = 2;
    currency.selectedOptions = [options[2]];
    accept.emit('click');
    assert.equal(form.posts,0);
    assert.equal(list.children.at(-1).textContent,'EUR');
    accept.emit('click');
    assert.equal(form.posts,1);
});
