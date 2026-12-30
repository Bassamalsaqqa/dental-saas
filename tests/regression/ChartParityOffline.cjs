// Legacy display regression only. No clinical reference or individual surface data.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {createHash} = require('node:crypto');
const {readFileSync} = require('node:fs');
const {chromium} = require('playwright-core');

// Installed f475a10b SVG and cb55959c ChartEvidence display constants, independent of runtime PHP.
const svg = readFileSync('app/Views/odontogram/odontogram.svg', 'utf8');
assert.equal(createHash('sha256').update(svg).digest('hex'),
    'bde54c7242673ea1fcb8d535e2da61dbff89620bea376ec4ebd35b2bea818917');
const colors = ['#fbbf24','#3b82f6','#a855f7','#ec4899','#ef4444','#6366f1'];
const origin = 'http://127.0.0.1:57526';

async function check(page, locale, surface, round) {
    const html = execFileSync('php', ['tests/_support/fixtures/PatientWorkflowPresenter.php',
        locale, 'chart-parity', surface, String(round)], {encoding:'utf8', maxBuffer:8*1024*1024});
    await page.route(origin+'/', route => route.fulfill({contentType:'text/html;charset=utf-8',body:html}), {times:1});
    await page.emulateMedia({media:surface === 'print' ? 'print' : 'screen'});
    await page.goto(origin);
    const records = await page.evaluate(source => {
        const template = new DOMParser().parseFromString(source,'image/svg+xml');
        const groups = [...document.querySelectorAll('g[id^="tooth-"]')];
        return groups.map(group => {
            const key = Number(group.id.slice(6));
            const native = template.getElementById(group.id).querySelectorAll('path,polygon,rect,circle,ellipse');
            const base = native[[0,0,0,105,33,23,0,33][(key-1)%8]];
            const overlays = [...group.querySelectorAll('.tooth-overlay')].filter(el =>
                Number(getComputedStyle(el).opacity) > 0 && Number(getComputedStyle(el).fillOpacity) > 0);
            const history = [...document.querySelectorAll('tbody tr')].find(tr => tr.cells[0].textContent === String(key));
            return {key, path:base.getAttribute('d'), paint:overlays.map(el =>
                [el.getAttribute('d'),getComputedStyle(el).fill,el.checkVisibility({opacityProperty:true,visibilityProperty:true})]),
                label:group.querySelector('.tooth-hit')?.getAttribute('aria-label'),
                secondary:history?.cells[1]?.textContent,
                position:document.querySelector('article[data-tooth="'+key+'"] [data-chart-position]')?.textContent,
                printed:document.querySelector('article[data-tooth="'+key+'"] h3 bdi')?.textContent};
        }).sort((a,b) => a.key-b.key);
    }, svg);
    assert.equal(records.length,32,surface);
    for (const [i,row] of records.entries()) {
        const key = i+1;
        const context = [locale,surface,round,key].join('/');
        assert.equal(row.key,key,context);
        assert.ok(row.path,context);
        const override = ['visit','print'].includes(surface) && key%2 === round;
        const digit = round ? Math.floor(i/6) : i%6;
        const color = override && key === 32 ? null : colors[(digit + 2*Number(override)) % 6];
        const rgb = color && 'rgb('+color.slice(1).match(/../g).map(pair => parseInt(pair,16)).join(', ')+')';
        assert.deepEqual(row.paint,color ? [[row.path,rgb,true]] : [],context);
        const secondary = [11,21,31,41][Math.floor(i/8)] + i%8;
        const label = key+' (FDI '+secondary+')';
        if (surface === 'history') assert.equal(row.secondary,String(secondary),context);
        if (surface === 'print') {
            assert.equal(row.printed,label,context);
            const positions = locale === 'ar'
                ? ['علوي أيمن','علوي أيسر','سفلي أيسر','سفلي أيمن']
                : ['Upper right','Upper left','Lower left','Lower right'];
            assert.equal(row.position,positions[Math.floor(i/8)],context);
        }
        if (['full','visit'].includes(surface)) assert.ok(row.label?.includes(' '+label+' ·'),context);
    }
}

(async () => {
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        const page = await browser.newPage({offline:true,serviceWorkers:'block'});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.origin === origin && /^\/assets\/(css|js)\/studio-chart\.(css|js)$/.test(url.pathname)) {
                return route.fulfill({path:'public'+url.pathname});
            }
            return route.abort();
        });
        for (const locale of ['en','ar']) for (const surface of ['mini','full','visit','history','print']) {
            for (const round of [0,1]) await check(page,locale,surface,round);
            assert.deepEqual(errors,[],surface);
            console.log(locale,surface,'32 keys x 2 passed');
        }
    } finally { await browser.close(); }
})();
