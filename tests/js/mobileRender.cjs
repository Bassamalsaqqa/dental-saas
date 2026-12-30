// Run with the repository's isolated PHP test environment and local playwright-core.
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');

module.exports = async function mobileRender(test, binary, exercise) {
    const root = fs.realpathSync(process.cwd());
    const tmp = fs.realpathSync(require('node:os').tmpdir());
    assert(!tmp.startsWith(root + '/') && tmp !== root);
    const dir = fs.mkdtempSync(path.join(tmp, 'denta-mobile-'));
    let browser;
    try {
        const runner = 'scripts/safe_test_runner.php';
        const env = {...process.env, DENTA_MOBILE_RENDER: dir};
        assert(process.getuid() > 0, 'Use a non-root synthetic runtime');
        const preflight = execFileSync('php', [runner, '--check-only'], {env, encoding:'utf8'});
        // Check-only also exits successfully for an absent provisioning target.
        assert.match(preflight, /Target Database Status:\s+EXISTS\s*$/m);
        assert.match(preflight, /Target Host:\s+127\.0\.0\.1:3307\s*$/m);
        execFileSync('php', [runner, '--no-coverage', '--no-logging', '--do-not-cache-result',
            'tests/unit/' + test + '.php'], {env, stdio:'inherit'});
        browser = await chromium.launch({chromiumSandbox:true, executablePath:binary,
            env:{HOME:dir, PATH:process.env.PATH, TMPDIR:dir}, args:['--disable-background-networking']});
        const page = await browser.newPage({serviceWorkers:'block'});
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        let html, documentUrl, availability;
        await page.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.href === documentUrl && route.request().method() === 'GET') return route.fulfill({contentType:'text/html',body:html});
            if (/^\/assets\/(css|js)\/[\w.-]+\.(css|js)$/.test(url.pathname))
                return route.fulfill({path:path.join(root,'public',url.pathname)});
            if (url.pathname === '/appointment/available-time-slots')
                return route.fulfill({json:availability,headers:{'Access-Control-Allow-Origin':'https://fixture.invalid','Access-Control-Allow-Headers':'X-Requested-With'}});
            return route.abort();
        });
        for (const locale of ['en','ar']) for (const width of [320,360,390]) {
            await page.setViewportSize({width,height:900});
            const dirAttr = locale === 'ar' ? 'rtl' : 'ltr';
            const open = async (surface, fragment) => {
                const fixture = JSON.parse(fs.readFileSync(path.join(dir, surface+'-'+locale+'.json')));
                const {ids, room} = fixture.expected;
                availability = ids && room ? [
                    {value:'10:00', display:'10:00', available_provider_ids:ids, available_room_ids:[room]},
                    {value:'11:00', display:'11:00', available_provider_ids:[ids[0]], available_room_ids:[room]},
                ] : [];
                html = fragment ? fragment(fixture.html,dirAttr) : fixture.html;
                documentUrl = fixture.expected.url || fragment ? new URL(fixture.expected.url || '/', "https://example.com").href : "https://fixture.invalid/";
                await page.goto(documentUrl);
                const size = await page.evaluate(() => [innerWidth,document.documentElement.dir,document.documentElement.scrollWidth]);
                assert.deepEqual(size.slice(0,2),[width,dirAttr],surface);
                assert(size[2]<=width+1, surface+' '+locale+' overflow '+size);
                assert(await page.evaluate(()=>[...document.styleSheets].some(s=>s.href?.includes('/studio.css'))));
                return fixture.expected;
            };
            await exercise(page, open);
            assert.deepEqual(errors,[]);
            console.log(test,locale,width,'passed');
        }
    } finally {
        try { await browser?.close(); } finally { fs.rmSync(dir,{recursive:true}); }
    }
};
