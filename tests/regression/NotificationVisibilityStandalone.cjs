const fs = require('node:fs');
const vm = require('node:vm');
const assert = require('node:assert/strict');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public/assets/js/studio.js'), 'utf8');
const start = source.indexOf("const notifications = $('#notification-menu')");
const end = source.lastIndexOf('})();');
assert(start >= 0 && end > start);
const handlers = {};
const listen = (name, fn) => { handlers[name] = fn; };
const menu = {dataset:{url:'/api/notifications'}, addEventListener:listen};
const retry = {addEventListener:listen};
const content = {replaceChildren(){}, removeAttribute(){}};
const requests = [];
vm.runInNewContext(source.slice(start,end), {
    $: selector => ({'#notification-menu':menu,'.notification-retry':retry,'.notification-content':content})[selector],
    window:{addEventListener:listen, StudioLoading:{begin:()=>()=>{}}},
    AbortController, setTimeout:()=>1, clearTimeout(){},
    fetch(url, options) {
        assert.equal(url,menu.dataset.url);
        assert.equal(options.cache,'no-store');
        requests.push(options.signal);
        return new Promise(()=>{});
    }
});
assert.equal(requests.length,0);
handlers.beforetoggle({newState:'open'});
assert.equal(requests.length,1);
handlers.click();
assert(requests[0].aborted);
handlers.beforetoggle({newState:'closed'});
assert(requests[1].aborted);
handlers.beforetoggle({newState:'open'});
handlers.pagehide();
assert(requests[2].aborted);
assert.equal(requests.length,3);
console.log('PASS Studio notifications load on demand and abort on retry, close and page hide');
