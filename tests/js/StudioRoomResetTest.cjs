/* Run from repository root with Node. Local handler test with synthetic DOM only.
   form.reset() dispatches reset then restores values, not disabled attributes. */
'use strict'
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict')
class NodeMock {
 constructor(data={}) { Object.assign(this,{listeners:{},dataset:{},value:'',disabled:false,hidden:false,options:[],classList:{remove(){},add(){}},kids:{},parentElement:{}},data) }
 addEventListener(k,f){(this.listeners[k]??=[]).push(f)}
 dispatchEvent(e){for(const fn of this.listeners[e.type]||[])fn(e)}
 querySelector(k){return this.kids[k]||null}
 querySelectorAll(){return []}
 closest(k){return k==='.form-field'?this.parentElement:null}
 replaceChildren(...opts){this.options=opts}
 hasAttribute(){return false}
 focus(){}
}
const N=data=>new NodeMock(data)
function run(queue, useWalkIn, changeDate) {
 const document=N(), window=N(), form=N(), feedback=N(), cancel=N(),discard=N(),dialog=N({dataset:{createKind:'appointment'},open:false})
 dialog.showModal=()=>dialog.open=true; dialog.close=()=>dialog.open=false
 const room=N({name:'room_id',options:[N(),N({value:'7'}),N({value:'8'})]}),doctor=N({name:'provider_user_id'}),walk=N({name:'walk_in',type:'checkbox',checked:false,dataset:{queueReady:String(queue)}})
 const time=N({form,name:'appointment_time'}),day=N({value:'2026-12-30',name:'appointment_date',id:'appointmentDate',type:'date',disabled:false,validity:{valid:true},form}),duration=N({value:'45'}),submit=N({textContent:'Book'})
 const ids={'booking-config':N({textContent:JSON.stringify({manualTime:false,labels:{select:'Select',loading:'Loading',empty:'Empty'}}),closest:()=>dialog}),appointmentDate:day,appointmentTime:time,duration,'booking-slot-feedback':N(),'booking-slot-retry':N()}
 document.getElementById=k=>ids[k]||null
 document.kids={'[data-appointment-provider]':doctor,'[data-appointment-room]':room}
 document.querySelectorAll=k=>k==='[data-studio-create-dialog]'?[dialog]:[]
 const fallback=N({href:'http://localhost/appointment/create?date=2026-12-30&return_to=appointments%3Fdate%3D2026-12-30'})
 Object.defineProperty(room, 'selectedOptions', {get:()=>room.options.filter(o=>o.value===room.value)})
 form.elements=[room,doctor,walk,time,day]; form.elements.appointment_date=day;form.elements.namedItem=k=>form.elements.find(n=>n.name===k)
 form.kids={'#appointmentDate':day,'[name="appointment_date"]':day,'input[name="appointment_date"]':day,'footer>a':fallback,'[data-walk-in] input':walk,'#bookingWalkIn':walk,'[data-appointment-room]':room,'button[type="submit"]':submit}
 form.reset=()=>{form.dispatchEvent(new Event('reset'));day.value='2026-12-30';walk.checked=false;room.value=doctor.value=time.value=''}
 dialog.kids={'form':form,'[data-create-feedback]':feedback,'[data-create-discard]':discard,'[data-create-success]':N(),'[data-intake-keep]':N(),'[data-intake-discard]':cancel,'[data-intake-another]':N()}
 feedback.kids={'[data-create-reconcile]':N({getAttribute:()=>null}),'p':N(),'ul':N()}
 discard.kids=dialog.kids
 const sandbox=vm.createContext({document,window,Event,AbortController,location:{origin:'http://localhost',href:'http://localhost/dashboard'},URL,Option:class{constructor(text,value){Object.assign(this,{text,value})}},fetch:()=>new Promise(()=>{}),console})
 for(const script of ['booking','create-dialog'])vm.runInContext(fs.readFileSync('public/assets/js/studio-'+script+'.js','utf8'),sandbox,{filename:script+'.js'})
 const open=id=>{let link=N({dataset:{prefillRoom:id}}); document.dispatchEvent({type:'click',button:0,preventDefault(){},target:{closest:key=>key==='[data-booking-create-open]'?link:null}})}
 open('7');assert.equal(room.value,'7')
 if(useWalkIn){walk.checked=true;walk.dispatchEvent(new Event('change'));assert.equal(room.disabled,Boolean(queue))}
 dialog.dispatchEvent(new Event('cancel',{cancelable:true}))
 if(!discard.hidden)cancel.dispatchEvent(new Event('click'))
 assert.equal(dialog.open,false)
 open('8')

 // Model a date edit on the real field and the resulting bubbling form event.
 if(changeDate) {
   day.value='2026-12-31'
   for(const type of ['input','change']) {
     const event={type,target:day,bubbles:true}
     day.dispatchEvent(event); form.dispatchEvent(event)
   }
 }
 fallback.dispatchEvent({type:'click',button:0,target:fallback,preventDefault(){throw Error('Unexpectedly blocked link')}})
 const query=new URL(fallback.href).searchParams
 const result={queue,useWalkIn,expectedRoom:'8',actualRoom:query.get('room_id'),expectedDate:day.value,actualDate:query.get('date'),returnTo:query.get('return_to')}
 const passes=result.actualRoom===result.expectedRoom && result.actualDate===result.expectedDate && result.returnTo==='appointments?date=2026-12-30' && !room.disabled
 assert.equal(room.value,'8')
 assert.equal(query.get('room_id'),'8')
 assert.equal(query.get('date'),day.value)
 assert.equal(query.get('return_to'),'appointments?date=2026-12-30')
 day.value='2026-02-30'
 form.dispatchEvent({type:'change',target:day})
 assert.equal(new URL(fallback.href).searchParams.has('date'),false)
 day.value=''
 form.dispatchEvent({type:'input',target:day})
 assert.equal(new URL(fallback.href).searchParams.has('date'),false)
 dialog.kids['[data-intake-another]'].dispatchEvent(new Event('click'))
 assert.equal(new URL(fallback.href).searchParams.get('room_id'),null)
 assert.equal(new URL(fallback.href).searchParams.get('date'),'2026-12-30')
 console.log(JSON.stringify({...result,passes}))
 return passes
}
const results=[]
for(const changeDate of [false,true]) for (const queue of [0,1]) for (const walk of [false,true]) results.push(run(queue,walk,changeDate))
console.log(results.filter(Boolean).length+' of '+results.length+' passed')
if(!results.every(Boolean))process.exitCode=1
