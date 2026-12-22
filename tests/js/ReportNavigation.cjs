// Node-only DOM fixture. Exercise the real handlers without network or browser access.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
let focused;
function element(tag = 'div', dataset = {}) {
    return {
        tagName:tag.toUpperCase(), dataset, children:[], value:'',
        addEventListener(name, handler) { this[name] = handler; },
        focus() { focused = this; },
        append(child) { this.children.push(child); },
        replaceChildren(node) { this.children = node.children; },
        setAttribute() {}, removeAttribute() {}, scrollIntoView() {},
        querySelectorAll() { return []; },
        querySelector() { return element(); },
    };
}
const id = 'overview_appointments';
const panel = element('section', {panel:id});
const source = element('button', {reportDrill:id, query:'confirmed'});
const clear = element(), search = element(), next = element(), heading = element(), tbody = element();
const controls = {'[data-report-search]':search, '[data-report-next]':next, h3:heading, tbody};
panel.querySelector = selector => controls[selector] ?? element();
const filters = {report_type:'overview', date_mode:'custom', custom_from:'2026-11-01', custom_to:'2026-11-02'};
const config = {textContent:JSON.stringify({detailUrl:'/reports/detail-data', filters, labels:{}, valueLabels:{}})};
const document = {
    getElementById: key => key === 'reports-ui-config' ? config : element(),
    querySelector: key => key === '[data-report-clear]' ? clear : element(),
    querySelectorAll: key => ({'.report-detail-panel':[panel], '[data-report-drill]':[source]})[key] ?? [],
    createElement: element, createDocumentFragment: element,
};
const requests = [];
const fetch = async url => {
    const params = Object.fromEntries(url.searchParams);
    requests.push(params);
    return {ok:true, status:200, json:async () => ({
        table:{id, columns:[{key:'status'}]}, pagination:{page:Number(params.page), last_page:4},
        rows:[{status:'confirmed', row_href:'/appointment/12'}], search:params.q,
        drill:{query:params.drill_query},
    })};
};
vm.runInNewContext(fs.readFileSync(__dirname+'/../../public/assets/js/studio-reports.js','utf8'), {
    window:{StudioHeaders:{'X-Studio-Context':'fixture'}}, location:{origin:'https://fixture.invalid'},
    document, fetch, URL, AbortController, setTimeout, clearTimeout, matchMedia:()=>({matches:true}),
});
(async () => {
    await next.click();
    const anchor = tbody.children[0].children[0].children[0];
    assert.equal(anchor.href, '/appointment/12');
    assert.equal(anchor.target, '_blank');
    assert.equal(anchor.rel, 'noopener');
    source.click();
    assert.equal(focused, heading);
    await new Promise(setImmediate);
    await clear.click();
    assert.equal(requests.at(-1).page, '2');
    assert.equal(requests.at(-1).drill_query, undefined);
    assert.equal(focused, source);
    search.value = 'عمر';
    search.input();
    source.click();
    assert.equal(requests.at(-1).q, search.value);
    search.value = 'عمر حسن';
    search.input();
    search.keydown({key:'Enter', preventDefault() {}});
    await new Promise(setImmediate);
    assert.equal(requests.at(-1).q, 'عمر حسن');
    assert.equal(requests.at(-1).drill_query, 'confirmed');
    assert.equal(requests.at(-1).page, '1');
    for (const request of requests) {
        for (const [key, value] of Object.entries(filters)) assert.equal(request[key], value);
    }
    console.log('Report link, page and focus return, interrupted search and chart scope passed');
})();
