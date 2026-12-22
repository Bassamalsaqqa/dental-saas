// Node-only DOM fixture. Exercise the real handlers without network or browser access.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
let focused;
function element(tag = 'div', dataset = {}) {
    return {
        tagName:tag.toUpperCase(), style:{}, remove() {}, showModal() {}, dataset, children:[], value:'',
        addEventListener(name, handler) { this[name] = handler; },
        focus() { focused = this; },
        append(...children) { this.children.push(...children); },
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
const events = {}, checks = [], workspace = element(), access = element(), printButton = element();
let prints = 0;
const config = {textContent:JSON.stringify({verifyUrl:'/reports?verify_context=1', finance:true, detailUrl:'/reports/detail-data', filters, labels:{}, valueLabels:{}})};
const document = {
    body:element(), addEventListener(name, handler) { events[name] = handler; },
    getElementById: key => key === 'report-access' ? access : key === 'reports-ui-config' ? config : element(),
    querySelector: key => ({'[data-report-clear]':clear, '.reports-workspace':workspace, '[data-report-print]':printButton})[key] ?? element(),
    querySelectorAll: key => ({'.report-detail-panel':[panel], '[data-report-drill]':[source]})[key] ?? [],
    createElement: element, createDocumentFragment: element,
};
const requests = [];
const fetch = async (url, options) => {
    if (url === '/reports?verify_context=1') {
        assert.equal(options.headers['X-Studio-Context'], 'fixture');
        assert.equal(options.cache, 'no-store');
        return new Promise(resolve => checks.push((context, finance = true) => resolve({
            ok:context !== null, status:context === null ? 503 : 200, json:async () => ({context, finance}),
        })));
    }
    const params = Object.fromEntries(url.searchParams);
    requests.push(params);
    return {ok:true, status:200, json:async () => ({
        table:{id, columns:[{key:'status'}]}, pagination:{page:Number(params.page), last_page:4},
        rows:[{status:'confirmed', row_href:'/appointment/12'}], search:params.q,
        drill:{query:params.drill_query},
    })};
};
vm.runInNewContext(fs.readFileSync(__dirname+'/../../public/assets/js/studio-reports.js','utf8'), {
    window:{addEventListener:document.addEventListener, StudioHeaders:{'X-Studio-Context':'fixture'}}, location:{origin:'https://fixture.invalid'},
    document, fetch, URL, AbortSignal, AbortController, print() { ++prints; }, setTimeout, clearTimeout, matchMedia:()=>({matches:true}),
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
    document.hidden = true;
    events.visibilitychange();
    assert.equal(document.body.style.visibility, 'hidden');
    await printButton.click();
    assert.equal(checks.length, 0);
    document.hidden = false;
    const old = events.visibilitychange();
    events.pagehide();
    checks.shift()('fixture');
    await old;
    assert.equal(document.body.style.visibility, 'hidden');
    events.pageshow({persisted:true});
    checks.shift()('fixture');
    await new Promise(setImmediate);
    assert.equal(document.body.style.visibility, '');
    assert.equal(search.value, 'عمر حسن');
    events.pagehide();
    events.pageshow({persisted:true});
    checks.shift()(null);
    await new Promise(setImmediate);
    assert.equal(document.body.style.visibility, 'hidden');
    const retry = document.body.children.at(-1).children.at(-1).click();
    checks.shift()('fixture');
    await retry;
    assert.equal(document.body.style.visibility, '');
    events.beforeprint();
    assert.equal(document.body.style.visibility, 'hidden');
    events.afterprint();
    checks.shift()('fixture');
    await new Promise(setImmediate);
    assert.equal(document.body.style.visibility, '');
    const pending = printButton.click();
    assert.equal(prints, 0);
    checks.shift()('fixture');
    await pending;
    assert.equal(prints, 1);
    events.keydown({ctrlKey:true, key:'p', preventDefault() {}});
    checks.shift()('fixture');
    await new Promise(setImmediate);
    assert.equal(prints, 2);
    const stale = printButton.click();
    checks.shift()('another-clinic');
    await stale;
    assert.equal(prints, 2);
    assert.equal(workspace.children, access.children);
    await printButton.click();
    assert.equal(checks.length, 0);
    console.log('Report link, page and focus return, interrupted search and chart scope passed');
})();
