'use strict';
const assert = require('node:assert/strict');
const {test} = require('node:test');
const vm = require('node:vm');
const source = require('node:fs').readFileSync(require('node:path').join(__dirname, '../../public/assets/js/studio-analysis.js'), 'utf8');

function mount(history) {
    const window = new EventTarget(), workspace = new EventTarget();
    const series = {scrollTop:0};
    const document = {body:{}, fonts:{ready:Promise.resolve()}, querySelector:() => workspace};
    document.activeElement = document.body;
    const months = Array.from({length:12}, () => Object.assign(new EventTarget(), {
        getClientRects: () => [1],
        focus(options) { assert.ok(options.preventScroll); document.activeElement = this; },
        scrollIntoView(options) { assert.equal(options.block, 'nearest'); this.visible = true; }
    }));
    workspace.querySelectorAll = selector => selector.includes('monthly-series') ? months : [];
    workspace.querySelector = selector => selector === '.analysis-monthly-series' ? series : null;
    vm.runInNewContext(source, {document, window, history, location:{hash:''}, requestAnimationFrame:setImmediate});
    return {document, months, series, async show() {
        window.dispatchEvent(new Event('pageshow'));
        await new Promise(resolve => setImmediate(() => setImmediate(() => setImmediate(resolve))));
    }};
}

test('Back restores the drilled month in both a fresh and a retained document', async () => {
    for (const cached of [false, true]) {
        const history = {state:{analysisTab:true}, replaceState(state) { this.state = state; }};
        const first = mount(history);
        first.series.scrollTop = 575.5;
        const click = extra => first.months[11].dispatchEvent(Object.assign(new Event('click'), {button:0}, extra));
        click({ctrlKey:true});
        assert.deepEqual(history.state, {analysisTab:true});
        click();
        assert.deepEqual(structuredClone(history.state), {analysisTab:true, analysisPosition:{index:11, top:575.5}});
        const back = cached ? first : mount(history);
        back.series.scrollTop = 0;
        await back.show();
        assert.equal(back.document.activeElement, back.months[11]);
        assert.equal(back.series.scrollTop, 575.5);
        assert.ok(back.months[11].visible);
        assert.deepEqual({...history.state}, {analysisTab:true});
    }
});

test('Missing rows, hidden panels and focus moved by the user are left alone', async () => {
    for (const reason of ['missing','hidden','moved']) {
        const page = mount({state:{analysisPosition:{index:reason === 'missing' ? 12 : 11, top:500}}, replaceState() {}});
        if (reason === 'hidden') page.months[11].getClientRects = () => [];
        if (reason === 'moved') page.document.activeElement = {};
        const before = page.document.activeElement;
        await page.show();
        assert.equal(page.document.activeElement, before);
        assert.equal(page.series.scrollTop, 0);
    }
});
