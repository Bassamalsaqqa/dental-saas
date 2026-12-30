// Exercise native form submission without patient records, a server or external assets.
const {chromium} = require('playwright-core');
const assert = require('node:assert/strict');

(async () => {
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM, chromiumSandbox: true});
    try {
        for (const [lang, text] of [['en','Original details'], ['ar','تفاصيل سابقة']]) {
            const page = await browser.newPage();
            await page.setContent(`<html lang="${lang}" dir="${lang === 'ar' ? 'rtl' : 'ltr'}">
                <form id="examination-form">
                <select id="patientSelect"><option value="1" data-gender="male">1</option><option value="2" data-gender="female">2</option></select>
                <div data-pregnancy-only><input type="hidden" name="health_update_pregnancy" value="0">
                <input type="checkbox" class="health-update-toggle" name="health_update_pregnancy" checked></div>
                <input type="checkbox" class="health-update-toggle" id="other">
                <div id="healthUpdateDetailsWrap"><textarea id="health_update_details" name="health_update_details">${text}</textarea></div>
                </form></html>`);
            await page.addScriptTag({path: 'public/assets/js/studio-clinical-form.js'});
            const fields = () => page.locator('form').evaluate(form => Object.fromEntries(new FormData(form)));
            assert.deepEqual(await fields(), {health_update_details: text});
            await page.check('#other');
            assert.deepEqual(await fields(), {health_update_details: text});
            await page.fill('textarea', text + ' 2');
            await page.uncheck('#other');
            assert.deepEqual(await fields(), {health_update_details: text + ' 2'});
            await page.check('#other');
            assert.deepEqual(await fields(), {health_update_details: text + ' 2'});
            await page.selectOption('#patientSelect', '2');
            assert.equal(await page.inputValue('textarea'), '');
            await page.check('[data-pregnancy-only] input[type=checkbox]');
            await page.uncheck('#other');
            await page.fill('textarea', text);
            await page.selectOption('#patientSelect', '1');
            assert.deepEqual(await fields(), {health_update_details: ''});
            await page.check('#other');
            assert.deepEqual(await fields(), {health_update_details: ''});
            await page.route('**/*', route => route.fulfill({contentType: 'text/html', body: `
                <html lang="${lang}" dir="${lang === 'ar' ? 'rtl' : 'ltr'}"><form id="examination-form"><label for="patientSelect">Patient</label>
                <select id="patientSelect" data-studio-patient-picker data-url="/patients">
                <option value=""></option></select>
                <div data-pregnancy-only><input type="hidden" name="pregnancy" value="0">
                <input type="checkbox" class="health-update-toggle" name="pregnancy" value="1"></div>
                <div id="healthUpdateDetailsWrap"><textarea id="health_update_details" name="details"></textarea></div><button type="reset">Reset</button></form>`}));
            await page.goto('http://127.0.0.1:57526/');
            await page.route('**/patients?*', route => route.fulfill({json: {results: [
                {id: 1, text: 'First', gender: 'female'}, {id: 2, text: 'Second', gender: 'female'},
            ]}}));
            page.setDefaultTimeout(3000);
            for (const name of ['studio-patient-picker','studio-clinical-form']) {
                await page.addScriptTag({path: 'public/assets/js/'+name+'.js'});
            }
            const search = page.getByRole('combobox');
            const choose = async name => {
                await search.fill(name);
                await page.getByRole('option', {name, exact: true}).click();
            };
            await choose('First');
            await page.check('[type=checkbox]');
            await page.fill('textarea', text);
            await search.fill('Second');
            assert.equal(await page.inputValue('select'), '');
            await search.press('Escape');
            assert.equal(await page.inputValue('select'), '1');
            assert.deepEqual(await fields(), {pregnancy:'1', details:text});
            await choose('Second');
            assert.deepEqual(await fields(), {pregnancy:'0', details:''});
            await page.check('[type=checkbox]');
            assert.equal(await page.inputValue('textarea'), '');
            await page.fill('textarea', text);
            await page.click('.patient-picker-clear');
            assert.deepEqual(await fields(), {pregnancy:'0', details:''});
            await choose('First');
            await page.check('[type=checkbox]');
            await page.fill('textarea', text + ' discarded');
            await page.getByRole('button', {name:'Reset'}).click();
            assert.equal(await page.isVisible('textarea'), true);
            assert.equal(await page.inputValue('textarea'), '');
            await page.check('[type=checkbox]');
            await page.fill('textarea', text);
            await choose('Second');
            assert.deepEqual(await fields(), {pregnancy:'1', details:text});
            // Switching to a different file must account for every unsaved answer.
            await page.goto('http://127.0.0.1:57526/');
            await page.locator('select').evaluate(field => {
                Object.assign(field.dataset, {reviewPatient:'new', reviewMessage:'Discard notes?',
                    reviewCancel:'Keep',reviewConfirm:'Change'});
                for (const key of ['chief_complaint','clinical_findings','diagnosis']) {
                    const input = document.createElement('textarea');
                    input.id = input.name = key;
                    input.className = 'narrative';
                    const wrap = document.createElement('div');
                    wrap.className = 'clinical-narrative-grid';
                    wrap.append(input);
                    field.form.append(wrap);
                }
            });
            const {execFileSync} = require('node:child_process');
            const dialog = execFileSync('php',['-r',[
                'function esc($v){return $v;} function lang($v){return $v;}',
                '$studioIcon = fn($name)=>""; require "app/Views/components/studio_action_dialog.php";',
            ].join(' ')],{encoding:'utf8'});
            await page.setContent((await page.content()).replace('</body>', dialog + '</body>'));
            for (const name of ['studio-patient-picker','studio-clinical-form','studio-dialogs']) {
                await page.addScriptTag({path:'public/assets/js/'+name+'.js'});
            }
            await choose('First');
            for (const input of await page.locator('.narrative').all()) await input.fill(text);
            await page.check('[type=checkbox]');
            await page.fill('#health_update_details', text);
            await choose('Second');
            await page.locator('[data-action-dialog-cancel]:focus').waitFor();
            assert.equal(await page.inputValue('select'),'1');
            assert.match(await page.locator('#action-dialog-context').textContent(), /First\s+Second/);
            await page.keyboard.press('Escape');
            await page.locator('#patientSelect-search:focus').waitFor();
            assert.equal(await page.inputValue('select'),'1');
            assert.equal(await page.inputValue('#health_update_details'), text);
            for (const input of await page.locator('.narrative').all()) assert.equal(await input.inputValue(), text);
            await choose('Second');
            await page.click('[data-action-dialog-confirm]');
            await page.waitForFunction(() => document.querySelector('select').value === '2');
            for (const input of await page.locator('.narrative').all()) assert.equal(await input.inputValue(), '');
            assert.equal(await page.inputValue('#health_update_details'), '');
            assert.equal(await page.isChecked('[type=checkbox]'), false);
            await page.fill('#diagnosis',text);
            await page.click('.patient-picker-clear');
            await page.click('[data-action-dialog-cancel]');
            assert.equal(await page.inputValue('select'),'2');
            assert.equal(await page.inputValue('#diagnosis'), text);

            // Recorded health evidence fixes patient identity on edit. Hidden
            // questions remain omitted even without an editable patient picker.
            await page.setContent(`<html lang="${lang}" dir="${lang === 'ar' ? 'rtl' : 'ltr'}">
                <form id="examination-form">
                <input type="hidden" name="patient_id" value="1" data-history-gender="male">
                <div data-pregnancy-only><input type="hidden" name="pregnancy" value="0">
                <input type="checkbox" class="health-update-toggle" name="pregnancy" value="1" checked></div>
                <input type="checkbox" class="health-update-toggle" name="allergy" value="1" checked>
                <div id="healthUpdateDetailsWrap"><textarea id="health_update_details" name="details">${text}</textarea></div>
                </form></html>`);
            await page.addScriptTag({path:'public/assets/js/studio-clinical-form.js'});
            assert.deepEqual(await fields(), {patient_id:'1', allergy:'1', details:text});
            const drawer = require('node:child_process').execFileSync('php',
                ['tests/_support/fixtures/ExaminationDrawer.php',lang], {encoding:'utf8'});
            await page.setContent(drawer);
            await page.addScriptTag({path:'public/assets/js/contextual-workspace.js'});
            await page.evaluate(() => window.initContextualExaminationForms(document));
            const notes = page.locator('[name=health_update_details]');
            assert.equal(await notes.inputValue(), text);
            assert(await notes.isEnabled());
            await notes.fill(text + ' 2');
            const question = page.locator('[type=checkbox][name=health_update_medical_changes]');
            await question.check();
            await question.uncheck();
            assert.equal((await fields()).health_update_details, text + ' 2');
            assert.equal((await fields()).health_update_pregnancy, undefined);
            await page.close();
        }
        console.log('Examination details EN/AR passed');
    } finally {
        await browser.close();
    }
})();
