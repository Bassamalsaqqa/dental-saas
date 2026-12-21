// Run at the project root with playwright-core and sandboxed Chromium.
// Render the real role form and native dialog using only local files and synthetic choices.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');

function render(locale, mode) {
    return execFileSync('php', ['-r', String.raw`
        require 'app/Config/Permissions.php';
        require 'app/Libraries/StudioContext.php';
        [,$locale,$mode] = $argv;
        foreach (['UserRole','Studio','UI'] as $file) $strings[$file] = require "app/Language/$locale/$file.php";
        function lang($key) { [$file,$line] = explode('.', $key, 2); return $GLOBALS['strings'][$file][$line] ?? $key; }
        function esc($value,$context = null) { return htmlspecialchars((string)$value, ENT_QUOTES); }
        function base_url($path) { return 'https://fixture.invalid/'.$path; }
        function asset_version($path) { return 'fixture'; }
        function csrf_field() { return ''; }
        function workflow_back($route,$return) { return base_url($route); }
        function session($key) { return null; }
        function old($key,$default = null) { return $GLOBALS['old'][$key] ?? $default; }
        function view($name,$data=[]) {
            extract($data);
            require "app/Views/$name.php";
        }
        $permissions = [];
        $id = 0;
        foreach (App\Config\Permissions::getDefaultPermissions() as $module => $actions) {
            foreach ($actions as $action => $name) {
                $permissions[$module][] = ['id'=>++$id, 'action'=>$action, 'name'=>$name];
            }
        }
        if ($mode === 'empty') $permissions = [];
        $editing = in_array($mode, ['edit','retry'], true);
        if ($mode === 'retry') $old = ['permissions'=>['2','3']];
        $data = ['roleEditing'=>$editing, 'permissions'=>$permissions, 'role_permissions'=>$editing ? [1,2] : [],
                 'role'=>$editing ? ['id'=>43,'name'=>'Fixture','slug'=>'fixture'] : []];
        $dir = $locale === 'ar' ? 'rtl' : 'ltr';
        echo "<!doctype html><html lang='$locale' dir='$dir'><meta charset='utf-8'>";
        foreach (['studio','studio-theme','studio-workspace','studio-scale','studio-forms','studio-management','studio-controls','studio-create-dialog'] as $asset)
            echo "<link rel='stylesheet' href='/assets/css/$asset.css'>";
        echo '<body class="studio"><main class="management-workspace" style="padding:16px">';
        if ($mode === 'dialog') {
            echo '<a id="open" href="/roles/create">Open</a><script defer src="/assets/js/studio-management.js"></script>';
            view('components/studio_native_create_dialog', [
                'studioIcon'=>fn($name)=>'', 'createId'=>'role-create-dialog','createFormId'=>'roleForm',
                'tenantCreate'=>true,'createRoleForm'=>true,'createTitle'=>lang('UserRole.createRole'),'createAction'=>base_url('roles/store'),
                'createSource'=>'studio_role_create','createReturn'=>'roles','createFields'=>'roles/partials/studio_form_fields',
                'createData'=>$data,'createFullPage'=>base_url('roles/create'),'createSubmit'=>lang('UserRole.createRole')
            ]);
        } else {
            (new class($data) {
                function __construct(private array $data) {}
                function getData() { return $this->data; }
                function render() {
                    extract($this->data);
                    $rolesRoute = 'roles';
                    $return_to = null;
                    require 'app/Views/roles/partials/studio_form.php';
                }
            })->render();
            echo '<script defer src="/assets/js/studio-management.js"></script>';
        }
    `, locale, mode], {encoding:'utf8'});
}

async function exercise(browser, locale) {
    const page = await browser.newPage({offline:true, serviceWorkers:'block', viewport:{width:390,height:844}});
    page.setDefaultTimeout(3000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin === 'https://fixture.invalid' && route.request().method() === 'GET') {
            if (route.request().isNavigationRequest())
                return route.fulfill({contentType:'text/html',body:render(locale,url.pathname.slice(1))});
            if (/^\/assets\/(css|js)\/studio[-\w]*\.(css|js)$/.test(url.pathname))
                return route.fulfill({path:'public' + url.pathname});
        }
        return route.abort();
    });
    const category = page.locator('#role-category');
    const review = page.locator('[data-permission-review]');
    const count = page.locator('[data-permission-count]');
    const selected = () => page.locator('form').evaluate(form => new FormData(form).getAll('permissions[]'));
    const groups = () => page.locator('[data-permission-module]:visible').evaluateAll(nodes => nodes.map(n => n.dataset.permissionModule));
    const height = () => page.locator('.role-permissions').evaluate(el => el.offsetHeight);
    const fits = async () => {
        for (const width of [1366,768,390,320]) {
            await page.setViewportSize({width,height:844});
            const overflow = await page.evaluate(width => {
                document.documentElement.style.fontSize = width === 320 ? '200%' : '';
                return [...document.querySelectorAll('html, .studio-create-dialog-body, .role-permissions, .permission-module')]
                    .filter(el => el.scrollWidth > el.clientWidth + 1)
                    .map(el => [el.className || el.tagName, el.scrollWidth - el.clientWidth]);
            }, width);
            assert.deepEqual(overflow, [], locale + ' ' + width + 'px overflow ' + JSON.stringify(overflow));
        }
        await page.evaluate(() => { document.documentElement.style.fontSize = ''; });
        await page.setViewportSize({width:390,height:844});
    };
    for (const mode of ['create','dialog']) {
        await page.goto('https://fixture.invalid/' + mode);
        if (mode === 'dialog') await page.click('#open');
        assert.deepEqual(errors, []);
        assert.doesNotMatch(await page.locator('form').innerText(), /UserRole\.|Studio\.|UI\./);
        assert.equal(await category.getAttribute('name'), null);
        assert.deepEqual(await selected(), []);
        assert.ok(await review.isDisabled());
        await fits();
        const allHeight = await height();
        await page.fill('#name', 'Demo Role');
        assert.equal(await page.inputValue('#slug'), 'demo_role', 'Suggest only during creation');
        await page.fill('#slug', 'desk_2');
        await page.fill('#name', 'مساعد الطبيب');
        assert.equal(await page.inputValue('#slug'), 'desk_2', 'Arabic renaming preserves the chosen identifier');
        await category.selectOption('patients');
        assert.deepEqual(await groups(), ['patients']);
        const patientsHeight = await height();
        await page.click('button[type=submit]');
        assert.ok(await page.isVisible('[data-role-error]'));
        assert.ok(await page.isVisible('[data-module=patients]:focus'));
        assert.ok(await page.evaluate(() => {
            const el = document.activeElement, rect = el.getBoundingClientRect();
            return el === document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2);
        }), 'Focused checkbox obscured');
        assert.equal(await category.inputValue(), 'patients');
        await page.keyboard.press('Space');
        assert.ok(await page.isHidden('[data-role-error]'));
        assert.deepEqual(await selected(), ['2']);
        await category.selectOption('dashboard');
        await page.locator('.permission-checkbox:visible').check();
        await category.selectOption('patients');
        await page.locator('[data-permission-select="1"]:visible').press('Enter');
        assert.deepEqual(await selected(), ['1','2','3','4','5','6']);
        assert.match(await count.textContent(), /^6 \/ /);
        await page.locator('[data-permission-select="0"]:visible').press('Space');
        assert.deepEqual(await selected(), ['1']);
        await page.locator('.permission-checkbox:visible').first().check();
        await review.press('Enter');
        assert.ok(await review.evaluate(button => button === document.activeElement));
        assert.deepEqual(await groups(), ['dashboard','patients']);
        assert.deepEqual(await selected(), ['1','2']);
        assert.equal(await page.locator('[data-permission-select]:visible').count(), 0);
        const reviewHeight = await height();
        assert.ok(reviewHeight < allHeight && patientsHeight < allHeight);
        console.log(locale, mode, '390px permissions height', {allHeight, patientsHeight, reviewHeight});
        await fits();
        await page.locator('[data-permission-module=patients] [data-category-edit]').press('Enter');
        assert.ok(await category.evaluate(el => el === document.activeElement));
        assert.equal(await category.inputValue(), 'patients');
        assert.deepEqual(await selected(), ['1','2']);
        if (mode === 'dialog') {
            await page.keyboard.press('Escape');
            await page.click('[data-native-confirm-discard]');
            await page.click('#open');
            await page.fill('#name', 'New role');
            assert.equal(await page.inputValue('#slug'), 'new_role', 'Discard clears prior custom state');
            assert.deepEqual(await selected(), []);
            assert.equal(await category.inputValue(), '');
            assert.ok(await review.isDisabled());
        }
    }
    await page.goto('https://fixture.invalid/edit');
    for (const name of ['اسم عربي', 'Front desk']) {
        await page.fill('#name', name);
        assert.equal(await page.inputValue('#slug'), 'fixture', 'Edits preserve the existing identifier');
    }
    assert.deepEqual(await selected(), ['1','2']);
    await page.locator('.permission-checkbox:checked').first().uncheck();
    await page.locator('.permission-checkbox:checked').first().uncheck();
    assert.deepEqual(await selected(), []);
    assert.ok(await page.isVisible('[data-permission-retained]'));
    // Browsers can restore native form state without firing change events.
    await page.evaluate(() => {
        document.querySelector('.permission-checkbox').checked = true;
        window.dispatchEvent(new PageTransitionEvent('pageshow', {persisted:true}));
    });
    assert.deepEqual(await selected(), ['1']);
    assert.match(await count.textContent(), /^1 \/ /);
    assert.ok(await page.isHidden('[data-permission-retained]'));
    await review.click();
    assert.deepEqual(await groups(), ['dashboard','patients']);
    await page.locator('form').evaluate(form => form.reset());
    assert.deepEqual(await selected(), ['1','2']);
    assert.match(await count.textContent(), /^2 \/ /);
    assert.ok(await category.isVisible());
    await page.goto('https://fixture.invalid/retry');
    assert.deepEqual(await selected(), ['2','3']);
    await review.click();
    assert.match(await page.locator('[data-permission-module=dashboard] [data-category-review]').innerText(), /to remove|للإزالة/);
    assert.match(await page.locator('[data-permission-module=patients] [data-category-review]').innerText(), /to add|للإضافة/);
    await review.click();
    assert.deepEqual(await selected(), ['2','3']);
    await page.goto('https://fixture.invalid/empty');
    assert.ok(await page.isVisible('.role-empty'));
    assert.equal(await category.count(), 0);
    await page.route('**/studio-role-permissions.js*', route => route.abort());
    await page.goto('https://fixture.invalid/edit');
    assert.ok(await category.isHidden());
    assert.equal((await groups()).length, (await category.locator('option').count()) - 1);
    assert.deepEqual(await selected(), ['1','2']);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(locale, 'role forms passed');
}

(async () => {
    const browser = await chromium.launch({chromiumSandbox:true, executablePath:process.env.CHROMIUM,
        args:['--host-resolver-rules=MAP * ~NOTFOUND']});
    try {
        for (const locale of ['en','ar']) await exercise(browser,locale);
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
