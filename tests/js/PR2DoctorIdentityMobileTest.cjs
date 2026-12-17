const assert = require('node:assert/strict');
const mobileRender = require('./mobileRender.cjs');

function fragment(html, dir) {
    const styles = ['studio','studio-theme','studio-workspace','studio-controls','studio-forms','studio-calendar'];
    return `<!doctype html><html dir="${dir}"><head><meta charset="utf-8">
        ${styles.map(name=>`<link rel="stylesheet" href="/assets/css/${name}.css">`).join('')}
        </head><body class="studio"><main>${html}</main></body></html>`;
}

mobileRender('PR2DoctorIdentityUiTest', process.env.PR2_BROWSER_BINARY, async (page, open) => {
    for (const surface of ['create','edit','quick','drawer']) {
        const full = ['create','edit'].includes(surface);
        const field = (html,dir) => fragment('<form class="studio-form"><div class="form-field">'+html+'</div></form>',dir);
        const ids = (await open(surface, full ? null : field)).map(String);
        const select = page.locator('select[name=provider_user_id]').first();
        const options = await select.evaluate(s=>Array.from(s.options,o=>[o.value,o.text.trim()]).filter(([v])=>v));
        assert.deepEqual(options.map(([id])=>id),ids);
        for (const [id,text] of options) assert(text.startsWith('#'+id+' - '));
        if (!full) {
            await select.press('Home');
            await select.press('End');
            assert.equal(await select.evaluate(s=>new FormData(s.form).get('provider_user_id')),ids[3]);
            continue;
        }
        const picker = page.locator('#providerSelect-search');
        assert.equal(await select.inputValue(),surface==='edit'?ids[1]:'');
        await picker.focus();
        await picker.press('ArrowDown');
        const choices = page.locator('#providerSelect-options [role=option]');
        await choices.first().waitFor();
        assert.deepEqual(await choices.allTextContents(),options.map(o=>o[1]));
        await picker.press('End');
        await picker.press('Enter');
        assert.equal(await picker.inputValue(),options[3][1]);
        assert.equal(await select.evaluate(s=>new FormData(s.form).get('provider_user_id')),ids[3]);
        await picker.press('Tab');
        assert.equal(await picker.getAttribute('aria-expanded'),'false');
    }
    const ids = (await open('calendar',fragment)).map(String);
    const track = page.locator('.doctor-dayboard-track');
    assert(await track.evaluate(e=>e.scrollWidth>e.clientWidth));
    await track.focus();
    for (const id of ids) {
        const header = track.locator('[data-provider-user-id="'+id+'"] header');
        assert((await header.locator('h3').innerText()).startsWith('#'+id+' - '));
        const book = header.locator('a');
        await book.focus();
        const query = new URL(await book.getAttribute('href')).searchParams;
        assert.equal(query.get('provider_user_id'),id);
        assert.equal(query.get('appointment_date'),'2026-11-09');
    }
}).catch(error=>{console.error(error);process.exitCode=1;});
