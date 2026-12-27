// Run the real slot picker against synthetic availability. No DOM package, browser or network.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync('public/assets/js/studio-booking.js', 'utf8');

class Field extends EventTarget {
    constructor(value = '') { super(); this.value = value; this.hidden = true; }
    removeAttribute(key) { delete this[key]; }
    closest() { return null; }
    replaceChildren(...options) { this.value = options.find(option => option.selected)?.value ?? ''; }
    focus() { this.focused = true; }
}
class Option {
    constructor(label, value, initial, selected) { Object.assign(this, {label, value, selected}); }
}

(async () => {
    const time = new Field(), date = new Field('2027-05-09'), suggestion = new Field();
    const room = new Field('31'), provider = new Field('2');
    time.form = new Field();
    const requests = [];
    const controls = {
        appointmentTime: time, appointmentDate: date, duration: new Field('45'),
        'booking-slot-suggestion': suggestion, 'booking-slot-feedback': new Field(),
        'booking-slot-retry': new Field(), 'booking-config': new Field()
    };
    controls['booking-config'].textContent = JSON.stringify({
        url: '/appointment/available-time-slots', requiresUpcoming: true, selectedTime: '11:15',
        labels: {suggest: 'Choose', empty: 'No times', timeUnavailable: 'Choose another time'}
    });
    vm.runInNewContext(source, {
        window: {}, location: {origin: 'https://synthetic.invalid'}, URL, Event, Option, AbortController,
        fetch: url => new Promise(resolve => requests.push({url, resolve})),
        document: {
            getElementById: id => controls[id], addEventListener() {},
            querySelector: key => key === '[data-appointment-provider]' ? provider : room
        }
    });
    async function slots(index, ...times) {
        requests[index].resolve({ok: true, json: async () => times.map(value => ({value, display: value}))});
        await new Promise(resolve => setImmediate(resolve));
    }
    assert.deepEqual(Object.fromEntries(requests[0].url.searchParams), {
        date: date.value, duration: '45', partial: '1', intent: 'upcoming'
    });
    await slots(0, '11:15', '11:45');
    assert.equal(time.value, '11:15');
    time.form.dispatchEvent(new Event('studio:refresh-slots'));
    await slots(1, '10:45', '11:45', '12:00');
    assert.equal(time.value, '');
    assert.equal(suggestion.hidden, false);
    assert.equal(suggestion.value, '11:45');
    suggestion.dispatchEvent(new Event('click'));
    assert.equal(time.value, '11:45');
    assert(time.focused && suggestion.hidden);
    provider.value = '3';
    provider.dispatchEvent(new Event('change'));
    room.value = '32';
    room.dispatchEvent(new Event('change'));
    await slots(3, '10:00', '10:30');
    await slots(2, '12:30');
    assert.equal(suggestion.value, '10:30');
    assert.equal(time.value, '');
    date.dispatchEvent(new Event('change'));
    assert(suggestion.hidden);
    await slots(4);
    assert(suggestion.hidden && !time.value);
    assert.equal(controls['booking-slot-feedback'].textContent, 'No times');
    room.value = '';
    room.dispatchEvent(new Event('change'));
    requests[5].resolve({ok:false, json:async () => ({error:'Try again'})});
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(controls['booking-slot-retry'].hidden, false);
    controls['booking-slot-retry'].dispatchEvent(new Event('click'));
    await slots(6, '11:45');
    assert.equal(time.value, '11:45');
    assert.equal(room.value, '');
    assert.equal(provider.value, '3');
    for (const moved of [false, true]) {
        const alert = {id:'edit-time-error'};
        const choice = new Field(), editTime = new Field();
        let available = '11:45';
        choice.setAttribute = (key, value) => { choice[key] = value; };
        editTime.form = new Field();
        const edit = {...controls, appointmentTime:editTime, 'edit-time-error':alert, 'booking-slot-suggestion':choice,
            'booking-config':Object.assign(new Field(), {textContent:JSON.stringify({
                ...JSON.parse(controls['booking-config'].textContent), editing:true
            })})};
        const document = {activeElement:alert, getElementById:id => edit[id], addEventListener() {},
            querySelector: () => new Field('2')};
        vm.runInNewContext(source, {
            document, window:{}, location:{origin:'https://synthetic.invalid'}, URL, Event, Option, AbortController,
            fetch:async () => ({ok:true, json:async () => [{value:available, display:available}]})
        });
        if (moved) document.activeElement = date;
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(choice.hidden, false);
        assert.equal(Boolean(choice.focused), !moved);
        if (!moved) assert.equal(choice['aria-describedby'], alert.id);
        assert.equal(editTime.value, '');
        choice.dispatchEvent(new Event('click'));
        assert.equal(editTime.value, '11:45');
        available = '12:00';
        choice.focused = false;
        document.activeElement = editTime;
        editTime.form.dispatchEvent(new Event('studio:refresh-slots'));
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(choice.hidden, false);
        assert.equal(choice.value, '12:00');
        assert.equal(choice['aria-describedby'], undefined);
        assert.equal(choice.focused, false);
    }
    console.log('Replacement slot selection and conflict recovery passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
