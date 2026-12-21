/* Real editor calculation and suggestion behavior, isolated from browser and database. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/studio-contract-builder.js'), 'utf8');
const logic = source.slice(source.indexOf('function normalizeItems()'), source.indexOf('function renderItems()'))
    + source.slice(source.indexOf('function itemSum()'), source.indexOf('function updateTotal()'));
const saved = [
    {id:1,procedure_code:'MANUAL',tooth_no:null,description:'Manual',qty:1,price:'25.00'},
    {id:2,procedure_code:'SAVED',tooth_no:'11',description:'Persisted priced plan',qty:2,price:'125.00'},
    {id:3,procedure_code:'SAME',tooth_no:'11',description:'Second plan',qty:1,price:'35.00'}
];
const findings = new Map([[11,{condition_type:'cavity'}],[24,{condition_type:'cavity'}]]);
const test = {config:{items:saved},findings,original:new Map(findings),editing:true,
    conditions:{cavity:'Cavity'}, ui:{tooth:'Tooth'},suppressedSuggestions:new Set(),renderItems() {}};
vm.createContext(test);
vm.runInContext(logic + '\nnormalizeItems();syncItemsFromConditions([]);', test);
assert.equal(test.items.length,3);
assert.equal(test.itemSum(),'310.00');
assert.ok(test.items.every(x=>x.source==='persisted'));
assert.equal(test.items[1].id,2);
assert.equal(test.items[1].price,'125.00');
test.syncItemsFromConditions([11,24]);
assert.equal(test.items.length,3);
findings.set(32,{condition_type:'cavity'});
test.syncItemsFromConditions([32]);
assert.equal(test.items.length,4);
assert.equal(test.items.filter(x=>x.tooth==='11').length,2);
findings.clear();
test.syncItemsFromConditions([11,32]);
assert.equal(test.items.length,3);
assert.equal(test.items[1].description,'Persisted priced plan');
findings.set(32,{condition_type:'cavity'});
test.syncItemsFromConditions([32]);
Object.assign(test.items[3],{source:'manual',price:'77.25'});
findings.clear();
test.syncItemsFromConditions([32]);
assert.equal(test.items[3].price,'77.25');
assert.equal(test.itemSum(),'387.25');
test.suppressedSuggestions.add('32');
test.items.pop();
findings.set(32,{condition_type:'cavity'});
test.syncItemsFromConditions([32]);
assert.equal(test.items.length,3);
test.items[0].qty = '0';
assert.equal(test.itemSum(),null);
console.log('PASS: explicit items, same-tooth records, preserved removals, user edits and exact item totals.');
