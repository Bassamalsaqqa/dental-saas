// Synthetic patient choices, the real alert markup and picker. No application server.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');

function panel(locale, initial) {
    return execFileSync('php', ['-r', String.raw`
        namespace App\Services {
            class PatientMedicalAlerts {
                public function forView(?int $id): array { return ['patient'=>null]; }
            }
        }
        namespace {
            $selected = $argv[2];
            $argv[2]='clinical-setup';
            ob_start();
            require 'tests/_support/fixtures/PatientWorkflowPresenter.php';
            ob_end_clean();
            require_once APPPATH.'Services/ClinicSchedulingSettings.php';
            echo view('components/clinical_alerts',['alertPatientId'=>$selected,'alertPicker'=>true]);
        }
    `, locale, initial], {encoding:'utf8'});
}

async function check(browser, locale, width) {
    const ar = locale === 'ar';
    const page = await browser.newPage({viewport:{width, height:840}, offline:true, serviceWorkers:'block'});
    page.setDefaultTimeout(5000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const initial = width === 390 ? '1' : '';
    const html = `<!DOCTYPE html><html dir="${ar ? 'rtl':'ltr'}" lang="${locale}">
        <meta charset="UTF-8"><main class="studio"><button id="open">Open</button><dialog><form>
        <label for="patientSelect">Patient</label>
        <select id="patientSelect" name="patient_id" data-studio-patient-picker data-url="/patients">
        <option value=""></option>${initial ? '<option selected value="1">First</option>':''}</select>
        ${panel(locale,initial)}
        <button type="reset" id="reset">Reset</button></form></dialog></main></html>`;
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== 'http://127.0.0.1:57526') return route.abort();
        if (url.pathname === '/') return route.fulfill({contentType:'text/html', body:html});
        if (url.pathname === '/assets/js/studio-clinical-alerts.js')
            return route.fulfill({path:'public/assets/js/studio-clinical-alerts.js',contentType:'text/javascript'});
        if (url.pathname === '/patients')
            return route.fulfill({json:{results:[{id:1,text:'First'},{id:2,text:'Second'}]}});
        return route.abort();
    });
    await page.goto('http://127.0.0.1:57526/');
    for (const file of ['studio','studio-forms','studio-controls'])
        await page.addStyleTag({path:'public/assets/css/'+file+'.css'});
    await page.addStyleTag({content:'dialog{width:92%;max-width:38rem}'+(width===320?'html{font-size:200%}':'')});
    await page.addScriptTag({path:'public/assets/js/studio-patient-picker.js'});
    await page.evaluate(() => {
        const real = window.fetch;
        window.reads = [];
        // Ignore abort deliberately. A late reply still has to pass the selection check.
        window.fetch = (url, config) => String(url).endsWith('/clinical-alerts')
            ? new Promise(resolve => reads.push({url,config,resolve})) : real(url,config);
        document.querySelector('dialog').showModal();
    });
    const box = page.locator('[data-clinical-alerts]');
    const search = page.getByRole('combobox');
    async function choose(name) {
        await search.fill(name);
        await page.getByRole('option', {name, exact:true}).click();
    }
    async function reply(n, requested, data, ok=true) {
        await page.waitForFunction(index => window.reads.length > index,n);
        const info = await page.evaluate(({n, data, ok}) => {
            const read = reads[n];
            read.resolve({ok,json:async () => data});
            return [new URL(read.url).pathname,read.config.cache,read.config.credentials];
        },{n,data,ok});
        assert.deepEqual(info,['/patient/'+requested+'/clinical-alerts','no-store','same-origin']);
    }
    const one = {patient_id:1,alerts:[{label:ar?'السكري؟':'Diabetes?',details:'<i>1 & 2</i>'},
        {label:ar?'الحساسية':'Allergies',details:''}],allergies:'0',medical_history:'A '.repeat(4)+'FirstHistory'};
    const two = {patient_id:2,alerts:[],allergies:'',medical_history:'SecondHistory'};
    const checkOne = async () => {
        await box.locator('li').first().waitFor();
        assert.equal(await box.locator('li').count(),2);
        assert.equal(await box.locator('li i').count(),0);
        assert.equal(await box.locator('li bdi').textContent(),one.alerts[0].details);
        assert((await box.locator('li strong').last().textContent()).endsWith(ar ? 'نعم':'Yes'));
        assert.equal(await box.locator('[data-earlier=allergies] bdi').textContent(),'0');
        assert(await box.locator('[data-earlier=medical_history]').isVisible());
        assert(await box.evaluate(el => el.scrollWidth <= el.clientWidth+1));
    };
    if (initial) {
        assert(await box.locator('button').isVisible());
        assert.equal(await page.evaluate(() => reads.length),0);
        await box.locator('button').click();
    } else {
        assert(await box.isHidden());
        await choose('First');
    }
    await reply(0,1,one);
    await checkOne();
    await search.fill('Search');
    assert(await box.isHidden());
    assert(!(await box.textContent()).includes('FirstHistory'));
    await search.fill('Searching');
    assert.equal(await page.evaluate(() => reads.length),1);
    await search.press('Escape');
    await reply(1,1,one);
    await checkOne();
    await choose('Second');
    await choose('First');
    await reply(3,1,one);
    await checkOne();
    await reply(2,2,two);
    assert(await page.evaluate(() => reads[2].config.signal.aborted));
    assert(!(await box.textContent()).includes('SecondHistory'));
    await checkOne();
    await choose('Second');
    await reply(4,2,one);
    const retry = box.locator('button');
    await retry.waitFor();
    assert(!(await box.textContent()).includes('FirstHistory'));
    await retry.click();
    await reply(5,2,[],false);
    await retry.waitFor();
    await retry.click();
    await reply(6,2,two);
    await box.getByText('SecondHistory').waitFor();
    assert.equal(await box.locator('li').count(),0);
    assert.equal(await box.locator('[data-assessment]').textContent(),ar?'التقييم غير مؤكد':'Assessment not confirmed');
    assert.equal(await box.locator('[data-earlier=allergies]').isVisible(),false);
    assert.deepEqual(await page.locator('form').evaluate(form=>Object.fromEntries(new FormData(form))),{patient_id:'2'});
    await page.keyboard.press('Escape');
    await box.waitFor({state:'hidden'});
    await page.waitForFunction(() => !document.querySelector('[data-clinical-alerts]').textContent.includes('SecondHistory'));
    await page.locator('dialog').evaluate(el=>el.showModal());
    await reply(7,2,two);
    await box.getByText('SecondHistory').waitFor();
    await page.locator('.patient-picker-clear').click();
    assert(await box.isHidden());
    await choose('First');
    await page.click('#reset');
    await page.waitForFunction(n => reads.length >= n, initial ? 10 : 9);
    assert.deepEqual(await page.evaluate(() => [
        document.querySelector('select').value, document.querySelector('[role=combobox]').value,
        reads.map(read => read.config.signal.aborted).slice(8)
    ]),initial ? ['1','First',[true,false]] : ['','',[true]]);
    await reply(8,1,one);
    assert(!(await box.textContent()).includes('FirstHistory'));
    if (initial) {
        await reply(9,1,one);
        await checkOne();
    } else {
        assert(await box.isHidden());
    }
    assert.deepEqual(errors,[]);
    await page.close();
}

(async()=>{
    const browser = await chromium.launch({executablePath:process.env.CHROMIUM,chromiumSandbox:true});
    try {
        for (const lang of ['en','ar']) for (const width of [320,390,1366]) await check(browser,lang,width);
        console.log('Selected patient alerts EN/AR passed across 320 enlarged, 390 and 1366 px');
    } finally { await browser.close(); }
})();
