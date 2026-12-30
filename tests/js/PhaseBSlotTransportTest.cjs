const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

class Element {
  constructor(value='') { this.value=value; this.disabled=false; this.dataset={}; this.options=[]; this.listeners={}; this.children=[]; this.parentNode=null; }
  replaceChildren() { this.options=[]; this.children=[]; this.value=''; }
  appendChild(option) { this.options.push(option); this.children.push(option); }
  addEventListener(name,handler) { this.listeners[name]=handler; }
  dispatchEvent() {}
  remove() { if (this.parentNode && Array.isArray(this.parentNode.children)) { this.parentNode.children = this.parentNode.children.filter(c => c !== this); } }
}
async function verify(dir) {
  const timeParent = { children: [], appendChild(el) { el.parentNode = this; this.children.push(el); } };
  const date=new Element('2026-12-07'), duration=new Element('30'), resource=new Element('41'), time=new Element();
  time.parentNode = timeParent;
  const room = new Element('31');
  const pastHintEl = new Element();
  pastHintEl.hidden = true;
  const controls={'[data-appointment-room]':room,'[data-appointment-date]':date,'[data-appointment-duration]':duration,'[data-appointment-time]':time,'[data-past-date-hint-output]':pastHintEl};
  controls['[data-appointment-provider]']=resource;
  const proof = 'e'.repeat(64);
  const wrap={dataset:{slotsUrl:'https://example.test/denta/appointment/available-time-slots',excludeId:'12',editContext:proof,clinicToday:'2026-12-07',pastDateHint:'Past visits are recorded on their selected date.'},querySelector:s=>s==='.slot-load-error'?(timeParent.children.find(c=>String(c.className||'').includes('slot-load-error'))||null):(controls[s]||null)};
  const requests=[];
  const csrfMeta = { content: 'tok0' };
  const csrfNameMeta = { content: 'csrf_test_name' };
  const csrfHidden = { name: 'csrf_test_name', value: 'tok0' };
  const document={
    documentElement:{dir},
    createElement:()=>new Element(),
    createTextNode:text=>({textContent:text}),
    querySelector:sel=>sel==='meta[name=csrf-name]'?csrfNameMeta:(sel==='meta[name=csrf-token]'?csrfMeta:null),
    querySelectorAll:sel=>sel==='input[type=hidden]'?[csrfHidden]:[],
    addEventListener:()=>{}
  };
  const window={location:{origin:'https://example.test',href:'https://example.test/denta/patient/1'},setTimeout:fn=>fn()};
  const fetch=(url,options)=>new Promise((resolve,reject)=>requests.push({url,options,resolve,reject}));
  const context={window,document,fetch,URL,Event:class{},AbortController:class{constructor(){this.signal={};}abort(){}},console};
  vm.runInNewContext(fs.readFileSync('public/assets/js/contextual-workspace.js','utf8'),context);
  const scope = {querySelectorAll:()=>[wrap]};
  const hidden = '.app-drawer[aria-hidden="true"]';
  const drawer = {};
  wrap.closest = selector => selector === hidden ? drawer : null;
  window.initContextualAppointmentForms(scope);
  assert.equal(requests.length,0,'Opening the patient page must not fetch hidden booking slots');
  wrap.closest = () => null;
  window.initContextualAppointmentForms(scope);
  assert.equal(requests.length,1,'Opening the drawer fetches availability once');
  let url=new URL(requests[0].url);
  assert.equal(url.pathname,'/denta/appointment/available-time-slots');
  assert.equal(url.searchParams.get('provider_user_id'),'41');
  assert.equal(url.searchParams.has('chair_name'),false);
  assert.equal(url.searchParams.get('room_id'),'31');
  assert.equal(url.searchParams.get('exclude_id'),'12');
  assert.equal(url.searchParams.get('edit_context'),proof);
  assert.equal(url.searchParams.get('intent'),'edit');
  assert.equal(JSON.stringify(requests[0].options.headers),JSON.stringify({'X-Requested-With':'XMLHttpRequest'}));

  // Latest request wins & HH:mm:ss normalization + CSRF object wrapper refresh
  resource.value='42'; resource.listeners.change();
  assert.equal(requests.length,2);
  requests[1].resolve({ok:true,json:async()=>({0:{value:'11:00:00',display:'11:00'},csrf_token:'tok1'})});
  await new Promise(setImmediate);
  assert.equal(time.options[1].value,'11:00');
  assert.equal(csrfMeta.content,'tok1');
  assert.equal(csrfHidden.value,'tok1');
  requests[0].resolve({ok:true,json:async()=>[{value:'10:00',display:'Stale'}]});
  await new Promise(setImmediate);
  assert.equal(time.options[1].value,'11:00');

  // Removing editContext must NOT send bare exclude_id; clearing excludeId enables past-date hint when date < clinicToday
  delete wrap.dataset.editContext;
  delete wrap.dataset.excludeId;
  assert.equal(pastHintEl.hidden, true);
  date.value = '2026-12-06';
  date.listeners.change();
  assert.equal(pastHintEl.hidden, false);
  assert.equal(pastHintEl.textContent, 'Past visits are recorded on their selected date.');
  requests.pop().resolve({ok:true,json:async()=>[]});
  await new Promise(setImmediate);
  date.value = '2026-12-07';
  assert.equal(pastHintEl.hidden, false);
  resource.value=''; resource.listeners.change();
  assert.equal(pastHintEl.hidden, true);
  assert.equal(requests.length,2); assert.equal(time.options.length,1); assert.equal(time.value,'');
  resource.value='42'; resource.listeners.change();
  const bareUrl = new URL(requests[2].url);
  assert.equal(bareUrl.searchParams.has('exclude_id'),false);
  assert.equal(bareUrl.searchParams.has('edit_context'),false);
  assert.equal(bareUrl.searchParams.has('intent'),false);
  requests[2].reject(new Error('Synthetic failure')); await new Promise(setImmediate);
  assert.equal(time.disabled,true);
  assert.equal(time.options.length,1); assert.equal(time.value,'');
  assert.equal(/Stale|DoctorScheduling\./.test(time.options[0].textContent),false);

  // HTTP 422 JSON error displays truthful error message and disables timeSelect
  resource.listeners.change();
  requests[3].resolve({ok:false,status:422,json:async()=>({error:'Invalid legacy chair',csrf_token:'tok2'})});
  await new Promise(setImmediate);
  assert.equal(time.disabled,true);
  assert.equal(time.options[0].textContent,'Invalid legacy chair');
  assert.equal(csrfMeta.content,'tok2');
  assert.ok(wrap.querySelector('.slot-load-error'));

  // HTTP 200 JSON error payload fails closed (disabled = true), preserves CSRF & message
  resource.listeners.change();
  requests[4].resolve({ok:true,status:200,json:async()=>({error:'Chair invalid',csrf_token:'tok3'})});
  await new Promise(setImmediate);
  assert.equal(time.disabled,true);
  assert.equal(time.value,'');
  assert.equal(time.options[0].textContent,'Chair invalid');
  assert.equal(csrfMeta.content,'tok3');

  // Stale error response must not disable newer valid selection, and recovery re-enables select
  resource.listeners.change();
  const staleErrorReq = requests[5];
  resource.listeners.change();
  requests[6].resolve({ok:true,status:200,json:async()=>({slots:[{value:'14:00',display:'14:00'}],csrf_token:'tok4'})});
  await new Promise(setImmediate);
  assert.equal(time.disabled,false);
  assert.equal(time.options[1].value,'14:00');
  staleErrorReq.resolve({ok:true,status:200,json:async()=>({error:'Stale error',csrf_token:'tok_stale_200'})});
  await new Promise(setImmediate);
  assert.equal(time.disabled,false);
  assert.equal(time.options[1].value,'14:00');
  assert.equal(csrfMeta.content,'tok4');
  assert.equal(csrfHidden.value,'tok4');
  assert.equal(wrap.querySelector('.slot-load-error'),null);

  // Delayed stale HTTP 422 carrying a csrf_token must NOT overwrite newer valid CSRF token or slots
  resource.listeners.change();
  const stale422Req = requests[7];
  resource.listeners.change();
  requests[8].resolve({ok:true,status:200,json:async()=>({slots:[{value:'15:00',display:'15:00'}],csrf_token:'tok5'})});
  await new Promise(setImmediate);
  assert.equal(time.disabled,false);
  assert.equal(time.options[1].value,'15:00');
  assert.equal(csrfMeta.content,'tok5');
  assert.equal(csrfHidden.value,'tok5');
  stale422Req.resolve({ok:false,status:422,json:async()=>({error:'Stale 422 error',csrf_token:'tok_stale_422'})});
  await new Promise(setImmediate);
  assert.equal(time.disabled,false);
  assert.equal(time.options[1].value,'15:00');
  assert.equal(csrfMeta.content,'tok5');
  assert.equal(csrfHidden.value,'tok5');
  assert.equal(wrap.querySelector('.slot-load-error'),null);

  // Mid-flight response.json() race: stale HTTP 422 finishes JSON parse AFTER newer request succeeds
  resource.listeners.change();
  const midflightStale422Req = requests[9];
  let resolveMidflightJson = null;
  midflightStale422Req.resolve({ok:false,status:422,json:()=>new Promise((res)=>{resolveMidflightJson=res;})});
  await new Promise(setImmediate);
  resource.listeners.change();
  requests[10].resolve({ok:true,status:200,json:async()=>({slots:[{value:'16:00',display:'16:00'}],csrf_token:'tok6'})});
  await new Promise(setImmediate);
  assert.equal(time.disabled,false);
  assert.equal(time.options[1].value,'16:00');
  assert.equal(csrfMeta.content,'tok6');
  resolveMidflightJson({error:'Midflight stale 422',csrf_token:'tok_stale_midflight_422'});
  await new Promise(setImmediate);
  assert.equal(time.disabled,false);
  assert.equal(time.options[1].value,'16:00');
  assert.equal(csrfMeta.content,'tok6');
  assert.equal(csrfHidden.value,'tok6');
  assert.equal(wrap.querySelector('.slot-load-error'),null);
  {
    const before = requests.length;
    room.value='32';room.listeners.input?.();room.listeners.change();
    assert.equal(requests.length-before,1,'one lookup per room selection');
    duration.value='37';duration.listeners.input();duration.listeners.change?.();
    assert.equal(requests.length-before,2,'one lookup per duration input including blur');
    assert.equal(new URL(requests.at(-1).url).searchParams.get('room_id'),'32');
    room.value='';const count=requests.length;room.listeners.change();assert.equal(requests.length,count);
    assert.match(time.options[0].textContent,dir==='rtl'?/الغرفة/:/room/);
    assert.equal(time.options.length,1);
    room.value='31';room.listeners.change();assert.equal(requests.length,count+1);
    assert.equal(new URL(requests.at(-1).url).searchParams.get('provider_user_id'),'42');
  }

  // The patient drawer can start with time alone and keep it through either selection order.
  document.getElementById = () => null;
  context.Option = class { constructor(text,value,initial,selected) { Object.assign(this,{text,value,selected}); } };
  vm.runInNewContext(fs.readFileSync('public/assets/js/studio-booking.js','utf8'),context);
  const feedback = controls['[data-slot-feedback]'] = new Element();
  wrap.dataset = {slotsUrl:'https://example.test/denta/appointment/available-time-slots',roomBusy:'Busy'};
  resource.value = room.value = time.value = '';
  room.options = [new Element('31'),new Element('32')];
  resource.options = [new Element('41'),new Element('42')];
  time.replaceChildren = function(...nodes) { this.options=nodes; this.value=nodes.find(n=>n.selected)?.value || ''; };
  window.initContextualAppointmentForms({querySelectorAll:()=>[wrap]});
  const day = requests.at(-1), count = requests.length;
  assert.equal(new URL(day.url).searchParams.get('partial'),'1');
  day.resolve({ok:true,json:async()=>[{value:'09:00:00',display:'09:00',available_provider_ids:[42],available_room_ids:[32]}]});
  await new Promise(setImmediate);
  time.value='09:00'; time.listeners.change();
  assert.ok(room.options[0].disabled && resource.options[0].disabled);
  assert.equal(room.value + resource.value,'');
  for (const field of dir === 'rtl' ? [room, resource] : [resource, room]) {
    field.value = field.options[1].value;
    field.listeners.change({target:field});
  }
  assert.equal(time.value,'09:00');
  assert.equal(requests.length,count);
  assert.ok(feedback.hidden);
  date.value='2026-12-09'; date.listeners.change({target:date});
  requests.at(-1).resolve({ok:true,json:async()=>[{value:'09:00:00',available_provider_ids:[42],available_room_ids:[32]}]});
  await new Promise(setImmediate);
  assert.equal(time.value,'');
  assert.equal(wrap.dataset.prefillAppointmentTime,undefined);
}
(async()=>{for(const dir of ['ltr','rtl']) await verify(dir); console.log('EN/AR doctor and room slot transport, stale responses, CSRF and recovery passed.');})().catch(e=>{console.error(e);process.exitCode=1;});
