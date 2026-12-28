// Execute the shipped script with a synthetic role form and no network or browser.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const script = fs.readFileSync(__dirname + '/../../public/assets/js/studio-management.js', 'utf8');
for (const label of ['Collect payment', 'استلام دفعة']) {
    const primary = {value:'1', addEventListener() {}};
    const box = {value:'2', checked:true, closest:() => ({})};
    const events = {};
    const form = {querySelector:() => primary, addEventListener:(name, fn) => { events[name] = fn; }};
    const added = {parentElement:{}}, removed = {parentElement:{}};
    const summary = {dataset:{empty:'—'}};
    const comparison = {
        dataset:{roleComparison:'1', currentGrants:JSON.stringify({book:'Book', pay:label})},
        querySelector:selector => selector === '[data-role-added]' ? added : removed,
    };
    const elements = {'[data-access-summary]':summary, '[data-role-comparison]':comparison, '[data-doctor-limit]':{}};
    const panel = {
        closest:() => form, querySelector:selector => elements[selector], querySelectorAll:() => [box],
        dataset:{roleAccess:JSON.stringify({
            1:{access:{book:'Book'}}, 2:{extra:true, access:{pay:label}, forStaff:{pay:label}, forDoctor:{}},
            3:{doctor:true, access:{chart:'Chart'}},
        })},
    };
    vm.runInNewContext(script, {document:{
        getElementById:() => null, addEventListener() {},
        querySelectorAll:selector => selector === '[data-role-access]' ? [panel] : [],
    }});
    assert.equal(summary.textContent, 'Book • ' + label);
    assert.ok(added.parentElement.hidden && removed.parentElement.hidden);
    box.checked = false;
    events.change();
    assert.equal(removed.textContent, label);
    box.checked = true;
    primary.value = '3';
    events.change();
    assert.equal(added.textContent, 'Chart');
    assert.equal(removed.textContent, 'Book • ' + label);
    assert.equal(summary.textContent, 'Chart');
    primary.value = '2';
    events.change();
    assert.ok(box.disabled && !box.checked);
    assert.equal(summary.textContent, label);
}
console.log('Clinic duty comparison EN/AR passed');
