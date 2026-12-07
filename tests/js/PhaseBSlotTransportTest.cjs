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
async function verify(dir,dynamic,clinicOnly=false) {
  const timeParent = { children: [], appendChild(el) { el.parentNode = this; this.children.push(el); } };
  const date=new Element('2026-12-07'), duration=new Element('30'), resource=new Element(dynamic?'41':'Legacy room'), time=new Element();
  time.parentNode = timeParent;
  const room = clinicOnly ? new Element('31') : null;
  const pastHintEl = new Element();
  pastHintEl.hidden = true;
  const controls={'[data-appointment-room]':room,'[data-appointment-date]':date,'[data-appointment-duration]':duration,'[data-appointment-time]':time,'[data-past-date-hint-output]':pastHintEl};
  controls[dynamic?'[data-appointment-provider]':'[data-appointment-chair]']=resource;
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
  window.initContextualAppointmentForms({querySelectorAll:()=>[wrap]});
  assert.equal(requests.length,1);
  let url=new URL(requests[0].url);
  assert.equal(url.pathname,'/denta/appointment/available-time-slots');
  assert.equal(url.searchParams.get(dynamic?'provider_user_id':'chair_name'),dynamic?'41':'Legacy room');
  assert.equal(url.searchParams.has(dynamic?'chair_name':'provider_user_id'),false);
  assert.equal(url.searchParams.get('room_id'),clinicOnly?'31':null);
  assert.equal(url.searchParams.get('exclude_id'),'12');
  assert.equal(url.searchParams.get('edit_context'),proof);
  assert.equal(url.searchParams.get('intent'),'edit');
  assert.equal(JSON.stringify(requests[0].options.headers),JSON.stringify({'X-Requested-With':'XMLHttpRequest'}));

  // Latest request wins & HH:mm:ss normalization + CSRF object wrapper refresh
  resource.value=dynamic?'42':'Other room'; resource.listeners.change();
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
  resource.value=dynamic?'42':'Other room'; resource.listeners.change();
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
  if (clinicOnly) {
    room.value='32';room.listeners.change();
    assert.equal(new URL(requests.at(-1).url).searchParams.get('room_id'),'32');
    room.value='';const count=requests.length;room.listeners.change();assert.equal(requests.length,count);
    assert.equal(time.options.length,1);
    room.value='31';room.listeners.change();assert.equal(requests.length,count+1);
    assert.equal(new URL(requests.at(-1).url).searchParams.get('provider_user_id'),'42');
  }

}
(async()=>{for(const dir of ['ltr','rtl'])for(const dynamic of [true,false])await verify(dir,dynamic);for(const dir of ['ltr','rtl'])await verify(dir,true,true); console.log('Phase B slot transport: EN/AR legacy, advanced and clinic-only scenarios passed (EN/AR, dynamic/legacy, fail-closed disabled error states, stale 422/200 CSRF guard and recovery).');})().catch(e=>{console.error(e);process.exitCode=1;});
